import * as THREE from '../../vendor/three/three.module.js';
import { cameraFromState } from './camera-rig.js';
import { compilePlan, frameCount, frameTimeMs, stateAt, targetSamplePoints } from './timeline-evaluator.js';
import { PART_REGION_CONTRACT, environmentLayout } from './contract.js';
import { cameraPlanMotion } from './camera-plan.js';
import { directionToAzimuth, extentToThreeBox, normalizeDeg, rotateByHeading } from './coordinates.js';
import { countedFrames, executionProblem, framesInside, resultRequirements, sourceWindows } from './execution-contract.js';
import { markNormal, displayOf, toleranceOf } from './execution-runtime.js';
import { grooveRingPoints, pathLengths, pathPointAt, screenContentPoints, revealProgress } from './surface-marks.js';
import { componentGeometry } from './environment-builder.js';
import { partMeshes } from './model-builder.js';
import { FINGERS, HAND_SKIN, REST_GRIP, handDimensions, handGripProfile, handPose } from './hand-rig.js';
import { holdProfile } from './grip-fit.js';

/**
 * The camera of a shot is CHECKED here, never re-aimed: the approved numbers of the shot (height, distance, azimuth,
 * elevation, focal length, the milliseconds of every path segment) are what the plan holds on camera.start and its
 * functions, and a check that fails names the source to adjust instead of moving the camera.
 * `cameraProblems(model, plan, execution, options)` samples the exported frames (frame n at n * 1000 / fps ms, the state
 * of stateAt) and reports, in the problem format of CONTRACT §4 (executionProblem of execution-contract.js), each rule
 * a measure of the `camera` entry of the tolerances document held to its limit by the entry's own `checks` (le: not
 * above, ge: not below — the rule of Moto3DTolerances::violations()):
 * - `camera.zone_exit` (zone_margin_m): how far inside its allowed space the camera stands, negative outside, against
 *   every boundary of the set: the floor, the inner face of each wall, the ceiling of a room (parameters.height_m when the
 *   set has walls) and the floor level, the camera zones of the location when it has some (the best of them), every
 *   obstacle zone, and every solid of the frame (a component of the set, a part of the vehicle, a prop, a person).
 * - `camera.obstructed` (occluded_frac): for a required subject, and a result read on a whole subject (the vehicle, a
 *   part, a person, a set object, a prop), the share of its pixels another solid covers, as the ID pass counts it: rays
 *   on a grid over its screen box, each meeting the subject hidden when it meets another solid first on the same ray
 *   (screenOcclusion()); for anything else (a mark, a point, a lit lens, a requirement of the source) the share of the
 *   sample points in frame that a ray from the camera meets a solid before reaching. Either way the solids are (the set components and walls on the boxes of the meshes the
 *   stage builds for them, the props on the boxes of their parts — the bounds of those boxes a first filter only —, the
 *   vehicle parts on the triangles of their meshes (partMeshes() of model-builder.js; their bounds and the boxes of the
 *   meshes a first filter only), capsules along the limbs and torso of each person; on sample points, a point inside an
 *   occluder is not judged against it: overlapping boxes are left to the ID pass of render-passes.js, which measures real
 *   occlusion on rendered frames, see maskProblems()). An object of the set (geometryPoints()) or a prop (faceSamples())
 *   is sampled on that geometry, never on the air of its bounds; a set object a detail requirement reads while actions of the shot work with it (region active)
 *   on the props mounted on it that those actions use (activeRefs()). While a prop of a binding touches a subject of
 *   a requirement of the source with its contact area (contactCovers(): a cloth on the face it wipes), the points of
 *   the subject under that area are neither seen nor hidden; the rest of the prop, the hand and the person are measured
 *   as any solid, and the results of the execution are read with no such patch. A part of the vehicle a requirement
 *   reads on a region of the part regions contract (region.contract, visibility rules v3: regionPoints()) is sampled on
 *   that region only — span, its surface between the two anchors of its binding; lens, the lens faces of a lamp; exposed,
 *   the whole part, of which what another part of the vehicle hides first is the assembly, neither seen nor hidden, and
 *   what is seen must have a screen box of at least min_detail_px (region_size). A region the model cannot give is met on
 *   no frame. A plan of COUNTED_VERSIONS (countedFrames()) needs min_frames passing frames of every requirement, never
 *   fewer because fewer were measured.
 * - `camera.framing_mismatch` (view_direction, a requirement of scope view: requiredViews()): the view of the vehicle the
 *   composition names (subject_views) not held on a frame of the shot — the camera, on the ground plane, farther than
 *   tolerance_deg from every azimuth of the view measured from the front of the vehicle, or, while it moves, from its
 *   direction of travel (viewOffset()); a front view is never met from the side.
 * - `camera.subject_unreadable` (subject_height_frac, and the min_visible of the plan itself): a subject of
 *   `composition.required` seen less than its `min_visible` inside the safe area, or shorter on screen than the limit,
 *   on a frame of its window.
 * - `camera.detail_unreadable` (detail_px): an expected result of the execution checked "state+render" readable (half of
 *   its points in frame, its projected size, the larger side of its screen box, at least the limit, occluded_frac within
 *   its limit) on fewer than its `min_frames` exported frames of its window: from visible_from_ms to the end of its step
 *   (half-open), its visible_until_ms or the last frame, whichever comes first. When occlusion is what fails most it is
 *   `camera.obstructed` instead. A lamp the source wants lit (a light_state result whose value is true) is a lit point:
 *   it reads on a frame when half its points are in frame and it is hidden no more than occluded_frac, at any size; on
 *   the rendered frames when at least litPointMinPx() glowing pixels of its lens show (measured at LIT_POINT_MASK_SCALE)
 *   and the lens is hidden no more than occluded_frac (`expected.measure` lit_point). Every other result keeps detail_px.
 * - `camera.speed` (linear_speed_m_s, angular_speed_deg_s) and `camera.jerk` (linear_accel_m_s2): finite differences on
 *   absolute frame times. While a tracking, follow or pov function carries the camera on its target over the frames
 *   compared, the motion is the one of the camera relative to its look point (the offset it rides on). A plan that
 *   carries a compiled camera (plan.camera.plan, moto-3d-camera-plan-v1) is measured on the camera it shows — the base
 *   camera with its effects and handheld sway — relative to the target or the rig it rides on (cameraPlanMotion(), the
 *   measure of Moto3DCameraCompiler): `camera.motion_limit` once per measure, at its worst frame, with its segment.
 * Consecutive failing samples of one rule and subject are one problem, at the first frame of the run, with the run and
 * the worst value under `actual`; `path` points at what places the camera then (a camera track, the function of an
 * approved path segment, camera.start) or at the subject / result held. Without a tolerances document the initial values
 * of CONTRACT §6 apply. Pure: the same input gives the same problems.
 */

/** @var {string} v2: occluders and subjects on the geometry of components and props (not their bounds), the active region of a set object, the contact patch of a cloth on the face it wipes, a touch sampled on the open side of the face it touches, a part of the vehicle hiding on the triangles of its meshes and sampled on its surface (its far side neither seen nor hidden), a hidden point going to the solid its sight line meets first, a part requirement measured on the region of the part regions contract (span, lens, exposed), a plan of COUNTED_VERSIONS counted on the frames really measured and the view of the vehicle a composition names held on every frame from its front and its direction of travel; v3: every tally of the render layer kept on distinct frames (a frame measured twice counts once, a pass and a failure of one frame keep the failure), a plan of COUNTED_VERSIONS never lowering min_frames of a result, of a simultaneous result or of a face to the frames measured, every result a requirement of the source reads measured on each frame of its window and a requirement measured on too few frames with none failing reported as missing evidence (camera.evidence_missing), and the far side of a subject judged on its own meshes to SELF_SURFACE_TOLERANCE_M (a grazing sight line past its own housing no longer reaches the back of a lens); v4: the samples of a part spread inside the triangles of its meshes and counted for what they take of the picture, one inside the hand that grips it hidden by that hand, as the ID pass counts pixels; v5: the hidden share of a required subject of composition.required without checks, and of a result read on a whole subject (not on a surface, a lit lens or a region of a part), measured on a grid of rays over its screen box (screenOcclusion(): the share of its pixels, as the ID pass counts it), no longer on its sample points, and never with an occluder that overlaps it left out whole; a requirement of the source, a mark, a point and a region keep the samples of v4 */
export const CAMERA_CHECK_VERSION = 'moto-3d-camera-check-v5';

/** @var {string} a requirement of the source the layer measured on fewer frames than it needs, none of them failing: the evidence is missing, never a pass */
export const EVIDENCE_MISSING = 'camera.evidence_missing';

/** @var {{zone_margin_m:number, min_subject_height_frac:number, min_detail_px:number, max_occluded_frac:number, max_angular_speed_deg_s:number, max_linear_speed_m_s:number, max_linear_accel_m_s2:number}} the initial camera tolerances of CONTRACT §6, used only when no tolerances document is given */
export const CAMERA_TOLERANCE_DEFAULTS = Object.freeze({
    zone_margin_m: 0.0,
    min_subject_height_frac: 0.08,
    min_detail_px: 24,
    max_occluded_frac: 0.25,
    max_angular_speed_deg_s: 90,
    max_linear_speed_m_s: 3.0,
    max_linear_accel_m_s2: 6.0,
});

/** @var {Object<string, Object<string, string>>} the measure each camera rule takes and the limit it is held to, as the `checks` of the tolerances entry `camera` give them */
export const CAMERA_CHECKS = Object.freeze({
    zone_margin_m: { ge: 'zone_margin_m' },
    subject_height_frac: { ge: 'min_subject_height_frac' },
    detail_px: { ge: 'min_detail_px' },
    occluded_frac: { le: 'max_occluded_frac' },
    angular_speed_deg_s: { le: 'max_angular_speed_deg_s' },
    linear_speed_m_s: { le: 'max_linear_speed_m_s' },
    linear_accel_m_s2: { le: 'max_linear_accel_m_s2' },
});

/** @var {string[]} the camera functions that carry the camera on a target or a rig */
export const TARGET_FUNCTION_KINDS = ['tracking', 'follow', 'pov'];

/** @var {string[]} the camera functions that move the position of the camera */
export const MOVING_FUNCTION_KINDS = ['dolly', 'truck', 'pedestal', 'crane', 'macro_slide', 'orbit', 'tracking', 'follow', 'pov', 'handheld'];

/** @var {string[]} the camera functions that turn the line of sight */
export const TURNING_FUNCTION_KINDS = ['pan', 'tilt', ...MOVING_FUNCTION_KINDS];

/** @var {string[]} the codes this module reports */
export const CAMERA_CODES = ['camera.zone_exit', 'camera.obstructed', 'camera.subject_unreadable', 'camera.detail_unreadable', 'camera.speed', 'camera.jerk', EVIDENCE_MISSING];

/** @var {{effector:number, point:number, tool:number}} the side of the box a detail without its own size is read with, in metres */
export const DETAIL_BOX_M = Object.freeze({ effector: 0.08, point: 0.04, tool: 0.1 });

/** @var {number} the share of the sample points of a detail that must be in frame for it to be read */
export const DETAIL_IN_FRAME_SHARE = 0.5;

/** @var {number} the points a mark drawn along a path is read on (pathSamples()) */
export const MARK_PATH_SAMPLES = 64;

/** @var {number} the scale of the ID pass a surface mark is measured at: the output frame itself (a stroke of a few pixels has no pixel in a quarter-size pass) */
export const MARK_MASK_SCALE = 1;

/** @var {number} the scale of the ID pass a lit point is measured at: the output frame itself, so each lit pixel of a small lamp is counted */
export const LIT_POINT_MASK_SCALE = 1;

/** @var {{width:number, height:number}} the output frame LIT_POINT_MIN_PX is given for */
export const LIT_POINT_FRAME = Object.freeze({ width: 1080, height: 1920 });

/**
 * The visible lit lens pixels a lamp needs on a rendered 1080×1920 frame to be recognised as lit (result kind "the lamp
 * is lit", owner's decision 1 of 30/11; its ring or shape is not asked): a 12 × 12 px patch. Basis: the video models
 * this reference is made for receive 720×1280 by default (config/video.php default_resolution 720p), where 12 px is
 * 8 px — one 8 × 8 transform block of the codec, the smallest patch that keeps its own level and colour through
 * encoding instead of being averaged into its neighbours; it is also half the side min_detail_px (24) asks to read the
 * shape of a detail. One pixel, or a glowing rim seen edge-on, is no evidence.
 * @var {number}
 */
export const LIT_POINT_MIN_PX = 144;

/**
 * @param {number} width of the output frame in pixels
 * @param {number} height of the output frame in pixels
 * @return {number} LIT_POINT_MIN_PX for that frame: the same share of the frame area as on 1080×1920, rounded up
 */
export function litPointMinPx(width, height) {
    const area = Number(width) * Number(height);
    if (!(area > 0)) return LIT_POINT_MIN_PX;
    return Math.max(1, Math.ceil((LIT_POINT_MIN_PX * area) / (LIT_POINT_FRAME.width * LIT_POINT_FRAME.height) - 1e-9));
}

/** @var {number} */
const EPS = 1e-9;

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function finite(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function vec3(value) {
    return Array.isArray(value) && value.length === 3 && value.every(finite);
}

/**
 * @param {number} value
 * @param {number} digits
 * @return {string}
 */
function fixed(value, digits = 2) {
    return Number(value).toFixed(digits);
}

/**
 * @param {number[]} vector
 * @return {string}
 */
function show(vector) {
    return `[${vector.map((value) => fixed(value, 3)).join(', ')}]`;
}

/**
 * An entry of the tolerances document by key (entries stand at the top level of moto-3d-tolerances-v1; `tolerances` and
 * `entries` holders are read too).
 * @param {object|null|undefined} document the tolerances document
 * @param {string} key
 * @return {object|null}
 */
export function toleranceEntry(document, key) {
    if (!isObject(document)) return null;
    for (const holder of [document, document.tolerances, document.entries]) {
        if (isObject(holder) && isObject(holder[key])) return holder[key];
    }
    return null;
}

/**
 * The camera entry of the tolerances: the one of the document, or the initial values of CONTRACT §6 with the checks of
 * CAMERA_CHECKS when the document is not given or has no camera entry.
 * @param {object|null|undefined} document
 * @return {{entry:object, values:object, version:number|null, defaulted:boolean}}
 */
export function cameraTolerances(document) {
    const found = toleranceEntry(document, 'camera');
    const entry = found || { version: null, ...CAMERA_TOLERANCE_DEFAULTS, checks: CAMERA_CHECKS };
    const values = {};
    for (const key of Object.keys(CAMERA_TOLERANCE_DEFAULTS)) values[key] = finite(entry[key]) ? entry[key] : CAMERA_TOLERANCE_DEFAULTS[key];
    return { entry, values, version: Number.isInteger(entry.version) ? entry.version : null, defaulted: !found };
}

/**
 * The limit a camera measure is held to.
 * @param {object} entry the camera tolerances entry
 * @param {string} measure a key of CAMERA_CHECKS
 * @return {{operator:'le'|'ge', limit:string, bound:number}}
 * @throws {Error} when the entry has no number for the limit of the measure
 */
export function cameraLimit(entry, measure) {
    const rule = (isObject(entry.checks) && isObject(entry.checks[measure]) ? entry.checks[measure] : CAMERA_CHECKS[measure]) || null;
    const operator = rule ? Object.keys(rule)[0] : null;
    const limit = rule ? rule[operator] : null;
    const bound = limit ? entry[limit] : undefined;
    if ((operator !== 'le' && operator !== 'ge') || !finite(bound)) throw new Error(`camera tolerance ${measure} has no limit`);
    return { operator, limit, bound };
}

/**
 * Whether a measured value fails its camera limit (le: above it, ge: below it; exactly at the limit passes).
 * @param {object} entry
 * @param {string} measure
 * @param {number} value
 * @return {boolean}
 */
export function cameraFails(entry, measure, value) {
    const { operator, bound } = cameraLimit(entry, measure);
    return operator === 'le' ? value > bound : value < bound;
}

/**
 * The exported frames to sample: every frame of the shot by default; a whole number k samples every k-th frame and the
 * last; a list samples the frames it names that the shot has.
 * @param {object} plan
 * @param {number|number[]|null|undefined} samples
 * @return {number[]}
 */
export function checkedFrames(plan, samples = null) {
    const output = (plan && plan.output) || {};
    const count = frameCount(Number(output.duration_ms) || 0, Number(output.fps) || 24);
    if (Array.isArray(samples)) {
        return [...new Set(samples.filter((n) => Number.isInteger(n) && n >= 0 && n < count))].sort((a, b) => a - b);
    }
    const step = Number.isInteger(samples) && samples > 1 ? samples : 1;
    const frames = [];
    for (let n = 0; n < count; n += step) frames.push(n);
    if (count > 0 && frames[frames.length - 1] !== count - 1) frames.push(count - 1);
    return frames;
}

/**
 * Floor-plan coordinates of a world point in the frame of a component (origin at the centre of its footprint, turned by
 * its heading about +Y, as environment-builder.js places it).
 * @param {number[]} point
 * @param {number[]} origin
 * @param {number} headingDeg
 * @return {number[]} [local x, local z]
 */
export function localXZ(point, origin, headingDeg) {
    const a = ((headingDeg || 0) * Math.PI) / 180;
    const dx = point[0] - origin[0];
    const dz = point[2] - origin[2];
    return [dx * Math.cos(a) - dz * Math.sin(a), dx * Math.sin(a) + dz * Math.cos(a)];
}

/**
 * The allowed space of the camera in the set of a plan: the floor, the inner faces of the walls, the ceiling of a room
 * (parameters.height_m, else the tallest wall, when the set has walls), the camera zones and the obstacle zones of the
 * location (axis-aligned rectangles of the floor plan: center [x, z], size [x, z]), the solid components of the set at
 * their placement and the floor-plan boxes of the vehicle (vehicleFootprints()) — as Moto3DCameraCheck::zone().
 * @param {object} plan
 * @param {object|null} model the manifest of the 3D model; null places no vehicle
 * @return {{floor:{id:string, origin:number[], heading_deg:number, half:number[], y:number}|null, walls:Array<{id:string, origin:number[], heading_deg:number, half_length:number, half_thickness:number, inner:number}>, ceiling_m:number|null, camera_zones:Array<{id:string, min:number[], max:number[]}>, obstacle_zones:Array<{id:string, min:number[], max:number[]}>, components:Array<{ref:string, position:number[], size:number[], heading_deg:number}>, vehicles:Array<{ref:string, min:number[], max:number[]}>}}
 */
export function cameraZone(plan, model = null) {
    const layout = environmentLayout(plan ? plan.environment : null);
    const floorSpec = layout.floor && vec3(layout.floor.position) && vec3(layout.floor.size) ? layout.floor : null;
    const floor = floorSpec ? {
        id: floorSpec.id, origin: floorSpec.position, heading_deg: floorSpec.heading_deg || 0, half: [floorSpec.size[0] / 2, floorSpec.size[2] / 2], y: floorSpec.position[1],
    } : null;
    const centre = floor ? floor.origin : [0, 0, 0];
    const walls = layout.walls.filter((wall) => vec3(wall.position) && vec3(wall.size)).map((wall) => ({
        id: wall.id, origin: wall.position, heading_deg: wall.heading_deg || 0, half_length: wall.size[0] / 2, half_thickness: wall.size[2] / 2,
        inner: localXZ(centre, wall.position, wall.heading_deg)[1] < 0 ? -1 : 1, height: wall.size[1],
    }));
    const parameterHeight = finite(layout.parameters.height_m) && layout.parameters.height_m > 0 ? layout.parameters.height_m : null;
    const rects = (zones) => (Array.isArray(zones) ? zones : []).filter((zone) => isObject(zone) && Array.isArray(zone.center) && Array.isArray(zone.size)
        && zone.center.length === 2 && zone.size.length === 2 && [...zone.center, ...zone.size].every(finite))
        .map((zone) => ({ id: String(zone.id), min: [zone.center[0] - zone.size[0] / 2, zone.center[1] - zone.size[1] / 2], max: [zone.center[0] + zone.size[0] / 2, zone.center[1] + zone.size[1] / 2] }));
    return {
        floor,
        walls,
        ceiling_m: walls.length === 0 ? null : (parameterHeight ?? Math.max(...walls.map((wall) => wall.height))),
        camera_zones: rects(layout.zones.camera),
        obstacle_zones: rects(layout.zones.obstacles),
        components: (plan && plan.environment && plan.environment.instance && Array.isArray(plan.environment.instance.components) ? plan.environment.instance.components : [])
            .filter((row) => isObject(row) && vec3(row.position) && vec3(row.size) && row.type !== 'floor' && row.type !== 'wall')
            .map((row) => ({ ref: `object:${row.id}`, position: row.position, size: row.size, heading_deg: Number(row.heading_deg) || 0 })),
        vehicles: vehicleFootprints(plan, model),
    };
}

/**
 * The floor-plan box ([x, z]) of the vehicle — the union of the extents of its present parts, turned by its heading — at
 * vehicle.position, and one per point of vehicle_motion.path as wide as the vehicle turned any way (the heading along a
 * path is the runtime's); none without parts with an extent. Moto3DCameraCheck::vehicleFootprints().
 * @param {object} plan
 * @param {object|null} model the manifest of the 3D model
 * @return {Array<{ref:string, min:number[], max:number[]}>}
 */
export function vehicleFootprints(plan, model) {
    const anchor = Number(model && model.coordinate && model.coordinate.x_anchor_mm) || 0;
    const min = [Infinity, Infinity];
    const max = [-Infinity, -Infinity];
    for (const part of (model && Array.isArray(model.parts) ? model.parts : [])) {
        if (!isObject(part) || part.present === false || !isObject(part.extent_mm)) continue;
        const box = extentToThreeBox(part.extent_mm, anchor);
        min[0] = Math.min(min[0], box.min[0]);
        min[1] = Math.min(min[1], box.min[2]);
        max[0] = Math.max(max[0], box.max[0]);
        max[1] = Math.max(max[1], box.max[2]);
    }
    const position = plan && plan.vehicle ? plan.vehicle.position : null;
    if (!Number.isFinite(min[0]) || !vec3(position)) return [];
    const heading = Number(plan.vehicle.heading_deg) || 0;
    const corners = [[min[0], min[1]], [min[0], max[1]], [max[0], min[1]], [max[0], max[1]]].map(([x, z]) => rotateByHeading([x, 0, z], heading));
    const out = [{
        ref: 'vehicle',
        min: [position[0] + Math.min(...corners.map((c) => c[0])), position[2] + Math.min(...corners.map((c) => c[2]))],
        max: [position[0] + Math.max(...corners.map((c) => c[0])), position[2] + Math.max(...corners.map((c) => c[2]))],
    }];
    const reach = Math.max(...corners.map((c) => Math.hypot(c[0], c[2])));
    const path = plan.vehicle_motion && Array.isArray(plan.vehicle_motion.path) ? plan.vehicle_motion.path : [];
    for (const point of path) if (vec3(point)) out.push({ ref: 'vehicle', min: [point[0] - reach, point[2] - reach], max: [point[0] + reach, point[2] + reach] });
    return out;
}

/**
 * The corridors of free floor that link two camera zones: two zones whose spans overlap along one floor axis and leave a
 * gap along the other face each other across that gap; the corridor is the overlap of their spans across both zones and
 * the gap. It is free when the gap lies on the floor (its corners at least the clearance inside the floor footprint) and
 * no wall, component of the set, obstacle zone or footprint of the vehicle comes within the clearance of the gap (their
 * floor-plan boxes, a turned component by the box around it). Zones that overlap on both axes, or on neither, have no
 * corridor. Moto3DCameraCheck::corridors().
 * @param {object} zone cameraZone()
 * @param {number} clearance the camera clearance in metres (zone_margin_m of the tolerances entry camera)
 * @return {Array<{id:string, zones:string[], min:number[], max:number[], gap:{min:number[], max:number[]}, free:boolean, blocked_by:string|null}>}
 */
export function corridors(zone, clearance) {
    const boxOf = (position, size, heading) => {
        const a = ((heading || 0) * Math.PI) / 180;
        const hx = Math.abs(Math.cos(a)) * size[0] / 2 + Math.abs(Math.sin(a)) * size[2] / 2;
        const hz = Math.abs(Math.sin(a)) * size[0] / 2 + Math.abs(Math.cos(a)) * size[2] / 2;
        return { min: [position[0] - hx, position[2] - hz], max: [position[0] + hx, position[2] + hz] };
    };
    const blockers = [
        ...zone.walls.map((wall) => ({ ref: wall.id, ...boxOf(wall.origin, [2 * wall.half_length, 0, 2 * wall.half_thickness], wall.heading_deg) })),
        ...(zone.components || []).map((solid) => ({ ref: solid.ref, ...boxOf(solid.position, solid.size, solid.heading_deg) })),
        ...zone.obstacle_zones.map((rect) => ({ ref: rect.id, min: rect.min, max: rect.max })),
        ...(zone.vehicles || []),
    ];
    const out = [];
    const cameras = zone.camera_zones;
    cameras.forEach((a, i) => {
        for (const b of cameras.slice(i + 1)) {
            for (const along of [0, 1]) {
                const across = 1 - along;
                const from = Math.max(a.min[along], b.min[along]);
                const to = Math.min(a.max[along], b.max[along]);
                const [low, high] = a.max[across] <= b.min[across] ? [a, b] : [b, a];
                if (to <= from || low.max[across] >= high.min[across]) continue;
                const gapMin = along === 0 ? [from, low.max[1]] : [low.max[0], from];
                const gapMax = along === 0 ? [to, high.min[1]] : [high.min[0], to];
                let blocked = null;
                if (zone.floor) {
                    for (const [x, z] of [[gapMin[0], gapMin[1]], [gapMin[0], gapMax[1]], [gapMax[0], gapMin[1]], [gapMax[0], gapMax[1]]]) {
                        const [lx, lz] = localXZ([x, 0, z], zone.floor.origin, zone.floor.heading_deg);
                        if (Math.min(zone.floor.half[0] - Math.abs(lx), zone.floor.half[1] - Math.abs(lz)) < clearance) blocked = zone.floor.id;
                    }
                }
                for (const box of blockers) {
                    const apart = box.max[0] + clearance <= gapMin[0] || box.min[0] - clearance >= gapMax[0] || box.max[1] + clearance <= gapMin[1] || box.min[1] - clearance >= gapMax[1];
                    if (blocked === null && !apart) blocked = box.ref;
                }
                out.push({
                    id: `${a.id}~${b.id}`,
                    zones: [a.id, b.id],
                    min: along === 0 ? [from, low.min[1]] : [low.min[0], from],
                    max: along === 0 ? [to, high.max[1]] : [high.max[0], to],
                    gap: { min: gapMin, max: gapMax },
                    free: blocked === null,
                    blocked_by: blocked,
                });
            }
        }
    });
    return out;
}

/**
 * The frames a camera path crosses between two camera zones through a free corridor (corridors()): a run of consecutive
 * placed frames outside every camera zone that lies inside one free corridor, entered from a frame inside one of its two
 * zones and left into a frame inside the other. A run that starts or ends the path, touches a frame the check cannot
 * place, stays in a corridor that is not free, or comes back into the zone it left is not crossed.
 * Moto3DCameraCheck::corridorFrames().
 * @param {Array<number[]|null>} positions the camera of each frame in order, null where only the runtime places it
 * @param {object} zone cameraZone()
 * @param {number} clearance zone_margin_m
 * @param {function(number): boolean} passes whether a margin meets zone_margin_m
 * @return {Map<number, string>} the corridor of each crossing frame, by its place in positions
 */
export function corridorFrames(positions, zone, clearance, passes) {
    const out = new Map();
    if (zone.camera_zones.length < 2) return out;
    const inside = (p, rect) => Math.min(p[0] - rect.min[0], rect.max[0] - p[0], p[2] - rect.min[1], rect.max[1] - p[2]);
    const free = corridors(zone, clearance).filter((corridor) => corridor.free);
    const zonesAt = (p) => (p === null || p === undefined ? null : zone.camera_zones.filter((rect) => passes(inside(p, rect))).map((rect) => rect.id));
    let n = 0;
    while (n < positions.length) {
        const ids = zonesAt(positions[n]);
        if (ids === null || ids.length > 0) {
            n += 1;
            continue;
        }
        let end = n;
        while (end + 1 < positions.length && (zonesAt(positions[end + 1]) || [null]).length === 0) end += 1;
        const before = n > 0 ? zonesAt(positions[n - 1]) : null;
        const after = end + 1 < positions.length ? zonesAt(positions[end + 1]) : null;
        for (const corridor of before !== null && after !== null ? free : []) {
            const [a, b] = corridor.zones;
            const joins = (before.includes(a) && after.includes(b)) || (before.includes(b) && after.includes(a));
            let within = true;
            for (let k = n; k <= end; k++) within = within && passes(inside(positions[k], corridor));
            if (joins && within) {
                for (let k = n; k <= end; k++) out.set(k, corridor.id);
                break;
            }
        }
        n = end + 1;
    }
    return out;
}

/**
 * How far inside each boundary of the set a camera position stands (negative outside): the floor footprint, the floor
 * level, the inner face of each wall whose span it stands in, the ceiling, the best camera zone, and outside every
 * obstacle zone.
 * @param {number[]} position
 * @param {object} zone cameraZone()
 * @return {Array<{reason:string, ref:string|null, margin_m:number}>}
 */
export function zoneMargins(position, zone) {
    const out = [];
    if (zone.floor) {
        const [lx, lz] = localXZ(position, zone.floor.origin, zone.floor.heading_deg);
        out.push({ reason: 'floor', ref: zone.floor.id, margin_m: Math.min(zone.floor.half[0] - Math.abs(lx), zone.floor.half[1] - Math.abs(lz)) });
        out.push({ reason: 'below_floor', ref: zone.floor.id, margin_m: position[1] - zone.floor.y });
    }
    for (const wall of zone.walls) {
        const [lx, lz] = localXZ(position, wall.origin, wall.heading_deg);
        if (Math.abs(lx) > wall.half_length) continue;
        out.push({ reason: 'wall', ref: wall.id, margin_m: lz * wall.inner - wall.half_thickness });
    }
    if (zone.ceiling_m !== null) out.push({ reason: 'ceiling', ref: null, margin_m: zone.ceiling_m - position[1] });
    if (zone.camera_zones.length > 0) {
        const inside = (rect) => Math.min(position[0] - rect.min[0], rect.max[0] - position[0], position[2] - rect.min[1], rect.max[1] - position[2]);
        out.push({ reason: 'camera_zone', ref: zone.camera_zones.map((rect) => rect.id).join(','), margin_m: Math.max(...zone.camera_zones.map(inside)) });
    }
    for (const rect of zone.obstacle_zones) {
        out.push({ reason: 'obstacle_zone', ref: rect.id, margin_m: Math.max(rect.min[0] - position[0], position[0] - rect.max[0], rect.min[1] - position[2], position[2] - rect.max[1]) });
    }
    return out;
}

/**
 * @param {number[]} position
 * @param {number} headingDeg
 * @return {THREE.Matrix4}
 */
function placement(position, headingDeg) {
    return new THREE.Matrix4().compose(new THREE.Vector3(...position), new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), ((headingDeg || 0) * Math.PI) / 180), new THREE.Vector3(1, 1, 1));
}

/**
 * A box solid. With `parts` (the geometry of a component of the set or of a prop, in the same local frame) a sight line
 * is measured on those boxes, their `bounds` a first filter only; min and max stay the box the camera zone is held
 * clear of (the placement of a component, the bounds of a prop).
 * @param {string} ref
 * @param {string} owner the subject the solid belongs to (a subject is never its own occluder)
 * @param {THREE.Matrix4} matrix world from the local frame of the box
 * @param {number[]} min
 * @param {number[]} max
 * @param {Array<{min:number[], max:number[]}>} parts
 * @return {{kind:'box', ref:string, owner:string, matrix:THREE.Matrix4, inverse:THREE.Matrix4, min:number[], max:number[], parts?:Array<{min:number[], max:number[]}>, bounds?:{min:number[], max:number[]}}}
 */
function box(ref, owner, matrix, min, max, parts = []) {
    const solid = { kind: 'box', ref, owner, matrix, inverse: matrix.clone().invert(), min, max };
    return parts.length ? { ...solid, parts, bounds: boundsOf(parts) } : solid;
}

/**
 * The box of a prop in its own frame at rest: the bounds of its parts (propParts()); a prop without parts is its size_m
 * centred on its origin.
 * @param {object} propDef an entry of the prop catalogue
 * @param {Object<string, number>|null} joints joint values by name (the mechanisms of the state); null = at rest
 * @return {{min:number[], max:number[]}|null}
 */
export function propBounds(propDef, joints = null) {
    if (!isObject(propDef)) return null;
    const parts = propParts(propDef, joints);
    if (parts.length) return boundsOf(parts);
    if (vec3(propDef.size_m)) return { min: propDef.size_m.map((side) => -side / 2), max: propDef.size_m.map((side) => side / 2) };
    return null;
}

/**
 * @param {Array<{min:number[], max:number[]}>} boxes
 * @return {{min:number[], max:number[]}} the box that holds them all
 */
function boundsOf(boxes) {
    return {
        min: [0, 1, 2].map((k) => Math.min(...boxes.map((b) => b.min[k]))),
        max: [0, 1, 2].map((k) => Math.max(...boxes.map((b) => b.max[k]))),
    };
}

/**
 * The box of each part of a prop in its own frame, as the prop catalogue describes the part (a box of `size`, a
 * cylinder along its axis centred on its position with the larger of its radii, a sphere, a tube through its path),
 * turned by its rotation_deg (Euler XYZ) and placed at its position. With joint values, a part on a prismatic joint is
 * moved along the axis of every prismatic joint of its chain (a lathe tool rides its carriage and cross slide);
 * revolute joints leave the box where it is.
 * @param {object} propDef an entry of the prop catalogue
 * @param {Object<string, number>|null} joints joint values by name (the mechanisms of the state); null = at rest
 * @return {Array<{min:number[], max:number[]}>}
 */
