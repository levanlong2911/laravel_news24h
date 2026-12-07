<?php

namespace App\Services\Video;

use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Moto3D\Moto3DShotDraft;
use RuntimeException;

/**
 * What the screen "Tham chiếu 3D" shows, read only:
 * - page(): everything the page shows when it opens, in one request — the summary, the block of every shot, the block
 *   "Mô hình Moto 3D" and the block "Xem trước toàn timeline 3D" — so choosing a shot or opening a block reads nothing more;
 * - screen(): the summary alone — the timeline of the approved shot plan (Video3DTimelineService::timeline()), each shot with one
 *   state of the motion reference flow (STATES), the clip input each shot sends now (MotoClipSourceService::chosenReferences()) and
 *   the counts — which the page reads again after an action and while a run goes on.
 * A block read again after one of its actions has its own read service (MotionReferenceShotBlockService,
 * MotionReferenceTimelineBlockService, MotionReferenceModelBlockService).
 */
final class MotionReferenceScreenService
{
    /** @var array<string, array{0: string, 1: string}> the states of a shot in the order of the flow, each with its tone and its Vietnamese label */
    public const STATES = [
        'none' => ['mute', 'Chưa lập'],
        'running' => ['blue', 'Đang lập'],
        'proposed' => ['amber', 'Chờ duyệt'],
        'stale' => ['amber', 'Cần cập nhật'],
        'failed' => ['dg', 'Lỗi'],
        'approved' => ['blue', 'Đã duyệt — chưa có video'],
        'exporting' => ['blue', 'Đang xuất video'],
        'export_failed' => ['dg', 'Xuất video lỗi'],
        'exported' => ['ok', 'Đã có video'],
        'in_use' => ['ok', 'Đang dùng cho clip AI'],
    ];

    /** @var list<string> the states of a shot that has a motion reference video of its plan in use */
    public const WITH_VIDEO = ['exported', 'in_use'];

    /** @var array<string, array{0: string, 1: string}> an export of the plan in use asked after its newest video, by its status, with its tone and its Vietnamese label: shown beside a state that keeps the video it has */
    public const JOBS = [
        'queued' => ['blue', 'Đang chờ xuất lại'],
        'running' => ['blue', 'Đang xuất lại'],
        'failed' => ['dg', 'Lượt xuất mới lỗi'],
    ];

    /** @var list<string> the states and the export statuses the screen follows until they end: it reads its summary again while one of them is shown */
    public const RUNNING = ['running', 'exporting', 'queued'];

    /**
     * @param  Video3DTimelineService  $video3DTimelineService  the timeline of the approved shot plan with the 3D state of every shot
     * @param  MotoClipSourceService  $motoClipSourceService  the clip input each shot sends now
     * @param  VideoProjectRepositoryInterface  $videoProjectRepository  the title of the project
     * @param  MotionReferenceShotBlockService  $motionReferenceShotBlockService  the block of every shot, for page()
     * @param  MotionReferenceModelBlockService  $motionReferenceModelBlockService  the block "Mô hình Moto 3D", for page()
     * @param  MotionReferenceTimelineBlockService  $motionReferenceTimelineBlockService  the block "Xem trước toàn timeline 3D", for page()
     */
    public function __construct(
        private readonly Video3DTimelineService $video3DTimelineService,
        private readonly MotoClipSourceService $motoClipSourceService,
        private readonly VideoProjectRepositoryInterface $videoProjectRepository,
        private readonly MotionReferenceShotBlockService $motionReferenceShotBlockService,
        private readonly MotionReferenceModelBlockService $motionReferenceModelBlockService,
        private readonly MotionReferenceTimelineBlockService $motionReferenceTimelineBlockService,
    ) {}

    /**
     * Everything the page shows when it opens, in one chain of reads (ModelSheetService::readOnce()), so every approved source is
     * checked once for all of it:
     * 1. Video3DTimelineService::timeline(): the timeline of the approved shot plan, read once for the summary and the timeline block;
     * 2. summaryOf(): the summary of every shot (screen());
     * 3. MotionReferenceShotBlockService::blocks(): the block of every shot of that timeline;
     * 4. MotionReferenceModelBlockService::block(): the block "Mô hình Moto 3D";
     * 5. MotionReferenceTimelineBlockService::blockOf(): the block "Xem trước toàn timeline 3D" on the same timeline.
     *
     * @return array{screen: array<string, mixed>, shot_blocks: array<string, array<string, mixed>>, model_block: array<string, mixed>, timeline_block: array{timeline: array<string, mixed>, batch: array<string, mixed>}}
     */
    public function page(string $projectId): array
    {
        return ModelSheetService::readOnce(function () use ($projectId): array {
            $timeline = $this->video3DTimelineService->timeline($projectId);
            $screen = $this->summaryOf($projectId, $timeline);
            $shotBlocks = $this->motionReferenceShotBlockService->blocks($projectId, array_column($screen['shots'], 'shot_id'));
            $modelBlock = $this->motionReferenceModelBlockService->block($projectId);
            $timelineBlock = $this->motionReferenceTimelineBlockService->blockOf($projectId, $timeline);

            return ['screen' => $screen, 'shot_blocks' => $shotBlocks, 'model_block' => $modelBlock, 'timeline_block' => $timelineBlock];
        });
    }

