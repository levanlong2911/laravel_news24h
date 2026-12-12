<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Jobs\Video\Export3DReferenceJob;
use App\Models\Video3DModel;
use App\Models\Video3DShotPlan;
use App\Models\VideoRender;
use App\Models\VideoShot;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderAttemptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Concept\Support\Clock;
use App\Video\Moto\MotionReferenceApprovals;
use App\Video\Moto\MotoContract;
use App\Video\Moto3D\Moto3DAssetCatalog;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto3D\Moto3DCameraCheck;
use App\Video\Moto3D\Moto3DCharacterBody;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\Moto3DExportRunner;
use App\Video\Moto3D\Moto3DProcessLauncher;
use App\Video\Moto3D\Moto3DPropCatalog;
use App\Video\Moto3D\Moto3DRenderPolicy;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DShotSource;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DTolerances;
use App\Video\Queue\VideoQueues;
use App\Video\Render\Attempts\RenderAttemptService;
use App\Video\Render\Claims\RenderClaimLostException;
use App\Video\Render\Claims\RenderClaimService;
use App\Video\Render\Claims\RenderLeaseService;
use App\Video\Render\DTO\RenderAttemptUsage;
use App\Video\Render\Enums\RenderFailureClass;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\RenderCheckpointService;
use App\Video\Render\RenderDispatchService;
use App\Video\Render\RenderFailureService;
use App\Video\Render\Video\SceneClipDispatchService;
use App\Video\Render\Video\SceneShotFactory;
use App\Video\Render\Video\VideoRenderExecutionService;
use App\Video\Render\VideoProviderCheckpointService;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Export and lifecycle of the 3D "Video tham chiếu chuyển động" of one shot, and of the GLB and check views of a 3D model.
 *
 * A shot export is ONE video_renders row of execution purpose motion_reference and provider PROVIDER on the video_shots row of
 * the shot. Its request pins the approved 3D shot plan and its 3D model (id, revision, hash and the whole document), the preset
 * and the renderer version (hash of the JS engine, the executor and the capture view, and the three.js revision); the same plan,
 * preset and renderer reuse the running or finished row (double click). The HTTP request only validates, makes the row and starts
 * a hidden background `php artisan video:3d-export {render}` (or, with the video queue on, Export3DReferenceJob on the ffmpeg lane);
 * run() is the one executor: headless Chrome renders every frame n at n*1000/fps ms on the signed capture page of the row, FFmpeg
 * writes H.264 yuv420p with no audio, ffprobe and a full decode check it against the pinned media policy, and the checkpoint
 * stores it. Progress by stage and frame and a heartbeat live on the row; cancel(), a lost process and a timeout always end it
 * with a concrete reason. The row is never a film clip: it never marks a shot ready nor changes the clip in use.
 * Before a row is made the click checks what it is about to pin: the documents of the model and of the plan pass the gate of
 * the runtime contract (documentProblem()), and the approved sources of the shot and of the model are read again and compared
 * with the fingerprints the records pinned (sourceChange(), the strict check) — records behind their sources are marked as
 * needing an update and nothing is exported from them. approval() answers Phase 10 from the pins alone for a page, and with
 * that same strict check when a person chooses the reference as the input of a clip or sends the clip.
 */
final class Video3DRenderService implements MotionReferenceApprovals
{
    /** @var string the provider of a motion reference row: this machine, no provider */
    public const PROVIDER = 'moto3d_local';

    /** @var string the renderer the row names as its model; v2 plays the execution of a plan beside the plan */
    public const RENDERER = 'moto3d-export-v2';

    /** @var string what a renderer must support to play a request that pins an execution (CONTRACT §2) */
    public const EXECUTION_SUPPORT = 'execution-v1';

    /** @var list<string> what this renderer plays beyond a plan, named in rendererVersion() and in the request it pins */
    public const SUPPORTS = [self::EXECUTION_SUPPORT];

    /** @var string the format of the check report the capture writes and the row keeps */
    public const REPORT = 'moto-3d-shot-report-v1';

    /** @var string failure code of a request that pins an execution the executor cannot play: no document, a document off its hash, a renderer without the support, or no check report */
    public const RUNTIME_UNSUPPORTED = 'execution.runtime_unsupported';

    /** @var string failure code of a capture whose checks of the execution failed: nothing is encoded */
    public const CHECKS_FAILED = 'execution.checks_failed';

    /** @var string failure code of a capture that pinned a seek check and finished without its whole result (Moto3DExportRunner::seekCheck failed): nothing is encoded */
    public const SEEK_CHECK_FAILED = 'export.seek_check_failed';

    /** @var string the set of the asset store an export pins the assets of (Moto3DAssetCatalog) */
    public const ASSET_SET = Moto3DAssetCatalog::MOTO_SET;

    /** @var string failure code of a capture page that refused a pinned asset when the files hold again at the check after it */
    public const ASSET_CHECK_FAILED = 'asset.check_failed';

    /** @var string what the request of an export names itself */
    public const KIND = 'moto3d_motion_reference';

    /** @var string the format of the request */
    public const FORMAT = 'moto3d-export-request-v1';

    /** @var string the format of the progress kept on the row (provider_last_poll_response_json) */
    public const PROGRESS = 'moto3d-export-progress-v1';

    /** @var string the worker id of the executor */
    public const WORKER = 'moto3d:export';

    /** @var string the name the screen gives the video */
    public const LABEL = 'Video tham chiếu chuyển động';

    /** @var list<string> the statuses of an export that has ended: its progress stops being followed */
    public const ENDED = ['succeeded', 'failed', 'cancelled'];

    /** @var string failure code of a cancelled export */
    public const CANCELLED = 'cancelled';

    /** @var string failure code of an export whose process stopped without finishing */
    public const WORKER_LOST = 'moto3d_worker_lost';

    /** @var string failure code of an export whose process never started */
    public const NOT_STARTED = 'moto3d_not_started';

    /** @var string failure code of an export that ran out of time */
    public const TIMED_OUT = 'moto3d_timeout';

    /** @var string the idempotency key prefix of an export row; the key is at most 64 characters */
    private const KEY_PREFIX = 'm3d:';

    /** @var string the name of the cancel request file inside the work directory of a render */
    private const CANCEL_FILE = 'cancel.request';

    /** @var array<string, int> the share of the progress bar each stage starts at */
    private const PERCENT = ['queued' => 0, 'launch' => 1, 'load' => 2, 'frames' => 5, 'state' => 85, 'report' => 86, 'close' => 86, 'encode' => 88, 'probe' => 95, 'store' => 98, 'done' => 100];

    /** @var array<string, string> what the screen says for each stage */
    private const STAGE_TEXT = [
        'queued' => 'Đang chờ tiến trình xuất bắt đầu',
        'launch' => 'Đang mở Chrome headless',
        'load' => 'Đang tải mô hình và kế hoạch 3D',
        'frames' => 'Đang dựng khung',
        'state' => 'Đang ghi trạng thái cuối shot',
        'report' => 'Đang ghi báo cáo kiểm và ảnh kiểm tra',
        'close' => 'Đang đóng Chrome',
        'encode' => 'Đang ghép MP4 (H.264)',
        'probe' => 'Đang kiểm tra file (ffprobe + giải mã thử)',
        'store' => 'Đang lưu file',
    ];

    /** @var ?array<string, mixed> */
    private static ?array $renderer = null;

    private ?string $unavailable = null;

    private bool $gateRead = false;

    public function __construct(
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoRenderAttemptRepositoryInterface $renderAttempts,
        private readonly VideoShotRepositoryInterface $shots,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly Video3DModelRepositoryInterface $models,
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly Moto3DShotSource $shotSources,
        private readonly SceneShotFactory $factory,
        private readonly RenderDispatchService $dispatch,
        private readonly RenderClaimService $claims,
        private readonly RenderLeaseService $lease,
        private readonly RenderAttemptService $attempts,
        private readonly VideoProviderCheckpointService $checkpoints,
        private readonly RenderCheckpointService $checkpoint,
        private readonly RenderFailureService $failures,
        private readonly VideoRenderExecutionService $execution,
        private readonly Moto3DExportRunner $runner,
        private readonly Moto3DProcessLauncher $launcher,
        private readonly FilesystemFactory $storage,
        private readonly Clock $clock,
        private readonly Video3DSourceService $sources,
        private readonly Video3DShotService $video3DShotService,
    ) {}

    /**
     * Starts the export of the motion reference video of an approved 3D shot plan, or returns the row that already exports or
     * exported the same plan with the same preset and renderer; for a plan stored as a diagnostic (Video3DShotService::contentOf())
     * only a row still exporting is returned, a finished file of it is never reused. Nothing is rendered inside the request.
     *
     * @param  string  $shotPlanId  a video_3d_shot_plans id of the project
     * @param  string  $operationId  the uuid of the click, kept on the row
     * @param  ?string  $baseUrl  scheme and host the executor opens the capture page on; null takes the host of the current request when it is this server, else video.moto3d.capture_base_url
     * @param  bool  $requireExecution  whether the export is of the full mode, which plays only a plan with a valid execution (§10): a plan without one is refused, never exported as a plan alone. A plan with an execution always pins it, whatever this says
     * @return array<string, mixed> progress() of the row, plus reused: whether an existing row was returned
     *
     * @throws RuntimeException in Vietnamese when the plan or model is not approved, does not match the approved shot plan, the preset or the length limit, the machine lacks a tool, or too many exports run for the project; nothing was made. Also when the approved sources of the shot or of the 3D model, read again at this click (the strict check, sourceChange()), are no longer the ones the plan and the model pinned: the message names what changed and those records are marked as needing an update. And when the manifest of the model or the document of the plan does not pass the checks of the runtime contract (documentProblem()), or the execution of the plan does not pass its gate or is missing while required (executionProblem()): the message lists the problems
     */
    public function export(string $projectId, string $shotPlanId, string $operationId, ?string $requesterId = null, ?string $baseUrl = null, bool $requireExecution = false): array
    {
        $this->requireAvailable();

        if (! Str::isUuid($operationId)) {
            throw new RuntimeException('Mã thao tác không hợp lệ — tải lại trang.');
        }

        $plan = $this->plans->findForProject($projectId, $shotPlanId) ?? throw new RuntimeException('Không tìm thấy kế hoạch 3D này trong dự án.');
        $model = $this->models->findForProject($projectId, (string) $plan->model_id) ?? throw new RuntimeException('Kế hoạch 3D của shot '.$plan->shot_id.' không còn mô hình 3D mà nó dựa vào.');

        if (($problem = $this->planProblem($plan, $model)) !== null) {
            throw new RuntimeException($problem);
        }

        if (($invalid = self::documentProblem($plan, $model)) !== null) {
            throw new RuntimeException($invalid);
        }

        if (($invalid = self::executionProblem($plan, $model, $requireExecution)) !== null) {
            throw new RuntimeException($invalid);
        }

        $current = $this->sources->forShot($projectId, (string) $plan->shot_id);
        $assets = self::assetPins($plan, $current);

        if (($tools = $this->runner->problem()) !== null) {
            throw new RuntimeException('Máy này chưa xuất được video 3D: '.$tools.' — chưa có gì được tạo.');
        }

        if (VideoQueues::enabled() && ($queue = VideoQueues::problem(Export3DReferenceJob::seconds())) !== null) {
            throw new RuntimeException('Chưa nhận lượt xuất video 3D: '.$queue);
        }

        if (($changed = $this->sourceChange($projectId, $plan, $model, $current)) !== null) {
            $this->markStale($changed['stale']);

            throw new RuntimeException($changed['message'].' Chưa xuất video.');
        }

        $approved = $this->shotSources->approved($projectId);
        $token = (array) ($plan->plan_json['sources']['shot_token'] ?? []);

        if (($token['stage_id'] ?? null) !== $approved['stage_id'] || ! hash_equals((string) $approved['token']['content_hash'], (string) ($token['content_hash'] ?? ''))) {
            throw new RuntimeException('Kế hoạch 3D của shot '.$plan->shot_id.' dựa trên một kế hoạch shot khác bản đang duyệt — cập nhật kế hoạch 3D trước khi xuất video.');
        }

        $rows = array_values((array) ($approved['plan']['shots'] ?? []));
        $index = collect($rows)->search(static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === $plan->shot_id);

        if ($index === false) {
            throw new RuntimeException('Shot '.$plan->shot_id.' không còn trong kế hoạch shot đã duyệt.');
        }

        $json = Moto3DStructure::encode($this->request($projectId, $plan, $model, $assets, (array) (Moto3DCameraCheck::sourceContext((array) $rows[$index])['people'] ?? [])));
        $hash = hash('sha256', $json);
        $codes = array_values(array_filter(array_map(static fn (mixed $row): ?string => is_array($row) ? ($row['id'] ?? null) : null, $rows)));
        $baseUrl = $this->baseUrl($baseUrl);
        $this->recoverStale();

        $diagnostic = Video3DShotService::contentOf($plan) !== [];

        [$render, $reused] = DB::transaction(function () use ($projectId, $plan, $approved, $rows, $index, $codes, $json, $hash, $operationId, $requesterId, $baseUrl, $diagnostic): array {
            $this->projects->lockProject($projectId);
            $shot = $this->motionShot($projectId, $approved, (int) $approved['revision'], (array) $rows[$index], (int) $index + 1);
            $same = $this->renders->findMotionReferencesOfShot((string) $shot->id)->filter(static fn (VideoRender $row): bool => hash_equals((string) $row->request_hash, $hash));
            $live = $same->first(static fn (VideoRender $row): bool => ! in_array($row->execution_status, [RenderStatus::FAILED, RenderStatus::CANCELLED], true) && ! ($diagnostic && $row->isTerminal()));

            if ($live !== null) {
                return [$live, true];
            }

            $shotIds = $this->shots->findMotoClipShots($projectId, null, $codes)->pluck('id')->all();
            $open = $this->renders->findMotionReferencesOfShots($shotIds)->filter(static fn (VideoRender $row): bool => ! $row->isTerminal())->count();
            $limit = max(1, (int) config('video.moto3d.max_concurrent_per_project'));

            if ($open >= $limit) {
                throw new RuntimeException("Dự án đang có {$open} lượt xuất Video tham chiếu chuyển động chưa xong (tối đa {$limit}) — chờ xong rồi xuất tiếp; chưa có gì được tạo.");
            }

            $render = $this->dispatch->create(
                sessionId: null,
                assetId: (string) $plan->id,
                provider: self::PROVIDER,
                model: self::RENDERER,
                idempotencyKey: self::KEY_PREFIX.substr($hash, 0, 52).':'.($same->count() + 1),
                requestJson: $json,
                requestHash: $hash,
                canonicalRevisionId: '',
                canonicalHash: '',
                projectionHash: '',
                constraintSetHash: '',
                promptSpecHash: '',
                providerPromptPlanHash: '',
                promptHash: hash('sha256', ''),
                maxAttempts: 1,
                renderKind: 'video',
                shotId: (string) $shot->id,
                executionPurpose: SceneClipDispatchService::PURPOSE_MOTION_REFERENCE,
            );
            $this->renders->saveRender($render, ['request_json' => ['operation_id' => $operationId, 'requested_by' => $requesterId, 'base_url' => $baseUrl, 'shot_plan_id' => (string) $plan->id]]);

            if (VideoQueues::enabled()) {
                Export3DReferenceJob::dispatch((string) $render->id, $baseUrl)
                    ->onConnection(VideoQueues::CONNECTION)
                    ->onQueue(VideoQueues::name(VideoQueues::FFMPEG, $requesterId))
                    ->beforeCommit();
            }

            return [$render, false];
        }, attempts: 3);

        if (! VideoQueues::enabled() && $render->execution_status === RenderStatus::QUEUED) {
            $this->launch((string) $render->id, $projectId, $baseUrl);
        }

        return $this->progressOf($this->renders->refreshRender($render)) + ['reused' => $reused];
    }

