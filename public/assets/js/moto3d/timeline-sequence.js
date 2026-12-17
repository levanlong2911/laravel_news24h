import * as THREE from '../../vendor/three/three.module.js';
import { frameCount, frameTimeMs, stateAt } from './timeline-evaluator.js';

/**
 * The whole timeline of a film as a sequence of shots: pure, deterministic, no scene and no clock.
 * A shot keeps its own plan, model, execution, duration and camera; the sequence only says where each shot stands on the
 * film's time and which part of the shot the film keeps (`start_ms` + `duration_ms`, the used interval of the approved shot
 * plan). Nothing is ever stretched, slowed, looped or dropped to reach a length: an interval outside its plan is refused.
 * Intervals are half open, [offset, end): at a boundary instant the incoming shot is the one shown.
 * Transitions exist only at shot boundaries and are the two effects the film policy cuts: "straight" (cut, match cut, time
 * jump) switches at the boundary; "dip" covers the last `each_side_ms` of the outgoing shot and the first `each_side_ms` of
 * the incoming one with a colour, with no overlap and no change to the time of either shot.
 * `sequenceStateAt` is `stateAt` of the located shot with ITS plan, ITS model and ITS execution, so the timeline preview, a
 * shot preview, a shot export and the export of the whole timeline read the same state for the same millisecond of a shot.
 * A shot without an execution is evaluated exactly as before executions existed (`stateAt(t, model, plan)`).
 * Continuity is held only where the sources say an action runs on across a boundary (a binding of one shot `continues` a
 * binding of the next or the previous one), and it is compared on the used ranges: the outgoing shot at the end of the part
 * the film keeps of it against the incoming shot at the start of the part the film keeps of it. Positions are compared in
 * a frame both shots declare: the world when both stand in the same set, else the frame of the vehicle each plan places.
 */

/** @var {string} */
export const SEQUENCE_FORMAT = 'moto-3d-sequence-v1';

/** @var {string} */
export const SEQUENCE_STATE_FORMAT = 'moto-3d-sequence-state-v1';

/** @var {string} the format of what sequenceContinuity() answers */
export const CONTINUITY_FORMAT = 'moto-3d-sequence-continuity-v1';

/** @var {string} the problem code of a state that does not carry on across a boundary where the sources say it does */
export const CONTINUITY_MISMATCH = 'execution.continuity_mismatch';

/** @var {string} the problem code of a sequence input that cannot be placed on a timeline (range, transition, rate) */
export const SEQUENCE_INVALID = 'execution.sequence_invalid';

/** @var {{position_m:number, angle_deg:number, progress:number}} the continuity tolerance when no tolerance document is given (CONTRACT §6 `continuity`) */
export const CONTINUITY_DEFAULTS = Object.freeze({ position_m: 0.01, angle_deg: 1.0, progress: 0.01 });

/** @var {string[]} */
export const EFFECTS = ['straight', 'dip'];

/** @var {string[]} the transition kinds whose boundary keeps the layout and the state of the shot before (Moto3DFilmShotSource::CONTINUOUS) */
export const CONTINUOUS_TRANSITIONS = ['continuous'];

/**
 * @param {*} value
 * @return {boolean}
 */
