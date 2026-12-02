<?php

declare(strict_types=1);

namespace App\Video\Render;

use App\Repositories\Interfaces\VideoProviderSubmissionReceiptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderAttemptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Concept\Support\Clock;
use App\Video\Render\Claims\RenderClaimLostException;
use App\Video\Render\Enums\RenderAttemptStatus;
use App\Video\Render\Enums\RenderFailureClass;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\StateMachine\RenderStateMachine;
use Illuminate\Support\Facades\DB;

final class RenderFailureService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoRenderAttemptRepositoryInterface $attempts,
        private readonly VideoProviderSubmissionReceiptRepositoryInterface $receipts,
        private readonly RenderStateMachine $states = new RenderStateMachine,
    ) {
    }

    /**
     * Closes as failed a render that is known never to have reached its provider and that nothing will send any more, so it does not
     * stay "queued" with no job left to send it. Known unsent means: queued or back to retry, or claimed/preparing by a worker whose
     * lease ran out, and no job id of the provider recorded for it. A render that may have reached the provider (submitting,
     * provider_unknown, running…), one a live worker still holds, or one that is over is left as it is: the poll and the lease
     * recovery follow those.
     *
     * @param  string  $errorCode  why it can no longer be sent, kept as its failure code
     * @param  string  $message  the reason shown on the screen of the shot
     * @return bool whether the render was closed as failed
     */
    public function failUnsent(string $renderId, string $errorCode, string $message): bool
    {
        return DB::transaction(function () use ($renderId, $errorCode, $message): bool {
            $render = $this->renders->lockRenderOrFail($renderId);
            $now = $this->clock->now();
            $leaseOver = $render->lease_expires_at === null || $render->lease_expires_at->lessThanOrEqualTo($now);
            $unsent = match ($render->execution_status) {
                RenderStatus::QUEUED, RenderStatus::RETRY_WAIT => true,
                RenderStatus::CLAIMED, RenderStatus::PREPARING => $leaseOver,
                default => false,
            };

            if (! $unsent || $this->receipts->existsForRender($render->id)) {
                return false;
            }

            $this->states->assert($render->execution_status, RenderStatus::FAILED);
            $attempt = $this->attempts->lockCurrentAttempt($render->id, (int) $render->attempt_count);

            if ($attempt !== null && in_array($attempt->status, [RenderAttemptStatus::CREATED, RenderAttemptStatus::PREPARING], true)) {
                $this->attempts->saveAttempt($attempt, [
                    'status' => RenderAttemptStatus::ABANDONED,
                    'failure_class' => RenderFailureClass::INTERNAL,
                    'error_code' => $errorCode,
                    'error_message' => $message,
                    'completed_at' => $now,
                ]);
            }

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::FAILED,
                'failure_class' => RenderFailureClass::INTERNAL,
                'failure_code' => $errorCode,
                'failure_message' => $message,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'next_retry_at' => null,
                'execution_completed_at' => $now,
                'execution_version' => $render->execution_version + 1,
            ]);

            return true;
        });
    }

    public function fail(
        string $renderId,
        string $claimToken,
        RenderFailureClass $failureClass,
        string $errorCode,
        string $message,
        ?string $workerId = null,
    ): void {
        DB::transaction(function () use ($renderId, $claimToken, $failureClass, $errorCode, $message, $workerId): void {
            $render = $this->renders->lockRenderOrFail($renderId);

            if ($render->isTerminal()) {
                return;
            }

            if (! hash_equals((string) $render->claim_token, $claimToken)) {
                throw new RenderClaimLostException('Claim token mismatch.');
            }

            if ($workerId !== null && $render->claimed_by !== $workerId) {
                throw new RenderClaimLostException('Render worker ownership mismatch.');
            }

            $now = $this->clock->now();

            // Danh that bai cung la mot quyen ghi. Lease chet thi mat quyen do, va o
            // co the da sang tay nguoi khac.
            if ($render->lease_expires_at === null || $render->lease_expires_at->lessThanOrEqualTo($now)) {
                throw new RenderClaimLostException('Render claim lease expired.');
            }

            $this->states->assert($render->execution_status, RenderStatus::FAILED);
            $attempt = $this->attempts->lockCurrentAttemptOrFail($render->id, $render->attempt_count);

            $this->attempts->saveAttempt($attempt, [
                'status' => RenderAttemptStatus::PERMANENT_FAILED,
                'failure_class' => $failureClass,
                'error_code' => $errorCode,
                'error_message' => $message,
                'completed_at' => $now,
            ]);

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::FAILED,
                'failure_class' => $failureClass,
                'failure_code' => $errorCode,
                'failure_message' => $message,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'execution_completed_at' => $now,
                'execution_version' => $render->execution_version + 1,
            ]);
        });
    }
}

