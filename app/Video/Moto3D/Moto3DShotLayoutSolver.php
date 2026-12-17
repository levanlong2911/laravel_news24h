<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

final class Moto3DShotLayoutSolver
{
    public const VERSION = 'moto-3d-layout-solver-v15';

    /** @var int the points per side of the grid of ends handoffEnd() tries across the range the next zone allows */
    public const HANDOFF_GRID = 5;

    /** @var array<string, string> each view of the vehicle a composition names (Moto3DFilmSet::subjectView()), as a message says it */
    public const VIEW_NAMES = ['side' => 'ngang thân (side-on)', 'front' => 'chính diện đầu xe', 'rear' => 'từ phía sau', 'front_left_quarter' => 'chéo 3/4 từ trước bên trái'];

    /** @var array{max_candidates: int, max_compiles: int, runtime_checks: int, keep: int} the search budget when the context gives none (config video.moto3d.planner.budget holds the same) */
    public const BUDGET = ['max_candidates' => 20000, 'max_compiles' => 16, 'runtime_checks' => 3, 'keep' => 6];

    public const BUDGET_GROUPS = ['layout' => 3000, 'stance' => 6000, 'pose' => 4000, 'visibility' => 5000, 'repair' => 2000];

    /** @var float animation policy: how far the floor footprint of a standing person reaches from its root, in metres */
    public const BODY_RADIUS_M = 0.15;

    /** @var float how much farther than that footprint the knees and the toes of a person who bends to its work reach on the side it faces, in metres (character-rig.js solveTwoBone: the knee poles ahead of the body) */
    public const KNEE_AHEAD_M = 0.07;

    /** @var float the highest top of a set object the knees still run into, as a share of the height of the person: a higher one stands over them, like a table over the legs of who works at it */
    public const KNEE_TOP_SHARE = 0.34;

    /** @var float how much a stance loses when the knees of the person would run into a low set object (kneesBlocked()): above the zone and distance terms of a stance, below a result hidden on every sample */
    public const KNEE_PENALTY = 2.0;

    /** @var float animation policy: the least distance between the roots of two people at the same time, in metres */
    public const PERSON_GAP_M = 0.45;

    /** @var int the step of the stance azimuths around a work point, in degrees */
    public const STANCE_STEP_DEG = 15;

    /** @var list<float> the stance distances tried first, as shares of the default distance of the behavior, in order */
    public const STANCE_SHARES = [1.0, 0.8, 0.6, 1.2];

    /** @var list<float> how far a person turns the body on the spot away from facing the point worked at, to both sides, in degrees: tried where facing it falls short of the work, hides something the source must show or turns a wanted face away, for a behavior whose pinned entry takes body_turn_deg */
    public const BODY_TURNS_DEG = [20.0, 40.0, 60.0];

    /** @var float how much a stance loses when its work is only in reach of a crouch while the source shows the person standing in the time of that work (composition.required, a region of kind pose): below what the source must show hidden on one sample of SIGHT_SAMPLES */
    public const CROUCH_PENALTY = 0.4;

    /** @var float how much a stance loses when the person who works there goes into a wall or a set object (bodyInSet()): more than a requirement of the source left unmet, as a camera can mend that and nothing mends a body in a wall */
    public const IN_SET_PENALTY = 2.0;

    /** @var float how far into the box of a set object the middle line of a body or an upper arm may go before the person counts as in it, in metres */
    public const IN_SET_M = 0.02;

    /** @var float how far a hand reaches past the end of its forearm (bodySolids()), in heights of the person */
    public const HAND_REACH = 0.08;

    /** @var float how far off the way a surface faces the shoulder of the hand that draws on it may lie, in degrees, seen from the middle of the stroke: past it the person stands level with that surface or behind it and the arm comes round its edge */
    public const DRAWN_FROM_MAX_DEG = 75.0;

    /** @var float the score a stance loses per degree the body is turned, so that of two stances as good the one that faces the work comes first */
    public const TURN_PENALTY = 0.005;

    /** @var float how far short of the work a stance that faces it may fall for a turned body to be tried on that place, in metres */
    public const TURN_SHORT_M = 0.5;

    /** @var int how many places of a binding are rated in full after the first pass: turned bodies (turnedStances()), and then the body as the camera check reads it (seenFirst()) */
    public const RATED_PLACES = 240;

    /** how finely seenFirst() looks around its best stances while the best one still hides what the source must show, falls short or turns a wanted face away: the steps of the azimuth, the distance, the turn of the body and the turn of a hand about the tool it draws with, around how many stances, how many times over */
    public const FINE_STANCE = ['azimuth_deg' => 5.0, 'distance_m' => 0.05, 'turn_deg' => 10.0, 'hand_turn_deg' => 15.0, 'around' => 4, 'rounds' => 3];

    /** @var float how far a wrist may bend for a hand turned about its tool, in degrees, from the forearm in line with the knuckles: short of the 70 to 80 degrees a wrist bends at the most */
    public const WRIST_BEND_MAX_DEG = 60.0;

    /** @var array<string, float> the radii of the capsules the camera check reads a body as, in heights of the person (camera-check.js frameSolids) */
    public const BODY_SOLIDS = ['torso' => 0.08, 'chest' => 0.075, 'neck' => 0.038, 'head' => 0.062, 'arm' => 0.03, 'forearm' => 0.025, 'leg' => 0.042, 'hand' => 0.0115];

    /** @var array<string, list<float>> where the trunk lies, in shares of the height (camera-check.js TRUNK): pelvis in the frame of the pelvis, every other point in the frame of the chest, [to the left, up, ahead], the two of a side of the chest given for the left one */
    public const TRUNK = ['pelvis' => [0.0, 0.0, 0.013], 'waist' => [0.0, 0.0, 0.035], 'rib' => [0.045, 0.04, 0.045], 'shoulder' => [0.055, 0.085, 0.045], 'neck' => [0.0, 0.12, 0.03]];

    /** @var array<string, float> where the joints of those capsules are, in heights of the person (character-rig.js characterDimensions): the hips of an upright person and the ankles over the floor, the neck and the middle of the head along the chest from the top of the spine */
    public const BODY_JOINTS = ['hip' => 0.522, 'ankle' => 0.039, 'neck' => 0.175, 'head' => 0.24];

    /** @var list<string> the postures of Moto3DBehaviorCompiler::POSES a person crouches in: the work of a binding is done crouched only where no lean reaches all of it */
    public const CROUCHES = ['crouch', 'deep_crouch'];

    /** @var list<float> where the wrist of a hand without work is beside a person who stands or leans, in heights of the person: how far out, up and ahead (character-rig.js poseTargets stand, timeline-evaluator.js freeHands) */
    public const FREE_HAND = [0.17, 0.47, 0.03];

    /** @var list<float> the same for a person who crouches (character-rig.js poseTargets crouch) */
    public const CROUCHED_HAND = [0.1, 0.325, 0.115];

    /** @var int how many times the depth of a working posture is halved to find the shallowest that reaches (bodySolids()) */
    public const DEPTH_STEPS = 5;

    /** @var float the height over the feet, in heights of the person, a hand on a fitted hold is pushed away from to find how deep the body bends for it (timeline-evaluator.js heldReachWrists) */
    public const HELD_REACH_FROM = 0.932;

    /** @var float how far past the point it holds the fingers of a hand that draws reach toward the tip of its tool, in heights of the person */
    public const FINGERS_AHEAD = 0.017;

    /** @var list<float> where a hand that draws is read, as shares of the way from its wrist to the end of its fingers */
    public const DRAWN_HAND_AT = [0.48, 0.68, 0.88];

    /** @var list<float> where the touch of a tool that draws is read, in metres from its tip along the two sides of the surface; TOUCH_OFF_M before that surface (camera-check.js contactElements) */
    public const TOUCH_SIDES_M = [-0.02, -0.01, 0.0, 0.01, 0.02];

    /** @var list<float> how far before the surface the points of that square are read, in metres */
    public const TOUCH_OFF_M = [0.0, 0.01, 0.02];

    /** @var float how far off, as a share, the body of bodySolids() reads a subject from the body the frames draw: what it hides counts from that much under the limit on, and is lost for sure that much over it */
    public const BODY_MARGIN = 0.07;

    /** @var float the least share a requirement of the source counts for once the bodies leave it fewer clear samples than it asks for: more than the posture, the turn and the distance of a stance weigh together, so a stance that meets it goes first */
    public const UNMET_SHARE = 0.5;

    /** @var array{m: float, turn_deg: float} how far a stance has to be from the ones the runtime check refused to be worth a check: nearer, the body hides the same */
    public const RETRY_APART = ['m' => 0.03, 'turn_deg' => 10.0];

    /** @var int at how many times of its window a subject is read against a body */
    public const SIGHT_SAMPLES = 6;

    /** @var list<float> the sides of a box under which the grid it is read on takes one point, then three, along them, in metres (finePoints()) */
    public const FINE_SIDES_M = [0.06, 0.3];

    /** @var list<string> the roles of a binding that name a thing worked on where it stands: a prop on a set object no binding of the shot names in another role stays there */
    public const WORKED_IN_PLACE = ['surface', 'target', 'contact', 'support', 'screen', 'socket', 'machine', 'switch'];

    /** @var int how many other stances the repair tries for one binding a check names */
    public const REPAIR_TRIES = 12;

    /** @var float engine limit: the floor distance from a root within which the arm of a leaning or crouching person reaches a wrist target (the rig arm 0.581 m with the lean of the pose), in metres; stances beyond it rank down */
    public const REACH_M = 0.7;

    /** @var float how close a wrist key of a binding comes to its twin in the other probe (stance azimuth 0 and 180, roots at least 0.5 m apart; the same hand, the key of the same order, else the nearest) to count as work that does not move with the stance: the wrist sits off the tool point by the grip and two hands straddle what they hold, both turning with the person, and the probes may time the stages differently; the middle of the two keys is taken, in metres */
    public const FIXED_KEY_M = 0.35;

    public const NUDGE_STEP_M = 0.05;

    public const NUDGE_MAX_M = 0.5;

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

    /** @var int how many rings PART_GAP_M apart the floor spot of a waiting part no top has room for is looked for in (4 m) */
    public const FLOOR_RINGS = 16;

    /** @var float the step of the open vehicle positions across a floor with no subject zone, in metres */
    public const FLOOR_STEP_M = 0.5;

    /** @var int how many starts of the vehicle rideCorridor() keeps on each heading whose rides fit the floor, nearest the start that centres them first */
    public const CORRIDOR_STARTS = 9;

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
    public const SEATED = ['ride_in_stop', 'ride_off', 'ride_through', 'don_gear', 'deploy_sidestand', 'turn_bars', 'dismount_walk', 'hold_upright'];

    /** @var list<string> behaviors whose stance the compiler places itself (beside the seat on the side of the binding): a person who plays one first starts there */
    public const PLACED = ['mount_vehicle'];

    /** @var list<string> behaviors that bring a part to its mount: a person who plays one first starts where the compiler picks the part up (pickPose), or, holding it, a walk before the mount (WALK_START_SHARES) */
    public const CARRIES = ['fit_part', 'carry_place'];

    /** @var array<string, string> the role whose reference frames the stance of a behavior (Moto3DBehaviorCompiler standPose) */
    public const STANCE_ROLES = [
        'draw_stroke' => 'surface', 'screen_gesture' => 'screen', 'walk_to' => 'destination', 'observe' => 'target', 'slide_object' => 'support',
        'receive_object' => 'from', 'roll_sheet' => 'machine', 'machine_groove' => 'machine', 'bend_tube' => 'former', 'lift_transfer' => 'load',
        'fasten' => 'target', 'fit_part' => 'mount', 'wipe_surface' => 'surface', 'sew_stitch' => 'support', 'plug_connector' => 'socket',
        'carry_place' => 'mount', 'press_switch' => 'switch', 'mill_recess' => 'machine', 'fit_material' => 'mount',
        'rest_hand' => 'contact',
    ];

    /** @var list<string> the parameters of an amount of work (counts, then lengths) the solver may lessen, one step at a time, when the planner left them open and the binding is too short for them; never a speed, a step time or a source number */
    public const REDUCIBLE = ['pulls', 'passes', 'rings_1', 'rings_2', 'pull_length_m', 'travel_m'];

    /** @var float the share a length of REDUCIBLE keeps at each step down */
    public const REDUCE_SHARE = 0.75;

    /** @var array<string, string> the speed parameter of each ride behavior: when the planner took it from the planning allocation (the source gives no number, so the planner leaves it open), the solver may ride slower for the approved camera to hold the vehicle (runtimeSlower()) */
    public const RIDE_SPEEDS = ['ride_in_stop' => 'speed_from_mps', 'ride_through' => 'speed_mps'];

    /** @var list<float> the shares of the allocated speed a slower ride tries, fastest first; never above the allocated speed, never at or below the speed the ride ends at */
    public const SLOWER_SHARES = [0.8, 0.6, 0.45, 0.3, 0.2, 0.16, 0.12, 0.08];

    /** @var float the step slowerForRoom() finds the fastest ride the floor holds to, and rounds each speed down to */
    public const ROOM_SPEED_STEP_MPS = 0.01;

    /** @var float the share of the speed slowerForRoom() keeps at each step down from the fastest ride the floor holds, while that ride leaves no placement clear of the set */
    public const ROOM_SPEED_DESCENT = 0.95;

    /** @var list<string> the problems of the compiled typed camera a slower ride may clear: the vehicle out of a framing or cut by a whole one, the camera past a motion limit of its profile */
    public const RIDE_CAMERA_CODES = ['camera.framing_out_of_view', 'camera.subject_cut', 'camera.motion_limit'];

    /** @var list<string> the references of a typed camera that move with the vehicle (the vehicle, a part of it): a camera whose target and frame are both of them is placed by the vehicle, so where the solver puts the vehicle does not change what it frames */
    public const VEHICLE_REFS = ['vehicle', 'part:'];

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

    /** @var list<float> the turns about the vertical axis tried for a prop the first frame puts in or on a set object without a heading (turnVariants()), coarse first: the quarter turns, then the eighths between them; a finer turn is kept only when it frames strictly more, in degrees */
    public const PROP_TURNS_DEG = [90.0, 180.0, 270.0, 45.0, 135.0, 225.0, 315.0];

    /** @var list<string> behaviors whose path neither the source nor the rules give a direction (surface_paths.wipe of the film-set rules: one strip along the long axis, inset at both ends): when the planner assumed the path, the solver may run it from the other end (reversedPaths()) */
    public const FREE_DIRECTION = ['wipe_surface'];

    /** @var list<string> the scopes of a mandatory visibility requirement of the plan (composition.required) that read a prop on the frames, so that its heading on its support is worth choosing */
    public const TURN_SCOPES = ['detail', 'result', 'interaction'];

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

    /** @var float engine limit: how near a working arm (shoulder to wrist) may pass the line a typed camera films the wrist on before it covers the work (rig upper arm radius with a margin), in metres (stanceArmBlocks()) */
    public const ARM_SIGHT_RADIUS_M = 0.08;

    /** @var float the share of the pairs of camera samples and wrist keys on which the working arm covers the work (stanceArmBlocks()) from which a stance kept is said to film the work through the arm (armClass()) */
    public const ARM_COVERS_SHARE = 0.5;

    /** @var float animation policy: how far toward the point a person works at the top of their body leans, as the sight lines see it (the lean of a working pose carries the head and shoulders over the work), in metres */
    public const SIGHT_LEAN_M = 0.35;

    /** @var float how much the last stance of a person in the shot loses when what the opening frame of the shot that opens in place after it frames of them shows outside that frame (group.opening_after: its approved camera at its first frame, and the box of each thing its check frames of them there, placed as that shot planned on its own places it on their body; boxOut()), and one more per half frame outside up to OPENING_OUT_MAX: that shot cannot open on a thing its frame misses (camera.framing_out_of_view blocks it) while a hidden result or face only weakens this one, so above the work zone and distance terms, the face penalty and the sight penalty of one result; under a reach miss of a few centimetres and the cutaway penalty. Among the stances the work allows the person is left where the next shot opens on them, or nearest to it. The same for a stance outside the frame of the camera of the shot itself where that camera frames the person (framedOut()) */
    public const OPENING_PENALTY = 5.0;

    /** @var float the half frames outside the opening frame of the next shot past which a stance loses no more (OPENING_PENALTY) */
    public const OPENING_OUT_MAX = 3.0;

    /** @var float how much a stance loses when the camera of the sight lines is inside the body of the person standing there on every sample while they stand there (the share otherwise): above a reach miss of several metres, so that a stance the camera films from inside a person comes after every stance that falls short of the work */
    public const CUTAWAY_PENALTY = 1000.0;

    /** @var ?array{at: list<mixed>, grip: array<string, mixed>} the last place writingGrip() was asked for and what it gave: every key of a stroke asks for the same one */
    private static ?array $written = null;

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
        $s['notes'] = [];
        $s['dropped_vehicles'] = [];
        $s['stage'] = 'layout';
        $s['stats'] = ['groups' => array_fill_keys(array_keys(self::BUDGET_GROUPS), 0), 'ms' => [], 'duplicates' => 0, 'rejected' => ['geometry' => 0, 'reach' => 0, 'collision' => 0, 'visibility' => 0], 'runtime_checked' => 0];
        $vehicles = self::timed($s, 'layout', static function () use (&$s): array {
            $found = self::vehicles($s);

            return $found === [] && self::slowerForRoom($s) ? self::vehicles($s) : $found;
        });
        $problems = $s['notes'];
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

        $turnKeys = array_keys(self::turnable($s, $variants[0]));
        $baseShort = 0.0;

        foreach ($vehicles as $vehicle) {
            $queue = $variants;

            for ($v = 0; $v < count($queue); $v++) {
                if (self::spent($s)) {
                    break 2;
                }

                $variant = $queue[$v];
                $s['execution'] = $variant;
                $s['sight'] = [];
                $s['typed_frames'] = [];
                $s['face_sight'] = self::timed($s, 'visibility', static function () use (&$s, $vehicle): array {
                    return self::sightOf($s, $vehicle, self::camera($s, $vehicle, ['options' => [], 'points' => []])['best']);
                });
                $layout = self::timed($s, 'stance', static function () use (&$s, $vehicle): array {
                    return self::layout($s, $vehicle);
                });
                $short = self::reachShort($layout);

                if ($v >= count($variants) && $short > $baseShort + 1e-6) {
                    continue;
                }

                $camera = self::timed($s, 'visibility', static function () use (&$s, $vehicle, $layout): array {
                    return self::camera($s, $vehicle, $layout);
                });
                $score = $vehicle['score'] + $layout['score'] + ($camera['best']['ok'] ?? false ? 10.0 : 0.0) + (float) ($camera['best']['margin'] ?? -10.0);
                $ok = (int) ($camera['best']['ok'] ?? false);
                $typed = self::timed($s, 'visibility', static function () use (&$s, $vehicle, $layout, $camera): array {
                    return self::typedSight($s, $vehicle, $layout, $camera);
                });
                $framed = self::framedShare($s, $variant, $s['typed_frames'], $turnKeys);

                if ($v === 0) {
                    $baseShort = $short;
                    $framing = self::turnVariants($s, $variant, $s['typed_frames']);
                    $s['stage'] = 'stance';
                    $reaching = self::reachTurns($s, $vehicle, $variant, $s['typed_frames'], $short);
                    $s['tried'] = $reaching['tried'];
                    $s['stats'] = $reaching['stats'];
                    $s['stage'] = 'layout';
                    $queue = [...$queue, ...self::turnQueue($framing, $reaching['variants'])];
                }

                $sight = $typed !== [] ? $typed : self::sightOf($s, $vehicle, $camera['best']);
                $s['face_sight'] = $typed !== [] ? $typed : $s['face_sight'];
                $hidden = (float) (self::timed($s, 'visibility', static function () use (&$s, $layout, $sight, $vehicle): array {
                    return self::sighted($s, ['options' => array_slice($layout['options'], 0, 1)] + $layout, $sight, $vehicle);
                })['options'][0]['blocked'] ?? 0.0);
                $sibling = ($hidden > 0.0 || $typed !== []) && $s['runtime_check'] !== null;
                $group = $v >= count($variants) ? 'turn:'.$v : 'base';
                $candidates[] = ['vehicle' => $vehicle, 'layout' => $layout, 'camera' => $camera, 'execution' => $variant, 'score' => $score, 'order' => [-$short, $ok, $framed, $score, 1], 'one_clean' => $sibling, 'sibling' => false, 'typed_sight' => $typed, 'group' => $group];

                if ($sibling && ! self::spent($s)) {
                    $s['sight'] = $sight;
                    $again = self::timed($s, 'stance', static function () use (&$s, $vehicle): array {
                        return self::layout($s, $vehicle);
                    });
                    $s['sight'] = [];
                    $seen = self::timed($s, 'visibility', static function () use (&$s, $vehicle, $again): array {
                        return self::camera($s, $vehicle, $again);
                    });
                    $seen = $seen['best'] === null ? $camera : $seen;
                    $again = self::sighted($s, $again, $typed !== [] ? $typed : self::sightOf($s, $vehicle, $seen['best']), $vehicle);

                    $informed = $typed !== [] && ($again['options'] ?? []) !== [] && $seen['best'] !== null && (int) ($seen['best']['ok'] ?? false) >= $ok;

                    if (($again['options'][0]['blocked'] ?? INF) < $hidden || $informed) {
                        $candidates[] = ['vehicle' => $vehicle, 'layout' => $again, 'camera' => $seen, 'execution' => $variant, 'score' => $vehicle['score'] + $again['score'] + ($seen['best']['ok'] ?? false ? 10.0 : 0.0) + (float) ($seen['best']['margin'] ?? -10.0), 'order' => [-($informed ? min($short, self::reachShort($again)) : self::reachShort($again)), $ok, $framed, $score, $informed ? 2 : 0], 'one_clean' => false, 'sibling' => true, 'typed_sight' => $typed, 'group' => $group];
                    }
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $b['order'] <=> $a['order']);
        $candidates = self::interleaved($candidates);

        if ($candidates === [] && $vehicles === [] && ($s['dropped_vehicles'] ?? []) !== []) {
            $dropped = $s['dropped_vehicles'];
            $locked = array_values(array_unique(array_column(array_filter($dropped, static fn (array $row): bool => $row['fixed']), 'basis')));
            $problems[] = self::problem($s, 'planner.no_room', '/vehicle', 'không còn chỗ đặt xe nào: ở cả '.count($dropped).' chỗ đã thử'.($locked === [] ? '' : ' (vị trí khoá theo '.implode(', ', $locked).')').' xe '.implode('; ', array_values(array_unique(array_map(static fn (array $row): string => (isset($row['ride']) ? 'khi chạy theo '.$row['ride']['binding_id'].' ' : '').($row['floor_margin_m'] < 0 ? 'ra khỏi sàn '.abs($row['floor_margin_m']).' m' : '').($row['blocked_by'] === [] ? '' : ($row['floor_margin_m'] < 0 ? ', ' : '').'chạm '.implode(', ', $row['blocked_by'])), $dropped)))).($s['ride_room'] === [] ? '' : self::rideRoomText($s)).' — không dời vật, không cắt xe; trình vị trí khoá và số đo để quyết.', ['floor_margin_m' => 0, 'clear_of' => 'components'], ['tried' => $dropped] + ($s['ride_room'] === [] ? [] : ['ride_room' => $s['ride_room']]));

            return ['fill' => ['plan' => $s['plan'], 'execution' => $s['execution']], 'tried' => $s['tried'], 'problems' => $problems, 'chosen' => [], 'search' => self::searchReport($s, 0, null, 'no_room')];
        }

        if ($candidates === []) {
            $problems[] = self::problem($s, 'planner.solver_limit', '/vehicle', 'bộ giải hết ngân sách trước khi thử được một chỗ đặt xe nào.', ['budget' => $s['budget']], ['tried' => $s['tried']]);

            return ['fill' => ['plan' => $s['plan'], 'execution' => $s['execution']], 'tried' => $s['tried'], 'problems' => $problems, 'chosen' => [], 'search' => self::searchReport($s, 0, null, 'budget')];
        }

        $best = null;
        $compiles = 0;
        $clean = [];
        $runtime = $s['runtime_check'];
        $wanted = $runtime === null ? 1 : max(1, (int) $s['budget']['runtime_checks']);
        $grouped = count(array_unique(array_column($candidates, 'group'))) > 1;
        $s['search_capped'] = self::spent($s);
        $s['repairing'] = true;
        $s['stage'] = 'repair';
        $compileStarted = hrtime(true);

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

                if (self::passes($s, $checked['errors'], $rank)) {
                    $clean[] = $row;

                    if (count($clean) >= $wanted) {
                        break 2;
                    }

                    if ($candidate['one_clean'] || $grouped) {
                        continue 2;
                    }
                }
            }
        }

        $s['stats']['ms']['compile'] = round(($s['stats']['ms']['compile'] ?? 0) + (hrtime(true) - $compileStarted) / 1e6, 1);
        $runtimeTried = [];
        $runtimeStarted = hrtime(true);

