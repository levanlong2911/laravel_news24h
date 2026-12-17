import * as THREE from '../../vendor/three/three.module.js';
import { clamp, interpolateSorted, smoothstep, sortKeys } from './interpolation.js';
import { deformAll, deformTarget } from './deformation.js';
import { buildSurfaceMark, pathLengths, revealProgress, revealShare, surfaceHead } from './surface-marks.js';
import { extentToThreeBox } from './coordinates.js';
import { COUNTED_VERSIONS, lastFrameMs, planFps, planHolds } from './contract.js';
import { executionProblem, sourceWindows } from './execution-contract.js';
import { applyGrip, skinMatrix, NEUTRAL_GRIP_PROFILE_ID, NEUTRAL_SURFACE_GRIP_PROFILE_ID, handGripProfile } from './hand-rig.js';
import { setGloves } from './character-rig.js';
import { holdProfile } from './grip-fit.js';
import { componentJoints, componentPointPositions } from './props-builder.js';

/**
 * Execution runtime (CONTRACT §3, §7 C2): reads the generic items of an execution document — bindings and their stages,
 * resources, interaction points, deformations, surface events, hand actions, mechanisms, constraints and expected
 * results — never behavior ids. Everything here is a pure function of the documents and an absolute time: the same
 * input and time give the same values whatever was asked before, nothing accumulates between calls.
 * `compileExecution` indexes a frozen execution once (memoised by object identity of execution, plan, model, props and
 * tolerances, like compilePlan). The evaluator (timeline-evaluator.js) reads mechanisms, wear, foot locks and two-hand
 * holds while it solves a frame (SPEC §9 steps 3–4), then `executionStateAt` gives the execution part of the state
 * (steps 2 and 5), `executionProblemsAt` holds that state to the tolerances (step 7).
 * Time rules: a binding, a stage, a hand action and a constraint are active on [start_ms, end_ms) — and at end_ms
 * itself when end_ms is the end of the shot; keys hold their first value before the first key and their last after the
 * last; a worn item stays worn from the start of its wear constraint on (until another item takes the slot); a grip
 * blends in from the one before over blend_ms from start_ms on and back to "relaxed" over the same blend after end_ms
 * when no other hand action follows.
 * Points: a REF resolves to one world point of a state — point:<id> its frame and position (a deformed target bends
 * it), an effector its position, part:Pnn the centre of its extent (its bottom centre as the subject of a support),
 * object:XXnn the centre of its top, tool:<id> its origin, character:CHnn the chest, vehicle the centre of its rest box.
 * The tip of a tool that draws is the prop catalogue point of kind tool_tip (scaled by the resource), else an
 * interaction point of kind tool_tip in the frame of the tool, else its origin; the tip of an effector is the effector.
 * A contact, support, handover or keep-clear constraint measures from its subject point — the tip of a tool when it
 * names the tool tip (params.point "tool_tip" or tolerance tool_tip), the bottom of a part or of the shown vehicle for a
 * support — to the nearest point of what its target occupies (the box of a set component up to its height, the extent
 * of a part, the catalogue parts of a prop, the shown parts of the vehicle); a point or a person target is a point.
 * Joints of set components and props (compiled with the prop catalogue): a catalogue point rides the chain of its joint
 * at the values the mechanisms give at t (`<owner>.joint:<name>`, the joint default without one), the own joint first,
 * then its parents, with the arithmetic of propPointPositions / componentPointPositions; an interaction point that lies
 * within POINT_MATCH_M of a catalogue point of its frame (in the default pose) is that point and rides with it; an
 * interaction point that is no catalogue point stays fixed in its frame. What is placed on a component — a child
 * attached to object:XXnn and the top of the component — rides its carrier joint: the joint of its first catalogue
 * point of kind support (the deck of a lift). At the default values every joint stands where the builder draws it, so a
 * shot whose mechanisms move no joint has the same state as before.
 */

/** @var {string} */
export const EXECUTION_RUNTIME_VERSION = 'moto-3d-execution-runtime-v1';

/** @var {string} */
export const EXECUTION_FORMAT = 'moto-3d-execution-v1';

/** @var {string[]} the codes executionProblemsAt raises */
export const RUNTIME_CODES = Object.freeze(['execution.contact_lost', 'execution.result_not_visible', 'execution.joint_limit', 'execution.clearance_lost']);

/** @var {string[]} the kinds of constraint whose gap is a contact an action needs to be performed (contact_required): a tool, an effector or a part on its target, and an object passed from hand to hand; a two-hand hold and the tip of what draws a mark are such contacts too */
export const ACTION_CONTACT_KINDS = Object.freeze(['contact', 'handover']);

/** @var {string[]} the compilers whose along_path marks run at an even speed over their window (revealProgress()), as they were drawn: an execution pinned to any other compiler reveals them on the whole ms of their vertices (revealShare()) */
export const EVEN_REVEAL_COMPILERS = Object.freeze(['moto-3d-behavior-compiler-v1', 'moto-3d-behavior-compiler-v2', 'moto-3d-behavior-compiler-v3', 'moto-3d-behavior-compiler-v4', 'moto-3d-behavior-compiler-v5']);

/** @var {string} */
export const REST_GRIP = 'relaxed';

/** @var {Object<string, object>} the initial values of CONTRACT §6, read when no tolerances document is given */
export const TOLERANCE_DEFAULTS = Object.freeze({
    source_number_m: { max_diff_m: 1e-6 },
    mechanical_contact: { max_gap_m: 0.003 },
    hand_grip: { max_gap_m: 0.015 },
    tool_tip: { max_gap_m: 0.002 },
    foot_support: { max_gap_m: 0.01, max_slip_m: 0.005 },
    two_hand_hold: { max_drift_m: 0.01 },
    result: { min_frames: 6 },
    continuity: { position_m: 0.01, angle_deg: 1.0, progress: 0.01 },
});

/** @var {number} the distance (metres) within which an interaction point is the catalogue point of its component or prop */
export const POINT_MATCH_M = 0.001;

/** @var {WeakMap<object, Map<object, Map<object, Array<object>>>>} */
const cache = new WeakMap();

/** @var {object} */
const NONE = {};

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
function isVec3(value) {
    return Array.isArray(value) && value.length === 3 && value.every((v) => typeof v === 'number' && Number.isFinite(v));
}

/**
 * @param {Array<*>|undefined} value
 * @return {Array<object>}
 */
function list(value) {
    return Array.isArray(value) ? value.filter(isObject) : [];
}

/**
 * @param {number[]} a
 * @param {number[]} b
 * @return {number}
 */
function distance(a, b) {
    return Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
}

/**
 * @param {number[]|undefined} position
 * @param {number[]|undefined} rotationDeg
 * @param {number[]|undefined} scale
 * @return {THREE.Matrix4}
 */
function composeMatrix(position, rotationDeg, scale) {
    const p = position || [0, 0, 0];
    const r = rotationDeg || [0, 0, 0];
    const s = scale || [1, 1, 1];
    const q = new THREE.Quaternion().setFromEuler(new THREE.Euler((r[0] * Math.PI) / 180, (r[1] * Math.PI) / 180, (r[2] * Math.PI) / 180, 'XYZ'));
    return new THREE.Matrix4().compose(new THREE.Vector3(p[0], p[1], p[2]), q, new THREE.Vector3(s[0], s[1], s[2]));
}

/**
 * The entry of a tolerances document by key: `document[key]` (or `document.tolerances[key]`), else CONTRACT §6.
 * @param {object|null} tolerances
 * @param {string} key
 * @return {object}
 */
export function toleranceOf(tolerances, key) {
    if (isObject(tolerances)) {
        if (isObject(tolerances[key])) return tolerances[key];
        if (isObject(tolerances.tolerances) && isObject(tolerances.tolerances[key])) return tolerances.tolerances[key];
    }
    return TOLERANCE_DEFAULTS[key] || {};
}

/**
 * A prop of the prop catalogue by id (`props` as an object by id or a list with `id`).
 * @param {object|null} catalog
 * @param {string} id
 * @return {object|null}
 */
export function propOf(catalog, id) {
    if (!isObject(catalog) || !id) return null;
    const props = catalog.props;
    if (isObject(props)) return isObject(props[id]) ? props[id] : null;
    if (Array.isArray(props)) return props.find((entry) => isObject(entry) && entry.id === id) || null;
    return null;
}

/**
 * @param {number[]} min
 * @param {number[]} max
 * @return {Array<number[]>} the eight corners of a box
 */
function boxCorners(min, max) {
    const out = [];
    for (const x of [min[0], max[0]]) for (const y of [min[1], max[1]]) for (const z of [min[2], max[2]]) out.push([x, y, z]);
    return out;
}

/**
 * The box of a prop at rest in its own frame (every part of the catalogue entry, turned by its rotation), scaled.
 * @param {object|null} def catalogue prop
 * @param {number} scale
 * @return {{min:number[], max:number[]}|null}
 */
function propBox(def, scale) {
    if (!isObject(def) || !Array.isArray(def.parts) || def.parts.length === 0) return null;
    const box = new THREE.Box3();
    for (const part of def.parts) {
        if (!isObject(part) || !isVec3(part.position)) continue;
        let half;
        if (part.shape === 'box' && isVec3(part.size)) half = part.size.map((v) => v / 2);
        else if (part.shape === 'cylinder') {
            const radius = Math.max(Number(part.radius) || 0, Number(part.radius_top ?? part.radius) || 0);
            const length = (Number(part.length) || 0) / 2;
            half = part.axis === 'x' ? [length, radius, radius] : (part.axis === 'z' ? [radius, radius, length] : [radius, length, radius]);
        } else if (part.shape === 'sphere') {
            const s = isVec3(part.scale) ? part.scale : [1, 1, 1];
            half = s.map((v) => v * (Number(part.radius) || 0));
        } else if (part.shape === 'tube' && Array.isArray(part.path)) {
            const r = Number(part.radius) || 0;
            const inner = new THREE.Box3().setFromPoints(part.path.filter(isVec3).map((p) => new THREE.Vector3(...p)));
            if (inner.isEmpty()) continue;
            const rotation = composeMatrix(part.position, part.rotation_deg, null);
            for (const corner of boxCorners(inner.min.toArray().map((v) => v - r), inner.max.toArray().map((v) => v + r))) box.expandByPoint(new THREE.Vector3(...corner).applyMatrix4(rotation));
            continue;
        } else continue;
        const rotation = composeMatrix(part.position, part.rotation_deg, null);
        for (const corner of boxCorners(half.map((v) => -v), half)) box.expandByPoint(new THREE.Vector3(...corner).applyMatrix4(rotation));
    }
    if (box.isEmpty()) return null;
    return { min: box.min.toArray().map((v) => v * scale), max: box.max.toArray().map((v) => v * scale) };
}

/**
 * @param {number[]} at fractions of the size
 * @param {number[]|undefined} offset metres
 * @param {number[]} size
 * @return {number[]}
 */
function atSize(at, offset, size) {
    const o = offset || [0, 0, 0];
    return [at[0] * size[0] + o[0], at[1] * size[1] + o[1], at[2] * size[2] + o[2]];
}

/**
 * The jointed owners of an execution (set components and props whose catalogue entry has joints), with the pivot of
 * each joint and the place of each catalogue point at joint value 0 in the frame of the owner.
 * @param {object|null} plan
 * @param {Map<string, object>} resources compiled resources (with their prop)
 * @param {object|null} props the prop catalogue
 * @return {Map<string, {ref:string, joints:Object<string, object>, pivots:Object<string, number[]>, points:Object<string, {zero:number[], joint:string|null, kind:string}>, carrier:string|null}>}
 */
