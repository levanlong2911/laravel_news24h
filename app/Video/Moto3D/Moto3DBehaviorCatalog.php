<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use RuntimeException;
use Throwable;

/**
 * The behavior library of the 3D execution (moto-3d-behavior-catalog-v1): what each behavior a binding plays takes
 * (roles, parameters), the stages it plays in their order with the share of the step each may take, the shortest and
 * longest step it can be played in, the property keys it writes, what it compiles to and the results it must leave.
 * Released as a file with a version and a hash an execution pins. Read only here; the compiler, the draft and the
 * checks ask this class, never the file. It also gives the one stage allocation of the library (allocate()) and the
 * one expansion of its write templates (writes()), so the compiler and the checks derive them the same way.
 */
final class Moto3DBehaviorCatalog
{
    public const FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.0.0.json';

    public const STUDIO_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.2.0.json';

    public const PREVIOUS_STUDIO_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.1.0.json';

    public const TOOL_STUDIO_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.2.0.json';

    public const KEY_STROKE_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.3.0.json';

    /** Studio 1.9.0: receive_object 2, carry_place 2 and fasten 4 take catalog props at their fitted holds (prop_holds). */
    public const HOLD_FIT_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.4.0.json';

    /** Studio 1.10.0: the refined holds (canonical hold points, receive_object 3, carry_place 3, fasten 5; execution 1.7.0). */
    public const HOLD_POINT_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.5.0.json';

    /** The shots of the film handoff before ride_through 2: 1.0.0 unchanged plus mill_recess, fit_material and ride_through (props 1.1.0). */
    public const PREVIOUS_FILM_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.6.0.json';

    /** The shots of the film handoff: 1.6.0 with ride_through 2, a ride that eases its speed over a range of its action clock (props 1.1.0). */
    public const FILM_FILE = 'resources/ai/moto/3d/Moto3DBehaviorCatalog-1.7.0.json';

    /** @var array<string, array{json: string, document: array<string, mixed>, sha256: string, by_id: array<string, array<string, mixed>>}> libraries a saved revision froze, by the hash it pinned */
    private static array $frozen = [];

    public const FORMAT = 'moto-3d-behavior-catalog-v1';

    /** @var list<string> the stages a behavior may play */
    public const STAGES = ['approach', 'grasp', 'operate', 'finish', 'release', 'hold', 'travel'];

    /** @var list<string> who may play a behavior */
    public const ACTOR_KINDS = ['person', 'vehicle'];

    /** @var list<string> the kinds of reference a role may take */
    public const REF_KINDS = ['vehicle', 'part', 'object', 'tool', 'character', 'point'];

    /** @var list<string> the kinds of a result */
    public const RESULT_KINDS = ['part_at', 'part_attached', 'deformation_reached', 'surface_visible', 'engine_state', 'light_state', 'joint_value', 'actor_pose', 'object_state', 'held_by', 'worn'];

    /** @var list<string> the keys of an entry, in the order of the contract */
    public const ENTRY_KEYS = ['id', 'version', 'title_vi', 'actor_kinds', 'objects', 'parameters', 'stages', 'duration_ms', 'writes', 'blend', 'compiles_to', 'tolerances', 'results', 'conflicts', 'fits'];

    /** @var list<string> the keywords a parameter schema may use */
    public const PARAMETER_KEYWORDS = ['type', 'properties', 'required', 'enum', 'minimum', 'maximum', 'items', 'minItems', 'maxItems', 'additionalProperties', 'default', 'description', 'title', 'unit', '$comment'];

    /** @var list<string> the ids the contract fixes (CONTRACT §9), in its order */
    public const CONTRACT_IDS = ['draw_stroke', 'screen_gesture', 'walk_to', 'observe', 'slide_object', 'receive_object', 'roll_sheet', 'machine_groove', 'bend_tube', 'lift_transfer', 'fasten', 'fit_part', 'wipe_surface', 'sew_stitch', 'plug_connector', 'carry_place', 'press_switch', 'mount_vehicle', 'hold_upright', 'pull_stand', 'don_gear', 'ride_off', 'ride_in_stop', 'deploy_sidestand', 'turn_bars', 'dismount_walk', 'vehicle_hold', 'swing_joint', 'slide_joint', 'sit_down', 'stand_up'];

    /** @var array<string, string> the basis of a limit of the allocation (allocate() limits) and of a planner problem, with its Vietnamese name */
    public const BASES = ['source' => 'số nguồn', 'animation_policy' => 'chính sách hoạt hình', 'engine_limit' => 'giới hạn engine'];

    /** @var string the placeholders a write template may hold, as the execution check expands them */
    private const PLACEHOLDER = '/\{([a-z_]+(?:\.[a-z0-9_]+)?)\}/';

    /** @var array<string, array{json: string, document: array<string, mixed>, sha256: string, by_id: array<string, array<string, mixed>>}> */
    private static array $loaded = [];

    /** @var ?string the directory release files are read under (tests), null for the application */
    private static ?string $root = null;

    /** @return string the file as released, line ends as LF */
    public static function json(?string $sha256 = null): string
    {
        return self::load($sha256)['json'];
    }

    /** @return array<string, mixed> */
    public static function document(?string $sha256 = null): array
    {
        return self::load($sha256)['document'];
    }

