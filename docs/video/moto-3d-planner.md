# Moto 3D — code planner (`moto-3d-shot-planner-v2`)

The code planner makes the plan (`Moto3DShotPlan@1.0.0`) and the execution (`moto-3d-execution-v1`) of one approved shot
from its approved sources, with no AI call, and reuses everything the AI path uses after the answer: the drafts
(`Moto3DShotDraft`, `Moto3DExecutionDraft`), the behavior compiler, every check, the revision storage, approval and the
renderer. Code mode is the default for new runs; when it is blocked it never falls back to AI.

Classes and files
- `App\Video\Moto3D\Moto3DShotPlanner` — `plan()`, `recognise()`, `planningKey()`, `finalState()`, `CODES`.
- `App\Video\Moto3D\Moto3DPlanningRules` + `resources/ai/moto/3d/Moto3DPlanningRules-1.0.0.json`
  (format `moto-3d-planning-rules-v1`; `document()`, `sha256()`, `pin()`, `problems()`): reads the step `action`.
- `App\Video\Moto3D\Moto3DFirstFrameState` + `resources/ai/moto/3d/Moto3DFirstFrameRules-1.0.0.json`
  (format `moto-3d-first-frame-rules-v1`; `extract()`, `sha256()`, `pin()`, `problems()`): reads the held state at
  0 ms in the shot's `first_frame` (§2a). These two are the only places the planner reads prose.
- Layout solver `App\Video\Moto3D\Moto3DShotLayoutSolver` (P2), injected: `new Moto3DShotPlanner(?callable $solver, ?string $solverVersion)`.

The runtime feedback also retries already measured, source-permitted camera poses when a required result falls outside
the frame. These retain the source camera numbers and use the existing compile/runtime budgets; failure stays blocked.
Solver v3 applies occlusion feedback to the latest actor binding at the failing time, tries a stance behind the work,
then a permitted camera candidate. It keeps the same budgets and every contact, framing and obstruction check. Its
version changes the planning key; a stored plan is not silently repinned or approved after this change.

## 1. plan()

```
plan(array $source, array $model, array $context): {
  status: full | layout_only | blocked, plan: ?array, execution: ?array,
  bindings: [{binding_id, behavior_id, basis, status: performed | not_performed | blocked, problems}],
  problems: [problem], planning_key: "sha256:<hex>", unperformed: [binding_id],
  build: {planner, solver, rules_sha256, tried}
}
```
- `$source` = one row of `Video3DSourceService::forExecutions()`; `$model` = its `model` (`{id, sha256, manifest}`).
- `$context` = `{project_id, continuity_in, budget, catalogs, runtime_check}`; `project_id` falls back to `model.manifest.project_id`.
- Steps: sources ready → plan draft + execution draft → recognise every (step, actor) → solver → compile →
  `finalState()` → gate (fixed values of the execution draft, compile problems, plan check against its draft,
  plan gate, data / executable / camera layers — the same layers as the stored path) → classify.
- `full`: every check passes. The documents are typed and round-tripped as the database gives them back; the
  execution pins `plan_id` / `plan_sha256` as null (the save path pins them).
- `layout_only`: every error left belongs to a binding proven outside the current animation policy
  (`planner.policy_limit`) or contradictory source geometry/timing (`planner.source_conflict`), with no camera,
  plan or data problem. A library duration minimum is always a policy limit, with its version and numbers;
  it is never evidence that the source is wrong. A source conflict needs source-fixed geometry/times and engine limits.
  A compiler duration problem nobody proved (e.g. a walk the solver left too long) stays blocked (our capability).
  The unperformed bindings keep their behavior; the pair is the compiled pair. Never a completed shot.
- `blocked`: anything else; `plan` and `execution` are null.

The shared public `gate(seen, plan, execution, manifest)` also accepts drafts with bindings supplied by a theme
adapter. The interior adapter uses this same compile/check path rather than maintaining a second gate.
The v2 layout solver aims a single vehicle pan at the compiled opening vehicle position and follows its position
keys; it keeps the approved opening camera numbers. Runtime occlusion feedback can try another open stance within
the same search budgets. It cannot move a fixed start, change the camera or waive a check. Walks and transfers to
set objects can route around obstacles; transfers into the vehicle retain the existing straight-path sweep and
may remain unsupported when a detour is needed. No route found is a capability/search limit, not a source proof.

## 2. Recognition (rules policy "a")

