<?php

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Models\Video3DShotPlan;
use App\Models\VideoProject;
use App\Models\VideoRender;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto3D\Moto3DFilmShotSource;
use App\Video\Moto3D\Moto3DShotDraft;
use RuntimeException;

/**
 * The list of the screen "Tham chiếu 3D", read only: screen() shows the shots of the approved shot plan, each with one state of the
 * motion reference flow (STATES), from the rows of one query (Video3DShotPlanRepositoryInterface::motionReferenceRows()). The page
 * opens with it and reads it again after an action and while a run goes on. Everything else the screen shows is read when it is
 * asked for: the shot shown (MotionReferenceShotBlockService), the 3D model (MotionReferenceModelBlockService) and the whole timeline
 * (MotionReferenceTimelineBlockService).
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

    public function __construct(private readonly Video3DShotPlanRepositoryInterface $video3DShotPlanRepository) {}

    /**
     * @return array{project: array{id: string, title: string}, supported: bool, error: ?string, format: array{width: int, height: int, fps: int}, total_ms: int, shots: list<array{shot_id: string, order: int, scene_id: ?string, purpose: ?string, start_ms: int, duration_ms: int, state: string, warnings: int, plan_revision: ?int, reason: ?string, export: ?array<string, mixed>, job: ?array{render_id: string, status: string, message: string}, chosen: ?string, chosen_newest: bool}>, counts: array<string, int>, with_video: int, complete: bool, busy: bool, clip_problem: ?string}
     * the shots in the order of the approved shot plan, each with its state (STATES), the newest finished export of its plan in use,
     * a newer export waiting, running or failed (JOBS), the export its AI clip is made from and whether that is the newest; the
     * counts by state; complete when every shot has a video; busy while a plan being made or an export the screen follows has not
     * ended; clip_problem when the clip inputs cannot be read
     */
    public function screen(string $projectId): array
    {
        $offline = Video3DTaskSupport::offline();
        $rows = $offline === null ? $this->video3DShotPlanRepository->motionReferenceRows($projectId) : [];

        return self::summaryFromRows($projectId, $rows, $offline);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  Video3DShotPlanRepositoryInterface::motionReferenceRows()
     * @param  ?string  $offline  why the 3D module cannot be read on this machine, null when it can
     * @return array<string, mixed> screen() of those rows
     */
    public static function summaryFromRows(string $projectId, array $rows, ?string $offline = null): array
    {
        $project = self::json($rows[0]['project'] ?? null);
        $error = $offline ?? self::problemOf($project);
        $execution = null;
        $clipProblem = null;

        try {
            $execution = $error === null ? MotoClipSourceService::executionOf(new VideoProject(['metadata_json' => [MotoPipelineRelease::KEY => $project['release']]])) : null;
        } catch (RuntimeException $e) {
            $clipProblem = $e->getMessage();
        }

        $shots = [];
        $cursor = 0;

        foreach ($error === null ? $rows : [] as $row) {
            if ($row['shot_id'] === null) {
                continue;
            }

            $shot = self::shotOf($row, $cursor, (array) $project['shots_selection'], $execution);
            $cursor += $shot['duration_ms'];
            $shots[] = $shot;
        }

        $counts = array_fill_keys(array_keys(self::STATES), 0);

        foreach ($shots as $shot) {
            $counts[$shot['state']]++;
        }

        $withVideo = count(array_filter($shots, static fn (array $shot): bool => in_array($shot['state'], self::WITH_VIDEO, true)));
        $fps = $shots !== [] && $rows[0]['is_selected'] ? (self::json($rows[0]['plan_json'])['output']['fps'] ?? Moto3DShotDraft::FPS) : Moto3DShotDraft::FPS;
        $preset = Video3DTaskSupport::preset((int) $fps);

        return [
            'project' => ['id' => $projectId, 'title' => (string) ($project['title'] ?? '')],
            'supported' => $error === null,
            'error' => $error,
            'format' => ['width' => (int) ($preset['width'] ?? 0), 'height' => (int) ($preset['height'] ?? 0), 'fps' => (int) ($preset['fps'] ?? 0)],
            'total_ms' => $cursor,
            'shots' => $shots,
            'counts' => $counts,
            'with_video' => $withVideo,
            'complete' => $shots !== [] && $withVideo === count($shots),
            'busy' => array_filter($shots, static fn (array $shot): bool => in_array($shot['state'], self::RUNNING, true) || in_array($shot['job']['status'] ?? null, self::RUNNING, true)) !== [],
            'clip_problem' => $clipProblem,
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  ready, export, finished, job, reason and latest_status of a shot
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

    /**
     * One shot of the list, judged by the rules of the timeline (Video3DTimelineService::reason(), exportsOf()) and of the clip
     * settings (MotoClipSourceService::chosenReference()).
     *
     * @param  array<string, mixed>  $row
     * @param  int  $cursor  the length of the shots before it: where the shot starts when its plan does not say
     * @param  array<string, mixed>  $token  the token of the approved shot plan
     * @param  ?array<string, mixed>  $execution  MotoClipSourceService::executionOf() of the project
     * @return array<string, mixed>
     */
    private static function shotOf(array $row, int $cursor, array $token, ?array $execution): array
    {
        $shotId = (string) $row['shot_id'];
        $duration = $row['film_duration_ms'] ?? $row['used_duration_ms'] ?? $row['render_duration_ms'];
        $revision = $row['plan_id'] === null ? null : self::planOf($row);
        $plan = $row['is_selected'] ? $revision : null;
        $latest = $plan === null ? $revision : null;
        $model = $plan === null || $row['model_id'] === null ? null : self::modelOf($row);
        $reason = Video3DTimelineService::reason($shotId, $plan, $latest, $model, $token, (int) $row['used_start_ms'], $duration === null ? null : (int) $duration);
        $exports = $reason === null ? Video3DTimelineService::exportsOf($plan, array_map(self::exportOf(...), self::json($row['exports']))) : ['export' => null, 'finished' => [], 'job' => null];
        $chosen = $execution === null ? null : MotoClipSourceService::chosenReference(self::json($row['clip_input']), $execution);
        $shot = ['ready' => $reason === null, 'reason' => $reason, 'latest_status' => $latest?->status] + $exports;

        return [
            'shot_id' => $shotId,
            'order' => (int) $row['position'],
            'scene_id' => $row['scene_id'],
            'purpose' => $row['purpose'],
            'start_ms' => (int) ($row['film_start_ms'] ?? $cursor),
            'duration_ms' => max(0, (int) $duration),
            'state' => self::state($shot, $chosen),
            'warnings' => count(Video3DShotService::referenceWarnings(self::json($row['validation_json']))),
            'plan_revision' => $plan === null ? null : (int) $plan->revision,
            'reason' => $reason['message'] ?? null,
            'export' => $exports['export'],
            'job' => $exports['job'],
            'chosen' => $chosen,
            'chosen_newest' => $chosen !== null && $chosen === ($exports['export']['render_id'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $project  the project of the first row
     * @return ?string why the approved shot plan of the project cannot be shown, null when it can
     */
    private static function problemOf(array $project): ?string
    {
        $plan = (array) ($project['plan'] ?? []);
        $film = MotoShotFilmSource::isPlan($plan);
        $problem = ShotSourceService::selectionProblem($project['shots_selection'] ?? null, $project['stage_id'] ?? null, $project['stage_hash'] ?? null, (array) ($project['stage_scenes'] ?? []), $project['scenes_selection'] ?? null, $film);

        if ($problem !== null) {
            return 'Chưa có kế hoạch shot đã duyệt để dựng timeline: '.$problem;
        }

        return $film ? Moto3DFilmShotSource::profileProblem($plan) : null;
    }

    /** @return Video3DShotPlan the plan of the row with what the rules read of it */
    private static function planOf(array $row): Video3DShotPlan
    {
        return (new Video3DShotPlan)->setRawAttributes([
            'id' => $row['plan_id'],
            'shot_id' => $row['shot_id'],
            'revision' => $row['plan_revision'],
            'status' => $row['plan_status'],
            'plan_sha256' => $row['plan_sha256'],
            'plan_json' => $row['plan_json'],
        ]);
    }

    /** @return Video3DModel the 3D model the plan of the row pins, with what the rules read of it */
    private static function modelOf(array $row): Video3DModel
    {
        return (new Video3DModel)->setRawAttributes([
            'id' => $row['model_id'],
            'revision' => $row['model_revision'],
            'status' => $row['model_status'],
            'model_sha256' => $row['model_sha256'],
            'manifest_json' => $row['model_has_manifest'] ? '[true]' : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $export  an export of the row, by the columns of its render
     * @return array<string, mixed> Video3DRenderService::progressOf() of that export
     */
    private static function exportOf(array $export): array
    {
        return Video3DRenderService::progressOf((new VideoRender)->setRawAttributes($export));
    }

    /** @return array<array-key, mixed> a JSON part of a row, empty for none */
    private static function json(mixed $value): array
    {
        return (array) json_decode((string) $value, true);
    }
}