        if ($runtime !== null && $clean !== []) {
            $fewest = null;
            $runtimeRuns = 0;

            $slowable = array_filter($s['rows'], static fn (array $ride): bool => in_array(self::RIDE_SPEEDS[$ride['behavior']['id'] ?? ''] ?? null, $s['open'][$ride['binding']['binding_id']] ?? [], true)) !== [];

            $checkedGroups = [];

            foreach ($clean as $index => $row) {
                if ($runtimeRuns >= $wanted) break;
                $checkedGroups[(string) ($row['candidate']['group'] ?? 'base')] = true;
                $pending = count(array_diff_key(array_flip(array_map(static fn (array $later): string => (string) ($later['candidate']['group'] ?? 'base'), array_slice($clean, $index + 1))), $checkedGroups));
                if ($s['camera_plan'] !== null && $slowable) {
                    $row = self::slowerForCamera($s, $row, $runtimeTried, $compiles);
                    unset($row['camera_problems']);
                }
                $found = self::runtimeProblems($s, $row['built'], $runtime, $runtimeRuns);
                $row['runtime'] = $found;

                if ($fewest === null || self::runtimeRank($found) < self::runtimeRank($fewest['runtime'])) {
                    $fewest = $row;
                }

                while ($found !== [] && $runtimeRuns < $wanted - $pending && $compiles < (int) $s['budget']['max_compiles']) {
                    $trial = self::runtimeSlower($s, $row, $found, $runtimeTried, $compiles);

                    if ($trial === null && $s['camera_plan'] === null) {
                        $trial = ($row['repair_kind'] ?? '') === 'stance'
                            ? self::runtimeCamera($s, $row, $found, $runtimeTried, $compiles) ?? self::runtimeStance($s, $row, $found, $runtimeTried, $compiles)
                            : self::runtimeStance($s, $row, $found, $runtimeTried, $compiles) ?? self::runtimeCamera($s, $row, $found, $runtimeTried, $compiles);
                    } elseif ($trial === null) {
                        $trial = self::runtimeStance($s, $row, $found, $runtimeTried, $compiles);
                    }

                    if ($trial === null) break;
                    $found = self::runtimeProblems($s, $trial['built'], $runtime, $runtimeRuns);
                    $trial['runtime'] = $found;
                    if (self::runtimeRank($found) < self::runtimeRank($fewest['runtime'])) $fewest = $trial;
                    $row = $trial;
                }

                if ($found === []) {
                    break;
                }
            }

            $best = $fewest;
            $s['stats']['runtime_checked'] = $runtimeRuns;
            $problems = [...$problems, ...array_filter($best['runtime'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error')];
        } elseif ($s['camera_plan'] !== null && $best !== null && $best['rank'][1] === 0) {
            $best = self::slowerForCamera($s, $best, $runtimeTried, $compiles);
            $problems = [...$problems, ...array_filter($best['camera_problems'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error')];
        }

        $s['stats']['ms']['runtime'] = round(($s['stats']['ms']['runtime'] ?? 0) + (hrtime(true) - $runtimeStarted) / 1e6, 1);

        if ($s['camera_plan'] !== null && $best !== null) {
            $problems = [...$problems, ...self::cameraClass($s, $best['runtime'] ?? $best['camera_problems'] ?? [], $runtimeTried, $compiles), ...self::armClass($s, $best)];
        }

        $classified = self::classify($s, array_values(array_filter($candidates, static fn (array $candidate): bool => ! $candidate['sibling'])), $best);
        $problems = [...$problems, ...($best['candidate']['layout']['problems'] ?? $candidates[0]['layout']['problems']), ...$classified];
        $proven = array_fill_keys(array_filter(array_map(static fn (array $problem): ?string => in_array($problem['code'], Moto3DShotPlanner::PROOF_CODES, true) ? ($problem['binding_id'] ?? null) : null, $classified), 'is_string'), true);
        $open = array_filter($classified, static fn (array $problem): bool => ! str_starts_with((string) $problem['code'], 'planner.') && ! isset($proven[$problem['binding_id'] ?? '']));

        $validated = $best !== null && $best['checked']['errors'] === [] && array_filter($best['runtime'] ?? [], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error') === [];
        if (is_array($best['candidate']['camera']['best']['position_track'] ?? null)) {
            $problems[] = Moto3DExecutionCheck::problem(['code'=>'camera.reference_path_adjusted','severity'=>'warning',
                'shot_id'=>$s['plan']['shot_id'], 'path'=>'/tracks/camera.position',
                'expected'=>['source_motion'=>'pan','source_path'=>'/shots/'.$s['plan']['shot_id'].'/camera/path'],
                'actual'=>['reference_position_keys'=>$best['candidate']['camera']['best']['position_track']['keys']],
                'message'=>'Camera tham chiếu có thêm đường đi theo bước chuyển sang bàn làm việc để thấy thao tác; đường này khác pan gốc. ShotSpec, hành động và mốc thời gian không đổi.']);
        }
        if (((self::spent($s) || $s['search_capped']) && ! $validated) || ($compiles >= (int) $s['budget']['max_compiles'] && $open !== [])) {
            $limit = (int) $s['budget']['max_candidates'];
            $problems[] = self::problem($s, 'planner.solver_limit', '', 'bộ giải dừng ở giới hạn tìm kiếm: đã thử '.$s['tried'].'/'.$limit.' phương án (giới hạn cứng, mỗi lần thử được kiểm trước khi làm; phần tìm trước khi sửa dừng ở '.self::searchLimit($s).($s['search_capped'] ? ' và đã chạm mức đó' : '').', phần còn lại giữ cho sửa lỗi sau lượt kiểm đầu) và '.$compiles.'/'.(int) $s['budget']['max_compiles'].' lần biên dịch — đây là giới hạn của bộ giải, không phải bằng chứng nguồn sai, chưa kết luận vô nghiệm.', ['budget' => $s['budget'], 'search_limit' => self::searchLimit($s), 'checked' => 'every_try'], ['tried' => $s['tried'], 'search_capped' => $s['search_capped'], 'compiles' => $compiles]);
        }

        $problems = [...$problems, ...self::setRoom($s, $best['built']['plan'] ?? $s['plan'])];

        return [
            'fill' => ['plan' => $best['built']['plan'] ?? $s['plan'], 'execution' => $best['built']['execution'] ?? $s['execution']],
            'tried' => $s['tried'],
            'problems' => array_values($problems),
            'chosen' => $best === null ? [] : ['vehicle' => $best['candidate']['vehicle'], 'camera' => $best['candidate']['camera']['best'] ?? null, 'stances' => $best['option']['stances'], 'starts' => $best['option']['starts'], 'compiles' => $compiles, 'errors' => $best['checked']['errors'], 'runtime_checked' => isset($best['runtime'])],
            'search' => self::searchReport($s, $compiles, $best, match (true) {
                $validated => 'clean',
                self::spent($s) || $s['search_capped'] => 'budget',
                $compiles >= (int) $s['budget']['max_compiles'] => 'compiles',
                default => 'candidates',
            }),
        ];
    }

    private static function timed(array &$s, string $stage, \Closure $work): mixed
    {
        $was = $s['stage'] ?? 'layout';
        $s['stage'] = $stage;
        $started = hrtime(true);

        try {
            return $work();
        } finally {
            $s['stats']['ms'][$stage] = round(($s['stats']['ms'][$stage] ?? 0) + (hrtime(true) - $started) / 1e6, 1);
            $s['stage'] = $was;
        }
    }

    private static function searchReport(array $s, int $compiles, ?array $best, string $stop): array
    {
        $errors = $best === null ? null : array_values(array_filter($best['runtime'] ?? $best['checked']['errors'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error'));

        return [
            'candidate_count' => $s['tried'],
            'budget' => (int) $s['budget']['max_candidates'],
            'search_limit' => self::searchLimit($s),
            'groups' => array_map(static fn (string $group, int $allotted): array => ['group' => $group, 'allotted' => $allotted, 'used' => (int) ($s['stats']['groups'][$group] ?? 0)], array_keys(self::BUDGET_GROUPS), self::BUDGET_GROUPS),
            'duplicate_count' => $s['stats']['duplicates'],
            'rejected_geometry' => $s['stats']['rejected']['geometry'],
            'rejected_reach' => $s['stats']['rejected']['reach'],
            'rejected_collision' => $s['stats']['rejected']['collision'],
            'rejected_visibility' => $s['stats']['rejected']['visibility'],
            'compiled_count' => $compiles,
            'runtime_checked_count' => $s['stats']['runtime_checked'],
            'best_candidate' => $best === null ? null : ['vehicle' => ['position' => $best['candidate']['vehicle']['position'], 'heading' => $best['candidate']['vehicle']['heading']], 'stances' => array_map(static fn (array $stance): array => array_intersect_key($stance, array_flip(['azimuth', 'distance', 'position', 'heading'])), (array) $best['option']['stances'])],
            'remaining_errors' => $errors === null ? null : count($errors),
            'stop_reason' => $stop,
            'ms' => $s['stats']['ms'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $candidates  best first
     * @return list<array<string, mixed>>
     */
    private static function interleaved(array $candidates): array
    {
        $seen = [];

        foreach ($candidates as $k => $candidate) {
            $group = (string) ($candidate['group'] ?? 'base');
            $seen[$group] = ($seen[$group] ?? -1) + 1;
            $candidates[$k]['round'] = $seen[$group];
        }

        if (count($seen) > 1) {
            usort($candidates, static fn (array $a, array $b): int => $a['round'] <=> $b['round']);
        }

        return $candidates;
    }

    /**
     * @param  list<array<string, mixed>>  $errors  the errors a candidate keeps after its checks
     * @param  ?array<string, mixed>  $camera  the camera of the candidate
     * @return list<float|int> how a checked candidate ranks, smaller first: the lost contacts among the errors that refuse it (an action whose hand or tool misses its work is not performed at all; runtimeRank() keeps the same order), then the errors that refuse it in the policy mode of the search (every error in strict; in a relaxed mode only the ones the render policy blocks), then every error, then (relaxed) how far its approved camera stands outside the room and the camera zones, then its score
     */
    private static function rank(array $s, array $errors, float $score, ?array $camera = null): array
    {
        $mode = (string) ($s['policy'] ?? Moto3DRenderPolicy::STRICT);
        $outside = ($s['relaxed'] ?? false) && $camera !== null ? round(max(0.0, -(float) ($camera['margin'] ?? 0.0)), 3) : 0.0;
        $blocking = array_values(array_filter($errors, static fn (array $error): bool => Moto3DRenderPolicy::blocks($error, $mode)));
        $readability = ($s['relaxed'] ?? false) ? (float) ($camera['readability'] ?? 0.0) : 0.0;

        return [self::lostContacts($blocking), count($blocking), $mode === Moto3DRenderPolicy::READABLE ? $outside : 0.0, -$readability, count($errors), $outside, -(float) ($camera['motion_intent'] ?? 0.0), -$score];
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @return int how many of the errors are lost contacts (execution.contact_lost)
     */
    private static function lostContacts(array $errors): int
    {
        return count(array_filter($errors, static fn (array $error): bool => ($error['code'] ?? '') === 'execution.contact_lost'));
    }

    /**
     * @param  list<array<string, mixed>>  $errors  the errors of the checks of a candidate
     * @param  list<float|int>  $rank  rank() of it
     * @return bool whether the candidate goes on to the runtime check: no error at all; for a shot whose camera is typed, no error the render policy of the search blocks (in a relaxed mode the film is judged on what it shows, under its approved camera)
     */
    private static function passes(array $s, array $errors, array $rank): bool
    {
        return $errors === [] || ($s['camera_plan'] !== null && $rank[1] === 0);
    }

    /** @return list<float|int> in the order of priority of the solver: prefer a candidate its approved camera compiles on (an error of that compile, under /camera/plan, refuses the shot: fixed data), then fewer errors of the actions and their states (execution.* but a contact), then fewer lost contacts (execution.contact_lost, an error or a warning the render policy keeps), then fewer mandatory visibility requirements failed (a problem of a requirement_id the render policy never relaxes, Moto3DRenderPolicy::mandatory()), then fewer errors, then fewer frames filmed from inside a person (camera.cutaway of a character), then fewer failures (the warnings the render policy allows count: each is what the film shows wrong), then the closest measured result, then the least the hands and tools fall short of the work (execution.contact_lost, in metres); equal error counts must not discard a less obstructed candidate */
    private static function runtimeRank(array $problems): array
    {
        $missing = 0;
        $hidden = 0.0;
        $camera = 0;
        $state = 0;
        $contact = 0;
        $mandatory = 0;
        $errors = 0;
        $inside = 0;
        $short = 0.0;
        foreach ($problems as $problem) {
            $missing += max(0, (int) ($problem['expected']['min_frames'] ?? 0) - (int) ($problem['actual']['readable_frames'] ?? $problem['actual']['passed_frames'] ?? 0));
            $hidden += (float) ($problem['actual']['worst_occluded_frac'] ?? 0);
            $error = ($problem['severity'] ?? 'error') === 'error';
            $onCamera = $error && str_starts_with((string) ($problem['path'] ?? ''), '/camera/plan');
            $isContact = ! $onCamera && ($problem['code'] ?? '') === 'execution.contact_lost';
            $isMandatory = $error && ! $onCamera && ! $isContact && Moto3DRenderPolicy::mandatory($problem);
            $camera += $onCamera ? 1 : 0;
            $contact += $isContact ? 1 : 0;
            $mandatory += $isMandatory ? 1 : 0;
            $state += $error && ! $onCamera && ! $isContact && ! $isMandatory && str_starts_with((string) ($problem['code'] ?? ''), 'execution.') ? 1 : 0;
            $errors += $error ? 1 : 0;
            $inside += ($problem['code'] ?? '') === 'camera.cutaway' && str_starts_with((string) ($problem['expected']['ref'] ?? ''), 'character:') ? max(1, (int) ($problem['actual']['count'] ?? 1)) : 0;
            $short += ($problem['code'] ?? '') === 'execution.contact_lost' ? (float) ($problem['actual']['miss_m'] ?? $problem['actual']['gap_m'] ?? 0.0) : 0.0;
        }
        return [$camera, $state, $contact, $mandatory, $errors, $inside, count($problems), $missing, $hidden, round($short, 4)];
    }

    /**
     * @param  array<string, true|array<string, mixed>>  $tried
     * @return array<string, mixed> the candidate kept, with camera_problems: the errors, then the warnings, of the compile of its camera
     */
    private static function slowerForCamera(array &$s, array $best, array &$tried, int &$compiles): array
    {
        $camera = static function (array $row) use ($s): array {
            $typed = (array) ($s['camera_plan'])($row['built']['plan'], $row['built']['execution']);

            return array_values(array_filter([...(array) ($typed['problems'] ?? []), ...(array) ($typed['warnings'] ?? [])], 'is_array'));
        };
        $found = $camera($best);
        $kept = $best + ['camera_problems' => $found];
        $row = $best;

        while ($found !== []) {
            $trial = self::runtimeSlower($s, $row, $found, $tried, $compiles);

            if ($trial === null) {
                break;
            }

            $found = $camera($trial);
            $row = $trial;

            if (self::runtimeRank($found) < self::runtimeRank($kept['camera_problems'])) {
                $kept = $trial + ['camera_problems' => $found];
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $best  the candidate kept; its stances are measured again on its typed_sight, for a layout searched before the camera was known carries no measure of the arm
     * @return list<array<string, mixed>>
     */
    private static function armClass(array $s, array $best): array
    {
        $out = [];
        $sight = (array) ($best['candidate']['typed_sight'] ?? []);

        foreach ((array) ($best['option']['stances'] ?? []) as $id => $stance) {
            $binding = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['binding_id'] === $id))[0]['binding'] ?? null;
            $reach = $best['candidate']['layout']['points'][$id]['reach'] ?? null;
            $measured = static fn (array $row): array => $sight === [] || $binding === null || ! isset($row['arm_covers']) ? $row
                : ['arm_covers' => self::stanceArmBlocks(['sight' => $sight] + $s, $binding, $row['position'], (float) $row['heading'], $reach, self::heightOf($s, $binding['actor']))] + $row;
            $stance = $measured($stance);

            if ((float) ($stance['arm_covers'] ?? 0.0) < self::ARM_COVERS_SHARE) {
                continue;
            }

            $pool = array_map($measured, (array) ($best['candidate']['layout']['sets'][$id] ?? []));
            $reaching = array_values(array_filter($pool, static fn (array $row): bool => (float) ($row['short_m'] ?? 0.0) <= 1e-9));
            $clear = array_values(array_filter($pool, static fn (array $row): bool => (float) ($row['arm_covers'] ?? 0.0) < self::ARM_COVERS_SHARE));

            if ($reaching === [] || array_filter($reaching, static fn (array $row): bool => (float) ($row['arm_covers'] ?? 0.0) < self::ARM_COVERS_SHARE) !== []) {
                continue;
            }

            $nearest = $clear === [] ? null : round(min(array_map(static fn (array $row): float => (float) $row['short_m'], $clear)), 3);
            $out[] = ['severity' => 'warning'] + self::problem($s, 'planner.solver_limit', '/bindings', "{$id}: camera đã duyệt quay chỗ làm việc qua cánh tay đang làm ở ".round(100 * (float) $stance['arm_covers']).'% mẫu (tay vươn dọc đường camera nhìn cổ tay); cả '.count($reaching).' chỗ đứng từ đó tay với tới đủ chỗ làm việc đều như vậy, '.($nearest === null ? 'không có chỗ đứng nào tay không che' : "chỗ đứng tay không che gần nhất thì tay hụt {$nearest} m").'. Bộ giải giữ chỗ đứng với tới; camera và số của nguồn không đổi — muốn vừa chạm vừa thấy phải đổi số camera của shot đã duyệt (khoảng cách, góc) hoặc chỗ đặt vật làm việc.', ['arm_covers_below' => self::ARM_COVERS_SHARE, 'short_m' => 0.0], ['binding_id' => $id, 'arm_covers' => $stance['arm_covers'], 'reaching_stances' => count($reaching), 'clear_stances' => count($clear), 'nearest_clear_short_m' => $nearest], $binding);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $problems  the problems of the runtime phase or of the camera of the candidate kept
     * @param  array<string, true>  $tried  what the runtime repairs tried, the slower rides keyed speed|layout|binding|value
     * @return list<array<string, mixed>>
     */
    private static function cameraClass(array $s, array $problems, array $tried, int $compiles): array
    {
        $held = array_values(array_filter($problems, static fn (array $problem): bool => in_array($problem['code'] ?? null, self::RIDE_CAMERA_CODES, true)));

        if ($held === []) {
            return [];
        }

        $codes = array_values(array_unique(array_column($held, 'code')));
        $severity = array_filter($held, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error') === [] ? 'warning' : 'error';
        $measured = array_map(static fn (array $problem): array => ['code' => $problem['code'], 'subject' => $problem['subject'] ?? null, 'actual' => $problem['actual'] ?? null], $held);
        $camera = (array) ($s['shot']['camera'] ?? []);
        $onVehicle = static fn (mixed $ref): bool => is_string($ref) && array_filter(self::VEHICLE_REFS, static fn (string $prefix): bool => $ref === $prefix || (str_ends_with($prefix, ':') && str_starts_with($ref, $prefix))) !== [];
        $rides = array_filter($s['rows'], static fn (array $row): bool => isset(self::RIDE_SPEEDS[$row['behavior']['id'] ?? '']));

        if ($rides === [] && $onVehicle($camera['target_ref'] ?? null) && $onVehicle($camera['frame_ref'] ?? null)) {
            return [['severity' => $severity] + self::problem($s, 'planner.source_conflict', '/camera/plan', 'camera đã duyệt bám theo xe (target_ref '.$camera['target_ref'].', frame_ref '.$camera['frame_ref'].') và xe không chạy trong shot, nên chỗ đặt và hướng xe bộ giải chọn không đổi được bố cục: '.implode(', ', $codes).' đến từ số camera của shot đã duyệt (ống kính '.($camera['lens_mm'] ?? '?').' mm, khoảng cách '.($camera['distance_m'] ?? '?').' m và đường đi của nó) trong khung dọc '.Moto3DShotDraft::WIDTH.'×'.Moto3DShotDraft::HEIGHT.' với cỡ cảnh nó ghi — sửa số camera hoặc cỡ cảnh của shot đã duyệt; camera không tự dời, xe không tự đổi.', ['codes' => $codes, 'sources' => ['/shots/'.($s['shot']['id'] ?? '').'/camera']], ['problems' => $measured])];
        }

        $speeds = array_values(array_map(static fn (string $key): float => (float) substr($key, strrpos($key, '|') + 1), array_filter(array_keys($tried), static fn (string $key): bool => str_starts_with($key, 'speed|'))));

        return [['severity' => $severity] + self::problem($s, 'planner.solver_limit', '/camera/plan', 'camera đã duyệt vẫn báo '.implode(', ', $codes).($speeds === [] ? ' và không có tốc độ chạy nào lấy từ thư viện để hạ' : ' sau khi bộ giải thử cho xe chạy '.implode(', ', $speeds).' m/s').' — đây là giới hạn của bộ giải và thư viện động tác, không phải bằng chứng nguồn sai.', ['codes' => $codes], ['speeds_tried_mps' => $speeds, 'compiles' => $compiles, 'problems' => $measured])];
    }

    /**
     * @param  array{plan: array<string, mixed>, execution: array<string, mixed>}  $built  its execution is set to the one the camera was solved on, so the candidate kept is compiled as it was measured
     * @param  int  $runs  the runtime checks spent, one more when the runtime check ran
     * @return list<array<string, mixed>>
     */
    private static function runtimeProblems(array $s, array &$built, callable $runtime, int &$runs): array
    {
        $plan = $built['plan'];
        $warnings = [];

        if ($s['camera_plan'] !== null) {
            $typed = (array) ($s['camera_plan'])($plan, $built['execution']);

            if (($typed['problems'] ?? []) !== []) {
                return array_values(array_filter((array) $typed['problems'], 'is_array'));
            }

            $plan = is_array($typed['plan'] ?? null) ? $typed['plan'] : $plan;
            $built['execution'] = is_array($typed['execution'] ?? null) ? $typed['execution'] : $built['execution'];
            $warnings = array_values(array_filter((array) ($typed['warnings'] ?? []), 'is_array'));
        }

        $runs++;

        return [...$warnings, ...array_values(array_map(static fn (mixed $problem): array => is_array($problem) ? $problem : self::problem($s, 'planner.solver_limit', '', (string) $problem), (array) $runtime($plan, $built['execution'])))];
    }

    /**
     * @param  array<string, true>  $tried
     * @return ?array<string, mixed> the candidate with the slower ride when it adds no error to the compile and the checks (none the policy blocks, none at all), null when no ride is left to slow
     */
    private static function runtimeSlower(array &$s, array $row, array $problems, array &$tried, int &$compiles): ?array
    {
        $codes = array_values(array_unique(array_filter(array_map(static fn (array $problem): ?string => self::rideOutOfCamera($problem) ? (string) $problem['code'] : null, $problems), 'is_string')));

        if ($codes === []) {
            return null;
        }

        $candidate = $row['candidate'];
        $s['execution'] = $candidate['execution'];
        $layout = hash('sha256', (string) json_encode([$candidate['vehicle']['position'] ?? null, $candidate['vehicle']['heading'] ?? null, $row['option']['stances'] ?? [], $row['option']['starts'] ?? []]));

        foreach ($s['rows'] as $ride) {
            $id = (string) $ride['binding']['binding_id'];
            $name = self::RIDE_SPEEDS[$ride['behavior']['id'] ?? ''] ?? null;

            if ($name === null || ! in_array($name, $s['open'][$id] ?? [], true) || ! is_numeric($ride['binding']['parameters'][$name] ?? null)) {
                continue;
            }

            $allocated = (float) $ride['binding']['parameters'][$name];
            $values = Moto3DBehaviorCatalog::parameters($ride['behavior'], array_replace((array) $ride['binding']['parameters'], (array) ($row['option']['params'][$id] ?? [])));
            $current = (float) ($values[$name] ?? $allocated);
            $floor = (float) ($values['speed_to_mps'] ?? 0.0);

            foreach (self::SLOWER_SHARES as $share) {
                $value = round($allocated * $share, 4);
                $key = "speed|{$layout}|{$id}|{$value}";

                if (isset($tried[$key])) {
                    $s['stats']['duplicates'] = ($s['stats']['duplicates'] ?? 0) + 1;

                    continue;
                }

                if ($value >= $current - 1e-9 || $value <= $floor + 1e-9) {
                    continue;
                }

                if ($compiles >= (int) $s['budget']['max_compiles']) {
                    return null;
                }

                $tried[$key] = true;

                if (! self::tick($s)) {
                    return null;
                }

                $compiles++;
                $trial = $row['option'];
                $trial['params'][$id][$name] = $value;
                $built = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
                $checked = self::validate($s, $built);
                $rank = self::rank($s, $checked['errors'], (float) $trial['score'], $candidate['camera']['best'] ?? null);
                $before = self::rank($s, $row['checked']['errors'], (float) $row['option']['score'], $candidate['camera']['best'] ?? null);

                if ($rank[0] > $before[0] || $rank[1] > $before[1] || count($checked['errors']) > count($row['checked']['errors'])) {
                    continue;
                }

                $built['plan']['assumptions'][] = ['path' => 'execution.bindings.'.$id.'.parameters.'.$name, 'value' => $value,
                    'basis' => 'Tốc độ '.$allocated.' m/s là '.(isset($s['room_speeds'][$id]) ? 'tốc độ bộ giải đã hạ cho quãng chạy vừa sàn từ '.$s['room_speeds'][$id]['library'].' m/s của thư viện' : 'số của thư viện').' (planning allocation, nguồn không ghi số); ở tốc độ đó camera đã duyệt báo '.implode(', ', $codes).', nên bộ giải cho xe chạy '.$value.' m/s. Camera, mốc thời gian và số của nguồn không đổi.'];

                return ['rank' => $rank, 'built' => $built, 'checked' => $checked, 'candidate' => $candidate, 'option' => $trial, 'repair_kind' => 'speed'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $problem  a problem of the compiled typed camera or of the runtime check
     * @return bool whether a slower ride may clear it: the compiled camera loses the vehicle out of a framing, cuts it or passes a motion limit (RIDE_CAMERA_CODES), or the frames show the vehicle leave the safe area of the approved camera (camera.subject_unreadable of a requirement on the vehicle that fails in_frame)
     */
    private static function rideOutOfCamera(array $problem): bool
    {
        $code = $problem['code'] ?? null;

        if (in_array($code, self::RIDE_CAMERA_CODES, true)) {
            return $code === 'camera.motion_limit' || str_starts_with((string) ($problem['source']['ref'] ?? ''), 'vehicle');
        }

        return $code === 'camera.subject_unreadable' && in_array('vehicle', (array) ($problem['expected']['subjects'] ?? []), true) && (int) ($problem['actual']['failed']['in_frame'] ?? 0) > 0;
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
            if (isset($tried[$key])) {
                $s['stats']['duplicates'] = ($s['stats']['duplicates'] ?? 0) + 1;

                continue;
            }

            if (! $camera['ok'] || $camera === $current) continue;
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

    /** @return ?array<string, mixed> another source-permitted stance for the measured occluding actor (a person the runtime finds hiding a result, or the camera inside) or for the person whose own hand a part hides, away from the camera the shot is stored with when it is typed, within the existing compile/runtime budgets; fixed starts, camera and working positions stay fixed */
    private static function runtimeStance(array &$s, array $row, array $problems, array &$tried, int &$compiles): ?array
    {
        $candidate = $row['candidate'];
        $s['execution'] = $candidate['execution'];
        foreach ($problems as $problem) {
            $by = (string) match ($problem['code'] ?? '') {
                'camera.obstructed' => $problem['actual']['by'] ?? $problem['actual']['occluded_by'][0]['ref'] ?? '',
                'camera.cutaway' => $problem['expected']['ref'] ?? '',
                default => '',
            };
            $actor = preg_match('/^character:(CH[0-9]+)$/', $by, $match) === 1 ? $match[1] : null;
            $shaded = false;

            if ($actor === null && ($problem['code'] ?? '') === 'camera.obstructed' && str_starts_with($by, 'part:')) {
                foreach ([...(array) ($problem['expected']['subjects'] ?? []), (string) ($problem['expected']['subject'] ?? '')] as $subject) {
                    if (preg_match('/^(?:effector|character):(CH[0-9]+)(?:\.hand_[lr])?$/', (string) $subject, $match) === 1) {
                        $actor = $match[1];
                        $shaded = str_starts_with((string) $subject, 'character:');

                        break;
                    }
                }
            }

            if ($actor === null) continue;
            $time = (float) ($problem['t_ms'] ?? INF);
            $typed = (array) ($candidate['typed_sight'] ?? []);
            usort($typed, static fn (array $a, array $b): int => abs($a['t'] - $time) <=> abs($b['t'] - $time));
            $bindings = array_values(array_filter($s['rows'], static fn (array $binding): bool => $binding['binding']['actor'] === $actor && (int) $binding['binding']['start_ms'] <= $time));
            usort($bindings, static fn (array $a, array $b): int => [(int) $b['binding']['start_ms']] <=> [(int) $a['binding']['start_ms']]);
            foreach ($bindings as $binding) {
                $id = $binding['binding']['binding_id'];
                if ($binding['binding']['actor'] !== $actor || ! isset($row['option']['stances'][$id]) || ($row['option']['stances'][$id]['given'] ?? false)) continue;
                $pool = $candidate['layout']['sets'][$id] ?? [];
                $work = $candidate['layout']['points'][$id]['point'] ?? null;
                $camera = $typed[0]['position'] ?? $candidate['camera']['best']['position'] ?? null;
                if ($work === null || $camera === null) continue;
                $away = self::unit(self::sub($work, $camera));
                $depth = static fn (array $stance): float => ($stance['position'][0] - $work[0]) * $away[0] + ($stance['position'][2] - $work[2]) * $away[2];
                usort($pool, static fn (array $a, array $b): int => [(float) ($a['short_m'] ?? 0) > 0.0, -round($depth($a), 4), (float) ($a['short_m'] ?? 0), -(float) $a['score']] <=> [(float) ($b['short_m'] ?? 0) > 0.0, -round($depth($b), 4), (float) ($b['short_m'] ?? 0), -(float) $b['score']]);

                $measured = array_filter($pool, static fn (array $stance): bool => ($stance['measured'] ?? false) === true) !== [];

                if ($shaded || $measured) {
                    usort($pool, static fn (array $a, array $b): int => [(float) ($a['short_m'] ?? 0) > 0.0, -(float) $a['score']] <=> [(float) ($b['short_m'] ?? 0) > 0.0, -(float) $b['score']]);
                }

                $refused = $row['option']['stances'][$id];
                $tried[$id.'|'.self::stanceKey($refused)] = $refused;

                foreach ($pool as $stance) {
                    if ($compiles >= (int) $s['budget']['max_compiles']) return null;
                    $key = $id.'|'.self::stanceKey($stance);
                    if (isset($tried[$key])) {
                        $s['stats']['duplicates'] = ($s['stats']['duplicates'] ?? 0) + 1;

                        continue;
                    }

                    if ($stance['position'] === $refused['position'] && $stance['heading'] === $refused['heading'] && ($stance['hand_turn'] ?? 0.0) === ($refused['hand_turn'] ?? 0.0)) continue;
                    if ($measured && self::nearRefused($tried, (string) $id, $stance)) continue;
                    $tried[$key] = true;
                    $clear = true;
                    foreach ($row['option']['starts'] as $other => $start) {
                        if ($other !== $actor && hypot($stance['position'][0] - $start['position'][0], $stance['position'][2] - $start['position'][2]) < max(self::gapOf($s, (string) $id), self::gapOf($s, self::firstStanceOf($s, (string) $other)))) $clear = false;
                    }
                    if (! $clear) continue;
                    $trial = $row['option'];
                    $trial['stances'][$id] = $stance;
                    if (($trial['starts'][$actor]['basis'] ?? '') === 'first_stance' && self::firstStanceOf($s, $actor) === $id) $trial['starts'][$actor] = ['position' => $stance['position'], 'heading' => $stance['heading'], 'pose' => 'stand', 'basis' => 'first_stance'];
                    if (! self::tick($s)) return null;
                    $compiles++;
                    $built = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
                    $checked = self::validate($s, $built);
                    $rank = self::rank($s, $checked['errors'], (float) $trial['score'], $candidate['camera']['best'] ?? null);
                    if (! self::passes($s, $checked['errors'], $rank)) continue;
                    $tried[$key] = $stance;

                    return ['rank' => $rank, 'built' => $built, 'checked' => $checked, 'candidate' => $candidate, 'option' => $trial, 'repair_kind' => 'stance'];
                }
            }
        }
        return null;
    }

    /**
     * @param  array<string, true|array<string, mixed>>  $tried  what the runtime repairs tried; the stances the runtime check saw, keyed binding|stanceKey()
     * @return bool whether a stance of the binding is no farther than RETRY_APART from one the runtime check refused
     */
    private static function nearRefused(array $tried, string $id, array $stance): bool
    {
        foreach ($tried as $key => $was) {
            if (is_array($was) && str_starts_with((string) $key, $id.'|')
                && hypot($was['position'][0] - $stance['position'][0], $was['position'][2] - $stance['position'][2]) < self::RETRY_APART['m']
                && abs(Moto3DCoordinates::normalizeDeg((float) $was['heading'] - (float) $stance['heading'] + 180.0) - 180.0) < self::RETRY_APART['turn_deg']
                && abs((float) ($was['hand_turn'] ?? 0.0) - (float) ($stance['hand_turn'] ?? 0.0)) < self::RETRY_APART['turn_deg']) {
                return true;
            }
        }

        return false;
    }

    /**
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
     * @param  bool  $forReach  whether a prop counts when a binding works on it where it stands rather than when a requirement reads it
     * @return array<int, array<string, mixed>> those resources, by their index in the execution
     */
    private static function turnable(array $s, array $execution, bool $forReach = false): array
    {
        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');
        $read = [];

        foreach ((array) ($s['plan']['composition']['required'] ?? []) as $item) {
            if (! $forReach && is_array($item) && ($item['mandatory'] ?? false) === true && in_array($item['scope'] ?? null, self::TURN_SCOPES, true) && is_string($item['runtime_ref'] ?? null)) {
                $read[$item['runtime_ref']] = true;
            }
        }

        foreach ((array) ($execution['bindings'] ?? []) as $binding) {
            $role = is_array($binding) ? (self::STANCE_ROLES[$binding['behavior_id'] ?? ''] ?? null) : null;
            $worked = $forReach && $role !== null ? ($binding['objects'][$role] ?? null) : null;

            if (is_string($worked)) {
                $read[$worked] = true;
            }
        }

        $kept = [];

        foreach ((array) ($s['continuity']['placed'] ?? []) as $row) {
            if (is_array($row) && is_string($row['item'] ?? null)) {
                $kept[$row['item']] = true;
            }
        }

        $out = [];

        foreach ((array) ($execution['resources'] ?? []) as $k => $resource) {
            $parent = (string) ($resource['parent_at_start'] ?? '');
            $turn = array_map('floatval', array_values((array) ($resource['rotation_deg'] ?? [0, 0, 0])));
            $evidence = (array) ($resource['evidence'][0] ?? []);

            if (isset($read[$resource['id'] ?? '']) && ! isset($kept[$resource['id']]) && str_starts_with($parent, 'object:') && isset($components[substr($parent, 7)]) && Moto3DStructure::vec3($resource['position'] ?? null)
                && array_filter($turn, static fn (float $angle): bool => abs($angle) > 1e-9) === []
                && str_contains((string) ($evidence['pointer'] ?? ''), '/states/frames/first/placements/') && preg_match('/^(in|on) object:/', (string) ($evidence['value'] ?? '')) === 1) {
                $out[$k] = $resource;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $layout  layout()
     * @return float how far the people of the best option of a layout fall short of their work: the shortfalls of its stances (short_m), summed; 0 without an option
     */
    private static function reachShort(array $layout): float
    {
        $short = 0.0;

        foreach ((array) ($layout['options'][0]['stances'] ?? []) as $stance) {
            $short += is_array($stance) ? (float) ($stance['short_m'] ?? 0.0) : 0.0;
        }

        return round($short, 6);
    }

    /**
     * @param  list<array{frame: int, position: list<float>, look_at: list<float>, focal_mm: float}>  $frames  typed_frames of the search
     * @return list<array<string, mixed>>
     */
    private static function turnVariants(array $s, array $execution, array $frames): array
    {
        if ($frames === []) {
            return [];
        }

        $out = [];

        foreach (self::turnable($s, $execution) as $k => $resource) {
            $base = self::framedShare($s, $execution, $frames, [$k]);
            $best = null;

            foreach (self::PROP_TURNS_DEG as $turn) {
                $trial = $execution;
                $trial['resources'][$k]['rotation_deg'] = [0.0, $turn, 0.0];

                if (! self::fitsSupport($s, $trial['resources'][$k])) {
                    continue;
                }

                $share = self::framedShare($s, $trial, $frames, [$k]);

                if ($share > ($best['share'] ?? $base) + 1e-6) {
                    $best = ['turn' => $turn, 'share' => $share, 'execution' => $trial];
                }
            }

            if ($best === null) {
                continue;
            }

            $best['execution']['resources'][$k]['assumption'] = trim((string) ($resource['assumption'] ?? '')).' Nguồn không ghi hướng của '.$resource['id'].' trên vật đỡ; bộ giải xoay nó '.$best['turn'].'° quanh trục đứng (bố trí vật còn tự do) để camera đã duyệt thấy '.round(100 * $best['share']).'% điểm của nó trong cửa sổ các yêu cầu bắt buộc, thay vì '.round(100 * $base).'% ('.self::VERSION.').';
            $out[] = $best['execution'];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $s  the search, as a copy: the layouts tried leave it as it was but for the stance candidates they count
     * @param  list<array{frame: int, position: list<float>, look_at: list<float>, focal_mm: float}>  $frames  typed_frames of the search
     * @param  float  $baseShort  reachShort() of the layout of the execution as the planner gave it
     * @return array{variants: list<array<string, mixed>>, tried: int} the reversed and turned executions and the stance candidates counted after the search
     */
    private static function reachTurns(array $s, array $vehicle, array $execution, array $frames, float $baseShort): array
    {
        if ($baseShort <= 1e-6) {
            return ['variants' => [], 'tried' => $s['tried'], 'stats' => $s['stats'] ?? []];
        }

        $reversed = self::reversedPaths($s, $vehicle, $execution, $baseShort);
        $s['tried'] = $reversed['tried'];
        $s['stats'] = $reversed['stats'];
        $floor = $reversed['execution'] === null ? $baseShort : $reversed['short'];
        $out = $reversed['execution'] === null ? [] : [$reversed['execution']];

        foreach (self::turnable($s, $execution, true) as $k => $resource) {
            $best = null;

            foreach (self::PROP_TURNS_DEG as $turn) {
                if (self::spent($s)) {
                    break;
                }

                $trial = $execution;
                $trial['resources'][$k]['rotation_deg'] = [0.0, $turn, 0.0];

                if (! self::fitsSupport($s, $trial['resources'][$k])) {
                    continue;
                }

                $s['execution'] = $trial;
                $s['sight'] = [];
                $short = self::reachShort(self::layout($s, $vehicle));
                $share = self::framedShare($s, $trial, $frames, [$k]);
                $rank = [round($short, 6), -round($share, 6)];

                if ($short < $floor - 1e-6 && ($best === null || $rank < $best['rank'])) {
                    $best = ['turn' => $turn, 'short' => $short, 'rank' => $rank, 'execution' => $trial];
                }
            }

            if ($best === null) {
                continue;
            }

            $best['execution']['resources'][$k]['assumption'] = trim((string) ($resource['assumption'] ?? '')).' Nguồn không ghi hướng của '.$resource['id'].' trên vật đỡ; bộ giải xoay nó '.$best['turn'].'° quanh trục đứng (bố trí vật còn tự do) để người làm việc với tới đường thao tác trên nó: thiếu tầm với '.round($best['short'], 3).' m thay vì '.round($baseShort, 3).' m ở hướng planner đặt ('.self::VERSION.').';
            $out[] = $best['execution'];
        }

        return ['variants' => $out, 'tried' => $s['tried'], 'stats' => $s['stats'] ?? []];
    }

    /**
     * @param  array<string, mixed>  $s  the search, as a copy
     * @param  float  $baseShort  reachShort() of the layout of the execution as the planner gave it
     * @return array{execution: ?array<string, mixed>, short: float, tried: int} the execution with its paths reversed (null when no reversal falls short less), its shortfall, and the stance candidates counted after the search
     */
    private static function reversedPaths(array $s, array $vehicle, array $execution, float $baseShort): array
    {
        $short = $baseShort;
        $changed = false;

        foreach ((array) ($execution['bindings'] ?? []) as $index => $binding) {
            $path = is_array($binding) ? array_values((array) ($binding['parameters']['path'] ?? [])) : [];

            if (self::spent($s) || $short <= 1e-6) {
                break;
            }

            if (! in_array($binding['behavior_id'] ?? null, self::FREE_DIRECTION, true) || count($path) < 2 || ! in_array('path', $s['open'][(string) ($binding['binding_id'] ?? '')] ?? [], true)) {
                continue;
            }

            $trial = $execution;
            $trial['bindings'][$index]['parameters']['path'] = array_reverse($path);
            $s['execution'] = $trial;
            $s['sight'] = [];
            $reversed = self::reachShort(self::layout($s, $vehicle));

            if ($reversed < $short - 1e-6) {
                $trial['assumptions'][] = ['path' => "/bindings/{$index}/parameters/path", 'basis' => 'Nguồn và luật không định chiều chạy của đường '.$binding['binding_id'].' (surface_paths: một dải dọc trục dài, chừa hai đầu); bộ giải chạy nó từ đầu kia để '.($binding['actor'] ?? '').' với tới: thiếu tầm với '.round($reversed, 3).' m thay vì '.round($short, 3).' m theo chiều planner đặt ('.self::VERSION.').'];
                $execution = $trial;
                $short = $reversed;
                $changed = true;
            }
        }

        return ['execution' => $changed ? $execution : null, 'short' => $short, 'tried' => $s['tried'], 'stats' => $s['stats'] ?? []];
    }

    /**
     * @param  array<string, mixed>  $resource  a prop of turnable(), its rotation_deg the turn tried
     * @return bool whether the prop at that turn stays wholly on the set object it stands in or on: every corner of its box (propBox()) turned about its origin and set at its place on the object lies inside the footprint of the object (size_m of its film set record, about the origin of the object); true when the film set gives the object no size
     */
    private static function fitsSupport(array $s, array $resource): bool
    {
        $parent = (string) ($resource['parent_at_start'] ?? '');
        $size = null;

        foreach ((array) ($s['shot']['film_set']['registry'] ?? []) as $row) {
            if (is_array($row) && ($row['runtime_ref'] ?? null) === $parent && is_array($row['size_m'] ?? null)) {
                $size = array_map('floatval', array_values($row['size_m']));
            }
        }

        $box = self::propBox((string) ($resource['prop_id'] ?? ''), (float) ($resource['scale'] ?? 1.0));

        if ($size === null || $box === null || ! Moto3DStructure::vec3($resource['position'] ?? null)) {
            return true;
        }

        $place = self::vec($resource['position']);
        $turn = (float) ($resource['rotation_deg'][1] ?? 0.0);

        foreach ([$box['min'][0], $box['max'][0]] as $x) {
            foreach ([$box['min'][2], $box['max'][2]] as $z) {
                $corner = self::add($place, Moto3DCoordinates::rotateByHeading([$x, 0.0, $z], $turn));

                if (abs($corner[0]) > $size[0] / 2 + 1e-6 || abs($corner[2]) > $size[2] / 2 + 1e-6) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $framing  turnVariants()
     * @param  list<array<string, mixed>>  $reaching  the variants of reachTurns()
     * @return list<array<string, mixed>> the variants of both, a variant of $reaching left out when one of $framing already turns every prop the same way and runs every path the same way
     */
    private static function turnQueue(array $framing, array $reaching): array
    {
        $turnsOf = static fn (array $execution): array => [
            array_map(static fn (array $resource): mixed => $resource['rotation_deg'] ?? null, (array) ($execution['resources'] ?? [])),
            array_map(static fn (mixed $binding): mixed => is_array($binding) ? ($binding['parameters']['path'] ?? null) : null, (array) ($execution['bindings'] ?? [])),
        ];
        $framed = array_map($turnsOf, $framing);
        $out = $framing;

        foreach ($reaching as $variant) {
            if (! in_array($turnsOf($variant), $framed, true)) {
                $out[] = $variant;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{frame: int, position: list<float>, look_at: list<float>, focal_mm: float}>  $frames  typed_frames of the search
     * @param  list<int>  $keys  the indices of the props in the execution
     * @return float the mean share of the points of those props (the 3×3×3 grid of the box of their parts, propBox(), and the paths the bindings run on them as their surface) inside the safe area of the frame (inFrame()), over the camera samples inside the frame windows of the mandatory requirements that read each (composition.required, TURN_SCOPES); 0 when nothing is read
     */
    private static function framedShare(array $s, array $execution, array $frames, array $keys): float
    {
        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');
        $shares = [];

        foreach ($keys as $k) {
            $resource = $execution['resources'][$k] ?? null;
            $component = is_array($resource) ? ($components[substr((string) ($resource['parent_at_start'] ?? ''), 7)] ?? null) : null;
            $box = is_array($resource) ? self::propBox((string) ($resource['prop_id'] ?? ''), (float) ($resource['scale'] ?? 1.0)) : null;

            if ($component === null || $box === null || ! Moto3DStructure::vec3($resource['position'] ?? null)) {
                continue;
            }

            $local = [];

            foreach ([0.0, 0.5, 1.0] as $a) {
                foreach ([0.0, 0.5, 1.0] as $b) {
                    foreach ([0.0, 0.5, 1.0] as $c) {
                        $local[] = [$box['min'][0] + $a * ($box['max'][0] - $box['min'][0]), $box['min'][1] + $b * ($box['max'][1] - $box['min'][1]), $box['min'][2] + $c * ($box['max'][2] - $box['min'][2])];
                    }
                }
            }

            foreach ((array) ($execution['bindings'] ?? []) as $binding) {
                if (is_array($binding) && ($binding['objects']['surface'] ?? null) === $resource['id']) {
                    foreach ((array) ($binding['parameters']['path'] ?? []) as $point) {
                        if (Moto3DStructure::vec3($point)) {
                            $local[] = self::vec($point);
                        }
                    }
                }
            }

            $turn = (float) ($resource['rotation_deg'][1] ?? 0.0);
            $at = self::vec($resource['position']);
            $world = array_map(static fn (array $point): array => self::add(self::vec($component['position']), Moto3DCoordinates::rotateByHeading(self::add($at, Moto3DCoordinates::rotateByHeading($point, $turn)), (float) ($component['heading_deg'] ?? 0))), $local);

            foreach ((array) ($s['plan']['composition']['required'] ?? []) as $item) {
                if (! is_array($item) || ($item['runtime_ref'] ?? null) !== $resource['id'] || ($item['mandatory'] ?? false) !== true || ! in_array($item['scope'] ?? null, self::TURN_SCOPES, true)) {
                    continue;
                }

                foreach ($frames as $frame) {
                    if ($frame['frame'] < (int) ($item['from_frame'] ?? 0) || $frame['frame'] >= (int) ($item['to_frame_exclusive'] ?? PHP_INT_MAX)) {
                        continue;
                    }

                    $inside = array_filter($world, static fn (array $point): bool => self::inFrame($frame['position'], $frame['look_at'], $point, $frame['focal_mm']));
                    $shares[] = count($inside) / count($world);
                }
            }
        }

        return $shares === [] ? 0.0 : round(array_sum($shares) / count($shares), 6);
    }

    /**
     * @return ?array{min: list<float>, max: list<float>} the box of the parts of a prop of the library in its own frame at a scale (a box, a sphere, a cylinder along its axis, a tube around its path; a turned part by the sphere around its middle that holds it), null when the library gives it no part
     */
    private static function propBox(string $propId, float $scale): ?array
    {
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];

        foreach ((array) (Moto3DPropCatalog::prop($propId)['parts'] ?? []) as $part) {
            $at = self::vec($part['position'] ?? [0, 0, 0]);
            $radius = max((float) ($part['radius'] ?? 0), (float) ($part['radius_top'] ?? 0));
            $axis = ['x' => 0, 'y' => 1, 'z' => 2][(string) ($part['axis'] ?? 'y')] ?? 1;
            $half = match ($part['shape'] ?? null) {
                'box' => array_map(static fn (mixed $value): float => (float) $value / 2, array_values((array) ($part['size'] ?? [0, 0, 0]))),
                'sphere' => [$radius, $radius, $radius],
                'cylinder' => array_map(static fn (int $k): float => $k === $axis ? (float) ($part['length'] ?? 0) / 2 : $radius, [0, 1, 2]),
                default => null,
            };
            $points = $half === null ? array_map(static fn (mixed $point): array => self::add($at, self::vec($point)), array_values(array_filter((array) ($part['path'] ?? []), 'is_array'))) : [$at];
            $half ??= [$radius, $radius, $radius];

            if (array_filter(array_map('floatval', array_values((array) ($part['rotation_deg'] ?? []))), static fn (float $angle): bool => abs($angle) > 1e-9) !== []) {
                $half = array_fill(0, 3, sqrt($half[0] ** 2 + $half[1] ** 2 + $half[2] ** 2));
            }

            foreach ($points as $point) {
                for ($k = 0; $k < 3; $k++) {
                    $min[$k] = min($min[$k], $point[$k] - $half[$k]);
                    $max[$k] = max($max[$k], $point[$k] + $half[$k]);
                }
            }
        }

        return is_finite($min[0]) ? ['min' => array_map(static fn (float $value): float => $value * $scale, $min), 'max' => array_map(static fn (float $value): float => $value * $scale, $max)] : null;
    }

    /**
     * A stance that loses its contact gives way to the best of those in reach that were rated under the approved camera (seenFirst()), then to the place nearest its wrists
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

                if (! self::tick($s)) {
                    break;
                }

                $compiles++;
                $trial = $option;
                $trial['params'][$id][$name] = $value;
                $tryBuilt = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
                $tryChecked = self::validate($s, $tryBuilt);

                if (self::repaired($tryChecked['errors'], $checked['errors'])) {
                    [$option, $built, $checked] = [$trial, $tryBuilt, $tryChecked];
                } else {
                    $spent[$id][$name] = true;
                }

                continue;
            }

            $target = null;
            $contactFirst = [
                ...array_filter($checked['errors'], static fn (array $error): bool => ($error['code'] ?? '') === 'execution.contact_lost'),
                ...array_filter($checked['errors'], static fn (array $error): bool => ($error['code'] ?? '') !== 'execution.contact_lost'),
            ];

            foreach ($contactFirst as $error) {
                $id = $error['binding_id'] ?? null;

                $stepShort = $error['code'] === 'execution.duration_conflict' && is_array($error['expected'] ?? null) && array_key_exists('min', $error['expected']);

                if (is_string($id) && ! $stepShort && in_array($error['code'], ['execution.contact_lost', 'execution.duration_conflict'], true) && isset($option['stances'][$id]) && ! ($option['stances'][$id]['given'] ?? false) && ! isset($used[$id]['done']) && count($used[$id] ?? []) < self::REPAIR_TRIES) {
                    $target = [$id, $error['code'], $error];

                    break;
                }
            }

            if ($target === null) {
                break;
            }

            [$id, $code, $error] = $target;
            $current = $option['stances'][$id];
            $previous = self::previousPlace($option, $s, $id);
            $effector = explode('.', (string) ($error['actual']['effector'] ?? ''));
            $miss = count($effector) === 2 && is_numeric($error['t_ms'] ?? null) ? ['hand' => $effector[1], 't_ms' => (int) $error['t_ms']] : null;
            $wrists = $code === 'execution.contact_lost' ? (self::wristTargets($s, $checked['compiled']['plan'], $id, $miss) ?: self::wristTargets($s, $checked['compiled']['plan'], $id)) : [];
            $pool = array_values(array_filter($s['sets'][$id] ?? [], static fn (array $stance): bool => ! isset($used[$id][self::stanceKey($stance)]) && self::stanceKey($stance) !== self::stanceKey($current)));
            $far = static fn (array $stance): float => $wrists === [] ? $stance['distance'] : max(array_map(static fn (array $wrist): float => hypot($wrist[0] - $stance['position'][0], $wrist[2] - $stance['position'][2]), $wrists));
            $seen = static fn (array $stance): array => ($stance['measured'] ?? false) === true && ($stance['short_m'] ?? 0.0) <= 0.0 ? [0, -$stance['score']] : [1, 0.0];
            usort($pool, static fn (array $a, array $b): int => $code === 'execution.contact_lost'
                ? [...$seen($a), round($far($a), 4), $a['distance'], $a['azimuth']] <=> [...$seen($b), round($far($b), 4), $b['distance'], $b['azimuth']]
                : [$previous === null ? 0 : round(hypot($a['position'][0] - $previous[0], $a['position'][2] - $previous[2]), 4), $a['azimuth']] <=> [$previous === null ? 0 : round(hypot($b['position'][0] - $previous[0], $b['position'][2] - $previous[2]), 4), $b['azimuth']]);
            $next = $pool[0] ?? null;

            if ($next === null) {
                $used[$id]['done'] = true;

                continue;
            }

            $used[$id][self::stanceKey($next)] = true;

            if (! self::tick($s)) {
                break;
            }

            $compiles++;
            $trial = $option;
            $trial['stances'][$id] = $next;

            foreach ($trial['starts'] as $person => $start) {
                if (($start['basis'] ?? null) === 'first_stance' && self::firstStanceOf($s, $person) === $id) {
                    $trial['starts'][$person] = ['position' => $next['position'], 'heading' => $next['heading'], 'pose' => 'stand', 'basis' => 'first_stance'];
                }
            }

            $tryBuilt = self::assemble($s, $candidate['vehicle'], $trial, $candidate['camera']['best'] ?? null);
            $tryChecked = self::validate($s, $tryBuilt);

            if (self::repaired($tryChecked['errors'], $checked['errors'])) {
                [$option, $built, $checked] = [$trial, $tryBuilt, $tryChecked];
            }
        }

        return [$option, $built, $checked];
    }

    /**
     * @param  list<array<string, mixed>>  $after  the errors of the trial
     * @param  list<array<string, mixed>>  $before  the errors of the option it repairs
     * @return bool whether the trial is kept: fewer lost contacts, or as many and fewer errors (the order of rank())
     */
    private static function repaired(array $after, array $before): bool
    {
        return [self::lostContacts($after), count($after)] < [self::lostContacts($before), count($before)];
    }

    /**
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

    /**
     * @param  ?array{hand: string, t_ms: int}  $miss  the hand and the instant a lost contact names: only its key counts (the pick-up of a part, keyed far from where the work is done, must not rank the stances that reach the work)
     * @return list<list<float>> where the wrists of the person of a binding are keyed inside it in a compiled plan (the work the hands do: it does not move with the stance)
     */
    private static function wristTargets(array $s, array $plan, string $bindingId, ?array $miss = null): array
    {
        $rows = array_values(array_filter($s['rows'], static fn (array $row): bool => $row['binding']['binding_id'] === $bindingId));

        if ($rows === []) {
            return [];
        }

        $binding = $rows[0]['binding'];
        $out = [];

        foreach ((array) $plan['tracks'] as $track) {
            $hands = $miss === null ? ["effector:{$binding['actor']}.hand_l", "effector:{$binding['actor']}.hand_r"] : ["effector:{$binding['actor']}.{$miss['hand']}"];

            if (in_array($track['target'], $hands, true) && $track['property'] === 'position') {
                foreach ($track['keys'] as $key) {
                    if ($key['t_ms'] > $binding['start_ms'] && $key['t_ms'] < $binding['end_ms'] && is_array($key['value']) && ($miss === null || (int) $key['t_ms'] === $miss['t_ms'])) {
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
                $properties = Moto3DBehaviorCatalog::behavior($binding['behavior_id'], Moto3DBehaviorCatalog::pinOf($execution))['parameters']['properties'] ?? [];
                $free = static fn (string $name): ?array => is_array($properties[$name] ?? null) && ! array_key_exists($name, (array) ($binding['parameters'] ?? [])) ? [(float) ($properties[$name]['minimum'] ?? 0), (float) ($properties[$name]['maximum'] ?? 0)] : null;
                $rows[] = ['index' => $index, 'binding' => $binding, 'behavior' => $behavior, 'turns' => $free('body_turn_deg'), 'hand_turns' => $free('hand_turn_deg')];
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
        $native = is_array($context['shot']['native_source'] ?? null) ? $context['shot']['native_source'] : ($context['source']['shot']['native_source'] ?? null);
        $people = array_values(array_map(static fn (array $person): string => (string) $person['id'], (array) ($plan['initial_state']['characters'] ?? [])));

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
            'timeline' => array_values(array_filter((array) ($context['source']['execution_inputs']['timeline_index'] ?? []), 'is_array')),
            'continuity' => is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : null,
            'group_headings' => is_array($context['group']['headings']['values'] ?? null) ? $context['group']['headings'] : null,
            'opening_after' => self::openingAfter($context['group']['opening_after'] ?? null),
            'footprint' => is_array($context['group']['footprint'] ?? null) && ($context['group']['footprint']['parts'] ?? null) === 'all' && is_string($context['group']['footprint']['basis'] ?? null) ? $context['group']['footprint'] : null,
            'budget' => array_merge(self::BUDGET, array_intersect_key((array) ($context['budget'] ?? []), self::BUDGET)),
            'tolerances' => is_array($context['tolerances'] ?? null) ? $context['tolerances'] : Moto3DTolerances::document(),
            'runtime_check' => is_callable($runtime) ? $runtime : null,
            'camera_plan' => is_callable($context['camera_plan'] ?? null) ? $context['camera_plan'] : null,
            'policy' => Moto3DRenderPolicy::mode($context['policy'] ?? null, Moto3DRenderPolicy::STRICT),
            'relaxed' => Moto3DRenderPolicy::relaxed(Moto3DRenderPolicy::mode($context['policy'] ?? null, Moto3DRenderPolicy::STRICT)),
            'people' => $people,
            'sides' => is_array($native) ? array_filter(array_combine($people, array_map(static fn (string $person): ?array => Moto3DFilmSet::standingSide($native, $person), $people))) : [],
        ];
    }

    /**
     * @param  mixed  $after  group.opening_after of the context (Video3DShotService::groupFrom()): the shot that opens in place after this one, planned on its own
     * @return ?array{shot_id: string, camera: array{position: list<float>, look_at: list<float>, focal_mm: float}, characters: array<string, list<list<list<float>>>>} its opening camera and, by id, the people that camera frames at its first frame with what its check frames of them there (the corners of the box of each thing, one point for a thing without a box) in the frame of their body (x to their left, y up from the floor, z ahead); null without one
     */
    private static function openingAfter(mixed $after): ?array
    {
        $camera = is_array($after) ? ($after['camera'] ?? null) : null;

        if (! is_string($after['shot_id'] ?? null) || ! is_array($camera) || ! Moto3DStructure::vec3($camera['position'] ?? null) || ! Moto3DStructure::vec3($camera['look_at'] ?? null) || ! is_numeric($camera['focal_mm'] ?? null)) {
            return null;
        }

        $characters = [];

        foreach ((array) ($after['characters'] ?? []) as $person) {
            $boxes = [];

            foreach (is_array($person) ? (array) ($person['framed'] ?? []) : [] as $corners) {
                $points = array_values(array_filter((array) $corners, static fn (mixed $point): bool => Moto3DStructure::vec3($point)));

                if ($points !== [] && count($points) === count((array) $corners)) {
                    $boxes[] = array_map(static fn (mixed $point): array => self::vec($point), $points);
                }
            }

            if (is_string($person['id'] ?? null) && $boxes !== []) {
                $characters[$person['id']] = $boxes;
            }
        }

        return $characters === [] ? null : ['shot_id' => $after['shot_id'], 'camera' => ['position' => self::vec($camera['position']), 'look_at' => self::vec($camera['look_at']), 'focal_mm' => (float) $camera['focal_mm']], 'characters' => $characters];
    }

    /**
     * @param  array<string, mixed>  $binding  a binding of the shot whose stance is searched
     * @return ?array{camera: array{position: list<float>, look_at: list<float>, focal_mm: float}, framed: list<list<list<float>>>} the opening camera of the shot that opens in place after this one and what its check frames of the person of the binding (opening_after), when that camera frames that person and this is their last binding with a stance (STANCE_ROLES) in the shot: the stance they are left on is where that shot opens them; null otherwise
     */
    private static function openingAhead(array $s, array $binding): ?array
    {
        $actor = (string) ($binding['actor'] ?? '');
        $framed = $s['opening_after']['characters'][$actor] ?? null;

        if ($framed === null) {
            return null;
        }

        foreach ($s['rows'] as $row) {
            if (($row['binding']['actor'] ?? null) === $actor && isset(self::STANCE_ROLES[$row['behavior']['id']]) && (int) $row['binding']['end_ms'] > (int) $binding['end_ms']) {
                return null;
            }
        }

        return ['camera' => $s['opening_after']['camera'], 'framed' => $framed];
    }

    /**
     * @param  array{camera: array{position: list<float>, look_at: list<float>, focal_mm: float}, framed: list<list<list<float>>>}  $ahead  openingAhead()
     * @param  list<float>  $root  the root of a standing person
     * @return float how far outside the opening frame of the next shot what it frames of the person shows when they stand at the root facing the heading, in half frames summed over the things it frames (boxOut()): 0 when all are in frame
     */
    private static function openingOut(array $ahead, array $root, float $heading): float
    {
        $camera = $ahead['camera'];
        $out = 0.0;

        foreach ($ahead['framed'] as $corners) {
            $placed = array_map(static function (array $corner) use ($root, $heading): array {
                $turned = Moto3DCoordinates::rotateByHeading($corner, $heading);

                return [$root[0] + $turned[0], $turned[1], $root[2] + $turned[2]];
            }, $corners);
            $out += self::boxOut($camera['position'], $camera['look_at'], $placed, $camera['focal_mm']);
        }

        return $out;
    }

    /**
     * @param  list<float>  $camera  where the camera stands
     * @param  list<float>  $look  the point it looks at
     * @param  list<list<float>>  $corners  the corners of a box, or one point
     * @return float how far outside the frame of that camera the box shows, measured as the camera check measures it (Moto3DCameraCompiler::outOfView()): 0 unless every corner lies beyond the same side of the view or behind the lens, else the offset of its nearest corner (frameOffset(), the larger of across and up) less the half frame inside, in half frames; INF behind the lens
     */
    private static function boxOut(array $camera, array $look, array $corners, float $focal): float
    {
        $forward = self::unit(self::sub($look, $camera));
        $right = self::unit([$forward[2], 0.0, -$forward[0]]);
        $up = [$right[1] * $forward[2] - $right[2] * $forward[1], $right[2] * $forward[0] - $right[0] * $forward[2], $right[0] * $forward[1] - $right[1] * $forward[0]];
        $dot = static fn (array $a, array $b): float => $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
        [$tanX, $tanY] = self::frameTangents($focal);
        $beyond = [true, true, true, true, true];

        foreach ($corners as $corner) {
            $at = self::sub($corner, $camera);
            $depth = $dot($at, $forward);
            $across = $dot($at, $right);
            $rise = $dot($at, $up);

            foreach ([$across - $tanX * $depth, -$across - $tanX * $depth, $rise - $tanY * $depth, -$rise - $tanY * $depth, -$depth] as $side => $past) {
                $beyond[$side] = $beyond[$side] && $past > 0.0;
            }
        }

        if (! in_array(true, $beyond, true)) {
            return 0.0;
        }

        return max(0.0, min(array_map(static fn (array $corner): float => max(self::frameOffset($camera, $look, $corner, $focal)), $corners)) - 1.0);
    }

    /** @return bool whether the candidate budget is used up: the search before the repair stops at searchLimit(), the repair goes on to the whole budget */
    private static function spent(array $s): bool
    {
        return $s['tried'] >= (($s['repairing'] ?? false) ? (int) $s['budget']['max_candidates'] : self::searchLimit($s));
    }

    /** @return int the candidates the search before the repair may try: the budget less the share of it BUDGET_GROUPS keeps for the repair after the first checks */
    private static function searchLimit(array $s): int
    {
        $total = (int) $s['budget']['max_candidates'];

        return $total - (int) round($total * self::BUDGET_GROUPS['repair'] / array_sum(self::BUDGET_GROUPS));
    }

    private static function tick(array &$s): bool
    {
        if (self::spent($s)) {
            return false;
        }

        $s['tried']++;
        $stage = (string) ($s['stage'] ?? 'layout');
        $s['stats']['groups'][$stage] = ($s['stats']['groups'][$stage] ?? 0) + 1;

        return true;
    }

    /**
     * @return list<array{position: list<float>, heading: float, position_fixed: bool, heading_basis: string, axis: ?string, zone: ?string, score: float, footprint_margin: float, distance_m: ?float}>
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
        $rolled = Moto3DStructure::vec3($continuity['position'] ?? null) && Moto3DCoordinates::finite($continuity['distance_m'] ?? null) ? (float) $continuity['distance_m'] : null;
        $handoff = null;
        $group = Moto3DCoordinates::finite($continuity['heading_deg'] ?? null) ? null : $s['group_headings'];
        $view = is_array($s['shot']['native_source'] ?? null) && ! ($s['no_view'] ?? false) ? Moto3DFilmSet::subjectView((array) $s['shot']['native_source'], array_values(array_filter((array) ($s['shot']['film_set']['registry'] ?? []), 'is_array'))) : null;
        $s['ride_room'] = [];
        $s['ride_fit'] = [];

        if (Moto3DStructure::vec3($fixed) && Moto3DCoordinates::finite($s['fixed']['/vehicle/heading_deg'] ?? null)) {
            $positions[] = [self::vec($fixed), true, (float) $s['fixed']['/vehicle/heading_deg'], false, 'support'];
        } elseif (Moto3DStructure::vec3($continuity['position'] ?? null)) {
            $positions[] = [self::vec($continuity['position']), true];
        } elseif (Moto3DStructure::vec3($fixed)) {
            $positions[] = [self::vec($fixed), true];
        } elseif ($lifted !== null) {
            $positions[] = [$lifted, true];
        } elseif ($s['stands'] !== []) {
            foreach ($s['stands'] as $stand) {
                $positions[] = [self::vec($stand['position']), false, null, false, null, false, $stand];
            }
        } else {
            $handoff = self::handoff($s, $group['values'] ?? null);

            if ($handoff !== null) {
                foreach ($group === null ? [$handoff] : $handoff['placements'] as $placed) {
                    $positions[] = [$placed['position'], false, $placed['heading'], true];
                }
            }

            foreach ($subjects as $zone) {
                $positions[] = [[(float) $zone['center'][0], (float) ($s['plan']['vehicle']['position'][1] ?? 0), (float) $zone['center'][1]], false];
            }

            $own = self::ownZone($s) ?? ($subjects[0] ?? null);
            $axis = $own === null ? null : ($s['axes'][$own['id']] ?? null);
            [$headings, $basis] = match (true) {
                $handoff !== null => [array_values(array_unique(array_column($handoff['placements'], 'heading'))), 'handoff'],
                $group !== null => [array_map('floatval', $group['values']), 'group'],
                $view !== null => [$view['headings'], 'source_view'],
                $axis === 'x' => [[90.0, 270.0], 'subject_axis'],
                $axis === 'y' => [[0.0, 180.0], 'subject_axis'],
                default => [array_map('floatval', self::FREE_HEADINGS), 'free'],
            };
            $corridor = self::rideCorridor($s, $headings, $own === null ? null : [(float) $own['center'][0], (float) ($s['plan']['vehicle']['position'][1] ?? 0), (float) $own['center'][1]]);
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

            foreach ($handoff === null ? $corridor : [] as $placed) {
                $positions[] = [$placed['position'], false, $placed['heading'], false, $basis, true];
            }
        }

        $out = [];
        $view = isset($positions[0][6]) ? null : $view;
        $warned = false;

        foreach ($positions as $entry) {
            if (($entry[5] ?? false) === true && $out !== []) {
                break;
            }

            [$position, $positionFixed] = $entry;
            $given = $entry[2] ?? null;
            $handed = ($entry[3] ?? false) === true;
            $stand = $entry[6] ?? null;
            $zone = self::zoneAt($subjects, $position);
            $axis = $stand['axis'] ?? ($zone === null ? null : ($s['axes'][$zone['id']] ?? null));
            [$headings, $basis] = match (true) {
                ($entry[4] ?? null) === 'support' => [[(float) $given], 'support'],
                Moto3DCoordinates::finite($continuity['heading_deg'] ?? null) => [[(float) $continuity['heading_deg']], 'continuity'],
                $given !== null => [[(float) $given], $entry[4] ?? ($group === null ? 'handoff' : 'group')],
                $group !== null => [array_map('floatval', $group['values']), 'group'],
                $view !== null => [$view['headings'], 'source_view'],
                $axis === 'x' => [[90.0, 270.0], 'subject_axis'],
                $axis === 'y' => [[0.0, 180.0], 'subject_axis'],
                default => [array_map('floatval', self::FREE_HEADINGS), 'free'],
            };
            $azimuth = self::cameraSource($s)['azimuth_deg'];

            if (count($headings) > 1 && $azimuth !== null && isset($stand['bearing_deg'])) {
                $apart = static fn (float $heading): float => abs(Moto3DCoordinates::normalizeDeg($heading + $azimuth - $stand['bearing_deg']) - 180.0);
                $least = min(array_map($apart, $headings));
                $headings = array_values(array_filter($headings, static fn (float $heading): bool => $apart($heading) <= $least + 1e-6));
            }

            if ($view !== null && in_array($basis, ['support', 'continuity', 'handoff', 'group'], true) && ! $warned) {
                $off = min(array_map(static fn (float $deg): float => abs(fmod(fmod((float) $headings[0] - $deg, 360.0) + 540.0, 360.0) - 180.0), $view['headings']));

                if ($off > $view['tolerance_deg']) {
                    $warned = true;
                    $s['notes'][] = ['severity' => 'warning'] + self::problem($s, 'planner.source_conflict', '/vehicle/heading_deg', 'bố cục của shot cho camera thấy xe '.self::VIEW_NAMES[$view['view']].' ('.implode(', ', array_unique(array_column($view['evidence'], 'phrase'))).'; camera ở phương vị '.$view['camera_azimuth_deg'].'° trong thế giới) nên xe cần hướng '.implode(' hoặc ', $view['headings']).'°, nhưng '.(['support' => 'chiều dài vật đỡ xe để xe hướng ', 'continuity' => 'shot trước để xe hướng '][$basis] ?? 'chuyến chạy nối sang shot sau cần xe hướng ').round((float) $headings[0], 2).'° (lệch '.round($off, 1).'°, cho phép '.$view['tolerance_deg'].'°) — '.($basis === 'support' ? 'giữ xe trên vật đỡ nguồn ghi' : 'giữ hướng nối cảnh, không xoay xe giữa hai shot').'; số camera của nguồn giữ nguyên.', ['view' => $view['view'], 'headings_deg' => $view['headings'], 'sources' => array_column($view['evidence'], 'pointer')], ['heading_deg' => round((float) $headings[0], 4), 'basis' => $basis]);
                }
            }

            foreach ($headings as $heading) {
                if (! self::tick($s)) {
                    break 2;
                }

                $at = $position;
                $boxes = self::vehicleBoxes($s, $at, $heading);
                [$floor, $blocked] = self::vehicleRoom($s, $boxes, $at);
                $nudge = null;

                if ($floor >= 0 && $blocked === [] && $s['footprint'] !== null) {
                    [$floor, $blocked] = self::vehicleRoom($s, self::vehicleBoxes($s, $at, $heading, true), $at);

                    if (($floor < 0 || $blocked !== []) && ! $positionFixed) {
                        $nudge = self::nudge($s, $at, $heading);
                    }

                    if ($nudge !== null) {
                        $at = $nudge['position'];
                        $boxes = self::vehicleBoxes($s, $at, $heading);
                        [$floor, $blocked] = [$nudge['floor_margin_m'], []];
                    }
                }

                if ($floor < 0 || $blocked !== []) {
                    $s['stats']['rejected'][$blocked === [] ? 'geometry' : 'collision'] = ($s['stats']['rejected'][$blocked === [] ? 'geometry' : 'collision'] ?? 0) + 1;
                    $s['dropped_vehicles'][] = ['position' => self::round6($at), 'heading' => $heading, 'fixed' => $positionFixed, 'basis' => $basis, 'floor_margin_m' => round($floor, 3), 'blocked_by' => $blocked] + ($s['footprint'] === null ? [] : ['footprint' => $s['footprint']['shot_id']]);

                    continue;
                }

                $swept = self::rideSweep($s, $at, $heading);

                if ($swept !== null) {
                    $s['stats']['rejected']['ride_path'] = ($s['stats']['rejected']['ride_path'] ?? 0) + 1;
                    $s['dropped_vehicles'][] = ['position' => self::round6($at), 'heading' => $heading, 'fixed' => $positionFixed, 'basis' => $basis, 'floor_margin_m' => $swept['floor_margin_m'], 'blocked_by' => $swept['blocked_by'], 'ride' => $swept] + ($s['footprint'] === null ? [] : ['footprint' => $s['footprint']['shot_id']]);

                    continue;
                }

                $inside = $zone === null ? 0.0 : self::insideZone($boxes, $zone);
                $out[] = ['position' => $at, 'heading' => $heading, 'position_fixed' => $positionFixed, 'heading_basis' => $basis, 'axis' => $axis, 'zone' => $zone['id'] ?? null, 'score' => min(0.0, $inside), 'footprint_margin' => round($inside, 4), 'distance_m' => $rolled, 'handed' => $handed]
                    + ($basis === 'source_view' ? ['view' => $view] : [])
                    + ($basis === 'group' ? ['group' => $group] : [])
                    + ($nudge === null ? [] : ['nudge' => ['from' => self::round6($position), 'shift_m' => $nudge['shift_m'], 'basis' => $s['footprint']['basis']]]);
            }
        }

        if ($group !== null && ! $group['holds']) {
            $s['notes'][] = ['severity' => 'warning'] + self::problem($s, 'planner.source_conflict', '/vehicle/heading_deg', 'xe chạy liền qua các shot của nhóm nhưng không hướng mở nào giữ được góc nhìn nguồn ghi ở mọi shot của nhóm: hướng '.implode(', ', $group['values']).'° lệch ít nhất, lệch lớn nhất '.$group['deviation_deg'].'° (cho phép '.$group['tolerance_deg'].'°) — giữ hướng lệch ít nhất; số camera của nguồn giữ nguyên.', ['views' => array_column($group['views'], 'view'), 'tolerance_deg' => $group['tolerance_deg']], ['deviation_deg' => $group['deviation_deg']]);
        }

        if ($view !== null && $handoff === null && $group === null && ! Moto3DCoordinates::finite($continuity['heading_deg'] ?? $s['fixed']['/vehicle/heading_deg'] ?? null) && array_filter($out, static fn (array $row): bool => $row['heading_basis'] === 'source_view') === []) {
            $s['no_view'] = true;
            $again = self::vehicles($s);
            unset($s['no_view']);
            $s['notes'][] = ['severity' => 'warning'] + self::problem($s, 'planner.solver_limit', '/vehicle/heading_deg', 'bố cục của shot cho camera thấy xe '.self::VIEW_NAMES[$view['view']].' ('.implode(', ', array_unique(array_column($view['evidence'], 'phrase'))).') nên xe cần hướng '.implode(' hoặc ', $view['headings']).'°, nhưng ở mọi chỗ đặt nguồn cho phép xe hướng đó ra khỏi sàn hoặc vướng vật — đặt xe theo trục vùng hoặc lưới hướng tự do; số camera giữ nguyên.', ['view' => $view['view'], 'headings_deg' => $view['headings'], 'sources' => array_column($view['evidence'], 'pointer')], ['headings_deg' => array_values(array_unique(array_column($again, 'heading')))]);

            return $again;
        }

        if ($handoff !== null) {
            $handed = array_values(array_filter($out, static fn (array $row): bool => $row['handed'] && $row['zone'] === $handoff['own'] && $row['footprint_margin'] >= 0.0));
            $onFloor = array_values(array_filter($out, static fn (array $row): bool => $row['handed']));

            if ($handed !== []) {
                $out = $handed;
            } elseif ($group !== null && $onFloor !== []) {
                $out = $onFloor;
                $s['notes'][] = ['severity' => 'warning'] + self::problem($s, 'planner.solver_limit', '/vehicle/position', "{$handoff['binding']['binding_id']} chạy tiếp sang {$handoff['next']['shot_id']} (vùng {$handoff['next']['zone']}) theo hướng của cả nhóm: với các hướng đó điểm xuất phát nằm trên sàn nhưng không trọn trong vùng {$handoff['own']} — kích thước vùng là giả định của thư viện bối cảnh (không phải số nguồn); giữ chỗ giao xe vào vùng {$handoff['next']['zone']} và hướng nhóm.", ['sources' => ["/shots/{$s['plan']['shot_id']}/uses/0/zone", "/shots/{$handoff['next']['shot_id']}/uses/0/zone"]], ['starts' => array_map(static fn (array $row): array => ['position' => self::round6($row['position']), 'heading_deg' => $row['heading'], 'footprint_margin' => $row['footprint_margin']], $onFloor)], $handoff['binding']);
            } else {
                $out = array_values(array_filter($out, static fn (array $row): bool => ! $row['handed']));
                $s['notes'][] = self::problem($s, 'planner.source_conflict', '/vehicle/position', "{$handoff['binding']['binding_id']} chạy tiếp sang {$handoff['next']['shot_id']}, shot đó mở ở vùng {$handoff['next']['zone']}: điểm đầu để xe vào vùng đó đúng ranh giới (".self::show(self::round6($handoff['position'])).") không nằm trọn trong vùng {$handoff['own']} của shot này hoặc vướng sàn, vật — giữ chỗ đặt ở tâm vùng; {$handoff['next']['shot_id']} sẽ mở ngoài vùng nguồn của nó.", ['sources' => ["/shots/{$s['plan']['shot_id']}/uses/0/zone", "/shots/{$handoff['next']['shot_id']}/uses/0/zone"]], ['start' => self::round6($handoff['position']), 'heading_deg' => $handoff['heading']], $handoff['binding']);
            }
        }

        usort($out, static fn (array $a, array $b): int => [$b['score'], $a['heading']] <=> [$a['score'], $b['heading']]);

        return $out;
    }

    /**
     * @param  ?list<float>  $given  the headings the group of the shot hands its opening (rideGroup() headings), null for the axis of the zone
     * @return ?array{position: list<float>, heading: float, own: string, next: array{shot_id: string, zone: string}, binding: array<string, mixed>, placements: list<array{position: list<float>, heading: float}>} null when no ride of the shot goes on into another zone of this location
     */
    private static function handoff(array $s, ?array $given = null): ?array
    {
        $zones = [];

        foreach ($s['instance_zones'] as $kind) {
            foreach ((array) $kind as $zone) {
                if (is_array($zone) && is_string($zone['id'] ?? null) && isset($zone['center'][1], $zone['size'][1])) {
                    $zones[$zone['id']] = $zone;
                }
            }
        }

        $opens = array_column($s['timeline'], null, 'id');
        $here = $opens[$s['plan']['shot_id'] ?? ''] ?? null;
        $location = $s['location']['id'] ?? null;
        $own = is_array($here) && is_string($here['zone'] ?? null) ? ($zones[$here['zone']] ?? null) : null;

        if ($own === null || ! is_string($location) || ($here['location'] ?? null) !== $location) {
            return null;
        }

        foreach ($s['rows'] as $row) {
            $next = $opens[(string) ($row['binding']['continues']['shot_id'] ?? '')] ?? null;
            $zone = is_array($next) && ($next['location'] ?? null) === $location && is_string($next['zone'] ?? null) && $next['zone'] !== $own['id'] ? ($zones[$next['zone']] ?? null) : null;

            if ($zone === null) {
                continue;
            }

            $axis = $s['axes'][$own['id']] ?? null;
            $headings = $given === null ? match ($axis) {
                'x' => [90.0, 270.0],
                'y' => [0.0, 180.0],
                default => array_map('floatval', self::FREE_HEADINGS),
            } : array_map('floatval', $given);
            $centre = [(float) $own['center'][0], (float) ($s['plan']['vehicle']['position'][1] ?? 0), (float) $own['center'][1]];
            $best = null;
            $placements = [];

            foreach ($headings as $heading) {
                $ride = Moto3DBehaviorCompiler::rideTravel($row['binding'], $heading);
                $corners = $ride === null ? [] : array_merge(...array_map(static fn (array $box): array => self::corners($box), self::vehicleBoxes($s, [0.0, 0.0, 0.0], $ride['heading_deg'])));

                if ($corners === []) {
                    continue;
                }

                $low = [min(array_column($corners, 0)), min(array_column($corners, 2))];
                $high = [max(array_column($corners, 0)), max(array_column($corners, 2))];
                $span = [
                    [$zone['center'][0] - $zone['size'][0] / 2 - $low[0], $zone['center'][0] + $zone['size'][0] / 2 - $high[0]],
                    [$zone['center'][1] - $zone['size'][1] / 2 - $low[1], $zone['center'][1] + $zone['size'][1] / 2 - $high[1]],
                ];

                if ($span[0][0] > $span[0][1] || $span[1][0] > $span[1][1]) {
                    continue;
                }

                $reach = self::add($centre, $ride['offset']);
                $end = [max($span[0][0], min($span[0][1], $reach[0])), $reach[1], max($span[1][0], min($span[1][1], $reach[2]))];
                $move = hypot($end[0] - $reach[0], $end[2] - $reach[2]);
                $offset = $given === null ? null : self::openingOffset($s, $heading);

                if ($offset !== null) {
                    $end = self::handoffEnd($s, $span, $end, $ride['offset'], $offset, $heading);
                }

                $placements[] = ['position' => self::sub($end, $ride['offset']), 'heading' => $heading];

                if ($best === null || $move < $best['move']) {
                    $best = ['position' => self::sub($end, $ride['offset']), 'heading' => $heading, 'move' => $move];
                }
            }

            if ($best !== null) {
                return ['position' => $best['position'], 'heading' => $best['heading'], 'own' => (string) $own['id'], 'next' => ['shot_id' => (string) $next['id'], 'zone' => (string) $next['zone']], 'binding' => $row['binding'], 'placements' => $placements];
            }
        }

        return null;
    }

    /**
     * @param  float  $heading  the heading of the vehicle at the first frame
     * @return ?list<float> the horizontal offset from the vehicle, in the world, of the opening of the approved typed camera of the shot (Moto3DCameraCompiler opening: spherical, its target the vehicle or a part of it, at its distance, around the azimuth of its frame — the vehicle, or a frame the film-set registry places); null for any other camera
     */
    private static function openingOffset(array $s, float $heading): ?array
    {
        $camera = (array) ($s['shot']['native_source']['camera'] ?? []);
        $onVehicle = static fn (mixed $ref): bool => is_string($ref) && ($ref === 'vehicle' || str_starts_with($ref, 'part:'));

        if (($camera['pose_mode'] ?? null) !== 'spherical' || ! $onVehicle($camera['target_ref'] ?? null) || ! Moto3DCoordinates::finite($camera['distance_m'] ?? null) || ! Moto3DCoordinates::finite($camera['azimuth_deg'] ?? null)) {
            return null;
        }

        $frame = (string) ($camera['frame_ref'] ?? '');
        $placed = $onVehicle($frame) ? null : Moto3DFilmSet::find(array_values(array_filter((array) ($s['shot']['native_source']['film_set']['registry'] ?? $s['shot']['film_set']['registry'] ?? []), 'is_array')), $frame);

        if (! $onVehicle($frame) && ! Moto3DCoordinates::finite($placed['transform']['heading_deg'] ?? null)) {
            return null;
        }

        $direction = Moto3DCoordinates::azimuthToDirection((float) $camera['azimuth_deg'] + ($onVehicle($frame) ? $heading : (float) $placed['transform']['heading_deg']));

        return [$direction[0] * (float) $camera['distance_m'], 0.0, $direction[2] * (float) $camera['distance_m']];
    }

    /**
     * @param  array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}  $span  the range of the end of the ride the next zone allows, x then z
     * @param  list<float>  $end  the end that needs the least move
     * @param  list<float>  $ride  where the ride ends relative to where it starts
     * @param  list<float>  $offset  openingOffset()
     * @return list<float> the end, among the least-move end and a HANDOFF_GRID × HANDOFF_GRID grid of the range, whose start keeps the footprint of the vehicle on the floor and the opening camera on the floor, the nearest to the least-move end; when no end keeps the camera on the floor, the one that leaves it least
     */
    private static function handoffEnd(array $s, array $span, array $end, array $ride, array $offset, float $heading): array
    {
        $floor = $s['zone']['floor'];

        if ($floor === null) {
            return $end;
        }

        $ends = [$end];

        for ($i = 0; $i < self::HANDOFF_GRID; $i++) {
            for ($j = 0; $j < self::HANDOFF_GRID; $j++) {
                $ends[] = [$span[0][0] + ($span[0][1] - $span[0][0]) * $i / max(1, self::HANDOFF_GRID - 1), $end[1], $span[1][0] + ($span[1][1] - $span[1][0]) * $j / max(1, self::HANDOFF_GRID - 1)];
            }
        }

        $best = null;

        foreach ($ends as $k => $one) {
            $start = self::sub($one, $ride);
            $camera = Moto3DCoordinates::rotateByHeading(self::sub(self::add($start, $offset), $floor['origin']), -(float) $floor['heading_deg']);
            $margin = round(min((float) $floor['half'][0] - abs($camera[0]), (float) $floor['half'][1] - abs($camera[2])), 4);
            $rank = [self::floorMargin($s, self::vehicleBoxes($s, $start, $heading)) >= 0.0 ? 0 : 1, $margin >= 0.0 ? 0 : 1, min(0.0, $margin) * -1, round(hypot($one[0] - $end[0], $one[2] - $end[2]), 4), $k];

            if ($best === null || $rank < $best['rank']) {
                $best = ['rank' => $rank, 'end' => $one];
            }
        }

        return $best['end'];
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
                $problems[] = self::problem($s, 'planner.unsupported_action', "/bindings/{$row['index']}", "bộ giải không tìm được điểm làm việc của {$binding['binding_id']} ({$behavior['id']}) qua bộ biên dịch — thiếu vai hoặc tham số mà bộ giải không tự lập.".(isset($probe['refusals'][$binding['binding_id']]) ? ' Bộ biên dịch báo: '.$probe['refusals'][$binding['binding_id']] : ''), null, ['binding_id' => $binding['binding_id']], $binding);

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

        $was = $s['stage'] ?? 'stance';
        $s['stage'] = 'pose';
        $options = self::combine($s, $people);
        $s['stage'] = $was;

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
     * @return array{work: array<string, list<float>>, frames: array<string, float>, seat: ?list<float>, vehicle_start: list<float>}
     */
    private static function probe(array &$s, array $vehicle): array
    {
        $plan = self::placeParts($s, self::withVehicle($s['plan'], $vehicle), $vehicle)[0];
        $ends = [];
        $tracks = [];
        $placed = [];
        $picks = [];
        $swung = [];
        $refusals = [];
        $wrists = [];
        $hands = [];
        $poses = [];
        $writing = [];

        $rested = self::placeResources($s, $s['execution'], $plan);

        foreach ([0, 180] as $azimuth) {
            $execution = $rested;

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
            $refusing = array_values(array_filter($compiled['problems'], static fn (array $problem): bool => in_array($problem['code'], ['execution.ref_missing', 'execution.parameter_invalid', 'execution.unsupported_behavior'], true)));
            $refused = array_fill_keys(array_map(static fn (array $problem): string => (string) $problem['binding_id'], $refusing), true);
            $refusals += array_column($refusing, 'message', 'binding_id');
            $tracks = [];

            foreach ($compiled['plan']['tracks'] as $track) {
                $tracks[$track['target'].'|'.$track['property']] = array_column($track['keys'], 'value', 't_ms');
            }

            $writing += $compiled['writing'] ?? [];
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

                $leave = $walk === null ? (int) $row['binding']['start_ms'] : (int) ($segments[$row['binding']['binding_id']][$walk]['start_ms'] ?? $row['binding']['start_ms']);
                $arrive = $walk === null ? (int) $row['binding']['start_ms'] : (int) ($segments[$row['binding']['binding_id']][$walk]['end_ms'] ?? $row['binding']['start_ms']);

                if (! isset($refused[$row['binding']['binding_id']])) {
                    $walked = self::walkedShare(is_array($keys) ? $keys : [], $leave, $arrive);
                    $tipped = $compiled['writing'][$row['binding']['binding_id']] ?? null;
                    $hands[$azimuth][$row['binding']['binding_id']] = array_values(array_map(static fn (array $key): array => ($tipped !== null && $key['hand'] === $tipped['hand'] ? ['position' => self::sub($key['position'], $tipped['off'])] : []) + $key + ['share' => $key['t'] >= $arrive ? null : round($walked($key['t']), 6)], array_filter(self::betweenHeldHands(self::handKeys($compiled['plan'], $row['binding']), (array) ($compiled['execution']['constraints'] ?? []), (string) $row['binding']['binding_id']), static fn (array $key): bool => $key['t'] > $leave || $key['t'] >= $arrive)));
                    $poses[$row['binding']['binding_id']][] = self::workingPose($row['behavior'], $row['binding'], $hands[$azimuth][$row['binding']['binding_id']]);
                }

                if (in_array($row['behavior']['id'], self::CARRIES, true) && is_array($keys)) {
                    $inside = array_filter($keys, static fn (int|string $t): bool => (int) $t >= (int) $row['binding']['start_ms'] && (int) $t <= $end && ((int) $t <= $leave || (int) $t >= $arrive), ARRAY_FILTER_USE_KEY);
                    ksort($inside);
                    $first = reset($inside);

                    foreach ($inside as $value) {
                        if ($first !== false && self::distance(self::vec($value), self::vec($first)) > Moto3DBehaviorCompiler::SAME_M) {
                            if ($azimuth === 0) {
                                $picks[$row['binding']['binding_id']] = [(float) $value[0], 0.0, (float) $value[2]];
                            } else {
                                $swung[$row['binding']['binding_id']] = [(float) $value[0], 0.0, (float) $value[2]];
                            }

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

        $pickTurns = [];

        foreach ($picks as $id => $pick) {
            if (isset($swung[$id], $work[$id], $ends[$id][0]) && self::distance($pick, $swung[$id]) > Moto3DBehaviorCompiler::SAME_M) {
                $centre = self::scale(self::add($pick, $swung[$id]), 0.5);
                $pickTurns[$id] = ['centre' => $centre, 'arm' => self::sub($pick, $centre), 'heading' => Moto3DCoordinates::directionToAzimuth(self::sub($work[$id], $ends[$id][0]))];
            }
        }

        $start = isset($tracks['vehicle|position']) ? self::vec(reset($tracks['vehicle|position'])) : $vehicle['position'];
        $seat = self::seat($s, $start, $vehicle['heading']);
        $reach = [];
        $rowsById = array_column(array_map(static fn (array $row): array => ['id' => (string) $row['binding']['binding_id'], 'row' => $row], $s['rows']), 'row', 'id');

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
                        $middle = self::scale(self::add($key['position'], $twin['position']), 0.5);
                        $off = isset($ends[$id][0], $work[$id]) ? Moto3DCoordinates::rotateByHeading(self::sub($key['position'], $middle), -self::facing($ends[$id][0], $work[$id], 0.0)) : [0.0, 0.0, 0.0];
                        $fixed[] = ['position' => $middle] + (($writing[$id]['hand'] ?? null) === $hand ? ['writing' => $writing[$id]] : (hypot($off[0], $off[2]) > Moto3DBehaviorCompiler::SAME_M ? ['off_m' => self::round6($off)] : [])) + $key;
                    }
                }
            }

            if (isset($writing[$id])) {
                $drawn = array_keys(array_filter($fixed, static fn (array $key): bool => isset($key['writing'])));
                $kept = array_map(static fn (int $n): int => $drawn[(int) round($n * (count($drawn) - 1) / 4)], $drawn === [] ? [] : range(0, 4));

                foreach (array_diff($drawn, $kept) as $n) {
                    $fixed[$n]['between'] = true;
                }
            }

            $named = array_values(array_unique(array_filter($poses[$id] ?? [], 'is_string')));
            $pose = in_array('lean', $named, true) ? 'lean' : ($named[0] ?? null);
            $own = $rowsById[$id] ?? null;
            $upright = $own !== null && Moto3DBehaviorCompiler::mustStand($s['plan'], $own['behavior'], $own['binding']) !== [];
            $rest = ($own['behavior']['id'] ?? null) === 'rest_hand' ? self::restSurface($s, $own['binding'], $vehicle) : null;
            $fixed = $rest === null ? $fixed : array_map(static fn (array $key): array => ['rest' => $rest] + $key, $keys);

            if ($fixed !== [] && $pose !== null) {
                $rests = $rest === null ? [] : [Moto3DBehaviorCompiler::REST_POSE];
                $reach[$id] = ['keys' => $fixed, 'poses' => match (true) {
                    $upright => ['lean', 'deep_lean', ...$rests],
                    $pose === 'lean' => ['lean', 'deep_lean', ...$rests, 'crouch', 'deep_crouch'],
                    default => [$pose, 'deep_crouch'],
                }];
            }
        }

        return ['work' => $work, 'frames' => $frames, 'placed' => $placed, 'picks' => $picks, 'pick_turns' => $pickTurns, 'refusals' => $refusals, 'wrists' => $wrists, 'reach' => $reach, 'seat' => $seat, 'vehicle_start' => $start, 'vehicle_track' => $tracks['vehicle|position'] ?? []];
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
     * @param  array<string, mixed>  $binding  a rest_hand binding
     * @param  array<string, mixed>  $vehicle  the placement of the vehicle
     * @return ?list<array{middle: list<float>, normal: list<float>, gap: float}> the places of the part the hand can rest on (Moto3DBehaviorCompiler::restPlaces()), in the world; null when the contact is no point of a part the model builds
     */
    private static function restSurface(array $s, array $binding, array $vehicle): ?array
    {
        $point = $s['points'][(string) ($binding['objects']['contact'] ?? '')] ?? null;
        $frame = is_array($point) ? (string) ($point['frame'] ?? '') : '';
        $part = str_starts_with($frame, 'part:') ? ($s['parts'][substr($frame, 5)] ?? null) : null;

        if (! is_array($part['part']['generator'] ?? null) || ! $part['built']) {
            return null;
        }

        $places = Moto3DBehaviorCompiler::restPlaces($part['part'], Moto3DBehaviorCompiler::partAtRest($part['part'], $vehicle), self::heightOf($s, (string) $binding['actor']));

        return $places === [] ? null : $places;
    }

    /**
     * @param  array<string, mixed>  $key  a wrist key of the work (reachMiss())
     * @param  list<float>  $root  where the person stands
     * @param  float  $h  the height of the person (heightOf())
     * @param  ?list<float>  $shoulder  the shoulder of that arm in the posture of the work: a hand that draws turns on about its tool where that shoulder would not reach its wrist (drawnHand())
     * @return list<float> where that wrist is for a person who stands there: a hand that rests on a part lies at the place of it nearest the shoulder, the hands of a load keep their width across the person, a wrist off the thing it works with (off_m, for a heading of 0) turns around it with the person, the wrist of a hand that draws with a tool in its fingers (writing) lies where that person holds it from the point drawn, any other key stays where it is. A key marked between lies among others of the same stroke, which the reach is read at (reachMiss())
     */
    private static function wristAt(array $key, array $root, float $heading, float $h, ?array $shoulder = null): array
    {
        if (isset($key['rest'])) {
            return Moto3DBehaviorCompiler::restOn($key['rest'], $root, $heading, (string) $key['hand'], $h)['wrist'];
        }

        if (isset($key['writing'])) {
            return self::drawnHand($key, $root, $heading, $h, $shoulder)['wrist'];
        }

        $position = isset($key['off_m']) ? self::add(self::vec($key['position']), Moto3DCoordinates::rotateByHeading(self::vec($key['off_m']), $heading)) : self::vec($key['position']);

        return isset($key['side_m']) ? self::add($position, Moto3DCoordinates::rotateByHeading([(float) $key['side_m'], 0.0, 0.0], $heading)) : $position;
    }

    /**
     * @param  array<string, mixed>  $key  a wrist key that draws (wristAt())
     * @param  ?list<float>  $shoulder  the shoulder of that arm, in the world
     * @return array{wrist: list<float>, back: list<float>} where its wrist is and which way its knuckles point away from it (Moto3DBehaviorCompiler::writingHand())
     */
    private static function drawnHand(array $key, array $root, float $heading, float $h, ?array $shoulder): array
    {
        $tip = self::vec($key['position']);
        $hand = Moto3DBehaviorCompiler::writingHand(self::gripAt($key, $root, $heading, $h), $shoulder === null ? null : self::sub($shoulder, $tip), self::armLength($h));

        return ['wrist' => self::add($tip, $hand['wrist'])] + $hand;
    }

    /** @return array{off: list<float>, axes: list<list<float>>, pocket: list<float>, back: list<float>, roll: float} how a person who stands there holds the tool of a wrist key that draws (Moto3DBehaviorCompiler::writingGrip()) */
    private static function gripAt(array $key, array $root, float $heading, float $h): array
    {
        $at = [$key['writing']['hold']['resource'], $key['writing']['hand'], $key['writing']['path'][0], $key['writing']['turn_deg'] ?? 0.0, $root, $heading, $h];
        self::$written = (self::$written['at'] ?? null) === $at ? self::$written : ['at' => $at, 'grip' => Moto3DBehaviorCompiler::writingGrip($key['writing'], $root, $heading, $h)];

        return self::$written['grip'];
    }

    /** @return float the length of the arm of a person of that height, in metres */
    private static function armLength(float $h): float
    {
        return (Moto3DBehaviorCompiler::BODY['upper_arm'] + Moto3DBehaviorCompiler::BODY['lower_arm']) * $h;
    }

    private static function betweenHeldHands(array $keys, array $constraints, string $bindingId): array
    {
        foreach ($constraints as $hold) {
            if (($hold['binding_id'] ?? null) !== $bindingId || ($hold['kind'] ?? null) !== 'two_hand_hold' || ! isset($hold['params']['offset_l'], $hold['params']['offset_r'])) {
                continue;
            }

            $wrists = [];

            foreach ($keys as $key) {
                $wrists[$key['t']][$key['hand']] = $key['position'];
            }

            foreach ($keys as $n => $key) {
                if ($key['t'] >= $hold['start_ms'] && $key['t'] <= $hold['end_ms'] && isset($wrists[$key['t']]['hand_l'], $wrists[$key['t']]['hand_r'])) {
                    $keys[$n]['position'] = self::scale(self::add($wrists[$key['t']]['hand_l'], $wrists[$key['t']]['hand_r']), 0.5);
                    $keys[$n]['side_m'] = ($key['hand'] === 'hand_l' ? 0.5 : -0.5) * self::distance($wrists[$key['t']]['hand_l'], $wrists[$key['t']]['hand_r']);
                }
            }
        }

        return $keys;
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
     * @param  ?array{keys: list<array{hand: string, t: int, position: list<float>, share: ?float}>, poses: list<string>}  $reach
     * @param  ?array{position: list<float>, heading: float}  $before  where the person stands before the walk to the stance
     * @param  float  $h  the height of the person (heightOf())
     */
    private static function reachMiss(?array $reach, array $root, float $heading, ?array $before = null, float $h = Moto3DBehaviorCompiler::HEIGHT_M): float
    {
        if ($reach === null) {
            return -INF;
        }

        $arm = self::armLength($h);
        $best = INF;
        $keys = [];

        foreach ($reach['keys'] as $key) {
            if (($key['between'] ?? false) === true) {
                continue;
            }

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

        $wrists = array_map(static fn (array $row): ?array => isset($row[0]['writing']) ? null : self::wristAt($row[0], $row[1], $row[2], $h), $keys);

        foreach ($reach['poses'] as $pose) {
            $worst = -INF;

            foreach ($keys as $n => [$key, $root, $heading]) {
                $shoulder = self::shoulderAt($root, $heading, $pose, (string) $key['hand'], $h);
                $worst = max($worst, $wrists[$n] === null
                    ? self::distance(self::wristAt($key, $root, $heading, $h, $shoulder), $shoulder) + Moto3DBehaviorCompiler::HOLD_REACH_MARGIN_M - $arm
                    : self::distance($wrists[$n], $shoulder) - $arm);
            }

            $best = min($best, $worst);
        }

        return $best;
    }

    /**
     * @param  list<float>  $root  where the person stands
     * @param  string|array{0: list<float>, 1: float}  $pose  a working pose of Moto3DBehaviorCompiler::POSES, or one between two of them
     * @param  string  $hand  hand_l or hand_r: the side of the shoulder
     * @param  float  $h  the height of the person (heightOf())
     * @return list<float> the world shoulder joint of that side, as the compiler places it (pelvis, spine at 0.4 of the pitch, chest at the pitch of the pose)
     */
    private static function shoulderAt(array $root, float $heading, string|array $pose, string $hand, float $h): array
    {
        $body = Moto3DBehaviorCompiler::BODY;
        [$pelvis, $pitch] = is_array($pose) ? $pose : Moto3DBehaviorCompiler::POSES[$pose];
        $spine = deg2rad(0.4 * $pitch);
        $chest = deg2rad($pitch);
        $rise = $body['shoulder_rise'] * $h;
        $local = [
            ($hand === 'hand_l' ? 1 : -1) * $body['shoulder_half_width'] * $h,
            $pelvis[1] * $h + $body['spine_offset'] * $h + $body['spine_length'] * $h * cos($spine) + $rise * cos($chest),
            $pelvis[2] * $h + $body['spine_length'] * $h * sin($spine) + $rise * sin($chest),
        ];

        return self::add([$root[0], $root[1], $root[2]], Moto3DCoordinates::rotateByHeading($local, $heading));
    }

    /**
     * @param  array<string, mixed>  $binding  the stance binding of the person
     * @param  list<float>  $position  a stance of it
     * @param  ?array{keys: list<array{hand: string, position: list<float>, share?: ?float}>, poses: list<string>}  $reach  the wrist keys of its work (reachMiss())
     * @param  float  $h  the height of the person (heightOf())
     * @return float the share of the pairs of a camera sample and a wrist key on which the arm covers the work; 0 when the camera is not typed or without a sight or keys. A hand that draws is left to requiredHands(), which reads it where the fingers hold the tool
     */
    private static function stanceArmBlocks(array $s, array $binding, array $position, float $heading, ?array $reach, float $h): float
    {
        $keys = array_values(array_filter((array) ($reach['keys'] ?? []), static fn (array $key): bool => ($key['share'] ?? null) === null && ! isset($key['writing']) && in_array($key['hand'] ?? null, ['hand_l', 'hand_r'], true)));
        $pose = (string) ($reach['poses'][0] ?? '');

        if ($s['camera_plan'] === null || $keys === [] || ! isset(Moto3DBehaviorCompiler::POSES[$pose])) {
            return 0.0;
        }

        $from = (float) $binding['start_ms'];
        $to = INF;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $binding['actor'] && (float) $row['binding']['start_ms'] > $from) {
                $to = min($to, (float) $row['binding']['start_ms']);
            }
        }

        $samples = array_values(array_filter((array) ($s['sight'] ?? []), static fn (array $row): bool => $row['t'] >= $from - 1e-6 && $row['t'] <= $to + 1e-6));

        if ($samples === []) {
            return 0.0;
        }

        $shoulders = ['hand_l' => self::shoulderAt($position, $heading, $pose, 'hand_l', $h), 'hand_r' => self::shoulderAt($position, $heading, $pose, 'hand_r', $h)];
        $short = static function (array $from, array $to): array {
            $length = self::distance($from, $to);

            return $length <= self::SIGHT_NEAR_M ? $from : self::add($from, self::scale(self::sub($to, $from), ($length - self::SIGHT_NEAR_M) / $length));
        };
        $covered = 0;
        $wrists = array_map(static fn (array $key): array => self::wristAt($key, $position, $heading, $h), $keys);

        foreach ($samples as $row) {
            foreach ($keys as $n => $key) {
                $wrist = $wrists[$n];
                $shoulder = $shoulders[$key['hand']];

                if (self::segmentGap($row['position'], $short($row['position'], $wrist), $shoulder, $short($shoulder, $wrist)) < self::ARM_SIGHT_RADIUS_M) {
                    $covered++;
                }
            }
        }

        return round($covered / (count($samples) * count($keys)), 6);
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
        $atWork = $own !== [] && self::opensAtWork($s, $own[0]);
        $continued = $atWork && ! self::heldBefore($s, $own[0]) ? null : $continued;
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

        if ($start === null && $head === $own[0] && ! $atWork && ($head['behavior']['id'] === 'walk_to' || $carry)) {
            $chains = self::walkStarts($s, $vehicle, $head, $sets[$headId], $points[$headId]['point']);
        }

        $turning = ($start['basis'] ?? null) === 'pick' ? ($probe['pick_turns'][$headId] ?? null) : null;
        $boxes = $turning === null ? [] : self::vehicleBoxes($s, $vehicle['position'], (float) $vehicle['heading']);

        foreach ($stanceRows as $at => $row) {
            $id = $row['binding']['binding_id'];
            $next = [];
            $pool = self::stancePool($sets[$id], isset($stanceRows[$at + 1]) ? $points[$stanceRows[$at + 1]['binding']['binding_id']]['point'] : null, max(1, 4 * (int) $s['budget']['keep']));
            $origins = [];

            foreach ($at === 0 && $turning !== null ? $pool : [] as $n => $stance) {
                $from = self::round6(self::add($turning['centre'], Moto3DCoordinates::rotateByHeading($turning['arm'], (float) $stance['heading'] - (float) $turning['heading'])));
                $origins[$n] = ['position' => $from, 'heading' => self::facing($from, $turning['centre'], (float) $stance['heading'] + 180.0), 'pose' => 'stand', 'basis' => 'pick', 'clear' => self::blocked($s, $boxes, $from, self::BODY_RADIUS_M) === null];
            }

            foreach ($chains as $chain) {
                foreach ($pool as $n => $stance) {
                    if (! self::tick($s)) {
                        break 2;
                    }

                    $origin = $origins[$n] ?? null;

                    if ($origin !== null && ! $origin['clear']) {
                        continue;
                    }

                    $last = $origin['position'] ?? $chain['last'];
                    $walk = $last === null ? null : self::walk($s, $vehicle, $row, $last, $stance['position']);

                    if ($walk !== null && ! $walk['ok']) {
                        continue;
                    }

                    $was = $origin['heading'] ?? $chain['heading'] ?? ($chain['start']['heading'] ?? null);
                    $underway = $last === null || $was === null ? -INF : self::reachMiss(self::handTurned((array) ($points[$id]['reach'] ?? []), (float) ($stance['hand_turn'] ?? 0.0)) ?: null, $stance['position'], (float) $stance['heading'], ['position' => $last, 'heading' => (float) $was], self::heightOf($s, $person));
                    $late = is_finite($underway) ? max(0.0, max(0.0, $underway - Moto3DBehaviorCompiler::REACH_SLACK_M) - (float) ($stance['short_m'] ?? 0.0)) : 0.0;
                    $spin = $was !== null && self::spins((float) $was, (float) $stance['heading']) ? self::SPIN_PENALTY : 0.0;
                    $next[] = ['stances' => $chain['stances'] + [$id => $stance], 'last' => $stance['position'], 'heading' => $stance['heading'], 'score' => $chain['score'] + $stance['score'] - self::REACH_PENALTY * $late - $spin - ($walk === null ? 0.0 : $walk['metres'] * 0.2), 'walks' => $walk === null ? $chain['walks'] : [...$chain['walks'], $walk], 'start' => $origin === null ? $chain['start'] : array_diff_key($origin, ['clear' => true])];
                }
            }

            if ($next === []) {
                foreach ($chains as $chain) {
                    foreach ($pool as $n => $stance) {
                        $origin = $origins[$n] ?? null;
                        $last = $origin['position'] ?? $chain['last'];
                        $walk = $last === null ? null : self::walk($s, $vehicle, $row, $last, $stance['position']);
                        $next[] = ['stances' => $chain['stances'] + [$id => $stance], 'last' => $stance['position'], 'score' => $chain['score'] - 50.0 - ($origin !== null && ! $origin['clear'] ? 50.0 : 0.0) - ($walk === null ? 0.0 : $walk['metres']), 'walks' => $walk === null ? $chain['walks'] : [...$chain['walks'], $walk], 'start' => $origin === null ? $chain['start'] : array_diff_key($origin, ['clear' => true]), 'unfit' => [...($chain['unfit'] ?? []), $id]];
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
     * @param  array<string, mixed>  $row  the first binding of a person
     * @return bool whether the source opens the shot with the person already at that work: it sets a part (CARRIES) the person holds at the first frame (holdsPart()) while standing at the vehicle (Moto3DFilmSet::standsAtVehicle()), so no walk brings it there
     */
    private static function opensAtWork(array $s, array $row): bool
    {
        return in_array($row['behavior']['id'], self::CARRIES, true) && self::holdsPart($s, $row) && is_array($s['shot']['native_source'] ?? null)
            && Moto3DFilmSet::standsAtVehicle($s['shot']['native_source'], (string) $row['binding']['actor'], array_values((array) ($s['manifest']['parts'] ?? [])));
    }

    /** @return bool whether the shot before ended with every part of the binding already in the hands of its person: the hold goes on across the cut, so does the place of the person; a part that came to them in between says they moved off the screen */
    private static function heldBefore(array $s, array $row): bool
    {
        $parents = array_column(array_filter((array) ($s['continuity']['parts'] ?? []), 'is_array'), 'parent', 'part_id');

        foreach (['part', 'part_2'] as $role) {
            $ref = $row['binding']['objects'][$role] ?? null;

            if (is_string($ref) && ! str_starts_with((string) ($parents[substr($ref, 5)] ?? ''), 'hand:'.$row['binding']['actor'].'.')) {
                return false;
            }
        }

        return true;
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
            $near = array_values(array_filter($stances, static fn (array $stance): bool => (float) ($stance['turn'] ?? 0.0) === 0.0));
            usort($near, static fn (array $a, array $b): int => [round(hypot($a['position'][0] - $then[0], $a['position'][2] - $then[2]), 4), $a['distance'], $a['azimuth']] <=> [round(hypot($b['position'][0] - $then[0], $b['position'][2] - $then[2]), 4), $b['distance'], $b['azimuth']]);
            $seen = array_fill_keys(array_map(self::stanceKey(...), $pool), true);

            foreach (array_slice($near, 0, $size) as $stance) {
                if (! isset($seen[self::stanceKey($stance)])) {
                    $pool[] = $stance;
                }
            }
        }

        return $pool;
    }

    /** @return string what tells one stance of a binding from another: where it stands and how far the body, and a hand about its tool, are turned there */
    private static function stanceKey(array $stance): string
    {
        return $stance['azimuth'].'|'.$stance['distance'].'|'.(float) ($stance['turn'] ?? 0.0).'|'.(float) ($stance['hand_turn'] ?? 0.0);
    }

    /**
     * @param  array<string, mixed>  $reach  reachMiss(), or nothing
     * @return array<string, mixed> the same work with the hand that draws turned that far about its tool; a hand that is not turned keeps the turn its work was compiled with
     */
    private static function handTurned(array $reach, float $turn): array
    {
        foreach ($turn === 0.0 ? [] : (array) ($reach['keys'] ?? []) as $n => $key) {
            if (isset($key['writing'])) {
                $reach['keys'][$n]['writing']['turn_deg'] = $turn;
            }
        }

        return $reach;
    }

    /**
     * @param  array<string, mixed>  $place  placeOf()
     * @return float how far the wrist of a hand that draws bends at the most, in degrees, over the work of a person who stands there; 0 for a work that draws nothing
     */
    private static function wristBend(array $place): float
    {
        $most = 0.0;

        foreach (array_filter($place['keys'], static fn (array $key): bool => isset($key['tip'])) as $key) {
            $forearm = null;

            foreach (self::bodySolids($place, (float) $key['t'], $place['height_m']) as $solid) {
                if ($solid[3] === 'hand' && $solid[4] === $key['hand']) {
                    $along = self::unit(self::sub($forearm[0], $solid[0]));
                    $most = max($most, rad2deg(acos(max(-1.0, min(1.0, array_sum(array_map(static fn (float $a, float $b): float => $a * $b, $along, $solid[5])))))));
                }

                $forearm = $solid;
            }
        }

        return $most;
    }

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
                    if (! self::tick($s)) {
                        break 3;
                    }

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
     * @return list<array{azimuth: float, distance: float, position: list<float>, heading: float, score: float, zone: ?string}> best first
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

            return [['azimuth' => $azimuth, 'distance' => $distance, 'position' => $position, 'heading' => Moto3DCoordinates::normalizeDeg(self::facing($position, $point, $azimuth + $work['frame']) + (float) ($binding['parameters']['body_turn_deg'] ?? 0)), 'score' => 0.0, 'zone' => null, 'given' => true]];
        }

        $scene = [
            'works' => array_values(array_filter((array) ($s['instance_zones']['subject'] ?? []), static fn (mixed $zone): bool => is_array($zone) && ($zone['kind'] ?? null) === 'work')),
            'boxes' => self::vehicleBoxes($s, $vehicle['position'], $vehicle['heading']),
            'ahead' => self::openingAhead($s, $binding),
            'side' => $s['sides'][$person] ?? null,
            'upright' => self::shownUpright($s, $person, $binding),
        ];
        $out = [];

        $distances = array_map(static fn (float $share): float => round(min($work['range'][1], max($work['range'][0], $work['default'] * $share)), 4), self::STANCE_SHARES);

        for ($d = $work['range'][0]; $d <= $work['range'][1] + 1e-9; $d += self::STANCE_STEP_M) {
            $distances[] = round($d, 4);
        }

        $step = ($s['sight'] ?? []) === [] ? self::STANCE_STEP_DEG : self::SIGHT_STANCE_STEP_DEG;

        foreach (array_values(array_unique($distances)) as $distance) {
            for ($k = 0; $k < 360 / $step; $k++) {
                if (! self::tick($s)) {
                    break 2;
                }

                $stance = self::stanceAt($s, $work, $person, $scene, (float) ($k * $step), $distance, 0.0);

                if ($stance !== null) {
                    $out[] = $stance;
                }
            }
        }

        usort($out, self::betterStance(...));

        return self::seenFirst($s, $work, $person, $scene, [...$out, ...self::turnedStances($s, $work, $person, $scene, $out)]);
    }

    /** @return int the order of two stances of a binding: the higher score, then the nearer, then the lower azimuth, then the body turned less, then the hand turned less about its tool */
    private static function betterStance(array $a, array $b): int
    {
        [$mine, $other] = [(float) ($a['hand_turn'] ?? 0.0), (float) ($b['hand_turn'] ?? 0.0)];

        return [$b['score'], $a['distance'], $a['azimuth'], abs($a['turn']), $a['turn'], abs($mine), $mine] <=> [$a['score'], $b['distance'], $b['azimuth'], abs($b['turn']), $b['turn'], abs($other), $other];
    }

    /**
     * @param  array<string, mixed>  $work  layout() points of the binding
     * @param  array{works: list<array<string, mixed>>, boxes: list<array<string, mixed>>, ahead: ?array<string, mixed>, side: ?array<string, mixed>, upright: bool}  $scene  what every place of the binding is rated against
     * @param  float  $world  the world azimuth of the place around the point worked at
     * @param  float  $turn  how far the body is turned on the spot from facing that point (positive to the left of the person)
     * @return ?array<string, mixed> the stance with its score, null when a solid takes the place or the person would draw on a surface from its back
     */
    private static function stanceAt(array &$s, array $work, string $person, array $scene, float $world, float $distance, float $turn, float $handTurn = 0.0): ?array
    {
        $work['reach'] = self::handTurned((array) ($work['reach'] ?? []), $handTurn) ?: null;
        $point = $work['point'];
        $binding = $work['row']['binding'];
        $side = $scene['side'];
        $direction = Moto3DCoordinates::azimuthToDirection($world);
        $position = [$point[0] + $direction[0] * $distance, 0.0, $point[2] + $direction[2] * $distance];

        if (self::blocked($s, $scene['boxes'], $position, self::BODY_RADIUS_M) !== null) {
            $s['stats']['rejected']['collision'] = ($s['stats']['rejected']['collision'] ?? 0) + 1;

            return null;
        }

        $height = self::heightOf($s, $person);
        $facing = self::facing($position, $point, $world);
        $heading = $turn === 0.0 ? $facing : Moto3DCoordinates::normalizeDeg($facing + $turn);

        if (self::behindDrawing($work['reach'] ?? null, $position, $heading, $height)) {
            $s['stats']['rejected']['geometry'] = ($s['stats']['rejected']['geometry'] ?? 0) + 1;

            return null;
        }

        $share = $distance / max(1e-9, $work['default']);
        $zone = self::zoneAt($scene['works'], $position);
        $far = $work['wrists'] === [] ? 0.0 : max(array_map(static fn (array $wrist): float => hypot($wrist[0] - $position[0], $wrist[2] - $position[2]), $work['wrists']));
        $toward = $turn === 0.0 ? $point : self::add($position, Moto3DCoordinates::rotateByHeading([0.0, 0.0, $distance], $heading));
        $miss = self::reachMiss($work['reach'] ?? null, $position, $heading, null, $height);
        $short = is_finite($miss) ? max(0.0, $miss - Moto3DBehaviorCompiler::REACH_SLACK_M) : 0.0;
        $beyond = is_finite($miss) || $work['wrists'] === [] ? 0.0 : max(0.0, $far - self::REACH_M);
        $covered = self::stanceBlocks($s, $binding, $position, $toward);
        $holds = self::stanceHoldsCamera($s, $binding, $position, $toward);
        $knees = self::kneesBlocked($s, $position, $toward, $height);
        $low = $scene['upright'] && array_intersect(self::posturesAt($work['reach'] ?? null, $position, $heading, $height), self::CROUCHES) !== [];
        $arm = self::stanceArmBlocks($s, $binding, $position, $heading, $work['reach'] ?? null, $height);
        $s['stats']['rejected']['reach'] = ($s['stats']['rejected']['reach'] ?? 0) + ($short > 0.0 || $beyond > 0.0 ? 1 : 0);
        $s['stats']['rejected']['visibility'] = ($s['stats']['rejected']['visibility'] ?? 0) + ($covered + $arm > 0.0 ? 1 : 0);
        $away = self::faceAway($s, $binding, $position, $heading);
        $next = $scene['ahead'] === null ? null : self::openingOut($scene['ahead'], $position, $heading);
        $late = $next === null || $next <= 0.0 ? 0.0 : self::OPENING_PENALTY + min(self::OPENING_OUT_MAX, $next);
        $aside = $side === null ? null : self::besideBy($side, $position);

        return [
            'azimuth' => round(Moto3DCoordinates::normalizeDeg($world - $work['frame']), 4),
            'distance' => $distance,
            'position' => [round($position[0], 6), 0.0, round($position[2], 6)],
            'heading' => $heading,
            'turn' => $turn,
            'hand_turn' => $handTurn,
            'toward' => $turn === 0.0 ? null : self::round6($toward),
            'world' => $world,
            'face_away' => $away,
            'covered' => $covered,
            'score' => round(($zone === null ? 0.0 : 1.0) - abs($share - 1.0) * 0.5 - self::REACH_PENALTY * $short - self::FAR_PENALTY * $beyond - self::SIGHT_PENALTY * ($covered + $arm) - self::FACE_PENALTY * $away - self::CUTAWAY_PENALTY * $holds - ($knees ? self::KNEE_PENALTY : 0.0) - ($low ? self::CROUCH_PENALTY : 0.0) - $late - ($aside === null || $aside >= $side['min_offset_m'] ? 0.0 : $side['penalty']) - self::TURN_PENALTY * (abs($turn) + abs($handTurn)), 6),
            'knees_blocked' => $knees,
            'aside_m' => $aside,
            'next_opening_out' => $next === null ? null : (is_finite($next) ? round($next, 4) : 1e6),
            'holds_camera' => $holds,
            'arm_covers' => $arm,
            'zone' => $zone['id'] ?? null,
            'reach_m' => round($far, 4),
            'miss_m' => is_finite($miss) ? round($miss, 4) : null,
            'short_m' => round($short, 6),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $straight  the stances that face the point worked at, best first
     * @return list<array<string, mixed>> stances of the same places with the body turned (BODY_TURNS_DEG), for a behavior that takes body_turn_deg when its best stance facing the work falls short, hides what the source must show or turns a wanted face away: the turns that reach no less, the RATED_PLACES most promising
     */
    private static function turnedStances(array &$s, array $work, string $person, array $scene, array $straight): array
    {
        $limits = $work['row']['turns'] ?? null;
        $flawed = static fn (array $stance): bool => $stance['short_m'] > 0.0 || $stance['covered'] + $stance['arm_covers'] > 0.0 || $stance['face_away'] > 0.0;

        if ($limits === null || $straight === [] || ! $flawed($straight[0])) {
            return [];
        }

        $height = self::heightOf($s, $person);
        $hopes = [];

        foreach ($straight as $stance) {
            if (! $flawed($stance) || $stance['short_m'] > self::TURN_SHORT_M || fmod($stance['world'], self::STANCE_STEP_DEG) > 1e-9) {
                continue;
            }

            foreach (self::BODY_TURNS_DEG as $size) {
                foreach ([$size, -$size] as $turn) {
                    if ($turn < $limits[0] || $turn > $limits[1]) {
                        continue;
                    }

                    if (! self::tick($s)) {
                        break 3;
                    }

                    $miss = self::reachMiss($work['reach'] ?? null, $stance['position'], Moto3DCoordinates::normalizeDeg($stance['heading'] + $turn), null, $height);
                    $short = is_finite($miss) ? max(0.0, $miss - Moto3DBehaviorCompiler::REACH_SLACK_M) : 0.0;

                    if ($short <= $stance['short_m'] + 1e-9) {
                        $hopes[] = ['stance' => $stance, 'turn' => $turn, 'hope' => round($stance['score'] + self::REACH_PENALTY * ($stance['short_m'] - $short) + self::SIGHT_PENALTY * ($stance['covered'] + $stance['arm_covers']) + self::FACE_PENALTY * $stance['face_away'] - self::TURN_PENALTY * $size, 6)];
                    }
                }
            }
        }

        usort($hopes, static fn (array $a, array $b): int => [$b['hope'], $a['stance']['distance'], $a['stance']['azimuth'], abs($a['turn']), $a['turn']] <=> [$a['hope'], $b['stance']['distance'], $b['stance']['azimuth'], abs($b['turn']), $b['turn']]);
        $out = [];

        foreach (array_slice($hopes, 0, self::RATED_PLACES) as $row) {
            if (! self::tick($s)) {
                break;
            }

            $turned = self::stanceAt($s, $work, $person, $scene, $row['stance']['world'], $row['stance']['distance'], $row['turn']);

            if ($turned !== null) {
                $out[] = ['straight' => array_intersect_key($row['stance'], array_flip(['short_m', 'covered', 'arm_covers', 'face_away']))] + $turned;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $stances  the stances of a binding, as stanceAt() rates them
     * @return list<array<string, mixed>> the stances best first, once the body is read as the camera check reads it (bodySolids()): what stands there hides of the subjects (SIGHT_PENALTY on the share of the samples over the limit, plus the share hidden on average), and, for a person the source must show unhidden (composition.required of the plan), what the vehicle and the set hide of them. Measured from the most promising down, at most RATED_PLACES: a place left unmeasured keeps the rating of stanceAt() and counts as a person hidden on every sample
     */
    private static function seenFirst(array &$s, array $work, string $person, array $scene, array $stances): array
    {
        if (($s['sight'] ?? []) === []) {
            usort($stances, self::betterStance(...));

            return $stances;
        }

        $binding = $work['row']['binding'];
        [$from, $to] = self::standingTime($s, $binding);
        $samples = self::shownSamples($s, $person, $from, $to);
        $boxes = $samples === [] ? [] : [...$scene['boxes'], ...array_map(self::solidBox(...), (array) $s['zone']['components'])];
        $most = self::mostHidden($s);

        foreach ($stances as $k => $stance) {
            $stances[$k]['hope'] = round($stance['score'] + self::SIGHT_PENALTY * $stance['covered'], 6);
        }

        usort($stances, static fn (array $a, array $b): int => self::betterStance(['score' => $a['hope']] + $a, ['score' => $b['hope']] + $b));
        $measure = static function (array $stance) use (&$s, $work, $person, $from, $to, $samples, $boxes, $most): array {
            $place = self::placeOf($s, $work, $stance);
            $hides = self::subjectsHidden($s['sight'], (array) ($s['subjects'] ?? []), static fn (float $t): array => [$place], $from, $to, $most);
            $shade = $samples === [] ? ['over' => 0.0, 'mean' => 0.0] : self::shadeOf($samples, $boxes, $place, $most);
            $within = self::bodyInSet($s, $place);
            $frame = self::framedOut($s['sight'], $person, $place, $from, $to);

            return ['covered' => round($hides['over'], 6), 'hidden_mean' => round($hides['mean'], 6), 'shade' => $samples === [] ? null : $shade, 'measured' => true, 'in_set' => $within, 'frame_out' => $frame['out'],
                'score' => round($stance['hope'] - self::SIGHT_PENALTY * ($hides['over'] + $shade['over']) - $hides['mean'] - $shade['mean'] - $frame['mean'] - ($frame['out'] > 0.0 ? self::OPENING_PENALTY + $frame['out'] : 0.0) - ($within ? self::IN_SET_PENALTY : 0.0), 6)] + $stance;
        };

        foreach ($stances as $k => $stance) {
            $stances[$k] = $k < self::RATED_PLACES && self::tick($s)
                ? $measure($stance)
                : ['score' => round($stance['score'] - ($samples === [] ? 0.0 : self::SIGHT_PENALTY + 1.0), 6)] + $stance;
        }

        usort($stances, self::betterStance(...));

        return self::finerStances($s, $work, $person, $scene, $stances, $measure);
    }

    /**
     * @param  list<array<string, mixed>>  $stances  best first
     * @return list<array<string, mixed>> the best of them, at most $count, that are each farther than two steps of FINE_STANCE from the ones before in azimuth, distance or turn: a search around them looks at different places
     */
    private static function apartStances(array $stances, int $count): array
    {
        $fine = self::FINE_STANCE;
        $out = [];

        foreach ($stances as $stance) {
            $near = array_filter($out, static fn (array $was): bool => abs(Moto3DCoordinates::normalizeDeg($was['azimuth'] - $stance['azimuth'] + 180.0) - 180.0) <= 2 * $fine['azimuth_deg']
                && abs($was['distance'] - $stance['distance']) <= 2 * $fine['distance_m'] + 1e-9 && abs($was['turn'] - $stance['turn']) <= 2 * $fine['turn_deg']);

            if ($near === []) {
                $out[] = $stance;
            }

            if (count($out) >= $count) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $stances  the stances of a binding, best first
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $measure  the measured rating of a stance of stanceAt()
     * @return list<array<string, mixed>> the stances best first, with the places FINE_STANCE finds around the best ones the arms reach the work from, and around half as many of the best ones that fall short; once the best one has nothing wrong, around that one alone, once, for a place that hides less; unchanged when the best one has nothing left to gain
     */
    private static function finerStances(array &$s, array $work, string $person, array $scene, array $stances, \Closure $measure): array
    {
        $flawed = static fn (array $stance): bool => $stance['short_m'] > 0.0 || $stance['covered'] + ($stance['shade']['over'] ?? 0.0) + $stance['arm_covers'] > 0.0 || $stance['face_away'] > 0.0 || ($stance['in_set'] ?? false) || ($stance['frame_out'] ?? 0.0) > 0.0;
        $fine = self::FINE_STANCE;
        $limits = $work['row']['turns'] ?? [0.0, 0.0];
        $turns = $limits === [0.0, 0.0] ? [0.0] : [0.0, $fine['turn_deg'], -$fine['turn_deg']];
        $hands = $work['row']['hand_turns'] ?? [0.0, 0.0];
        $steps = [];

        foreach ([0.0, $fine['azimuth_deg'], -$fine['azimuth_deg']] as $aside) {
            foreach ([0.0, $fine['distance_m'], -$fine['distance_m']] as $away) {
                foreach ($turns as $more) {
                    $steps[] = [$aside, $away, $more, 0.0];
                }
            }
        }

        for ($about = $fine['hand_turn_deg']; $about <= max(-$hands[0], $hands[1]) + 1e-9; $about += $fine['hand_turn_deg']) {
            $steps = [...$steps, [0.0, 0.0, 0.0, $about], [0.0, 0.0, 0.0, -$about]];
        }

        $known = [];

        foreach ($stances as $stance) {
            $known[self::stanceKey($stance)] = true;
        }

        for ($round = 0; $round < $fine['rounds'] && $stances !== [] && ($round > 0 || $flawed($stances[0])); $round++) {
            $found = [];
            $settled = ! $flawed($stances[0]);
            $reaching = array_values(array_filter($stances, static fn (array $stance): bool => $stance['short_m'] <= 0.0));
            $short = array_values(array_filter($stances, static fn (array $stance): bool => $stance['short_m'] > 0.0));

            foreach ($settled ? [$stances[0]] : [...self::apartStances($reaching, $fine['around']), ...self::apartStances($short, intdiv($fine['around'], 2))] as $stance) {
                foreach ($steps as [$aside, $away, $more, $about]) {
                    $world = Moto3DCoordinates::normalizeDeg($stance['world'] + $aside);
                    $distance = round(min($work['range'][1], max($work['range'][0], $stance['distance'] + $away)), 4);
                    $turn = min($limits[1], max($limits[0], $stance['turn'] + $more));
                    $hand = min($hands[1], max($hands[0], (float) ($stance['hand_turn'] ?? 0.0) + $about));
                    $key = self::stanceKey(['azimuth' => round(Moto3DCoordinates::normalizeDeg($world - $work['frame']), 4), 'distance' => $distance, 'turn' => $turn, 'hand_turn' => $hand]);

                    if (isset($known[$key])) {
                        continue;
                    }

                    if (! self::tick($s)) {
                        break 2;
                    }

                    $known[$key] = true;
                    $near = self::stanceAt($s, $work, $person, $scene, $world, $distance, $turn, $hand);

                    if ($near !== null && ($hand === 0.0 || self::wristBend(self::placeOf($s, $work, $near)) <= self::WRIST_BEND_MAX_DEG)) {
                        $found[] = $measure(['hope' => round($near['score'] + self::SIGHT_PENALTY * $near['covered'], 6)] + $near);
                    }
                }
            }

            if ($found === []) {
                break;
            }

            $stances = [...$stances, ...$found];
            usort($stances, self::betterStance(...));

            if ($settled) {
                break;
            }
        }

        return $stances;
    }

    /** @return array{0: float, 1: float} from when to when a person stands at the stance of a binding: its start to the start of their next one */
    private static function standingTime(array $s, array $binding): array
    {
        $from = (float) $binding['start_ms'];
        $to = INF;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $binding['actor'] && (float) $row['binding']['start_ms'] > $from) {
                $to = min($to, (float) $row['binding']['start_ms']);
            }
        }

        return [$from, $to];
    }

    /** @return list<array{t: float, position: list<float>}> the samples of the camera of $s['sight'] from $from to $to inside a window the source must show a person unhidden in (composition.required: mandatory, with an occlusion check) */
    private static function shownSamples(array $s, string $person, float $from, float $to): array
    {
        $windows = array_values(array_filter((array) ($s['plan']['composition']['required'] ?? []), static fn (mixed $required): bool => is_array($required) && ($required['runtime_ref'] ?? null) === 'character:'.$person && ($required['mandatory'] ?? null) === true && in_array('occlusion', (array) ($required['checks'] ?? []), true)));

        if ($windows === []) {
            return [];
        }

        return self::sightWindow(array_values(array_filter((array) ($s['sight'] ?? []), static fn (array $row): bool => array_filter($windows, static fn (array $window): bool => $row['t'] >= (float) $window['from_ms'] - 1e-6 && $row['t'] <= (float) $window['to_ms'] + 1e-6) !== [])), $from, $to);
    }

    /**
     * @param  list<array{t: float, position: list<float>}>  $samples  shownSamples()
     * @param  list<array<string, mixed>>  $boxes  the boxes of the vehicle and of the set
     * @param  array<string, mixed>  $place  placeOf()
     * @param  float  $most  the share of the person a frame may hide
     * @return array{over: float, mean: float} the share of the samples on which the boxes hide more than $most of the body (the ends and the middle of each of its limbs and of its waist, its neck and its head), and the share hidden on average
     */
    private static function shadeOf(array $samples, array $boxes, array $place, float $most): array
    {
        $over = 0;
        $sum = 0.0;

        foreach ($samples as $row) {
            $points = [];

            foreach (self::bodySolids($place, $row['t'], $place['height_m']) as [$a, $b, $radius, $part]) {
                $points = [...$points, ...match ($part) {
                    'head' => [$a],
                    'neck' => [$b],
                    'chest' => [],
                    default => [$a, self::scale(self::add($a, $b), 0.5), $b],
                }];
            }

            $hidden = count(array_filter($points, static function (array $point) use ($row, $boxes): bool {
                foreach ($boxes as $box) {
                    if (self::sightHitsBox($row['position'], $point, $box)) {
                        return true;
                    }
                }

                return false;
            }));
            $sum += $hidden / count($points);
            $over += $hidden / count($points) > $most ? 1 : 0;
        }

        return ['over' => round($over / count($samples), 6), 'mean' => round($sum / count($samples), 6)];
    }

    /**
     * @param  array{side: ?string, at: list<float>, right: list<float>}  $side  Moto3DFilmSet::standingSide()
     * @param  list<float>  $position
     * @return float how far the place lies from the middle of the thing the person stands at, across the frame, to the side the source names (to either side when it names none)
     */
    private static function besideBy(array $side, array $position): float
    {
        $offset = ($position[0] - $side['at'][0]) * $side['right'][0] + ($position[2] - $side['at'][2]) * $side['right'][2];

        return round(match ($side['side']) {
            'left' => -$offset,
            'right' => $offset,
            default => abs($offset),
        }, 4);
    }

    /**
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

    /**
     * @param  array<int, list<float>>  $keys  the position keys of a person by time
     * @return \Closure(int): float the share of the walk from leave to arrive that is done at a time, along the keys between the two; the share of the time when the walk has no key of its own in between
     */
    private static function walkedShare(array $keys, int $leave, int $arrive): \Closure
    {
        ksort($keys);
        $inside = array_filter($keys, static fn (int $t): bool => $t >= $leave && $t <= $arrive, ARRAY_FILTER_USE_KEY);
        $times = array_keys($inside);
        $done = [0.0];

        for ($i = 1; $i < count($times); $i++) {
            $done[] = $done[$i - 1] + self::distance(self::vec($inside[$times[$i - 1]]), self::vec($inside[$times[$i]]));
        }

        $length = (float) end($done);

        if (count($times) < 3 || $times[0] !== $leave || $times[count($times) - 1] !== $arrive || $length <= Moto3DBehaviorCompiler::SAME_M) {
            return static fn (int $t): float => ($t - $leave) / max(1, $arrive - $leave);
        }

        return static function (int $t) use ($times, $done, $length): float {
            $i = 1;

            while ($i < count($times) - 1 && $t > $times[$i]) {
                $i++;
            }

            return ($done[$i - 1] + ($done[$i] - $done[$i - 1]) * ($t - $times[$i - 1]) / ($times[$i] - $times[$i - 1])) / $length;
        };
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
                    if (! self::tick($s)) {
                        break 2;
                    }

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
            $elevation = self::elevationAt($source, (float) $look['point'][1]);

            foreach ($elevation === null ? [] : $azimuths as $azimuth) {
                if (! self::tick($s)) {
                    break 2;
                }

                $position = Moto3DCoordinates::cameraPositionFromAzimuth($look['point'], (float) $azimuth, $elevation, $source['distance_m']);

                if (isset($look['target']) && ! self::inFrame($position, $look['point'], $look['target'], $focal)) {
                    continue;
                }

                $margin = min(array_column(Moto3DCameraCheck::margins($position, $s['zone']), 'margin_m') ?: [0.0]);
                $inside = $margin >= $inZone;
                $readability = $truest ? self::cameraReadability($s, $layout, $position, $look['point'], $focal) : 0.0;
                if ($truest && count($plan['camera']['functions']) === 1 && $plan['camera']['functions'][0]['kind'] === 'pan') {
                    $readability += self::panWorkSight($s, $layout, $vehicle, $position);
                }
                $starts[] = ['look' => $look, 'azimuth' => (float) $azimuth, 'position' => $position, 'rank' => $s['policy'] === Moto3DRenderPolicy::READABLE ? [(int) $inside, $readability, round($margin, 4), -$look['offset']] : ($truest ? [$readability, (int) $inside, round($margin, 4), -$look['offset']] : [round($margin, 4), -$look['offset']])];
            }
        }

        usort($starts, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        foreach (array_slice($starts, 0, (int) $s['budget']['keep']) as ['look' => $look, 'azimuth' => $azimuth, 'position' => $position]) {
            foreach (self::functionOptions($s, $source, $position, $look, (float) $azimuth, $layout) as $functions) {
                if (! self::tick($s)) {
                    break 2;
                }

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

    private static function cameraCandidateRank(array $s, array $camera): array
    {
        return ($s['relaxed'] ?? false) && ($s['policy'] ?? null) !== Moto3DRenderPolicy::READABLE
            ? [$camera['score']]
            : [(int) $camera['ok'], $camera['score']];
    }

    /**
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
                $out[] = ['binding_id' => (string) $id, 'actor' => (string) $binding['actor'], 'ref' => $ref, 'points' => $box === null ? $hands : self::boxPoints($box), 'from' => (float) min($from, $end), 'to' => (float) $end] + ($box === null ? [] : ['fine' => self::finePoints($box)]);
            }
        }

        $required = self::requiredSubjects($s, $vehicle);

        foreach ($out as $k => $row) {
            $whole = $row['ref'] === null ? null : ($required[$row['ref']] ?? null);

            if ($whole !== null && $whole['from'] <= $row['from'] && $whole['to'] >= $row['to']) {
                unset($out[$k]);
            } elseif ($whole !== null) {
                unset($required[$row['ref']]);
            }
        }

        return [...array_values($out), ...array_values($required), ...self::requiredHands($s, $points)];
    }

    /**
     * @param  array<string, array<string, mixed>>  $points  layout() points
     * @return list<array{binding_id: string, actor: string, ref: string, points: list<list<float>>, from: float, to: float, weight: float}> the hands the source must show unhidden (composition.required of the plan: mandatory, an occlusion check on a hand, or the contact of an action, which its hands make), each at SIGHT_SAMPLES of the wrist keys of their work that stay where they are with the stance, over the time around each: together the keys of a hand weigh as one subject; a hand that draws (drawn) is read where the body of each stance puts it (bodiesHide()), and the touch of its tool the contact must show (touch) at the same keys beside it
     */
    private static function requiredHands(array $s, array $points): array
    {
        $wanted = [];

        foreach ((array) ($s['plan']['composition']['required'] ?? []) as $required) {
            if (! is_array($required) || ($required['mandatory'] ?? null) !== true) {
                continue;
            }

            $named = preg_match('/^effector:([^.]+)\.(hand_[lr])$/', (string) ($required['runtime_ref'] ?? ''), $match) === 1 && in_array('occlusion', (array) ($required['checks'] ?? []), true);
            $steps = in_array('contact_visible', (array) ($required['checks'] ?? []), true) ? (array) ($required['region']['step_ids'] ?? []) : [];

            foreach ($points as $work) {
                $binding = $work['row']['binding'];

                foreach (['hand_l', 'hand_r'] as $hand) {
                    if ($named ? [$binding['actor'], $hand] !== [$match[1], $match[2]] : ! in_array($binding['step_id'] ?? null, $steps, true)) {
                        continue;
                    }

                    foreach ((array) ($work['reach']['keys'] ?? []) as $key) {
                        if (! $named && isset($key['writing'], $key['share'])) {
                            continue;
                        }

                        if ($key['hand'] === $hand && ! isset($key['rest']) && ! isset($key['side_m']) && $key['t'] >= (float) $required['from_ms'] && $key['t'] <= (float) $required['to_ms']) {
                            $ref = $binding['actor'].'.'.$hand;
                            $wanted[$required['id'].'|'.$ref][$key['t']] = ['ref' => $ref, 'touch' => ! $named && isset($key['writing']), 'drawn' => $key['writing'] ?? null, 'position' => self::vec($key['position']), 't' => (float) $key['t'], 'to' => (float) $required['to_ms'], 'id' => (string) $required['id'], 'needed' => self::neededShare($required)];
                        }
                    }
                }
            }
        }

        $out = [];

        foreach ($wanted as $keys) {
            ksort($keys);
            $last = count($keys) - 1;
            $keys = array_values($keys);
            $keys = $last < self::SIGHT_SAMPLES ? $keys : array_map(static fn (int $k): array => $keys[(int) round($k * $last / (self::SIGHT_SAMPLES - 1))], range(0, self::SIGHT_SAMPLES - 1));

            foreach ($keys as $n => $key) {
                $ref = $key['ref'];
                $row = ['binding_id' => $key['id'], 'actor' => explode('.', $ref)[0], 'ref' => 'effector:'.$ref, 'points' => [$key['position']],
                    'from' => isset($keys[$n - 1]) ? ($keys[$n - 1]['t'] + $key['t']) / 2 : $key['t'], 'to' => isset($keys[$n + 1]) ? ($keys[$n + 1]['t'] + $key['t']) / 2 : max($key['t'], $key['to']), 'weight' => 1 / count($keys)];
                $row += ['hand' => $ref, 'at' => $key['t'], 'needed' => $key['needed']];
                $out[] = ($key['drawn'] === null ? [] : ['drawn' => explode('.', $ref)[1]]) + $row;

                if ($key['touch']) {
                    $out[] = ['ref' => 'touch:'.$ref, 'touch' => $ref, 'points' => self::touchPoints($key['position'], self::vec($key['drawn']['normal'])), 'weight' => 1.0] + $row;
                }
            }
        }

        return $out;
    }

    /** @return float the share of its frames a requirement of the plan has to be met on: min_frames of them, all of them when it does not say */
    private static function neededShare(array $required): float
    {
        $frames = max(1, (int) round(((float) $required['to_ms'] - (float) $required['from_ms']) * Moto3DShotDraft::FPS / 1000));

        return min(1.0, max(1, (int) ($required['min_frames'] ?? $frames)) / $frames);
    }

    /** @return list<list<float>> where the touch of a tool on a surface that faces that way is read: the cube of camera-check.js contactElements() about its tip, its part before the surface (TOUCH_SIDES_M, TOUCH_OFF_M) */
    private static function touchPoints(array $tip, array $normal): array
    {
        $along = abs($normal[1]) > 0.9 ? [1.0, 0.0, 0.0] : self::unit([$normal[2], 0.0, -$normal[0]]);
        $up = [$normal[1] * $along[2] - $normal[2] * $along[1], $normal[2] * $along[0] - $normal[0] * $along[2], $normal[0] * $along[1] - $normal[1] * $along[0]];
        $out = [];

        foreach (self::TOUCH_OFF_M as $off) {
            foreach (self::TOUCH_SIDES_M as $aside) {
                foreach (self::TOUCH_SIDES_M as $above) {
                    $out[] = self::add(self::add($tip, self::scale($normal, $off)), self::add(self::scale($along, $aside), self::scale($up, $above)));
                }
            }
        }

        return $out;
    }

    /**
     * @param  ?array<string, mixed>  $vehicle  the placement of the vehicle
     * @return array<string, array{binding_id: string, actor: string, ref: string, points: list<list<float>>, from: float, to: float}> by reference, the parts, set objects and standing props the source must show unhidden (composition.required of the plan: mandatory, with an occlusion check), each over the longest of its windows
     */
    private static function requiredSubjects(array $s, ?array $vehicle): array
    {
        $out = [];

        foreach ((array) ($s['plan']['composition']['required'] ?? []) as $required) {
            $ref = is_array($required) && ($required['mandatory'] ?? null) === true && in_array('occlusion', (array) ($required['checks'] ?? []), true) ? ($required['runtime_ref'] ?? null) : null;
            $box = is_string($ref) ? self::subjectBox($s, $ref, $vehicle) : null;

            if ($box === null || (isset($out[$ref]) && $out[$ref]['to'] - $out[$ref]['from'] >= (float) $required['to_ms'] - (float) $required['from_ms'])) {
                continue;
            }

            $out[$ref] = ['binding_id' => (string) $required['id'], 'actor' => '', 'ref' => $ref, 'points' => self::boxPoints($box), 'fine' => self::finePoints($box), 'from' => (float) $required['from_ms'], 'to' => (float) $required['to_ms'], 'needed' => self::neededShare($required)];
        }

        return $out;
    }

    /**
     * @param  ?array<string, mixed>  $vehicle  the placement of the vehicle (a part's box is in its frame)
     * @return ?array{centre: list<float>, half: list<float>, heading: float, y: list<float>} the world box of a set object (object:<id>), of a built part (part:<id>, at its rest place on the vehicle) or of a prop that stays on a set object (tool:<id>, standingProp()); null for anything else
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

        if (str_starts_with($ref, 'tool:')) {
            return self::standingProp($s, $ref);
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
     * @return ?array{centre: list<float>, half: list<float>, heading: float, y: list<float>} the world box of a prop that stands on a set object from the first frame and that no binding of the shot names but as the thing worked on (WORKED_IN_PLACE); null for any other
     */
    private static function standingProp(array $s, string $ref): ?array
    {
        $resource = array_values(array_filter((array) ($s['execution']['resources'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === $ref))[0] ?? null;
        $parent = (string) ($resource['parent_at_start'] ?? '');
        $component = str_starts_with($parent, 'object:') ? (array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id')[substr($parent, 7)] ?? null) : null;
        $box = $component === null ? null : self::propBox((string) ($resource['prop_id'] ?? ''), (float) ($resource['scale'] ?? 1));

        if ($box === null) {
            return null;
        }

        foreach ($s['rows'] as $row) {
            if (array_diff(array_keys((array) $row['binding']['objects'], $ref, true), self::WORKED_IN_PLACE) !== []) {
                return null;
            }
        }

        $at = self::resourcePoint($resource, [substr($parent, 7) => $component]);
        $turned = Moto3DInteractionPoints::matrix(self::vec($resource['rotation_deg'] ?? [0, 0, 0]));
        $corners = [];

        foreach ([0, 1, 2, 3, 4, 5, 6, 7] as $n) {
            $corner = [$box[$n & 1 ? 'max' : 'min'][0], $box[$n & 2 ? 'max' : 'min'][1], $box[$n & 4 ? 'max' : 'min'][2]];
            $corners[] = array_map(static fn (array $line): float => $line[0] * $corner[0] + $line[1] * $corner[1] + $line[2] * $corner[2], $turned);
        }

        $min = array_map(static fn (int $k): float => min(array_column($corners, $k)), [0, 1, 2]);
        $max = array_map(static fn (int $k): float => max(array_column($corners, $k)), [0, 1, 2]);
        $heading = (float) ($component['heading_deg'] ?? 0);
        $middle = self::add($at, Moto3DCoordinates::rotateByHeading([($min[0] + $max[0]) / 2, 0.0, ($min[2] + $max[2]) / 2], $heading));

        return ['centre' => [$middle[0], 0.0, $middle[2]], 'half' => [($max[0] - $min[0]) / 2, ($max[2] - $min[2]) / 2], 'heading' => $heading, 'y' => [$at[1] + $min[1], $at[1] + $max[1]]];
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
     * @param  array<string, mixed>  $layout  layout()
     * @param  array<string, mixed>  $camera  camera()
     * @return list<array{t: float, position: list<float>}> where the approved camera is on every SIGHT_FRAME_STEP-th exported frame; empty when the shot has no typed camera, or when a person places it (camera target_ref, frame_ref or a look_at_ref of its path: it moves with the stance the search is after). A person it only frames (framing_ref) does not move it: Moto3DCameraCompiler reads that reference to check the frame
     */
    private static function typedSight(array &$s, array $vehicle, array $layout, array $camera): array
    {
        $source = (array) ($s['shot']['camera'] ?? []);
        $refs = [$source['target_ref'] ?? null, $source['frame_ref'] ?? null, ...array_map(static fn (mixed $segment): mixed => is_array($segment) ? ($segment['look_at_ref'] ?? null) : null, (array) ($source['path'] ?? []))];

        if ($s['camera_plan'] === null || ($layout['options'] ?? []) === [] || array_filter($refs, static fn (mixed $ref): bool => is_string($ref) && str_starts_with($ref, 'character:')) !== []) {
            return [];
        }

        $built = self::assemble($s, $vehicle, $layout['options'][0], $camera['best'] ?? null);
        $typed = (array) ($s['camera_plan'])($built['plan'], $built['execution']);

        if (! is_array($typed['plan']['camera']['plan'] ?? null)) {
            return [];
        }

        $out = [];

        foreach (Moto3DCameraCheck::path($typed['plan']) as $frame) {
            if ($frame['frame'] % self::SIGHT_FRAME_STEP === 0 && is_array($frame['position'])) {
                $out[] = ['t' => (float) $frame['t_ms'], 'position' => self::vec($frame['position'])]
                    + (is_array($frame['look_at']) ? ['look_at' => self::vec($frame['look_at']), 'focal_mm' => (float) $frame['focal_mm'], 'frames' => self::framedAt($source, $typed['plan']['camera']['plan'], (int) $frame['frame'])] : []);

                if (is_array($frame['look_at'])) {
                    $s['typed_frames'][] = ['frame' => (int) $frame['frame'], 'position' => self::vec($frame['position']), 'look_at' => self::vec($frame['look_at']), 'focal_mm' => (float) $frame['focal_mm']];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $source  the typed camera of the shot
     * @param  array<string, mixed>  $camera  the compiled camera plan
     * @return list<string> what the camera must have in its frame at a frame, as its check reads it (Moto3DCameraCompiler::framing()): what it opens on at the first one, what a segment frames on every one while the camera holds and on the last one read (SIGHT_FRAME_STEP) while it moves
     */
    private static function framedAt(array $source, array $camera, int $frame): array
    {
        $refs = $frame === 0 ? [$source['framing_ref'] ?? null] : [];

        foreach ((array) ($camera['segments'] ?? []) as $segment) {
            $last = intdiv((int) $segment['end_frame'] - 1, self::SIGHT_FRAME_STEP) * self::SIGHT_FRAME_STEP;

            if (($segment['position']['kind'] ?? null) === 'hold' ? $frame >= (int) $segment['start_frame'] && $frame < (int) $segment['end_frame'] : $frame === $last) {
                $refs[] = $segment['framing_ref'] ?? null;
            }
        }

        return array_values(array_unique(array_filter($refs, 'is_string')));
    }

    /**
     * @param  list<array<string, mixed>>  $sight  typedSight()
     * @param  array<string, mixed>  $place  placeOf()
     * @param  float  $from  with $to, the time the person stands there
     * @return array{out: float, mean: float} how far outside the frame the middle of the person, the point the camera check frames them by, shows at worst on the samples the camera must frame them on, in half frames (0 in the frame; OPENING_OUT_MAX at most), and the share of the body outside the frame there on average
     */
    private static function framedOut(array $sight, string $person, array $place, float $from, float $to): array
    {
        $samples = array_values(array_filter($sight, static fn (array $row): bool => $row['t'] >= $from - 1e-6 && $row['t'] <= $to + 1e-6 && in_array('character:'.$person, (array) ($row['frames'] ?? []), true)));
        $worst = 0.0;
        $sum = 0.0;

        foreach ($samples as $row) {
            $solids = self::bodySolids($place, $row['t'], $place['height_m']);
            $middle = self::scale(self::add($solids[0][0], $solids[0][1]), 0.5);
            $worst = max($worst, min(self::OPENING_OUT_MAX, self::boxOut($row['position'], $row['look_at'], [$middle], $row['focal_mm'])));
            $points = array_merge(...array_map(static fn (array $solid): array => [$solid[0], $solid[1]], $solids));
            $sum += count(array_filter($points, static fn (array $point): bool => max(self::frameOffset($row['position'], $row['look_at'], $point, $row['focal_mm'])) > 1.0)) / count($points);
        }

        return ['out' => round($worst, 6), 'mean' => $samples === [] ? 0.0 : round($sum / count($samples), 6)];
    }

    /**
     * @param  list<array{t: float, position: list<float>}>  $sight
     * @param  array{points: list<list<float>>, from: float, to: float}  $subject  subjects()
     * @param  callable(float): list<list<float>|array{at: list<float>, toward: ?list<float>}>  $places  where the bodies stand at a time: a root, or at a root with toward the point the person works at, which the top of the body leans to by SIGHT_LEAN_M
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
        $count = count($subject['points']);
        $centre = $count === 0 ? [0.0, 0.0, 0.0] : self::scale(array_reduce($subject['points'], static fn (array $sum, array $point): array => self::add($sum, $point), [0.0, 0.0, 0.0]), 1 / $count);
        $spread = $count === 0 ? 0.0 : max(array_map(static fn (array $point): float => hypot($point[0] - $centre[0], $point[2] - $centre[2]), $subject['points']));
        $near = self::SIGHT_RADIUS_M + self::SIGHT_LEAN_M + $spread;

        foreach ($samples as $row) {
            $bodies = [];

            foreach ($places($row['t']) as $place) {
                if (self::floorGap($row['position'], $centre, $place['at'] ?? $place) <= $near) {
                    [$low, $high] = self::bodyAxis($place);
                    $bodies[] = [$low, $high, self::SIGHT_RADIUS_M + hypot($high[0] - $low[0], $high[2] - $low[2])];
                }
            }

            $hidden = 0;
            $left = $bodies === [] ? 0 : $count;

            foreach ($subject['points'] as $point) {
                if ($hidden > $most * $count || $hidden + $left <= $most * $count) {
                    break;
                }

                $left--;
                $length = self::distance($point, $row['position']);

                if ($length <= self::SIGHT_NEAR_M) {
                    continue;
                }

                $end = null;

                foreach ($bodies as [$low, $high, $within]) {
                    if (self::floorGap($row['position'], $point, $low) >= $within) {
                        continue;
                    }

                    $end ??= self::add($row['position'], self::scale(self::sub($point, $row['position']), ($length - self::SIGHT_NEAR_M) / $length));

                    if (self::segmentGap($row['position'], $end, $low, $high) < self::SIGHT_RADIUS_M) {
                        $hidden++;

                        break;
                    }
                }
            }

            if ($count > 0 && $hidden / $count > $most) {
                $hit++;
            }
        }

        return $hit / count($samples);
    }

    /**
     * @param  array{at: list<float>, heading: float, poses?: list<string>, until?: float, keys?: list<array{hand: string, t: int, position: list<float>, aim?: list<float>, tip?: array<string, mixed>}>}  $place  where a person stands, the working postures they go through in order (none: upright), when the work ends and its wrist keys in the world (placeOf())
     * @param  float  $h  the height of the person (heightOf())
     * @return list<array{0: list<float>, 1: list<float>, 2: float, 3: string, 4?: string, 5?: list<float>}> the body as the camera check reads it (camera-check.js frameSolids: capsules with the radii BODY_SOLIDS, the joints of character-rig.js), bent no deeper than its shoulders need to reach the wrist keys nearest the time (character-rig.js leanDepth, crouchDepth; the deepest when none does), each arm bent as character-rig.js bends it (Moto3DBehaviorCompiler::arm()) with its forearm ending short of the wrist, a hand without work hanging or, in a crouch, before the knees, a hand that draws from its wrist to the end of its fingers (4: which hand, 5: the way from its knuckles to its wrist), right after the forearm behind it; upright once the work is over
     */
    private static function bodySolids(array $place, float $t, float $h): array
    {
        $body = Moto3DBehaviorCompiler::BODY;
        $wrists = [];

        foreach ($t > ($place['until'] ?? INF) + 1e-6 ? [] : (array) ($place['keys'] ?? []) as $key) {
            if (! isset($wrists[$key['hand']]) || abs($key['t'] - $t) < abs($wrists[$key['hand']]['t'] - $t)) {
                $wrists[$key['hand']] = $key;
            }
        }

        $working = null;
        $shallow = null;
        $reaches = static fn (array $pose): bool => array_filter($wrists, static fn (array $key): bool => self::distance(self::vec($key['aim'] ?? $key['position']), self::shoulderAt(self::vec($place['at']), (float) $place['heading'], $pose, $key['hand'], $h)) > self::armLength($h) + Moto3DBehaviorCompiler::REACH_SLACK_M) === [];

        foreach ($wrists === [] ? [] : (array) ($place['poses'] ?? []) as $name) {
            $working = Moto3DBehaviorCompiler::POSES[$name];

            if ($reaches($working)) {
                for ($half = 0; $shallow !== null && $half < self::DEPTH_STEPS; $half++) {
                    $middle = [self::scale(self::add($shallow[0], $working[0]), 0.5), ($shallow[1] + $working[1]) / 2];
                    [$shallow, $working] = $reaches($middle) ? [$shallow, $middle] : [$middle, $working];
                }

                break;
            }

            $shallow = $working;
        }

        $crouched = $working !== null && array_intersect((array) $place['poses'], self::CROUCHES) !== [];
        [$pelvis, $pitch] = $working ?? [[0.0, self::BODY_JOINTS['hip'], 0.0], 2.0];
        [$spine, $chest] = [deg2rad(0.4 * $pitch), deg2rad($pitch)];
        $world = static fn (float $x, float $y, float $z): array => self::add(self::vec($place['at']), Moto3DCoordinates::rotateByHeading([$x * $h, $y * $h, $z * $h], (float) $place['heading']));
        [$up, $out] = [$pelvis[1] + $body['spine_offset'] + $body['spine_length'] * cos($spine), $pelvis[2] + $body['spine_length'] * sin($spine)];
        $along = static fn (float $x, float $rise, float $ahead = 0.0): array => $world($x, $up + $rise * cos($chest) - $ahead * sin($chest), $out + $rise * sin($chest) + $ahead * cos($chest));
        $head = $along(0.0, self::BODY_JOINTS['head']);
        $trunk = self::TRUNK;
        $solids = [
            [$world(0.0, $pelvis[1], $pelvis[2] + $trunk['pelvis'][2]), $along(...$trunk['waist']), self::BODY_SOLIDS['torso'] * $h, 'torso'],
            [$along(...$trunk['rib']), $along(...$trunk['shoulder']), self::BODY_SOLIDS['chest'] * $h, 'chest'],
            [$along(-$trunk['rib'][0], $trunk['rib'][1], $trunk['rib'][2]), $along(-$trunk['shoulder'][0], $trunk['shoulder'][1], $trunk['shoulder'][2]), self::BODY_SOLIDS['chest'] * $h, 'chest'],
            [$along(...$trunk['neck']), $along(0.0, self::BODY_JOINTS['neck']), self::BODY_SOLIDS['neck'] * $h, 'neck'],
            [$head, $head, self::BODY_SOLIDS['head'] * $h, 'head'],
        ];

        foreach (['hand_l' => 1.0, 'hand_r' => -1.0] as $hand => $side) {
            $shoulder = $along($side * $body['shoulder_half_width'], $body['shoulder_rise']);
            $drawn = isset($wrists[$hand]['tip']) ? self::drawnHand($wrists[$hand]['tip'], self::vec($place['at']), (float) $place['heading'], $h, $shoulder) : null;
            $free = $crouched ? self::CROUCHED_HAND : self::FREE_HAND;
            $arm = Moto3DBehaviorCompiler::arm($shoulder, $drawn['wrist'] ?? (isset($wrists[$hand]) ? self::vec($wrists[$hand]['position']) : $world($side * $free[0], $free[1], $free[2])), (float) $place['heading'], $hand, $h, $drawn['back'] ?? null);
            $solids[] = [$shoulder, $arm['elbow'], self::BODY_SOLIDS['arm'] * $h, 'arm'];
            $solids[] = [$arm['elbow'], self::add($arm['wrist'], self::scale(self::unit(self::sub($arm['elbow'], $arm['wrist'])), self::BODY_SOLIDS['forearm'] * $h)), self::BODY_SOLIDS['forearm'] * $h, 'arm'];

            if ($drawn !== null) {
                $solids[] = [$arm['wrist'], self::vec($wrists[$hand]['fingers']), self::BODY_SOLIDS['hand'] * $h, 'hand', $hand, $drawn['back']];
            }

            $solids[] = [$world($side * 0.05, $pelvis[1], $pelvis[2]), $world($side * 0.07, self::BODY_JOINTS['ankle'], 0.0), self::BODY_SOLIDS['leg'] * $h, 'leg'];
        }

        return $solids;
    }

    /**
     * @param  list<array{t: float, position: list<float>}>  $sight
     * @param  float  $from  with $to, the time the bodies stand there
     * @return list<array{t: float, position: list<float>}> at most SIGHT_SAMPLES camera samples spread over the window (the sample nearest its middle when none falls in it)
     */
    private static function sightWindow(array $sight, float $from, float $to, int $most = self::SIGHT_SAMPLES): array
    {
        if ($sight === [] || $to < $from) {
            return [];
        }

        $samples = array_values(array_filter($sight, static fn (array $row): bool => $row['t'] >= $from - 1e-6 && $row['t'] <= $to + 1e-6));

        if ($samples === []) {
            $middle = is_finite($to) ? ($from + $to) / 2 : $from;
            usort($sight, static fn (array $a, array $b): int => [abs($a['t'] - $middle), $a['t']] <=> [abs($b['t'] - $middle), $b['t']]);

            return [$sight[0]];
        }

        $last = count($samples) - 1;

        return $last < $most ? $samples : array_map(static fn (int $k): array => $samples[(int) round($k * $last / ($most - 1))], range(0, $most - 1));
    }

    /**
     * @param  array<string, mixed>  $subject  subjects(); one the plan requires is read at every sample of $sight, as one frame may lose it; a hand at work and its touch are read with the body at the time of their own key
     * @param  \Closure(float): list<array<string, mixed>>  $places  the people standing at a time: bodySolids() places, each with its actor and height_m
     * @param  float  $most  the share of a subject a frame may hide (tolerances camera.max_occluded_frac)
     * @return list<array{over: float, share: float, lost: bool}> for each sample, how the bodies hide a subject from the camera while they stand there ([$from, $to]): the share of its points they hide, how much of that counts as over $most (none BODY_MARGIN under it, all of it BODY_MARGIN over it) and whether it is lost (all of it; a touch counts for nothing before that, as the fingers about it are read as one); the arms of the person whose hand the subject is are left out (stanceArmBlocks()), except for a hand that draws, which is read where its body puts it (DRAWN_HAND_AT)
     */
    private static function bodiesHide(array $sight, array $subject, \Closure $places, float $from, float $to, float $most): array
    {
        $points = $subject['fine'] ?? $subject['points'];
        $samples = $points === [] ? [] : self::sightWindow($sight, max($subject['from'], $from), min($subject['to'], $to), isset($subject['needed']) && ! isset($subject['hand']) ? max(2, count($sight)) : self::SIGHT_SAMPLES);

        $own = str_starts_with((string) ($subject['ref'] ?? ''), 'effector:') ? (string) $subject['actor'] : null;
        $drawn = $subject['drawn'] ?? null;
        $out = [];

        foreach ($samples as $row) {
            $bodies = [];
            $time = $subject['at'] ?? $row['t'];

            foreach ($places($time) as $place) {
                foreach (self::bodySolids($place, $time, (float) $place['height_m']) as $solid) {
                    if ($own === $place['actor'] && $solid[3] === 'hand') {
                        $points = $drawn === $solid[4] ? array_map(static fn (float $share): array => self::add($solid[0], self::scale(self::sub($solid[1], $solid[0]), $share)), self::DRAWN_HAND_AT) : $points;
                    } elseif ($own !== $place['actor'] || $solid[3] !== 'arm' || $drawn !== null) {
                        $bodies[] = $solid;
                    }
                }
            }

            $centre = self::scale(array_reduce($points, static fn (array $sum, array $point): array => self::add($sum, $point), [0.0, 0.0, 0.0]), 1 / count($points));
            $spread = max(array_map(static fn (array $point): float => self::distance($point, $centre), $points));
            $solids = array_filter($bodies, static fn (array $solid): bool => self::segmentGap($row['position'], $centre, $solid[0], $solid[1]) <= $solid[2] + $spread);

            $hidden = 0;

            foreach ($solids === [] ? [] : $points as $point) {
                foreach ($solids as [$a, $b, $radius]) {
                    if (self::segmentGap($row['position'], $point, $a, $b) < $radius) {
                        $hidden++;

                        break;
                    }
                }
            }

            $share = $hidden / count($points);
            $lost = $share > $most + self::BODY_MARGIN;
            $out[] = ['over' => isset($subject['touch']) ? (float) $lost : min(1.0, max(0.0, ($share - $most + self::BODY_MARGIN) / (2 * self::BODY_MARGIN))), 'share' => $share, 'lost' => $lost];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $subjects  subjects()
     * @param  \Closure(float): list<array<string, mixed>>  $places  bodiesHide()
     * @return array{over: float, mean: float} what the bodies hide of all of them: a result by its weight, a requirement of the plan on the samples it needs (neededShare()), the ones seen best, from UNMET_SHARE on when one of those is lost; a hand and the touch it makes are seen together or not at all
     */
    private static function subjectsHidden(array $sight, array $subjects, \Closure $places, float $from, float $to, float $most): array
    {
        $out = ['over' => 0.0, 'mean' => 0.0];
        $together = [];

        foreach ($subjects as $subject) {
            $hidden = self::bodiesHide($sight, $subject, $places, $from, $to, $most);

            if ($hidden === []) {
                continue;
            }

            $over = array_sum(array_column($hidden, 'over')) / count($hidden);
            $mean = array_sum(array_column($hidden, 'share')) / count($hidden);

            if (! isset($subject['needed'])) {
                $out['over'] += ($subject['weight'] ?? 1.0) * $over;
                $out['mean'] += ($subject['weight'] ?? 1.0) * $mean;

                continue;
            }

            $group = $subject['binding_id'].'|'.($subject['hand'] ?? $subject['ref']);
            $together[$group]['needed'] = $subject['needed'];

            if (! isset($subject['hand'])) {
                $together[$group]['samples'] = $hidden;

                continue;
            }

            $at = (string) $subject['from'];
            $seen = $together[$group]['samples'][$at] ?? ['over' => 0.0, 'share' => 0.0, 'lost' => false];
            $together[$group]['samples'][$at] = ['over' => max($seen['over'], $over), 'share' => max($seen['share'], $mean), 'lost' => $seen['lost'] || in_array(true, array_column($hidden, 'lost'), true)];
        }

        foreach ($together as ['needed' => $needed, 'samples' => $samples]) {
            usort($samples, static fn (array $a, array $b): int => [$a['over'], $a['share']] <=> [$b['over'], $b['share']]);
            $best = array_slice($samples, 0, max(1, (int) ceil($needed * count($samples) - 1e-6)));
            $over = array_sum(array_column($best, 'over')) / count($best);
            $out['over'] += in_array(true, array_column($best, 'lost'), true) ? self::UNMET_SHARE + (1 - self::UNMET_SHARE) * $over : $over;
            $out['mean'] += array_sum(array_column($best, 'share')) / count($best);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $place  placeOf()
     * @return bool whether the person goes into the set while they work there: an arm or the hand at its end into a wall, or the body, the head or an upper arm more than IN_SET_M into a set object (its whole box: who reaches onto a stand reaches over it, not through its frame); the forearms and the hands are left out of the last, as the work itself may lie in there
     */
    private static function bodyInSet(array $s, array $place): bool
    {
        $walls = ['floor' => null, 'walls' => $s['zone']['walls'] ?? [], 'ceiling_m' => null, 'camera_zones' => [], 'obstacle_zones' => [], 'components' => []];
        $solids = ['walls' => [], 'components' => (array) ($s['zone']['components'] ?? [])] + $walls;
        $height = (float) $place['height_m'];

        foreach (self::sightWindow(array_map(static fn (array $key): array => ['t' => (float) $key['t']], $place['keys']), -INF, INF) as ['t' => $time]) {
            $elbow = null;

            foreach (self::bodySolids($place, $time, $height) as [$from, $to, $radius, $kind]) {
                if ($kind === 'hand') {
                    continue;
                }

                $forearm = $kind === 'arm' && $from === $elbow;
                $elbow = $kind === 'arm' ? $to : null;
                $end = $forearm ? self::add($to, self::scale(self::unit(self::sub($to, $from)), self::HAND_REACH * $height)) : $to;

                foreach ($kind === 'arm' ? Moto3DCameraCheck::margins($end, $walls) : [] as $margin) {
                    if ($margin['margin_m'] < 0.0) {
                        return true;
                    }
                }

                foreach ($forearm ? [] : [0.0, 0.5, 1.0] as $share) {
                    foreach (Moto3DCameraCheck::margins(self::add($from, self::scale(self::sub($to, $from), $share)), $solids) as $margin) {
                        if ($margin['margin_m'] < -self::IN_SET_M) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $work  layout() points of the binding of the stance
     * @param  array<string, mixed>  $stance  a stance of it
     * @return array{actor: string, height_m: float, at: list<float>, heading: float, poses: list<string>, until: float, keys: list<array{hand: string, t: int, position: list<float>, tip?: array<string, mixed>, fingers?: list<float>, aim?: list<float>}>} the person as they work there (bodySolids()): the postures of the work they go through from that stance (standing when a lean reaches all of it, else crouched), when it ends, and each wrist where it is for that stance; for a hand that draws also the key itself (tip), where its fingers end and how far its shoulder has to come for it (aim: timeline-evaluator.js heldReachWrists)
     */
    private static function placeOf(array $s, array $work, array $stance): array
    {
        $work['reach'] = self::handTurned((array) ($work['reach'] ?? []), (float) ($stance['hand_turn'] ?? 0.0)) ?: null;
        $binding = $work['row']['binding'];
        $height = self::heightOf($s, (string) $binding['actor']);
        $heading = (float) $stance['heading'];
        $keys = array_values(array_filter((array) ($work['reach']['keys'] ?? []), static fn (array $key): bool => ($key['share'] ?? null) === null));

        return ['actor' => (string) $binding['actor'], 'height_m' => $height, 'at' => $stance['position'], 'heading' => $heading, 'poses' => self::posturesAt($work['reach'] ?? null, $stance['position'], $heading, $height), 'until' => (float) $binding['end_ms'],
            'keys' => array_map(static function (array $key) use ($stance, $heading, $height): array {
                $out = ['hand' => $key['hand'], 't' => $key['t'], 'position' => self::wristAt($key, $stance['position'], $heading, $height)];

                if (! isset($key['writing'])) {
                    return $out;
                }

                $grip = self::gripAt($key, $stance['position'], $heading, $height);
                $hold = self::add(self::vec($key['position']), $grip['off']);
                $ahead = min(self::FINGERS_AHEAD * $height, self::distance($grip['off'], [0.0, 0.0, 0.0]));
                $away = self::sub($hold, self::add($stance['position'], [0.0, self::HELD_REACH_FROM * $height, 0.0]));

                return $out + ['tip' => $key, 'fingers' => self::sub($hold, self::scale(self::unit($grip['off']), $ahead)), 'aim' => self::add($hold, self::scale(self::unit($away), self::distance($grip['pocket'], [0.0, 0.0, 0.0])))];
            }, $keys)];
    }

    /**
     * @param  ?array{keys: list<array<string, mixed>>, poses: list<string>}  $reach  the wrist keys of a work and the postures it may take (reachMiss())
     * @return list<string> the postures a person who stands there goes through for it: the standing ones when a lean reaches all of it, else the crouched ones
     */
    private static function posturesAt(?array $reach, array $position, float $heading, float $height): array
    {
        $poses = (array) ($reach['poses'] ?? []);
        $standing = array_values(array_filter($poses, static fn (string $pose): bool => ! in_array($pose, self::CROUCHES, true)));
        $crouched = array_values(array_diff($poses, $standing));

        if ($standing === [] || $crouched === []) {
            return $poses;
        }

        return self::reachMiss(['poses' => $standing] + $reach, $position, $heading, null, $height) <= Moto3DBehaviorCompiler::REACH_SLACK_M ? $standing : $crouched;
    }

    /**
     * @param  ?array{keys: list<array<string, mixed>>, poses: list<string>}  $reach  reachMiss()
     * @return bool whether a person who stands there would draw on a surface from its side or its back (DRAWN_FROM_MAX_DEG); false for a work that draws nothing
     */
    private static function behindDrawing(?array $reach, array $position, float $heading, float $height): bool
    {
        $drawing = array_column((array) ($reach['keys'] ?? []), 'writing')[0] ?? null;

        if ($drawing === null) {
            return false;
        }

        $middle = self::vec($drawing['path'][intdiv(count($drawing['path']), 2)]);
        $way = self::unit(self::sub(self::shoulderAt($position, $heading, $reach['poses'][0], (string) $drawing['hand'], $height), $middle));

        return array_sum(array_map(static fn (float $a, float $b): float => $a * $b, $way, self::vec($drawing['normal']))) < cos(deg2rad(self::DRAWN_FROM_MAX_DEG));
    }

    /** @return bool whether the source shows the person standing at a moment of that binding (composition.required of the plan, a region of kind pose) */
    private static function shownUpright(array $s, string $person, array $binding): bool
    {
        return array_filter((array) ($s['plan']['composition']['required'] ?? []), static fn (mixed $required): bool => is_array($required)
            && ($required['region']['kind'] ?? null) === 'pose' && $required['region']['pose'] === 'stand'
            && ($required['runtime_ref'] ?? null) === 'character:'.$person
            && (float) $required['from_ms'] < (float) $binding['end_ms'] && (float) $required['to_ms'] > (float) $binding['start_ms']) !== [];
    }

    /** @return list<list<float>> the grid of a box the share hidden is read on: the middles of one, three or five equal cells along each side by its length (FINE_SIDES_M), at most three along the shortest */
    private static function finePoints(array $box): array
    {
        $sides = [2 * $box['half'][0], $box['y'][1] - $box['y'][0], 2 * $box['half'][1]];
        $thin = array_search(min($sides), $sides, true);
        $steps = array_map(static fn (float $side, int $k): array => match (true) {
            $side < self::FINE_SIDES_M[0] => [0.0],
            $side < self::FINE_SIDES_M[1] || $k === $thin => [-2 / 3, 0.0, 2 / 3],
            default => [-0.8, -0.4, 0.0, 0.4, 0.8],
        }, $sides, [0, 1, 2]);
        $out = [];

        foreach ($steps[0] as $x) {
            foreach ($steps[1] as $y) {
                foreach ($steps[2] as $z) {
                    $local = Moto3DCoordinates::rotateByHeading([$x * $box['half'][0], 0.0, $z * $box['half'][1]], $box['heading']);
                    $out[] = [$box['centre'][0] + $local[0], ($box['y'][0] + $box['y'][1]) / 2 + $y * $sides[1] / 2, $box['centre'][2] + $local[2]];
                }
            }
        }

        return $out;
    }

    /** @return float the shortest distance on the floor between a point and the segment [$from, $to] */
    private static function floorGap(array $from, array $to, array $at): float
    {
        $x = $to[0] - $from[0];
        $z = $to[2] - $from[2];
        $square = $x * $x + $z * $z;
        $share = $square < 1e-12 ? 0.0 : max(0.0, min(1.0, (($at[0] - $from[0]) * $x + ($at[2] - $from[2]) * $z) / $square));

        return hypot($at[0] - $from[0] - $share * $x, $at[2] - $from[2] - $share * $z);
    }

    /**
     * @param  list<float>|array{at: list<float>, toward: ?list<float>}  $place  a root, or a root with the point the person works at
     * @return array{0: list<float>, 1: list<float>} the axis of the body the sight lines see: from the root near the floor to the top of the body, leaned SIGHT_LEAN_M toward the point worked at
     */
    private static function bodyAxis(array $place): array
    {
        $root = self::vec($place['at'] ?? $place);
        $toward = isset($place['toward']) && is_array($place['toward']) ? self::vec($place['toward']) : null;
        $reach = $toward === null ? 0.0 : hypot($toward[0] - $root[0], $toward[2] - $root[2]);
        $lean = $toward !== null && $reach > 1e-6 ? min(self::SIGHT_LEAN_M, $reach) / $reach : 0.0;

        return [
            [$root[0], 0.1 * Moto3DBehaviorCompiler::HEIGHT_M, $root[2]],
            [$root[0] + ($lean > 0.0 ? ($toward[0] - $root[0]) * $lean : 0.0), 0.92 * Moto3DBehaviorCompiler::HEIGHT_M, $root[2] + ($lean > 0.0 ? ($toward[2] - $root[2]) * $lean : 0.0)],
        ];
    }

    /**
     * @param  array<string, mixed>  $binding  the stance binding of the person
     * @param  list<float>  $position  a stance of it
     * @param  list<float>  $toward  the point the person works at from there
     * @return float the share of the samples of the camera of $s['sight'] while the person stands there (from the start of the binding to the start of their next one) on which the camera is inside their body (within SIGHT_RADIUS_M of bodyAxis()): what the camera would film from inside a person; 0 without a sight
     */
    private static function stanceHoldsCamera(array $s, array $binding, array $position, array $toward): float
    {
        $from = (float) $binding['start_ms'];
        $to = INF;

        foreach ($s['rows'] as $row) {
            if ($row['binding']['actor'] === $binding['actor'] && (float) $row['binding']['start_ms'] > $from) {
                $to = min($to, (float) $row['binding']['start_ms']);
            }
        }

        $samples = array_values(array_filter((array) ($s['sight'] ?? []), static fn (array $row): bool => $row['t'] >= $from - 1e-6 && $row['t'] <= $to + 1e-6));

        if ($samples === []) {
            return 0.0;
        }

        [$low, $high] = self::bodyAxis(['at' => $position, 'toward' => $toward]);
        $inside = array_filter($samples, static fn (array $row): bool => self::segmentGap($row['position'], $row['position'], $low, $high) < self::SIGHT_RADIUS_M);

        return round(count($inside) / count($samples), 6);
    }

    /** @return float tolerances camera.max_occluded_frac: the share of a required subject a frame may hide */
    private static function mostHidden(array $s): float
    {
        return (float) ($s['tolerances']['camera']['max_occluded_frac'] ?? 0.25);
    }

    /**
     * @param  array<string, mixed>  $binding  the stance binding of the person
     * @param  list<float>  $position  a stance of it
     * @param  ?list<float>  $toward  the point the person works at from there, which the top of their body leans to
     * @return float how many results (in shares of their read windows) the body of the person standing there hides from the camera of $s['sight'] while they stand there (from the start of the binding to the start of their next one): 0 without a sight; a touch is left to subjectsHidden(), which knows the hand that makes it
     */
    private static function stanceBlocks(array $s, array $binding, array $position, ?array $toward = null): float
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

        foreach (array_filter((array) ($s['subjects'] ?? []), static fn (array $subject): bool => ! isset($subject['touch'])) as $subject) {
            $total += ($subject['weight'] ?? 1.0) * self::hiddenShare($sight, $subject, static fn (float $t): array => [['at' => $position, 'toward' => $toward]], $from, $to, self::mostHidden($s));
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
                $start = $option['starts'][$person] ?? null;
                $line = $start === null ? [] : [[0.0, ['actor' => $person, 'height_m' => self::heightOf($s, $person), 'at' => self::vec($start['position']), 'heading' => (float) ($start['heading'] ?? 0.0)]]];

                foreach ($s['rows'] as $row) {
                    $id = $row['binding']['binding_id'];

                    if ($row['binding']['actor'] === $person && isset($option['stances'][$id])) {
                        $line[] = [(float) $row['binding']['start_ms'], isset($layout['points'][$id]) ? self::placeOf($s, $layout['points'][$id], $option['stances'][$id])
                            : ['actor' => $person, 'height_m' => self::heightOf($s, $person), 'at' => self::vec($option['stances'][$id]['position']), 'heading' => (float) $option['stances'][$id]['heading']]];
                    }
                }

                usort($line, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                $timelines[$person] = $line;
            }

            $places = static function (float $t) use ($timelines): array {
                $out = [];

                foreach ($timelines as $line) {
                    $at = null;

                    foreach ($line as [$from, $place]) {
                        if ($from <= $t + 1e-6) {
                            $at = $place;
                        }
                    }

                    if ($at !== null) {
                        $out[] = $at;
                    }
                }

                return $out;
            };
            $hidden = self::subjectsHidden($sight, $subjects, $places, 0.0, INF, self::mostHidden($s));
            $layout['options'][$k]['blocked'] = round($hidden['over'], 6);
            $layout['options'][$k]['score'] = round((float) $option['score'] - self::SIGHT_PENALTY * $hidden['over'] - $hidden['mean'], 6);
        }

        usort($layout['options'], static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $layout['score'] = $layout['options'][0]['score'];

        return $layout;
    }

    /** @return float the shortest distance between the segments [$p0, $p1] and [$q0, $q1] */
    private static function segmentGap(array $p0, array $p1, array $q0, array $q1): float
    {
        [$ux, $uy, $uz] = $u = self::sub($p1, $p0);
        [$vx, $vy, $vz] = $v = self::sub($q1, $q0);
        [$wx, $wy, $wz] = self::sub($p0, $q0);
        $a = $ux * $ux + $uy * $uy + $uz * $uz;
        $b = $ux * $vx + $uy * $vy + $uz * $vz;
        $c = $vx * $vx + $vy * $vy + $vz * $vz;
        $d = $ux * $wx + $uy * $wy + $uz * $wz;
        $e = $vx * $wx + $vy * $wy + $vz * $wz;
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

    /** @return array{height_m: float, distance_m: float, azimuth_deg: ?float, elevation_deg: float, vertical: string, target: ?string, target_part: ?string, moves: array<string, array{move: ?string, value: ?float, unit: ?string}>} the approved camera numbers of the shot (else of the draft context); vertical height when it approves a height and no elevation (vertical_mode height: the camera stands at that height and aims at its target, as Moto3DCameraCompiler places it; elevationAt()), else elevation */
    private static function cameraSource(array $s): array
    {
        $camera = (array) ($s['shot']['camera'] ?? []);
        $context = (array) ($s['draft']['context']['camera'] ?? []);
        $number = static fn (string $key, float $fallback): float => Moto3DCoordinates::finite($camera[$key] ?? null) ? (float) $camera[$key] : (Moto3DCoordinates::finite($context[$key] ?? null) ? (float) $context[$key] : $fallback);
        $level = Moto3DCoordinates::finite($camera['height_m'] ?? null) && ! Moto3DCoordinates::finite($camera['elevation_deg'] ?? null) && ! Moto3DCoordinates::finite($context['elevation_deg'] ?? null);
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
            'vertical' => $level ? 'height' : 'elevation',
            'target' => is_string($camera['target'] ?? null) ? $camera['target'] : null,
            'target_part' => is_string($camera['target_part'] ?? null) ? $camera['target_part'] : null,
            'target_ref' => is_string($camera['target_ref'] ?? null) ? $camera['target_ref'] : null,
            'moves' => $moves,
        ];
    }

    /**
     * @param  array<string, mixed>  $source  cameraSource()
     * @param  float  $y  the height of the point the camera looks at
     * @return ?float the elevation the camera looks at that point with from the approved distance: the approved elevation; under an approved height (vertical height) the one that puts the camera at that height, asin of the rise over the distance; null when the height lies the distance or more above or below the point (Moto3DCameraCompiler: camera.pose_unsolvable)
     */
    private static function elevationAt(array $source, float $y): ?float
    {
        if ($source['vertical'] !== 'height') {
            return $source['elevation_deg'];
        }

        $rise = $source['height_m'] - $y;

        return abs($rise) >= $source['distance_m'] ? null : rad2deg(asin($rise / $source['distance_m']));
    }

    /**
     * @return ?array{box: ?array{center: list<float>, size: list<float>}, point: ?list<float>} null when the target is none of these or cannot be placed before the layout
     */
    /**
     * @return ?list<float> the world middle of a part the plan places off the vehicle on a set component at 0 ms (initial_state parent object:<id> with a position): the middle of its extent turned by its rotation, in the frame of the component; null for a part on the vehicle
     */
    private static function partOnObject(array $s, string $partId): ?array
    {
        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');

        foreach ((array) ($s['plan']['initial_state']['parts'] ?? []) as $row) {
            if (($row['part_id'] ?? null) !== $partId || ! str_starts_with((string) ($row['parent'] ?? ''), 'object:') || ! Moto3DStructure::vec3($row['position'] ?? null)) {
                continue;
            }

            $component = $components[substr((string) $row['parent'], 7)] ?? null;
            $box = $s['parts'][$partId]['box'] ?? null;
            $origin = $s['parts'][$partId]['part']['transform']['position'] ?? null;

            if (! is_array($component) || ! is_array($box['center'] ?? null) || ! Moto3DStructure::vec3($origin)) {
                return null;
            }

            $local = self::add(self::vec($row['position']), Moto3DCoordinates::rotateByHeading(self::sub(self::vec($box['center']), self::vec($origin)), (float) ($row['rotation_deg'][1] ?? 0)));

            return self::add(self::vec($component['position']), Moto3DCoordinates::rotateByHeading($local, (float) ($component['heading_deg'] ?? 0)));
        }

        return null;
    }

    private static function filmTarget(array $s, string $ref): ?array
    {
        $record = null;

        foreach ((array) ($s['shot']['film_set']['registry'] ?? []) as $row) {
            if (is_array($row) && ($row['semantic_ref'] ?? null) === $ref) {
                $record = $row;

                break;
            }
        }

        if ($record === null) {
            return null;
        }

        $components = array_column((array) ($s['plan']['environment']['instance']['components'] ?? []), null, 'id');

        if ($record['kind'] === 'feature') {
            $min = [INF, INF, INF];
            $max = [-INF, -INF, -INF];

            foreach ((array) ($record['members'] ?? []) as $member) {
                $box = $s['parts'][substr((string) $member, 5)]['box'] ?? null;

                for ($k = 0; is_array($box) && $k < 3; $k++) {
                    $min[$k] = min($min[$k], $box['min'][$k]);
                    $max[$k] = max($max[$k], $box['max'][$k]);
                }
            }

            return is_finite($min[0]) ? ['box' => ['center' => [($min[0] + $max[0]) / 2, ($min[1] + $max[1]) / 2, ($min[2] + $max[2]) / 2], 'size' => [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]]], 'point' => null] : null;
        }

        if ($record['kind'] === 'zone' && is_array($record['transform']['position'] ?? null)) {
            return ['box' => null, 'point' => self::vec($record['transform']['position'])];
        }

        if ($record['kind'] === 'object' && is_string($record['runtime_ref'] ?? null) && isset($components[substr($record['runtime_ref'], 7)])) {
            $component = $components[substr($record['runtime_ref'], 7)];

            return ['box' => null, 'point' => self::add(self::vec($component['position']), [0.0, (float) $component['size'][1] / 2, 0.0])];
        }

        if ($record['kind'] === 'prop' && is_string($record['runtime_ref'] ?? null)) {
            foreach ((array) ($s['execution']['resources'] ?? []) as $resource) {
                $parent = (string) ($resource['parent_at_start'] ?? '');

                if (($resource['id'] ?? null) === $record['runtime_ref'] && str_starts_with($parent, 'object:') && isset($components[substr($parent, 7)]) && Moto3DStructure::vec3($resource['position'] ?? null)) {
                    $component = $components[substr($parent, 7)];

                    return ['box' => null, 'point' => self::add(self::vec($component['position']), Moto3DCoordinates::rotateByHeading(self::vec($resource['position']), (float) ($component['heading_deg'] ?? 0)))];
                }
            }
        }

        return null;
    }

    /**
     * @return list<array{point: list<float>, basis: string, offset: float, ref: string}>
     */
    private static function looks(array $s, array $vehicle, array $layout, array $source): array
    {
        $y = $source['vertical'] === 'height' ? null : $source['height_m'] - $source['distance_m'] * sin(deg2rad($source['elevation_deg']));
        $tracking = array_filter((array) $s['plan']['camera']['functions'], static fn (array $function): bool => in_array($function['kind'] ?? null, ['tracking', 'follow'], true)) !== [];
        $box = null;
        $ref = 'vehicle';
        $film = $source['target'] === 'place' && is_string($source['target_ref'] ?? null) ? self::filmTarget($s, (string) $source['target_ref']) : null;
        $placed = $source['target'] === 'part' && $source['target_part'] !== null ? self::partOnObject($s, (string) $source['target_part']) : null;

        if ($placed !== null) {
            $film = ['box' => null, 'point' => $placed, 'ref' => 'part:'.$source['target_part']];
        } elseif ($source['target'] === 'part' && $source['target_part'] !== null && isset($s['parts'][$source['target_part']]['box'])) {
            $box = $s['parts'][$source['target_part']]['box'];
            $ref = 'part:'.$source['target_part'];
        } elseif (is_array($film['box'] ?? null)) {
            $box = $film['box'];
            $ref = (string) $source['target_ref'];
        } elseif (in_array($source['target'], ['motorcycle', 'vehicle'], true) || $source['target'] === null && $layout['points'] === []) {
            $box = self::restBox($s);
        }

        if ($tracking) {
            return self::trackLooks($s, $vehicle, $source, $ref, $box);
        }

        $targets = [];
        $objects = $box === null && in_array($source['target'], array_keys(self::OBJECT_TARGETS), true) ? self::targetObjects($s, (string) $source['target']) : [];

        if ($box === null && is_array($film['point'] ?? null)) {
            $objects = [[$film['point'], (string) ($film['ref'] ?? $source['target_ref'])]];
        }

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
                    $out[] = ['point' => [$target[0] + $direction[0] * $offset, $y ?? (float) $target[1], $target[2] + $direction[2] * $offset], 'basis' => $basis, 'offset' => round($offset, 4), 'ref' => $basis, 'target' => $target];
                }
            }
        }

        return $out;
    }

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

    private static function workViewPoint(array $work): array
    {
        $wrists = (array) ($work['wrists'] ?? []);
        if ($wrists === []) return $work['point'];
        return array_map(static fn (int $axis): float => array_sum(array_column($wrists, $axis)) / count($wrists), [0,1,2]);
    }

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
        [$x, $y] = self::frameOffset($camera, $look, $point, $focal);
        $safe = Moto3DShotDraft::SAFE_AREA;

        return $x <= $safe['w'] && $y <= $safe['h'];
    }

    /** @return array{0: float, 1: float} how far from the centre of the frame of a camera at a position looking at a point another point shows, across and up, in half frames (1 the edge of the frame); INF for a point behind the camera */
    private static function frameOffset(array $camera, array $look, array $point, float $focal): array
    {
        $forward = self::unit(self::sub($look, $camera));
        $right = self::unit([$forward[2], 0.0, -$forward[0]]);
        $up = [$right[1] * $forward[2] - $right[2] * $forward[1], $right[2] * $forward[0] - $right[0] * $forward[2], $right[0] * $forward[1] - $right[1] * $forward[0]];
        $v = self::sub($point, $camera);
        $z = $v[0] * $forward[0] + $v[1] * $forward[1] + $v[2] * $forward[2];

        if ($z <= 1e-6) {
            return [INF, INF];
        }

        [$tanX, $tanY] = self::frameTangents($focal);

        return [abs($v[0] * $right[0] + $v[1] * $right[1] + $v[2] * $right[2]) / $z / $tanX, abs($v[0] * $up[0] + $v[1] * $up[1] + $v[2] * $up[2]) / $z / $tanY];
    }

    /**
     * @return list<array{point: list<float>, basis: string, offset: float, ref: string}>
     */
    private static function trackLooks(array $s, array $vehicle, array $source, string $ref, ?array $box): array
    {
        $rise = $source['distance_m'] * sin(deg2rad($source['elevation_deg']));
        $box ??= self::restBox($s);
        $target = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading($box['center'], $vehicle['heading']));
        $out = [['point' => $target, 'basis' => $ref, 'offset' => 0.0, 'ref' => $ref]];

        if ($source['vertical'] === 'height' ? self::elevationAt($source, $target[1]) !== null : abs($target[1] + $rise - $source['height_m']) <= Moto3DShotPlanCheck::HEIGHT_SLACK_M) {
            return $out;
        }

        $fits = [];

        foreach ($s['parts'] as $id => $row) {
            if ($row['box'] === null || ! $row['built']) {
                continue;
            }

            $point = self::add($vehicle['position'], Moto3DCoordinates::rotateByHeading($row['box']['center'], $vehicle['heading']));

            if ($source['vertical'] === 'height' ? self::elevationAt($source, $point[1]) !== null : abs($point[1] + $rise - $source['height_m']) <= Moto3DShotPlanCheck::HEIGHT_SLACK_M - 1e-6) {
                $fits[] = ['point' => $point, 'basis' => "part:{$id}", 'offset' => round(self::distance($point, $target), 6), 'ref' => "part:{$id}"];
            }
        }

        usort($fits, static fn (array $a, array $b): int => [$a['offset'], $a['ref']] <=> [$b['offset'], $b['ref']]);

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
                        $out[] = ['center' => self::round6($point), 'radius_m' => round($source['distance_m'] * cos(deg2rad(self::elevationAt($source, (float) $point[1]) ?? $source['elevation_deg'])), 6), 'from_deg' => round($azimuth, 4), 'to_deg' => round($azimuth + $sign * $sweep, 4), 'height_m' => round($position[1], 6)];
                    }
                }

                break;
            case 'pan':
            case 'tilt':
                $ends = [];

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

        $end = self::cameraEndpoint($kind, $move, $position, $point);
        if ($end !== null && in_array($kind, ['dolly', 'truck', 'macro_slide', 'crane', 'pedestal'], true)) {
            $measured = ['from' => self::round6($position), 'to' => self::round6($end), 'look_at' => self::round6($point)];
            if (($s['policy'] ?? null) === Moto3DRenderPolicy::READABLE) $out = [$measured];
            else array_unshift($out, $measured);
        }
        if (($s['policy'] ?? null) === Moto3DRenderPolicy::READABLE) {
            foreach ($out as &$params) {
                if (in_array($kind, ['dolly', 'truck', 'macro_slide', 'crane', 'pedestal', 'orbit'], true)
                    && count($s['plan']['camera']['functions']) === 1) $params['ease'] = 'smooth';
            }
            unset($params);
        }
        return $out;
    }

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
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>, placed_parts: list<string>, sourced_parts: array<string, array<string, mixed>>, unplaced_parts: list<array<string, mixed>>} the candidate built, with the parts placeParts() put down and the planner.no_room errors of those it found no free place for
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
                $side = $s['sides'][$row['binding']['actor']] ?? null;

                if ($side !== null && is_float($stance['aside_m'] ?? null)) {
                    $said = implode('; ', array_map(static fn (array $row): string => "{$row['pointer']} \"{$row['text']}\"", $side['evidence']));
                    $where = match ($side['side']) {
                        'left' => 'bên trái khung so với',
                        'right' => 'bên phải khung so với',
                        default => 'cạnh đầu của',
                    };
                    $execution['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/stand_azimuth_deg", 'basis' => "Nguồn đặt {$row['binding']['actor']} {$where} {$side['anchor']} ({$said}); ".($stance['aside_m'] >= $side['min_offset_m'] ? "chỗ đứng của {$id} lệch {$stance['aside_m']} m về bên đó." : "không chỗ nào bên đó làm được {$id} mà vẫn thấy rõ những gì nguồn đòi: chỗ chọn chỉ lệch {$stance['aside_m']} m.")];
                }

                if ((float) ($stance['turn'] ?? 0.0) !== 0.0) {
                    $execution['bindings'][$row['index']]['parameters']['body_turn_deg'] = $stance['turn'];
                    $straight = (array) ($stance['straight'] ?? []);
                    $why = array_filter([
                        (float) ($straight['short_m'] ?? 0.0) > 0.0 ? 'tay thiếu '.round((float) $straight['short_m'], 3).' m' : null,
                        (float) ($straight['covered'] ?? 0.0) > (float) $stance['covered'] ? 'thân che nhiều hơn thứ nguồn đòi thấy' : null,
                        (float) ($straight['arm_covers'] ?? 0.0) > (float) $stance['arm_covers'] ? 'cánh tay che chỗ làm việc nhiều hơn' : null,
                        (float) ($straight['face_away'] ?? 0.0) > (float) $stance['face_away'] ? 'mặt quay khỏi camera' : null,
                    ]);
                    $execution['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/body_turn_deg", 'basis' => "Nguồn không định hướng thân của {$row['binding']['actor']} khi làm {$id}. Đứng tại chỗ này mà quay thẳng vào điểm làm việc thì ".($why === [] ? 'người đó khuất hơn' : implode(', ', $why)).'; thân xoay tại chỗ '.abs($stance['turn']).'° sang '.($stance['turn'] > 0 ? 'trái' : 'phải').' của người đó.'];
                }

                if ((float) ($stance['hand_turn'] ?? 0.0) !== 0.0) {
                    $execution['bindings'][$row['index']]['parameters']['hand_turn_deg'] = $stance['hand_turn'];
                    $execution['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/hand_turn_deg", 'basis' => "Nguồn không ghi bàn tay của {$row['binding']['actor']} cầm {$row['binding']['objects']['tool']} theo hướng nào khi làm {$id}. Ở hướng gần tư thế cầm tự nhiên nhất, tay che thứ nguồn đòi thấy nhiều hơn; bàn tay xoay ".abs($stance['hand_turn']).'° quanh thân dụng cụ, cổ tay vẫn trong tầm gập '.self::WRIST_BEND_MAX_DEG.'°.'];
                }

                if (is_float($stance['next_opening_out'] ?? null)) {
                    $execution['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/stand_azimuth_deg", 'basis' => 'Nguồn không định chỗ đứng của '.$row['binding']['actor'].' khi làm '.$id.'; đây là chỗ đứng cuối của người đó trong shot, '.$s['opening_after']['shot_id'].' mở tại chỗ ngay sau và camera mở đầu đã duyệt của nó phải thấy người đó (hộp của vật người đó cầm hoặc của chính người đó, đặt trên thân như khi lập riêng '.$s['opening_after']['shot_id'].'), nên trong các chỗ đứng việc cho phép bộ giải ưu tiên chỗ để hộp đó còn trong khung: '.($stance['next_opening_out'] <= 0.0 ? 'trong khung' : 'ra ngoài khung '.$stance['next_opening_out'].' nửa khung').' ('.self::VERSION.').'];
                }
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

        [$plan, $placed, $sourced, $unplaced] = self::placeParts($s, $plan, $vehicle);
        $execution = self::placeResources($s, $execution, $plan);

        return ['plan' => $plan, 'execution' => $execution, 'placed_parts' => $placed, 'sourced_parts' => $sourced, 'unplaced_parts' => $unplaced];
    }

    /**
     * @return list<array<string, mixed>> planner.no_room for every set object of the plan the film set of the shot found no free spot for on the top the source puts it on (Moto3DFilmSet::forShot() layout_problems): a layout problem no mode lets through, at the component the runtime builds for it, with the top, the size of the object and what fills the top. The set is fixed before the solver, so no candidate answers it: it is added once to what the solver returns, never to the errors candidates are ranked by
     */
    private static function setRoom(array $s, array $plan): array
    {
        $index = array_flip(array_map(static fn (mixed $component): string => is_array($component) ? (string) ($component['id'] ?? '') : '', array_values((array) ($plan['environment']['instance']['components'] ?? []))));
        $out = [];

        foreach ((array) ($s['shot']['film_set']['layout_problems'] ?? []) as $row) {
            $id = is_array($row) && ($row['code'] ?? null) === 'planner.no_room' && is_string($row['runtime_ref'] ?? null) ? substr($row['runtime_ref'], 7) : null;

            if ($id === null || ! isset($index[$id])) {
                continue;
            }

            $out[] = self::problem($s, 'planner.no_room', "/environment/instance/components/{$index[$id]}/position", (string) $row['message'], $row['expected'] ?? null, ['object' => $row['semantic_ref'] ?? null, 'runtime_ref' => $row['runtime_ref'], 'support' => $row['support_ref'] ?? null] + (array) ($row['actual'] ?? []));
        }

        return $out;
    }

    /**
     * @return array{errors: list<array<string, mixed>>, compiled: array<string, mixed>}
     */
    private static function validate(array $s, array $built): array
    {
        $compiled = Moto3DBehaviorCompiler::compile($built['plan'], $built['execution'], $s['manifest'], Moto3DCameraCheck::sourceContext((array) $s['shot']) + ['bodies' => $s['bodies'] ?? []]);
        $errors = [...($built['unplaced_parts'] ?? []), ...array_values(array_filter($compiled['problems'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error'))];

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
                $problems[] = self::problem($s, 'planner.solver_limit', '/camera/start', 'camera theo số đã duyệt (cao '.$source['height_m'].' m, cách '.$source['distance_m'].' m, '.($source['vertical'] === 'height' ? 'nhìn thẳng vào mục tiêu từ độ cao đó' : 'góc cao '.$source['elevation_deg'].'°').($source['azimuth_deg'] === null ? '' : ', phương vị '.$source['azimuth_deg'].'° quanh xe').') chưa đứng được trong phòng và vùng camera ở '.count($tried).' chỗ đặt bộ giải đã thử: tốt nhất xe hướng '.$top['vehicle_heading_deg'].'°, camera ở '.self::show($top['camera']).', ra ngoài '.($top['worst']['reason'] ?? '?').' '.($top['worst']['ref'] ?? '').' '.round(-$top['worst']['margin_m'], 3).' m. Bộ giải mới thử hết các phương án trên lưới của nó ('.implode(', ', array_keys($sampled)).' do bộ giải chọn mẫu) — đây là giới hạn tìm kiếm của ta, không phải bằng chứng nguồn sai; không tự dời camera.', ['sources' => array_values(array_unique($pointers)), 'basis' => ['camera' => 'source', 'zones' => 'source'] + array_fill_keys(array_keys($sampled), 'solver'), 'sampled' => $sampled], ['best' => $top, 'tried' => $tried]);
            }
        }

        if ($cameras !== [] && $passing === [] && ! self::spent($s) && ($sampled ?? null) === [] && isset($source, $top, $tried, $pointers)) {
            $problems[] = self::problem($s, 'planner.source_conflict', '/camera/start', 'camera theo số đã duyệt (cao '.$source['height_m'].' m, cách '.$source['distance_m'].' m, '.($source['vertical'] === 'height' ? 'nhìn thẳng vào mục tiêu từ độ cao đó' : 'góc cao '.$source['elevation_deg'].'°').($source['azimuth_deg'] === null ? '' : ', phương vị '.$source['azimuth_deg'].'° quanh xe').') không đứng được trong phòng và vùng camera với mọi chỗ đặt xe nguồn cho phép ('.count($tried).' chỗ đặt, mỗi điểm nhìn trên mục tiêu): tốt nhất xe hướng '.$top['vehicle_heading_deg'].'°, camera ở '.self::show($top['camera']).', ra ngoài '.($top['worst']['reason'] ?? '?').' '.($top['worst']['ref'] ?? '').' '.round(-$top['worst']['margin_m'], 3).' m — sửa số camera của shot hoặc bố cục địa điểm, không tự dời camera.', ['sources' => array_values(array_unique($pointers)), 'basis' => ['camera' => 'source', 'zones' => 'source', 'vehicle' => $top['position_fixed'] ? 'source' : 'solver']], ['best' => $top, 'tried' => $tried]);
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
            $turning = $best['candidate']['layout']['probe']['pick_turns'][$id] ?? null;
            $swing = $turning === null ? 0.0 : hypot($turning['arm'][0], $turning['arm'][2]);
            $pick = $turning['centre'] ?? $pick;

            if ($start !== null) {
                $legs[] = max(0.0, hypot($pick[0] - $start[0][0], $pick[2] - $start[0][2]) - $start[1] - $swing);
            }

            $legs[] = max(0.0, hypot($points[$id]['point'][0] - $pick[0], $points[$id]['point'][2] - $pick[2]) - $points[$id]['range'][1] - $swing);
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

    /** @return float engine limit: the farthest floor distance from its root at which a standing person's wrist can be in any pose a part is handled in (every one but Moto3DBehaviorCompiler::REST_POSE: the horizontal offset of the shoulder of Moto3DBehaviorCompiler, the arm and the reach slack), in metres */
    public static function armFloor(float $h = Moto3DBehaviorCompiler::HEIGHT_M): float
    {
        $body = Moto3DBehaviorCompiler::BODY;
        $most = 0.0;

        foreach (array_diff_key(Moto3DBehaviorCompiler::POSES, [Moto3DBehaviorCompiler::REST_POSE => true]) as [$pelvis, $pitch]) {
            $forward = $pelvis[2] * $h + $body['spine_length'] * $h * sin(deg2rad(0.4 * $pitch)) + $body['shoulder_rise'] * $h * sin(deg2rad($pitch));
            $most = max($most, hypot($body['shoulder_half_width'] * $h, $forward));
        }

        return $most + ($body['upper_arm'] + $body['lower_arm']) * $h + Moto3DBehaviorCompiler::REACH_SLACK_M;
    }

    /**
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

    /** @return array<string, mixed> the plan with a vehicle placement; a plan of the film contract also with the distance the placement says the vehicle has rolled; a heading the composition of the shot gives (source_view) with the assumption that names its phrases */
    private static function withVehicle(array $plan, array $vehicle): array
    {
        $plan['vehicle']['position'] = $vehicle['position_fixed'] ? $vehicle['position'] : self::round6($vehicle['position']);
        $plan['vehicle']['heading_deg'] = round(Moto3DCoordinates::normalizeDeg((float) $vehicle['heading']), 4);

        if (is_array($vehicle['view'] ?? null)) {
            $view = $vehicle['view'];
            $plan['assumptions'][] = ['path' => 'vehicle.heading_deg', 'value' => $plan['vehicle']['heading_deg'],
                'basis' => 'Bố cục của shot cho camera thấy xe '.self::VIEW_NAMES[$view['view']].' ('.implode('; ', array_map(static fn (array $row): string => "\"{$row['phrase']}\" ở {$row['pointer']}", $view['evidence'])).'): camera ở phương vị '.$view['camera_azimuth_deg'].'° trong thế giới (azimuth_deg của nguồn trong frame_ref), xe quay để camera ở '.implode(' hoặc ', $view['relative_deg']).'° tính từ đầu xe (subject_views, '.$view['pin']['version'].', '.$view['pin']['sha256'].'); số camera của nguồn giữ nguyên.'];
        }

        if (is_array($vehicle['group'] ?? null)) {
            $plan['assumptions'][] = ['path' => 'vehicle.heading_deg', 'value' => $plan['vehicle']['heading_deg'], 'basis' => (string) $vehicle['group']['basis']];
        }

        if (is_array($vehicle['nudge'] ?? null)) {
            $plan['assumptions'][] = ['path' => 'vehicle.position', 'value' => $plan['vehicle']['position'], 'basis' => $vehicle['nudge']['basis'].': dời '.$vehicle['nudge']['shift_m'].' m từ '.json_encode($vehicle['nudge']['from']).' giữ hướng xe, không dời vật, không cắt xe.'];
        }

        if (Moto3DShotDraft::isFilm($plan) && ($vehicle['distance_m'] ?? null) !== null) {
            $plan['vehicle']['distance_m'] = round((float) $vehicle['distance_m'], 6);
        }

        return $plan;
    }

    /**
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
     * @return array{0: array<string, mixed>, 1: list<string>, 2: array<string, array{support: string, sources: list<string>}>, 3: list<array<string, mixed>>} the plan, the parts placed, those of them a source put on their support, and the planner.no_room errors
     */
    private static function placeParts(array $s, array $plan, array $vehicle): array
    {
        $placed = [];
        $sourced = [];
        $used = [];
        $floor = [];
        $unplaced = [];
        $staged = self::stagedParts($s);
        $staging = self::stagingSupports($s, $plan);
        $components = array_column((array) ($plan['environment']['instance']['components'] ?? []), null, 'id');
        $frames = self::assemblyFrames($s, $plan, $components);
        $boxes = self::vehicleBoxes($s, $vehicle['position'], (float) $vehicle['heading']);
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
            $frame = $frames[$id] ?? ['position' => $vehicle['position'], 'heading' => (float) $vehicle['heading']];
            $rest = self::add($frame['position'], Moto3DCoordinates::rotateByHeading(self::vec($s['parts'][$id]['part']['transform']['position'] ?? [0, 0, 0]), $frame['heading']));
            $own = $box === null ? self::PART_GAP_M / 2 : max(self::PART_GAP_M / 2, max($box['size'][0], $box['size'][2]) / 2);
            $sewn = null;

            foreach ($s['rows'] as $binding) {
                if ($binding['behavior']['id'] === 'sew_stitch' && ($binding['binding']['objects']['target'] ?? null) === "part:{$id}" && is_string($binding['binding']['objects']['support'] ?? null)) {
                    $sewn = $components[substr($binding['binding']['objects']['support'], 7)] ?? null;
                }
            }

            $pool = $sewn === null && isset($staged[$id]) && $staging !== [] ? $staging : null;
            $supports = $sewn !== null ? [$sewn] : self::supportsNearest($pool, $components, $rest);
            $zones = array_values(array_filter((array) ($s['instance_zones']['subject'] ?? []), 'is_array'));
            $here = $supports === [] ? null : (self::zoneAt($zones, self::vec($supports[0]['position']))['id'] ?? null);
            $near = array_values(array_filter($supports, static fn (array $support): bool => in_array($support['id'], array_column($pool ?? [], 'id'), true) || (self::zoneAt($zones, self::vec($support['position']))['id'] ?? null) === $here));
            $far = array_values(array_filter($supports, static fn (array $support): bool => ! in_array($support, $near, true)));
            $anchor = $supports === [] ? $rest : self::vec($supports[0]['position']);
            $full = [];
            $spot = null;
            $point = null;
            $support = null;

            foreach ([$near, null, $far] as $group) {
                if ($group === null) {
                    $point = $sewn === null ? self::floorSpot($s, $plan, $boxes, $floor, $anchor, $own) : null;

                    if ($point !== null) {
                        break;
                    }

                    continue;
                }

                foreach ($group as $support) {
                    $spot = self::topSpot($s, $support, $plan, $components, $used[$support['id']] ?? [], $rest, $own, $lift);

                    if ($spot !== null) {
                        break 2;
                    }

                    $full[] = 'object:'.$support['id'];
                }
            }

            $path = "/initial_state/parts/{$k}/position";

            if ($spot !== null) {
                $used[$support['id']][] = ['at' => $spot['offset'], 'half' => $own];
                $plan['initial_state']['parts'][$k]['position'] = $spot['position'];
                $placed[] = $id;

                if ($pool !== null && in_array($support['id'], array_column($pool, 'id'), true)) {
                    $sourced[$id] = ['support' => 'object:'.$support['id'], 'sources' => [...$staged[$id], ...self::stagingPointers($s, (string) $support['id'])]];
                }

                if ($full !== []) {
                    $plan['assumptions'][] = ['path' => "initial_state.parts.{$id}.position", 'value' => ['support' => 'object:'.$support['id'], 'position' => $spot['position'], 'full' => $full],
                        'basis' => "Part {$id} waits off the vehicle; ".implode(', ', $full).' has no free span for it beside the parts and objects already on its top, so it rests on object:'.$support['id'].', the nearest support with room. Library sizes are unchanged and nothing overlaps.'];
                }

                continue;
            }

            if ($point !== null) {
                $floor[] = ['at' => $point, 'radius' => $own];
                $plan['initial_state']['parts'][$k]['position'] = self::round6([$point[0], $lift, $point[2]]);
                $placed[] = $id;
                $plan['assumptions'][] = ['path' => "initial_state.parts.{$id}.position", 'value' => ['support' => 'floor', 'position' => $plan['initial_state']['parts'][$k]['position'], 'full' => $full],
                    'basis' => "Part {$id} waits off the vehicle; ".($full === [] ? 'the set has no table or shelf' : implode(', ', $full).' has no free span for it').', so it rests on the floor at the nearest spot clear of the vehicle, the set objects, the people where they start and the parts already on the floor. Library sizes are unchanged and nothing overlaps.'];

                continue;
            }

            $want = self::round6([$rest[0], $lift, $rest[2]]);
            $plan['initial_state']['parts'][$k]['position'] = $want;
            $placed[] = $id;
            $unplaced[] = self::problem($s, 'planner.no_room', $path, "chi tiết {$id} chờ lắp (ngang ".round(2 * $own, 3).' m) không còn chỗ trống: '.($full === [] ? 'bối cảnh không có bàn hay kệ' : implode(', ', $full).' đã kín dọc mặt trên').($sewn === null ? ', sàn quanh đó cũng không có chỗ cách xe, vật của bối cảnh, người và chi tiết khác' : ' (bước khâu làm việc trên chính mặt này)').' — không đặt chồng; cần thêm chỗ đặt trong bố cục địa điểm hoặc sửa kích thước thư viện.',
                ['clear_of' => ['parts', 'objects', 'vehicle', 'people']], ['part' => $id, 'extent_m' => round(2 * $own, 4), 'full' => $full, 'floor' => $sewn === null, 'wanted' => $want]);
        }

        return [$plan, $placed, $sourced, $unplaced];
    }

    /**
     * @param  ?list<array<string, mixed>>  $pool  the staging supports, when the part is staged
     * @param  array<string, array<string, mixed>>  $components  the components of the set by id
     * @return list<array<string, mixed>> the supports a waiting part may rest on: the staging pool first, then every table and shelf of the set, each group nearest the mount first
     */
    private static function supportsNearest(?array $pool, array $components, array $rest): array
    {
        $tops = array_values(array_filter($components, static fn (array $component): bool => in_array($component['type'] ?? null, ['table', 'shelf'], true)));
        $groups = $pool === null ? [$tops] : [$pool, array_values(array_filter($tops, static fn (array $component): bool => ! in_array($component['id'], array_column($pool, 'id'), true)))];
        $out = [];

        foreach ($groups as $group) {
            usort($group, static fn (array $a, array $b): int => hypot((float) $a['position'][0] - $rest[0], (float) $a['position'][2] - $rest[2]) <=> hypot((float) $b['position'][0] - $rest[0], (float) $b['position'][2] - $rest[2]));
            array_push($out, ...$group);
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $components  the components of the set by id
     * @param  list<array{at: float, half: float}>  $taken  the parts this search already put on the top, by their offset along its longer side
     * @return ?array{offset: float, position: list<float>} where a part of a half extent rests on the top of a support: the free offset along its longer side nearest the mount (spreadOffsets()), clear of the parts already put there, the objects standing on the top and the parts the plan already places on it (topTaken()), across it as near the mount as the top allows; null when no span of the top is free
     */
    private static function topSpot(array $s, array $support, array $plan, array $components, array $taken, array $rest, float $own, float $lift): ?array
    {
        $size = self::vec($support['size']);
        $heading = (float) ($support['heading_deg'] ?? 0);
        $along = Moto3DCoordinates::rotateByHeading($size[0] >= $size[2] ? [1.0, 0.0, 0.0] : [0.0, 0.0, 1.0], $heading);
        $across = [-$along[2], 0.0, $along[0]];
        $centre = self::vec($support['position']);
        $limit = max(0.0, max($size[0], $size[2]) / 2 - $own);
        $side = max(0.0, min($size[0], $size[2]) / 2 - min($own, min($size[0], $size[2]) / 2));
        $toward = self::sub($rest, $centre);
        $want = max(-$limit, min($limit, $toward[0] * $along[0] + $toward[2] * $along[2]));
        $free = self::spreadOffsets($want, $limit, [...$taken, ...self::topTaken($s, $support, $plan, $components, $along)], $own);

        if ($free === []) {
            return null;
        }

        $cross = max(-$side, min($side, $toward[0] * $across[0] + $toward[2] * $across[2]));

        return ['offset' => $free[0], 'position' => self::round6([$centre[0] + $along[0] * $free[0] + $across[0] * $cross, $centre[1] + $size[1] + $lift, $centre[2] + $along[2] * $free[0] + $across[2] * $cross])];
    }

    /**
     * @param  array<string, array<string, mixed>>  $components  the components of the set by id
     * @param  list<float>  $along  the longer side of the top
     * @return list<array{at: float, half: float}> the spans of the longer side of a top already taken: the objects of the set standing on it (their base at its top, their centre over its footprint) and the parts the plan already places on it with a position (parent the support), by their offset from its centre and their half length along it
     */
    private static function topTaken(array $s, array $support, array $plan, array $components, array $along): array
    {
        $centre = self::vec($support['position']);
        $heading = (float) ($support['heading_deg'] ?? 0);
        $top = $centre[1] + (float) $support['size'][1];
        $out = [];

        foreach ($components as $component) {
            if (($component['id'] ?? null) === $support['id'] || ! Moto3DStructure::vec3($component['position'] ?? null) || ! Moto3DStructure::vec3($component['size'] ?? null) || abs((float) $component['position'][1] - $top) > 0.02) {
                continue;
            }

            $local = Moto3DCoordinates::rotateByHeading(self::sub(self::vec($component['position']), $centre), -$heading);

            if (abs($local[0]) > (float) $support['size'][0] / 2 + 1e-9 || abs($local[2]) > (float) $support['size'][2] / 2 + 1e-9) {
                continue;
            }

            $ends = array_map(static fn (array $corner): float => ($corner[0] - $centre[0]) * $along[0] + ($corner[2] - $centre[2]) * $along[2], self::corners(['centre' => self::vec($component['position']), 'half' => [(float) $component['size'][0] / 2, (float) $component['size'][2] / 2], 'heading' => (float) ($component['heading_deg'] ?? 0)]));
            $out[] = ['at' => (min($ends) + max($ends)) / 2, 'half' => (max($ends) - min($ends)) / 2];
        }

        foreach ((array) ($plan['initial_state']['parts'] ?? []) as $row) {
            if (! is_array($row) || ($row['parent'] ?? null) !== 'object:'.$support['id'] || ! Moto3DStructure::vec3($row['position'] ?? null)) {
                continue;
            }

            $world = self::add($centre, Moto3DCoordinates::rotateByHeading(self::vec($row['position']), $heading));
            $box = $s['parts'][(string) ($row['part_id'] ?? '')]['box'] ?? null;
            $out[] = ['at' => ($world[0] - $centre[0]) * $along[0] + ($world[2] - $centre[2]) * $along[2], 'half' => $box === null ? self::PART_GAP_M / 2 : max(self::PART_GAP_M / 2, max($box['size'][0], $box['size'][2]) / 2)];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $boxes  vehicleBoxes()
     * @param  list<array{at: list<float>, radius: float}>  $floor  the parts already put on the floor
     * @return ?list<float> the floor point nearest an anchor (rings PART_GAP_M apart, sixteen directions, up to FLOOR_RINGS rings) where a part of a half extent stands clear of the floor edge and the walls, the vehicle, the set objects, the obstacle zones (blocked()), the people where they start and the parts already on the floor; null when there is none
     */
    private static function floorSpot(array $s, array $plan, array $boxes, array $floor, array $anchor, float $own): ?array
    {
        $others = $floor;

        foreach ((array) ($plan['initial_state']['characters'] ?? []) as $person) {
            if (is_array($person) && Moto3DStructure::vec3($person['position'] ?? null)) {
                $others[] = ['at' => self::vec($person['position']), 'radius' => self::BODY_RADIUS_M];
            }
        }

        for ($ring = 1; $ring <= self::FLOOR_RINGS; $ring++) {
            for ($k = 0; $k < 16; $k++) {
                $direction = Moto3DCoordinates::azimuthToDirection($k * 22.5);
                $point = [$anchor[0] + $direction[0] * self::PART_GAP_M * $ring, 0.0, $anchor[2] + $direction[2] * self::PART_GAP_M * $ring];

                if (self::blocked($s, $boxes, $point, $own) !== null) {
                    continue;
                }

                foreach ($others as $other) {
                    if (hypot($point[0] - $other['at'][0], $point[2] - $other['at'][2]) < $other['radius'] + $own) {
                        continue 2;
                    }
                }

                return self::round6($point);
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $components  the components of the set by id
     * @return array<string, array{position: list<float>, heading: float}> by part id
     */
    private static function assemblyFrames(array $s, array $plan, array $components): array
    {
        $mounts = [];

        foreach ($s['rows'] as $row) {
            $objects = (array) ($row['binding']['objects'] ?? []);

            foreach (['', '_2'] as $suffix) {
                $part = $objects['part'.$suffix] ?? null;
                $mount = $objects['mount'.$suffix] ?? null;

                if (is_string($part) && is_string($mount) && str_starts_with($part, 'part:') && str_starts_with($mount, 'part:')) {
                    $mounts[substr($part, 5)] ??= substr($mount, 5);
                }
            }
        }

        $states = array_column(array_values(array_filter((array) ($plan['initial_state']['parts'] ?? []), 'is_array')), null, 'part_id');
        $out = [];

        foreach (array_keys($mounts) as $id) {
            $seen = [$id => true];
            $host = $mounts[$id];
            $pose = self::initialPose($states, $components, $host, []);

            while ($pose === null && isset($mounts[$host]) && ! isset($seen[$host])) {
                $seen[$host] = true;
                $host = $mounts[$host];
                $pose = self::initialPose($states, $components, $host, []);
            }

            if ($pose === null || ! isset($s['parts'][$host])) {
                continue;
            }

            $heading = $pose['heading'] - (float) ($s['parts'][$host]['part']['transform']['rotation_deg'][1] ?? 0);
            $out[(string) $id] = ['position' => self::sub($pose['position'], Moto3DCoordinates::rotateByHeading(self::vec($s['parts'][$host]['part']['transform']['position'] ?? [0, 0, 0]), $heading)), 'heading' => $heading];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $states  the initial states of the parts by part id
     * @param  array<string, array<string, mixed>>  $components  the components of the set by id
     * @param  array{position: list<float>, heading: float|int}  $vehicle  the placement of the vehicle
     * @param  array<string, bool>  $seen  the parts already walked through
     * @return ?array{position: list<float>, heading: float} where the first frame of the plan puts a part off the vehicle with a position (on an object, in the world, on a part so placed), turned about the vertical only; null when it does not place it so (on the vehicle it is in the frame of the vehicle)
     */
    private static function initialPose(array $states, array $components, string $partId, array $seen): ?array
    {
        $state = $states[$partId] ?? null;

        if (! is_array($state) || isset($seen[$partId]) || ! Moto3DStructure::vec3($state['position'] ?? null)) {
            return null;
        }

        $parent = (string) ($state['parent'] ?? 'vehicle');
        $component = str_starts_with($parent, 'object:') ? ($components[substr($parent, 7)] ?? null) : null;
        $frame = match (true) {
            $parent === 'world' => ['position' => [0.0, 0.0, 0.0], 'heading' => 0.0],
            is_array($component) => ['position' => self::vec($component['position']), 'heading' => (float) ($component['heading_deg'] ?? 0)],
            str_starts_with($parent, 'part:') => self::initialPose($states, $components, substr($parent, 5), $seen + [$partId => true]),
            default => null,
        };

        if ($frame === null) {
            return null;
        }

        return ['position' => self::add($frame['position'], Moto3DCoordinates::rotateByHeading(self::vec($state['position']), $frame['heading'])), 'heading' => $frame['heading'] + (float) ($state['rotation_deg'][1] ?? 0)];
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
     * @param  list<float>  $position  where the person stands
     * @param  list<float>  $point  the work it faces
     * @param  float  $height  the height of the person
     * @return bool whether its knees or toes would run into a set object low enough to meet them: the footprint moved KNEE_AHEAD_M toward the work touches one whose top is within KNEE_TOP_SHARE of the height
     */
    private static function kneesBlocked(array $s, array $position, array $point, float $height): bool
    {
        $toward = [$point[0] - $position[0], 0.0, $point[2] - $position[2]];

        if (hypot($toward[0], $toward[2]) < 1e-6) {
            return false;
        }

        $ahead = self::add($position, self::scale(self::unit($toward), self::KNEE_AHEAD_M));

        foreach ($s['zone']['components'] as $solid) {
            $box = self::solidBox($solid);

            if ($box['y'][1] <= self::KNEE_TOP_SHARE * $height && self::circleBox($ahead, self::BODY_RADIUS_M, $box)) {
                return true;
            }
        }

        return false;
    }

    /**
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
    private static function vehicleRoom(array $s, array $boxes, array $position): array
    {
        $support = self::componentUnder($s, $position);
        $blocked = [];

        foreach ($s['zone']['components'] as $solid) {
            if ($solid['ref'] === $support) {
                continue;
            }

            foreach ($boxes as $box) {
                if (self::boxesOverlap($box, self::solidBox($solid))) {
                    $blocked[] = (string) $solid['ref'];

                    break;
                }
            }
        }

        return [self::floorMargin($s, $boxes), array_values(array_unique($blocked))];
    }

    /**
     * @return bool whether a slower ride left a placement: when vehicles() found none and a ride of the shot is longer or wider than the floor (ride_room), the ride_through speeds the source leaves open (the planning allocation of the library, no number in the source) go down together by one share: first to the fastest at which the rides fit the floor on a heading (bisected to ROOM_SPEED_STEP_MPS), then on down by ROOM_SPEED_DESCENT while vehicles() finds no placement clear of the set through every ride, the edge between the last share without and the first with one bisected again; never below the catalogue minimum of the speed; those speeds go into the bindings with an assumption each; false, with the slowest tried kept in room_speed_tried, when none is open or even the slowest leaves no placement
     */
    private static function slowerForRoom(array &$s): bool
    {
        if (($s['ride_room'] ?? []) === []) {
            return false;
        }

        $open = [];

        foreach ($s['rows'] as $key => $row) {
            $id = (string) $row['binding']['binding_id'];
            $minimum = $row['behavior']['parameters']['properties']['speed_mps']['minimum'] ?? null;
            $library = $row['binding']['parameters']['speed_mps'] ?? null;

            if (($row['binding']['behavior_id'] ?? null) === 'ride_through' && in_array('speed_mps', $s['open'][$id] ?? [], true) && is_numeric($library) && is_numeric($minimum) && (float) $library > (float) $minimum) {
                $open[$key] = ['binding_id' => $id, 'library' => (float) $library, 'minimum' => (float) $minimum];
            }
        }

        if ($open === []) {
            return false;
        }

        $kept = ['rows' => $s['rows'], 'execution' => $s['execution'], 'notes' => $s['notes'], 'stats' => $s['stats']];
        $needed = $s['ride_room'];
        $dropped = $s['dropped_vehicles'];
        $least = max(array_map(static fn (array $ride): float => $ride['minimum'] / $ride['library'], $open));
        $step = self::ROOM_SPEED_STEP_MPS / max(array_column($open, 'library'));
        $low = $least;
        $high = 1.0;
        $trial = self::roomAt($s, $open, $low, $kept);

        while ($trial['fits'] && $high - $low > $step && ! self::spent($s)) {
            $middle = ($low + $high) / 2;
            $at = self::roomAt($s, $open, $middle, $kept);

            if ($at['fits']) {
                [$low, $trial] = [$middle, $at];
            } else {
                $high = $middle;
            }
        }

        $placed = $trial['placed'] ? $low : null;
        $above = $low;

        for ($share = $low; $placed === null && $share > $least + 1e-9 && ! self::spent($s);) {
            $above = $share;
            $share = max($least, $share * self::ROOM_SPEED_DESCENT);

            if (self::roomAt($s, $open, $share, $kept)['placed']) {
                $placed = $share;
            }
        }

        if ($placed === null) {
            $s['room_speed_tried'] = self::speedsAt($open, $least);
            $s['ride_room'] = $needed;
            $s['dropped_vehicles'] = $dropped;

            return false;
        }

        while ($above - $placed > $step && ! self::spent($s)) {
            $middle = ($placed + $above) / 2;

            if (self::roomAt($s, $open, $middle, $kept)['placed']) {
                $placed = $middle;
            } else {
                $above = $middle;
            }
        }

        $speeds = self::speedsAt($open, $placed);
        $s['rows'] = $kept['rows'];
        $s['execution'] = $kept['execution'];
        $s['notes'] = $kept['notes'];
        $s['dropped_vehicles'] = [];
        $shortest = $needed;
        usort($shortest, static fn (array $a, array $b): int => max($a['needed_m']) <=> max($b['needed_m']));

        foreach ($open as $key => $ride) {
            $id = $ride['binding_id'];
            $s['rows'][$key]['binding']['parameters']['speed_mps'] = $speeds[$id];
            $s['execution']['bindings'][$s['rows'][$key]['index']]['parameters']['speed_mps'] = $speeds[$id];
            $s['room_speeds'][$id] = ['library' => $ride['library'], 'value' => $speeds[$id]];
            $s['plan']['assumptions'][] = ['path' => 'execution.bindings.'.$id.'.parameters.speed_mps', 'value' => $speeds[$id],
                'basis' => 'Nguồn không ghi tốc độ của '.$id.': '.$ride['library'].' m/s là số của thư viện (planning allocation). Ở tốc độ đó quãng chạy cùng thân xe cần '.$shortest[0]['needed_m'][0].' × '.$shortest[0]['needed_m'][1].' m (hướng '.$shortest[0]['heading'].'°), sàn của địa điểm đã duyệt chỉ '.$shortest[0]['floor_m'][0].' × '.$shortest[0]['floor_m'][1].' m, nên bộ giải cho xe chạy '.$speeds[$id].' m/s — tốc độ lớn nhất (bước '.self::ROOM_SPEED_STEP_MPS.' m/s, không dưới mức thấp nhất '.$ride['minimum'].' m/s của thư viện) còn chỗ đặt xe trên sàn, không chạm vật của bối cảnh suốt quãng chạy. Thời lượng, mốc thời gian, camera và số của nguồn không đổi; xe vẫn chạy suốt shot.'];
        }

        return true;
    }

    /**
     * @param  array<int, array{binding_id: string, library: float, minimum: float}>  $open  the rides whose speed the source leaves open, by row
     * @param  array{rows: list<array<string, mixed>>, execution: array<string, mixed>, notes: list<array<string, mixed>>, stats: array<string, mixed>}  $kept  the state before the first trial, put back after each
     * @return array{fits: bool, placed: bool} with each open ride at speedsAt() of the share: whether the rides fit the floor on a heading rideCorridor() tried (fits), whether vehicles() places the vehicle clear of the set through them (placed); the candidates it tries count against the budget
     */
    private static function roomAt(array &$s, array $open, float $share, array $kept): array
    {
        $speeds = self::speedsAt($open, $share);

        foreach ($open as $key => $ride) {
            $s['rows'][$key]['binding']['parameters']['speed_mps'] = $speeds[$ride['binding_id']];
        }

        $s['dropped_vehicles'] = [];
        $placed = self::vehicles($s) !== [];
        $fits = ($s['ride_fit'] ?? []) !== [];
        $s['rows'] = $kept['rows'];
        $s['notes'] = $kept['notes'];
        $s['stats']['rejected'] = $kept['stats']['rejected'];

        return ['fits' => $fits, 'placed' => $placed];
    }

    /**
     * @param  array<int, array{binding_id: string, library: float, minimum: float}>  $open
     * @return array<string, float> the speed of each open ride at a share of its library speed, rounded down to ROOM_SPEED_STEP_MPS and never below its minimum, by binding
     */
    private static function speedsAt(array $open, float $share): array
    {
        $out = [];

        foreach ($open as $ride) {
            $out[$ride['binding_id']] = round(max($ride['minimum'], floor($ride['library'] * $share / self::ROOM_SPEED_STEP_MPS + 1e-9) * self::ROOM_SPEED_STEP_MPS), 4);
        }

        return $out;
    }

    /** @return string what the rides of the shot need of the floor on the headings rideCorridor() found them longer or wider than it, the speed of each ride and where that speed comes from */
    private static function rideRoomText(array $s): string
    {
        $rides = [];

        foreach ($s['rows'] as $row) {
            $id = (string) $row['binding']['binding_id'];

            if (($row['binding']['behavior_id'] ?? null) === 'ride_through') {
                $rides[] = $id.' '.($row['binding']['parameters']['speed_mps'] ?? '?').' m/s trong '.((int) $row['binding']['end_ms'] - (int) $row['binding']['start_ms'] + (int) ($row['binding']['parameters']['continue_ms'] ?? 0)).' ms ('.(in_array('speed_mps', $s['open'][$id] ?? [], true) ? 'tốc độ của thư viện, nguồn không ghi số' : 'tốc độ không do bộ giải chọn').')';
            }
        }

        $floor = $s['ride_room'][0]['floor_m'];

        return '; thiếu không gian cho quãng chạy '.implode(', ', $rides).': theo trục sàn quãng chạy cùng thân xe cần '.implode(', ', array_map(static fn (array $row): string => $row['needed_m'][0].' × '.$row['needed_m'][1].' m (hướng '.$row['heading'].'°)', $s['ride_room'])).', sàn của địa điểm đã duyệt chỉ '.$floor[0].' × '.$floor[1].' m — '.(($s['room_speed_tried'] ?? []) === [] ? 'nguồn không để ngỏ tốc độ nào nên bộ giải không giảm tốc độ' : 'bộ giải đã thử hạ tốc độ thư viện tới '.implode(', ', array_map(static fn (string $id, float $speed): string => "{$id} {$speed} m/s", array_keys($s['room_speed_tried']), $s['room_speed_tried'])).' (mức thấp nhất của thư viện) vẫn không còn chỗ đặt xe').', không nới sàn';
    }

    /** @return ?array<string, mixed> the zone of the location instance the shot opens in (its row of the timeline), null when the timeline names none this location has */
    private static function ownZone(array $s): ?array
    {
        $here = array_column($s['timeline'], null, 'id')[$s['plan']['shot_id'] ?? ''] ?? null;

        if (! is_array($here) || ! is_string($here['zone'] ?? null) || ($here['location'] ?? null) !== ($s['location']['id'] ?? null)) {
            return null;
        }

        foreach ($s['instance_zones'] as $kind) {
            foreach ((array) $kind as $zone) {
                if (is_array($zone) && ($zone['id'] ?? null) === $here['zone'] && isset($zone['center'][1], $zone['size'][1])) {
                    return $zone;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<float>  $headings  the headings the vehicle may start the shot on
     * @param  ?list<float>  $aim  where the middle of the rides should be: the centre of the zone the shot opens in, the centre of the floor when null
     * @return list<array{position: list<float>, heading: float}> for each heading whose rides fit the floor, the starts that keep the vehicle (every built part, Moto3DBehaviorCompiler::ridePath() on the speed each binding holds) on the floor through every ride of the shot: the one that centres the rides on the aim, then those around it every FLOOR_STEP_M along and across the floor, CORRIDOR_STARTS at most; a heading whose rides are longer or wider than the floor goes to $s['ride_room'] with what they need and is not tried; empty when the shot has no ride or no floor
     */
    private static function rideCorridor(array &$s, array $headings, ?array $aim): array
    {
        $floor = $s['zone']['floor'];
        $rides = array_values(array_filter($s['rows'], static fn (array $row): bool => ($row['binding']['behavior_id'] ?? null) === 'ride_through'));

        if ($floor === null || $rides === []) {
            return [];
        }

        usort($rides, static fn (array $a, array $b): int => (int) $a['binding']['start_ms'] <=> (int) $b['binding']['start_ms']);
        $y = (float) ($s['plan']['vehicle']['position'][1] ?? 0);
        $target = Moto3DCoordinates::rotateByHeading(self::sub($aim ?? $floor['origin'], $floor['origin']), -$floor['heading_deg']);
        $out = [];

        foreach ($headings as $heading) {
            $low = [INF, INF];
            $high = [-INF, -INF];
            $at = [0.0, $y, 0.0];
            $facing = (float) $heading;

            foreach ($rides as $row) {
                $path = Moto3DBehaviorCompiler::ridePath($row['binding'], $at, $facing);

                foreach ($path as $point) {
                    foreach (self::vehicleBoxes($s, $point['position'], (float) $point['heading_deg']) as $box) {
                        foreach (self::corners($box) as $corner) {
                            $local = Moto3DCoordinates::rotateByHeading([$corner[0], 0.0, $corner[2]], -$floor['heading_deg']);
                            $low = [min($low[0], $local[0]), min($low[1], $local[2])];
                            $high = [max($high[0], $local[0]), max($high[1], $local[2])];
                        }
                    }
                }

                if ($path !== []) {
                    $at = $path[count($path) - 1]['position'];
                    $facing = (float) $path[count($path) - 1]['heading_deg'];
                }
            }

            if (! is_finite($low[0])) {
                continue;
            }

            $range = [[-$floor['half'][0] - $low[0], $floor['half'][0] - $high[0]], [-$floor['half'][1] - $low[1], $floor['half'][1] - $high[1]]];

            if ($range[0][0] > $range[0][1] || $range[1][0] > $range[1][1]) {
                $s['ride_room'][] = ['heading' => (float) $heading, 'needed_m' => [round($high[0] - $low[0], 3), round($high[1] - $low[1], 3)], 'floor_m' => [round(2 * $floor['half'][0], 3), round(2 * $floor['half'][1], 3)]];

                continue;
            }

            $s['ride_fit'][] = (float) $heading;
            $centre = [max($range[0][0], min($range[0][1], $target[0] - ($low[0] + $high[0]) / 2)), max($range[1][0], min($range[1][1], $target[2] - ($low[1] + $high[1]) / 2))];
            $starts = [$centre];

            foreach ([0, 1] as $k) {
                for ($v = $range[$k][0]; $v <= $range[$k][1] + 1e-9; $v += self::FLOOR_STEP_M) {
                    for ($w = $range[1 - $k][0]; $w <= $range[1 - $k][1] + 1e-9; $w += self::FLOOR_STEP_M) {
                        $starts[] = $k === 0 ? [$v, $w] : [$w, $v];
                    }
                }
            }

            usort($starts, static fn (array $a, array $b): int => hypot($a[0] - $centre[0], $a[1] - $centre[1]) <=> hypot($b[0] - $centre[0], $b[1] - $centre[1]));
            $kept = [];

            foreach ($starts as $start) {
                $key = round($start[0], 3).'|'.round($start[1], 3);

                if (! isset($kept[$key]) && count($kept) < self::CORRIDOR_STARTS) {
                    $kept[$key] = true;
                    $out[] = ['position' => self::round6(self::add([$floor['origin'][0], $y, $floor['origin'][2]], Moto3DCoordinates::rotateByHeading([$start[0], 0.0, $start[1]], $floor['heading_deg']))), 'heading' => (float) $heading];
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<float>  $position  where the vehicle stands at the start of the shot
     * @param  float  $heading  its heading then
     * @return ?array{binding_id: string, t_ms: int, position: list<float>, heading_deg: float, floor_margin_m: float, blocked_by: list<string>} the first instant a ride of the shot (Moto3DBehaviorCompiler::ridePath(), on the speed the binding holds, each ride from where the one before it ends) takes the vehicle off the floor or into a solid of the set; null when every ride stays clear
     */
    private static function rideSweep(array $s, array $position, float $heading): ?array
    {
        $rides = array_values(array_filter($s['rows'], static fn (array $row): bool => ($row['binding']['behavior_id'] ?? null) === 'ride_through'));
        usort($rides, static fn (array $a, array $b): int => (int) $a['binding']['start_ms'] <=> (int) $b['binding']['start_ms']);
        $at = $position;
        $facing = $heading;

        foreach ($rides as $row) {
            $path = Moto3DBehaviorCompiler::ridePath($row['binding'], $at, $facing);

            foreach ($path as $point) {
                [$floor, $blocked] = self::vehicleRoom($s, self::vehicleBoxes($s, $point['position'], (float) $point['heading_deg']), $point['position']);

                if ($floor < 0 || $blocked !== []) {
                    return ['binding_id' => (string) $row['binding']['binding_id'], 't_ms' => $point['t_ms'], 'position' => self::round6($point['position']), 'heading_deg' => $point['heading_deg'], 'floor_margin_m' => round($floor, 3), 'blocked_by' => $blocked];
                }
            }

            if ($path !== []) {
                $at = $path[count($path) - 1]['position'];
                $facing = (float) $path[count($path) - 1]['heading_deg'];
            }
        }

        return null;
    }

    private static function nudge(array $s, array $position, float $heading): ?array
    {
        for ($step = 1; $step * self::NUDGE_STEP_M <= self::NUDGE_MAX_M + 1e-9; $step++) {
            $shift = round($step * self::NUDGE_STEP_M, 4);

            foreach ([[1.0, 0.0], [-1.0, 0.0], [0.0, 1.0], [0.0, -1.0]] as [$x, $z]) {
                $at = self::round6(self::add($position, Moto3DCoordinates::rotateByHeading([$x * $shift, 0.0, $z * $shift], $heading)));
                [$floor, $blocked] = self::vehicleRoom($s, self::vehicleBoxes($s, $at, $heading, true), $at);

                if ($floor >= 0 && $blocked === []) {
                    return ['position' => $at, 'shift_m' => $shift, 'floor_margin_m' => $floor];
                }
            }
        }

        return null;
    }

    private static function vehicleBoxes(array $s, array $position, float $heading, bool $whole = false): array
    {
        $out = [];

        if (($s['plan']['vehicle']['presentation'] ?? 'physical') !== 'physical') {
            return [];
        }

        foreach ($s['parts'] as $id => $row) {
            if ($row['box'] === null || ! $row['built']) {
                continue;
            }

            $state = $whole ? null : array_column((array) ($s['plan']['initial_state']['parts'] ?? []), null, 'part_id')[$id] ?? null;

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
        ['sin' => $sin, 'cos' => $cos] = Moto3DCoordinates::sinCosDeg($box['heading']);

        foreach ([[1, 1], [1, -1], [-1, -1], [-1, 1]] as [$a, $b]) {
            [$x, $z] = [(float) ($a * $box['half'][0]), (float) ($b * $box['half'][1])];
            $out[] = self::add($box['centre'], [$x * $cos + $z * $sin, 0.0, -$x * $sin + $z * $cos]);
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
        if (hypot($a['centre'][0] - $b['centre'][0], $a['centre'][2] - $b['centre'][2]) > hypot($a['half'][0], $a['half'][1]) + hypot($b['half'][0], $b['half'][1]) + 1e-6) {
            return false;
        }

        [$first, $second] = [self::corners($a), self::corners($b)];

        foreach ([$a, $b] as $box) {
            foreach ([[1.0, 0.0, 0.0], [0.0, 0.0, 1.0]] as $axis) {
                $n = Moto3DCoordinates::rotateByHeading($axis, $box['heading']);
                $project = static function (array $corners) use ($n): array {
                    $values = array_map(static fn (array $c): float => $c[0] * $n[0] + $c[2] * $n[2], $corners);

                    return [min($values), max($values)];
                };
                [$a0, $a1] = $project($first);
                [$b0, $b1] = $project($second);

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