For each binding of the execution draft:
1. **Clause** — `Moto3DPlanningRules::clause($action, $actor)`: the action text split at `;`, `while` and sentence
   ends; the actor keeps the segments that name it and the ones after them that name nobody; the vehicle (a step with
   no person) reads the whole text.
2. **Situation** (structured): the work items of the scene whose `events` are the step's events (operation, part kinds
   of the part and its `with`, statuses from the shot's `work_items`), the kinds of the set objects, the vehicle motion
   at start and end, the supports (`support_refs` that name a `support_kind` of the set: `transfer` / `removed`),
   whether the actor holds the vehicle (`support_refs`) or rides it, the joint roles whose configuration changes
   between `configurations.start` and `.end`.
3. **Rules** — each rule: structured `when` (`actor`, `work: fits` = the library fits of the behavior, `set_kinds`,
   `vehicle_motion`, `support_change`, `support_by_actor`, `configuration_change`, `rider`) and text (`anchor` verb
   pattern, `all`, `none`), `covers` (the behaviors a composite plays), pass and fail examples. `cases` hold whole
   readings with a situation (behavior, ambiguous, unsupported).
4. **Decision** — rules covered by a matching composite drop out; one behavior left → it; two behaviors on overlapping
   anchor words → `planner.ambiguous_binding`; on separate words with no composite → `planner.unsupported_action`
   (several actions); none → `planner.unsupported_action`.
No rule names a project, a shot, an event, a character or a part (test `Moto3DPlanningRulesTest`).

## 2a. Prose exception: the step `action` and the held state of the `first_frame`

The planner reads prose in two places only, both versioned rule files with pass/fail examples and whole-reading
cases: the step `action` (§2) and who holds what at 0 ms in the shot's `first_frame` (owner's decision 3, 30/11).
`Moto3DFirstFrameState::extract($shot, $context)` →
`{held: [{actor, object, hand, evidence: {pointer, span, form}}], undetermined: [{span, reason, actor, objects, pointer, form}], problems, rules_sha256}`.
- It reads only the controlled forms of the rules: held (`<CH> holds/carries/grips <objects> [in the left/right hand]`,
  `<CH> … with/has/, <objects> in hand`, `<object> in <CH>'s [left/right] hand`), not held (`<objects> lie/sits/is
  pinned …`), undetermined (several people hold one object, `<object> at <CH>'s hands`, `<CH>'s <object>`,
  `<CH> … with <objects>`, `<CH> …, <prop> on/at …`). A negation or a future in the person's clause reads nothing.
- Objects are only the ids `$context` gives (`parts`, `props` → `tool:<id>`, `set_objects` → `object:<id>`; people
  default to the shot's), matched by labels as tokens (the last word of the phrase must be a label word, not a body
  word); equal labels on several ids → `ambiguous_object`, unless the word is plural (all of them, e.g. "gloves").
  No new person, object or action; no event changed; no completed action inferred.
- A hand side only when the form states it; otherwise `hand: null` and the solver chooses and records it.
- Cross-check: a part held but listed in `absent_parts`, gear held that `continuity_start.protection` has on a person,
  an object the same text places, two holders, two stated hands → `planner.first_frame_conflict` (error); a held
  part no structured source (`held_parts` location `off_motorcycle`, `continuity_start.detached_parts`) puts off the
  vehicle → undetermined `on_vehicle`; another holder, another stated hand or a placement at the end of the linked shot
  before (`continuity_in`) → `planner.continuity_conflict` (error). A conflicting row leaves `held`.
- Evidence: `<shot pointer>/first_frame` and the quoted span as written. No form names an id
  (test `Moto3DFirstFrameStateTest`). Razor (30/11): held SC05_SH02 CH04 → P13, SC07_SH01 CH05 → helmet + both gloves;
  undetermined SC01_SH01 pencil (position), SC02_SH02 folder (at the hands), SC03_SH01 sheet, SC03_SH02 tube,
  SC04_SH01 hex key, SC05_SH01 cloth, SC06_SH01 torque wrench (with; prop and set object tie), SC05_SH03 driver
  (possessive); nothing in the other 7.

## 3. Roles and parameters (`behaviors` block of the rules)

