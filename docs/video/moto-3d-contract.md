# Moto 3D — runtime contract of the model and the shot plan

Machine contract of the 3D motion-reference module. The source of truth is the two schemas and the catalogue; this note
restates them for developers and is held to them by `tests/Unit/Moto3DShotPlanCheckTest.php`.

| What | File |
|---|---|
| Model | `resources/ai/moto/3d/Moto3DModel-1.1.0.schema.json` (`moto-3d-model-v1`); a document that states `schema_version` 1.0.0 is held to `Moto3DModel-1.0.0.schema.json` and drawn as before |
| Shot plan | `resources/ai/moto/3d/Moto3DShotPlan-1.0.0.schema.json` (`moto-3d-shot-plan-v1`) |
| Environment library | `resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.0.0.json` (`moto-3d-environment-catalog-v1`) |
| PHP checks | `App\Video\Moto3D\Moto3DModelCheck`, `Moto3DShotPlanCheck`, `Moto3DEnvironmentCatalog`, `Moto3DCurve` |
| JS runtime | `public/assets/js/moto3d/` (`timeline-evaluator.js` `checkPlan`, `environment-builder.js`) |
| Golden vectors | `tests/Fixtures/moto3d/coordinates.json`, `tests/Fixtures/moto3d/curves.json` |

The same rules run in PHP and in JS, and a violation carries the same `code` and JSON-pointer `path` on both sides.
Nothing outside the lists below is ignored: it is refused.

### Local procedural model creation

`POST /{id}/3d-model/build` accepts a UUID `operation_id` under the same ownership/module guards as the model panel.
It uses `Video3DModelService::buildFromDesign`, `Moto3DProceduralModelBuilder` and `Moto3DProceduralTemplates`.
It never starts a planning stage, calls an image/LLM provider or replaces the selected model. `stage_id` is null.
A build requires the approved design and Model Sheet. Approved Parts Detail images are pinned and fingerprinted when there
are any; having none is a gap, not a block. Approving them later changes the fingerprint, so the model is rebuilt.
The panel has independent `can_build_from_design` / `build_problems` fields; missing AI prompt/estimate does not block it.
The existing AJAX handler reloads only the model block and preserves the page position.

Recipes are selected by `part.kind` and use design extents in metres in the existing part-local frame. Anchors,
transforms, presence, parents and source dimensions remain fixed. Missing technical coordinates, unsupported kinds,
ambiguous element groups and conflicting wheel dimensions are reported, never silently filled with zero or a box.
Wheel radius/width come from the extent, rim size from structured inch/tyre specifications, spokes from numeric elements.
Unspecified rims use .78 of outer radius; unspecified spoke counts use 16. Other recipe constants live in the versioned
template classes (`App\Video\Moto3D\Templates`). Tubes run straight between their points with the corners rounded inside
their angle (`bend_m`), so they stay inside the design extent; a piece that still stands out of it is moved or pressed back
inside and the distance is written in the assumptions. The tank, side panels and tail follow `motorcycle.profile_curve`;
beside a seat the design places below that line the side panels fall to just under the top of the seat.
The pieces of a part take their materials from the surfaces of the approved design: the colour from the mapped palette
colour, the finish from the words of the material and the finish. Words code does not know use the default of the part
kind, and the assumptions say so. Shapes the design gives only in words (a swirl wheel) become the ordinary shape of the
kind. In-work variants retain a reference silhouette with an unfinished neutral material.
Kickstand axis/range and a missing steering range are explicit template assumptions requiring visual review.

`Moto3DModelCheck::procedural` requires derived provenance for filled fields. The AI entry point still requires AI
provenance; no producer flag from an HTTP request or AI response selects this policy. Both preserve all source checks.
`validation_json.build` records mode, builder/template versions and executable hashes, build key, operation IDs and
per-part assumptions. These are shown in the panel. Schema and database migrations are unchanged.

Geometry is built before the transaction. Inside the existing repository project lock, the service rechecks sources,
deduplicates operations/builds, assigns the actual revision, normalises numbers to Eloquent's persisted JSON representation,
checks and hashes the document, then saves. Operation aliases are retained even when a second click reuses the first build.
Concurrent identical requests share a revision. Replays with changed inputs return 409. Corrupt or inactive revisions
are not reused as successful proposals. Approval rechecks the draft constraints and content hash against current sources;
a newer template alone does not invalidate an older approved model.