export function propParts(propDef, joints = null) {
    if (!isObject(propDef)) return [];
    const boxes = [];
    const shift = (name) => {
        const out = [0, 0, 0];
        const seen = new Set();
        for (let at = name; isObject(joints) && typeof at === 'string' && !seen.has(at) && isObject(propDef.joints) && isObject(propDef.joints[at]); at = propDef.joints[at].parent) {
            seen.add(at);
            const joint = propDef.joints[at];
            const value = joints[at];
            if (joint.type !== 'prismatic' || !finite(value) || !vec3(joint.axis)) continue;
            for (let k = 0; k < 3; k++) out[k] += joint.axis[k] * value;
        }
        return out;
    };
    for (const part of Array.isArray(propDef.parts) ? propDef.parts : []) {
        if (!isObject(part)) continue;
        let lo = null;
        let hi = null;
        if (part.shape === 'box' && vec3(part.size)) {
            lo = part.size.map((side) => -side / 2);
            hi = part.size.map((side) => side / 2);
        } else if (part.shape === 'cylinder' && finite(part.length) && finite(part.radius)) {
            const r = Math.max(part.radius, finite(part.radius_top) ? part.radius_top : part.radius);
            const k = { x: 0, y: 1, z: 2 }[part.axis] ?? 1;
            lo = [-r, -r, -r];
            hi = [r, r, r];
            lo[k] = -part.length / 2;
            hi[k] = part.length / 2;
        } else if (part.shape === 'sphere' && finite(part.radius)) {
            lo = [-part.radius, -part.radius, -part.radius];
            hi = [part.radius, part.radius, part.radius];
        } else if (part.shape === 'tube' && Array.isArray(part.path) && part.path.some(vec3)) {
            const r = finite(part.radius) ? part.radius : 0;
            const path = part.path.filter(vec3);
            lo = [0, 1, 2].map((k) => Math.min(...path.map((p) => p[k])) - r);
            hi = [0, 1, 2].map((k) => Math.max(...path.map((p) => p[k])) + r);
        }
        if (!lo) continue;
        const r = (vec3(part.rotation_deg) ? part.rotation_deg : [0, 0, 0]).map((deg) => (deg * Math.PI) / 180);
        const turn = new THREE.Quaternion().setFromEuler(new THREE.Euler(r[0], r[1], r[2], 'XYZ'));
        const moved = shift(part.joint);
        const at = (vec3(part.position) ? part.position : [0, 0, 0]).map((value, k) => value + moved[k]);
        const min = [Infinity, Infinity, Infinity];
        const max = [-Infinity, -Infinity, -Infinity];
        for (const x of [lo[0], hi[0]]) for (const y of [lo[1], hi[1]]) for (const z of [lo[2], hi[2]]) {
            const corner = new THREE.Vector3(x, y, z).applyQuaternion(turn).add(new THREE.Vector3(...at)).toArray();
            for (let k = 0; k < 3; k++) { min[k] = Math.min(min[k], corner[k]); max[k] = Math.max(max[k], corner[k]); }
        }
        boxes.push({ min, max });
    }
    return boxes;
}

/**
 * The entry of a prop in the prop catalogue (props by id, or a list of entries with an id).
 * @param {object|null} props the prop catalogue
 * @param {string|null} propId
 * @return {object|null}
 */
export function propEntry(props, propId) {
    if (!isObject(props) || !propId) return null;
    const list = props.props;
    const entry = Array.isArray(list) ? list.find((item) => isObject(item) && item.id === propId) : (isObject(list) ? list[propId] : null);
    return isObject(entry) ? entry : null;
}

/**
 * @param {Array<object>} list
 * @param {string} id
 * @return {object|null}
 */
function itemOf(list, id) {
    return (Array.isArray(list) ? list : []).find((item) => isObject(item) && item.id === id) || null;
}

/**
 * World frame of a frame or parent reference at a state: world, vehicle, part:Pnn (the frame its rest geometry is
 * turned in), object:XXnn, tool:<id> (where the state holds it, else its resource at the parent it starts on),
 * hand:CHnn.(l|r|hand_l|hand_r) (the palm frame the state gives).
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @param {object|null} execution
 * @param {number} depth
 * @return {THREE.Matrix4|null}
 */
export function frameAt(compiled, state, ref, execution = null, depth = 0) {
    if (ref === 'world') return new THREE.Matrix4();
    if (ref === 'vehicle') return new THREE.Matrix4().fromArray(state.vehicle.matrix);
    const part = /^part:(P\d+)$/.exec(ref || '');
    if (part) return state.parts[part[1]] ? new THREE.Matrix4().fromArray(state.parts[part[1]].world) : null;
    const object = /^object:(.+)$/.exec(ref || '');
    if (object) return state.objects[object[1]] ? new THREE.Matrix4().fromArray(state.objects[object[1]].world) : null;
    const hand = /^hand:(CH\d+)\.(?:hand_)?(l|r)$/.exec(ref || '');
    if (hand) {
        const pose = state.characters[hand[1]];
        return pose && pose.hand_frames && pose.hand_frames[hand[2]] ? new THREE.Matrix4().fromArray(pose.hand_frames[hand[2]]) : null;
    }
    const tool = /^tool:(.+)$/.exec(ref || '');
    if (tool) {
        if (state.tools && state.tools[tool[1]]) return new THREE.Matrix4().fromArray(state.tools[tool[1]].world);
        const resource = execution ? itemOf(execution.resources, ref) : null;
        if (!resource || depth > 4) return null;
        const parent = frameAt(compiled, state, resource.parent_at_start, execution, depth + 1);
        if (!parent) return null;
        const r = (resource.rotation_deg || [0, 0, 0]).map((deg) => (deg * Math.PI) / 180);
        const local = new THREE.Matrix4().compose(new THREE.Vector3(...(resource.position || [0, 0, 0])), new THREE.Quaternion().setFromEuler(new THREE.Euler(r[0], r[1], r[2], 'XYZ')), new THREE.Vector3(1, 1, 1));
        return parent.multiply(local);
    }
    return null;
}

/**
 * A prop at a state: its world frame (rigid, as the state holds tools) and its box in that frame — propBounds of its
 * catalogue entry at the joint values the mechanisms of the state give it (state.execution.mechanisms
 * "tool:<id>.joint:<name>"), times the scale of its resource (the prop builder scales the geometry, not the frame); a
 * cube of DETAIL_BOX_M.tool around its origin when the catalogue does not give it. `parts` are the boxes of its parts
 * (propParts()) at the same joint values and scale, empty when the catalogue gives it no part.
 * @param {object} compiled
 * @param {object} state
 * @param {string} toolRef tool:<id>
 * @param {object|null} execution
 * @param {object|null} props
 * @return {{matrix:THREE.Matrix4, min:number[], max:number[], parts:Array<{min:number[], max:number[]}>}|null}
 */
function toolAt(compiled, state, toolRef, execution, props) {
    const matrix = frameAt(compiled, state, toolRef, execution);
    if (!matrix) return null;
    const resource = execution ? itemOf(execution.resources, toolRef) : null;
    const joints = jointsOf(state, toolRef);
    const entry = propEntry(props, resource ? resource.prop_id : null);
    const bounds = propBounds(entry, joints);
    if (!bounds) {
        const h = DETAIL_BOX_M.tool / 2;
        return { matrix, min: [-h, -h, -h], max: [h, h, h], parts: [] };
    }
    const s = resource && finite(resource.scale) && resource.scale > 0 ? resource.scale : 1;
    const parts = propParts(entry, joints).map((part) => ({ min: part.min.map((v) => v * s), max: part.max.map((v) => v * s) }));
    return { matrix, min: bounds.min.map((v) => v * s), max: bounds.max.map((v) => v * s), parts };
}

/**
 * @param {object} state
 * @param {string} ownerRef tool:<id> or object:<id>
 * @return {Object<string, number>} the joint values the mechanisms of the state give the joints of the owner, by name
 */
function jointsOf(state, ownerRef) {
    const mechanisms = isObject(state.execution) && isObject(state.execution.mechanisms) ? state.execution.mechanisms : null;
    const joints = {};
    if (mechanisms) {
        for (const [key, value] of Object.entries(mechanisms)) {
            if (key.startsWith(`${ownerRef}.joint:`) && finite(value)) joints[key.slice(ownerRef.length + 7)] = value;
        }
    }
    return joints;
}

/**
 * The tool refs a state or an execution places in the shot, sorted.
 * @param {object} state
 * @param {object|null} execution
 * @return {string[]}
 */
function toolRefs(state, execution) {
    const refs = new Set(Object.keys(state.tools || {}).map((id) => `tool:${id}`));
    for (const resource of (execution && Array.isArray(execution.resources) ? execution.resources : [])) {
        if (isObject(resource) && typeof resource.id === 'string') refs.add(resource.id);
    }
    return [...refs].sort();
}

/**
 * The geometry of a component of the set at a state (componentGeometry() of environment-builder.js): the boxes of the
 * meshes the stage builds for it, with the joints of its mechanism at the values the state gives them.
 * @param {object} component a component of the layout
 * @param {object} state
 * @param {object|null} props
 * @param {object|null} catalog the environment catalogue
 * @param {object} layout environmentLayout() the component is of
 * @return {{parts:Array<{min:number[], max:number[]}>, bounds:{min:number[], max:number[]}|null}}
 */
function componentAt(component, state, props, catalog, layout) {
    return componentGeometry(component, { props, catalog, layout, joints: jointsOf(state, `object:${component.id}`) });
}

/**
 * The meshes a part of the vehicle shows in a state (partMeshes() of model-builder.js: those of its variant, else of its
 * default object), in the frame of the vehicle at rest; none without the model.
 * @param {object} compiled
 * @param {string} partId
 * @param {string|null} variant
 * @return {Array<{geometry:THREE.BufferGeometry, matrix:THREE.Matrix4, inverse:THREE.Matrix4, min:number[], max:number[]}>}
 */
function vehicleMeshes(compiled, partId, variant) {
    if (!isObject(compiled.model) || !Array.isArray(compiled.model.parts)) return [];
    const byState = partMeshes(compiled.model).get(partId);
    if (!byState) return [];
    return byState.get(variant && byState.has(variant) ? variant : '') || [];
}

/** @var {number} the sample points of a part of the vehicle, spread over the area of its meshes: enough for the near side of a wheel of spokes, whose hidden share 256 samples read up to 6 points over the picture of the ID pass */
export const PART_SURFACE_POINTS = 1024;

/** @var {number} every how many samples of a part occlusion() reads first when the share is only held to a limit */
const COARSE_STEP = 4;

/** @var {number} the fewest samples on the near side of a part a first reading stands on */
const COARSE_POINTS = 64;

/** @var {number} how far from the limit a first reading stands to settle the check: more than the widest gap measured between a first reading and the reading of every sample (0.128) */
const COARSE_BAND = 0.15;

/** @var {number} the least share of the samples in frame that makes a near side: a sight line that slips between two triangles of the subject lets up to 5 of 1024 samples of a lens through from behind, where its true near side is at least half of them */
const NEAR_SIDE_SHARE = 0.01;

/** @var {number} how far across its triangle each sample lies past the one before it, as a share of the triangle (the golden ratio, which spreads any run of samples evenly) */
const SAMPLE_TURN = (Math.sqrt(5) - 1) / 2;

/** @var {WeakMap<Array<object>, Array<number[]>>} the surface samples of a list of meshes, by list */
const SURFACE_POINTS = new WeakMap();

/**
 * Samples on the surface of meshes (in the frame they are given in, the vehicle at rest): PART_SURFACE_POINTS samples
 * spread by area — the triangle at each (k + 0.5) / n of their summed area, in the order of the meshes and their
 * triangles, and in it the point as far along as that area falls in the triangle and SAMPLE_TURN further across than the
 * sample before — so that each sample stands on what is built, carries the same share of it, and a triangle that takes
 * several samples takes them at several places.
 * @param {Array<{geometry:THREE.BufferGeometry, matrix:THREE.Matrix4}>} meshes
 * @return {Array<number[]>} each a point followed by the unit normal of its triangle
 */
export function surfaceSamples(meshes) {
    if (SURFACE_POINTS.has(meshes)) return SURFACE_POINTS.get(meshes);
    const triangles = [];
    let total = 0;
    const corners = [new THREE.Vector3(), new THREE.Vector3(), new THREE.Vector3()];
    for (const mesh of meshes) {
        const tree = triangleTree(mesh.geometry);
        for (let i = 0; i < tree.coords.length / 9; i++) {
            for (let j = 0; j < 3; j++) corners[j].set(tree.coords[i * 9 + j * 3], tree.coords[i * 9 + j * 3 + 1], tree.coords[i * 9 + j * 3 + 2]).applyMatrix4(mesh.matrix);
            const normal = new THREE.Vector3().subVectors(corners[1], corners[0]).cross(new THREE.Vector3().subVectors(corners[2], corners[0]));
            const area = normal.length() / 2;
            if (!(area > 0)) continue;
            total += area;
            triangles.push({ until: total, area, corners: corners.map((corner) => corner.toArray()), normal: normal.normalize().toArray() });
        }
    }
    const samples = [];
    let at = 0;
    for (let k = 0; k < PART_SURFACE_POINTS && triangles.length > 0; k++) {
        const goal = ((k + 0.5) / PART_SURFACE_POINTS) * total;
        while (at < triangles.length - 1 && triangles[at].until < goal) at++;
        const { until, area, corners: [a, b, c], normal } = triangles[at];
        const along = Math.sqrt(Math.min(1, Math.max(0, 1 - (until - goal) / area)));
        const across = (k * SAMPLE_TURN) % 1;
        samples.push([...[0, 1, 2].map((axis) => (1 - along) * a[axis] + along * (1 - across) * b[axis] + along * across * c[axis]), ...normal]);
    }
    SURFACE_POINTS.set(meshes, samples);
    return samples;
}

/**
 * @param {Array<number[]>} samples surfaceSamples()
 * @param {THREE.Matrix4} matrix
 * @return {Array<number[]>} the samples where the matrix puts them, each a point followed by its unit normal
 */
function placedSamples(samples, matrix) {
    const e = matrix.elements;
    return samples.map((sample) => {
        const at = placed(matrix, sample);
        const x = e[0] * sample[3] + e[4] * sample[4] + e[8] * sample[5];
        const y = e[1] * sample[3] + e[5] * sample[4] + e[9] * sample[5];
        const z = e[2] * sample[3] + e[6] * sample[4] + e[10] * sample[5];
        const scale = 1 / (Math.sqrt(x * x + y * y + z * z) || 1);
        return [at[0], at[1], at[2], x * scale, y * scale, z * scale];
    });
}

/**
 * @param {THREE.Matrix4} matrix
 * @param {number[]} point
 * @return {number[]} the point where the matrix puts it (THREE.Vector3.applyMatrix4() on plain numbers)
 */
function placed(matrix, point) {
    const e = matrix.elements;
    const [x, y, z] = point;
    const w = 1 / (e[3] * x + e[7] * y + e[11] * z + e[15]);
    return [(e[0] * x + e[4] * y + e[8] * z + e[12]) * w, (e[1] * x + e[5] * y + e[9] * z + e[13]) * w, (e[2] * x + e[6] * y + e[10] * z + e[14]) * w];
}

/**
 * @param {number[]} camera
 * @param {number[]} sample a point, followed by the unit normal of its surface when it is a sample of one, and by the area it stands for when it is a sample of skin (handSkin())
 * @return {number} what the surface a sample carries takes of the picture, up to a factor all the samples of a part share: its area as it turns to the camera over the square of its distance; nothing for skin turned away from it
 */
function pictureShare(camera, sample) {
    const sight = [0, 1, 2].map((k) => camera[k] - sample[k]);
    const length = Math.hypot(...sight);
    if (length <= EPS) return 0;
    const turned = (sight[0] * sample[3] + sight[1] * sample[4] + sight[2] * sample[5]) / length ** 3;
    return sample.length === 7 ? Math.max(0, turned) * sample[6] : Math.abs(turned);
}

/**
 * @param {number[]} from
 * @param {number[]} to
 * @param {number} metres
 * @return {number[]} the point that many metres along the way from one point to the other, no farther than the other
 */
function pointToward(from, to, metres) {
    const way = [0, 1, 2].map((k) => to[k] - from[k]);
    const length = Math.hypot(...way);
    return [0, 1, 2].map((k) => from[k] + (length > EPS ? (way[k] / length) * Math.min(metres, length) : 0));
}

/**
 * The solids of a frame in world space: a box for every component of the set but the floor (walls included, at their
 * place; objects where the state holds them) with the boxes of the meshes the stage builds for it as its parts, for
 * every visible part of the vehicle (its design extent, with the meshes it shows: a sight line is held on their
 * triangles), and every prop (with the boxes of its parts), and capsules along the torso, head, limbs, hands and feet of
 * each visible person, a forearm with its round end at the wrist, so that it lies over none of the palm, a hand on its
 * palm and fingers as the frames close them (handCapsules()), else a ball at the wrist for a pose without the bone.
 * @param {object} compiled
 * @param {object} state
 * @param {object|null} execution
 * @param {object|null} props
 * @param {object|null} catalog the environment catalogue (the param defaults the stage builds a component with)
 * @return {Array<object>}
 */
export function frameSolids(compiled, state, execution = null, props = null, catalog = null) {
    const solids = [];
    for (const component of compiled.layout.components) {
        if (component.type === 'floor' || !vec3(component.position) || !vec3(component.size)) continue;
        const moving = component.type !== 'wall' && state.objects[component.id];
        const matrix = moving ? new THREE.Matrix4().fromArray(state.objects[component.id].world) : placement(component.position, component.heading_deg);
        const [sx, sy, sz] = component.size;
        const ref = component.type === 'wall' ? component.id : `object:${component.id}`;
        solids.push(box(ref, ref, matrix, [-sx / 2, 0, -sz / 2], [sx / 2, sy, sz / 2], componentAt(component, state, props, catalog, compiled.layout).parts));
    }
    if (state.vehicle.visible !== false) {
        for (const part of compiled.parts.values()) {
            const partState = state.parts[part.id];
            if (!partState || !partState.visible) continue;
            const matrix = new THREE.Matrix4().fromArray(partState.world).multiply(part.restInv);
            const meshes = vehicleMeshes(compiled, part.id, partState.variant);
            const solid = box(`part:${part.id}`, 'vehicle', matrix, part.boxVehicle.min, part.boxVehicle.max, meshes);
            solids.push(meshes.length > 0 ? { ...solid, meshes } : solid);
        }
    }
    for (const ref of toolRefs(state, execution)) {
        const tool = toolAt(compiled, state, ref, execution, props);
        if (tool) solids.push(box(ref, ref, tool.matrix, tool.min, tool.max, tool.parts));
    }
    for (const [id, pose] of Object.entries(state.characters)) {
        if (!pose.visible) continue;
        const h = finite(pose.height_m) ? pose.height_m : 1.75;
        const j = pose.joints || {};
        const at = (name) => (pose.bones && pose.bones[name] ? pose.bones[name].slice(12, 15) : null);
        const head = pose.bones && pose.bones.head ? new THREE.Vector3(0, 0.065 * h, 0).applyMatrix4(new THREE.Matrix4().fromArray(pose.bones.head)).toArray() : null;
        const forearm = 0.025 * h;
        const cuff = (elbow, wrist) => (vec3(elbow) && vec3(wrist) ? pointToward(wrist, elbow, forearm) : null);
        const segments = [
            ...trunkCapsules(pose, h),
            [head, head, 0.062 * h, 'head'],
            [j.shoulder_l, j.elbow_l, 0.03 * h, 'arm_l'], [j.elbow_l, cuff(j.elbow_l, j.wrist_l), forearm, 'arm_l'], [j.wrist_l, j.wrist_l, 0.045 * h, 'hand_l'],
            [j.shoulder_r, j.elbow_r, 0.03 * h, 'arm_r'], [j.elbow_r, cuff(j.elbow_r, j.wrist_r), forearm, 'arm_r'], [j.wrist_r, j.wrist_r, 0.045 * h, 'hand_r'],
            [j.hip_l, j.knee_l, 0.045 * h, 'leg_l'], [j.knee_l, j.ankle_l, 0.035 * h, 'leg_l'], [j.ankle_l, j.ankle_l, 0.04 * h, 'foot_l'],
            [j.hip_r, j.knee_r, 0.045 * h, 'leg_r'], [j.knee_r, j.ankle_r, 0.035 * h, 'leg_r'], [j.ankle_r, j.ankle_r, 0.04 * h, 'foot_r'],
        ];
        for (const key of ['hand_l', 'hand_r']) {
            const hands = state.execution && state.execution.hands ? state.execution.hands : {};
            const shape = handCapsules(pose, key, hands[`${id}.${key}`] ?? null, state.execution ? state.execution.hand_profile ?? null : null);
            if (shape) segments.splice(segments.findIndex((row) => row[3] === key), 1, ...shape.map((capsule) => [...capsule, key]));
        }
        for (const [a, b, r, part] of segments) {
            if (vec3(a) && vec3(b)) solids.push({ kind: 'capsule', ref: `character:${id}`, owner: `character:${id}`, part, a, b, r });
        }
    }
    return solids;
}

/**
 * Squared distance from a point to a segment.
 * @param {number[]} p
 * @param {number[]} a
 * @param {number[]} b
 * @return {number}
 */
function pointSegmentDistanceSq(p, a, b) {
    const ab = [b[0] - a[0], b[1] - a[1], b[2] - a[2]];
    const ap = [p[0] - a[0], p[1] - a[1], p[2] - a[2]];
    const len = ab[0] * ab[0] + ab[1] * ab[1] + ab[2] * ab[2];
    const u = len < EPS ? 0 : Math.min(1, Math.max(0, (ap[0] * ab[0] + ap[1] * ab[1] + ap[2] * ab[2]) / len));
    const d = [ap[0] - ab[0] * u, ap[1] - ab[1] * u, ap[2] - ab[2] * u];
    return d[0] * d[0] + d[1] * d[1] + d[2] * d[2];
}

/**
 * Squared distance between two segments (closest points, clamped to both).
 * @param {number[]} p1
 * @param {number[]} q1
 * @param {number[]} p2
 * @param {number[]} q2
 * @return {number}
 */
export function segmentDistanceSq(p1, q1, p2, q2) {
    const d1 = [q1[0] - p1[0], q1[1] - p1[1], q1[2] - p1[2]];
    const d2 = [q2[0] - p2[0], q2[1] - p2[1], q2[2] - p2[2]];
    const r = [p1[0] - p2[0], p1[1] - p2[1], p1[2] - p2[2]];
    const dot = (u, v) => u[0] * v[0] + u[1] * v[1] + u[2] * v[2];
    const a = dot(d1, d1);
    const e = dot(d2, d2);
    const f = dot(d2, r);
    let s;
    let t;
    if (a <= EPS && e <= EPS) return dot(r, r);
    if (a <= EPS) {
        s = 0;
        t = Math.min(1, Math.max(0, f / e));
    } else {
        const c = dot(d1, r);
        if (e <= EPS) {
            t = 0;
            s = Math.min(1, Math.max(0, -c / a));
        } else {
            const b = dot(d1, d2);
            const denom = a * e - b * b;
            s = denom > EPS ? Math.min(1, Math.max(0, (b * f - c * e) / denom)) : 0;
            t = (b * s + f) / e;
            if (t < 0) {
                t = 0;
                s = Math.min(1, Math.max(0, -c / a));
            } else if (t > 1) {
                t = 1;
                s = Math.min(1, Math.max(0, (b - c) / a));
            }
        }
    }
    const c1 = [p1[0] + d1[0] * s, p1[1] + d1[1] * s, p1[2] + d1[2] * s];
    const c2 = [p2[0] + d2[0] * t, p2[1] + d2[1] * t, p2[2] + d2[2] * t];
    const d = [c1[0] - c2[0], c1[1] - c2[1], c1[2] - c2[2]];
    return dot(d, d);
}

/**
 * How far a point stands outside a solid, in metres (negative inside: minus the depth to its nearest face, or for a
 * capsule its distance to the axis minus the radius).
 * @param {number[]} point
 * @param {object} solid
 * @return {number}
 */
export function solidMargin(point, solid) {
    if (solid.kind === 'capsule') return Math.sqrt(pointSegmentDistanceSq(point, solid.a, solid.b)) - solid.r;
    const local = new THREE.Vector3(...point).applyMatrix4(solid.inverse).toArray();
    const inside = local.every((value, k) => value > solid.min[k] && value < solid.max[k]);
    const scales = [0, 1, 2].map((k) => new THREE.Vector3().setFromMatrixColumn(solid.matrix, k).length());
    if (inside) return -Math.min(...local.map((value, k) => Math.min(value - solid.min[k], solid.max[k] - value) * scales[k]));
    const nearest = new THREE.Vector3(...local.map((value, k) => Math.min(solid.max[k], Math.max(solid.min[k], value)))).applyMatrix4(solid.matrix);
    return nearest.distanceTo(new THREE.Vector3(...point));
}

/**
 * Whether a solid holds a point.
 * @param {number[]} point
 * @param {object} solid
 * @return {boolean}
 */
export function solidContains(point, solid) {
    if (solid.kind === 'capsule') return pointSegmentDistanceSq(point, solid.a, solid.b) < solid.r * solid.r;
    return insideBox(placed(solid.inverse, point), solid);
}

/**
 * @param {number[]} local a point in the frame of a box
 * @param {{min:number[], max:number[]}} b
 * @return {boolean} whether the box holds it (open box)
 */
function insideBox(local, b) {
    return local[0] > b.min[0] && local[0] < b.max[0] && local[1] > b.min[1] && local[1] < b.max[1] && local[2] > b.min[2] && local[2] < b.max[2];
}

/**
 * Whether a solid holds a point of what is built: one of its parts when it has some (the bounds of the parts first),
 * else its box or capsule.
 * @param {number[]} point
 * @param {object} solid
 * @return {boolean}
 */
export function solidHolds(point, solid) {
    if (Array.isArray(solid.meshes)) return false;
    if (solid.kind !== 'box' || !Array.isArray(solid.parts)) return solidContains(point, solid);
    const local = placed(solid.inverse, point);
    return insideBox(local, solid.bounds) && solid.parts.some((part) => insideBox(local, part));
}

/** @var {number} how much larger than the solid the ball round it is drawn, in metres: more than the rounding of its corners */
const BALL_SLACK_M = 0.001;

/** @var {WeakMap<object, {centre:number[], radius:number}>} the ball round each solid (ballOf()) */
const BALLS = new WeakMap();

/**
 * @param {object} solid
 * @return {{centre:number[], radius:number}} a ball in the world that holds the whole solid; without end for a box whose bounds or place cannot be read
 */
function ballOf(solid) {
    if (BALLS.has(solid)) return BALLS.get(solid);
    let ball = null;
    if (solid.kind === 'capsule') {
        ball = { centre: [0, 1, 2].map((k) => (solid.a[k] + solid.b[k]) / 2), radius: Math.hypot(...[0, 1, 2].map((k) => solid.a[k] - solid.b[k])) / 2 + solid.r };
    } else {
        const { min, max } = Array.isArray(solid.parts) ? solid.bounds : solid;
        const matrix = solid.inverse.clone().invert();
        const centre = placed(matrix, [0, 1, 2].map((k) => (min[k] + max[k]) / 2));
        const corners = [0, 1, 2, 3, 4, 5, 6, 7].map((n) => placed(matrix, [n & 1 ? max[0] : min[0], n & 2 ? max[1] : min[1], n & 4 ? max[2] : min[2]]));
        ball = { centre, radius: Math.max(...corners.map((corner) => Math.hypot(...[0, 1, 2].map((k) => corner[k] - centre[k])))) };
    }
    if (![...ball.centre, ball.radius].every(Number.isFinite)) ball = { centre: [0, 0, 0], radius: Infinity };
    ball.radius += BALL_SLACK_M;
    BALLS.set(solid, ball);
    return ball;
}

/**
 * @param {Array<number[]>} points
 * @return {{centre:number[], radius:number}} a ball that holds the points
 */
function ballRound(points) {
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const point of points) {
        for (let k = 0; k < 3; k++) {
            if (point[k] < min[k]) min[k] = point[k];
            if (point[k] > max[k]) max[k] = point[k];
        }
    }
    return { centre: [0, 1, 2].map((k) => (min[k] + max[k]) / 2), radius: points.length > 0 ? Math.hypot(...[0, 1, 2].map((k) => max[k] - min[k])) / 2 + BALL_SLACK_M : 0 };
}

/**
 * Whether no sight line from the camera to a place can meet a solid: the ball round it lies off the way to the middle of the
 * place by more than the two balls together. Only what it lets through is judged on the solid itself (solidEntry(),
 * solidHolds()), so it settles no reading, it saves the ones that cannot meet anything.
 * @param {number[]} camera
 * @param {number[]} centre the middle of the place, or the one point looked at
 * @param {object} solid
 * @param {number} radius the ball that holds the points of the place (ballRound()), 0 for one point
 * @return {boolean}
 */
function sightMisses(camera, centre, solid, radius = 0) {
    const ball = ballOf(solid);
    const dx = centre[0] - camera[0], dy = centre[1] - camera[1], dz = centre[2] - camera[2];
    const mx = ball.centre[0] - camera[0], my = ball.centre[1] - camera[1], mz = ball.centre[2] - camera[2];
    const length = dx * dx + dy * dy + dz * dz;
    const share = length > 0 ? Math.min(1, Math.max(0, (dx * mx + dy * my + dz * mz) / length)) : 0;
    const x = mx - dx * share, y = my - dy * share, z = mz - dz * share;
    const reach = ball.radius + radius;
    return x * x + y * y + z * z > reach * reach;
}

/**
 * Where a segment given in the frame of a box (from, from + dir) enters the box before its end (slab test).
 * @param {number[]} from
 * @param {number[]} dir
 * @param {{min:number[], max:number[]}} b
 * @return {number|null} the fraction of the segment at which it enters, null when it misses
 */
function slabEntry(from, dir, b) {
    let t0 = 0;
    let t1 = 1 - 1e-6;
    for (let k = 0; k < 3; k++) {
        if (Math.abs(dir[k]) < EPS) {
            if (from[k] < b.min[k] || from[k] > b.max[k]) return null;
            continue;
        }
        let near = (b.min[k] - from[k]) / dir[k];
        let far = (b.max[k] - from[k]) / dir[k];
        if (near > far) [near, far] = [far, near];
        t0 = Math.max(t0, near);
        t1 = Math.min(t1, far);
        if (t0 > t1) return null;
    }
    return t0;
}

/** @var {number} metres short of its end a sight line stops on a mesh: a point on the surface of a mesh is not hidden by that surface */
export const SURFACE_TOLERANCE_M = 0.001;

/** @var {number} metres short of its end a sight line stops on a mesh of the subject itself when occlusion() judges its far side: a point sampled on a triangle of the subject lies on it up to float error only, so a surface of the subject the sight line crosses farther than this from the point hides it (a lens a tenth of its radius inside its housing, seen from behind the housing at a grazing angle), where SURFACE_TOLERANCE_M would let it through */
export const SELF_SURFACE_TOLERANCE_M = 0.0001;

/** @var {number} the triangles of a leaf of a triangle tree */
const TREE_LEAF = 8;

/** @var {WeakMap<object, {coords:Float64Array, order:number[], root:object|null}>} the triangle tree of a geometry */
const TRIANGLE_TREES = new WeakMap();

/**
 * The triangle tree of a geometry (in its own frame): the corners of every triangle, and a tree of boxes over them, each
 * node split at the median of the centres of its triangles along its longest side, TREE_LEAF triangles or fewer a leaf.
 * Built once per geometry.
 * @param {THREE.BufferGeometry} geometry
 * @return {{coords:Float64Array, order:number[], root:object|null}}
 */
function triangleTree(geometry) {
    if (TRIANGLE_TREES.has(geometry)) return TRIANGLE_TREES.get(geometry);
    const position = geometry.attributes.position;
    const index = geometry.index;
    const count = Math.floor((index ? index.count : position.count) / 3);
    const coords = new Float64Array(count * 9);
    for (let i = 0; i < count; i++) {
        for (let j = 0; j < 3; j++) {
            const vertex = index ? index.getX(i * 3 + j) : i * 3 + j;
            coords[i * 9 + j * 3] = position.getX(vertex);
            coords[i * 9 + j * 3 + 1] = position.getY(vertex);
            coords[i * 9 + j * 3 + 2] = position.getZ(vertex);
        }
    }
    const order = Array.from({ length: count }, (_, i) => i);
    const centre = (i, k) => (coords[i * 9 + k] + coords[i * 9 + 3 + k] + coords[i * 9 + 6 + k]) / 3;
    const build = (start, end) => {
        const min = [Infinity, Infinity, Infinity];
        const max = [-Infinity, -Infinity, -Infinity];
        for (let n = start; n < end; n++) {
            for (let j = 0; j < 3; j++) {
                for (let k = 0; k < 3; k++) {
                    const value = coords[order[n] * 9 + j * 3 + k];
                    if (value < min[k]) min[k] = value;
                    if (value > max[k]) max[k] = value;
                }
            }
        }
        if (end - start <= TREE_LEAF) return { min, max, start, end };
        const sides = [0, 1, 2].map((k) => max[k] - min[k]);
        const axis = sides.indexOf(Math.max(...sides));
        const sorted = order.slice(start, end).sort((a, b) => centre(a, axis) - centre(b, axis) || a - b);
        for (let n = 0; n < sorted.length; n++) order[start + n] = sorted[n];
        const middle = (start + end) >> 1;
        return { min, max, left: build(start, middle), right: build(middle, end) };
    };
    const tree = { coords, order, root: count > 0 ? build(0, count) : null };
    TRIANGLE_TREES.set(geometry, tree);
    return tree;
}

/**
 * Where the ray origin + t * direction enters a box for some t in [near, far] (slab test).
 * @param {number[]} origin
 * @param {number[]} direction
 * @param {{min:number[], max:number[]}} b
 * @param {number} near
 * @param {number} far
 * @return {number} the t it enters at (near when it starts inside), Infinity when it misses
 */
