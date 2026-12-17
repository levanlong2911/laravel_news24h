<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoShotFilmPlanner;
use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The input of the 3D module for one shot of a film handoff (moto-3d-film-input-v2). The shot is carried once, with
 * its actions, states, appearance and environment inside it; beside it stand only what the shot does not hold: a
 * compact index of the timeline, the ledger of the actions it plays, the design records of the references it reaches
 * — every part and every connection of the dependency closure the handoff pinned as the appearance of the shot, so a
 * connection of a part in the shot is kept whether or not the part at its other end is shown —,
 * the execution bindings of the operations it uses, the real assets PHP resolved, the capabilities with every missing
 * requirement, and the pins. The whole plan, the whole design and the other shots are never copied in.
 * A shot of moto-shots-handoff-v2 gives moto-3d-film-input-v3: the same input at the frame rate of the film, with the
 * binding contract of its typed camera and the pins of its camera intent and of the camera catalog.
 */
final class Moto3DFilmShotSource
{
    public const VERSION = 'moto-3d-film-input-v2';

    /** @var string the input of a shot of moto-shots-handoff-v2: the shot with its typed camera, the binding contract of every reference the camera is bound to, and the pins of the camera intent and of the camera catalog (resources/ai/moto/schemas/Moto3DFilmInput-3.1.0.schema.json; VERSION holds to Moto3DFilmInput-2.1.0.schema.json) */
    public const VERSION_CAMERA = 'moto-3d-film-input-v3';

    /** @var list<int> the frame rates a shot of moto-shots-handoff-v2 is laid out, evaluated and captured at; a shot of moto-shots-handoff-v1 keeps Moto3DShotDraft::FPS */
    public const CAMERA_FPS = [24, 30];

    /** @var string the two fingerprints of a 3D source: semantic of the plan and the text sources it pinned, asset of the images, the model and the bindings in use. A new image changes the asset fingerprint alone, so what was built from the old one lapses and the plan stays as it is */
    public const FINGERPRINTS = 'moto-3d-film-source-v2';

    /** @var list<string> the fields of a design part the 3D planner and the execution draft read beside the model: which part it is, of what kind, under which parent, and the interaction points the design names on it */
    private const PART_KEYS = ['id', 'kind', 'name', 'parent', 'present', 'points'];

    /** @var string the rules the opening state of a shot is resolved by (inheritedState()) */
    public const STATE_RESOLVER = 'moto-3d-film-state-resolver-v1';

    /** @var string the pointer of the results policy of the handoff a shot carries (results_policy) */
    public const RESULTS_POLICY_PATH = 'content/policy/results';

    /** @var string a reference a requirement of visibility may hold: a thing the runtime builds; a zone or a location is a place, never a thing seen */
    private const VISIBLE_REF = '/^(vehicle|part:P[0-9]{2,3}|character:CH[0-9]{2}|prop:PR[0-9]{2,3}|object:LOC[0-9]{2}\/O[0-9]{2,3}|feature:F[0-9]+)$/';

    /** @var list<string> the transitions across which an established state is not carried: the story leaves the time the earlier shot stands in */
    public const STATE_BREAKS = ['time_jump'];

