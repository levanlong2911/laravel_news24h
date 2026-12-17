<?php

declare(strict_types=1);

namespace App\Video\Moto;

use RuntimeException;

/**
 * The input of a shot plan made from the approved handoff of a film staging (moto-shots-input-v15). PHP reads every
 * value from the sources the scene run pinned and copies it as the source holds it; it adds only the times it sums
 * from the approved beat lengths. Each catalogue is sent once. The same input, pinned in the check context, is what
 * the check and the planner read, so a stored run is checked and planned again from what it was sent.
 */
final class MotoShotFilmInput
{
    /** @var list<string> */
    public const STORY_KEYS = ['selected_idea_id', 'main_idea', 'logline', 'hero_beat', 'final_payoff'];

    /** @var list<string> */
    public const BEAT_KEYS = ['id', 'act', 'duration_ms', 'purpose', 'visual_intent', 'action', 'result', 'character_ids', 'part_refs', 'feature_refs', 'transition_intent', 'sound_intent', 'overlay_text'];

    /** @var list<string> */
    public const CHARACTER_KEYS = ['id', 'role_id', 'description'];

    /** @var list<string> */
    public const ROLE_KEYS = ['id', 'name', 'description'];

    /** @var list<string> */
    public const SCENE_KEYS = ['id', 'beats', 'start_ms', 'end_ms', 'duration_ms', 'staging', 'transition', 'placements', 'states', 'connections', 'assumptions', 'action_ids', 'conflicts'];

    /** @var list<string> */
    public const PROP_KEYS = ['id', 'name', 'kind', 'design_ref', 'evidence_ref', 'basis'];

    /** @var list<string> */
    public const MOTORCYCLE_KEYS = ['name', 'concept', 'silhouette', 'symmetry', 'coordinate_system', 'specs', 'palette', 'materials', 'markings', 'signature_moments'];

    /** @var list<string> */
    public const PART_KEYS = ['id', 'kind', 'name', 'description', 'present', 'parent', 'extent', 'faces', 'surfaces', 'relations', 'elements', 'configurations', 'lighting', 'points'];

    /** @var list<string> */
    public const FEATURE_KEYS = ['id', 'name', 'parts', 'purpose', 'visible_expression', 'measures', 'modes'];

    /** @var list<string> */
    public const CONNECTION_KEYS = ['id', 'kind', 'between', 'description', 'point'];

    /** @var list<string> */
    public const SYSTEM_KEYS = ['id', 'name', 'function', 'parts', 'lines'];

    /** @var list<string> */
    public const RULE_KEYS = ['id', 'scope', 'refs', 'description'];

    /** @var list<string> the rider, the posture, every contact point (seat, grips, pegs) and the clearances */
    public const RIDER_KEYS = ['rider', 'seat_point', 'grip_points', 'peg_points', 'riding_position', 'contact_points', 'controls_use', 'passenger', 'clearances'];

    /** @var list<string> every condition a limit sets on an action, a part or a configuration: what it requires, the procedures and configurations it governs, and what holds otherwise */
    public const LIMIT_KEYS = ['id', 'feature', 'applies_to', 'conditions', 'requires', 'procedures', 'governs', 'otherwise', 'otherwise_configurations', 'static_display', 'basis'];

    /** @var list<string> */
    public const OBJECT_KEYS = ['id', 'name', 'zone', 'description', 'material', 'position', 'condition', 'present'];

    /** @var list<string> */
    public const BACKGROUND_KEYS = ['id', 'name', 'location', 'composition', 'camera', 'sharing', 'time_of_day', 'lighting', 'weather', 'atmosphere', 'ground'];

    /** @var string the namespace of an evidence reference to a field of this input that the scene evidence index does not hold: IN:<path>, such as IN:design.parts.P13.surfaces */
    public const INPUT_EVIDENCE = 'IN:';

