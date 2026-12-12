<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The behavior compiler (moto-3d-behavior-compiler-v3): turns the bindings of an execution into core motion of the plan
 * (tracks, contacts, attachments, action kinds and objects, vehicle lean keys) and into the generic items of the
 * execution (segments, writes, hand actions, surface events, deformations, mechanisms, constraints, expected results),
 * from the behavior library, the props, the interaction points, the 3D model and the set of the plan. Pure and
 * deterministic: the same plan, execution and model give the same output, and compiling an output again gives it back
 * (generated items are recognised by being exactly what the execution generates and are replaced wholesale). Step
 * times never move and nobody is sped up: a step too short for its behavior, a move faster than the behavior allows,
 * a result the exported frames cannot show, a key no exported frame shows, two writers of one property and a behavior
 * the library does not hold are problems with their numbers. Hand targets are wrist targets and a held tool hangs on
 * the wrist frame turned by the body heading (the runtime convention), so a tool tip lands where the compiler aims it.
 * A binding whose objects are already in its actor's hands when the step starts plays the held allocation of its
 * behavior (no reach, no grasp) and its own minimum; wrist targets out of reach of the working pose of a standing
 * person (the rig's shoulder and arm) turn a lean into a crouch, or are a problem with their numbers.
 * Layout-only option (context.layout_only: the bindings a plan of camera and layout only does not perform): such a
 * binding is played for its end state and its problems, then shown STATIC — nothing it moves moves inside its step: its
 * people, parts, props, hands, joints, mechanisms and marks hold where they were when the step starts; at the step end
 * (the last exported frame at the latest) only what its own results state takes the end placement the binding reaches
 * (the subject of part_at, part_attached, joint_value, object_state, deformation_reached, light_state, engine_state, the
 * item of worn, the mark of surface_visible, and the actor of an actor_pose stand or crouch who is not getting on or off
 * the vehicle); its action is a plain stand, its expected results are kept so every check reads them as not performed,
 * and the final state of the plan is the one this static plan reaches (Moto3DShotPlanner::finalState()).
 */
final class Moto3DBehaviorCompiler
{
    public const VERSION = 'moto-3d-behavior-compiler-v7';

    /** @var float the height of a person of a plan (character-rig.js DEFAULT_HEIGHT_M) */
    public const HEIGHT_M = 1.75;

    /** @var int how long a grip blends in from the one before, in ms */
    public const GRIP_BLEND_MS = 120;

    /** @var float the fastest walk of a behavior without its own limit, in m/s */
    public const WALK_MAX_MPS = 1.8;

    /** @var int the sampling step of a path or a motion, in ms (about one exported frame) */
    public const SAMPLE_MS = 40;

    /** @var float the longest step of the action clock, in milliseconds, the path of an easing ride is summed over (ridePoint()) */
    private const EASE_STEP_MS = 1.0;

    /** @var list<float> where a carried load sits in front of the body, in heights of the person (+X left, +Z forward): between the hands of the carry pose of character-rig.js poseTargets('carry') */
    public const CARRY_AT = [0.0, 0.6, 0.2];

    /** carry_place 2: where a load held in one hand is carried (units of the height), closer to the body than CARRY_AT so the drawn wrist keeps reach whatever side of the hold it is on; across to the holding shoulder by carryLateral */
    public const CARRY_AT_ONE_HAND = [0.0, 0.62, 0.15];

    /** carry_place 2: how long the person stands before the load is brought over its landing (at most a fifth of the travel) */
    public const CARRY_SETTLE_MS = 500;

    /** carry_place 2: step of the hand keys that keep a carried load at the carry pose of the walking body */
    public const CARRY_FOLLOW_MS = 250;

    /** @var float how far each hand of a two-hand pull_stand grips from the middle of the grip, along the rim */
    public const PULL_HAND_SPREAD_M = 0.12;

    /** @var array<string, string> the pose an action kind blends in (timeline-evaluator.js kindPose) */
    public const KIND_POSE = ['crouch_inspect' => 'crouch', 'lift' => 'carry', 'carry' => 'carry', 'grasp' => 'lean', 'place' => 'lean', 'attach' => 'lean', 'detach' => 'lean', 'reach' => 'lean', 'use_tool' => 'lean', 'tap' => 'lean', 'point' => 'lean'];

    /** @var array<string, array{0: list<float>, 1: float}> the pelvis (in heights of the person, +X left, +Z forward, from the root on the floor) and the spine pitch in degrees of the working poses of character-rig.js poseTargets; deep_crouch is its crouch at crouch_depth 1 (DEEP_CROUCH), the lowest a crouch goes when the wrists need it (crouchDepth) */
    public const POSES = ['lean' => [[0.0, 0.512, -0.03], 20.0], 'deep_lean' => [[0.0, 0.495, -0.06], 55.0], 'crouch' => [[0.0, 0.3, -0.06], 32.0], 'deep_crouch' => [[0.0, 0.2, -0.08], 45.0]];

    /** @var array<string, float> the body of character-rig.js characterDimensions, in heights of the person */
    public const BODY = ['spine_offset' => 0.05, 'spine_length' => 0.12, 'shoulder_half_width' => 0.13, 'shoulder_rise' => 0.115, 'upper_arm' => 0.186, 'lower_arm' => 0.146];

    /** @var int how long an action pose blends in at the start of its action and out at its end, in ms (timeline-evaluator.js POSE_BLEND_MS) */
    public const POSE_BLEND_MS = 250;

    /** @var float how far above a surface a flat palm pushes on the wrist sits, in metres: inside hand_grip of it, since the runtime measures the wrist */
    public const PALM_M = 0.012;

    /** @var float how far inside the trailing edge of a pushed prop the wrist of the pushing palm sits, in metres (a flat hand of character-rig.js reaches about this far from the wrist to the knuckles) */
    public const PUSH_EDGE_M = 0.05;

    /** @var array<string, string> the parameter that names the hand each role of a held rule is worked with (fetchAhead) */
    public const HELD_HANDS = ['tool' => 'hand', 'marker' => 'mark_hand'];

    /** @var float how far out past the edge it held a hand goes when it lets go of a sheet it fed (roll_sheet), in metres: the hand clears the side of the sheet */
    public const LEAVE_OUT_M = 0.08;

    /** @var float how far below the edge it held that hand goes, in metres: the lean rest of the wrists falls on a sheet fed at waist height, so the hand leaves down and out of the sheet's outline */
    public const LEAVE_DROP_M = 0.15;

    /** @var float the share of the operate stage of machine_groove the tool spends off the cut: moving from the end of one groove to the start of the next, and backing off the last one before the stage ends (split evenly between those moves) */
    public const GROOVE_TRANSFER_SHARE = 0.15;

    /** @var array{0: float, 1: float} how far the lathe tool backs off the last groove at the end of the operate stage of machine_groove, in metres: along the bed (carriage, away from the far end of its range) and out of the cut (cross), so the turned face is in view while its result is read */
    public const GROOVE_BACK_OFF_M = [0.15, 0.05];

    /** @var float how far past the reach of the arm a wrist target may be before the solved wrist leaves it, in metres (character-rig.js solveTwoBone reached) */
    public const REACH_SLACK_M = 0.001;

    /** execution 1.6.0: extra reach a hand on a fitted hold must keep, so a bend still blending in does not sink it into its hold */
    public const HOLD_REACH_MARGIN_M = 0.004;

    /** @var int how many times the stages of a binding are re-sized for the moves its recipe makes (bind(), demand()) */
    public const DEMAND_ROUNDS = 3;

    /** @var float how far from a thing a person stands to pick it up, on the side of where it goes, in metres */
    public const PICK_DISTANCE_M = 0.45;

    /** @var float how much farther than stand_distance_m a handle a person works may move away before they step after it, in metres (swing_joint, slide_joint) */
    public const JOINT_FOLLOW_SLACK_M = 0.1;

    /** @var float the least share of a handle normal that lies in the floor plane for it to say on which side a person stands (swing_joint, slide_joint) */
    public const JOINT_SIDE_MIN = 0.5;

    /** @var float the steepest slope of smooth() over [0, 1] (at its middle): a move eased by it runs this many times its mean speed at its fastest */
    public const SMOOTH_PEAK = 1.5;

    /** @var float how far over the max_speed of a joint the speed between two of its keys may read before it is a conflict, in joint units per second: the rounding of key values to 1e-6 over a 1 ms key spacing at worst */
    public const JOINT_SPEED_SLACK = 0.002;

    /** @var array{0: float, 1: float} the heights over the floor a seat support may stand at for a person to sit on it, in metres (sit_down) */
    public const SEAT_HEIGHT_M = [0.2, 0.9];

    /** @var float how far in front of the seat support a person stops before sitting down, in metres (sit_down) */
    public const SEAT_APPROACH_M = 0.55;

    /** @var float how far a heading_deg given for sitting on a chair may turn from the way the chair faces, in degrees (sit_down) */
    public const SEAT_FACING_SLACK_DEG = 1.0;

    /** @var float the share of the grasp stage the wrist takes to reach the grip of a tool it takes; the rest it holds still while the hand closes */
    public const FETCH_REACH_SHARE = 0.67;

    /** @var float below it two positions are the same place, in metres */
    public const SAME_M = 0.01;

    /** @var float the line width of what a draw_stroke surface already bears when the binding starts (parameter underlay: the existing sketch, drawn before the shot), in metres */
    public const UNDERLAY_WIDTH_M = 0.0008;

    /** @var string the colour of those lines: a pencil grey lighter than every stroke colour of draw_stroke, so the new stroke reads over them */
    public const UNDERLAY_COLOR = '#8C8C8C';

    /** @var array<string, string> the interpolation of a generated track by its property */
    public const INTERPOLATION = ['position' => 'linear', 'heading_deg' => 'linear', 'look_at' => 'linear', 'value' => 'smooth', 'engine' => 'step', 'light' => 'step', 'visible' => 'step', 'variant' => 'step'];

    /** @var list<string> the properties of a plan track whose keys are states */
    public const STATE_PROPERTIES = ['engine', 'light', 'visible', 'variant'];

    /**
     * @param  array<string, mixed>  $plan  a Moto3DShotPlan@1.0.0 document
     * @param  array<string, mixed>  $execution  a moto-3d-execution-v1 document (an answer, a draft filled, or a compiled one)
     * @param  array<string, mixed>  $model  the manifest of the 3D model the plan pins
     * @param  array<string, mixed>  $context  optional: previous_execution (the execution a plan was compiled from before, whose generated items are recognised too), tolerances (a tolerances document), layout_only (the binding ids shown static: see the class comment; the previous execution is then recognised both static and performed), policy (a mode or a pin of Moto3DRenderPolicy; strict when absent: in a relaxed mode a step shorter than its action needs at the natural speed is timing.compressed, a warning with its speed factor — the action is always played in full inside its step, never dropped and the step never moved — and the other deviations the policy lists are warnings)
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>, problems: list<array<string, mixed>>}
     */
    public static function compile(array $plan, array $execution, array $model, array $context = []): array
    {
        $generated = self::generate($plan, $execution, $model, $context);
        $previous = is_array($context['previous_execution'] ?? null) ? self::generate($plan, $context['previous_execution'], $model, $context) : null;
        $static = self::layoutOnly($context) !== [];

        if ($previous !== null && $static) {
            $previous['also'] = [self::generate($plan, $context['previous_execution'], $model, array_diff_key($context, ['layout_only' => true]))];
        }

        $problems = $generated['problems'];
        [$plan, $mergeProblems] = self::merge($plan, $generated, $previous, $execution, (array) ($context['bodies'] ?? []));
        $problems = [...$problems, ...$mergeProblems];
        $execution = self::assemble($execution, $generated);
        $plan = self::linked($plan, (array) ($generated['links'] ?? []));

        if ($static) {
            $plan = Moto3DShotPlanner::finalState($plan, $model);
        }

        return ['plan' => $plan, 'execution' => $execution, 'problems' => Moto3DRenderPolicy::apply(array_values($problems), Moto3DRenderPolicy::of($context))];
    }

    /**
     * @param  array<string, list<string>>  $links  the expected results each requirement of results links, by requirement id (sourceResult())
     * @return array<string, mixed> the plan with links.expected_results of every requirement of its composition written: the ids the compiled execution holds, sorted; a plan with no requirements unchanged
     */
    private static function linked(array $plan, array $links): array
    {
        if (! in_array($plan['schema_version'] ?? null, Moto3DShotDraft::REQUIREMENT_VERSIONS, true)) {
            return $plan;
        }

        foreach ((array) ($plan['composition']['required'] ?? []) as $index => $requirement) {
            $ids = array_values(array_unique(array_map('strval', (array) ($links[(string) ($requirement['id'] ?? '')] ?? []))));
            sort($ids);
            $plan['composition']['required'][$index]['links'] = ['expected_results' => $ids];
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<string> the bindings the context asks to show static (layout_only)
     */
    private static function layoutOnly(array $context): array
    {
        return array_values(array_unique(array_filter((array) ($context['layout_only'] ?? []), 'is_string')));
    }

    /**
     * @return array{tracks: array<string, array<string, mixed>>, actions: array<string, array<string, mixed>>, attachments: list<array<string, mixed>>, lean: list<array{t_ms: int, deg: float}>, items: array<string, list<array<string, mixed>>>, bindings: array<string, array{segments: list<array<string, mixed>>, writes: list<string>, plan_keys: list<string>}>, spans: array<string, array{0: int, 1: int}>, problems: list<array<string, mixed>>}
     */
    private static function generate(array $plan, array $execution, array $model, array $context): array
    {
        $w = self::world($plan, $execution, $model, $context);
        foreach ((array) ($execution['constraints'] ?? []) as $constraint) {
            if (($constraint['kind'] ?? null) === 'support' && ($constraint['params']['posture'] ?? null) === 'sit_chair' && ! isset($constraint['params']['transition'])) {
                if (($constraint['params']['carried'] ?? false) === true) {
                    $constraint['end_ms'] = $w['duration'];
                    $constraint['params']['throughout_shot'] = true;
                    unset($constraint['params']['transition_out']);
                }

                $w['gen']['items']['constraints'][] = $constraint;
            }
        }
        $bindings = array_values(array_filter((array) ($execution['bindings'] ?? []), 'is_array'));
        $order = array_keys($bindings);
        usort($order, static fn (int $a, int $b): int => [(int) $bindings[$a]['start_ms'], $a] <=> [(int) $bindings[$b]['start_ms'], $b]);
        self::vehicleChains($w, $bindings);
        $w['order'] = array_map(static fn (int $index): array => $bindings[$index], $order);

        foreach ($order as $index) {
            self::bind($w, $bindings[$index], $index);
        }

        return ['tracks' => $w['gen']['tracks'], 'actions' => $w['gen']['actions'], 'attachments' => $w['gen']['attachments'], 'lean' => $w['gen']['lean'], 'items' => $w['gen']['items'], 'bindings' => $w['gen']['bindings'], 'spans' => $w['gen']['spans'], 'problems' => $w['problems'], 'links' => $w['links']]
            + (($context['return_world'] ?? false) ? ['world' => $w] : []);
    }

    /** Query the existing placement rules to observe a target from the actor's current executed position. */
    public static function stationaryObservation(array $plan, array $executionPrefix, array $model, string $actor, string $target, int $time): array
    {
        $world = self::generate($plan, $executionPrefix, $model, ['return_world' => true])['world'];
        [$position] = self::rootAt($world, $actor, $time);
        $point = self::refWorld($world, $target, $time);
        $frameHeading = match (true) {
            str_starts_with($target, 'object:') => (float) ($world['components'][substr($target, 7)]['heading_deg'] ?? 0),
            $target === 'world', str_starts_with($target, 'character:'), str_starts_with($target, 'tool:') => 0.0,
            default => self::vehicleHeading($world),
        };
        $delta = self::sub($position, $point);

        return ['stand_azimuth_deg' => Moto3DCoordinates::normalizeDeg(Moto3DCoordinates::directionToAzimuth([$delta[0], 0, $delta[2]]) - $frameHeading),
            'stand_distance_m' => sqrt($delta[0] ** 2 + $delta[2] ** 2)];
    }

    /** Layout query only: the same root state preceding bindings leave for the next binding. */
    public static function executedActorRoot(array $plan, array $executionPrefix, array $model, string $actor, int $time): array
    {
        $world = self::generate($plan, $executionPrefix, $model, ['return_world' => true])['world'];

        return self::rootAt($world, $actor, $time);
    }

    /**
     * @return array<string, mixed> what generation reads and writes: the documents, the time base, the model parts and anchors, the set, the points, the resources, the state of every person, part and prop as the bindings leave it, and the generated items
     */
    private static function world(array $plan, array $execution, array $model, array $context): array
    {
        $fps = (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $duration = (int) ($plan['output']['duration_ms'] ?? 0);
        $tolerances = is_array($context['tolerances'] ?? null) ? $context['tolerances'] : Moto3DTolerances::document();
        $minFrames = (int) ($tolerances['result']['min_frames'] ?? 6);
        $parts = [];
        $anchors = [];

        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? false) === true) {
                $parts[(string) $part['part_id']] = $part;

                foreach ((array) ($part['anchors'] ?? []) as $anchor) {
                    $anchors[$part['part_id'].'.'.$anchor['id']] = $anchor;
                }
            }
        }

        $w = [
            'plan' => $plan,
            'execution' => $execution,
            'model' => $model,
            'off_frame' => (array) ($context['source_off_frame'] ?? []),
            'requirements' => in_array($plan['schema_version'] ?? null, Moto3DShotDraft::REQUIREMENT_VERSIONS, true)
                ? array_values(array_filter((array) ($plan['composition']['required'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['scope'] ?? null) === 'result'))
                : null,
            'links' => [],
            'bodies' => (array) ($context['bodies'] ?? []),
            'fps' => max(1, $fps),
            'duration' => $duration,
            'frames' => Moto3DShotDraft::frameCount($duration, max(1, $fps)),
            'last' => Moto3DShotDraft::lastFrameMs($duration, max(1, $fps)),
            'min_frames' => $minFrames,
            'read_ms' => $minFrames * 1000 / max(1, $fps),
            'parts' => $parts,
            'anchors' => $anchors,
            'components' => array_column(array_values(array_filter((array) ($plan['environment']['instance']['components'] ?? []), 'is_array')), null, 'id'),
            'points' => array_column(array_values(array_filter((array) ($execution['interaction_points'] ?? []), 'is_array')), null, 'id'),
            'resources' => array_column(array_values(array_filter((array) ($execution['resources'] ?? []), 'is_array')), null, 'id'),
            'vehicle' => ['position' => self::vec($plan['vehicle']['position'] ?? [0, 0, 0]), 'heading' => (float) ($plan['vehicle']['heading_deg'] ?? 0)],
            'people' => [],
            'part' => [],
            'tool' => [],
            'chains' => [],
            'layout_only' => self::layoutOnly($context),
            'problems' => [],
            'gen' => ['tracks' => [], 'actions' => [], 'attachments' => [], 'lean' => [], 'items' => array_fill_keys(['deformations', 'surface_events', 'hand_actions', 'mechanisms', 'constraints', 'expected_results'], []), 'bindings' => [], 'spans' => []],
        ];

        foreach ((array) ($plan['initial_state']['characters'] ?? []) as $person) {
            $w['people'][(string) $person['id']] = ['keys' => [], 'position' => self::vec($person['position'] ?? [0, 0, 0]), 'heading' => (float) ($person['heading_deg'] ?? 0), 'seated' => ($person['pose'] ?? '') === 'sit_vehicle'];
        }

        foreach ((array) ($plan['initial_state']['parts'] ?? []) as $row) {
            $local = isset($row['position']) ? ['p' => self::vec($row['position']), 'R' => self::euler(self::vec($row['rotation_deg'] ?? [0, 0, 0]))] : null;
            $w['part'][(string) $row['part_id']] = ['parent' => (string) $row['parent'], 'local' => $local];
        }

        foreach ($w['resources'] as $id => $resource) {
            $w['tool'][$id] = ['parent' => (string) $resource['parent_at_start'], 'local' => ['p' => self::vec($resource['position'] ?? [0, 0, 0]), 'R' => self::euler(self::vec($resource['rotation_deg'] ?? [0, 0, 0]))], 'scale' => (float) ($resource['scale'] ?? 1)];
        }

        return $w;
    }

    /**
     * The positions of the vehicle at the ends of the ride_in_stop bindings of the shot, worked back from where the last of them stops (stop_at, else the vehicle position of the plan): the end of one is the start of the next.
     *
     * @param  list<array<string, mixed>>  $bindings
     */
    private static function vehicleChains(array &$w, array $bindings): void
    {
        $chain = [];

        foreach ($bindings as $binding) {
            if (($binding['behavior_id'] ?? null) === 'ride_in_stop') {
                $chain[] = $binding;
            }
        }

        usort($chain, static fn (array $a, array $b): int => (int) $a['start_ms'] <=> (int) $b['start_ms']);
        $behavior = Moto3DBehaviorCatalog::behavior('ride_in_stop', $w['execution']['pins']['behaviors']['sha256'] ?? null);
        $end = null;

        foreach (array_reverse($chain) as $binding) {
            $p = Moto3DBehaviorCatalog::parameters((array) $behavior, (array) ($binding['parameters'] ?? []));
            $end = Moto3DStructure::vec3($p['stop_at'] ?? null) ? self::vec($p['stop_at']) : ($end ?? $w['vehicle']['position']);
            $segments = Moto3DBehaviorCatalog::allocate((array) $behavior, (int) $binding['start_ms'], (int) $binding['end_ms'], 'operate', $w['read_ms'])['segments'];
            $profile = self::rideProfile($p, $segments, (int) $binding['start_ms'], (int) $binding['end_ms']);
            $distance = $profile[count($profile) - 1]['d'];
            $dir = Moto3DCoordinates::azimuthToDirection($w['vehicle']['heading']);
            $start = [$end[0] - $dir[0] * $distance, $end[1], $end[2] - $dir[2] * $distance];
            $w['chains'][(string) $binding['binding_id']] = ['start' => $start, 'end' => $end, 'profile' => $profile];
            $end = $start;
        }
    }

    /**
     * @param  array<string, mixed>  $binding
     */
    private static function bind(array &$w, array $binding, int $index): void
    {
        $w['active_actor'] = $binding['actor'];
        $w['active_ms'] = (int) $binding['start_ms'];
        $id = (string) $binding['binding_id'];
        $behavior = Moto3DBehaviorCatalog::behavior((string) ($binding['behavior_id'] ?? ''), $w['execution']['pins']['behaviors']['sha256'] ?? null);
        $at = "/bindings/{$index}";
        $about = ['binding' => $binding, 'path' => $at];

        if ($behavior === null || (int) $behavior['version'] !== (int) ($binding['behavior_version'] ?? 0)) {
            self::problem($w, $about, 'execution.unsupported_behavior', $behavior === null ? "thư viện động tác không có {$binding['behavior_id']}." : "động tác {$binding['behavior_id']} không có phiên bản {$binding['behavior_version']} (thư viện có {$behavior['version']}).", ['path' => "{$at}/behavior_id", 'actual' => $binding['behavior_id'] ?? null]);

            return;
        }

        $kind = $binding['actor'] === 'vehicle' ? 'vehicle' : 'person';

        if (! in_array($kind, (array) $behavior['actor_kinds'], true)) {
            self::problem($w, $about, 'execution.unsupported_behavior', "động tác {$behavior['id']} không dành cho ".($kind === 'vehicle' ? 'xe' : 'người').'.', ['path' => "{$at}/actor"]);

            return;
        }

        $errors = Moto3DExecutionCheck::parameterErrors((array) ($binding['parameters'] ?? []), $behavior['parameters'], "{$at}/parameters");

        foreach ($errors as $error) {
            self::problem($w, $about, 'execution.parameter_invalid', $error['message'], ['path' => $error['path'], 'expected' => $error['expected'], 'actual' => $error['actual']]);
        }

        if ($errors !== [] || ! self::roles($w, $binding, $behavior, $about)) {
            return;
        }

        $start = (int) $binding['start_ms'];
        $end = (int) $binding['end_ms'];
        $length = $end - $start;
        $p = Moto3DBehaviorCatalog::parameters($behavior, (array) ($binding['parameters'] ?? []));
        $binding['parameters'] = $p;
        $templates = Moto3DBehaviorCatalog::results($behavior, $binding);
        $read = Moto3DBehaviorCatalog::readStage($templates, $behavior);
        $held = self::holds($w, $binding, $behavior);
        $allocation = Moto3DBehaviorCatalog::allocate($behavior, $start, $end, $read, $w['read_ms'], $held);
        $demand = [];

        for ($round = 0; $round < self::DEMAND_ROUNDS; $round++) {
            $more = self::demand($w, $binding, $behavior, $allocation['segments'], $held);

            if ($more === []) {
                break;
            }

            foreach ($more as $name => $ms) {
                $demand[$name] = max($demand[$name] ?? 0, $ms);
            }

            $sized = Moto3DBehaviorCatalog::allocate($behavior, $start, $end, $read, $w['read_ms'], $held, $demand);

            if (! $sized['demand_met'] || $sized['segments'] === $allocation['segments']) {
                break;
            }

            $allocation = $sized;
        }

        $limits = ['min' => Moto3DBehaviorCatalog::minimum($behavior, $held), 'max' => (int) $behavior['duration_ms']['max']];
        $rule = Moto3DBehaviorCatalog::held($behavior);
        $why = match (true) {
            $rule === null => '',
            $held => ' ngay cả khi '.implode(', ', array_values(array_intersect_key((array) $binding['objects'], array_flip($rule['roles'])))).' đã ở trong tay',
            default => ' vì phải với và cầm '.implode(', ', array_values(array_intersect_key((array) $binding['objects'], array_flip($rule['roles'])))).' trước (cầm sẵn trong tay thì '.$behavior['duration_ms']['min'].' ms)',
        };

        if ($length < $limits['min'] || $length > $limits['max']) {
            self::problem($w, $about, 'execution.duration_conflict', "bước {$binding['step_id']} dài {$length} ms ({$start}–{$end} ms), chính sách hoạt hình của {$behavior['id']} cần {$limits['min']}–{$limits['max']} ms{$why} — đây là giới hạn thư viện, chưa chứng minh nguồn sai; không tự tăng tốc, bỏ chặng hoặc sửa ShotSpec.", ['t_ms' => $start, 'expected' => ['min' => $limits['min'], 'max' => $limits['max']], 'actual' => $length]);
        }

        if (! $held && $rule !== null && $rule['unheld_stage_min_ms'] !== [] && ! ($allocation['fitted'] ?? false) && $length >= $limits['min']) {
            self::problem($w, $about, 'execution.duration_conflict', "bước {$binding['step_id']} dài {$length} ms ({$start}–{$end} ms) không đủ cho {$behavior['id']} phải với và cầm ".implode(', ', array_values(array_intersect_key((array) $binding['objects'], array_flip($rule['roles'])))).' trước: chính sách thư viện cần các chặng ít nhất '.implode(', ', array_map(static fn (string $stage, int $ms): string => "{$stage} {$ms} ms", array_keys($rule['unheld_stage_min_ms']), $rule['unheld_stage_min_ms']))." và {$w['min_frames']} khung đọc kết quả — chưa chứng minh nguồn sai, không tự sửa ShotSpec.", ['t_ms' => $start, 'expected' => ['stage_min_ms' => $rule['unheld_stage_min_ms']], 'actual' => $length]);
        }

        if ($allocation['short_ms'] > 0) {
            self::problem($w, $about, 'execution.duration_conflict', "sau chặng {$read} của {$behavior['id']} chỉ còn ".round($w['read_ms'] - $allocation['short_ms']).' ms trong bước, cần '.round($w['read_ms'])." ms ({$w['min_frames']} khung) để kết quả đọc được.", ['t_ms' => $start, 'expected' => round($w['read_ms']), 'actual' => round($w['read_ms'] - $allocation['short_ms'])]);
        }

        $segments = $allocation['segments'];
        $stage = [];

        foreach ($segments as $segment) {
            $stage[$segment['stage']] = [$segment['start_ms'], $segment['end_ms']];
        }

        $w['gen']['bindings'][$id] = ['segments' => $segments, 'writes' => Moto3DBehaviorCatalog::writes($behavior, $binding), 'plan_keys' => []];
        $w['gen']['spans'][$id] = [$start, $end];
        $w['gen']['actions'][$binding['step_id'].'|'.$binding['actor']] = ['kind' => Moto3DBehaviorCatalog::actionKind($behavior, $binding), 'object' => null, 'contacts' => []];
        $b = ['id' => $id, 'binding' => $binding, 'behavior' => $behavior, 'p' => $p, 'stage' => $stage, 'start' => $start, 'end' => $end, 'about' => $about, 'values' => [], 'times' => [], 'held' => $held];
        $before = in_array($id, $w['layout_only'], true) ? ['gen' => $w['gen'], 'people' => $w['people'], 'part' => $w['part'], 'tool' => $w['tool'], 'vehicle' => $w['vehicle']] : null;
        $recipe = 'compile'.str_replace(' ', '', ucwords(str_replace('_', ' ', (string) $behavior['id'])));
        self::$recipe($w, $b);
        self::reach($w, $b);
        self::fetchAhead($w, $b);

        foreach ($templates as $template) {
            self::result($w, $b, $template);
        }

        if ($before !== null) {
            self::holdStill($w, $b, $before);
        }
    }

    /**
     * The static presentation of a binding the plan does not perform (layout_only): what the binding generated is taken
     * back — tracks, attachments, hand actions, constraints, mechanisms, deformations, marks, lean, its action pose — and
     * the people, parts and props it moved are put back where they were when its step started; then only what its own
     * results state (stated()) takes the end placement the binding reached, at the step end or the last exported frame,
     * whichever comes first: a track holds its start value until one millisecond before and has its end value from then,
     * a part that changes parent is attached to its end parent then and keyed at its end place in it, a worn item is worn
     * from then, a mechanism, a deformation or a mark reaches its end then. Its expected results stay, so the checks read
     * them as not performed.
     *
     * @param  array<string, mixed>  $b  the binding as bind() played it
     * @param  array{gen: array<string, mixed>, people: array<string, mixed>, part: array<string, mixed>, tool: array<string, mixed>, vehicle: array<string, mixed>}  $before  the world before the binding was played
     */
    private static function holdStill(array &$w, array $b, array $before): void
    {
        $id = $b['id'];
        $te = max($b['start'], min($b['end'], (int) floor($w['last'])));
        $stated = self::stated($w, $b, $before);
        $after = $w;
        $tracks = $before['gen']['tracks'];

        foreach ($after['gen']['tracks'] as $key => $track) {
            $old = $before['gen']['tracks'][$key]['keys'] ?? [];
            $mine = array_filter($track['keys'], static fn (mixed $value, int $t): bool => ! array_key_exists($t, $old) || $old[$t] !== $value, ARRAY_FILTER_USE_BOTH);

            if ($mine === []) {
                $tracks[$key] = $track;

                continue;
            }

            if (! self::keepsTrack($stated, (string) $track['target'], $b)) {
                if ($old === []) {
                    unset($tracks[$key]);
                }

                continue;
            }

            $keys = $track['keys'];
            ksort($keys);
            $state = in_array($track['property'], self::STATE_PROPERTIES, true);
            $hold = $old;

            if (! $state && $te - 1 > $b['start']) {
                $hold[$te - 1] = self::keyAt($keys, $b['start']);
            }

            $hold[$te] = self::keyAt($keys, $b['end'], $state);
            ksort($hold);
            $tracks[$key] = ['keys' => $hold, 'owners' => ($before['gen']['tracks'][$key]['owners'] ?? []) + [$id => [min($te - 1, $te), $te]]] + $track;
        }

        $attachments = $before['gen']['attachments'];
        $moved = [];

        foreach ($after['gen']['attachments'] as $row) {
            if (($row['binding'] ?? null) === $id) {
                $moved[$row['child']] = $row['parent'];
            }
        }

        $parts = $before['part'];
        $tools = $before['tool'];

        foreach ($moved as $child => $parent) {
            if (! str_starts_with($child, 'part:') || ! isset($stated['refs'][$child])) {
                continue;
            }

            $partId = substr($child, 5);
            $parts[$partId] = $after['part'][$partId];
            $start = $before['part'][$partId] ?? ['parent' => null, 'local' => null];

            if ($parent !== $start['parent']) {
                $attachments[] = ['t_ms' => $te, 'child' => $child, 'parent' => $parent, 'keep_world' => true, 'binding' => $id];
                // The seat keys of a performed fit belong to its new parent. Do not hold them one millisecond
                // before a layout-only attachment: that would move the part while it still lies on the old support.
                foreach (['position', 'rotation_deg'] as $property) {
                    $key = "{$child}|{$property}";
                    if (isset($before['gen']['tracks'][$key])) {
                        $tracks[$key] = $before['gen']['tracks'][$key];
                    } else {
                        unset($tracks[$key]);
                    }
                }
            } elseif (is_array($start['local']) && $te - 1 > $b['start']) {
                $tracks["{$child}|position"]['keys'][$te - 1] = self::round($start['local']['p']);
                $tracks["{$child}|rotation_deg"]['keys'][$te - 1] = self::round(self::eulerDeg($start['local']['R']));
            }

            $local = $after['part'][$partId]['local'] ?? null;

            if (is_array($local)) {
                foreach (['position' => self::round($local['p']), 'rotation_deg' => self::round(self::eulerDeg($local['R']))] as $property => $value) {
                    $tracks["{$child}|{$property}"] ??= ['target' => $child, 'property' => $property, 'interpolation' => self::INTERPOLATION[$property] ?? 'linear', 'keys' => [], 'owners' => []];
                    $tracks["{$child}|{$property}"]['target'] = $child;
                    $tracks["{$child}|{$property}"]['property'] = $property;
                    $tracks["{$child}|{$property}"]['interpolation'] ??= self::INTERPOLATION[$property] ?? 'linear';
                    $tracks["{$child}|{$property}"]['keys'][$te] = $value;
                    ksort($tracks["{$child}|{$property}"]['keys']);
                    $tracks["{$child}|{$property}"]['owners'][$id] = [min($te - 1, $te), $te];
                    $after['gen']['bindings'][$id]['plan_keys'][] = "{$child}.{$property}";
                }
            }
        }

        foreach (array_keys($stated['worn']) as $tool) {
            $tools[$tool] = $after['tool'][$tool] ?? ($tools[$tool] ?? null);
        }

        $items = $before['gen']['items'];

        foreach ($after['gen']['items'] as $list => $rows) {
            foreach ($rows as $row) {
                if (($row['binding_id'] ?? null) !== $id) {
                    continue;
                }

                $kept = match ($list) {
                    'expected_results' => $row,
                    'constraints' => ($row['kind'] ?? null) === 'wear' && isset($stated['worn'][$row['params']['item'] ?? '']) ? ['start_ms' => $te, 'end_ms' => max($te, (int) $row['end_ms'])] + $row : null,
                    'mechanisms', 'deformations' => isset($stated['refs'][$row['target'] ?? '']) ? ['keys' => self::endKeys((array) $row['keys'], $list === 'deformations' ? 'progress' : 'value', $b['start'], $te)] + $row : null,
                    'surface_events' => isset($stated['surfaces'][$row['id']]) ? ['start_ms' => max($b['start'], $te - 1), 'end_ms' => $te] + $row : null,
                    default => null,
                };

                if ($kept !== null) {
                    $items[$list][] = $kept;
                }
            }
        }

        $people = $before['people'];

        if ($stated['actor']) {
            $people[$b['binding']['actor']] = $after['people'][$b['binding']['actor']];
        }

        $w['gen'] = ['tracks' => $tracks, 'attachments' => $attachments, 'lean' => $before['gen']['lean'], 'items' => $items] + $after['gen'];
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']] = ['kind' => 'stand', 'object' => null, 'contacts' => []];
        $w['people'] = $people;
        $w['part'] = $parts;
        $w['tool'] = array_filter($tools, 'is_array');
        $w['vehicle'] = isset($stated['refs']['vehicle']) ? $after['vehicle'] : $before['vehicle'];
    }

    /**
     * @param  array{gen: array<string, mixed>, people: array<string, mixed>}  $before
     * @return array{refs: array<string, true>, worn: array<string, true>, surfaces: array<string, true>, actor: bool} what the results of a binding state at its end: the objects whose end placement or state they name, the items worn, the marks shown, and whether its actor's place (standing or crouched, not getting on or off the vehicle)
     */
    private static function stated(array $w, array $b, array $before): array
    {
        $out = ['refs' => [], 'worn' => [], 'surfaces' => [], 'actor' => false];
        $actor = (string) $b['binding']['actor'];

        foreach ($w['gen']['items']['expected_results'] as $row) {
            if (($row['binding_id'] ?? null) !== $b['id']) {
                continue;
            }

            $subject = (string) $row['subject'];

            match ((string) $row['kind']) {
                'part_at', 'part_attached', 'held_by', 'joint_value', 'object_state', 'deformation_reached', 'light_state', 'engine_state' => $out['refs'][$subject] = true,
                'worn' => is_string($row['value']) ? $out['worn'][$row['value']] = true : null,
                'surface_visible' => is_string($row['value']) ? $out['surfaces'][$row['value']] = true : null,
                'actor_pose' => $out['actor'] = $out['actor'] || ($subject === "character:{$actor}" && in_array($row['value'], ['stand', 'crouch'], true) && ! ($before['people'][$actor]['seated'] ?? false) && ! ($w['people'][$actor]['seated'] ?? false)),
                default => null,
            };
        }

        return $out;
    }

    /** @return bool whether a track a static binding wrote takes its end value: a track of what its results state, never a hand, a foot or a look */
    private static function keepsTrack(array $stated, string $target, array $b): bool
    {
        if (str_starts_with($target, 'effector:')) {
            return false;
        }

        if ($target === 'character:'.$b['binding']['actor']) {
            return $stated['actor'];
        }

        if (preg_match('/^joint:(P[0-9]{2,3})\./', $target, $m) === 1) {
            return isset($stated['refs']["part:{$m[1]}"]) || isset($stated['refs'][$target]);
        }

        return isset($stated['refs'][$target]);
    }

    /**
     * @param  array<int, mixed>  $keys  the keys of a generated track by time, sorted
     * @return mixed the value of the track at a time: linear between keys (held at the ends), or the last key at or before it for a state
     */
    private static function keyAt(array $keys, int $t, bool $state = false): mixed
    {
        $times = array_keys($keys);
        $value = $keys[$times[0]];

        if ($state || $t <= $times[0]) {
            foreach ($keys as $at => $key) {
                if ($at <= $t) {
                    $value = $key;
                }
            }

            return $value;
        }

        for ($i = 1; $i < count($times); $i++) {
            if ($t <= $times[$i]) {
                $a = $keys[$times[$i - 1]];
                $c = $keys[$times[$i]];
                $s = ($t - $times[$i - 1]) / max(1, $times[$i] - $times[$i - 1]);

                return is_array($a) && is_array($c) ? self::round(self::lerp(self::vec($a), self::vec($c), $s)) : (is_numeric($a) && is_numeric($c) ? round((float) $a + ((float) $c - (float) $a) * $s, 6) : $a);
            }
        }

        return $keys[$times[count($times) - 1]];
    }

    /**
     * @param  list<array<string, mixed>>  $keys  the keys of a mechanism or a deformation
     * @return list<array<string, mixed>> the first value held until one millisecond before the end placement and the last value from it
     */
    private static function endKeys(array $keys, string $field, int $start, int $te): array
    {
        usort($keys, static fn (array $a, array $b): int => (int) $a['t_ms'] <=> (int) $b['t_ms']);
        $first = $keys[0] ?? ['t_ms' => $te, $field => 0];
        $last = $keys[count($keys) - 1] ?? $first;

        return $te - 1 > $start
            ? [['t_ms' => $te - 1] + $first, ['t_ms' => $te] + $last]
            : [['t_ms' => $te] + $last];
    }

    /** @return list<float> Euler [x, y, z] degrees, intrinsic XYZ, of a rotation (the inverse of euler()) */
    private static function eulerDeg(array $m): array
    {
        $y = asin(max(-1.0, min(1.0, $m[0][2])));

        if (abs($m[0][2]) < 0.9999999) {
            return [rad2deg(atan2(-$m[1][2], $m[2][2])), rad2deg($y), rad2deg(atan2(-$m[0][1], $m[0][0]))];
        }

        return [rad2deg(atan2($m[2][1], $m[1][1])), rad2deg($y), 0.0];
    }

    /**
     * The milliseconds the moves of a binding need, by stage, when its allocation leaves one too short: the recipe is
     * played on a copy of the world over the segments given, every walk or carry it makes (goTo) is measured as its
     * straight length at its speed limit, and a move longer than its time asks its elastic stage (the stage it overlaps
     * most that the held rule does not skip, the later one on a tie) for the time that makes it fit, the other stages it
     * overlaps unchanged. Nothing is asked when every move fits its time. Played twice the recipe gives the same keys,
     * so a compiled execution compiles to itself.
     *
     * @param  array<string, mixed>  $binding  with the parameters and their defaults
     * @param  array<string, mixed>  $behavior
     * @param  list<array{stage: string, start_ms: int, end_ms: int}>  $segments
     * @return array<string, int> by stage, the milliseconds its moves need; empty when the segments already hold them
     */
    private static function demand(array $w, array $binding, array $behavior, array $segments, bool $held): array
    {
        $id = (string) $binding['binding_id'];
        $stage = [];

        foreach ($segments as $segment) {
            $stage[$segment['stage']] = [$segment['start_ms'], $segment['end_ms']];
        }

        $w['problems'] = [];
        $w['gen']['bindings'][$id] = ['segments' => $segments, 'writes' => Moto3DBehaviorCatalog::writes($behavior, $binding), 'plan_keys' => []];
        $w['gen']['spans'][$id] = [(int) $binding['start_ms'], (int) $binding['end_ms']];
        $w['gen']['actions'][$binding['step_id'].'|'.$binding['actor']] = ['kind' => Moto3DBehaviorCatalog::actionKind($behavior, $binding), 'object' => null, 'contacts' => []];
        $b = ['id' => $id, 'binding' => $binding, 'behavior' => $behavior, 'p' => $binding['parameters'], 'stage' => $stage, 'start' => (int) $binding['start_ms'], 'end' => (int) $binding['end_ms'], 'about' => ['binding' => $binding, 'path' => ''], 'values' => [], 'times' => [], 'held' => $held, 'moves' => []];
        $recipe = 'compile'.str_replace(' ', '', ucwords(str_replace('_', ' ', (string) $behavior['id'])));
        self::$recipe($w, $b);
        $skip = $held ? (Moto3DBehaviorCatalog::held($behavior)['skip'] ?? []) : [];
        $demand = [];
        $weights = [];

        foreach ($b['moves'] as $move) {
            $actual = $move['t1'] - $move['t0'];

            $elastic = null;
            $overlaps = [];

            foreach ($segments as $segment) {
                $overlap = max(0, min($move['t1'], $segment['end_ms']) - max($move['t0'], $segment['start_ms']));
                $overlaps[$segment['stage']] = $overlap;

                if ($overlap > 0 && ! in_array($segment['stage'], $skip, true) && ($elastic === null || $overlap >= $overlaps[$elastic])) {
                    $elastic = $segment['stage'];
                }
            }

            if ($elastic === null) {
                continue;
            }

            $length = $stage[$elastic][1] - $stage[$elastic][0];
            $used = $overlaps[$elastic] / max(1, $length);
            $weights[$elastic] = ($weights[$elastic] ?? 0) + $move['need'] / max(1e-9, $used);
            if ($move['need'] > $actual) {
                $demand[$elastic] = max($demand[$elastic] ?? 0, (int) ceil(($move['need'] - ($actual - $overlaps[$elastic])) / max(1e-9, $used) - 1e-9));
            }
        }

        if (count($weights) > 1 && array_sum($weights) > 0) {
            $available = array_sum(array_map(static fn (string $name): int => $stage[$name][1] - $stage[$name][0], array_keys($weights)));
            foreach ($weights as $name => $weight) {
                $demand[$name] = max($demand[$name] ?? 0, (int) floor($available * $weight / array_sum($weights)));
            }
        }

        return $demand;
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $behavior
     * @return bool whether every role the binding gives is one of the behavior of a kind it takes and resolves, and every required role is given
     */
    private static function roles(array &$w, array $binding, array $behavior, array $about): bool
    {
        $fine = true;
        $objects = (array) ($binding['objects'] ?? []);

        foreach ((array) $behavior['objects'] as $role => $rule) {
            if (($rule['required'] ?? false) === true && ! is_string($objects[$role] ?? null)) {
                self::problem($w, $about, 'execution.parameter_invalid', "động tác {$behavior['id']} cần vai {$role}.", ['path' => $about['path'].'/objects', 'expected' => $role]);
                $fine = false;
            }
        }

        foreach ($objects as $role => $ref) {
            $rule = $behavior['objects'][$role] ?? null;
            $kind = $ref === 'vehicle' ? 'vehicle' : explode(':', (string) $ref, 2)[0];

            if (! is_array($rule) || ! in_array($kind, (array) $rule['kinds'], true)) {
                self::problem($w, $about, 'execution.parameter_invalid', is_array($rule) ? "vai {$role} nhận ".implode(', ', $rule['kinds']).", không nhận {$ref}." : "động tác {$behavior['id']} không có vai {$role}.", ['path' => $about['path']."/objects/{$role}", 'actual' => $ref]);
                $fine = false;

                continue;
            }

            $why = self::unresolved($w, (string) $ref);

            if ($why !== null) {
                self::problem($w, $about, 'execution.ref_missing', $why, ['path' => $about['path']."/objects/{$role}", 'actual' => $ref]);
                $fine = false;

                continue;
            }

            $prop = $w['resources'][$ref]['prop_id'] ?? null;

            if ($kind === 'tool' && is_array($rule['prop_ids'] ?? null) && ! in_array($prop, $rule['prop_ids'], true)) {
                self::problem($w, $about, 'execution.parameter_invalid', "vai {$role} cần đạo cụ ".implode(', ', $rule['prop_ids']).", {$ref} dựng từ {$prop}.", ['path' => $about['path']."/objects/{$role}", 'expected' => $rule['prop_ids'], 'actual' => $prop]);
                $fine = false;
            }
        }

        return $fine;
    }

    /** @return ?string why a reference names nothing the plan, the model or the execution has; null when it resolves */
    private static function unresolved(array $w, string $ref): ?string
    {
        [$kind, $rest] = array_pad(explode(':', $ref, 2), 2, '');

        return match (true) {
            $ref === 'vehicle' => null,
            $kind === 'part' => isset($w['parts'][$rest]) ? null : "mô hình 3D không có part {$rest} (hoặc part vắng mặt).",
            $kind === 'object' => isset($w['components'][$rest]) ? null : "bối cảnh của kế hoạch không có thành phần {$rest}.",
            $kind === 'tool' => isset($w['resources'][$ref]) ? (Moto3DPropCatalog::prop((string) $w['resources'][$ref]['prop_id']) === null ? "thư viện đạo cụ không có {$w['resources'][$ref]['prop_id']}." : null) : "execution không có resource {$ref}.",
            $kind === 'point' => isset($w['points'][$ref]) ? null : "execution không có điểm tương tác {$ref}.",
            $kind === 'character' => isset($w['people'][$rest]) ? null : "{$rest} không phải người của shot.",
            default => "{$ref} không phải một tham chiếu của hợp đồng.",
        };
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $behavior
     * @return bool whether the behavior has a held rule and every object of its roles the binding gives (at least one) hangs on a hand of the actor when the step starts, as the plan's initial state, the resources and the bindings before it leave it
     */
    private static function holds(array $w, array $binding, array $behavior): bool
    {
        $rule = Moto3DBehaviorCatalog::held($behavior);

        if ($rule === null) {
            return false;
        }

        $given = array_values(array_filter(array_map(static fn (string $role): mixed => $binding['objects'][$role] ?? null, $rule['roles']), 'is_string'));

        if ($given === []) {
            return false;
        }

        foreach ($given as $ref) {
            if (self::holdingHand($w, (string) $binding['actor'], $ref) === null) {
                return false;
            }
        }

        return true;
    }

    /** @return ?string the hand (hand_l|hand_r) of a person a part or a prop hangs on now, null when it hangs on something else */
    private static function holdingHand(array $w, string $actor, string $ref): ?string
    {
        $parent = str_starts_with($ref, 'part:') ? ($w['part'][substr($ref, 5)]['parent'] ?? 'vehicle') : ($w['tool'][$ref]['parent'] ?? null);

        return is_string($parent) && preg_match('/^hand:'.preg_quote($actor, '/').'\.(l|r)$/', $parent, $m) === 1 ? 'hand_'.$m[1] : null;
    }

    /** @return list<float> where a part or a prop sits in the frame of what holds it now (its origin from the wrist, in the frame turned by the body heading) */
    private static function heldLocal(array $w, string $ref): array
    {
        $state = str_starts_with($ref, 'part:') ? ($w['part'][substr($ref, 5)] ?? null) : ($w['tool'][$ref] ?? null);

        return is_array($state['local'] ?? null) ? self::vec($state['local']['p']) : [0.0, 0.0, 0.0];
    }

    /**
     * The wrist of the hand that holds a thing and of the other hand, when the thing's origin is at a point: the holder so that the thing sits there at its place in that hand, the other mirrored across the point on the level of the holder.
     *
     * @return array{0: list<float>, 1: list<float>}
     */
    private static function holdingWrists(array $w, string $actor, string $ref, array $origin, int $t): array
    {
        $heading = self::rootAt($w, $actor, $t)[1];
        $holder = self::sub($origin, Moto3DCoordinates::rotateByHeading(self::heldLocal($w, $ref), $heading));
        $other = self::add($holder, self::scale(self::flat(self::sub($origin, $holder)), 2.0));

        return [$holder, $other];
    }

    /**
     * @return array{0: float, 1: string} the carry speed limit of a load and what it is named in a conflict: the light limit of compiles_to.carry_speed for a load whose largest extent (design extent of a part, catalogue size of a prop at its scale) is at most light_max_extent_m, the bulky one otherwise; the max_carry_speed_mps of the binding may only lower it
     */
    private static function carryCap(array $w, array $b, string $load): array
    {
        $given = (float) $b['p']['max_carry_speed_mps'];
        $rule = (array) ($b['behavior']['compiles_to']['carry_speed'] ?? []);

        if ($rule === []) {
            return [$given, 'mang vật'];
        }

        $extent = null;

        if (str_starts_with($load, 'part:') && is_array($w['parts'][substr($load, 5)]['extent_mm'] ?? null)) {
            $box = $w['parts'][substr($load, 5)]['extent_mm'];
            $extent = max((float) $box['x_to'] - (float) $box['x_from'], (float) $box['y_max'] - (float) $box['y_min'], (float) $box['z_max'] - (float) $box['z_min']) / 1000;
        } elseif (str_starts_with($load, 'tool:') && is_array(Moto3DPropCatalog::prop((string) ($w['resources'][$load]['prop_id'] ?? ''))['size_m'] ?? null)) {
            $extent = max(array_map('floatval', Moto3DPropCatalog::prop((string) $w['resources'][$load]['prop_id'])['size_m'])) * (float) ($w['tool'][$load]['scale'] ?? 1);
        }

        $light = $extent !== null && $extent <= (float) $rule['light_max_extent_m'] + 1e-9;

        return [min($given, (float) ($light ? $rule['light_mps'] : $rule['bulky_mps'])), $light ? 'mang vật nhẹ (cỡ lớn nhất '.round($extent, 3).' m)' : 'mang vật cồng kềnh'.($extent === null ? '' : ' (cỡ lớn nhất '.round($extent, 3).' m)')];
    }

    /**
     * The arms of a standing person must reach the wrist targets the binding keys while its action pose is fully in
     * (character-rig.js: shoulder from the pelvis and spine pitch of the pose, arm upper_arm + lower_arm). A lean pose
     * that cannot reach them while the crouch can becomes crouch_inspect; so does a lean or a crouch that only the full
     * squat (deep_crouch) reaches, which the runtime lowers to as deep as the wrists need; when none can, the farthest one is
     * execution.contact_lost with its numbers (stand closer or move the work). Seated people, carry poses and actions
     * without a working pose are not measured.
     */
    private static function reach(array &$w, array &$b): void
    {
        $actor = (string) $b['binding']['actor'];
        $slot = $b['binding']['step_id'].'|'.$actor;
        $pose = self::KIND_POSE[$w['gen']['actions'][$slot]['kind'] ?? ''] ?? null;

        if ($actor === 'vehicle' || ! isset(self::POSES[$pose]) || ($w['people'][$actor]['seated'] ?? false)) {
            return;
        }

        $edge = min((float) self::POSE_BLEND_MS, ($b['end'] - $b['start']) / 3);
        $from = $b['start'] === 0 ? 0.0 : $b['start'] + $edge;
        $to = $b['end'] >= $w['duration'] ? (float) $b['end'] : $b['end'] - $edge;
        $keys = [];

        foreach (['hand_l', 'hand_r'] as $hand) {
            $track = $w['gen']['tracks']["effector:{$actor}.{$hand}|position"] ?? null;

            foreach ($track === null || ! isset($track['owners'][$b['id']]) ? [] : $track['keys'] as $t => $position) {
                if ($t >= $from - 1e-9 && $t <= $to + 1e-9) {
                    $keys[] = [$hand, (int) $t, self::vec($position)];
                }
            }
        }

        if ($keys === []) {
            return;
        }

        $height = self::heightOf($w, $actor);
        $arm = (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;
        // Execution 1.6.0: a hand on a fitted hold draws its wrist up to the pocket behind the hold point; the reach is
        // checked with that pocket added (conservatively), as the runtime bends for it, so the drawn hand stays on its hold.
        $holds = [];
        foreach (self::refined($w) ? $w['gen']['items']['hand_actions'] : [] as $row) {
            if (($row['binding_id'] ?? null) === $b['id'] && isset($row['hold']['fit']['pocket_per_height'])) {
                $holds[] = [$row['hand'], (int) $row['start_ms'], (int) $row['end_ms'], $row['hold']];
            }
        }
        // The wrists the runtime may draw for a hand on a fitted hold at t (the hold point less the rotated pocket: one for
        // a slab face, every 15° of the free roll of a handle or a sphere), or the logical point itself without a hold.
        $wrists = static function (string $hand, int $t, array $position) use ($w, $holds, $height): array {
            foreach ($holds as [$side, $start, $end, $hold]) {
                if ($side === $hand && $t >= $start && $t <= $end) {
                    return [self::heldWrists($w, $hold, $t, $position, $height), self::HOLD_REACH_MARGIN_M];
                }
            }

            return [[$position], 0.0];
        };
        $worst = static function (string $name) use ($w, $actor, $keys, $arm, $height, $wrists): array {
            $found = ['miss' => -INF];

            foreach ($keys as [$hand, $t, $position]) {
                [$root, $heading] = self::rootAt($w, $actor, $t);
                $shoulder = self::shoulder($root, $heading, $name, $hand, $height);
                [$candidates, $margin] = $wrists($hand, $t, $position);
                $distance = min(array_map(static fn (array $wrist): float => self::distance($wrist, $shoulder), $candidates)) + $margin;

                if ($distance - $arm > $found['miss']) {
                    $found = ['miss' => $distance - $arm, 'hand' => $hand, 't' => $t, 'distance' => $distance];
                }
            }

            return $found;
        };
        $lean = $worst($pose);

        if ($lean['miss'] <= self::REACH_SLACK_M) {
            return;
        }

        if ($pose === 'lean' && $worst('deep_lean')['miss'] <= self::REACH_SLACK_M) {
            return;
        }

        if (($pose === 'lean' && $worst('crouch')['miss'] <= self::REACH_SLACK_M) || $worst('deep_crouch')['miss'] <= self::REACH_SLACK_M) {
            $w['gen']['actions'][$slot]['kind'] = 'crouch_inspect';

            return;
        }

        self::problem($w, $b['about'], 'execution.contact_lost', "cổ tay {$actor}.{$lean['hand']} ở {$lean['t']} ms phải với tới ".round($lean['distance'], 3)." m từ vai (tư thế {$pose}), tay chỉ dài ".round($arm, 3).' m — hụt '.round($lean['miss'], 3).' m; đứng gần hơn hoặc đổi tầm cao chỗ làm việc.', ['t_ms' => $lean['t'], 'expected' => ['reach_m' => round($arm, 3), 'slack_m' => self::REACH_SLACK_M], 'actual' => ['distance_m' => round($lean['distance'], 3), 'miss_m' => round($lean['miss'], 3), 'effector' => "{$actor}.{$lean['hand']}", 'pose' => $pose], 'contact_required' => true, 'constraint_id' => null, 'tolerance' => null]);
    }

    /** @return float the height of a person of the shot: the height the approved script gives (context bodies, Moto3DCharacterBody cast as the draft pins it), else HEIGHT_M */
    private static function heightOf(array $w, string $actor): float
    {
        $height = $w['bodies'][$actor]['height_m'] ?? null;

        return is_numeric($height) && (float) $height > 0 ? (float) $height : self::HEIGHT_M;
    }

    /**
     * @param  float  $h  the height of the person (heightOf())
     * @return list<float> the world shoulder joint of a side of a person standing at a root with a heading in a working pose (character-rig.js solveCharacter: pelvis, spine at 0.4 of the pitch, chest at the pitch)
     */
    private static function shoulder(array $root, float $heading, string $pose, string $hand, float $h = self::HEIGHT_M): array
    {
        [$pelvis, $pitch] = self::POSES[$pose];
        $spine = deg2rad(0.4 * $pitch);
        $chest = deg2rad($pitch);
        $rise = self::BODY['shoulder_rise'] * $h;
        $local = [
            ($hand === 'hand_l' ? 1 : -1) * self::BODY['shoulder_half_width'] * $h,
            $pelvis[1] * $h + self::BODY['spine_offset'] * $h + self::BODY['spine_length'] * $h * cos($spine) + $rise * cos($chest),
            $pelvis[2] * $h + self::BODY['spine_length'] * $h * sin($spine) + $rise * sin($chest),
        ];

        return self::add($root, Moto3DCoordinates::rotateByHeading($local, $heading));
    }

    private static function compileDrawStroke(array &$w, array &$b): void
    {
        $p = $b['p'];
        $surface = $b['binding']['objects']['surface'];
        $tool = $b['binding']['objects']['tool'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $o1] = $b['stage']['operate'];
        $hand = $p['hand'];
        $frame = self::frameAt($w, $surface, $b['start']);
        $path = array_map(static fn (array $point): array => self::apply($frame, self::vec($point)), $p['path']);
        $normal = self::unit(self::rotate($frame['R'], self::vec($p['normal'])));
        $was = self::rootAt($w, $b['binding']['actor'], $a0)[0];
        self::standAt($w, $b, $surface, $path[0], $a0, self::arrival($w, $b, $surface, $path[0], $a0, $a1));
        $there = self::distance(self::flat($was), self::flat(self::rootAt($w, $b['binding']['actor'], $a1)[0])) <= self::SAME_M;
        self::needInHand($w, $b, $tool, $hand);
        $lift = self::scale($normal, (float) $p['lift_m']);
        $last = $path[count($path) - 1];
        self::toolPath($w, $b, $tool, $hand, $there ? [[$a0, $path[0]], [$a1, $path[0]]] : [[$a0, null], [self::approachAt($w, $b, $hand, self::add($path[0], $lift), $a0, $a1), self::add($path[0], $lift)], [$a1, $path[0]]]);
        self::toolAlong($w, $b, $tool, $hand, $path, $a1, $o1);
        self::toolPath($w, $b, $tool, $hand, [[(int) round($o1 + 0.3 * ($b['end'] - $o1)), self::add($last, $lift)], [$b['end'], self::add($last, $lift)]]);
        self::speed($w, $b, 'đầu bút', self::length($path), $o1 - $a1, (float) $p['tip_max_speed_mps']);
        $mark = self::item($w, $b, 'surface_events', 'mark', ['target' => $surface, 'kind' => $p['mark'], 'path' => self::round($p['path']), 'width_m' => $p['width_m'], 'depth_m' => null, 'color' => $p['color'], 'start_ms' => $a1, 'end_ms' => $o1, 'reveal' => 'along_path', 'drawn_by' => $tool, 'params' => []]);

        foreach (array_values((array) ($p['underlay'] ?? [])) as $k => $line) {
            self::item($w, $b, 'surface_events', 'underlay_'.($k + 1), ['target' => $surface, 'kind' => 'stroke', 'path' => self::round($line), 'width_m' => self::UNDERLAY_WIDTH_M, 'depth_m' => null, 'color' => self::UNDERLAY_COLOR, 'start_ms' => $b['start'], 'end_ms' => $b['start'], 'reveal' => 'at_end', 'drawn_by' => null, 'params' => []]);
        }
        self::grip($w, $b, $hand, self::propGrip($w, $tool, 'pen'), $b['start'], $b['end'], $tool);
        self::constraint($w, $b, 'tip', 'contact', $a1, $o1, $tool, $surface, 'tool_tip', ['point' => 'tool_tip']);
        self::action($w, $b, $tool, $path[0]);
        $b['values']['item:mark'] = $mark;
        $b['times']['item:mark'] = $o1;
    }

    private static function compileScreenGesture(array &$w, array &$b): void
    {
        $p = $b['p'];
        $screen = $b['binding']['objects']['screen'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $o1] = $b['stage']['operate'];
        $frame = self::frameAt($w, $screen, $b['start']);
        $normal = self::unit(self::rotate($frame['R'], [0.0, 0.0, 1.0]));
        $drag = $p['gesture'] === 'drag_measure';

        if ($drag && (! isset($p['measure_from']) || ! isset($p['measure_to']))) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', 'cử chỉ drag_measure cần measure_from và measure_to.', ['path' => $b['about']['path'].'/parameters']);

            return;
        }

        $touch = self::vec($p['touch_at']);
        $local = match (true) {
            $drag => [self::vec($p['measure_from']), self::vec($p['measure_to'])],
            isset($p['trace']) => array_map(self::vec(...), $p['trace']),
            $p['gesture'] === 'tap' => [$touch, $touch],
            default => [self::add($touch, [-0.06, 0.0, 0.0]), $touch, self::add($touch, [0.06, 0.0, 0.0])],
        };
        $world = array_map(static fn (array $point): array => self::apply($frame, $point), $local);
        $wrist = self::scale($normal, 0.02);
        $hand = $p['hand'];
        $traced = $o1 - self::leaveMs($o1 - $a1);
        self::standAt($w, $b, $screen, $world[0], $a0, $a1);
        self::handKey($w, $b, $hand, $a0, null);
        self::handKey($w, $b, $hand, $a1, self::add($world[0], $wrist));
        self::along($w, $b, $hand, array_map(static fn (array $point): array => self::add($point, $wrist), $world), $a1, $traced);
        self::handKey($w, $b, $hand, $o1, null);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::speed($w, $b, 'ngón tay', self::length($world), $traced - $a1, (float) $p['finger_max_speed_mps']);
        $measure = $drag ? ['from' => self::round($local[0]), 'to' => self::round($local[1])] : null;
        $model = self::item($w, $b, 'surface_events', 'screen', ['target' => $screen, 'kind' => 'screen_model', 'path' => [], 'width_m' => 0.001, 'depth_m' => null, 'color' => '#FFFFFF', 'start_ms' => $a1, 'end_ms' => $traced, 'reveal' => 'fade', 'drawn_by' => null, 'params' => ['yaw_from_deg' => (float) $p['yaw_from_deg'], 'yaw_to_deg' => (float) $p['yaw_to_deg'], 'show_centres' => (bool) $p['show_centres'], 'measure' => $measure]]);
        $b['values']['item:screen'] = $model;
        $b['times']['item:screen'] = $o1;

        if ($drag) {
            $b['values']['item:measure'] = self::item($w, $b, 'surface_events', 'measure', ['target' => $screen, 'kind' => 'measure_mark', 'path' => self::round($local), 'width_m' => 0.002, 'depth_m' => null, 'color' => '#F2C14E', 'start_ms' => $a1, 'end_ms' => $traced, 'reveal' => 'along_path', 'drawn_by' => null, 'params' => []]);
            $b['times']['item:measure'] = $o1;
        }

        self::grip($w, $b, $hand, 'point', $a0, $b['end'], null);
        self::action($w, $b, $screen, $world[0]);
    }

    /**
     * The end of an operate stage in which the limb that did the work leaves it: a finger lifts off the screen and the
     * wrist goes back to rest (screen_gesture), a foot comes off the stand tang and down to the floor (deploy_sidestand).
     * The work ends this long before the stage ends, so the hand or the foot is off what it drew, turned or kicked from
     * the first frame its result is read in. 200 ms (a hand or a foot moved 0.2–0.3 m at 1–1.5 m/s), at most a third of
     * the stage.
     *
     * @param  int  $operate  the length of the operate stage, in ms
     * @return int how long the limb takes to leave, in ms
     */
    private static function leaveMs(int $operate): int
    {
        return min(200, intdiv(max(0, $operate), 3));
    }

    private static function compileWalkTo(array &$w, array &$b): void
    {
        $p = $b['p'];
        $destination = $b['binding']['objects']['destination'];
        [$t0, $t1] = $b['stage']['travel'];
        $point = self::refWorld($w, $destination, $b['start']);
        [$stand, $heading] = self::standPose($w, $destination, $point, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $actor = $b['binding']['actor'];

        if ($p['face'] === 'keep') {
            $heading = self::rootAt($w, $actor, $t0)[1];
        }

        $heading = self::goTo($w, $b, $stand, $heading, $t0, $t1, (float) $p['max_speed_mps']);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        self::action($w, $b, $destination, $point);
    }

    private static function compileObserve(array &$w, array &$b): void
    {
        $p = $b['p'];
        $target = $b['binding']['objects']['target'];
        [$a0, $a1] = $b['stage']['approach'];
        $point = self::add(self::refWorld($w, $target, $b['start']), self::vec($p['look_offset']));
        [$stand, $heading] = self::standPose($w, $target, $point, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $heading = self::goTo($w, $b, $stand, $heading, $a0, $a1, self::WALK_MAX_MPS);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        $actor = $b['binding']['actor'];
        [$root, $was] = self::rootAt($w, $actor, $a0);
        $ahead = self::add(self::add($root, [0.0, 0.93 * self::heightOf($w, $actor), 0.0]), self::scale(Moto3DCoordinates::azimuthToDirection($was), 2.0));
        self::key($w, $b, "effector:{$actor}.head", 'look_at', $a0, $ahead);
        self::key($w, $b, "effector:{$actor}.head", 'look_at', $a1, $point);
        self::key($w, $b, "effector:{$actor}.head", 'look_at', $b['end'], $point);
        self::action($w, $b, $target, $point);
    }

    /** General presentation does not pretend the target is a screen or create screen surface events. */
    private static function compilePresentSubject(array &$w, array &$b): void
    {
        self::compileObserve($w, $b);
        $gesture = $b['p']['gesture'];
        if ($gesture === 'crouch_inspect') {
            return;
        }
        $hand = $b['p']['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        $actor = $b['binding']['actor'];
        $target = $b['binding']['objects']['target'];
        if ($gesture === 'tap') {
            $contact = $b['binding']['objects']['contact'] ?? null;
            if (! is_string($contact)) {
                self::problem($w, $b['about'], 'execution.parameter_invalid', 'Tap requires an explicit contact point; a subject centre is not a contact.', ['path' => $b['about']['path'].'/objects/contact']);

                return;
            }
            $point = self::refWorld($w, $contact, $a1);
            // Engine contacts measure the wrist. This does not certify the rendered palm or individual fingertips.
            self::handKey($w, $b, $hand, $a1, $point);
            self::handKey($w, $b, $hand, $o1, self::refWorld($w, $contact, $o1));
            self::constraint($w, $b, 'touch', 'contact', $o0, $o1, $actor.'.'.$hand, $contact, 'hand_grip', []);
            self::grip($w, $b, $hand, 'open', $a0, $b['end'], null);
        } else {
            [$root, $heading] = self::rootAt($w, $actor, $a1);
            $height = self::heightOf($w, $actor);
            $shoulder = self::shoulder($root, $heading, 'lean', $hand, $height);
            $toward = self::sub(self::refWorld($w, $target, $a1), $shoulder);
            $reach = 0.85 * (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;
            $point = self::add($shoulder, self::scale(self::unit($toward), $reach));
            self::handKey($w, $b, $hand, $a1, $point);
            self::handKey($w, $b, $hand, $o1, $point);
            self::grip($w, $b, $hand, 'point', $a0, $b['end'], null);
        }
        self::handKey($w, $b, $hand, $a0, null);
        self::handKey($w, $b, $hand, $b['end'], null);
    }

    private static function compileSlideObject(array &$w, array &$b): void
    {
        $p = $b['p'];
        $object = $b['binding']['objects']['object'];
        $support = $b['binding']['objects']['support'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [, $o1] = $b['stage']['operate'];
        $hand = $p['hand'];
        $top = self::propPoint($w, $object, 'top') ?? [0.0, 0.0, 0.0];
        $from = self::apply(self::frameAt($w, $object, $b['start']), $top);
        $supportFrame = self::frameAt($w, $support, $b['start']);
        $toLocal = self::vec($p['to']);
        $to = self::add(self::apply($supportFrame, $toLocal), self::rotate(self::frameAt($w, $object, $b['start'])['R'], $top));
        self::standAt($w, $b, $support, self::scale(self::add($from, $to), 0.5), $a0, $a1);
        $palm = self::add([0.0, self::PALM_M, 0.0], self::pushBack($w, $object, self::flat(self::sub($to, $from)), self::frameAt($w, $object, $b['start'])['R']));
        $pushed = $o1 - self::leaveMs($o1 - $g1);
        $workSupport = collect((array) ($w['execution']['constraints'] ?? []))->first(static fn (array $row): bool => ($row['params']['posture'] ?? null) === 'sit_chair' && $row['subject'] === 'character:'.$b['binding']['actor']);
        if ($workSupport !== null) {
            // A seated push releases before the arm's reach is exhausted. The folder then slides on its support;
            // it is never carried by an impossible wrist path across the whole table.
            $root = $workSupport['params']['position'];
            $reach = 0.36 * self::heightOf($w, $b['binding']['actor']);
            $share = 1.0;
            for ($i = 1; $i <= 30; $i++) {
                $v = self::lerp($from, $to, $i / 30);
                if (hypot($v[0] - $root[0], $v[2] - $root[2]) > $reach) {
                    $share = max(1 / 30, ($i - 1) / 30);
                    break;
                }
            }
            $release = $g1 + max(1, (int) round(($pushed - $g1) * $share));
            $releasePoint = self::lerp($from, $to, $share);
            self::handKey($w, $b, $hand, $a0, null);
            self::handKey($w, $b, $hand, $a1, self::add($from, $palm));
            self::handKey($w, $b, $hand, $g1, self::add($from, $palm));
            self::along($w, $b, $hand, [self::add($from, $palm), self::add($releasePoint, $palm)], $g1, $release);
            self::handKey($w, $b, $hand, min($o1, $release + self::leaveMs($o1 - $release)), null);
            self::handKey($w, $b, $hand, $b['end'], null);
            $fromLocal = self::relative($supportFrame, self::frameAt($w, $object, $b['start'])['p']);
            self::mechanism($w, $b, 'slide', $object, 'position', 'linear', [['t_ms' => $g1, 'value' => self::round($fromLocal)], ['t_ms' => $pushed, 'value' => self::round($toLocal)]]);
            self::attach($w, $b, $pushed, $object, $support, ['p' => $toLocal, 'R' => self::rotateFrame($supportFrame, self::frameAt($w, $object, $b['start']))]);
            self::grip($w, $b, $hand, 'flat', $a0, $release, null);
            self::constraint($w, $b, 'palm', 'contact', $a1, $release, $b['binding']['actor'].'.'.$hand, $object, 'hand_grip', []);
            self::constraint($w, $b, 'support', 'support', $g1, $o1, $object, $support, 'mechanical_contact', []);
            self::action($w, $b, $object, $from);
            $b['values']['objects.support'] = $support;

            return;
        }
        self::handKey($w, $b, $hand, $a0, null);
        self::handKey($w, $b, $hand, $a1, self::add($from, $palm));
        self::handKey($w, $b, $hand, $g1, self::add($from, $palm));
        self::along($w, $b, $hand, [self::add($from, $palm), self::add($to, $palm)], $g1, $pushed);
        self::handKey($w, $b, $hand, $o1, null);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::speed($w, $b, 'vật đẩy', self::distance($from, $to), $pushed - $g1, (float) $p['max_speed_mps']);
        self::attach($w, $b, $g1, $object, self::handParent($b, $hand));
        self::attach($w, $b, $pushed, $object, $support, ['p' => $toLocal, 'R' => self::rotateFrame($supportFrame, self::frameAt($w, $object, $b['start']))]);
        self::grip($w, $b, $hand, 'flat', $a0, $b['end'], null);
        self::constraint($w, $b, 'palm', 'contact', $a1, $pushed, $b['binding']['actor'].'.'.$hand, $object, 'hand_grip', []);
        self::constraint($w, $b, 'support', 'support', $g1, $o1, $object, $support, 'mechanical_contact', []);
        self::action($w, $b, $object, $from);
        $b['values']['objects.support'] = $support;
    }

    private static function compileReceiveObject(array &$w, array &$b): void
    {
        $p = $b['p'];
        $object = $b['binding']['objects']['object'];
        $from = $b['binding']['objects']['from'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        $actor = $b['binding']['actor'];
        $frame = self::frameAt($w, $object, $b['start']);
        $centre = self::apply($frame, [0.0, 0.0, 0.0]);
        // Version 2: a catalog prop is approached and held by the centre of its holds, not by its origin (the tip of a
        // pen, the end of a tube, the head of a torque wrench).
        if (($b['behavior']['version'] ?? 1) >= 2 && self::refined($w)) {
            $centre = self::holdCentre($w, $object, $p['hands'] === 'two' ? 'two' : 'one', $b['start']) ?? $centre;
        }
        $supportRef = str_starts_with($from, 'object:') ? $from : $object;
        self::standAt($w, $b, $supportRef, $centre, $a0, $a1);
        [$root, $heading] = self::rootAt($w, $actor, $a1);
        $hold = self::add($root, Moto3DCoordinates::rotateByHeading(self::vec($p['hold_at']), $heading));
        foreach ((array) ($w['execution']['constraints'] ?? []) as $support) {
            if (($support['params']['posture'] ?? null) === 'sit_chair' && $support['subject'] === 'character:'.$actor) {
                $hold[1] = $root[1] + $support['params']['seat_height_m'] + 0.25 * self::heightOf($w, $actor);
            }
        }
        $hands = $p['hands'] === 'two' ? ['hand_l', 'hand_r'] : [$p['hand']];
        $edges = ['hand_l' => self::propPoint($w, $object, 'edge_left') ?? [-0.15, 0.0, 0.0], 'hand_r' => self::propPoint($w, $object, 'edge_right') ?? [0.15, 0.0, 0.0]];
        // Version 2 (execution 1.6.0): a catalog prop is taken at its own fitted hold, never at a point beside it.
        $holds = [];
        foreach ($hands as $hand) {
            $held = ($b['behavior']['version'] ?? 1) >= 2 ? self::propHold($w, $b, $object, $hand, $p['hands'] === 'two' ? 'two' : 'one', $b['start'], $a1) : null;
            if ($held === false) {
                return;
            }
            $holds[$hand] = $held;
        }

        foreach ($hands as $hand) {
            $edge = $holds[$hand] !== null ? $holds[$hand]['world'] : self::apply($frame, $edges[$hand]);
            self::handKey($w, $b, $hand, $a0, null);
            self::handKey($w, $b, $hand, $a1, $edge);
            self::handKey($w, $b, $hand, $g1, $edge);
            self::handKey($w, $b, $hand, $b['end'], self::add($hold, self::sub($edge, $centre)));
            // A fitted hold closes the fingers as the hand arrives, not while it is still reaching.
            self::grip($w, $b, $hand, $holds[$hand]['hold']['grip'] ?? 'pinch', $holds[$hand] !== null && self::refined($w) ? max($a0, $a1 - self::GRIP_BLEND_MS) : $a0, $b['end'], $object, null, $holds[$hand]['hold'] ?? null);
        }

        self::attach($w, $b, $g1, $object, self::handParent($b, $p['hands'] === 'two' ? 'hand_r' : $p['hand']));

        if (count($hands) === 2) {
            self::constraint($w, $b, 'hold', 'two_hand_hold', $g1, $b['end'], $object, null, 'two_hand_hold', []);
        }

        if (str_starts_with($from, 'character:')) {
            self::constraint($w, $b, 'handover', 'handover', $a1, $g1, $object, $from, 'hand_grip', []);
        }

        self::action($w, $b, $object, $centre);
        $b['values']['actor.hand'] = $actor.'.'.($p['hands'] === 'two' ? 'hand_r' : $p['hand']);
    }

    private static function compileRollSheet(array &$w, array &$b): void
    {
        $p = $b['p'];
        $sheet = $b['binding']['objects']['sheet'];
        $rollers = $b['binding']['objects']['rollers'];
        $machine = $b['binding']['objects']['machine'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [, $o1] = $b['stage']['operate'];
        $nip = self::apply(self::frameAt($w, $rollers, $b['start']), [0.0, 0.0, 0.0]);
        self::standAt($w, $b, $machine, $nip, $a0, $a1);
        $sheetState = $w['tool'][$sheet];
        $parentFrame = self::frameAt($w, $sheetState['parent'], $b['start']);
        $feed = self::unit(self::rotate(self::frameAt($w, $rollers, $b['start'])['R'], [1.0, 0.0, 0.0]));
        $feedLocal = self::rotate(self::transpose($parentFrame['R']), $feed);
        $origin = $sheetState['local']['p'];
        $passes = (int) $p['passes'];
        $travel = (float) $p['travel_m'];
        $rolled = $o1 - self::leaveMs($o1 - $g1);
        $span = $rolled - $g1;
        $edges = ['hand_l' => self::propPoint($w, $sheet, 'edge_left') ?? [-0.3, 0.0, 0.0], 'hand_r' => self::propPoint($w, $sheet, 'edge_right') ?? [0.3, 0.0, 0.0]];
        $positions = [];
        $spin = [];
        $progress = [];
        $count = 2 * $passes;

        for ($k = 0; $k <= $count; $k++) {
            $t = $g1 + (int) round($span * $k / $count);
            $offset = $k % 2 === 1 ? $travel : 0.0;
            $positions[] = ['t_ms' => $t, 'value' => self::round(self::add($origin, self::scale($feedLocal, $offset)))];
            $spin[] = ['t_ms' => $t, 'value' => round(($k % 2 === 1 ? $travel : 0.0) / 0.1 * 180 / M_PI, 4)];
            $progress[] = ['t_ms' => $t, 'progress' => round($k / $count, 6)];
        }

        self::mechanism($w, $b, 'feed', $sheet, 'position', 'linear', $positions);
        self::mechanism($w, $b, 'upper', $rollers, 'joint:upper_spin', 'linear', $spin);
        self::mechanism($w, $b, 'lower', $rollers, 'joint:lower_spin', 'linear', array_map(static fn (array $key): array => ['t_ms' => $key['t_ms'], 'value' => round(-$key['value'] * 0.1 / 0.04, 4)], $spin));
        self::item($w, $b, 'deformations', 'curve', ['target' => $sheet, 'kind' => 'sheet_curve', 'params' => ['axis' => $p['axis'], 'radius_m' => (float) $p['radius_m'], 'direction' => (int) $p['direction']], 'keys' => $progress, 'writes' => "deformation:{$sheet}"]);

        foreach (['hand_l', 'hand_r'] as $hand) {
            self::handKey($w, $b, $hand, $a0, null);
            $edge = [0.0, 0.0, 0.0];
            $centre = [0.0, 0.0, 0.0];

            foreach (array_merge([['t_ms' => $a1, 'value' => $origin]], $positions) as $key) {
                $frame = ['p' => self::apply($parentFrame, self::vec($key['value'])), 'R' => self::mul($parentFrame['R'], $sheetState['local']['R'])];
                $edge = self::apply($frame, $edges[$hand]);
                $centre = $frame['p'];
                self::handKey($w, $b, $hand, $key['t_ms'], self::add($edge, [0.0, 0.02, 0.0]));
            }

            $outward = self::flat(self::sub($edge, $centre));
            $off = self::add(self::add($edge, self::distance($outward, [0.0, 0.0, 0.0]) < 1e-9 ? [0.0, 0.0, 0.0] : self::scale(self::unit($outward), self::LEAVE_OUT_M)), [0.0, -self::LEAVE_DROP_M, 0.0]);
            self::handKey($w, $b, $hand, $o1, $off);
            self::handKey($w, $b, $hand, $b['end'], null);
            self::grip($w, $b, $hand, 'pinch', $a0, $b['end'], $sheet);
        }

        self::speed($w, $b, 'tấm kim loại qua máy lăn', 2 * $passes * $travel, $span, (float) $p['feed_max_speed_mps']);
        self::constraint($w, $b, 'hold', 'two_hand_hold', $g1, $rolled, $sheet, null, 'two_hand_hold', []);
        self::constraint($w, $b, 'nip', 'contact', $g1, $o1, $sheet, $rollers, 'mechanical_contact', []);
        self::action($w, $b, $sheet, $nip);
    }

    private static function compileMachineGroove(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $tool = $objects['tool'];
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        $hand = $p['hand'];
        $targets = array_values(array_filter([1 => $objects['target_1'] ?? null, 2 => $objects['target_2'] ?? null]));
        $toolFrame = self::frameAt($w, $tool, $b['start']);
        $scale = (float) $w['tool'][$tool]['scale'];
        $prop = (string) $w['resources'][$tool]['prop_id'];
        $tipRest = Moto3DPropCatalog::propPoints($prop, $scale)['tip']['position'] ?? [0.0, 0.0, 0.0];
        $grip = Moto3DPropCatalog::propPoints($prop, $scale)['handwheel_grip']['position'] ?? [0.0, 0.0, 0.0];
        self::standAt($w, $b, $objects['machine'], self::apply($toolFrame, $grip), $a0, $a1);
        $span = $o1 - $o0;
        $keys = ['carriage' => [], 'cross' => [], 'handwheel' => []];
        $total = 0.0;
        $gaps = count($targets);
        $transfer = (int) round(self::GROOVE_TRANSFER_SHARE * $span / max(1, $gaps));
        $cut = ($span - $gaps * $transfer) / max(1, count($targets));
        $windows = [];

        foreach ($targets as $n => $target) {
            $k = $n + 1;
            $from = $o0 + (int) round($n * ($cut + $transfer));
            $frame = self::frameAt($w, $target, $b['start']);
            $normal = self::unit(self::vec($p["face_normal_{$k}"]));
            $u = self::grooveRadial($frame, $normal, self::apply($toolFrame, self::vec($tipRest)));
            $face = self::scale($normal, self::faceDepth($w, $target, $normal));
            $local = [self::add($face, self::scale($u, (float) $p["radius_from_{$k}_m"])), self::add($face, self::scale($u, (float) $p["radius_to_{$k}_m"]))];
            $to = $from + (int) round($cut);
            $windows[] = [$target, $from, $to];
            $world = array_map(static fn (array $point): array => self::apply($frame, $point), $local);
            $total += self::length($world);

            foreach ([[$from, $world[0]], [$to, $world[1]]] as [$t, $point]) {
                $d = self::sub(self::rotate(self::transpose($toolFrame['R']), self::sub($point, $toolFrame['p'])), $tipRest);
                $keys['carriage'][] = ['t_ms' => $t, 'value' => round($d[0], 6)];
                $keys['cross'][] = ['t_ms' => $t, 'value' => round(-$d[2], 6)];
                $keys['handwheel'][] = ['t_ms' => $t, 'value' => round(-$d[2] / 0.01 * 360, 4)];

                if (abs($d[1]) > (float) Moto3DTolerances::get('tool_tip')['max_gap_m'] || abs($d[0]) > 0.4 || -$d[2] < -0.05 || -$d[2] > 0.2) {
                    self::problem($w, $b['about'], 'execution.contact_lost', "đầu dao {$tool} không tới được rãnh của {$target}: lệch cao ".round($d[1], 4).' m, bàn trượt '.round($d[0], 3).' m (−0,4…0,4), dao ngang '.round(-$d[2], 3).' m (−0,05…0,2) — đặt lại đạo cụ hoặc chi tiết trên máy.', ['t_ms' => $t, 'expected' => ['height_m' => 0, 'max_gap_m' => (float) Moto3DTolerances::get('tool_tip')['max_gap_m'], 'carriage_m' => [-0.4, 0.4], 'cross_m' => [-0.05, 0.2]], 'actual' => ['height_m' => round($d[1], 4), 'carriage_m' => round($d[0], 4), 'cross_m' => round(-$d[2], 4)], 'contact_required' => true, 'constraint_id' => null, 'tolerance' => 'tool_tip']);
                }
            }

            $b['values']["item:groove_{$k}"] = self::item($w, $b, 'surface_events', "groove_{$k}", ['target' => $target, 'kind' => 'groove', 'path' => self::round($local), 'width_m' => 0.0008, 'depth_m' => (float) $p['depth_m'], 'color' => '#C8CCD2', 'start_ms' => $from, 'end_ms' => $to, 'reveal' => 'along_path', 'drawn_by' => $tool, 'params' => ['rings' => (int) $p["rings_{$k}"]]]);
            $b['times']["item:groove_{$k}"] = $to;
        }

        $dedupe = static function (array $list): array {
            $out = [];

            foreach ($list as $key) {
                $out[$key['t_ms']] = $key;
            }

            ksort($out);

            return array_values($out);
        };
        if ($o1 > (int) end($keys['carriage'])['t_ms']) {
            $carriage = (float) end($keys['carriage'])['value'];
            $cross = max(-0.05, (float) end($keys['cross'])['value'] - self::GROOVE_BACK_OFF_M[1]);
            $keys['carriage'][] = ['t_ms' => $o1, 'value' => round($carriage + ($carriage + self::GROOVE_BACK_OFF_M[0] <= 0.4 ? 1 : -1) * self::GROOVE_BACK_OFF_M[0], 6)];
            $keys['cross'][] = ['t_ms' => $o1, 'value' => round($cross, 6)];
            $keys['handwheel'][] = ['t_ms' => $o1, 'value' => round(-$cross / 0.01 * 360, 4)];
        }

        foreach (['carriage', 'cross', 'handwheel'] as $joint) {
            self::mechanism($w, $b, $joint, $tool, "joint:{$joint}", 'linear', $dedupe($keys[$joint]));
        }

        if (is_string($objects['chuck'] ?? null)) {
            self::mechanism($w, $b, 'spin', $objects['chuck'], 'joint:spin', 'linear', [['t_ms' => $a1, 'value' => 0], ['t_ms' => $b['end'], 'value' => round(720 * ($b['end'] - $a1) / 1000, 4)]]);
        }

        self::handKey($w, $b, $hand, $a0, null);

        foreach ($dedupe($keys['carriage']) as $i => $key) {
            $joints = ['carriage' => $key['value'], 'cross' => $dedupe($keys['cross'])[$i]['value'], 'handwheel' => $dedupe($keys['handwheel'])[$i]['value']];
            $wheel = Moto3DPropCatalog::propPoints($prop, $scale, $joints)['handwheel_grip']['position'] ?? $grip;
            self::handKey($w, $b, $hand, $key['t_ms'] === $o0 ? $a1 : $key['t_ms'], self::apply($toolFrame, $wheel));

            if ($key['t_ms'] === $o0) {
                self::handKey($w, $b, $hand, $o0, self::apply($toolFrame, $wheel));
            }
        }

        self::handKey($w, $b, $hand, $b['end'], null);
        self::speed($w, $b, 'đầu dao', $total, (int) round($span - $gaps * $transfer), (float) $p['feed_max_speed_mps']);
        self::grip($w, $b, $hand, 'power', $a0, $b['end'], $tool);

        foreach ($windows as $n => [$target, $from, $to]) {
            self::constraint($w, $b, $n === 0 ? 'tip' : 'tip_'.($n + 1), 'contact', $from, $to, $tool, $target, 'tool_tip', ['point' => 'tool_tip']);
        }
        self::action($w, $b, $tool, self::apply($toolFrame, $grip));
    }

    /**
     * How far the face a direction points out of lies from the origin of a part, in its own frame: the support of the
     * box of its design extent along the direction (the frame of a part is the centre of its extent; +X is the design
     * Y, +Y the design Z, +Z the design X), so a groove is cut on the face of the plate, not through its middle. A prop
     * target has no extent of the design: 0, its origin.
     *
     * @param  list<float>  $normal  a unit direction in the frame of the target
     */
    private static function faceDepth(array $w, string $target, array $normal): float
    {
        $box = str_starts_with($target, 'part:') ? ($w['parts'][substr($target, 5)]['extent_mm'] ?? null) : null;

        if (! is_array($box)) {
            return 0.0;
        }

        $half = [((float) $box['y_max'] - (float) $box['y_min']) / 2000, ((float) $box['z_max'] - (float) $box['z_min']) / 2000, ((float) $box['x_to'] - (float) $box['x_from']) / 2000];

        return abs($normal[0]) * $half[0] + abs($normal[1]) * $half[1] + abs($normal[2]) * $half[2];
    }

    /**
     * Where a plug meets the part it goes into: a socket inside the box of the design extent of its part (a mount point
     * of the design, such as the bracket of a module at its middle) is carried back along the insert axis to the face of
     * that box the plug enters through, so the body of the plug stays outside the part; a socket on or outside the box,
     * or one whose frame is not a part with an extent, is used as it is.
     *
     * @param  array{p: list<float>, R: list<list<float>>}  $frame  the frame the socket is placed in
     * @param  list<float>  $point  the socket, world
     * @param  list<float>  $insert  the insert axis in that frame
     * @return list<float> the seat of the plug face, world
     */
    private static function entryFace(array $w, string $socket, array $frame, array $point, array $insert): array
    {
        $ref = self::frameOf($w, $socket);
        $box = str_starts_with($ref, 'part:') ? ($w['parts'][substr($ref, 5)]['extent_mm'] ?? null) : null;

        if (! is_array($box) || self::distance($insert, [0.0, 0.0, 0.0]) < 1e-9) {
            return $point;
        }

        $half = [((float) $box['y_max'] - (float) $box['y_min']) / 2000, ((float) $box['z_max'] - (float) $box['z_min']) / 2000, ((float) $box['x_to'] - (float) $box['x_from']) / 2000];
        $local = self::rotate(self::transpose($frame['R']), self::sub($point, $frame['p']));
        $axis = self::unit($insert);
        $back = INF;

        for ($k = 0; $k < 3; $k++) {
            if (abs($local[$k]) > $half[$k]) {
                return $point;
            }

            if (abs($axis[$k]) > 1e-9) {
                $back = min($back, ($local[$k] + ($axis[$k] > 0 ? $half[$k] : -$half[$k])) / $axis[$k]);
            }
        }

        return self::apply($frame, self::sub($local, self::scale($axis, $back)));
    }

    /**
     * The radial line of a face the lathe tool feeds along, in the frame of the target: the line of the face square to
     * the normal and to up (to X for a face that looks up or down), at the height of the axis, on the side of the axis
     * the tip of the tool at rest is on — the rings are whole circles, so only the feed needs a side, the one the tool
     * comes from.
     *
     * @param  array{p: list<float>, R: list<list<float>>}  $frame  the frame of the target
     * @param  list<float>  $normal  the unit normal of the face, in that frame
     * @param  list<float>  $tip  the tip of the tool at rest, world
     * @return list<float>
     */
    private static function grooveRadial(array $frame, array $normal, array $tip): array
    {
        $line = self::unit(self::cross($normal, abs($normal[1]) > 0.9 ? [1.0, 0.0, 0.0] : [0.0, 1.0, 0.0]));
        $toward = self::rotate(self::transpose($frame['R']), self::sub($tip, $frame['p']));

        return self::dot($toward, $line) < 0 ? self::scale($line, -1.0) : $line;
    }

    private static function compileBendTube(array &$w, array &$b): void
    {
        $p = $b['p'];
        $tube = $b['binding']['objects']['tube'];
        $die = $b['binding']['objects']['die'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [, $o1] = $b['stage']['operate'];
        $dieFrame = self::frameAt($w, $die, $b['start']);
        $tubeFrame = self::frameAt($w, $tube, $b['start']);
        $prop = (string) $w['resources'][$die]['prop_id'];
        $scale = (float) $w['tool'][$die]['scale'];
        $lever = static fn (float $angle): array => self::apply($dieFrame, Moto3DPropCatalog::propPoints($prop, $scale, ['die_angle' => $angle])['lever_grip']['position'] ?? [0.0, 0.0, 0.0]);
        $angle = (float) $p['angle_deg'];
        self::standAt($w, $b, $b['binding']['objects']['former'], $lever(0.0), $a0, $a1);
        [$stance, $facing] = self::rootAt($w, $b['binding']['actor'], $a1);
        $hold = self::apply($tubeFrame, self::propPoint($w, $tube, 'grip_start') ?? [0.1, 0.0, 0.0]);
        $height = self::heightOf($w, (string) $b['binding']['actor']);
        $steady = self::distance($hold, self::shoulder($stance, $facing, 'lean', 'hand_l', $height)) <= (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;
        $samples = max(2, (int) ceil(($o1 - $g1) / self::SAMPLE_MS));
        self::handKey($w, $b, 'hand_r', $a0, null);
        self::handKey($w, $b, 'hand_r', $a1, $lever(0.0));
        self::handKey($w, $b, 'hand_l', $a0, null);
        self::handKey($w, $b, 'hand_l', $a1, $steady ? $hold : null);
        $dieKeys = [];
        $progress = [];

        for ($k = 0; $k <= $samples; $k++) {
            $t = $g1 + (int) round(($o1 - $g1) * $k / $samples);
            $share = self::smooth($k / $samples);
            self::handKey($w, $b, 'hand_r', $t, $lever($angle * $share));
            self::rootKey($w, $b, $t, self::add($stance, self::flat(self::sub($lever($angle * $share), $lever(0.0)))), $facing);
            $dieKeys[] = ['t_ms' => $t, 'value' => round($angle * $share, 4)];
            $progress[] = ['t_ms' => $t, 'progress' => round($share, 6)];
        }

        self::rootKey($w, $b, $b['end'], self::add($stance, self::flat(self::sub($lever($angle), $lever(0.0)))), $facing);
        self::speed($w, $b, 'đi theo cần uốn', self::distance(self::flat($lever(0.0)), self::flat($lever($angle))), $o1 - $g1, self::WALK_MAX_MPS);
        self::handKey($w, $b, 'hand_l', $g1, $steady ? $hold : null);
        self::handKey($w, $b, 'hand_l', $o1, null);
        self::handKey($w, $b, 'hand_r', $b['end'], null);
        self::handKey($w, $b, 'hand_l', $b['end'], null);
        self::mechanism($w, $b, 'die', $die, 'joint:die_angle', 'linear', $dieKeys);
        self::item($w, $b, 'deformations', 'bend', ['target' => $tube, 'kind' => 'tube_bend', 'params' => ['bend_start_m' => (float) $p['bend_start_m'], 'radius_m' => (float) $p['radius_m'], 'angle_deg' => $angle, 'plane_normal' => self::round(self::vec($p['plane_normal']))], 'keys' => $progress, 'writes' => "deformation:{$tube}"]);
        self::grip($w, $b, 'hand_r', 'power', $a0, $b['end'], $die);
        self::grip($w, $b, 'hand_l', $steady ? 'cylinder' : 'relaxed', $a0, $steady ? $g1 : $b['end'], $steady ? $tube : null);
        self::constraint($w, $b, 'die', 'contact', $g1, $o1, $tube, $die, 'mechanical_contact', []);
        self::action($w, $b, $tube, $lever(0.0));
    }

    private static function compileLiftTransfer(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $load = $objects['load'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [$o0, $o1] = $b['stage']['operate'];
        $fromTop = self::refWorld($w, $objects['from'], $b['start']);
        $toFrame = self::frameAt($w, $objects['to'], $b['start']);
        $toTop = self::refWorld($w, $objects['to'], $b['start']);
        $loadFrame = self::frameAt($w, $load, $b['start']);
        $start = $loadFrame['p'];
        $end = self::add($toTop, self::rotate($toFrame['R'], self::vec($p['to_at'])));
        $end[1] = $toTop[1] + ($start[1] - $fromTop[1]);
        $lift = [0.0, (float) $p['lift_m'], 0.0];
        $route = [[$g1, $start], [$o0 + (int) round(0.2 * ($o1 - $o0)), self::add($start, $lift)], [$o0 + (int) round(0.8 * ($o1 - $o0)), self::add($end, $lift)], [$o1, $end]];
        $grips = [$objects['grip_1'], $objects['grip_2']];
        $gripLocal = array_map(static fn (string $ref): array => self::relative($loadFrame, self::refWorld($w, $ref, $b['start'])), $grips);
        $centre = self::scale(self::add(self::refWorld($w, $grips[0], $b['start']), self::refWorld($w, $grips[1], $b['start'])), 0.5);
        self::standAt($w, $b, $load, $centre, $a0, $a1);
        $actor = $b['binding']['actor'];
        [$root, $heading] = self::rootAt($w, $actor, $a1);
        $offset = self::sub($root, $start);
        $sides = self::handSides($root, $heading, array_map(static fn (array $local): array => self::apply($loadFrame, $local), $gripLocal));

        foreach ([0, 1] as $i) {
            self::handKey($w, $b, $sides[$i], $a0, null);
            self::handKey($w, $b, $sides[$i], $a1, self::apply($loadFrame, $gripLocal[$i]));
        }

        foreach ($route as [$t, $position]) {
            $frame = ['p' => $position, 'R' => $loadFrame['R']];

            foreach ([0, 1] as $i) {
                self::handKey($w, $b, $sides[$i], $t, self::apply($frame, $gripLocal[$i]));
            }

            self::rootKey($w, $b, $t, self::flat(self::add($position, $offset)), $heading);

            if ($load === 'vehicle') {
                self::key($w, $b, 'vehicle', 'position', $t, $position);
            }
        }

        foreach ([0, 1] as $i) {
            self::handKey($w, $b, $sides[$i], $b['end'], null);
            self::grip($w, $b, $sides[$i], 'power', $a0, $b['end'], $load);
        }

        self::rootKey($w, $b, $b['end'], self::flat(self::add($end, $offset)), $heading);

        if ($load === 'vehicle') {
            $w['vehicle']['position'] = $end;
        } else {
            self::attach($w, $b, $g1, $load, self::handParent($b, $sides[1]));
            self::attach($w, $b, $o1, $load, $objects['to']);
        }

        $carry = self::distance(self::flat($start), self::flat($end));
        self::speed($w, $b, 'vật nhấc', $carry, (int) round(0.6 * ($o1 - $o0)), (float) $p['max_carry_speed_mps']);
        self::constraint($w, $b, 'hold', 'two_hand_hold', $g1, $o1, $load, null, 'two_hand_hold', []);
        self::constraint($w, $b, 'on_from', 'support', $b['start'], $g1, $load, $objects['from'], 'mechanical_contact', []);
        self::constraint($w, $b, 'on_to', 'support', $o1, $b['end'], $load, $objects['to'], 'mechanical_contact', []);
        self::action($w, $b, $load, $centre);
    }

    private static function compileFasten(array &$w, array &$b): void
    {
        $p = $b['p'];
        if (($b['behavior']['version'] ?? 1) >= 2 && self::dot(self::vec($p['axis']), self::vec($p['axis'])) < 1e-12) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', 'Trục siết phải có ít nhất một thành phần khác 0 (ví dụ [0, 1, 0]).', ['path' => $b['about']['path'].'/parameters/axis']);

            return;
        }
        $objects = $b['binding']['objects'];
        $tool = $objects['tool'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        [$f0, $f1] = $b['stage']['finish'];
        $target = $objects['target'];
        $point = is_string($objects['fastener'] ?? null) ? self::refWorld($w, $objects['fastener'], $b['start']) : self::refWorld($w, $target, $b['start']);
        $axis = self::unit(self::rotate(self::frameAt($w, self::frameOf($w, $target), $b['start'])['R'], self::vec($p['axis'])));
        $workStand = self::standPose($w, $target, $point, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $taken = self::needInHand($w, $b, $tool, $hand, 'tool', $workStand);
        $marker = $objects['marker'] ?? null;
        $surface = $objects['mark_surface'] ?? null;
        $markTaken = is_string($marker) && is_string($surface) ? self::needInHand($w, $b, $marker, $p['mark_hand'], 'marker', $workStand) : null;
        $a0 = $b['held'] || ! isset($b['stage']['grasp']) ? $b['start'] : $a0;
        self::standAt($w, $b, $target, $point, $a0, $a1);
        $v = self::cross($axis, self::unit(self::cross($axis, abs($axis[1]) > 0.9 ? [1.0, 0.0, 0.0] : [0.0, 1.0, 0.0])));
        self::toolPath($w, $b, $tool, $hand, [[$a0, $taken['tip'] ?? null], [$a1, $point]]);
        $strokes = max(1, (int) round((float) $p['turns'] * 2));
        $samples = max(2, min(4 * $strokes, (int) floor(($o1 - $o0) / self::SAMPLE_MS)));
        $turnKeys = [];

        for ($k = 0; $k <= $samples; $k++) {
            $t = $o0 + (int) round(($o1 - $o0) * $k / $samples);
            self::toolPath($w, $b, $tool, $hand, [[$t, $point]]);
            $turnKeys[] = ['t_ms' => $t, 'value' => round(360 * (float) $p['turns'] * $k / $samples, 4)];
        }

        if (is_string($objects['fastener'] ?? null)) {
            self::mechanism($w, $b, 'turn', $objects['fastener'], 'joint:turn', 'linear', $turnKeys);
        }

        self::toolPath($w, $b, $tool, $hand, [[(int) round($f0 + 0.5 * ($f1 - $f0)), self::add($point, self::scale($axis, 0.05))], [$b['end'], null]]);
        if (($b['behavior']['version'] ?? 1) >= 2) {
            self::turnFasteningTool($w, $b, $tool, $hand, $point, $axis, $a0, $a1, $o0, $o1, $f0, $f1);
        }
        // Version 4 (execution 1.6.0): a driver or torque wrench is held at its fitted hold; the hex key keeps its strokes.
        $toolHold = ($b['behavior']['version'] ?? 1) >= 4 && ! isset($b['tool_strokes']['hand_rotations']) ? self::propHold($w, $b, $tool, $hand, 'one', $b['start'], $b['start'], false) : null;
        self::grip($w, $b, $hand, is_array($toolHold) ? $toolHold['hold']['grip'] : self::propGrip($w, $tool, 'key'), $taken['at'] ?? $b['start'], $b['end'], $tool, $b['tool_strokes']['hand_rotations'] ?? null, is_array($toolHold) ? $toolHold['hold'] : null);
        $contacts = $b['tool_strokes']['contacts'] ?? [[$a1, $o1]];
        foreach ($contacts as $index => [$start, $end]) {
            self::constraint($w, $b, $index === 0 ? 'tip' : 'tip_'.($index + 1), 'contact', $start, $end, $tool, is_string($objects['fastener'] ?? null) ? $objects['fastener'] : $target, 'tool_tip', ['point' => 'tool_tip']);
        }

        if (is_string($marker) !== is_string($surface)) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', 'dấu kiểm cần cả vai marker (bút sơn) và vai mark_surface (part nhận dấu).', ['path' => $b['about']['path'].'/objects']);
        } elseif (is_string($marker) && is_string($surface)) {
            $markHand = $p['mark_hand'];
            $half = self::scale($v, (float) $p['mark_length_m'] / 2);
            $worldMark = [self::sub($point, $half), self::add($point, $half)];
            $frame = self::frameAt($w, $surface, $b['start']);
            $local = array_map(static fn (array $q): array => self::relative($frame, $q), $worldMark);
            $lift = self::scale($axis, 0.02);
            self::toolPath($w, $b, $marker, $markHand, [[$markTaken === null ? $b['start'] : $a0, $markTaken['tip'] ?? null], [$o1, self::add($worldMark[0], $lift)], [$f0, $worldMark[0]]]);
            self::toolAlong($w, $b, $marker, $markHand, $worldMark, $f0, $f1);
            self::toolPath($w, $b, $marker, $markHand, [[$b['end'], null]]);
            $b['values']['item:torque_mark'] = self::item($w, $b, 'surface_events', 'torque_mark', ['target' => $surface, 'kind' => 'torque_mark', 'path' => self::round($local), 'width_m' => 0.003, 'depth_m' => null, 'color' => '#E8D44D', 'start_ms' => $f0, 'end_ms' => $f1, 'reveal' => 'along_path', 'drawn_by' => $marker, 'params' => []]);
            $b['times']['item:torque_mark'] = $f1;
            $markHold = ($b['behavior']['version'] ?? 1) >= 4 ? self::propHold($w, $b, $marker, $markHand, 'one', $b['start'], $b['start'], false) : null;
            self::grip($w, $b, $markHand, is_array($markHold) ? $markHold['hold']['grip'] : 'pen', $markTaken['at'] ?? $b['start'], $b['end'], $marker, null, is_array($markHold) ? $markHold['hold'] : null);
            self::constraint($w, $b, 'mark_tip', 'contact', $f0, $f1, $marker, $surface, 'tool_tip', ['point' => 'tool_tip']);
        }

        self::action($w, $b, $tool, $point);
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $point[1] - self::floor($w));
    }

    private static function compileFitPart(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [$t0, $t1] = $b['stage']['travel'];
        [$o0, $o1] = $b['stage']['operate'];
        $pairs = [[$objects['part'], $objects['mount'], $p['hand']]];

        if (is_string($objects['part_2'] ?? null)) {
            if (! is_string($objects['mount_2'] ?? null) || $p['hand_2'] === $p['hand']) {
                self::problem($w, $b['about'], 'execution.parameter_invalid', 'part_2 cần vai mount_2 và hand_2 khác hand.', ['path' => $b['about']['path'].'/objects']);

                return;
            }

            $pairs[] = [$objects['part_2'], $objects['mount_2'], $p['hand_2']];
        }

        $actor = $b['binding']['actor'];

        if ($b['held']) {
            foreach ($pairs as $n => $pair) {
                $pairs[$n][2] = (string) self::holdingHand($w, $actor, $pair[0]);
            }

            if (count($pairs) === 2 && $pairs[0][2] === $pairs[1][2]) {
                self::problem($w, $b['about'], 'execution.parameter_invalid', 'part và part_2 đã cầm sẵn trong cùng một tay '.$pairs[0][2].' — mỗi chi tiết cần một tay để lắp.', ['path' => $b['about']['path'].'/objects', 'actual' => $pairs[0][2]]);

                return;
            }
        }

        $picks = array_map(static fn (array $pair): array => self::partCentre($w, $pair[0], $b['start']), $pairs);
        $pick = count($picks) === 1 ? $picks[0] : self::scale(self::add($picks[0], $picks[1]), 0.5);
        $mountPoint = self::refWorld($w, $pairs[0][1], $b['start']);
        $carryFrom = $b['held'] ? $b['start'] : $t0;

        if (! $b['held']) {
            [$pickStand, $pickHeading] = self::pickPose($w, $pick, $mountPoint);
            self::goTo($w, $b, $pickStand, $pickHeading, $a0, $a1, self::WALK_MAX_MPS);
        }

        [$stand, $heading] = self::standPose($w, $pairs[0][1], $mountPoint, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $heading = self::goTo($w, $b, $stand, $heading, $carryFrom, $t1, (float) $p['max_carry_speed_mps'], 'mang chi tiết');
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        $contacts = [];

        foreach ($pairs as $n => [$part, $mount, $hand]) {
            $seat = count($pairs) === 1 ? $o1 : $o0 + (int) round(($o1 - $o0) * ($n + 1) / 2);

            if ($b['held']) {
                self::handKey($w, $b, $hand, $b['start'], self::frameAt($w, self::handParent($b, $hand), $b['start'])['p']);
            } else {
                self::handKey($w, $b, $hand, $a0, null);
                self::handKey($w, $b, $hand, $a1, $picks[$n]);
                self::handKey($w, $b, $hand, $g1, $picks[$n]);
                self::attach($w, $b, $g1, $part, self::handParent($b, $hand));
            }

            $parent = self::mountParent($w, $mount);
            $rest = self::restLocal($w, substr($part, 5), $parent);
            $landing = $rest !== null ? self::compose(self::frameAt($w, $parent, $seat), $rest)['p'] : self::refWorld($w, $mount, $seat);
            $toward = self::flat(self::sub($stand, $landing));
            $near = self::add($landing, self::scale(self::distance($toward, [0.0, 0.0, 0.0]) < 1e-9 ? [0.0, 1.0, 0.0] : self::unit($toward), (float) $p['approach_offset_m']));
            self::handKey($w, $b, $hand, $t1, self::holdingWrists($w, $actor, $part, $near, $t1)[0]);
            self::handKey($w, $b, $hand, $seat, self::holdingWrists($w, $actor, $part, $landing, $seat)[0]);
            self::handKey($w, $b, $hand, $b['end'], null);
            self::attach($w, $b, $seat, $part, $parent, $rest);
            $contacts[] = ['effector' => $actor.'.'.$hand, 'anchor' => self::placeAnchor($w, substr($part, 5), $mount), 't_ms' => $carryFrom, 'release_ms' => $seat];
            self::grip($w, $b, $hand, 'pinch', $a0, $b['end'], $part);
            self::constraint($w, $b, 'seat_'.($n + 1), 'contact', $seat, $b['end'], $part, $mount, 'mechanical_contact', []);
            $b['values']['parent:mount'.($n === 0 ? '' : '_2')] = $parent;
            $b['times']['part:'.$n] = $seat;
        }

        self::speed($w, $b, 'tầm với hai tay', count($picks) === 2 ? self::distance($picks[0], $picks[1]) : 0.0, 1000, 0.6, 'khoảng cách giữa hai chi tiết cầm cùng lúc', 'm');
        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']];
        $action['contacts'] = array_values(array_filter($contacts, static fn (array $contact): bool => $contact['anchor'] !== null));
        self::action($w, $b, $pairs[0][0], $mountPoint);
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $mountPoint[1] - self::floor($w));
    }

    private static function compileWipeSurface(array &$w, array &$b): void
    {
        $p = $b['p'];
        $surface = $b['binding']['objects']['surface'];
        $tool = $b['binding']['objects']['tool'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $o1] = $b['stage']['operate'];
        $frame = self::frameAt($w, $surface, $b['start']);
        $normal = self::unit(self::rotate($frame['R'], self::vec($p['normal'])));
        $path = array_map(static fn (array $point): array => self::apply($frame, self::vec($point)), $p['path']);
        $passes = (int) $p['passes'];
        $route = $path;

        for ($k = 1; $k < $passes; $k++) {
            $route = [...$route, ...array_slice($k % 2 === 1 ? array_reverse($path) : $path, 1)];
        }

        $taken = self::needInHand($w, $b, $tool, $hand, 'tool', self::standPose($w, $surface, $path[0], (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']));
        $a0 = $b['held'] || ! isset($b['stage']['grasp']) ? $b['start'] : $a0;
        self::standAt($w, $b, $surface, $path[0], $a0, self::arrival($w, $b, $surface, $path[0], $a0, $a1));
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $path[0][1] - self::floor($w));
        self::toolPath($w, $b, $tool, $hand, [[$a0, $taken['tip'] ?? null], [self::approachAt($w, $b, $hand, self::add($path[0], self::scale($normal, 0.05)), $a0, $a1), self::add($path[0], self::scale($normal, 0.05))], [$a1, $path[0]]]);
        self::toolAlong($w, $b, $tool, $hand, $route, $a1, $o1);
        self::toolPath($w, $b, $tool, $hand, [[(int) round($o1 + 0.3 * ($b['end'] - $o1)), self::add($route[count($route) - 1], self::scale($normal, 0.05))], [$b['end'], null]]);
        self::speed($w, $b, 'khăn lau', self::length($route), $o1 - $a1, (float) $p['max_speed_mps']);
        $b['values']['item:sheen'] = self::item($w, $b, 'surface_events', 'sheen', ['target' => $surface, 'kind' => 'wipe_sheen', 'path' => self::round($p['path']), 'width_m' => (float) $p['width_m'], 'depth_m' => null, 'color' => '#F4F6FA', 'start_ms' => $a1, 'end_ms' => $o1, 'reveal' => 'along_path', 'drawn_by' => $tool, 'params' => []]);
        $b['times']['item:sheen'] = $o1;
        self::grip($w, $b, $hand, self::propGrip($w, $tool, 'flat'), $taken['at'] ?? $b['start'], $b['end'], $tool);
        self::constraint($w, $b, 'face', 'contact', $a1, $o1, $tool, $surface, 'tool_tip', ['point' => 'tool_tip']);
        self::action($w, $b, $tool, $path[0]);
    }

    private static function compileSewStitch(array &$w, array &$b): void
    {
        $p = $b['p'];
        $target = $b['binding']['objects']['target'];
        $tool = $b['binding']['objects']['tool'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $o1] = $b['stage']['operate'];
        $frame = self::frameAt($w, $target, $b['start']);
        $normal = self::unit(self::rotate($frame['R'], self::vec($p['normal'])));
        $path = array_map(static fn (array $point): array => self::apply($frame, self::vec($point)), $p['path']);
        $support = $b['binding']['objects']['support'] ?? $target;
        self::standAt($w, $b, $support, $path[0], $a0, $a1);
        self::needInHand($w, $b, $tool, $hand);
        $pulls = (int) $p['pulls'];
        $span = $o1 - $a1;
        $insert = min(self::SAMPLE_MS, (int) round($span / max(1, $pulls) / 8));
        self::toolPath($w, $b, $tool, $hand, [[$a0, null], [$a1, $path[0]], [$a1 + $insert, $path[0]]]);

        for ($k = 1; $k <= $pulls; $k++) {
            $begin = $a1 + (int) round($span * ($k - 1) / $pulls);
            $out = self::pathPoint($path, ($k - 0.5) / $pulls);
            $back = self::pathPoint($path, $k / $pulls);
            self::toolPath($w, $b, $tool, $hand, [[(int) round($begin + 0.5 * $span / $pulls), self::add($out, self::scale($normal, (float) $p['pull_length_m']))], [$a1 + (int) round($span * $k / $pulls), $back]]);
        }

        self::toolPath($w, $b, $tool, $hand, [[$b['end'], null]]);
        self::speed($w, $b, 'kim chỉ', 2 * $pulls * (float) $p['pull_length_m'] + self::length($path), $span, 1.5);
        $b['values']['item:stitch'] = self::item($w, $b, 'surface_events', 'stitch', ['target' => $target, 'kind' => 'stitch', 'path' => self::round($p['path']), 'width_m' => (float) $p['width_m'], 'depth_m' => 0.0005, 'color' => $p['color'], 'start_ms' => $a1, 'end_ms' => $o1, 'reveal' => 'along_path', 'drawn_by' => null, 'params' => ['spacing_m' => (float) $p['spacing_m']]]);
        $b['times']['item:stitch'] = $o1;
        self::grip($w, $b, $hand, self::propGrip($w, $tool, 'pinch'), $b['start'], $b['end'], $tool);
        self::constraint($w, $b, 'needle', 'contact', $a1, $a1 + $insert, $tool, $target, 'tool_tip', ['point' => 'tool_tip']);
        self::action($w, $b, $tool, $path[0]);
    }

    private static function compilePlugConnector(array &$w, array &$b): void
    {
        $p = $b['p'];
        $connector = $b['binding']['objects']['connector'];
        $socket = $b['binding']['objects']['socket'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [$o0, $o1] = $b['stage']['operate'];
        $socketFrame = self::frameAt($w, self::frameOf($w, $socket), $b['start']);
        $inside = self::refWorld($w, $socket, $b['start']);
        $point = self::entryFace($w, $socket, $socketFrame, $inside, self::vec($p['insert_axis']));
        $seat = self::distance($point, $inside) > 1e-6 ? self::frameOf($w, $socket) : $socket;
        $axis = self::unit(self::rotate($socketFrame['R'], self::vec($p['insert_axis'])));
        $grip = self::apply(self::frameAt($w, $connector, $b['start']), self::propPoint($w, $connector, 'grip') ?? [0.0, 0.0, 0.0]);
        $face = self::apply(self::frameAt($w, $connector, $b['start']), self::propPoint($w, $connector, 'plug_face') ?? [0.0, 0.0, 0.0]);
        $offset = self::sub($grip, $face);
        [$stand, $heading] = self::standPose($w, $socket, $point, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $heading = self::goTo($w, $b, $stand, $heading, $a0, (int) round($a0 + 0.7 * ($a1 - $a0)), (float) $p['max_speed_mps']);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        self::handKey($w, $b, $hand, $a0, null);
        self::handKey($w, $b, $hand, $a1, $grip);
        self::handKey($w, $b, $hand, $g1, $grip);
        $before = self::sub($point, self::scale($axis, (float) $p['insert_m'] + 0.03));
        $seated = $o1 - self::leaveMs($o1 - $o0);
        self::handKey($w, $b, $hand, $o0 + (int) round(0.6 * ($seated - $o0)), self::add($before, $offset));
        self::handKey($w, $b, $hand, $seated, self::add($point, $offset));
        self::handKey($w, $b, $hand, $o1, null);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::attach($w, $b, $g1, $connector, self::handParent($b, $hand));
        $parent = self::mountParent($w, $socket);
        self::attach($w, $b, $seated, $connector, $parent);
        self::grip($w, $b, $hand, self::propGrip($w, $connector, 'pinch'), $a0, $b['end'], $connector);
        self::constraint($w, $b, 'plugged', 'contact', $seated, $b['end'], $connector, $seat, 'mechanical_contact', []);
        $b['values']['parent:socket'] = $parent;
        self::action($w, $b, $connector, $point);
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $point[1] - self::floor($w));
    }

    private static function compileCarryPlace(array &$w, array &$b): void
    {
        $p = $b['p'];
        $part = $b['binding']['objects']['part'];
        $mount = $b['binding']['objects']['mount'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [$t0, $t1] = $b['stage']['travel'];
        [, $o1] = $b['stage']['operate'];
        $actor = $b['binding']['actor'];
        $isPart = str_starts_with($part, 'part:');
        $centre = $isPart ? self::partCentre($w, $part, $b['start']) : self::refWorld($w, $part, $b['start']);
        if (($b['behavior']['version'] ?? 1) >= 2 && ! $isPart && self::refined($w) && ! $b['held']) {
            $centre = self::holdCentre($w, $part, $p['hands'] === 'two' ? 'two' : 'one', $b['start']) ?? $centre;
        }
        $half = $isPart ? self::halfWidth($w, substr($part, 5)) : 0.12;
        $mountPoint = self::refWorld($w, $mount, $b['start']);
        $holder = $b['held'] ? (string) self::holdingHand($w, $actor, $part) : ($p['hands'] === 'two' ? 'hand_r' : $p['hand']);
        $hands = $p['hands'] === 'two' ? ['hand_l' => 1.0, 'hand_r' => -1.0] : [$holder => 0.0];
        $carryFrom = $b['held'] ? $b['start'] : $t0;
        // Version 2 (execution 1.6.0): a catalog prop is carried at its own fitted holds (the ones it was received with).
        $fitted = ($b['behavior']['version'] ?? 1) >= 2 && ! $isPart;
        // Execution 1.7.0 (behavior 1.5.0) refines the fitted carry; 1.6.0 revisions keep the carry they were released with.
        $refined = $fitted && self::refined($w);

        // Version 2 carries and lands a catalog prop by the centre of its footprint, not by its origin; $offsetBody is
        // that centre from the origin in the frame of the body, fixed while the prop is held.
        $offsetBody = null;
        $holdLateral = [];
        // Version 2: the second hand of a two-hand carry keeps the offset between the two holds (in the frame of the
        // body), instead of mirroring the first hand about the prop origin (wrong for a tube held off its origin).
        $pairBody = null;
        $graspWorld = [];
        $mirrorOf = static function (array $wrist, int $t) use (&$w, &$pairBody, $actor): ?array {
            return $pairBody === null ? null : self::add($wrist, Moto3DCoordinates::rotateByHeading($pairBody, self::rootAt($w, $actor, $t)[1]));
        };
        $shift = static function (int $t) use (&$w, &$offsetBody, $actor): array {
            return $offsetBody === null ? [0.0, 0.0, 0.0] : Moto3DCoordinates::rotateByHeading($offsetBody, self::rootAt($w, $actor, $t)[1]);
        };
        // Version 2 carries a load held in one hand in front of that hand's shoulder, not across the body to its middle.
        $carryLateral = $refined && count($hands) === 1 ? ($holder === 'hand_l' ? 1 : -1) * self::BODY['shoulder_half_width'] * self::heightOf($w, $actor) : 0.0;
        // In one hand it is the hold point that comes in front of the shoulder (a sheet held by its edge would otherwise
        // hang its edge half its width further out); with two hands the footprint centre comes in front of the body.
        $holdBody = null;
        $carryAt = $carryLateral !== 0.0 ? self::CARRY_AT_ONE_HAND : self::CARRY_AT;
        $carryShift = static function (int $t) use (&$w, &$offsetBody, &$holdBody, $actor, $carryLateral): array {
            $base = $holdBody ?? $offsetBody;

            return $base === null ? [0.0, 0.0, 0.0] : Moto3DCoordinates::rotateByHeading(self::sub($base, [$carryLateral, 0.0, 0.0]), self::rootAt($w, $actor, $t)[1]);
        };
        if ($b['held']) {
            [$root, $facing] = self::rootAt($w, $actor, $b['start']);
            if ($refined) {
                $offsetBody = self::footprintInBody($w, $part, $b['start'], $facing);
            }
            $pre = [];
            foreach (array_keys($hands) as $hand) {
                $pre[$hand] = $fitted ? self::propHold($w, $b, $part, $hand, count($hands) === 2 ? 'two' : 'one', $b['start'], $b['start']) : null;
                if ($pre[$hand] === false) {
                    return;
                }
            }
            if ($refined && count($hands) === 1 && is_array($pre[$holder] ?? null)) {
                $holdBody = self::bodyOffset($w, $part, $pre[$holder]['world'], $b['start'], $facing);
            }
            [$at, $mirror] = self::holdingWrists($w, $actor, $part, self::sub(self::add($root, Moto3DCoordinates::rotateByHeading(self::scale($carryAt, self::heightOf($w, $actor)), $facing)), $carryShift($b['start'])), $b['start']);
            if ($refined && count($hands) === 2 && is_array($pre['hand_l'] ?? null) && is_array($pre['hand_r'] ?? null)) {
                $pairBody = Moto3DCoordinates::rotateByHeading(self::sub($pre[$holder === 'hand_l' ? 'hand_r' : 'hand_l']['world'], $pre[$holder]['world']), -$facing);
            }
            foreach (array_keys($hands) as $hand) {
                $held = $pre[$hand];
                if ($held !== null && $offsetBody !== null) {
                    $holdLateral[$hand] = Moto3DCoordinates::rotateByHeading(self::sub($held['world'], self::refWorld($w, $part, $b['start'])), -$facing)[0] - $offsetBody[0];
                }
                self::holdKey($w, $b, $hand, $hand === $holder ? $at : ($mirrorOf($at, $b['start']) ?? $mirror));
                self::grip($w, $b, $hand, $held['hold']['grip'] ?? 'flat', $b['start'], $o1, $part, null, $held['hold'] ?? null);
            }
        } else {
            [$pickStand, $pickHeading] = self::pickPose($w, $centre, $mountPoint);
            self::goTo($w, $b, $pickStand, $pickHeading, $a0, $a1, self::WALK_MAX_MPS);
            $side = Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], self::rootAt($w, $actor, $a1)[1]);
            if ($refined) {
                $offsetBody = self::footprintInBody($w, $part, $b['start'], self::rootAt($w, $actor, $a1)[1]);
            }

            foreach ($hands as $hand => $sign) {
                $held = $fitted ? self::propHold($w, $b, $part, $hand, count($hands) === 2 ? 'two' : 'one', $b['start'], $a1) : null;
                if ($held === false) {
                    return;
                }
                $grasp = $held !== null ? $held['world'] : self::add($centre, self::scale($side, $sign * $half));
                if ($held !== null && $offsetBody !== null) {
                    $holdLateral[$hand] = Moto3DCoordinates::rotateByHeading(self::sub($grasp, self::refWorld($w, $part, $b['start'])), -self::rootAt($w, $actor, $a1)[1])[0] - $offsetBody[0];
                }
                if ($held !== null && $refined) {
                    $graspWorld[$hand] = $grasp;
                    if (count($hands) === 1) {
                        $holdBody = self::bodyOffset($w, $part, $grasp, $b['start'], self::rootAt($w, $actor, $a1)[1]);
                    }
                }
                self::handKey($w, $b, $hand, $a0, null);
                self::handKey($w, $b, $hand, $a1, $grasp);
                self::handKey($w, $b, $hand, $g1, self::add($grasp, [0.0, 0.05, 0.0]));
                self::grip($w, $b, $hand, $held['hold']['grip'] ?? 'flat', $held !== null && $refined ? max($a0, $a1 - self::GRIP_BLEND_MS) : $a0, $o1, $part, null, $held['hold'] ?? null);
            }

            self::attach($w, $b, $g1, $part, self::handParent($b, $holder));
            if (count($graspWorld) === 2) {
                $pairBody = Moto3DCoordinates::rotateByHeading(self::sub($graspWorld[$holder === 'hand_l' ? 'hand_r' : 'hand_l'], $graspWorld[$holder]), -self::rootAt($w, $actor, $a1)[1]);
            }
        }

        [$stand, $face] = self::standPose($w, $mount, $mountPoint, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        if ($refined && count($hands) === 1 && isset($holdLateral[$holder])) {
            // Version 2: a load carried in one hand is set down in front of that hand's shoulder, not reached across the body.
            $shoulder = ($holder === 'hand_l' ? 1 : -1) * self::BODY['shoulder_half_width'] * self::heightOf($w, $actor);
            $stand = self::add($stand, Moto3DCoordinates::rotateByHeading([$holdLateral[$holder] - $shoulder, 0.0, 0.0], $face));
        }
        [$cap, $what] = self::carryCap($w, $b, $part);
        // Version 2: the person arrives and stands before the load is brought over its landing, and while walking the
        // hands keep the load at the carry pose of the moving body (a straight line from the grasp to the landing ran
        // ahead of the walking body, out of arm's reach, and the held prop floated off the drawn hand).
        $settle = $refined ? min(self::CARRY_SETTLE_MS, intdiv($t1 - $carryFrom, 5)) : 0;
        $w['carry_shift'][$part] = ($holdBody ?? $offsetBody) === null ? null : self::sub($holdBody ?? $offsetBody, [$carryLateral, 0.0, 0.0]);
        $w['carry_pair'][$part] = $pairBody;
        $w['carry_at'][$part] = $carryAt;
        $face = self::goTo($w, $b, $stand, $face, $carryFrom, $t1 - $settle, $cap, $what);
        unset($w['carry_shift'][$part], $w['carry_pair'][$part], $w['carry_at'][$part]);
        if ($refined) {
            $carryStart = $b['held'] ? $b['start'] : $g1;
            for ($t = $carryStart + self::CARRY_FOLLOW_MS; $t < $t1 + self::CARRY_FOLLOW_MS; $t += self::CARRY_FOLLOW_MS) {
                $at = min($t, $t1);
                [$root, $facing] = self::rootAt($w, $actor, $at);
                [$wrist, $mirror] = self::holdingWrists($w, $actor, $part, self::sub(self::add($root, Moto3DCoordinates::rotateByHeading(self::scale($carryAt, self::heightOf($w, $actor)), $facing)), $carryShift($at)), $at);
                foreach (array_keys($hands) as $hand) {
                    self::handKey($w, $b, $hand, $at, $hand === $holder ? $wrist : ($mirrorOf($wrist, $at) ?? $mirror));
                }
            }
        }
        self::rootKey($w, $b, $b['end'], $stand, $face);
        $parent = str_starts_with($mount, 'object:') ? $mount : self::mountParent($w, $mount);
        $rest = $isPart ? self::restLocal($w, substr($part, 5), $parent) : null;
        $landing = $rest !== null ? self::compose(self::frameAt($w, $parent, $o1), $rest)['p'] : $mountPoint;
        if ($refined) {
            // Version 2 sets a catalog prop down on its lowest point, not on its origin (the centre of a helmet, the tip of a pen).
            $landing = self::add($landing, [0.0, self::restLift($w, $part), 0.0]);
        }

        // Version 2 brings the load over its landing during the operate stage, when the body bends to it.
        foreach ([[$refined ? $t1 + intdiv($o1 - $t1, 2) : $t1, self::add($landing, [0.0, (float) $p['lower_m'], 0.0])], [$o1, $landing]] as [$t, $origin]) {
            [$at, $mirror] = self::holdingWrists($w, $actor, $part, self::sub($origin, $shift($t)), $t);
            $mirror = $mirrorOf($at, $t) ?? $mirror;

            foreach (array_keys($hands) as $hand) {
                self::handKey($w, $b, $hand, $t, $hand === $holder ? $at : $mirror);
            }
        }

        if (count($hands) === 2) {
            self::carryMirrorKeys($w, $b, $holder, $part, $b['held'] ? $b['start'] : $g1, $o1, $pairBody);
        }

        foreach (array_keys($hands) as $hand) {
            self::handKey($w, $b, $hand, (int) ($b['stage']['release'][1] ?? $b['end']), null);
            self::handKey($w, $b, $hand, $b['end'], null);
        }

        if ($p['attach'] === 'rest') {
            self::attach($w, $b, $o1, $part, 'world', $rest !== null ? self::compose(self::frameAt($w, $parent, $o1), $rest) : null);
            $parent = 'world';
        } else {
            self::attach($w, $b, $o1, $part, $parent, $rest);
        }

        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor];

        foreach (array_keys($hands) as $hand) {
            $anchor = $isPart ? self::placeAnchor($w, substr($part, 5), $mount) : null;

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => $actor.'.'.$hand, 'anchor' => $anchor, 't_ms' => $carryFrom, 'release_ms' => $o1];
            }
        }

        if (count($hands) === 2) {
            self::constraint($w, $b, 'hold', 'two_hand_hold', $b['held'] ? $b['start'] : $g1, $o1, $part, null, 'two_hand_hold', []);
        }

        self::constraint($w, $b, 'seated', 'support', $o1, $b['end'], $part, $mount, 'mechanical_contact', []);
        $b['values']['parent:mount'] = $parent;
        self::action($w, $b, $part, $mountPoint);
        if ($refined) {
            // Version 2 bends down to a low landing (compiles_to.action.low), as fit_part does.
            $w['gen']['actions'][$b['binding']['step_id'].'|'.$actor]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $mountPoint[1] - self::floor($w));
        }

        foreach (['hand_l', 'hand_r'] as $free) {
            $kept = isset($hands[$free]) ? null : self::toolInHand($w, $actor, $free);

            if ($kept !== null) {
                foreach (array_keys($w['people'][$actor]['keys']) as $t) {
                    if ($t >= $b['start'] && $t <= $b['end']) {
                        self::handKey($w, $b, $free, (int) $t, null);
                    }
                }

                self::handKey($w, $b, $free, $b['start'], null);
                self::handKey($w, $b, $free, $b['end'], null);
                $keptHold = $fitted ? self::propHold($w, $b, $kept, $free, 'one', $b['start'], $b['start'], false) : null;
                self::grip($w, $b, $free, is_array($keptHold) ? $keptHold['hold']['grip'] : self::propGrip($w, $kept, 'power'), $b['start'], $b['end'], $kept, null, is_array($keptHold) ? $keptHold['hold'] : null);
            }
        }
    }

    /**
     * Keep the second wrist on its grip as the load turns with the holder. Linear interpolation of two world-space
     * endpoints cuts across the turning grip arc; sample the existing primary wrist and body heading on the output
     * frame grid, preserving their trajectory, the load attachment and every stage time.
     */
    private static function carryMirrorKeys(array &$w, array &$b, string $holder, string $part, int $start, int $end, ?array $pairBody = null): void
    {
        $actor = $b['binding']['actor'];
        $other = $holder === 'hand_l' ? 'hand_r' : 'hand_l';
        $offset = $pairBody ?? self::scale(self::flat(self::heldLocal($w, $part)), 2.0);
        $fps = max(1, (int) ($w['plan']['output']['fps'] ?? 24));
        $times = [$start => true, $end => true];
        for ($frame = (int) ceil($start * $fps / 1000); $frame * 1000 / $fps < $end; $frame++) {
            $times[(int) round($frame * 1000 / $fps)] = true;
        }
        foreach (array_keys($w['gen']['tracks']["effector:{$actor}.{$holder}|position"]['keys'] ?? []) as $time) {
            if ($time >= $start && $time <= $end) {
                $times[$time] = true;
            }
        }
        ksort($times);
        foreach (array_keys($times) as $time) {
            $primary = self::trackValue($w, "effector:{$actor}.{$holder}", 'position', $time);
            if ($primary !== null) {
                self::handKey($w, $b, $other, $time, self::add($primary, Moto3DCoordinates::rotateByHeading($offset, self::rootAt($w, $actor, $time)[1])));
            }
        }
    }

    /** @return ?string the tool that hangs on a hand of a person now, null when none does (a hand a one-hand carry does not use keeps its tool at the lean rest pose, where the next binding that works with it starts) */
    private static function toolInHand(array $w, string $actor, string $hand): ?string
    {
        $wanted = 'hand:'.$actor.'.'.($hand === 'hand_l' ? 'l' : 'r');

        foreach ($w['tool'] as $id => $state) {
            if (($state['parent'] ?? null) === $wanted) {
                return (string) $id;
            }
        }

        return null;
    }

    private static function compilePressSwitch(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $switch = $objects['switch'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        $panel = $objects['panel'] ?? null;
        $point = is_string($panel) ? self::apply(self::frameAt($w, $panel, $b['start']), self::propPoint($w, $panel, 'switch') ?? [0.0, 0.0, 0.0]) : self::refWorld($w, $switch, $b['start']);
        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']];

        if ((bool) $p['seated']) {
            $rest = $objects['rest'] ?? null;
            $anchor = is_string($rest) ? self::anchorOf($w, $rest) : null;

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => $b['binding']['actor'].'.'.$hand, 'anchor' => $anchor, 't_ms' => $b['start'], 'release_ms' => null];
            }
        } else {
            self::standAt($w, $b, $switch, $point, $a0, $a1);
            $normal = is_string($panel) ? self::unit(self::rotate(self::frameAt($w, $panel, $b['start'])['R'], [0.0, 0.0, 1.0])) : [0.0, 1.0, 0.0];
            self::handKey($w, $b, $hand, $a0, null);
            self::handKey($w, $b, $hand, $a1, self::add($point, self::scale($normal, 0.03)));
            self::handKey($w, $b, $hand, (int) round(($o0 + $o1) / 2), self::add($point, self::scale($normal, 0.03 - (float) $p['press_m'])));
            self::handKey($w, $b, $hand, $o1, self::add($point, self::scale($normal, 0.03)));
            self::handKey($w, $b, $hand, $b['end'], null);
        }

        if (is_string($panel)) {
            $states = Moto3DPropCatalog::prop((string) $w['resources'][$panel]['prop_id'])['joints']['toggle']['states'] ?? ['off' => 0, 'on' => 0];
            $on = (bool) $p['lights_on'] || is_string($objects['engine'] ?? null);
            self::mechanism($w, $b, 'toggle', $panel, 'joint:toggle', 'linear', [['t_ms' => $o0, 'value' => (float) ($on ? $states['off'] : $states['on'])], ['t_ms' => (int) round(($o0 + $o1) / 2), 'value' => (float) ($on ? $states['on'] : $states['off'])]]);
        }

        $switchAt = (int) round(($o0 + $o1) / 2);

        for ($k = 1; $k <= 6; $k++) {
            if (is_string($objects["light_{$k}"] ?? null)) {
                self::key($w, $b, $objects["light_{$k}"], 'light', $switchAt, (bool) $p['lights_on']);
            }
        }

        if (is_string($objects['engine'] ?? null)) {
            self::key($w, $b, 'vehicle', 'engine', $switchAt, $p['engine'] === 'on');
        }

        $b['times']['switch'] = $switchAt;
        self::grip($w, $b, $hand, $p['finger'] === 'thumb' ? 'button' : 'point', $a0, $b['end'], null);
        self::action($w, $b, is_string($panel) ? $panel : $switch, $point);
    }

    private static function compileMountVehicle(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $actor = $b['binding']['actor'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $o1] = $b['stage']['operate'];
        $seat = self::refWorld($w, $objects['seat'], $b['start']);
        $heading = self::vehicleHeading($w);
        $side = Moto3DCoordinates::rotateByHeading([$p['side'] === 'left' ? 1.0 : -1.0, 0.0, 0.0], $heading);
        $stand = self::flat(self::add($seat, self::scale($side, (float) $p['stand_distance_m'])));
        $stand[1] = self::floor($w);
        $heading = self::goTo($w, $b, $stand, $heading, $a0, $a1, (float) $p['max_speed_mps']);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor];

        foreach (['grip_l' => 'hand_l', 'grip_r' => 'hand_r', 'peg_l' => 'foot_l', 'peg_r' => 'foot_r'] as $role => $effector) {
            $anchor = is_string($objects[$role] ?? null) ? self::anchorOf($w, $objects[$role]) : null;

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => "{$actor}.{$effector}", 'anchor' => $anchor, 't_ms' => str_starts_with($role, 'grip') ? $a1 : $o1, 'release_ms' => null];
            }
        }

        foreach (['hand_l', 'hand_r'] as $hand) {
            self::grip($w, $b, $hand, 'power', $a1, $b['end'], $objects[$hand === 'hand_l' ? 'grip_l' : 'grip_r']);
        }

        $w['people'][$actor]['seated'] = true;
        self::action($w, $b, 'vehicle', $seat);
    }

    private static function compileHoldUpright(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $actor = $b['binding']['actor'];
        [$a0, $a1] = $b['stage']['approach'];
        $seat = self::refWorld($w, $objects['seat'], $b['start']);
        $feet = match ($p['feet']) {
            'left' => ['foot_l' => 1.0],
            'right' => ['foot_r' => -1.0],
            default => ['foot_l' => 1.0, 'foot_r' => -1.0],
        };
        self::footDown($w, $b, $feet, $seat, (float) $p['foot_spread_m'], (float) $p['foot_forward_m'], $a0, $a1, $objects);
        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor];

        foreach (['grip_l' => 'hand_l', 'grip_r' => 'hand_r'] as $role => $hand) {
            $anchor = self::anchorOf($w, $objects[$role]);

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => "{$actor}.{$hand}", 'anchor' => $anchor, 't_ms' => $b['start'], 'release_ms' => null];
            }

            self::grip($w, $b, $hand, 'power', $b['start'], $b['end'], $objects[$role]);
            self::constraint($w, $b, $role, 'contact', $b['start'], $b['end'], "{$actor}.{$hand}", $objects[$role], 'hand_grip', []);
        }

        self::action($w, $b, 'vehicle', $seat);
    }

    private static function compilePullStand(array &$w, array &$b): void
    {
        $p = $b['p'];
        $stand = $b['binding']['objects']['stand'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [, $o1] = $b['stage']['operate'];
        $frame = self::frameAt($w, $stand, $b['start']);
        $size = str_starts_with($stand, 'object:') ? self::vec($w['components'][substr($stand, 7)]['size']) : [0.5, 0.3, 0.5];
        $lateral = self::unit(self::rotate($frame['R'], [0.0, 0.0, 1.0]));

        if ($p['handle'] === 'nearest') {
            $root = self::rootAt($w, $b['binding']['actor'], $b['start'])[0];
            [$handle, $out] = self::nearestRim($frame, $size, $root);
            $handle = self::sideCentre($frame, $size, $handle, $p['hands'] === 'two' ? self::PULL_HAND_SPREAD_M : 0.0);
            $reach = self::distance(self::flat(self::sub($root, $handle)), [0.0, 0.0, 0.0]);
            $back = $out;
            $standAt = self::add(self::flat($handle), self::scale($back, min((float) $p['stand_distance_m'], $reach)));
            $lateral = [-$back[2], 0.0, $back[0]];
        } else {
            $handle = self::apply($frame, [-0.5 * $size[0], $size[1], 0.0]);
            $back = self::unit(self::rotate($frame['R'], [-1.0, 0.0, 0.0]));
            $standAt = self::flat(self::add($handle, self::scale($back, (float) $p['stand_distance_m'] + 0.15)));
        }

        $standAt[1] = self::floor($w);
        $heading = Moto3DCoordinates::directionToAzimuth(self::scale($back, -1.0));
        $heading = self::goTo($w, $b, $standAt, $heading, $a0, $a1, self::WALK_MAX_MPS);
        $to = self::vec($p['to']);
        $move = self::sub($to, $frame['p']);
        $hands = $p['hands'] === 'two' ? ['hand_l' => self::PULL_HAND_SPREAD_M, 'hand_r' => -self::PULL_HAND_SPREAD_M] : ['hand_r' => 0.0];
        $samples = max(2, (int) ceil(($o1 - $g1) / self::SAMPLE_MS));

        foreach ($hands as $hand => $shift) {
            $grip = self::add($handle, self::scale($lateral, $shift));
            self::handKey($w, $b, $hand, $a0, null);
            self::handKey($w, $b, $hand, $a1, $grip);

            for ($k = 0; $k <= $samples; $k++) {
                $t = $g1 + (int) round(($o1 - $g1) * $k / $samples);
                self::handKey($w, $b, $hand, $t, self::add($grip, self::scale($move, self::smooth($k / $samples))));
            }

            self::handKey($w, $b, $hand, $b['end'], null);
            self::grip($w, $b, $hand, 'power', $a0, $b['end'], $stand);
        }

        for ($k = 0; $k <= $samples; $k++) {
            $t = $g1 + (int) round(($o1 - $g1) * $k / $samples);
            self::rootKey($w, $b, $t, self::add($standAt, self::flat(self::scale($move, self::smooth($k / $samples)))), $heading);
        }

        self::rootKey($w, $b, $b['end'], self::add($standAt, self::flat($move)), $heading);
        self::mechanism($w, $b, 'slide', $stand, 'position', 'smooth', [['t_ms' => $g1, 'value' => self::round($frame['p'])], ['t_ms' => $o1, 'value' => self::round($to)]]);

        if (($b['binding']['objects']['load'] ?? null) === 'vehicle') {
            $held = self::vehicleAt($w, $b['start']);
            $down = [$held[0], self::floor($w), $held[2]];
            self::key($w, $b, 'vehicle', 'position', $g1 + (int) round(0.3 * ($o1 - $g1)), $held);
            self::key($w, $b, 'vehicle', 'position', $g1 + (int) round(0.6 * ($o1 - $g1)), $down);
            $w['vehicle']['position'] = $down;
        }
        self::speed($w, $b, 'giá chống', self::distance(self::flat($frame['p']), self::flat($to)), $o1 - $g1, (float) $p['max_speed_mps']);
        self::constraint($w, $b, 'handle', 'contact', $a1, $o1, $b['binding']['actor'].'.hand_r', $stand, 'hand_grip', []);
        $b['values']['parameters.to'] = self::round($to);
        self::action($w, $b, $stand, $handle);
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $handle[1] - self::floor($w));
    }

    private static function compileSwingJoint(array &$w, array &$b): void
    {
        self::operateJoint($w, $b, 'swing', (float) $b['p']['to_deg']);
    }

    private static function compileSlideJoint(array &$w, array &$b): void
    {
        self::operateJoint($w, $b, 'slide', (float) $b['p']['to_m']);
    }

    /**
     * A person moves the joint of a jointed thing by its handle, the same way for every set component and prop whose
     * prop-catalogue entry has a joint of that name and a grip point riding it: a door, a lid, a drawer. The joint starts
     * where an earlier binding of the execution left it, else where the component stands it (a door at the opening its
     * set gives it) or at its catalogue default; it ends at the value given, eased by smooth() at the time of every key,
     * and never faster than the max_speed of the joint between two keys (the eased move peaks at SMOOTH_PEAK times its
     * mean speed, so the operate stage demands SMOOTH_PEAK × travel / max_speed; a stage too short for it is a duration
     * conflict that names the peak speed). The
     * person walks to stand_distance_m off the handle along its normal, holds it with the hand given while the joint moves
     * (the hand on the handle at every sample), and steps back when the handle comes nearer than stand_distance_m or after
     * it when it moves JOINT_FOLLOW_SLACK_M farther, facing it, never nearer the face of the thing than where they first
     * stood (a lid that swings away is reached after, not walked into); then lets go.
     */
    private static function operateJoint(array &$w, array &$b, string $joint, float $to): void
    {
        $target = (string) $b['binding']['objects']['target'];
        $hand = (string) $b['p']['hand'];
        $distance = (float) $b['p']['stand_distance_m'];
        [$a0, $a1] = $b['stage']['approach'];
        [, $g1] = $b['stage']['grasp'];
        [, $o1] = $b['stage']['operate'];
        $owner = self::jointOwner($w, $target);
        $def = $owner === null ? null : ($owner['joints'][$joint] ?? null);
        $handles = $owner === null ? [] : array_keys(array_filter($owner['points'](null), static fn (array $point, string $name): bool => $point['kind'] === 'grip' && ($owner['point_joints'][$name] ?? null) === $joint, ARRAY_FILTER_USE_BOTH));

        if ($def === null || $handles === []) {
            self::problem($w, $b['about'], 'execution.ref_missing', "{$target} không có khớp {$joint} với điểm cầm trong thư viện đạo cụ 3D.", ['expected' => $joint, 'actual' => $owner === null ? null : array_keys($owner['joints'])]);

            return;
        }

        [$min, $max] = [(float) $def['range'][0], (float) $def['range'][1]];

        if ($to < $min || $to > $max) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "Khớp {$joint} của {$target} chỉ đi từ {$min} tới {$max} {$def['unit']}, không tới được {$to}.", ['expected' => [$min, $max], 'actual' => $to]);

            return;
        }

        $from = self::jointValueBefore($w, $target, $joint, $b['start']) ?? (float) ($owner['defaults'][$joint] ?? $def['default']);
        $frame = self::frameAt($w, $target, $b['start']);
        $root = self::rootAt($w, (string) $b['binding']['actor'], $b['start'])[0];
        $at = static fn (string $name, float $value): array => self::apply($frame, $owner['points']([$joint => $value])[$name]['position']);
        usort($handles, static fn (string $x, string $y): int => self::distance(self::flat($at($x, $from)), self::flat($root)) <=> self::distance(self::flat($at($y, $from)), self::flat($root)) ?: strcmp($x, $y));
        $name = $handles[0];
        $normal = self::rotate($frame['R'], $owner['points']([$joint => $from])[$name]['normal'] ?? [0.0, 0.0, 1.0]);
        $side = self::flat($normal);
        $side = sqrt(self::dot($side, $side)) >= self::JOINT_SIDE_MIN ? self::unit($side) : self::unit(self::flat(self::rotate($frame['R'], [0.0, 0.0, 1.0])));
        $grip = $at($name, $from);
        $body = self::add(self::flat($grip), self::scale($side, $distance));
        $body[1] = self::floor($w);
        $stance = $body;
        $heading = self::goTo($w, $b, $body, Moto3DCoordinates::directionToAzimuth(self::scale($side, -1.0)), $a0, $a1, self::WALK_MAX_MPS);
        self::handKey($w, $b, $hand, $a0, null);
        self::handKey($w, $b, $hand, $a1, $grip);
        $samples = max(2, (int) ceil(($o1 - $g1) / self::SAMPLE_MS));
        $keys = [];
        $walked = 0.0;

        for ($k = 0; $k <= $samples; $k++) {
            $t = $g1 + (int) round(($o1 - $g1) * $k / $samples);
            $value = $from + ($to - $from) * self::smooth(($t - $g1) / max(1, $o1 - $g1));
            $handle = $at($name, $value);
            $away = self::sub(self::flat($body), self::flat($handle));
            $gap = sqrt(self::dot($away, $away));
            $keep = $gap < $distance ? $distance : ($gap > $distance + self::JOINT_FOLLOW_SLACK_M ? $distance + self::JOINT_FOLLOW_SLACK_M : $gap);

            if ($keep !== $gap) {
                $next = self::add(self::flat($handle), self::scale($gap < 1e-9 ? $side : self::unit($away), $keep));
                $into = self::dot(self::sub(self::flat($next), self::flat($stance)), $side);
                $next = $into < 0 ? self::sub($next, self::scale($side, $into)) : $next;
                $next[1] = self::floor($w);
                $walked += self::distance($body, $next);
                $body = $next;
            }

            if (self::distance(self::flat($handle), self::flat($body)) > 1e-9) {
                $heading = Moto3DCoordinates::directionToAzimuth(self::flat(self::sub($handle, $body)));
            }

            self::rootKey($w, $b, $t, $body, $heading);
            self::handKey($w, $b, $hand, $t, $handle);
            $keys[] = ['t_ms' => $t, 'value' => round($value, 6)];
        }

        self::rootKey($w, $b, $b['end'], $body, $heading);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::speed($w, $b, 'đi theo tay nắm', $walked, $o1 - $g1, self::WALK_MAX_MPS);
        $limit = (float) ($def['max_speed'] ?? 0);
        $travel = abs($to - $from);

        if ($limit > 0 && $travel > 1e-9) {
            $need = (int) ceil(self::SMOOTH_PEAK * $travel / $limit * 1000 - 1e-9);
            $b['moves'][] = ['t0' => $g1, 't1' => $o1, 'need' => $need];
            $peak = 0.0;

            for ($k = 1; $k < count($keys); $k++) {
                $span = $keys[$k]['t_ms'] - $keys[$k - 1]['t_ms'];
                $peak = $span > 0 ? max($peak, abs($keys[$k]['value'] - $keys[$k - 1]['value']) / ($span / 1000)) : INF;
            }

            if ($peak > $limit + self::JOINT_SPEED_SLACK) {
                self::problem($w, $b['about'], 'execution.duration_conflict', "Khớp {$joint} của {$target} đi ".round($travel, 4)." {$def['unit']} trong ".($o1 - $g1).' ms, giữa chặng nhanh tới '.round($peak, 3)." {$def['unit']}/s, thư viện đạo cụ cho tối đa {$limit} {$def['unit']}/s — chặng thao tác cần ít nhất {$need} ms trong bước {$b['start']}–{$b['end']} ms; không tự tăng tốc hay sửa ShotSpec.", ['t_ms' => $g1, 'expected' => ['max_speed' => $limit, 'unit' => $def['unit'].'/s', 'min_ms' => $need], 'actual' => ['travel' => round($travel, 4), 'ms' => $o1 - $g1, 'peak_speed' => round($peak, 3)]]);
            }
        }

        self::mechanism($w, $b, $joint, $target, "joint:{$joint}", 'linear', $keys);
        self::grip($w, $b, $hand, (string) ($owner['points'](null)[$name]['grip'] ?? 'power'), $a0, $o1, $target);
        self::action($w, $b, $target, $grip);
        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['kind'] = Moto3DBehaviorCatalog::actionKind($b['behavior'], $b['binding'], $grip[1] - self::floor($w));
    }

    /**
     * @return ?array{joints: array<string, array<string, mixed>>, defaults: array<string, float>, point_joints: array<string, ?string>, points: callable(?array<string, float>): array<string, array<string, mixed>>} the joints of the prop-catalogue entry of a set component or a prop resource, the value a joint of a component stands at with no mechanism when a param of the component gives it (Moto3DPropCatalog::componentJointDefaults), the joint each of its points rides, and its points in its own frame at joint values (a joint not given at that value, else its default); null when the reference has no entry
     */
    private static function jointOwner(array $w, string $ref): ?array
    {
        $defaults = [];

        if (str_starts_with($ref, 'object:') && isset($w['components'][substr($ref, 7)])) {
            $component = $w['components'][substr($ref, 7)];
            $entry = Moto3DPropCatalog::component((string) $component['type']);
            $size = self::vec($component['size'] ?? [0, 0, 0]);
            $defaults = $entry === null ? [] : Moto3DPropCatalog::componentJointDefaults((string) $component['type'], (array) ($component['params'] ?? []));
            $points = static fn (?array $joints): array => Moto3DPropCatalog::componentPoints((string) $component['type'], $size, ($joints ?? []) + $defaults);
        } elseif (str_starts_with($ref, 'tool:') && isset($w['resources'][$ref], $w['tool'][$ref])) {
            $entry = Moto3DPropCatalog::prop((string) $w['resources'][$ref]['prop_id']);
            $scale = (float) $w['tool'][$ref]['scale'];
            $points = static fn (?array $joints): array => Moto3DPropCatalog::propPoints((string) $w['resources'][$ref]['prop_id'], $scale, $joints ?? []);
        } else {
            return null;
        }

        if ($entry === null) {
            return null;
        }

        return ['joints' => (array) ($entry['joints'] ?? []), 'defaults' => $defaults, 'point_joints' => array_map(static fn (array $point): ?string => $point['joint'] ?? null, (array) ($entry['points'] ?? [])), 'points' => $points];
    }

    /** @return ?float the value an earlier binding of the execution left a joint of a component or a prop at, by a time; null when none moved it */
    private static function jointValueBefore(array $w, string $target, string $joint, int $t): ?float
    {
        $found = null;

        foreach ($w['gen']['items']['mechanisms'] as $row) {
            if ($row['target'] !== $target || $row['property'] !== "joint:{$joint}") {
                continue;
            }

            foreach ($row['keys'] as $key) {
                if ($key['t_ms'] <= $t && ($found === null || $key['t_ms'] >= $found[0])) {
                    $found = [$key['t_ms'], (float) $key['value']];
                }
            }
        }

        return $found === null ? null : $found[1];
    }

    /**
     * @param  array{p: list<float>, R: list<list<float>>}  $frame  the frame of a box component (origin at the middle of its floor)
     * @param  list<float>  $size  its size along its own x, y (height) and z
     * @return array{0: list<float>, 1: list<float>} the point of its top rim nearest a world point (on its outline, at its height) and the outward direction of the side that point is on, flat
     */
    private static function nearestRim(array $frame, array $size, array $point): array
    {
        $local = self::relative($frame, $point);
        $hx = $size[0] / 2;
        $hz = $size[2] / 2;
        $x = max(-$hx, min($hx, $local[0]));
        $z = max(-$hz, min($hz, $local[2]));

        if (abs($x) < $hx && abs($z) < $hz) {
            $gaps = [$hx - $x, $hx + $x, $hz - $z, $hz + $z];
            [$x, $z] = match (array_search(min($gaps), $gaps, true)) {
                0 => [$hx, $z],
                1 => [-$hx, $z],
                2 => [$x, $hz],
                default => [$x, -$hz],
            };
        }

        $normal = abs($x) >= $hx - 1e-9 ? [$x > 0 ? 1.0 : -1.0, 0.0, 0.0] : [0.0, 0.0, $z > 0 ? 1.0 : -1.0];

        return [self::apply($frame, [$x, $size[1], $z]), self::unit(self::flat(self::rotate($frame['R'], $normal)))];
    }

    /**
     * @param  array{p: list<float>, R: list<list<float>>}  $frame  the frame of a box component (origin at the middle of its floor)
     * @param  list<float>  $size  its size along its own x, y (height) and z
     * @param  list<float>  $point  a point of its top rim (nearestRim)
     * @param  float  $spread  how far each hand grips from the centre along the side
     * @return list<float> the point moved along its side of the rim until both hands, at ± spread along that side, are on it (the middle of the side when it is shorter than both)
     */
    private static function sideCentre(array $frame, array $size, array $point, float $spread): array
    {
        $local = self::relative($frame, $point);
        $hx = $size[0] / 2;
        $hz = $size[2] / 2;
        $fit = static fn (float $v, float $half): float => $half <= $spread ? 0.0 : max(-$half + $spread, min($half - $spread, $v));

        if (abs($local[0]) >= $hx - 1e-9) {
            return self::apply($frame, [$local[0] > 0 ? $hx : -$hx, $size[1], $fit($local[2], $hz)]);
        }

        return self::apply($frame, [$fit($local[0], $hx), $size[1], $local[2] > 0 ? $hz : -$hz]);
    }

    private static function compileDonGear(array &$w, array &$b): void
    {
        $objects = $b['binding']['objects'];
        $actor = $b['binding']['actor'];
        [$g0, $g1] = $b['stage']['grasp'];
        [$o0, $o1] = $b['stage']['operate'];
        [$f0] = $b['stage']['finish'];
        $helmet = $objects['helmet'];
        $seat = $w['people'][$actor]['seated'] ? self::vehicleSeat($w, $b) : null;
        [$root, $heading] = self::rootAt($w, $actor, $b['start']);
        $head = $seat !== null ? self::add($seat, [0.0, 0.41 * self::heightOf($w, $actor), 0.0]) : self::add($root, [0.0, 0.88 * self::heightOf($w, $actor), 0.0]);
        $side = Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], $heading);
        $front = Moto3DCoordinates::rotateByHeading([0.0, 0.0, 1.0], $heading);
        $helmetAt = self::apply(self::frameAt($w, $helmet, $b['start']), [0.0, 0.0, 0.0]);
        $on = $o0 + (int) round(0.45 * ($o1 - $o0));
        $gloveL = $o0 + (int) round(0.72 * ($o1 - $o0));
        $rims = ['hand_l' => self::add($helmetAt, self::scale($side, 0.13)), 'hand_r' => self::sub($helmetAt, self::scale($side, 0.13))];
        $lifted = self::add($head, [0.0, 0.25, 0.0]);
        $holder = $b['held'] ? self::holdingHand($w, $actor, $helmet) : null;

        if ($holder !== null) {
            $wrist = self::frameAt($w, self::handParent($b, $holder), $b['start'])['p'];
            $rims = [$holder => $wrist, ($holder === 'hand_l' ? 'hand_r' : 'hand_l') => self::add($wrist, self::scale(self::flat(self::sub($helmetAt, $wrist)), 2.0))];
        }

        foreach (['hand_l' => 1.0, 'hand_r' => -1.0] as $hand => $sign) {
            self::handKey($w, $b, $hand, $g0, $holder === null ? null : $rims[$hand]);

            if ($holder === null) {
                self::handKey($w, $b, $hand, $g1, $rims[$hand]);
            }

            self::handKey($w, $b, $hand, $o0 + (int) round(0.25 * ($o1 - $o0)), self::add($lifted, self::scale($side, $sign * 0.13)));
            self::handKey($w, $b, $hand, $on, self::add(self::sub($head, [0.0, 0.06, 0.0]), self::scale($side, $sign * 0.13)));
        }

        $chest = self::add(self::sub($head, [0.0, 0.3, 0.0]), self::scale($front, 0.3));
        self::handKey($w, $b, 'hand_l', $on + (int) round(0.4 * ($gloveL - $on)), self::add($chest, self::scale($side, 0.04)));
        self::handKey($w, $b, 'hand_r', $on + (int) round(0.4 * ($gloveL - $on)), self::add($chest, self::scale($side, 0.12)));
        self::handKey($w, $b, 'hand_r', $gloveL, self::add($chest, self::scale($side, -0.02)));
        self::handKey($w, $b, 'hand_l', $gloveL, self::add($chest, self::scale($side, 0.04)));
        self::handKey($w, $b, 'hand_r', $gloveL + (int) round(0.4 * ($o1 - $gloveL)), self::sub($chest, self::scale($side, 0.04)));
        self::handKey($w, $b, 'hand_l', $gloveL + (int) round(0.4 * ($o1 - $gloveL)), self::sub($chest, self::scale($side, 0.12)));
        self::handKey($w, $b, 'hand_l', $o1, self::sub($chest, self::scale($side, -0.02)));
        self::handKey($w, $b, 'hand_r', $o1, self::sub($chest, self::scale($side, 0.04)));
        if ($holder === null) {
            self::attach($w, $b, $g1, $helmet, self::handParent($b, 'hand_r'));
        }

        self::constraint($w, $b, 'helmet', 'wear', $on, $b['end'], "{$actor}.head", null, 'mechanical_contact', ['slot' => 'head', 'item' => $helmet]);
        $b['times']['worn:head'] = $on;
        self::grip($w, $b, 'hand_r', 'power', $b['start'], $on, $helmet);
        self::grip($w, $b, 'hand_l', 'power', $b['start'], $on, $helmet);

        foreach ([['glove_l', 'hand_l', 'hand_r', $on, $gloveL], ['glove_r', 'hand_r', 'hand_l', $gloveL, $o1]] as [$role, $worn, $puller, $from, $to]) {
            if (! is_string($objects[$role] ?? null)) {
                continue;
            }

            if (self::holdingHand($w, $actor, $objects[$role]) === null) {
                self::attach($w, $b, $from, $objects[$role], self::handParent($b, $puller));
            }

            self::constraint($w, $b, $role, 'wear', $to, $b['end'], "{$actor}.{$worn}", null, 'mechanical_contact', ['slot' => $worn, 'item' => $objects[$role]]);
            self::grip($w, $b, $puller, 'glove_pull', $from, $to, $objects[$role]);
            $b['times']['worn:'.$worn] = $to;
        }

        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor];

        foreach (['grip_l' => 'hand_l', 'grip_r' => 'hand_r'] as $role => $hand) {
            $anchor = self::anchorOf($w, $objects[$role]);

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => "{$actor}.{$hand}", 'anchor' => $anchor, 't_ms' => $f0, 'release_ms' => null];
            }

            self::grip($w, $b, $hand, 'power', $f0, $b['end'], $objects[$role]);
        }

        self::action($w, $b, $helmet, $head);
    }

    private static function compileRideOff(array &$w, array &$b): void
    {
        $p = $b['p'];
        [, $o1] = $b['stage']['operate'];
        [$t0, $t1] = $b['stage']['travel'];
        $start = self::vehicleAt($w, $b['start']);
        $dir = Moto3DCoordinates::azimuthToDirection(self::vehicleHeading($w));
        $samples = max(2, (int) ceil(($t1 - $t0) / self::SAMPLE_MS));
        self::key($w, $b, 'vehicle', 'position', $b['start'], $start);

        for ($k = 0; $k <= $samples; $k++) {
            $t = $t0 + (int) round(($t1 - $t0) * $k / $samples);
            $s = ($t - $t0) / 1000;
            self::key($w, $b, 'vehicle', 'position', $t, self::add($start, self::scale($dir, 0.5 * (float) $p['accel_mps2'] * $s * $s)));
        }

        $w['vehicle']['position'] = self::vehicleAt($w, $t1);
        self::riderGrips($w, $b, $b['start']);
        self::action($w, $b, 'vehicle', $start);
        $b['values']['pose:portion'] = 'ride';
        $b['times']['operate'] = $o1;
    }

    private static function compileRideInStop(array &$w, array &$b): void
    {
        $p = $b['p'];
        $chain = $w['chains'][$b['id']];
        $dir = Moto3DCoordinates::azimuthToDirection(self::vehicleHeading($w));

        foreach ($chain['profile'] as $row) {
            self::key($w, $b, 'vehicle', 'position', $row['t'], self::add($chain['start'], self::scale($dir, $row['d'])));
        }

        $w['vehicle']['position'] = $chain['end'];
        self::riderGrips($w, $b, $b['start']);
        [$o0, $o1] = $b['stage']['operate'];

        if ($p['portion'] !== 'ride_in') {
            $seat = self::refWorld($w, $b['binding']['objects']['seat'], $o1);
            self::footDown($w, $b, ['foot_l' => 1.0, 'foot_r' => -1.0], $seat, (float) $p['foot_spread_m'], 0.05, $o0, $o1, $b['binding']['objects']);
        }

        $b['values']['pose:portion'] = $p['portion'] === 'ride_in' ? 'ride' : 'sit_vehicle';
        $b['values']['stop'] = self::round($chain['end']);
        self::action($w, $b, 'vehicle', $chain['start']);
    }

    /**
     * One range of a ride on the clock of its action: the vehicle leaves where it stands at the start of the binding (the
     * point of the action it reaches at progress_from_ms) and rides at speed_mps, turning at an even rate that makes
     * turn_deg over the whole action, so the position and the heading at any instant are a function of the progress of
     * the action alone and the next shot continues from where this one ends; after the action, continue_ms of riding
     * straight on when the source leaves the vehicle moving. A ride that eases (ease_from_ms, ease_to_ms, ease_to_mps of
     * ride_through 2) changes its speed evenly over that range of the action clock, the clock running on through
     * continue_ms, and its path is the integral of that speed along its heading (ridePoint()).
     */
    private static function compileRideThrough(array &$w, array &$b): void
    {
        $p = $b['p'];
        $start = self::vehicleAt($w, $b['start']);
        $heading = self::vehicleHeading($w);
        $speed = (float) $p['speed_mps'];
        $rate = (float) $p['turn_deg'] / max(1, (int) $p['duration_ms']);
        $span = max(1, (int) $p['progress_to_ms'] - (int) $p['progress_from_ms']);
        $last = $b['end'] + (int) $p['continue_ms'];
        $samples = max(2, (int) ceil(($last - $b['start']) / self::SAMPLE_MS));
        $arcEnd = null;
        $eases = self::eases($p);

        if (self::easeGiven($p) && ! $eases) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', 'ride_through cần đủ ease_from_ms, ease_to_ms, ease_to_mps và ease_to_ms không sớm hơn ease_from_ms.', ['path' => $b['about']['path'].'/parameters', 'actual' => array_intersect_key($p, array_flip(['ease_from_ms', 'ease_to_ms', 'ease_to_mps']))]);
        }

        for ($k = 0; $k <= $samples; $k++) {
            $t = $b['start'] + (int) round(($last - $b['start']) * $k / $samples);
            $ms = min($t, $b['end']) - $b['start'];
            $ms = $ms * $span / max(1, $b['end'] - $b['start']);
            $turned = $heading + $rate * $ms;

            if ($eases) {
                $point = self::ridePoint($start, $heading, $rate, $p, (float) $span, $t > $b['end'] ? $span + ($t - $b['end']) : $ms);
            } else {
                $point = self::arcPoint($start, $heading, $rate, $speed, $ms);

                if ($t > $b['end']) {
                    $arcEnd ??= self::arcPoint($start, $heading, $rate, $speed, $span);
                    $point = self::add($arcEnd, self::scale(Moto3DCoordinates::azimuthToDirection($heading + $rate * $span), $speed * ($t - $b['end']) / 1000));
                }
            }

            self::key($w, $b, 'vehicle', 'position', $t, $point);
            self::key($w, $b, 'vehicle', 'heading_deg', $t, round($turned, 4));
        }

        self::riderGrips($w, $b, $b['start']);
        $b['values']['pose:portion'] = 'ride';
        self::action($w, $b, 'vehicle', $start);
    }

    /**
     * How far the vehicle a binding rides travels over the range of the action clock the binding plays, as
     * compileRideThrough() moves it: a function of the clock alone, the same wherever the vehicle starts.
     *
     * @param  array<string, mixed>  $binding  a binding of an execution
     * @param  float  $heading  the heading of the vehicle at the start of the binding
     * @return ?array{offset: list<float>, heading_deg: float} where the vehicle ends relative to where it starts and its heading there; null for a binding whose behavior does not ride the vehicle on the clock of its action
     */
    public static function rideTravel(array $binding, float $heading): ?array
    {
        $p = is_array($binding['parameters'] ?? null) ? $binding['parameters'] : [];

        if (($binding['behavior_id'] ?? null) !== 'ride_through' || ! isset($p['speed_mps'], $p['duration_ms'], $p['progress_from_ms'], $p['progress_to_ms'])) {
            return null;
        }

        $rate = (float) ($p['turn_deg'] ?? 0) / max(1, (int) $p['duration_ms']);
        $span = max(1, (int) $p['progress_to_ms'] - (int) $p['progress_from_ms']);
        $offset = self::eases($p) ? self::ridePoint([0.0, 0.0, 0.0], $heading, $rate, $p, (float) $span, (float) $span) : self::arcPoint([0.0, 0.0, 0.0], $heading, $rate, (float) $p['speed_mps'], (float) $span);

        return ['offset' => $offset, 'heading_deg' => $heading + $rate * $span];
    }

    /**
     * @param  array<string, mixed>  $p  the parameters of a ride_through binding
     * @return bool whether the ride eases its speed (ride_through 2): ease_from_ms, ease_to_ms and ease_to_mps all given, ease_to_ms not before ease_from_ms
     */
    private static function eases(array $p): bool
    {
        return is_numeric($p['ease_from_ms'] ?? null) && is_numeric($p['ease_to_ms'] ?? null) && is_numeric($p['ease_to_mps'] ?? null) && (float) $p['ease_to_ms'] >= (float) $p['ease_from_ms'];
    }

    /**
     * @param  array<string, mixed>  $p  the parameters of a ride_through binding
     * @return bool whether the binding gives any of the ease parameters
     */
    private static function easeGiven(array $p): bool
    {
        return array_intersect_key($p, array_flip(['ease_from_ms', 'ease_to_ms', 'ease_to_mps'])) !== [];
    }

    /**
     * @param  array<string, mixed>  $p  the parameters of a ride_through binding
     * @param  float  $clock  an instant of the action clock (it runs on after duration_ms through continue_ms)
     * @return float the speed of the ride then: speed_mps until ease_from_ms, changing evenly to ease_to_mps at ease_to_ms, ease_to_mps after; speed_mps throughout for a ride that does not ease
     */
    public static function rideSpeed(array $p, float $clock): float
    {
        $speed = (float) $p['speed_mps'];

        if (! self::eases($p)) {
            return $speed;
        }

        $from = (float) $p['ease_from_ms'];
        $to = (float) $p['ease_to_ms'];
        $eased = (float) $p['ease_to_mps'];

        return match (true) {
            $clock <= $from => $speed,
            $clock >= $to => $eased,
            default => $speed + ($eased - $speed) * ($clock - $from) / max(1.0, $to - $from),
        };
    }

    /**
     * @param  list<float>  $start  where the vehicle stands at the start of the binding
     * @param  float  $rate  the turn in degrees per millisecond of the action clock (a rising heading turns left)
     * @param  array<string, mixed>  $p  the parameters of the binding
     * @param  float  $span  the range of the action clock the binding plays (progress_to_ms less progress_from_ms)
     * @param  float  $elapsed  the time of the action clock since the start of the binding; past span the ride goes straight on along its last heading
     * @return list<float> where an easing ride is: the midpoint sum, EASE_STEP_MS at most per step, of its speed (rideSpeed()) along its heading
     */
    private static function ridePoint(array $start, float $heading, float $rate, array $p, float $span, float $elapsed): array
    {
        $steps = max(1, (int) ceil($elapsed / self::EASE_STEP_MS));
        $step = $elapsed / $steps;
        $origin = (float) $p['progress_from_ms'];
        $point = $start;

        for ($k = 0; $k < $steps; $k++) {
            $middle = ($k + 0.5) * $step;
            $direction = Moto3DCoordinates::azimuthToDirection($heading + $rate * min($middle, $span));
            $travel = self::rideSpeed($p, $origin + $middle) * $step / 1000;
            $point = [$point[0] + $direction[0] * $travel, $point[1], $point[2] + $direction[2] * $travel];
        }

        return $point;
    }

    /**
     * How far the vehicle a ride_in_stop binding rides travels from its start to its stop, as vehicleChains() moves it
     * (rideProfile() over the stages the library allocates the binding): the same wherever it starts.
     *
     * @param  array<string, mixed>  $binding  a binding of an execution, with its parameters
     * @param  int  $fps  the frame rate of the plan
     * @param  int  $minFrames  result.min_frames of the tolerances the execution pins
     * @param  ?string  $sha256  the behavior release the execution pins, null for 1.0.0
     * @return ?float in metres; null for a binding of another behavior or one with no speed_from_mps
     */
    public static function rideInDistance(array $binding, int $fps, int $minFrames, ?string $sha256 = null): ?float
    {
        $behavior = ($binding['behavior_id'] ?? null) === 'ride_in_stop' ? Moto3DBehaviorCatalog::behavior('ride_in_stop', $sha256) : null;

        if ($behavior === null || ! is_numeric($binding['parameters']['speed_from_mps'] ?? null)) {
            return null;
        }

        $p = Moto3DBehaviorCatalog::parameters($behavior, (array) $binding['parameters']);
        $segments = Moto3DBehaviorCatalog::allocate($behavior, (int) $binding['start_ms'], (int) $binding['end_ms'], 'operate', $minFrames * 1000 / max(1, $fps))['segments'];
        $profile = self::rideProfile($p, $segments, (int) $binding['start_ms'], (int) $binding['end_ms']);

        return (float) $profile[count($profile) - 1]['d'];
    }

    /**
     * @param  list<float>  $start  where the vehicle stands at the start of the range
     * @param  float  $rate  the turn in degrees per millisecond (a rising heading turns left)
     * @return list<float> where a vehicle riding at a speed and turning at an even rate is after a time
     */
    private static function arcPoint(array $start, float $heading, float $rate, float $speed, float $ms): array
    {
        if (abs($rate) < 1e-9) {
            return self::add($start, self::scale(Moto3DCoordinates::azimuthToDirection($heading), $speed * $ms / 1000));
        }

        $h0 = deg2rad($heading);
        $h1 = deg2rad($heading + $rate * $ms);
        $radius = $speed / 1000 / deg2rad($rate);

        return [$start[0] + $radius * (cos($h0) - cos($h1)), $start[1], $start[2] + $radius * (sin($h1) - sin($h0))];
    }

    /**
     * A recess cut by the head of a vertical mill: the person stands at the machine facing the feed lever where it rests
     * (head at rest, quill up) and takes it; the head travels over the first point of the path and the hand feeds the
     * cutter to the depth with the quill, then lets go: the head follows the path on the workpiece (travel_x, travel_z)
     * under its own feed while the cutter turns (the lever travels with the head further than an arm follows it from
     * one place), the quill lifts it clear and the head returns; the recess
     * appears along the path behind the cutter as the line mark the cutter leaves, bare metal, at its depth (execution
     * 1.0.0 draws a groove as lathe rings only).
     */
    private static function compileMillRecess(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $tool = $objects['tool'];
        $target = $objects['target_1'];
        $hand = $p['hand'];
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        $head = self::frameAt($w, $tool, $b['start']);
        $scale = (float) $w['tool'][$tool]['scale'];
        $prop = (string) $w['resources'][$tool]['prop_id'];
        $points = Moto3DPropCatalog::propPoints($prop, $scale);
        $tipRest = self::vec($points['tip']['position'] ?? [0, 0, 0]);
        $joints = (array) (Moto3DPropCatalog::prop($prop)['joints'] ?? []);
        $work = self::frameAt($w, $target, $b['start']);
        $path = array_map(static fn (array $point): array => self::apply($work, self::vec($point)), $p['path']);
        $depth = (float) $p['depth_m'];
        $reach = static function (array $point) use ($head, $tipRest, $depth): array {
            $d = self::sub(self::rotate(self::transpose($head['R']), self::sub($point, $head['p'])), $tipRest);

            return ['travel_x' => $d[0], 'travel_z' => $d[2], 'quill' => $depth - $d[1]];
        };
        $plunge = $o0 + (int) round(0.15 * ($o1 - $o0));
        $cut = self::samples($path, $plunge, $o1);
        $first = $reach($path[0]);
        $clear = ['travel_x' => $first['travel_x'], 'travel_z' => $first['travel_z'], 'quill' => max(0.0, $first['quill'] - 0.02)];
        $rows = [[$a0, ['travel_x' => 0.0, 'travel_z' => 0.0, 'quill' => 0.0]], [$o0, $clear], [$plunge, $first]];

        foreach ($cut as [$t, $point]) {
            $rows[] = [$t, $reach($point)];
        }

        $lastCut = $reach($path[count($path) - 1]);
        $rows[] = [$o1 + (int) round(0.4 * ($b['end'] - $o1)), ['travel_x' => $lastCut['travel_x'], 'travel_z' => $lastCut['travel_z'], 'quill' => 0.0]];
        $rows[] = [$b['end'], ['travel_x' => 0.0, 'travel_z' => 0.0, 'quill' => 0.0]];
        $keys = ['travel_x' => [], 'travel_z' => [], 'quill' => []];
        $reported = false;

        foreach ($rows as [$t, $values]) {
            foreach ($values as $joint => $value) {
                $keys[$joint][$t] = ['t_ms' => $t, 'value' => round($value, 6)];
                $range = $joints[$joint]['range'] ?? null;

                if (! $reported && is_array($range) && ($value < (float) $range[0] * $scale - 1e-6 || $value > (float) $range[1] * $scale + 1e-6)) {
                    $reported = true;
                    self::problem($w, $b['about'], 'execution.contact_lost', "đầu phay {$tool} không tới được đường gia công trên {$target}: khớp {$joint} cần ".round($value, 4).' m, khớp chỉ đi '.$range[0].'…'.$range[1].' m — đặt lại chi tiết dưới đầu máy hoặc đổi máy.', ['t_ms' => $t, 'expected' => ['joint' => $joint, 'range' => $range], 'actual' => round($value, 4), 'contact_required' => true, 'constraint_id' => null, 'tolerance' => null]);
                }
            }
        }

        foreach ($keys as $joint => $list) {
            ksort($list);
            self::mechanism($w, $b, $joint, $tool, "joint:{$joint}", 'linear', array_values($list));
        }

        self::mechanism($w, $b, 'spin', $tool, 'joint:spin', 'linear', [['t_ms' => $b['start'], 'value' => 0], ['t_ms' => $b['end'], 'value' => round((float) $p['spin_deg_per_s'] * ($b['end'] - $b['start']) / 1000, 4)]]);
        $grip = static fn (array $values): array => self::apply($head, self::vec(Moto3DPropCatalog::propPoints($prop, $scale, $values)['feed_grip']['position'] ?? [0, 0, 0]));
        $rest = $grip(['travel_x' => 0.0, 'travel_z' => 0.0, 'quill' => 0.0]);
        $held = array_values(array_filter($rows, static fn (array $row): bool => $row[0] <= $plunge));
        $release = min(array_filter(array_column($rows, 0), static fn (int $t): bool => $t > $plunge) ?: [$b['end']]);
        self::standAt($w, $b, $objects['machine'], $rest, $a0, $a1);
        self::handKey($w, $b, $hand, $a0, null);

        foreach ($held as [$t, $values]) {
            self::handKey($w, $b, $hand, $t === $a0 ? $a1 : $t, $grip($values));
        }

        self::handKey($w, $b, $hand, $release, null);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::speed($w, $b, 'đầu dao', self::length($path), $o1 - $plunge, (float) $p['feed_max_speed_mps']);
        self::grip($w, $b, $hand, 'power', $a1, $plunge, $tool);
        $b['values']['item:recess'] = self::item($w, $b, 'surface_events', 'recess', ['target' => $target, 'kind' => 'stroke', 'path' => self::round(array_map(static fn (array $point): array => self::vec($point), $p['path'])), 'width_m' => (float) $p['width_m'], 'depth_m' => $depth, 'color' => '#C8CCD2', 'start_ms' => $plunge, 'end_ms' => $o1, 'reveal' => 'along_path', 'drawn_by' => $tool, 'params' => []]);
        $b['times']['item:recess'] = $o1;
        self::constraint($w, $b, 'tip', 'contact', $plunge, $o1, $tool, $target, 'tool_tip', ['point' => 'tool_tip']);
        self::action($w, $b, $tool, $path[0]);
    }

    /**
     * A strip of material held in a hand laid into the recess of a part and left there: the hand brings the strip over
     * the seat (lift_m above it), lowers it in, the strip is fastened to the part and settles to the seat line (seat_from
     * to seat_to, in the frame of the part: its long axis along the line, its underside one strip thickness under the
     * face, so it lies flush), and the hand lets go.
     */
    private static function compileFitMaterial(array &$w, array &$b): void
    {
        $p = $b['p'];
        $objects = $b['binding']['objects'];
        $material = $objects['material'];
        $mount = $objects['mount'];
        $actor = $b['binding']['actor'];
        [$t0, $t1] = $b['stage']['travel'];
        [, $o1] = $b['stage']['operate'];
        $hand = self::holdingHand($w, $actor, $material);

        if ($hand === null) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "{$material} không nằm trong tay {$actor} ở đầu bước — fit_material đặt vật liệu đang cầm; nguồn cần khung đầu ghi người cầm nó.", ['path' => $b['about']['path'].'/objects/material', 'actual' => $w['tool'][$material]['parent'] ?? null]);

            return;
        }

        $resource = $w['resources'][$material];
        $thickness = (float) (Moto3DPropCatalog::prop((string) $resource['prop_id'])['size_m'][1] ?? 0) * (float) ($resource['scale'] ?? 1);
        $from = self::vec($p['seat_from']);
        $to = self::vec($p['seat_to']);
        $along = self::sub($to, $from);
        $local = self::add(self::scale(self::add($from, $to), 0.5), [0.0, -$thickness, 0.0]);
        $yaw = rad2deg(atan2(-$along[2], $along[0]));
        $frame = self::frameAt($w, $mount, $b['start']);
        $seat = self::apply($frame, $local);
        $above = self::add($seat, self::scale(self::rotate($frame['R'], [0.0, 1.0, 0.0]), (float) $p['lift_m']));
        [$stand, $heading] = self::standPose($w, $mount, $seat, (float) $p['stand_azimuth_deg'], (float) $p['stand_distance_m']);
        $heading = self::goTo($w, $b, $stand, $heading, $b['start'], $t0 + (int) round(0.5 * ($t1 - $t0)), self::WALK_MAX_MPS);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
        self::handKey($w, $b, $hand, $b['start'], self::frameAt($w, self::handParent($b, $hand), $b['start'])['p']);
        self::handKey($w, $b, $hand, $t1, self::holdingWrists($w, $actor, $material, $above, $t1)[0]);
        self::handKey($w, $b, $hand, $o1, self::holdingWrists($w, $actor, $material, $seat, $o1)[0]);
        self::attach($w, $b, $o1, $material, $mount);
        $settle = $o1 + (int) round(0.5 * ($b['end'] - $o1));
        $at = self::relative($frame, self::frameAt($w, $material, $o1)['p']);
        $held = self::mul(self::transpose($frame['R']), self::frameAt($w, $material, $o1)['R']);
        $turn = Moto3DCoordinates::normalizeDeg($yaw - rad2deg(atan2(-$held[2][0], $held[0][0])));
        $turn = $turn > 180 ? $turn - 360 : $turn;
        self::mechanism($w, $b, 'seat_position', $material, 'position', 'linear', [['t_ms' => $o1, 'value' => self::round($at)], ['t_ms' => $settle, 'value' => self::round($local)]]);
        self::mechanism($w, $b, 'seat_turn', $material, 'heading_deg', 'linear', [['t_ms' => $o1, 'value' => 0.0], ['t_ms' => $settle, 'value' => round($turn, 4)]]);
        self::handKey($w, $b, $hand, $b['end'], null);
        self::grip($w, $b, $hand, self::propGrip($w, $material, 'pinch'), $b['start'], $o1, $material);
        self::constraint($w, $b, 'seat', 'contact', $o1, $b['end'], $material, $mount, 'mechanical_contact', []);
        $b['values']['parent:mount'] = $mount;
        $b['times']['parent:mount'] = $o1;
        self::action($w, $b, $material, $seat);
    }

    private static function compileDeploySidestand(array &$w, array &$b): void
    {
        $p = $b['p'];
        $stand = $b['binding']['objects']['stand'];
        $partId = substr($stand, 5);
        [$a0, $a1] = $b['stage']['approach'];
        [$o0, $o1] = $b['stage']['operate'];
        [, $f1] = $b['stage']['finish'];
        $joint = null;

        foreach ((array) ($w['parts'][$partId]['joints'] ?? []) as $row) {
            if (($row['id'] ?? null) === $p['joint']) {
                $joint = $row;
            }
        }

        if ($joint === null) {
            self::problem($w, $b['about'], 'execution.ref_missing', "part {$partId} của mô hình 3D không có khớp {$p['joint']}.", ['path' => $b['about']['path'].'/parameters/joint', 'actual' => $p['joint']]);

            return;
        }

        $to = (float) $p['to_deg'];

        if (($joint['min'] !== null && $to < $joint['min']) || ($joint['max'] !== null && $to > $joint['max'])) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "khớp {$partId}.{$p['joint']} nhận {$joint['min']}–{$joint['max']} {$joint['unit']}, không nhận {$to}.", ['path' => $b['about']['path'].'/parameters/to_deg', 'expected' => [$joint['min'], $joint['max']], 'actual' => $to]);
        }

        $key = "joint:{$partId}.{$p['joint']}";
        $from = self::trackValue($w, $key, 'value', $b['start']) ?? 0.0;
        $kicked = $o1 - self::leaveMs($o1 - $o0);
        self::key($w, $b, $key, 'value', $a1, $from);
        self::key($w, $b, $key, 'value', $kicked, $to);
        $w['gen']['bindings'][$b['id']]['plan_keys'][] = "{$key}.value";
        $pivot = self::refWorld($w, $b['binding']['objects']['pivot'], $b['start']);
        $heading = self::vehicleHeading($w);
        $left = Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], $heading);
        $sideSign = self::dot(self::sub($pivot, self::vehicleAt($w, $b['start'])), $left) >= 0 ? 1.0 : -1.0;
        $tang = self::add($pivot, [0.0, -0.08, 0.0]);
        $floorPoint = self::floorBeside($w, self::vehicleSeat($w, $b), $sideSign * (float) $p['foot_spread_m'], 0.05);
        $floorPoint[1] = self::floor($w) + 0.04;
        $foot = $p['foot'];
        self::effectorKey($w, $b, $foot, $b['start'], $floorPoint);
        self::effectorKey($w, $b, $foot, $a1, self::add($tang, self::scale($left, $sideSign * 0.06)));
        self::effectorKey($w, $b, $foot, $kicked, self::add(self::flat($tang), [0.0, self::floor($w) + 0.06, 0.0]));
        self::effectorKey($w, $b, $foot, $o1, $floorPoint);
        self::effectorKey($w, $b, $foot, $f1, $floorPoint);
        $lean = -$sideSign * (float) $p['lean_deg'];
        $w['gen']['lean'] = [['t_ms' => $o1, 'deg' => 0.0], ['t_ms' => $o1 + (int) round(0.6 * ($f1 - $o1)), 'deg' => $lean]];
        $w['gen']['bindings'][$b['id']]['plan_keys'][] = 'vehicle_motion.lean_keys';
        self::constraint($w, $b, 'kick', 'contact', $a1, $kicked, $b['binding']['actor'].'.'.$foot, $stand, 'foot_support', []);
        self::constraint($w, $b, 'range', 'joint_limit', $o0, $b['end'], $stand, null, 'mechanical_contact', ['joint' => (string) $p['joint'], 'min' => (float) ($joint['min'] ?? -360), 'max' => (float) ($joint['max'] ?? 360)]);
        self::riderGrips($w, $b, $b['start']);
        self::action($w, $b, $stand, $pivot);
    }

    private static function compileTurnBars(array &$w, array &$b): void
    {
        $p = $b['p'];
        $partId = substr($b['binding']['objects']['steering'], 5);
        [, $o1] = $b['stage']['operate'];
        $joint = null;

        foreach ((array) ($w['parts'][$partId]['joints'] ?? []) as $row) {
            if (($row['id'] ?? null) === $p['joint']) {
                $joint = $row;
            }
        }

        if ($joint === null) {
            self::problem($w, $b['about'], 'execution.ref_missing', "part {$partId} của mô hình 3D không có khớp {$p['joint']}.", ['path' => $b['about']['path'].'/parameters/joint', 'actual' => $p['joint']]);

            return;
        }

        $to = (float) $p['to_deg'];

        if (($joint['min'] !== null && $to < $joint['min']) || ($joint['max'] !== null && $to > $joint['max'])) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "khớp {$partId}.{$p['joint']} nhận {$joint['min']}–{$joint['max']} {$joint['unit']}, không nhận {$to}.", ['path' => $b['about']['path'].'/parameters/to_deg', 'expected' => [$joint['min'], $joint['max']], 'actual' => $to]);
        }

        $key = "joint:{$partId}.{$p['joint']}";
        self::key($w, $b, $key, 'value', $b['start'], self::trackValue($w, $key, 'value', $b['start']) ?? 0.0);
        self::key($w, $b, $key, 'value', $o1, $to);
        $w['gen']['bindings'][$b['id']]['plan_keys'][] = "{$key}.value";
        self::riderGrips($w, $b, $b['start']);
        self::action($w, $b, $b['binding']['objects']['steering'], self::vehicleAt($w, $b['start']));
    }

    private static function compileDismountWalk(array &$w, array &$b): void
    {
        $p = $b['p'];
        $actor = $b['binding']['actor'];
        [, $o1] = $b['stage']['operate'];
        [$t0, $t1] = $b['stage']['travel'];
        $seat = self::refWorld($w, $b['binding']['objects']['seat'], $b['start']);
        $heading = self::vehicleHeading($w);
        $sign = $p['side'] === 'left' ? 1.0 : -1.0;
        $side = Moto3DCoordinates::rotateByHeading([$sign, 0.0, 0.0], $heading);
        $off = self::flat(self::add($seat, self::scale($side, 0.45)));
        $off[1] = self::floor($w);
        $face = Moto3DCoordinates::normalizeDeg($heading + (float) ($p['walk_azimuth_deg'] ?? ($sign > 0 ? 90.0 : 270.0)));
        $walk = Moto3DCoordinates::azimuthToDirection($face);
        $away = self::add($off, self::scale($walk, (float) $p['step_away_m']));
        self::rootKey($w, $b, $b['start'], $off, $heading);
        self::rootKey($w, $b, $o1, $off, $heading);
        $face = self::goTo($w, $b, $away, $face, $t0, $t1, (float) $p['max_speed_mps']);
        self::rootKey($w, $b, $b['end'], $away, $face);
        $w['people'][$actor]['seated'] = false;
        self::wornGear($w, $b);
        self::action($w, $b, 'vehicle', $seat);
    }

    private static function compileVehicleHold(array &$w, array &$b): void
    {
        $b['values']['vehicle_position'] = self::round(self::vehicleAt($w, $b['start']));
        self::action($w, $b, 'vehicle', self::vehicleAt($w, $b['start']));
    }

    /**
     * The person walks to SEAT_APPROACH_M in front of the seat and sits on its support point through the operate stage,
     * facing the way the seat faces (the heading_deg of its component: a chair has its back behind the person). A
     * heading_deg given turns a person on a stool; on a chair it is a conflict unless it is the way the chair faces. The
     * seated support lasts to the end of the shot, or until a stand_up ends it, and names the seat object it stands on.
     */
    private static function compileSitDown(array &$w, array &$b): void
    {
        $actor = (string) $b['binding']['actor'];
        $seat = (string) $b['binding']['objects']['seat'];
        $object = self::frameOf($w, $seat);
        $component = str_starts_with($object, 'object:') ? ($w['components'][substr($object, 7)] ?? null) : null;

        if ($component === null) {
            self::problem($w, $b['about'], 'execution.ref_missing', "Điểm ngồi {$seat} không thuộc một ghế của bối cảnh nên không biết ghế quay hướng nào — không dựng động tác ngồi.");

            return;
        }

        $point = self::frameAt($w, $seat, $b['start'])['p'];
        $ground = self::floor($w);
        $height = $point[1] - $ground;

        if ($height < self::SEAT_HEIGHT_M[0] || $height > self::SEAT_HEIGHT_M[1]) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "Mặt ngồi của {$component['id']} cao ".round($height, 3).' m trên sàn, ngoài khoảng '.self::SEAT_HEIGHT_M[0].'–'.self::SEAT_HEIGHT_M[1].' m người ngồi được.', ['expected' => self::SEAT_HEIGHT_M, 'actual' => round($height, 3)]);

            return;
        }

        $facing = Moto3DCoordinates::normalizeDeg((float) $component['heading_deg']);
        $given = $b['p']['heading_deg'] ?? null;
        $chair = (((array) ($component['params'] ?? []))['seat_kind'] ?? null) === 'chair';

        if ($given !== null && $chair && self::turnDeg((float) $given, $facing) > self::SEAT_FACING_SLACK_DEG) {
            self::problem($w, $b['about'], 'execution.parameter_invalid', "heading_deg {$given}° quay {$actor} lệch khỏi ghế tựa {$component['id']} (ghế quay {$facing}°, lưng ghế phải ở sau lưng người) — ghế tựa chỉ ngồi theo hướng của nó.", ['expected' => $facing, 'actual' => (float) $given]);

            return;
        }

        $heading = $given === null || $chair ? $facing : Moto3DCoordinates::normalizeDeg((float) $given);
        [$a0, $a1] = $b['stage']['approach'];
        [, $end] = $b['stage']['operate'];
        $position = [$point[0], $ground, $point[2]];
        self::goTo($w, $b, self::add($position, Moto3DCoordinates::rotateByHeading([0, 0, self::SEAT_APPROACH_M], $heading)), $heading, $a0, $a1, self::WALK_MAX_MPS);
        self::rootKey($w, $b, $end, $position, $heading);
        self::rootKey($w, $b, $b['end'], $position, $heading);
        self::constraint($w, $b, 'seat_support', 'support', $a1, $w['duration'], 'character:'.$actor, $seat, 'foot_support', [
            'posture' => 'sit_chair', 'position' => $position, 'heading_deg' => $heading, 'seat_height_m' => $height, 'seat_ref' => $seat, 'seat_object' => $object, 'persistent' => true,
            'transition' => [$a1, $end],
        ]);
        self::action($w, $b, $seat, $point);
    }

    /**
     * The person rises from the seat they sit on at the start of the operate stage (the seated support of a sit_down of the
     * shot, or the one the shot before left them on) to stand in front of it, far enough for the lower legs (0.22 of their
     * height, or half the seat depth and 0.08 of their height), facing the way they sat; the support ends with the stage.
     * Standing up with no seat under them, or from another seat than the one they sit on, is a conflict.
     */
    private static function compileStandUp(array &$w, array &$b): void
    {
        $actor = (string) $b['binding']['actor'];
        $seat = (string) $b['binding']['objects']['seat'];
        $object = self::frameOf($w, $seat);
        [$start, $end] = $b['stage']['operate'];
        $found = null;

        foreach ($w['gen']['items']['constraints'] as $k => $row) {
            if (($row['params']['posture'] ?? null) === 'sit_chair' && $row['subject'] === 'character:'.$actor
                && (($row['params']['throughout_shot'] ?? false) === true || ($row['start_ms'] <= $start && $row['end_ms'] >= $start))) {
                $found = $k;
            }
        }

        $sat = $found === null ? null : ($w['gen']['items']['constraints'][$found]['params']['seat_object'] ?? null);

        if ($found === null || ($sat !== null && $sat !== $object)) {
            self::problem($w, $b['about'], 'execution.ref_missing', $found === null
                ? "{$actor} không ngồi ghế nào lúc {$start} ms — đứng lên cần một lần ngồi xuống trước đó trong shot, hoặc tư thế ngồi shot trước để lại."
                : "{$actor} đang ngồi ở ".substr((string) $sat, 7).', không phải '.substr($object, 7).' mà bước đứng lên gọi tên.', ['t_ms' => $start]);
            self::action($w, $b, $seat, self::rootAt($w, $actor, $start)[0]);

            return;
        }

        $support = &$w['gen']['items']['constraints'][$found];
        $position = $support['params']['position'];
        $heading = (float) $support['params']['heading_deg'];
        $tall = self::heightOf($w, $actor);
        $depth = (float) ($w['components'][substr($object, 7)]['size'][2] ?? 0);
        $standing = self::add($position, Moto3DCoordinates::rotateByHeading([0, 0, max(0.22 * $tall, $depth / 2 + 0.08 * $tall)], $heading));
        $support['end_ms'] = $end;
        $support['params']['throughout_shot'] = false;
        $support['params']['transition_out'] = [$start, $end];
        unset($support);
        self::rootKey($w, $b, $start, $position, $heading);
        self::rootKey($w, $b, $end, $standing, $heading);
        self::rootKey($w, $b, $b['end'], $standing, $heading);
        self::action($w, $b, $seat, $position);
    }

    /** @return float how far apart two headings are, the short way round, in degrees (0–180) */
    private static function turnDeg(float $a, float $b): float
    {
        $turn = Moto3DCoordinates::normalizeDeg($a - $b);

        return min($turn, 360 - $turn);
    }

    /**
     * The person of the binding goes to stand at the work point during [t0, t1], at a walk of at most WALK_MAX_MPS (a max_speed_mps of the behavior is the speed of what it moves, not of the walk), and stays there to the end of the binding: where the stand parameters put them around the point in the frame of the target, facing it.
     */
    private static function standAt(array &$w, array &$b, string $target, array $point, int $t0, int $t1): void
    {
        [$stand, $heading] = self::standPose($w, $target, $point, (float) ($b['p']['stand_azimuth_deg'] ?? 0), (float) ($b['p']['stand_distance_m'] ?? 0.5));
        $heading = self::goTo($w, $b, $stand, $heading, $t0, $t1, self::WALK_MAX_MPS);
        self::rootKey($w, $b, $b['end'], $stand, $heading);
    }

    /**
     * @param  list<float>  $point  the world point the work starts at
     * @return int when the walk of the person of the binding to the stance of the work (standPose() around the point in the frame of the target, the stand parameters) ends inside the approach [t0, t1]: at 0.7 of it, so the hand takes the start of the work from where the body stands (approachAt()), or later when the walk needs longer at WALK_MAX_MPS, up to t1
     */
    private static function arrival(array $w, array $b, string $target, array $point, int $t0, int $t1): int
    {
        [$stand] = self::standPose($w, $target, $point, (float) ($b['p']['stand_azimuth_deg'] ?? 0), (float) ($b['p']['stand_distance_m'] ?? 0.5));
        $from = self::rootAt($w, (string) $b['binding']['actor'], $t0)[0];
        $need = (int) ceil(self::distance(self::flat($from), self::flat($stand)) / self::WALK_MAX_MPS * 1000 - 1e-9);

        return min($t1, max((int) round($t0 + 0.7 * ($t1 - $t0)), $t0 + $need));
    }

    /**
     * @param  list<float>  $point  the world point the hand takes on its way to the work (the start of the work, lifted off it)
     * @return int when the hand of a person who walks to the work in the approach [t0, t1] (standAt() up to arrival()) takes that point: at 0.7 of the stage, or later — the first SAMPLE_MS step, up to SAMPLE_MS before t1, at which the arm of the working pose of the action reaches the point from the root on the walk (rootAt(), shoulder(), REACH_SLACK_M) — so the hand never leaves for the work before the body has come near enough; at 0.7 when no step of the walk reaches it or the action has no working pose (reach() then says the numbers)
     */
    private static function approachAt(array $w, array $b, string $hand, array $point, int $t0, int $t1): int
    {
        $first = (int) round($t0 + 0.7 * ($t1 - $t0));
        $actor = (string) $b['binding']['actor'];
        $pose = self::KIND_POSE[$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor]['kind'] ?? ''] ?? null;

        if (! isset(self::POSES[$pose]) || ($w['people'][$actor]['seated'] ?? false)) {
            return $first;
        }

        $height = self::heightOf($w, $actor);
        $arm = (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;

        for ($t = $first; $t <= $t1 - self::SAMPLE_MS || $t === $first; $t += self::SAMPLE_MS) {
            [$root, $heading] = self::rootAt($w, $actor, $t);

            if (self::distance($point, self::shoulder($root, $heading, $pose, $hand, $height)) - $arm <= self::REACH_SLACK_M) {
                return $t;
            }
        }

        return $first;
    }

    /**
     * @return array{0: list<float>, 1: float} where a person stands to pick a thing up before carrying it to a mount: PICK_DISTANCE_M from it on the side of the mount, facing it
     */
    private static function pickPose(array $w, array $pick, array $mount): array
    {
        $toward = self::flat(self::sub($mount, $pick));
        $dir = self::distance($toward, [0.0, 0.0, 0.0]) < 1e-9 ? [0.0, 0.0, 1.0] : self::unit($toward);
        $stand = [$pick[0] + $dir[0] * self::PICK_DISTANCE_M, self::floor($w), $pick[2] + $dir[2] * self::PICK_DISTANCE_M];

        return [$stand, Moto3DCoordinates::directionToAzimuth(self::scale($dir, -1.0))];
    }

    /**
     * @return array{0: list<float>, 1: float} where a person stands to work at a point: at stand_distance_m from it, at stand_azimuth_deg around it in the frame of the target (0 = +Z of that frame), on the floor, facing the point; where they sit and the way they face while a seated support holds them at the start of the binding
     */
    private static function standPose(array $w, string $target, array $point, float $azimuth, float $distance): array
    {
        $at = $w['active_ms'] ?? 0;

        foreach ($w['gen']['items']['constraints'] as $constraint) {
            $params = $constraint['params'] ?? [];

            if (($params['posture'] ?? null) === 'sit_chair' && $constraint['subject'] === 'character:'.($w['active_actor'] ?? '')
                && ($params['transition'][1] ?? PHP_INT_MIN) <= $at && ($params['transition_out'][0] ?? PHP_INT_MAX) > $at) {
                return [$params['position'], (float) $params['heading_deg']];
            }
        }
        $frameHeading = match (true) {
            str_starts_with($target, 'object:') => (float) ($w['components'][substr($target, 7)]['heading_deg'] ?? 0),
            $target === 'world', str_starts_with($target, 'character:') => 0.0,
            str_starts_with($target, 'tool:') => 0.0,
            default => self::vehicleHeading($w),
        };
        $dir = Moto3DCoordinates::azimuthToDirection($azimuth + $frameHeading);
        $stand = [$point[0] + $dir[0] * $distance, self::floor($w), $point[2] + $dir[2] * $distance];
        $heading = $distance < 1e-6 ? $azimuth + $frameHeading + 180 : Moto3DCoordinates::directionToAzimuth([$point[0] - $stand[0], 0.0, $point[2] - $stand[2]]);

        return [$stand, Moto3DCoordinates::normalizeDeg($heading)];
    }

    /**
     * The root of the person of the binding from where it is at t0 to a place and heading at t1, at most at the speed given (else a duration conflict with the numbers).
     */
    /**
     * @return float the heading the arrival is keyed with: the one of the given direction nearest to the heading before (nearest()), which every later key of the person on that spot keeps, so no full turn is played
     */
    private static function goTo(array &$w, array &$b, array $to, float $heading, int $t0, int $t1, float $max, string $what = 'đi bộ'): float
    {
        $actor = $b['binding']['actor'];
        [$from, $was] = self::rootAt($w, $actor, $t0);
        $arrival = self::nearest($was, $heading);
        $path = [$from, $to];
        $carried = null;
        $load = $b['binding']['objects']['part'] ?? null;
        $mountFrame = isset($b['binding']['objects']['mount']) ? self::frameOf($w, $b['binding']['objects']['mount']) : '';
        if (in_array($b['behavior']['id'], ['walk_to', 'sit_down'], true) || ($b['behavior']['id'] === 'carry_place' && str_starts_with($mountFrame, 'object:'))) {
            $routing = $w['plan'];
            foreach ($routing['initial_state']['parts'] as &$part) {
                $part['parent'] = $w['part'][$part['part_id']]['parent'] ?? $part['parent'];
            }
            unset($part);
            if (is_string($load)) {
                $state = str_starts_with($load, 'part:') ? ($w['part'][substr($load, 5)] ?? []) : ($w['tool'][$load] ?? []);
                if (str_starts_with((string) ($state['parent'] ?? ''), 'hand:'.$actor.'.')) {
                    $size = str_starts_with($load, 'part:')
                        ? (isset($w['parts'][substr($load, 5)]['extent_mm']) ? Moto3DCoordinates::extentToThreeBox($w['parts'][substr($load, 5)]['extent_mm'], (float) ($w['model']['coordinate']['x_anchor_mm'] ?? 0))['size'] : null)
                        : (Moto3DPropCatalog::prop((string) ($w['resources'][$load]['prop_id'] ?? ''))['size_m'] ?? null);
                    if (is_array($size)) {
                        $scale = str_starts_with($load, 'tool:') ? (float) ($w['resources'][$load]['scale'] ?? 1) : 1.0;
                        $mount = $mountFrame;
                        $carried = Moto3DShotLayoutSolver::carrySweep(max($size[0], $size[2]) * $scale, $size[1] * $scale) + ['to_vehicle' => ! str_starts_with($mount, 'object:'), 'to' => str_starts_with($mount, 'object:') ? $mount : null];
                    }
                }
            }
            $route = Moto3DShotLayoutSolver::walkPath($routing, $w['model'], $from, $to, $carried);
            if ($route !== null) {
                $path = $route;
            } else {
                self::problem($w, $b['about'], 'execution.clearance_lost', "Không tìm được đường đi có đủ chỗ cho {$actor}".($carried === null ? '' : ' và vật đang mang').'; không đi xuyên vật cản.', ['t_ms' => $t0, 'expected' => ['body_radius_m' => Moto3DShotLayoutSolver::BODY_RADIUS_M, 'load' => $carried], 'actual' => ['from' => $from, 'to' => $to]]);
            }
        }
        self::rootKey($w, $b, $t0, $from, $was);
        $lengths = [0.0];
        for ($i = 1; $i < count($path); $i++) {
            $lengths[] = end($lengths) + self::distance(self::flat($path[$i - 1]), self::flat($path[$i]));
        }
        $distance = (float) end($lengths);
        for ($i = 1; $i < count($path) - 1; $i++) {
            $time = $t0 + (int) round(($t1 - $t0) * $lengths[$i] / max(1e-9, $distance));
            $turn = self::nearest($was, Moto3DCoordinates::directionToAzimuth(self::sub($path[$i + 1], $path[$i])));
            self::rootKey($w, $b, $time, $path[$i], $turn);
            if ($carried !== null && is_string($load)) {
                $point = self::add($path[$i], Moto3DCoordinates::rotateByHeading(self::scale($w['carry_at'][$load] ?? self::CARRY_AT, self::heightOf($w, (string) $actor)), $turn));
                if (is_array($w['carry_shift'][$load] ?? null)) {
                    $point = self::sub($point, Moto3DCoordinates::rotateByHeading($w['carry_shift'][$load], $turn));
                }
                [$at, $mirror] = self::holdingWrists($w, $actor, $load, $point, $time);
                if (is_array($w['carry_pair'][$load] ?? null)) {
                    $mirror = self::add($at, Moto3DCoordinates::rotateByHeading($w['carry_pair'][$load], $turn));
                }
                $holder = self::holdingHand($w, $actor, $load);
                $hands = ($b['p']['hands'] ?? 'one') === 'two' ? ['hand_l', 'hand_r'] : [(string) ($holder ?? $b['p']['hand'] ?? 'hand_r')];
                foreach ($hands as $hand) {
                    self::handKey($w, $b, $hand, $time, $hand === $holder ? $at : $mirror);
                }
            }
            $was = $turn;
        }
        self::rootKey($w, $b, $t1, $to, $arrival);
        self::speed($w, $b, $what, $distance, $t1 - $t0, $max);

        if ($distance > self::SAME_M && $max > 0) {
            $b['moves'][] = ['t0' => $t0, 't1' => $t1, 'need' => (int) ceil($distance / $max * 1000 - 1e-9)];
        }

        return $arrival;
    }

    /** @return float the heading closest to the one before that names the same direction, however many turns apart the two are given (fmod keeps the sign of its dividend, so the difference is brought into [0, 360) first) */
    private static function nearest(float $before, float $heading): float
    {
        $delta = fmod(fmod($heading - $before + 180.0, 360.0) + 360.0, 360.0) - 180.0;

        return round($before + $delta, 6);
    }

    private static function rootKey(array &$w, array &$b, int $t, array $position, float $heading): void
    {
        $actor = $b['binding']['actor'];
        $w['people'][$actor]['keys'][$t] = ['p' => $position, 'h' => $heading];
        ksort($w['people'][$actor]['keys']);
        self::key($w, $b, "character:{$actor}", 'position', $t, $position);
        self::key($w, $b, "character:{$actor}", 'heading_deg', $t, $heading);
    }

    /**
     * @return array{0: list<float>, 1: float} the root of a person at a time: the root keys generated so far, held before the first and after the last, else the plan's initial state
     */
    private static function rootAt(array $w, string $actor, int $t): array
    {
        $person = $w['people'][$actor] ?? ['keys' => [], 'position' => [0.0, 0.0, 0.0], 'heading' => 0.0];

        if ($person['keys'] === []) {
            return [$person['position'], $person['heading']];
        }

        $times = array_keys($person['keys']);

        if ($t <= $times[0]) {
            return [$person['keys'][$times[0]]['p'], $person['keys'][$times[0]]['h']];
        }

        for ($i = 1; $i < count($times); $i++) {
            if ($t <= $times[$i]) {
                $a = $person['keys'][$times[$i - 1]];
                $c = $person['keys'][$times[$i]];
                $s = ($t - $times[$i - 1]) / max(1, $times[$i] - $times[$i - 1]);

                return [self::lerp($a['p'], $c['p'], $s), $a['h'] + ($c['h'] - $a['h']) * $s];
            }
        }

        $last = $person['keys'][$times[count($times) - 1]];

        return [$last['p'], $last['h']];
    }

    /** A wrist key at the start of the binding of a hand that already holds something; also at 0 ms when nothing earlier in the shot keys that wrist, so what is held from the first frame is held there from the first frame. */
    private static function holdKey(array &$w, array &$b, string $hand, array $position): void
    {
        $track = $w['gen']['tracks']['effector:'.$b['binding']['actor'].'.'.$hand.'|position'] ?? null;
        $earlier = $track !== null && $track['keys'] !== [] && min(array_keys($track['keys'])) < $b['start'];
        self::handKey($w, $b, $hand, $b['start'], $position);

        if ($b['start'] > 0 && ! $earlier) {
            self::handKey($w, $b, $hand, 0, $position);
        }
    }

    /** A key of the wrist of a hand of the person of the binding; null puts it at the lean pose of the body at that time. */
    private static function handKey(array &$w, array &$b, string $hand, int $t, ?array $position): void
    {
        self::effectorKey($w, $b, $hand, $t, $position ?? self::restHand($w, $b['binding']['actor'], $hand, $t));
    }

    private static function effectorKey(array &$w, array &$b, string $effector, int $t, array $position): void
    {
        self::key($w, $b, 'effector:'.$b['binding']['actor'].'.'.$effector, 'position', $t, $position);
    }

    /** @return list<float> the wrist of a hand at the lean pose of the body (character-rig.js poseTargets lean) */
    private static function restHand(array $w, string $actor, string $hand, int $t): array
    {
        [$root, $heading] = self::rootAt($w, $actor, $t);
        $h = self::heightOf($w, $actor);

        return self::add($root, Moto3DCoordinates::rotateByHeading([($hand === 'hand_l' ? 1 : -1) * 0.14 * $h, 0.55 * $h, 0.25 * $h], $heading));
    }

    /**
     * Wrist keys that put the tip of a held tool on each point given (null: the lean pose); the tool hangs on the wrist frame turned by the body heading at that time.
     *
     * @param  list<array{0: int, 1: ?list<float>}>  $keys
     */
    private static function toolPath(array &$w, array &$b, string $tool, string $hand, array $keys): void
    {
        $tip = self::tipInHand($w, $tool);

        foreach ($keys as [$t, $point]) {
            if ($point === null) {
                self::handKey($w, $b, $hand, $t, null);

                continue;
            }

            $heading = self::rootAt($w, $b['binding']['actor'], $t)[1];
            self::handKey($w, $b, $hand, $t, self::sub($point, Moto3DCoordinates::rotateByHeading($tip, $heading)));
        }
    }

    /** A rigid tool turns about the authored world axis; its grip stays at the driven wrist and its tip stays at the fastener. */
    private static function turnFasteningTool(array &$w, array &$b, string $tool, string $hand, array $point, array $axis, int $a0, int $a1, int $o0, int $o1, int $f0, int $f1): void
    {
        if (! in_array($w['execution']['schema_version'] ?? '', ['1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0', '1.7.0'], true)) {
            self::problem($w, $b['about'], 'execution.runtime_unsupported', 'Hành vi siết phiên bản 2 cần execution schema 1.1.0 trở lên.');

            return;
        }
        $grip = self::propPoint($w, $tool, 'grip') ?? [0.0, 0.0, 0.0];
        $stroked = ($b['behavior']['version'] ?? 1) >= 3 && $w['resources'][$tool]['prop_id'] === 'hex_key';
        if ($stroked && ! in_array($w['execution']['schema_version'] ?? '', ['1.5.0', '1.6.0', '1.7.0'], true)) {
            self::problem($w, $b['about'], 'execution.runtime_unsupported', 'Nhịp siết khóa lục giác phiên bản 3 cần execution schema 1.5.0.');

            return;
        }
        $catalogPoints = Moto3DPropCatalog::propPoints((string) $w['resources'][$tool]['prop_id'], (float) $w['tool'][$tool]['scale']);
        $tipPoint = null;
        foreach ($catalogPoints as $candidate) {
            if ($candidate['kind'] === 'tool_tip') {
                $tipPoint = $candidate;
                break;
            }
        }
        $tip = self::vec($tipPoint['position'] ?? [0.0, 0.0, 0.0]);
        $base = $w['tool'][$tool]['local'];
        $heading = self::rootAt($w, $b['binding']['actor'], $a1)[1];
        $localAxis = Moto3DCoordinates::rotateByHeading($axis, -$heading);
        // A catalog tool's tip normal points into the fastener, opposite the authored outward axis.
        $tipNormal = self::vec($tipPoint['normal'] ?? [0.0, -1.0, 0.0]);
        $from = self::unit(self::rotate($base['R'], self::scale($tipNormal, -1)));
        $cross = self::cross($from, $localAxis);
        $dot = max(-1, min(1, self::dot($from, $localAxis)));
        $crossLength = sqrt(self::dot($cross, $cross));
        $alignAxis = $crossLength > 1e-8 ? self::scale($cross, 1 / $crossLength)
            : self::unit(self::cross($from, abs($from[1]) < 0.9 ? [0.0, 1.0, 0.0] : [1.0, 0.0, 0.0]));
        $aligned = self::mul(self::axisRotation($alignAxis, rad2deg(acos($dot))), $base['R']);
        $rotations = [['t_ms' => $a0, 'value' => self::eulerDeg($base['R'])]];
        $positions = [['t_ms' => $a0, 'value' => $base['p']]];
        $handRotations = [];
        $handBasis = $hand === 'hand_r' ? [[0.0, 0.0, 1.0], [0.0, 1.0, 0.0], [-1.0, 0.0, 0.0]] : [[0.0, 0.0, -1.0], [0.0, 1.0, 0.0], [1.0, 0.0, 0.0]];
        $orient = static fn (array $rotation, float $heading): array => self::eulerDeg(self::mul(self::euler([0.0, $heading, 0.0]), self::mul($rotation, $handBasis)));
        if ($stroked) {
            $handRotations[] = ['t_ms' => $a0, 'rotation_deg' => $orient($base['R'], self::rootAt($w, $b['binding']['actor'], $a0)[1])];
        }
        $handTrack = 'effector:'.$b['binding']['actor'].'.'.$hand.'|position';
        foreach (array_keys($w['gen']['tracks'][$handTrack]['keys'] ?? []) as $time) {
            if ($time >= $a1 && $time <= $o1) {
                unset($w['gen']['tracks'][$handTrack]['keys'][$time]);
            }
        }
        $last = null;
        $put = static function (int $time, array $rotation, array $tipWorld, bool $serialize = true) use (&$w, &$b, $hand, $grip, $tip, &$rotations, &$positions, &$last, $stroked, $orient, &$handRotations): void {
            $position = self::scale(self::rotate($rotation, $grip), -1);
            $offset = self::add($position, self::rotate($rotation, $tip));
            $headingNow = self::rootAt($w, $b['binding']['actor'], $time)[1];
            self::handKey($w, $b, $hand, $time, self::sub($tipWorld, Moto3DCoordinates::rotateByHeading($offset, $headingNow)));
            if ($serialize) {
                $rotations[] = ['t_ms' => $time, 'value' => self::eulerDeg($rotation)];
                $positions[] = ['t_ms' => $time, 'value' => self::round($position)];
                if ($stroked) {
                    $handRotations[] = ['t_ms' => $time, 'rotation_deg' => $orient($rotation, $headingNow)];
                }
            }
            $last = ['p' => $position, 'R' => $rotation];
        };
        if (self::refined($w)) {
            // Execution 1.7.0: while the tool is brought to the fastener it turns about the alignment axis with its grip
            // kept in the hand: keys at most 8° and 40 ms apart, each with the origin offset of its own rotation. Two keys
            // interpolated component by component cut the arc and let the handle drift off the hand (up to 36 mm on a
            // screwdriver).
            $alignDeg = rad2deg(acos($dot));
            $samples = max((int) ceil($alignDeg / 8), (int) ceil(($a1 - $a0) / 40));
            for ($i = 1; $i < $samples; $i++) {
                $fraction = $i / $samples;
                $time = $a0 + (int) round(($a1 - $a0) * $fraction);
                if ($time <= $a0 || $time >= $a1) {
                    continue;
                }
                $rotation = self::mul(self::axisRotation($alignAxis, $alignDeg * $fraction), $base['R']);
                $rotations[] = ['t_ms' => $time, 'value' => self::eulerDeg($rotation)];
                $positions[] = ['t_ms' => $time, 'value' => self::round(self::scale(self::rotate($rotation, $grip), -1))];
            }
        }
        $put($a1, $aligned, $point);
        // At most 10 degrees per key and 50 ms per key: interpolation error stays below the tool-tip tolerance.
        $turns = (float) $b['p']['turns'];
        if ($stroked) {
            $total = 360 * $turns;
            $count = (int) ceil($total / 120);
            $resetMs = 300;
            $activeMs = $o1 - $o0 - ($count - 1) * $resetMs;
            if ($activeMs < 120 * $count) {
                self::problem($w, $b['about'], 'execution.duration_conflict', 'Thời gian thao tác quá ngắn cho '.$count.' nhịp siết và '.($count - 1).' lần rút/lắp khóa; tăng thời lượng hoặc chia thành nhiều thao tác.');

                return;
            }
            $span = static function (int $from, int $to, float $angle0, float $angle1, array $tip0, array $tip1) use ($put, $localAxis, $aligned): void {
                $samples = max(1, (int) ceil(abs($angle1 - $angle0) / 8), (int) ceil(($to - $from) / 40));
                for ($i = 0; $i <= $samples; $i++) {
                    $fraction = $i / $samples;
                    $rotation = self::mul(self::axisRotation($localAxis, $angle0 + ($angle1 - $angle0) * $fraction), $aligned);
                    $put($from + (int) round(($to - $from) * $fraction), $rotation, self::lerp($tip0, $tip1, $fraction));
                }
            };
            $cursor = $o0;
            $cumulative = 0.0;
            $contacts = [];
            $boltKeys = [['t_ms' => $o0, 'value' => 0.0]];
            for ($stroke = 0; $stroke < $count; $stroke++) {
                $angle = min(120.0, $total - $cumulative);
                $end = $stroke === $count - 1 ? $o1 : $cursor + (int) round($activeMs * $angle / $total);
                $span($cursor, $end, 0, $angle, $point, $point);
                $contacts[] = [$stroke === 0 ? $a1 : $cursor, $end];
                $boltKeys[] = ['t_ms' => $cursor, 'value' => $cumulative];
                $cumulative += $angle;
                $boltKeys[] = ['t_ms' => $end, 'value' => $cumulative];
                if ($stroke < $count - 1) {
                    $raised = self::add($point, self::scale($axis, 0.012));
                    $span($end, $end + 60, $angle, $angle, $point, $raised);
                    $span($end + 60, $end + 240, $angle, 0, $raised, $raised);
                    $span($end + 240, $end + $resetMs, 0, 0, $raised, $point);
                    $cursor = $end + $resetMs;
                    $boltKeys[] = ['t_ms' => $cursor, 'value' => $cumulative];
                }
            }
            $b['tool_strokes'] = ['contacts' => $contacts];
        } else {
            $samples = min(480, max(2, (int) ceil(abs($turns) * 36), (int) ceil(($o1 - $o0) / 50)));
            for ($i = 0; $i <= $samples; $i++) {
                $time = $o0 + (int) round(($o1 - $o0) * $i / $samples);
                $rotation = self::mul(self::axisRotation($localAxis, 360 * $turns * $i / $samples), $aligned);
                $put($time, $rotation, $point);
            }
        }
        $put((int) round($f0 + 0.5 * ($f1 - $f0)), $last['R'], self::add($point, self::scale($axis, 0.05)), false);
        // Deduplicate stage-boundary keys, preserving the final authored value at each time.
        $unique = static function (array $keys): array {
            $byTime = array_column($keys, null, 't_ms');
            ksort($byTime);

            return array_values($byTime);
        };
        if ($stroked) {
            $b['tool_strokes']['hand_rotations'] = $unique($handRotations);
            foreach ($w['gen']['items']['mechanisms'] as &$mechanism) {
                if ($mechanism['id'] === $b['id'].'.turn') {
                    $mechanism['keys'] = $unique($boltKeys);
                }
            }
            unset($mechanism);
            if (count($unique($rotations)) > 512) {
                self::problem($w, $b['about'], 'execution.duration_conflict', 'Số nhịp siết vượt giới hạn khóa chuyển động; chia thành nhiều thao tác.');

                return;
            }
        }
        self::mechanism($w, $b, 'tool_rotation', $tool, 'rotation_deg', 'linear', $unique($rotations));
        self::mechanism($w, $b, 'tool_grip_offset', $tool, 'position', 'linear', $unique($positions));
        $w['tool'][$tool]['local'] = $last;
    }

    private static function axisRotation(array $axis, float $degrees): array
    {
        [$x, $y, $z] = self::unit($axis);
        $c = cos(deg2rad($degrees));
        $s = sin(deg2rad($degrees));
        $v = 1 - $c;

        return [[$x * $x * $v + $c, $x * $y * $v - $z * $s, $x * $z * $v + $y * $s],
            [$y * $x * $v + $z * $s, $y * $y * $v + $c, $y * $z * $v - $x * $s],
            [$z * $x * $v - $y * $s, $z * $y * $v + $x * $s, $z * $z * $v + $c]];
    }

    /** @param list<list<float>> $path the tool tip along a path at an even speed over [t0, t1] */
    private static function toolAlong(array &$w, array &$b, string $tool, string $hand, array $path, int $t0, int $t1): void
    {
        $keys = [];

        foreach (self::samples($path, $t0, $t1) as [$t, $point]) {
            $keys[] = [$t, $point];
        }

        self::toolPath($w, $b, $tool, $hand, $keys);
    }

    /** @param list<list<float>> $path the wrist along a path at an even speed over [t0, t1] */
    private static function along(array &$w, array &$b, string $hand, array $path, int $t0, int $t1): void
    {
        foreach (self::samples($path, $t0, $t1) as [$t, $point]) {
            self::handKey($w, $b, $hand, $t, $point);
        }
    }

    /**
     * @param  list<list<float>>  $path
     * @return list<array{0: int, 1: list<float>}> the path over [t0, t1] as an along_path mark drawn over it is revealed (revealShareAt()): one sample per SAMPLE_MS and every corner of the path at the whole ms it is reached, each at the point the mark has reached then, so what is keyed on them and the head of the mark are at one point at every time
     */
    private static function samples(array $path, int $t0, int $t1): array
    {
        $count = max(1, (int) ceil(($t1 - $t0) / self::SAMPLE_MS));
        $times = [];

        for ($k = 0; $k <= $count; $k++) {
            $times[$t0 + (int) round(($t1 - $t0) * $k / $count)] = true;
        }

        foreach (self::vertexTimes($path, $t0, $t1) as $t) {
            $times[$t] = true;
        }

        ksort($times);
        $out = [];

        foreach (array_keys($times) as $t) {
            $out[] = [$t, self::pathPoint($path, self::revealShareAt($path, $t0, $t1, $t))];
        }

        return $out;
    }

    /**
     * @param  list<list<float>>  $path
     * @return list<int> the whole ms at which an along_path mark drawn over [t0, t1] reaches each vertex of its path: t0 for the first, t0 + round((t1 − t0) × run / length) for the next ones, t1 for the last (surface-marks.js vertexTimes())
     */
    private static function vertexTimes(array $path, int $t0, int $t1): array
    {
        $length = self::length($path);
        $last = count($path) - 1;
        $times = [$t0];
        $run = 0.0;

        for ($i = 1; $i <= $last; $i++) {
            $run += self::distance($path[$i - 1], $path[$i]);
            $times[] = $i === $last ? $t1 : ($length > 0 ? $t0 + (int) round(($t1 - $t0) * $run / $length) : $t0);
        }

        return $times;
    }

    /**
     * @param  list<list<float>>  $path
     * @return float the share of the length of the path an along_path mark drawn over [t0, t1] has revealed at t: it reaches each vertex at its whole ms (vertexTimes()) and runs at an even speed from one vertex to the next; a vertex reached at the same ms as the next one is passed at once (surface-marks.js revealShare())
     */
    private static function revealShareAt(array $path, int $t0, int $t1, int $t): float
    {
        $length = self::length($path);

        if ($t1 <= $t0) {
            return $t >= $t0 ? 1.0 : 0.0;
        }

        if ($t <= $t0) {
            return 0.0;
        }

        if ($t >= $t1 || $length <= 0 || count($path) < 2) {
            return 1.0;
        }

        $times = self::vertexTimes($path, $t0, $t1);
        $run = 0.0;

        for ($i = 1; $i < count($path); $i++) {
            $step = self::distance($path[$i - 1], $path[$i]);

            if ($times[$i - 1] <= $t && $t < $times[$i]) {
                return ($run + $step * ($t - $times[$i - 1]) / ($times[$i] - $times[$i - 1])) / $length;
            }

            $run += $step;
        }

        return 1.0;
    }

    /** @return list<float> the point at a share of the arc length of a path */
    private static function pathPoint(array $path, float $share): array
    {
        $length = self::length($path);

        if ($length <= 0 || count($path) < 2) {
            return $path[0];
        }

        $goal = max(0.0, min(1.0, $share)) * $length;
        $run = 0.0;

        for ($i = 1; $i < count($path); $i++) {
            $step = self::distance($path[$i - 1], $path[$i]);

            if ($run + $step >= $goal - 1e-12) {
                return self::lerp($path[$i - 1], $path[$i], $step > 0 ? ($goal - $run) / $step : 0.0);
            }

            $run += $step;
        }

        return $path[count($path) - 1];
    }

    /** Feet from where they are (the foot rests the binding names, else the floor) down to the floor beside the seat, locked there. */
    private static function footDown(array &$w, array &$b, array $feet, array $seat, float $spread, float $forward, int $t0, int $t1, array $objects): void
    {
        $actor = $b['binding']['actor'];

        foreach ($feet as $foot => $sign) {
            $floor = self::floorBeside($w, $seat, $sign * $spread, $forward);
            $floor[1] = self::floor($w) + 0.039 * self::heightOf($w, (string) $actor);
            $peg = $objects[$foot === 'foot_l' ? 'peg_l' : 'peg_r'] ?? null;
            $startAt = is_string($peg) ? self::refWorld($w, $peg, $t0) : $floor;
            self::effectorKey($w, $b, $foot, $t0, $startAt);
            self::effectorKey($w, $b, $foot, $t1, $floor);
            self::effectorKey($w, $b, $foot, $b['end'], $floor);
            self::constraint($w, $b, 'lock_'.$foot, 'foot_lock', $t1, $b['end'], "{$actor}.{$foot}", null, 'foot_support', []);
        }
    }

    /**
     * Where a seated rider sets a foot on the floor: under the seat moved across the vehicle (+ to its left) and along it
     * (+ ahead), on the floor. One rule for every foot a rider puts down (ride_in_stop at the stop, deploy_sidestand
     * before and after the kick), so the leg comes down beside the seat and not over a stand swung down at its pivot.
     *
     * @param  list<float>  $seat  the seat of the vehicle, world
     * @return list<float>
     */
    private static function floorBeside(array $w, array $seat, float $lateral, float $forward): array
    {
        $heading = self::vehicleHeading($w);
        $point = self::add(self::flat(self::add($seat, self::scale(Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], $heading), $lateral))), self::scale(Moto3DCoordinates::rotateByHeading([0.0, 0.0, 1.0], $heading), $forward));
        $point[1] = self::floor($w);

        return $point;
    }

    /** The gear a rider still wears from an earlier shot (worn_head, worn_glove_l, worn_glove_r roles): worn over the whole binding. */
    private static function wornGear(array &$w, array &$b): void
    {
        $objects = $b['binding']['objects'];

        foreach (['worn_head' => 'head', 'worn_glove_l' => 'hand_l', 'worn_glove_r' => 'hand_r'] as $role => $slot) {
            if (is_string($objects[$role] ?? null)) {
                self::constraint($w, $b, $role, 'wear', $b['start'], $b['end'], $b['binding']['actor'].'.'.$slot, null, 'mechanical_contact', ['slot' => $slot, 'item' => $objects[$role]]);
            }
        }
    }

    /** The hands of a rider on the grips of the binding from a time on (plan contacts on the grip anchors). */
    private static function riderGrips(array &$w, array &$b, int $t): void
    {
        self::wornGear($w, $b);
        $objects = $b['binding']['objects'];
        $actor = $b['binding']['actor'];
        $action = &$w['gen']['actions'][$b['binding']['step_id'].'|'.$actor];

        foreach (['grip_l' => 'hand_l', 'grip_r' => 'hand_r'] as $role => $hand) {
            if (! is_string($objects[$role] ?? null)) {
                continue;
            }

            $anchor = self::anchorOf($w, $objects[$role]);

            if ($anchor !== null) {
                $action['contacts'][] = ['effector' => "{$actor}.{$hand}", 'anchor' => $anchor, 't_ms' => $t, 'release_ms' => null];
            }

            self::grip($w, $b, $hand, 'power', $t, $b['end'], $objects[$role]);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the speed profile of a ride_in_stop binding: time, distance from its start and speed, one row per SAMPLE_MS
     */
    private static function rideProfile(array $params, array $segments, int $start, int $end): array
    {
        $stage = [];

        foreach ($segments as $segment) {
            $stage[$segment['stage']] = [$segment['start_ms'], $segment['end_ms']];
        }

        $from = (float) $params['speed_from_mps'];
        $to = (float) $params['speed_to_mps'];
        $speedAt = static function (float $t) use ($params, $stage, $from, $to, $start, $end): float {
            if ($params['portion'] === 'ride_in') {
                return $from + ($to - $from) * ($t - $start) / max(1, $end - $start);
            }

            [$o0, $o1] = $stage['operate'];

            return match (true) {
                $t <= $o0 => $from,
                $t >= $o1 => 0.0,
                default => $from * (1 - ($t - $o0) / max(1, $o1 - $o0)),
            };
        };
        $rows = [];
        $distance = 0.0;
        $previous = (float) $start;
        $count = max(2, (int) ceil(($end - $start) / self::SAMPLE_MS));

        for ($k = 0; $k <= $count; $k++) {
            $t = $start + (int) round(($end - $start) * $k / $count);
            $distance += ($speedAt($previous) + $speedAt((float) $t)) / 2 * ($t - $previous) / 1000;
            $rows[] = ['t' => $t, 'd' => $distance, 'v' => $speedAt((float) $t)];
            $previous = (float) $t;
        }

        return $rows;
    }

    /** A duration conflict when covering a distance in a time needs more than the limit given. */
    private static function speed(array &$w, array &$b, string $what, float $distance, int $ms, float $max, ?string $label = null, string $unit = 'm/s'): void
    {
        if ($unit === 'm') {
            if ($distance > $max + 1e-9) {
                self::problem($w, $b['about'], 'execution.duration_conflict', "{$label} là ".round($distance, 3)." m, động tác {$b['behavior']['id']} chỉ cho tối đa {$max} m.", ['t_ms' => $b['start'], 'expected' => $max, 'actual' => round($distance, 3)]);
            }

            return;
        }

        if ($distance <= self::SAME_M) {
            return;
        }

        $needed = (int) ceil($distance / $max * 1000);

        if ($ms <= 0 || $distance / ($ms / 1000) > $max + 1e-9) {
            self::problem($w, $b['about'], 'execution.duration_conflict', "{$what} cần đi ".round($distance, 3)." m trong {$ms} ms (".($ms > 0 ? round($distance / ($ms / 1000), 2) : '∞')." m/s), chính sách {$b['behavior']['id']} cho tối đa {$max} m/s — cần ít nhất {$needed} ms cho chặng này trong bước {$b['start']}–{$b['end']} ms; kiểm tra bố trí và phân bổ của bộ giải trước, chưa kết luận nguồn sai, không tự tăng tốc hay sửa ShotSpec.", ['t_ms' => $b['start'], 'expected' => ['max_mps' => $max, 'min_ms' => $needed], 'actual' => ['distance_m' => round($distance, 3), 'ms' => $ms, 'mps' => $ms > 0 ? round($distance / ($ms / 1000), 3) : null]]);
        }
    }

    /**
     * A tool the behavior works with that is not in the hand it works with at the start of the binding: taken from where it lies (fetchTool) when the held rule of the behavior names its role and the behavior has a grasp stage, else a problem.
     *
     * @param  ?array{0: list<float>, 1: float}  $workStand  where the binding stands to work and its heading (standPose), where a take steps to when the tool is in reach from there
     * @return ?array{at: int, tip: list<float>} what fetchTool gives when the binding takes the tool; null when it is in hand already (or cannot be taken)
     */
    private static function needInHand(array &$w, array &$b, string $tool, string $hand, string $role = 'tool', ?array $workStand = null): ?array
    {
        $wanted = 'hand:'.$b['binding']['actor'].'.'.($hand === 'hand_l' ? 'l' : 'r');
        $parent = $w['tool'][$tool]['parent'] ?? null;

        if ($parent === $wanted) {
            return null;
        }

        $rule = Moto3DBehaviorCatalog::held($b['behavior']);

        if ($rule !== null && in_array($role, $rule['roles'], true) && isset($b['stage']['grasp']) && is_string($parent) && ! str_starts_with($parent, 'hand:')) {
            return self::fetchTool($w, $b, $tool, $hand, $workStand);
        }

        self::problem($w, $b['about'], 'execution.ref_missing', "{$tool} phải ở trong {$wanted} khi bước bắt đầu ({$b['start']} ms) — hiện ở ".($parent ?? '—').'.', ['t_ms' => $b['start'], 'expected' => $wanted, 'actual' => $parent]);

        return null;
    }

    /**
     * A hand the binding leaves free takes, before the binding ends, the tool the next binding of the same person works
     * with in that hand, when it lies within reach (not in a hand): the take of fetchTool — the wrist from the rest pose to
     * the grip point by FETCH_REACH_SHARE of the unheld grasp stage of the next behavior, the tool on the hand at its end
     * — then back to the rest pose with it by the end of the binding (leaveMs), so the next binding starts with the tool
     * in hand (the held rule of its behavior). Nothing is taken when the binding works or holds with that hand, does not
     * write it, is shorter than the take and the way back, or stands where the grip is out of reach (the person does not
     * step away from the work for it); the next binding then takes the tool in its own grasp stage or says why it cannot.
     */
    private static function fetchAhead(array &$w, array &$b): void
    {
        $actor = (string) $b['binding']['actor'];
        $next = null;

        foreach ($w['order'] ?? [] as $row) {
            if (($row['actor'] ?? null) === $actor && (string) ($row['binding_id'] ?? '') !== $b['id'] && (int) ($row['start_ms'] ?? -1) >= $b['end']) {
                $next = $row;

                break;
            }
        }

        $behavior = $next === null ? null : Moto3DBehaviorCatalog::behavior((string) ($next['behavior_id'] ?? ''), $w['execution']['pins']['behaviors']['sha256'] ?? null);
        $rule = $behavior === null ? null : Moto3DBehaviorCatalog::held($behavior);

        if ($rule === null || ! isset($rule['unheld_stage_min_ms']['grasp'])) {
            return;
        }

        $p = Moto3DBehaviorCatalog::parameters($behavior, (array) ($next['parameters'] ?? []));
        $t0 = $b['end'] - self::leaveMs($b['end'] - $b['start']) - (int) $rule['unheld_stage_min_ms']['grasp'];
        $t1 = $b['end'] - self::leaveMs($b['end'] - $b['start']);
        $writes = $w['gen']['bindings'][$b['id']]['writes'] ?? [];

        if ($t0 < $b['start']) {
            return;
        }

        foreach ($rule['roles'] as $role) {
            $tool = $next['objects'][$role] ?? null;
            $hand = $p[self::HELD_HANDS[$role] ?? ''] ?? null;
            $parent = is_string($tool) ? ($w['tool'][$tool]['parent'] ?? null) : null;
            $used = array_filter($w['gen']['items']['hand_actions'], static fn (array $row): bool => $row['binding_id'] === $b['id'] && $row['hand'] === $hand);

            if (! is_string($hand) || ! is_string($parent) || str_starts_with($parent, 'hand:') || $used !== [] || isset($w['gen']['tracks']["effector:{$actor}.{$hand}|position"]['owners'][$b['id']])
                || self::toolInHand($w, $actor, $hand) !== null || ! in_array("effector:{$actor}.{$hand}.position", $writes, true) || ! in_array("hand:{$actor}.{$hand}.grip", $writes, true)) {
                continue;
            }

            $grip = self::apply(self::frameAt($w, $tool, $t0), self::propKindPoint($w, $tool, 'grip') ?? [0.0, 0.0, 0.0]);
            [$root, $heading] = self::rootAt($w, $actor, $t0);
            $height = self::heightOf($w, (string) $actor);
            $arm = (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;

            if (min(array_map(static fn (string $pose): float => self::distance($grip, self::shoulder($root, $heading, $pose, $hand, $height)), ['lean', 'crouch', 'deep_crouch'])) > $arm + self::REACH_SLACK_M) {
                continue;
            }

            self::handKey($w, $b, $hand, $t0, null);
            self::handKey($w, $b, $hand, $t0 + (int) round(self::FETCH_REACH_SHARE * ($t1 - $t0)), $grip);
            self::handKey($w, $b, $hand, $t1, $grip);
            self::attach($w, $b, $t1, $tool, self::handParent($b, $hand));
            self::handKey($w, $b, $hand, $b['end'], null);
            self::grip($w, $b, $hand, self::propGrip($w, $tool, 'flat'), $t0 + (int) round(self::FETCH_REACH_SHARE * ($t1 - $t0)), $b['end'], $tool);
        }
    }

    /**
     * Takes a tool from where it lies (not in a hand) over the grasp stage of the binding. When the arm (upper + lower,
     * from the shoulder of the lean, crouch or full-squat pose, as reach() measures) cannot reach its grip point from
     * where the person stands, the person steps, at most at WALK_MAX_MPS, to the work stand of the binding when the grip
     * is in reach from there, else PICK_DISTANCE_M from the tool on the side of the work. The wrist goes from the rest
     * pose to the grip point (the catalogue point of kind grip, else the origin of the tool) by FETCH_REACH_SHARE of the
     * stage and holds there; the tool hangs on that hand from the end of the stage (keep_world).
     *
     * @param  ?array{0: list<float>, 1: float}  $workStand
     * @return array{at: int, tip: list<float>} when the hand takes hold of the tool and where its tip is at the end of the stage
     */
    private static function fetchTool(array &$w, array &$b, string $tool, string $hand, ?array $workStand = null): array
    {
        [$g0, $g1] = $b['stage']['grasp'];
        $frame = self::frameAt($w, $tool, $g0);
        $grip = self::apply($frame, self::propKindPoint($w, $tool, 'grip') ?? [0.0, 0.0, 0.0]);
        $tip = self::apply($frame, self::propKindPoint($w, $tool, 'tool_tip') ?? self::propKindPoint($w, $tool, 'contact') ?? [0.0, 0.0, 0.0]);
        $reached = $g0 + (int) round(self::FETCH_REACH_SHARE * ($g1 - $g0));
        [$root, $heading] = self::rootAt($w, $b['binding']['actor'], $g0);
        $height = self::heightOf($w, (string) $b['binding']['actor']);
        $arm = (self::BODY['upper_arm'] + self::BODY['lower_arm']) * $height;
        $reaches = static fn (array $at, float $facing): bool => min(array_map(static fn (string $pose): float => self::distance($grip, self::shoulder($at, $facing, $pose, $hand, $height)), ['lean', 'crouch', 'deep_crouch'])) <= $arm + self::REACH_SLACK_M;

        if (! $reaches($root, $heading)) {
            $work = self::refWorld($w, (string) (array_values(array_diff_key((array) $b['binding']['objects'], array_flip(['tool', 'marker'])))[0] ?? 'vehicle'), $g0);
            [$stand, $face] = $workStand !== null && $reaches($workStand[0], $workStand[1]) ? $workStand : self::pickPose($w, $grip, $work);
            self::goTo($w, $b, $stand, $face, $g0, $reached, self::WALK_MAX_MPS, 'đi tới lấy '.$tool);
        }

        self::handKey($w, $b, $hand, $g0, null);
        self::handKey($w, $b, $hand, $reached, $grip);
        self::handKey($w, $b, $hand, $g1, $grip);
        self::attach($w, $b, $g1, $tool, self::handParent($b, $hand));

        return ['at' => $reached, 'tip' => $tip];
    }

    /** @return ?list<float> the first catalogue point of a kind of the prop of a resource, in its own frame at its scale */
    private static function propKindPoint(array $w, string $tool, string $kind): ?array
    {
        foreach (Moto3DPropCatalog::propPoints((string) ($w['resources'][$tool]['prop_id'] ?? ''), (float) ($w['tool'][$tool]['scale'] ?? 1)) as $point) {
            if (($point['kind'] ?? null) === $kind) {
                return self::vec($point['position']);
            }
        }

        return null;
    }

    /** @return list<float> the tip of a held tool in the frame of the wrist that holds it */
    private static function tipInHand(array $w, string $tool): array
    {
        $state = $w['tool'][$tool] ?? null;

        if ($state === null) {
            return [0.0, 0.0, 0.0];
        }

        $points = Moto3DPropCatalog::propPoints((string) $w['resources'][$tool]['prop_id'], (float) $state['scale']);
        $tip = [0.0, 0.0, 0.0];

        foreach ($points as $point) {
            if ($point['kind'] === 'tool_tip' || $point['kind'] === 'contact' && $tip === [0.0, 0.0, 0.0]) {
                $tip = self::vec($point['position']);

                if ($point['kind'] === 'tool_tip') {
                    break;
                }
            }
        }

        return self::add($state['local']['p'], self::rotate($state['local']['R'], $tip));
    }

    /** @return ?list<float> a named point of the prop of a resource, in its own frame at its scale */
    private static function propPoint(array $w, string $tool, string $name): ?array
    {
        $resource = $w['resources'][$tool] ?? null;

        if ($resource === null) {
            return null;
        }

        $point = Moto3DPropCatalog::propPoints((string) $resource['prop_id'], (float) ($resource['scale'] ?? 1))[$name] ?? null;

        return $point === null ? null : self::vec($point['position']);
    }

    /** @return string the grip the prop catalogue gives the grip point of a prop, else the one given */
    private static function propGrip(array $w, string $tool, string $fallback): string
    {
        foreach (Moto3DPropCatalog::propPoints((string) ($w['resources'][$tool]['prop_id'] ?? ''), 1.0) as $point) {
            if ($point['kind'] === 'grip' && is_string($point['grip'])) {
                return $point['grip'];
            }
        }

        return $fallback;
    }

    private static function grip(array &$w, array &$b, string $hand, string $grip, int $t0, int $t1, ?string $holds, ?array $rotationKeys = null, ?array $hold = null): void
    {
        $count = count(array_filter($w['gen']['items']['hand_actions'], static fn (array $row): bool => $row['binding_id'] === $b['id'] && $row['hand'] === $hand));
        self::item($w, $b, 'hand_actions', $hand.($count === 0 ? '' : '_'.($count + 1)), ['actor' => $b['binding']['actor'], 'hand' => $hand, 'grip' => $grip, 'start_ms' => $t0, 'end_ms' => $t1, 'blend_ms' => min(self::GRIP_BLEND_MS, max(0, $t1 - $t0)), 'holds' => $holds !== null && preg_match('/^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*|character:CH[0-9]{2}|point:[A-Za-z0-9_]+)$/', $holds) === 1 ? $holds : null, ...($rotationKeys === null ? [] : ['rotation_keys' => $rotationKeys]), ...($hold === null ? [] : ['hold' => $hold])]);
    }

    /**
     * @return list<float> the centre of the footprint of a catalog prop (its parts' box, XZ) from its origin at t, in the frame
     *                     of a body facing $heading (y = 0)
     */
    private static function footprintInBody(array $w, string $tool, int $t, float $heading): array
    {
        $prop = Moto3DPropCatalog::prop((string) ($w['resources'][$tool]['prop_id'] ?? '')) ?? ['parts' => []];
        $scale = (float) ($w['resources'][$tool]['scale'] ?? 1);
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach ($prop['parts'] as $part) {
            $half = match ($part['shape']) {
                'box' => array_map(static fn ($v): float => (float) $v / 2, $part['size']),
                'cylinder' => array_map(static fn (string $axis): float => $axis === $part['axis'] ? (float) $part['length'] / 2 : (float) $part['radius'], ['x', 'y', 'z']),
                'sphere' => array_fill(0, 3, (float) $part['radius']),
                default => null,
            };
            if ($half === null) {
                continue;
            }
            for ($i = 0; $i < 3; $i++) {
                $min[$i] = min($min[$i], (float) $part['position'][$i] - $half[$i]);
                $max[$i] = max($max[$i], (float) $part['position'][$i] + $half[$i]);
            }
        }
        if (! is_finite($min[0])) {
            return [0.0, 0.0, 0.0];
        }
        $local = [($min[0] + $max[0]) / 2 * $scale, 0.0, ($min[2] + $max[2]) / 2 * $scale];
        $frame = self::frameAt($w, $tool, $t);
        $world = self::sub(self::apply($frame, $local), self::apply($frame, [0.0, 0.0, 0.0]));
        $world[1] = 0.0;

        return Moto3DCoordinates::rotateByHeading($world, -$heading);
    }

    /**
     * The hold frame of a fitted hold in the world at t, as grip-fit.js holdFrame builds it: x the axis (for a sphere the
     * outward normal at the hold point), y the slab normal / the hold axis across a sphere / a fixed perpendicular of a
     * handle, z = x × y.
     *
     * @return array{0: list<float>, 1: list<float>, 2: list<float>}
     */
    private static function holdAxes(array $w, array $hold, int $t): array
    {
        $tool = (string) $hold['resource'];
        $frame = self::frameAt($w, $tool, $t);
        $origin = self::apply($frame, [0.0, 0.0, 0.0]);
        $dir = static fn (array $v): array => self::sub(self::apply($frame, $v), $origin);
        $normalize = static fn (array $v): array => self::scale($v, 1 / max(1e-12, sqrt(self::dot($v, $v))));
        $prop = Moto3DPropCatalog::prop((string) $hold['prop_id']) ?? ['parts' => []];
        $axis = $normalize(self::vec($hold['axis']));
        if ($hold['shape'] === 'slab') {
            $normal = $hold['normal'] ?? null;
            if (! is_array($normal)) {
                $min = [INF, INF, INF];
                $max = [-INF, -INF, -INF];
                foreach ($prop['parts'] as $part) {
                    if ($part['shape'] === 'box' && (($hold['part'] ?? null) === null || $part['name'] === $hold['part'])) {
                        for ($i = 0; $i < 3; $i++) {
                            $min[$i] = min($min[$i], (float) $part['position'][$i] - (float) $part['size'][$i] / 2);
                            $max[$i] = max($max[$i], (float) $part['position'][$i] + (float) $part['size'][$i] / 2);
                        }
                    }
                }
                $size = [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]];
                $normal = [0.0, 0.0, 0.0];
                $normal[array_search(min($size), $size, true)] = 1.0;
            }
            [$x, $y] = [$axis, self::vec($normal)];
        } elseif ($hold['shape'] === 'sphere') {
            $centre = [0.0, 0.0, 0.0];
            foreach ($prop['parts'] as $part) {
                if ($part['name'] === ($hold['part'] ?? null)) {
                    $centre = self::vec($part['position']);
                }
            }
            [$x, $y] = [$normalize(self::sub(self::vec($hold['position']), $centre)), $axis];
        } else {
            $up = abs($axis[1]) < 0.9 ? [0.0, 1.0, 0.0] : [0.0, 0.0, 1.0];
            [$x, $y] = [$axis, $up];
        }
        $x = $normalize($dir($x));
        $y = $dir($y);
        $y = $normalize(self::sub($y, self::scale($x, self::dot($y, $x))));

        return [$x, $y, [$x[1] * $y[2] - $x[2] * $y[1], $x[2] * $y[0] - $x[0] * $y[2], $x[0] * $y[1] - $x[1] * $y[0]]];
    }

    /** @return list<list<float>> the wrists the runtime may draw for a hand on a fitted hold whose logical point is $point at t */
    private static function heldWrists(array $w, array $hold, int $t, array $point, float $height): array
    {
        [$x, $y, $z] = self::holdAxes($w, $hold, $t);
        [$qx, $qy, $qz, $qw] = array_map('floatval', $hold['fit']['rotation']);
        $f = [[1 - 2 * ($qy * $qy + $qz * $qz), 2 * ($qx * $qy - $qz * $qw), 2 * ($qx * $qz + $qy * $qw)],
            [2 * ($qx * $qy + $qz * $qw), 1 - 2 * ($qx * $qx + $qz * $qz), 2 * ($qy * $qz - $qx * $qw)],
            [2 * ($qx * $qz - $qy * $qw), 2 * ($qy * $qz + $qx * $qw), 1 - 2 * ($qx * $qx + $qy * $qy)]];
        $pocket = array_map(static fn ($v): float => (float) $v * $height, $hold['fit']['pocket_per_height']);
        $fp = [self::dot($f[0], $pocket), self::dot($f[1], $pocket), self::dot($f[2], $pocket)];
        $out = [];
        if ($hold['shape'] === 'slab') {
            $sign = ($hold['variant'] ?? 0) === 1 ? -1.0 : 1.0;
            $out[] = self::sub($point, self::add(self::add(self::scale($x, $sign * $fp[0]), self::scale($y, $sign * $fp[1])), self::scale($z, $fp[2])));
        } else {
            // Rx(roll) · F · pocket in the hold frame, every 15°; both ends only for a symmetric handle (the runtime takes
            // the other end of an oriented tool only as a last resort, so reach is not promised on it).
            foreach (($hold['symmetric'] ?? false) ? [1.0, -1.0] : [1.0] as $end) {
                for ($k = 0; $k < 24; $k++) {
                    $a = $k * M_PI / 12;
                    $ly = cos($a) * $fp[1] - sin($a) * $fp[2];
                    $lz = sin($a) * $fp[1] + cos($a) * $fp[2];
                    $out[] = self::sub($point, self::add(self::add(self::scale($x, $end * $fp[0]), self::scale($y, $end * $ly)), self::scale($z, $lz)));
                }
                if ($hold['shape'] === 'sphere') {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @return int the face a slab hold is pinched from: 0 for the fitted hold frame, 1 for its half-turn about the outward
     *             axis; the one whose drawn wrist (the hold point less the rotated fitted pocket) lies nearer the shoulder
     */
    private static function slabVariant(array $w, array $b, string $tool, array $hold, array $fit, string $hand, int $tFrame, int $tHeading, float $scale): int
    {
        $height = self::heightOf($w, $b['binding']['actor']);
        $point = self::apply(self::frameAt($w, $tool, $tFrame), self::scale(self::vec($hold['position']), $scale));
        [$root, $heading] = self::rootAt($w, $b['binding']['actor'], $tHeading);
        $shoulder = self::add($root, Moto3DCoordinates::rotateByHeading([($hand === 'hand_l' ? 1 : -1) * self::BODY['shoulder_half_width'] * $height, 0.8 * $height, 0.0], $heading));
        $base = ['resource' => $tool, 'prop_id' => (string) $w['resources'][$tool]['prop_id'], 'shape' => 'slab', 'part' => $hold['part'] ?? null, 'axis' => $hold['axis'], 'position' => $hold['position'], 'fit' => $fit]
            + (isset($hold['normal']) ? ['normal' => $hold['normal']] : []);
        $distance = array_map(static fn (int $variant): float => self::distance(self::heldWrists($w, $base + ['variant' => $variant], $tFrame, $point, $height)[0], $shoulder), [0, 1]);

        return $distance[1] < $distance[0] - 1e-9 ? 1 : 0;
    }

    /** @return list<float> a world point of a prop from its origin at t, in the frame of a body facing $heading (y = 0) */
    private static function bodyOffset(array $w, string $tool, array $point, int $t, float $heading): array
    {
        $vector = self::sub($point, self::apply(self::frameAt($w, $tool, $t), [0.0, 0.0, 0.0]));
        $vector[1] = 0.0;

        return Moto3DCoordinates::rotateByHeading($vector, -$heading);
    }

    /** @return float how far the origin of a catalog prop (upright, at its scale) lies above its lowest point */
    private static function restLift(array $w, string $tool): float
    {
        $prop = Moto3DPropCatalog::prop((string) ($w['resources'][$tool]['prop_id'] ?? '')) ?? ['parts' => []];
        $lowest = 0.0;
        foreach ($prop['parts'] as $part) {
            $y = (float) $part['position'][1];
            $lowest = min($lowest, match ($part['shape']) {
                'box' => $y - (float) $part['size'][1] / 2,
                'cylinder' => $part['axis'] === 'y' ? $y - (float) $part['length'] / 2 : $y - (float) $part['radius'],
                'sphere' => $y - (float) $part['radius'],
                default => $y,
            });
        }

        return -$lowest * (float) ($w['resources'][$tool]['scale'] ?? 1);
    }

    /** @return bool whether the execution uses the refined fitted holds of execution 1.7.0 (behavior 1.5.0) */
    private static function refined(array $w): bool
    {
        return ($w['execution']['schema_version'] ?? '') === '1.7.0';
    }

    /** @return ?list<float> the world centre of the holds of a catalog prop for one or two hands at t (execution 1.6.0), null without holds */
    private static function holdCentre(array $w, string $tool, string $count, int $t): ?array
    {
        if (! self::refined($w) || ! isset($w['resources'][$tool])) {
            return null;
        }
        $list = Moto3DBehaviorCatalog::propHolds($w['execution']['pins']['behaviors']['sha256'] ?? null)['props'][(string) $w['resources'][$tool]['prop_id']][$count] ?? null;
        if (! is_array($list) || $list === []) {
            return null;
        }
        $scale = (float) ($w['resources'][$tool]['scale'] ?? 1);
        $sum = [0.0, 0.0, 0.0];
        foreach ($list as $hold) {
            $sum = self::add($sum, self::scale(self::vec($hold['position']), $scale));
        }

        return self::apply(self::frameAt($w, $tool, $t), self::scale($sum, 1 / count($list)));
    }

    /**
     * The fitted hold of a catalog prop for one hand (prop_holds of behavior catalogue 1.4.0, written by execution 1.6.0),
     * with its world point at $tFrame. A one-hand hold is the one on the side of the hand at $tHeading; a two-hand carry
     * gives the left hold to the left hand. Null when the execution or the catalogue has no holds (the earlier behaviour
     * applies); false, with a problem when $strict, when the prop is not carried by hand or not with that many hands.
     *
     * @return array{hold: array<string, mixed>, world: list<float>}|false|null
     */
    private static function propHold(array &$w, array $b, string $tool, string $hand, string $count, int $tFrame, int $tHeading, bool $strict = true): array|false|null
    {
        if (! in_array($w['execution']['schema_version'] ?? '', ['1.6.0', '1.7.0'], true) || ! str_starts_with($tool, 'tool:') || ! isset($w['resources'][$tool])) {
            return null;
        }
        $holds = Moto3DBehaviorCatalog::propHolds($w['execution']['pins']['behaviors']['sha256'] ?? null);
        $propId = (string) $w['resources'][$tool]['prop_id'];
        $entry = $holds['props'][$propId] ?? null;
        if ($entry === null) {
            return null;
        }
        $refuse = isset($entry['refuse']) ? (string) $entry['refuse'] : (! isset($entry[$count]) ? ($count === 'two'
            ? 'Đạo cụ '.$propId.' cầm bằng một tay — chọn "Một tay".'
            : 'Đạo cụ '.$propId.' cần hai tay để cầm mang — chọn "Hai tay".') : null);
        if ($refuse !== null) {
            if ($strict) {
                self::problem($w, $b['about'], 'interaction.prop_hold', $refuse, ['path' => $b['about']['path'].'/objects']);
            }

            return false;
        }
        $scale = (float) ($w['resources'][$tool]['scale'] ?? 1);
        $frame = self::frameAt($w, $tool, $tFrame);
        $centre = self::apply($frame, [0.0, 0.0, 0.0]);
        $side = Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], self::rootAt($w, $b['binding']['actor'], $tHeading)[1]);
        $lateral = static fn (array $hold): float => self::dot(self::sub(self::apply($frame, self::scale(self::vec($hold['position']), $scale)), $centre), $side);
        $list = array_values($entry[$count]);
        if ($count === 'two') {
            $ordered = $lateral($list[0]) >= $lateral($list[1]) ? $list : array_reverse($list);
            $chosen = $hand === 'hand_l' ? $ordered[0] : $ordered[1];
        } else {
            $sign = $hand === 'hand_l' ? 1.0 : -1.0;
            $chosen = $list[0];
            foreach ($list as $candidate) {
                if ($sign * $lateral($candidate) > $sign * $lateral($chosen) + 1e-9) {
                    $chosen = $candidate;
                }
            }
        }
        if ($strict && abs($scale - 1.0) > 1e-9) {
            self::problem($w, $b['about'], 'interaction.hold_scale', 'Cách cầm '.$propId.'.'.$chosen['name'].' được hiệu chỉnh ở tỉ lệ 1; đạo cụ đang ở tỉ lệ '.$scale.' nên ngón tay có thể hở hoặc lấn vào đạo cụ.', ['path' => $b['about']['path'].'/objects', 'severity' => 'warning']);
        }
        $fit = $chosen['fit'][$hand];
        unset($fit['residual']);
        $variant = null;
        if (self::refined($w) && $chosen['shape'] === 'slab' && ! isset($chosen['normal'])) {
            // A slab can be pinched from either face (a half-turn about its outward axis). The face is chosen here, once,
            // as the one that leaves the wrist nearer the shoulder at the grasp, so the runtime never turns it over mid-hold.
            $variant = self::slabVariant($w, $b, $tool, $chosen, $fit, $hand, $tFrame, $tHeading, $scale);
        }
        $hold = ['resource' => $tool, 'prop_id' => $propId, 'name' => (string) $chosen['name'], 'grip' => (string) $chosen['grip'], 'shape' => (string) $chosen['shape'],
            'part' => $chosen['part'] ?? null, 'symmetric' => (bool) ($chosen['symmetric'] ?? false), 'position' => array_map('floatval', $chosen['position']), 'axis' => array_map('floatval', $chosen['axis'])]
            + (isset($chosen['normal']) ? ['normal' => array_map('floatval', $chosen['normal'])] : []) + ($variant === null ? [] : ['variant' => $variant]) + ['fit' => $fit];

        return ['hold' => $hold, 'world' => self::apply($frame, self::scale(self::vec($chosen['position']), $scale))];
    }

    /** @param array<string, mixed> $params */
    private static function constraint(array &$w, array &$b, string $name, string $kind, int $t0, int $t1, string $subject, ?string $target, string $tolerance, array $params): void
    {
        self::item($w, $b, 'constraints', $name, ['kind' => $kind, 'start_ms' => $t0, 'end_ms' => max($t0, $t1), 'subject' => $subject, 'target' => $target, 'tolerance' => $tolerance, 'params' => $params]);
    }

    private static function mechanism(array &$w, array &$b, string $name, string $target, string $property, string $interpolation, array $keys): void
    {
        self::item($w, $b, 'mechanisms', $name, ['target' => $target, 'property' => $property, 'interpolation' => $interpolation, 'keys' => $keys, 'writes' => "{$target}.{$property}"]);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return string the id of the new item: <binding_id>.<name>
     */
    private static function item(array &$w, array &$b, string $list, string $name, array $fields): string
    {
        $id = $b['id'].'.'.$name;
        $w['gen']['items'][$list][] = ['id' => $id, 'binding_id' => $b['id'], ...$fields];

        return $id;
    }

    /**
     * The action of the step and actor of the binding acts on an object: a point is the part or the vehicle whose frame it is in.
     *
     * @param  list<float>  $point  the world point the action works at (kept with the call for the reader; the plan action has no field for it)
     */
    private static function action(array &$w, array &$b, string $object, array $point): void
    {
        $ref = $object;

        if (str_starts_with($object, 'point:')) {
            $frame = (string) ($w['points'][$object]['frame'] ?? 'vehicle');
            $ref = preg_match('/^(vehicle|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3}|tool:[a-z][a-z0-9_]*)$/', $frame) === 1 ? $frame : null;
        }

        $w['gen']['actions'][$b['binding']['step_id'].'|'.$b['binding']['actor']]['object'] = $ref;
    }

    /** A change of parent of a part or a prop at a time, keep_world, and the place the child then has in its new parent. */
    private static function attach(array &$w, array &$b, int $t, string $child, string $parent, ?array $local = null): void
    {
        $explicitLocal = $local;
        $world = self::frameAt($w, $child, $t);
        $frame = self::frameAt($w, $parent, $t);
        $local ??= ['p' => self::relative($frame, $world['p']), 'R' => self::mul(self::transpose($frame['R']), $world['R'])];
        $w['gen']['attachments'][] = ['t_ms' => $t, 'child' => $child, 'parent' => $parent, 'keep_world' => true, 'binding' => $b['id']];
        $state = str_starts_with($child, 'part:') ? 'part' : 'tool';
        $id = $state === 'part' ? substr($child, 5) : $child;
        $w[$state][$id] = ['parent' => $parent, 'local' => $local] + ($w[$state][$id] ?? []);
        $w[$state][$id]['parent'] = $parent;
        $w[$state][$id]['local'] = $local;
        // keep_world preserves the executed wrist pose at release. A fitted part additionally needs its prescribed
        // parent-local seat transform serialized; updating the compiler's private state alone does not drive Three.js.
        if ($state === 'part' && $explicitLocal !== null) {
            self::key($w, $b, $child, 'position', $t, $explicitLocal['p']);
            self::key($w, $b, $child, 'rotation_deg', $t, self::eulerDeg($explicitLocal['R']));
        }
    }

    /** @return string the plan parent of a hand of the person of the binding */
    private static function handParent(array $b, string $hand): string
    {
        return 'hand:'.$b['binding']['actor'].'.'.($hand === 'hand_l' ? 'l' : 'r');
    }

    /** @return string the plan parent a part or a prop gets at a mount point: the part whose frame the point is in, else the vehicle (or the component) */
    private static function mountParent(array $w, string $mount): string
    {
        if (str_starts_with($mount, 'part:')) {
            return $mount;
        }

        $frame = (string) ($w['points'][$mount]['frame'] ?? 'vehicle');

        return preg_match('/^(vehicle|world|part:P[0-9]{2,3}|object:[A-Z]{2}[0-9]{2,3})$/', $frame) === 1 ? ($frame === 'world' ? 'world' : $frame) : 'vehicle';
    }

    /** @return ?array{p: list<float>, R: list<list<float>>} the rest pose of a part in the frame of a parent on the vehicle; null for another parent */
    private static function restLocal(array $w, string $partId, string $parent): ?array
    {
        $part = $w['parts'][$partId] ?? null;

        if ($part === null) {
            return null;
        }

        $rest = ['p' => self::vec($part['transform']['position'] ?? [0, 0, 0]), 'R' => self::euler(self::vec($part['transform']['rotation_deg'] ?? [0, 0, 0]))];

        if ($parent === 'vehicle') {
            return $rest;
        }

        if (str_starts_with($parent, 'part:') && isset($w['parts'][substr($parent, 5)])) {
            $host = $w['parts'][substr($parent, 5)];
            $frame = ['p' => self::vec($host['transform']['position']), 'R' => self::euler(self::vec($host['transform']['rotation_deg'] ?? [0, 0, 0]))];

            return ['p' => self::relative($frame, $rest['p']), 'R' => self::mul(self::transpose($frame['R']), $rest['R'])];
        }

        return null;
    }

    /** @return ?string the plan anchor a held part is placed by: an anchor of the part, else one of the part the mount point is on, else of any part of the joint */
    private static function placeAnchor(array $w, string $partId, string $mount): ?string
    {
        foreach ((array) ($w['parts'][$partId]['anchors'] ?? []) as $anchor) {
            return $partId.'.'.$anchor['id'];
        }

        $frame = (string) ($w['points'][$mount]['frame'] ?? '');
        $host = str_starts_with($mount, 'part:') ? substr($mount, 5) : (str_starts_with($frame, 'part:') ? substr($frame, 5) : null);

        foreach ($host === null ? [] : (array) ($w['parts'][$host]['anchors'] ?? []) as $anchor) {
            return $host.'.'.$anchor['id'];
        }

        if (preg_match('/^point:(J[0-9]+)$/', $mount, $m) === 1) {
            foreach ($w['points'] as $id => $point) {
                if (str_starts_with((string) $id, "point:{$m[1]}_P") && ($other = substr((string) $point['frame'], 5)) !== $partId) {
                    foreach ((array) ($w['parts'][$other]['anchors'] ?? []) as $anchor) {
                        return $other.'.'.$anchor['id'];
                    }
                }
            }
        }

        return null;
    }

    /** @return ?string the plan anchor of an interaction point of a part: point:Pnn_<name> when the part has that anchor */
    private static function anchorOf(array $w, string $point): ?string
    {
        if (preg_match('/^point:(P[0-9]{2,3})_([a-z][a-z0-9_]*)$/', $point, $m) === 1 && isset($w['anchors'][$m[1].'.'.$m[2]])) {
            return $m[1].'.'.$m[2];
        }

        return null;
    }

    /** @return string the frame a reference is placed in, for turning a direction given in it */
    private static function frameOf(array $w, string $ref): string
    {
        return str_starts_with($ref, 'point:') ? (string) ($w['points'][$ref]['frame'] ?? 'world') : $ref;
    }

    /** @return list<float> the world centre of a part at a time: the origin of its frame */
    private static function partCentre(array $w, string $part, int $t): array
    {
        return self::frameAt($w, $part, $t)['p'];
    }

    /** @return float half the width of a part across the vehicle, from its design extent */
    private static function halfWidth(array $w, string $partId): float
    {
        $extent = $w['parts'][$partId]['extent_mm'] ?? null;

        return is_array($extent) ? max(0.05, ((float) $extent['y_max'] - (float) $extent['y_min']) / 2000) : 0.12;
    }

    /**
     * Where a palm pushing a prop across a support sits from the top centre of the prop: back from the centre along the
     * push, PUSH_EDGE_M inside the trailing edge of its catalogue box (size_m at its scale, turned by its frame), so the
     * hand pushes from the side it comes from and leaves the face of the prop in view; nothing for anything else.
     *
     * @param  list<float>  $push  the push in world space (flat)
     * @param  list<list<float>>  $rotation  the rotation of the frame of the prop at the start of the binding
     * @return list<float> the offset in world space
     */
    private static function pushBack(array $w, string $object, array $push, array $rotation): array
    {
        $resource = $w['resources'][$object] ?? null;
        $size = $resource === null ? null : (Moto3DPropCatalog::prop((string) $resource['prop_id'])['size_m'] ?? null);

        if (! is_array($size) || self::distance($push, [0.0, 0.0, 0.0]) < 1e-9) {
            return [0.0, 0.0, 0.0];
        }

        $along = self::unit($push);
        $scale = (float) ($resource['scale'] ?? 1);
        $half = 0.5 * $scale * (abs(self::dot($along, self::rotate($rotation, [1.0, 0.0, 0.0]))) * (float) $size[0] + abs(self::dot($along, self::rotate($rotation, [0.0, 0.0, 1.0]))) * (float) $size[2]);

        return self::scale($along, -max(0.0, $half - self::PUSH_EDGE_M));
    }

    /** @return list<string> which hand takes which of two grip points: the one on the left of the body is hand_l */
    private static function handSides(array $root, float $heading, array $points): array
    {
        $left = Moto3DCoordinates::rotateByHeading([1.0, 0.0, 0.0], $heading);

        return self::dot(self::sub($points[0], $root), $left) >= self::dot(self::sub($points[1], $root), $left) ? ['hand_l', 'hand_r'] : ['hand_r', 'hand_l'];
    }

    /** @return list<float> the seat of the vehicle of a rider at the start of the binding */
    private static function vehicleSeat(array $w, array $b): array
    {
        foreach ($w['anchors'] as $anchor) {
            if (($anchor['kind'] ?? null) === 'seat') {
                return self::apply(self::frameAt($w, 'vehicle', $b['start']), self::vec($anchor['position']));
            }
        }

        return self::add(self::vehicleAt($w, $b['start']), [0.0, 0.65, 0.0]);
    }

    /** @return float the floor of the set */
    private static function floor(array $w): float
    {
        return (float) ($w['components']['FLOOR']['position'][1] ?? 0.0);
    }

    /**
     * @return array{p: list<float>, R: list<list<float>>} the world frame of a FRAME or a REF at a time, as the bindings so far leave it
     */
    private static function frameAt(array $w, string $ref, int $t): array
    {
        $identity = [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]];

        if ($ref === 'world' || $ref === '') {
            return ['p' => [0.0, 0.0, 0.0], 'R' => $identity];
        }

        if ($ref === 'vehicle') {
            return ['p' => self::vehicleAt($w, $t), 'R' => self::yaw(self::vehicleHeading($w))];
        }

        if (preg_match('/^hand:(CH[0-9]{2})\.(?:hand_)?(l|r)$/', $ref, $m) === 1) {
            $wrist = self::trackValue($w, "effector:{$m[1]}.hand_{$m[2]}", 'position', $t) ?? self::restHand($w, $m[1], 'hand_'.$m[2], $t);

            return ['p' => $wrist, 'R' => self::yaw(self::rootAt($w, $m[1], $t)[1])];
        }

        if (str_starts_with($ref, 'object:') || preg_match('/^[A-Z]{2}[0-9]{2,3}$/', $ref) === 1) {
            $component = $w['components'][str_starts_with($ref, 'object:') ? substr($ref, 7) : $ref] ?? null;

            return $component === null ? ['p' => [0.0, 0.0, 0.0], 'R' => $identity] : ['p' => self::vec($component['position']), 'R' => self::yaw((float) $component['heading_deg'])];
        }

        if (str_starts_with($ref, 'part:')) {
            $id = substr($ref, 5);
            $state = $w['part'][$id] ?? ['parent' => 'vehicle', 'local' => null];
            $part = $w['parts'][$id] ?? null;
            $rest = ['p' => self::vec($part['transform']['position'] ?? [0, 0, 0]), 'R' => self::euler(self::vec($part['transform']['rotation_deg'] ?? [0, 0, 0]))];
            $parent = (string) $state['parent'];

            if ($parent === 'vehicle' || str_starts_with($parent, 'part:') && $state['local'] === null) {
                return self::compose(self::frameAt($w, 'vehicle', $t), $rest);
            }

            if ($state['local'] === null) {
                return self::compose(self::frameAt($w, 'vehicle', 0), $rest);
            }

            return self::compose(self::frameAt($w, $parent, $t), $state['local']);
        }

        if (str_starts_with($ref, 'tool:')) {
            $state = $w['tool'][$ref] ?? null;

            return $state === null ? ['p' => [0.0, 0.0, 0.0], 'R' => $identity] : self::compose(self::frameAt($w, (string) $state['parent'], $t), $state['local']);
        }

        if (str_starts_with($ref, 'point:')) {
            $point = $w['points'][$ref] ?? null;

            return $point === null ? ['p' => [0.0, 0.0, 0.0], 'R' => $identity] : ['p' => self::apply(self::frameAt($w, (string) $point['frame'], $t), self::vec($point['position'])), 'R' => self::frameAt($w, (string) $point['frame'], $t)['R']];
        }

        if (str_starts_with($ref, 'character:')) {
            [$root, $heading] = self::rootAt($w, substr($ref, 10), $t);

            return ['p' => self::add($root, [0.0, 0.75 * self::heightOf($w, substr($ref, 10)), 0.0]), 'R' => self::yaw($heading)];
        }

        return ['p' => [0.0, 0.0, 0.0], 'R' => $identity];
    }

    /** @return list<float> the world point a behavior works at for a reference: the top of a component, the origin of a part or a prop, a point */
    private static function refWorld(array $w, string $ref, int $t): array
    {
        if (str_starts_with($ref, 'object:')) {
            $size = self::vec($w['components'][substr($ref, 7)]['size'] ?? [0, 0, 0]);

            return self::apply(self::frameAt($w, $ref, $t), [0.0, $size[1], 0.0]);
        }

        return self::frameAt($w, $ref, $t)['p'];
    }

    /** @return list<float> the vehicle position at a time: its generated position keys, else the plan */
    private static function vehicleAt(array $w, int $t): array
    {
        return self::trackValue($w, 'vehicle', 'position', $t) ?? $w['vehicle']['position'];
    }

    private static function vehicleHeading(array $w): float
    {
        return $w['vehicle']['heading'];
    }

    /** @return mixed the value a generated track gives at a time, null when no track of that target and property was generated */
    private static function trackValue(array $w, string $target, string $property, int $t): mixed
    {
        $track = $w['gen']['tracks']["{$target}|{$property}"] ?? null;

        if ($track === null || $track['keys'] === []) {
            return null;
        }

        $keys = $track['keys'];
        ksort($keys);
        $times = array_keys($keys);

        if ($t <= $times[0]) {
            return $keys[$times[0]];
        }

        for ($i = 1; $i < count($times); $i++) {
            if ($t <= $times[$i]) {
                $a = $keys[$times[$i - 1]];
                $c = $keys[$times[$i]];
                $s = ($t - $times[$i - 1]) / max(1, $times[$i] - $times[$i - 1]);

                return is_array($a) ? self::lerp($a, $c, $s) : (is_bool($a) ? $a : $a + ($c - $a) * $s);
            }
        }

        return $keys[$times[count($times) - 1]];
    }

    /** A key of a generated plan track, owned by the binding. */
    private static function key(array &$w, array &$b, string $target, string $property, int $t, mixed $value): void
    {
        $id = "{$target}|{$property}";
        $w['gen']['tracks'][$id] ??= ['target' => $target, 'property' => $property, 'interpolation' => self::INTERPOLATION[$property] ?? 'linear', 'keys' => [], 'owners' => []];
        $w['gen']['tracks'][$id]['keys'][$t] = is_array($value) ? self::round($value) : (is_float($value) ? round($value, 6) : $value);
        $w['gen']['tracks'][$id]['owners'][$b['id']] = [min($w['gen']['tracks'][$id]['owners'][$b['id']][0] ?? $t, $t), max($w['gen']['tracks'][$id]['owners'][$b['id']][1] ?? $t, $t)];
    }

    /**
     * An expected result from a template of the behavior: its subject and value filled, seen from the instant the binding leaves it (no later than the stage the template names), with the frames of the step that show it counted.
     *
     * @param  array<string, mixed>  $template
     */
    private static function result(array &$w, array $b, array $template): void
    {
        $subject = self::fill((string) $template['subject'], $b);
        [$stage, $edge] = explode('.', (string) $template['from'], 2);
        $from = (int) ($b['stage'][$stage][$edge === 'start' ? 0 : 1] ?? $b['end']);
        $value = $template['value'];

        if (is_string($value) && preg_match('/^\{([^}]+)\}$/', $value, $m) === 1) {
            $name = $m[1];
            $value = match (true) {
                array_key_exists($name, $b['values']) => $b['values'][$name],
                str_starts_with($name, 'parameters.') => $b['p'][substr($name, 11)] ?? null,
                default => self::fill($value, $b),
            };
            $from = min($from, (int) ($b['times'][$name] ?? $from));
        } elseif (is_string($value) && str_contains($value, '{')) {
            $filled = self::fill((string) preg_replace_callback('/\{parameters\.([a-z0-9_]+)\}/', static fn (array $m): string => is_scalar($b['p'][$m[1]] ?? null) ? (string) $b['p'][$m[1]] : $m[0], $value), $b);

            if ($subject !== null && ($filled === null || str_contains($filled, '{'))) {
                self::problem($w, $b['about'], 'execution.parameter_invalid', "giá trị {$value} của kết quả {$template['kind']} còn chỗ giữ chỗ binding không cho giá trị — không ghi kết quả có chữ giữ chỗ.", ['path' => $b['about']['path'].'/objects', 'expected' => $value, 'actual' => $filled]);

                return;
            }

            $value = $filled;
        }

        if ($subject === null || ! is_string($subject) || $subject === '') {
            return;
        }

        if ($template['kind'] === 'light_state' && isset($w['off_frame'][$subject])) {
            $template['check'] = 'state';
            $source = $w['off_frame'][$subject];
            if ($value === true && trim($source['effect']) !== '') {
                $kind = $w['parts'][substr($subject, 5)]['kind'] ?? null;
                if (in_array($kind, ['headlight', 'taillight', 'turn_signal'], true)) {
                    self::problem($w, $b['about'], 'execution.light_spill', "Đèn {$subject} ngoài khung vẫn phát ánh sáng trong bộ dựng; mức ánh hắt cần xem trên ảnh render: {$source['effect']}", ['severity' => 'warning', 'path' => $source['path'].'/effect', 'expected' => $source['effect'], 'actual' => ['lamp_state_checked' => true, 'spill_supported' => true, 'spill_measured' => false]]);
                } else {
                    self::problem($w, $b['about'], 'execution.effect_unsupported', "Chưa có bộ phát ánh sáng cho loại đèn {$kind}: {$source['effect']}", ['path' => $source['path'].'/effect', 'expected' => $source['effect'], 'actual' => ['spill_supported' => false]]);
                }
            }
        }

        if (str_starts_with($template['kind'], 'worn') && preg_match('/\.(head|hand_l|hand_r)$/', $subject, $m) === 1) {
            $from = (int) ($b['times']['worn:'.$m[1]] ?? $from);
        }

        if (in_array($template['kind'], ['light_state', 'engine_state'], true) && isset($b['times']['switch'])) {
            $from = $b['times']['switch'];
        }

        if ($template['kind'] === 'part_attached' && preg_match('/^part:/', $subject) === 1) {
            foreach ($b['times'] as $key => $time) {
                if (str_starts_with((string) $key, 'part:') && ($b['binding']['objects'][(int) substr((string) $key, 5) === 0 ? 'part' : 'part_2'] ?? null) === $subject) {
                    $from = (int) $time;
                }
            }
        }

        $minFrames = max($w['min_frames'], (int) ($template['min_frames'] ?? 0));
        $count = count(array_filter(range(0, max(0, $w['frames'] - 1)), static fn (int $n): bool => $w['frames'] > 0 && $n * 1000 / $w['fps'] >= $from - 1e-9 && $n * 1000 / $w['fps'] < $b['end'] - 1e-9));
        $name = $template['kind'].'_'.(count(array_filter($w['gen']['items']['expected_results'], static fn (array $row): bool => $row['binding_id'] === $b['id'] && $row['kind'] === $template['kind'])) + 1);
        $fields = ['event_ids' => array_values($b['binding']['event_ids']), 'kind' => $template['kind'], 'subject' => $subject, 'value' => is_array($value) && array_is_list($value) ? self::round($value) : $value];

        if ($w['requirements'] !== null) {
            self::sourceResult($w, $b, $template, $name, $fields, $from, $count);

            return;
        }

        self::item($w, $b, 'expected_results', $name, $fields + ['visible_from_ms' => $from, 'visible_until_ms' => null, 'min_frames' => $minFrames, 'check' => $template['check'], 'evidence' => array_values((array) $b['binding']['evidence'])]);

        if ($count < $minFrames) {
            self::problem($w, $b['about'], $from > $w['last'] ? 'execution.duration_conflict' : 'execution.duration_conflict', "kết quả {$template['kind']} của {$subject} chỉ hiện {$count} khung xuất trong bước {$b['binding']['step_id']} (từ {$from} ms tới {$b['end']} ms; khung cuối của shot ở ".round($w['last'], 3)." ms), cần {$minFrames} — thời lượng nguồn không đủ, phải sửa ShotSpec chứ không tăng tốc.", ['t_ms' => $from, 'expected' => $minFrames, 'actual' => $count]);
        }
    }

    /**
     * An expected result of a plan whose composition holds the requirements of visibility of the source
     * (Moto3DShotDraft::REQUIREMENT_VERSIONS). A requirement of results links it when it names the step of the binding (its
     * source action) and the subject of the result (its runtime reference, or a part of its region): the result is then
     * read on the frames ('state+render') over the window of the source — from the frame the binding leaves it, no earlier
     * than the window, to the last frame of the window (visible_until_ms), never cut at the end of its step — on the
     * counted frames the requirement asks, its evidence the reference of results the requirement reads. Any other result is a state check ('state'): reached on at least one exported
     * frame before its step ends; no frame count of reading is asked of it.
     *
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $fields  event_ids, kind, subject and value of the result
     * @param  int  $from  the instant the binding leaves the result
     * @param  int  $count  the exported frames from that instant to the end of the step
     */
    private static function sourceResult(array &$w, array $b, array $template, string $name, array $fields, int $from, int $count): void
    {
        $step = (string) $b['binding']['step_id'];
        $subject = (string) $fields['subject'];
        $evidence = array_values((array) $b['binding']['evidence']);
        $linked = array_values(array_filter($w['requirements'], static fn (array $row): bool => in_array($step, (array) ($row['region']['step_ids'] ?? []), true)
            && (($row['runtime_ref'] ?? null) === $subject || in_array($subject, (array) ($row['region']['parts'] ?? []), true))));

        if ($linked === []) {
            $id = self::item($w, $b, 'expected_results', $name, $fields + ['visible_from_ms' => $from, 'visible_until_ms' => null, 'min_frames' => 1, 'check' => 'state', 'evidence' => $evidence]);

            if ($count < 1) {
                self::problem($w, $b['about'], 'execution.duration_conflict', "kết quả {$template['kind']} của {$subject} ({$id}) chưa đạt trên khung xuất nào trước khi bước {$step} kết thúc ({$from} ms, bước tới {$b['end']} ms; khung cuối của shot ở ".round($w['last'], 3).' ms) — trạng thái của bước không đạt trong video.', ['t_ms' => $from, 'expected' => 1, 'actual' => 0]);
            }

            return;
        }

        usort($linked, static fn (array $a, array $c): int => [(int) $a['from_frame'], (string) $a['id']] <=> [(int) $c['from_frame'], (string) $c['id']]);
        $row = $linked[0];
        $first = (int) $row['from_frame'];
        $end = min((int) $row['to_frame_exclusive'], $w['frames']);
        $start = max($from, (int) floor($first * 1000 / $w['fps']));
        $until = (int) ceil(($end - 1) * 1000 / $w['fps'] - 1e-9);
        $needed = (int) $row['min_frames'];
        $shown = count(array_filter(range($first, max($first, $end - 1)), static fn (int $n): bool => $n < $end && $n * 1000 / $w['fps'] >= $start - 1e-9));
        $pointer = (string) ($row['source_refs'][1] ?? $row['source_refs'][0]);
        $id = self::item($w, $b, 'expected_results', $name, $fields + ['visible_from_ms' => $start, 'visible_until_ms' => $until, 'min_frames' => $needed, 'check' => 'state+render', 'evidence' => [...$evidence, ['source' => 'shot', 'pointer' => '/'.$pointer, 'value' => isset($row['source_refs'][1]) ? (string) $row['target'] : null]]]);

        foreach ($linked as $requirement) {
            $w['links'][(string) $requirement['id']][] = $id;
        }

        if ($shown < $needed) {
            self::problem($w, $b['about'], 'execution.duration_conflict', "kết quả {$template['kind']} của {$subject} ({$id}) đạt ở {$from} ms nên chỉ còn {$shown} khung trong cửa sổ nguồn khung {$first}–".($end - 1)." của {$row['id']} ({$row['source_refs'][0]}), cần {$needed} — không cắt cửa sổ nguồn, không tăng tốc.", ['t_ms' => $start, 'expected' => $needed, 'actual' => $shown, 'requirement_id' => (string) $row['id'], 'mandatory' => (bool) $row['mandatory']]);
        }
    }

    /** @return ?string a template with {actor} and {objects.<role>} of the binding filled; null when a role is not given */
    private static function fill(string $template, array $b): ?string
    {
        return Moto3DBehaviorCatalog::expand($template, $b['binding']);
    }

    /** @param array<string, mixed> $fields */
    private static function problem(array &$w, array $about, string $code, string $message, array $fields = []): void
    {
        $binding = $about['binding'] ?? null;
        $w['problems'][] = Moto3DExecutionCheck::problem([
            'code' => $code,
            'shot_id' => $w['execution']['shot_id'] ?? null,
            'step_id' => $binding['step_id'] ?? null,
            'actor' => $binding['actor'] ?? null,
            'event_ids' => $binding['event_ids'] ?? [],
            'binding_id' => $binding['binding_id'] ?? null,
            'path' => $fields['path'] ?? ($about['path'] ?? ''),
            'message' => $message,
        ] + $fields);
    }

    /**
     * @param  array<string, mixed>  $generated
     * @param  ?array<string, mixed>  $previous  what the previous execution generated, recognised in the plan too
     * @param  array<string, mixed>  $bodies  context bodies: the height of each person
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private static function merge(array $plan, array $generated, ?array $previous, array $execution, array $bodies = []): array
    {
        $problems = [];
        $tracks = self::finishTracks($generated, $bodies);
        $known = $tracks;
        $earlier = $previous === null ? [] : [$previous, ...(array) ($previous['also'] ?? [])];

        foreach ($earlier as $n => $one) {
            foreach (self::finishTracks($one, $bodies) as $key => $track) {
                $known["prev{$n}|{$key}"] = $track;
            }
        }

        $owners = [];

        foreach ($generated['bindings'] as $id => $row) {
            foreach ([...$row['writes'], ...$row['plan_keys']] as $key) {
                $owners[$key][] = $id;
            }
        }

        $kept = [];
        $blocked = [];

        foreach (array_values((array) ($plan['tracks'] ?? [])) as $index => $track) {
            if (in_array($track, $known, true)) {
                continue;
            }

            $key = self::trackKey((string) $track['target'], (string) $track['property']);

            if (isset($tracks[$track['target'].'|'.$track['property']]) || isset($owners[$key])) {
                $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.write_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $owners[$key][0] ?? null, 'path' => "/tracks/{$index}", 'actual' => ['key' => $key, 'bindings' => $owners[$key] ?? []], 'message' => "track {$track['target']}.{$track['property']} của kế hoạch không do bộ biên dịch tạo mà binding ".implode(', ', $owners[$key] ?? ['?']).' cũng điều khiển thuộc tính này — giữ track của kế hoạch, bỏ phần biên dịch; cần một nguồn điều khiển duy nhất.']);
                $blocked[$track['target'].'|'.$track['property']] = true;
            }

            $kept[] = $track;
        }

        foreach ($tracks as $id => $track) {
            if (! isset($blocked[$id])) {
                $kept[] = $track;
            }
        }

        $problems = [...$problems, ...self::overlaps($generated, $execution)];
        $motion = (array) ($plan['vehicle_motion'] ?? []);
        $moving = ($motion['path'] ?? null) !== null || array_filter((array) ($motion['speed_keys'] ?? []), static fn (array $key): bool => (float) $key['mps'] > 0) !== [];

        if ($moving && isset($tracks['vehicle|position'])) {
            $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.write_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $owners['vehicle.position'][0] ?? null, 'path' => '/vehicle_motion', 'actual' => ['key' => 'vehicle.position', 'bindings' => $owners['vehicle.position'] ?? []], 'message' => 'vehicle_motion của kế hoạch có đường đi/tốc độ trong khi binding điều khiển vị trí xe — chỉ một nguồn điều khiển vị trí xe.']);
        }

        $lean = array_values((array) ($motion['lean_keys'] ?? []));
        $generatedLean = $generated['lean'];
        $previousLeans = $earlier === [] ? [[]] : array_map(static fn (array $one): array => (array) ($one['lean'] ?? []), $earlier);
        $previousLean = in_array($lean, $previousLeans, true) ? $lean : $previousLeans[0];

        if ($generatedLean !== [] && $lean !== [] && $lean !== $generatedLean && $lean !== $previousLean) {
            $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.write_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $owners['vehicle_motion.lean_keys'][0] ?? null, 'path' => '/vehicle_motion/lean_keys', 'actual' => ['key' => 'vehicle_motion.lean_keys'], 'message' => 'lean_keys của kế hoạch không do bộ biên dịch tạo mà binding chống nghiêng cũng điều khiển độ nghiêng xe — giữ của kế hoạch.']);
        } elseif ($generatedLean !== []) {
            $plan['vehicle_motion']['lean_keys'] = $generatedLean;
        } elseif ($lean !== [] && $lean === $previousLean) {
            $plan['vehicle_motion']['lean_keys'] = [];
        }

        $plan['tracks'] = array_values($kept);
        [$plan['attachments'], $attachmentProblems] = self::mergeAttachments($plan, $generated, $previous, $owners, $execution);
        $problems = [...$problems, ...$attachmentProblems];

        foreach ((array) ($plan['actions'] ?? []) as $index => $action) {
            $made = $generated['actions'][$action['id'].'|'.$action['actor']] ?? null;

            if ($made !== null) {
                $plan['actions'][$index]['kind'] = $made['kind'];
                $plan['actions'][$index]['object'] = $made['object'];
                $plan['actions'][$index]['contacts'] = array_values(array_map(static fn (array $contact): array => ['effector' => $contact['effector'], 'anchor' => $contact['anchor'], 't_ms' => max((int) $action['start_ms'], min((int) $action['end_ms'], $contact['t_ms'])), 'release_ms' => $contact['release_ms'] === null ? null : max((int) $action['start_ms'], min((int) $action['end_ms'], $contact['release_ms']))], $made['contacts']));
            }
        }

        $problems = [...$problems, ...self::lastFrame($plan, $generated, $execution)];

        return [$plan, $problems];
    }

    /**
     * @param  array<string, mixed>  $generated
     * @param  array<string, mixed>  $bodies  context bodies: the height of each person
     * @return array<string, array<string, mixed>> the generated tracks as plan tracks by target|property: keys in time order, effector tracks bridged between the bindings of one effector at the lean pose of the body
     */
    private static function finishTracks(array $generated, array $bodies = []): array
    {
        $tracks = [];
        $people = [];

        foreach ($generated['tracks'] as $id => $track) {
            if (preg_match('/^character:(CH[0-9]{2})\|(position|heading_deg)$/', $id, $m) === 1) {
                $people[$m[1]][$m[2]] = $track['keys'];
            }
        }

        foreach ($generated['tracks'] as $id => $track) {
            $keys = $track['keys'];
            ksort($keys);

            if (preg_match('/^effector:(CH[0-9]{2})\.(hand_l|hand_r)\|position$/', $id, $m) === 1 && count($track['owners']) > 1) {
                $spans = array_values($track['owners']);
                usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

                for ($i = 1; $i < count($spans); $i++) {
                    foreach ($people[$m[1]]['position'] ?? [] as $t => $position) {
                        if ($t > $spans[$i - 1][1] && $t < $spans[$i][0]) {
                            $heading = (float) ($people[$m[1]]['heading_deg'][$t] ?? 0);
                            $h = self::heightOf(['bodies' => $bodies], $m[1]);
                            $keys[$t] = self::round(self::add($position, Moto3DCoordinates::rotateByHeading([($m[2] === 'hand_l' ? 1 : -1) * 0.14 * $h, 0.55 * $h, 0.25 * $h], $heading)));
                        }
                    }
                }

                ksort($keys);
            }

            $tracks[$id] = ['target' => $track['target'], 'property' => $track['property'], 'interpolation' => $track['interpolation'], 'keys' => array_map(static fn (int $t, mixed $value): array => ['t_ms' => $t, 'value' => $value], array_keys($keys), array_values($keys))];
        }

        ksort($tracks);

        return $tracks;
    }

    /** @return string the property key of the execution a plan track drives */
    private static function trackKey(string $target, string $property): string
    {
        return match (true) {
            $target === 'vehicle', $target === 'camera' => "{$target}.{$property}",
            str_starts_with($target, 'joint:') => "{$target}.value",
            default => "{$target}.{$property}",
        };
    }

    /**
     * @param  array<string, mixed>  $generated
     * @return list<array<string, mixed>> a property key two bindings drive over overlapping time without one blend both declare
     */
    private static function overlaps(array $generated, array $execution): array
    {
        $problems = [];
        $ids = array_keys($generated['bindings']);

        foreach ($ids as $i => $later) {
            foreach (array_slice($ids, 0, $i) as $earlier) {
                [$a0, $a1] = $generated['spans'][$earlier];
                [$b0, $b1] = $generated['spans'][$later];

                if (! ($a0 < $b1 && $b0 < $a1)) {
                    continue;
                }

                $shared = array_intersect([...$generated['bindings'][$earlier]['writes'], ...$generated['bindings'][$earlier]['plan_keys']], [...$generated['bindings'][$later]['writes'], ...$generated['bindings'][$later]['plan_keys']]);

                foreach ($shared as $key) {
                    $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.write_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $later, 't_ms' => max($a0, $b0), 'path' => '/bindings', 'actual' => ['key' => $key, 'bindings' => [$earlier, $later]], 'message' => "{$key} bị {$earlier} và {$later} cùng điều khiển từ ".max($a0, $b0).' ms mà không khai báo cách phối hợp (blend).']);
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $generated
     * @param  array<string, list<string>>  $owners
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the attachments of the plan with the generated ones in time order, and an attachment of the plan of a child a binding moves
     */
    private static function mergeAttachments(array $plan, array $generated, ?array $previous, array $owners, array $execution): array
    {
        $strip = static fn (array $row): array => ['t_ms' => $row['t_ms'], 'child' => $row['child'], 'parent' => $row['parent'], 'keep_world' => true];
        $made = array_map($strip, $generated['attachments']);
        $known = [...$made, ...array_map($strip, $previous['attachments'] ?? [])];

        foreach ((array) ($previous['also'] ?? []) as $one) {
            $known = [...$known, ...array_map($strip, (array) ($one['attachments'] ?? []))];
        }
        $kept = [];
        $problems = [];
        $blocked = [];

        foreach (array_values((array) ($plan['attachments'] ?? [])) as $index => $row) {
            if (in_array($row, $known, true)) {
                continue;
            }

            $key = $row['child'].'.parent';

            if (isset($owners[$key])) {
                $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.write_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $owners[$key][0], 't_ms' => $row['t_ms'], 'path' => "/attachments/{$index}", 'actual' => ['key' => $key, 'bindings' => $owners[$key]], 'message' => "lần đổi cha {$row['child']} ở {$row['t_ms']} ms của kế hoạch không do bộ biên dịch tạo mà binding ".implode(', ', $owners[$key]).' cũng đổi cha vật này — giữ của kế hoạch.']);
                $blocked[$row['child']] = true;
            }

            $kept[] = $row;
        }

        foreach ($made as $row) {
            if (! isset($blocked[$row['child']])) {
                $kept[] = $row;
            }
        }

        $indexed = [];

        foreach ($kept as $i => $row) {
            $indexed[] = $row + ['index' => $i];
        }

        usort($indexed, static fn (array $a, array $b): int => [$a['t_ms'], $a['index']] <=> [$b['t_ms'], $b['index']]);

        return [array_values(array_map(static fn (array $row): array => array_diff_key($row, ['index' => true]), $indexed)), $problems];
    }

    /**
     * @param  array<string, mixed>  $generated
     * @return list<array<string, mixed>> a generated change of state (a state key, an attachment) after the last frame the export renders
     */
    private static function lastFrame(array $plan, array $generated, array $execution): array
    {
        $duration = (int) ($plan['output']['duration_ms'] ?? 0);
        $last = Moto3DShotDraft::lastFrameMs($duration, (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS));
        $problems = [];

        foreach ($generated['tracks'] as $track) {
            if (! in_array($track['property'], self::STATE_PROPERTIES, true)) {
                continue;
            }

            foreach (array_keys($track['keys']) as $t) {
                if ($t > $last) {
                    $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.duration_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => array_key_first($track['owners']), 't_ms' => $t, 'path' => '/tracks', 'expected' => (int) floor($last), 'actual' => $t, 'message' => "khoá {$track['property']} của {$track['target']} ở {$t} ms nằm sau khung cuối (".round($last, 3).' ms) nên không hiện trong video — thời lượng nguồn không đủ.']);
                }
            }
        }

        foreach ($generated['attachments'] as $row) {
            if ($row['t_ms'] > $last) {
                $problems[] = Moto3DExecutionCheck::problem(['code' => 'execution.duration_conflict', 'shot_id' => $execution['shot_id'] ?? null, 'binding_id' => $row['binding'], 't_ms' => $row['t_ms'], 'path' => '/attachments', 'expected' => (int) floor($last), 'actual' => $row['t_ms'], 'message' => "lần đổi cha {$row['child']} ở {$row['t_ms']} ms nằm sau khung cuối (".round($last, 3).' ms) nên không hiện trong video.']);
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $generated
     * @return array<string, mixed> the execution with the segments and writes of every compiled binding, the compiler pinned and every generated list replaced wholesale
     */
    private static function assemble(array $execution, array $generated): array
    {
        foreach ((array) ($execution['bindings'] ?? []) as $index => $binding) {
            $made = $generated['bindings'][$binding['binding_id'] ?? ''] ?? null;

            if ($made !== null) {
                $execution['bindings'][$index]['segments'] = $made['segments'];
                $execution['bindings'][$index]['writes'] = $made['writes'];
            }
        }

        $execution['pins']['compiler'] = self::VERSION;

        foreach ($generated['items'] as $list => $items) {
            $execution[$list] = array_values($items);
        }

        return $execution;
    }

    /** @return list<float> */
    private static function vec(mixed $value): array
    {
        $value = array_values((array) $value);

        return [(float) ($value[0] ?? 0), (float) ($value[1] ?? 0), (float) ($value[2] ?? 0)];
    }

    /** @return mixed a vector or a list of vectors with every number rounded to 6 places, negative zero made positive */
    private static function round(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::round(...), array_values($value));
        }

        if (is_int($value) || is_float($value)) {
            $rounded = round((float) $value, 6);

            return $rounded == 0.0 ? 0.0 : $rounded;
        }

        return $value;
    }

    private static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    private static function sub(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    private static function scale(array $a, float $s): array
    {
        return [$a[0] * $s, $a[1] * $s, $a[2] * $s];
    }

    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    private static function unit(array $a): array
    {
        $length = sqrt(self::dot($a, $a));

        return $length < 1e-12 ? [0.0, 1.0, 0.0] : self::scale($a, 1 / $length);
    }

    private static function distance(array $a, array $b): float
    {
        return sqrt(self::dot(self::sub($a, $b), self::sub($a, $b)));
    }

    private static function lerp(array $a, array $b, float $s): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $s, $a[1] + ($b[1] - $a[1]) * $s, $a[2] + ($b[2] - $a[2]) * $s];
    }

    /** @return list<float> a point on the floor plane (y = 0) */
    private static function flat(array $a): array
    {
        return [$a[0], 0.0, $a[2]];
    }

    /** @param list<list<float>> $path */
    private static function length(array $path): float
    {
        $sum = 0.0;

        for ($i = 1; $i < count($path); $i++) {
            $sum += self::distance($path[$i - 1], $path[$i]);
        }

        return $sum;
    }

    private static function smooth(float $s): float
    {
        $s = max(0.0, min(1.0, $s));

        return $s * $s * (3 - 2 * $s);
    }

    /** @return list<list<float>> the rotation about +Y by a heading (the azimuth convention) */
    private static function yaw(float $deg): array
    {
        $trig = Moto3DCoordinates::sinCosDeg($deg);

        return [[$trig['cos'], 0.0, $trig['sin']], [0.0, 1.0, 0.0], [-$trig['sin'], 0.0, $trig['cos']]];
    }

    /** @return list<list<float>> the rotation of Euler [x, y, z] degrees, intrinsic XYZ (Rx · Ry · Rz) */
    private static function euler(array $deg): array
    {
        $x = Moto3DCoordinates::sinCosDeg($deg[0]);
        $y = Moto3DCoordinates::sinCosDeg($deg[1]);
        $z = Moto3DCoordinates::sinCosDeg($deg[2]);
        $rx = [[1.0, 0.0, 0.0], [0.0, $x['cos'], -$x['sin']], [0.0, $x['sin'], $x['cos']]];
        $ry = [[$y['cos'], 0.0, $y['sin']], [0.0, 1.0, 0.0], [-$y['sin'], 0.0, $y['cos']]];
        $rz = [[$z['cos'], -$z['sin'], 0.0], [$z['sin'], $z['cos'], 0.0], [0.0, 0.0, 1.0]];

        return self::mul(self::mul($rx, $ry), $rz);
    }

    private static function mul(array $a, array $b): array
    {
        $out = [];

        for ($i = 0; $i < 3; $i++) {
            for ($j = 0; $j < 3; $j++) {
                $out[$i][$j] = $a[$i][0] * $b[0][$j] + $a[$i][1] * $b[1][$j] + $a[$i][2] * $b[2][$j];
            }
        }

        return $out;
    }

    private static function transpose(array $m): array
    {
        return [[$m[0][0], $m[1][0], $m[2][0]], [$m[0][1], $m[1][1], $m[2][1]], [$m[0][2], $m[1][2], $m[2][2]]];
    }

    private static function rotate(array $m, array $v): array
    {
        return [$m[0][0] * $v[0] + $m[0][1] * $v[1] + $m[0][2] * $v[2], $m[1][0] * $v[0] + $m[1][1] * $v[1] + $m[1][2] * $v[2], $m[2][0] * $v[0] + $m[2][1] * $v[1] + $m[2][2] * $v[2]];
    }

    /** @param array{p: list<float>, R: list<list<float>>} $frame */
    private static function apply(array $frame, array $local): array
    {
        return self::add($frame['p'], self::rotate($frame['R'], $local));
    }

    /** @return list<float> a world point in a frame */
    private static function relative(array $frame, array $world): array
    {
        return self::rotate(self::transpose($frame['R']), self::sub($world, $frame['p']));
    }

    /** @return array{p: list<float>, R: list<list<float>>} a local transform composed into a parent frame */
    private static function compose(array $parent, array $local): array
    {
        return ['p' => self::apply($parent, $local['p']), 'R' => self::mul($parent['R'], $local['R'])];
    }

    /** @return list<list<float>> the rotation of a frame relative to another */
    private static function rotateFrame(array $parent, array $child): array
    {
        return self::mul(self::transpose($parent['R']), $child['R']);
    }
}
