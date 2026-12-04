import { compileCamera, evaluateCamera, visibleFraction, boxSamplePoints, verticalFovDeg, horizontalFovDeg, DEFAULT_FILM_GAUGE_MM } from './camera-rig.js';
import { azimuthToDirection, extentToThreeBox, rotateByHeading } from './coordinates.js';
import { ease as easeOf } from './interpolation.js';

/**
 * Camera shots of the catalog (resources/ai/camera/CameraShotCatalog-*.json) compiled for any subject: a preset frames
 * the box of a subject or of one of its focus areas from an azimuth and an elevation relative to the front of the
 * subject, at the distance that makes the projected box fill the share of the frame its shot size names
 * (fitDistance: the eight corners of the box, the lens on a 36 mm gauge as camera-rig.js reads it). No coordinate is
 * written in the catalog.
 *
 * compileShot() writes the camera block of a Moto3DShotPlan@1.0.0 — camera.start, camera.functions (dolly, orbit, truck,
 * crane, pedestal, static, tracking, follow: the functions the engine already has, segment_id null) and, only where a
 * function cannot hold the move, camera tracks (a reveal and a pull back move the look point and the camera together:
 * two keys with smooth or linear interpolation are the exact straight move; a vertical arc is sampled every step_deg of
 * its angle with catmull interpolation, keys at even times on eased angles; tests/js/camera-shots.test.mjs bounds its
 * error). It then samples the result with evaluateCamera() at the frames of an export (limits.sample_fps) and checks
 * the floor, the ceiling and the walls of the allowed space, the inside of the subject, the framing of the aim
 * (visibleFraction in the safe area) and the speed, acceleration and turn rate of Moto3DTolerances-1.0.0. A shot that
 * fails is moved back (limits.auto_adjust.distance_steps) when the subject is cut or the camera is inside it, and slowed
 * by the factor its peak speed, acceleration and turn rate need (at most max_duration_factor) when it is too fast,
 * unless the request fixes its duration; what still fails is a problem, in
 * Vietnamese, with the second it happens. A shot of a moving subject (tracking, follow) is checked by camera-check.js
 * with the whole plan: here it is compiled only.
 *
 * Pure: no DOM, no network; the same request gives the same camera on every machine.
 */

/** @var {string} */
export const CAMERA_SHOTS_VERSION = 'camera-shots-v1';

/** @var {string} */
export const CATALOG_FORMAT = 'camera-shot-catalog';

/** @var {string[]} */
export const MOTION_TYPES = ['push', 'orbit', 'slide', 'crane', 'reveal', 'pull_reveal', 'scan', 'track', 'follow', 'top', 'arc'];

/** @var {string[]} */
export const AIMS = ['subject', 'focus', 'subject_or_focus'];

/** @var {string[]} */
export const REQUIREMENTS = ['focus', 'moving', 'room_full_circle', 'headroom'];

/** @var {string[]} the keys a saved shot of the user may set over its base preset */
export const CUSTOM_KEYS = ['size', 'tempo', 'side', 'lens_mm', 'duration_ms', 'ease', 'params'];

/** Data-driven output defaults. Old catalogs have no portrait entry and retain their exact motion. */
export function motionForAspect(preset, aspect) {
    return deepMerge(preset.motion, aspect < 1 ? preset.portrait?.motion || {} : {});
}

/** @var {string[]} the problems a farther camera may cure */
const DISTANCE_CURABLE = ['camera.framing', 'camera.inside_subject'];

/** @var {string[]} the problems a wider lens may cure (the camera stands closer) */
const LENS_CURABLE = ['camera.outside_space', 'camera.ceiling'];

/** @var {string[]} the problems a slower camera may cure */
const DURATION_CURABLE = ['camera.speed', 'camera.accel', 'camera.angular_speed'];

const add = (a, b) => [a[0] + b[0], a[1] + b[1], a[2] + b[2]];
const sub = (a, b) => [a[0] - b[0], a[1] - b[1], a[2] - b[2]];
const mul = (a, s) => [a[0] * s, a[1] * s, a[2] * s];
const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
const len = (a) => Math.hypot(a[0], a[1], a[2]);
const unit = (a) => { const l = len(a); return l < 1e-12 ? [0, 0, 0] : mul(a, 1 / l); };
const round6 = (v) => Math.round(v * 1e6) / 1e6 + 0;
const r3 = (a) => a.map(round6);
const rad = (deg) => (deg * Math.PI) / 180;
const seconds = (ms) => (ms / 1000).toFixed(1).replace('.', ',');

/**
 * @param {{min:number[], max:number[]}} box
 * @return {number[]}
 */
export function boxCentre(box) {
    return [(box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2];
}

/**
 * @param {Array<{min:number[], max:number[]}>} boxes
 * @return {{min:number[], max:number[]}|null}
 */
export function unionBoxes(boxes) {
    if (!boxes.length) return null;
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const box of boxes) {
        for (let i = 0; i < 3; i++) {
            min[i] = Math.min(min[i], box.min[i]);
            max[i] = Math.max(max[i], box.max[i]);
        }
    }
    return { min, max };
}

/**
 * @param {{min:number[], max:number[]}} box
 * @return {number[][]}
 */
function corners(box) {
    const out = [];
    for (const x of [box.min[0], box.max[0]]) for (const y of [box.min[1], box.max[1]]) for (const z of [box.min[2], box.max[2]]) out.push([x, y, z]);
    return out;
}

/**
 * @param {number[]} p
 * @param {{min:number[], max:number[]}} box
 * @param {number} margin
 * @return {boolean}
 */
