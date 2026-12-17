<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Script\CheckedWorkflow;
use App\Video\Script\StructureChecked;
use App\Video\Superyacht\Spec\ResolvedPhase;
use App\Video\Superyacht\Support\CanonicalJson;

final class MotoClipPrompt implements CheckedWorkflow, ReleaseBound, StructureChecked
{
    use ChecksJsonStructure;

    /** @var array<string, string> the source ids a shot with an action timeline adds: its steps, its camera path, the operating state it opens and ends in, and what the shot plan assumed for it, word for word */
    private const TIMELINE_SOURCES = [
        'S16' => 'shot.action_timeline',
        'S17' => 'shot.camera.path',
        'S18' => 'shot.operating_start',
        'S19' => 'shot.operating_end',
        'S20' => 'shot.assumptions',
    ];

    /** @var array<string, string> the source ids the seventh and the eighth input add: the composition of the shot, how far it takes each event, the scene it belongs to and the events it plays as the approved script wrote them */
    private const COVERAGE_SOURCES = [
        'S21' => 'shot.composition',
        'S22' => 'shot.event_progress',
        'S23' => 'scene',
        'S24' => 'events',
    ];

    /** @var list<string> the fields of a shot of MotoShots 2.3.0 the seventh input hands on beside the others */
    private const COVERAGE_FIELDS = ['composition', 'event_progress'];

    /** @var list<string> what the seventh input hands on of the scene the shot belongs to, as the shot run pinned it */
    private const SCENE_FIELDS = ['id', 'places', 'set_brief', 'blocking', 'continuity_start', 'continuity_end', 'transition_in'];

    /** @var list<string> what the seventh input hands on of an event the shot plays, word for word from the approved script */
    private const EVENT_FIELDS = ['id', 'action', 'result', 'character_ids', 'design_refs', 'operating_start', 'operating_end'];

    /** @var list<string> the input formats whose payload carries the composition and event progress of the shot, its scene and the events it plays */
    private const SOURCED_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V7, MotoContract::CLIP_PROMPT_INPUT_V8, MotoContract::CLIP_PROMPT_INPUT_V9, MotoContract::CLIP_PROMPT_INPUT_V10, MotoContract::CLIP_PROMPT_INPUT_V11, MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats that read the scene of the shot from the pinned context and hold the coverage to the approved script: the eighth input and every one built on it */
    public const LINKED_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V8, MotoContract::CLIP_PROMPT_INPUT_V9, MotoContract::CLIP_PROMPT_INPUT_V10, MotoContract::CLIP_PROMPT_INPUT_V11, MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats of a design with checkpoints, which tell the clip the checkpoint its end frame shows */
    private const CHECKPOINT_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V9, MotoContract::CLIP_PROMPT_INPUT_V10, MotoContract::CLIP_PROMPT_INPUT_V11, MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats that hand on the conditions of the plate in the picture: the tenth input and every one built on it */
    private const ENVIRONMENT_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V10, MotoContract::CLIP_PROMPT_INPUT_V11, MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats whose conditions of the plate also carry its light and the state of its set (SET_FIELDS): the eleventh input and every one built on it */
    private const SET_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V11, MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats of a clip made under an execution policy: the twelfth input, with the pace and emotion of the scene, the group execution and the timed camera and action lines the check reads */
    private const EXECUTION_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V12, MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the input formats whose group execution also names the model and how it renders (model, render) and, for a clip sent to MAGI-2, the reference video it is sent (reference_video), whose held end the check reads as one timed Hold line: the thirteenth input */
    public const RENDER_FORMATS = [MotoContract::CLIP_PROMPT_INPUT_V13];

    /** @var list<string> the clip plans whose phase revision closes Hold lines: a run written to a revision that pins one of them takes no Hold line when its reference video holds nothing, and its fingerprint pins the capture report of its 3D source */
    public const CLOSED_HOLD_PLANS = [MotoContract::CLIP_PLAN_SCHEMA_V33];

    /** @var list<string> what the eleventh input adds to the conditions of the plate in the picture, as the shot run pinned them from a set design dossier: its light — the sources, the bright and dark areas, how the subject stands against the frame — and the state of its set */
    public const SET_FIELDS = ['light', 'set_state'];

    /** @var array<string, string> the source id the tenth input adds: the conditions of the plate the shot stands on */
    private const ENVIRONMENT_SOURCES = ['S25' => 'environment'];

    /** @var array<string, string> the source id the twelfth input adds: how the clip is made, how long its content and its file are and every image actually sent with its role */
    private const EXECUTION_SOURCES = ['S26' => 'execution'];

    /** @var list<string> the conditions of a plate the tenth input hands on beside the label of its attached image, as the location dossier states them; the ambient sound is for the sound line of the video prompt alone */
    public const CONDITION_FIELDS = ['time_of_day', 'weather', 'atmosphere', 'ambient_sound'];

    /** @var ?string the input format the adapter writes and reads: that of the bound project for a new run, that of a stored run while it is verified; none before either */
    private ?string $inputFormat = null;

    private bool $film = false;

    /** @var bool whether the release of the bound project answers its shot plan with a typed camera (moto-shots-v6 or moto-shots-v8, both handed on as moto-shots-handoff-v2), so the writer is also told how to read camera.path and camera.effects */
    private bool $camera = false;

    public function bind(\App\Models\VideoProject $project): void
    {
        $this->inputFormat = self::inputFormatFor($project);
        $this->film = MotoPipelineRelease::filmShots($project);
        $this->camera = $this->film && MotoPipelineRelease::cameraShots($project);
    }

    /**
     * @param  string  $format  the input format a stored run pinned
     * @return static the adapter reading that format, whatever the release of the project writes now: a stored run is verified under the contract it was written to
     */
    public function reading(string $format): static
    {
        $adapter = clone $this;
        $adapter->inputFormat = $format;

        return $adapter;
    }

