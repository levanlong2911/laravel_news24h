<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\DesignRevisionRuns;
use App\Services\Video\ModelSheet\ModelSheetQaService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\StageQueue;
use App\Video\Llm\JsonAnswer;
use App\Video\Llm\LlmClient;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoDesign;
use App\Video\YachtDesign\DesignProse;
use App\Video\YachtDesign\DesignRunPolicy;
use App\Video\YachtDesign\DesignWorkflow;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 3 (design) of a project, the same way Phase 1 and Phase 2 run:
 * - run(): StageQueue takes the run; the steps it calls are the named methods of a DesignSubmission made for that run.
 * - execute(): a worker runs a queued run (RunPlanningStageJob, step 'design'); DesignQueuedRun prepares it again.
 * - refusal() / decision(): what the stored design allows, read through DesignDecision.
 * - panel() / reset(): what the anchor page shows and the reset of a stuck or queued run.
 * The run is prepared by DesignInputBuilder and the answer read by DesignAnswer; the hand revision of a design reads
 * the same through DesignRevisionRuns.
 */
final class DesignService implements DesignRevisionRuns, QueuedStageService
{
    public const EXECUTION = 'db-phase-3-v2';

    public const PHASE_CODE = 'phase-3';

    public const ACTION = 'spec.design';

    /** @var string the key of a stored design output that holds what its assembly found and the answer of the model as it was received, with its hash; the record every later step reads is the joined one */
    public const ASSEMBLY_KEY = 'assembly';

    /** @var string the step of RunPlanningStageJob; stored in queued jobs, so it never changes */
    public const STEP = 'design';

    private const LABEL = 'thiết kế';

    private const LOG = 'yacht design';

    private const NOT_CALLED = 'Chưa gọi model thiết kế: ';

    public function __construct(
        private readonly StageQueue $stageQueue,
        private readonly PlanningStageStore $stageStore,
        private readonly DesignInputBuilder $inputs,
        private readonly DesignAnswer $answers,
        private readonly DesignDecision $decisions,
        private readonly LlmClient $writer,
        private readonly DesignApprovalLock $approval,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly DesignDnaService $dna,
    ) {}