function rayBoxEntry(origin, direction, b, near, far) {
    let t0 = near;
    let t1 = far;
    const { min, max } = b;
    for (let k = 0; k < 3; k++) {
        const along = direction[k], start = origin[k];
        if (Math.abs(along) < EPS) {
            if (start < min[k] || start > max[k]) return Infinity;
            continue;
        }
        const a = (min[k] - start) / along, c = (max[k] - start) / along;
        const enter = a > c ? c : a, leave = a > c ? a : c;
        if (enter > t0) t0 = enter;
        if (leave < t1) t1 = leave;
        if (t0 > t1) return Infinity;
    }
    return t0;
}

/**
 * Where the ray origin + t * direction meets a triangle of a tree (either side) for some t in (near, far)
 * (Möller–Trumbore), on numbers alone: it runs once per triangle of every leaf a ray reaches.
 * @param {Float64Array} c the corners of the triangles
 * @param {number} at the offset of the triangle in c
 * @param {number[]} origin
 * @param {number[]} direction
 * @param {number} near
 * @param {number} far
 * @return {number|null} t, null when it misses
 */
function rayTriangle(c, at, origin, direction, near, far) {
    const ax = c[at], ay = c[at + 1], az = c[at + 2];
    const dx = direction[0], dy = direction[1], dz = direction[2];
    const ux = c[at + 3] - ax, uy = c[at + 4] - ay, uz = c[at + 5] - az;
    const vx = c[at + 6] - ax, vy = c[at + 7] - ay, vz = c[at + 8] - az;
    const px = dy * vz - dz * vy, py = dz * vx - dx * vz, pz = dx * vy - dy * vx;
    const det = ux * px + uy * py + uz * pz;
    if (Math.abs(det) < 1e-15) return null;
    const inverse = 1 / det;
    const sx = origin[0] - ax, sy = origin[1] - ay, sz = origin[2] - az;
    const u = (sx * px + sy * py + sz * pz) * inverse;
    if (u < 0 || u > 1) return null;
    const qx = sy * uz - sz * uy, qy = sz * ux - sx * uz, qz = sx * uy - sy * ux;
    const v = (dx * qx + dy * qy + dz * qz) * inverse;
    if (v < 0 || u + v > 1) return null;
    const t = (vx * qx + vy * qy + vz * qz) * inverse;
    return t > near && t < far ? t : null;
}

/**
 * Where the segment from, from + dir (in the frame of the solid a mesh belongs to) first crosses a triangle of the mesh
 * short of a tolerance before its end (SURFACE_TOLERANCE_M unless told).
 * @param {number[]} from
 * @param {number[]} dir
 * @param {{geometry:THREE.BufferGeometry, inverse:THREE.Matrix4}} mesh
 * @param {number} tolerance metres short of the end
 * @param {boolean} any whether the first crossing found answers (the caller only asks whether there is one)
 * @return {number|null} the fraction of the segment, null when it misses
 */
function meshEntry(from, dir, mesh, tolerance = SURFACE_TOLERANCE_M, any = false) {
    const tree = triangleTree(mesh.geometry);
    if (!tree.root) return null;
    const length = Math.hypot(dir[0], dir[1], dir[2]);
    if (length < EPS) return null;
    const origin = placed(mesh.inverse, from);
    const end = placed(mesh.inverse, [from[0] + dir[0], from[1] + dir[1], from[2] + dir[2]]);
    const direction = [end[0] - origin[0], end[1] - origin[1], end[2] - origin[2]];
    let far = 1 - Math.max(1e-6, tolerance / length);
    let nearest = null;
    if (rayBoxEntry(origin, direction, tree.root, 0, far) === Infinity) return null;
    // Nearer child first, a node entered beyond the nearest triangle met so far skipped: the nearest crossing either way.
    const nodes = [tree.root];
    const entries = [0];
    while (nodes.length > 0) {
        const node = nodes.pop();
        if (entries.pop() > far) continue;
        if (node.left) {
            const left = rayBoxEntry(origin, direction, node.left, 0, far);
            const right = rayBoxEntry(origin, direction, node.right, 0, far);
            if (left <= right) {
                if (right !== Infinity) { nodes.push(node.right); entries.push(right); }
                if (left !== Infinity) { nodes.push(node.left); entries.push(left); }
            } else {
                if (left !== Infinity) { nodes.push(node.left); entries.push(left); }
                nodes.push(node.right); entries.push(right);
            }
            continue;
        }
        for (let n = node.start; n < node.end; n++) {
            const t = rayTriangle(tree.coords, tree.order[n] * 9, origin, direction, 1e-9, far);
            if (t !== null) {
                if (any) return t;
                nearest = t;
                far = t;
            }
        }
    }
    return nearest;
}

/**
 * Where the segment from a to b first enters a box before it reaches b, in the frame of the box: for a box with parts,
 * the bounds of the parts first, then each part; for a box with meshes (a part of the vehicle), the bounds, then the
 * box of each mesh, then its triangles (short of the tolerance before b).
 * @param {number[]} a
 * @param {number[]} b
 * @param {object} solid box
 * @param {number} tolerance metres short of b a triangle may stand on the segment and not count (SURFACE_TOLERANCE_M unless told)
 * @param {boolean} any whether any crossing of a mesh answers, not the first along the segment (the caller only asks whether there is one)
 * @return {number|null} the fraction of the segment, null when it misses
 */
function boxEntry(a, b, solid, tolerance = SURFACE_TOLERANCE_M, any = false) {
    const from = placed(solid.inverse, a);
    const to = placed(solid.inverse, b);
    const dir = [to[0] - from[0], to[1] - from[1], to[2] - from[2]];
    if (!Array.isArray(solid.parts)) return slabEntry(from, dir, solid);
    if (slabEntry(from, dir, solid.bounds) === null) return null;
    // The least fraction over the meshes or the parts (any: 0 at the first crossing of a mesh), no array per sight line.
    let first = null;
    if (Array.isArray(solid.meshes)) {
        for (const mesh of solid.meshes) {
            const at = slabEntry(from, dir, mesh) === null ? null : meshEntry(from, dir, mesh, tolerance, any);
            if (at === null) continue;
            if (any) return 0;
            if (first === null || at < first) first = at;
        }
        return first;
    }
    for (const part of solid.parts) {
        const at = slabEntry(from, dir, part);
        if (at !== null && (first === null || at < first)) first = at;
    }
    return first;
}

/**
 * Where a solid first stands on the sight line from the camera to a point (a point the solid holds is not judged
 * against it, unless it is told to be enclosed and the solid is the body of a person: what a hand closes round is not
 * seen). A solid with parts blocks the sight line only where one of its parts stands (its bounds are a first
 * filter only): a ray passing between the legs of a table or beside the column of a machine reaches the point. A
 * capsule is met where the sight line comes closest to its axis.
 * @param {number[]} camera
 * @param {number[]} point
 * @param {object} solid
 * @param {boolean} enclosed whether a capsule that holds the point hides it
 * @return {number|null} the fraction of the sight line, null when the solid does not block it
 */
export function solidEntry(camera, point, solid, enclosed = false) {
    if (sightMisses(camera, point, solid)) return null;
    if (!(enclosed && solid.kind !== 'box') && solidHolds(point, solid)) return null;
    if (solid.kind === 'box') return boxEntry(camera, point, solid);
    if (segmentDistanceSq(camera, point, solid.a, solid.b) >= solid.r * solid.r) return null;
    const sight = [0, 1, 2].map((k) => point[k] - camera[k]);
    const middle = [0, 1, 2].map((k) => (solid.a[k] + solid.b[k]) / 2 - camera[k]);
    const length = sight[0] * sight[0] + sight[1] * sight[1] + sight[2] * sight[2];
    return length > EPS ? Math.min(1, Math.max(0, (sight[0] * middle[0] + sight[1] * middle[1] + sight[2] * middle[2]) / length)) : 0;
}

/**
 * Whether a solid stands between the camera and a point (see solidEntry).
 * @param {number[]} camera
 * @param {number[]} point
 * @param {object} solid
 * @return {boolean}
 */
export function solidBlocks(camera, point, solid) {
    return solidEntry(camera, point, solid) !== null;
}

/**
 * A projector of world points for a camera state: in front of the camera or not, and frame fractions (y from the top).
 * @param {object} cameraState
 * @param {number} aspect
 * @return {function(number[]): {front:boolean, x:number, y:number}}
 */
export function projector(cameraState, aspect) {
    const camera = cameraFromState(cameraState, aspect);
    const view = camera.matrixWorldInverse;
    const projection = camera.projectionMatrix;
    const p = new THREE.Vector3();
    return (point) => {
        p.fromArray(point).applyMatrix4(view);
        if (p.z >= -camera.near) return { front: false, x: NaN, y: NaN };
        p.applyMatrix4(projection);
        return { front: true, x: (p.x + 1) / 2, y: (1 - p.y) / 2 };
    };
}

/**
 * The points of a list in frame, and the screen box of those in front of the camera clamped to the frame.
 * @param {Array<number[]>} points
 * @param {function(number[]): object} project
 * @return {{inFrame:Array<number[]>, rect:{x0:number, y0:number, x1:number, y1:number}|null}}
 */
function framed(points, project) {
    const inFrame = [];
    let rect = null;
    for (const point of points) {
        const at = project(point);
        if (!at.front) continue;
        const x = Math.min(1, Math.max(0, at.x));
        const y = Math.min(1, Math.max(0, at.y));
        rect = rect ? { x0: Math.min(rect.x0, x), y0: Math.min(rect.y0, y), x1: Math.max(rect.x1, x), y1: Math.max(rect.y1, y) } : { x0: x, y0: y, x1: x, y1: y };
        if (at.x >= 0 && at.x <= 1 && at.y >= 0 && at.y <= 1) inFrame.push(point);
    }
    return { inFrame, rect };
}

/** @var {number} how many samples along each side of its cube a touch is read on (contactElements()): the fingers that hold a tool stand a few millimetres beside its tip, between the centre and the corners of that cube */
export const TOUCH_SAMPLES = 5;

/**
 * Sample points of a small cube around a point: its centre and corners, or a grid through it.
 * @param {number[]} centre
 * @param {number} side
 * @param {number} count how many samples of the grid along each side; 2 for the centre and the corners
 * @return {Array<number[]>}
 */
function cubePoints(centre, side, count = 2) {
    const h = side / 2;
    if (count > 2) {
        const steps = Array.from({ length: count }, (_, k) => -h + (side * k) / (count - 1));
        return steps.flatMap((x) => steps.flatMap((y) => steps.map((z) => [centre[0] + x, centre[1] + y, centre[2] + z])));
    }
    const points = [centre];
    for (const x of [-h, h]) for (const y of [-h, h]) for (const z of [-h, h]) points.push([centre[0] + x, centre[1] + y, centre[2] + z]);
    return points;
}

/**
 * The trunk of a person as capsules, in shares of the height: the outline of the bodies the frames show (character-skin.js)
 * without the limbs, the waist one column from the pelvis to the chest, the chest one on each side of it, the neck one
 * more. Each end is [bone, to the left, up, ahead] in the frame of that bone; the ones of the chest stand for the left side.
 * @var {Object<string, {from:Array, to:Array, radius:number, sides?:number[]}>}
 */
export const TRUNK = Object.freeze({
    waist: { from: ['pelvis', 0, 0, 0.013], to: ['chest', 0, 0, 0.035], radius: 0.08 },
    chest: { from: ['chest', 0.045, 0.04, 0.045], to: ['chest', 0.055, 0.085, 0.045], radius: 0.075, sides: [1, -1] },
    neck: { from: ['chest', 0, 0.12, 0.03], to: ['head', 0, 0, 0], radius: 0.038 },
});

/**
 * @param {object} pose a person of the state, with the world matrices of its solved bones
 * @param {number} h the height of the person in metres
 * @return {Array<[number[]|null, number[]|null, number, string]>} TRUNK where the pose puts it; an end on a bone the pose lacks is null
 */
function trunkCapsules(pose, h) {
    const bones = new Map(['pelvis', 'chest', 'head'].map((name) => [name, pose.bones && pose.bones[name] ? new THREE.Matrix4().fromArray(pose.bones[name]) : null]));
    const at = ([bone, left, up, ahead], side) => (bones.get(bone) ? new THREE.Vector3(side * left, up, ahead).multiplyScalar(h).applyMatrix4(bones.get(bone)).toArray() : null);
    return Object.values(TRUNK).flatMap(({ from, to, radius, sides = [1] }) => sides.map((side) => [at(from, side), at(to, side), radius * h, 'torso']));
}

/** @var {number[]} where along the palm from the wrist the points of a hand lie, as shares of its length (handPoints()) */
export const HAND_POINTS_ALONG = [0.25, 0.5, 0.9];

/** @var {number[]} where across the palm the points of a hand lie, as shares of its width about its middle (handPoints()) */
export const HAND_POINTS_ACROSS = [-1 / 3, 0, 1 / 3];

/**
 * @param {object} hand handDimensions()
 * @param {number} along how far from the wrist toward the knuckles, in metres
 * @param {number} across how far from the middle of the palm toward the thumb
 * @return {number[]} how far the skin of the back and of the front of the palm stand off the hand bone there, toward the palm: between the cuts of palm_rows
 */
function palmCut(hand, along, across) {
    const between = (rows, at, value) => {
        const k = Math.max(0, Math.min(rows.length - 2, rows.findIndex((row) => row[0] > at) - 1 + (rows.every((row) => row[0] <= at) ? rows.length : 0)));
        const share = Math.max(0, Math.min(1, (at - rows[k][0]) / (rows[k + 1][0] - rows[k][0])));
        const [a, b] = [value(rows[k]), value(rows[k + 1])];
        return a.map((item, i) => item + share * (b[i] - item));
    };
    return between(hand.palm_rows, along, ([, row]) => between(row, across, (cut) => cut.slice(1)));
}

/**
 * @param {object} pose a person of the state, with the world matrices of its solved bones
 * @param {string} effector
 * @param {{grip?:string|null, weight?:number, from?:string|null, hold?:object|null}|null} grip the grip of the hand in
 * state.execution.hands (the rest grip when the execution names none)
 * @param {string|null} handProfile state.execution.hand_profile
 * @return {{bone:THREE.Matrix4, dims:{height:number}, posed:object}|null} a hand closed by handPose() with the grip, its
 * weight and the profile the render closes it with (handGripProfile, then holdProfile of a fitted hold); null for another
 * effector or a pose without that bone
 */
function posedHand(pose, effector, grip = null, handProfile = null) {
    const bone = /^hand_[lr]$/.test(effector) && pose.bones ? pose.bones[effector] : null;
    if (!Array.isArray(bone) || bone.length !== 16) return null;
    const dims = { height: finite(pose.height_m) ? pose.height_m : 1.75 };
    const profile = { ...(handGripProfile(handProfile) || {}), ...(grip && grip.hold ? holdProfile(grip.hold, effector) || {} : {}) };
    const posed = handPose(bone, effector, dims, grip ? grip.grip ?? REST_GRIP : REST_GRIP, grip ? grip.weight ?? 1 : 1, grip ? grip.from || REST_GRIP : REST_GRIP, Object.keys(profile).length ? profile : null);
    return { bone: new THREE.Matrix4().fromArray(bone), dims, posed };
}

/**
 * @param {object} pose
 * @param {string} effector
 * @param {object|null} grip
 * @param {string|null} handProfile
 * @return {number[][]|null} for a hand, the samples of the skin the frames show (HAND_SKIN) where posedHand() puts them, each with the unit normal of the skin there and the area it stands for, in square metres
 */
function handSkin(pose, effector, grip = null, handProfile = null) {
    const hand = posedHand(pose, effector, grip, handProfile);
    if (!hand) return null;
    const side = effector === 'hand_l' ? -1 : 1;
    const { height } = hand.dims;
    return Object.entries(HAND_SKIN).flatMap(([name, rows]) => {
        const [finger, joint] = name.split('_');
        const frame = finger === 'hand' ? hand.bone : new THREE.Matrix4().fromArray(hand.posed.joints[finger][Number(joint)]);
        return rows.map(([x, y, z, nx, ny, nz, area]) => [
            ...new THREE.Vector3(side * x, y, z).multiplyScalar(height / 1e4).applyMatrix4(frame).toArray(),
            ...new THREE.Vector3(side * nx, ny, nz).transformDirection(frame).toArray(),
            (area * height * height) / 1e6,
        ]);
    });
}

/**
 * @param {number[][]} points handPoints()
 * @return {Array<[number[], number[], number]>} every segment of every finger as a capsule [from, to, radius]
 */
function fingerCapsules(points) {
    const joints = points.slice(HAND_POINTS_ALONG.length * HAND_POINTS_ACROSS.length);
    const perFinger = joints.length / FINGERS.length;
    return joints.flatMap((joint, k) => (k % perFinger < perFinger - 1 ? [[joint.slice(0, 3), joints[k + 1].slice(0, 3), joint[3]]] : []));
}

/**
 * @param {object} pose
 * @param {string} effector
 * @param {object|null} grip
 * @param {string|null} handProfile
 * @return {number[][]|null} for a hand, the points through the body of the hand the frames show: the palm of hand-rig.js
 * handDimensions() from the wrist along the bone, midway between the skin of the palm and of the back (HAND_POINTS_ALONG x
 * HAND_POINTS_ACROSS), then the three joints and the tip of each finger, through the middle of its flesh, where posedHand() puts them; not a box about the wrist the hand
 * reaches out of; each followed by how far the skin lies from it in metres (half of what the palm is thick, the radius
 * of the finger); null for another effector or a pose without that bone
 */
function handPoints(pose, effector, grip = null, handProfile = null) {
    const held = posedHand(pose, effector, grip, handProfile);
    if (!held) return null;
    const { bone: matrix, posed } = held;
    const hand = handDimensions(held.dims);
    const points = [];
    const inward = effector === 'hand_l' ? -1 : 1;
    for (const along of HAND_POINTS_ALONG) for (const across of HAND_POINTS_ACROSS) {
        const [back, front] = palmCut(hand, along * hand.palm_length, across * hand.palm_width);
        points.push([...new THREE.Vector3((inward * (back + front)) / 2, -along * hand.palm_length, across * hand.palm_width).applyMatrix4(matrix).toArray(), (front - back) / 2]);
    }
    for (const finger of FINGERS) {
        const { flesh } = hand.fingers[finger];
        const last = flesh.length - 1;
        const over = (joint, at, k) => [...[0, 1, 2].map((axis) => at[axis] + inward * flesh[k][0] * joint[axis]), flesh[k][1]];
        posed.joints[finger].forEach((joint, k) => points.push(over(joint, joint.slice(12, 15), k)));
        points.push(over(posed.joints[finger][last], posed.tips[finger], last));
    }
    return points;
}

/**
 * @param {object} pose
 * @param {string} effector hand_l or hand_r
 * @param {object|null} grip
 * @param {string|null} handProfile
 * @return {Array<[number[], number[], number]>|null} the body of a hand as capsules [from, to, radius] through handPoints(): the palm from the wrist at each of HAND_POINTS_ACROSS, then every segment of every finger
 */
function handCapsules(pose, effector, grip = null, handProfile = null) {
    const points = handPoints(pose, effector, grip, handProfile);
    if (!points) return null;
    const across = HAND_POINTS_ACROSS.length;
    const palm = points.slice(0, HAND_POINTS_ALONG.length * across);
    const [near, far] = [HAND_POINTS_ALONG[0], HAND_POINTS_ALONG[HAND_POINTS_ALONG.length - 1]];
    const capsules = [];
    for (let k = 0; k < across; k++) {
        const end = palm[palm.length - across + k];
        capsules.push([[0, 1, 2].map((axis) => palm[k][axis] - (near / (far - near)) * (end[axis] - palm[k][axis])), end.slice(0, 3), palm[k][3]]);
    }
    return [...capsules, ...fingerCapsules(points)];
}

/** @var {number} the samples on the faces of the parts of a prop (faceSamples()): more of them read the same against the picture of the ID pass */
export const PROP_SURFACE_POINTS = 256;

/** @var {number} how far inside its face a sample of a prop lies, as a share of the side of its box: a prop that stands on another box is not read as let into it */
const FACE_INSET = 1e-6;

/**
 * The samples of a prop on the faces of the boxes of its parts, spread by area as surfaceSamples() spreads them over
 * triangles, none inside another of its parts.
 * @param {Array<{min:number[], max:number[]}>} parts in the local frame
 * @return {Array<number[]>} each a point followed by the unit normal of its face
 */
export function faceSamples(parts) {
    const faces = [];
    let total = 0;
    for (const part of parts) for (let axis = 0; axis < 3; axis++) for (const side of [-1, 1]) {
        const [u, v] = [(axis + 1) % 3, (axis + 2) % 3];
        const area = (part.max[u] - part.min[u]) * (part.max[v] - part.min[v]);
        if (!(area > 0)) continue;
        total += area;
        faces.push({ until: total, area, part, axis, side, u, v });
    }
    const samples = [];
    let at = 0;
    for (let k = 0; k < PROP_SURFACE_POINTS && faces.length > 0; k++) {
        const goal = ((k + 0.5) / PROP_SURFACE_POINTS) * total;
        while (at < faces.length - 1 && faces[at].until < goal) at++;
        const { until, area, part, axis, side, u, v } = faces[at];
        const along = (cell, share) => part.min[cell] + Math.min(1 - FACE_INSET, Math.max(FACE_INSET, share)) * (part.max[cell] - part.min[cell]);
        const sample = [0, 0, 0, 0, 0, 0];
        sample[axis] = along(axis, side > 0 ? 1 : 0);
        sample[u] = along(u, 1 - (until - goal) / area);
        sample[v] = along(v, (k * SAMPLE_TURN) % 1);
        sample[axis + 3] = side;
        if (!parts.some((other) => other !== part && insideBox(sample.slice(0, 3), other))) samples.push(sample);
    }
    return samples;
}

/** @var {number} the cells per side of the grid over the bounds of a geometry of boxes whose centres inside a box sample it (geometryPoints()) */
export const GEOMETRY_GRID = 4;

/** @var {WeakMap<object, Array<number[]>>} the local sample points of a geometry of boxes, by its list of boxes */
const GEOMETRY_POINTS = new WeakMap();

/**
 * The sample points of a geometry of boxes (the meshes of a component of the set), in world space:
 * the centre of every cell of a GEOMETRY_GRID grid over their bounds that one of the boxes holds, and the centre of
 * every box, so that no box is left without a point. The points lie on what is built — never in the air between its
 * parts, as points of its bounds would — and spread over it by volume.
 * @param {Array<{min:number[], max:number[]}>} parts in the local frame
 * @param {THREE.Matrix4} matrix world from the local frame
 * @return {Array<number[]>}
 */
export function geometryPoints(parts, matrix) {
    if (!GEOMETRY_POINTS.has(parts)) {
        const bounds = boundsOf(parts);
        const local = [];
        const holds = (p) => parts.some((part) => p.every((value, k) => value >= part.min[k] && value <= part.max[k]));
        for (let i = 0; i < GEOMETRY_GRID; i++) for (let j = 0; j < GEOMETRY_GRID; j++) for (let k = 0; k < GEOMETRY_GRID; k++) {
            const p = [i, j, k].map((cell, axis) => bounds.min[axis] + ((cell + 0.5) / GEOMETRY_GRID) * (bounds.max[axis] - bounds.min[axis]));
            if (holds(p)) local.push(p);
        }
        for (const part of parts) local.push([0, 1, 2].map((axis) => (part.min[axis] + part.max[axis]) / 2));
        GEOMETRY_POINTS.set(parts, local);
    }
    return GEOMETRY_POINTS.get(parts).map((p) => new THREE.Vector3(...p).applyMatrix4(matrix).toArray());
}

/**
 * The world sample points of a reference at a state: a part of the vehicle on the surface of the meshes it shows
 * (surfaceSamples()); vehicle, character and a part without meshes as the composition check of timeline-evaluator.js
 * takes them (targetSamplePoints); an object of the set on the meshes the stage builds for it (geometryPoints()) and
 * a tool on the faces of the parts of its prop (faceSamples()), a tool whose prop has no part on the box of its prop, an object
 * without geometry as targetSamplePoints; a hand effector CHnn.hand_l|hand_r on the skin of the hand
 * (handSkin()), another effector, a hand of a pose without its bone and a point:<id> of the execution as a small cube
 * around them.
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @param {object|null} execution
 * @param {object|null} props
 * @param {object|null} catalog the environment catalogue
 * @return {Array<number[]>}
 */
export function subjectPoints(compiled, state, ref, execution = null, props = null, catalog = null) {
    const object = /^object:(.+)$/.exec(ref);
    if (object) {
        const component = compiled.layout.components.find((item) => item.id === object[1]);
        const geometry = component && state.objects && state.objects[object[1]] ? componentAt(component, state, props, catalog, compiled.layout) : null;
        return geometry && geometry.parts.length ? geometryPoints(geometry.parts, new THREE.Matrix4().fromArray(state.objects[object[1]].world)) : targetSamplePoints(compiled, state, ref);
    }
    const part = /^part:(P\d+)$/.exec(ref);
    const partDef = part ? compiled.parts.get(part[1]) : null;
    const meshes = partDef && state.parts[part[1]] ? vehicleMeshes(compiled, part[1], state.parts[part[1]].variant) : [];
    if (meshes.length > 0) {
        const matrix = new THREE.Matrix4().fromArray(state.parts[part[1]].world).multiply(partDef.restInv);
        return placedSamples(surfaceSamples(meshes), matrix);
    }
    if (ref === 'vehicle' || /^(part|character):/.test(ref)) return targetSamplePoints(compiled, state, ref);
    if (/^tool:/.test(ref)) {
        const tool = toolAt(compiled, state, ref, execution, props);
        if (!tool) return [];
        if (tool.parts.length) return placedSamples(faceSamples(tool.parts), tool.matrix);
        const points = [];
        for (const x of [0, 0.5, 1]) for (const y of [0, 0.5, 1]) for (const z of [0, 0.5, 1]) {
            const local = [x, y, z].map((u, k) => tool.min[k] + (tool.max[k] - tool.min[k]) * u);
            points.push(new THREE.Vector3(...local).applyMatrix4(tool.matrix).toArray());
        }
        return points;
    }
    const effector = /^(?:effector:)?(CH\d+)\.(hand_l|hand_r|foot_l|foot_r|head)$/.exec(ref);
    if (effector) {
        const pose = state.characters[effector[1]];
        const at = pose && pose.effectors ? pose.effectors[effector[2]] : null;
        if (!vec3(at)) return [];
        const held = state.execution && state.execution.hands ? state.execution.hands[`${effector[1]}.${effector[2]}`] ?? null : null;
        return handSkin(pose, effector[2], held, state.execution ? state.execution.hand_profile ?? null : null) || cubePoints(at, DETAIL_BOX_M.effector);
    }
    if (/^point:/.test(ref) && execution) {
        const point = itemOf(execution.interaction_points, ref);
        const frame = point ? frameAt(compiled, state, point.frame, execution) : null;
        return frame && vec3(point.position) ? cubePoints(new THREE.Vector3(...point.position).applyMatrix4(frame).toArray(), DETAIL_BOX_M.point) : [];
    }
    return [];
}

/** @var {string[]} the region kinds of the part regions contract (PART_REGION_CONTRACT) */
export const PART_REGION_KINDS = ['span', 'lens', 'exposed'];

/** @var {WeakMap<Array<object>, Array<object>>} the lens faces among the meshes of a part, by list of meshes */
const LENS_MESHES = new WeakMap();

/**
 * @param {object} item a requirement of composition.required
 * @return {{kind:string, anchors:string[], binding_id:string|null}|null} its region when the part regions contract gives it (region.contract PART_REGION_CONTRACT, a kind of PART_REGION_KINDS)
 */
export function partRegionOf(item) {
    const region = isObject(item) && isObject(item.region) ? item.region : null;
    if (!region || region.contract !== PART_REGION_CONTRACT || !PART_REGION_KINDS.includes(region.kind)) return null;
    return { kind: region.kind, anchors: Array.isArray(region.anchors) ? region.anchors.map(String) : [], binding_id: typeof region.binding_id === 'string' ? region.binding_id : null };
}

/**
 * The world sample points of a part of the vehicle on a region of the part regions contract, at a state: lens, the
 * surface of the lens faces of the lamp (the meshes splitLampLens() marks) — none is `missing` lens; span, the surface
 * samples of the part whose foot on the segment between the two anchors of its binding (the anchors of the part in the
 * model, vehicle space at rest) lies on it — an anchor the part lacks is `missing` anchors, a region with no sample on
 * it `missing` span; exposed, the surface samples of the whole part (what the rest of the vehicle hides is told by
 * occlusion(), `assembly`). A part the state does not show has no point and nothing missing.
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref part:Pnn
 * @param {{kind:string, anchors:string[]}} region partRegionOf()
 * @return {{points:Array<number[]>, missing:string|null}}
 */
export function regionPoints(compiled, state, ref, region) {
    const part = /^part:(P\d+)$/.exec(ref);
    const partDef = part ? compiled.parts.get(part[1]) : null;
    if (!partDef || !state.parts[part[1]]) return { points: [], missing: null };
    const meshes = vehicleMeshes(compiled, part[1], state.parts[part[1]].variant);
    const matrix = new THREE.Matrix4().fromArray(state.parts[part[1]].world).multiply(partDef.restInv);
    const world = (samples) => placedSamples(samples, matrix);
    if (region.kind === 'lens') {
        if (!LENS_MESHES.has(meshes)) LENS_MESHES.set(meshes, meshes.filter((mesh) => mesh.lens === true));
        const lens = LENS_MESHES.get(meshes);
        return lens.length > 0 ? { points: world(surfaceSamples(lens)), missing: null } : { points: [], missing: 'lens' };
    }
    if (meshes.length === 0) return { points: [], missing: region.kind };
    if (region.kind !== 'span') return { points: world(surfaceSamples(meshes)), missing: null };
    const ends = region.anchors.map((id) => partDef.anchors.get(id));
    if (ends.length !== 2 || ends.some((end) => !end || !vec3(end.vehicle))) return { points: [], missing: 'anchors' };
    const from = new THREE.Vector3(...ends[0].vehicle);
    const along = new THREE.Vector3(...ends[1].vehicle).sub(from);
    const length = along.lengthSq();
    const on = surfaceSamples(meshes).filter((point) => {
        if (!(length > 0)) return false;
        const foot = new THREE.Vector3(...point).sub(from).dot(along) / length;
        return foot >= -EPS && foot <= 1 + EPS;
    });
    return on.length > 0 ? { points: world(on), missing: null } : { points: [], missing: 'span' };
}

/**
 * @param {object} compiled
 * @param {object} state
 * @param {object} surface
 * @param {object|null} execution
 * @return {Array<number[]>} the world points of the path of a surface event at a state (path points in the frame of its target), read where the mark is drawn: pathSamples() of its path
 */
export function surfacePoints(compiled, state, surface, execution = null) {
    const frame = frameAt(compiled, state, surface.target, execution);
    if (!frame || !Array.isArray(surface.path)) return [];
    return pathSamples(surface.path.filter(vec3)).map((point) => new THREE.Vector3(...point).applyMatrix4(frame).toArray());
}

/**
 * @param {Array<number[]>} path a polyline
 * @param {number} count
 * @return {Array<number[]>} count points evenly spaced along the length of the path, its ends included — a mark is drawn along that length, so a corner the path lists again and again (the passes of a mill coming back to one point) weighs no more than any other point of the mark; the first point alone for a path without length; none for an empty path
 */
export function pathSamples(path, count = MARK_PATH_SAMPLES) {
    if (path.length === 0) return [];
    const lengths = pathLengths(path);
    if (!(lengths.total > EPS) || count < 2) return [path[0].slice()];
    return Array.from({ length: count }, (_, i) => pathPointAt(path, lengths, (lengths.total * i) / (count - 1)).point);
}

/**
 * The world points a required detail is read on: the path of its surface event — for a groove with `params.rings`, the
 * rings buildSurfaceMark draws around it (grooveRingPoints, with the normal markNormal gives the mark), since its path
 * is only the line its head runs along — or, for a surface with no path (a screen_model draws on the panel of its
 * screen: CONTRACT §3 lets its path be []), the object that bears the mark, as the ID pass of the render layer measures
 * it (maskSubjectsAt); the subject points of its ref otherwise.
 * @param {object} compiled
 * @param {object} state
 * @param {object} detail an item of requiredDetails()
 * @param {object|null} execution
 * @param {object|null} props
 * @param {object|null} catalog the environment catalogue
 * @return {Array<number[]>}
 */
export function detailPoints(compiled, state, detail, execution = null, props = null, catalog = null) {
    if (!detail.surface) return subjectPoints(compiled, state, detail.ref, execution, props, catalog);
    const surface = detail.surface;
    if (surface.kind === 'screen_model') {
        const frame = frameAt(compiled, state, surface.target, execution);
        const resource = execution ? itemOf(execution.resources, surface.target) : null;
        const prop = resource ? propEntry(props, resource.prop_id) : null;
        const component = surface.target.startsWith('object:') ? compiled.objects.get(surface.target.slice(7))?.def : null;
        const display = displayOf(execution || {}, surface, props, prop, component);
        const boxes = [...compiled.parts.values()].map((part) => part.boxVehicle);
        const centres = ((compiled.model?.vehicle?.wheels) || []).map((wheel) => wheel.axle);
        return frame ? screenContentPoints(surface, { display, boxes, centres }, revealProgress(surface, Number(state.t_ms) || 0))
            .map((point) => new THREE.Vector3(...point).applyMatrix4(frame).toArray()) : [];
    }
    const rings = surface.kind === 'groove' && isObject(surface.params) && Number.isInteger(surface.params.rings) ? surface.params.rings : 0;
    if (rings > 0 && Array.isArray(surface.path) && surface.path.filter(vec3).length >= 2) {
        const frame = frameAt(compiled, state, surface.target, execution);
        const resource = execution ? itemOf(execution.resources, surface.target) : null;
        const prop = resource ? propEntry(props, resource.prop_id) : null;
        const normal = execution ? markNormal(execution, surface, prop) : null;
        return frame ? grooveRingPoints(surface.path.filter(vec3), normal, rings).map((point) => new THREE.Vector3(...point).applyMatrix4(frame).toArray()) : [];
    }
    const drawn = surfacePoints(compiled, state, detail.surface, execution);
    if (drawn.length > 0 || (Array.isArray(detail.surface.path) && detail.surface.path.length > 0)) return drawn;
    return subjectPoints(compiled, state, String(detail.surface.target || detail.ref), execution, props, catalog);
}

