import * as THREE from '../../vendor/three/three.module.js';

/**
 * Hands with fingers for the code-built mannequin: a palm and five chains of three joints (thumb CMC/MCP/IP, fingers
 * MCP/PIP/DIP), posed per grip and blended between two grips by weight. Pure math (`gripAngles`, `handPose`,
 * `palmFrame`, `fingerTip`) and the Three.js builder (`buildHand`, `applyGrip`) share the same joint transforms, so a
 * built hand shows exactly the fingertips and palm frame the math reports.
 *
 * Hand bone frame (as solved by character-rig): origin at the wrist, the fingers run along -Y, +Z is the thumb side,
 * the palm faces -X for the left hand and +X for the right hand (mirror images about the X = 0 plane).
 * Palm frame (`palmFrame`, `handFrame`): origin at the centre of the palm surface; +X = palm normal (out of the palm,
 * a held object lies on +X); +Z = toward the thumb (out of the top of a fist); +Y = Z x X (left hand: toward the
 * fingertips, right hand: toward the wrist).
 */

/** @var {string[]} */
export const GRIPS = Object.freeze(['open', 'relaxed', 'point', 'pinch', 'pen', 'power', 'cylinder', 'flat', 'push', 'key', 'button', 'hook', 'glove_pull']);

/** @var {string[]} */
export const FINGERS = Object.freeze(['thumb', 'index', 'middle', 'ring', 'little']);

/** @var {string} */
export const REST_GRIP = 'relaxed';

/** @var {number} */
const DEG = Math.PI / 180;

/**
 * Proportions in units of the standing height (palm) and of the palm (bases: palmar offset x palm thickness,
 * y x palm length, z x palm width). Segment lengths and radii in units of the height.
 * @var {object}
 */
const LAYOUT = Object.freeze({
    palm_length: 0.056,
    palm_width: 0.048,
    palm_thickness: 0.017,
    fingers: {
        thumb: { base: [0.3, -0.14, 0.36], lengths: [0.024, 0.0185, 0.0155], radii: [0.0068, 0.0059, 0.0055], spread: 0 },
        index: { base: [0, -0.97, 0.375], lengths: [0.02, 0.0126, 0.0098], radii: [0.005, 0.0046, 0.0043], spread: -1 },
        middle: { base: [0, -1, 0.125], lengths: [0.0215, 0.0135, 0.0105], radii: [0.0051, 0.0047, 0.0044], spread: -1 },
        ring: { base: [0, -0.97, -0.125], lengths: [0.0204, 0.0128, 0.01], radii: [0.0048, 0.0045, 0.0042], spread: 1 },
        little: { base: [0, -0.9, -0.375], lengths: [0.0166, 0.0104, 0.0081], radii: [0.0043, 0.004, 0.0037], spread: 1 },
    },
});

/**
 * @param {object} value
 * @return {object}
 */
function deepFreeze(value) {
    for (const item of Object.values(value)) if (item && typeof item === 'object') deepFreeze(item);
    return Object.freeze(value);
}

/**
 * Joint angles of each grip in degrees. Fingers: [spread, mcp, pip, dip] (spread away from the middle finger, flexion
 * toward the palm). Thumb: [abduction (away from the index in the palm plane), opposition (out in front of the palm),
 * twist (about its own axis), mcp, ip].
 * @var {Object<string, {thumb:number[], index:number[], middle:number[], ring:number[], little:number[]}>}
 */