    /**
     * The summary of the screen, read in one chain of reads (ModelSheetService::readOnce()), so every approved source is checked once.
     *
     * @return array{project: array{id: string, title: string}, supported: bool, error: ?string, format: array{width: int, height: int, fps: int}, total_ms: int, shots: list<array{shot_id: string, order: int, scene_id: ?string, purpose: ?string, start_ms: int, duration_ms: int, state: string, warnings: int, plan_revision: ?int, reason: ?string, export: ?array<string, mixed>, job: ?array{render_id: string, status: string, message: string}, chosen: ?string, chosen_newest: bool}>, counts: array<string, int>, with_video: int, complete: bool, busy: bool, clip_problem: ?string}
     * the shots in the order of the approved shot plan, each with its state (STATES), the newest finished export of its plan in use,
     * a newer export waiting, running or failed (JOBS), the export its AI clip is made from and whether that is the newest; the
     * counts by state; complete when every shot has a video; busy while a plan being made or an export the screen follows has not
     * ended; clip_problem when the clip inputs cannot be read
     */
    public function screen(string $projectId): array
    {
        return ModelSheetService::readOnce(fn (): array => $this->summaryOf($projectId, $this->video3DTimelineService->timeline($projectId)));
    }

    /**
     * @param  array<string, mixed>  $timeline  Video3DTimelineService::timeline()
     * @return array<string, mixed> screen() made from that timeline, inside its chain of reads
     */
    private function summaryOf(string $projectId, array $timeline): array
    {
        $clipProblem = null;

        try {
            $chosen = $this->motoClipSourceService->chosenReferences($projectId);
        } catch (RuntimeException $e) {
            $chosen = [];
            $clipProblem = $e->getMessage();
        }

        $shots = array_map(static fn (array $shot): array => [
            'shot_id' => (string) $shot['shot_id'],
            'order' => (int) $shot['order'],
            'scene_id' => $shot['scene_id'],
            'purpose' => $shot['purpose'] ?? null,
            'start_ms' => (int) $shot['offset_ms'],
            'duration_ms' => (int) ($shot['used_duration_ms'] ?? 0),
            'state' => self::state($shot, $chosen[$shot['shot_id']] ?? null),
            'warnings' => (int) ($shot['warnings'] ?? 0),
            'plan_revision' => $shot['plan']['revision'] ?? null,
            'reason' => $shot['reason']['message'] ?? null,
            'export' => $shot['export'],
            'job' => $shot['job'] ?? null,
            'chosen' => $chosen[$shot['shot_id']] ?? null,
            'chosen_newest' => ($chosen[$shot['shot_id']] ?? null) !== null && ($chosen[$shot['shot_id']] ?? null) === ($shot['export']['render_id'] ?? null),
        ], (array) $timeline['shots']);
        $counts = array_fill_keys(array_keys(self::STATES), 0);

        foreach ($shots as $shot) {
            $counts[$shot['state']]++;
        }

        $withVideo = count(array_filter($shots, static fn (array $shot): bool => in_array($shot['state'], self::WITH_VIDEO, true)));
        $preset = Video3DTaskSupport::preset((int) ($timeline['shots'][0]['plan']['fps'] ?? Moto3DShotDraft::FPS));

        return [
            'project' => ['id' => $projectId, 'title' => (string) ($this->videoProjectRepository->findProject($projectId)?->title ?? '')],
            'supported' => (bool) $timeline['supported'],
            'error' => $timeline['error'],
            'format' => ['width' => (int) ($preset['width'] ?? 0), 'height' => (int) ($preset['height'] ?? 0), 'fps' => (int) ($preset['fps'] ?? 0)],
            'total_ms' => (int) $timeline['total_ms'],
            'shots' => $shots,
            'counts' => $counts,
            'with_video' => $withVideo,
            'complete' => $shots !== [] && $withVideo === count($shots),
            'busy' => array_filter($shots, static fn (array $shot): bool => in_array($shot['state'], self::RUNNING, true) || in_array($shot['job']['status'] ?? null, self::RUNNING, true)) !== [],
            'clip_problem' => $clipProblem,
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of Video3DTimelineService::timeline()
     * @param  ?string  $chosen  the export the AI clip of the shot is made from
     * @return string the state of the shot in the flow (a key of STATES): in use when its AI clip is made from any finished video of its plan in use, a video, an export of an approved plan without one waiting, running or failed, an approved plan without one, else where the planning stands
     */
    public static function state(array $shot, ?string $chosen): string
    {
        $ready = (bool) ($shot['ready'] ?? false);
        $job = $shot['job']['status'] ?? null;

        return match (true) {
            $ready && $chosen !== null && in_array($chosen, (array) ($shot['finished'] ?? []), true) => 'in_use',
            $ready && ($shot['export'] ?? null) !== null => 'exported',
            $ready && in_array($job, ['queued', 'running'], true) => 'exporting',
            $ready && $job === 'failed' => 'export_failed',
            $ready => 'approved',
            ($shot['reason']['code'] ?? null) === 'no_plan' => 'none',
            ($shot['reason']['code'] ?? null) === 'stale' => 'stale',
            ($shot['reason']['code'] ?? null) === 'not_approved' => match ($shot['latest_status'] ?? null) {
                'running', 'draft' => 'running',
                'failed' => 'failed',
                default => 'proposed',
            },
            default => 'failed',
        };
    }
}