/**
 * Whether a solid belongs to a subject: the parts of the vehicle for "vehicle", the person of an effector, the frame
 * object of a point, the subject itself; for a hand only the hand, as the ID pass draws it: its own arm hides it like
 * the rest of the body.
 * @param {string} subject
 * @param {object} solid
 * @param {object|null} execution
 * @return {boolean}
 */
export function ownSolid(subject, solid, execution) {
    if (subject === 'vehicle') return solid.owner === 'vehicle';
    if (solid.ref === subject) return true;
    if (subject.startsWith('point:')) {
        const point = execution ? itemOf(execution.interaction_points, subject) : null;
        if (!point) return false;
        if (point.frame === 'vehicle') return solid.owner === 'vehicle';
        const hand = /^hand:(CH\d+)\./.exec(point.frame || '');
        return hand ? solid.ref === `character:${hand[1]}` : solid.ref === point.frame;
    }
    const limb = /^(?:effector:)?(CH\d+)\.(hand_l|hand_r|foot_l|foot_r|head)$/.exec(subject);
    if (limb) {
        const own = { hand_l: ['hand_l'], hand_r: ['hand_r'], foot_l: ['foot_l', 'leg_l'], foot_r: ['foot_r', 'leg_r'], head: ['head'] }[limb[2]];
        return solid.ref === `character:${limb[1]}` && (typeof solid.part !== 'string' || own.includes(solid.part));
    }
    const effector = /^(?:effector:)?(CH\d+)\./.exec(subject);
    return effector ? solid.ref === `character:${effector[1]}` : false;
}

/**
 * How much of a subject the camera sees through the solids of a frame: the share of its points in frame that a solid
 * hides, and the solid that hides most, a hidden point going to the solid its sight line meets first (solidEntry(); ties
 * to the first ref in sort order). When every point is a sample of a surface (surfaceSamples()), each counts for what its
 * surface takes of the picture (pictureShare()) and one inside the hand that grips it is hidden by that hand, as in the
 * pixels of the ID pass; any other point counts as one and is not judged against the body that holds it. Of the skin of a
 * hand (handSkin()) only what faces the camera is read, also against a box that holds it: skin inside a body is hidden
 * by it. A box that
 * holds one of the points of the
 * subject (in one of its parts, for a box with parts: solidHolds()) overlaps it (a seat set in the box of its tail, a
 * monitor on the box of its desk): which of the two hides the other is left to the ID pass of the render layer for
 * every point of the subject, not only for the points inside it.
 * A point under a contact patch (covers, contactCovers()) is neither seen nor hidden: the share is taken on the other
 * points; a subject whose every point in frame lies under a patch is hidden whole, by the prop of the patch.
 * With `facing` (points on the surface of the meshes of the subject: a part of the vehicle, a mark on it), a point the
 * meshes of the subject itself hide (its far side, a mesh of the subject crossing the sight line farther than
 * SELF_SURFACE_TOLERANCE_M from the point) is neither seen nor hidden, as the subject drawn alone shows only its near
 * side in the ID pass; a subject with less than NEAR_SIDE_SHARE of its points in frame on its near side is hidden whole,
 * by itself.
 * With `assembly` (the solids that are the assembly around an exposed region: the other parts of the vehicle), a point
 * whose sight line meets such a solid first is neither seen nor hidden (`assembled`), as the ID pass keeps those solids
 * in the drawing of the subject alone; the share is taken on the other points, `seen` are the points nothing hides, and
 * a subject whose every point left lies behind the assembly is hidden whole, by the solid of the assembly that hides most.
 * With `limit` (the caller only holds the share to it), one of every COARSE_STEP samples is read first, and that reading
 * stands when it has COARSE_POINTS of them on the near side and lies farther than COARSE_BAND from the limit; nearer to it
 * every sample is read.
 * @param {number[]} camera
 * @param {Array<number[]>} inFrame
 * @param {Array<object>} solids
 * @param {function(object): boolean} own
 * @param {Array<object>} covers
 * @param {boolean} facing
 * @param {function(object): boolean|null} assembly
 * @param {number|null} limit
 * @return {{fraction:number|null, blocked:number, total:number, by:string|null, by_refs?:string[], covered:number, far_side?:number, assembled?:number, seen?:Array<number[]>}} by_refs: every solid that hides a point, sorted
 */
export function occlusion(camera, inFrame, solids, own, covers = [], facing = false, assembly = null, limit = null) {
    if (limit !== null && facing && covers.length === 0 && assembly === null && inFrame.length >= COARSE_STEP * COARSE_POINTS && inFrame.every((point) => point.length === 6)) {
        const coarse = occlusion(camera, inFrame.filter((point, k) => k % COARSE_STEP === 0), solids, own, covers, facing);
        const judged = Math.ceil(inFrame.length / COARSE_STEP) - coarse.far_side;
        if (judged >= COARSE_POINTS && coarse.fraction !== null && Math.abs(coarse.fraction - limit) > COARSE_BAND) return coarse;
    }
    const uncovered = covers.length > 0 ? inFrame.filter((point) => !covers.some((cover) => underCover(camera, point, cover))) : inFrame;
    const covered = inFrame.length - uncovered.length;
    if (inFrame.length > 0 && uncovered.length === 0) return { fraction: 1, blocked: covered, total: inFrame.length, by: covers.map((cover) => cover.ref).sort()[0], covered };
    const selves = facing ? solids.filter((solid) => own(solid) && Array.isArray(solid.meshes)) : [];
    const open = selves.length > 0 ? uncovered.filter((point) => !selves.some((solid) => boxEntry(camera, point, solid, SELF_SURFACE_TOLERANCE_M, true) !== null)) : uncovered;
    const farSide = uncovered.length - open.length;
    if (farSide > 0 && open.length < NEAR_SIDE_SHARE * uncovered.length) return { fraction: 1, blocked: uncovered.length, total: uncovered.length, by: selves.map((solid) => solid.ref).sort()[0], covered, far_side: farSide };
    const skin = open.length > 0 && open.every((point) => point.length === 7);
    const reads = skin ? open.filter((point) => pictureShare(camera, point) > 0) : open;
    const place = ballRound(reads);
    const others = solids.filter((solid) => !sightMisses(camera, place.centre, solid, place.radius) && !own(solid) && !(!skin && solid.kind === 'box' && open.some((point) => solidHolds(point, solid))));
    const counts = new Map();
    const behind = new Map();
    const seen = [];
    const sampled = skin || open.every((point) => point.length === 6);
    let blocked = 0;
    let assembled = 0;
    let hidden = 0;
    let shown = 0;
    for (const point of reads) {
        const share = sampled ? pictureShare(camera, point) : 1;
        let hit = null;
        let nearest = Infinity;
        for (const solid of others) {
            const entry = solidEntry(camera, point, solid, sampled);
            if (entry !== null && entry < nearest) {
                hit = solid;
                nearest = entry;
            }
        }
        if (hit && assembly && assembly(hit)) {
            assembled += 1;
            behind.set(hit.ref, (behind.get(hit.ref) || 0) + share);
        } else if (hit) {
            blocked += 1;
            hidden += share;
            counts.set(hit.ref, (counts.get(hit.ref) || 0) + share);
        } else {
            seen.push(point);
            shown += share;
        }
    }
    const most = (tally) => {
        let ref = null;
        let top = -1;
        for (const [key, count] of [...tally.entries()].sort((a, b) => (a[0] < b[0] ? -1 : 1))) {
            if (count > top) { ref = key; top = count; }
        }
        return ref;
    };
    const counted = reads.length - assembled;
    const parts = { covered, ...(facing ? { far_side: farSide } : {}), ...(assembly ? { assembled, seen } : {}) };
    if (assembly && reads.length > 0 && counted === 0) return { fraction: 1, blocked: assembled, total: reads.length, by: most(behind), by_refs: [...behind.keys()].sort(), ...parts };
    return { fraction: counted ? (hidden + shown > 0 ? hidden / (hidden + shown) : blocked / counted) : null, blocked, total: counted, by: most(counts), by_refs: [...counts.keys()].sort(), ...parts };
}

/** @var {Object<string, number>} the index of an axis name of a catalogue area */
const AXIS_INDEX = Object.freeze({ x: 0, y: 1, z: 2 });

/** @var {number} rays along each side of the grid over the screen box of a subject its hidden share is measured on (screenOcclusion()) */
export const OCCLUSION_GRID = 48;

/** @var {number} rays along each side of the first, coarse grid of screenOcclusion() when the limit is known */
export const OCCLUSION_COARSE_GRID = 16;

/** @var {number} the fewest rays meeting the subject on the coarse grid for its share to decide on its own */
const OCCLUSION_COARSE_MIN = 40;

/** @var {number} metres the rays of screenOcclusion() run from the camera */
const OCCLUSION_RAY_M = 1000;

/** @var {RegExp} the subjects screenOcclusion() measures: those the solids of a frame carry under their own ref (the vehicle under its owner) */
const SCREEN_SUBJECT = /^(?:vehicle|part:P\d+|character:CH\d+|object:.+|tool:.+)$/;

/**
 * Where a ray first meets the surface of a capsule, sampled along its axis at half its radius (the sight line at a
 * sphere of the capsule's radius around each sample).
 * @param {number[]} from
 * @param {number[]} to
 * @param {{a:number[], b:number[], r:number}} solid
 * @return {number|null} the fraction of the segment from, to; null when it misses
 */
function capsuleEntry(from, to, solid) {
    const r2 = solid.r * solid.r;
    // A ray farther than the radius from the whole axis meets none of its spheres (most rays, most capsules).
    if (segmentDistanceSq(from, to, solid.a, solid.b) > r2 * (1 + 1e-9) + 1e-12) return null;
    const dx = to[0] - from[0];
    const dy = to[1] - from[1];
    const dz = to[2] - from[2];
    const length = Math.hypot(dx, dy, dz);
    if (length < EPS) return null;
    const ux = dx / length;
    const uy = dy / length;
    const uz = dz / length;
    const ax = solid.b[0] - solid.a[0];
    const ay = solid.b[1] - solid.a[1];
    const az = solid.b[2] - solid.a[2];
    const steps = Math.max(1, Math.ceil(Math.hypot(ax, ay, az) / (solid.r * 0.5)));
    let nearest = null;
    for (let s = 0; s <= steps; s++) {
        const cx = solid.a[0] + (ax * s) / steps - from[0];
        const cy = solid.a[1] + (ay * s) / steps - from[1];
        const cz = solid.a[2] + (az * s) / steps - from[2];
        const along = cx * ux + cy * uy + cz * uz;
        const off = cx * cx + cy * cy + cz * cz - along * along;
        if (along <= 0 || off >= r2) continue;
        const at = (along - Math.sqrt(r2 - off)) / length;
        if (nearest === null || at < nearest) nearest = at;
    }
    return nearest === null ? null : Math.max(0, nearest);
}

/**
 * @param {number[]} from
 * @param {number[]} to
 * @param {object} solid
 * @return {number|null} where the ray from, to first meets the solid (its parts, the triangles of its meshes, the surface of a capsule)
 */
function rayEntry(from, to, solid) {
    return solid.kind === 'capsule' ? capsuleEntry(from, to, solid) : boxEntry(from, to, solid);
}

/**
 * The box of some solids on the frame of a camera, clamped to the frame (y from the top): the corners of each box (its
 * bounds when it has parts) and of the spheres at the ends of each capsule.
 * @param {Array<object>} solids
 * @param {function(number[]): {front:boolean, x:number, y:number}} project
 * @return {{x0:number, y0:number, x1:number, y1:number}|null} null when nothing of them stands in front of the camera inside the frame
 */
function screenBox(solids, project) {
    let rect = null;
    for (const solid of solids) {
        for (const point of solidCorners(solid)) {
            const at = project(point);
            if (!at.front) continue;
            rect = rect ? { x0: Math.min(rect.x0, at.x), y0: Math.min(rect.y0, at.y), x1: Math.max(rect.x1, at.x), y1: Math.max(rect.y1, at.y) } : { x0: at.x, y0: at.y, x1: at.x, y1: at.y };
        }
    }
    if (!rect) return null;
    const clamped = { x0: Math.max(0, rect.x0), y0: Math.max(0, rect.y0), x1: Math.min(1, rect.x1), y1: Math.min(1, rect.y1) };
    return clamped.x1 > clamped.x0 && clamped.y1 > clamped.y0 ? clamped : null;
}

/**
 * @param {object} solid
 * @return {Array<number[]>} the world corners of its box (its bounds when it has parts), or of the spheres at the ends of a capsule
 */
function solidCorners(solid) {
    const corners = [];
    if (solid.kind === 'capsule') {
        for (const end of [solid.a, solid.b]) for (const x of [-1, 1]) for (const y of [-1, 1]) for (const z of [-1, 1]) corners.push([end[0] + x * solid.r, end[1] + y * solid.r, end[2] + z * solid.r]);
        return corners;
    }
    const b = solid.bounds || solid;
    const corner = new THREE.Vector3();
    for (const x of [b.min[0], b.max[0]]) for (const y of [b.min[1], b.max[1]]) for (const z of [b.min[2], b.max[2]]) corners.push(corner.set(x, y, z).applyMatrix4(solid.matrix).toArray());
    return corners;
}

/**
 * @param {object} solid
 * @return {number[]} the world centre of its box (its bounds when it has parts), or the middle of the axis of a capsule
 */
function solidCentre(solid) {
    if (solid.kind === 'capsule') return [(solid.a[0] + solid.b[0]) / 2, (solid.a[1] + solid.b[1]) / 2, (solid.a[2] + solid.b[2]) / 2];
    const b = solid.bounds || solid;
    return placed(solid.matrix, [(b.min[0] + b.max[0]) / 2, (b.min[1] + b.max[1]) / 2, (b.min[2] + b.max[2]) / 2]);
}

/**
 * Whether a solid can stand on a ray through a screen box: its corners on the frame overlap the box, or one of them lies
 * behind the camera (its screen box then cannot be told, so it is kept).
 * @param {object} solid
 * @param {{x0:number, y0:number, x1:number, y1:number}} rect
 * @param {function(number[]): {front:boolean, x:number, y:number}} project
 * @return {boolean}
 */
function mayCover(solid, rect, project) {
    let x0 = Infinity;
    let y0 = Infinity;
    let x1 = -Infinity;
    let y1 = -Infinity;
    for (const point of solidCorners(solid)) {
        const at = project(point);
        if (!at.front) return true;
        x0 = Math.min(x0, at.x);
        y0 = Math.min(y0, at.y);
        x1 = Math.max(x1, at.x);
        y1 = Math.max(y1, at.y);
    }
    return x1 >= rect.x0 && x0 <= rect.x1 && y1 >= rect.y0 && y0 <= rect.y1;
}

/**
 * How much of a subject the frame hides, measured as the ID pass of render-passes.js measures it: the share of the
 * pixels of the subject drawn alone that another solid covers. A ray goes through each cell of an OCCLUSION_GRID ×
 * OCCLUSION_GRID grid over the screen box of the solids of the subject (screenBox()); a ray that meets the subject is a
 * pixel of it, hidden when it meets another solid first on the same ray (rayEntry(): the parts of a box, the triangles of
 * the meshes of a part of the vehicle, the surface of a capsule). Each ray stands for the same share of the frame, so the
 * share is that of the picture, never of the sample points of the subject (a coarse count of a few joints or of points
 * spread over a surface in depth); and as both meetings lie on one ray, an occluder that overlaps the subject (a hand on
 * a table top, a seat in the box of its tail) is judged where it stands, never left out whole.
 * With `limit` (the occluded_frac the subject is held to) the grid is first OCCLUSION_COARSE_GRID a side, and the
 * OCCLUSION_GRID grid is cast only when that share lies within three standard errors of the limit (or met the subject on
 * fewer than OCCLUSION_COARSE_MIN rays): far from the limit the coarse share already decides, near it the fine one does.
 * @param {object} cameraState state.camera
 * @param {number} aspect width / height of the frame
 * @param {Array<object>} solids the solids of the frame (frameSolids())
 * @param {function(object): boolean} own whether a solid is the subject
 * @param {number|null} limit the most of the subject that may be hidden; null casts the OCCLUSION_GRID grid alone
 * @return {{fraction:number|null, blocked:number, total:number, by:string|null}|null} null when the frame has no solid of the subject; fraction null when no ray meets it inside the frame
 */
export function screenOcclusion(cameraState, aspect, solids, own, limit = null) {
    let mine = solids.filter(own);
    if (mine.length === 0) return null;
    const camera = cameraFromState(cameraState, aspect);
    camera.updateMatrixWorld(true);
    const project = projector(cameraState, aspect);
    const rect = screenBox(mine, project);
    if (!rect) return { fraction: null, blocked: 0, total: 0, by: null };
    // Only what can stand on a ray through the box of the subject is met on its rays; nearest first, so a ray is cut short
    // early (castGrid()) and what lies farther is left at its bounds.
    const nearFirst = (list) => {
        const eye = camera.position.toArray();
        const far = new Map(list.map((solid) => {
            const centre = solidCentre(solid);
            return [solid, (centre[0] - eye[0]) ** 2 + (centre[1] - eye[1]) ** 2 + (centre[2] - eye[2]) ** 2];
        }));
        return [...list].sort((a, b) => far.get(a) - far.get(b));
    };
    mine = nearFirst(mine);
    const others = nearFirst(solids.filter((solid) => !own(solid) && mayCover(solid, rect, project)));
    if (!finite(limit)) return castGrid(camera, rect, mine, others, OCCLUSION_GRID);
    const coarse = castGrid(camera, rect, mine, others, OCCLUSION_COARSE_GRID);
    if (coarse.fraction === null) return castGrid(camera, rect, mine, others, OCCLUSION_GRID);
    const spread = 3 * Math.sqrt(Math.max(coarse.fraction * (1 - coarse.fraction), 0.01) / coarse.total);
    return coarse.total >= OCCLUSION_COARSE_MIN && Math.abs(coarse.fraction - limit) > spread ? coarse : castGrid(camera, rect, mine, others, OCCLUSION_GRID);
}

/**
 * The rays of screenOcclusion() on a grid of one size.
 * @param {THREE.PerspectiveCamera} camera
 * @param {{x0:number, y0:number, x1:number, y1:number}} rect the screen box of the subject
 * @param {Array<object>} mine the solids of the subject
 * @param {Array<object>} others the solids that may stand before it
 * @param {number} grid rays along each side
 * @return {{fraction:number|null, blocked:number, total:number, by:string|null}}
 */
function castGrid(camera, rect, mine, others, grid) {
    const eye = camera.position.toArray();
    const ray = new THREE.Vector3();
    const counts = new Map();
    let total = 0;
    let blocked = 0;
    for (let i = 0; i < grid; i++) {
        for (let j = 0; j < grid; j++) {
            const x = rect.x0 + ((i + 0.5) / grid) * (rect.x1 - rect.x0);
            const y = rect.y0 + ((j + 0.5) / grid) * (rect.y1 - rect.y0);
            ray.set(x * 2 - 1, 1 - y * 2, 0.5).unproject(camera).sub(camera.position).normalize();
            // The ray is cut at the nearest surface met so far (`reach`, a share of OCCLUSION_RAY_M): what lies beyond it
            // can be neither the front of the subject nor stand before it, and a shorter ray leaves its boxes sooner.
            const to = (share) => [eye[0] + ray.x * OCCLUSION_RAY_M * share, eye[1] + ray.y * OCCLUSION_RAY_M * share, eye[2] + ray.z * OCCLUSION_RAY_M * share];
            let reach = 1;
            let met = false;
            for (const solid of mine) {
                const at = rayEntry(eye, to(reach), solid);
                if (at !== null && at < 1) {
                    reach *= at;
                    met = true;
                }
            }
            if (!met) continue;
            total += 1;
            // The camera inside the subject: nothing stands before it.
            if (reach * OCCLUSION_RAY_M < EPS) continue;
            let hit = null;
            for (const solid of others) {
                const at = rayEntry(eye, to(reach), solid);
                if (at !== null && at < 1) {
                    hit = solid;
                    reach *= at;
                }
            }
            if (hit) {
                blocked += 1;
                counts.set(hit.ref, (counts.get(hit.ref) || 0) + 1);
            }
        }
    }
    let by = null;
    let most = 0;
    for (const [ref, count] of [...counts.entries()].sort((a, b) => (a[0] < b[0] ? -1 : 1))) {
        if (count > most) { by = ref; most = count; }
    }
    return { fraction: total ? blocked / total : null, blocked, total, by };
}

/**
 * The contact patches that lie on a subject at a state. For every contact of the execution active then
 * (state.execution.constraints) whose target is one of the refs of the subject, whose subject is a prop that the
 * binding of the contact works with together with that target (both are objects of the binding), and that touches it
 * (gap_m within the max_gap_m of the tolerance of the contact, as the runtime holds it): the area of the contact point
 * of that prop — a catalogue point of kind contact with an area (the face of a cloth that wipes) — placed where the
 * state holds the prop, scaled by its resource. Only the patch: the rest of the prop, the hand that holds it and the
 * person stay occluders.
 * @param {object} compiled
 * @param {object} state
 * @param {object|null} execution
 * @param {object|null} props the prop catalogue
 * @param {object|null} tolerances the tolerances document
 * @param {string[]} refs the refs of the subject
 * @return {Array<{ref:string, constraint_id:string, matrix:THREE.Matrix4, inverse:THREE.Matrix4, centre:number[], normal:number[], axes:number[], half:number[]}>}
 */
export function contactCovers(compiled, state, execution, props, tolerances, refs) {
    if (!isObject(execution) || !isObject(state.execution) || !isObject(state.execution.constraints)) return [];
    const bindings = new Map((Array.isArray(execution.bindings) ? execution.bindings : []).filter(isObject).map((binding) => [binding.binding_id, binding]));
    const out = [];
    for (const row of Array.isArray(execution.constraints) ? execution.constraints : []) {
        if (!isObject(row) || row.kind !== 'contact' || !refs.includes(row.target)) continue;
        const subject = String(row.subject || '');
        if (!subject.startsWith('tool:')) continue;
        const measure = state.execution.constraints[row.id];
        const gapMax = toleranceOf(tolerances, row.tolerance || '').max_gap_m;
        if (!isObject(measure) || measure.active !== true || !finite(measure.gap_m) || !finite(gapMax) || measure.gap_m > gapMax) continue;
        const binding = bindings.get(row.binding_id);
        const objects = binding && isObject(binding.objects) ? Object.values(binding.objects) : [];
        if (!objects.includes(subject) || !objects.includes(row.target)) continue;
        const resource = itemOf(execution.resources, subject);
        const entry = propEntry(props, resource ? resource.prop_id : null);
        const points = entry && isObject(entry.points) ? entry.points : {};
        const name = Object.keys(points).sort().find((key) => {
            const point = points[key];
            return isObject(point) && point.kind === 'contact' && vec3(point.position) && vec3(point.normal) && isObject(point.area)
                && Array.isArray(point.area.axes) && point.area.axes.length === 2 && point.area.axes.every((axis) => axis in AXIS_INDEX)
                && Array.isArray(point.area.size_m) && point.area.size_m.length === 2 && point.area.size_m.every(finite);
        });
        const matrix = name ? frameAt(compiled, state, subject, execution) : null;
        if (!matrix) continue;
        const point = points[name];
        const s = resource && finite(resource.scale) && resource.scale > 0 ? resource.scale : 1;
        const normal = new THREE.Vector3(...point.normal).normalize().toArray();
        out.push({ ref: subject, constraint_id: row.id, matrix, inverse: matrix.clone().invert(), centre: point.position.map((v) => v * s), normal, axes: point.area.axes.map((axis) => AXIS_INDEX[axis]), half: point.area.size_m.map((v) => (v * s) / 2) });
    }
    return out;
}

/**
 * The corners of a contact patch in world space, in order around it (the quad the ID pass draws for it).
 * @param {object} cover a patch of contactCovers()
 * @return {Array<number[]>}
 */
export function coverCorners(cover) {
    const [u, v] = cover.axes;
    return [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([a, b]) => {
        const local = [...cover.centre];
        local[u] += a * cover.half[0];
        local[v] += b * cover.half[1];
        return new THREE.Vector3(...local).applyMatrix4(cover.matrix).toArray();
    });
}

/**
 * Whether a contact patch lies between the camera and a point: the sight line crosses the plane of the patch, from the
 * side the patch faces away from to the side its normal points into, inside its area.
 * @param {number[]} camera
 * @param {number[]} point
 * @param {object} cover a patch of contactCovers()
 * @return {boolean}
 */
export function underCover(camera, point, cover) {
    const from = new THREE.Vector3(...camera).applyMatrix4(cover.inverse).toArray();
    const to = new THREE.Vector3(...point).applyMatrix4(cover.inverse).toArray();
    const side = (p) => [0, 1, 2].reduce((sum, k) => sum + (p[k] - cover.centre[k]) * cover.normal[k], 0);
    const a = side(from);
    const b = side(to);
    if (!(a < 0 && b >= 0)) return false;
    const u = a / (a - b);
    const cross = from.map((value, k) => value + u * (to[k] - value));
    return cover.axes.every((axis, i) => Math.abs(cross[axis] - cover.centre[axis]) <= cover.half[i] + EPS);
}

/**
 * The step context of a time: the step every action active at it shares, and the union of their events.
 * @param {object} plan
 * @param {number} t
 * @return {{step_id:string|null, event_ids:string[]}}
 */
function stepAt(plan, t) {
    const active = ((plan && plan.actions) || []).filter((action) => action.start_ms <= t && t <= action.end_ms);
    const ids = [...new Set(active.map((action) => action.id))];
    return { step_id: ids.length === 1 ? ids[0] : null, event_ids: [...new Set(active.flatMap((action) => action.event_ids || []))].sort() };
}

/**
 * The JSON pointer and the approved segment of what places (position) or turns (look_at) the camera at a time, or over
 * the frames from t to until: an explicit camera track of that property wins; else the last function of the kinds given
 * that acts in that span (for one instant: the last that has started, it holds its end), handheld only when no other
 * function acts; else camera.start.
 * @param {object} compiled
 * @param {object} plan
 * @param {'position'|'look_at'} property
 * @param {string[]} kinds
 * @param {number} t
 * @param {number} until
 * @return {{path:string, segment_id:string|null}}
 */
function driverAt(compiled, plan, property, kinds, t, until = t) {
    const track = ((plan && plan.tracks) || []).findIndex((item) => item.target === 'camera' && item.property === property);
    if (track >= 0) return { path: `/tracks/${track}`, segment_id: null };
    const pick = (allowed) => {
        let found = null;
        for (const fn of compiled.camera.functions) {
            if (!allowed.includes(fn.kind) || fn.start_ms > until) continue;
            if (until > t ? fn.end_ms >= t : true) found = fn;
        }
        return found;
    };
    const found = pick(kinds.filter((kind) => kind !== 'handheld')) || pick(kinds);
    return found ? { path: `/camera/functions/${found.index}`, segment_id: found.segment_id ?? null } : { path: '/camera/start', segment_id: null };
}

/**
 * The approved source a camera problem is fixed in, as Vietnamese text.
 * @param {{segment_id:string|null}} driver
 * @return {string}
 */
function sourceText(driver) {
    return driver.segment_id
        ? `đoạn ${driver.segment_id} của camera.path trong shot đã duyệt (move, thời gian) hoặc số camera mở đầu (height_m, distance_m, azimuth_deg, elevation_deg, lens_mm)`
        : 'số camera của shot đã duyệt (height_m, distance_m, azimuth_deg, elevation_deg, lens_mm)';
}

/**
 * Consecutive failing samples grouped per key: a run goes on while the key fails on the next sample.
 */
class Runs {
    /**
     * @return {void}
     */
    constructor() {
        this.open = new Map();
        this.done = [];
    }

    /**
     * @param {string} key
     * @param {number} index position of the sample in the sampled frames
     * @param {number} frame
     * @param {number} value the size of the failure (larger is worse)
     * @param {object} data what the problem of the run reports, from its first sample
     * @return {void}
     */
    add(key, index, frame, value, data) {
        const run = this.open.get(key);
        if (run && run.index === index - 1) {
            run.index = index;
            run.last = frame;
            run.count += 1;
            if (value > run.worst) { run.worst = value; run.worst_frame = frame; }
            return;
        }
        const fresh = { key, index, first: frame, last: frame, count: 1, worst: value, worst_frame: frame, data };
        this.open.set(key, fresh);
        this.done.push(fresh);
    }

    /**
     * @return {Array<object>} the runs in the order they began
     */
    list() {
        return [...this.done];
    }
}

/** @var {string[]} the scopes of a requirement of composition.required (Moto3DShotPlan 1.4.0) read on a subject of the frame */
export const SUBJECT_SCOPES = ['whole', 'detail', 'presence', 'absent', 'hidden', 'partial'];

/** @var {string[]} the scopes of SUBJECT_SCOPES whose subject is wanted out of sight, wholly or in part: a solid in front of it is never cut away for it */
export const UNSEEN_SCOPES = ['absent', 'hidden', 'partial'];

/**
 * The subjects composition.required names, with the window of each. A plan of the requirements of the source
 * (sourceWindows()) gives each requirement of SUBJECT_SCOPES with the references the runtime builds for it (`refs`: its
 * runtime_ref, or the parts of its region for a feature, or for an active region the props of the execution it is
 * measured on: activeRefs(), with `active_of` its runtime_ref), its frames [first_frame, last_frame] and what it asks of
 * them: `checks`, the frames that must pass them (`min_frames`), `min_visible`, `mandatory` and `requirement_id`, and
 * for a part on a region of the part regions contract that region (`part_region`, partRegionOf()); a
 * requirement the runtime builds nothing for is left out (the source read reported it). Any other plan gives each
 * item with its target and its milliseconds, `checks` null.
 * @param {object} plan
 * @param {object|null} execution the execution of the plan (the props an active region is measured on)
 * @return {Array<{index:number, ref:string, refs:string[], from_ms:number, to_ms:number, min_visible:number, path:string, checks:string[]|null, requirement_id?:string, scope?:string, aggregation?:string, mandatory?:boolean, min_frames?:number, first_frame?:number, last_frame?:number, active_of?:string, part_region?:{kind:string, anchors:string[], binding_id:string|null}, occluders?:string[]}>} occluders: the solids region.occluders names, that occluded_by asks to hide a point of it
 */
export function requiredSubjects(plan, execution = null) {
    const required = (plan && plan.composition && plan.composition.required) || [];
    if (!sourceWindows(plan)) {
        return required.map((item, index) => ({
            index, ref: item.target, refs: [item.target], from_ms: item.from_ms, to_ms: item.to_ms, min_visible: finite(item.min_visible) ? item.min_visible : 0, path: `/composition/required/${index}`, checks: null,
        }));
    }
    const fps = Number(plan.output && plan.output.fps);
    const out = [];
    required.forEach((item, index) => {
        if (!isObject(item) || !SUBJECT_SCOPES.includes(item.scope)) return;
        const active = isObject(item.region) && item.region.kind === 'active' && typeof item.runtime_ref === 'string' ? activeRefs(item, execution) : null;
        const refs = active || requirementRefs(item);
        if (refs.length === 0) return;
        const region = partRegionOf(item);
        const occluders = isObject(item.region) && Array.isArray(item.region.occluders) ? item.region.occluders.filter((ref) => typeof ref === 'string' && ref !== '') : [];
        out.push({ ...requirementRow(item, index, fps), ref: refs[0], refs, scope: item.scope, aggregation: item.aggregation, ...(active && active.join() !== item.runtime_ref ? { active_of: item.runtime_ref } : {}), ...(region ? { part_region: region } : {}), ...(occluders.length ? { occluders } : {}) });
    });
    return out;
}

/**
 * The references an active region (region.kind active: a set object a detail requirement reads while actions of the
 * shot work with it) is measured on: the props the execution mounts on the object (a resource whose parent_at_start is
 * its runtime_ref) that a binding of a step of the region names among its objects — the head of a mill, not the column
 * that carries it — sorted; the object itself when they name none or there is no execution.
 * @param {object} item a requirement of composition.required with region.kind active
 * @param {object|null} execution
 * @return {string[]}
 */
export function activeRefs(item, execution) {
    const object = item.runtime_ref;
    const steps = new Set(Array.isArray(item.region.step_ids) ? item.region.step_ids.map(String) : []);
    const mounted = new Set((isObject(execution) && Array.isArray(execution.resources) ? execution.resources : [])
        .filter((resource) => isObject(resource) && resource.parent_at_start === object && typeof resource.id === 'string')
        .map((resource) => resource.id));
    const used = new Set();
    for (const binding of isObject(execution) && Array.isArray(execution.bindings) ? execution.bindings : []) {
        if (!isObject(binding) || !steps.has(binding.step_id) || !isObject(binding.objects)) continue;
        for (const ref of Object.values(binding.objects)) if (mounted.has(ref)) used.add(ref);
    }
    return used.size ? [...used].sort() : [object];
}

/**
 * @param {{refs:string[], active_of?:string}} subject a row of requiredSubjects()
 * @return {string} what the subject is named in a message: its references, or the object of an active region with them
 */
function subjectText(subject) {
    return subject.active_of ? `${subject.active_of} (vùng đang làm việc: ${subject.refs.join(', ')})` : subject.refs.join(', ');
}

/**
 * @param {object} item a requirement of composition.required
 * @return {string[]} the references the runtime builds for it: its runtime_ref, else the parts of its region
 */
function requirementRefs(item) {
    if (typeof item.runtime_ref === 'string' && item.runtime_ref !== '') return [item.runtime_ref];
    return isObject(item.region) && Array.isArray(item.region.parts) ? item.region.parts.filter((ref) => typeof ref === 'string' && ref !== '') : [];
}

/**
 * @param {object} item a requirement of composition.required
 * @param {number} index
 * @param {number} fps
 * @return {{index:number, requirement_id:string, mandatory:boolean, checks:string[], min_visible:number, min_frames:number, first_frame:number, last_frame:number, from_ms:number, to_ms:number, path:string}} the frames and the measures of a requirement
 */