Roles, tried in order per role (props first; a role waits for the role it depends on):
`prop` (props of the role named in the clause; a prop needing no word; `tool:<prop_id>`, one per prop per shot, the
same id in every shot), `set_object` (location objects of the kinds; preferences `destination` → the object the actor
walked to, `named` → most clause tokens in its name, `shot` → used by an earlier binding, `presentation`, `props` →
shares a token with a prop of the binding, `condition` → "in use"), `work_part`, `work_connection` (the connection the
work attaches the part with, else its only connection; `point:Jnn` or `point:Jnn_Pnn`), `camera_part_connection`,
`joint_child_part`, `frame_point`, `support` (`start_not_end`, `end_not_start_or_end`), `rider_point` (seat, grip,
foot_rest; left = +X), `gear` / `worn` (protection items of the actor), `earlier_resource`, `earlier_support`,
`earlier_destination`, `part_kind`, `joint_part`, `part_connection`, `light`, `vehicle_if`, `vehicle`,
`vehicle_named`, `character_named`. A required role with no source → `planner.role_missing`; two equal candidates →
`planner.ambiguous_binding`. Object names and conditions are compared as labels (equal tokens), never read for meaning.

Parameters the planner decides: from the clause (`choices`), `screen_yaw` / `screen_centres` (carried from an earlier
gesture on the same screen), `continues` (carry_place `attach: rest` when the event runs on into the next shot),
`engine_end`, `lights_end`, `seated`, `portion` + `speed` (allocation speeds), `joint_id`, `joint_limit` (max of the
joint), `steer_angle` (share × joint max × side; no side → ambiguous), `joint_axis` (a wheel joint: lateral axis).
Everything in `open` is the solver's (stances, paths, touch points, `to`, `stop_at`, normals, hands, sides …).
Seeds (`"seed": true`): the planner's first guess at an open parameter, written in the document and listed in the
row's `seeds`; the solver may replace them. From the target alone, with the templates of `allocation.geometry`:
`draw_path` (a stroke across the top of the surface object toward its front edge; a signature on a sheet prop),
`wipe_path` / `wipe_normal` (a ring on the outer face of the thinnest side when the clause says around/ring, else a
strip on the top from the design point the clause names to the other design point of the part), `seam_path` (an arc
across the top of the part), `held_hand` (the hand the held instrument starts in).

Resource parents are hints for the solver: a held instrument → the actor's first free hand (`r`, then `l`), a machine
prop / tube / sheet / panel → the object of its role, a connector → the part of its socket, a nut → the vehicle, held
gear → the hand of the allocation, a worn helmet of a rider seated at the start → the vehicle, worn gloves → the hands;
else `world`.

Phase: the behavior id, with `_<n>` (order among every (step, actor) of the first event across the approved timeline)
when the event has more than one.

## 4. Solver contract (P2)

`solve($planDraft, $executionDraft, $bindings, $model, $context)`: `$planDraft` = `Moto3DShotDraft::build()` output;
`$executionDraft` = `Moto3DExecutionDraft::build()` output with its document filled by the planner; `$bindings` rows
`{binding_id, behavior_id, basis, status, problems, open, objects, parameters, seeds}`; `$context` =
`{project_id, continuity_in, budget, catalogs, runtime_check, source, unplaced_objects, seated_at_start}` (budget keys
`max_candidates`, `max_compiles`, `runtime_checks`, `keep`: the rules' defaults under the caller's). Returns
`{fill: {plan, execution}, tried, problems}`. Solver problems: only `planner.source_conflict` with a binding of the shot
lets the planner go on (to layout-only); any other error blocks. A solver that changes a behavior, an object or a
planner parameter, drops a binding, changes a fixed value or answers without both documents → `planner.solver_limit`;
a solver that throws → `planner.engine_error`.

## 5. Codes

| Code | Class |
|---|---|
| `planner.sources_not_ready` | sources (not ready to plan) |
| `planner.unsupported_action`, `planner.ambiguous_binding`, `planner.role_missing`, `planner.solver_missing`, `planner.solver_limit`, `planner.engine_error` | our capability |
| `planner.source_conflict` | proven source conflict (pointer + numbers, after the solver tried) |
| `execution.*`, `camera.*`, plan check codes | engine codes (our capability unless promoted to `planner.source_conflict`) |

## 6. Planning key

`sha256` of CanonicalJson `{version, source_fingerprint, continuity_in (its hash), model_sha256, catalogs {behaviors,
props, tolerances, environment}, rules, solver, compiler, checker}` — nothing else (budget, project id and catalogs
handed to the solver are not in it).

## 7. Razor (30/11, stub solver = hand-made fixture placements)

