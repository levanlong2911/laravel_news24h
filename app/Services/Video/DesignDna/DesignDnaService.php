<?php

declare(strict_types=1);

namespace App\Services\Video\DesignDna;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\StageQueue;
use App\Video\Llm\JsonAnswer;
use App\Video\Llm\LlmClient;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 2 (Design DNA): the model writes the DNA of a design from the passed Phase 1 run, under the spec.dna contract in
 * the DB.
 *
 * - run():     the "Tạo DNA / Tạo lại DNA" button — sends one run through StageQueue; DesignDnaSubmission holds its steps.
 * - execute(): a worker runs a queued run (RunPlanningStageJob, step 'dna'); DesignDnaQueuedRun prepares it again.
 * - reset():   the reset button — cancels a queued run or one whose claim expired.
 * - panel():   the Phase 2 panel of the anchor page, also what Phase 3 reads.
 * - contractFrom() / pinContract(): the Phase 2 contract a moto project keeps once a design is built from its DNA.
 *
 * DesignDnaInputBuilder builds a run, DesignDnaAnswer reads and checks an answer; StageQueue keeps what every stage
 * shares (one run per operation id, request snapshots, the claim, rate limits).
 */
final class DesignDnaService implements QueuedStageService
{
    public const EXECUTION_V2 = 'db-phase-2-v2';

    public const ACTION = 'spec.dna';

    public const SCHEMA_HEADING = 'Phase 2 output JSON Schema';

    public const PHASE_CODE = 'phase-2';

    /** @var string the key of the project metadata that holds the Phase 2 contract a moto project keeps once a design is built from its DNA: the manifest of that DNA run, so a later Phase 2 revision of its release never asks the project for another DNA */
    public const CONTRACT_KEY = 'phase_2_contract';

    /** @var string the key of RunPlanningStageJob::STEPS a queued Phase 2 run is stored with; queued jobs name it, so it never changes */
    public const STEP = 'dna';

    private const LABEL = 'tạo DNA';

    private const LOG = 'design dna';

    private const NOT_CALLED = 'Chưa gọi model DNA: ';

    public function __construct(
        private readonly StageQueue $stageQueue,
        private readonly PlanningStageStore $stageStore,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly DesignDnaInputBuilder $inputs,
        private readonly DesignDnaAnswer $answers,
        private readonly LlmClient $writer,
        private readonly DesignApprovalLock $approval,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PhaseResolver $resolver,
    ) {}