function jointedOwners(plan, resources, props) {
    const owners = new Map();
    if (!isObject(props)) return owners;
    const components = (plan && plan.environment && plan.environment.instance && plan.environment.instance.components) || [];
    for (const component of components) {
        const def = isObject(component) && isObject(props.components) ? props.components[component.type] : null;
        if (!isObject(def) || !isObject(def.joints) || Object.keys(def.joints).length === 0 || !isVec3(component.size)) continue;
        const pivots = {};
        for (const [name, joint] of Object.entries(def.joints)) pivots[name] = atSize(joint.pivot_at, joint.pivot_offset_m, component.size);
        const points = {};
        for (const [name, point] of Object.entries(def.points || {})) points[name] = { zero: atSize(point.at, point.offset_m, component.size), joint: point.joint || null, kind: point.kind };
        const support = Object.values(points).find((point) => point.kind === 'support' && point.joint && def.joints[point.joint]);
        owners.set(`object:${component.id}`, { ref: `object:${component.id}`, joints: componentJoints(def, component), pivots, points, carrier: support ? support.joint : null });
    }
    for (const resource of resources.values()) {
        const def = resource.prop;
        if (!isObject(def) || !isObject(def.joints) || Object.keys(def.joints).length === 0) continue;
        const scale = resource.scale;
        const pivots = {};
        for (const [name, joint] of Object.entries(def.joints)) pivots[name] = joint.pivot.map((v) => v * scale);
        const points = {};
        for (const [name, point] of Object.entries(def.points || {})) points[name] = { zero: point.position.map((v) => v * scale), joint: point.joint || null, kind: point.kind };
        owners.set(resource.id, { ref: resource.id, joints: def.joints, pivots, points, carrier: null });
    }
    return owners;
}

/**
 * One joint as a matrix of the frame of its owner: a move along its axis (prismatic, metres) or a turn about its axis
 * through its pivot (revolute, degrees).
 * @param {object} joint catalogue joint
 * @param {number[]} pivot
 * @param {number} value
 * @return {THREE.Matrix4}
 */
function jointMatrix(joint, pivot, value) {
    const axis = new THREE.Vector3(joint.axis[0], joint.axis[1], joint.axis[2]).normalize();
    if (joint.type === 'prismatic') return new THREE.Matrix4().makeTranslation(axis.x * value, axis.y * value, axis.z * value);
    return new THREE.Matrix4().makeTranslation(pivot[0], pivot[1], pivot[2])
        .multiply(new THREE.Matrix4().makeRotationAxis(axis, (value * Math.PI) / 180))
        .multiply(new THREE.Matrix4().makeTranslation(-pivot[0], -pivot[1], -pivot[2]));
}

/**
 * The chain of a joint (its own move first, then each parent's) at the values a function gives.
 * @param {object} owner jointedOwners() entry
 * @param {string} name
 * @param {function(string, object): number} valueOf
 * @return {THREE.Matrix4} maps a point at joint value 0 to its place at those values
 */
function chainMatrix(owner, name, valueOf) {
    let matrix = new THREE.Matrix4();
    let current = name;
    const seen = new Set();
    while (current && owner.joints[current] && !seen.has(current)) {
        seen.add(current);
        const joint = owner.joints[current];
        matrix = jointMatrix(joint, owner.pivots[current], valueOf(current, joint)).multiply(matrix);
        current = joint.parent || null;
    }
    return matrix;
}

/**
 * The value of a joint of an owner at t: its mechanism, else its default.
 * @param {object} compiled
 * @param {string} ownerRef
 * @param {string} name
 * @param {object} joint
 * @param {number} t
 * @return {number}
 */
function jointValueAt(compiled, ownerRef, name, joint, t) {
    const value = mechanismValue(compiled, `${ownerRef}.joint:${name}`, t);
    return typeof value === 'number' && Number.isFinite(value) ? value : (typeof joint.default === 'number' ? joint.default : 0);
}

/**
 * How a joint of a component or a prop has carried what rides it at t, from the default pose: chain(t) · chain(default)⁻¹
 * (identity for an owner or a joint the execution does not know, and while the joint stands at its default).
 * @param {object} compiled compileExecution() (with the prop catalogue)
 * @param {string} ownerRef object:XXnn | tool:<id>
 * @param {string|null} name
 * @param {number} t
 * @return {THREE.Matrix4}
 */
export function rideMatrix(compiled, ownerRef, name, t) {
    const owner = compiled.owners ? compiled.owners.get(ownerRef) : null;
    if (!owner || !name || !owner.joints[name]) return new THREE.Matrix4();
    const now = chainMatrix(owner, name, (joint, def) => jointValueAt(compiled, ownerRef, joint, def, t));
    const rest = chainMatrix(owner, name, (joint, def) => (typeof def.default === 'number' ? def.default : 0));
    return now.multiply(rest.invert());
}

/**
 * The carrier joint of a set component: the joint of its first catalogue point of kind support, null without one.
 * @param {object} compiled
 * @param {string} objectRef object:XXnn
 * @return {string|null}
 */
export function carrierOf(compiled, objectRef) {
    const owner = compiled.owners ? compiled.owners.get(objectRef) : null;
    return owner ? owner.carrier : null;
}

/**
 * Where a catalogue point of a jointed owner stands at t, in the frame of the owner (null when the owner or the point is
 * not known).
 * @param {object} compiled
 * @param {string} ownerRef
 * @param {string} name catalogue point name
 * @param {number} t
 * @return {number[]|null}
 */
export function catalogPointAt(compiled, ownerRef, name, t) {
    const owner = compiled.owners ? compiled.owners.get(ownerRef) : null;
    const point = owner ? owner.points[name] : null;
    if (!point) return null;
    const matrix = point.joint ? chainMatrix(owner, point.joint, (joint, def) => jointValueAt(compiled, ownerRef, joint, def, t)) : new THREE.Matrix4();
    return new THREE.Vector3(point.zero[0], point.zero[1], point.zero[2]).applyMatrix4(matrix).toArray();
}

/**
 * Where an interaction point stands at t in the frame it is given in: its position carried by the joint of the
 * catalogue point it is (see the module doc), else its position.
 * @param {object} compiled
 * @param {string} pointId point:<id>
 * @param {number} t
 * @return {number[]|null}
 */
export function restPoint(compiled, row, t, toWorld) {
    const point = typeof row.target === 'string' ? compiled.points.get(row.target) : null;
    const local = point ? pointLocalAt(compiled, row.target, t) : null;
    if (!point || !local) return null;
    const offset = row.params && Array.isArray(row.params.offset) ? row.params.offset : [0, 0, 0];
    return toWorld(point.frame, [0, 1, 2].map((k) => local[k] + (Number(offset[k]) || 0)));
}

export function pointLocalAt(compiled, pointId, t) {
    const point = compiled.points.get(pointId);
    if (!point || !isVec3(point.position)) return null;
    const ride = compiled.pointRides ? compiled.pointRides.get(pointId) : null;
    if (!ride) return point.position.slice();
    return new THREE.Vector3(point.position[0], point.position[1], point.position[2]).applyMatrix4(rideMatrix(compiled, point.frame, ride, t)).toArray();
}

/**
 * The catalogue point each interaction point is, by the joint it rides: a point in the frame of a jointed owner within
 * POINT_MATCH_M of one of its catalogue points in the default pose, when that catalogue point is on a joint.
 * @param {Map<string, object>} owners
 * @param {Map<string, object>} points
 * @return {Map<string, string>} point id → joint name
 */
function pointRidesOf(owners, points) {
    const rides = new Map();
    for (const [id, point] of points) {
        const owner = owners.get(point.frame);
        if (!owner || !isVec3(point.position)) continue;
        let best = null;
        let bestDistance = Infinity;
        for (const entry of Object.values(owner.points)) {
            const at = entry.joint ? new THREE.Vector3(...entry.zero).applyMatrix4(chainMatrix(owner, entry.joint, (name, def) => (typeof def.default === 'number' ? def.default : 0))).toArray() : entry.zero;
            const d = distance(at, point.position);
            if (d < bestDistance) { best = entry; bestDistance = d; }
        }
        if (best && best.joint && bestDistance <= POINT_MATCH_M) rides.set(id, best.joint);
    }
    return rides;
}

/**
 * @param {string|null|undefined} ref
 * @return {string}
 */
export function parentKey(ref) {
    if (!ref || ref === 'vehicle') return 'vehicle';
    if (ref === 'world') return 'world';
    const hand = /^hand:(CH\d+)\.(?:hand_)?(l|r)$/.exec(ref);
    if (hand) return `hand:${hand[1]}.${hand[2]}`;
    return ref;
}

/**
 * @param {number} t
 * @param {number} start
 * @param {number} end
 * @param {number} durationMs
 * @return {boolean} t inside [start, end), or at end when end closes the shot
 */
function activeAt(t, start, end, durationMs) {
    if (t < start) return false;
    if (t < end) return true;
    return t === end && end >= durationMs;
}

/**
 * Compiles an execution once for a model and a plan (memoised by identity of every input).
 * @param {object} model Moto3DModel
 * @param {object} plan Moto3DShotPlan (core motion already compiled into it)
 * @param {object} execution Moto3DExecution
 * @param {{props?:object|null, tolerances?:object|null}} options the prop catalogue (tool tips, joints) and the tolerances document
 * @return {object}
 */
export function compileExecution(model, plan, execution, options = {}) {
    const props = options.props || null;
    const tolerances = options.tolerances || null;
    let byPlan = cache.get(execution);
    if (!byPlan) {
        byPlan = new Map();
        cache.set(execution, byPlan);
    }
    let byModel = byPlan.get(plan || NONE);
    if (!byModel) {
        byModel = new Map();
        byPlan.set(plan || NONE, byModel);
    }
    let entries = byModel.get(model || NONE);
    if (!entries) {
        entries = [];
        byModel.set(model || NONE, entries);
    }
    const found = entries.find((entry) => entry.props === props && entry.tolerances === tolerances);
    if (found) return found.compiled;
    const compiled = buildExecution(model, plan, execution, props, tolerances);
    entries.push({ props, tolerances, compiled });
    return compiled;
}

/**
 * @param {object} model
 * @param {object} plan
 * @param {object} execution
 * @param {object|null} props
 * @param {object|null} tolerances
 * @return {object}
 */