    /**
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued when a worker runs it later
     */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null): array
    {
        $submission = new DesignSubmission($projectId, $regenerate, $this, $this->inputs, $this->answers, $this->dna);

        return $this->stageQueue->submit(
            step: self::STEP,
            projectId: $projectId,
            name: PlanningStageName::YACHT_DESIGN,
            prepare: $submission->prepare(...),
            force: $submission->shouldReplaceStoredRun(...),
            operationId: $operationId,
            requester: $requester,
            perform: $this->perform(),
            label: self::LABEL,
            log: self::LOG,
            refusal: $submission->answerRefusedClaim(...),
            notCalled: self::NOT_CALLED,
            guard: $submission->guardClaim(...),
        );
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = $this->stages->findProjectIdOfStage($stageId);

        if ($projectId === null) {
            return [null, 'Lượt thiết kế không còn — bỏ qua.'];
        }

        $queued = new DesignQueuedRun($projectId, $this->inputs, $this->approval);

        return $this->stageQueue->execute(
            stageId: $stageId,
            token: $token,
            prepare: $queued->prepare(...),
            perform: $this->perform(),
            label: self::LABEL,
            log: self::LOG,
            notCalled: self::NOT_CALLED,
        );
    }

    /**
     * @param  array{input: array<string, mixed>, payload: string}  $run  the prepared run
     * @param  bool  $regenerate  the person chose the paid action that replaces a kept design
     * @return ?string why this run may not start; null leaves it to the claim, which serves a valid design of the same input as it is
     */
    public function refusal(string $projectId, array $run, bool $regenerate): ?string
    {
        $decision = $this->decision($projectId, $run);

        return match (true) {
            $decision['status'] === DesignRunPolicy::LOCKED => DesignApprovalLock::MESSAGE,
            $decision['create'], $decision['status'] === DesignRunPolicy::CURRENT => null,
            $decision['regenerate'] => $regenerate ? null : 'Bản thiết kế đang có vẫn được giữ — bấm "Thiết kế lại (tính phí)" nếu muốn tạo bản mới.',
            default => 'Bản thiết kế đang có vẫn dùng được; thay đổi cấu hình chỉ áp dụng cho lượt sau.',
        };
    }

    /** @param array<string, mixed> $run */
    public function mayReplace(VideoPlanningStage $served, array $run, bool $regenerate): bool
    {
        return $regenerate && $this->answers->replaceable($served, $run);
    }

    /**
     * What the stored design and the prepared run allow, from the rows as they are now: no model call and no write.
     *
     * @param  ?array{input: array<string, mixed>, payload: string}  $run
     * @return array{design: ?VideoPlanningStage, locked: bool, exact: bool, integrity_error: ?string, changes: array{design: list<string>, next_sheet: list<string>, next_run: list<string>, payload_unread: bool}, history_unverified: bool, evaluated: ?array{0: ?object, 1: array<string, mixed>}, create: bool, regenerate: bool, status: string}
     */
    public function decision(string $projectId, ?array $run): array
    {
        return $this->decisions->of($projectId, $run);
    }

    /**
     * @param  array<string, mixed>  $input  the input of the prepared run
     * @return bool the design was written from this input: a run of the model by its own input hash, a hand revision by the input of the run it revises
     */
    public function sameInput(VideoPlanningStage $design, array $input): bool
    {
        return $this->decisions->sameInput($design, $input);
    }

    /**
     * @return array<string, mixed> the run a design of the project is prepared with now, from its current DNA, Phase 1 and pinned release; nothing is written and no model is called
     *
     * @throws RuntimeException when the project or its sources cannot give a run
     */
    public function runFor(string $projectId): array
    {
        return $this->inputs->build($this->inputs->project($projectId));
    }

    /**
     * @param  array<string, mixed>  $run  a run of runFor()
     * @param  ?array<string, mixed>  $manifest  the bundle the answer was written against
     * @return array{0: ?object, 1: array<string, mixed>} the answer read and checked by the workflow of its manifest, as a run of the model is
     */
    public function evaluateAnswer(string $raw, array $run, ?array $manifest): array
    {
        return $this->answers->evaluate($raw, $run, $manifest);
    }

    /**
     * @param  array<string, mixed>  $run  a run of runFor()
     * @param  string  $raw  a design record: the whole record as it is stored, such as one revised by hand — never the answer of a model, so nothing is joined here
     * @param  ?VideoPlanningStage  $source  the design the record was made from; what its assembly found, with the answer its model gave, is kept with the new record as its origin
     * @return array<string, mixed> the output a succeeded design run stores for this record
     */
    public function outputFor(array $run, string $raw, ?VideoPlanningStage $source = null): array
    {
        return $this->answers->outputFor($run, $raw, $source);
    }

    /**
     * @param  ?array<string, mixed>  $dnaPanel  the DNA panel this page already built, so it is not built again
     * @return array<string, mixed>
     */
    /**
     * @param  ?array<string, mixed>  $dnaPanel
     * @return array<string, mixed>
     */
    public function panelFromContext(AnchorReadContext $context, ?array $dnaPanel): array
    {
        return $this->panel($context->projectId(), $dnaPanel);
    }

    public function panel(string $projectId, ?array $dnaPanel = null): array
    {
        $project = $this->projects->getById($projectId);
        $run = null;
        $runError = null;

        try {
            if ($project === null) {
                throw new RuntimeException('Không tìm thấy dự án.');
            }

            $run = $this->inputs->build($project, $dnaPanel);
        } catch (\Throwable $e) {
            $runError = $e->getMessage();
        }

        [$latest] = $this->stageStore->latestStageForProject($projectId, PlanningStageName::YACHT_DESIGN, $run['input'] ?? [], skipOrphans: true);
        $workflow = DesignInputBuilder::workflowOf($project);
        $decision = $this->decisions->forWorkflow($projectId, $run, $workflow, true);
        $empty = ['stage_id' => null, 'analysed' => false, 'status' => null, 'running' => false, 'pending' => false, 'stuck' => false, 'error' => null, 'task' => null,
            'current' => false, 'dna_stale' => false, 'check' => null, 'name' => null, 'loa' => null, 'yacht_anchor' => null, 'prose' => null, 'json_error' => null];
        $base = [
            'moto' => MotoContract::is($workflow),
            'can_run' => $decision['create'],
            'can_regenerate' => $decision['regenerate'],
            'locked' => $decision['locked'],
            'input_matches' => $decision['exact'],
            'changes' => $decision['changes'],
            'history_unverified' => $decision['history_unverified'],
            'integrity_error' => $decision['integrity_error'],
            'blocked_reason' => match ($decision['status']) {
                DesignRunPolicy::LOCKED => 'Bản thiết kế này đã duyệt cùng model sheet',
                DesignRunPolicy::KEPT => 'Bản thiết kế đang có vẫn dùng được; thay đổi cấu hình chỉ áp dụng cho lượt sau',
                DesignRunPolicy::CURRENT => 'Đã có bản thiết kế đạt kiểm RULE cho đúng DNA và prompt hiện tại',
                default => $runError,
            },
            'prompt' => $run === null || $decision['locked'] ? null : self::label((int) $run['prompt']->revision),
            'run_model' => $run === null ? null : $run['settings']['model'].' (effort '.$run['settings']['effort'].')',
            'last_cost_usd' => $decision['design']?->cost_usd === null ? null : (float) $decision['design']->cost_usd,
            'run_error' => $decision['locked'] ? null : $runError,
            'operation_id' => (string) Str::uuid(),
        ];

        if ($latest === null) {
            return $base + $empty;
        }

        $claimed = $latest->status === VideoPlanningStageStatus::RUNNING->value;
        // Nội dung hiển thị: bản thiết kế thành công mới nhất, đọc từ output đã lưu. Prompt Phase 3 lên revision mới
        // chỉ đổi lượt Create design mới, không ẩn nội dung bản đã chạy. Một lượt mới hơn bị lỗi hoặc đang chạy cũng
        // không thay nội dung bản đã có.
        $shown = $decision['design'];
        $succeeded = $shown !== null;
        $stored = $succeeded && is_array($shown->output_json) ? $shown->output_json : [];
        $current = $decision['exact'];
        [$filled, $check] = $current
            ? ($decision['evaluated'] ?? $this->answers->evaluate((string) ($stored['raw_text'] ?? ''), $run, DesignAnswer::manifestOf($shown)))
            : [null, $succeeded ? ($this->approval->checkOf($shown) ?: null) : null];
        [, $parseError] = $succeeded ? JsonAnswer::parse((string) ($stored['raw_text'] ?? '')) : [null, null];

        try {
            $rows = $succeeded ? MotoDesign::decodedRows((string) ($stored['raw_text'] ?? ''), is_array($shown->input_json) ? $shown->input_json : []) : null;
        } catch (\Throwable $e) {
            $rows = ['data' => null];
            $parseError ??= $e->getMessage();
        }

        $data = match (true) {
            $rows !== null => is_array($rows['data']) && $rows['data'] !== [] ? $rows['data'] : null,
            is_object($filled) => json_decode((string) json_encode($filled->data ?? null), true),
            default => is_array($stored['design']['data'] ?? null) ? $stored['design']['data'] : null,
        };

        return $base + [
            'stage_id' => $succeeded ? (string) $shown->id : null,
            'analysed' => $succeeded,
            'status' => $latest->status,
            'running' => $claimed && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest->status === VideoPlanningStageStatus::PENDING->value,
            'stuck' => $claimed && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'task' => PlanningStageStore::taskOf($latest),
            'current' => $current,
            // Chỉ DNA nguồn đổi mới làm bản thiết kế cũ; prompt Phase 3 đổi revision thì không.
            'dna_stale' => $succeeded && $run !== null && ($shown->input_json['dna_stage_id'] ?? null) !== $run['input']['dna_stage_id'],
            'check' => $check,
            // The yacht and vessel keys are chỉ đọc lịch sử: a stored design of the retired yacht flow reads as it was.
            'name' => is_array($data) ? ($data['yacht_bible']['name'] ?? $data['vessel']['name'] ?? $data['motorcycle']['name'] ?? null) : null,
            'loa' => is_array($data) ? ($data['yacht_bible']['specs']['loa']['value'] ?? $data['vessel']['specs']['loa']['value'] ?? null) : null,
            'yacht_anchor' => is_array($data) ? ($data['anchors']['yacht'] ?? null) : null,
            'prose' => is_array($data) ? DesignProse::text($data) : null,
            'json_error' => $parseError,
        ];
    }

    /** @return array{0: bool, 1: string} reason pending when a queued run was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::YACHT_DESIGN, 'Chưa có lượt thiết kế nào.');
    }

    public static function instructionVersion(AiPhase $prompt): string
    {
        return "spec-v6.3-phase-3@rev{$prompt->revision}";
    }

    public static function adapter(string $workflow): DesignWorkflow
    {
        $class = config('video.superyacht.design.adapters')[$workflow] ?? null;
        $adapter = is_string($class) ? app($class) : null;

        return $adapter instanceof DesignWorkflow ? $adapter : throw new RuntimeException("Workflow {$workflow} chưa có adapter thiết kế (video.superyacht.design.adapters).");
    }

    /**
     * @param  array<string, mixed>  $config  the model-sheet config of the category
     * @return array<string, mixed> the pinned model-sheet presentation the design writes its model sheet for
     */
    public static function modelSheet(array $config): array
    {
        return [
            'version' => (string) $config['master']['execution'],
            'cameras' => (array) $config['cameras'],
            'camera_convention' => (string) $config['camera_convention'],
        ] + ModelSheetQaService::fixedRules([
            'views' => ModelSheetService::views($config, new ModelSheetMaster((array) $config['master'])),
            'layout_guide' => ($config['master']['layout_guide'] ?? false) === true,
        ], $config);
    }

    /** @return array{model: string, effort: string, max_tokens: int, timeout_seconds: int, stream: bool, retry_times: int} */
    public static function settings(): array
    {
        $design = (array) config('video.superyacht.design');

        return [
            'model' => (string) $design['model'],
            'effort' => (string) $design['effort'],
            'max_tokens' => (int) $design['max_tokens'],
            'timeout_seconds' => (int) $design['timeout_seconds'],
            'stream' => (bool) $design['stream'],
            'retry_times' => (int) $design['retry_times'],
        ];
    }

    /** @return \Closure(VideoPlanningStage, string, array<string, mixed>, ?\Closure(\Throwable): ?array): array{0: ?VideoPlanningStage, 1: string} */
    private function perform(): \Closure
    {
        return $this->stageQueue->singleCall($this->writer, PlanningStageName::YACHT_DESIGN, $this->answers->output(...), self::LABEL, self::LOG);
    }

    private static function label(int $revision): string
    {
        return 'Prompt '.self::PHASE_CODE.' revision '.$revision;
    }
}
