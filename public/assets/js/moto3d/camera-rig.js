import * as THREE from '../../vendor/three/three.module.js';
import { ease, hash32, interpolateSorted, progress, shakeNoise, sortKeys } from './interpolation.js';
import { azimuthToDirection, rotateByHeading } from './coordinates.js';
import CameraControls from '../../vendor/camera-controls/camera-controls.module.js';

export const CAMERA_CONTROL_ENGINE = 'camera-controls-2.10.1';
CameraControls.install({ THREE });
const renderControls = new WeakMap();

/** Camera-controls needs only rectangle storage without a DOM; keep the Node compatibility shim constructor-local. */
export function createCameraControls(camera, element) {
    const missingRect = typeof globalThis.DOMRect === 'undefined';
    if (missingRect) globalThis.DOMRect = class {
        constructor(x = 0, y = 0, width = 0, height = 0) { Object.assign(this, { x, y, width, height }); }
        get top() { return this.y; } get left() { return this.x; }
        get right() { return this.x + this.width; } get bottom() { return this.y + this.height; }
    };
    try { return new CameraControls(camera, element); }
    finally { if (missingRect) delete globalThis.DOMRect; }
}

export function disposeCameraControls(camera) {
    renderControls.get(camera)?.dispose();
    renderControls.delete(camera);
}

/**
 * One camera track engine. `camera.functions` of a Moto3DShotPlan compile into position / look_at / focal_mm / focus_m /
 * aperture evaluated analytically at any time; explicit `tracks` with target "camera" override the property they key.
 * Functions apply in start order on the running camera state; each one reaches its `to` value at end_ms and holds it.
 * Lens: vertical FOV from focal mm and film_gauge_mm on the larger frame axis (Three.js filmGauge semantics), so a 9:16
 * portrait frame with a 36 mm gauge has a 36 mm vertical film extent.
 * Params (`camera_params` of Moto3DShotPlan@1.0.0; metres, degrees; `ease` "linear"|"smooth", left out = linear time):
 * static {}; pan, tilt {look_from, look_to}: the camera stays, its look turns from one point to the other;
 * dolly, truck, pedestal, crane, macro_slide {from, to, look_at|null}: the camera moves from -> to, looking at look_at, or
 * keeping the look direction it had when the function started when look_at is null;
 * orbit {center, radius_m, from_deg, to_deg, height_m}: world azimuth from_deg -> to_deg around center at radius_m
 * (horizontal), camera Y = height_m above the floor, looking at center;
 * tracking {target, offset, look_offset?}: camera = target point + offset (world axes), looking at target + look_offset;
 * follow {target, offset}: camera = target point + offset turned by the target heading, looking at the target point;
 * pov {rig, offset, look_offset}: camera and look point at offset / look_offset in the rig frame (vehicle space, the part
 * frame, or a character's root frame: ground under the pelvis, facing its heading);
 * rack_focus {from_m, to_m}; handheld {amplitude_m, amplitude_deg, frequency_hz} seeded by output.seed; zoom {from_mm, to_mm}.
 * Target point: vehicle = centre of its rest box, part = centre of its extent, character = chest, effector = its position.
 */

/** @var {string[]} */
export const CAMERA_FUNCTION_KINDS = ['static', 'pan', 'tilt', 'dolly', 'truck', 'pedestal', 'orbit', 'tracking', 'crane',
    'follow', 'pov', 'macro_slide', 'rack_focus', 'handheld', 'zoom'];

/** @var {string[]} */
export const CAMERA_TRACK_PROPERTIES = ['position', 'look_at', 'focal_mm', 'focus_m', 'aperture'];

/** @var {string[]} the kinds of a camera function that set the position, the look or the focal length of the camera */
export const CAMERA_PLACING_KINDS = ['pan', 'tilt', 'dolly', 'truck', 'pedestal', 'crane', 'macro_slide', 'orbit', 'tracking', 'follow', 'pov', 'zoom'];

/** @var {string[]} the camera track properties frame 0 is held to `camera.start` on */
export const OPENING_TRACK_PROPERTIES = ['position', 'look_at', 'focal_mm'];

