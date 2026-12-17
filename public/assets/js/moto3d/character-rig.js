import * as THREE from '../../vendor/three/three.module.js';
import { clamp, lerpValue, smoothstep } from './interpolation.js';
import { barPocket, buildHand, fingerTip, handKey, handPose, palmFrame, palmMatrix, setHandGlove, neutralGripPocket, skinMatrix } from './hand-rig.js';
import { heldHandRotation, heldHandRotationV1 } from './grip-fit.js';

/**
 * Code-built mannequin: skeleton (pelvis, spine, chest, neck, head, shoulders, upper/lower arms, hands, thighs, shins, feet),
 * proportions from a height, analytic two-bone IK for arms and legs, poses (stand, walk cycle by distance, crouch, lean,
 * carry, sit_vehicle), effector targets and look-at. Character frame: forward +Z, left +X, up +Y (same as the vehicle).
 * A held item follows `hand_frames` (wrist position, body heading), not the forearm, so it does not wobble with the arm.
 * The solver is pure math; `buildMannequin` / `applyCharacterPose` touch Three.js objects only.
 * Options of `solveCharacter` (all optional; without them the result is the one of the plain solver): locked feet,
 * palm placements, a two-hand hold of one object frame, finger poses (hand-rig.js). `buildMannequin({hands: true})`
 * builds hands with fingers; `wearItem` / `setGloves` put gear on the head and hand slots.
 */

/** @var {string[]} */
export const WEAR_SLOTS = Object.freeze(['head', 'hand_l', 'hand_r']);

/** @var {number} share of the full leg length a locked foot may use, so the knee keeps a bend */
export const LOCK_REACH = 0.995;

/** @var {number} deepest pelvis drop (units of the height) that keeps a locked foot reachable */
export const LOCK_MAX_DROP = 0.25;

/** @var {number} */
export const DEFAULT_MAX_DRIFT_M = 0.01;

/** @var {number} centre of the head sphere above the head joint (units of the height) */
const HEAD_CENTRE = 0.065;

/** @var {number} */
const PLACE_ITERATIONS = 16;

/** @var {number} */
const DEG = Math.PI / 180;

/** @var {string[]} */
export const BONES = ['pelvis', 'spine', 'chest', 'neck', 'head', 'shoulder_l', 'shoulder_r', 'upper_arm_l', 'upper_arm_r',
    'lower_arm_l', 'lower_arm_r', 'hand_l', 'hand_r', 'thigh_l', 'thigh_r', 'shin_l', 'shin_r', 'foot_l', 'foot_r'];

/** @var {string[]} */
export const EFFECTORS = ['hand_l', 'hand_r', 'foot_l', 'foot_r', 'head'];

/** @var {number} */
export const DEFAULT_HEIGHT_M = 1.75;

/**
 * Segment lengths and offsets (metres) from a standing height.
 * @param {number} heightM
 * @return {object}
 */
export function characterDimensions(heightM = DEFAULT_HEIGHT_M) {
    const h = heightM > 0.5 && heightM < 2.6 ? heightM : DEFAULT_HEIGHT_M;
    return {
        height: h,
        hip_height: 0.522 * h,
        hip_half_width: 0.05 * h,
        spine_offset: 0.05 * h,
        spine_length: 0.12 * h,
        chest_length: 0.125 * h,
        neck_length: 0.05 * h,
        head_radius: 0.062 * h,
        shoulder_half_width: 0.13 * h,
        shoulder_rise: 0.115 * h,
        upper_arm: 0.186 * h,
        lower_arm: 0.146 * h,
        hand: 0.08 * h,
        thigh: 0.245 * h,
        shin: 0.246 * h,
        ankle_height: 0.039 * h,
        foot_length: 0.14 * h,
        stride: 0.8 * h,
        eye_height: 0.935 * h,
    };
}

/**
 * Analytic two-bone IK. The middle joint bends toward `pole`; an unreachable target straightens the chain toward it.
 * @param {number[]} root
 * @param {number[]} target
 * @param {number} lengthA
 * @param {number} lengthB
 * @param {number[]} pole direction hint
 * @return {{mid:number[], end:number[], reached:boolean, error_m:number}}
 */
export function solveTwoBone(root, target, lengthA, lengthB, pole) {
    const r = new THREE.Vector3().fromArray(root);
    const t = new THREE.Vector3().fromArray(target);
    const toTarget = t.clone().sub(r);
    let distance = toTarget.length();
    const dir = distance > 1e-9 ? toTarget.clone().divideScalar(distance) : new THREE.Vector3(0, -1, 0);
    const maxReach = (lengthA + lengthB) * 0.9999;
    const minReach = Math.abs(lengthA - lengthB) + 1e-4;
    const error = Math.max(0, distance - (lengthA + lengthB));
    distance = clamp(distance, minReach, maxReach);
    const cosA = clamp((lengthA * lengthA + distance * distance - lengthB * lengthB) / (2 * lengthA * distance), -1, 1);
    const sinA = Math.sqrt(Math.max(0, 1 - cosA * cosA));
    const p = new THREE.Vector3().fromArray(pole);
    let bend = p.clone().sub(dir.clone().multiplyScalar(p.dot(dir)));
    if (bend.lengthSq() < 1e-12) {
        bend = Math.abs(dir.y) < 0.9 ? new THREE.Vector3(0, 1, 0).cross(dir) : new THREE.Vector3(1, 0, 0).cross(dir);
    }
    bend.normalize();
    const mid = r.clone().add(dir.clone().multiplyScalar(lengthA * cosA)).add(bend.multiplyScalar(lengthA * sinA));
    const end = r.clone().add(dir.clone().multiplyScalar(distance));
    return { mid: mid.toArray(), end: end.toArray(), reached: error < 1e-3, error_m: error };
}

/**
 * Root frame (ground point under the pelvis, facing heading).
 * @param {number[]} position
 * @param {number} headingDeg
 * @return {THREE.Matrix4}
 */
export function rootMatrix(position, headingDeg) {
    return new THREE.Matrix4().makeRotationY((headingDeg * Math.PI) / 180).setPosition(position[0], position[1], position[2]);
}

/**
 * @param {THREE.Matrix4} matrix
 * @param {number[]} local
 * @return {number[]}
 */
function toWorld(matrix, local) {
    return new THREE.Vector3(local[0], local[1], local[2]).applyMatrix4(matrix).toArray();
}

/** @var {{pelvis:number[], pitch_deg:number}} the crouch at depth 0: pelvis (units of the height, root frame) and spine pitch */
export const CROUCH = Object.freeze({ pelvis: Object.freeze([0, 0.3, -0.06]), pitch_deg: 32 });

/** @var {{pelvis:number[], pitch_deg:number}} the crouch at depth 1, a full squat: hips at a fifth of the height, chest pitched 45° */
export const DEEP_CROUCH = Object.freeze({ pelvis: Object.freeze([0, 0.2, -0.08]), pitch_deg: 45 });

/** @var {number} how far inside the length of the arm (upper + lower) a wrist target must lie for crouchDepth() */
export const CROUCH_REACH_SLACK_M = 0.001;

/** @var {{pelvis:number[], pitch_deg:number}} the standing lean at depth 0 (the lean of before): pelvis (units of the height, root frame) and spine pitch */
export const LEAN = Object.freeze({ pelvis: Object.freeze([0, 0.512, -0.03]), pitch_deg: 20 });

/** @var {{pelvis:number[], pitch_deg:number}} the lean at depth 1: a hip hinge of 55° standing, knees soft (pelvis 1.7 % of the height lower), hips back for balance, the feet where they stand */
export const DEEP_LEAN = Object.freeze({ pelvis: Object.freeze([0, 0.495, -0.06]), pitch_deg: 55 });

/** @var {{pelvis:number[], pitch_deg:number}} the lean at depth 2, only to lay a palm on a low surface: past DEEP_LEAN, the line from the hips to the shoulders about 45° off the vertical, knees soft, the feet where they stand (Moto3DBehaviorCompiler REST_POSE) */
export const DEEP_BEND = Object.freeze({ pelvis: Object.freeze([0, 0.48, -0.09]), pitch_deg: 75 });

/**
 * The shoulder joint of one side for pose targets, placed as solveCharacter places it (pelvis, spine at 0.4 of the
 * pitch, chest at the pitch, shoulder at shoulder_half_width and shoulder_rise of the chest), for a root with no locked foot.
 * @param {object} dims
 * @param {THREE.Matrix4} root
 * @param {{pelvis:number[], pitch_deg:number}} targets
 * @param {'l'|'r'} side
 * @return {number[]}
 */
