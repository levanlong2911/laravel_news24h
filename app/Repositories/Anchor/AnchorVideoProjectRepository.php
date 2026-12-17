<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\Article;
use App\Models\VideoProject;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoProjectRepository;
use App\Services\Video\Anchor\AnchorReadContext;

final class AnchorVideoProjectRepository extends VideoProjectRepository
{
    use ReadsAnchorContext;

    private const AREA = 'projects';

    private const LOADED = ['article', 'article.category'];

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function getById(string $id): ?VideoProject
    {
        return $this->ownsProject($id) ? $this->project() : $this->fallback(__FUNCTION__, $id, func_get_args());
    }

    public function findProject(string $projectId): ?VideoProject
    {
        return $this->ownsProject($projectId) ? $this->project() : $this->fallback(__FUNCTION__, $projectId, func_get_args());
    }

    public function findProjectOrFail(string $projectId): VideoProject
    {
        return $this->ownsProject($projectId) ? $this->project() : $this->fallback(__FUNCTION__, $projectId, func_get_args());
    }

    public function findProjectWithCategory(string $projectId): ?VideoProject
    {
        return $this->ownsProject($projectId) ? $this->project() : $this->fallback(__FUNCTION__, $projectId, func_get_args());
    }

    public function findProjectWithCategoryOrFail(string $projectId): VideoProject
    {
        return $this->ownsProject($projectId) ? $this->project() : $this->fallback(__FUNCTION__, $projectId, func_get_args());
    }

    public function findProjectWith(string $projectId, array $relations): ?VideoProject
    {
        $names = array_map(static fn (string $relation): string => explode(':', $relation, 2)[0], $relations);

        if (! $this->ownsProject($projectId) || array_diff($names, self::LOADED) !== []) {
            return $this->fallback(__FUNCTION__, $projectId, func_get_args());
        }

        return $this->project();
    }

    public function findMetadata(string $projectId): ?array
    {
        return $this->ownsProject($projectId) ? $this->project()->metadata_json : $this->fallback(__FUNCTION__, $projectId, func_get_args());
    }

    public function findArticleOf(VideoProject $project): ?Article
    {
        return $project->article;
    }

    private function project(): VideoProject
    {
        $loaded = $this->anchor->project();
        $project = self::copyModel($loaded);
        $article = $loaded->article;

        if ($article !== null) {
            $copy = self::copyModel($article);
            $copy->setRelation('category', $article->category);
            $article = $copy;
        }

        return $project->setRelation('article', $article);
    }
}
