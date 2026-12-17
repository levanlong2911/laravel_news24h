<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\LocationSourceService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Script\StructureChecked;
use App\Video\Scenes\SceneWorkflow;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

final class MotoScenes implements ReleaseBound, SceneWorkflow, StructureChecked
{
    use ChecksJsonStructure;

    /** @var string the timing of beats that carry no screen time: each beat counts as one step, only to keep the order of scenes */
    public const ORDINAL = 'ordinal';

    /** @var bool whether the project tells its story as events, with screen time set by the shot plan */
    private bool $eventful = false;

    /** @var ?string the law the release of the bound project follows the work of a scene plan under, MotoWork::LAW_V2; null for a release that names none, whose plans keep the answer, the check and the planner they had */
    private ?string $law = null;

    /** @var string the release of the bound project */
    private string $release = MotoPipelineRelease::LEGACY;

    /** @var bool whether the release designs seven stages with checkpoints, so each beat keeps the checkpoints it runs through */
    private bool $checkpointed = false;

    /** @var bool whether the release stages a script of moto-script-v4 (moto-scenes-v4) */
    private bool $film = false;

    /** @var string the input of a film staging the release names: moto-scenes-input-v9 unless it names another */
    private string $filmInput = MotoContract::SCENES_INPUT_V9;

    public function bind(VideoProject $project): void
    {
        $this->eventful = MotoPipelineRelease::cinematic($project);
        $this->film = $this->eventful && MotoPipelineRelease::filmScenes($project);
        $this->filmInput = $this->film ? MotoPipelineRelease::sceneInputFormat($project) : MotoContract::SCENES_INPUT_V9;
        $this->checkpointed = $this->eventful && MotoPipelineRelease::checkpointed($project);
        $this->release = MotoPipelineRelease::of($project);
        $law = MotoPipelineRelease::policy($project, 'scenes')['work_tracking_version'] ?? null;
        $this->law = is_string($law) ? $law : null;
        $this->dossier = $this->eventful && MotoPipelineRelease::dossier($project);
        $this->setDesign = $this->dossier && MotoPipelineRelease::setDesign($project);
        $staging = MotoPipelineRelease::policy($project, 'scenes')['staging_version'] ?? null;
        $this->staging = is_string($staging) ? $staging : null;
    }

    /** @var string the staging contract of a release whose scenes state their pace and the emotion they open and end on (MotoScenes 3.1.0): the step is handed the theme, spine and emotional goal of the story and the measured space of each place, the answer must state both for every scene, and the plan code derives keeps them for the shot step. A run pins it in its context; a run that pins none is read as it was made */
    public const STAGING = 'moto-scene-staging-v1';

    /** @var string the second staging contract: the first, and every event of a scene is marked once in its blocking by its id in brackets, in script order (MotoScenesCheck), and a scene that closes on ending beats with no checkpoint of their own closes on the checkpoint of the physical stage it stays in (MotoScenePlanner). A run keeps the contract it pinned, so a run of the first is checked and planned as it was made */
    public const STAGING_V2 = 'moto-scene-staging-v2';

    /** @var list<string> the staging contracts code reads; a release or a run that names another is refused, never read as one of these */
    public const STAGINGS = [self::STAGING, self::STAGING_V2];

    /** @var list<string> the paces a scene of the staging contract may state */
    public const PACES = ['slow', 'steady', 'brisk'];

    /** @var ?string the staging contract the release of the bound project names for its scenes, null for a release that names none */
    private ?string $staging = null;

    /** @var bool whether the release plans its places as a set design dossier (moto-locations-v4), whose objects, set states and continuity the scene step is handed */
    private bool $setDesign = false;

    /** @var bool whether the release plans its places as a location dossier (moto-locations-v3), whose zones, access routes, connections and plate conditions the scene step is handed */
    private bool $dossier = false;

    public const LOCATIONS_TOKEN = 'moto-scenes-locations-token-v1';

    /** @var string the token of the location text a film staging stands on: the run, its content and its own sources; no image, prompt or manifest of the backgrounds */
    public const FILM_LOCATIONS_TOKEN = 'locations-text-source-v1';

