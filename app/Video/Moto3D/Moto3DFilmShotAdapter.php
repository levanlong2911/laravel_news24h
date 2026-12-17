<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoShotFilmPlanner;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto\MotoWork;

final class Moto3DFilmShotAdapter
{
    /** @var string the operation of a source action that holds a state the cut keeps, with no motion of its own */
    public const HOLD_STATE = 'hold_state';

    /** @var string a reference of the film contract: the vehicle, or a kind and its id */
    public const REF = '/^(?:vehicle|[a-z_]+:[^\s:]+)$/';

    /** @var string the key a shot carries the faults normalized() found on it under, once it has been normalized upstream */
    public const SHAPE_FAULTS = 'source_shape_faults';

    public static function shot(array $source, array $model): array
    {
        if (! MotoShotFilmSource::isShot($source)) {
            return $source;
        }

        ['shot' => $source, 'faults' => $shapeFaults] = self::normalized($source);

        $fps = is_int($source['timeline']['fps'] ?? null) ? $source['timeline']['fps'] : Moto3DShotDraft::FPS;
        $duration = (int) ceil($source['timeline']['frame_count'] * 1000 / $fps);
        $time = static fn (int $ms): int => max(0, intdiv((MotoShotFilmPlanner::boundaryFrame($source['timeline']['film_start_ms'] + $ms, $fps) - $source['timeline']['start_frame']) * 1000, $fps));
        ['action_timeline' => $steps, 'action_map' => $map, 'unknown_actors' => $unknownActors] = self::actionMap($source);
        $camera = $source['camera'];
        $target = (string) $camera['target_ref'];
        $cameraRefs = MotoShotFilmSource::typedCamera($source)
            ? array_values(array_map('strval', array_column((array) $camera['bindings'], 'ref')))
            : array_values(array_unique([$target, ...array_column($camera['path'], 'look_at_ref')]));
        $registry = array_column(array_values(array_filter((array) ($source['film_set']['registry'] ?? []), 'is_array')), null, 'semantic_ref');
        $setProblems = array_column(array_values(array_filter((array) ($source['film_set']['problems'] ?? []), 'is_array')), null, 'semantic_ref');
        $resolved = static fn (string $ref): bool => isset($source['floor_plan'][$ref]) || (isset($registry[$ref]) && ! isset($setProblems[$ref]));
        $unboundCamera = array_values(array_filter($cameraRefs, static fn (string $ref): bool => (str_starts_with($ref, 'feature:') || str_starts_with($ref, 'zone:')) && ! $resolved($ref)));
        $camera['target'] = match (true) {
            $target === 'vehicle' => 'motorcycle', str_starts_with($target, 'part:') => 'part', str_starts_with($target, 'character:') => 'person', default => 'place'
        };
        $camera['target_part'] = str_starts_with($target, 'part:') ? substr($target, 5) : null;
        $camera['path'] = array_map(static fn (array $segment): array => array_replace($segment, ['start_ms' => $time($segment['start_ms']), 'end_ms' => $time($segment['end_ms']), 'look_at' => $segment['look_at_ref']]), $camera['path']);

        if ($camera['path'] !== []) {
            $camera['path'][count($camera['path']) - 1]['end_ms'] = $duration;
        }

        if (MotoShotFilmSource::typedCamera($source)) {
            $vertical = $camera['vertical_mode'] ?? null;
            $camera['height_m'] = $vertical === 'height' ? $camera['vertical_value'] : null;
            $camera['elevation_deg'] = $vertical === 'elevation' ? $camera['vertical_value'] : null;
            $camera['azimuth_deg'] = ($camera['frame_ref'] ?? null) === 'vehicle' ? ($camera['azimuth_deg'] ?? null) : null;
        }

        $before = $source['states']['frames']['first'] ?? $source['states']['before'];
        $last = $source['states']['frames']['last'] ?? $source['states']['after'];
        $inherited = is_array($source['inherited_state'] ?? null) ? $source['inherited_state'] : ['states' => [], 'connections' => [], 'chain' => [], 'broken' => null, 'conflicts' => []];
        $before['states'] = (array) ($before['states'] ?? []) + array_map(static fn (array $row): array => ['value' => $row['value'], 'inherited' => true] + $row, (array) $inherited['states']);
        $before['connections'] = (array) ($before['connections'] ?? []) + (array) $inherited['connections'];
        $finished = ($before['states']['vehicle|completion']['value'] ?? null) === 'finished';
        $parts = [];
        $held = [];
        $absent = [];
        $unknown = [];

        foreach ((array) ($model['manifest']['parts'] ?? []) as $part) {
            $id = (string) $part['part_id'];
            $ref = 'part:'.$id;
            $placement = $before['placements'][$ref] ?? null;
            $connection = $before['connections'][$ref] ?? null;
            $attached = ($connection['change'] ?? null) === 'attach' && (($connection['parent_ref'] ?? null) === 'vehicle' || str_starts_with((string) ($connection['parent_ref'] ?? ''), 'part:'));
            $mountedOnVehicle = ($placement['relation'] ?? null) === 'mounted_on' && ($placement['anchor_ref'] ?? null) === 'vehicle' && ($connection['change'] ?? null) !== 'detach';
            $on = $finished || $attached || $mountedOnVehicle;
            $host = (string) ($placement['anchor_ref'] ?? '');
            $onShownPart = ($placement['relation'] ?? null) === 'mounted_on' && str_starts_with($host, 'part:') && in_array($host, $source['in_frame'], true) && ($connection['change'] ?? null) !== 'detach';

            if (($placement['presence'] ?? null) === 'absent' || (! $on && ! $onShownPart && ! in_array('vehicle', $source['in_frame'], true) && ! in_array($ref, $source['in_frame'], true))) {
                $absent[] = ['part' => $id];
            } elseif ($on) {
                $parts[] = ['part' => $id, 'presentation' => 'installed'];
            } elseif (is_array($placement)) {
                $held[$id] = ['location' => 'off_motorcycle', 'status' => 'source_placement', 'source' => $placement];
                $parts[] = ['part' => $id, 'presentation' => 'source_placement'];
            } elseif (($part['present'] ?? false) === true) {
                $unknown[] = $ref;
            }
        }

        $derived = [];

        foreach (self::firstFrameParts($source, $model, $unknown, array_column($parts, 'presentation', 'part')) as $ref => $row) {
            $held[substr($ref, 5)] = $row['held'];
            $parts[] = ['part' => substr($ref, 5), 'presentation' => $row['presentation']];
            $unknown = array_values(array_diff($unknown, [$ref]));
            $derived[] = ['ref' => $ref, 'decision' => $row['presentation'], 'status' => $row['held']['status'], 'evidence' => $row['held']['source']];
        }

        $kept = self::keptThroughShot($source, $model, $unknown, array_column($parts, 'presentation', 'part'), $inherited);

        foreach ($kept['parts'] as $ref => $row) {
            if (isset($row['held'])) {
                $held[substr($ref, 5)] = $row['held'];
            }

            $parts[] = ['part' => substr($ref, 5), 'presentation' => $row['presentation']];
            $unknown = array_values(array_diff($unknown, [$ref]));
            $derived[] = ['ref' => $ref, 'decision' => $row['presentation'], 'status' => $row['status'], 'evidence' => $row['evidence']];
        }

        $operating = static function (array $state): array {
            $lights = [];

            foreach ($state['states'] as $row) {
                if ($row['property'] === 'light' && str_starts_with($row['subject_ref'], 'part:')) {
                    $lights[] = ['light_id' => substr($row['subject_ref'], 5), 'state' => $row['value']];
                }
            }

            return ['vehicle_motion' => $state['states']['vehicle|motion']['value'] ?? null, 'engine' => ['state' => $state['states']['vehicle|engine']['value'] ?? null], 'lights' => $lights, 'support_refs' => []]
                + (is_array($state['states']['vehicle|side_stand'] ?? null) ? ['side_stand' => array_intersect_key($state['states']['vehicle|side_stand'], ['value' => true, 'basis' => true, 'moment' => true])] : []);
        };

        $visibility = MotoShotFilmSource::typedCamera($source)
            ? Moto3DFilmShotSource::visibility($source, array_column($steps, 'id', 'source_action_id'), (int) (Moto3DTolerances::document()['result']['min_frames'] ?? 6), is_array($model['manifest'] ?? null) ? $model['manifest'] : null)
            : null;

        return [
            'id' => $source['id'], 'scene' => $source['scene'], 'purpose' => $source['purpose'], 'first_frame' => $source['first_frame'], 'end_frame' => $source['end_frame'],
            'native_source' => $source, 'native_unplaced' => $unknown, 'native_derived_parts' => $derived, 'native_derived_conflicts' => $kept['conflicts'], 'native_fps' => $fps, 'native_visibility' => $visibility, 'native_shape_faults' => $shapeFaults,
            'native_unknown_actors' => $unknownActors, 'action_map' => $map,
            'inherited_state' => $inherited, 'native_state_conflicts' => array_values((array) ($inherited['conflicts'] ?? [])),
            'native_unbound_camera' => $unboundCamera,
            'native_unresolved_refs' => array_values(array_unique(array_filter([...$source['in_frame'], ...$cameraRefs], static fn (string $ref): bool => (str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) && ! $resolved($ref)))),
            'film_set' => is_array($source['film_set'] ?? null) ? $source['film_set'] : null,
            'render_duration_ms' => $duration, 'used_start_ms' => 0, 'used_duration_ms' => $duration,
            'camera' => $camera, 'action_timeline' => $steps, 'people' => MotoShotFilmSource::people($source), 'parts' => $parts, 'held_parts' => $held, 'absent_parts' => $absent,
            'operating_start' => $operating($before), 'operating_end' => $operating($last),
            'environment' => ['mode' => 'background', 'background' => $source['uses'][0]['background'] ?? null],
            'composition' => $source['composition'], 'continuity' => ['changes' => [], 'carries' => []],
        ];
    }

