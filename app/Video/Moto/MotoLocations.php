<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\Script\LocationHistoryBuilder;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Script\StructureChecked;
use App\Video\Script\NormalizesAnswer;
use App\Video\Llm\JsonAnswer;
use App\Video\Locations\LocationWorkflow;
use App\Video\Moto3D\Moto3DCoordinates;
use RuntimeException;

final class MotoLocations implements LocationWorkflow, ReleaseBound, StructureChecked, NormalizesAnswer
{
    use ChecksJsonStructure;

    /** @var list<string> the fields of the story of a moto-script-v4 answer the locations of a film read (moto-locations-input-v6) */
    private const FILM_STORY_KEYS = ['main_idea', 'hero_beat', 'final_payoff'];

    /** @var list<string> the fields of the story of a moto-script-v4 answer the locations of a film read under moto-locations-input-v7: those of FILM_STORY_KEYS and the world of the film, copied as the script has them */
    private const STORY_WORLD_KEYS = ['main_idea', 'hero_beat', 'final_payoff', 'world'];

    /** @var list<string> the fields of a beat of a moto-script-v4 answer the locations of a film read, in this order (moto-locations-input-v6) */
    private const FILM_BEAT_KEYS = ['id', 'act', 'duration_ms', 'purpose', 'visual_intent', 'action', 'result', 'transition_intent', 'sound_intent'];

    /** @var bool whether the project tells its story as events, with screen time set by the shot plan */
    private bool $eventful = false;

    public function __construct(private readonly ScriptSourceService $scripts) {}

    /** @var bool whether the release designs seven stages with checkpoints, so each beat carries the checkpoints it runs through */
    private bool $checkpointed = false;

    /** @var bool whether the release plans its places as a location dossier (moto-locations-v3): the fourth input, and an answer with zones, routes, connections and the conditions of each plate */
    private bool $dossier = false;

