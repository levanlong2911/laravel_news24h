import * as THREE from '../../vendor/three/three.module.js';
import { hash32, valueNoise } from './interpolation.js';

/**
 * Vehicle mechanics without a physics engine: rolling wheels (no slip) from the analytic distance, steering about the
 * steering axis, fork/shock travel and kickstand within joint limits, engine vibration only when the plan asks (seeded).
 * Joint pivots and axes are in vehicle space at rest (metres). Pure, no DOM.
 */

/** @var {string[]} */
export const JOINT_ROLES = ['wheel_spin', 'steer', 'fork_travel', 'shock_travel', 'kickstand', 'other'];

/**
 * Speed (m/s) at t from speed keys, linear between keys, held before the first and after the last.
 * @param {Array<{t_ms:number, mps:number}>} keys sorted by t_ms
 * @param {number} t
 * @return {number}
 */
export function speedAt(keys, t) {
    if (!keys || keys.length === 0) return 0;
    if (t <= keys[0].t_ms) return keys[0].mps;
    for (let i = 0; i < keys.length - 1; i++) {
        const a = keys[i];
        const b = keys[i + 1];
        if (t <= b.t_ms) {
            if (b.t_ms <= a.t_ms) return b.mps;
            return a.mps + ((b.mps - a.mps) * (t - a.t_ms)) / (b.t_ms - a.t_ms);
        }
    }
    return keys[keys.length - 1].mps;
}

/**
 * Distance (m) travelled from 0 to t: exact integral of the piecewise-linear speed (negative t integrates backwards).
 * Never accumulated per frame.
 * @param {Array<{t_ms:number, mps:number}>} keys sorted by t_ms
 * @param {number} t
 * @return {number}
 */
export function distanceAt(keys, t) {
    if (!keys || keys.length === 0 || t <= 0) return 0;
    const points = [{ t: 0, v: speedAt(keys, 0) }];
    for (const key of keys) {
        if (key.t_ms > 0 && key.t_ms < t) points.push({ t: key.t_ms, v: key.mps });
    }
    points.push({ t, v: speedAt(keys, t) });
    let metres = 0;
    for (let i = 0; i < points.length - 1; i++) {
        const dt = (points[i + 1].t - points[i].t) / 1000;
        metres += ((points[i].v + points[i + 1].v) / 2) * dt;
    }
    return metres;
}

/**
 * Wheel angle (degrees) for a distance: distance / rolling radius, no slip.
 * @param {number} distanceM
 * @param {number} rollingRadiusM
 * @return {number}
 */
export function wheelAngleDeg(distanceM, rollingRadiusM) {
    if (!(rollingRadiusM > 0)) return 0;
    return ((distanceM / rollingRadiusM) * 180) / Math.PI;
}

/**
 * Resolves a joint reference "Pnn.jointId" or "jointId" (on `defaultPartId`).
 * @param {object} model Moto3DModel
 * @param {string|null} reference
 * @param {string|null} defaultPartId
 * @return {{part_id:string, joint:object}|null}
 */
export function findJoint(model, reference, defaultPartId = null) {
    if (!reference) return null;
    let partId = defaultPartId;
    let jointId = reference;
    const dot = reference.indexOf('.');
    if (dot > 0 && /^P\d+/.test(reference)) {
        partId = reference.slice(0, dot);
        jointId = reference.slice(dot + 1);
    }
    const parts = model.parts || [];
    const candidates = partId ? parts.filter((part) => part.part_id === partId) : parts;
    for (const part of candidates) {
        const joint = (part.joints || []).find((item) => item.id === jointId);
        if (joint) return { part_id: part.part_id, joint };
    }
    return null;
}

/**
 * Clamps a joint value to its limits (wheel spin has none).
 * @param {object} joint
 * @param {number} value
 * @return {{value:number, clamped:boolean}}
 */
export function clampJoint(joint, value) {
    if (!joint || joint.role === 'wheel_spin') return { value, clamped: false };
    const min = typeof joint.min === 'number' ? joint.min : -Infinity;
    const max = typeof joint.max === 'number' ? joint.max : Infinity;
    if (value < min) return { value: min, clamped: true };
    if (value > max) return { value: max, clamped: true };
    return { value, clamped: false };
}

/**
 * Vehicle-space delta matrix of a joint at a value (degrees for revolute, metres for prismatic).
 * @param {{kind:string, pivot:number[], axis:number[]}} joint
 * @param {number} value
 * @return {THREE.Matrix4}
 */
export function jointDeltaMatrix(joint, value) {
    const axis = new THREE.Vector3(joint.axis[0], joint.axis[1], joint.axis[2]);
    if (axis.lengthSq() === 0 || !value) return new THREE.Matrix4();
    axis.normalize();
    if (joint.kind === 'prismatic') {
        return new THREE.Matrix4().makeTranslation(axis.x * value, axis.y * value, axis.z * value);
    }
    return rotationAboutAxis(joint.pivot || [0, 0, 0], [axis.x, axis.y, axis.z], value);
}

/**
 * Rotation by `deg` about the line through `point` along `direction` (right-hand rule).
 * @param {number[]} point
 * @param {number[]} direction
 * @param {number} deg
 * @return {THREE.Matrix4}
 */
export function rotationAboutAxis(point, direction, deg) {
    const axis = new THREE.Vector3(direction[0], direction[1], direction[2]).normalize();
    const rotation = new THREE.Matrix4().makeRotationAxis(axis, (deg * Math.PI) / 180);
    const to = new THREE.Matrix4().makeTranslation(point[0], point[1], point[2]);
    const back = new THREE.Matrix4().makeTranslation(-point[0], -point[1], -point[2]);
    return to.multiply(rotation).multiply(back);
}

/**
 * Wheel spin delta: rolling forward (+Z) turns the wheel about +X (top moves forward) by distance / radius,
 * whatever the sign the manifest gives to the joint axis.
 * @param {number[]} axle vehicle-space axle centre
 * @param {number[]|null} jointAxis
 * @param {number} angleDeg rolling angle (positive = forward roll)
 * @return {{matrix:THREE.Matrix4, jointValueDeg:number}}
 */
export function wheelSpinDelta(axle, jointAxis, angleDeg) {
    const axis = jointAxis && (jointAxis[0] || jointAxis[1] || jointAxis[2]) ? jointAxis : [1, 0, 0];
    const sign = axis[0] < 0 ? -1 : 1;
    return { matrix: rotationAboutAxis(axle, axis, sign * angleDeg), jointValueDeg: sign * angleDeg };
}

/**
 * Engine vibration offset (metres, vehicle space) from a pinned seed; zero unless the plan gives an amplitude.
 * @param {{amplitude_m?:number, frequency_hz?:number}|null} vibration
 * @param {number} seed
 * @param {number} t
 * @return {number[]}
 */
export function vibrationOffset(vibration, seed, t) {
    if (!vibration || !(vibration.amplitude_m > 0)) return [0, 0, 0];
    const frequency = vibration.frequency_hz > 0 ? vibration.frequency_hz : 18;
    const x = (t / 1000) * frequency;
    const base = hash32(seed, 7331);
    return [
        valueNoise(base, 1, x) * vibration.amplitude_m * 0.5,
        valueNoise(base, 2, x) * vibration.amplitude_m,
        valueNoise(base, 3, x) * vibration.amplitude_m * 0.3,
    ];
}
