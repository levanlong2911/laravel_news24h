<?php

namespace App\Repositories\Eloquent;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class VideoPlanningStageRepository extends BaseRepository implements VideoPlanningStageRepositoryInterface
{
    /** @var list<string> the columns a run is read with to be reset */
    private const RESET_COLUMNS = ['id', 'status', 'claim_token', 'lease_expires_at'];

    public function getModel(): string
    {
        return VideoPlanningStage::class;
    }

    public function findStage(?string $stageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->find($stageId);
    }

    public function findProjectIdOfStage(string $stageId): ?string
    {
        $projectId = $this->model->newQuery()->whereKey($stageId)->value('project_id');

        return is_string($projectId) ? $projectId : null;
    }

    public function findStageOrFail(string $stageId): VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->findOrFail($stageId);
    }

    public function findStageWithSnapshot(?string $stageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->find($stageId);
    }

    public function findStageWithSnapshotOrFail(?string $stageId): VideoPlanningStage
    {
        return $this->model->newQuery()->findOrFail($stageId);
    }

    public function freshStage(VideoPlanningStage $stage): ?VideoPlanningStage
    {
        return $stage->fresh();
    }

    public function findRequestSnapshot(string $stageId): mixed
    {
        return $this->model->newQuery()->whereKey($stageId)->value('request_snapshot');
    }

    public function findStageForProject(string $projectId, ?string $stageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->find($stageId);
    }

    public function findStageForProjectOrFail(string $projectId, ?string $stageId): VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->findOrFail($stageId);
    }

    public function findStageForProjectWithSnapshot(string $projectId, ?string $stageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->where('project_id', $projectId)->find($stageId);
    }

    public function findStagesForProject(string $projectId, array|Collection $stageIds): Collection
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->whereIn('id', $stageIds)->get();
    }

    public function findStageOfKind(string $projectId, string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->whereKey($stageId)->where('project_id', $projectId)->where('stage', $stage->value)->first();
    }

    public function findStageOfKindWithSnapshot(string $projectId, ?string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->first();
    }

    public function findSucceededStageOfKind(string $projectId, ?string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->whereKey($stageId)->where('project_id', $projectId)
            ->where('stage', $stage->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->first();
    }

    public function findSucceededStageOfKindWithSnapshot(string $projectId, ?string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->first();
    }

    public function findSucceededSourceStage(string $projectId, string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->first();
    }

    public function findSucceededSourceStageWithoutSnapshot(string $projectId, string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->withoutSnapshot()
            ->whereKey($stageId)
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->first();
    }

    public function findSucceededStagesOfKind(string $projectId, PlanningStageName $stage, array|Collection $stageIds): Collection
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)
            ->where('stage', $stage->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereIn('id', $stageIds)->get();
    }

    public function findStagesOfKind(string $projectId, PlanningStageName $stage, array|Collection $stageIds): Collection
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->where('stage', $stage->value)->whereIn('id', $stageIds)->get();
    }

    public function findSucceededStagesOfKindWithSnapshot(string $projectId, PlanningStageName $stage): Collection
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->orderByDesc('planning_revision')
            ->get();
    }

    public function findLatestStageOfKindWithSnapshot(string $projectId, PlanningStageName $stage, bool $skipOrphans): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->when($skipOrphans, static fn ($query) => $query->whereNull('input_json->orphan_of_stage_id'))
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function findLatestSucceededStageOfKindWithSnapshot(string $projectId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function findSucceededStageForRevision(string $projectId, PlanningStageName $stage, int $revision): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->orderByDesc('planning_revision')
            ->cursor()
            ->first(static fn (VideoPlanningStage $row) => is_array($row->output_json)
                && (int) ($row->output_json['revision'] ?? 0) === $revision);
    }

    public function pluckInputs(string $projectId, PlanningStageName $stage): Collection
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->pluck('input_json');
    }

    public function findCurrentDesign(string $projectId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()
            ->where('project_id', $projectId)
            ->where('stage', PlanningStageName::YACHT_DESIGN->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function succeededStageExists(string $projectId, string $stageId, PlanningStageName $stage): bool
    {
        return $this->model->newQuery()->whereKey($stageId)->where('project_id', $projectId)
            ->where('stage', $stage->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->exists();
    }

    public function succeededStageExistsForInputHashes(string $projectId, PlanningStageName $stage, array $inputHashes): bool
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereIn('input_hash', $inputHashes)
            ->exists();
    }

    public function findLatestSucceededReferencePlan(string $projectId, string $execution): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::REFERENCE_PROMPT->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->where('input_json->execution', $execution)->orderByDesc('planning_revision')->first();
    }

    public function findFinishedReferenceReviews(string $projectId): Collection
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::REFERENCE_REVIEW->value)
            ->whereIn('status', [VideoPlanningStageStatus::SUCCEEDED->value, VideoPlanningStageStatus::FAILED->value])
            ->whereNull('input_json->orphan_of_stage_id')->orderByDesc('planning_revision')->get();
    }

    public function findClaimedReferenceReviews(string $projectId): Collection
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::REFERENCE_REVIEW->value)
            ->whereIn('status', [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value])->whereNotNull('claim_token')->get();
    }

    public function findSucceededReferencePlans(string $projectId, string $mode): Collection
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', PlanningStageName::REFERENCE_PROMPT->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->where('input_json->mode', $mode)
            ->orderByDesc('planning_revision')
            ->get();
    }

    public function findWriterRunsOfShot(string $projectId, PlanningStageName $stage, string $shotStageId, string $shotId): array
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)
            ->where('stage', $stage->value)->where('input_json->shot_stage_id', $shotStageId)
            ->where('input_json->shot_id', $shotId)->orderByDesc('planning_revision')->get()->all();
    }

    public function findKeyframeComposeRunsOfShot(string $projectId, string $shotStageId, string $shotId): array
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)
            ->where('stage', PlanningStageName::KEYFRAME_PROMPT->value)->where('input_json->shot_stage_id', $shotStageId)
            ->where('input_json->shot_id', $shotId)->whereNull('input_json->edit_of')->orderByDesc('planning_revision')->get()->all();
    }

    public function findStageByOperation(string $projectId, PlanningStageName $stage, string $operationId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)->where('stage', $stage->value)
            ->where('input_json->'.PlanningStageStore::METADATA_KEY.'->operation_id', $operationId)->orderByDesc('planning_revision')->first();
    }

    public function findOpenStages(string $projectId, PlanningStageName $stage): Collection
    {
        return $this->model->newQuery()
            ->withoutSnapshot()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->whereIn('status', [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value])
            ->orderBy('planning_revision')
            ->get();
    }

    public function findSucceededStageByInputHash(string $projectId, PlanningStageName $stage, string $inputHash): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->withoutSnapshot()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->where('input_hash', $inputHash)
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function findSucceededStageByInputHashWithSnapshot(string $projectId, PlanningStageName $stage, string $inputHash): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->where('input_hash', $inputHash)
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function maxPlanningRevision(string $projectId, PlanningStageName $stage): int
    {
        return (int) $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->max('planning_revision');
    }

    public function existsStageOfKind(string $projectId, PlanningStageName $stage): bool
    {
        return $this->model->newQuery()->where('project_id', $projectId)->where('stage', $stage->value)->exists();
    }

    public function findActiveStagesOfProject(string $projectId): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->whereIn('status', [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value])
            ->orderBy('id')
            ->get(['id', 'stage', 'status']);
    }

    public function findLatestSucceededStageIdsOfKinds(string $projectId, array $stages): array
    {
        $ids = [];

        foreach ($stages as $stage) {
            $ids[$stage->value] = $this->model->newQuery()->where('project_id', $projectId)
                ->where('stage', $stage->value)
                ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
                ->whereNull('input_json->orphan_of_stage_id')
                ->orderByDesc('planning_revision')
                ->value('id');
        }

        return $ids;
    }

    public function findStagesForFingerprint(string $projectId, array $stageIds): Collection
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->whereIn('id', array_values($stageIds))
            ->get(['id', 'stage', 'planning_revision', 'status', 'input_hash', 'input_json', 'raw_response', 'output_json', 'output_hash'])
            ->keyBy(static fn (VideoPlanningStage $stage): string => (string) $stage->id);
    }

    public function findSucceededStageIdsPinnedToPhases(string $projectId, PlanningStageName $stage, array $phaseIds): array
    {
        if ($phaseIds === []) {
            return [];
        }

        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereIn('input_json->phase_id', array_values($phaseIds))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function findStageIdsPinnedToPhases(string $projectId, PlanningStageName $stage, array $phaseIds): array
    {
        if ($phaseIds === []) {
            return [];
        }

        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->whereIn('input_json->phase_id', array_values($phaseIds))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function findNewerSucceededStage(string $projectId, PlanningStageName $stage, int $revision, ?string $exceptId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->withoutSnapshot()->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->where('planning_revision', '>', $revision)
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function findListedScriptRuns(string $projectId): Collection
    {
        $meta = PlanningStageStore::METADATA_KEY;

        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', PlanningStageName::SCRIPT->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->orderByDesc('planning_revision')
            ->select(['id', 'planning_revision', 'status', 'cost_usd', 'claim_token', 'lease_expires_at', 'error_message', 'started_at'])
            ->selectRaw("JSON_EXTRACT(output_json, '$.check.verdict') as listed_verdict")
            ->selectRaw("JSON_EXTRACT(output_json, '$.check.status') as listed_model_status")
            ->selectRaw("JSON_EXTRACT(input_json, '$.\"{$meta}\".revision.of.revision') as listed_revision_of")
            ->get();
    }

    public function findLatestStageOfKind(string $projectId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->withoutSnapshot()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function findScriptRunsFromIdeas(string $projectId, string $ideasStageId): Collection
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', PlanningStageName::SCRIPT->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->where('input_json->source->script_ideas_stage_id', $ideasStageId)
            ->orderByDesc('planning_revision')
            ->get(['id', 'planning_revision', 'status']);
    }

    public function findScriptIdeasAwaitingScript(int $limit, int $graceSeconds, int $windowSeconds): Collection
    {
        $table = $this->model->getTable();
        $meta = PlanningStageStore::METADATA_KEY;

        return $this->model->newQuery()
            ->withoutSnapshot()
            ->where('stage', PlanningStageName::SCRIPT_IDEAS->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->where('input_json->'.$meta.'->then_stage', PlanningStageName::SCRIPT->value)
            ->where('output_json->check->verdict', 'PASS')
            ->where('output_json->check->status', 'ok')
            ->whereRaw("JSON_LENGTH(output_json, '$.check.requirements') = 0")
            ->where('finished_at', '<=', now()->subSeconds($graceSeconds))
            ->where('finished_at', '>=', now()->subSeconds($windowSeconds))
            ->whereNotExists(static function ($query) use ($table): void {
                $query->selectRaw('1')
                    ->from($table.' as written')
                    ->whereColumn('written.project_id', $table.'.project_id')
                    ->where('written.stage', PlanningStageName::SCRIPT->value)
                    ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(written.input_json, '$.source.script_ideas_stage_id')) = {$table}.id");
            })
            ->whereNotExists(static function ($query) use ($table): void {
                $query->selectRaw('1')
                    ->from($table.' as newer')
                    ->whereColumn('newer.project_id', $table.'.project_id')
                    ->where('newer.stage', PlanningStageName::SCRIPT_IDEAS->value)
                    ->whereColumn('newer.planning_revision', '>', $table.'.planning_revision')
                    ->whereRaw("JSON_EXTRACT(newer.input_json, '$.orphan_of_stage_id') IS NULL");
            })
            ->orderBy('finished_at')
            ->limit($limit)
            ->get();
    }

    public function findLatestModelSheetSet(string $projectId, array $executions): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', PlanningStageName::MODEL_SHEET->value)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.execution')) IN (?, ?)", $executions)
            ->orderByDesc('planning_revision')
            ->first();
    }

    public function existsFailedStageWithInputHash(string $projectId, PlanningStageName $stage, string $inputHash): bool
    {
        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->where('status', VideoPlanningStageStatus::FAILED->value)
            ->where('input_hash', $inputHash)
            ->exists();
    }

    public function createStage(array $attributes): VideoPlanningStage
    {
        return $this->model->newQuery()->create($attributes);
    }

    public function reopenExpiredStage(VideoPlanningStage $stage, array $attributes): void
    {
        $stage->update($attributes);
    }

    public function markQueuedStageRunning(string $stageId, string $claimToken, int $leaseSeconds): int
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('claim_token', $claimToken)
            ->where('status', VideoPlanningStageStatus::PENDING->value)
            ->update([
                'status' => VideoPlanningStageStatus::RUNNING->value,
                'claimed_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
                'started_at' => now(),
            ]);
    }

    public function requeueRunningStage(string $stageId, string $claimToken, string $nextToken, array $retry): int
    {
        $table = $this->model->getTable();
        $meta = '$."'.PlanningStageStore::METADATA_KEY.'"';
        $path = $meta.'."retry"';

        return $this->model->getConnection()->update(
            "UPDATE {$table} SET status = ?, claim_token = ?, claimed_at = NULL, lease_expires_at = NULL, input_json = JSON_SET(JSON_INSERT(input_json, '{$meta}', JSON_OBJECT()), '{$path}', JSON_EXTRACT(?, '$')), updated_at = ? WHERE id = ? AND claim_token = ? AND status = ?",
            [VideoPlanningStageStatus::PENDING->value, $nextToken, json_encode($retry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), now(), $stageId, $claimToken, VideoPlanningStageStatus::RUNNING->value],
        );
    }

    public function finishClaimedStage(string $stageId, string $claimToken, array $attributes): int
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('claim_token', $claimToken)
            ->update($attributes + [
                'claim_token' => null,
                'claimed_at' => null,
                'lease_expires_at' => null,
                'finished_at' => now(),
            ]);
    }

    public function renewLeaseWithStream(string $stageId, string $claimToken, array $state, int $leaseSeconds): int
    {
        $table = $this->model->getTable();
        $meta = '$."'.PlanningStageStore::METADATA_KEY.'"';
        $path = $meta.'."stream"';
        $running = VideoPlanningStageStatus::RUNNING->value;

        return $this->model->getConnection()->update(
            "UPDATE {$table} SET input_json = JSON_SET(JSON_INSERT(input_json, '{$meta}', JSON_OBJECT()), '{$path}', JSON_EXTRACT(?, '$')), lease_expires_at = ?, updated_at = ? WHERE id = ? AND claim_token = ? AND status = ?",
            [json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), now()->addSeconds($leaseSeconds), now(), $stageId, $claimToken, $running],
        );
    }

    public function isClaimedRunning(string $stageId, string $claimToken): bool
    {
        return $this->model->newQuery()->whereKey($stageId)->where('claim_token', $claimToken)->where('status', VideoPlanningStageStatus::RUNNING->value)->exists();
    }

    public function findExpiredRunningStages(int $limit): Collection
    {
        return $this->model->newQuery()
            ->where('status', VideoPlanningStageStatus::RUNNING->value)
            ->whereNotNull('claim_token')
            ->where('lease_expires_at', '<', now())
            ->orderBy('lease_expires_at')
            ->limit($limit)
            ->get(['id', 'claim_token']);
    }

    public function failExpiredRunningStage(string $stageId, string $claimToken, array $attributes): int
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('claim_token', $claimToken)
            ->where('status', VideoPlanningStageStatus::RUNNING->value)
            ->where('lease_expires_at', '<', now())
            ->update($attributes);
    }

    public function findStalePendingStages(int $limit, int $graceSeconds): Collection
    {
        return $this->model->newQuery()
            ->where('status', VideoPlanningStageStatus::PENDING->value)
            ->whereNotNull('claim_token')
            ->where('updated_at', '<', now()->subSeconds($graceSeconds))
            ->orderBy('updated_at')
            ->limit($limit)
            ->get(['id', 'claim_token']);
    }

    public function failStalePendingStage(string $stageId, string $claimToken, array $attributes): int
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('claim_token', $claimToken)
            ->where('status', VideoPlanningStageStatus::PENDING->value)
            ->update($attributes);
    }

    public function findLatestStageOfKindForReset(string $projectId, PlanningStageName $stage): ?VideoPlanningStage
    {
        return $this->model->newQuery()->where('project_id', $projectId)
            ->where('stage', $stage->value)
            ->whereNull('input_json->orphan_of_stage_id')
            ->orderByDesc('planning_revision')
            ->first(self::RESET_COLUMNS);
    }

    public function findStageForReset(string $projectId, string $stageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()->where('project_id', $projectId)->whereKey($stageId)->first(self::RESET_COLUMNS);
    }

    public function releaseStageForReset(string $stageId, string $claimToken, string $status, bool $leaseMustBeOver, array $attributes): int
    {
        return $this->model->newQuery()
            ->whereKey($stageId)
            ->where('claim_token', $claimToken)
            ->where('status', $status)
            ->when($leaseMustBeOver, static fn (Builder $query) => $query->where(static fn (Builder $lease) => $lease->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now())))
            ->update($attributes);
    }

    public function findAnchorStageSummaries(string $projectId, array $stages): Collection
    {
        $meta = PlanningStageStore::METADATA_KEY;
        $isNull = static fn (string $column, string $path): string => "(JSON_EXTRACT({$column}, '{$path}') IS NULL OR JSON_TYPE(JSON_EXTRACT({$column}, '{$path}')) = 'NULL')";

        return $this->model->newQuery()
            ->where('project_id', $projectId)
            ->whereIn('stage', array_map(static fn (PlanningStageName $stage): string => $stage->value, $stages))
            ->orderByDesc('planning_revision')
            ->select(['id', 'project_id', 'session_id', 'planning_revision', 'stage', 'status', 'input_hash', 'output_hash', 'claim_token', 'claimed_at', 'lease_expires_at', 'model', 'provider_model', 'instruction_version', 'tokens_in', 'tokens_out', 'thinking_tokens', 'cost_usd', 'error_message', 'started_at', 'finished_at', 'created_at', 'updated_at'])
            ->selectRaw('CASE WHEN '.$isNull('input_json', '$.orphan_of_stage_id').' THEN 0 ELSE 1 END as anchor_orphan')
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.execution')) as anchor_execution")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.phase_id')) as anchor_phase_id")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.bundle_hash')) as anchor_bundle_hash")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.inspiration_stage_id')) as anchor_inspiration_stage_id")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.source.script_ideas_stage_id')) as anchor_script_ideas_stage_id")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(output_json, '$.check.verdict')) as anchor_check_verdict")
            ->selectRaw('CASE WHEN '.$isNull('output_json', '$.check.requirements')." OR JSON_LENGTH(output_json, '$.check.requirements') = 0 THEN 0 ELSE 1 END as anchor_requirements_open")
            ->selectRaw("JSON_EXTRACT(output_json, '$.check.verdict') as listed_verdict")
            ->selectRaw("JSON_EXTRACT(output_json, '$.check.status') as listed_model_status")
            ->selectRaw("JSON_EXTRACT(input_json, '$.\"{$meta}\".revision.of.revision') as listed_revision_of")
            ->selectRaw("JSON_EXTRACT(input_json, '$.effort') as listed_effort")
            ->get()
            ->keyBy(static fn (VideoPlanningStage $stage): string => (string) $stage->id);
    }

    public function findAnchorStageDetails(string $projectId, array $stageIds, array $snapshotIds = []): Collection
    {
        if ($stageIds === []) {
            return collect();
        }

        $snapshotIds = array_values($snapshotIds);

        return $this->model->newQuery()->withoutSnapshot()
            ->when($snapshotIds !== [], static fn (Builder $query): Builder => $query->selectRaw('CASE WHEN id IN ('.implode(', ', array_fill(0, count($snapshotIds), '?')).') THEN request_snapshot END as request_snapshot', $snapshotIds))
            ->where('project_id', $projectId)
            ->whereIn('id', array_values($stageIds))
            ->get()
            ->keyBy(static fn (VideoPlanningStage $stage): string => (string) $stage->id);
    }

    public function findAnchorHistoryStages(array $stageIds): Collection
    {
        if ($stageIds === []) {
            return collect();
        }

        return $this->model->newQuery()
            ->whereIn('id', array_values($stageIds))
            ->get(['id', 'project_id', 'output_json'])
            ->keyBy(static fn (VideoPlanningStage $stage): string => (string) $stage->id);
    }

    public function findStageOutputOrFail(string $stageId): VideoPlanningStage
    {
        return $this->model->newQuery()->select(['id', 'output_json'])->findOrFail($stageId);
    }

    public function changeSignatureOfStages(string $projectId, array $stages, array $stageIds): string
    {
        $rows = $this->model->newQuery()
            ->where('project_id', $projectId)
            ->where('status', VideoPlanningStageStatus::SUCCEEDED->value)
            ->where(static fn (Builder $query) => $query
                ->whereIn('stage', array_map(static fn (PlanningStageName $stage): string => $stage->value, $stages))
                ->when($stageIds !== [], static fn (Builder $more) => $more->orWhereIn('id', array_values($stageIds))))
            ->orderBy('id')
            ->selectRaw('id, stage, planning_revision, input_hash, md5(input_json) as input, md5(raw_response) as answer, md5(output_json) as output, md5(request_snapshot) as snapshot')
            ->toBase()
            ->get();

        return $rows->count().'@'.md5((string) json_encode($rows->map(static fn (object $row): array => (array) $row)->all()));
    }

    public function findFirstPassedDnaRunFor(string $projectId, string $execution, string $phaseId, string $bundleHash, string $inspirationStageId): ?VideoPlanningStage
    {
        return $this->model->newQuery()
            ->passedDna()
            ->where('input_json->execution', $execution)
            ->where('project_id', $projectId)
            ->where('input_json->phase_id', $phaseId)
            ->where('input_json->bundle_hash', $bundleHash)
            ->where('input_json->inspiration_stage_id', $inspirationStageId)
            ->orderBy('created_at')
            ->first(['id', 'input_json']);
    }

    public function findStagesByIdsWithColumns(array|Collection $stageIds, array $columns): Collection
    {
        return $this->model->newQuery()->whereIn('id', $stageIds)->get($columns);
    }

    public function findPassedDnaBatch(string $execution, string $index, string $projectId, array $skippedProjectIds, ?array $after, int $limit): Collection
    {
        return $this->model->newQuery()
            ->passedDna()
            ->where('input_json->execution', $execution)
            ->forceIndex($index)
            ->where('project_id', '!=', $projectId)
            ->when($skippedProjectIds !== [], static fn (Builder $query) => $query->whereNotIn('project_id', $skippedProjectIds))
            ->when($after !== null, static fn (Builder $query) => $query->where(static function (Builder $older) use ($after): void {
                [$finishedAt, $id] = $after;

                if ($finishedAt === null) {
                    $older->whereNull('finished_at')->where('id', '<', $id);
                } else {
                    $older->where('finished_at', '<', $finishedAt)->orWhereNull('finished_at')
                        ->orWhere(static fn (Builder $same) => $same->where('finished_at', $finishedAt)->where('id', '<', $id));
                }
            }))
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'project_id', 'finished_at']);
    }
}