function targetShoulder(dims, root, targets, side) {
    const rotation = new THREE.Quaternion().setFromRotationMatrix(root);
    const pitch = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), (targets.pitch_deg * Math.PI) / 180);
    const pelvis = new THREE.Matrix4().compose(new THREE.Vector3().fromArray(targets.pelvis), rotation, new THREE.Vector3(1, 1, 1));
    const spine = new THREE.Matrix4().compose(new THREE.Vector3(0, dims.spine_offset, 0).applyMatrix4(pelvis), rotation.clone().multiply(new THREE.Quaternion().slerpQuaternions(new THREE.Quaternion(), pitch, 0.4)), new THREE.Vector3(1, 1, 1));
    const chest = new THREE.Matrix4().compose(new THREE.Vector3(0, dims.spine_length, 0).applyMatrix4(spine), rotation.clone().multiply(pitch), new THREE.Vector3(1, 1, 1));
    return new THREE.Vector3((side === 'l' ? 1 : -1) * dims.shoulder_half_width, dims.shoulder_rise, 0).applyMatrix4(chest).toArray();
}

/**
 * The shoulder joint of one side of a lean at a depth (poseTargets('lean', …, {lean_depth})).
 * @param {object} dims characterDimensions()
 * @param {THREE.Matrix4} root
 * @param {number} depth 0 (lean of 20°) .. 1 (DEEP_LEAN) .. 2 (DEEP_BEND)
 * @param {'l'|'r'} side
 * @return {number[]}
 */
export function leanShoulder(dims, root, depth, side) {
    return targetShoulder(dims, root, poseTargets('lean', dims, root, { lean_depth: depth }), side);
}

/**
 * How deep a standing lean must hinge for its arms to reach the wrist targets given: 0 when the lean of 20° reaches
 * them all, else the smallest depth (bisection to 1e-4) at which every target lies within the arm length less
 * CROUCH_REACH_SLACK_M of its shoulder, the deepest given when not even that reaches (then a crouch is what reaches, if
 * anything).
 * Pure: the same targets give the same depth.
 * @param {object} dims characterDimensions()
 * @param {THREE.Matrix4} root
 * @param {{l?:number[]|null, r?:number[]|null}} wrists the wrist target of each hand a binding drives, null for a free hand
 * @param {1|2} [deepest] 2 for a person who lays a palm on a surface (DEEP_BEND), 1 (DEEP_LEAN) for any other work
 * @return {number}
 */
export function leanDepth(dims, root, wrists, deepest = 1) {
    const arm = dims.upper_arm + dims.lower_arm - CROUCH_REACH_SLACK_M;
    const given = ['l', 'r'].filter((side) => Array.isArray(wrists[side]));
    const reaches = (depth) => given.every((side) => new THREE.Vector3().fromArray(leanShoulder(dims, root, depth, side)).distanceTo(new THREE.Vector3().fromArray(wrists[side])) <= arm);
    if (given.length === 0 || reaches(0)) return 0;
    if (!reaches(1) && (deepest === 1 || !reaches(deepest))) return deepest;
    let low = reaches(1) ? 0 : 1;
    let high = low + 1;
    while (high - low > 1e-4) {
        const mid = (low + high) / 2;
        if (reaches(mid)) high = mid; else low = mid;
    }
    return high;
}

/**
 * The shoulder joint of one side of a crouch at a depth, as solveCharacter places it (pelvis, spine at 0.4 of the pitch,
 * chest at the pitch, shoulder at shoulder_half_width and shoulder_rise of the chest), for a root with no locked foot.
 * @param {object} dims characterDimensions()
 * @param {THREE.Matrix4} root
 * @param {number} depth 0 (crouch) .. 1 (full squat)
 * @param {'l'|'r'} side
 * @return {number[]}
 */
export function crouchShoulder(dims, root, depth, side) {
    const targets = poseTargets('crouch', dims, root, { crouch_depth: depth });
    const rotation = new THREE.Quaternion().setFromRotationMatrix(root);
    const pitch = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), (targets.pitch_deg * Math.PI) / 180);
    const pelvis = new THREE.Matrix4().compose(new THREE.Vector3().fromArray(targets.pelvis), rotation, new THREE.Vector3(1, 1, 1));
    const spine = new THREE.Matrix4().compose(new THREE.Vector3(0, dims.spine_offset, 0).applyMatrix4(pelvis), rotation.clone().multiply(new THREE.Quaternion().slerpQuaternions(new THREE.Quaternion(), pitch, 0.4)), new THREE.Vector3(1, 1, 1));
    const chest = new THREE.Matrix4().compose(new THREE.Vector3(0, dims.spine_length, 0).applyMatrix4(spine), rotation.clone().multiply(pitch), new THREE.Vector3(1, 1, 1));
    return new THREE.Vector3((side === 'l' ? 1 : -1) * dims.shoulder_half_width, dims.shoulder_rise, 0).applyMatrix4(chest).toArray();
}

/**
 * How deep a crouch must go for its arms to reach the wrist targets given: 0 when the crouch reaches them all, else the
 * smallest depth (bisection to 1e-4) at which every target lies within the arm length less CROUCH_REACH_SLACK_M of its
 * shoulder, 1 when not even the full squat reaches. Pure: the same targets give the same depth.
 * @param {object} dims characterDimensions()
 * @param {THREE.Matrix4} root
 * @param {{l?:number[]|null, r?:number[]|null}} wrists the wrist target of each hand a binding drives, null for a free hand
 * @return {number}
 */
export function crouchDepth(dims, root, wrists) {
    const arm = dims.upper_arm + dims.lower_arm - CROUCH_REACH_SLACK_M;
    const given = ['l', 'r'].filter((side) => Array.isArray(wrists[side]));
    const reaches = (depth) => given.every((side) => new THREE.Vector3().fromArray(crouchShoulder(dims, root, depth, side)).distanceTo(new THREE.Vector3().fromArray(wrists[side])) <= arm);
    if (given.length === 0 || reaches(0)) return 0;
    if (!reaches(1)) return 1;
    let low = 0;
    let high = 1;
    while (high - low > 1e-4) {
        const mid = (low + high) / 2;
        if (reaches(mid)) high = mid; else low = mid;
    }
    return high;
}

/**
 * Pose targets in world space: pelvis, spine pitch and the four limb effectors. `extras.crouch_depth` (0..1) lowers a
 * crouch toward DEEP_CROUCH; `extras.lean_depth` (0..2) hinges a standing lean from LEAN toward DEEP_LEAN and on to DEEP_BEND (feet kept).
 * @param {'stand'|'walk'|'crouch'|'lean'|'carry'|'sit_vehicle'|string} name
 * @param {object} dims
 * @param {THREE.Matrix4} root
 * @param {{walk_distance_m?:number, crouch_depth?:number, lean_depth?:number, seat?:number[]|null, grips?:{l:number[]|null, r:number[]|null}, pegs?:{l:number[]|null, r:number[]|null}}} extras
 * @return {{pelvis:number[], pitch_deg:number, hand_l:number[], hand_r:number[], foot_l:number[], foot_r:number[]}}
 */