function finite(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {object|null|undefined} transition
 * @param {string} shotId
 * @return {{kind:string|null, effect:string, each_side_ms:number, colour:string|null, opens_moving:boolean}} opens_moving: the source opens the shot on the vehicle still moving on from the shot before (Moto3DFilmShotSource::opensMoving(), in one set)
 */
function transitionOf(transition, shotId) {
    if (transition === null || transition === undefined) return { kind: null, effect: 'straight', each_side_ms: 0, colour: null, opens_moving: false };
    const effect = transition.effect;
    const opensMoving = transition.opens_moving === true;
    if (!EFFECTS.includes(effect)) throw new RangeError(`${shotId}: transition effect ${JSON.stringify(effect)} is not one the film cuts (${EFFECTS.join(', ')})`);
    if (effect === 'straight') return { kind: transition.kind ?? null, effect, each_side_ms: 0, colour: null, opens_moving: opensMoving };
    if (!finite(transition.each_side_ms) || transition.each_side_ms <= 0) throw new RangeError(`${shotId}: a dip needs each_side_ms > 0`);
    return { kind: transition.kind ?? null, effect, each_side_ms: transition.each_side_ms, colour: transition.colour || 'black', opens_moving: opensMoving };
}

/**
 * @param {Array<{shot_id:string, plan:object, model?:object|null, model_id?:string, execution?:object|null, render_id?:string|null, start_ms?:number, duration_ms?:number, fps?:number, transition_in?:object|null}>} entries the shots in film order; fps the rate of the approved film, read when the plan pins none
 * @return {{format:string, total_ms:number, fps:number, shots:Array<object>, boundaries:Array<object>}}
 */
export function sequenceOf(entries) {
    if (!Array.isArray(entries) || entries.length === 0) throw new TypeError('a sequence needs at least one shot');
    const shots = [];
    const boundaries = [];
    let cursor = 0;
    let fps = null;
    entries.forEach((entry, index) => {
        const plan = entry && entry.plan;
        const shotId = String((entry && entry.shot_id) || (plan && plan.shot_id) || `#${index + 1}`);
        const output = plan && plan.output;
        if (!output || !finite(output.duration_ms) || output.duration_ms <= 0) throw new TypeError(`${shotId}: the plan has no output.duration_ms`);
        const planFps = finite(output.fps) && output.fps > 0 ? output.fps : (finite(entry.fps) && entry.fps > 0 ? entry.fps : null);
        if (planFps === null) throw new TypeError(`${shotId}: neither the plan (output.fps) nor the approved film (fps) gives a frame rate; a shot is never timed at a guessed rate`);
        if (fps === null) fps = planFps;
        if (planFps !== fps) throw new RangeError(`${shotId}: ${planFps} fps on a timeline of ${fps} fps`);
        const start = entry.start_ms === undefined || entry.start_ms === null ? 0 : entry.start_ms;
        const duration = entry.duration_ms === undefined || entry.duration_ms === null ? output.duration_ms - start : entry.duration_ms;
        if (!finite(start) || !finite(duration) || start < 0 || duration <= 0) throw new RangeError(`${shotId}: the kept interval starts at ${start} ms and lasts ${duration} ms`);
        if (start + duration > output.duration_ms) {
            throw new RangeError(`${shotId}: the timeline keeps [${start}, ${start + duration}) ms of a plan of ${output.duration_ms} ms; a shot is never stretched or looped`);
        }
        const transition = index === 0 ? null : transitionOf(entry.transition_in, shotId);
        const shot = {
            index,
            shot_id: shotId,
            plan,
            model: isObject(entry.model) ? entry.model : null,
            model_id: entry.model_id || plan.model_id || null,
            execution: isObject(entry.execution) ? entry.execution : null,
            catalog: isObject(entry.catalog) ? entry.catalog : null,
            catalog_sha256: entry.catalog_sha256 ?? null,
            ...(entry.policy ? { policy: entry.policy, policy_document: entry.policy_document } : {}),
            render_id: typeof entry.render_id === 'string' ? entry.render_id : null,
            offset_ms: cursor,
            end_ms: cursor + duration,
            duration_ms: duration,
            local_start_ms: start,
            local_end_ms: start + duration,
            plan_duration_ms: output.duration_ms,
            fps: planFps,
            transition_in: transition,
            fade_in_ms: transition && transition.effect === 'dip' ? transition.each_side_ms : 0,
            fade_out_ms: 0,
        };
        if (transition) {
            const before = shots[index - 1];
            if (transition.effect === 'dip') before.fade_out_ms = transition.each_side_ms;
            boundaries.push({ index, at_ms: cursor, from: before.shot_id, to: shotId, kind: transition.kind, effect: transition.effect, each_side_ms: transition.each_side_ms, colour: transition.colour });
        }
        shots.push(shot);
        cursor += duration;
    });
    for (const shot of shots) {
        if (shot.fade_in_ms + shot.fade_out_ms > shot.duration_ms) {
            throw new RangeError(`${shot.shot_id}: dips of ${shot.fade_in_ms} ms in and ${shot.fade_out_ms} ms out do not fit ${shot.duration_ms} ms`);
        }
        Object.freeze(shot);
    }
    return Object.freeze({ format: SEQUENCE_FORMAT, total_ms: cursor, fps, shots: Object.freeze(shots), boundaries: Object.freeze(boundaries.map((b) => Object.freeze(b))) });
}

/**
 * The sequence of the runtime input of a whole-timeline export (CONTRACT §2, mode "sequence"): every shot with its own
 * model, plan and execution, the used range the film keeps of it and the transition into it. The input is held strictly:
 * a used range must be given as numbers and every shot after the first must name its transition — a cut is never assumed.
 * @param {{mode:string, shots:Array<{shot_id:string, render_id?:string, model:object, plan:object, execution?:object|null, used_start_ms:number, used_duration_ms:number, transition_in:?{kind?:string|null, effect:string|null, each_side_ms?:number|null, colour?:string|null}}>}} input
 * @return {object} sequenceOf() of those shots
 * @throws {TypeError|RangeError} when the input is no sequence, a range is not given, or a transition is missing or not one the film cuts
 */
export function sequenceFromInput(input) {
    if (!isObject(input) || input.mode !== 'sequence' || !Array.isArray(input.shots) || input.shots.length === 0) {
        throw new TypeError('a sequence input has mode "sequence" and at least one shot');
    }
    return sequenceOf(input.shots.map((shot, index) => {
        const id = String((shot && shot.shot_id) || `#${index + 1}`);
        if (!isObject(shot) || !finite(shot.used_start_ms) || !finite(shot.used_duration_ms)) throw new RangeError(`${id}: the sequence input gives no used range (used_start_ms, used_duration_ms)`);
        if (index > 0 && !isObject(shot.transition_in)) throw new RangeError(`${id}: the sequence input names no transition into this shot; a cut is never assumed`);
        return {
            shot_id: id,
            plan: shot.plan,
            model: shot.model ?? null,
            model_id: shot.model_id ?? (isObject(shot.plan) ? shot.plan.model_id : null) ?? null,
            execution: shot.execution ?? null,
            catalog: shot.catalog ?? null,
            catalog_sha256: shot.catalog_sha256 ?? null,
            render_id: shot.render_id ?? null,
            start_ms: shot.used_start_ms,
            duration_ms: shot.used_duration_ms,
            transition_in: index === 0 ? null : shot.transition_in,
        };
    }));
}

/**
 * @param {{total_ms:number, fps:number}} sequence
 * @return {number} the frames of the whole timeline: floor(total × fps / 1000), frame n at n × 1000 / fps ms
 */
export function sequenceFrameCount(sequence) {
    return frameCount(sequence.total_ms, sequence.fps);
}

/**
 * Finds the shot shown at a time of the film. The time is held inside [0, total]; the end of the film is the end of the
 * last shot (a state checked apart, never a frame).
 * @param {object} sequence sequenceOf()
 * @param {number} timeMs
 * @return {{index:number, shot_id:string, localMs:number, offsetMs:number, t_ms:number, at_end:boolean}}
 */
export function locate(sequence, timeMs) {
    const raw = Number(timeMs);
    const t = Math.min(Math.max(0, Number.isFinite(raw) ? raw : 0), sequence.total_ms);
    const shots = sequence.shots;
    let low = 0;
    let high = shots.length - 1;
    while (low < high) {
        const middle = (low + high) >> 1;
        if (t < shots[middle].end_ms) high = middle; else low = middle + 1;
    }
    const shot = shots[low];
    const offset = t - shot.offset_ms;
    return { index: low, shot_id: shot.shot_id, localMs: shot.local_start_ms + offset, offsetMs: offset, t_ms: t, at_end: t >= sequence.total_ms };
}

/**
 * How much of the transition colour covers the frame at a time of the film.
 * @param {object} sequence sequenceOf()
 * @param {number} timeMs
 * @return {{effect:string, from:number, to:number, alpha:number, colour:string}|null} null outside a dip; alpha 0 shows the shot, 1 the colour
 */
export function blendAt(sequence, timeMs) {
    const at = locate(sequence, timeMs);
    const shot = sequence.shots[at.index];
    if (shot.fade_in_ms > 0 && at.offsetMs < shot.fade_in_ms) {
        return { effect: 'dip', from: at.index - 1, to: at.index, alpha: 1 - at.offsetMs / shot.fade_in_ms, colour: shot.transition_in.colour };
    }
    const left = shot.duration_ms - at.offsetMs;
    if (shot.fade_out_ms > 0 && left < shot.fade_out_ms && at.index + 1 < sequence.shots.length) {
        return { effect: 'dip', from: at.index, to: at.index + 1, alpha: 1 - left / shot.fade_out_ms, colour: sequence.shots[at.index + 1].transition_in.colour };
    }
    return null;
}

/**
 * @param {object} models one Moto3DModel manifest, manifests by model id (the model each plan pins), or null when every shot carries its own model
 * @param {{shot_id:string, model_id:string|null, model?:object|null}} shot
 * @return {object}
 */
export function modelOfShot(models, shot) {
    if (models && Array.isArray(models.parts)) return models;
    const model = models && shot.model_id ? models[shot.model_id] : null;
    if (model) return model;
    if (shot.model) return shot.model;
    throw new Error(`${shot.shot_id}: no 3D model ${JSON.stringify(shot.model_id)} was given for its plan`);
}

/**
 * The state of one shot of a sequence at a local time: stateAt with the shot's own model and plan, and its execution when it
 * has one (a shot without one is evaluated exactly as a legacy plan).
 * @param {object|null} models see modelOfShot()
 * @param {object} shot a shot of sequenceOf()
 * @param {number} localMs a time of the shot
 * @return {object}
 */
export function shotStateAt(models, shot, localMs) {
    const model = modelOfShot(models, shot);
    return shot.execution ? stateAt(localMs, model, shot.plan, shot.execution) : stateAt(localMs, model, shot.plan);
}

/**
 * State of the film at timeMs: the state of the shot shown then, from stateAt with that shot's own plan, model and execution.
 * @param {number} timeMs
 * @param {object|null} models one Moto3DModel manifest, or manifests by model id (the model each plan pins), or null when every shot carries its own model
 * @param {object} sequence sequenceOf()
 * @return {{format:string, t_ms:number, index:number, shot_id:string, local_ms:number, at_end:boolean, blend:object|null, state:object}}
 */
export function sequenceStateAt(timeMs, models, sequence) {
    const at = locate(sequence, timeMs);
    const shot = sequence.shots[at.index];
    return {
        format: SEQUENCE_STATE_FORMAT,
        t_ms: at.t_ms,
        index: at.index,
        shot_id: at.shot_id,
        local_ms: at.localMs,
        at_end: at.at_end,
        blend: blendAt(sequence, at.t_ms),
        state: shotStateAt(models, shot, at.localMs),
    };
}

/**
 * Every frame the whole-timeline export renders, in order: frame n at n × 1000 / fps ms of the film, the shot it shows, the
 * local time of that shot and the dip colour over it. Each shot appears once, in film order, only inside its used range.
 * @param {object} sequence sequenceOf()
 * @return {Array<{frame:number, t_ms:number, index:number, shot_id:string, local_ms:number, blend:object|null}>}
 */
export function sequenceFrames(sequence) {
    const frames = [];
    const count = sequenceFrameCount(sequence);
    for (let n = 0; n < count; n++) {
        const t = frameTimeMs(n, sequence.fps);
        const at = locate(sequence, t);
        frames.push({ frame: n, t_ms: t, index: at.index, shot_id: at.shot_id, local_ms: at.localMs, blend: blendAt(sequence, t) });
    }
    return frames;
}

/**
 * The frames of the film each shot fills: the first and the last of them, how many, and the local times they show.
 * @param {object} sequence sequenceOf()
 * @return {Array<{index:number, shot_id:string, render_id:string|null, first_frame:number, last_frame:number, frames:number, first_local_ms:number|null, last_local_ms:number|null, local_start_ms:number, local_end_ms:number}>} a shot shorter than one frame period may fill no frame (frames 0, first_frame > last_frame)
 */
export function shotFrameRanges(sequence) {
    const count = sequenceFrameCount(sequence);
    const fps = sequence.fps;
    return sequence.shots.map((shot) => {
        const first = Math.max(0, Math.ceil((shot.offset_ms * fps) / 1000 - 1e-9));
        const last = Math.min(count - 1, Math.ceil((shot.end_ms * fps) / 1000 - 1e-9) - 1);
        const frames = Math.max(0, last - first + 1);
        return {
            index: shot.index,
            shot_id: shot.shot_id,
            render_id: shot.render_id,
            first_frame: first,
            last_frame: last,
            frames,
            first_local_ms: frames > 0 ? shot.local_start_ms + (frameTimeMs(first, fps) - shot.offset_ms) : null,
            last_local_ms: frames > 0 ? shot.local_start_ms + (frameTimeMs(last, fps) - shot.offset_ms) : null,
            local_start_ms: shot.local_start_ms,
            local_end_ms: shot.local_end_ms,
        };
    });
}

/**
 * @param {object|null|undefined} tolerances the tolerance document (Moto3DTolerances) or null
 * @param {string} key
 * @return {object|null} the entry of that key, wherever the document keeps its entries
 */
export function toleranceEntry(tolerances, key) {
    if (!isObject(tolerances)) return null;
    for (const holder of [tolerances.tolerances, tolerances.entries, tolerances]) {
        if (isObject(holder) && isObject(holder[key])) return holder[key];
    }
    return null;
}

/**
 * @param {object|null|undefined} tolerances
 * @return {{position_m:number, angle_deg:number, progress:number, speed_mps:number|null}} the continuity tolerance of the document, CONTINUITY_DEFAULTS for a number it does not give; speed_mps null when the release has none (1.0.0): the speed is then not compared
 */
export function continuityTolerance(tolerances) {
    const entry = toleranceEntry(tolerances, 'continuity') || {};
    const pick = (name) => (finite(entry[name]) && entry[name] >= 0 ? entry[name] : CONTINUITY_DEFAULTS[name]);
    return { position_m: pick('position_m'), angle_deg: pick('angle_deg'), progress: pick('progress'), speed_mps: finite(entry.speed_mps) && entry.speed_mps >= 0 ? entry.speed_mps : null };
}

/** @var {number} the step the speed of the vehicle is measured over at a boundary, as the odometer steps (Video3DShotService::speedAt()) */
const SPEED_STEP_MS = 5;

/**
 * @param {object} shot a shot of the sequence
 * @param {number} localMs a time of its plan
 * @param {function(object, number):object} read the state of a shot at a local time
 * @return {number|null} the speed of the vehicle there, in m/s, as Video3DShotService::speedAt() measures it: over SPEED_STEP_MS after that time while the plan lasts that long, else over the one before it; null with no vehicle position
 */
function vehicleSpeed(shot, localMs, read) {
    const [from, to] = localMs + SPEED_STEP_MS <= shot.plan_duration_ms ? [localMs, localMs + SPEED_STEP_MS] : [Math.max(0, localMs - SPEED_STEP_MS), localMs];
    if (to <= from) return 0;
    const p = read(shot, from).vehicle;
    const q = read(shot, to).vehicle;
    if (!p || !q || !Array.isArray(p.position) || !Array.isArray(q.position)) return null;
    return Math.hypot(q.position[0] - p.position[0], q.position[1] - p.position[1], q.position[2] - p.position[2]) * 1000 / (to - from);
}

/**
 * @param {{end:number|null, start:number|null}} speeds the speed of the vehicle at the end of the outgoing used range and at the start of the incoming one
 * @param {object} tolerance continuityTolerance()
 * @param {function(string, *, *, string):void} say
 * @param {string} where the boundary, in words
 */
function compareSpeed(speeds, tolerance, say, where) {
    if (tolerance.speed_mps === null || !finite(speeds.end) || !finite(speeds.start)) return;
    const gap = Math.abs(speeds.end - speeds.start);
    if (gap > tolerance.speed_mps) say('/vehicle/speed_mps', speeds.end, speeds.start, `Xe chạy ${speeds.end.toFixed(4)} m/s ${where.leaving} nhưng ${speeds.start.toFixed(4)} m/s ${where.entering} (lệch ${gap.toFixed(4)} m/s, quá dung sai ${tolerance.speed_mps} m/s): cắt cảnh không làm xe dừng lại, chạy nhanh lên hay nhảy thời gian.`);
}

/**
 * @param {object|null} execution
 * @return {Array<object>}
 */
function bindingsOf(execution) {
    return execution && Array.isArray(execution.bindings) ? execution.bindings.filter(isObject) : [];
}

/**
 * The links of continuous action across the boundary into shot `index`: a binding of the incoming shot that continues a
 * binding of the outgoing one, or a binding of the outgoing shot that continues into the incoming one.
 * @param {object} sequence sequenceOf()
 * @param {number} index the incoming shot, 1 .. shots - 1
 * @return {Array<{from_binding:string, to_binding:string, actor:string, progress_from:number|null, declared_in:string}>}
 */
export function continuityLinks(sequence, index) {
    const before = sequence.shots[index - 1];
    const after = sequence.shots[index];
    const links = new Map();
    for (const binding of bindingsOf(after.execution)) {
        const continues = binding.continues;
        if (isObject(continues) && continues.shot_id === before.shot_id && typeof continues.binding_id === 'string') {
            links.set(`${continues.binding_id}|${binding.binding_id}`, { from_binding: continues.binding_id, to_binding: String(binding.binding_id), actor: String(binding.actor), progress_from: finite(continues.progress_from) ? continues.progress_from : null, declared_in: after.shot_id });
        }
    }
    for (const binding of bindingsOf(before.execution)) {
        const continues = binding.continues;
        if (isObject(continues) && continues.shot_id === after.shot_id && typeof continues.binding_id === 'string') {
            const key = `${binding.binding_id}|${continues.binding_id}`;
            if (!links.has(key)) links.set(key, { from_binding: String(binding.binding_id), to_binding: continues.binding_id, actor: String(binding.actor), progress_from: finite(continues.progress_from) ? continues.progress_from : null, declared_in: before.shot_id });
        }
    }
    return [...links.values()].sort((a, b) => (a.from_binding + a.to_binding < b.from_binding + b.to_binding ? -1 : 1));
}

/**
 * The frame both shots of a boundary declare for comparing positions: the world when both plans stand in the same set
 * (the same location id and, when both name one, the same environment fingerprint), else the frame of the vehicle each
 * plan places. Nothing is compared in a frame neither plan declares.
 * @param {object} before the plan of the outgoing shot
 * @param {object} after the plan of the incoming shot
 * @return {{kind:'identity'|'vehicle', basis:string}}
 */
export function transformBetween(before, after) {
    const a = (before && before.sources) || {};
    const b = (after && after.sources) || {};
    const sameSet = typeof a.location_id === 'string' && a.location_id === b.location_id
        && (a.environment_fingerprint == null || b.environment_fingerprint == null || a.environment_fingerprint === b.environment_fingerprint);
    return sameSet
        ? { kind: 'identity', basis: `cùng bối cảnh ${a.location_id}: so trong hệ toạ độ thế giới` }
        : { kind: 'vehicle', basis: `bối cảnh ${JSON.stringify(a.location_id ?? null)} và ${JSON.stringify(b.location_id ?? null)} khác nhau: so trong hệ toạ độ của xe mỗi kế hoạch đặt` };
}

/**
 * @param {number[]} matrix a column-major 4×4 (THREE.Matrix4.toArray)
 * @return {number[]}
 */
function translationOf(matrix) {
    return [matrix[12], matrix[13], matrix[14]];
}

/**
 * @param {object} state a result of stateAt
 * @param {number[]} point a world point
 * @param {'identity'|'vehicle'} kind
 * @return {number[]} the point in the compared frame
 */
function inFrame(state, point, kind) {
    if (kind === 'identity') return point;
    const inverse = new THREE.Matrix4().fromArray(state.vehicle.matrix).invert();
    return new THREE.Vector3(point[0], point[1], point[2]).applyMatrix4(inverse).toArray();
}

/**
 * @param {number} deg
 * @return {number} the angle in (-180, 180]
 */
function wrapDeg(deg) {
    let value = ((deg % 360) + 360) % 360;
    if (value > 180) value -= 360;
    return value;
}

/**
 * @param {object} state
 * @param {string} ref a REF of an execution binding
 * @return {{position:number[]|null, discrete:object|null}} the world position of the reference and, for a part or a tool, what it is attached to
 */
function referenceState(state, ref) {
    const part = /^part:(P\d+)$/.exec(ref);
    if (part) {
        const row = state.parts && state.parts[part[1]];
        return row ? { position: translationOf(row.world), discrete: { parent: row.parent, variant: row.variant ?? null, visible: row.visible } } : { position: null, discrete: null };
    }
    const tool = /^tool:(.+)$/.exec(ref);
    if (tool) {
        const row = state.tools && state.tools[tool[1]];
        return row ? { position: translationOf(row.world), discrete: { parent: row.parent } } : { position: null, discrete: null };
    }
    const object = /^object:(.+)$/.exec(ref);
    if (object) {
        const row = state.objects && state.objects[object[1]];
        return row ? { position: translationOf(row.world), discrete: { parent: row.parent } } : { position: null, discrete: null };
    }
    const character = /^character:(CH\d+)$/.exec(ref);
    if (character) {
        const row = state.characters && state.characters[character[1]];
        return row ? { position: row.position, discrete: null } : { position: null, discrete: null };
    }
    if (ref === 'vehicle') return { position: state.vehicle.position, discrete: null };
    return { position: null, discrete: null };
}

/**
 * @param {object} state
 * @param {string} actor CHnn
 * @return {Object<string, string[]>} what each hand of the actor holds, by hand_l / hand_r: the attachments of the plan and the holds of the execution
 */
function holdsOf(state, actor) {
    const held = { hand_l: new Set(), hand_r: new Set() };
    for (const [hand, children] of Object.entries(state.holding || {})) {
        const match = /^(CH\d+)\.(l|r|hand_l|hand_r)$/.exec(hand);
        if (!match || match[1] !== actor) continue;
        const side = match[2].length === 1 ? `hand_${match[2]}` : match[2];
        for (const child of children || []) held[side].add(String(child));
    }
    const hands = state.execution && isObject(state.execution.hands) ? state.execution.hands : {};
    for (const side of ['hand_l', 'hand_r']) {
        const row = hands[`${actor}.${side}`];
        if (isObject(row) && typeof row.holds === 'string' && row.holds !== '') held[side].add(row.holds);
    }
    return { hand_l: [...held.hand_l].sort(), hand_r: [...held.hand_r].sort() };
}

/**
 * @param {object|null} execution
 * @param {object} state
 * @param {string} list deformations | surface_events
 * @param {Set<string>} bindings the bindings whose work is followed
 * @param {Set<string>} targets the objects of those bindings
 * @return {Map<string, number>} the progress of each piece of work by "<kind> <target>"
 */
function workProgress(execution, state, list, bindings, targets) {
    const found = new Map();
    const values = state.execution ? (list === 'deformations' ? state.execution.deformations : state.execution.surfaces) : null;
    for (const row of (execution && Array.isArray(execution[list]) ? execution[list] : [])) {
        if (!isObject(row) || (!bindings.has(row.binding_id) && !targets.has(row.target))) continue;
        const value = isObject(values) ? values[row.id] : undefined;
        const progress = finite(value) ? value : (isObject(value) && finite(value.progress) ? value.progress : 0);
        const key = `${row.kind} ${row.target}`;
        found.set(key, Math.max(found.get(key) ?? 0, progress));
    }
    return found;
}

/**
 * @param {object} fields
 * @return {object} a problem of CONTRACT §4
 */
function continuityProblem(fields) {
    return {
        code: CONTINUITY_MISMATCH, severity: 'error', shot_id: null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null,
        path: '', expected: null, actual: null, message: '', ...fields,
    };
}

/**
 * Compares one link of continuous action on the used ranges.
 * @param {object} context
 * @return {Array<object>}
 */
function compareLink({ link, index, before, after, end, start, transform, tolerance, frame, speeds, moving }) {
    const fromBinding = bindingsOf(before.execution).find((b) => b.binding_id === link.from_binding) || null;
    const toBinding = bindingsOf(after.execution).find((b) => b.binding_id === link.to_binding) || null;
    const at = `/shots/${index}/continuity/${link.from_binding}->${link.to_binding}`;
    const base = {
        shot_id: after.shot_id, step_id: toBinding ? toBinding.step_id ?? null : null, actor: link.actor, event_ids: toBinding && Array.isArray(toBinding.event_ids) ? [...toBinding.event_ids] : [],
        binding_id: link.to_binding, t_ms: after.local_start_ms, frame,
    };
    const found = [];
    const say = (path, expected, actual, message) => found.push(continuityProblem({ ...base, path: `${at}${path}`, expected, actual, message }));
    if (!fromBinding || !toBinding) {
        say('', link.from_binding, toBinding ? link.to_binding : null, `${link.declared_in} nói ${link.to_binding} tiếp nối ${link.from_binding} qua ranh giới ${before.shot_id} → ${after.shot_id}, nhưng ${fromBinding ? after.shot_id : before.shot_id} không có binding đó.`);
        return found;
    }
    const position = (path, a, b, label) => {
        if (!a || !b) {
            if (a || b) say(path, a ? 'có' : null, b ? 'có' : null, `${label}: chỉ một trong hai shot có ở ranh giới ${before.shot_id} → ${after.shot_id}.`);
            return;
        }
        const p = inFrame(end, a, transform.kind);
        const q = inFrame(start, b, transform.kind);
        const gap = Math.hypot(p[0] - q[0], p[1] - q[1], p[2] - q[2]);
        if (gap > tolerance.position_m) say(path, p, q, `${label} lệch ${gap.toFixed(4)} m giữa cuối khoảng dùng của ${before.shot_id} (${before.local_end_ms} ms) và đầu khoảng dùng của ${after.shot_id} (${after.local_start_ms} ms), quá dung sai ${tolerance.position_m} m (${transform.basis}).`);
    };
    if (/^CH\d+$/.test(link.actor)) {
        const leaving = end.characters && end.characters[link.actor];
        const entering = start.characters && start.characters[link.actor];
        position('/position', leaving ? leaving.position : null, entering ? entering.position : null, `Vị trí ${link.actor}`);
        if (leaving && entering) {
            const offset = transform.kind === 'vehicle' ? [end.vehicle.heading_deg, start.vehicle.heading_deg] : [0, 0];
            const turn = Math.abs(wrapDeg((leaving.heading_deg - offset[0]) - (entering.heading_deg - offset[1])));
            if (turn > tolerance.angle_deg) say('/heading_deg', leaving.heading_deg - offset[0], entering.heading_deg - offset[1], `Hướng của ${link.actor} lệch ${turn.toFixed(2)}° qua ranh giới, quá dung sai ${tolerance.angle_deg}°.`);
            if (leaving.pose !== entering.pose) say('/pose', leaving.pose ?? null, entering.pose ?? null, `Tư thế của ${link.actor} là ${leaving.pose} ở cuối khoảng dùng của ${before.shot_id} nhưng ${entering.pose} ở đầu khoảng dùng của ${after.shot_id}: không khởi động lại tư thế qua ranh giới.`);
        }
        const heldEnd = holdsOf(end, link.actor);
        const heldStart = holdsOf(start, link.actor);
        for (const side of ['hand_l', 'hand_r']) {
            if (JSON.stringify(heldEnd[side]) !== JSON.stringify(heldStart[side])) {
                say(`/${link.actor}.${side}/holds`, heldEnd[side], heldStart[side], `Tay ${side === 'hand_l' ? 'trái' : 'phải'} của ${link.actor} cầm ${JSON.stringify(heldEnd[side])} ở cuối khoảng dùng của ${before.shot_id} nhưng ${JSON.stringify(heldStart[side])} ở đầu khoảng dùng của ${after.shot_id}: vật đang cầm phải được giữ qua ranh giới.`);
            }
            const gripEnd = end.execution && isObject(end.execution.hands) && isObject(end.execution.hands[`${link.actor}.${side}`]) ? end.execution.hands[`${link.actor}.${side}`].grip ?? null : null;
            const gripStart = start.execution && isObject(start.execution.hands) && isObject(start.execution.hands[`${link.actor}.${side}`]) ? start.execution.hands[`${link.actor}.${side}`].grip ?? null : null;
            if (heldEnd[side].length > 0 && gripEnd !== null && gripStart !== null && gripEnd !== gripStart) {
                say(`/${link.actor}.${side}/grip`, gripEnd, gripStart, `Cách cầm của tay ${side === 'hand_l' ? 'trái' : 'phải'} ${link.actor} đổi từ ${gripEnd} sang ${gripStart} qua ranh giới trong khi vẫn cầm vật.`);
            }
        }
    }
    const writesVehicle = (binding) => Array.isArray(binding.writes) && binding.writes.some((write) => typeof write === 'string' && write.startsWith('vehicle.'));
    if ((link.actor === 'vehicle' || writesVehicle(fromBinding) || writesVehicle(toBinding)) && transform.kind === 'identity' && !moving) {
        position('/vehicle/position', end.vehicle.position, start.vehicle.position, 'Vị trí xe');
        const turn = Math.abs(wrapDeg(end.vehicle.heading_deg - start.vehicle.heading_deg));
        if (turn > tolerance.angle_deg) say('/vehicle/heading_deg', end.vehicle.heading_deg, start.vehicle.heading_deg, `Hướng xe lệch ${turn.toFixed(2)}° qua ranh giới, quá dung sai ${tolerance.angle_deg}°.`);
        if (finite(end.vehicle.distance_m) && finite(start.vehicle.distance_m) && Math.abs(end.vehicle.distance_m - start.vehicle.distance_m) > tolerance.position_m) {
            say('/vehicle/distance_m', end.vehicle.distance_m, start.vehicle.distance_m, `Xe đã lăn ${end.vehicle.distance_m.toFixed(4)} m ở cuối khoảng dùng của ${before.shot_id} nhưng ${start.vehicle.distance_m.toFixed(4)} m ở đầu khoảng dùng của ${after.shot_id}: góc bánh không được quay lại từ đầu qua ranh giới.`);
        }
        compareSpeed(speeds, tolerance, say, { leaving: `ở cuối khoảng dùng của ${before.shot_id}`, entering: `ở đầu khoảng dùng của ${after.shot_id}` });
    }
    const clock = (binding) => (isObject(binding.parameters) && finite(binding.parameters.duration_ms) && finite(binding.parameters.progress_from_ms) && finite(binding.parameters.progress_to_ms) ? binding.parameters : null);
    const was = clock(fromBinding);
    const is = clock(toBinding);
    if (was && is && (was.duration_ms !== is.duration_ms || was.progress_to_ms !== is.progress_from_ms)) {
        say('/progress_ms', [was.progress_to_ms, was.duration_ms], [is.progress_from_ms, is.duration_ms], `Đồng hồ action dừng ở ${was.progress_to_ms}/${was.duration_ms} ms trong ${before.shot_id} nhưng tiếp ở ${is.progress_from_ms}/${is.duration_ms} ms trong ${after.shot_id}: hai shot phải lấy hai khoảng liền nhau của cùng một action.`);
    }
    if (is && link.progress_from !== null && Math.abs(link.progress_from - is.progress_from_ms / Math.max(1, is.duration_ms)) > tolerance.progress) {
        say('/progress_from', link.progress_from, is.progress_from_ms / Math.max(1, is.duration_ms), `Liên kết nói action đã chạy ${link.progress_from} nhưng ${link.to_binding} tiếp từ ${is.progress_from_ms}/${is.duration_ms} ms.`);
    }
    const refs = [...new Set([...Object.values(fromBinding.objects || {}), ...Object.values(toBinding.objects || {})].filter((ref) => typeof ref === 'string' && !ref.startsWith('point:')))].sort();
    for (const ref of refs) {
        const a = referenceState(end, ref);
        const b = referenceState(start, ref);
        if (ref !== 'vehicle' || transform.kind === 'identity') position(`/objects/${ref}/position`, a.position, b.position, `Vị trí ${ref}`);
        if (a.discrete && b.discrete) {
            for (const field of Object.keys(a.discrete)) {
                if (a.discrete[field] !== b.discrete[field]) say(`/objects/${ref}/${field}`, a.discrete[field], b.discrete[field], `${ref} · ${field}: ${JSON.stringify(a.discrete[field])} ở cuối khoảng dùng của ${before.shot_id}, ${JSON.stringify(b.discrete[field])} ở đầu khoảng dùng của ${after.shot_id}.`);
            }
        }
    }
    const bindings = new Set([link.from_binding, link.to_binding]);
    const targets = new Set(refs);
    for (const list of ['deformations', 'surface_events']) {
        const was = workProgress(before.execution, end, list, bindings, targets);
        const is = workProgress(after.execution, start, list, bindings, targets);
        for (const key of [...new Set([...was.keys(), ...is.keys()])].sort()) {
            const p = was.get(key) ?? 0;
            const q = is.get(key) ?? 0;
            if (Math.abs(p - q) > tolerance.progress) {
                say(`/${list}/${key.replace(' ', '/')}`, p, q, `Tiến độ ${key} là ${p.toFixed(3)} ở cuối khoảng dùng của ${before.shot_id} nhưng ${q.toFixed(3)} ở đầu khoảng dùng của ${after.shot_id}: phần việc đã làm phải được giữ, không làm lại, không nhảy cóc (dung sai ${tolerance.progress}).`);
            }
        }
    }
    return found;
}

/**
 * Compares a boundary the source opens continuous (a transition of CONTINUOUS_TRANSITIONS), whether or not an action goes on
 * across it: both shots in one set; every person of both shots at the same place, heading and pose, holding the same in each
 * hand; the vehicle at the same place, heading and rolled distance; every part of both shots at the same place, on the same
 * parent, with the same variant and visibility.
 * @param {object} context
 * @return {Array<object>}
 */
function compareContinuous({ index, before, after, end, start, transform, tolerance, frame, speeds }) {
    const at = `/shots/${index}/continuity/continuous`;
    const where = `giữa cuối khoảng dùng của ${before.shot_id} (${before.local_end_ms} ms) và đầu khoảng dùng của ${after.shot_id} (${after.local_start_ms} ms)`;
    const found = [];
    const say = (path, expected, actual, message) => found.push(continuityProblem({ shot_id: after.shot_id, t_ms: after.local_start_ms, frame, path: `${at}${path}`, expected, actual, message }));
    if (transform.kind !== 'identity') {
        say('/set', (before.plan.sources || {}).location_id ?? null, (after.plan.sources || {}).location_id ?? null, `Chuyển continuous ${before.shot_id} → ${after.shot_id} giữ nguyên bố cục và trạng thái, nhưng hai shot không đứng trong cùng một bối cảnh (${transform.basis}).`);
        return found;
    }
    const near = (path, a, b, label) => {
        const gap = Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
        if (gap > tolerance.position_m) say(path, a, b, `${label} lệch ${gap.toFixed(4)} m ${where}, quá dung sai ${tolerance.position_m} m.`);
    };
    const turned = (path, a, b, label) => {
        const turn = Math.abs(wrapDeg(a - b));
        if (turn > tolerance.angle_deg) say(path, a, b, `${label} lệch ${turn.toFixed(2)}° ${where}, quá dung sai ${tolerance.angle_deg}°.`);
    };
    const people = Object.keys(end.characters || {}).filter((id) => isObject(start.characters) && isObject(start.characters[id])).sort();
    for (const id of people) {
        const leaving = end.characters[id];
        const entering = start.characters[id];
        near(`/${id}/position`, leaving.position, entering.position, `Vị trí ${id}`);
        turned(`/${id}/heading_deg`, leaving.heading_deg, entering.heading_deg, `Hướng của ${id}`);
        if (leaving.pose !== entering.pose) say(`/${id}/pose`, leaving.pose ?? null, entering.pose ?? null, `Tư thế của ${id} là ${leaving.pose} ở cuối khoảng dùng của ${before.shot_id} nhưng ${entering.pose} ở đầu khoảng dùng của ${after.shot_id}.`);
        const heldEnd = holdsOf(end, id);
        const heldStart = holdsOf(start, id);
        for (const side of ['hand_l', 'hand_r']) {
            if (JSON.stringify(heldEnd[side]) !== JSON.stringify(heldStart[side])) say(`/${id}.${side}/holds`, heldEnd[side], heldStart[side], `Tay ${side === 'hand_l' ? 'trái' : 'phải'} của ${id} cầm ${JSON.stringify(heldEnd[side])} ở cuối khoảng dùng của ${before.shot_id} nhưng ${JSON.stringify(heldStart[side])} ở đầu khoảng dùng của ${after.shot_id}.`);
        }
    }
    near('/vehicle/position', end.vehicle.position, start.vehicle.position, 'Vị trí xe');
    turned('/vehicle/heading_deg', end.vehicle.heading_deg, start.vehicle.heading_deg, 'Hướng xe');
    if (finite(end.vehicle.distance_m) && finite(start.vehicle.distance_m) && Math.abs(end.vehicle.distance_m - start.vehicle.distance_m) > tolerance.position_m) {
        say('/vehicle/distance_m', end.vehicle.distance_m, start.vehicle.distance_m, `Xe đã lăn ${end.vehicle.distance_m.toFixed(4)} m ở cuối khoảng dùng của ${before.shot_id} nhưng ${start.vehicle.distance_m.toFixed(4)} m ở đầu khoảng dùng của ${after.shot_id}.`);
    }
    compareSpeed(speeds, tolerance, say, { leaving: `ở cuối khoảng dùng của ${before.shot_id}`, entering: `ở đầu khoảng dùng của ${after.shot_id}` });
    const parts = Object.keys(end.parts || {}).filter((id) => isObject(start.parts) && isObject(start.parts[id])).sort();
    for (const id of parts) {
        const a = referenceState(end, `part:${id}`);
        const b = referenceState(start, `part:${id}`);
        near(`/parts/${id}/position`, a.position, b.position, `Vị trí part ${id}`);
        for (const field of Object.keys(a.discrete)) {
            if (a.discrete[field] !== b.discrete[field]) say(`/parts/${id}/${field}`, a.discrete[field], b.discrete[field], `part ${id} · ${field}: ${JSON.stringify(a.discrete[field])} ở cuối khoảng dùng của ${before.shot_id}, ${JSON.stringify(b.discrete[field])} ở đầu khoảng dùng của ${after.shot_id}.`);
        }
    }
    return found;
}

/**
 * Compares a boundary the source opens on the vehicle still moving on (transition_in.opens_moving, Moto3DFilmShotSource::opensMoving()),
 * in one set, whatever the transition: the vehicle at the same place, heading, rolled distance and speed. A cut neither
 * stops it nor moves it on in time.
 * @param {object} context
 * @return {Array<object>}
 */
function compareMoving({ index, before, after, end, start, tolerance, frame, speeds }) {
    const at = `/shots/${index}/continuity/moving`;
    const where = `giữa cuối khoảng dùng của ${before.shot_id} (${before.local_end_ms} ms) và đầu khoảng dùng của ${after.shot_id} (${after.local_start_ms} ms)`;
    const found = [];
    const say = (path, expected, actual, message) => found.push(continuityProblem({ shot_id: after.shot_id, t_ms: after.local_start_ms, frame, path: `${at}${path}`, expected, actual, message }));
    const gap = Math.hypot(end.vehicle.position[0] - start.vehicle.position[0], end.vehicle.position[1] - start.vehicle.position[1], end.vehicle.position[2] - start.vehicle.position[2]);
    if (gap > tolerance.position_m) say('/vehicle/position', end.vehicle.position, start.vehicle.position, `Vị trí xe lệch ${gap.toFixed(4)} m ${where}, quá dung sai ${tolerance.position_m} m: nguồn mở ${after.shot_id} khi xe vẫn đang chạy tiếp.`);
    const turn = Math.abs(wrapDeg(end.vehicle.heading_deg - start.vehicle.heading_deg));
    if (turn > tolerance.angle_deg) say('/vehicle/heading_deg', end.vehicle.heading_deg, start.vehicle.heading_deg, `Hướng xe lệch ${turn.toFixed(2)}° ${where}, quá dung sai ${tolerance.angle_deg}°.`);
    if (finite(end.vehicle.distance_m) && finite(start.vehicle.distance_m) && Math.abs(end.vehicle.distance_m - start.vehicle.distance_m) > tolerance.position_m) {
        say('/vehicle/distance_m', end.vehicle.distance_m, start.vehicle.distance_m, `Xe đã lăn ${end.vehicle.distance_m.toFixed(4)} m ở cuối khoảng dùng của ${before.shot_id} nhưng ${start.vehicle.distance_m.toFixed(4)} m ở đầu khoảng dùng của ${after.shot_id}.`);
    }
    compareSpeed(speeds, tolerance, say, { leaving: `ở cuối khoảng dùng của ${before.shot_id}`, entering: `ở đầu khoảng dùng của ${after.shot_id}` });
    return found;
}

/**
 * The continuity of a sequence on its used ranges. A boundary is compared when the sources link an action across it
 * (continuityLinks), whatever its transition, open it continuous (compareContinuous()) or open it on the vehicle still
 * moving on in one set (compareMoving(); the vehicle of a link is then compared there once); the speed of the vehicle is
 * compared wherever it is, when the tolerance release has continuity.speed_mps; for a link the outgoing shot at the end of its used range and the incoming shot at the start of its used
 * range must agree, within the continuity tolerance, on: the place, heading and pose of the actor, what each hand holds and how,
 * the place, heading and rolled distance (the turn of the wheels) of the vehicle when it acts or a binding of the link
 * writes it, the action clock both bindings carry (progress_from_ms, progress_to_ms, duration_ms),
 * the place, attachment, variant and visibility of every object of the two bindings, and the progress of their work
 * (deformations and surface marks). Positions are compared in the frame of transformBetween().
 * @param {object} sequence sequenceOf()
 * @param {object|null} models see modelOfShot()
 * @param {{tolerances?:object|null, stateOf?:function(object, number):object}} options stateOf(shot, localMs) = the state of a shot at a local time when the caller reads it from the stage it renders with; shotStateAt() otherwise
 * @return {{format:string, ok:boolean, tolerance:object, boundaries:Array<{index:number, from:string, to:string, at_ms:number, frame:number, from_local_ms:number, to_local_ms:number, required:boolean, continuous:boolean, moving:boolean, transform:object, links:Array<object>, problems:Array<object>}>, problems:Array<object>}}
 */
export function sequenceContinuity(sequence, models, options = {}) {
    const read = typeof options.stateOf === 'function' ? options.stateOf : (shot, localMs) => shotStateAt(models, shot, localMs);
    const tolerance = continuityTolerance(options.tolerances);
    const ranges = shotFrameRanges(sequence);
    const boundaries = [];
    const problems = [];
    for (let index = 1; index < sequence.shots.length; index++) {
        const before = sequence.shots[index - 1];
        const after = sequence.shots[index];
        const links = continuityLinks(sequence, index);
        const continuous = CONTINUOUS_TRANSITIONS.includes(after.transition_in ? after.transition_in.kind : null);
        const transform = transformBetween(before.plan, after.plan);
        const moving = Boolean(after.transition_in && after.transition_in.opens_moving) && transform.kind === 'identity';
        const row = {
            index, from: before.shot_id, to: after.shot_id, at_ms: after.offset_ms, frame: ranges[index].first_frame,
            from_local_ms: before.local_end_ms, to_local_ms: after.local_start_ms, required: links.length > 0 || continuous || moving, continuous, moving, transform, links, problems: [],
        };
        if (row.required) {
            const end = read(before, before.local_end_ms);
            const start = read(after, after.local_start_ms);
            const speeds = { end: vehicleSpeed(before, before.local_end_ms, read), start: vehicleSpeed(after, after.local_start_ms, read) };
            if (continuous) row.problems.push(...compareContinuous({ index, before, after, end, start, transform, tolerance, frame: row.frame, speeds }));
            if (moving && !continuous) row.problems.push(...compareMoving({ index, before, after, end, start, tolerance, frame: row.frame, speeds }));
            for (const link of links) row.problems.push(...compareLink({ link, index, before, after, end, start, transform, tolerance, frame: row.frame, speeds, moving }));
        }
        boundaries.push(row);
        problems.push(...row.problems);
    }
    return { format: CONTINUITY_FORMAT, ok: problems.length === 0, tolerance, boundaries, problems };
}