function buildExecution(model, plan, execution, props, tolerances) {
    const output = (plan && plan.output) || {};
    const durationMs = typeof output.duration_ms === 'number' ? output.duration_ms : 0;
    const fps = planFps(plan);
    const anchorMm = model && model.coordinate && typeof model.coordinate.x_anchor_mm === 'number' ? model.coordinate.x_anchor_mm : 0;
    const parts = new Map();
    for (const part of (model && model.parts) || []) {
        if (!isObject(part) || part.present === false || !part.generator) continue;
        const t = part.transform || {};
        const restInv = composeMatrix(t.position, t.rotation_deg, t.scale).invert();
        let centre = new THREE.Vector3();
        let bottom = new THREE.Vector3();
        let local = null;
        let vehicleBox = null;
        if (part.extent_mm) {
            const box = extentToThreeBox(part.extent_mm, anchorMm);
            centre = new THREE.Vector3().fromArray(box.center).applyMatrix4(restInv);
            bottom = new THREE.Vector3(box.center[0], box.min[1], box.center[2]).applyMatrix4(restInv);
            vehicleBox = { min: box.min.slice(), max: box.max.slice() };
            const inPart = new THREE.Box3().setFromPoints(boxCorners(box.min, box.max).map((corner) => new THREE.Vector3(...corner).applyMatrix4(restInv)));
            local = { min: inPart.min.toArray(), max: inPart.max.toArray() };
        }
        parts.set(part.part_id, { centre: centre.toArray(), bottom: bottom.toArray(), box: local, vehicle_box: vehicleBox });
    }
    const index = (name) => list(execution[name]).map((row, i) => ({ ...row, at: `/${name}/${i}`, order: i }));
    const bindings = index('bindings')
        .map((binding) => ({ ...binding, segments: list(binding.segments).map((s) => ({ ...s })).sort((a, b) => a.start_ms - b.start_ms) }))
        .sort((a, b) => (a.start_ms - b.start_ms) || (a.order - b.order));
    const bindingById = new Map(bindings.map((binding) => [binding.binding_id, binding]));
    const resources = new Map();
    for (const resource of index('resources')) {
        if (typeof resource.id !== 'string') continue;
        const prop = propOf(props, resource.prop_id);
        const scale = typeof resource.scale === 'number' ? resource.scale : 1;
        resources.set(resource.id, { ...resource, prop, parent: parentKey(resource.parent_at_start), scale, box: propBox(prop, scale) });
    }
    const points = new Map();
    for (const point of index('interaction_points')) if (typeof point.id === 'string') points.set(point.id, point);
    const deformations = index('deformations').map((row) => ({
        ...row,
        keys: sortKeys(list(row.keys).map((key) => ({ t_ms: key.t_ms, value: key.progress }))),
    }));
    const deformationsByTarget = new Map();
    for (const row of deformations) {
        if (!deformationsByTarget.has(row.target)) deformationsByTarget.set(row.target, []);
        deformationsByTarget.get(row.target).push(row);
    }
    const carried = carriedRows(plan);
    const pinned = isObject(execution.pins) && typeof execution.pins.compiler === 'string' ? execution.pins.compiler : null;
    const wholeMs = pinned !== null && !EVEN_REVEAL_COMPILERS.includes(pinned);
    const surfaces = [...index('surface_events'), ...carried.surfaces].map((row) => {
        const path = Array.isArray(row.path) ? row.path.filter(isVec3) : [];
        return { ...row, path, lengths: pathLengths(path), whole_ms: wholeMs, cut_normal: cutNormal(execution, row, bindingById.get(row.binding_id) || null, resources.has(row.target) ? resources.get(row.target).prop : null) };
    });
    const hands = new Map();
    for (const row of index('hand_actions')) {
        const key = `${row.actor}.${row.hand}`;
        if (!hands.has(key)) hands.set(key, []);
        const turn = row.hold ? Number(bindingById.get(row.binding_id)?.parameters?.hand_turn_deg) || 0 : 0;
        hands.get(key).push(turn === 0 ? row : { ...row, hold: { ...row.hold, turn_deg: turn } });
    }
    for (const rows of hands.values()) rows.sort((a, b) => (a.start_ms - b.start_ms) || (a.order - b.order));
    if (plan && planHolds(plan, COUNTED_VERSIONS)) for (const [key, rows] of hands) rows.forEach((row, i) => { row.until_ms = heldUntil(plan, execution, key, row, rows[i + 1] || null); });
    const mechanisms = new Map();
    for (const row of index('mechanisms')) {
        const key = `${row.target}.${row.property}`;
        const keys = sortKeys(list(row.keys).map((item) => ({ t_ms: item.t_ms, value: item.value })));
        if (keys.length === 0) continue;
        if (!mechanisms.has(key)) mechanisms.set(key, []);
        mechanisms.get(key).push({ ...row, key, keys });
    }
    for (const rows of mechanisms.values()) rows.sort((a, b) => (a.keys[0].t_ms - b.keys[0].t_ms) || (a.order - b.order));
    const constraints = index('constraints');
    const wear = new Map();
    const feet = new Map();
    const twoHands = new Map();
    for (const row of carried.wear) {
        const key = `${row.character}.${row.params.slot}`;
        if (!wear.has(key)) wear.set(key, []);
        wear.get(key).push(row);
    }
    for (const row of constraints) {
        if (row.kind === 'wear' && isObject(row.params) && typeof row.params.slot === 'string') {
            const actor = actorOf(row, bindingById);
            if (!actor) continue;
            const key = `${actor}.${row.params.slot}`;
            if (!wear.has(key)) wear.set(key, []);
            wear.get(key).push(row);
        } else if (row.kind === 'foot_lock') {
            const effector = /^(CH\d+)\.(foot_l|foot_r)$/.exec(String(row.subject || ''));
            if (!effector) continue;
            const key = `${effector[1]}.${effector[2]}`;
            if (!feet.has(key)) feet.set(key, []);
            feet.get(key).push(row);
        } else if (row.kind === 'two_hand_hold') {
            const actor = actorOf(row, bindingById);
            if (!actor) continue;
            if (!twoHands.has(actor)) twoHands.set(actor, []);
            twoHands.get(actor).push(row);
        }
    }
    for (const rows of wear.values()) rows.sort((a, b) => (a.start_ms - b.start_ms) || (a.order - b.order));
    const owners = jointedOwners(plan, resources, props);
    return {
        format: EXECUTION_RUNTIME_VERSION,
        execution,
        model,
        plan,
        props,
        tolerances,
        shot_id: execution.shot_id ?? (plan ? plan.shot_id : null) ?? null,
        duration_ms: durationMs,
        fps,
        last_frame_ms: lastFrameMs(durationMs, fps),
        parts,
        bindings,
        bindingById,
        resources,
        points,
        deformations,
        deformationsByTarget,
        surfaces,
        hands,
        mechanisms,
        constraints,
        wear,
        feet,
        twoHands,
        owners,
        pointRides: pointRidesOf(owners, points),
        results: index('expected_results'),
    };
}

/**
 * What a plan opens with that no binding of its execution makes (initial_state.carried, plan 1.3.0), as rows of an
 * execution: each mark kept from before a surface event whole from 0 ms and drawn by nothing (id carried:<id>, with the
 * normal it was kept with), each piece of gear worn from the start a wear row from 0 ms (before every wear constraint of
 * the execution on its slot). A plan without it gives none.
 * @param {object|null} plan
 * @return {{surfaces:Array<object>, wear:Array<object>}}
 */
export function carriedRows(plan) {
    const carried = plan && isObject(plan.initial_state) && isObject(plan.initial_state.carried) ? plan.initial_state.carried : null;
    if (!carried) return { surfaces: [], wear: [] };
    const surfaces = list(carried.surfaces).filter((row) => isObject(row) && typeof row.id === 'string').map((row, i) => ({
        id: `carried:${row.id}`, binding_id: null, target: row.target, kind: row.kind, path: row.path, width_m: row.width_m, depth_m: row.depth_m ?? null,
        color: row.color, params: isObject(row.params) ? row.params : {}, normal: isVec3(row.normal) ? row.normal.slice() : null, start_ms: 0, end_ms: 0,
        reveal: 'at_end', drawn_by: null, carried: row.from || null, at: `/initial_state/carried/surfaces/${i}`, order: -1,
    }));
    const wear = list(carried.worn).filter((row) => isObject(row) && typeof row.slot === 'string').map((row, i) => ({
        id: `carried:wear:${row.character}.${row.slot}`, kind: 'wear', binding_id: null, character: row.character, subject: `${row.character}.${row.slot}`,
        params: { slot: row.slot, item: row.item }, start_ms: 0, end_ms: 0, carried: row.from || null, at: `/initial_state/carried/worn/${i}`, order: -1,
    }));
    return { surfaces, wear };
}

/**
 * The person a constraint acts for: the person of its subject or target effector, else the actor of its binding.
 * @param {object} row
 * @param {Map<string, object>} bindingById
 * @return {string|null}
 */
function actorOf(row, bindingById) {
    for (const ref of [row.subject, row.target]) {
        const match = /^(CH\d+)\./.exec(String(ref || ''));
        if (match) return match[1];
    }
    const binding = bindingById.get(row.binding_id);
    return binding && /^CH\d+$/.test(binding.actor || '') ? binding.actor : null;
}

/**
 * Value of one mechanism key at t: of the mechanism whose first key is the latest at or before t (the first one before
 * every key), interpolated by its own interpolation, held outside its keys.
 * @param {object} compiled compileExecution()
 * @param {string} key "<target>.<property>"
 * @param {number} t
 * @return {number|number[]|undefined}
 */
export function mechanismValue(compiled, key, t, span = null) {
    const original = compiled.mechanisms.get(key);
    const rows = span && original ? original.map((row) => ({ ...row, keys: row.keys.filter((k) => k.t_ms >= span.since && k.t_ms < span.until) })).filter((row) => row.keys.length) : original;
    if (!rows || rows.length === 0) return undefined;
    let row = rows[0];
    for (const candidate of rows) if (candidate.keys[0].t_ms <= t) row = candidate;
    if (key.endsWith('.rotation_deg') && row.interpolation !== 'step') {
        const keys = row.keys;
        if (t <= keys[0].t_ms) return keys[0].value;
        for (let i = 1; i < keys.length; i++) if (t <= keys[i].t_ms) {
            const a = keys[i - 1], b = keys[i];
            let fraction = (t - a.t_ms) / (b.t_ms - a.t_ms);
            if (row.interpolation === 'smooth') fraction = smoothstep(fraction);
            const quat = (v) => new THREE.Quaternion().setFromEuler(new THREE.Euler(...v.map((angle) => angle * Math.PI / 180), 'XYZ'));
            const euler = new THREE.Euler().setFromQuaternion(quat(a.value).slerp(quat(b.value), fraction), 'XYZ');
            return [euler.x, euler.y, euler.z].map((angle) => angle * 180 / Math.PI);
        }
        return keys.at(-1).value;
    }
    return interpolateSorted(row.keys, t, row.interpolation === 'smooth' || row.interpolation === 'step' ? row.interpolation : 'linear');
}

/**
 * @param {object} compiled
 * @param {number} t
 * @return {Object<string, number|number[]>} every mechanism key at t
 */
export function mechanismsAt(compiled, t) {
    const out = {};
    for (const key of [...compiled.mechanisms.keys()].sort()) out[key] = mechanismValue(compiled, key, t);
    return out;
}

/**
 * What each wear slot carries at t ("CHnn.head" → "tool:<id>" or null).
 * @param {object} compiled
 * @param {number} t
 * @return {Object<string, string|null>}
 */
export function wearAt(compiled, t) {
    const out = {};
    for (const key of [...compiled.wear.keys()].sort()) {
        let item = null;
        for (const row of compiled.wear.get(key)) if (row.start_ms <= t) item = row.params.item || null;
        out[key] = item;
    }
    return out;
}

/**
 * The slot an item is worn on at t, or null.
 * @param {object} compiled
 * @param {string} item tool:<id>
 * @param {number} t
 * @return {{character:string, slot:string}|null}
 */
export function wornSlotOf(compiled, item, t) {
    const worn = wearAt(compiled, t);
    for (const [key, value] of Object.entries(worn)) {
        if (value !== item) continue;
        const dot = key.indexOf('.');
        return { character: key.slice(0, dot), slot: key.slice(dot + 1) };
    }
    return null;
}

/**
 * Foot locks of a person active at t.
 * @param {object} compiled
 * @param {string} characterId
 * @param {number} t
 * @return {Array<{foot:string, constraint:object}>}
 */
export function footLocksAt(compiled, characterId, t) {
    const out = [];
    for (const foot of ['foot_l', 'foot_r']) {
        const rows = compiled.feet.get(`${characterId}.${foot}`) || [];
        const active = rows.filter((row) => activeAt(t, row.start_ms, row.end_ms, compiled.duration_ms));
        if (active.length) out.push({ foot, constraint: active[active.length - 1] });
    }
    return out;
}

/**
 * The two-hand hold of a person active at t (the last one declared when two overlap).
 * @param {object} compiled
 * @param {string} characterId
 * @param {number} t
 * @return {object|null}
 */
export function twoHandAt(compiled, characterId, t) {
    const rows = (compiled.twoHands.get(characterId) || []).filter((row) => activeAt(t, row.start_ms, row.end_ms, compiled.duration_ms));
    return rows.length ? rows[rows.length - 1] : null;
}

/**
 * The thing a two-hand hold holds: the one of subject / target that is not an effector.
 * @param {object} constraint
 * @return {string|null}
 */
export function heldOf(constraint) {
    for (const ref of [constraint.subject, constraint.target]) {
        if (typeof ref === 'string' && ref !== '' && !/^CH\d+\./.test(ref)) return ref;
    }
    return null;
}

/**
 * The offsets of the two hands of a hold in the frame of the held thing, as the params give them: offset_l / offset_r
 * (vectors) or point_l / point_r (interaction points in that frame). Hands the params leave out are null.
 * @param {object} compiled
 * @param {object} constraint
 * @return {{hand_l:number[]|null, hand_r:number[]|null}}
 */
export function twoHandOffsets(compiled, constraint) {
    const params = isObject(constraint.params) ? constraint.params : {};
    const held = heldOf(constraint);
    const out = { hand_l: null, hand_r: null };
    for (const [key, side] of [['hand_l', 'l'], ['hand_r', 'r']]) {
        const vector = params[`offset_${side}`] ?? params[`${key}_offset`];
        if (isVec3(vector)) {
            out[key] = vector.slice();
            continue;
        }
        const pointId = params[`point_${side}`] ?? params[key];
        const point = typeof pointId === 'string' ? compiled.points.get(pointId) : null;
        if (point && isVec3(point.position) && (point.frame === held || !held)) out[key] = point.position.slice();
    }
    return out;
}

