<?php

namespace App\Repositories\Eloquent;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Services\Video\MotoClipRenderService;
use App\Video\Moto\MotoClipPlanBuilder;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\Video\SceneClipDispatchService;
use App\Video\Render\Video\SceneShotFactory;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VideoRenderRepository extends BaseRepository implements VideoRenderRepositoryInterface
{
    public function getModel(): string
    {
        return VideoRender::class;
    }

    public function findRender(?string $renderId): ?VideoRender
    {
        return $this->model->newQuery()->whereKey($renderId)->first();
    }

    public function findRenderOrFail(?string $renderId): VideoRender
    {
        return $this->model->newQuery()->whereKey($renderId)->firstOrFail();
    }

    public function findProviderOf(string $renderId): ?string
    {
        return $this->model->newQuery()->whereKey($renderId)->value('provider');
    }

    public function findActiveRenderIdsOfProject(string $projectId): Collection
    {
        $terminal = array_values(array_map(static fn (RenderStatus $status): string => $status->value, array_filter(RenderStatus::cases(), static fn (RenderStatus $status): bool => $status->isTerminal())));
        $sessions = DB::table('video_sessions')->where('project_id', $projectId)->select('id');

        // A row without request_hash is a ledger entry written after the work ended
        // (DesignImageQueue::record): its execution_status stays at the column default
        // and no worker ever claims it (see claimable()), so it is never running.
        return $this->model->newQuery()
            ->whereNotNull('request_hash')
            ->whereNotNull('execution_status')
            ->whereNotIn('execution_status', $terminal)
            ->where(static function (Builder $owner) use ($projectId, $sessions): void {
                $owner->whereIn('video_session_id', $sessions)
                    ->orWhereIn('shot_id', DB::table('video_shots')->whereIn('session_id', $sessions)->select('id'))
                    ->orWhereIn('design_image_id', DB::table('video_design_images')->where('project_id', $projectId)->select('id'));
            })
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values();
    }

    public function findProjectIdOfRender(string $renderId): ?string
    {
        $owner = $this->model->newQuery()->whereKey($renderId)->first(['video_session_id', 'shot_id', 'design_image_id']);

        if ($owner === null) {
            return null;
        }

        $projectId = match (true) {
            $owner->video_session_id !== null => DB::table('video_sessions')->where('id', $owner->video_session_id)->value('project_id'),
            $owner->shot_id !== null => DB::table('video_shots as s')->join('video_sessions as v', 'v.id', '=', 's.session_id')->where('s.id', $owner->shot_id)->value('v.project_id'),
            $owner->design_image_id !== null => DB::table('video_design_images')->where('id', $owner->design_image_id)->value('project_id'),
            default => null,
        };

        return is_string($projectId) && $projectId !== '' ? $projectId : null;
    }

    public function findExecutionStatus(string $renderId): ?RenderStatus
    {
        return $this->model->newQuery()->whereKey($renderId)->value('execution_status');
    }

    public function findOwnedRender(string $projectId, string $renderId): VideoRender
    {
        return $this->model->newQuery()
            ->whereKey($renderId)
            ->where('render_kind', 'video')
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE)
            ->whereHas('shot', static fn ($shot) => $shot->where('shot_type', MotoClipRenderService::SHOT_TYPE)->whereHas('session', static fn ($session) => $session->where('project_id', $projectId)))
            ->firstOrFail();
    }

    public function findOwnedLegacyVideoRenderOrFail(string $projectId, string $renderId): VideoRender
    {
        return $this->model->newQuery()
            ->whereKey($renderId)
            ->where('render_kind', 'video')
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE)
            ->where(fn ($query) => $query
                ->whereHas('shot.session', fn ($scope) => $scope->where('project_id', $projectId))
                ->orWhereHas('session', fn ($scope) => $scope->where('project_id', $projectId))
                ->orWhereHas('designImage', fn ($scope) => $scope->where('project_id', $projectId)))
            ->firstOrFail();
    }

    public function findMotoClipTasks(string $projectId, array|Collection $renderIds): Collection
    {
        return $this->model->newQuery()->whereIn('id', $renderIds)->where('render_kind', 'video')
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE)
            ->whereHas('shot', static fn ($shot) => $shot->where('shot_type', MotoClipRenderService::SHOT_TYPE)->whereHas('session', static fn ($session) => $session->where('project_id', $projectId)))
            ->with('shot:id,shot_code')->get();
    }

    public function findRenderOfShot(?string $renderId, string $shotId): ?VideoRender
    {
        return $this->model->newQuery()->whereKey($renderId)->where('shot_id', $shotId)
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE)
            ->first();
    }

    public function findProductionRenderOfShot(?string $renderId, string $shotId): ?VideoRender
    {
        return $this->model->newQuery()
            ->whereKey($renderId)
            ->where('shot_id', $shotId)
            ->where('execution_purpose', SceneClipDispatchService::PURPOSE_PRODUCTION)
            ->first();
    }

    public function findProductionVideoRendersOfShotsInCreationOrder(array|Collection $shotIds): Collection
    {
        return $this->model->newQuery()->whereIn('shot_id', $shotIds)->where('render_kind', 'video')->where('execution_purpose', SceneClipDispatchService::PURPOSE_PRODUCTION)
            ->orderBy('created_at')->orderBy('attempt_no')->get();
    }

    public function findByShotIdempotencyPrefix(string $shotId, string $keyPrefix): Collection
    {
        return $this->model->newQuery()
            ->where('shot_id', $shotId)
            ->where('idempotency_key', 'like', $keyPrefix.'%')
            ->get(['id', 'execution_status', 'idempotency_key']);
    }

    public function findExpiredLeaseIds(DateTimeImmutable $now, int $limit, array $renderIds = []): Collection
    {
        return $this->model->newQuery()
            ->when($renderIds !== [], static fn ($query) => $query->whereIn('id', $renderIds))
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE)
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<', $now)
            ->whereIn('execution_status', [
                RenderStatus::CLAIMED->value,
                RenderStatus::PREPARING->value,
                RenderStatus::SUBMITTING->value,
                RenderStatus::SUBMITTED->value,
            ])
            ->limit($limit)
            ->pluck('id');
    }

    public function findDueMotoClipRenderIds(DateTimeImmutable $now, int $limit): Collection
    {
        $free = static fn ($lease) => $lease->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', $now);

        return $this->model->newQuery()
            ->where('render_kind', 'video')
            ->where('execution_purpose', SceneClipDispatchService::PURPOSE_PRODUCTION)
            ->whereHas('shot', static fn ($shot) => $shot->where('shot_type', MotoClipRenderService::SHOT_TYPE))
            ->where(static fn ($due) => $due->whereNull('provider_next_poll_at')->orWhere('provider_next_poll_at', '<=', $now))
            ->where(static fn ($movable) => $movable
                ->where('execution_status', RenderStatus::PROVIDER_RUNNING->value)
                ->orWhere(static fn ($stalled) => $stalled
                    ->whereIn('execution_status', [RenderStatus::POLLING->value, RenderStatus::ARTIFACT_WRITING->value])
                    ->where('lease_expires_at', '<', $now))
                ->orWhere(static fn ($known) => $known
                    ->whereIn('execution_status', [RenderStatus::SUBMITTING->value, RenderStatus::SUBMITTED->value, RenderStatus::PROVIDER_UNKNOWN->value])
                    ->where($free)
                    ->where(static fn ($job) => $job
                        ->where(static fn ($column) => $column->whereNotNull('provider_job_id')->where('provider_job_id', '<>', ''))
                        ->orWhereExists(static fn ($receipt) => $receipt->select(DB::raw(1))->from('video_provider_submission_receipts')
                            ->whereColumn('video_provider_submission_receipts.render_id', 'video_renders.id')))))
            ->orderBy('provider_next_poll_at')
            ->limit($limit)
            ->pluck('id');
    }

    public function maxAttemptNoForDesignImage(string $designImageId): int
    {
        return (int) $this->model->newQuery()->where('design_image_id', $designImageId)->max('attempt_no');
    }

    public function maxAttemptNoForShot(string $shotId): int
    {
        return (int) $this->model->newQuery()->where('shot_id', $shotId)->max('attempt_no');
    }

    public function costOwnerIds(VideoRender $render): array
    {
        return [
            'project_id' => $render->designImage?->project_id
                ?? $render->shot?->session?->project_id
                ?? $render->session?->project_id,
            'session_id' => $render->video_session_id ?? $render->shot?->session_id,
        ];
    }

    public function lockByIdempotencyKey(?string $sessionId, ?string $designImageId, ?string $shotId, string $idempotencyKey): ?VideoRender
    {
        return $this->model->newQuery()
            ->where(fn ($query) => $sessionId === null
                ? $query->whereNull('video_session_id')
                : $query->where('video_session_id', $sessionId))
            ->where(fn ($query) => $designImageId === null
                ? $query->whereNull('design_image_id')
                : $query->where('design_image_id', $designImageId))
            ->where(fn ($query) => $shotId === null
                ? $query->whereNull('shot_id')
                : $query->where('shot_id', $shotId))
            ->where('idempotency_key', $idempotencyKey)
            ->lockForUpdate()
            ->first();
    }

    public function lockNextClaimableForExternalWorker(DateTimeImmutable $now): ?VideoRender
    {
        return $this->claimable($now)
            ->where(static fn (Builder $query) => $query->whereNull('provider')->orWhere('provider', '<>', MotoClipPlanBuilder::LOCAL))
            ->orderBy('created_at')
            ->lockForUpdate()
            ->first();
    }

    public function lockClaimableById(string $renderId, DateTimeImmutable $now): ?VideoRender
    {
        return $this->claimable($now)
            ->whereKey($renderId)
            ->lockForUpdate()
            ->first();
    }

    public function lockRender(string $renderId): ?VideoRender
    {
        return $this->model->newQuery()->whereKey($renderId)->lockForUpdate()->first();
    }

    public function lockRenderOrFail(string $renderId): VideoRender
    {
        return $this->model->newQuery()->whereKey($renderId)->lockForUpdate()->firstOrFail();
    }

    public function lockOpenProductionRendersOfShot(string $shotId, array $settledStatuses): Collection
    {
        return $this->model->newQuery()
            ->where('shot_id', $shotId)
            ->where('execution_purpose', SceneClipDispatchService::PURPOSE_PRODUCTION)
            ->whereNotIn('execution_status', array_map(static fn (RenderStatus $status): string => $status->value, $settledStatuses))
            ->lockForUpdate()
            ->get();
    }

    public function insertRender(array $attributes): VideoRender
    {
        $render = $this->model->newInstance();

        $render->forceFill($attributes)->save();

        return $render;
    }

    public function saveRender(VideoRender $render, array $attributes): void
    {
        $render->forceFill($attributes)->save();
    }

    public function refreshRender(VideoRender $render): VideoRender
    {
        return $render->refresh();
    }

    public function recordSubmittedJobIfLeaseHeld(string $renderId, string $claimToken, string $workerId, DateTimeImmutable $now, string $providerJobId, string $submitResponseJson): int
    {
        return $this->model->newQuery()
            ->whereKey($renderId)
            ->where('claim_token', $claimToken)
            ->where('claimed_by', $workerId)
            ->where('lease_expires_at', '>', $now)
            ->where('execution_status', RenderStatus::SUBMITTING->value)
            ->update([
                'provider_job_id' => $providerJobId,
                'provider_submit_response_json' => $submitResponseJson,
            ]);
    }

    public function recordArtifactIfLeaseHeld(string $renderId, string $claimToken, string $workerId, DateTimeImmutable $now, array $artifact): int
    {
        return $this->leaseHeld($renderId, $claimToken, $workerId, $now)->update($artifact);
    }

    public function postponeNextPoll(string $renderId, DateTimeImmutable $at): int
    {
        return $this->model->newQuery()->whereKey($renderId)->update(['provider_next_poll_at' => $at]);
    }

    /**
     * @param  DateTimeImmutable  $now
     * @return Builder the renders a worker may claim at $now: queued, or waiting for a retry that is due, with a frozen request and attempts left
     */
    private function claimable(DateTimeImmutable $now): Builder
    {
        return $this->model->newQuery()
            ->where(function ($query) use ($now): void {
                $query
                    ->where('execution_status', RenderStatus::QUEUED->value)
                    ->orWhere(function ($retry) use ($now): void {
                        $retry
                            ->where('execution_status', RenderStatus::RETRY_WAIT->value)
                            ->where('next_retry_at', '<=', $now);
                    });
            })
            ->whereNotNull('request_hash')
            ->whereNotNull('render_request_json')
            ->where('attempt_count', '<', DB::raw('max_attempts'))
            ->where('execution_purpose', '<>', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE);
    }

    /**
     * @param  string  $renderId
     * @param  string  $claimToken
     * @param  string  $workerId
     * @param  DateTimeImmutable  $now
     * @return Builder the render while the worker holds its lease under this claim at $now
     */
    private function leaseHeld(string $renderId, string $claimToken, string $workerId, DateTimeImmutable $now): Builder
    {
        return $this->model->newQuery()
            ->whereKey($renderId)
            ->where('claim_token', $claimToken)
            ->where('claimed_by', $workerId)
            ->where('lease_expires_at', '>', $now);
    }

    public function findReplayedRenderOrFail(?string $renderId): VideoRender
    {
        return $this->model->newQuery()->findOrFail($renderId);
    }

    public function findMotionReference(?string $renderId): ?VideoRender
    {
        return $this->motionReferences()->whereKey($renderId)->first();
    }

    public function findMotionReferencesOfShot(string $shotId): Collection
    {
        return $this->motionReferences()->where('shot_id', $shotId)->orderByDesc('created_at')->orderByDesc('attempt_no')->get();
    }

    public function findMotionReferencesOfShots(array|Collection $shotIds): Collection
    {
        return $this->motionReferences()->whereIn('shot_id', $shotIds)->orderByDesc('created_at')->orderByDesc('attempt_no')->get([
            'id', 'shot_id', 'attempt_no', 'execution_status', 'failure_code', 'failure_message', 'created_at',
            DB::raw(<<<'SQL'
                JSON_OBJECT('plan', JSON_OBJECT(
                    'id', JSON_VALUE(render_request_json, '$.plan.id'), 'revision', JSON_VALUE(render_request_json, '$.plan.revision'), 'sha256', JSON_VALUE(render_request_json, '$.plan.sha256')
                )) AS render_request_json,
                JSON_OBJECT('artifacts', JSON_ARRAY(JSON_REMOVE(JSON_EXTRACT(artifact_manifest, '$.artifacts[0]'), '$.media_check'))) AS artifact_manifest,
                JSON_REMOVE(provider_last_poll_response_json, '$.report', '$.log', '$.seek_check') AS provider_last_poll_response_json
                SQL),
        ]);
    }

    public function motionReferenceHistory(string $projectId, string $shotId): Collection
    {
        return $this->motionReferences()->whereIn('shot_id', self::motoClipRevisions($projectId, $shotId))->orderByDesc('created_at')->orderByDesc('attempt_no')->get([
            'id', 'shot_id', 'attempt_no', 'execution_status', 'failure_code', 'failure_message', 'heartbeat_at', 'execution_started_at', 'execution_completed_at', 'created_at',
            DB::raw(<<<'SQL'
                JSON_REMOVE(render_request_json, '$.plan.document', '$.model.document', '$.execution.document', '$.policy_document', '$.planner_warnings', '$.assets') AS render_request_json,
                JSON_OBJECT(
                    'artifacts', JSON_ARRAY(JSON_REMOVE(JSON_EXTRACT(artifact_manifest, '$.artifacts[0]'), '$.media_check')),
                    'seek_check', JSON_EXTRACT(artifact_manifest, '$.seek_check')
                ) AS artifact_manifest,
                JSON_REMOVE(provider_last_poll_response_json, '$.report', '$.log') AS provider_last_poll_response_json
                SQL),
        ]);
    }

    public function clipsOfMotionReferences(string $projectId, string $shotId): Collection
    {
        return $this->model->newQuery()->with('shot')->whereIn('shot_id', self::motoClipRevisions($projectId, $shotId))
            ->where('render_kind', 'video')->where('execution_purpose', SceneClipDispatchService::PURPOSE_PRODUCTION)
            ->whereRaw("JSON_VALUE(render_request_json, '$.moto_clip.source_video.render_id') IS NOT NULL")
            ->orderByDesc('created_at')->orderByDesc('attempt_no')->get();
    }

    /**
     * @return QueryBuilder the ids of every revision of one shot of the clip flow of the project
     */
    private static function motoClipRevisions(string $projectId, string $shotId): QueryBuilder
    {
        return DB::table('video_shots')->join('video_sessions', 'video_sessions.id', '=', 'video_shots.session_id')
            ->where('video_sessions.project_id', $projectId)->where('video_shots.shot_code', $shotId)
            ->where('video_shots.shot_type', MotoClipRenderService::SHOT_TYPE)->where('video_shots.kind', SceneShotFactory::KIND)
            ->select('video_shots.id');
    }

    public function lockMotionReference(string $renderId): ?VideoRender
    {
        return $this->motionReferences()->whereKey($renderId)->lockForUpdate()->first();
    }

    public function findSucceededModelsOfKind(string $renderKind): Collection
    {
        return $this->model->newQuery()->where('render_kind', $renderKind)->where('status', 'succeeded')->distinct()->get(['provider', 'model']);
    }

    public function findStaleMotionReferenceIds(DateTimeImmutable $now, DateTimeImmutable $queuedBefore, int $limit): Collection
    {
        return $this->motionReferences()
            ->whereNotIn('execution_status', self::terminalStatuses())
            ->where(static fn ($stale) => $stale
                ->where(static fn ($leased) => $leased->whereNotNull('lease_expires_at')->where('lease_expires_at', '<', $now))
                ->orWhere(static fn ($unstarted) => $unstarted->whereNull('lease_expires_at')->where('created_at', '<', $queuedBefore)))
            ->orderBy('created_at')
            ->limit($limit)
            ->pluck('id');
    }

    /**
     * @return Builder the 3D motion reference videos, of any shot: never film clips, never claimed, polled or recovered by the provider paths
     */
    private function motionReferences(): Builder
    {
        return $this->model->newQuery()->where('execution_purpose', SceneClipDispatchService::PURPOSE_MOTION_REFERENCE);
    }

    /**
     * @return list<string> the values of the statuses a render ends in
     */
    private static function terminalStatuses(): array
    {
        return array_values(array_map(
            static fn (RenderStatus $status): string => $status->value,
            array_filter(RenderStatus::cases(), static fn (RenderStatus $status): bool => $status->isTerminal()),
        ));
    }
}