    /** @return string the input format a new video prompt of the project is written from: the one the release names in its clip_prompt policy, else the one its shot plan implies, so one prompt revision is read by every shot of the project */
    public static function inputFormatFor(\App\Models\VideoProject $project): string
    {
        $named = MotoPipelineRelease::cinematic($project) ? (MotoPipelineRelease::policy($project, 'clip_prompt')['input_format'] ?? null) : null;

        return match (true) {
            ! MotoPipelineRelease::cinematic($project) => MotoContract::CLIP_PROMPT_INPUT,
            is_string($named) && $named !== '' => $named,
            (MotoPipelineRelease::policy($project, 'shots')['shot_editing_policy'] ?? null) === MotoShotsCheck::COVERAGE => MotoContract::CLIP_PROMPT_INPUT_V7,
            default => MotoContract::CLIP_PROMPT_INPUT_V5,
        };
    }

    public const CONTRACT = 'moto/MotoClipPrompt@1.0.0';

    /** @var string the output contract of a run of the twelfth input: the fields of 1.0.0, described for both ways of making a clip */
    public const CONTRACT_V12 = 'moto/MotoClipPrompt@1.0.1';

    public const CHECK_VERSION = 'moto-clip-prompt-check-v2';

    /** @var string the check of a run of the twelfth input: CHECK_VERSION with the timed camera and action lines held to the shot; a stored run of an earlier input keeps CHECK_VERSION */
    public const CHECK_VERSION_V12 = 'moto-clip-prompt-check-v3';

    /** @var string the check of a run of the thirteenth input: CHECK_VERSION_V12 with, for a clip whose reference video holds its last frame, the one timed Hold line held to that hold */
    public const CHECK_VERSION_V13 = 'moto-clip-prompt-check-v4';

    /** @var string one timed line of a video prompt: Camera, Action or Hold, then [start–end] in seconds with - or – between them and an optional s, then a colon */
    private const TIMED_LINE = '/^\s*(?:[-*•]\s*)?(camera|action|hold)\s*\[\s*([0-9]+(?:\.[0-9]+)?)\s*s?\s*[-–—]\s*([0-9]+(?:\.[0-9]+)?)\s*s?\s*\]\s*:/iu';

    /**
     * @param  ?string  $format  the input format of a run
     * @return string the version of the check that reads a run of that input
     */
    public static function checkVersionFor(?string $format): string
    {
        return match (true) {
            in_array($format, self::RENDER_FORMATS, true) => self::CHECK_VERSION_V13,
            in_array($format, self::EXECUTION_FORMATS, true) => self::CHECK_VERSION_V12,
            default => self::CHECK_VERSION,
        };
    }

    /**
     * @param  ?array<string, mixed>  $execution  the group execution of a run of the thirteenth input
     * @param  bool  $closed  closesHold() of the revision the run is written to
     * @return array{hold?: list<array{0: int, 1: int}>} the spans of the Hold lines the prompt must write: one, from the end of the motion of the reference video to the end of the reference video sent, when it holds its last frame; none at all, so a Hold line is a fault, when the reference video holds nothing (R = T) and either the revision of the run closes Hold lines ($closed, whatever the model) or the source goes as it is through the Omni reference video body; nothing otherwise, which leaves Hold lines unread as the runs of the earlier revisions were checked
     */
    public static function holdLines(?array $execution, bool $closed = false): array
    {
        $reference = is_array($execution['reference_video'] ?? null) ? $execution['reference_video'] : null;

        if ($reference === null) {
            return [];
        }

        if ((int) $reference['hold_ms'] > 0) {
            return ['hold' => [[(int) $reference['motion']['end_ms'], (int) $reference['duration_ms']]]];
        }

        return $closed || ($execution['render']['adapter'] ?? null) === GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION ? ['hold' => []] : [];
    }

    /**
     * @param  array<string, mixed>  $manifest  the manifest of the phase revision a run is written to
     * @return bool whether that revision closes Hold lines: it pins a clip plan of CLOSED_HOLD_PLANS, so a reference video that holds nothing takes no Hold line for any model; a revision that pins an earlier plan keeps the check it was released with
     */
    public static function closesHold(array $manifest): bool
    {
        foreach ((array) ($manifest['schemas'] ?? []) as $schema) {
            if (is_array($schema) && in_array(($schema['key'] ?? '').'@'.($schema['version'] ?? ''), self::CLOSED_HOLD_PLANS, true)) {
                return true;
            }
        }

        return false;
    }

    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNSCORED = 'UNSCORED';

    /** @var list<string> the fields of a stored shot the model reads as the shot itself */
    private const SHOT_FIELDS = ['purpose', 'state', 'reveal', 'camera', 'action', 'result', 'end_frame', 'people', 'work_items'];

    /** @var list<string> the fields of the motorcycle as a whole the model reads */
    private const MOTORCYCLE_FIELDS = ['name', 'silhouette', 'palette', 'materials'];

    /** @var array<string, string> the source id of every group of the payload and the path of the field it names */
    private const SOURCES = [
        'S01' => 'opening.first_frame',
        'S02' => 'opening.keyframe',
        'S03' => 'shot.camera',
        'S04' => 'shot.action',
        'S05' => 'shot.result',
        'S06' => 'shot.end_frame',
        'S07' => 'timing',
        'S08' => 'operating',
        'S09' => 'continuity',
        'S10' => 'characters',
        'S11' => 'shot.work_items',
        'S12' => 'shot.configurations',
        'S13' => 'design_context',
        'S14' => 'sound_policy',
        'S15' => 'opening.images',
    ];

    /** @var list<string> what the model reads of a reference image beside its label: what it is for and what of it the shot uses. For a person: either the cell of the look the shot uses (cell_code, cell_row, cell_column, items), or reference_mode identity_master with the cells the whole master holds (master_cells) and items as the source states them, null when nothing says; protection_source says whether the source stated them */
    private const IMAGE_FIELDS = ['kind', 'role', 'usage', 'target', 'parts', 'title', 'character', 'view', 'cell_code', 'cell_row', 'cell_column', 'reference_mode', 'items', 'protection_source', 'master_cells'];

