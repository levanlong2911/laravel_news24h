import * as THREE from '../../vendor/three/three.module.js';
import { clamp, interpolateSorted, lerpValue, progress, smoothstep, sortKeys } from './interpolation.js';
import { clampJoint, distanceAt, findJoint, jointDeltaMatrix, rotationAboutAxis, speedAt, vibrationOffset, wheelAngleDeg, wheelSpinDelta } from './mechanical-rig.js';
import { blendPoseTargets, characterDimensions, contactWeight, crouchDepth, kneeHand, leanDepth, poseTargets, rootMatrix, solveCharacter, wearFrame } from './character-rig.js';
import { compileCamera, evaluateCamera, boxSamplePoints, openingDrivers, verticalFovDeg, visibleFraction } from './camera-rig.js';
import { cameraPlanStateAt } from './camera-plan.js';
import { directionToAzimuth, extentToThreeBox, rotateByHeading } from './coordinates.js';
import { COUNTED_VERSIONS, STATE_PROPERTIES, environmentLayout, lastFrameMs, planFps, planHolds, problem, unriggedWheels } from './contract.js';
import { inputProblems } from './model-builder.js';
import { applyExecutionVisuals, carrierOf, compileExecution, executionProblemsAt, executionStateAt, footLocksAt, heldOf, holdTurnsAt, gripAt, mechanismValue, pointLocalAt, restPoint, resultFrames, resultShown, rideMatrix, runtimeProblem, toleranceOf, twoHandAt, twoHandOffsets, wornSlotOf } from './execution-runtime.js';
import { NEUTRAL_GRIP_PROFILE_ID, NEUTRAL_SURFACE_GRIP_PROFILE_ID, palmMatrix } from './hand-rig.js';
import { holdFrame, holdPrimitive } from './grip-fit.js';
import { sourceWindows } from './execution-contract.js';
import { deformAll } from './deformation.js';
import { workSupport, seatedWorkTargets } from './work-posture.js';

/**
 * `stateAt(timeMs, model, plan)`: pure, deterministic state of a shot at any millisecond (vehicle, parts, joints, wheels,
 * characters, held items, attachments, camera, focus, light). Nothing accumulates between calls: the attachment chain is
 * resolved analytically (re-parenting tables are precomputed per switch with the world transform kept at the switch
 * instant), wheel angles come from the integrated speed, walk cycles from the arc length of the root track.
 * Preview and export call the same function. Frame n of an export is at n * 1000 / fps ms; a shot of d ms has
 * floor(d * fps / 1000) frames (0 .. count - 1); the state at exactly d ms is checked separately, never exported.
 * Frames: transforms of parts in `initial_state.parts[].position/rotation_deg` and part tracks are in the parent frame
 * (Euler XYZ degrees); vehicle, character, effector and camera tracks are world space. lean_deg > 0 rolls the top toward
 * the rider's right (right-hand rotation about +Z). A track holds its first value before its first key and its last after
 * its last key, except effector tracks, which act only inside their key range.
 * State tracks (step only): "engine" on the vehicle (boolean), "light" (boolean), "variant" (a state_id of the part or
 * null) and "visible" (boolean) on a part, "visible" on a character. A state starts from `initial_state` and takes the
 * value of each key from its t_ms on; a key of another type drives nothing and is a problem of the plan.
 * A part track "position" / "rotation_deg" sets the transform of the part in the frame of its parent. Between two
 * attachments of the part its keys start from the transform in force when that span begins (initial_state, or the one an
 * attachment computed to keep the world transform) and hold the last key to the end of the span.
 * `final_state` is never read to produce a state: `planErrors` compares it with stateAt(duration_ms), and its discrete
 * part (parent, variant, visible, pose) with the state of the last frame as well, so the exported frames show it.
 * A change of state the plan keys after the last frame is a problem of the contract (`timeline.after_last_frame`). What
 * the engine itself derives from an action that ends after the last frame — the seat a mount or dismount reaches, the
 * engine a `start` turns on — is complete on the last frame instead of at an instant no frame shows.
 * The distance along `vehicle_motion.path` stops at the length of the curve: the vehicle and its wheels stop there.
 * `stateAt(t, model, plan, execution)` with an execution document (execution-runtime.js) evaluates in the order of SPEC
 * §9: the plan (whose core motion the behavior compiler already wrote) → the active bindings and stages → paths, poses
 * and contact targets → IK with foot locks and two-hand holds (character-rig.js options) and held objects → worn items,
 * deformation, surface and grip progress → camera → `state.execution`. Resources of the execution exist from 0 ms at
 * their parent_at_start; a mechanism sets the position / heading of an object or a prop in the frame of its parent; an
 * item on a wear slot follows that slot (wearFrame). Without an execution (null or left out) nothing of this runs:
 * the state is the one of before, with `execution: null`. With the prop catalogue (`options.props`, the stage and the
 * checks pass the one of the run) the joints of set components and props carry what rides them (execution-runtime.js):
 * a child attached to a component rides its carrier joint (a part on a lift deck rises with the deck), and so does the
 * top of the component; an interaction point that is a catalogue point rides the joint of that point.
 */

/** @var {string} */
export const STATE_FORMAT = 'moto-3d-state-v1';

/** @var {number} */
const ODOMETRY_STEP_MS = 5;

/** @var {number} */
const HOLD_BLEND_MS = 400;

/** @var {number} */
const POSE_BLEND_MS = 250;

/** @var {number} how long a person takes to leave an action that is over, in milliseconds: the posture, the hands and the look together (releaseRoom()) */
const RELEASE_MS = 600;

/** @var {number} the share of that time each of the two moves of a hand takes on its way back (withdrawn()); together more than one, so it turns from the one into the other without a stop */
const WITHDRAW_SHARE = 0.65;

/** @var {{position_m:number, rotation_deg:number, character_position_m:number, character_heading_deg:number, path_m:number}} how far the executed end state may stand from final_state */
export const FINAL_TOLERANCE = Object.freeze({ position_m: 0.01, rotation_deg: 1, character_position_m: 0.05, character_heading_deg: 5, path_m: 0.01 });

/** @var {{position_m:number, direction_deg:number, focal_mm:number, degenerate_m:number}} how far the camera frame 0 renders may stand from camera.start (Moto3DShotPlanCheck::OPENING_*); below degenerate_m a camera has no look direction to compare */
export const OPENING_TOLERANCE = Object.freeze({ position_m: 0.02, direction_deg: 1, focal_mm: 0.05, degenerate_m: 1e-6 });

/** @var {number} the metres the vehicle must travel before a wheel is seen not to turn (Moto3DShotPlanCheck::ROLL_MIN_M) */
export const WHEEL_ROLL_MIN_M = 0.001;

/**
 * @param {number} n frame index
 * @param {number} fps
 * @return {number} ms (not rounded)
 */
export function frameTimeMs(n, fps) {
    return (n * 1000) / fps;
}

/**
 * @param {number} durationMs
 * @param {number} fps
 * @return {number}
 */
export function frameCount(durationMs, fps) {
    return Math.floor((durationMs * fps) / 1000);
}

/**
 * @param {number[]|undefined} position
 * @param {number[]|undefined} rotationDeg
 * @return {THREE.Matrix4}
 */
function composeMatrix(position, rotationDeg) {
    const p = position || [0, 0, 0];
    const r = rotationDeg || [0, 0, 0];
    const q = new THREE.Quaternion().setFromEuler(new THREE.Euler((r[0] * Math.PI) / 180, (r[1] * Math.PI) / 180, (r[2] * Math.PI) / 180, 'XYZ'));
    return new THREE.Matrix4().compose(new THREE.Vector3(p[0], p[1], p[2]), q, new THREE.Vector3(1, 1, 1));
}

/**
 * @param {{position?:number[], rotation_deg?:number[], scale?:number[]}|null} transform
 * @return {THREE.Matrix4}
 */
function transformToMatrix(transform) {
    const m = composeMatrix(transform && transform.position, transform && transform.rotation_deg);
    const s = (transform && transform.scale) || [1, 1, 1];
    return m.scale(new THREE.Vector3(s[0], s[1], s[2]));
}

/**
 * @param {THREE.Matrix4} m
 * @return {number[]}
 */
function position(m) {
    return [m.elements[12], m.elements[13], m.elements[14]];
}

/**
 * @param {string|null|undefined} ref
 * @return {string}
 */
function normalizeParent(ref) {
    if (!ref || ref === 'vehicle') return 'vehicle';
    if (ref === 'world') return 'world';
    const hand = /^hand:(CH\d+)\.(l|r)$/.exec(ref);
    if (hand) return `hand:${hand[1]}.${hand[2]}`;
    return ref;
}

/**
 * @param {string} effector "hand_l" | "CH01.hand_l" | "effector:CH01.hand_l"
 * @return {string}
 */
function effectorName(effector) {
    const name = String(effector || '').replace(/^effector:/, '');
    const dot = name.lastIndexOf('.');
    return dot >= 0 ? name.slice(dot + 1) : name;
}

/** @var {WeakMap<object, Map<object, object>>} */
const compiledCache = new WeakMap();

/** @var {object} */
const NO_PLAN = {};

/**
 * Compiles a frozen model + plan once (memoised by object identity). Inputs are treated as immutable.
 * @param {object} model Moto3DModel
 * @param {object|null} plan Moto3DShotPlan
 * @return {object}
 */
export function compilePlan(model, plan) {
    const key = plan || NO_PLAN;
    let byModel = compiledCache.get(key);
    if (!byModel) {
        byModel = new Map();
        compiledCache.set(key, byModel);
    }
    if (byModel.has(model)) return byModel.get(model);
    const compiled = buildCompiled(model, plan);
    byModel.set(model, compiled);
    return compiled;
}

/** @var {WeakMap<object, object>} compiled shot by compiled execution */
const executionShots = new WeakMap();
const animatedShots = new WeakMap();

/** Attachment transforms and foot-lock memoisation must use the same motion provider as the rendered frame. */
function withAnimations(base, animations) {
    if (!animations?.size) return base;
    let shots = animatedShots.get(animations);
    if (!shots) { shots = new WeakMap(); animatedShots.set(animations, shots); }
    if (!shots.has(base)) {
        const compiled = { ...base, animations, warnings: [...base.warnings], tables: [], holds: [], lockMemo: new Map(), odometry: new Map() };
        buildTables(compiled);
        shots.set(base, compiled);
    }
    return shots.get(base);
}

/**
 * Compiles a shot with its execution once (memoised by identity of model, plan, execution and prop catalogue); without
 * an execution it is compilePlan.
 * @param {object} model Moto3DModel
 * @param {object|null} plan Moto3DShotPlan
 * @param {object|null} execution Moto3DExecution
 * @param {object|null} props the prop catalogue (joints of set components and props), null without one
 * @return {object}
 */
export function compileShot(model, plan, execution = null, props = null) {
    if (!execution || !plan) return compilePlan(model, plan);
    const exec = compileExecution(model, plan, execution, props ? { props } : {});
    let compiled = executionShots.get(exec);
    if (!compiled) {
        compiled = buildCompiled(model, plan, exec);
        executionShots.set(exec, compiled);
    }
    return compiled;
}

/**
 * @param {object|null} generator
 * @return {boolean} whether a piece of it is marked `still`: a caliper, which does not turn with the wheel its part follows
 */
function hasStill(generator) {
    const children = generator && generator.type === 'assembly' && generator.params ? generator.params.children : null;
    return Array.isArray(children) && children.some((child) => child.still === true || hasStill(child.generator));
}

/**
 * @param {object} model
 * @param {object|null} plan
 * @param {object|null} exec compileExecution() of the shot, null for a legacy shot
 * @return {object} the compiled shot; the rider sits on the seat anchor of the model, else on the seat interaction point of a part the execution gives (Moto3DInteractionPoints: the top of the seat part)
 */
function buildCompiled(model, plan, exec = null) {
    const warnings = [];
    const anchorMm = model.coordinate && typeof model.coordinate.x_anchor_mm === 'number' ? model.coordinate.x_anchor_mm : 0;
    const parts = new Map();
    for (const part of model.parts || []) {
        if (part.present === false || !part.generator) continue;
        const rest = transformToMatrix(part.transform);
        const restInv = rest.clone().invert();
        const restRotationInv = new THREE.Matrix3().setFromMatrix4(restInv);
        const anchors = new Map();
        for (const anchor of part.anchors || []) {
            anchors.set(anchor.id, {
                kind: anchor.kind,
                vehicle: anchor.position,
                local: new THREE.Vector3().fromArray(anchor.position).applyMatrix4(restInv),
                normalLocal: anchor.normal ? new THREE.Vector3().fromArray(anchor.normal).applyMatrix3(restRotationInv).normalize() : null,
            });
        }
        let centreLocal = new THREE.Vector3();
        let bottomLocal = new THREE.Vector3();
        let boxVehicle = null;
        if (part.extent_mm) {
            boxVehicle = extentToThreeBox(part.extent_mm, anchorMm);
            centreLocal = new THREE.Vector3().fromArray(boxVehicle.center).applyMatrix4(restInv);
            bottomLocal = new THREE.Vector3(boxVehicle.center[0], boxVehicle.min[1], boxVehicle.center[2]).applyMatrix4(restInv);
        } else {
            boxVehicle = { min: position(rest).map((v) => v - 0.05), max: position(rest).map((v) => v + 0.05) };
        }
        parts.set(part.part_id, { id: part.part_id, def: part, rest, restInv, anchors, centreLocal, bottomLocal, boxVehicle, joints: part.joints || [], still: hasStill(part.generator) });
    }
    const vehicleDef = model.vehicle || {};
    const wheels = (vehicleDef.wheels || []).filter((wheel) => parts.has(wheel.part_id)).map((wheel) => ({
        ...wheel,
        resolved: findJoint(model, wheel.spin_joint, wheel.part_id),
    }));
    const spinJointKeys = new Set(wheels.filter((w) => w.resolved).map((w) => `${w.resolved.part_id}.${w.resolved.joint.id}`));
    const extraSpins = [];
    for (const part of parts.values()) {
        for (const joint of part.joints) {
            if (joint.role !== 'wheel_spin' || spinJointKeys.has(`${part.id}.${joint.id}`) || wheels.length === 0) continue;
            let best = wheels[0];
            let bestDistance = Infinity;
            for (const wheel of wheels) {
                const d = new THREE.Vector3().fromArray(wheel.axle).distanceTo(new THREE.Vector3().fromArray(joint.pivot));
                if (d < bestDistance) { best = wheel; bestDistance = d; }
            }
            extraSpins.push({ part_id: part.id, joint, wheel: best });
        }
    }
    const followers = new Map();
    for (const wheel of wheels) {
        for (const id of wheel.followers || []) {
            if (parts.has(id) && id !== wheel.part_id) followers.set(id, wheel);
        }
    }
    const steeringDef = vehicleDef.steering || null;
    const steering = steeringDef ? {
        part_ids: new Set((steeringDef.part_ids || []).filter((id) => parts.has(id))),
        axis_point: steeringDef.axis_point,
        axis_dir: steeringDef.axis_dir,
        resolved: findJoint(model, steeringDef.joint, (steeringDef.part_ids || [])[0] || null),
    } : null;
    const tracks = new Map();
    const stateTracks = new Map();
    const partTracks = new Map();
    for (const track of (plan && plan.tracks) || []) {
        const key = `${track.target}|${track.property}`;
        const partTarget = /^part:(P\d+)$/.exec(track.target || '');
        if (STATE_PROPERTIES.includes(track.property)) {
            const variants = partTarget && parts.has(partTarget[1]) ? (parts.get(partTarget[1]).def.variants || []).map((v) => v.state_id) : [];
            stateTracks.set(key, stateKeys(track, variants));
            continue;
        }
        const compiledTrack = { interpolation: track.interpolation, keys: sortKeys(track.keys) };
        tracks.set(key, compiledTrack);
        if (partTarget && (track.property === 'position' || track.property === 'rotation_deg')) {
            if (!partTracks.has(partTarget[1])) partTracks.set(partTarget[1], {});
            partTracks.get(partTarget[1])[track.property] = compiledTrack;
        }
    }
    const durationMs = plan && plan.output ? plan.output.duration_ms : 0;
    const fps = plan ? planFps(plan) : null;
    const motion = (plan && plan.vehicle_motion) || {};
    const pathPoints = Array.isArray(motion.path) && motion.path.length >= 2 ? motion.path : null;
    const curve = pathPoints ? new THREE.CatmullRomCurve3(pathPoints.map((p) => new THREE.Vector3(p[0], p[1], p[2])), false, 'centripetal') : null;
    const vehicle = {
        presentation: plan && plan.vehicle ? plan.vehicle.presentation : 'physical',
        position0: plan && plan.vehicle && plan.vehicle.position ? plan.vehicle.position : [0, 0, 0],
        heading0: plan && plan.vehicle && typeof plan.vehicle.heading_deg === 'number' ? plan.vehicle.heading_deg : 0,
        distance0: plan && plan.vehicle && Number.isFinite(plan.vehicle.distance_m) ? plan.vehicle.distance_m : 0,
        curve,
        curveLength: curve ? curve.getLength() : 0,
        speedKeys: [...(motion.speed_keys || [])].sort((a, b) => a.t_ms - b.t_ms),
        leanKeys: sortKeys((motion.lean_keys || []).map((k) => ({ t_ms: k.t_ms, value: k.deg }))),
        steerKeys: sortKeys((motion.steer_keys || []).map((k) => ({ t_ms: k.t_ms, value: k.deg }))),
        vibration: motion.vibration || null,
    };
    const layout = environmentLayout(plan ? plan.environment : null);
    const objects = new Map();
    for (const object of layout.objects) {
        const placement = rootMatrix(object.position || [0, 0, 0], object.heading_deg || 0);
        objects.set(object.id, { def: object, placement, size: object.size || [0.5, 0.5, 0.5] });
    }
    const actions = [...((plan && plan.actions) || [])].map((action, index) => ({ ...action, index, contacts: action.contacts || [] }))
        .sort((a, b) => (a.start_ms - b.start_ms) || (a.index - b.index));
    const characters = new Map();
    for (const character of (plan && plan.initial_state && plan.initial_state.characters) || []) {
        characters.set(character.id, {
            id: character.id,
            dims: characterDimensions(character.height_m),
            initial: character,
            actions: actions.filter((action) => action.actor === character.id),
        });
    }
    for (const action of actions) {
        if (/^CH\d+$/.test(action.actor || '') && !characters.has(action.actor)) {
            warnings.push(`action ${action.id}: actor ${action.actor} has no initial_state`);
        }
    }
    const findAnchors = (kind) => {
        const list = [];
        for (const part of parts.values()) {
            for (const [id, anchor] of part.anchors) {
                if (anchor.kind === kind) list.push({ ref: `${part.id}.${id}`, part_id: part.id, id, side: anchor.vehicle[0] >= 0 ? 'l' : 'r' });
            }
        }
        return list;
    };
    const seats = findAnchors('seat');
    const grips = findAnchors('grip');
    const pegs = findAnchors('peg');
    const initialParts = new Map(((plan && plan.initial_state && plan.initial_state.parts) || []).map((entry) => [entry.part_id, entry]));
    const operating = (plan && plan.initial_state && plan.initial_state.operating) || {};
    const initialLights = new Map((operating.lights || []).map((light) => [light.part_id, light.on === true]));
    const lightParts = new Set(initialLights.keys());
    for (const key of stateTracks.keys()) {
        const lightTarget = /^part:(P\d+)\|light$/.exec(key);
        if (lightTarget) lightParts.add(lightTarget[1]);
    }
    const compiled = {
        model, plan, warnings, anchorMm, parts, wheels, extraSpins, followers, steering, tracks, stateTracks, partTracks, vehicle, objects, actions, characters,
        layout, initialParts, initialLights,
        lightParts: [...lightParts].filter((id) => parts.has(id)).sort(),
        engineInitial: operating.engine === 'on',
        duration_ms: durationMs,
        fps,
        last_frame_ms: fps === null ? 0 : lastFrameMs(durationMs, fps),
        seed: plan && plan.output && Number.isInteger(plan.output.seed) ? plan.output.seed : 0,
        rider: {
            seat: seats[0] ? seats[0].ref : ([...(exec ? exec.points.values() : [])].find((point) => point.kind === 'seat' && /^part:P\d+$/.test(String(point.frame)))?.id ?? null),
            grips: { l: (grips.find((g) => g.side === 'l') || {}).ref || null, r: (grips.find((g) => g.side === 'r') || {}).ref || null },
            pegs: { l: (pegs.find((g) => g.side === 'l') || {}).ref || null, r: (pegs.find((g) => g.side === 'r') || {}).ref || null },
        },
        camera: compileCamera(plan, null),
        odometry: new Map(),
        tables: [],
        holds: [],
        exec,
        lockMemo: new Map(),
    };
    if (!plan || !plan.camera || !plan.camera.start) compiled.camera = compileCamera(plan, defaultModelCamera(compiled));
    buildTables(compiled);
    return compiled;
}

