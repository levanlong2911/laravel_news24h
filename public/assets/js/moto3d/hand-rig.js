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
 * y x palm length, z x palm width). Segment lengths and radii in units of the height. palm_skin, palm_rows and
 * the flesh of a finger are measured on the hands of the character meshes (character-skin.js) in units of the height: how
 * far their skin stands off the hand bone where the palm lies on a thing; cuts across the palm from the wrist to the
 * knuckles, each [along, [across, back, front] five times from the little finger to the thumb], back and front toward the
 * palm from the bone; and, segment by segment, how far toward the palm the middle of a finger lies off the line of its
 * joints and how thick it is about that middle (half of it).
 * @var {object}
 */
const LAYOUT = Object.freeze({
    palm_length: 0.056,
    palm_width: 0.048,
    palm_thickness: 0.017,
    palm_skin: 0.0148,
    palm_rows: [
        [0.002, [[-0.0145, 0, 0.003], [-0.008, -0.0075, 0.0098], [0, -0.0091, 0.01], [0.008, -0.009, 0.0092], [0.0142, 0, 0.003]]],
        [0.014, [[-0.0183, 0.002, 0.008], [-0.01, -0.007, 0.0125], [0, -0.0089, 0.0129], [0.01, -0.008, 0.015], [0.0215, 0.0043, 0.0133]]],
        [0.034, [[-0.023, 0.005, 0.01], [-0.012, -0.0035, 0.0113], [0, -0.0061, 0.0108], [0.012, -0.004, 0.015], [0.024, 0.005, 0.017]]],
        [0.054, [[-0.026, 0.005, 0.0105], [-0.013, -0.0018, 0.011], [0, -0.0026, 0.0132], [0.012, -0.0005, 0.0127], [0.0225, 0.003, 0.0115]]],
    ],
    fingers: {
        thumb: { base: [0.3, -0.14, 0.36], lengths: [0.024, 0.0185, 0.0155], radii: [0.0068, 0.0059, 0.0055], flesh: [[0.0023, 0.0102], [0, 0.0069], [0.0011, 0.0049]], spread: 0 },
        index: { base: [0, -0.97, 0.375], lengths: [0.02, 0.0126, 0.0098], radii: [0.005, 0.0046, 0.0043], flesh: [[0.0034, 0.0053], [0.003, 0.0048], [0.0023, 0.004]], spread: -1 },
        middle: { base: [0, -1, 0.125], lengths: [0.0215, 0.0135, 0.0105], radii: [0.0051, 0.0047, 0.0044], flesh: [[0.0054, 0.007], [0.0031, 0.0046], [0.0025, 0.0038]], spread: -1 },
        ring: { base: [0, -0.97, -0.125], lengths: [0.0204, 0.0128, 0.01], radii: [0.0048, 0.0045, 0.0042], flesh: [[0.005, 0.0064], [0.003, 0.0042], [0.0021, 0.0036]], spread: 1 },
        little: { base: [0, -0.9, -0.375], lengths: [0.0166, 0.0104, 0.0081], radii: [0.0043, 0.004, 0.0037], flesh: [[0.0027, 0.0048], [0.0018, 0.0036], [0.0014, 0.003]], spread: 1 },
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
 * The skin of a right hand as the character meshes wear it (character-skin.js), a sample for every patch of it, by the
 * joint it moves with: `hand` the hand bone, else the finger and the number of its joint (handPose()). Each is
 * [x, y, z, nx, ny, nz, area] in the frame of that joint: where it lies in ten-thousandths of the height (x toward the
 * palm), which way it faces in hundredths, and the area it stands for in millionths of the height squared. A left hand is
 * its mirror over x.
 * @var {Object<string, number[][]>}
 */
export const HAND_SKIN = deepFreeze({
    hand: [
        [7, -455, -175, -90, -10, -43, 81], [44, -61, 3, 74, 54, 41, 67], [-11, -365, 189, 24, 77, -58, 18], [123, -225, -154, 94, 8, -34, 119],
        [129, -532, 60, 98, -15, 10, 77], [-76, -246, -23, -99, -5, -11, 115], [130, -170, 48, 99, -3, -13, 98], [-32, -461, 34, -96, -26, 11, 138],
        [120, -475, -98, 100, 4, 0, 115], [-45, -218, 147, -78, 22, 59, 134], [71, -464, 190, -16, -5, 99, 86], [-5, -296, -190, -73, -2, -69, 128],
        [-29, -105, -80, -74, 57, -37, 110], [81, -334, 72, 3, 52, 85, 41], [-57, -114, 53, -94, 26, 23, 150], [99, -348, -220, 38, 12, -92, 81],
        [-32, -372, 163, -87, -30, 39, 107], [121, -431, 78, 98, 18, 2, 121], [81, -60, -66, 72, 70, -1, 85], [-2, -512, 72, -91, -41, -3, 65],
        [-33, -66, 1, -61, 55, -57, 36], [-44, -378, -73, -96, -20, -18, 162], [102, -279, -8, 98, -20, -6, 111], [122, -441, -182, 97, -11, -21, 73],
        [37, -77, 58, 79, 62, 4, 43], [-10, -491, -46, -98, -17, -12, 69], [42, -155, 164, 29, 74, 61, 110], [25, -223, -201, -5, 21, -98, 107],
        [125, -487, -17, 99, 10, -7, 104], [-61, -231, 98, -98, -7, 18, 104], [116, -523, 145, 90, -9, 42, 65], [41, -415, -230, -21, 12, -97, 72],
        [-3, -461, 160, -87, -24, 42, 79], [-10, -530, 24, -87, -27, 41, 38], [19, -133, -160, -45, 48, -75, 89], [-60, -319, 44, -98, -18, 12, 104],
        [103, -129, 45, 36, 76, 53, 79], [-51, -244, -117, -89, 9, -44, 153], [-9, -17, 15, -84, 42, 35, 58], [114, -347, -121, 99, -2, 15, 180],
        [27, -39, -68, 1, 88, -47, 38], [-9, -382, -169, -89, -13, -44, 79], [7, -100, 110, 5, 72, 69, 81], [67, -418, 155, 36, 69, 63, 98],
        [67, -88, -123, 41, 62, -68, 102], [119, -195, -38, 99, -5, 9, 134], [100, -365, 12, 99, 11, -11, 114], [-28, -432, -77, -96, -26, -10, 85],
    ],
    thumb_0: [
        [30, -239, -135, -24, 59, 77, 23], [26, -72, -53, 79, 45, 42, 61], [-67, -206, 1, -19, -5, 98, 95], [56, -206, -119, 76, -39, -52, 113],
        [40, -174, -12, 84, -23, 49, 182],
    ],
    thumb_1: [
        [-8, -196, -47, 66, -9, 75, 91], [-27, -96, -105, -84, 38, -39, 35], [-76, -203, -117, -51, 12, -85, 77], [-22, -87, -16, -1, -29, 96, 87],
        [-19, -179, -114, 67, 2, -74, 84], [-84, -164, -69, -79, -16, 60, 136], [-91, -65, -47, -13, 73, -68, 60], [11, -103, -72, 96, -27, -6, 99],
    ],
    thumb_2: [
        [-82, -121, -72, -90, -1, 45, 64], [4, -136, -95, 97, -11, -20, 60], [-54, -162, -103, -15, -42, -89, 134], [-28, -148, -48, 18, -1, 98, 96],
    ],
    index_0: [
        [36, -125, -6, -52, 3, 85, 63], [112, -76, -36, 99, -13, 6, 109], [21, -76, -53, -97, -12, -22, 91], [59, -119, -91, 4, -8, -100, 74],
        [51, -47, 3, -11, -3, 99, 69],
    ],
    index_1: [
        [35, -17, -6, -51, 0, 86, 92], [77, -17, -86, 54, -8, -84, 81], [26, -15, -70, -84, -2, -54, 87], [95, -22, -12, 93, -12, 34, 92],
    ],
    index_2: [
        [14, -38, -40, -99, -5, 11, 80], [73, -51, -31, 90, -43, 7, 76], [42, -23, 1, -5, -9, 99, 52], [53, -32, -76, 13, -15, -98, 61],
    ],
    middle_0: [
        [10, -142, -15, -42, 5, 90, 80], [109, -50, -78, 82, -34, -46, 87], [24, -53, -16, -69, -10, 72, 82], [22, -109, -96, -47, 3, -88, 121],
        [82, -153, -64, 97, -24, -1, 65], [88, -54, -9, 71, -39, 59, 81], [5, -14, -92, -81, -25, -53, 63],
    ],
    middle_1: [
        [-5, -51, -37, -89, -3, 46, 100], [18, -49, -92, -29, -4, -96, 111], [71, -60, -63, 99, -9, -9, 104], [49, -60, -11, 43, -9, 90, 65],
    ],
    middle_2: [
        [-12, -46, -61, -98, 5, -18, 86], [32, -65, -27, 76, -39, 52, 54], [36, -63, -81, 58, -32, -75, 80], [9, -42, -18, -18, -8, 98, 50],
    ],
    ring_0: [
        [7, -72, -11, -68, 4, 73, 103], [54, -25, -91, 30, -36, -88, 84], [1, -47, -73, -83, -5, -56, 87], [65, -109, -76, 51, -11, -85, 58],
        [73, -72, -11, 87, -33, 36, 98],
    ],
    ring_1: [
        [13, 7, -79, -59, -1, -81, 91], [53, 5, -13, 77, -8, 63, 81], [-1, 9, -18, -76, -6, 65, 93], [57, 9, -75, 81, -8, -58, 70],
    ],
    ring_2: [
        [-11, -22, -54, -97, 3, -26, 76], [41, -33, -33, 77, -44, 47, 67], [26, -24, -77, 56, -23, -80, 67], [-1, 0, -13, -39, 3, 92, 49],
    ],
    little_0: [
        [18, -28, -11, -85, 0, 52, 60], [96, -10, -24, 84, -30, -44, 57], [81, -62, -13, 88, -15, 44, 49], [45, -24, -60, -35, -2, -94, 83],
    ],
    little_1: [
        [39, 37, -54, -41, -1, -91, 48], [52, 32, 9, 29, -11, 95, 39], [74, 30, -40, 96, -14, -26, 41], [18, 38, -12, -91, -2, 42, 38],
    ],
    little_2: [
        [45, 46, -56, 23, -17, -96, 44], [68, 63, -12, 82, -6, 57, 39], [53, 4, -13, 36, -74, 57, 21], [16, 51, -24, -99, -8, 14, 52],
    ],
});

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
 * @return {{palm_length:number, palm_width:number, palm_thickness:number, palm_skin:number, palm_rows:Array<[number, number[][]]>, fingers:Object<string, {base:number[], lengths:number[], radii:number[], flesh:number[][], spread:number}>}}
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
            flesh: layout.flesh.map((row) => row.map((value) => value * h)),
            spread: layout.spread,
        };
    }
    return { palm_length: palmLength, palm_width: palmWidth, palm_thickness: palmThickness, palm_skin: LAYOUT.palm_skin * h, palm_rows: LAYOUT.palm_rows.map(([along, row]) => [along * h, row.map((cut) => cut.map((value) => value * h))]), fingers };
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
 * Palm frame in the hand bone frame with its origin on the skin of the character meshes instead of the palm of the rig.
 * @param {string} side
 * @param {{height:number}} dims
 * @return {THREE.Matrix4}
 */
export function skinMatrix(side, dims) {
    const hand = handDimensions(dims);
    return palmMatrix(side, dims).setPosition(-sideSign(side) * hand.palm_skin, -hand.palm_length / 2, 0);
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

/** @var {number} the step the place of a bar in a closed hand is looked for with, in metres */
const BAR_STEP_M = 0.001;

/**
 * Where the middle of a bar that runs across the hand lies in the palm frame when the hand is closed on it: against the
 * skin of the palm, or as near to it as the closed fingers leave it room, no deeper than the palm of the rig, and there
 * as far toward the fingers as they let it; over the middle of the palm of the rig when they leave no room.
 * @param {string} side
 * @param {{height:number}} dims
 * @param {string|null} grip
 * @param {number} radius of the bar, in metres
 * @return {number[]}
 */
export function barPocket(side, dims, grip, radius) {
    const sign = sideSign(side);
    const hand = handDimensions(dims);
    const pose = handPose(new THREE.Matrix4(), side, dims, grip, 1, null);
    const inverse = new THREE.Matrix4().fromArray(pose.palm).invert();
    const flat = (matrix) => { const at = new THREE.Vector3(...matrix).applyMatrix4(inverse); return [at.x, at.y * sign]; };
    const bones = FINGERS.filter((finger) => finger !== 'thumb').flatMap((finger) => {
        const ends = [...pose.joints[finger].map((joint) => joint.slice(12, 15)), pose.tips[finger]].map(flat);
        return ends.slice(1).map((end, k) => ({ from: ends[k], to: end, radius: hand.fingers[finger].radii[Math.min(k, hand.fingers[finger].radii.length - 1)] }));
    });
    const clear = (at) => bones.every(({ from, to, radius: thick }) => {
        const way = [to[0] - from[0], to[1] - from[1]];
        const share = THREE.MathUtils.clamp(((at[0] - from[0]) * way[0] + (at[1] - from[1]) * way[1]) / Math.max(1e-12, way[0] ** 2 + way[1] ** 2), 0, 1);
        return Math.hypot(at[0] - from[0] - way[0] * share, at[1] - from[1] - way[1] * share) >= radius + thick;
    });
    for (let off = hand.palm_skin - hand.palm_thickness / 2; off > 0; off -= BAR_STEP_M) for (let along = hand.palm_length / 2; along > 0; along -= BAR_STEP_M) if (clear([radius + off, along])) return [radius + off, along * sign, 0];
    for (let along = hand.palm_length / 2; along > 0; along -= BAR_STEP_M) if (clear([radius, along])) return [radius, along * sign, 0];
    return [radius, 0, 0];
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