export const GRIP_POSES = deepFreeze({
    open: { thumb: [55, 10, 0, 0, 0], index: [9, 0, 0, 0], middle: [0, 0, 0, 0], ring: [7, 0, 0, 0], little: [16, 0, 0, 0] },
    relaxed: { thumb: [35, 25, 10, 12, 10], index: [3, 18, 22, 10], middle: [0, 22, 26, 12], ring: [3, 26, 30, 14], little: [8, 30, 34, 16] },
    point: { thumb: [36, 57, 62, 42, 24], index: [2, 0, 4, 2], middle: [0, 85, 100, 60], ring: [2, 88, 100, 60], little: [6, 90, 100, 60] },
    pinch: { thumb: [33, 65, 42, 15, 14], index: [0, 40, 50, 22], middle: [0, 45, 55, 25], ring: [2, 55, 65, 30], little: [6, 62, 70, 32] },
    pen: { thumb: [33, 65, 45, 22, 14], index: [0, 50, 40, 15], middle: [0, 55, 60, 30], ring: [2, 70, 85, 45], little: [5, 78, 90, 50] },
    power: { thumb: [30, 80, 61, 15, 4], index: [0, 52, 61, 46], middle: [0, 59, 65, 47], ring: [2, 53, 61, 48], little: [4, 58, 64, 48] },
    cylinder: { thumb: [65, 78, 42, 13, 11], index: [0, 38, 26, 31], middle: [0, 42, 31, 31], ring: [2, 39, 26, 32], little: [4, 33, 8, 35] },
    flat: { thumb: [8, 0, 0, 0, 0], index: [0, 0, 0, 0], middle: [0, 0, 0, 0], ring: [0, 0, 0, 0], little: [0, 0, 0, 0] },
    push: { thumb: [30, 8, 0, 4, 0], index: [4, -8, 2, 0], middle: [0, -8, 2, 0], ring: [3, -8, 2, 0], little: [7, -6, 2, 0] },
    key: { thumb: [12, 15, 11, 15, 10], index: [0, 55, 75, 35], middle: [0, 70, 95, 55], ring: [2, 75, 95, 55], little: [5, 78, 95, 55] },
    button: { thumb: [37, 67, 63, 34, 21], index: [0, 22, 22, 10], middle: [0, 80, 95, 55], ring: [2, 84, 96, 56], little: [6, 86, 98, 58] },
    hook: { thumb: [30, 15, 5, 10, 8], index: [0, 12, 90, 55], middle: [0, 12, 92, 58], ring: [1, 12, 92, 58], little: [3, 12, 90, 56] },
    glove_pull: { thumb: [36, 72, 48, 22, 14], index: [0, 45, 50, 20], middle: [0, 48, 52, 22], ring: [2, 72, 88, 48], little: [6, 78, 92, 52] },
});

/** Opt-in execution 1.3.0: calibrated on the two pinned neutral GLBs; legacy poses above stay unchanged. */
export const NEUTRAL_GRIP_PROFILE_ID = 'neutral-key-v1';
export const NEUTRAL_GRIP_PROFILE = deepFreeze({
    key: { ...GRIP_POSES.key, thumb: [90, 89.8, -2.1, 17.9, 69.2] },
});
/** Execution 1.4.0: full finger-frame retarget and anchor calibrated against the posed mesh surface. */
export const NEUTRAL_SURFACE_GRIP_PROFILE_ID = 'neutral-key-v2';
export const NEUTRAL_SURFACE_GRIP_PROFILE = deepFreeze({
    key: { ...GRIP_POSES.key, thumb: [86.5, 71.2, 26.8, 19.7, 80] },
});

export function handGripProfile(id) {
    if (id === NEUTRAL_GRIP_PROFILE_ID) return NEUTRAL_GRIP_PROFILE;
    if (id === NEUTRAL_SURFACE_GRIP_PROFILE_ID) return NEUTRAL_SURFACE_GRIP_PROFILE;
    return null;
}

/** Centre between thumb/index pads for the key pinch, in the convention hand frame (metres). */
export function neutralGripPocket(side, dims, grip, profile = NEUTRAL_GRIP_PROFILE_ID) {
    if (grip !== 'key') return null;
    const point = profile === NEUTRAL_SURFACE_GRIP_PROFILE_ID ? [0.030951722160083243, -0.04190537823941149, 0.01423940897913169]
        : (profile === NEUTRAL_GRIP_PROFILE_ID ? [0.03297624798047105, -0.04189325807571158, 0.014255008406045353] : null);
    return point ? [-sideSign(side) * point[0] * dims.height, point[1] * dims.height, point[2] * dims.height] : null;
}

