import * as THREE from '../../vendor/three/three.module.js';

/**
 * @param {number} value
 * @return {number} smoothstep of value clamped to [0, 1]
 */
function smooth(value) {
    const u = Math.max(0, Math.min(1, value));
    return u * u * (3 - 2 * u);
}

/**
 * The seated support (posture sit_chair) that holds a person at a time: one that holds the whole shot, else one whose span
 * holds the time; with `weight` 0–1 while they sit down (transition) or stand up (transition_out), 1 between.
 * @param {object|null} execution
 * @param {string} actor CHnn
 * @param {number} t ms
 * @return {object|null} the constraint (with weight when it has a transition), null when none holds them
 */
export function workSupport(execution, actor, t) {
    const row = (execution?.constraints || []).find((row) => row.kind === 'support'
        && row.subject === `character:${actor}` && row.params?.posture === 'sit_chair'
        && (row.params.throughout_shot === true || (row.start_ms <= t && row.end_ms >= t)) && Array.isArray(row.params.position)) || null;
    if (!row) return null;
    if (!row.params.transition && !row.params.transition_out) return row;
    const transition = row.params.transition;
    const enter = transition ? smooth((t - transition[0]) / Math.max(1, transition[1] - transition[0])) : 1;
    const exit = row.params.transition_out;
    const leave = exit ? 1 - smooth((t - exit[0]) / Math.max(1, exit[1] - exit[0])) : 1;
    return { ...row, weight: Math.min(enter, leave) };
}

/** @var {{period_s:number, rad:number}} the seconds of one breath of a seated person, and the most it tips the pelvis forward, in radians */
const BREATH = { period_s: 2, rad: 0.008 };

/**
 * @param {number} t ms
 * @return {number} how far a breath tips the pelvis at the time, in degrees: up linearly to BREATH.rad at half the period and back, from 0 ms (a pure function of time, so a backward seek reads the same)
 */
function breathDeg(t) {
    const u = (Math.max(0, t) / 1000) % BREATH.period_s;
    return THREE.MathUtils.radToDeg(BREATH.rad * (1 - Math.abs(u - BREATH.period_s / 2) / (BREATH.period_s / 2)));
}

/**
 * The targets of a person sitting to work at the seat of a support: pelvis on the seat, hands before them at work height,
 * feet planted in front, the pelvis tipped by breathDeg().
 * @param {{height:number, ankle_height:number}} dims
 * @param {THREE.Matrix4} root the root of the person
 * @param {object} support workSupport()
 * @param {number} t ms
 * @return {object} pose targets in the world
 */
export function seatedWorkTargets(dims, root, support, t) {
    const p = support.params;
    const ground = p.position[1];
    const hip = ground + p.seat_height_m + 0.035 * dims.height;
    const local = (v) => new THREE.Vector3(...v).applyMatrix4(root).toArray();
    return {
        pelvis: local([0, hip - ground, 0]), pitch_deg: 5 + breathDeg(t),
        hand_l: local([0.16 * dims.height, p.seat_height_m + 0.19 * dims.height, 0.20 * dims.height]),
        hand_r: local([-0.16 * dims.height, p.seat_height_m + 0.19 * dims.height, 0.20 * dims.height]),
        foot_l: local([0.10 * dims.height, dims.ankle_height, 0.22 * dims.height]),
        foot_r: local([-0.10 * dims.height, dims.ankle_height, 0.22 * dims.height]),
    };
}

/** Draw only the chairs explicitly established by seated blocking; dimensions are the recorded production choice. */
export function buildWorkSeats(execution) {
    const root = new THREE.Group();
    root.name = 'execution_work_supports';
    const geometry = new THREE.BoxGeometry(1, 1, 1);
    const material = new THREE.MeshStandardMaterial({ color: '#536779', roughness: 0.85 });
    const actors = new Set();
    for (const row of execution?.constraints || []) {
        if (row.kind !== 'support' || row.params?.posture !== 'sit_chair' || row.params.seat_ref || actors.has(row.subject)) continue;
        actors.add(row.subject);
        const p = row.params;
        const chair = new THREE.Group();
        chair.position.fromArray(p.position);
        chair.rotation.y = THREE.MathUtils.degToRad(p.heading_deg);
        const box = (size, position) => {
            const mesh = new THREE.Mesh(geometry, material);
            mesh.scale.fromArray(size); mesh.position.fromArray(position);
            mesh.castShadow = true; mesh.receiveShadow = true; chair.add(mesh);
        };
        box([0.45, 0.05, 0.43], [0, p.seat_height_m - 0.025, 0]);
        box([0.44, 0.43, 0.045], [0, p.seat_height_m + 0.21, -0.21]);
        for (const x of [-0.18, 0.18]) for (const z of [-0.17, 0.17]) box([0.035, p.seat_height_m, 0.035], [x, p.seat_height_m / 2, z]);
        root.add(chair);
    }
    return { root, dispose() { geometry.dispose(); material.dispose(); } };
}
