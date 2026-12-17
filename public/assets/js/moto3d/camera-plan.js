import { shakeNoise } from './interpolation.js';

/**
 * Evaluates a compiled camera plan (moto-3d-camera-plan-v1, written by Moto3DCameraCompiler) at any time, independent of
 * the frames before it. Pure array math, no DOM, no Three.js: the same formulas as Moto3DCameraCompiler::stateAtFrame().
 * The base camera comes first (position and line of sight by the geometry of the segment that holds the frame), then
 * the focal length and the focus distance, then the handheld sway added last; the state returned is the camera after
 * all three, with the base camera under them.
 * A reference is read from the tracks the plan carries, or from `resolve(ref, frame)` when the scene gives the live
 * transform of that reference: {position, heading_deg, forward}.
 */

/** @var {string} */
export const CAMERA_PLAN_FORMAT = 'moto-3d-camera-plan-v1';

/** @var {string[]} the techniques a camera plan plays, as the camera catalog names them */
export const CAMERA_PLAN_TECHNIQUES = ['static', 'pan', 'tilt', 'dolly', 'truck', 'pedestal', 'orbit', 'tracking', 'crane',
    'follow', 'pov', 'macro_slide', 'rack_focus', 'handheld', 'zoom', 'drone'];

/** @var {string[]} the geometries of a position and of a line of sight this evaluator reads */
export const CAMERA_PLAN_GEOMETRIES = ['hold', 'line', 'bezier', 'orbit', 'world_offset', 'heading_offset', 'rig'];
export const CAMERA_PLAN_LOOKS = ['fixed', 'lock', 'sweep', 'turn', 'rig'];

const plus = (a, b) => [a[0] + b[0], a[1] + b[1], a[2] + b[2]];
const minus = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
const scale = (a, k) => [a[0] * k, a[1] * k, a[2] * k];
const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
const length = (a) => Math.sqrt(a[0] * a[0] + a[1] * a[1] + a[2] * a[2]);
const unit = (a) => {
    const l = length(a);
    return l > 0 ? [a[0] / l, a[1] / l, a[2] / l] : [0, 0, 1];
};
const rad = (deg) => (deg * Math.PI) / 180;
const progress = (t, start, end) => (end <= start ? (t >= start ? 1 : 0) : Math.max(0, Math.min(1, (t - start) / (end - start))));
const ease = (u, easing) => (easing === 'linear' ? u : u * u * (3 - 2 * u));
const wrap = (deg) => {
    const value = deg % 360;
    return value > 180 ? value - 360 : (value <= -180 ? value + 360 : value);
};
const turn = (v, deg) => {
    const sin = Math.sin(rad(deg));
    const cos = Math.cos(rad(deg));
    return [v[0] * cos + v[2] * sin, v[1], -v[0] * sin + v[2] * cos];
};
const bezier = (p0, p1, p2, s) => {
    const a = (1 - s) * (1 - s);
    const b = 2 * (1 - s) * s;
    const c = s * s;
    return [a * p0[0] + b * p1[0] + c * p2[0], a * p0[1] + b * p1[1] + c * p2[1], a * p0[2] + b * p1[2] + c * p2[2]];
};

/**
 * @param {{frame:number, position:number[], heading_deg:number|null, forward:number[]|null}[]} samples in the order of their frames
 * @param {number} frame
 * @return {{position:number[], heading_deg:number|null, forward:number[]|null}} the track at a frame
 */
export function sampleTrack(samples, frame) {
    const last = samples.length - 1;
    if (last === 0 || frame <= samples[0].frame) return samples[0];
    if (frame >= samples[last].frame) return samples[last];
    let at = 0;
    while (at < last - 1 && samples[at + 1].frame <= frame) at++;
    const one = samples[at];
    const two = samples[at + 1];
    const w = (frame - one.frame) / (two.frame - one.frame);
    return {
        position: plus(one.position, scale(minus(two.position, one.position), w)),
        heading_deg: one.heading_deg === null || two.heading_deg === null ? null : one.heading_deg + wrap(two.heading_deg - one.heading_deg) * w,
        forward: one.forward === null || two.forward === null ? null : unit(plus(one.forward, scale(minus(two.forward, one.forward), w))),
    };
}

/**
 * @param {Object} plan a camera plan
 * @param {number} frame
 * @return {Object} the segment that holds a frame: the one it starts in, the last one from the end of the shot on
 */
export function segmentAtFrame(plan, frame) {
    for (const segment of plan.segments) {
        if (frame < segment.end_frame) return segment;
    }
    return plan.segments[plan.segments.length - 1];
}

/**
 * @param {Object} plan
 * @param {Object} segment
 * @param {number} frame
 * @param {(function(string, number): ({position:number[], heading_deg:number|null, forward:number[]|null}|null))=} resolve
 * @return {{position:number[], direction:number[]}} the base camera of a segment at a frame
 */