/**
 * +1 for the left hand, -1 for the right hand.
 * @param {string} side 'l'|'r'|'hand_l'|'hand_r'|'left'|'right'
 * @return {number}
 * @throws {Error} when the side is none of these
 */
export function sideSign(side) {
    const key = handKey(side);
    return key === 'hand_l' ? 1 : -1;
}

/**
 * Effector name of a hand side.
 * @param {string} side 'l'|'r'|'hand_l'|'hand_r'|'left'|'right'
 * @return {'hand_l'|'hand_r'}
 * @throws {Error} when the side is none of these
 */
export function handKey(side) {
    if (side === 'l' || side === 'hand_l' || side === 'left') return 'hand_l';
    if (side === 'r' || side === 'hand_r' || side === 'right') return 'hand_r';
    throw new Error(`unknown hand side: ${side}`);
}

/**
 * Hand sizes in metres from the character dimensions (only `height` is read).
 * @param {{height:number}} dims
 * @return {{palm_length:number, palm_width:number, palm_thickness:number, fingers:Object<string, {base:number[], lengths:number[], radii:number[], spread:number}>}}
 */
export function handDimensions(dims) {
    const h = dims.height;
    const palmLength = LAYOUT.palm_length * h;
    const palmWidth = LAYOUT.palm_width * h;
    const palmThickness = LAYOUT.palm_thickness * h;
    const fingers = {};
    for (const finger of FINGERS) {
        const layout = LAYOUT.fingers[finger];
        fingers[finger] = {
            base: [layout.base[0] * palmThickness, layout.base[1] * palmLength, layout.base[2] * palmWidth],
            lengths: layout.lengths.map((value) => value * h),
            radii: layout.radii.map((value) => value * h),
            spread: layout.spread,
        };
    }
    return { palm_length: palmLength, palm_width: palmWidth, palm_thickness: palmThickness, fingers };
}

/**
 * Joint angles (degrees) of `grip` blended from `from` by weight (0 = from, 1 = grip).
 * @param {string|null} grip
 * @param {number} weight
 * @param {string|null} from
 * @param {object|null} profile opt-in pose overrides; omitted grip names use the original poses
 * @return {{thumb:number[], index:number[], middle:number[], ring:number[], little:number[]}}
 * @throws {Error} when a grip name is not in GRIPS
 */
export function gripAngles(grip, weight = 1, from = REST_GRIP, profile = null) {
    const targetKey = grip === null || grip === undefined ? REST_GRIP : grip;
    const baseKey = from === null || from === undefined ? REST_GRIP : from;
    const target = profile?.[targetKey] || GRIP_POSES[targetKey];
    const base = profile?.[baseKey] || GRIP_POSES[baseKey];
    if (!target) throw new Error(`unknown grip: ${grip}`);
    if (!base) throw new Error(`unknown grip: ${from}`);
    const w = Number.isFinite(weight) ? Math.min(1, Math.max(0, weight)) : 0;
    const out = {};
    for (const finger of FINGERS) out[finger] = base[finger].map((value, i) => value + (target[finger][i] - value) * w);
    return out;
}

/**
 * @param {number} x
 * @param {number} y
 * @param {number} z
 * @param {number} deg
 * @return {THREE.Quaternion}
 */
function axisQuaternion(x, y, z, deg) {
    return new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(x, y, z), deg * DEG);
}

/**
 * Local transforms of the three joints of a finger (relative to the hand bone, then to the previous joint) and the
 * fingertip offset in the last joint.
 * @param {string} finger
 * @param {number[]} angles
 * @param {number} sign +1 left, -1 right
 * @param {object} hand handDimensions()
 * @return {{joints:{position:THREE.Vector3, quaternion:THREE.Quaternion}[], tip:THREE.Vector3}}
 */