    /**
     * @param  array<string, mixed>  $audio  the sound policy of the clip flow as config gives it
     * @return ?array{policy: string, prefix: string, closing: list<string>} the policy every video prompt follows: one line that starts with the prefix, names the sounds of the shot and ends with the closing sentences; null when config does not give one in that shape
     */
    public static function soundPolicy(array $audio): ?array
    {
        $policy = $audio['policy'] ?? null;
        $prefix = $audio['prefix'] ?? null;
        $closing = $audio['closing'] ?? null;

        if (! is_string($policy) || preg_match('/^[a-z][a-z0-9_]*$/', $policy) !== 1 || ! is_string($prefix) || preg_match('/^\S.*:$/', $prefix) !== 1
            || ! is_array($closing) || $closing === [] || ! array_is_list($closing) || array_filter($closing, static fn (mixed $sentence): bool => ! is_string($sentence) || trim($sentence) === '' || trim($sentence) !== $sentence) !== []) {
            return null;
        }

        return ['policy' => $policy, 'prefix' => $prefix, 'closing' => $closing];
    }

    public function format(): string
    {
        return MotoContract::CLIP_PROMPT_FORMAT;
    }

    public function inputsVersion(): string
    {
        return $this->inputFormat ?? MotoContract::CLIP_PROMPT_INPUT;
    }

    public function checkVersion(): string
    {
        return self::checkVersionFor($this->inputsVersion());
    }

    /** @return array{execution: string, model: string, effort: string, max_tokens: int, timeout_seconds: int, schema_heading: string, image_max_edge: int, image_max_bytes: int, image_jpeg_quality: int, estimate_output_tokens: int, max_prompt_chars: int} */
    public function settings(): array
    {
        $config = (array) config('video.moto.clip_prompt');

        return [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'schema_heading' => (string) $config['schema_heading'],
            'image_max_edge' => (int) $config['image_max_edge'],
            'image_max_bytes' => (int) $config['image_max_bytes'],
            'image_jpeg_quality' => (int) $config['image_jpeg_quality'],
            'estimate_output_tokens' => (int) $config['estimate_output_tokens'],
            'max_prompt_chars' => (int) $config['max_prompt_chars'],
        ];
    }