/** @var {number} */
export const DEFAULT_FILM_GAUGE_MM = 36;

/**
 * Vertical field of view (degrees) of a focal length on a film gauge that spans the larger frame axis.
 * @param {number} focalMm
 * @param {number} filmGaugeMm
 * @param {number} aspect width / height
 * @return {number}
 */
export function verticalFovDeg(focalMm, filmGaugeMm = DEFAULT_FILM_GAUGE_MM, aspect = 9 / 16) {
    const filmHeight = filmGaugeMm / Math.max(aspect, 1);
    return (2 * Math.atan(filmHeight / (2 * focalMm)) * 180) / Math.PI;
}

/**
 * Horizontal field of view (degrees).
 * @param {number} focalMm
 * @param {number} filmGaugeMm
 * @param {number} aspect
 * @return {number}
 */
export function horizontalFovDeg(focalMm, filmGaugeMm = DEFAULT_FILM_GAUGE_MM, aspect = 9 / 16) {
    const filmWidth = filmGaugeMm * Math.min(aspect, 1);
    return (2 * Math.atan(filmWidth / (2 * focalMm)) * 180) / Math.PI;
}

/**
 * Sets a PerspectiveCamera from a camera state (gauge + focal through setFocalLength, never mm as degrees).
 * @param {THREE.PerspectiveCamera} camera
 * @param {{position:number[], look_at:number[], focal_mm:number, film_gauge_mm:number, roll_deg?:number}} state
 * @param {number} aspect
 * @return {THREE.PerspectiveCamera}
 */
export function applyCameraState(camera, state, aspect) {
    camera.aspect = aspect;
    camera.filmGauge = state.film_gauge_mm || DEFAULT_FILM_GAUGE_MM;
    camera.up.set(0, 1, 0);
    let controls = renderControls.get(camera);
    if (!controls) {
        controls = createCameraControls(camera);
        controls.enabled = false;
        controls.minDistance = 0;
        renderControls.set(camera, controls);
    }
    // No damping or previous-frame azimuth in a deterministic export; the authored path supplies all easing.
    controls.setLookAt(0, 0, 1, 0, 0, 0, false);
    controls.setLookAt(...state.position, ...state.look_at, false);
    controls.update(0);
    // Spherical controls avoid the poles; an authored top/bottom view must retain its exact coordinates.
    if (Math.hypot(state.position[0] - state.look_at[0], state.position[2] - state.look_at[2]) < 1e-9) {
        camera.position.fromArray(state.position);
        camera.lookAt(...state.look_at);
    }
    camera.userData.camera_engine = CAMERA_CONTROL_ENGINE;
    if (state.roll_deg) camera.rotateZ((state.roll_deg * Math.PI) / 180);
    camera.setFocalLength(state.focal_mm);
    camera.updateProjectionMatrix();
    camera.updateMatrixWorld(true);
    return camera;
}

/**
 * @param {number[]} a
 * @return {THREE.Vector3}
 */
function v3(a) {
    return new THREE.Vector3(a[0], a[1], a[2]);
}

/**
 * Compiles the camera block of a shot plan (sorted functions, explicit camera tracks, seed).
 * @param {object|null} plan
 * @param {{position:number[], look_at:number[], focal_mm:number}|null} fallbackStart
 * @return {object}
 */
export function compileCamera(plan, fallbackStart = null) {
    const camera = (plan && plan.camera) || {};
    const start = camera.start || fallbackStart || { position: [3, 1.4, 3], look_at: [0, 0.6, 0], focal_mm: 35, focus_m: null, aperture: null };
    const functions = (camera.functions || []).map((fn, index) => ({ ...fn, index, params: fn.params || {} }))
        .sort((a, b) => (a.start_ms - b.start_ms) || (a.index - b.index));
    const tracks = {};
    ((plan && plan.tracks) || []).forEach((track, index) => {
        if (track.target !== 'camera' || !CAMERA_TRACK_PROPERTIES.includes(track.property)) return;
        tracks[track.property] = { interpolation: track.interpolation, keys: sortKeys(track.keys), index };
    });
    return {
        film_gauge_mm: camera.film_gauge_mm || DEFAULT_FILM_GAUGE_MM,
        start: {
            position: [...start.position], look_at: [...start.look_at], focal_mm: start.focal_mm,
            focus_m: start.focus_m ?? null, aperture: start.aperture ?? null,
        },
        functions,
        tracks,
        seed: (plan && plan.output && Number.isInteger(plan.output.seed)) ? plan.output.seed : 0,
        aspect: plan && plan.output && plan.output.width && plan.output.height ? plan.output.width / plan.output.height : 9 / 16,
    };
}

