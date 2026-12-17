<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Jobs\Video\RunVideo3DBatchJob;
use App\Models\Video3DBatch;
use App\Models\Video3DShotPlan;
use App\Models\VideoRender;
use App\Repositories\Interfaces\Video3DBatchRepositoryInterface;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto3D\Moto3DExecutionCheck;
use App\Video\Moto3D\Moto3DFilmShotAdapter;
use App\Video\Moto3D\Moto3DProcessLauncher;
use App\Video\Moto3D\Moto3DRenderPolicy;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DShotSource;
use App\Video\Queue\VideoQueues;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * The run of the whole 3D film of a project (video_3d_batches, kind film), behind the buttons of the block "Xem trước toàn
 * timeline 3D" and the command video:3d-film. It never approves a source and calls no model: it reads the shots of the approved
 * shot plan, asks Video3DShotService::planningNeeds() which plan each shot can reuse and which the code planner must make, and
 * its worker plans those by code (Video3DShotService::planByCode()) in timeline order, free, then the batch is prepared again; it
 * shows the coverage of the actor–step pairs and every problem, approves the prepared revisions in one call
 * (Video3DShotService::approveSet(), all or nothing), then a worker exports every shot with its execution required
 * (Video3DRenderService::export(requireExecution: true), which reuses a finished render of the same pins), composes the timeline
 * (Video3DTimelineService::compose()) and checks every report and file. A shot the code planner cannot plan is blocked with its
 * problems, and a plan of camera and layout only is rendered as an auxiliary reference whose shot is never counted as
 * performed, so such a batch never ends succeeded.
 *
 * States: pending → preparing → needs_review → ready → rendering → composing → checking → succeeded, or blocked (a source, a
 * coverage or a content problem), failed (a technical error after its bounded retries), cancelling → cancelled, stale (a source or a
 * pinned revision changed). Only the worker holding the claim (Video3DBatchRepositoryInterface::claim(), a lease it renews) moves
 * a batch it works on; every write is a conditional transition on lock_version, so two workers never both act and a click from
 * an older page changes nothing. Progress lives in progress_json, so a worker that stops is replaced by another one at the next
 * recover (video:3d-film --recover) or a click on "Tiếp tục". With the video queue on the worker is RunVideo3DBatchJob, one tick
 * per run, dispatched again with its token; with it off the worker is a hidden background `php artisan video:3d-film {project}
 * --work={batch}`, as the export of one shot is. Every call into the shot, render and timeline services goes through one
 * protected method each (planningNeeds() … composeTimeline()), the only place this class reaches them.
 */
class Video3DBatchService
{
    /** @var string the format of request_json */
    public const FORMAT = 'moto-3d-batch-request-v1';

    /** @var string the format of progress_json */
    public const PROGRESS = 'moto-3d-batch-progress-v1';

    /** @var string the format of the report kept in result_json */
    public const REPORT = 'moto-3d-batch-report-v1';

    /** @var string the format of the coverage of a film handoff (filmCoverage()): counted from the source actions and the action map of Moto3DFilmShotAdapter::actionMap(); a coverage with no format is the one of before, counted from action_timeline */
    public const COVERAGE = 'moto-3d-coverage-v2';

    /** @var string the name the screen gives a batch */
    public const LABEL = 'Lượt chạy cả phim 3D';

    /** @var string a shot whose plan can be reused as it is (Video3DShotService::planningNeeds()) */
    public const NEED_REUSABLE = Video3DShotService::NEED_REUSABLE;

    /** @var string a shot that cannot be planned before a source is fixed */
    public const NEED_BLOCKED = Video3DShotService::NEED_BLOCKED;

    /** @var string a shot the code planner plans first, free */
    public const NEED_CODE = Video3DShotService::NEED_CODE;

    /** @var string a shot whose plan is camera and layout only: an auxiliary reference rendered with the film, never counted as a shot performed in full */
    public const NEED_LAYOUT_ONLY = Video3DShotService::NEED_LAYOUT_ONLY;

    /** @var string how a batch makes its missing plans: the code planner, free, with no confirmation */
    public const MODE_CODE = Video3DShotService::MODE_CODE;

    /** @var string the run of a shot waits for an export slot */
    public const RUN_WAITING = 'waiting';

    /** @var string the export of the shot runs */
    public const RUN_EXPORTING = 'exporting';

    /** @var string the export of the shot finished */
    public const RUN_SUCCEEDED = 'succeeded';

    /** @var string the export of the shot stopped on a technical error after its retries */
    public const RUN_FAILED = 'failed';

    /** @var string the export of the shot stopped on a content problem */
    public const RUN_BLOCKED = 'blocked';

    /** @var string the export of the shot was cancelled with the batch */
    public const RUN_CANCELLED = 'cancelled';

    /** @var string a shot of the planning waits for its turn */
    public const PLAN_WAITING = 'waiting';

    /** @var string the code planner plans the shot now */
    public const PLAN_RUNNING = 'running';

    /** @var string the code planner made a proposed plan of the shot */
    public const PLAN_APPLIED = 'applied';

    /** @var string the shot could reuse a plan by the time its turn came: not planned again */
    public const PLAN_REUSED = 'reused';

    /** @var string the code planner could not plan the shot, or the shot cannot be planned: never planned again by the batch */
    public const PLAN_BLOCKED = 'blocked';

    /** @var string the planning of the shot stopped on a technical error after its bounded retries */
    public const PLAN_FAILED = 'failed';

    /** @var string the shot was not planned: the batch was cancelled */
    public const PLAN_CANCELLED = 'cancelled';

    /** @var string the code planner made a plan of camera and layout only of the shot: the sources proved to conflict on the actions it lists as not performed */
    public const PLAN_LAYOUT_ONLY = 'layout_only';

    /** @var array<string, array{0: string, 1: string}> the tone and the name of each status on the screen */
    public const STATUS_TEXT = [
        Video3DBatch::STATUS_PENDING => ['mute', 'Đang chờ chuẩn bị'],
        Video3DBatch::STATUS_PREPARING => ['blue', 'Đang chuẩn bị'],
        Video3DBatch::STATUS_NEEDS_REVIEW => ['amber', 'Đã chuẩn bị — chờ duyệt'],
        Video3DBatch::STATUS_READY => ['blue', 'Đã duyệt — chờ bắt đầu xuất'],
        Video3DBatch::STATUS_RENDERING => ['blue', 'Đang xuất từng shot'],
        Video3DBatch::STATUS_COMPOSING => ['blue', 'Đang dựng toàn timeline'],
        Video3DBatch::STATUS_CHECKING => ['blue', 'Đang kiểm báo cáo và file'],
        Video3DBatch::STATUS_SUCCEEDED => ['ok', 'Đạt kiểm — chờ người duyệt xem phim'],
        Video3DBatch::STATUS_BLOCKED => ['dg', 'Bị chặn'],
        Video3DBatch::STATUS_FAILED => ['dg', 'Lỗi kỹ thuật'],
        Video3DBatch::STATUS_CANCELLING => ['amber', 'Đang huỷ'],
        Video3DBatch::STATUS_CANCELLED => ['mute', 'Đã huỷ'],
        Video3DBatch::STATUS_STALE => ['amber', 'Cần cập nhật'],
    ];

    /** @var list<string> the statuses in which work is under way, which the screen follows */
    public const WORKING = [
        Video3DBatch::STATUS_PENDING, Video3DBatch::STATUS_PREPARING, Video3DBatch::STATUS_READY, Video3DBatch::STATUS_RENDERING,
        Video3DBatch::STATUS_COMPOSING, Video3DBatch::STATUS_CHECKING, Video3DBatch::STATUS_CANCELLING,
    ];

    /** @var list<string> the statuses "Tiếp tục" starts again from */
    private const RESUMABLE = [Video3DBatch::STATUS_FAILED, Video3DBatch::STATUS_CANCELLED, Video3DBatch::STATUS_BLOCKED];

    /** @var list<string> the statuses a new preparation replaces: nothing of them is rendering */
    private const REPLACEABLE = [Video3DBatch::STATUS_PENDING, Video3DBatch::STATUS_PREPARING, Video3DBatch::STATUS_NEEDS_REVIEW];

    /** @var list<string> the layers of the report of a shot (CONTRACT §5) */
    private const LAYERS = ['data', 'executable', 'performance', 'file'];

    /** @var int how many ticks one run of the job makes while each one moves the batch at once */
    private const TICKS_PER_RUN = 20;

    private ?bool $tableReady = null;

    public function __construct(
        private readonly Video3DBatchRepositoryInterface $batches,
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly Video3DModelRepositoryInterface $models,
        private readonly VideoRenderRepositoryInterface $renderRows,
        private readonly VideoShotRepositoryInterface $shotRows,
        private readonly Video3DShotService $shots,
        private readonly Video3DRenderService $renders,
        private readonly Video3DTimelineService $timelines,
        private readonly Moto3DShotSource $shotSource,
        private readonly Moto3DProcessLauncher $launcher,
        private readonly FilesystemFactory $storage,
    ) {}

    /**
     * @return array{supported: bool, error: ?string, batch: ?array<string, mixed>, operation_id: string, can_prepare: bool, busy: ?string} what the block shows of the runs of the whole film: the newest batch as report() describes it, the id of a new click and whether "Chuẩn bị toàn bộ" can start one now. Reading writes nothing, calls no model and renders nothing
     */
    public function panel(string $projectId): array
    {
        $operation = (string) Str::uuid();

        if (($off = $this->unavailable()) !== null) {
            return ['supported' => false, 'error' => $off, 'batch' => null, 'operation_id' => $operation, 'can_prepare' => false, 'busy' => null];
        }

        $latest = $this->batches->latestOfProject($projectId);
        $view = $latest === null ? null : $this->describe($latest);
        $busy = $view !== null && in_array($view['status'], self::WORKING, true) && (! in_array($view['status'], self::REPLACEABLE, true) || ($view['planning']['active'] ?? false))
            ? 'Đang có '.self::LABEL.' '.$view['short'].' ('.$view['label'].') — chờ nó xong hoặc bấm Huỷ lượt.'
            : null;

        return ['supported' => true, 'error' => null, 'batch' => $view, 'operation_id' => $operation, 'can_prepare' => $busy === null, 'busy' => $busy];
    }

    /**
     * Makes the batch of a click, or returns the one the same click already made. A batch that waits for a person (prepared, not
     * approved) is replaced: it is cancelled with that reason; one whose planning by code runs is never replaced. Nothing is read
     * from a model and nothing is rendered.
     *
     * @param  string  $operationId  the uuid of the click
     * @param  ?string  $actorId  the admin who clicked
     *
     * @throws RuntimeException in Vietnamese when the click has no valid id, another batch of the project is working or planning, or the project has no approved shot plan
     */
    public function start(string $projectId, string $operationId, ?string $actorId): Video3DBatch
    {
        $this->requireAvailable();

        if (! Str::isUuid($operationId)) {
            throw new RuntimeException('Mã thao tác không hợp lệ — tải lại trang.');
        }

        $existing = $this->batches->findByOperation($projectId, $operationId);

        if ($existing !== null) {
            return $existing;
        }

        $active = $this->batches->activeOfProject($projectId);

        if ($active !== null) {
            $replaced = in_array($active->status, self::REPLACEABLE, true) && ! self::planningActive($active) && $this->batches->transition((string) $active->id, null, (int) $active->lock_version, self::REPLACEABLE, Video3DBatch::STATUS_CANCELLED, [
                'error_json' => ['message' => 'Đã thay bằng một lượt chuẩn bị mới.', 'problems' => []],
            ]);

            if (! $replaced) {
                throw new RuntimeException('Đang có '.self::LABEL.' '.substr((string) $active->id, 0, 8).' ('.self::statusName((string) $active->status).') — chờ nó xong hoặc bấm Huỷ lượt rồi chuẩn bị lại.', 409);
            }
        }

        try {
            $approved = $this->shotSource->approved($projectId);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Chưa chuẩn bị được cả phim: '.$e->getMessage(), 0, $e);
        }

        $rows = array_values(array_filter((array) ($approved['plan']['shots'] ?? []), 'is_array'));
        $request = [
            'format' => self::FORMAT,
            'kind' => Video3DBatch::KIND_FILM,
            'project_id' => $projectId,
            'shot_plan' => ['stage_id' => (string) $approved['stage_id'], 'revision' => (int) $approved['revision'], 'content_hash' => (string) ($approved['token']['content_hash'] ?? '')],
            'shots' => array_values(array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $rows)),
            'preset' => (string) Video3DTaskSupport::preset((int) ($rows[0]['timeline']['fps'] ?? Moto3DShotDraft::FPS))['id'],
            'requested_by' => $actorId,
            'mode' => self::MODE_CODE,
        ];