Verification commands (isolated DB for PHP tests):

```
php artisan test tests/Unit/Moto3DProceduralModelTest.php tests/Feature/Video3DModelServiceTest.php tests/Feature/Video3DProceduralConcurrencyTest.php tests/Feature/Video3DScreensTest.php
node --test tests/js/moto3d/*.test.mjs
```

For a read-only preview of an actual project's approved sources, without inserting an application model:

```
php scripts/moto3d-design-inspect.php PROJECT_UUID --build
node scripts/moto3d/procedural-preview.mjs storage/app/moto3d-procedural-preview/model.json storage/app/moto3d-procedural-preview/render
```

This writes local diagnostic artifacts only. The second command uses the production capture engine/executor with
headless Chrome to produce six PNG views and GLB. Review these as approximate motion-reference geometry before approval.

## 1. Units, axes, frames

- Metres, degrees, milliseconds (integers from 0 to `output.duration_ms`). Design millimetres appear only in `extent_mm` and `x_anchor_mm`.
- World: +Y up. A location floor plan maps to X = x east, Z = −y north. Heading and azimuth: 0 = +Z, 90 = +X, a turn about +Y.
- Vehicle space: +Y up, +Z front, +X rider's left, origin on the ground under `x_anchor_mm`.
- `rotation_deg` is always Euler `[x, y, z]` in degrees, **intrinsic XYZ** (Three.js `Euler(x, y, z, 'XYZ')`).

| Frame | Values |
|---|---|
| World | `vehicle.position`, `vehicle.heading_deg`; tracks of `vehicle`, `character:`, `effector:`, `camera`; `initial_state` / `final_state` characters; environment components, zones and lights; `vehicle_motion.path` |
| Vehicle space | model part `transform` (rest pose), anchors, joint pivots and axes, wheel axles, steering axis |
| Part frame | generator geometry (origin = `transform.position`, vehicle axes) |
| Parent frame | `part_state.position` / `rotation_deg`; tracks `position` / `rotation_deg` of `part:Pnn` |

Parent frames: `world` → world; `vehicle` → vehicle space; `part:Pnn` → the frame of that part; `object:<id>` → the centre of
the footprint of that component on the floor, turned by its heading; `hand:CHnn.l|r` → the wrist with the heading of the body.
A part state without `position` / `rotation_deg` takes its rest pose: on the vehicle its rest transform, on another part its
rest pose against that part, in a hand the centre of the palm, on a component or in the world the place its rest pose on the
vehicle has at the first frame.

## 2. References

| Reference | Pattern | Must exist in |
|---|---|---|
| part | `part:Pnn`, `Pnn` | parts of the model with `present: true` |
| character | `character:CHnn`, `CHnn` | people of the shot (`initial_state.characters`) |
| hand | `hand:CHnn.l`, `hand:CHnn.r` | people of the shot |
| effector | `effector:CHnn.hand_l|hand_r|foot_l|foot_r|head` (contacts: `CHnn.hand_l` …) | people of the shot |
| environment component | `object:<id>`; a contact anchor names it bare | `environment.instance.components[].id` |
| joint | `joint:Pnn.<joint id>` | joints of that model part |
| anchor | `Pnn.<anchor id>` | anchors of that model part |
| variant | `blank`, `being_made`, `finished`, `null` | `variants[].state_id` of that model part; `null` = finished shape |
| camera path segment | `SEGnn` | camera path of the approved shot (PHP, when the plan is made) |
| action step | `STEPnn` | action timeline of the approved shot (PHP, when the plan is made) |
| tool | `tool:<id>` | plan-local, exists by use |
| template | `template_id` + `template_version` | templates of the catalogue |
| component type | `components[].type` | component types of the catalogue that the template supports |

## 3. Tracks

`{target, property, interpolation, keys: [{t_ms, value}]}` — keys strictly rising in `t_ms`, one track per target and
property. A track holds its first value before its first key and its last after its last key (effector tracks act only inside
their key range).