/**
 * What sets the position, the look or the focal length of the camera at 0 ms beside `camera.start`, as JSON pointers
 * into the plan: every placing function that starts at 0 ms, in the order they apply, then every camera track of
 * position, look_at or focal_mm in the order of the plan (a track holds its first key from 0 ms on, wherever it lies).
 * static, rack_focus and handheld change none of the three at 0 ms.
 * @param {object} compiled from compileCamera
 * @return {string[]}
 */
export function openingDrivers(compiled) {
    const drivers = compiled.functions.filter((fn) => fn.start_ms <= 0 && CAMERA_PLACING_KINDS.includes(fn.kind)).map((fn) => `/camera/functions/${fn.index}`);
    const tracks = OPENING_TRACK_PROPERTIES.filter((property) => compiled.tracks[property]).map((property) => compiled.tracks[property].index).sort((a, b) => a - b);
    return [...drivers, ...tracks.map((index) => `/tracks/${index}`)];
}

/**
 * Direction from `from` to `to` turned by slerp between two directions, length lerped.
 * @param {THREE.Vector3} a
 * @param {THREE.Vector3} b
 * @param {number} u
 * @return {THREE.Vector3}
 */
function slerpDirection(a, b, u) {
    const la = a.length();
    const lb = b.length();
    if (la < 1e-9 || lb < 1e-9) return a.clone().lerp(b, u);
    const qa = new THREE.Quaternion();
    const qb = new THREE.Quaternion().setFromUnitVectors(a.clone().divideScalar(la), b.clone().divideScalar(lb));
    const q = qa.slerp(qb, u);
    return a.clone().divideScalar(la).applyQuaternion(q).multiplyScalar(la + (lb - la) * u);
}

/**
 * Evaluates the camera at t. `resolve(ref, timeMs)` returns {position, heading_deg, frame?:number[16]} of a target or rig.
 * @param {object} compiled from compileCamera
 * @param {number} t
 * @param {function(string, number): object|null} resolve
 * @param {number} upto number of functions to apply (internal: the state at a function start)
 * @return {{position:number[], look_at:number[], up:number[], roll_deg:number, focal_mm:number, focus_m:number|null, aperture:number|null, film_gauge_mm:number, fov_deg:number, active:string[]}}
 */