export function poseTargets(name, dims, root, extras = {}) {
    const h = dims.height;
    const ankle = dims.ankle_height;
    if (name === 'crouch') {
        const depth = clamp(Number(extras.crouch_depth) || 0, 0, 1);
        const pelvis = lerpValue(CROUCH.pelvis, DEEP_CROUCH.pelvis, depth);
        const handY = 0.34 + (0.24 - 0.34) * depth;
        return {
            pelvis: toWorld(root, [pelvis[0] * h, pelvis[1] * h, pelvis[2] * h]), pitch_deg: CROUCH.pitch_deg + (DEEP_CROUCH.pitch_deg - CROUCH.pitch_deg) * depth,
            hand_l: toWorld(root, [0.12 * h, handY * h, 0.22 * h]), hand_r: toWorld(root, [-0.12 * h, handY * h, 0.22 * h]),
            foot_l: toWorld(root, [0.09 * h, ankle, 0.06 * h]), foot_r: toWorld(root, [-0.09 * h, ankle, 0.06 * h]),
        };
    }
    if (name === 'lean') {
        const depth = clamp(Number(extras.lean_depth) || 0, 0, 1);
        const past = clamp((Number(extras.lean_depth) || 0) - 1, 0, 1);
        if (depth > 0) {
            const pelvis = lerpValue(lerpValue([0, dims.hip_height / h - 0.01, LEAN.pelvis[2]], DEEP_LEAN.pelvis, depth), DEEP_BEND.pelvis, past);
            const handY = 0.55 + (0.47 - 0.55) * depth;
            const handZ = 0.25 + (0.36 - 0.25) * depth;
            return {
                pelvis: toWorld(root, [pelvis[0] * h, pelvis[1] * h, pelvis[2] * h]), pitch_deg: LEAN.pitch_deg + (DEEP_LEAN.pitch_deg - LEAN.pitch_deg) * depth + (DEEP_BEND.pitch_deg - DEEP_LEAN.pitch_deg) * past,
                hand_l: toWorld(root, [0.14 * h, handY * h, handZ * h]), hand_r: toWorld(root, [-0.14 * h, handY * h, handZ * h]),
                foot_l: toWorld(root, [0.07 * h, ankle, 0]), foot_r: toWorld(root, [-0.07 * h, ankle, 0]),
            };
        }
        return {
            pelvis: toWorld(root, [0, dims.hip_height - 0.01 * h, -0.03 * h]), pitch_deg: 20,
            hand_l: toWorld(root, [0.14 * h, 0.55 * h, 0.25 * h]), hand_r: toWorld(root, [-0.14 * h, 0.55 * h, 0.25 * h]),
            foot_l: toWorld(root, [0.07 * h, ankle, 0]), foot_r: toWorld(root, [-0.07 * h, ankle, 0]),
        };
    }
    if (name === 'carry') {
        return {
            pelvis: toWorld(root, [0, dims.hip_height, 0]), pitch_deg: 4,
            hand_l: toWorld(root, [0.12 * h, 0.6 * h, 0.2 * h]), hand_r: toWorld(root, [-0.12 * h, 0.6 * h, 0.2 * h]),
            foot_l: toWorld(root, [0.06 * h, ankle, 0]), foot_r: toWorld(root, [-0.06 * h, ankle, 0]),
        };
    }
    if (name === 'walk') {
        const phase = (2 * Math.PI * (extras.walk_distance_m || 0)) / dims.stride;
        const amplitude = dims.stride / 4;
        const footZ = (offset) => amplitude * Math.sin(phase + offset) * 0.5;
        const lift = (offset) => ankle + 0.05 * h * Math.max(0, Math.cos(phase + offset));
        return {
            pelvis: toWorld(root, [0, dims.hip_height - 0.012 * h + 0.012 * h * Math.abs(Math.cos(phase)), 0]), pitch_deg: 3,
            hand_l: toWorld(root, [0.16 * h, 0.47 * h, 0.03 * h - 0.08 * h * Math.sin(phase)]),
            hand_r: toWorld(root, [-0.16 * h, 0.47 * h, 0.03 * h + 0.08 * h * Math.sin(phase)]),
            foot_l: toWorld(root, [0.06 * h, lift(0), footZ(0)]),
            foot_r: toWorld(root, [-0.06 * h, lift(Math.PI), footZ(Math.PI)]),
        };
    }
    if (name === 'sit_vehicle' && extras.seat) {
        const seated = root.clone().setPosition(extras.seat[0], extras.seat[1] + 0.03 * h, extras.seat[2]);
        const pelvis = [extras.seat[0], extras.seat[1] + 0.05 * h, extras.seat[2]];
        const grips = extras.grips || {};
        const pegs = extras.pegs || {};
        return {
            pelvis, pitch_deg: 14,
            hand_l: grips.l || toWorld(seated, [0.18 * h, 0.3 * h, 0.35 * h]),
            hand_r: grips.r || toWorld(seated, [-0.18 * h, 0.3 * h, 0.35 * h]),
            foot_l: pegs.l || toWorld(seated, [0.14 * h, -0.3 * h, 0.2 * h]),
            foot_r: pegs.r || toWorld(seated, [-0.14 * h, -0.3 * h, 0.2 * h]),
        };
    }
    return {
        pelvis: toWorld(root, [0, dims.hip_height, 0]), pitch_deg: 2,
        hand_l: toWorld(root, [0.17 * h, 0.47 * h, 0.03 * h]), hand_r: toWorld(root, [-0.17 * h, 0.47 * h, 0.03 * h]),
        foot_l: toWorld(root, [0.06 * h, ankle, 0]), foot_r: toWorld(root, [-0.06 * h, ankle, 0]),
    };
}

/** @var {number[]} where the wrist of a hand that rests on the knee of its side is while the person crouches, in heights of the person in their own frame, for the left hand: the palm on top of the knee, which moves less than 0.025 of the height from CROUCH to DEEP_CROUCH */
export const KNEE_HAND = Object.freeze([0.1, 0.325, 0.115]);

/**
 * @param {object} dims
 * @param {THREE.Matrix4} root
 * @param {'hand_l'|'hand_r'} key
 * @return {number[]} the wrist of a hand that rests on the knee of a person who crouches there (KNEE_HAND)
 */
export function kneeHand(dims, root, key) {
    return toWorld(root, [(key === 'hand_l' ? 1 : -1) * KNEE_HAND[0] * dims.height, KNEE_HAND[1] * dims.height, KNEE_HAND[2] * dims.height]);
}

/**
 * Linear blend of two pose target sets.
 * @param {object} a
 * @param {object} b
 * @param {number} w weight of b
 * @return {object}
 */
export function blendPoseTargets(a, b, w) {
    if (w <= 0) return a;
    if (w >= 1) return b;
    const out = {};
    for (const key of Object.keys(a)) out[key] = lerpValue(a[key], b[key], w);
    return out;
}

/**
 * Orthonormal frame whose -Y runs along `direction` and whose Z leans toward `forward`.
 * @param {THREE.Vector3} origin
 * @param {THREE.Vector3} direction
 * @param {THREE.Vector3} forward
 * @return {THREE.Matrix4}
 */
function limbFrame(origin, direction, forward) {
    const y = direction.clone().normalize().negate();
    let x = new THREE.Vector3().crossVectors(y, forward);
    if (x.lengthSq() < 1e-10) x = new THREE.Vector3().crossVectors(y, new THREE.Vector3(0, 0, 1));
    if (x.lengthSq() < 1e-10) x = new THREE.Vector3(1, 0, 0);
    x.normalize();
    const z = new THREE.Vector3().crossVectors(x, y).normalize();
    return new THREE.Matrix4().makeBasis(x, y, z).setPosition(origin);
}

/**
 * The rotation of a hand that follows the forearm with the palm toward the body: limbFrame() of an arm that hangs, but
 * rolled by the left of the body, so it does not turn over where the forearm passes the level.
 * @param {THREE.Vector3} direction the forearm, from the elbow to the wrist
 * @param {THREE.Vector3} left the left of the body
 * @return {THREE.Quaternion}
 */
function hangingHand(direction, left) {
    const y = direction.clone().normalize().negate();
    const x = left.clone().addScaledVector(y, -left.dot(y));
    if (x.lengthSq() < 1e-10) return new THREE.Quaternion().setFromRotationMatrix(limbFrame(new THREE.Vector3(), direction, new THREE.Vector3(0, 0, 1)));
    x.normalize();
    return new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().makeBasis(x, y, new THREE.Vector3().crossVectors(x, y)));
}

/**
 * A frame from a Matrix4, a 16-number column-major array or `{position, rotation_deg}` (XYZ Euler, like plan rotations).
 * @param {THREE.Matrix4|number[]|{position?:number[], rotation_deg?:number[]}|null|undefined} value
 * @return {THREE.Matrix4}
 */
export function frameMatrix(value) {
    if (value instanceof THREE.Matrix4) return value.clone();
    if (Array.isArray(value) && value.length === 16) return new THREE.Matrix4().fromArray(value);
    if (value && typeof value === 'object') {
        const position = new THREE.Vector3().fromArray(value.position || [0, 0, 0]);
        const rotation = value.rotation_deg || [0, 0, 0];
        const quaternion = new THREE.Quaternion().setFromEuler(new THREE.Euler(rotation[0] * DEG, rotation[1] * DEG, rotation[2] * DEG, 'XYZ'));
        return new THREE.Matrix4().compose(position, quaternion, new THREE.Vector3(1, 1, 1));
    }
    return new THREE.Matrix4();
}

/**
 * Rotation-only matrix of a frame (scale removed).
 * @param {THREE.Matrix4|number[]|object} value
 * @return {THREE.Matrix4}
 */
function rotationOnly(value) {
    const position = new THREE.Vector3();
    const quaternion = new THREE.Quaternion();
    const scale = new THREE.Vector3();
    frameMatrix(value).decompose(position, quaternion, scale);
    return new THREE.Matrix4().makeRotationFromQuaternion(quaternion);
}

/**
 * New options of solveCharacter, read from the second argument, `input.options` or the input itself (later wins).
 * @param {object} input
 * @param {object|undefined} options
 * @return {{feet?:object, keepPelvis?:boolean, twoHand?:object, turns?:object, palms?:object, grips?:object}}
 */
function characterOptions(input, options) {
    const out = {};
    const sources = [input, input.options || {}, options || {}];
    for (const key of ['feet', 'keepPelvis', 'twoHand', 'turns', 'palms', 'grips', 'fitTorso', 'pockets']) {
        for (const source of sources) if (source[key] !== undefined && source[key] !== null) out[key] = source[key];
    }
    return out;
}

/**
 * Locked feet of the options: `{foot_l|foot_r: {locked: vec3|null, heading_deg?}}` (an entry without a point is free).
 * @param {object|undefined} feet
 * @return {Object<string, {locked:number[], heading_deg?:number}>}
 */
function lockedFeet(feet) {
    const out = {};
    for (const key of ['foot_l', 'foot_r']) {
        const entry = feet ? feet[key] : null;
        if (entry && Array.isArray(entry.locked) && entry.locked.length === 3) out[key] = entry;
    }
    return out;
}

/**
 * Pelvis that keeps every locked foot within LOCK_REACH of its hip: first a drop (knees bend, at most LOCK_MAX_DROP),
 * then a shift toward a foot still out of reach.
 * @param {number[]} pelvis
 * @param {THREE.Quaternion} rootRotation
 * @param {object} dims
 * @param {Object<string, {locked:number[]}>} locks
 * @return {number[]}
 */