| Target | Property | Value |
|---|---|---|
| `vehicle` | `position` | `[x, y, z]` world |
| `vehicle` | `heading_deg` | number |
| `vehicle` | `engine` | boolean, true = on; starts from `initial_state.operating.engine` |
| `part:Pnn` | `position` | `[x, y, z]` parent frame |
| `part:Pnn` | `rotation_deg` | `[x, y, z]` parent frame |
| `part:Pnn` | `visible` | boolean |
| `part:Pnn` | `variant` | a state of the part in the model, or `null` |
| `part:Pnn` | `light` | boolean; starts from `initial_state.operating.lights` |
| `character:CHnn` | `position` | `[x, y, z]` world |
| `character:CHnn` | `heading_deg` | number |
| `character:CHnn` | `visible` | boolean |
| `effector:CHnn.<e>` | `position` | `[x, y, z]` world |
| `effector:CHnn.head` | `look_at` | `[x, y, z]` world |
| `joint:Pnn.<id>` | `value` | number in the unit of the joint |
| `camera` | `position`, `look_at` | `[x, y, z]` world |
| `camera` | `focal_mm`, `focus_m`, `aperture` | number (4…1200 mm; > 0 m; f/0.7…64) |

- Interpolation: `step`, `linear`, `smooth` (smoothstep between two keys), `catmull` (Catmull-Rom through the keys).
  The states `visible`, `engine`, `light` and `variant` take `step` only.
- No `"on"` / `"off"` strings and no 1 / 0 for a state; `value` is a number and belongs to joints only.
- Easing exists only as `params.ease` of a camera function: `linear` or `smooth`; left out, time is linear.

## 4. Attachments and the final state

`{t_ms, child, parent, keep_world: true}` — `child` is `part:Pnn` or `tool:<id>`; `parent` is `vehicle`, `world`, `part:Pnn`,
`hand:CHnn.l|r` or `object:<id>`.

- `keep_world` is always true: the world transform of the child at `t_ms` is kept, its transform in the new parent follows.
- The list is in time order; one child changes parent at most once at a given `t_ms`; never to itself, never to a part that hangs below it.
- `final_state.parent` of a part is the parent its last attachment gives it — a hand that still holds it included (that is what the next shot carries).
- A final position or rotation that differs from the initial one needs a track on the part or on one of its joints, an attachment of the part, or the motion of the vehicle for a part on it.
- A person ends elsewhere only with a `position` track, an action of kind walk, carry, mount, ride, stop or dismount, or seated on a moving vehicle.
- JS compares `stateAt(duration_ms)` with `final_state` in world space (0.01 m, 1°; people 0.05 m, 5°).

### Frames and the last instant a change can be seen

An export renders `count = floor(duration_ms × fps / 1000)` frames, frame `n` at `n × 1000 / fps` ms. The last rendered frame
is frame `count − 1` at `lastFrameMs = (count − 1) × 1000 / fps`; the instant `duration_ms` itself is never a frame
(3000 ms at 24 fps: 72 frames, frame 71 at 2958.333 ms).

- Every discrete change lies at or before the last frame: a key of a state track (`engine`, `light`, `variant`, `visible`) and
  an attachment have `t_ms ≤ lastFrameMs` — else `timeline.after_last_frame` at the key (`/tracks/<i>/keys/<k>`) or the
  attachment (`/attachments/<i>`). PHP and JS, same rule, same code and path. A time outside the shot is `time.out_of_range` only.
- So the discrete part of `final_state` is what the last frame shows as well as what `duration_ms` reaches: the parent of a
  part (`state.final_parent`), its variant and visibility (`state.final_mismatch`; PHP from the step tracks, JS from the
  evaluated state at both instants) and, JS only, the pose of a person (an error at the last frame carries its `t_ms` and `frame`).
- Positions, rotations and the camera move continuously and are compared at `duration_ms` only; their keys may lie on `duration_ms`.
- A hold is a part on a `hand:` parent and ends by an attachment. `release_ms` of a contact only starts the fade of the
  effector (null = the end of the action), changes no state and is not held to the last frame.
- What the engine derives from the end of an action that ends after the last frame is complete on the last frame: the seat a
  `mount` / `dismount` reaches, the engine a `start` turns on (when the plan has no `engine` track) — only when the action
  has begun by the last frame. Nothing of an action is shown before its `start_ms`: a `start`, `mount` or `dismount` whose
  `start_ms > lastFrameMs` keeps its own end, shows nothing in the frames and is refused with `timeline.after_last_frame` at
  `/actions/<i>/start_ms` (PHP and JS); the approved time is never moved.
- `state_end.json` of an export is the state at `duration_ms` with `discrete` and, under `last_frame`, `{frame, t_ms, discrete, state}`
  of the last rendered frame.