export function evaluateCamera(compiled, t, resolve = null, upto = Infinity) {
    let position = v3(compiled.start.position);
    let look = v3(compiled.start.look_at);
    let focal = compiled.start.focal_mm;
    let focus = compiled.start.focus_m;
    let aperture = compiled.start.aperture;
    let roll = 0;
    const active = [];
    const count = Math.min(upto, compiled.functions.length);
    for (let i = 0; i < count; i++) {
        const fn = compiled.functions[i];
        if (t < fn.start_ms) continue;
        const p = fn.params;
        const u = ease(progress(t, fn.start_ms, fn.end_ms), p.ease === undefined || p.ease === null ? 'linear' : p.ease);
        const tc = Math.min(t, fn.end_ms);
        if (t <= fn.end_ms) active.push(fn.kind);
        switch (fn.kind) {
            case 'pan':
            case 'tilt': {
                if (!p.look_from || !p.look_to) break;
                look = position.clone().add(slerpDirection(v3(p.look_from).sub(position), v3(p.look_to).sub(position), u));
                break;
            }
            case 'dolly':
            case 'truck':
            case 'pedestal':
            case 'crane':
            case 'macro_slide': {
                if (!p.from || !p.to) break;
                const next = v3(p.from).lerp(v3(p.to), u);
                if (Array.isArray(p.look_at)) {
                    look = v3(p.look_at);
                } else {
                    const before = evaluateCamera(compiled, fn.start_ms, resolve, i);
                    look = next.clone().add(v3(before.look_at).sub(v3(before.position)));
                }
                position = next;
                break;
            }
            case 'orbit': {
                if (!p.center) break;
                const azimuth = (p.from_deg ?? 0) + ((p.to_deg ?? 0) - (p.from_deg ?? 0)) * u;
                const dir = azimuthToDirection(azimuth);
                const radius = p.radius_m ?? position.distanceTo(v3(p.center));
                position = new THREE.Vector3(p.center[0] + dir[0] * radius, typeof p.height_m === 'number' ? p.height_m : position.y, p.center[2] + dir[2] * radius);
                look = v3(p.center);
                break;
            }
            case 'tracking':
            case 'follow': {
                if (!resolve || !p.target || !p.offset) break;
                const target = resolve(p.target, tc);
                if (!target) break;
                const offset = fn.kind === 'follow' ? rotateByHeading(p.offset, target.heading_deg || 0) : p.offset;
                const lookOffset = fn.kind === 'follow' ? rotateByHeading(p.look_offset || [0, 0, 0], target.heading_deg || 0) : p.look_offset || [0, 0, 0];
                look = v3(target.position).add(v3(lookOffset));
                position = v3(target.position).add(v3(offset));
                break;
            }
            case 'pov': {
                if (!resolve || !p.rig) break;
                const rig = resolve(p.rig, tc);
                if (!rig || !rig.frame) break;
                const frame = new THREE.Matrix4().fromArray(rig.frame);
                position = v3(p.offset || [0, 0, 0]).applyMatrix4(frame);
                look = v3(p.look_offset || [0, 0, 5]).applyMatrix4(frame);
                break;
            }
            case 'rack_focus': {
                if (typeof p.from_m !== 'number' || typeof p.to_m !== 'number') break;
                focus = p.from_m + (p.to_m - p.from_m) * u;
                break;
            }
            case 'zoom': {
                if (typeof p.from_mm !== 'number' || typeof p.to_mm !== 'number') break;
                focal = p.from_mm + (p.to_mm - p.from_mm) * u;
                break;
            }
            case 'handheld': {
                if (t > fn.end_ms) break;
                const edge = Math.min(150, (fn.end_ms - fn.start_ms) / 4);
                const w = Math.min(ease(progress(t, fn.start_ms, fn.start_ms + edge)), 1 - ease(progress(t, fn.end_ms - edge, fn.end_ms)));
                const amplitude = (typeof p.amplitude_m === 'number' ? p.amplitude_m : 0.006) * w;
                const rotation = ((typeof p.amplitude_deg === 'number' ? p.amplitude_deg : 0.35) * w * Math.PI) / 180;
                const x = (t / 1000) * (p.frequency_hz || 1.1);
                const seed = hash32(compiled.seed, fn.index);
                const offset = new THREE.Vector3(shakeNoise(seed, 1, x), shakeNoise(seed, 2, x), shakeNoise(seed, 3, x)).multiplyScalar(amplitude);
                const view = look.clone().sub(position);
                const distance = view.length();
                const right = view.clone().setY(0).lengthSq() > 1e-12 ? view.clone().setY(0).normalize().cross(new THREE.Vector3(0, 1, 0)).normalize() : new THREE.Vector3(-1, 0, 0);
                const lookOffset = right.multiplyScalar(Math.tan(rotation * shakeNoise(seed, 4, x)) * distance)
                    .add(new THREE.Vector3(0, Math.tan(rotation * shakeNoise(seed, 5, x)) * distance, 0));
                position = position.clone().add(offset);
                look = look.clone().add(offset).add(lookOffset);
                roll += (rotation * 0.5 * shakeNoise(seed, 6, x) * 180) / Math.PI;
                break;
            }
            default:
                break;
        }
    }
    if (upto === Infinity) {
        const tracks = compiled.tracks;
        if (tracks.position) position = v3(interpolateSorted(tracks.position.keys, t, tracks.position.interpolation));
        if (tracks.look_at) look = v3(interpolateSorted(tracks.look_at.keys, t, tracks.look_at.interpolation));
        if (tracks.focal_mm) focal = interpolateSorted(tracks.focal_mm.keys, t, tracks.focal_mm.interpolation);
        if (tracks.focus_m) focus = interpolateSorted(tracks.focus_m.keys, t, tracks.focus_m.interpolation);
        if (tracks.aperture) aperture = interpolateSorted(tracks.aperture.keys, t, tracks.aperture.interpolation);
    }
    return {
        position: position.toArray(),
        look_at: look.toArray(),
        up: [0, 1, 0],
        roll_deg: roll,
        focal_mm: focal,
        focus_m: focus,
        aperture,
        film_gauge_mm: compiled.film_gauge_mm,
        fov_deg: verticalFovDeg(focal, compiled.film_gauge_mm, compiled.aspect),
        active,
    };
}