function requirementRow(item, index, fps) {
    const first = Number(item.from_frame);
    const last = Number(item.to_frame_exclusive) - 1;
    return {
        index,
        requirement_id: String(item.id),
        mandatory: item.mandatory === true,
        checks: Array.isArray(item.checks) ? item.checks.map(String) : [],
        min_visible: finite(item.min_visible) ? item.min_visible : 0,
        min_frames: Number.isInteger(item.min_frames) && item.min_frames > 0 ? item.min_frames : 1,
        first_frame: first,
        last_frame: last,
        from_ms: frameTimeMs(first, fps),
        to_ms: frameTimeMs(last, fps),
        path: `/composition/required/${index}`,
    };
}

/**
 * @param {object} item a requirement of composition.required
 * @return {number[]|null} the window of the source it was made from, [from_ms, to_ms) as the source gives it — never the exported frames that fall in it
 */
function sourceSpan(item) {
    return finite(item.from_ms) && finite(item.to_ms) ? [item.from_ms, item.to_ms] : null;
}

/**
 * The interactions composition.required names (scope interaction, a plan of sourceWindows()): the steps of its region
 * whose contacts are seen together on the frames of its window.
 * @param {object} plan
 * @return {Array<{index:number, requirement_id:string, mandatory:boolean, checks:string[], min_visible:number, min_frames:number, first_frame:number, last_frame:number, from_ms:number, to_ms:number, path:string, ref:string|null, step_ids:string[]}>}
 */
export function requiredInteractions(plan) {
    if (!sourceWindows(plan)) return [];
    const fps = Number(plan.output && plan.output.fps);
    const out = [];
    ((plan.composition && plan.composition.required) || []).forEach((item, index) => {
        if (!isObject(item) || item.scope !== 'interaction') return;
        const steps = isObject(item.region) && Array.isArray(item.region.step_ids) ? item.region.step_ids.map(String) : [];
        out.push({ ...requirementRow(item, index, fps), ref: typeof item.runtime_ref === 'string' ? item.runtime_ref : null, step_ids: steps });
    });
    return out;
}

/**
 * The views of the vehicle composition.required holds (scope view, region.kind view, a plan of sourceWindows()): the
 * view the composition of the source names, the azimuths of the camera it allows from the front of the vehicle
 * (relative_deg) and how far the camera may stand from them (tolerance_deg), as subject_views of the film-set rules
 * the plan pins gives them.
 * @param {object} plan
 * @return {Array<{index:number, requirement_id:string, mandatory:boolean, checks:string[], min_visible:number, min_frames:number, first_frame:number, last_frame:number, from_ms:number, to_ms:number, path:string, view:string, relative_deg:number[], tolerance_deg:number}>}
 */
export function requiredViews(plan) {
    if (!sourceWindows(plan)) return [];
    const fps = Number(plan.output && plan.output.fps);
    const out = [];
    ((plan.composition && plan.composition.required) || []).forEach((item, index) => {
        if (!isObject(item) || item.scope !== 'view' || !isObject(item.region) || item.region.kind !== 'view') return;
        const allowed = Array.isArray(item.region.relative_deg) ? item.region.relative_deg.filter(finite) : [];
        if (allowed.length === 0 || !finite(item.region.tolerance_deg)) return;
        out.push({ ...requirementRow(item, index, fps), view: String(item.region.view), relative_deg: allowed, tolerance_deg: item.region.tolerance_deg });
    });
    return out;
}

/** @var {Object<string, string>} the Vietnamese name of each view of subject_views, as a message says it */
const VIEW_TEXT = Object.freeze({ front: 'từ phía trước', side: 'từ bên hông', rear: 'từ phía sau', front_left_quarter: 'chéo 3/4 từ phía trước bên trái' });

/** @var {number} the speed of the vehicle under which it has no direction of travel of its own (m/s) */
export const VIEW_TRAVEL_MIN_MPS = 0.05;

/** @var {number} the distance on the ground plane between the vehicle and the camera under which the camera has no azimuth around it (m) */
export const VIEW_MIN_RANGE_M = 0.01;

/**
 * Where the camera stands around the vehicle on the ground plane, as subject_views measures a view: the azimuth of the
 * camera seen from the vehicle less the heading of the vehicle (0 head-on, 90 on its left, 180 behind, 270 on its
 * right), and less the azimuth of its travel while it moves; each with how far it lies from the nearest azimuth the
 * view allows.
 * @param {number[]} vehicle the position of the vehicle
 * @param {number} headingDeg the heading of the vehicle
 * @param {number|null} travelDeg the azimuth of its travel, null while it does not move
 * @param {number[]} camera the position of the camera
 * @param {number[]} allowed the azimuths the view allows (relative_deg)
 * @return {{relative_deg:number|null, off_deg:number|null, travel_relative_deg:number|null, travel_off_deg:number|null}} all null when the camera stands over the vehicle (closer than VIEW_MIN_RANGE_M on the ground plane)
 */
export function viewOffset(vehicle, headingDeg, travelDeg, camera, allowed) {
    const along = [camera[0] - vehicle[0], 0, camera[2] - vehicle[2]];
    if (Math.hypot(along[0], along[2]) < VIEW_MIN_RANGE_M) return { relative_deg: null, off_deg: null, travel_relative_deg: null, travel_off_deg: null };
    const azimuth = directionToAzimuth(along);
    const off = (relative) => Math.min(...allowed.map((value) => {
        const gap = normalizeDeg(relative - value);
        return Math.min(gap, 360 - gap);
    }));
    const relative = normalizeDeg(azimuth - headingDeg);
    const travel = travelDeg === null ? null : normalizeDeg(azimuth - travelDeg);
    return { relative_deg: relative, off_deg: off(relative), travel_relative_deg: travel, travel_off_deg: travel === null ? null : off(travel) };
}

/**
 * The points on the open side of the face of a box solid that a touch point lies on: in the frame of the solid, the
 * face of its geometry (one of its parts, or the box itself) nearest to the touch point, and the points not under that
 * face (on the side its outward normal points to). All the points when the solid is no box, the touch point is unknown
 * or no point is on the open side.
 * @param {Array<number[]>} points world points
 * @param {object|null} solid the touched solid (frameSolids())
 * @param {number[]|null} touch the world point of the touch on the solid
 * @return {Array<number[]>}
 */
export function openSide(points, solid, touch) {
    if (!isObject(solid) || solid.kind !== 'box' || !vec3(touch)) return points;
    const local = (point) => new THREE.Vector3(...point).applyMatrix4(solid.inverse).toArray();
    const at = local(touch);
    let face = null;
    for (const b of Array.isArray(solid.parts) && solid.parts.length > 0 ? solid.parts : [solid]) {
        for (let k = 0; k < 3; k++) {
            for (const side of [-1, 1]) {
                const plane = side < 0 ? b.min[k] : b.max[k];
                const lateral = [0, 1, 2].filter((j) => j !== k).reduce((sum, j) => sum + Math.max(0, b.min[j] - at[j], at[j] - b.max[j]) ** 2, 0);
                const distance = Math.sqrt((at[k] - plane) ** 2 + lateral);
                if (face === null || distance < face.distance - EPS) face = { distance, k, side, plane };
            }
        }
    }
    const open = points.filter((point) => face.side * (local(point)[face.k] - face.plane) >= -EPS);
    return open.length > 0 ? open : points;
}

/**
 * The world points a contact of an interaction is seen on at a state: for each contact constraint of a binding of its
 * steps active then (state.execution.constraints), the point of its subject (the tool tip or the effector) and its
 * point on the target, each a small cube sampled on a grid (TOUCH_SAMPLES), and the hand that holds its subject then (a hand action of its binding that
 * holds it), with what belongs to each (own: its solid is not an occluder). With the solids of the frame, every element
 * keeps only its points on the open side of the face of the target it touches (openSide()): the volume under that
 * face is inside or behind the target, never what the camera reads of the touch. A part seated on another part or on an
 * object of the set (matedParts()) touches it inside the joint, where no camera sees: its contact is read on the hands
 * that hold the part then, and on the part itself once no hand holds it.
 * @param {object} compiled
 * @param {object} state
 * @param {object|null} execution
 * @param {string[]} stepIds
 * @param {number} t
 * @param {Array<object>|null} solids the solids of the frame (frameSolids())
 * @return {Array<{name:string, points:Array<number[]>, own:string[]}>} empty when no contact of the steps is active at t
 */
export function contactElements(compiled, state, execution, stepIds, t, solids = null) {
    if (!isObject(execution) || !isObject(state.execution) || !isObject(state.execution.constraints)) return [];
    const bindings = new Map((Array.isArray(execution.bindings) ? execution.bindings : []).filter((binding) => isObject(binding) && stepIds.includes(binding.step_id)).map((binding) => [binding.binding_id, binding]));
    const out = [];
    for (const row of Array.isArray(execution.constraints) ? execution.constraints : []) {
        if (!isObject(row) || row.kind !== 'contact' || !bindings.has(row.binding_id)) continue;
        const measure = state.execution.constraints[row.id];
        if (!isObject(measure) || measure.active !== true) continue;
        const subject = String(row.subject || '');
        const target = typeof row.target === 'string' ? row.target : null;
        const touched = target && Array.isArray(solids) ? solids.find((solid) => solid.ref === target) || null : null;
        const mated = matedParts(subject, target);
        const open = (points) => (mated ? points : openSide(points, touched, measure.target));
        const held = out.length;
        if (!mated && vec3(measure.subject)) out.push({ name: `${row.id}:subject`, points: open(cubePoints(measure.subject, DETAIL_BOX_M.point, TOUCH_SAMPLES)), own: [subject] });
        if (!mated && vec3(measure.target)) out.push({ name: `${row.id}:target`, points: open(cubePoints(measure.target, DETAIL_BOX_M.point, TOUCH_SAMPLES)), own: [subject, ...(target ? [target] : [])] });
        for (const hand of Array.isArray(execution.hand_actions) ? execution.hand_actions : []) {
            if (!isObject(hand) || hand.binding_id !== row.binding_id || hand.holds !== subject || t < hand.start_ms || t > hand.end_ms) continue;
            const effector = `${hand.actor}.${hand.hand}`;
            const points = open(subjectPoints(compiled, state, effector, execution, null));
            if (points.length > 0) out.push({ name: `${row.id}:${effector}`, points, own: [effector, subject] });
        }
        if (mated && out.length === held) {
            const points = subjectPoints(compiled, state, subject, execution, null);
            if (points.length > 0) out.push({ name: `${row.id}:${subject}`, points, own: [subject] });
        }
    }
    return out;
}

/**
 * @param {string} subject the subject of a contact
 * @param {string|null} target its target
 * @return {boolean} whether the contact joins two solid bodies face to face (a part on a part, on the vehicle or on an object of the set), so that the touch lies inside the joint; a hand or a tool touches a face the camera can read
 */
export function matedParts(subject, target) {
    return /^part:/.test(subject) && typeof target === 'string' && /^(part:|object:|point:|vehicle$)/.test(target);
}

/**
 * The details an execution requires to be read on the rendered frames: every expected result checked "state+render",
 * with its binding, the exported frames it must be read on — the frames inside the step as Moto3DExecutionCheck counts
 * them: at or after visible_from_ms, before the end of the step of its binding, at or before its visible_until_ms and
 * the last frame — and its surface when it is a surface_visible result whose value names one. `path` points into the
 * execution document. A result is read on what the `render` of its template in the behavior catalogue names
 * (resultReading(); without the catalogue, or without `render`, on its subject over its window):
 * - read_on.part_kinds: on each part of those kinds that the joint of its subject part moves (carriedParts()), each one
 *   its own detail measured alone (`detail` the part, `key` the path and the part) — never their union, so a hidden part
 *   is never covered by a visible one; the subject itself when the model has no such part;
 * - during "<stage>": over the frames of that stage of its binding instead of its window — a process seen while it
 *   plays (the dismount while the person swings off), the state of its result holding from its own from on;
 * - clear_of "vehicle": its subject (a person) reads as clear of the vehicle — no pixel of the person's outline inside the
 *   box of the vehicle's outline on the frame — while the vehicle is on the frame (`clear_of`).
 * A light_state result whose value is true (the lamp the source wants lit) is a lit point (`lit_point`).
 * A plan of the requirements of the source (sourceWindows()) reads a result a requirement of results links over the
 * window of the source — visible_from_ms to visible_until_ms, never cut at the end of its step nor moved to a stage —,
 * and a requirement of results that links no result on its reference itself (`ref`, or each part of its region) over
 * its frames, a part on the region of the part regions contract region.part gives it (`part_region`, partRegionOf():
 * the region must_show reads the same part on); each row then names its requirement (`requirement_id`, `mandatory`, `path` /composition/required/<i> for
 * a requirement read on its reference), the share of its points that must be in frame (`min_visible`) and the result
 * of the source it belongs to (`group`, the first of its source_refs): the rows of one group are read on the same
 * counted frames. On such a plan a result no requirement links is what a behavior reaches on its own, not what the
 * source asks to see: it is checked on the state only and is no row here. `end_ms` is the end of the exported frames
 * of a row ([from_ms, end_ms), never the end of the shot) and `source_ms` the window of the source its requirement was
 * made from, [from_ms, to_ms) as the source gives it, kept apart from the exported frames.
 * @param {object} plan
 * @param {object|null} execution
 * @param {{model?:object|null, behaviors?:object|null}|null} library the manifest of the 3D model and the behavior catalogue the execution pins
 * @return {Array<object>}
 */
export function requiredDetails(plan, execution, library = null) {
    const output = (plan && plan.output) || {};
    const fps = Number(output.fps) || 24;
    const count = frameCount(Number(output.duration_ms) || 0, fps);
    const windows = sourceWindows(plan);
    const required = windows && plan.composition && Array.isArray(plan.composition.required) ? plan.composition.required : [];
    const linkedBy = windows ? resultRequirements(plan) : new Map();
    const requirementOf = new Map(required.map((item, index) => [isObject(item) ? item.id : null, { item, index }]));
    const out = [];
    for (const [index, item] of required.entries()) {
        if (!isObject(item) || item.scope !== 'result' || (isObject(item.links) && Array.isArray(item.links.expected_results) && item.links.expected_results.length > 0)) continue;
        const row = requirementRow(item, index, fps);
        const region = isObject(item.region) && item.region.kind === 'result' ? partRegionOf({ region: item.region.part }) : null;
        for (const ref of requirementRefs(item)) {
            out.push({
                index: null, id: row.requirement_id, kind: 'requirement', ref, surface: null,
                from_ms: row.from_ms, end_ms: frameTimeMs(row.last_frame + 1, fps), first_frame: row.first_frame, last_frame: row.last_frame, source_ms: sourceSpan(item),
                min_frames: row.min_frames, path: row.path, key: `${row.path}#${ref}`, detail: null, clear_of: null, lit_point: false,
                binding_id: null, step_id: null, actor: null, event_ids: [],
                requirement_id: row.requirement_id, mandatory: row.mandatory, min_visible: row.min_visible, group: String((item.source_refs || [])[0] ?? row.requirement_id),
                ...(region && /^part:P\d+$/.test(ref) ? { part_region: region } : {}),
            });
        }
    }
    if (!isObject(execution) || !Array.isArray(execution.expected_results)) return out;
    const bindings = new Map((Array.isArray(execution.bindings) ? execution.bindings : []).filter(isObject).map((binding) => [binding.binding_id, binding]));
    const surfaces = new Map((Array.isArray(execution.surface_events) ? execution.surface_events : []).filter(isObject).map((surface) => [surface.id, surface]));
    execution.expected_results.forEach((result, index) => {
        if (!isObject(result) || result.check !== 'state+render' || typeof result.subject !== 'string') return;
        const binding = bindings.get(result.binding_id) || null;
        const reading = resultReading(library && library.behaviors, binding, result);
        const link = windows ? linkedBy.get(result.id) || null : null;
        if (windows && !link) return;
        const requirement = link ? requirementOf.get(link.requirement_id) || null : null;
        const span = reading.during && !windows ? stageSpan(binding, reading.during) : null;
        const from = span ? span.start_ms : (finite(result.visible_from_ms) ? result.visible_from_ms : 0);
        const end = span ? span.end_ms : (windows ? (Number(output.duration_ms) || 0) + 1000 : (binding && finite(binding.end_ms) ? binding.end_ms : Number(output.duration_ms) || 0));
        const [inside, first] = framesInside(from, end, span ? null : (finite(result.visible_until_ms) ? result.visible_until_ms : null), fps, count);
        const last = first + inside - 1;
        const named = typeof result.value === 'string' ? result.value : (isObject(result.value) ? result.value.surface ?? result.value.surface_id ?? null : null);
        const path = `/expected_results/${index}`;
        const part = /^part:(P\d+)$/.exec(result.subject);
        const parts = reading.part_kinds && part ? carriedParts(library && library.model, part[1]).filter((id) => reading.part_kinds.includes(partKind(library.model, id))) : [];
        const row = {
            index,
            id: result.id,
            kind: result.kind,
            ref: result.subject,
            surface: result.kind === 'surface_visible' && named && surfaces.has(named) ? surfaces.get(named) : null,
            from_ms: from,
            end_ms: inside > 0 ? frameTimeMs(last + 1, fps) : from,
            first_frame: first,
            last_frame: last,
            source_ms: requirement ? sourceSpan(requirement.item) : null,
            min_frames: Number.isInteger(result.min_frames) && result.min_frames > 0 ? result.min_frames : 1,
            path,
            key: path,
            detail: null,
            clear_of: reading.clear_of,
            lit_point: result.kind === 'light_state' && result.value === true,
            binding_id: result.binding_id ?? null,
            step_id: binding ? binding.step_id ?? null : null,
            actor: binding ? binding.actor ?? null : null,
            event_ids: Array.isArray(result.event_ids) ? [...result.event_ids] : (binding && Array.isArray(binding.event_ids) ? [...binding.event_ids] : []),
            ...(requirement ? {
                requirement_id: link.requirement_id,
                mandatory: link.mandatory,
                min_visible: finite(requirement.item.min_visible) ? requirement.item.min_visible : DETAIL_IN_FRAME_SHARE,
                group: String((requirement.item.source_refs || [])[0] ?? link.requirement_id),
            } : {}),
        };
        if (parts.length === 0) out.push(row);
        for (const id of parts) out.push({ ...row, ref: `part:${id}`, detail: `part:${id}`, key: `${path}#part:${id}` });
    });
    return out;
}

/** @var {string[]} the vehicle a result may be read clear of */
export const CLEAR_OF = ['vehicle'];

/**
 * How the render layer reads a result: the `render` block of the template of the behavior catalogue it was compiled
 * from — the template of the same kind, counted in the order of results then the results_when that apply, at the
 * number its id ends with (`<binding>.<kind>_<n>`, as Moto3DBehaviorCompiler names it). A block or a key of another
 * shape reads nothing.
 * @param {object|null} catalog the behavior catalogue (format moto-3d-behavior-catalog-v1)
 * @param {object|null} binding the binding of the result
 * @param {object} result an expected result
 * @return {{part_kinds:string[]|null, during:string|null, clear_of:string|null}}
 */
export function resultReading(catalog, binding, result) {
    const none = { part_kinds: null, during: null, clear_of: null };
    const behavior = isObject(catalog) && Array.isArray(catalog.behaviors) && isObject(binding) ? catalog.behaviors.find((entry) => isObject(entry) && entry.id === binding.behavior_id) : null;
    const number = /_(\d+)$/.exec(String(result.id || ''));
    if (!behavior || !number) return none;
    const objects = isObject(binding.objects) ? binding.objects : {};
    const parameters = isObject(binding.parameters) ? binding.parameters : {};
    const defaults = isObject(behavior.parameters) && isObject(behavior.parameters.properties) ? behavior.parameters.properties : {};
    const applies = (template) => {
        const when = isObject(template.when) ? template.when : {};
        const roles = Array.isArray(when.roles) ? when.roles : [];
        const values = isObject(when.parameters) ? when.parameters : {};
        return roles.every((role) => typeof objects[role] === 'string')
            && Object.entries(values).every(([name, allowed]) => Array.isArray(allowed) && allowed.includes(name in parameters ? parameters[name] : (isObject(defaults[name]) ? defaults[name].default : undefined)));
    };
    const active = [
        ...(Array.isArray(behavior.results) ? behavior.results : []).filter(isObject),
        ...(Array.isArray(behavior.results_when) ? behavior.results_when : []).filter((template) => isObject(template) && applies(template)),
    ].filter((template) => template.kind === result.kind);
    const template = active[Number(number[1]) - 1];
    const render = template && isObject(template.render) ? template.render : null;
    if (!render) return none;
    const stages = (Array.isArray(behavior.stages) ? behavior.stages : []).filter(isObject).map((stage) => stage.stage);
    const kinds = isObject(render.read_on) && Array.isArray(render.read_on.part_kinds) && render.read_on.part_kinds.length > 0 && render.read_on.part_kinds.every((kind) => typeof kind === 'string') ? [...render.read_on.part_kinds] : null;
    return {
        part_kinds: kinds,
        during: typeof render.during === 'string' && stages.includes(render.during) ? render.during : null,
        clear_of: CLEAR_OF.includes(render.clear_of) ? render.clear_of : null,
    };
}

/**
 * @param {object|null} binding
 * @param {string} stage
 * @return {{start_ms:number, end_ms:number}|null} the segment of a stage of the binding
 */
function stageSpan(binding, stage) {
    const segment = binding && Array.isArray(binding.segments) ? binding.segments.find((row) => isObject(row) && row.stage === stage) : null;
    return segment && finite(segment.start_ms) && finite(segment.end_ms) ? { start_ms: segment.start_ms, end_ms: segment.end_ms } : null;
}

/**
 * @param {object|null} model
 * @param {string} id
 * @return {string|null} the kind of a part of the model
 */
function partKind(model, id) {
    const part = model && Array.isArray(model.parts) ? model.parts.find((row) => isObject(row) && row.part_id === id) : null;
    return part && typeof part.kind === 'string' ? part.kind : null;
}

/**
 * The parts a joint of a part moves with it: every part of the vehicle steering (vehicle.steering.part_ids) when the
 * part is one of them, else the part and the parts below it in the design (design_parent), present in the model.
 * @param {object|null} model the manifest of the 3D model
 * @param {string} id the subject part
 * @return {string[]} in the order of the model
 */
export function carriedParts(model, id) {
    const parts = model && Array.isArray(model.parts) ? model.parts.filter((row) => isObject(row) && row.present !== false) : [];
    const steering = model && isObject(model.vehicle) && isObject(model.vehicle.steering) && Array.isArray(model.vehicle.steering.part_ids) ? model.vehicle.steering.part_ids : [];
    if (steering.includes(id)) return parts.map((row) => row.part_id).filter((part) => steering.includes(part));
    const below = new Set([id]);
    let grown = true;
    while (grown) {
        grown = false;
        for (const row of parts) if (!below.has(row.part_id) && below.has(row.design_parent)) { below.add(row.part_id); grown = true; }
    }
    return parts.map((row) => row.part_id).filter((part) => below.has(part));
}

/**
 * The heading (degrees) and the frame of the target or rig of a camera function at a state, as the camera rig resolves
 * them: the vehicle and its parts turn with the vehicle, a person or an effector with that person, an object with its own
 * heading; the frame of a part is its world transform, of a person its root on the ground.
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @return {{heading_deg:number, frame:THREE.Matrix4}|null}
 */
function rigAt(compiled, state, ref) {
    const value = String(ref || '');
    const vehicle = new THREE.Matrix4().fromArray(state.vehicle.matrix);
    if (value === 'vehicle') return { heading_deg: state.vehicle.heading_deg, frame: vehicle };
    const person = /^(?:character:|effector:)?(CH\d+)(?:\.[a-z_]+)?$/.exec(value);
    if (person && state.characters[person[1]]) {
        const pose = state.characters[person[1]];
        return { heading_deg: pose.heading_deg, frame: placement(pose.position, pose.heading_deg) };
    }
    const part = /^(?:part:)?(P\d+)$/.exec(value);
    if (part && state.parts[part[1]]) return { heading_deg: state.vehicle.heading_deg, frame: new THREE.Matrix4().fromArray(state.parts[part[1]].world) };
    const objectId = value.replace(/^object:/, '');
    if (compiled.objects.has(objectId) && state.objects[objectId]) {
        return { heading_deg: compiled.objects.get(objectId).def.heading_deg || 0, frame: new THREE.Matrix4().fromArray(state.objects[objectId].world) };
    }
    return null;
}

/**
 * The camera of every exported frame with its motion: linear speed, angular speed of the line of sight (in the world)
 * and acceleration by finite differences on absolute frame times. While a tracking, follow or pov function carries the
 * camera over all the frames compared, the position compared is the one the function holds on its target: the offset
 * from the look point for tracking, that offset turned back by the target heading for follow, the position in the rig
 * frame for pov — a camera riding steadily on a turning target does not move. A speed stands on the first frame of its
 * pair, an acceleration on the middle frame of its triple; null where the frames are missing.
 * @param {object} model
 * @param {object} plan
 * @param {object|null} execution
 * @param {{stateAt?:function(number): object, props?:object|null}} options stateAt = the state function to read the camera from; props = the prop catalogue of the default one
 * @return {Array<{frame:number, t_ms:number, position:number[], look_at:number[], focal_mm:number, relative:string|null, speed_m_s:number|null, angular_deg_s:number|null, accel_m_s2:number|null}>}
 */
export function cameraMotion(model, plan, execution = null, options = {}) {
    const compiled = compilePlan(model, plan);
    const fps = compiled.fps;
    const count = frameCount(compiled.duration_ms, fps);
    const evaluate = options.stateAt || ((t) => stateAt(t, model, plan, execution, { props: options.props || null }));
    const frames = [];
    for (let n = 0; n < count; n++) {
        const t = frameTimeMs(n, fps);
        const state = evaluate(t);
        frames.push({ t, state, camera: state.camera });
    }
    const carrier = (from, to) => {
        let found = null;
        for (const fn of compiled.camera.functions) {
            if (TARGET_FUNCTION_KINDS.includes(fn.kind) && fn.start_ms <= frames[from].t && frames[to].t <= fn.end_ms) found = fn;
        }
        return found;
    };
    const vector = (n, fn) => {
        const { camera, state } = frames[n];
        if (!fn) return camera.position;
        const offset = [camera.position[0] - camera.look_at[0], camera.position[1] - camera.look_at[1], camera.position[2] - camera.look_at[2]];
        if (fn.kind === 'tracking') return offset;
        const rig = rigAt(compiled, state, fn.kind === 'pov' ? fn.params.rig : fn.params.target);
        if (!rig) return offset;
        if (fn.kind === 'follow') return new THREE.Vector3(...offset).applyAxisAngle(new THREE.Vector3(0, 1, 0), (-(rig.heading_deg || 0) * Math.PI) / 180).toArray();
        return new THREE.Vector3(...camera.position).applyMatrix4(rig.frame.clone().invert()).toArray();
    };
    const direction = (n) => new THREE.Vector3(...frames[n].camera.look_at).sub(new THREE.Vector3(...frames[n].camera.position));
    return frames.map(({ t, camera }, n) => {
        let speed = null;
        let angular = null;
        let accel = null;
        let relative = null;
        if (n + 1 < count) {
            const fn = carrier(n, n + 1);
            relative = fn ? fn.kind : null;
            const a = vector(n, fn);
            const b = vector(n + 1, fn);
            speed = Math.hypot(b[0] - a[0], b[1] - a[1], b[2] - a[2]) * fps;
            const da = direction(n);
            const db = direction(n + 1);
            angular = da.lengthSq() > EPS && db.lengthSq() > EPS ? ((da.angleTo(db) * 180) / Math.PI) * fps : 0;
        }
        if (n > 0 && n + 1 < count) {
            const fn = carrier(n - 1, n + 1);
            const p0 = vector(n - 1, fn);
            const p1 = vector(n, fn);
            const p2 = vector(n + 1, fn);
            accel = Math.hypot(p2[0] - 2 * p1[0] + p0[0], p2[1] - 2 * p1[1] + p0[1], p2[2] - 2 * p1[2] + p0[2]) * fps * fps;
        }
        return { frame: n, t_ms: t, position: camera.position, look_at: camera.look_at, focal_mm: camera.focal_mm, relative, speed_m_s: speed, angular_deg_s: angular, accel_m_s2: accel };
    });
}

/**
 * @param {object} plan
 * @param {object} fields
 * @return {object} a problem of CONTRACT §4
 */
function cameraProblem(plan, fields) {
    return executionProblem({ severity: 'error', shot_id: plan && typeof plan.shot_id === 'string' ? plan.shot_id : null, ...fields });
}

/**
 * @param {object} row a row of requiredSubjects(), requiredDetails() or requiredInteractions()
 * @return {object} the requirement a problem of the row fails (requirement_id, mandatory) and its severity: an error for a mandatory requirement, a warning otherwise; nothing for a row of no requirement
 */
function requirementFields(row) {
    if (!isObject(row) || typeof row.requirement_id !== 'string') return {};
    return { requirement_id: row.requirement_id, mandatory: row.mandatory === true, severity: row.mandatory === true ? 'error' : 'warning' };
}

/** @var {Object<string, string>} the Vietnamese name of each boundary the camera leaves */
const ZONE_TEXT = {
    floor: 'ra ngoài sàn của bối cảnh',
    below_floor: 'xuống dưới mặt sàn',
    wall: 'vượt qua mặt trong của tường',
    ceiling: 'cao quá trần phòng',
    camera_zone: 'đứng ngoài mọi vùng camera của địa điểm',
    obstacle_zone: 'đứng trong vùng cấm của địa điểm',
    inside: 'nằm bên trong',
};

/** @var {string} the warning of a solid of the set hidden between the approved camera and what the shot shows */
export const CUTAWAY_CODE = 'camera.cutaway';

/** @var {Object<string, string>} the Vietnamese reason a solid of the set is cut away */
const CUTAWAY_TEXT = {
    inside: 'camera đã duyệt nằm bên trong nó',
    behind_wall: 'camera đã duyệt đứng sau bức tường này',
    outside_zone: 'camera đã duyệt đứng ngoài vùng của nó và vật này chắn đường nhìn',
};

/**
 * The components of the set a shot works with, which a cutaway never hides: every component whose id a value of the
 * execution or of the plan names (a track, an action and its contacts, an attachment, a state, the composition) —
 * as `object:<id>`, as `<id>.<point>` or as the bare id. The environment block, which only places the set, the
 * sources and the notes of the plan are not read.
 * @param {object} compiled compilePlan()
 * @param {object} plan
 * @param {object|null} execution
 * @return {Set<string>} solid refs (frameSolids: `object:<id>`, the id of a wall)
 */
function usedSetRefs(compiled, plan, execution) {
    const ids = compiled.layout.components.filter((component) => component.type !== 'floor').map((component) => String(component.id));
    const used = new Set();
    const named = ids.map((id) => [id, new RegExp(`(^|[^A-Za-z0-9_])${id.replace(/[^A-Za-z0-9_]/g, '\\$&')}($|[^A-Za-z0-9_])`)]);
    const walk = (value) => {
        if (typeof value === 'string') {
            for (const [id, pattern] of named) if (!used.has(id) && pattern.test(value)) used.add(id);
        } else if (Array.isArray(value)) {
            value.forEach(walk);
        } else if (isObject(value)) {
            for (const [key, item] of Object.entries(value)) { walk(key); walk(item); }
        }
    };
    walk(execution);
    for (const key of ['initial_state', 'tracks', 'actions', 'attachments', 'composition', 'final_state']) walk(isObject(plan) ? plan[key] : null);
    return new Set(compiled.layout.components.filter((component) => used.has(String(component.id))).map((component) => (component.type === 'wall' ? component.id : `object:${component.id}`)));
}

/**
 * The cutaway of a shot under a relaxed render policy: the approved camera is never moved, so when it stands outside
 * its allowed space or behind a wall, the solids of the set that stand between it and what the shot shows are hidden
 * for the whole shot — and only those. A frame asks for a cutaway when the camera fails a boundary of the set there
 * (the floor footprint, the inner face of a wall, the ceiling, the camera zones, an obstacle zone: zoneMargins()),
 * stands inside a solid of the set, or has a wall on a sight line. On such a frame every wall and component of the
 * set that holds the camera or crosses the line from the camera to a point in frame of a subject is cut: the
 * subjects of composition.required (each reference of a requirement but one that must stay out of frame), the results
 * read on the rendered frames (requiredDetails()) and the contacts of the interactions (contactElements()), each inside
 * its window, the look point of the camera when the frame has none. A component the shot works with (usedSetRefs()) and
 * the solid of a subject itself are never cut; the vehicle, the props and the people never are. Pure: the same input
 * gives the same cutaway.
 * @param {object} model frozen Moto3DModel
 * @param {object} plan frozen Moto3DShotPlan
 * @param {object|null} execution
 * @param {{tolerances?:object|null, props?:object|null, catalog?:object|null, behaviors?:object|null, samples?:number|number[]|null, stateAt?:function(number): object}} options as cameraProblems(); samples = the exported frames read (every frame by default)
 * @return {{hidden:string[], rows:Array<{ref:string, kind:'wall'|'object', reason:string, first:number, last:number, count:number, t_ms:number, position:number[], boundaries:string[], blocked_points:number, path:string, step_id:string|null, event_ids:string[]}>, kept:string[], frames:number}} hidden = the solid refs to hide, sorted; rows = one per hidden solid with the frames that ask for it; kept = the solids in the way that the shot works with, left standing
 */