Where a part is and how far it is made are separate facts: the first-frame side comes from `held_parts[Pnn].location` of the
shot, else from its presentation (`installed` on, `awaiting_install` / `removed` off). A part `being_made` that no source
places may be planned on either side.

### What the approved shot holds a plan to (PHP, when the plan is made)

JS has no approved shot to compare with, so these rules run in `Moto3DShotPlanCheck::check()` only, against the `context`
`Moto3DShotDraft` reads from the shot.

- **Actions** — exactly one action for each actor of each step: for every step of the action timeline and every `CHnn` of
  its `actor_ids` one action with that `id` and `actor`; a step no person does has one of `vehicle`, and the vehicle may also
  have one in a step of people. A pair without its action is `action.step_missing` at `/actions` (the message names the step
  and the actor); a second action of one pair is `action.step_duplicate` at `/actions/<i>`. Milliseconds and events are the
  step's (`action.step_changed`); a person the step does not name is `action.actor_invalid`.
- **Operating end state** — `context.operating_end = {engine: "on" | "off" | null, lights: [{part_id, on}], configurations}`
  is `shot.operating_end`: engine `idling` / `running` → on, `off` → off, none or `starting` → null; a light `Pnn-Lnn` is
  the light of part `Pnn` (on when one of its lights is on), kept only for a part present in the model (another one is
  named in the gaps of the run); `initial_state.operating` is read from `operating_start` the same way. The last frame must
  show that state: `Moto3DShotPlanCheck::operatingAt($plan, lastFrameMs)` derives the engine and the lights as the runtime
  does (`initial_state.operating`, then the boolean keys of the `engine` track of the vehicle and of the `light` track of a
  part; in a plan without an `engine` track the engine is on from the instant a `start` action settles — its end, or the
  last frame when it has begun by then and ends later). A difference is `state.operating_mismatch` at the track that
  leaves the state there (`/tracks/<i>`), at the `start` action that started an engine the shot ends with off
  (`/actions/<i>`), or at `/tracks` when no track drives it. Not compared: an engine the shot gives as null or `starting`,
  a light the shot does not list at its end, and `configurations` (carried in the context; a plan has no field for one).
- **Opening camera** — `camera.start` keeps the numbers of the shot unless an `issues` entry of kind `conflict` names a
  path under `camera.start`: `height_m` = `position` Y (±0.02 m, `camera.height`), `distance_m` = the distance from
  `position` to `look_at` (±5 %, `camera.distance`), `azimuth_deg` (`camera.azimuth`) and `elevation_deg`
  (`camera.elevation`), each ±2° (`ANGLE_SLACK_DEG`). With `d = position − look_at`: elevation = `atan2(d.y, |d.xz|)`
  (0 level, 90 straight above and looking down, negative looking up); azimuth = world azimuth of `d` (0 = +Z, 90 = +X)
  minus the heading of the vehicle at 0 ms (the first key of its `heading_deg` track, else the direction its path leaves
  in, else `vehicle.heading_deg`) — 0 front, 90 rider's left, 180 rear, 270 rider's right, compared around the circle. An
  angle the shot gives as null is not compared; neither is the azimuth of a shot whose elevation is within 2° of ±90.

## 5. Vehicle path and speed

The path is an open centripetal Catmull-Rom curve (`THREE.CatmullRomCurve3(points, false, 'centripetal')`); its length is the
sum over 200 equal steps of the curve parameter. The distance of the speed keys is the integral of the speed, linear between
keys and held before the first and after the last. The distance over the shot is never longer than the path (+0.01 m; the PHP
check allows 2 % for sampling). The runtime also clamps the distance at the end of the path.

## 6. Environment

`environment = {template_id, template_version, catalog_sha256, instance}`; `instance = {location_id, background_id,
parameters, components, zones, lights}`. `catalog_sha256` is `sha256:` + the hash of the catalogue file (line ends as LF); a
plan whose catalogue has changed is refused and planned again.

Component types (one builder each): `floor`, `wall`, `door`, `window`, `table`, `jig`, `lift`, `lamp`, `shelf`, `screen`,
`machine`, `tool`, `obstacle`.

