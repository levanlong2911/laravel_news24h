# Moto 3D — execution document, check layers and tolerances

The execution is the part of a 3D shot that `Moto3DShotPlan@1.0.0` cannot express: which behavior each actor plays in
each approved step, the props, interaction points, deformations, surface marks, grips, moving parts of props and set
components, constraints and the results that must be seen. It stands beside the model and the plan in what the runtime
is handed: `{ model, plan, execution }`. The two released contracts (`Moto3DModel@1.0.0`, `Moto3DShotPlan@1.0.0`) are
unchanged. The source of truth is the schema; this note restates it and is held to it by the tests listed at the end.

| What | File |
|---|---|
| Schema | `resources/ai/moto/3d/Moto3DExecution-1.0.0.schema.json` — `$id` `https://superyacht.local/schemas/Moto3DExecution`, format `moto-3d-execution-v1`, contract `moto/Moto3DExecution@1.0.0` |
| Tolerances | `resources/ai/moto/3d/Moto3DTolerances-1.0.0.json` (`moto-3d-tolerances-v1`), PHP `App\Video\Moto3D\Moto3DTolerances` |
| PHP check | `App\Video\Moto3D\Moto3DExecutionCheck` (`VERSION` `moto-3d-execution-check-v1`) |
| JS check | `public/assets/js/moto3d/execution-contract.js` (`validateExecution`, `checkExecution`, `executionProblem`, `tolerance`, `toleranceViolations`) |
| Behaviors | `resources/ai/moto/3d/Moto3DBehaviorCatalog-1.0.0.json` — how each behavior compiles: [moto-3d-behaviors.md](moto-3d-behaviors.md) (B2) |
| Props | `resources/ai/moto/3d/Moto3DPropCatalog-1.0.0.json` (D) |
| Examples | `tests/Fixtures/moto3d-execution/` |

## Units, frames, references

- Metres, degrees, integer milliseconds from 0 to `output.duration_ms` of the plan; vectors `[x, y, z]`; world space as
  in the plan (+Y up, heading 0 = +Z, 90 = +X). Euler `rotation_deg` is `[x, y, z]`, intrinsic XYZ.
- Frame `n` of an export is at `n × 1000 / fps` ms; a shot of `d` ms has `floor(d × fps / 1000)` frames, so the last
  frame of a 3000 ms shot at 24 fps is 2958.333 ms and the instant 3000 ms is never a frame.