    /**
     * @param  array<string, mixed>  $handoff  the approved scene handoff (MotoScenePlanner::film())
     * @param  array<string, mixed>  $sceneContext  the check context the scene run pinned: its evidence index and operation catalog
     * @param  array<string, mixed>  $script  the data of the approved moto-script-v4 answer the scene run pinned
     * @param  array<string, mixed>  $design  the data of the moto-design-v4 design the scene run pinned, decoded as its run pinned it
     * @param  array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: mixed, unplated: list<array<string, mixed>>}  $locations  the location text the scene run pinned (MotoLocationPlanner::compactData())
     * @param  array{aspect_ratio: string, fps: int}  $film  the aspect ratio the script pinned and the frames per second of the output profile
     * @return array{payload: array<string, mixed>, context: array{input: array<string, mixed>, plate_objects: array<string, list<array<string, mixed>>>, execution_gaps: list<array<string, mixed>>}}
     *
     * @throws RuntimeException when the handoff, the script, the design or the locations do not agree, or a reference of the scene plan or of the design does not resolve: no run, no model call
     */
    public static function build(array $handoff, array $sceneContext, array $script, array $design, array $locations, array $film): array
    {
        if (($handoff['version'] ?? null) !== MotoScenePlanner::FILM_VERSION || ! is_int($handoff['total_ms'] ?? null) || $handoff['total_ms'] < 1) {
            throw new RuntimeException('Bản dàn dựng đã duyệt không phải handoff '.MotoScenePlanner::FILM_VERSION.' có tổng thời lượng — không lập shot, không gọi model.');
        }

        if (! is_int($film['fps'] ?? null) || $film['fps'] < 1 || ! is_string($film['aspect_ratio'] ?? null) || $film['aspect_ratio'] === '') {
            throw new RuntimeException('Thiếu tỉ lệ khung hình đã ghim hoặc số khung hình mỗi giây của chính sách phim — không lập shot, không gọi model.');
        }

        $times = array_column((array) $handoff['beats'], null, 'id');
        $beats = [];

        foreach (array_values(array_filter((array) ($script['beats'] ?? []), 'is_array')) as $beat) {
            $id = (string) ($beat['id'] ?? '');

            if (! isset($times[$id]) || ($times[$id]['duration_ms'] ?? null) !== ($beat['duration_ms'] ?? null)) {
                throw new RuntimeException("Beat {$id} của kịch bản không khớp beat của bản dàn dựng đã duyệt — không lập shot, không gọi model.");
            }

            $record = self::pick($beat, self::BEAT_KEYS);
            $beats[] = ['id' => $id, 'start_ms' => $times[$id]['start_ms'], 'end_ms' => $times[$id]['end_ms']] + $record;
        }

        if (array_column($beats, 'id') !== array_keys($times)) {
            throw new RuntimeException('Danh sách beat của kịch bản và của bản dàn dựng đã duyệt khác nhau — không lập shot, không gọi model.');
        }

        $catalog = (array) ($sceneContext['operations'] ?? []);
        $used = array_flip(array_map(static fn (array $action): string => (string) $action['operation'], (array) $handoff['actions']));
        $places = self::places($locations);
        $payload = [
            'input_format' => MotoContract::SHOTS_INPUT_V15,
            'film' => ['aspect_ratio' => $film['aspect_ratio'], 'fps' => $film['fps'], 'total_ms' => $handoff['total_ms'], 'music_brief' => $script['music_brief'] ?? null],
            'story' => self::pick((array) ($script['story'] ?? []), self::STORY_KEYS),
            'beats' => $beats,
            'characters' => self::records($script['characters'] ?? [], self::CHARACTER_KEYS),
            'roles' => self::records($design['participant_roles'] ?? [], self::ROLE_KEYS),
            'scene_plan' => [
                'uses' => array_values((array) $handoff['uses']),
                'props' => self::records($handoff['resources'] ?? [], self::PROP_KEYS),
                'scenes' => self::records($handoff['scenes'] ?? [], self::SCENE_KEYS),
                'actions' => array_values(array_map(static fn (array $action): array => [
                    'id' => (string) $action['source_action_id'],
                    'scene' => (string) $action['scene_id'],
                    'beats' => array_values((array) $action['source_beat_ids']),
                    'operation' => $action['operation'],
                    'actor_refs' => array_values((array) $action['actor_refs']),
                    'subject_refs' => array_values((array) $action['subject_refs']),
                    'roles' => array_values((array) $action['roles']),
                    'use_ids' => array_values((array) $action['use_ids']),
                    'hand' => $action['hand'],
                    'start_condition' => $action['start_condition'],
                    'end_condition' => $action['end_condition'],
                    'result' => $action['result'],
                    'evidence_refs' => array_values((array) $action['evidence_refs']),
                ], (array) $handoff['actions'])),
            ],
            'design' => [
                'motorcycle' => self::pick((array) ($design['motorcycle'] ?? []), self::MOTORCYCLE_KEYS),
                'parts' => self::records($design['parts'] ?? [], self::PART_KEYS),
                'features' => self::records($design['features'] ?? [], self::FEATURE_KEYS),
                'connections' => self::records($design['connections'] ?? [], self::CONNECTION_KEYS),
                'systems' => self::records($design['systems'] ?? [], self::SYSTEM_KEYS),
                'identity_rules' => self::records($design['identity_rules'] ?? [], self::RULE_KEYS),
                'rider_interface' => self::pick((array) ($design['rider_interface'] ?? []), self::RIDER_KEYS),
                'operational_limits' => self::records($design['operational_limits'] ?? [], self::LIMIT_KEYS),
            ],
            'locations' => $places,
            'backgrounds' => self::backgrounds($locations),
            'location_continuity' => $locations['continuity'] ?? null,
            'operations' => [
                'version' => (string) ($catalog['version'] ?? ''),
                'vocabulary' => (array) ($catalog['vocabulary'] ?? []),
                'parent_relations' => MotoSceneOperations::parentRelations($catalog),
                'operations' => array_values(array_map(
                    static fn (array $operation): array => self::pick($operation, ['id', 'description', 'actor_kinds', 'actor_role', 'actor_count', 'staging_roles', 'detail_unknown_allowed']),
                    array_filter((array) ($catalog['operations'] ?? []), static fn (array $operation): bool => isset($used[(string) ($operation['id'] ?? '')])),
                )),
            ],
            'evidence' => array_values(array_map(
                static fn (string $id, array $entry): array => ['id' => $id, 'path' => $entry['path'], 'value' => $entry['value']],
                array_map('strval', array_keys((array) ($sceneContext['evidence'] ?? []))),
                array_values((array) ($sceneContext['evidence'] ?? [])),
            )),
        ];

        $index = self::index($payload);
        self::requireResolved($payload, $index);

        return [
            'payload' => $payload,
            'context' => [
                'input' => $payload,
                'aspect_ratio' => $film['aspect_ratio'],
                'characters' => array_column($payload['characters'], 'description', 'id'),
                'parts' => array_column($payload['design']['parts'], 'name', 'id'),
                'scenes' => $payload['scene_plan']['scenes'],
                'originals' => ['script' => $script, 'design' => $design, 'locations' => $locations, 'scene_handoff' => $handoff],
                'indexes' => $index,
                'operations' => $catalog,
                'executions' => array_column((array) $handoff['actions'], 'execution', 'source_action_id'),
                'plate_objects' => self::plateObjects($payload),
                'execution_gaps' => array_values((array) ($handoff['execution_gaps'] ?? [])),
                'check_policy' => ['frame_policy' => MotoShotFilmPlanner::FRAME_POLICY, 'state_order' => 'event_time', 'simultaneous_writes' => 'reject_conflicts'],
            ],
        ];
    }

