/**
 * Keyed interpolation, easing and seeded noise shared by the timeline evaluator and the camera rig. Pure, no DOM, no Three.js.
 */

/** @var {string[]} */
export const INTERPOLATIONS = ['step', 'linear', 'smooth', 'catmull'];

/**
 * @param {number} value
 * @param {number} min
 * @param {number} max
 * @return {number}
 */
export function clamp(value, min, max) {
    return value < min ? min : (value > max ? max : value);
}

/**
 * @param {number} u
 * @return {number}
 */
export function smoothstep(u) {
    const x = clamp(u, 0, 1);
    return x * x * (3 - 2 * x);
}

/**
 * @param {number} u
 * @param {'linear'|'smooth'|string|undefined} ease
 * @return {number}
 */
export function ease(u, ease = 'smooth') {
    const x = clamp(u, 0, 1);
    return ease === 'linear' ? x : smoothstep(x);
}

/**
 * Progress of `t` inside [start, end]: 0 before, 1 after; a zero-length window jumps at its start.
 * @param {number} t
 * @param {number} start
 * @param {number} end
 * @return {number}
 */
export function progress(t, start, end) {
    if (end <= start) return t >= start ? 1 : 0;
    return clamp((t - start) / (end - start), 0, 1);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isNumeric(value) {
    return typeof value === 'number' || (Array.isArray(value) && value.every((v) => typeof v === 'number'));
}

/**
 * @param {number|number[]} a
 * @param {number|number[]} b
 * @param {number} u
 * @return {number|number[]}
 */
export function lerpValue(a, b, u) {
    if (Array.isArray(a)) return a.map((v, i) => v + (b[i] - v) * u);
    return a + (b - a) * u;
}

/**
 * Keys sorted by t_ms, stable for equal times (array order kept).
 * @param {Array<{t_ms:number, value:*}>} keys
 * @return {Array<{t_ms:number, value:*}>}
 */
export function sortKeys(keys) {
    return (keys || []).map((key, index) => ({ key, index }))
        .sort((a, b) => (a.key.t_ms - b.key.t_ms) || (a.index - b.index))
        .map((entry) => entry.key);
}

/**
 * Index i of the segment [keys[i], keys[i+1]] holding t (keys sorted); -1 before the first key, keys.length-1 at/after the last.
 * @param {Array<{t_ms:number}>} keys
 * @param {number} t
 * @return {number}
 */
function segmentIndex(keys, t) {
    let lo = 0;
    let hi = keys.length - 1;
    if (t < keys[0].t_ms) return -1;
    if (t >= keys[hi].t_ms) return hi;
    while (hi - lo > 1) {
        const mid = (lo + hi) >> 1;
        if (keys[mid].t_ms <= t) lo = mid; else hi = mid;
    }
    return lo;
}

/**
 * @param {Array<{t_ms:number, value:*}>} keys
 * @param {number} i
 * @return {number|number[]}
 */
function tangent(keys, i) {
    const n = keys.length;
    const prev = keys[Math.max(0, i - 1)];
    const next = keys[Math.min(n - 1, i + 1)];
    const dt = next.t_ms - prev.t_ms;
    if (dt <= 0) return Array.isArray(keys[i].value) ? keys[i].value.map(() => 0) : 0;
    if (Array.isArray(next.value)) return next.value.map((v, k) => (v - prev.value[k]) / dt);
    return (next.value - prev.value) / dt;
}

/**
 * Value of sorted keys at t. Before the first key the first value holds, after the last the last value holds.
 * Non-numeric values (strings, booleans, null) always step. `catmull` is a cubic Hermite through every key with
 * non-uniform Catmull-Rom tangents (finite differences over time), so it passes exactly through the keys.
 * @param {Array<{t_ms:number, value:*}>} keys sorted keys
 * @param {number} t
 * @param {'step'|'linear'|'smooth'|'catmull'} interpolation
 * @return {*}
 */
export function interpolateSorted(keys, t, interpolation) {
    if (!keys || keys.length === 0) return undefined;
    const i = segmentIndex(keys, t);
    if (i < 0) return keys[0].value;
    if (i >= keys.length - 1) return keys[keys.length - 1].value;
    const a = keys[i];
    const b = keys[i + 1];
    if (interpolation === 'step' || !isNumeric(a.value) || !isNumeric(b.value)) return a.value;
    const dt = b.t_ms - a.t_ms;
    if (dt <= 0) return b.value;
    const u = (t - a.t_ms) / dt;
    if (interpolation === 'smooth') return lerpValue(a.value, b.value, smoothstep(u));
    if (interpolation === 'catmull') {
        const m0 = tangent(keys, i);
        const m1 = tangent(keys, i + 1);
        const u2 = u * u;
        const u3 = u2 * u;
        const h00 = 2 * u3 - 3 * u2 + 1;
        const h10 = u3 - 2 * u2 + u;
        const h01 = -2 * u3 + 3 * u2;
        const h11 = u3 - u2;
        if (Array.isArray(a.value)) {
            return a.value.map((v, k) => h00 * v + h10 * dt * m0[k] + h01 * b.value[k] + h11 * dt * m1[k]);
        }
        return h00 * a.value + h10 * dt * m0 + h01 * b.value + h11 * dt * m1;
    }
    return lerpValue(a.value, b.value, u);
}

/**
 * @param {Array<{t_ms:number, value:*}>} keys unsorted keys
 * @param {number} t
 * @param {'step'|'linear'|'smooth'|'catmull'} interpolation
 * @return {*}
 */
export function interpolateKeys(keys, t, interpolation) {
    return interpolateSorted(sortKeys(keys), t, interpolation);
}

/**
 * 32-bit integer hash of integers (deterministic on every engine).
 * @param {...number} values
 * @return {number} unsigned 32-bit
 */
export function hash32(...values) {
    let h = 0x811c9dc5;
    for (const value of values) {
        let v = (value | 0) >>> 0;
        for (let k = 0; k < 4; k++) {
            h ^= v & 0xff;
            h = Math.imul(h, 0x01000193) >>> 0;
            v >>>= 8;
        }
    }
    h ^= h >>> 16;
    h = Math.imul(h, 0x85ebca6b) >>> 0;
    h ^= h >>> 13;
    h = Math.imul(h, 0xc2b2ae35) >>> 0;
    h ^= h >>> 16;
    return h >>> 0;
}

/**
 * @param {number} seed
 * @param {number} channel
 * @param {number} lattice
 * @return {number} in [-1, 1]
 */
function latticeValue(seed, channel, lattice) {
    return (hash32(seed, channel, lattice) / 0xffffffff) * 2 - 1;
}

/**
 * Smooth 1D value noise in [-1, 1], a pure function of (seed, channel, x).
 * @param {number} seed
 * @param {number} channel
 * @param {number} x
 * @return {number}
 */
export function valueNoise(seed, channel, x) {
    const i = Math.floor(x);
    const f = x - i;
    const w = f * f * f * (f * (f * 6 - 15) + 10);
    return latticeValue(seed, channel, i) * (1 - w) + latticeValue(seed, channel, i + 1) * w;
}

/**
 * Two-octave noise for camera shake, in about [-1, 1].
 * @param {number} seed
 * @param {number} channel
 * @param {number} x
 * @return {number}
 */
export function shakeNoise(seed, channel, x) {
    return (valueNoise(seed, channel, x) * 0.7 + valueNoise(seed, channel + 101, x * 2.13 + 17.0) * 0.3);
}