function lockedPelvis(pelvis, rootRotation, dims, locks) {
    const p = new THREE.Vector3().fromArray(pelvis);
    const reach = (dims.thigh + dims.shin) * LOCK_REACH;
    const entries = Object.entries(locks).map(([key, entry]) => [key === 'foot_l' ? 1 : -1, new THREE.Vector3().fromArray(entry.locked)]);
    const hip = (sign) => new THREE.Vector3(sign * dims.hip_half_width, 0, 0).applyQuaternion(rootRotation).add(p);
    let drop = 0;
    for (const [sign, lock] of entries) {
        const v = hip(sign).sub(lock);
        if (v.length() <= reach) continue;
        const horizontal = v.x * v.x + v.z * v.z;
        drop = Math.max(drop, horizontal < reach * reach ? v.y - Math.sqrt(reach * reach - horizontal) : v.y);
    }
    p.y -= Math.min(Math.max(drop, 0), LOCK_MAX_DROP * dims.height);
    for (let round = 0; round < 4; round++) {
        for (const [sign, lock] of entries) {
            const v = hip(sign).sub(lock);
            const excess = v.length() - reach;
            if (excess > 1e-12) p.sub(v.normalize().multiplyScalar(excess));
        }
    }
    return p.toArray();
}

/**
 * Palm placements of the options: two-hand offsets of one object frame, then `palms` entries (which win per hand).
 * @param {{twoHand?:object, palms?:object}} options
 * @param {object} dims
 * @return {Object<string, {position:number[], rotation:THREE.Matrix4|null, point:'palm'|'skin'|'wrist', local:number[], source:string}>} point: the palm of the rig, the skin of the palm of the character meshes (skinMatrix()) or the wrist
 */
function handPlacements(options, dims) {
    const out = {};
    const two = options.twoHand;
    if (two && two.object && two.offsets) {
        const object = frameMatrix(two.object);
        const objectRotation = rotationOnly(object);
        for (const key of ['hand_l', 'hand_r']) {
            const offset = two.offsets[key];
            if (!offset) continue;
            const vector = Array.isArray(offset);
            const position = new THREE.Vector3().fromArray(vector ? offset : (offset.position || [0, 0, 0])).applyMatrix4(object).toArray();
            const turned = !vector && (offset.rotation_deg || offset.rotation);
            const rotation = turned ? objectRotation.clone().multiply(rotationOnly(offset.rotation || { rotation_deg: offset.rotation_deg })) : null;
            out[key] = { position, rotation, point: two.point === 'wrist' ? 'wrist' : 'palm', local: [0, 0, 0], source: 'two_hand' };
        }
    }
    for (const key of ['hand_l', 'hand_r']) {
        const entry = options.palms ? options.palms[key] : null;
        if (!entry || !Array.isArray(entry.position)) continue;
        let local = Array.isArray(entry.local) ? entry.local : [0, 0, 0];
        if (!Array.isArray(entry.local) && entry.finger) local = fingerTip(entry.grip || null, entry.finger, key, dims, entry.weight ?? 1, entry.from || null);
        out[key] = { position: entry.position, rotation: entry.rotation ? rotationOnly(entry.rotation) : null, point: ['wrist', 'skin'].includes(entry.point) ? entry.point : 'palm', local, source: 'palms',
            ...(entry.bar && Array.isArray(entry.bar.axis) ? { bar: { axis: new THREE.Vector3().fromArray(entry.bar.axis).normalize() }, local: barPocket(key, dims, entry.grip || null, Number(entry.bar.radius_m) || 0) } : {}) };
    }
    return out;
}

/** @var {number} the share of a forearm that runs across a bar below which the hand closes on it from the front of the body instead */
const BAR_ACROSS_MIN = 0.2;

/** @var {number} how many times the arm is solved for the way a hand on a bar is turned */
const BAR_ROUNDS = 6;

/**
 * The hand bone closed over a bar: the knuckles across it, the back of the hand up, the fingers the way the forearm comes.
 * @param {THREE.Vector3} axis the bar, a unit vector
 * @param {THREE.Vector3} forearm from the elbow to the wrist
 * @param {THREE.Vector3} forward the front of the body
 * @param {string} key
 * @return {THREE.Quaternion}
 */
function barHand(axis, forearm, forward, key) {
    const across = (way) => way.clone().addScaledVector(axis, -way.dot(axis));
    const arm = across(forearm.clone().normalize());
    const fingers = (arm.length() >= BAR_ACROSS_MIN ? arm : across(forward)).normalize();
    const back = new THREE.Vector3().crossVectors(axis, fingers);
    if (back.y < 0) back.negate();
    const x = back.multiplyScalar(key === 'hand_l' ? 1 : -1);
    const y = fingers.negate();
    return new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().makeBasis(x, y, new THREE.Vector3().crossVectors(x, y)));
}

/**
 * The hand bones turned by the options: `turns {hand_l|hand_r: {object, rotation_deg, weight}}`, each the rotation of the
 * bone in an object frame. The wrist stays where the arm put it: only the hand turns, from the way of the forearm (weight
 * 0) to the rotation given (weight 1).
 * @param {{turns?:object}} options
 * @return {Object<string, {quaternion:THREE.Quaternion, weight:number}>}
 */
function handTurns(options) {
    const out = {};
    for (const key of ['hand_l', 'hand_r']) {
        const entry = options.turns ? options.turns[key] : null;
        if (!entry || !entry.object || !Array.isArray(entry.rotation_deg) || !(entry.weight > 0)) continue;
        const matrix = rotationOnly(entry.object).multiply(rotationOnly({ rotation_deg: entry.rotation_deg }));
        out[key] = { quaternion: new THREE.Quaternion().setFromRotationMatrix(matrix), weight: clamp(entry.weight, 0, 1) };
    }
    return out;
}

/**
 * A bounded hip hinge for an active two-hand carry. Keep the pelvis, feet, wrist goals and bone lengths fixed;
 * select the smallest extra torso pitch that reaches both wrists, or the least error within twenty degrees.
 * No temporal accumulation: reversed seeks solve the same pose. An unreachable wrist remains a reported failure.
 */
function fitTorsoTargets(targets, dims, rotation, placements) {
    const base = Number(targets.pitch_deg) || 0;
    const maximum = Math.min(55, base + 20);
    const reach = 0.999 * (dims.upper_arm + dims.lower_arm);
    const error = (pitch) => {
        const spine = pitch * DEG * 0.4;
        const chest = pitch * DEG;
        let worst = -Infinity;
        for (const [key, sign] of [['hand_l', 1], ['hand_r', -1]]) {
            const goal = placements[key]?.point === 'wrist' ? placements[key].position : targets[key];
            if (!Array.isArray(goal)) continue;
            const shoulder = new THREE.Vector3(sign * dims.shoulder_half_width,
                dims.spine_offset + dims.spine_length * Math.cos(spine) + dims.shoulder_rise * Math.cos(chest),
                dims.spine_length * Math.sin(spine) + dims.shoulder_rise * Math.sin(chest))
                .applyQuaternion(rotation).add(new THREE.Vector3().fromArray(targets.pelvis));
            worst = Math.max(worst, shoulder.distanceTo(new THREE.Vector3().fromArray(goal)) - reach);
        }
        return worst;
    };
    let best = base;
    let miss = error(base);
    if (miss <= 0) return targets;
    for (let pitch = base + 2; pitch <= maximum + 1e-9; pitch += 2) {
        const next = error(pitch);
        if (next < miss) { best = pitch; miss = next; }
        if (next <= 0) {
            let lower = Math.max(base, pitch - 2), upper = pitch;
            for (let step = 0; step < 12; step++) {
                const middle = (lower + upper) / 2;
                if (error(middle) <= 0) upper = middle; else lower = middle;
            }
            best = upper;
            break;
        }
    }
    return best === base ? targets : { ...targets, pitch_deg: best };
}

/**
 * Solves the skeleton for world pose targets, effector overrides and an optional look-at point.
 * Options (second argument, `input.options` or keys of the input): `feet {foot_l|foot_r: {locked: vec3|null,
 * heading_deg?}}` keeps each locked ankle exactly on its point (the pelvis drops, then shifts, unless `keepPelvis`);
 * `palms {hand_l|hand_r: {position, rotation?, local?|finger?+grip?, point?: 'palm'|'skin'|'wrist'}}` puts a palm-frame point
 * (the palm centre, a fingertip of a grip, a held tool tip) on a world point, with the palm frame turned to `rotation`
 * when given; `twoHand {object, offsets: {hand_l?, hand_r?: vec3|{position, rotation_deg?}}, point?, max_drift_m?}`
 * puts each palm on its offset of one object frame; `grips {hand_l|hand_r: {grip, weight?, from?}}` reports the
 * fingertips. Results: `feet`, `pelvis_shift`, `palms`, `two_hand`, `fingers` only for the options given;
 * `palm_frames` always. `fitTorso: true` allows a standing two-hand hold to add at most 20 degrees of torso pitch
 * (55 degrees absolute); wrist goals, root, pelvis and bone lengths stay fixed. Unreachable goals still report a miss.
 * @param {{dims:object, root:THREE.Matrix4, targets:object, lookAt?:number[]|null, lookWeight?:number, options?:object}} input lookWeight: how far the head is turned to lookAt, 0 to 1 (whole when left out)
 * @param {{feet?:object, keepPelvis?:boolean, twoHand?:object, turns?:object, palms?:object, grips?:object, fitTorso?:boolean}} [options] turns: handTurns()
 * @return {{bones:Object<string, number[]>, joints:Object<string, number[]>, effectors:Object<string, number[]>, reach:Object<string, number>, eye:number[], forward:number[], palm_frames:{l:number[], r:number[]}}}
 */
