<?php

declare(strict_types=1);

namespace App\Services\Video\Inspiration;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\StageAnswerRejected;
use App\Services\Video\StageQueue;
use App\Video\Concept\Orchestration\CanonicalConceptInputBuilder;
use App\Video\Inspiration\ClaudeInspirationAnalyst;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Inspiration\SourceCheck;
use App\Video\Llm\JsonAnswer;
use App\Video\Llm\LlmUnavailable;
use App\Video\Moto\MotoContract;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Spec\ResolvedPhase;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 1 (Inspiration): Haiku đọc bài viết của dự án theo hợp đồng spec.inspiration trong DB.
 *
 * - run():     nút "Analysis / Phân tích lại" — gửi một lượt qua StageQueue.
 * - execute(): worker chạy lượt đã xếp hàng (RunPlanningStageJob, bước 'inspiration').
 * - reset():   nút reset — huỷ lượt đang chờ hoặc lượt chạy đã hết hạn giữ quyền.
 * - panel():   dữ liệu panel Phase 1 của trang anchor, cũng là nguồn mà DesignDnaService đọc.
 *
 * StageQueue giữ các cơ chế chung: chống gửi trùng theo operation id, bản chụp request, so nguồn khi worker nhận lượt,
 * claim và giới hạn tốc độ. Service này chỉ khai báo từng bước của Phase 1 bằng các hàm có tên.
 */
final class InspirationService implements QueuedStageService
{
    /** @var string the key of RunPlanningStageJob::STEPS a queued Phase 1 run is stored with; queued jobs name it, so it never changes */
    public const STEP = 'inspiration';

    private const LABEL = 'phân tích';

    private const LOG = 'inspiration phase-1';

    private const NOT_CALLED = 'Không lấy được prompt Phase 1 hoặc bài viết — chưa gọi Haiku: ';

    public function __construct(
        private readonly StageQueue $stageQueue,
        private readonly InspirationInputBuilder $inputBuilder,
        private readonly PlanningStageStore $stageStore,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly CanonicalConceptInputBuilder $concept,
        private readonly PhaseResolver $resolver,
    ) {}

    /**
     * Gửi một lượt Phase 1. StageQueue gọi các bước dưới đây đúng lúc: chuẩn bị sau khi kiểm chống gửi trùng, quyết định
     * thay kết quả cũ khi đã có lượt thành công cùng đầu vào, và gọi model khi lượt nhận được quyền chạy.
     *
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued|cached|replayed|ok, or why nothing ran
     */
    public function run(string $projectId, string $operationId, ?array $requester = null): array
    {
        $preparation = new InspirationPreparation($projectId, $this->inputBuilder);

        return $this->stageQueue->submit(
            step: self::STEP,
            projectId: $projectId,
            name: PlanningStageName::INSPIRATION,
            prepare: $preparation->prepare(...),
            force: $this->shouldReplaceStoredRun(...),
            operationId: $operationId,
            requester: $requester,
            perform: $this->performRun(...),
            label: self::LABEL,
            log: self::LOG,
            notCalled: self::NOT_CALLED,
        );
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued Phase 1 run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = $this->stages->findProjectIdOfStage($stageId);

        if ($projectId === null) {
            return [null, 'Lượt phân tích không còn — bỏ qua.'];
        }

        $preparation = new InspirationPreparation($projectId, $this->inputBuilder);

        return $this->stageQueue->execute(
            stageId: $stageId,
            token: $token,
            prepare: $preparation->prepare(...),
            perform: $this->performRun(...),
            label: self::LABEL,
            log: self::LOG,
            notCalled: self::NOT_CALLED,
        );
    }

    /** @return array{0: bool, 1: string} */
    public function reset(string $projectId): array
    {
        $project = $this->projects->getById($projectId);

        if ($project === null) {
            return [false, 'Không tìm thấy dự án'];
        }

        if ($project->article === null) {
            return [false, 'Dự án này không gắn với bài viết nào'];
        }

        return $this->stageStore->resetLatest($project->id, PlanningStageName::INSPIRATION, 'Chưa có lượt phân tích nào');
    }

