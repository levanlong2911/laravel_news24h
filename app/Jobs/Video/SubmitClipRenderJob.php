<?php

declare(strict_types=1);

namespace App\Jobs\Video;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Concept\Support\Clock;
use App\Video\Queue\VideoQueues;
use App\Video\Render\Claims\ExpiredRenderLeaseRecovery;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\RenderFailureService;
use App\Video\Render\Video\VideoRenderExecutionService;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one queued clip render to its provider from a worker, so a submit that waits on the provider is never held by a web request.
 * It holds only the id of the render, whose request was frozen when it was made. A run first recovers the render if a worker died
 * holding it, then submits: a render still waiting to be sent (queued, or back to retry because its worker died before the provider
 * was asked) is claimed and sent; a render that may have reached the provider (submitting, provider_unknown, running…) cannot be
 * claimed and is never sent again. A run that could not send a render still waiting to be sent comes back when it can (followUp());
 * a render that can no longer be sent (no attempt left, or the job may not run again) is closed as failed with its reason, so a
 * render is never left waiting with no job to send it.
 */
class SubmitClipRenderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout;

    public bool $failOnTimeout = false;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @var int how long a queued render may wait for a worker that can send it before its job gives up, counted from when it was queued */
    private const RETRY_WINDOW_SECONDS = 3600;

    /** @var string the failure code of a render closed because every attempt it was allowed stopped before the provider was asked */
    public const ATTEMPTS_SPENT = 'submit_attempts_spent';

    /** @var string the failure code of a render closed because its job may not run again before it was sent */
    public const JOB_OVER = 'submit_job_over';

    public function __construct(public readonly string $renderId)
    {
        $this->timeout = self::seconds();
    }

    /** @return int how long the job may run: the lease a submit holds (the longest wait on a provider plus its margin) and the margin of the video queue */
    public static function seconds(): int
    {
        return VideoQueues::jobTimeout(VideoRenderExecutionService::submitLeaseSeconds());
    }

    /** @return DateTimeInterface until when the job is tried again: a run released or stopped by an error comes back until then, whatever the number of runs */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addSeconds(self::RETRY_WINDOW_SECONDS + 2 * VideoRenderExecutionService::submitLeaseSeconds());
    }

    public function handle(ExpiredRenderLeaseRecovery $recovery, VideoRenderExecutionService $execution, VideoRenderRepositoryInterface $renders, Clock $clock, RenderFailureService $failures): void
    {
        $recovery->recover(1, [$this->renderId]);
        [$ok, $reason] = $execution->submit($this->renderId);

        if ($ok) {
            Log::info('clip submit job: the queued render was sent', ['render_id' => $this->renderId, 'reason' => $reason]);

            return;
        }

        $render = $renders->findRenderOrFail($this->renderId);
        $delay = self::followUp($render, $clock->now());
        $context = ['render_id' => $this->renderId, 'reason' => $reason, 'status' => $render->execution_status?->value];

        if ($delay !== null) {
            Log::info('clip submit job: the render is not sent yet; the job comes back when it can be', $context + ['in_seconds' => $delay]);
            $this->release($delay);

            return;
        }

        if (in_array($render->execution_status, [RenderStatus::QUEUED, RenderStatus::RETRY_WAIT], true)) {
            $max = (int) $render->max_attempts;
            $closed = $failures->failUnsent($this->renderId, self::ATTEMPTS_SPENT, 'Không gửi được tới provider: đã dùng hết '.$max.' lần thử, lần nào cũng dừng trước khi gửi — chưa tới provider, không tốn phí. Bấm Render để gửi lượt mới.');
            Log::error('clip submit job: the render can no longer be sent: every attempt it was allowed is spent', $context + ['attempts' => (int) $render->attempt_count, 'max_attempts' => $max, 'closed_as_failed' => $closed]);

            return;
        }

        Log::info('clip submit job: the render reached the provider or is over; the poll and the lease recovery follow it, it is never sent again', $context);
    }

    /**
     * @return ?int the seconds until the job runs again for a render not sent yet: when the lease of a worker that stopped before the provider was asked runs out (claimed, preparing), when its retry is due (retry_wait), or soon for a queued render this machine could not send yet (queued); null when nothing is left to send: the render may have reached the provider, is over, or has no attempt left
     */
    public static function followUp(VideoRender $render, DateTimeImmutable $now): ?int
    {
        $attemptsLeft = (int) $render->attempt_count < (int) $render->max_attempts;
        $until = static fn (?DateTimeInterface $at, int $margin): int => max(5, ($at?->getTimestamp() ?? $now->getTimestamp()) - $now->getTimestamp() + $margin);

        return match (true) {
            in_array($render->execution_status, [RenderStatus::CLAIMED, RenderStatus::PREPARING], true) => $until($render->lease_expires_at, 5),
            $render->execution_status === RenderStatus::RETRY_WAIT && $attemptsLeft => $until($render->next_retry_at, 1),
            $render->execution_status === RenderStatus::QUEUED && $attemptsLeft => 60,
            default => null,
        };
    }

    /**
     * Ends the job once it may not run again (its deadline passed or its last run broke): a render it never got to send is closed as
     * failed with the reason on the screen of the shot; a render that may have reached the provider is left to the lease recovery and
     * the poll, and is never sent again blindly.
     */
    public function failed(?Throwable $e): void
    {
        app(ExpiredRenderLeaseRecovery::class)->recover(1, [$this->renderId]);
        $closed = app(RenderFailureService::class)->failUnsent($this->renderId, self::JOB_OVER, 'Không gửi được tới provider: máy chạy nền không gửi được lượt này trong thời hạn của nó — chưa tới provider, không tốn phí. Bấm Render để gửi lượt mới.');

        Log::error($closed
            ? 'clip submit job: the job is over before the render could be sent; the render is closed as failed'
            : 'clip submit job: the job is over; the render may have reached the provider or is over, it is left to the lease recovery and the poll and never sent again blindly', ['render_id' => $this->renderId, 'error' => $e?->getMessage(), 'closed_as_failed' => $closed]);
    }
}