/**
 * How the hands of a person are turned by the two-hand holds that lay their palms on what they hold (params turn_l /
 * turn_r, Euler XYZ degrees of the hand bone in its frame): whole while the hold lasts, taken on from the start of the
 * hand action that closes the hand on it and given back by the end of that action and of the time the person has to leave
 * it. Holds that state no turn give none.
 * @param {object} compiled
 * @param {string} characterId
 * @param {number} t
 * @param {function(number):number} [leaving] how long the person takes to leave what ends at a time, in milliseconds
 * @return {Object<string, {held:string, rotation_deg:number[], weight:number}>}
 */
export function holdTurnsAt(compiled, characterId, t, leaving = () => 0) {
    const out = {};
    for (const row of compiled.twoHands.get(characterId) || []) {
        const held = heldOf(row);
        for (const [key, side] of held ? [['hand_l', 'l'], ['hand_r', 'r']] : []) {
            const turn = isObject(row.params) ? row.params[`turn_${side}`] : null;
            if (!isVec3(turn)) continue;
            const action = (compiled.hands.get(`${characterId}.${key}`) || []).find((item) => item.binding_id === row.binding_id && item.holds === held && item.start_ms <= row.start_ms && item.end_ms >= row.end_ms);
            const before = action ? row.start_ms - action.start_ms : 0;
            const after = action ? action.end_ms + leaving(action.end_ms) - row.end_ms : 0;
            const weight = t < row.start_ms ? (before > 0 ? smoothstep((t - action.start_ms) / before) : 0)
                : t > row.end_ms ? (after > 0 ? 1 - smoothstep((t - row.end_ms) / after) : 0) : 1;
            if (weight > (out[key]?.weight ?? 0)) out[key] = { held, rotation_deg: turn.slice(), weight };
        }
    }
    return out;
}

/**
 * Until when a hand stays closed as its action closed it: past the end of the action while what it holds is still in that
 * hand, to the next action of the hand, the moment the thing passes to another parent or the end of the shot.
 * @param {object} plan
 * @param {object} execution
 * @param {string} key "CHnn.hand_l|hand_r"
 * @param {object} row a hand action
 * @param {object|null} next the next action of that hand
 * @return {number} milliseconds; the end of the action when the thing is not in the hand then
 */
function heldUntil(plan, execution, key, row, next) {
    if (!row.holds) return row.end_ms;
    const resource = list(execution.resources).find((item) => item.id === row.holds);
    const part = list(plan.initial_state?.parts).find((item) => `part:${item.part_id}` === row.holds);
    const changes = list(plan.attachments).filter((change) => change.child === row.holds).sort((a, b) => a.t_ms - b.t_ms);
    const before = changes.filter((change) => change.t_ms <= row.end_ms);
    const parent = before.length ? before.at(-1).parent : (resource?.parent_at_start ?? part?.parent ?? null);
    if (parent === null || parentKey(parent) !== parentKey(`hand:${key}`)) return row.end_ms;
    return Math.max(row.end_ms, Math.min(next ? next.start_ms : Infinity, changes[before.length]?.t_ms ?? Infinity));
}

/**
 * Grip of one hand at t from its hand actions.
 * @param {object} compiled
 * @param {string} key "CHnn.hand_l|hand_r"
 * @param {number} t
 * @return {{grip:string, weight:number, from:string, holds:string|null, hand_action:string|null}}
 */
export function gripAt(compiled, key, t) {
    const rows = compiled.hands.get(key) || [];
    let current = -1;
    for (let i = 0; i < rows.length; i++) if (rows[i].start_ms <= t) current = i;
    if (current < 0) return { grip: REST_GRIP, weight: 1, from: REST_GRIP, holds: null, hand_action: null };
    const row = rows[current];
    const before = current > 0 ? rows[current - 1] : null;
    const blend = Number(row.blend_ms) > 0 ? Number(row.blend_ms) : 0;
    const end = row.until_ms ?? row.end_ms;
    const joined = before && (before.until_ms ?? before.end_ms) >= row.start_ms;
    if (activeAt(t, row.start_ms, end, compiled.duration_ms)) {
        const from = joined ? before.grip : REST_GRIP;
        const weight = blend > 0 ? smoothstep((t - row.start_ms) / blend) : 1;
        const orientation = ['1.5.0', '1.6.0', '1.7.0'].includes(compiled.execution?.schema_version) ? handOrientationAt(row, t) : null;
        // A fitted hold fades in with its grip, unless the hand action before it ends on the same hold (receive, then carry).
        const sameHold = joined && before.hold && row.hold && before.hold.resource === row.hold.resource && before.hold.name === row.hold.name;
        return { grip: row.grip, weight, from, holds: row.holds ?? null, hand_action: row.id ?? null, ...(orientation || {}), ...(row.hold ? { hold: row.hold, hold_weight: sameHold ? 1 : weight } : {}) };
    }
    const weight = blend > 0 ? smoothstep((t - end) / blend) : 1;
    // After its span a fitted hold fades out with the grip instead of snapping the drawn hand back.
    return { grip: REST_GRIP, weight, from: row.grip, holds: null, hand_action: null, ...(row.hold && weight < 1 ? { hold: row.hold, hold_weight: 1 - weight } : {}) };
}

/** World orientation of the convention hand bone; fade out after the final key without storing frame history. */
export function handOrientationAt(row, t) {
    const keys = row.rotation_keys;
    if (!Array.isArray(keys) || keys.length < 2) return null;
    const first = keys[0].t_ms, last = keys.at(-1).t_ms, blend = row.blend_ms || 0;
    if (t < first || t >= last + blend) return null;
    let a = keys[0], b = keys.at(-1);
    for (let i = 1; i < keys.length; i++) if (t <= keys[i].t_ms) { a = keys[i - 1]; b = keys[i]; break; }
    const fraction = clamp((t - a.t_ms) / Math.max(1, b.t_ms - a.t_ms), 0, 1);
    const quat = (row) => new THREE.Quaternion().setFromEuler(new THREE.Euler(...row.rotation_deg.map((v) => v * Math.PI / 180), 'XYZ'));
    const rotation = quat(a).slerp(quat(b), fraction);
    const weight = blend > 0 ? Math.min(smoothstep((t - first) / blend), 1 - smoothstep((t - last) / blend)) : 1;
    return { orientation_quaternion: rotation.toArray(), orientation_reference_quaternion: quat(keys[0]).toArray(), orientation_weight: weight };
}

/**
 * Progress of one deformation at t (linear between keys, held outside them).
 * @param {object} row a compiled deformation
 * @param {number} t
 * @return {number}
 */
export function deformationProgress(row, t) {
    const value = interpolateSorted(row.keys, t, 'linear');
    return clamp(typeof value === 'number' ? value : 0, 0, 1);
}

/**
 * The deformations of a target at t, in the form deformAll() takes.
 * @param {object} compiled
 * @param {string} target
 * @param {number} t
 * @return {Array<{kind:string, params:object, progress:number}>}
 */
function deformationsOf(compiled, target, t) {
    return (compiled.deformationsByTarget.get(target) || []).map((row) => ({ kind: row.kind, params: row.params || {}, progress: deformationProgress(row, t) }));
}

/**
 * World matrix of a FRAME in a state (null when the frame does not exist in it).
 * @param {object} state a result of stateAt
 * @param {string} frame
 * @return {THREE.Matrix4|null}
 */
export function frameWorld(state, frame) {
    if (frame === 'world') return new THREE.Matrix4();
    if (frame === 'vehicle') return new THREE.Matrix4().fromArray(state.vehicle.matrix);
    const part = /^part:(P\d+)$/.exec(frame);
    if (part) return state.parts[part[1]] ? new THREE.Matrix4().fromArray(state.parts[part[1]].world) : null;
    const object = /^object:(.+)$/.exec(frame);
    if (object) return state.objects[object[1]] ? new THREE.Matrix4().fromArray(state.objects[object[1]].world) : null;
    const tool = /^tool:(.+)$/.exec(frame);
    if (tool) return state.tools[tool[1]] ? new THREE.Matrix4().fromArray(state.tools[tool[1]].world) : null;
    const hand = /^hand:(CH\d+)\.(?:hand_)?(l|r)$/.exec(frame);
    if (hand) {
        const pose = state.characters[hand[1]];
        return pose ? new THREE.Matrix4().fromArray(pose.hand_frames[hand[2]]) : null;
    }
    return null;
}

/**
 * World matrix of the frame a child of a parent reference lives in: the carrier of a set component whose carrier joint
 * moves (state.objects[id].carrier), else frameWorld.
 * @param {object} state
 * @param {string} parent
 * @return {THREE.Matrix4|null}
 */
export function parentWorld(state, parent) {
    const object = /^object:(.+)$/.exec(String(parent || ''));
    if (object && state.objects[object[1]] && state.objects[object[1]].carrier) return new THREE.Matrix4().fromArray(state.objects[object[1]].carrier);
    return frameWorld(state, parent);
}

/**
 * World position of a point given in the frame of a target, bent with the target when the target is deformed.
 * @param {object} compiled
 * @param {object} state
 * @param {string} frame
 * @param {number[]} local
 * @return {number[]|null}
 */
export function localToWorld(compiled, state, frame, local) {
    const world = frameWorld(state, frame);
    if (!world || !isVec3(local)) return null;
    const bent = deformationsOf(compiled, frame, state.t_ms);
    const point = bent.length ? deformAll(bent, local).point : local;
    return new THREE.Vector3(point[0], point[1], point[2]).applyMatrix4(world).toArray();
}

/**
 * World point of a REF or an EFFECTOR in a state (see the module doc).
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @param {'centre'|'bottom'} where of a part
 * @return {number[]|null}
 */
export function refPoint(compiled, state, ref, where = 'centre') {
    const value = String(ref || '');
    const effector = /^(CH\d+)\.(hand_l|hand_r|foot_l|foot_r|head)$/.exec(value);
    if (effector) {
        const pose = state.characters[effector[1]];
        return pose ? pose.effectors[effector[2]].slice() : null;
    }
    if (value.startsWith('point:')) {
        const point = compiled.points.get(value);
        return point ? localToWorld(compiled, state, point.frame, pointLocalAt(compiled, value, state.t_ms)) : null;
    }
    const part = /^part:(P\d+)$/.exec(value);
    if (part) {
        const geometry = compiled.parts.get(part[1]);
        return geometry ? localToWorld(compiled, state, value, where === 'bottom' ? geometry.bottom : geometry.centre) : null;
    }
    const object = /^object:(.+)$/.exec(value);
    if (object) {
        const entry = state.objects[object[1]];
        if (!entry) return null;
        const size = objectSize(compiled, object[1]);
        return new THREE.Vector3(0, size[1], 0).applyMatrix4(new THREE.Matrix4().fromArray(entry.carrier || entry.world)).toArray();
    }
    if (value.startsWith('tool:')) return localToWorld(compiled, state, value, [0, 0, 0]);
    const character = /^character:(CH\d+)$/.exec(value);
    if (character) {
        const pose = state.characters[character[1]];
        return pose ? pose.bones.chest.slice(12, 15) : null;
    }
    if (value === 'vehicle') {
        const box = where === 'bottom' ? shownVehicleBox(compiled, state) : null;
        const centre = box ? [(box.min[0] + box.max[0]) / 2, box.min[1], (box.min[2] + box.max[2]) / 2] : vehicleCentre(compiled);
        return new THREE.Vector3(...centre).applyMatrix4(new THREE.Matrix4().fromArray(state.vehicle.matrix)).toArray();
    }
    return null;
}

/**
 * @param {object} compiled
 * @param {string} id
 * @return {number[]}
 */
function objectSize(compiled, id) {
    const components = (compiled.plan && compiled.plan.environment && compiled.plan.environment.instance && compiled.plan.environment.instance.components) || [];
    const component = components.find((item) => item && item.id === id);
    return component && isVec3(component.size) ? component.size : [0.5, 0.5, 0.5];
}

/**
 * Centre of the rest box of the vehicle (vehicle frame).
 * @param {object} compiled
 * @return {number[]}
 */
function vehicleCentre(compiled) {
    if (compiled.vehicleCentre) return compiled.vehicleCentre;
    const anchorMm = compiled.model && compiled.model.coordinate && typeof compiled.model.coordinate.x_anchor_mm === 'number' ? compiled.model.coordinate.x_anchor_mm : 0;
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const part of (compiled.model && compiled.model.parts) || []) {
        if (!isObject(part) || part.present === false || !part.generator || !part.extent_mm) continue;
        const box = extentToThreeBox(part.extent_mm, anchorMm);
        for (let k = 0; k < 3; k++) { min[k] = Math.min(min[k], box.min[k]); max[k] = Math.max(max[k], box.max[k]); }
    }
    compiled.vehicleCentre = Number.isFinite(min[0]) ? [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2] : [0, 0.5, 0];
    return compiled.vehicleCentre;
}