    public function __construct(
        private readonly ScriptSourceService $scripts,
        private readonly LocationSourceService $locations,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    public function format(): string
    {
        return match (true) {
            $this->film => MotoContract::SCENES_FORMAT_V4,
            $this->law !== null => MotoContract::SCENES_FORMAT_V3,
            $this->eventful => MotoContract::SCENES_FORMAT_V2,
            default => MotoContract::SCENES_FORMAT,
        };
    }

    public function checkVersion(): string
    {
        return match (true) {
            $this->film => MotoScenesFilmCheck::VERSION,
            $this->staging === self::STAGING_V2 => MotoScenesCheck::VERSION_MARKED,
            $this->staging !== null => MotoScenesCheck::VERSION_STAGED,
            $this->law !== null => MotoScenesCheck::VERSION_TRACKED,
            default => MotoScenesCheck::VERSION,
        };
    }

    public function plannerVersion(): string
    {
        return match (true) {
            $this->film => MotoScenePlanner::FILM_VERSION,
            $this->staging === self::STAGING_V2 => MotoScenePlanner::VERSION_MARKED,
            $this->staging !== null => MotoScenePlanner::VERSION_STAGED,
            $this->law !== null => MotoScenePlanner::VERSION_TRACKED,
            default => MotoScenePlanner::VERSION,
        };
    }

    public function inputsVersion(): string
    {
        return match (true) {
            $this->film => $this->filmInput,
            $this->staging !== null => MotoContract::SCENES_INPUT_V8,
            $this->setDesign && $this->law !== null => MotoContract::SCENES_INPUT_V7,
            $this->dossier && $this->law !== null => MotoContract::SCENES_INPUT_V6,
            $this->checkpointed && $this->law !== null => MotoContract::SCENES_INPUT_V5,
            $this->law !== null => MotoContract::SCENES_INPUT_V4,
            $this->eventful => MotoContract::SCENES_INPUT_V3,
            default => MotoContract::SCENES_INPUT,
        };
    }

    public function settings(): array
    {
        $config = (array) config('video.moto.scenes');

        return [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'schema_heading' => (string) $config['schema_heading'],
        ];
    }

    public function inputs(VideoProject $project, string $prompt): array
    {
        if (! $this->film) {
            throw new RuntimeException('Release của dự án không chia scene theo '.MotoContract::SCENES_FORMAT_V4.' — định dạng scene cũ thuộc luồng đã gỡ; dữ liệu cũ giữ nguyên, không chia scene mới theo định dạng đó.');
        }

        return $this->filmInputs($project);
    }

    /**
     * @return array{payload: array<string, mixed>, source: array{script: array<string, mixed>, design: array{design_stage_id: string, design_raw_sha256: string}, locations: array{version: string, stage_id: string, content_hash: string, source_fingerprint: string}, operations: array{version: string, sha256: string}}, context: array<string, mixed>} the input of the staging of a film (the input the release names, MotoSceneFilmInput::build()): the approved moto-script-v4 read through approvedForScenes(), the design that script pinned, the location text in use without its images, and the operation catalog the release pins. The run pins the script token, the design stage and hash, the text token of the locations and the version and hash of the catalog; the catalog itself is kept in the context, so the run is checked again by the catalog it was made with
     *
     * @throws RuntimeException when any of them is missing, broken or of another format: no run, no model call
     */
    private function filmInputs(VideoProject $project): array
    {
        $projectId = (string) $project->id;
        $script = $this->scripts->approvedForScenes($projectId);
        $answer = (array) $script['answer'];

        if (($answer['format'] ?? null) !== MotoContract::SCRIPT_FORMAT_V4) {
            throw new RuntimeException('Kịch bản đang chọn không theo định dạng '.MotoContract::SCRIPT_FORMAT_V4.' — không dàn dựng phim từ nó.');
        }

        $pinned = json_decode((string) app(PlanningStageStore::class)->payloadOf($script['stage']), true);
        $aspectRatio = is_array($pinned) ? ($pinned['variables']['aspect_ratio'] ?? null) : null;
        $duration = is_array($script['derived'] ?? null) ? ($script['derived']['total_duration_ms'] ?? null) : null;

        if (! is_string($aspectRatio) || ! is_int($duration)) {
            throw new RuntimeException('Kịch bản đã duyệt không còn tỉ lệ khung hình đã ghim hoặc thời lượng thực của timeline đã kiểm — không dàn dựng được, không gọi model.');
        }

        $design = $this->filmDesign($projectId, (array) (PlanningStageStore::metadataOf(is_array($script['stage']->input_json) ? $script['stage']->input_json : null)['source'] ?? []));
        $text = $this->locations->approvedText($projectId);
        $document = (array) $text['evaluation']['document'];

        if (! in_array(MotoContract::locationFamily($document['format'] ?? null), ['compact', 'layout'], true)) {
            throw new RuntimeException('Bộ địa điểm đang dùng không theo định dạng '.MotoContract::LOCATIONS_FORMAT_V6.', '.MotoContract::LOCATIONS_FORMAT_V7.' hoặc '.MotoContract::LOCATIONS_FORMAT_V8.' — không dàn dựng phim từ nó.');
        }

        try {
            $locations = MotoLocationPlanner::read($document, $text['evaluation']['derived']['frame'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Không đọc được chữ của bộ địa điểm đang dùng: '.$e->getMessage().' — không gọi model.');
        }

        $operations = MotoPipelineRelease::sceneOperations($project);
        $built = MotoSceneFilmInput::build((array) ($answer['data'] ?? []), ['aspect_ratio' => $aspectRatio, 'actual_duration_ms' => $duration], $design['data'], $locations, MotoSceneOperations::require($operations['content']), $this->inputsVersion());

        return [
            'payload' => $built['payload'],
            'source' => [
                'script' => $script['token'],
                'design' => $design['pin'],
                'locations' => $this->locationsToken($text, self::FILM_LOCATIONS_TOKEN),
                'operations' => ['version' => $operations['version'], 'sha256' => $operations['sha256']],
            ],
            'context' => $built['context'] + [
                'format' => $this->format(),
                'release' => $this->release,
                'input_format' => $this->inputsVersion(),
                'check_version' => $this->checkVersion(),
                'planner_version' => $this->plannerVersion(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $scriptSource  the sources the approved script pinned
     * @return array{data: array<string, mixed>, pin: array{design_stage_id: string, design_raw_sha256: string}} the design that script pinned, decoded as its own run pinned it, and the stage and raw hash it is pinned by
     *
     * @throws RuntimeException when the script pinned no design, the design run is gone, its answer is no longer the one pinned or it is not of moto-design-v4
     */
    public function filmDesign(string $projectId, array $scriptSource): array
    {
        $stageId = $scriptSource['design_stage_id'] ?? null;
        $design = is_string($stageId) && $stageId !== '' ? $this->stages->findSucceededStageOfKind($projectId, $stageId, PlanningStageName::YACHT_DESIGN) : null;

        if ($design === null) {
            throw new RuntimeException('Không tìm thấy bản thiết kế mà kịch bản đã duyệt ghim — không dàn dựng được, không gọi model.');
        }

        $rawSha256 = hash('sha256', (string) $design->raw_response);

        if (! hash_equals((string) ($scriptSource['design_raw_sha256'] ?? ''), $rawSha256)) {
            throw new RuntimeException('Phản hồi gốc của bản thiết kế không khớp sha256 mà kịch bản đã duyệt ghim — nguồn đã duyệt bị hỏng, không gọi model.');
        }

        $answer = MotoDesign::decodedRows((string) $design->raw_response, is_array($design->input_json) ? $design->input_json : []);
        $data = $answer['data'] ?? null;

        if (! is_array($data) || ! is_array($data['parts'] ?? null)) {
            throw new RuntimeException('Bản thiết kế mà kịch bản ghim không phải '.MotoContract::DESIGN_FORMAT_V4.' có data.parts — không dàn dựng được, không gọi model.');
        }

        return ['data' => $data, 'pin' => ['design_stage_id' => (string) $design->id, 'design_raw_sha256' => $rawSha256]];
    }

    /**
     * @param  array<string, mixed>  $source  the sources a film staging pinned
     * @return ?string why the script, the design it pinned or the location text in use is no longer the one the staging stands on, null while they all are; a background image chosen or rendered again, and a newer operation catalog, are no change of source
     */
    private function filmSourceProblem(string $projectId, array $source): ?string
    {
        try {
            $script = $this->scripts->approvedForScenes($projectId);
        } catch (RuntimeException $e) {
            return 'Kịch bản: '.$e->getMessage();
        }

        if ($script['token'] != ($source['script'] ?? null)) {
            return 'Kịch bản được chọn hoặc nguồn của nó đã đổi so với lúc dàn dựng này.';
        }

        try {
            $design = $this->filmDesign($projectId, (array) (PlanningStageStore::metadataOf(is_array($script['stage']->input_json) ? $script['stage']->input_json : null)['source'] ?? []));
        } catch (RuntimeException $e) {
            return 'Thiết kế: '.$e->getMessage();
        }

        if ($design['pin'] != ($source['design'] ?? null)) {
            return 'Bản thiết kế mà kịch bản ghim đã đổi so với lúc dàn dựng này.';
        }

        try {
            $text = $this->locations->approvedText($projectId);
        } catch (RuntimeException $e) {
            return 'Bộ địa điểm: '.$e->getMessage();
        }

        return $this->locationsToken($text, self::FILM_LOCATIONS_TOKEN) == ($source['locations'] ?? null)
            ? null
            : 'Chữ của bộ địa điểm đang dùng đã đổi so với lúc dàn dựng này.';
    }

    public function sourceProblem(string $projectId, array $source): ?string
    {
        if (($source['locations']['version'] ?? null) === self::FILM_LOCATIONS_TOKEN) {
            return $this->filmSourceProblem($projectId, $source);
        }

        try {
            $script = $this->scripts->approvedSource($projectId);
        } catch (RuntimeException $e) {
            return 'Kịch bản: '.$e->getMessage();
        }

        if ($script['token'] != ($source['script'] ?? null)) {
            return 'Kịch bản được chọn hoặc nguồn của nó đã đổi so với lúc chia scene này.';
        }

        try {
            $text = $this->locations->approvedText($projectId);
        } catch (RuntimeException $e) {
            return 'Bộ bối cảnh: '.$e->getMessage();
        }

        if ($this->locationsToken($text) != ($source['locations'] ?? null)) {
            return 'Bộ địa điểm và bối cảnh đang dùng đã đổi so với lúc chia scene này.';
        }

        $design = (array) ($this->locations->source($text['stage'])['design'] ?? []);

        return ['design_stage_id' => (string) ($design['design_stage_id'] ?? ''), 'design_raw_sha256' => (string) ($design['design_raw_sha256'] ?? '')] == ($source['design'] ?? null)
            ? null
            : 'Bản thiết kế mà bộ bối cảnh ghim đã đổi so với lúc chia scene này.';
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return ($context['format'] ?? null) === MotoContract::SCENES_FORMAT_V4
            ? MotoScenesFilmCheck::evaluate($response, $context, $schema)
            : MotoScenesCheck::evaluate($response, $context, $schema);
    }

    public function derive(array $document, array $context): array
    {
        return MotoScenePlanner::plan($document, $context);
    }

    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.scenes.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", $schemas),
        ]);
    }

    /**
     * @param  array<string, mixed>  $design  the data of the pinned design
     * @return array{first_states: array<string, ?string>, parents: array<string, ?string>, finished: list<string>} what the work check reads from the design: the first build state with each present part on the motorcycle, the part each is mounted on and the finished build states
     */
    public static function workDesign(array $design): array
    {
        $parts = array_values(array_filter((array) ($design['parts'] ?? []), static fn (array $part): bool => (bool) ($part['present'] ?? false)));
        $layout = MotoDesignStates::of($design);

        return [
            'first_states' => MotoWork::firstStates(array_values(array_column($parts, 'id')), MotoScriptCheck::facts($design)['states']),
            'parents' => array_map(static fn (array $part): ?string => is_string($part['parent'] ?? null) ? $part['parent'] : null, array_column($parts, null, 'id')),
            'finished' => array_values(array_map(static fn (array $state): string => (string) $state['id'], array_filter((array) ($design['build_states'] ?? []), static fn (array $state): bool => ($state['kind'] ?? null) === 'finished'))),
        ] + ($layout->checkpointed() ? ['order' => $layout->order()] : []);
    }

    /**
     * @param  array{stage: VideoPlanningStage, evaluation: array<string, mixed>}  $text  LocationSourceService::approvedText()
     * @param  string  $version  LOCATIONS_TOKEN for a scene plan of the earlier formats, FILM_LOCATIONS_TOKEN for a film staging; both pin the same fields
     * @return array{version: string, stage_id: string, content_hash: string, source_fingerprint: string} the background text a scene plan stands on: which run, its content and its own sources; a plate image chosen later does not change it
     */
    private function locationsToken(array $text, string $version = self::LOCATIONS_TOKEN): array
    {
        return [
            'version' => $version,
            'stage_id' => (string) $text['stage']->id,
            'content_hash' => (string) $text['evaluation']['content_hash'],
            'source_fingerprint' => CanonicalJson::hash($this->locations->source($text['stage'])),
        ];
    }
}