Component: `{id, type, position, size, heading_deg, params, source: {kind, path}}` — `position` is the centre of the footprint
on the floor, `size` is `[along its X, height, along its Z]`, `heading_deg` turns it about +Y. `FLOOR` is the one floor
(`size` `[length, 0, width]`); `WALL_S`, `WALL_E`, `WALL_N`, `WALL_W` are the walls of a closed place (`[length, height,
thickness]`, headings 0 / 90 / 180 / 270); every other id is the id of the object or architecture item of the approved
location, or a new id for a component the plan adds. `source.kind`: dimensions, object, architecture, template, assumption.

Params: `screen.shows` = vehicle_model, drawing or null; `door.open_deg` = 0…120; `lamp.on` = true or false. Anchor `top` (the
top centre) is what a contact on a component and a parent `object:<id>` mean.

Templates: design_studio (studio), workshop (workshop), fabrication (paint_booth, assembly_bay), yard (yard), road (road),
generic_room (other, interior or mixed), generic_open (other, exterior, and a shot without a place). The size of the place and
the footprint and height of every object are copied from the approved location; a default of the template is recorded in
`assumptions`. Zones are the zones of the location that have a footprint, grouped as subject, camera, routes and obstacles, and
lie inside the floor.

## 7. Null and missing

| Field | `null` or left out means |
|---|---|
| `sources.scene_token` | the shot has no approved scene row |
| `sources.location_id`, `sources.environment_fingerprint`, `instance.location_id` | the shot names no place |
| `instance.background_id` | the shot has no plate |
| `instance.parameters.length_m` / `width_m` / `height_m` | the location gives no number: default floor of the template, no walls |
| component `params` `{}` | the defaults of the catalogue |
| `part_state.variant`, a `variant` key | the finished shape |
| `part_state.position` / `rotation_deg` | the rest pose (§1) |
| `actions[].object` | the action has no object |
| `contacts[].release_ms` | not released inside the action |
| `camera.start.focus_m` / `aperture` | no depth of field |
| `functions[].segment_id` | not tied to a path segment |
| `params.look_at` | keep the look direction of the start of the function |
| `params.ease` | linear |
| `vehicle_motion.path` | no path: speed moves the vehicle along its heading |
| `lights[].position` | a light without a position |
| model `generator` | an absent part |
| model `extent_mm` | the design gives no extent |
| model `design_parent` | mounted on no part (design only, never proof of attachment) |
| model joint `min` / `max` | no limit, wheel spin only |
| model anchor `normal` | no direction |
| model `vehicle.steering` | no steering group |
| model variant `generator` / `material` | those of the part itself |

A required field that is missing is never defaulted: it is a schema problem.

## 7b. Model: sizes, meshes, design points, provenance

**Sizes a mesh is built from** — the schema (`exclusiveMinimum` / `minimum`), `Moto3DModelCheck::SIZE_RULES` and
`GENERATOR_SIZE_RULES` of `contract.js` state the same least values; a number below one is `model.generator_size` at the path
of the number (`/parts/<i>/generator/params/size/0`, `…/variants/<state>/generator/params/…`, `…/generator/children/<k>/params/…`).
PHP names it beside `schema.invalid` when the schema refuses the document.

| Generator | Number | Least value |
|---|---|---|
| box | each of `size[0..2]` | above 0 |
| tube | `radius_m` | above 0 |
| tube | `radial_segments` (optional) | whole number from 3 |
| lathe | `segments` | whole number from 3 |
| lathe | radius of each `profile` point (`profile[i][0]`) | from 0 |
| extrude | `depth_m` | above 0 |
| extrude | `bevel_m` | from 0 |
| wheel | `rim_radius_m`, `width_m`, `hub_radius_m` | above 0 |
| wheel | `tyre_section_m` | from 0 |
| wheel | `spokes` | whole number from 0 |
| wheel | `disc.radius_m`, `disc.thickness_m` (when `disc` is not null) | above 0 |
| tube (1.1.0) | `bend_m` (optional) | from 0 |
| extrude (1.1.0) | `bevel_segments` (optional) | whole number from 1 |
| skin (1.1.0) | `band` (optional) | from before to |
| rotor (1.1.0) | `radius_m`, `thickness_m` | above 0 |
| rotor (1.1.0) | `inner_m`, `hole_m` | from 0 |
| rotor (1.1.0) | `holes`, `rows` | whole number from 0 |
| coil (1.1.0) | `radius_m`, `wire_m`, `turns`, `length_m` | above 0 |
| repeat (1.1.0) | `count` | whole number from 1 |