function inside(p, box, margin = 0) {
    return p[0] > box.min[0] - margin && p[0] < box.max[0] + margin && p[1] > box.min[1] - margin && p[1] < box.max[1] + margin
        && p[2] > box.min[2] - margin && p[2] < box.max[2] + margin;
}

/**
 * Unit vector from a target toward a camera at a world azimuth and an elevation.
 * @param {number} azimuthDeg
 * @param {number} elevationDeg
 * @return {number[]}
 */
export function directionOf(azimuthDeg, elevationDeg) {
    const h = azimuthToDirection(azimuthDeg);
    const c = Math.cos(rad(elevationDeg));
    return [h[0] * c, Math.sin(rad(elevationDeg)), h[2] * c];
}

/**
 * The smallest distance from `look` along `dir` at which every corner of the box lies in front of the camera and its
 * projection stays within `fill` of the frame on both axes (edge to edge = 1). Exact for an axis-aligned box: the depth
 * of a corner grows with the distance, its offsets across the view do not.
 * @param {{min:number[], max:number[]}} box
 * @param {number[]} look
 * @param {number[]} dir unit, from look toward the camera
 * @param {number} focalMm
 * @param {number} aspect width / height
 * @param {number} fill
 * @param {number[]} upHint the screen up when the view is vertical
 * @return {number}
 */
export function fitDistance(box, look, dir, focalMm, aspect, fill, upHint = [0, 0, 1]) {
    const tanV = Math.tan(rad(verticalFovDeg(focalMm, DEFAULT_FILM_GAUGE_MM, aspect)) / 2);
    const tanH = Math.tan(rad(horizontalFovDeg(focalMm, DEFAULT_FILM_GAUGE_MM, aspect)) / 2);
    const forward = mul(dir, -1);
    let right = cross(forward, [0, 1, 0]);
    if (len(right) < 1e-6) right = cross(forward, upHint);
    right = unit(right);
    const up = cross(right, forward);
    const points = corners(box).map((p) => sub(p, look));
    const fits = (d) => points.every((v) => {
        const z = dot(v, forward) + d;
        return z > 0.05 && Math.abs(dot(v, right)) / (z * tanH) <= fill && Math.abs(dot(v, up)) / (z * tanV) <= fill;
    });
    let hi = 0.5;
    while (!fits(hi) && hi < 4096) hi *= 2;
    let lo = 0;
    for (let i = 0; i < 60; i++) {
        const mid = (lo + hi) / 2;
        if (fits(mid)) hi = mid; else lo = mid;
    }
    return hi;
}

/**
 * The subject of a Moto3DModel@1.0.0 document at a placement: the world box of every present part with an extent, and
 * each focus of the profile as the box of its primary parts (kinds, never names); the secondary parts are listed for
 * context only and never widen the box. A focus without a present primary part is in `missing`.
 * @param {object} model the model document (coordinate.x_anchor_mm, parts[].kind/present/extent_mm)
 * @param {object} profile a subject profile of the catalog
 * @param {{position?:number[], heading_deg?:number}} placement where the vehicle stands (its frame origin) and its heading
 * @return {{kind:string, box:{min:number[], max:number[]}, floor_y:number, front_deg:number, focus:object, missing:Array<{id:string, label:string}>}}
 */
export function subjectFromModel(model, profile, placement = {}) {
    const position = placement.position || [0, 0, 0];
    const heading = placement.heading_deg || 0;
    const anchor = model.coordinate && typeof model.coordinate.x_anchor_mm === 'number' ? model.coordinate.x_anchor_mm : 0;
    const world = (box) => unionBoxes([{ min: corners(box).map((c) => add(rotateByHeading(c, heading), position)).reduce((m, p) => m.map((v, i) => Math.min(v, p[i])), [Infinity, Infinity, Infinity]),
        max: corners(box).map((c) => add(rotateByHeading(c, heading), position)).reduce((m, p) => m.map((v, i) => Math.max(v, p[i])), [-Infinity, -Infinity, -Infinity]) }]);
    const parts = (model.parts || []).filter((p) => p && p.present !== false && p.extent_mm)
        .map((p) => ({ id: p.part_id, kind: p.kind, box: world(extentToThreeBox(p.extent_mm, anchor)) }));
    const focus = {};
    const missing = [];
    for (const area of (profile && profile.focus) || []) {
        const primary = parts.filter((p) => (area.primary || []).includes(p.kind));
        if (!primary.length) {
            missing.push({ id: area.id, label: area.label });
            continue;
        }
        focus[area.id] = {
            label: area.label,
            box: unionBoxes(primary.map((p) => p.box)),
            part_ids: primary.map((p) => p.id),
            secondary_ids: parts.filter((p) => (area.secondary || []).includes(p.kind)).map((p) => p.id),
            view_azimuth_deg: area.view_azimuth_deg ?? 90,
            view_elevation_deg: area.view_elevation_deg ?? 8,
        };
    }
    return { kind: 'model', box: unionBoxes(parts.map((p) => p.box)), floor_y: position[1], front_deg: heading, focus, missing };
}

/**
 * A subject of any other topic straight from its world box (a product, a room, a character's bounds).
 * @param {{min:number[], max:number[]}} box
 * @param {{front_deg?:number, floor_y?:number, focus?:object, missing?:Array}} options focus: {id: {label, box, view_azimuth_deg, view_elevation_deg}}
 * @return {object}
 */
