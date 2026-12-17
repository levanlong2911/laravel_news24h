<?php

declare(strict_types=1);

namespace App\Video\Render;

use App\Models\VideoRender;
use App\Models\VideoRenderAttempt;
use App\Repositories\Interfaces\VideoProviderSubmissionReceiptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderAttemptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Concept\Support\Clock;
use App\Video\Render\Claims\RenderClaimLostException;
use App\Video\Render\Enums\RenderAttemptStatus;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\StateMachine\RenderStateMachine;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class VideoProviderCheckpointService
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
     * Lease chet la quyen ghi da mat. Chi so claim_token thi mot request cham van
     * ghi de duoc len o da thuoc ve luot khac.
     */
    private function assertHoldsLease(VideoRender $render, string $claimToken): void
    {
        if (! hash_equals((string) $render->claim_token, $claimToken)) {
            throw new RenderClaimLostException('Claim token mismatch.');
        }

        if ($render->lease_expires_at === null || $render->lease_expires_at <= $this->clock->now()) {
            throw new RenderClaimLostException('Lease da het han — khong con quyen ghi.');
        }
    }

    /** @param array<string, mixed> $submitResponse */
    public function markProviderRunning(
        VideoRender $render,
        string $claimToken,
        string $providerJobId,
        ?string $providerRequestId,
        array $submitResponse,
    ): VideoRender {
        return DB::transaction(function () use (
            $render,
            $claimToken,
            $providerJobId,
            $providerRequestId,
            $submitResponse,
        ): VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            $this->assertHoldsLease($render, $claimToken);
            $this->states->assert($render->execution_status, RenderStatus::PROVIDER_RUNNING);

            $this->attempts->markCurrentAttemptSubmitted(
                $render->id,
                $render->attempt_count,
                $providerJobId,
                $providerRequestId,
                $submitResponse,
                $this->clock->now(),
            );

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::PROVIDER_RUNNING,
                'provider_job_id' => $providerJobId,
                'provider_request_id' => $providerRequestId ?? $render->provider_request_id,
                'provider_submit_response_json' => $submitResponse,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'provider_next_poll_at' => $this->clock->now()->modify('+30 seconds'),
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    public function claimPoll(VideoRender $render, string $claimToken, string $workerId): VideoRender
    {
        return DB::transaction(function () use ($render, $claimToken, $workerId): VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            if ($render->execution_status !== RenderStatus::PROVIDER_RUNNING) {
                throw new RuntimeException('Only provider-running renders can be polled.');
            }

            if ($render->lease_expires_at !== null && $render->lease_expires_at > $this->clock->now()) {
                throw new RuntimeException('Render dang co nguoi giu lease.');
            }

            $this->states->assert($render->execution_status, RenderStatus::POLLING);

            if (! is_string($render->provider_job_id) || $render->provider_job_id === '') {
                throw new RuntimeException('Provider job id is missing.');
            }

            $now = $this->clock->now();

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::POLLING,
                'claim_token' => $claimToken,
                'claimed_by' => $workerId,
                'claimed_at' => $now,
                'lease_expires_at' => $now->modify('+2 minutes'),
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $pollResponse */
    public function markStillRunning(VideoRender $render, string $claimToken, array $pollResponse): VideoRender
    {
        return DB::transaction(function () use ($render, $claimToken, $pollResponse): VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            $this->assertHoldsLease($render, $claimToken);
            $this->states->assert($render->execution_status, RenderStatus::PROVIDER_RUNNING);

            $now = $this->clock->now();

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::PROVIDER_RUNNING,
                'provider_poll_count' => $render->provider_poll_count + 1,
                'provider_last_polled_at' => $now,
                'provider_next_poll_at' => $now->modify('+30 seconds'),
                'provider_last_poll_response_json' => $pollResponse,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /**
     * Provider da nhan job nhung ta mat quyen ghi truoc khi kip danh dau. Job id da
     * duoc giu lai, nen day la duong DUY NHAT dua no tro lai vong poll — va chi khi
     * khong con ai giu lease.
     */
    public function adoptKnownJob(VideoRender $render): ?VideoRender
    {
        return DB::transaction(function () use ($render): ?VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            if ($render->lease_expires_at !== null && $render->lease_expires_at > $this->clock->now()) {
                return null;
            }

            if (! in_array($render->execution_status, [
                RenderStatus::SUBMITTING,
                RenderStatus::SUBMITTED,
                RenderStatus::PROVIDER_UNKNOWN,
            ], true)) {
                return null;
            }

            // Mot luot moi hon dang chay thi job cu khong con la viec cua hang nay.
            $newer = $this->attempts->hasNewerAttempt($render->id, $render->attempt_count);

            if ($newer) {
                return null;
            }

            $attempt = $this->attempts->lockCurrentAttempt($render->id, $render->attempt_count);

            // Cot tren render chi co khi CAS chinh da thanh cong. Khi no that bai,
            // bien lai append-only la nguon su that: no dinh danh dung attempt va
            // dung generation da tra tien.
            if ($attempt === null) {
                return null;
            }

            $jobId = is_string($render->provider_job_id) && $render->provider_job_id !== ''
                ? $render->provider_job_id
                : $this->jobFromReceipts($render, $attempt);

            if (! is_string($jobId) || $jobId === '') {
                return null;
            }

            $this->states->assert($render->execution_status, RenderStatus::PROVIDER_RUNNING);

            $this->attempts->saveAttempt($attempt, [
                'status' => RenderAttemptStatus::SUBMITTED,
                'provider_job_id' => $jobId,
                'submitted_at' => $attempt->submitted_at ?? $this->clock->now(),
            ]);

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::PROVIDER_RUNNING,
                'provider_job_id' => $jobId,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'provider_next_poll_at' => $this->clock->now(),
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /**
     * @return ?VideoRender the render put back in the poll round when the worker that was polling it or writing its file died and its lease ran out: nothing was sent, so asking the provider again costs nothing; null when there is nothing to take back
     */
    public function releaseStalledPoll(VideoRender $render): ?VideoRender
    {
        return DB::transaction(function () use ($render): ?VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            if ($render->lease_expires_at === null || $render->lease_expires_at > $this->clock->now()) {
                return null;
            }

            if (! in_array($render->execution_status, [RenderStatus::POLLING, RenderStatus::ARTIFACT_WRITING], true)
                || ! is_string($render->provider_job_id) || $render->provider_job_id === '') {
                return null;
            }

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::PROVIDER_RUNNING,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'provider_next_poll_at' => $this->clock->now(),
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /**
     * Job id ma ta BIET la provider dang giu, doc theo dung thu tu ma `adoptKnownJob()`
     * dung — va vi the la cau tra loi duy nhat cho "co gi de poll khong".
     *
     * Cot tren `video_renders` chi duoc dat khi CAS chinh thanh cong. Khi no that bai
     * (`ownership_lost_after_submit`), job VAN o do: no nam tren attempt, va truoc ca
     * attempt la bien lai append-only. Chi doc cot tren render se ket luan "khong co
     * job" cho mot luot DA TRA TIEN.
     *
     * Khong lock, khong ghi: day la duong CHI DOC cho nguoi van hanh hoi.
     */
    public function knownJobId(VideoRender $render): ?string
    {
        if (is_string($render->provider_job_id) && $render->provider_job_id !== '') {
            return $render->provider_job_id;
        }

        $attempt = $this->attempts->findCurrentAttempt($render->id, $render->attempt_count);

        return $attempt === null ? null : $this->jobFromReceipts($render, $attempt);
    }

    /**
     * Mot generation chi duoc co dung MOT job. Nhieu job mau thuan nghia la co hai
     * khoan tien da tieu ma ta khong biet chon cai nao — khong duoc doan, phai de
     * nguoi doi soat.
     */
    private function jobFromReceipts(VideoRender $render, VideoRenderAttempt $attempt): ?string
    {
        if (is_string($attempt->provider_job_id) && $attempt->provider_job_id !== '') {
            return $attempt->provider_job_id;
        }

        // Generation lay tu ATTEMPT: `$render->claim_generation` da tang moi lan co
        // nguoi claim lai, nen no khong con noi ve luot da tra tien.
        $jobs = $this->receipts->findJobIdsForAttempt($render->id, $attempt->id, $attempt->claim_generation)
            ->unique()
            ->values();

        return $jobs->count() === 1 ? (string) $jobs->first() : null;
    }

    /**
     * Giu lease de tai file. Response cua luot poll cuoi la thu duy nhat chung minh
     * URI den tu dau, nen no phai duoc luu TRUOC khi tai.
     *
     * @param  array<string, mixed>  $pollResponse
     */
    public function markArtifactWriting(VideoRender $render, string $claimToken, array $pollResponse): VideoRender
    {
        return DB::transaction(function () use ($render, $claimToken, $pollResponse): VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            $this->assertHoldsLease($render, $claimToken);
            $this->states->assert($render->execution_status, RenderStatus::ARTIFACT_WRITING);

            $now = $this->clock->now();

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::ARTIFACT_WRITING,
                'provider_poll_count' => $render->provider_poll_count + 1,
                'provider_last_polled_at' => $now,
                'provider_last_poll_response_json' => $pollResponse,
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /**
     * Ends a render whose provider canceled the job, read by the poll that holds it, in the cancelled state the render already has: no file
     * comes and the job is never asked again; the answer that said so is kept with the code and the reason.
     *
     * @param  array<string, mixed>  $pollResponse  the answer of the provider that names the job canceled
     */
    public function markProviderCanceled(VideoRender $render, string $claimToken, array $pollResponse, string $code, string $message): VideoRender
    {
        return DB::transaction(function () use ($render, $claimToken, $pollResponse, $code, $message): VideoRender {
            $render = $this->renders->lockRenderOrFail($render->id);

            $this->assertHoldsLease($render, $claimToken);
            $this->states->assert($render->execution_status, RenderStatus::CANCELLED);

            $now = $this->clock->now();
            $attempt = $this->attempts->lockCurrentAttemptOrFail($render->id, $render->attempt_count);

            $this->attempts->saveAttempt($attempt, [
                'status' => RenderAttemptStatus::PERMANENT_FAILED,
                'error_code' => $code,
                'error_message' => $message,
                'completed_at' => $now,
            ]);

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::CANCELLED,
                'failure_code' => $code,
                'failure_message' => $message,
                'provider_poll_count' => $render->provider_poll_count + 1,
                'provider_last_polled_at' => $now,
                'provider_last_poll_response_json' => $pollResponse,
                'claim_token' => null,
                'claimed_by' => null,
                'claimed_at' => null,
                'heartbeat_at' => null,
                'lease_expires_at' => null,
                'execution_completed_at' => $now,
                'execution_version' => $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }
}