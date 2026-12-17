<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The layout solver of the code planner (moto-3d-layout-solver-v7). Given the plan draft and the execution draft of one
 * approved shot, with the behaviors and roles the planner recognised, it fills what the sources leave open and nothing
 * else: the heading of the vehicle (and its position when no support fixes it), where every person stands and faces at
 * the first frame (a seated rider on the seat, a person on the stance of the work they do first), the stance of every
 * binding around its work point (stand_azimuth_deg, stand_distance_m), the slide of a stand left without a destination,
 * the position of a prop or of a part off the motorcycle the planner left unplaced, and the opening camera with the
 * parameters of each camera function from the approved height, distance, azimuth, elevation, target and moves.
 *
 * The search is bounded and deterministic: candidates are generated in a stable order (headings, then stances on a fixed
 * grid, then camera looks and move amounts), rejected early by numbers (outside the room, inside the vehicle, a set
 * object or another person, a walk crossing one, a walk longer than the step allows at the speed limit, a camera out of
 * the room or of every camera zone of the set), and only the best few are compiled and checked (Moto3DBehaviorCompiler,
 * Moto3DShotPlanCheck, Moto3DCameraCheck, Moto3DExecutionCheck), a stance a check names being repaired from its other
 * candidates; context.runtime_check, when given, is asked about up to budget.runtime_checks candidates that pass them,
 * the first it passes kept. Running out of the budget is planner.solver_limit, never evidence against the sources; a
 * quantity the sources fix that no allowed option satisfies is planner.source_conflict, with the numbers and the pointers
 * of the sources that fix it, only when every limit it rests on is a source number or an engine limit — one that rests on
 * an animation policy of ours (a minimum step, a speed, a stage share) is planner.policy_limit (proof()); a layout value
 * the solver does not derive is planner.unsupported_action. Source numbers
 * (step times, camera numbers, footprints, fixed positions, the focal length) are never moved and no tolerance is used as
 * room. Every limit a planner problem names is labelled with its basis (Moto3DBehaviorCatalog::BASES: source,
 * animation_policy, engine_limit). The solver writes no binding: a person moves only inside their own steps (the
 * compiler holds the root between them), so two people act at once only where the approved steps overlap.
 */
final class Moto3DShotLayoutSolver
{
    public const VERSION = 'moto-3d-layout-solver-v7';

    /** @var array{max_candidates: int, max_compiles: int, runtime_checks: int, keep: int} the search budget when the context gives none (config video.moto3d.planner.budget holds the same) */
    public const BUDGET = ['max_candidates' => 20000, 'max_compiles' => 16, 'runtime_checks' => 3, 'keep' => 6];

    /** @var float animation policy: how far the floor footprint of a standing person reaches from its root, in metres */
    public const BODY_RADIUS_M = 0.15;

    /** @var float animation policy: the least distance between the roots of two people at the same time, in metres */
    public const PERSON_GAP_M = 0.45;

    /** @var int the step of the stance azimuths around a work point, in degrees */
    public const STANCE_STEP_DEG = 15;

    /** @var list<float> the stance distances tried first, as shares of the default distance of the behavior, in order */
    public const STANCE_SHARES = [1.0, 0.8, 0.6, 1.2];

    /** @var int how many other stances the repair tries for one binding a check names */
    public const REPAIR_TRIES = 12;

    /** @var float engine limit: the floor distance from a root within which the arm of a leaning or crouching person reaches a wrist target (the rig arm 0.581 m with the lean of the pose), in metres; stances beyond it rank down */
    public const REACH_M = 0.7;

    /** @var float how close a wrist key of a binding comes to its twin in the other probe (stance azimuth 0 and 180, roots at least 0.5 m apart; the same hand, the key of the same order, else the nearest) to count as work that does not move with the stance: the wrist sits off the tool point by the grip and two hands straddle what they hold, both turning with the person, and the probes may time the stages differently; the middle of the two keys is taken, in metres */
    public const FIXED_KEY_M = 0.35;

    /** @var float the score a stance loses per metre beyond REACH_M of its farthest wrist key on the floor, when no reach can be measured (no working pose or no key that stays with the work) */
    public const FAR_PENALTY = 4.0;

    /** @var float the score a stance loses per metre its arms fall short of the work (reachMiss()), so that stances in reach come first */
    public const REACH_PENALTY = 100.0;

    /** @var float the score a stance loses when the turn to it makes the compiled root spin a full circle (spins()) */
    public const SPIN_PENALTY = 30.0;

    /** @var float the step of the further stance distances tried across the range the behavior takes, in metres */
    public const STANCE_STEP_M = 0.1;

    /** @var list<float> the rings of look points tried around the target of the camera, as shares of the half width of the frame at the camera distance (eight directions each, the centre alone first) */
    public const LOOK_RINGS = [0.0, 0.15, 0.3, 0.45, 0.6, 0.75];

    /** @var float how far apart the last stances of two kept chains of a person are at least, so the chains offered to the combination of people differ, in metres */
    public const DIVERSE_M = 0.3;

    /** @var float the height of the point of a standing person the camera keeps in frame, in metres */
    public const CHEST_M = 1.2;

    /** @var float animation policy: how far apart parts waiting side by side on a table are, in metres */
    public const PART_GAP_M = 0.25;

    /** @var float the step of the open vehicle positions across a floor with no subject zone, in metres */
    public const FLOOR_STEP_M = 0.5;

    /** @var list<int> the headings tried when no subject axis of the set fixes the direction of the vehicle */
    public const FREE_HEADINGS = [0, 45, 90, 135, 180, 225, 270, 315];

    /** @var int the step of the world azimuths tried when the shot gives no camera azimuth, in degrees */
    public const FREE_AZIMUTH_STEP_DEG = 15;

    /** @var list<float> how far a push or a pull moves the camera when the shot gives no amount, as shares of the camera distance, in order */
    public const MOVE_SHARES = [0.3, 0.2, 0.15, 0.1, 0.05];

    /** @var list<float> how far a slide or a crane moves the camera when the shot gives no amount, in metres, in order */
    public const MOVE_METRES = [0.9, 0.6, 0.3, 0.15, 0.08];

    /** @var float the share of its operate stage in which the compiler carries the load of a lift (Moto3DBehaviorCompiler compileLiftTransfer) */
    public const LIFT_CARRY_SHARE = 0.6;

    /** @var float the share of the operate stage at the speed limit a stand left without a destination slides, at most its length */
    public const SLIDE_SHARE = 0.8;

    /** @var list<float> the sweep of an orbit when the shot gives none, in degrees, in order */
    public const SWEEPS_DEG = [30.0, 20.0, 10.0];

    /** @var list<string> behaviors a person plays seated on the vehicle from their first frame */
    public const SEATED = ['ride_in_stop', 'ride_off', 'don_gear', 'deploy_sidestand', 'turn_bars', 'dismount_walk', 'hold_upright'];

    /** @var list<string> behaviors whose stance the compiler places itself (beside the seat on the side of the binding): a person who plays one first starts there */
    public const PLACED = ['mount_vehicle'];

    /** @var list<string> behaviors that bring a part to its mount: a person who plays one first starts where the compiler picks the part up (pickPose), or, holding it, a walk before the mount (WALK_START_SHARES) */
    public const CARRIES = ['fit_part', 'carry_place'];

    /** @var array<string, string> the role whose reference frames the stance of a behavior (Moto3DBehaviorCompiler standPose) */
    public const STANCE_ROLES = [
        'draw_stroke' => 'surface', 'screen_gesture' => 'screen', 'walk_to' => 'destination', 'observe' => 'target', 'slide_object' => 'support',
        'receive_object' => 'from', 'roll_sheet' => 'machine', 'machine_groove' => 'machine', 'bend_tube' => 'former', 'lift_transfer' => 'load',
        'fasten' => 'target', 'fit_part' => 'mount', 'wipe_surface' => 'surface', 'sew_stitch' => 'support', 'plug_connector' => 'socket',
        'carry_place' => 'mount', 'press_switch' => 'switch',
    ];

    /** @var list<string> the parameters of an amount of work (counts, then lengths) the solver may lessen, one step at a time, when the planner left them open and the binding is too short for them; never a speed, a step time or a source number */
    public const REDUCIBLE = ['pulls', 'passes', 'rings_1', 'rings_2', 'pull_length_m', 'travel_m'];

    /** @var float the share a length of REDUCIBLE keeps at each step down */
    public const REDUCE_SHARE = 0.75;

    /** @var list<string> the types of set component a carried object may be taken from at the start of a walk (the object sweep of lineClear() leaves the one the walk starts beside) */
    public const CARRY_FROM = ['table', 'shelf'];

    /** @var float how close the swept volume of a walk may come to a box and count as touching, not overlapping (numeric slack of the floor geometry, not room), in metres */
    public const SWEEP_EPS_M = 0.001;

    /** @var list<string> the types of set component a prop with no place may lie on */
    public const PROP_SUPPORTS = ['table'];

    /** @var list<float> the spots along the longer side of a table tried for a prop with no place, as shares of the half length it can move */
    public const PROP_SPOT_SHARES = [-1.0, -0.5, 0.0, 0.5, 1.0];

    /** @var float animation policy: how far a prop with no place stays in from the edge of the table it lies on, in metres */
    public const PROP_INSET_M = 0.05;

    /** @var array<string, list<string>> the camera targets of the shot that are things of the set (MotoShots camera.target), with the roles of the bindings that may name them (none: any role) */
    public const OBJECT_TARGETS = ['screen' => [], 'model' => [], 'drawing' => ['surface'], 'tool' => []];

    /** @var float engine limit: the half width of a standing person's body and upper arms a sight line from the camera to a result must pass outside (rig shoulder half width of Moto3DBehaviorCompiler::BODY scaled to HEIGHT_M, plus the arm), in metres */
    public const SIGHT_RADIUS_M = 0.25;

    /** @var float how much a stance or an option loses for each result whose sight line a body crosses on every frame of the window it is read in (the share of the frames otherwise): above the zone and distance terms of a stance, below a reach miss */
    public const SIGHT_PENALTY = 3.0;

    /** @var int the camera is read on every SIGHT_FRAME_STEP-th exported frame for the sight lines */
    public const SIGHT_FRAME_STEP = 3;

    /** @var float how much a stance loses when the person, whose face the source wants visible, faces away from the camera (more than Moto3DCameraCheck::FACE_MAX_DEG) on every camera sample while standing there (the share otherwise): above the zone and distance terms, below a reach miss */
    public const FACE_PENALTY = 4.0;

    /** @var int the azimuth step of the stances searched again against the sight lines of a camera (people beside a work they must not hide stand in a narrow band), in degrees */
    public const SIGHT_STANCE_STEP_DEG = 5;

    /** @var float the end of a sight line next to the result itself (the hands doing the work are there) is left out, in metres */
    public const SIGHT_NEAR_M = 0.15;

    /** @var list<string> the stage the walk to the work stance of a behavior is played in (the first of these the behavior has) */
    private const WALK_STAGES = ['travel', 'approach'];

    /** @var list<float> how far before its destination a person whose first step is a walk starts, as shares of the longest walk its stage allows, in order */
    private const WALK_START_SHARES = [0.8, 0.6, 0.4];

    /**
     * @param  array<string, mixed>  $planDraft  Moto3DShotDraft::build() (document, fixed, context), or its document
     * @param  array<string, mixed>  $executionDraft  Moto3DExecutionDraft::build() (document, points), or its document, with the behavior, roles and parameters the planner chose in its bindings
     * @param  list<array<string, mixed>>  $bindings  the recognition of the planner: {binding_id, behavior_id, basis, status, problems}; a binding whose status is not performed is left as it is
     * @param  array<string, mixed>  $model  the model in use ({manifest} or the manifest)
     * @param  array<string, mixed>  $context  shot (the approved shot), location (its approved location), continuity_in (the end state of the shot before when the sources link them: characters [{id, position, heading_deg, pose}], vehicle {position, heading_deg}), budget (BUDGET keys), tolerances, runtime_check (callable(array $plan, array $execution): list<problem>), policy (a mode or a pin of Moto3DRenderPolicy, strict when absent: in a relaxed mode the candidates rank by the errors the policy blocks first, the best one is always returned, and a camera no placement keeps in a zone is the one truest to the approved numbers — the look on the target itself — never one moved to fit)
     * @return array{fill: array{plan: array<string, mixed>, execution: array<string, mixed>}, tried: int, problems: list<array<string, mixed>>, chosen: array<string, mixed>}
     */
    public static function solve(array $planDraft, array $executionDraft, array $bindings, array $model, array $context): array
    {
        $s = self::setup($planDraft, $executionDraft, $bindings, $model, $context);
        $s['tried'] = 0;
        $problems = [];
        $vehicles = self::vehicles($s);
        $candidates = [];

        if (self::cameraSource($s)['target'] !== 'person' && count($vehicles) > (int) $s['budget']['keep']) {
            $ranked = [];

            foreach ($vehicles as $n => $vehicle) {
                $best = self::camera($s, $vehicle, ['options' => [], 'points' => []])['best'];
                $ranked[] = ['vehicle' => $vehicle, 'rank' => [(int) ($best['ok'] ?? false), $vehicle['score'], round((float) ($best['margin'] ?? -1e9), 4), -$n]];
            }

            usort($ranked, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);
            $vehicles = array_column(array_slice($ranked, 0, (int) $s['budget']['keep']), 'vehicle');
        }

        $variants = self::propVariants($s);

        foreach ($vehicles as $vehicle) {
            foreach ($variants as $variant) {
                if (self::spent($s)) {
                    break 2;
                }

                $s['execution'] = $variant;
                $s['sight'] = [];
                $s['face_sight'] = self::sightOf($s, $vehicle, self::camera($s, $vehicle, ['options' => [], 'points' => []])['best']);
                $layout = self::layout($s, $vehicle);
                $camera = self::camera($s, $vehicle, $layout);
                $score = $vehicle['score'] + $layout['score'] + ($camera['best']['ok'] ?? false ? 10.0 : 0.0) + (float) ($camera['best']['margin'] ?? -10.0);
                $ok = (int) ($camera['best']['ok'] ?? false);
                $sight = self::sightOf($s, $vehicle, $camera['best']);
                $hidden = (float) (self::sighted($s, ['options' => array_slice($layout['options'], 0, 1)] + $layout, $sight, $vehicle)['options'][0]['blocked'] ?? 0.0);
                $sibling = $hidden > 0.0 && $s['runtime_check'] !== null;
                $candidates[] = ['vehicle' => $vehicle, 'layout' => $layout, 'camera' => $camera, 'execution' => $variant, 'score' => $score, 'order' => [$ok, $score, 1], 'one_clean' => $sibling, 'sibling' => false];

                if ($sibling && ! self::spent($s)) {
                    $s['sight'] = $sight;
                    $again = self::layout($s, $vehicle);
                    $s['sight'] = [];
                    $seen = self::camera($s, $vehicle, $again);
                    $again = self::sighted($s, $again, self::sightOf($s, $vehicle, $seen['best']), $vehicle);

                    if (($again['options'][0]['blocked'] ?? INF) < $hidden) {
                        $candidates[] = ['vehicle' => $vehicle, 'layout' => $again, 'camera' => $seen, 'execution' => $variant, 'score' => $vehicle['score'] + $again['score'] + ($seen['best']['ok'] ?? false ? 10.0 : 0.0) + (float) ($seen['best']['margin'] ?? -10.0), 'order' => [$ok, $score, 0], 'one_clean' => false, 'sibling' => true];
                    }
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['order'] <=> $a['order']);

        if ($candidates === []) {
            $problems[] = self::problem($s, 'planner.solver_limit', '/vehicle', 'bộ giải hết ngân sách trước khi thử được một chỗ đặt xe nào.', ['budget' => $s['budget']], ['tried' => $s['tried']]);

            return ['fill' => ['plan' => $s['plan'], 'execution' => $s['execution']], 'tried' => $s['tried'], 'problems' => $problems, 'chosen' => []];
        }

        $best = null;
        $compiles = 0;
        $clean = [];
        $runtime = $s['runtime_check'];
        $wanted = $runtime === null ? 1 : max(1, (int) $s['budget']['runtime_checks']);

        foreach ($candidates as $candidate) {
            $s['execution'] = $candidate['execution'];

            foreach ($candidate['layout']['options'] as $option) {
                if ($compiles >= (int) $s['budget']['max_compiles']) {
                    break 2;
                }

                $compiles++;
                $built = self::assemble($s, $candidate['vehicle'], $option, $candidate['camera']['best'] ?? null);
                $checked = self::validate($s, $built);
                [$option, $built, $checked] = self::repair($s, $candidate, $option, $built, $checked, $compiles);
                if ((Moto3DRenderPolicy::document()['modes'][$s['policy']]['follow_work_transition'] ?? false) === true
                    && count($s['plan']['camera']['functions']) === 1 && $s['plan']['camera']['functions'][0]['kind'] === 'pan'
                    && ! self::spent($s)) {
                    // Repair may select a different working stance. Score and route the camera against THAT stance,
                    // not the first layout option that happened to be probed before the deep checks.
                    $camera = self::camera($s,$candidate['vehicle'],['options'=>[$option]]+$candidate['layout']);
                    if ($camera['best'] !== null) {
                        $candidate['camera'] = $camera;
                        $built = self::assemble($s,$candidate['vehicle'],$option,$camera['best']);
                        $checked = self::validate($s,$built);
                    }
                }
                $rank = self::rank($s, $checked['errors'], (float) $option['score'], $candidate['camera']['best'] ?? null);
                $row = ['rank' => $rank, 'built' => $built, 'checked' => $checked, 'candidate' => $candidate, 'option' => $option];

                if ($best === null || $rank < $best['rank']) {
                    $best = $row;
                }

                if ($checked['errors'] === []) {
                    $clean[] = $row;

                    if (count($clean) >= $wanted) {
                        break 2;
                    }

                    if ($candidate['one_clean']) {
                        continue 2;
                    }
                }
            }
        }

        if ($runtime !== null && $clean !== []) {
            $fewest = null;
            $runtimeRuns = 0;
            $runtimeTried = [];

            foreach ($clean as $row) {
                if ($runtimeRuns >= $wanted) break;
                $found = array_values(array_map(static fn (mixed $problem): array => is_array($problem) ? $problem : self::problem($s, 'planner.solver_limit', '', (string) $problem), (array) $runtime($row['built']['plan'], $row['built']['execution'])));
                $runtimeRuns++;
                $row['runtime'] = $found;

                if ($fewest === null || self::runtimeRank($found) < self::runtimeRank($fewest['runtime'])) {
                    $fewest = $row;
                }

                while ($found !== [] && $runtimeRuns < $wanted && $compiles < (int) $s['budget']['max_compiles']) {
                    $trial = ($row['repair_kind'] ?? '') === 'stance'
                        ? self::runtimeCamera($s, $row, $found, $runtimeTried, $compiles) ?? self::runtimeStance($s, $row, $found, $runtimeTried, $compiles)
                        : self::runtimeStance($s, $row, $found, $runtimeTried, $compiles) ?? self::runtimeCamera($s, $row, $found, $runtimeTried, $compiles);
                    if ($trial === null) break;
                    $found = (array) $runtime($trial['built']['plan'], $trial['built']['execution']);
                    $runtimeRuns++;
                    $trial['runtime'] = $found;
                    if (self::runtimeRank($found) < self::runtimeRank($fewest['runtime'])) $fewest = $trial;
                    $row = $trial;
                }

                if ($found === []) {
                    break;
                }
            }

            $best = $fewest;
            $problems = [...$problems, ...$best['runtime']];
        }

        $classified = self::classify($s, array_values(array_filter($candidates, static fn (array $candidate): bool => ! $candidate['sibling'])), $best);
        $problems = [...$problems, ...($best['candidate']['layout']['problems'] ?? $candidates[0]['layout']['problems']), ...$classified];
        $proven = array_fill_keys(array_filter(array_map(static fn (array $problem): ?string => in_array($problem['code'], Moto3DShotPlanner::PROOF_CODES, true) ? ($problem['binding_id'] ?? null) : null, $classified), 'is_string'), true);
        $open = array_filter($classified, static fn (array $problem): bool => ! str_starts_with((string) $problem['code'], 'planner.') && ! isset($proven[$problem['binding_id'] ?? '']));

        $validated = $best !== null && $best['checked']['errors'] === [] && ($best['runtime'] ?? []) === [];
        if (is_array($best['candidate']['camera']['best']['position_track'] ?? null)) {
            $problems[] = Moto3DExecutionCheck::problem(['code'=>'camera.reference_path_adjusted','severity'=>'warning',
                'shot_id'=>$s['plan']['shot_id'], 'path'=>'/tracks/camera.position',
                'expected'=>['source_motion'=>'pan','source_path'=>'/shots/'.$s['plan']['shot_id'].'/camera/path'],
                'actual'=>['reference_position_keys'=>$best['candidate']['camera']['best']['position_track']['keys']],
                'message'=>'Camera tham chiếu có thêm đường đi theo bước chuyển sang bàn làm việc để thấy thao tác; đường này khác pan gốc. ShotSpec, hành động và mốc thời gian không đổi.']);
        }
        if ((self::spent($s) && ! $validated) || ($compiles >= (int) $s['budget']['max_compiles'] && $open !== [])) {
            $problems[] = self::problem($s, 'planner.solver_limit', '', 'bộ giải dừng ở giới hạn tìm kiếm ('.$s['tried'].' phương án, '.$compiles.' lần biên dịch) — đây là giới hạn của bộ giải, không phải bằng chứng nguồn sai.', ['budget' => $s['budget']], ['tried' => $s['tried'], 'compiles' => $compiles]);
        }

        return [
            'fill' => ['plan' => $best['built']['plan'] ?? $s['plan'], 'execution' => $best['built']['execution'] ?? $s['execution']],
            'tried' => $s['tried'],
            'problems' => array_values($problems),
            'chosen' => $best === null ? [] : ['vehicle' => $best['candidate']['vehicle'], 'camera' => $best['candidate']['camera']['best'] ?? null, 'stances' => $best['option']['stances'], 'starts' => $best['option']['starts'], 'compiles' => $compiles, 'errors' => $best['checked']['errors'], 'runtime_checked' => isset($best['runtime'])],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $errors  the errors a candidate keeps after its checks
     * @param  ?array<string, mixed>  $camera  the camera of the candidate
     * @return list<float|int> how a checked candidate ranks, smaller first: the errors that refuse it in the policy mode of the search (every error in strict; in a relaxed mode only the ones the render policy blocks), then every error, then (relaxed) how far its approved camera stands outside the room and the camera zones, then its score
     */
    private static function rank(array $s, array $errors, float $score, ?array $camera = null): array
    {
        $mode = (string) ($s['policy'] ?? Moto3DRenderPolicy::STRICT);
        $outside = ($s['relaxed'] ?? false) && $camera !== null ? round(max(0.0, -(float) ($camera['margin'] ?? 0.0)), 3) : 0.0;

        $readability = ($s['relaxed'] ?? false) ? (float) ($camera['readability'] ?? 0.0) : 0.0;
        return [count(array_filter($errors, static fn (array $error): bool => Moto3DRenderPolicy::blocks($error, $mode))), $mode === Moto3DRenderPolicy::READABLE ? $outside : 0.0, -$readability, count($errors), $outside, -(float) ($camera['motion_intent'] ?? 0.0), -$score];
    }

    /** @return list<float|int> prefer fewer failures, then the closest measured result; equal error counts must not discard a less obstructed candidate */
    private static function runtimeRank(array $problems): array
    {
        $missing = 0;
        $hidden = 0.0;
        foreach ($problems as $problem) {
            $missing += max(0, (int) ($problem['expected']['min_frames'] ?? 0) - (int) ($problem['actual']['readable_frames'] ?? 0));
            $hidden += (float) ($problem['actual']['worst_occluded_frac'] ?? 0);
        }
        return [count($problems), $missing, $hidden];
    }

    /** @return ?array<string, mixed> retry source-permitted camera candidates already measured in the zone when a required result falls outside the frame; action, stance and source camera numbers remain fixed */
    private static function runtimeCamera(array &$s, array $row, array $problems, array &$tried, int &$compiles): ?array
    {
        if (! array_filter($problems, static fn (array $p): bool => (($p['code'] ?? '') === 'camera.detail_unreadable' && ($p['actual']['failed']['framing'] ?? 0) > 0)
            || (($p['code'] ?? '') === 'camera.obstructed' && str_starts_with((string) ($p['actual']['by'] ?? ''), 'character:')))) return null;
        $candidate = $row['candidate'];
        $s['execution'] = $candidate['execution'];
        $current = $candidate['camera']['best'] ?? null;
        foreach ($candidate['camera']['options'] ?? [] as $camera) {
            $key = 'camera|'.hash('sha256', json_encode([$camera['position'], $camera['look_at'], $camera['functions']]));
            if (! $camera['ok'] || $camera === $current || isset($tried[$key])) continue;
            $tried[$key] = true;
            if ($compiles >= (int) $s['budget']['max_compiles']) break;
            $compiles++;
            $built = self::assemble($s, $candidate['vehicle'], $row['option'], $camera);
            $checked = self::validate($s, $built);
            if ($checked['errors'] !== []) continue;
            $candidate['camera']['best'] = $camera;
            return ['rank' => $row['rank'], 'built' => $built, 'checked' => $checked, 'candidate' => $candidate, 'option' => $row['option'], 'repair_kind' => 'camera'];
        }
        return null;
    }

    /** @return ?array<string, mixed> another source-permitted stance for the measured occluding actor, within the existing compile/runtime budgets; fixed starts, camera and working positions stay fixed */
    private static function runtimeStance(array &$s, array $row, array $problems, array &$tried, int &$compiles): ?array
    {
        $candidate = $row['candidate'];
        $s['execution'] = $candidate['execution'];
        foreach ($problems as $problem) {
            if (($problem['code'] ?? '') !== 'camera.obstructed' || ! preg_match('/^character:(CH[0-9]+)$/', (string) ($problem['actual']['by'] ?? ''), $match)) continue;
            $actor = $match[1];
            $time = (float) ($problem['t_ms'] ?? INF);
            $bindings = array_values(array_filter($s['rows'], static fn (array $binding): bool => $binding['binding']['actor'] === $actor && (int) $binding['binding']['start_ms'] <= $time));
            usort($bindings, static fn (array $a, array $b): int => [(int) $b['binding']['start_ms']] <=> [(int) $a['binding']['start_ms']]);
            foreach ($bindings as $binding) {
                $id = $binding['binding']['binding_id'];
                if ($binding['binding']['actor'] !== $actor || ! isset($row['option']['stances'][$id]) || ($row['option']['stances'][$id]['given'] ?? false)) continue;
                $pool = $candidate['layout']['sets'][$id] ?? [];
                $work = $candidate['layout']['points'][$id]['point'] ?? null;
                $camera = $candidate['camera']['best']['position'] ?? null;
                if ($work === null || $camera === null) continue;
                $away = self::unit(self::sub($work, $camera));
                $depth = static fn (array $stance): float => ($stance['position'][0] - $work[0]) * $away[0] + ($stance['position'][2] - $work[2]) * $away[2];
                usort($pool, static fn (array $a, array $b): int => [-round($depth($a), 4), (float) ($a['short_m'] ?? 0), -(float) $a['score']] <=> [-round($depth($b), 4), (float) ($b['short_m'] ?? 0), -(float) $b['score']]);
                foreach ($pool as $stance) {
                    if ($compiles >= (int) $s['budget']['max_compiles']) return null;
                    $key = $id.'|'.$stance['azimuth'].'|'.$stance['distance'];
                    if (isset($tried[$key]) || $stance['position'] === $row['option']['stances'][$id]['position']) continue;
                    $tried[$key] = true;
                    $clear = true;
                    foreach ($row['option']['starts'] as $other => $start) {
                        if ($other !== $actor && hypot($stance['position'][0] - $start['position'][0], $stance['position'][2] - $start['position'][2]) < max(self::gapOf($s, (string) $id), self::gapOf($s, self::firstStanceOf($s, (string) $other)))) $clear = false;
                    }
                    if (! $clear) continue;
                    $trial = $row['option'];
                    $trial['stances'][$id] = $stance;
                    if (($trial['starts'][$actor]['basis'] ?? '') === 'first_stance' && self::firstStanceOf($s, $actor) === $id) $trial['starts'][$actor] = ['position' => $stance['position'], 'heading' => $stance['heading'], 'pose' => 'stand', 'basis' => 'first_stance'];
                    $s['tried']++;
                    $compiles++;
                    $built = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
                    $checked = self::validate($s, $built);
                    if ($checked['errors'] === []) return ['rank' => self::rank($s, [], (float) $trial['score']), 'built' => $built, 'checked' => $checked, 'candidate' => $candidate, 'option' => $trial, 'repair_kind' => 'stance'];
                }
            }
        }
        return null;
    }

    /**
     * The executions tried for the props the shot leaves in the world with no place (parent_at_start world, no position:
     * the planner leaves where they lie open), best first: each on the top of a table of the set, at a spot of a grid on
     * its top (PROP_SPOT_SHARES along its longer side and across it, inset by half the prop and PROP_INSET_M), the tables
     * nearest the object the person who uses it worked on before in the shot first, then the spots nearest a camera zone
     * of the set (the work is staged toward the camera); at most budget.keep of them. One execution, unchanged, when the
     * shot has no such prop.
     *
     * @return list<array<string, mixed>>
     */
    private static function propVariants(array $s): array
    {
        $open = [];

        foreach ((array) ($s['execution']['resources'] ?? []) as $k => $resource) {
            if (($resource['parent_at_start'] ?? 'world') === 'world' && ! Moto3DStructure::vec3($resource['position'] ?? null)) {
                $open[$k] = $resource;
            }
        }

        $tables = array_values(array_filter((array) ($s['plan']['environment']['instance']['components'] ?? []), static fn (array $component): bool => in_array($component['type'] ?? null, self::PROP_SUPPORTS, true)));

        if ($open === [] || $tables === []) {
            return [$s['execution']];
        }

        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');
        $cameraZones = array_values(array_filter((array) ($s['instance_zones']['camera'] ?? []), 'is_array'));
        $spots = [];
        $first = array_key_first($open);
        $resource = $open[$first];
        $size = (array) (Moto3DPropCatalog::prop((string) ($resource['prop_id'] ?? ''))['size_m'] ?? [0.3, 0.0, 0.3]);
        $scale = (float) ($resource['scale'] ?? 1);
        $reference = null;

        foreach ($s['rows'] as $row) {
            if (in_array((string) $resource['id'], array_values((array) $row['binding']['objects']), true)) {
                foreach ($s['rows'] as $earlier) {
                    if ($earlier['binding']['actor'] === $row['binding']['actor'] && (int) $earlier['binding']['start_ms'] < (int) $row['binding']['start_ms']) {
                        foreach ((array) $earlier['binding']['objects'] as $ref) {
                            if (is_string($ref) && str_starts_with($ref, 'object:') && isset($components[substr($ref, 7)]) && $reference === null) {
                                $reference = self::vec($components[substr($ref, 7)]['position']);
                            }
                        }
                    }
                }

                break;
            }
        }

        foreach ($tables as $table) {
            $tableSize = self::vec($table['size']);
            $long = $tableSize[0] >= $tableSize[2] ? 0 : 2;
            $short = 2 - $long;
            $alongHalf = max(0.0, $tableSize[$long] / 2 - (float) ($size[0] ?? 0.3) * $scale / 2 - self::PROP_INSET_M);
            $acrossHalf = max(0.0, $tableSize[$short] / 2 - (float) ($size[2] ?? 0.3) * $scale / 2 - self::PROP_INSET_M);
            $centre = self::vec($table['position']);
            $rank = $reference === null ? 0.0 : round(hypot($centre[0] - $reference[0], $centre[2] - $reference[2]), 3);

            foreach (self::PROP_SPOT_SHARES as $a) {
                foreach ([-1.0, 0.0, 1.0] as $b) {
                    $local = [0.0, $tableSize[1], 0.0];
                    $local[$long] = round($a * $alongHalf, 6);
                    $local[$short] = round($b * $acrossHalf, 6);
                    $world = self::add($centre, Moto3DCoordinates::rotateByHeading($local, (float) ($table['heading_deg'] ?? 0)));
                    $near = $cameraZones === [] ? 0.0 : min(array_map(static fn (array $zone): float => hypot(max(0.0, abs($world[0] - $zone['center'][0]) - $zone['size'][0] / 2), max(0.0, abs($world[2] - $zone['center'][1]) - $zone['size'][1] / 2)), $cameraZones));
                    $spots[] = ['table' => $table['id'], 'local' => $local, 'rank' => [$rank, round($near, 3), $table['id'], $a, $b]];
                }
            }
        }

        usort($spots, static fn (array $x, array $y): int => $x['rank'] <=> $y['rank']);
        $out = [];

        foreach (array_slice($spots, 0, max(1, (int) $s['budget']['keep'])) as $spot) {
            $execution = $s['execution'];

            foreach (array_keys($open) as $k) {
                $execution['resources'][$k]['parent_at_start'] = 'object:'.$spot['table'];
                $execution['resources'][$k]['position'] = self::round6($spot['local']);
                $execution['resources'][$k]['rotation_deg'] ??= [0, 0, 0];
                $execution['resources'][$k]['assumption'] = "Nguồn không ghi chỗ đặt {$execution['resources'][$k]['prop_id']}; bộ giải đặt trên mặt {$spot['table']} — bàn gần vật người dùng nó làm việc trước đó trong shot, ở chỗ gần vùng camera.";
            }

            $out[] = $execution;
        }

        return $out;
    }

    /**
     * Repairs a checked layout one stance at a time: a binding whose stance the solver chose and that a check names
     * (execution.contact_lost: out of reach; execution.duration_conflict: a walk too long for its stage) takes the next
     * of its candidates (shorter distances first for a reach, nearer the stance before for a walk); the change is kept
     * when the errors become fewer. Bounded by the compile budget.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>} the option, its documents and its check
     */
    private static function repair(array &$s, array $candidate, array $option, array $built, array $checked, int &$compiles): array
    {
        $used = [];
        $spent = [];
        $s['sets'] = $candidate['layout']['sets'];

        while ($checked['errors'] !== [] && $compiles < (int) $s['budget']['max_compiles']) {
            $less = self::lessWork($s, $option, $checked['errors'], $spent);

            if ($less !== null) {
                [$id, $name, $value] = $less;
                $compiles++;
                $s['tried']++;
                $trial = $option;
                $trial['params'][$id][$name] = $value;
                $tryBuilt = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
                $tryChecked = self::validate($s, $tryBuilt);

                if (count($tryChecked['errors']) < count($checked['errors'])) {
                    [$option, $built, $checked] = [$trial, $tryBuilt, $tryChecked];
                } else {
                    $spent[$id][$name] = true;
                }

                continue;
            }

            $target = null;

            foreach ($checked['errors'] as $error) {
                $id = $error['binding_id'] ?? null;

                $stepShort = $error['code'] === 'execution.duration_conflict' && is_array($error['expected'] ?? null) && array_key_exists('min', $error['expected']);

                if (is_string($id) && ! $stepShort && in_array($error['code'], ['execution.contact_lost', 'execution.duration_conflict'], true) && isset($option['stances'][$id]) && ! ($option['stances'][$id]['given'] ?? false) && ! isset($used[$id]['done']) && count($used[$id] ?? []) < self::REPAIR_TRIES) {
                    $target = [$id, $error['code']];

                    break;
                }
            }

            if ($target === null) {
                break;
            }

            [$id, $code] = $target;
            $current = $option['stances'][$id];
            $previous = self::previousPlace($option, $s, $id);
            $wrists = $code === 'execution.contact_lost' ? self::wristTargets($s, $checked['compiled']['plan'], $id) : [];
            $pool = array_values(array_filter($s['sets'][$id] ?? [], static fn (array $stance): bool => ! isset($used[$id][$stance['azimuth'].'|'.$stance['distance']]) && ($stance['azimuth'] !== $current['azimuth'] || $stance['distance'] !== $current['distance'])));
            $far = static fn (array $stance): float => $wrists === [] ? $stance['distance'] : max(array_map(static fn (array $wrist): float => hypot($wrist[0] - $stance['position'][0], $wrist[2] - $stance['position'][2]), $wrists));
            usort($pool, static fn (array $a, array $b): int => $code === 'execution.contact_lost'
                ? [round($far($a), 4), $a['distance'], $a['azimuth']] <=> [round($far($b), 4), $b['distance'], $b['azimuth']]
                : [$previous === null ? 0 : round(hypot($a['position'][0] - $previous[0], $a['position'][2] - $previous[2]), 4), $a['azimuth']] <=> [$previous === null ? 0 : round(hypot($b['position'][0] - $previous[0], $b['position'][2] - $previous[2]), 4), $b['azimuth']]);
            $next = $pool[0] ?? null;

            if ($next === null) {
                $used[$id]['done'] = true;

                continue;
            }

            $used[$id][$next['azimuth'].'|'.$next['distance']] = true;
            $compiles++;
            $s['tried']++;
            $trial = $option;
            $trial['stances'][$id] = $next;

            foreach ($trial['starts'] as $person => $start) {
                if (($start['basis'] ?? null) === 'first_stance' && self::firstStanceOf($s, $person) === $id) {
                    $trial['starts'][$person] = ['position' => $next['position'], 'heading' => $next['heading'], 'pose' => 'stand', 'basis' => 'first_stance'];
                }
            }

            $tryBuilt = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
            $tryChecked = self::validate($s, $tryBuilt);

            if (count($tryChecked['errors']) < count($checked['errors'])) {
                [$option, $built, $checked] = [$trial, $tryBuilt, $tryChecked];
            }
        }

        return [$option, $built, $checked];
    }

    /**
     * The next smaller amount of work to try for a binding a duration conflict names: the first of REDUCIBLE the planner
     * left open for it (its open parameters) that is above the minimum of its schema and not tried in vain yet, one step
     * down (a count by one, a length to REDUCE_SHARE of it). A speed limit is never raised and the step is never moved;
     * only how much the open work does is lessened, as a solver choice of an open value.
     *
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, array<string, true>>  $spent  parameters whose reduction did not lessen the errors, by binding
     * @return ?array{0: string, 1: string, 2: int|float} binding id, parameter, value
     */
    private static function lessWork(array $s, array $option, array $errors, array $spent): ?array
    {
        foreach ($errors as $error) {
            $id = $error['binding_id'] ?? null;

            if (($error['code'] ?? null) !== 'execution.duration_conflict' || ! is_string($id)) {
                continue;
            }

            foreach ($s['rows'] as $row) {
                if ($row['binding']['binding_id'] !== $id) {
                    continue;
                }

                $values = Moto3DBehaviorCatalog::parameters($row['behavior'], array_replace((array) $row['binding']['parameters'], (array) ($option['params'][$id] ?? [])));

                foreach (self::REDUCIBLE as $name) {
                    $schema = (array) ($row['behavior']['parameters']['properties'][$name] ?? []);

                    if (! in_array($name, $s['open'][$id] ?? [], true) || isset($spent[$id][$name]) || ! is_numeric($values[$name] ?? null) || ! is_numeric($schema['minimum'] ?? null)) {
                        continue;
                    }

                    $value = ($schema['type'] ?? null) === 'integer' ? (int) $values[$name] - 1 : round((float) $values[$name] * self::REDUCE_SHARE, 4);

                    if ($value >= (float) $schema['minimum'] - 1e-9) {
                        return [$id, $name, ($schema['type'] ?? null) === 'integer' ? (int) $value : max((float) $schema['minimum'], (float) $value)];
                    }
                }
            }
        }

        return null;
    }

    /** @return list<list<float>> where the wrists of the person of a binding are keyed inside it in a compiled plan (the work the hands do: it does not move with the stance) */
    private static function wristTargets(array $s, array $plan, string $bindingId): array
    {
        $rows = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['binding_id'] === $bindingId));

        if ($rows === []) {
            return [];
        }

        $binding = $rows[0]['binding'];
        $out = [];

        foreach ((array) $plan['tracks'] as $track) {
            if (in_array($track['target'], ["effector:{$binding['actor']}.hand_l", "effector:{$binding['actor']}.hand_r"], true) && $track['property'] === 'position') {
                foreach ($track['keys'] as $key) {
                    if ($key['t_ms'] > $binding['start_ms'] && $key['t_ms'] < $binding['end_ms'] && is_array($key['value'])) {
                        $out[] = self::vec($key['value']);
                    }
                }
            }
        }

        return $out;
    }

    /** @return ?list<float> where the person of a binding stands before it in an option: the stance of their binding before, else their start */
    private static function previousPlace(array $option, array $s, string $bindingId): ?array
    {
        $actor = null;
        $before = null;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['binding_id'] === $bindingId) {
                $actor = $row['binding']['actor'];

                break;
            }

            $before[$row['binding']['actor']] = $option['stances'][$row['binding']['binding_id']]['position'] ?? ($before[$row['binding']['actor']] ?? null);
        }

        return $before[$actor] ?? ($option['starts'][$actor]['position'] ?? null);
    }