export function basePose(plan, segment, frame, resolve) {
    const read = (ref) => (resolve && resolve(ref, frame)) || sampleTrack(plan.tracks[ref].samples, frame);
    const tau = progress(frame, segment.start_frame, segment.end_frame);
    const time = segment.time;
    const u = time.mode === 'hermite'
        ? (tau * tau * tau - 2 * tau * tau + tau) * time.m0 + (-2 * tau * tau * tau + 3 * tau * tau) + (tau * tau * tau - tau * tau) * time.m1
        : tau;
    const geometry = segment.position;
    let position;
    switch (geometry.kind) {
        case 'line':
            position = plus(geometry.from, scale(minus(geometry.to, geometry.from), u));
            break;
        case 'bezier': {
            const arc = geometry.arc;
            const steps = arc.length - 1;
            const want = u * arc[steps];
            let at = 0;
            while (at < steps - 1 && arc[at + 1] < want) at++;
            const chord = arc[at + 1] - arc[at];
            position = bezier(geometry.p0, geometry.p1, geometry.p2, (at + (chord > 0 ? (want - arc[at]) / chord : 0)) / steps);
            break;
        }
        case 'orbit':
            position = plus(read(geometry.centre_ref).position, turn(geometry.offset, geometry.angle_deg * u));
            break;
        case 'world_offset':
            position = plus(read(geometry.target_ref).position, geometry.offset);
            break;
        case 'heading_offset': {
            const target = read(geometry.target_ref);
            position = plus(target.position, turn(geometry.offset, target.heading_deg));
            break;
        }
        case 'rig':
            position = read(geometry.rig_ref).position;
            break;
        default:
            position = geometry.at;
    }
    const look = segment.look;
    let direction;
    switch (look.kind) {
        case 'lock': {
            const aim = minus(read(look.ref).position, position);
            direction = length(aim) > 1e-9 ? unit(aim) : look.fallback;
            break;
        }
        case 'sweep': {
            const azimuth = rad(look.azimuth_deg + (look.axis === 'yaw' ? look.angle_deg * u : 0));
            const pitch = rad(look.pitch_deg + (look.axis === 'pitch' ? look.angle_deg * u : 0));
            direction = [Math.sin(azimuth) * Math.cos(pitch), Math.sin(pitch), Math.cos(azimuth) * Math.cos(pitch)];
            break;
        }
        case 'turn': {
            const omega = Math.acos(Math.max(-1, Math.min(1, dot(look.from, look.to))));
            direction = omega < 1e-9
                ? look.from
                : unit(plus(scale(look.from, Math.sin((1 - u) * omega) / Math.sin(omega)), scale(look.to, Math.sin(u * omega) / Math.sin(omega))));
            break;
        }
        case 'rig':
            direction = read(look.rig_ref).forward;
            break;
        default:
            direction = look.direction;
    }
    return { position, direction };
}

/**
 * @param {Object} plan a camera plan (moto-3d-camera-plan-v1)
 * @param {number} frame a time in frames since the shot opened; it need not be whole
 * @param {(function(string, number): (Object|null))=} resolve the live transform of a reference, when the scene has it
 * @return {{position:number[], look_at:number[], direction:number[], up:number[], roll_deg:number, focal_mm:number, focus_m:number|null, aperture:number|null, film_gauge_mm:number, segment:string, active:string[], base:{position:number[], direction:number[]}}} the camera after its effects
 */
export function cameraPlanStateAtFrame(plan, frame, resolve) {
    const read = (ref) => (resolve && resolve(ref, frame)) || sampleTrack(plan.tracks[ref].samples, frame);
    const segment = segmentAtFrame(plan, frame);
    const base = basePose(plan, segment, frame, resolve);
    let position = base.position;
    let focal = plan.opening.focal_mm;
    const active = [segment.technique];
    for (const window of plan.lens) {
        if (frame >= window.start_frame) {
            focal = window.from_mm + (window.to_mm - window.from_mm) * ease(progress(frame, window.start_frame, window.end_frame), window.easing);
            if (frame < window.end_frame) active.push('zoom');
        }
    }
    const distance = (ref) => (ref === null ? null : length(minus(read(ref).position, position)));
    let focus = distance(plan.opening.focus_ref);
    for (const window of plan.focus) {
        if (frame >= window.start_frame) {
            const from = distance(window.from_ref);
            focus = from + (distance(window.to_ref) - from) * ease(progress(frame, window.start_frame, window.end_frame), window.easing);
            if (frame < window.end_frame) active.push('rack_focus');
        }
    }
    let look = plus(position, scale(base.direction, plan.opening.reach_m));
    let roll = 0;
    for (const sway of plan.handheld) {
        if (frame < sway.start_frame || frame > sway.end_frame) continue;
        const weight = Math.min(ease(progress(frame, sway.start_frame, sway.start_frame + sway.edge_frames), 'smooth'),
            1 - ease(progress(frame, sway.end_frame - sway.edge_frames, sway.end_frame), 'smooth'));
        const amplitude = sway.amplitude_m * weight;
        const rotation = (sway.amplitude_deg * weight * Math.PI) / 180;
        const x = (frame / plan.fps) * sway.frequency_hz;
        const offset = [shakeNoise(sway.seed, 1, x) * amplitude, shakeNoise(sway.seed, 2, x) * amplitude, shakeNoise(sway.seed, 3, x) * amplitude];
        const view = minus(look, position);
        const far = length(view);
        const flat = [view[0], 0, view[2]];
        const right = length(flat) > 1e-6 ? unit(cross(unit(flat), [0, 1, 0])) : [-1, 0, 0];
        const side = Math.tan(rotation * shakeNoise(sway.seed, 4, x)) * far;
        const lift = Math.tan(rotation * shakeNoise(sway.seed, 5, x)) * far;
        position = plus(position, offset);
        look = plus(plus(look, offset), [right[0] * side, right[1] * side + lift, right[2] * side]);
        roll += (rotation * 0.5 * shakeNoise(sway.seed, 6, x) * 180) / Math.PI;
        if (!active.includes('handheld')) active.push('handheld');
    }
    return {
        position,
        look_at: look,
        direction: unit(minus(look, position)),
        up: [0, 1, 0],
        roll_deg: roll,
        focal_mm: focal,
        focus_m: focus,
        aperture: plan.opening.aperture_f,
        film_gauge_mm: plan.film_gauge_mm,
        segment: segment.id,
        active,
        base,
    };
}