/**
 * The keys of a state track that hold a value of its type, in time order: booleans for engine, light and visible, a
 * state_id of the part or null for variant. A key of another type ("on", 1, an unknown variant) is left out: it drives nothing.
 * @param {{property:string, keys:Array<{t_ms:number, value:*}>}} track
 * @param {string[]} variants state ids of the target part
 * @return {Array<{t_ms:number, value:boolean|string|null}>}
 */
function stateKeys(track, variants) {
    return sortKeys(track.keys).filter((key) => (track.property === 'variant'
        ? key.value === null || (typeof key.value === 'string' && variants.includes(key.value))
        : typeof key.value === 'boolean'));
}

/**
 * Value of a state at t: the initial value until the first key, then the value of the last key at or before t.
 * @param {object} compiled
 * @param {string} key "<target>|<property>"
 * @param {number} t
 * @param {*} initial
 * @return {*}
 */
function stateValueAt(compiled, key, t, initial) {
    const keys = compiled.stateTracks.get(key);
    let value = initial;
    if (!keys) return value;
    for (const item of keys) {
        if (item.t_ms <= t) value = item.value; else break;
    }
    return value;
}

/**
 * Distance travelled along the vehicle path at t, stopped at the length of the curve.
 * @param {object} compiled
 * @param {number} t
 * @return {{distance:number, wanted:number, stopped:boolean}}
 */
function pathDistance(compiled, t) {
    const v = compiled.vehicle;
    const wanted = distanceAt(v.speedKeys, t);
    const distance = clamp(wanted, 0, v.curveLength);
    return { distance, wanted, stopped: wanted > v.curveLength };
}

/**
 * Three-quarter camera on the whole model (model mode, or a plan without a camera).
 * @param {object} compiled
 * @return {{position:number[], look_at:number[], focal_mm:number}}
 */
function defaultModelCamera(compiled) {
    const box = vehicleRestBox(compiled);
    const centre = [(box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2];
    const size = Math.max(box.max[0] - box.min[0], box.max[1] - box.min[1], box.max[2] - box.min[2], 0.5);
    return { position: [centre[0] + size * 1.4, centre[1] + size * 0.6, centre[2] + size * 1.4], look_at: centre, focal_mm: 35 };
}

/**
 * Union of the rest boxes of every built part (vehicle space).
 * @param {object} compiled
 * @return {{min:number[], max:number[]}}
 */
export function vehicleRestBox(compiled) {
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const part of compiled.parts.values()) {
        for (let k = 0; k < 3; k++) {
            min[k] = Math.min(min[k], part.boxVehicle.min[k]);
            max[k] = Math.max(max[k], part.boxVehicle.max[k]);
        }
    }
    if (!Number.isFinite(min[0])) return { min: [-0.5, 0, -1], max: [0.5, 1, 1] };
    return { min, max };
}

/**
 * Initial attachment table and one table per attachment switch (world transform kept at the switch instant).
 * @param {object} compiled
 * @return {void}
 */
function buildTables(compiled) {
    const plan = compiled.plan;
    const initial = new Map();
    const entries = new Map(((plan && plan.initial_state && plan.initial_state.parts) || []).map((entry) => [entry.part_id, entry]));
    const vehicle0 = vehicleFrame(compiled, 0).matrix;
    for (const part of compiled.parts.values()) {
        const entry = entries.get(part.id) || null;
        const parent = normalizeParent(entry ? entry.parent : 'vehicle');
        initial.set(`part:${part.id}`, { parent, L: defaultLocal(compiled, part, parent, entry, vehicle0), since: 0, until: Infinity });
    }
    for (const entry of entries.values()) {
        if (!compiled.parts.has(entry.part_id)) compiled.warnings.push(`initial_state.parts: ${entry.part_id} is not built (absent or unknown)`);
    }
    if (compiled.exec) {
        for (const resource of compiled.exec.resources.values()) {
            const key = childNodeKey(compiled, resource.id);
            if (!key || initial.has(key)) continue;
            initial.set(key, { parent: normalizeParent(resource.parent), L: composeMatrix(resource.position, resource.rotation_deg), since: 0, until: Infinity });
        }
    }
    compiled.tables = [{ t_ms: -Infinity, table: initial }];
    const switches = [...((plan && plan.attachments) || [])].map((a, index) => ({ ...a, index }))
        .sort((a, b) => (a.t_ms - b.t_ms) || (a.index - b.index));
    for (const change of switches) {
        const previous = compiled.tables[compiled.tables.length - 1].table;
        const childKey = childNodeKey(compiled, change.child);
        if (!childKey) {
            compiled.warnings.push(`attachment at ${change.t_ms} ms: unknown child ${change.child}`);
            continue;
        }
        const parent = normalizeParent(change.parent);
        const ctx = new EvalContext(compiled, change.t_ms, previous);
        if (ctx.chainHas(parent, childKey)) {
            compiled.warnings.push(`attachment at ${change.t_ms} ms: ${change.child} cannot be attached below itself`);
            continue;
        }
        const outgoing = previous.get(childKey) || null;
        if (outgoing) outgoing.until = change.t_ms;
        const childWorld = ctx.nodeWorld(childKey);
        const parentWorld = ctx.frame(parent);
        const next = new Map(previous);
        next.set(childKey, { parent, L: new THREE.Matrix4(), since: change.t_ms, until: Infinity });
        let L;
        if (change.keep_world === false) {
            const part = childKey.startsWith('part:') ? compiled.parts.get(childKey.slice(5)) : null;
            L = part ? defaultLocal(compiled, part, parent, null, vehicleFrame(compiled, change.t_ms).matrix) : new THREE.Matrix4();
        } else if (childWorld) {
            const after = new EvalContext(compiled, change.t_ms, next);
            const delta = childKey.startsWith('part:') ? after.localDelta(childKey.slice(5)) : new THREE.Matrix4();
            L = parentWorld.clone().invert().multiply(childWorld).multiply(delta.clone().invert());
        } else {
            L = new THREE.Matrix4();
        }
        next.set(childKey, { parent, L, since: change.t_ms, until: Infinity });
        const hand = /^hand:(CH\d+)\.(l|r)$/.exec(parent);
        for (const hold of compiled.holds) {
            if (hold.child === childKey && hold.end_ms === Infinity) hold.end_ms = change.t_ms;
        }
        if (hand && compiled.characters.has(hand[1])) {
            const pose = ctx.character(hand[1]);
            const wrist = new THREE.Vector3().fromArray(pose.effectors[`hand_${hand[2]}`]);
            const root = rootMatrix(pose.position, pose.heading_deg);
            const bottom = childKey.startsWith('part:') && childWorld
                ? compiled.parts.get(childKey.slice(5)).bottomLocal.clone().applyMatrix4(childWorld)
                : wrist.clone();
            compiled.holds.push({
                character: hand[1], side: hand[2], child: childKey, start_ms: change.t_ms, end_ms: Infinity,
                rootRel: wrist.clone().applyMatrix4(root.clone().invert()).toArray(),
                bottomOffset: wrist.clone().sub(bottom).toArray(),
            });
        }
        compiled.tables.push({ t_ms: change.t_ms, table: next, change });
    }
}

/**
 * Local transform of a part relative to a parent when no world transform is carried over.
 * @param {object} compiled
 * @param {object} part
 * @param {string} parent
 * @param {object|null} entry initial_state entry
 * @param {THREE.Matrix4} vehicleMatrix
 * @return {THREE.Matrix4}
 */
function defaultLocal(compiled, part, parent, entry, vehicleMatrix) {
    const restPosition = position(part.rest);
    const restEuler = new THREE.Euler().setFromRotationMatrix(part.rest, 'XYZ');
    const restRotation = [restEuler.x, restEuler.y, restEuler.z].map((r) => (r * 180) / Math.PI);
    if (entry && (entry.position || entry.rotation_deg)) {
        const usesRest = parent === 'vehicle';
        return composeMatrix(entry.position || (usesRest ? restPosition : [0, 0, 0]), entry.rotation_deg || (usesRest ? restRotation : [0, 0, 0]));
    }
    if (parent === 'vehicle') return part.rest.clone();
    if (parent.startsWith('part:')) {
        const other = compiled.parts.get(parent.slice(5));
        return other ? other.restInv.clone().multiply(part.rest) : part.rest.clone();
    }
    if (parent.startsWith('hand:')) return new THREE.Matrix4().makeTranslation(-part.centreLocal.x, -part.centreLocal.y, -part.centreLocal.z);
    if (parent.startsWith('object:')) {
        const object = compiled.objects.get(parent.slice(7));
        if (object) return object.placement.clone().invert().multiply(vehicleMatrix).multiply(part.rest);
    }
    return vehicleMatrix.clone().multiply(part.rest);
}

/**
 * Node key of an attachment child: "part:Pnn", "object:<id>" (a tool that is an environment object) or "tool:<id>".
 * @param {object} compiled
 * @param {string} child
 * @return {string|null}
 */
function childNodeKey(compiled, child) {
    if (typeof child !== 'string') return null;
    if (child.startsWith('part:')) return compiled.parts.has(child.slice(5)) ? child : null;
    if (child.startsWith('tool:') || child.startsWith('object:')) {
        const id = child.slice(child.indexOf(':') + 1);
        return compiled.objects.has(id) ? `object:${id}` : `tool:${id}`;
    }
    return null;
}

/**
 * Table in force at t (switches at exactly t are applied).
 * @param {object} compiled
 * @param {number} t
 * @return {Map<string, {parent:string, L:THREE.Matrix4}>}
 */
function tableAt(compiled, t) {
    let table = compiled.tables[0].table;
    for (let i = 1; i < compiled.tables.length; i++) {
        if (compiled.tables[i].t_ms <= t) table = compiled.tables[i].table; else break;
    }
    return table;
}

/**
 * Signed or unsigned odometry of a position track on a fixed grid (deterministic, prefix sums computed once).
 * @param {object} compiled
 * @param {string} key track key
 * @param {function(number): number[]|null} forwardAt unit forward at a time (signed distance) or null (arc length)
 * @param {number} t
 * @return {number}
 */
function odometer(compiled, key, forwardAt, t) {
    const track = compiled.tracks.get(key);
    if (!track || t <= 0) return 0;
    let entry = compiled.odometry.get(key);
    const at = (time) => interpolateSorted(track.keys, time, track.interpolation);
    if (!entry) {
        const lastKey = track.keys.length ? track.keys[track.keys.length - 1].t_ms : 0;
        const end = Math.max(compiled.duration_ms, lastKey) + ODOMETRY_STEP_MS;
        const steps = Math.ceil(end / ODOMETRY_STEP_MS);
        const sums = new Float64Array(steps + 1);
        let previous = at(0);
        for (let k = 1; k <= steps; k++) {
            const current = at(k * ODOMETRY_STEP_MS);
            const d = [current[0] - previous[0], current[1] - previous[1], current[2] - previous[2]];
            const f = forwardAt ? forwardAt((k - 1) * ODOMETRY_STEP_MS) : null;
            sums[k] = sums[k - 1] + (f ? d[0] * f[0] + d[1] * f[1] + d[2] * f[2] : Math.hypot(d[0], d[1], d[2]));
            previous = current;
        }
        entry = { sums, steps };
        compiled.odometry.set(key, entry);
    }
    const k = Math.min(Math.floor(t / ODOMETRY_STEP_MS), entry.steps);
    const base = entry.sums[k];
    const from = at(k * ODOMETRY_STEP_MS);
    const to = at(t);
    const d = [to[0] - from[0], to[1] - from[1], to[2] - from[2]];
    const f = forwardAt ? forwardAt(k * ODOMETRY_STEP_MS) : null;
    return base + (f ? d[0] * f[0] + d[1] * f[1] + d[2] * f[2] : Math.hypot(d[0], d[1], d[2]));
}

/**
 * Heading of the vehicle at t from a heading track, the path tangent or the plan heading.
 * @param {object} compiled
 * @param {number} t
 * @return {number}
 */
function vehicleHeading(compiled, t) {
    const track = compiled.tracks.get('vehicle|heading_deg');
    if (track) return interpolateSorted(track.keys, t, track.interpolation);
    const v = compiled.vehicle;
    if (v.curve && !compiled.tracks.has('vehicle|position')) {
        const u = clamp(pathDistance(compiled, t).distance / Math.max(v.curveLength, 1e-9), 0, 1);
        const tangent = v.curve.getTangentAt(u);
        return directionToAzimuth([tangent.x, tangent.y, tangent.z]);
    }
    return v.heading0;
}

/**
 * Vehicle frame at t (world): position, heading, lean, travelled distance (from the distance plan.vehicle.distance_m says it has rolled at 0 ms, which turns the wheels), speed, engine state.
 * @param {object} compiled
 * @param {number} t
 * @return {{matrix:THREE.Matrix4, position:number[], heading_deg:number, lean_deg:number, distance_m:number, speed_mps:number, engine:string, vibration_m:number[]}}
 */
export function vehicleFrame(compiled, t) {
    const v = compiled.vehicle;
    const heading = vehicleHeading(compiled, t);
    let pos;
    let distance;
    let speed = speedAt(v.speedKeys, t);
    const positionTrack = compiled.tracks.get('vehicle|position');
    if (positionTrack) {
        pos = interpolateSorted(positionTrack.keys, t, positionTrack.interpolation);
        distance = odometer(compiled, 'vehicle|position', (time) => rotateByHeading([0, 0, 1], vehicleHeading(compiled, time)), t);
        const from = Math.max(0, t - ODOMETRY_STEP_MS);
        const to = from === t ? t + ODOMETRY_STEP_MS : t;
        const before = interpolateSorted(positionTrack.keys, from, positionTrack.interpolation);
        const after = to === t ? pos : interpolateSorted(positionTrack.keys, to, positionTrack.interpolation);
        const dir = rotateByHeading([0, 0, 1], heading);
        speed = ((after[0] - before[0]) * dir[0] + (after[1] - before[1]) * dir[1] + (after[2] - before[2]) * dir[2]) / ((to - from) / 1000);
    } else if (v.curve) {
        const along = pathDistance(compiled, t);
        distance = along.distance;
        if (along.stopped) speed = 0;
        const u = clamp(distance / Math.max(v.curveLength, 1e-9), 0, 1);
        pos = v.curve.getPointAt(u).toArray();
    } else if (compiled.tracks.has('vehicle|heading_deg') && v.speedKeys.length) {
        distance = distanceAt(v.speedKeys, t);
        pos = integrateHeading(compiled, t);
    } else {
        distance = distanceAt(v.speedKeys, t);
        const dir = rotateByHeading([0, 0, 1], heading);
        pos = [v.position0[0] + dir[0] * distance, v.position0[1] + dir[1] * distance, v.position0[2] + dir[2] * distance];
    }
    const lean = v.leanKeys.length ? interpolateSorted(v.leanKeys, t, 'linear') : 0;
    const engine = engineOn(compiled, t) ? 'on' : 'off';
    const vibration = engine === 'on' ? vibrationOffset(v.vibration, compiled.seed, t) : [0, 0, 0];
    const matrix = new THREE.Matrix4().makeTranslation(pos[0], pos[1], pos[2])
        .multiply(new THREE.Matrix4().makeRotationY((heading * Math.PI) / 180))
        .multiply(new THREE.Matrix4().makeRotationZ((lean * Math.PI) / 180))
        .multiply(new THREE.Matrix4().makeTranslation(vibration[0], vibration[1], vibration[2]));
    return { matrix, position: pos, heading_deg: heading, lean_deg: lean, distance_m: v.distance0 + distance, speed_mps: speed, engine, vibration_m: vibration };
}

/**
 * Position from the start point integrating speed along a heading track (fixed grid, analytic inside the last cell).
 * @param {object} compiled
 * @param {number} t
 * @return {number[]}
 */
function integrateHeading(compiled, t) {
    const v = compiled.vehicle;
    const step = ODOMETRY_STEP_MS;
    let x = v.position0[0];
    let z = v.position0[2];
    const cells = Math.floor(t / step);
    for (let k = 0; k <= cells; k++) {
        const a = k * step;
        const b = Math.min(t, (k + 1) * step);
        if (b <= a) break;
        const ds = distanceAt(v.speedKeys, b) - distanceAt(v.speedKeys, a);
        const dir = rotateByHeading([0, 0, 1], vehicleHeading(compiled, a));
        x += dir[0] * ds;
        z += dir[2] * ds;
    }
    return [x, v.position0[1], z];
}

/**
 * The instant a change the engine derives from the end of an action is complete: the end of the action, or the last
 * frame when the action began by then and ends after it (an action that runs to duration_ms would complete on an instant
 * no frame shows). An action that begins after the last frame keeps its own end: nothing of it is shown before it starts,
 * and the contract refuses such a plan (`timeline.after_last_frame`) instead of moving its approved time.
 * @param {object} compiled
 * @param {{start_ms: number, end_ms: number}} action
 * @return {number}
 */
function settledAt(compiled, action) {
    if (action.start_ms > compiled.last_frame_ms) return action.end_ms;
    return action.end_ms > compiled.last_frame_ms ? compiled.last_frame_ms : action.end_ms;
}

/**
 * When a mount or a dismount moves the person onto or off the seat: over the action (to settledAt); with an execution
 * whose binding of that step and person has an operate stage, over that stage (the approach before it is the walk to
 * the bike, the stages after it are already seated or already off).
 * @param {object} compiled
 * @param {{id:string, actor:string, start_ms:number, end_ms:number}} action
 * @return {{start:number, end:number}}
 */