    /**
     * @param  ?VideoProject  $loaded  that project when the caller already read it with its article and category, so it is not read again
     * @return array<string, mixed>
     */
    /** @return array<string, mixed> */
    public function panelFromContext(AnchorReadContext $context): array
    {
        return $this->panel($context->projectId());
    }

    public function panel(string $projectId, ?VideoProject $loaded = null): array
    {
        $project = $loaded !== null && (string) $loaded->id === $projectId ? $loaded : $this->projects->getById($projectId);

        if ($project === null) {
            return $this->emptyPanel('Không tìm thấy dự án');
        }

        if ($project->article === null) {
            return $this->emptyPanel('Dự án này không gắn với bài viết nào');
        }

        $prompt = null;
        $articleBlock = null;
        $input = [];
        $runError = null;

        try {
            $articleBlock = $this->inputBuilder->article($project);
            [$prompt, , $input] = $this->inputBuilder->request($project, $articleBlock);
        } catch (\Throwable $e) {
            $this->quietLog('inspiration phase-1: prompt or article unavailable', $e, ['project_id' => $project->id]);
            $runError = 'Không lấy được prompt Phase 1 cho chủ đề này — chưa thể chạy lượt mới: '.$e->getMessage();
        }

        [$latest, $matchesInput] = $this->stageStore->latestStageForProject(
            $project->id,
            PlanningStageName::INSPIRATION,
            $input,
            skipOrphans: true,
        );
        $label = static fn (int $revision, string $workflow): string => 'Prompt '.ClaudeInspirationAnalyst::PHASE_CODE.' revision '.$revision.' ('.$workflow.')';
        $next = $prompt === null ? null : $label((int) $prompt->revision, (string) $input['workflow']);

        if ($latest === null) {
            return ['can_run' => $runError === null, 'prompt' => $next, 'run_error' => $runError] + $this->emptyPanel();
        }

        $succeeded = $latest->status === VideoPlanningStageStatus::SUCCEEDED->value;
        $claimed = $latest->status === VideoPlanningStageStatus::RUNNING->value;
        $stored = $succeeded && is_array($latest->output_json) ? $latest->output_json : [];
        $phaseOne = ClaudeInspirationAnalyst::isPhaseOneRun($latest);
        $runInput = is_array($latest->input_json) ? $latest->input_json : [];
        $pinnedBundle = null;
        $pinnedProblem = $phaseOne && $succeeded ? $this->pinnedProblem($latest, $articleBlock, $prompt, $pinnedBundle) : null;
        $sourceCurrent = $phaseOne && $succeeded && $pinnedProblem === null;
        $sourceCheck = match (true) {
            $sourceCurrent => $this->sourceCheckOf((string) ($stored['raw_text'] ?? ''), (string) $articleBlock, (string) ($runInput['execution'] ?? ''), self::manifestOf($latest), $pinnedBundle),
            $phaseOne && is_array($stored['source'] ?? null) => $stored['source'],
            default => null,
        };
        $sourcePassed = $sourceCurrent && ($sourceCheck['verdict'] ?? null) === SourceCheck::RUN;
        $newerPrompt = match (true) {
            ! $sourceCurrent || $prompt === null || $matchesInput => null,
            (int) ($runInput['phase_revision'] ?? 0) !== (int) $prompt->revision || ($runInput['execution'] ?? null) !== ($input['execution'] ?? null) => $next,
            default => $next.' — thông số chạy (model, effort) đã đổi',
        };
        [$parsed, $parseError] = $phaseOne && $succeeded ? JsonAnswer::parse((string) ($stored['raw_text'] ?? '')) : [null, null];
        $answer = $phaseOne && $succeeded ? JsonAnswer::object((string) ($stored['raw_text'] ?? '')) : null;
        $evidence = in_array(PhaseOneEvidence::format($answer), [PhaseOneEvidence::FORMAT_V2, MotoContract::EVIDENCE_FORMAT], true);
        $pretty = static fn (mixed $value): string => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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
            'can_run' => $runError === null && (! $matchesInput || $latest->status === VideoPlanningStageStatus::FAILED->value || ($sourceCurrent && SourceCheck::answerUnusable($sourceCheck))),
            'operation_id' => (string) Str::uuid(),
            'prompt' => $next,
            'run_error' => $runError,
            'source' => $phaseOne ? $label((int) ($runInput['phase_revision'] ?? 0), (string) ($runInput['workflow'] ?? '')) : null,
            'format' => $succeeded ? ($phaseOne ? 'phase1' : 'legacy') : null,
            'json' => ! $succeeded ? null : ($phaseOne ? ($parseError === null ? $pretty($parsed) : null) : $pretty($stored)),
            'json_error' => $parseError,
            'source_check' => $sourceCheck,
            'source_current' => $sourceCurrent,
            'source_passed' => $sourcePassed,
            'pinned_problem' => $pinnedProblem,
            'newer_prompt' => $newerPrompt,
            'self_check' => $evidence && is_array($answer['self_check'] ?? null) ? $answer['self_check'] : null,
            'issues' => $evidence && is_array($answer['issues'] ?? null) ? $answer['issues'] : null,
            'phase_one' => $phaseOne,
        ];
    }

    /**
     * Đã có lượt thành công cùng đầu vào: chỉ chạy lại khi câu trả lời đã lưu không chấm được (JSON hỏng, sai schema,
     * hợp đồng đã ghim không đọc lại được). Còn dùng được thì StageQueue trả lại lượt đó (cached) và không gọi model.
     *
     * @param  array<string, mixed>  $preparedRun  the run prepared for this request
     */
    private function shouldReplaceStoredRun(VideoPlanningStage $storedStage, array $preparedRun): bool
    {
        $rawResponse = (string) ($storedStage->output_json['raw_text'] ?? '');
        $articlePayload = (string) $preparedRun['payload'];
        $execution = (string) ($storedStage->input_json['execution'] ?? '');
        $manifest = self::manifestOf($storedStage);

        $sourceCheck = $this->sourceCheckOf($rawResponse, $articlePayload, $execution, $manifest);

        return SourceCheck::answerUnusable($sourceCheck);
    }

    /**
     * Gọi Haiku cho lượt đã nhận quyền chạy và lưu kết quả — bước duy nhất tốn tiền.
     *
     * 1. Gọi model với system và payload đã ghim, ghi stream từng phần vào lượt.
     * 2. Phản hồi rỗng: lượt lỗi, giữ usage.
     * 3. Lượt ghim converter: đổi phản hồi API thành bản ghi moto-evidence-v1, giữ phản hồi gốc trong api_output; không đổi được thì lượt lỗi, giữ phản hồi và usage.
     * 4. Dựng kết quả lưu từ bản ghi (kiểm theo hợp đồng đã ghim), kết thúc lượt bằng đúng claim token.
     * 5. Mất claim trong lúc chờ model: giữ phản hồi và chi phí thành một lượt riêng, không ghi đè lượt khác.
     * 6. Nhà cung cấp giới hạn tốc độ trước khi tính tiền (chỉ khi worker chạy): xếp hàng lại.
     * 7. Lỗi khác: lượt lỗi, giữ phần phản hồi và chi phí đã phát sinh.
     *
     * @param  array<string, mixed>  $run  the run as it was prepared and pinned
     * @param  ?Closure(\Throwable): ?array  $rateLimited  queues a rate-limited run again; null in the web request
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    private function performRun(VideoPlanningStage $stage, string $token, array $run, ?Closure $rateLimited): array
    {
        $stageId = (string) $stage->id;
        $result = null;

        try {
            $result = $this->concept->buildInspiration($run['prompt'], $run['payload'], fn (array $state): bool => $this->stageStore->recordStream($stageId, $token, $state), $run['system'], StageQueue::outputSchemaOf($run));

            if (trim($result->rawResponse) === '') {
                return $this->failRun($stage, $token, $run['input'], 'Haiku trả về phản hồi rỗng', $result->rawResponse, $result->usage);
            }

            $record = self::recordOf($run['input'], $result->rawResponse);
            $output = $this->outputOf($run['input'], $record, $run['payload'], $run['metadata']['manifest']) + StageQueue::apiOutputRecord($run['input'], $result->usage);

            if (($run['input']['output_converter'] ?? null) !== null) {
                $output['api_output'] = ($output['api_output'] ?? []) + [
                    'provider_raw_text' => $result->rawResponse,
                    'provider_sha256' => hash('sha256', $result->rawResponse),
                    'converted_sha256' => hash('sha256', $record),
                ];
            }

            if (! $this->stageStore->finishSucceeded($stageId, $token, $record, $output, $result->usage)) {
                return $this->claimLost((string) $stage->project_id, $run['input'], $stageId, $token, 'claim_lost', $result->usage, $result->rawResponse, $output);
            }

            return [$this->stages->findStage($stageId), 'ok'];
        } catch (\Throwable $e) {
            $queued = $result === null && $rateLimited !== null ? $rateLimited($e) : null;

            if ($queued !== null) {
                return $queued;
            }

            Log::error(self::LOG.': the run failed', ['stage_id' => $stageId, 'exception' => $e]);
            $billed = $e instanceof LlmUnavailable ? $e->billed : null;

            return $this->failRun(
                $stage,
                $token,
                $run['input'],
                StageQueue::failure($e),
                $result?->rawResponse ?? $billed?->text ?? '',
                $result?->usage ?? ($billed === null ? [] : ClaudeInspirationAnalyst::usageOf($billed, (string) $run['prompt_version'])),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $input  the input the run pinned
     * @param  string  $answer  the answer of the model as the API returned it
     * @return string the record the run stores and checks: the answer itself, or the record moto-evidence-v1 the converter the run pinned turns it into
     *
     * @throws StageAnswerRejected when the run pins a converter the code does not have, or the answer cannot be turned into the record
     */
    private static function recordOf(array $input, string $answer): string
    {
        $converter = $input['output_converter'] ?? null;

        if ($converter === null) {
            return $answer;
        }

        if ($converter !== MotoContract::EVIDENCE_API_CONVERTER) {
            throw new StageAnswerRejected('Lượt chạy khai converter '.json_encode($converter, JSON_UNESCAPED_UNICODE).' mà code không có — không đọc phản hồi.');
        }

        return MotoContract::evidenceFromApiEntries($answer);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $manifest  the contract the run pinned
     * @return array<string, mixed>
     */
    private function outputOf(array $input, string $rawText, string $articleBlock, array $manifest): array
    {
        [$json, $error] = JsonAnswer::parse($rawText);

        return [
            'execution' => (string) $input['execution'],
            'format' => PhaseOneEvidence::format(JsonAnswer::object($rawText)),
            'checked' => false,
            'prompt' => array_intersect_key($input, array_flip(['phase_id', 'phase_revision', 'prompt_sha256', 'workflow', 'category_id', 'bundle_hash'])),
            'raw_text' => $rawText,
            'parsed_json' => $json,
            'json_parse_error' => $error,
            'source' => $this->sourceCheckOf($rawText, $articleBlock, (string) $input['execution'], $manifest),
        ];
    }

    /**
     * Danh gia nguon theo hop dong ma luot da ghim (execution), khong theo format cau tra loi tu khai:
     * luot v1 kiem nhu cu; luot v2 chi nhan cau tra loi v2 va kiem truoc JSON Schema da ghim.
     *
     * @param  ?array<string, mixed>  $manifest  the contract the run pinned; only a v2 run needs it
     * @param  ?ResolvedPhase  $bundle  that contract when this request already replayed it from the manifest; its schemas are read from it and the manifest is not replayed again
     * @return array<string, mixed>
     */
    private function sourceCheckOf(string $rawText, string $articleBlock, string $execution, ?array $manifest = null, ?ResolvedPhase $bundle = null): array
    {
        $answer = JsonAnswer::object($rawText);
        $contract = match ($execution) {
            ClaudeInspirationAnalyst::EXECUTION_V2 => PhaseOneEvidence::FORMAT_V2,
            MotoContract::EVIDENCE_EXECUTION => MotoContract::EVIDENCE_FORMAT,
            default => null,
        };

        if ($contract === null) {
            return SourceCheck::evaluate($answer, $articleBlock, null, SourceCheck::FORMAT);
        }

        $moto = $execution === MotoContract::EVIDENCE_EXECUTION;
        $schemas = [];
        $fault = null;

        try {
            [$decoded] = JsonAnswer::parse($rawText);
            $schemas = ($bundle ?? $this->resolver->fromManifest($manifest ?? throw new RuntimeException('lượt này không lưu manifest hợp đồng')))->outputSchemas();
            // A moto evidence answer is held to its JSON structure only, like every moto AI answer.
            $errors = $moto ? MotoContract::structureErrors($decoded, $schemas) : PhaseOneEvidence::schemaErrors($decoded, $schemas);
        } catch (\Throwable $e) {
            $fault = $moto ? MotoContract::structureFault($e, $schemas) : null;
            $errors = ['không kiểm được JSON Schema đã ghim: '.$e->getMessage()];
        }

        if (! $moto) {
            return SourceCheck::evaluate($answer, $articleBlock, $errors, $contract);
        }

        // A fault of the check itself leaves the answer unscored with that cause; it is never a verdict on the answer.
        $check = $fault === null
            ? SourceCheck::evaluate($answer, $articleBlock, $errors, $contract)
            : ['error' => $fault, 'config_fault' => true] + SourceCheck::evaluate(null, $articleBlock, null, $contract);

        return $check + ['technical_schema' => MotoContract::TECHNICAL_SCHEMA_VERSION];
    }

    /**
     * Mot luot Phase 1 con la nguon dung duoc khi prompt no da dung con nguyen hash, bai viet chua doi
     * va (v2) hop dong no da ghim con khop DB. Prompt hay thong so moi hon khong lam no het hieu luc.
     *
     * @param  ?AiPhase  $read  a Phase 1 revision this request already read; it stands for the pinned one only when it is that very row
     * @param  ?ResolvedPhase  $replayed  receives the pinned contract once it replayed, so the check that follows reads its schemas from it
     * @return ?string why the stage can no longer serve as the source; null when it can
     */
    private function pinnedProblem(VideoPlanningStage $stage, ?string $articleBlock, ?AiPhase $read = null, ?ResolvedPhase &$replayed = null): ?string
    {
        $input = is_array($stage->input_json) ? $stage->input_json : [];
        $phase = $read !== null && (string) $read->id === ($input['phase_id'] ?? null) ? $read : $this->phases->findPhase($input['phase_id'] ?? null);

        if ($phase === null) {
            return 'Prompt Phase 1 mà lượt này đã dùng không còn trong DB.';
        }

        if ($phase->status !== AiPhase::PUBLISHED || ! hash_equals((string) ($input['prompt_sha256'] ?? ''), (string) $phase->content_sha256)
            || ! hash_equals((string) $phase->content_sha256, hash('sha256', (string) $phase->prompt_content))) {
            return "Prompt Phase 1 revision {$phase->revision} không còn khớp hash mà lượt này đã ghim.";
        }

        if ($articleBlock === null) {
            return 'Không đọc được bài viết hiện tại để đối chiếu lượt Phase 1.';
        }

        if (! hash_equals((string) ($input['article_sha256'] ?? ''), hash('sha256', $articleBlock))) {
            return 'Bài viết đã đổi so với lúc chạy lượt Phase 1 này.';
        }

        if (in_array($input['execution'] ?? null, [ClaudeInspirationAnalyst::EXECUTION_V2, MotoContract::EVIDENCE_EXECUTION], true)) {
            try {
                $replayed = $this->resolver->fromManifest(self::manifestOf($stage) ?? throw new RuntimeException('lượt này không lưu manifest hợp đồng'));
            } catch (\Throwable $e) {
                return 'Hợp đồng mà lượt Phase 1 này đã ghim không còn khớp DB: '.$e->getMessage();
            }
        }

        return null;
    }

    /** @return ?array<string, mixed> the contract manifest a run pinned when it was queued */
    private static function manifestOf(VideoPlanningStage $stage): ?array
    {
        $manifest = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['manifest'] ?? null;

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * @param  array<string, mixed>  $input  the input the run was sent with
     * @param  string  $error  why the call ended: claim_lost for an answer that could not be saved, or the failure of the call
     * @param  array<string, mixed>  $usage  what the call is known to have cost
     * @param  string  $rawResponse  what the model returned, or the part of it received before the call stopped
     * @param  array<string, mixed>  $output  the checked output of an answer, empty for a call that failed
     * @return array{0: null, 1: string} what the user is told: the call was kept as an attempt of its own under the run and the claim that were lost, so the run now held by another claim is not written over
     */
    private function claimLost(
        string $projectId,
        array $input,
        string $stageId,
        string $lostToken,
        string $error,
        array $usage,
        string $rawResponse,
        array $output = [],
    ): array {
        $orphaned = false;

        try {
            $orphaned = $this->stageStore->recordOrphanAttempt(
                $projectId,
                PlanningStageName::INSPIRATION,
                $input,
                [],
                $stageId,
                $lostToken,
                $error,
                $usage,
                $rawResponse,
                $output,
            );
        } catch (\Throwable $e) {
            $this->quietLog('canonical-inspiration: recordOrphanAttempt threw', $e, ['stage_id' => $stageId]);
        }

        Log::warning('canonical-inspiration: claim lost after a paid call', [
            'project_id' => $projectId,
            'stage_id' => $stageId,
            'orphan_recorded' => $orphaned,
        ]);

        return [null, 'Lượt phân tích bị giành mất khi lưu — kết quả đã trả tiền không được dùng. Tải lại trang rồi bấm lại nếu cần.'];
    }

    /**
     * @param  array<string, mixed>  $input  the input the run was sent with
     * @param  array<string, mixed>  $usage
     * @return array{0: null, 1: string} the failure; when the run no longer holds its claim, the call is kept as an attempt of its own instead (claimLost())
     */
    private function failRun(
        VideoPlanningStage $stage,
        string $claimToken,
        array $input,
        string $reason,
        string $rawResponse = '',
        array $usage = [],
    ): array {
        $stageId = (string) $stage->id;
        $spent = $usage !== [] ? $usage : [
            'model' => ClaudeInspirationAnalyst::MODEL,
            'instruction_version' => ClaudeInspirationAnalyst::EXECUTION,
        ];

        if ($this->stageStore->finishFailed($stageId, $claimToken, $reason, $spent, $rawResponse)) {
            return [null, $reason];
        }

        [, $lost] = $this->claimLost((string) $stage->project_id, $input, $stageId, $claimToken, $reason, $spent, $rawResponse);

        return [null, $reason.' — '.$lost];
    }

    /** @return array<string, mixed> */
    private function emptyPanel(?string $reason = null): array
    {
        return [
            'stage_id' => null,
            'analysed' => false,
            'status' => null,
            'running' => false,
            'pending' => false,
            'stuck' => false,
            'error' => $reason,
            'stream' => null,
            'task' => null,
            'can_run' => true,
            'operation_id' => (string) Str::uuid(),
            'prompt' => null,
            'run_error' => null,
            'source' => null,
            'format' => null,
            'json' => null,
            'json_error' => null,
            'source_check' => null,
            'source_current' => false,
            'source_passed' => false,
            'pinned_problem' => null,
            'newer_prompt' => null,
            'self_check' => null,
            'issues' => null,
            'phase_one' => false,
        ];
    }

    private function quietLog(string $message, \Throwable $e, array $context = []): void
    {
        try {
            Log::error($message, $context + ['exception' => $e]);
        } catch (\Throwable) {
        }
    }
}