    /** @var string how the evidence of the scene run is kept for a run of moto-shots-input-v16: the whole index stays in the check context, each id with the IN: path of the field of the input that holds its value */
    public const PROVENANCE = 'moto-shots-provenance-v1';

    /** @var array<string, string> the prefix of an evidence path of the scene run that moved in the input of the shot run, and where it moved to */
    private const MOVED_PATHS = ['uses.' => 'scene_plan.uses.'];

    /** @var list<string> the keys of the input of moto-shots-input-v16, in the order they are sent */
    private const COMPACT_KEYS = ['input_format', 'policy', 'film', 'story', 'beats', 'characters', 'roles', 'scene_plan', 'design', 'locations', 'backgrounds', 'location_continuity', 'operations', 'source_facts'];

    /**
     * The input of moto-shots-input-v16 and its check context: build() with the same sources, then project().
     *
     * @param  array<string, mixed>  $handoff
     * @param  array<string, mixed>  $sceneContext
     * @param  array<string, mixed>  $script
     * @param  array<string, mixed>  $design
     * @param  array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: mixed, unplated: list<array<string, mixed>>}  $locations
     * @param  array{aspect_ratio: string, fps: int}  $film
     * @param  int  $shotsMax  the most shots the release allows
     * @return array{payload: array<string, mixed>, context: array<string, mixed>} the payload sent, and the context of build() reading that payload, with the provenance of every evidence id
     *
     * @throws RuntimeException as build() and project() do: no run, no model call
     */
    public static function buildCompact(array $handoff, array $sceneContext, array $script, array $design, array $locations, array $film, int $shotsMax): array
    {
        $built = self::build($handoff, $sceneContext, $script, $design, $locations, $film);
        $projected = self::project($built['payload'], $shotsMax);
        $payload = $projected['payload'];
        $index = self::index($payload);
        self::requireResolved($payload, $index);

        return [
            'payload' => $payload,
            'context' => array_replace($built['context'], [
                'input' => $payload,
                'scenes' => $payload['scene_plan']['scenes'],
                'indexes' => $index,
                'plate_objects' => self::plateObjects($payload),
                'provenance' => $projected['provenance'],
            ]),
        ];
    }

    /**
     * The input of moto-shots-input-v17 and its check context: buildCompact() with the same sources, then the camera
     * policy and the result policy added to policy. No other group changes, so every IN: path of moto-shots-input-v16
     * reads the same value.
     *
     * @param  array<string, mixed>  $handoff
     * @param  array<string, mixed>  $sceneContext
     * @param  array<string, mixed>  $script
     * @param  array<string, mixed>  $design
     * @param  array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: mixed, unplated: list<array<string, mixed>>}  $locations
     * @param  array{aspect_ratio: string, fps: int}  $film
     * @param  int  $shotsMax  the most shots the release allows
     * @param  array<string, mixed>  $catalog  the camera catalog the release pins
     * @return array{payload: array<string, mixed>, context: array<string, mixed>} the payload sent — policy.camera is MotoCameraCatalog::projection(), policy.results the read times the check warns under and the results it holds to the longer one — and the context of buildCompact() reading that payload
     *
     * @throws RuntimeException as buildCompact() does: no run, no model call
     */
    public static function buildCamera(array $handoff, array $sceneContext, array $script, array $design, array $locations, array $film, int $shotsMax, array $catalog): array
    {
        $built = self::buildCompact($handoff, $sceneContext, $script, $design, $locations, $film, $shotsMax);
        $payload = $built['payload'];
        $payload['input_format'] = MotoContract::SHOTS_INPUT_V17;
        $payload['policy'] += ['camera' => MotoCameraCatalog::projection($catalog), 'results' => self::resultPolicy($payload, $catalog)];

        return ['payload' => $payload, 'context' => array_replace($built['context'], ['input' => $payload])];
    }