export function subjectFromBox(box, options = {}) {
    return { kind: 'box', box, floor_y: options.floor_y ?? box.min[1], front_deg: options.front_deg ?? 0, focus: options.focus || {}, missing: options.missing || [] };
}

/**
 * Problems of a catalog document; empty when it may be used.
 * @param {object} catalog
 * @return {string[]}
 */
export function catalogProblems(catalog) {
    const out = [];
    if (!catalog || catalog.format !== CATALOG_FORMAT) return [`format phải là ${CATALOG_FORMAT}`];
    const sizes = Object.keys(catalog.shot_sizes || {});
    const ids = new Set();
    for (const preset of catalog.presets || []) {
        if (ids.has(preset.id)) out.push(`preset ${preset.id} trùng id`);
        ids.add(preset.id);
        if (!MOTION_TYPES.includes(preset.motion && preset.motion.type)) out.push(`preset ${preset.id}: motion.type không hợp lệ`);
        if (!AIMS.includes(preset.aim)) out.push(`preset ${preset.id}: aim không hợp lệ`);
        if (!(preset.sizes || []).length || preset.sizes.some((s) => !sizes.includes(s))) out.push(`preset ${preset.id}: sizes không hợp lệ`);
        if (!(preset.sizes || []).includes(preset.default_size)) out.push(`preset ${preset.id}: default_size không thuộc sizes`);
        if ((preset.requires || []).some((r) => !REQUIREMENTS.includes(r))) out.push(`preset ${preset.id}: requires không hợp lệ`);
        if (preset.portrait !== undefined) {
            const motion = preset.portrait?.motion;
            if (!motion || typeof motion !== 'object' || Array.isArray(motion) || Object.keys(preset.portrait).some((key) => key !== 'motion')) out.push(`preset ${preset.id}: portrait.motion không hợp lệ`);
            else for (const [key, value] of Object.entries(motion)) {
                if (key === 'type' || !(key in preset.motion) || typeof value !== 'number' || !Number.isFinite(value)) out.push(`preset ${preset.id}: portrait.motion.${key} không hợp lệ`);
            }
        }
        if (!(preset.duration_ms > 0) || preset.hold_in_ms + preset.hold_out_ms >= preset.duration_ms) out.push(`preset ${preset.id}: thời lượng hoặc khoảng dừng không hợp lệ`);
    }
    for (const sequence of catalog.sequences || []) {
        const profile = (catalog.subject_profiles || {})[sequence.profile];
        if (!profile) out.push(`chuỗi ${sequence.id}: không có hồ sơ ${sequence.profile}`);
        const focusIds = new Set(((profile && profile.focus) || []).map((f) => f.id));
        for (const shot of sequence.shots || []) {
            if (!ids.has(shot.preset)) out.push(`chuỗi ${sequence.id}: preset ${shot.preset} không có`);
            if (shot.aim !== 'subject' && !focusIds.has(shot.aim)) out.push(`chuỗi ${sequence.id}: điểm nhấn ${shot.aim} không có trong hồ sơ`);
        }
    }
    return out;
}

/**
 * Problems of a shot the user saves over a base preset; empty when it may be stored.
 * @param {object} catalog
 * @param {{base:string, label?:string, size?:string, tempo?:string, side?:string, lens_mm?:number, duration_ms?:number, ease?:string, params?:object}} custom
 * @return {string[]}
 */
export function customShotProblems(catalog, custom) {
    const preset = (catalog.presets || []).find((p) => p.id === (custom && custom.base));
    if (!preset) return ['không có preset gốc'];
    const out = [];
    for (const key of Object.keys(custom)) {
        if (!['base', 'label', ...CUSTOM_KEYS].includes(key)) out.push(`không được đặt ${key}`);
    }
    if (custom.size !== undefined && !preset.sizes.includes(custom.size)) out.push(`cỡ cảnh ${custom.size} không dùng cho ${preset.label}`);
    if (custom.tempo !== undefined && !(catalog.tempos || {})[custom.tempo]) out.push(`không có nhịp ${custom.tempo}`);
    if (custom.side !== undefined && !['left', 'right'].includes(custom.side)) out.push('side phải là left hoặc right');
    if (custom.ease !== undefined && !['smooth', 'linear'].includes(custom.ease)) out.push('ease phải là smooth hoặc linear');
    if (custom.lens_mm !== undefined && !(custom.lens_mm >= 8 && custom.lens_mm <= 300)) out.push('tiêu cự ngoài 8–300 mm');
    if (custom.duration_ms !== undefined && !(custom.duration_ms > preset.hold_in_ms + preset.hold_out_ms && custom.duration_ms <= 60000)) out.push('thời lượng không hợp lệ');
    for (const key of Object.keys(custom.params || {})) {
        if (!(key in preset.motion) || key === 'type') out.push(`preset ${preset.id} không có tham số ${key}`);
        else if (typeof custom.params[key] !== typeof preset.motion[key] && !(typeof custom.params[key] === 'number' && preset.motion[key] === 'focus')) out.push(`tham số ${key} sai kiểu`);
    }
    return out;
}

/**
 * Compiles one shot.
 * @param {object} catalog
 * @param {{preset?:string, custom?:object, subject:object, aim?:string, size?:string, tempo?:string, side?:'left'|'right',
 *   duration_ms?:number, lens_mm?:number, ease?:'smooth'|'linear', params?:object, aspect?:number,
 *   space?:{min:number[], max:number[]}|null, moving?:{target:string, heading_deg?:number}|null}} input
 * @return {{ok:boolean, camera:object|null, tracks:object[], duration_ms:number, meta:object, adjustments:object[], problems:object[]}}
 */
