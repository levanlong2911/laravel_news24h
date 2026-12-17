<?php

namespace App\Repositories\Eloquent;

use App\Enums\Paginate;
use App\Models\AiJsonSchema;
use App\Models\AiPhase;
use App\Models\AiPhaseSchema;
use App\Models\Article;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AiPhaseRepository extends BaseRepository implements AiPhaseRepositoryInterface
{
    /** What a list of revisions shows: never the prompt text, which only the detail of one revision reads. */
    private const LIST_COLUMNS = [
        'id', 'category_id', 'workflow_code', 'phase_code', 'revision', 'kind', 'name', 'sort_order',
        'content_sha256', 'status', 'is_current', 'based_on_id', 'created_by', 'created_at', 'published_at',
    ];

    public function getModel(): string
    {
        return AiPhase::class;
    }

    public function getAll(array $filters = []): LengthAwarePaginator
    {
        // newQuery() for every call: the query BaseRepository builds once in its constructor would pile the filters up.
        $query = $this->model->newQuery()
            ->select(self::LIST_COLUMNS)
            ->with('category:id,name,slug')
            ->orderBy('category_id')
            ->orderBy('workflow_code')
            ->orderBy('sort_order')
            ->orderBy('phase_code')
            ->orderByDesc('revision');

        foreach (['category_id', 'phase_code', 'status'] as $column) {
            if (($filters[$column] ?? null) !== null && $filters[$column] !== '') {
                $query->where($column, $filters[$column]);
            }
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $like = '%'.AiJsonSchemaRepository::literalLike((string) $filters['q']).'%';
            $query->where(static fn ($q) => $q->where('name', 'like', $like)->orWhere('phase_code', 'like', $like));
        }

        return $query->paginate(Paginate::PAGE->value)->withQueryString();
    }

    public function getById(string $id): ?AiPhase
    {
        return $this->model->newQuery()
            ->with(['category:id,name,slug', 'schemaLinks.schema:id,namespace,schema_key,version,name,status'])
            ->find($id);
    }

    public function getHistory(string $categoryId, string $workflow, string $phaseCode): LengthAwarePaginator
    {
        return $this->model->newQuery()
            ->select([...self::LIST_COLUMNS, 'change_note'])
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->orderByDesc('revision')
            ->paginate(Paginate::PAGE->value, ['*'], 'history_page');
    }

    public function hasRevisions(string $categoryId, string $workflow, string $phaseCode): bool
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->exists();
    }

    public function findPhase(?string $phaseId): ?AiPhase
    {
        return $this->model->newQuery()->find($phaseId);
    }

    public function findPhaseOrFail(?string $phaseId): AiPhase
    {
        return $this->model->newQuery()->findOrFail($phaseId);
    }

    public function findPhasesByIds(array $phaseIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $phaseIds)->get();
    }

    public function findRevisionsOfPhase(string $categoryId, string $workflow, string $phaseCode): array
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->get()
            ->all();
    }

    public function findCurrentRevisions(string $categoryId, string $workflow, string $phaseCode): Collection
    {
        return $this->model->newQuery()
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->where('phase_code', $phaseCode)
            ->where('is_current', true)
            ->get();
    }

    public function findSchemaLinksWithSchemas(AiPhase $phase): Collection
    {
        return $phase->schemaLinks()->with('schema')->get();
    }

    public function findAnchorPhases(string $categoryId, string $workflow, array $phaseCodes, array $contentIds): Collection
    {
        if ($phaseCodes === []) {
            return collect();
        }

        $columns = ['id', 'category_id', 'workflow_code', 'phase_code', 'revision', 'kind', 'name', 'sort_order', 'content_sha256', 'needs', 'parallel_with', 'stop', 'status', 'is_current', 'current_key', 'based_on_id', 'source_file', 'source_section_key', 'change_note', 'created_by', 'created_at', 'published_at'];
        $wanted = $contentIds === [] ? 'is_current = 1' : 'is_current = 1 OR id IN ('.implode(', ', array_fill(0, count($contentIds), '?')).')';

        return $this->model->newQuery()
            ->select($columns)
            ->selectRaw("CASE WHEN {$wanted} THEN prompt_content END as prompt_content", array_values($contentIds))
            ->selectRaw("CASE WHEN {$wanted} THEN 1 ELSE 0 END as anchor_content", array_values($contentIds))
            ->where('category_id', $categoryId)
            ->where('workflow_code', $workflow)
            ->whereIn('phase_code', array_values($phaseCodes))
            ->orderBy('id')
            ->get()
            ->keyBy(static fn (AiPhase $phase): string => (string) $phase->id);
    }

    public function findAnchorSchemaLinks(array $phaseIds): Collection
    {
        if ($phaseIds === []) {
            return collect();
        }

        $linkColumns = ['id', 'phase_id', 'schema_id', 'role', 'slot_key', 'data_pointer', 'validation_mode', 'is_required', 'created_at'];
        $schemaColumns = ['id', 'namespace', 'schema_key', 'version', 'name', 'schema_content', 'schema_sha256', 'source_file', 'json_schema_id', 'json_schema_dialect', 'dependencies', 'status', 'change_note', 'created_by', 'created_at', 'published_at'];

        return AiPhaseSchema::query()
            ->leftJoin('ai_json_schemas as anchor_schema', 'anchor_schema.id', '=', 'ai_phase_schemas.schema_id')
            ->select(array_map(static fn (string $column): string => "ai_phase_schemas.{$column}", $linkColumns))
            ->addSelect(array_map(static fn (string $column): string => "anchor_schema.{$column} as schema__{$column}", $schemaColumns))
            ->whereIn('ai_phase_schemas.phase_id', array_values($phaseIds))
            ->orderBy('ai_phase_schemas.phase_id')
            ->orderBy('ai_phase_schemas.role')
            ->orderBy('ai_phase_schemas.slot_key')
            ->get()
            ->map(static function (AiPhaseSchema $row) use ($linkColumns): AiPhaseSchema {
                $attributes = $row->getAttributes();
                $schema = [];

                foreach ($attributes as $key => $value) {
                    if (str_starts_with($key, 'schema__')) {
                        $schema[substr($key, 8)] = $value;
                    }
                }

                $link = (new AiPhaseSchema)->newFromBuilder(array_intersect_key($attributes, array_flip($linkColumns)));

                return $link->setRelation('schema', ($schema['id'] ?? null) === null ? null : (new AiJsonSchema)->newFromBuilder($schema));
            });
    }

    public function changeSignatureForArticle(?string $articleId): string
    {
        $rows = Article::query()->toBase()
            ->where('articles.id', $articleId)
            ->join('categories', 'categories.id', '=', 'articles.category_id')
            ->leftJoin('ai_phases', 'ai_phases.category_id', '=', 'categories.id')
            ->leftJoin('ai_phase_schemas', 'ai_phase_schemas.phase_id', '=', 'ai_phases.id')
            ->leftJoin('ai_json_schemas', 'ai_json_schemas.id', '=', 'ai_phase_schemas.schema_id')
            ->orderBy('ai_phases.id')
            ->orderBy('ai_phase_schemas.id')
            ->selectRaw("md5(concat_ws('|', articles.title, articles.source_url, articles.source_name, articles.content)) as article")
            ->addSelect(['categories.id as category', 'categories.slug', 'ai_phases.id as phase', 'ai_phases.status', 'ai_phases.is_current', 'ai_phases.content_sha256', 'ai_phase_schemas.id as link', 'ai_phase_schemas.role', 'ai_phase_schemas.slot_key', 'ai_phase_schemas.data_pointer', 'ai_phase_schemas.validation_mode', 'ai_phase_schemas.is_required', 'ai_json_schemas.status as schema_status', 'ai_json_schemas.schema_sha256'])
            ->get();

        return $rows->count().'@'.md5((string) json_encode($rows->map(static fn (object $row): array => (array) $row)->all()));
    }
}
