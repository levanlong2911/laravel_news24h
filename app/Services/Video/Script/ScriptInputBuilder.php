<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\StageQueue;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoScript;
use App\Video\Moto\MotoScriptIdeas;
use App\Video\Moto\MotoScriptIdeasCheck;
use App\Video\Script\CheckedWorkflow;
use App\Video\Script\ProjectsScriptDocument;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Spec\ResolvedPhase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

/**
 * What one Phase 4 run of a project is prepared from: its workflow and adapter, the Phase 4 contract it uses, its brief
 * and the sources the adapter reads (the approved design and model sheet). A release whose Phase 4 runs in two steps
 * prepares each step apart: buildIdeas() the step that proposes three ideas, with the story history it pins, and
 * build() with the id of a stored ideas run the step that writes the script from one of them. Reads only; no model is called.
 */
final class ScriptInputBuilder
{
    /** @var string the action of the step that proposes the ideas of a two-step script */
    public const IDEAS_ACTION = 'spec.script_ideas';

    /** @var float the characters one input token is counted as in the estimate */
    private const CHARACTERS_PER_TOKEN = 3.5;

    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly PhaseResolver $resolver,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly ScriptHistoryBuilder $histories,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PlanningStageStore $stageStore,
        private readonly ScriptEvaluation $evaluation,
        private readonly LocationHistoryBuilder $locationHistories,
    ) {}

    /**
     * @throws RuntimeException when the project has no script workflow
     */
    public function twoStep(string $projectId): bool
    {
        $adapter = $this->sources->workflowFor($projectId)['adapter'];

        return $adapter instanceof MotoScript && $adapter->twoStep();
    }

    /**
     * @param  ?string  $ideasStageId  the script_ideas run the script of a two-step release is written from; null for a release whose Phase 4 is one call
     * @return array{adapter: \App\Video\Script\ScriptWorkflow, phase: AiPhase, system: string, payload: string, prompt_version: string, settings: array<string, mixed>, output_schema: ?string, input: array<string, mixed>, metadata: array<string, mixed>} output_schema is the JSON Schema a run whose release lists the action under structured_output sends to the API, its input pinning it; null for a run that sends the prompt alone
     *
     * @throws RuntimeException when the contract, the prompt, the model, the brief or a source cannot give a run, or a two-step release is given no ideas run or one that can no longer be used
     */
    public function build(string $projectId, ?string $ideasStageId = null): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];

        if ($adapter instanceof MotoScript && $adapter->twoStep()) {
            if ($ideasStageId === null) {
                throw new RuntimeException('Kịch bản của bản phát hành này viết từ một bộ ý tưởng đã lưu — chạy bước đề xuất ý tưởng trước, không gọi model.');
            }

            return $this->writerRun($projectId, $flow, $adapter, $ideasStageId);
        }

        [$bundle, $manifest, $phase] = $this->contract($projectId, $flow['action'], $adapter->format());

        if (! ClaudeWriterService::supports($adapter->settings()['model'])) {
            throw new RuntimeException('Model viết kịch bản '.$adapter->settings()['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $settings = $adapter->settings();
        $project = $this->project($projectId);
        $settings['brief'] = ScriptBrief::of($project, $settings);

        if ($settings['history_enabled']) {
            throw new RuntimeException('Lịch sử kênh đang bật nhưng dự án chưa có nguồn xác định kênh — giữ video.superyacht.script.history.enabled = false; không dùng cùng chủ đề thay cho cùng kênh.');
        }

        $history = [];
        $inputs = $adapter->inputs($project, $settings['brief'], $history, (string) $phase->prompt_content);
        $wordLimits = $bundle->wordLimits();

        if ($wordLimits !== []) {
            $inputs['payload']['variables'] = (array) ($inputs['payload']['variables'] ?? []) + ['word_limits' => $wordLimits];
            $inputs['context']['word_limits'] = $wordLimits;
        }

        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $apiOutput = MotoContract::is($flow['workflow']) ? MotoPipelineRelease::structuredOutput($project, $flow['action'], $bundle, (string) $settings['model']) : null;
        $outputSchema = $apiOutput === null ? null : self::singleSchema($apiOutput, $bundle->outputSchemas(), $phase);
        $payload = (string) json_encode(($apiOutput === null ? ['project_id' => $projectId, 'prompt_version' => $promptVersion] : []) + $inputs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['context'];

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
                'projection_version' => $adapter->projectionVersion(),
            // The validation policy the run pins names it too: a run checked by other rules is never served from the cache, and a queued run is refused when the policy moved.
            ] + ($adapter instanceof ProjectsScriptDocument ? $adapter->validationInput($context) : []),
            'metadata' => [
                'manifest' => $manifest,
                'source' => $inputs['source'],
                'context' => $context,
                'brief' => $settings['brief'],
                'history' => $history,
                'history_scope' => 'disabled',
                'payload' => $payload,
            ] + ($apiOutput === null ? [] : ['payload_bytes' => strlen($payload)]),
        ];
    }

    /**
     * @param  ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}  $pinnedHistory  the story history a stored ideas run pinned (ScriptHistoryBuilder::pinnedOf()); null reads the history as it is now
     * @param  ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}  $pinnedLocations  the location history a stored ideas run pinned (LocationHistoryBuilder::pinnedOf()); null reads it as it is now, under a release that sends one
     * @return array<string, mixed> the run of the step that proposes three ideas, in the shape of build(); its metadata says the script step follows it
     *
     * @throws RuntimeException when the release of the project writes its script in one call, or the contract, the prompt, the model, the brief, the history policy, the execution constraints or a source cannot give a run
     */
    public function buildIdeas(string $projectId, ?array $pinnedHistory = null, ?array $pinnedLocations = null): array
    {
        [$flow, $adapter] = $this->twoStepFlow($projectId);

        return $this->ideasRun($projectId, $flow, $adapter, $this->storyBase($projectId, $flow, $adapter, $pinnedHistory, $pinnedLocations));
    }

    /**
     * @param  ?VideoPlanningStage  $latestIdeas  the newest script_ideas run of the project, read with its input
     * @return array{run: array<string, mixed>, history_from_revision: ?int, pinned_from: ?string} the ideas run the page shows and estimates, prepared like buildIdeas() but with the story history the newest ideas run pinned, or none when there is no such run: the page never checks the sources of the other projects, which a create does when it opens its run. pinned_from names the newest ideas run when this run is the ideas step rebuilt from its pinned histories (ideasRewriteProblem() reuses it); null otherwise
     *
     * @throws RuntimeException as buildIdeas()
     */
    public function buildIdeasPreview(string $projectId, ?VideoPlanningStage $latestIdeas): array
    {
        [$flow, $adapter] = $this->twoStepFlow($projectId);
        $pinnedHistory = null;
        $pinnedLocations = null;

        if ($latestIdeas !== null && is_array($latestIdeas->input_json)) {
            try {
                $pinnedHistory = ScriptHistoryBuilder::pinnedOf($latestIdeas->input_json);
                $pinnedLocations = LocationHistoryBuilder::pinnedOf($latestIdeas->input_json);
            } catch (RuntimeException) {
                $pinnedHistory = null;
                $pinnedLocations = null;
            }
        }

        $project = $this->project($projectId);
        $history = $pinnedHistory ?? ScriptHistoryBuilder::pinned(MotoPipelineRelease::scriptHistory($project), []);
        $locationPolicy = MotoPipelineRelease::locationHistory($project);
        // Like the story history, the page shows the location history the newest ideas run pinned, or none: it never reads the sets of other projects.
        $locations = $locationPolicy === null ? null : ($pinnedHistory === null ? null : $pinnedLocations) ?? LocationHistoryBuilder::pinned($locationPolicy, []);

        return [
            'run' => $this->ideasRun($projectId, $flow, $adapter, $this->storyBase($projectId, $flow, $adapter, $history, $locations)),
            'history_from_revision' => $pinnedHistory === null ? null : (int) $latestIdeas->planning_revision,
            // The run is the ideas step a script from the newest ideas rebuilds (storedIdeasRun()) when every history it sends is the one that run pinned.
            'pinned_from' => $pinnedHistory !== null && ($locationPolicy === null || $pinnedLocations !== null) ? (string) $latestIdeas->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $ideasRun  what buildIdeas() gave
     * @return array{ideas: array{model: string, input_tokens: int, output_tokens: int, max_output_tokens: int, usd: float, max_usd: float}, writer: array{model: string, input_tokens: int, output_tokens: int, max_output_tokens: int, usd: float, max_usd: float}, total_usd: float, total_max_usd: float} the cost of one normal create, step by step, from the system text, payload and schema each step sends, the output the release counts on and its ceiling, at the prices of ClaudeWriterService::MODEL_CATALOG; the writer is sent the ideas payload and the ideas besides it, counted as the output the ideas step is estimated at
     *
     * @throws RuntimeException when the release of the project writes its script in one call or its writing contract is not ready
     */
    public function estimate(string $projectId, array $ideasRun): array
    {
        [$flow, $adapter] = $this->twoStepFlow($projectId);
        [$bundle] = $this->contract($projectId, $flow['action'], $adapter->format());
        $ideasSettings = $ideasRun['settings'];
        $writerSettings = $adapter->settings();
        $ideasInputTokens = self::tokens((string) $ideasRun['system'], (string) $ideasRun['payload'], (string) ($ideasRun['output_schema'] ?? ''));
        $writerInputTokens = self::tokens($adapter->systemText(array_column($bundle->parts(), 'content'), []), (string) $ideasRun['payload'], (string) ($bundle->apiOutputSchema()['content'] ?? ''))
            + (int) $ideasSettings['estimate_output_tokens'];
        $ideas = self::stepEstimate($ideasSettings, $ideasInputTokens);
        $writer = self::stepEstimate($writerSettings, $writerInputTokens);

        return [
            'ideas' => $ideas,
            'writer' => $writer,
            'total_usd' => $ideas['usd'] + $writer['usd'],
            'total_max_usd' => $ideas['max_usd'] + $writer['max_usd'],
        ];
    }

    /**
     * @return array{0: array{workflow: string, action: string, adapter: \App\Video\Script\ScriptWorkflow, category_id: string, category_slug: string}, 1: MotoScript}
     *
     * @throws RuntimeException when the release of the project writes its script in one call
     */
    private function twoStepFlow(string $projectId): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];

        if (! $adapter instanceof MotoScript || ! $adapter->twoStep()) {
            throw new RuntimeException('Bản phát hành của dự án viết kịch bản trong một lượt — không có bước đề xuất ý tưởng.');
        }

        return [$flow, $adapter];
    }

    /**
     * @param  array{workflow: string, action: string, category_id: string}  $flow
     * @param  ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}  $pinnedHistory
     * @param  ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}  $pinnedLocations  the location history a stored ideas run pinned; null reads it as it is now
     * @return array{project: VideoProject, brief: array<string, mixed>, payload: array<string, mixed>, source: array<string, mixed>, context: array<string, mixed>, history: array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}, locations: ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}, pins: array<string, array<string, mixed>>} what both steps send and pin: the variables, the film subject, the story context and the style reference MotoScript selects, the execution constraints of the release, the story history and, under a release that sends one, the location history
     */
    private function storyBase(string $projectId, array $flow, MotoScript $adapter, ?array $pinnedHistory, ?array $pinnedLocations = null): array
    {
        $project = $this->project($projectId);
        $brief = ScriptBrief::of($project, $adapter->settings());
        $history = $pinnedHistory ?? $this->histories->build($project, $flow['workflow'], MotoPipelineRelease::scriptHistory($project));
        $locationPolicy = MotoPipelineRelease::locationHistory($project);
        $locations = $locationPolicy === null ? null : ($pinnedLocations ?? $this->locationHistories->build($project, $flow['workflow'], $locationPolicy));
        $constraints = MotoPipelineRelease::scriptExecutionConstraints($project);
        $inputs = $adapter->inputs($project, $brief, [], '');
        $pins = [
            'execution_constraints' => [
                'version' => $constraints['version'],
                'sha256' => $constraints['sha256'],
                'behavior_catalog' => $constraints['behavior_catalog'],
            ],
            'story_history' => [
                'version' => $history['version'],
                'scope' => $history['scope'],
                'sha256' => $history['sha256'],
                'sources' => array_values(array_column($history['entries'], 'source')),
            ],
        ] + ($locations === null ? [] : [LocationHistoryBuilder::KEY => LocationHistoryBuilder::pin($locations)]);

        return [
            'project' => $project,
            'brief' => $brief,
            'payload' => $inputs['payload'] + [
                'execution_constraints' => $constraints['content'],
                'story_history' => $history['entries'],
            ] + ($locations === null ? [] : [LocationHistoryBuilder::KEY => $locations['entries']]),
            'source' => $inputs['source'],
            'context' => $inputs['context'] + $pins,
            'history' => $history,
            'locations' => $locations,
            'pins' => $pins,
        ];
    }

    /**
     * @param  array{workflow: string, action: string, category_id: string}  $flow
     * @param  array<string, mixed>  $base  storyBase()
     * @return array<string, mixed>
     */
    private function ideasRun(string $projectId, array $flow, MotoScript $adapter, array $base): array
    {
        $answers = new MotoScriptIdeas();
        [$bundle, $manifest, $phase] = $this->contract($projectId, self::IDEAS_ACTION, $answers->format());
        $settings = $adapter->ideasSettings();
        $settings['brief'] = $base['brief'];
        $wordBudget = $settings['word_budget'] ?? null;

        return $this->storyRun(
            projectId: $projectId,
            flow: $flow,
            action: self::IDEAS_ACTION,
            adapter: $adapter,
            answers: $answers,
            bundle: $bundle,
            manifest: $manifest,
            phase: $phase,
            settings: $settings,
            payload: $base['payload'],
            source: $base['source'],
            context: array_replace($base['context'], ['format' => $answers->format()]) + ($wordBudget === null ? [] : ['word_budget' => $wordBudget]),
            base: $base,
            checkVersion: $wordBudget === null ? MotoScriptIdeasCheck::VERSION : MotoScriptIdeasCheck::WORD_BUDGET_VERSION,
            projectionVersion: MotoScriptIdeas::PROJECTION_VERSION,
            metadata: ['then_stage' => PlanningStageName::SCRIPT->value],
        );
    }

    /**
     * @param  array{workflow: string, action: string, category_id: string}  $flow
     * @return array<string, mixed> the run of the step that writes the script from the ideas of the given run: it is prepared only when that run succeeded, its stored answer still gives its hash and passes the check it pinned, and every input of the ideas step, rebuilt with the history that run pinned, still gives the input hash of that run
     *
     * @throws RuntimeException when the ideas run is missing, can no longer be used or was made from other inputs: no model is called
     */
    private function writerRun(string $projectId, array $flow, MotoScript $adapter, string $ideasStageId): array
    {
        $ideasStage = $this->stages->findSucceededStageOfKind($projectId, $ideasStageId, PlanningStageName::SCRIPT_IDEAS)
            ?? throw new RuntimeException('Không tìm thấy lượt đề xuất ý tưởng đã chạy thành công của dự án này — không gọi model.');
        [$base, $ideasRun] = $this->storedIdeasRun($projectId, $flow, $adapter, $ideasStage);
        $changed = self::ideasInputProblem($ideasStage, $this->stageStore->inputHash($ideasRun['input']));

        if ($changed !== null) {
            throw new RuntimeException($changed);
        }

        $ideas = $this->usableIdeas($ideasStage);
        [$bundle, $manifest, $phase] = $this->contract($projectId, $flow['action'], $adapter->format());
        $settings = $adapter->settings();
        $settings['brief'] = $base['brief'];

        return $this->storyRun(
            projectId: $projectId,
            flow: $flow,
            action: $flow['action'],
            adapter: $adapter,
            answers: $adapter,
            bundle: $bundle,
            manifest: $manifest,
            phase: $phase,
            settings: $settings,
            payload: $base['payload'] + ['idea_candidates' => $ideas],
            source: $base['source'] + [
                'script_ideas_stage_id' => (string) $ideasStage->id,
                'script_ideas_raw_sha256' => hash('sha256', (string) $ideasStage->raw_response),
                'script_ideas_input_hash' => (string) $ideasStage->input_hash,
            ],
            context: $base['context'] + [
                'script_ideas' => [
                    'stage_id' => (string) $ideasStage->id,
                    'revision' => (int) $ideasStage->planning_revision,
                    'idea_ids' => array_values(array_map(static fn (array $idea): string => (string) $idea['id'], $ideas)),
                ],
            ],
            base: $base,
            checkVersion: $adapter->checkVersion(),
            projectionVersion: $adapter->projectionVersion(),
            metadata: ['script_ideas_stage_id' => (string) $ideasStage->id],
        );
    }

    /**
     * The check a script run makes of the stored ideas it is written from before any model is called (writerRun()), for the
     * page to read: the ideas step, rebuilt now with the histories that run pinned, must still give the input hash of that
     * run — the sources, brief, histories, prompt, schema, model and settings of the ideas step. Whether the run itself
     * passed its check is ScriptIdeaService::problem().
     *
     * @param  ?array{run: array<string, mixed>, pinned_from: ?string}  $preview  what buildIdeasPreview() gave in the same request: its run is taken as the rebuilt ideas step when it was built from the histories of this very run, so the page builds that step once
     * @return ?string why a script can no longer be written from this ideas run under the release and sources of the project now; null when it can
     */
    public function ideasRewriteProblem(string $projectId, VideoPlanningStage $ideasStage, ?array $preview = null): ?string
    {
        try {
            if ($preview !== null && ($preview['pinned_from'] ?? null) === (string) $ideasStage->id) {
                $ideasRun = $preview['run'];
            } else {
                [$flow, $adapter] = $this->twoStepFlow($projectId);
                [, $ideasRun] = $this->storedIdeasRun($projectId, $flow, $adapter, $ideasStage);
            }
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return self::ideasInputProblem($ideasStage, $this->stageStore->inputHash($ideasRun['input']));
    }

    /**
     * @param  array{workflow: string, action: string, category_id: string}  $flow
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} storyBase() and the ideas step rebuilt now with the story and location histories the stored ideas run pinned
     *
     * @throws RuntimeException when a pinned history no longer reads or a source cannot give a run
     */
    private function storedIdeasRun(string $projectId, array $flow, MotoScript $adapter, VideoPlanningStage $ideasStage): array
    {
        $ideasInput = is_array($ideasStage->input_json) ? $ideasStage->input_json : [];
        $base = $this->storyBase($projectId, $flow, $adapter, ScriptHistoryBuilder::pinnedOf($ideasInput), LocationHistoryBuilder::pinnedOf($ideasInput));

        return [$base, $this->ideasRun($projectId, $flow, $adapter, $base)];
    }

    /** @return ?string why the ideas step rebuilt now (its input hash given) no longer matches the stored ideas run; null when it does */
    private static function ideasInputProblem(VideoPlanningStage $ideasStage, string $rebuiltInputHash): ?string
    {
        return hash_equals((string) $ideasStage->input_hash, $rebuiltInputHash)
            ? null
            : 'Thiết kế, brief, ràng buộc sản xuất, prompt, schema hoặc model của bước đề xuất ý tưởng đã đổi sau lượt ý tưởng rev '.$ideasStage->planning_revision.' — không dùng lại bộ ý tưởng cũ, không gọi model. Bấm "Tạo kịch bản" để đề xuất ý tưởng theo nguồn mới.';
    }

    /**
     * @return list<array<string, mixed>> the ideas of a stored ideas run, as its answer wrote them
     *
     * @throws RuntimeException when the run did not store what its check needs, its answer no longer gives its hash, or it fails the check it pinned: no model is called
     */
    private function usableIdeas(VideoPlanningStage $ideasStage): array
    {
        $metadata = PlanningStageStore::metadataOf(is_array($ideasStage->input_json) ? $ideasStage->input_json : null);

        if (! is_array($metadata['manifest'] ?? null) || ! is_array($metadata['context'] ?? null) || ! is_array($metadata['source'] ?? null)) {
            throw new RuntimeException('Lượt đề xuất ý tưởng rev '.$ideasStage->planning_revision.' không lưu đủ manifest, ngữ cảnh kiểm và nguồn — không dùng được, không gọi model.');
        }

        $evaluation = $this->evaluation->of((string) $ideasStage->raw_response, $metadata['manifest'], $metadata['context'], $metadata['source'], new MotoScriptIdeas());

        if ($evaluation['content_hash'] === null || ! hash_equals($evaluation['content_hash'], (string) ($ideasStage->output_json['content_hash'] ?? ''))) {
            throw new RuntimeException('Bộ ý tưởng rev '.$ideasStage->planning_revision.' đã lưu không khớp hash của nó — không dùng được, không gọi model.');
        }

        $check = $evaluation['check'];

        if (($check['status'] ?? null) !== 'ok' || ! MotoCheckRules::usable($check)) {
            $reasons = [...(array) ($check['schema'] ?? []), ...(array) ($check['issues'] ?? []), ...(array) ($check['requirements'] ?? [])];
            $error = is_string($check['error'] ?? null) ? [$check['error']] : [];

            throw new RuntimeException('Bộ ý tưởng rev '.$ideasStage->planning_revision.' chưa đạt kiểm tra ('.implode('; ', [...$error, ...$reasons]).') — không viết kịch bản từ nó, không gọi model.');
        }

        return array_values(array_filter((array) ($evaluation['document']['data']['ideas'] ?? []), 'is_array'));
    }

    /**
     * @param  array{workflow: string, action: string, category_id: string}  $flow
     * @param  CheckedWorkflow  $answers  the reader of the answer of this step
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $base  storyBase()
     * @param  array<string, mixed>  $metadata  what the run keeps besides, outside its input hash
     * @return array<string, mixed> one step of a two-step script, answered through the API in the one schema its phase links
     *
     * @throws RuntimeException when the model is not in the catalog or the release does not answer the action through the API
     */
    private function storyRun(string $projectId, array $flow, string $action, MotoScript $adapter, CheckedWorkflow $answers, ResolvedPhase $bundle, array $manifest, AiPhase $phase, array $settings, array $payload, array $source, array $context, array $base, string $checkVersion, string $projectionVersion, array $metadata): array
    {
        if (! ClaudeWriterService::supports((string) $settings['model'])) {
            throw new RuntimeException('Model '.$settings['model'].' của '.$action.' không có trong ClaudeWriterService::MODEL_CATALOG — không gọi model.');
        }

        $apiOutput = MotoPipelineRelease::structuredOutput($base['project'], $action, $bundle, (string) $settings['model'])
            ?? throw new RuntimeException('Phase 4 hai bước chỉ trả qua API theo JSON Schema — bản phát hành chưa khai '.$action.' dưới structured_output, không gọi model.');
        $outputSchema = self::singleSchema($apiOutput, $bundle->outputSchemas(), $phase);
        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $payloadText = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $context;

        return [
            'adapter' => $answers,
            'phase' => $phase,
            'system' => $adapter->systemText(array_column($bundle->parts(), 'content'), []),
            'payload' => $payloadText,
            'prompt_version' => $promptVersion,
            'settings' => $settings,
            'output_schema' => $outputSchema,
            'input' => StageQueue::apiOutputInput($apiOutput, $outputSchema) + [
                'execution' => $settings['execution'],
                'workflow' => $flow['workflow'],
                'category_id' => $flow['category_id'],
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $phase->id,
                'phase_revision' => (int) $phase->revision,
                'prompt_sha256' => (string) $phase->content_sha256,
                'source' => $source,
                'payload_sha256' => hash('sha256', $payloadText),
                'model' => $settings['model'],
                'effort' => $settings['effort'],
                'max_tokens' => $settings['max_tokens'],
                'check_version' => $checkVersion,
                'projection_version' => $projectionVersion,
            ] + $base['pins'],
            'metadata' => [
                'manifest' => $manifest,
                'source' => $source,
                'context' => $context,
                'brief' => $settings['brief'],
                'history' => $base['history']['entries'],
                'history_scope' => $base['history']['scope'],
                'payload' => $payloadText,
                'payload_bytes' => strlen($payloadText),
            ] + ($base['locations'] === null ? [] : [LocationHistoryBuilder::KEY => $base['locations']['entries']]) + $metadata,
        ];
    }

    /**
     * @return array{0: ResolvedPhase, 1: array<string, mixed>, 2: AiPhase} the contract of the action for the project, its manifest and the phase revision it resolves to
     *
     * @throws RuntimeException when the contract is not ready or the prompt does not ask for the format
     */
    private function contract(string $projectId, string $action, string $format): array
    {
        $bundle = $this->resolver->forProject($projectId, $action);

        if (! $bundle->ready()) {
            throw new RuntimeException("Hợp đồng {$action} chưa sẵn sàng: ".implode('; ', $bundle->mismatches()).' — chạy video:phase-release cho chủ đề này trước.');
        }

        $manifest = $bundle->manifest();
        $phase = $this->phases->findPhaseOrFail($manifest['phase']['id']);

        if (! str_contains((string) $phase->prompt_content, $format)) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$format} — cần publish revision tương thích trước khi viết kịch bản.");
        }

        return [$bundle, $manifest, $phase];
    }

    private function project(string $projectId): VideoProject
    {
        return $this->projects->findProjectWith($projectId, ScriptSourceService::WORKFLOW_RELATIONS)
            ?? throw (new ModelNotFoundException)->setModel(VideoProject::class, [$projectId]);
    }

    private static function tokens(string ...$texts): int
    {
        return (int) ceil(array_sum(array_map('mb_strlen', $texts)) / self::CHARACTERS_PER_TOKEN);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{model: string, input_tokens: int, output_tokens: int, max_output_tokens: int, usd: float, max_usd: float}
     */
    private static function stepEstimate(array $settings, int $inputTokens): array
    {
        $model = (string) $settings['model'];

        return [
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => (int) $settings['estimate_output_tokens'],
            'max_output_tokens' => (int) $settings['max_tokens'],
            'usd' => ClaudeWriterService::costUsd($inputTokens, (int) $settings['estimate_output_tokens'], $model),
            'max_usd' => ClaudeWriterService::costUsd($inputTokens, (int) $settings['max_tokens'], $model),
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
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).") của {$phase->phase_code} revision {$phase->revision} — kịch bản trả qua API dùng một schema duy nhất cho API và PHP, không gọi model.");
        }

        return $apiOutput['content'];
    }
}