/**
 * The box of the parts of the vehicle a state shows (rest extents in the vehicle frame of every visible part whose parent
 * chain ends at the vehicle), the rest box of the whole model when none is shown.
 * @param {object} compiled
 * @param {object} state
 * @return {{min:number[], max:number[]}}
 */
function shownVehicleBox(compiled, state) {
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const [id, part] of compiled.parts) {
        if (!part.vehicle_box || !state.parts[id] || !state.parts[id].visible || !onVehicle(compiled, state, `part:${id}`)) continue;
        for (let k = 0; k < 3; k++) { min[k] = Math.min(min[k], part.vehicle_box.min[k]); max[k] = Math.max(max[k], part.vehicle_box.max[k]); }
    }
    if (Number.isFinite(min[0])) return { min, max };
    const centre = vehicleCentre(compiled);
    return { min: centre.slice(), max: centre.slice() };
}

/**
 * The box a REF occupies in the frame of its own world matrix: a set component (its footprint up to its height, in
 * the frame of what is placed on it), a part (its extent), a prop (its catalogue parts), the vehicle (its shown parts).
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @return {{frame:THREE.Matrix4, min:number[], max:number[]}|null}
 */
function refBox(compiled, state, ref) {
    const object = /^object:(.+)$/.exec(ref);
    if (object) {
        const frame = state.objects[object[1]] ? parentWorld(state, ref) : null;
        const size = objectSize(compiled, object[1]);
        return frame ? { frame, min: [-size[0] / 2, 0, -size[2] / 2], max: [size[0] / 2, size[1], size[2] / 2] } : null;
    }
    const part = /^part:(P\d+)$/.exec(ref);
    if (part) {
        const geometry = compiled.parts.get(part[1]);
        return geometry && geometry.box && state.parts[part[1]] ? { frame: new THREE.Matrix4().fromArray(state.parts[part[1]].world), ...geometry.box } : null;
    }
    const tool = /^tool:(.+)$/.exec(ref);
    if (tool) {
        const resource = compiled.resources.get(ref);
        return resource && resource.box && state.tools[tool[1]] ? { frame: new THREE.Matrix4().fromArray(state.tools[tool[1]].world), ...resource.box } : null;
    }
    if (ref === 'vehicle') return { frame: new THREE.Matrix4().fromArray(state.vehicle.matrix), ...shownVehicleBox(compiled, state) };
    return null;
}

/**
 * The point of the surface (or the inside) of what a REF occupies nearest to a world point: what a contact or a support
 * against that REF is measured to (null when the REF has no box in the state).
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref object:XXnn | part:Pnn | tool:<id> | vehicle
 * @param {number[]} point world
 * @return {number[]|null}
 */
export function closestPoint(compiled, state, ref, point) {
    const box = refBox(compiled, state, String(ref || ''));
    if (!box || !isVec3(point)) return null;
    const local = new THREE.Vector3(point[0], point[1], point[2]).applyMatrix4(box.frame.clone().invert());
    local.set(clamp(local.x, box.min[0], box.max[0]), clamp(local.y, box.min[1], box.max[1]), clamp(local.z, box.min[2], box.max[2]));
    return local.applyMatrix4(box.frame).toArray();
}

/**
 * World tip of what draws a mark: an effector, or a prop (see the module doc).
 * @param {object} compiled
 * @param {object} state
 * @param {string} drawnBy
 * @return {number[]|null}
 */
export function tipPoint(compiled, state, drawnBy) {
    const value = String(drawnBy || '');
    if (/^CH\d+\./.test(value)) return refPoint(compiled, state, value);
    if (!value.startsWith('tool:')) return null;
    const resource = compiled.resources.get(value);
    const prop = resource ? resource.prop : null;
    if (prop && isObject(prop.points)) {
        const tip = Object.entries(prop.points).find(([, point]) => isObject(point) && point.kind === 'tool_tip' && isVec3(point.position));
        if (tip) return localToWorld(compiled, state, value, catalogPointAt(compiled, value, tip[0], state.t_ms) || tip[1].position.map((v) => v * resource.scale));
    }
    for (const [id, point] of compiled.points) {
        if (point.frame === value && point.kind === 'tool_tip') return localToWorld(compiled, state, value, pointLocalAt(compiled, id, state.t_ms));
    }
    return localToWorld(compiled, state, value, [0, 0, 0]);
}

/**
 * Binding and stage of each binding active at t.
 * @param {object} compiled
 * @param {number} t
 * @return {Array<{binding_id:string, stage:string|null, progress:number, stage_progress:number|null}>}
 */
export function bindingsAt(compiled, t) {
    const out = [];
    for (const binding of compiled.bindings) {
        if (!activeAt(t, binding.start_ms, binding.end_ms, compiled.duration_ms)) continue;
        const progress = binding.end_ms > binding.start_ms ? clamp((t - binding.start_ms) / (binding.end_ms - binding.start_ms), 0, 1) : 1;
        let stage = null;
        let stageProgress = null;
        for (const segment of binding.segments) {
            if (!activeAt(t, segment.start_ms, segment.end_ms, Math.min(binding.end_ms, compiled.duration_ms))) continue;
            stage = segment.stage;
            stageProgress = segment.end_ms > segment.start_ms ? clamp((t - segment.start_ms) / (segment.end_ms - segment.start_ms), 0, 1) : 1;
        }
        out.push({ binding_id: binding.binding_id, stage, progress, stage_progress: stageProgress });
    }
    return out;
}

/**
 * Execution part of the state at t (SPEC §9 steps 2 and 5), from the state the evaluator solved.
 * @param {object} compiled compileExecution()
 * @param {number} t
 * @param {object} baseState the state of stateAt at t (characters, parts, tools, objects solved)
 * @param {{feet?:Object<string, number[]>, constraints?:Object<string, object>}} solved what the evaluator measured while it solved: the locked foot points by "CHnn.foot_x", the two-hand drifts by constraint id
 * @return {object}
 */
export function executionStateAt(compiled, t, baseState, solved = {}) {
    const state = { ...baseState, t_ms: t };
    const deformations = {};
    for (const row of compiled.deformations) if (typeof row.id === 'string') deformations[row.id] = deformationProgress(row, t);
    const surfaces = {};
    for (const row of compiled.surfaces) {
        if (typeof row.id !== 'string') continue;
        const progress = revealProgress(row, t);
        const share = revealShare(row, row.lengths, t, row.whole_ms === true);
        let head = null;
        let cut = null;
        if (row.reveal === 'along_path' && t >= row.start_ms && t <= row.end_ms) {
            const local = surfaceHead(row, row.lengths, share);
            head = local ? localToWorld(compiled, state, row.target, local) : null;
            cut = local && row.cut_normal ? localToWorld(compiled, state, row.target, local.map((value, i) => value - row.cut_normal[i] * row.depth_m)) : head;
        }
        surfaces[row.id] = { progress, share, head, cut };
    }
    const hands = {};
    for (const key of [...compiled.hands.keys()].sort()) hands[key] = gripAt(compiled, key, t);
    const feet = {};
    for (const key of [...compiled.feet.keys()].sort()) {
        const [character] = key.split('.');
        const lock = footLocksAt(compiled, character, t).find((entry) => `${character}.${entry.foot}` === key);
        feet[key] = { locked: lock ? ((solved.feet && solved.feet[key]) || refPoint(compiled, state, key)) : null };
    }
    const constraints = {};
    for (const row of compiled.constraints) {
        if (typeof row.id !== 'string') continue;
        constraints[row.id] = constraintMeasure(compiled, state, row, t, feet, solved.constraints || {});
    }
    return {
        format: EXECUTION_RUNTIME_VERSION,
        t_ms: t,
        bindings: bindingsAt(compiled, t),
        deformations,
        surfaces,
        hands,
        ...(['1.3.0', '1.4.0', '1.5.0', '1.6.0', '1.7.0'].includes(compiled.execution.schema_version) ? { hand_profile: compiled.execution.schema_version === '1.3.0' ? NEUTRAL_GRIP_PROFILE_ID : NEUTRAL_SURFACE_GRIP_PROFILE_ID } : {}),
        mechanisms: mechanismsAt(compiled, t),
        wear: wearAt(compiled, t),
        feet,
        constraints,
    };
}

/**
 * What a constraint measures in a state: whether it is active, its two points and the gap between them (foot locks:
 * the slip from the locked point; two-hand holds: the drift of the hands the solver placed).
 * @param {object} compiled
 * @param {object} state
 * @param {object} row
 * @param {number} t
 * @param {Object<string, {locked:number[]|null}>} feet
 * @param {Object<string, object>} solved
 * @return {{active:boolean, kind:string, subject:number[]|null, target:number[]|null, gap_m:number|null}}
 */
function constraintMeasure(compiled, state, row, t, feet, solved) {
    const active = activeAt(t, row.start_ms, row.end_ms, compiled.duration_ms);
    const out = { active, kind: row.kind, subject: null, target: null, gap_m: null };
    if (!active) return out;
    if (row.kind === 'support' && row.params?.posture === 'sit_chair') {
        if ((row.params.transition && t < row.params.transition[1]) || (row.params.transition_out && t >= row.params.transition_out[0])) return { ...out, active: false };
        const actor = String(row.subject).replace('character:', '');
        const person = state.characters[actor];
        if (person) {
            out.subject = person.bones.pelvis.slice(12, 15);
            out.target = [row.params.position[0], row.params.position[1] + row.params.seat_height_m + 0.035 * person.height_m, row.params.position[2]];
            out.gap_m = distance(out.subject, out.target);
        }
        return out;
    }
    if (row.kind === 'foot_lock') {
        out.subject = refPoint(compiled, state, row.subject);
        out.target = feet[row.subject] ? feet[row.subject].locked : null;
    } else if (row.kind === 'two_hand_hold') {
        const report = solved[row.id];
        if (report) {
            out.gap_m = report.max_drift_m;
            out.hands = report.hands;
        }
        const palms = palmGaps(compiled, state, row);
        if (palms) out.palms = palms;
        return out;
    } else if (row.kind === 'wear') {
        const item = isObject(row.params) ? row.params.item : null;
        const tool = item ? state.tools[String(item).slice(5)] : null;
        const actor = actorOf(row, compiled.bindingById);
        out.subject = tool ? tool.world.slice(12, 15) : null;
        out.target = tool && tool.worn === `${actor}.${row.params.slot}` ? out.subject : null;
    } else if (isObject(row.params) && row.params.point === 'palm' && /^CH\d+\.hand_[lr]$/.test(String(row.subject || ''))) {
        const [, id, hand] = /^(CH\d+)\.(hand_[lr])$/.exec(String(row.subject));
        const person = state.characters[id];
        const palm = person && person.palms && person.palms[hand] ? person.palms[hand].actual : null;
        out.subject = Array.isArray(palm) ? palm.slice() : refPoint(compiled, state, row.subject);
        out.target = restPoint(compiled, row, state.t_ms, (frame, local) => localToWorld(compiled, state, frame, local));
    } else {
        const params = isObject(row.params) ? row.params : {};
        const tipped = (params.point === 'tool_tip' || row.tolerance === 'tool_tip') && String(row.subject || '').startsWith('tool:');
        const pair = row.target ? nearestPair(compiled, state, row.subject, row.target, tipped) : null;
        if (pair) {
            out.subject = pair.subject;
            out.target = pair.target;
        } else {
            out.subject = tipped ? tipPoint(compiled, state, row.subject) : refPoint(compiled, state, row.subject, row.kind === 'support' ? 'bottom' : 'centre');
            out.target = row.target ? refPoint(compiled, state, row.target) : null;
        }
    }
    if (out.subject && out.target) out.gap_m = distance(out.subject, out.target);
    return out;
}

/**
 * How far the skin over the middle of each palm of a two-hand hold is from the point of the surface it is laid on (params palm_l /
 * palm_r, in the frame of what is held), measured on the solved hand bone; null when the hold states no such point.
 * @param {object} compiled
 * @param {object} state
 * @param {object} row
 * @return {{hand_l?:number|null, hand_r?:number|null}|null}
 */
