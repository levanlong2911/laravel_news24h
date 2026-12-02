<?php

namespace App\Repositories\Eloquent;

use App\Models\Video3DShotPlan;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class Video3DShotPlanRepository extends BaseRepository implements Video3DShotPlanRepositoryInterface
{
    use SelectableRevisionRepository;

    /** @var list<string> the rows that number their revisions and select one together */
    private const SCOPE = ['project_id', 'shot_id'];

    /** @var list<string> the execution of a revision: written by createRevision() only, never on a row that exists */
    private const EXECUTION_COLUMNS = ['execution_json', 'execution_sha256'];

    public function getModel(): string
    {
        return Video3DShotPlan::class;
    }

    public function findOrFail(string $id): Video3DShotPlan
    {
        return $this->model->newQuery()->findOrFail($id);
    }

    public function findForProject(string $projectId, ?string $id): ?Video3DShotPlan
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->first();
    }

    public function findForProjectOrFail(string $projectId, ?string $id): Video3DShotPlan
    {
        return $this->model->newQuery()->whereKey($id)->where('project_id', $projectId)->firstOrFail();
    }

    public function lockRecord(string $id): ?Video3DShotPlan
    {
        return $this->model->newQuery()->whereKey($id)->lockForUpdate()->first();
    }

    public function nextRevision(string $projectId, string $shotId): int
    {
        return $this->nextRevisionIn($projectId, ['project_id' => $projectId, 'shot_id' => $shotId]);
    }

    public function createRevision(array $attributes): Video3DShotPlan
    {
        if (! isset($attributes['model_id']) || (string) $attributes['model_id'] === '') {
            throw new InvalidArgumentException('A new revision needs model_id.');
        }

        self::refuseUnpinnedExecution($attributes);

        return $this->createRevisionIn(self::SCOPE, $attributes);
    }

    public function codeBuild(string $projectId, string $shotId, string $planningKey): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)
            ->whereIn('status', [Video3DShotPlan::STATUS_PROPOSED, Video3DShotPlan::STATUS_APPROVED])
            ->where('validation_json->build->method', 'code')
            ->where('validation_json->build->planning_key', $planningKey)->orderByDesc('revision')->first();
    }

    public function codeOperation(string $projectId, string $operationId): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('validation_json->build->method', 'code')
            ->whereJsonContains('validation_json->build->operation_ids', $operationId)->orderByDesc('revision')->first();
    }

    public function latestOfShot(string $projectId, string $shotId): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)->orderByDesc('revision')->first();
    }

    public function selectedShotPlan(string $projectId, string $shotId): ?Video3DShotPlan
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)->where('is_selected', true)->orderByDesc('revision')->first();
    }

    public function shotPlansOfShot(string $projectId, string $shotId, array $columns = ['*']): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('shot_id', $shotId)->orderByDesc('revision')->get($columns);
    }

    public function selectedShotPlansOfProject(string $projectId): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('is_selected', true)->orderBy('shot_id')->get();
    }

    public function shotPlansOfModel(string $modelId, array $columns = ['*']): Collection
    {
        return $this->model->newQuery()->where('model_id', $modelId)->orderBy('shot_id')->orderByDesc('revision')->get($columns);
    }

    public function select(string $id, int $expectedLockVersion, array $attributes = [], array $replacedAttributes = []): Video3DShotPlan
    {
        self::refuseExecution($attributes);
        self::refuseExecution($replacedAttributes);

        return $this->selectIn(self::SCOPE, $id, $expectedLockVersion, $attributes, $replacedAttributes);
    }

    public function markStale(array $ids): int
    {
        return $this->markStaleRows($ids, Video3DShotPlan::STALEABLE_STATUSES, Video3DShotPlan::STATUS_STALE);
    }

    public function saveRecord(Video3DShotPlan $record, array $attributes): Video3DShotPlan
    {
        self::refuseExecution($attributes);

        return $this->saveRevisionRecord($record, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes  the attributes of a new revision
     *
     * @throws InvalidArgumentException when the revision has an execution that is not the one of this row: execution_json without execution_sha256 or the other way round; a hash that is not the bare hex of the hash of the document (CanonicalJson of it typed by its schema, after its pins were set); or a document whose project_id, shot_id, pins.plan_id (the id given for the row), pins.plan_sha256 (sha256: and plan_sha256) or pins.model_id is not the row's
     */
    private static function refuseUnpinnedExecution(array $attributes): void
    {
        $document = $attributes['execution_json'] ?? null;
        $hash = $attributes['execution_sha256'] ?? null;

        if ($document === null && $hash === null) {
            return;
        }

        if ($document === null || $hash === null) {
            throw new InvalidArgumentException('execution_json and execution_sha256 are written together or not at all.');
        }

        if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new InvalidArgumentException('execution_sha256 is the bare hex of the hash (64 lowercase hex characters, without sha256:).');
        }

        $document = is_object($document) ? json_decode(Moto3DStructure::encode($document), true) : $document;

        if (! is_array($document)) {
            throw new InvalidArgumentException('execution_json is a document.');
        }

        $pinned = [
            'project_id' => [(string) ($attributes['project_id'] ?? ''), '/project_id'],
            'shot_id' => [(string) ($attributes['shot_id'] ?? ''), '/shot_id'],
            'id' => [(string) ($attributes['id'] ?? ''), '/pins/plan_id'],
            'plan_sha256' => ['sha256:'.($attributes['plan_sha256'] ?? ''), '/pins/plan_sha256'],
            'model_id' => [(string) $attributes['model_id'], '/pins/model_id'],
        ];

        foreach ($pinned as $column => [$expected, $pointer]) {
            [, $actual] = Moto3DStructure::at($document, $pointer);

            if (! is_string($actual) || strtolower($actual) !== strtolower($expected)) {
                throw new InvalidArgumentException("execution_json {$pointer} is not the {$column} of the revision it is written with: give id, set the pins, then hash.");
            }
        }

        if (! hash_equals(CanonicalJson::hash(Moto3DStructure::execution($document)), 'sha256:'.$hash)) {
            throw new InvalidArgumentException('execution_sha256 is not the hash of execution_json.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException when execution_json or execution_sha256 is given: the execution of a revision is written with the revision, never after
     */
    private static function refuseExecution(array $attributes): void
    {
        $given = array_intersect(array_keys($attributes), self::EXECUTION_COLUMNS);

        if ($given !== []) {
            throw new InvalidArgumentException(implode(', ', $given).' is written with a new revision only.');
        }
    }
}