function seatSpan(compiled, action) {
    const end = settledAt(compiled, action);
    const binding = compiled.exec ? compiled.exec.bindingById.get(`${action.id}.${action.actor}`) : null;
    const operate = binding && Array.isArray(binding.segments) ? binding.segments.find((segment) => segment.stage === 'operate') : null;
    const start = operate ? Math.max(action.start_ms, operate.start_ms) : action.start_ms;
    const stop = operate ? Math.min(end, operate.end_ms) : end;
    return operate && stop > start ? { start, end: stop } : { start: action.start_ms, end };
}

/**
 * Whether the engine runs at t: `initial_state.operating.engine`, then the boolean keys of the "engine" track of the
 * vehicle. A plan without that track has the engine on from the end of a `start` action (settledAt).
 * @param {object} compiled
 * @param {number} t
 * @return {boolean}
 */
function engineOn(compiled, t) {
    if (compiled.stateTracks.has('vehicle|engine')) return stateValueAt(compiled, 'vehicle|engine', t, compiled.engineInitial) === true;
    let on = compiled.engineInitial;
    for (const action of compiled.actions || []) {
        if (action.kind === 'start' && settledAt(compiled, action) <= t) on = true;
    }
    return on;
}

/**
 * Evaluation of every node at one time under one attachment table (lazy, memoised, cycle-guarded).
 */
class EvalContext {
    /**
     * @param {object} compiled
     * @param {number} t
     * @param {Map<string, object>|null} table
     */
    constructor(compiled, t, table = null, animations = null) {
        this.compiled = compiled;
        this.animations = animations || compiled.animations || null;
        this.t = t;
        this.table = table || tableAt(compiled, t);
        this.memo = new Map();
        this.busy = new Set();
        this.characterMemo = new Map();
        this.provisional = new Map();
        this.jointMemo = new Map();
        this.warnings = [];
        this._vehicle = null;
        this.freeFeet = false;
        this.freeHands = false;
        this.footPoints = new Map();
        this.twoHandReports = new Map();
    }

    /**
     * Placement of an environment object at t: its component placement, or the position / heading a mechanism of the
     * execution gives it (world frame, like the component).
     * @param {string} id
     * @return {THREE.Matrix4}
     */
    objectPlacement(id) {
        const object = this.compiled.objects.get(id);
        const exec = this.compiled.exec;
        if (!exec) return object.placement;
        const moved = mechanismValue(exec, `object:${id}.position`, this.t);
        const turned = mechanismValue(exec, `object:${id}.heading_deg`, this.t);
        if (moved === undefined && turned === undefined) return object.placement;
        return rootMatrix(Array.isArray(moved) ? moved : (object.def.position || [0, 0, 0]), typeof turned === 'number' ? turned : (object.def.heading_deg || 0));
    }

    /**
     * World frame of a FRAME of the execution (world, vehicle, part, object, prop, hand), null when it does not exist.
     * @param {string} frame
     * @return {THREE.Matrix4|null}
     */
    execFrame(frame) {
        if (frame === 'world') return new THREE.Matrix4();
        if (frame === 'vehicle') return this.vehicle().matrix.clone();
        const hand = /^hand:(CH\d+)\.(?:hand_)?(l|r)$/.exec(frame);
        if (hand) return this.frame(`hand:${hand[1]}.${hand[2]}`).clone();
        if (frame.startsWith('object:') && this.compiled.objects.has(frame.slice(7)) && !this.table.has(frame)) return this.objectPlacement(frame.slice(7)).clone();
        const key = frame.startsWith('part:') ? frame : childNodeKey(this.compiled, frame);
        const world = key ? this.nodeWorld(key) : null;
        return world ? world.clone() : null;
    }

    /**
     * World position of an interaction point (bent with its frame when the execution deforms that frame).
     * @param {string} ref point:<id>
     * @return {number[]|null}
     */
    execPoint(ref) {
        const exec = this.compiled.exec;
        const point = exec ? exec.points.get(ref) : null;
        if (!point) return null;
        const frame = this.execFrame(point.frame);
        const ridden = pointLocalAt(exec, ref, this.t);
        if (!frame || !ridden) return null;
        const bent = (exec.deformationsByTarget.get(point.frame) || []).map((row) => ({ kind: row.kind, params: row.params || {}, progress: Math.min(1, Math.max(0, interpolateSorted(row.keys, this.t, 'linear') || 0)) }));
        const local = bent.length ? deformAll(bent, ridden).point : ridden;
        return new THREE.Vector3(local[0], local[1], local[2]).applyMatrix4(frame).toArray();
    }

    /**
     * World frame of what is placed on a set component at t: its placement carried by its carrier joint (the deck of a
     * lift at the height its mechanism gives); the placement itself for a component without a carrier.
     * @param {string} key object:XXnn
     * @return {THREE.Matrix4|null}
     */
    carrierWorld(key) {
        const base = this.nodeWorld(key);
        if (!base) return null;
        const exec = this.compiled.exec;
        const joint = exec ? carrierOf(exec, key) : null;
        return joint ? base.clone().multiply(rideMatrix(exec, key, joint, this.t)) : base;
    }

    /**
     * World frame of the thing a two-hand hold holds.
     * @param {string} ref
     * @return {THREE.Matrix4|null}
     */
    heldWorld(ref) {
        if (ref.startsWith('point:')) {
            const at = this.execPoint(ref);
            return at ? new THREE.Matrix4().makeTranslation(at[0], at[1], at[2]) : null;
        }
        if (ref.startsWith('character:')) return null;
        return this.execFrame(ref);
    }

    /**
     * Where a locked foot stands at t: on its point (point:<id>, following the point's frame), fixed in the frame of the
     * REF it is locked to, or — no target — fixed in the world where the foot was when the lock began. The point taken at
     * the start of a lock is a pure function of that start (memoised on the compiled shot).
     * @param {object} character compiled character
     * @param {{foot:string, constraint:object}} lock
     * @return {number[]|null}
     */
    lockedFoot(character, lock) {
        const row = lock.constraint;
        const target = typeof row.target === 'string' && row.target !== '' ? row.target : null;
        if (target && target.startsWith('point:')) return this.execPoint(target);
        const memoKey = `foot:${row.id ?? row.at}`;
        let local = this.compiled.lockMemo.get(memoKey);
        if (local === undefined) {
            const start = new EvalContext(this.compiled, row.start_ms, null, this.animations);
            start.freeFeet = true;
            start.freeHands = true;
            const foot = start.character(character.id).effectors[lock.foot];
            const frame = target ? start.heldWorld(target) : new THREE.Matrix4();
            local = frame ? new THREE.Vector3().fromArray(foot).applyMatrix4(frame.clone().invert()).toArray() : null;
            this.compiled.lockMemo.set(memoKey, local);
        }
        if (!local) return null;
        const frame = target ? this.heldWorld(target) : new THREE.Matrix4();
        return frame ? new THREE.Vector3().fromArray(local).applyMatrix4(frame).toArray() : null;
    }

    /**
     * Offsets of the hands of a two-hand hold in the frame of what it holds: from its params, else where the wrists were
     * in that frame when the hold began (memoised: a pure function of the start).
     * @param {object} character compiled character
     * @param {object} row the constraint
     * @param {string} held
     * @return {{hand_l:number[]|null, hand_r:number[]|null}}
     */
    holdOffsets(character, row, held) {
        const given = twoHandOffsets(this.compiled.exec, row);
        if (given.hand_l && given.hand_r) return given;
        const memoKey = `hold:${row.id ?? row.at}`;
        let taken = this.compiled.lockMemo.get(memoKey);
        if (taken === undefined) {
            const start = new EvalContext(this.compiled, row.start_ms, null, this.animations);
            start.freeHands = true;
            const pose = start.character(character.id);
            const frame = start.heldWorld(held);
            const inverse = frame ? frame.clone().invert() : null;
            taken = {
                hand_l: inverse ? new THREE.Vector3().fromArray(pose.effectors.hand_l).applyMatrix4(inverse).toArray() : null,
                hand_r: inverse ? new THREE.Vector3().fromArray(pose.effectors.hand_r).applyMatrix4(inverse).toArray() : null,
            };
            this.compiled.lockMemo.set(memoKey, taken);
        }
        return { hand_l: given.hand_l || taken.hand_l, hand_r: given.hand_r || taken.hand_r };
    }

    /**
     * The options of solveCharacter the execution gives a person at t (foot locks, two-hand hold), with the targets they
     * replace; null when the execution asks nothing of that person now. A person on the seat keeps the pelvis on it
     * (keepPelvis) while a foot is locked down.
     * @param {object} character compiled character
     * @param {object} targets pose targets after contacts
     * @param {{dims:object, root:THREE.Matrix4, lookAt:number[]|null, seated:number}} input
     * @return {{options:object, targets:object, hold:string|null}|null}
     */
    /**
     * A holding hand's pocket convention: execution 1.2.0 uses its palm; 1.3.0 uses the v1 neutral key pinch and
     * 1.4.0 the surface-calibrated v2 pinch, with the palm for other grips. Execution 1.5.0 also applies typed hand
     * orientation keys. Only attached hands are affected. Executions 1.0/1.1
     * and plans without execution retain wrist targets, frame for frame.
     * @param {object} character
     * @return {{hand_l?:boolean|object, hand_r?:boolean|object}|null}
     */
    handPockets(character) {
        const exec = this.compiled.exec;
        if (!exec || !exec.execution || !['1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0', '1.7.0'].includes(exec.execution.schema_version)) return null;
        const out = {};
        for (const [, entry] of this.table) {
            const hand = /^hand:(CH\d+)\.(l|r)$/.exec(entry.parent || '');
            if (hand && hand[1] === character.id) {
                const key = `hand_${hand[2]}`;
                const grip = gripAt(exec, `${character.id}.${key}`, this.t);
                out[key] = ['1.3.0', '1.4.0', '1.5.0', '1.6.0', '1.7.0'].includes(exec.execution.schema_version)
                    ? { grip: grip.grip, profile: exec.execution.schema_version === '1.3.0' ? NEUTRAL_GRIP_PROFILE_ID : NEUTRAL_SURFACE_GRIP_PROFILE_ID,
                        ...(grip.orientation_quaternion ? { orientation_quaternion: grip.orientation_quaternion, orientation_weight: grip.orientation_weight } : {}) }
                    : true;
            }
        }
        if (['1.6.0', '1.7.0'].includes(exec.execution.schema_version)) {
            const refined = exec.execution.schema_version === '1.7.0';
            // A hand on a fitted hold (behavior 1.4.0) turns to the held part from the moment its grip starts, attached or not.
            for (const key of ['hand_l', 'hand_r']) {
                const grip = gripAt(exec, `${character.id}.${key}`, this.t);
                const frame = grip.hold && grip.hold_weight > 0 ? this.holdFrameWorld(character, grip.hold) : null;
                if (!frame) continue;
                out[key] = { ...(typeof out[key] === 'object' ? out[key] : {}), grip: grip.hold.grip,
                    // 1.6.0 passes the hold as released; 1.7.0 adds its face normal, its slab face and the refined policy.
                    hold: { frame: frame.toArray(), shape: grip.hold.shape, symmetric: grip.hold.symmetric,
                        ...(refined ? { policy: 'refined', ...(grip.hold.normal ? { normal: grip.hold.normal } : {}), ...(grip.hold.variant !== undefined ? { variant: grip.hold.variant } : {}), ...(grip.hold.turn_deg ? { turn_deg: grip.hold.turn_deg } : {}) } : {}),
                        fit: grip.hold.fit, weight: grip.hold_weight } };
            }
        }
        return Object.keys(out).length ? out : null;
    }

    /**
     * Execution 1.6.0: the wrist targets a bend (crouch, lean) has to bring within reach, with a hand on a fitted hold
     * pushed out by its pocket (the drawn wrist sits that far behind the hold point; its exact side is only known once
     * the pose it shapes is solved, so the conservative direction away from the body is taken). Earlier executions keep
     * the targets as they are.
     * @param {object} character
     * @param {THREE.Matrix4} root
     * @param {{l:number[]|null, r:number[]|null}} wrists
     * @return {{l:number[]|null, r:number[]|null}}
     */
    heldReachWrists(character, root, wrists) {
        const exec = this.compiled.exec;
        if (exec.execution?.schema_version !== '1.7.0') return wrists;
        const out = { ...wrists };
        const centre = new THREE.Vector3(0, character.dims.shoulder_rise + character.dims.hip_height + character.dims.spine_offset + character.dims.spine_length + character.dims.chest_length, 0).applyMatrix4(root);
        for (const side of ['l', 'r']) {
            const grip = gripAt(exec, `${character.id}.hand_${side}`, this.t);
            if (!wrists[side] || !grip.hold || !(grip.hold_weight > 0)) continue;
            const pocket = Math.hypot(...grip.hold.fit.pocket_per_height) * character.dims.height * grip.hold_weight;
            const target = new THREE.Vector3().fromArray(wrists[side]);
            const away = target.clone().sub(centre);
            if (away.lengthSq() > 1e-12) out[side] = target.addScaledVector(away.normalize(), pocket).toArray();
        }
        return out;
    }

    /**
     * World frame of a fitted hold at t (grip-fit.js holdFrame on the held prop); a prop in a hand of the person being
     * solved is placed on that hand's provisional frame, so the hold never waits on the pose it shapes.
     * @param {object} character
     * @param {object} hold execution hand_actions[].hold
     * @return {THREE.Matrix4|null}
     */
    holdFrameWorld(character, hold) {
        const exec = this.compiled.exec;
        const resource = (exec.execution.resources || []).find((row) => row.id === hold.resource);
        const definition = exec.props?.props?.[hold.prop_id];
        const entry = this.table.get(hold.resource);
        if (!resource || !definition || !entry) return null;
        const hand = /^hand:(CH\d+)\.(l|r)$/.exec(entry.parent || '');
        let world;
        if (hand && hand[1] === character.id) {
            const parent = this.provisional.get(entry.parent);
            if (!parent) return null;
            world = parent.clone().multiply(this.local(hold.resource, entry));
        } else {
            world = this.nodeWorld(hold.resource);
        }
        if (!world) return null;
        const primitive = holdPrimitive(definition, hold, Number(resource.scale) || 1);
        return world.clone().multiply(holdFrame(primitive));
    }

    executionOptions(character, targets, input) {
        const exec = this.compiled.exec;
        if (!exec) return null;
        const options = {};
        let out = targets;
        if (!this.freeFeet) {
            const feet = {};
            for (const lock of footLocksAt(exec, character.id, this.t)) {
                const point = this.lockedFoot(character, lock);
                if (!point) continue;
                feet[lock.foot] = { locked: point };
                out = { ...out, [lock.foot]: point };
                this.footPoints.set(`${character.id}.${lock.foot}`, point);
            }
            if (Object.keys(feet).length) {
                options.feet = feet;
                if (input.seated > 0) options.keepPelvis = true;
            }
        }
        const palms = {};
        for (const row of this.freeHands ? [] : exec.constraints || []) {
            const hand = /^(CH\d+)\.(hand_l|hand_r)$/.exec(String(row.subject || ''));
            if (row.kind !== 'contact' || !row.params || row.params.point !== 'palm' || !hand || hand[1] !== character.id || this.t < row.start_ms || this.t > row.end_ms) continue;
            const at = restPoint(exec, row, this.t, (frame, local) => {
                const matrix = this.execFrame(frame);
                return matrix ? new THREE.Vector3(local[0], local[1], local[2]).applyMatrix4(matrix).toArray() : null;
            });
            const local = at ? { frame: this.execFrame(exec.points.get(row.target).frame), turn: row.params.turn, axis: row.params.bar_axis } : null;
            if (at) palms[hand[2]] = { position: at, point: local && local.frame && Array.isArray(local.axis) ? 'palm' : 'skin' };
            if (local && local.frame && Array.isArray(local.turn)) {
                const turned = new THREE.Quaternion().setFromEuler(new THREE.Euler(...local.turn.map((deg) => deg * Math.PI / 180), 'XYZ'));
                palms[hand[2]].rotation = new THREE.Matrix4().extractRotation(local.frame).multiply(new THREE.Matrix4().makeRotationFromQuaternion(turned)).multiply(palmMatrix(hand[2], input.dims));
            }
            if (local && local.frame && Array.isArray(local.axis)) {
                palms[hand[2]].bar = { axis: new THREE.Vector3(...local.axis).transformDirection(local.frame).toArray(), radius_m: row.params.bar_radius_m };
                palms[hand[2]].grip = gripAt(exec, `${character.id}.${hand[2]}`, this.t).grip;
            }
        }
        if (Object.keys(palms).length) options.palms = palms;
        const hold = this.freeHands ? null : twoHandAt(exec, character.id, this.t);
        const held = hold ? heldOf(hold) : null;
        const turned = () => {
            const turns = {};
            for (const [key, turn] of Object.entries(this.freeHands ? {} : holdTurnsAt(exec, character.id, this.t, (end) => releaseRoom(this.compiled, character, end)))) {
                const frame = this.heldWorld(turn.held);
                if (frame) turns[key] = { object: frame, rotation_deg: turn.rotation_deg, weight: turn.weight };
            }
            if (Object.keys(turns).length) options.turns = turns;
        };
        if (hold && held) {
            options.fitTorso = input.seated <= 0;
            const offsets = this.holdOffsets(character, hold, held);
            const key = held.startsWith('part:') ? held : childNodeKey(this.compiled, held);
            const entry = key ? this.table.get(key) : null;
            const hand = entry ? /^hand:(CH\d+)\.(l|r)$/.exec(entry.parent) : null;
            const primary = hand && hand[1] === character.id ? hand[2] : null;
            if (primary) {
                const first = solveCharacter({ dims: input.dims, root: input.root, targets: out, lookAt: input.lookAt }, { fitTorso: options.fitTorso, ...(options.feet ? { feet: options.feet, keepPelvis: options.keepPelvis === true } : {}) });
                this.provisional.set(`hand:${character.id}.${primary}`, new THREE.Matrix4().fromArray(first.hand_frames[primary]));
            }
            const frame = this.heldWorld(held);
            turned();
            const placed = {};
            for (const side of ['l', 'r']) {
                if (side === primary || !offsets[`hand_${side}`]) continue;
                placed[`hand_${side}`] = offsets[`hand_${side}`];
            }
            if (frame && Object.keys(placed).length) {
                options.twoHand = { object: frame, offsets: placed, point: 'wrist', max_drift_m: toleranceOf(exec.tolerances, hold.tolerance || 'two_hand_hold').max_drift_m };
                return { options, targets: out, hold: hold.id ?? hold.at };
            }
        } else {
            turned();
        }
        return Object.keys(options).length ? { options, targets: out, hold: null } : null;
    }

    /**
     * @return {object}
     */
    vehicle() {
        if (!this._vehicle) this._vehicle = vehicleFrame(this.compiled, this.t);
        return this._vehicle;
    }

    /**
     * True when `ref`'s parent chain reaches node `key`.
     * @param {string} ref
     * @param {string} key
     * @return {boolean}
     */
    chainHas(ref, key) {
        let current = ref;
        const seen = new Set();
        while (current && !seen.has(current)) {
            if (current === key) return true;
            seen.add(current);
            if (current.startsWith('hand:')) {
                current = null;
            } else {
                const entry = this.table.get(current);
                current = entry ? entry.parent : null;
            }
        }
        return false;
    }

