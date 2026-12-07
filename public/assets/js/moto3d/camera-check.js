import * as THREE from '../../vendor/three/three.module.js';
import { cameraFromState } from './camera-rig.js';
import { compilePlan, frameCount, frameTimeMs, stateAt, targetSamplePoints } from './timeline-evaluator.js';
import { environmentLayout } from './contract.js';
import { cameraPlanMotion } from './camera-plan.js';
import { extentToThreeBox, rotateByHeading } from './coordinates.js';
import { executionProblem, framesInside } from './execution-contract.js';
import { markNormal, displayOf } from './execution-runtime.js';
import { grooveRingPoints, screenContentPoints, revealProgress } from './surface-marks.js';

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
 * - `camera.obstructed` (occluded_frac): the share of the sample points of a required subject or detail in frame that a
 *   ray from the camera meets a solid before reaching (the boxes of the set components and walls, the vehicle parts and
 *   the props, capsules along the limbs and torso of each person; a point inside an occluder is not judged against it:
 *   overlapping boxes are left to the ID pass of render-passes.js, which measures real occlusion on rendered frames,
 *   see maskProblems()).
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

/** @var {string} */
export const CAMERA_CHECK_VERSION = 'moto-3d-camera-check-v1';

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
export const CAMERA_CODES = ['camera.zone_exit', 'camera.obstructed', 'camera.subject_unreadable', 'camera.detail_unreadable', 'camera.speed', 'camera.jerk'];

/** @var {{effector:number, point:number, tool:number}} the side of the box a detail without its own size is read with, in metres */
export const DETAIL_BOX_M = Object.freeze({ effector: 0.08, point: 0.04, tool: 0.1 });

/** @var {number} the share of the sample points of a detail that must be in frame for it to be read */
export const DETAIL_IN_FRAME_SHARE = 0.5;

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
 * @param {string} ref
 * @param {string} owner the subject the solid belongs to (a subject is never its own occluder)
 * @param {THREE.Matrix4} matrix world from the local frame of the box
 * @param {number[]} min
 * @param {number[]} max
 * @return {{kind:'box', ref:string, owner:string, matrix:THREE.Matrix4, inverse:THREE.Matrix4, min:number[], max:number[]}}
 */
function box(ref, owner, matrix, min, max) {
    return { kind: 'box', ref, owner, matrix, inverse: matrix.clone().invert(), min, max };
}

/**
 * The box of a prop in its own frame at rest: the bounds of its parts as the prop catalogue describes them (a box of
 * `size`, a cylinder along its axis centred on its position with the larger of its radii, a sphere, a tube through its
 * path), each turned by its rotation_deg (Euler XYZ) and placed at its position; a prop without parts is its size_m
 * centred on its origin. With joint values, a part on a prismatic joint is moved along the axis of every prismatic
 * joint of its chain (a lathe tool rides its carriage and cross slide); revolute joints leave the box where it is.
 * @param {object} propDef an entry of the prop catalogue
 * @param {Object<string, number>|null} joints joint values by name (the mechanisms of the state); null = at rest
 * @return {{min:number[], max:number[]}|null}
 */
export function propBounds(propDef, joints = null) {
    if (!isObject(propDef)) return null;
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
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
        for (const x of [lo[0], hi[0]]) for (const y of [lo[1], hi[1]]) for (const z of [lo[2], hi[2]]) {
            const corner = new THREE.Vector3(x, y, z).applyQuaternion(turn).add(new THREE.Vector3(...at)).toArray();
            for (let k = 0; k < 3; k++) { min[k] = Math.min(min[k], corner[k]); max[k] = Math.max(max[k], corner[k]); }
        }
    }
    if (Number.isFinite(min[0])) return { min, max };
    if (vec3(propDef.size_m)) return { min: propDef.size_m.map((side) => -side / 2), max: propDef.size_m.map((side) => side / 2) };
    return null;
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
 * cube of DETAIL_BOX_M.tool around its origin when the catalogue does not give it.
 * @param {object} compiled
 * @param {object} state
 * @param {string} toolRef tool:<id>
 * @param {object|null} execution
 * @param {object|null} props
 * @return {{matrix:THREE.Matrix4, min:number[], max:number[]}|null}
 */