        return $this->batches->create([
            'project_id' => $projectId,
            'operation_id' => $operationId,
            'kind' => Video3DBatch::KIND_FILM,
            'created_by' => $actorId !== null && Str::isUuid($actorId) ? $actorId : null,
            'status' => Video3DBatch::STATUS_PENDING,
            'request_json' => $request,
            'request_sha256' => self::bare(CanonicalJson::hash($request)),
        ]);
    }

    /**
     * Prepares a batch that has not been prepared, in this request: what each shot can reuse, what the code planner must make, the
     * coverage of the actor–step pairs and every problem, then needs_review, or blocked when a source, a coverage or a content
     * problem stops it. No model is called; a batch prepared or taken by another worker, or whose planning by code runs (the work
     * of its worker, never of a request), is returned as it is. A batch whose shots need a plan hands their planning by code to
     * its worker at once (prepareStep()): the request plans nothing itself.
     *
     * @throws RuntimeException when the batch is not there
     */
    public function prepare(string $batchId): Video3DBatch
    {
        $batch = $this->find($batchId);

        if (! in_array($batch->status, [Video3DBatch::STATUS_PENDING, Video3DBatch::STATUS_PREPARING], true) || self::planningActive($batch)) {
            return $batch;
        }

        $token = (string) Str::uuid();

        if (! $this->batches->claim($batchId, $token, self::leaseSeconds())) {
            return $this->find($batchId);
        }

        try {
            for ($step = 0; $step < self::TICKS_PER_RUN && $this->tick($batchId, $token) === 0 && ! self::planningActive($this->find($batchId)); $step++) {
                continue;
            }
        } finally {
            $this->batches->release($batchId, $token);
        }

        $batch = $this->find($batchId);

        if (self::planningActive($batch)) {
            $this->kick($batch);
        }

        return $batch;
    }

    /**
     * "Duyệt và xuất toàn bộ": approves exactly the revisions the batch prepared (Video3DShotService::approveSet(), one transaction,
     * all or nothing) and starts its worker. Rendering, composing and checking are the work of the worker, never of this request.
     *
     * @param  int  $expectedLockVersion  lock_version of the batch as the page showed it
     * @param  list<array{plan_id: string, lock_version: int|string, plan_sha256: ?string, execution_sha256: ?string}>  $refs  the revisions the page showed
     *
     * @throws RuntimeException in Vietnamese when the batch is not prepared, a shot still needs a plan or is blocked, the page is out of date or shows another set (code 409), or the approval is refused — then the batch is stale with why
     */
    public function approveAndExport(string $projectId, string $batchId, int $expectedLockVersion, array $refs, ?string $actorId): Video3DBatch
    {
        $this->requireAvailable();
        $batch = $this->owned($projectId, $batchId);

        if ($batch->status !== Video3DBatch::STATUS_NEEDS_REVIEW) {
            throw new RuntimeException(self::LABEL.' '.substr($batchId, 0, 8).' đang ở trạng thái '.self::statusName((string) $batch->status).' — chỉ duyệt được lượt đã chuẩn bị và đang chờ duyệt.', 409);
        }

        if ((int) $batch->lock_version !== $expectedLockVersion) {
            throw new RuntimeException('Trang đã cũ: lượt đã đổi sau khi trang được vẽ — tải lại trang rồi duyệt.', 409);
        }

        $progress = (array) $batch->progress_json;
        $view = $this->describe($batch);

        if (! $view['actions']['approve']) {
            throw new RuntimeException('Chưa duyệt được: '.$view['message']);
        }

        $prepared = self::refsOf($progress);

        if (self::normalRefs($refs) !== self::normalRefs($prepared)) {
            throw new RuntimeException('Tập kế hoạch trên trang khác tập lượt đã chuẩn bị — tải lại trang rồi duyệt.', 409);
        }

        if (VideoQueues::enabled() && ($queue = VideoQueues::problem(RunVideo3DBatchJob::seconds())) !== null) {
            throw new RuntimeException('Chưa nhận lượt chạy cả phim: '.$queue.' Chưa có gì được duyệt.');
        }

        try {
            $approvedPlans = $this->approveSet($projectId, array_map(static fn (array $ref): array => array_intersect_key($ref, array_flip(['plan_id', 'lock_version', 'plan_sha256', 'execution_sha256'])), $prepared), $actorId);
        } catch (RuntimeException $e) {
            $this->batches->transition($batchId, null, $expectedLockVersion, [Video3DBatch::STATUS_NEEDS_REVIEW], Video3DBatch::STATUS_STALE, [
                'error_json' => ['message' => $e->getMessage(), 'problems' => [self::problem(['code' => 'batch.source_changed', 'message' => 'Không duyệt được tập kế hoạch đã chuẩn bị: '.$e->getMessage()])]],
            ]);

            throw new RuntimeException('Chưa duyệt: '.$e->getMessage().' Lượt chuyển sang cần cập nhật, không kế hoạch nào được duyệt một phần — bấm Chuẩn bị toàn bộ để chuẩn bị lại.', $e->getCode() === 409 ? 409 : 0, $e);
        }

        $byId = [];

        foreach ($approvedPlans as $plan) {
            $byId[(string) $plan->id] = $plan;
        }

        $approved = [];

        foreach ($prepared as $ref) {
            $plan = $byId[$ref['plan_id']] ?? $this->plans->findForProject($projectId, $ref['plan_id']);
            $approved[] = [
                'shot_id' => (string) ($plan?->shot_id ?? $ref['shot_id'] ?? ''),
                'plan_id' => $ref['plan_id'],
                'lock_version' => (int) ($plan?->lock_version ?? $ref['lock_version']),
                'plan_sha256' => self::bare((string) ($plan?->plan_sha256 ?? $ref['plan_sha256'])),
                'execution_sha256' => self::bare((string) ($plan?->execution_sha256 ?? $ref['execution_sha256'])),
            ];
        }

        $progress['approved'] = ['refs' => $approved, 'at' => now()->format(DATE_ATOM), 'by' => $actorId];
        $progress['shots'] = array_map(static fn (array $shot): array => ['run' => self::freshRun()] + $shot, (array) ($progress['shots'] ?? []));
        $progress['compose'] = ['attempts' => 0, 'message' => null];

        if (! $this->batches->transition($batchId, null, $expectedLockVersion, [Video3DBatch::STATUS_NEEDS_REVIEW], Video3DBatch::STATUS_READY, ['progress_json' => $progress])) {
            throw new RuntimeException('Các kế hoạch đã được duyệt nhưng lượt vừa đổi ở nơi khác — tải lại trang; bấm Chuẩn bị toàn bộ để chuẩn bị lại từ các bản đã duyệt.', 409);
        }

        $batch = $this->find($batchId);
        $this->kick($batch);

        return $this->find($batchId);
    }

    /**
     * "Tiếp tục": a batch that stopped on a technical error, a cancel or a content problem goes back to ready with every shot
     * waiting again — each export reuses a finished render of the same pins and renders the rest — and its worker starts; a
     * batch whose worker stopped holding it gets a new worker. Nothing is approved again and no model is called.
     *
     * @throws RuntimeException in Vietnamese when the batch cannot be resumed (not approved, waiting for approval, still worked on) or the pinned revisions changed — then it is stale
     */
    public function resume(string $projectId, string $batchId, ?string $actorId): Video3DBatch
    {
        $this->requireAvailable();
        $batch = $this->owned($projectId, $batchId);
        $view = $this->describe($batch);

        if (in_array($batch->status, Video3DBatch::CLAIMABLE, true)) {
            if ($view['worker']['held']) {
                throw new RuntimeException(self::LABEL.' '.$view['short'].' đang được xử lý ('.$view['label'].') — không cần tiếp tục.');
            }

            $this->kick($batch);

            return $this->find($batchId);
        }

        if (! $view['actions']['resume']) {
            throw new RuntimeException('Không tiếp tục được '.self::LABEL.' '.$view['short'].' ở trạng thái '.$view['label'].' — bấm Chuẩn bị toàn bộ để chuẩn bị lượt mới.');
        }

        if (($changed = $this->pinsChanged($batch)) !== null) {
            $this->batches->transition($batchId, null, (int) $batch->lock_version, self::RESUMABLE, Video3DBatch::STATUS_STALE, [
                'error_json' => ['message' => $changed, 'problems' => [self::problem(['code' => 'batch.source_changed', 'message' => $changed])]],
            ]);

            throw new RuntimeException('Không tiếp tục được: '.$changed.' Bấm Chuẩn bị toàn bộ để chuẩn bị lại.');
        }

        $progress = (array) $batch->progress_json;
        $progress['history'] = [...array_values((array) ($progress['history'] ?? [])), [
            'status' => (string) $batch->status,
            'at' => now()->format(DATE_ATOM),
            'by' => $actorId,
            'error' => $batch->error_json,
        ]];
        $progress['shots'] = array_map(static fn (array $shot): array => ['run' => self::freshRun((array) ($shot['run'] ?? []))] + $shot, (array) ($progress['shots'] ?? []));
        $progress['compose'] = ['attempts' => 0, 'message' => null];

        if (! $this->batches->transition($batchId, null, (int) $batch->lock_version, self::RESUMABLE, Video3DBatch::STATUS_READY, ['progress_json' => $progress, 'error_json' => null, 'result_json' => null, 'finished_at' => null])) {
            throw new RuntimeException('Lượt vừa đổi ở nơi khác — tải lại trang.', 409);
        }

        $batch = $this->find($batchId);
        $this->kick($batch);

        return $this->find($batchId);
    }

    /**
     * "Hủy lượt": no new export starts and the running exports of the batch are cancelled (their rows end at once and their
     * processes stop themselves). With no worker holding the batch it ends as cancelled here; else its worker ends it at its next
     * tick. An ended batch is left as it is.
     *
     * @throws RuntimeException when the batch is not of the project
     */
    public function cancel(string $projectId, string $batchId): Video3DBatch
    {
        $this->requireAvailable();
        $batch = $this->owned($projectId, $batchId);

        if ($batch->isTerminal()) {
            return $batch;
        }

        $this->batches->requestCancel($batchId);
        $this->stopExports($this->find($batchId));
        $token = (string) Str::uuid();

        if ($this->batches->claim($batchId, $token, self::leaseSeconds())) {
            try {
                $this->tick($batchId, $token);
            } finally {
                $this->batches->release($batchId, $token);
            }
        }

        return $this->find($batchId);
    }

    /**
     * One step of the worker that holds the batch with $token: the step its status calls for, every write conditional on the
     * lock_version it read and on that claim.
     *
     * @return ?int the seconds until the next step is due (0: at once), null when nothing is left for a worker: the batch waits for a person, ended, or the claim is not this one
     */
    public function tick(string $batchId, string $token): ?int
    {
        $batch = $this->batches->find($batchId);

        if (! $batch instanceof Video3DBatch || $batch->claim_token !== $token) {
            return null;
        }

        try {
            return match ($batch->status) {
                Video3DBatch::STATUS_PENDING => $this->advance($batch, $token, Video3DBatch::STATUS_PREPARING),
                Video3DBatch::STATUS_PREPARING => $this->prepareStep($batch, $token),
                Video3DBatch::STATUS_READY => $this->advance($batch, $token, Video3DBatch::STATUS_RENDERING, ['started_at' => $batch->started_at ?? now()]),
                Video3DBatch::STATUS_RENDERING => $this->renderStep($batch, $token),
                Video3DBatch::STATUS_COMPOSING => $this->composeStep($batch, $token),
                Video3DBatch::STATUS_CHECKING => $this->checkStep($batch, $token),
                Video3DBatch::STATUS_CANCELLING => $this->cancelStep($batch, $token),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('moto3d film batch: a step failed', ['batch_id' => $batchId, 'status' => $batch->status, 'exception' => $e]);
            $fresh = $this->batches->find($batchId);

            if ($fresh instanceof Video3DBatch && ! $fresh->isTerminal() && $fresh->status !== Video3DBatch::STATUS_CANCELLING) {
                $message = 'Bước '.self::statusName((string) $fresh->status).' của lượt lỗi: '.Str::limit(get_class($e).': '.$e->getMessage(), 600);
                $this->batches->transition($batchId, $token, (int) $fresh->lock_version, [(string) $fresh->status], Video3DBatch::STATUS_FAILED, [
                    'error_json' => ['message' => $message, 'problems' => [self::problem(['code' => 'batch.render_failed', 'message' => $message])]],
                ]);
            }

            return null;
        }
    }

    /**
     * The worker of the batch on this machine where the video queue is off (video:3d-film --work): it claims the batch and makes
     * its steps one after the other, renewing its lease, until nothing is left for a worker.
     *
     * @return string the status the batch is in when the worker stops, or not_claimable / lease_lost
     */
    public function work(string $batchId): string
    {
        $token = (string) Str::uuid();

        if (! $this->batches->claim($batchId, $token, self::leaseSeconds())) {
            return 'not_claimable';
        }

        try {
            while (($delay = $this->tick($batchId, $token)) !== null) {
                if ($delay > 0) {
                    sleep($delay);
                }

                if (! $this->batches->renew($batchId, $token, self::leaseSeconds())) {
                    return 'lease_lost';
                }
            }
        } finally {
            $this->batches->release($batchId, $token);
        }

        return (string) ($this->batches->find($batchId)?->status ?? 'missing');
    }

    /**
     * One run of RunVideo3DBatchJob: claims the batch with the token of the run before it (or a new one), makes its steps while each
     * moves the batch at once, and says when the next run is due.
     *
     * @param  ?string  $token  the claim token the run before handed on; null for the first run
     * @return ?array{token: string, delay: int, status: string, requester: ?string} the token, seconds, status and queue requester for the next run; null when nothing is left for a worker or another worker holds the batch
     */
    public function step(string $batchId, ?string $token): ?array
    {
        $token ??= (string) Str::uuid();

        if (! $this->batches->claim($batchId, $token, self::leaseSeconds())) {
            return null;
        }

        $delay = null;

        for ($run = 0; $run < self::TICKS_PER_RUN; $run++) {
            $delay = $this->tick($batchId, $token);

            if ($delay !== 0 || ! $this->batches->renew($batchId, $token, self::leaseSeconds())) {
                break;
            }
        }

        $batch = $this->batches->find($batchId);

        if ($delay === null || ! $batch instanceof Video3DBatch || ! in_array($batch->status, Video3DBatch::CLAIMABLE, true)) {
            $this->batches->release($batchId, $token);

            return null;
        }

        return ['token' => $token, 'delay' => max(1, (int) $delay), 'status' => (string) $batch->status, 'requester' => self::requesterOf($batch)];
    }

    /**
     * Gives a worker to every batch that is due one and has none (video:3d-film --recover, every minute): its lease ran out or it
     * was never taken. The progress of each batch is in its row, so the new worker goes on where the last one stopped.
     *
     * @return int how many batches got a worker
     */
    public function recover(int $limit = 20): int
    {
        if ($this->unavailable() !== null) {
            return 0;
        }

        $count = 0;

        foreach ($this->batches->claimable($limit) as $batch) {
            try {
                $this->kick($batch);
                $count++;
            } catch (Throwable $e) {
                Log::error('moto3d film batch: no worker could be started', ['batch_id' => (string) $batch->id, 'error' => $e->getMessage()]);
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed> the batch as the screen and the command show it (describe())
     *
     * @throws RuntimeException when the batch is not of the project
     */
    public function report(string $projectId, string $batchId): array
    {
        $this->requireAvailable();

        return $this->describe($this->owned($projectId, $batchId));
    }

    /**
     * @return ?Video3DBatch the newest batch of the project, null when it has none
     */
    public function latest(string $projectId): ?Video3DBatch
    {
        $this->requireAvailable();

        return $this->batches->latestOfProject($projectId);
    }

    /** @return int the lease a worker holds the batch for, renewed at every step */
    public static function leaseSeconds(): int
    {
        return max(30, (int) config('video.moto3d.batch.lease_seconds'));
    }

    /** @return int the longest a step may take: the compose of the timeline, as long as the export of the longest shot with its encode and checks */
    public static function composeSeconds(): int
    {
        return (int) config('video.moto3d.timeouts.total_seconds') + (int) config('video.moto3d.timeouts.encode_seconds') + 120;
    }

    /** @return int the lease a worker holds the batch for while the code planner plans one shot (video.moto3d.batch.plan_seconds) */
    public static function planSeconds(): int
    {
        return max(self::leaseSeconds(), (int) config('video.moto3d.batch.plan_seconds'));
    }

    /** @return string the queue lane a run of the job of a batch in that status goes on: the compose renders frames and encodes like an export, every other step only reads and dispatches */
    public static function lane(string $status, ?string $requesterId): string
    {
        return VideoQueues::name($status === Video3DBatch::STATUS_COMPOSING ? VideoQueues::FFMPEG : VideoQueues::POLL, $requesterId);
    }

    /**
     * @return ?string why no batch can be run on this install in Vietnamese: the 3D module is off or not migrated, or the table of the batches is missing; null when it can
     */
    public function unavailable(): ?string
    {
        if (($off = $this->renders->unavailable()) !== null) {
            return $off;
        }

        $this->tableReady ??= Schema::hasTable('video_3d_batches');

        return $this->tableReady ? null : 'Chưa có bảng video_3d_batches của lượt chạy cả phim — chạy php artisan migrate trước.';
    }

    /**
     * @param  list<string>  $shotIds
     * @return list<array{shot_id: string, state: string, plan_id: ?string, reason: string, estimate_usd: ?float}> Video3DShotService::planningNeeds(): reusable, needs_code, layout_only or blocked; nothing is planned and no model is called
     */
    protected function planningNeeds(string $projectId, array $shotIds): array
    {
        return $this->shots->planningNeeds($projectId, $shotIds);
    }

    /**
     * @param  string  $operationId  the operation of this run of the shot: the same one returns the plan it made
     * @return array{status: string, plan: ?Video3DShotPlan, reused: bool, planning_key: ?string, unperformed: list<string>, problems: list<array<string, mixed>>, message: string} Video3DShotService::planByCode() of the shot: free, no model
     *
     * @throws RuntimeException when the planner stopped on an error or the sources changed while it planned
     */
    protected function buildShot(string $projectId, string $shotId, string $operationId, ?string $actorId): array
    {
        return $this->shots->planByCode($projectId, $shotId, $operationId, $actorId);
    }

    /**
     * @param  list<array{plan_id: string, lock_version: int, plan_sha256: string, execution_sha256: string}>  $refs
     * @return list<Video3DShotPlan> Video3DShotService::approveSet(): all or nothing
     *
     * @throws RuntimeException when any revision does not hold
     */
    protected function approveSet(string $projectId, array $refs, ?string $actorId): array
    {
        return $this->shots->approveSet($projectId, $refs, $actorId);
    }

    /**
     * @return array<string, mixed> Video3DRenderService::export() of the full mode (requireExecution): the export of an approved plan with its execution, or the running or finished export of the same pins (reused)
     *
     * @throws RuntimeException when the export is refused; nothing was made
     */
    protected function exportShot(string $projectId, string $planId, string $operationId, ?string $requesterId): array
    {
        return $this->renders->export($projectId, $planId, $operationId, $requesterId, null, requireExecution: true);
    }

    /**
     * @return array<string, mixed> Video3DRenderService::progress() of an export
     *
     * @throws RuntimeException when the render is not an export of the project
     */
    protected function exportState(string $projectId, string $renderId): array
    {
        return $this->renders->progress($projectId, $renderId);
    }

    /**
     * Video3DRenderService::cancel(): a running export ends at once; an ended one is left as it is.
     *
     * @throws RuntimeException when the render is not an export of the project
     */
    protected function cancelExport(string $projectId, string $renderId): void
    {
        $this->renders->cancel($projectId, $renderId);
    }

    /**
     * @param  list<array{0: Video3DShotPlan, 1: \App\Models\Video3DModel}>  $records
     * @return list<array{shot_id: string, message: string, stale: array<string, list<string>>}> Video3DRenderService::changedSources(): the strict check of the sources, records behind them marked stale
     */
    protected function changedSources(string $projectId, array $records): array
    {
        return $this->renders->changedSources($projectId, $records);
    }

    /**
     * @param  list<array{shot_id: string, render_id: string}>  $order
     * @param  array<string, mixed>  $options
     * @return array<string, mixed> Video3DTimelineService::compose(): {ok, file, manifest, problems, reused}
     *
     * @throws RuntimeException with code Video3DTimelineService::STALE, INVALID or FAILED
     */
    protected function composeTimeline(string $projectId, array $order, ?string $requesterId, array $options): array
    {
        return $this->timelines->compose($projectId, $order, $requesterId, $options);
    }

    /**
     * Prepares the batch held with $token: what each shot reuses or needs, the coverage of the approved actor–step pairs and every
     * problem; then needs_review, or blocked when a problem of severity error stops it, or stale when the approved shot plan is no
     * longer the one the batch pinned. Shots with no plan to reuse are handed to the planning by code (startCodePlanning()); while
     * it runs the step is planStep(); once it is done the batch is prepared again with what it left: a shot the code planner could
     * not plan is blocked, one whose planning stopped on a technical error fails the batch.
     *
     * @return ?int null: the batch now waits for a person or ended; else the seconds until the next step of the planning
     */
    private function prepareStep(Video3DBatch $batch, string $token): ?int
    {
        if (self::planningActive($batch)) {
            return $this->planStep($batch, $token);
        }

        $projectId = (string) $batch->project_id;
        $request = (array) $batch->request_json;
        $shotIds = array_values(array_map('strval', (array) ($request['shots'] ?? [])));
        $kept = array_intersect_key((array) ($batch->progress_json ?? []), array_flip(['planning', 'planning_operations']));
        $planned = array_column((array) ($kept['planning']['shots'] ?? []), null, 'shot_id');

        try {
            $approved = $this->shotSource->approved($projectId);
        } catch (RuntimeException $e) {
            return $this->end($batch, $token, Video3DBatch::STATUS_BLOCKED, 'Không đọc được kế hoạch shot đã duyệt: '.$e->getMessage(), [self::problem(['code' => 'batch.source_missing', 'message' => 'Không đọc được kế hoạch shot đã duyệt: '.$e->getMessage()])]);
        }

        if (($changed = self::shotPlanChanged($request, $approved)) !== null) {
            return $this->end($batch, $token, Video3DBatch::STATUS_STALE, $changed, [self::problem(['code' => 'batch.source_changed', 'message' => $changed])]);
        }

        $codeRan = ($kept['planning']['method'] ?? null) === self::MODE_CODE;
        $planned = $codeRan ? $planned : [];

        try {
            $needs = $this->planningNeeds($projectId, $shotIds);
        } catch (RuntimeException $e) {
            return $this->end($batch, $token, Video3DBatch::STATUS_BLOCKED, 'Chưa xác định được kế hoạch của các shot: '.$e->getMessage(), [self::problem(['code' => 'batch.source_missing', 'message' => 'Chưa xác định được kế hoạch của các shot: '.$e->getMessage()])]);
        }

        $byShot = [];

        foreach ($needs as $need) {
            if (is_array($need) && is_string($need['shot_id'] ?? null)) {
                $byShot[$need['shot_id']] = $need;
            }
        }

        $rows = [];

        foreach ((array) ($approved['plan']['shots'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $rows[$row['id']] = $row;
            }
        }

        $shots = [];
        $problems = [];
        $records = [];
        $unperformed = [];
        $toPlan = [];

        foreach ($shotIds as $index => $shotId) {
            $need = $byShot[$shotId] ?? ['shot_id' => $shotId, 'state' => self::NEED_BLOCKED, 'plan_id' => null, 'reason' => 'Không xác định được kế hoạch 3D của shot này.', 'estimate_usd' => null];
            $state = in_array($need['state'] ?? null, [self::NEED_REUSABLE, self::NEED_CODE, self::NEED_LAYOUT_ONLY, self::NEED_BLOCKED], true) ? (string) $need['state'] : self::NEED_BLOCKED;
            $plan = is_string($need['plan_id'] ?? null) && Str::isUuid($need['plan_id']) ? $this->plans->findForProject($projectId, $need['plan_id']) : null;
            $reason = (string) ($need['reason'] ?? '');

            if (in_array($state, [self::NEED_REUSABLE, self::NEED_LAYOUT_ONLY], true) && ($plan === null || (string) $plan->shot_id !== $shotId || $plan->execution_sha256 === null || $plan->execution_sha256 === '')) {
                $state = self::NEED_BLOCKED;
                $reason = 'Kế hoạch được báo dùng lại không có hoặc không có execution — lập lại kế hoạch 3D của shot.';
            }

            $outcome = $state === self::NEED_CODE && is_array($planned[$shotId] ?? null) ? $planned[$shotId] : null;
            $blockedCode = 'batch.plan_blocked';
            $detailed = false;
            $content = [];
            $diagnostic = ($outcome['status'] ?? null) === self::PLAN_APPLIED && (array) ($outcome['content'] ?? []) !== [] && is_string($outcome['plan_id'] ?? null) && Str::isUuid($outcome['plan_id'])
                ? $this->plans->findForProject($projectId, $outcome['plan_id'])
                : null;

            if ($diagnostic !== null && (string) $diagnostic->shot_id === $shotId && $diagnostic->execution_sha256 !== null && $diagnostic->execution_sha256 !== '' && Video3DShotService::contentOf($diagnostic) !== []) {
                $plan = $diagnostic;
                $content = Video3DShotService::contentOf($diagnostic);
                $reason = Moto3DRenderPolicy::CONTENT_LABEL.' — kế hoạch 3D bản '.$diagnostic->revision.' lập bằng code ở lượt này có '.count($content).' yêu cầu bắt buộc của nguồn chưa đạt; duyệt và xuất chỉ cho file chẩn đoán kèm báo cáo, lượt kết thúc Bị chặn, không tính bản đạt, không dùng lại.';
            } elseif (($outcome['status'] ?? null) === self::PLAN_BLOCKED) {
                $state = self::NEED_BLOCKED;
                $blockedCode = (string) ($outcome['code'] ?? 'batch.plan_failed');
                $reason = 'Lập bằng code không ra kế hoạch dùng được: '.(string) ($outcome['message'] ?? '');
                $own = array_values(array_filter((array) ($outcome['problems'] ?? []), 'is_array'));
                $detailed = array_filter($own, static fn (array $found): bool => ($found['severity'] ?? 'error') === 'error') !== [];

                foreach ($own as $found) {
                    $problems[] = self::problem(['shot_id' => $shotId] + $found);
                }
            } elseif (($outcome['status'] ?? null) === self::PLAN_FAILED) {
                $problems[] = self::problem(['code' => 'batch.retries_exhausted', 'shot_id' => $shotId, 'expected' => self::PLAN_APPLIED, 'actual' => $outcome['code'] ?? null,
                    'message' => 'Lập bằng code của '.$shotId.' dừng vì lỗi kỹ thuật sau '.(int) ($outcome['attempts'] ?? 0).' lần: '.(string) ($outcome['message'] ?? '')]);
            } elseif ($state === self::NEED_CODE && $outcome === null && $codeRan) {
                $state = self::NEED_BLOCKED;
                $reason = 'Lượt lập bằng code đã chạy nhưng shot vẫn chưa có kế hoạch dùng được: '.$reason;
            }

            if ($state === self::NEED_CODE && ! $codeRan) {
                $toPlan[] = $shotId;
            }

            if ($content !== []) {
                $records[$shotId] = $plan;

                foreach ($content as $found) {
                    $problems[] = self::problem(['shot_id' => $shotId] + $found);
                }
            } elseif ($state === self::NEED_REUSABLE) {
                $records[$shotId] = $plan;
            } elseif ($state === self::NEED_LAYOUT_ONLY) {
                $records[$shotId] = $plan;
                $unperformed[$shotId] = Video3DShotService::unperformedOf($plan);
                $problems[] = self::problem(['code' => 'batch.layout_only', 'severity' => 'warning', 'shot_id' => $shotId, 'actual' => $unperformed[$shotId], 'message' => 'Shot '.$shotId.' chỉ có camera và bố cục — chưa diễn: '.implode(', ', $unperformed[$shotId]).'. Được xuất làm tham chiếu phụ, không tính là shot đã diễn xong.']);
            } elseif ($state === self::NEED_CODE) {
                if ($outcome !== null && ($outcome['status'] ?? null) !== self::PLAN_FAILED) {
                    $problems[] = self::problem(['code' => 'batch.plan_blocked', 'shot_id' => $shotId, 'message' => 'Shot '.$shotId.' chưa có kế hoạch dùng được sau lượt lập bằng code: '.(string) ($outcome['message'] ?? $reason)]);
                }
            } else {
                if (! $detailed) {
                    $problems[] = self::problem(['code' => $blockedCode, 'shot_id' => $shotId, 'message' => $reason === '' ? 'Shot chưa lập được kế hoạch 3D.' : $reason]);
                }

                foreach ((array) ($plan?->validation_json['execution_check']['problems'] ?? []) as $stored) {
                    if (is_array($stored)) {
                        $problems[] = self::problem(['shot_id' => $shotId] + $stored);
                    }
                }
            }

            $shots[] = [
                'order' => $index + 1,
                'shot_id' => $shotId,
                'scene_id' => isset($rows[$shotId]['scene']) ? (string) $rows[$shotId]['scene'] : null,
                'state' => $state,
                'reason' => $reason,
                'plan' => $plan === null ? null : [
                    'id' => (string) $plan->id,
                    'revision' => (int) $plan->revision,
                    'status' => (string) $plan->status,
                    'lock_version' => (int) $plan->lock_version,
                    'plan_sha256' => self::bare((string) $plan->plan_sha256),
                    'execution_sha256' => $plan->execution_sha256 === null ? null : self::bare((string) $plan->execution_sha256),
                    'model_id' => (string) $plan->model_id,
                ],
                'content' => array_values(array_unique(array_map(static fn (array $found): string => (string) ($found['requirement_id'] ?? ''), $content))),
                'run' => self::freshRun(),
            ];
        }

        if ($toPlan !== []) {
            return $this->startCodePlanning($batch, $token, $toPlan, $shots, $kept);
        }

        $coverage = self::coverage($shotIds, $rows, $records, $unperformed);

        foreach ($coverage['missing'] as $pair) {
            if ($pair['planned']) {
                $problems[] = self::problem(['code' => 'execution.binding_missing', 'shot_id' => $pair['shot_id'], 'step_id' => $pair['step_id'], 'actor' => $pair['actor'], 'event_ids' => $pair['event_ids'], 'binding_id' => $pair['step_id'].'.'.$pair['actor'], 't_ms' => $pair['start_ms'],
                    'expected' => $pair['step_id'].'.'.$pair['actor'], 'message' => 'Kế hoạch dùng lại của '.$pair['shot_id'].' không có binding cho '.$pair['actor'].' ở '.$pair['step_id'].(isset($pair['source_action_id']) ? ' (action '.$pair['source_action_id'].')' : '').' ('.$pair['start_ms'].'–'.$pair['end_ms'].' ms) — lập lại kế hoạch 3D của shot.']
                    + (isset($pair['source_action_id']) ? ['source_action_id' => $pair['source_action_id']] : []));
            }
        }

        foreach ((array) ($coverage['dropped'] ?? []) as $segment) {
            if (in_array($segment['reason'], ['no_effect', 'hand_dropped'], true)) {
                $problems[] = self::problem(['code' => 'execution.motion_missing', 'shot_id' => $segment['shot_id'], 'step_id' => $segment['step_id'], 'source_action_id' => $segment['source_action_id'], 'message' => $segment['message'].' — không tính là đã thực hiện; lập lại kế hoạch 3D của shot.']);
            }
        }

        foreach ((array) ($coverage['unread'] ?? []) as $shotId) {
            $problems[] = self::problem(['code' => 'source.actions_unread', 'shot_id' => $shotId, 'expected' => self::declaredActions((array) ($rows[$shotId] ?? [])), 'actual' => 0,
                'message' => 'Nguồn của '.$shotId.' khai '.self::declaredActions((array) ($rows[$shotId] ?? [])).' action nhưng bộ đếm bao phủ không đọc được action nào — lỗi kiểm tra dữ liệu, không phải shot không có action.']);
        }

        $errors = array_values(array_filter(Moto3DRenderPolicy::contentSplit($problems)[0], static fn (array $problem): bool => $problem['severity'] === 'error'));
        $diagnostics = array_values(array_map(static fn (array $shot): string => (string) $shot['shot_id'], array_filter($shots, static fn (array $shot): bool => $shot['content'] !== [])));
        $progress = [
            'format' => self::PROGRESS,
            'prepared_at' => now()->format(DATE_ATOM),
            'shots' => $shots,
            'coverage' => $coverage,
            'problems' => $problems,
            'approved' => null,
            'compose' => ['attempts' => 0, 'message' => null],
        ] + ($diagnostics === [] ? [] : ['content' => ['ok' => false, 'label' => Moto3DRenderPolicy::CONTENT_LABEL, 'shots' => $diagnostics]]) + $kept;

        $technical = $errors !== [] && array_diff(array_column($errors, 'code'), ['batch.retries_exhausted']) === [];
        $to = $errors === [] ? Video3DBatch::STATUS_NEEDS_REVIEW : ($technical ? Video3DBatch::STATUS_FAILED : Video3DBatch::STATUS_BLOCKED);
        $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [Video3DBatch::STATUS_PREPARING], $to, [
            'progress_json' => $progress,
            'error_json' => $errors === [] ? null : ['message' => count($errors).' vấn đề chặn lượt: '.implode(' | ', array_slice(array_column($errors, 'message'), 0, 3)), 'problems' => $errors],
        ]);

        return null;
    }

    /**
     * One step of the planning of the batch held with $token: the approved shot plan is read again (a change makes the batch stale
     * and stops the planning), then the next shot is planned by code (codePlanStep()). A planning a batch started before the paid
     * run was removed goes on by code the same way.
     *
     * @return ?int the seconds until the next step (0: at once), null when the batch ended
     */
    private function planStep(Video3DBatch $batch, string $token): ?int
    {
        $projectId = (string) $batch->project_id;

        try {
            $approved = $this->shotSource->approved($projectId);
        } catch (RuntimeException $e) {
            return $this->end($batch, $token, Video3DBatch::STATUS_BLOCKED, 'Không đọc được kế hoạch shot đã duyệt: '.$e->getMessage(), [self::problem(['code' => 'batch.source_missing', 'message' => 'Không đọc được kế hoạch shot đã duyệt: '.$e->getMessage()])], self::withPlanningStopped($batch->progress_json));
        }

        if (($changed = self::shotPlanChanged((array) $batch->request_json, $approved)) !== null) {
            return $this->end($batch, $token, Video3DBatch::STATUS_STALE, $changed.' Lượt cần cập nhật — bấm Chuẩn bị toàn bộ để chuẩn bị lại.', [self::problem(['code' => 'batch.source_changed', 'message' => $changed])], self::withPlanningStopped($batch->progress_json));
        }

        return $this->codePlanStep($batch, $token, (array) $batch->progress_json['planning']);
    }

    /**
     * Starts the planning by code of the shots a batch found with no plan to reuse: the batch stays preparing with
     * progress.planning {method code, round, status running, shots} and its worker plans them one after the other in timeline
     * order (codePlanStep()), each after the shot before it, whose end its continuity reads. Free: no confirmation, no model.
     *
     * @param  list<string>  $shotIds  the shots to plan, in timeline order
     * @param  list<array<string, mixed>>  $shots  the shots of the batch as prepared now
     * @param  array<string, mixed>  $kept  the planning of the batch before, kept
     * @return int 0: the next step plans, or reads what another write left
     */
    private function startCodePlanning(Video3DBatch $batch, string $token, array $shotIds, array $shots, array $kept): int
    {
        $progress = (array) ($batch->progress_json ?? []);
        $progress['format'] = self::PROGRESS;
        $progress['prepared_at'] = now()->format(DATE_ATOM);
        $progress['shots'] = $shots;
        $progress['planning'] = [
            'method' => self::MODE_CODE,
            'round' => (int) ($kept['planning']['round'] ?? 0) + 1,
            'status' => 'running',
            'confirmed_at' => now()->format(DATE_ATOM),
            'by' => self::requesterOf($batch),
            'finished_at' => null,
            'shots' => array_map(static fn (string $shotId): array => [
                'shot_id' => $shotId, 'status' => self::PLAN_WAITING, 'attempts' => 0, 'operation_id' => null,
                'plan_id' => null, 'code' => null, 'message' => null, 'problems' => [], 'unperformed' => [],
            ], $shotIds),
        ];
        $this->save($batch, $token, $progress);

        return 0;
    }

    /**
     * One step of the planning by code of a batch (startCodePlanning()): the next shot not planned is read again
     * without planning anything (planningNeeds()) — one that can reuse a plan now, has a plan of camera and layout only or is
     * blocked is not planned — else the code planner plans it (Video3DShotService::planByCode()) with an operation id made from the
     * batch, the round, the shot and the attempt, so a step made again by another worker or after a crash returns the plan it made.
     * The outcome is full (applied), layout only, blocked with the problems of the planner, or a technical error
     * run again up to video.moto3d.batch.retries times. With no shot left the planning is done and the next step prepares again.
     *
     * @param  array<string, mixed>  $planning  progress.planning of the batch
     * @return int 0: the next step follows at once
     */
    private function codePlanStep(Video3DBatch $batch, string $token, array $planning): int
    {
        $projectId = (string) $batch->project_id;
        $shots = array_values((array) ($planning['shots'] ?? []));
        $next = null;

        foreach ($shots as $index => $shot) {
            if (in_array($shot['status'] ?? null, [self::PLAN_WAITING, self::PLAN_RUNNING], true)) {
                $next = $index;

                break;
            }
        }

        if ($next === null) {
            $this->savePlanning($batch, $token, $shots, ['status' => 'done', 'finished_at' => now()->format(DATE_ATOM)]);

            return 0;
        }

        $shot = $shots[$next];
        $shotId = (string) $shot['shot_id'];

        if (($shot['status'] ?? null) === self::PLAN_WAITING) {
            try {
                $need = $this->planningNeeds($projectId, [$shotId])[0] ?? null;
            } catch (RuntimeException $e) {
                $need = ['state' => self::NEED_BLOCKED, 'plan_id' => null, 'reason' => $e->getMessage()];
            }

            $state = is_array($need) ? (string) ($need['state'] ?? self::NEED_BLOCKED) : self::NEED_BLOCKED;
            $planId = is_array($need) && is_string($need['plan_id'] ?? null) ? $need['plan_id'] : null;

            if ($state !== self::NEED_CODE) {
                $shots[$next] = match ($state) {
                    self::NEED_REUSABLE => ['status' => self::PLAN_REUSED, 'plan_id' => $planId, 'code' => null, 'message' => 'Shot đã có kế hoạch dùng lại được khi tới lượt — không lập lại.'] + $shot,
                    self::NEED_LAYOUT_ONLY => ['status' => self::PLAN_LAYOUT_ONLY, 'plan_id' => $planId, 'code' => 'batch.layout_only', 'message' => (string) ($need['reason'] ?? '')] + $shot,
                    default => ['status' => self::PLAN_BLOCKED, 'code' => 'batch.plan_blocked', 'message' => (string) (is_array($need) ? ($need['reason'] ?? '') : '') ?: 'Shot chưa lập được kế hoạch 3D.'] + $shot,
                };
                $this->savePlanning($batch, $token, $shots);

                return 0;
            }

            $attempt = (int) ($shot['attempts'] ?? 0) + 1;
            $shot = ['status' => self::PLAN_RUNNING, 'attempts' => $attempt, 'operation_id' => self::planOperationOf((string) $batch->id, (int) ($planning['round'] ?? 1), $shotId, $attempt), 'code' => null, 'message' => 'Đang lập bằng code (lần '.$attempt.').'] + $shot;
            $shots[$next] = $shot;
            $saved = $this->savePlanning($batch, $token, $shots);

            if ($saved === null) {
                return 0;
            }

            $batch = $saved;
        }

        if (! $this->batches->renew((string) $batch->id, $token, self::planSeconds())) {
            return 0;
        }

        try {
            $built = $this->buildShot($projectId, $shotId, (string) $shot['operation_id'], self::requesterOf($batch));
            $planId = $built['plan'] instanceof Video3DShotPlan ? (string) $built['plan']->id : null;
            $shots[$next] = match ($built['status']) {
                'full' => ['status' => self::PLAN_APPLIED, 'plan_id' => $planId, 'code' => null, 'problems' => [], 'content' => array_values((array) ($built['content'] ?? [])), 'message' => $built['message']] + $shot,
                self::NEED_LAYOUT_ONLY => ['status' => self::PLAN_LAYOUT_ONLY, 'plan_id' => $planId, 'code' => 'batch.layout_only', 'unperformed' => $built['unperformed'], 'problems' => [], 'message' => $built['message']] + $shot,
                default => ['status' => self::PLAN_BLOCKED, 'code' => 'batch.plan_blocked', 'problems' => $built['problems'], 'message' => $built['message']] + $shot,
            };
        } catch (RuntimeException $e) {
            $shots[$next] = self::planRetried($shot, $e->getMessage());
        } finally {
            $this->batches->renew((string) $batch->id, $token, self::leaseSeconds());
        }

        $this->savePlanning($batch, $token, $shots);

        return 0;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot whose planning stopped on a technical error
     * @return array<string, mixed> the shot back to waiting for its next attempt, or failed once video.moto3d.batch.retries retries are spent
     */
    private static function planRetried(array $shot, string $message): array
    {
        $failed = (int) ($shot['attempts'] ?? 0) > max(0, (int) config('video.moto3d.batch.retries'));

        return [
            'status' => $failed ? self::PLAN_FAILED : self::PLAN_WAITING,
            'code' => $failed ? 'batch.retries_exhausted' : 'batch.plan_retry',
            'message' => $message,
        ] + $shot;
    }

    /**
     * @param  list<array<string, mixed>>  $shots  the shots of the planning as they are now
     * @param  array<string, mixed>  $set  what else of the planning changes with them
     * @return ?Video3DBatch the batch read again, null when another write came first
     */
    private function savePlanning(Video3DBatch $batch, string $token, array $shots, array $set = []): ?Video3DBatch
    {
        $progress = (array) $batch->progress_json;
        $progress['planning'] = ['shots' => $shots] + $set + (array) $progress['planning'];

        return $this->save($batch, $token, $progress);
    }

    /** @return bool whether the batch runs its planning by code: preparing with a planning not done */
    private static function planningActive(Video3DBatch $batch): bool
    {
        return $batch->status === Video3DBatch::STATUS_PREPARING && ($batch->progress_json['planning']['status'] ?? null) === 'running';
    }

    /**
     * @param  mixed  $progress  progress_json of a batch
     * @return ?array<string, mixed> it with the planning stopped: the shots not planned are cancelled; null when it has no planning running
     */
    private static function withPlanningStopped(mixed $progress): ?array
    {
        if (! is_array($progress) || ($progress['planning']['status'] ?? null) !== 'running') {
            return null;
        }

        foreach ((array) ($progress['planning']['shots'] ?? []) as $index => $shot) {
            if (in_array($shot['status'] ?? null, [self::PLAN_WAITING, self::PLAN_RUNNING], true)) {
                $progress['planning']['shots'][$index] = ['status' => self::PLAN_CANCELLED, 'message' => 'Không lập: lượt đã dừng.'] + $shot;
            }
        }

        $progress['planning']['status'] = 'stopped';
        $progress['planning']['finished_at'] = now()->format(DATE_ATOM);

        return $progress;
    }

    /** @return string the operation id of the planning by code of a shot: the same batch, round, shot and attempt always give the same uuid, so planByCode() returns the plan it made */
    private static function planOperationOf(string $batchId, int $round, string $shotId, int $attempt): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'moto3d-film-plan:'.$batchId.':'.$round.':'.$shotId.':'.$attempt)->toString();
    }

    /**
     * Follows the exports of the batch held with $token and starts the next ones while the project has a free export slot
     * (video.moto3d.max_concurrent_per_project); composing once every shot finished, blocked or failed once no shot is left to run.
     *
     * @return ?int the seconds until the next step
     */
    private function renderStep(Video3DBatch $batch, string $token): ?int
    {
        $projectId = (string) $batch->project_id;

        if (($changed = $this->pinsChanged($batch)) !== null) {
            return $this->toStale($batch, $token, $changed);
        }

        $progress = (array) $batch->progress_json;
        $shots = array_values((array) ($progress['shots'] ?? []));
        $retries = max(0, (int) config('video.moto3d.batch.retries'));
        $changedRuns = false;

        foreach ($shots as $index => $shot) {
            $run = (array) ($shot['run'] ?? self::freshRun());

            if ($run['status'] !== self::RUN_EXPORTING || ! is_string($run['render_id'] ?? null)) {
                continue;
            }

            try {
                $state = $this->exportState($projectId, $run['render_id']);
            } catch (RuntimeException $e) {
                $state = ['status' => 'failed', 'error' => ['code' => 'moto3d_render_missing', 'message' => $e->getMessage()], 'message' => $e->getMessage(), 'percent' => 0];
            }

            $next = self::followed($run, $state, $retries);

            if ($next !== $run) {
                $shots[$index]['run'] = $next;
                $changedRuns = true;
            }
        }

        if ($changedRuns) {
            $batch = $this->save($batch, $token, ['shots' => $shots] + $progress);

            if ($batch === null) {
                return 0;
            }

            $progress = (array) $batch->progress_json;
        }

        $codes = array_values(array_map(static fn (array $shot): string => (string) $shot['shot_id'], $shots));
        $open = $this->openExports($projectId, $codes);
        $limit = max(1, (int) config('video.moto3d.max_concurrent_per_project'));
        $refs = array_column((array) ($progress['approved']['refs'] ?? []), null, 'shot_id');
        $requester = self::requesterOf($batch);

        foreach ($shots as $index => $shot) {
            $run = (array) ($shot['run'] ?? self::freshRun());

            if ($run['status'] !== self::RUN_WAITING) {
                continue;
            }

            if ($open >= $limit) {
                break;
            }

            $fresh = $this->batches->find((string) $batch->id);

            if (! $fresh instanceof Video3DBatch || $fresh->status !== Video3DBatch::STATUS_RENDERING || (int) $fresh->lock_version !== (int) $batch->lock_version) {
                return 0;
            }

            $planId = (string) ($refs[$shot['shot_id']]['plan_id'] ?? '');
            $attempt = (int) $run['attempts'] + 1;

            try {
                $state = $this->exportShot($projectId, $planId, self::operationOf((string) $batch->id, (string) $shot['shot_id'], $attempt, (int) $run['round']), $requester);
            } catch (RuntimeException $e) {
                if (($changed = $this->pinsChanged($batch)) !== null) {
                    return $this->toStale($batch, $token, $changed);
                }

                $run = ['attempts' => $attempt, 'message' => $e->getMessage(), 'code' => 'batch.render_failed', 'status' => $attempt > $retries ? self::RUN_FAILED : self::RUN_WAITING] + $run;
                $shots[$index]['run'] = $run;
                $batch = $this->save($batch, $token, ['shots' => $shots] + $progress);

                if ($batch === null) {
                    return 0;
                }

                $progress = (array) $batch->progress_json;

                continue;
            }

            $finished = ($state['status'] ?? null) === 'succeeded';
            $shots[$index]['run'] = [
                'status' => $finished ? self::RUN_SUCCEEDED : self::RUN_EXPORTING,
                'render_id' => (string) $state['render_id'],
                'attempts' => $attempt,
                'reused' => (bool) ($state['reused'] ?? false) && $finished,
                'message' => (string) ($state['message'] ?? ''),
                'code' => null,
                'percent' => (int) ($state['percent'] ?? 0),
            ] + $run;

            if (! ($state['reused'] ?? false)) {
                $open++;
            }

            $saved = $this->save($batch, $token, ['shots' => $shots] + $progress);

            if ($saved === null) {
                if (! ($state['reused'] ?? false)) {
                    $this->cancelExport($projectId, (string) $state['render_id']);
                }

                return 0;
            }

            $batch = $saved;
            $progress = (array) $batch->progress_json;
        }

        $runs = array_map(static fn (array $shot): string => (string) ($shot['run']['status'] ?? self::RUN_WAITING), $shots);

        if ($runs !== [] && array_values(array_unique($runs)) === [self::RUN_SUCCEEDED]) {
            return $this->advance($batch, $token, Video3DBatch::STATUS_COMPOSING);
        }

        if (array_intersect($runs, [self::RUN_WAITING, self::RUN_EXPORTING]) !== []) {
            return max(1, (int) config('video.moto3d.batch.poll_seconds'));
        }

        $problems = [];

        foreach ($shots as $shot) {
            $problems = [...$problems, ...self::runProblems($shot)];
        }

        $blocked = in_array(self::RUN_BLOCKED, $runs, true);

        return $this->end($batch, $token, $blocked ? Video3DBatch::STATUS_BLOCKED : Video3DBatch::STATUS_FAILED, $blocked
            ? count(array_keys($runs, self::RUN_BLOCKED, true)).' shot bị chặn bởi kiểm diễn hoạt hoặc dữ liệu — sửa kế hoạch rồi chuẩn bị lại, hoặc bấm Tiếp tục khi bộ dựng đã được sửa.'
            : count(array_keys($runs, self::RUN_FAILED, true)).' shot không xuất được sau '.($retries + 1).' lần thử — bấm Tiếp tục để thử lại.', $problems);
    }

    /**
     * Composes the timeline file of the batch held with $token from the finished exports of its shots in timeline order; checking
     * next, or failed once its bounded retries are spent.
     *
     * @return ?int the seconds until the next step
     */
    private function composeStep(Video3DBatch $batch, string $token): ?int
    {
        $projectId = (string) $batch->project_id;

        if (($changed = $this->pinsChanged($batch)) !== null) {
            return $this->toStale($batch, $token, $changed);
        }

        $id = (string) $batch->id;
        $progress = (array) $batch->progress_json;
        $order = array_values(array_map(static fn (array $shot): array => ['shot_id' => (string) $shot['shot_id'], 'render_id' => (string) ($shot['run']['render_id'] ?? '')], (array) ($progress['shots'] ?? [])));
        $every = max(1, (int) config('video.moto3d.batch.poll_seconds'));
        $last = microtime(true);
        $onTick = function () use ($id, $token, $every, &$last): bool {
            if (microtime(true) - $last < $every) {
                return true;
            }

            $last = microtime(true);
            $now = $this->batches->find($id);

            return $now instanceof Video3DBatch && $now->status === Video3DBatch::STATUS_COMPOSING && $this->batches->renew($id, $token, self::composeSeconds());
        };
        $this->batches->renew($id, $token, self::composeSeconds());

        try {
            $composed = $this->composeTimeline($projectId, $order, self::requesterOf($batch), ['on_tick' => $onTick]);
        } catch (RuntimeException $e) {
            $this->batches->renew($id, $token, self::leaseSeconds());
            $fresh = $this->batches->find($id);

            if (! $fresh instanceof Video3DBatch || $fresh->status !== Video3DBatch::STATUS_COMPOSING) {
                return 0;
            }

            if ($e->getCode() === Video3DTimelineService::STALE) {
                return $this->toStale($fresh, $token, $e->getMessage());
            }

            $attempts = (int) ($progress['compose']['attempts'] ?? 0) + 1;
            $retries = max(0, (int) config('video.moto3d.batch.retries'));

            if ($e->getCode() === Video3DTimelineService::INVALID || $attempts > $retries) {
                return $this->end($fresh, $token, $e->getCode() === Video3DTimelineService::INVALID ? Video3DBatch::STATUS_BLOCKED : Video3DBatch::STATUS_FAILED, 'Không dựng được toàn timeline'.($attempts > 1 ? ' sau '.$attempts.' lần' : '').': '.$e->getMessage(), [self::problem(['code' => 'batch.compose_failed', 'path' => '/timeline', 'message' => 'Không dựng được toàn timeline: '.$e->getMessage()])]);
            }

            return $this->save($fresh, $token, ['compose' => ['attempts' => $attempts, 'message' => $e->getMessage()]] + $progress) === null ? 0 : $every;
        }

        $this->batches->renew($id, $token, self::leaseSeconds());
        $fresh = $this->batches->find($id);

        if (! $fresh instanceof Video3DBatch || $fresh->status !== Video3DBatch::STATUS_COMPOSING) {
            return 0;
        }

        if (($composed['ok'] ?? false) !== true) {
            $problems = self::reportProblems(null, array_values(array_filter((array) ($composed['problems'] ?? []), 'is_array')));

            return $this->end($fresh, $token, Video3DBatch::STATUS_BLOCKED, 'Bộ kiểm toàn timeline chặn file: '.count($problems).' vấn đề — '.implode(' | ', array_slice(array_column($problems, 'message'), 0, 3)), $problems === [] ? [self::problem(['code' => 'batch.compose_failed', 'path' => '/timeline', 'message' => 'Bộ dựng toàn timeline không tạo được file.'])] : $problems);
        }

        return $this->advance($fresh, $token, Video3DBatch::STATUS_CHECKING, ['result_json' => ['format' => self::REPORT, 'timeline' => array_intersect_key($composed, array_flip(['file', 'manifest', 'reused']))]]);
    }

    /**
     * Checks what the batch held with $token made: the approved sources of every shot read again (the strict check), the report of
     * every shot render by layer, every shot file and the timeline file against the preset. Succeeded only when all pass; failed on
     * a file that does not hold (technical); with valid files, blocked on a failing data, executable or performance layer, and
     * blocked labelled Moto3DRenderPolicy::CONTENT_LABEL when every error is of the block class content: the diagnostic files
     * and the report stay in result_json (content: label and shots), never a pass; a shot whose plan was stored as a
     * diagnostic (Video3DShotService::contentOf()) never passes its performance layer. Stale on a changed source.
     *
     * @return ?int null: the batch ended
     */
    private function checkStep(Video3DBatch $batch, string $token): ?int
    {
        $projectId = (string) $batch->project_id;

        if (($changed = $this->pinsChanged($batch)) !== null) {
            return $this->toStale($batch, $token, $changed);
        }

        $progress = (array) $batch->progress_json;
        $refs = array_column((array) ($progress['approved']['refs'] ?? []), null, 'shot_id');
        $records = [];
        $plans = [];

        foreach ((array) ($progress['shots'] ?? []) as $shot) {
            $plan = $this->plans->findForProject($projectId, (string) ($refs[$shot['shot_id']]['plan_id'] ?? ''));
            $model = $plan === null ? null : $this->models->findForProject($projectId, (string) $plan->model_id);

            if ($plan === null || $model === null) {
                return $this->toStale($batch, $token, 'Kế hoạch 3D hoặc mô hình 3D đã duyệt của '.$shot['shot_id'].' không còn.');
            }

            $records[] = [$plan, $model];
            $plans[(string) $shot['shot_id']] = $plan;
        }

        $sources = $this->changedSources($projectId, $records);

        if ($sources !== []) {
            return $this->toStale($batch, $token, 'Nguồn đã duyệt của '.implode(', ', array_column($sources, 'shot_id')).' đã đổi sau khi lập kế hoạch 3D — '.implode(' ', array_values(array_unique(array_column($sources, 'message')))));
        }

        $layers = array_fill_keys(self::LAYERS, ['ok' => true, 'problems' => []]);
        $shotReports = [];
        $layoutOnly = [];
        $diagnosed = [];

        foreach ((array) ($progress['shots'] ?? []) as $shot) {
            $shotId = (string) $shot['shot_id'];
            $renderId = (string) ($shot['run']['render_id'] ?? '');
            $reference = isset($plans[$shotId]) && Video3DShotService::isLayoutOnly($plans[$shotId]) ? Video3DShotService::unperformedOf($plans[$shotId]) : null;

            try {
                $state = $this->exportState($projectId, $renderId);
            } catch (RuntimeException $e) {
                $state = ['status' => 'missing', 'artifact' => null, 'frames' => 0, 'report' => null, 'message' => $e->getMessage()];
            }

            $report = $this->reportOf($state, $renderId);
            $own = array_fill_keys(self::LAYERS, ['ok' => true, 'problems' => []]);

            if ($report === null) {
                $own['performance'] = ['ok' => false, 'problems' => [self::problem(['code' => 'batch.report_missing', 'shot_id' => $shotId, 'message' => 'Lượt xuất '.substr($renderId, 0, 8).' của '.$shotId.' không có báo cáo kiểm diễn hoạt — xuất lại shot này.'])]];
            } else {
                foreach (['data', 'executable', 'performance'] as $layer) {
                    $own[$layer] = $reference !== null && is_array($report['layers'][$layer] ?? null) && array_key_exists('ok', $report['layers'][$layer]) && $report['layers'][$layer]['ok'] === null
                        ? ['ok' => null, 'problems' => self::reportProblems($shotId, (array) ($report['layers'][$layer]['problems'] ?? []))]
                        : self::reportLayer($shotId, $report, $layer);
                }
            }

            if ($reference !== null) {
                $layoutOnly[] = $shotId;
                $own['performance'] = ['ok' => ($own['performance']['ok'] ?? null) === false ? false : null, 'problems' => [...$own['performance']['problems'], self::problem([
                    'code' => 'batch.layout_only', 'shot_id' => $shotId, 'actual' => $reference,
                    'message' => 'Shot '.$shotId.' chỉ là tham chiếu camera và bố cục — chưa diễn: '.implode(', ', $reference).'; các kiểm của các bước đó chưa thực hiện, shot không tính là đã diễn xong.',
                ])]];
            }

            $planContent = isset($plans[$shotId]) ? Video3DShotService::contentOf($plans[$shotId]) : [];

            if ($planContent !== [] && $own['performance']['ok'] === true) {
                $own['performance'] = ['ok' => false, 'problems' => [...$own['performance']['problems'], ...self::reportProblems($shotId, $planContent)]];
            }

            $diagnostic = $planContent !== [] || (array) ($report['content']['problems'] ?? []) !== [];

            if ($diagnostic) {
                $diagnosed[] = $shotId;
            }

            $file = $this->shotFileProblems($shotId, $state, $plans[$shotId] ?? null);
            $given = $report === null || ! is_array($report['layers']['file'] ?? null) ? ['ok' => true, 'problems' => []] : self::reportLayer($shotId, $report, 'file');
            $own['file'] = ['ok' => $file === [] && $given['ok'], 'problems' => [...$given['problems'], ...$file]];

            foreach (self::LAYERS as $layer) {
                $layers[$layer] = ['ok' => self::bothPass($layers[$layer]['ok'], $own[$layer]['ok']), 'problems' => [...$layers[$layer]['problems'], ...$own[$layer]['problems']]];
            }

            $shotReports[] = ['shot_id' => $shotId, 'render_id' => $renderId, 'reused' => (bool) ($shot['run']['reused'] ?? false), 'layers' => array_map(static fn (array $layer): ?bool => $layer['ok'], $own)]
                + ($reference === null ? [] : ['reference_kind' => Video3DShotService::LAYOUT_ONLY, 'unperformed' => $reference])
                + ($diagnostic ? ['content' => Moto3DRenderPolicy::CONTENT_LABEL] : []);
        }

        $result = (array) ($batch->result_json ?? []);
        $timelineFile = $this->timelineFileProblems((array) ($result['timeline'] ?? []));
        $layers['file'] = ['ok' => $layers['file']['ok'] === true && $timelineFile === [], 'problems' => [...$layers['file']['problems'], ...$timelineFile]];
        $layers['acceptance'] = ['ok' => null, 'problems' => [], 'note' => 'Người duyệt xem toàn phim và nghiệm thu cách diễn, bố cục, nhịp và khả năng đọc hành động — ngoài phần kiểm tự động.'];
        $content = $layers['data']['ok'] !== true || $layers['executable']['ok'] !== true || $layers['performance']['ok'] !== true;
        $to = match (true) {
            ! $layers['file']['ok'] => Video3DBatch::STATUS_FAILED,
            $content => Video3DBatch::STATUS_BLOCKED,
            default => Video3DBatch::STATUS_SUCCEEDED,
        };
        $problems = [...$layers['data']['problems'], ...$layers['executable']['problems'], ...$layers['performance']['problems'], ...$layers['file']['problems']];
        $errors = array_values(array_filter($problems, static fn (array $problem): bool => $problem['severity'] === 'error'));
        [$otherErrors, $contentErrors] = Moto3DRenderPolicy::contentSplit($errors);
        $labelled = $to === Video3DBatch::STATUS_BLOCKED && $contentErrors !== [] && $otherErrors === [];

        $performed = count(array_filter($shotReports, static fn (array $shot): bool => ! isset($shot['reference_kind']) && ! isset($shot['content']) && array_filter($shot['layers'], static fn (?bool $ok): bool => $ok !== true) === []));

        $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [Video3DBatch::STATUS_CHECKING], $to, [
            'result_json' => ['format' => self::REPORT, 'timeline' => $result['timeline'] ?? null, 'layers' => $layers, 'shots' => $shotReports, 'checked_at' => now()->format(DATE_ATOM)]
                + ($layoutOnly === [] ? [] : ['completed' => ['performed' => $performed, 'layout_only' => $layoutOnly, 'total' => count($shotReports)]])
                + ($diagnosed === [] ? [] : ['content' => ['ok' => false, 'label' => Moto3DRenderPolicy::CONTENT_LABEL, 'shots' => $diagnosed, 'problems' => count($contentErrors)]]),
            'error_json' => $to === Video3DBatch::STATUS_SUCCEEDED ? null : ['message' => ($labelled ? Moto3DRenderPolicy::CONTENT_LABEL.' — '.count($contentErrors).' yêu cầu bắt buộc của nguồn chưa đạt ('.implode(', ', $diagnosed).'); file chẩn đoán và báo cáo được giữ, không tính bản đạt, không dùng lại: ' : count($errors).' kiểm bắt buộc chưa đạt: ').implode(' | ', array_slice(array_column($errors, 'message'), 0, 3)), 'problems' => $errors],
        ]);

        return null;
    }

    /**
     * Ends a cancel of the batch held with $token: the exports it started are cancelled, no planning run is sent any more, then the
     * batch is cancelled.
     *
     * @return ?int null: the batch ended
     */
    private function cancelStep(Video3DBatch $batch, string $token): ?int
    {
        $progress = $this->stopExports($batch);
        $progress = self::withPlanningStopped($progress ?? $batch->progress_json) ?? $progress;

        $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [Video3DBatch::STATUS_CANCELLING], Video3DBatch::STATUS_CANCELLED, $progress === null ? [] : ['progress_json' => $progress]);

        return null;
    }

    /**
     * @return ?array<string, mixed> progress_json with every running export of the batch cancelled (Video3DRenderService::cancel(): the row ends at once, its process stops itself) and marked so; null when the batch has no progress
     */
    private function stopExports(Video3DBatch $batch): ?array
    {
        $progress = $batch->progress_json;

        if (! is_array($progress) || ! is_array($progress['shots'] ?? null)) {
            return null;
        }

        foreach ($progress['shots'] as $index => $shot) {
            $run = (array) ($shot['run'] ?? []);

            if (in_array($run['status'] ?? null, [self::RUN_EXPORTING, self::RUN_WAITING], true)) {
                if (($run['status'] ?? null) === self::RUN_EXPORTING && is_string($run['render_id'] ?? null)) {
                    try {
                        $this->cancelExport((string) $batch->project_id, $run['render_id']);
                    } catch (RuntimeException $e) {
                        Log::warning('moto3d film batch: a shot export could not be cancelled', ['batch_id' => (string) $batch->id, 'render_id' => $run['render_id'], 'error' => $e->getMessage()]);
                    }
                }

                $progress['shots'][$index]['run'] = ['status' => self::RUN_CANCELLED, 'message' => 'Đã huỷ cùng lượt.'] + $run;
            }
        }

        return $progress;
    }

    /**
     * @return ?int null: the batch is stale now, its running exports cancelled
     */
    private function toStale(Video3DBatch $batch, string $token, string $why): ?int
    {
        $progress = $this->stopExports($batch);

        return $this->end($batch, $token, Video3DBatch::STATUS_STALE, $why.' Lượt cần cập nhật — bấm Chuẩn bị toàn bộ để chuẩn bị lại.', [self::problem(['code' => 'batch.source_changed', 'message' => $why])], $progress);
    }

    /**
     * @param  list<array<string, mixed>>  $problems
     * @param  ?array<string, mixed>  $progress  progress_json to write with it, null to keep it
     * @return ?int null: the batch ended (or another write came first)
     */
    private function end(Video3DBatch $batch, string $token, string $to, string $message, array $problems, ?array $progress = null): ?int
    {
        $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [(string) $batch->status], $to, [
            'error_json' => ['message' => $message, 'problems' => $problems],
        ] + ($progress === null ? [] : ['progress_json' => $progress]));

        return null;
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return ?Video3DBatch the batch read again after its progress is written under the claim, null when another write came first
     */
    private function save(Video3DBatch $batch, string $token, array $progress): ?Video3DBatch
    {
        if (! $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [(string) $batch->status], (string) $batch->status, ['progress_json' => $progress])) {
            return null;
        }

        return $this->batches->find((string) $batch->id);
    }

    /**
     * @param  array<string, mixed>  $attributes  written with the move
     * @return int 0: the next step follows at once and reads what it finds, whether this move was written or another write came first
     */
    private function advance(Video3DBatch $batch, string $token, string $to, array $attributes = []): int
    {
        $this->batches->transition((string) $batch->id, $token, (int) $batch->lock_version, [(string) $batch->status], $to, $attributes);

        return 0;
    }

    /**
     * @param  array<string, mixed>  $report  the capture report of a shot render (CONTRACT §5)
     * @return array{ok: bool, problems: list<array<string, mixed>>} one layer of it: passed only when the report says ok and lists no error; the problems of its samples go with the performance layer
     */
    public static function reportLayer(string $shotId, array $report, string $layer): array
    {
        $given = (array) ($report['layers'][$layer] ?? []);
        $found = self::reportProblems($shotId, (array) ($given['problems'] ?? []));

        if ($layer === 'performance') {
            foreach ((array) ($report['samples'] ?? []) as $sample) {
                $found = [...$found, ...self::reportProblems($shotId, (array) (is_array($sample) ? ($sample['problems'] ?? []) : []), $sample)];
            }
        }

        $errors = array_values(array_filter($found, static fn (array $problem): bool => $problem['severity'] === 'error'));

        if (($given['ok'] ?? null) !== true && $found === []) {
            $found = [self::problem(['code' => 'batch.report_missing', 'shot_id' => $shotId, 'path' => '/layers/'.$layer, 'message' => 'Báo cáo của '.$shotId.' không ghi lớp kiểm '.$layer.' là đạt.'])];
        }

        return ['ok' => ($given['ok'] ?? null) === true && $errors === [], 'problems' => $found];
    }

    /**
     * @return ?string what changed since the batch pinned its sources, in Vietnamese: the approved shot plan, or a plan of the approved set that is no longer the approved plan in use of its shot (stale, replaced); null when every pin holds
     */
    private function pinsChanged(Video3DBatch $batch): ?string
    {
        $projectId = (string) $batch->project_id;

        try {
            $approved = $this->shotSource->approved($projectId);
        } catch (RuntimeException $e) {
            return 'Không đọc được kế hoạch shot đã duyệt: '.$e->getMessage();
        }

        if (($changed = self::shotPlanChanged((array) $batch->request_json, $approved)) !== null) {
            return $changed;
        }

        $refs = (array) ($batch->progress_json['approved']['refs'] ?? []);

        if ($refs === []) {
            return null;
        }

        $selected = [];

        foreach ($this->plans->selectedShotPlansOfProject($projectId) as $plan) {
            $selected[(string) $plan->shot_id] = $plan;
        }

        foreach ($refs as $ref) {
            $plan = $selected[(string) $ref['shot_id']] ?? null;

            if ($plan === null || (string) $plan->id !== (string) $ref['plan_id'] || $plan->status !== Video3DShotPlan::STATUS_APPROVED
                || self::bare((string) $plan->plan_sha256) !== self::bare((string) $ref['plan_sha256']) || self::bare((string) $plan->execution_sha256) !== self::bare((string) $ref['execution_sha256'])) {
                return 'Kế hoạch 3D đã duyệt của '.$ref['shot_id'].' không còn là bản lượt này ghim (bản '.substr((string) $ref['plan_id'], 0, 8).')'.($plan === null ? ' — shot không còn kế hoạch đang dùng.' : ' — đang dùng bản '.$plan->revision.' ở trạng thái '.$plan->status.'.');
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $request  request_json of a batch
     * @param  array<string, mixed>  $approved  Moto3DShotSource::approved()
     * @return ?string why the approved shot plan is not the one the batch pinned, null when it is
     */
    private static function shotPlanChanged(array $request, array $approved): ?string
    {
        $pinned = (array) ($request['shot_plan'] ?? []);
        $shots = array_values(array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : '', (array) ($approved['plan']['shots'] ?? [])));

        if (($pinned['stage_id'] ?? null) !== (string) $approved['stage_id'] || ! hash_equals((string) ($pinned['content_hash'] ?? ''), (string) ($approved['token']['content_hash'] ?? ''))) {
            return 'Kế hoạch shot đã duyệt đã đổi sau khi lượt chuẩn bị (ghim '.substr((string) ($pinned['stage_id'] ?? ''), 0, 8).', hiện '.substr((string) $approved['stage_id'], 0, 8).').';
        }

        if ($shots !== array_values((array) ($request['shots'] ?? []))) {
            return 'Danh sách shot của kế hoạch shot đã duyệt khác danh sách lượt đã ghim.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $run  the run of a shot that was exporting
     * @param  array<string, mixed>  $state  Video3DRenderService::progress() of its export
     * @return array<string, mixed> the run after it: finished, still exporting, back to waiting for a technical retry, failed once the retries are spent, or blocked on a content problem (never retried)
     */
    private static function followed(array $run, array $state, int $retries): array
    {
        $status = (string) ($state['status'] ?? 'failed');
        $message = (string) ($state['message'] ?? '');

        if ($status === 'succeeded') {
            return ['status' => self::RUN_SUCCEEDED, 'message' => $message, 'code' => null, 'percent' => 100] + $run;
        }

        if (in_array($status, ['queued', 'running'], true)) {
            return ['message' => $message, 'percent' => (int) ($state['percent'] ?? 0)] + $run;
        }

        $code = (string) ($state['error']['code'] ?? $status);
        $text = (string) ($state['error']['message'] ?? $message);
        $problems = [];

        foreach (['data', 'executable', 'performance'] as $layer) {
            foreach ((array) ($state['report']['layers'][$layer]['problems'] ?? []) as $problem) {
                if (is_array($problem)) {
                    $problems[] = $problem;
                }
            }
        }

        if (self::contentFailure($state)) {
            return ['status' => self::RUN_BLOCKED, 'message' => $text, 'code' => $code, 'problems' => $problems] + $run;
        }

        return ['status' => (int) $run['attempts'] > $retries ? self::RUN_FAILED : self::RUN_WAITING, 'message' => $text, 'code' => $code, 'previous' => [...array_values((array) ($run['previous'] ?? [])), (string) $run['render_id']]] + $run;
    }

    /**
     * @param  array<string, mixed>  $state  Video3DRenderService::progress() of an export that stopped
     * @return bool whether it stopped on its content — a problem code of the execution or camera checks, or a report whose data, executable or performance layer failed — which a retry would not change
     */
    private static function contentFailure(array $state): bool
    {
        if (preg_match('/^(execution|camera)\./', (string) ($state['error']['code'] ?? '')) === 1) {
            return true;
        }

        foreach (['data', 'executable', 'performance'] as $layer) {
            if (($state['report']['layers'][$layer]['ok'] ?? null) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of progress_json
     * @return list<array<string, mixed>> the problems of the run of a shot that did not finish
     */
    private static function runProblems(array $shot): array
    {
        $run = (array) ($shot['run'] ?? []);
        $shotId = (string) $shot['shot_id'];

        return match ($run['status'] ?? null) {
            self::RUN_BLOCKED => (array) ($run['problems'] ?? []) !== []
                ? self::reportProblems($shotId, (array) $run['problems'])
                : [self::problem(['code' => preg_match('/^(execution|camera)\./', (string) ($run['code'] ?? '')) === 1 ? (string) $run['code'] : 'batch.render_failed', 'shot_id' => $shotId, 'message' => (string) ($run['message'] ?? 'Shot bị chặn.')])],
            self::RUN_FAILED => [self::problem(['code' => 'batch.retries_exhausted', 'shot_id' => $shotId, 'expected' => 'succeeded', 'actual' => $run['code'] ?? null, 'message' => 'Không xuất được '.$shotId.' sau '.(int) ($run['attempts'] ?? 0).' lần thử: '.(string) ($run['message'] ?? '')])],
            default => [],
        };
    }

    /**
     * @param  ?string  $shotId  the shot they are of, which fills a problem that names none; null for the whole timeline
     * @param  list<mixed>  $given  problems of a report (CONTRACT §4)
     * @param  mixed  $sample  the sample they come from, whose frame and time fill what a problem leaves out
     * @return list<array<string, mixed>> each as a full problem of the shot
     */
    private static function reportProblems(?string $shotId, array $given, mixed $sample = null): array
    {
        $found = [];

        foreach ($given as $problem) {
            if (is_array($problem)) {
                $found[] = self::problem($problem + ['shot_id' => $shotId, 't_ms' => is_array($sample) ? ($sample['t_ms'] ?? null) : null, 'frame' => is_array($sample) ? ($sample['frame'] ?? null) : null]);
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $state  Video3DRenderService::progress() of the export of a shot
     * @return ?array<string, mixed> the capture report (moto-3d-shot-report-v1) stored on that render: the one progress() carries, else the one its artifact manifest keeps; null when it has none
     */
    private function reportOf(array $state, string $renderId): ?array
    {
        if (is_array($state['report'] ?? null)) {
            return $state['report'];
        }

        $report = Str::isUuid($renderId) ? ($this->renderRows->findMotionReference($renderId)?->artifact_manifest['report'] ?? null) : null;

        return is_array($report) && ($report['format'] ?? null) === Video3DRenderService::REPORT ? $report : null;
    }

    /**
     * @param  array<string, mixed>  $state  Video3DRenderService::progress() of the export of the shot
     * @return list<array<string, mixed>> what its MP4 fails of the preset: finished, the file on its disk with its hash, its size, its frame rate and every frame of the plan
     */
    private function shotFileProblems(string $shotId, array $state, ?Video3DShotPlan $plan): array
    {
        $artifact = is_array($state['artifact'] ?? null) ? $state['artifact'] : null;
        $say = static fn (string $message, mixed $expected = null, mixed $actual = null): array => self::problem(['code' => 'batch.file_invalid', 'shot_id' => $shotId, 'path' => '/shots/'.$shotId.'/file', 'expected' => $expected, 'actual' => $actual, 'message' => $message]);

        if (($state['status'] ?? null) !== 'succeeded' || $artifact === null) {
            return [$say('Lượt xuất của '.$shotId.' chưa xong hoặc không có file: '.(string) ($state['message'] ?? ''), 'succeeded', $state['status'] ?? null)];
        }

        $preset = Video3DTaskSupport::preset((int) ($plan?->plan_json['output']['fps'] ?? Moto3DShotDraft::FPS));
        $fps = (int) ($preset['fps'] ?? 24);
        $duration = (int) ($plan?->plan_json['output']['duration_ms'] ?? 0);
        $expected = $duration > 0 ? Video3DRenderService::frameCount($duration, $fps) : (int) ($state['frames'] ?? 0);
        $problems = [];

        foreach (['width' => (int) ($preset['width'] ?? 1080), 'height' => (int) ($preset['height'] ?? 1920), 'fps' => $fps, 'frames' => $expected] as $key => $value) {
            if ((int) ($artifact[$key] ?? 0) !== $value) {
                $problems[] = $say('File của '.$shotId.' có '.$key.' '.(int) ($artifact[$key] ?? 0).', cần '.$value.'.', $value, (int) ($artifact[$key] ?? 0));
            }
        }

        $disk = $this->storage->disk((string) config('video.veo.disk'));
        $path = (string) ($artifact['path'] ?? '');

        if ($path === '' || ! $disk->exists($path)) {
            $problems[] = $say('File của '.$shotId.' không còn trên đĩa.', $path, null);
        } elseif (! hash_equals(self::bare((string) ($artifact['sha256'] ?? '')), (string) hash('sha256', (string) $disk->get($path)))) {
            $problems[] = $say('File của '.$shotId.' khác bản lượt xuất ghi (sha256 lệch).', self::bare((string) ($artifact['sha256'] ?? '')), null);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $timeline  what Video3DTimelineService::compose() returned: {file, manifest}
     * @return list<array<string, mixed>> what the timeline MP4 fails of the preset: its file there with its hash, its size, its frame rate, its codec and the frames the manifest expects
     */
    private function timelineFileProblems(array $timeline): array
    {
        $file = is_array($timeline['file'] ?? null) ? $timeline['file'] : null;
        $say = static fn (string $message, mixed $expected = null, mixed $actual = null): array => self::problem(['code' => 'batch.file_invalid', 'path' => '/timeline/file', 'expected' => $expected, 'actual' => $actual, 'message' => $message]);

        if ($file === null) {
            return [$say('Không có file toàn timeline.')];
        }

        $manifest = is_array($timeline['manifest'] ?? null) ? $timeline['manifest'] : [];
        $preset = (array) config('video.moto3d.preset');

        foreach ((array) config('video.moto3d.presets') as $other) {
            if (is_array($other) && ($other['id'] ?? null) === ($manifest['preset'] ?? null)) {
                $preset = array_replace($preset, $other);
            }
        }

        $problems = [];
        $expectedFrames = $file['expected_frames'] ?? $manifest['file']['expected_frames'] ?? $manifest['expected_frames'] ?? null;
        $file['codec'] ??= $manifest['file']['codec'] ?? null;

        foreach (['width' => (int) ($preset['width'] ?? 1080), 'height' => (int) ($preset['height'] ?? 1920), 'fps' => (int) ($preset['fps'] ?? 24)] as $key => $value) {
            if ((int) ($file[$key] ?? 0) !== $value) {
                $problems[] = $say('File toàn timeline có '.$key.' '.(int) ($file[$key] ?? 0).', cần '.$value.'.', $value, (int) ($file[$key] ?? 0));
            }
        }

        if (! is_int($expectedFrames) || (int) ($file['frames'] ?? -1) !== $expectedFrames) {
            $problems[] = $say('File toàn timeline có '.(int) ($file['frames'] ?? 0).' khung, cần '.json_encode($expectedFrames).'.', $expectedFrames, $file['frames'] ?? null);
        }

        if ($file['codec'] !== null && (string) $file['codec'] !== (string) ($preset['codec'] ?? 'h264')) {
            $problems[] = $say('File toàn timeline mã hoá '.$file['codec'].', cần '.($preset['codec'] ?? 'h264').'.', $preset['codec'] ?? 'h264', $file['codec']);
        }

        $local = $this->timelinePath($file);

        if ($local === null || ! is_file($local)) {
            $problems[] = $say('File toàn timeline không còn trên đĩa.', $file['path']['path'] ?? $file['path'] ?? null, null);
        } elseif (isset($file['sha256']) && ! hash_equals(self::bare((string) $file['sha256']), (string) hash_file('sha256', $local))) {
            $problems[] = $say('File toàn timeline khác bản bộ dựng ghi (sha256 lệch).', self::bare((string) $file['sha256']), null);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $file  the file part of what compose() returned: its path {disk, path} on a disk
     * @return ?string where the timeline MP4 is on this machine, null when compose() named no path
     */
    private function timelinePath(array $file): ?string
    {
        $where = is_array($file['path'] ?? null) ? $file['path'] : ['disk' => $file['disk'] ?? null, 'path' => $file['path'] ?? null];

        if (! is_string($where['path'] ?? null) || $where['path'] === '') {
            return null;
        }

        try {
            return $this->storage->disk((string) ($where['disk'] ?? config('video.moto3d.disk')))->path($where['path']);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $shotIds  the shots of the batch in timeline order
     * @param  array<string, array<string, mixed>>  $rows  the approved shots by id
     * @param  array<string, Video3DShotPlan>  $plans  the plan each shot reuses, by shot
     * @param  array<string, list<string>>  $unperformed  by shot, the bindings its plan of camera and layout only does not perform
     * @return array<string, mixed> filmCoverage() when every shot is a shot of the film handoff; else the coverage of before: {shots, steps, pairs, events, covered_pairs, covered_events, missing, not_performed?, unread?} — the actor–step pairs the approved action timelines name — one per actor of a step, one vehicle pair for a step with no actor — against the bindings of the executions the shots reuse; a pair of a shot with no plan to reuse is missing and not planned; a pair a plan of camera and layout only does not perform is neither covered nor missing but not performed, and its events are not performed in full; unread the shots whose source declares actions of which none was counted
     */
    private static function coverage(array $shotIds, array $rows, array $plans, array $unperformed = []): array
    {
        if ($shotIds !== [] && array_filter($shotIds, static fn (string $shotId): bool => ! MotoShotFilmSource::isShot((array) ($rows[$shotId] ?? []))) === []) {
            return self::filmCoverage($shotIds, $rows, $plans, $unperformed);
        }

        $unread = [];
        $steps = 0;
        $pairs = 0;
        $covered = 0;
        $events = [];
        $coveredEvents = [];
        $missing = [];
        $notPerformed = [];

        foreach ($shotIds as $shotId) {
            $bound = [];
            $plan = $plans[$shotId] ?? null;
            $before = $steps;

            foreach ((array) ($plan?->execution_json['bindings'] ?? []) as $binding) {
                if (is_array($binding) && is_string($binding['step_id'] ?? null) && is_string($binding['actor'] ?? null)) {
                    $bound[$binding['step_id'].'.'.$binding['actor']] = true;
                }
            }

            foreach ((array) ($rows[$shotId]['action_timeline'] ?? []) as $step) {
                if (! is_array($step) || ! is_string($step['id'] ?? null)) {
                    continue;
                }

                $steps++;
                $eventIds = array_values(array_filter((array) ($step['event_ids'] ?? []), 'is_string'));
                $actors = array_values(array_filter((array) ($step['actor_ids'] ?? []), 'is_string'));

                foreach ($eventIds as $event) {
                    $events[$event] = true;
                }

                $allBound = true;

                foreach ($actors === [] ? ['vehicle'] : $actors as $actor) {
                    $pairs++;

                    if (in_array($step['id'].'.'.$actor, $unperformed[$shotId] ?? [], true)) {
                        $allBound = false;
                        $notPerformed[] = ['shot_id' => $shotId, 'step_id' => $step['id'], 'actor' => $actor, 'event_ids' => $eventIds];

                        continue;
                    }

                    if (isset($bound[$step['id'].'.'.$actor])) {
                        $covered++;

                        continue;
                    }

                    $allBound = false;
                    $missing[] = ['shot_id' => $shotId, 'step_id' => $step['id'], 'actor' => $actor, 'event_ids' => $eventIds, 'start_ms' => is_int($step['start_ms'] ?? null) ? $step['start_ms'] : null, 'end_ms' => is_int($step['end_ms'] ?? null) ? $step['end_ms'] : null, 'planned' => $plan !== null];
                }

                if ($allBound) {
                    foreach ($eventIds as $event) {
                        $coveredEvents[$event] = true;
                    }
                }
            }

            if ($steps === $before && self::declaredActions((array) ($rows[$shotId] ?? [])) > 0) {
                $unread[] = $shotId;
            }
        }

        return ['shots' => count($shotIds), 'steps' => $steps, 'pairs' => $pairs, 'events' => count($events), 'covered_pairs' => $covered, 'covered_events' => count($coveredEvents), 'missing' => $missing]
            + ($notPerformed === [] ? [] : ['not_performed' => $notPerformed])
            + ($unread === [] ? [] : ['unread' => $unread]);
    }

    /**
     * @param  array<string, mixed>  $row  an approved shot
     * @return int how many actions its source declares: the actions of a shot of the film handoff, the steps of a legacy action timeline
     */
    private static function declaredActions(array $row): int
    {
        return count(array_filter((array) ($row['actions'] ?? []), 'is_array')) + count(array_filter((array) ($row['action_timeline'] ?? []), 'is_array'));
    }

    /**
     * The coverage of a film handoff, counted from the source actions of each shot and the table that maps them to bindings
     * (Moto3DFilmShotAdapter::actionMap(), the same table the planner, the solver and the checks read): a segment is one source
     * action in one shot, so an action the handoff carries over two shots is two segments of one action. A segment is executed
     * only when the shot reuses a plan that passed its gate (Video3DShotService::planningNeeds(): stored, compiled and checked
     * again now) and every binding the table maps it to is in its execution, performed (not kept out by a plan of camera and
     * layout only, and performed in the build of the planner when it lists its bindings) and compiled to timed segments. Being
     * bound is not enough. A shot with no action counts no segment and is covered by its plan alone; a shot whose source declares
     * actions of which none is counted is unread — a failure of the check of the data, never a coverage of zero.
     *
     * @param  list<string>  $shotIds  the shots of the batch in timeline order
     * @param  array<string, array<string, mixed>>  $rows  the approved shots of the film handoff by id
     * @param  array<string, Video3DShotPlan>  $plans  the plan each shot reuses, by shot
     * @param  array<string, list<string>>  $unperformed  by shot, the bindings its plan of camera and layout only does not perform
     * @return array{format: string, shots: int, covered_shots: int, actions: int, executed_actions: int, segments: int, mapped_segments: int, executed_segments: int, dropped_actions: int, dropped: list<array{shot_id: string, step_id: string, source_action_id: string, actors: list<string>, reason: string, message: string}>, missing: list<array{shot_id: string, step_id: string, source_action_id: string, actor: string, event_ids: list<string>, start_ms: ?int, end_ms: ?int, planned: bool}>, not_performed?: list<array{shot_id: string, step_id: string, actor: string, event_ids: list<string>}>, unread?: list<string>}
     */
    private static function filmCoverage(array $shotIds, array $rows, array $plans, array $unperformed): array
    {
        $actions = [];
        $dropped = [];
        $missing = [];
        $notPerformed = [];
        $unread = [];
        $segments = 0;
        $mapped = 0;
        $executed = 0;
        $coveredShots = 0;

        foreach ($shotIds as $shotId) {
            $row = (array) $rows[$shotId];
            $plan = $plans[$shotId] ?? null;
            $map = Moto3DFilmShotAdapter::actionMap($row);
            $bound = array_column(array_values(array_filter((array) ($plan?->execution_json['bindings'] ?? []), static fn (mixed $binding): bool => is_array($binding) && is_string($binding['binding_id'] ?? null))), null, 'binding_id');
            $built = array_column(array_values(array_filter((array) ($plan?->validation_json['build']['bindings'] ?? []), static fn (mixed $view): bool => is_array($view) && is_string($view['binding_id'] ?? null))), 'status', 'binding_id');
            $byStep = [];
            $working = [];
            $allExecuted = $plan !== null;

            foreach ($map['action_map'] as $entry) {
                $byStep[$entry['step_id']][] = $entry;
            }

            foreach ((array) ($plan?->execution_json['hand_actions'] ?? []) as $handAction) {
                if (is_array($handAction) && is_string($handAction['binding_id'] ?? null) && is_string($handAction['hand'] ?? null) && is_numeric($handAction['start_ms'] ?? null) && is_numeric($handAction['end_ms'] ?? null)) {
                    $working[$handAction['binding_id']][$handAction['hand']][] = [(int) $handAction['start_ms'], (int) $handAction['end_ms']];
                }
            }

            foreach ($map['action_timeline'] as $step) {
                $segments++;
                $actionId = (string) $step['source_action_id'];
                $actions[$actionId] ??= true;
                $entries = $byStep[$step['id']] ?? [];
                $actors = array_values(array_map(static fn (array $entry): string => $entry['actor'], $entries));
                $reason = null;

                if ($entries !== []) {
                    $mapped++;
                }

                foreach ($entries as $entry) {
                    $binding = $bound[$entry['binding_id']] ?? null;

                    if (in_array($entry['binding_id'], $unperformed[$shotId] ?? [], true) || ($binding !== null && isset($built[$entry['binding_id']]) && $built[$entry['binding_id']] !== 'performed')) {
                        $notPerformed[] = ['shot_id' => $shotId, 'step_id' => $step['id'], 'actor' => $entry['actor'], 'event_ids' => []];
                        $reason ??= ($built[$entry['binding_id']] ?? null) === 'contact_lost' ? 'contact_lost' : 'not_performed';
                    } elseif ($binding === null) {
                        $missing[] = ['shot_id' => $shotId, 'step_id' => $step['id'], 'source_action_id' => $actionId, 'actor' => $entry['actor'], 'event_ids' => [], 'start_ms' => $step['start_ms'], 'end_ms' => $step['end_ms'], 'planned' => $plan !== null];
                        $reason ??= $plan === null ? 'no_plan' : 'unbound';
                    } elseif (array_filter((array) ($binding['segments'] ?? []), static fn (mixed $segment): bool => is_array($segment) && is_numeric($segment['start_ms'] ?? null) && is_numeric($segment['end_ms'] ?? null) && $segment['end_ms'] > $segment['start_ms']) === []) {
                        $reason ??= 'no_effect';
                    } elseif (! self::handsKept($entry['hand'] ?? null, $working[$entry['binding_id']] ?? [])) {
                        $reason ??= 'hand_dropped';
                    }
                }

                $reason ??= match (true) {
                    $entries === [] => 'unmapped',
                    $plan === null => 'no_plan',
                    default => null,
                };

                if ($reason === null) {
                    $executed++;

                    continue;
                }

                $allExecuted = false;
                $actions[$actionId] = false;
                $dropped[] = ['shot_id' => $shotId, 'step_id' => (string) $step['id'], 'source_action_id' => $actionId, 'actors' => $actors, 'reason' => $reason, 'message' => self::droppedText($shotId, (string) $step['id'], $actionId, $actors, $reason)];
            }

            if ($map['action_timeline'] === [] && self::declaredActions($row) > 0) {
                $unread[] = $shotId;
                $allExecuted = false;
            }

            $coveredShots += $allExecuted ? 1 : 0;
        }

        return [
            'format' => self::COVERAGE,
            'shots' => count($shotIds),
            'covered_shots' => $coveredShots,
            'actions' => count($actions),
            'executed_actions' => count(array_filter($actions)),
            'segments' => $segments,
            'mapped_segments' => $mapped,
            'executed_segments' => $executed,
            'dropped_actions' => count($actions) - count(array_filter($actions)),
            'dropped' => $dropped,
            'missing' => $missing,
        ] + ($notPerformed === [] ? [] : ['not_performed' => $notPerformed]) + ($unread === [] ? [] : ['unread' => $unread]);
    }

    private static function handsKept(?string $hand, array $working): bool
    {
        $need = ['both' => ['hand_l', 'hand_r'], 'left' => ['hand_l'], 'right' => ['hand_r']][$hand ?? ''] ?? [];

        if ($need === [] || $working === []) {
            return true;
        }

        if (array_diff($need, array_keys($working)) !== []) {
            return false;
        }

        if (count($need) < 2) {
            return true;
        }

        foreach ($working['hand_l'] as [$leftStart, $leftEnd]) {
            foreach ($working['hand_r'] as [$rightStart, $rightEnd]) {
                if (min($leftEnd, $rightEnd) > max($leftStart, $rightStart)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $actors
     * @param  string  $reason  filmCoverage() dropped reason
     * @return string why a segment of a source action is not executed, in Vietnamese
     */
    private static function droppedText(string $shotId, string $stepId, string $actionId, array $actors, string $reason): string
    {
        $subject = 'Action '.$actionId.' ('.$stepId.($actors === [] ? '' : ' · '.implode(', ', $actors)).') của '.$shotId;

        return $subject.match ($reason) {
            'unmapped' => ' không ánh xạ được tới actor nào bộ dựng biết — không có binding để thực hiện.',
            'no_plan' => ' chưa thực hiện: shot chưa có kế hoạch 3D dùng được.',
            'unbound' => ' không có binding trong kế hoạch thực thi đã lưu.',
            'not_performed' => ' chưa diễn: kế hoạch chỉ có camera và bố cục ở bước này.',
            'contact_lost' => ' chưa đạt: tiếp xúc cần cho thao tác hụt quá dung sai đã ghim — không tính là đã thực hiện.',
            'hand_dropped' => ' chưa đạt: nguồn ghi rõ tay làm thao tác (hand), kế hoạch thực thi thiếu tay đó hoặc không cho hai tay cùng làm một lúc.',
            default => ' có binding nhưng không biên dịch ra đoạn chuyển động hay kết quả nào.',
        };
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array{shot_id: string, plan_id: string, lock_version: int, plan_sha256: string, execution_sha256: string}> the revisions the batch prepared, in timeline order: what "Duyệt và xuất toàn bộ" approves — the plans each shot reuses, the plans of camera and layout only, which are rendered as auxiliary references and never counted as performed, and the plans made in its planning that have not passed their content (content), rendered as diagnostics of a batch that ends blocked
     */
    private static function refsOf(array $progress): array
    {
        $refs = [];

        foreach ((array) ($progress['shots'] ?? []) as $shot) {
            if ((in_array($shot['state'] ?? null, [self::NEED_REUSABLE, self::NEED_LAYOUT_ONLY], true) || (array) ($shot['content'] ?? []) !== []) && is_array($shot['plan'] ?? null)) {
                $refs[] = [
                    'shot_id' => (string) $shot['shot_id'],
                    'plan_id' => (string) $shot['plan']['id'],
                    'lock_version' => (int) $shot['plan']['lock_version'],
                    'plan_sha256' => (string) $shot['plan']['plan_sha256'],
                    'execution_sha256' => (string) $shot['plan']['execution_sha256'],
                ];
            }
        }

        return $refs;
    }

    /**
     * @param  list<mixed>  $refs
     * @return list<string> each revision as "plan_id|lock_version|plan_sha256|execution_sha256", hashes without their sha256: prefix, sorted: two sets compared as sets
     */
    private static function normalRefs(array $refs): array
    {
        $rows = array_values(array_map(static fn (mixed $ref): string => is_array($ref)
            ? strtolower((string) ($ref['plan_id'] ?? '')).'|'.(int) ($ref['lock_version'] ?? -1).'|'.self::bare((string) ($ref['plan_sha256'] ?? '')).'|'.self::bare((string) ($ref['execution_sha256'] ?? ''))
            : '', $refs));
        sort($rows);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $before  the run of a shot before, whose earlier renders are kept
     * @return array<string, mixed> the run of a shot that waits for its export
     */
    private static function freshRun(array $before = []): array
    {
        $previous = array_values((array) ($before['previous'] ?? []));

        if (is_string($before['render_id'] ?? null)) {
            $previous[] = $before['render_id'];
        }

        return ['status' => self::RUN_WAITING, 'render_id' => null, 'attempts' => 0, 'round' => (int) ($before['round'] ?? -1) + 1, 'reused' => false, 'message' => null, 'code' => null, 'percent' => 0, 'previous' => array_values(array_unique($previous))];
    }

    /** @return string the operation id of one export of a shot: the same batch, shot, round and attempt always give the same uuid */
    private static function operationOf(string $batchId, string $shotId, int $attempt, int $round): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'moto3d-film:'.$batchId.':'.$shotId.':'.$round.':'.$attempt)->toString();
    }

    /**
     * @param  list<string>  $codes  the shots of the timeline
     * @return int the motion reference exports of those shots not ended now, whoever started them: what the limit of the project counts
     */
    private function openExports(string $projectId, array $codes): int
    {
        $ids = $this->shotRows->findMotoClipShots($projectId, null, $codes)->pluck('id')->all();

        return $this->renderRows->findMotionReferencesOfShots($ids)->filter(static fn (VideoRender $row): bool => ! $row->isTerminal())->count();
    }

    /**
     * Starts the worker of a batch: RunVideo3DBatchJob on the video queue, else a hidden background php artisan video:3d-film.
     *
     * @throws RuntimeException in Vietnamese when the background process could not be started
     */
    private function kick(Video3DBatch $batch): void
    {
        $projectId = (string) $batch->project_id;

        if (VideoQueues::enabled()) {
            RunVideo3DBatchJob::dispatch($projectId, (string) $batch->id)
                ->onConnection(VideoQueues::CONNECTION)
                ->onQueue(self::lane((string) $batch->status, self::requesterOf($batch)));

            return;
        }

        $log = $this->storage->disk((string) config('video.moto3d.disk'))->path((string) config('video.moto3d.work_dir').'/'.$projectId.'/3d/batch-'.$batch->id.'.log');

        if (! $this->launcher->launch(['video:3d-film', $projectId, '--work='.$batch->id], $log)) {
            throw new RuntimeException('Không khởi động được tiến trình nền php artisan video:3d-film (đặt VIDEO_3D_PHP_BIN) — lượt vẫn giữ trạng thái '.self::statusName((string) $batch->status).'; bấm Tiếp tục để thử lại.');
        }
    }

    /**
     * @return array<string, mixed> the batch as the screen and the command show it: id, short, status, label, tone, lock_version, operation_id, times, worker {held, lease_expires_at}, source (the approved shot plan it pinned), shots (each with its need, plan and run), coverage (filmCoverage() for a film handoff, the coverage of before otherwise), planning (the planning by code, with active, done — the shots tried — and succeeded — the shots it planned or reused —, null before one), refs (what "Duyệt và xuất toàn bộ" approves), approved, problems (every problem, CONTRACT §4), layers (data, executable, performance, file, acceptance) once checked, layout_only (the shots whose plan is camera and layout only), completed ({performed, layout_only, total} once checked with such shots: only shots performed in full and passing every check count), timeline (what compose() returned), message (what it means now) and actions {approve, resume, cancel}
     */
    private function describe(Video3DBatch $batch): array
    {
        $progress = (array) ($batch->progress_json ?? []);
        $result = (array) ($batch->result_json ?? []);
        $error = (array) ($batch->error_json ?? []);
        $status = (string) $batch->status;
        $shots = array_values((array) ($progress['shots'] ?? []));
        $refs = self::refsOf($progress);
        $held = $batch->claim_token !== null && $batch->lease_expires_at !== null && $batch->lease_expires_at->getTimestamp() > now()->getTimestamp();
        $problems = [];
        $seen = [];

        foreach ([...(array) ($progress['problems'] ?? []), ...(array) ($error['problems'] ?? []), ...self::layerProblems($result)] as $problem) {
            if (! is_array($problem)) {
                continue;
            }

            $problem = self::problem($problem);
            $key = (string) json_encode($problem);

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $problems[] = $problem;
            }
        }

        $errors = array_values(array_filter(Moto3DRenderPolicy::contentSplit($problems)[0], static fn (array $problem): bool => $problem['severity'] === 'error'));
        $diagnostics = array_values(array_map(static fn (array $shot): string => (string) $shot['shot_id'], array_filter($shots, static fn (mixed $shot): bool => is_array($shot) && (array) ($shot['content'] ?? []) !== [])));
        $content = is_array($result['content'] ?? null) ? $result['content'] : (is_array($progress['content'] ?? null) ? $progress['content'] : null);
        $approvable = $status === Video3DBatch::STATUS_NEEDS_REVIEW && $shots !== [] && $errors === [] && count($refs) === count($shots);
        $planning = is_array($progress['planning'] ?? null) ? $progress['planning'] : null;
        $planningActive = self::planningActive($batch);
        $resumable = (in_array($status, self::RESUMABLE, true) && is_array($progress['approved'] ?? null))
            || (in_array($status, Video3DBatch::CLAIMABLE, true) && ! $held && ! in_array($status, [Video3DBatch::STATUS_PENDING, Video3DBatch::STATUS_PREPARING, Video3DBatch::STATUS_CANCELLING], true))
            || ($planningActive && ! $held);
        $planningShots = array_values((array) ($planning['shots'] ?? []));
        $planningDone = count(array_filter($planningShots, static fn (mixed $shot): bool => is_array($shot) && ! in_array($shot['status'] ?? null, [self::PLAN_WAITING, self::PLAN_RUNNING], true)));
        $planningSucceeded = count(array_filter($planningShots, static fn (mixed $shot): bool => is_array($shot) && in_array($shot['status'] ?? null, [self::PLAN_APPLIED, self::PLAN_REUSED], true)));
        $layoutOnly = array_values(array_map(static fn (array $shot): string => (string) $shot['shot_id'], array_filter($shots, static fn (mixed $shot): bool => is_array($shot) && ($shot['state'] ?? null) === self::NEED_LAYOUT_ONLY)));
        $message = match ($status) {
            Video3DBatch::STATUS_PREPARING => $planningActive
                ? 'Đang lập bằng code: '.$planningDone.'/'.count($planningShots).' shot đã thử, '.$planningSucceeded.'/'.count($planningShots).' lập thành công — lần lượt theo thứ tự timeline, không gọi AI, không tính tiền; xong thì lượt tự chuẩn bị lại.'
                : self::statusName($status),
            Video3DBatch::STATUS_NEEDS_REVIEW => match (true) {
                $errors !== [] => 'Còn '.count($errors).' vấn đề — xem bảng bên dưới.',
                $diagnostics !== [] => Moto3DRenderPolicy::CONTENT_LABEL.': '.count($diagnostics).' shot ('.implode(', ', $diagnostics).') có yêu cầu bắt buộc của nguồn chưa đạt — xem bảng bên dưới. Bấm Duyệt và xuất toàn bộ chỉ để xuất file chẩn đoán kèm báo cáo; lượt sẽ kết thúc Bị chặn, không tính bản đạt, không dùng lại.',
                $layoutOnly !== [] => 'Đủ '.count($refs).' kế hoạch 3D: '.(count($refs) - count($layoutOnly)).' shot diễn đủ, '.count($layoutOnly).' shot chỉ camera và bố cục ('.implode(', ', $layoutOnly).') — bấm Duyệt và xuất toàn bộ để duyệt đúng các bản này và xuất cả phim; shot chỉ camera và bố cục được xuất làm tham chiếu phụ, không tính là đã diễn xong.',
                default => 'Đủ '.count($refs).' kế hoạch 3D dùng lại được — bấm Duyệt và xuất toàn bộ để duyệt đúng các bản này và xuất cả phim.',
            },
            Video3DBatch::STATUS_SUCCEEDED => 'Mọi shot và file toàn timeline đạt kiểm bắt buộc — người duyệt xem phim để nghiệm thu.',
            default => (string) ($error['message'] ?? self::statusName($status)),
        };

        return [
            'id' => (string) $batch->id,
            'short' => substr((string) $batch->id, 0, 8),
            'status' => $status,
            'label' => self::statusName($status),
            'tone' => self::STATUS_TEXT[$status][0] ?? 'mute',
            'working' => in_array($status, self::WORKING, true),
            'lock_version' => (int) $batch->lock_version,
            'operation_id' => (string) $batch->operation_id,
            'created_at' => $batch->created_at?->format(DATE_ATOM),
            'started_at' => $batch->started_at?->format(DATE_ATOM),
            'finished_at' => $batch->finished_at?->format(DATE_ATOM),
            'cancel_requested_at' => $batch->cancel_requested_at?->format(DATE_ATOM),
            'worker' => ['held' => $held, 'lease_expires_at' => $batch->lease_expires_at?->format(DATE_ATOM)],
            'source' => (array) ($batch->request_json['shot_plan'] ?? []),
            'shots' => $shots,
            'coverage' => is_array($progress['coverage'] ?? null) ? $progress['coverage'] : null,
            'planning' => $planning === null ? null : ['active' => $planningActive, 'done' => $planningDone, 'succeeded' => $planningSucceeded] + $planning,
            'refs' => $refs,
            'approved' => is_array($progress['approved'] ?? null) ? $progress['approved'] : null,
            'problems' => $problems,
            'layers' => is_array($result['layers'] ?? null) ? $result['layers'] : null,
            'layout_only' => $layoutOnly,
            'content' => $content,
            'completed' => is_array($result['completed'] ?? null) ? $result['completed'] : null,
            'timeline' => is_array($result['timeline'] ?? null) ? $result['timeline'] : null,
            'compose' => (array) ($progress['compose'] ?? []),
            'message' => $message,
            'actions' => [
                'approve' => $approvable,
                'resume' => $resumable,
                'cancel' => ! $batch->isTerminal() && $status !== Video3DBatch::STATUS_CANCELLING,
            ],
        ];
    }

    /** @return ?bool a layer of two parts: failed when either failed, not performed (null) when either was not performed, passed only when both passed */
    private static function bothPass(?bool $first, ?bool $second): ?bool
    {
        return match (true) {
            $first === false || $second === false => false,
            $first === null || $second === null => null,
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $result  result_json of a batch
     * @return list<mixed> the problems of the checked layers
     */
    private static function layerProblems(array $result): array
    {
        $found = [];

        foreach (self::LAYERS as $layer) {
            foreach ((array) ($result['layers'][$layer]['problems'] ?? []) as $problem) {
                $found[] = $problem;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $fields  what is known of the problem
     * @return array{code: string, severity: string, shot_id: ?string, step_id: ?string, actor: ?string, event_ids: list<string>, binding_id: ?string, t_ms: int|float|null, frame: ?int, path: string, expected: mixed, actual: mixed, message: string} a problem in the format every check of the execution uses (CONTRACT §4, Moto3DExecutionCheck::problem()), severity error unless given, batch.render_failed when no code is known; the batch's own codes are batch.*, the codes of the checks are kept as they come
     */
    private static function problem(array $fields): array
    {
        return Moto3DExecutionCheck::problem($fields + ['code' => 'batch.render_failed']);
    }

    /** @return ?string the admin the work of the batch is done for: who approved it, else who started it; it names the queue lanes of its jobs and exports */
    private static function requesterOf(Video3DBatch $batch): ?string
    {
        $by = $batch->progress_json['approved']['by'] ?? $batch->created_by;

        return is_string($by) && $by !== '' ? $by : null;
    }

    /** @return string the name of a status on the screen */
    private static function statusName(string $status): string
    {
        return self::STATUS_TEXT[$status][1] ?? $status;
    }

    /** @return string a hash without its sha256: prefix */
    private static function bare(string $hash): string
    {
        return (string) preg_replace('/^sha256:/', '', $hash);
    }

    /**
     * @throws RuntimeException when the batch is not there
     */
    private function find(string $batchId): Video3DBatch
    {
        $batch = $this->batches->find($batchId);

        if (! $batch instanceof Video3DBatch) {
            throw new RuntimeException('Không tìm thấy '.self::LABEL.' này.');
        }

        return $batch;
    }

    /**
     * @throws RuntimeException when the batch is not of the project
     */
    private function owned(string $projectId, string $batchId): Video3DBatch
    {
        return (Str::isUuid($batchId) ? $this->batches->findForProject($projectId, $batchId) : null) ?? throw new RuntimeException('Không tìm thấy '.self::LABEL.' này trong dự án — tải lại trang.');
    }

    /**
     * @throws RuntimeException in Vietnamese while the module or its tables are not there
     */
    private function requireAvailable(): void
    {
        if (($off = $this->unavailable()) !== null) {
            throw new RuntimeException($off);
        }
    }
}