    /**
     * @return array{render_id: string, label: string, shot_id: ?string, plan: ?array<string, mixed>, model: ?array<string, mixed>, execution: ?array{plan_id: string, sha256: string}, report: ?array<string, mixed>, status: string, execution_status: string, stage: string, frame: int, frames: int, percent: int, message: string, heartbeat_at: ?string, started_at: ?string, finished_at: ?string, created_at: ?string, error: ?array{code: string, message: string}, artifact: ?array<string, mixed>} the state of one export as the screen polls it; a lost process or a timeout is closed first, so it never stays running
     *
     * @throws RuntimeException when the render is not a motion reference of the project
     */
    public function progress(string $projectId, string $renderId): array
    {
        $render = $this->ownedRender($projectId, $renderId);

        if (! $render->isTerminal()) {
            $this->recoverStale([$renderId]);
            $render = $this->renders->refreshRender($render);
        }

        return $this->progressOf($render);
    }

    /**
     * @param  string  $shotId  the shot of the approved shot plan, SCnn_SHnn
     * @return list<array<string, mixed>> progress() of every export of the shot, newest first (history)
     */
    public function historyOfShot(string $projectId, string $shotId): array
    {
        return $this->historyOfShots($projectId, [$shotId])[$shotId];
    }

    /**
     * The export history of several shots read together, in two queries whatever their number:
     * 1. every revision of those shots (findMotoClipShots());
     * 2. every motion reference export of those revisions, newest first (findMotionReferencesOfShots());
     * then grouped by shot in memory, each list keeping the order of the query.
     *
     * @param  list<string>  $shotIds  shots of the approved shot plan, SCnn_SHnn
     * @return array<string, list<array<string, mixed>>> by shot id, progress() of every export of the shot, newest first; an empty
     * list for a shot without exports, and for every shot while the 3D module is unavailable
     */
    public function historyOfShots(string $projectId, array $shotIds): array
    {
        $histories = array_fill_keys($shotIds, []);

        if ($this->unavailable() !== null || $shotIds === []) {
            return $histories;
        }

        $shotIdByRevision = $this->shots->findMotoClipShots($projectId, null, $shotIds)
            ->mapWithKeys(static fn (VideoShot $revision): array => [(string) $revision->id => (string) $revision->shot_code])
            ->all();

        foreach ($this->renders->findMotionReferencesOfShots(array_keys($shotIdByRevision)) as $render) {
            $shotId = $shotIdByRevision[(string) $render->shot_id] ?? null;

            if ($shotId !== null) {
                $histories[$shotId][] = $this->progressOf($render);
            }
        }

        return $histories;
    }

    /**
     * The guard of an action of the block of one shot: the export the URL names must be an export of the shot the URL names (the
     * shot its request pinned, shot.id), so an action of one shot never cancels an export of another shot of the same project.
     *
     * @throws RuntimeException when the export is not an export of the project (ownedRender())
     * @throws ModelNotFoundException when it is an export of another shot
     */
    public function requireExportOfShot(string $projectId, string $shotId, string $renderId): void
    {
        $render = $this->ownedRender($projectId, $renderId);
        $spec = json_decode((string) $render->render_request_json, true);

        if ((string) ($spec['shot']['id'] ?? '') !== $shotId) {
            throw (new ModelNotFoundException())->setModel(VideoRender::class, [$renderId]);
        }
    }

    /**
     * Cancels an export: the row ends as cancelled at once, whatever its process does, and the process, which watches its row and
     * a cancel file in its own directory, stops its own Chrome and FFmpeg and removes its directory. An ended row is left as it is.
     *
     * @return array<string, mixed> progress() of the row
     */
    public function cancel(string $projectId, string $renderId): array
    {
        $render = $this->ownedRender($projectId, $renderId);

        DB::transaction(function () use ($renderId): void {
            $locked = $this->renders->lockMotionReference($renderId);

            if ($locked !== null && ! $locked->isTerminal()) {
                $this->close($locked, RenderStatus::CANCELLED, self::CANCELLED, 'Đã huỷ theo yêu cầu — không có file nào được dùng.');
            }
        }, attempts: 3);

        $dir = $this->workDir($projectId, $renderId);

        if (is_dir($dir)) {
            @file_put_contents($dir.DIRECTORY_SEPARATOR.self::CANCEL_FILE, (string) time());
        }

        return $this->progressOf($this->renders->refreshRender($render));
    }

