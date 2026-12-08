<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Video\Moto\MotoCheckRules;
use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Video\Llm\AnthropicSchemaCompatibility;
use App\Video\Llm\LlmClient;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoShotFilmPresenter;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final class ShotWriterService implements QueuedStageService
{
    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly ShotSourceService $sources,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PhaseResolver $resolver,
        private readonly ScriptEvaluation $evaluation,
    ) {}

    /** @return array{0: ?VideoPlanningStage, 1: string} */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null): array
    {
        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->submit(
            'shots',
            $projectId,
            PlanningStageName::SHOTS,
            fn (): array => $this->prepare($projectId),
            $regenerate,
            $operationId,
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'lập kế hoạch shot',
            'shots',
            $requester,
        ));
    }

    /**
     * @param  array{0: ?VideoPlanningStage, 1: string}  $result  what the run became; a run still waiting, one that failed its check and a failed approval leave it as it is
     * @return array{0: ?VideoPlanningStage, 1: string} the run, approved by rule only when the project has no shot plan in use: a project whose approved shot plan can still be read keeps it, and the new run waits as a candidate until a person approves it, so the prompts, images and clips of the plan in use are not left behind by a run alone
     */
    private function approvedWhenPassed(string $projectId, array $result): array
    {
        if ($result[0] !== null && ! $this->keepsPlanInUse($projectId, (string) $result[0]->id)) {
            try {
                $this->sources->approvePassed($projectId, (string) $result[0]->id);
            } catch (\Throwable $e) {
                Log::error('shots: could not record the rule-pass approval', ['stage_id' => $result[0]->id, 'exception' => $e]);
            }
        }

        return $result;
    }

    /** @return bool whether the project keeps the shot plan it selected (ShotSourceService::planInUse()): another run than this one that is still valid, read by the contract it pinned, or one this code has no reader for; the approval by rule pass asks the same again inside the transaction that holds the project lock */
    private function keepsPlanInUse(string $projectId, string $stageId): bool
    {
        try {
            return $this->sources->planInUse($projectId, $stageId) !== null;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = VideoPlanningStage::query()->whereKey($stageId)->value('project_id');

        if (! is_string($projectId)) {
            return [null, 'Lượt lập kế hoạch shot không còn — bỏ qua.'];
        }

        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->execute(
            $stageId,
            $token,
            fn (): array => $this->prepare($projectId),
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'lập kế hoạch shot',
            'shots',
        ));
    }

    /** @return array{0: bool, 1: string} reason pending when a run still waiting in the queue was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::SHOTS, 'Chưa có lượt lập kế hoạch shot nào.');
    }

    /** @return ?array{revision: int, reason: string, changes: list<array<string, string>>} the run a hand revision revises, why and what it changed; null for a run of the model */
    private static function revisionOf(VideoPlanningStage $stage): ?array
    {
        $revision = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision'] ?? null;

        return is_array($revision) ? ['revision' => (int) $revision['of']['revision'], 'reason' => (string) $revision['reason'], 'changes' => array_values((array) $revision['changes'])] : null;
    }

    /**
     * @param  ?string  $viewStageId  a run picked on the page
     * @return array<string, mixed>
     */
    public function panel(string $projectId, ?string $viewStageId = null): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $run = null;
        $runError = null;

        try {
            $run = $this->prepare($projectId);
        } catch (\Throwable $e) {
            $runError = $e->getMessage();
        }

        $stages = VideoPlanningStage::query()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::SHOTS->value)
            ->whereNull('input_json->orphan_of_stage_id')->orderByDesc('planning_revision')->get();
        $latest = $stages->first();
        $served = $run === null ? null : $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::SHOTS, $run['input']);
        $selection = $this->sources->selection($projectId);
        $current = $run['input']['source'] ?? null;
        $stale = static fn (VideoPlanningStage $stage): ?bool => $current === null ? null : ($stage->input_json['source'] ?? null) != $current;
        $succeeded = $stages->where('status', VideoPlanningStageStatus::SUCCEEDED->value);
        $shown = ($viewStageId === null ? null : $succeeded->firstWhere('id', $viewStageId))
            ?? ($selection === null ? null : $succeeded->firstWhere('id', $selection['stage_id']))
            ?? $succeeded->first();
        [$evaluation, $integrity] = $shown === null ? [[], null] : $this->sources->inspect($projectId, $shown);
        $check = $integrity === null && is_array($evaluation['check'] ?? null) ? $evaluation['check'] : null;
        $document = $integrity === null && is_array($evaluation['document'] ?? null) ? $evaluation['document'] : null;
        $plan = $integrity === null && is_array($evaluation['derived'] ?? null) ? $evaluation['derived'] : null;
        $derivedProblem = $integrity === null ? ($evaluation['derived_problem'] ?? null) : null;
        $resources = $plan === null ? [] : $flow['adapter']->resources($projectId, $plan + ['resource_stage_id' => (string) $shown?->id]);
        $sourceProblem = $shown === null ? null : $flow['adapter']->sourceProblem($projectId, $this->sources->source($shown));
        $approved = $shown !== null && $selection !== null && $selection['stage_id'] === (string) $shown->id;
        $approvedError = null;

        if ($selection !== null) {
            try {
                $this->sources->approvedHandoff($projectId);
            } catch (RuntimeException $e) {
                $approvedError = $e->getMessage();
            }
        }

        $settings = $run['settings'] ?? $flow['adapter']->settings();

        return [
            'run_error' => $runError,
            'can_run' => $run !== null && $served === null,
            'can_rewrite' => $run !== null && $served !== null,
            'prompt' => $run === null ? null : 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision,
            'model' => $settings['model'],
            'effort' => $settings['effort'],
            'max_tokens' => $settings['max_tokens'],
            'timeout_minutes' => intdiv((int) $settings['timeout_seconds'], 60),
            'operation_id' => (string) Str::uuid(),
            'running' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest !== null && $latest->status === VideoPlanningStageStatus::PENDING->value && $latest->claim_token !== null,
            'task' => PlanningStageStore::taskOf($latest),
            'stuck' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest !== null && $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'stream' => PlanningStageStore::streamOf($latest),
            'history' => $stages->map(static fn (VideoPlanningStage $stage): array => [
                'id' => (string) $stage->id,
                'revision' => (int) $stage->planning_revision,
                'status' => $stage->status,
                // The run on screen was checked again just now; the others show what was stored when they ran.
                'verdict' => $check !== null && (string) $stage->id === (string) $shown?->id ? $check['verdict'] : ($stage->output_json['check']['verdict'] ?? null),
                'check_version' => $check !== null && (string) $stage->id === (string) $shown?->id ? $check['version'] : null,
                'model_status' => $stage->output_json['check']['status'] ?? null,
                'approved' => $selection !== null && $selection['stage_id'] === (string) $stage->id,
                'stale' => $stage->status === VideoPlanningStageStatus::SUCCEEDED->value ? $stale($stage) : null,
                'revision_of' => PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision']['of']['revision'] ?? null,
                'cost_usd' => $stage->cost_usd === null ? null : (float) $stage->cost_usd,
            ])->values()->all(),
            'selection' => $selection,
            'selection_version' => (int) ($selection['version'] ?? 0),
            'approved_error' => $approvedError,
            'cost_note' => 'Chưa ước tính được chi phí render: registry chưa có giá cho model clip và keyframe Moto chưa chọn model ảnh.',
            'shown' => $shown === null ? null : [
                'id' => (string) $shown->id,
                'revision' => (int) $shown->planning_revision,
                'revised' => self::revisionOf($shown),
                'integrity_error' => $integrity,
                'content_hash' => $integrity === null ? ($evaluation['content_hash'] ?? null) : null,
                'check' => $check,
                'stored_check' => array_intersect_key((array) ($shown->output_json['check'] ?? []), array_flip(['verdict', 'version', 'technical_schema'])),
                'flags' => array_values(array_filter(is_array($document['flags'] ?? null) ? $document['flags'] : [], 'is_string')),
                'plan' => $plan !== null && \App\Video\Moto\MotoShotFilmSource::isPlan($plan) ? MotoShotFilmPresenter::panel($plan) : $plan,
                'resources' => $resources,
                'readiness' => array_count_values(array_column($resources, 'readiness')),
                'source_problem' => $sourceProblem,
                'derived_problem' => $derivedProblem,
                'approved' => $approved,
                'approvable' => ! $approved && $check !== null && MotoCheckRules::usable($check) && ! ShotSourceService::heldByStatus($check, $shown) && $sourceProblem === null && $derivedProblem === null,
                'tokens' => ['in' => (int) $shown->tokens_in, 'out' => (int) $shown->tokens_out],
                'cost_usd' => $shown->cost_usd === null ? null : (float) $shown->cost_usd,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function prepare(string $projectId): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];
        $bundle = $this->resolver->forProject($projectId, $flow['action']);

        if (! $bundle->ready()) {
            throw new RuntimeException("Hợp đồng {$flow['action']} chưa sẵn sàng: ".implode('; ', $bundle->mismatches()).' — chạy video:phase-release cho chủ đề này trước.');
        }

        $manifest = $bundle->manifest();
        $phase = AiPhase::query()->findOrFail($manifest['phase']['id']);

        if (! str_contains((string) $phase->prompt_content, $adapter->format())) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$adapter->format()} — cần publish revision tương thích trước khi lập kế hoạch shot.");
        }

        if (! str_contains((string) $phase->prompt_content, "Input format: `{$adapter->inputsVersion()}`")) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} không mô tả đầu vào {$adapter->inputsVersion()} mà code đang dựng — cần phát hành revision prompt tương thích trước khi lập kế hoạch shot, không gọi model.");
        }

        $settings = $adapter->settings();

        if (! ClaudeWriterService::supports($settings['model'])) {
            throw new RuntimeException('Model lập kế hoạch shot '.$settings['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $project = VideoProject::query()->with('article.category')->findOrFail($projectId);
        $inputs = $adapter->inputs($project, (string) $phase->prompt_content);
        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $apiOutput = MotoContract::is($flow['workflow']) ? MotoPipelineRelease::structuredOutput($project, $flow['action'], $bundle, (string) $settings['model']) : null;
        $outputSchema = $apiOutput === null ? null : self::singleSchema($apiOutput, $bundle->outputSchemas(), $phase);
        $payload = (string) json_encode(($apiOutput === null ? ['project_id' => $projectId, 'prompt_version' => $promptVersion] : []) + $inputs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['context'];

        $compact = in_array($adapter->format(), [MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true);

        if ($compact || $adapter->format() === MotoContract::SHOTS_FORMAT_V4) {
            $context['contract_pins'] = [
                'prompt' => ['id' => (string) $phase->id, 'revision' => (int) $phase->revision, 'sha256' => (string) $phase->content_sha256],
                'schema' => array_map(static fn (array $schema): array => array_intersect_key($schema, array_flip(['label', 'json_schema_id', 'sha256'])), $bundle->outputSchemas()),
                'bundle_hash' => $bundle->bundleHash(),
            ];
        }

        if ($compact) {
            $problem = in_array($adapter->format(), [MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true)
                ? \App\Video\Moto\MotoShotsCameraCodec::schemaProblem((string) $outputSchema, (array) ($context['camera_catalog'] ?? []), $adapter->format())
                : \App\Video\Moto\MotoShotsCompactCodec::schemaProblem((string) $outputSchema);

            if ($problem !== null) {
                throw new RuntimeException("Schema gửi API của {$phase->phase_code} revision {$phase->revision} không dùng được: {$problem} — không gọi model.");
            }

            $context['prompt_hash'] = (string) $phase->content_sha256;
            $context['schema_hash'] = (string) ($bundle->outputSchemas()[0]['sha256'] ?? '');
        }

        $incompatible = $outputSchema === null ? [] : AnthropicSchemaCompatibility::problems($outputSchema);

        if ($incompatible !== []) {
            throw new RuntimeException("Schema gửi API của {$phase->phase_code} revision {$phase->revision} không tương thích Anthropic: ".implode('; ', array_map(static fn (array $problem): string => "{$problem['path']} — {$problem['message']} ({$problem['code']})", $incompatible)).' — chưa gửi API, không tạo lượt chạy.');
        }

        if (($problem = $adapter->contextProblem($context, ScriptEvaluation::contract($manifest))) !== null) {
            throw new RuntimeException("Hợp đồng {$flow['action']} không khớp code lập shot: {$problem} — cần phát hành gói Phase 7 tương thích trước, không gọi model.");
        }

        return [
            'adapter' => $adapter,
            'phase' => $phase,
            'system' => $adapter->systemText(array_column($bundle->parts(), 'content'), $apiOutput === null ? $bundle->outputSchemas() : []),
            'payload' => $payload,
            'prompt_version' => $promptVersion,
            'settings' => $settings,
            'output_schema' => $outputSchema,
            'input' => ($apiOutput === null ? [] : StageQueue::apiOutputInput($apiOutput, (string) $outputSchema)) + [
                'execution' => $settings['execution'],
                'workflow' => $flow['workflow'],
                'category_id' => $flow['category_id'],
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $phase->id,
                'phase_revision' => (int) $phase->revision,
                'prompt_sha256' => (string) $phase->content_sha256,
                'source' => $inputs['source'],
                'payload_sha256' => hash('sha256', $payload),
                'model' => $settings['model'],
                'effort' => $settings['effort'],
                'max_tokens' => $settings['max_tokens'],
                'check_version' => $adapter->checkVersion(),
                'planner_version' => $adapter->plannerVersion(),
                'inputs_version' => $adapter->inputsVersion(),
            ],
            'metadata' => [
                'manifest' => $manifest,
                'source' => $inputs['source'],
                'context' => $context,
                'payload' => $payload,
            ] + ($apiOutput === null ? [] : ['payload_bytes' => strlen($payload)]),
        ];
    }

    /**
     * @param  array{id: string, label: string, json_schema_id: string, sha256: string, content: string}  $apiOutput  the schema the phase links as api_output_template
     * @param  list<array{label: string, json_schema_id: string, sha256: string, content: string}>  $outputSchemas  the schemas the phase checks its answer against
     * @return string the schema a run answered through the API sends in output_config.format: the one schema PHP checks the answer against, as it is pinned, never changed at run time
     *
     * @throws RuntimeException when the phase checks against more than one schema, or the schema it sends is not the schema it checks by label, hash and content: no model is called
     */
    private static function singleSchema(array $apiOutput, array $outputSchemas, AiPhase $phase): string
    {
        $checked = $outputSchemas[0] ?? null;

        if (count($outputSchemas) !== 1 || $checked['label'] !== $apiOutput['label'] || ! hash_equals((string) $checked['sha256'], (string) $apiOutput['sha256']) || $checked['content'] !== $apiOutput['content']) {
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).") của {$phase->phase_code} revision {$phase->revision} — kế hoạch shot trả qua API dùng một schema duy nhất cho API và PHP, không gọi model.");
        }

        return $apiOutput['content'];
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    private function output(array $run, array $evaluation): array
    {
        return [
            'execution' => $run['input']['execution'],
            'format' => $run['adapter']->format(),
            'contract' => $evaluation['contract'],
            'prompt' => array_intersect_key($run['input'], array_flip(['category_id', 'workflow', 'phase_id', 'phase_revision', 'prompt_sha256'])),
            'source' => $run['metadata']['source'],
            'json_parse_error' => $evaluation['parse_error'],
            'document' => $evaluation['document'],
            'derived' => $evaluation['derived'],
            'check' => $evaluation['check'],
            'content_hash' => $evaluation['content_hash'],
        ] + (in_array($run['adapter']->format(), [MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true) ? ['wire_format' => $run['adapter']->format(), 'canonical' => $evaluation['check']['canonical'] ?? null] : []);
    }
}