    /** @var list<string> the transitions whose boundary keeps the layout and the state of the shot before: the next shot opens where the one before ends, whether or not an action goes on across it */
    public const CONTINUOUS = ['continuous'];

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  ?string  $before  the id of the shot before it on the film timeline, null for the first
     * @return bool whether the source opens the shot in continuity with the shot before it: its transition_in is one of CONTINUOUS and names that shot
     */
    public static function opensContinuous(array $shot, ?string $before): bool
    {
        return $before !== null && in_array($shot['transition_in']['kind'] ?? null, self::CONTINUOUS, true) && ($shot['transition_in']['from_shot'] ?? null) === $before;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  ?string  $before  the id of the shot before it on the film timeline, null for the first
     * @return bool whether the source opens the shot on the vehicle still moving on from the shot before it: its transition_in names that shot and is none of STATE_BREAKS (the story time goes on across the cut), and the state it opens on has the vehicle moving (states.before vehicle|motion). A cut there neither stops the vehicle nor moves it on in time: in one set it opens where, as and as fast as the shot before leaves it
     */
    public static function opensMoving(array $shot, ?string $before): bool
    {
        return $before !== null && ($shot['transition_in']['from_shot'] ?? null) === $before && ! in_array($shot['transition_in']['kind'] ?? null, self::STATE_BREAKS, true)
            && ($shot['states']['before']['states']['vehicle|motion']['value'] ?? null) === 'moving';
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  ?array<string, mixed>  $before  the row of the shot before it in the timeline index (inputs(): id, scene, location, zone)
     * @return bool whether the source opens the shot in place after the shot before it: its transition_in names that shot and is none of STATE_BREAKS (the story time goes on across the cut), and it opens in the scene, the location and the zone that shot opens in — the staging of the scene stands, so the cut changes the camera alone and the vehicle and what stands in the set are as the shot before leaves them
     */
    public static function opensInPlace(array $shot, ?array $before): bool
    {
        $opening = self::opening($shot);

        return is_array($before) && is_string($before['id'] ?? null) && ($shot['transition_in']['from_shot'] ?? null) === $before['id']
            && ! in_array($shot['transition_in']['kind'] ?? null, self::STATE_BREAKS, true)
            && is_string($shot['scene'] ?? null) && ($before['scene'] ?? null) === $shot['scene']
            && $opening['location'] !== null && $opening['location'] === ($before['location'] ?? null) && $opening['zone'] === ($before['zone'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @return array{location: ?string, zone: ?string} the location and the zone the shot opens in: those of its first use
     */
    public static function opening(array $shot): array
    {
        $opens = is_array($shot['uses'][0] ?? null) ? $shot['uses'][0] : [];

        return ['location' => is_string($opens['location'] ?? null) ? $opens['location'] : null, 'zone' => is_string($opens['zone'] ?? null) ? $opens['zone'] : null];
    }

    /**
     * The state a shot opens on that its own first frame does not declare, carried from what the source established earlier
     * in the story: the chain of story predecessors the source declares (transition_in.from_shot), each read at the
     * boundary where it ends (states.after), the nearest first. A value the shot declares at its first frame wins; a state or a
     * connection the chain establishes is carried with the shot, the action and the pointer of its evidence; nothing is
     * carried across a transition of STATE_BREAKS or past a shot the source does not have. Two sources that state different
     * values for the same subject at the opening of the shot (its first frame and the start states of its scene) are a
     * conflict, never decided silently. The same handoff always gives the same result, whichever shot is planned alone.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff it belongs to
     * @return array{resolver: string, states: array<string, array<string, mixed>>, connections: array<string, array<string, mixed>>, chain: list<string>, broken: ?array{shot_id: string, kind: string}, conflicts: list<array<string, mixed>>}
     */
    public static function inheritedState(array $shot, array $plan): array
    {
        $byId = [];

        foreach ((array) ($plan['shots'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $byId[$row['id']] = $row;
            }
        }

        $first = (array) ($shot['states']['frames']['first'] ?? $shot['states']['before'] ?? []);
        $declared = array_fill_keys(array_map('strval', array_keys((array) ($first['states'] ?? []))), true);
        $joined = array_fill_keys(array_map('strval', array_keys((array) ($first['connections'] ?? []))), true);
        $states = [];
        $connections = [];
        $chain = [];
        $broken = null;
        $current = $shot;

        while (count($chain) < count($byId)) {
            $from = (string) ($current['transition_in']['from_shot'] ?? '');
            $kind = (string) ($current['transition_in']['kind'] ?? '');

            if ($from === '' || ! isset($byId[$from]) || in_array($from, $chain, true) || $from === ($shot['id'] ?? null)) {
                break;
            }

            if (in_array($kind, self::STATE_BREAKS, true)) {
                $broken = ['shot_id' => (string) $current['id'], 'kind' => $kind];

                break;
            }

            $previous = $byId[$from];
            $chain[] = $from;
            $after = (array) ($previous['states']['after'] ?? []);

            foreach ((array) ($after['states'] ?? []) as $key => $row) {
                $key = (string) $key;

                if (! isset($declared[$key]) && ! isset($states[$key]) && is_array($row) && array_key_exists('value', $row)) {
                    $states[$key] = ['value' => $row['value'], 'subject_ref' => (string) ($row['subject_ref'] ?? explode('|', (string) $key)[0]), 'property' => (string) ($row['property'] ?? explode('|', (string) $key, 2)[1] ?? ''), 'from_shot' => $from, 'action_id' => self::actionOfMoment((string) ($row['moment'] ?? '')), 'evidence_ref' => $row['evidence_ref'] ?? null, 'basis' => $row['basis'] ?? null, 'path' => "shots/{$from}/states/after/states/{$key}"];
                }
            }

            foreach ((array) ($after['connections'] ?? []) as $ref => $row) {
                $ref = (string) $ref;

                if (! isset($joined[$ref]) && ! isset($connections[$ref]) && is_array($row)) {
                    $connections[$ref] = $row + ['from_shot' => $from, 'path' => "shots/{$from}/states/after/connections/{$ref}"];
                }
            }

            $current = $previous;
        }

        return ['resolver' => self::STATE_RESOLVER, 'states' => $states, 'connections' => $connections, 'chain' => $chain, 'broken' => $broken, 'conflicts' => self::openingConflicts($shot, $plan, $first)];
    }

    /** @return ?string the action a state moment of the handoff names (before:ACnn, after:ACnn), null for start */
    private static function actionOfMoment(string $moment): ?string
    {
        return preg_match('/^(?:before|after):(AC[0-9]{2,3})$/', $moment, $match) === 1 ? $match[1] : null;
    }

    /**
     * @param  array<string, mixed>  $first  the state the first frame of the shot shows
     * @return list<array{key: string, shot_value: mixed, scene_value: mixed, shot_path: string, scene_path: string}> every subject and property the first frame of the shot and the start states of its scene both state, with different values
     */
    private static function openingConflicts(array $shot, array $plan, array $first): array
    {
        $scene = null;

        foreach ((array) ($plan['content']['scene_plan']['scenes'] ?? []) as $row) {
            if (is_array($row) && ($row['id'] ?? null) === ($shot['scene'] ?? null)) {
                $scene = $row;
            }
        }

        $isOpening = (int) ($shot['timeline']['start_frame'] ?? -1) === (int) (self::sceneStartFrame($scene, $plan) ?? -2);
        $conflicts = [];

        foreach ($isOpening ? (array) ($scene['states'] ?? []) : [] as $index => $row) {
            if (! is_array($row) || ($row['moment'] ?? null) !== 'start') {
                continue;
            }

            $key = $row['subject_ref'].'|'.$row['property'];
            $stated = $first['states'][$key] ?? null;

            if (is_array($stated) && array_key_exists('value', $stated) && $stated['value'] !== ($row['value'] ?? null)) {
                $conflicts[] = ['key' => $key, 'shot_value' => $stated['value'], 'scene_value' => $row['value'] ?? null, 'shot_path' => "shots/{$shot['id']}/states/frames/first/states/{$key}", 'scene_path' => "content/scene_plan/scenes/{$scene['id']}/states/{$index}"];
            }
        }

        return $conflicts;
    }

    /** @return ?int the first frame of the first shot of a scene in the handoff */
    private static function sceneStartFrame(?array $scene, array $plan): ?int
    {
        $frames = [];

        foreach ($scene === null ? [] : (array) ($plan['shots'] ?? []) as $row) {
            if (is_array($row) && ($row['scene'] ?? null) === $scene['id']) {
                $frames[] = (int) ($row['timeline']['start_frame'] ?? 0);
            }
        }

        return $frames === [] ? null : min($frames);
    }

    public static function profileProblem(array $plan): ?string
    {
        $film = (array) ($plan['film'] ?? []);
        $rates = ($plan['version'] ?? null) === \App\Video\Moto\MotoShotFilmPlanner::VERSION_CAMERA ? self::CAMERA_FPS : [Moto3DShotDraft::FPS];

        return in_array($film['fps'] ?? null, $rates, true) && ($film['aspect_ratio'] ?? null) === '9:16'
            ? null
            : 'Profile shot là '.($film['aspect_ratio'] ?? 'chưa rõ').', '.($film['fps'] ?? 'chưa rõ').' FPS; Three.js hiện hỗ trợ 1080×1920, '.implode(' hoặc ', $rates).' FPS — không đổi FPS, crop khung hoặc kéo thời lượng.';
    }

    /**
     * The binding contract of the camera of a shot of moto-shots-handoff-v2: for every reference its camera is bound to
     * — the target, the framing references, the frame of reference, the focus, what a segment looks at, the rig of a
     * point of view and the two ends of a rack focus — the source its geometry comes from, the node it is read from,
     * whether that is ready, and the hash of the source. A reference with no source is reported by its own name; nothing
     * stands in for it.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff with a typed camera
     * @param  list<array<string, mixed>>  $assets  the real resources PHP resolved for the shot
     * @param  list<array{code: string, ref: string, state: string, message: string}>  $requirements  the requirements of the shot: an object of the set whose geometry is ready stands in the floor plan the shot pinned
     * @return list<array{ref: string, kind: ?string, roles: list<string>, needs: list<string>, by: list<string>, source: string, node: ?string, state: string, sha256: ?string, message: string}>
     */
    public static function cameraBindings(array $shot, array $assets, array $requirements = []): array
    {
        $bySemantic = [];
        $built = Moto3DFilmSet::builds($shot) ? [] : array_column(array_filter($requirements, static fn (array $row): bool => $row['code'] === 'geometry_profile' && $row['state'] === 'ready'), 'message', 'ref');

        foreach ($assets as $asset) {
            $bySemantic[(string) $asset['kind']][(string) $asset['semantic_ref']] = $asset;
        }

        $place = $shot['environment']['place'] ?? null;
        $registry = array_column(array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array')), null, 'semantic_ref');
        $setHash = isset($shot['film_set']['pin']) ? CanonicalJson::hash($shot['film_set']['pin']) : null;
        $rows = [];

        foreach ((array) ($shot['camera']['bindings'] ?? []) as $binding) {
            $ref = (string) $binding['ref'];
            $kind = $binding['kind'] ?? null;
            $needs = implode(', ', (array) $binding['needs']);
            $model = $bySemantic['model']['vehicle'] ?? null;
            $node = $bySemantic['part_node'][$ref] ?? null;
            $record = $registry[$ref] ?? null;
            $row = match (true) {
                in_array($kind, ['prop', 'object', 'zone', 'feature'], true) && is_array($record) => ['source' => 'film_set', 'node' => is_string($record['runtime_ref'] ?? null) ? $record['runtime_ref'] : null, 'state' => 'ready', 'sha256' => $setHash, 'message' => "{$ref} đọc từ bối cảnh dựng bằng code: ".(($record['runtime_ref'] ?? null) ?? 'hộp tĩnh của vùng').' ('.($record['profile']['profile_id'] ?? $kind).').'],
                $kind === 'vehicle' => ['source' => 'model', 'node' => null, 'state' => $model === null ? 'missing' : 'ready', 'sha256' => $model['sha256'] ?? null, 'message' => $model === null ? "Camera gắn vào {$ref} ({$needs}) nhưng chưa có Mô hình Moto 3D dùng được." : "{$ref} đọc từ Mô hình Moto 3D đang dùng."],
                $kind === 'part' => ['source' => 'model_part', 'node' => $node['node'] ?? null, 'state' => $node === null ? 'missing' : 'ready', 'sha256' => $node['sha256'] ?? null, 'message' => $node === null ? "Camera gắn vào {$ref} ({$needs}) nhưng part này không có node trong Mô hình Moto 3D đang dùng." : "{$ref} đọc từ node {$node['node']} của Mô hình Moto 3D."],
                $kind === 'character' => ['source' => 'character_rig', 'node' => in_array('rig_transform', (array) $binding['needs'], true) ? 'head' : 'chest', 'state' => 'ready', 'sha256' => null, 'message' => in_array('rig_transform', (array) $binding['needs'], true) ? "{$ref}: điểm nhìn lấy từ khung đầu của người nộm, không lấy gốc dưới chân." : "{$ref} đọc từ người nộm của shot."],
                $kind === 'location' => ['source' => 'environment', 'node' => substr($ref, 9), 'state' => is_array($place) ? 'ready' : 'missing', 'sha256' => is_array($place) ? CanonicalJson::hash($place) : null, 'message' => is_array($place) ? "{$ref} là hệ trục của bối cảnh dựng từ địa điểm của shot." : "Camera đo trong {$ref} nhưng shot không có dữ liệu địa điểm để dựng hệ trục."],
                isset($built[$ref]) => ['source' => 'environment', 'node' => substr($ref, (int) strpos($ref, '/') + 1), 'state' => 'ready', 'sha256' => $shot['environment']['uses'][0]['environment']['manifest_sha256'] ?? null, 'message' => $built[$ref]],
                in_array($kind, ['prop', 'object'], true) => ['source' => 'none', 'node' => null, 'state' => 'missing', 'sha256' => null, 'message' => "Camera gắn vào {$ref} ({$needs}) nhưng {$ref} chưa có profile hoặc converter hình học — không thay bằng part, tâm xe hay tâm địa điểm."],
                default => ['source' => 'none', 'node' => null, 'state' => 'missing', 'sha256' => null, 'message' => "Camera gắn vào {$ref} ({$needs}) nhưng chưa có điểm, vùng hình học hoặc binding tọa độ — không thay bằng tâm xe hay tâm địa điểm."],
            };
            $rows[] = ['ref' => $ref, 'kind' => $kind, 'roles' => array_values((array) $binding['roles']), 'needs' => array_values((array) $binding['needs']), 'by' => array_values((array) $binding['by'])] + $row;
        }

        return $rows;
    }

    /**
     * The timeline index names, for every shot of the handoff, its place on the film clock, the source actions it plays
     * (action_ids) and the location and zone it opens in (its first use), so that a shot whose action goes on into the
     * next one can be laid out to hand it over where the next one opens.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff
     * @param  list<array<string, mixed>>  $assets  the real resources PHP resolved for the shot, each with its semantic reference, ids, hash, pin and role
     * @param  ?list<array{code: string, ref: string, required_for: string, state: string, message: string}>  $requirements  what the shot needs to be laid out and to be performed in full, each ready, missing, unsupported or stale; null reads requirements() of the plan alone
     * @param  array<string, string>  $fingerprints  semantic_fingerprint and asset_fingerprint of the source, kept with the pins
     * @return array{version: string, shot_id: string, source_fingerprint: string, film: mixed, frame_policy: mixed, shot: array<string, mixed>, timeline_index: list<array<string, mixed>>, action_ledger: list<array<string, mixed>>, resources: array{parts: list<array<string, mixed>>, connections: list<array<string, mixed>>}, execution_bindings: array{catalog_version: mixed, actions: list<array<string, mixed>>, operations: list<array<string, mixed>>}, assets: list<array<string, mixed>>, capabilities: array{level: string, requirements: list<array<string, mixed>>}, pins: array<string, mixed>}
     */
    public static function inputs(array $shot, array $plan, string $fingerprint, array $assets = [], ?array $requirements = null, array $fingerprints = []): array
    {
        $requirements ??= self::requirements($shot, $plan);
        $ids = array_column($shot['actions'], 'action_id');
        $operations = array_values(array_unique(array_filter(array_column($shot['actions'], 'operation'), 'is_string')));
        $previous = null;
        $index = [];

        foreach ((array) $plan['shots'] as $row) {
            $index[] = ['id' => $row['id'], 'scene' => $row['scene'], 'order' => $row['order'], 'previous_shot' => $previous]
                + array_intersect_key((array) $row['timeline'], array_flip(['film_start_ms', 'film_end_ms', 'start_frame', 'end_frame', 'frame_count']))
                + ['action_ids' => array_values(array_map('strval', array_column(array_filter((array) ($row['actions'] ?? []), 'is_array'), 'action_id')))]
                + self::opening($row);
            $previous = $row['id'];
        }

        $parts = [];
        $connections = [];

        foreach ((array) $shot['appearance'] as $entry) {
            if (str_starts_with((string) $entry['ref'], 'part:')) {
                $parts[substr((string) $entry['ref'], 5)] = true;
            } elseif (str_starts_with((string) $entry['ref'], 'connection:')) {
                $connections[substr((string) $entry['ref'], 11)] = true;
            }
        }

        $design = (array) ($plan['content']['design'] ?? []);
        $typed = \App\Video\Moto\MotoShotFilmSource::typedCamera($shot);
        $cameraBindings = $typed ? self::cameraBindings($shot, $assets, $requirements) : [];
        $requirements = self::withCameraBindings($requirements, $cameraBindings);

        return [
            'version' => $typed ? self::VERSION_CAMERA : self::VERSION,
            'shot_id' => $shot['id'],
            'source_fingerprint' => $fingerprint,
            'film' => $plan['film'],
            'frame_policy' => $plan['frame_policy'],
            'shot' => $shot,
            'timeline_index' => $index,
            'action_ledger' => array_values(array_filter((array) $plan['ledger'], static fn (array $row): bool => in_array($row['action_id'], $ids, true))),
            'resources' => [
                'parts' => array_values(array_map(
                    static fn (array $part): array => array_intersect_key($part, array_flip(self::PART_KEYS)),
                    array_filter((array) ($design['parts'] ?? []), static fn (array $part): bool => isset($parts[(string) $part['id']])),
                )),
                'connections' => array_values(array_filter((array) ($design['connections'] ?? []), static fn (array $connection): bool => isset($connections[(string) $connection['id']]))),
            ],
            'execution_bindings' => [
                'catalog_version' => $plan['execution_catalog']['version'] ?? null,
                'actions' => array_values(array_map(static fn (array $action): array => array_intersect_key($action, array_flip(['action_id', 'operation', 'phase', 'execution', 'execution_gap'])), $shot['actions'])),
                'operations' => array_values(array_filter((array) ($plan['execution_catalog']['operations'] ?? []), static fn (array $operation): bool => in_array($operation['id'] ?? null, $operations, true))),
            ],
            ...($typed ? ['camera_bindings' => $cameraBindings] : []),
            'assets' => array_values($assets),
            'capabilities' => ['level' => self::level($requirements), 'requirements' => array_values($requirements)],
            'pins' => $fingerprints + ['sources' => $plan['sources'], 'versions' => $plan['versions'] ?? null, 'execution_gaps' =>array_values(array_filter((array) $plan['execution_gaps'], static fn (array $row): bool => in_array($row['source_action_id'], $ids, true)))]
                + ($typed ? ['camera_intent_hash' => $shot['camera']['intent_hash'] ?? null, 'camera_catalog' => $plan['versions']['camera_catalog'] ?? null] : []),
        ];
    }

    /**
     * What a shot needs from the plan alone, before any asset is looked up: the film profile the runtime plays, a
     * geometry for every prop and object it shows or aims at, a binding for every feature and zone the camera aims at,
     * and for every action a behaviour of the pinned catalog that performs it, whole in this shot — or a recipe of the
     * film set that plays it and supplies every role the source records as missing; a role no recipe supplies keeps the
     * execution gap of the source a gap. A shot that pins a floor plan has no film set: what stands in the floor plan is
     * told by Video3DSourceService, and everything else of the set is missing here.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff
     * @return list<array{code: string, ref: string, required_for: string, state: string, message: string}>
     */
    public static function requirements(array $shot, array $plan): array
    {
        $profile = self::profileProblem($plan);
        $rows = [self::requirement('film_profile', 'film', 'layout', $profile === null ? 'ready' : 'unsupported', $profile ?? 'Profile phim được runtime 3D hỗ trợ.')];
        $aims = \App\Video\Moto\MotoShotFilmSource::typedCamera($shot)
            ? array_values(array_map('strval', array_column((array) ($shot['camera']['bindings'] ?? []), 'ref')))
            : array_values(array_unique(array_filter([(string) ($shot['camera']['target_ref'] ?? ''), ...array_column((array) ($shot['camera']['path'] ?? []), 'look_at_ref')])));

        $builds = Moto3DFilmSet::builds($shot);
        $resolved = $builds ? array_column(Moto3DFilmSet::resolvable($shot), null, 'ref') : [];

        foreach (array_values(array_unique([...(array) $shot['in_frame'], ...$aims])) as $ref) {
            $problem = array_key_exists($ref, $resolved) ? $resolved[$ref]['problem'] : ($builds ? "{$ref} không có trong dữ liệu của shot để giải hình học." : "{$ref} không có hình học trong mặt bằng mà shot ghim.");

            if (str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) {
                $rows[] = $problem === null
                    ? self::requirement('geometry_profile', $ref, 'layout', 'ready', "{$ref} có profile hình học từ thư viện dựng bối cảnh (".Moto3DFilmSet::VERSION.').')
                    : self::requirement('geometry_profile', $ref, 'layout', 'missing', "{$problem} Không thay bằng part mà nó tham khảo.");
            } elseif (str_starts_with($ref, 'feature:') || str_starts_with($ref, 'zone:')) {
                $rows[] = $problem === null
                    ? self::requirement('camera_binding', $ref, 'layout', 'ready', "{$ref} có vùng hình học do code dựng (".Moto3DFilmSet::VERSION.').')
                    : self::requirement('camera_binding', $ref, 'layout', 'missing', "{$problem} Không thay bằng tâm xe hay tâm địa điểm.");
            }
        }

        $behaviors = Moto3DBehaviorCatalog::ids();

        foreach ((array) $shot['actions'] as $action) {
            $ref = 'action:'.$action['action_id'];
            $behavior = $action['execution']['behavior_id'] ?? null;
            $recipe = $builds ? Moto3DFilmSet::recipe((array) $action, static fn (string $object): ?string => Moto3DFilmSet::componentTypeOf($shot, $object)) : null;
            $unfilled = $recipe === null ? (array) ($action['execution']['missing'] ?? []) : Moto3DFilmSet::recipeUnfilled($recipe, (array) $action);

            if ($recipe !== null && $unfilled === [] && ($action['phase'] === 'whole' || ($recipe['continuation'] ?? false) === true)) {
                $rows[] = self::requirement($action['phase'] === 'whole' ? 'behavior' : 'action_continuation', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} được diễn bằng recipe {$recipe['id']} → {$recipe['behavior_id']} (thư viện động tác ".Moto3DBehaviorCatalog::version(Moto3DBehaviorCatalog::filmSha256()).', '.Moto3DFilmSet::VERSION.')'.($action['phase'] === 'whole' ? '' : ", một đồng hồ action qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms)").'; operation và các trường đánh giá của nguồn giữ nguyên.');
            } elseif ($action['phase'] !== 'whole') {
                $rows[] = self::requirement('action_continuation', $ref, 'full', 'unsupported', "{$action['action_id']} {$action['operation']} đi qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms): runtime chưa giữ hình học trung gian qua cut, không chạy lại từ đầu.");
            } elseif (! is_string($behavior) || ! in_array($behavior, $behaviors, true)) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} chưa có behavior thực thi trong catalog đã ghim.");
            } elseif ($recipe !== null && $unfilled !== []) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} còn thiếu vai ".implode(', ', array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['behavior_role'] ?? '?') : '?', $unfilled))." mà nguồn đã ghi nhận và recipe {$recipe['id']} không bù.");
            } elseif (($action['execution']['missing'] ?? []) !== [] || ($action['execution_gap'] ?? false) === true) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} còn thiếu binding hoặc converter mà nguồn đã ghi nhận.");
            } else {
                $rows[] = self::requirement('behavior', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} có behavior {$behavior}.");
            }
        }

        return $rows;
    }

    /**
     * The requirements of a shot with the camera bindings of its input: a reference the camera is bound to that has no
     * geometry in this input (cameraBindings() not ready) is a missing requirement of the layout, in place of a ready row
     * the plan alone gave for it, so the level of the input never reads complete while a binding of its camera is missing.
     *
     * @param  list<array{code: string, ref: string, required_for: string, state: string, message: string}>  $requirements
     * @param  list<array<string, mixed>>  $cameraBindings  cameraBindings() of the shot
     * @return list<array{code: string, ref: string, required_for: string, state: string, message: string}>
     */
    public static function withCameraBindings(array $requirements, array $cameraBindings): array
    {
        $missing = [];

        foreach ($cameraBindings as $binding) {
            if (($binding['state'] ?? null) !== 'ready') {
                $missing[(string) $binding['ref']] = self::requirement('camera_binding', (string) $binding['ref'], 'layout', 'missing', (string) $binding['message']);
            }
        }

        $kept = array_values(array_filter($requirements, static fn (array $row): bool => ! (isset($missing[$row['ref']]) && $row['state'] === 'ready')));
        $open = array_column(array_filter($kept, static fn (array $row): bool => $row['state'] !== 'ready'), 'ref');

        return [...$kept, ...array_values(array_filter($missing, static fn (array $row): bool => ! in_array($row['ref'], $open, true)))];
    }

    /**
     * @param  array<string, mixed>  $plan  the handoff
     * @return ?array{read_ms: int, hero_read_ms: int, hero_refs: list<string>, level: string, path: string} how long the handoff asks a result to stay readable (content.policy.results) with its pointer; null when the handoff states none
     */
    public static function resultsPolicy(array $plan): ?array
    {
        $policy = $plan['content']['policy']['results'] ?? null;

        if (! is_array($policy) || ! is_int($policy['read_ms'] ?? null) || ! is_int($policy['hero_read_ms'] ?? null)) {
            return null;
        }

        return [
            'read_ms' => $policy['read_ms'],
            'hero_read_ms' => $policy['hero_read_ms'],
            'hero_refs' => array_values(array_filter((array) ($policy['hero_refs'] ?? []), 'is_string')),
            'level' => is_string($policy['level'] ?? null) ? $policy['level'] : 'warning',
            'path' => self::RESULTS_POLICY_PATH,
        ];
    }

    /**
     * What the frames of a shot of moto-shots-handoff-v2 must show, read from its structured fields alone by the visibility
     * rules of the film-set rules (Moto3DFilmSet::rules()['visibility']): must_show, results, in_frame, off_frame,
     * composition.primary_focus, the actions a person plays and the framing and technique of the camera segments over each
     * window. Each requirement keeps the window of its source item — the frames the source gives it by the pinned frame
     * policy, its milliseconds when it gives none, never cut at the end of a step —, the rule that read it, the reference the
     * runtime builds for it (the film set registry) and the pointers it was read from. A set object a detail rule of
     * visibility.active_region reads while actions of the shot over its window name it among their subject_refs is measured
     * on its active region (region kind active, those actions and their steps, their subject_refs among the pointers): the
     * props the execution mounts on it that those steps use, which the camera check resolves. Nothing a behavior expects is
     * a requirement here: an expected result is read on the frames only when a requirement of results links it (same
     * source action, same subject; the compiler links them). A part of the vehicle a rule of visibility.part_regions reads
     * is measured on the region the model gives it (partRegion()): the geometry of its binding between the two anchors, the
     * lens of a lamp, the exposed structure of a carrier with the checks and tolerances of that region added. A shot whose
     * composition and camera texts name one view of the vehicle (Moto3DFilmSet::subjectView()) holds it on every frame:
     * REQ.view, rule view, region kind view with the view, its azimuths and the tolerance of subject_views, its source
     * pointers the texts that name it.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff with its film set (film_set.registry) or the objects of the floor plan it pinned (floor_plan), and the results policy of the handoff (results_policy)
     * @param  array<string, string>  $steps  the step id of every source action of the shot (Moto3DFilmShotAdapter::actionMap())
     * @param  int  $minFrames  result.min_frames of the tolerances
     * @param  array<string, mixed>|null  $manifest  the manifest of the model in use (parts with kind and anchors, validation.build.geometry_bindings); null reads no part region
     * @return array{rules: array{version: string, sha256: string}, required: list<array<string, mixed>>, problems: list<array<string, mixed>>} the requirements (composition.required of Moto3DShotPlan 1.6.0) and what the source leaves wrong or open: a window the source gives wrong (error), a reference the set builds nothing for (an error when the requirement is mandatory), a region the model cannot give (an error when the requirement is mandatory), a result window shorter than the read time of the policy (at the level of the policy), a place named as a thing to see (warning)
     */
    public static function visibility(array $shot, array $steps, int $minFrames, ?array $manifest = null): array
    {
        $rules = (array) (Moto3DFilmSet::rules()['visibility'] ?? []);
        $shotId = (string) $shot['id'];
        $timeline = (array) $shot['timeline'];
        $fps = (int) $timeline['fps'];
        $count = (int) $timeline['frame_count'];
        $base = 'shots/'.$shotId;
        $registry = array_column(array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array')), null, 'semantic_ref');
        $policy = is_array($shot['results_policy'] ?? null) ? $shot['results_policy'] : null;
        $required = [];
        $problems = [];
        $frameOf = static fn (int $ms): int => MotoShotFilmPlanner::boundaryFrame((int) $timeline['film_start_ms'] + $ms, $fps) - (int) $timeline['start_frame'];
        $problem = static function (string $code, string $severity, string $pointer, string $message, array $fields = []) use ($shotId): array {
            return ['code' => $code, 'severity' => $severity, 'shot_id' => $shotId, 'path' => '/'.$pointer, 'message' => $message] + $fields;
        };

        $window = static function (array $item, string $startKey, string $endKey, string $pointer) use ($frameOf, $timeline, $count, $problem, &$problems): ?array {
            $start = $item[$startKey] ?? null;
            $end = $item[$endKey] ?? null;

            if (! is_int($start) || ! is_int($end)) {
                $problems[] = $problem('plan.requirement_window', 'error', $pointer, "{$pointer}: nguồn không cho {$startKey}/{$endKey} — không suy ra cửa sổ phải thấy.");

                return null;
            }

            $from = $frameOf($start);
            $to = $frameOf($end);

            if (is_int($item['start_frame'] ?? null) && is_int($item['end_frame'] ?? null)) {
                $given = [$item['start_frame'] - (int) $timeline['start_frame'], $item['end_frame'] - (int) $timeline['start_frame']];

                if ($given !== [$from, $to]) {
                    $problems[] = $problem('plan.requirement_window', 'error', $pointer, "{$pointer}: khung nguồn {$item['start_frame']}–{$item['end_frame']} không khớp {$start}–{$end} ms theo frame policy đã ghim (khung shot {$from}–{$to}) — nguồn sai, không tự chọn bên nào.", ['expected' => [$from, $to], 'actual' => $given]);

                    return null;
                }
            }

            if ($from < 0 || $to > $count || $to <= $from) {
                $problems[] = $problem('plan.requirement_window', 'error', $pointer, "{$pointer}: cửa sổ {$start}–{$end} ms (khung {$from}–{$to}) rỗng hoặc ra ngoài shot 0–{$count} khung.", ['expected' => [0, $count], 'actual' => [$from, $to]]);

                return null;
            }

            return ['from' => $from, 'to' => $to, 'from_ms' => $start, 'to_ms' => $end];
        };

        $segments = [];

        foreach (array_values(array_filter((array) ($shot['camera']['path'] ?? []), 'is_array')) as $index => $segment) {
            if (is_int($segment['start_ms'] ?? null) && is_int($segment['end_ms'] ?? null)) {
                $segments[] = ['from' => $frameOf($segment['start_ms']), 'to' => $frameOf($segment['end_ms']), 'technique' => (string) ($segment['technique'] ?? ''), 'framing' => (string) ($segment['framing'] ?? ''), 'pointer' => "{$base}/camera/path/{$index}"];
            }
        }

        $over = static fn (int $from, int $to): array => array_values(array_filter($segments, static fn (array $segment): bool => $segment['from'] < $to && $segment['to'] > $from));
        $form = static function (string $ref, int $from, int $to) use ($over, $rules): array {
            $seen = $over($from, $to);
            $sweeping = array_values(array_filter($seen, static fn (array $segment): bool => in_array($segment['technique'], (array) $rules['sweep_techniques'], true) && in_array($segment['framing'], (array) $rules['detail_framings'], true)));

            if (($ref === 'vehicle' || str_starts_with($ref, 'character:')) && $seen !== [] && array_diff(array_column($seen, 'framing'), (array) $rules['whole_framings']) === []) {
                return ['whole', $seen];
            }

            return $sweeping !== [] ? ['sweep', $sweeping] : ['detail', $seen];
        };
        $readFrames = static function (array $sourceRefs) use ($policy, $fps, $minFrames): int {
            if ($policy === null) {
                return $minFrames;
            }

            $ms = array_intersect($sourceRefs, $policy['hero_refs']) !== [] ? $policy['hero_read_ms'] : $policy['read_ms'];

            return max($minFrames, (int) ceil($ms * $fps / 1000 - 1e-9));
        };

        $regionRules = array_column(array_values(array_filter([$rules['part_regions']['binding'] ?? null, $rules['part_regions']['lamp'] ?? null, $rules['part_regions']['carrier'] ?? null], 'is_array')), null, 'region');
        $add = static function (string $id, string $ref, string $ruleId, array $at, array $sourceRefs, ?int $read = null, array $region = []) use ($rules, $registry, $shot, $problem, $policy, $regionRules, &$required, &$problems): void {
            $rule = (array) $rules['rules'][$ruleId];
            $byRegion = isset($region['contract']) ? (array) ($regionRules[$region['kind']] ?? []) : [];
            $rule['checks'] = array_values(array_unique([...(array) $rule['checks'], ...(array) ($byRegion['checks'] ?? [])]));
            $rule['tolerance_refs'] = array_values(array_unique([...(array) $rule['tolerance_refs'], ...(array) ($byRegion['tolerance_refs'] ?? [])]));
            $runtime = $ref === 'vehicle' || preg_match('/^(part:P[0-9]{2,3}|character:CH[0-9]{2})$/', $ref) === 1 ? $ref : ($registry[$ref]['runtime_ref'] ?? $shot['floor_plan'][$ref] ?? null);
            $members = str_starts_with($ref, 'feature:') ? array_values(array_filter((array) ($registry[$ref]['members'] ?? []), static fn (mixed $member): bool => is_string($member) && preg_match('/^part:P[0-9]{2,3}$/', $member) === 1)) : [];
            $unbound = str_starts_with($ref, 'feature:') ? $members === [] : ! is_string($runtime);

            if ($unbound) {
                $problems[] = $problem('plan.requirement_unbound', $rule['mandatory'] ? 'error' : 'warning', $sourceRefs[0], "{$id}: bối cảnh phim không dựng gì cho {$ref} (registry của film set) nên không đo được nó trên khung — không thay bằng vật khác.", ['requirement_id' => $id, 'semantic_ref' => $ref, 'mandatory' => $rule['mandatory']]);
            }

            $frames = $at['to'] - $at['from'];
            $needed = $rule['frames'] === 'read' ? (int) $read : $frames;

            if ($needed > $frames) {
                $problems[] = $problem('planner.policy_limit', ($policy['level'] ?? 'warning') === 'warning' ? 'warning' : 'error', $sourceRefs[0], "{$id}: cửa sổ nguồn chỉ có {$frames} khung, thời gian đọc của chính sách kết quả cần {$needed} — giới hạn ở mức chính sách nguồn, không thêm khung.", ['requirement_id' => $id, 'expected' => $needed, 'actual' => $frames, 'policy' => $policy === null ? null : $policy['path']]);
            }

            $required[] = [
                'id' => $id,
                'target' => $ref,
                'runtime_ref' => str_starts_with($ref, 'feature:') ? null : (is_string($runtime) ? $runtime : null),
                'scope' => (string) $rule['scope'],
                'region' => ($region === [] ? ['kind' => $members === [] ? (string) $rule['region'] : 'parts'] : $region) + ($members === [] ? [] : ['parts' => $members]),
                'from_ms' => $at['from_ms'],
                'to_ms' => $at['to_ms'],
                'from_frame' => $at['from'],
                'to_frame_exclusive' => $at['to'],
                'aggregation' => (string) $rule['aggregation'],
                'rule' => $ruleId,
                'mandatory' => (bool) $rule['mandatory'],
                'checks' => array_values((array) $rule['checks']),
                'min_visible' => (float) $rule['min_visible'],
                'min_frames' => max(1, min($needed, $frames)),
                'tolerance_refs' => array_values((array) $rule['tolerance_refs']),
                'source_refs' => array_values(array_unique($sourceRefs)),
                'links' => ['expected_results' => []],
            ];
        };
        $place = static function (string $ref, string $pointer) use ($problem, &$problems): bool {
            if (preg_match(self::VISIBLE_REF, $ref) === 1) {
                return false;
            }

            $problems[] = $problem('plan.requirement_place', 'warning', $pointer, "{$pointer}: {$ref} là một nơi chốn, không phải vật nhìn thấy — không sinh yêu cầu nhìn thấy cho nó.", ['semantic_ref' => $ref]);

            return true;
        };

        $activeRules = (array) ($rules['active_region']['rules'] ?? []);
        $active = static function (string $ref, string $ruleId, array $at) use ($shot, $steps, $activeRules, $base): array {
            if (! str_starts_with($ref, 'object:') || ! in_array($ruleId, $activeRules, true)) {
                return [[], []];
            }

            $actions = [];
            $pointers = [];

            foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $index => $action) {
                $actionId = (string) ($action['action_id'] ?? '');
                $overlaps = is_int($action['start_ms'] ?? null) && is_int($action['end_ms'] ?? null) && $action['start_ms'] < $at['to_ms'] && $action['end_ms'] > $at['from_ms'];

                if ($actionId !== '' && $overlaps && in_array($ref, array_map('strval', (array) ($action['subject_refs'] ?? [])), true)) {
                    $actions[] = $actionId;
                    $pointers[] = "{$base}/actions/{$index}/subject_refs";
                }
            }

            if ($actions === []) {
                return [[], []];
            }

            $stepIds = array_values(array_filter(array_map(static fn (string $action): ?string => $steps[$action] ?? null, $actions)));

            return [['kind' => 'active', 'action_ids' => $actions, 'step_ids' => $stepIds], $pointers];
        };

        $shown = [];

        foreach (array_values(array_filter((array) ($shot['must_show'] ?? []), 'is_array')) as $index => $item) {
            $ref = (string) ($item['ref'] ?? '');
            $pointer = "{$base}/must_show/{$index}";
            $at = $window($item, 'start_ms', 'end_ms', $pointer);

            if ($place($ref, $pointer) || $at === null) {
                continue;
            }

            $shown[$ref][] = $at;
            [$kind, $by] = $form($ref, $at['from'], $at['to']);
            [$region, $workedBy] = $active($ref, "must_show.{$kind}", $at);
            $region = $region === [] ? self::partRegion($rules, $manifest, $ref, "must_show.{$kind}", "REQ.must_show.{$index}", $pointer, $problems, $shotId) : $region;
            $add("REQ.must_show.{$index}", $ref, "must_show.{$kind}", $at, [$pointer, ...array_column($by, 'pointer'), ...$workedBy], null, $region);
        }

        $focus = $shot['composition']['primary_focus'] ?? null;

        if (is_string($focus) && $focus !== '' && ! isset($shown[$focus]) && ! $place($focus, "{$base}/composition/primary_focus")) {
            $at = ['from' => 0, 'to' => $count, 'from_ms' => 0, 'to_ms' => (int) $timeline['duration_ms']];
            [$kind, $by] = $form($focus, 0, $count);
            [$region, $workedBy] = $active($focus, "primary_focus.{$kind}", $at);
            $region = $region === [] ? self::partRegion($rules, $manifest, $focus, "primary_focus.{$kind}", 'REQ.primary_focus', "{$base}/composition/primary_focus", $problems, $shotId) : $region;
            $add('REQ.primary_focus', $focus, "primary_focus.{$kind}", $at, ["{$base}/composition/primary_focus", ...array_column($by, 'pointer'), ...$workedBy], null, $region);
        }

        foreach (array_values(array_filter((array) ($shot['results'] ?? []), 'is_array')) as $index => $result) {
            $pointer = "{$base}/results/{$index}";
            $at = $window($result, 'at_ms', 'until_ms', $pointer);
            $sourceRefs = array_values(array_filter((array) ($result['source_refs'] ?? []), 'is_string'));
            $actions = array_values(array_filter(array_map(static fn (string $ref): ?string => preg_match('/^action:(AC[0-9]{2,3}):result$/', $ref, $match) === 1 ? $match[1] : null, $sourceRefs)));
            $region = ['kind' => 'result', 'action_ids' => $actions, 'step_ids' => array_values(array_filter(array_map(static fn (string $action): ?string => $steps[$action] ?? null, $actions)))];

            if ($at === null) {
                continue;
            }

            $framings = array_column($over($at['from'], $at['to']), 'framing');
            $ruleId = $framings !== [] && array_diff($framings, (array) $rules['detail_framings']) === [] ? 'results.detail' : 'results';

            foreach (array_values((array) ($result['must_show_refs'] ?? [])) as $k => $ref) {
                $ref = (string) $ref;

                if (! $place($ref, "{$pointer}/must_show_refs/{$k}")) {
                    $add("REQ.results.{$index}.{$ref}", $ref, $ruleId, $at, [$pointer, "{$pointer}/must_show_refs/{$k}"], $readFrames($sourceRefs), $region);
                }
            }
        }

        foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $index => $action) {
            $actionId = (string) ($action['action_id'] ?? '');
            $people = preg_grep('/^character:CH[0-9]{2}$/', array_map('strval', (array) ($action['actor_refs'] ?? [])));

            if ($people === [] || ! is_int($action['start_ms'] ?? null) || ! is_int($action['end_ms'] ?? null)) {
                continue;
            }

            foreach (array_map('strval', (array) ($action['subject_refs'] ?? [])) as $ref) {
                $overlap = null;

                foreach ($shown[$ref] ?? [] as $at) {
                    $from = max($at['from'], $frameOf($action['start_ms']));
                    $to = min($at['to'], $frameOf($action['end_ms']));

                    if ($to > $from && array_intersect(array_column($over($from, $to), 'framing'), (array) $rules['whole_framings']) === []) {
                        $overlap = ['from' => $from, 'to' => $to, 'from_ms' => max($at['from_ms'], $action['start_ms']), 'to_ms' => min($at['to_ms'], $action['end_ms'])];

                        break;
                    }
                }

                if ($overlap !== null) {
                    $add("REQ.interaction.{$actionId}", $ref, 'interaction', $overlap, ["{$base}/actions/{$index}", "{$base}/actions/{$index}/subject_refs"], $readFrames([]), ['kind' => 'action_path', 'action_ids' => [$actionId], 'step_ids' => array_values(array_filter([$steps[$actionId] ?? null]))]);

                    break;
                }
            }
        }

        $shotWindow = ['from' => 0, 'to' => $count, 'from_ms' => 0, 'to_ms' => (int) $timeline['duration_ms']];

        foreach (['in_frame' => 'in_frame.presence', 'off_frame' => 'off_frame.absent'] as $field => $ruleId) {
            foreach (array_values((array) ($shot[$field] ?? [])) as $index => $ref) {
                $ref = (string) $ref;

                if (preg_match(self::VISIBLE_REF, $ref) === 1) {
                    $add("REQ.{$field}.{$index}", $ref, $ruleId, $shotWindow, ["{$base}/{$field}/{$index}"], $readFrames([]));
                } elseif ($field === 'off_frame') {
                    $place($ref, "{$base}/{$field}/{$index}");
                }
            }
        }

        $view = isset($rules['rules']['view']) ? Moto3DFilmSet::subjectView($shot, array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'))) : null;

        if ($view !== null) {
            $add('REQ.view', 'vehicle', 'view', $shotWindow, array_values(array_unique(array_map(static fn (array $row): string => ltrim((string) $row['pointer'], '/'), $view['evidence']))), null, ['kind' => 'view', 'view' => $view['view'], 'relative_deg' => $view['relative_deg'], 'tolerance_deg' => $view['tolerance_deg']]);
        }

        return ['rules' => ['version' => (string) ($rules['version'] ?? ''), 'sha256' => Moto3DFilmSet::sha256()], 'required' => $required, 'problems' => $problems];
    }

    /**
     * The region a part of the vehicle a requirement reads is measured on, by the part regions of the visibility rules
     * (visibility.part_regions, in their fixed order): a part the model builds by a geometry binding between two anchors
     * of its own (start_anchor and end_anchor: straight_tube) on the geometry between them (span; an anchor the part
     * lacks in the model is a region the model cannot give, reported here, never replaced; a binding without its own two
     * anchors, as crest_under_tube, gives no span); else a lamp of lamp.kinds on its lens (lens); else a carrier of carrier.kinds
     * on its exposed structure (exposed); else no region of its own. Nothing outside a rule of part_regions.rules, a
     * reference that is no part, rules without part_regions (v2) or no model.
     *
     * @param  array<string, mixed>  $rules  the visibility rules
     * @param  array<string, mixed>|null  $manifest  the manifest of the model in use
     * @param  list<array<string, mixed>>  $problems  where a region the model cannot give is reported
     * @return array<string, mixed> the region (kind, contract, and for span binding_id and anchors), [] for none
     */
    private static function partRegion(array $rules, ?array $manifest, string $ref, string $ruleId, string $requirementId, string $pointer, array &$problems, string $shotId): array
    {
        $regions = $rules['part_regions'] ?? null;

        if (! is_array($regions) || $manifest === null || preg_match('/^part:(P[0-9]{2,3})$/', $ref, $match) !== 1 || ! in_array($ruleId, (array) ($regions['rules'] ?? []), true)) {
            return [];
        }

        $part = array_column(array_values(array_filter((array) ($manifest['parts'] ?? []), 'is_array')), null, 'part_id')[$match[1]] ?? null;

        if ($part === null) {
            return [];
        }

        $contract = (string) $regions['contract'];
        $binding = array_column(array_values(array_filter((array) ($manifest['validation']['build']['geometry_bindings'] ?? []), 'is_array')), null, 'part_id')[$match[1]] ?? null;

        if (is_array($binding) && isset($binding['start_anchor'], $binding['end_anchor'])) {
            $anchors = [(string) $binding['start_anchor'], (string) $binding['end_anchor']];
            $missing = array_values(array_diff($anchors, array_map('strval', array_column(array_values(array_filter((array) ($part['anchors'] ?? []), 'is_array')), 'id'))));

            if ($missing !== []) {
                $mandatory = (bool) ($rules['rules'][$ruleId]['mandatory'] ?? true);
                $problems[] = ['code' => 'plan.requirement_region', 'severity' => $mandatory ? 'error' : 'warning', 'shot_id' => $shotId, 'path' => '/'.$pointer, 'message' => "{$requirementId}: {$ref} dựng theo binding {$binding['binding_id']} nhưng model thiếu anchor ".implode(', ', $missing).' của binding — không đo được vùng ống giữa hai anchor, không thay bằng cả part.', 'requirement_id' => $requirementId, 'semantic_ref' => $ref, 'binding_id' => (string) $binding['binding_id'], 'missing' => $missing, 'mandatory' => $mandatory];
            }

            return ['kind' => (string) $regions['binding']['region'], 'contract' => $contract, 'binding_id' => (string) $binding['binding_id'], 'anchors' => $anchors];
        }

        foreach (['lamp', 'carrier'] as $group) {
            if (in_array((string) ($part['kind'] ?? ''), (array) ($regions[$group]['kinds'] ?? []), true)) {
                return ['kind' => (string) $regions[$group]['region'], 'contract' => $contract];
            }
        }

        return [];
    }

    /**
     * @param  string  $requiredFor  layout or full
     * @param  string  $state  ready, missing, unsupported or stale
     * @return array{code: string, ref: string, required_for: string, state: string, message: string}
     */
    public static function requirement(string $code, string $ref, string $requiredFor, string $state, string $message): array
    {
        return ['code' => $code, 'ref' => $ref, 'required_for' => $requiredFor, 'state' => $state, 'message' => $message];
    }

    /**
     * @param  list<array{required_for: string, state: string}>  $requirements
     * @return string blocked when a requirement of the layout is not ready, layout_only when the layout stands and a requirement of the full execution is not ready, full only when every requirement is ready
     */
    public static function level(array $requirements): string
    {
        $open = array_column(array_filter($requirements, static fn (array $row): bool => $row['state'] !== 'ready'), 'required_for');

        return match (true) {
            in_array('layout', $open, true) => 'blocked',
            $open !== [] => 'layout_only',
            default => 'full',
        };
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $sources  the text sources alone: the token of the approved shot plan, the token of the scene plan it pinned, the hash of the environment the handoff states and the location. No id or hash of an image, a master or a model belongs here — those are assets
     * @param  list<array<string, mixed>>  $assets  every image, master and model node in use, with its ids and hash
     * @param  ?array{id: string, sha256: string}  $model  the 3D model in use
     * @return array{version: string, semantic_fingerprint: string, asset_fingerprint: string}
     */
    public static function fingerprints(array $shot, array $sources, array $assets, ?array $model): array
    {
        return [
            'version' => self::FINGERPRINTS,
            'semantic_fingerprint' => CanonicalJson::hash(['version' => self::FINGERPRINTS, 'shot' => $shot, 'sources' => $sources]),
            'asset_fingerprint' => CanonicalJson::hash(['version' => self::FINGERPRINTS, 'assets' => $assets, 'model' => $model === null ? null : ['id' => $model['id'], 'sha256' => $model['sha256']]]),
        ];
    }
}