/**
 * Samples the camera path (for overlays and checks).
 * @param {object} compiled
 * @param {number} durationMs
 * @param {number} stepMs
 * @param {function(string, number): object|null} resolve
 * @return {Array<{t_ms:number, position:number[], look_at:number[], focal_mm:number}>}
 */
export function sampleCameraPath(compiled, durationMs, stepMs, resolve) {
    const samples = [];
    for (let t = 0; t <= durationMs + 1e-9; t += stepMs) {
        const state = evaluateCamera(compiled, t, resolve);
        samples.push({ t_ms: t, position: state.position, look_at: state.look_at, focal_mm: state.focal_mm });
    }
    return samples;
}

/**
 * Three.js camera for a camera state (pure math, works in Node).
 * @param {object} state
 * @param {number} aspect
 * @return {THREE.PerspectiveCamera}
 */
export function cameraFromState(state, aspect) {
    const camera = new THREE.PerspectiveCamera(50, aspect, 0.03, 500);
    return applyCameraState(camera, state, aspect);
}

/**
 * Sample points of a box (grid over the volume), used by the composition check.
 * @param {number[]} min
 * @param {number[]} max
 * @param {number} n grid divisions per axis
 * @return {Array<number[]>}
 */
export function boxSamplePoints(min, max, n = 4) {
    const points = [];
    for (let i = 0; i <= n; i++) {
        for (let j = 0; j <= n; j++) {
            for (let k = 0; k <= n; k++) {
                points.push([
                    min[0] + ((max[0] - min[0]) * i) / n,
                    min[1] + ((max[1] - min[1]) * j) / n,
                    min[2] + ((max[2] - min[2]) * k) / n,
                ]);
            }
        }
    }
    return points;
}

/**
 * Fraction of sample points in front of the camera and inside the safe area ({x, y, w, h} frame fractions, y from the top).
 * @param {Array<number[]>} points
 * @param {object} cameraState
 * @param {number} aspect
 * @param {{x:number, y:number, w:number, h:number}} safeArea
 * @return {{fraction:number, rect:{x0:number, y0:number, x1:number, y1:number}|null}}
 */
export function visibleFraction(points, cameraState, aspect, safeArea = { x: 0, y: 0, w: 1, h: 1 }) {
    if (!points.length) return { fraction: 0, rect: null };
    const camera = cameraFromState(cameraState, aspect);
    const view = camera.matrixWorldInverse;
    const projection = camera.projectionMatrix;
    let inside = 0;
    let x0 = Infinity;
    let y0 = Infinity;
    let x1 = -Infinity;
    let y1 = -Infinity;
    const p = new THREE.Vector3();
    for (const point of points) {
        p.fromArray(point).applyMatrix4(view);
        if (p.z >= -camera.near) continue;
        p.applyMatrix4(projection);
        const fx = (p.x + 1) / 2;
        const fy = (1 - p.y) / 2;
        x0 = Math.min(x0, fx); y0 = Math.min(y0, fy); x1 = Math.max(x1, fx); y1 = Math.max(y1, fy);
        if (fx >= safeArea.x && fx <= safeArea.x + safeArea.w && fy >= safeArea.y && fy <= safeArea.y + safeArea.h) inside++;
    }
    return { fraction: inside / points.length, rect: Number.isFinite(x0) ? { x0, y0, x1, y1 } : null };
}