    /**
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @param  ?VideoProject  $loaded  that project when the request already read it, with its article and category, to check who may run it: the run is prepared from it and it is not read again; what the claim stores is still written from the project read under the lock
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued when a worker runs it later
     */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null, ?VideoProject $loaded = null): array
    {
        $submission = new DesignDnaSubmission($projectId, $regenerate, $loaded, $this, $this->inputs, $this->answers, $this->projects);

        return $this->stageQueue->submit(
            step: self::STEP,
            projectId: $projectId,
            name: PlanningStageName::DESIGN_DNA,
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
            claimed: $submission->keepRelease(...),
        );
    }

    /** @return ?string why no new DNA may start: once the design is approved with its model sheet, a new DNA could only cost money and mark that design as old */
    public function refusal(string $projectId): ?string
    {
        return $this->approval->holds($projectId) ? DesignApprovalLock::MESSAGE : null;
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $stage = $this->stages->findStage($stageId);

        if ($stage === null) {
            return [null, 'Lượt tạo DNA không còn — bỏ qua.'];
        }

        $queued = new DesignDnaQueuedRun($stage, $this->inputs, $this->approval);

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
     * @param  string  $dnaStageId  the DNA run a design of the project is built from
     * @return array{0: ?array{manifest: array<string, mixed>, bundle_hash: string, phase_revision: int, dna_stage_id: string}, 1: ?string} the Phase 2 contract a moto project would keep from that DNA run, or why it cannot: the run is a passed, usable DNA run of this very project and its manifest still replays to the rows it names. Reads only; the preview of the command and the pin itself decide from this one answer
     */
    public function contractFrom(string $projectId, string $dnaStageId): array
    {
        $project = $this->projects->findProjectWithCategory($projectId);

        if ($project === null) {
            return [null, 'Không tìm thấy dự án.'];
        }

        if (! MotoContract::is(config('video.superyacht.contracts.categories')[$project->article?->category?->slug ?? ''] ?? null)) {
            return [null, 'Dự án không thuộc luồng moto — không ghim.'];
        }

        $stage = $this->stages->findSucceededStageOfKind($projectId, $dnaStageId, PlanningStageName::DESIGN_DNA);

        if ($stage === null) {
            return [null, 'Lượt DNA nguồn của thiết kế không còn, chưa chạy xong hoặc không thuộc dự án.'];
        }

        if (! MotoCheckRules::usable((array) ($stage->output_json['check'] ?? []))) {
            return [null, 'Lượt DNA nguồn chưa đạt kiểm kỹ thuật hoặc còn điều kiện chưa đạt.'];
        }

        $manifest = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['manifest'] ?? null;

        if (! is_array($manifest)) {
            return [null, 'Lượt DNA nguồn không lưu manifest.'];
        }

        [$bundleHash, $problem] = $this->replay($manifest);

        return $problem !== null
            ? [null, 'Manifest của lượt DNA nguồn không còn dựng lại được: '.$problem]
            : [['manifest' => $manifest, 'bundle_hash' => $bundleHash, 'phase_revision' => (int) $manifest['phase']['revision'], 'dna_stage_id' => (string) $stage->id], null];
    }

    /**
     * @param  array<string, mixed>  $manifest  the manifest of a Phase 2 run
     * @return array{0: ?string, 1: ?string} the bundle hash the manifest replays to, or why it no longer replays to the rows it names
     */
    public function replay(array $manifest): array
    {
        try {
            return [$this->resolver->fromManifest($manifest)->bundleHash(), null];
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * @param  string  $dnaStageId  the DNA run a design of the project is built from
     * @return ?string why the contract was not pinned, null when the project keeps one: the one it already pinned, or now the contract contractFrom() reads from that DNA run. Pinned once, under the lock of the project; nothing else of the project is touched
     */
    public function pinContract(string $projectId, string $dnaStageId): ?string
    {
        return DB::transaction(function () use ($projectId, $dnaStageId): ?string {
            $project = $this->projects->lockProjectOrNull($projectId);

            if ($project !== null && is_array($project->metadata_json[self::CONTRACT_KEY]['manifest'] ?? null)) {
                return null;
            }

            [$contract, $problem] = $this->contractFrom($projectId, $dnaStageId);

            if ($contract === null) {
                return $problem;
            }

            $this->projects->saveLockedMetadata($project, [...(array) $project->metadata_json, self::CONTRACT_KEY => $contract + ['pinned_at' => now()->toIso8601String()]]);

            return null;
        });
    }

    /** @return array{model: string, effort: string, max_tokens: int, timeout_seconds: int, stream: bool, retry_times: int} */
    public static function settings(): array
    {
        $dna = (array) config('video.superyacht.dna');

        return [
            'model' => (string) $dna['model'],
            'effort' => (string) $dna['effort'],
            'max_tokens' => (int) $dna['max_tokens'],
            'timeout_seconds' => (int) $dna['timeout_seconds'],
            'stream' => (bool) $dna['stream'],
            'retry_times' => (int) $dna['retry_times'],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $inspiration  the Phase 1 panel this page already built, so it is not built again
     * @return array<string, mixed> the DNA of the project as the screen and Phase 3 read it: its newest run, except for a project that pinned its Phase 2 contract, which goes on from the passed DNA of that contract — a later run written to another contract stays in the history and never takes its place once it is no longer waiting or running
     */
    /**
     * @param  array<string, mixed>  $inspiration
     * @return array<string, mixed>
     */
    public function panelFromContext(AnchorReadContext $context, array $inspiration): array
    {
        return $this->panel($context->projectId(), $inspiration);
    }

    public function panel(string $projectId, ?array $inspiration = null): array
    {
        $project = $this->projects->getById($projectId);
        $run = null;
        $runError = null;

        try {
            if ($project === null) {
                throw new RuntimeException('Không tìm thấy dự án.');
            }

            $run = $this->inputs->build($project, null, $inspiration);
        } catch (\Throwable $e) {
            $runError = $e->getMessage();
        }

        [$latest, $matchesInput] = $this->stageStore->latestStageForProject(
            $projectId,
            PlanningStageName::DESIGN_DNA,
            $run['input'] ?? [],
            skipOrphans: true,
        );
        $next = $run === null ? null : self::label((int) $run['prompt']->revision, (string) $run['input']['workflow']);
        $served = match (true) {
            $run === null => null,
            $matchesInput && $latest?->status === VideoPlanningStageStatus::SUCCEEDED->value => $latest,
            default => $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::DESIGN_DNA, $run['input']),
        };

        if ($served !== null && ! $matchesInput && isset($project?->metadata_json[self::CONTRACT_KEY]) && ! in_array($latest?->status, [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value], true)) {
            [$latest, $matchesInput] = [$served, true];
        }

        $shown = $served !== null && $latest !== null && (string) $served->id === (string) $latest->id;
        $parsed = $latest?->status === VideoPlanningStageStatus::SUCCEEDED->value ? JsonAnswer::parse((string) ($latest->output_json['raw_text'] ?? '')) : null;
        $servedCheck = $served === null ? null : $this->answers->checkOf($served, $run, $shown ? $parsed : null);
        $locked = $this->approval->holds($projectId);
        $canRun = ! $locked && $run !== null && $served === null;
        $canRegenerate = ! $locked && $servedCheck !== null && ! MotoCheckRules::usable($servedCheck);
        $empty = ['stage_id' => null, 'analysed' => false, 'status' => null, 'running' => false, 'pending' => false, 'stuck' => false, 'error' => null, 'stream' => null, 'task' => null,
            'source' => null, 'current' => false, 'check' => null, 'novelty' => null, 'phase3_ready' => false, 'json' => null, 'json_error' => null];

        if ($latest === null) {
            return ['can_run' => $canRun, 'can_regenerate' => false, 'locked' => $locked, 'prompt' => $next, 'run_error' => $runError, 'operation_id' => (string) Str::uuid()] + $empty;
        }

        $succeeded = $latest->status === VideoPlanningStageStatus::SUCCEEDED->value;
        $claimed = $latest->status === VideoPlanningStageStatus::RUNNING->value;
        $stored = $succeeded && is_array($latest->output_json) ? $latest->output_json : [];
        $current = $succeeded && $matchesInput && $run !== null;
        $check = match (true) {
            $current && $shown => $servedCheck,
            $current => $this->answers->checkOf($latest, $run, $parsed),
            default => is_array($stored['check'] ?? null) ? $stored['check'] : null,
        };
        [$decoded, $parseError] = $parsed ?? [null, null];
        $recorded = is_array($latest->input_json) ? $latest->input_json : [];
        $phase3Ready = $current && MotoCheckRules::usable((array) $check);

        return [
            'stage_id' => (string) $latest->id,
            'analysed' => $succeeded,
            'status' => $latest->status,
            'running' => $claimed && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest->status === VideoPlanningStageStatus::PENDING->value,
            'stuck' => $claimed && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest->error_message,
            'stream' => PlanningStageStore::streamOf($latest),
            'task' => PlanningStageStore::taskOf($latest),
            'can_run' => $canRun,
            'prompt' => $next,
            'run_error' => $runError,
            'operation_id' => (string) Str::uuid(),
            'source' => isset($recorded['phase_revision']) ? self::label((int) $recorded['phase_revision'], (string) ($recorded['workflow'] ?? '')) : null,
            'current' => $current,
            'check' => $check,
            'novelty' => $phase3Ready ? DesignDnaAnswer::ownNovelty($parsed) : null,
            'can_regenerate' => $canRegenerate,
            'locked' => $locked,
            'phase3_ready' => $phase3Ready,
            'json' => $succeeded && $parseError === null
                ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
            'json_error' => $parseError,
        ];
    }

    /** @return array{0: bool, 1: string} reason pending when a queued run was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::DESIGN_DNA, 'Chưa có lượt tạo DNA nào.');
    }

    public static function instructionVersion(AiPhase $prompt): string
    {
        return "spec-v6.3-phase-2@rev{$prompt->revision}";
    }

    /** @return \Closure(VideoPlanningStage, string, array<string, mixed>, ?\Closure(\Throwable): ?array): array{0: ?VideoPlanningStage, 1: string} one model call for a claimed run, its answer stored as DesignDnaAnswer::output() reads it */
    private function perform(): \Closure
    {
        return $this->stageQueue->singleCall($this->writer, PlanningStageName::DESIGN_DNA, $this->answers->output(...), self::LABEL, self::LOG);
    }

    private static function label(int $revision, string $workflow): string
    {
        return 'Prompt '.self::PHASE_CODE.' revision '.$revision.' ('.$workflow.')';
    }
}
