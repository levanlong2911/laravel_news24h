<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Video\Moto\MotoCheckRules;
use App\Enums\ImageQuality;
use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoRender;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\Location\LocationEnvironmentService;
use App\Services\Video\Script\ScriptPanel;
use App\Video\Llm\LlmClient;
use App\Video\Locations\LocationReferencePrompt;
use App\Video\Media\MediaModelRegistry;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoLocationGuide;
use App\Video\Moto\MotoLocationImagePlan;
use App\Video\Moto\MotoLocationPlanner;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Support\Str;
use RuntimeException;

final class LocationWriterService implements QueuedStageService
{
    private const LABEL = 'tạo địa điểm và bối cảnh';

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly LocationSourceService $sources,
        private readonly DesignImageStore $images,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly PhaseResolver $resolver,
        private readonly ScriptEvaluation $evaluation,
        private readonly LocationEnvironmentService $environments,
    ) {}

    /**
     * @param  ?string  $effort  the effort of this one run, one of the configured efforts; null keeps the default
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued when a worker runs it later
     */
    public function run(string $projectId, string $operationId, ?string $effort = null, ?array $requester = null): array
    {
        return (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->submit(
            'locations',
            $projectId,
            PlanningStageName::LOCATIONS,
            fn (): array => $this->prepare($projectId, $effort),
            true,
            $operationId,
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            self::LABEL,
            'locations',
            $requester,
        );
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $stage = $this->stages->findStage($stageId);

        if ($stage === null) {
            return [null, 'Lượt '.self::LABEL.' không còn — bỏ qua.'];
        }

        $projectId = (string) $stage->project_id;
        $effort = is_string($stage->input_json['effort'] ?? null) ? $stage->input_json['effort'] : null;

        return (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->execute(
            $stageId,
            $token,
            fn (): array => $this->prepare($projectId, $effort),
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            self::LABEL,
            'locations',
        );
    }

    /** @return array{0: bool, 1: string} reason pending when a run still waiting in the queue was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::LOCATIONS, 'Chưa có lượt tạo địa điểm và bối cảnh nào.');
    }

    /**
     * @param  AnchorReadContext  $context  the project read for its Locations screen (LocationPageService::buildContext()); the repositories of this service answer from it
     * @param  ?string  $viewStageId  a run picked on the page
     * @return array<string, mixed> the Phase 5 panel. The run picked on the page is shown beside the set in use and never takes its place
     */
    public function panelFromContext(AnchorReadContext $context, ?string $viewStageId): array
    {
        $projectId = $context->projectId();
        $flow = null;
        $run = null;
        $runError = null;

        try {
            $flow = $this->sources->workflowFor($projectId);
        } catch (RuntimeException $e) {
            $runError = $e->getMessage();
        }

        if ($flow !== null) {
            try {
                $run = $this->prepare($projectId, null, $flow);
            } catch (\Throwable $e) {
                $runError = $e->getMessage();
            }
        }

        $supported = $flow !== null;
        $runs = $context->stageSummaries()->filter(static fn (VideoPlanningStage $row): bool => $row->stage === PlanningStageName::LOCATIONS->value && (int) $row->anchor_orphan === 0);
        $succeeded = $runs->where('status', VideoPlanningStageStatus::SUCCEEDED->value);
        $latest = $this->stages->findLatestStageOfKind($projectId, PlanningStageName::LOCATIONS);
        $selection = $this->sources->selection($projectId);
        $inUse = $flow === null || $selection['text'] === null ? null : $this->sources->textInUse($projectId, $flow, $selection);
        $text = $inUse['text'] ?? null;
        $textError = $selection['text'] === null ? null : ($flow === null ? $runError : $inUse['failure']?->getMessage());
        $shownId = $viewStageId !== null && $succeeded->has($viewStageId) ? $viewStageId : ($text === null ? $succeeded->first()?->id : $text['stage']->id);
        $shown = $shownId === null ? null : $this->stages->findSucceededStageOfKind($projectId, (string) $shownId, PlanningStageName::LOCATIONS);
        $sameRun = $shown !== null && ($inUse['evaluation'] ?? null) !== null && (string) $inUse['stage']->id === (string) $shown->id;
        [$evaluation, $integrity] = match (true) {
            $shown === null => [[], null],
            $sameRun => [$inUse['evaluation'], null],
            default => $this->sources->inspect($projectId, $shown),
        };
        $check = $integrity === null && is_array($evaluation['check'] ?? null) ? $evaluation['check'] : null;
        $legacy = $integrity === null ? ($evaluation['legacy'] ?? null) : null;
        $document = $integrity === null && is_array($evaluation['document'] ?? null) ? $evaluation['document'] : null;
        $readable = $document !== null && $check !== null && $check['schema'] === [] && $check['verdict'] !== 'UNSCORED' && $check['status'] !== 'fail';
        $plan = $legacy === null && $integrity === null && is_array($evaluation['derived'] ?? null) ? $evaluation['derived'] : null;
        $settings = $run['settings'] ?? null;
        $approvedShown = $shown !== null && $text !== null && (string) $text['stage']->id === (string) $shown->id;
        $preview = $plan !== null && $supported ? $this->preview($flow, $plan, $approvedShown ? $text['prompts'] : null) : ['rows' => [], 'hash' => null, 'composer' => null, 'error' => null];
        $sourceProblem = match (true) {
            $plan === null || ! $supported => null,
            $sameRun && $inUse['source_check'] !== null => $inUse['source_check']['problem'],
            default => $flow['adapter']->sourceProblem($projectId, $this->sources->source($shown)),
        };
        $imagePlan = $text === null ? null : $this->sources->imagePlan($text);
        $shownPlan = match (true) {
            $plan === null || $preview['error'] !== null => null,
            $approvedShown => $imagePlan,
            default => $this->sources->imagePlan([
                'stage' => $shown,
                'evaluation' => $evaluation,
                'selection' => ['images' => [], LocationSourceService::RELEASED_KEY => []] + $selection,
                'prompts' => ['images' => array_column(array_map(static fn (array $row): array => ['id' => $row['request']['id'], 'sha256' => $row['sha256']], $preview['rows']), null, 'id')],
            ]),
        };
        $shownRows = array_merge([], ...array_column($shownPlan['places'] ?? [], 'rows'));
        $shownCells = $preview['rows'] === [] ? [] : $this->cellsByPlate($projectId, (string) $shown->id);
        $cells = match (true) {
            $text === null => [],
            $approvedShown && $preview['rows'] !== [] => $shownCells,
            default => $this->cellsByPlate($projectId, (string) $text['stage']->id),
        };
        $layout = $plan === null ? null : $this->environments->panel($projectId, $shown, $evaluation, $selection, $inUse['environments'] ?? null);
        $source = null;
        $sourceError = null;
        $rows = $text === null ? [] : $this->sources->manifest($text, false);

        if ($text !== null) {
            try {
                $source = $this->sources->approvedSet($text, $rows);
            } catch (RuntimeException $e) {
                $sourceError = $e->getMessage();
            }
        }

        return [
            'supported' => $supported,
            'workflow' => $flow['workflow'] ?? null,
            'format' => $flow === null ? null : $flow['adapter']->format(),
            'run_error' => $runError,
            'can_run' => $run !== null,
            'prompt' => $run === null ? null : 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision,
            'model' => $settings === null ? null : $settings['model'],
            'effort' => $settings['effort'] ?? null,
            'efforts' => $settings['efforts'] ?? [],
            'max_tokens' => $settings['max_tokens'] ?? null,
            'timeout_minutes' => $settings === null ? null : intdiv((int) $settings['timeout_seconds'], 60),
            'semantic_review' => $settings['semantic_review'] ?? null,
            'operation_id' => (string) Str::uuid(),
            'running' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest !== null && $latest->status === VideoPlanningStageStatus::PENDING->value && $latest->claim_token !== null,
            'task' => PlanningStageStore::taskOf($latest),
            'stuck' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest !== null && $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'stream' => PlanningStageStore::streamOf($latest),
            'history' => $runs->map(static fn (VideoPlanningStage $row): array => [
                'id' => (string) $row->id,
                'revision' => (int) $row->planning_revision,
                'status' => $row->status,
                'effort' => is_string($effort = ScriptPanel::listed($row, 'listed_effort')) ? $effort : null,
                'verdict' => ScriptPanel::listed($row, 'listed_verdict'),
                'text_approved' => ($selection['text']['stage_id'] ?? null) === (string) $row->id,
            ])->values()->all(),
            'selection' => $selection,
            'shown' => $shown === null ? null : [
                'id' => (string) $shown->id,
                'revision' => (int) $shown->planning_revision,
                'integrity_error' => $integrity,
                'content_hash' => $integrity === null ? ($evaluation['content_hash'] ?? null) : null,
                'check' => $check,
                'stored_check' => array_intersect_key((array) ($shown->output_json['check'] ?? []), array_flip(['verdict', 'version', 'technical_schema'])),
                'answer_preparation' => $evaluation['answer_preparation'] ?? null,
                'legacy' => $legacy,
                'locations' => $readable ? array_values(array_filter((array) (in_array(MotoContract::locationFamily($document['format'] ?? null), ['compact', 'layout'], true) ? ($plan['locations'] ?? []) : ($document['data']['locations'] ?? [])), 'is_array')) : [],
                'flags' => array_values(array_filter(is_array($document['flags'] ?? null) ? $document['flags'] : [], 'is_string')),
                'plan' => $plan,
                'images' => array_map(static fn (array $row): array => $row + ['source_hash' => $shownRows[$row['request']['id']]['source_hash'] ?? LocationSourceService::sourceHash(MotoLocationImagePlan::independent($row['request']['id']))], $preview['rows']),
                'images_hash' => $preview['hash'],
                'images_error' => $preview['error'],
                'cells' => $shownCells,
                'source_problem' => $sourceProblem,
                'image_places' => $plan === null ? null : LocationSourceService::imagePlaces($evaluation, (string) $shown->id, $selection),
                'image_plan' => ($shownPlan['mechanism'] ?? null) === null ? null : $shownPlan,
                'renderable' => $legacy === null && $check !== null && MotoCheckRules::usable($check) && in_array($check['status'], ['ok', 'partial'], true) && $preview['error'] === null && $preview['rows'] !== [] && $sourceProblem === null,
                'layout' => $layout,
                // A set with floor plans is rendered only once its text and its environments are approved together.
                'held' => $layout !== null && ! $approvedShown ? LocationSourceService::LAYOUT_NOT_APPROVED : null,
                'environment_hash' => $approvedShown ? ($layout['approved_hash'] ?? null) : null,
                'text_approved' => $approvedShown,
                'tokens' => ['in' => (int) $shown->tokens_in, 'out' => (int) $shown->tokens_out],
                'cost_usd' => $shown->cost_usd === null ? null : (float) $shown->cost_usd,
            ],
            'text_error' => $textError,
            'pinned' => $text === null ? null : ['id' => (string) $text['stage']->id, 'revision' => (int) $text['stage']->planning_revision],
            'references' => $text === null ? [] : self::references($cells, $imagePlan, $rows),
            'image_plan' => $imagePlan,
            'media' => $this->media($plan['frame']['plate'] ?? null, ($plan['version'] ?? null) !== MotoLocationPlanner::SOURCE_VERSION),
            'set_ready' => $source !== null,
            'source_error' => $sourceError,
            'source' => $source,
        ];
    }

    /**
     * @param  array<string, mixed>  $flow  LocationSourceService::workflowFor() of the project
     * @param  array<string, mixed>  $plan
     * @param  ?array<string, mixed>  $prompts  the prompts already composed for that plan; null composes them
     * @return array{rows: list<array{request: array<string, mixed>, prompt: string, sha256: string}>, hash: ?string, composer: ?string, error: ?string} every background with its whole approved prompt and its hash, the hash of that prompt set the page sends back with a render, and the version of its composer
     */
    private function preview(array $flow, array $plan, ?array $prompts): array
    {
        try {
            $prompts ??= LocationSourceService::prompts($plan, (array) $flow['adapter']->settings()['reference']);
        } catch (RuntimeException $e) {
            return ['rows' => [], 'hash' => null, 'composer' => null, 'error' => 'Chưa ghép được prompt: '.$e->getMessage()];
        }

        return [
            'rows' => array_map(static fn (array $request): array => ['request' => $request, 'prompt' => $prompts['images'][$request['id']]['prompt'], 'sha256' => $prompts['images'][$request['id']]['sha256']], (array) $plan['images']),
            'hash' => $prompts['hash'],
            'composer' => $prompts['composer'],
            'error' => null,
        ];
    }

    /** @return array<string, list<array<string, mixed>>> the cells of a description stage, by the background they were rendered for */
    private function cellsByPlate(string $projectId, string $stageId): array
    {
        return collect($this->images->locationCellsFor($projectId, $stageId))->groupBy('environment_key')->map(static fn ($cells): array => $cells->values()->all())->all();
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $cells  cellsByPlate() of the same set
     * @param  array<string, mixed>  $imagePlan  LocationSourceService::imagePlan() of the same set
     * @param  list<array<string, mixed>>  $manifest  LocationSourceService::manifest() of the same set, computed once for the page with files only looked for: the rows drawn here and the summary of the set come from that one result, and drawing the page opens no image file
     * @return list<array<string, mixed>> every background of the set in use with its cells; in a set rendered under the shared reference a background may be rendered only while its image plan lets it
     */
    private static function references(array $cells, array $imagePlan, array $manifest): array
    {
        $planned = array_merge([], ...array_column($imagePlan['places'], 'rows'));
        $rows = [];

        foreach ($manifest as $row) {
            $id = (string) $row['request']['id'];

            $rows[] = $row + [
                'cells' => $cells[$id] ?? [],
                'can_render' => ! $row['request']['blocked'] && $row['prompt'] !== '' && ($planned[$id]['can_render'] ?? true),
            ];
        }

        return $rows;
    }

    /**
     * @param  ?string  $plate  the aspect ratio the set on screen pins for its images, null for a set that pins none
     * @param  bool  $cameras  whether the backgrounds of the set on screen may have a measured camera; without one no still of it can be sent beside the standard image
     * @return array{models: list<array<string, mixed>>, default: ?array<string, mixed>, error: ?string, costs: array<string, float>, rendered: list<string>, guide_problem: ?string, roles: array<string, list<string>>, plate: ?string} the models of the Phase 5 render task, each with every size it offers; for a set that pins $plate a size of that ratio is the one chosen first (MediaModelRegistry::framed()), any other may be chosen; guide_problem tells why no render may send the still of its camera with it (MotoLocationGuide), null while one may; roles lists, for a set rendered under the shared reference, the ids of the models the registry declares for a standard plate (generate) and for a variant (edit_sources with room for its source)
     */
    private function media(?string $plate, bool $cameras): array
    {
        $rendered = $this->renders->findSucceededModelsOfKind(LocationReferencePrompt::OPERATION)
            ->toBase()
            ->map(static fn (VideoRender $row): string => $row->provider.':'.$row->model)
            ->values()
            ->all();

        try {
            $registry = app(MediaModelRegistry::class);
            $offered = $registry->forTask(LocationReferencePrompt::TASK);
            $models = $plate === null ? $offered : array_map(static function (array $entry) use ($plate): array {
                $framed = MediaModelRegistry::framed($entry, $plate);
                $default = $entry['provider'] === 'openai' ? 'default_size' : 'default_aspect_ratio';

                return $framed === null ? $entry : ['controls' => [$default => $framed['controls'][$default]] + $entry['controls']] + $entry;
            }, $offered);

            return [
                'models' => $models,
                'default' => $registry->defaultFor(LocationReferencePrompt::TASK),
                'plate' => $plate,
                'error' => null,
                'costs' => collect(ImageQuality::cases())->mapWithKeys(static fn (ImageQuality $quality): array => [$quality->value => $quality->estimatedCostUsd()])->all(),
                'rendered' => $rendered,
                'guide_problem' => $cameras ? MotoLocationGuide::offProblem((array) config('video.moto.locations.shared_reference.guide'), $models) : Str::ucfirst(MotoLocationGuide::NO_CAMERA),
                'roles' => array_map(static fn (string $role): array => array_values(array_column(array_filter($models, static fn (array $entry): bool => MotoLocationImagePlan::modelProblem($entry, $role) === null), 'id')), array_combine(array_keys(MotoLocationImagePlan::CAPABILITY), array_keys(MotoLocationImagePlan::CAPABILITY))),
            ];
        } catch (\InvalidArgumentException $e) {
            return ['models' => [], 'default' => null, 'error' => 'Danh sách model ảnh Phase 5 lỗi cấu hình: '.$e->getMessage(), 'plate' => $plate, 'costs' => [], 'rendered' => $rendered, 'guide_problem' => null, 'roles' => []];
        }
    }

    /**
     * @param  ?array<string, mixed>  $flow  LocationSourceService::workflowFor() of the project when the caller has already read it; null reads it
     * @return array<string, mixed>
     */
    private function prepare(string $projectId, ?string $effort = null, ?array $flow = null): array
    {
        $flow ??= $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];
        $bundle = $this->resolver->forProject($projectId, $flow['action']);

        if (! $bundle->ready()) {
            throw new RuntimeException("Hợp đồng {$flow['action']} chưa sẵn sàng: ".implode('; ', $bundle->mismatches()).' — chạy video:phase-release cho chủ đề này trước.');
        }

        $manifest = $bundle->manifest();
        $phase = $this->phases->findPhaseOrFail($manifest['phase']['id']);

        if (! str_contains((string) $phase->prompt_content, $adapter->format())) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$adapter->format()} — cần publish revision tương thích trước khi tạo địa điểm và bối cảnh.");
        }

        if (! str_contains((string) $phase->prompt_content, "Input format: `{$adapter->inputsVersion()}`")) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} không mô tả đầu vào {$adapter->inputsVersion()} mà code đang dựng — cần phát hành revision prompt tương thích trước khi tạo địa điểm và bối cảnh, không gọi model.");
        }

        $settings = $adapter->settings();

        if ($effort !== null) {
            if (! in_array($effort, $settings['efforts'], true)) {
                throw new RuntimeException("Effort {$effort} không nằm trong danh sách cho phép của Phase 5: ".implode(', ', $settings['efforts']).'.');
            }

            $settings['effort'] = $effort;
        }

        if (! ClaudeWriterService::supports($settings['model'])) {
            throw new RuntimeException('Model tạo địa điểm và bối cảnh '.$settings['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $project = $this->projects->findProjectWithCategoryOrFail($projectId);
        $inputs = $adapter->inputs($project, (string) $phase->prompt_content);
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
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).") của {$phase->phase_code} revision {$phase->revision} — địa điểm và bối cảnh trả qua API dùng một schema duy nhất cho API và PHP, không gọi model.");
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
        ] + (isset($evaluation['answer_preparation']) ? ['answer_preparation' => $evaluation['answer_preparation']] : []);
    }
}
