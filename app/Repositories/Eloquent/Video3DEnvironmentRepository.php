<?php

namespace App\Repositories\Eloquent;

use App\Models\Video3DEnvironment;
use App\Repositories\Interfaces\Video3DEnvironmentRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class Video3DEnvironmentRepository extends BaseRepository implements Video3DEnvironmentRepositoryInterface
{
    /** @var list<string> what a list of revisions shows: everything but the manifest and the cameras */
    private const SUMMARY = [
        'id', 'project_id', 'locations_stage_id', 'location_key', 'revision', 'status', 'source_sha256', 'catalog_sha256', 'builder_version',
        'manifest_sha256', 'assumptions_json', 'issues_json', 'approved_at', 'created_at', 'updated_at',
    ];

    public function getModel(): string
    {
        return Video3DEnvironment::class;
    }

    public function findForProject(string $projectId, string $id): ?Video3DEnvironment
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->first();
    }

    public function findByIds(string $projectId, array $ids): Collection
    {
        return $ids === [] ? collect() : $this->model->newQuery()->where('project_id', $projectId)->whereIn('id', $ids)->orderBy('id')->get();
    }

    public function summariesOfStage(string $projectId, string $stageId): Collection
    {
        return $this->ofStage($projectId, $stageId)->orderBy('location_key')->orderByDesc('revision')->get(self::SUMMARY);
    }

    public function usableBySource(string $projectId, string $stageId, array $sources, string $builderVersion): Collection
    {
        if ($sources === []) {
            return collect();
        }

        return $this->ofStage($projectId, $stageId)
            ->whereIn('location_key', array_keys($sources))
            ->whereIn('source_sha256', array_values($sources))
            ->where('builder_version', $builderVersion)
            ->whereIn('status', Video3DEnvironment::USABLE)
            ->orderBy('revision')
            ->get()
            ->filter(static fn (Video3DEnvironment $row): bool => $row->source_sha256 === $sources[$row->location_key])
            ->keyBy('location_key');
    }

    public function findByOperation(string $projectId, string $operationId): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('operation_id', $operationId)->orderBy('location_key')->get();
    }

    public function buildingOfStage(string $projectId, string $stageId, array $locations): Collection
    {
        return $this->ofStage($projectId, $stageId)->whereIn('location_key', $locations)->where('status', Video3DEnvironment::STATUS_BUILDING)->orderBy('id')->get(self::SUMMARY);
    }

    public function nextRevisions(string $projectId, string $stageId, array $locations): array
    {
        $highest = $this->ofStage($projectId, $stageId)->whereIn('location_key', $locations)->groupBy('location_key')->selectRaw('location_key, MAX(revision) AS revision')->toBase()->pluck('revision', 'location_key');

        return array_combine($locations, array_map(static fn (string $location): int => 1 + (int) ($highest[$location] ?? 0), $locations));
    }

    public function createBuilding(array $attributes): Video3DEnvironment
    {
        return $this->model->newQuery()->create(['status' => Video3DEnvironment::STATUS_BUILDING] + $attributes);
    }

    public function lockByIds(string $projectId, array $ids): Collection
    {
        return $ids === [] ? collect() : $this->model->newQuery()->where('project_id', $projectId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    public function saveLocked(Video3DEnvironment $environment, array $attributes): Video3DEnvironment
    {
        $environment->forceFill($attributes)->save();

        return $environment;
    }

    private function ofStage(string $projectId, string $stageId): Builder
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('locations_stage_id', $stageId);
    }
}