export function compileShot(catalog, input) {
    const custom = input.custom || null;
    const request = custom ? { ...custom, ...stripUndefined(input), preset: custom.base, params: { ...(custom.params || {}), ...(input.params || {}) } } : input;
    const preset = (catalog.presets || []).find((p) => p.id === request.preset);
    const empty = (problems) => ({ ok: false, camera: null, tracks: [], duration_ms: 0, meta: { preset: request.preset || null }, adjustments: [], problems });
    if (!preset) return empty([{ code: 'preset.unknown', message: `Không có preset "${request.preset}".` }]);
    const problems = [];
    if (custom) for (const message of customShotProblems(catalog, custom)) problems.push({ code: 'preset.custom', message: `Mẫu riêng: ${message}.` });
    const subject = request.subject;
    if (!subject || !subject.box) return empty([{ code: 'subject.missing', message: 'Chưa có chủ thể để quay.' }]);
    const size = request.size || preset.default_size;
    if (!preset.sizes.includes(size)) problems.push({ code: 'preset.size_not_allowed', message: `Cỡ cảnh "${sizeLabel(catalog, size)}" không dùng cho preset ${preset.label}.` });
    const tempo = (catalog.tempos || {})[request.tempo || 'standard'];
    if (!tempo) problems.push({ code: 'preset.tempo', message: `Không có nhịp "${request.tempo}".` });
    const aimId = request.aim || 'subject';
    let aim = null;
    if (aimId !== 'subject') {
        if (preset.aim === 'subject') problems.push({ code: 'preset.aim_subject_only', message: `Preset ${preset.label} chỉ quay toàn chủ thể.` });
        aim = (subject.focus || {})[aimId] || null;
        if (!aim) {
            const missing = (subject.missing || []).find((m) => m.id === aimId);
            problems.push({ code: 'preset.no_focus', message: `Không tìm thấy vùng ${missing ? missing.label.toLowerCase() : aimId}.` });
        }
    } else if (preset.aim === 'focus') {
        problems.push({ code: 'preset.focus_required', message: `Preset ${preset.label} cần chọn một điểm nhấn.` });
    }
    if ((preset.requires || []).includes('moving') && !(request.moving && request.moving.target)) {
        problems.push({ code: 'preset.needs_motion', message: `Preset ${preset.label} cần chủ thể chuyển động theo thời gian.` });
    }
    if (problems.length) return { ...empty(problems), meta: { preset: preset.id } };

    const limits = catalog.limits;
    const ctx = {
        catalog, preset, subject, aimId, aimLabel: aim ? aim.label : 'Chủ thể',
        aimBox: aim ? aim.box : subject.box,
        aimView: aim ? { azimuth: aim.view_azimuth_deg, elevation: aim.view_elevation_deg } : { azimuth: null, elevation: null },
        sideSign: request.side === 'right' ? -1 : 1,
        aspect: request.aspect || 9 / 16,
        lens: request.lens_mm || preset.lens_mm,
        fill: Math.min(catalog.shot_sizes[size].fill, limits.max_fill),
        motion: deepMerge(motionForAspect(preset, request.aspect || 9 / 16), request.params || {}),
        tempo, ease: request.ease || 'smooth', moving: request.moving || null, space: request.space || null,
    };
    const fixedDuration = typeof request.duration_ms === 'number';
    const baseDuration = fixedDuration ? request.duration_ms : Math.round(preset.duration_ms * tempo.duration_scale);
    const adjustments = [];
    let k = 1;
    let m = 1;
    let result = null;
    let lastTiming = null;
    let found = [];
    const distanceSteps = [1, ...limits.auto_adjust.distance_steps];
    const lensSteps = [1, ...(limits.auto_adjust.lens_steps || [])];
    const fixedLens = typeof request.lens_mm === 'number';
    const baseLens = ctx.lens;
    let lensStep = 1;
    for (let attempt = 0; attempt < 14; attempt++) {
        const duration = Math.round(baseDuration * m);
        const holdScale = Math.min(tempo.hold_scale, (0.6 * duration) / Math.max(1, preset.hold_in_ms + preset.hold_out_ms));
        const timing = { duration, start: Math.round(preset.hold_in_ms * holdScale), end: duration - Math.round(preset.hold_out_ms * holdScale) };
        result = build(ctx, timing, k);
        lastTiming = timing;
        if (result.problems.length) return { ...empty(result.problems), meta: { preset: preset.id } };
        const checked = ctx.moving ? { problems: [], peaks: null } : verify(ctx, result, timing);
        found = checked.problems;
        if (!found.length) break;
        const codes = found.map((p) => p.code);
        const nextK = distanceSteps[distanceSteps.indexOf(k) + 1];
        const nextLens = lensSteps[lensSteps.indexOf(lensStep) + 1];
        if (codes.some((c) => LENS_CURABLE.includes(c)) && !fixedLens && nextLens !== undefined) {
            // A camera that would stand outside the space it is allowed: a wider lens frames the same from closer.
            lensStep = nextLens;
            ctx.lens = Math.round(baseLens * lensStep * 10) / 10;
            k = 1;
            continue;
        }
        if (codes.some((c) => DISTANCE_CURABLE.includes(c)) && nextK !== undefined) {
            k = nextK;
            continue;
        }
        if (codes.some((c) => DURATION_CURABLE.includes(c)) && !fixedDuration) {
            // Speed and turn rate fall as 1/m when the moves stretch over m times the duration, acceleration as 1/m².
            const { speed, accel, turn } = checked.peaks;
            const need = Math.max(speed / limits.max_linear_speed_m_s, Math.sqrt(accel / limits.max_linear_accel_m_s2), turn / limits.max_angular_speed_deg_s);
            const next = Math.ceil(m * need * limits.auto_adjust.duration_margin * 100) / 100;
            if (next > m && next <= limits.auto_adjust.max_duration_factor) {
                m = next;
                continue;
            }
        }
        break;
    }
    if (k !== 1) adjustments.push({ code: 'distance', factor: k, message: `Lùi camera ×${k} để giữ ${ctx.aimLabel.toLowerCase()} trong khung và ở ngoài chủ thể.` });
    if (lensStep !== 1) adjustments.push({ code: 'lens', factor: lensStep, message: `Mở ống kính rộng hơn (${baseLens} → ${ctx.lens} mm) để camera ở trong vùng cho phép.` });
    if (m !== 1) adjustments.push({ code: 'duration', factor: m, message: `Kéo dài cảnh ×${m} để camera không vượt giới hạn tốc độ.` });
    const duration = Math.round(baseDuration * m);
    return {
        ok: found.length === 0,
        camera: result.camera,
        tracks: result.tracks,
        duration_ms: duration,
        meta: {
            catalog: `${catalog.format}@${catalog.version}`, engine: CAMERA_SHOTS_VERSION, preset: preset.id, base: custom ? custom.base : null,
            aim: aimId, size, tempo: request.tempo || 'standard', side: ctx.sideSign === 1 ? 'left' : 'right', lens_mm: ctx.lens,
            ease: ctx.ease, aspect: round6(ctx.aspect), params: ctx.motion, distance_factor: k, duration_factor: m,
            checks: ctx.moving ? 'plan' : 'sampled', timing: lastTiming, framing: preset.framing || null,
            ...(ctx.aspect < 1 && preset.portrait ? { frame_variant: 'portrait' } : {}),
        },
        adjustments,
        problems: found,
    };
}