/**
 * How far the palm pocket of a hand lies from its wrist along the fingers: the palm centre of hand-rig.js (palmMatrix), in
 * the hand bone frame where the fingers run along -Y.
 * @param {'hand_l'|'hand_r'} key
 * @param {object} dims
 * @return {number} metres
 */
export function pocketDepth(key, dims) {
    const palm = new THREE.Vector3().setFromMatrixPosition(palmMatrix(key, dims));
    return Math.max(0, -palm.y);
}

/** @var {number} share of the arm length a held hand's wrist may need before another free roll or half-turn of its hold is taken */
export const HOLD_REACH_SHARE = 0.97;

let canonicalHands = null;

/**
 * The rotation, relative to the body (root) frame, of a hand holding something in front of the body: the convention
 * hand bone of the carry pose of a 1.75 m person. A fitted hold keeps its free roll closest to it (grip-fit.js).
 * @param {'hand_l'|'hand_r'} key
 * @return {THREE.Quaternion}
 */
export function canonicalHeldHand(key) {
    if (!canonicalHands) {
        const dims = characterDimensions(DEFAULT_HEIGHT_M);
        const root = rootMatrix([0, 0, 0], 0);
        const solved = solveCharacter({ dims, root, targets: poseTargets('carry', dims, root) });
        canonicalHands = Object.fromEntries(['hand_l', 'hand_r'].map((hand) => [hand, new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().fromArray(solved.bones[hand]))]));
    }
    return canonicalHands[key].clone();
}

export function solveCharacter(input, options = undefined) {
    const dims = input.dims;
    let targets = input.targets;
    const settings = characterOptions(input, options);
    const locks = lockedFeet(settings.feet);
    const locked = Object.keys(locks).length > 0;
    const placements = handPlacements(settings, dims);
    const turns = handTurns(settings);
    const rootRotation = new THREE.Quaternion().setFromRotationMatrix(input.root);
    if (settings.fitTorso === true) {
        targets = fitTorsoTargets(targets, dims, rootRotation, placements);
    }
    const forward = new THREE.Vector3(0, 0, 1).applyQuaternion(rootRotation);
    const left = new THREE.Vector3(1, 0, 0).applyQuaternion(rootRotation);
    const up = new THREE.Vector3(0, 1, 0);
    const bones = {};
    const joints = {};
    const reach = {};
    const pitch = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), ((targets.pitch_deg || 0) * Math.PI) / 180);
    const pelvisPosition = new THREE.Vector3().fromArray(locked && settings.keepPelvis !== true ? lockedPelvis(targets.pelvis, rootRotation, dims, locks) : targets.pelvis);
    const pelvisMatrix = new THREE.Matrix4().compose(pelvisPosition, rootRotation, new THREE.Vector3(1, 1, 1));
    bones.pelvis = pelvisMatrix;
    const spineRotation = rootRotation.clone().multiply(new THREE.Quaternion().slerpQuaternions(new THREE.Quaternion(), pitch, 0.4));
    const spineOrigin = new THREE.Vector3(0, dims.spine_offset, 0).applyMatrix4(pelvisMatrix);
    bones.spine = new THREE.Matrix4().compose(spineOrigin, spineRotation, new THREE.Vector3(1, 1, 1));
    const chestRotation = rootRotation.clone().multiply(pitch);
    const chestOrigin = new THREE.Vector3(0, dims.spine_length, 0).applyMatrix4(bones.spine);
    bones.chest = new THREE.Matrix4().compose(chestOrigin, chestRotation, new THREE.Vector3(1, 1, 1));
    const neckOrigin = new THREE.Vector3(0, dims.chest_length, 0).applyMatrix4(bones.chest);
    const headJoint = new THREE.Vector3(0, dims.chest_length + dims.neck_length, 0).applyMatrix4(bones.chest);
    let headRotation = chestRotation.clone();
    if (input.lookAt) {
        const toTarget = new THREE.Vector3().fromArray(input.lookAt).sub(headJoint);
        const local = toTarget.clone().applyQuaternion(chestRotation.clone().invert());
        if (local.lengthSq() > 1e-8) {
            const yaw = clamp(Math.atan2(local.x, local.z), (-75 * Math.PI) / 180, (75 * Math.PI) / 180);
            const lookPitch = clamp(Math.atan2(local.y, Math.hypot(local.x, local.z)), (-50 * Math.PI) / 180, (45 * Math.PI) / 180);
            headRotation = chestRotation.clone()
                .multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), yaw))
                .multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), -lookPitch));
            if (input.lookWeight < 1) headRotation = new THREE.Quaternion().slerpQuaternions(chestRotation, headRotation, Math.max(0, input.lookWeight));
        }
    }
    bones.neck = new THREE.Matrix4().compose(neckOrigin, new THREE.Quaternion().slerpQuaternions(chestRotation, headRotation, 0.4), new THREE.Vector3(1, 1, 1));
    bones.head = new THREE.Matrix4().compose(headJoint, headRotation, new THREE.Vector3(1, 1, 1));
    const sides = [['l', 1], ['r', -1]];
    const palmReports = {};
    const feetReports = {};
    const logicalHands = {};
    for (const [side, sign] of sides) {
        const shoulderJoint = new THREE.Vector3(sign * dims.shoulder_half_width, dims.shoulder_rise, 0).applyMatrix4(bones.chest);
        const clavicleOrigin = new THREE.Vector3(sign * 0.02 * dims.height, dims.shoulder_rise, 0).applyMatrix4(bones.chest);
        bones[`shoulder_${side}`] = limbFrame(clavicleOrigin, shoulderJoint.clone().sub(clavicleOrigin), up);
        const handTarget = targets[`hand_${side}`];
        const outward = left.clone().multiplyScalar(sign);
        const elbowPole = outward.clone().multiplyScalar(0.45).add(up.clone().multiplyScalar(-0.6)).add(forward.clone().multiplyScalar(-0.45));
        const pocketSpec = settings.pockets?.[`hand_${side}`];
        // A refined fitted hold (execution 1.7.0) places its hand even where a two-hand hold would: the held prop is rigid in
        // the holder's hand, so each hand on its own hold point is the two-hand hold. Execution 1.6.0 keeps the released order.
        const refined = pocketSpec?.hold?.policy === 'refined' && Boolean(pocketSpec.hold.fit && Array.isArray(pocketSpec.hold.frame));
        const pocket = (refined || !placements[`hand_${side}`]) && Boolean(pocketSpec);
        const localGrip = pocketSpec?.profile ? neutralGripPocket(side, dims, pocketSpec.grip, pocketSpec.profile) : null;
        // Execution 1.6.0: a hand on a fitted hold is turned to the hold frame (grip-fit.js) and carries the hold point
        // at its fitted pocket, both faded in with the grip; the logical hand point stays the target.
        const holdSpec = pocketSpec?.hold?.fit && Array.isArray(pocketSpec.hold.frame) ? pocketSpec.hold : null;
        let holdPlacement = null;
        if (pocket && holdSpec) {
            const weight = clamp(holdSpec.weight ?? 1, 0, 1);
            const frame = new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().fromArray(holdSpec.frame));
            const local = holdSpec.fit.pocket_per_height.map((value) => value * dims.height);
            const fit = new THREE.Quaternion().fromArray(holdSpec.fit.rotation);
            const canonical = rootRotation.clone().multiply(canonicalHeldHand(`hand_${side}`));
            // 1.7.0: the free roll / half-turn closest to the canonical held hand whose wrist the arm can still reach;
            // 1.6.0: the released choice (closest to the canonical hand, without the arm).
            const rotation = refined
                ? heldHandRotation(frame, holdSpec, fit, canonical, { shoulder: shoulderJoint.toArray(), target: handTarget, local, limit: HOLD_REACH_SHARE * (dims.upper_arm + dims.lower_arm) })
                : heldHandRotationV1(frame, holdSpec, fit, canonical);
            holdPlacement = { position: handTarget, rotation: null, point: 'wrist', local: local.map((value) => value * weight), source: 'hold_fit', orientation: rotation, orientationWeight: weight };
        }
        // Solve the complete palm offset, including its lateral component, with the same deterministic
        // placement solver used by explicit palm contacts. One backwards shift along the first forearm
        // direction leaves a gap because solving the shortened reach changes that direction again.
        const placement = (refined ? holdPlacement || placements[`hand_${side}`] : placements[`hand_${side}`] || holdPlacement) || (pocket ? {
            position: handTarget, rotation: null, point: localGrip ? 'wrist' : 'palm', local: localGrip || [0, 0, 0], source: localGrip ? 'grip_pocket' : 'palm_pocket',
            ...(pocketSpec?.orientation_quaternion ? { orientation: new THREE.Quaternion().fromArray(pocketSpec.orientation_quaternion), orientationWeight: pocketSpec.orientation_weight ?? 1 } : {}),
        } : null);
        const placed = placement ? placeHand(placement, `hand_${side}`, shoulderJoint, dims, elbowPole.toArray(), forward) : null;
        const arm = placed ? placed.arm : solveTwoBone(shoulderJoint.toArray(), handTarget, dims.upper_arm, dims.lower_arm, elbowPole.toArray());
        if (pocket) logicalHands[`hand_${side}`] = handTarget.slice();
        const elbow = new THREE.Vector3().fromArray(arm.mid);
        const wrist = new THREE.Vector3().fromArray(arm.end);
        bones[`upper_arm_${side}`] = limbFrame(shoulderJoint, elbow.clone().sub(shoulderJoint), forward);
        bones[`lower_arm_${side}`] = limbFrame(elbow, wrist.clone().sub(elbow), forward);
        bones[`hand_${side}`] = placed ? placed.hand : limbFrame(wrist, wrist.clone().sub(elbow), forward);
        const turn = turns[`hand_${side}`];
        if (turn) bones[`hand_${side}`] = new THREE.Matrix4().compose(wrist, hangingHand(wrist.clone().sub(elbow), left).slerp(turn.quaternion, turn.weight), new THREE.Vector3(1, 1, 1));
        if (placed) palmReports[`hand_${side}`] = placed.report;
        joints[`shoulder_${side}`] = shoulderJoint.toArray();
        joints[`elbow_${side}`] = arm.mid;
        joints[`wrist_${side}`] = arm.end;
        reach[`hand_${side}`] = arm.error_m;
        const hipJoint = new THREE.Vector3(sign * dims.hip_half_width, 0, 0).applyMatrix4(pelvisMatrix);
        const kneePole = forward.clone().add(outward.clone().multiplyScalar(0.15));
        const lock = locks[`foot_${side}`] || null;
        const leg = solveTwoBone(hipJoint.toArray(), lock ? lock.locked : targets[`foot_${side}`], dims.thigh, dims.shin, kneePole.toArray());
        const knee = new THREE.Vector3().fromArray(leg.mid);
        const ankle = new THREE.Vector3().fromArray(leg.end);
        bones[`thigh_${side}`] = limbFrame(hipJoint, knee.clone().sub(hipJoint), forward.clone().negate());
        bones[`shin_${side}`] = limbFrame(knee, ankle.clone().sub(knee), forward.clone().negate());
        const footRotation = lock && Number.isFinite(lock.heading_deg) ? new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), lock.heading_deg * DEG) : rootRotation;
        bones[`foot_${side}`] = new THREE.Matrix4().compose(ankle, footRotation, new THREE.Vector3(1, 1, 1));
        if (lock) {
            const error = ankle.distanceTo(new THREE.Vector3().fromArray(lock.locked));
            feetReports[`foot_${side}`] = { locked: lock.locked.slice(), position: leg.end, error_m: error, reached: error <= 1e-6 };
        }
        joints[`hip_${side}`] = hipJoint.toArray();
        joints[`knee_${side}`] = leg.mid;
        joints[`ankle_${side}`] = leg.end;
        reach[`foot_${side}`] = leg.error_m;
    }
    const eye = new THREE.Vector3(0, 0.065 * dims.height, 0.06 * dims.height).applyMatrix4(bones.head);
    const out = {};
    for (const name of BONES) out[name] = bones[name].toArray();
    const handFrame = (wrist) => new THREE.Matrix4().compose(new THREE.Vector3().fromArray(wrist), rootRotation, new THREE.Vector3(1, 1, 1)).toArray();
    const result = {
        bones: out,
        hand_frames: { l: handFrame(logicalHands.hand_l || joints.wrist_l), r: handFrame(logicalHands.hand_r || joints.wrist_r) },
        joints,
        effectors: {
            hand_l: logicalHands.hand_l || joints.wrist_l, hand_r: logicalHands.hand_r || joints.wrist_r, foot_l: joints.ankle_l, foot_r: joints.ankle_r,
            head: headJoint.toArray(),
        },
        reach,
        eye: eye.toArray(),
        forward: new THREE.Vector3(0, 0, 1).applyQuaternion(headRotation).toArray(),
        palm_frames: { l: palmFrame(bones.hand_l, 'l', dims).toArray(), r: palmFrame(bones.hand_r, 'r', dims).toArray() },
    };
    if (locked) {
        result.feet = feetReports;
        result.pelvis_shift = pelvisPosition.clone().sub(new THREE.Vector3().fromArray(targets.pelvis)).toArray();
    }
    if (Object.keys(placements).length > 0) result.palms = palmReports;
    if (settings.twoHand) result.two_hand = twoHandReport(palmReports, settings.twoHand);
    if (settings.grips) result.fingers = fingerReports(bones, settings.grips, dims);
    return result;
}