- `REF` = `vehicle | part:Pnn | object:XXnn | tool:<id> | character:CHnn | point:<id>`.
  `EFFECTOR` = `CHnn.(hand_l|hand_r|foot_l|foot_r|head)`.
  `FRAME` = `world | vehicle | part:Pnn | object:XXnn | tool:<id> | hand:CHnn.(hand_l|hand_r)` (a set component's
  frame is the centre of its footprint turned by its heading; a hand's frame is its palm).
  The parent of a prop at 0 ms uses the plan's parent grammar: `vehicle | world | part:Pnn | hand:CHnn.(l|r) | object:XXnn`.
- A prop is `tool:<id>` everywhere, with the ids of the plan's attachments and actions; its geometry comes from
  `resources[].prop_id`. No code, expression or file path is ever a value (`control_params` accept only numbers,
  booleans, null, `[x, y, z]` and id-like strings).

## The document

All keys are required, `additionalProperties: false` everywhere; `null` only where a field says so. There are no implicit
defaults inside the document: a value the source does not give is written and named in `assumptions`.

| Key | Content |
|---|---|
| `format` / `schema_version` | `moto-3d-execution-v1` / `1.0.0` |
| `project_id` / `shot_id` | the plan's (uuid, `^SC\d+_SH\d+$`) |
| `pins` | `plan_id` (uuid, null only before apply), `plan_sha256` (`sha256:<64hex>`, null only before apply — the column `plan_sha256` holds bare hex: strip the prefix before comparing), `model_id`, `model_sha256`, `source_fingerprint`, `behaviors` / `props` / `tolerances` `{version, sha256}`, `compiler` (`moto-3d-behavior-compiler-vN`), `checker` (`moto-3d-execution-check-vN`) |
| `bindings[]` | one per (step, actor) of the approved action timeline, see below |
| `resources[]` | `{id: tool:<id>, prop_id, parent_at_start, position, rotation_deg, scale, evidence[≥1], assumption: text|null}` — `scale` is 1 unless the prop entry has `scale: {min, max}` |
| `interaction_points[]` | `{id: point:<id>, frame, position, normal: vec3|null, kind: grip|mount|support|pivot|contact|socket|tool_tip|surface|seat|foot_rest, evidence[≥1]}`; a design joint keeps its id (`point:J04`) |
| `deformations[]` | `{id, binding_id, target: tool:<id>|part:Pnn, kind, params, keys: [{t_ms, progress 0..1}] (rising, ≥1), writes: "deformation:<target>"}`; `tube_bend` params `{bend_start_m, radius_m, angle_deg, plane_normal}` (target frame, tube along local +X from its start); `sheet_curve` params `{axis: x|z, radius_m, direction: 1|-1}`. Progress 0 = rest, 1 = final, linear between keys, held outside; geometry always rebuilt from rest. Variants never stand for progress. |
| `surface_events[]` | `{id, binding_id, target: part|tool|object, kind: stroke|signature|stitch|groove|torque_mark|wipe_sheen|measure_mark|screen_model, path: [vec3] (≥2, may be [] for screen_model; target frame), width_m, depth_m|null, color #RRGGBB, start_ms, end_ms, reveal: along_path|fade|at_end, drawn_by: EFFECTOR|tool:<id>|null, params}`; params: `screen_model {yaw_from_deg, yaw_to_deg, show_centres, measure: {from, to}|null}`, `stitch {spacing_m}`, `groove {rings}`, every other kind `{}`. `p(t) = clamp((t − start)/(end − start))`; for `along_path` the head is the path point at arc length `p·L` and, with `drawn_by`, stays on that tip within `tool_tip`. |
| `hand_actions[]` | `{id, binding_id, actor: CHnn, hand: hand_l|hand_r, grip, start_ms, end_ms, blend_ms, holds: REF|null}`; grips `open relaxed point pinch pen power cylinder flat push key button hook glove_pull`; writes `hand:CHnn.<hand>.grip` |
| `mechanisms[]` | `{id, binding_id, target: object:XXnn|tool:<id>, property: joint:<name>|position|heading_deg, interpolation: step|linear|smooth, keys: [{t_ms, value}] (number, `[x,y,z]` for position), writes: "<target>.<property>"}`; joint names from the prop catalogue |
| `constraints[]` | `{id, binding_id, kind: contact|support|foot_lock|two_hand_hold|wear|handover|joint_limit|keep_clear, start_ms, end_ms, subject: EFFECTOR|REF, target: REF|null, tolerance: <tolerance key>, params}`; `wear` params `{slot: head|hand_l|hand_r, item: tool:<id>}` and writes `wear:CHnn.<slot>` |
| `expected_results[]` | `{id, binding_id, event_ids, kind: part_at|part_attached|deformation_reached|surface_visible|engine_state|light_state|joint_value|actor_pose|object_state|held_by|worn, subject: REF|EFFECTOR, value, visible_from_ms, visible_until_ms|null, min_frames, check: state|state+render, evidence[≥1]}` |
| `assumptions[]` | `{path: JSON pointer, basis}` |

**Binding** `{binding_id: "<step_id>.<actor>", step_id, actor: CHnn|vehicle, event_ids (the step's, in order),
behavior_id, behavior_version, start_ms, end_ms (the step's), phase, objects: {role: REF}, parameters, segments:
[{stage: approach|grasp|operate|finish|release|hold|travel, start_ms, end_ms}], writes: [property key], evidence[≥1]
{source: shot|scene|work_item|design|location|environment, pointer, value: string|number|boolean|null},
continues: {shot_id, binding_id, progress_from}|null}`. A step no person does has one `vehicle` binding. `phase` names
the part of its event the binding plays and is unique per event (`place_seat`, `fasten_seat`). `segments` and `writes`
are written by the behavior compiler (B2).

**Property keys** (`writes`): `effector:CHnn.<eff>.position`, `effector:CHnn.head.look_at`,
`character:CHnn.(position|heading_deg|visible)`, `part:Pnn.(position|rotation_deg|visible|variant|light|parent)`,
`tool:<id>.(parent|position|heading_deg|joint:<name>)`, `object:XXnn.(position|heading_deg|joint:<name>)`,
`joint:Pnn.<joint>.value`, `vehicle.(position|heading_deg|engine)`, `camera.(position|look_at|focal_mm|focus_m|aperture)`,
`hand:CHnn.<hand>.grip`, `deformation:<target>`, `surface:<target>`, `wear:CHnn.<slot>`.

**Hash.** `sha256:` + sha256 of `CanonicalJson` of the typed document (`Moto3DStructure::execution()`), taken after
`pins.plan_id`, `pins.plan_sha256` and the model pins are set; the column `execution_sha256` holds bare hex; the
document never holds its own hash. `Moto3DStructure::typed()` with this schema keeps `{}` (objects, parameters, params)
apart from `[]`.

## Check layers

`Moto3DExecutionCheck::check($execution, $plan, $model, $context)` and `checkExecution(model, plan, execution, options)`
return `{layers: {data: {ok, problems}, executable: {ok, problems}}, problems}`; `ok` is false only for a problem of
severity `error`. While the schema refuses the document, `executable` is `{ok: false, problems: [], skipped: true}`.
`validateExecution(...)` (JS) returns the data problems only.

**Context / options.** `approved_steps [{step_id, start_ms, end_ms, event_ids, actor_ids}]`, `fps`, `duration_ms`,
`last_frame_ms`, `model_parts`, `plan_tools`, `environment_objects`; optional `characters`, `draft` (pins of the plan may
be null), `plan_id`, `plan_sha256`, `source_fingerprint`, `compiler` (JS), and the libraries `behaviors`, `props`,
`tolerances` (documents) with `<name>_sha256`, `<name>_version`. A key left out is read from the plan (steps from its
actions, people from `initial_state`, components, tools from actions and attachments) and the model (present parts).
PHP alone also takes the plan hash from `Moto3DShotDraft::hash($plan)` and the released libraries from their classes
(`Moto3DBehaviorCatalog`, `Moto3DPropCatalog`, `Moto3DTolerances`); JS skips a pin it is not handed.

**data** — schema (`execution.schema`); pins against the plan, the libraries, the compiler and the checker
(`execution.pin_mismatch`, `execution.source_changed`); ids written once and one phase per event part
(`execution.id_duplicate`); one binding per approved (step, actor) with the step's id, times and events
(`execution.binding_missing`, `execution.binding_extra`, `execution.step_mismatch`); references
(`execution.ref_missing`: parts present in the model, people of the shot, set components, resources for every
`tool:` the execution or the plan uses, points, bindings, tolerance keys); times (`execution.time_order`: spans in
order inside their binding and the shot, keys rising, `blend_ms` within the span; `execution.segment_order`: segments
contiguous inside the binding); derived writes (`execution.writes_mismatch`: `deformation:<target>`,
`<target>.<property>`, every item key listed in its binding's `writes`).

**executable** — behavior of the catalogue at the binding's version and actor kind (`execution.unsupported_behavior`);
parameters by the behavior's parameter schema and objects by its roles (kinds, `required`, `prop_ids`)
(`execution.parameter_invalid`); step duration within `duration_ms`, every stage of the behavior present once in its
order, each share within `share_min..share_max` (`execution.duration_conflict`, `execution.segment_order`); every
binding write declared by a behavior template (`execution.writes_mismatch`); every result template the behavior
promises present (`execution.result_missing`); `min_frames` not below `result.min_frames` or the template
(`execution.parameter_invalid`) and at least `min_frames` exported frames inside the step from `visible_from_ms`
(`execution.duration_conflict`); no key written by two bindings over overlapping time unless both behaviors declare
the same `blend` mode for it (`execution.write_conflict`); props of the prop catalogue with an allowed scale
(`execution.resource_unfounded`; a resource nothing uses is a warning); a mechanism on `joint:<name>` only for a joint
of the catalogue entry of its prop (`tool:` target, entry of the resource's `prop_id`, e.g. `bending_die.die_angle`) or
of its set component (`object:` target, entry `components[<type>]`) (`execution.ref_missing` at `/mechanisms/k/property`).

Frames of a result: `n` with `visible_from_ms ≤ n·1000/fps < step end`, `≤ visible_until_ms` when set, `≤ last frame`.
A shortfall is a source conflict to fix in the ShotSpec — never a speed-up or a dropped stage.

**Templates of the catalogue** (writes, blend keys, result subjects): `{actor}`; `{objects.<role>}` the REF of the role;
`{objects.<role>#id}` the REF without its kind; `{parameters.<name>}` the parameter, or the `default` of its schema;
`{parameters.<list>[]}` one key per item. A template naming a role or parameter the binding does not give expands to
nothing. A result template applies when its `when` (`{parameter: [values]}`) holds. **Parameter schemas** use the
subset `type, properties, required, enum, minimum, maximum, items, minItems, maxItems, additionalProperties: false`,
with `default, description, title, unit, $comment` as annotations; any other keyword is a violation; defaults are not
applied to the document.

**Plan tracks vs bindings.** The check compares bindings with bindings. Whether a plan track drives a key a binding
also writes is known only to the compiler, which marks what it generated: `Moto3DBehaviorCompiler` reports that
conflict (`execution.write_conflict`).

Runtime and render layers use the same problem format: `execution.contact_lost`, `execution.result_not_visible`,
`execution.continuity_mismatch` (C2 `executionProblemsAt`), `camera.*` (E), `execution.runtime_unsupported` (F).

## Problem format

`{code, severity: error|warning, shot_id, step_id, actor, event_ids, binding_id, t_ms, frame, path, expected, actual,
message}` in this order, `message` in Vietnamese — `Moto3DExecutionCheck::problem(array)` and `executionProblem(fields)`.
`Moto3DExecutionCheck::CODES` / `CODES` of execution-contract.js list every code:

| Code | Raised by | Meaning |
|---|---|---|
| `execution.schema` | data | the released schema refuses the value at `path` |
| `execution.pin_mismatch` | data | project, shot, model, plan, library, compiler or checker pin differs |
| `execution.source_changed` | data (F at apply/approve) | the approved source fingerprint changed |
| `execution.binding_missing` / `execution.binding_extra` | data | an approved (step, actor) without binding / a binding for no approved pair or written twice |
| `execution.step_mismatch` | data | a binding's id, times or events, an item's actor or events, other than its step's / binding's |
| `execution.id_duplicate` | data | an id twice in its list, one phase twice for one event |
| `execution.ref_missing` | data, executable | a reference naming nothing (part, person, component, resource, point, binding, tolerance key, prop/component joint) |
| `execution.time_order` | data | a span reversed or outside its binding or the shot, keys not rising, blend longer than its span |
| `execution.segment_order` | data, executable | segments not contiguous inside the binding; a stage the behavior lacks, out of order or missing |
| `execution.writes_mismatch` | data, executable | a derived `writes` other than its target, an item key its binding does not write, a binding write no behavior template declares |
| `execution.unsupported_behavior` | executable | no catalogue, no behavior of that id / version / actor kind |
| `execution.parameter_invalid` | executable | parameters, roles or `min_frames` the behavior and tolerances do not take |
| `execution.duration_conflict` | executable | step outside the behavior's duration, stage share outside its range, a result seen in fewer than `min_frames` frames |
| `execution.result_missing` | executable | a result the behavior promises is not in `expected_results` |
| `execution.write_conflict` | executable (B2 compiler for plan tracks) | one key driven by two writers without a declared blend |
| `execution.resource_unfounded` | executable | prop not in the prop catalogue, scale not allowed; unused resource (warning) |
| `execution.contact_lost`, `execution.result_not_visible`, `execution.continuity_mismatch` | runtime (C2 `executionProblemsAt`, G2) | state checks of rendered frames |
| `execution.runtime_unsupported` | F `Video3DRenderService` | a request pins an execution the runtime cannot play |
| `camera.zone_exit`, `camera.obstructed`, `camera.subject_unreadable`, `camera.detail_unreadable`, `camera.speed`, `camera.jerk`, `camera.source_changed` | E | camera checks |
| `props.catalog_invalid` | D `Moto3DPropCatalog::problems()` | the prop catalogue itself is malformed |
| `environment.mechanism_missing` | D `environment-builder.js` | a set component lacks the mechanism its catalogue entry names |

Codes this check added to CONTRACT §4: `execution.step_mismatch`, `execution.time_order`, `execution.id_duplicate`,
`execution.writes_mismatch`, `execution.result_missing`.

## Tolerances (`Moto3DTolerances-1.0.0.json`, every entry `version: 1`)

Read by top-level key (`Moto3DTolerances::get($key)`, `tolerance(doc, key)`). Each entry has its limits, `checks`
(measure → `{le|ge: limit}`) and `fixtures {pass, fail}`; `Moto3DTolerances::violations()` and `toleranceViolations()`
judge a sample. A limit change raises the entry's version and re-runs every check that reads it; a limit is never
loosened to let a failing sample through.

| Key | Limits | Measure (sample) |
|---|---|---|
| `source_number_m` | `max_diff_m` 0.000001 | `diff_m ≤` |
| `mechanical_contact` | `max_gap_m` 0.003 | `gap_m ≤` |
| `hand_grip` | `max_gap_m` 0.015 | `gap_m ≤` |
| `tool_tip` | `max_gap_m` 0.002 (the 50 mm plan contact threshold never applies) | `gap_m ≤` |
| `foot_support` | `max_gap_m` 0.01, `max_slip_m` 0.005 | `gap_m ≤`, `slip_m ≤` |
| `two_hand_hold` | `max_drift_m` 0.01 | `drift_m ≤` |
| `result` | `min_frames` 6 | `frames ≥` |
| `continuity` | `position_m` 0.01, `angle_deg` 1.0, `progress` 0.01 | same names `≤` |
| `camera` | `zone_margin_m` 0.0, `min_subject_height_frac` 0.08, `min_detail_px` 24, `max_occluded_frac` 0.25, `max_angular_speed_deg_s` 90, `max_linear_speed_m_s` 3.0, `max_linear_accel_m_s2` 6.0 | `zone_margin_m ≥` (signed distance inside the zone), `subject_height_frac ≥`, `detail_px ≥`, `occluded_frac ≤`, `angular_speed_deg_s ≤`, `linear_speed_m_s ≤`, `linear_accel_m_s2 ≤` |

## Examples

- Valid: `valid-minimal.json` (one vehicle step), `valid-full.json` (four bindings, a step of two people, every kind of
  item; props `paper_sheet`, `pen`, `tube_stock`, `torque_wrench`, `helmet`, `bending_die` with its joint `die_angle`
  from the released prop catalogue), checked against `world.json` / `world-minimal.json` with the test behavior
  catalogue `behavior-catalog.json` (test values in the entry shape of the released one, not verified performances) and
  the released prop catalogue, whose pin the tests write into `pins.props` from `Moto3DPropCatalog::pin()` (JS: sha256
  of the file with LF line ends) — no fixture holds its hash. `pins.props.sha256` in the example files is a placeholder.
- `accepted.json`: also a draft before apply, a declared handoff blend, a result whose `when` does not hold, the
  context read from the plan, and the remaining forms of the schema.
- `rejected.json`: 66 rejected cases, each a JSON Patch of a valid example (and of the context) with the exact
  `{code, path}` both checks report and the expected `ok` of each layer — e.g. `schema_hash_without_prefix` (bare hex
  in `pins.plan_sha256`), `binding_missing` (a two-person step with one binding), `result_late` (4 frames where 6 are
  needed), `stage_order`, `write_conflict`, `writes_by_parameter`, `resource_unused` (warning only).

## Tests

- `D:\xampp\php\php.exe vendor/bin/phpunit tests/Unit/Moto3DExecutionCheckTest.php`
- `D:\xampp\php\php.exe vendor/bin/phpunit tests/Unit/Moto3DTolerancesTest.php`
- `node --test tests/js/moto3d/execution-contract.test.mjs`