function fingerTransforms(finger, angles, sign, hand) {
    const layout = hand.fingers[finger];
    const lengths = layout.lengths;
    let q0;
    let q1;
    let q2;
    if (finger === 'thumb') {
        q0 = axisQuaternion(0, 1, 0, -sign * angles[1]).multiply(axisQuaternion(1, 0, 0, -angles[0])).multiply(axisQuaternion(0, 1, 0, sign * angles[2]));
        q1 = axisQuaternion(1, 0, 0, angles[3]);
        q2 = axisQuaternion(1, 0, 0, angles[4]);
    } else {
        q0 = axisQuaternion(1, 0, 0, layout.spread * angles[0]).multiply(axisQuaternion(0, 0, 1, -sign * angles[1]));
        q1 = axisQuaternion(0, 0, 1, -sign * angles[2]);
        q2 = axisQuaternion(0, 0, 1, -sign * angles[3]);
    }
    return {
        joints: [
            { position: new THREE.Vector3(-sign * layout.base[0], layout.base[1], layout.base[2]), quaternion: q0 },
            { position: new THREE.Vector3(0, -lengths[0], 0), quaternion: q1 },
            { position: new THREE.Vector3(0, -lengths[1], 0), quaternion: q2 },
        ],
        tip: new THREE.Vector3(0, -lengths[2], 0),
    };
}

/**
 * Palm frame in the hand bone frame (see the module doc).
 * @param {string} side
 * @param {{height:number}} dims
 * @return {THREE.Matrix4}
 */
export function palmMatrix(side, dims) {
    const sign = sideSign(side);
    const hand = handDimensions(dims);
    const x = new THREE.Vector3(-sign, 0, 0);
    const y = new THREE.Vector3(0, -sign, 0);
    const z = new THREE.Vector3(0, 0, 1);
    return new THREE.Matrix4().makeBasis(x, y, z).setPosition(-sign * hand.palm_thickness / 2, -hand.palm_length / 2, 0);
}

/**
 * @param {THREE.Matrix4|number[]} value
 * @return {THREE.Matrix4}
 */
function matrixOf(value) {
    return value instanceof THREE.Matrix4 ? value.clone() : new THREE.Matrix4().fromArray(value);
}

/**
 * World palm frame of a solved hand bone (world matrix of `bones.hand_l|hand_r`).
 * @param {THREE.Matrix4|number[]} handBone
 * @param {string} side
 * @param {{height:number}} dims
 * @return {THREE.Matrix4}
 */
export function palmFrame(handBone, side, dims) {
    return matrixOf(handBone).multiply(palmMatrix(side, dims));
}

/**
 * World palm frame of a built mannequin's hand, read from its hand bone as last placed by applyCharacterPose
 * (the attachment parent of an object held in that hand).
 * @param {{bones:Object<string, THREE.Object3D>, dims:{height:number}}} mannequin
 * @param {string} side
 * @return {THREE.Matrix4}
 */
export function handFrame(mannequin, side) {
    const key = handKey(side);
    const bone = mannequin.bones[key];
    bone.updateWorldMatrix(true, false);
    return bone.matrixWorld.clone().multiply(palmMatrix(key, mannequin.dims));
}

/**
 * Forward kinematics of a posed hand: palm frame, the world matrix of every finger joint and the fingertips.
 * @param {THREE.Matrix4|number[]} handBone world matrix of the hand bone
 * @param {string} side
 * @param {{height:number}} dims
 * @param {string|null} grip
 * @param {number} weight
 * @param {string|null} from
 * @param {object|null} profile opt-in pose overrides (the original poses remain the default)
 * @return {{palm:number[], joints:Object<string, number[][]>, tips:Object<string, number[]>}}
 */