/**
 * Arm and hand bone that put a palm-frame point of the hand on its world point. With a rotation the palm frame takes
 * it and the wrist goal follows in one solve; without, the hand keeps the forearm frame and the wrist goal is
 * corrected by damped Newton steps while it lies within arm's reach, by the miss itself while it lies beyond (where
 * the straight arm has no radial derivative), at most PLACE_ITERATIONS rounds, until the miss is below 1e-10 m.
 * @param {{position:number[], rotation:THREE.Matrix4|null, point:'palm'|'wrist', local:number[], source:string}} placement
 * @param {'hand_l'|'hand_r'} key
 * @param {THREE.Vector3} shoulder
 * @param {object} dims
 * @param {number[]} elbowPole
 * @param {THREE.Vector3} forward
 * @return {{arm:object, hand:THREE.Matrix4, report:{target:number[], actual:number[], drift_m:number, reached:boolean, source:string}}}
 */
function placeHand(placement, key, shoulder, dims, elbowPole, forward) {
    const palm = placement.point === 'wrist' ? new THREE.Matrix4() : (placement.point === 'skin' ? skinMatrix(key, dims) : palmMatrix(key, dims));
    const local = new THREE.Vector3().fromArray(placement.local);
    const goal = new THREE.Vector3().fromArray(placement.position);
    const solve = (target) => {
        let pole = elbowPole;
        if (placement.orientation && placement.orientationWeight > 0) {
            // Choose the elbow-circle point closest to the authored forearm direction, so a hand orientation
            // does not bend the wrist sharply merely because the default resting elbow pole points down.
            const axis = target.clone().sub(shoulder).normalize();
            const rest = new THREE.Vector3(...elbowPole);
            rest.addScaledVector(axis, -rest.dot(axis));
            const preferred = new THREE.Vector3(0, 1, 0).applyQuaternion(placement.orientation);
            preferred.addScaledVector(axis, -preferred.dot(axis));
            if (rest.lengthSq() > 1e-10 && preferred.lengthSq() > 1e-10) {
                rest.normalize(); preferred.normalize();
                const angle = Math.atan2(axis.dot(rest.clone().cross(preferred)), clamp(rest.dot(preferred), -1, 1));
                pole = rest.applyAxisAngle(axis, angle * clamp(placement.orientationWeight, 0, 1)).toArray();
            }
        }
        const arm = solveTwoBone(shoulder.toArray(), target.toArray(), dims.upper_arm, dims.lower_arm, pole);
        return { arm, elbow: new THREE.Vector3().fromArray(arm.mid), wrist: new THREE.Vector3().fromArray(arm.end) };
    };
    let arm;
    let hand;
    if (placement.bar) {
        const inHand = local.clone().applyMatrix4(palm);
        let target = goal.clone();
        let rotation = null;
        for (let round = 0; round < BAR_ROUNDS; round++) {
            const solved = solve(target);
            rotation = barHand(placement.bar.axis, solved.wrist.clone().sub(solved.elbow), forward, key);
            target = goal.clone().sub(inHand.clone().applyQuaternion(rotation));
        }
        const solved = solve(target);
        arm = solved.arm;
        hand = new THREE.Matrix4().compose(solved.wrist, rotation, new THREE.Vector3(1, 1, 1));
    } else if (placement.rotation) {
        const origin = goal.clone().sub(local.clone().applyMatrix4(placement.rotation));
        const bone = placement.rotation.clone().setPosition(origin).multiply(palm.clone().invert());
        const solved = solve(new THREE.Vector3().setFromMatrixPosition(bone));
        arm = solved.arm;
        hand = new THREE.Matrix4().compose(solved.wrist, new THREE.Quaternion().setFromRotationMatrix(bone), new THREE.Vector3(1, 1, 1));
    } else {
        const evaluate = (target) => {
            const solved = solve(target);
            const frame = limbFrame(solved.wrist, solved.wrist.clone().sub(solved.elbow), forward);
            if (placement.orientation && placement.orientationWeight > 0) {
                const rotation = new THREE.Quaternion().setFromRotationMatrix(frame).slerp(placement.orientation, clamp(placement.orientationWeight, 0, 1));
                frame.compose(solved.wrist, rotation, new THREE.Vector3(1, 1, 1));
            }
            return { arm: solved.arm, hand: frame, point: local.clone().applyMatrix4(frame.clone().multiply(palm)) };
        };
        const target = goal.clone();
        const armLength = 0.999 * (dims.upper_arm + dims.lower_arm);
        let current = evaluate(target);
        for (let round = 0; round < PLACE_ITERATIONS; round++) {
            const miss = goal.clone().sub(current.point);
            if (miss.length() <= 1e-10) break;
            const inside = target.distanceTo(shoulder) < armLength;
            target.add(inside ? newtonStep(target, current.point, miss, (probe) => evaluate(probe).point) : miss);
            current = evaluate(target);
        }
        arm = current.arm;
        hand = current.hand;
    }
    const actual = local.clone().applyMatrix4(hand.clone().multiply(palm));
    return { arm, hand, report: { target: goal.toArray(), actual: actual.toArray(), drift_m: goal.distanceTo(actual), reached: arm.reached, source: placement.source } };
}

