<?php

namespace App\Repositories\Eloquent;

use App\Models\Video3DModel;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use Illuminate\Support\Collection;

class Video3DModelRepository extends BaseRepository implements Video3DModelRepositoryInterface
{
    use SelectableRevisionRepository;

    /** @var list<string> the rows that number their revisions and select one together */
    private const SCOPE = ['project_id'];

    public function proceduralBuild(string $projectId, string $buildKey): ?Video3DModel
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->whereIn('status', [Video3DModel::STATUS_PROPOSED, Video3DModel::STATUS_APPROVED])
            ->where('validation_json->build->mode', 'procedural')
            ->where('validation_json->check->ok', true)
            ->where('validation_json->build->build_key', $buildKey)->orderByDesc('revision')->first();
    }

    public function proceduralOperation(string $projectId, string $operationId): ?Video3DModel
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('validation_json->build->mode', 'procedural')
            ->where(function ($query) use ($operationId): void {
                $query->where('validation_json->build->operation_id', $operationId)
                    ->orWhereJsonContains('validation_json->build->operation_ids', $operationId);
            })->first();
    }

    public function getModel(): string
    {
        return Video3DModel::class;
    }

    public function findOrFail(string $id): Video3DModel
    {
        return $this->model->newQuery()->findOrFail($id);
    }

    public function findForProject(string $projectId, ?string $id): ?Video3DModel
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->first();
    }

    public function findForProjectOrFail(string $projectId, ?string $id): Video3DModel
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->firstOrFail();
    }

    public function lockRecord(string $id): ?Video3DModel
    {
        return $this->model->newQuery()->whereKey($id)->lockForUpdate()->first();
    }

    public function nextRevision(string $projectId): int
    {
        return $this->nextRevisionIn($projectId, ['project_id' => $projectId]);
    }

    public function createRevision(array $attributes): Video3DModel
    {
        return $this->createRevisionIn(self::SCOPE, $attributes);
    }

    public function latestOfProject(string $projectId): ?Video3DModel
    {
        return $this->model->newQuery()->where('project_id', $projectId)->orderByDesc('revision')->first();
    }

    public function selectedOfProject(string $projectId): ?Video3DModel
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('is_selected', true)->orderByDesc('revision')->first();
    }

    public function revisionsOfProject(string $projectId, array $columns = ['*']): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->orderByDesc('revision')->get($columns);
    }

    public function select(string $id, int $expectedLockVersion, array $attributes = [], array $replacedAttributes = []): Video3DModel
    {
        return $this->selectIn(self::SCOPE, $id, $expectedLockVersion, $attributes, $replacedAttributes);
    }

    public function markStale(array $ids): int
    {
        return $this->markStaleRows($ids, Video3DModel::STALEABLE_STATUSES, Video3DModel::STATUS_STALE);
    }

    public function saveRecord(Video3DModel $record, array $attributes): Video3DModel
    {
        return $this->saveRevisionRecord($record, $attributes);
    }
}
