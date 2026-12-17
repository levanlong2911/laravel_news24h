<?php

namespace App\Repositories\Eloquent;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\VideoCostEntry;
use App\Models\VideoProject;
use App\Models\VideoRenderScene;
use App\Models\VideoSession;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\RetiredWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class VideoProjectRepository extends BaseRepository implements VideoProjectRepositoryInterface
{
    public function getModel(): string
    {
        return VideoProject::class;
    }

    // 1 project / bai viet: nhieu lan bam nut Tao Video tren cung bai viet
    // se gom chung ve 1 project (khong tao trung).
    public function findOrCreateByArticleId(Article $article, ?Admin $actor): VideoProject
    {
        // `article_id` la UNIQUE, nen mot hang ghi ra roi moi bi tu choi se khoa
        // bai viet do vinh vien. Chan quyen TAO truoc khi cham DB.
        if ($actor === null || (! $actor->isAdmin() && ! $actor->isMember())) {
            throw new AuthorizationException('This account may not open a video project.');
        }

        $existing = VideoProject::query()->where('article_id', $article->id)->first();

        if ($existing !== null) {
            if (Gate::forUser($actor)->denies('update', $existing)) {
                throw new AuthorizationException('This video project belongs to another account.');
            }

            return $existing;
        }

        // Only the moto workflow takes new projects: an article whose category maps to a retired workflow (or to none) opens
        // the project it already has, read only, and never gets a new one.
        $workflow = (string) (config('video.superyacht.contracts.categories')[$article->category?->slug ?? ''] ?? '');

        if (! MotoContract::is($workflow)) {
            throw new RuntimeException(RetiredWorkflow::message($workflow));
        }

        $project = VideoProject::firstOrCreate(
            ['article_id' => $article->id],
            ['title' => $article->title, 'admin_id' => $actor->id],
        );

        if ($project->wasRecentlyCreated) {
            MotoPipelineRelease::pin($project, false);
        }

        // Hai request cung vao mot bai: ke thua cuoc nhan ve hang cua nguoi kia.
        if (Gate::forUser($actor)->denies('update', $project)) {
            throw new AuthorizationException('This video project belongs to another account.');
        }

        return $project;
    }

    // `latest_status` la subquery chu khong phai cot: suy tu luot moi nhat nen
    // luon khop thuc te, khong can code duy tri.
    public function listAllWithCounts(?Admin $actor): iterable
    {
        if ($actor === null) {
            throw new AuthorizationException('Video projects cannot be listed without an actor.');
        }

        if (! $actor->isAdmin() && ! $actor->isMember()) {
            throw new AuthorizationException('This role may not list video projects.');
        }

        return VideoProject::query()
            ->when(! $actor->isAdmin(), fn ($query) => $query->where('admin_id', $actor->id))
            ->with(['article:id,title,category_id', 'article.category:id,name', 'admin:id,name'])
            ->withCount('sessions')
            ->withCount(['designImages as approved_assets_count' => fn ($q) => $q->where('status', 'approved')])
            ->withCount(['costEntries as unpriced_cost_count' => fn ($q) => $q->where('metadata_json->pricing', 'unpriced')])
            // Hang design_image khong mang khoa `pricing` nao: khong ai biet con so do
            // la uoc tinh hay tien that. Goi no la "da doi soat" la noi qua.
            ->withCount(['costEntries as unclassified_cost_count' => fn ($q) => $q
                ->where('entity_type', 'design_image')
                ->whereNull('metadata_json->pricing')])
            /*
             * Hai cot, hai nghia, va CHI `design_image` duoc phan loai lai:
             *
             *   cost_actual_sum   — tien da xac nhan. Dong `shot`, QA, render attempt
             *                       cu khong co khoa `pricing` nao, nen chung giu
             *                       nguyen cach tinh cu; doi cach doc chung phai la
             *                       mot pha audit rieng.
             *   estimated_cost_sum — uoc tinh. Hang cu chua co `estimated_cost_usd`
             *                       thi lay chinh `cost_usd` cua no, nen khong phai
             *                       viet lai lich su bang migration nao.
             */
            ->addSelect(['cost_actual_sum' => VideoCostEntry::query()
                ->selectRaw("COALESCE(SUM(CASE
                    WHEN entity_type <> 'design_image' THEN cost_usd
                    WHEN JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.pricing')) IN ('reported', 'reconciled', 'free') THEN cost_usd
                    ELSE 0 END), 0)")
                ->whereColumn('project_id', 'video_projects.id')])
            ->addSelect(['estimated_cost_sum' => VideoCostEntry::query()
                ->selectRaw("COALESCE(SUM(CASE
                    WHEN entity_type = 'design_image'
                     AND JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.pricing')) = 'estimated'
                    THEN COALESCE(JSON_EXTRACT(metadata_json, '$.estimated_cost_usd'), cost_usd)
                    ELSE 0 END), 0)")
                ->whereColumn('project_id', 'video_projects.id')])
            ->addSelect(['latest_status' => VideoSession::select('status')
                ->whereColumn('project_id', 'video_projects.id')
                ->latest()
                ->limit(1)])
            ->latest()
            ->get();
    }

    public function getById(string $id): ?VideoProject
    {
        return VideoProject::with([
            'article:id,title,content,source_url,source_name,created_at,category_id',
            'article.category:id,slug',
        ])->find($id);
    }

    public function findForAnchor(string $projectId, ?Admin $viewer = null): ?VideoProject
    {
        $projectColumns = ['id', 'article_id', 'admin_id', 'title', 'project_type', 'active_session_id', 'selected_screenplay_stage_id', 'selected_scene_plan_stage_id', 'production_selection_version', 'subject_id', 'design_ref', 'design_id', 'created_at', 'updated_at', 'metadata_json', 'deleted_at'];
        $articleColumns = ['id', 'title', 'content', 'source_url', 'source_name', 'created_at', 'category_id'];
        $loadRole = $viewer !== null && ! $viewer->relationLoaded('role') && $viewer->role_id !== null;
        $query = $this->model->newQuery()
            ->leftJoin('articles as anchor_article', 'anchor_article.id', '=', 'video_projects.article_id')
            ->leftJoin('categories as anchor_category', 'anchor_category.id', '=', 'anchor_article.category_id')
            ->select(array_map(static fn (string $column): string => "video_projects.{$column}", $projectColumns))
            ->addSelect(array_map(static fn (string $column): string => "anchor_article.{$column} as article__{$column}", $articleColumns))
            ->addSelect(['anchor_category.id as category__id', 'anchor_category.slug as category__slug', 'anchor_category.name as category__name'])
            ->where('video_projects.id', $projectId);

        if ($loadRole) {
            $query->leftJoin('roles as anchor_role', static fn (JoinClause $join) => $join->where('anchor_role.id', '=', $viewer->role_id))
                ->addSelect(['anchor_role.id as role__id', 'anchor_role.name as role__name']);
        }

        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $attributes = $row->getAttributes();
        $prefixed = static function (string $prefix) use ($attributes): array {
            $values = [];

            foreach ($attributes as $key => $value) {
                if (str_starts_with($key, $prefix)) {
                    $values[substr($key, strlen($prefix))] = $value;
                }
            }

            return $values;
        };
        $project = (new VideoProject)->newFromBuilder(array_intersect_key($attributes, array_flip($projectColumns)));
        $articleValues = $prefixed('article__');
        $article = ($articleValues['id'] ?? null) === null ? null : (new Article)->newFromBuilder($articleValues);
        $categoryValues = $prefixed('category__');

        if ($article !== null) {
            $article->setRelation('category', ($categoryValues['id'] ?? null) === null ? null : (new Category)->newFromBuilder($categoryValues));
        }

        $project->setRelation('article', $article);

        if ($loadRole) {
            $roleValues = $prefixed('role__');
            $viewer->setRelation('role', ($roleValues['id'] ?? null) === null ? null : (new Role)->newFromBuilder($roleValues));
        }

        return $project;
    }

    public function findOwnership(string $projectId): ?VideoProject
    {
        return $this->model->newQuery()->select(['id', 'admin_id'])->find($projectId);
    }

    public function findProject(string $projectId): ?VideoProject
    {
        return $this->model->newQuery()->find($projectId);
    }

    public function findProjectOrFail(string $projectId): VideoProject
    {
        return $this->model->newQuery()->findOrFail($projectId);
    }

    public function findProjectWithCategory(string $projectId): ?VideoProject
    {
        return $this->model->newQuery()->with('article.category')->find($projectId);
    }

    public function findProjectWith(string $projectId, array $relations): ?VideoProject
    {
        return $this->model->newQuery()->with($relations)->find($projectId);
    }

    public function findProjectWithCategoryOrFail(string $projectId): VideoProject
    {
        return $this->model->newQuery()->with('article.category')->findOrFail($projectId);
    }

    public function findMetadata(string $projectId): ?array
    {
        return $this->model->newQuery()->whereKey($projectId)->value('metadata_json');
    }

    public function lockProject(string $projectId): VideoProject
    {
        return $this->model->newQuery()->whereKey($projectId)->lockForUpdate()->firstOrFail();
    }

    public function lockProjectOrNull(string $projectId): ?VideoProject
    {
        return $this->model->newQuery()->whereKey($projectId)->lockForUpdate()->first();
    }

    public function saveLockedMetadata(VideoProject $project, array $metadata): void
    {
        $project->forceFill(['metadata_json' => $metadata])->save();
    }

    public function findArticleOf(VideoProject $project): ?Article
    {
        return $project->article;
    }

    public function findProjectOfScene(VideoRenderScene $scene): ?VideoProject
    {
        return $this->model->newQuery()->whereKey($scene->project_id)->first();
    }

    public function findProjectsWithScriptSelectionOfOwner(string $adminId, array $categorySlugs, int $limit): \Illuminate\Support\Collection
    {
        return $this->model->newQuery()
            ->select(['id', 'admin_id', 'article_id', 'metadata_json'])
            ->where('admin_id', $adminId)
            ->whereNotNull('metadata_json->script_selection->stage_id')
            ->whereHas('article.category', static fn ($query) => $query->whereIn('slug', $categorySlugs))
            ->orderByRaw("JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.script_selection.selected_at')) DESC")
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
