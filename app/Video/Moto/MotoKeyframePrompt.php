<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Script\CheckedWorkflow;
use App\Video\Script\StructureChecked;
use App\Video\Superyacht\Support\CanonicalJson;

final class MotoKeyframePrompt implements CheckedWorkflow, ReleaseBound, StructureChecked
{
    use ChecksJsonStructure;

    public const CONTRACT = 'moto/MotoKeyframePrompt@1.0.2';

    /** @var list<string> every output contract this check reads: the current one, and the ones earlier runs were written to, whose fields are the same */
    public const CONTRACTS = ['moto/MotoKeyframePrompt@1.0.0', 'moto/MotoKeyframePrompt@1.0.1', self::CONTRACT];

    /** @var list<string> the input formats this code prepares: the one a release names or the fifth for a new run, and every earlier one for a stored run that pinned it */
    public const INPUT_FORMATS = [MotoContract::KEYFRAME_PROMPT_INPUT_V4, MotoContract::KEYFRAME_PROMPT_INPUT, MotoContract::KEYFRAME_PROMPT_INPUT_V6];

    public const COMPOSE = 'compose';

    public const EDIT = 'edit';

    /** @var list<string> what a person may name as wrong in a candidate they ask to edit: the identity of the motorcycle, a part or a person, the geometry and proportions, the build or operating state, a person and what they touch, the set and its objects, the light and the materials, and the camera and composition */
    public const FAULTS = ['identity', 'geometry', 'state', 'people', 'set', 'lighting', 'camera'];

    /** @var list<string> what a fault of an edit may point at, each by an id of the shot */
    public const TARGET_TYPES = ['part', 'character', 'background'];

    public const NOTE_MAX_CHARS = 300;

    /** @var list<string> the fields of a background the sixth input hands on as the shot plan pinned them; the set design stays with the record of its place */
    private const BACKGROUND_FIELDS = ['location', 'composition', 'subject_zone', 'camera', 'visible', 'time_of_day', 'weather', 'atmosphere', 'ground', 'lighting_plan', 'support', 'set_state', 'shot_changes'];

    /** @var ?string the input format the adapter writes and reads: that of the bound project for a new run, that of a stored run while it is verified; none before either, and then the fifth */
    private ?string $inputFormat = null;

    private bool $film = false;

    /** @var bool whether the release of the bound project answers its shot plan with a typed camera (moto-shots-v6 or moto-shots-v8, both handed on as moto-shots-handoff-v2), so the writer is also told how to read the opening camera */
    private bool $camera = false;

    /** @return void a new adapter writes from the input format of the release of the project; an adapter already set to read the format of a stored run keeps it */
    public function bind(\App\Models\VideoProject $project): void
    {
        $this->inputFormat ??= self::inputFormatFor($project);
        $this->film = MotoPipelineRelease::filmShots($project);
        $this->camera = $this->film && MotoPipelineRelease::cameraShots($project);
    }

    /** @return string the input format a new keyframe prompt of the project is written from: the one its release names in its keyframe_prompt policy, else the fifth */
    public static function inputFormatFor(\App\Models\VideoProject $project): string
    {
        $named = MotoPipelineRelease::policy($project, 'keyframe_prompt')['input_format'] ?? null;

        return is_string($named) && $named !== '' ? $named : MotoContract::KEYFRAME_PROMPT_INPUT;
    }

    /**
     * @param  string  $format  the input format a stored run pinned
     * @return static the adapter reading that format, whatever a new run is written from now: a stored run is verified under the contract it was written to
     */
    public function reading(string $format): static
    {
        $adapter = clone $this;
        $adapter->inputFormat = $format;

        return $adapter;
    }

    public const CHECK_VERSION = 'moto-keyframe-prompt-check-v1';

    /** @var string what a keyframe pins as the surface rule of a prompt the model wrote from the design, where no rule of code compiled its surface words */
    public const SURFACE_RULE = 'written-by-model';

    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNSCORED = 'UNSCORED';

    /** @var list<string> the fields of a stored shot that hold for the whole shot; the fields of a moment each go to the group of their moment, once */
    private const SHOT_FIELDS = ['id', 'scene', 'state', 'purpose', 'coverage', 'reveal', 'camera', 'parts', 'off_frame', 'people', 'environment', 'places', 'set_brief', 'work', 'work_items', 'held_parts', 'absent_parts', 'limits'];