export function cutawayOf(model, plan, execution = null, options = {}) {
    const compiled = compilePlan(model, plan);
    const { entry } = cameraTolerances(options.tolerances);
    const fps = compiled.fps;
    const width = plan.output && plan.output.width ? plan.output.width : 1080;
    const height = plan.output && plan.output.height ? plan.output.height : 1920;
    const aspect = width / height;
    const frames = checkedFrames(plan, options.samples);
    const evaluate = options.stateAt || ((t) => stateAt(t, model, plan, execution, { props: options.props || null }));
    const states = frames.map((n) => evaluate(frameTimeMs(n, fps)));
    const zone = cameraZone(plan, model);
    const linked = corridorFrames(states.map((state) => state.camera.position), zone, cameraLimit(entry, 'zone_margin_m').bound, (margin) => !cameraFails(entry, 'zone_margin_m', margin));
    const subjects = requiredSubjects(plan, execution);
    const details = requiredDetails(plan, execution, { model, behaviors: options.behaviors || null });
    const interactions = requiredInteractions(plan);
    const props = options.props || null;
    const catalog = options.catalog || null;
    const walls = new Set(compiled.layout.components.filter((component) => component.type === 'wall').map((component) => component.id));
    const setRefs = new Set(compiled.layout.components.filter((component) => component.type !== 'floor').map((component) => (component.type === 'wall' ? component.id : `object:${component.id}`)));
    const used = usedSetRefs(compiled, plan, execution);
    const found = new Map();
    const kept = new Set();
    frames.forEach((n, index) => {
        const t = frameTimeMs(n, fps);
        const current = states[index];
        const camera = current.camera.position;
        const solids = frameSolids(compiled, current, execution, props, catalog).filter((solid) => solid.kind === 'box' && setRefs.has(solid.ref));
        if (solids.length === 0) return;
        const boundaries = zoneMargins(camera, zone)
            .filter((margin) => margin.reason !== 'below_floor' && !(margin.reason === 'camera_zone' && linked.has(index)) && cameraFails(entry, 'zone_margin_m', margin.margin_m))
            .map((margin) => margin.reason);
        const project = projector(current.camera, aspect);
        const targets = [];
        for (const subject of subjects) {
            if (UNSEEN_SCOPES.includes(subject.scope) || t < subject.from_ms || t > subject.to_ms) continue;
            for (const ref of subject.refs) targets.push({ refs: [ref], points: framed(subjectPoints(compiled, current, ref, execution, props, catalog), project).inFrame });
        }
        for (const detail of details) {
            if (n < detail.first_frame || n > detail.last_frame) continue;
            targets.push({ refs: [detail.ref, ...(detail.surface ? [detail.surface.target] : [])], points: framed(detailPoints(compiled, current, detail, execution, props, catalog), project).inFrame });
        }
        for (const row of interactions) {
            if (n < row.first_frame || n > row.last_frame) continue;
            for (const element of contactElements(compiled, current, execution, row.step_ids, t)) targets.push({ refs: element.own, points: framed(element.points, project).inFrame });
        }
        if (targets.length === 0 && vec3(current.camera.look_at)) targets.push({ refs: [], points: [current.camera.look_at] });
        const hits = new Map();
        for (const target of targets) target.place = ballRound(target.points);
        for (const solid of solids) {
            if (solidContains(camera, solid)) { hits.set(solid.ref, { reason: 'inside', points: 0 }); continue; }
            let points = 0;
            for (const target of targets) {
                if (sightMisses(camera, target.place.centre, solid, target.place.radius) || target.refs.some((ref) => ownSolid(ref, solid, execution))) continue;
                points += target.points.filter((point) => solidBlocks(camera, point, solid)).length;
            }
            if (points > 0) hits.set(solid.ref, { reason: walls.has(solid.ref) ? 'behind_wall' : 'outside_zone', points });
        }
        const asked = boundaries.length > 0 || [...hits.entries()].some(([ref, hit]) => hit.reason === 'inside' || walls.has(ref));
        if (!asked) return;
        for (const [ref, hit] of hits) {
            if (used.has(ref)) { kept.add(ref); continue; }
            const row = found.get(ref);
            if (row) {
                row.last = n;
                row.count += 1;
                row.blocked_points = Math.max(row.blocked_points, hit.points);
                for (const boundary of boundaries) if (!row.boundaries.includes(boundary)) row.boundaries.push(boundary);
                continue;
            }
            const driver = driverAt(compiled, plan, 'position', MOVING_FUNCTION_KINDS, t);
            found.set(ref, { ref, kind: walls.has(ref) ? 'wall' : 'object', reason: hit.reason, first: n, last: n, count: 1, t_ms: t, position: camera, boundaries: [...boundaries], blocked_points: hit.points, path: driver.path, ...stepAt(plan, t) });
        }
    });
    const rows = [...found.values()].sort((a, b) => (a.ref < b.ref ? -1 : 1));
    return { hidden: rows.map((row) => row.ref), rows, kept: [...kept].sort(), frames: frames.length };
}

/**
 * @param {object} plan
 * @param {{rows:Array<object>, frames:number}} cutaway cutawayOf()
 * @param {function(string, object): object} warning how a warning of a code is made from its fields (policyWarning of execution-contract.js bound to the policy)
 * @return {Array<object>} one `camera.cutaway` warning for each solid hidden, at the first frame that asks for it, with the frames, the boundaries the camera fails and the points it freed
 */
export function cutawayProblems(plan, cutaway, warning) {
    return cutaway.rows.map((row) => warning(CUTAWAY_CODE, {
        shot_id: plan && typeof plan.shot_id === 'string' ? plan.shot_id : null,
        step_id: row.step_id, event_ids: row.event_ids, t_ms: row.t_ms, frame: row.first, path: row.path,
        expected: { measure: 'sight_line', camera: 'approved', moved: false },
        actual: { hidden: row.ref, kind: row.kind, reason: row.reason, boundaries: row.boundaries, position: row.position, frames: [row.first, row.last], count: row.count, shot_frames: cutaway.frames, blocked_points: row.blocked_points },
        message: `ẩn ${row.kind === 'wall' ? 'tường' : 'vật'} ${row.ref} của bối cảnh cho cả shot: ${CUTAWAY_TEXT[row.reason]} ở ${row.count} khung (khung ${row.first}–${row.last}${row.boundaries.length > 0 ? `, camera ngoài biên: ${row.boundaries.join(', ')}` : ''}) — camera giữ nguyên số đã duyệt, chỉ vật chắn giữa camera và chủ thể bị ẩn`,
    }));
}

/**
 * Every camera problem of a shot (see the module comment).
 * @param {object} model frozen Moto3DModel
 * @param {object} plan frozen Moto3DShotPlan
 * @param {object|null} execution the execution of the plan; null for a legacy run (no detail is required then)
 * @param {{tolerances?:object|null, props?:object|null, catalog?:object|null, behaviors?:object|null, samples?:number|number[]|null, stateAt?:function(number): object, hidden?:string[]|null}} options tolerances = the tolerances document; props = the prop catalogue; catalog = the environment catalogue (the param defaults the stage builds a component with); behaviors = the behavior catalogue (how a result is read: requiredDetails()); samples = checkedFrames(); stateAt = the state function of the stage (default stateAt of timeline-evaluator.js with the execution); hidden = the solids of the set a cutaway hides (cutawayOf().hidden): they hide nothing and hold no camera, the boundaries of the set are still measured
 * @return {Array<object>}
 */
export function cameraProblems(model, plan, execution = null, options = {}) {
    const compiled = compilePlan(model, plan);
    const { entry, values } = cameraTolerances(options.tolerances);
    const fps = compiled.fps;
    const width = plan.output && plan.output.width ? plan.output.width : 1080;
    const height = plan.output && plan.output.height ? plan.output.height : 1920;
    const aspect = width / height;
    const frames = checkedFrames(plan, options.samples);
    const evaluate = options.stateAt || ((t) => stateAt(t, model, plan, execution, { props: options.props || null }));
    const states = new Map();
    const state = (n) => {
        if (!states.has(n)) states.set(n, evaluate(frameTimeMs(n, fps)));
        return states.get(n);
    };
    const zone = cameraZone(plan, model);
    const linked = corridorFrames(frames.map((n) => state(n).camera.position), zone, cameraLimit(entry, 'zone_margin_m').bound, (margin) => !cameraFails(entry, 'zone_margin_m', margin));
    const safe = (plan.composition && plan.composition.safe_area) || { x: 0, y: 0, w: 1, h: 1 };
    const subjects = requiredSubjects(plan, execution);
    const details = requiredDetails(plan, execution, { model, behaviors: options.behaviors || null });
    const interactions = requiredInteractions(plan);
    const views = requiredViews(plan);
    const sourced = subjects.filter((subject) => Array.isArray(subject.checks));
    const props = options.props || null;
    const catalog = options.catalog || null;
    const cutAway = new Set(Array.isArray(options.hidden) ? options.hidden : []);
    const zoneRuns = new Runs();
    const subjectRuns = new Runs();
    const readable = details.map(() => ({ frames: 0, window: 0, first: null, smallest_px: Infinity, worst_occluded: 0, by: null, fails: { framing: 0, size: 0, occluded: 0 }, passed: new Set() }));
    const held = sourced.map((subject) => ({ window: 0, passed: 0, first: null, failed_at: null, union: new Set(), total: 0, worst_occluded: 0, by: null, smallest_visible: Infinity, smallest_tall: Infinity, smallest_region_px: Infinity, missing: null, covered_frames: 0, covered_by: [], fails: { in_frame: 0, on_frame: 0, occlusion: 0, subject_size: 0, out_of_frame: 0, ...(subject.part_region ? { region_size: 0, region_missing: 0 } : {}), ...(subject.checks.includes('unseen') ? { unseen: 0 } : {}), ...(subject.checks.includes('partly_seen') ? { partly_seen: 0 } : {}), ...(subject.checks.includes('occluded_by') ? { occluded_by: 0 } : {}) } }));
    const touched = interactions.map(() => ({ window: 0, passed: 0, first: null, failed_at: null, no_contact: 0, unseen: 0, occluded: 0, worst_occluded: 0, by: null, worst_element: null }));
    const viewed = views.map(() => ({ window: 0, passed: 0, first: null, failed_at: null, previous: null, worst_off: 0, worst_relative: null, worst_travel_off: 0, worst_travel_relative: null, overhead: 0 }));
    const sampledAt = new Map(frames.map((n, index) => [n, index]));
    const readings = new Map();
    /**
     * What occlusion() finds of a subject on the frame being read, worked out once however many requirements, results and
     * rules hold the same subject to it there.
     * @param {string[]} refs the subject
     * @param {object|null} region the region of the part that is read, when it is one
     * @param {number|null} limit
     * @param {Array<object>} covers the contact patches on it
     * @param {function(): object} read
     * @return {object}
     */
    const readingOf = (refs, region, limit, covers, read) => {
        const asked = JSON.stringify([refs, region, limit, covers.map((cover) => cover.constraint_id)]);
        if (!readings.has(asked)) readings.set(asked, read());
        return readings.get(asked);
    };
    const visited = new Set(frames);
    for (const detail of details) for (let n = Math.max(0, detail.first_frame); n <= detail.last_frame; n++) visited.add(n);
    for (const row of [...sourced, ...interactions, ...views]) for (let n = Math.max(0, row.first_frame); n <= row.last_frame; n++) visited.add(n);
    [...visited].sort((a, b) => a - b).forEach((n) => {
        const t = frameTimeMs(n, fps);
        const current = state(n);
        const camera = current.camera.position;
        const solids = frameSolids(compiled, current, execution, props, catalog).filter((solid) => !cutAway.has(solid.ref));
        const project = projector(current.camera, aspect);
        const index = sampledAt.has(n) ? sampledAt.get(n) : -1;
        readings.clear();
        if (index >= 0) sampledChecks(n, index, t, current, camera, solids, project);
        detailChecks(n, t, current, camera, solids, project);
        requirementChecks(n, t, current, camera, solids, project);
        viewChecks(n, t, current, camera);
    });
    /**
     * The views of the vehicle the source names on a frame of their window (requiredViews()): the camera stands within
     * tolerance_deg of an azimuth of the view from the front of the vehicle (its heading) and, while it moves
     * (VIEW_TRAVEL_MIN_MPS, a displacement since the frame before), from its direction of travel (viewOffset()); a
     * camera over the vehicle has no azimuth and fails the frame.
     * @param {number} n
     * @param {number} t
     * @param {object} current state
     * @param {number[]} camera position
     * @return {void}
     */
    function viewChecks(n, t, current, camera) {
        views.forEach((row, k) => {
            if (n < row.first_frame || n > row.last_frame) return;
            const record = viewed[k];
            const vehicle = current.vehicle.position;
            const moved = record.previous ? [vehicle[0] - record.previous[0], 0, vehicle[2] - record.previous[2]] : null;
            const moving = moved !== null && Number(current.vehicle.speed_mps) >= VIEW_TRAVEL_MIN_MPS && Math.hypot(moved[0], moved[2]) > EPS;
            const offset = viewOffset(vehicle, Number(current.vehicle.heading_deg) || 0, moving ? directionToAzimuth(moved) : null, camera, row.relative_deg);
            record.previous = vehicle;
            record.window += 1;
            if (record.first === null) record.first = { frame: n, t_ms: t };
            if (offset.off_deg === null) record.overhead += 1;
            if (offset.off_deg !== null && offset.off_deg >= record.worst_off) { record.worst_off = offset.off_deg; record.worst_relative = offset.relative_deg; }
            if (offset.travel_off_deg !== null && offset.travel_off_deg >= record.worst_travel_off) { record.worst_travel_off = offset.travel_off_deg; record.worst_travel_relative = offset.travel_relative_deg; }
            const holds = offset.off_deg !== null && offset.off_deg <= row.tolerance_deg + EPS && (offset.travel_off_deg === null || offset.travel_off_deg <= row.tolerance_deg + EPS);
            if (holds) record.passed += 1;
            else if (record.failed_at === null) record.failed_at = { frame: n, t_ms: t };
        });
    }
    /**
     * The requirements of the source on a frame of their window (a plan of sourceWindows()): each subject held to the
     * checks it lists — in_frame (its share of points inside the safe area at least min_visible), on_frame (a point of it
     * in frame), occlusion (occluded_frac within its limit), subject_size (subject_height_frac at least its limit),
     * out_of_frame (no point of it in frame), unseen (no point of it seen: out of frame, or every point in frame hidden or
     * under a patch), partly_seen (a point of it seen and another out of frame, hidden or under a patch; its own far side
     * is neither), occluded_by (a point of it in frame hidden by a solid of its occluders, the vehicle standing for each
     * of its parts; a point out of frame never stands for it) — a frame passing when every check it lists passes, the points in frame
     * added up over the window for union_in_frame; each interaction seen when every element of the contacts of its steps
     * active then (contactElements()) has at least min_visible of its points in frame and is hidden no more than
     * occluded_frac on the same frame. A point of a subject under the patch of a contact that lies on it then
     * (contactCovers(): the cloth on the face it wipes) is neither seen nor hidden — not in the share of occlusion, not
     * added to union_in_frame; the results of the execution (detailChecks()) are read with no patch.
     * @param {number} n
     * @param {number} t
     * @param {object} current state
     * @param {number[]} camera position
     * @param {Array<object>} solids
     * @param {function(number[]): object} project
     * @return {void}
     */
    function requirementChecks(n, t, current, camera, solids, project) {
        sourced.forEach((subject, k) => {
            if (n < subject.first_frame || n > subject.last_frame) return;
            const record = held[k];
            record.window += 1;
            if (record.first === null) record.first = { frame: n, t_ms: t };
            const region = subject.part_region || null;
            const regions = region ? subject.refs.map((ref) => regionPoints(compiled, current, ref, region)) : null;
            const points = regions ? regions.flatMap((row) => row.points) : subject.refs.flatMap((ref) => subjectPoints(compiled, current, ref, execution, props, catalog));
            const missing = regions ? regions.map((row) => row.missing).find((value) => value !== null) || null : null;
            if (missing) record.missing = missing;
            record.total = Math.max(record.total, points.length);
            const covers = contactCovers(compiled, current, execution, props, options.tolerances || null, subject.refs);
            const onFrame = [];
            let inSafe = 0;
            points.forEach((point, i) => {
                const at = project(point);
                if (!at.front) return;
                if (at.x >= 0 && at.x <= 1 && at.y >= 0 && at.y <= 1) {
                    onFrame.push(point);
                    if (!covers.some((cover) => underCover(camera, point, cover))) record.union.add(i);
                }
                if (at.x >= safe.x && at.x <= safe.x + safe.w && at.y >= safe.y && at.y <= safe.y + safe.h) inSafe += 1;
            });
            const visible = points.length > 0 ? inSafe / points.length : 0;
            const seen = framed(points, project);
            const tall = seen.rect ? seen.rect.y1 - seen.rect.y0 : 0;
            const assembly = region && region.kind === 'exposed' ? (solid) => /^part:/.test(solid.ref) : null;
            const limit = subject.checks.some((check) => ['unseen', 'partly_seen', 'occluded_by'].includes(check)) ? null : cameraLimit(entry, 'occluded_frac').bound;
            const hidden = onFrame.length > 0
                ? readingOf(subject.refs, region, limit, covers, () => occlusion(camera, onFrame, solids, (solid) => subject.refs.some((ref) => ownSolid(ref, solid, execution)), covers, subject.refs.some((ref) => /^part:/.test(ref)), assembly, limit))
                : { fraction: null, by: null, covered: 0 };
            if (hidden.covered > 0) {
                record.covered_frames += 1;
                record.covered_by = [...new Set([...record.covered_by, ...covers.map((cover) => cover.constraint_id)])].sort();
            }
            const shown = Array.isArray(hidden.seen) ? framed(hidden.seen, project).rect : null;
            const regionPx = shown ? Math.max((shown.x1 - shown.x0) * width, (shown.y1 - shown.y0) * height) : 0;
            const seenPoints = onFrame.length === 0 ? 0 : Array.isArray(hidden.seen) ? hidden.seen.length : Math.max(0, hidden.total - hidden.blocked);
            const partly = seenPoints > 0 && (points.length > onFrame.length || hidden.blocked + hidden.covered > 0);
            const failed = [];
            if (missing) failed.push('region_missing');
            if (subject.checks.includes('in_frame') && visible < subject.min_visible - EPS) failed.push('in_frame');
            if (subject.checks.includes('on_frame') && onFrame.length === 0) failed.push('on_frame');
            if (subject.checks.includes('occlusion') && hidden.fraction !== null && cameraFails(entry, 'occluded_frac', hidden.fraction)) failed.push('occlusion');
            if (subject.checks.includes('subject_size') && cameraFails(entry, 'subject_height_frac', tall)) failed.push('subject_size');
            if (subject.checks.includes('region_size') && cameraFails(entry, 'detail_px', regionPx)) failed.push('region_size');
            if (subject.checks.includes('out_of_frame') && onFrame.length > 0) failed.push('out_of_frame');
            if (subject.checks.includes('unseen') && seenPoints > 0) failed.push('unseen');
            if (subject.checks.includes('partly_seen') && !partly) failed.push('partly_seen');
            if (subject.checks.includes('occluded_by') && !((hidden.by_refs || []).some((ref) => (subject.occluders || []).some((occluder) => occluder === ref || (occluder === 'vehicle' && /^part:/.test(ref)))))) failed.push('occluded_by');
            if (subject.checks.includes('region_size')) record.smallest_region_px = Math.min(record.smallest_region_px, regionPx);
            record.smallest_visible = Math.min(record.smallest_visible, visible);
            record.smallest_tall = Math.min(record.smallest_tall, tall);
            if (hidden.fraction !== null && hidden.fraction > record.worst_occluded) { record.worst_occluded = hidden.fraction; record.by = hidden.by; }
            for (const check of failed) record.fails[check] += 1;
            if (failed.length === 0) record.passed += 1;
            else if (record.failed_at === null) record.failed_at = { frame: n, t_ms: t };
        });
        interactions.forEach((row, k) => {
            if (n < row.first_frame || n > row.last_frame) return;
            const record = touched[k];
            record.window += 1;
            if (record.first === null) record.first = { frame: n, t_ms: t };
            const elements = contactElements(compiled, current, execution, row.step_ids, t, solids);
            let ok = elements.length > 0;
            if (!ok) record.no_contact += 1;
            for (const element of elements) {
                const inFrame = framed(element.points, project).inFrame;
                const hidden = occlusion(camera, inFrame, solids, (solid) => element.own.some((ref) => ownSolid(ref, solid, execution)));
                if (hidden.fraction !== null && hidden.fraction > record.worst_occluded) { record.worst_occluded = hidden.fraction; record.by = hidden.by; record.worst_element = element.name; }
                if (inFrame.length / element.points.length < row.min_visible - EPS) {
                    if (ok) record.unseen += 1;
                    ok = false;
                } else if (hidden.fraction !== null && cameraFails(entry, 'occluded_frac', hidden.fraction)) {
                    if (ok) record.occluded += 1;
                    ok = false;
                }
            }
            if (ok) record.passed += 1;
            else if (record.failed_at === null) record.failed_at = { frame: n, t_ms: t };
        });
    }
    /**
     * The zone and subject rules on a sampled frame.
     * @param {number} n
     * @param {number} index place of the frame among the sampled frames (consecutive samples make one run)
     * @param {number} t
     * @param {object} current state
     * @param {number[]} camera position
     * @param {Array<object>} solids
     * @param {function(number[]): object} project
     * @return {void}
     */
    function sampledChecks(n, index, t, current, camera, solids, project) {
        const margins = zoneMargins(camera, zone);
        for (const solid of solids) {
            if (solid.kind === 'box' && !/^(object|part|tool):/.test(solid.ref)) continue;
            margins.push({ reason: 'inside', ref: solid.ref, margin_m: solidMargin(camera, solid) });
        }
        for (const margin of margins) {
            if (margin.reason === 'camera_zone' && linked.has(index)) continue;
            if (cameraFails(entry, 'zone_margin_m', margin.margin_m)) zoneRuns.add(`${margin.reason}|${margin.ref}`, index, n, -margin.margin_m, { ...margin, t_ms: t, position: camera });
        }
        for (const subject of subjects) {
            if (Array.isArray(subject.checks) || t < subject.from_ms || t > subject.to_ms) continue;
            const points = subjectPoints(compiled, current, subject.ref, execution, props, catalog);
            if (points.length === 0) continue;
            const seen = framed(points, project);
            let inSafe = 0;
            for (const point of points) {
                const at = project(point);
                if (at.front && at.x >= safe.x && at.x <= safe.x + safe.w && at.y >= safe.y && at.y <= safe.y + safe.h) inSafe += 1;
            }
            const visible = inSafe / points.length;
            if (visible < subject.min_visible) {
                subjectRuns.add(`framing|${subject.index}`, index, n, subject.min_visible - visible, { subject, reason: 'framing', value: visible, t_ms: t });
            }
            const tall = seen.rect ? seen.rect.y1 - seen.rect.y0 : 0;
            if (cameraFails(entry, 'subject_height_frac', tall)) {
                subjectRuns.add(`size|${subject.index}`, index, n, -tall, { subject, reason: 'size', value: tall, t_ms: t });
            }
            const mine = (solid) => ownSolid(subject.ref, solid, execution);
            const limit = cameraLimit(entry, 'occluded_frac').bound;
            const hidden = (SCREEN_SUBJECT.test(subject.ref) ? screenOcclusion(current.camera, aspect, solids, mine, limit) : null)
                ?? occlusion(camera, seen.inFrame, solids, mine, [], /^part:/.test(subject.ref), null, limit);
            if (hidden.fraction !== null && cameraFails(entry, 'occluded_frac', hidden.fraction)) {
                subjectRuns.add(`occluded|${subject.index}`, index, n, hidden.fraction, { subject, reason: 'occluded', value: hidden.fraction, by: hidden.by, t_ms: t });
            }
        }
    }
    /**
     * The readability of every required detail whose window holds the frame: every exported frame of a window is read,
     * so min_frames is counted on the frames the file shows, not on the samples.
     * @param {number} n
     * @param {number} t
     * @param {object} current state
     * @param {number[]} camera position
     * @param {Array<object>} solids
     * @param {function(number[]): object} project
     * @return {void}
     */
    function detailChecks(n, t, current, camera, solids, project) {
        details.forEach((detail, k) => {
            if (n < detail.first_frame || n > detail.last_frame) return;
            const record = readable[k];
            record.window += 1;
            if (record.first === null) record.first = { frame: n, t_ms: t };
            const region = detail.part_region || null;
            const reached = region ? regionPoints(compiled, current, detail.ref, region) : null;
            if (reached && reached.missing) {
                record.missing = reached.missing;
                record.fails.missing = (record.fails.missing || 0) + 1;
                return;
            }
            const points = reached ? reached.points : detailPoints(compiled, current, detail, execution, props, catalog);
            if (detail.clear_of) {
                const person = /^character:(CH\d+)$/.exec(detail.ref);
                const shown = !person || !current.characters[person[1]] || current.characters[person[1]].visible !== false;
                const bike = framed(subjectPoints(compiled, current, detail.clear_of, execution, props), project).rect;
                const inside = bike ? points.map(project).filter((at) => at.front && at.x >= bike.x0 && at.x <= bike.x1 && at.y >= bike.y0 && at.y <= bike.y1).length : 0;
                record.overlap = Math.max(record.overlap || 0, inside);
                if (!shown) record.fails.vanished = (record.fails.vanished || 0) + 1;
                else if (!bike) record.fails.framing += 1;
                else if (inside > 0) record.fails.beside = (record.fails.beside || 0) + 1;
                else { record.frames += 1; record.passed.add(n); }
                return;
            }
            if (points.length === 0) {
                record.fails.framing += 1;
                return;
            }
            const seen = framed(points, project);
            const target = detail.surface ? detail.surface.target : detail.ref;
            const assembly = region && region.kind === 'exposed' ? (solid) => /^part:/.test(solid.ref) : null;
            const limit = cameraLimit(entry, 'occluded_frac').bound;
            const mine = (solid) => ownSolid(target, solid, execution) || ownSolid(detail.ref, solid, execution);
            const read = () => occlusion(camera, seen.inFrame, solids, mine, [], !detail.surface && /^part:/.test(detail.ref), assembly, limit);
            // A result read on a whole subject is measured on its pixels (its own reading of the frame, apart from the samples
            // a requirement of the source reads the same subject on); a mark, a point, a lit lens or a region on its samples.
            const whole = !detail.surface && !detail.lit_point && !region && SCREEN_SUBJECT.test(detail.ref);
            const hidden = whole ? readingOf([`screen:${detail.ref}`], null, limit, [], () => screenOcclusion(current.camera, aspect, solids, mine, limit) ?? read())
                : (detail.surface || seen.inFrame.length === 0 ? read() : readingOf([detail.ref], region, limit, [], read));
            const shown = assembly ? (Array.isArray(hidden.seen) ? framed(hidden.seen, project).rect : null) : seen.rect;
            const px = shown ? Math.max((shown.x1 - shown.x0) * width, (shown.y1 - shown.y0) * height) : 0;
            record.smallest_px = Math.min(record.smallest_px, px);
            if (hidden.fraction !== null && hidden.fraction > record.worst_occluded) { record.worst_occluded = hidden.fraction; record.by = hidden.by; }
            if (seen.inFrame.length / points.length < (finite(detail.min_visible) ? detail.min_visible : DETAIL_IN_FRAME_SHARE) - EPS) record.fails.framing += 1;
            else if (!detail.lit_point && cameraFails(entry, 'detail_px', px)) record.fails.size += 1;
            else if (hidden.fraction !== null && cameraFails(entry, 'occluded_frac', hidden.fraction)) record.fails.occluded += 1;
            else { record.frames += 1; record.passed.add(n); }
        });
    }
    const problems = [];
    for (const run of zoneRuns.list()) {
        const data = run.data;
        const driver = driverAt(compiled, plan, 'position', MOVING_FUNCTION_KINDS, data.t_ms);
        const where = `${ZONE_TEXT[data.reason]}${data.ref ? ` ${data.ref}` : ''}`;
        const fix = data.reason === 'camera_zone' || data.reason === 'obstacle_zone'
            ? `sửa ${sourceText(driver)} hoặc vùng của địa điểm đã duyệt`
            : `sửa ${sourceText(driver)}${data.reason === 'inside' ? ' hoặc vị trí của vật đó trong nguồn' : ' hoặc kích thước địa điểm đã duyệt'}`;
        problems.push(cameraProblem(plan, {
            code: 'camera.zone_exit',
            ...stepAt(plan, data.t_ms),
            t_ms: data.t_ms,
            frame: run.first,
            path: driver.path,
            expected: { measure: 'zone_margin_m', boundary: data.reason, ref: data.ref, min_margin_m: cameraLimit(entry, 'zone_margin_m').bound },
            actual: { position: data.position, zone_margin_m: -run.worst, worst_frame: run.worst_frame, frames: [run.first, run.last], count: run.count },
            message: `camera ${where} từ khung ${run.first} (${fixed(data.t_ms, 0)} ms) tới khung ${run.last}: ở ${show(data.position)}, cách biên ${fixed(-run.worst, 3)} m (cần ≥ ${fixed(cameraLimit(entry, 'zone_margin_m').bound, 3)} m) — camera được kiểm, không tự dời; ${fix}`,
        }));
    }
    for (const run of subjectRuns.list()) {
        const { subject, reason, value } = run.data;
        const driver = driverAt(compiled, plan, 'look_at', reason === 'size' ? [...TURNING_FUNCTION_KINDS, 'zoom'] : TURNING_FUNCTION_KINDS, run.data.t_ms);
        const base = { ...stepAt(plan, run.data.t_ms), t_ms: run.data.t_ms, frame: run.first, path: subject.path };
        const span = `từ khung ${run.first} (${fixed(run.data.t_ms, 0)} ms) tới khung ${run.last}`;
        if (reason === 'occluded') {
            problems.push(cameraProblem(plan, {
                code: 'camera.obstructed', ...base,
                expected: { measure: 'occluded_frac', subject: subject.ref, max_occluded_frac: values.max_occluded_frac },
                actual: { occluded_frac: value, worst: run.worst, worst_frame: run.worst_frame, by: run.data.by, frames: [run.first, run.last], count: run.count },
                message: `${subject.ref} bị ${run.data.by || 'vật khác'} che ${fixed(value * 100, 0)}% (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%) ${span} — sửa ${sourceText(driver)} hoặc vị trí người/vật trong nguồn của shot, không tự dời camera`,
            }));
        } else if (reason === 'framing') {
            problems.push(cameraProblem(plan, {
                code: 'camera.subject_unreadable', ...base,
                expected: { measure: 'min_visible', subject: subject.ref, min_visible: subject.min_visible, safe_area: safe },
                actual: { visible: value, worst_frame: run.worst_frame, frames: [run.first, run.last], count: run.count },
                message: `${subject.ref} chỉ thấy ${fixed(value * 100, 0)}% trong vùng an toàn của khung (cần ${fixed(subject.min_visible * 100, 0)}%) ${span} — sửa ${sourceText(driver)} hoặc composition của shot, không tự dời camera`,
            }));
        } else {
            problems.push(cameraProblem(plan, {
                code: 'camera.subject_unreadable', ...base,
                expected: { measure: 'subject_height_frac', subject: subject.ref, min_subject_height_frac: values.min_subject_height_frac },
                actual: { subject_height_frac: value, smallest: -run.worst, worst_frame: run.worst_frame, frames: [run.first, run.last], count: run.count },
                message: `${subject.ref} chỉ cao ${fixed(value * 100, 1)}% khung (cần ít nhất ${fixed(values.min_subject_height_frac * 100, 1)}%) ${span} — sửa ${sourceText(driver)} (cỡ cảnh, ống kính, khoảng cách), không tự dời camera`,
            }));
        }
    }
    details.forEach((detail, k) => {
        const record = readable[k];
        if (record.frames >= detail.min_frames) return;
        const at = record.first || { frame: null, t_ms: detail.from_ms };
        const driver = driverAt(compiled, plan, 'look_at', TURNING_FUNCTION_KINDS, at.t_ms);
        const occluded = record.fails.occluded > 0 && record.fails.occluded >= record.fails.size && record.fails.occluded >= record.fails.framing;
        const smallest = Number.isFinite(record.smallest_px) ? record.smallest_px : 0;
        const what = detail.kind === 'requirement'
            ? `kết quả nguồn ${detail.group} (${detail.requirement_id}: ${detail.ref} đọc trên ${detail.part_region ? `vùng ${detail.part_region.kind} của nó, như must_show đọc cùng part` : 'chính nó'})`
            : `kết quả ${detail.id} (${detail.kind} của ${detail.ref}${detail.surface ? `, dấu ${detail.surface.id}` : ''}${detail.requirement_id ? `, yêu cầu ${detail.requirement_id}` : ''})`;
        const exported = record.window > 0 ? `${record.window} khung xuất ${detail.first_frame}–${detail.last_frame} (${fixed(frameTimeMs(detail.first_frame, fps), 0)}–${fixed(frameTimeMs(detail.last_frame, fps), 0)} ms)` : '0 khung xuất';
        const counted = `${record.frames}/${detail.min_frames} khung cần (trong ${exported}${detail.source_ms ? ` của cửa sổ nguồn ${fixed(detail.source_ms[0], 0)}–${fixed(detail.source_ms[1], 0)} ms` : ` của khoảng ${fixed(detail.from_ms, 0)}–${fixed(detail.end_ms, 0)} ms`})`;
        const owner = requirementFields(detail);
        const share = finite(detail.min_visible) ? detail.min_visible : DETAIL_IN_FRAME_SHARE;
        if (detail.clear_of) {
            problems.push(cameraProblem(plan, {
                ...owner,
                code: 'camera.detail_unreadable', step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, binding_id: detail.binding_id, t_ms: at.t_ms, frame: at.frame, path: detail.path,
                expected: { measure: 'clear_of', result: detail.id, subject: detail.ref, clear_of: detail.clear_of, max_overlap_points: 0, min_frames: detail.min_frames },
                actual: { readable_frames: record.frames, window_frames: record.window, worst_overlap_points: record.overlap || 0, failed: { ...record.fails } },
                message: `${what}: ${detail.ref} vẫn ở trong khung bao của xe (${record.overlap || 0} điểm của người trong hộp bao của xe) nên xe chỉ đứng một mình ở ${counted}${record.fails.vanished ? `, ${record.fails.vanished} khung người bị ẩn` : ''} — sửa thời lượng step, phía người bước ra hoặc ${sourceText(driver)}, không tự dời người hay camera`,
            }));
            return;
        }
        if (record.fails.missing > 0) {
            problems.push(cameraProblem(plan, {
                ...owner,
                code: 'camera.detail_unreadable', step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, binding_id: detail.binding_id, t_ms: at.t_ms, frame: at.frame, path: detail.path,
                expected: { measure: 'region', subject: detail.ref, region: detail.part_region.kind, min_frames: detail.min_frames },
                actual: { readable_frames: record.frames, window_frames: record.window, missing: record.missing, failed: { ...record.fails } },
                message: `${what}: model không cho vùng ${detail.part_region.kind} của ${detail.ref} (thiếu ${record.missing}) ở ${record.fails.missing} khung nên chỉ đọc được ở ${counted} — không thay bằng cả part; sửa model đang dùng`,
            }));
            return;
        }
        if (detail.lit_point) {
            problems.push(cameraProblem(plan, {
                ...owner,
                code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable', step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, binding_id: detail.binding_id, t_ms: at.t_ms, frame: at.frame, path: detail.path,
                expected: { measure: occluded ? 'occluded_frac' : 'lit_point', result: detail.id, subject: detail.ref, min_frames: detail.min_frames, max_occluded_frac: values.max_occluded_frac, in_frame_share: share },
                actual: { readable_frames: record.frames, window_frames: record.window, worst_occluded_frac: record.worst_occluded, by: record.by, failed: { ...record.fails } },
                message: occluded
                    ? `${what}: chấm sáng của ${detail.ref} bị ${record.by || 'vật khác'} che (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ thấy ở ${counted} — sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                    : `${what}: chấm sáng của ${detail.ref} chỉ thấy ở ${counted}${record.window === 0 ? ': không có khung xuất nào trong khoảng đó' : `, ${record.fails.framing} khung đèn không nằm trong khung hình`} — sửa ${sourceText(driver)} hoặc thời lượng step trong nguồn, không tự dời camera`,
            }));
            return;
        }
        problems.push(cameraProblem(plan, {
            ...owner,
            code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
            step_id: detail.step_id,
            actor: detail.actor,
            event_ids: detail.event_ids,
            binding_id: detail.binding_id,
            t_ms: at.t_ms,
            frame: at.frame,
            path: detail.path,
            expected: { measure: occluded ? 'occluded_frac' : 'detail_px', result: detail.id, subject: detail.ref, min_frames: detail.min_frames, min_detail_px: values.min_detail_px, max_occluded_frac: values.max_occluded_frac, in_frame_share: share },
            actual: { readable_frames: record.frames, window_frames: record.window, smallest_px: smallest, worst_occluded_frac: record.worst_occluded, by: record.by, failed: { ...record.fails } },
            message: occluded
                ? `${what} ${record.by === detail.ref ? (detail.part_region && detail.part_region.kind === 'lens' ? 'có mặt kính quay khỏi camera — vỏ của chính đèn che' : 'quay mặt khuất về camera — chính nó che') : `bị ${record.by || 'vật khác'} che`} (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ đọc được ở ${counted} — sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                : `${what} chỉ đọc được ở ${counted}: ${record.window === 0 ? 'không có khung xuất nào trong khoảng đó' : `nhỏ nhất ${fixed(smallest, 0)} px (cần ${values.min_detail_px} px), ${record.fails.framing} khung có ít hơn ${fixed(share * 100, 0)}% điểm trong khung hình`} — sửa ${sourceText(driver)} hoặc thời lượng step trong nguồn, không tự dời camera`,
        }));
    });
    const groups = new Map();
    details.forEach((detail, k) => {
        if (typeof detail.group !== 'string') return;
        if (!groups.has(detail.group)) groups.set(detail.group, []);
        groups.get(detail.group).push(k);
    });
    for (const [group, members] of groups) {
        if (members.length < 2 || members.some((k) => readable[k].frames < details[k].min_frames)) continue;
        const needed = Math.max(...members.map((k) => details[k].min_frames));
        const together = [...readable[members[0]].passed].filter((n) => members.every((k) => readable[k].passed.has(n))).sort((a, b) => a - b);
        if (together.length >= needed) continue;
        const lead = details[members[0]];
        const at = readable[members[0]].first || { frame: null, t_ms: lead.from_ms };
        const driver = driverAt(compiled, plan, 'look_at', TURNING_FUNCTION_KINDS, at.t_ms);
        problems.push(cameraProblem(plan, {
            ...requirementFields(lead),
            code: 'camera.detail_unreadable', step_id: lead.step_id, actor: lead.actor, event_ids: lead.event_ids, binding_id: lead.binding_id, t_ms: at.t_ms, frame: at.frame, path: lead.path,
            expected: { measure: 'simultaneous', group, requirements: [...new Set(members.map((k) => details[k].requirement_id))], subjects: members.map((k) => details[k].ref), min_frames: needed },
            actual: { together_frames: together.length, frames: together, readable_frames: Object.fromEntries(members.map((k) => [details[k].key, readable[k].frames])) },
            message: `kết quả nguồn ${group}: ${members.map((k) => details[k].ref).join(', ')} mỗi thứ đọc được riêng nhưng chỉ cùng đọc được ở ${together.length}/${needed} khung — các thành phần của một kết quả phải cùng đạt trên những khung được tính; sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`,
        }));
    }
    sourced.forEach((subject, k) => {
        const record = held[k];
        const unionShare = record.total > 0 ? record.union.size / record.total : 0;
        const unionOk = !subject.checks.includes('union_in_frame') || unionShare >= subject.min_visible - EPS;
        const needed = countedFrames(plan) ? subject.min_frames : Math.min(subject.min_frames, Math.max(record.window, 1));
        if (record.passed >= needed && unionOk) return;
        const worst = Object.entries(record.fails).sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : 1))[0];
        const check = record.passed < needed ? (record.missing ? 'region_missing' : worst[1] > 0 ? worst[0] : 'measured_frames') : 'union_in_frame';
        const at = record.failed_at || record.first || { frame: subject.first_frame, t_ms: subject.from_ms };
        const driver = driverAt(compiled, plan, 'look_at', check === 'subject_size' ? [...TURNING_FUNCTION_KINDS, 'zoom'] : TURNING_FUNCTION_KINDS, at.t_ms);
        const code = check === 'occlusion' ? 'camera.obstructed'
            : check === 'out_of_frame' || check === 'unseen' || check === 'partly_seen' || check === 'occluded_by' ? 'camera.framing_mismatch'
                : check === 'union_in_frame' || subject.scope === 'detail' ? 'camera.detail_unreadable' : 'camera.subject_unreadable';
        const span = `khung ${subject.first_frame}–${subject.last_frame} (${fixed(subject.from_ms, 0)}–${fixed(subject.to_ms, 0)} ms)`;
        const counted = `${record.passed}/${needed} khung cần đạt (trong ${record.window} khung của ${span})`;
        const text = {
            in_frame: `${subjectText(subject)} không nằm trọn trong vùng an toàn của khung (ít nhất ${fixed(Number.isFinite(record.smallest_visible) ? record.smallest_visible * 100 : 0, 0)}%, cần ${fixed(subject.min_visible * 100, 0)}%) — đạt ở ${counted}`,
            on_frame: `${subjectText(subject)} không có mặt trong khung ở ${record.fails.on_frame} khung — đạt ở ${counted}`,
            occlusion: subject.refs.includes(record.by)
                ? `${subject.part_region && subject.part_region.kind === 'lens' ? `mặt kính của ${subjectText(subject)} quay khỏi camera — vỏ của chính đèn che` : `${subjectText(subject)} quay mặt khuất về camera — chính nó che`} tới ${fixed(record.worst_occluded * 100, 0)}% (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%) — đạt ở ${counted}`
                : `${subjectText(subject)} bị ${record.by || 'vật khác'} che tới ${fixed(record.worst_occluded * 100, 0)}% (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%) — đạt ở ${counted}`,
            subject_size: `${subjectText(subject)} chỉ cao ${fixed(Number.isFinite(record.smallest_tall) ? record.smallest_tall * 100 : 0, 1)}% khung (cần ít nhất ${fixed(values.min_subject_height_frac * 100, 1)}%) — đạt ở ${counted}`,
            out_of_frame: `${subjectText(subject)} phải ở ngoài khung nhưng có mặt ở ${record.fails.out_of_frame} khung của ${span}`,
            unseen: `${subjectText(subject)} phải khuất (ngoài khung hoặc bị che hết) nhưng vẫn thấy được ở ${record.fails.unseen} khung của ${span}`,
            partly_seen: `${subjectText(subject)} phải chỉ thấy một phần nhưng ở ${record.fails.partly_seen} khung của ${span} thấy trọn hoặc không thấy chút nào`,
            occluded_by: `${subjectText(subject)} phải bị ${(subject.occluders || []).join(', ')} che nhưng ở ${record.fails.occluded_by} khung của ${span} không có điểm nào của nó bị vật đó che (cắt biên khung không thay cho che)`,
            union_in_frame: `camera quét ${subjectText(subject)} nhưng cộng dồn cả cửa sổ chỉ thấy ${fixed(unionShare * 100, 0)}% điểm của nó (cần ${fixed(subject.min_visible * 100, 0)}%)`,
            region_size: `phần kết cấu lộ ra của ${subjectText(subject)} chỉ thấy được ${fixed(Number.isFinite(record.smallest_region_px) ? record.smallest_region_px : 0, 0)} px (cần ít nhất ${values.min_detail_px} px, đo trên phần thấy được, không trên cả part) — đạt ở ${counted}`,
            region_missing: `model không cho vùng ${subject.part_region ? subject.part_region.kind : ''} của ${subjectText(subject)} (${{ lens: 'không có mặt kính đèn', anchors: `thiếu anchor ${subject.part_region ? subject.part_region.anchors.join(', ') : ''} của binding`, span: 'không có bề mặt nào giữa hai anchor', exposed: 'không có mesh' }[record.missing] || record.missing}) — không thay bằng cả part, không đạt ở khung nào`,
            measured_frames: `${subjectText(subject)} chỉ được đo ở ${record.window}/${needed} khung cần đạt của ${span} — số khung cần đạt không giảm theo số khung đã đo`,
        }[check];
        problems.push(cameraProblem(plan, {
            ...requirementFields(subject),
            code, ...stepAt(plan, at.t_ms), t_ms: at.t_ms, frame: at.frame, path: subject.path,
            expected: { measure: check, requirement: subject.requirement_id, scope: subject.scope, aggregation: subject.aggregation, checks: subject.checks, subjects: subject.refs, ...(subject.active_of ? { active_of: subject.active_of } : {}), ...(subject.part_region ? { region: subject.part_region.kind, min_detail_px: values.min_detail_px } : {}), min_frames: needed, min_visible: subject.min_visible, safe_area: safe, max_occluded_frac: values.max_occluded_frac, min_subject_height_frac: values.min_subject_height_frac },
            actual: { passed_frames: record.passed, window_frames: record.window, failed: { ...record.fails }, union_visible: unionShare, smallest_visible: Number.isFinite(record.smallest_visible) ? record.smallest_visible : null, smallest_height_frac: Number.isFinite(record.smallest_tall) ? record.smallest_tall : null, worst_occluded_frac: record.worst_occluded, by: record.by, ...(record.covered_frames > 0 ? { contact_covered_frames: record.covered_frames, contact_covers: record.covered_by } : {}), ...(subject.part_region ? { smallest_region_px: Number.isFinite(record.smallest_region_px) ? record.smallest_region_px : null, missing: record.missing } : {}) },
            message: `yêu cầu ${subject.requirement_id}: ${text} — sửa ${sourceText(driver)} hoặc vị trí người/vật trong nguồn của shot, không tự dời camera`,
        }));
    });
    interactions.forEach((row, k) => {
        const record = touched[k];
        const needed = countedFrames(plan) ? row.min_frames : Math.min(row.min_frames, Math.max(record.window, 1));
        if (record.passed >= needed) return;
        const at = record.failed_at || record.first || { frame: row.first_frame, t_ms: row.from_ms };
        const driver = driverAt(compiled, plan, 'look_at', TURNING_FUNCTION_KINDS, at.t_ms);
        const occluded = record.occluded > 0 && record.occluded >= record.unseen;
        problems.push(cameraProblem(plan, {
            ...requirementFields(row),
            code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable', ...stepAt(plan, at.t_ms), t_ms: at.t_ms, frame: at.frame, path: row.path,
            expected: { measure: 'contact_visible', requirement: row.requirement_id, steps: row.step_ids, target: row.ref, min_frames: needed, min_visible: row.min_visible, max_occluded_frac: values.max_occluded_frac },
            actual: { passed_frames: record.passed, window_frames: record.window, no_contact_frames: record.no_contact, unseen_frames: record.unseen, occluded_frames: record.occluded, worst_occluded_frac: record.worst_occluded, by: record.by, worst_element: record.worst_element },
            message: `yêu cầu ${row.requirement_id}: tay, đầu dụng cụ và điểm chạm của ${row.step_ids.join(', ')} chỉ cùng thấy rõ ở ${record.passed}/${needed} khung (trong ${record.window} khung ${row.first_frame}–${row.last_frame}; ${record.no_contact} khung chưa có tiếp xúc, ${record.unseen} khung ra ngoài khung, ${record.occluded} khung bị ${record.by || 'vật khác'} che tới ${fixed(record.worst_occluded * 100, 0)}%) — sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`,
        }));
    });
    views.forEach((row, k) => {
        const record = viewed[k];
        const needed = countedFrames(plan) ? row.min_frames : Math.min(row.min_frames, Math.max(record.window, 1));
        if (record.passed >= needed) return;
        const at = record.failed_at || record.first || { frame: row.first_frame, t_ms: row.from_ms };
        const driver = driverAt(compiled, plan, 'look_at', TURNING_FUNCTION_KINDS, at.t_ms);
        const allowed = row.relative_deg.map((value) => `${fixed(value, 0)}°`).join(' hoặc ');
        const travel = record.worst_travel_relative === null ? '' : `, ở ${fixed(record.worst_travel_relative, 0)}° so với hướng chạy (lệch ${fixed(record.worst_travel_off, 0)}°)`;
        problems.push(cameraProblem(plan, {
            ...requirementFields(row),
            code: 'camera.framing_mismatch', ...stepAt(plan, at.t_ms), t_ms: at.t_ms, frame: at.frame, path: row.path,
            expected: { measure: 'view_direction', requirement: row.requirement_id, view: row.view, relative_deg: row.relative_deg, tolerance_deg: row.tolerance_deg, min_frames: needed },
            actual: { passed_frames: record.passed, window_frames: record.window, worst_off_deg: record.worst_off, worst_relative_deg: record.worst_relative, worst_travel_off_deg: record.worst_travel_off, worst_travel_relative_deg: record.worst_travel_relative, overhead_frames: record.overhead },
            message: `yêu cầu ${row.requirement_id}: bố cục nguồn cho thấy xe ${VIEW_TEXT[row.view] || row.view} (camera ở ${allowed} tính từ đầu xe và từ hướng chạy, lệch tối đa ${fixed(row.tolerance_deg, 0)}°) nhưng camera đứng ở ${record.worst_relative === null ? '— (ngay trên xe)' : `${fixed(record.worst_relative, 0)}°`} so với đầu xe (lệch ${fixed(record.worst_off, 0)}°)${travel} — đạt ở ${record.passed}/${needed} khung (trong ${record.window} khung ${row.first_frame}–${row.last_frame}) — sửa ${sourceText(driver)} hoặc vị trí, hướng chạy của xe trong nguồn của shot; không đổi sang góc nhìn khác, không tự dời camera`,
        }));
    });
    const motion = plan.camera && plan.camera.plan ? [] : cameraMotion(model, plan, execution, {
        stateAt: (t) => {
            const n = Math.round((t * fps) / 1000);
            return Math.abs(frameTimeMs(n, fps) - t) < 1e-9 ? state(n) : evaluate(t);
        },
    });
    const motionRuns = new Runs();
    motion.forEach((sample, n) => {
        if (sample.speed_m_s !== null && cameraFails(entry, 'linear_speed_m_s', sample.speed_m_s)) motionRuns.add('linear', n, n, sample.speed_m_s, { kind: 'linear', sample });
        if (sample.angular_deg_s !== null && cameraFails(entry, 'angular_speed_deg_s', sample.angular_deg_s)) motionRuns.add('angular', n, n, sample.angular_deg_s, { kind: 'angular', sample });
        if (sample.accel_m_s2 !== null && cameraFails(entry, 'linear_accel_m_s2', sample.accel_m_s2)) motionRuns.add('accel', n, n, sample.accel_m_s2, { kind: 'accel', sample });
    });
    for (const run of motionRuns.list()) {
        const { kind, sample } = run.data;
        const next = frameTimeMs(Math.min(run.first + 1, motion.length - 1), fps);
        const driver = kind === 'angular'
            ? driverAt(compiled, plan, 'look_at', TURNING_FUNCTION_KINDS, sample.t_ms, next)
            : driverAt(compiled, plan, 'position', MOVING_FUNCTION_KINDS, kind === 'accel' ? frameTimeMs(Math.max(run.first - 1, 0), fps) : sample.t_ms, next);
        const relative = sample.relative ? ' (so với điểm nhìn mà hàm camera bám theo)' : '';
        const base = { ...stepAt(plan, sample.t_ms), t_ms: sample.t_ms, frame: run.first, path: driver.path };
        const span = `từ khung ${run.first} (${fixed(sample.t_ms, 0)} ms) tới khung ${run.last}`;
        const fix = `sửa ${sourceText(driver)} hoặc cách nội suy (ease) của hàm camera đó, không tự đổi số camera`;
        if (kind === 'accel') {
            problems.push(cameraProblem(plan, {
                code: 'camera.jerk', ...base,
                expected: { measure: 'linear_accel_m_s2', max_linear_accel_m_s2: values.max_linear_accel_m_s2 },
                actual: { linear_accel_m_s2: run.worst, worst_frame: run.worst_frame, relative: sample.relative, frames: [run.first, run.last], count: run.count },
                message: `camera đổi tốc độ ${fixed(run.worst, 2)} m/s² (tối đa ${fixed(values.max_linear_accel_m_s2, 2)} m/s²)${relative} ${span} — ${fix}`,
            }));
        } else if (kind === 'angular') {
            problems.push(cameraProblem(plan, {
                code: 'camera.speed', ...base,
                expected: { measure: 'angular_speed_deg_s', max_angular_speed_deg_s: values.max_angular_speed_deg_s },
                actual: { angular_speed_deg_s: run.worst, worst_frame: run.worst_frame, frames: [run.first, run.last], count: run.count },
                message: `hướng nhìn của camera quay ${fixed(run.worst, 1)}°/s (tối đa ${fixed(values.max_angular_speed_deg_s, 1)}°/s) ${span} — ${fix}`,
            }));
        } else {
            problems.push(cameraProblem(plan, {
                code: 'camera.speed', ...base,
                expected: { measure: 'linear_speed_m_s', max_linear_speed_m_s: values.max_linear_speed_m_s },
                actual: { linear_speed_m_s: run.worst, worst_frame: run.worst_frame, relative: sample.relative, frames: [run.first, run.last], count: run.count },
                message: `camera di chuyển ${fixed(run.worst, 2)} m/s (tối đa ${fixed(values.max_linear_speed_m_s, 2)} m/s)${relative} ${span} — ${fix}`,
            }));
        }
    }
    if (plan.camera && plan.camera.plan) problems.push(...cameraPlanMotionProblems(plan, entry, fps));
    problems.push(...faceProblems(plan, frames, state, aspect, Array.isArray(options.people) ? options.people : [], options.tolerances));
    return problems;
}