    /**
     * @param  array<string, mixed>  $payload  the payload of moto-shots-input-v16
     * @param  array<string, mixed>  $catalog  the camera catalog the release pins
     * @return array{read_ms: int, hero_read_ms: int, hero_refs: list<string>, level: string} how long a result should stay readable before the check warns, and the results held to the longer time: the result of the hero beat the story names and the result of the last beat, where the film pays off
     */
    private static function resultPolicy(array $payload, array $catalog): array
    {
        $beats = array_column((array) ($payload['beats'] ?? []), 'id');
        $hero = $payload['story']['hero_beat'] ?? null;
        $marked = array_values(array_unique(array_filter([is_string($hero) && in_array($hero, $beats, true) ? $hero : null, $beats === [] ? null : $beats[count($beats) - 1]], 'is_string')));
        $quality = (array) ($catalog['profile']['quality'] ?? []);

        return [
            'read_ms' => (int) ($quality['result_read_ms'] ?? 0),
            'hero_read_ms' => (int) ($quality['hero_read_ms'] ?? 0),
            'hero_refs' => array_values(array_map(static fn (string $beat): string => "beat:{$beat}:result", $marked)),
            'level' => (string) ($quality['level'] ?? 'warning'),
        ];
    }

    /**
     * The input of moto-shots-input-v16 from the input of moto-shots-input-v15: the same groups without the evidence
     * index, with the policy and the source facts. Every evidence entry is looked up where its path names a field of
     * the input, or where that path moved; an entry whose value is there, equal in type and content, is kept as the
     * IN: path of that field, and an entry whose value no field holds becomes a source fact. Every evidence id the
     * scene plan cites is replaced by the IN: path found for it, so no reference points at the index that is not sent.
     *
     * @param  array<string, mixed>  $payload  the payload of moto-shots-input-v15
     * @param  int  $shotsMax  the most shots the release allows
     * @return array{payload: array<string, mixed>, provenance: array{version: string, evidence: array<string, array{path: string, value: mixed, ref: string}>}}
     *
     * @throws RuntimeException when the scene plan cites an evidence id the index does not hold, or a path found does not read back the value of its evidence: no run, no model call
     */
    public static function project(array $payload, int $shotsMax): array
    {
        $projected = array_diff_key($payload, ['evidence' => true]);
        $projected['input_format'] = MotoContract::SHOTS_INPUT_V16;
        $projected['policy'] = ['shots_max' => $shotsMax, 'concurrency' => ['default' => 'sequential', 'allowed_pairs' => []]];
        $facts = [];
        $evidence = [];

        foreach ((array) ($payload['evidence'] ?? []) as $entry) {
            $id = (string) $entry['id'];
            $path = (string) $entry['path'];
            $candidates = [$path];

            foreach (self::MOVED_PATHS as $from => $to) {
                if (str_starts_with($path, $from)) {
                    $candidates[] = $to.substr($path, strlen($from));
                }
            }

            $ref = null;

            foreach ($candidates as $candidate) {
                $read = self::valueAt($projected, $candidate);

                if ($read['found'] && $read['value'] === $entry['value']) {
                    $ref = self::INPUT_EVIDENCE.$candidate;

                    break;
                }
            }

            if ($ref === null) {
                $facts[] = ['id' => $id, 'path' => $path, 'value' => $entry['value']];
                $ref = self::INPUT_EVIDENCE.'source_facts.'.$id.'.value';
            }

            $evidence[$id] = ['path' => $path, 'value' => $entry['value'], 'ref' => $ref];
        }

        $projected['source_facts'] = $facts;
        $unknown = [];
        $projected['scene_plan'] = self::citeInput((array) $projected['scene_plan'], $evidence, $unknown);

        if ($unknown !== []) {
            throw new RuntimeException('Bản dàn dựng đã duyệt trích dẫn chứng không có trong chỉ mục dẫn chứng của nó: '.implode(', ', array_keys($unknown)).' — không lập shot, không gọi model.');
        }

        $ordered = [];

        foreach (self::COMPACT_KEYS as $key) {
            $ordered[$key] = $projected[$key] ?? null;
        }

        foreach ($evidence as $id => $entry) {
            $read = self::evidence($ordered, $entry['ref']);

            if ($read === null || $read['value'] !== $entry['value']) {
                throw new RuntimeException("Dẫn chứng {$id} không giải lại được đúng giá trị gốc qua {$entry['ref']} trong đầu vào ".MotoContract::SHOTS_INPUT_V16.' — không lập shot, không gọi model.');
            }
        }

        return ['payload' => $ordered, 'provenance' => ['version' => self::PROVENANCE, 'evidence' => $evidence]];
    }