function palmGaps(compiled, state, row) {
    const params = isObject(row.params) ? row.params : {};
    const held = heldOf(row);
    const person = state.characters[actorOf(row, compiled.bindingById)];
    const out = {};
    for (const side of ['l', 'r']) {
        const point = params[`palm_${side}`];
        if (!isVec3(point)) continue;
        const at = held ? localToWorld(compiled, state, held, point) : null;
        const bone = person && person.bones ? person.bones[`hand_${side}`] : null;
        out[`hand_${side}`] = at && bone ? distance(at, new THREE.Vector3().setFromMatrixPosition(new THREE.Matrix4().fromArray(bone).multiply(skinMatrix(side, { height: person.height_m }))).toArray()) : null;
    }
    return Object.keys(out).length ? out : null;
}

/** @var {number} the alternating projections that find the nearest points of two boxes */
const PAIR_STEPS = 16;

/**
 * The nearest points of the subject and the target of a constraint: each is a point (an effector, point:<id>, a person,
 * the tip of a tool the constraint names) or the box a solid occupies (set component, part, prop, shown vehicle);
 * between two boxes the nearest pair comes from alternating projections from the centre of the subject (deterministic,
 * the same pair at every call). Null when either side cannot be placed in the state.
 * @param {object} compiled
 * @param {object} state
 * @param {string} subject
 * @param {string} target
 * @param {boolean} tipped the subject is measured at its tool tip
 * @return {{subject:number[], target:number[]}|null}
 */
function nearestPair(compiled, state, subject, target, tipped) {
    const solid = (ref) => /^(object:|part:|tool:|vehicle$)/.test(String(ref || ''));
    const a = tipped ? tipPoint(compiled, state, subject) : (solid(subject) ? null : refPoint(compiled, state, subject));
    const b = solid(target) ? null : refPoint(compiled, state, target);
    const aSolid = !tipped && solid(subject);
    const bSolid = solid(target);
    if ((!aSolid && !a) || (!bSolid && !b)) return null;
    if (!aSolid && !bSolid) return { subject: a, target: b };
    if (!aSolid) {
        const q = closestPoint(compiled, state, target, a);
        return q ? { subject: a, target: q } : null;
    }
    if (!bSolid) {
        const p = closestPoint(compiled, state, subject, b);
        return p ? { subject: p, target: b } : null;
    }
    const start = refPoint(compiled, state, subject);
    if (!start) return null;
    let p = closestPoint(compiled, state, subject, start);
    let q = p ? closestPoint(compiled, state, target, p) : null;
    if (!p || !q) return null;
    for (let i = 0; i < PAIR_STEPS; i++) {
        p = closestPoint(compiled, state, subject, q);
        q = closestPoint(compiled, state, target, p);
    }
    return { subject: p, target: q };
}

/**
 * A problem of CONTRACT §4 (executionProblem of execution-contract.js).
 * @param {object} fields
 * @return {object}
 */
export function runtimeProblem(fields) {
    return executionProblem(fields);
}

/**
 * @param {number} value
 * @param {number} digits
 * @return {string}
 */
function fixed(value, digits = 4) {
    return Number(value).toFixed(digits);
}

/**
 * @param {object} compiled
 * @param {number} t
 * @return {number|null} the exported frame at t, null when t is no frame time
 */
function frameAt(compiled, t) {
    const n = Math.round((t * compiled.fps) / 1000);
    return Math.abs((n * 1000) / compiled.fps - t) < 1e-6 && n >= 0 && t <= compiled.last_frame_ms + 1e-6 ? n : null;
}

/**
 * The fields of a problem of an item of a binding.
 * @param {object} compiled
 * @param {object} row
 * @param {number} t
 * @return {object}
 */
function itemFields(compiled, row, t) {
    const binding = compiled.bindingById.get(row.binding_id) || null;
    return {
        shot_id: compiled.shot_id,
        step_id: binding ? binding.step_id ?? null : null,
        actor: binding ? binding.actor ?? null : null,
        event_ids: Array.isArray(row.event_ids) ? row.event_ids : (binding && Array.isArray(binding.event_ids) ? binding.event_ids : []),
        binding_id: row.binding_id ?? null,
        t_ms: t,
        frame: frameAt(compiled, t),
        path: row.at,
    };
}

/**
 * The problems of the execution part of a state at t (SPEC §9 step 7, CONTRACT §7): contacts, supports, handovers and
 * keep-clear distances of the constraints by their tolerance key, foot slip from the locked point, the drift of a
 * two-hand hold, joint limits, the tip of what draws a mark against its head (for a mark cut to a depth, against the
 * bottom of the cut: depth_m below the head along cutNormal()), and every expected result whose window
 * holds t inside the step of its binding (the frames resultFrames counts) against what the state shows. A contact an
 * action needs to be performed — a constraint of kind contact over its span, a two-hand hold while it holds, the tip of
 * what draws a mark while the mark is drawn (never while the person approaches nor after the tool is lifted: those
 * spans hold no such contact) — that is out of its pinned tolerance is `execution.contact_lost` with contact_required
 * true, its constraint (constraint_id: the constraint, or the mark the tip draws) and its tolerance; a policy with the
 * block class action_contact never relaxes it. A foot that slips off its lock is not such a contact.
 * @param {object} compiled compileExecution() (with the prop catalogue, for tool tips)
 * @param {object} state a result of stateAt with its `execution`
 * @param {number} t
 * @param {object|null} tolerances the tolerances document (the one of the compiled execution when null)
 * @return {Array<object>}
 */
export function executionProblemsAt(compiled, state, t, tolerances = null) {
    const library = tolerances || compiled.tolerances;
    const execution = state.execution;
    if (!execution) return [];
    const out = [];
    for (const row of compiled.constraints) {
        const measure = execution.constraints ? execution.constraints[row.id] : null;
        if (!measure || !measure.active) continue;
        const fields = itemFields(compiled, row, t);
        const entry = toleranceOf(library, row.tolerance || '');
        if (row.kind === 'foot_lock') {
            const slipMax = entry.max_slip_m ?? toleranceOf(library, 'foot_support').max_slip_m;
            if (measure.gap_m === null || measure.gap_m > slipMax) {
                out.push(runtimeProblem({ ...fields, code: 'execution.contact_lost', expected: { max_slip_m: slipMax, locked: measure.target }, actual: { slip_m: measure.gap_m, position: measure.subject }, message: `chân ${row.subject} trượt ${measure.gap_m === null ? 'không đo được' : `${fixed(measure.gap_m)} m`} khỏi điểm khoá (cho phép ${slipMax} m, ${row.tolerance})` }));
            }
            continue;
        }
        if (row.kind === 'two_hand_hold') {
            const driftMax = entry.max_drift_m ?? toleranceOf(library, 'two_hand_hold').max_drift_m;
            if (measure.gap_m === null || measure.gap_m > driftMax) {
                out.push(runtimeProblem({ ...fields, code: 'execution.contact_lost', contact_required: true, constraint_id: row.id, tolerance: row.tolerance || 'two_hand_hold', expected: { max_drift_m: driftMax }, actual: { drift_m: measure.gap_m, hands: measure.hands || null }, message: `hai tay giữ ${heldOf(row) || '?'} lệch ${measure.gap_m === null ? 'không đo được' : `${fixed(measure.gap_m)} m`} khỏi điểm cầm (cho phép ${driftMax} m) — ràng buộc ${row.id}, tiếp xúc cần cho thao tác` }));
            }
            const palmMax = toleranceOf(library, 'hand_grip').max_gap_m;
            for (const [hand, gap] of Object.entries(measure.palms || {})) {
                if (gap !== null && gap <= palmMax) continue;
                out.push(runtimeProblem({ ...fields, code: 'execution.contact_lost', contact_required: true, constraint_id: row.id, tolerance: 'hand_grip', expected: { max_gap_m: palmMax }, actual: { gap_m: gap, hand }, message: `lòng bàn tay ${hand} ${gap === null ? 'không đo được khoảng cách tới' : `cách ${fixed(gap)} m`} điểm cầm trên bề mặt ${heldOf(row) || '?'} (cho phép ${palmMax} m) — ràng buộc ${row.id}, tiếp xúc cần cho thao tác` }));
            }
            continue;
        }
        if (row.kind === 'joint_limit') {
            out.push(...jointLimitProblems(compiled, state, row, fields));
            continue;
        }
        if (row.kind === 'keep_clear') {
            const min = isObject(row.params) && typeof row.params.min_distance_m === 'number' ? row.params.min_distance_m : (entry.max_gap_m ?? 0);
            if (measure.gap_m !== null && measure.gap_m < min) {
                out.push(runtimeProblem({ ...fields, code: 'execution.clearance_lost', expected: { min_distance_m: min }, actual: { distance_m: measure.gap_m }, message: `${row.subject} cách ${row.target} ${fixed(measure.gap_m)} m, cần giữ tối thiểu ${min} m` }));
            }
            continue;
        }
        const gapMax = entry.max_gap_m;
        if (typeof gapMax !== 'number') continue;
        if (measure.gap_m === null || measure.gap_m > gapMax) {
            const needed = ACTION_CONTACT_KINDS.includes(row.kind);
            const required = needed ? { contact_required: true, constraint_id: row.id, tolerance: row.tolerance || null } : {};
            out.push(runtimeProblem({ ...fields, ...required, code: 'execution.contact_lost', expected: { max_gap_m: gapMax, target: measure.target }, actual: { gap_m: measure.gap_m, subject: measure.subject }, message: `${row.kind} ${row.subject} → ${row.target ?? '—'} hở ${measure.gap_m === null ? 'không đo được (thiếu điểm)' : `${fixed(measure.gap_m)} m`} (cho phép ${gapMax} m, ${row.tolerance})${needed ? ` — ràng buộc ${row.id}, tiếp xúc cần cho thao tác` : ''}` }));
        }
    }
    const tipMax = toleranceOf(library, 'tool_tip').max_gap_m;
    for (const row of compiled.surfaces) {
        if (!row.drawn_by || row.reveal !== 'along_path' || t < row.start_ms || t > row.end_ms) continue;
        const mark = execution.surfaces && execution.surfaces[row.id] ? execution.surfaces[row.id] : null;
        const head = mark ? mark.head : null;
        const cut = mark ? (mark.cut ?? head) : null;
        const tip = tipPoint(compiled, state, row.drawn_by);
        const gap = cut && tip ? distance(cut, tip) : null;
        if (gap === null || gap > tipMax) {
            const where = row.cut_normal ? `đáy nét ${row.id} (sâu ${row.depth_m} m dưới đầu nét)` : `đầu nét ${row.id}`;
            out.push(runtimeProblem({ ...itemFields(compiled, row, t), code: 'execution.contact_lost', contact_required: true, constraint_id: row.id, tolerance: 'tool_tip', expected: { max_gap_m: tipMax, head, cut }, actual: { gap_m: gap, tip }, message: `đầu ${row.drawn_by} cách ${where} ${gap === null ? 'không đo được' : `${fixed(gap)} m`} (cho phép ${tipMax} m, tool_tip) — tiếp xúc cần cho thao tác` }));
        }
    }
    for (const row of compiled.results) {
        const until = row.visible_until_ms === null || row.visible_until_ms === undefined ? Infinity : row.visible_until_ms;
        if (t < row.visible_from_ms || t > until) continue;
        const owner = compiled.bindingById.get(row.binding_id) || null;
        if (owner && !activeAt(t, owner.start_ms, owner.end_ms, compiled.duration_ms)) continue;
        const seen = resultShown(compiled, state, row, library);
        if (!seen.ok) {
            out.push(runtimeProblem({ ...itemFields(compiled, row, t), code: 'execution.result_not_visible', expected: row.value ?? null, actual: seen.actual, message: `kết quả ${row.id} (${row.kind} ${row.subject}) chưa thấy lúc ${fixed(t, 1)} ms: cần ${JSON.stringify(row.value)}, đang là ${JSON.stringify(seen.actual)}` }));
        }
    }
    return out;
}

/**
 * Joint limit of a constraint: params.joint on its subject, between params.min and params.max.
 * @param {object} compiled
 * @param {object} state
 * @param {object} row
 * @param {object} fields
 * @return {Array<object>}
 */