    /**
     * True when the node's chain ends at the vehicle through parts only.
     * @param {string} key
     * @return {boolean}
     */
    onVehicle(key) {
        let current = key;
        const seen = new Set();
        while (current && current.startsWith('part:') && !seen.has(current)) {
            seen.add(current);
            const entry = this.table.get(current);
            if (!entry) return false;
            current = entry.parent;
        }
        return current === 'vehicle';
    }

    /**
     * Steering angle (degrees, clamped by the steering joint).
     * @return {{value:number, clamped:boolean}}
     */
    steer() {
        if (this.jointMemo.has('__steer')) return this.jointMemo.get('__steer');
        const steering = this.compiled.steering;
        let value = 0;
        let result = { value: 0, clamped: false };
        if (steering) {
            const resolved = steering.resolved;
            const track = resolved ? this.compiled.tracks.get(`joint:${resolved.part_id}.${resolved.joint.id}|value`) : null;
            if (track) value = interpolateSorted(track.keys, this.t, track.interpolation);
            else if (this.compiled.vehicle.steerKeys.length) value = interpolateSorted(this.compiled.vehicle.steerKeys, this.t, 'linear');
            result = resolved ? clampJoint(resolved.joint, value) : { value, clamped: false };
        }
        this.jointMemo.set('__steer', result);
        return result;
    }

    /**
     * Value of one joint at t.
     * @param {string} partId
     * @param {object} joint
     * @return {{value:number, clamped:boolean, source:string}}
     */
    jointValue(partId, joint) {
        const key = `${partId}.${joint.id}`;
        if (this.jointMemo.has(key)) return this.jointMemo.get(key);
        const track = this.compiled.tracks.get(`joint:${key}|value`);
        let result;
        if (track) {
            result = { ...clampJoint(joint, interpolateSorted(track.keys, this.t, track.interpolation)), source: 'track' };
        } else if (joint.role === 'steer') {
            result = { ...this.steer(), source: 'steer' };
        } else {
            result = { value: 0, clamped: false, source: 'rest' };
        }
        this.jointMemo.set(key, result);
        return result;
    }

    /**
     * Rolling angle (degrees) of a wheel entry from the vehicle distance.
     * @param {object} wheel
     * @return {number}
     */
    wheelAngle(wheel) {
        return wheelAngleDeg(this.vehicle().distance_m, wheel.rolling_radius_m);
    }

    /**
     * Part-local delta of a part's joints at t (steering, wheel spin, travel, kickstand, other).
     * @param {string} partId
     * @return {THREE.Matrix4}
     */
    localDelta(partId) {
        const memoKey = `delta:${partId}`;
        if (this.memo.has(memoKey)) return this.memo.get(memoKey);
        const part = this.compiled.parts.get(partId);
        const key = `part:${partId}`;
        const onVehicle = this.onVehicle(key);
        let delta = new THREE.Matrix4();
        const steering = this.compiled.steering;
        if (steering && onVehicle && steering.part_ids.has(partId)) {
            const parent = this.table.get(key);
            const nested = parent && parent.parent.startsWith('part:') && [...steering.part_ids].some((id) => id !== partId && this.chainHas(parent.parent, `part:${id}`));
            if (!nested) {
                const steer = this.steer().value;
                if (steer) delta = rotationAboutAxis(steering.axis_point, steering.axis_dir, steer);
            }
        }
        for (const joint of part.joints) {
            if (steering && steering.resolved && steering.resolved.part_id === partId && steering.resolved.joint.id === joint.id) continue;
            if (joint.role === 'steer') continue;
            if (joint.role === 'wheel_spin') {
                const track = this.compiled.tracks.get(`joint:${partId}.${joint.id}|value`);
                if (track) {
                    delta = delta.clone().multiply(jointDeltaMatrix(joint, this.jointValue(partId, joint).value));
                    continue;
                }
                if (!onVehicle) continue;
                const wheel = this.compiled.wheels.find((w) => w.resolved && w.resolved.part_id === partId && w.resolved.joint.id === joint.id)
                    || (this.compiled.extraSpins.find((s) => s.part_id === partId && s.joint.id === joint.id) || {}).wheel;
                if (!wheel) continue;
                const spin = wheelSpinDelta(wheel.axle, joint.axis, this.wheelAngle(wheel));
                delta = delta.clone().multiply(spin.matrix);
                continue;
            }
            const value = this.jointValue(partId, joint).value;
            if (value) delta = delta.clone().multiply(jointDeltaMatrix(joint, value));
        }
        const jointless = onVehicle ? this.compiled.wheels.find((w) => w.part_id === partId && !w.resolved) : null;
        if (jointless) delta = delta.clone().multiply(wheelSpinDelta(jointless.axle, [1, 0, 0], this.wheelAngle(jointless)).matrix);
        const followed = onVehicle && !part.joints.some((j) => j.role === 'wheel_spin') ? this.compiled.followers.get(partId) : null;
        if (followed) {
            const spin = wheelSpinDelta(followed.axle, [1, 0, 0], this.wheelAngle(followed)).matrix;
            delta = delta.clone().multiply(spin);
            if (part.still) this.memo.set(`still:${partId}`, part.restInv.clone().multiply(spin.clone().invert()).multiply(part.rest));
        }
        const local = part.restInv.clone().multiply(delta).multiply(part.rest);
        this.memo.set(memoKey, local);
        return local;
    }

    /**
     * World matrix of a node ("part:", "object:", "tool:"), null when the node does not exist yet.
     * @param {string} key
     * @return {THREE.Matrix4|null}
     */
    nodeWorld(key) {
        if (this.memo.has(key)) return this.memo.get(key);
        const entry = this.table.get(key);
        if (!entry) {
            if (key.startsWith('object:')) {
                const object = this.compiled.objects.get(key.slice(7));
                return object ? this.objectPlacement(key.slice(7)).clone() : null;
            }
            return null;
        }
        const worn = this.compiled.exec && key.startsWith('tool:') ? wornSlotOf(this.compiled.exec, key, this.t) : null;
        if (worn && this.compiled.characters.has(worn.character) && !this.busy.has(`character:${worn.character}`)) {
            const pose = this.character(worn.character);
            const world = wearFrame(pose.bones, worn.slot, pose.height_m);
            this.memo.set(key, world);
            return world;
        }
        if (!this.busy.has(key)) {
            let current = entry.parent;
            const seen = new Set();
            while (current && !seen.has(current)) {
                seen.add(current);
                const hand = /^hand:(CH\d+)\.[lr]$/.exec(current);
                if (hand) {
                    if (this.compiled.characters.has(hand[1]) && !this.busy.has(`character:${hand[1]}`)) this.character(hand[1]);
                    break;
                }
                const next = this.table.get(current);
                current = next ? next.parent : null;
            }
            if (this.memo.has(key)) return this.memo.get(key);
        }
        if (this.busy.has(key)) {
            this.warnings.push(`cycle at ${key}`);
            return new THREE.Matrix4();
        }
        this.busy.add(key);
        let world = this.frame(entry.parent).clone().multiply(this.local(key, entry));
        if (key.startsWith('part:')) world = world.multiply(this.localDelta(key.slice(5)));
        this.busy.delete(key);
        this.memo.set(key, world);
        return world;
    }

