<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoScenesFilmCheck;
use App\Video\Moto\MotoShotFilmPlanner;
use App\Video\Superyacht\Support\CanonicalJson;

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

    private const SIDES = ['left' => ['hand_l'], 'right' => ['hand_r'], 'both' => ['hand_l', 'hand_r']];

    /** @var list<string> the checks of a requirement that ask some of its subject to be seen on the frame */
    private const SHOWING_CHECKS = ['in_frame', 'on_frame', 'partly_seen', 'readability'];

    /** @var list<string> the checks of a requirement that ask none of its subject to be seen on the frame */
    private const HIDING_CHECKS = ['out_of_frame', 'unseen'];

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
     * @param  ?array<string, mixed>  $beforeShot  the shot before it as the handoff gives it, when the caller has it
     * @return bool whether the source opens the shot on the vehicle still moving on from the shot before it: its transition_in names that shot and is none of STATE_BREAKS (the story time goes on across the cut), the state it opens on has the vehicle moving (states.before vehicle|motion), and the shot before, when given, does not leave it stationary (the vehicle|motion of its last frame, else of its after): a vehicle at rest at the end of the shot before is not moving on from it, the story time skips what set it moving. A cut there neither stops the vehicle nor moves it on in time: in one set it opens where, as and as fast as the shot before leaves it
     */
    public static function opensMoving(array $shot, ?string $before, ?array $beforeShot = null): bool
    {
        $left = $beforeShot === null ? null : ($beforeShot['states']['frames']['last']['states']['vehicle|motion']['value'] ?? $beforeShot['states']['after']['states']['vehicle|motion']['value'] ?? null);

        return $before !== null && ($shot['transition_in']['from_shot'] ?? null) === $before && ! in_array($shot['transition_in']['kind'] ?? null, self::STATE_BREAKS, true)
            && ($shot['states']['before']['states']['vehicle|motion']['value'] ?? null) === 'moving' && $left !== 'stationary';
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
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff it belongs to
     * @return array{resolver: string, states: array<string, array<string, mixed>>, connections: array<string, array<string, mixed>>, placements: array<string, array<string, mixed>>, later_changes: array<string, array{shot_id: string, action: string, change: string, path: string}>, chain: list<string>, broken: ?array{shot_id: string, kind: string}, conflicts: list<array<string, mixed>>} placements: where the after state of the nearest shot before it on the chain puts each part the first frame of the shot places nothing for; later_changes: the first change of connection an action of a shot after it on the timeline makes to a part, by part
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
        $put = array_fill_keys(array_map('strval', array_keys((array) ($first['placements'] ?? []))), true);
        $states = [];
        $connections = [];
        $placements = [];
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

            foreach ((array) ($after['placements'] ?? []) as $ref => $row) {
                $ref = (string) $ref;

                if (str_starts_with($ref, 'part:') && ! isset($put[$ref]) && ! isset($placements[$ref]) && is_array($row)) {
                    $placements[$ref] = $row + ['from_shot' => $from, 'path' => "shots/{$from}/states/after/placements/{$ref}"];
                }
            }

            $current = $previous;
        }

        return ['resolver' => self::STATE_RESOLVER, 'states' => $states, 'connections' => $connections, 'placements' => $placements, 'later_changes' => self::laterChanges($shot, $byId), 'chain' => $chain, 'broken' => $broken, 'conflicts' => self::openingConflicts($shot, $plan, $first)];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, array<string, mixed>>  $byId  every shot of the handoff, by id
     * @return array<string, array{shot_id: string, action: string, change: string, path: string}> by part reference, the first attach or detach of the part the after state of a shot after this one on the timeline makes by an action of its own
     */
    private static function laterChanges(array $shot, array $byId): array
    {
        $start = (int) ($shot['timeline']['start_frame'] ?? -1);
        $later = array_filter($byId, static fn (array $row): bool => (int) ($row['timeline']['start_frame'] ?? -1) > $start);
        uasort($later, static fn (array $a, array $b): int => (int) ($a['timeline']['start_frame'] ?? 0) <=> (int) ($b['timeline']['start_frame'] ?? 0));
        $out = [];

        foreach ($later as $id => $row) {
            $actions = array_map('strval', array_column(array_values(array_filter((array) ($row['actions'] ?? []), 'is_array')), 'action_id'));

            foreach ((array) ($row['states']['after']['connections'] ?? []) as $ref => $change) {
                $ref = (string) $ref;

                if (str_starts_with($ref, 'part:') && ! isset($out[$ref]) && is_array($change) && in_array($change['change'] ?? null, ['attach', 'detach'], true) && in_array((string) ($change['action'] ?? ''), $actions, true)) {
                    $out[$ref] = ['shot_id' => (string) $id, 'action' => (string) $change['action'], 'change' => (string) $change['change'], 'path' => "shots/{$id}/states/after/connections/{$ref}"];
                }
            }
        }

        return $out;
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

        $library = $builds ? Moto3DBehaviorCatalog::filmSha256() : null;
        $behaviors = Moto3DBehaviorCatalog::ids($library);

        foreach ((array) $shot['actions'] as $action) {
            $ref = 'action:'.$action['action_id'];
            $behavior = $action['execution']['behavior_id'] ?? null;
            $recipe = $builds ? Moto3DFilmSet::recipe((array) $action, static fn (string $object): ?string => Moto3DFilmSet::componentTypeOf($shot, $object), $shot) : null;
            $unfilled = $recipe === null ? (array) ($action['execution']['missing'] ?? []) : Moto3DFilmSet::recipeUnfilled($recipe, (array) $action);
            $conflict = $builds && $recipe === null ? Moto3DFilmSet::recipeConflict((array) $action, static fn (string $object): ?string => Moto3DFilmSet::componentTypeOf($shot, $object), $shot) : null;
            $clock = $action['phase'] === 'whole' ? null : self::clockFault($plan, (string) $shot['id'], (array) $action);

            if ($clock !== null) {
                $rows[] = self::requirement('action_continuation', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} đi qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms) nhưng đồng hồ action không liền giữa các shot: {$clock} — không diễn lại từ đầu, không đoán phần thiếu; sửa kế hoạch shot.");
            } elseif ($conflict !== null && $conflict['kind'] === 'two_hands') {
                $rows[] = self::requirement('behavior', $ref, 'full', 'unsupported', "{$action['action_id']} {$action['operation']}: nguồn nói hai tay chạm chủ thể ("
                    .implode('; ', array_map(static fn (array $row): string => "{$row['field']}: \"{$row['text']}\"", $conflict['for']))."), recipe {$conflict['recipe_id']} → {$conflict['behavior_id']} chỉ diễn một tay — thiếu khả năng, không bỏ một tay để diễn.");
            } elseif ($conflict !== null) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']}: nguồn mâu thuẫn về tay chạm chủ thể nên recipe {$conflict['recipe_id']} → {$conflict['behavior_id']} không diễn — "
                    .implode('; ', array_map(static fn (array $row): string => "{$row['field']} nói có: \"{$row['text']}\"", $conflict['for'])).' — '
                    .implode('; ', array_map(static fn (array $row): string => "{$row['field']} nói không: \"{$row['text']}\"", $conflict['against'])).'. Sửa nguồn cho một nghĩa.');
            } elseif ($recipe !== null && ! in_array($recipe['behavior_id'] ?? null, $behaviors, true)) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']}: recipe {$recipe['id']} trỏ tới behavior ".json_encode($recipe['behavior_id'] ?? null).' mà thư viện động tác '.Moto3DBehaviorCatalog::version($library).' của execution không có.');
            } elseif (! Moto3DBehaviorCompiler::compiles($recipe === null ? $behavior : $recipe['behavior_id']) && ($recipe !== null || in_array($behavior, $behaviors, true))) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'unsupported', "{$action['action_id']} {$action['operation']}: behavior ".($recipe === null ? $behavior : $recipe['behavior_id']).' có trong thư viện động tác '.Moto3DBehaviorCatalog::version($library).' nhưng bộ biên dịch 3D chưa dựng được — không thay bằng behavior khác.');
            } elseif ($recipe !== null && $unfilled === [] && ($action['phase'] === 'whole' || ($recipe['continuation'] ?? false) === true)) {
                $rows[] = self::requirement($action['phase'] === 'whole' ? 'behavior' : 'action_continuation', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} được diễn bằng recipe {$recipe['id']} → {$recipe['behavior_id']} (thư viện động tác ".Moto3DBehaviorCatalog::version($library).', '.Moto3DFilmSet::VERSION.')'.($action['phase'] === 'whole' ? '' : ", một đồng hồ action qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms)").'; operation và các trường đánh giá của nguồn giữ nguyên.');
            } elseif ($action['phase'] !== 'whole' && ($recipe !== null || ! Moto3DFilmSet::carriesAcrossCut($behavior))) {
                $rows[] = self::requirement('action_continuation', $ref, 'full', 'unsupported', "{$action['action_id']} {$action['operation']} đi qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms): runtime chưa giữ hình học trung gian qua cut, không chạy lại từ đầu.");
            } elseif (! is_string($behavior) || ! in_array($behavior, $behaviors, true)) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} chưa có behavior thực thi trong catalog đã ghim.");
            } elseif ($recipe !== null && $unfilled !== []) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} còn thiếu vai ".implode(', ', array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['behavior_role'] ?? '?') : '?', $unfilled))." mà nguồn đã ghi nhận và recipe {$recipe['id']} không bù.");
            } elseif (($action['execution']['missing'] ?? []) !== [] || ($action['execution_gap'] ?? false) === true) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} còn thiếu binding hoặc converter mà nguồn đã ghi nhận.");
            } elseif ($action['phase'] !== 'whole') {
                $rows[] = self::requirement('action_continuation', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} có behavior {$behavior}, diễn trên một đồng hồ action qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms; luật continuation của ".Moto3DFilmSet::VERSION.'): không diễn lại từ đầu.');
            } else {
                $rows[] = self::requirement('behavior', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} có behavior {$behavior}.");
            }
        }

        return $rows;
    }

    /**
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
     * @param  array<string, mixed>  $shot  a shot of the handoff with its film set (film_set.registry) or the objects of the floor plan it pinned (floor_plan), and the results policy of the handoff (results_policy)
     * @param  array<string, string>  $steps  the step id of every source action of the shot (Moto3DFilmShotAdapter::actionMap())
     * @param  int  $minFrames  result.min_frames of the tolerances
     * @param  array<string, mixed>|null  $manifest  the manifest of the model in use (parts with kind and anchors, validation.build.geometry_bindings); null reads no part region
     * @return array{rules: array{version: string, sha256: string}, required: list<array<string, mixed>>, problems: list<array<string, mixed>>} the requirements (composition.required of Moto3DShotPlan 1.6.0) and what the source leaves wrong or open: a window the source gives wrong (error), a reference in_frame or off_frame names out of the appearance of the shot and the model, unreadable, twice or on both sides (error),a reference the set builds nothing for (an error when the requirement is mandatory), a region the model cannot give (an error when the requirement is mandatory), a result window shorter than the read time of the policy (at the level of the policy), a place named as a thing to see (warning)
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
        $add = static function (string $id, string $ref, string $ruleId, array $at, array $sourceRefs, ?int $read = null, array $region = [], ?string $runtimeRef = null) use ($rules, $registry, $shot, $problem, $policy, $regionRules, &$required, &$problems): void {
            $rule = (array) $rules['rules'][$ruleId];
            $byRegion = isset($region['contract']) ? (array) ($regionRules[$region['kind']] ?? []) : [];
            $rule['checks'] = array_values(array_unique([...(array) $rule['checks'], ...(array) ($byRegion['checks'] ?? [])]));
            $rule['tolerance_refs'] = array_values(array_unique([...(array) $rule['tolerance_refs'], ...(array) ($byRegion['tolerance_refs'] ?? [])]));

            if (($region['occluders'] ?? []) !== []) {
                $rule['checks'][] = 'occluded_by';
            }

            $runtime = $runtimeRef ?? ($ref === 'vehicle' || preg_match('/^(part:P[0-9]{2,3}|character:CH[0-9]{2})$/', $ref) === 1 ? $ref : ($registry[$ref]['runtime_ref'] ?? $shot['floor_plan'][$ref] ?? null));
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
        $focusPointer = "{$base}/composition/primary_focus";
        $focusRefs = [];

        if (is_string($focus) && trim($focus) !== '') {
            if (preg_match(self::VISIBLE_REF, $focus) === 1) {
                $focusRefs = [$focus];
            } elseif (preg_match('/^[a-z_]+:\S+$/', $focus) === 1) {
                $place($focus, $focusPointer);
            } else {
                [$focusRefs, $unread, $focusActions] = self::focusRefs($shot, $focus, $manifest);
                $resulted = [];

                foreach (array_values(array_filter((array) ($shot['results'] ?? []), 'is_array')) as $result) {
                    foreach (array_filter((array) ($result['source_refs'] ?? []), 'is_string') as $sourceRef) {
                        if (preg_match('/^action:(AC[0-9]{2,3}):result$/', $sourceRef, $match) === 1 && (array) ($result['must_show_refs'] ?? []) !== []) {
                            $resulted[$match[1]] = true;
                        }
                    }
                }

                foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $action) {
                    if (in_array($action['action_id'] ?? null, $focusActions, true) && ! isset($resulted[$action['action_id']])) {
                        $focusRefs = [...$focusRefs, ...array_values(array_filter(array_map('strval', (array) ($action['subject_refs'] ?? [])), static fn (string $ref): bool => preg_match(self::VISIBLE_REF, $ref) === 1 && ! str_starts_with($ref, 'character:')))];
                    }
                }

                $focusRefs = array_values(array_unique($focusRefs));

                foreach ($unread as $row) {
                    if (($row['status'] ?? null) === 'missing') {
                        $problems[] = $problem('plan.requirement_focus', 'error', $focusPointer, "{$focusPointer}: \"{$focus}\" viết {$row['words'][0]} nhưng shot không có tham chiếu này (in_frame, must_show, results, actions) — lỗi nguồn, không thay bằng vật khác.", ['actual' => $row['words'][0], 'semantic_ref' => $row['words'][0], 'status' => 'missing']);

                        continue;
                    }

                    $problems[] = $problem('plan.requirement_focus', 'warning', $focusPointer, "{$focusPointer}: \"{$focus}\" — cụm \"".implode(' ', $row['words']).'" '.($row['candidates'] === [] ? 'không khớp tên vật nào của shot' : 'khớp ngang nhau nhiều vật ('.implode(', ', $row['candidates']).')').' — chưa chuyển được ngữ nghĩa, không coi là nơi chốn, không đoán.', ['actual' => $row, 'status' => $row['candidates'] === [] ? 'unsupported' : 'ambiguous']);
                }
            }
        }

        $partly = is_string($focus) && (Moto3DFilmSet::textClauses($focus)[0]['negation'] ?? null) === 'partial';
        $focusOccluders = [];
        $occluderWords = $partly ? Moto3DFilmSet::occluderWords((array) (Moto3DFilmSet::textClauses((string) $focus)[0]['words'] ?? [])) : [];

        if ($occluderWords !== []) {
            [$focusOccluders, $why] = self::occluderRefs($shot, $occluderWords, $manifest, $registry);

            if ($focusOccluders === []) {
                $problems[] = $problem('plan.requirement_focus', 'error', $focusPointer, "{$focusPointer}: \"{$focus}\" nói bị \"".implode(' ', $occluderWords)."\" che nhưng cụm này {$why} — yêu cầu bắt buộc chưa chuyển được, không lấy vật khác hay cắt biên khung thay cho vật che, không đoán.", ['actual' => $occluderWords, 'status' => 'unsupported', 'mandatory' => true]);
            }
        }

        foreach ($focusRefs as $k => $ref) {
            if (isset($shown[$ref]) && ! $partly) {
                continue;
            }

            $id = count($focusRefs) > 1 ? "REQ.primary_focus.{$k}" : 'REQ.primary_focus';
            $at = ['from' => 0, 'to' => $count, 'from_ms' => 0, 'to_ms' => (int) $timeline['duration_ms']];

            if ($partly) {
                $add($id, $ref, isset($rules['rules']['primary_focus.partial']) ? 'primary_focus.partial' : 'in_frame.presence', $at, [$focusPointer], $readFrames([]), $focusOccluders === [] ? [] : ['kind' => 'subject', 'occluders' => $focusOccluders]);

                continue;
            }

            [$kind, $by] = $form($ref, 0, $count);
            [$region, $workedBy] = $active($ref, "primary_focus.{$kind}", $at);
            $region = $region === [] ? self::partRegion($rules, $manifest, $ref, "primary_focus.{$kind}", $id, $focusPointer, $problems, $shotId) : $region;
            $add($id, $ref, "primary_focus.{$kind}", $at, [$focusPointer, ...array_column($by, 'pointer'), ...$workedBy], null, $region);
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
                    $id = "REQ.results.{$index}.{$ref}";
                    $partRegion = self::partRegion($rules, $manifest, $ref, $ruleId, $id, "{$pointer}/must_show_refs/{$k}", $problems, $shotId);
                    $add($id, $ref, $ruleId, $at, [$pointer, "{$pointer}/must_show_refs/{$k}"], $readFrames($sourceRefs), $partRegion === [] ? $region : $region + ['part' => $partRegion]);
                }
            }
        }

        $interactions = [];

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
                    $interactions[] = ['action' => $action, 'index' => $index, 'ref' => $ref, 'at' => $overlap];

                    break;
                }
            }
        }

        $shotWindow = ['from' => 0, 'to' => $count, 'from_ms' => 0, 'to_ms' => (int) $timeline['duration_ms']];

        $listed = [];
        $appearanceRefs = array_fill_keys(array_map('strval', array_column(array_values(array_filter((array) ($shot['appearance'] ?? []), 'is_array')), 'ref')), true);
        $modelParts = array_fill_keys(array_map(static fn (mixed $id): string => 'part:'.$id, array_column(array_values(array_filter((array) ($manifest['parts'] ?? []), 'is_array')), 'part_id')), true);

        foreach (['in_frame' => 'in_frame.presence', 'off_frame' => 'off_frame.absent'] as $field => $ruleId) {
            foreach (array_values(is_array($shot[$field] ?? null) ? $shot[$field] : []) as $index => $item) {
                $ref = Moto3DFilmShotAdapter::refOf($item);

                if ($ref === null) {
                    $problems[] = $problem('source.shape', 'error', "{$base}/{$field}/{$index}", "{$base}/{$field}/{$index}: không đọc được tham chiếu (".get_debug_type($item).') — không lập yêu cầu thấy/khuất cho nó, không đoán.', ['actual' => mb_substr((string) json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 120)]);

                    continue;
                }

                if ($field === 'off_frame' && isset($listed[$ref])) {
                    $problems[] = $problem('plan.requirement_conflict', 'error', "{$base}/{$field}/{$index}", "{$ref} vừa nằm trong in_frame ({$listed[$ref]}) vừa trong off_frame ({$base}/{$field}/{$index}) của cùng shot — không tự chọn bên nào.", ['semantic_ref' => $ref, 'status' => 'conflict', 'actual' => ['in_frame' => $listed[$ref], 'off_frame' => "{$base}/{$field}/{$index}"]]);

                    continue;
                }

                if (isset($listed["{$field}|{$ref}"])) {
                    $problems[] = $problem('plan.requirement_conflict', 'error', "{$base}/{$field}/{$index}", "{$ref} được khai hai lần trong {$field} ({$listed["{$field}|{$ref}"]} và {$base}/{$field}/{$index}) — không gộp, không chọn một dòng.", ['semantic_ref' => $ref, 'status' => 'conflict']);

                    continue;
                }

                $unknownPart = str_starts_with($ref, 'part:') && ($appearanceRefs !== [] || $modelParts !== []) && ! isset($appearanceRefs[$ref]) && ! isset($modelParts[$ref]);
                $unknownPerson = str_starts_with($ref, 'character:') && $appearanceRefs !== [] && ! isset($appearanceRefs[$ref]);

                if ($unknownPart || $unknownPerson) {
                    $problems[] = $problem('source.unknown_ref', 'error', "{$base}/{$field}/{$index}", "{$base}/{$field}/{$index}: {$ref} không có trong appearance của shot".($modelParts === [] ? '' : ' hay model đang dùng').' — lỗi nguồn, không lập yêu cầu cho nó, không thay bằng vật khác.', ['semantic_ref' => $ref, 'status' => 'missing']);

                    continue;
                }

                $listed["{$field}|{$ref}"] = "{$base}/{$field}/{$index}";

                if ($field === 'in_frame') {
                    $listed[$ref] = "{$base}/{$field}/{$index}";
                }

                if (preg_match(self::VISIBLE_REF, $ref) === 1) {
                    $add("REQ.{$field}.{$index}", $ref, $ruleId, $shotWindow, ["{$base}/{$field}/{$index}"], $readFrames([]));
                } elseif ($field === 'off_frame') {
                    $place($ref, "{$base}/{$field}/{$index}");
                }
            }
        }

        $postures = (array) ($rules['postures']['classes'] ?? []);
        $poseRules = (array) ($rules['postures']['rules'] ?? []);

        foreach ($postures === [] || ! isset($rules['rules'][$poseRules['source'] ?? '']) ? [] : ['first' => 0, 'last' => $count - 1] as $moment => $frame) {
            foreach ((array) ($shot['states']['frames'][$moment]['placements'] ?? []) as $key => $placement) {
                $ref = is_array($placement) ? (string) ($placement['subject_ref'] ?? $key) : '';
                $word = is_array($placement) ? trim((string) ($placement['pose'] ?? '')) : '';

                if (preg_match('/^character:CH[0-9]{2}$/', $ref) !== 1 || $word === '' || strtolower($word) === MotoScenesFilmCheck::UNKNOWN || ($placement['presence'] ?? 'present') === 'absent') {
                    continue;
                }

                $pointer = "{$base}/states/frames/{$moment}/placements/{$key}/pose";
                $tokens = preg_split('/[\s_\-]+/', strtolower($word), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $named = array_keys(array_filter($postures, static fn (mixed $posture): bool => is_array($posture) && array_intersect($tokens, (array) ($posture['words'] ?? [])) !== [] && (! isset($posture['anchor']) || ($placement['anchor_ref'] ?? null) === $posture['anchor'])));

                if (count($named) !== 1) {
                    $problems[] = $problem('plan.requirement_pose', 'warning', $pointer, "{$pointer}: tư thế \"{$word}\" của {$ref} ".($named === [] ? 'không thuộc tư thế nào' : 'thuộc nhiều tư thế ('.implode(', ', $named).')').' trong luật film-set — chưa đo được, không đoán.', ['semantic_ref' => $ref, 'actual' => $word, 'status' => $named === [] ? 'unsupported' : 'ambiguous']);

                    continue;
                }

                $ruleId = ($placement['basis'] ?? null) === 'source' ? (string) $poseRules['source'] : (string) ($poseRules['other'] ?? $poseRules['source']);
                $at = ['from' => $frame, 'to' => $frame + 1, 'from_ms' => intdiv($frame * 1000, $fps), 'to_ms' => $frame + 1 >= $count ? (int) $timeline['duration_ms'] : (int) ceil(($frame + 1) * 1000 / $fps)];
                $add("REQ.pose.{$moment}.{$ref}", $ref, $ruleId, $at, [$pointer, ...(is_string($placement['evidence_ref'] ?? null) && $placement['evidence_ref'] !== '' ? ["{$base}/states/frames/{$moment}/placements/{$key}/evidence_ref"] : [])], null, ['kind' => 'pose', 'pose' => $named[0], 'word' => $word]);
            }
        }

        $body = (array) ($rules['body_parts'] ?? []);
        $bodyIds = [];
        $framed = array_values(array_filter(array_map('strval', (array) ($shot['in_frame'] ?? [])), static fn (string $ref): bool => preg_match('/^character:CH[0-9]{2}$/', $ref) === 1));

        foreach (isset($rules['rules'][$body['rule'] ?? '']) ? (array) ($body['fields'] ?? []) : [] as $field) {
            [$group, $key] = array_pad(explode('.', (string) $field, 2), 2, '');
            $text = $shot[$group][$key] ?? null;

            if (! is_string($text) || trim($text) === '') {
                continue;
            }

            $pointer = "{$base}/{$group}/{$key}";
            preg_match_all('/\bCH[0-9]{2}\b/', $text, $named);
            $people = array_values(array_unique(array_map(static fn (string $id): string => "character:{$id}", $named[0])));
            $person = count($people) === 1 ? $people[0] : ($people === [] && count($framed) === 1 ? $framed[0] : null);
            $span = null;

            foreach ($person === null ? [] : array_filter((array) ($shot['actions'] ?? []), 'is_array') as $action) {
                if (in_array($person, array_map('strval', (array) ($action['actor_refs'] ?? [])), true) && is_int($action['start_ms'] ?? null) && is_int($action['end_ms'] ?? null)) {
                    $span = [min($span[0] ?? PHP_INT_MAX, $action['start_ms']), max($span[1] ?? 0, $action['end_ms'])];
                }
            }

            $phrases = array_map(static fn (mixed $part): array => (array) ($part['phrases'] ?? []), (array) ($body['parts'] ?? [])) + ['unmeasured' => array_map(static fn (string $word): array => [$word], (array) ($body['unmeasured'] ?? []))];

            foreach (Moto3DFilmSet::textMentions($text, $phrases) as $mention) {
                $said = implode(' ', $mention['words']);
                $part = (array) ($body['parts'][$mention['key']] ?? []);

                if ($mention['key'] === 'unmeasured') {
                    if ($person !== null) {
                        $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" nói tới {$mention['phrase']} mà luật film-set chưa đo được (mặt, đầu, chân) — chưa đo, không lấy điểm đầu thay vùng mặt.", ['actual' => [$mention['phrase']], 'status' => 'unsupported']);
                    }

                    continue;
                }

                if ($person === null) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" nói tới {$mention['phrase']} nhưng không chỉ ra một người duy nhất (CHnn hoặc người duy nhất trong khung) — chưa đo được, không đoán.", ['actual' => [$mention['phrase']], 'status' => 'ambiguous']);

                    continue;
                }

                if ($mention['either']) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" nói {$mention['phrase']} là một trong hai vật được nêu (hoặc) mà không chỉ ra vật nào — chưa đo, không đoán.", ['actual' => [$mention['phrase']], 'status' => 'ambiguous']);

                    continue;
                }

                $ruleKey = ['absent' => 'absent_rule', 'hidden' => 'hidden_rule', 'partial' => 'partial_rule', 'framed' => 'framed_rule'][$mention['visibility']] ?? 'rule';
                $ruleId = (string) ($body[$ruleKey] ?? '');

                if (! isset($rules['rules'][$ruleId])) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" nói {$mention['phrase']} ".(['partial' => 'chỉ thấy một phần', 'framed' => 'nằm trong khung'][$mention['visibility']] ?? 'không được thấy').' — luật film-set đã ghim không có luật đo trạng thái này; không sinh yêu cầu phải thấy trọn.', ['actual' => [$mention['phrase']], 'negation' => $mention['visibility'], 'status' => 'unsupported']);

                    continue;
                }

                [$effectors, $basis] = ($part['of_action'] ?? false) === true ? self::handOfAction($shot, $person, $mention['words'], $manifest) : [array_map('strval', (array) ($part['effectors'] ?? [])), 'source'];

                if ($effectors === []) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" nói tới {$mention['phrase']} không rõ bên, và ".($basis === 'ambiguous' ? 'nhiều động tác' : 'không có động tác nào')." của {$person} có chủ thể được nêu trong cùng vế câu để lấy bên tay — chưa đo, không đoán tay nào.", ['actual' => [$mention['phrase']], 'status' => $basis]);

                    continue;
                }

                $window = self::mentionWindow($shot, $mention, $span, $manifest, (int) $timeline['duration_ms']);

                if ($window === null) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" đặt {$mention['phrase']} ".$mention['relation']['kind'].' "'.implode(' ', $mention['relation']['words']).'" nhưng không có động tác nào của shot có chủ thể được nêu ở đó — chưa xác định được mốc thời gian, không đoán.', ['actual' => $mention['relation'], 'status' => 'missing']);

                    continue;
                }

                $at = ['from' => max(0, $frameOf($window[0])), 'to' => min($count, $frameOf($window[1])), 'from_ms' => $window[0], 'to_ms' => $window[1]];

                if ($at['to'] <= $at['from']) {
                    $problems[] = $problem('plan.requirement_body', 'warning', $pointer, "{$pointer}: \"{$said}\" ứng với khoảng {$window[0]}–{$window[1]} ms không có khung nào của shot — chưa đo.", ['actual' => $window, 'status' => 'missing']);

                    continue;
                }

                $suffix = $ruleKey === 'rule' ? '' : '.'.$mention['visibility'];
                $occluders = [];

                if (in_array($mention['visibility'], ['partial', 'hidden'], true) && $mention['occluder'] !== []) {
                    [$occluders, $why] = self::occluderRefs($shot, $mention['occluder'], $manifest, $registry);

                    if ($occluders === []) {
                        $problems[] = $problem('plan.requirement_body', 'error', $pointer, "{$pointer}: \"{$said}\" nói {$mention['phrase']} bị \"".implode(' ', $mention['occluder'])."\" che nhưng cụm này {$why} — yêu cầu bắt buộc chưa chuyển được, không lấy vật khác hay cắt biên khung thay cho vật che, không đoán.", ['actual' => $mention['occluder'], 'status' => 'unsupported', 'mandatory' => true]);
                    }
                }

                foreach ($effectors as $effector) {
                    $id = "REQ.body.{$key}.{$person}.{$effector}{$suffix}";
                    $bodyIds[$id] = ($bodyIds[$id] ?? 0) + 1;
                    $add($bodyIds[$id] > 1 ? "{$id}.{$bodyIds[$id]}" : $id, $person, $ruleId, $at, [$pointer], null, ['kind' => 'effector', 'effector' => $effector, 'word' => $mention['phrase'], 'field' => (string) $field, 'basis' => $basis] + ($occluders === [] ? [] : ['occluders' => $occluders]), 'effector:'.substr($person, 10).".{$effector}");
                }
            }
        }

        foreach ($interactions as $row) {
            $actionId = (string) $row['action']['action_id'];
            $evidence = self::interactionEvidence($shot, $row['action'], $row['ref'], $row['at'], $required, $base);
            $asked = (array) ($rules['interaction_evidence'] ?? []);
            $ruleId = $asked === [] || $evidence !== [] ? (string) ($asked['rule'] ?? 'interaction') : (string) $asked['other'];
            $add("REQ.interaction.{$actionId}", $row['ref'], $ruleId, $row['at'], ["{$base}/actions/{$row['index']}", "{$base}/actions/{$row['index']}/subject_refs", ...$evidence], $readFrames([]), ['kind' => 'action_path', 'action_ids' => [$actionId], 'step_ids' => array_values(array_filter([$steps[$actionId] ?? null]))]);
        }

        $backdrop = (array) (Moto3DFilmSet::rules()['background'] ?? []);

        foreach ($backdrop === [] ? [] : self::backgroundRefs($shot, $manifest, $backdrop) as $index => $row) {
            $pointer = $base.'/'.str_replace('.', '/', (string) $backdrop['field']);

            if ($row['ref'] === null) {
                $problems[] = $problem('plan.requirement_background', 'warning', $pointer, "{$pointer}: cụm \"{$row['words']}\" ".($row['candidates'] === [] ? 'không khớp tên vật nào của bối cảnh' : 'khớp ngang nhau nhiều vật ('.implode(', ', $row['candidates']).')').' — bối cảnh 3D không dựng hay không đo được nó, không đoán.', ['actual' => $row['words'], 'status' => $row['candidates'] === [] ? 'unsupported' : 'ambiguous']);
            } elseif (isset($listed['off_frame|'.$row['ref']])) {
                $problems[] = $problem('plan.requirement_conflict', 'warning', $pointer, "{$pointer}: \"{$row['words']}\" đặt {$row['ref']} ở nền khung nhưng {$listed['off_frame|'.$row['ref']]} ghi nó ngoài khung — nguồn nói khác nhau, không tự chọn bên nào.", ['semantic_ref' => $row['ref'], 'status' => 'conflict']);
            } elseif (! isset($listed[$row['ref']])) {
                $add("REQ.background.{$index}", $row['ref'], (string) $backdrop['rule'], $shotWindow, [$pointer], $readFrames([]));
            }
        }

        foreach (self::seenConflicts($required) as [$seen, $unseen]) {
            $problems[] = $problem('plan.requirement_conflict', 'error', $seen['source_refs'][0], "{$seen['id']} đòi thấy {$seen['runtime_ref']} mà {$unseen['id']} ({$unseen['source_refs'][0]}) đòi nó không được thấy ở các khung ".max($seen['from_frame'], $unseen['from_frame']).'–'.min($seen['to_frame_exclusive'], $unseen['to_frame_exclusive']).' — hai nguồn cùng cấp nói khác nhau, không tự chọn bên nào; sửa nguồn cho một nghĩa.', ['actual' => ['seen' => $seen['id'], 'unseen' => $unseen['id'], 'runtime_ref' => $seen['runtime_ref']], 'status' => 'conflict', 'mandatory' => true]);
        }

        foreach (self::sideConflicts($shot, $manifest, $base) as $conflict) {
            $problems[] = $problem('plan.requirement_conflict', 'error', $conflict['text_pointer'], "{$conflict['action_id']}: nguồn ghi động tác làm bằng {$conflict['action_hand']} ({$conflict['action_pointer']}) nhưng \"{$conflict['text']}\" ({$conflict['text_pointer']}) đặt {$conflict['text_hand']} lên chủ thể của nó — hai nguồn cùng cấp nói khác nhau, không tự chọn bên nào; sửa nguồn cho một nghĩa.", ['actual' => $conflict, 'status' => 'conflict', 'mandatory' => true]);
        }

        $view = isset($rules['rules']['view']) ? Moto3DFilmSet::subjectView($shot, array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'))) : null;

        if ($view !== null) {
            $add('REQ.view', 'vehicle', 'view', $shotWindow, array_values(array_unique(array_map(static fn (array $row): string => ltrim((string) $row['pointer'], '/'), $view['evidence']))), null, ['kind' => 'view', 'view' => $view['view'], 'relative_deg' => $view['relative_deg'], 'tolerance_deg' => $view['tolerance_deg']]);
        }

        return ['rules' => ['version' => (string) ($rules['version'] ?? ''), 'sha256' => Moto3DFilmSet::sha256()], 'required' => $required, 'problems' => $problems];
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, mixed>  $action  an action a person plays
     * @param  string  $subject  the subject of the action must_show names
     * @param  array{from: int, to: int}  $at  the frames the action shares with that must_show
     * @param  list<array<string, mixed>>  $required  the requirements made so far (body.hand)
     * @return list<string> the fields of the source that ask to see the hand or the tool of the action on those frames (visibility.interaction_evidence); empty when none does
     */
    private static function interactionEvidence(array $shot, array $action, string $subject, array $at, array $required, string $base): array
    {
        $rules = (array) (Moto3DFilmSet::rules()['visibility']['interaction_evidence'] ?? []);
        $handWords = (array) ($rules['hand_words'] ?? []);
        $people = array_values(preg_grep('/^character:CH[0-9]{2}$/', array_map('strval', (array) ($action['actor_refs'] ?? []))) ?: []);
        $appearance = Moto3DFilmSet::appearance($shot);
        $tools = array_column(array_filter((array) ($action['roles'] ?? []), static fn (mixed $role): bool => is_array($role) && in_array($role['role'] ?? null, (array) ($rules['tool_roles'] ?? []), true)), 'ref');
        $worn = [];

        foreach ((array) ($shot['states']['frames']['first']['placements'] ?? []) as $key => $placement) {
            $ref = is_array($placement) ? (string) ($placement['subject_ref'] ?? $key) : '';

            if (! str_starts_with($ref, 'prop:') || ! in_array($placement['anchor_ref'] ?? null, $people, true)) {
                continue;
            }

            if (($placement['relation'] ?? null) === 'held_by') {
                $tools[] = $ref;
            } elseif (($placement['relation'] ?? null) === 'worn_by' && array_intersect(Moto3DFilmSet::words((string) ($appearance[$ref]['name'] ?? '')), $handWords) !== []) {
                $worn[] = $ref;
            }
        }

        $tools = array_values(array_unique(array_filter(array_map('strval', $tools), static fn (string $ref): bool => $ref !== $subject)));
        $toolWords = array_merge([], ...array_map(static fn (string $ref): array => array_slice(Moto3DFilmSet::words((string) ($appearance[$ref]['name'] ?? '')), -1), $tools));
        $found = [];

        foreach (array_values(array_filter((array) ($shot['must_show'] ?? []), 'is_array')) as $index => $item) {
            $ref = (string) ($item['ref'] ?? '');

            if (! is_int($item['start_ms'] ?? null) || ! is_int($item['end_ms'] ?? null) || $item['start_ms'] >= $at['to_ms'] || $item['end_ms'] <= $at['from_ms']) {
                continue;
            }

            if (in_array($ref, [...$tools, ...$worn], true)) {
                $found[] = "{$base}/must_show/{$index}/ref";
            } elseif (in_array($ref, [...$people, $subject], true) && array_intersect(Moto3DFilmSet::words((string) ($item['detail'] ?? '')), [...$handWords, ...$toolWords]) !== []) {
                $found[] = "{$base}/must_show/{$index}/detail";
            }
        }

        foreach ($required as $row) {
            if (($row['region']['kind'] ?? null) === 'effector' && in_array($row['target'], $people, true) && array_intersect((array) $row['checks'], self::SHOWING_CHECKS) !== [] && $row['from_frame'] < $at['to'] && $row['to_frame_exclusive'] > $at['from']) {
                $found[] = (string) $row['source_refs'][0];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, mixed>|null  $manifest
     * @param  array<string, mixed>  $rules  background of the film-set rules
     * @return list<array{ref: ?string, words: string, candidates: list<string>}> each thing composition.background names: the reference of the one thing of the set it is, or the words of a phrase that names none (what every set is built with left out)
     */
    private static function backgroundRefs(array $shot, ?array $manifest, array $rules): array
    {
        [$group, $key] = array_pad(explode('.', (string) $rules['field'], 2), 2, '');
        $said = $shot[$group][$key] ?? null;

        if (! is_string($said) || trim($said) === '') {
            return [];
        }

        $place = (array) ($shot['environment']['place'] ?? []);
        $known = Moto3DFilmSet::appearance($shot);
        $wide = $shot;

        foreach ([...(array) ($place['set_design']['objects'] ?? []), ...(array) ($place['objects'] ?? [])] as $object) {
            $ref = 'object:'.($place['id'] ?? '').'/'.(is_array($object) ? ($object['id'] ?? '') : '');

            if (! is_array($object) || preg_match(self::VISIBLE_REF, $ref) !== 1) {
                continue;
            }

            $wide['in_frame'][] = $ref;

            if (! isset($known[$ref])) {
                $wide['appearance'][] = ['ref' => $ref, 'data' => $object];
            }
        }

        [$found, $unread] = self::focusRefs($wide, $said, $manifest);
        $out = array_map(static fn (string $ref): array => ['ref' => $ref, 'words' => $said, 'candidates' => []], $found);

        foreach ($unread as $row) {
            if (array_intersect((array) $row['words'], (array) ($rules['built_words'] ?? [])) === []) {
                $out[] = ['ref' => null, 'words' => implode(' ', (array) $row['words']), 'candidates' => (array) $row['candidates']];
            }
        }

        return $out;
    }

    private static function focusRefs(array $shot, string $text, ?array $manifest): array
    {
        $words = (array) (Moto3DFilmSet::rules()['text'] ?? []);
        $listed = [
            ...(array) ($shot['in_frame'] ?? []),
            ...array_column(array_values(array_filter((array) ($shot['must_show'] ?? []), 'is_array')), 'ref'),
            ...array_merge([], ...array_map(static fn (array $row): array => (array) ($row['must_show_refs'] ?? []), array_values(array_filter((array) ($shot['results'] ?? []), 'is_array')))),
            ...array_merge([], ...array_map(static fn (array $row): array => (array) ($row['subject_refs'] ?? []), array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')))),
        ];
        $refs = array_values(array_unique(array_filter(array_map('strval', $listed), static fn (string $ref): bool => preg_match(self::VISIBLE_REF, $ref) === 1)));
        [$names, $heads] = self::refNames($shot, $refs, $manifest);
        $found = [];
        $unread = [];
        $actions = [];
        $previous = null;
        $textWords = Moto3DFilmSet::words($text);

        $writtenIds = [];

        foreach (Moto3DFilmSet::textRefs($text) as $written) {
            if (preg_match(self::VISIBLE_REF, $written) !== 1) {
                continue;
            }

            if (! in_array($written, $refs, true)) {
                $unread[] = ['words' => [$written], 'candidates' => [], 'status' => 'missing'];

                continue;
            }

            $writtenIds[(string) (Moto3DFilmSet::words($written)[0] ?? '')] = $written;
        }

        $ends = [...(array) ($words['relations'] ?? []), ...(array) ($words['passive'] ?? []), ...(array) ($words['visible'] ?? []), ...(array) ($words['hidden'] ?? []), ...(array) ($words['partial'] ?? []), ...(array) ($words['negators'] ?? [])];
        $groups = Moto3DFilmSet::textSubjects($text);

        foreach (Moto3DFilmSet::textClauses($text) as $clause) {
            foreach ($clause['words'] as $at => $word) {
                if (! in_array($word, (array) ($words['co_focus'] ?? []), true)) {
                    continue;
                }

                $group = [];

                for ($k = $at + 1; $k < count($clause['words']) && ! in_array($clause['words'][$k], $ends, true) && ! in_array($clause['words'][$k], (array) ($words['co_focus'] ?? []), true); $k++) {
                    if (! in_array($clause['words'][$k], (array) ($words['stop'] ?? []), true)) {
                        $group[] = $clause['words'][$k];
                    }
                }

                if ($group !== []) {
                    $groups[] = $group;
                }
            }
        }

        foreach ($groups as $group) {
            $named = array_values(array_intersect_key($writtenIds, array_flip($group)));

            if ($named !== []) {
                $found = [...$found, ...$named];
                $previous = $named[0];

                continue;
            }

            $head = (string) end($group);
            $scores = [];

            foreach ($names as $ref => $name) {
                if (self::named([$head], $name) || self::named($heads[$ref], $group) || count(array_filter($group, static fn (string $word): bool => self::named([$word], $name))) >= 2) {
                    $scores[$ref] = count(array_filter($group, static fn (string $word): bool => self::named([$word], $name)));
                }
            }

            $scores = array_filter($scores);
            $best = $scores === [] ? [] : array_keys($scores, max($scores), true);
            $plural = count($best) > 1 && array_filter($best, static fn (int|string $ref): bool => in_array($head, $names[$ref], true) || ! self::named([$head], $names[$ref])) === [];

            if (count($best) === 1 || $plural) {
                $found = [...$found, ...array_map('strval', $best)];
                $previous = (string) $best[0];

                continue;
            }

            $doing = $best === [] ? self::actionTerm($shot, $head) : [];
            $owned = $best === [] && $doing === [] && $previous === 'vehicle' && self::possessed($textWords, $group, (array) ($words['stop'] ?? [])) ? self::vehicleTerm($shot, $head, $names, $heads) : [];

            if ($doing !== []) {
                $actions = [...$actions, ...$doing];
            } elseif ($owned !== []) {
                $found = [...$found, ...$owned];
            } else {
                $unread[] = ['words' => $group, 'candidates' => array_map('strval', $best)];
            }
        }

        return [array_values(array_unique($found)), $unread, array_values(array_unique($actions))];
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  list<string>  $words  what the text says hides the subject (Moto3DFilmSet::occluderWords())
     * @param  array<string, mixed>|null  $manifest
     * @param  array<string, array<string, mixed>>  $registry  the film set registry by semantic reference
     * @return array{0: list<string>, 1: string} the runtime reference of the one thing of the shot the words name, or none and why
     */
    private static function occluderRefs(array $shot, array $words, ?array $manifest, array $registry): array
    {
        [$found, $unread] = self::focusRefs($shot, implode(' ', $words), $manifest);

        if (count($found) !== 1 || $unread !== []) {
            return [[], $found === [] ? 'không khớp tên vật nào của shot' : 'khớp nhiều vật ('.implode(', ', $found).')'];
        }

        $runtime = $found[0] === 'vehicle' || preg_match('/^(part:P[0-9]{2,3}|character:CH[0-9]{2})$/', $found[0]) === 1 ? $found[0] : ($registry[$found[0]]['runtime_ref'] ?? $shot['floor_plan'][$found[0]] ?? null);

        return is_string($runtime) ? [[$runtime], ''] : [[], "là {$found[0]} mà bối cảnh phim không dựng"];
    }

    private static function refNames(array $shot, array $refs, ?array $manifest): array
    {
        $words = (array) (Moto3DFilmSet::rules()['text'] ?? []);
        $stop = (array) ($words['stop'] ?? []);
        $people = array_values(array_filter($refs, static fn (string $ref): bool => str_starts_with($ref, 'character:')));
        $parts = array_column(array_values(array_filter((array) ($manifest['parts'] ?? []), 'is_array')), 'name', 'part_id');
        $appearance = Moto3DFilmSet::appearance($shot);
        $names = [];
        $heads = [];

        foreach ($refs as $ref) {
            $generic = $ref === 'vehicle' || str_starts_with($ref, 'character:');
            $name = match (true) {
                $ref === 'vehicle' => (array) ($words['vehicle'] ?? []),
                str_starts_with($ref, 'character:') => [strtolower(substr($ref, 10)), ...(count($people) === 1 ? (array) ($words['person'] ?? []) : [])],
                str_starts_with($ref, 'part:') => Moto3DFilmSet::words((string) ($parts[substr($ref, 5)] ?? $appearance[$ref]['name'] ?? '')),
                default => Moto3DFilmSet::words((string) ($appearance[$ref]['name'] ?? '')),
            };
            $names[$ref] = array_values(array_diff($name, $stop));
            $heads[$ref] = $generic ? $names[$ref] : array_slice($names[$ref], -1);

            if (! $generic) {
                $names[$ref][] = strtolower((string) preg_replace('/^.*[:\/]/', '', $ref));
            }
        }

        return [$names, $heads];
    }

    private static function handOfAction(array $shot, string $person, array $words, ?array $manifest): array
    {
        $found = [];

        foreach (self::actionsNaming($shot, $words, $manifest) as $action) {
            if (in_array($person, array_map('strval', [...(array) ($action['actor_refs'] ?? []), ...(array) ($action['subject_refs'] ?? [])]), true)) {
                $found[] = $action;
            }
        }

        if (count($found) !== 1) {
            return [[], count($found) > 1 ? 'ambiguous' : 'missing'];
        }

        $side = self::SIDES[strtolower((string) ($found[0]['hand'] ?? ''))] ?? null;

        if ($side !== null) {
            return [$side, 'derived'];
        }

        $builds = Moto3DFilmSet::builds($shot);
        $recipe = $builds ? Moto3DFilmSet::recipe($found[0], static fn (string $object): ?string => Moto3DFilmSet::componentTypeOf($shot, $object), $shot) : null;
        $behavior = is_string($recipe['behavior_id'] ?? null) ? $recipe['behavior_id'] : ($found[0]['execution']['behavior_id'] ?? null);
        $definition = is_string($behavior) ? Moto3DBehaviorCatalog::behavior($behavior, $builds ? Moto3DBehaviorCatalog::filmSha256() : null) : null;
        $default = $definition === null ? null : (Moto3DBehaviorCatalog::parameters($definition, [])['hand'] ?? null);

        return in_array($default, ['hand_l', 'hand_r'], true) ? [[$default], 'assumed'] : [[], 'unsupported'];
    }

    private static function seenConflicts(array $required): array
    {
        $out = [];

        foreach ($required as $seen) {
            if (($seen['mandatory'] ?? false) !== true || ! is_string($seen['runtime_ref'] ?? null) || array_intersect((array) $seen['checks'], self::SHOWING_CHECKS) === []) {
                continue;
            }

            foreach ($required as $unseen) {
                if (($unseen['mandatory'] ?? false) === true && ($unseen['runtime_ref'] ?? null) === $seen['runtime_ref'] && array_intersect((array) $unseen['checks'], self::HIDING_CHECKS) !== []
                    && max($seen['from_frame'], $unseen['from_frame']) < min($seen['to_frame_exclusive'], $unseen['to_frame_exclusive'])) {
                    $out[] = [$seen, $unseen];
                }
            }
        }

        return $out;
    }

    private static function sideConflicts(array $shot, ?array $manifest, string $base): array
    {
        $body = (array) (Moto3DFilmSet::rules()['visibility']['body_parts'] ?? []);
        $sided = array_intersect_key(array_map(static fn (mixed $part): array => (array) ($part['phrases'] ?? []), (array) ($body['parts'] ?? [])), ['hand_l' => true, 'hand_r' => true]);
        $out = [];

        foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $index => $action) {
            $side = self::SIDES[strtolower((string) ($action['hand'] ?? ''))] ?? null;

            if ($side === null || count($side) !== 1) {
                continue;
            }

            $subjects = array_values(array_filter(array_map('strval', (array) ($action['subject_refs'] ?? [])), static fn (string $ref): bool => preg_match(self::VISIBLE_REF, $ref) === 1 && ! str_starts_with($ref, 'character:')));
            $names = self::refNames($shot, $subjects, $manifest)[0];
            $texts = ["actions/{$index}/start_condition" => $action['start_condition'] ?? null, "actions/{$index}/end_condition" => $action['end_condition'] ?? null, "actions/{$index}/result" => $action['result'] ?? null]
                + array_combine(array_map(static fn (string $field): string => str_replace('.', '/', $field), (array) ($body['fields'] ?? [])), array_map(static fn (string $field): mixed => $shot[explode('.', $field)[0]][explode('.', $field)[1] ?? ''] ?? null, (array) ($body['fields'] ?? [])));

            foreach ($texts as $pointer => $text) {
                foreach (is_string($text) ? Moto3DFilmSet::textMentions($text, $sided) : [] as $mention) {
                    $touched = $mention['contact'] === 'for' && array_filter($names, static fn (array $name): bool => self::named($mention['object'], $name)) !== [];

                    if ($touched && $mention['key'] !== $side[0]) {
                        $out[] = ['action_id' => (string) ($action['action_id'] ?? ''), 'action_pointer' => "{$base}/actions/{$index}/hand", 'action_hand' => $side[0], 'text_pointer' => "{$base}/{$pointer}", 'text_hand' => $mention['key'], 'text' => $text];
                    }
                }
            }
        }

        return $out;
    }

    private static function mentionWindow(array $shot, array $mention, ?array $span, ?array $manifest, int $duration): ?array
    {
        $relation = $mention['relation'];

        if ($relation === null) {
            return match (true) {
                $span === null => [0, $duration],
                $mention['stage'] === 0 => $span,
                default => [$span[1], $duration],
            };
        }

        if ($relation['kind'] === 'throughout') {
            return [0, $duration];
        }

        if ($relation['kind'] === 'end') {
            $marks = array_values(array_filter(array_map(static fn (mixed $result): mixed => is_array($result) ? ($result['at_ms'] ?? null) : null, (array) ($shot['results'] ?? [])), 'is_int'));

            return $marks !== [] ? [max($marks), $duration] : ($span === null ? null : [$span[1], $duration]);
        }

        $referred = array_filter(self::actionsNaming($shot, $relation['words'], $manifest), static fn (array $action): bool => is_int($action['start_ms'] ?? null) && is_int($action['end_ms'] ?? null));

        if ($referred === []) {
            return null;
        }

        $from = min(array_column($referred, 'start_ms'));
        $to = max(array_column($referred, 'end_ms'));

        return match ($relation['kind']) {
            'after' => [$to, $duration],
            'until' => [0, $to],
            'before' => [0, $relation['passive'] ? $to : $from],
            default => [$from, $to],
        };
    }

    private static function actionsNaming(array $shot, array $words, ?array $manifest): array
    {
        $said = array_values(array_diff($words, (array) (Moto3DFilmSet::rules()['text']['stop'] ?? [])));
        $out = [];

        foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $action) {
            $subjects = array_values(array_filter(array_map('strval', (array) ($action['subject_refs'] ?? [])), static fn (string $ref): bool => preg_match(self::VISIBLE_REF, $ref) === 1 && ! str_starts_with($ref, 'character:')));

            foreach (self::refNames($shot, $subjects, $manifest)[0] as $name) {
                if (self::named($said, $name)) {
                    $out[] = $action;

                    break;
                }
            }
        }

        return $out;
    }

    private static function named(array $words, array $names): bool
    {
        foreach ($words as $word) {
            foreach ($names as $name) {
                if ($word === $name || $word === $name.'s' || $word === $name.'es') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function actionTerm(array $shot, string $head): array
    {
        $out = [];

        foreach (array_values(array_filter((array) ($shot['actions'] ?? []), 'is_array')) as $action) {
            if (is_string($action['action_id'] ?? null) && self::named([$head], preg_split('/_+/', strtolower((string) ($action['operation'] ?? ''))) ?: [])) {
                $out[] = $action['action_id'];
            }
        }

        return $out;
    }

    private static function possessed(array $words, array $group, array $stop): bool
    {
        $at = Moto3DFilmSet::phraseAt($words, $group);

        for ($k = ($at ?? 0) - 1; $at !== null && $k >= 0; $k--) {
            if ($words[$k] === 'its') {
                return true;
            }

            if (! in_array($words[$k], $stop, true) || $words[$k] === 'and') {
                return false;
            }
        }

        return false;
    }

    private static function vehicleTerm(array $shot, string $head, array $names, array $heads): array
    {
        $vehicle = (array) (Moto3DFilmSet::appearance($shot)['vehicle'] ?? []);
        $texts = array_filter($vehicle, static fn (mixed $value, string|int $key): bool => is_string($value) && $key !== 'name', ARRAY_FILTER_USE_BOTH);
        $parts = array_filter(array_keys($names), static fn (string $ref): bool => str_starts_with($ref, 'part:'));

        foreach ($texts as $value) {
            foreach (preg_split('/[.;:]+/u', (string) $value) ?: [] as $sentence) {
                $words = Moto3DFilmSet::words($sentence);
                $at = array_search($head, $words, true);

                if ($at === false) {
                    continue;
                }

                $before = array_slice($words, 0, $at);
                $named = array_values(array_filter($parts, static fn (string $ref): bool => self::named($before, $heads[$ref])));

                if ($named !== []) {
                    return $named;
                }
            }
        }

        return [];
    }

    /**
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
     * @param  array<string, mixed>  $plan  the handoff
     * @param  array<string, mixed>  $action  an action of the shot that runs through a cut (phase start, middle or finish)
     * @return ?string what breaks its one clock across the shots of the film, in film order: when it starts past 0 the shot before, and when it ends before its duration the shot after, does not hold the same action id, holds it with another duration, or holds a range of it that overlaps this one or leaves a gap before it; null when the ranges join
     */
    private static function clockFault(array $plan, string $shotId, array $action): ?string
    {
        $shots = array_values(array_filter((array) ($plan['shots'] ?? []), 'is_array'));
        $at = array_search($shotId, array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $shots), true);
        $id = (string) $action['action_id'];
        $duration = (int) $action['duration_ms'];
        $said = [];

        foreach ([[-1, (int) $action['progress_start_ms'], 'progress_end_ms', 'trước'], [1, (int) $action['progress_end_ms'], 'progress_start_ms', 'sau']] as [$step, $here, $field, $side]) {
            if (($step < 0 && $here <= 0) || ($step > 0 && $here >= $duration)) {
                continue;
            }

            $other = $at === false ? null : ($shots[$at + $step] ?? null);
            $same = array_values(array_filter((array) ($other['actions'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['action_id'] ?? null) === $id));

            if ($same === []) {
                $said[] = 'shot '.$side.' ('.(is_array($other) ? (string) ($other['id'] ?? '?') : 'không có').") không giữ {$id} mà {$id} ".($step < 0 ? "tiếp từ {$here}" : "dừng ở {$here}")."/{$duration} ms";

                continue;
            }

            $there = (int) ($same[0][$field] ?? -1);
            $overlap = $step < 0 ? $there - $here : $here - $there;

            if ((int) ($same[0]['duration_ms'] ?? -1) !== $duration) {
                $said[] = "shot {$side} {$other['id']} giữ {$id} dài ".(int) ($same[0]['duration_ms'] ?? -1)." ms, shot này {$duration} ms";
            } elseif ($overlap !== 0) {
                $said[] = "shot {$side} {$other['id']} ".($step < 0 ? 'dừng' : 'tiếp từ')." {$id} ở {$there}/{$duration} ms, shot này ".($step < 0 ? "tiếp từ {$here}" : "dừng ở {$here}").' ms: hai đoạn '.($overlap > 0 ? 'trùng nhau' : 'hở nhau').' '.abs($overlap).' ms';
            }
        }

        return $said === [] ? null : implode('; ', $said);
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