/**
 * Compiles every shot of a sequence of the catalog, each cut to the next; a shot whose aim the subject lacks is a
 * problem of that shot, never replaced by another aim.
 * @param {object} catalog
 * @param {string} sequenceId
 * @param {object} context the fields of compileShot() shared by every shot (subject, aspect, tempo, side, space, moving)
 * @return {{ok:boolean, shots:object[], duration_ms:number, problems:object[]}}
 */
export function compileSequence(catalog, sequenceId, context) {
    const sequence = (catalog.sequences || []).find((s) => s.id === sequenceId);
    if (!sequence) return { ok: false, shots: [], duration_ms: 0, problems: [{ code: 'sequence.unknown', message: `Không có chuỗi "${sequenceId}".` }] };
    const shots = sequence.shots.map((shot) => compileShot(catalog, { ...context, preset: shot.preset, aim: shot.aim, size: shot.size, side: shot.side, params: shot.params }));
    const problems = shots.flatMap((shot, index) => shot.problems.map((p) => ({ ...p, shot: index, message: `Cảnh ${index + 1}: ${p.message}` })));
    return { ok: problems.length === 0, shots, duration_ms: shots.reduce((s, shot) => s + shot.duration_ms, 0), problems };
}

/** @return {object} the preset values with those given over them, nested groups merged key by key */
function deepMerge(base, over) {
    const out = { ...base };
    for (const [key, value] of Object.entries(over)) {
        out[key] = value && typeof value === 'object' && !Array.isArray(value) && base[key] && typeof base[key] === 'object' ? deepMerge(base[key], value) : value;
    }
    return out;
}

/**
 * @param {object} obj
 * @return {object}
 */
function stripUndefined(obj) {
    return Object.fromEntries(Object.entries(obj).filter(([, v]) => v !== undefined));
}

/**
 * @param {object} catalog
 * @param {string} size
 * @return {string}
 */
function sizeLabel(catalog, size) {
    return ((catalog.shot_sizes || {})[size] || {}).label || size;
}

/**
 * World azimuth of a preset azimuth (relative to the front, mirrored by the side).
 * @param {object} ctx
 * @param {number|string} azimuth a number or "focus"
 * @return {number}
 */
function worldAzimuth(ctx, azimuth) {
    const relative = azimuth === 'focus' ? (ctx.aimView.azimuth ?? 90) : azimuth;
    return ctx.subject.front_deg + ctx.sideSign * relative;
}

/**
 * @param {object} ctx
 * @param {number|string} elevation a number or "focus"
 * @return {number}
 */
function elevationOf(ctx, elevation) {
    return elevation === 'focus' ? (ctx.aimView.elevation ?? 8) : elevation;
}

/**
 * Camera position framing a box from a world azimuth and an elevation, `scale` times the fitted distance.
 * @return {{position:number[], look:number[], distance:number}}
 */
function place(ctx, box, azimuth, elevation, scale, fill = ctx.fill) {
    const look = boxCentre(box);
    const dir = directionOf(azimuth, elevation);
    const distance = fitDistance(box, look, dir, ctx.lens, ctx.aspect, fill) * scale;
    return { position: add(look, mul(dir, distance)), look, distance };
}

/**
 * Camera position at a fixed height above the floor (low angles), framing the box from the azimuth.
 * @return {{position:number[], look:number[], distance:number}}
 */