/**
 * @param {object} plan a plan of Moto3DShotPlan@1.1.0 with its compiled camera (plan.camera.plan)
 * @param {object} entry the camera tolerances entry
 * @param {number} fps
 * @return {object[]} camera.motion_limit for each measure the camera the shot shows — after its effects, against the target or rig it keeps pace with (cameraPlanMotion()) — exceeds, at its worst frame, with the segment of that frame
 */
function cameraPlanMotionProblems(plan, entry, fps) {
    const measures = { linear_speed_m_s: 'speed_m_s', angular_speed_deg_s: 'angular_deg_s', linear_accel_m_s2: 'accel_m_s2' };
    const motion = cameraPlanMotion(plan.camera.plan);
    const segments = plan.camera.plan.segments.map((segment) => segment.id);
    const problems = [];
    for (const [measure, field] of Object.entries(measures)) {
        let worst = null;
        for (const row of motion) {
            if (row[field] !== null && cameraFails(entry, measure, row[field]) && (worst === null || row[field] > worst[field])) worst = row;
        }
        if (worst === null) continue;
        const { limit, bound } = cameraLimit(entry, measure);
        problems.push(cameraProblem(plan, {
            code: 'camera.motion_limit',
            t_ms: frameTimeMs(worst.frame, fps),
            frame: worst.frame,
            path: `/camera/plan/segments/${segments.indexOf(worst.segment)}`,
            expected: { measure, [limit]: bound },
            actual: { [measure]: worst[field], worst_frame: worst.frame, segment: worst.segment, relative: worst.relative },
            message: `camera sau hiệu ứng vượt ${measure} ${fixed(worst[field], 2)} (tối đa ${fixed(bound, 2)}) ở khung ${worst.frame}, đoạn ${worst.segment} — sửa kỹ thuật, biên độ hoặc thời lượng của đoạn/hiệu ứng trong kế hoạch shot, không tự đổi camera`,
        }));
    }
    return problems;
}

/** @var {number} check rule (Moto3DCameraCheck::FACE_MAX_DEG): a face reads while the camera is within this angle of the way the head faces, on the floor plan */
export const FACE_MAX_DEG = 90;

/**
 * The faces the source wants visible, read on the posed head of each person (the head bone of the rig or of the skinned
 * character the stage poses: its +Z on the floor plan) on the sampled frames where the head is in frame: the camera must
 * stand within FACE_MAX_DEG of where the head faces on at least result.min_frames of them (camera.face_hidden otherwise).
 * The PHP check reads the root heading; this one reads the head that is rendered.
 * @param {object} plan
 * @param {number[]} frames the sampled frames
 * @param {function(number): object} state the state of a frame
 * @param {number} aspect
 * @param {Array<{id:string, face_visibility:?string, path:string}>} people Moto3DCameraCheck::sourceContext() people
 * @param {object|null} tolerances
 * @return {Array<object>}
 */
export function faceProblems(plan, frames, state, aspect, people, tolerances = null) {
    const entry = tolerances ? toleranceEntry(tolerances, 'result') : null;
    const minimum = entry && Number.isFinite(entry.min_frames) ? entry.min_frames : 6;
    const needed = countedFrames(plan) ? minimum : Math.min(frames.length, minimum);
    const problems = [];
    for (const person of people) {
        if (!person || person.face_visibility !== 'visible') continue;
        let framed = 0;
        let shown = 0;
        let least = 180;
        for (const n of frames) {
            const current = state(n);
            const pose = current.characters ? current.characters[person.id] : null;
            if (!pose || pose.visible === false || !pose.bones || !pose.bones.head) continue;
            const head = new THREE.Matrix4().fromArray(pose.bones.head);
            const at = new THREE.Vector3().setFromMatrixPosition(head);
            const seen = projector(current.camera, aspect)(at.toArray());
            if (!seen.front || seen.x < 0 || seen.x > 1 || seen.y < 0 || seen.y > 1) continue;
            framed += 1;
            const forward = new THREE.Vector3(0, 0, 1).transformDirection(head);
            const toward = new THREE.Vector3(current.camera.position[0] - at.x, 0, current.camera.position[2] - at.z);
            const flat = Math.hypot(forward.x, forward.z);
            const span = toward.length();
            const angle = flat < EPS || span < EPS ? 0 : (Math.acos(Math.max(-1, Math.min(1, (forward.x * toward.x + forward.z * toward.z) / (flat * span)))) * 180) / Math.PI;
            least = Math.min(least, angle);
            if (angle <= FACE_MAX_DEG + EPS) shown += 1;
        }
        if (framed > 0 && shown < needed) {
            problems.push(cameraProblem(plan, {
                code: 'camera.face_hidden', path: `${person.path}/face_visibility`, t_ms: 0, frame: 0,
                expected: { face_visibility: 'visible', max_angle_deg: FACE_MAX_DEG, min_frames: needed, measured: 'head' },
                actual: { face_frames: shown, framed_frames: framed, least_angle_deg: Math.round(least * 100) / 100 },
                message: `${person.id}: nguồn cần thấy mặt, nhưng đầu đã dựng chỉ quay về camera (trong ${FACE_MAX_DEG}°) ở ${shown}/${framed} khung có đầu trong khung (cần ${needed}; góc nhỏ nhất ${fixed(least, 1)}°) — xoay hoặc đặt người, không dời camera`,
            }));
        }
    }
    return problems;
}

/**
 * The camera problems of the ID pass on rendered frames (render-passes.js SubjectMaskPass): a subject whose share of
 * its own silhouette hidden by other geometry is above the limit of occluded_frac on the frame measured.
 * @param {Array<{ref:string, visible_px:number, total_px:number, occluded_frac:number|null, path?:string, binding_id?:string|null, step_id?:string|null, actor?:string|null, event_ids?:string[]}>} measurements
 * @param {{plan:object, tolerances?:object|null, frame:number, t_ms:number}} context
 * @return {Array<object>}
 */
