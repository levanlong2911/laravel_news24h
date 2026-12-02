<?php

declare(strict_types=1);

namespace App\Jobs\Video;

use App\Services\Video\Video3DRenderService;
use App\Video\Queue\VideoQueues;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exports one queued 3D motion reference video on the ffmpeg lane of the video queue (server mode). It calls the same executor as
 * the local background command and runs once: a run that stops ends its row, which sent nothing anywhere, and a new click makes a new row.
 */
class Export3DReferenceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $renderId, public readonly ?string $baseUrl = null)
    {
        $this->timeout = self::seconds();
    }

    /** @return int how long the job may run: the export and the encode of the longest allowed shot, the checks of its file and the margin of the video queue */
    public static function seconds(): int
    {
        return VideoQueues::jobTimeout((int) config('video.moto3d.timeouts.total_seconds') + (int) config('video.moto3d.timeouts.encode_seconds') + 120);
    }

    public function handle(Video3DRenderService $exports): void
    {
        [$ok, $reason] = $exports->run($this->renderId, $this->baseUrl);

        Log::info('3d export job: the queued export ended', ['render_id' => $this->renderId, 'ok' => $ok, 'reason' => $reason]);
    }

    public function failed(?Throwable $e): void
    {
        app(Video3DRenderService::class)->abandon($this->renderId, 'worker hàng đợi dừng: '.($e?->getMessage() ?? 'không rõ'));
    }
}