function placeAtHeight(ctx, box, azimuth, height, scale, fill = ctx.fill) {
    const look = boxCentre(box);
    const y = ctx.subject.floor_y + Math.max(height.min_m, height.floor_share * (ctx.subject.box.max[1] - ctx.subject.floor_y));
    let elevation = 0;
    let distance = fitDistance(box, look, directionOf(azimuth, 0), ctx.lens, ctx.aspect, fill);
    for (let i = 0; i < 4; i++) {
        elevation = (Math.asin(Math.max(-1, Math.min(1, (y - look[1]) / (distance * scale)))) * 180) / Math.PI;
        distance = fitDistance(box, look, directionOf(azimuth, elevation), ctx.lens, ctx.aspect, fill);
    }
    const dir = directionOf(azimuth, elevation);
    return { position: add(look, mul(dir, distance * scale)), look, distance: distance * scale };
}

/**
 * @return {object} a camera function of the plan
 */
function fn(kind, start, end, params, ease) {
    return { kind, start_ms: start, end_ms: end, params: kind === 'static' ? {} : { ...params, ease }, segment_id: null };
}

/**
 * Builds the camera block of one attempt.
 * @param {object} ctx
 * @param {{duration:number, start:number, end:number}} timing
 * @param {number} k distance factor of the attempt
 * @return {{camera:object, tracks:object[], problems:object[]}}
 */