**What schema 1.1.0 adds** — the generators `skin` (one smooth surface through rounded sections), `rotor` (a drilled disc),
`coil` (a spring) and `repeat` (one generator drawn several times); on a piece of an assembly its own `material`, `lens`
(only this piece glows when the lamp is on) and `still` (a caliper: it does not turn with the wheel its part follows); on a
material `finish` and `color_id` (the palette colour it was copied from). `finish` picks the clear coat, the glass or the
texture `finishes.js` draws by code (tyre tread, leather grain, brushed and machined metal); no image file is loaded. Pieces
that share a material and marks are joined into one mesh. In a Studio draft such a model keeps its own materials: only what
the draft assigns by name replaces them.

No component of a `scale` is 0, on a part and on a child of an assembly: `model.transform_scale` at `…/transform/scale/<k>`.

**A mesh that cannot be built** — `model.mesh_unbuildable` (JS only: PHP builds no mesh) at `/parts/<i>/generator` or
`/parts/<i>/variants/<state>/generator`: the builder threw (an outline or a section with fewer than 3 different points once a
closing point that repeats the first is dropped, …), or it made a mesh with a vertex that is no finite number or without one
triangle that has an area (a tube whose points coincide, a lathe profile that stays on its axis). `inputProblems(model, plan,
options)` of `model-builder.js` is the one gate: the contract of the model, every mesh of the model, the contract of the plan.
`Moto3DPreview.mount` / `mountTimeline`, `Moto3DCapture.load`, `checkPlan` and `planErrors` run it; a model with one such part is
not drawn, not exported and gives no GLB (`load()` answers `valid: false`, the executor fails with `plan_invalid`). The builder
never draws a model with a part left out.

**A design point that lacks a coordinate** — the draft keeps it as an anchor: the coordinates the design gives are converted
by `design-mm-v1` (design x → Z, y → X, z → Y: `Moto3DModelDraft::AXIS_INDEX`), the one it lacks is `null`, never 0.
`fill[]` of the part names it: `fields` holds `anchors.<name>` and `points` holds `{anchor, design_mm (the coordinates given, as
the design writes them), missing_axes (design axes), position ([X, Y, Z] with null where missing), missing_index}`. The design
supplement of the request carries the same point under `design.parts[].points`. The answer supplies only the missing
component with a provenance entry of kind `ai` for `anchors.<name>`; a known component that differs, or the anchor left out, is
`source.changed` at `/parts/<i>/anchors/<name>/position/<k>` or `/parts/<i>/anchors/<name>`. A wheel whose `axle` lacks a
coordinate gets no axle from code (a gap). A point with no coordinate at all is a gap and no anchor.

**Anchors and joints beside the draft** — every anchor and joint of the answer that the draft did not hold needs a provenance
entry of its part with `path` `anchors.<id>` / `joints.<id>` (or below it) and `kind` `ai` or `derived`; without one it is
`model.provenance_missing` at `/parts/<i>/anchors/<id>` or `/parts/<i>/joints/<id>`. Kind `source` does not name such a value.

## 8. Problem codes

A problem is `{code, path, message}`.

| Group | Codes |
|---|---|
| Schema and numbers | `schema.invalid`, `number.not_finite` |
| Time | `time.out_of_range`, `time.order`, `timeline.after_last_frame` |
| References | `ref.part_unknown`, `ref.character_unknown`, `ref.object_unknown`, `ref.joint_unknown`, `ref.anchor_unknown`, `ref.variant_unknown`, `ref.segment_unknown`, `ref.step_unknown` |
| Tracks | `track.pair_unsupported`, `track.value_type`, `track.interpolation_unsupported`, `track.duplicate` |
| Actions | `action.contact_time`, `action.step_missing`, `action.step_duplicate`, `action.step_changed`, `action.actor_invalid` |
| Attachments | `attachment.order`, `attachment.duplicate`, `attachment.self`, `attachment.cycle` |
| States | `state.part_missing`, `state.part_duplicate`, `state.character_set`, `state.location_contradiction`, `state.final_parent`, `state.final_unmoved`, `state.character_unmoved`, `state.final_mismatch` (variant and visibility: PHP and JS; position, rotation and pose: JS), `state.operating_mismatch` |
| Motion | `motion.path_too_short`, `motion.stationary` |
| Camera | `camera.height`, `camera.distance`, `camera.azimuth`, `camera.elevation`, `camera.segment_missing` |
| Environment | `environment.template_unknown`, `environment.template_version`, `environment.catalog_changed`, `environment.component_unsupported`, `environment.param_invalid`, `environment.component_duplicate`, `environment.zone_outside`, `environment.source_unknown` |
| Model | `model.generator_size`, `model.transform_scale` (PHP and JS), `model.mesh_unbuildable` (JS: the builder), `model.part_duplicate`, `model.id_duplicate`, `model.absent_part`, `model.generator_missing`, `model.joint_axis`, `model.joint_range`, `model.joint_unit`, `model.loft_sections`, `model.wheel_ref`, `model.steering_ref`, `model.parts_order`, `model.variant_missing`, `model.provenance_missing`, `model.provenance_duplicate`, `model.box_too_large`, `model.extent_exceeded` |
| Sources | `source.changed` |