function jointLimitProblems(compiled, state, row, fields) {
    const params = isObject(row.params) ? row.params : {};
    const value = jointOf(state, row.subject, params.joint);
    if (value === null) return [runtimeProblem({ ...fields, code: 'execution.joint_limit', expected: { joint: params.joint ?? null }, actual: null, message: `không đọc được khớp ${params.joint ?? '?'} của ${row.subject}` })];
    const min = typeof params.min === 'number' ? params.min : -Infinity;
    const max = typeof params.max === 'number' ? params.max : Infinity;
    if (value >= min && value <= max) return [];
    return [runtimeProblem({ ...fields, code: 'execution.joint_limit', expected: { min: params.min ?? null, max: params.max ?? null }, actual: value, message: `khớp ${params.joint} của ${row.subject} ở ${fixed(value)} ngoài [${params.min ?? '−∞'}, ${params.max ?? '∞'}]` })];
}

/**
 * Value of a joint of a REF in a state: a mechanism joint of a prop or a component, or a joint of a part.
 * @param {object} state
 * @param {string} subject
 * @param {string|undefined} joint
 * @return {number|null}
 */
function jointOf(state, subject, joint) {
    const mechanisms = (state.execution && state.execution.mechanisms) || {};
    const keys = Object.keys(mechanisms).filter((key) => key.startsWith(`${subject}.joint:`));
    const named = joint ? `${subject}.joint:${joint}` : (keys.length === 1 ? keys[0] : null);
    if (named && typeof mechanisms[named] === 'number') return mechanisms[named];
    const part = /^part:(P\d+)$/.exec(String(subject || ''));
    if (part) {
        const ids = Object.keys(state.joints).filter((key) => key.startsWith(`${part[1]}.`));
        const id = joint ? `${part[1]}.${joint}` : (ids.length === 1 ? ids[0] : null);
        if (id && state.joints[id]) return state.joints[id].value;
    }
    return null;
}

/**
 * The pose class of a character state (as final_state names it).
 * @param {object} pose
 * @return {string}
 */
function poseClass(pose) {
    if (pose.seated >= 1) return 'sit_vehicle';
    if (pose.seated > 0) return 'mount';
    return pose.pose === 'crouch' ? 'crouch' : 'upright';
}

/**
 * Whether the vehicle stands where a result of kind part_at / part_attached says: at a world position (within the
 * continuity position tolerance), over the footprint of a set component (its origin inside the component's size in the
 * frame of what is placed on it, the tolerance added), or in the world.
 * @param {object} compiled
 * @param {object} state
 * @param {*} value
 * @param {{position_m:number}} continuity
 * @return {{ok:boolean, actual:*}}
 */
function vehicleAt(compiled, state, value, continuity) {
    const position = state.vehicle.position;
    if (isVec3(value)) return { ok: distance(position, value) <= continuity.position_m, actual: position.slice() };
    if (value === 'world') return { ok: true, actual: 'world' };
    const object = /^object:(.+)$/.exec(String(value || ''));
    const frame = object && state.objects[object[1]] ? parentWorld(state, value) : null;
    if (!frame) return { ok: false, actual: position.slice() };
    const size = objectSize(compiled, object[1]);
    const local = new THREE.Vector3(position[0], position[1], position[2]).applyMatrix4(frame.invert()).toArray();
    const ok = Math.abs(local[0]) <= size[0] / 2 + continuity.position_m && Math.abs(local[2]) <= size[2] / 2 + continuity.position_m;
    return { ok, actual: local };
}

/**
 * Whether a reference belongs to the vehicle in a state: the vehicle, a part whose parent chain ends at the vehicle,
 * or an interaction point in the frame of one of them.
 * @param {object} compiled
 * @param {object} state
 * @param {string} ref
 * @return {boolean}
 */
function onVehicle(compiled, state, ref) {
    let current = String(ref || '');
    if (current.startsWith('point:')) {
        const point = compiled.points.get(current);
        current = point ? String(point.frame || '') : '';
    }
    const seen = new Set();
    while (current.startsWith('part:') && !seen.has(current)) {
        seen.add(current);
        const entry = state.parts[current.slice(5)];
        current = entry ? String(entry.parent || '') : '';
    }
    return current === 'vehicle';
}

/**
 * Whether a named state a binding leaves its subject in (object_state with a string value, such as "fastened") holds
 * at the time of a state: the binding has played its operate stage to its end (its start without one) and every
 * mechanism of the binding has passed its last key (the joint stands where the binding leaves it).
 * @param {object} compiled
 * @param {object} state
 * @param {object} row the expected result
 * @return {{ok:boolean, actual:*}}
 */
function namedStateShown(compiled, state, row) {
    const binding = compiled.bindingById.get(row.binding_id) || null;
    if (!binding) return { ok: false, actual: null };
    const t = state.t_ms;
    const operate = binding.segments.find((segment) => segment.stage === 'operate');
    const played = operate ? operate.end_ms : binding.start_ms;
    const open = [];
    for (const rows of compiled.mechanisms.values()) {
        for (const mechanism of rows) if (mechanism.binding_id === binding.binding_id && t < mechanism.keys[mechanism.keys.length - 1].t_ms) open.push(mechanism.id ?? mechanism.key);
    }
    return { ok: t >= played && open.length === 0, actual: { played_to_ms: played, moving: open.sort() } };
}

/**
 * Whether a state shows an expected result (the state part of `check`).
 * @param {object} compiled
 * @param {object} state
 * @param {object} row
 * @param {object|null} library tolerances
 * @return {{ok:boolean, actual:*}}
 */
export function resultShown(compiled, state, row, library) {
    const continuity = toleranceOf(library, 'continuity');
    const value = row.value;
    const subject = String(row.subject || '');
    const part = /^part:(P\d+)$/.exec(subject);
    const execution = state.execution || {};
    switch (row.kind) {
        case 'part_attached':
        case 'part_at': {
            if (subject === 'vehicle') return vehicleAt(compiled, state, value, continuity);
            const tool = /^tool:(.+)$/.exec(subject);
            const entry = part ? state.parts[part[1]] : (tool ? state.tools[tool[1]] : null);
            if (!entry) return { ok: false, actual: null };
            if (typeof value === 'string') return { ok: entry.parent === parentKey(value), actual: entry.parent };
            if (isVec3(value)) {
                const parent = parentWorld(state, entry.parent === 'vehicle' ? 'vehicle' : entry.parent);
                if (!parent) return { ok: false, actual: entry.parent };
                const local = new THREE.Vector3().fromArray(entry.world.slice(12, 15)).applyMatrix4(parent.clone().invert()).toArray();
                return { ok: distance(local, value) <= continuity.position_m, actual: local };
            }
            return { ok: false, actual: entry.parent };
        }
        case 'deformation_reached': {
            const rows = compiled.deformations.filter((d) => d.target === subject);
            const progress = rows.length ? Math.max(...rows.map((d) => execution.deformations[d.id] ?? 0)) : null;
            return { ok: progress !== null && typeof value === 'number' && progress >= value - continuity.progress, actual: progress };
        }
        case 'surface_visible': {
            if (typeof value === 'string') {
                const entry = execution.surfaces ? execution.surfaces[value] : null;
                return { ok: Boolean(entry) && entry.progress >= 1 - continuity.progress, actual: entry ? entry.progress : null };
            }
            const rows = compiled.surfaces.filter((s) => s.target === subject);
            const progress = rows.length ? Math.max(...rows.map((s) => (execution.surfaces[s.id] || {}).progress ?? 0)) : null;
            return { ok: progress !== null && typeof value === 'number' && progress >= value - continuity.progress, actual: progress };
        }
        case 'engine_state': {
            const want = value === true || value === 'on' ? 'on' : 'off';
            return { ok: state.operating.engine === want, actual: state.operating.engine };
        }
        case 'light_state': {
            const lit = part && state.parts[part[1]] ? state.parts[part[1]].lit === true : null;
            return { ok: lit === (value === true || value === 'on'), actual: lit };
        }
        case 'joint_value':
        case 'object_state': {
            if (row.kind === 'object_state' && isVec3(value)) {
                const position = Object.entries(execution.mechanisms || {}).find(([key]) => key === `${subject}.position`);
                return { ok: Boolean(position) && distance(position[1], value) <= continuity.position_m, actual: position ? position[1] : null };
            }
            if (row.kind === 'object_state' && typeof value === 'string') return namedStateShown(compiled, state, row);
            const own = [...compiled.mechanisms.entries()].find(([key, rows]) => key.startsWith(`${subject}.joint:`) && rows.some((mechanism) => mechanism.binding_id === row.binding_id));
            const actual = jointOf(state, subject, own ? own[0].slice(subject.length + 7) : undefined);
            const heading = (execution.mechanisms || {})[`${subject}.heading_deg`];
            const found = actual !== null ? actual : (typeof heading === 'number' ? heading : null);
            return { ok: found !== null && typeof value === 'number' && Math.abs(found - value) <= Math.max(continuity.angle_deg, continuity.position_m), actual: found };
        }
        case 'actor_pose': {
            const character = /^(?:character:)?(CH\d+)/.exec(subject);
            const pose = character ? state.characters[character[1]] : null;
            if (!pose) return { ok: false, actual: null };
            if (value === 'sit_chair') return { ok: pose.pose === 'sit_chair', actual: pose.pose };
            const shown = poseClass(pose);
            const want = value === 'ride' ? 'sit_vehicle' : (value === 'sit_vehicle' || value === 'mount' || value === 'crouch' ? value : 'upright');
            return { ok: shown === want, actual: pose.pose };
        }
        case 'held_by': {
            const hand = /^(?:hand:)?(CH\d+)\.(?:hand_)?(l|r)$/.exec(String(value || ''));
            if (!hand) return { ok: false, actual: null };
            const held = (state.holding || {})[`${hand[1]}.${hand[2]}`] || [];
            const grip = (execution.hands || {})[`${hand[1]}.hand_${hand[2]}`];
            const holds = grip ? grip.holds : null;
            const ok = held.includes(subject) || held.includes(subject.replace(/^tool:/, 'object:')) || Boolean(holds && (holds === subject || (subject === 'vehicle' && onVehicle(compiled, state, holds))));
            return { ok, actual: subject === 'vehicle' ? holds ?? null : held };
        }
        case 'worn': {
            const wear = execution.wear || {};
            if (/^CH\d+\./.test(subject)) return { ok: wear[subject] === value, actual: wear[subject] ?? null };
            const character = /^(?:character:)?(CH\d+)$/.exec(subject);
            const slots = character ? Object.entries(wear).filter(([key]) => key.startsWith(`${character[1]}.`)) : [];
            return { ok: slots.some(([, item]) => item === value), actual: Object.fromEntries(slots) };
        }
        default:
            return { ok: false, actual: null };
    }
}

/**
 * The exported frames of a result window inside its step: n with n × 1000 / fps in [visible_from_ms, until] ∩ the step.
 * A result a requirement of the source links (a plan of REQUIREMENT_VERSIONS, check state+render, visible_until_ms
 * set) keeps the window of the source: [visible_from_ms, visible_until_ms], never cut at the end of its step.
 * @param {object} compiled
 * @param {object} row an expected result
 * @return {number[]}
 */
export function resultFrames(compiled, row) {
    const binding = compiled.bindingById.get(row.binding_id) || null;
    const stepEnd = binding ? binding.end_ms : compiled.duration_ms;
    const count = Math.floor((compiled.duration_ms * compiled.fps) / 1000);
    const frames = [];
    if (sourceWindows(compiled.plan) && row.check === 'state+render' && row.visible_until_ms !== null && row.visible_until_ms !== undefined) {
        for (let n = 0; n < count; n++) {
            const t = (n * 1000) / compiled.fps;
            if (t >= row.visible_from_ms - 1e-9 && t <= row.visible_until_ms + 1e-9) frames.push(n);
        }
        return frames;
    }
    const until = row.visible_until_ms === null || row.visible_until_ms === undefined ? compiled.duration_ms : row.visible_until_ms;
    const last = Math.min(until, stepEnd);
    for (let n = 0; n < count; n++) {
        const t = (n * 1000) / compiled.fps;
        if (t >= row.visible_from_ms && (t < last || (t === last && last >= compiled.duration_ms))) frames.push(n);
    }
    return frames;
}