function toolAt(compiled, state, toolRef, execution, props) {
    const matrix = frameAt(compiled, state, toolRef, execution);
    if (!matrix) return null;
    const resource = execution ? itemOf(execution.resources, toolRef) : null;
    const mechanisms = isObject(state.execution) && isObject(state.execution.mechanisms) ? state.execution.mechanisms : null;
    const joints = {};
    if (mechanisms) {
        for (const [key, value] of Object.entries(mechanisms)) {
            if (key.startsWith(`${toolRef}.joint:`)) joints[key.slice(toolRef.length + 7)] = value;
        }
    }
    const bounds = propBounds(propEntry(props, resource ? resource.prop_id : null), joints);
    if (!bounds) {
        const h = DETAIL_BOX_M.tool / 2;
        return { matrix, min: [-h, -h, -h], max: [h, h, h] };
    }
    const s = resource && finite(resource.scale) && resource.scale > 0 ? resource.scale : 1;
    return { matrix, min: bounds.min.map((v) => v * s), max: bounds.max.map((v) => v * s) };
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
 * The solids of a frame in world space: a box for every component of the set but the floor (walls included, at their
 * place; objects where the state holds them), for every visible part of the vehicle (its design extent) and every prop,
 * and capsules along the torso, head, limbs, hands and feet of each visible person.
 * @param {object} compiled
 * @param {object} state
 * @param {object|null} execution
 * @param {object|null} props
 * @return {Array<object>}
 */
export function frameSolids(compiled, state, execution = null, props = null) {
    const solids = [];
    for (const component of compiled.layout.components) {
        if (component.type === 'floor' || !vec3(component.position) || !vec3(component.size)) continue;
        const moving = component.type !== 'wall' && state.objects[component.id];
        const matrix = moving ? new THREE.Matrix4().fromArray(state.objects[component.id].world) : placement(component.position, component.heading_deg);
        const [sx, sy, sz] = component.size;
        const ref = component.type === 'wall' ? component.id : `object:${component.id}`;
        solids.push(box(ref, ref, matrix, [-sx / 2, 0, -sz / 2], [sx / 2, sy, sz / 2]));
    }
    if (state.vehicle.visible !== false) {
        for (const part of compiled.parts.values()) {
            const partState = state.parts[part.id];
            if (!partState || !partState.visible) continue;
            const matrix = new THREE.Matrix4().fromArray(partState.world).multiply(part.restInv);
            solids.push(box(`part:${part.id}`, 'vehicle', matrix, part.boxVehicle.min, part.boxVehicle.max));
        }
    }
    for (const ref of toolRefs(state, execution)) {
        const tool = toolAt(compiled, state, ref, execution, props);
        if (tool) solids.push(box(ref, ref, tool.matrix, tool.min, tool.max));
    }
    for (const [id, pose] of Object.entries(state.characters)) {
        if (!pose.visible) continue;
        const h = finite(pose.height_m) ? pose.height_m : 1.75;
        const j = pose.joints || {};
        const at = (name) => (pose.bones && pose.bones[name] ? pose.bones[name].slice(12, 15) : null);
        const head = pose.bones && pose.bones.head ? new THREE.Vector3(0, 0.065 * h, 0).applyMatrix4(new THREE.Matrix4().fromArray(pose.bones.head)).toArray() : null;
        const segments = [
            [at('pelvis'), at('head'), 0.09 * h],
            [head, head, 0.062 * h],
            [j.shoulder_l, j.elbow_l, 0.03 * h], [j.elbow_l, j.wrist_l, 0.025 * h], [j.wrist_l, j.wrist_l, 0.045 * h],
            [j.shoulder_r, j.elbow_r, 0.03 * h], [j.elbow_r, j.wrist_r, 0.025 * h], [j.wrist_r, j.wrist_r, 0.045 * h],
            [j.hip_l, j.knee_l, 0.045 * h], [j.knee_l, j.ankle_l, 0.035 * h], [j.ankle_l, j.ankle_l, 0.04 * h],
            [j.hip_r, j.knee_r, 0.045 * h], [j.knee_r, j.ankle_r, 0.035 * h], [j.ankle_r, j.ankle_r, 0.04 * h],
        ];
        for (const [a, b, r] of segments) {
            if (vec3(a) && vec3(b)) solids.push({ kind: 'capsule', ref: `character:${id}`, owner: `character:${id}`, a, b, r });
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
    const local = new THREE.Vector3(...point).applyMatrix4(solid.inverse).toArray();
    return local.every((value, k) => value > solid.min[k] && value < solid.max[k]);
}

/**
 * Whether the segment from a to b crosses a box before it reaches b (slab test in the frame of the box).
 * @param {number[]} a
 * @param {number[]} b
 * @param {object} solid box
 * @return {boolean}
 */
function segmentHitsBox(a, b, solid) {
    const la = new THREE.Vector3(...a).applyMatrix4(solid.inverse);
    const lb = new THREE.Vector3(...b).applyMatrix4(solid.inverse);
    const from = [la.x, la.y, la.z];
    const dir = [lb.x - la.x, lb.y - la.y, lb.z - la.z];
    let t0 = 0;
    let t1 = 1 - 1e-6;
    for (let k = 0; k < 3; k++) {
        if (Math.abs(dir[k]) < EPS) {
            if (from[k] < solid.min[k] || from[k] > solid.max[k]) return false;
            continue;
        }
        let near = (solid.min[k] - from[k]) / dir[k];
        let far = (solid.max[k] - from[k]) / dir[k];
        if (near > far) [near, far] = [far, near];
        t0 = Math.max(t0, near);
        t1 = Math.min(t1, far);
        if (t0 > t1) return false;
    }
    return true;
}

/**
 * Whether a solid stands between the camera and a point (a point the solid holds is not judged against it).
 * @param {number[]} camera
 * @param {number[]} point
 * @param {object} solid
 * @return {boolean}
 */
export function solidBlocks(camera, point, solid) {
    if (solidContains(point, solid)) return false;
    if (solid.kind === 'box') return segmentHitsBox(camera, point, solid);
    return segmentDistanceSq(camera, point, solid.a, solid.b) < solid.r * solid.r;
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

/**
 * Sample points of a small cube around a point (its centre and corners).
 * @param {number[]} centre
 * @param {number} side
 * @return {Array<number[]>}
 */
function cubePoints(centre, side) {
    const h = side / 2;
    const points = [centre];
    for (const x of [-h, h]) for (const y of [-h, h]) for (const z of [-h, h]) points.push([centre[0] + x, centre[1] + y, centre[2] + z]);
    return points;
}

/**
 * The world sample points of a reference at a state: vehicle, part, character and object as the composition check of
 * timeline-evaluator.js takes them (targetSamplePoints), a tool as the box of its prop, an effector CHnn.<effector> and
 * a point:<id> of the execution as a small cube around them.
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @param {object|null} execution
 * @param {object|null} props
 * @return {Array<number[]>}
 */
export function subjectPoints(compiled, state, ref, execution = null, props = null) {
    if (ref === 'vehicle' || /^(part|character|object):/.test(ref)) return targetSamplePoints(compiled, state, ref);
    if (/^tool:/.test(ref)) {
        const tool = toolAt(compiled, state, ref, execution, props);
        if (!tool) return [];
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
        return vec3(at) ? cubePoints(at, DETAIL_BOX_M.effector) : [];
    }
    if (/^point:/.test(ref) && execution) {
        const point = itemOf(execution.interaction_points, ref);
        const frame = point ? frameAt(compiled, state, point.frame, execution) : null;
        return frame && vec3(point.position) ? cubePoints(new THREE.Vector3(...point.position).applyMatrix4(frame).toArray(), DETAIL_BOX_M.point) : [];
    }
    return [];
}

/**
 * The world points of the path of a surface event at a state (path points in the frame of its target).
 * @param {object} compiled
 * @param {object} state
 * @param {object} surface
 * @param {object|null} execution
 * @return {Array<number[]>}
 */
export function surfacePoints(compiled, state, surface, execution = null) {
    const frame = frameAt(compiled, state, surface.target, execution);
    if (!frame || !Array.isArray(surface.path)) return [];
    return surface.path.filter(vec3).map((point) => new THREE.Vector3(...point).applyMatrix4(frame).toArray());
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
 * @return {Array<number[]>}
 */
export function detailPoints(compiled, state, detail, execution = null, props = null) {
    if (!detail.surface) return subjectPoints(compiled, state, detail.ref, execution, props);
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
    return subjectPoints(compiled, state, String(detail.surface.target || detail.ref), execution, props);
}

/**
 * Whether a solid belongs to a subject: the parts of the vehicle for "vehicle", the person of an effector, the frame
 * object of a point, the subject itself.
 * @param {string} subject
 * @param {object} solid
 * @param {object|null} execution
 * @return {boolean}
 */
function ownSolid(subject, solid, execution) {
    if (subject === 'vehicle') return solid.owner === 'vehicle';
    if (solid.ref === subject) return true;
    if (subject.startsWith('point:')) {
        const point = execution ? itemOf(execution.interaction_points, subject) : null;
        if (!point) return false;
        if (point.frame === 'vehicle') return solid.owner === 'vehicle';
        const hand = /^hand:(CH\d+)\./.exec(point.frame || '');
        return hand ? solid.ref === `character:${hand[1]}` : solid.ref === point.frame;
    }
    const effector = /^(?:effector:)?(CH\d+)\./.exec(subject);
    return effector ? solid.ref === `character:${effector[1]}` : false;
}

/**
 * How much of a subject the camera sees through the solids of a frame: the share of its points in frame that a solid
 * hides, and the solid that hides most (ties to the first ref in sort order). A box that holds one of the points of the
 * subject overlaps it (a seat set in the box of its tail, a monitor on the box of its desk): which of the two hides the
 * other is left to the ID pass of the render layer for every point of the subject, not only for the points inside it.
 * @param {number[]} camera
 * @param {Array<number[]>} inFrame
 * @param {Array<object>} solids
 * @param {function(object): boolean} own
 * @return {{fraction:number|null, blocked:number, total:number, by:string|null}}
 */
export function occlusion(camera, inFrame, solids, own) {
    const others = solids.filter((solid) => !own(solid) && !(solid.kind === 'box' && inFrame.some((point) => solidContains(point, solid))));
    const counts = new Map();
    let blocked = 0;
    for (const point of inFrame) {
        const hit = others.find((solid) => solidBlocks(camera, point, solid));
        if (hit) {
            blocked += 1;
            counts.set(hit.ref, (counts.get(hit.ref) || 0) + 1);
        }
    }
    let by = null;
    let most = 0;
    for (const [ref, count] of [...counts.entries()].sort((a, b) => (a[0] < b[0] ? -1 : 1))) {
        if (count > most) { by = ref; most = count; }
    }
    return { fraction: inFrame.length ? blocked / inFrame.length : null, blocked, total: inFrame.length, by };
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

/**
 * The subjects composition.required names, with the window of each.
 * @param {object} plan
 * @return {Array<{index:number, ref:string, from_ms:number, to_ms:number, min_visible:number, path:string}>}
 */
export function requiredSubjects(plan) {
    return ((plan && plan.composition && plan.composition.required) || []).map((item, index) => ({
        index, ref: item.target, from_ms: item.from_ms, to_ms: item.to_ms, min_visible: finite(item.min_visible) ? item.min_visible : 0, path: `/composition/required/${index}`,
    }));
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
 * @param {object} plan
 * @param {object|null} execution
 * @param {{model?:object|null, behaviors?:object|null}|null} library the manifest of the 3D model and the behavior catalogue the execution pins
 * @return {Array<object>}
 */
export function requiredDetails(plan, execution, library = null) {
    if (!isObject(execution) || !Array.isArray(execution.expected_results)) return [];
    const output = (plan && plan.output) || {};
    const fps = Number(output.fps) || 24;
    const count = frameCount(Number(output.duration_ms) || 0, fps);
    const bindings = new Map((Array.isArray(execution.bindings) ? execution.bindings : []).filter(isObject).map((binding) => [binding.binding_id, binding]));
    const surfaces = new Map((Array.isArray(execution.surface_events) ? execution.surface_events : []).filter(isObject).map((surface) => [surface.id, surface]));
    const out = [];
    execution.expected_results.forEach((result, index) => {
        if (!isObject(result) || result.check !== 'state+render' || typeof result.subject !== 'string') return;
        const binding = bindings.get(result.binding_id) || null;
        const reading = resultReading(library && library.behaviors, binding, result);
        const span = reading.during ? stageSpan(binding, reading.during) : null;
        const from = span ? span.start_ms : (finite(result.visible_from_ms) ? result.visible_from_ms : 0);
        const end = span ? span.end_ms : (binding && finite(binding.end_ms) ? binding.end_ms : Number(output.duration_ms) || 0);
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
            end_ms: end,
            first_frame: first,
            last_frame: last,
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
 * subjects of composition.required and the results read on the rendered frames (requiredDetails()), each inside its
 * window, the look point of the camera when the frame has none. A component the shot works with (usedSetRefs()) and
 * the solid of a subject itself are never cut; the vehicle, the props and the people never are. Pure: the same input
 * gives the same cutaway.
 * @param {object} model frozen Moto3DModel
 * @param {object} plan frozen Moto3DShotPlan
 * @param {object|null} execution
 * @param {{tolerances?:object|null, props?:object|null, behaviors?:object|null, samples?:number|number[]|null, stateAt?:function(number): object}} options as cameraProblems(); samples = the exported frames read (every frame by default)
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
    const subjects = requiredSubjects(plan);
    const details = requiredDetails(plan, execution, { model, behaviors: options.behaviors || null });
    const props = options.props || null;
    const walls = new Set(compiled.layout.components.filter((component) => component.type === 'wall').map((component) => component.id));
    const setRefs = new Set(compiled.layout.components.filter((component) => component.type !== 'floor').map((component) => (component.type === 'wall' ? component.id : `object:${component.id}`)));
    const used = usedSetRefs(compiled, plan, execution);
    const found = new Map();
    const kept = new Set();
    frames.forEach((n, index) => {
        const t = frameTimeMs(n, fps);
        const current = states[index];
        const camera = current.camera.position;
        const solids = frameSolids(compiled, current, execution, props).filter((solid) => solid.kind === 'box' && setRefs.has(solid.ref));
        if (solids.length === 0) return;
        const boundaries = zoneMargins(camera, zone)
            .filter((margin) => margin.reason !== 'below_floor' && !(margin.reason === 'camera_zone' && linked.has(index)) && cameraFails(entry, 'zone_margin_m', margin.margin_m))
            .map((margin) => margin.reason);
        const project = projector(current.camera, aspect);
        const targets = [];
        for (const subject of subjects) {
            if (t < subject.from_ms || t > subject.to_ms) continue;
            targets.push({ refs: [subject.ref], points: framed(subjectPoints(compiled, current, subject.ref, execution, props), project).inFrame });
        }
        for (const detail of details) {
            if (n < detail.first_frame || n > detail.last_frame) continue;
            targets.push({ refs: [detail.ref, ...(detail.surface ? [detail.surface.target] : [])], points: framed(detailPoints(compiled, current, detail, execution, props), project).inFrame });
        }
        if (targets.length === 0 && vec3(current.camera.look_at)) targets.push({ refs: [], points: [current.camera.look_at] });
        const hits = new Map();
        for (const solid of solids) {
            if (solidContains(camera, solid)) { hits.set(solid.ref, { reason: 'inside', points: 0 }); continue; }
            let points = 0;
            for (const target of targets) {
                if (target.refs.some((ref) => ownSolid(ref, solid, execution))) continue;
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
 * @param {{tolerances?:object|null, props?:object|null, behaviors?:object|null, samples?:number|number[]|null, stateAt?:function(number): object, hidden?:string[]|null}} options tolerances = the tolerances document; props = the prop catalogue; behaviors = the behavior catalogue (how a result is read: requiredDetails()); samples = checkedFrames(); stateAt = the state function of the stage (default stateAt of timeline-evaluator.js with the execution); hidden = the solids of the set a cutaway hides (cutawayOf().hidden): they hide nothing and hold no camera, the boundaries of the set are still measured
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
    const subjects = requiredSubjects(plan);
    const details = requiredDetails(plan, execution, { model, behaviors: options.behaviors || null });
    const props = options.props || null;
    const cutAway = new Set(Array.isArray(options.hidden) ? options.hidden : []);
    const zoneRuns = new Runs();
    const subjectRuns = new Runs();
    const readable = details.map(() => ({ frames: 0, window: 0, first: null, smallest_px: Infinity, worst_occluded: 0, by: null, fails: { framing: 0, size: 0, occluded: 0 } }));
    const sampledAt = new Map(frames.map((n, index) => [n, index]));
    const visited = new Set(frames);
    for (const detail of details) for (let n = Math.max(0, detail.first_frame); n <= detail.last_frame; n++) visited.add(n);
    [...visited].sort((a, b) => a - b).forEach((n) => {
        const t = frameTimeMs(n, fps);
        const current = state(n);
        const camera = current.camera.position;
        const solids = frameSolids(compiled, current, execution, props).filter((solid) => !cutAway.has(solid.ref));
        const project = projector(current.camera, aspect);
        const index = sampledAt.has(n) ? sampledAt.get(n) : -1;
        if (index >= 0) sampledChecks(n, index, t, current, camera, solids, project);
        detailChecks(n, t, current, camera, solids, project);
    });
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
            if (t < subject.from_ms || t > subject.to_ms) continue;
            const points = subjectPoints(compiled, current, subject.ref, execution, props);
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
            const hidden = occlusion(camera, seen.inFrame, solids, (solid) => ownSolid(subject.ref, solid, execution));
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
            const points = detailPoints(compiled, current, detail, execution, props);
            if (detail.clear_of) {
                const person = /^character:(CH\d+)$/.exec(detail.ref);
                const shown = !person || !current.characters[person[1]] || current.characters[person[1]].visible !== false;
                const bike = framed(subjectPoints(compiled, current, detail.clear_of, execution, props), project).rect;
                const inside = bike ? points.map(project).filter((at) => at.front && at.x >= bike.x0 && at.x <= bike.x1 && at.y >= bike.y0 && at.y <= bike.y1).length : 0;
                record.overlap = Math.max(record.overlap || 0, inside);
                if (!shown) record.fails.vanished = (record.fails.vanished || 0) + 1;
                else if (!bike) record.fails.framing += 1;
                else if (inside > 0) record.fails.beside = (record.fails.beside || 0) + 1;
                else record.frames += 1;
                return;
            }
            if (points.length === 0) {
                record.fails.framing += 1;
                return;
            }
            const seen = framed(points, project);
            const px = seen.rect ? Math.max((seen.rect.x1 - seen.rect.x0) * width, (seen.rect.y1 - seen.rect.y0) * height) : 0;
            const target = detail.surface ? detail.surface.target : detail.ref;
            const hidden = occlusion(camera, seen.inFrame, solids, (solid) => ownSolid(target, solid, execution) || ownSolid(detail.ref, solid, execution));
            record.smallest_px = Math.min(record.smallest_px, px);
            if (hidden.fraction !== null && hidden.fraction > record.worst_occluded) { record.worst_occluded = hidden.fraction; record.by = hidden.by; }
            if (seen.inFrame.length / points.length < DETAIL_IN_FRAME_SHARE) record.fails.framing += 1;
            else if (!detail.lit_point && cameraFails(entry, 'detail_px', px)) record.fails.size += 1;
            else if (hidden.fraction !== null && cameraFails(entry, 'occluded_frac', hidden.fraction)) record.fails.occluded += 1;
            else record.frames += 1;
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
        const what = `kết quả ${detail.id} (${detail.kind} của ${detail.ref}${detail.surface ? `, dấu ${detail.surface.id}` : ''})`;
        const counted = `${record.frames}/${detail.min_frames} khung cần (trong ${record.window} khung xuất của khoảng ${fixed(detail.from_ms, 0)}–${fixed(detail.end_ms, 0)} ms)`;
        if (detail.clear_of) {
            problems.push(cameraProblem(plan, {
                code: 'camera.detail_unreadable', step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, binding_id: detail.binding_id, t_ms: at.t_ms, frame: at.frame, path: detail.path,
                expected: { measure: 'clear_of', result: detail.id, subject: detail.ref, clear_of: detail.clear_of, max_overlap_points: 0, min_frames: detail.min_frames },
                actual: { readable_frames: record.frames, window_frames: record.window, worst_overlap_points: record.overlap || 0, failed: { ...record.fails } },
                message: `${what}: ${detail.ref} vẫn ở trong khung bao của xe (${record.overlap || 0} điểm của người trong hộp bao của xe) nên xe chỉ đứng một mình ở ${counted}${record.fails.vanished ? `, ${record.fails.vanished} khung người bị ẩn` : ''} — sửa thời lượng step, phía người bước ra hoặc ${sourceText(driver)}, không tự dời người hay camera`,
            }));
            return;
        }
        if (detail.lit_point) {
            problems.push(cameraProblem(plan, {
                code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable', step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, binding_id: detail.binding_id, t_ms: at.t_ms, frame: at.frame, path: detail.path,
                expected: { measure: occluded ? 'occluded_frac' : 'lit_point', result: detail.id, subject: detail.ref, min_frames: detail.min_frames, max_occluded_frac: values.max_occluded_frac, in_frame_share: DETAIL_IN_FRAME_SHARE },
                actual: { readable_frames: record.frames, window_frames: record.window, worst_occluded_frac: record.worst_occluded, by: record.by, failed: { ...record.fails } },
                message: occluded
                    ? `${what}: chấm sáng của ${detail.ref} bị ${record.by || 'vật khác'} che (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ thấy ở ${counted} — sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                    : `${what}: chấm sáng của ${detail.ref} chỉ thấy ở ${counted}${record.window === 0 ? ': không có khung xuất nào trong khoảng đó' : `, ${record.fails.framing} khung đèn không nằm trong khung hình`} — sửa ${sourceText(driver)} hoặc thời lượng step trong nguồn, không tự dời camera`,
            }));
            return;
        }
        problems.push(cameraProblem(plan, {
            code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
            step_id: detail.step_id,
            actor: detail.actor,
            event_ids: detail.event_ids,
            binding_id: detail.binding_id,
            t_ms: at.t_ms,
            frame: at.frame,
            path: detail.path,
            expected: { measure: occluded ? 'occluded_frac' : 'detail_px', result: detail.id, subject: detail.ref, min_frames: detail.min_frames, min_detail_px: values.min_detail_px, max_occluded_frac: values.max_occluded_frac, in_frame_share: DETAIL_IN_FRAME_SHARE },
            actual: { readable_frames: record.frames, window_frames: record.window, smallest_px: smallest, worst_occluded_frac: record.worst_occluded, by: record.by, failed: { ...record.fails } },
            message: occluded
                ? `${what} bị ${record.by || 'vật khác'} che (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ đọc được ở ${counted} — sửa ${sourceText(driver)} hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                : `${what} chỉ đọc được ở ${counted}: ${record.window === 0 ? 'không có khung xuất nào trong khoảng đó' : `nhỏ nhất ${fixed(smallest, 0)} px (cần ${values.min_detail_px} px), ${record.fails.framing} khung không đủ nửa trong khung hình`} — sửa ${sourceText(driver)} hoặc thời lượng step trong nguồn, không tự dời camera`,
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
    const needed = Math.min(frames.length, entry && Number.isFinite(entry.min_frames) ? entry.min_frames : 6);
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
 * its lamp at LIT_POINT_MASK_SCALE.
 * @param {object} plan
 * @param {object|null} execution
 * @param {number} frame
 * @param {{model?:object|null, behaviors?:object|null}|null} library
 * @return {Array<{ref:string, path:string, key?:string, clear_of?:string|null, lit_point?:boolean, binding_id:string|null, step_id:string|null, actor:string|null, event_ids:string[], fallback?:string, scale?:number, held?:string|null}>}
 */
export function maskSubjectsAt(plan, execution, frame, library = null) {
    const fps = Number((plan && plan.output && plan.output.fps) || 24);
    const t = frameTimeMs(frame, fps);
    const out = [];
    for (const subject of requiredSubjects(plan)) {
        if (t >= subject.from_ms && t <= subject.to_ms) out.push({ ref: subject.ref, path: subject.path, binding_id: null, step_id: null, actor: null, event_ids: [] });
    }
    const points = new Map((isObject(execution) && Array.isArray(execution.interaction_points) ? execution.interaction_points : []).filter(isObject).map((point) => [point.id, point]));
    for (const detail of requiredDetails(plan, execution, library)) {
        if (frame < detail.first_frame || frame > detail.last_frame) continue;
        let ref = detail.surface ? detail.surface.target : detail.ref;
        if (ref.startsWith('point:') && points.has(ref) && typeof points.get(ref).frame === 'string') ref = points.get(ref).frame;
        const hand = /^(?:effector:)?(CH\d+)\.(hand_[lr])$/.exec(ref) || /^hand:(CH\d+)\.(?:hand_)?([lr])$/.exec(ref);
        const person = /^(?:effector:|hand:)?(CH\d+)\./.exec(ref);
        if (hand) ref = `${hand[1]}.${hand[2].startsWith('hand_') ? hand[2] : `hand_${hand[2]}`}`;
        else if (person) ref = `character:${person[1]}`;
        const fields = { path: detail.path, key: detail.key, binding_id: detail.binding_id, step_id: detail.step_id, actor: detail.actor, event_ids: detail.event_ids, min_frames: detail.min_frames };
        if (detail.surface && typeof detail.surface.id === 'string') {
            out.push({ ref: `surface:${detail.surface.id}`, ...fields, fallback: ref, scale: MARK_MASK_SCALE, held: null });
            continue;
        }
        if (detail.clear_of) {
            out.push({ ref, ...fields, clear_of: detail.clear_of, held: null });
            continue;
        }
        if (detail.lit_point) {
            out.push({ ref, ...fields, lit_point: true, scale: LIT_POINT_MASK_SCALE, held: /^(?:tool|part|object):/.test(ref) ? ref : null });
            continue;
        }
        out.push({ ref, ...fields, held: /^(?:tool|part|object):/.test(ref) ? ref : null });
    }
    return out;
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
 * A measurement whose subject has no object on the stage is not judged (`objects` 0).
 * @param {Array<{frame:number, t_ms:number, measured:Array<{ref:string, path:string, objects:number, visible_px:number, total_px:number, occluded_frac:number|null, bbox_px:{x0:number, y0:number, x1:number, y1:number}|null, binding_id?:string|null, step_id?:string|null, actor?:string|null, event_ids?:string[], min_frames?:number}>}>} rows the measured frames in order
 * @param {{plan:object, tolerances?:object|null, width?:number, height?:number}} context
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
    const minLit = litPointMinPx(width, height);
    (rows || []).forEach((row, index) => {
        for (const item of row.measured || []) {
            if (!(item.objects > 0) && !item.lit_point) continue;
            const occluded = item.occluded_frac !== null && item.occluded_frac !== undefined && cameraFails(entry, 'occluded_frac', item.occluded_frac);
            const box = item.bbox_px || null;
            if (String(item.path || '').startsWith('/expected_results/')) {
                const key = item.key || item.path;
                if (!details.has(key)) details.set(key, { item, measured: 0, readable: 0, occluded: 0, size: 0, smallest_px: Infinity, worst_occluded: 0, beside: 0, absent: 0, worst_overlap: 0, first: row });
                const record = details.get(key);
                const px = box && item.total_px > 0 ? Math.max(box.x1 - box.x0, box.y1 - box.y0) : 0;
                record.measured += 1;
                if (item.clear_of) {
                    const overlap = Number(item.overlap_px) || 0;
                    record.worst_overlap = Math.max(record.worst_overlap, overlap);
                    if (item.shown === false) record.vanished = (record.vanished || 0) + 1;
                    else if (!item.other_bbox_px) record.absent += 1;
                    else if (overlap > 0) record.beside += 1;
                    else record.readable += 1;
                    continue;
                }
                if (item.lit_point) {
                    const lit = item.objects > 0 ? Number(item.visible_px) || 0 : 0;
                    if (!(item.objects > 0)) record.no_lens = (record.no_lens || 0) + 1;
                    record.fewest_lit = Math.min(record.fewest_lit ?? Infinity, lit);
                    if (occluded && item.occluded_frac > record.worst_occluded) record.worst_occluded = item.occluded_frac;
                    if (occluded && lit > 0) record.occluded += 1;
                    else if (lit < minLit) record.size += 1;
                    else record.readable += 1;
                    continue;
                }
                record.smallest_px = Math.min(record.smallest_px, px);
                if (occluded && item.occluded_frac > record.worst_occluded) record.worst_occluded = item.occluded_frac;
                if (cameraFails(entry, 'detail_px', px)) record.size += 1;
                else if (occluded) record.occluded += 1;
                else record.readable += 1;
                continue;
            }
            const tall = box && item.total_px > 0 ? (box.y1 - box.y0) / height : 0;
            if (occluded) runs.add(`occluded|${item.path}|${item.ref}`, index, row.frame, item.occluded_frac, { item, row, reason: 'occluded', value: item.occluded_frac });
            if (cameraFails(entry, 'subject_height_frac', tall)) runs.add(`size|${item.path}|${item.ref}`, index, row.frame, -tall, { item, row, reason: 'size', value: tall });
        }
    });
    for (const run of runs.list()) {
        const { item, row, reason, value } = run.data;
        const step = stepAt(plan, row.t_ms);
        const span = `trên các khung đã dựng ${run.first}–${run.last}`;
        const base = { step_id: item.step_id ?? step.step_id, actor: item.actor ?? null, event_ids: item.event_ids ?? step.event_ids, binding_id: item.binding_id ?? null, t_ms: row.t_ms, frame: run.first, path: item.path || '/composition/required' };
        if (reason === 'occluded') {
            problems.push(cameraProblem(plan, {
                code: 'camera.obstructed', ...base,
                expected: { measure: 'occluded_frac', subject: item.ref, max_occluded_frac: values.max_occluded_frac },
                actual: { occluded_frac: value, worst: run.worst, worst_frame: run.worst_frame, visible_px: item.visible_px, total_px: item.total_px, frames: [run.first, run.last], count: run.count, measured: 'render' },
                message: `${span}, ${item.ref} bị che tới ${fixed(run.worst * 100, 0)}% hình của nó (tối đa ${fixed(values.max_occluded_frac * 100, 0)}%) — sửa số camera của shot đã duyệt hoặc vị trí người/vật trong nguồn, không tự dời camera`,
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
        const needed = Math.min(Number.isInteger(item.min_frames) && item.min_frames > 0 ? item.min_frames : 1, record.measured);
        if (record.readable >= needed) continue;
        if (item.clear_of) {
            problems.push(cameraProblem(plan, {
                code: 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: 'clear_of', subject: item.ref, clear_of: item.clear_of, max_overlap_px: 0, min_frames: needed },
                actual: { readable_frames: record.readable, measured_frames: record.measured, beside_frames: record.beside, worst_overlap_px: record.worst_overlap, absent_frames: record.absent, vanished_frames: record.vanished || 0, measured: 'render' },
                message: `trên khung đã dựng, ${item.ref} vẫn ở trong khung bao của xe (tới ${fixed(record.worst_overlap, 0)} px hình người trong hộp bao của xe) ở ${record.beside}/${record.measured} khung đo${record.absent ? `, ${record.absent} khung không thấy xe` : ''}${record.vanished ? `, ${record.vanished} khung người bị ẩn` : ''} — kết quả ${item.path} cần xe đứng một mình, người đã bước ra khỏi xe; sửa thời lượng step, phía người bước ra hoặc số camera của shot đã duyệt, không tự dời người hay camera`,
            }));
            continue;
        }
        const occluded = record.occluded > 0 && record.occluded >= record.size;
        if (item.lit_point) {
            const fewest = Number.isFinite(record.fewest_lit) ? record.fewest_lit : 0;
            problems.push(cameraProblem(plan, {
                code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
                step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
                t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
                expected: { measure: occluded ? 'occluded_frac' : 'lit_point', subject: item.ref, min_frames: needed, min_lit_px: minLit, frame_px: [width, height], max_occluded_frac: values.max_occluded_frac },
                actual: { readable_frames: record.readable, measured_frames: record.measured, fewest_lit_px: fewest, worst_occluded_frac: record.worst_occluded, failed: { size: record.size, occluded: record.occluded }, no_lens_frames: record.no_lens || 0, measured: 'render' },
                message: occluded
                    ? `trên khung đã dựng, mặt kính đèn ${item.ref} của ${item.path} bị che (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ thấy sáng ở ${record.readable}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                    : record.no_lens
                        ? `model không có mặt kính đèn cho ${item.ref} (${record.no_lens} khung đo không có gì để đo) nên không chứng minh được đèn sáng cho ${item.path} — dựng lại model bằng template có mặt kính đèn`
                        : `trên khung đã dựng, mặt kính đèn ${item.ref} của ${item.path} chỉ thấy sáng đủ ${minLit} điểm ảnh ở ${record.readable}/${needed} khung đo (${record.size} khung ít hơn, ít nhất ${fixed(fewest, 0)} điểm ảnh) — sửa số camera hoặc thời lượng step trong nguồn, không tự dời camera`,
            }));
            continue;
        }
        const smallest = Number.isFinite(record.smallest_px) ? record.smallest_px : 0;
        problems.push(cameraProblem(plan, {
            code: occluded ? 'camera.obstructed' : 'camera.detail_unreadable',
            step_id: item.step_id ?? null, actor: item.actor ?? null, event_ids: item.event_ids ?? [], binding_id: item.binding_id ?? null,
            t_ms: record.first.t_ms, frame: record.first.frame, path: item.path,
            expected: { measure: occluded ? 'occluded_frac' : 'detail_px', subject: item.ref, min_frames: needed, min_detail_px: values.min_detail_px, max_occluded_frac: values.max_occluded_frac },
            actual: { readable_frames: record.readable, measured_frames: record.measured, smallest_px: smallest, worst_occluded_frac: record.worst_occluded, failed: { size: record.size, occluded: record.occluded }, measured: 'render' },
            message: occluded
                ? `trên khung đã dựng, chi tiết ${item.ref} của ${item.path} bị che (tới ${fixed(record.worst_occluded * 100, 0)}%) nên chỉ đọc được ở ${record.readable}/${needed} khung đo — sửa số camera của shot đã duyệt hoặc vị trí người/vật của step trong nguồn, không tự dời camera`
                : `trên khung đã dựng, chi tiết ${item.ref} của ${item.path} chỉ đọc được ở ${record.readable}/${needed} khung đo: nhỏ nhất ${fixed(smallest, 0)} px (cần ${values.min_detail_px} px) — sửa số camera hoặc thời lượng step trong nguồn, không tự dời camera`,
        }));
    }
    return problems;
}
