<?php

declare(strict_types=1);

namespace App\Jobs\Video;

use App\Services\Video\Video3DBatchService;
use App\Video\Queue\VideoQueues;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The worker of one run of the whole 3D film on the video queue (server mode). A run claims the batch with the token the run
 * before it handed on (a new one the first time), makes the steps that are due (Video3DBatchService::step()) and, while work is
 * left, dispatches the next run with that token after the delay the batch asks for: the poll lane for the steps that only read
 * and dispatch, the ffmpeg lane for the compose. Its progress is in the row, so a run that never comes back is replaced by
 * video:3d-film --recover once its lease runs out, and a run whose claim was taken by another worker ends without doing anything.
 */
class RunVideo3DBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public int $timeout;

    public bool $failOnTimeout = true;

    /**
     * @param  ?string  $token  the claim token the run before handed on; null for the first run
     */
    public function __construct(public readonly string $projectId, public readonly string $batchId, public readonly ?string $token = null)
    {
        $this->timeout = self::seconds();
    }

    /** @return int how long one run may take: the longest step, the compose of the timeline, with the margin of the video queue */
    public static function seconds(): int
    {
        return VideoQueues::jobTimeout(Video3DBatchService::composeSeconds());
    }

    public function handle(Video3DBatchService $batches): void
    {
        $next = $batches->step($this->batchId, $this->token);

        if ($next === null) {
            Log::info('3d film job: nothing left for a worker of the batch', ['batch_id' => $this->batchId]);

            return;
        }

        self::dispatch($this->projectId, $this->batchId, $next['token'])
            ->onConnection(VideoQueues::CONNECTION)
            ->onQueue(Video3DBatchService::lane($next['status'], $next['requester']))
            ->delay($next['delay']);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('3d film job: a run of the batch stopped; its lease runs out and video:3d-film --recover gives it a new worker', ['batch_id' => $this->batchId, 'error' => $e?->getMessage()]);
    }
}