Recognition 36/36 behaviors and 36/36 role objects equal to `tests/Fixtures/moto3d-razor/bindings.json` (prop
resources compared by prop id). With the test stub (proves SC03_SH02 / SC04_SH01 travel conflicts as the hand-made
layout did): full SC01_SH01, SC01_SH02, SC02_SH01, SC02_SH02, SC03_SH01, SC05_SH02, SC08_SH01, SC09_SH01 (+ SC05_SH03
and SC09_SH02 with the camera code in the tree on 30/11); layout_only SC03_SH02 (STEP02.CH03), SC04_SH01 (STEP02.CH03,
STEP03.CH02), SC05_SH01 (STEP02.CH04, proven by the planner: 500 < 550 ms), SC07_SH01 (STEP01.CH05, 1000 < 1350 ms);
blocked SC06_SH01 (camera). The seeds alone (no hand-made path) give the same status on SC01_SH01, SC02_SH01, SC05_SH01.


## Reference rendering policy (30 November 2026)

New code builds pin `reference_readable`. Legacy input without a policy remains strict; `reference_relaxed` preserves the original camera-number checks. The readable mode plays every binding inside its approved step, keeping event IDs, people and timing. It ranks cameras at the time of each operation, using actual probed wrist positions rather than floor-level stance points.

For a pan spanning an existing walk to another workstation, readable mode may add an explicit camera position track along a collision-checked route. It records `camera.reference_path_adjusted` and the actual keys in assumptions. The first camera numbers remain checked; only an explicit azimuth adjustment becomes a warning in readable mode. When the original opening angle hides work, this mode may search bounded alternative azimuths; any difference is retained as `camera.azimuth` / `camera.source_changed` with source and actual values. No source ShotSpec is updated. Height, distance, lens, segment times, events, actors and pins still block when changed. Preview, stored execution checks and export read the same pinned policy.

Seated work uses source-backed support constraints throughout the shot. After dismounting on the source side, an open walking direction may be chosen within that side to leave the full frame; absent the optional `walk_azimuth_deg`, old perpendicular exits remain unchanged. Route clearance includes the body and carried load. Time compression, contact and visibility limitations remain visible warnings, and references are never automatically approved.

The free local dependencies are Three.js AnimationMixer/SkeletonUtils with the existing rig and IK, three-mesh-bvh 0.7.8 and Recast Navigation 0.44.0. These provide algorithms, not a paid AI video service or a complete stock animation library. No migration or seed is needed for these engine changes. Existing plans pinned to an older library or policy hash need regeneration through the existing code-planning action.


A shot that explicitly describes a model rider with feet flat uses `screen.shows = vehicle_fit_model` on its bound review screen. The screen renders a technical seated figure on the selected model seat/grip anchors, with ankle locks on its virtual ground and a fixed viewing angle. Its 1.75 m height is recorded as a production choice. The figure is part of the on-screen model, never an additional physical character. Generic models, drawings and physical motorcycle shots do not acquire this figure. Capture renderer 1.4.1 supports this display; the environment catalogue and current demo fixtures pin its updated hash.

### Camera review: layout solver v7

Readable references now prefer an accessible camera path before a view obtained outside the set. Within accessible candidates, the solver ranks the visibility of work, required faces and separation of people. A larger clearance margin no longer wins merely because it gives a barely perceptible push or slide. Tracking targets incompatible with the approved camera height are not offered when compatible targets exist.

The existing camera block may contain explicit endpoint measurements in `end_pose` or a path segment description. The bounded reader accepts camera distances such as “2 m from the board” and heights such as “rise to 3.5 m”; a crane can combine rise and pullback. Structured `move_value` takes precedence. Conflicting measurements are not guessed. In readable mode an explicit endpoint is not silently replaced by a shorter default to pass a camera zone; the limitation is reported. This reads camera instructions only, never actor action text. It is not a general natural-language cinematography compiler; unrecognised instructions still use measured production defaults.

Consecutive camera segments start at the preceding evaluated endpoint. Single rig moves in readable mode use the existing smooth easing; camera aim can anticipate table work and keep the work visible across successive operations. All resulting paths still go through the normal geometry/runtime checks. Frame-zero source numbers, lens and action/event/actor timelines remain pinned. If the fixed source camera has no accessible candidate, its limitations remain warnings rather than a claim that a real camera could stand there.

These changes require rebuilding affected 3D plans to pin solver v7, without a schema migration, seeder or change to the approved ShotSpec. A technical pass remains distinct from a cinematographic review. Coarse geometry, character performance, lighting and compressed action timing can still limit the reference quality.