    /** @return \stdClass the catalogue as the JS runtime is handed it: the released JSON with its own empty objects kept */
    public static function runtime(?string $sha256 = null): \stdClass
    {
        return json_decode(self::json($sha256), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return string "sha256:" and the hash of the file as released, which an execution pins as pins.behaviors.sha256 */
    public static function sha256(?string $sha256 = null): string
    {
        return self::load($sha256)['sha256'];
    }

    /** @return string the version of the file, which an execution pins as pins.behaviors.version */
    public static function version(?string $sha256 = null): string
    {
        return (string) self::document($sha256)['version'];
    }

    /** @return array{version: string, sha256: string} the pin of the catalogue in an execution (pins.behaviors) */
    public static function pin(?string $sha256 = null): array
    {
        return ['version' => self::version($sha256), 'sha256' => self::sha256($sha256)];
    }

    /** @return list<string> the ids of every behavior, in the order of the file */
    public static function ids(?string $sha256 = null): array
    {
        return array_keys(self::load($sha256)['by_id']);
    }

    /**
     * @return ?array<string, mixed> the entry of a behavior in the pinned release; with no pin, the entry of 1.0.0, else of
     *                               the film release (1.0.0 unchanged plus the behaviors only a film shot plays); null when none has that id
     */
    public static function behavior(string $id, ?string $sha256 = null): ?array
    {
        if ($sha256 === null && ! isset(self::load()['by_id'][$id])) {
            return self::loadFile(self::FILM_FILE)['by_id'][$id] ?? null;
        }

        return self::load($sha256)['by_id'][$id] ?? null;
    }

    /**
     * @return ?array<string, mixed> prop_holds of the pinned catalogue (how each catalog prop is picked up, carried and held,
     *                               with the fit of the drawn hand), null for a release before 1.4.0
     */
    public static function propHolds(?string $sha256 = null): ?array
    {
        $holds = self::document($sha256)['prop_holds'] ?? null;

        return is_array($holds) ? $holds : null;
    }

    /** @return bool whether a pinned hash names a library this process can read (a released file or a frozen snapshot) */
    public static function known(string $sha256): bool
    {
        try {
            self::load($sha256);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Makes the library a saved revision froze readable under the hash the revision pinned, when no released file has that
     * hash (a release rewritten after it was pinned): the revision then recompiles with exactly the library it saved,
     * never with a newer one. A released file of that hash always wins.
     *
     * @param  array<string, mixed>  $document  the behavior library as the revision snapshot holds it
     *
     * @throws RuntimeException when the document is not a behavior library
     */
    public static function remember(string $sha256, array $document): void
    {
        if (self::known($sha256)) {
            return;
        }
        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Thư viện động tác đóng băng trong revision không đúng format '.self::FORMAT.'.');
        }
        $byId = [];
        foreach ((array) ($document['behaviors'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $byId[$entry['id']] ??= $entry;
            }
        }
        self::$frozen[$sha256] = ['json' => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), 'document' => $document, 'sha256' => $sha256, 'by_id' => $byId];
    }

    /** Studio opts into this release; the default remains 1.0.0 for existing execution callers. */
    public static function studioHash(): string
    {
        return self::loadFile(self::STUDIO_FILE)['sha256'];
    }

    /** @return string the pin of the release the shots of the film handoff are planned and compiled with */
    public static function filmSha256(): string
    {
        return self::loadFile(self::FILM_FILE)['sha256'];
    }

    /**
     * @param  mixed  $execution  an execution document
     * @return ?string the behavior release the execution pins when this process can read it, null for 1.0.0 (no pin, or one unknown here)
     */
    public static function pinOf(mixed $execution): ?string
    {
        $sha256 = is_array($execution) ? ($execution['pins']['behaviors']['sha256'] ?? null) : null;

        return is_string($sha256) && self::known($sha256) ? $sha256 : null;
    }

    /**
     * @param  array<string, mixed>  $behavior  an entry of the catalogue
     * @param  array<string, mixed>  $parameters  the parameters of a binding
     * @return array<string, mixed> the parameters with the default of every property the binding leaves out; nothing is written back to the binding
     */
    public static function parameters(array $behavior, array $parameters): array
    {
        foreach ((array) ($behavior['parameters']['properties'] ?? []) as $name => $rule) {
            if (! array_key_exists($name, $parameters) && is_array($rule) && array_key_exists('default', $rule)) {
                $parameters[$name] = $rule['default'];
            }
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  array{actor: string, objects: array<string, string>}  $binding
     * @return list<string> the property keys the binding writes: every write template with {actor} and {objects.<role>} replaced, a template that names a role the binding does not give left out, each key once, sorted
     */
    public static function writes(array $behavior, array $binding): array
    {
        $keys = [];

        foreach ((array) ($behavior['writes'] ?? []) as $template) {
            $key = self::expand((string) $template, $binding);

            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        $keys = array_keys($keys);
        sort($keys);

        return $keys;
    }

    /**
     * @param  array{actor: string, objects: array<string, string>}  $binding
     * @return ?string a template with {actor} and {objects.<role>} replaced, {objects.<role>#id} by the id of the reference without its kind; null when it names a role the binding does not give or another placeholder
     */
    public static function expand(string $template, array $binding): ?string
    {
        $missing = false;
        $text = preg_replace_callback('/\{([a-z_]+(?:\.[a-z0-9_]+)?)(#id)?\}/', static function (array $m) use ($binding, &$missing): string {
            $value = match (true) {
                $m[1] === 'actor' => $binding['actor'],
                str_starts_with($m[1], 'objects.') => $binding['objects'][substr($m[1], 8)] ?? null,
                default => null,
            };

            if (! is_string($value)) {
                $missing = true;

                return '';
            }

            return ($m[2] ?? '') === '#id' ? (string) preg_replace('/^[a-z]+:/', '', $value) : $value;
        }, $template);

        return $missing || ! is_string($text) ? null : $text;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  array{objects: array<string, string>, parameters: array<string, mixed>}  $binding  parameters with their defaults (parameters())
     * @return list<array<string, mixed>> the result templates the binding must leave: every template of results, then each of results_when whose condition the binding meets (every role it names given, every parameter it names at one of its values)
     */
    public static function results(array $behavior, array $binding): array
    {
        $active = array_values(array_filter((array) ($behavior['results'] ?? []), 'is_array'));

        foreach ((array) ($behavior['results_when'] ?? []) as $template) {
            if (! is_array($template)) {
                continue;
            }

            $when = (array) ($template['when'] ?? []);
            $meets = true;

            foreach ((array) ($when['roles'] ?? []) as $role) {
                $meets = $meets && is_string($binding['objects'][$role] ?? null);
            }

            foreach ((array) ($when['parameters'] ?? []) as $name => $values) {
                $meets = $meets && in_array($binding['parameters'][$name] ?? null, (array) $values, true);
            }

            if ($meets) {
                $active[] = $template;
            }
        }

        return $active;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  array{objects: array<string, string>, parameters: array<string, mixed>}  $binding  parameters with their defaults
     * @param  ?float  $workHeight  how high above the floor the work point of the binding is, in metres; null when it has none
     * @return string the plan action kind the binding compiles to: the default of compiles_to.action, the kind of a work point lower than low.below_m (low), the kind of a role the binding gives (by_role), the kind of a parameter value (by_parameter)
     */
    public static function actionKind(array $behavior, array $binding, ?float $workHeight = null): string
    {
        $rule = (array) ($behavior['compiles_to']['action'] ?? []);
        $kind = (string) ($rule['default'] ?? 'stand');

        if ($workHeight !== null && is_array($rule['low'] ?? null) && $workHeight < (float) $rule['low']['below_m']) {
            $kind = (string) $rule['low']['kind'];
        }

        foreach ((array) ($rule['by_role'] ?? []) as $role => $value) {
            if (is_string($binding['objects'][$role] ?? null)) {
                $kind = (string) $value;
            }
        }

        foreach ((array) ($rule['by_parameter'] ?? []) as $name => $values) {
            $given = $binding['parameters'][$name] ?? null;

            if (is_string($given) && isset($values[$given])) {
                $kind = (string) $values[$given];
            }
        }

        return $kind;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @return ?array{roles: list<string>, skip: list<string>, stage_min_ms: array<string, int>, unheld_min_ms: int, unheld_stage_min_ms: array<string, int>} the held rule of a behavior: the roles whose objects may already be in a hand of the actor when the step starts, the stages that then have nothing to do, the physical minimum of each stage still played, the shortest step when the binding has to reach and grasp them, and (optional) the physical minimum of each stage when it has to (the stage that reaches and grasps a tool included; empty: the plain shares); null when the behavior has none
     */
    public static function held(array $behavior): ?array
    {
        $rule = $behavior['held'] ?? null;

        if (! is_array($rule)) {
            return null;
        }

        return [
            'roles' => array_values(array_map('strval', (array) ($rule['roles'] ?? []))),
            'skip' => array_values(array_map('strval', (array) ($rule['skip'] ?? []))),
            'stage_min_ms' => array_map('intval', (array) ($rule['stage_min_ms'] ?? [])),
            'unheld_min_ms' => (int) ($rule['unheld_min_ms'] ?? ($behavior['duration_ms']['min'] ?? 0)),
            'unheld_stage_min_ms' => array_map('intval', (array) ($rule['unheld_stage_min_ms'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @return int the version of the animation policy of a behavior (its policy_version, 1 when it has none): raised whenever a limit of its timing changes (duration_ms, stages, held minimums, speed defaults), with its pass and fail tests; an execution pins it with the catalogue sha
     */
    public static function policyVersion(array $behavior): int
    {
        return is_int($behavior['policy_version'] ?? null) ? $behavior['policy_version'] : 1;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  float  $default  the gap the layout solver keeps between two people when the behavior gives none
     * @return float the least distance between the roots of a person working this behavior and another person standing at the same time (person_gap_m.value of the behavior, its animation policy with its basis), else $default
     */
    public static function personGap(array $behavior, float $default): float
    {
        return is_numeric($behavior['person_gap_m']['value'] ?? null) ? (float) $behavior['person_gap_m']['value'] : $default;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  bool  $held  whether every object of the held roles the binding gives is in a hand of its actor when the step starts
     * @return int the shortest step the binding can be played in: duration_ms.min for a binding that holds its objects or a behavior with no held rule, held.unheld_min_ms for one that has to reach and grasp them first
     */
    public static function minimum(array $behavior, bool $held): int
    {
        $rule = self::held($behavior);

        return $rule === null || $held ? (int) ($behavior['duration_ms']['min'] ?? 0) : $rule['unheld_min_ms'];
    }

    /**
     * The one stage allocation of the library. Each stage takes share_min / sum(share_min) of the step. When results
     * show from the end of a stage that is not the last, the stages after it must hold readMs; if they do not, time
     * moves to them (in order, each up to share_max) from that stage and then from the stages before it (latest first,
     * each down to share_min). Boundaries are rounded to whole milliseconds; the step itself never moves.
     * A binding that already holds the objects of its behavior's held rule is allocated by heldAllocation() instead; so is
     * one that does not hold them when the rule gives unheld_stage_min_ms (nothing skipped, those minimums);
     * when that cannot fit the step, the shares above are used and the caller reports the step too short.
     * A demand (the milliseconds the motion of a stage needs: the length of its real path at the speed limit of the
     * behavior) that the allocation above leaves a stage short of re-sizes the stages: every stage keeps at least its
     * share_min, its stage minimum and its demand, the read time stays after the read stage, the rest is shared as
     * above (heldAllocation() with the demands); when the step cannot hold that, the allocation above stays and the
     * caller reports the motion too fast. Demands an allocation already meets change nothing. Every limit used is
     * labelled with its basis.
     *
     * @param  array<string, mixed>  $behavior
     * @param  ?string  $readStage  the latest stage results show from the end of; null when none
     * @param  float  $readMs  how long a result must be seen: tolerances result.min_frames frames
     * @param  bool  $held  whether the binding already holds the objects of the held rule when the step starts
     * @param  array<string, int>  $demand  by stage, the milliseconds its motion needs at the speed limit (empty: none)
     * @return array{segments: list<array{stage: string, start_ms: int, end_ms: int}>, short_ms: float, held: bool, fitted: bool, demand: array<string, int>, demand_met: bool, limits: list<array{name: string, value: mixed, basis: string}>} the stages over the step, how many milliseconds of reading time the shares could not give (0 when they could), whether the held allocation gave them, whether the stage minimums of the held rule (held or unheld) were met, the demands asked, whether every one of them is met, and each limit with its basis (self::BASES)
     */
    public static function allocate(array $behavior, int $startMs, int $endMs, ?string $readStage, float $readMs, bool $held = false, array $demand = []): array
    {
        $stages = array_values(array_filter((array) ($behavior['stages'] ?? []), 'is_array'));
        $plain = self::plainAllocation($behavior, $stages, $startMs, $endMs, $readStage, $readMs, $held);
        $demand = array_filter(array_map('intval', $demand), static fn (int $ms): bool => $ms > 0);
        $short = static fn (array $segments): bool => array_filter($segments, static fn (array $segment): bool => ($demand[$segment['stage']] ?? 0) > $segment['end_ms'] - $segment['start_ms']) !== [];
        $result = $plain;
        $met = ! $short($plain['segments']);

        if (! $met) {
            $durations = self::heldAllocation($behavior, $stages, $endMs - $startMs, $readStage, $readMs, $held, $demand);

            if ($durations !== null) {
                $result = ['segments' => self::segments($stages, $startMs, $endMs, $durations), 'short_ms' => 0.0, 'held' => $held, 'fitted' => true];
                $met = true;
            }
        }

        return $result + ['demand' => $demand, 'demand_met' => $met, 'limits' => self::limits($stages, $endMs - $startMs, $readMs, $held ? self::held($behavior) : null, $demand)];
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     * @param  ?array<string, mixed>  $rule  the held rule of a binding that holds its objects, null otherwise
     * @param  array<string, int>  $demand
     * @return list<array{name: string, value: mixed, basis: string}> the limits of an allocation: the step (a source number), the shares and stage minimums of the library and the reading time of the tolerances (animation policy), the demand of each stage (its path at the speed limit of the library: animation policy)
     */
    private static function limits(array $stages, int $span, float $readMs, ?array $rule, array $demand): array
    {
        $limits = [['name' => 'step_ms', 'value' => $span, 'basis' => 'source'], ['name' => 'read_ms', 'value' => round($readMs, 3), 'basis' => 'animation_policy']];

        foreach ($stages as $stage) {
            $limits[] = ['name' => 'share.'.$stage['stage'], 'value' => [(float) $stage['share_min'], (float) $stage['share_max']], 'basis' => 'animation_policy'];
        }

        foreach ((array) ($rule['stage_min_ms'] ?? []) as $stage => $ms) {
            $limits[] = ['name' => 'stage_min_ms.'.$stage, 'value' => (int) $ms, 'basis' => 'animation_policy'];
        }

        foreach ($demand as $stage => $ms) {
            $limits[] = ['name' => 'demand_ms.'.$stage, 'value' => $ms, 'basis' => 'animation_policy'];
        }

        return $limits;
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     * @param  list<int>  $durations
     * @return list<array{stage: string, start_ms: int, end_ms: int}> the stages laid end to end from the start of the step, the last one ending with it
     */
    private static function segments(array $stages, int $startMs, int $endMs, array $durations): array
    {
        $segments = [];
        $from = $startMs;

        foreach ($stages as $i => $stage) {
            $to = $i === count($stages) - 1 ? $endMs : $from + $durations[$i];
            $segments[] = ['stage' => (string) $stage['stage'], 'start_ms' => $from, 'end_ms' => $to];
            $from = $to;
        }

        return $segments;
    }

    /**
     * The allocation without demands: heldAllocation() when it fits, else the shares (allocate()).
     *
     * @param  list<array<string, mixed>>  $stages
     * @return array{segments: list<array{stage: string, start_ms: int, end_ms: int}>, short_ms: float, held: bool, fitted: bool}
     */
    private static function plainAllocation(array $behavior, array $stages, int $startMs, int $endMs, ?string $readStage, float $readMs, bool $held): array
    {
        $durations = self::heldAllocation($behavior, $stages, $endMs - $startMs, $readStage, $readMs, $held);

        if ($durations !== null) {
            return ['segments' => self::segments($stages, $startMs, $endMs, $durations), 'short_ms' => 0.0, 'held' => $held, 'fitted' => true];
        }

        $span = (float) max(0, $endMs - $startMs);
        $sum = array_sum(array_map(static fn (array $stage): float => (float) $stage['share_min'], $stages));
        $durations = [];

        foreach ($stages as $i => $stage) {
            $durations[$i] = $sum > 0 ? $span * (float) $stage['share_min'] / $sum : $span / max(1, count($stages));
        }

        $read = $readStage === null ? false : array_search($readStage, array_column($stages, 'stage'), true);
        $short = 0.0;

        if ($read !== false && $read < count($stages) - 1) {
            $after = 0.0;

            for ($i = $read + 1; $i < count($stages); $i++) {
                $after += $durations[$i];
            }

            $need = $readMs - $after;

            if ($need > 0) {
                $room = 0.0;
                $spare = 0.0;

                for ($i = $read + 1; $i < count($stages); $i++) {
                    $room += max(0.0, (float) $stages[$i]['share_max'] * $span - $durations[$i]);
                }

                for ($i = 0; $i <= $read; $i++) {
                    $spare += max(0.0, $durations[$i] - (float) $stages[$i]['share_min'] * $span);
                }

                $take = min($need, $room, $spare);
                $short = max(0.0, round($need - $take, 6));
                $left = $take;

                for ($i = $read; $i >= 0 && $left > 0; $i--) {
                    $give = min($left, max(0.0, $durations[$i] - (float) $stages[$i]['share_min'] * $span));
                    $durations[$i] -= $give;
                    $left -= $give;
                }

                $left = $take;

                for ($i = $read + 1; $i < count($stages) && $left > 0; $i++) {
                    $get = min($left, max(0.0, (float) $stages[$i]['share_max'] * $span - $durations[$i]));
                    $durations[$i] += $get;
                    $left -= $get;
                }
            }
        }

        $segments = [];
        $cumulative = 0.0;
        $from = $startMs;

        foreach ($stages as $i => $stage) {
            $cumulative += $durations[$i];
            $to = $i === count($stages) - 1 ? $endMs : $startMs + (int) round($cumulative);
            $segments[] = ['stage' => (string) $stage['stage'], 'start_ms' => $from, 'end_ms' => $to];
            $from = $to;
        }

        return ['segments' => $segments, 'short_ms' => $short, 'held' => false, 'fitted' => false];
    }

    /**
     * The allocation of a binding that already holds the objects of the held rule, in whole milliseconds. A skipped
     * stage takes its share_min of the step (the contract plays every stage) and nothing of its own happens in it: its
     * time goes to the motion of the next stage, which starts with the step. Every stage still played takes at least
     * its share_min and its stage_min_ms less the skipped time just before it; the stages after the read stage hold
     * readMs between them. What is left is shared by the played stages in proportion to share_min, each up to
     * share_max (then by the skipped ones). Null when the step cannot hold all of that. A binding that does not hold them
     * is allocated the same way with nothing skipped and the unheld_stage_min_ms of the rule (null when the rule has none).
     * A demand (allocate()) is one more floor of its stage, for every behavior: with demands a behavior without a held
     * rule, or one whose binding does not hold its objects and whose rule gives no unheld minimums, is allocated the
     * same way with nothing skipped and no stage minimum.
     *
     * @param  array<string, mixed>  $behavior
     * @param  list<array<string, mixed>>  $stages
     * @param  bool  $held  whether the binding holds the objects of the rule when the step starts
     * @param  array<string, int>  $demand  by stage, the milliseconds its motion needs (empty: none)
     * @return ?list<int> the duration of each stage, in order; null when the step is too short for the held allocation
     */
    private static function heldAllocation(array $behavior, array $stages, int $span, ?string $readStage, float $readMs, bool $held = true, array $demand = []): ?array
    {
        $rule = self::held($behavior);

        if ($span <= 0 || $stages === []) {
            return null;
        }

        if ($demand === [] && ($rule === null || (! $held && $rule['unheld_stage_min_ms'] === []))) {
            return null;
        }

        $rule = match (true) {
            $rule === null => ['skip' => [], 'stage_min_ms' => []],
            $held => $rule,
            default => ['skip' => [], 'stage_min_ms' => $rule['unheld_stage_min_ms']] + $rule,
        };
        $low = [];
        $high = [];
        $need = [];
        $played = [];
        $skipped = [];
        $carried = 0;

        foreach ($stages as $i => $stage) {
            $low[$i] = (int) ceil((float) $stage['share_min'] * $span - 1e-9);
            $high[$i] = (int) floor((float) $stage['share_max'] * $span + 1e-9);

            if (in_array($stage['stage'], $rule['skip'], true)) {
                $need[$i] = $low[$i];
                $carried += $low[$i];
                $skipped[] = $i;

                continue;
            }

            $need[$i] = max($low[$i], ($rule['stage_min_ms'][$stage['stage']] ?? 0) - $carried, (int) ($demand[$stage['stage']] ?? 0));
            $carried = 0;
            $played[] = $i;
        }

        $read = $readStage === null ? false : array_search($readStage, array_column($stages, 'stage'), true);

        if ($read !== false && $read < count($stages) - 1) {
            $missing = (int) ceil($readMs - 1e-9);

            for ($i = $read + 1; $i < count($stages); $i++) {
                $missing -= $need[$i];
            }

            for ($i = $read + 1; $i < count($stages) && $missing > 0; $i++) {
                $add = min($missing, max(0, $high[$i] - $need[$i]));
                $need[$i] += $add;
                $missing -= $add;
            }

            if ($missing > 0) {
                return null;
            }
        }

        foreach ($need as $i => $ms) {
            if ($ms > $high[$i]) {
                return null;
            }
        }

        $left = $span - array_sum($need);

        if ($left < 0) {
            return null;
        }

        foreach ([$played, $skipped] as $group) {
            while ($left > 0) {
                $open = array_values(array_filter($group, static fn (int $i): bool => $need[$i] < $high[$i]));

                if ($open === []) {
                    break;
                }

                $weight = array_sum(array_map(static fn (int $i): float => (float) $stages[$i]['share_min'], $open));
                $given = 0;
                $parts = [];

                foreach ($open as $i) {
                    $parts[$i] = $left * (float) $stages[$i]['share_min'] / $weight;
                    $add = min((int) floor($parts[$i]), $high[$i] - $need[$i]);
                    $need[$i] += $add;
                    $given += $add;
                }

                if ($given === 0) {
                    uasort($parts, static fn (float $a, float $b): int => ($b - floor($b)) <=> ($a - floor($a)));

                    foreach (array_keys($parts) as $i) {
                        if ($given < $left && $need[$i] < $high[$i]) {
                            $need[$i]++;
                            $given++;
                        }
                    }
                }

                $left -= $given;
            }
        }

        return $left === 0 ? array_values($need) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $results  the active result templates of a binding (results())
     * @param  array<string, mixed>  $behavior
     * @return ?string the stage whose end the latest result shows from: <stage>.end names that stage, <stage>.start the one before it; null when every result shows from the start of the step
     */
    public static function readStage(array $results, array $behavior): ?string
    {
        $order = array_column(array_values(array_filter((array) ($behavior['stages'] ?? []), 'is_array')), 'stage');
        $latest = -1;

        foreach ($results as $template) {
            [$stage, $edge] = array_pad(explode('.', (string) ($template['from'] ?? ''), 2), 2, 'end');
            $at = array_search($stage, $order, true);

            if ($at === false) {
                continue;
            }

            $latest = max($latest, $edge === 'start' ? $at - 1 : $at);
        }

        return $latest < 0 ? null : $order[$latest];
    }

    /**
     * @param  ?array<string, mixed>  $document  another catalogue of the same format, the released file when null
     * @return list<array{code: string, path: string, message: string}> what the catalogue does not hold together: its header, an entry without a key of the contract or with one of the wrong shape, a stage outside the list or twice, shares that cannot cover the step (sum of share_min above 1, sum of share_max below 1, a nominal share outside its range), a duration range that runs backwards, a parameter schema with a keyword outside the subset or a default its own schema refuses, a write template outside the property-key grammar, a result of an unknown kind or from an unknown stage, a held rule that does not hold together, a prop or tolerance key the libraries do not have, an id of the contract missing
     */
    public static function problems(?array $document = null): array
    {
        $document ??= self::document();
        $problems = [];
        $add = static function (string $code, string $path, string $message) use (&$problems): void {
            $problems[] = Moto3DStructure::problem($code, $path, $message);
        };

        if (($document['format'] ?? null) !== self::FORMAT) {
            $add('catalog.format', '/format', 'Thư viện động tác phải có format '.self::FORMAT.'.');
        }

        if (! is_string($document['version'] ?? null) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $document['version']) !== 1) {
            $add('catalog.version', '/version', 'Thư viện động tác phải có version dạng x.y.z.');
        }

        $seen = [];
        $props = Moto3DPropCatalog::ids(in_array($document['version'] ?? null, [self::loadFile(self::PREVIOUS_FILM_FILE)['document']['version'], self::loadFile(self::FILM_FILE)['document']['version']], true) ? Moto3DPropCatalog::filmSha256() : null);
        $tolerances = Moto3DTolerances::keys();

        foreach ((array) ($document['behaviors'] ?? []) as $index => $entry) {
            $at = "/behaviors/{$index}";

            if (! is_array($entry)) {
                $add('catalog.entry', $at, 'Mỗi động tác phải là một object.');

                continue;
            }

            foreach (self::ENTRY_KEYS as $key) {
                if (! array_key_exists($key, $entry)) {
                    $add('catalog.entry', "{$at}/{$key}", "Động tác thiếu khoá {$key}.");
                }
            }

            $id = (string) ($entry['id'] ?? '');

            if (preg_match('/^[a-z][a-z0-9_]*$/', $id) !== 1 || isset($seen[$id])) {
                $add('catalog.id', "{$at}/id", "Id động tác {$id} sai dạng hoặc trùng.");
            }

            $seen[$id] = true;

            if (! is_int($entry['version'] ?? null) || $entry['version'] < 1) {
                $add('catalog.entry', "{$at}/version", 'version của động tác là số nguyên từ 1.');
            }

            if (array_key_exists('policy_version', $entry) && (! is_int($entry['policy_version']) || $entry['policy_version'] < 1)) {
                $add('catalog.entry', "{$at}/policy_version", 'policy_version của động tác là số nguyên từ 1.');
            }

            if (array_key_exists('person_gap_m', $entry) && (! is_numeric($entry['person_gap_m']['value'] ?? null) || (float) $entry['person_gap_m']['value'] < 0.3 || (float) $entry['person_gap_m']['value'] > 1.0 || trim((string) ($entry['person_gap_m']['basis'] ?? '')) === '' || self::policyVersion($entry) < 2)) {
                $add('catalog.entry', "{$at}/person_gap_m", 'person_gap_m của động tác cần value 0,3–1,0 m và basis, và nâng policy_version.');
            }

            if (array_diff((array) ($entry['actor_kinds'] ?? []), self::ACTOR_KINDS) !== [] || (array) ($entry['actor_kinds'] ?? []) === []) {
                $add('catalog.entry', "{$at}/actor_kinds", 'actor_kinds chỉ gồm person, vehicle.');
            }

            foreach ((array) ($entry['objects'] ?? []) as $role => $rule) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $role) !== 1 || ! is_array($rule) || ! is_bool($rule['required'] ?? null) || (array) ($rule['kinds'] ?? []) === [] || array_diff((array) $rule['kinds'], self::REF_KINDS) !== []) {
                    $add('catalog.role', "{$at}/objects/{$role}", "Vai {$role} cần kinds trong ".implode(', ', self::REF_KINDS).' và required true/false.');

                    continue;
                }

                foreach ((array) ($rule['prop_ids'] ?? []) as $prop) {
                    if (! in_array($prop, $props, true)) {
                        $add('catalog.prop_unknown', "{$at}/objects/{$role}/prop_ids", "Thư viện đạo cụ không có {$prop}.");
                    }
                }
            }

            $problems = [...$problems, ...self::schemaProblems($entry['parameters'] ?? null, "{$at}/parameters", true)];
            $problems = [...$problems, ...self::stageProblems((array) ($entry['stages'] ?? []), "{$at}/stages")];
            $min = $entry['duration_ms']['min'] ?? null;
            $max = $entry['duration_ms']['max'] ?? null;

            if (! is_int($min) || ! is_int($max) || $min < 1 || $max < $min) {
                $add('catalog.duration', "{$at}/duration_ms", 'duration_ms cần min, max là số nguyên ms, 1 ≤ min ≤ max.');
            }

            foreach ((array) ($entry['writes'] ?? []) as $k => $template) {
                $probe = preg_replace(self::PLACEHOLDER, 'X', (string) $template);

                if (preg_match_all(self::PLACEHOLDER, (string) $template, $m) > 0 && array_diff($m[1], ['actor', ...array_map(static fn (string $role): string => 'objects.'.$role, array_map('strval', array_keys((array) ($entry['objects'] ?? []))))]) !== []) {
                    $add('catalog.write_template', "{$at}/writes/{$k}", "Mẫu ghi {$template} chỉ được dùng {actor} và {objects.<vai>} của động tác.");
                } elseif (! is_string($probe) || str_contains($probe, '{')) {
                    $add('catalog.write_template', "{$at}/writes/{$k}", "Mẫu ghi {$template} có chỗ giữ chỗ không hỗ trợ.");
                }
            }

            $order = array_column(array_filter((array) ($entry['stages'] ?? []), 'is_array'), 'stage');

            foreach (['results', 'results_when'] as $list) {
                foreach ((array) ($entry[$list] ?? []) as $k => $template) {
                    [$stage, $edge] = array_pad(explode('.', (string) ($template['from'] ?? ''), 2), 2, '');

                    if (! in_array($template['kind'] ?? null, self::RESULT_KINDS, true) || ! in_array($stage, $order, true) || ! in_array($edge, ['start', 'end'], true) || ! in_array($template['check'] ?? null, ['state', 'state+render'], true)) {
                        $add('catalog.result', "{$at}/{$list}/{$k}", 'Kết quả cần kind hợp lệ, from <chặng>.start|end của động tác và check state|state+render.');
                    }

                    if ($list === 'results_when' && (array) ($template['when'] ?? []) === []) {
                        $add('catalog.result', "{$at}/{$list}/{$k}/when", 'Kết quả có điều kiện phải có when.');
                    }
                }
            }

            if (array_key_exists('held', $entry)) {
                $problems = [...$problems, ...self::heldProblems($entry, "{$at}/held")];
            }

            foreach ((array) ($entry['tolerances'] ?? []) as $k => $key) {
                if (! in_array($key, $tolerances, true)) {
                    $add('catalog.tolerance_unknown', "{$at}/tolerances/{$k}", "Bộ dung sai không có mục {$key}.");
                }
            }

            foreach ((array) ($entry['conflicts'] ?? []) as $k => $code) {
                if (! str_starts_with((string) $code, 'execution.')) {
                    $add('catalog.entry', "{$at}/conflicts/{$k}", "Mã xung đột {$code} phải có tiền tố execution.");
                }
            }

            foreach (['operations', 'part_kinds', 'start_status', 'end_status'] as $key) {
                if (! array_key_exists($key, (array) ($entry['fits'] ?? [])) || ! ($entry['fits'][$key] === null || is_array($entry['fits'][$key]))) {
                    $add('catalog.entry', "{$at}/fits/{$key}", "fits.{$key} là danh sách hoặc null.");
                }
            }
        }

        foreach (array_diff(self::CONTRACT_IDS, array_keys($seen)) as $id) {
            $add('catalog.id', '/behaviors', "Thiếu động tác {$id} của hợp đồng.");
        }

        return $problems;
    }

    /**
     * @param  mixed  $schema  a parameter schema or a schema inside it
     * @return list<array{code: string, path: string, message: string}> a keyword outside the subset, a default its own schema refuses
     */
    private static function schemaProblems(mixed $schema, string $path, bool $root): array
    {
        if (! is_array($schema)) {
            return [Moto3DStructure::problem('catalog.parameters', $path, 'Schema tham số phải là một object.')];
        }

        $problems = [];
        $unknown = array_diff(array_keys($schema), self::PARAMETER_KEYWORDS);

        if ($unknown !== []) {
            $problems[] = Moto3DStructure::problem('catalog.parameters', $path, 'Schema tham số dùng từ khoá ngoài tập hỗ trợ: '.implode(', ', $unknown).'.');
        }

        if ($root && (($schema['type'] ?? null) !== 'object' || ($schema['additionalProperties'] ?? null) !== false)) {
            $problems[] = Moto3DStructure::problem('catalog.parameters', $path, 'Schema tham số gốc phải là type object với additionalProperties false.');
        }

        foreach ((array) ($schema['properties'] ?? []) as $name => $rule) {
            $problems = [...$problems, ...self::schemaProblems($rule, "{$path}/properties/{$name}", false)];

            if (is_array($rule) && array_key_exists('default', $rule) && Moto3DExecutionCheck::parameterErrors($rule['default'], array_diff_key($rule, ['default' => true]), "{$path}/properties/{$name}/default") !== []) {
                $problems[] = Moto3DStructure::problem('catalog.parameters', "{$path}/properties/{$name}/default", "Giá trị mặc định của {$name} không qua chính schema của nó.");
            }
        }

        if (is_array($schema['items'] ?? null)) {
            $problems = [...$problems, ...self::schemaProblems($schema['items'], "{$path}/items", false)];
        }

        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (! array_key_exists((string) $name, (array) ($schema['properties'] ?? []))) {
                $problems[] = Moto3DStructure::problem('catalog.parameters', "{$path}/required", "Tham số bắt buộc {$name} không có trong properties.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return list<array{code: string, path: string, message: string}> a held rule whose roles are not roles of the entry, whose skipped stages are not its stages, whose stage minimums name a stage it does not play or are not whole milliseconds, whose unheld stage minimums name a stage it does not have or are not whole milliseconds, or whose unheld minimum is below duration_ms.min
     */
    private static function heldProblems(array $entry, string $path): array
    {
        $rule = $entry['held'];
        $problems = [];
        $order = array_column(array_filter((array) ($entry['stages'] ?? []), 'is_array'), 'stage');

        if (! is_array($rule) || array_diff(array_keys($rule), ['roles', 'skip', 'stage_min_ms', 'unheld_min_ms', 'unheld_stage_min_ms']) !== []) {
            return [Moto3DStructure::problem('catalog.held', $path, 'held chỉ có roles, skip, stage_min_ms, unheld_min_ms, unheld_stage_min_ms.')];
        }

        foreach ((array) ($rule['unheld_stage_min_ms'] ?? []) as $stage => $ms) {
            if (! in_array($stage, $order, true) || ! is_int($ms) || $ms < 0) {
                $problems[] = Moto3DStructure::problem('catalog.held', "{$path}/unheld_stage_min_ms/{$stage}", "held.unheld_stage_min_ms.{$stage} phải là số ms nguyên của một chặng của động tác.");
            }
        }

        $roles = (array) ($rule['roles'] ?? []);
        $skip = (array) ($rule['skip'] ?? []);

        if ($roles === [] || array_diff($roles, array_map('strval', array_keys((array) ($entry['objects'] ?? [])))) !== []) {
            $problems[] = Moto3DStructure::problem('catalog.held', "{$path}/roles", 'held.roles phải là vai của động tác.');
        }

        if ($skip === [] || array_diff($skip, $order) !== [] || in_array(end($order), $skip, true)) {
            $problems[] = Moto3DStructure::problem('catalog.held', "{$path}/skip", 'held.skip phải là chặng của động tác, không gồm chặng cuối.');
        }

        foreach ((array) ($rule['stage_min_ms'] ?? []) as $stage => $ms) {
            if (! in_array($stage, $order, true) || in_array($stage, $skip, true) || ! is_int($ms) || $ms < 0) {
                $problems[] = Moto3DStructure::problem('catalog.held', "{$path}/stage_min_ms/{$stage}", "held.stage_min_ms.{$stage} phải là số ms nguyên của một chặng vẫn diễn.");
            }
        }

        if (! is_int($rule['unheld_min_ms'] ?? null) || $rule['unheld_min_ms'] < (int) ($entry['duration_ms']['min'] ?? 0)) {
            $problems[] = Moto3DStructure::problem('catalog.held', "{$path}/unheld_min_ms", 'held.unheld_min_ms là số ms nguyên, không nhỏ hơn duration_ms.min.');
        }

        return $problems;
    }

    /**
     * @param  list<mixed>  $stages
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function stageProblems(array $stages, string $path): array
    {
        $problems = [];
        $names = [];
        $sumMin = 0.0;
        $sumMax = 0.0;

        foreach ($stages as $i => $stage) {
            $min = $stage['share_min'] ?? null;
            $max = $stage['share_max'] ?? null;

            if (! is_array($stage) || ! in_array($stage['stage'] ?? null, self::STAGES, true) || in_array($stage['stage'], $names, true)
                || ! Moto3DCoordinates::finite($min) || ! Moto3DCoordinates::finite($max) || $min <= 0 || $max < $min || $max > 1) {
                $problems[] = Moto3DStructure::problem('catalog.stages', "{$path}/{$i}", 'Chặng cần tên trong '.implode(', ', self::STAGES).' (mỗi chặng một lần) và 0 < share_min ≤ share_max ≤ 1.');

                continue;
            }

            $names[] = $stage['stage'];
            $sumMin += (float) $min;
            $sumMax += (float) $max;
        }

        if ($stages === []) {
            return [Moto3DStructure::problem('catalog.stages', $path, 'Động tác cần ít nhất một chặng.')];
        }

        if ($problems !== []) {
            return $problems;
        }

        if ($sumMin > 1 + 1e-9 || $sumMax < 1 - 1e-9) {
            $problems[] = Moto3DStructure::problem('catalog.stages', $path, 'Tổng share_min không được quá 1 và tổng share_max không được dưới 1.');
        }

        foreach ($stages as $i => $stage) {
            if ((float) $stage['share_min'] / $sumMin > (float) $stage['share_max'] + 1e-9) {
                $problems[] = Moto3DStructure::problem('catalog.stages', "{$path}/{$i}", "Tỉ lệ danh định của chặng {$stage['stage']} vượt share_max.");
            }
        }

        return $problems;
    }

    /**
     * @return array{json: string, document: array<string, mixed>, sha256: string, by_id: array<string, array<string, mixed>>}
     *
     * @throws RuntimeException when the file cannot be read or is not of its format
     */
    private static function load(?string $sha256 = null): array
    {
        if ($sha256 === null) {
            return self::loadFile(self::FILE);
        }
        // A release file that is missing or unreadable does not stop the lookup: the other releases, then the library a
        // revision froze under this hash, are still tried; only when none of them has the hash is the pin refused.
        $unreadable = [];
        foreach (array_unique([self::FILE, self::PREVIOUS_STUDIO_FILE, self::TOOL_STUDIO_FILE, self::STUDIO_FILE, self::KEY_STROKE_FILE, self::HOLD_FIT_FILE, self::HOLD_POINT_FILE, self::PREVIOUS_FILM_FILE, self::FILM_FILE]) as $file) {
            try {
                $released = self::loadFile($file);
            } catch (Throwable) {
                $unreadable[] = basename($file);

                continue;
            }
            if (hash_equals($released['sha256'], $sha256)) {
                return $released;
            }
        }

        if (isset(self::$frozen[$sha256])) {
            return self::$frozen[$sha256];
        }

        throw new RuntimeException('Unknown pinned 3D behavior library: '.$sha256
            .($unreadable === [] ? '' : ' (no frozen copy of it, and these release files could not be read: '.implode(', ', $unreadable).')'));
    }

    /**
     * Points the store at another directory of release files (tests), or back at the application when null; drops what
     * was read, and the frozen libraries too when asked.
     */
    public static function useRoot(?string $root, bool $forgetFrozen = false): void
    {
        self::$root = $root === null ? null : rtrim($root, '/\\');
        self::$loaded = [];
        if ($forgetFrozen) {
            self::$frozen = [];
        }
    }

    private static function loadFile(string $file): array
    {
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }

        $path = self::$root === null ? base_path($file) : self::$root.DIRECTORY_SEPARATOR.$file;
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Thư viện động tác 3D ('.$file.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Thư viện động tác 3D ('.$file.') không đúng format '.self::FORMAT.'.');
        }

        $byId = [];

        foreach ((array) ($document['behaviors'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $byId[$entry['id']] ??= $entry;
            }
        }

        return self::$loaded[$file] = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json), 'by_id' => $byId];
    }
}