    /**
     * @param  list<string>  $parts
     * @param  list<array<string, mixed>>  $schemas
     * @return string the phase text and the schema of the answer only; the clip plan the same phase pins is no part of what the model reads
     */
    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.clip_prompt.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...($this->film ? [$this->camera ? MotoShotFilmPrompt::CLIP_RULES_CAMERA : MotoShotFilmPrompt::CLIP_RULES] : []),
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", self::own($schemas)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved plan
     * @param  array<string, mixed>  $pinned  the check context pinned with the shot run
     * @return array{completed_before_shot?: array{event_ids: list<string>, work: list<array{id: string, part: string, operation: string, parts: array<string, array{location: string, status: string}>}>}} for a shot that follows a gap of an edited plan, the events and the work the plan left outside the picture before its first frame, each work item with where it left its parts: the state the take opens on, kept apart from the action of the take; nothing for any other shot
     */
    private static function completedBefore(array $shot, array $pinned): array
    {
        $gaps = array_values((array) ($shot['omitted_before'] ?? []));

        if ($gaps === []) {
            return [];
        }

        $items = (array) ($pinned['work']['items'] ?? []);

        return ['completed_before_shot' => [
            'event_ids' => array_values(array_map('strval', array_merge([], ...array_column($gaps, 'event_ids')))),
            'work' => array_values(array_map(static fn (string $key): array => [
                'id' => $key,
                'part' => (string) ($items[$key]['part'] ?? ''),
                'operation' => (string) ($items[$key]['operation'] ?? ''),
                'parts' => array_map(static fn (array $place): array => ['location' => (string) $place['end'], 'status' => (string) $place['end_status']], (array) ($items[$key]['parts'] ?? [])),
            ], array_map('strval', array_merge([], ...array_column($gaps, 'work_ids'))))),
        ]];
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved plan
     * @param  array<string, mixed>  $pinned  the check context pinned with the shot run: its configurations and limits, and for a plan made from a location dossier the conditions of each plate (plate_conditions), which the tenth input hands on as environment. The conditions are those of the plate in the picture, so the image and its conditions never name two plates: the plate whose image is attached (environment.image names that image), whatever plate the shot plan named; with no image of the place attached to a clip made from references, the plate the shot plan names; for a clip made from a keyframe, under the inputs before the twelfth, whose step is not told the plate, none; under the twelfth, the plate the approved keyframe was rendered on ($opening['plate']), so the light, the state of the set and the ambient sound no picture shows still reach the writer. Every value is null when that plate pinned no conditions. The eleventh input hands on the same conditions with the light of that plate and the state of its set (SET_FIELDS), as a shot run made from a set design dossier pinned them
     * @param  array<string, mixed>  $design  the data of the design the script was written from
     * @param  array<string, mixed>  $script  the data of the approved script
     * @param  array{mode: string, keyframe: ?array<string, mixed>, images: list<array<string, mixed>>, plate?: ?array{background: string, artifact_id: string, sha256: string, image_id: string}}  $opening  how the clip is made: from the approved keyframe of the shot as the clip flow pins it, which is Image 1, or from the reference images it sends, Image 1 onwards in their order; plate, read under the twelfth input alone, is the plate that keyframe stands on as its own render pinned it (MotoClipSourceService::plateOf()), null when its render sent no image of a place
     * @param  array{policy: string, prefix: string, closing: list<string>}  $sound  soundPolicy() of the clip flow
     * @param  ?array{motion_method: string, input_mode: string, content_duration_ms: int, source_duration_ms: int, used: array{start_ms: int, duration_ms: int}, aspect_ratio: string, images: list<array{image: string, send_as: string, artifact_id: string, sha256: string}>, source_video?: array{send_as: string, render_id: string, sha256: string, duration_ms: ?int, width: ?int, height: ?int, fps: ?int}}  $execution  under the twelfth input, how the clip is made as its settings and the execution policy decide it: the way it moves and what it opens from, the length of the content, of the file the model renders and of the part the film keeps, the frame of the film and every image actually sent with its role; for the input video_3d also source_video, the 3D motion reference video the model edits, which execution then carries; the earlier inputs take none
     * @param  bool  $holdClosed  closesHold() of the revision the run is written to: it reaches the check alone (holdLines()), never the payload
     * @return array{payload: array<string, mixed>, context: array<string, mixed>} what the model reads to write the video prompt of the shot, from the records of the shot alone with a source id for every group, and what the check reads back. The twelfth input is the eleventh with the pace and the emotion of the scene as the shot run pinned it, the group execution and, for the check, the times of every camera segment and action step its timed lines must give
     *
     * @throws \RuntimeException under the eighth input, when the pinned context does not hold the scene of the shot or its coverage names an event the approved script does not have: the link is broken, so no model is called; under the twelfth, when no execution is given
     */
    public static function inputs(array $shot, array $pinned, array $design, array $script, array $opening, array $sound, string $fingerprint, int $maxPromptChars, ?string $format = null, ?array $execution = null, bool $holdClosed = false): array
    {
        if (MotoShotFilmSource::isShot($shot)) {
            return MotoShotFilmPrompt::clip($shot, $pinned, $opening, $sound, $fingerprint, $maxPromptChars, $format ?? MotoContract::CLIP_PROMPT_INPUT_V12, $execution, $holdClosed);
        }

        $eighth = in_array($format, self::LINKED_FORMATS, true);
        $seventh = in_array($format, self::SOURCED_FORMATS, true);
        $tenth = in_array($format, self::ENVIRONMENT_FORMATS, true);
        $twelfth = in_array($format, self::EXECUTION_FORMATS, true);
        $conditionFields = [...self::CONDITION_FIELDS, ...(in_array($format, self::SET_FORMATS, true) ? self::SET_FIELDS : [])];

        if ($twelfth && $execution === null) {
            throw new \RuntimeException("Shot {$shot['id']} chưa có lựa chọn thực thi clip cho đầu vào {$format} — không gọi model.");
        }
        $keyframe = $opening['keyframe'] ?? null;
        $configurations = array_column((array) ($pinned['configurations'] ?? []), null, 'id');
        $partIds = MotoKeyframePrompt::partIds($shot, $configurations);
        $designParts = array_column((array) ($design['parts'] ?? []), null, 'id');
        $named = array_values(array_unique([...$partIds, ...array_values(array_filter(array_map(static fn (string $id): ?string => $designParts[$id]['parent'] ?? null, $partIds), 'is_string'))]));
        $beatIds = array_values(array_unique(array_map(static fn (array $item): string => (string) $item['beat'], (array) ($shot['coverage'] ?? []))));
        $beats = array_values(array_filter((array) ($script['beats'] ?? []), static fn (array $beat): bool => in_array($beat['id'] ?? null, $beatIds, true)));
        $timeline = isset($shot['action_timeline']);
        $characters = $timeline ? array_column((array) ($script['characters'] ?? []), 'description', 'id') : (array) ($script['characters'] ?? []);
        $limits = array_values(array_filter((array) ($pinned['limits'] ?? []), static fn (array $limit): bool => in_array($limit['id'] ?? null, (array) ($shot['limits'] ?? []), true)));
        $records = static fn (array $ids): array => array_values(array_filter(array_map(static fn (string $id): ?array => $configurations[$id] ?? null, array_map('strval', $ids))));
        $shotFields = array_intersect_key($shot, array_flip([...self::SHOT_FIELDS, ...($timeline ? ['action_timeline', 'operating_start', 'operating_end', 'cards', 'assumptions'] : [])]));
        $shotFields += $seventh ? array_map(static fn (string $field): mixed => $shot[$field] ?? null, array_combine(self::COVERAGE_FIELDS, self::COVERAGE_FIELDS)) : [];
        $siblings = array_values(array_filter((array) ($pinned['shot_order'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['scene'] ?? null) === ($shot['scene'] ?? null)));
        $scene = collect((array) ($pinned['scenes'] ?? []))->firstWhere('id', $shot['scene'] ?? null);

        if ($eighth && ! is_array($scene)) {
            throw new \RuntimeException("Shot {$shot['id']} không có scene của nó trong ngữ cảnh đã ghim — liên kết nguồn hỏng, không gọi model.");
        }

        $whole = ($shot['reveal'] ?? null) === 'whole';
        $themed = $timeline ? [
            'markings' => array_values(array_filter((array) ($design['motorcycle']['markings'] ?? []), static fn (array $marking): bool => $whole || in_array($marking['part'] ?? null, $named, true))),
            'identity_rules' => array_values(array_filter((array) ($design['identity_rules'] ?? []), static fn (array $rule): bool => $whole || in_array('MOTORCYCLE', (array) ($rule['scope'] ?? []), true) || array_intersect([...(array) ($rule['scope'] ?? []), ...(array) ($rule['refs'] ?? [])], $named) !== [])),
            'features' => array_values(array_map(static fn (array $feature): array => array_intersect_key($feature, array_flip(['id', 'name', 'parts', 'visible_expression', 'effect', 'modes', 'use_sequence'])), array_filter((array) ($design['features'] ?? []), static fn (array $feature): bool => $whole || array_intersect((array) ($feature['parts'] ?? []), $named) !== []))),
        ] : [];
        $sourceMap = self::SOURCES + ($timeline ? self::TIMELINE_SOURCES : []) + ($seventh ? self::COVERAGE_SOURCES : []) + ($tenth ? self::ENVIRONMENT_SOURCES : []) + ($twelfth ? self::EXECUTION_SOURCES : []);
        $sent = collect((array) ($opening['images'] ?? []))->first(static fn (mixed $image): bool => is_array($image) && ($image['kind'] ?? null) === 'environment');
        $attached = is_array($sent) && is_string($sent['target'] ?? null) && $sent['target'] !== '' ? $sent['target'] : null;
        $planned = ($shot['environment']['mode'] ?? null) === 'background' && is_string($shot['environment']['background'] ?? null) ? $shot['environment']['background'] : null;
        $held = $twelfth && is_string($opening['plate']['background'] ?? null) && $opening['plate']['background'] !== '' ? $opening['plate']['background'] : null;
        $standing = match (true) {
            is_array($sent) => $attached,
            $keyframe === null => $planned,
            default => $held,
        };
        $plate = $standing === null ? null : ($pinned['plate_conditions'][$standing] ?? null);
        $shotFields['parts'] = array_map(static fn (array $item): array => $item + ['name' => $designParts[$item['part']]['name'] ?? null], (array) ($shot['parts'] ?? []));
        $shotFields['configurations'] = ['start' => $records((array) ($shot['configurations']['start'] ?? [])), 'end' => $records((array) ($shot['configurations']['end'] ?? []))];

        $payload = [
            'input_format' => $format ?? ($timeline ? MotoContract::CLIP_PROMPT_INPUT_V5 : MotoContract::CLIP_PROMPT_INPUT),
            'shot_id' => (string) $shot['id'],
            'source_fingerprint' => $fingerprint,
            'input_mode' => (string) $opening['mode'],
            'opening' => [
                'first_frame' => $shot['first_frame'] ?? null,
                'keyframe' => $keyframe === null ? null : ['image' => 'Image 1', 'artifact_id' => (string) $keyframe['artifact_id'], 'sha256' => (string) $keyframe['sha256']],
                'images' => array_values(array_map(static fn (array $image): array => ['image' => 'Image '.((int) $image['position'] + 1), 'name' => (string) ($image['image_code'] ?? '')]
                    + array_intersect_key($image, array_flip(self::IMAGE_FIELDS)), (array) ($opening['images'] ?? []))),
            ],
            'shot' => $shotFields,
            'timing' => [
                'render_duration_ms' => (int) $shot['render_duration_ms'],
                'used_start_ms' => (int) $shot['used_start_ms'],
                'used_duration_ms' => (int) $shot['used_duration_ms'],
                'coverage' => array_values(array_map(static fn (array $item): array => array_intersect_key($item, array_flip($timeline ? ['beat', 'event_ids'] : ['beat', 'used_duration_ms', 'result_at_ms'])), (array) ($shot['coverage'] ?? []))),
            ],
            'design_context' => $themed + [
                'motorcycle' => array_intersect_key((array) ($design['motorcycle'] ?? []), array_flip(self::MOTORCYCLE_FIELDS)),
                'build_state' => collect((array) ($design['build_states'] ?? []))->firstWhere('id', $shot['state'] ?? null),
            ] + (in_array($format, self::CHECKPOINT_FORMATS, true)
                // A shot of a v3 design opens on one checkpoint and may end on a later one: the clip is told both.
                ? ['build_state_end' => collect((array) ($design['build_states'] ?? []))->firstWhere('id', $shot['checkpoint_end'] ?? $shot['state'] ?? null)]
                : []) + [
                'parts' => array_values(array_map(static fn (array $part): array => array_diff_key($part, ['points' => true]), array_filter($designParts, static fn (array $part): bool => in_array($part['id'], $named, true)))),
                'connections' => array_values(array_filter((array) ($design['connections'] ?? []), static fn (array $connection): bool => array_intersect((array) ($connection['between'] ?? []), $partIds) !== [])),
                'limits' => $limits,
            ],
            'operating' => array_values(array_map(static fn (array $beat): array => ['beat' => (string) $beat['id'], 'situation' => $beat['situation'] ?? null], $beats)),
            'continuity' => [
                'carried_from' => $shot['carried_from'] ?? null,
                'changes' => array_values((array) ($shot['continuity']['changes'] ?? [])),
                'carries' => array_values((array) ($shot['continuity']['carries'] ?? [])),
                'link' => $shot['links'] ?? null,
            ] + self::completedBefore($shot, $pinned),
            'characters' => array_map(static fn (array $person): array => [
                'character' => (string) $person['character'],
                'view' => $person['view'] ?? null,
            ] + ($timeline ? array_intersect_key($person, array_flip(['framing', 'face_visibility'])) : []) + [
                'description' => $characters[$person['character']] ?? null,
            ], (array) ($shot['people'] ?? [])),
            'sound_policy' => $sound,
        ] + ($seventh ? ['scene' => is_array($scene) ? array_intersect_key($scene, array_flip(self::SCENE_FIELDS)) + [
            'shot_position' => ($at = array_search($shot['id'], array_column($siblings, 'id'), true)) === false ? null : $at + 1,
            'shot_count' => $siblings === [] ? null : count($siblings),
        ] + ($twelfth ? self::staging($shot, $pinned) : []) : null, 'events' => self::events($shot, $beats, $eighth)] : [])
            + ($tenth ? ['environment' => ['image' => is_array($sent) ? 'Image '.((int) $sent['position'] + 1) : null]
                + array_map(static fn (string $field): mixed => is_array($plate) ? ($plate[$field] ?? null) : null, array_combine($conditionFields, $conditionFields))] : [])
            + ($twelfth ? ['execution' => [
                'motion_method' => (string) $execution['motion_method'],
                'input_mode' => (string) $execution['input_mode'],
                'content_duration_ms' => (int) $execution['content_duration_ms'],
                'source_duration_ms' => (int) $execution['source_duration_ms'],
                'used' => ['start_ms' => (int) $execution['used']['start_ms'], 'duration_ms' => (int) $execution['used']['duration_ms']],
                'frame' => ['aspect_ratio' => (string) $execution['aspect_ratio']],
                'images' => array_values(array_map(static fn (array $image): array => array_intersect_key($image, array_flip(['image', 'send_as', 'artifact_id', 'sha256'])), (array) $execution['images'])),
            ] + (is_array($execution['source_video'] ?? null) ? ['source_video' => array_intersect_key($execution['source_video'], array_flip(['send_as', 'render_id', 'sha256', 'duration_ms', 'width', 'height', 'fps']))] : [])
                + (in_array($format, self::RENDER_FORMATS, true) ? array_intersect_key($execution, array_flip(['model', 'render', 'reference_video'])) : [])] : []);

        foreach ($eighth ? $sourceMap : [] as $path) {
            if (! \Illuminate\Support\Arr::has($payload, $path)) {
                data_set($payload, $path, null);
            }
        }

        $payload['sources'] = array_map(static fn (string $path): array => $eighth ? ['path' => $path] : ['path' => $path, 'value' => data_get($payload, $path)], $sourceMap);
        $internal = [
            (string) $shot['id'],
            (string) ($shot['scene'] ?? ''),
            (string) ($shot['state'] ?? ''),
            ...$beatIds,
            ...$named,
            ...array_map('strval', [...(array) ($shot['configurations']['start'] ?? []), ...(array) ($shot['configurations']['end'] ?? [])]),
            ...array_map('strval', array_column((array) ($shot['work_items'] ?? []), 'id')),
            ...array_map('strval', (array) ($payload['continuity']['completed_before_shot']['event_ids'] ?? [])),
            ...array_map('strval', array_column((array) ($payload['continuity']['completed_before_shot']['work'] ?? []), 'id')),
            ...array_map('strval', array_column($limits, 'id')),
            ...array_map('strval', array_filter(array_column((array) ($opening['images'] ?? []), 'cell_code'), 'is_string')),
            ...array_keys($sourceMap),
            ...($timeline ? [
                ...array_merge([], ...array_map(static fn (array $item): array => array_map('strval', (array) ($item['event_ids'] ?? [])), (array) ($shot['coverage'] ?? []))),
                ...array_map('strval', array_column((array) $shot['action_timeline'], 'id')),
                ...array_map('strval', array_column((array) ($shot['camera']['path'] ?? []), 'id')),
                ...array_map('strval', array_column((array) ($shot['people'] ?? []), 'character')),
                ...array_map('strval', array_column((array) ($shot['placed_cards'] ?? []), 'card')),
                ...array_map('strval', array_column((array) ($design['participant_roles'] ?? []), 'id')),
            ] : []),
            ...($seventh ? [
                ...array_map('strval', array_merge([], ...array_map(static fn (array $event): array => array_filter((array) ($event['design_refs'] ?? []), 'is_string'), (array) $payload['events']))),
                ...array_map('strval', (array) ($payload['scene']['places'] ?? [])),
            ] : []),
        ];
        $internal = array_values(array_unique(array_filter($internal, static fn (string $id): bool => $id !== '')));

        if ($timeline) {
            $payload['forbidden_prompt_ids'] = $internal;
        }

        return [
            'payload' => $payload,
            'context' => [
                'format' => MotoContract::CLIP_PROMPT_FORMAT,
                'shot_id' => (string) $shot['id'],
                'source_fingerprint' => $fingerprint,
                'source_ids' => array_keys($sourceMap),
                'internal_ids' => $internal,
                'sound_policy' => $sound,
                'max_prompt_chars' => $maxPromptChars,
            ] + ($twelfth ? [
                'input_format' => $format,
                'timing_lines' => [
                    'camera' => array_values(array_map(static fn (array $segment): array => [(int) ($segment['start_ms'] ?? 0), (int) ($segment['end_ms'] ?? 0)], array_filter((array) ($shot['camera']['path'] ?? []), 'is_array'))),
                    'action' => array_values(array_map(static fn (array $step): array => [(int) ($step['start_ms'] ?? 0), (int) ($step['end_ms'] ?? 0)], array_filter((array) ($shot['action_timeline'] ?? []), 'is_array'))),
                ] + (in_array($format, self::RENDER_FORMATS, true) ? self::holdLines($execution, $holdClosed) : []),
            ] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot
     * @param  array<string, mixed>  $pinned  the check context pinned with the shot run, whose input holds the scenes as the shot step was handed them
     * @return array{pace: ?string, emotion: ?array{start: ?string, end: ?string}} the pace of the scene of the shot and the emotion it opens and ends on, word for word as the shot run pinned them; null for what that run does not hold
     */
    private static function staging(array $shot, array $pinned): array
    {
        $scene = collect((array) ($pinned['input']['scenes'] ?? []))->first(static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === ($shot['scene'] ?? null));
        $emotion = is_array($scene) && is_array($scene['emotion'] ?? null) ? $scene['emotion'] : null;

        return [
            'pace' => is_array($scene) && is_string($scene['pace'] ?? null) ? $scene['pace'] : null,
            'emotion' => $emotion === null ? null : ['start' => is_string($emotion['start'] ?? null) ? $emotion['start'] : null, 'end' => is_string($emotion['end'] ?? null) ? $emotion['end'] : null],
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot
     * @param  list<array<string, mixed>>  $beats  the beats of the approved script the shot covers
     * @param  bool  $strict  the eighth input: an event the script does not have stops the run, and an event the coverage names twice is given once
     * @return list<array<string, mixed>> every event the shot plays, in the order it covers them: its beat, the record of the event as the approved script wrote it and how far this shot takes it, null when the shot plan does not say; under the seventh input an event the script does not have is left out. Code never writes an event
     *
     * @throws \RuntimeException when strict and the coverage names a beat or an event the approved script does not have
     */
    private static function events(array $shot, array $beats, bool $strict = false): array
    {
        $beats = array_column($beats, null, 'id');
        $phases = array_column((array) ($shot['event_progress'] ?? []), 'phase', 'event_id');
        $events = [];
        $given = [];

        foreach ((array) ($shot['coverage'] ?? []) as $item) {
            $beat = (string) $item['beat'];
            $own = array_column((array) ($beats[$beat]['events'] ?? []), null, 'id');

            foreach (array_map('strval', (array) ($item['event_ids'] ?? [])) as $id) {
                if (! is_array($own[$id] ?? null)) {
                    if ($strict) {
                        throw new \RuntimeException("Shot {$shot['id']} phủ sự kiện {$id} của {$beat}, nhưng kịch bản đã duyệt không có sự kiện này — liên kết nguồn hỏng, không gọi model.");
                    }

                    continue;
                }

                if ($strict && isset($given["{$beat}/{$id}"])) {
                    continue;
                }

                $given["{$beat}/{$id}"] = true;
                $events[] = ['beat' => $beat] + array_intersect_key($own[$id], array_flip(self::EVENT_FIELDS)) + ['progress' => $phases[$id] ?? null];
            }
        }

        return $events;
    }

    /** The answer is held to its own schema alone among those the run pinned. */
    protected function answerSchemas(ResolvedPhase $bundle): array
    {
        return self::own($bundle->outputSchemas());
    }

    public function check(?array $response, array $context, array $schema): array
    {
        $version = self::checkVersionFor(is_string($context['input_format'] ?? null) ? $context['input_format'] : null);

        if ($response === null) {
            return self::result(self::UNSCORED, null, 'Phản hồi không đọc được JSON.', version: $version);
        }

        if (($response['format'] ?? null) !== MotoContract::CLIP_PROMPT_FORMAT) {
            return self::result(self::UNSCORED, null, 'Phản hồi không theo định dạng '.MotoContract::CLIP_PROMPT_FORMAT.'.', version: $version);
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;

        if ($schema !== []) {
            return self::result(self::FAIL, $status, null, array_map(static fn (array $violation): string => trim($violation['path'].' '.$violation['message']), $schema), version: $version);
        }

        if ($status === 'fail') {
            return self::result(self::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? [])), version: $version);
        }

        $issues = [];

        foreach (['project_id', 'prompt_version', 'shot_id', 'source_fingerprint'] as $key) {
            if (($response[$key] ?? null) !== ($context[$key] ?? null)) {
                $issues[] = Finding::blocking('MotoClipPrompt.check.1', "{$key} của phản hồi không khớp yêu cầu.");
            }
        }

        $cited = (array) $response['source_refs'];

        foreach ([...(array) $response['gaps'], ...(array) $response['conflicts']] as $item) {
            $cited = [...$cited, ...(array) ($item['source_refs'] ?? [])];
        }

        $unknown = array_values(array_unique(array_diff($cited, (array) $context['source_ids'])));

        if ($unknown !== []) {
            $issues[] = Finding::requirement('MotoClipPrompt.check.2', 'Mã nguồn không có trong đầu vào: '.implode(', ', $unknown).'.');
        }

        $prompt = (string) $response['video_prompt'];

        if ($prompt !== '') {
            $issues = is_array($context['sound_policy'] ?? null)
                // How the sound is written is a judgement of the content: shown, never a failure.
                ? [...$issues, ...Finding::each(MotoCheckRules::NOTE, 'MotoClipPrompt.soundProblems', self::soundProblems($prompt, $context['sound_policy']))]
                : [...$issues, Finding::note('MotoClipPrompt.soundPolicy.legacy', 'Lượt này viết theo chính sách âm thanh cũ, trước dòng "Sound design:" — viết lại prompt video.')];
            $leaked = array_values(array_filter((array) $context['internal_ids'], static fn (string $id): bool => preg_match('/(?<![A-Za-z0-9_])'.preg_quote($id, '/').'(?![A-Za-z0-9_])/', $prompt) === 1));

            if ($leaked !== []) {
                $issues[] = Finding::note('MotoClipPrompt.check.3', 'Prompt có mã nội bộ '.implode(', ', $leaked).' — model video không biết mã này; viết lại bằng tên mô tả.');
            }

            if (mb_strlen($prompt) > (int) $context['max_prompt_chars']) {
                $issues[] = Finding::requirement('MotoClipPrompt.check.4', 'Prompt dài '.mb_strlen($prompt).' ký tự, vượt giới hạn '.$context['max_prompt_chars'].'.');
            }

            if (is_array($context['timing_lines'] ?? null)) {
                $issues = [...$issues, ...Finding::each(MotoCheckRules::USE, 'MotoClipPrompt.timingProblems', self::timingProblems($prompt, $context['timing_lines']))];
            }
        }

        $warnings = [
            ...array_map(static fn (array $gap): string => 'Thiếu dữ kiện: '.$gap['missing'].' — '.$gap['reason'], (array) $response['gaps']),
            ...array_map(static fn (array $conflict): string => 'Mâu thuẫn ('.implode(' / ', (array) $conflict['source_refs']).'): '.$conflict['reason'], (array) $response['conflicts']),
        ];

        return self::result($issues === [] ? self::PASS : self::FAIL, $status, null, [], $issues, $warnings, $version);
    }

    /**
     * @param  array{camera: list<array{0: int, 1: int}>, action: list<array{0: int, 1: int}>, hold?: list<array{0: int, 1: int}>}  $expected  the start and end of every camera segment and every action step of the shot, in their order, in milliseconds, and under the thirteenth input the held end of its reference video (holdLines())
     * @return list<string> where the timed lines of the prompt differ from the shot: the lines "Camera [a–b s]:" and "Action [a–b s]:" are read apart, each group held to its own spans by number, order and times turned into whole milliseconds; "1", "1.0" and "1.000", "-" and "–", and an s after either number read alike. The lines "Hold [a–b s]:" are read only when the expected spans hold the group hold. Only the times are read, never the words of a line
     */
    public static function timingProblems(string $prompt, array $expected): array
    {
        $found = ['camera' => [], 'action' => [], 'hold' => []];

        foreach (preg_split('/\R/u', $prompt) ?: [] as $line) {
            if (preg_match(self::TIMED_LINE, $line, $match) === 1) {
                $start = self::milliseconds($match[2]);
                $end = self::milliseconds($match[3]);
                $found[strtolower($match[1])][] = $start === null || $end === null ? null : [$start, $end];
            }
        }

        $problems = [];

        $groups = ['camera' => ['Camera', 'đoạn camera'], 'action' => ['Action', 'bước hành động']] + (array_key_exists('hold', $expected) ? ['hold' => ['Hold', 'đoạn giữ khung cuối']] : []);

        foreach ($groups as $group => [$label, $unit]) {
            $wanted = array_values(array_map(static fn (array $span): array => [(int) $span[0], (int) $span[1]], (array) ($expected[$group] ?? [])));
            $written = $found[$group];

            if (count($written) !== count($wanted)) {
                $problems[] = 'Prompt có '.count($written).' dòng "'.$label.' [a–b s]:", shot có '.count($wanted).' '.$unit.' ('.implode(', ', array_map(self::span(...), $wanted)).') — mỗi '.$unit.' một dòng, đúng thứ tự.';

                continue;
            }

            foreach ($wanted as $index => $span) {
                if ($written[$index] !== $span) {
                    $problems[] = 'Dòng "'.$label.'" thứ '.($index + 1).' ghi '.($written[$index] === null ? 'mốc không quy được về millisecond nguyên' : self::span($written[$index])).', shot cho '.self::span($span).'.';
                }
            }
        }

        return $problems;
    }

    /** @return ?int seconds written with a dot, such as 1, 1.0 or 1.25, as whole milliseconds; null when they hold a part of a millisecond */
    private static function milliseconds(string $seconds): ?int
    {
        [$whole, $fraction] = array_pad(explode('.', $seconds, 2), 2, '');
        $fraction = rtrim($fraction, '0');

        return strlen($fraction) > 3 ? null : (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
    }

    /** @param  array{0: int, 1: int}  $span */
    private static function span(array $span): string
    {
        return self::secondsOf($span[0]).'–'.self::secondsOf($span[1]).' s';
    }

    private static function secondsOf(int $ms): string
    {
        return rtrim(rtrim(number_format($ms / 1000, 3, '.', ''), '0'), '.');
    }

    /** @return array{video_prompt: string, prompt_sha256: string} the prompt as the model wrote it, word for word, with its hash */
    public function derive(array $document, array $context): array
    {
        $prompt = (string) ($document['video_prompt'] ?? '');

        return ['video_prompt' => $prompt, 'prompt_sha256' => CanonicalJson::hashString($prompt)];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  string  $contract  ScriptEvaluation::contract() of the pinned bundle
     */
    public function contextProblem(array $context, string $contract): ?string
    {
        $expected = in_array($context['input_format'] ?? null, self::EXECUTION_FORMATS, true) ? self::CONTRACT_V12 : self::CONTRACT;

        if (! str_starts_with($contract, $expected.'#')) {
            return "hợp đồng đầu ra là {$contract}; code kiểm Phase 10 cho {$expected}.";
        }

        return ($context['shot_id'] ?? '') === '' ? 'không có shot để viết prompt.' : null;
    }

    /**
     * @param  array<string, mixed>  $sound  the sound policy the run was written to
     * @return list<string> what breaks the shape of the sound line: one line of its own that starts with the prefix, describes something and ends with the closing sentences; the sounds it names are never judged
     */
    private static function soundProblems(string $prompt, array $sound): array
    {
        $prefix = (string) ($sound['prefix'] ?? '');
        $closing = implode(' ', array_map('strval', (array) ($sound['closing'] ?? [])));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $prompt) ?: []), static fn (string $line): bool => $prefix !== '' && str_starts_with($line, $prefix)));

        if (count($lines) !== 1) {
            return ['Dòng "'.$prefix.' …" phải đứng riêng một dòng, đúng một lần — prompt có '.count($lines).' dòng.'];
        }

        if ($closing === '' || ! str_ends_with($lines[0], $closing)) {
            return ['Dòng "'.$prefix.' …" phải kết thúc bằng "'.$closing.'".'];
        }

        return trim(substr($lines[0], strlen($prefix), strlen($lines[0]) - strlen($prefix) - strlen($closing))) === ''
            ? ['Dòng "'.$prefix.' …" chưa tả âm thanh nào trước "'.$closing.'".']
            : [];
    }

    /**
     * @param  array<string, mixed>  $check  check()
     * @return bool whether a checked answer can be approved and sent: it passed every check, and the model either gave it freely or held it back with notes for the person who approves — a gap, a conflict — which that person reads and accepts when approving. An answer the model marked as failed is never usable
     */
    public static function usable(array $check): bool
    {
        return MotoCheckRules::usable($check) && in_array($check['status'] ?? null, ['ok', 'needs_review'], true);
    }

    /**
     * @param  list<array<string, mixed>>  $schemas
     * @return list<array<string, mixed>> the schema of the answer among the output schemas the phase pins
     */
    private static function own(array $schemas): array
    {
        return array_values(array_filter($schemas, static fn (array $schema): bool => str_starts_with((string) $schema['label'], 'moto/MotoClipPrompt@')));
    }

    /**
     * @param  list<string>  $schema
     * @param  list<string>  $issues
     * @param  list<string>  $warnings
     * @param  string  $version  the version of the check that read the run, checkVersionFor() of its input
     * @return array{version: string, format: string, verdict: string, status: ?string, error: ?string, schema: list<string>, issues: list<string>, warnings: list<string>, judge: string}
     */
    private static function result(string $verdict, ?string $status, ?string $error, array $schema = [], array $issues = [], array $warnings = [], string $version = self::CHECK_VERSION): array
    {
        return [
            'version' => $version,
            'format' => MotoContract::CLIP_PROMPT_FORMAT,
            'verdict' => $verdict,
            'status' => $status,
            'error' => $error,
            'schema' => $schema,
            ...Finding::fields($issues, $warnings),
            'judge' => 'not_run',
        ];
    }
}