Codes that need the approved sources (`source.changed`, `ref.segment_unknown`, `ref.step_unknown`, `action.step_*`,
`action.actor_invalid`, `state.location_contradiction`, `state.operating_mismatch`, `motion.stationary`, `camera.*`, `environment.source_unknown`,
`model.parts_order`, `model.variant_missing`, `model.provenance_*`, `model.box_too_large`, `model.extent_exceeded`) are
reported by PHP when an answer becomes a plan or a model.

## 9. Gates

| When | What runs |
|---|---|
| An AI answer becomes a model / a plan | `Moto3DModelCheck::check()` / `Moto3DShotPlanCheck::check()` with the draft |
| Panel, preview, export (PHP) | `Moto3DModelCheck::problems($manifest)`, `Moto3DShotPlanCheck::problems($plan, $manifest)` on the pinned documents |
| Preview and capture `load()` (JS) | the same rules, then every mesh of the model built once (`inputProblems`, §7b); an invalid model or plan is not played, rendered or exported as GLB, its problems are listed |

## 10. JSON form: how a document leaves PHP, and what the hashes are of

PHP reads a model and a plan as arrays, where an empty JSON object and an empty list are one value. The schema says
which it is, so every JSON of a model, a plan or the catalogue that leaves PHP is written by one serializer:

| Call | Gives |
|---|---|
| `Moto3DStructure::model($manifest)`, `::plan($plan)` (`::typed($document, $schemaFile)`) | the document with the schema walked beside it (`$ref`, `properties`, `additionalProperties`, `items`, `prefixItems`, `allOf`, `oneOf`, `anyOf`, `if`/`then`/`else`) |
| `Moto3DEnvironmentCatalog::runtime()` | the released catalogue file read with its own objects kept (`params: {}`, `anchors: []` as the file writes them) |
| `Moto3DStructure::runtime($payload)` | a payload for the engine typed by its keys: `model`, `plan`, `models` (an object by id), `entries[].plan`, `catalog` |
| `Moto3DStructure::encode($value, $flags)` | the JSON: text and slashes as they are, `1.0` kept `1.0`, an error for a value JSON cannot hold |

Rules of the walk — nothing else is changed, nothing is repaired:

- an empty value where the schema takes an object and no list is `{}`: `environment.instance.components[].params`,
  `camera.functions[].params`, `sources.shot_token`, `sources.scene_token`, `validation`, the `params` of a generator, …;
- an empty value where the schema takes a list is `[]` (`tracks`, `attachments`, `zones.*`, `lights`, `issues`, `anchors`, …);
- an empty value where the schema takes both (`assumptions[].value`) or does not name the key stays `[]`;
- a value that is not empty keeps the form PHP gives it (a list stays a list even where an object is asked — the gates
  refuse it); numbers, strings, booleans and `null` are untouched.

Where it is used: the documents of the shot preview and of the whole-timeline preview, the manifest of the model viewer,
the pinned export request (`render_request_json`), the input of the capture page (export and GLB), the two record
columns (`plan_json`, `manifest_json` are stored typed; reading gives arrays), the base document of a "revise" run, and
the schema check of both PHP gates — so PHP validates the form the JS engine reads.

Hashes:

| Pin | Is the hash of |
|---|---|
| `plan_sha256`, `model_sha256` | the arrays of the record without `validation`, in canonical JSON (keys sorted, `{}` and `[]` both written `[]`) — taken before typing; the typed JSON read back hashes to the same pin, so a record stored before typing keeps validating |
| `request_hash` of an export | the bytes of the stored request (its two documents typed) |
| `catalog_sha256` | the bytes of the released catalogue file, line ends as LF |