    /**
     * @param  mixed  $item  an item of a list of references of a shot
     * @return ?string its reference: the item itself when it is a reference, the reference a row names under ref, part:id for a row that names its part under part alone (the shape of the shots before the film contract); null when no reference can be read from it
     */
    public static function refOf(mixed $item): ?string
    {
        $value = match (true) {
            is_string($item) => $item,
            is_array($item) && array_key_exists('ref', $item) => is_string($item['ref']) ? $item['ref'] : null,
            is_array($item) && is_string($item['part'] ?? null) => 'part:'.$item['part'],
            default => null,
        };

        return $value !== null && preg_match(self::REF, $value) === 1 ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $source  a shot of the film handoff
     * @return array{shot: array<string, mixed>, faults: list<array{path: string, expected: string, actual: string, format: ?string, resolution: string}>} the shot with every reference the 3D layer reads in one shape (refOf()): in_frame, the must_show_refs of its results and the actor_refs and subject_refs of its actions as reference strings; off_frame as rows with ref and effect (a bare reference has an empty effect); must_show and the roles of its actions as rows with their reference under ref; every other field of a row kept as the source gives it, so a shot that already holds to the contract comes back unchanged. Each item no reference can be read from, a list that is not a list and a composition field that is not text is left out of the shot and returned with its pointer, the shape expected, what was found (cut to 120 characters), the format of the shot and how it is resolved; a shot normalized upstream hands its faults on under SHAPE_FAULTS
     */
    public static function normalized(array $source): array
    {
        $base = 'shots/'.(is_string($source['id'] ?? null) ? $source['id'] : '?');
        $format = is_string($source['format'] ?? null) ? $source['format'] : null;
        $faults = array_values(array_filter((array) ($source[self::SHAPE_FAULTS] ?? []), 'is_array'));
        unset($source[self::SHAPE_FAULTS]);
        $fault = static function (string $pointer, string $expected, mixed $actual) use (&$faults, $format): void {
            $shown = is_array($actual) ? 'array '.json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : get_debug_type($actual).' '.var_export($actual, true);
            $faults[] = ['path' => $pointer, 'expected' => $expected, 'actual' => mb_strlen($shown) > 120 ? mb_substr($shown, 0, 117).'...' : $shown, 'format' => $format, 'resolution' => 'Không đọc được tham chiếu này nên không lập shot bằng code — sửa nguồn theo hợp đồng, không đoán.'];
        };
        $list = static function (array $holder, string $key, string $pointer, string $expected, callable $read) use ($fault): array {
            if (! array_key_exists($key, $holder)) {
                return $holder;
            }

            if (! is_array($holder[$key]) || ! array_is_list($holder[$key])) {
                $fault("{$pointer}/{$key}", "a list of {$expected}", $holder[$key]);
                $holder[$key] = [];

                return $holder;
            }

            $out = [];

            foreach ($holder[$key] as $index => $item) {
                $read($item, "{$pointer}/{$key}/{$index}", $out);
            }

            $holder[$key] = $out;

            return $holder;
        };
        $reference = static function (mixed $item, string $pointer, array &$out) use ($fault): void {
            $ref = self::refOf($item);

            if ($ref === null) {
                $fault($pointer, 'a reference string', $item);

                return;
            }

            $out[] = $ref;
        };
        $row = static function (string $expected, array $defaults, bool $bare) use ($fault): callable {
            return static function (mixed $item, string $pointer, array &$out) use ($expected, $defaults, $bare, $fault): void {
                $ref = self::refOf($item);

                if ($ref === null || (! $bare && ! is_array($item))) {
                    $fault($pointer, $expected, $item);

                    return;
                }

                $read = is_array($item) ? $item : [];

                if (! array_key_exists('ref', $read)) {
                    unset($read['part']);
                }

                $read = array_replace($read, ['ref' => $ref]) + $defaults;

                foreach (array_keys($defaults) as $key) {
                    if (! is_string($read[$key])) {
                        $fault("{$pointer}/{$key}", 'a text', $read[$key]);
                        $read[$key] = '';
                    }
                }

                $out[] = $read;
            };
        };

        $source = $list($source, 'in_frame', $base, 'reference strings', $reference);
        $source = $list($source, 'off_frame', $base, 'reference strings or rows {ref, effect}', $row('a reference string or a row {ref, effect}', ['effect' => ''], true));
        $source = $list($source, 'must_show', $base, 'rows {ref, …}', $row('a row with its reference under ref', [], false));

        foreach (['results', 'actions'] as $key) {
            if (! array_key_exists($key, $source)) {
                continue;
            }

            if (! is_array($source[$key]) || ! array_is_list($source[$key])) {
                $fault("{$base}/{$key}", 'a list of rows', $source[$key]);
                $source[$key] = [];

                continue;
            }

            foreach ($source[$key] as $index => $item) {
                if (! is_array($item)) {
                    $fault("{$base}/{$key}/{$index}", 'a row', $item);
                    unset($source[$key][$index]);

                    continue;
                }

                $pointer = "{$base}/{$key}/{$index}";
                $item = $key === 'results'
                    ? $list($item, 'must_show_refs', $pointer, 'reference strings', $reference)
                    : $list($list($list($item, 'actor_refs', $pointer, 'reference strings', $reference), 'subject_refs', $pointer, 'reference strings', $reference), 'roles', $pointer, 'rows {role, ref}', $row('a row {role, ref}', [], false));
                $source[$key][$index] = $item;
            }

            $source[$key] = array_values($source[$key]);
        }

        if (array_key_exists('composition', $source)) {
            if (! is_array($source['composition'])) {
                $fault("{$base}/composition", 'a row of texts', $source['composition']);
                $source['composition'] = [];
            }

            foreach ($source['composition'] as $field => $value) {
                if ($value !== null && ! is_string($value)) {
                    $fault("{$base}/composition/{$field}", 'a text', $value);
                    $source['composition'][$field] = '';
                }
            }
        }

        return ['shot' => $source, 'faults' => $faults];
    }

    /**
     * @param  array<string, mixed>  $action  an action of the shot whose start condition says who holds a part
     * @param  string  $part  the part reference the start condition has one person hold
     * @param  string  $person  the reference of that person
     * @param  string  $attaching  the id of the action of the shot that attaches the part
     * @return bool whether the action is the one that attaches the part, done by that person, on that part: its role part when it gives roles, else one of its subjects
     */
    private static function playsHeldPart(array $action, string $part, string $person, string $attaching): bool
    {
        $roles = array_values(array_filter((array) ($action['roles'] ?? []), 'is_array'));
        $parts = array_column(array_filter($roles, static fn (array $role): bool => ($role['role'] ?? null) === 'part'), 'ref');

        return ($action['action_id'] ?? null) === $attaching
            && in_array($person, array_map('strval', (array) ($action['actor_refs'] ?? [])), true)
            && ($parts === [] ? in_array($part, array_map('strval', (array) ($action['subject_refs'] ?? [])), true) : $parts === [$part]);
    }

    /**
     * @param  array<string, mixed>  $source  a shot of the film handoff
     * @param  array<string, mixed>  $model  the 3D model in use
     * @param  list<string>  $unknown  the part references nothing of the first frame has placed yet
     * @param  array<string, string>  $placed  the presentation of every part placed so far, by part id
     * @param  array<string, mixed>  $inherited  Moto3DFilmShotSource::inheritedState() of the shot: placements and connections the shots before it leave, changes the shots after it make
     * @return array{parts: array<string, array{presentation: string, status: string, evidence: array<string, mixed>, held?: array<string, mixed>}>, conflicts: list<array<string, mixed>>} parts: by part reference, each part of $unknown whose state the shot keeps from its first frame to the state the source gives after its own action: the last frame of the source states the vehicle finished after an action of the shot (vehicle|completion, basis source) and no action of the shot attaches, detaches, places or plays the part as its role part, so the part stands on the vehicle from the first frame (installed, basis derived, kept through the shot); a part a design parent of which up the chain is such a changed part comes with the nearest of them (on_part, on that parent as the first frame places or holds it, never on the vehicle before it); a part whose changed parent nothing places yet, and every part when the source states no finished vehicle after an action of the shot, stays unknown; the evidence of each names what was checked against it (checked); conflicts: each part such a derivation would place against what the source says elsewhere — the shot before leaves it detached, or puts it somewhere it would not be so (off the vehicle, absent, on another parent), or a later shot attaches it by its own action — which stays unknown, with both sources
     */
    private static function keptThroughShot(array $source, array $model, array $unknown, array $placed, array $inherited): array
    {
        if ($unknown === []) {
            return ['parts' => [], 'conflicts' => []];
        }

        $shotId = (string) $source['id'];
        $actions = array_values(array_filter((array) $source['actions'], 'is_array'));
        $actionIds = array_map('strval', array_column($actions, 'action_id'));
        $lastPointer = isset($source['states']['frames']['last']) ? 'frames/last' : 'after';
        $last = (array) ($lastPointer === 'after' ? ($source['states']['after'] ?? []) : $source['states']['frames']['last']);
        $completion = $last['states']['vehicle|completion'] ?? null;
        $moment = is_array($completion) && is_string($completion['moment'] ?? null) ? $completion['moment'] : '';

        if (! is_array($completion) || ($completion['value'] ?? null) !== 'finished' || ($completion['basis'] ?? null) !== 'source' || preg_match('/^after:(AC[0-9]{2,3})$/', $moment, $match) !== 1 || ! in_array($match[1], $actionIds, true)) {
            return ['parts' => [], 'conflicts' => []];
        }

        $changed = [];

        foreach ([(array) ($source['states']['after'] ?? []), $last] as $state) {
            foreach (array_filter((array) ($state['connections'] ?? []), 'is_array') as $ref => $connection) {
                if (in_array((string) ($connection['action'] ?? ''), $actionIds, true)) {
                    $changed[(string) $ref] = (string) $connection['action'];
                }
            }

            foreach (array_filter((array) ($state['placements'] ?? []), 'is_array') as $ref => $placement) {
                if (str_starts_with((string) $ref, 'part:') && preg_match('/^after:(AC[0-9]{2,3})$/', (string) ($placement['moment'] ?? ''), $at) === 1 && in_array($at[1], $actionIds, true)) {
                    $changed[(string) $ref] ??= $at[1];
                }
            }
        }

        foreach ($actions as $action) {
            foreach (array_filter((array) ($action['roles'] ?? []), 'is_array') as $role) {
                if (($role['role'] ?? null) === 'part' && is_string($role['ref'] ?? null)) {
                    $changed[$role['ref']] ??= (string) $action['action_id'];
                }
            }
        }

        $parents = array_column(array_values(array_filter((array) ($model['manifest']['parts'] ?? []), 'is_array')), 'design_parent', 'part_id');
        $basis = ['pointer' => "/shots/{$shotId}/states/{$lastPointer}/states/vehicle|completion", 'moment' => $moment, 'basis' => 'derived', 'kept_through' => $actionIds];
        $out = [];
        $conflicts = [];

        foreach ($unknown as $ref) {
            if (isset($changed[$ref]) || ! str_starts_with($ref, 'part:')) {
                continue;
            }

            $id = substr($ref, 5);
            $carrier = null;
            $seen = [];

            for ($parent = $parents[$id] ?? null; is_string($parent) && ! isset($seen[$parent]); $parent = $parents[$parent] ?? null) {
                $seen[$parent] = true;

                if (isset($changed['part:'.$parent])) {
                    $carrier = 'part:'.$parent;

                    break;
                }
            }

            $carrierState = $carrier === null ? null : ($placed[substr($carrier, 5)] ?? null);

            if ($carrier !== null && $carrierState === null) {
                continue;
            }

            $previous = is_array($inherited['placements'][$ref] ?? null) ? $inherited['placements'][$ref] : null;
            $joined = is_array($inherited['connections'][$ref] ?? null) ? $inherited['connections'][$ref] : null;
            $later = is_array($inherited['later_changes'][$ref] ?? null) ? $inherited['later_changes'][$ref] : null;
            $conflict = match (true) {
                ($joined['change'] ?? null) === 'detach' => ['kind' => 'previous_detached', 'from_shot' => $joined['from_shot'] ?? null, 'path' => $joined['path'] ?? null, 'value' => array_intersect_key($joined, array_flip(['action', 'change', 'parent_ref']))],
                $previous !== null && ! self::sitsOn($previous, $carrier) => ['kind' => 'previous_placement', 'from_shot' => $previous['from_shot'] ?? null, 'path' => $previous['path'] ?? null, 'value' => array_intersect_key($previous, array_flip(['moment', 'relation', 'anchor_ref', 'presence', 'location', 'zone']))],
                ($later['change'] ?? null) === 'attach' => ['kind' => 'later_attach', 'from_shot' => $later['shot_id'], 'path' => $later['path'], 'value' => ['action' => $later['action'], 'change' => 'attach']],
                default => null,
            };

            if ($conflict !== null) {
                $conflicts[] = ['ref' => $ref, 'derived' => $carrier === null ? 'installed' : 'on_part', 'carried_by' => $carrier, 'derived_from' => $basis['pointer'], 'moment' => $moment] + $conflict;

                continue;
            }

            $named = array_values(array_map(static fn (array $action): string => (string) $action['action_id'], array_filter($actions, static fn (array $action): bool => in_array($ref, array_map('strval', [...(array) ($action['subject_refs'] ?? []), ...(array) ($action['actor_refs'] ?? []), ...array_column(array_filter((array) ($action['roles'] ?? []), 'is_array'), 'ref')]), true))));
            $evidence = $basis + ['design_parent' => $parents[$id] ?? null, 'checked' => [
                'first_frame' => 'none', 'shots_before' => array_values((array) ($inherited['chain'] ?? [])),
                'previous_end' => $previous['path'] ?? ($joined['path'] ?? null), 'later_change' => $later, 'named_by_actions' => $named,
            ]];

            if ($carrier === null) {
                $out[$ref] = ['presentation' => 'installed', 'status' => 'kept_through_shot', 'evidence' => $evidence];

                continue;
            }

            $evidence += ['carried_by' => $carrier, 'changed_by' => $changed[$carrier]];
            $out[$ref] = ['presentation' => 'on_part', 'status' => 'on_parent_part', 'evidence' => $evidence, 'held' => ['location' => $carrierState === 'installed' ? MotoWork::ON : MotoWork::OFF, 'status' => 'on_parent_part', 'parent' => $carrier, 'source' => $evidence + ['span' => '']]];
        }

        return ['parts' => $out, 'conflicts' => $conflicts];
    }

    /**
     * @param  array<string, mixed>  $placement  a placement of a part the after state of a shot before gives
     * @param  ?string  $carrier  the part the derivation puts the part on, null for the vehicle
     * @return bool whether the placement agrees with the derivation: present and mounted on that carrier, or on the vehicle or a part of it when the derivation installs it
     */
    private static function sitsOn(array $placement, ?string $carrier): bool
    {
        $anchor = (string) ($placement['anchor_ref'] ?? '');

        return ($placement['presence'] ?? 'present') !== 'absent' && ($placement['relation'] ?? null) === 'mounted_on'
            && ($carrier === null ? ($anchor === 'vehicle' || str_starts_with($anchor, 'part:')) : $anchor === $carrier);
    }

    /**
     * @param  array<string, mixed>  $source  a shot of the film handoff
     * @param  array<string, mixed>  $model  the 3D model in use
     * @param  list<string>  $unknown  the part references no placement, connection or state of the first frame places
     * @param  array<string, string>  $placed  the presentation of every part the first frame places, by part id
     * @return array<string, array{held: array<string, mixed>, presentation: string}> by part reference, each part of $unknown the source places at the first frame after all, with its held_parts row and presentation: held — a part a connection change of an action of this shot attaches (so it is not attached at the first frame) that the first frame text has exactly one person hold, read alone in its phrase by Moto3DFirstFrameState::extract(), or, the first frame naming it no other way, that the start condition of that action has its own actor hold as its role part when the action starts on the first frame (basis derived, with the pointers of the condition and the roles and the hand of the action); on_part — a part the state after the shot mounts on a part placed at the first frame or held, with no connection change of its own in the shot (it comes with that part), on that part. A part placed by neither stays unknown
     */
    private static function firstFrameParts(array $source, array $model, array $unknown, array $placed): array
    {
        if ($unknown === []) {
            return [];
        }

        $shotId = (string) $source['id'];
        $actionIds = array_map('strval', array_column(array_values(array_filter((array) $source['actions'], 'is_array')), 'action_id'));
        $after = (array) ($source['states']['after'] ?? []);
        $changes = array_filter((array) ($after['connections'] ?? []), 'is_array');
        $first = (array) (($source['states']['frames']['first'] ?? $source['states']['before'] ?? [])['connections'] ?? []);
        $attached = [];

        foreach ($changes as $ref => $change) {
            if (($change['change'] ?? null) === 'attach' && in_array((string) ($change['action'] ?? ''), $actionIds, true) && ! isset($first[$ref])) {
                $attached[(string) $ref] = (string) $change['action'];
            }
        }

        $out = [];
        $candidates = array_values(array_filter($unknown, static fn (string $ref): bool => isset($attached[$ref])));

        if ($candidates !== []) {
            $people = array_values(array_map(static fn (string $ref): string => substr($ref, 10), array_filter((array) $source['in_frame'], static fn (mixed $ref): bool => is_string($ref) && str_starts_with($ref, 'character:'))));
            $parts = array_values(array_map(static fn (array $part): array => ['id' => (string) $part['part_id'], 'name' => (string) ($part['name'] ?? '')] + (isset($attached['part:'.$part['part_id']]) ? ['detached' => true] : []), array_filter((array) ($model['manifest']['parts'] ?? []), 'is_array')));
            $firstFrame = is_string($source['first_frame'] ?? null) ? $source['first_frame'] : '';
            $texts = $firstFrame === '' ? [] : [['read' => $firstFrame, 'own' => $firstFrame, 'pointer' => "/shots/{$shotId}/first_frame", 'action' => null, 'index' => null]];

            foreach (array_values((array) $source['actions']) as $index => $action) {
                if (is_array($action) && in_array($action['action_id'] ?? null, $attached, true) && ($action['start_ms'] ?? null) === 0 && is_string($action['start_condition'] ?? null) && trim($action['start_condition']) !== '') {
                    $texts[] = ['read' => $firstFrame === '' ? $action['start_condition'] : rtrim($firstFrame, " .").'. '.$action['start_condition'], 'own' => $action['start_condition'], 'pointer' => "/shots/{$shotId}/actions/{$index}/start_condition", 'action' => $action, 'index' => $index];
                }
            }

            $namedOtherwise = [];

            foreach ($texts as $entry) {
                $found = Moto3DFirstFrameState::extract(['id' => $shotId, 'first_frame' => $entry['read']], ['pointer' => '/shots/'.$shotId, 'people' => $people, 'parts' => $parts]);
                $byObject = [];
                $objectsOfSpan = [];

                foreach ($found['held'] as $row) {
                    $objectsOfSpan[$row['evidence']['span']][$row['object']] = true;
                }

                foreach ($found['held'] as $row) {
                    if (str_contains($entry['own'], $row['evidence']['span']) && count($objectsOfSpan[$row['evidence']['span']]) === 1) {
                        $byObject[$row['object']][] = $row;
                    }
                }

                if ($entry['action'] === null) {
                    $namedOtherwise = array_merge([], ...array_column($found['undetermined'], 'objects'));
                }

                foreach ($byObject as $object => $rows) {
                    $actors = array_values(array_unique(array_column($rows, 'actor')));

                    if (count($actors) !== 1 || ! in_array($object, $candidates, true) || isset($out[$object])) {
                        continue;
                    }

                    if ($entry['action'] !== null && (in_array($object, $namedOtherwise, true) || ! self::playsHeldPart($entry['action'], $object, 'character:'.$actors[0], $attached[$object]))) {
                        continue;
                    }

                    $evidence = ['pointer' => $entry['pointer']] + $rows[0]['evidence'] + ['attached_by' => $attached[$object]];

                    if ($entry['action'] !== null) {
                        $evidence += ['basis' => 'derived', 'roles' => "/shots/{$shotId}/actions/{$entry['index']}/roles", 'action_hand' => is_string($entry['action']['hand'] ?? null) ? $entry['action']['hand'] : null];
                    }

                    $out[$object] = ['held' => ['location' => MotoWork::OFF, 'status' => 'first_frame_held', 'actor' => $actors[0], 'hand' => $rows[0]['hand'], 'source' => $evidence], 'presentation' => 'held'];
                }
            }
        }

        $placements = array_filter((array) ($after['placements'] ?? []), 'is_array');

        do {
            $added = false;

            foreach ($unknown as $ref) {
                $placement = $placements[$ref] ?? null;
                $parent = (string) ($placement['anchor_ref'] ?? '');

                if (isset($out[$ref]) || ($placement['relation'] ?? null) !== 'mounted_on' || ! str_starts_with($parent, 'part:') || isset($changes[$ref])) {
                    continue;
                }

                $parentState = $out[$parent]['presentation'] ?? $placed[substr($parent, 5)] ?? null;

                if ($parentState === null) {
                    continue;
                }

                $out[$ref] = ['held' => ['location' => $parentState === 'installed' ? MotoWork::ON : MotoWork::OFF, 'status' => 'on_parent_part', 'parent' => $parent, 'source' => ['pointer' => "/shots/{$shotId}/states/after/placements/{$ref}", 'span' => (string) ($placement['condition'] ?? ''), 'moment' => $placement['moment'] ?? null]], 'presentation' => 'on_part'];
                $added = true;
            }
        } while ($added);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $source  a shot of the film handoff
     * @return array{action_timeline: list<array<string, mixed>>, action_map: list<array<string, mixed>>, unknown_actors: list<array{source_action_id: string, actor_refs: list<mixed>, path: string}>} the source actions of the shot as renderer steps, one STEPnn per action in source order, timed on the pinned frames of the shot (start_frame, fps; MotoShotFilmPlanner::boundaryFrame()), and the table that maps each step and actor to its binding and source action; the actions that name no actor the renderer knows. A held state that names no actor is played by the one person its subject names (stateActor()): its step and its rows keep the source action as it is and say so in actor_basis
     */
    public static function actionMap(array $source): array
    {
        $fps = is_int($source['timeline']['fps'] ?? null) ? $source['timeline']['fps'] : Moto3DShotDraft::FPS;
        $duration = (int) ceil($source['timeline']['frame_count'] * 1000 / $fps);
        $time = static fn (int $ms): int => max(0, intdiv((MotoShotFilmPlanner::boundaryFrame($source['timeline']['film_start_ms'] + $ms, $fps) - $source['timeline']['start_frame']) * 1000, $fps));
        $steps = [];
        $map = [];
        $unknownActors = [];

        foreach ($source['actions'] as $index => $action) {
            $actors = self::sourceActors((array) $action['actor_refs']);
            $stateActor = $actors === [] ? self::stateActor((array) $action, (array) $source['in_frame'], "shots/{$source['id']}/actions/{$index}") : null;

            if ($stateActor !== null) {
                $actors = [$stateActor['actor']];
            }

            if ($actors === []) {
                $unknownActors[] = ['source_action_id' => (string) $action['action_id'], 'actor_refs' => array_values((array) $action['actor_refs']), 'path' => "shots/{$source['id']}/actions/{$index}/actor_refs"];
            }

            $step = [
                'id' => sprintf('STEP%02d', $index + 1), 'source_action_id' => $action['action_id'], 'source_action' => $action,
                'start_ms' => $time($action['start_ms']), 'end_ms' => min($duration, $time($action['end_ms'])),
                'actor_ids' => $actors, 'event_ids' => [], 'action' => $action['operation'].': '.($action['start_condition'] ?? '').' → '.($action['end_condition'] ?? ''), 'result' => $action['result'],
                ...($stateActor === null ? [] : ['actor_basis' => $stateActor['basis']]),
            ];
            $steps[] = $step;

            foreach ($actors as $actor) {
                $map[] = [
                    'shot_id' => (string) $source['id'],
                    'step_id' => $step['id'],
                    'actor' => $actor,
                    'binding_id' => $step['id'].'.'.$actor,
                    'source_action_id' => (string) $action['action_id'],
                    'operation' => (string) $action['operation'],
                    'hand' => is_string($action['hand'] ?? null) ? $action['hand'] : null,
                    'phase' => (string) $action['phase'],
                    'start_ms' => $step['start_ms'],
                    'end_ms' => $step['end_ms'],
                    'source_start_ms' => (int) $action['start_ms'],
                    'source_end_ms' => (int) $action['end_ms'],
                    'progress_start_ms' => (int) $action['progress_start_ms'],
                    'progress_end_ms' => (int) $action['progress_end_ms'],
                    'duration_ms' => (int) $action['duration_ms'],
                    'roles' => array_values((array) ($action['roles'] ?? [])),
                    'evidence' => "shots/{$source['id']}/actions/{$index}",
                    'start_condition' => $action['start_condition'] ?? null,
                    'end_condition' => $action['end_condition'] ?? null,
                    'result' => $action['result'] ?? null,
                    ...($stateActor === null ? [] : ['actor_basis' => $stateActor['basis']]),
                ];
            }
        }

        return ['action_timeline' => $steps, 'action_map' => $map, 'unknown_actors' => $unknownActors];
    }

    /**
     * @param  array<string, mixed>  $action  a source action of the handoff that names no actor (actor_refs)
     * @param  list<mixed>  $inFrame  in_frame of the shot
     * @param  string  $path  the pointer of the action in the handoff
     * @return ?array{actor: string, basis: array{rule: string, from: string, path: string, actor_refs: list<mixed>}} the person who plays a held state: only for operation hold_state of execution_kind scene_state, support_status state_only and no behavior, when its subject roles and subject_refs name exactly one person and that person is in the frame; the actor_refs of the source are kept as they are, the mapping is the 3D layer's and names its source. Null for any other action (a moving action with no actor stays unknown) or when the subject is not one person
     */
    public static function stateActor(array $action, array $inFrame, string $path): ?array
    {
        $execution = is_array($action['execution'] ?? null) ? $action['execution'] : [];

        if (($action['operation'] ?? null) !== self::HOLD_STATE || ($execution['execution_kind'] ?? null) !== 'scene_state' || ($execution['support_status'] ?? null) !== 'state_only' || ($execution['behavior_id'] ?? null) !== null) {
            return null;
        }

        $people = [];
        $rolePath = null;

        foreach ((array) ($action['roles'] ?? []) as $index => $role) {
            if (is_array($role) && ($role['role'] ?? null) === 'subject' && is_string($role['ref'] ?? null) && preg_match('/^character:(CH[0-9]{2})$/', $role['ref'], $match) === 1) {
                $people[$match[1]] = true;
                $rolePath ??= "{$path}/roles/{$index}";
            }
        }

        foreach ((array) ($action['subject_refs'] ?? []) as $ref) {
            if (is_string($ref) && preg_match('/^character:(CH[0-9]{2})$/', $ref, $match) === 1) {
                $people[$match[1]] = true;
            }
        }

        if (count($people) !== 1 || $rolePath === null) {
            return null;
        }

        $actor = (string) array_key_first($people);

        if (! in_array('character:'.$actor, $inFrame, true)) {
            return null;
        }

        return ['actor' => $actor, 'basis' => ['rule' => 'hold_state_subject', 'from' => 'roles.subject', 'path' => $rolePath, 'actor_refs' => array_values((array) ($action['actor_refs'] ?? []))]];
    }

    /**
     * @param  list<string>  $actorRefs  actor_refs of an action of the handoff
     * @return list<string> the actors the source names: each character:CHnn as CHnn, and vehicle only when the source names the vehicle as an actor; empty when the source names no actor the renderer knows
     */
    public static function sourceActors(array $actorRefs): array
    {
        $actors = [];

        foreach ($actorRefs as $ref) {
            if (is_string($ref) && preg_match('/^character:(CH[0-9]{2})$/', $ref, $match) === 1) {
                $actors[$match[1]] = true;
            } elseif ($ref === 'vehicle') {
                $actors['vehicle'] = true;
            }
        }

        return array_values(array_map('strval', array_keys($actors)));
    }

    /**
     * @param  array<string, mixed>  $step  a step of action_timeline
     * @return list<string> the actors of the step, one binding each: for a step of the film handoff (source_action) the actors the source names, vehicle only when it names the vehicle; for a legacy step its characters, or the vehicle when it names none (the convention its plans were made under)
     */
    public static function stepActors(array $step): array
    {
        $ids = array_values(array_filter((array) ($step['actor_ids'] ?? []), static fn (mixed $id): bool => is_string($id) && (preg_match('/^CH[0-9]{2}$/', $id) === 1 || $id === 'vehicle')));

        if (is_array($step['source_action'] ?? null)) {
            return $ids;
        }

        $people = array_values(array_filter($ids, static fn (string $id): bool => $id !== 'vehicle'));

        return $people === [] ? ['vehicle'] : $people;
    }
}
