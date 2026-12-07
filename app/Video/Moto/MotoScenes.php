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

    /** @var list<string> */
    private const BEAT_KEYS = ['id', 'act', 'state', 'time_jump', 'duration_s', 'purpose', 'visual', 'location', 'time_light', 'reveal', 'on_screen', 'design_refs', 'in_use', 'configurations', 'situation', 'link', 'sfx'];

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
        if ($this->film) {
            return $this->filmInputs($project);
        }

        $projectId = (string) $project->id;
        $script = $this->scripts->approvedSource($projectId);

        $scriptFormat = match (true) {
            $this->checkpointed => MotoContract::SCRIPT_FORMAT_V3,
            $this->eventful => MotoContract::SCRIPT_FORMAT_V2,
            default => MotoContract::SCRIPT_FORMAT,
        };
        $locationsFormat = match (true) {
            $this->setDesign => MotoContract::LOCATIONS_FORMAT_V4,
            $this->dossier => MotoContract::LOCATIONS_FORMAT_V3,
            $this->eventful => MotoContract::LOCATIONS_FORMAT_V2,
            default => MotoContract::LOCATIONS_FORMAT,
        };

        if (($script['document']['format'] ?? null) !== $scriptFormat) {
            throw new RuntimeException('Kịch bản đang chọn không theo định dạng '.$scriptFormat.' — không chia scene moto từ nó.');
        }

        $text = $this->locations->approvedText($projectId);
        $document = (array) $text['evaluation']['document'];

        if ($this->dossier && ($document['format'] ?? null) !== $locationsFormat && in_array($document['format'] ?? null, [MotoContract::LOCATIONS_FORMAT_V2, MotoContract::LOCATIONS_FORMAT_V3], true)) {
            throw new RuntimeException('Bộ bối cảnh đang dùng theo hợp đồng '.$document['format'].': các bản scene và shot đã lập từ nó vẫn dùng được, còn bản scene mới của bản phát hành này chia từ bộ hồ sơ địa điểm '.$locationsFormat.' — lập và duyệt bộ địa điểm mới rồi chia scene.');
        }

        if (($document['format'] ?? null) !== $locationsFormat) {
            throw new RuntimeException('Bộ bối cảnh đang dùng không theo định dạng '.$locationsFormat.' — không chia scene moto từ nó.');
        }

        $designSource = (array) ($this->locations->source($text['stage'])['design'] ?? []);
        $design = MotoLocations::pinnedDesign($projectId, $designSource);
        $stage = VideoPlanningStage::query()->whereKey($script['stage_id'])->where('project_id', $projectId)->firstOrFail();
        $pinned = json_decode((string) app(PlanningStageStore::class)->payloadOf($stage), true);

        if (! is_array($pinned) || ! is_array($pinned['variables'] ?? null)) {
            throw new RuntimeException('Kịch bản đã duyệt không còn payload đã ghim — không chia được scene.');
        }

        if ($this->law !== null && ! $this->eventful) {
            throw new RuntimeException("Bản phát hành {$this->release} khai luật work {$this->law} nhưng không kể chuyện bằng sự kiện — không chia scene.");
        }

        if ($this->staging !== null && (! in_array($this->staging, self::STAGINGS, true) || ! $this->setDesign || $this->law === null)) {
            throw new RuntimeException("Bản phát hành {$this->release} khai hợp đồng dàn dựng {$this->staging} nhưng code chỉ biết ".implode(', ', self::STAGINGS).', lập từ bộ thiết kế bối cảnh và có luật work — không chia scene.');
        }

        $built = self::build((array) $script['document']['data'], self::locationData($document, (array) ($text['evaluation']['derived'] ?? [])), $design, (array) $pinned['variables'], $this->eventful, $this->law, $this->dossier, $this->setDesign, $this->staging !== null, $this->staging ?? self::STAGING);

        return [
            'payload' => $built['payload'],
            'source' => [
                'script' => $script['token'],
                'locations' => $this->locationsToken($text),
                'design' => ['design_stage_id' => (string) ($designSource['design_stage_id'] ?? ''), 'design_raw_sha256' => (string) ($designSource['design_raw_sha256'] ?? '')],
            ],
            'context' => $built['context'] + ['format' => $this->format()] + ($this->law === null ? [] : [
                'release' => $this->release,
                'input_format' => $this->inputsVersion(),
                'check_version' => $this->checkVersion(),
                'planner_version' => $this->plannerVersion(),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $document  the approved Phase 5 answer
     * @param  array<string, mixed>  $derived  the plan code derived from it
     * @return array<string, mixed> the data the later steps read: the answer's own, and for a dossier (moto-locations-v3 or moto-locations-v4) its conflicts joined by the ones code found in its numbers (MotoLocationsCheck::usability), so a plate held back for its fit holds its beats back like any blocking conflict of the answer. A set design dossier is given as MotoSetDesign::normalize() reads it: every plate with the light, the support and the state of its set that code makes from its structured fields
     */
    public static function locationData(array $document, array $derived): array
    {
        $data = (array) ($document['data'] ?? []);
        $format = $document['format'] ?? null;

        if ($format !== MotoContract::LOCATIONS_FORMAT_V3 && $format !== MotoContract::LOCATIONS_FORMAT_V4) {
            return $data;
        }

        $data = $format === MotoContract::LOCATIONS_FORMAT_V4 ? MotoSetDesign::normalize($data) : $data;

        return ['conflicts' => [...array_values((array) ($data['conflicts'] ?? [])), ...array_values((array) ($derived['held'] ?? []))]] + $data;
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

        if (($document['format'] ?? null) !== MotoContract::LOCATIONS_FORMAT_V6) {
            throw new RuntimeException('Bộ địa điểm đang dùng không theo định dạng '.MotoContract::LOCATIONS_FORMAT_V6.' — không dàn dựng phim từ nó.');
        }

        try {
            $locations = MotoLocationPlanner::compactData((array) $document['data']);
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
     * @param  array<string, mixed>  $script  the data of the approved script
     * @param  array<string, mixed>  $locations  the data of the approved background text
     * @param  array<string, mixed>  $design  the data of the design the background text pinned
     * @param  array<string, mixed>  $variables  the variables the script was written with
     * @param  bool  $eventful  whether the script tells its beats as events without screen time: the beats then carry their events, no times are sent, and each beat counts as one step of an ordinal timing
     * @param  ?string  $law  the law the work of the plan is followed under, sent as work_tracking_version and pinned in the check context; null for a plan that names none
     * @param  bool  $dossier  the locations are a location dossier (moto-locations-v3), as its pinned format says: each place is sent with its setting, function, zones and access routes, with the connections between places and the conditions of each plate
     * @param  bool  $setDesign  the locations are a set design dossier (moto-locations-v4) as MotoSetDesign::normalize() reads it: each place is sent with its landmarks and the objects of its set — id, name, kind, role, whether fixed, zone, position and whether present in the base state — and each plate with its atmosphere and the state of its set, by name with what differs from the base state; the continuity is sent as the dossier states it, with what plates of one place keep and what may differ
     * @param  bool  $staged  the scenes are written under a staging contract, which needs a set design dossier: the story is sent with its theme, spine and emotional goal beside its hero beat and loops, and each place with its size, its coordinate system, the footprint of each zone, the clear width of each access route and the footprint and facing of each object of its set — every value as the approved source holds it, null where the source states null, and a key the source does not have is not added
     * @param  string  $staging  which staging contract (one of STAGINGS), pinned in the check context as staging_version; both send the same input
     * @return array{payload: array<string, mixed>, context: array<string, mixed>} the beats with their times; the places, plates and uses of every beat with the background text's continuity and conflicts; the parts present and in progress, the exceptions, configurations and lights of the build states the beats use; every part with the part it is mounted on and its first build state on the motorcycle; no full design, image prompt or model-sheet prompt
     *
     * @throws RuntimeException when a staged input names a staging contract code does not read
     */
    public static function build(array $script, array $locations, array $design, array $variables, bool $eventful = false, ?string $law = null, bool $dossier = false, bool $setDesign = false, bool $staged = false, string $staging = self::STAGING): array
    {
        $staged = $staged && $setDesign;

        if ($staged && ! in_array($staging, self::STAGINGS, true)) {
            throw new RuntimeException("Hợp đồng dàn dựng {$staging} không có trong ".implode(', ', self::STAGINGS).' — không dựng đầu vào chia scene.');
        }
        $beatKeys = $eventful ? [...array_values(array_diff(self::BEAT_KEYS, ['duration_s'])), 'events'] : self::BEAT_KEYS;
        $layout = MotoDesignStates::of($design);

        if ($layout->checkpointed()) {
            // A beat of a v3 design keeps the checkpoints it opens and ends on, right after its stage.
            array_splice($beatKeys, (int) array_search('state', $beatKeys, true) + 1, 0, ['checkpoint_start', 'checkpoint_end']);
        }

        $facts = MotoScriptCheck::facts($design);
        $records = array_column((array) ($design['build_states'] ?? []), null, 'id');
        $plates = array_column((array) ($locations['backgrounds'] ?? []), null, 'id');
        $beats = [];
        $times = [];
        $assigned = [];
        $beatFacts = [];
        $cursor = 0;

        foreach ((array) ($script['beats'] ?? []) as $beat) {
            $id = (string) $beat['id'];
            $length = $eventful ? 1 : (int) round((float) $beat['duration_s'] * 1000);
            $uses = [];

            foreach ($plates as $plateId => $plate) {
                foreach ((array) $plate['uses'] as $use) {
                    if ($use['beat'] === $id) {
                        $uses[] = ['part' => $use['part'], 'background' => $plateId];
                    }
                }
            }

            $unplated = array_values(array_map(
                static fn (array $entry): array => array_intersect_key($entry, array_flip(['part', 'location', 'reason', 'handoff'])),
                array_filter((array) ($locations['unplated'] ?? []), static fn (array $entry): bool => $entry['beat'] === $id),
            ));
            $places = array_values(array_unique([
                ...array_map(static fn (array $use): string => (string) $plates[$use['background']]['location'], $uses),
                ...array_filter(array_column($unplated, 'location'), 'is_string'),
            ]));

            $beats[] = array_combine($beatKeys, array_map(static fn (string $key): mixed => $beat[$key] ?? null, $beatKeys));
            $times[] = ['beat' => $id, 'start_ms' => $cursor, 'end_ms' => $cursor + $length];
            $assigned[] = ['beat' => $id, 'uses' => $uses, 'unplated' => $unplated];
            $beatFacts[] = [
                'id' => $id,
                'state' => $beat['state'] ?? null,
            ] + ($layout->checkpointed() ? ['checkpoint_start' => $beat['checkpoint_start'] ?? null, 'checkpoint_end' => $beat['checkpoint_end'] ?? null] : []) + [
                'time_jump' => (string) $beat['time_jump'],
                'on_screen' => array_values((array) $beat['on_screen']),
                'start_ms' => $cursor,
                'end_ms' => $cursor + $length,
                'places' => $places,
                'backgrounds' => array_values(array_unique(array_column($uses, 'background'))),
            ] + ($eventful ? ['events' => array_values(array_column((array) ($beat['events'] ?? []), 'id'))] : []);
            $cursor += $length;
        }

        $used = $layout->checkpointed()
            // The design stages the beats stand on and every checkpoint a beat runs through.
            ? array_values(array_unique(array_merge([], ...array_map(static fn (array $beat): array => is_string($beat['state'] ?? null) && ! $layout->physicalStage($beat['state']) ? [$beat['state']] : $layout->span($beat), $beats))))
            : array_values(array_unique(array_filter(array_column($beats, 'state'), 'is_string')));
        sort($used);
        $progression = self::progression($facts['states'], array_column((array) ($design['parts'] ?? []), 'id'));
        $states = [];
        $known = [];

        foreach ($used as $id) {
            $record = (array) ($records[$id] ?? []);

            if (! isset($facts['states'][$id])) {
                $states[] = ['id' => $id, 'kind' => $record['kind'] ?? null];

                continue;
            }

            $state = [
                'id' => $id,
                'kind' => $record['kind'] ?? null,
            ] + ($layout->checkpointed() ? ['stage' => $record['stage'] ?? null, 'label' => $record['label'] ?? null] : []) + [
                'present' => $facts['states'][$id]['present'],
                'in_progress' => array_values((array) ($record['in_progress'] ?? [])),
            ] + $progression[$id] + [
                'exceptions' => array_values((array) ($record['exceptions'] ?? [])),
                'temporary' => array_values((array) ($record['temporary'] ?? [])),
                'surface' => $record['surface'] ?? null,
            ];
            $states[] = $state;
            $known[$id] = ['in_progress' => array_column($state['in_progress'], 'part')] + array_intersect_key($state, array_flip(['present', ...array_keys($progression[$id])]));
        }

        $parts = [];
        $configurations = [];
        $lights = [];
        $work = self::workDesign($design);

        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (! ($part['present'] ?? false)) {
                continue;
            }

            $parts[] = ['id' => $part['id'], 'name' => $part['name'], 'kind' => $part['kind'], 'parent' => $work['parents'][$part['id']], 'first_state' => $work['first_states'][$part['id']]];

            foreach ((array) ($part['configurations'] ?? []) as $configuration) {
                $configurations[] = ['id' => $configuration['id'], 'part' => $part['id'], 'name' => $configuration['name'], 'default' => $configuration['default']];
            }

            foreach ((array) ($part['lighting'] ?? []) as $light) {
                $lights[] = ['id' => $light['id'], 'part' => $part['id']] + array_intersect_key($light, array_flip(['source', 'position', 'serves', 'installed', 'operable']));
            }
        }

        $payload = [
            'variables' => array_intersect_key($variables, array_flip(['aspect_ratio', 'video_length', 'platform'])),
            'script' => [
                'story' => ($staged ? ['theme' => $script['story']['theme'] ?? null, 'spine' => $script['story']['spine'] ?? null, 'emotional_goal' => $script['story']['emotional_goal'] ?? null] : [])
                    + ['hero_beat' => $script['story']['hero_beat'] ?? null, 'loops' => array_values((array) ($script['story']['loops'] ?? []))],
                'characters' => (array) ($script['characters'] ?? []),
                'beats' => $beats,
            ],
            'beat_times' => $times,
            'locations' => [
                'places' => array_values(array_map(static fn (array $place): array => ['id' => $place['id'], 'name' => $place['name'], 'kind' => $place['kind']] + match (true) {
                    $setDesign => array_intersect_key($place, array_flip(['setting', 'function', 'camera_access', ...($staged ? ['dimensions', 'coordinate_system'] : [])])) + [
                        'landmarks' => MotoSetDesign::landmarks($place),
                        'zones' => array_values(array_map(static fn (array $zone): array => array_intersect_key($zone, array_flip(['id', 'name', 'kind', 'purpose', 'position', ...($staged ? ['footprint'] : [])])), (array) $place['zones'])),
                        'access_routes' => array_values(array_map(static fn (array $route): array => array_intersect_key($route, array_flip(['id', 'name', 'kind', 'leads_to', 'zone', 'used_by', ...($staged ? ['clear_width_m'] : [])])), (array) $place['access_routes'])),
                        'objects' => array_values(array_map(static fn (array $object): array => array_intersect_key($object, array_flip(['id', 'name', 'kind', 'role', 'fixed', 'zone', 'position', 'present', ...($staged ? ['footprint', 'facing'] : [])])), (array) $place['set_design']['objects'])),
                    ],
                    $dossier => array_intersect_key($place, array_flip(['setting', 'function', 'camera_access', 'fixed_landmarks'])) + [
                        'zones' => array_values(array_map(static fn (array $zone): array => array_intersect_key($zone, array_flip(['id', 'name', 'kind', 'purpose', 'position'])), (array) $place['zones'])),
                        'access_routes' => array_values(array_map(static fn (array $route): array => array_intersect_key($route, array_flip(['id', 'name', 'kind', 'leads_to', 'zone', 'used_by'])), (array) $place['access_routes'])),
                    ],
                    $eventful => array_intersect_key($place, array_flip(['subject_zone', 'entry_routes', 'camera_access', 'fixed_landmarks'])),
                    default => [],
                }, (array) ($locations['locations'] ?? []))),
                ...($dossier ? ['connections' => array_values(array_map(static fn (array $connection): array => array_intersect_key($connection, array_flip(['id', 'from', 'to', 'relation', 'route', 'used_by'])), (array) $locations['connections']))] : []),
                'backgrounds' => array_values(array_map(static fn (array $plate): array => [
                    'id' => $plate['id'],
                    'location' => $plate['location'],
                    'support' => array_values((array) $plate['support']),
                    'ground' => $plate['ground'],
                    'light' => $plate['light']['description'],
                    'shot_changes' => array_values((array) $plate['shot_changes']),
                ] + ($dossier ? array_intersect_key($plate, array_flip(['subject_zone', 'time_of_day', 'weather'])) : [])
                    + ($setDesign ? ['atmosphere' => $plate['atmosphere'], 'set_state' => ['name' => $plate['set']['name'], 'changes' => MotoSetDesign::changeLines($plate['set'])]] : []), $plates)),
                'beats' => $assigned,
                'continuity' => array_values((array) ($locations['continuity'] ?? [])),
                'conflicts' => array_values((array) ($locations['conflicts'] ?? [])),
            ],
            'design_states' => [
                'states' => $states,
                'parts' => $parts,
                'configurations' => $configurations,
                'lights' => $lights,
            ],
        ];

        if ($eventful) {
            unset($payload['beat_times']);
        }

        if ($law !== null) {
            $payload['work_tracking_version'] = $law;
        }

        return [
            'payload' => $payload,
            'context' => ($eventful ? ['timing' => self::ORDINAL] : []) + ($law === null ? [] : ['work_tracking_version' => $law]) + ($staged ? ['staging_version' => $staging] : []) + [
                'input' => $payload,
                'beats' => $beatFacts,
                'states' => $known,
                'lights' => array_column($lights, null, 'id'),
                'parts' => array_column($parts, 'name', 'id'),
                'work_design' => $work,
                'characters' => (array) ($script['characters'] ?? []),
                'source_blocking' => array_values(array_filter((array) ($locations['conflicts'] ?? []), static fn (array $conflict): bool => (bool) $conflict['blocking'])),
                'total_ms' => $cursor,
            ] + $layout->summary(),
        ];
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
     * @param  array<string, array{present: list<string>, in_progress: list<string>}>  $states  every physical build state of the design, in order
     * @param  list<string>  $order  the part ids in the design's order
     * @return array<string, array{previously_present: list<string>, previously_in_progress: list<string>, installed_later: list<string>}> for every physical build state, the parts off the motorcycle there that an earlier state has on it, that an earlier state works on and this one no longer does (the workflow's convention for a finished part, not proof that the work is done) and that a later state installs
     */
    private static function progression(array $states, array $order): array
    {
        $ids = array_keys($states);
        $progression = [];

        foreach ($ids as $position => $id) {
            $before = array_slice($ids, 0, $position);
            $after = array_slice($ids, $position + 1);
            $absent = static fn (array $parts): array => array_values(array_filter($order, static fn (string $part): bool => in_array($part, $parts, true) && ! in_array($part, $states[$id]['present'], true)));
            $progression[$id] = [
                'previously_present' => $absent(array_merge([], ...array_map(static fn (string $state): array => $states[$state]['present'], $before))),
                'previously_in_progress' => array_values(array_diff($absent(array_merge([], ...array_map(static fn (string $state): array => $states[$state]['in_progress'], $before))), $states[$id]['in_progress'])),
                'installed_later' => $absent(array_merge([], ...array_map(static fn (string $state): array => $states[$state]['present'], $after))),
            ];
        }

        return $progression;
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
