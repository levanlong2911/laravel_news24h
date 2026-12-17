<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Enums\DesignImageStatus;
use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\DesignImageDirectRenderer;
use App\Services\Video\DesignImageStore;
use App\Services\Video\ImageRenderQueue;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedImageService;
use App\Services\Video\QueuedStageService;
use App\Video\Media\MediaModelRegistry;
use App\Video\ModelSheet\ModelSheetFacts;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\Moto\MotoContract;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Queue\VideoQueues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Model sheet Phase 3 theo luồng: thiết kế -> QA prompt -> render model sheet -> duyệt ảnh.
 *
 * Nội dung prompt: code lập chỉ mục và bản nháp từ bản thiết kế (ModelSheetFacts), Sonnet 5.5 viết toàn bộ final_prompt
 * (ModelSheetQaService); code lưu và hiện nguyên văn. Một lần bấm Render gửi MỘT request (variations 1) với đúng chuỗi
 * final_prompt, tạo MỘT ảnh master 3840x2160, lưới 2 hàng x 4 cột MS1-MS8; máy chủ cắt tám ô 960x1080 theo tọa độ cố
 * định. Người duyệt duyệt hoặc từ chối cả master; một ô sai là cả lượt chưa đạt.
 *
 * The set a project renders is read by ModelSheetSets from what ModelSheetSource opens it with; the master and its cells
 * are checked and cut by ModelSheetMasters; what a render sends is ModelSheetRenderSpec.
 */
final class ModelSheetService implements QueuedImageService, QueuedStageService
{
    public const MASTER_OPERATION = 'model_sheet_master';

    public const TASK = 'model_sheet';

    public const REVIEW_EXECUTION = 'model-sheet-master-review-v1';

    public const CODE_SUFFIX = '_model_sheet_master_v';

    public const PROMPT_APPROVAL_EXECUTION = 'model-sheet-master-prompt-approval-v1';

    /** @var string the step of RunPlanningStageJob that runs a queued QA run; stored in queued jobs, so it never changes */
    public const QA_STEP = 'qa';

    public const SOURCE_MOVED = 'Prompt trên trang không còn khớp bản thiết kế đã kiểm — tải lại trang.';

    public const QUEUED_SET_MOVED = 'Bộ model sheet đã đổi sau khi xếp hàng — không gửi render; bấm Render lại nếu cần.';

    private const NOT_A_MASTER = 'Ảnh này không phải master đã render của bộ model sheet hiện tại.';

    private const NOT_IN_SET = 'Ảnh này không thuộc bộ model sheet hiện tại.';