    /** @var string what the payload says of the fields that come after the opening frame */
    public const LATER_NOTE = 'These fields describe later events or outgoing continuity, not the opening frame. They are no independent evidence for placing anything in the opening frame.';

    /** @var list<string> the fields of a script beat the model reads; the cards stay with the film and the sound with the clip */
    private const BEAT_FIELDS = ['id', 'act', 'state', 'time_jump', 'purpose', 'visual', 'location', 'time_light', 'reveal', 'design_refs', 'in_use', 'configurations', 'situation', 'link'];

    /** @var list<string> the fields of the motorcycle as a whole the model reads */
    private const MOTORCYCLE_FIELDS = ['name', 'silhouette', 'symmetry', 'profile_curve', 'palette', 'materials', 'markings', 'lighting_signature'];

    public function format(): string
    {
        return MotoContract::KEYFRAME_PROMPT_FORMAT;
    }

    public function inputsVersion(): string
    {
        return $this->inputFormat ?? MotoContract::KEYFRAME_PROMPT_INPUT;
    }

    public function checkVersion(): string
    {
        return self::CHECK_VERSION;
    }

    /** @return array{execution: string, model: string, effort: string, max_tokens: int, timeout_seconds: int, schema_heading: string, image_max_edge: int, image_max_bytes: int, image_jpeg_quality: int, estimate_output_tokens: int, max_prompt_chars: int} */
    public function settings(): array
    {
        $config = (array) config('video.moto.keyframe_prompt');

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
            'composition_policy' => (array) $config['composition_policy'],
        ];
    }

    /**
     * @param  list<string>  $parts
     * @param  list<array<string, mixed>>  $schemas
     */
    public function systemText(array $parts, array $schemas): string
    {
        $heading = (string) config('video.moto.keyframe_prompt.schema_heading');

        return implode("\n\n", [
            ...$parts,
            ...($this->film ? [$this->camera ? MotoShotFilmPrompt::KEYFRAME_RULES_CAMERA : MotoShotFilmPrompt::KEYFRAME_RULES] : []),
            ...array_map(static fn (array $schema): string => "## {$heading} — {$schema['label']}\n\n```json\n".MotoContract::compactSchema((string) $schema['content'])."\n```", $schemas),
        ]);
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved plan
     * @param  array<string, mixed>  $pinned  the check context pinned with the shot run: its places, backgrounds, configurations, limits and state records
     * @param  array<string, mixed>  $design  the data of the design the script was written from
     * @param  array<string, mixed>  $script  the data of the approved script
     * @param  list<array<string, mixed>>  $images  the reference images the render sends, in order, each with its position from 1
     * @param  array<string, mixed>  $policy  how the render composes the frame from the images, set by Laravel and pinned with the sources; the aspect ratio, the image model, the quality and the size are chosen for the render and stay out of the prompt
     * @param  string  $format  the input format to prepare, one of INPUT_FORMATS. The fourth is prepared exactly as the runs that pinned it were: no composition, and a character described only by a script that keys its characters by id. The fifth adds the composition of the shot as the plan wrote it, null when the plan has none, and describes a character from either shape of the script
     * @param  ?array{master_aspect_ratio: string, delivery_aspect_ratio: string}  $framing  the two frames of the keyframe under the sixth input, null when the image is rendered at the frame of the film
     * @param  ?array{base: array<string, mixed>, faults: list<string>, targets: list<array{type: string, id: string}>, note: ?string, background?: ?array<string, mixed>}  $edit  under the sixth input, the candidate a person asked to edit, as the image at its position, with what they named as wrong, and the background of the shot by id and name, whose record is handed on even when its image is not attached to the edit; null composes a new frame
     * @return array{payload: array<string, mixed>, context: array<string, mixed>} what the model reads for the first frame of the shot, from the records of the shot alone, every record taken whole by its id, and what the check reads back. The sixth input adds the operating state the shot opens in, the background as the shot plan pinned it, the emotion of its scene, the framing and the way the image is made; an earlier format is prepared exactly as before
     */
    public static function inputs(array $shot, array $pinned, array $design, array $script, array $images, array $policy, string $fingerprint, int $maxPromptChars, string $format = MotoContract::KEYFRAME_PROMPT_INPUT, ?array $framing = null, ?array $edit = null): array
    {
        if (MotoShotFilmSource::isShot($shot)) {
            return MotoShotFilmPrompt::keyframe($shot, $pinned, $images, $policy, $fingerprint, $maxPromptChars, $format, $framing, $edit);
        }

        $fifth = $format !== MotoContract::KEYFRAME_PROMPT_INPUT_V4;
        $sixth = $format === MotoContract::KEYFRAME_PROMPT_INPUT_V6;
        $state = (string) ($shot['state'] ?? '');
        $configurations = array_column((array) ($pinned['configurations'] ?? []), null, 'id');
        $partIds = self::partIds($shot, $configurations);
        $designParts = array_column((array) ($design['parts'] ?? []), null, 'id');
        $named = array_values(array_unique([...$partIds, ...array_values(array_filter(array_map(static fn (string $id): ?string => $designParts[$id]['parent'] ?? null, $partIds), 'is_string'))]));
        $touches = static fn (array $ids): bool => array_intersect($ids, $partIds) !== [];
        $places = array_values(array_unique((array) ($shot['places'] ?? [])));
        $sent = collect($images)->firstWhere('kind', 'environment') ?? ($sixth && is_array($edit['background'] ?? null) ? $edit['background'] : null);
        $background = $sent === null ? null : ($sent['background'] ?? null);
        $beats = array_values(array_unique(array_map(static fn (array $item): string => (string) $item['beat'], (array) ($shot['coverage'] ?? []))));
        $characters = $fifth ? self::characterDescriptions((array) ($script['characters'] ?? [])) : (array) ($script['characters'] ?? []);
        $work = array_values(array_unique([...(array) ($shot['work'] ?? []), ...array_column((array) ($shot['work_items'] ?? []), 'id')]));
        $limits = array_values(array_filter((array) ($pinned['limits'] ?? []), static fn (array $limit): bool => in_array($limit['id'] ?? null, (array) ($shot['limits'] ?? []), true)));

        $payload = [
            'input_format' => $format,
            'shot_id' => (string) $shot['id'],
            'source_fingerprint' => $fingerprint,
            'shot' => array_intersect_key($shot, array_flip(self::SHOT_FIELDS)) + ($fifth ? ['composition' => $shot['composition'] ?? null] : []),
            'opening_frame' => [
                'first_frame' => $shot['first_frame'] ?? null,
                'carried_from' => $shot['carried_from'] ?? null,
                'configurations_at_start' => self::configurations((array) ($shot['configurations']['start'] ?? []), $configurations),
            ],
            'later_in_clip' => [
                'note' => self::LATER_NOTE,
                'action' => $shot['action'] ?? null,
                'result' => $shot['result'] ?? null,
                'end_frame' => $shot['end_frame'] ?? null,
                'changes' => array_values((array) ($shot['continuity']['changes'] ?? [])),
                'carries_to_next_shot' => array_values((array) ($shot['continuity']['carries'] ?? [])),
                'configurations_at_end' => self::configurations((array) ($shot['configurations']['end'] ?? []), $configurations),
            ],
            'beats' => array_values(array_map(static fn (array $beat): array => array_intersect_key($beat, array_flip(self::BEAT_FIELDS)), array_filter((array) ($script['beats'] ?? []), static fn (array $beat): bool => in_array($beat['id'] ?? null, $beats, true)))),
            'places' => array_values(array_filter((array) ($pinned['places'] ?? []), static fn (array $place): bool => in_array($place['id'] ?? null, $places, true))),
            'background' => is_string($background) && isset($pinned['backgrounds'][$background]) ? ['id' => $background, 'name' => (string) ($sent['background_name'] ?? ''), 'chosen_by' => (string) ($sent['chosen_by'] ?? 'plan')] + (array) $pinned['backgrounds'][$background] : null,
            'characters' => array_map(static fn (array $person): array => [
                'character' => (string) $person['character'],
                'view' => $person['view'] ?? null,
                'description' => $characters[$person['character']] ?? null,
            ], (array) ($shot['people'] ?? [])),
            'design' => [
                'motorcycle' => array_intersect_key((array) ($design['motorcycle'] ?? []), array_flip(self::MOTORCYCLE_FIELDS)),
                'build_state' => collect((array) ($design['build_states'] ?? []))->firstWhere('id', $state),
                'state_surfaces' => collect((array) ($pinned['state_records'] ?? []))->firstWhere('id', $state),
                'parts' => array_values(array_map(static fn (array $part): array => array_diff_key($part, ['points' => true]), array_filter($designParts, static fn (array $part): bool => in_array($part['id'], $named, true)))),
                'connections' => array_values(array_filter((array) ($design['connections'] ?? []), static fn (array $connection): bool => $touches((array) ($connection['between'] ?? [])))),
                'features' => array_values(array_filter((array) ($design['features'] ?? []), static fn (array $feature): bool => $touches((array) ($feature['parts'] ?? [])))),
                'systems' => array_values(array_filter((array) ($design['systems'] ?? []), static fn (array $system): bool => $touches((array) ($system['parts'] ?? [])))),
                'identity_rules' => array_values(array_filter((array) ($design['identity_rules'] ?? []), static fn (array $rule): bool => $touches((array) ($rule['refs'] ?? [])) || in_array('MOTORCYCLE', (array) ($rule['scope'] ?? []), true))),
                'limits' => $limits,
            ],
            'images' => $images,
            'composition_policy' => $policy,
        ];

        if ($sixth) {
            $record = is_string($background) ? collect((array) ($pinned['input']['backgrounds'] ?? []))->first(static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === $background) : null;
            $scene = collect((array) ($pinned['input']['scenes'] ?? []))->first(static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === ($shot['scene'] ?? null));
            $payload['opening_frame']['operating_start'] = $shot['operating_start'] ?? null;

            if (is_array($payload['background']) && is_array($record)) {
                $payload['background'] = array_intersect_key($payload['background'], array_flip(['id', 'name', 'chosen_by'])) + array_intersect_key($record, array_flip(self::BACKGROUND_FIELDS));
            }

            $payload += [
                'creation_mode' => $edit === null ? self::COMPOSE : self::EDIT,
                'scene_emotion' => is_array($scene['emotion'] ?? null) ? ['scene' => (string) $scene['id'], 'start' => $scene['emotion']['start'] ?? null, 'end' => $scene['emotion']['end'] ?? null] : null,
                'framing' => $framing === null ? null : ['master_aspect_ratio' => (string) $framing['master_aspect_ratio'], 'delivery_aspect_ratio' => (string) $framing['delivery_aspect_ratio']],
                'edit' => $edit === null ? null : ['base_image' => $edit['base'], 'request' => ['faults' => array_values($edit['faults']), 'targets' => array_values($edit['targets']), 'note' => $edit['note']]],
            ];
        }

        return [
            'payload' => $payload,
            'context' => [
                'format' => MotoContract::KEYFRAME_PROMPT_FORMAT,
                'shot_id' => (string) $shot['id'],
                'source_fingerprint' => $fingerprint,
                'part_ids' => array_values(array_map('strval', array_keys($designParts))),
                'work_ids' => $work,
                'image_count' => count($images),
                'max_prompt_chars' => $maxPromptChars,
            ],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $characters  the characters of the approved script: a list of records with an id and a description, or descriptions keyed by character id
     * @return array<string, mixed> the description of every character by id, word for word; a character the script does not describe has no entry, so the shot gets null for it and nothing is made up
     */
    private static function characterDescriptions(array $characters): array
    {
        if (! array_is_list($characters)) {
            return array_map(static fn (mixed $character): mixed => is_array($character) ? ($character['description'] ?? null) : $character, $characters);
        }

        return array_column(array_filter($characters, static fn (mixed $character): bool => is_array($character) && is_string($character['id'] ?? null)), 'description', 'id');
    }

    public function check(?array $response, array $context, array $schema): array
    {
        if ($response === null) {
            return self::result(self::UNSCORED, null, 'Phản hồi không đọc được JSON.');
        }

        if (($response['format'] ?? null) !== MotoContract::KEYFRAME_PROMPT_FORMAT) {
            return self::result(self::UNSCORED, null, 'Phản hồi không theo định dạng '.MotoContract::KEYFRAME_PROMPT_FORMAT.'.');
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;

        if ($schema !== []) {
            return self::result(self::FAIL, $status, null, array_map(static fn (array $violation): string => trim($violation['path'].' '.$violation['message']), $schema));
        }

        if ($status === 'fail') {
            return self::result(self::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? [])));
        }

        $issues = [];

        foreach (['project_id', 'prompt_version', 'shot_id', 'source_fingerprint'] as $key) {
            if (($response[$key] ?? null) !== ($context[$key] ?? null)) {
                $issues[] = Finding::blocking('MotoKeyframePrompt.check.1', "{$key} của phản hồi không khớp yêu cầu.");
            }
        }

        $refs = (array) $response['source_refs'];
        $unknownParts = array_values(array_diff((array) $refs['parts'], (array) $context['part_ids']));
        $unknownWork = array_values(array_diff((array) $refs['work'], (array) $context['work_ids']));
        $positions = (array) $refs['image_positions'];
        $count = (int) $context['image_count'];
        preg_match_all('/\bImage\s+(\d+)\b/i', (string) $response['image_prompt'], $mentions);
        $outside = array_values(array_unique(array_filter([...$positions, ...array_map('intval', $mentions[1])], static fn (int $position): bool => $position < 1 || $position > $count)));

        if ($unknownParts !== []) {
            $issues[] = Finding::requirement('MotoKeyframePrompt.check.2', 'source_refs.parts có ID không thuộc thiết kế: '.implode(', ', $unknownParts).'.');
        }

        if ($unknownWork !== []) {
            $issues[] = Finding::requirement('MotoKeyframePrompt.check.3', 'source_refs.work có ID không thuộc shot hoặc scene: '.implode(', ', $unknownWork).'.');
        }

        if (count($positions) !== count(array_unique($positions))) {
            $issues[] = Finding::requirement('MotoKeyframePrompt.check.4', 'source_refs.image_positions có vị trí lặp.');
        }

        if ($outside !== []) {
            $issues[] = Finding::requirement('MotoKeyframePrompt.check.5', 'Vị trí ảnh '.implode(', ', $outside).' nằm ngoài '.$count.' ảnh gửi kèm.');
        }

        if (mb_strlen((string) $response['image_prompt']) > (int) $context['max_prompt_chars']) {
            $issues[] = Finding::requirement('MotoKeyframePrompt.check.6', 'Prompt dài '.mb_strlen((string) $response['image_prompt']).' ký tự, vượt giới hạn '.$context['max_prompt_chars'].' của model ảnh.');
        }

        $warnings = [
            ...array_map(static fn (array $gap): string => 'Thiếu dữ kiện: '.$gap['missing'].' — '.$gap['why'], (array) $response['gaps']),
            ...array_map(static fn (array $conflict): string => 'Mâu thuẫn ('.implode(' / ', (array) $conflict['sources']).'): '.$conflict['what'], (array) $response['conflicts']),
        ];

        return self::result($issues === [] ? self::PASS : self::FAIL, $status, null, [], $issues, $warnings);
    }

    /** @return array{image_prompt: string, prompt_sha256: string} the prompt as the model wrote it, word for word, with its hash */
    public function derive(array $document, array $context): array
    {
        $prompt = (string) ($document['image_prompt'] ?? '');

        return ['image_prompt' => $prompt, 'prompt_sha256' => CanonicalJson::hashString($prompt)];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  string  $contract  ScriptEvaluation::contract() of the pinned bundle
     */
    public function contextProblem(array $context, string $contract): ?string
    {
        if (! collect(self::CONTRACTS)->contains(static fn (string $known): bool => str_starts_with($contract, $known.'#'))) {
            return "hợp đồng đầu ra là {$contract}; code kiểm Phase 9 cho ".implode(', ', self::CONTRACTS).'.';
        }

        return ($context['shot_id'] ?? '') === '' ? 'không có shot để viết prompt.' : null;
    }

    /**
     * @param  array<string, mixed>  $check  check()
     * @return bool whether a checked answer can be approved and sent: it passed every check and the model did not hold it back for a gap or a conflict
     */
    public static function usable(array $check): bool
    {
        return MotoCheckRules::usable($check) && ($check['status'] ?? null) === 'ok';
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, array<string, mixed>>  $configurations
     * @return list<string> every part the shot names: in and out of frame, in its work, held at its start and in its configurations
     */
    public static function partIds(array $shot, array $configurations): array
    {
        if (MotoShotFilmSource::isShot($shot)) {
            return MotoShotFilmSource::parts($shot);
        }

        $ids = [
            ...array_column((array) ($shot['parts'] ?? []), 'part'),
            ...array_column((array) ($shot['off_frame'] ?? []), 'part'),
            ...array_keys((array) ($shot['held_parts'] ?? [])),
        ];

        foreach ((array) ($shot['work_items'] ?? []) as $item) {
            $ids = [...$ids, (string) $item['part'], ...array_column((array) $item['parts'], 'part')];
        }

        foreach ([...(array) ($shot['configurations']['start'] ?? []), ...(array) ($shot['configurations']['end'] ?? [])] as $id) {
            if (isset($configurations[$id]['part'])) {
                $ids[] = (string) $configurations[$id]['part'];
            }
        }

        return array_values(array_unique(array_map('strval', $ids)));
    }

    /**
     * @param  array<string, mixed>  $request  what a person named as wrong in a candidate: its faults, what they point at and an optional short note
     * @param  array<string, mixed>  $shot  the stored shot
     * @param  array<string, array<string, mixed>>  $configurations
     * @param  ?string  $background  the background the shot sends, null when it sends none
     * @return ?string why the request cannot be sent: no fault or one this code does not know, a target that is no part, person or background of the shot, or a note over the limit; null when it can
     */
    public static function editRequestProblem(array $request, array $shot, array $configurations, ?string $background): ?string
    {
        $faults = $request['faults'] ?? null;

        if (! is_array($faults) || $faults === [] || ! array_is_list($faults) || array_filter($faults, 'is_string') !== $faults || array_diff($faults, self::FAULTS) !== [] || count($faults) !== count(array_unique($faults))) {
            return 'Chọn ít nhất một nhóm lỗi hợp lệ, mỗi nhóm một lần.';
        }

        $known = [
            'part' => self::partIds($shot, $configurations),
            'character' => array_values(array_map('strval', array_column(MotoShotFilmSource::isShot($shot) ? MotoShotFilmSource::people($shot) : (array) ($shot['people'] ?? []), 'character'))),
            'background' => $background === null ? [] : [$background],
        ];

        foreach ((array) ($request['targets'] ?? []) as $target) {
            if (! is_array($target) || ! in_array($target['type'] ?? null, self::TARGET_TYPES, true) || ! in_array($target['id'] ?? null, $known[$target['type']], true)) {
                return 'Đối tượng cần sửa không thuộc shot: '.json_encode($target, JSON_UNESCAPED_UNICODE).'.';
            }
        }

        $note = $request['note'] ?? null;

        return $note === null || (is_string($note) && mb_strlen($note) <= self::NOTE_MAX_CHARS) ? null : 'Ghi chú sửa dài quá '.self::NOTE_MAX_CHARS.' ký tự.';
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, array<string, mixed>>  $configurations
     * @return list<array<string, mixed>> the configuration records of these ids, whole
     */
    private static function configurations(array $ids, array $configurations): array
    {
        return array_values(array_filter(array_map(static fn (string $id): ?array => $configurations[$id] ?? null, $ids)));
    }

    /**
     * @param  list<string>  $schema
     * @param  list<string>  $issues
     * @param  list<string>  $warnings
     * @return array{version: string, format: string, verdict: string, status: ?string, error: ?string, schema: list<string>, issues: list<string>, warnings: list<string>, judge: string}
     */
    private static function result(string $verdict, ?string $status, ?string $error, array $schema = [], array $issues = [], array $warnings = []): array
    {
        return [
            'version' => self::CHECK_VERSION,
            'format' => MotoContract::KEYFRAME_PROMPT_FORMAT,
            'verdict' => $verdict,
            'status' => $status,
            'error' => $error,
            'schema' => $schema,
            ...Finding::fields($issues, $warnings),
            'judge' => 'not_run',
        ];
    }
}