/** @var {number} how far apart, in metres, two faces lie before a path counts as nearer to one of them (markNormal()) */
const FACE_STEP_M = 0.005;

/**
 * The surface normal a flat mark lies against: the one a mark kept from before was kept with, else of the interaction
 * point (or the prop catalogue point) in the frame of its target whose face its path lies on: the one the path leaves
 * least (the farthest any of its points is off the plane through the point, FACE_STEP_M apart counting as one), then the
 * nearest to its start. The edge a board is held by is nearer to a line drawn on the board than the middle of its face,
 * and the line does not lie against it.
 * @param {object} execution
 * @param {object} surface
 * @param {object|null} prop the catalogue entry of the target prop
 * @return {number[]|null}
 */
export function markNormal(execution, surface, prop) {
    if (isVec3(surface.normal)) return surface.normal.slice();
    const start = Array.isArray(surface.path) && isVec3(surface.path[0]) ? surface.path[0] : [0, 0, 0];
    const candidates = list(execution.interaction_points).filter((point) => point.frame === surface.target && isVec3(point.position) && isVec3(point.normal));
    const resource = list(execution.resources).find((row) => row.id === surface.target);
    const scale = resource && resource.scale > 0 ? resource.scale : 1;
    if (prop && isObject(prop.points)) for (const point of Object.values(prop.points)) if (isObject(point) && isVec3(point.position) && isVec3(point.normal)) candidates.push({ position: point.position.map((value) => value * scale), normal: point.normal });
    const path = Array.isArray(surface.path) && surface.path.some(isVec3) ? surface.path.filter(isVec3) : [start];
    const ranked = candidates.map((point) => {
        const length = Math.hypot(point.normal[0], point.normal[1], point.normal[2]) || 1;
        const off = Math.max(...path.map((at) => Math.abs(at.reduce((sum, value, k) => sum + (value - point.position[k]) * point.normal[k], 0)) / length));
        return { point, off: Math.round(off / FACE_STEP_M), away: distance(point.position, start) };
    }).sort((a, b) => a.off - b.off || a.away - b.away);
    return ranked.length ? ranked[0].point.normal.slice() : null;
}

/**
 * @param {object} execution
 * @param {object} surface a surface event
 * @param {object|null} binding the binding that draws it
 * @param {object|null} prop the catalogue entry of its target prop
 * @return {number[]|null} for a mark cut to a depth (depth_m above zero), the unit outward normal of the surface it is cut into, in the frame of its target: the normal its binding works along (parameters.normal), else markNormal(); the tip that cuts it reaches depth_m below its head along this normal. Null for a mark with no depth, or with no known normal (its tip is then held to the head itself)
 */
function cutNormal(execution, surface, binding, prop) {
    if (!(typeof surface.depth_m === 'number' && surface.depth_m > 0)) return null;
    const given = binding && isObject(binding.parameters) && isVec3(binding.parameters.normal) ? binding.parameters.normal : markNormal(execution, surface, prop);
    if (!isVec3(given)) return null;
    const length = Math.hypot(given[0], given[1], given[2]);
    return length > 1e-9 ? given.map((value) => value / length) : null;
}

/**
 * The display plane of the target of a screen model, in the frame of that target: a `surface` point with an area of
 * the screen component (prop catalogue components) or of the prop, else an interaction point of kind surface.
 * @param {object} execution
 * @param {object} surface
 * @param {{components?:object}|null} propCatalog
 * @param {object|null} prop
 * @param {object|null} component the environment component the surface is on
 * @return {{center:number[], normal:number[], up:number[], width_m:number, height_m:number}|null}
 */
export function displayOf(execution, surface, propCatalog, prop, component) {
    const plane = (position, normal, area, size) => {
        const axes = area && Array.isArray(area.axes) ? area.axes : ['x', 'y'];
        const index = { x: 0, y: 1, z: 2 };
        const lengths = area && Array.isArray(area.size_m) ? area.size_m : (area && Array.isArray(area.frac) && size ? [area.frac[0] * size[index[axes[0]]], area.frac[1] * size[index[axes[1]]]] : [0.4, 0.3]);
        const up = axes[1] === 'y' ? [0, 1, 0] : (axes[1] === 'z' ? [0, 0, -1] : [1, 0, 0]);
        return { center: position.slice(), normal: (normal || [0, 0, 1]).slice(), up, width_m: lengths[0], height_m: lengths[1] };
    };
    if (component && propCatalog && isObject(propCatalog.components) && isObject(propCatalog.components[component.type])) {
        const def = propCatalog.components[component.type];
        const positions = componentPointPositions(def, component.size);
        for (const [name, point] of Object.entries(def.points || {})) {
            if (point.kind === 'surface' && positions[name]) return plane(positions[name].position, positions[name].normal, point.area, component.size);
        }
    }
    if (prop && isObject(prop.points)) {
        for (const point of Object.values(prop.points)) if (isObject(point) && point.kind === 'surface' && isVec3(point.position)) return plane(point.position, point.normal, point.area, prop.size_m);
    }
    const point = list(execution.interaction_points).find((item) => item.frame === surface.target && item.kind === 'surface' && isVec3(item.position));
    return point ? plane(point.position, isVec3(point.normal) ? point.normal : null, null, null) : null;
}

/**
 * Builds what a stage draws of an execution beyond the plan: the deformable meshes of every deformed target (a part
 * group, a prop), one holder per target of a surface mark with its marks — those of the execution and those the plan
 * keeps from before (carriedRows()) — (with the deformations of a deformed target,
 * which its marks bend with), the props that carry mechanisms. A screen a screen_model draws on shows that model only:
 * its own content (the turntable of the set builder) is blanked, so the screen has one display. Nothing of this exists
 * for a legacy run.
 * @param {object} execution
 * @param {{scene:THREE.Object3D, model:object, props:Map<string, object>, tools:Map<string, THREE.Object3D>, environment:object, propCatalog:object|null, plan:object, boxes:Array<{min:number[], max:number[]}>, centres:Array<number[]>}} built what the stage built
 * @return {{deformers:Map<string, object>, holders:Map<string, THREE.Group>, marks:Map<string, object>, bends:Map<string, Array<object>>, blanked:string[], props:Map<string, object>, mechanisms:Map<string, object>, dispose:function():void}}
 */
export function buildExecutionVisuals(execution, built) {
    const deformers = new Map();
    const byTarget = new Map();
    for (const row of list(execution.deformations)) {
        if (!byTarget.has(row.target)) byTarget.set(row.target, []);
        byTarget.get(row.target).push({ id: row.id, kind: row.kind, params: row.params || {} });
    }
    for (const [target, rows] of byTarget) {
        const part = /^part:(P\d+)$/.exec(target);
        if (part && built.model.parts.has(part[1])) {
            deformers.set(target, deformTarget(built.model.parts.get(part[1]), rows));
            continue;
        }
        const prop = built.props.get(target);
        if (prop) {
            deformers.set(target, deformTarget(prop.root, rows, prop.deformTarget ? (mesh) => mesh === prop.deformTarget : null));
            continue;
        }
        const tool = built.tools.get(target.slice(5));
        if (tool) deformers.set(target, deformTarget(tool, rows));
    }
    const holders = new Map();
    const marks = new Map();
    const bends = new Map();
    const blanked = [];
    const components = (built.plan && built.plan.environment && built.plan.environment.instance && built.plan.environment.instance.components) || [];
    const resources = new Map(list(execution.resources).map((row) => [row.id, row]));
    for (const surface of [...list(execution.surface_events), ...carriedRows(built.plan).surfaces]) {
        if (typeof surface.target !== 'string') continue;
        if (surface.kind === 'screen_model' && surface.target.startsWith('object:') && built.environment && typeof built.environment.blankScreen === 'function') {
            if (built.environment.blankScreen(surface.target.slice(7))) blanked.push(surface.target);
        }
        let holder = holders.get(surface.target);
        if (!holder) {
            holder = new THREE.Group();
            holder.name = `marks:${surface.target}`;
            holder.matrixAutoUpdate = false;
            holder.visible = false;
            built.scene.add(holder);
            holders.set(surface.target, holder);
        }
        const resource = resources.get(surface.target);
        const prop = resource ? propOf(built.propCatalog, resource.prop_id) : null;
        const component = surface.target.startsWith('object:') ? components.find((item) => item && `object:${item.id}` === surface.target) || null : null;
        const mark = buildSurfaceMark(surface, holder, {
            normal: markNormal(execution, surface, prop),
            display: surface.kind === 'screen_model' ? displayOf(execution, surface, built.propCatalog, prop, component) : null,
            boxes: built.boxes,
            centres: built.centres,
        });
        marks.set(surface.id, mark);
        if (surface.kind !== 'screen_model' && byTarget.has(surface.target)) bends.set(surface.id, byTarget.get(surface.target));
    }
    return {
        deformers,
        holders,
        marks,
        bends,
        blanked,
        props: built.props,
        mechanisms: built.environment && built.environment.mechanisms ? built.environment.mechanisms : new Map(),
        /**
         * @return {void}
         */
        dispose() {
            for (const mark of marks.values()) mark.dispose();
            for (const holder of holders.values()) holder.removeFromParent();
        },
    };
}

/**
 * Applies the execution part of a state to what buildExecutionVisuals built and to the mannequins: deformation
 * progress, the holder of each marked target on its target and each mark at its progress, the grip of every hand
 * (applyGrip, from its grip blended by weight), gloves on the hands a wear slot dresses (setGloves), and the joints of
 * props and set components that mechanisms move. Every value comes from the state: applying the states of any frames in
 * any order leaves the scene as the last state says.
 * @param {{execution:object, characters?:Map<string, object>}} scene
 * @param {object} state a result of stateAt with its `execution`
 * @return {void}
 */
export function applyExecutionVisuals(scene, state) {
    const visuals = scene.execution;
    const execution = state.execution;
    if (!visuals || !execution) return;
    for (const deformer of visuals.deformers.values()) deformer.apply(execution.deformations || {});
    for (const [target, holder] of visuals.holders) {
        const world = frameWorld(state, target);
        let shown = Boolean(world);
        if (target.startsWith('part:') && state.parts[target.slice(5)]) shown = shown && state.parts[target.slice(5)].visible && state.vehicle.visible;
        if (target.startsWith('tool:') && state.tools[target.slice(5)]) shown = shown && state.tools[target.slice(5)].visible !== false;
        holder.visible = shown;
        if (world) {
            holder.matrix.copy(world);
            holder.matrixWorldNeedsUpdate = true;
        }
    }
    for (const [id, mark] of visuals.marks) {
        const entry = execution.surfaces ? execution.surfaces[id] : null;
        const rows = visuals.bends ? visuals.bends.get(id) : null;
        const bend = rows ? rows.map((row) => ({ kind: row.kind, params: row.params, progress: clamp(Number((execution.deformations || {})[row.id]) || 0, 0, 1) })) : null;
        mark.setProgress(entry ? (entry.share ?? entry.progress) : 0, bend);
    }
    if (scene.characters) {
        for (const [id, mannequin] of scene.characters) {
            if (mannequin.hands) {
                for (const side of ['hand_l', 'hand_r']) {
                    const grip = (execution.hands || {})[`${id}.${side}`] || { grip: REST_GRIP, weight: 1, from: REST_GRIP };
                    applyGrip(mannequin.hands[side], grip.grip, grip.weight, grip.from || REST_GRIP, { ...(handGripProfile(execution.hand_profile) || {}), ...(holdProfile(grip.hold, side) || {}) });
                }
            }
            for (const side of ['hand_l', 'hand_r']) {
                const key = `${id}.${side}`;
                if (Object.prototype.hasOwnProperty.call(execution.wear || {}, key)) setGloves(mannequin, side, Boolean(execution.wear[key]));
            }
        }
    }
    for (const [key, value] of Object.entries(execution.mechanisms || {})) {
        const match = /^(tool:[a-z][a-z0-9_]*|object:[A-Z]{2}\d{2,3})\.joint:([a-z][a-z0-9_]*)$/.exec(key);
        if (!match || typeof value !== 'number') continue;
        const owner = match[1].startsWith('tool:') ? visuals.props.get(match[1]) : visuals.mechanisms.get(match[1].slice(7));
        const joint = owner && owner.joints ? owner.joints.get(match[2]) : null;
        if (joint) joint.set(value);
    }
}