/**
 * @param {Object} plan a camera plan (moto-3d-camera-plan-v1)
 * @param {number} ms the time since the shot opened on the clock of its frames: frame n is n × 1000 / fps
 * @param {(function(string, number): (Object|null))=} resolve
 * @return {Object} the camera after its effects, see cameraPlanStateAtFrame()
 */
export function cameraPlanStateAt(plan, ms, resolve) {
    return cameraPlanStateAtFrame(plan, (ms * plan.fps) / 1000, resolve);
}

/**
 * @param {Object} plan a camera plan (moto-3d-camera-plan-v1)
 * @return {{frame:number, segment:string, relative:string, speed_m_s:number|null, angular_deg_s:number|null, accel_m_s2:number|null}[]} the motion of the camera the shot shows — the base camera with its effects, the handheld sway included — on every exported frame, by finite differences on the frames: against the target a segment keeps pace with (the centre of an orbit too), against the rig of a point of view, in the world otherwise; a measure starts again where that reference changes. The same measure as Moto3DCameraCompiler::limits()
 */
export function cameraPlanMotion(plan) {
    const angle = (a, b) => (Math.atan2(length(cross(a, b)), dot(a, b)) * 180) / Math.PI;
    const rows = [];
    let before = null;
    let speedBefore = null;
    for (let frame = 0; frame < plan.frame_count; frame++) {
        const segment = segmentAtFrame(plan, frame);
        const state = cameraPlanStateAtFrame(plan, frame);
        const geometry = segment.position;
        let key = 'world';
        let anchor = [0, 0, 0];
        if (geometry.kind === 'world_offset' || geometry.kind === 'heading_offset') {
            key = `target:${geometry.target_ref}`;
            anchor = sampleTrack(plan.tracks[geometry.target_ref].samples, frame).position;
        } else if (geometry.kind === 'orbit') {
            key = `target:${geometry.centre_ref}`;
            anchor = sampleTrack(plan.tracks[geometry.centre_ref].samples, frame).position;
        } else if (geometry.kind === 'rig') {
            key = `rig:${geometry.rig_ref}`;
            anchor = sampleTrack(plan.tracks[geometry.rig_ref].samples, frame).position;
        }
        const relative = minus(state.position, anchor);
        const row = { frame, segment: segment.id, relative: key, speed_m_s: null, angular_deg_s: null, accel_m_s2: null };
        if (before !== null && before.key === key) {
            const speed = scale(minus(relative, before.relative), plan.fps);
            row.speed_m_s = length(speed);
            row.angular_deg_s = angle(state.direction, before.look) * plan.fps;
            if (speedBefore !== null) row.accel_m_s2 = length(minus(speed, speedBefore)) * plan.fps;
            speedBefore = speed;
        } else {
            speedBefore = null;
        }
        before = { key, relative, look: state.direction };
        rows.push(row);
    }
    return rows;
}

/**
 * @param {*} plan
 * @return {string[]} why a document is not a camera plan this evaluator plays; empty when it is
 */
export function cameraPlanProblems(plan) {
    const problems = [];
    if (!plan || plan.version !== CAMERA_PLAN_FORMAT) return [`camera plan phải là ${CAMERA_PLAN_FORMAT}`];
    if (![24, 30].includes(plan.fps)) problems.push(`fps ${plan.fps} không được hỗ trợ`);
    if (!Array.isArray(plan.segments) || plan.segments.length === 0) problems.push('camera plan không có đoạn nào');
    for (const segment of plan.segments || []) {
        if (!CAMERA_PLAN_TECHNIQUES.includes(segment.technique)) problems.push(`${segment.id}: kỹ thuật ${segment.technique} không có trong runtime`);
        if (!CAMERA_PLAN_GEOMETRIES.includes(segment.position?.kind)) problems.push(`${segment.id}: hình học vị trí ${segment.position?.kind} không đọc được`);
        if (!CAMERA_PLAN_LOOKS.includes(segment.look?.kind)) problems.push(`${segment.id}: hướng nhìn ${segment.look?.kind} không đọc được`);
    }
    return problems;
}