export function maskProblems(measurements, context) {
    const { entry, values } = cameraTolerances(context.tolerances);
    const plan = context.plan;
    const problems = [];
    for (const item of measurements || []) {
        if (item.occluded_frac === null || !cameraFails(entry, 'occluded_frac', item.occluded_frac)) continue;
        const step = stepAt(plan, context.t_ms);
        problems.push(cameraProblem(plan, {
            code: 'camera.obstructed',
            step_id: item.step_id ?? step.step_id,
            actor: item.actor ?? null,
            event_ids: item.event_ids ?? step.event_ids,
            binding_id: item.binding_id ?? null,
            t_ms: context.t_ms,
            frame: context.frame,
            path: item.path || '/composition/required',
            expected: { measure: 'occluded_frac', subject: item.ref, max_occluded_frac: values.max_occluded_frac },
            actual: { occluded_frac: item.occluded_frac, visible_px: item.visible_px, total_px: item.total_px, measured: 'render' },
            message: `trên khung đã dựng ${context.frame} (${fixed(context.t_ms, 0)} ms), ${item.ref} bị che ${fixed(item.occluded_frac * 100, 0)}% hình của nó (còn thấy ${item.visible_px}/${item.total_px} px; tối đa ${fixed(values.max_occluded_frac * 100, 0)}%) — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
        }));
    }
    return problems;
}

/**
 * What the ID pass measures on an exported frame: every subject of composition.required whose window holds the frame,
 * and every detail of the execution (requiredDetails) the frame is inside the window of, with the fields a problem of
 * maskProblems() carries for it. A detail is measured on what shows the result: a surface on its own mark
 * (`surface:<id>`: the drawn path, or the content region of the screen a screen_model draws on) at the scale of the
 * output frame (MARK_MASK_SCALE), with the object that bears it as `fallback` when the stage has no mark; a hand
 * (CHnn.hand_l / hand_r, or a point on the frame hand:CHnn.<hand>) on that hand alone — the only case a hand is a
 * subject: the result requires it to be seen; another effector on its person; an object of the scene (tool, part, set
 * object) on itself, on the real scene: the hands that hold or touch it on the frame measured (`held`: render-passes.js
 * actionHands) are only named beside the measure, they hide it like any other mesh and never make it more readable.
 * `frame` may lie between two frames of the shot (a frame of a sequence whose used range does not start on one).
 * The details are the ones requiredDetails() reads with the library: each part a result is read on is its own
 * measure (`key`), and a result read clear of the vehicle carries `clear_of`. A lit point (`lit_point`) is measured on
 * its lamp at LIT_POINT_MASK_SCALE. A requirement of the source (a plan of sourceWindows()) is measured on each of its
 * references (for an active region, the props activeRefs() gives it), with what it asks (`requirement_id`, `mandatory`, `checks`, `min_frames`, its frames, the region of a part of the part regions contract (`region`, partRegionOf()), and for a detail its
 * `group` and `reads` "result"); one that lists neither occlusion nor subject_size, or must stay out of frame, is not
 * measured here.
 * @param {object} plan
 * @param {object|null} execution
 * @param {number} frame
 * @param {{model?:object|null, behaviors?:object|null}|null} library
 * @return {Array<{ref:string, path:string, key?:string, clear_of?:string|null, lit_point?:boolean, binding_id:string|null, step_id:string|null, actor:string|null, event_ids:string[], fallback?:string, scale?:number, held?:string|null, requirement_id?:string, mandatory?:boolean, checks?:string[], group?:string, reads?:string, region?:{kind:string, anchors:string[], binding_id:string|null}}>}
 */
export function maskSubjectsAt(plan, execution, frame, library = null) {
    const fps = Number((plan && plan.output && plan.output.fps) || 24);
    const t = frameTimeMs(frame, fps);
    const out = [];
    for (const subject of requiredSubjects(plan, execution)) {
        if (t < subject.from_ms || t > subject.to_ms) continue;
        if (!Array.isArray(subject.checks)) {
            out.push({ ref: subject.ref, path: subject.path, binding_id: null, step_id: null, actor: null, event_ids: [] });
            continue;
        }
        if (!sourceMaskSubject(subject)) continue;
        for (const ref of subject.refs) out.push(sourceMaskItem(subject, ref));
    }
    const points = interactionPointsOf(execution);
    for (const detail of requiredDetails(plan, execution, library)) {
        if (frame < detail.first_frame || frame > detail.last_frame) continue;
        out.push(detailMaskItem(detail, points));
    }
    return out;
}

/**
 * @param {object|null} execution
 * @return {Map<string, object>} the interaction points of the execution by id
 */
function interactionPointsOf(execution) {
    return new Map((isObject(execution) && Array.isArray(execution.interaction_points) ? execution.interaction_points : []).filter(isObject).map((point) => [point.id, point]));
}

/**
 * What the ID pass measures for a detail of requiredDetails() (an item of maskSubjectsAt()): a surface on its mark, a
 * hand on that hand, another effector on its person, an object of the scene on itself.
 * @param {object} detail a row of requiredDetails()
 * @param {Map<string, object>} points interactionPointsOf()
 * @return {object}
 */
function detailMaskItem(detail, points) {
    let ref = detail.surface ? detail.surface.target : detail.ref;
    if (ref.startsWith('point:') && points.has(ref) && typeof points.get(ref).frame === 'string') ref = points.get(ref).frame;
    const hand = /^(?:effector:)?(CH\d+)\.(hand_[lr])$/.exec(ref) || /^hand:(CH\d+)\.(?:hand_)?([lr])$/.exec(ref);
    const person = /^(?:effector:|hand:)?(CH\d+)\./.exec(ref);
    if (hand) ref = `${hand[1]}.${hand[2].startsWith('hand_') ? hand[2] : `hand_${hand[2]}`}`;
    else if (person) ref = `character:${person[1]}`;
    const fields = {
        path: detail.path, key: detail.key, binding_id: detail.binding_id, step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, min_frames: detail.min_frames,
        ...(typeof detail.requirement_id === 'string' ? { requirement_id: detail.requirement_id, mandatory: detail.mandatory === true, group: detail.group, reads: 'result' } : {}),
        ...(detail.part_region ? { region: detail.part_region } : {}),
    };
    if (detail.surface && typeof detail.surface.id === 'string') return { ref: `surface:${detail.surface.id}`, ...fields, fallback: ref, scale: MARK_MASK_SCALE, held: null };
    if (detail.clear_of) return { ref, ...fields, clear_of: detail.clear_of, held: null };
    if (detail.lit_point) return { ref, ...fields, lit_point: true, scale: LIT_POINT_MASK_SCALE, held: /^(?:tool|part|object):/.test(ref) ? ref : null };
    return { ref, ...fields, held: /^(?:tool|part|object):/.test(ref) ? ref : null };
}

/**
 * The frames of a shot the ID pass must measure for the requirements of the source of a plan of COUNTED_VERSIONS
 * (countedFrames()): every frame of the window of each requirement it measures (sourceMaskSubject()) and of each detail
 * a requirement of results reads (requiredDetails() rows naming a requirement), sorted, so that it counts min_frames on
 * the same frames as the camera check; none for any other plan, measured on its samples.
 * @param {object} plan
 * @param {object|null} execution
 * @param {{model?:object|null, behaviors?:object|null}|null} library the manifest of the 3D model and the behavior catalogue the execution pins
 * @return {number[]}
 */
export function requirementFrames(plan, execution = null, library = null) {
    if (!countedFrames(plan)) return [];
    const frames = new Set();
    for (const subject of requiredSubjects(plan, execution)) {
        if (!sourceMaskSubject(subject)) continue;
        for (let n = Math.max(0, subject.first_frame); n <= subject.last_frame; n++) frames.add(n);
    }
    for (const detail of requiredDetails(plan, execution, library)) {
        if (typeof detail.requirement_id !== 'string') continue;
        for (let n = Math.max(0, detail.first_frame); n <= detail.last_frame; n++) frames.add(n);
    }
    return [...frames].sort((a, b) => a - b);
}

/**
 * @param {object} subject a row of requiredSubjects()
 * @return {boolean} whether the ID pass measures a requirement of the source: one with checks that lists occlusion or subject_size and need not stay out of frame
 */
function sourceMaskSubject(subject) {
    return Array.isArray(subject.checks) && subject.scope !== 'absent' && subject.checks.some((check) => check === 'occlusion' || check === 'subject_size');
}

/**
 * @param {object} subject a row of requiredSubjects()
 * @param {string} ref one of its references
 * @return {object} what the ID pass measures for that reference of the requirement (an item of maskSubjectsAt())
 */
function sourceMaskItem(subject, ref) {
    return {
        ref, path: subject.path, key: `${subject.path}#${ref}`, binding_id: null, step_id: null, actor: null, event_ids: [],
        requirement_id: subject.requirement_id, mandatory: subject.mandatory, checks: subject.checks, min_frames: subject.min_frames, first_frame: subject.first_frame, last_frame: subject.last_frame,
        ...(subject.part_region ? { region: subject.part_region } : {}),
    };
}

/**
 * @param {object} item an item of maskSubjectsAt() for a requirement of the source
 * @param {{frame:number, t_ms:number}} first the first measured frame of it, or the first frame of its window
 * @return {object} the tally renderLayerProblems() keeps for it over the measured frames
 */
function heldRecord(item, first) {
    return { item, measured: 0, passed: 0, outside: 0, occluded: 0, size: 0, region_size: 0, missing: 0, worst_occluded: 0, smallest_tall: Infinity, smallest_region_px: Infinity, first, failed_at: null, frames: new Map(), inconsistent: new Set(), occluders: new Map(), worst_cropped: null };
}

/**
 * Keeps what the ID pass names on a measured row (render-passes.js SubjectMaskPass with owners): the worst share each
 * reference hides of the subject over the frames, and the worst share of it the frame cuts off.
 * @param {{occluders:Map<string, number>, worst_cropped:number|null}} record
 * @param {{occluders?:Array<{ref:string, frac:number}>, cropped_frac?:number|null}} item
 * @return {void}
 */
function noteSeen(record, item) {
    for (const row of Array.isArray(item.occluders) ? item.occluders : []) {
        record.occluders.set(row.ref, Math.max(record.occluders.get(row.ref) || 0, Number(row.frac) || 0));
    }
    if (Number.isFinite(Number(item.cropped_frac)) && item.cropped_frac !== null) record.worst_cropped = Math.max(record.worst_cropped ?? 0, Number(item.cropped_frac));
}

/**
 * @param {{cropped_frac?:number|null, extent_px?:number}} item a measured row of the ID pass
 * @return {boolean} whether the frame shows nothing of the subject while the wider drawing of the ID pass shows it whole outside the frame: the frame leaves it out, which is framing, never occlusion
 */
function outsideFrame(item) {
    return item.cropped_frac !== null && item.cropped_frac !== undefined && Number(item.cropped_frac) >= 1 - EPS && Number(item.extent_px) > 0;
}

/**
 * @param {{occluders?:Array<{ref:string, frac:number}>, cropped_frac?:number|null}} item a measured row of the ID pass
 * @return {{occluders:Map<string, number>, worst_cropped:number|null}} the tally noteSeen() keeps, of that row alone
 */
function seenRow(item) {
    const record = { occluders: new Map(), worst_cropped: null };
    noteSeen(record, item);
    return record;
}

/**
 * @param {{occluders?:Map<string, number>, worst_cropped?:number|null}} record
 * @return {{occluded_by?:Array<{ref:string, worst_frac:number}>, worst_cropped_frac?:number}} what hid the subject on the rendered frames, most first, and the most of it the frame cut off; nothing when the ID pass named neither
 */
function seenOf(record) {
    const by = [...(record.occluders || new Map())].sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : 1)).map(([ref, frac]) => ({ ref, worst_frac: Math.round(frac * 1e4) / 1e4 }));
    return { ...(by.length > 0 ? { occluded_by: by } : {}), ...(record.worst_cropped !== null && record.worst_cropped !== undefined && record.worst_cropped > 0 ? { worst_cropped_frac: Math.round(record.worst_cropped * 1e4) / 1e4 } : {}) };
}

/**
 * @param {{occluders?:Map<string, number>, worst_cropped?:number|null}} record
 * @return {string} seenOf() as words for a message: what hides it on the frames (three most), what of it lies outside the frame
 */
function seenText(record) {
    const seen = seenOf(record);
    const by = (seen.occluded_by || []).slice(0, 3).map((row) => `${row.ref} ${fixed(row.worst_frac * 100, 0)}%`);
    return `${by.length > 0 ? `; trên ảnh ID vật che là ${by.join(', ')}` : ''}${seen.worst_cropped_frac ? `; ${fixed(seen.worst_cropped_frac * 100, 0)}% hình nằm ngoài khung` : ''}`;
}

/**
 * @param {object} item an item of maskSubjectsAt() for a detail of the execution
 * @param {{frame:number, t_ms:number}} first the first measured frame of it, or the first frame of its window
 * @return {object} the tally renderLayerProblems() keeps for it over the measured frames
 */
function detailRecord(item, first) {
    return { item, measured: 0, readable: 0, occluded: 0, size: 0, smallest_px: Infinity, worst_occluded: 0, beside: 0, absent: 0, vanished: 0, no_lens: 0, worst_overlap: 0, first, passed: new Set(), frames: new Map(), inconsistent: new Set(), occluders: new Map(), worst_cropped: null };
}

/**
 * Keeps one outcome per frame of a tally (`frames`: frame → 'pass' or the comma list of what failed on it): a frame
 * measured twice counts once; two failing measures of it keep every reason of both; a pass and a failure of the same
 * frame keep the failure and name the frame in `inconsistent` — the evidence of a frame is never the favourable one.
 * @param {{frames:Map<number, string>, inconsistent:Set<number>}} record
 * @param {number} frame
 * @param {string[]} reasons what failed on the frame, [] when it passed
 * @return {void}
 */
function markFrame(record, frame, reasons) {
    const outcome = reasons.length === 0 ? 'pass' : [...new Set(reasons)].sort().join(',');
    const before = record.frames.get(frame);
    if (before === undefined || before === outcome) {
        record.frames.set(frame, outcome);
        return;
    }
    if (before === 'pass' || outcome === 'pass') record.inconsistent.add(frame);
    const merged = [...(before === 'pass' ? [] : before.split(',')), ...reasons];
    record.frames.set(frame, [...new Set(merged)].sort().join(','));
}

/**
 * Settles a tally on its distinct frames: `measured` the frames measured, `passed` (or `readable` with `passed_frames`)
 * those whose every measure passed, and one count per reason that failed on a frame (a frame failing for two reasons is
 * counted under both, as one frame each).
 * @param {{frames:Map<number, string>, inconsistent:Set<number>}} record
 * @param {string[]} reasons the reasons the tally counts
 * @return {{measured:number, passed:Set<number>, counts:Object<string, number>, frames:{measured:number[], passed:number[], inconsistent:number[]}}}
 */
function settleFrames(record, reasons) {
    const counts = Object.fromEntries(reasons.map((reason) => [reason, 0]));
    const passed = new Set();
    for (const [frame, outcome] of record.frames) {
        if (outcome === 'pass') {
            passed.add(frame);
            continue;
        }
        for (const reason of outcome.split(',')) if (reason in counts) counts[reason] += 1;
    }
    const sorted = (values) => [...values].sort((a, b) => a - b);
    return { measured: record.frames.size, passed, counts, frames: { measured: sorted(record.frames.keys()), passed: sorted(passed), inconsistent: sorted(record.inconsistent) } };
}

/**
 * The problem of a requirement of the source the ID pass did not see met on min_frames frames of a plan of
 * COUNTED_VERSIONS: what failed most — the model gives no region (missing), hidden (occluded), too short (size), the
 * part of a structure seen too small (region_size) — or, nothing failing, too few frames measured (measured_frames).
 * @param {object} plan
 * @param {object} record heldRecord()
 * @param {number} needed min_frames of the requirement
 * @param {{frame:number, t_ms:number}} at
 * @param {{step_id:string|null, event_ids:string[]}} step
 * @param {object} values the camera tolerances
 * @return {object}
 */
function countedProblem(plan, record, needed, at, step, values) {
    const item = record.item;
    const tallies = [['missing', record.missing], ['outside', record.outside || 0], ['occluded', record.occluded], ['size', record.size], ['region_size', record.region_size]];
    const top = tallies.reduce((best, row) => (row[1] > best[1] ? row : best), ['measured_frames', 0]);
    const reason = top[0];
    const code = reason === 'measured_frames' ? EVIDENCE_MISSING : reason === 'occluded' ? 'camera.obstructed' : reason === 'size' || (reason === 'outside' && !item.region) ? 'camera.subject_unreadable' : 'camera.detail_unreadable';
    const name = item.region ? `${item.ref} (vùng ${item.region.kind})` : item.ref;
    const count = `${record.passed}/${needed} khung cần đạt (đo ${record.measured} khung)`;
    const smallestPx = Number.isFinite(record.smallest_region_px) ? record.smallest_region_px : 0;
    const message = {
        missing: `trên khung đã dựng, model không cho vùng ${item.region ? item.region.kind : ''} của ${item.ref} (yêu cầu ${item.requirement_id}) nên không có gì để đo ở ${record.missing} khung — không thay bằng cả part; đạt ${count}`,
        outside: `trên khung đã dựng, ${name} của yêu cầu ${item.requirement_id} nằm hẳn ngoài khung ở ${record.outside} khung đo (ảnh ID vẽ rộng hơn khung thấy nó ở ngoài — không phải bị che)${seenText(record)} — đạt ${count} — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
        occluded: `trên khung đã dựng, ${name} của yêu cầu ${item.requirement_id} bị che tới ${fixed(record.worst_occluded * 100, 0)}% (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%)${seenText(record)} — đạt ${count} — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
        size: `trên khung đã dựng, ${name} của yêu cầu ${item.requirement_id} chỉ cao ${fixed((Number.isFinite(record.smallest_tall) ? record.smallest_tall : 0) * 100, 1)}% khung (cần ít nhất ${fixed(values.min_subject_height_frac * 100, 1)}%) — đạt ${count} — sửa cỡ cảnh, ống kính hoặc khoảng cách camera của shot đã duyệt, không tự dời camera`,
        region_size: `trên khung đã dựng, phần kết cấu lộ ra của ${item.ref} (yêu cầu ${item.requirement_id}) chỉ thấy ${fixed(smallestPx, 0)} px (cần ít nhất ${values.min_detail_px} px, đo trên phần thấy được, không trên cả part) — đạt ${count} — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
        measured_frames: `thiếu bằng chứng đo — lớp hình chỉ đo ${name} của yêu cầu ${item.requirement_id} ở ${record.measured}/${needed} khung cần đạt (đạt ${record.passed}), không tính là đạt — số khung cần đạt không giảm theo số khung đã đo; đo đủ mọi khung của cửa sổ`,
    }[reason];
    return cameraProblem(plan, {
        ...requirementFields(item),
        code, step_id: step.step_id, event_ids: step.event_ids, t_ms: at.t_ms, frame: at.frame, path: item.path,
        expected: { measure: { missing: 'region', outside: 'in_frame', occluded: 'occluded_frac', size: 'subject_height_frac', region_size: 'detail_px', measured_frames: 'measured_frames' }[reason], requirement: item.requirement_id, subject: item.ref, ...(item.region ? { region: item.region.kind } : {}), checks: item.checks, min_frames: needed, max_occluded_frac: values.max_occluded_frac, min_subject_height_frac: values.min_subject_height_frac, min_detail_px: values.min_detail_px },
        actual: { passed_frames: record.passed, measured_frames: record.measured, failed: { missing: record.missing, outside: record.outside || 0, occluded: record.occluded, size: record.size, region_size: record.region_size }, worst_occluded_frac: record.worst_occluded, smallest_height_frac: Number.isFinite(record.smallest_tall) ? record.smallest_tall : null, smallest_region_px: Number.isFinite(record.smallest_region_px) ? record.smallest_region_px : null, frame_sets: record.frame_sets, ...seenOf(record), measured: 'render' },
        message,
    });
}

/**
 * The problems of the render layer: what the ID pass (render-passes.js SubjectMaskPass) measured on rendered frames of
 * an export, held to the camera tolerances like the geometric rules, `actual.measured` "render":
 * - a subject of composition.required hidden beyond occluded_frac is `camera.obstructed`; one whose silhouette on the
 *   frame is shorter than min_subject_height_frac of the frame height (nothing of it on the frame: 0) is
 *   `camera.subject_unreadable`; consecutive measured frames failing one rule make one problem (first frame, worst value);
 * - a detail of the execution (an expected result checked "state+render") is readable on a measured frame when the
 *   larger side of its silhouette box is at least min_detail_px and it is hidden no more than occluded_frac; fewer
 *   readable frames than its min_frames — or than the frames measured in its window when fewer were measured — is
 *   `camera.detail_unreadable`, or `camera.obstructed` when hiding is what failed most; each measure of a detail is
 *   counted under its own `key` (a part a result is read on), never merged with another;
 * - a lit point (`lit_point`: a lamp the source wants lit) is readable on a measured frame when at least
 *   litPointMinPx() pixels of its lens that glow then show (LIT_POINT_MIN_PX on 1080×1920; the housing is never
 *   counted, render-passes.js) and the lens is hidden no more than occluded_frac; a lamp whose model has no lens
 *   (`objects` 0) is measured as showing nothing, never left unjudged;
 * - a detail read clear of the vehicle (`clear_of`) is readable on a measured frame when the vehicle is on it and no
 *   pixel of the person's outline lies inside the box of the vehicle's outline (`overlap_px` 0, `other_bbox_px` the
 *   vehicle) and the state shows the person (`shown`): a person beside the bike, or one the state hides, never reads as
 *   gone from it; too few such frames is `camera.detail_unreadable` with the measure clear_of.
 * A measurement of a requirement of the source (`checks`, maskSubjectsAt()) is held to the checks it lists only
 * (occlusion, subject_size), counted: fewer passing frames than its min_frames — or than the frames measured when fewer
 * were — is one problem of the requirement; the details of one result of the source (`group`) must also be readable on
 * the same measured frames (measure simultaneous). Every such problem names its requirement and is an error only when
 * the requirement is mandatory.
 * A plan of COUNTED_VERSIONS (countedFrames()) never lowers min_frames to the frames measured: a requirement of the
 * source measured on fewer frames than its min_frames fails, one the ID pass never measured included (it needs the
 * execution of the plan, `context.execution`, to name its references). On such a plan, a part on a region of the part
 * regions contract (`region`, a part a requirement of results reads on itself included) is measured on that region
 * (capture.js): its model giving no region (`objects` 0) or
 * nothing of the region drawn (occluded_frac null: a lens behind its own housing, a structure the assembly hides
 * whole) fails the frame, and with region_size what of it is seen (`seen_bbox_px`, never the box of the whole part)
 * must have a larger side of at least min_detail_px. Every count is over distinct frames (markFrame(): a frame measured
 * twice counts once, a frame both passing and failing counts as failing and is listed in `frame_sets.inconsistent`),
 * the details of one group are readable together only on the frames all of them pass, and a detail a requirement of
 * results reads that passed on every frame measured but on fewer than its min_frames — the ID pass never measuring it
 * included (seeded from requiredDetails() with `context.library`) — is `camera.evidence_missing`, never a pass.
 * Any other measurement whose subject has no object on the stage is not judged (`objects` 0).
 * @param {Array<{frame:number, t_ms:number, measured:Array<{ref:string, path:string, objects:number, visible_px:number, total_px:number, occluded_frac:number|null, bbox_px:{x0:number, y0:number, x1:number, y1:number}|null, seen_bbox_px?:{x0:number, y0:number, x1:number, y1:number}|null, binding_id?:string|null, step_id?:string|null, actor?:string|null, event_ids?:string[], min_frames?:number, region?:object}>}>} rows the measured frames in order
 * @param {{plan:object, execution?:object|null, library?:{model?:object|null, behaviors?:object|null}|null, tolerances?:object|null, width?:number, height?:number}} context
 * @return {Array<object>}
 */
export function renderLayerProblems(rows, context) {
    const { entry, values } = cameraTolerances(context.tolerances);
    const plan = context.plan;
    const width = Number(context.width) || (plan.output && plan.output.width) || 1080;
    const height = Number(context.height) || (plan.output && plan.output.height) || 1920;
    const problems = [];
    const runs = new Runs();
    const details = new Map();
    const held = new Map();
    const minLit = litPointMinPx(width, height);
    const counted = countedFrames(plan);
    (rows || []).forEach((row, index) => {
        for (const item of row.measured || []) {
            if (!(item.objects > 0) && !item.lit_point && !(counted && item.region)) continue;
            const occluded = item.occluded_frac !== null && item.occluded_frac !== undefined && cameraFails(entry, 'occluded_frac', item.occluded_frac);
            const box = item.bbox_px || null;
            if (String(item.path || '').startsWith('/expected_results/') || item.reads === 'result') {
                const key = item.key || item.path;
                if (!details.has(key)) details.set(key, detailRecord(item, row));
                const record = details.get(key);
                if (record.seeded) {
                    record.item = item;
                    record.first = row;
                    record.seeded = false;
                }
                noteSeen(record, item);
                const px = box && item.total_px > 0 ? Math.max(box.x1 - box.x0, box.y1 - box.y0) : 0;
                if (item.clear_of) {
                    const overlap = Number(item.overlap_px) || 0;
                    record.worst_overlap = Math.max(record.worst_overlap, overlap);
                    markFrame(record, row.frame, item.shown === false ? ['vanished'] : !item.other_bbox_px ? ['absent'] : overlap > 0 ? ['beside'] : []);
                    continue;
                }
                if (item.lit_point) {
                    const lit = item.objects > 0 ? Number(item.visible_px) || 0 : 0;
                    record.fewest_lit = Math.min(record.fewest_lit ?? Infinity, lit);
                    if (occluded && item.occluded_frac > record.worst_occluded) record.worst_occluded = item.occluded_frac;
                    const lens = item.objects > 0 ? [] : ['no_lens'];
                    markFrame(record, row.frame, occluded && lit > 0 ? ['occluded', ...lens] : lit < minLit ? ['size', ...lens] : lens);
                    continue;
                }
                const region = counted && item.region ? item.region : null;
                const seenBox = item.seen_bbox_px || null;
                const regionPx = seenBox && item.visible_px > 0 ? Math.max(seenBox.x1 - seenBox.x0, seenBox.y1 - seenBox.y0) : 0;
                const outside = item.objects > 0 && outsideFrame(item);
                const unseen = region !== null && item.objects > 0 && !outside && (item.occluded_frac === null || item.occluded_frac === undefined);
                record.smallest_px = Math.min(record.smallest_px, region ? regionPx : px);
                if (occluded && item.occluded_frac > record.worst_occluded) record.worst_occluded = item.occluded_frac;
                if (unseen) record.worst_occluded = 1;
                if (region !== null && !(item.objects > 0)) markFrame(record, row.frame, ['absent']);
                else if (outside) markFrame(record, row.frame, ['outside']);
                else if (unseen) markFrame(record, row.frame, ['occluded']);
                else markFrame(record, row.frame, cameraFails(entry, 'detail_px', region ? regionPx : px) ? ['size'] : occluded ? ['occluded'] : []);
                continue;
            }
            const tall = box && item.total_px > 0 ? (box.y1 - box.y0) / height : 0;
            if (Array.isArray(item.checks)) {
                const key = item.key || `${item.path}#${item.ref}`;
                if (!held.has(key)) held.set(key, heldRecord(item, row));
                const record = held.get(key);
                noteSeen(record, item);
                const region = counted && item.region ? item.region : null;
                const absent = region !== null && !(item.objects > 0);
                const outside = !absent && item.objects > 0 && outsideFrame(item);
                const unseen = region !== null && !absent && !outside && (item.occluded_frac === null || item.occluded_frac === undefined);
                const hidden = item.checks.includes('occlusion') && (occluded || unseen);
                const small = !outside && item.checks.includes('subject_size') && cameraFails(entry, 'subject_height_frac', tall);
                const seenBox = item.seen_bbox_px || null;
                const regionPx = seenBox && item.visible_px > 0 ? Math.max(seenBox.x1 - seenBox.x0, seenBox.y1 - seenBox.y0) : 0;
                const narrow = region !== null && item.checks.includes('region_size') && cameraFails(entry, 'detail_px', regionPx);
                record.smallest_tall = Math.min(record.smallest_tall, tall);
                if (region !== null && item.checks.includes('region_size')) record.smallest_region_px = Math.min(record.smallest_region_px, regionPx);
                if (occluded && item.occluded_frac > record.worst_occluded) record.worst_occluded = item.occluded_frac;
                if (unseen) record.worst_occluded = 1;
                const reasons = [...(absent ? ['missing'] : []), ...(outside ? ['outside'] : []), ...(hidden ? ['occluded'] : []), ...(small ? ['size'] : []), ...(narrow && !outside ? ['region_size'] : [])];
                markFrame(record, row.frame, reasons);
                if (reasons.length > 0 && record.failed_at === null) record.failed_at = row;
                continue;
            }
            if (occluded) runs.add(`occluded|${item.path}|${item.ref}`, index, row.frame, item.occluded_frac, { item, row, reason: 'occluded', value: item.occluded_frac });
            if (cameraFails(entry, 'subject_height_frac', tall)) runs.add(`size|${item.path}|${item.ref}`, index, row.frame, -tall, { item, row, reason: 'size', value: tall });
        }
    });
    if (counted) {
        for (const subject of requiredSubjects(plan, context.execution || null)) {
            if (!sourceMaskSubject(subject)) continue;
            for (const ref of subject.refs) {
                const item = sourceMaskItem(subject, ref);
                if (!held.has(item.key)) held.set(item.key, heldRecord(item, { frame: subject.first_frame, t_ms: subject.from_ms }));
            }
        }
        const fps = Number(plan.output && plan.output.fps) || 24;
        const points = interactionPointsOf(context.execution || null);
        for (const detail of requiredDetails(plan, context.execution || null, context.library || null)) {
            if (typeof detail.requirement_id !== 'string') continue;
            const key = detail.key || detail.path;
            if (!details.has(key)) details.set(key, { ...detailRecord(detailMaskItem(detail, points), { frame: detail.first_frame, t_ms: frameTimeMs(detail.first_frame, fps) }), seeded: true });
        }
    }
    for (const record of held.values()) {
        const item = record.item;
        const settled = settleFrames(record, ['missing', 'outside', 'occluded', 'size', 'region_size']);
        Object.assign(record, { measured: settled.measured, passed: settled.passed.size, ...settled.counts, frame_sets: settled.frames });
        const minimum = Number.isInteger(item.min_frames) && item.min_frames > 0 ? item.min_frames : 1;
        const needed = counted ? minimum : Math.min(minimum, record.measured);
        if (record.passed >= needed) continue;
        const at = record.failed_at || record.first;
        const step = stepAt(plan, at.t_ms);
        if (counted) {
            problems.push(countedProblem(plan, record, needed, at, step, values));
            continue;
        }
        const outsideMost = record.outside > 0 && record.outside >= record.occluded && record.outside >= record.size;
        const occludedMost = !outsideMost && record.occluded >= record.size;
        problems.push(cameraProblem(plan, {
            ...requirementFields(item),
            code: occludedMost ? 'camera.obstructed' : 'camera.subject_unreadable', step_id: step.step_id, event_ids: step.event_ids, t_ms: at.t_ms, frame: at.frame, path: item.path,
            expected: { measure: outsideMost ? 'in_frame' : occludedMost ? 'occluded_frac' : 'subject_height_frac', requirement: item.requirement_id, subject: item.ref, checks: item.checks, min_frames: needed, max_occluded_frac: values.max_occluded_frac, min_subject_height_frac: values.min_subject_height_frac },
            actual: { passed_frames: record.passed, measured_frames: record.measured, failed: { outside: record.outside, occluded: record.occluded, size: record.size }, worst_occluded_frac: record.worst_occluded, smallest_height_frac: Number.isFinite(record.smallest_tall) ? record.smallest_tall : null, ...seenOf(record), measured: 'render' },
            message: outsideMost
                ? `trên khung đã dựng, ${item.ref} của yêu cầu ${item.requirement_id} nằm hẳn ngoài khung ở ${record.outside} khung đo (ảnh ID vẽ rộng hơn khung thấy nó ở ngoài — không phải bị che)${seenText(record)} nên chỉ đạt ${record.passed}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`
                : occludedMost
                ? `trên khung đã dựng, ${item.ref} của yêu cầu ${item.requirement_id} bị che tới ${fixed(record.worst_occluded * 100, 0)}% hình của nó (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%)${seenText(record)} nên chỉ đạt ${record.passed}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`
                : `trên khung đã dựng, ${item.ref} của yêu cầu ${item.requirement_id} chỉ cao ${fixed((Number.isFinite(record.smallest_tall) ? record.smallest_tall : 0) * 100, 1)}% khung (cần ít nhất ${fixed(values.min_subject_height_frac * 100, 1)}%) nên chỉ đạt ${record.passed}/${needed} khung đo — sửa cỡ cảnh, ống kính hoặc khoảng cách camera của shot đã duyệt, không tự dời camera`,
        }));
    }
    for (const run of runs.list()) {
        const { item, row, reason, value } = run.data;
        const step = stepAt(plan, row.t_ms);
        const span = `trên các khung đã dựng ${run.first}–${run.last}`;
        const base = { step_id: item.step_id ?? step.step_id, actor: item.actor ?? null, event_ids: item.event_ids ?? step.event_ids, binding_id: item.binding_id ?? null, t_ms: row.t_ms, frame: run.first, path: item.path || '/composition/required' };
        if (reason === 'occluded') {
            problems.push(cameraProblem(plan, {
                code: 'camera.obstructed', ...base,
                expected: { measure: 'occluded_frac', subject: item.ref, max_occluded_frac: values.max_occluded_frac },
                actual: { occluded_frac: value, worst: run.worst, worst_frame: run.worst_frame, visible_px: item.visible_px, total_px: item.total_px, frames: [run.first, run.last], count: run.count, ...seenOf(seenRow(item)), measured: 'render' },
                message: `${span}, ${item.ref} bị che tới ${fixed(run.worst * 100, 0)}% hình của nó (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%)${seenText(seenRow(item))} — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
            }));
        } else {
            problems.push(cameraProblem(plan, {
                code: 'camera.subject_unreadable', ...base,
                expected: { measure: 'subject_height_frac', subject: item.ref, min_subject_height_frac: values.min_subject_height_frac },
                actual: { subject_height_frac: value, smallest: -run.worst, worst_frame: run.worst_frame, frames: [run.first, run.last], count: run.count, measured: 'render' },
                message: `${span}, ${item.ref} chỉ cao ${fixed(-run.worst * 100, 1)}% khung (cần ít nhất ${fixed(values.min_subject_height_frac * 100, 1)}%) — sửa cỡ cảnh, ống kính hoặc khoảng cách camera của shot đã duyệt, không tự dời camera`,
            }));
        }
    }
    for (const record of details.values()) {
        const item = record.item;
        const settled = settleFrames(record, ['outside', 'occluded', 'size', 'absent', 'beside', 'vanished', 'no_lens']);
        Object.assign(record, { measured: settled.measured, readable: settled.passed.size, passed: settled.passed, ...settled.counts, frame_sets: settled.frames });
        const minimum = Number.isInteger(item.min_frames) && item.min_frames > 0 ? item.min_frames : 1;
        const needed = counted ? minimum : Math.min(minimum, record.measured);
        if (record.readable >= needed) continue;
        if (counted && record.readable === record.measured) {
            problems.push(cameraProblem(plan, {
                ...requirementFields(item),
                code: EVIDENCE_MISSING,
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: 'measured_frames', subject: item.ref, min_frames: needed },
                actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, measured: 'render' },
                message: `lớp hình chỉ đo chi tiết ${item.ref} của ${item.path} ở ${record.measured} khung (đọc được ${record.readable}/${needed} khung cần) — thiếu bằng chứng đo, không tính là đạt; đo đủ mọi khung trong cửa sổ của kết quả`,
            }));
            continue;
        }
        if (item.clear_of) {
            problems.push(cameraProblem(plan, {
                ...requirementFields(item),
                code: 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: 'clear_of', subject: item.ref, clear_of: item.clear_of, max_overlap_px: 0, min_frames: needed },
                actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, beside_frames: record.beside, worst_overlap_px: record.worst_overlap, absent_frames: record.absent, vanished_frames: record.vanished || 0, measured: 'render' },
                message: `trên khung đã dựng, ${item.ref} vẫn ở trong khung bao của xe (tới ${fixed(record.worst_overlap, 0)} px hình người trong hộp bao của xe) ở ${record.beside}/${record.measured} khung đo${record.absent ? `, ${record.absent} khung không thấy xe` : ''}${record.vanished ? `, ${record.vanished} khung người bị ẩn` : ''} — kết quả ${item.path} cần xe đứng một mình, người đã bước ra khỏi xe; sửa thời lượng step, phía người bước ra hoặc số camera của shot đã duyệt, không tự dời người hay camera`,
            }));
            continue;
        }
        const occluded = record.occluded > 0 && record.occluded >= record.size;
        if (item.lit_point) {
            const fewest = Number.isFinite(record.fewest_lit) ? record.fewest_lit : 0;
            problems.push(cameraProblem(plan, {
                ...requirementFields(item),
                code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: occluded ? 'occluded_frac' : 'lit_point', subject: item.ref, min_frames: needed, min_lit_px: minLit, frame_px: [width, height], max_occluded_frac: values.max_occluded_frac },
                actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, fewest_lit_px: fewest, worst_occluded_frac: record.worst_occluded, failed: { size: record.size, occluded: record.occluded }, no_lens_frames: record.no_lens || 0, ...seenOf(record), measured: 'render' },
                message: occluded
                    ? `trên khung đã dựng, mặt kính đèn ${item.ref} của ${item.path} bị che (tới ${fixed(record.worst_occluded * 100, 0)}%)${seenText(record)} nên chỉ thấy sáng ở ${record.readable}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                    : record.no_lens
                        ? `model không có mặt kính đèn cho ${item.ref} (${record.no_lens} khung đo không có gì để đo) nên không chứng minh được đèn sáng cho ${item.path} — dựng lại model bằng template có mặt kính đèn`
                        : `trên khung đã dựng, mặt kính đèn ${item.ref} của ${item.path} chỉ thấy sáng đủ ${minLit} điểm ảnh ở ${record.readable}/${needed} khung đo (${record.size} khung ít hơn, ít nhất ${fixed(fewest, 0)} điểm ảnh) — sửa số camera hoặc thời lượng step trong nguồn, không tự dời camera`,
            }));
            continue;
        }
        if (record.absent > 0 && item.region) {
            problems.push(cameraProblem(plan, {
                ...requirementFields(item),
                code: 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: 'region', subject: item.ref, region: item.region.kind, min_frames: needed },
                actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, absent_frames: record.absent, failed: { size: record.size, occluded: record.occluded }, measured: 'render' },
                message: `trên khung đã dựng, model không cho vùng ${item.region.kind} của ${item.ref} (${record.absent} khung đo không có gì để đo) nên chi tiết của ${item.path} chỉ đọc được ở ${record.readable}/${needed} khung đo — không thay bằng cả part; sửa model đang dùng`,
            }));
            continue;
        }
        const smallest = Number.isFinite(record.smallest_px) ? record.smallest_px : 0;
        if (record.outside > 0 && record.outside >= record.occluded && record.outside >= record.size) {
            problems.push(cameraProblem(plan, {
                ...requirementFields(item),
                code: 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: 'in_frame', subject: item.ref, ...(item.region ? { region: item.region.kind } : {}), min_frames: needed },
                actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, failed: { outside: record.outside, occluded: record.occluded, size: record.size }, worst_occluded_frac: record.worst_occluded, ...seenOf(record), measured: 'render' },
                message: `trên khung đã dựng, chi tiết ${item.ref} của ${item.path} nằm hẳn ngoài khung ở ${record.outside} khung đo (ảnh ID vẽ rộng hơn khung thấy nó ở ngoài — không phải bị che)${seenText(record)} nên chỉ đọc được ở ${record.readable}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`,
            }));
            continue;
        }
        problems.push(cameraProblem(plan, {
            ...requirementFields(item),
            code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
            step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
            t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
            expected: { measure: occluded ? 'occluded_frac' : 'detail_px', subject: item.ref, min_frames: needed, min_detail_px: values.min_detail_px, max_occluded_frac: values.max_occluded_frac },
            actual: { readable_frames: record.readable, measured_frames: record.measured, frame_sets: record.frame_sets, smallest_px: smallest, worst_occluded_frac: record.worst_occluded, failed: { size: record.size, occluded: record.occluded }, ...seenOf(record), measured: 'render' },
            message: occluded
                ? `trên khung đã dựng, chi tiết ${item.ref} của ${item.path} bị che (tới ${fixed(record.worst_occluded * 100, 0)}%)${seenText(record)} nên chỉ đọc được ở ${record.readable}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                : `trên khung đã dựng, chi tiết ${item.ref} của ${item.path} chỉ đọc được ở ${record.readable}/${needed} khung đo: nhỏ nhất ${fixed(smallest, 0)} px (cần ${values.min_detail_px} px) — sửa số camera hoặc thời lượng step trong nguồn, không tự dời camera`,
        }));
    }
    const groups = new Map();
    for (const record of details.values()) {
        if (typeof record.item.group !== 'string') continue;
        if (!groups.has(record.item.group)) groups.set(record.item.group, []);
        groups.get(record.item.group).push(record);
    }
    for (const [group, members] of groups) {
        const needs = members.map((record) => {
            const minimum = Number.isInteger(record.item.min_frames) && record.item.min_frames > 0 ? record.item.min_frames : 1;
            return counted ? minimum : Math.min(minimum, record.measured);
        });
        if (members.length < 2 || members.some((record, k) => record.readable < needs[k])) continue;
        const needed = Math.max(...needs);
        const together = [...members[0].passed].filter((n) => members.every((record) => record.passed.has(n))).sort((a, b) => a - b);
        if (together.length >= needed) continue;
        const lead = members[0].item;
        problems.push(cameraProblem(plan, {
            ...requirementFields(lead),
            code: 'camera.detail_unreadable',
            step_id: lead.step_id ?? null, actor: lead.actor ?? null, event_ids: lead.event_ids ?? [], binding_id: lead.binding_id ?? null,
            t_ms: members[0].first.t_ms, frame: members[0].first.frame, path: lead.path,
            expected: { measure: 'simultaneous', group, requirements: [...new Set(members.map((record) => record.item.requirement_id))], subjects: members.map((record) => record.item.ref), min_frames: needed },
            actual: { together_frames: together.length, frames: together, measured: 'render' },
            message: `trên khung đã dựng, kết quả nguồn ${group}: ${members.map((record) => record.item.ref).join(', ')} mỗi thứ đọc được riêng nhưng chỉ cùng đọc được ở ${together.length}/${needed} khung đo — các thành phần của một kết quả phải cùng đạt trên những khung được tính; sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`,
        }));
    }
    return problems;
}