    /**
     * @param  array<string|int, mixed>  $node  a part of the scene plan
     * @param  array<string, array{ref: string}>  $evidence  the IN: path found for every evidence id
     * @param  array<string, true>  $unknown  every evidence id cited that the index does not hold
     * @return array<string|int, mixed> the same part with every evidence_ref and every entry of evidence_refs that names an evidence id replaced by its IN: path; an empty reference and an IN: path stay as they are
     */
    private static function citeInput(array $node, array $evidence, array &$unknown): array
    {
        $cite = static function (mixed $ref) use ($evidence, &$unknown): mixed {
            if (! is_string($ref) || $ref === '' || str_starts_with($ref, self::INPUT_EVIDENCE)) {
                return $ref;
            }

            if (! isset($evidence[$ref])) {
                $unknown[$ref] = true;

                return $ref;
            }

            return $evidence[$ref]['ref'];
        };

        foreach ($node as $key => $value) {
            if ($key === 'evidence_ref') {
                $node[$key] = $cite($value);
            } elseif ($key === 'evidence_refs' && is_array($value)) {
                $node[$key] = array_values(array_map($cite, $value));
            } elseif (is_array($value)) {
                $node[$key] = self::citeInput($value, $evidence, $unknown);
            }
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $input  the payload of a moto-shots-input-v15 run
     * @return array{character: array<string, true>, part: array<string, array<string, mixed>>, prop: array<string, array<string, mixed>>, object: array<string, array<string, mixed>>, location: array<string, true>, zone: array<string, true>, feature: array<string, array<string, mixed>>, connection: array<string, array<string, mixed>>, color: array<string, true>, configuration: array<string, string>, light: array<string, string>, limit: array<string, array<string, mixed>>, background: array<string, array<string, mixed>>} every record a reference may name, by its key
     */
    public static function index(array $input): array
    {
        $design = (array) ($input['design'] ?? []);
        $index = [
            'character' => array_column((array) ($input['characters'] ?? []), null, 'id'),
            'role' => array_column((array) ($input['roles'] ?? []), null, 'id'),
            'scene' => array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id'),
            'action' => array_column((array) ($input['scene_plan']['actions'] ?? []), null, 'id'),
            'use' => array_column((array) ($input['scene_plan']['uses'] ?? []), null, 'id'),
            'beat' => array_column((array) ($input['beats'] ?? []), null, 'id'),
            'evidence' => array_column((array) ($input['evidence'] ?? []), null, 'id'),
            'part' => array_column((array) ($design['parts'] ?? []), null, 'id'),
            'prop' => array_column((array) ($input['scene_plan']['props'] ?? []), null, 'id'),
            'object' => [],
            'location' => [],
            'zone' => [],
            'feature' => array_column((array) ($design['features'] ?? []), null, 'id'),
            'connection' => array_column((array) ($design['connections'] ?? []), null, 'id'),
            'color' => array_column((array) ($design['motorcycle']['palette'] ?? []), null, 'id'),
            'configuration' => [],
            'light' => [],
            'limit' => array_column((array) ($design['operational_limits'] ?? []), null, 'id'),
            'background' => array_column((array) ($input['backgrounds'] ?? []), null, 'id'),
        ];

        foreach ((array) ($input['locations'] ?? []) as $place) {
            $index['location'][(string) $place['id']] = $place;

            foreach ((array) $place['zones'] as $zone) {
                $index['zone'][$place['id'].'/'.$zone['id']] = $zone;
            }

            foreach ((array) $place['objects'] as $object) {
                $index['object'][$place['id'].'/'.$object['id']] = $object;
            }
        }

        foreach ($index['part'] as $id => $part) {
            foreach ((array) ($part['configurations'] ?? []) as $configuration) {
                $index['configuration'][(string) $configuration['id']] = (string) $id;
            }

            foreach ((array) ($part['lighting'] ?? []) as $light) {
                $index['light'][(string) $light['id']] = (string) $id;
            }
        }

        return $index;
    }

    /** @var list<string> the path of every list of the input whose records index() reads by their id */
    private const ID_LISTS = ['characters', 'roles', 'beats', 'evidence', 'locations', 'backgrounds', 'scene_plan.scenes', 'scene_plan.actions', 'scene_plan.uses', 'scene_plan.props', 'design.parts', 'design.features', 'design.connections', 'design.motorcycle.palette', 'design.operational_limits'];

    /**
     * The records of the input that cannot be told apart by id. index() and every lookup by id keep one record of an id
     * and drop the others without a word, and never find a record that has no id: a list with either is a source
     * nothing may be read from.
     *
     * @param  array<string, mixed>  $input  the payload of a shot run
     * @return list<array{list: string, id: ?string, at: list<string>}> for every list read by id — the lists of ID_LISTS, the zones and the objects of each place, the configurations and the lights of all parts — each record that is not a record or holds no id isId() accepts (missing, null, a number, a boolean, a list, an object, an empty or blank text, invalid UTF-8: id null, at its path) and each id held by more than one record, compared exactly as written (at the path of every record that holds it); empty when every record has its own id
     */
    public static function idFaults(array $input): array
    {
        $lists = [];

        foreach (self::ID_LISTS as $path) {
            $records = $input;

            foreach (explode('.', $path) as $key) {
                $records = is_array($records) ? ($records[$key] ?? []) : [];
            }

            foreach ((array) $records as $position => $record) {
                $lists[$path]["{$path}.{$position}"] = $record;
            }
        }

        foreach (['locations' => ['zones', 'objects'], 'design.parts' => ['configurations', 'lighting']] as $owners => $nested) {
            foreach ($lists[$owners] ?? [] as $at => $owner) {
                foreach ($nested as $key) {
                    $list = $owners === 'locations' ? "{$at}.{$key}" : "{$owners}.{$key}";

                    foreach (is_array($owner) ? (array) ($owner[$key] ?? []) : [] as $position => $record) {
                        $lists[$list]["{$at}.{$key}.{$position}"] = $record;
                    }
                }
            }
        }

        $faults = [];

        foreach ($lists as $list => $records) {
            $held = [];

            foreach ($records as $at => $record) {
                if (is_array($record) && self::isId($record['id'] ?? null)) {
                    $held[$record['id']][] = $at;
                } else {
                    $faults[] = ['list' => $list, 'id' => null, 'at' => [$at]];
                }
            }

            foreach ($held as $id => $at) {
                if (count($at) > 1) {
                    $faults[] = ['list' => $list, 'id' => (string) $id, 'at' => $at];
                }
            }
        }

        return $faults;
    }

    /** @var string a character outside Unicode White_Space: an id needs at least one */
    private const ID_CHARACTER = '/[^\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';

    /** @return bool whether a value is an id a record may be read by: a text of valid UTF-8 holding a character outside Unicode White_Space, taken exactly as it is */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && preg_match(self::ID_CHARACTER, $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $index  self::index()
     * @param  list<string>  $kinds  the kinds the reference may be of
     * @return ?string the kind of a reference that names a record of the input, null when it names none or is of another kind. Forms: vehicle, character:CH01, part:P13, prop:PR01, object:LOC01/O02, location:LOC01, zone:LOC01/Z01, feature:F1; prop:PR01 is the prop and never the part its design_ref names
     */
    public static function kindOf(string $ref, array $index, array $kinds): ?string
    {
        if ($ref === 'vehicle') {
            return in_array('vehicle', $kinds, true) ? 'vehicle' : null;
        }

        if (preg_match('/^(character|part|prop|object|location|zone|feature):(.+)$/', $ref, $match) !== 1 || ! in_array($match[1], $kinds, true)) {
            return null;
        }

        return isset($index[$match[1]][$match[2]]) ? $match[1] : null;
    }

    /**
     * The references a set of references depends on, followed through the scene rows and the design, each once: the
     * anchor of a placement and the subjects placed on a reference by a parent relation, the parent and the child of a
     * connection change, the design reference of a prop (linked, never made the same thing), the parent part, the design
     * connections, colours, configurations, lights and operational limits of a part, the parts of a feature, and every
     * part of the vehicle the design holds present.
     *
     * @param  list<string>  $refs  the references to start from
     * @param  array<string, mixed>  $input  the payload of a moto-shots-input-v15 run
     * @param  array<string, mixed>  $index  self::index() of that input
     * @param  ?string  $sceneId  the scene whose placements and connection changes are followed; null for every scene
     * @return array{refs: list<array{ref: string, via: ?string, relation: string}>, unresolved: list<array{ref: string, via: ?string, relation: string}>} every reference reached in the order reached, and every one that names no record of the input
     */
    public static function dependencies(array $refs, array $input, array $index, ?string $sceneId): array
    {
        $parentRelations = array_values(array_map('strval', (array) ($input['operations']['parent_relations'] ?? [])));
        $placements = [];
        $connections = [];

        foreach ((array) ($input['scene_plan']['scenes'] ?? []) as $scene) {
            if ($sceneId === null || $scene['id'] === $sceneId) {
                $placements = [...$placements, ...(array) $scene['placements']];
                $connections = [...$connections, ...(array) $scene['connections']];
            }
        }

        $partOf = static fn (string $id): string => 'part:'.$id;
        $queue = array_map(static fn (string $ref): array => ['ref' => $ref, 'via' => null, 'relation' => 'start'], array_values(array_unique($refs)));
        $seen = [];
        $reached = [];
        $unresolved = [];

        while ($queue !== []) {
            $entry = array_shift($queue);
            $ref = $entry['ref'];

            if ($ref === '' || isset($seen[$ref])) {
                continue;
            }

            $seen[$ref] = true;
            [$kind, $key] = $ref === 'vehicle' ? ['vehicle', ''] : array_pad(explode(':', $ref, 2), 2, '');
            $known = $kind === 'vehicle' || isset($index[$kind][$key]);

            if (! $known) {
                $unresolved[] = $entry;

                continue;
            }

            $reached[] = $entry;
            $next = [];

            if ($kind === 'character' && (string) ($index['character'][$key]['role_id'] ?? '') !== '') {
                $next[] = ['role:'.$index['character'][$key]['role_id'], 'participant_role'];
            }

            foreach ($placements as $row) {
                if ($row['subject_ref'] === $ref && $row['anchor_ref'] !== '') {
                    $next[] = [$row['anchor_ref'], 'anchor'];
                }

                if ($row['anchor_ref'] === $ref && in_array($row['relation'], $parentRelations, true)) {
                    $next[] = [$row['subject_ref'], 'placed_on'];
                }
            }

            foreach ($connections as $row) {
                if ($row['child_ref'] === $ref && $row['parent_ref'] !== '') {
                    $next[] = [$row['parent_ref'], 'connection_parent'];
                }

                if ($row['parent_ref'] === $ref && $row['child_ref'] !== '') {
                    $next[] = [$row['child_ref'], 'connection_child'];
                }
            }

            if ($kind === 'prop' && (string) ($index['prop'][$key]['design_ref'] ?? '') !== '') {
                $designRef = (string) $index['prop'][$key]['design_ref'];
                $next[] = [isset($index['feature'][$designRef]) ? 'feature:'.$designRef : $partOf($designRef), 'design_ref'];
            }

            if ($kind === 'feature') {
                foreach ((array) ($index['feature'][$key]['parts'] ?? []) as $part) {
                    $next[] = [$partOf((string) $part), 'feature_part'];
                }
            }

            if ($kind === 'vehicle') {
                foreach ($index['part'] as $id => $part) {
                    if (($part['present'] ?? null) === true) {
                        $next[] = [$partOf((string) $id), 'vehicle_part'];
                    }
                }
            }

            if ($kind === 'part') {
                $part = $index['part'][$key];

                if (is_string($part['parent'] ?? null) && $part['parent'] !== '') {
                    $next[] = [$partOf($part['parent']), 'parent'];
                }

                foreach ($index['connection'] as $id => $connection) {
                    if (in_array($key, array_map('strval', (array) ($connection['between'] ?? [])), true)) {
                        $next[] = ['connection:'.$id, 'design_connection'];
                    }
                }

                foreach ((array) ($part['surfaces'] ?? []) as $surface) {
                    if (is_string($surface['color_id'] ?? null) && $surface['color_id'] !== '') {
                        $next[] = ['color:'.$surface['color_id'], 'color'];
                    }
                }

                foreach ((array) ($part['configurations'] ?? []) as $configuration) {
                    $next[] = ['configuration:'.$configuration['id'], 'configuration'];
                }

                foreach ((array) ($part['lighting'] ?? []) as $light) {
                    $next[] = ['light:'.$light['id'], 'light'];
                }
            }

            if ($kind === 'part' || $kind === 'vehicle') {
                foreach ($index['limit'] as $id => $limit) {
                    $target = (array) ($limit['applies_to'] ?? []);

                    if (($target['kind'] ?? null) === $kind && ($kind === 'vehicle' || (string) ($target['id'] ?? '') === $key)) {
                        $next[] = ['limit:'.$id, 'limit'];
                    }
                }
            }

            foreach ($next as [$target, $relation]) {
                $queue[] = ['ref' => (string) $target, 'via' => $ref, 'relation' => $relation];
            }
        }

        return ['refs' => $reached, 'unresolved' => $unresolved];
    }

    /**
     * @param  array<string, mixed>  $input  the payload of a moto-shots-input-v15 run
     * @return array{found: bool, value: mixed} the value of the input at a path of IN:<path>: dot-separated keys, a record of a list named by its id (design.parts.P13.surfaces, backgrounds.BG01.lighting, beats.B02.sound_intent)
     */
    public static function valueAt(array $input, string $path): array
    {
        $value = $input;

        foreach ($path === '' ? [] : explode('.', $path) as $segment) {
            if (! is_array($value)) {
                return ['found' => false, 'value' => null];
            }

            if (array_is_list($value)) {
                $match = array_values(array_filter($value, static fn (mixed $record): bool => is_array($record) && ($record['id'] ?? null) === $segment));

                if (count($match) !== 1) {
                    return ['found' => false, 'value' => null];
                }

                $value = $match[0];

                continue;
            }

            if (! array_key_exists($segment, $value)) {
                return ['found' => false, 'value' => null];
            }

            $value = $value[$segment];
        }

        return ['found' => $path !== '', 'value' => $value];
    }

    /**
     * @param  array<string, mixed>  $input  the payload of a moto-shots-input-v15 run
     * @return ?array{id: string, source: string, path: string, value: mixed} the evidence an id names: an SRC_ id of the scene evidence index the input carries, or IN:<path> of a field of the input, its source the input format the payload itself states; null when it names neither. An input of moto-shots-input-v16 carries no index, so an SRC_ id names nothing there
     */
    public static function evidence(array $input, string $id): ?array
    {
        if (str_starts_with($id, self::INPUT_EVIDENCE)) {
            $path = substr($id, strlen(self::INPUT_EVIDENCE));
            $read = self::valueAt($input, $path);

            return $read['found'] && $path !== 'evidence' && ! str_starts_with($path, 'evidence.') ? ['id' => $id, 'source' => is_string($input['input_format'] ?? null) ? $input['input_format'] : MotoContract::SHOTS_INPUT_V15, 'path' => $path, 'value' => $read['value']] : null;
        }

        foreach ((array) ($input['evidence'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['id'] ?? null) === $id) {
                return ['id' => $id, 'source' => 'scene_evidence', 'path' => is_string($entry['path'] ?? null) ? $entry['path'] : '', 'value' => $entry['value'] ?? null];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input  the payload of a moto-shots-input-v15 run
     * @return array<string, list<array{ref: string, zone: string, position: string, condition: string, present: bool, basis: string}>> for every background, every object of its place in the state the background shows: the base state of the set, then each change of its set state over it; basis base for an object the set state leaves as it is, set_state for one it changes
     */
    public static function plateObjects(array $input): array
    {
        $places = array_column((array) ($input['locations'] ?? []), null, 'id');
        $plates = [];

        foreach ((array) ($input['backgrounds'] ?? []) as $background) {
            $changes = array_column((array) ($background['set_state']['changes'] ?? []), null, 'ref');
            $objects = [];

            foreach ((array) ($places[$background['location']]['objects'] ?? []) as $object) {
                $change = $changes[$object['ref']] ?? null;
                $objects[] = [
                    'ref' => $object['ref'],
                    'zone' => $change !== null && $change['zone'] !== '' ? $change['zone'] : (string) $object['zone'],
                    'position' => $change !== null && $change['position'] !== '' ? $change['position'] : (string) $object['position'],
                    'condition' => $change !== null && $change['condition'] !== '' ? $change['condition'] : (string) $object['condition'],
                    'present' => $change !== null ? (bool) $change['present'] : (bool) $object['present'],
                    'basis' => $change !== null ? 'set_state' : 'base',
                ];
            }

            $plates[(string) $background['id']] = $objects;
        }

        return $plates;
    }

    /**
     * @param  array{locations: list<array<string, mixed>>}  $locations
     * @return list<array<string, mixed>> every place with its setting, space, architecture, identity rules, zones and objects, each object named by its reference object:<location>/<object>
     */
    private static function places(array $locations): array
    {
        return array_values(array_map(static fn (array $place): array => [
            'id' => (string) $place['id'],
            'name' => $place['name'],
            'setting' => $place['setting'],
            'space' => $place['space'],
            'architecture' => $place['set_design']['architecture'] ?? null,
            'identity_rules' => $place['set_design']['identity_rules'] ?? null,
            'zones' => array_values(array_map(static fn (array $zone): array => self::pick($zone, ['id', 'name', 'purpose', 'description']), (array) $place['zones'])),
            'objects' => array_values(array_map(
                static fn (array $object): array => ['ref' => MotoSceneFilmInput::objectRef((string) $place['id'], (string) $object['id'])] + self::pick($object, self::OBJECT_KEYS),
                (array) ($place['set_design']['objects'] ?? []),
            )),
        ], (array) $locations['locations']));
    }

    /**
     * @param  array{backgrounds: list<array<string, mixed>>}  $locations
     * @return list<array<string, mixed>> every background with its view, conditions, visible objects, set state and what it avoids; objects named by their reference
     */
    private static function backgrounds(array $locations): array
    {
        return array_values(array_map(static function (array $background): array {
            $location = (string) $background['location'];

            return self::pick($background, self::BACKGROUND_KEYS) + [
                'visible_objects' => array_values(array_map(static fn (mixed $id): string => MotoSceneFilmInput::objectRef($location, (string) $id), (array) $background['visible_objects'])),
                'set_state' => [
                    'name' => $background['set_state']['name'] ?? null,
                    'changes' => array_values(array_map(static fn (array $change): array => ['ref' => MotoSceneFilmInput::objectRef($location, (string) $change['ref'])] + array_diff_key($change, ['ref' => true]), (array) ($background['set_state']['changes'] ?? []))),
                ],
                'avoid' => $background['avoid'] ?? null,
            ];
        }, (array) $locations['backgrounds']));
    }

    /**
     * Every reference of the scene plan and every reference the design makes must name a record of the input, before
     * any model is called: the actors, subjects and roles of the actions, the subjects and anchors of the placements,
     * the subjects of the states, both ends of the connection changes, the backgrounds and places of the uses, the
     * objects of the backgrounds, the parts, colours, configurations, lights and limits the design itself names.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $index
     *
     * @throws RuntimeException naming every reference that names no record
     */
    private static function requireResolved(array $input, array $index): void
    {
        $refs = ['vehicle'];
        $problems = [];

        foreach ((array) $input['scene_plan']['actions'] as $action) {
            $refs = [...$refs, ...$action['actor_refs'], ...$action['subject_refs'], ...array_column((array) $action['roles'], 'ref')];
        }

        foreach ((array) $input['scene_plan']['scenes'] as $scene) {
            $refs = [...$refs, ...array_column((array) $scene['placements'], 'subject_ref'), ...array_column((array) $scene['placements'], 'anchor_ref'), ...array_column((array) $scene['states'], 'subject_ref'), ...array_column((array) $scene['connections'], 'child_ref'), ...array_column((array) $scene['connections'], 'parent_ref')];
        }

        foreach ((array) $input['scene_plan']['props'] as $prop) {
            $refs[] = 'prop:'.$prop['id'];
        }

        $refs = array_values(array_filter(array_unique(array_map('strval', $refs)), static fn (string $ref): bool => $ref !== '' && $ref !== MotoScenesFilmCheck::UNKNOWN));

        foreach (self::dependencies($refs, $input, $index, null)['unresolved'] as $entry) {
            $problems[] = $entry['ref'].($entry['via'] === null ? '' : " (từ {$entry['via']}, {$entry['relation']})");
        }

        foreach ((array) $input['scene_plan']['uses'] as $use) {
            if ($use['background'] !== '' && (! isset($index['background'][$use['background']]) || $index['background'][$use['background']]['location'] !== $use['location'])) {
                $problems[] = "{$use['id']}: background {$use['background']} của {$use['location']}";
            }
        }

        foreach ((array) $input['backgrounds'] as $background) {
            foreach ([...$background['visible_objects'], ...array_column((array) $background['set_state']['changes'], 'ref')] as $ref) {
                if (self::kindOf((string) $ref, $index, ['object']) === null) {
                    $problems[] = "{$background['id']}: {$ref}";
                }
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Tham chiếu của nguồn đã duyệt không trỏ tới bản ghi nào của đầu vào: '.implode('; ', array_unique($problems)).' — không lập shot, không gọi model.');
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $keys
     * @return array<string, mixed> the record with exactly these keys, in this order, each as the record holds it and null where it holds none
     */
    private static function pick(array $record, array $keys): array
    {
        return array_combine($keys, array_map(static fn (string $key): mixed => $record[$key] ?? null, $keys));
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, mixed>> every record of a list, each with exactly these keys
     */
    private static function records(mixed $records, array $keys): array
    {
        return array_values(array_map(static fn (array $record): array => self::pick($record, $keys), array_values(array_filter((array) $records, 'is_array'))));
    }
}