/**
 * Damped least-squares step of the wrist goal that moves the placed point by `miss` (Jacobian by finite differences
 * of 1e-6 m, damping 1e-4: a direction the arm cannot reach gives no step instead of a jump).
 * @param {THREE.Vector3} target
 * @param {THREE.Vector3} point
 * @param {THREE.Vector3} miss
 * @param {function(THREE.Vector3):THREE.Vector3} pointAt
 * @return {THREE.Vector3}
 */
function newtonStep(target, point, miss, pointAt) {
    const epsilon = 1e-6;
    const columns = [new THREE.Vector3(1, 0, 0), new THREE.Vector3(0, 1, 0), new THREE.Vector3(0, 0, 1)].map((axis) => pointAt(target.clone().addScaledVector(axis, epsilon)).sub(point).divideScalar(epsilon));
    const jacobian = new THREE.Matrix3().set(
        columns[0].x, columns[1].x, columns[2].x,
        columns[0].y, columns[1].y, columns[2].y,
        columns[0].z, columns[1].z, columns[2].z,
    );
    const transposed = jacobian.clone().transpose();
    const normal = transposed.clone().multiply(jacobian);
    const e = normal.elements;
    e[0] += 1e-4;
    e[4] += 1e-4;
    e[8] += 1e-4;
    return miss.clone().applyMatrix3(transposed).applyMatrix3(normal.invert());
}

/**
 * Drift of each hand placed by a two-hand hold from its offset of the object frame.
 * @param {Object<string, object>} palmReports
 * @param {{max_drift_m?:number}} twoHand
 * @return {{hands:Object<string, {target:number[], actual:number[], drift_m:number}>, max_drift_m:number, tolerance_m:number, within:boolean}}
 */
function twoHandReport(palmReports, twoHand) {
    const hands = {};
    let max = 0;
    for (const [key, report] of Object.entries(palmReports)) {
        if (report.source !== 'two_hand') continue;
        hands[key] = { target: report.target, actual: report.actual, drift_m: report.drift_m };
        max = Math.max(max, report.drift_m);
    }
    const tolerance = Number.isFinite(twoHand.max_drift_m) ? twoHand.max_drift_m : DEFAULT_MAX_DRIFT_M;
    return { hands, max_drift_m: max, tolerance_m: tolerance, within: Object.keys(hands).length > 0 && max <= tolerance };
}

/**
 * World palm frame and fingertips of each hand given a grip.
 * @param {Object<string, THREE.Matrix4>} bones
 * @param {Object<string, {grip:string|null, weight?:number, from?:string|null}>} grips
 * @param {object} dims
 * @return {Object<string, {grip:string|null, weight:number, palm:number[], tips:Object<string, number[]>}>}
 */
function fingerReports(bones, grips, dims) {
    const out = {};
    for (const key of ['hand_l', 'hand_r']) {
        const entry = grips[key];
        if (!entry) continue;
        const weight = entry.weight ?? 1;
        const pose = handPose(bones[key], key, dims, entry.grip ?? null, weight, entry.from ?? null);
        out[key] = { grip: entry.grip ?? null, weight, palm: pose.palm, tips: pose.tips };
    }
    return out;
}

/**
 * Deterministic light clay colour of a character id.
 * @param {string} id
 * @return {THREE.Color}
 */
export function characterColor(id) {
    let hash = 0;
    for (let i = 0; i < id.length; i++) hash = (Math.imul(hash, 31) + id.charCodeAt(i)) >>> 0;
    const hues = [0.08, 0.55, 0.33, 0.75, 0.95, 0.15];
    return new THREE.Color().setHSL(hues[hash % hues.length], 0.35, 0.62);
}

/**
 * @param {number} radius
 * @param {number} length
 * @param {number} direction +1 along +Y, -1 along -Y
 * @return {THREE.BufferGeometry}
 */
function segmentGeometry(radius, length, direction) {
    const geometry = new THREE.CapsuleGeometry(radius, Math.max(length - 2 * radius, 0.001), 4, 10);
    geometry.translate(0, (direction * length) / 2, 0);
    return geometry;
}

/**
 * Mannequin meshes, one per bone (flat: every bone object is set from world matrices). `hands: true` builds each hand
 * with fingers (hand-rig.js buildHand: the palm mesh is the hand bone, finger joints are its children, posed by
 * applyGrip); without it the hand is the plain box of before.
 * @param {{id:string, height_m?:number, hands?:boolean}} spec
 * @return {{id:string, root:THREE.Group, bones:Object<string, THREE.Object3D>, dims:object, hands:{hand_l:THREE.Mesh, hand_r:THREE.Mesh}|null, worn:object, gloves:object}}
 */
export function buildMannequin(spec) {
    const dims = characterDimensions(spec.height_m);
    const h = dims.height;
    const fingers = spec.hands === true;
    const root = new THREE.Group();
    root.name = `character:${spec.id}`;
    root.userData = { character_id: spec.id };
    const color = characterColor(spec.id);
    const body = new THREE.MeshStandardMaterial({ color, roughness: 0.75, metalness: 0, name: `${spec.id}-body` });
    const dark = new THREE.MeshStandardMaterial({ color: color.clone().multiplyScalar(0.55), roughness: 0.8, metalness: 0, name: `${spec.id}-limb` });
    const glove = fingers ? gloveMaterial(spec.id) : null;
    const shapes = {
        pelvis: [new THREE.BoxGeometry(0.17 * h, 0.08 * h, 0.1 * h), body],
        spine: [segmentGeometry(0.07 * h, dims.spine_length, 1), body],
        chest: [new THREE.BoxGeometry(0.21 * h, dims.chest_length, 0.11 * h).translate(0, dims.chest_length / 2, 0), body],
        neck: [segmentGeometry(0.024 * h, dims.neck_length, 1), body],
        head: [new THREE.SphereGeometry(dims.head_radius, 20, 14).translate(0, 0.065 * h, 0), body],
        shoulder_l: [segmentGeometry(0.03 * h, dims.shoulder_half_width - 0.02 * h, -1), body],
        shoulder_r: [segmentGeometry(0.03 * h, dims.shoulder_half_width - 0.02 * h, -1), body],
        upper_arm_l: [segmentGeometry(0.03 * h, dims.upper_arm, -1), dark],
        upper_arm_r: [segmentGeometry(0.03 * h, dims.upper_arm, -1), dark],
        lower_arm_l: [segmentGeometry(0.025 * h, dims.lower_arm, -1), dark],
        lower_arm_r: [segmentGeometry(0.025 * h, dims.lower_arm, -1), dark],
        hand_l: fingers ? null : [new THREE.BoxGeometry(0.025 * h, dims.hand, 0.05 * h).translate(0, -dims.hand / 2, 0), body],
        hand_r: fingers ? null : [new THREE.BoxGeometry(0.025 * h, dims.hand, 0.05 * h).translate(0, -dims.hand / 2, 0), body],
        thigh_l: [segmentGeometry(0.045 * h, dims.thigh, -1), dark],
        thigh_r: [segmentGeometry(0.045 * h, dims.thigh, -1), dark],
        shin_l: [segmentGeometry(0.035 * h, dims.shin, -1), dark],
        shin_r: [segmentGeometry(0.035 * h, dims.shin, -1), dark],
        foot_l: [new THREE.BoxGeometry(0.055 * h, dims.ankle_height, dims.foot_length).translate(0, -dims.ankle_height / 2, 0.04 * h), body],
        foot_r: [new THREE.BoxGeometry(0.055 * h, dims.ankle_height, dims.foot_length).translate(0, -dims.ankle_height / 2, 0.04 * h), body],
    };
    const bones = {};
    for (const name of BONES) {
        if (!shapes[name]) {
            const hand = buildHand(name, dims, { name: `${spec.id}.${name}`, skin: body, glove });
            root.add(hand);
            bones[name] = hand;
            continue;
        }
        const [geometry, material] = shapes[name];
        const mesh = new THREE.Mesh(geometry, material);
        mesh.name = `${spec.id}.${name}`;
        mesh.matrixAutoUpdate = false;
        root.add(mesh);
        bones[name] = mesh;
    }
    const nose = new THREE.Mesh(new THREE.BoxGeometry(0.02 * h, 0.02 * h, 0.04 * h).translate(0, 0.06 * h, dims.head_radius), dark);
    nose.name = `${spec.id}.facing`;
    bones.head.add(nose);
    const hands = fingers ? { hand_l: bones.hand_l, hand_r: bones.hand_r } : null;
    return { id: spec.id, root, bones, dims, hands, worn: {}, gloves: { hand_l: false, hand_r: false } };
}