    /** @return ?string the first binding of a person that has a stance */
    private static function firstStanceOf(array $s, string $person): ?string
    {
        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $person && isset($s['sets'][$row['binding']['binding_id']])) {
                return $row['binding']['binding_id'];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> everything the search reads, once
     */
    private static function setup(array $planDraft, array $executionDraft, array $bindings, array $model, array $context): array
    {
        $plan = is_array($planDraft['document'] ?? null) ? $planDraft['document'] : $planDraft;
        $execution = is_array($executionDraft['document'] ?? null) ? $executionDraft['document'] : $executionDraft;
        $manifest = is_array($model['manifest'] ?? null) ? $model['manifest'] : $model;
        $points = [];

        foreach ([...(array) ($executionDraft['points'] ?? []), ...(array) ($execution['interaction_points'] ?? [])] as $point) {
            if (is_array($point) && is_string($point['id'] ?? null)) {
                $points[$point['id']] = $point;
            }
        }

        $parts = [];
        $anchor = (float) ($manifest['coordinate']['x_anchor_mm'] ?? 0);

        foreach ((array) ($manifest['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? false) === true) {
                $box = is_array($part['extent_mm'] ?? null) ? Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $anchor) : null;
                $parts[(string) $part['part_id']] = ['part' => $part, 'box' => $box, 'built' => ! empty($part['generator'])];
            }
        }

        $status = [];
        $open = [];

        foreach ($bindings as $row) {
            if (is_array($row) && is_string($row['binding_id'] ?? null)) {
                $status[$row['binding_id']] = (string) ($row['status'] ?? 'performed');
                $open[$row['binding_id']] = array_values(array_filter((array) ($row['open'] ?? []), 'is_string'));
            }
        }

        $rows = [];

        foreach ((array) ($execution['bindings'] ?? []) as $index => $binding) {
            $behavior = is_string($binding['behavior_id'] ?? null) ? Moto3DBehaviorCatalog::behavior($binding['behavior_id']) : null;

            if ($behavior !== null && ($status[$binding['binding_id']] ?? 'performed') === 'performed') {
                $rows[] = ['index' => $index, 'binding' => $binding, 'behavior' => $behavior];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [(int) $a['binding']['start_ms'], $a['index']] <=> [(int) $b['binding']['start_ms'], $b['index']]);
        $location = is_array($context['location'] ?? null) ? $context['location'] : (is_array($context['source']['location'] ?? null) ? $context['source']['location'] : null);
        $axes = [];

        foreach ((array) ($location['zones'] ?? []) as $zone) {
            if (is_array($zone) && is_string($zone['id'] ?? null) && in_array($zone['subject_axis'] ?? null, ['x', 'y'], true)) {
                $axes[$zone['id']] = $zone['subject_axis'];
            }
        }

        $runtime = $context['runtime_check'] ?? null;

        return [
            'plan' => $plan,
            'fixed' => (array) ($planDraft['fixed']['values'] ?? []),
            'draft' => is_array($planDraft['document'] ?? null) ? $planDraft : null,
            'bodies' => (array) ($planDraft['context']['bodies'] ?? []),
            'execution' => $execution,
            'work_postures' => Moto3DWorkPosture::fromSources((array) ($context['source'] ?? []), $plan),
            'points' => $points,
            'manifest' => $manifest,
            'parts' => $parts,
            'rows' => $rows,
            'open' => $open,
            'shot' => is_array($context['shot'] ?? null) ? $context['shot'] : (is_array($context['source']['shot'] ?? null) ? $context['source']['shot'] : null),
            'location' => $location,
            'axes' => $axes,
            'stands' => array_values((array) ($context['source']['layout']['stands'] ?? [])),
            'zone' => Moto3DCameraCheck::zone($plan),
            'instance_zones' => (array) ($plan['environment']['instance']['zones'] ?? []),
            'continuity' => is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : null,
            'budget' => array_merge(self::BUDGET, array_intersect_key((array) ($context['budget'] ?? []), self::BUDGET)),
            'tolerances' => is_array($context['tolerances'] ?? null) ? $context['tolerances'] : Moto3DTolerances::document(),
            'runtime_check' => is_callable($runtime) ? $runtime : null,
            'policy' => Moto3DRenderPolicy::mode($context['policy'] ?? null, Moto3DRenderPolicy::STRICT),
            'relaxed' => Moto3DRenderPolicy::relaxed(Moto3DRenderPolicy::mode($context['policy'] ?? null, Moto3DRenderPolicy::STRICT)),
            'people' => array_values(array_map(static fn (array $person): string => (string) $person['id'], (array) ($plan['initial_state']['characters'] ?? []))),
        ];
    }

    /** @return bool whether the candidate budget is used up */
    private static function spent(array $s): bool
    {
        return $s['tried'] >= (int) $s['budget']['max_candidates'];
    }

    /**
     * The vehicle placements the sources allow, best first: the position the draft fixes (a support) or continuity_in
     * gives, else where the floor plan the shot pinned has the motorcycle stand for each use of the shot
     * (MotoEnvironmentBuilder::stand()), else the centre of each subject zone of the set; the heading continuity_in gives, else the two directions
     * along the subject axis of the zone the vehicle stands in, else FREE_HEADINGS. A placement whose footprint leaves
     * the floor or enters a set object other than its support is dropped. Score: how far the footprint stays inside its
     * subject zone (negative outside).
     *
     * @return list<array{position: list<float>, heading: float, position_fixed: bool, heading_basis: string, axis: ?string, zone: ?string, score: float, footprint_margin: float}>
     */
    private static function vehicles(array &$s): array
    {
        $fixed = $s['fixed']['/vehicle/position'] ?? null;
        $continuity = $s['continuity']['vehicle'] ?? null;
        $subjects = array_values(array_filter((array) ($s['instance_zones']['subject'] ?? []), static fn (mixed $zone): bool => is_array($zone) && ($zone['kind'] ?? null) === 'subject'));
        $positions = [];

        $physical = ($s['plan']['vehicle']['presentation'] ?? 'physical') === 'physical';

        if (! $physical) {
            return [['position' => self::vec($s['plan']['vehicle']['position'] ?? [0, 0, 0]), 'heading' => (float) ($s['plan']['vehicle']['heading_deg'] ?? 0), 'position_fixed' => true, 'heading_basis' => 'not_physical', 'axis' => null, 'zone' => null, 'score' => 0.0, 'footprint_margin' => 0.0]];
        }

        $lifted = self::liftedFrom($s);

        if (Moto3DStructure::vec3($continuity['position'] ?? null)) {
            $positions[] = [self::vec($continuity['position']), true];
        } elseif (Moto3DStructure::vec3($fixed)) {
            $positions[] = [self::vec($fixed), true];
        } elseif ($lifted !== null) {
            $positions[] = [$lifted, true];
        } elseif ($s['stands'] !== []) {
            foreach ($s['stands'] as $stand) {
                $positions[] = [self::vec($stand['position']), false, $stand];
            }
        } else {
            foreach ($subjects as $zone) {
                $positions[] = [[(float) $zone['center'][0], (float) ($s['plan']['vehicle']['position'][1] ?? 0), (float) $zone['center'][1]], false];
            }

            $floor = $s['zone']['floor'];

            if ($positions === [] && $floor !== null) {
                $reach = self::restBox($s)['size'][2] / 2 + 0.25;

                for ($z = -$floor['half'][1] + $reach; $z <= $floor['half'][1] - $reach + 1e-9; $z += self::FLOOR_STEP_M) {
                    $positions[] = [self::add($floor['origin'], Moto3DCoordinates::rotateByHeading([0.0, 0.0, round($z, 4)], $floor['heading_deg'])), false];
                }
            }

            if ($positions === []) {
                $positions[] = [self::vec($s['plan']['vehicle']['position'] ?? [0, 0, 0]), false];
            }
        }

        $out = [];

        foreach ($positions as $placed) {
            [$position, $positionFixed] = $placed;
            $zone = self::zoneAt($subjects, $position);
            $stand = $placed[2] ?? null;
            $axis = $stand['axis'] ?? ($zone === null ? null : ($s['axes'][$zone['id']] ?? null));
            [$headings, $basis] = match (true) {
                Moto3DCoordinates::finite($continuity['heading_deg'] ?? null) => [[(float) $continuity['heading_deg']], 'continuity'],
                $axis === 'x' => [[90.0, 270.0], 'subject_axis'],
                $axis === 'y' => [[0.0, 180.0], 'subject_axis'],
                default => [array_map('floatval', self::FREE_HEADINGS), 'free'],
            };
            $azimuth = self::cameraSource($s)['azimuth_deg'];

            // The camera of the shot is told from the motorcycle, its plate from the place: of the ways the motorcycle may
            // point, only the one that has the shot look where its plate looks shows the same side of the set behind it.
            if (count($headings) > 1 && $azimuth !== null && isset($stand['bearing_deg'])) {
                // How far apart the two look: the camera stands at heading + azimuth and looks back from there.
                $apart = static fn (float $heading): float => abs(Moto3DCoordinates::normalizeDeg($heading + $azimuth - $stand['bearing_deg']) - 180.0);
                $least = min(array_map($apart, $headings));
                $headings = array_values(array_filter($headings, static fn (float $heading): bool => $apart($heading) <= $least + 1e-6));
            }

            foreach ($headings as $heading) {
                $s['tried']++;
                $boxes = self::vehicleBoxes($s, $position, $heading);
                $floor = self::floorMargin($s, $boxes);
                $support = self::componentUnder($s, $position);
                $blocked = array_filter($s['zone']['components'], static function (array $solid) use ($boxes, $support): bool {
                    if ($solid['ref'] === $support) {
                        return false;
                    }

                    foreach ($boxes as $box) {
                        if (self::boxesOverlap($box, self::solidBox($solid))) {
                            return true;
                        }
                    }

                    return false;
                });

                if ($floor < 0 || $blocked !== []) {
                    continue;
                }

                $inside = $zone === null ? 0.0 : self::insideZone($boxes, $zone);
                $out[] = ['position' => $position, 'heading' => $heading, 'position_fixed' => $positionFixed, 'heading_basis' => $basis, 'axis' => $axis, 'zone' => $zone['id'] ?? null, 'score' => min(0.0, $inside), 'footprint_margin' => round($inside, 4)];
            }
        }

        usort($out, static fn (array $a, array $b): int => [$b['score'], $a['heading']] <=> [$a['score'], $b['heading']]);

        return $out;
    }

    /** @return ?list<float> the top of the set object the first binding that lifts the vehicle takes it from (lift_transfer load vehicle, from an object): where the vehicle stands at the first frame */
    private static function liftedFrom(array $s): ?array
    {
        foreach ($s['rows'] as $row) {
            $from = $row['binding']['objects']['from'] ?? null;

            if ($row['behavior']['id'] === 'lift_transfer' && ($row['binding']['objects']['load'] ?? null) === 'vehicle' && is_string($from)) {
                foreach ($s['zone']['components'] as $solid) {
                    if ($solid['ref'] === $from) {
                        return [$solid['position'][0], $solid['position'][1] + $solid['size'][1], $solid['position'][2]];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Where the people stand for one vehicle placement: the work point of every stance binding (probed with the
     * compiler at distance 0), its stance candidates around it (STANCE_STEP_DEG, STANCE_SHARES of the default distance)
     * that stay on the floor clear of the vehicle, the set objects and the obstacle zones, and the chains of stances of
     * each person whose walks are clear and fit their stage at the walk limit, combined across people so that no two
     * stand closer than PERSON_GAP_M at once. A seated rider starts on the seat; continuity_in fixes a start.
     *
     * @return array{options: list<array{stances: array<string, array{azimuth: float, distance: float, position: list<float>}>, starts: array<string, array<string, mixed>>, score: float}>, score: float, points: array<string, array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    private static function layout(array &$s, array $vehicle): array
    {
        $probe = self::probe($s, $vehicle);
        $points = [];
        $problems = [];
        $seated = self::seatedRows($s);

        foreach ($s['rows'] as $row) {
            $binding = $row['binding'];
            $behavior = $row['behavior'];
            $role = self::STANCE_ROLES[$behavior['id']] ?? null;

            if ($binding['actor'] === 'vehicle' || $role === null || isset($seated[$binding['binding_id']])) {
                continue;
            }

            $given = array_key_exists('stand_azimuth_deg', (array) $binding['parameters']) && array_key_exists('stand_distance_m', (array) $binding['parameters']);
            $at = $probe['work'][$binding['binding_id']] ?? null;

            if ($at === null) {
                $problems[] = self::problem($s, 'planner.unsupported_action', "/bindings/{$row['index']}", "bộ giải không tìm được điểm làm việc của {$binding['binding_id']} ({$behavior['id']}) qua bộ biên dịch — thiếu vai hoặc tham số mà bộ giải không tự lập.", null, ['binding_id' => $binding['binding_id']], $binding);

                continue;
            }

            $points[$binding['binding_id']] = ['row' => $row, 'point' => $at, 'frame' => $probe['frames'][$binding['binding_id']], 'given' => $given, 'default' => (float) (Moto3DBehaviorCatalog::parameters($behavior, [])['stand_distance_m'] ?? 0.5), 'range' => self::distanceRange($behavior), 'wrists' => $probe['wrists'][$binding['binding_id']] ?? [], 'reach' => $probe['reach'][$binding['binding_id']] ?? null];
        }

        $people = [];
        $s['sets'] = [];
        $s['subjects'] = self::subjects($s, $points, $vehicle);

        foreach ($s['people'] as $person) {
            $people[$person] = self::chains($s, $vehicle, $person, $points, $probe);
        }

        $options = self::combine($s, $people);

        return ['options' => $options, 'score' => $options[0]['score'] ?? -100.0, 'points' => $points, 'problems' => $problems, 'probe' => $probe, 'sets' => $s['sets']];
    }

    /**
     * @return array<string, true> the bindings a person plays seated on the vehicle: from the start when their first binding is a SEATED behavior (or a seated press), after a mount_vehicle, until a dismount_walk
     */
    private static function seatedRows(array $s): array
    {
        $out = [];

        foreach ($s['people'] as $person) {
            $own = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['actor'] === $person));
            $seated = $own !== [] && (in_array($own[0]['behavior']['id'], self::SEATED, true) || ($own[0]['binding']['parameters']['seated'] ?? false) === true);

            foreach ($own as $row) {
                if ($seated || ($row['binding']['parameters']['seated'] ?? false) === true) {
                    $out[$row['binding']['binding_id']] = true;
                }

                $seated = match ($row['behavior']['id']) {
                    'mount_vehicle' => true,
                    'dismount_walk' => false,
                    default => $seated,
                };
            }
        }

        return $out;
    }

    /**
     * Compiles the draft twice with every open stance at the shortest distance the behavior takes, once at azimuth 0
     * and once at 180 (Moto3DBehaviorCompiler standPose): the middle of the two roots of a person at the end of a stance
     * binding is its work point, the direction from it to the first is the heading of the frame its stance is measured
     * in. Also reads the vehicle at 0 ms and the seat of the rider interface there.
     *
     * @return array{work: array<string, list<float>>, frames: array<string, float>, seat: ?list<float>, vehicle_start: list<float>}
     */
    private static function probe(array &$s, array $vehicle): array
    {
        $plan = self::placeParts($s, self::withVehicle($s['plan'], $vehicle), $vehicle)[0];
        $ends = [];
        $tracks = [];
        $placed = [];
        $picks = [];
        $wrists = [];
        $hands = [];
        $poses = [];

        foreach ([0, 180] as $azimuth) {
            $execution = $s['execution'];

            foreach ($s['rows'] as $row) {
                if (isset(self::STANCE_ROLES[$row['behavior']['id']])) {
                    $execution['bindings'][$row['index']]['parameters']['stand_azimuth_deg'] = $azimuth;
                    $execution['bindings'][$row['index']]['parameters']['stand_distance_m'] = self::distanceRange($row['behavior'])[0];
                }

                if ($row['behavior']['id'] === 'pull_stand' && ! Moto3DStructure::vec3($row['binding']['parameters']['to'] ?? null)) {
                    $execution['bindings'][$row['index']]['parameters']['to'] = self::standSlide($s, $row['binding']) ?? [0, 0, 0];
                }
            }

            $compiled = Moto3DBehaviorCompiler::compile($plan, $execution, $s['manifest'], ['bodies' => $s['bodies'] ?? []]);
            $refused = array_fill_keys(array_map(static fn (array $problem): string => (string) $problem['binding_id'], array_filter($compiled['problems'], static fn (array $problem): bool => in_array($problem['code'], ['execution.ref_missing', 'execution.parameter_invalid', 'execution.unsupported_behavior'], true))), true);
            $tracks = [];

            foreach ($compiled['plan']['tracks'] as $track) {
                $tracks[$track['target'].'|'.$track['property']] = array_column($track['keys'], 'value', 't_ms');
            }

            $segments = array_column(array_map(static fn (array $row): array => ['id' => $row['binding_id'], 'stages' => array_column((array) $row['segments'], null, 'stage')], (array) $compiled['execution']['bindings']), 'stages', 'id');

            foreach ($s['rows'] as $row) {
                $keys = $tracks['character:'.$row['binding']['actor'].'|position'] ?? null;
                $end = (int) $row['binding']['end_ms'];
                $walk = self::walkStage($row['behavior']);
                $reached = (int) ($segments[$row['binding']['binding_id']][$walk]['end_ms'] ?? $end);
                $reached = is_array($keys) && isset($keys[$reached]) ? $reached : $end;

                if (isset(self::STANCE_ROLES[$row['behavior']['id']]) && is_array($keys) && isset($keys[$reached]) && ! isset($refused[$row['binding']['binding_id']])) {
                    $ends[$row['binding']['binding_id']][$azimuth] = self::vec($keys[$reached]);
                }

                if (in_array($row['behavior']['id'], self::PLACED, true) && is_array($keys) && isset($keys[$end])) {
                    $placed[$row['binding']['binding_id']] = ['position' => self::vec($keys[$end]), 'heading' => (float) (($tracks['character:'.$row['binding']['actor'].'|heading_deg'] ?? [])[$end] ?? $vehicle['heading'])];
                }

                if ($azimuth === 0 && ! isset($refused[$row['binding']['binding_id']])) {
                    $wrists[$row['binding']['binding_id']] = self::wristTargets($s, $compiled['plan'], (string) $row['binding']['binding_id']);
                }

                if (! isset($refused[$row['binding']['binding_id']])) {
                    $leave = $walk === null ? (int) $row['binding']['start_ms'] : (int) ($segments[$row['binding']['binding_id']][$walk]['start_ms'] ?? $row['binding']['start_ms']);
                    $arrive = $walk === null ? (int) $row['binding']['start_ms'] : (int) ($segments[$row['binding']['binding_id']][$walk]['end_ms'] ?? $row['binding']['start_ms']);
                    $hands[$azimuth][$row['binding']['binding_id']] = array_values(array_map(static fn (array $key): array => $key + ['share' => $key['t'] >= $arrive ? null : round(($key['t'] - $leave) / max(1, $arrive - $leave), 6)], array_filter(self::handKeys($compiled['plan'], $row['binding']), static fn (array $key): bool => $key['t'] > $leave || $key['t'] >= $arrive)));
                    $poses[$row['binding']['binding_id']][] = self::workingPose($row['behavior'], $row['binding'], $hands[$azimuth][$row['binding']['binding_id']]);
                }

                if (in_array($row['behavior']['id'], self::CARRIES, true) && is_array($keys) && $azimuth === 0) {
                    $inside = array_filter($keys, static fn (int|string $t): bool => (int) $t >= (int) $row['binding']['start_ms'] && (int) $t <= $end, ARRAY_FILTER_USE_KEY);
                    ksort($inside);
                    $first = reset($inside);

                    foreach ($inside as $value) {
                        if ($first !== false && self::distance(self::vec($value), self::vec($first)) > Moto3DBehaviorCompiler::SAME_M) {
                            $picks[$row['binding']['binding_id']] = [(float) $value[0], 0.0, (float) $value[2]];

                            break;
                        }
                    }
                }
            }
        }

        $work = [];
        $frames = [];

        foreach ($ends as $id => $pair) {
            if (isset($pair[0], $pair[180])) {
                $work[$id] = [($pair[0][0] + $pair[180][0]) / 2, 0.0, ($pair[0][2] + $pair[180][2]) / 2];
                $frames[$id] = Moto3DCoordinates::directionToAzimuth(self::sub($pair[0], $work[$id]));
            }
        }

        $start = isset($tracks['vehicle|position']) ? self::vec(reset($tracks['vehicle|position'])) : $vehicle['position'];
        $seat = self::seat($s, $start, $vehicle['heading']);
        $reach = [];

        foreach ($hands[0] ?? [] as $id => $keys) {
            $other = $hands[180][$id] ?? [];
            $fixed = [];
            $byHand = static fn (array $rows, string $hand): array => array_values(array_filter($rows, static fn (array $row): bool => $row['hand'] === $hand));

            foreach (['hand_l', 'hand_r'] as $hand) {
                $mine = $byHand($keys, $hand);
                $theirs = $byHand($other, $hand);

                foreach ($mine as $n => $key) {
                    $twin = count($mine) === count($theirs) ? $theirs[$n] : null;

                    if ($twin === null) {
                        foreach ($theirs as $candidate) {
                            if ($twin === null || self::distance($candidate['position'], $key['position']) < self::distance($twin['position'], $key['position'])) {
                                $twin = $candidate;
                            }
                        }
                    }

                    if ($twin !== null && self::distance($twin['position'], $key['position']) <= self::FIXED_KEY_M) {
                        $fixed[] = ['position' => self::scale(self::add($key['position'], $twin['position']), 0.5)] + $key;
                    }
                }
            }
            $named = array_values(array_unique(array_filter($poses[$id] ?? [], 'is_string')));
            $pose = in_array('lean', $named, true) ? 'lean' : ($named[0] ?? null);

            if ($fixed !== [] && $pose !== null) {
                $reach[$id] = ['keys' => $fixed, 'poses' => $pose === 'lean' ? ['lean', 'deep_lean', 'crouch', 'deep_crouch'] : [$pose, 'deep_crouch']];
            }
        }

        return ['work' => $work, 'frames' => $frames, 'placed' => $placed, 'picks' => $picks, 'wrists' => $wrists, 'reach' => $reach, 'seat' => $seat, 'vehicle_start' => $start, 'vehicle_track' => $tracks['vehicle|position'] ?? []];
    }

    /**
     * @return list<array{hand: string, t: int, position: list<float>}> the wrist keys of the person of a binding while its working pose is fully in (Moto3DBehaviorCompiler reach(): from the start plus the pose blend, to the end less it)
     */
    private static function handKeys(array $plan, array $binding): array
    {
        $start = (int) $binding['start_ms'];
        $end = (int) $binding['end_ms'];
        $edge = min((float) Moto3DBehaviorCompiler::POSE_BLEND_MS, ($end - $start) / 3);
        $from = $start === 0 ? 0.0 : $start + $edge;
        $to = $end >= (int) ($plan['output']['duration_ms'] ?? PHP_INT_MAX) ? (float) $end : $end - $edge;
        $out = [];

        foreach ((array) $plan['tracks'] as $track) {
            foreach (['hand_l', 'hand_r'] as $hand) {
                if ($track['target'] === "effector:{$binding['actor']}.{$hand}" && $track['property'] === 'position') {
                    foreach ($track['keys'] as $key) {
                        if ($key['t_ms'] >= $from - 1e-9 && $key['t_ms'] <= $to + 1e-9 && is_array($key['value'])) {
                            $out[] = ['hand' => $hand, 't' => (int) $key['t_ms'], 'position' => self::vec($key['value'])];
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array{hand: string, t: int, position: list<float>}>  $keys  handKeys() of the binding
     * @return ?string the working pose of the action a binding compiles to before the compiler turns a lean it cannot reach into a crouch (Moto3DBehaviorCatalog::actionKind() at the height of the first wrist key at the work, Moto3DBehaviorCompiler::KIND_POSE), null when it has none (the reach of its arms is not measured)
     */
    private static function workingPose(array $behavior, array $binding, array $keys): ?string
    {
        $height = $keys === [] ? null : (float) $keys[0]['position'][1];
        $pose = Moto3DBehaviorCompiler::KIND_POSE[Moto3DBehaviorCatalog::actionKind($behavior, $binding, $height)] ?? null;

        return isset(Moto3DBehaviorCompiler::POSES[$pose]) ? $pose : null;
    }

    /**
     * How far the arms of a person standing at a root and facing a work point fall short of the wrist keys of a binding
     * that do not move with the stance, in the best working pose the compiler may turn to (Moto3DBehaviorCompiler reach():
     * the pose of the action, a lean that becomes a crouch, the full squat): the largest distance from the shoulder of the
     * side to a key less the arm, negative when every key is in reach. The shoulder is the compiler's (pelvis, spine at 0.4
     * of the pitch, chest at the pitch of the pose). A key the hands reach while the person still walks to the stance
     * (its share of the walk stage) is measured from the root on the straight walk from where they stood before (the
     * compiler moves the root and turns the heading linearly over the walk); without that place only the keys at the
     * stance count. Engine limit; no reach measured gives -INF.
     *
     * @param  ?array{keys: list<array{hand: string, t: int, position: list<float>, share: ?float}>, poses: list<string>}  $reach
     * @param  ?array{position: list<float>, heading: float}  $before  where the person stands before the walk to the stance
     * @param  float  $h  the height of the person (heightOf())
     */
    private static function reachMiss(?array $reach, array $root, float $heading, ?array $before = null, float $h = Moto3DBehaviorCompiler::HEIGHT_M): float
    {
        if ($reach === null) {
            return -INF;
        }

        $body = Moto3DBehaviorCompiler::BODY;
        $arm = ($body['upper_arm'] + $body['lower_arm']) * $h;
        $best = INF;
        $keys = [];

        foreach ($reach['keys'] as $key) {
            $share = $key['share'] ?? null;

            if ($share === null) {
                $keys[] = [$key, $root, $heading];
            } elseif ($before !== null) {
                $turn = fmod($heading - $before['heading'] + 540.0, 360.0) - 180.0;
                $keys[] = [$key, self::add($before['position'], self::scale(self::sub($root, $before['position']), $share)), $before['heading'] + $turn * $share];
            }
        }

        if ($keys === []) {
            return -INF;
        }

        foreach ($reach['poses'] as $pose) {
            [$pelvis, $pitch] = Moto3DBehaviorCompiler::POSES[$pose];
            $spine = deg2rad(0.4 * $pitch);
            $chest = deg2rad($pitch);
            $rise = $body['shoulder_rise'] * $h;
            $worst = -INF;

            foreach ($keys as [$key, $root, $heading]) {
                $local = [
                    ($key['hand'] === 'hand_l' ? 1 : -1) * $body['shoulder_half_width'] * $h,
                    $pelvis[1] * $h + $body['spine_offset'] * $h + $body['spine_length'] * $h * cos($spine) + $rise * cos($chest),
                    $pelvis[2] * $h + $body['spine_length'] * $h * sin($spine) + $rise * sin($chest),
                ];
                $shoulder = self::add([$root[0], $root[1], $root[2]], Moto3DCoordinates::rotateByHeading($local, $heading));
                $worst = max($worst, self::distance($key['position'], $shoulder) - $arm);
            }

            $best = min($best, $worst);
        }

        return $best;
    }

    /** @return array{0: float, 1: float} the stand distances a behavior takes (its parameter schema) */
    private static function distanceRange(array $behavior): array
    {
        $schema = (array) ($behavior['parameters']['properties']['stand_distance_m'] ?? []);

        return [(float) ($schema['minimum'] ?? 0.25), (float) ($schema['maximum'] ?? 1.2)];
    }

    /** @return ?list<float> the world floor point under the seat of the rider interface for a vehicle at a place */
    private static function seat(array $s, array $position, float $heading): ?array
    {
        foreach ($s['points'] as $point) {
            if (($point['kind'] ?? null) === 'seat') {
                $local = self::pointLocal($s, $point);

                if ($local !== null) {
                    $world = self::add($position, Moto3DCoordinates::rotateByHeading($local, $heading));

                    return [$world[0], 0.0, $world[2]];
                }
            }
        }

        return null;
    }

    /** @return ?list<float> a point of the model in the vehicle frame (a part frame is the rest transform of the part) */
    private static function pointLocal(array $s, array $point): ?array
    {
        $frame = (string) ($point['frame'] ?? 'vehicle');

        if ($frame === 'vehicle') {
            return self::vec($point['position']);
        }

        if (str_starts_with($frame, 'part:') && isset($s['parts'][substr($frame, 5)])) {
            return self::add(self::vec($s['parts'][substr($frame, 5)]['part']['transform']['position'] ?? [0, 0, 0]), self::vec($point['position']));
        }

        return null;
    }

    /**
     * The stance chains of one person, best first: for each stance binding the candidates around its work point, then
     * the sequence with clear walks that fit their stage at the walk limit (from the start: continuity_in, the seat of a
     * seated rider, else the first stance itself). A binding with its stance given keeps it.
     *
     * @param  array<string, array<string, mixed>>  $points
     * @return list<array{stances: array<string, array<string, mixed>>, start: array<string, mixed>, score: float, walks: list<array<string, mixed>>}>
     */
    private static function chains(array &$s, array $vehicle, string $person, array $points, array $probe): array
    {
        $own = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['actor'] === $person));
        $seated = $own !== [] && (in_array($own[0]['behavior']['id'], self::SEATED, true) || ($own[0]['binding']['parameters']['seated'] ?? false) === true);
        $continued = null;

        foreach ((array) ($s['continuity']['characters'] ?? []) as $key => $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? $key) : '';

            if ($id === $person && Moto3DStructure::vec3($row['position'] ?? null)) {
                $continued = ['position' => self::vec($row['position']), 'heading' => (float) ($row['heading_deg'] ?? 0), 'pose' => (string) ($row['pose'] ?? 'stand'), 'basis' => 'continuity'];
            }
        }

        $placed = $own !== [] ? ($probe['placed'][$own[0]['binding']['binding_id']] ?? null) : null;
        $start = $continued ?? match (true) {
            $seated && $probe['seat'] !== null => ['position' => $probe['seat'], 'heading' => $vehicle['heading'], 'pose' => 'sit_vehicle', 'basis' => 'seat'],
            $placed !== null => ['position' => [$placed['position'][0], 0.0, $placed['position'][2]], 'heading' => $placed['heading'], 'pose' => 'stand', 'basis' => $own[0]['behavior']['id']],
            default => null,
        };
        $stanceRows = array_values(array_filter($own, static fn (array $row): bool => isset($points[$row['binding']['binding_id']])));

        if ($stanceRows === []) {
            return [['stances' => [], 'start' => $start ?? ['position' => self::parking($s, $vehicle, $person), 'heading' => $vehicle['heading'], 'pose' => 'stand', 'basis' => 'idle'], 'score' => 0.0, 'walks' => []]];
        }

        $sets = [];

        foreach ($stanceRows as $row) {
            $id = $row['binding']['binding_id'];
            $sets[$id] = self::stances($s, $vehicle, $points[$id], $person);
            $s['sets'][$id] = $sets[$id];
        }

        $head = $stanceRows[0];
        $headId = $head['binding']['binding_id'];
        $carry = $start === null && $head === $own[0] && in_array($head['behavior']['id'], self::CARRIES, true);

        if ($carry && ! self::holdsPart($s, $head) && isset($probe['picks'][$headId])) {
            $start = ['position' => $probe['picks'][$headId], 'heading' => self::facing($probe['picks'][$headId], $points[$headId]['point'], 0.0), 'pose' => 'stand', 'basis' => 'pick'];
        }

        $chains = [['stances' => [], 'last' => $start['position'] ?? null, 'score' => 0.0, 'walks' => [], 'start' => $start]];

        if ($start === null && $head === $own[0] && ($head['behavior']['id'] === 'walk_to' || $carry)) {
            $chains = self::walkStarts($s, $vehicle, $head, $sets[$headId], $points[$headId]['point']);
        }

        foreach ($stanceRows as $at => $row) {
            $id = $row['binding']['binding_id'];
            $next = [];
            $pool = self::stancePool($sets[$id], isset($stanceRows[$at + 1]) ? $points[$stanceRows[$at + 1]['binding']['binding_id']]['point'] : null, max(1, 4 * (int) $s['budget']['keep']));

            foreach ($chains as $chain) {
                foreach ($pool as $stance) {
                    $s['tried']++;
                    $walk = $chain['last'] === null ? null : self::walk($s, $vehicle, $row, $chain['last'], $stance['position']);

                    if ($walk !== null && ! $walk['ok']) {
                        continue;
                    }

                    $was = $chain['heading'] ?? ($chain['start']['heading'] ?? null);
                    $underway = $chain['last'] === null || $was === null ? -INF : self::reachMiss($points[$id]['reach'] ?? null, $stance['position'], (float) $stance['heading'], ['position' => $chain['last'], 'heading' => (float) $was], self::heightOf($s, $person));
                    $late = is_finite($underway) ? max(0.0, max(0.0, $underway - Moto3DBehaviorCompiler::REACH_SLACK_M) - (float) ($stance['short_m'] ?? 0.0)) : 0.0;
                    $spin = $was !== null && self::spins((float) $was, (float) $stance['heading']) ? self::SPIN_PENALTY : 0.0;
                    $next[] = ['stances' => $chain['stances'] + [$id => $stance], 'last' => $stance['position'], 'heading' => $stance['heading'], 'score' => $chain['score'] + $stance['score'] - self::REACH_PENALTY * $late - $spin - ($walk === null ? 0.0 : $walk['metres'] * 0.2), 'walks' => $walk === null ? $chain['walks'] : [...$chain['walks'], $walk], 'start' => $chain['start']];
                }
            }

            if ($next === []) {
                foreach ($chains as $chain) {
                    foreach ($pool as $stance) {
                        $walk = $chain['last'] === null ? null : self::walk($s, $vehicle, $row, $chain['last'], $stance['position']);
                        $next[] = ['stances' => $chain['stances'] + [$id => $stance], 'last' => $stance['position'], 'score' => $chain['score'] - 50.0 - ($walk === null ? 0.0 : $walk['metres']), 'walks' => $walk === null ? $chain['walks'] : [...$chain['walks'], $walk], 'start' => $chain['start'], 'unfit' => [...($chain['unfit'] ?? []), $id]];
                    }
                }
            }

            usort($next, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $chains = self::diverse($next, (int) $s['budget']['keep']);

            if (isset($stanceRows[$at + 1])) {
                $then = $points[$stanceRows[$at + 1]['binding']['binding_id']]['point'];
                $near = $next;
                usort($near, static fn (array $a, array $b): int => [round(hypot($a['last'][0] - $then[0], $a['last'][2] - $then[2]), 4), -$a['score']] <=> [round(hypot($b['last'][0] - $then[0], $b['last'][2] - $then[2]), 4), -$b['score']]);
                $chains = [...$chains, ...self::diverse($near, (int) $s['budget']['keep'])];
            }
        }

        $out = [];

        foreach ($chains as $chain) {
            $first = reset($chain['stances']);
            $out[] = ['stances' => $chain['stances'], 'start' => $chain['start'] ?? ['position' => $first['position'], 'heading' => $first['heading'], 'pose' => 'stand', 'basis' => 'first_stance'], 'score' => $chain['score'], 'walks' => $chain['walks'], 'unfit' => $chain['unfit'] ?? []];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $stances  stances() of a binding, best first
     * @param  ?list<float>  $then  the work point of the next stance binding of the same person, when there is one
     * @return list<array<string, mixed>> the stances a chain tries for the binding: the $size best, then the $size nearest the next work point (the shortest walks on), without repeats, in that order
     */
    private static function stancePool(array $stances, ?array $then, int $size): array
    {
        $pool = array_slice($stances, 0, $size);

        if ($then !== null) {
            $near = $stances;
            usort($near, static fn (array $a, array $b): int => [round(hypot($a['position'][0] - $then[0], $a['position'][2] - $then[2]), 4), $a['distance'], $a['azimuth']] <=> [round(hypot($b['position'][0] - $then[0], $b['position'][2] - $then[2]), 4), $b['distance'], $b['azimuth']]);
            $seen = array_fill_keys(array_map(static fn (array $stance): string => $stance['azimuth'].'|'.$stance['distance'], $pool), true);

            foreach (array_slice($near, 0, $size) as $stance) {
                if (! isset($seen[$stance['azimuth'].'|'.$stance['distance']])) {
                    $pool[] = $stance;
                }
            }
        }

        return $pool;
    }

    /**
     * Whether turning from one heading to the heading of a stance makes the compiled root turn a full circle while the
     * person stands at it: Moto3DBehaviorCompiler goTo() keys the arrival with the equivalent of the stance heading nearest
     * the heading before (it may leave 0–360), while the hold key at the end of the binding carries the stance heading as
     * 0–360, so the root turns 360° in between when the two differ (engine limit, reported to the compiler owner).
     */
    public static function spins(float $was, float $heading): bool
    {
        $target = Moto3DCoordinates::normalizeDeg($heading);
        $arrive = $was + fmod($target - $was + 540.0, 360.0) - 180.0;

        return abs($arrive - $target) > 1e-6;
    }

    /**
     * @param  list<array<string, mixed>>  $chains  best first
     * @return list<array<string, mixed>> at most $keep chains, best first, none whose last stance is within DIVERSE_M of one kept before it; the rest in order when fewer differ
     */
    private static function diverse(array $chains, int $keep): array
    {
        $kept = [];
        $rest = [];

        foreach ($chains as $chain) {
            $near = array_filter($kept, static fn (array $other): bool => hypot($other['last'][0] - $chain['last'][0], $other['last'][2] - $chain['last'][2]) < self::DIVERSE_M);

            if ($near === [] && count($kept) < $keep) {
                $kept[] = $chain;
            } else {
                $rest[] = $chain;
            }
        }

        return array_slice([...$kept, ...$rest], 0, $keep);
    }

    /** @return bool whether every part a carry binding brings hangs on a hand of its actor at the first frame (the initial state of the plan) */
    private static function holdsPart(array $s, array $row): bool
    {
        $parents = array_column((array) ($s['plan']['initial_state']['parts'] ?? []), 'parent', 'part_id');
        $refs = array_values(array_filter([$row['binding']['objects']['part'] ?? null, $row['binding']['objects']['part_2'] ?? null], 'is_string'));

        foreach ($refs as $ref) {
            $parent = str_starts_with($ref, 'part:') ? ($parents[substr($ref, 5)] ?? 'vehicle') : null;

            if (! is_string($parent) || ! str_starts_with($parent, 'hand:'.$row['binding']['actor'].'.')) {
                return false;
            }
        }

        return $refs !== [];
    }

    /**
     * Where a person whose first step is a walk starts: WALK_START_SHARES of the longest walk its stage allows before
     * a stance of the destination, on a line away from the work point that is clear and ends on free floor.
     *
     * @param  list<array<string, mixed>>  $stances  stances() of the walk
     * @return list<array{stances: array, last: list<float>, score: float, walks: list, start: array<string, mixed>}>
     */
    private static function walkStarts(array &$s, array $vehicle, array $row, array $stances, array $point): array
    {
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
        $window = self::longestStage($row['behavior'], $row['binding'], 'travel');
        $carry = self::holdsPart($s, $row) ? self::carried($s, $row) : null;
        $out = [];

        foreach (array_slice($stances, 0, (int) $s['budget']['keep']) as $stance) {
            foreach (self::WALK_START_SHARES as $share) {
                $metres = $share * $window / 1000 * Moto3DBehaviorCompiler::WALK_MAX_MPS;
                $away = self::unit([$stance['position'][0] - $point[0], 0.0, $stance['position'][2] - $point[2]]);

                foreach ([0.0, 45.0, -45.0, 90.0, -90.0] as $turn) {
                    $s['tried']++;
                    $direction = Moto3DCoordinates::rotateByHeading($away, $turn);
                    $from = [$stance['position'][0] + $direction[0] * $metres, 0.0, $stance['position'][2] + $direction[2] * $metres];

                    if (self::blocked($s, $boxes, $from, self::BODY_RADIUS_M) !== null || ! self::lineClear($s, $boxes, $from, $stance['position'], $carry)) {
                        continue;
                    }

                    $out[] = ['stances' => [], 'last' => self::round6($from), 'score' => -abs($turn) / 90.0, 'walks' => [], 'start' => ['position' => self::round6($from), 'heading' => self::facing($from, $stance['position'], 0.0), 'pose' => 'stand', 'basis' => 'walk_start']];

                    break 2;
                }
            }
        }

        return $out === [] ? [['stances' => [], 'last' => null, 'score' => 0.0, 'walks' => [], 'start' => null]] : $out;
    }

    /**
     * The stance candidates of a binding around its work point, best first: a given stance alone; else every
     * STANCE_STEP_DEG azimuth at STANCE_SHARES of the default distance that stays on the floor, clear of the vehicle, the
     * set objects and the obstacle zones (BODY_RADIUS_M). Score: in a work zone of the set, near the default distance.
     *
     * @return list<array{azimuth: float, distance: float, position: list<float>, heading: float, score: float, zone: ?string}>
     */
    private static function stances(array &$s, array $vehicle, array $work, string $person): array
    {
        $point = $work['point'];
        $binding = $work['row']['binding'];

        if (isset($s['work_postures'][$person])) {
            $support = $s['work_postures'][$person];
            $position = $support['position'];
            $delta = self::sub($position, $point);
            $world = Moto3DCoordinates::directionToAzimuth($delta);
            return [['azimuth' => Moto3DCoordinates::normalizeDeg($world - $work['frame']), 'distance' => hypot($delta[0], $delta[2]),
                'position' => $position, 'heading' => $support['heading_deg'], 'score' => 0.0, 'zone' => null]];
        }

        if ($work['given']) {
            $azimuth = (float) $binding['parameters']['stand_azimuth_deg'];
            $distance = (float) $binding['parameters']['stand_distance_m'];
            $direction = Moto3DCoordinates::azimuthToDirection($azimuth + $work['frame']);
            $position = [$point[0] + $direction[0] * $distance, 0.0, $point[2] + $direction[2] * $distance];

            return [['azimuth' => $azimuth, 'distance' => $distance, 'position' => $position, 'heading' => self::facing($position, $point, $azimuth + $work['frame']), 'score' => 0.0, 'zone' => null, 'given' => true]];
        }

        $works = array_values(array_filter((array) ($s['instance_zones']['subject'] ?? []), static fn (mixed $zone): bool => is_array($zone) && ($zone['kind'] ?? null) === 'work'));
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
        $out = [];

        $distances = array_map(static fn (float $share): float => round(min($work['range'][1], max($work['range'][0], $work['default'] * $share)), 4), self::STANCE_SHARES);

        for ($d = $work['range'][0]; $d <= $work['range'][1] + 1e-9; $d += self::STANCE_STEP_M) {
            $distances[] = round($d, 4);
        }

        $step = ($s['sight'] ?? []) === [] ? self::STANCE_STEP_DEG : self::SIGHT_STANCE_STEP_DEG;

        foreach (array_values(array_unique($distances)) as $distance) {
            $share = $distance / max(1e-9, $work['default']);

            for ($k = 0; $k < 360 / $step; $k++) {
                $s['tried']++;
                $world = (float) ($k * $step);
                $direction = Moto3DCoordinates::azimuthToDirection($world);
                $position = [$point[0] + $direction[0] * $distance, 0.0, $point[2] + $direction[2] * $distance];

                if (self::blocked($s, $boxes, $position, self::BODY_RADIUS_M) !== null) {
                    continue;
                }

                $zone = self::zoneAt($works, $position);
                $far = $work['wrists'] === [] ? 0.0 : max(array_map(static fn (array $wrist): float => hypot($wrist[0] - $position[0], $wrist[2] - $position[2]), $work['wrists']));
                $heading = self::facing($position, $point, $world);
                $miss = self::reachMiss($work['reach'] ?? null, $position, $heading, null, self::heightOf($s, $person));
                $short = is_finite($miss) ? max(0.0, $miss - Moto3DBehaviorCompiler::REACH_SLACK_M) : 0.0;
                $beyond = is_finite($miss) || $work['wrists'] === [] ? 0.0 : max(0.0, $far - self::REACH_M);
                $hidden = self::stanceBlocks($s, $binding, $position);
                $away = self::faceAway($s, $binding, $position, $heading);
                $out[] = [
                    'azimuth' => round(Moto3DCoordinates::normalizeDeg($world - $work['frame']), 4),
                    'distance' => $distance,
                    'position' => [round($position[0], 6), 0.0, round($position[2], 6)],
                    'heading' => $heading,
                    'face_away' => $away,
                    'score' => round(($zone === null ? 0.0 : 1.0) - abs($share - 1.0) * 0.5 - self::REACH_PENALTY * $short - self::FAR_PENALTY * $beyond - self::SIGHT_PENALTY * $hidden - self::FACE_PENALTY * $away, 6),
                    'zone' => $zone['id'] ?? null,
                    'reach_m' => round($far, 4),
                    'miss_m' => is_finite($miss) ? round($miss, 4) : null,
                    'short_m' => round($short, 6),
                ];
            }
        }

        usort($out, static fn (array $a, array $b): int => [$b['score'], $a['distance'], $a['azimuth']] <=> [$a['score'], $b['distance'], $b['azimuth']]);

        return $out;
    }

    /**
     * A walk of a person from one root to the stance of a binding: its straight length, whether the straight line
     * stays clear of the vehicle and the set objects (the compiler walks straight; engine limit) and whether it fits the
     * longest walk stage the binding can be given at the walk limit (Moto3DBehaviorCatalog::allocate() with a demand).
     *
     * @return array{ok: bool, metres: float, ms: int, need_ms: int, clear: bool, binding_id: string}
     */
    private static function walk(array $s, array $vehicle, array $row, array $from, array $to): array
    {
        $metres = hypot($to[0] - $from[0], $to[2] - $from[2]);
        $stage = self::walkStage($row['behavior']);
        $window = $stage === null ? 0 : self::longestStage($row['behavior'], $row['binding'], $stage);
        $need = (int) ceil($metres / Moto3DBehaviorCompiler::WALK_MAX_MPS * 1000);
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
        $carry = self::carried($s, $row);
        $path = $row['behavior']['id'] === 'walk_to' || ($row['behavior']['id'] === 'carry_place' && ($carry['to_vehicle'] ?? true) === false)
            ? self::route($s, $boxes, $from, $to, $carry)
            : (self::lineClear($s, $boxes, $from, $to, $carry) ? [$from, $to] : null);
        $clear = $path !== null;
        if ($path !== null) {
            $metres = self::pathLength($path);
            $need = (int) ceil($metres / Moto3DBehaviorCompiler::WALK_MAX_MPS * 1000);
        }

        return ['ok' => $clear && ($metres <= Moto3DBehaviorCompiler::SAME_M || $need <= $window), 'metres' => round($metres, 4), 'ms' => $window, 'need_ms' => $need, 'clear' => $clear, 'binding_id' => (string) $row['binding']['binding_id']];
    }

    /** @return ?string the stage a behavior walks to its work stance in */
    private static function walkStage(array $behavior): ?string
    {
        $stages = array_column((array) $behavior['stages'], 'stage');

        foreach (self::WALK_STAGES as $stage) {
            if (in_array($stage, $stages, true)) {
                return $stage;
            }
        }

        return null;
    }

    /** @return int the longest a stage of a binding can be made by a demand (Moto3DBehaviorCatalog::allocate()), by bisection on whole milliseconds */
    private static function longestStage(array $behavior, array $binding, string $stage): int
    {
        $start = (int) $binding['start_ms'];
        $end = (int) $binding['end_ms'];
        $read = Moto3DBehaviorCatalog::readStage(Moto3DBehaviorCatalog::results($behavior, ['objects' => (array) $binding['objects'], 'parameters' => Moto3DBehaviorCatalog::parameters($behavior, (array) $binding['parameters'])]), $behavior);
        $readMs = 6 * 1000 / Moto3DShotDraft::FPS;
        $low = 0;
        $high = $end - $start;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            $fits = Moto3DBehaviorCatalog::allocate($behavior, $start, $end, $read, $readMs, false, [$stage => $mid])['demand_met'];
            [$low, $high] = $fits ? [$mid, $high] : [$low, $mid - 1];
        }

        return $low;
    }

    /** @return float the height of a person of the shot: the one the approved script gives (draft context bodies), else Moto3DBehaviorCompiler::HEIGHT_M */
    private static function heightOf(array $s, string $person): float
    {
        $height = $s['bodies'][$person]['height_m'] ?? null;

        return is_numeric($height) && (float) $height > 0 ? (float) $height : Moto3DBehaviorCompiler::HEIGHT_M;
    }

    /** @return float the height of the tallest person of the shot (a walk sweeps a body of at least that height), else Moto3DBehaviorCompiler::HEIGHT_M */
    private static function tallest(array $s): float
    {
        return max([Moto3DBehaviorCompiler::HEIGHT_M, ...array_map(static fn (string $person): float => self::heightOf($s, $person), array_keys((array) ($s['bodies'] ?? [])))]);
    }

    /**
     * @return float the least distance between the root of a person at the stance of a binding (or at the start its first stance binding opens) and another person: the person_gap_m of the binding's behavior (Moto3DBehaviorCatalog::personGap(), animation policy with its basis), else PERSON_GAP_M
     */
    private static function gapOf(array $s, ?string $bindingId): float
    {
        foreach ($bindingId === null ? [] : $s['rows'] as $row) {
            if ($row['binding']['binding_id'] === $bindingId) {
                return Moto3DBehaviorCatalog::personGap($row['behavior'], self::PERSON_GAP_M);
            }
        }

        return self::PERSON_GAP_M;
    }

    /**
     * The layouts of all people together, best first: one chain per person, the first combination (in the order of
     * their chains) in which no two people stand closer than the larger of their two gaps (gapOf(): the person gap of
     * the behavior each works at that place, else PERSON_GAP_M) while both are on their stances.
     *
     * @param  array<string, list<array<string, mixed>>>  $people
     * @return list<array{stances: array<string, array<string, mixed>>, starts: array<string, array<string, mixed>>, score: float}>
     */
    private static function combine(array &$s, array $people): array
    {
        $combos = [['stances' => [], 'starts' => [], 'score' => 0.0, 'places' => []]];

        foreach ($people as $person => $chains) {
            $next = [];
            $crowded = [];

            foreach ($combos as $combo) {
                foreach ($chains as $chain) {
                    $s['tried']++;
                    $first = array_key_first($chain['stances']);
                    $places = [[$chain['start']['position'], self::gapOf($s, is_string($first) ? $first : null)]];

                    foreach ($chain['stances'] as $id => $stance) {
                        $places[] = [$stance['position'], self::gapOf($s, (string) $id)];
                    }

                    $gap = INF;

                    foreach ($combo['places'] as [$other, $otherGap]) {
                        foreach ($places as [$place, $placeGap]) {
                            $gap = min($gap, hypot($place[0] - $other[0], $place[2] - $other[2]) - max($placeGap, $otherGap));
                        }
                    }

                    $row = ['stances' => $combo['stances'] + $chain['stances'], 'starts' => $combo['starts'] + [$person => $chain['start']], 'score' => $combo['score'] + $chain['score'], 'places' => [...$combo['places'], ...$places], 'gap' => $gap];

                    if ($gap >= -1e-9) {
                        $next[] = $row;
                    } else {
                        $crowded[] = $row;
                    }
                }
            }

            if ($next === []) {
                usort($crowded, static fn (array $a, array $b): int => [$b['gap'], $b['score']] <=> [$a['gap'], $a['score']]);
                $next = array_map(static fn (array $row): array => ['score' => $row['score'] - 100.0] + $row, $crowded);
            }

            usort($next, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $combos = array_slice($next, 0, (int) $s['budget']['keep']);
        }

        return array_map(static fn (array $combo): array => ['stances' => $combo['stances'], 'starts' => $combo['starts'], 'score' => $combo['score']], $combos);
    }

    /**
     * The opening camera and the parameters of each camera function for a vehicle placement and a layout, best first:
     * the look point on the target of the shot (its part, the vehicle, the person, else the work of the first step) at
     * the height the approved height, distance and elevation give, the camera at the approved azimuth around it from the
     * front of the vehicle (every FREE_AZIMUTH_STEP_DEG when none), each function from its approved move with the
     * amounts tried in order when the shot gives none; a candidate is ok when every frame the check places stays in the
     * room and in a camera zone of the set (zone_margin_m). A tracking camera looks at the point it rides on.
     *
     * @return array{best: ?array<string, mixed>, options: list<array<string, mixed>>, tried: int, looks: int, in_frame: int, source: array<string, mixed>}
     */
    private static function camera(array &$s, array $vehicle, array $layout, ?array $alternateAzimuths = null): array
    {
        $source = self::cameraSource($s);
        $looks = self::looks($s, $vehicle, $layout, $source);
        $azimuths = $source['azimuth_deg'] === null ? range(0, 359, self::FREE_AZIMUTH_STEP_DEG) : [Moto3DCoordinates::normalizeDeg($source['azimuth_deg'] + $vehicle['heading'])];
        if ($alternateAzimuths !== null) $azimuths = $alternateAzimuths;
        $best = null;
        $count = 0;
        $options = [];
        $plan = self::withVehicle($s['plan'], $vehicle);
        $focal = (float) ($plan['camera']['start']['focal_mm'] ?? 35);
        $starts = [];
        $inZone = (float) ($s['tolerances']['camera']['zone_margin_m'] ?? 0.0);
        $truest = (bool) ($s['relaxed'] ?? false);

        foreach ($looks as $look) {
            foreach ($azimuths as $azimuth) {
                $s['tried']++;
                $position = Moto3DCoordinates::cameraPositionFromAzimuth($look['point'], (float) $azimuth, $source['elevation_deg'], $source['distance_m']);

                if (isset($look['target']) && ! self::inFrame($position, $look['point'], $look['target'], $focal)) {
                    continue;
                }

                $margin = min(array_column(Moto3DCameraCheck::margins($position, $s['zone']), 'margin_m') ?: [0.0]);
                $inside = $margin >= $inZone;
                $readability = $truest ? self::cameraReadability($s, $layout, $position, $look['point'], $focal) : 0.0;
                if ($truest && count($plan['camera']['functions']) === 1 && $plan['camera']['functions'][0]['kind'] === 'pan') {
                    // A pan can aim at later work, but cannot move around an intervening motorcycle.
                    // Keep clear sight lines in the start shortlist before spending the deep-check budget.
                    $readability += self::panWorkSight($s, $layout, $vehicle, $position);
                }
                $starts[] = ['look' => $look, 'azimuth' => (float) $azimuth, 'position' => $position, 'rank' => $s['policy'] === Moto3DRenderPolicy::READABLE ? [(int) $inside, $readability, round($margin, 4), -$look['offset']] : ($truest ? [$readability, (int) $inside, round($margin, 4), -$look['offset']] : [round($margin, 4), -$look['offset']])];
            }
        }

        usort($starts, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        foreach (array_slice($starts, 0, (int) $s['budget']['keep']) as ['look' => $look, 'azimuth' => $azimuth, 'position' => $position]) {
            foreach (self::functionOptions($s, $source, $position, $look, (float) $azimuth, $layout) as $functions) {
                if (self::spent($s)) {
                    break 2;
                }

                $s['tried']++;
                $count++;
                $candidate = $plan;
                $candidate['camera']['start']['position'] = self::round6($position);
                $candidate['camera']['start']['look_at'] = self::round6($look['point']);

                foreach ($functions as $index => $params) {
                    $candidate['camera']['functions'][$index]['params'] = $params;
                }

                $aim = self::vehiclePanKeys($s, $layout);
                $aimTrack = null;
                if ($aim !== []) {
                    $origin = self::vec(reset($aim));
                    $keys = [];
                    foreach ($aim as $time => $at) {
                        $keys[] = ['t_ms' => (int) $time, 'value' => self::round6(self::add($look['point'], self::sub(self::vec($at), $origin)))];
                    }
                    $aimTrack = ['target' => 'camera', 'property' => 'look_at', 'interpolation' => 'linear', 'keys' => $keys];
                    $candidate['tracks'][] = $aimTrack;
                }
                if ($aimTrack === null && ($s['relaxed'] ?? false)) {
                    $aimTrack = self::liftPanTrack($s,$layout,$look['point']);
                    $aimTrack ??= self::walkPanTrack($s, $functions);
                    $aimTrack ??= self::seatedWorkAimTrack($s, $layout, $look['point']);
                    if ($aimTrack !== null) $candidate['tracks'][] = $aimTrack;
                }

                $margin = self::cameraMargin($s, $candidate);
                $transfer = self::workCameraTransfer($s, $layout, $vehicle, $position);
                if ($transfer !== null) {
                    $candidate['tracks'][] = $transfer;
                    $margin = self::cameraMargin($s, $candidate);
                }
                $row = ['ok' => $margin['margin'] >= $inZone, 'margin' => round($margin['margin'], 4), 'worst' => $margin['worst'], 'position' => self::round6($position), 'look_at' => self::round6($look['point']), 'look' => $look['basis'], 'look_offset_m' => $look['offset'], 'azimuth_world' => (float) $azimuth, 'functions' => $functions, 'score' => $margin['margin'] - $look['offset'] * 0.1];
                if ($truest) {
                    $samples = [];
                    $row['readability'] = self::cameraActionReadability($s, $layout, $candidate, $vehicle, $samples);
                    $row['readability_samples'] = $samples;
                    // Once a camera has clearance, extra empty space is not a cinematography benefit.
                    // It used to select the shortest push/slide (often only 8–15 cm) on a tie.
                    $row['motion_intent'] = self::cameraMotionIntent($s, $candidate);
                    $row['score'] = 5 * $row['readability'] + $row['motion_intent']
                        + min(0.0, $margin['margin']) - $look['offset'] * 0.1;
                    if ($source['azimuth_deg'] !== null) {
                        $row['reference_azimuth_deg'] = Moto3DCoordinates::normalizeDeg($azimuth - $vehicle['heading']);
                        $delta = abs($row['reference_azimuth_deg'] - $source['azimuth_deg']);
                        $row['score'] -= min($delta, 360 - $delta) * 0.01;
                    }
                }
                $row['aim_track'] = $aimTrack;
                $row['position_track'] = $transfer;
                $poseKey = json_encode([$row['position'], $row['look_at']]);
                $options = array_values(array_filter($options, static fn (array $other): bool => json_encode([$other['position'], $other['look_at']]) !== $poseKey || $other['score'] > $row['score']));
                if (! array_filter($options, static fn (array $other): bool => json_encode([$other['position'], $other['look_at']]) === $poseKey)) $options[] = $row;
                usort($options, static fn (array $a, array $b): int => self::cameraCandidateRank($s, $b) <=> self::cameraCandidateRank($s, $a));
                $options = array_slice($options, 0, (int) $s['budget']['keep']);

                if ($best === null || self::cameraCandidateRank($s, $row) > self::cameraCandidateRank($s, $best)) {
                    $best = $row;
                }
            }
        }

        $farthest = $looks === [] ? 0.0 : (float) max(array_column($looks, 'offset'));
        $rings = array_values(array_filter(self::LOOK_RINGS, static fn (float $ring): bool => $ring > 0));
        $cover = $rings === [] ? 0.0 : $farthest * (sin(M_PI / 8) + 0.5 * min($rings) / max($rings));
        $margins = array_map(static fn (array $start): float => (float) min(array_column(Moto3DCameraCheck::margins($start['position'], $s['zone']), 'margin_m') ?: [0.0]), $starts);

        $result = ['best' => $best, 'options' => $options, 'tried' => $count, 'looks' => count($looks), 'in_frame' => count($starts), 'source' => $source, 'start_margin' => $margins === [] ? null : round(max($margins), 4), 'look_cover_m' => round($cover, 4)];
        $adjustments = Moto3DRenderPolicy::document()['modes'][$s['policy']]['camera_azimuth_search_deg'] ?? [];
        if ($alternateAzimuths === null && $adjustments !== [] && $source['azimuth_deg'] !== null
            && count($plan['camera']['functions']) === 1 && $plan['camera']['functions'][0]['kind'] === 'pan'
            && count($best['readability_samples'] ?? []) > 1
            && (($best['readability'] ?? 0) < 1 || array_filter($best['readability_samples'] ?? [], static fn ($sample) => ($sample['face_facing'] ?? null) === false))
            && ! self::spent($s)) {
            $angles = array_map(static fn ($offset) => Moto3DCoordinates::normalizeDeg($source['azimuth_deg'] + $vehicle['heading'] + $offset), $adjustments);
            $alternative = self::camera($s, $vehicle, $layout, $angles);
            if (($alternative['best']['readability'] ?? -INF) > ($best['readability'] ?? -INF)) return $alternative;
        }
        return $result;
    }

    /** Real camera access precedes aesthetics in readable references; legacy relaxed ranking is unchanged. */
    private static function cameraCandidateRank(array $s, array $camera): array
    {
        return ($s['relaxed'] ?? false) && ($s['policy'] ?? null) !== Moto3DRenderPolicy::READABLE
            ? [$camera['score']]
            : [(int) $camera['ok'], $camera['score']];
    }

    /**
     * The results of a layout the camera must see past the people: for every stance binding whose behavior leaves a
     * result checked on the render (check state+render), one subject per template, with the window it is read in
     * (from the stage edge the template names to the end of the binding, by Moto3DBehaviorCatalog::allocate()) and the
     * points it is read on as the camera check samples them: a 3 × 3 × 3 grid of the box of a set object or a built part
     * it names, else the wrist keys of the probe (the hands are at the work), else the work point at chest height.
     *
     * @param  array<string, array<string, mixed>>  $points  layout() points
     * @return list<array{binding_id: string, actor: string, ref: ?string, points: list<list<float>>, from: float, to: float}>
     */
    private static function subjects(array $s, array $points, ?array $vehicle = null): array
    {
        $out = [];

        foreach ($points as $id => $work) {
            $binding = $work['row']['binding'];
            $behavior = $work['row']['behavior'];
            $results = Moto3DBehaviorCatalog::results($behavior, ['objects' => (array) $binding['objects'], 'parameters' => Moto3DBehaviorCatalog::parameters($behavior, (array) $binding['parameters'])]);
            $rendered = array_values(array_filter($results, static fn (array $template): bool => ($template['check'] ?? null) === 'state+render'));

            if ($rendered === []) {
                continue;
            }

            $start = (int) $binding['start_ms'];
            $end = (int) $binding['end_ms'];
            $segments = array_column(Moto3DBehaviorCatalog::allocate($behavior, $start, $end, Moto3DBehaviorCatalog::readStage($results, $behavior), 6 * 1000 / Moto3DShotDraft::FPS)['segments'], null, 'stage');
            $wrists = array_values((array) $work['wrists']);
            $count = count($wrists);
            $hands = $count === 0 ? [[(float) $work['point'][0], self::CHEST_M, (float) $work['point'][2]]] : $wrists;

            foreach ($rendered as $template) {
                [$stage, $edge] = array_pad(explode('.', (string) ($template['from'] ?? ''), 2), 2, 'end');
                $from = (int) ($segments[$stage][$edge === 'start' ? 'start_ms' : 'end_ms'] ?? $start);
                $ref = Moto3DBehaviorCatalog::expand((string) ($template['subject'] ?? ''), ['actor' => (string) $binding['actor'], 'objects' => (array) $binding['objects']]);
                $box = self::subjectBox($s, $ref, $vehicle);
                $out[] = ['binding_id' => (string) $id, 'actor' => (string) $binding['actor'], 'ref' => $ref, 'points' => $box === null ? $hands : self::boxPoints($box), 'from' => (float) min($from, $end), 'to' => (float) $end];
            }
        }

        return $out;
    }

    /**
     * @param  ?array<string, mixed>  $vehicle  the placement of the vehicle (a part's box is in its frame)
     * @return ?array{centre: list<float>, half: list<float>, heading: float, y: list<float>} the world box of a set object (object:<id>) or of a built part (part:<id>, at its rest place on the vehicle); null for anything else
     */
    private static function subjectBox(array $s, ?string $ref, ?array $vehicle): ?array
    {
        if ($ref === null) {
            return null;
        }

        foreach ((array) $s['zone']['components'] as $solid) {
            if ($solid['ref'] === $ref) {
                $box = self::solidBox($solid);

                return ['centre' => self::vec($box['centre']), 'half' => [(float) $box['half'][0], (float) $box['half'][1]], 'heading' => (float) $box['heading'], 'y' => [(float) $box['y'][0], (float) $box['y'][1]]];
            }
        }

        $part = str_starts_with($ref, 'part:') ? ($s['parts'][substr($ref, 5)] ?? null) : null;

        if ($vehicle === null || ! is_array($part['box'] ?? null) || ! ($part['built'] ?? false)) {
            return null;
        }

        $centre = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading(self::vec($part['box']['center']), (float) $vehicle['heading']));
        $size = self::vec($part['box']['size']);

        return ['centre' => [$centre[0], 0.0, $centre[2]], 'half' => [$size[0] / 2, $size[2] / 2], 'heading' => (float) $vehicle['heading'], 'y' => [$centre[1] - $size[1] / 2, $centre[1] + $size[1] / 2]];
    }

    /**
     * @param  array{centre: list<float>, half: list<float>, heading: float, y: list<float>}  $box
     * @return list<list<float>> the 3 × 3 × 3 grid of a box (its corners, edge middles, face middles and centre)
     */
    private static function boxPoints(array $box): array
    {
        $out = [];

        foreach ([-1.0, 0.0, 1.0] as $x) {
            foreach ([0.0, 0.5, 1.0] as $y) {
                foreach ([-1.0, 0.0, 1.0] as $z) {
                    $local = Moto3DCoordinates::rotateByHeading([$x * $box['half'][0], 0.0, $z * $box['half'][1]], $box['heading']);
                    $out[] = [$box['centre'][0] + $local[0], $box['y'][0] + $y * ($box['y'][1] - $box['y'][0]), $box['centre'][2] + $local[2]];
                }
            }
        }

        return $out;
    }

    /**
     * The camera of a candidate as the sight lines read it.
     *
     * @param  ?array<string, mixed>  $best  camera() best
     * @return list<array{t: float, position: list<float>}> its position on every SIGHT_FRAME_STEP-th exported frame (what only the runtime places left out); empty without a camera
     */
    private static function sightOf(array $s, array $vehicle, ?array $best): array
    {
        if ($best === null) {
            return [];
        }

        $plan = self::withVehicle($s['plan'], $vehicle);
        $plan['camera']['start']['position'] = $best['position'];
        $plan['camera']['start']['look_at'] = $best['look_at'];

        foreach ((array) $best['functions'] as $index => $params) {
            $plan['camera']['functions'][$index]['params'] = $params;
        }

        $out = [];

        foreach (Moto3DCameraCheck::path($plan) as $frame) {
            if ($frame['frame'] % self::SIGHT_FRAME_STEP === 0 && is_array($frame['position'])) {
                $out[] = ['t' => (float) $frame['t_ms'], 'position' => self::vec($frame['position'])];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{t: float, position: list<float>}>  $sight
     * @param  array{points: list<list<float>>, from: float, to: float}  $subject  subjects()
     * @param  callable(float): list<list<float>>  $places  where the bodies stand at a time
     * @param  float  $most  the share of a subject's points a body may hide on a frame that still reads it (tolerances camera.max_occluded_frac)
     * @return float the share of the camera samples of the result's window (inside [$from, $to]; the sample nearest its middle when none falls in it) on which the bodies standing where $places says hide more than $most of the subject's points: a point is hidden when its sight line from the camera crosses a vertical axis of the rig's height, SIGHT_RADIUS_M around it, the last SIGHT_NEAR_M of the line (the hands at the work) left out; 0 when nothing is read
     */
    private static function hiddenShare(array $sight, array $subject, callable $places, float $from, float $to, float $most): float
    {
        $lo = max($subject['from'], $from);
        $hi = min($subject['to'], $to);

        if ($sight === [] || $hi < $lo) {
            return 0.0;
        }

        $samples = array_values(array_filter($sight, static fn (array $row): bool => $row['t'] >= $lo - 1e-6 && $row['t'] <= $hi + 1e-6));

        if ($samples === []) {
            $middle = ($lo + $hi) / 2;
            usort($sight, static fn (array $a, array $b): int => [abs($a['t'] - $middle), $a['t']] <=> [abs($b['t'] - $middle), $b['t']]);
            $samples = [$sight[0]];
        }

        $hit = 0;

        foreach ($samples as $row) {
            $bodies = array_map(static fn (array $at): array => [[(float) $at[0], 0.1 * Moto3DBehaviorCompiler::HEIGHT_M, (float) $at[2]], [(float) $at[0], 0.92 * Moto3DBehaviorCompiler::HEIGHT_M, (float) $at[2]]], $places($row['t']));
            $hidden = 0;

            foreach ($subject['points'] as $point) {
                $length = self::distance($point, $row['position']);

                if ($length <= self::SIGHT_NEAR_M) {
                    continue;
                }

                $end = self::add($row['position'], self::scale(self::sub($point, $row['position']), ($length - self::SIGHT_NEAR_M) / $length));

                foreach ($bodies as [$low, $high]) {
                    if (self::segmentGap($row['position'], $end, $low, $high) < self::SIGHT_RADIUS_M) {
                        $hidden++;

                        break;
                    }
                }
            }

            if ($subject['points'] !== [] && $hidden / count($subject['points']) > $most) {
                $hit++;
            }
        }

        return $hit / count($samples);
    }

    /** @return float tolerances camera.max_occluded_frac: the share of a required subject a frame may hide */
    private static function mostHidden(array $s): float
    {
        return (float) ($s['tolerances']['camera']['max_occluded_frac'] ?? 0.25);
    }

    /**
     * @param  array<string, mixed>  $binding  the stance binding of the person
     * @param  list<float>  $position  a stance of it
     * @return float how many results (in shares of their read windows) the body of the person standing there hides from the camera of $s['sight'] while they stand there (from the start of the binding to the start of their next one): 0 without a sight
     */
    private static function stanceBlocks(array $s, array $binding, array $position): float
    {
        $sight = (array) ($s['sight'] ?? []);

        if ($sight === []) {
            return 0.0;
        }

        $from = (float) $binding['start_ms'];
        $to = INF;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $binding['actor'] && (float) $row['binding']['start_ms'] > $from) {
                $to = min($to, (float) $row['binding']['start_ms']);
            }
        }

        $total = 0.0;

        foreach ((array) ($s['subjects'] ?? []) as $subject) {
            $total += self::hiddenShare($sight, $subject, static fn (float $t): array => [$position], $from, $to, self::mostHidden($s));
        }

        return round($total, 6);
    }

    /**
     * @param  array<string, mixed>  $binding  the stance binding of the person
     * @param  list<float>  $position  a stance of it
     * @return float the share of the camera samples while the person stands there (from the start of the binding to the start of their next one) on which a person whose face the source wants visible (shot people face_visibility visible) turns it more than Moto3DCameraCheck::FACE_MAX_DEG away from the camera; 0 for anyone else or without a camera
     */
    private static function faceAway(array $s, array $binding, array $position, float $heading): float
    {
        $sight = (array) (($s['sight'] ?? []) !== [] ? $s['sight'] : ($s['face_sight'] ?? []));
        $wanted = array_filter((array) ($s['shot']['people'] ?? []), static fn (mixed $person): bool => is_array($person) && ($person['character'] ?? null) === $binding['actor'] && ($person['face_visibility'] ?? null) === 'visible');

        if ($sight === [] || $wanted === []) {
            return 0.0;
        }

        $from = (float) $binding['start_ms'];
        $to = INF;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $binding['actor'] && (float) $row['binding']['start_ms'] > $from) {
                $to = min($to, (float) $row['binding']['start_ms']);
            }
        }

        $forward = Moto3DCoordinates::rotateByHeading([0.0, 0.0, 1.0], $heading);
        $samples = array_values(array_filter($sight, static fn (array $row): bool => $row['t'] >= $from - 1e-6 && $row['t'] <= $to + 1e-6));
        $samples = $samples === [] ? $sight : $samples;
        $away = 0;

        foreach ($samples as $row) {
            $toward = [$row['position'][0] - $position[0], 0.0, $row['position'][2] - $position[2]];
            $span = hypot($toward[0], $toward[2]);
            $angle = $span < 1e-9 ? 0.0 : rad2deg(acos(max(-1.0, min(1.0, ($forward[0] * $toward[0] + $forward[2] * $toward[2]) / $span))));
            $away += $angle > Moto3DCameraCheck::FACE_MAX_DEG ? 1 : 0;
        }

        return round($away / count($samples), 6);
    }

    /**
     * The options of a layout scored against the sight lines of a camera: each loses SIGHT_PENALTY for each result of
     * the layout (subjects()) in the share of its read window a body of the option (every person where their start
     * and stances put them at that time) hides it, carries that sum as blocked; best first again (the order of equal
     * scores kept). Unchanged without a camera.
     *
     * @param  array<string, mixed>  $layout  layout()
     * @param  list<array{t: float, position: list<float>}>  $sight  sightOf()
     * @return array<string, mixed>
     */
    private static function sighted(array $s, array $layout, array $sight, array $vehicle): array
    {
        $subjects = self::subjects($s, (array) $layout['points'], $vehicle);

        if ($sight === [] || $subjects === [] || $layout['options'] === []) {
            return $layout;
        }

        foreach ($layout['options'] as $k => $option) {
            $timelines = [];

            foreach ($s['people'] as $person) {
                $line = isset($option['starts'][$person]) ? [[0.0, self::vec($option['starts'][$person]['position'])]] : [];

                foreach ($s['rows'] as $row) {
                    if ($row['binding']['actor'] === $person && isset($option['stances'][$row['binding']['binding_id']])) {
                        $line[] = [(float) $row['binding']['start_ms'], self::vec($option['stances'][$row['binding']['binding_id']]['position'])];
                    }
                }

                usort($line, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $timelines[$person] = $line;
            }

            $places = static function (float $t) use ($timelines): array {
                $out = [];

                foreach ($timelines as $line) {
                    $at = null;

                    foreach ($line as [$from, $position]) {
                        if ($from <= $t + 1e-6) {
                            $at = $position;
                        }
                    }

                    if ($at !== null) {
                        $out[] = $at;
                    }
                }

                return $out;
            };
            $blocked = 0.0;

            foreach ($subjects as $subject) {
                $blocked += self::hiddenShare($sight, $subject, $places, 0.0, INF, self::mostHidden($s));
            }

            $layout['options'][$k]['blocked'] = round($blocked, 6);
            $layout['options'][$k]['score'] = round((float) $option['score'] - self::SIGHT_PENALTY * $blocked, 6);
        }

        usort($layout['options'], static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $layout['score'] = $layout['options'][0]['score'];

        return $layout;
    }

    /** @return float the shortest distance between the segments [$p0, $p1] and [$q0, $q1] */
    private static function segmentGap(array $p0, array $p1, array $q0, array $q1): float
    {
        $u = self::sub($p1, $p0);
        $v = self::sub($q1, $q0);
        $w = self::sub($p0, $q0);
        $dot = static fn (array $a, array $b): float => $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
        $a = $dot($u, $u);
        $b = $dot($u, $v);
        $c = $dot($v, $v);
        $d = $dot($u, $w);
        $e = $dot($v, $w);
        $clamp = static fn (float $x): float => max(0.0, min(1.0, $x));

        if ($a < 1e-12 && $c < 1e-12) {
            [$sN, $tN] = [0.0, 0.0];
        } elseif ($a < 1e-12) {
            [$sN, $tN] = [0.0, $clamp($e / $c)];
        } elseif ($c < 1e-12) {
            [$sN, $tN] = [$clamp(-$d / $a), 0.0];
        } else {
            $den = $a * $c - $b * $b;
            $sN = $den < 1e-12 ? 0.0 : $clamp(($b * $e - $c * $d) / $den);
            $tN = ($b * $sN + $e) / $c;

            if ($tN < 0.0 || $tN > 1.0) {
                $tN = $clamp($tN);
                $sN = $clamp(($b * $tN - $d) / $a);
            }
        }

        return self::distance(self::add($p0, self::scale($u, $sN)), self::add($q0, self::scale($v, $tN)));
    }

    /** @return array{height_m: float, distance_m: float, azimuth_deg: ?float, elevation_deg: float, target: ?string, target_part: ?string, moves: array<string, array{move: ?string, value: ?float, unit: ?string}>} the approved camera numbers of the shot (else of the draft context) */
    private static function cameraSource(array $s): array
    {
        $camera = (array) ($s['shot']['camera'] ?? []);
        $context = (array) ($s['draft']['context']['camera'] ?? []);
        $number = static fn (string $key, float $fallback): float => Moto3DCoordinates::finite($camera[$key] ?? null) ? (float) $camera[$key] : (Moto3DCoordinates::finite($context[$key] ?? null) ? (float) $context[$key] : $fallback);
        $moves = [];

        foreach ((array) ($camera['path'] ?? []) as $segment) {
            if (is_array($segment) && is_string($segment['id'] ?? null)) {
                $moves[$segment['id']] = ['move' => is_string($segment['move'] ?? null) ? $segment['move'] : null, 'value' => Moto3DCoordinates::finite($camera['move_value'] ?? null) ? (float) $camera['move_value'] : null, 'unit' => is_string($camera['move_unit'] ?? null) ? $camera['move_unit'] : null,
                    'description' => (string) ($segment['description'] ?? ''),
                    'end_pose' => $segment === end($camera['path']) ? (string) ($camera['end_pose'] ?? '') : ''];
            }
        }

        $azimuth = $camera['azimuth_deg'] ?? ($context['azimuth_deg'] ?? null);

        return [
            'height_m' => $number('height_m', 1.4),
            'distance_m' => $number('distance_m', 3.0),
            'azimuth_deg' => Moto3DCoordinates::finite($azimuth) ? (float) $azimuth : null,
            'elevation_deg' => $number('elevation_deg', 0.0),
            'target' => is_string($camera['target'] ?? null) ? $camera['target'] : null,
            'target_part' => is_string($camera['target_part'] ?? null) ? $camera['target_part'] : null,
            'moves' => $moves,
        ];
    }

    /**
     * The look points tried, best first: the centre of the target and the middles of the sides of its horizontal box
     * (a part of the shot, the vehicle), else the first stance of the person the shot shows first, else the work point
     * of the first stance binding, else the centre of the vehicle; at the height the approved height, distance and
     * elevation give. A tracking function rides the centre of its target (no other look).
     *
     * @return list<array{point: list<float>, basis: string, offset: float, ref: string}>
     */
    private static function looks(array $s, array $vehicle, array $layout, array $source): array
    {
        $y = $source['height_m'] - $source['distance_m'] * sin(deg2rad($source['elevation_deg']));
        $tracking = array_filter((array) $s['plan']['camera']['functions'], static fn (array $function): bool => in_array($function['kind'] ?? null, ['tracking', 'follow'], true)) !== [];
        $box = null;
        $ref = 'vehicle';

        if ($source['target'] === 'part' && $source['target_part'] !== null && isset($s['parts'][$source['target_part']]['box'])) {
            $box = $s['parts'][$source['target_part']]['box'];
            $ref = 'part:'.$source['target_part'];
        } elseif (in_array($source['target'], ['motorcycle', 'vehicle'], true) || $source['target'] === null && $layout['points'] === []) {
            $box = self::restBox($s);
        }

        if ($tracking) {
            return self::trackLooks($s, $vehicle, $source, $ref, $box);
        }

        $targets = [];
        $objects = $box === null && in_array($source['target'], array_keys(self::OBJECT_TARGETS), true) ? self::targetObjects($s, (string) $source['target']) : [];

        if ($box !== null) {
            $pan = self::vehiclePanKeys($s, $layout);
            $origin = $pan === [] ? $vehicle['position'] : self::vec(reset($pan));
            $targets[] = [self::add($origin, Moto3DCoordinates::rotateByHeading($box['center'], $vehicle['heading'])), $ref];
        } elseif ($objects !== []) {
            $targets = $objects;
        } else {
            $option = $layout['options'][0] ?? null;

            if ($source['target'] === 'person' && $option !== null) {
                $group = [];
                foreach ($s['people'] as $person) {
                    if (isset($option['starts'][$person])) {
                        $at = $option['starts'][$person]['position'];
                        $group[] = [$at[0], self::CHEST_M, $at[2]];
                        if (! $s['relaxed']) break;
                    }
                }
                if ($group !== []) {
                    $centre = array_map(static fn (int $axis): float => array_sum(array_column($group, $axis)) / count($group), [0, 1, 2]);
                    $targets[] = [$centre, count($group) === 1 ? 'character:'.$s['people'][0] : 'people'];
                }
            }

            foreach ($layout['points'] as $id => $work) {
                $targets[] = [$work['point'], "work:{$id}"];
            }

            if ($targets === []) {
                $targets[] = [self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading(self::restBox($s)['center'], $vehicle['heading'])), 'vehicle'];
            }

            $targets = array_slice($targets, 0, 1);
        }

        $reach = $source['distance_m'] * self::frameTangents((float) ($s['plan']['camera']['start']['focal_mm'] ?? 35))[0];
        $out = [];

        foreach ($targets as [$target, $basis]) {
            foreach (self::LOOK_RINGS as $ring) {
                foreach ($ring === 0.0 ? [0] : range(0, 315, 45) as $angle) {
                    $direction = Moto3DCoordinates::azimuthToDirection((float) $angle);
                    $offset = $ring * $reach;
                    $out[] = ['point' => [$target[0] + $direction[0] * $offset, $y, $target[2] + $direction[2] * $offset], 'basis' => $basis, 'offset' => round($offset, 4), 'ref' => $basis, 'target' => $target];
                }
            }
        }

        return $out;
    }

    /** Rank the *open* camera choices for readable work and all people, before room margin. No source number moves. */
    private static function cameraReadability(array $s, array $layout, array $camera, array $look, float $focal): float
    {
        $starts = $layout['options'][0]['starts'] ?? [];
        if ($starts === []) return 0.0;
        $score = 0.0;
        foreach ($starts as $actor => $start) {
            $root = $start['position'];
            $seat = $s['work_postures'][$actor]['seat_height_m'] ?? null;
            $height = (float) ($s['bodies'][$actor]['height_m'] ?? Moto3DBehaviorCompiler::HEIGHT_M);
            foreach ($seat === null ? [0.60 * $height, 0.93 * $height] : [$seat + 0.20 * $height, $seat + 0.47 * $height] as $y) {
                $score += self::inFrame($camera, $look, [$root[0], $root[1] + $y, $root[2]], $focal) ? 1.0 : -2.0;
            }
            if (in_array(self::cameraSource($s)['target'], ['person', 'drawing', 'screen'], true)
                && collect((array) ($s['shot']['people'] ?? []))->contains(static fn ($person) => ($person['character'] ?? null) === $actor && ($person['face_visibility'] ?? null) === 'visible')) {
                $forward = Moto3DCoordinates::azimuthToDirection((float) ($start['heading'] ?? 0.0));
                $towardCamera = self::unit([$camera[0] - $root[0], 0.0, $camera[2] - $root[2]]);
                $dot = $forward[0] * $towardCamera[0] + $forward[2] * $towardCamera[2];
                $score += 3.0 * $dot;
            }
        }
        foreach ($layout['points'] as $work) {
            $point = self::workViewPoint($work);
            $score += self::inFrame($camera, $look, $point, $focal) ? 2.0 : -2.0;
            $length = self::distance($camera, $point);
            if ($length < self::SIGHT_NEAR_M) continue;
            $end = self::add($camera, self::scale(self::sub($point, $camera), ($length - self::SIGHT_NEAR_M) / $length));
            foreach ($starts as $actor => $start) {
                $p = $start['position'];
                $seat = $s['work_postures'][$actor]['seat_height_m'] ?? null;
                $low = [$p[0], $p[1] + ($seat ?? 0.15), $p[2]];
                $high = [$p[0], $p[1] + ($seat === null ? 1.65 : $seat + 0.8), $p[2]];
                if (self::segmentGap($camera, $end, $low, $high) < 0.22) { $score -= 4.0; break; }
            }
        }
        // Two people can both pass point-in-frame checks while one masks the other.
        // Prefer a usable two-shot before compiling a side-on stack of bodies.
        if (in_array(self::cameraSource($s)['target'], ['person','screen'], true) && count($starts) > 1) {
            $forward = self::unit(self::sub($look, $camera));
            $right = self::unit([-$forward[2], 0.0, $forward[0]]);
            $projected = [];
            foreach ($starts as $start) {
                $relative = self::sub(self::add($start['position'], [0,1.2,0]), $camera);
                $depth = array_sum(array_map(static fn ($a,$b) => $a*$b, $relative, $forward));
                if ($depth <= 0.1) continue;
                $projected[] = ['x'=>array_sum(array_map(static fn ($a,$b) => $a*$b, $relative, $right))/$depth, 'radius'=>0.22/$depth];
            }
            foreach ($projected as $i => $a) foreach (array_slice($projected, $i+1) as $b) {
                $overlap = max(0.0, 1.0 - abs($a['x']-$b['x']) / max(1e-6, $a['radius']+$b['radius']));
                $score -= 6.0 * $overlap;
            }
        }
        return round($score, 4);
    }

    /** Score a camera at each operation, rather than rewarding only a readable opening frame. */
    private static function panWorkSight(array $s, array $layout, array $vehicle, array $camera): float
    {
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
        $score = 0.0;
        foreach ($s['rows'] as $row) {
            if ($row['behavior']['id'] === 'walk_to') continue;
            $work = $layout['points'][$row['binding']['binding_id']] ?? null;
            if ($work === null) continue;
            $point = self::workViewPoint($work);
            $blocked = false;
            foreach ($boxes as $box) {
                if (in_array('part:'.$box['id'], (array) $row['binding']['objects'], true)) continue;
                if (self::sightHitsBox($camera, $point, $box)) $blocked = true;
            }
            $score += $blocked ? -10.0 : 10.0;
        }
        return $score;
    }

    /** Score a camera at each operation, rather than rewarding only a readable opening frame. */
    private static function cameraActionReadability(array $s, array $layout, array $plan, array $vehicle, array &$samples): float
    {
        $frames = Moto3DCameraCheck::path($plan);
        if ($frames === []) return 0.0;
        $score = 0.0;
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
        $count = 0;
        foreach ($s['rows'] as $row) {
            if ($row['behavior']['id'] === 'walk_to') continue;
            $id = $row['binding']['binding_id'];
            $work = $layout['points'][$id] ?? null;
            if ($work === null) continue;
            $time = (float) $row['binding']['start_ms'] + 0.8 * ($row['binding']['end_ms'] - $row['binding']['start_ms']);
            $frame = $frames[min(count($frames) - 1, (int) round($time / 1000 * (float) $plan['output']['fps']))];
            if (! is_array($frame['position']) || ! is_array($frame['look_at'])) continue;
            $point = self::workViewPoint($work);
            if ($row['behavior']['id'] === 'lift_transfer') {
                $destination = $row['binding']['objects']['to'] ?? null;
                foreach ($s['plan']['environment']['instance']['components'] as $component) {
                    if ($destination === 'object:'.$component['id']) $point = [$component['position'][0],$component['position'][1]+$component['size'][1]+0.3,$component['position'][2]];
                }
            }
            $count++;
            if (! self::inFrame($frame['position'], $frame['look_at'], $point, $frame['focal_mm'])) {
                $score -= 6;
                $samples[] = ['binding_id'=>$id, 'point'=>$point, 'in_frame'=>false, 't_ms'=>$frame['t_ms']];
                continue;
            }
            $blocked = false;
            $by = [];
            foreach ($layout['options'][0]['starts'] ?? [] as $actor => $start) {
                $posture = $s['work_postures'][$actor] ?? null;
                $stance = $actor === $row['binding']['actor'] ? ($layout['options'][0]['stances'][$id] ?? null) : null;
                $p = $posture['position'] ?? $stance['position'] ?? $start['position'];
                $height = (float) ($s['bodies'][$actor]['height_m'] ?? Moto3DBehaviorCompiler::HEIGHT_M);
                $low = [$p[0], $p[1] + ($posture['seat_height_m'] ?? 0.15), $p[2]];
                $high = [$p[0], $posture === null ? $p[1]+0.94*$height : $low[1]+0.46*$height, $p[2]];
                if (self::segmentGap($frame['position'], $point, $low, $high) < 0.23) { $blocked = true; $by[] = 'character:'.$actor; }
            }
            foreach ($boxes as $box) {
                if (in_array('part:'.$box['id'], (array) $row['binding']['objects'], true)) continue;
                if (self::sightHitsBox($frame['position'], $point, $box)) { $blocked = true; $by[] = 'part:'.$box['id']; }
            }
            $score += $blocked ? -6.0 : 6.0;
            $faceFacing = null;
            $actor = $row['binding']['actor'];
            $actorStance = $layout['options'][0]['stances'][$id] ?? null;
            if ($actorStance !== null && collect((array) ($s['shot']['people'] ?? []))->contains(static fn ($person) => ($person['character'] ?? null)===$actor && ($person['face_visibility'] ?? null)==='visible')) {
                $facing = Moto3DCoordinates::azimuthToDirection((float) $actorStance['heading']);
                $towardCamera = self::unit(self::sub($frame['position'], $actorStance['position']));
                $dot = $facing[0]*$towardCamera[0]+$facing[2]*$towardCamera[2];
                $faceFacing = $dot >= 0;
                $score += $dot >= 0 ? 2.0 : -2.0;
            }
            $samples[] = ['binding_id'=>$id, 'point'=>$point, 'in_frame'=>true, 'blocked'=>$blocked, 'by'=>$by, 'face_facing'=>$faceFacing, 't_ms'=>$frame['t_ms']];
        }
        return $count > 0 ? $score / $count : self::cameraReadability($s, $layout, $plan['camera']['start']['position'], $plan['camera']['start']['look_at'], $plan['camera']['start']['focal_mm']);
    }

    /** Layout work points are on the floor for stance solving; camera aims use the actual probed wrists. */
    private static function workViewPoint(array $work): array
    {
        $wrists = (array) ($work['wrists'] ?? []);
        if ($wrists === []) return $work['point'];
        return array_map(static fn (int $axis): float => array_sum(array_column($wrists, $axis)) / count($wrists), [0,1,2]);
    }

    /** A three-dimensional ray/box screen, only for ranking; rendered pixels remain the visibility evidence. */
    private static function sightHitsBox(array $from, array $to, array $box): bool
    {
        $origin = [$box['centre'][0], 0.0, $box['centre'][2]];
        $a = Moto3DCoordinates::rotateByHeading(self::sub($from, $origin), -$box['heading']);
        $b = Moto3DCoordinates::rotateByHeading(self::sub($to, $origin), -$box['heading']);
        $near = 0.0;
        $far = 0.98; // Do not call the endpoint's own surface an occluder.
        foreach ([[0, -$box['half'][0], $box['half'][0]], [1, $box['y'][0], $box['y'][1]], [2, -$box['half'][1], $box['half'][1]]] as [$axis, $low, $high]) {
            $delta = $b[$axis] - $a[$axis];
            if (abs($delta) < 1e-9) {
                if ($a[$axis] < $low || $a[$axis] > $high) return false;
                continue;
            }
            $t0 = ($low - $a[$axis]) / $delta;
            $t1 = ($high - $a[$axis]) / $delta;
            $near = max($near, min($t0, $t1));
            $far = min($far, max($t0, $t1));
            if ($near > $far) return false;
        }
        return true;
    }

    /** In readable-reference mode, follow a source walk to a second workstation instead of filming through the vehicle. */
    private static function workCameraTransfer(array &$s, array $layout, array $vehicle, array $opening): ?array
    {
        if ((Moto3DRenderPolicy::document()['modes'][$s['policy']]['follow_work_transition'] ?? false) !== true
            || count($s['plan']['camera']['functions']) !== 1 || $s['plan']['camera']['functions'][0]['kind'] !== 'pan') return null;
        foreach ($s['rows'] as $index => $row) {
            if ($row['behavior']['id'] !== 'walk_to') continue;
            $next = $s['rows'][$index + 1] ?? null;
            if ($next === null || $next['binding']['actor'] !== $row['binding']['actor']) continue;
            $work = $layout['points'][$next['binding']['binding_id']] ?? null;
            $stance = $layout['options'][0]['stances'][$next['binding']['binding_id']] ?? null;
            if ($work === null || $stance === null) continue;
            $point = self::workViewPoint($work);
            $cacheKey = json_encode([$opening,$point,$stance['position'],$vehicle]);
            if (array_key_exists($cacheKey, $s['camera_transfers'] ?? [])) return $s['camera_transfers'][$cacheKey];
            $s['camera_transfers'][$cacheKey] = null;
            $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
            $options = [];
            foreach (range(0,345,15) as $angle) {
                $direction = Moto3DCoordinates::azimuthToDirection((float) $angle);
                $end = self::add($point, self::scale($direction,1.4));
                $end[1] = max($opening[1], $point[1]+0.45);
                $root = $stance['position'];
                $low = [$root[0],$root[1]+0.15,$root[2]];
                $high = [$root[0],$root[1]+1.65,$root[2]];
                if (self::segmentGap($end,$point,$low,$high) < 0.27) continue;
                $blocked = false;
                foreach ($boxes as $box) {
                    if (in_array('part:'.$box['id'], (array) $next['binding']['objects'], true)) continue;
                    if (self::sightHitsBox($end,$point,$box)) $blocked = true;
                }
                if ($blocked) continue;
                $floor = [$end[0],0.0,$end[2]];
                if (! self::lineClear($s,$boxes,$floor,$floor,null)) continue;
                $margin = min(array_column(Moto3DCameraCheck::margins($end,$s['zone']),'margin_m') ?: [0.0]);
                $facing = Moto3DCoordinates::azimuthToDirection((float) $stance['heading']);
                $view = self::unit(self::sub($end,$root));
                $front = $facing[0]*$view[0]+$facing[2]*$view[2];
                $options[] = ['end'=>$end,'rank'=>[(int) ($front >= 0),(int) ($margin >= 0),max(0.0,round($front,2)),-self::distance($opening,$end)]];
            }
            usort($options,static fn ($a,$b) => $b['rank'] <=> $a['rank']);
            foreach (array_slice($options,0,6) as $option) {
                $end = $option['end'];
                $route = self::route($s,$boxes,[$opening[0],0.0,$opening[2]],[$end[0],0.0,$end[2]],null);
                if ($route === null) continue;
                $lengths = [0.0];
                for ($n=1;$n<count($route);$n++) $lengths[] = end($lengths)+self::distance($route[$n-1],$route[$n]);
                $length = (float) end($lengths);
                $t0 = (int) $row['binding']['start_ms'];
                $t1 = (int) $row['binding']['end_ms'];
                $keys = [['t_ms'=>0,'value'=>self::round6($opening)]];
                if ($t0 > 0) $keys[] = ['t_ms'=>$t0,'value'=>self::round6($opening)];
                for ($n=1;$n<count($route);$n++) {
                    $share = $lengths[$n]/max(1e-9,$length);
                    $at = [$route[$n][0],$opening[1]+($end[1]-$opening[1])*$share,$route[$n][2]];
                    $keys[] = ['t_ms'=>$t0+(int) round(($t1-$t0)*$share),'value'=>self::round6($at)];
                }
                // Continue a small pull after arriving; the pan's orientation also remains continuous.
                $pull = self::unit(self::sub($end,$point));
                $tail = self::add($end,self::scale($pull,0.04));
                if (self::lineClear($s,$boxes,[$end[0],0.0,$end[2]],[$tail[0],0.0,$tail[2]],null)) {
                    $keys[] = ['t_ms'=>(int) $s['plan']['output']['duration_ms'],'value'=>self::round6($tail)];
                }
                return $s['camera_transfers'][$cacheKey] = ['target'=>'camera','property'=>'position','interpolation'=>'linear','keys'=>$keys];
            }
            return null;
        }
        return null;
    }

    /** Open on the source frame, then keep a table operation readable instead of aiming above it. */
    private static function seatedWorkAimTrack(array $s, array $layout, array $opening): ?array
    {
        $functions = (array) $s['plan']['camera']['functions'];
        if (count($functions) !== 1 || ! in_array($functions[0]['kind'], ['truck','macro_slide','dolly'], true)
            || ! in_array(self::cameraSource($s)['target'], ['person','drawing'], true)) return null;
        $keys = [['t_ms'=>0, 'value'=>self::round6($opening)]];
        foreach ($s['rows'] as $row) {
            $binding = $row['binding'];
            $drawing = self::cameraSource($s)['target'] === 'drawing' && $row['behavior']['id'] === 'draw_stroke';
            if (! $drawing && (! isset($s['work_postures'][$binding['actor']]) || ! in_array($row['behavior']['id'], ['draw_stroke','sew_stitch','slide_object','receive_object'], true))) continue;
            $work = $layout['points'][$binding['binding_id']] ?? null;
            if ($work === null) continue;
            $start = (int) $binding['start_ms'];
            $settle = $start + (int) min(750, round(($binding['end_ms'] - $start) * 0.5));
            $previous = end($keys);
            $anticipate = max((int) $previous['t_ms'], $start - 250);
            if ($anticipate > $previous['t_ms']) $keys[] = ['t_ms'=>$anticipate, 'value'=>$previous['value']];
            $keys[] = ['t_ms'=>$settle, 'value'=>self::round6(self::workViewPoint($work))];
        }
        if (count($keys) === 1) return null;
        $keys[] = ['t_ms'=>(int) $s['plan']['output']['duration_ms'], 'value'=>end($keys)['value']];
        return ['target'=>'camera', 'property'=>'look_at', 'interpolation'=>'smooth', 'keys'=>$keys];
    }

    /** Whether the projected whole body overlaps the full image, rather than just its safe area or a few points. */
    private static function bodyInFrame(array $camera, array $look, array $root, float $height, float $focal): bool
    {
        $forward = self::unit(self::sub($look, $camera));
        $right = self::unit([-$forward[2], 0.0, $forward[0]]);
        $up = [$right[1]*$forward[2]-$right[2]*$forward[1], $right[2]*$forward[0]-$right[0]*$forward[2], $right[0]*$forward[1]-$right[1]*$forward[0]];
        $xs = $ys = [];
        foreach ([-0.25,0.25] as $x) foreach ([0.0,$height] as $y) foreach ([-0.25,0.25] as $z) {
            $v = self::sub(self::add($root, [$x,$y,$z]), $camera);
            $depth = array_sum(array_map(static fn ($a,$b) => $a*$b, $v, $forward));
            if ($depth <= 1e-6) return true; // Crossing the near plane is not a proven exit.
            $xs[] = array_sum(array_map(static fn ($a,$b) => $a*$b, $v, $right)) / $depth;
            $ys[] = array_sum(array_map(static fn ($a,$b) => $a*$b, $v, $up)) / $depth;
        }
        [$tanX,$tanY] = self::frameTangents($focal);
        return max($xs) >= -$tanX && min($xs) <= $tanX && max($ys) >= -$tanY && min($ys) <= $tanY;
    }

    /**
     * The set objects or props a camera target of the shot names by kind, in the order the bindings of the shot use them
     * (the first binding first), each at the point of it the frame must show: a screen (target screen or model) at its
     * display, the surface a drawing is made on (target drawing: the surface of a draw_stroke, an object of the set or a
     * prop on one), a prop the bindings use (target tool); for an object of the set the first point of its component in
     * the prop catalogue of kind surface, else support, else the middle of its box. A screen no binding names counts only
     * when it is the only one of the set.
     *
     * @return list<array{0: list<float>, 1: string}> world points with the reference they show
     */
    private static function targetObjects(array $s, string $target): array
    {
        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');
        $resources = array_column((array) ($s['execution']['resources'] ?? []), null, 'id');
        $roles = self::OBJECT_TARGETS[$target];
        $refs = [];

        foreach ($s['rows'] as $row) {
            foreach ((array) $row['binding']['objects'] as $role => $ref) {
                if (is_string($ref) && ($roles === [] || in_array($role, $roles, true))) {
                    $refs[$ref] = true;
                }
            }
        }

        $out = [];

        foreach (array_keys($refs) as $ref) {
            $point = null;

            if (str_starts_with($ref, 'object:') && isset($components[substr($ref, 7)])) {
                $component = $components[substr($ref, 7)];

                if ($target === 'drawing' || in_array($component['type'] ?? null, ['screen'], true) === in_array($target, ['screen', 'model'], true)) {
                    $point = self::componentPoint($component);
                }
            } elseif (str_starts_with($ref, 'tool:') && isset($resources[$ref]) && in_array($target, ['drawing', 'tool'], true)) {
                $point = self::resourcePoint($resources[$ref], $components);
            }

            if ($point !== null) {
                $out[] = [$point, $ref];
            }
        }

        if ($out === [] && in_array($target, ['screen', 'model'], true)) {
            $screens = array_values(array_filter($components, static fn (array $component): bool => ($component['type'] ?? null) === 'screen'));

            if (count($screens) === 1) {
                $out[] = [self::componentPoint($screens[0]), 'object:'.$screens[0]['id']];
            }
        }

        return $out;
    }

    /** @return list<float> the world point of a set component a camera shows: its first catalogue point of kind surface, else support, else the middle of its box */
    private static function componentPoint(array $component): array
    {
        $size = self::vec($component['size']);
        $local = [0.0, $size[1] / 2, 0.0];

        if (Moto3DPropCatalog::component((string) ($component['type'] ?? '')) !== null) {
            $points = Moto3DPropCatalog::componentPoints((string) $component['type'], $size);

            foreach (['surface', 'support'] as $kind) {
                foreach ($points as $point) {
                    if (($point['kind'] ?? null) === $kind) {
                        $local = self::vec($point['position']);

                        break 2;
                    }
                }
            }
        }

        return self::add(self::vec($component['position']), Moto3DCoordinates::rotateByHeading($local, (float) ($component['heading_deg'] ?? 0)));
    }

    /** @return ?list<float> the world point of a prop at its first frame when it rests on a set object or in the world (a prop in a hand moves with the person and gives none) */
    private static function resourcePoint(array $resource, array $components): ?array
    {
        $parent = (string) ($resource['parent_at_start'] ?? 'world');
        $placed = Moto3DStructure::vec3($resource['position'] ?? null) && self::vec($resource['position']) !== [0.0, 0.0, 0.0];

        if ($parent === 'world') {
            return $placed ? self::vec($resource['position']) : null;
        }

        if (str_starts_with($parent, 'object:') && isset($components[substr($parent, 7)])) {
            $component = $components[substr($parent, 7)];
            $local = $placed ? self::vec($resource['position']) : [0.0, (float) $component['size'][1], 0.0];

            return self::add(self::vec($component['position']), Moto3DCoordinates::rotateByHeading($local, (float) ($component['heading_deg'] ?? 0)));
        }

        return null;
    }

    /** @return array{0: float, 1: float} the tangents of the half angles of the frame (horizontal, vertical) at a focal length: a portrait 9:16 frame on the 36 mm film gauge (three.js filmGauge on the longer side) */
    private static function frameTangents(float $focal): array
    {
        $aspect = Moto3DShotDraft::WIDTH / Moto3DShotDraft::HEIGHT;

        return [36.0 * min($aspect, 1.0) / 2 / max(1e-6, $focal), 36.0 / max($aspect, 1.0) / 2 / max(1e-6, $focal)];
    }

    /** @return bool whether a point shows inside the safe area of the frame of a camera at a position looking at a point */
    private static function inFrame(array $camera, array $look, array $point, float $focal): bool
    {
        $forward = self::unit(self::sub($look, $camera));
        $right = self::unit([$forward[2], 0.0, -$forward[0]]);
        $up = [$right[1] * $forward[2] - $right[2] * $forward[1], $right[2] * $forward[0] - $right[0] * $forward[2], $right[0] * $forward[1] - $right[1] * $forward[0]];
        $v = self::sub($point, $camera);
        $z = $v[0] * $forward[0] + $v[1] * $forward[1] + $v[2] * $forward[2];

        if ($z <= 1e-6) {
            return false;
        }

        [$tanX, $tanY] = self::frameTangents($focal);
        $safe = Moto3DShotDraft::SAFE_AREA;
        $x = abs($v[0] * $right[0] + $v[1] * $right[1] + $v[2] * $right[2]) / $z;
        $y = abs($v[0] * $up[0] + $v[1] * $up[1] + $v[2] * $up[2]) / $z;

        return $x <= $tanX * $safe['w'] && $y <= $tanY * $safe['h'];
    }

    /**
     * The points a tracking camera may ride, best first: the target of the shot (the centre of the extent of its part,
     * the centre of the rest boxes of the vehicle), then every built part of the vehicle whose centre lets the camera
     * stand at the approved height (Moto3DShotPlanCheck::HEIGHT_SLACK_M), nearest to the target first.
     *
     * @return list<array{point: list<float>, basis: string, offset: float, ref: string}>
     */
    private static function trackLooks(array $s, array $vehicle, array $source, string $ref, ?array $box): array
    {
        $rise = $source['distance_m'] * sin(deg2rad($source['elevation_deg']));
        $box ??= self::restBox($s);
        $target = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading($box['center'], $vehicle['heading']));
        $out = [['point' => $target, 'basis' => $ref, 'offset' => 0.0, 'ref' => $ref]];

        if (abs($target[1] + $rise - $source['height_m']) <= Moto3DShotPlanCheck::HEIGHT_SLACK_M) {
            return $out;
        }

        $fits = [];

        foreach ($s['parts'] as $id => $row) {
            if ($row['box'] === null || ! $row['built']) {
                continue;
            }

            $point = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading($row['box']['center'], $vehicle['heading']));

            if (abs($point[1] + $rise - $source['height_m']) <= Moto3DShotPlanCheck::HEIGHT_SLACK_M - 1e-6) {
                $fits[] = ['point' => $point, 'basis' => "part:{$id}", 'offset' => round(self::distance($point, $target), 6), 'ref' => "part:{$id}"];
            }
        }

        usort($fits, static fn (array $a, array $b): int => [$a['offset'], $a['ref']] <=> [$b['offset'], $b['ref']]);

        // A more spacious view of another part must not outrank the approved camera height.
        // Keep the original invalid target only if no height-compatible target exists, to report the conflict.
        return $fits === [] ? $out : $fits;
    }

    /**
     * @return list<array<int, array<string, mixed>>> the parameter sets of the camera functions tried for one start, by function index, in order
     */
    private static function functionOptions(array $s, array $source, array $position, array $look, float $azimuth, array $layout): array
    {
        $functions = array_values((array) $s['plan']['camera']['functions']);
        $sets = [[]];

        foreach ($functions as $index => $function) {
            $move = $source['moves'][$function['segment_id'] ?? ''] ?? ['move' => null, 'value' => null, 'unit' => null];
            $next = [];

            foreach ($sets as $set) {
                // Later segments start at the preceding segment's evaluated endpoint, not at frame zero.
                $at = $position;
                $aim = $look;
                if ($index > 0) {
                    $partial = $s['plan'];
                    $partial['camera']['start']['position'] = $position;
                    $partial['camera']['start']['look_at'] = $look['point'];
                    $partial['camera']['functions'] = array_slice($functions, 0, $index);
                    $partial['tracks'] = [];
                    foreach ($set as $k => $params) $partial['camera']['functions'][$k]['params'] = $params;
                    $previous = Moto3DCameraCheck::cameraAt($partial, (float) $function['start_ms']);
                    $at = $previous['position'] ?? $position;
                    $aim['point'] = $previous['look_at'] ?? $look['point'];
                }
                $options = self::paramsFor($s, (string) $function['kind'], $move, $at, $aim, $azimuth, $source, $layout);
                foreach ($options as $params) {
                    $next[] = $set + [$index => $params];
                }
            }

            $sets = array_slice($next, 0, 24);
        }

        return $sets;
    }

    /**
     * @param  array{move: ?string, value: ?float, unit: ?string}  $move
     * @return list<array<string, mixed>> the parameters a function of a kind may take from a start, in order: the amount the shot gives, else the amounts of the policy lists
     */
    private static function paramsFor(array $s, string $kind, array $move, array $position, array $look, float $azimuth, array $source, array $layout): array
    {
        $point = $look['point'];
        $toward = self::sub($point, $position);
        $metres = $move['value'] !== null && in_array($move['unit'], ['m', 'metre', 'meter', 'metres', 'meters'], true) ? [$move['value']] : self::MOVE_METRES;
        $degrees = $move['value'] !== null && in_array($move['unit'], ['deg', 'degree', 'degrees', '°'], true) ? [$move['value']] : self::SWEEPS_DEG;
        $out = [];

        switch ($kind) {
            case 'dolly':
                $sign = ($move['move'] ?? 'push') === 'pull' ? -1.0 : 1.0;
                $shares = $move['value'] !== null && in_array($move['unit'], ['m', 'metre', 'meter', 'metres', 'meters'], true) ? [$move['value'] / max(1e-9, $source['distance_m'])] : self::MOVE_SHARES;

                foreach ($shares as $share) {
                    $out[] = ['from' => self::round6($position), 'to' => self::round6(self::add($position, self::scale($toward, $sign * $share))), 'look_at' => self::round6($point)];
                }

                break;
            case 'truck':
            case 'macro_slide':
                $side = self::unit([-$toward[2], 0.0, $toward[0]]);

                foreach ($metres as $amount) {
                    foreach ([1.0, -1.0] as $sign) {
                        $out[] = ['from' => self::round6($position), 'to' => self::round6(self::add($position, self::scale($side, $sign * $amount))), 'look_at' => self::round6($point)];
                    }
                }

                break;
            case 'crane':
            case 'pedestal':
                foreach ($metres as $amount) {
                    foreach ([1.0, -1.0] as $sign) {
                        $out[] = ['from' => self::round6($position), 'to' => self::round6(self::add($position, [0.0, $sign * min($amount, 0.6), 0.0])), 'look_at' => self::round6($point)];
                    }
                }

                break;
            case 'orbit':
                foreach ($degrees as $sweep) {
                    foreach ([1.0, -1.0] as $sign) {
                        $out[] = ['center' => self::round6($point), 'radius_m' => round($source['distance_m'] * cos(deg2rad($source['elevation_deg'])), 6), 'from_deg' => round($azimuth, 4), 'to_deg' => round($azimuth + $sign * $sweep, 4), 'height_m' => round($position[1], 6)];
                    }
                }

                break;
            case 'pan':
            case 'tilt':
                $ends = [];

                // The work point of a lift is its pickup. A pan following the load must finish at its destination,
                // otherwise it pans back to the empty jig while the carried frame leaves the picture.
                if ($kind === 'pan' && ($s['relaxed'] ?? false)) {
                    foreach (array_reverse($s['rows']) as $row) {
                        if ($row['behavior']['id'] !== 'lift_transfer') continue;
                        $destination = (string) ($row['binding']['objects']['to'] ?? '');
                        $component = collect($s['plan']['environment']['instance']['components'])->firstWhere('id', substr($destination, 7));
                        if (str_starts_with($destination, 'object:') && is_array($component)) {
                            $ends[] = [$component['position'][0], $point[1], $component['position'][2]];
                        }
                        break;
                    }
                }

                $pan = $kind === 'pan' ? self::vehiclePanKeys($s, $layout) : [];
                if ($pan !== []) {
                    $ends[] = self::add($point, self::sub(self::vec(end($pan)), self::vec(reset($pan))));
                }

                foreach (array_reverse($layout['points'], true) as $work) {
                    $end = [$work['point'][0], $point[1], $work['point'][2]];

                    if (self::distance($end, $point) > 0.05) {
                        $ends[] = $end;
                    }
                }

                if ($ends === []) {
                    $ends[] = self::add($point, self::scale(self::unit([-$toward[2], 0.0, $toward[0]]), hypot($toward[0], $toward[2]) * tan(deg2rad(10))));
                }

                foreach (array_slice($ends, 0, 2) as $end) {
                    $out[] = ['look_from' => self::round6($point), 'look_to' => self::round6($end)];
                }

                break;
            case 'tracking':
            case 'follow':
                $out[] = ['target' => $look['ref'], 'offset' => self::round6(self::sub($position, $point))];

                break;
            default:
                $out[] = [];
        }

        // Read only explicit measurements/directions in the CAMERA block. No actor action is inferred here.
        // Source-authored endpoints precede production defaults and remain subject to path/visibility checks.
        $end = self::cameraEndpoint($kind, $move, $position, $point);
        if ($end !== null && in_array($kind, ['dolly', 'truck', 'macro_slide', 'crane', 'pedestal'], true)) {
            $measured = ['from' => self::round6($position), 'to' => self::round6($end), 'look_at' => self::round6($point)];
            // Do not silently replace an explicit final camera measurement with a shorter default move.
            // If that endpoint exceeds a source zone, the normal check must expose the limitation.
            if (($s['policy'] ?? null) === Moto3DRenderPolicy::READABLE) $out = [$measured];
            else array_unshift($out, $measured);
        }
        if (($s['policy'] ?? null) === Moto3DRenderPolicy::READABLE) {
            // A single rig move accelerates/decelerates; timing, lens and framing at 0 ms are unchanged.
            foreach ($out as &$params) {
                if (in_array($kind, ['dolly', 'truck', 'macro_slide', 'crane', 'pedestal', 'orbit'], true)
                    && count($s['plan']['camera']['functions']) === 1) $params['ease'] = 'smooth';
            }
            unset($params);
        }
        return $out;
    }

    /** Explicit camera endpoints only; ambiguous or conflicting measurements fall back to normal candidates. */
    private static function cameraEndpoint(string $kind, array $move, array $from, array $look): ?array
    {
        if (($move['value'] ?? null) !== null) return null; // Structured measurement is authoritative.
        $description = (string) ($move['description'] ?? '');
        $endPose = (string) ($move['end_pose'] ?? '');
        $height = self::cameraMeasurement($description.' '.$endPose, [
            '/\b(?:rise|rises|rising)\s+(?:from\s+[\d.]+\s*m\s+)?to\s+(?:about\s+)?([\d.]+)\s*m\b/i',
            '/\b(?:about\s+)?([\d.]+)\s*m\s+high\b/i',
        ]);
        $distance = self::cameraMeasurement($endPose, '/\b(?:about\s+)?([\d.]+)\s*m\s+from\b/i');
        $distance ??= self::cameraMeasurement($description, '/\b(?:stopping|ending|reaching)\s+(?:at\s+)?(?:about\s+)?([\d.]+)\s*m\s+from\b/i');
        $distance ??= self::cameraMeasurement($description, '/\b(?:drifting|drift|pulling|pull)\s+back\b[^.;]{0,35}?\bto\s+(?:about\s+)?([\d.]+)\s*m\b/i');
        if ($height === null && $distance === null) return null;
        $end = $from;
        if ($height !== null && in_array($kind, ['crane', 'pedestal'], true)) $end[1] = $height;
        if ($distance !== null && in_array($kind, ['dolly', 'crane'], true)) {
            if ($height !== null && $kind === 'crane') {
                $vertical = $end[1] - $look[1];
                if ($distance <= abs($vertical)) return null;
                $horizontal = self::unit([$from[0] - $look[0], 0.0, $from[2] - $look[2]]);
                $radius = sqrt($distance * $distance - $vertical * $vertical);
                $end[0] = $look[0] + $horizontal[0] * $radius;
                $end[2] = $look[2] + $horizontal[2] * $radius;
            } else {
                $end = self::add($look, self::scale(self::unit(self::sub($from, $look)), $distance));
            }
        }
        return self::distance($from, $end) > 0.001 ? $end : null;
    }

    /** A measurement is used only when all matching explicit values agree. */
    private static function cameraMeasurement(string $text, string|array $patterns): ?float
    {
        $found = [];
        foreach ((array) $patterns as $pattern) {
            preg_match_all($pattern, $text, $matches);
            array_push($found, ...$matches[1]);
        }
        $values = array_values(array_unique(array_map('floatval', $found)));
        return count($values) === 1 && $values[0] > 0 && $values[0] <= 50 ? $values[0] : null;
    }

    /** Soft preference for an intentional move; never outranks a blocked source/pin/action check. */
    private static function cameraMotionIntent(array $s, array $plan): float
    {
        if (($s['policy'] ?? null) !== Moto3DRenderPolicy::READABLE) return 0.0;
        $score = 0.0;
        $source = self::cameraSource($s);
        foreach ($plan['camera']['functions'] as $function) {
            $params = (array) $function['params'];
            if (! isset($params['from'], $params['to'])) continue;
            $move = $source['moves'][$function['segment_id'] ?? ''] ?? [];
            $desired = self::cameraEndpoint($function['kind'], $move, $params['from'], $params['look_at'] ?? $plan['camera']['start']['look_at']);
            if ($desired !== null) {
                $score -= 4.0 * min(2.0, self::distance($params['to'], $desired));
            } else {
                $travel = self::distance($params['from'], $params['to']);
                $target = $function['kind'] === 'dolly' ? 0.25 * $source['distance_m'] : 0.45;
                $score -= min(2.0, abs($travel - $target) / max(0.1, $target));
            }
        }
        return round($score, 4);
    }

    /** @return array<int, list<float>> the compiled vehicle path for a single pan whose approved subject is the vehicle; an explicit camera track remains authoritative */
    private static function vehiclePanKeys(array $s, array $layout): array
    {
        $functions = (array) ($s['plan']['camera']['functions'] ?? []);
        if (count($functions) !== 1 || ($functions[0]['kind'] ?? null) !== 'pan' || ! in_array(self::cameraSource($s)['target'], ['motorcycle', 'vehicle'], true)) {
            return [];
        }
        foreach ((array) ($s['plan']['tracks'] ?? []) as $track) {
            if ($track['target'] === 'camera' && $track['property'] === 'look_at') { return []; }
        }
        return count($layout['probe']['vehicle_track'] ?? []) > 1 ? $layout['probe']['vehicle_track'] : [];
    }

    /** Follow a transferred frame at its compiled times, even when the pan opens on another person's operation. */
    private static function liftPanTrack(array $s, array $layout, array $opening): ?array
    {
        if (count($s['plan']['camera']['functions']) !== 1 || $s['plan']['camera']['functions'][0]['kind'] !== 'pan') return null;
        $movement = $layout['probe']['vehicle_track'] ?? [];
        if (count($movement) < 2) return null;
        foreach ($s['rows'] as $row) {
            if ($row['behavior']['id'] !== 'lift_transfer' || ($row['binding']['objects']['load'] ?? null) !== 'vehicle') continue;
            $start = (int) $row['binding']['start_ms'];
            $keys = [['t_ms'=>0,'value'=>self::round6($opening)]];
            $first = self::vec(reset($movement));
            $height = self::restBox($s)['center'][1];
            $pick = [$first[0],$first[1]+$height,$first[2]];
            if ($start > 0) $keys[] = ['t_ms'=>$start,'value'=>self::round6(self::add($opening,self::scale(self::sub($pick,$opening),0.1)))];
            foreach ($movement as $time => $at) {
                $at = self::vec($at);
                $keys[] = ['t_ms'=>(int) $time,'value'=>self::round6([$at[0],$at[1]+$height,$at[2]])];
            }
            $last = end($keys);
            if ($last['t_ms'] < (int) $s['plan']['output']['duration_ms']) {
                $direction = self::sub($last['value'],$pick);
                $direction[1] = 0.0;
                $drift = self::scale(self::unit($direction),0.02);
                $keys[] = ['t_ms'=>(int) $s['plan']['output']['duration_ms'],'value'=>self::round6(self::add($last['value'],$drift))];
            }
            return ['target'=>'camera','property'=>'look_at','interpolation'=>'linear','keys'=>$keys];
        }
        return null;
    }

    /** A pan following a worker reaches the next workspace when the walk ends, rather than at the end of the shot. */
    private static function walkPanTrack(array $s, array $functions): ?array
    {
        if (count($functions) !== 1 || ($s['plan']['camera']['functions'][0]['kind'] ?? null) !== 'pan') return null;
        $params = reset($functions);
        if (! is_array($params['look_from'] ?? null) || ! is_array($params['look_to'] ?? null)) return null;
        $duration = (int) $s['plan']['output']['duration_ms'];
        foreach ($s['rows'] as $index => $row) {
            $walk = $row['binding'];
            $next = $s['rows'][$index + 1]['binding'] ?? null;
            if ($index === 0 || $row['behavior']['id'] !== 'walk_to' || $next === null || $next['actor'] !== $walk['actor']
                || $walk['start_ms'] <= 0 || $walk['end_ms'] >= $duration) continue;
            $start = self::vec($params['look_from']);
            $end = self::vec($params['look_to']);
            $between = static fn (float $p): array => self::round6(self::add($start, self::scale(self::sub($end, $start), $p)));
            return ['target'=>'camera','property'=>'look_at','interpolation'=>'linear','keys'=>[
                ['t_ms'=>0,'value'=>$start], ['t_ms'=>(int) $walk['start_ms'],'value'=>$between(0.025)],
                ['t_ms'=>(int) $walk['end_ms'],'value'=>$between(0.95)], ['t_ms'=>$duration,'value'=>$end],
            ]];
        }
        return null;
    }

    /**
     * @return array{margin: float, worst: ?array<string, mixed>} the least margin inside the room, the camera zones and outside the set objects over every frame the camera check places (Moto3DCameraCheck::path(), margins()); a frame only the runtime places counts at the start
     */
    private static function cameraMargin(array $s, array $plan): array
    {
        $least = INF;
        $worst = null;
        $positions = array_values(array_filter(array_column(Moto3DCameraCheck::path($plan), 'position'), 'is_array'));

        if ($positions === []) {
            $positions = [self::vec($plan['camera']['start']['position'])];
        }

        foreach ($positions as $frame => $position) {
            foreach (Moto3DCameraCheck::margins($position, $s['zone']) as $margin) {
                if ($margin['margin_m'] < $least) {
                    $least = $margin['margin_m'];
                    $worst = $margin + ['position' => self::round6($position), 'frame' => $frame];
                }
            }
        }

        return ['margin' => is_finite($least) ? $least : 0.0, 'worst' => $worst];
    }

    /**
     * The seated supports the shot before hands over (continuity_in characters with support, Video3DShotService::seatAt()):
     * each person it left seated sits on that seat from 0 ms to the end of the shot (carried, persistent), unless a
     * stand_up of the shot ends it; the constraint belongs to their first binding (else the first of the shot) and stands on
     * the seat object, so a seat this set does not have is a reference problem of the execution check.
     *
     * @param  array<string, mixed>  $execution  the execution being assembled
     * @return list<array<string, mixed>> the support constraints
     */
    private static function carriedSeats(array $s, array $execution): array
    {
        $bindings = array_values(array_filter((array) ($execution['bindings'] ?? []), 'is_array'));
        $out = [];

        foreach ((array) ($s['continuity']['characters'] ?? []) as $person) {
            $seat = is_array($person) ? ($person['support'] ?? null) : null;

            if (! is_array($seat) || ($seat['posture'] ?? null) !== 'sit_chair' || ! is_string($seat['seat_object'] ?? null) || $bindings === []) {
                continue;
            }

            $actor = (string) $person['id'];
            $owner = collect($bindings)->firstWhere('actor', $actor) ?? $bindings[0];
            $out[] = ['id' => 'carried_seat_'.strtolower($actor), 'binding_id' => $owner['binding_id'], 'kind' => 'support', 'start_ms' => 0, 'end_ms' => (int) $s['plan']['output']['duration_ms'],
                'subject' => 'character:'.$actor, 'target' => $seat['seat_object'], 'tolerance' => 'foot_support',
                'params' => ['posture' => 'sit_chair', 'position' => $seat['position'], 'heading_deg' => (float) $seat['heading_deg'], 'seat_height_m' => (float) $seat['seat_height_m'],
                    'seat_object' => $seat['seat_object'], 'persistent' => true, 'carried' => true, 'throughout_shot' => true]];
        }

        return $out;
    }

    /**
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>}
     */
    private static function assemble(array $s, array $vehicle, array $option, ?array $camera): array
    {
        $plan = self::withVehicle($s['plan'], $vehicle);
        $execution = $s['execution'];
        $characters = [];

        foreach ((array) $plan['initial_state']['characters'] as $person) {
            $start = $option['starts'][$person['id']] ?? null;
            $characters[] = $start === null ? $person : ['id' => $person['id'], 'position' => self::round6($start['position']), 'heading_deg' => round(Moto3DCoordinates::normalizeDeg((float) $start['heading']), 4), 'pose' => $start['pose']];
        }

        $plan['initial_state']['characters'] = $characters;

        foreach ($s['work_postures'] as $actor => $support) {
            $binding = collect($execution['bindings'])->firstWhere('actor', $actor);
            if ($binding === null) { continue; }
            $execution['constraints'][] = ['id' => 'work_seat_'.strtolower($actor), 'binding_id' => $binding['binding_id'], 'kind' => 'support',
                'start_ms' => $binding['start_ms'], 'end_ms' => $binding['end_ms'], 'subject' => 'character:'.$actor, 'target' => $support['table'],
                'tolerance' => 'foot_support', 'params' => ['throughout_shot' => true] + array_intersect_key($support, array_flip(['posture', 'position', 'heading_deg', 'seat_height_m']))];
            $execution['assumptions'][] = ['path' => '/constraints/work_seat_'.strtolower($actor), 'basis' => $support['basis'].' The support constraint overrides the legacy standing base pose throughout the shot.'];
        }

        foreach (self::carriedSeats($s, $execution) as $seat) {
            $execution['constraints'][] = $seat;
        }

        if ($camera !== null) {
            $sourceAzimuth = self::cameraSource($s)['azimuth_deg'];
            if (isset($camera['reference_azimuth_deg']) && $sourceAzimuth !== null && abs($camera['reference_azimuth_deg'] - $sourceAzimuth) > 1e-6) {
                $plan['assumptions'][] = ['path'=>'camera.start.azimuth_deg',
                    'value'=>['source'=>$sourceAzimuth, 'reference'=>$camera['reference_azimuth_deg']],
                    'basis'=>'Reference-only camera adjustment: the source pan hides later work. Keep actions, events, people, step times, height, distance and focal length; the approved ShotSpec is unchanged.'];
            }
            $plan['camera']['start']['position'] = $camera['position'];
            $plan['camera']['start']['look_at'] = $camera['look_at'];

            foreach ($camera['functions'] as $index => $params) {
                $plan['camera']['functions'][$index]['params'] = $params;
            }
            if (is_array($camera['aim_track'] ?? null)) {
                $plan['tracks'][] = $camera['aim_track'];
            }
            if (is_array($camera['position_track'] ?? null)) {
                $plan['tracks'][] = $camera['position_track'];
                $plan['assumptions'][] = ['path'=>'tracks.camera.position', 'value'=>$camera['position_track']['keys'],
                    'basis'=>'Reference-only camera transfer follows the existing walk between workstations, on a clear route. The approved pan and all action times remain in the source ShotSpec; this reference has an additional camera translation so the next operation is readable.'];
            }
        }

        foreach ($s['rows'] as $row) {
            $id = $row['binding']['binding_id'];
            $stance = $option['stances'][$id] ?? null;

            if ($stance !== null && ! ($stance['given'] ?? false)) {
                $execution['bindings'][$row['index']]['parameters']['stand_azimuth_deg'] = $stance['azimuth'];
                $execution['bindings'][$row['index']]['parameters']['stand_distance_m'] = $stance['distance'];
            }

            foreach ((array) ($option['params'][$id] ?? []) as $name => $value) {
                $execution['bindings'][$row['index']]['parameters'][$name] = $value;
            }

            if ($camera !== null && ($s['relaxed'] ?? false) && $row['behavior']['id'] === 'dismount_walk'
                && in_array('step_away_m', $s['open'][$id] ?? [], true)
                && preg_match('/\b(?:bike|motorcycle|vehicle)\s+(?:stands\s+)?alone\b|\bnobody\s+beside\b/i', (string) ($s['shot']['end_frame'] ?? ''))) {
                $seat = self::seat($s, $vehicle['position'], $vehicle['heading']);
                $path = Moto3DCameraCheck::path($plan);
                $last = $path === [] ? [] : end($path);
                $lens = (float) $plan['camera']['start']['focal_mm'];
                $view = $last['position'] ?? $camera['position'];
                $look = $last['look_at'] ?? $camera['look_at'];
                $params = &$execution['bindings'][$row['index']]['parameters'];
                if ($seat !== null) {
                    $sign = ($params['side'] ?? 'left') === 'left' ? 1.0 : -1.0;
                    $side = Moto3DCoordinates::rotateByHeading([$sign, 0, 0], $vehicle['heading']);
                    $off = self::add($seat, self::scale($side, 0.45));
                    $maximum = (float) ($row['behavior']['parameters']['properties']['step_away_m']['maximum'] ?? 3);
                    $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);
                    $turns = in_array('walk_azimuth_deg', $s['open'][$id] ?? [], true)
                        ? [0, -15, 15, -30, 30, -45, 45, -60, 60, -75, 75, -90, 90] : [0];
                    $choices = [];
                    for ($distance = (float) ($params['step_away_m'] ?? 0.9); $distance <= $maximum + 1e-6; $distance = min($maximum, $distance + 0.25)) {
                        foreach ($turns as $turn) {
                            $azimuth = Moto3DCoordinates::normalizeDeg(($sign > 0 ? 90.0 : 270.0) + $turn);
                            $direction = Moto3DCoordinates::azimuthToDirection($azimuth + $vehicle['heading']);
                            $away = self::add($off, self::scale($direction, $distance));
                            if (! self::lineClear($s, $boxes, $off, $away, null)) continue;
                            $height = (float) ($s['bodies'][$row['binding']['actor']]['height_m'] ?? Moto3DBehaviorCompiler::HEIGHT_M);
                            $visible = self::bodyInFrame($view, $look, $away, $height + 0.12, $lens);
                            $choices[] = ['distance' => round($distance, 3), 'azimuth' => $azimuth, 'rank' => [(int) ! $visible, -$distance, -abs($turn)]];
                        }
                        if ($distance >= $maximum) break;
                    }
                    usort($choices, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);
                    if ($choices !== []) {
                        $params['step_away_m'] = $choices[0]['distance'];
                        if (in_array('walk_azimuth_deg', $s['open'][$id] ?? [], true)) $params['walk_azimuth_deg'] = $choices[0]['azimuth'];
                        $plan['assumptions'][] = ['path'=>'execution.bindings.'.$id.'.parameters', 'value'=>array_intersect_key($params, array_flip(['side','step_away_m','walk_azimuth_deg'])),
                            'basis'=>'The approved end_frame leaves the motorcycle alone. After landing on the source side, choose a clear walk within that side of the vehicle and check the whole body against the final full frame. Keep the approved camera and step time; speed compression remains a warning.'];
                    }
                }
                unset($params);
            }

            if ($row['behavior']['id'] === 'pull_stand' && ! Moto3DStructure::vec3($row['binding']['parameters']['to'] ?? null)) {
                $to = self::standSlide($s, $row['binding']);

                if ($to !== null) {
                    $execution['bindings'][$row['index']]['parameters']['to'] = $to;
                }
            }
        }

        [$plan, $placed, $sourced] = self::placeParts($s, $plan, $vehicle);
        $execution = self::placeResources($s, $execution, $plan);

        return ['plan' => $plan, 'execution' => $execution, 'placed_parts' => $placed, 'sourced_parts' => $sourced];
    }

    /**
     * Compiles and checks a candidate: compile problems, the plan check against its draft, the camera check, the
     * execution check (data and executable layers). Only errors count.
     *
     * @return array{errors: list<array<string, mixed>>, compiled: array<string, mixed>}
     */
    private static function validate(array $s, array $built): array
    {
        $compiled = Moto3DBehaviorCompiler::compile($built['plan'], $built['execution'], $s['manifest'], Moto3DCameraCheck::sourceContext((array) $s['shot']) + ['bodies' => $s['bodies'] ?? []]);
        $errors = array_values(array_filter($compiled['problems'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error'));

        if ($s['draft'] !== null) {
            foreach (Moto3DShotPlanCheck::check($compiled['plan'], ['fixed' => $s['draft']['fixed'], 'context' => $s['draft']['context'], 'model' => $s['manifest'], 'policy'=>$s['policy']])['problems'] as $problem) {
                if (($problem['severity'] ?? 'error') !== 'error') continue;
                if (in_array($problem['code'], ['camera.height', 'camera.distance', 'camera.azimuth', 'camera.elevation', 'camera.start_overridden', 'fixed.changed'], true) || str_starts_with((string) $problem['code'], 'fixed')) {
                    $errors[] = $problem + ['severity' => 'error'];
                }
            }
        }

        if ($s['shot'] !== null) {
            foreach (Moto3DCameraCheck::check($compiled['plan'], $compiled['execution'], $s['manifest'], Moto3DCameraCheck::sourceContext($s['shot']))['problems'] as $problem) {
                if ($problem['severity'] === 'error') {
                    $errors[] = $problem;
                }
            }

            $steps = array_map(static fn (array $step): array => ['step_id' => $step['id'], 'start_ms' => $step['start_ms'], 'end_ms' => $step['end_ms'], 'event_ids' => $step['event_ids'], 'actor_ids' => $step['actor_ids']], array_values(array_filter((array) ($s['shot']['action_timeline'] ?? []), 'is_array')));
            $seen = array_fill_keys(array_map(static fn (array $error): string => ($error['code'] ?? '').'|'.($error['binding_id'] ?? '').'|'.($error['path'] ?? ''), $errors), true);

            foreach (Moto3DExecutionCheck::check($compiled['execution'], $compiled['plan'], $s['manifest'], ['draft' => true, 'source_fingerprint' => $compiled['execution']['pins']['source_fingerprint'] ?? null, 'approved_steps' => $steps])['problems'] as $problem) {
                if ($problem['severity'] === 'error' && ! isset($seen[$problem['code'].'|'.($problem['binding_id'] ?? '').'|'.$problem['path']]) && ! self::sameBinding($errors, $problem)) {
                    $errors[] = $problem;
                }
            }
        }

        return ['errors' => $errors, 'compiled' => $compiled];
    }

    /** @return bool whether a problem of the execution check repeats an error a compile already gave for the same binding and code */
    private static function sameBinding(array $errors, array $problem): bool
    {
        foreach ($errors as $error) {
            if (($error['code'] ?? '') === $problem['code'] && ($error['binding_id'] ?? null) === ($problem['binding_id'] ?? null) && $problem['binding_id'] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The problems the search proves or cannot settle: a camera that no allowed placement keeps inside the room and a
     * camera zone (planner.source_conflict, with the best numbers found and the pointers of the sources that fix them,
     * only when every placement is fixed by the sources and no finer look point could stand inside; when the search
     * merely ran out of the candidates it samples — sampledCamera() — it is planner.solver_limit, never a source conflict),
     * a walk no allowed stance pair fits (provenDuration(): planner.policy_limit or planner.source_conflict by its basis), a check problem the best candidate keeps
     * (passed through, with the binding it names); a check problem of a binding the search proved is kept with that proof
     * (actual.also), since the binding cannot be performed as the sources time it.
     *
     * @return list<array<string, mixed>>
     */
    private static function classify(array $s, array $candidates, ?array $best): array
    {
        $problems = [];
        $cameras = array_values(array_filter(array_map(static fn (array $candidate): ?array => $candidate['camera']['best'] === null ? null : $candidate['camera']['best'] + ['vehicle' => $candidate['vehicle'], 'start_margin' => $candidate['camera']['start_margin'] ?? null, 'look_cover_m' => $candidate['camera']['look_cover_m'] ?? null], $candidates)));
        $passing = array_filter($cameras, static fn (array $camera): bool => $camera['ok']);

        if ($cameras !== [] && $passing === [] && ! self::spent($s)) {
            $source = self::cameraSource($s);
            $shotId = (string) ($s['plan']['shot_id'] ?? '');
            $location = (string) ($s['plan']['environment']['instance']['location_id'] ?? '');
            $pointers = ["/shots/{$shotId}/camera/height_m", "/shots/{$shotId}/camera/distance_m", "/shots/{$shotId}/camera/elevation_deg"];

            if ($source['azimuth_deg'] !== null) {
                $pointers[] = "/shots/{$shotId}/camera/azimuth_deg";
            }

            if ($source['target_part'] !== null) {
                $pointers[] = "/shots/{$shotId}/camera/target_part";
            }

            foreach ((array) ($s['instance_zones']['camera'] ?? []) as $zone) {
                $pointers[] = "/locations/{$location}/zones/{$zone['id']}/footprint";
            }

            $tried = [];

            foreach ($cameras as $camera) {
                $tried[] = ['vehicle_heading_deg' => $camera['vehicle']['heading'], 'heading_basis' => $camera['vehicle']['heading_basis'], 'vehicle_position' => self::round6($camera['vehicle']['position']), 'position_fixed' => $camera['vehicle']['position_fixed'], 'camera' => $camera['position'], 'look_at' => $camera['look_at'], 'margin_m' => $camera['margin'], 'worst' => ['reason' => $camera['worst']['reason'] ?? null, 'ref' => $camera['worst']['ref'] ?? null, 'margin_m' => round((float) ($camera['worst']['margin_m'] ?? 0), 4), 'frame' => $camera['worst']['frame'] ?? null]];
                $vehicle = $camera['vehicle'];

                if ($vehicle['heading_basis'] === 'subject_axis' && $vehicle['zone'] !== null) {
                    $pointers[] = "/locations/{$location}/zones/{$vehicle['zone']}/subject_axis";
                }

                if ($vehicle['position_fixed']) {
                    $support = self::componentUnder($s, $vehicle['position']);
                    $pointers[] = $support === null ? '/vehicle/position' : "/locations/{$location}/set_design/objects/".substr($support, 7).'/footprint';
                }
            }

            usort($tried, static fn (array $a, array $b): int => $b['margin_m'] <=> $a['margin_m']);
            $top = $tried[0];
            $sampled = self::sampledCamera($source, $cameras);

            if ($sampled !== []) {
                $problems[] = self::problem($s, 'planner.solver_limit', '/camera/start', 'camera theo số đã duyệt (cao '.$source['height_m'].' m, cách '.$source['distance_m'].' m, góc cao '.$source['elevation_deg'].'°'.($source['azimuth_deg'] === null ? '' : ', phương vị '.$source['azimuth_deg'].'° quanh xe').') chưa đứng được trong phòng và vùng camera ở '.count($tried).' chỗ đặt bộ giải đã thử: tốt nhất xe hướng '.$top['vehicle_heading_deg'].'°, camera ở '.self::show($top['camera']).', ra ngoài '.($top['worst']['reason'] ?? '?').' '.($top['worst']['ref'] ?? '').' '.round(-$top['worst']['margin_m'], 3).' m. Bộ giải mới thử hết các phương án trên lưới của nó ('.implode(', ', array_keys($sampled)).' do bộ giải chọn mẫu) — đây là giới hạn tìm kiếm của ta, không phải bằng chứng nguồn sai; không tự dời camera.', ['sources' => array_values(array_unique($pointers)), 'basis' => ['camera' => 'source', 'zones' => 'source'] + array_fill_keys(array_keys($sampled), 'solver'), 'sampled' => $sampled], ['best' => $top, 'tried' => $tried]);
            }
        }

        if ($cameras !== [] && $passing === [] && ! self::spent($s) && ($sampled ?? null) === [] && isset($source, $top, $tried, $pointers)) {
            $problems[] = self::problem($s, 'planner.source_conflict', '/camera/start', 'camera theo số đã duyệt (cao '.$source['height_m'].' m, cách '.$source['distance_m'].' m, góc cao '.$source['elevation_deg'].'°'.($source['azimuth_deg'] === null ? '' : ', phương vị '.$source['azimuth_deg'].'° quanh xe').') không đứng được trong phòng và vùng camera với mọi chỗ đặt xe nguồn cho phép ('.count($tried).' chỗ đặt, mỗi điểm nhìn trên mục tiêu): tốt nhất xe hướng '.$top['vehicle_heading_deg'].'°, camera ở '.self::show($top['camera']).', ra ngoài '.($top['worst']['reason'] ?? '?').' '.($top['worst']['ref'] ?? '').' '.round(-$top['worst']['margin_m'], 3).' m — sửa số camera của shot hoặc bố cục địa điểm, không tự dời camera.', ['sources' => array_values(array_unique($pointers)), 'basis' => ['camera' => 'source', 'zones' => 'source', 'vehicle' => $top['position_fixed'] ? 'source' : 'solver']], ['best' => $top, 'tried' => $tried]);
        }

        $raw = [];
        $proven = [];

        foreach ($best['checked']['errors'] ?? [] as $error) {
            if (($error['code'] ?? '') === 'camera.zone_exit' && $problems !== []) {
                continue;
            }

            $found = ($error['code'] ?? '') === 'execution.duration_conflict' && ! isset($proven[$error['binding_id'] ?? '']) ? self::provenDuration($s, $best, $error) : null;

            if ($found !== null) {
                $proven[(string) $error['binding_id']] = count($problems);
                $problems[] = $found;
            } else {
                $raw[] = $error;
            }
        }

        foreach ($raw as $error) {
            $at = $proven[$error['binding_id'] ?? ''] ?? null;

            if ($at === null) {
                $problems[] = $error;
            } else {
                $problems[$at]['actual']['also'][] = $error;
            }
        }

        return $problems;
    }

    /**
     * What the camera search only sampled, so that running out of candidates proves nothing against the sources: the
     * azimuth when the shot gives none (a grid of FREE_AZIMUTH_STEP_DEG), the position of the vehicle when no support or
     * continuity fixes it (a zone centre or a floor grid), its heading when no subject axis fixes it (FREE_HEADINGS), and
     * the look point on the target (LOOK_RINGS, eight directions each) when the best start of a placement is less
     * outside the room and the camera zones than the grid is coarse (look_cover_m: a look between two tried ones could
     * still stand inside) or was never measured. Empty when every placement is fixed by the sources and no finer look can
     * help: only then is a camera that stands in no zone a proven conflict of source numbers.
     *
     * @param  array<string, mixed>  $source  cameraSource()
     * @param  list<array<string, mixed>>  $cameras  the best camera of every candidate, with its vehicle, start_margin and look_cover_m
     * @return array<string, string> the sampled dimension => what was tried
     */
    private static function sampledCamera(array $source, array $cameras): array
    {
        $sampled = [];

        if ($source['azimuth_deg'] === null) {
            $sampled['azimuth_deg'] = 'lưới '.self::FREE_AZIMUTH_STEP_DEG.'°';
        }

        foreach ($cameras as $camera) {
            if (! ($camera['vehicle']['position_fixed'] ?? false)) {
                $sampled['vehicle_position'] = 'tâm vùng hoặc lưới sàn';
            }

            if (($camera['vehicle']['heading_basis'] ?? 'free') === 'free') {
                $sampled['vehicle_heading'] = count(self::FREE_HEADINGS).' hướng';
            }

            $start = $camera['start_margin'] ?? null;
            $cover = $camera['look_cover_m'] ?? null;

            if (! is_numeric($start) || ! is_numeric($cover) || (float) $start >= -(float) $cover) {
                $sampled['look_point'] = 'lưới điểm nhìn '.count(self::LOOK_RINGS).' vòng × 8 hướng, bước phủ '.(is_numeric($cover) ? round((float) $cover, 3) : '?').' m';
            }
        }

        return $sampled;
    }

    /**
     * A duration conflict whatever the solver chooses: the step is shorter than the shortest the behavior plays (the step
     * a source number, the minimum an animation policy of the library), or the least walk any allowed stance gives (the
     * distance between the work points, less the longest stance distance the behavior takes at each end; through the place
     * the part is picked up from when it is not in hand) needs more than the longest the walk stages can be made at the
     * walk limit. Its code comes from the basis of its limits (proof()): planner.policy_limit when one of them is an
     * animation policy of ours (a minimum, a speed, a stage share), planner.source_conflict only when every one is a
     * source number or an engine limit. Null when neither is proven.
     *
     * @return ?array<string, mixed>
     */
    private static function provenDuration(array $s, array $best, array $error): ?array
    {
        $id = (string) ($error['binding_id'] ?? '');
        $rows = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['binding_id'] === $id));

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];
        $binding = $row['binding'];
        $shotId = (string) ($s['plan']['shot_id'] ?? '');
        $step = array_search($binding['step_id'], array_column((array) ($s['shot']['action_timeline'] ?? []), 'id'), true);
        $pointers = $step === false ? [] : ["/shots/{$shotId}/action_timeline/{$step}/start_ms", "/shots/{$shotId}/action_timeline/{$step}/end_ms"];
        $span = (int) $binding['end_ms'] - (int) $binding['start_ms'];

        if (is_array($error['expected']) && array_key_exists('min', $error['expected'])) {
            return self::proof($s, $error['path'], "bước {$binding['step_id']} dài {$span} ms (số nguồn), động tác {$row['behavior']['id']} cần ít nhất {$error['expected']['min']} ms (chính sách hoạt hình của thư viện), không chỗ đặt nào bù được thời lượng", 'sửa thời gian bước.', ['min_ms' => $error['expected']['min'], 'sources' => $pointers, 'basis' => ['step_ms' => 'source', 'min_ms' => 'animation_policy']], ['step_ms' => $span, 'check' => $error], $binding, $row['behavior']);
        }

        if ($row['behavior']['id'] === 'lift_transfer') {
            return self::provenTransfer($s, $row, $error, $pointers);
        }

        $points = $best['candidate']['layout']['points'];

        if (! isset($points[$id])) {
            return null;
        }

        $legs = [];
        $start = null;
        $before = null;

        foreach ($s['rows'] as $other) {
            if ($other['binding']['binding_id'] === $id) {
                break;
            }

            if ($other['binding']['actor'] === $binding['actor'] && isset($points[$other['binding']['binding_id']])) {
                $before = $points[$other['binding']['binding_id']];
            }
        }

        $opening = $best['option']['starts'][$binding['actor']] ?? null;

        if ($before !== null) {
            $start = [$before['point'], $before['range'][1]];
        } elseif ($opening !== null && in_array($opening['basis'], ['seat', 'continuity', 'pick', 'mount_vehicle'], true)) {
            $start = [$opening['position'], 0.0];
        }

        $pick = in_array($row['behavior']['id'], self::CARRIES, true) && ! self::holdsPart($s, $row) ? ($best['candidate']['layout']['probe']['picks'][$id] ?? null) : null;
        $carried = array_map(static fn (string $ref): string => substr($ref, 5), array_filter([$binding['objects']['part'] ?? null, $binding['objects']['part_2'] ?? null], static fn (mixed $ref): bool => is_string($ref) && str_starts_with($ref, 'part:')));

        if ($pick !== null && array_intersect($carried, $best['built']['placed_parts'] ?? []) !== []) {
            return self::provenStagedCarry($s, $best, $row, $error, $pointers, $before, $opening, $carried);
        }

        if ($start === null && $pick === null) {
            return null;
        }

        if ($pick !== null) {
            if ($start !== null) {
                $legs[] = max(0.0, hypot($pick[0] - $start[0][0], $pick[2] - $start[0][2]) - $start[1]);
            }

            $legs[] = max(0.0, hypot($points[$id]['point'][0] - $pick[0], $points[$id]['point'][2] - $pick[2]) - $points[$id]['range'][1]);
        } else {
            $legs[] = max(0.0, hypot($points[$id]['point'][0] - $start[0][0], $points[$id]['point'][2] - $start[0][2]) - $start[1] - $points[$id]['range'][1]);
        }

        $least = array_sum($legs);
        $stages = array_values(array_intersect(['approach', 'travel'], array_column((array) $row['behavior']['stages'], 'stage')));
        $window = array_sum(array_map(static fn (string $stage): int => self::longestStage($row['behavior'], $binding, $stage), $stages));
        $need = (int) ceil($least / Moto3DBehaviorCompiler::WALK_MAX_MPS * 1000);

        if ($need <= $window) {
            return null;
        }

        return self::proof($s, $error['path'], "{$binding['binding_id']}: quãng đi ngắn nhất mọi chỗ đứng cho phép là ".round($least, 3).' m (khoảng cách giữa các điểm làm việc trừ khoảng đứng xa nhất động tác nhận'.($pick === null ? '' : ', qua chỗ lấy chi tiết').'), ở '.Moto3DBehaviorCompiler::WALK_MAX_MPS." m/s cần {$need} ms, các chặng đi của bước dài nhất {$window} ms trong {$span} ms (số nguồn)", 'sửa thời gian bước hoặc vị trí nguồn.', ['max_mps' => Moto3DBehaviorCompiler::WALK_MAX_MPS, 'window_ms' => $window, 'sources' => $pointers, 'basis' => ['step_ms' => 'source', 'max_mps' => 'animation_policy', 'stance_range_m' => 'animation_policy', 'work_points' => 'source']], ['least_m' => round($least, 4), 'legs_m' => array_map(static fn (float $leg): float => round($leg, 4), $legs), 'need_ms' => $need, 'check' => $error], $binding, $row['behavior']);
    }

    /**
     * A carry of parts the sources stage on a support (placeParts() sourced: waiting to be installed, on the table or shelf
     * of the staging zone) proven too long for its step whatever spot of that support the solver chose and wherever the
     * person stands: to pick a part up the root comes within armFloor() of the footprint of the support, and to mount it
     * within armFloor() of the mount (and of the work of the binding before), so the walk to the pick is at least the floor
     * distance from the work before to the footprint less two arm reaches, and the carry at least the distance from the
     * footprint to the mount less two. The walk is played in the approach stage at the walk limit, the carry in the travel
     * stage at the carry limit of the behavior; proven when either needs more than the longest its stage can be made in the
     * step (Moto3DBehaviorCatalog::allocate() with a demand). Null when the parts are not all on one staged support or
     * nothing is proven.
     *
     * @param  list<string>  $pointers  the step times of the binding
     * @param  ?array<string, mixed>  $before  the stance binding of the same person before it (layout points row)
     * @param  ?array<string, mixed>  $opening  where the person starts
     * @param  list<string>  $carried  the parts the binding carries
     * @return ?array<string, mixed>
     */
    private static function provenStagedCarry(array $s, array $best, array $row, array $error, array $pointers, ?array $before, ?array $opening, array $carried): ?array
    {
        $sourced = (array) ($best['built']['sourced_parts'] ?? []);
        $supports = array_values(array_unique(array_map(static fn (string $part): string => (string) ($sourced[$part]['support'] ?? ''), $carried)));
        $box = null;

        foreach ($s['zone']['components'] as $solid) {
            if (count($supports) === 1 && $solid['ref'] === $supports[0]) {
                $box = self::solidBox($solid);
            }
        }

        $binding = $row['binding'];
        $id = (string) $binding['binding_id'];
        $work = $best['candidate']['layout']['points'][$id]['point'] ?? null;

        if ($box === null || $work === null) {
            return null;
        }

        $arm = self::armFloor(self::heightOf($s, (string) $row['binding']['actor']));
        [$from, $fromReach] = match (true) {
            $before !== null => [$before['point'], ($before['reach'] ?? null) !== null ? $arm : (float) $before['range'][1]],
            $opening !== null && in_array($opening['basis'], ['seat', 'continuity', 'mount_vehicle'], true) => [$opening['position'], 0.0],
            default => [null, 0.0],
        };
        $toPick = $from === null ? 0.0 : max(0.0, self::pointBox($from, $box) - $fromReach - $arm);
        $toMount = max(0.0, self::pointBox($work, $box) - 2 * $arm);
        $speed = (float) (Moto3DBehaviorCatalog::parameters($row['behavior'], (array) $binding['parameters'])['max_carry_speed_mps'] ?? Moto3DBehaviorCompiler::WALK_MAX_MPS);
        $walkMs = (int) ceil($toPick / Moto3DBehaviorCompiler::WALK_MAX_MPS * 1000);
        $carryMs = (int) ceil($toMount / max(1e-9, $speed) * 1000);
        $approach = self::walkStage($row['behavior']) === null ? 0 : self::longestStage($row['behavior'], $binding, 'approach');
        $travel = self::longestStage($row['behavior'], $binding, 'travel');

        if ($walkMs <= $approach && $carryMs <= $travel) {
            return null;
        }

        $sources = [...$pointers, ...array_merge(...array_values(array_map(static fn (string $part): array => (array) ($sourced[$part]['sources'] ?? []), $carried)))];
        $span = (int) $binding['end_ms'] - (int) $binding['start_ms'];

        return self::proof($s, $error['path'], "{$id}: ".implode(', ', $carried).' chờ lắp trên '.$supports[0].' (vùng tập kết của nguồn); dù đặt ở chỗ nào trên mặt đó và đứng ở đâu, quãng đi tới chỗ lấy ít nhất '.round($toPick, 3).' m (cần '.$walkMs." ms, chặng tiếp cận dài nhất {$approach} ms) và quãng mang tới chỗ lắp ít nhất ".round($toMount, 3)." m ở {$speed} m/s (cần {$carryMs} ms, chặng mang dài nhất {$travel} ms) trong bước {$span} ms (số nguồn)", 'sửa thời gian bước hoặc chỗ tập kết chi tiết.', ['arm_floor_m' => round($arm, 4), 'walk_mps' => Moto3DBehaviorCompiler::WALK_MAX_MPS, 'carry_mps' => $speed, 'approach_ms' => $approach, 'travel_ms' => $travel, 'sources' => array_values(array_unique($sources)), 'basis' => ['step_ms' => 'source', 'support' => 'source', 'arm_floor_m' => 'engine_limit', 'walk_mps' => 'animation_policy', 'carry_mps' => 'animation_policy', 'stage_ms' => 'animation_policy']], ['pick_m' => round($toPick, 4), 'carry_m' => round($toMount, 4), 'walk_ms' => $walkMs, 'carry_ms' => $carryMs, 'check' => $error], $binding, $row['behavior']);
    }

    /** @return float engine limit: the farthest floor distance from its root at which a standing person's wrist can be in any working pose (the horizontal offset of the shoulder of Moto3DBehaviorCompiler, the arm and the reach slack), in metres */
    public static function armFloor(float $h = Moto3DBehaviorCompiler::HEIGHT_M): float
    {
        $body = Moto3DBehaviorCompiler::BODY;
        $most = 0.0;

        foreach (Moto3DBehaviorCompiler::POSES as [$pelvis, $pitch]) {
            $forward = $pelvis[2] * $h + $body['spine_length'] * $h * sin(deg2rad(0.4 * $pitch)) + $body['shoulder_rise'] * $h * sin(deg2rad($pitch));
            $most = max($most, hypot($body['shoulder_half_width'] * $h, $forward));
        }

        return $most + ($body['upper_arm'] + $body['lower_arm']) * $h + Moto3DBehaviorCompiler::REACH_SLACK_M;
    }

    /**
     * A lift between two set objects whose footprints the sources fix: the load travels at least the gap between the
     * footprints, at the carry limit of the binding, inside the share of the operate stage the compiler carries in
     * (LIFT_CARRY_SHARE of the longest operate stage the step allows). Proven when that is too short.
     *
     * @param  list<string>  $pointers
     * @return ?array<string, mixed>
     */
    private static function provenTransfer(array $s, array $row, array $error, array $pointers): ?array
    {
        $binding = $row['binding'];
        $solids = array_column(array_map(static fn (array $solid): array => self::solidBox($solid), $s['zone']['components']), null, 'id');
        $from = $solids[$binding['objects']['from'] ?? ''] ?? null;
        $to = $solids[$binding['objects']['to'] ?? ''] ?? null;

        if ($from === null || $to === null) {
            return null;
        }

        $gap = self::boxesOverlap($from, $to) ? 0.0 : min([...array_map(static fn (array $corner): float => self::pointBox($corner, $to), self::corners($from)), ...array_map(static fn (array $corner): float => self::pointBox($corner, $from), self::corners($to))]);
        $speed = (float) (Moto3DBehaviorCatalog::parameters($row['behavior'], (array) $binding['parameters'])['max_carry_speed_mps'] ?? 1.2);
        $window = (int) floor(self::LIFT_CARRY_SHARE * self::longestStage($row['behavior'], $binding, 'operate'));
        $need = (int) ceil($gap / max(1e-9, $speed) * 1000);

        if ($need <= $window) {
            return null;
        }

        $location = (string) ($s['plan']['environment']['instance']['location_id'] ?? '');
        $pointers = [...$pointers, "/locations/{$location}/set_design/objects/".substr((string) $binding['objects']['from'], 7).'/footprint', "/locations/{$location}/set_design/objects/".substr((string) $binding['objects']['to'], 7).'/footprint'];

        return self::proof($s, $error['path'], "{$binding['binding_id']}: hai chỗ đỡ {$binding['objects']['from']} và {$binding['objects']['to']} (footprint nguồn) cách nhau ít nhất ".round($gap, 3)." m; mang ở {$speed} m/s cần {$need} ms, phần mang của chặng thao tác dài nhất {$window} ms", 'sửa thời gian bước hoặc bố cục địa điểm.', ['max_mps' => $speed, 'window_ms' => $window, 'sources' => $pointers, 'basis' => ['step_ms' => 'source', 'footprints' => 'source', 'max_mps' => 'animation_policy', 'carry_share' => 'animation_policy']], ['gap_m' => round($gap, 4), 'need_ms' => $need, 'check' => $error], $binding, $row['behavior']);
    }

    /** @return float the floor distance from a point to a floor box (0 inside) */
    private static function pointBox(array $point, array $box): float
    {
        $local = Moto3DCoordinates::rotateByHeading(self::sub([$point[0], 0.0, $point[2]], [$box['centre'][0], 0.0, $box['centre'][2]]), -$box['heading']);

        return hypot(max(0.0, abs($local[0]) - $box['half'][0]), max(0.0, abs($local[2]) - $box['half'][1]));
    }

    /** @return array<string, mixed> the plan with a vehicle placement */
    private static function withVehicle(array $plan, array $vehicle): array
    {
        $plan['vehicle']['position'] = $vehicle['position_fixed'] ? $vehicle['position'] : self::round6($vehicle['position']);
        $plan['vehicle']['heading_deg'] = round(Moto3DCoordinates::normalizeDeg((float) $vehicle['heading']), 4);

        return $plan;
    }

    /**
     * The world destination of a stand a binding slides with no destination given: along the longer side of its
     * footprint toward the nearest route zone of the set (else toward the middle of the floor), by SLIDE_SHARE of what
     * the longest operate stage of the binding allows at the speed limit of the behavior, at most the length of that side.
     *
     * @return ?list<float>
     */
    private static function standSlide(array $s, array $binding): ?array
    {
        $ref = (string) ($binding['objects']['stand'] ?? '');
        $component = null;

        foreach ((array) ($s['plan']['environment']['instance']['components'] ?? []) as $row) {
            if ('object:'.$row['id'] === $ref) {
                $component = $row;
            }
        }

        if ($component === null) {
            return null;
        }

        $position = self::vec($component['position']);
        $size = self::vec($component['size']);
        $along = Moto3DCoordinates::rotateByHeading($size[0] >= $size[2] ? [1.0, 0.0, 0.0] : [0.0, 0.0, 1.0], (float) ($component['heading_deg'] ?? 0));
        $behavior = (array) Moto3DBehaviorCatalog::behavior('pull_stand');
        $speed = (float) (Moto3DBehaviorCatalog::parameters($behavior, (array) ($binding['parameters'] ?? []))['max_speed_mps'] ?? 1.0);
        $read = Moto3DBehaviorCatalog::readStage(Moto3DBehaviorCatalog::results($behavior, ['objects' => (array) $binding['objects'], 'parameters' => Moto3DBehaviorCatalog::parameters($behavior, (array) ($binding['parameters'] ?? []))]), $behavior);
        $operate = array_column(Moto3DBehaviorCatalog::allocate($behavior, (int) $binding['start_ms'], (int) $binding['end_ms'], $read, 6 * 1000 / Moto3DShotDraft::FPS)['segments'], null, 'stage')['operate'] ?? ['start_ms' => 0, 'end_ms' => 0];
        $length = min(max($size[0], $size[2]), round(self::SLIDE_SHARE * ($operate['end_ms'] - $operate['start_ms']) / 1000 * $speed, 3));
        $routes = array_values(array_filter((array) ($s['instance_zones']['routes'] ?? []), 'is_array'));
        $goal = $routes === [] ? ($s['zone']['floor']['origin'] ?? $position) : [(float) $routes[0]['center'][0], 0.0, (float) $routes[0]['center'][1]];

        foreach ($routes as $route) {
            if (hypot($route['center'][0] - $position[0], $route['center'][1] - $position[2]) < hypot($goal[0] - $position[0], $goal[2] - $position[2])) {
                $goal = [(float) $route['center'][0], 0.0, (float) $route['center'][1]];
            }
        }

        $sign = ($goal[0] - $position[0]) * $along[0] + ($goal[2] - $position[2]) * $along[2] >= 0 ? 1.0 : -1.0;

        return self::round6([$position[0] + $along[0] * $sign * $length, $position[1], $position[2] + $along[2] * $sign * $length]);
    }

    /**
     * Parts the draft puts off the motorcycle (parent world) without a position: where continuity_in leaves them; on the
     * support a binding works them on (sew_stitch support); else, for a part the shot holds as waiting to be installed
     * (held_parts status awaiting_install or continuity_start.detached_parts), on a table or shelf of the staging zone of
     * the set (a zone of kind staging: where the sources stage parts), the one nearest to where it is mounted; else on the
     * top of the set object a part can rest on (a table, a shelf) nearest to where it is mounted; else on the floor beside
     * the vehicle. On a top: at the point of it nearest the mount (inset by half the part, at least PART_GAP_M / 2), parts
     * on the same top kept their extents and PART_GAP_M apart along its longer side. The bottom of the part's extent rests
     * on the top. A part on a staging support is recorded with the source fields that put it there (sourced).
     *
     * @return array{0: array<string, mixed>, 1: list<string>, 2: array<string, array{support: string, sources: list<string>}>} the plan, the parts placed, and those of them a source put on their support
     */
    private static function placeParts(array $s, array $plan, array $vehicle): array
    {
        $placed = [];
        $sourced = [];
        $used = [];
        $staged = self::stagedParts($s);
        $staging = self::stagingSupports($s, $plan);
        $components = array_column((array) ($plan['environment']['instance']['components'] ?? []), null, 'id');
        $continued = [];

        foreach ((array) ($s['continuity']['parts'] ?? []) as $row) {
            if (is_array($row) && is_string($row['part_id'] ?? null) && Moto3DStructure::vec3($row['position'] ?? null)) {
                $continued[$row['part_id']] = $row;
            }
        }

        foreach ((array) $plan['initial_state']['parts'] as $k => $row) {
            if (($row['parent'] ?? null) !== 'world' || Moto3DStructure::vec3($row['position'] ?? null)) {
                continue;
            }

            $id = (string) $row['part_id'];

            if (isset($continued[$id]) && ($continued[$id]['parent'] ?? 'world') === 'world') {
                $plan['initial_state']['parts'][$k]['position'] = self::round6(self::vec($continued[$id]['position']));
                $placed[] = $id;

                continue;
            }

            $box = $s['parts'][$id]['box'] ?? null;
            $lift = $box === null ? 0.0 : (float) ($s['parts'][$id]['part']['transform']['position'][1] ?? 0) - $box['min'][1];
            $rest = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading(self::vec($s['parts'][$id]['part']['transform']['position'] ?? [0, 0, 0]), $vehicle['heading']));
            $support = null;

            foreach ($s['rows'] as $binding) {
                if ($binding['behavior']['id'] === 'sew_stitch' && ($binding['binding']['objects']['target'] ?? null) === "part:{$id}" && is_string($binding['binding']['objects']['support'] ?? null)) {
                    $support = $components[substr($binding['binding']['objects']['support'], 7)] ?? null;
                }
            }

            $pool = $support === null && isset($staged[$id]) && $staging !== [] ? $staging : null;

            if ($support === null) {
                $nearest = null;

                foreach ($pool ?? array_values(array_filter($components, static fn (array $component): bool => in_array($component['type'] ?? null, ['table', 'shelf'], true))) as $component) {
                    $d = hypot((float) $component['position'][0] - $rest[0], (float) $component['position'][2] - $rest[2]);

                    if ($nearest === null || $d < $nearest[0]) {
                        $nearest = [$d, $component];
                    }
                }

                $support = $nearest[1] ?? null;
            }

            if ($support === null) {
                $plan['initial_state']['parts'][$k]['position'] = self::round6([$rest[0], $lift, $rest[2]]);
                $placed[] = $id;

                continue;
            }

            $size = self::vec($support['size']);
            $heading = (float) ($support['heading_deg'] ?? 0);
            $along = Moto3DCoordinates::rotateByHeading($size[0] >= $size[2] ? [1.0, 0.0, 0.0] : [0.0, 0.0, 1.0], $heading);
            $across = [-$along[2], 0.0, $along[0]];
            $centre = self::vec($support['position']);
            $own = $box === null ? self::PART_GAP_M / 2 : max(self::PART_GAP_M / 2, max($box['size'][0], $box['size'][2]) / 2);
            $limit = max(0.0, max($size[0], $size[2]) / 2 - $own);
            $side = max(0.0, min($size[0], $size[2]) / 2 - min($own, min($size[0], $size[2]) / 2));
            $toward = self::sub($rest, $centre);
            $want = max(-$limit, min($limit, $toward[0] * $along[0] + $toward[2] * $along[2]));
            $offset = $want;

            foreach (self::spreadOffsets($want, $limit, $used[$support['id']] ?? [], $own) as $free) {
                $offset = $free;

                break;
            }

            $used[$support['id']][] = ['at' => $offset, 'half' => $own];
            $cross = max(-$side, min($side, $toward[0] * $across[0] + $toward[2] * $across[2]));
            $plan['initial_state']['parts'][$k]['position'] = self::round6([$centre[0] + $along[0] * $offset + $across[0] * $cross, $centre[1] + $size[1] + $lift, $centre[2] + $along[2] * $offset + $across[2] * $cross]);
            $placed[] = $id;

            if ($pool !== null) {
                $sourced[$id] = ['support' => 'object:'.$support['id'], 'sources' => [...$staged[$id], ...self::stagingPointers($s, (string) $support['id'])]];
            }
        }

        return [$plan, $placed, $sourced];
    }

    /**
     * @param  list<array{at: float, half: float}>  $taken  the parts already on the top, by their offset along its longer side
     * @return list<float> the offsets along the longer side of a top a part of a half extent may take, nearest the one it wants first (PART_GAP_M steps), none closer to a part already there than their half extents and PART_GAP_M apart, inside the limit
     */
    private static function spreadOffsets(float $want, float $limit, array $taken, float $half): array
    {
        $out = [];

        for ($k = 0; $k <= (int) ceil(2 * $limit / self::PART_GAP_M) + 1; $k++) {
            foreach ($k === 0 ? [0.0] : [-$k * self::PART_GAP_M, $k * self::PART_GAP_M] as $step) {
                $at = $want + $step;

                if ($at < -$limit - 1e-9 || $at > $limit + 1e-9) {
                    continue;
                }

                $clear = array_filter($taken, static fn (array $other): bool => abs($other['at'] - $at) < $other['half'] + $half - 1e-9) === [];

                if ($clear) {
                    $out[] = round($at, 6);
                }
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> the parts the shot holds as waiting to be installed at its first frame (held_parts status awaiting_install, continuity_start.detached_parts status awaiting_install), with the pointers of those fields */
    private static function stagedParts(array $s): array
    {
        $shotId = (string) ($s['shot']['id'] ?? '');
        $out = [];

        foreach ((array) ($s['shot']['held_parts'] ?? []) as $part => $row) {
            if (is_array($row) && ($row['location'] ?? null) === 'off_motorcycle' && ($row['status'] ?? null) === 'awaiting_install') {
                $out[(string) $part][] = "/shots/{$shotId}/held_parts/{$part}";
            }
        }

        foreach ((array) ($s['shot']['continuity_start']['detached_parts'] ?? []) as $index => $row) {
            if (is_array($row) && is_string($row['part'] ?? null) && ($row['status'] ?? null) === 'awaiting_install') {
                $out[$row['part']][] = "/shots/{$shotId}/continuity_start/detached_parts/{$index}";
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> the tables and shelves of the set whose middle stands in a zone of kind staging */
    private static function stagingSupports(array $s, array $plan): array
    {
        $zones = array_values(array_filter((array) ($s['instance_zones']['subject'] ?? []), static fn (mixed $zone): bool => is_array($zone) && ($zone['kind'] ?? null) === 'staging'));

        return array_values(array_filter((array) ($plan['environment']['instance']['components'] ?? []), static fn (array $component): bool => in_array($component['type'] ?? null, ['table', 'shelf'], true) && self::zoneAt($zones, self::vec($component['position'])) !== null));
    }

    /** @return list<string> the pointers of the location that make a set object a staging support: the zone of kind staging it stands in and its footprint */
    private static function stagingPointers(array $s, string $objectId): array
    {
        $location = (string) ($s['location']['id'] ?? '');
        $out = [];

        foreach ((array) ($s['location']['zones'] ?? []) as $index => $zone) {
            if (is_array($zone) && ($zone['kind'] ?? null) === 'staging') {
                $out[] = "/locations/{$location}/zones/{$index}/kind";
            }
        }

        foreach ((array) ($s['location']['set_design']['objects'] ?? []) as $index => $object) {
            if (is_array($object) && ($object['id'] ?? null) === $objectId) {
                $out[] = "/locations/{$location}/set_design/objects/{$index}/footprint";
            }
        }

        return $out;
    }

    /**
     * Props the planner listed without a position: in a hand at its grip (the catalogue point of kind grip, mirrored to
     * the wrist), on a set object at the middle of its top, on the vehicle or a part at the origin of that frame.
     *
     * @return array<string, mixed>
     */
    private static function placeResources(array $s, array $execution, array $plan): array
    {
        $fed = [];

        foreach ($s['rows'] as $row) {
            if ($row['behavior']['id'] === 'roll_sheet') {
                foreach (['rollers', 'sheet'] as $role) {
                    if (is_string($row['binding']['objects'][$role] ?? null)) {
                        $fed[$row['binding']['objects'][$role]] = ['machine' => (string) ($row['binding']['objects']['machine'] ?? ''), 'rollers' => (string) ($row['binding']['objects']['rollers'] ?? '')];
                    }
                }
            }
        }

        foreach ((array) ($execution['resources'] ?? []) as $k => $resource) {
            if (Moto3DStructure::vec3($resource['position'] ?? null)) {
                continue;
            }

            $parent = (string) ($resource['parent_at_start'] ?? 'world');
            $position = [0.0, 0.0, 0.0];

            if (str_starts_with($parent, 'object:')) {
                foreach ((array) ($plan['environment']['instance']['components'] ?? []) as $component) {
                    if ('object:'.$component['id'] === $parent) {
                        $position = [0.0, (float) $component['size'][1], 0.0];

                        if (($fed[$resource['id']]['machine'] ?? null) === $parent && Moto3DPropCatalog::component((string) $component['type']) !== null) {
                            $position = self::feedPoint($component, (string) ($fed[$resource['id']]['rollers'] ?? ''), $execution) ?? $position;
                        }
                    }
                }
            } elseif (str_starts_with($parent, 'hand:')) {
                $grip = null;

                foreach (Moto3DPropCatalog::propPoints((string) ($resource['prop_id'] ?? ''), (float) ($resource['scale'] ?? 1)) as $point) {
                    if (($point['kind'] ?? null) === 'grip' && $grip === null) {
                        $grip = self::vec($point['position'] ?? [0, 0, 0]);
                    }
                }

                $position = $grip === null ? [0.0, 0.0, 0.0] : self::scale($grip, -1.0);
            }

            $execution['resources'][$k]['position'] = self::round6($position);
            $execution['resources'][$k]['rotation_deg'] ??= [0, 0, 0];
        }

        return $execution;
    }

    /**
     * @return ?list<float> where the rollers of a machine a sheet is fed through sit on it, in its frame, and the sheet with them: the point of its component of kind surface (the face the work is done at, Moto3DPropCatalog::componentPoints()), out along its normal by half the depth of the rollers so they stand in front of it; null when the component has none
     */
    private static function feedPoint(array $component, string $rollers, array $execution): ?array
    {
        $prop = null;

        foreach ((array) ($execution['resources'] ?? []) as $resource) {
            if (($resource['id'] ?? null) === $rollers) {
                $prop = Moto3DPropCatalog::prop((string) ($resource['prop_id'] ?? ''));
            }
        }

        foreach (Moto3DPropCatalog::componentPoints((string) $component['type'], self::vec($component['size'])) as $point) {
            if (($point['kind'] ?? null) === 'surface' && is_array($point['normal'] ?? null)) {
                return self::add(self::vec($point['position']), self::scale(self::vec($point['normal']), (float) ($prop['size_m'][2] ?? 0.0) / 2));
            }
        }

        return null;
    }

    /** @return list<float> a free floor point for a person with no stance: beside the vehicle on the side of the first camera zone, in a work zone when one is there */
    private static function parking(array $s, array $vehicle, string $person): array
    {
        $boxes = self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']);

        for ($ring = 1; $ring <= 6; $ring++) {
            for ($k = 0; $k < 16; $k++) {
                $direction = Moto3DCoordinates::azimuthToDirection($k * 22.5);
                $point = [$vehicle['position'][0] + $direction[0] * 0.5 * $ring, 0.0, $vehicle['position'][2] + $direction[2] * 0.5 * $ring];

                if (self::blocked($s, $boxes, $point, self::BODY_RADIUS_M) === null) {
                    return self::round6($point);
                }
            }
        }

        return [$vehicle['position'][0], 0.0, $vehicle['position'][2]];
    }

    /**
     * @param  list<array<string, mixed>>  $boxes  vehicleBoxes()
     * @return ?string what a floor circle at a point runs into: the floor edge or a wall, a part of the vehicle, a set object, an obstacle zone; null when clear
     */
    private static function blocked(array $s, array $boxes, array $point, float $radius): ?string
    {
        $probe = [$point[0], 0.05, $point[2]];

        foreach (Moto3DCameraCheck::margins($probe, ['floor' => $s['zone']['floor'], 'walls' => $s['zone']['walls'], 'ceiling_m' => null, 'camera_zones' => [], 'obstacle_zones' => $s['zone']['obstacle_zones'], 'components' => []]) as $margin) {
            if (in_array($margin['reason'], ['floor', 'wall'], true) && $margin['margin_m'] < $radius || $margin['reason'] === 'obstacle_zone' && $margin['margin_m'] < 0) {
                return $margin['reason'].':'.$margin['ref'];
            }
        }

        foreach ($boxes as $box) {
            if (self::circleBox($point, $radius, $box)) {
                return 'vehicle:'.$box['id'];
            }
        }

        foreach ($s['zone']['components'] as $solid) {
            if (self::circleBox($point, $radius, self::solidBox($solid))) {
                return $solid['ref'];
            }
        }

        return null;
    }

    /**
     * Whether the straight walk between two roots keeps the whole volume it sweeps clear of the vehicle and the set
     * objects: the body of the person (BODY_RADIUS_M around the root, from the floor to the head) against every one of
     * them, and, on a carry (carried()), the object carried as well (held at Moto3DBehaviorCompiler::CARRY_AT in front of
     * the root: a circle of the hold distance plus half its floor extent, over the heights it spans) against every one
     * whose heights it meets, except the place it is taken from and the place it is brought to.
     *
     * @param  ?array{radius: float, band: array{0: float, 1: float}, to_vehicle: bool, to: ?string}  $carry
     */
    private static function walkingSolids(array $s): array
    {
        $solids = array_map(static fn (array $solid): array => self::solidBox($solid), $s['zone']['components']);
        foreach ($s['zone']['walls'] ?? [] as $wall) {
            $solids[] = ['id' => 'wall:'.$wall['id'], 'centre' => $wall['origin'], 'half' => [$wall['half_length'], $wall['half_thickness']], 'heading' => $wall['heading_deg'], 'y' => [$wall['origin'][1], $wall['origin'][1] + $wall['height']]];
        }
        foreach ($s['zone']['obstacle_zones'] ?? [] as $zone) {
            $solids[] = ['id' => 'zone:'.$zone['id'], 'centre' => [($zone['min'][0] + $zone['max'][0]) / 2, 0.0, ($zone['min'][1] + $zone['max'][1]) / 2], 'half' => [($zone['max'][0] - $zone['min'][0]) / 2, ($zone['max'][1] - $zone['min'][1]) / 2], 'heading' => 0.0, 'y' => [0.0, INF]];
        }

        return $solids;
    }

    /** @return bool whether the full body and carried load clear the set, walls and prohibited zones on a segment */
    private static function lineClear(array $s, array $boxes, array $from, array $to, ?array $carry = null): bool
    {
        $solids = self::walkingSolids($s);

        if (! self::sweepClear($from, $to, [...$boxes, ...$solids], self::BODY_RADIUS_M, [0.0, self::tallest($s)])) {
            return false;
        }

        if ($carry === null) {
            return true;
        }

        $kept = [];
        $types = [];

        foreach ((array) ($s['plan']['environment']['instance']['components'] ?? []) as $component) {
            $types['object:'.$component['id']] = $component['type'] ?? null;
        }

        foreach ($solids as $solid) {
            $taken = in_array($types[$solid['id']] ?? null, self::CARRY_FROM, true) && self::pointBox($from, $solid) <= $carry['radius'];

            if ($solid['id'] !== $carry['to'] && ! $taken) {
                $kept[] = $solid;
            }
        }

        return self::sweepClear($from, $to, $carry['to_vehicle'] ? $kept : [...$boxes, ...$kept], $carry['radius'], $carry['band']);
    }

    /** @return ?list<list<float>> a shortest deterministic floor path, tested with the same body/load sweep as the layout solver; null means no route was found, never permission to cross an obstacle */
    public static function walkPath(array $plan, array $model, array $from, array $to, ?array $carry = null): ?array
    {
        $parts = [];
        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (is_array($part['extent_mm'] ?? null)) {
                $parts[$part['part_id']] = ['box' => Moto3DCoordinates::extentToThreeBox($part['extent_mm'], (float) ($model['coordinate']['x_anchor_mm'] ?? 0)), 'built' => ($part['present'] ?? true) !== false];
            }
        }
        $s = ['plan' => $plan, 'parts' => $parts, 'zone' => Moto3DCameraCheck::zone($plan)];
        $boxes = self::vehicleBoxes($s, self::vec($plan['vehicle']['position'] ?? [0, 0, 0]), (float) ($plan['vehicle']['heading_deg'] ?? 0));
        return self::route($s, $boxes, $from, $to, $carry, true);
    }

    /** @return float metres along a polyline */
    private static function pathLength(array $path): float
    {
        $length = 0.0;
        for ($i = 1; $i < count($path); $i++) { $length += self::distance($path[$i - 1], $path[$i]); }
        return $length;
    }

    /** @return ?list<list<float>> visibility graph around expanded obstacle corners, bounded to 258 nodes; no random sampling or source placement changes */
    private static function route(array $s, array $boxes, array $from, array $to, ?array $carry, bool $navigationFallback = false): ?array
    {
        if (self::distance($from, $to) < Moto3DBehaviorCompiler::SAME_M) return [$from, $to];
        if (self::blocked($s, $boxes, $from, self::BODY_RADIUS_M) !== null || self::blocked($s, $boxes, $to, self::BODY_RADIUS_M) !== null) return null;
        if (self::lineClear($s, $boxes, $from, $to, $carry)) return [$from, $to];
        $solids = [...$boxes, ...self::walkingSolids($s)];
        $radius = max(self::BODY_RADIUS_M, (float) ($carry['radius'] ?? 0)) + 0.01;
        $nodes = [$from, $to];
        foreach (array_slice($solids, 0, 64) as $box) {
            foreach ([-1, 1] as $x) foreach ([-1, 1] as $z) {
                $offset = Moto3DCoordinates::rotateByHeading([$x * ($box['half'][0] + $radius), 0.0, $z * ($box['half'][1] + $radius)], (float) $box['heading']);
                $point = [$box['centre'][0] + $offset[0], $from[1], $box['centre'][2] + $offset[2]];
                if (self::blocked($s, $boxes, $point, self::BODY_RADIUS_M) === null) $nodes[] = $point;
            }
        }
        $distance = [0 => 0.0];
        $previous = [];
        $done = [];
        while (true) {
            $at = null;
            foreach ($distance as $index => $length) {
                if (! isset($done[$index]) && ($at === null || $length < $distance[$at])) $at = $index;
            }
            if ($at === null) {
                if (! $navigationFallback) return null;
                $path = Moto3DNavigation::route($s['plan'], $solids, $from, $to, $radius);
                if ($path === null) return null;
                foreach ($path as $index => $point) {
                    if ($index > 0 && ! self::lineClear($s, $boxes, $path[$index - 1], $point, $carry)) return null;
                }
                return $path;
            }
            if ($at === 1) break;
            $done[$at] = true;
            foreach ($nodes as $next => $point) {
                if ($next === $at || isset($done[$next]) || ! self::lineClear($s, $boxes, $nodes[$at], $point, $carry)) continue;
                $length = $distance[$at] + self::distance($nodes[$at], $point);
                if ($length < ($distance[$next] ?? INF)) { $distance[$next] = $length; $previous[$next] = $at; }
            }
        }
        $indices = [1];
        while (end($indices) !== 0) $indices[] = $previous[end($indices)];
        return array_map(static fn (int $index): array => self::round6($nodes[$index]), array_reverse($indices));
    }

    /**
     * Whether a volume swept along a straight floor segment stays clear of floor boxes: a vertical cylinder of a radius
     * around the segment, over a band of heights, against each box whose heights meet the band (separation within
     * SWEEP_EPS_M counts as touching, not as overlap).
     *
     * @param  list<float>  $from
     * @param  list<float>  $to
     * @param  list<array{id: string, centre: list<float>, half: array{0: float, 1: float}, heading: float, y: array{0: float, 1: float}}>  $boxes
     * @param  array{0: float, 1: float}  $band  the lowest and highest height the swept volume fills
     */
    public static function sweepClear(array $from, array $to, array $boxes, float $radius, array $band): bool
    {
        foreach ($boxes as $box) {
            if ($box['y'][1] <= $band[0] || $box['y'][0] >= $band[1]) {
                continue;
            }

            if (self::segmentBox($from, $to, $box, max(0.0, $radius - self::SWEEP_EPS_M))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return ?array{radius: float, band: array{0: float, 1: float}, to_vehicle: bool, to: ?string} the volume a binding carries on its walk: the parts a carry behavior brings (CARRIES; part and part_2 side by side, their floor extents added), held at Moto3DBehaviorCompiler::CARRY_AT; null when it carries nothing
     */
    private static function carried(array $s, array $row): ?array
    {
        if (! in_array($row['behavior']['id'], self::CARRIES, true)) {
            return null;
        }

        $extent = 0.0;
        $height = 0.0;

        $resources = array_column(array_values(array_filter((array) ($s['execution']['resources'] ?? []), 'is_array')), null, 'id');

        foreach (['part', 'part_2'] as $role) {
            $ref = $row['binding']['objects'][$role] ?? null;
            $box = is_string($ref) && str_starts_with($ref, 'part:') ? ($s['parts'][substr($ref, 5)]['box'] ?? null) : null;

            if ($box === null && is_string($ref) && isset($resources[$ref])) {
                $size = Moto3DPropCatalog::prop((string) ($resources[$ref]['prop_id'] ?? ''))['size_m'] ?? null;
                $scale = (float) ($resources[$ref]['scale'] ?? 1.0);
                $box = is_array($size) && count($size) === 3 ? ['size' => array_map(static fn (mixed $v): float => (float) $v * $scale, array_values($size))] : null;
            }

            if ($box !== null) {
                $extent += max($box['size'][0], $box['size'][2]);
                $height = max($height, $box['size'][1]);
            }
        }

        if ($extent <= 0.0) {
            return null;
        }

        $mount = $row['binding']['objects']['mount'] ?? null;
        if (is_string($mount) && str_starts_with($mount, 'point:')) {
            $points = array_column((array) ($s['execution']['interaction_points'] ?? []), null, 'id');
            $mount = $points[$mount]['frame'] ?? $mount;
        }

        return self::carrySweep($extent, $height) + ['to_vehicle' => ! (is_string($mount) && str_starts_with($mount, 'object:')), 'to' => is_string($mount) && str_starts_with($mount, 'object:') ? $mount : null];
    }

    /**
     * @return array{radius: float, band: array{0: float, 1: float}} the floor radius around the root and the heights an object of a floor extent and a height fills while it is carried at Moto3DBehaviorCompiler::CARRY_AT (the hold distance in front of the root plus half the extent, at least the body)
     */
    public static function carrySweep(float $extent, float $height): array
    {
        $hold = Moto3DBehaviorCompiler::CARRY_AT;
        $h = Moto3DBehaviorCompiler::HEIGHT_M;

        return ['radius' => round(max(self::BODY_RADIUS_M, $hold[2] * $h + $extent / 2), 6), 'band' => [round($hold[1] * $h - $height / 2, 6), round($hold[1] * $h + $height / 2, 6)]];
    }

    /**
     * @return list<array{id: string, centre: list<float>, half: array{0: float, 1: float}, heading: float, y: array{0: float, 1: float}}> the floor boxes of the built parts of the vehicle at a placement
     */
    private static function vehicleBoxes(array $s, array $position, float $heading): array
    {
        $out = [];

        if (($s['plan']['vehicle']['presentation'] ?? 'physical') !== 'physical') {
            return [];
        }

        foreach ($s['parts'] as $id => $row) {
            if ($row['box'] === null || ! $row['built']) {
                continue;
            }

            $state = array_column((array) ($s['plan']['initial_state']['parts'] ?? []), null, 'part_id')[$id] ?? null;

            if ($state !== null && (($state['parent'] ?? 'vehicle') !== 'vehicle' || ($state['visible'] ?? true) === false)) {
                continue;
            }

            $centre = self::add($position, Moto3DCoordinates::rotateByHeading($row['box']['center'], $heading));
            $out[] = ['id' => (string) $id, 'centre' => $centre, 'half' => [$row['box']['size'][0] / 2, $row['box']['size'][2] / 2], 'heading' => $heading, 'y' => [$position[1] + $row['box']['min'][1], $position[1] + $row['box']['max'][1]]];
        }

        return $out;
    }

    /** @return array{id: string, centre: list<float>, half: array{0: float, 1: float}, heading: float, y: array{0: float, 1: float}} a set object as a floor box */
    private static function solidBox(array $solid): array
    {
        return ['id' => $solid['ref'], 'centre' => $solid['position'], 'half' => [$solid['size'][0] / 2, $solid['size'][2] / 2], 'heading' => $solid['heading_deg'], 'y' => [$solid['position'][1], $solid['position'][1] + $solid['size'][1]]];
    }

    /** @return array{center: list<float>, size: list<float>} the union of the rest boxes of the built parts, in the vehicle frame */
    private static function restBox(array $s): array
    {
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];

        foreach ($s['parts'] as $row) {
            if ($row['box'] === null || ! $row['built']) {
                continue;
            }

            for ($k = 0; $k < 3; $k++) {
                $min[$k] = min($min[$k], $row['box']['min'][$k]);
                $max[$k] = max($max[$k], $row['box']['max'][$k]);
            }
        }

        if (! is_finite($min[0])) {
            return ['center' => [0.0, 0.5, 0.0], 'size' => [0.0, 0.0, 0.0]];
        }

        return ['center' => [($min[0] + $max[0]) / 2, ($min[1] + $max[1]) / 2, ($min[2] + $max[2]) / 2], 'size' => [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]]];
    }

    /** @return float the least margin of the vehicle boxes inside the floor (negative: out) */
    private static function floorMargin(array $s, array $boxes): float
    {
        $least = INF;

        foreach ($boxes as $box) {
            foreach (self::corners($box) as $corner) {
                foreach (Moto3DCameraCheck::margins([$corner[0], 0.05, $corner[2]], ['floor' => $s['zone']['floor'], 'walls' => $s['zone']['walls'], 'ceiling_m' => null, 'camera_zones' => [], 'obstacle_zones' => [], 'components' => []]) as $margin) {
                    if (in_array($margin['reason'], ['floor', 'wall'], true)) {
                        $least = min($least, $margin['margin_m']);
                    }
                }
            }
        }

        return is_finite($least) ? $least : 0.0;
    }

    /** @return float the least margin of the vehicle boxes inside a zone rectangle (negative: out) */
    private static function insideZone(array $boxes, array $zone): float
    {
        $least = INF;

        foreach ($boxes as $box) {
            foreach (self::corners($box) as $corner) {
                $least = min($least, $corner[0] - ($zone['center'][0] - $zone['size'][0] / 2), $zone['center'][0] + $zone['size'][0] / 2 - $corner[0], $corner[2] - ($zone['center'][1] - $zone['size'][1] / 2), $zone['center'][1] + $zone['size'][1] / 2 - $corner[2]);
            }
        }

        return is_finite($least) ? $least : 0.0;
    }

    /** @return list<list<float>> the four floor corners of a box */
    private static function corners(array $box): array
    {
        $out = [];

        foreach ([[1, 1], [1, -1], [-1, -1], [-1, 1]] as [$a, $b]) {
            $out[] = self::add($box['centre'], Moto3DCoordinates::rotateByHeading([$a * $box['half'][0], 0.0, $b * $box['half'][1]], $box['heading']));
        }

        return $out;
    }

    /** @return ?array<string, mixed> the zone whose rectangle holds a floor point */
    private static function zoneAt(array $zones, array $point): ?array
    {
        foreach ($zones as $zone) {
            if (abs($point[0] - $zone['center'][0]) <= $zone['size'][0] / 2 + 1e-9 && abs($point[2] - $zone['center'][1]) <= $zone['size'][1] / 2 + 1e-9) {
                return $zone;
            }
        }

        return null;
    }

    /** @return ?string the set object whose footprint holds a floor point (the support of a vehicle there) */
    private static function componentUnder(array $s, array $point): ?string
    {
        foreach ($s['zone']['components'] as $solid) {
            $local = Moto3DCoordinates::rotateByHeading(self::sub([$point[0], 0.0, $point[2]], [$solid['position'][0], 0.0, $solid['position'][2]]), -$solid['heading_deg']);

            if (abs($local[0]) <= $solid['size'][0] / 2 + 1e-9 && abs($local[2]) <= $solid['size'][2] / 2 + 1e-9) {
                return $solid['ref'];
            }
        }

        return null;
    }

    /** @return float the heading of a person at a stance facing its work point */
    private static function facing(array $stance, array $point, float $fallback): float
    {
        $d = [$point[0] - $stance[0], 0.0, $point[2] - $stance[2]];

        return round(hypot($d[0], $d[2]) < 1e-6 ? Moto3DCoordinates::normalizeDeg($fallback + 180) : Moto3DCoordinates::directionToAzimuth($d), 4);
    }

    /** @return bool whether a floor circle overlaps a floor box */
    private static function circleBox(array $point, float $radius, array $box): bool
    {
        $local = Moto3DCoordinates::rotateByHeading(self::sub([$point[0], 0.0, $point[2]], [$box['centre'][0], 0.0, $box['centre'][2]]), -$box['heading']);
        $dx = max(0.0, abs($local[0]) - $box['half'][0]);
        $dz = max(0.0, abs($local[2]) - $box['half'][1]);

        return $dx * $dx + $dz * $dz < $radius * $radius;
    }

    /** @return bool whether a floor segment comes within a distance of a floor box (the box grown by it, Liang–Barsky) */
    private static function segmentBox(array $from, array $to, array $box, float $grow): bool
    {
        $a = Moto3DCoordinates::rotateByHeading(self::sub([$from[0], 0.0, $from[2]], [$box['centre'][0], 0.0, $box['centre'][2]]), -$box['heading']);
        $b = Moto3DCoordinates::rotateByHeading(self::sub([$to[0], 0.0, $to[2]], [$box['centre'][0], 0.0, $box['centre'][2]]), -$box['heading']);
        $t0 = 0.0;
        $t1 = 1.0;

        foreach ([[0, $box['half'][0] + $grow], [2, $box['half'][1] + $grow]] as [$k, $half]) {
            $d = $b[$k] - $a[$k];

            foreach ([[-$d, $a[$k] + $half], [$d, $half - $a[$k]]] as [$p, $q]) {
                if (abs($p) < 1e-12) {
                    if ($q < 0) {
                        return false;
                    }

                    continue;
                }

                $r = $q / $p;

                if ($p < 0) {
                    $t0 = max($t0, $r);
                } else {
                    $t1 = min($t1, $r);
                }

                if ($t0 > $t1) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return bool whether two floor boxes overlap (separating axes) */
    private static function boxesOverlap(array $a, array $b): bool
    {
        foreach ([$a, $b] as $box) {
            foreach ([[1.0, 0.0, 0.0], [0.0, 0.0, 1.0]] as $axis) {
                $n = Moto3DCoordinates::rotateByHeading($axis, $box['heading']);
                $project = static function (array $other) use ($n): array {
                    $values = array_map(static fn (array $c): float => $c[0] * $n[0] + $c[2] * $n[2], self::corners($other));

                    return [min($values), max($values)];
                };
                [$a0, $a1] = $project($a);
                [$b0, $b1] = $project($b);

                if ($a1 <= $b0 + 1e-9 || $b1 <= $a0 + 1e-9) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  mixed  $expected
     * @param  mixed  $actual
     * @return array<string, mixed> a planner problem in the format of CONTRACT §4
     */
    private static function problem(array $s, string $code, string $path, string $message, mixed $expected = null, mixed $actual = null, ?array $binding = null): array
    {
        return Moto3DExecutionCheck::problem(['code' => $code, 'shot_id' => $s['plan']['shot_id'] ?? null, 'step_id' => $binding['step_id'] ?? null, 'actor' => $binding['actor'] ?? null, 'event_ids' => $binding['event_ids'] ?? [], 'binding_id' => $binding['binding_id'] ?? null, 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'message' => $message]);
    }

    /**
     * A proof that a binding cannot be performed as the sources time it, coded by the basis of its limits
     * (Moto3DShotPlanner::proofCode()): planner.policy_limit, with the behavior's policy version and the closing words of a
     * limit of ours, when one limit is an animation policy; planner.source_conflict, with the words that send the fix to
     * the sources, when every limit is a source number or an engine limit.
     *
     * @param  string  $message  what was proven, without its closing words
     * @param  string  $sourceFix  the closing words of a source conflict: what of the sources to change
     * @param  array<string, mixed>  $expected  the limits, with basis
     * @param  array<string, mixed>  $behavior  the catalogue entry of the binding
     * @return array<string, mixed>
     */
    private static function proof(array $s, string $path, string $message, string $sourceFix, array $expected, array $actual, array $binding, array $behavior): array
    {
        $code = Moto3DShotPlanner::proofCode((array) ($expected['basis'] ?? []));

        if ($code === 'planner.policy_limit') {
            return self::problem($s, $code, $path, $message.' — đây là giới hạn chính sách hoạt hình của ta (phiên bản '.Moto3DBehaviorCatalog::policyVersion($behavior).' của '.$behavior['id'].'), không phải bằng chứng nguồn sai.', $expected + ['policy' => ['behavior_id' => (string) $behavior['id'], 'policy_version' => Moto3DBehaviorCatalog::policyVersion($behavior)]], $actual, $binding);
        }

        return self::problem($s, $code, $path, $message.' — '.$sourceFix, $expected, $actual, $binding);
    }

    /** @return list<float> */
    private static function vec(mixed $value): array
    {
        $value = array_values((array) $value);

        return [(float) ($value[0] ?? 0), (float) ($value[1] ?? 0), (float) ($value[2] ?? 0)];
    }

    /** @return list<float> */
    private static function round6(array $v): array
    {
        return array_map(static fn (float|int $x): float => round((float) $x, 6) == 0 ? 0.0 : round((float) $x, 6), array_values($v));
    }

    /** @return list<float> */
    private static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    /** @return list<float> */
    private static function sub(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    /** @return list<float> */
    private static function scale(array $a, float $s): array
    {
        return [$a[0] * $s, $a[1] * $s, $a[2] * $s];
    }

    /** @return list<float> */
    private static function unit(array $a): array
    {
        $l = sqrt($a[0] ** 2 + $a[1] ** 2 + $a[2] ** 2);

        return $l < 1e-12 ? [0.0, 0.0, 1.0] : [$a[0] / $l, $a[1] / $l, $a[2] / $l];
    }

    private static function distance(array $a, array $b): float
    {
        return sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
    }

    private static function show(array $v): string
    {
        return '['.implode(', ', array_map(static fn (float|int $x): string => (string) round((float) $x, 3), $v)).']';
    }
}
