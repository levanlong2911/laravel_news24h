<?php

namespace App\Repositories\Interfaces;

use App\Models\Video3DEnvironment;
use Illuminate\Support\Collection;

interface Video3DEnvironmentRepositoryInterface extends RepositoryInterface
{
    public function findForProject(string $projectId, string $id): ?Video3DEnvironment;

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Video3DEnvironment> the environments of the project among these ids, read in one query, in the order of their ids
     */
    public function findByIds(string $projectId, array $ids): Collection;

    /** @return Collection<int, Video3DEnvironment> every revision built for a Phase 5 run without its manifest and cameras, by place, newest first */
    public function summariesOfStage(string $projectId, string $stageId): Collection;

    /**
     * @param  array<string, string>  $sources  the source hash asked for, by place
     * @return Collection<string, Video3DEnvironment> the newest usable revision built from exactly that source by that builder, by place, read in one query
     */
    public function usableBySource(string $projectId, string $stageId, array $sources, string $builderVersion): Collection;

    /** @return Collection<int, Video3DEnvironment> the revisions a build operation made, by place */
    public function findByOperation(string $projectId, string $operationId): Collection;

    /**
     * Call under the project lock.
     *
     * @param  list<string>  $locations
     * @return Collection<int, Video3DEnvironment> the revisions of these places that are still being built
     */
    public function buildingOfStage(string $projectId, string $stageId, array $locations): Collection;

    /**
     * Call under the project lock, which keeps two builds from taking one number.
     *
     * @param  list<string>  $locations
     * @return array<string, int> the number the next revision of each place takes, read in one query
     */
    public function nextRevisions(string $projectId, string $stageId, array $locations): array;

    /** @param array<string, mixed> $attributes */
    public function createBuilding(array $attributes): Video3DEnvironment;

    /**
     * @param  list<string>  $ids
     * @return Collection<string, Video3DEnvironment> these environments of the project locked FOR UPDATE in the order of their ids, by id; call inside the transaction that holds the project
     */
    public function lockByIds(string $projectId, array $ids): Collection;

    /** @param array<string, mixed> $attributes written on a revision the caller holds locked */
    public function saveLocked(Video3DEnvironment $environment, array $attributes): Video3DEnvironment;
}