function build(ctx, timing, k) {
    const motion = ctx.motion;
    const travel = ctx.tempo.travel_scale;
    const box = ctx.aimBox;
    const camera = (position, look) => ({ start: { position: r3(position), look_at: r3(look), focal_mm: ctx.lens, focus_m: null, aperture: null }, film_gauge_mm: DEFAULT_FILM_GAUGE_MM, functions: [] });
    const out = (cam, functions, tracks = []) => ({ camera: { ...cam, functions }, tracks, problems: [] });
    const interpolation = ctx.ease === 'linear' ? 'linear' : 'smooth';
    switch (motion.type) {
        case 'push': {
            const azimuth = worldAzimuth(ctx, motion.azimuth_deg);
            const from = 1 + (motion.distance_from - 1) * travel;
            const at = (scale) => (motion.camera_height ? placeAtHeight(ctx, box, azimuth, motion.camera_height, scale * k) : place(ctx, box, azimuth, elevationOf(ctx, motion.elevation_deg), scale * k));
            const a = at(from);
            const b = at(motion.distance_to);
            return out(camera(a.position, a.look), [fn('dolly', timing.start, timing.end, { from: r3(a.position), to: r3(b.position), look_at: r3(a.look) }, ctx.ease)]);
        }
        case 'orbit': {
            const elevation = elevationOf(ctx, motion.elevation_deg);
            const full = Math.abs(motion.azimuth_to_deg - motion.azimuth_from_deg) >= 360;
            const mid = (motion.azimuth_from_deg + motion.azimuth_to_deg) / 2;
            const half = ((motion.azimuth_to_deg - motion.azimuth_from_deg) / 2) * (full ? 1 : travel);
            const fromDeg = worldAzimuth(ctx, mid - half);
            const toDeg = worldAzimuth(ctx, mid + half);
            let distance = 0;
            for (let i = 0; i <= 12; i++) distance = Math.max(distance, place(ctx, box, fromDeg + ((toDeg - fromDeg) * i) / 12, elevation, k).distance);
            const look = boxCentre(box);
            const radius = distance * Math.cos(rad(elevation));
            const height = look[1] + distance * Math.sin(rad(elevation));
            const start = add(look, mul(directionOf(fromDeg, elevation), distance));
            return out(camera(start, look), [fn('orbit', timing.start, timing.end, { center: r3(look), radius_m: round6(radius), from_deg: round6(fromDeg), to_deg: round6(toDeg), height_m: round6(height) }, ctx.ease)]);
        }
        case 'slide': {
            const azimuth = worldAzimuth(ctx, motion.azimuth_deg);
            const base = place(ctx, box, azimuth, elevationOf(ctx, motion.elevation_deg), k);
            const along = azimuthToDirection(ctx.subject.front_deg);
            const size = sub(box.max, box.min);
            const length = Math.abs(size[0] * along[0]) + Math.abs(size[2] * along[2]);
            const from = add(base.position, mul(along, motion.along_from * travel * length));
            const to = add(base.position, mul(along, motion.along_to * travel * length));
            const look = add(base.look, mul(along, motion.along_from * travel * length));
            return out(camera(from, look), [fn('truck', timing.start, timing.end, { from: r3(from), to: r3(to), look_at: null }, ctx.ease)]);
        }
        case 'crane': {
            const azimuth = worldAzimuth(ctx, motion.azimuth_deg);
            const low = motion.elevation_from_deg;
            const high = low + (motion.elevation_to_deg - low) * travel;
            const horizontal = Math.max(place(ctx, box, azimuth, low, k).distance * Math.cos(rad(low)), place(ctx, box, azimuth, high, k).distance * Math.cos(rad(high)));
            const look = boxCentre(box);
            const h = azimuthToDirection(azimuth);
            const at = (elevation) => [look[0] + h[0] * horizontal, look[1] + horizontal * Math.tan(rad(elevation)), look[2] + h[2] * horizontal];
            const from = at(low);
            const floorMin = ctx.subject.floor_y + ctx.catalog.limits.floor_clearance_m * 2;
            if (from[1] < floorMin) from[1] = floorMin;
            return out(camera(from, look), [fn('crane', timing.start, timing.end, { from: r3(from), to: r3(at(high)), look_at: r3(look) }, ctx.ease)]);
        }
        case 'arc': {
            const azimuthFrom = worldAzimuth(ctx, motion.azimuth_deg);
            const azimuthTo = worldAzimuth(ctx, 'azimuth_to_deg' in ctx.preset.motion ? motion.azimuth_to_deg ?? motion.azimuth_deg : motion.azimuth_deg);
            const low = motion.elevation_from_deg;
            const high = motion.elevation_to_deg;
            const look = boxCentre(box);
            const steps = Math.max(2, Math.ceil(Math.abs(high - low) / motion.step_deg));
            // Each key stands at the distance that frames the box from its own elevation: the arc closes in as it rises
            // over a long subject seen from above, instead of keeping the farthest distance of the whole arc.
            const keys = [];
            for (let i = 0; i <= steps; i++) {
                const progress = easeOf(i / steps, ctx.ease);
                const elevation = low + (high - low) * progress;
                const azimuth = azimuthFrom + (azimuthTo - azimuthFrom) * progress;
                const distance = place(ctx, box, azimuth, elevation, k).distance;
                keys.push({ t_ms: Math.round(timing.start + ((timing.end - timing.start) * i) / steps), value: r3(add(look, mul(directionOf(azimuth, elevation), distance))) });
            }
            // No holding key: a key equal to its neighbour makes the cubic overshoot backward. The track holds its first and
            // last values by itself, and on eased angles every step_deg the first and last steps are short, so the camera
            // leaves its hold and reaches its end without a jump of speed (verify() holds it to the acceleration limit).
            return out(camera(keys[0].value, look), [], [{ target: 'camera', property: 'position', interpolation: 'catmull', keys }]);
        }
        case 'top': {
            const look = boxCentre(box);
            // Only releases declaring this parameter interpret it; old snapshots keep their original orientation.
            const offset = typeof ctx.preset.motion.screen_up_deg === 'number' ? ctx.sideSign * (motion.screen_up_deg || 0) : 0;
            const front = azimuthToDirection(ctx.subject.front_deg + offset);
            const screenUp = motion.screen_up === 'rear' ? mul(front, -1) : front;
            const tilt = unit(add([0, 1, 0], mul(screenUp, -1e-4)));
            const distance = fitDistance(box, look, tilt, ctx.lens, ctx.aspect, ctx.fill, screenUp) * k;
            const position = add(look, mul(tilt, distance));
            return out(camera(position, look), [fn('static', 0, timing.duration, {}, ctx.ease)]);
        }
        case 'scan': {
            const azimuth = worldAzimuth(ctx, motion.azimuth_deg);
            const height = box.max[1] - box.min[1];
            const slice = height * motion.slice_share;
            const sliceBox = (y) => ({ min: [box.min[0], y - slice / 2, box.min[2]], max: [box.max[0], y + slice / 2, box.max[2]] });
            const lowY = Math.max(box.min[1] + slice / 2, ctx.subject.floor_y + ctx.catalog.limits.floor_clearance_m * 3);
            const highY = box.max[1] - slice / 2;
            const [y0, y1] = motion.direction === 'down' ? [highY, lowY] : [lowY, highY];
            const a = place(ctx, sliceBox(y0), azimuth, elevationOf(ctx, motion.elevation_deg), k);
            const to = add(a.position, [0, y1 - y0, 0]);
            return out(camera(a.position, a.look), [fn('pedestal', timing.start, timing.end, { from: r3(a.position), to: r3(to), look_at: null }, ctx.ease)]);
        }
        case 'reveal': {
            const s = motion.start;
            const e = motion.end;
            const begin = placeAtHeight(ctx, box, worldAzimuth(ctx, s.azimuth_deg), s.camera_height, s.distance * k);
            const finish = place(ctx, box, worldAzimuth(ctx, e.azimuth_deg), e.elevation_deg, e.distance * k);
            const centreFloor = [begin.look[0], ctx.subject.floor_y + 0.02, begin.look[2]];
            const camFloor = [begin.position[0], ctx.subject.floor_y + 0.02, begin.position[2]];
            const ground = add(camFloor, mul(sub(centreFloor, camFloor), s.look_ground_share));
            return out(camera(begin.position, ground), [], [
                { target: 'camera', property: 'position', interpolation, keys: [{ t_ms: timing.start, value: r3(begin.position) }, { t_ms: timing.end, value: r3(finish.position) }] },
                { target: 'camera', property: 'look_at', interpolation, keys: [{ t_ms: timing.start, value: r3(ground) }, { t_ms: timing.end, value: r3(finish.look) }] },
            ]);
        }
        case 'pull_reveal': {
            const azimuth = worldAzimuth(ctx, motion.azimuth_deg);
            const elevation = elevationOf(ctx, motion.elevation_deg);
            const close = place(ctx, box, azimuth, elevation, k);
            const endFill = Math.min(ctx.catalog.shot_sizes[motion.end_size].fill, ctx.catalog.limits.max_fill);
            const wide = place(ctx, ctx.subject.box, azimuth, elevation, k, endFill);
            return out(camera(close.position, close.look), [], [
                { target: 'camera', property: 'position', interpolation, keys: [{ t_ms: timing.start, value: r3(close.position) }, { t_ms: timing.end, value: r3(wide.position) }] },
                { target: 'camera', property: 'look_at', interpolation, keys: [{ t_ms: timing.start, value: r3(close.look) }, { t_ms: timing.end, value: r3(wide.look) }] },
            ]);
        }
        case 'track':
        case 'follow': {
            const heading = ctx.moving.heading_deg || 0;
            const elevation = elevationOf(ctx, motion.elevation_deg);
            const azimuth = heading + ctx.sideSign * motion.azimuth_deg;
            const base = place(ctx, box, azimuth, elevation, k);
            const targetAtStart = ctx.moving.position || base.look;
            const world = sub(base.position, targetAtStart);
            const offset = motion.type === 'follow' ? rotateByHeading(world, -heading) : world;
            const lookWorld = sub(base.look, targetAtStart);
            const lookOffset = motion.type === 'follow' ? rotateByHeading(lookWorld, -heading) : lookWorld;
            return out(camera(base.position, base.look), [fn(motion.type === 'follow' ? 'follow' : 'tracking', 0, timing.duration, {
                target: ctx.moving.target, offset: r3(offset),
                ...(lookOffset.some((v) => Math.abs(v) > 0.000001) ? { look_offset: r3(lookOffset) } : {}),
            }, ctx.ease)]);
        }
        default:
            return { camera: null, tracks: [], problems: [{ code: 'preset.motion', message: `Preset ${ctx.preset.label}: kiểu chuyển động ${motion.type} chưa hỗ trợ.` }] };
    }
}