    /**
     * Transform of a node in the frame of its parent at t: the one of the attachment table, with the position and the
     * rotation a part track gives inside the span of that attachment. The keys of the span start from the transform of the
     * table (an implied key at the start of the span) and the last one holds to its end.
     * @param {string} key node key
     * @param {{parent:string, L:THREE.Matrix4, since:number, until:number}} entry
     * @return {THREE.Matrix4}
     */
    local(key, entry) {
        const exec = this.compiled.exec;
        if (exec && (key.startsWith('tool:') || key.startsWith('object:'))) {
            const span = { since: entry.since ?? 0, until: entry.until ?? Infinity };
            const moved = mechanismValue(exec, `${key}.position`, this.t, span);
            const turned = mechanismValue(exec, `${key}.heading_deg`, this.t, span);
            const rotation = mechanismValue(exec, `${key}.rotation_deg`, this.t, span);
            if (moved !== undefined || turned !== undefined || rotation !== undefined) {
                const position = new THREE.Vector3();
                const quaternion = new THREE.Quaternion();
                const scale = new THREE.Vector3();
                entry.L.decompose(position, quaternion, scale);
                if (Array.isArray(moved) && moved.length === 3) position.fromArray(moved);
                if (Array.isArray(rotation) && rotation.length === 3) quaternion.setFromEuler(new THREE.Euler(...rotation.map((angle) => angle * Math.PI / 180), 'XYZ'));
                if (typeof turned === 'number') quaternion.premultiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), (turned * Math.PI) / 180));
                return new THREE.Matrix4().compose(position, quaternion, scale);
            }
        }
        const tracks = key.startsWith('part:') ? this.compiled.partTracks.get(key.slice(5)) : null;
        if (!tracks) return entry.L;
        const position = new THREE.Vector3();
        const quaternion = new THREE.Quaternion();
        const scale = new THREE.Vector3();
        entry.L.decompose(position, quaternion, scale);
        const since = Number.isFinite(entry.since) ? entry.since : 0;
        const inSpan = (track, start) => {
            const keys = track.keys.filter((item) => item.t_ms >= since && item.t_ms < entry.until);
            if (keys.length === 0) return null;
            if (keys[0].t_ms > since) keys.unshift({ t_ms: since, value: start });
            return interpolateSorted(keys, this.t, track.interpolation);
        };
        if (tracks.position) {
            const value = inSpan(tracks.position, position.toArray());
            if (value) position.fromArray(value);
        }
        if (tracks.rotation_deg) {
            const euler = new THREE.Euler().setFromQuaternion(quaternion, 'XYZ');
            const value = inSpan(tracks.rotation_deg, [euler.x, euler.y, euler.z].map((r) => (r * 180) / Math.PI));
            if (value) quaternion.setFromEuler(new THREE.Euler((value[0] * Math.PI) / 180, (value[1] * Math.PI) / 180, (value[2] * Math.PI) / 180, 'XYZ'));
        }
        return new THREE.Matrix4().compose(position, quaternion, scale);
    }

    /**
     * World frame of a parent reference.
     * @param {string} ref
     * @return {THREE.Matrix4}
     */
    frame(ref) {
        if (ref === 'vehicle') return this.vehicle().matrix;
        if (ref === 'world') return new THREE.Matrix4();
        const hand = /^hand:(CH\d+)\.(l|r)$/.exec(ref);
        if (hand) {
            if (!this.compiled.characters.has(hand[1])) return new THREE.Matrix4();
            if (this.busy.has(`character:${hand[1]}`) && this.provisional.has(ref)) return this.provisional.get(ref).clone();
            const pose = this.character(hand[1]);
            return new THREE.Matrix4().fromArray(pose.hand_frames[hand[2]]);
        }
        if (this.compiled.exec && ref.startsWith('object:')) return this.carrierWorld(ref) || new THREE.Matrix4();
        return this.nodeWorld(ref) || new THREE.Matrix4();
    }

    /**
     * World position of an anchor "Pnn.<id>" or the top centre of an object "OBnn" / "object:OBnn".
     * @param {string} ref
     * @return {number[]|null}
     */
    anchorWorld(ref) {
        const value = String(ref || '').replace(/^part:/, '');
        const objectId = value.replace(/^object:/, '');
        if (this.compiled.objects.has(objectId)) {
            const object = this.compiled.objects.get(objectId);
            const world = (this.compiled.exec ? this.carrierWorld(`object:${objectId}`) : this.nodeWorld(`object:${objectId}`)) || object.placement;
            return new THREE.Vector3(0, object.size[1], 0).applyMatrix4(world).toArray();
        }
        const dot = value.indexOf('.');
        if (dot < 0) return null;
        const part = this.compiled.parts.get(value.slice(0, dot));
        if (!part) return null;
        const anchor = part.anchors.get(value.slice(dot + 1));
        if (!anchor) return null;
        const world = this.nodeWorld(`part:${part.id}`);
        if (!world) return null;
        return anchor.local.clone().applyMatrix4(world).toArray();
    }

    /**
     * World normal of an anchor (null when the anchor has none).
     * @param {string} ref
     * @return {number[]|null}
     */
    anchorNormal(ref) {
        const value = String(ref || '').replace(/^part:/, '');
        const dot = value.indexOf('.');
        if (dot < 0) return null;
        const part = this.compiled.parts.get(value.slice(0, dot));
        const anchor = part ? part.anchors.get(value.slice(dot + 1)) : null;
        if (!anchor || !anchor.normalLocal) return null;
        const world = this.nodeWorld(`part:${part.id}`);
        return anchor.normalLocal.clone().applyMatrix3(new THREE.Matrix3().setFromMatrix4(world)).normalize().toArray();
    }

    /**
     * Items held by a hand now.
     * @param {string} characterId
     * @param {'l'|'r'} side
     * @return {string[]}
     */
    held(characterId, side) {
        const ref = `hand:${characterId}.${side}`;
        const list = [];
        for (const [key, entry] of this.table) if (entry.parent === ref) list.push(key);
        return list;
    }

    /**
     * Hand position that brings a held part to its rest pose on the vehicle.
     * @param {string} characterId
     * @param {'l'|'r'} side
     * @param {string} partKey
     * @return {number[]|null}
     */
    placeOnVehicleTarget(characterId, side, partKey) {
        const part = this.compiled.parts.get(partKey.slice(5));
        const entry = this.table.get(partKey);
        if (!part || !entry || entry.parent !== `hand:${characterId}.${side}`) return null;
        const rest = this.vehicle().matrix.clone().multiply(part.rest);
        const hand = rest.multiply(this.localDelta(part.id).clone().invert()).multiply(this.local(partKey, entry).clone().invert());
        return position(hand);
    }

    /**
     * Effector target of one contact, or null when the contact does not drive the effector now.
     * @param {object} character compiled character
     * @param {string} effector
     * @param {object} contact
     * @param {object} action
     * @return {number[]|null}
     */
    contactTarget(character, effector, contact, action) {
        const side = effector === 'hand_l' ? 'l' : (effector === 'hand_r' ? 'r' : null);
        const ref = String(contact.anchor || '');
        const held = side ? this.held(character.id, side) : [];
        const heldPart = held.find((key) => key.startsWith('part:')) || null;
        const holdsTool = held.some((key) => key.startsWith('tool:') || key.startsWith('object:'));
        const anchorPart = /^(?:part:)?(P\d+)\./.exec(ref);
        const placing = action.kind === 'place' || action.kind === 'attach';
        if (anchorPart && side && this.chainHas(`part:${anchorPart[1]}`, `hand:${character.id}.${side}`)) {
            return placing ? this.placeOnVehicleTarget(character.id, side, `part:${anchorPart[1]}`) : null;
        }
        if (anchorPart && heldPart && placing) return this.placeOnVehicleTarget(character.id, side, heldPart);
        const point = this.anchorWorld(ref);
        if (!point) return null;
        if (!anchorPart && heldPart && placing) {
            const hold = this.compiled.holds.find((h) => h.child === heldPart && h.character === character.id && h.side === side && h.start_ms <= this.t && this.t < h.end_ms);
            if (hold) return [point[0] + hold.bottomOffset[0], point[1] + hold.bottomOffset[1], point[2] + hold.bottomOffset[2]];
        }
        if (holdsTool && anchorPart) {
            const normal = this.anchorNormal(ref);
            if (normal) return [point[0] + normal[0] * 0.1, point[1] + normal[1] * 0.1, point[2] + normal[2] * 0.1];
        }
        return point;
    }

    /**
     * Pose of a character at t.
     * @param {string} id
     * @return {object}
     */
    character(id) {
        if (this.characterMemo.has(id)) return this.characterMemo.get(id);
        const character = this.compiled.characters.get(id);
        const busyKey = `character:${id}`;
        const guarded = this.busy.has(busyKey);
        this.busy.add(busyKey);
        const pose = this.solveCharacterPose(character, guarded);
        if (!guarded) {
            this.busy.delete(busyKey);
            for (const key of [...this.memo.keys()]) {
                if (!key.startsWith('delta:') && (this.chainHas(key, `hand:${id}.l`) || this.chainHas(key, `hand:${id}.r`))) this.memo.delete(key);
            }
        }
        this.characterMemo.set(id, pose);
        return pose;
    }

    /**
     * @param {object} character
     * @param {boolean} withoutContacts true inside a dependency cycle
     * @return {object}
     */
    solveCharacterPose(character, withoutContacts) {
        const compiled = this.compiled;
        const t = this.t;
        const dims = character.dims;
        const initial = character.initial;
        const support = workSupport(compiled.exec, character.id, t);
        const positionTrack = compiled.tracks.get(`character:${character.id}|position`);
        const headingTrack = compiled.tracks.get(`character:${character.id}|heading_deg`);
        const leavingSeat = support?.params.transition_out && t >= support.params.transition_out[0];
        const rootPosition = support && !leavingSeat && (!support.params.transition || t >= support.params.transition[1]) ? support.params.position : (positionTrack ? interpolateSorted(positionTrack.keys, t, positionTrack.interpolation) : (initial.position || [0, 0, 0]));
        const heading = support ? support.params.heading_deg : (headingTrack ? interpolateSorted(headingTrack.keys, t, headingTrack.interpolation) : (initial.heading_deg || 0));
        const walkDistance = positionTrack ? odometer(compiled, `character:${character.id}|position`, null, t) : 0;
        let seated = initial.pose === 'sit_vehicle' ? 1 : 0;
        let rideForced = false;
        for (const action of character.actions) {
            if (action.start_ms > t) break;
            if (action.kind === 'mount' || action.kind === 'dismount') {
                const target = action.kind === 'mount' ? 1 : 0;
                const span = seatSpan(compiled, action);
                seated = t >= span.end ? target : seated + (target - seated) * smoothstep(progress(t, span.start, span.end));
            }
            if ((action.kind === 'ride' || action.kind === 'start' || action.kind === 'stop') && t <= action.end_ms) rideForced = true;
        }
        if (rideForced) seated = Math.max(seated, 1);
        const basePose = initial.pose === 'sit_vehicle' || initial.pose === 'walk' ? 'stand' : (initial.pose || 'stand');
        const kindPose = {
            crouch_inspect: 'crouch', lift: 'carry', carry: 'carry', grasp: 'lean', place: 'lean', attach: 'lean', detach: 'lean',
            reach: 'lean', use_tool: 'lean', tap: 'lean', point: 'lean',
        };
        let actionPose = null;
        let actionWeight = 0;
        let lookObject = null;
        let lookWeight = 1;
        let poseTime = t;
        const activeActions = [];
        for (const action of character.actions) {
            const end = restUntil(compiled, character.id, action);
            const room = releaseRoom(compiled, character, end);
            if (action.start_ms > t || end + room < t) continue;
            if (action.end_ms >= t) activeActions.push(action);
            if (action.object) {
                lookObject = action.object;
                lookWeight = room > 0 ? 1 - smoothstep(progress(t, end, end + room)) : 1;
            }
            if (kindPose[action.kind]) {
                const edge = Math.min(POSE_BLEND_MS, (action.end_ms - action.start_ms) / 3);
                const binding = compiled.exec && compiled.exec.bindings.find((item) => item.step_id === action.id && item.actor === character.id);
                actionPose = kindPose[action.kind];
                const fromStart = action.start_ms === 0 ? (actionPose === 'crouch' ? crouchedFromStart(compiled, character.id, binding, t) : 1) : progress(t, action.start_ms, action.start_ms + edge);
                const toEnd = end >= compiled.duration_ms ? 1 : (room > 0 ? 1 - progress(t, end, end + room) : 1 - progress(t, end - edge, end));
                poseTime = room > 0 ? Math.min(t, end) : t;
                actionWeight = Math.min(fromStart, toEnd, workingPoseWeight(binding, positionTrack, t));
            }
        }
        const root = rootMatrix(rootPosition, heading);
        const animation = this.animations?.get(character.id);
        let targets = poseTargets(basePose, dims, root, { walk_distance_m: walkDistance });
        if (basePose === 'stand' && animation) targets = animation.sample('idle', t / 2000, dims, root) || targets;
        const atEase = targets;
        if (actionPose && actionWeight > 0) {
            const wrists = compiled.exec ? this.heldReachWrists(character, root, crouchWrists(compiled, character.id, poseTime)) : null;
            const crouchDepthNow = actionPose === 'crouch' && compiled.exec ? crouchDepth(dims, root, wrists) : 0;
            const leanDepthNow = actionPose === 'lean' && compiled.exec ? leanDepth(dims, root, wrists, restsHand(compiled, character.id, poseTime) ? 2 : 1) : 0;
            targets = blendPoseTargets(targets, poseTargets(actionPose, dims, root, { walk_distance_m: walkDistance, crouch_depth: crouchDepthNow, lean_depth: leanDepthNow }), smoothstep(actionWeight));
            for (const key of ['lean', 'crouch'].includes(actionPose) ? freeHands(compiled, character.id, poseTime) : []) {
                targets = { ...targets, [key]: actionPose === 'lean' ? atEase[key] : lerpValue(atEase[key], kneeHand(dims, root, key), smoothstep(actionWeight)) };
            }
        }
        let rootSpeed = 0;
        if (positionTrack) {
            const a = interpolateSorted(positionTrack.keys, t - ODOMETRY_STEP_MS, positionTrack.interpolation);
            const b = interpolateSorted(positionTrack.keys, t + ODOMETRY_STEP_MS, positionTrack.interpolation);
            rootSpeed = Math.hypot(b[0] - a[0], b[2] - a[2]) / ((2 * ODOMETRY_STEP_MS) / 1000);
        }
        const walking = smoothstep(clamp(rootSpeed / 0.4, 0, 1));
        if (walking > 0) {
            const walk = animation?.sample('walk', walkDistance / animation.stride(dims), dims, root)
                || poseTargets('walk', dims, root, { walk_distance_m: walkDistance });
            const crouched = actionPose === 'crouch' && compiled.exec ? smoothstep(actionWeight) : 0;
            targets = { ...targets, foot_l: lerpValue(targets.foot_l, walk.foot_l, walking), foot_r: lerpValue(targets.foot_r, walk.foot_r, walking), pelvis: lerpValue(targets.pelvis, walk.pelvis, walking * (1 - crouched)) };
            if (!actionPose) targets = { ...targets, hand_l: lerpValue(targets.hand_l, walk.hand_l, walking), hand_r: lerpValue(targets.hand_r, walk.hand_r, walking) };
        }
        const carry = poseTargets('carry', dims, root, {});
        if (support) {
            const seatedTargets = seatedWorkTargets(dims, root, support, t);
            let supportWeight = support.weight ?? 1;
            // Motion clips supply torso movement; the seat geometry and authored transition still place every contact.
            const transition = support.params.transition_out && t >= support.params.transition_out[0]
                ? ['stand_up', support.params.transition_out] : support.params.transition && t <= support.params.transition[1]
                    ? ['sit_down', support.params.transition] : null;
            const name = transition ? transition[0] : 'seated_work';
            const phase = transition ? progress(t, ...transition[1]) : t / 2000;
            const motion = animation?.sample(name, phase, dims, root);
            const reference = animation?.sample(name, 0, dims, root);
            if (motion && reference) {
                const end = transition ? animation.sample(name, 1, dims, root) : reference;
                const baseline = transition ? reference.pitch_deg + (end.pitch_deg - reference.pitch_deg) * smoothstep(phase) : reference.pitch_deg;
                seatedTargets.pitch_deg += motion.pitch_deg - baseline;
                const travel = end.pelvis[1] - reference.pelvis[1];
                if (transition && Math.abs(travel) > 1e-6) {
                    const amount = clamp((motion.pelvis[1] - reference.pelvis[1]) / travel, 0, 1);
                    supportWeight = name === 'sit_down' ? amount : 1 - amount;
                }
            }
            targets = blendPoseTargets(targets, seatedTargets, supportWeight);
        }
        let rootOut = rootPosition;
        let headingOut = heading;
        if (seated > 0 && compiled.rider.seat) {
            const point = compiled.rider.seat.startsWith('point:') ? this.execPoint(compiled.rider.seat) : this.anchorWorld(compiled.rider.seat);
            if (point) {
                const vehicle = this.vehicle();
                const grips = { l: compiled.rider.grips.l ? this.anchorWorld(compiled.rider.grips.l) : null, r: compiled.rider.grips.r ? this.anchorWorld(compiled.rider.grips.r) : null };
                const pegs = { l: compiled.rider.pegs.l ? this.anchorWorld(compiled.rider.pegs.l) : null, r: compiled.rider.pegs.r ? this.anchorWorld(compiled.rider.pegs.r) : null };
                let seat = point;
                let sit = poseTargets('sit_vehicle', dims, rootMatrix([seat[0], seat[1] - dims.hip_height, seat[2]], vehicle.heading_deg), { seat, grips, pegs });
                if (compiled.exec) {
                    const reach = seatedReach(dims, sit, vehicle.heading_deg, grips, seatRoom(this, compiled.rider.seat, point, vehicle.heading_deg, dims));
                    if (reach.shift_m > 0) {
                        const forward = rotateByHeading([0, 0, reach.shift_m], vehicle.heading_deg);
                        seat = [point[0] + forward[0], point[1] + forward[1], point[2] + forward[2]];
                        sit = poseTargets('sit_vehicle', dims, rootMatrix([seat[0], seat[1] - dims.hip_height, seat[2]], vehicle.heading_deg), { seat, grips, pegs });
                    }
                    sit.pitch_deg = reach.pitch_deg;
                }
                const w = smoothstep(seated);
                targets = blendPoseTargets(targets, sit, w);
                if (w > 0 && w < 1) targets.pelvis = [targets.pelvis[0], targets.pelvis[1] + 0.12 * dims.height * Math.sin(Math.PI * w), targets.pelvis[2]];
                rootOut = lerpValue(rootPosition, [seat[0], seat[1] - dims.hip_height, seat[2]], w);
                const seatTurn = (((vehicle.heading_deg - heading + 180) % 360) + 360) % 360 - 180;
                headingOut = heading + seatTurn * w;
            }
        }
        const blendedRoot = rootMatrix(rootOut, headingOut);
        const rootRotation = new THREE.Quaternion().setFromRotationMatrix(blendedRoot);
        const effectors = ['hand_l', 'hand_r', 'foot_l', 'foot_r'];
        const trackTarget = (effector) => {
            const track = compiled.tracks.get(`effector:${character.id}.${effector}|position`);
            if (effectorTrackAllowed(compiled, character.id, effector, 'position', t) && track && track.keys.length && t >= track.keys[0].t_ms && t <= track.keys[track.keys.length - 1].t_ms) {
                return interpolateSorted(track.keys, t, track.interpolation);
            }
            return null;
        };
        const releasedTarget = (effector, rest) => {
            const keys = compiled.tracks.get(`effector:${character.id}.${effector}|position`)?.keys;
            const last = keys && keys.length ? keys[keys.length - 1] : null;
            const room = last && last.t_ms < t ? releaseRoom(compiled, character, last.t_ms) : 0;
            return room > 0 && t < last.t_ms + room ? withdrawn(last.value, rest, (t - last.t_ms) / room) : null;
        };
        const released = {};
        for (const effector of effectors) {
            let target = targets[effector];
            const side = effector.endsWith('_l') ? 'l' : 'r';
            if (effector.startsWith('hand_')) {
                for (const hold of compiled.holds) {
                    if (hold.character !== character.id || hold.side !== side || hold.start_ms > t || t >= hold.end_ms) continue;
                    const held = new THREE.Vector3().fromArray(hold.rootRel).applyMatrix4(blendedRoot).toArray();
                    const rest = seated > 0 ? target : carry[effector];
                    target = lerpValue(held, rest, smoothstep((t - hold.start_ms) / HOLD_BLEND_MS));
                }
                released[effector] = releasedTarget(effector, target);
                target = trackTarget(effector) || released[effector] || target;
                this.provisional.set(`hand:${character.id}.${side}`, new THREE.Matrix4().compose(new THREE.Vector3().fromArray(target), rootRotation, new THREE.Vector3(1, 1, 1)));
            }
            targets = { ...targets, [effector]: target };
        }
        const contacts = [];
        if (!withoutContacts) {
            for (const effector of effectors) {
                let target = targets[effector];
                for (const action of character.actions) {
                    for (const contact of action.contacts) {
                        if (effectorName(contact.effector) !== effector) continue;
                        const w = contactWeight(t, contact, action);
                        if (w <= 0) continue;
                        const anchorTarget = this.contactTarget(character, effector, contact, action);
                        if (!anchorTarget) continue;
                        target = lerpValue(target, anchorTarget, w);
                        contacts.push({ action: action.id, effector, anchor: contact.anchor, weight: w, target: anchorTarget });
                    }
                }
                targets = { ...targets, [effector]: trackTarget(effector) || released[effector] || target };
            }
        }
        let lookAt = null;
        const headTrack = compiled.tracks.get(`effector:${character.id}.head|look_at`) || compiled.tracks.get(`effector:${character.id}.head|position`);
        if (effectorTrackAllowed(compiled, character.id, 'head', headTrack?.property || 'look_at', t) && headTrack && headTrack.keys.length && t >= headTrack.keys[0].t_ms && t <= headTrack.keys[headTrack.keys.length - 1].t_ms) {
            lookAt = interpolateSorted(headTrack.keys, t, headTrack.interpolation);
        } else if (lookObject && !withoutContacts) {
            lookAt = this.objectPoint(lookObject);
        }
        const extra = withoutContacts ? null : this.executionOptions(character, targets, { dims, root: blendedRoot, lookAt, seated: support ? (support.weight ?? 1) : seated });
        const pockets = this.handPockets(character);
        const solved = extra
            ? solveCharacter({ dims, root: blendedRoot, targets: extra.targets, lookAt, lookWeight }, pockets ? { ...(extra.options || {}), pockets } : extra.options)
            : solveCharacter({ dims, root: blendedRoot, targets, lookAt, lookWeight }, pockets ? { pockets } : undefined);
        if (extra && extra.hold && solved.two_hand) this.twoHandReports.set(extra.hold, solved.two_hand);
        let name = seated >= 1 ? 'sit_vehicle' : (actionPose && actionWeight > 0.5 ? actionPose : basePose);
        if (seated > 0 && seated < 1) name = 'mount';
        if (support?.params.persistent) name = (support.weight ?? 1) >= 1 ? 'sit_chair' : (support.weight > 0 ? 'seat_transition' : 'stand');
        return {
            position: rootOut,
            heading_deg: headingOut,
            pose: name,
            seated,
            ...(support ? { support_posture: { kind: support.params.posture, seat_height_m: support.params.seat_height_m, ground_position: support.params.position } } : {}),
            visible: stateValueAt(compiled, `character:${character.id}|visible`, t, true) === true,
            height_m: dims.height,
            bones: solved.bones,
            hand_frames: solved.hand_frames,
            joints: solved.joints,
            effectors: solved.effectors,
            ...(solved.palms ? { palms: solved.palms } : {}),
            reach: solved.reach,
            eye: solved.eye,
            forward: solved.forward,
            look_at: lookAt,
            actions: activeActions.map((a) => a.id),
            contacts,
            walk_distance_m: walkDistance,
        };
    }

    /**
     * World point of an action object: "Pnn" / "part:Pnn" (part centre), "OBnn" / "object:OBnn", "Pnn.<anchor>", "CHnn".
     * @param {string} ref
     * @return {number[]|null}
     */
    objectPoint(ref) {
        const value = String(ref || '');
        const partMatch = /^(?:part:)?(P\d+)$/.exec(value);
        if (partMatch && this.compiled.parts.has(partMatch[1])) {
            const world = this.nodeWorld(`part:${partMatch[1]}`);
            return world ? this.compiled.parts.get(partMatch[1]).centreLocal.clone().applyMatrix4(world).toArray() : null;
        }
        const objectId = value.replace(/^(object|tool):/, '');
        if (this.compiled.objects.has(objectId)) {
            const object = this.compiled.objects.get(objectId);
            const world = this.nodeWorld(`object:${objectId}`) || object.placement;
            return new THREE.Vector3(0, object.size[1] / 2, 0).applyMatrix4(world).toArray();
        }
        const characterMatch = /^character:(CH\d+)$/.exec(value);
        if (characterMatch && this.compiled.characters.has(characterMatch[1])) {
            return this.character(characterMatch[1]).bones.chest.slice(12, 15);
        }
        if (value === 'vehicle') {
            const box = vehicleRestBox(this.compiled);
            return new THREE.Vector3((box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2).applyMatrix4(this.vehicle().matrix).toArray();
        }
        return this.anchorWorld(value);
    }

    /**
     * Camera target / rig at this time: the target point, the heading, and the rig frame for pov.
     * vehicle: centre of the rest box, frame = vehicle space; part: centre of its extent, frame = part frame;
     * character: chest, frame = root (ground under the pelvis, heading), head = the head bone (what a point of view of
     * that character is taken from: a camera plan never reads the root under the feet for it); effector: its position,
     * frame = character root; object: centre of its box, frame = object frame; tool (a prop of the execution): centre
     * of its prop box where it is now (held, worn or set down), frame = its node, size = its box.
     * @param {string} ref
     * @return {{position:number[], heading_deg:number, frame:number[], head?:number[], size?:number[]}|null}
     */
    target(ref) {
        const value = String(ref || '');
        const vehicle = this.vehicle();
        if (value === 'vehicle') {
            return { position: this.objectPoint('vehicle'), heading_deg: vehicle.heading_deg, frame: vehicle.matrix.toArray() };
        }
        const characterMatch = /^(?:character:)?(CH\d+)$/.exec(value);
        if (characterMatch && this.compiled.characters.has(characterMatch[1])) {
            const pose = this.character(characterMatch[1]);
            return { position: pose.bones.chest.slice(12, 15), heading_deg: pose.heading_deg, frame: rootMatrix(pose.position, pose.heading_deg).toArray(), head: Array.from(pose.bones.head) };
        }
        const effectorMatch = /^effector:(CH\d+)\.(hand_l|hand_r|foot_l|foot_r|head)$/.exec(value);
        if (effectorMatch && this.compiled.characters.has(effectorMatch[1])) {
            const pose = this.character(effectorMatch[1]);
            return { position: pose.effectors[effectorMatch[2]], heading_deg: pose.heading_deg, frame: rootMatrix(pose.position, pose.heading_deg).toArray() };
        }
        const partMatch = /^(?:part:)?(P\d+)$/.exec(value);
        if (partMatch && this.compiled.parts.has(partMatch[1])) {
            const world = this.nodeWorld(`part:${partMatch[1]}`);
            return { position: this.objectPoint(value), heading_deg: vehicle.heading_deg, frame: world.toArray() };
        }
        const objectId = value.replace(/^object:/, '');
        if (this.compiled.objects.has(objectId)) {
            const world = this.nodeWorld(`object:${objectId}`) || this.compiled.objects.get(objectId).placement;
            return { position: this.objectPoint(value), heading_deg: this.compiled.objects.get(objectId).def.heading_deg || 0, frame: world.toArray() };
        }
        const tool = value.startsWith('tool:') && this.compiled.exec ? this.compiled.exec.resources.get(value) : null;
        const toolWorld = tool ? this.execFrame(value) : null;
        if (toolWorld) {
            const box = tool.box || { min: [0, 0, 0], max: [0, 0, 0] };
            const centre = new THREE.Vector3((box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2).applyMatrix4(toolWorld).toArray();
            const e = toolWorld.elements;
            return { position: centre, heading_deg: directionToAzimuth([e[8], 0, e[10]]), frame: toolWorld.toArray(), size: box.max.map((v, k) => v - box.min[k]) };
        }
        return null;
    }
}

/**
 * State of a part.
 * @param {EvalContext} ctx
 * @param {object} part
 * @return {object}
 */
function partState(ctx, part) {
    const compiled = ctx.compiled;
    const key = `part:${part.id}`;
    const initial = compiled.initialParts.get(part.id) || null;
    let visible = stateValueAt(compiled, `${key}|visible`, ctx.t, initial ? initial.visible !== false : true) === true;
    const variant = stateValueAt(compiled, `${key}|variant`, ctx.t, initial ? initial.variant ?? null : null);
    const variantDef = variant ? (part.def.variants || []).find((v) => v.state_id === variant) : null;
    if (variantDef && variantDef.visible === false) visible = false;
    const lit = stateValueAt(compiled, `${key}|light`, ctx.t, compiled.initialLights.get(part.id) === true) === true;
    const entry = ctx.table.get(key);
    const world = ctx.nodeWorld(key);
    const still = part.still ? ctx.memo.get(`still:${part.id}`) : null;
    return { parent: entry ? entry.parent : 'vehicle', visible, variant: variant ?? null, lit, world: world.toArray(), ...(still ? { still: still.toArray() } : {}) };
}

/**
 * The camera of a shot whose plan carries a compiled camera plan (plan.camera.plan, moto-3d-camera-plan-v1): the camera
 * after its effects, in the shape evaluateCamera() gives, read from the plan alone at any time.
 * @param {object} cameraPlan
 * @param {number} timeMs
 * @param {number} aspect
 * @return {{position:number[], look_at:number[], up:number[], roll_deg:number, focal_mm:number, focus_m:number|null, aperture:number|null, film_gauge_mm:number, fov_deg:number, active:string[], segment:string}}
 */
export function planCamera(cameraPlan, timeMs, aspect) {
    const state = cameraPlanStateAt(cameraPlan, timeMs);
    return {
        position: state.position,
        look_at: state.look_at,
        up: state.up,
        roll_deg: state.roll_deg,
        focal_mm: state.focal_mm,
        focus_m: state.focus_m,
        aperture: state.aperture,
        film_gauge_mm: state.film_gauge_mm,
        fov_deg: verticalFovDeg(state.focal_mm, state.film_gauge_mm, aspect),
        active: state.active,
        segment: state.segment,
    };
}

/**
 * Where the references a camera binds are at a time, as this runtime places them: the bindings Moto3DCameraCompiler
 * compiles a camera plan from. node "head" reads a character at its head (the point of view of a person), any other
 * node at the point a camera aims at; a location is the frame of the set. A semantic reference of a film shot is read
 * through what its registry says the runtime built for it (runtime): a tool or set object it names (ref), the union of
 * the boxes of its member parts carried to where they are at that time (parts: a feature), or the box the set solved
 * for it (box: a zone). A reference the runtime has no geometry for is null: it is reported missing, never replaced by
 * another point. A reference with a volume — a zone, a feature, a part, the vehicle, a set object, a tool — also gives
 * the box it fills in the world at that time (axis-aligned, around the shape where it then is), which the camera
 * compiler frames it by; a person and a location give none.
 * @param {number} timeMs
 * @param {object} model frozen Moto3DModel
 * @param {object} plan frozen Moto3DShotPlan
 * @param {object|null} execution
 * @param {{props?:object|null, characterAnimations?:object|null}} options
 * @param {{ref:string, node:string|null, runtime?:{ref?:string, parts?:string[], box?:{min:number[], max:number[]}}|null}[]} refs
 * @return {Object<string, {position:number[], heading_deg:number, forward:number[], radius_m:number|null, box?:{min:number[], max:number[]}}|null>}
 */
export function cameraBindingsAt(timeMs, model, plan, execution, options, refs) {
    const compiled = withAnimations(compileShot(model, plan, execution, execution && options ? options.props || null : null), options ? options.characterAnimations : null);
    const ctx = new EvalContext(compiled, Number(timeMs), null, options ? options.characterAnimations || null : null);
    const forwardOf = (elements) => new THREE.Vector3(elements[8], elements[9], elements[10]).normalize().toArray();
    const spread = (points) => {
        const min = [0, 1, 2].map((k) => Math.min(...points.map((p) => p[k])));
        const max = [0, 1, 2].map((k) => Math.max(...points.map((p) => p[k])));
        return { centre: min.map((v, k) => (v + max[k]) / 2), radius: Math.hypot(max[0] - min[0], max[1] - min[1], max[2] - min[2]) / 2, box: { min, max } };
    };
    const carried = (matrix, min, max) => spread(boxSamplePoints(min, max, 1).map((p) => new THREE.Vector3().fromArray(p).applyMatrix4(matrix).toArray())).box;
    const out = {};
    for (const { ref, node, runtime } of refs) {
        if (/^location:/.test(ref)) {
            out[ref] = { position: [0, 0, 0], heading_deg: 0, forward: [0, 0, 1], radius_m: null };
            continue;
        }
        const resolved = runtime && typeof runtime === 'object' ? runtime : null;
        if (resolved && resolved.box && Array.isArray(resolved.box.min) && Array.isArray(resolved.box.max)) {
            const { centre, radius, box } = spread([resolved.box.min, resolved.box.max]);
            out[ref] = { position: centre, heading_deg: 0, forward: [0, 0, 1], radius_m: radius, box };
            continue;
        }
        if (resolved && Array.isArray(resolved.parts)) {
            const points = [];
            for (const id of resolved.parts) {
                const member = compiled.parts.get(String(id).replace(/^part:/, ''));
                const world = member ? ctx.nodeWorld(`part:${member.id}`) : null;
                if (!world) {
                    points.length = 0;
                    break;
                }
                const carried = world.clone().multiply(member.restInv);
                for (const p of boxSamplePoints(member.boxVehicle.min, member.boxVehicle.max, 2)) points.push(new THREE.Vector3().fromArray(p).applyMatrix4(carried).toArray());
            }
            if (points.length === 0) {
                out[ref] = null;
                continue;
            }
            const { centre, radius, box } = spread(points);
            const vehicle = ctx.vehicle();
            out[ref] = { position: centre, heading_deg: vehicle.heading_deg, forward: forwardOf(vehicle.matrix.elements), radius_m: radius, box };
            continue;
        }
        const runtimeRef = resolved && typeof resolved.ref === 'string' ? resolved.ref : ref;
        const target = ctx.target(runtimeRef);
        if (!target || !Array.isArray(target.position)) {
            out[ref] = null;
            continue;
        }
        let position = target.position;
        let forward = forwardOf(target.frame);
        let radius = null;
        let box = null;
        const character = /^character:(CH\d+)$/.exec(runtimeRef);
        const part = /^part:(P\d+)$/.exec(runtimeRef);
        if (Array.isArray(target.size)) {
            radius = Math.hypot(target.size[0], target.size[1], target.size[2]) / 2;
            const tool = compiled.exec ? compiled.exec.resources.get(runtimeRef) : null;
            box = tool && tool.box ? carried(new THREE.Matrix4().fromArray(target.frame), tool.box.min, tool.box.max) : null;
        } else if (character) {
            const pose = ctx.character(character[1]);
            const height = Number.isFinite(pose.height_m) ? pose.height_m : 1.75;
            radius = height / 2;
            if (node === 'head' && target.head) {
                position = new THREE.Vector3(0, 0.065 * height, 0).applyMatrix4(new THREE.Matrix4().fromArray(target.head)).toArray();
                forward = forwardOf(target.head);
            }
        } else if (part && compiled.parts.has(part[1])) {
            const member = compiled.parts.get(part[1]);
            const rest = member.boxVehicle;
            radius = rest ? Math.hypot(rest.max[0] - rest.min[0], rest.max[1] - rest.min[1], rest.max[2] - rest.min[2]) / 2 : null;
            box = rest ? carried(new THREE.Matrix4().fromArray(target.frame).multiply(member.restInv), rest.min, rest.max) : null;
        } else if (runtimeRef === 'vehicle') {
            const rest = vehicleRestBox(compiled);
            radius = Math.hypot(rest.max[0] - rest.min[0], rest.max[1] - rest.min[1], rest.max[2] - rest.min[2]) / 2;
            box = carried(new THREE.Matrix4().fromArray(target.frame), rest.min, rest.max);
        } else {
            const object = compiled.objects.get(runtimeRef.replace(/^object:/, ''));
            radius = object ? Math.hypot(object.size[0], object.size[1], object.size[2]) / 2 : null;
            box = object ? carried(new THREE.Matrix4().fromArray(target.frame), [-object.size[0] / 2, 0, -object.size[2] / 2], [object.size[0] / 2, object.size[1], object.size[2] / 2]) : null;
        }
        out[ref] = { position, heading_deg: target.heading_deg, forward, radius_m: radius, ...(box ? { box } : {}) };
    }
    return out;
}

/**
 * Pure state of the shot at timeMs (a plan of null gives the model at rest). With an execution the state carries
 * `execution` (executionStateAt) and its tools a `worn` slot; without one `execution` is null and nothing else changes.
 * @param {number} timeMs
 * @param {object} model frozen Moto3DModel
 * @param {object|null} plan frozen Moto3DShotPlan
 * @param {object|null} execution frozen Moto3DExecution of that plan, null for a legacy run
 * @param {{props?:object|null}} options props = the prop catalogue of the run (joints of set components and props); read only with an execution
 * @return {object}
 */
export function stateAt(timeMs, model, plan, execution = null, options = {}) {
    const compiled = withAnimations(compileShot(model, plan, execution, execution && options ? options.props || null : null), options.characterAnimations);
    const t = Number(timeMs);
    const ctx = new EvalContext(compiled, t, null, options.characterAnimations || null);
    const vehicle = ctx.vehicle();
    const parts = {};
    for (const part of compiled.parts.values()) parts[part.id] = partState(ctx, part);
    const joints = {};
    for (const part of compiled.parts.values()) {
        for (const joint of part.joints) {
            let value;
            let clamped = false;
            if (joint.role === 'wheel_spin' && !compiled.tracks.has(`joint:${part.id}.${joint.id}|value`)) {
                const wheel = compiled.wheels.find((w) => w.resolved && w.resolved.part_id === part.id && w.resolved.joint.id === joint.id)
                    || (compiled.extraSpins.find((s) => s.part_id === part.id && s.joint.id === joint.id) || {}).wheel;
                value = wheel && ctx.onVehicle(`part:${part.id}`) ? wheelSpinDelta(wheel.axle, joint.axis, ctx.wheelAngle(wheel)).jointValueDeg : 0;
            } else {
                const result = ctx.jointValue(part.id, joint);
                value = result.value;
                clamped = result.clamped;
            }
            joints[`${part.id}.${joint.id}`] = { value, unit: joint.unit, role: joint.role, clamped };
        }
    }
    const wheels = {};
    for (const wheel of compiled.wheels) {
        const onVehicle = ctx.onVehicle(`part:${wheel.part_id}`);
        wheels[wheel.part_id] = { distance_m: onVehicle ? vehicle.distance_m : 0, angle_deg: onVehicle ? ctx.wheelAngle(wheel) : 0, rolling_radius_m: wheel.rolling_radius_m };
    }
    const characters = {};
    for (const id of compiled.characters.keys()) characters[id] = ctx.character(id);
    const objects = {};
    for (const [id, object] of compiled.objects) {
        objects[id] = { world: (ctx.nodeWorld(`object:${id}`) || object.placement).toArray(), moved: ctx.table.has(`object:${id}`), parent: ctx.table.has(`object:${id}`) ? ctx.table.get(`object:${id}`).parent : 'world' };
        if (compiled.exec && carrierOf(compiled.exec, `object:${id}`)) objects[id].carrier = (ctx.carrierWorld(`object:${id}`) || object.placement).toArray();
    }
    const tools = {};
    for (const [key, entry] of ctx.table) {
        if (!key.startsWith('tool:')) continue;
        tools[key.slice(5)] = { parent: entry.parent, world: ctx.nodeWorld(key).toArray(), visible: true };
        if (compiled.exec) {
            const worn = wornSlotOf(compiled.exec, key, t);
            tools[key.slice(5)].worn = worn ? `${worn.character}.${worn.slot}` : null;
            if (worn && worn.slot !== 'head') tools[key.slice(5)].visible = false;
        }
    }
    const attachments = [];
    const holding = {};
    for (const [key, entry] of ctx.table) {
        attachments.push({ child: key, parent: entry.parent });
        if (entry.parent.startsWith('hand:')) {
            const handKey = entry.parent.slice(5);
            (holding[handKey] = holding[handKey] || []).push(key);
        }
    }
    const resolverCache = new Map();
    const resolve = (ref, time) => {
        let context = resolverCache.get(time);
        if (!context) {
            context = time === t ? ctx : new EvalContext(compiled, time, null, options.characterAnimations || null);
            resolverCache.set(time, context);
        }
        return context.target(ref);
    };
    const camera = plan && plan.camera && plan.camera.plan ? planCamera(plan.camera.plan, t, compiled.camera.aspect) : evaluateCamera(compiled.camera, t, resolve);
    const lights = {};
    for (const id of compiled.lightParts) lights[id] = parts[id].lit;
    const activeActions = compiled.actions.filter((a) => a.start_ms <= t && t <= a.end_ms).map((a) => a.id);
    const contacts = [];
    for (const [id, pose] of Object.entries(characters)) for (const c of pose.contacts) contacts.push({ character: id, ...c });
    const state = {
        format: STATE_FORMAT,
        t_ms: t,
        mode: plan ? 'shot' : 'model',
        duration_ms: compiled.duration_ms,
        vehicle: {
            presentation: compiled.vehicle.presentation || 'physical',
            visible: (compiled.vehicle.presentation || 'physical') === 'physical',
            position: vehicle.position,
            heading_deg: vehicle.heading_deg,
            lean_deg: vehicle.lean_deg,
            distance_m: vehicle.distance_m,
            speed_mps: vehicle.speed_mps,
            steer_deg: ctx.steer().value,
            matrix: vehicle.matrix.toArray(),
        },
        parts,
        joints,
        wheels,
        characters,
        objects,
        tools,
        attachments,
        holding,
        camera,
        operating: { engine: vehicle.engine, lights, vibration_m: vehicle.vibration_m },
        lights: compiled.layout.lights,
        actions: activeActions,
        contacts,
        warnings: [...compiled.warnings, ...ctx.warnings],
    };
    state.execution = compiled.exec
        ? executionStateAt(compiled.exec, t, state, { feet: Object.fromEntries(ctx.footPoints), constraints: Object.fromEntries(ctx.twoHandReports) })
        : null;
    return state;
}

/**
 * World box of a composition target at a state (design extents carried by the part transforms).
 * @param {object} compiled
 * @param {object} state
 * @param {string} target
 * @return {Array<number[]>} sample points
 */
export function targetSamplePoints(compiled, state, target) {
    const pointsOfPart = (part) => {
        const world = new THREE.Matrix4().fromArray(state.parts[part.id].world).multiply(part.restInv);
        return boxSamplePoints(part.boxVehicle.min, part.boxVehicle.max, 2).map((p) => new THREE.Vector3().fromArray(p).applyMatrix4(world).toArray());
    };
    if (target === 'vehicle') {
        const points = [];
        for (const part of compiled.parts.values()) if (state.parts[part.id] && state.parts[part.id].visible) points.push(...pointsOfPart(part));
        return points;
    }
    const partMatch = /^part:(P\d+)$/.exec(target);
    if (partMatch && compiled.parts.has(partMatch[1])) return pointsOfPart(compiled.parts.get(partMatch[1]));
    const characterMatch = /^character:(CH\d+)$/.exec(target);
    if (characterMatch && state.characters[characterMatch[1]]) {
        const pose = state.characters[characterMatch[1]];
        const joints = Object.values(pose.joints);
        joints.push(pose.bones.head.slice(12, 15), pose.bones.pelvis.slice(12, 15));
        return joints;
    }
    const objectMatch = /^object:(.+)$/.exec(target);
    if (objectMatch && compiled.objects.has(objectMatch[1])) {
        const object = compiled.objects.get(objectMatch[1]);
        const world = new THREE.Matrix4().fromArray(state.objects[objectMatch[1]].world);
        const s = object.size;
        return boxSamplePoints([-s[0] / 2, 0, -s[2] / 2], [s[0] / 2, s[1], s[2] / 2], 2).map((p) => new THREE.Vector3().fromArray(p).applyMatrix4(world).toArray());
    }
    return [];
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
 * The wrist targets the execution keys for each hand of a person at a time (effector tracks active at t), the input of
 * crouchDepth() of character-rig.js; null for a hand no track drives then.
 * @param {object} compiled
 * @param {string} id CHnn
 * @param {number} t
 * @return {{l:number[]|null, r:number[]|null}}
 */
export function crouchWrists(compiled, id, t) {
    const at = (effector) => {
        const track = compiled.tracks.get(`effector:${id}.${effector}|position`);
        return effectorTrackAllowed(compiled, id, effector, 'position', t) && track && track.keys.length && t >= track.keys[0].t_ms && t <= track.keys[track.keys.length - 1].t_ms ? interpolateSorted(track.keys, t, track.interpolation) : null;
    };
    return { l: at('hand_l'), r: at('hand_r') };
}

/**
 * The end of the working pose of a plan action: the end of its step, or later while the persistent contact of the hand
 * its binding keeps on it holds (a rest_hand, or the rider of a ride_through that rolls on after the step: the hand
 * stays on its contact, Moto3DExecutionCheck::itemSpan).
 * @param {object} compiled
 * @param {string} actor
 * @param {object} action a plan action of the actor
 * @return {number}
 */
function restUntil(compiled, actor, action) {
    const binding = compiled.exec ? compiled.exec.bindings.find((item) => item.step_id === action.id && item.actor === actor) : null;
    if (!binding || !['rest_hand', 'ride_through'].includes(binding.behavior_id)) return action.end_ms;
    const held = (compiled.exec.constraints || []).filter((row) => row.binding_id === binding.binding_id && row.kind === 'contact' && row.params?.persistent === true);
    return Math.max(action.end_ms, ...held.map((row) => row.end_ms));
}

/**
 * @param {object} compiled
 * @param {string} id CHnn
 * @param {number} t
 * @return {boolean} whether the person has a palm laid on a surface then (a contact with the turn of the hand, rest_hand)
 */
function restsHand(compiled, id, t) {
    return (compiled.exec?.constraints || []).some((row) => row.kind === 'contact' && Array.isArray(row.params?.turn) && String(row.subject).startsWith(`${id}.hand_`) && row.start_ms <= t && t <= row.end_ms);
}

/**
 * The hand a person who works with the other one alone has nothing to do with: it stays at the side instead of reaching
 * out with the lean, into what the person leans over, and rests on the knee of a person who crouches instead of hanging
 * in the air before it. None for a plan before COUNTED_VERSIONS.
 * @param {object} compiled
 * @param {string} id CHnn
 * @param {number} t
 * @return {string[]}
 */
function freeHands(compiled, id, t) {
    if (!compiled.plan || !planHolds(compiled.plan, COUNTED_VERSIONS) || !compiled.exec) return [];
    const busy = (key) => compiled.tracks.has(`effector:${id}.${key}|position`) || (compiled.exec.hands.get(`${id}.${key}`) || []).length > 0;
    const working = ['hand_l', 'hand_r'].filter((key) => (compiled.exec.hands.get(`${id}.${key}`) || []).some((row) => row.start_ms <= t && t <= row.end_ms));
    return working.length === 1 ? ['hand_l', 'hand_r'].filter((key) => !busy(key)) : [];
}

/**
 * How long a person has to leave what ends at a time: RELEASE_MS, or what is left until the next action of the person or
 * the end of the shot. 0 when that is shorter than a pose takes to blend, or for a plan before COUNTED_VERSIONS: the
 * posture then leaves within its action and the hands go back at once, frame for frame as those plans were approved.
 * @param {object} compiled
 * @param {object} character compiled character
 * @param {number} end
 * @return {number} milliseconds
 */
function releaseRoom(compiled, character, end) {
    if (!compiled.plan || !planHolds(compiled.plan, COUNTED_VERSIONS) || end >= compiled.duration_ms) return 0;
    const room = Math.min(compiled.duration_ms, ...character.actions.filter((action) => action.start_ms >= end).map((action) => action.start_ms)) - end;
    return room >= POSE_BLEND_MS ? Math.min(RELEASE_MS, room) : 0;
}

/**
 * Where a hand is on its way back from what it worked on: a hand that goes down leaves level first and drops once it is
 * off the thing, one that goes up rises first, so it never takes the short way through what it let go of.
 * @param {number[]} from
 * @param {number[]} to
 * @param {number} share of the time that has passed, 0 to 1
 * @return {number[]}
 */
function withdrawn(from, to, share) {
    const first = smoothstep(share / WITHDRAW_SHARE);
    const then = smoothstep((share - 1 + WITHDRAW_SHARE) / WITHDRAW_SHARE);
    const [level, height] = to[1] < from[1] ? [first, then] : [then, first];
    return [from[0] + (to[0] - from[0]) * level, from[1] + (to[1] - from[1]) * height, from[2] + (to[2] - from[2]) * level];
}

/**
 * Presentation actors use binding-owned effectors. A previous point must not pull the wrist through an intervening
 * crouch/walk toward the next touch. Actors without the new behavior keep the existing track-range convention.
 * Crouch presentation lets the rig pose its hands; point/tap own only the selected hand.
 */
function effectorTrackAllowed(compiled, actor, effector, property, t) {
    const bindings = compiled.exec?.bindings || [];
    if (!bindings.some((b) => b.actor === actor && b.behavior_id === 'present_subject')) return true;
    const key = `effector:${actor}.${effector}.${property}`;
    return bindings.some((b) => {
        const atEnd = t === b.end_ms && b.end_ms === compiled.exec.duration_ms;
        if (b.actor !== actor || t < b.start_ms || t >= b.end_ms && !atEnd || !(b.writes || []).includes(key)) return false;
        if (b.behavior_id === 'present_subject' && effector.startsWith('hand_')) {
            return (b.parameters?.gesture || 'point') !== 'crouch_inspect' && effector === (b.parameters?.hand || 'hand_r');
        }
        return true;
    });
}

/** @var {number} the furthest a seated rider leans forward to reach the grips, in degrees of spine pitch */
export const SEATED_REACH_MAX_PITCH_DEG = 40;

/** @var {number} how far inside the length of the arm a seated rider's grips are held, in metres */
export const SEATED_REACH_SLACK_M = 0.002;

/** @var {number} the step a seated rider slides forward on the seat when leaning alone does not reach the grips, in metres */
export const SEATED_REACH_SLIDE_STEP_M = 0.01;

/**
 * How a seated rider whose hands hold the grips leans and where on the seat they sit: the pitch of the sit_vehicle
 * targets, raised a degree at a time (up to SEATED_REACH_MAX_PITCH_DEG) until both grips lie within the length of the
 * arm (upper + lower) from the shoulders, the shoulders placed as solveCharacter of character-rig.js places them (spine
 * turned by 0.4 of the pitch from spine_offset above the pelvis, the chest by the whole pitch, shoulder_rise up the
 * chest, shoulder_half_width aside); when no pitch reaches them from the seat point, the rider slides forward along the
 * heading of the vehicle a SEATED_REACH_SLIDE_STEP_M at a time, never past `roomM` (the seat ends there), and leans
 * again. The first pitch and slide that reach; else the ones that come closest (the gap is measured, never hidden);
 * the pitch of the targets and no slide when the grips are already in reach or not given. Pure.
 * @param {object} dims characterDimensions of the rider
 * @param {{pelvis:number[], pitch_deg:number}} sit poseTargets('sit_vehicle') of the rider
 * @param {number} headingDeg the heading of the vehicle (the rider faces it)
 * @param {{l:number[]|null, r:number[]|null}} grips world positions of the grips
 * @param {number} roomM how far forward the rider may slide on the seat, in metres
 * @return {{pitch_deg:number, shift_m:number, gap_m:number}} gap_m: how far the farther grip stays out of reach (0 when both reach)
 */
export function seatedReach(dims, sit, headingDeg, grips, roomM = 0) {
    const reach = dims.upper_arm + dims.lower_arm - SEATED_REACH_SLACK_M;
    const sides = [['l', 1], ['r', -1]].filter(([side]) => Array.isArray(grips[side]));
    const base = Number(sit.pitch_deg) || 0;
    if (sides.length === 0) return { pitch_deg: base, shift_m: 0, gap_m: 0 };
    const forward = rotateByHeading([0, 0, 1], headingDeg);
    const gap = (pitchDeg, shiftM) => Math.max(...sides.map(([side, sign]) => {
        const spine = (0.4 * pitchDeg * Math.PI) / 180;
        const chest = (pitchDeg * Math.PI) / 180;
        const local = [sign * dims.shoulder_half_width, dims.spine_offset + dims.spine_length * Math.cos(spine) + dims.shoulder_rise * Math.cos(chest), dims.spine_length * Math.sin(spine) + dims.shoulder_rise * Math.sin(chest)];
        const turned = rotateByHeading(local, headingDeg);
        const shoulder = [0, 1, 2].map((k) => sit.pelvis[k] + forward[k] * shiftM + turned[k]);
        const grip = grips[side];
        return Math.hypot(grip[0] - shoulder[0], grip[1] - shoulder[1], grip[2] - shoulder[2]) - reach;
    }));
    const steps = Math.max(0, Math.floor(Math.max(0, Number(roomM) || 0) / SEATED_REACH_SLIDE_STEP_M + 1e-9));
    let closest = null;
    for (let step = 0; step <= steps; step += 1) {
        const shift = step * SEATED_REACH_SLIDE_STEP_M;
        for (let pitch = base; pitch <= SEATED_REACH_MAX_PITCH_DEG; pitch += 1) {
            const missing = gap(pitch, shift);
            if (missing <= 0) return { pitch_deg: pitch, shift_m: shift, gap_m: 0 };
            if (closest === null || missing < closest.gap_m - 1e-9) closest = { pitch_deg: pitch, shift_m: shift, gap_m: missing };
        }
    }
    return closest ?? { pitch_deg: base, shift_m: 0, gap_m: 0 };
}

/**
 * How far forward a seated rider may slide from the seat point: to the front of the extent box of the part the seat
 * belongs to, less half the width of the hips (the pelvis stays on the seat), along the heading of the vehicle; 0 when
 * the seat names no part of the model.
 * @param {EvalContext} ctx
 * @param {string} seatRef the seat of the rider: a part anchor (Pnn.id) or an execution point on a part
 * @param {number[]} seat world position of the seat
 * @param {number} headingDeg the heading of the vehicle
 * @param {object} dims characterDimensions of the rider
 * @return {number}
 */
function seatRoom(ctx, seatRef, seat, headingDeg, dims) {
    const compiled = ctx.compiled;
    const frame = seatRef.startsWith('point:') ? String(compiled.exec?.points.get(seatRef)?.frame ?? '') : `part:${seatRef.split('.')[0]}`;
    const part = compiled.parts.get(frame.replace(/^part:/, ''));
    const world = part ? ctx.nodeWorld(`part:${part.id}`) : null;
    if (!part || !world) return 0;
    const box = part.boxVehicle;
    const front = new THREE.Vector3(box.center[0], box.center[1], box.max[2]).applyMatrix4(part.restInv).applyMatrix4(world).toArray();
    const forward = rotateByHeading([0, 0, 1], headingDeg);
    return Math.max(0, (front[0] - seat[0]) * forward[0] + (front[1] - seat[1]) * forward[1] + (front[2] - seat[2]) * forward[2] - dims.hip_half_width);
}

/**
 * The pose of a character as final_state can name it: seated on the vehicle, getting on or off it, crouched, or upright
 * (stand and walk).
 * @param {{seated:number, pose:string}} character state of a character
 * @return {'sit_vehicle'|'mount'|'crouch'|'upright'}
 */
function poseClass(character) {
    if (character.seated >= 1) return 'sit_vehicle';
    if (character.seated > 0) return 'mount';
    return character.pose === 'crouch' ? 'crouch' : 'upright';
}

/**
 * How far down a crouch that starts with the shot is: all the way from the first frame, as the shot opens in the middle of
 * the action, unless the plan shows that person standing on that frame (composition.required, a region of kind pose) and
 * the hands only reach the work later: then the person goes down while they approach it.
 * @param {object} compiled
 * @param {string} id the person
 * @param {object|null} binding compiled binding with segments
 * @param {number} t absolute milliseconds
 * @return {number}
 */
export function crouchedFromStart(compiled, id, binding, t) {
    const approach = binding && binding.segments ? binding.segments[0] : null;
    if (!approach || approach.stage !== 'approach' || approach.end_ms < POSE_BLEND_MS || !sourceWindows(compiled.plan)) return 1;
    const stands = ((compiled.plan.composition || {}).required || []).some((item) => item && item.region && item.region.kind === 'pose' && item.region.pose === 'stand'
        && item.runtime_ref === `character:${id}` && Number(item.from_ms) <= 0);
    return stands ? progress(t, 0, approach.end_ms) : 1;
}

/**
 * Fade a work pose out during an actual approach/travel and back in for contact at arrival. A stationary stage keeps
 * its pose; carrying never becomes a squat-walk merely because grasping or placing needs a crouch.
 * @param {object|null} binding compiled binding with segments
 * @param {object|null} track sorted root-position track
 * @param {number} t absolute milliseconds
 * @return {number}
 */
export function workingPoseWeight(binding, track, t) {
    if (!binding || !track || !track.keys || track.keys.length < 2) return 1;
    for (const segment of binding.segments || []) {
        if (!['approach', 'travel'].includes(segment.stage) || t < segment.start_ms || t > segment.end_ms) continue;
        const from = interpolateSorted(track.keys, segment.start_ms, track.interpolation);
        const to = interpolateSorted(track.keys, segment.end_ms, track.interpolation);
        if (Math.hypot(to[0] - from[0], to[2] - from[2]) < 0.01) continue;
        const edge = Math.min(POSE_BLEND_MS, (segment.end_ms - segment.start_ms) / 3);
        return Math.max(1 - progress(t, segment.start_ms, segment.start_ms + edge), progress(t, segment.end_ms - edge, segment.end_ms));
    }
    return 1;
}

/**
 * The part of a state that changes by steps, never by degrees: what a frame shows of each part apart from where it
 * stands (parent, variant, visible), the pose class of each character, the engine, the lights and what each hand holds.
 * It is what `final_state` is held to on the last rendered frame, and what the export records of that frame.
 * @param {object} state a result of stateAt
 * @return {{parts:Object<string, {parent:string, variant:string|null, visible:boolean}>, characters:Object<string, {pose:string}>, engine:string, lights:Object<string, boolean>, holding:Object<string, string[]>}}
 */
export function discreteState(state) {
    const parts = {};
    for (const [id, part] of Object.entries(state.parts)) parts[id] = { parent: part.parent, variant: part.variant, visible: part.visible };
    const characters = {};
    for (const [id, character] of Object.entries(state.characters)) characters[id] = { pose: poseClass(character) };
    return { parts, characters, engine: state.operating.engine, lights: { ...state.operating.lights }, holding: structuredClone(state.holding) };
}

/**
 * A vehicle that travels while a wheel of its model has no rig (`motion.wheel_unrigged`): the wheel would slide without
 * turning. The distance is the length of the line through the keys of the vehicle position track when the plan has
 * one (it replaces the path and the speed keys), else the metres its speed keys cover, stopped at the end of the path.
 * The error stands at that track, or at /vehicle_motion — the same rule, code and path as Moto3DShotPlanCheck::motion().
 * @param {object} model
 * @param {object} plan
 * @param {object} compiled
 * @return {Array<{code:string, path:string, message:string}>}
 */
function unriggedWheelErrors(model, plan, compiled) {
    const unrigged = unriggedWheels(model);
    if (unrigged.length === 0) return [];
    const v = compiled.vehicle;
    const track = compiled.tracks.get('vehicle|position');
    let travelled = 0;
    let at = '/vehicle_motion';
    if (track) {
        const keys = track.keys.filter((key) => Array.isArray(key.value) && key.value.length === 3);
        for (let i = 1; i < keys.length; i++) {
            travelled += Math.hypot(keys[i].value[0] - keys[i - 1].value[0], keys[i].value[1] - keys[i - 1].value[1], keys[i].value[2] - keys[i - 1].value[2]);
        }
        at = `/tracks/${plan.tracks.findIndex((item) => item.target === 'vehicle' && item.property === 'position')}`;
    } else {
        const ridden = distanceAt(v.speedKeys, compiled.duration_ms);
        travelled = v.curve ? Math.min(ridden, v.curveLength) : ridden;
    }
    if (!(travelled > WHEEL_ROLL_MIN_M)) return [];
    return [problem('motion.wheel_unrigged', at, `xe đi ${fixed(travelled, 3)} m nhưng bánh ${unrigged.join(', ')} của mô hình 3D không có trục quay (vehicle.wheels không ghi bánh này) nên trượt mà không lăn — thiết kế cần điểm axle đủ toạ độ và extent của bánh; dựng lại Mô hình Moto 3D rồi lập lại kế hoạch`, {
        target: 'vehicle', parts: unrigged, distance_m: travelled, t_ms: compiled.duration_ms,
    })];
}

/**
 * The camera frame 0 renders against `camera.start` (`camera.start_overridden`): a camera function that starts at 0 ms
 * or a camera track (it holds its first key from 0 ms on) can put the first frame elsewhere than the camera the plan
 * declares, and the approved height, distance, azimuth and elevation are held on `camera.start`. Compared: the position
 * (/camera/start/position), the direction from the camera to its look point (/camera/start/look_at) and the focal
 * length (/camera/start/focal_mm), within OPENING_TOLERANCE. The camera is the one stateAt(0) gives: functions and
 * tracks applied, exactly what the first frame of an export shows.
 * @param {object} model
 * @param {object} plan
 * @param {object} compiled
 * @return {Array<{code:string, path:string, message:string}>}
 */
function openingCameraErrors(model, plan, compiled) {
    const drivers = plan.camera && plan.camera.start ? openingDrivers(compiled.camera) : [];
    if (drivers.length === 0) return [];
    const errors = [];
    const declared = compiled.camera.start;
    const shown = stateAt(0, model, plan).camera;
    const by = drivers.join(', ');
    const fix = 'khung đầu phải đúng camera.start, nơi giữ các số camera đã duyệt — cho hàm/track đó mở đầu đúng tại camera.start, hoặc sửa camera.start';
    const show = (vector) => `[${vector.map((value) => Math.round(value * 1000) / 1000).join(', ')}]`;
    const overridden = (field, message, extra) => {
        errors.push(problem('camera.start_overridden', `/camera/start/${field}`, message, { target: 'camera', field, by: drivers, t_ms: 0, frame: 0, ...extra }));
    };
    const off = Math.hypot(shown.position[0] - declared.position[0], shown.position[1] - declared.position[1], shown.position[2] - declared.position[2]);
    if (off > OPENING_TOLERANCE.position_m) {
        overridden('position', `khung 0 dựng camera ở ${show(shown.position)} (do ${by} tác động từ 0 ms), camera.start ghi ${show(declared.position)} — lệch ${fixed(off, 3)} m (cho phép ${OPENING_TOLERANCE.position_m} m); ${fix}`, {
            expected: declared.position, actual: shown.position, distance_m: off,
        });
    }
    const wanted = new THREE.Vector3().fromArray(declared.look_at).sub(new THREE.Vector3().fromArray(declared.position));
    const view = new THREE.Vector3().fromArray(shown.look_at).sub(new THREE.Vector3().fromArray(shown.position));
    if (wanted.length() > OPENING_TOLERANCE.degenerate_m && view.length() > OPENING_TOLERANCE.degenerate_m) {
        const angle = (wanted.angleTo(view) * 180) / Math.PI;
        if (angle > OPENING_TOLERANCE.direction_deg) {
            overridden('look_at', `khung 0 camera nhìn lệch ${fixed(angle, 1)}° so với hướng từ camera.start.position tới camera.start.look_at (do ${by} tác động từ 0 ms; cho phép ${OPENING_TOLERANCE.direction_deg}°); ${fix}`, {
                expected: declared.look_at, actual: shown.look_at, angle_deg: angle,
            });
        }
    }
    if (Math.abs(shown.focal_mm - declared.focal_mm) > OPENING_TOLERANCE.focal_mm) {
        overridden('focal_mm', `khung 0 dựng với tiêu cự ${fixed(shown.focal_mm)} mm (do ${by} tác động từ 0 ms), camera.start ghi ${fixed(declared.focal_mm)} mm; ${fix}`, {
            expected: declared.focal_mm, actual: shown.focal_mm,
        });
    }
    return errors;
}

/**
 * What the executed plan does that the plan itself says otherwise (model and plan already valid under the contract):
 * the vehicle path shorter than the distance its speed keys travel, a vehicle that travels on a model with a wheel that
 * has no rig (unriggedWheelErrors), a first frame rendered from another camera than `camera.start`
 * (openingCameraErrors), and `final_state` against stateAt(duration_ms) — the
 * state at exactly the duration, which is never a frame. A part is compared in the frame of the parent final_state names:
 * parent, variant, visible, then position (0.01 m) and rotation (1 degree) when final_state gives them or the parent is
 * the vehicle or a part (left out there = the rest pose). A character is compared by pose, and by position (0.05 m) and
 * heading (5 degrees) unless it sits on the vehicle, where the seat places it.
 * The discrete part of final_state (parent, variant, visible, pose) is also held to the state of the last frame, frame
 * count - 1: what final_state names and the instant of the duration reaches must already be in the frames. Such an error
 * carries the time of that frame as `t_ms` and its index as `frame`.
 * @param {object} model
 * @param {object} plan
 * @return {Array<{code:string, path:string, message:string}>}
 */
function executionErrors(model, plan) {
    const compiled = compilePlan(model, plan);
    const duration = compiled.duration_ms;
    const errors = [];
    const v = compiled.vehicle;
    if (v.curve && !compiled.tracks.has('vehicle|position')) {
        const needed = distanceAt(v.speedKeys, duration);
        if (needed > v.curveLength + FINAL_TOLERANCE.path_m) {
            let low = 0;
            let high = duration;
            for (let k = 0; k < 40; k++) {
                const middle = (low + high) / 2;
                if (distanceAt(v.speedKeys, middle) < v.curveLength) low = middle; else high = middle;
            }
            errors.push(problem('motion.path_too_short', '/vehicle_motion', `đường đi dài ${fixed(v.curveLength)} m nhưng tốc độ cần ${fixed(needed)} m: xe tới cuối đường lúc ${Math.round(high)} ms rồi đứng yên, bánh ngừng quay`, {
                target: 'vehicle', path_length_m: v.curveLength, needed_m: needed, stops_at_ms: high, t_ms: duration,
            }));
        }
    }
    errors.push(...unriggedWheelErrors(model, plan, compiled), ...openingCameraErrors(model, plan, compiled));
    const state = stateAt(duration, model, plan);
    const ctx = new EvalContext(compiled, duration);
    const lastMs = compiled.last_frame_ms;
    const frame = Math.max(0, frameCount(duration, compiled.fps) - 1);
    const lastFrame = stateAt(lastMs, model, plan);
    const shown = discreteState(lastFrame);
    const onLastFrame = `ở khung cuối (khung ${frame}, ${fixed(lastMs, 0)} ms)`;
    const mismatch = (path, target, field, expected, actual, message, extra = {}) => {
        errors.push(problem('state.final_mismatch', path, message, { target, field, expected, actual, t_ms: duration, ...extra }));
    };
    ((plan.final_state && plan.final_state.parts) || []).forEach((entry, index) => {
        const part = compiled.parts.get(entry.part_id);
        const actual = state.parts[entry.part_id];
        if (!part || !actual) return;
        const at = `/final_state/parts/${index}`;
        const target = `part:${part.id}`;
        const parent = normalizeParent(entry.parent);
        const variant = entry.variant ?? null;
        const seen = shown.parts[entry.part_id];
        if (actual.variant !== variant) {
            mismatch(`${at}/variant`, target, 'variant', variant, actual.variant, `final_state ghi part ${part.id} ở biến thể ${JSON.stringify(variant)} nhưng lúc ${duration} ms nó ở ${JSON.stringify(actual.variant)} — cần một track variant`);
        } else if (seen.variant !== variant) {
            mismatch(`${at}/variant`, target, 'variant', variant, seen.variant, `final_state ghi part ${part.id} ở biến thể ${JSON.stringify(variant)} nhưng ${onLastFrame} nó còn ở ${JSON.stringify(seen.variant)} — biến thể cuối phải có từ khung cuối`, { t_ms: lastMs, frame });
        }
        if (actual.visible !== entry.visible) {
            mismatch(`${at}/visible`, target, 'visible', entry.visible, actual.visible, `final_state ghi part ${part.id} ${entry.visible ? 'hiện' : 'ẩn'} nhưng lúc ${duration} ms nó ${actual.visible ? 'hiện' : 'ẩn'} — cần một track visible`);
        } else if (seen.visible !== entry.visible) {
            mismatch(`${at}/visible`, target, 'visible', entry.visible, seen.visible, `final_state ghi part ${part.id} ${entry.visible ? 'hiện' : 'ẩn'} nhưng ${onLastFrame} nó còn ${seen.visible ? 'hiện' : 'ẩn'} — trạng thái cuối phải có từ khung cuối`, { t_ms: lastMs, frame });
        }
        if (actual.parent !== parent) {
            errors.push(problem('state.final_parent', `${at}/parent`, `final_state ghi part ${part.id} ở ${JSON.stringify(parent)} nhưng lúc ${duration} ms nó đang ở ${JSON.stringify(actual.parent)}`, {
                target, expected: parent, actual: actual.parent, t_ms: duration,
            }));
            return;
        }
        if (seen.parent !== parent) {
            errors.push(problem('state.final_parent', `${at}/parent`, `final_state ghi part ${part.id} ở ${JSON.stringify(parent)} nhưng ${onLastFrame} nó còn ở ${JSON.stringify(seen.parent)} — lần gắn/tháo cuối phải có từ khung cuối`, {
                target, expected: parent, actual: seen.parent, t_ms: lastMs, frame,
            }));
        }
        const mounted = parent === 'vehicle' || parent.startsWith('part:');
        if (!entry.position && !entry.rotation_deg && !mounted) return;
        const expected = ctx.frame(parent).clone().multiply(defaultLocal(compiled, part, parent, entry, ctx.vehicle().matrix)).multiply(ctx.localDelta(part.id));
        const world = new THREE.Matrix4().fromArray(actual.world);
        const places = [new THREE.Vector3(), new THREE.Vector3()];
        const turns = [new THREE.Quaternion(), new THREE.Quaternion()];
        expected.decompose(places[0], turns[0], new THREE.Vector3());
        world.decompose(places[1], turns[1], new THREE.Vector3());
        const distance = places[0].distanceTo(places[1]);
        if ((entry.position || mounted) && distance > FINAL_TOLERANCE.position_m) {
            mismatch(`${at}/position`, target, 'position', places[0].toArray(), places[1].toArray(), `final_state đặt part ${part.id} lệch ${fixed(distance, 3)} m so với vị trí thực thi lúc ${duration} ms (cho phép ${FINAL_TOLERANCE.position_m} m)${entry.position ? '' : ' — bỏ trống position nghĩa là tư thế lắp chuẩn'}`, { distance_m: distance });
        }
        const angle = (turns[0].angleTo(turns[1]) * 180) / Math.PI;
        if ((entry.rotation_deg || mounted) && angle > FINAL_TOLERANCE.rotation_deg) {
            mismatch(`${at}/rotation_deg`, target, 'rotation', entry.rotation_deg || null, null, `final_state xoay part ${part.id} lệch ${fixed(angle, 1)}° so với hướng thực thi lúc ${duration} ms (cho phép ${FINAL_TOLERANCE.rotation_deg}°)${entry.rotation_deg ? '' : ' — bỏ trống rotation_deg nghĩa là tư thế lắp chuẩn'}`, { angle_deg: angle });
        }
    });
    ((plan.final_state && plan.final_state.characters) || []).forEach((entry, index) => {
        const actual = state.characters[entry.id];
        const at = `/final_state/characters/${index}`;
        const target = `character:${entry.id}`;
        if (!actual) {
            errors.push(problem('ref.character_unknown', `${at}/id`, `người ${entry.id} không có trong initial_state.characters`, { target, t_ms: duration }));
            return;
        }
        const executed = poseClass(actual);
        const wanted = entry.pose === 'sit_vehicle' || entry.pose === 'crouch' ? entry.pose : 'upright';
        if (executed !== wanted) {
            mismatch(`${at}/pose`, target, 'character.pose', entry.pose, actual.pose, `final_state ghi ${entry.id} ở tư thế ${entry.pose} nhưng lúc ${duration} ms người này ở tư thế ${actual.pose}`);
        } else if (shown.characters[entry.id].pose !== wanted) {
            const seen = lastFrame.characters[entry.id].pose;
            mismatch(`${at}/pose`, target, 'character.pose', entry.pose, seen, `final_state ghi ${entry.id} ở tư thế ${entry.pose} nhưng ${onLastFrame} người này còn ở tư thế ${seen} — tư thế cuối phải có từ khung cuối`, { t_ms: lastMs, frame });
        }
        if (executed === 'sit_vehicle' || wanted === 'sit_vehicle') return;
        const distance = Math.hypot(actual.position[0] - entry.position[0], actual.position[1] - entry.position[1], actual.position[2] - entry.position[2]);
        if (distance > FINAL_TOLERANCE.character_position_m) {
            mismatch(`${at}/position`, target, 'character.position', entry.position, actual.position, `final_state đặt ${entry.id} lệch ${fixed(distance, 3)} m so với vị trí thực thi lúc ${duration} ms (cho phép ${FINAL_TOLERANCE.character_position_m} m)`, { distance_m: distance });
        }
        const turn = Math.abs(((((actual.heading_deg - entry.heading_deg) % 360) + 540) % 360) - 180);
        if (turn > FINAL_TOLERANCE.character_heading_deg) {
            mismatch(`${at}/heading_deg`, target, 'character.heading', entry.heading_deg, actual.heading_deg, `final_state quay ${entry.id} lệch ${fixed(turn, 1)}° so với hướng thực thi lúc ${duration} ms (cho phép ${FINAL_TOLERANCE.character_heading_deg}°)`, { angle_deg: turn });
        }
    });
    return errors;
}

/**
 * Every reason a plan may not be exported: the problems of the contract and a part of the model whose mesh cannot be
 * built (model, then plan; nothing is evaluated while there is one — inputProblems), else what the executed plan
 * contradicts (`motion.path_too_short`, `motion.wheel_unrigged`, `camera.start_overridden`, `state.final_mismatch`).
 * @param {object} model
 * @param {object} plan
 * @param {{catalog?:object|null, catalogSha256?:string|null}} options the environment catalogue, when the page has it
 * @return {Array<{code:string, path:string, message:string}>}
 */
export function planErrors(model, plan, options = {}) {
    const invalid = inputProblems(model, plan, options);
    return invalid.length > 0 ? invalid : executionErrors(model, plan);
}

/**
 * Measurable checks over the whole shot: composition of required targets, camera inside the vehicle / objects,
 * contacts reached at their time, clamped joints, unreachable effectors (`issues`: facts, no wording checks), and the
 * `errors` that refuse an export (planErrors). A plan with a contract problem, or on a model with a part whose mesh
 * cannot be built, is not evaluated: `valid` is false and `errors` lists the problems.
 * @param {object} model
 * @param {object} plan
 * @param {{stepMs?:number, contactToleranceM?:number, catalog?:object|null, catalogSha256?:string|null}} options
 * @return {{valid:boolean, frame_count:number, issues:Array<object>, composition:Array<object>, errors:Array<object>}}
 */
export function checkPlan(model, plan, options = {}) {
    const invalid = inputProblems(model, plan, options);
    if (invalid.length > 0) return { valid: false, frame_count: 0, issues: [], composition: [], errors: invalid };
    const compiled = compilePlan(model, plan);
    const fps = compiled.fps;
    const count = frameCount(compiled.duration_ms, fps);
    const aspect = plan.output && plan.output.width ? plan.output.width / plan.output.height : 9 / 16;
    const safe = (plan.composition && plan.composition.safe_area) || { x: 0, y: 0, w: 1, h: 1 };
    const tolerance = options.contactToleranceM ?? 0.05;
    const issues = [];
    const composition = ((plan.composition && plan.composition.required) || [])
        .filter((r) => !sourceWindows(plan) || (r.scope === 'whole' && typeof r.runtime_ref === 'string'))
        .map((r) => (sourceWindows(plan)
            ? { ...r, target: r.runtime_ref, from_ms: frameTimeMs(r.from_frame, fps), to_ms: frameTimeMs(r.to_frame_exclusive - 1, fps), source_target: r.target, min_seen: 1, worst_ms: null }
            : { ...r, min_seen: 1, worst_ms: null }));
    const step = options.stepMs ? Math.max(1, Math.round((options.stepMs * fps) / 1000)) : 1;
    const clamps = new Set();
    for (let n = 0; n < count; n += step) {
        const t = frameTimeMs(n, fps);
        const state = stateAt(t, model, plan);
        for (const item of composition) {
            if (t < item.from_ms || t > item.to_ms) continue;
            const points = targetSamplePoints(compiled, state, item.target);
            const seen = visibleFraction(points, state.camera, aspect, safe).fraction;
            if (seen < item.min_seen) { item.min_seen = seen; item.worst_ms = t; }
        }
        const cam = state.camera.position;
        for (const part of compiled.parts.values()) {
            if (!state.parts[part.id].visible || !state.vehicle.visible) continue;
            const local = new THREE.Vector3().fromArray(cam).applyMatrix4(new THREE.Matrix4().fromArray(state.parts[part.id].world).multiply(part.restInv).invert());
            const b = part.boxVehicle;
            if (local.x > b.min[0] && local.x < b.max[0] && local.y > b.min[1] && local.y < b.max[1] && local.z > b.min[2] && local.z < b.max[2]) {
                issues.push({ kind: 'camera_inside', target: `part:${part.id}`, t_ms: t });
            }
        }
        for (const [id, object] of compiled.objects) {
            const local = new THREE.Vector3().fromArray(cam).applyMatrix4(new THREE.Matrix4().fromArray(state.objects[id].world).invert());
            const s = object.size;
            if (Math.abs(local.x) < s[0] / 2 && local.y > 0 && local.y < s[1] && Math.abs(local.z) < s[2] / 2) issues.push({ kind: 'camera_inside', target: `object:${id}`, t_ms: t });
        }
        for (const [id, pose] of Object.entries(state.characters)) {
            if (!pose.visible) continue;
            const points = [...Object.values(pose.joints), pose.bones.head.slice(12, 15), pose.bones.chest.slice(12, 15), pose.bones.pelvis.slice(12, 15)];
            if (points.some((p) => Math.hypot(p[0] - cam[0], p[1] - cam[1], p[2] - cam[2]) < 0.15)) issues.push({ kind: 'camera_inside', target: `character:${id}`, t_ms: t });
        }
        for (const [key, joint] of Object.entries(state.joints)) {
            if (joint.clamped && !clamps.has(key)) { clamps.add(key); issues.push({ kind: 'joint_limit', target: `joint:${key}`, t_ms: t }); }
        }
    }
    for (const action of compiled.actions) {
        if (!compiled.characters.has(action.actor)) continue;
        for (const contact of action.contacts) {
            const state = stateAt(contact.t_ms, model, plan);
            const pose = state.characters[action.actor];
            const effector = effectorName(contact.effector);
            const reached = pose.effectors[effector];
            const hit = pose.contacts.find((c) => c.action === action.id && c.effector === effector && c.anchor === contact.anchor);
            if (!hit) {
                issues.push({ kind: 'contact_unresolved', target: `${action.actor}.${effector}`, anchor: contact.anchor, t_ms: contact.t_ms });
                continue;
            }
            const distance = Math.hypot(reached[0] - hit.target[0], reached[1] - hit.target[1], reached[2] - hit.target[2]);
            if (distance > tolerance) issues.push({ kind: 'contact_missed', target: `${action.actor}.${effector}`, anchor: contact.anchor, t_ms: contact.t_ms, distance_m: distance });
        }
    }
    for (const item of composition) {
        if (item.min_seen < item.min_visible) issues.push({ kind: 'composition', target: item.target, t_ms: item.worst_ms, visible: item.min_seen, min_visible: item.min_visible });
    }
    return { valid: true, frame_count: count, issues, composition, errors: executionErrors(model, plan) };
}

/**
 * Every exported frame of a shot with an execution held to the execution checks of its state (executionProblemsAt at
 * t = n × 1000 / fps), and every expected result counted on the exported frames of its window inside its step: fewer
 * frames showing it than its min_frames (and than `result.min_frames` of the tolerances) is `execution.result_not_visible`.
 * `problems` keeps the first frame of each code and path; `samples` every frame that has a problem.
 * @param {object} model
 * @param {object} plan
 * @param {object} execution
 * @param {{props?:object|null, tolerances?:object|null}} options
 * @return {{ok:boolean, frame_count:number, problems:Array<object>, samples:Array<{frame:number, t_ms:number, problems:Array<object>}>, results:Object<string, {frames:number, shown:number, needed:number}>}}
 */
export function executionFrameReport(model, plan, execution, options = {}) {
    const tolerances = options.tolerances || null;
    const exec = compileExecution(model, plan, execution, { props: options.props || null, tolerances });
    const fps = exec.fps;
    const count = frameCount(exec.duration_ms, fps);
    const windows = exec.results.map((row) => ({ row, frames: new Set(resultFrames(exec, row)), shown: 0 }));
    const postures = { stand: 'upright', crouch: 'crouch', sit_vehicle: 'sit_vehicle' };
    const poses = (sourceWindows(plan) && plan.composition && Array.isArray(plan.composition.required) ? plan.composition.required : [])
        .map((item, index) => ({ item, index }))
        .filter(({ item }) => item && item.scope === 'pose' && item.region && item.region.kind === 'pose' && postures[item.region.pose] && /^character:CH\d+$/.test(String(item.runtime_ref)))
        .map(({ item, index }) => ({ item, index, id: String(item.runtime_ref).slice(10), want: postures[item.region.pose], from: Number(item.from_frame), to: Number(item.to_frame_exclusive), shown: 0, seen: [] }));
    const samples = [];
    const problems = [];
    const seen = new Set();
    for (let n = 0; n < count; n++) {
        const t = frameTimeMs(n, fps);
        const state = stateAt(t, model, plan, execution, { props: options.props || null });
        const found = executionProblemsAt(exec, state, t, tolerances);
        if (found.length) samples.push({ frame: n, t_ms: t, problems: found });
        for (const item of found) {
            const key = `${item.code}|${item.path}`;
            if (!seen.has(key)) {
                seen.add(key);
                problems.push(item);
            }
        }
        for (const window of windows) if (window.frames.has(n) && resultShown(exec, state, window.row, tolerances).ok) window.shown += 1;
        for (const pose of poses) {
            if (n < pose.from || n >= pose.to) continue;
            const character = state.characters ? state.characters[pose.id] : null;
            const shown = character ? poseClass(character) : null;
            if (shown === pose.want) pose.shown += 1;
            else pose.seen.push({ frame: n, pose: shown });
        }
    }
    for (const pose of poses) {
        const needed = Math.max(1, Number(pose.item.min_frames) || 0);
        if (pose.shown >= needed) continue;
        const mandatory = pose.item.mandatory === true;
        const first = pose.seen[0] || { frame: pose.from, pose: null };
        problems.push(runtimeProblem({
            code: 'execution.result_not_visible', severity: mandatory ? 'error' : 'warning', shot_id: exec.shot_id, actor: pose.id,
            t_ms: frameTimeMs(first.frame, fps), frame: first.frame, path: `/composition/required/${pose.index}`,
            requirement_id: String(pose.item.id), mandatory,
            expected: { pose: pose.item.region.pose, word: pose.item.region.word ?? null, min_frames: needed },
            actual: { frames_shown: pose.shown, frames_in_window: Math.max(0, pose.to - pose.from), pose: first.pose },
            message: `yêu cầu ${pose.item.id}: ${pose.item.runtime_ref} phải ${pose.item.region.pose === 'stand' ? 'đứng' : (pose.item.region.pose === 'crouch' ? 'ngồi xổm' : 'ngồi trên xe')} (nguồn ghi "${pose.item.region.word}") ở khung ${pose.from}${pose.to - pose.from > 1 ? `–${pose.to - 1}` : ''}, đang là ${first.pose === 'upright' ? 'đứng' : (first.pose ?? 'không có người')} — đạt ở ${pose.shown}/${needed} khung; không đổi tư thế của nguồn để giải bài toán`,
        }));
    }
    const results = {};
    const floor = toleranceOf(tolerances, 'result').min_frames || 1;
    for (const window of windows) {
        const row = window.row;
        const needed = sourceWindows(plan) ? (row.check === 'state+render' ? Math.max(1, Number(row.min_frames) || 0) : 1) : Math.max(Number(row.min_frames) || 0, floor);
        results[row.id] = { frames: window.frames.size, shown: window.shown, needed };
        if (window.shown >= needed) continue;
        const binding = exec.bindingById.get(row.binding_id) || null;
        problems.push(runtimeProblem({
            code: 'execution.result_not_visible', shot_id: exec.shot_id, step_id: binding ? binding.step_id : null, actor: binding ? binding.actor : null,
            event_ids: row.event_ids || [], binding_id: row.binding_id ?? null, t_ms: row.visible_from_ms, frame: null, path: row.at,
            expected: { min_frames: needed }, actual: { frames_shown: window.shown, frames_in_window: window.frames.size },
            message: `kết quả ${row.id} (${row.kind} ${row.subject}) chỉ thấy trong ${window.shown} khung xuất của step (cần ${needed}, cửa sổ có ${window.frames.size} khung)`,
        }));
    }
    return { ok: problems.length === 0, frame_count: count, problems, samples, results };
}

/**
 * Applies a state to built Three.js objects: { model (buildModel result), environment (buildEnvironment result)?,
 * characters: Map(id -> mannequin)?, tools: Map(id -> Object3D)?, camera: PerspectiveCamera?, aspect?, applyCharacterPose?
 * (called with the mannequin, its pose and the whole state, so a skinned person takes its grips and gloves from the
 * same state), execution (buildExecutionVisuals result)? }; a state with an execution also moves what the execution draws.
 * @param {object} scene
 * @param {object} state
 * @return {void}
 */
export function applyState(scene, state) {
    const model = scene.model;
    if (model) {
        model.root.visible = state.mode === 'model' || state.vehicle.visible;
        for (const [id, group] of model.parts) {
            const partState = state.parts[id];
            if (!partState) {
                group.visible = false;
                continue;
            }
            group.matrixAutoUpdate = false;
            group.matrix.fromArray(partState.world);
            group.matrixWorldNeedsUpdate = true;
            group.visible = partState.visible;
            if (model.holdStill) model.holdStill(id, partState.still || null);
            if (model.setVariant) model.setVariant(id, partState.variant);
            if (model.setLit) model.setLit(id, partState.lit === true);
        }
    }
    if (scene.environment && scene.environment.objects) {
        for (const [id, object] of scene.environment.objects) {
            const objectState = state.objects[id];
            if (!objectState) continue;
            object.matrixAutoUpdate = false;
            object.matrix.fromArray(objectState.world);
            object.matrixWorldNeedsUpdate = true;
        }
    }
    if (scene.characters && scene.applyCharacterPose) {
        for (const [id, mannequin] of scene.characters) scene.applyCharacterPose(mannequin, state.characters[id] || null, state);
    }
    if (scene.tools) {
        for (const [id, tool] of scene.tools) {
            const toolState = state.tools[id];
            tool.visible = Boolean(toolState) && toolState.visible !== false;
            if (!toolState) continue;
            tool.matrixAutoUpdate = false;
            tool.matrix.fromArray(toolState.world);
            tool.matrixWorldNeedsUpdate = true;
        }
    }
    if (state.execution && scene.execution) applyExecutionVisuals(scene, state);
    if (scene.camera && state.camera && scene.applyCameraState) {
        scene.applyCameraState(scene.camera, state.camera, scene.aspect || 9 / 16);
    }
}
