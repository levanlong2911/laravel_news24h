<?php

namespace App\Jobs\Video;

use App\Models\VideoPlanningStage;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\ClipPromptWriterService;
use App\Services\Video\Inspiration\InspirationService;
use App\Services\Video\KeyframePromptWriterService;
use App\Services\Video\LocationWriterService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\ReferenceWriterService;
use App\Services\Video\SceneWriterService;
use App\Services\Video\Script\ScriptIdeaService;
use App\Services\Video\Script\ScriptService;
use App\Services\Video\ShotWriterService;
use App\Services\Video\Social\SocialContentService;
use App\Services\Video\Design\DesignService;
use App\Video\Moto\RetiredWorkflow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class RunPlanningStageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var array<string, class-string<QueuedStageService>> the planning steps a worker may run, each with the service that runs it */
    public const STEPS = [
        InspirationService::STEP => InspirationService::class,
        DesignDnaService::STEP => DesignDnaService::class,
        DesignService::STEP => DesignService::class,
        ModelSheetService::QA_STEP => ModelSheetService::class,
        'locations' => LocationWriterService::class,
        ScriptService::STEP => ScriptService::class,
        ScriptIdeaService::STEP => ScriptService::class,
        'scenes' => SceneWriterService::class,
        'shots' => ShotWriterService::class,
        'references' => ReferenceWriterService::class,
        'keyframe_prompts' => KeyframePromptWriterService::class,
        'clip_prompts' => ClipPromptWriterService::class,
        // Phase 12: one service runs both, told apart by the stage of the run.
        SocialContentService::WRITE_STEP => SocialContentService::class,
        SocialContentService::REVIEW_STEP => SocialContentService::class,
    ];

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $step, public readonly string $stageId, public readonly string $claimToken, int $timeout)
    {
        $this->timeout = $timeout;
    }

    public function handle(): void
    {
        $service = self::STEPS[$this->step] ?? throw new InvalidArgumentException("Bước {$this->step} không chạy được bằng hàng đợi.");
        $projectId = VideoPlanningStage::query()->whereKey($this->stageId)->value('project_id');
        $retired = is_string($projectId) ? RetiredWorkflow::problemOf($projectId) : null;

        // A run queued before its project's workflow was retired ends here, failed with the reason, before any model call.
        if ($retired !== null) {
            app(PlanningStageStore::class)->finishFailed($this->stageId, $this->claimToken, $retired);
            Log::info('planning stage job: the queued run belongs to a retired workflow', ['step' => $this->step, 'stage_id' => $this->stageId]);

            return;
        }

        [, $reason] = app($service)->execute($this->stageId, $this->claimToken);

        Log::info('planning stage job: the queued run ended', ['step' => $this->step, 'stage_id' => $this->stageId, 'reason' => Str::limit($reason, 300)]);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('planning stage job: the worker stopped the run', ['step' => $this->step, 'stage_id' => $this->stageId, 'exception' => $e]);

        app(PlanningStageStore::class)->finishFailed(
            $this->stageId,
            $this->claimToken,
            'Tiến trình chạy nền dừng: '.Str::limit($e?->getMessage() ?? 'không rõ lý do', 300).' — không tự gửi lại yêu cầu tính phí; bấm tạo lại nếu cần.',
        );
    }
}