export function handPose(handBone, side, dims, grip = REST_GRIP, weight = 1, from = REST_GRIP, profile = null) {
    const sign = sideSign(side);
    const hand = handDimensions(dims);
    const bone = matrixOf(handBone);
    const angles = gripAngles(grip, weight, from, profile);
    const joints = {};
    const tips = {};
    const unit = new THREE.Vector3(1, 1, 1);
    for (const finger of FINGERS) {
        const transforms = fingerTransforms(finger, angles[finger], sign, hand);
        let world = bone;
        joints[finger] = [];
        for (const joint of transforms.joints) {
            world = new THREE.Matrix4().multiplyMatrices(world, new THREE.Matrix4().compose(joint.position, joint.quaternion, unit));
            joints[finger].push(world.toArray());
        }
        tips[finger] = transforms.tip.clone().applyMatrix4(world).toArray();
    }
    return { palm: bone.clone().multiply(palmMatrix(side, dims)).toArray(), joints, tips };
}

/**
 * Fingertip of a grip in the palm frame (a palm-local point to place with `solveCharacter` options.palms).
 * @param {string|null} grip
 * @param {string} finger one of FINGERS
 * @param {string} side
 * @param {{height:number}} dims
 * @param {number} weight
 * @param {string|null} from
 * @param {object|null} profile opt-in pose overrides
 * @return {number[]}
 * @throws {Error} when the finger is not in FINGERS
 */
export function fingerTip(grip, finger, side, dims, weight = 1, from = REST_GRIP, profile = null) {
    if (!FINGERS.includes(finger)) throw new Error(`unknown finger: ${finger}`);
    const tip = handPose(new THREE.Matrix4(), side, dims, grip, weight, from, profile).tips[finger];
    return new THREE.Vector3().fromArray(tip).applyMatrix4(palmMatrix(side, dims).invert()).toArray();
}

/**
 * Capsule whose joint ends are round (joint spheres) and whose last segment ends exactly at the fingertip.
 * @param {number} radius
 * @param {number} length
 * @param {boolean} distal
 * @return {THREE.BufferGeometry}
 */
function segmentGeometry(radius, length, distal) {
    const body = Math.max(distal ? length - radius : length, 0.0005);
    const geometry = new THREE.CapsuleGeometry(radius, body, 3, 8);
    geometry.translate(0, -body / 2, 0);
    return geometry;
}

/**
 * Builds a hand: the palm mesh is the returned object (placed by the hand bone matrix); finger joints are children
 * posed by `applyGrip`; a palm-frame anchor and glove shells (swapped in by `setHandGlove`) come with it.
 * Built in the rest grip.
 * @param {string} side
 * @param {{height:number}} dims
 * @param {{name?:string, skin?:THREE.Material, glove?:THREE.Material}} options
 * @return {THREE.Mesh}
 */