/**
 * Dark leather material of a character's gloves.
 * @param {string} id
 * @return {THREE.MeshStandardMaterial}
 */
function gloveMaterial(id) {
    return new THREE.MeshStandardMaterial({ color: '#2e2a27', roughness: 0.9, metalness: 0, name: `${id}-glove` });
}

/**
 * Slot frame in its bone frame: head = centre of the head sphere (axes of the head: +Y up, +Z the face);
 * hand_l / hand_r = the palm frame (hand-rig.js).
 * @param {string} slot one of WEAR_SLOTS
 * @param {{height:number}} dims
 * @return {THREE.Matrix4}
 * @throws {Error} when the slot is not in WEAR_SLOTS
 */
export function wearSlotMatrix(slot, dims) {
    if (slot === 'head') return new THREE.Matrix4().makeTranslation(0, HEAD_CENTRE * dims.height, 0);
    if (slot === 'hand_l' || slot === 'hand_r') return palmMatrix(slot, dims);
    throw new Error(`unknown wear slot: ${slot}`);
}

/**
 * World frame of a wear slot from solved bones (a solveCharacter result or a character of stateAt): where a worn
 * item's own origin goes.
 * @param {Object<string, number[]>} bones
 * @param {string} slot one of WEAR_SLOTS
 * @param {{height:number}|number} dims character dimensions or the height in metres
 * @return {THREE.Matrix4}
 * @throws {Error} when the slot is not in WEAR_SLOTS
 */
export function wearFrame(bones, slot, dims) {
    const size = typeof dims === 'number' ? { height: dims } : dims;
    const bone = slot === 'head' ? bones.head : bones[slot];
    return frameMatrix(bone).multiply(wearSlotMatrix(slot, size));
}

/**
 * Anchor object of a slot on the mannequin (the palm anchor of a hand with fingers, else made once on its bone).
 * @param {{id:string, bones:Object<string, THREE.Object3D>, dims:object, slots?:object}} mannequin
 * @param {string} slot
 * @return {THREE.Object3D}
 */
function slotAnchor(mannequin, slot) {
    if (!mannequin.slots) Object.defineProperty(mannequin, 'slots', { value: {}, enumerable: false, writable: true });
    if (mannequin.slots[slot]) return mannequin.slots[slot];
    const bone = mannequin.bones[slot === 'head' ? 'head' : slot];
    let anchor = slot !== 'head' && bone.handRig ? bone.handRig.palm : null;
    if (!anchor) {
        anchor = new THREE.Object3D();
        anchor.name = `${mannequin.id}.wear.${slot}`;
        anchor.matrixAutoUpdate = false;
        anchor.matrix.copy(wearSlotMatrix(slot, mannequin.dims));
        bone.add(anchor);
    }
    mannequin.slots[slot] = anchor;
    return anchor;
}

/**
 * @param {{object:THREE.Object3D, parent:THREE.Object3D|null, auto:boolean, matrix:THREE.Matrix4, visible:boolean}} record
 * @return {void}
 */
function releaseWorn(record) {
    const object = record.object;
    if (record.parent) record.parent.add(object);
    else object.removeFromParent();
    object.matrixAutoUpdate = record.auto;
    object.matrix.copy(record.matrix);
    if (record.auto) object.matrix.decompose(object.position, object.quaternion, object.scale);
    object.visible = record.visible;
    object.matrixWorldNeedsUpdate = true;
    delete object.userData.worn;
}

/**
 * Puts an item on a slot of the mannequin (head: helmet; hand_l / hand_r: an item on the palm frame) or takes the
 * slot's item off (`object3d` null). The item becomes a child of the slot with `options.offset` (identity by default)
 * as its local frame, so it follows the pose; `userData.worn = {character, slot}` marks it (a scene pass that places
 * tools from state must leave a worn item alone). Taking it off puts it back on its earlier parent with its earlier
 * local matrix and visibility. The result depends only on the arguments of the last call for the slot.
 * @param {{id:string, bones:Object<string, THREE.Object3D>, dims:object, worn?:object}} mannequin
 * @param {string} slot one of WEAR_SLOTS
 * @param {THREE.Object3D|null} object3d
 * @param {{offset?:THREE.Matrix4|number[]|{position?:number[], rotation_deg?:number[]}}} options
 * @return {THREE.Object3D|null} the item now worn on the slot
 * @throws {Error} when the slot is not in WEAR_SLOTS
 */
export function wearItem(mannequin, slot, object3d, options = {}) {
    if (!WEAR_SLOTS.includes(slot)) throw new Error(`unknown wear slot: ${slot}`);
    if (!mannequin.worn) mannequin.worn = {};
    const current = mannequin.worn[slot] || null;
    if (current && current.object !== object3d) {
        releaseWorn(current);
        delete mannequin.worn[slot];
    }
    if (!object3d) return null;
    for (const other of WEAR_SLOTS) {
        const record = mannequin.worn[other];
        if (other !== slot && record && record.object === object3d) {
            releaseWorn(record);
            delete mannequin.worn[other];
        }
    }
    const anchor = slotAnchor(mannequin, slot);
    if (!mannequin.worn[slot]) {
        mannequin.worn[slot] = { object: object3d, parent: object3d.parent, auto: object3d.matrixAutoUpdate, matrix: object3d.matrix.clone(), visible: object3d.visible };
    }
    anchor.add(object3d);
    object3d.matrixAutoUpdate = false;
    object3d.matrix.copy(frameMatrix(options.offset || null));
    object3d.matrixWorldNeedsUpdate = true;
    object3d.visible = true;
    object3d.userData.worn = { character: mannequin.id, slot };
    return object3d;
}

/**
 * Puts the gloves of one hand on or off: a hand with fingers swaps its skin for the glove shells (palm, every finger
 * segment, cuff); a plain box hand gets a glove box shell around it.
 * @param {{id:string, bones:Object<string, THREE.Object3D>, dims:object, gloves?:object}} mannequin
 * @param {string} side 'l'|'r'|'hand_l'|'hand_r'|'left'|'right'
 * @param {boolean} on
 * @return {boolean} the glove state of the hand now
 * @throws {Error} when the side is none of these
 */
export function setGloves(mannequin, side, on) {
    const key = handKey(side);
    const gloved = Boolean(on);
    const hand = mannequin.bones[key];
    if (!setHandGlove(hand, gloved)) {
        const name = `${mannequin.id}.${key}.glove`;
        let shell = hand.getObjectByName(name);
        if (!shell && gloved) {
            const h = mannequin.dims.height;
            const length = mannequin.dims.hand;
            shell = new THREE.Mesh(new THREE.BoxGeometry(0.029 * h, length + 0.006 * h, 0.055 * h).translate(0, -length / 2 + 0.003 * h, 0), gloveMaterial(mannequin.id));
            shell.name = name;
            hand.add(shell);
        }
        if (shell) shell.visible = gloved;
    }
    if (!mannequin.gloves) mannequin.gloves = {};
    mannequin.gloves[key] = gloved;
    return gloved;
}

/**
 * Sets the mannequin meshes from a solved pose (world matrices) and visibility.
 * @param {{root:THREE.Group, bones:Object<string, THREE.Object3D>}} mannequin
 * @param {{bones:Object<string, number[]>, visible?:boolean}|null} pose
 * @return {void}
 */
export function applyCharacterPose(mannequin, pose) {
    if (!pose) {
        mannequin.root.visible = false;
        return;
    }
    mannequin.root.visible = pose.visible !== false;
    for (const name of BONES) {
        const mesh = mannequin.bones[name];
        if (!mesh || !pose.bones[name]) continue;
        mesh.matrix.fromArray(pose.bones[name]);
        mesh.matrixWorldNeedsUpdate = true;
    }
}

/**
 * Blend weight of an effector contact at t: reach in before `t_ms`, hold until release, let go after.
 * @param {number} t
 * @param {{t_ms:number, release_ms:number|null}} contact
 * @param {{start_ms:number, end_ms:number}} action
 * @param {number} reachMs
 * @return {number}
 */
export function contactWeight(t, contact, action, reachMs = 500) {
    const reachStart = Math.max(action.start_ms, contact.t_ms - reachMs);
    const release = contact.release_ms === null || contact.release_ms === undefined ? action.end_ms : contact.release_ms;
    if (t < reachStart) return 0;
    if (t < contact.t_ms) return smoothstep((t - reachStart) / Math.max(1, contact.t_ms - reachStart));
    if (t <= release) return 1;
    return 1 - smoothstep((t - release) / reachMs);
}