    public function bind(VideoProject $project): void
    {
        $this->eventful = MotoPipelineRelease::cinematic($project);
        $this->checkpointed = $this->eventful && MotoPipelineRelease::checkpointed($project);
        $this->dossier = $this->eventful && MotoPipelineRelease::dossier($project);
        $this->setDesign = $this->dossier && MotoPipelineRelease::setDesign($project);
        $this->film = $this->eventful && MotoPipelineRelease::filmLocations($project);
        $this->compact = $this->film && (MotoPipelineRelease::policy($project, 'locations')['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V6;
        $this->storyWorld = $this->compact && (MotoPipelineRelease::policy($project, 'locations')['input_format'] ?? null) === MotoContract::LOCATIONS_INPUT_V7;
        $this->layout = $this->film && MotoContract::locationFamily(MotoPipelineRelease::policy($project, 'locations')['format'] ?? null) === 'layout';
        $this->cameraless = $this->layout && MotoPipelineRelease::policy($project, 'locations')['format'] === MotoContract::LOCATIONS_FORMAT_V8;
        $this->framing = $this->layout ? (MotoPipelineRelease::policy($project, 'keyframe')['framing'] ?? null) : null;
    }

    /** @var bool whether the release asks for floor plans (moto-locations-v7): the eighth input, which also says what reaches the viewer of a plate and how large the finished motorcycle is, and a plan built from measures */
    private bool $layout = false;

    /** @var bool whether those floor plans hold no measured camera (moto-locations-v8) */
    private bool $cameraless = false;

    /** @var ?array<string, mixed> the keyframe framing the release declares, read for the shape of a plate and its delivery crop */
    private ?array $framing = null;

    /** @var bool whether the release sends the story world and the location history the approved script pinned (moto-locations-input-v7), and plans the answer with STORY_WORLD_VERSION */
    private bool $storyWorld = false;

    /** @var bool whether the release plans its places as a set design dossier (moto-locations-v4): the fifth input, and an answer in which each place states the one design of its set and each plate only its use */
    private bool $setDesign = false;

    /** @var bool whether the release makes its locations from a script of moto-script-v4 (moto-locations-v5): the sixth input, selected fields of the script and nothing of the design, answered through the API in the one schema the phase links */
    private bool $film = false;

    private bool $compact = false;

    public function format(): string
    {
        return match (true) {
            $this->cameraless => MotoContract::LOCATIONS_FORMAT_V8,
            $this->layout => MotoContract::LOCATIONS_FORMAT_V7,
            $this->compact => MotoContract::LOCATIONS_FORMAT_V6,
            $this->film => MotoContract::LOCATIONS_FORMAT_V5,
            $this->setDesign => MotoContract::LOCATIONS_FORMAT_V4,
            $this->dossier => MotoContract::LOCATIONS_FORMAT_V3,
            $this->eventful => MotoContract::LOCATIONS_FORMAT_V2,
            default => MotoContract::LOCATIONS_FORMAT,
        };
    }

    /** A release that took a dossier still reads the sets its projects pinned before: under moto-locations-v2 and, for a set design release, under moto-locations-v3; a release of film locations also under moto-locations-v4. A release of moto-locations-v6 reads moto-locations-v7 and moto-locations-v8 as well: a project taken back to it keeps the floor plan sets it made, and only its new runs are written without one. A release of floor plans reads both formats of them. */
    public function formats(): array
    {
        return match (true) {
            $this->layout => [MotoContract::LOCATIONS_FORMAT_V8, MotoContract::LOCATIONS_FORMAT_V7, MotoContract::LOCATIONS_FORMAT_V6, MotoContract::LOCATIONS_FORMAT_V5, MotoContract::LOCATIONS_FORMAT_V4, MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V2],
            $this->compact => [MotoContract::LOCATIONS_FORMAT_V6, MotoContract::LOCATIONS_FORMAT_V8, MotoContract::LOCATIONS_FORMAT_V7, MotoContract::LOCATIONS_FORMAT_V5, MotoContract::LOCATIONS_FORMAT_V4, MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V2],
            $this->film => [MotoContract::LOCATIONS_FORMAT_V5, MotoContract::LOCATIONS_FORMAT_V4, MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V2],
            $this->setDesign => [MotoContract::LOCATIONS_FORMAT_V4, MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V2],
            $this->dossier => [MotoContract::LOCATIONS_FORMAT_V3, MotoContract::LOCATIONS_FORMAT_V2],
            default => [$this->format()],
        };
    }

    public function checkVersion(): string
    {
        return match (true) {
            $this->cameraless => MotoLocationsCheck::SOURCE_VERSION,
            $this->layout => MotoLocationsCheck::LAYOUT_VERSION,
            $this->compact => MotoLocationsCheck::COMPACT_VERSION,
            $this->film => MotoLocationsCheck::FILM_VERSION,
            default => MotoLocationsCheck::VERSION,
        };
    }

    /**
     * @param  string  $format  the answer format of the set a person wants to render from
     * @return ?string why the plates of that set are never rendered one by one from their words alone, null while they render as before. A set design dossier (moto-locations-v4) states what every frame of one place keeps: rendering its plates each on their own would make two frames of one place two different places. The hold is lifted plate by plate and only by the image plan of the shared reference (MotoLocationImagePlan, LocationSourceService::referenceOf): the standard plate of a place renders from its own prompt, every other plate of the place from the image chosen for that standard. Where no plan can be read for such a set the hold stands, and nothing falls back to the way an earlier format renders
     */
    public static function renderHold(string $format): ?string
    {
        return $format === MotoContract::LOCATIONS_FORMAT_V4 || MotoContract::isFilmLocations($format)
            ? 'Bộ này theo hợp đồng '.$format.': các ảnh nền của cùng một địa điểm dựng từ một ảnh chuẩn chung ('.MotoLocationImagePlan::MECHANISM.'), không dựng riêng từng ảnh từ prompt như hợp đồng cũ — mỗi ảnh nền chỉ render khi kế hoạch ảnh của địa điểm cho phép.'
            : null;
    }

    /**
     * @param  string  $format  the format of the location set the plate belongs to: a set of moto-locations-v5 or later takes the sentences of its film words, every other format the sentences it has always taken
     * @return array{version: string, instruction: array<string, string>, changes: array<string, string>, unstated: list<string>, separator: string} the fixed words a plate rendered from the standard image of its place is sent with before its approved prompt: the sentences of the instruction, the words for each thing a continuity entry may let change, what may change between two plates no entry names together and what joins the sentences (MotoLocationImagePlan::instruction joins them for one pair of plates). The film words name the image as the reference of the place, say what is kept and what may change, and end with the label of the target view; the words of every other format are written as an edit of that image and joined by one space. The words are part of the render request and of its hash, never of the approved prompt
     *
     * @throws RuntimeException when the configuration names another mechanism, lacks a sentence or lacks the words for a thing that may change; nothing is rendered from a source then
     */
    public static function sharedReference(string $format): array
    {
        $config = (array) config('video.moto.locations.shared_reference');
        $film = MotoContract::isFilmLocations($format);
        $sentenceSet = $film ? (array) ($config['film'] ?? []) : $config;
        $required = $film ? [...MotoLocationImagePlan::SENTENCES, 'target'] : MotoLocationImagePlan::SENTENCES;
        $separator = $film ? ($sentenceSet['separator'] ?? null) : ' ';
        $sentences = array_map(static fn (mixed $sentence): string => is_string($sentence) ? trim($sentence) : '', (array) ($sentenceSet['instruction'] ?? []));
        $changes = array_filter((array) ($config['changes'] ?? []), static fn (mixed $words): bool => is_string($words) && trim($words) !== '');
        $unstated = array_values((array) ($config['unstated'] ?? []));
        $complete = array_diff($required, array_keys(array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''))) === []
            && array_diff(MotoLocationImagePlan::MAY_CHANGE, array_keys($changes)) === []
            && array_diff($unstated, MotoLocationImagePlan::MAY_CHANGE) === []
            && is_string($separator) && $separator !== '';

        if (($config['version'] ?? null) !== MotoLocationImagePlan::MECHANISM || ! $complete) {
            throw new RuntimeException('Cấu hình video.moto.locations.shared_reference không khai đúng cơ chế '.MotoLocationImagePlan::MECHANISM.' hoặc thiếu chỉ dẫn cố định — không render ảnh nền dựng từ ảnh chuẩn.');
        }

        return ['version' => MotoLocationImagePlan::MECHANISM, 'instruction' => $sentences, 'changes' => $changes, 'unstated' => $unstated, 'separator' => $separator];
    }

    public function plannerVersion(): string
    {
        return match (true) {
            $this->cameraless => MotoLocationPlanner::SOURCE_VERSION,
            $this->layout => MotoLocationPlanner::LAYOUT_VERSION,
            $this->storyWorld => MotoLocationPlanner::STORY_WORLD_VERSION,
            $this->compact => MotoLocationPlanner::COMPACT_VERSION,
            $this->film => MotoLocationPlanner::FILM_VERSION,
            $this->setDesign => MotoLocationPlanner::SET_DESIGN_VERSION,
            $this->dossier => MotoLocationPlanner::DOSSIER_VERSION,
            default => MotoLocationPlanner::VERSION,
        };
    }

    public function inputsVersion(): string
    {
        return match (true) {
            $this->layout => MotoContract::LOCATIONS_INPUT_V8,
            $this->storyWorld => MotoContract::LOCATIONS_INPUT_V7,
            $this->film => MotoContract::LOCATIONS_INPUT_V6,
            $this->setDesign => MotoContract::LOCATIONS_INPUT_V5,
            $this->dossier => MotoContract::LOCATIONS_INPUT_V4,
            $this->checkpointed => MotoContract::LOCATIONS_INPUT_V3,
            $this->eventful => MotoContract::LOCATIONS_INPUT_V2,
            default => MotoContract::LOCATIONS_INPUT,
        };
    }

    public function settings(): array
    {
        $config = (array) config('video.moto.locations');

        return [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'efforts' => array_values(array_map('strval', (array) $config['efforts'])),
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'schema_heading' => (string) $config['schema_heading'],
            'semantic_review' => (string) $config['semantic_review'],
            'reference' => (array) $config['reference'],
        ];
    }

    public function inputs(VideoProject $project, string $prompt): array
    {
        if (! $this->film) {
            throw new RuntimeException('Release của dự án không lập địa điểm từ kịch bản '.MotoContract::SCRIPT_FORMAT_V4.' — định dạng địa điểm cũ thuộc luồng đã gỡ; dữ liệu cũ giữ nguyên, không lập bộ địa điểm mới theo định dạng đó.');
        }

        return $this->filmInputs((string) $project->id);
    }

    /**
     * @return array{payload: array{variables: array{aspect_ratio: string, actual_duration_ms: int, visual_style: array<string, string>}, story: array<string, mixed>, beats: list<array<string, mixed>>}, source: array{script: array<string, mixed>}, context: array{format: string, beats: list<array{id: string}>}} the input of the locations of a film (moto-locations-input-v6): the aspect ratio of the script, the length of its checked timeline, the look code gives every image, three fields of its story and nine of each beat, every value and every beat as the approved script has them; nothing of the design. Under moto-locations-input-v7 the story also carries its world and the payload the location history the approved script pinned, the context that history's pin and the planner version STORY_WORLD_VERSION. Under moto-locations-input-v8 also the frame of a plate and the size of the finished motorcycle, with a context that pins both. The script and the payload it pinned are each read once
     *
     * @throws RuntimeException when the approved script is not of moto-script-v4 or no longer holds its aspect ratio or its timeline: no run, no model call
     */
    private function filmInputs(string $projectId): array
    {
        $script = $this->scripts->approvedForLocations($projectId);
        $answer = (array) $script['answer'];

        if (($answer['format'] ?? null) !== MotoContract::SCRIPT_FORMAT_V4) {
            throw new RuntimeException('Kịch bản đang chọn không theo định dạng '.MotoContract::SCRIPT_FORMAT_V4.' — không lập địa điểm và bối cảnh phim từ nó.');
        }

        $pinned = json_decode((string) app(PlanningStageStore::class)->payloadOf($script['stage']), true);
        $aspectRatio = is_array($pinned) ? ($pinned['variables']['aspect_ratio'] ?? null) : null;
        $duration = is_array($script['derived'] ?? null) ? ($script['derived']['total_duration_ms'] ?? null) : null;

        if (! is_string($aspectRatio) || ! is_int($duration)) {
            throw new RuntimeException('Kịch bản đã duyệt không còn tỉ lệ khung hình đã ghim hoặc thời lượng thực của timeline đã kiểm — không lập được địa điểm và bối cảnh, không gọi model.');
        }

        $beats = array_values(array_map(
            static fn (array $beat): array => array_intersect_key($beat, array_flip(self::FILM_BEAT_KEYS)),
            array_values(array_filter((array) ($answer['data']['beats'] ?? []), 'is_array')),
        ));
        $inputs = [
            'payload' => [
                'variables' => [
                    'aspect_ratio' => $aspectRatio,
                    'actual_duration_ms' => $duration,
                    'visual_style' => MotoLocationPlanner::style((array) config('video.moto.locations.reference'), $this->plannerVersion()),
                ],
                'story' => self::storyFields((array) ($answer['data']['story'] ?? []), $this->storyWorld || $this->layout),
                'beats' => $beats,
            ],
            'source' => ['script' => $script['token']],
            'context' => [
                'format' => $this->format(),
                'beats' => array_map(static fn (array $beat): array => ['id' => (string) ($beat['id'] ?? '')], $beats),
            ],
        ];

        if ($this->layout) {
            $frame = ['plate' => (string) ($this->framing['master_aspect_ratio'] ?? $aspectRatio), 'delivery' => (string) ($this->framing['delivery_aspect_ratio'] ?? $aspectRatio)];
            $subject = self::subjectSize($projectId, (array) (PlanningStageStore::metadataOf(is_array($script['stage']->input_json) ? $script['stage']->input_json : null)['source'] ?? []));
            $inputs['payload']['variables'] += ['frame' => ['plate_aspect_ratio' => $frame['plate'], 'delivery_aspect_ratio' => $frame['delivery'], 'crop' => 'centre']]
                + ($subject === null ? [] : ['subject_size_m' => $subject]);
            $inputs['context'] += ['frame' => $frame, 'subject_size_m' => $subject];
        }

        if (! $this->storyWorld && ! $this->layout) {
            return $inputs;
        }

        // The location history the approved script pinned when its ideas were written, taken again only while its stored
        // entries still give the pinned hash; a script written under a release without one sends an empty history.
        $history = LocationHistoryBuilder::pinnedOf(is_array($script['stage']->input_json) ? $script['stage']->input_json : []);
        $inputs['payload'][LocationHistoryBuilder::KEY] = $history === null ? [] : $history['entries'];
        $inputs['context'] += [
            'planner_version' => $this->plannerVersion(),
            LocationHistoryBuilder::KEY => $history === null ? null : LocationHistoryBuilder::pin($history),
        ];

        return $inputs;
    }

    /**
     * @param  array<string, mixed>  $source  the sources the approved script pinned
     * @return ?array{length: float, width: float, height: float} the size in metres of the box around every part of the pinned design that gives its extent, rounded up to five centimetres; null when the design gives none, and nothing is made up for it
     */
    private static function subjectSize(string $projectId, array $source): ?array
    {
        $stage = VideoPlanningStage::query()->select(['id', 'raw_response', 'input_json'])->whereKey($source['design_stage_id'] ?? null)->where('project_id', $projectId)
            ->where('stage', PlanningStageName::YACHT_DESIGN->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->first();

        if ($stage === null || ! hash_equals((string) ($source['design_raw_sha256'] ?? ''), hash('sha256', (string) $stage->raw_response))) {
            throw new RuntimeException('Bản thiết kế mà kịch bản đã ghim không còn hoặc không còn nguyên vẹn.');
        }

        $parts = MotoDesign::decodedRows((string) $stage->raw_response, is_array($stage->input_json) ? $stage->input_json : [])['data']['parts'] ?? [];
        $size = Moto3DCoordinates::overallSizeM(array_column(array_filter((array) $parts, static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? false) === true), 'extent'));

        return $size === null ? null : array_map(static fn (float $metres): float => round(ceil(round($metres * 20, 6)) / 20, 2), $size);
    }

    /**
     * @param  array<string, mixed>  $story  data.story of the approved moto-script-v4 answer
     * @param  bool  $world  whether the release reads moto-locations-input-v7
     * @return array<string, mixed> the fields of the story the locations read, copied as the script has them: main_idea, hero_beat and final_payoff, and under moto-locations-input-v7 also world; a field the script lacks is left out, never filled in
     */
    public static function storyFields(array $story, bool $world): array
    {
        return array_intersect_key($story, array_flip($world ? self::STORY_WORLD_KEYS : self::FILM_STORY_KEYS));
    }

    public function completeContext(string $projectId, array $context, array $source): array
    {
        return $context;
    }

    public function sourceProblem(string $projectId, array $source): ?string
    {
        try {
            $current = $this->film ? $this->scripts->approvedForLocations($projectId) : $this->scripts->approvedSource($projectId);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return $current['token'] == ($source['script'] ?? null) ? null : 'Kịch bản được chọn hoặc nguồn của nó đã đổi so với lúc lập bộ địa điểm và bối cảnh này.';
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return MotoLocationsCheck::evaluate($response, $context, $schema);
    }

    public function derive(array $document, array $context): array
    {
        return MotoLocationPlanner::plan($document, $context);
    }

    public function normalizeAnswer(object $answer, \App\Video\Superyacht\Spec\ResolvedPhase $bundle): array
    {
        // Chỉ đọc lịch sử: ScriptEvaluation reads every stored answer through here, so a stored moto-locations-v4 answer is
        // repaired as it was when it ran; any other answer passes unchanged. No v4 run is written any more (inputs()).
        return MotoLocationsAnswer::prepare($answer, $bundle->outputSchemas());
    }

    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.locations.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", $schemas),
        ]);
    }

    /**
     * @param  array<string, mixed>  $source  the design source the script pinned
     * @return array<string, mixed> the data of the pinned design answer, once it still matches the hash the script pinned
     */
    public static function pinnedDesign(string $projectId, array $source): array
    {
        $stage = VideoPlanningStage::query()->whereKey($source['design_stage_id'] ?? null)->where('project_id', $projectId)
            ->where('stage', PlanningStageName::YACHT_DESIGN->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->first();

        if ($stage === null || ! hash_equals((string) ($source['design_raw_sha256'] ?? ''), hash('sha256', (string) $stage->raw_response))) {
            throw new RuntimeException('Bản thiết kế mà kịch bản đã ghim không còn hoặc không còn nguyên vẹn.');
        }

        $answer = JsonAnswer::object((string) $stage->raw_response);
        // A legacy design is read as it is; a v3 design by its checkpoints, the way every later step reads the states.
        $data = is_array($answer['data'] ?? null) ? MotoDesignStates::normalize($answer) : null;

        if (! is_array($data) || ! is_array($data['build_states'] ?? null)) {
            throw new RuntimeException('Bản thiết kế mà kịch bản đã ghim không có build_states.');
        }

        return $data;
    }
}