    /**
     * Ends every export whose process is gone: a lease that ran out (no heartbeat), a row that never started within the start
     * window, and a run over its total time. Each gets a concrete reason in Vietnamese; nothing is retried.
     *
     * @param  list<string>  $renderIds  only these renders; empty for every stale one, up to $limit
     * @return int how many exports were ended
     */
    public function recoverStale(array $renderIds = [], int $limit = 50): int
    {
        if ($this->unavailable() !== null) {
            return 0;
        }

        $now = $this->clock->now();
        $timeouts = (array) config('video.moto3d.timeouts');
        $startWindow = VideoQueues::enabled() ? (int) $timeouts['queue_wait_seconds'] : (int) $timeouts['start_seconds'];
        $ids = $this->renders->findStaleMotionReferenceIds($now, $now->modify('-'.$startWindow.' seconds'), $limit)->map(static fn (mixed $id): string => (string) $id)->all();
        $ids = $renderIds === [] ? $ids : array_values(array_unique([...array_intersect($ids, $renderIds), ...$renderIds]));
        $count = 0;

        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id, $now, $startWindow, $timeouts): int {
                $render = $this->renders->lockMotionReference($id);

                if ($render === null || $render->isTerminal() || $render->provider !== self::PROVIDER) {
                    return 0;
                }

                $progress = (array) ($render->provider_last_poll_response_json ?? []);
                $where = $this->stageText($progress);
                $total = (int) $timeouts['total_seconds'] + (int) $timeouts['encode_seconds'] + 120;
                $leaseOver = $render->lease_expires_at !== null && $render->lease_expires_at->getTimestamp() < $now->getTimestamp();
                $neverStarted = $render->lease_expires_at === null && $render->execution_status === RenderStatus::QUEUED
                    && $render->created_at !== null && $render->created_at->getTimestamp() < $now->getTimestamp() - $startWindow;
                $overTime = $render->execution_started_at !== null && $render->execution_started_at->getTimestamp() < $now->getTimestamp() - $total;

                [$code, $message] = match (true) {
                    $neverStarted => [self::NOT_STARTED, 'Tiến trình xuất video không bắt đầu sau '.$startWindow.' giây'.(VideoQueues::enabled() ? ' trong hàng đợi video' : '').' — kiểm tra php, Node và Chrome trên máy chủ (video:3d-export) rồi bấm Xuất lại.'],
                    $leaseOver => [self::WORKER_LOST, 'Tiến trình xuất video dừng giữa chừng lúc '.$where.'; nhịp tim cuối '.($render->heartbeat_at?->format('H:i:s') ?? 'không có').' UTC — không có file nào được dùng, bấm Xuất lại.'],
                    $overTime => [self::TIMED_OUT, 'Xuất video quá '.$total.' giây (đang '.$where.') — đã dừng, không có file nào được dùng.'],
                    default => [null, null],
                };

                if ($code === null) {
                    return 0;
                }

                $this->close($render, RenderStatus::FAILED, $code, $message);

                return 1;
            }, attempts: 3);
        }

        return $count;
    }

    /**
     * Closes a row whose queued job failed without finishing it (Export3DReferenceJob::failed()).
     */
    public function abandon(string $renderId, string $reason): void
    {
        DB::transaction(function () use ($renderId, $reason): void {
            $render = $this->renders->lockMotionReference($renderId);

            if ($render !== null && ! $render->isTerminal()) {
                $this->close($render, RenderStatus::FAILED, self::WORKER_LOST, Str::limit('Tiến trình xuất video dừng giữa chừng: '.$reason, 1000));
            }
        }, attempts: 3);
    }

    /**
     * The executor, the same from the background command and from the queue job: it takes the row once, renders the frames in
     * headless Chrome on the signed capture page, encodes and checks the MP4 and stores it. Every outcome ends the row.
     *
     * @param  ?string  $baseUrl  where the capture page is opened; null takes the one the click recorded, else the configured one
     * @return array{0: bool, 1: string} [$ok, $reason]: succeeded, or why not — not_motion_reference, not_claimable (another run took it, or it was cancelled), cancelled, lease_lost, or the failure code written to the row
     */
    public function run(string $renderId, ?string $baseUrl = null): array
    {
        if ($this->unavailable() !== null) {
            return [false, 'disabled'];
        }

        $render = $this->renders->findMotionReference($renderId);

        if ($render === null || $render->provider !== self::PROVIDER || $render->render_kind !== 'video') {
            return [false, 'not_motion_reference'];
        }

        $claim = $this->claims->claimMotionReferenceById($renderId, self::WORKER, max(30, (int) config('video.moto3d.lease_seconds')));

        if ($claim === null) {
            return [false, 'not_claimable'];
        }

        $token = $claim->claimToken;
        $spec = json_decode($claim->renderRequestJson, true);
        $projectId = is_array($spec) ? (string) ($spec['project_id'] ?? '') : '';
        $dir = null;
        $watch = ['stage' => 'load', 'frame' => 0, 'frames' => 0, 'stop' => null, 'beat' => microtime(true), 'written' => 0.0, 'started' => microtime(true), 'log' => [], 'chrome' => null];

        try {
            $renderer = self::rendererVersion();
            $blocked = match (true) {
                ! is_array($spec) => 'render_request_json hỏng',
                ! hash_equals($claim->requestHash, hash('sha256', $claim->renderRequestJson)) => 'request hash lệch',
                ($spec['kind'] ?? null) !== self::KIND || ($spec['format'] ?? null) !== self::FORMAT || ! Str::isUuid($projectId) => 'yêu cầu không phải của bộ xuất '.self::RENDERER,
                ($spec['renderer']['sha256'] ?? null) !== $renderer['sha256'] => 'bộ dựng 3D đã đổi từ lúc bấm xuất (ghim '.substr((string) ($spec['renderer']['sha256'] ?? ''), 0, 12).', hiện '.substr($renderer['sha256'], 0, 12).') — bấm Xuất lại để ghim bản mới',
                ! Moto3DEnvironmentCatalog::knows($spec['catalog_sha256'] ?? null) => 'thư viện bối cảnh 3D đã đổi từ lúc bấm xuất (ghim '.substr((string) ($spec['catalog_sha256'] ?? ''), 7, 12).', hiện '.substr(Moto3DEnvironmentCatalog::sha256(), 7, 12).') — kế hoạch 3D ghim bản cũ, lập lại kế hoạch rồi xuất',
                default => null,
            };

            if ($blocked !== null) {
                return $this->fail($renderId, $token, RenderFailureClass::INVALID_REQUEST, 'precondition_failed', 'Không xuất được: '.$blocked.'.');
            }

            if (($refused = self::executionRefusal($spec, $renderer)) !== null) {
                return $this->fail($renderId, $token, $refused[0] === self::RUNTIME_UNSUPPORTED ? RenderFailureClass::UNSUPPORTED_CAPABILITY : RenderFailureClass::INVALID_REQUEST, $refused[0], 'Không xuất được: '.$refused[1].'.');
            }

            if (($refused = self::assetRefusal($spec)) !== null) {
                return $this->fail($renderId, $token, $refused[0], $refused[1], $refused[2]);
            }

            if (($tools = $this->runner->problem()) !== null) {
                return $this->fail($renderId, $token, RenderFailureClass::UNSUPPORTED_CAPABILITY, 'tools_missing', 'Máy này thiếu công cụ để xuất video 3D: '.$tools.'.');
            }

            $this->attempts->markPreparing($renderId, $token);
            $dir = $this->workDir($projectId, $renderId);
            File::deleteDirectory($dir);
            File::ensureDirectoryExists($dir);
            File::put($dir.DIRECTORY_SEPARATOR.'process.json', json_encode(['pid' => getmypid(), 'host' => gethostname(), 'started_at' => date(DATE_ATOM)], JSON_THROW_ON_ERROR));
            $output = (array) $spec['output'];
            $frames = (int) $output['frames'];
            $watch['frames'] = $frames;
            $this->writeProgress($renderId, $token, $watch, true);
            $onTick = function () use ($renderId, $token, $dir, &$watch): bool {
                return $this->tick($renderId, $token, $dir, $watch);
            };
            $clickedBase = trim((string) ($render->request_json['base_url'] ?? ''));
            $result = $this->runner->capture([
                'mode' => 'shot',
                'url' => $this->captureUrl($projectId, $renderId, $baseUrl ?? ($clickedBase === '' ? null : $clickedBase)),
                'out' => $dir,
                'width' => (int) $output['width'],
                'height' => (int) $output['height'],
                'frames' => $frames,
                'state_at_ms' => (int) $output['state_at_ms'],
                'verify_seek' => $output['verify_seek'] ?? null,
            ], function (array $event) use ($renderId, $token, &$watch): bool {
                if ($event['event'] === 'stage') {
                    $watch['stage'] = (string) $event['stage'];
                } elseif ($event['event'] === 'frame') {
                    $watch['stage'] = 'frames';
                    $watch['frame'] = (int) $event['frame'];
                } elseif ($event['event'] === 'log') {
                    $watch['log'] = array_slice([...$watch['log'], Str::limit((string) ($event['text'] ?? ''), 300)], -3);
                } elseif ($event['event'] === 'done') {
                    $watch['chrome'] = is_string($event['chrome'] ?? null) ? $event['chrome'] : null;
                }

                return $this->writeProgress($renderId, $token, $watch, $event['event'] === 'stage');
            }, $onTick);

            if ($result['stopped']) {
                return $this->stopped($renderId, $token, $watch);
            }

            $watch['seek_check'] = Moto3DExportRunner::seekCheck($dir, $output['verify_seek'] ?? null, $result, $frames);
            $this->writeProgress($renderId, $token, $watch, true);
            $report = self::reportOf($result, $dir, $renderId);
            $pinsExecution = is_array($spec['execution'] ?? null);

            if ($report !== null && ($spec['reference_kind'] ?? null) === Video3DShotService::LAYOUT_ONLY) {
                $report = self::layoutOnlyReport($report, array_values(array_map('strval', (array) ($spec['unperformed'] ?? []))));
            }

            if ($report !== null) {
                $watch['report'] = $report;
                $this->writeProgress($renderId, $token, $watch, true);
            }

            if (! $result['ok']) {
                $failed = $report === null ? [] : self::failedLayers($report);

                return match (true) {
                    $result['code'] === 'asset_check_failed' => $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, (string) (self::assetRefusal($spec)[1] ?? self::ASSET_CHECK_FAILED), $this->captureMessage((string) $result['code'], (string) $result['message'], $watch, $result['log'])),
                    $failed !== [] => $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, self::CHECKS_FAILED, Str::limit('Bộ kiểm trước khi xuất chặn lượt này — '.implode(' | ', $failed).' — không ghép video, không chuyển sang dựng đơn giản.', 1000)),
                    $result['code'] === 'execution_runtime_unsupported' => $this->fail($renderId, $token, RenderFailureClass::UNSUPPORTED_CAPABILITY, self::RUNTIME_UNSUPPORTED, $this->captureMessage((string) $result['code'], (string) $result['message'], $watch, $result['log'])),
                    $result['code'] === 'execution_check_failed' => $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, self::CHECKS_FAILED, $this->captureMessage((string) $result['code'], (string) $result['message'], $watch, $result['log'])),
                    default => $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, 'capture_'.(string) $result['code'], $this->captureMessage((string) $result['code'], (string) $result['message'], $watch, $result['log'])),
                };
            }

            if ($pinsExecution && $report === null) {
                return $this->fail($renderId, $token, RenderFailureClass::UNSUPPORTED_CAPABILITY, self::RUNTIME_UNSUPPORTED, 'Không xuất được: bộ xuất không trả báo cáo kiểm '.self::REPORT.' cho lượt có kế hoạch thực thi — không ghép video.');
            }

            if ($report !== null && ($failed = self::failedLayers($report)) !== []) {
                $diagnosed = self::contentReport($report);

                if ($diagnosed === null) {
                    return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, self::CHECKS_FAILED, Str::limit('Báo cáo kiểm của lượt này có lớp không đạt — '.implode(' | ', $failed).' — không ghép video.', 1000));
                }

                $report = $diagnosed;
                $watch['report'] = $report;
                $this->writeProgress($renderId, $token, $watch, true);
            }

            if ($watch['seek_check']['status'] === 'failed') {
                return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, self::SEEK_CHECK_FAILED, 'Kiểm tua không trọn: '.($watch['seek_check']['message'] ?? '').' — không ghép video.');
            }

            for ($index = 0; $index < $frames; $index++) {
                if (! is_file($dir.DIRECTORY_SEPARATOR.sprintf('frame_%06d.png', $index))) {
                    return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, 'capture_frames_missing', 'Bộ xuất báo xong nhưng thiếu khung '.$index.'/'.$frames.' — không ghép video.');
                }
            }

            if (($refused = self::assetRefusal($spec)) !== null) {
                return $this->fail($renderId, $token, $refused[0], $refused[1], $refused[2]);
            }

            $this->attempts->markSubmitting($renderId, $token);
            $this->attempts->markSubmitted($renderId, $token, null);
            $watch['stage'] = 'encode';
            $render = $this->checkpoints->markArtifactWriting($this->renders->findRenderOrFail($renderId), $token, self::progressDocument($watch));
            $mp4 = $dir.DIRECTORY_SEPARATOR.'motion_reference.mp4';
            $encoded = $this->runner->encode($dir, $frames, (array) $spec['preset'], $mp4, (int) config('video.moto3d.timeouts.encode_seconds'), $onTick);

            if ($encoded['stopped']) {
                return $this->stopped($renderId, $token, $watch);
            }

            if (! $encoded['ok']) {
                return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, (string) $encoded['code'], 'FFmpeg không ghép được '.$frames.' khung thành MP4: '.$encoded['message']);
            }

            $watch['stage'] = 'probe';
            $this->writeProgress($renderId, $token, $watch, true);
            $sha = (string) hash_file('sha256', $mp4);
            $bytes = (int) filesize($mp4);
            $disk = (string) config('video.veo.disk');
            $path = 'video/'.$renderId.'/motion_reference.mp4';
            $check = $this->execution->checkClipFile($mp4, (array) $spec['media_policy'], ['path' => $path, 'sha256' => $sha, 'bytes' => $bytes, 'mime' => 'video/mp4']);

            if ($report !== null) {
                $report['layers']['file'] = self::fileLayer($check, $frames, $output);
                $watch['report'] = $report;
            }

            if (! $check['passed'] || (int) $check['measured']['audio_streams'] !== 0) {
                if ($report !== null) {
                    $this->writeProgress($renderId, $token, $watch, true);
                }

                return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, (string) ($check['code'] ?? 'output_contract_mismatch'), 'File MP4 không đạt kiểm tra: '.($check['reason'] ?? 'file có luồng tiếng, video tham chiếu không có âm thanh').'.');
            }

            $watch['stage'] = 'store';
            $this->writeProgress($renderId, $token, $watch, true);
            $this->lease->heartbeat($renderId, $token, self::WORKER);
            $filesystem = $this->storage->disk($disk);
            $stream = fopen($mp4, 'rb');
            $written = $stream !== false && $filesystem->put($path, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $written) {
                return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, 'artifact_write_failed', 'Không ghi được file video lên đĩa '.$disk.'.');
            }

            $measured = $check['measured'];
            $artifacts = [[
                'kind' => 'generated_video',
                'disk' => $disk,
                'path' => $path,
                'sha256' => $sha,
                'bytes' => $bytes,
                'mime' => 'video/mp4',
                'duration_ms' => (int) $measured['duration_ms'],
                'width' => (int) $measured['width'],
                'height' => (int) $measured['height'],
                'fps' => (int) $output['fps'],
                'frames' => $frames,
                'codec' => (string) $measured['codec'],
                'pixel_format' => (string) $measured['pixel_format'],
                'audio_count' => 0,
                'has_audio' => false,
                'media_check' => $check,
            ]];

            foreach (['state_start.json' => 0, 'state_end.json' => (int) $output['state_at_ms']] as $name => $atMs) {
                $local = $dir.DIRECTORY_SEPARATOR.$name;

                if (is_file($local)) {
                    $filesystem->put('video/'.$renderId.'/'.$name, (string) file_get_contents($local));
                    $artifacts[] = ['kind' => 'motion_state', 'at_ms' => $atMs, 'disk' => $disk, 'path' => 'video/'.$renderId.'/'.$name, 'sha256' => (string) hash_file('sha256', $local), 'bytes' => (int) filesize($local)];
                }
            }

            if ($report !== null) {
                foreach ((array) ($report['keyframes'] ?? []) as $keyframe) {
                    $name = is_array($keyframe) ? str_replace('\\', '/', (string) ($keyframe['file'] ?? '')) : '';
                    $local = $dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);

                    if (preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*\.png$#', $name) === 1 && is_file($local)) {
                        $filesystem->put('video/'.$renderId.'/keyframes/'.basename($name), (string) file_get_contents($local));
                        $artifacts[] = ['kind' => 'check_keyframe', 'frame' => (int) ($keyframe['frame'] ?? 0), 't_ms' => $keyframe['t_ms'] ?? null, 'reason' => $keyframe['reason'] ?? null, 'disk' => $disk, 'path' => 'video/'.$renderId.'/keyframes/'.basename($name), 'sha256' => (string) hash_file('sha256', $local), 'bytes' => (int) filesize($local)];
                    }
                }

                $json = Moto3DStructure::encode($report);
                $filesystem->put('video/'.$renderId.'/report.json', $json);
                $artifacts[] = ['kind' => 'shot_report', 'format' => self::REPORT, 'disk' => $disk, 'path' => 'video/'.$renderId.'/report.json', 'sha256' => hash('sha256', $json), 'bytes' => strlen($json)];
            }

            $seekStored = self::storeSeekCheck($filesystem, $disk, $dir, $renderId, $watch['seek_check']);

            if ($seekStored['problem'] !== null) {
                $filesystem->deleteDirectory('video/'.$renderId);

                return $this->fail($renderId, $token, RenderFailureClass::ARTIFACT_INTEGRITY, 'artifact_write_failed', $seekStored['problem']);
            }

            if ($seekStored['artifact'] !== null) {
                $artifacts[] = $seekStored['artifact'];
            }

            $recorded = $this->renders->recordArtifactIfLeaseHeld($renderId, $token, self::WORKER, $this->clock->now(), [
                'artifact_path' => $path,
                'artifact_dir' => dirname($path),
                'bytes' => $bytes,
                'duration_ms' => (int) $measured['duration_ms'],
                'width' => (int) $measured['width'],
                'height' => (int) $measured['height'],
                'proof_method' => VideoRenderExecutionService::PROOF_DECODED,
                'proof_verified' => true,
            ]);

            if ($recorded !== 1) {
                $filesystem->deleteDirectory('video/'.$renderId);

                return [false, 'lease_lost'];
            }

            $this->checkpoint->complete(
                renderId: $renderId,
                claimToken: $token,
                requestHash: $claim->requestHash,
                providerRequestId: null,
                artifactManifest: ['render_id' => $renderId, 'request_hash' => $claim->requestHash, 'canonical_hash' => (string) $render->canonical_hash, 'label' => self::LABEL, 'purpose' => SceneClipDispatchService::PURPOSE_MOTION_REFERENCE, 'runtime' => ['chrome' => $watch['chrome'], 'chrome_flags' => array_values((array) config('video.moto3d.chrome_flags')), 'renderer' => $renderer], 'artifacts' => $artifacts, 'seek_check' => $watch['seek_check']] + ($report === null ? [] : ['report' => $report])
                    + (is_array($spec['assets'] ?? null) ? ['assets' => ['set' => $spec['assets']['set'] ?? null, 'sha256' => (string) $spec['assets']['sha256'], 'files' => array_map(static fn (array $record): array => ['id' => (string) $record['id'], 'version' => (string) $record['version'], 'sha256' => (string) $record['sha256'], 'license' => (string) $record['license']['spdx']], (array) $spec['assets']['assets'])]] : []),
                usage: new RenderAttemptUsage(null, null, null, null, null),
            );

            return [true, 'succeeded'];
        } catch (RenderClaimLostException) {
            return [false, $this->renders->findExecutionStatus($renderId) === RenderStatus::CANCELLED ? 'cancelled' : 'lease_lost'];
        } catch (Throwable $e) {
            if ($this->renders->findExecutionStatus($renderId) === RenderStatus::SUCCEEDED) {
                return [true, 'succeeded'];
            }

            return $this->fail($renderId, $token, RenderFailureClass::INTERNAL, 'moto3d_error', Str::limit('Bộ xuất 3D lỗi: '.get_class($e).': '.$e->getMessage(), 900));
        } finally {
            if ($dir !== null) {
                $this->cleanup($dir);
            }
        }
    }

    /**
     * Exports the GLB and the standard check views of a 3D model revision with the same executor (Chrome in model mode) and
     * writes their paths and hashes on the revision. A revision that already has its GLB keeps it: the export is made once.
     *
     * @return array{glb: array{path: string, sha256: string, bytes: int}, views: array<string, array{path: string, sha256: string, bytes: int, width: int, height: int}>, model_sha256: string, renderer: array<string, mixed>, exported_at: string} the artifacts of the revision
     *
     * @throws RuntimeException in Vietnamese when the revision has no built manifest, is failed, its manifest does not pass the gate of the runtime contract (manifestProblem()), a tool is missing, another export of it runs, or the executor failed
     */
    public function exportModel(string $projectId, string $modelId, ?string $baseUrl = null): array
    {
        $this->requireAvailable();
        $model = $this->models->findForProject($projectId, $modelId) ?? throw new RuntimeException('Không tìm thấy mô hình 3D này trong dự án.');

        if ($model->glb_sha256 !== null && $model->glb_sha256 !== '') {
            return $this->modelArtifacts($model);
        }

        if (! is_array($model->manifest_json) || $model->manifest_json === [] || (string) $model->model_sha256 === '' || in_array($model->status, [Video3DModel::STATUS_DRAFT, Video3DModel::STATUS_RUNNING, Video3DModel::STATUS_FAILED], true)) {
            throw new RuntimeException('Mô hình 3D bản '.$model->revision.' chưa dựng xong (trạng thái '.$model->status.') — chưa xuất được GLB.');
        }

        if (($invalid = self::manifestProblem($model)) !== null) {
            throw new RuntimeException($invalid);
        }

        if (($tools = $this->runner->problem()) !== null) {
            throw new RuntimeException('Máy này chưa xuất được GLB: '.$tools.'.');
        }

        $seconds = (int) config('video.moto3d.timeouts.model_seconds');
        $lock = Cache::lock('moto3d-model-export:'.$modelId, $seconds + 60);

        if (! $lock->get()) {
            throw new RuntimeException('Đang xuất GLB của mô hình 3D này ở một lượt khác — chờ xong rồi tải lại.');
        }

        $dir = $this->modelDir($projectId, $modelId).DIRECTORY_SEPARATOR.'work';

        try {
            $preset = (array) config('video.moto3d.preset');
            $views = (array) config('video.moto3d.standard_views');
            File::deleteDirectory($dir);
            File::ensureDirectoryExists($dir);
            $started = microtime(true);
            $result = $this->runner->capture(
                ['mode' => 'model', 'url' => $this->modelCaptureUrl($projectId, $modelId, $this->baseUrl($baseUrl)), 'out' => $dir, 'width' => (int) $preset['width'], 'height' => (int) $preset['height'], 'views' => $views],
                static fn (array $event): bool => true,
                static fn (): bool => microtime(true) - $started < $seconds + 30,
            );

            if (! $result['ok']) {
                throw new RuntimeException('Không xuất được GLB và ảnh kiểm tra của mô hình 3D: '.$this->captureMessage((string) $result['code'], (string) $result['message'], ['stage' => 'views', 'frame' => 0, 'frames' => 0], $result['log']));
            }

            $disk = $this->storage->disk((string) config('video.moto3d.disk'));
            $base = self::modelBase($projectId, $modelId);
            $store = static function (string $name) use ($dir, $disk, $base): array {
                $local = $dir.DIRECTORY_SEPARATOR.$name;

                if (! is_file($local) || (int) filesize($local) === 0) {
                    throw new RuntimeException('Bộ xuất báo xong nhưng thiếu file '.$name.'.');
                }

                $disk->put($base.'/'.$name, (string) file_get_contents($local));

                return ['path' => $base.'/'.$name, 'sha256' => (string) hash_file('sha256', $local), 'bytes' => (int) filesize($local)];
            };
            $stored = ['glb' => $store('model.glb'), 'views' => []];

            foreach (array_keys($views) as $view) {
                $size = @getimagesize($dir.DIRECTORY_SEPARATOR.'view_'.$view.'.png');
                $stored['views'][$view] = $store('view_'.$view.'.png') + ['width' => is_array($size) ? (int) $size[0] : 0, 'height' => is_array($size) ? (int) $size[1] : 0];
            }

            $model = DB::transaction(function () use ($modelId, $stored): Video3DModel {
                $locked = $this->models->lockRecord($modelId) ?? throw new RuntimeException('Mô hình 3D không còn.');

                if ($locked->glb_sha256 !== null && $locked->glb_sha256 !== '') {
                    return $locked;
                }

                return $this->models->saveRecord($locked, [
                    'glb_path' => $stored['glb']['path'],
                    'glb_sha256' => $stored['glb']['sha256'],
                    'previews_json' => array_replace((array) ($locked->previews_json ?? []), [
                        'version' => 'moto3d-model-artifacts-v1',
                        'model_sha256' => (string) $locked->model_sha256,
                        'renderer' => self::rendererVersion(),
                        'exported_at' => date(DATE_ATOM),
                        'glb' => $stored['glb'],
                        'views' => $stored['views'],
                    ]),
                ]);
            }, attempts: 3);

            return $this->modelArtifacts($model);
        } finally {
            $this->cleanup($dir);
            $lock->release();
        }
    }

    /**
     * Starts exportModel() as a hidden background `php artisan video:3d-export --model=… --project=…` and returns at once.
     *
     * @return bool whether the process was started
     *
     * @throws RuntimeException in Vietnamese when the revision is not of the project, or it has no GLB yet and its manifest does not pass the gate of the runtime contract: nothing is started
     */
    public function startModelExport(string $projectId, string $modelId, ?string $baseUrl = null): bool
    {
        $this->requireAvailable();
        $model = $this->models->findForProject($projectId, $modelId) ?? throw new RuntimeException('Không tìm thấy mô hình 3D này trong dự án.');

        if (($model->glb_sha256 === null || $model->glb_sha256 === '') && is_array($model->manifest_json) && $model->manifest_json !== [] && ($invalid = self::manifestProblem($model)) !== null) {
            throw new RuntimeException($invalid);
        }

        return $this->launcher->launch(['video:3d-export', '--model='.$modelId, '--project='.$projectId, '--base-url='.$this->baseUrl($baseUrl)], $this->modelDir($projectId, $modelId).DIRECTORY_SEPARATOR.'export.log');
    }

    /**
     * @return array{mode: string, render_id: string, model: array<string, mixed>, plan: array<string, mixed>, execution: ?array<string, mixed>, preset: array<string, mixed>, expected_frames: int, catalog: array<string, mixed>, catalog_sha256: string, props: ?\stdClass, props_sha256: ?string, tolerances: ?\stdClass, tolerances_sha256: ?string, behaviors: ?\stdClass, behaviors_sha256: ?string} the PINNED input the capture page of a running export loads (CONTRACT §2): the model, plan and execution documents as the request froze them, never the latest records, with the environment catalogue the set of the plan is built from and its hash, and, for a request that pins an execution, the prop catalogue and the tolerances with their hashes and the hash of the behavior catalogue — each of which run() holds to the one the request pinned. A request of a plan without an execution answers execution null and no libraries: the legacy run. The documents are PHP arrays: what writes them out as JSON (the capture page) passes them through Moto3DStructure::runtime() first, which types the model, the plan and the execution; the prop catalogue and the tolerances are their released JSON decoded as objects, so their own {} stay objects. A request that pins assets adds `assets`, its asset pins as frozen (moto-3d-asset-pins-v1): the page loads exactly those files and checks their sha256 before it renders; a request without assets has no such key
     *
     * @throws RuntimeException when the render is not a running motion reference export of the project
     */
    public function captureInput(string $projectId, string $renderId): array
    {
        $this->requireAvailable();
        $render = $this->renders->findMotionReference($renderId);
        $spec = $render === null ? null : json_decode((string) $render->render_request_json, true);

        if ($render === null || $render->provider !== self::PROVIDER || $render->isTerminal() || ! is_array($spec) || ($spec['project_id'] ?? null) !== $projectId) {
            throw new RuntimeException('Không có lượt xuất video 3D đang chạy với mã này.');
        }

        $output = (array) $spec['output'];
        $execution = is_array($spec['execution'] ?? null) && is_array($spec['execution']['document'] ?? null) ? (array) $spec['execution']['document'] : null;

        return [
            'mode' => 'shot',
            'render_id' => $renderId,
            'model' => (array) $spec['model']['document'],
            'plan' => (array) $spec['plan']['document'],
            'execution' => $execution,
            'preset' => ['id' => (string) $spec['preset']['id'], 'width' => (int) $output['width'], 'height' => (int) $output['height'], 'fps' => (int) $output['fps'], 'duration_ms' => (int) $output['duration_ms'], 'frames' => (int) $output['frames']],
            'expected_frames' => (int) $output['frames'],
            'catalog' => Moto3DEnvironmentCatalog::released($spec['catalog_sha256'])['document'],
            'catalog_sha256' => $spec['catalog_sha256'],
            'props' => $execution === null ? null : Moto3DPropCatalog::runtime(Moto3DPropCatalog::pinOf($execution)),
            'props_sha256' => $execution === null ? null : Moto3DPropCatalog::sha256(Moto3DPropCatalog::pinOf($execution)),
            'tolerances' => $execution === null ? null : json_decode(Moto3DTolerances::json(Moto3DTolerances::pinOf($execution)), false, 64, JSON_THROW_ON_ERROR),
            'tolerances_sha256' => $execution === null ? null : Moto3DTolerances::sha256(Moto3DTolerances::pinOf($execution)),
            'behaviors' => $execution === null ? null : Moto3DBehaviorCatalog::runtime(Moto3DBehaviorCatalog::pinOf($execution)),
            'behaviors_sha256' => $execution === null ? null : Moto3DBehaviorCatalog::sha256(Moto3DBehaviorCatalog::pinOf($execution)),
        ] + (($spec['reference_kind'] ?? null) === Video3DShotService::LAYOUT_ONLY ? ['reference_kind' => Video3DShotService::LAYOUT_ONLY, 'unperformed' => array_values((array) ($spec['unperformed'] ?? []))] : [])
            + (is_array($spec['assets'] ?? null) ? ['assets' => $spec['assets']] : [])
            + (is_array($spec['people'] ?? null) ? ['people' => $spec['people']] : [])
            + Video3DTaskSupport::renderPolicyInput($spec)
            + array_intersect_key($spec, array_flip(['planner_warnings', 'prompt_lines', 'approved_steps']));
    }

    /**
     * The documents the 3D preview of one plan of a shot loads, in one chain of reads (ModelSheetService::readOnce()), so the sources
     * of the shot are checked once for its three steps:
     * 1. Video3DShotService::preview(): the plan, only when it is the plan in use or the newest plan of the shot;
     * 2. modelCaptureInput(): the 3D model the plan was planned on;
     * 3. previewInput(): the plan and that model as the preview loads them, with the problems of the gate.
     *
     * @return ?array<string, mixed> the input of the preview (Moto3DStructure::runtime() reads it); null when the plan is neither
     * the plan in use nor the newest plan of the shot
     *
     * @throws RuntimeException when the 3D module cannot run, or the sources, the plan or its model cannot be read
     */
    public function shotPreview(string $projectId, string $shotId, string $planId): ?array
    {
        return ModelSheetService::readOnce(function () use ($projectId, $shotId, $planId): ?array {
            $planView = $this->video3DShotService->preview($projectId, $shotId, $planId);

            if ($planView === null) {
                return null;
            }

            $model = $this->modelCaptureInput($projectId, (string) $planView['model_id'])['model'];

            return $this->previewInput($model, $planView);
        });
    }

    /**
     * @return array{mode: string, model: array<string, mixed>, plan: null, problems: list<array<string, mixed>>} the documents the 3D
     * viewer of one model revision loads: the manifest it builds its meshes from (modelCaptureInput()) with problems — what the gate
     * before a preview or an export finds in it (Video3DTaskSupport::modelProblems()), empty when it passes
     *
     * @throws RuntimeException when the revision is not of the project or cannot be read
     */
    public function modelPreview(string $projectId, string $modelId): array
    {
        $model = $this->modelCaptureInput($projectId, $modelId)['model'];

        return ['mode' => 'model', 'model' => $model, 'plan' => null, 'problems' => Video3DTaskSupport::modelProblems($model)];
    }

    /**
     * @return array{mode: string, model_id: string, model: array<string, mixed>, plan: null, preset: array<string, mixed>, views: list<string>} the input of the capture page of a model export, as PHP arrays: the capture page and the manifest answers write it out through Moto3DStructure::runtime()
     *
     * @throws RuntimeException when the revision is not of the project or has no manifest
     */
    public function modelCaptureInput(string $projectId, string $modelId): array
    {
        $this->requireAvailable();
        $model = $this->models->findForProject($projectId, $modelId);

        if ($model === null || ! is_array($model->manifest_json) || $model->manifest_json === []) {
            throw new RuntimeException('Không có mô hình 3D dựng xong với mã này.');
        }

        $preset = (array) config('video.moto3d.preset');

        return [
            'mode' => 'model',
            'model_id' => $modelId,
            'model' => $model->manifest_json,
            'plan' => null,
            'preset' => ['id' => (string) $preset['id'], 'width' => (int) $preset['width'], 'height' => (int) $preset['height'], 'fps' => (int) $preset['fps']],
            'views' => array_keys((array) config('video.moto3d.standard_views')),
        ];
    }

    /**
     * @return string the temporary signed URL of the capture page of one render, valid for the whole export and only for that render and project
     */
    public function captureUrl(string $projectId, string $renderId, ?string $baseUrl = null): string
    {
        $seconds = (int) config('video.moto3d.timeouts.total_seconds') + (int) config('video.moto3d.timeouts.load_seconds') + 300;

        return rtrim($baseUrl ?? (string) config('video.moto3d.capture_base_url'), '/').URL::temporarySignedRoute('video-projects.3d-capture', now()->addSeconds($seconds), ['id' => $projectId, 'render' => $renderId], false);
    }

    /**
     * @return string the temporary signed URL of the capture page of one 3D model revision
     */
    public function modelCaptureUrl(string $projectId, string $modelId, ?string $baseUrl = null): string
    {
        $seconds = (int) config('video.moto3d.timeouts.model_seconds') + 300;

        return rtrim($baseUrl ?? (string) config('video.moto3d.capture_base_url'), '/').URL::temporarySignedRoute('video-projects.3d-capture-model', now()->addSeconds($seconds), ['id' => $projectId, 'model' => $modelId], false);
    }

    /**
     * {@inheritDoc}
     */
    public function approval(string $projectId, string $shotId, VideoRender $render, bool $strict = false): array
    {
        $spec = json_decode((string) $render->render_request_json, true);
        $refuse = static fn (string $code, string $message): array => ['pins' => null, 'problem' => ['code' => $code, 'message' => $message]];

        if (($off = $this->unavailable()) !== null) {
            return $refuse('motion_reference_unapproved', $off);
        }

        if (! is_array($spec) || ($spec['kind'] ?? null) !== self::KIND || ($spec['project_id'] ?? null) !== $projectId) {
            return $refuse('motion_reference_other_shot', 'Video tham chiếu chuyển động này không thuộc dự án.');
        }

        if (($spec['shot']['id'] ?? null) !== $shotId || $this->shots->findShotCodeOfRender($render) !== $shotId) {
            return $refuse('motion_reference_other_shot', 'Video tham chiếu chuyển động này là của shot '.(string) ($spec['shot']['id'] ?? '?').', không phải shot '.$shotId.'.');
        }

        $pins = [
            'plan' => ['id' => (string) $spec['plan']['id'], 'revision' => (int) $spec['plan']['revision'], 'sha256' => (string) $spec['plan']['sha256']],
            'model' => ['id' => (string) $spec['model']['id'], 'revision' => (int) $spec['model']['revision'], 'sha256' => (string) $spec['model']['sha256']],
            'fps' => (int) $spec['output']['fps'],
            'frames' => (int) $spec['output']['frames'],
        ];
        $plan = $this->plans->findForProject($projectId, $pins['plan']['id']);
        $model = $this->models->findForProject($projectId, $pins['model']['id']);

        $answer = match (true) {
            $plan === null || $model === null => $refuse('motion_reference_stale', 'Kế hoạch hoặc mô hình 3D mà video này được xuất từ không còn.'),
            $plan->status === Video3DShotPlan::STATUS_STALE || $model->status === Video3DModel::STATUS_STALE => $refuse('motion_reference_stale', 'Kế hoạch hoặc mô hình 3D của video này cần cập nhật vì nguồn đã đổi — xuất lại sau khi duyệt bản mới.'),
            $plan->status !== Video3DShotPlan::STATUS_APPROVED || ! $plan->is_selected || $plan->shot_id !== $shotId => $refuse('motion_reference_unapproved', 'Video này được xuất từ kế hoạch 3D bản '.$plan->revision.', không phải kế hoạch 3D đã duyệt đang dùng của shot.'),
            $model->status !== Video3DModel::STATUS_APPROVED => $refuse('motion_reference_unapproved', 'Mô hình 3D bản '.$model->revision.' của video này chưa được duyệt hoặc đã bị thay.'),
            (string) $plan->plan_sha256 !== $pins['plan']['sha256'] || (string) $model->model_sha256 !== $pins['model']['sha256'] => $refuse('motion_reference_stale', 'Kế hoạch hoặc mô hình 3D đã khác bản video này ghim.'),
            default => ['pins' => $pins, 'problem' => null],
        };

        if (! $strict || $answer['problem'] !== null || ($changed = $this->sourceChange($projectId, $plan, $model)) === null) {
            return $answer;
        }

        $this->markStale($changed['stale']);

        return ['pins' => null, 'problem' => ['code' => 'motion_reference_stale', 'message' => $changed['message'], 'stale' => $changed['stale']]];
    }

    /**
     * {@inheritDoc}
     */
    public function markStale(array $records): int
    {
        if ($this->unavailable() !== null) {
            return 0;
        }

        $ids = static fn (mixed $list): array => array_values(array_unique(array_filter((array) $list, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        $models = $ids($records['models'] ?? []);
        $plans = $ids($records['plans'] ?? []);

        return ($models === [] ? 0 : $this->models->markStale($models)) + ($plans === [] ? 0 : $this->plans->markStale($plans));
    }

    /**
     * The strict check of the sources of every plan of a timeline at one click (the join of the whole-timeline reference): the approved sources of all their shots are read in one read (Video3DSourceService::forShots(): each approved chain once, every shot derived from it), and each plan is held to the fingerprint it pinned exactly as the strict check of one shot holds it (sourceChange()). The sources of the 3D model are read once, and only when a plan is behind. Records behind their sources are marked as needing an update before it answers; it runs in no transaction, so the marks stay when the caller refuses.
     *
     * @param  list<array{0: Video3DShotPlan, 1: Video3DModel}>  $records  the plan in use of every shot with the 3D model it pins, in the order of the timeline
     * @return list<array{shot_id: string, message: string, stale: array{models: list<string>, plans: list<string>}}> the shots whose plan or 3D model is behind its sources, in the order given, each with what changed in Vietnamese and the records marked; empty when every plan holds
     */
    public function changedSources(string $projectId, array $records): array
    {
        if ($records === [] || $this->unavailable() !== null) {
            return [];
        }

        $now = $this->sources->forShots($projectId, array_map(static fn (array $pair): string => (string) $pair[0]->shot_id, $records));
        $modelNow = null;
        $changed = [];
        $stale = ['models' => [], 'plans' => []];

        foreach ($records as [$plan, $model]) {
            $current = $now[(string) $plan->shot_id] ?? ['ready' => false, 'missing' => ['Không đọc lại được nguồn của shot '.$plan->shot_id.'.'], 'source_fingerprint' => null];
            $change = $this->sourceChange($projectId, $plan, $model, $current, $modelNow);

            if ($change !== null) {
                $changed[] = ['shot_id' => (string) $plan->shot_id] + $change;
                $stale = ['models' => [...$stale['models'], ...$change['stale']['models']], 'plans' => [...$stale['plans'], ...$change['stale']['plans']]];
            }
        }

        if ($changed !== []) {
            $this->markStale($stale);
        }

        return $changed;
    }

    /**
     * Keeps seek-check.json of a run whose seek check passed beside its video, as the evidence of that check.
     *
     * @param  Filesystem  $filesystem  the disk the video of the run is stored on
     * @param  string  $disk  the name of that disk
     * @param  string  $dir  the folder of the run
     * @param  array<string, mixed>  $seekCheck  Moto3DExportRunner::seekCheck() of the run
     * @return array{artifact: ?array<string, mixed>, problem: ?string} the artifact of the stored file (null when the check did not pass, so there is nothing to keep), or why the run may not end as a success: the file of a passed check is missing from the run, the disk refused it, or what the disk holds afterwards is not that file
     */
    public static function storeSeekCheck(Filesystem $filesystem, string $disk, string $dir, string $renderId, array $seekCheck): array
    {
        if (($seekCheck['status'] ?? null) !== 'passed') {
            return ['artifact' => null, 'problem' => null];
        }

        $local = $dir.DIRECTORY_SEPARATOR.Moto3DExportRunner::SEEK_CHECK_FILE;

        if (! is_file($local)) {
            return ['artifact' => null, 'problem' => 'Kiểm tua đạt nhưng thư mục lượt xuất thiếu '.Moto3DExportRunner::SEEK_CHECK_FILE.' — không lưu được bằng chứng kiểm, không ghép video.'];
        }

        $content = (string) file_get_contents($local);
        $sha256 = hash('sha256', $content);
        $path = 'video/'.$renderId.'/'.Moto3DExportRunner::SEEK_CHECK_FILE;

        if ($filesystem->put($path, $content) !== true) {
            return ['artifact' => null, 'problem' => 'Không ghi được '.Moto3DExportRunner::SEEK_CHECK_FILE.' lên đĩa '.$disk.' — lượt xuất không tính là đạt.'];
        }

        $stored = $filesystem->exists($path) ? (string) $filesystem->get($path) : null;

        if ($stored === null || ! hash_equals($sha256, hash('sha256', $stored))) {
            return ['artifact' => null, 'problem' => Moto3DExportRunner::SEEK_CHECK_FILE.' trên đĩa '.$disk.' không khớp file của lượt xuất sau khi ghi — lượt xuất không tính là đạt.'];
        }

        return ['artifact' => ['kind' => 'seek_check', 'mode' => $seekCheck['mode'] ?? null, 'disk' => $disk, 'path' => $path, 'sha256' => $sha256, 'bytes' => strlen($content)], 'problem' => null];
    }

    /**
     * @return ?string the seek check a new export pins (video.moto3d.verify_seek, VIDEO_3D_VERIFY_SEEK), for one shot and for the whole timeline: keyframes, true (every frame; the setting may be the boolean true Laravel reads from "true", or "1", "all"), or null when the setting turns the check off (false, "0", "off", empty)
     *
     * @throws RuntimeException when the setting is none of these, so a mistyped value never turns the check off silently
     */
    public static function verifySeekMode(): ?string
    {
        $configured = config('video.moto3d.verify_seek');
        $normalized = is_bool($configured) ? ($configured ? 'true' : 'false') : strtolower(trim((string) $configured));

        return match ($normalized) {
            'keyframes' => 'keyframes',
            'true', '1', 'all' => 'true',
            'false', '0', 'off', '' => null,
            default => throw new RuntimeException('VIDEO_3D_VERIFY_SEEK = '.json_encode($configured, JSON_UNESCAPED_UNICODE).' không hợp lệ — dùng keyframes (khung chính và mẫu rải đều), true (mọi khung) hoặc false (tắt kiểm tua).'),
        };
    }

    /**
     * @return array{version: string, three: string, files: int, sha256: string, supports: list<string>} the renderer a frame depends on: every JS module of the engine (public/assets/js/moto3d/*.js), the executor scripts, the capture view, the three.js revision and what it plays beyond a plan (SUPPORTS), all under its hash
     */
    public static function rendererVersion(): array
    {
        if (self::$renderer !== null) {
            return self::$renderer;
        }

        $files = array_merge(
            glob(public_path('assets/js/moto3d').DIRECTORY_SEPARATOR.'*.js') ?: [],
            glob(base_path('scripts/moto3d').DIRECTORY_SEPARATOR.'*.mjs') ?: [],
            [resource_path('views/video-projects/moto3d-capture.blade.php')],
        );
        $lines = [];

        foreach ($files as $file) {
            if (is_file($file)) {
                $lines[str_replace('\\', '/', substr($file, strlen(base_path()) + 1))] = hash_file('sha256', $file);
            }
        }

        ksort($lines);
        $head = (string) @file_get_contents(public_path('assets/vendor/three/three.module.js'), false, null, 0, 400);
        $three = preg_match("/REVISION = '(\\d+)'/", $head, $match) === 1 ? 'r'.$match[1] : 'unknown';
        $text = implode("\n", array_map(static fn (string $path, string $hash): string => $path.' '.$hash, array_keys($lines), $lines))."\nthree ".$three."\nsupports ".implode(',', self::SUPPORTS);

        return self::$renderer = ['version' => self::RENDERER, 'three' => $three, 'files' => count($lines), 'sha256' => hash('sha256', $text), 'supports' => self::SUPPORTS];
    }

    /** Forgets the memoised renderer version (tests, and a long process after a deploy). */
    public static function forgetRendererVersion(): void
    {
        self::$renderer = null;
    }

    /**
     * @return int how many frames a shot of $durationMs exports at $fps, as capture.js frameCount() counts them: floor(duration × fps / 1000), frame n showing n*1000/fps ms (3000 ms at 24 fps → 72, frames 0…71; the state at exactly 3000 ms is checked apart, never frame 72)
     */
    public static function frameCount(int $durationMs, int $fps): int
    {
        return intdiv($durationMs * $fps, 1000);
    }

    /**
     * @return string the work directory of one export on this machine: <video_artifacts>/projects/<project>/3d/<render>
     */
    public function workDir(string $projectId, string $renderId): string
    {
        return $this->storage->disk((string) config('video.moto3d.disk'))->path((string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/'.$renderId);
    }

    /**
     * @return ?string why the 3D module cannot be used on this install, in Vietnamese: VIDEO_3D_ENABLED off, or the 3D tables or the motion_reference render purpose not migrated yet; null when it can. Screens hide their 3D blocks on a reason instead of failing
     */
    public function unavailable(): ?string
    {
        if ($this->gateRead) {
            return $this->unavailable;
        }

        $this->gateRead = true;

        if (! (bool) config('video.moto3d.enabled')) {
            return $this->unavailable = 'Mô hình Moto 3D chưa bật trên máy này (VIDEO_3D_ENABLED).';
        }

        try {
            $migrated = Schema::hasTable('video_3d_models') && Schema::hasTable('video_3d_shot_plans')
                && DB::table('migrations')->where('migration', '2026_11_28_100200_allow_motion_reference_render_purpose')->exists();
        } catch (Throwable) {
            $migrated = false;
        }

        return $this->unavailable = $migrated ? null : 'CSDL chưa có các bảng của Mô hình Moto 3D — chạy php artisan migrate trước khi dùng.';
    }

    /**
     * @throws RuntimeException with unavailable() when the 3D module cannot be used
     */
    private function requireAvailable(): void
    {
        if (($reason = $this->unavailable()) !== null) {
            throw new RuntimeException($reason);
        }
    }

    /**
     * @return ?string why the plan cannot be exported: not approved or stale, no document, a model other than the one it pins, an output other than the preset, or a length over the limit
     */
    private function planProblem(Video3DShotPlan $plan, Video3DModel $model): ?string
    {
        $subject = 'Kế hoạch 3D của shot '.$plan->shot_id.' (bản '.$plan->revision.')';
        $document = is_array($plan->plan_json) ? $plan->plan_json : [];
        $output = (array) ($document['output'] ?? []);
        $preset = Video3DTaskSupport::preset(is_int($output['fps'] ?? null) ? $output['fps'] : Moto3DShotDraft::FPS);
        $duration = $output['duration_ms'] ?? null;

        return match (true) {
            $plan->status === Video3DShotPlan::STATUS_STALE => $subject.' cần cập nhật vì nguồn đã đổi — chưa xuất được video.',
            $plan->status !== Video3DShotPlan::STATUS_APPROVED => $subject.' chưa được duyệt (đang ở trạng thái '.$plan->status.') — duyệt kế hoạch trước khi xuất video.',
            $document === [] || (string) $plan->plan_sha256 === '' => $subject.' chưa có dữ liệu.',
            ($document['shot_id'] ?? null) !== $plan->shot_id => $subject.' ghi shot '.json_encode($document['shot_id'] ?? null).' khác shot của nó.',
            $model->status === Video3DModel::STATUS_STALE => 'Mô hình 3D bản '.$model->revision.' cần cập nhật vì nguồn đã đổi — chưa xuất được video.',
            $model->status !== Video3DModel::STATUS_APPROVED => 'Mô hình 3D bản '.$model->revision.' chưa được duyệt (đang ở trạng thái '.$model->status.').',
            ! is_array($model->manifest_json) || $model->manifest_json === [] || (string) $model->model_sha256 === '' => 'Mô hình 3D bản '.$model->revision.' chưa có dữ liệu dựng.',
            ($document['model_id'] ?? null) !== (string) $model->id || preg_replace('/^sha256:/', '', (string) ($document['model_sha256'] ?? '')) !== (string) $model->model_sha256 => $subject.' ghim một mô hình 3D khác bản nó dựa vào — tạo lại kế hoạch 3D.',
            ($output['fps'] ?? null) !== (int) $preset['fps'] || ($output['width'] ?? null) !== (int) $preset['width'] || ($output['height'] ?? null) !== (int) $preset['height'] => $subject.' xuất '.json_encode($output['width'] ?? null).'×'.json_encode($output['height'] ?? null).' ở '.json_encode($output['fps'] ?? null).' fps; bộ xuất chỉ có '.$preset['width'].'×'.$preset['height'].' '.$preset['fps'].' fps (khung 16:9 cần kế hoạch khung riêng).',
            ! is_int($duration) || self::frameCount($duration, (int) $preset['fps']) < 1 || $duration > (int) config('video.moto3d.max_duration_ms') => $subject.' dài '.json_encode($duration).' ms; video tham chiếu phải có ít nhất một khung và dài tối đa '.(int) config('video.moto3d.max_duration_ms').' ms.',
            default => null,
        };
    }

    /**
     * The gate of the documents before an export: the manifest of the model and the document of the plan as the records hold them now — the ones the request is about to pin — pass the checks of the runtime contract (Video3DTaskSupport::modelProblems() and planProblems(), the same the panels and the preview documents carry).
     *
     * @return ?string why the documents cannot be exported, in Vietnamese, with how many problems there are and the first of them by document, rule and path; null when they pass
     */
    private static function documentProblem(Video3DShotPlan $plan, Video3DModel $model): ?string
    {
        $problems = [...Video3DTaskSupport::modelProblems($model->manifest_json), ...Video3DTaskSupport::planProblems($plan->plan_json, $model->manifest_json)];

        if ($problems === []) {
            return null;
        }

        $lines = array_map(static fn (array $problem): string => ($problem['document'] === 'model' ? 'mô hình 3D bản '.$model->revision : 'kế hoạch 3D').' ['.$problem['code'].'] '.($problem['path'] === '' ? '' : $problem['path'].': ').$problem['message'], array_slice($problems, 0, 6));

        return 'Kế hoạch 3D của shot '.$plan->shot_id.' (bản '.$plan->revision.') chưa qua kiểm hợp đồng dữ liệu trước khi xuất — '.count($problems).' lỗi'.(count($problems) > count($lines) ? ', '.count($lines).' lỗi đầu' : '').': '.implode(' | ', $lines).' — chưa xuất video; lập lại bản đạt kiểm rồi duyệt.';
    }

    /**
     * @return ?string why the GLB and the check views of a revision cannot be exported: its manifest does not pass the gate of the runtime contract (Video3DTaskSupport::modelProblems()), with the first problems; null when it passes
     */
    private static function manifestProblem(Video3DModel $model): ?string
    {
        $problems = Video3DTaskSupport::modelProblems($model->manifest_json);

        if ($problems === []) {
            return null;
        }

        $lines = array_map(static fn (array $problem): string => '['.$problem['code'].'] '.($problem['path'] === '' ? '' : $problem['path'].': ').$problem['message'], array_slice($problems, 0, 6));

        return 'Mô hình 3D bản '.$model->revision.' chưa qua kiểm hợp đồng dữ liệu — '.count($problems).' lỗi'.(count($problems) > count($lines) ? ', '.count($lines).' lỗi đầu' : '').': '.implode(' | ', $lines).' — chưa xuất GLB; tạo lại bản đạt kiểm.';
    }

    /**
     * The strict check of the sources of one plan: the approved sources of its shot are read again (Video3DSourceService::forShot(), seconds for one shot, so never for every shot of a page) and their fingerprint is compared with the one the plan pinned. On a difference the sources of the 3D model are read too, to tell a model that is behind its sources from a plan that alone is.
     *
     * @param  ?array<string, mixed>  $current  the sources of the shot of the plan as a read of several shots at once already gave them (Video3DSourceService::forShots()); null reads them here for this one shot
     * @param  ?array<string, mixed>  $modelNow  the sources of the 3D model of the project once they were read (Video3DSourceService::forModel()), kept by the caller that checks several plans so they are read once; filled here the first time a plan is behind
     * @return ?array{message: string, stale: array{models: list<string>, plans: list<string>}} null while the sources are the ones the records pinned; else what changed, in Vietnamese, and the records that are behind: the plan, and when the sources of its 3D model changed that model with every plan made on it. Nothing is written here
     */
    private function sourceChange(string $projectId, Video3DShotPlan $plan, Video3DModel $model, ?array $current = null, ?array &$modelNow = null): ?array
    {
        $current ??= $this->sources->forShot($projectId, (string) $plan->shot_id);
        $pinned = (string) $plan->source_fingerprint;

        if ($current['ready'] && $pinned !== '' && hash_equals((string) $current['source_fingerprint'], $pinned)) {
            return null;
        }

        $modelNow ??= $this->sources->forModel($projectId);

        if (! $modelNow['ready'] || (string) $model->source_fingerprint === '' || ! hash_equals((string) $modelNow['source_fingerprint'], (string) $model->source_fingerprint)) {
            $what = [...self::changedModelSources($model, (array) $modelNow['sources']), ...array_values((array) $modelNow['missing'])];
            $plans = $this->plans->shotPlansOfModel((string) $model->id, ['id'])->map(static fn (Video3DShotPlan $row): string => (string) $row->id)->all();

            return [
                'message' => 'Nguồn của Mô hình Moto 3D bản '.$model->revision.' đã đổi sau khi dựng'.($what === [] ? '' : ': '.implode('; ', $what)).' — mô hình và các kế hoạch 3D lập trên nó được đánh dấu cần cập nhật; tạo lại và duyệt mô hình ở màn Tham chiếu 3D, rồi lập lại kế hoạch 3D và xuất lại '.self::LABEL.'.',
                'stale' => ['models' => [(string) $model->id], 'plans' => array_values(array_unique([(string) $plan->id, ...$plans]))],
            ];
        }

        $what = $current['ready'] ? self::changedShotSources($plan, $model, $current) : array_values((array) $current['missing']);

        return [
            'message' => 'Nguồn của kế hoạch 3D shot '.$plan->shot_id.' (bản '.$plan->revision.') đã đổi sau khi lập: '.implode('; ', $what).' — kế hoạch được đánh dấu cần cập nhật; lập lại và duyệt kế hoạch 3D, rồi xuất lại '.self::LABEL.'.',
            'stale' => ['models' => [], 'plans' => [(string) $plan->id]],
        ];
    }

    /**
     * @param  list<array{kind: string, id: string, sha256: string}>  $now  the sources of the model read now
     * @return list<string> the kinds of source of a 3D model that are no longer the ones it pinned, named as a person knows them: the approved design, the approved model sheet image, the approved Parts Detail images
     */
    private static function changedModelSources(Video3DModel $model, array $now): array
    {
        $labels = ['design' => 'thiết kế đã duyệt', 'model_sheet' => 'ảnh Model Sheet đã duyệt', 'parts_detail' => 'ảnh Parts Detail đã duyệt'];
        $pinned = is_array($model->sources_json) && $model->sources_json !== [] ? $model->sources_json : (array) ($model->manifest_json['sources'] ?? []);
        $byKind = static function (array $sources): array {
            $found = [];

            foreach ($sources as $source) {
                if (is_array($source)) {
                    $found[(string) ($source['kind'] ?? '')][] = ($source['id'] ?? '').'|'.($source['sha256'] ?? '');
                }
            }

            array_walk($found, static function (array &$pins): void {
                sort($pins);
            });

            return $found;
        };
        $was = $byKind($pinned);
        $is = $byKind($now);
        $changed = [];

        foreach (array_unique([...array_keys($labels), ...array_keys($was), ...array_keys($is)]) as $kind) {
            if (($was[$kind] ?? []) !== ($is[$kind] ?? [])) {
                $changed[] = $labels[$kind] ?? 'nguồn '.$kind;
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $current  Video3DSourceService::forShot() read now, ready
     * @return list<string> the sources of a 3D plan that are no longer the ones it pinned, named as a person knows them: the approved shot plan, the approved scene plan, the approved set, the approved reference image of a character, the 3D model in use, or — when none of those differs — the approved plate of the shot or the approved script (the descriptions of its persons), the two sources the plan does not list
     */
    private static function changedShotSources(Video3DShotPlan $plan, Video3DModel $model, array $current): array
    {
        $pinned = is_array($plan->sources_json) && $plan->sources_json !== [] ? $plan->sources_json : (array) ($plan->plan_json['sources'] ?? []);
        $now = (array) ($current['sources'] ?? []);
        $differs = static fn (string $key): bool => CanonicalJson::encode($pinned[$key] ?? null) !== CanonicalJson::encode($now[$key] ?? null);
        $people = static fn (array $rows): array => array_column(array_map(static fn (array $row): array => ['id' => (string) ($row['id'] ?? ''), 'pin' => ($row['artifact_id'] ?? '').'|'.($row['sha256'] ?? '')], array_filter($rows, 'is_array')), 'pin', 'id');
        $was = $people((array) ($pinned['characters'] ?? []));
        $is = $people((array) ($now['characters'] ?? []));
        $characters = array_values(array_filter(array_unique([...array_keys($was), ...array_keys($is)]), static fn (string $id): bool => ($was[$id] ?? null) !== ($is[$id] ?? null)));
        sort($characters);
        $inUse = (array) ($current['model'] ?? []);
        $changed = array_values(array_filter([
            $differs('shot_token') ? 'kế hoạch shot đã duyệt' : null,
            $differs('scene_token') ? 'bản chia scene đã duyệt' : null,
            $differs('environment_fingerprint') || $differs('location_id') ? 'bộ bối cảnh (Environment) đã duyệt' : null,
            $characters === [] ? null : 'ảnh tham chiếu đã duyệt của nhân vật '.implode(', ', $characters),
            ($inUse['id'] ?? null) !== (string) $model->id || ($inUse['sha256'] ?? null) !== (string) $model->model_sha256 ? 'Mô hình Moto 3D đang dùng không còn là bản '.$model->revision : null,
        ]));

        return $changed === [] ? ['ảnh nền đã duyệt của shot hoặc mô tả nhân vật trong kịch bản đã duyệt'] : $changed;
    }

    /**
     * @return ?string why the execution of the plan cannot be pinned by an export, in Vietnamese: it is required and the plan has none, or it does not pass the gate of a stored execution (the hash of the plan, the hash and pins of the execution, the libraries of now, the execution and camera checks — Video3DTaskSupport::executionProblems(), the gate Video3DShotService::problems() reads); null for a plan without an execution that is not required, and for one whose execution passes
     */
    private static function executionProblem(Video3DShotPlan $plan, Video3DModel $model, bool $required): ?string
    {
        $subject = 'Kế hoạch 3D của shot '.$plan->shot_id.' (bản '.$plan->revision.')';

        if ($plan->execution_json === null || (string) $plan->execution_sha256 === '') {
            return $required ? $subject.' chưa có kế hoạch thực thi — chế độ dựng đầy đủ chỉ xuất kế hoạch có kế hoạch thực thi hợp lệ, không xuất kế hoạch đơn giản; lập lại kế hoạch 3D. Chưa xuất video.' : null;
        }

        $problems = ! is_array($plan->plan_json) || ! hash_equals('sha256:'.(string) $plan->plan_sha256, Moto3DShotDraft::hash($plan->plan_json))
            ? [['document' => 'plan', 'code' => 'source.changed', 'path' => '/plan_sha256', 'message' => 'Kế hoạch đã lưu khác mã băm ghim trên bản kế hoạch.']]
            : Video3DShotService::withoutStoredContent($plan, Video3DShotService::performedProblems($plan, Video3DTaskSupport::executionProblems($plan->execution_json, [
                'plan_id' => (string) $plan->id,
                'plan_sha256' => (string) $plan->plan_sha256,
                'model_id' => (string) $model->id,
                'model_sha256' => (string) $model->model_sha256,
                'source_fingerprint' => (string) $plan->source_fingerprint,
                'execution_sha256' => $plan->execution_sha256,
            ], $plan->plan_json, $model->manifest_json, $plan->validation_json['execution'] ?? null)));

        return $problems === [] ? null : $subject.' có kế hoạch thực thi chưa qua kiểm trước khi xuất — '.Video3DTaskSupport::problemText($problems).' — chưa xuất video; lập lại bản đạt kiểm rồi duyệt.';
    }

    /**
     * The check of the executor on a request that pins an execution, before anything is rendered: the renderer supports execution, the document is there and hashes to its pin, and the libraries it was compiled and checked against are the ones of now. A request without an execution passes as before.
     *
     * @param  array<string, mixed>  $spec  the decoded request
     * @param  array<string, mixed>  $renderer  rendererVersion() now
     * @return ?array{0: string, 1: string} the failure code and why, in Vietnamese; null when the request may run
     */
    private static function executionRefusal(array $spec, array $renderer): ?array
    {
        if (! array_key_exists('execution', $spec) || $spec['execution'] === null) {
            return null;
        }

        $pinned = $spec['execution'];
        $document = is_array($pinned) ? ($pinned['document'] ?? null) : null;

        if (! in_array(self::EXECUTION_SUPPORT, (array) ($renderer['supports'] ?? []), true)) {
            return [self::RUNTIME_UNSUPPORTED, 'yêu cầu ghim kế hoạch thực thi nhưng bộ dựng '.(string) ($renderer['version'] ?? '?').' không hỗ trợ '.self::EXECUTION_SUPPORT.' — không dựng thay bằng kế hoạch đơn giản'];
        }

        if (! is_array($document) || $document === [] || ! hash_equals('sha256:'.(string) ($pinned['sha256'] ?? ''), Video3DTaskSupport::executionHash($document))) {
            return [self::RUNTIME_UNSUPPORTED, 'yêu cầu ghim kế hoạch thực thi nhưng thiếu tài liệu hoặc tài liệu khác mã băm đã ghim — không dựng thay bằng kế hoạch đơn giản'];
        }

        foreach (Video3DTaskSupport::libraryPins($document) as $key => $now) {
            if (CanonicalJson::encode($spec[$key] ?? null) !== CanonicalJson::encode($now)) {
                return ['precondition_failed', 'thư viện '.$key.' đã đổi từ lúc bấm xuất — kế hoạch thực thi ghim bản cũ, lập lại kế hoạch 3D rồi xuất'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $result  what Moto3DExportRunner::capture() answered
     * @return ?array<string, mixed> the check report of the capture (format REPORT) of this render: the one the result carries, else report.json in the work directory; null when there is none of this format and render
     */
    private static function reportOf(array $result, string $dir, string $renderId): ?array
    {
        $report = is_array($result['report'] ?? null) ? $result['report'] : null;
        $file = $dir.DIRECTORY_SEPARATOR.'report.json';

        if ($report === null && is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $report = is_array($decoded) ? $decoded : null;
        }

        return is_array($report) && ($report['format'] ?? null) === self::REPORT && (string) ($report['render_id'] ?? '') === $renderId ? $report : null;
    }

    /**
     * @param  array<string, mixed>  $report  a check report of a capture
     * @return list<string> every layer of the report that did not pass (data, executable, performance, file), each with its first problems by code, shot, step, actor, event, time and message; empty when every layer it holds passed
     */
    private static function failedLayers(array $report): array
    {
        $failed = [];

        foreach (['data', 'executable', 'performance', 'file'] as $layer) {
            $entry = $report['layers'][$layer] ?? null;

            if (! is_array($entry) || ($entry['ok'] ?? true) !== false) {
                continue;
            }

            $problems = array_values(array_filter((array) ($entry['problems'] ?? []), static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === 'error'));
            $lines = array_map(static fn (array $problem): string => '['.($problem['code'] ?? '—').'] '.implode(' · ', array_filter([
                $problem['shot_id'] ?? null,
                $problem['step_id'] ?? null,
                $problem['actor'] ?? null,
                ($problem['event_ids'] ?? []) === [] ? null : implode(',', (array) $problem['event_ids']),
                isset($problem['t_ms']) ? $problem['t_ms'].' ms' : null,
            ], static fn (mixed $value): bool => is_string($value) && $value !== '')).': '.($problem['message'] ?? ''), array_slice($problems, 0, 3));
            $failed[] = 'lớp '.$layer.($lines === [] ? '' : ' — '.implode('; ', $lines));
        }

        return $failed;
    }

    /**
     * @param  array<string, mixed>  $report  a check report of a capture with a failing layer
     * @return ?array<string, mixed> the report with content {ok false, label Moto3DRenderPolicy::CONTENT_LABEL, problems} when every error of every failing data, executable or performance layer is of the block class content (Moto3DRenderPolicy::contentSplit()) and no layer fails without an error: its frames are encoded and kept as the diagnostic of a shot that has not passed its content, its layers still fail, it is never a pass; null when any other problem fails a layer, which refuses the render
     */
    private static function contentReport(array $report): ?array
    {
        $content = [];

        foreach (['data', 'executable', 'performance', 'file'] as $layer) {
            $entry = $report['layers'][$layer] ?? null;

            if (! is_array($entry) || ($entry['ok'] ?? true) !== false) {
                continue;
            }

            $errors = array_values(array_filter((array) ($entry['problems'] ?? []), static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === 'error'));
            [$other, $found] = Moto3DRenderPolicy::contentSplit($errors);

            if ($found === [] || $other !== []) {
                return null;
            }

            $content = [...$content, ...$found];
        }

        return $content === [] ? null : ['content' => ['ok' => false, 'label' => Moto3DRenderPolicy::CONTENT_LABEL, 'problems' => $content]] + $report;
    }

    /**
     * @param  array<string, mixed>  $check  VideoRenderExecutionService::checkClipFile() of the MP4
     * @param  array<string, mixed>  $output  the pinned output of the request
     * @return array{ok: bool, frames: int, width: ?int, height: ?int, fps: int, codec: ?string, pixel_format: ?string, duration_ms: ?int, audio_streams: ?int, problems: list<array{code: string, message: string}>} the file layer of the check report, as ffprobe and the full decode measured the MP4
     */
    private static function fileLayer(array $check, int $frames, array $output): array
    {
        $measured = (array) ($check['measured'] ?? []);
        $ok = (bool) ($check['passed'] ?? false) && (int) ($measured['audio_streams'] ?? 0) === 0;

        return [
            'ok' => $ok,
            'frames' => (int) ($measured['frames'] ?? $frames),
            'width' => isset($measured['width']) ? (int) $measured['width'] : null,
            'height' => isset($measured['height']) ? (int) $measured['height'] : null,
            'fps' => (int) $output['fps'],
            'codec' => isset($measured['codec']) ? (string) $measured['codec'] : null,
            'pixel_format' => isset($measured['pixel_format']) ? (string) $measured['pixel_format'] : null,
            'duration_ms' => isset($measured['duration_ms']) ? (int) $measured['duration_ms'] : null,
            'audio_streams' => isset($measured['audio_streams']) ? (int) $measured['audio_streams'] : null,
            'problems' => $ok ? [] : [['code' => (string) ($check['code'] ?? 'output_contract_mismatch'), 'message' => 'File MP4 không đạt kiểm tra: '.(string) ($check['reason'] ?? 'file có luồng tiếng').'.']],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $assets  the asset pins of the plan (assetPins()), null when no asset is bound to it
     * @param  list<array{id: string, framing: ?string, face_visibility: ?string, path: string}>  $people  the people of the approved shot as the checks read them (Moto3DCameraCheck::sourceContext() people)
     * @return array<string, mixed> the request of the export: what it is, the project and shot, the plan and model by id, revision, hash and whole document, the preset, the output, the renderer, the hash of the environment catalogue (catalog_sha256, Moto3DEnvironmentCatalog::sha256()) and the media policy of the file; a pure function of them, so the same inputs give the same hash. The two documents are frozen typed by their schemas (Moto3DStructure::plan(), ::model()), so the stored JSON holds an empty object as {} — the form the JS engine reads; their sha256 beside them stays the pin of the record, taken from its arrays. A plan with an execution adds it by plan id, hash and whole document (typed by Moto3DStructure::execution()) with the pins of the behavior and prop catalogues, the tolerances, the compiler and the checker it was compiled and checked against, so the hash of the request covers them, and the people of the shot (framing, face visibility) the checks of the page hold the frames to; a plan without one gives the request of before. Asset pins, when there are any, are the key assets (records and sha256 of every file the page loads), so the hash of the request, which is the reuse key, covers them; a plan no asset is bound to gives the request of before
     */
    private function request(string $projectId, Video3DShotPlan $plan, Video3DModel $model, ?array $assets = null, array $people = []): array
    {
        $preset = Video3DTaskSupport::preset((int) ($plan->plan_json['output']['fps'] ?? Moto3DShotDraft::FPS));
        $fps = (int) $preset['fps'];
        $duration = (int) $plan->plan_json['output']['duration_ms'];
        $frames = self::frameCount($duration, $fps);
        $fileMs = intdiv($frames * 1000, $fps);

        return [
            'kind' => self::KIND,
            'format' => self::FORMAT,
            'provider' => self::PROVIDER,
            'label' => self::LABEL,
            'project_id' => $projectId,
            'shot' => ['id' => (string) $plan->shot_id],
            'plan' => ['id' => (string) $plan->id, 'revision' => (int) $plan->revision, 'sha256' => (string) $plan->plan_sha256, 'document' => Moto3DStructure::plan($plan->plan_json)],
            'model' => ['id' => (string) $model->id, 'revision' => (int) $model->revision, 'sha256' => (string) $model->model_sha256, 'document' => Moto3DStructure::model($model->manifest_json)],
            'preset' => $preset,
            'output' => ['width' => (int) $preset['width'], 'height' => (int) $preset['height'], 'fps' => $fps, 'duration_ms' => $duration, 'frames' => $frames, 'file_duration_ms' => $fileMs, 'state_at_ms' => $duration, 'seed' => $plan->plan_json['output']['seed'] ?? null, 'verify_seek' => self::verifySeekMode()],
            'renderer' => self::rendererVersion(),
            'catalog_sha256' => $plan->plan_json['environment']['catalog_sha256'],
            'media_policy' => [
                'version' => 'moto3d-reference-media-v1',
                'duration_ms' => $fileMs,
                'duration_tolerance_ms' => (int) $preset['duration_tolerance_ms'],
                'output_size' => [(int) $preset['width'], (int) $preset['height']],
                'used_start_ms' => 0,
                'used_end_ms' => $fileMs,
                'audio' => MotoContract::AUDIO_ALLOW_SILENT,
                'av_drift_ms' => null,
                'fps' => $fps,
                'frames' => $frames,
                'codec' => (string) $preset['codec'],
                'pixel_format' => (string) $preset['pix_fmt'],
                'sar' => (string) $preset['sar'],
            ],
        ] + ($plan->execution_json === null ? [] : [
            'execution' => ['plan_id' => (string) $plan->id, 'sha256' => (string) $plan->execution_sha256, 'document' => Moto3DStructure::execution($plan->execution_json)],
        ] + array_intersect_key((array) ($plan->execution_json['pins'] ?? []), array_flip(['behaviors', 'props', 'tolerances', 'compiler', 'checker'])) + ($people === [] ? [] : ['people' => $people]))
            + (Video3DShotService::isLayoutOnly($plan) ? ['reference_kind' => Video3DShotService::LAYOUT_ONLY, 'unperformed' => Video3DShotService::unperformedOf($plan)] : [])
            + ($assets === null ? [] : ['assets' => $assets])
            + Video3DTaskSupport::renderPolicyInput($plan->validation_json['execution'] ?? null)
            + ($plan->execution_json === null ? [] : ['approved_steps' => Video3DTaskSupport::executionContext((array) ($plan->validation_json['execution']['steps'] ?? []), (array) $plan->plan_json, (array) $model->manifest_json)['approved_steps']])
            + (isset($plan->validation_json['build']['warnings']) ? ['planner_warnings' => $plan->validation_json['build']['warnings']] : []);
    }

    /**
     * The asset pins an export of the plan makes (set ASSET_SET of the store, Moto3DAssetCatalog::pins()) after the files,
     * licence files and compatibility of every pinned record pass (Moto3DAssetCatalog::pinProblems()). Each person is
     * given the body and the height its description in the approved script states (Moto3DCharacterBody::castForShot() of
     * the sources of the shot: roles for the character:<role> bindings, `people` of the block), the default body of the
     * configuration when it states no sex; sources without script characters pin the persons as before.
     *
     * @param  ?array<string, mixed>  $sources  Video3DSourceService::forShot() of the shot of the plan, read at this click
     * @return ?array<string, mixed> null when no asset of the set is bound to the plan
     *
     * @throws RuntimeException in Vietnamese naming each asset that is missing, off its pin, without its licence or not playable, or a body the set binds to no asset; nothing was made
     */
    private static function assetPins(Video3DShotPlan|array $plan, ?array $sources = null): ?array
    {
        $document = $plan instanceof Video3DShotPlan ? (array) $plan->plan_json : (array) $plan['plan'];
        $execution = $plan instanceof Video3DShotPlan ? $plan->execution_json : ($plan['execution'] ?? null);
        $shotId = (string) ($document['shot_id'] ?? '');
        try {
            $cast = $sources === null ? [] : Moto3DCharacterBody::castForShot($sources, self::ASSET_SET);
            $pins = Moto3DAssetCatalog::pins(self::ASSET_SET, $document, is_array($execution) ? $execution : null, Moto3DCharacterBody::roles($cast), Moto3DCharacterBody::people($cast, (string) config(Moto3DCharacterBody::DEFAULT_BODY_CONFIG)));
        } catch (\InvalidArgumentException|RuntimeException $e) {
            throw new RuntimeException('Kho tài nguyên 3D chưa ghim được cho shot '.$shotId.': '.$e->getMessage().' Chưa xuất video.');
        }

        if ($pins !== null && ($problems = Moto3DAssetCatalog::pinProblems($pins)) !== []) {
            throw new RuntimeException('Tài nguyên 3D của shot '.$shotId.' chưa dùng được — '.Moto3DAssetCatalog::text($problems).' — chưa xuất video, không dựng thay bằng hình khối.');
        }

        return $pins;
    }

    /** @return array<string, mixed> the same model, execution, libraries, asset selection and people of the shot used by a new export (the persons cast from the sources of the shot read now), without creating a render or changing approval */
    public function previewInput(array $model, array $view): array
    {
        $execution = is_array($view['execution'] ?? null) ? $view['execution'] : null;
        $projectId = $view['plan']['project_id'] ?? null;
        $shotId = $view['plan']['shot_id'] ?? null;
        $sources = is_string($projectId) && is_string($shotId) ? $this->sources->forShot($projectId, $shotId) : null;
        $assets = self::assetPins($view, $sources);
        $people = $execution === null || ! is_array($sources['shot'] ?? null) ? [] : (array) (Moto3DCameraCheck::sourceContext($sources['shot'])['people'] ?? []);

        return [
            'mode' => 'shot', 'model' => $model, 'plan' => $view['plan'], 'execution' => $execution,
            'problems' => array_values((array) ($view['problems'] ?? [])),
            'catalog' => Moto3DEnvironmentCatalog::forEnvironment($view['plan']['environment']), 'catalog_sha256' => $view['plan']['environment']['catalog_sha256'],
        ] + ($execution === null ? [] : [
            'props' => Moto3DPropCatalog::runtime(Moto3DPropCatalog::pinOf($execution)), 'tolerances' => json_decode(Moto3DTolerances::json(Moto3DTolerances::pinOf($execution)), false, 64, JSON_THROW_ON_ERROR),
        ]) + ($assets === null ? [] : ['assets' => $assets]) + ($people === [] ? [] : ['people' => $people])
            + Video3DTaskSupport::renderPolicyInput($view['validation']['execution'] ?? $view['plan']['validation']['execution'] ?? null)
            + ($execution === null ? [] : ['approved_steps' => Video3DTaskSupport::executionContext((array) ($view['validation']['execution']['steps'] ?? []), (array) $view['plan'], $model)['approved_steps']])
            + (isset($view['validation']['build']['warnings']) ? ['planner_warnings' => $view['validation']['build']['warnings']] : []);
    }

    /**
     * @param  array<string, mixed>  $spec  the decoded request
     * @return ?array{0: RenderFailureClass, 1: string, 2: string} the failure of a request whose pinned assets are not on disk as pinned: class, code (asset.*), Vietnamese message; null for a request without assets and for one whose files hold
     */
    private static function assetRefusal(array $spec): ?array
    {
        if (! array_key_exists('assets', $spec)) {
            return null;
        }

        $problems = Moto3DAssetCatalog::verify($spec['assets']);

        if ($problems === []) {
            return null;
        }

        return [$problems[0]['code'] === Moto3DAssetCatalog::PINS_INVALID ? RenderFailureClass::INVALID_REQUEST : RenderFailureClass::ARTIFACT_INTEGRITY, (string) $problems[0]['code'], Str::limit('Không xuất được: tài nguyên 3D đã ghim không còn như lúc bấm xuất — '.Moto3DAssetCatalog::text($problems).' — không dựng thay bằng hình khối, không ghép video.', 1000)];
    }

    /**
     * @param  array<string, mixed>  $report  the check report of the capture of a request of camera and layout only
     * @param  list<string>  $unperformed  the bindings the request pinned as not performed
     * @return array<string, mixed> the report with reference {kind, unperformed} and, in every layer, the problems whose binding_id is one of those bindings moved to not_performed, each {status: not_performed, ok: null}: such a layer is never a pass (ok null when nothing else fails it), any other problem still fails it
     */
    private static function layoutOnlyReport(array $report, array $unperformed): array
    {
        foreach (['data', 'executable', 'performance'] as $layer) {
            if (! is_array($report['layers'][$layer] ?? null)) {
                continue;
            }

            $kept = [];
            $apart = array_values((array) ($report['layers'][$layer]['not_performed'] ?? []));

            foreach ((array) ($report['layers'][$layer]['problems'] ?? []) as $problem) {
                $binding = is_array($problem) ? ($problem['binding_id'] ?? null) : null;

                if (is_string($binding) && in_array($binding, $unperformed, true)) {
                    $apart[] = ['status' => 'not_performed', 'ok' => null] + $problem;
                } else {
                    $kept[] = $problem;
                }
            }

            $failing = array_filter($kept, static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === 'error') !== [];
            $report['layers'][$layer]['problems'] = $kept;
            $report['layers'][$layer]['not_performed'] = $apart;

            if ($apart !== []) {
                $report['layers'][$layer]['ok'] = $failing ? false : null;
            }
        }

        $report['reference'] = ['kind' => Video3DShotService::LAYOUT_ONLY, 'unperformed' => array_values($unperformed)];

        return $report;
    }

    /**
     * @param  array<string, mixed>  $approved  Moto3DShotSource::approved()
     * @param  array<string, mixed>  $row  the shot of the approved shot plan
     * @return VideoShot the moto clip shot of this revision of the shot plan, read as it is when it exists (its inputs and intent are never touched), else made with the inputs a first Phase 10 dispatch would give it
     *
     * @throws RuntimeException when the shot row of this revision belongs to another shot plan
     */
    private function motionShot(string $projectId, array $approved, int $revision, array $row, int $order): VideoShot
    {
        $session = $this->factory->sessionFor($projectId);
        $code = (string) $row['id'];
        $shot = $this->shots->lockShotOfSession((string) $session->id, $revision, $code, SceneShotFactory::KIND);

        if ($shot !== null) {
            if (($shot->metadata_json['moto_clip']['shot_plan_stage_id'] ?? null) !== $approved['stage_id']) {
                throw new RuntimeException("Shot {$code} ở revision này đang gắn với một kế hoạch shot khác — chưa có gì được tạo.");
            }

            return $shot;
        }

        return $this->shots->refreshShot($this->shots->createShot([
            'session_id' => $session->id,
            'beat' => mb_substr($code, 0, 40),
            'shot_code' => $code,
            'shot_type' => MotoClipRenderService::SHOT_TYPE,
            'kind' => SceneShotFactory::KIND,
            'plan_revision' => $revision,
            'scene_status' => 'keyframe_ready',
            'compiled_prompt' => '',
            'spec_json' => SceneShotFactory::specOf(['title' => $code, 'purpose' => $row['purpose'] ?? null, 'motion' => $row['action'] ?? null, 'camera' => $row['camera'] ?? null]),
            'metadata_json' => ['moto_clip' => ['project_id' => $projectId, 'shot_plan_stage_id' => $approved['stage_id'], 'shot_id' => $code, 'scene_id' => $row['scene'] ?? null, 'token' => $approved['token']]],
            'shot_index' => $order,
        ]));
    }

    /**
     * Starts the executor of a queued row as a hidden background process.
     */
    private function launch(string $renderId, string $projectId, string $baseUrl): void
    {
        $dir = $this->storage->disk((string) config('video.moto3d.disk'))->path((string) config('video.moto3d.work_dir').'/'.$projectId.'/3d');

        if (! $this->launcher->launch(['video:3d-export', $renderId, '--base-url='.$baseUrl], $dir.DIRECTORY_SEPARATOR.'export-'.$renderId.'.log')) {
            DB::transaction(function () use ($renderId): void {
                $render = $this->renders->lockMotionReference($renderId);

                if ($render !== null && $render->execution_status === RenderStatus::QUEUED) {
                    $this->close($render, RenderStatus::FAILED, self::NOT_STARTED, 'Không khởi động được tiến trình nền php artisan video:3d-export (đặt VIDEO_3D_PHP_BIN) — chưa có gì được dựng.');
                }
            }, attempts: 3);
        }
    }

    /**
     * @return string the scheme and host the executor opens the capture page on: the one given, else the host of the current request when it is a loopback or configured host of this application, else video.moto3d.capture_base_url
     */
    private function baseUrl(?string $given): string
    {
        $configured = rtrim((string) config('video.moto3d.capture_base_url'), '/');

        if ($given !== null && preg_match('#^https?://[^/?\#]+$#', rtrim($given, '/')) === 1) {
            return rtrim($given, '/');
        }

        if (app()->runningInConsole() || ! app()->bound('request')) {
            return $configured;
        }

        $request = request();
        $host = strtolower($request->getHost());
        $allowed = array_filter([parse_url($configured, PHP_URL_HOST), parse_url((string) config('app.url'), PHP_URL_HOST), '127.0.0.1', 'localhost', '::1']);

        return in_array($host, array_map('strtolower', $allowed), true) ? $request->getSchemeAndHttpHost() : $configured;
    }

    /**
     * @param  array<string, mixed>  $watch
     * @return bool whether the run goes on: no cancel file, inside its total time, and its lease renewed when due
     */
    private function tick(string $renderId, string $token, string $dir, array &$watch): bool
    {
        if (is_file($dir.DIRECTORY_SEPARATOR.self::CANCEL_FILE)) {
            $watch['stop'] = 'cancelled';

            return false;
        }

        if (microtime(true) - $watch['started'] > (int) config('video.moto3d.timeouts.total_seconds') + (int) config('video.moto3d.timeouts.encode_seconds')) {
            $watch['stop'] = 'timeout';

            return false;
        }

        if (microtime(true) - $watch['beat'] >= (int) config('video.moto3d.heartbeat_seconds')) {
            try {
                $this->lease->heartbeat($renderId, $token, self::WORKER);
                $watch['beat'] = microtime(true);
            } catch (Throwable) {
                $watch['stop'] = 'lease_lost';

                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $watch
     * @return bool whether the row is still held: the progress is written when the stage changed or when due, guarded by the lease
     */
    private function writeProgress(string $renderId, string $token, array &$watch, bool $force): bool
    {
        if (! $force && (microtime(true) - $watch['written']) * 1000 < (int) config('video.moto3d.progress_every_ms')) {
            return true;
        }

        $watch['written'] = microtime(true);
        $written = $this->renders->recordArtifactIfLeaseHeld($renderId, $token, self::WORKER, $this->clock->now(), [
            'provider_last_poll_response_json' => json_encode(self::progressDocument($watch), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        if ($written !== 1) {
            $watch['stop'] = 'lease_lost';

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $watch
     * @return array{version: string, stage: string, frame: int, frames: int, at: string, log: list<string>, report?: array<string, mixed>, seek_check?: array<string, mixed>} with the check report of the capture once it gave one and the result of its seek check once the capture ended, so a run that fails keeps its problems on its row
     */
    private static function progressDocument(array $watch): array
    {
        return ['version' => self::PROGRESS, 'stage' => (string) $watch['stage'], 'frame' => (int) $watch['frame'], 'frames' => (int) $watch['frames'], 'at' => date(DATE_ATOM), 'log' => array_values((array) ($watch['log'] ?? []))]
            + (is_array($watch['report'] ?? null) ? ['report' => $watch['report']] : [])
            + (is_array($watch['seek_check'] ?? null) ? ['seek_check' => $watch['seek_check']] : []);
    }

    /**
     * @param  array<string, mixed>  $watch
     * @return array{0: bool, 1: string} why the run stopped; a timeout ends the row here, a cancel or a lost lease was ended by whoever took the row
     */
    private function stopped(string $renderId, string $token, array $watch): array
    {
        if ($watch['stop'] === 'timeout') {
            return $this->fail($renderId, $token, RenderFailureClass::INTERNAL, self::TIMED_OUT, 'Xuất video quá thời gian cho phép (đang '.$this->stageText($watch).') — đã dừng Chrome và FFmpeg của lượt này.');
        }

        if ($watch['stop'] === 'cancelled') {
            DB::transaction(function () use ($renderId): void {
                $render = $this->renders->lockMotionReference($renderId);

                if ($render !== null && ! $render->isTerminal()) {
                    $this->close($render, RenderStatus::CANCELLED, self::CANCELLED, 'Đã huỷ theo yêu cầu — không có file nào được dùng.');
                }
            }, attempts: 3);

            return [false, 'cancelled'];
        }

        return [false, $this->renders->findExecutionStatus($renderId) === RenderStatus::CANCELLED ? 'cancelled' : 'lease_lost'];
    }

    /**
     * @param  array<string, mixed>  $watch
     * @param  list<string>  $log  the last errors the page printed
     * @return string the failure of the executor in Vietnamese, with where it stopped and its own words
     */
    private function captureMessage(string $code, string $message, array $watch, array $log): string
    {
        $prefix = match (true) {
            in_array($code, ['chrome_launch_failed', 'devtools_timeout', 'cdp_closed', 'cdp_error'], true) => 'Không điều khiển được Chrome headless ('.(string) config('video.moto3d.chrome_bin').')',
            in_array($code, ['load_failed', 'load_timeout', 'load_failed_timeout', 'capture_missing'], true) => 'Trang dựng 3D không tải được mô hình và kế hoạch',
            $code === 'frame_count_mismatch' => 'Trang dựng 3D tính số khung khác yêu cầu đã ghim',
            in_array($code, ['frame_failed', 'frame_timeout', 'frame_invalid'], true) => 'Dựng khung '.((int) $watch['frame'] + 1).'/'.(int) $watch['frames'].' lỗi',
            in_array($code, ['view_failed', 'view_failed_timeout', 'view_invalid', 'glb_failed', 'glb_failed_timeout', 'glb_invalid'], true) => 'Không xuất được ảnh kiểm tra hoặc GLB',
            $code === 'total_timeout' => 'Bộ xuất chạy quá thời gian cho phép',
            $code === 'parent_gone' => 'Tiến trình PHP điều khiển bộ xuất đã dừng',
            $code === 'execution_check_failed' => 'Bộ kiểm kế hoạch thực thi trên trang dựng chặn lượt này — không ghép video, không chuyển sang dựng đơn giản',
            $code === 'execution_runtime_unsupported' => 'Trang dựng 3D không chạy được kế hoạch thực thi đã ghim — không dựng thay bằng kế hoạch đơn giản',
            $code === 'report_invalid' => 'Trang dựng 3D trả báo cáo kiểm không đúng định dạng '.self::REPORT,
            default => 'Bộ xuất 3D dừng với lỗi '.$code,
        };

        return Str::limit($prefix.': '.$message.($log === [] ? '' : ' — lỗi trang: '.implode(' | ', $log)), 1000);
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return string where an export is, in words: its stage and, while rendering frames, the frame
     */
    private function stageText(array $progress): string
    {
        $stage = (string) ($progress['stage'] ?? 'queued');
        $text = mb_strtolower(self::STAGE_TEXT[$stage] ?? $stage);

        return $stage === 'frames' ? $text.' '.(int) ($progress['frame'] ?? 0).'/'.(int) ($progress['frames'] ?? 0) : $text;
    }

    /**
     * @return array<string, mixed> progress() of a row
     */
    private function progressOf(VideoRender $render): array
    {
        $spec = json_decode((string) $render->render_request_json, true);
        $spec = is_array($spec) ? $spec : [];
        $stored = (array) ($render->provider_last_poll_response_json ?? []);
        $frames = (int) ($stored['frames'] ?? ($spec['output']['frames'] ?? 0));
        $state = $render->execution_status;
        $status = match (true) {
            $state === RenderStatus::QUEUED => 'queued',
            $state === RenderStatus::SUCCEEDED => 'succeeded',
            $state === RenderStatus::CANCELLED || $render->failure_code === self::CANCELLED => 'cancelled',
            $state === RenderStatus::FAILED => 'failed',
            default => 'running',
        };
        $stage = match ($status) {
            'queued' => 'queued',
            'succeeded' => 'done',
            'cancelled', 'failed' => $status,
            default => (string) ($stored['stage'] ?? 'launch'),
        };
        $frame = $status === 'succeeded' ? $frames : (int) ($stored['frame'] ?? 0);
        $percent = match (true) {
            $stage === 'frames' && $frames > 0 => 5 + intdiv(80 * $frame, $frames),
            isset(self::PERCENT[$stage]) => self::PERCENT[$stage],
            default => 0,
        };
        $video = (array) ($render->artifact_manifest['artifacts'][0] ?? []);

        return [
            'render_id' => (string) $render->id,
            'label' => self::LABEL,
            'shot_id' => isset($spec['shot']['id']) ? (string) $spec['shot']['id'] : null,
            'plan' => isset($spec['plan']) ? ['id' => (string) $spec['plan']['id'], 'revision' => (int) $spec['plan']['revision'], 'sha256' => (string) $spec['plan']['sha256']] : null,
            'model' => isset($spec['model']) ? ['id' => (string) $spec['model']['id'], 'revision' => (int) $spec['model']['revision'], 'sha256' => (string) $spec['model']['sha256']] : null,
            'execution' => is_array($spec['execution'] ?? null) ? ['plan_id' => (string) ($spec['execution']['plan_id'] ?? ''), 'sha256' => (string) ($spec['execution']['sha256'] ?? '')] : null,
            'reference' => ($spec['reference_kind'] ?? null) === Video3DShotService::LAYOUT_ONLY ? ['kind' => Video3DShotService::LAYOUT_ONLY, 'unperformed' => array_values((array) ($spec['unperformed'] ?? []))] : null,
            'report' => is_array($render->artifact_manifest['report'] ?? null) ? $render->artifact_manifest['report'] : (is_array($stored['report'] ?? null) ? $stored['report'] : null),
            'seek_check' => is_array($render->artifact_manifest['seek_check'] ?? null) ? $render->artifact_manifest['seek_check'] : (is_array($stored['seek_check'] ?? null) ? $stored['seek_check'] : null),
            'status' => $status,
            'execution_status' => $state->value,
            'stage' => $stage,
            'frame' => $frame,
            'frames' => $frames,
            'percent' => $status === 'failed' || $status === 'cancelled' ? 0 : min(100, $percent),
            'message' => match ($status) {
                'succeeded' => 'Đã xuất xong '.self::LABEL.' ('.$frames.' khung).',
                'failed' => (string) $render->failure_message,
                'cancelled' => 'Đã huỷ.',
                default => $this->stageText($stored + ['stage' => $stage]),
            },
            'heartbeat_at' => $render->heartbeat_at?->format(DATE_ATOM),
            'started_at' => $render->execution_started_at?->format(DATE_ATOM),
            'finished_at' => $render->execution_completed_at?->format(DATE_ATOM),
            'created_at' => $render->created_at?->format(DATE_ATOM),
            'error' => in_array($status, ['failed', 'cancelled'], true) ? ['code' => (string) $render->failure_code, 'message' => (string) $render->failure_message] : null,
            'artifact' => $status === 'succeeded' && $video !== [] ? [
                'path' => (string) ($video['path'] ?? ''),
                'sha256' => (string) ($video['sha256'] ?? ''),
                'bytes' => (int) ($video['bytes'] ?? 0),
                'duration_ms' => (int) ($video['duration_ms'] ?? 0),
                'width' => (int) ($video['width'] ?? 0),
                'height' => (int) ($video['height'] ?? 0),
                'fps' => (int) ($video['fps'] ?? 0),
                'frames' => (int) ($video['frames'] ?? 0),
            ] : null,
        ];
    }

    /**
     * @return VideoRender the motion reference export of the project
     *
     * @throws RuntimeException when there is none with that id in the project
     */
    private function ownedRender(string $projectId, string $renderId): VideoRender
    {
        $this->requireAvailable();
        $render = Str::isUuid($renderId) ? $this->renders->findMotionReference($renderId) : null;
        $spec = $render === null ? null : json_decode((string) $render->render_request_json, true);

        if ($render === null || $render->provider !== self::PROVIDER || ! is_array($spec) || ($spec['project_id'] ?? null) !== $projectId) {
            throw new RuntimeException('Không tìm thấy lượt xuất Video tham chiếu chuyển động này trong dự án.');
        }

        return $render;
    }

    /**
     * @param  VideoRender  $render  a row the caller holds locked, not ended
     * @return void the row ended with that status, code and message, its open attempt abandoned, its claim and lease cleared
     */
    private function close(VideoRender $render, RenderStatus $status, string $code, string $message): void
    {
        $this->renderAttempts->abandonOpenAttempt((string) $render->id, (int) $render->attempt_count, $code, Str::limit($message, 500));
        $this->renders->saveRender($render, [
            'execution_status' => $status,
            'failure_class' => RenderFailureClass::INTERNAL,
            'failure_code' => $code,
            'failure_message' => Str::limit($message, 1000),
            'claim_token' => null,
            'claimed_by' => null,
            'claimed_at' => null,
            'heartbeat_at' => null,
            'lease_expires_at' => null,
            'execution_completed_at' => $this->clock->now(),
            'execution_version' => (int) $render->execution_version + 1,
        ]);
    }

    /** @return array{0: bool, 1: string} the row failed with that code by the executor that holds it; a lost lease leaves it to whoever took it */
    private function fail(string $renderId, string $token, RenderFailureClass $class, string $code, string $message): array
    {
        try {
            $this->failures->fail($renderId, $token, $class, Str::limit($code, 60, ''), Str::limit($message, 1000), self::WORKER);
        } catch (Throwable) {
            return [false, 'lease_lost_before_failure'];
        }

        return [false, $code];
    }

    /**
     * @return array<string, mixed> the stored GLB and views of a 3D model revision, from its previews_json
     */
    private function modelArtifacts(Video3DModel $model): array
    {
        $previews = (array) ($model->previews_json ?? []);

        return [
            'glb' => ['path' => (string) $model->glb_path, 'sha256' => (string) $model->glb_sha256, 'bytes' => (int) ($previews['glb']['bytes'] ?? 0)],
            'views' => (array) ($previews['views'] ?? []),
            'model_sha256' => (string) ($previews['model_sha256'] ?? $model->model_sha256),
            'renderer' => (array) ($previews['renderer'] ?? []),
            'exported_at' => (string) ($previews['exported_at'] ?? ''),
        ];
    }

    /**
     * @param  string  $status  the status of an export, progress() status
     * @return bool whether the export has ended (ENDED): succeeded, failed or cancelled
     */
    public static function ended(string $status): bool
    {
        return in_array($status, self::ENDED, true);
    }

    /**
     * The MP4 of one finished export of the shot, in two steps:
     * 1. requireExportOfShot(): the export is of the project and of that shot, before anything else, so a request of another shot
     *    reads nothing and changes nothing;
     * 2. progress(): where the export stands — it closes a lost process first — and the path of its file.
     *
     * @return ?array{disk: string, path: string, name: string} the disk and the path its file is kept at and the name it is downloaded
     * as; null when the export is not of the project, not of that shot, or has no file
     */
    public function exportFile(string $projectId, string $shotId, string $renderId): ?array
    {
        try {
            $this->requireExportOfShot($projectId, $shotId, $renderId);
            $state = $this->progress($projectId, $renderId);
        } catch (RuntimeException) {
            return null;
        }

        $path = (string) ($state['artifact']['path'] ?? '');

        if ($path === '') {
            return null;
        }

        return [
            'disk' => (string) config('video.veo.disk'),
            'path' => $path,
            'name' => 'video-tham-chieu-chuyen-dong-'.$shotId.'-'.substr($renderId, 0, 8).'.mp4',
        ];
    }

    /**
     * @param  string  $name  the name of one exported file: model.glb, or view_<view>.png of a standard check view
     * @return ?array{disk: string, path: string} where that exported file of a model revision of the project is kept, on the disk of
     * the 3D module; null when it is not there (never exported, or exported without it)
     */
    public function modelFile(string $projectId, string $modelId, string $name): ?array
    {
        $disk = (string) config('video.moto3d.disk');
        $path = self::modelBase($projectId, $modelId).'/'.$name;

        return $this->storage->disk($disk)->exists($path) ? ['disk' => $disk, 'path' => $path] : null;
    }

    /**
     * @return array{running: bool, last: ?string, at: ?int} where the background export of the GLB and check views of one model
     * revision stands on this machine, read from its own directory: running while its work directory is there and younger than the
     * time limit of a model export (video.moto3d.timeouts.model_seconds) plus a minute; the last line its process wrote to
     * export.log and when that log was written, null when there is no log
     */
    public function modelExportState(string $projectId, string $modelId): array
    {
        $directory = $this->modelDir($projectId, $modelId);
        $workDirectory = $directory.DIRECTORY_SEPARATOR.'work';
        $logFile = $directory.DIRECTORY_SEPARATOR.'export.log';
        $logLines = is_file($logFile) ? array_values(array_filter(array_map('trim', (array) @file($logFile, FILE_IGNORE_NEW_LINES)), static fn (string $line): bool => $line !== '')) : [];
        $timeLimitSeconds = (int) config('video.moto3d.timeouts.model_seconds') + 60;
        $running = is_dir($workDirectory) && time() - (int) @filemtime($workDirectory) <= $timeLimitSeconds;

        return [
            'running' => $running,
            'last' => $logLines === [] ? null : Str::limit((string) end($logLines), 500),
            'at' => is_file($logFile) ? (int) @filemtime($logFile) : null,
        ];
    }

    /**
     * @return string where the exported files of one 3D model revision are kept on the disk of the 3D module: <work_dir>/<project>/3d/models/<model>
     */
    private static function modelBase(string $projectId, string $modelId): string
    {
        return (string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/models/'.$modelId;
    }

    /**
     * @return string the directory of the artifacts of one 3D model revision on this machine: the full path of modelBase()
     */
    private function modelDir(string $projectId, string $modelId): string
    {
        return $this->storage->disk((string) config('video.moto3d.disk'))->path(self::modelBase($projectId, $modelId));
    }

    /**
     * Removes one work directory of this module and nothing outside it; Chrome on Windows may hold its profile a moment after exit.
     */
    private function cleanup(string $dir): void
    {
        $root = realpath($this->storage->disk((string) config('video.moto3d.disk'))->path((string) config('video.moto3d.work_dir')));
        $real = realpath($dir);

        if ($root === false || $real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR) || ! str_contains(str_replace('\\', '/', $real), '/3d/')) {
            return;
        }

        for ($try = 0; $try < 5 && is_dir($real); $try++) {
            File::deleteDirectory($real);

            if (is_dir($real)) {
                usleep(400000);
            }
        }
    }
}
