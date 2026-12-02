<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;

/**
 * Who a video project belongs to, for a controller to decide whether the signed-in admin may act on it before anything
 * else is read. Only the id and the owner are loaded: the project policy decides on admin_id alone.
 */
final class ProjectOwnershipService
{
    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /** @return ?VideoProject the project with only its id and admin_id; null when it does not exist */
    public function find(string $projectId): ?VideoProject
    {
        return $this->projects->findOwnership($projectId);
    }
}