export function buildHand(side, dims, options = {}) {
    const key = handKey(side);
    const sign = sideSign(side);
    const hand = handDimensions(dims);
    const h = dims.height;
    const name = options.name || key;
    const skin = options.skin || new THREE.MeshStandardMaterial({ color: '#c8b49c', roughness: 0.75, metalness: 0, name: `${name}-skin` });
    const glove = options.glove || new THREE.MeshStandardMaterial({ color: '#2e2a27', roughness: 0.9, metalness: 0, name: `${name}-glove` });
    const palmSkin = new THREE.BoxGeometry(hand.palm_thickness, hand.palm_length, hand.palm_width).translate(0, -hand.palm_length / 2, 0);
    const palmGlove = new THREE.BoxGeometry(hand.palm_thickness * 1.22, hand.palm_length + 0.006 * h, hand.palm_width * 1.08).translate(0, -hand.palm_length / 2 + 0.003 * h, 0);
    const root = new THREE.Mesh(palmSkin, skin);
    root.name = name;
    root.matrixAutoUpdate = false;
    root.userData = { hand: key };
    const segments = [{ mesh: root, skin: palmSkin, glove: palmGlove }];
    const joints = {};
    const tips = {};
    for (const finger of FINGERS) {
        const layout = hand.fingers[finger];
        joints[finger] = [];
        let parent = root;
        for (let i = 0; i < 3; i++) {
            const joint = new THREE.Object3D();
            joint.name = `${name}.${finger}.${i}`;
            parent.add(joint);
            const distal = i === 2;
            const skinGeometry = segmentGeometry(layout.radii[i], layout.lengths[i], distal);
            const gloveGeometry = segmentGeometry(layout.radii[i] * 1.16, layout.lengths[i], distal);
            const mesh = new THREE.Mesh(skinGeometry, skin);
            mesh.name = `${name}.${finger}.${i}.mesh`;
            joint.add(mesh);
            segments.push({ mesh, skin: skinGeometry, glove: gloveGeometry });
            joints[finger].push(joint);
            parent = joint;
        }
        const tip = new THREE.Object3D();
        tip.name = `${name}.${finger}.tip`;
        tip.position.set(0, -layout.lengths[2], 0);
        parent.add(tip);
        tips[finger] = tip;
    }
    const cuff = new THREE.Mesh(new THREE.CylinderGeometry(0.03 * h, 0.028 * h, 0.032 * h, 14).translate(0, 0.012 * h, 0), glove);
    cuff.name = `${name}.cuff`;
    cuff.visible = false;
    root.add(cuff);
    const palm = new THREE.Object3D();
    palm.name = `${name}.palm`;
    palm.matrixAutoUpdate = false;
    palm.matrix.copy(palmMatrix(side, dims));
    root.add(palm);
    Object.defineProperty(root, 'handRig', {
        value: { side: key, sign, dims: { height: h }, joints, tips, palm, cuff, segments, materials: { skin, glove }, gloved: false },
        enumerable: false,
    });
    applyGrip(root, REST_GRIP, 1);
    return root;
}

/**
 * Poses the fingers of a built hand: `grip` blended from `from` by weight. A pure function of its arguments: the
 * previous pose of the hand is never read.
 * @param {THREE.Object3D} handObject a buildHand() result
 * @param {string|null} grip
 * @param {number} weight
 * @param {string|null} from
 * @param {object|null} profile opt-in pose overrides
 * @return {{thumb:number[], index:number[], middle:number[], ring:number[], little:number[]}|null} the angles applied; null for a hand without fingers
 * @throws {Error} when a grip name is not in GRIPS
 */
export function applyGrip(handObject, grip, weight = 1, from = REST_GRIP, profile = null) {
    const angles = gripAngles(grip, weight, from, profile);
    const rig = handObject ? handObject.handRig : null;
    if (!rig) return null;
    const hand = handDimensions(rig.dims);
    for (const finger of FINGERS) {
        const transforms = fingerTransforms(finger, angles[finger], rig.sign, hand);
        transforms.joints.forEach((transform, i) => {
            const joint = rig.joints[finger][i];
            joint.position.copy(transform.position);
            joint.quaternion.copy(transform.quaternion);
            joint.matrixWorldNeedsUpdate = true;
        });
    }
    return angles;
}

/**
 * Shows or hides the glove shells of a built hand (the skin geometry and the glove shell geometry swap; the cuff
 * shows with the glove).
 * @param {THREE.Object3D} handObject a buildHand() result
 * @param {boolean} on
 * @return {boolean} false for a hand without fingers
 */
export function setHandGlove(handObject, on) {
    const rig = handObject ? handObject.handRig : null;
    if (!rig) return false;
    const gloved = Boolean(on);
    for (const segment of rig.segments) {
        segment.mesh.geometry = gloved ? segment.glove : segment.skin;
        segment.mesh.material = gloved ? rig.materials.glove : rig.materials.skin;
    }
    rig.cuff.visible = gloved;
    rig.gloved = gloved;
    return true;
}