    /** the sets of this instance, read from its own source, so a design panel a page hands to panel() is the one every set read uses */
    private readonly ModelSheetSets $sets;

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly DesignImageStore $images,
        private readonly DesignImageDirectRenderer $renderer,
        private readonly MediaModelRegistry $registry,
        private readonly ModelSheetQaService $qa,
        private readonly DesignApprovalLock $approval,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoDesignImageRepositoryInterface $designImages,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly ModelSheetSource $source,
        private readonly ModelSheetMasters $masters,
        private readonly ModelSheetRenderSpec $renderSpec,
        AiPhaseRepositoryInterface $phases,
    ) {
        $this->sets = new ModelSheetSets($source, $stageStore, $stages, $phases, $projects);
    }

    public static function execution(?string $workflow = null): string
    {
        return (string) config(MotoContract::is($workflow) ? 'video.moto.model_sheet.master.execution' : 'video.superyacht.model_sheet.master.execution');
    }

    /**
     * Một lần bấm Render: một request, một master, đúng prompt của lượt QA đã đạt. Bấm trùng cùng mã lượt thì trả lượt đã
     * có, không mua thêm.
     *
     * @param  array{model: string, quality: string, attempt: string, qa_stage_id: string, prompt_sha256: string}  $choice
     * @param  ?array{id: string, name: string}  $requester  who sent the render; a queued render waits on that person's image queue
     * @return array{0: ?VideoDesignImage, 1: string} reason queued when a worker sends it later
     */
    public function render(string $projectId, string $creator, array $choice, ?array $requester = null): array
    {
        [$preview, $error] = $this->sets->previewSet($projectId);
        $queued = VideoQueues::enabled();
        $problem = match (true) {
            $preview === null => (string) $error,
            ! MotoContract::is($preview->input_json['workflow'] ?? null) => RetiredWorkflow::message((string) ($preview->input_json['workflow'] ?? '')),
            default => $this->renderProblem($preview, $choice) ?? ($queued && ($queue = VideoQueues::problem(ImageRenderQueue::jobSeconds())) !== null ? ImageRenderQueue::NOT_QUEUED.$queue : null),
        };

        if ($problem !== null) {
            return [null, $problem];
        }

        $create = function () use ($projectId, $creator, $choice): array {
            $this->projects->lockProject($projectId);
            [$set, $error] = $this->sets->activeSet($projectId, fn (VideoPlanningStage $set): ?string => $this->renderProblem($set, $choice));

            if ($set === null) {
                return [null, (string) $error];
            }

            try {
                [$spec, $source, $promptSha256] = $this->renderRequest($projectId, $set, $choice);
                $this->renderSpec->approvePrompt($projectId, $source, $promptSha256, $creator);
            } catch (RuntimeException|InvalidArgumentException $e) {
                return [null, $e->getMessage()];
            }

            [$image, $reason] = $this->images->createModelSheetMaster($projectId, $creator, $spec);

            return $image === null ? [null, 'Không tạo được ô ảnh ('.$reason.').'] : [$image, $reason];
        };

        if ($queued) {
            return app(ImageRenderQueue::class)->createQueued(
                'model_sheet',
                $create,
                static fn (VideoDesignImage $image, string $reason): ?array => $reason === 'already_exists' && $image->status !== DesignImageStatus::CANDIDATE->value ? [$image, 'already_exists'] : null,
                $requester,
            );
        }

        [$image, $reason] = $this->atomically($create);

        if ($image === null || $reason === 'already_exists') {
            return [$image, $reason];
        }

        return array_slice($this->send((string) $image->id, self::SOURCE_MOVED), 0, 2);
    }

    private function atomically(\Closure $create): array
    {
        DB::beginTransaction();

        try {
            $answer = $create();
            $answer[0] === null ? DB::rollBack() : DB::commit();

            return $answer;
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    private function renderRequest(string $projectId, VideoPlanningStage $set, array $choice): array
    {
        $snapshot = (array) $set->output_json;
        $workflow = (string) ($set->input_json['workflow'] ?? '');

        if (MotoContract::is($workflow)) {
            return [
                $this->renderSpec->spec($set, null, (string) ($snapshot['final_prompt'] ?? ''), $this->renderSpec->settings($choice, $workflow), $choice['attempt']),
                ['design_stage_id' => (string) $set->input_json['design_stage_id']],
                (string) $snapshot['prompt_sha256'],
            ];
        }

        $qa = $this->qa->current($projectId, $set);

        if ($qa === null || (string) $qa->id !== $choice['qa_stage_id'] || ! ModelSheetQaService::ready($qa)) {
            throw new RuntimeException('Chưa có lượt QA đạt kiểm cho đúng bộ model sheet này — bấm "QA & hoàn thiện prompt" rồi tải lại trang.');
        }

        if (! hash_equals((string) $qa->output_json['prompt_sha256'], $choice['prompt_sha256'])
            || ! hash_equals((string) $qa->output_json['prompt_sha256'], hash('sha256', (string) $qa->output_json['final_prompt']))) {
            throw new RuntimeException('Prompt trên trang không còn khớp lượt QA đã lưu — tải lại trang.');
        }

        return [
            $this->renderSpec->spec($set, (string) $qa->id, (string) $qa->output_json['final_prompt'], $this->renderSpec->settings($choice, $workflow), $choice['attempt']),
            ['qa_stage_id' => (string) $qa->id],
            (string) $qa->output_json['prompt_sha256'],
        ];
    }

    private function renderProblem(VideoPlanningStage $set, array $choice): ?string
    {
        $snapshot = (array) $set->output_json;

        if (($error = $this->sets->compatibilityError($snapshot)) !== null) {
            return $error.' Không gửi request.';
        }

        if (($blocking = $this->sets->blockingNow($set)) !== []) {
            return implode(' ', $blocking);
        }

        $workflow = (string) ($set->input_json['workflow'] ?? '');

        if (! MotoContract::is($workflow)) {
            return null;
        }

        if ($choice['qa_stage_id'] !== (string) $set->input_json['design_stage_id']
            || ! hash_equals((string) $snapshot['prompt_sha256'], $choice['prompt_sha256'])
            || ! hash_equals((string) $snapshot['prompt_sha256'], hash('sha256', (string) ($snapshot['final_prompt'] ?? '')))) {
            return self::SOURCE_MOVED;
        }

        try {
            $this->renderSpec->settings($choice, $workflow);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function pinnedSet(string $projectId, array $spec): array
    {
        [$set, $error] = $this->sets->existingSet($projectId, true);

        if ($set === null) {
            return [null, $error];
        }

        return self::pinsMatch($spec, $set) ? [$set, null] : [null, null];
    }

    private static function pinsMatch(array $spec, VideoPlanningStage $set): bool
    {
        $pins = [
            'project_id' => (string) $set->project_id,
            'model_sheet_set_id' => (string) $set->id,
            'design_stage_id' => (string) ($set->input_json['design_stage_id'] ?? ''),
            'design_canonical_hash' => (string) ($set->input_json['design_canonical_hash'] ?? ''),
        ];

        foreach ($pins as $key => $value) {
            if ((string) ($spec[$key] ?? '') !== $value) {
                return false;
            }
        }

        $snapshot = (array) $set->output_json;

        return ($spec['layout_sha256'] ?? null) === ($snapshot['layout_sha256'] ?? null)
            && ($spec['layout_guide'] ?? null) === (($snapshot['layout_guide'] ?? false) === true)
            && ($spec['guide_sha256'] ?? null) === ($snapshot['guide_sha256'] ?? null)
            && self::promptMatches($spec, (string) ($snapshot['prompt_sha256'] ?? ''));
    }

    private function renderAsRequested(VideoDesignImage $image, VideoPlanningStage $set): bool
    {
        $spec = (array) $image->prompt_spec_json;
        $workflow = (string) ($set->input_json['workflow'] ?? '');

        if (! $this->images->modelSheetIdentityMatches($image)
            || ($spec['operation'] ?? null) !== self::MASTER_OPERATION
            || ($spec['task'] ?? null) !== self::TASK
            || ($spec['execution'] ?? null) !== self::execution($workflow)) {
            return false;
        }

        try {
            $settings = $this->renderSpec->settings(['model' => (string) ($spec['model'] ?? ''), 'quality' => (string) ($spec['quality'] ?? '')], $workflow);
        } catch (RuntimeException) {
            return false;
        }

        return ($spec['provider'] ?? null) === $settings['entry']['provider']
            && ($spec['model'] ?? null) === $settings['entry']['model']
            && ($spec['size'] ?? null) === $settings['size']->value
            && ($spec['quality'] ?? null) === $settings['quality']->value
            && ($spec['variations'] ?? null) === $settings['variations']->value;
    }

    private static function promptMatches(array $spec, string $expectedHash): bool
    {
        $prompt = $spec['prompt'] ?? null;
        $storedHash = $spec['prompt_sha256'] ?? null;

        return $expectedHash !== '' && is_string($prompt) && $prompt !== '' && is_string($storedHash)
            && hash_equals($expectedHash, $storedHash)
            && hash_equals($expectedHash, hash('sha256', $prompt));
    }

    private function queuedSet(VideoDesignImage $image, string $moved = self::QUEUED_SET_MOVED): array
    {
        [$set, $error] = $this->pinnedSet((string) $image->project_id, (array) $image->prompt_spec_json);

        return match (true) {
            $set === null => [null, $error ?? $moved],
            ! $this->renderAsRequested($image, $set) => [null, $moved],
            ($error = $this->sets->compatibilityError((array) $set->output_json)) !== null => [null, $error.' Không gửi render.'],
            ($blocking = $this->sets->blockingNow($set)) !== [] => [null, implode(' ', $blocking).' Không gửi render.'],
            default => [$set, null],
        };
    }

    /** @return ?string why a queued master may no longer be sent: its set is no longer the one the project renders, or the prompt it waits with no longer passes the checks of today */
    public function checkQueued(VideoDesignImage $image): ?string
    {
        return $this->queuedSet($image)[1];
    }

    /** @return array{0: ?VideoDesignImage, 1: string, 2: ?array<string, mixed>} the master rendered and cut into its eight cells */
    public function sendQueued(VideoDesignImage $image): array
    {
        return $this->send((string) $image->id, self::QUEUED_SET_MOVED, $image);
    }

    /** @return array{0: ?VideoDesignImage, 1: string, 2: ?array<string, mixed>} the master rendered and cut into its eight cells, with what the provider answered when it refused the call */
    private function send(string $imageId, string $moved, ?VideoDesignImage $queued = null): array
    {
        $set = null;
        $refused = null;
        $check = function (VideoDesignImage $claimed) use ($moved, &$set, &$refused): ?string {
            [$set, $refused] = $this->queuedSet($claimed, $moved);

            return $refused;
        };
        [$image, $reason, $refusal] = $queued === null ? $this->renderer->renderNow($imageId, null, $check) : $this->renderer->renderQueued($queued, $check);

        if ($refused !== null) {
            return [null, $refused, null];
        }

        if ($reason !== 'rendered' || $image === null) {
            return [$image, $reason, $refusal];
        }

        [$processed, $message] = $this->masters->processArtifact($set, $image, $this->masters->fileOf($image));

        return [$image, $processed ? 'rendered' : 'processing_failed|'.$message, null];
    }

    /**
     * Bấm "QA & hoàn thiện prompt": một lượt Sonnet cho bộ model sheet hiện hành. Kết quả đạt thì dùng lại; `$retry` chỉ
     * chạy lại khi lượt đã lưu chưa đạt kiểm.
     *
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    public function qa(string $projectId, bool $retry, string $operationId, ?array $requester = null): array
    {
        try {
            $set = $this->sets->qaSet($projectId);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        return $this->qa->run($projectId, $set, $retry, $operationId, $requester);
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued QA run became when a worker took it; it runs only for the set the project would send now */
    public function execute(string $stageId, string $token): array
    {
        $projectId = $this->stages->findProjectIdOfStage($stageId);

        if ($projectId === null) {
            return [null, 'Lượt QA model sheet không còn — bỏ qua.'];
        }

        return $this->qa->execute($stageId, $token, fn (): VideoPlanningStage => $this->sets->qaSet($projectId));
    }

    /**
     * Xử lý lại từ master đã lưu (kiểm file, cắt tám ô). Không gọi model.
     *
     * @return array{0: bool, 1: string}
     */
    public function process(string $projectId, string $imageId): array
    {
        [$set, $error] = $this->sets->existingSet($projectId);

        if ($set === null) {
            return [false, $error ?? self::NOT_A_MASTER];
        }

        $image = $this->masters->masterOf($projectId, (string) $set->id, $imageId);

        if ($image === null || ! in_array($image->status, [DesignImageStatus::RENDERED->value, DesignImageStatus::APPROVED->value], true)) {
            return [false, self::NOT_A_MASTER];
        }

        return $this->masters->processArtifact($set, $image, $this->masters->fileOf($image));
    }

    /**
     * Duyệt CẢ master trong một quyết định: duyệt ảnh, ghi lần duyệt bộ model sheet (ID/hash thiết kế, hash master). Đây
     * chưa phải DESIGN LOCK.
     *
     * @return array{0: bool, 1: string}
     */
    public function approve(string $projectId, string $artifactId, ?string $adminId): array
    {
        [$set, $error] = $this->sets->existingSet($projectId);

        if ($set === null) {
            return [false, $error ?? self::NOT_IN_SET];
        }

        $artifact = $this->artifacts->findOwnedArtifact($projectId, $artifactId);
        $image = $artifact?->design_image_id === null ? null : $this->masters->masterOf($projectId, (string) $set->id, (string) $artifact->design_image_id);

        if ($artifact === null || $image === null) {
            return [false, self::NOT_IN_SET];
        }

        if (($problem = $this->masters->blockingProblem($image, $artifact, true)) !== null) {
            return [false, $problem];
        }

        $crops = $this->images->modelSheetCrops($projectId, $artifact);
        $input = $this->reviewInput($set, $image, $artifact);

        try {
            DB::transaction(function () use ($projectId, $artifactId, $adminId, $input, $crops, $set): void {
                $this->assertApprovable($projectId, $set);

                [$done, $reason] = $this->images->approve($projectId, $artifactId, $adminId, null, DesignImageStore::MODEL_SHEET_MASTER_TYPE);

                if (! $done) {
                    throw new RuntimeException('Không duyệt được ảnh ('.$reason.').');
                }

                [$stage, $token, $reason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::MODEL_SHEET_REVIEW, $input, true);

                if ($token === null) {
                    throw new RuntimeException('Không ghi được lượt duyệt model sheet ('.$reason.').');
                }

                $saved = $this->stageStore->finishSucceeded((string) $stage->id, $token, '', [
                    'approved_by' => $adminId,
                    'approved_at' => now()->toIso8601String(),
                    'crops' => array_map(static fn (array $crop): array => [
                        'view_id' => $crop['view_id'],
                        'artifact_id' => $crop['id'],
                        'sha256' => $crop['sha256'],
                        'x' => $crop['x'],
                        'y' => $crop['y'],
                        'width' => $crop['width'],
                        'height' => $crop['height'],
                    ], $crops),
                ]);

                if (! $saved) {
                    throw new RuntimeException('Lượt duyệt model sheet bị giành mất khi lưu — tải lại trang.');
                }
            });
        } catch (RuntimeException $e) {
            return [false, $e->getMessage()];
        }

        return [true, 'approved'];
    }

    /**
     * Under the project lock a new Design or DNA run takes before its claim: either that run is seen here and refuses this
     * approval, or this approval is seen by its guard and refuses that run.
     */
    private function assertApprovable(string $projectId, VideoPlanningStage $set): void
    {
        $this->projects->lockProject($projectId);

        $active = $this->approval->activeRun($projectId);

        if ($active !== null) {
            throw new RuntimeException('Đang có lượt '.($active->stage === PlanningStageName::DESIGN_DNA->value ? 'DNA' : 'thiết kế').' chờ hoặc chạy — đợi lượt đó xong hoặc huỷ nó rồi mới duyệt model sheet.');
        }

        $design = $this->approval->currentDesign($projectId);

        if ($design === null || (string) $design->id !== (string) ($set->input_json['design_stage_id'] ?? '')) {
            throw new RuntimeException('Bản thiết kế nguồn đã đổi so với bộ model sheet này — tải lại trang.');
        }

        $workflow = $this->source->workflowOf($projectId);
        $problem = $this->approval->sourceProblem($projectId, $design, $workflow);

        if ($problem !== null) {
            throw new RuntimeException($problem.' Chưa duyệt model sheet — tải lại trang.');
        }

        if (self::designHash($design, $workflow) !== ($set->input_json['design_canonical_hash'] ?? null)) {
            throw new RuntimeException('Bản thiết kế không còn khớp hash mà bộ model sheet này đã ghim — tải lại trang.');
        }
    }

    /**
     * Từ chối cả master; lần thử sau tạo master mới, giữ lịch sử cũ.
     *
     * @return array{0: bool, 1: string}
     */
    public function reject(string $projectId, string $imageId): array
    {
        [$set, $error] = $this->sets->existingSet($projectId);

        if ($set === null) {
            return [false, $error ?? self::NOT_IN_SET];
        }

        return $this->images->rejectModelSheetMaster($projectId, $imageId, (string) $set->id);
    }

    /**
     * Bộ model sheet đã duyệt của thiết kế hiện hành — nguồn đã duyệt cho các bước tiếp theo. Chỉ đọc: không mở bộ mới.
     * Tìm ở mọi execution được hỗ trợ (bộ duyệt trước khi đổi bộ biên dịch vẫn hợp lệ), kiểm lại thiết kế nguồn, file
     * master/ô theo sha256 và bản duyệt.
     *
     * `$deep` đọc lại file và so sha256 (kiểm tra nguồn); panel chỉ kiểm file còn tồn tại.
     *
     * @return array{set_id: string, review_stage_id: string, design_stage_id: string, master_image_id: string, master_artifact_id: string, master_artifact_sha256: string}
     */
    public function approvedSheet(string $projectId, bool $deep = true): array
    {
        if (! ModelSheetReads::running()) {
            return $this->readApprovedSheet($projectId, $deep);
        }

        if (! $deep && ModelSheetReads::has('sheet', $projectId, 1)) {
            return ModelSheetReads::get('sheet', $projectId, 1);
        }

        return ModelSheetReads::remember('sheet', $projectId, fn (): array => $this->readApprovedSheet($projectId, $deep), (int) $deep);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $read  a chain of source checks that writes nothing
     * @return T what the chain returns; while it runs every instance reuses the design panel, approved design, sheet and successful sourceOnce() checks. Nothing is kept once it ends, also when it throws. A chain is one run of reads: what is decided after a write or under a lock taken later is read in a chain of its own
     */
    public static function readOnce(\Closure $read): mixed
    {
        return ModelSheetReads::once($read);
    }

    /**
     * Reuses a successful source check only inside readOnce() (ModelSheetReads::sourceOnce()); failures are never kept.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public static function sourceOnce(string $kind, string $projectId, \Closure $read): mixed
    {
        return ModelSheetReads::sourceOnce($kind, $projectId, $read);
    }

    /**
     * The reads one kind of caller shares inside readOnce(), by reference (ModelSheetReads::readBag()).
     *
     * @return array<string, mixed>
     */
    public static function &readBag(string $kind): array
    {
        $bag = &ModelSheetReads::readBag($kind);

        return $bag;
    }

    /** @return array{set_id: string, review_stage_id: string, design_stage_id: string, master_image_id: string, master_artifact_id: string, master_artifact_sha256: string} */
    private function readApprovedSheet(string $projectId, bool $deep): array
    {
        [$stage, $canonicalHash] = $this->approvedSource($projectId);
        $supported = [...array_map('strval', (array) config('video.superyacht.model_sheet.master.supported_executions')), self::execution(MotoContract::WORKFLOW)];
        $images = $this->designImages->findApprovedModelSheetMasters($projectId, (string) $stage->id);
        $problem = null;

        foreach ($images as $image) {
            $spec = (array) $image->prompt_spec_json;
            $set = $this->stages->findSucceededStageOfKindWithSnapshot($projectId, $spec['model_sheet_set_id'] ?? null, PlanningStageName::MODEL_SHEET);
            $artifact = $image->selected_artifact_id === null ? null : $this->artifacts->findOwnedArtifact($projectId, $image->selected_artifact_id);

            if ($set === null || $artifact === null || ! in_array((string) ($set->input_json['execution'] ?? ''), $supported, true)
                || ($set->input_json['design_stage_id'] ?? null) !== (string) $stage->id || ($spec['design_canonical_hash'] ?? null) !== $canonicalHash) {
                continue;
            }

            if (($problem = $this->masters->blockingProblem($image, $artifact, $deep)) !== null) {
                continue;
            }

            $review = $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET_REVIEW, $this->reviewInput($set, $image, $artifact));

            if ($review === null) {
                $problem = 'không tìm thấy lượt duyệt khớp master hiện hành';

                continue;
            }

            return [
                'set_id' => (string) $set->id,
                'review_stage_id' => (string) $review->id,
                'design_stage_id' => (string) $stage->id,
                'master_image_id' => (string) $image->id,
                'master_artifact_id' => (string) $artifact->id,
                'master_artifact_sha256' => (string) $artifact->sha256,
            ];
        }

        throw new RuntimeException($problem === null
            ? 'Model sheet của bản thiết kế hiện hành chưa được duyệt — duyệt model sheet trước.'
            : 'Model sheet đã duyệt không còn hợp lệ: '.$problem);
    }

    /**
     * Bản thiết kế nguồn của model sheet đã duyệt: bản hiện hành (khớp cấu hình chạy mới) nếu có; không thì lượt thiết kế
     * thành công MỚI NHẤT của dự án với kết quả kiểm đã lưu đạt PASS. Đổi prompt/hợp đồng phase-3 cho lượt thiết kế mới
     * không làm master, QA, canonical đã duyệt của bản cũ hết hiệu lực; chỉ một lượt thiết kế mới thành công mới thay nguồn.
     *
     * Trong một chuỗi readOnce() bản nguồn của một dự án chỉ đọc một lần; ngoài chuỗi thì lần gọi nào cũng đọc lại.
     *
     * @return array{0: VideoPlanningStage, 1: string}
     */
    public function approvedSource(string $projectId): array
    {
        // A read that throws stores nothing, so the next call of the chain reads again.
        return ModelSheetReads::remember('source', $projectId, fn (): array => $this->source->readApprovedSource($projectId));
    }

    /**
     * @param  ?array<string, mixed>  $designPanel
     * @return array<string, mixed>
     */
    public function panelFromContext(AnchorReadContext $context, string $creator, ?array $designPanel): array
    {
        return $this->panel($context->projectId(), $creator, $designPanel);
    }

    /**
     * @param  ?array<string, mixed>  $designPanel  the design panel this page already built, so it is not built again
     * @return array<string, mixed>
     */
    public function panel(string $projectId, string $creator = '', ?array $designPanel = null): array
    {
        if ($designPanel !== null) {
            $this->source->keepDesignPanel($projectId, $designPanel);
        }

        $design = $this->source->designPanel($projectId);
        [$active, $sourceError] = $this->sets->previewSet($projectId);
        $set = $active ?? $this->sets->currentSet($projectId);
        $moto = MotoContract::is($this->source->workflowOf($projectId));
        $config = (array) config($moto ? 'video.moto.model_sheet.master' : 'video.superyacht.model_sheet.master');

        $base = [
            'design_name' => $design['name'],
            'design_stage_id' => $design['stage_id'],
            'design_warnings' => count($design['check']['warnings'] ?? []),
            'source_error' => $sourceError,
            'models' => array_map(static fn (array $entry): array => [
                'value' => (string) $entry['model'],
                'label' => (string) $entry['label'],
                'default' => $entry['default'] === true,
            ], $this->registry->forTask(self::TASK)),
            'size' => (string) $config['size'],
            'variations' => (int) $config['variations'],
            'next_image_code' => trim($creator) === '' ? '' : $this->images->nextImageCode($projectId, $creator, self::CODE_SUFFIX),
            'set' => null,
            'master' => null,
            'masters' => [],
            'approved' => null,
            'complete' => false,
            'reviewed' => false,
            'qa' => null,
            'sheet' => null,
            'design_note' => null,
        ];

        try {
            $base['sheet'] = $this->approvedSheet($projectId, false);
        } catch (RuntimeException) {
        }

        if ($set === null) {
            return $base;
        }

        $snapshot = (array) $set->output_json;
        $preview = ! $set->exists;
        $images = $preview ? collect() : $this->designImages->findModelSheetMastersOfSet($projectId, (string) $set->id)->keyBy(static fn (VideoDesignImage $image): string => (string) $image->id);
        $cells = $this->images->modelSheetMastersFor($projectId, $images);
        $masters = array_map(fn (array $cell): array => $cell + [
            'problems' => $this->masters->cellProblems($cell, $images->get((string) $cell['id'])),
            'task' => $images->has((string) $cell['id']) ? ImageRenderQueue::taskOf($images->get((string) $cell['id'])) : null,
        ], $cells);
        $blocking = $this->sets->blockingNow($set);
        $approvedCell = array_values(array_filter($masters, static fn (array $cell): bool => $cell['status'] === DesignImageStatus::APPROVED->value))[0] ?? null;
        $approved = null;
        $reviewed = false;

        if ($approvedCell !== null && $approvedCell['selected_artifact_id'] !== null) {
            $image = $this->masters->masterOf($projectId, (string) $set->id, (string) $approvedCell['id']);
            $artifact = $this->artifacts->findOwnedArtifact($projectId, $approvedCell['selected_artifact_id']);

            if ($image !== null && $artifact !== null) {
                $approved = [
                    'id' => (string) $image->id,
                    'artifact_id' => (string) $artifact->id,
                    'artifact_sha256' => (string) $artifact->sha256,
                    'problem' => $this->masters->blockingProblem($image, $artifact),
                ];
                $reviewed = $approved['problem'] === null
                    && $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::MODEL_SHEET_REVIEW, $this->reviewInput($set, $image, $artifact)) !== null;
            }
        }

        return [
            'set' => [
                'id' => $preview ? null : (string) $set->id,
                'preview' => $preview,
                'active' => $active !== null,
                'design_stage_id' => (string) ($set->input_json['design_stage_id'] ?? ''),
                'phase_revision' => (int) ($set->input_json['qa_phase_revision'] ?? $set->input_json['design_phase_revision'] ?? $set->input_json['phase_revision'] ?? 0),
                'prompt_source' => $moto ? 'design' : 'qa',
                'current_design' => ($set->input_json['design_stage_id'] ?? null) === $design['stage_id'],
                'compatible_error' => $this->sets->compatibilityError($snapshot),
                'blocking' => $blocking,
            ],
            'master' => [
                'draft' => $moto ? '' : ModelSheetFacts::preview((array) ($snapshot['facts'] ?? [])),
                'attempt' => (string) Str::uuid(),
                'layout_guide' => ($snapshot['layout_guide'] ?? false) === true,
                'views' => array_values((array) $snapshot['views']),
            ],
            'qa' => $active === null ? null : ($moto ? self::designPromptState($active, $blocking) : $this->qaState($projectId, $active)),
            'masters' => $masters,
            'approved' => $approved,
            'complete' => $approved !== null && $approved['problem'] === null,
            'reviewed' => $reviewed,
        ] + $base;
    }

    /**
     * @param  list<string>  $blocking  what stops a render of the set now
     * @return array<string, mixed> the prompt state of an open moto set in the shape of qaState(): the prompt the set wrote from its design, sent verbatim; the render form carries the design stage id
     */
    private static function designPromptState(VideoPlanningStage $set, array $blocking): array
    {
        $snapshot = (array) $set->output_json;

        return [
            'stage_id' => (string) ($set->input_json['design_stage_id'] ?? ''),
            'status' => VideoPlanningStageStatus::SUCCEEDED->value,
            'ready' => $blocking === [],
            'error' => null,
            'stream' => null,
            'task' => null,
            'operation_id' => null,
            'prompt' => (string) ($snapshot['final_prompt'] ?? ''),
            'prompt_sha256' => (string) ($snapshot['prompt_sha256'] ?? ''),
            'errors' => [],
            'repairs' => [],
            'findings' => [],
            'cost_usd' => null,
            'tokens' => null,
            'model' => '',
            'can_run' => false,
            'retry' => false,
            'estimate' => '',
        ];
    }

    /**
     * Trạng thái QA của bộ đang mở cho panel: final_prompt, repairs, findings nguyên văn, lỗi kỹ thuật, chi phí.
     *
     * @return array<string, mixed>
     */
    private function qaState(string $projectId, VideoPlanningStage $set): array
    {
        $snapshot = (array) $set->output_json;
        $stage = $this->qa->current($projectId, $set);
        $output = (array) ($stage?->output_json ?? []);
        $status = $stage?->status;
        $running = $status === VideoPlanningStageStatus::RUNNING->value && $stage->lease_expires_at?->isFuture();
        $pending = $status === VideoPlanningStageStatus::PENDING->value;
        $ready = ModelSheetQaService::ready($stage);
        $config = (array) config('video.superyacht.model_sheet.qa');

        return [
            'stage_id' => $stage === null ? null : (string) $stage->id,
            'status' => $stage === null ? 'none' : ($running ? 'running' : (string) $status),
            'ready' => $ready,
            'error' => $status === VideoPlanningStageStatus::FAILED->value ? (string) $stage->error_message : null,
            'stream' => PlanningStageStore::streamOf($stage),
            'task' => $stage === null ? null : PlanningStageStore::taskOf($stage),
            'operation_id' => (string) Str::uuid(),
            'prompt' => $ready ? (string) $output['final_prompt'] : null,
            'prompt_sha256' => $ready ? (string) $output['prompt_sha256'] : null,
            'errors' => array_values(array_map('strval', (array) ($output['errors'] ?? []))),
            'repairs' => array_values(array_map('strval', (array) ($output['repairs'] ?? []))),
            'findings' => array_values(array_map('strval', (array) ($output['findings'] ?? []))),
            'cost_usd' => $stage === null ? null : (float) $stage->cost_usd,
            'tokens' => $stage === null ? null : ['in' => (int) $stage->tokens_in, 'out' => (int) $stage->tokens_out],
            'model' => (string) $config['model'],
            'can_run' => ! $running && ! $pending && ($snapshot['blocking'] ?? []) === [] && $this->sets->compatibilityError($snapshot) === null && ! $ready,
            'retry' => $stage !== null && $status === VideoPlanningStageStatus::SUCCEEDED->value && ! $ready,
            'estimate' => '≈ $'.number_format(((float) $config['pricing']['input_usd_per_mtok'] * (int) $config['estimate_tokens']['input'] + (float) $config['pricing']['output_usd_per_mtok'] * (int) $config['estimate_tokens']['output']) / 1000000, 2)
                .', tối đa ≈ $'.number_format(((float) $config['pricing']['input_usd_per_mtok'] * (int) $config['estimate_tokens']['input'] + (float) $config['pricing']['output_usd_per_mtok'] * (int) $config['max_tokens']) / 1000000, 2),
        ];
    }

    /**
     * Đầu vào của lần duyệt bộ: ID/hash thiết kế và hash master. Thiết kế đổi thì lần duyệt cũ không còn là đầu vào hợp lệ.
     *
     * @return array<string, mixed>
     */
    public static function reviewInput(VideoPlanningStage $set, VideoDesignImage $image, VideoArtifact $artifact): array
    {
        return [
            'execution' => self::REVIEW_EXECUTION,
            'model_sheet_set_id' => (string) $set->id,
            'design_stage_id' => (string) ($set->input_json['design_stage_id'] ?? ''),
            'design_canonical_hash' => (string) ($set->input_json['design_canonical_hash'] ?? ''),
            'master_image_id' => (string) $image->id,
            'master_artifact_id' => (string) $artifact->id,
            'master_artifact_sha256' => (string) $artifact->sha256,
        ];
    }

    /** @return mixed the hash that identifies a design stage: the canonical hash of a yacht design, the design hash of a moto design */
    public static function designHash(VideoPlanningStage $stage, string $workflow): mixed
    {
        return MotoContract::is($workflow)
            ? ($stage->output_json['check']['design_hash'] ?? null)
            : ($stage->output_json['design']['data']['canonical']['hash'] ?? null);
    }

    /**
     * Góc theo thứ tự trong config (MS1..MS8), kèm vị trí ô. Nhãn MS8 lấy từ bản thiết kế nếu thiết kế tự khai mục tiêu
     * chi tiết.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $design
     * @return list<array{id: string, view: string, row: int, column: int, x: int, y: int, width: int, height: int}>
     */
    public static function views(array $config, ModelSheetMaster $master, array $design = []): array
    {
        $cells = [];

        foreach ($master->cells() as $cell) {
            $cells[$cell['id']] = $cell;
        }

        $views = [];

        foreach (array_values((array) $config['views']) as $view) {
            $cell = $cells[(string) $view['id']] ?? throw new RuntimeException("Góc {$view['id']} không có ô trong bố cục master.");
            $views[] = ['id' => (string) $view['id'], 'view' => self::designLabel($design, (string) $view['id']) ?? (string) $view['view']] + array_intersect_key($cell, array_flip(['row', 'column', 'x', 'y', 'width', 'height']));
        }

        if (count($views) !== count($cells)) {
            throw new RuntimeException('Bố cục master có ô không thuộc danh sách góc model sheet.');
        }

        return $views;
    }

    /**
     * Nhãn góc mà bản thiết kế tự khai (canonical.model_sheet.views), ví dụ mục tiêu MS8.
     *
     * @param  array<string, mixed>  $design
     */
    private static function designLabel(array $design, string $id): ?string
    {
        foreach ((array) (ModelSheetSource::at($design, 'data.canonical.model_sheet.views') ?? []) as $view) {
            if (is_array($view) && ($view['id'] ?? null) === $id && is_string($view['view'] ?? null) && trim($view['view']) !== '') {
                return $id === 'MS8' ? trim($view['view']) : null;
            }
        }

        return null;
    }
}