/**
 * Samples the compiled camera at the frames of an export and checks it.
 * @param {object} ctx
 * @param {{camera:object, tracks:object[]}} result
 * @param {{duration:number, start:number, end:number}} timing
 * @return {{problems:object[], peaks:{speed:number, accel:number, turn:number}}} the first problem of each kind, with the second it
 *   happens, and the largest speed (m/s), acceleration (m/s²) and turn rate (°/s) of the camera
 */
function verify(ctx, result, timing) {
    const peaks = { speed: 0, accel: 0, turn: 0 };
    const limits = ctx.catalog.limits;
    const compiled = compileCamera({ camera: result.camera, tracks: result.tracks });
    const dt = 1000 / limits.sample_fps;
    const points = boxSamplePoints(ctx.aimBox.min, ctx.aimBox.max, 2);
    const framing = ctx.preset.framing || { when: 'always', min_visible: 0.95 };
    const found = new Map();
    const note = (code, t, message) => { if (!found.has(code)) found.set(code, { code, at_ms: Math.round(t), message: message.replace('{s}', seconds(t)) }); };
    const states = [];
    for (let t = 0; t <= timing.duration + 1e-6; t += dt) states.push({ t, state: evaluateCamera(compiled, Math.min(t, timing.duration)) });
    states.forEach(({ t, state }, i) => {
        const p = state.position;
        if (p[1] < ctx.subject.floor_y + limits.floor_clearance_m) note('camera.floor', t, 'Camera xuống sát hoặc dưới sàn ở giây {s}.');
        if (ctx.space) {
            if (p[1] > ctx.space.max[1] - limits.ceiling_clearance_m) note('camera.ceiling', t, 'Đường camera vượt trần ở giây {s}.');
            if (p[0] < ctx.space.min[0] || p[0] > ctx.space.max[0] || p[2] < ctx.space.min[2] || p[2] > ctx.space.max[2]) {
                note('camera.outside_space', t, ctx.preset.requires.includes('room_full_circle') ? 'Không đủ khoảng trống để quay vòng 360° (camera ra ngoài vùng cho phép ở giây {s}).' : 'Đường camera ra ngoài vùng cho phép ở giây {s}.');
            }
        }
        if (inside(p, ctx.subject.box, limits.subject_clearance_m)) note('camera.inside_subject', t, 'Camera lọt vào trong chủ thể ở giây {s}.');
        if (framing.when === 'always' || (framing.when === 'end' && t >= timing.end - 1e-6)) {
            const seen = visibleFraction(points, state, ctx.aspect, limits.safe_area).fraction;
            if (seen < framing.min_visible) note('camera.framing', t, `${ctx.aimLabel} ra khỏi khung ở giây {s} (thấy ${Math.round(seen * 100)}%).`);
        }
        if (i > 0) {
            const prev = states[i - 1].state;
            const step = (states[i].t - states[i - 1].t) / 1000;
            const speed = len(sub(p, prev.position)) / step;
            peaks.speed = Math.max(peaks.speed, speed);
            if (speed > limits.max_linear_speed_m_s + 1e-9) note('camera.speed', t, `Camera chạy quá nhanh (${speed.toFixed(2)} m/s, tối đa ${limits.max_linear_speed_m_s}) ở giây {s}.`);
            const a = unit(sub(prev.look_at, prev.position));
            const b = unit(sub(state.look_at, p));
            const turn = (Math.acos(Math.max(-1, Math.min(1, dot(a, b)))) * 180) / Math.PI / step;
            peaks.turn = Math.max(peaks.turn, turn);
            if (turn > limits.max_angular_speed_deg_s + 1e-9) note('camera.angular_speed', t, `Camera xoay quá nhanh (${turn.toFixed(0)}°/s, tối đa ${limits.max_angular_speed_deg_s}) ở giây {s}.`);
            if (i > 1) {
                const before = states[i - 2].state.position;
                const accel = len(add(sub(p, mul(prev.position, 2)), before)) / (step * step);
                peaks.accel = Math.max(peaks.accel, accel);
                if (accel > limits.max_linear_accel_m_s2 + 1e-9) note('camera.accel', t, `Camera tăng tốc quá gắt (${accel.toFixed(2)} m/s², tối đa ${limits.max_linear_accel_m_s2}) ở giây {s}.`);
            }
        }
    });
    return { problems: [...found.values()], peaks };
}
