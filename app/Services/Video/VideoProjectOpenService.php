<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Admin;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Admin\ArticleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;

/**
 * Opens the video project of an article: the article must exist; who may open it, finding the project or creating it,
 * its category and workflow, the release it pins when it is created and the guard against a second project of the same
 * article are VideoProjectRepositoryInterface::findOrCreateByArticleId(). Moved unchanged from VideoProjectService::getdataByArticleId().
 */
final class VideoProjectOpenService
{
    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly ArticleService $articles,
    ) {}

    /**
     * @return array{0: ?VideoProject, 1: string} the project, or null with the reason it could not be opened
     *
     * @throws AuthorizationException when the actor may not open a project for this article
     */
    public function open(string $articleId, ?Admin $actor): array
    {
        $article = $this->articles->getInfoArticleId($articleId);

        if ($article === null) {
            return [null, 'Khong tim thay bai viet'];
        }

        try {
            return [$this->projects->findOrCreateByArticleId($article, $actor), 'ok'];
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('video-project: tao du an that bai', [
                'article_id' => $articleId,
                'exception' => $e,
            ]);

            return [null, $e->getMessage()];
        }
    }
}
