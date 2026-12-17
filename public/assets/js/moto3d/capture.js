import { GLTFExporter } from '../../vendor/three/addons/exporters/GLTFExporter.js';
import { createStage, createStageWithAssets, checkViewState } from './stage.js';
import { loadPinnedAssets } from './asset-loader.js';
import { createRenderer, createEnvironmentMap, FramePipeline, SubjectMaskPass, actionHands, stageOwners, subjectObjects, wornObjects } from './render-passes.js';
import { applyCameraState } from './camera-rig.js';
import { contactCovers, coverCorners, cutawayOf, cutawayProblems, maskSubjectsAt, renderLayerProblems, requirementFrames } from './camera-check.js';
import { applyPolicy, inputPolicy, policyContent, policyWarning } from './execution-contract.js';
import { checkPlan, discreteState, frameCount, frameTimeMs, stateAt } from './timeline-evaluator.js';
import { MESH_UNBUILDABLE, buildModel, inputProblems } from './model-builder.js';
import { problemText } from './contract.js';
import { SEQUENCE_INVALID, blendAt, locate, sequenceContinuity, sequenceFrameCount, sequenceFromInput, shotFrameRanges } from './timeline-sequence.js';

/**
 * Capture API driven by the export executor over the DevTools protocol:
 * window.Moto3DCapture = { load({model, plan, execution, props, tolerances, preset, mode, catalog, catalog_sha256}), checkPlan(),
 * frameCount(), renderFrame(n), stateAt(ms), lastFrame(), endState(ms), renderView(name), exportGlb(), report() }. Frames render at exactly
 * preset.width x preset.height (default 1080 x 1920) with pixel ratio 1; frame n is stateAt(n * 1000 / fps). load()
 * resolves once shaders are compiled and one frame has been drawn. The last frame is frameCount() - 1; endState(ms)
 * is the evidence an export keeps of its end: the state at ms and, under `last_frame`, the state of that last frame.
 * load() first checks the model and the plan against the runtime contract (contract.js) and builds every mesh of the
 * model once (inputProblems of model-builder.js). An input with a problem — one part whose mesh cannot be built
 * (`model.mesh_unbuildable`) is one — is not built: load() answers {valid: false, problems} and every render call,
 * exportGlb() included, refuses with the problems. checkPlan() gives what the executor reads before the first frame:
 * {valid, errors} — those problems, or, for a valid plan, what the executed plan contradicts (final_state against the
 * state at duration_ms, the path against the speed).
 * A shot input with `execution: null` (or none) is a legacy run and behaves exactly as before executions existed: the stage
 * is built from the model and the plan alone and report() gives null. A shot input that carries an execution is built with
 * it (and its props and tolerances); load() then runs the checks of shot-checks.js (runShotChecks: data, executable and
 * performance layers, the performance layer on sampled frames) and checkPlan() fails with every error of a failing layer
 * (code execution_check_failed). A runtime whose state carries no execution, or that lacks the checks, fails with
 * `execution.runtime_unsupported` (code execution_runtime_unsupported): it never falls back to a legacy run. report() then
 * gives the check report (CONTRACT §5) with its samples and the key frames of the segments and the expected results.
 * The render layer runs in the same load, on the same sampled frames, once the performance layer is evaluated: each frame
 * is rendered from its state and the ID pass (render-passes.js SubjectMaskPass) measures what the frame really shows of
 * every subject and detail maskSubjectsAt() names; renderLayerProblems() (camera-check.js) turns the occlusion and the
 * readable sizes into problems of the performance layer, whose `render` says which frames were measured.
 * Mode "sequence" (CONTRACT §2) renders the whole timeline from the shots of the input: frame n of the film shows the shot
 * located at n * 1000 / fps ms at its own local time, inside the range the film keeps of it, from the stage of that shot
 * (built from its own model, plan and execution), with the colour of a dip laid over it by the alpha of blendAt() — the
 * frame the timeline preview shows. load() checks every shot, places them (sequenceFromInput: exact ranges, no stretch,
 * loop or skip, no transition the film does not cut), compares the continuity of the used ranges where the sources
 * link an action across a boundary, and runs the render layer on the frames of the film (measureSequenceRenderLayer:
 * every shot with an execution on its used range, a dip frame judged by the transition rule, not as occlusion);
 * checkPlan() fails with every error of its performance layer, report() gives the sequence report.
 * An input (or a shot of a sequence) that carries `assets` (moto-3d-asset-pins-v1) is built only from exactly those files,
 * each read and held to its sha256 first (asset-loader.js); a file missing, off its pin or not playable refuses the input
 * (code asset_check_failed, problems asset.*) and nothing is drawn in its place. The report engine names the pinned set.
 * An input that pins a render policy (`policy`, with its document under `policy.document` or `policy_document`:
 * inputPolicy of execution-contract.js) is held to it. Without one, or in the mode strict, every error refuses as
 * above. In a relaxed mode a warning never refuses an export: an error the policy lists is kept in its layer as a
 * warning with its frame and numbers, only an error the policy blocks fails a layer and checkPlan(); the approved
 * camera is never moved, and the solids of the set between it and what the shot shows are hidden for the shot when it
 * stands outside its zone or behind a wall (cutawayOf of camera-check.js, `camera.cutaway`), on the frames, in the
 * checks and in the ID pass alike. The report of such an input adds `policy`, `warnings` (every warning of the
 * layers, and those the planner handed in as `planner_warnings`), `frame_warnings` (the warnings of each frame),
 * `conformance` (the time-coded lines of the approved prompt, `prompt_lines`, against what plays in their range),
 * `cutaway` and `stills` (the first, the middle and the last frame, kept as key frames). A relaxed mode pinned
 * without its policy document refuses the input (`execution.pin_mismatch` at /policy). An error of the block class
 * content (contentFailures(): a mandatory requirement of the source the frames do not meet) fails its layer but, when it
 * is all that fails, never refuses the export: the frames are rendered as the diagnostic of a shot (or a film) that has not
 * passed its content and the report adds `content` {ok: false, problems}.
 */

/** @var {string} */
export const RENDERER_VERSION = 'moto3d-engine-1.6.0+three-r160';

/** @var {string[]} what this capture page runs beyond a legacy plan: executions of shots, and whole-timeline sequences */
export const SUPPORTS = Object.freeze(['execution-v1', 'sequence-v1']);

/** @var {string} */
export const SHOT_REPORT_FORMAT = 'moto-3d-shot-report-v1';

/** @var {string} */
export const SEQUENCE_REPORT_FORMAT = 'moto-3d-sequence-report-v1';

/** @var {string} the problem code of an execution the runtime cannot run */
export const RUNTIME_UNSUPPORTED = 'execution.runtime_unsupported';

/** @var {string} the failure code of an export whose check layer of an execution or a sequence fails */
export const EXECUTION_CHECK_FAILED = 'execution_check_failed';

/** @var {string} the failure code of an export whose execution the runtime cannot run */
export const EXECUTION_RUNTIME_UNSUPPORTED = 'execution_runtime_unsupported';

/** @var {string} the failure code of an export a pinned asset of which is missing, off its sha256 or not playable */
export const ASSET_CHECK_FAILED = 'asset_check_failed';

/** @var {number} the performance checks sample one frame in this many, besides the first, the last and every key frame */
export const SAMPLE_EVERY_FRAMES = 6;

/** @var {string} the ID pass of the render layer: every subject measured on the real scene, the hands of its action hiding it like any mesh */
export const RENDER_PASS = 'subject-mask-v3';

/** @var {string[]} */
export const CHECK_VIEWS = ['front', 'rear', 'left', 'right', 'side', 'side_left', 'side_right', 'top', 'three_quarter'];

/**
 * @return {Promise<void>}
 */
function nextFrame() {
    return new Promise((resolve) => requestAnimationFrame(() => resolve()));
}

/**
 * @param {ArrayBuffer} buffer
 * @return {string}
 */
function toBase64(buffer) {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
    return btoa(binary);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function finite(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {number} t a time of the shot, ms
 * @param {number} fps
 * @param {number} count the frames of the shot
 * @return {number} the first exported frame at or after t, held inside the frames
 */
export function frameAtOrAfter(t, fps, count) {
    if (count < 1) return 0;
    return Math.min(count - 1, Math.max(0, Math.ceil((t * fps) / 1000 - 1e-9)));
}

/**
 * @param {number} t a time of the shot, ms
 * @param {number} fps
 * @param {number} count the frames of the shot
 * @return {number} the last exported frame before t, held inside the frames
 */
export function frameBefore(t, fps, count) {
    if (count < 1) return 0;
    return Math.min(count - 1, Math.max(0, Math.ceil((t * fps) / 1000 - 1e-9) - 1));
}

/**
 * @param {number} frame
 * @return {string} the file of a key frame, keyframe_%06d.png (the executor copies frame_%06d.png to it)
 */
export function keyframeFile(frame) {
    return `keyframe_${String(frame).padStart(6, '0')}.png`;
}

/**
 * @param {Array<{frame:number, reason:string}>} rows
 * @param {number} fps
 * @return {Array<{frame:number, t_ms:number, reason:string, file:string}>} each (frame, reason) once, by frame then reason
 */
function keyframeRows(rows, fps) {
    const seen = new Map();
    for (const row of rows) seen.set(`${String(row.frame).padStart(6, '0')} ${row.reason}`, row);
    return [...seen.keys()].sort().map((key) => {
        const row = seen.get(key);
        return { frame: row.frame, t_ms: frameTimeMs(row.frame, fps), reason: row.reason, file: keyframeFile(row.frame) };
    });
}

/**
 * The moments an execution export keeps a picture of: the first and the last frame, the last frame of every segment of a
 * binding (`segment:<binding>:<stage>`) and the first frame from which every expected result must be seen (`result:<id>`).
 * With `stills` the middle frame is kept too (`middle`), so the three stills of the report each have their picture.
 * @param {object} execution
 * @param {number} fps
 * @param {number} count the frames of the shot
 * @param {boolean} stills whether the middle frame is a key frame as well
 * @return {Array<{frame:number, t_ms:number, reason:string, file:string}>}
 */
export function keyframeMoments(execution, fps, count, stills = false) {
    if (count < 1) return [];
    const rows = [{ frame: 0, reason: 'start' }, { frame: count - 1, reason: 'end' }];
    if (stills) rows.push({ frame: Math.floor((count - 1) / 2), reason: 'middle' });
    for (const binding of (isObject(execution) && Array.isArray(execution.bindings) ? execution.bindings : [])) {
        for (const segment of (isObject(binding) && Array.isArray(binding.segments) ? binding.segments : [])) {
            if (isObject(segment) && finite(segment.end_ms)) rows.push({ frame: frameBefore(segment.end_ms, fps, count), reason: `segment:${binding.binding_id}:${segment.stage}` });
        }
    }
    for (const result of (isObject(execution) && Array.isArray(execution.expected_results) ? execution.expected_results : [])) {
        if (isObject(result) && finite(result.visible_from_ms)) rows.push({ frame: frameAtOrAfter(result.visible_from_ms, fps, count), reason: `result:${result.id}` });
    }
    return keyframeRows(rows, fps);
}

/**
 * @param {number} fps
 * @param {number} count the frames of the shot
 * @return {Array<{role:'first'|'middle'|'last', frame:number, t_ms:number, file:string}>} the three stills of a report: the first, the middle and the last exported frame, each the key frame file of its frame
 */
export function stillFrames(fps, count) {
    if (count < 1) return [];
    return [['first', 0], ['middle', Math.floor((count - 1) / 2)], ['last', count - 1]].map(([role, frame]) => ({ role, frame, t_ms: frameTimeMs(frame, fps), file: keyframeFile(frame) }));
}

/**
 * Every warning of the layers of a report, in layer order, each with the layer it stands in.
 * @param {{data?:object, executable?:object, performance?:object}} layers
 * @return {Array<object>}
 */
export function layerWarnings(layers) {
    return ['data', 'executable', 'performance'].flatMap((name) => (layers[name] && Array.isArray(layers[name].problems) ? layers[name].problems : [])
        .filter((problem) => isObject(problem) && problem.severity === 'warning').map((problem) => ({ ...problem, layer: name })));
}

/**
 * The warnings of each frame of a report: a warning stands on the frame it names (`frame`, else its time), on every
 * frame of the run it reports (`actual.frames` [first, last]) and on every frame the checks found it again (`samples`
 * of runShotChecks: the per-frame problems of the runtime). Only frames with a warning are listed.
 * @param {Array<object>} warnings layerWarnings()
 * @param {Array<{frame:number, problems:Array<object>}>} samples
 * @param {number} fps
 * @param {number} count the frames of the shot
 * @return {Array<{frame:number, t_ms:number, codes:string[], warnings:number[]}>} warnings = the places in `warnings` of the ones on that frame; codes = their codes, each once, sorted
 */
export function frameWarnings(warnings, samples, fps, count) {
    const byFrame = new Map();
    const put = (frame, index, code) => {
        if (!Number.isInteger(frame) || frame < 0 || frame >= count) return;
        if (!byFrame.has(frame)) byFrame.set(frame, { refs: new Set(), codes: new Set() });
        if (index !== null) byFrame.get(frame).refs.add(index);
        byFrame.get(frame).codes.add(String(code));
    };
    const keyOf = (problem) => `${problem.code}|${problem.path}|${problem.binding_id ?? ''}`;
    const places = new Map();
    warnings.forEach((problem, index) => {
        if (!places.has(keyOf(problem))) places.set(keyOf(problem), index);
        const run = isObject(problem.actual) && Array.isArray(problem.actual.frames) && problem.actual.frames.length === 2 && problem.actual.frames.every(Number.isInteger) ? problem.actual.frames : null;
        const frame = Number.isInteger(problem.frame) ? problem.frame : (finite(problem.t_ms) ? Math.round((problem.t_ms * fps) / 1000) : null);
        if (run) for (let n = run[0]; n <= run[1]; n++) put(n, index, problem.code);
        else put(frame, index, problem.code);
    });
    for (const sample of Array.isArray(samples) ? samples : []) {
        for (const problem of (isObject(sample) && Array.isArray(sample.problems) ? sample.problems : [])) {
            if (!isObject(problem) || problem.severity !== 'warning') continue;
            put(sample.frame, places.has(keyOf(problem)) ? places.get(keyOf(problem)) : null, problem.code);
        }
    }
    return [...byFrame.keys()].sort((a, b) => a - b).map((frame) => ({ frame, t_ms: frameTimeMs(frame, fps), codes: [...byFrame.get(frame).codes].sort(), warnings: [...byFrame.get(frame).refs].sort((a, b) => a - b) }));
}

/**
 * The frames the performance checks read: one in `every`, the last one, and every key frame.
 * @param {number} count
 * @param {Array<{frame:number}>} moments
 * @param {number} every
 * @return {number[]}
 */
export function sampleFrames(count, moments = [], every = SAMPLE_EVERY_FRAMES) {
    if (count < 1) return [];
    const frames = new Set([count - 1]);
    for (let n = 0; n < count; n += Math.max(1, every)) frames.add(n);
    for (const moment of moments) if (Number.isInteger(moment.frame) && moment.frame >= 0 && moment.frame < count) frames.add(moment.frame);
    return [...frames].sort((a, b) => a - b);
}

/**
 * @param {object} problem
 * @return {boolean} whether the problem fails its layer (an error, or a problem that names no severity)
 */
function isError(problem) {
    return !isObject(problem) || problem.severity !== 'warning';
}

/**
 * @param {*} value what a check gave for one layer
 * @return {{ok:boolean, problems:Array<object>}} the layer: ok only when the check says so and no error is in it
 */
export function layerOf(value) {
    const problems = isObject(value) && Array.isArray(value.problems) ? value.problems : [];
    const layer = { ok: (!isObject(value) || value.ok !== false) && !problems.some(isError), problems };
    if (isObject(value) && value.skipped === true) layer.skipped = true;
    return layer;
}

/**
 * @param {{data:object, executable:object, performance:object}} layers
 * @return {Array<object>} every error of a failing layer, data first
 */
export function failingProblems(layers) {
    return ['data', 'executable', 'performance'].flatMap((name) => (layers[name] && !layers[name].ok ? layers[name].problems.filter(isError) : []));
}

/**
 * @param {{data:object, executable:object, performance:object}} layers
 * @param {function(object): object} policyOf the render policy (inputPolicy of execution-contract.js) a problem is held to
 * @return {Array<object>} every error of the failing layers when each is of the block classes content or action_contact of its policy
 * (the error of a mandatory requirement of the source: requirement_id, mandatory true; a contact an action needs: contact_required
 * true — under a policy that keeps those, policyContent(), Moto3DRenderPolicy::contentSplit())
 * and no layer fails without an error: the frames are rendered and kept as the diagnostic of a shot that has not passed its content,
 * its layers still fail and it is never a pass; empty when nothing fails or anything else does, which refuses the export
 */
export function contentFailures(layers, policyOf) {
    const failing = failingProblems(layers);
    const silent = ['data', 'executable', 'performance'].some((name) => layers[name] && !layers[name].ok && !layers[name].problems.some(isError));
    if (failing.length === 0 || silent) return [];
    return failing.every((problem) => isObject(problem) && policyContent(policyOf(problem), problem)) ? failing : [];
}

/**
 * @param {string} message
 * @param {object} fields
 * @return {object} the problem of an execution this runtime cannot run (CONTRACT §4)
 */
export function runtimeUnsupported(message, fields = {}) {
    return {
        code: RUNTIME_UNSUPPORTED, severity: 'error', shot_id: null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null,
        path: '/execution', expected: 'execution-v1', actual: null, message, ...fields,
    };
}

/**
 * @param {{mode:string, problem:string}} policy renderPolicy() of an input that pins a relaxed mode without its document
 * @param {string|null} shotId
 * @param {string} path where the input pins it
 * @return {object} the problem that refuses such an input: no policy is guessed (CONTRACT §4)
 */
export function policyMissing(policy, shotId = null, path = '/policy') {
    return {
        code: 'execution.pin_mismatch', severity: 'error', shot_id: shotId, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null,
        path, expected: 'moto-3d-render-policy-v1', actual: policy.mode, message: `${policy.problem} — không tự đoán chính sách, không dựng`,
    };
}

/**
 * @param {string} message
 * @param {object} fields
 * @return {object} the problem of a sequence input that cannot be placed on the timeline (CONTRACT §4)
 */
function sequenceProblem(message, fields = {}) {
    return {
        code: SEQUENCE_INVALID, severity: 'error', shot_id: null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null,
        path: '/shots', expected: null, actual: null, message, ...fields,
    };
}

/**
 * The samples of a report: every sampled frame with the problems that name it (by frame, else by time), and every other
 * frame a problem names.
 * @param {number[]} frames
 * @param {number} fps
 * @param {number} count
 * @param {Array<object>} problems
 * @return {Array<{frame:number, t_ms:number, problems:Array<object>}>}
 */
export function samplesOf(frames, fps, count, problems) {
    const byFrame = new Map(frames.map((frame) => [frame, []]));
    for (const problem of problems) {
        const frame = Number.isInteger(problem.frame) ? problem.frame : (finite(problem.t_ms) ? Math.round((problem.t_ms * fps) / 1000) : null);
        if (frame === null || frame < 0 || frame >= count) continue;
        if (!byFrame.has(frame)) byFrame.set(frame, []);
        byFrame.get(frame).push(problem);
    }
    return [...byFrame.keys()].sort((a, b) => a - b).map((frame) => ({ frame, t_ms: frameTimeMs(frame, fps), problems: byFrame.get(frame) }));
}

/**
 * @param {object} input the runtime input
 * @param {object|null} execution
 * @return {{renderer:string, supports:string[], behaviors_sha256:string|null, props_sha256:string|null, tolerances_sha256:string|null, compiler:string|null, checker:string|null, assets?:{set:string|null, sha256:string, files:Array<{id:string, version:string, sha256:string}>, bindings:Array<{target:string, asset:string, applies_to:string[]}>}}} assets only when the input pins assets: what the frames were drawn with
 */
export function engineOf(input, execution) {
    const pins = isObject(execution) && isObject(execution.pins) ? execution.pins : {};
    const pinned = (name) => (isObject(pins[name]) && typeof pins[name].sha256 === 'string' ? pins[name].sha256 : null);
    const assets = isObject(input.assets) && Array.isArray(input.assets.assets) ? {
        assets: {
            set: input.assets.set ?? null,
            sha256: String(input.assets.sha256),
            files: input.assets.assets.map((record) => ({ id: record.id, version: record.version, sha256: record.sha256 })),
            bindings: (input.assets.bindings || []).map((binding) => ({ target: binding.target, asset: binding.asset, applies_to: [...(binding.applies_to || [])] })),
            ...(input.assets.assets.some((record) => record.kind === 'character' && record.clips?.length)
                ? { character_motion: input.assets.assets.filter((record) => record.kind === 'character' && record.clips?.length)
                    .map((record) => ({ asset: record.id, engine: 'AnimationMixer+IK', clips: record.clips.map((clip) => clip.name) })) } : {}),
        },
    } : {};
    return {
        renderer: RENDERER_VERSION,
        supports: [...SUPPORTS],
        behaviors_sha256: typeof input.behaviors_sha256 === 'string' ? input.behaviors_sha256 : pinned('behaviors'),
        props_sha256: typeof input.props_sha256 === 'string' ? input.props_sha256 : pinned('props'),
        tolerances_sha256: typeof input.tolerances_sha256 === 'string' ? input.tolerances_sha256 : pinned('tolerances'),
        compiler: typeof pins.compiler === 'string' ? pins.compiler : null,
        checker: typeof pins.checker === 'string' ? pins.checker : null,
        ...assets,
    };
}

/**
 * @param {object|null} model the model of the shot (Moto3DModel)
 * @param {{ref:string, region:{kind:string, anchors:string[]}}} item a requirement on a region of the part regions contract
 * @return {boolean} whether the model gives the region: for span, the part carries both anchors of its binding (its geometry then runs from the one to the other, so the ID pass draws the part); any other region is told by the objects the stage has for it
 */
function regionBuilt(model, item) {
    if (item.region.kind !== 'span') return true;
    const id = /^part:(P\d+)$/.exec(item.ref);
    const part = id && model && Array.isArray(model.parts) ? model.parts.find((row) => row.part_id === id[1]) : null;
    const anchors = new Set((part && Array.isArray(part.anchors) ? part.anchors : []).map((anchor) => anchor.id));
    return item.region.anchors.length === 2 && item.region.anchors.every((anchor) => anchors.has(anchor));
}

/**
 * What the ID pass keeps beside a part measured on a region of the part regions contract in the drawing of the part
 * alone (render-passes.js self_occluders): lens, the lamp itself (its own housing, the lens faces being the subject);
 * exposed, every other part of the vehicle (the assembly, neither seen nor hidden); span, nothing (every solid hides it).
 * @param {object} stage
 * @param {{ref:string, region:{kind:string}}} item
 * @return {THREE.Object3D[]}
 */
function regionOccluders(stage, item) {
    if (item.region.kind === 'lens') return subjectObjects(stage, item.ref);
    if (item.region.kind !== 'exposed' || !stage.model || !stage.model.parts) return [];
    return [...stage.model.parts.entries()].filter(([id]) => `part:${id}` !== item.ref).map(([, group]) => group);
}

/**
 * The render layer of a shot that pins an execution: every frame of `frames` that has something to measure is put on the
 * stage from its state (`apply`), rendered by the ID pass for each subject and detail maskSubjectsAt() names (on the
 * objects of the stage that bear it: subjectObjects, its `fallback` when the stage has none, a person with what the
 * state says they wear: wornObjects; at its own `scale` when it names one) on the real scene — every other mesh hides
 * it, the hands of its action included — and the measures become
 * the problems of renderLayerProblems(). A row of an object names the hands of the action on it then (`hands`,
 * actionHands), beside the measure. A frame is an exported frame of the shot, or {frame, t_ms}: the frame a sequence
 * shows (its number on the film) at a time of the shot. With the library (the model and the behavior catalogue the
 * execution pins) a result is read the way its template says (camera-check.js requiredDetails: each part it is read
 * on alone, a process over its stage, a person clear of the vehicle — measured with the vehicle's objects and whether
 * the state shows the person). A requirement of the source (`checks`) is measured outside the contact patches that lie on
 * its subject on that frame (camera-check.js contactCovers(): a cloth on the face it wipes; `contact_covers` names their
 * contacts); a result never is. A part a requirement reads on a region of the part regions contract (`region`) is drawn
 * on that region — its lens faces with the lamp kept beside them, or the part with the rest of the vehicle kept beside
 * it (regionOccluders()) —, with the box of what is seen (`seen_box`); a region the model does not give (regionBuilt())
 * or the stage has nothing for is measured as showing nothing, never left unjudged. Each row names, from the owners of
 * the stage (render-passes.js stageOwners()), what hides the subject on that frame (`occluders`) and what of it the frame
 * cuts off (`cropped_frac`), so a subject out of the frame is never told as hidden, nor the reverse.
 * @param {{renderer:object, stage:object, plan:object, execution:object, frames:Array<number|{frame:number, t_ms:number}>, width:number, height:number, tolerances?:object|null, library?:{model?:object|null, behaviors?:object|null}|null, apply:function(object, number):void, Pass?:Function}} options Pass = the ID pass class (SubjectMaskPass)
 * @return {{rows:Array<{frame:number, t_ms:number, measured:Array<object>}>, problems:Array<object>, summary:{pass:string, frames:number[], measured:number}}}
 */
export function measureRenderLayer(options) {
    const { renderer, stage, plan, execution, frames, width, height } = options;
    const Pass = options.Pass || SubjectMaskPass;
    const fps = Number(plan && plan.output && plan.output.fps) || 24;
    const pass = new Pass(renderer, stage.scene, stage.camera, { width, height });
    const rows = [];
    const cameraRays = [];
    let measuredCount = 0;
    try {
        for (const entry of frames) {
            const n = isObject(entry) ? entry.frame : entry;
            const t = isObject(entry) ? entry.t_ms : frameTimeMs(n, fps);
            const exact = (t * fps) / 1000;
            const local = Math.abs(exact - Math.round(exact)) < 1e-6 ? Math.round(exact) : exact;
            const wanted = maskSubjectsAt(plan, execution, local, options.library || null).map((item) => {
                const own = item.region && !regionBuilt(options.library && options.library.model, item) ? [] : subjectObjects(stage, item.ref, item);
                return { item, objects: own.length === 0 && item.fallback ? subjectObjects(stage, item.fallback) : own };
            });
            const measurable = wanted.filter((found) => found.objects.length > 0 || found.item.lit_point === true || Boolean(found.item.region));
            if (measurable.length === 0) continue;
            const state = stage.stateAt(t);
            options.apply(state, t);
            if (typeof stage.raycast === 'function' && state.camera?.position && state.camera?.look_at) {
                const first = stage.raycast(state.camera.position, state.camera.look_at)[0];
                cameraRays.push({ frame: n, first_hit: first ? { name: first.object.name, distance_m: first.distance } : null });
            }
            for (const found of measurable) {
                const person = /^character:(CH\d+)$/.exec(found.item.ref);
                if (person) found.objects = [...found.objects, ...wornObjects(stage, state, person[1])];
                if (found.item.clear_of) found.item = { ...found.item, shown: !person || !state.characters[person[1]] || state.characters[person[1]].visible !== false };
                found.covers = Array.isArray(found.item.checks) ? contactCovers(stage.compiled || null, state, execution, stage.props || null, options.tolerances || stage.tolerances || null, [found.item.ref]) : [];
                if (found.covers.length > 0) found.item = { ...found.item, contact_covers: found.covers.map((cover) => cover.constraint_id).sort() };
            }
            const hands = measurable.map((found) => (found.item.held ? actionHands(stage, state, found.item.held, execution && execution.constraints).hands : []));
            const measured = pass.measure(measurable.map((found) => ({
                ref: found.item.ref, objects: found.objects,
                ...(found.item.lit_point ? { self_occluders: subjectObjects(stage, found.item.ref), lit: true } : {}),
                ...(found.item.region ? { self_occluders: regionOccluders(stage, found.item), seen_box: true } : {}),
                ...(found.item.scale ? { scale: found.item.scale } : {}), ...(found.item.clear_of ? { clear_of: subjectObjects(stage, found.item.clear_of) } : {}),
                ...(found.covers.length > 0 ? { covers: found.covers.map(coverCorners) } : {}),
            })), stageOwners(stage));
            measuredCount += measured.length;
            rows.push({ frame: n, t_ms: t, measured: measured.map((value, k) => ({ ...measurable[k].item, ...value, objects: measurable[k].objects.length, hands: hands[k] })) });
        }
    } finally {
        pass.dispose();
    }
    return {
        rows,
        problems: renderLayerProblems(rows, { plan, execution, library: options.library || null, tolerances: options.tolerances || null, width, height }),
        summary: { pass: RENDER_PASS, frames: rows.map((row) => row.frame), measured: measuredCount,
            ...(cameraRays.length ? { geometry: { engine: 'three-mesh-bvh', diagnostic_only: true, camera_rays: cameraRays } } : {}) },
    };
}

/**
 * The frames of the film the render layer of a sequence measures for one of its shots: the film frames that show the
 * frames a shot export of it samples (sampleFrames of its keyframeMoments: one in six, the last, the end of every
 * segment, the first frame of every result) and, for a plan of COUNTED_VERSIONS, every frame of the window of each
 * requirement of the source it measures (camera-check.js requirementFrames()), each at or after the time it shows, kept
 * only inside the used range, plus the first and the last frame the shot fills; each with the local time of the shot it
 * shows and the dip over it.
 * @param {object} sequence sequenceOf()
 * @param {number} index a shot of the sequence
 * @param {object|null} behaviors the behavior catalogue (read with the model of the shot: requirementFrames library)
 * @return {Array<{frame:number, t_ms:number, film_ms:number, blend:object|null}>} frame = the frame of the film, t_ms = the time of the shot it shows
 */
export function sequenceRenderFrames(sequence, index, behaviors = null) {
    const shot = sequence.shots[index];
    const range = shot ? shotFrameRanges(sequence)[index] : null;
    if (!range || range.frames < 1) return [];
    const fps = sequence.fps;
    const count = frameCount(shot.plan_duration_ms, fps);
    const film = new Set([range.first_frame, range.last_frame]);
    const library = { model: shot.model || null, behaviors };
    for (const k of new Set([...sampleFrames(count, keyframeMoments(shot.execution, fps, count)), ...requirementFrames(shot.plan, shot.execution, library)])) {
        const n = Math.ceil(((shot.offset_ms + frameTimeMs(k, fps) - shot.local_start_ms) * fps) / 1000 - 1e-9);
        if (n >= range.first_frame && n <= range.last_frame) film.add(n);
    }
    return [...film].sort((a, b) => a - b).map((n) => {
        const ms = frameTimeMs(n, fps);
        return { frame: n, t_ms: locate(sequence, ms).localMs, film_ms: ms, blend: blendAt(sequence, ms) };
    });
}

/**
 * The render layer of a whole-timeline export, on the frames of the film after the trim and the transitions: for every
 * shot with an execution, the subjects and details its export requires, on the frames of its used range
 * (sequenceRenderFrames), each measured by measureRenderLayer on the stage of that shot at the local time the film
 * shows. A frame under a dip (alpha above 0) shows the transition the film cuts and is judged by the transition rule
 * (sequenceFromInput, the colour check of load), never measured as occlusion: it is listed in `dips`. A problem keeps
 * the shot, its step and the local time (t_ms), names the frame of the film, and its path points into the sequence
 * input: /shots/<index>/execution/expected_results/<k> for a result, /shots/<index>/plan/... for a subject of the plan.
 * @param {{renderer:object, sequence:object, width:number, height:number, tolerances?:object|null, behaviors?:object|null, slot:function(number): Promise<{stage:object, apply:function(object, number):void}>, Pass?:Function}} options slot(index) = the stage of that shot and how a state is put on it; behaviors = the behavior catalogue (read with the model of each shot: measureRenderLayer library)
 * @return {Promise<{problems:Array<object>, summary:{pass:string, frames:number[], measured:number, dips:Array<{frame:number, shot_id:string, alpha:number}>, shots:Array<{shot_id:string, frames:number[]}>}}>}
 */
export async function measureSequenceRenderLayer(options) {
    const sequence = options.sequence;
    const problems = [];
    const summary = { pass: RENDER_PASS, frames: [], measured: 0, dips: [], shots: [] };
    for (const shot of sequence.shots) {
        if (!shot.execution) continue;
        const shown = [];
        for (const row of sequenceRenderFrames(sequence, shot.index, options.behaviors || null)) {
            if (row.blend && row.blend.alpha > 0) summary.dips.push({ frame: row.frame, shot_id: shot.shot_id, alpha: row.blend.alpha });
            else shown.push({ frame: row.frame, t_ms: row.t_ms });
        }
        if (shown.length === 0) continue;
        const slot = await options.slot(shot.index);
        const render = measureRenderLayer({
            renderer: options.renderer, stage: slot.stage, plan: shot.plan, execution: shot.execution, frames: shown,
            width: options.width, height: options.height, tolerances: options.tolerances || null, apply: slot.apply, Pass: options.Pass,
            library: { model: shot.model || null, behaviors: options.behaviors || null },
        });
        summary.frames.push(...render.summary.frames);
        summary.measured += render.summary.measured;
        summary.shots.push({ shot_id: shot.shot_id, frames: render.summary.frames });
        for (const problem of render.problems) {
            const path = String(problem.path || '');
            problems.push({ ...problem, shot_id: shot.shot_id, path: `/shots/${shot.index}/${path.startsWith('/expected_results') ? 'execution' : 'plan'}${path}` });
        }
    }
    return { problems, summary };
}

/** @var {string} the reference kind of a render request whose plan only places the set, the vehicle and the people at their source placements and runs the source camera path, without the actions it lists as unperformed */
export const LAYOUT_ONLY = 'layout_only';

/** @var {string} the status of a check of an action a layout-only reference does not perform: never a pass */
export const NOT_PERFORMED = 'not_performed';

/**
 * @param {object} input the runtime input of a shot
 * @return {{reference_kind:string, unperformed:string[]}|null} what a layout-only render request pins (reference_kind "layout_only", unperformed: binding ids, or step ids for every binding of a step); null for any other request
 */
export function layoutOnlyOf(input) {
    if (!isObject(input) || input.reference_kind !== LAYOUT_ONLY) return null;
    return { reference_kind: LAYOUT_ONLY, unperformed: (Array.isArray(input.unperformed) ? input.unperformed : []).filter((id) => typeof id === 'string') };
}

/**
 * The layers of a layout-only reference: every problem of an action it does not perform (a problem whose binding_id
 * is a binding `unperformed` names, by its id or its step) leaves its layer — the layer fails only for what the
 * reference does show; a problem of no binding (the camera, the set, a placement) stays — and every such action
 * and each of its expected results is a check `{ok: null, status: "not_performed"}` with the problems it would have
 * raised: not performed is never counted as a pass nor as a failure of the reference.
 * @param {{data:object, executable:object, performance:object}} layers
 * @param {object|null} execution
 * @param {{reference_kind:string, unperformed:string[]}} layout layoutOnlyOf()
 * @return {{layers:{data:object, executable:object, performance:object}, checks:Array<object>}}
 */
export function layoutOnlyLayers(layers, execution, layout) {
    const unperformed = new Set(layout.unperformed);
    const bindings = (isObject(execution) && Array.isArray(execution.bindings) ? execution.bindings : []).filter((binding) => isObject(binding) && (unperformed.has(binding.binding_id) || unperformed.has(binding.step_id)));
    const ids = new Set(bindings.map((binding) => binding.binding_id));
    const gone = (problem) => isObject(problem) && typeof problem.binding_id === 'string' && ids.has(problem.binding_id);
    const moved = [];
    const out = {};
    for (const name of ['data', 'executable', 'performance']) {
        const layer = layers[name];
        if (!layer) continue;
        const kept = layer.problems.filter((problem) => !gone(problem));
        const left = layer.problems.filter(gone);
        moved.push(...left);
        out[name] = { ...layer, ok: layer.ok || (left.some(isError) && !kept.some(isError)), problems: kept };
    }
    const results = isObject(execution) && Array.isArray(execution.expected_results) ? execution.expected_results : [];
    const checks = [];
    for (const binding of bindings) {
        checks.push({
            check: 'binding', binding_id: binding.binding_id, step_id: binding.step_id ?? null, behavior_id: binding.behavior_id ?? null, ok: null, status: NOT_PERFORMED, label: 'chưa thực hiện',
            problems: moved.filter((problem) => problem.binding_id === binding.binding_id).map((problem) => problem.code),
        });
        for (const result of results.filter((row) => isObject(row) && row.binding_id === binding.binding_id)) {
            checks.push({ check: 'result', id: result.id ?? null, binding_id: binding.binding_id, kind: result.kind ?? null, subject: result.subject ?? null, ok: null, status: NOT_PERFORMED, label: 'chưa thực hiện' });
        }
    }
    for (const id of layout.unperformed.filter((name) => !ids.has(name) && !bindings.some((binding) => binding.step_id === name))) {
        checks.push({ check: 'binding', binding_id: id, step_id: null, behavior_id: null, ok: null, status: NOT_PERFORMED, label: 'chưa thực hiện', problems: [] });
    }
    return { layers: out, checks };
}

/**
 * The check report of one shot export (CONTRACT §5); `file` is filled by PHP. A layout-only reference also reports
 * its reference kind, the actions it does not perform and their checks (layoutOnlyLayers()). An input that pins a
 * render policy also reports it (`policy`), every warning of its layers and of the planner (`warnings`, the planner's
 * with origin "planner"), the warnings of each frame (`frame_warnings`), the conformance table of the approved prompt
 * (`conformance`, null without prompt_lines), the cutaway (`cutaway`, null when nothing was hidden or the mode is
 * strict) and the three stills (`stills`); an input without a policy gives the report of before.
 * @param {{input:object, plan:object, execution:object, layers:object, frames:number[], keyframes:Array<object>, fps:number, count:number, layout?:{reference_kind:string, unperformed:string[], checks:Array<object>}|null, policy?:object|null, checks?:{samples?:Array<object>, conformance?:object|null, cutaway?:object|null}|null}} parts policy = inputPolicy() of the input when it pins one; checks = what runShotChecks answered
 * @return {object}
 */
export function shotReport({ input, plan, execution, layers, frames, keyframes, fps, count, layout = null, policy = null, checks = null }) {
    const report = {
        format: SHOT_REPORT_FORMAT,
        render_id: typeof input.render_id === 'string' ? input.render_id : null,
        shot_id: isObject(plan) && typeof plan.shot_id === 'string' ? plan.shot_id : null,
        layers: { data: layers.data, executable: layers.executable, performance: layers.performance, file: null },
        samples: samplesOf(frames, fps, count, layers.performance.problems),
        keyframes,
        engine: engineOf(input, execution),
        ...(layout ? { reference_kind: layout.reference_kind, unperformed: [...layout.unperformed], checks: layout.checks } : {}),
    };
    if (!policy) return report;
    const planner = (Array.isArray(input.planner_warnings) ? input.planner_warnings : []).filter(isObject).map((problem) => ({ ...problem, severity: 'warning', origin: 'planner' }));
    const own = layerWarnings(layers);
    const given = checks && isObject(checks.cutaway) && Array.isArray(checks.cutaway.hidden) ? checks.cutaway : null;
    const cutaway = given && (given.hidden.length > 0 || typeof given.error === 'string') ? given : null;
    return {
        ...report,
        policy: { id: policy.id, version: policy.version, sha256: policy.sha256, mode: policy.mode, relaxed: policy.relaxed },
        warnings: [...own, ...planner],
        frame_warnings: frameWarnings(own, checks ? checks.samples : [], fps, count),
        conformance: checks && isObject(checks.conformance) ? checks.conformance : null,
        cutaway: cutaway ? { hidden: [...cutaway.hidden], kept: [...(cutaway.kept || [])], rows: cutaway.rows, ...(typeof cutaway.error === 'string' ? { error: cutaway.error } : {}) } : null,
        stills: stillFrames(fps, count),
    };
}

/**
 * The report of an input that is not built: its data layer fails with the problems, the other layers are not run.
 * @param {object} input the runtime input (a shot with an execution, or a sequence)
 * @param {Array<object>} problems
 * @return {object}
 */
export function refusedReport(input, problems) {
    const sequence = input.mode === 'sequence';
    const skipped = () => layerOf({ ok: false, problems: [], skipped: true });
    const plan = isObject(input.plan) ? input.plan : null;
    return {
        format: sequence ? SEQUENCE_REPORT_FORMAT : SHOT_REPORT_FORMAT,
        ...(sequence
            ? { key: typeof input.key === 'string' ? input.key : null, shots: [], continuity: [] }
            : { render_id: typeof input.render_id === 'string' ? input.render_id : null, shot_id: plan && typeof plan.shot_id === 'string' ? plan.shot_id : null }),
        layers: { data: layerOf({ ok: false, problems }), executable: skipped(), performance: skipped(), file: null },
        samples: [],
        keyframes: [],
        engine: engineOf(input, sequence ? null : input.execution),
    };
}

/**
 * The key frames of a whole-timeline export: the first and the last frame each shot fills, and the first frame after every
 * boundary with a dip (the frame under the full colour).
 * @param {object} sequence sequenceOf()
 * @return {Array<{frame:number, t_ms:number, reason:string, file:string}>}
 */
export function sequenceKeyframes(sequence) {
    const rows = [];
    for (const range of shotFrameRanges(sequence)) {
        if (range.frames < 1) continue;
        rows.push({ frame: range.first_frame, reason: `shot_start:${range.shot_id}` }, { frame: range.last_frame, reason: `shot_end:${range.shot_id}` });
        const transition = sequence.shots[range.index].transition_in;
        if (transition && transition.effect === 'dip') rows.push({ frame: range.first_frame, reason: `dip:${sequence.shots[range.index - 1].shot_id}->${range.shot_id}` });
    }
    return keyframeRows(rows, sequence.fps);
}

/**
 * The check report of a whole-timeline export: the layers (data: the input places every shot; executable: every shot with
 * an execution can be run; performance: the continuity of the used ranges and the render layer on the frames of the film,
 * `render` saying which frames were measured and which were under a dip), the frames each shot fills, every boundary
 * compared, the samples (every frame of the film a problem names, the continuity ones first), the key frames and the
 * engine; `file` is filled by PHP.
 * @param {{input:object, sequence:object, layers:object, continuity:object}} parts
 * @return {object}
 */
export function sequenceReport({ input, sequence, layers, continuity }) {
    const count = sequenceFrameCount(sequence);
    const samples = new Map();
    for (const row of continuity.boundaries) if (row.frame >= 0 && row.frame < count && row.problems.length > 0) samples.set(row.frame, [...row.problems]);
    const rendered = (layers.performance && Array.isArray(layers.performance.problems) ? layers.performance.problems : []).filter((problem) => !(continuity.problems || []).includes(problem));
    for (const problem of rendered) {
        if (!Number.isInteger(problem.frame) || problem.frame < 0 || problem.frame >= count) continue;
        if (!samples.has(problem.frame)) samples.set(problem.frame, []);
        samples.get(problem.frame).push(problem);
    }
    return {
        format: SEQUENCE_REPORT_FORMAT,
        key: typeof input.key === 'string' ? input.key : null,
        total_ms: sequence.total_ms,
        fps: sequence.fps,
        frames: count,
        layers: { data: layers.data, executable: layers.executable, performance: layers.performance, file: null },
        shots: shotFrameRanges(sequence).map((range) => ({ ...range, transition_in: sequence.shots[range.index].transition_in, execution: sequence.shots[range.index].execution !== null })),
        continuity: continuity.boundaries.map((row) => ({ ...row, problems: row.problems.length })),
        samples: [...samples.keys()].sort((a, b) => a - b).map((frame) => ({ frame, t_ms: frameTimeMs(frame, sequence.fps), problems: samples.get(frame) })),
        keyframes: sequenceKeyframes(sequence),
        engine: { ...engineOf(input, null), catalog_sha256: typeof input.catalog_sha256 === 'string' ? input.catalog_sha256 : null },
    };
}

/**
 * Capture session bound to one canvas.
 */
export class CaptureSession {
    /**
     * @param {HTMLElement} host element that receives the canvas
     */
    constructor(host) {
        this.host = host;
        this.stage = null;
        this.renderer = null;
        this.pipeline = null;
        this.canvas = null;
        this.preset = null;
        this.mode = null;
        this.input = null;
        this.problems = [];
        this.checked = null;
        this.layers = null;
        this.failure = null;
        this.reportValue = null;
        this.sequence = null;
        this.slots = new Map();
        this.environmentMap = null;
        this.composite = null;
        this.assetSets = new Map();
        this.policy = inputPolicy(null);
        this.cutaway = null;
    }

    /**
     * The cutaway of a shot under its policy, hidden on its stage: nothing in a strict mode.
     * @param {object} stage createStage() of the shot
     * @param {object} model
     * @param {object|null} execution
     * @param {object} policy renderPolicy() of the shot
     * @param {object} libraries the runtime input that carries tolerances, props and behaviors
     * @return {object|null} cutawayOf(), null in a strict mode
     */
    cut(stage, model, execution, policy, libraries) {
        if (!policy.relaxed || !stage.plan) return null;
        try {
            const cutaway = cutawayOf(model, stage.plan, execution, {
                tolerances: libraries.tolerances || null, props: execution ? libraries.props || null : null, behaviors: libraries.behaviors || null, stateAt: (t) => stage.stateAt(t),
            });
            stage.environment.cutaway(cutaway.hidden);
            return cutaway;
        } catch (error) {
            return { hidden: [], rows: [], kept: [], frames: 0, error: String(error && error.message ? error.message : error) };
        }
    }

    /**
     * @param {{model:object, plan?:object|null, execution?:object|null, props?:object|null, tolerances?:object|null, preset?:{width?:number, height?:number, fps?:number}, mode?:'shot'|'model'|'sequence', catalog?:object|null, catalog_sha256?:string|null, shots?:Array<object>}} input catalog = the environment catalogue with its hash, when the page has them; shots = the shots of a sequence
     * @return {Promise<{valid:boolean, problems:Array<object>, frame_count:number, duration_ms:number, width:number, height:number, fps:number, renderer_version:string, build_errors:Array<object>, warnings:string[]}>}
     */
    async load(input) {
        this.dispose();
        const mode = input.mode || (input.plan ? 'shot' : 'model');
        if (mode === 'sequence') return this.loadSequence(input);
        const plan = mode === 'shot' ? input.plan : null;
        if (mode === 'shot' && !plan) throw new Error('mode "shot" needs a plan');
        const output = (plan && typeof plan === 'object' && plan.output) || {};
        const preset = input.preset || {};
        const width = preset.width || output.width || 1080;
        const height = preset.height || output.height || 1920;
        const fps = preset.fps || output.fps || 24;
        const execution = mode === 'shot' && isObject(input.execution) ? input.execution : null;
        this.preset = { width, height, fps };
        this.mode = mode;
        this.input = { model: input.model, plan, execution, raw: input, options: { catalog: input.catalog || null, catalogSha256: input.catalog_sha256 || null } };
        this.checked = null;
        /**
         * @param {Array<object>} problems
         * @return {object} what load() answers for an input that is not built
         */
        const refused = (problems) => ({
            valid: false, problems, frame_count: 0, duration_ms: Number(output.duration_ms) || 0, width, height, fps,
            renderer_version: RENDERER_VERSION, build_errors: problems.filter((item) => item.code === MESH_UNBUILDABLE), warnings: [],
        });
        this.policy = inputPolicy(input);
        this.cutaway = null;
        this.problems = inputProblems(input.model, plan, this.input.options);
        if (this.problems.length === 0 && this.policy.problem !== null) this.problems = [policyMissing(this.policy, isObject(plan) ? plan.shot_id ?? null : null)];
        if (this.problems.length > 0) {
            if (execution) this.reportValue = refusedReport(input, this.problems);
            return refused(this.problems);
        }
        let stage = null;
        try {
            stage = await createStageWithAssets({ model: input.model, plan, mode, width, height, catalog: this.input.options.catalog, ...(execution ? { execution, props: input.props || null, tolerances: input.tolerances || null } : {}), ...(mode === 'shot' && input.assets ? { assets: input.assets } : {}), ...(mode === 'shot' && isObject(input.studio) ? { studio: input.studio } : {}) });
        } catch (error) {
            if (!Array.isArray(error.problems)) throw error;
            this.problems = error.problems;
            if (execution) this.reportValue = refusedReport(input, this.problems);
            return refused(this.problems);
        }
        this.canvas = document.createElement('canvas');
        this.canvas.width = width;
        this.canvas.height = height;
        this.canvas.style.width = `${Math.round(width / 4)}px`;
        this.canvas.style.height = `${Math.round(height / 4)}px`;
        (this.host || document.body).appendChild(this.canvas);
        this.renderer = createRenderer({ canvas: this.canvas, width, height, pixelRatio: 1, preserveDrawingBuffer: true });
        this.stage = stage;
        this.stage.scene.environment = createEnvironmentMap(this.renderer);
        this.pipeline = new FramePipeline(this.renderer, this.stage.scene, this.stage.camera, width, height);
        if (mode === 'shot') this.cutaway = this.cut(this.stage, input.model, execution, this.policy, input);
        const first = this.stage.stateAt(0);
        if (execution) await this.checkExecution(first);
        this.applyShotState(first, 0);
        if (this.renderer.compileAsync) await this.renderer.compileAsync(this.stage.scene, this.stage.camera);
        else this.renderer.compile(this.stage.scene, this.stage.camera);
        this.pipeline.render(mode === 'shot' ? first.camera : null);
        await nextFrame();
        const warnings = [...first.warnings];
        if (mode === 'shot' && !this.input.options.catalog) warnings.push('environment catalogue not given: the template of the set was not checked');
        return {
            valid: true,
            problems: [],
            frame_count: this.frameCount(),
            duration_ms: this.stage.duration_ms,
            width,
            height,
            fps,
            renderer_version: RENDERER_VERSION,
            build_errors: [...this.stage.model.errors, ...this.stage.environment.errors],
            warnings,
        };
    }

    /**
     * The checks of a shot that carries an execution, run once at load: the runtime must give the state of the execution,
     * then runShotChecks of shot-checks.js reads the stage on the sampled frames. Sets the layers, the failure and the report.
     * @param {object} first the state at 0 ms
     * @return {Promise<void>}
     */
    async checkExecution(first) {
        const execution = this.input.execution;
        const fps = this.preset.fps;
        const count = this.frameCount();
        const pinned = this.input.raw.policy !== undefined && this.input.raw.policy !== null;
        const keyframes = keyframeMoments(execution, fps, count, pinned);
        const frames = sampleFrames(count, keyframes);
        const shotId = isObject(this.input.plan) ? this.input.plan.shot_id ?? null : null;
        const unsupported = (message) => ({
            data: layerOf({ ok: false, problems: [], skipped: true }),
            executable: layerOf({ ok: false, problems: [runtimeUnsupported(message, { shot_id: shotId })] }),
            performance: layerOf({ ok: false, problems: [], skipped: true }),
        });
        let layers = null;
        let answered = null;
        if (!isObject(first) || !isObject(first.execution)) {
            layers = unsupported('Bộ dựng 3D này không trả trạng thái thực thi (state.execution) cho kế hoạch có execution — không dựng thay bằng kế hoạch đơn giản.');
        } else {
            let checks = null;
            try {
                checks = await import('./shot-checks.js');
            } catch (error) {
                checks = null;
            }
            if (!checks || typeof checks.runShotChecks !== 'function') {
                layers = unsupported('Bộ dựng 3D này thiếu bộ kiểm shot-checks.js (runShotChecks) — không xuất khi chưa kiểm được execution.');
            } else {
                const result = await checks.runShotChecks(this.stage, this.input.raw, { frames, fps, keyframes, ...(this.cutaway ? { cutaway: this.cutaway } : {}) });
                answered = isObject(result) ? result : null;
                layers = { data: layerOf(result && result.data), executable: layerOf(result && result.executable), performance: layerOf(result && result.performance) };
                if (!layers.performance.skipped) layers.performance = this.withRenderLayer(layers.performance, [...new Set([...frames, ...requirementFrames(this.input.plan, execution, { model: this.input.model, behaviors: this.input.raw.behaviors || null })])].sort((a, b) => a - b), shotId);
                if (!layers.performance.skipped && this.cutaway && typeof this.cutaway.error === 'string') {
                    layers.performance = { ...layers.performance, problems: [...layers.performance.problems, policyWarning('camera.cutaway', this.policy, {
                        shot_id: shotId, path: '/camera', actual: { hidden: [], error: this.cutaway.error },
                        message: `không tính được phần ẩn bối cảnh giữa camera và chủ thể (${this.cutaway.error}) — dựng với bối cảnh đầy đủ, camera giữ nguyên`,
                    })] };
                }
            }
        }
        const layoutOnly = layoutOnlyOf(this.input.raw);
        let layout = null;
        if (layoutOnly) {
            const split = layoutOnlyLayers(layers, execution, layoutOnly);
            const unchecked = ['data', 'executable', 'performance'].some((name) => layers[name].skipped) || layers.executable.problems.some((problem) => problem.code === RUNTIME_UNSUPPORTED);
            if (!unchecked) layers = split.layers;
            layout = { ...layoutOnly, checks: split.checks };
        }
        this.layers = layers;
        const failing = failingProblems(layers);
        const content = contentFailures(layers, () => this.policy);
        const unsupportedRun = failing.some((problem) => problem.code === RUNTIME_UNSUPPORTED);
        this.failure = failing.length === 0 || content.length > 0 ? null : { code: unsupportedRun ? EXECUTION_RUNTIME_UNSUPPORTED : EXECUTION_CHECK_FAILED, problems: failing };
        this.reportValue = shotReport({
            input: this.input.raw, plan: this.input.plan, execution, layers, frames, keyframes, fps, count, layout,
            policy: pinned ? this.policy : null,
            checks: { samples: answered ? answered.samples : [], conformance: answered ? answered.conformance ?? null : null, cutaway: this.cutaway },
        });
        if (content.length > 0) this.reportValue = { ...this.reportValue, content: { ok: false, problems: content } };
    }

    /**
     * The performance layer with the render layer of the loaded shot added (measureRenderLayer on the sampled frames, and
     * for a plan of COUNTED_VERSIONS every frame of the windows of its requirements: camera-check.js requirementFrames());
     * without a renderer nothing can be measured, which fails the layer (execution.runtime_unsupported).
     * @param {{ok:boolean, problems:Array<object>}} performance
     * @param {number[]} frames
     * @param {string|null} shotId
     * @return {{ok:boolean, problems:Array<object>, render:object}}
     */
    withRenderLayer(performance, frames, shotId) {
        if (!this.renderer || !this.stage) {
            const problem = runtimeUnsupported('Bộ dựng 3D này không có renderer để đo lớp hình đã dựng (ID pass) — không xuất khi chưa đo được.', { shot_id: shotId, path: '/expected_results' });
            return { ...layerOf({ ok: false, problems: [...performance.problems, problem] }), render: { pass: RENDER_PASS, frames: [], measured: 0 } };
        }
        const render = measureRenderLayer({
            renderer: this.renderer,
            stage: this.stage,
            plan: this.input.plan,
            execution: this.input.execution,
            frames,
            width: this.preset.width,
            height: this.preset.height,
            tolerances: this.input.raw.tolerances || null,
            library: { model: this.input.model, behaviors: this.input.raw.behaviors || null },
            apply: (state, t) => this.applyShotState(state, t),
        });
        const measuredProblems = applyPolicy(render.problems, this.policy);
        const problems = [...performance.problems, ...measuredProblems];
        return { ...layerOf({ ok: performance.ok && !measuredProblems.some(isError), problems }), render: render.summary };
    }

    /**
     * Loads the whole timeline (mode "sequence").
     * @param {object} input
     * @return {Promise<object>} what load() answers
     */
    async loadSequence(input) {
        const preset = input.preset || {};
        const width = preset.width || 1080;
        const height = preset.height || 1920;
        const fps = preset.fps || 24;
        this.preset = { width, height, fps };
        this.mode = 'sequence';
        this.input = { model: null, plan: null, execution: null, raw: input, options: { catalog: input.catalog || null, catalogSha256: input.catalog_sha256 || null } };
        this.checked = null;
        /**
         * @param {Array<object>} problems
         * @return {object}
         */
        const refused = (problems) => ({
            valid: false, problems, frame_count: 0, duration_ms: 0, width, height, fps,
            renderer_version: RENDERER_VERSION, build_errors: problems.filter((item) => item.code === MESH_UNBUILDABLE), warnings: [],
        });
        const problems = [];
        const shots = Array.isArray(input.shots) ? input.shots : [];
        shots.forEach((shot, index) => {
            const libraries = shot?.catalog ? {catalog: shot.catalog, catalogSha256: shot.catalog_sha256} : this.input.options;
            const found = isObject(shot) ? inputProblems(shot.model, shot.plan, libraries) : [sequenceProblem(`shot ${index + 1} không phải một object`)];
            for (const item of found) problems.push({ ...item, path: `/shots/${index}${item.path ? (String(item.path).startsWith('/') ? item.path : `/${item.path}`) : ''}`, shot_id: isObject(shot) ? shot.shot_id ?? null : null });
        });
        let sequence = null;
        if (problems.length === 0) {
            try {
                sequence = sequenceFromInput(input);
            } catch (error) {
                problems.push(sequenceProblem(`Không đặt được các shot lên timeline: ${error.message}`));
            }
        }
        if (sequence && sequence.fps !== fps) problems.push(sequenceProblem(`Timeline ${sequence.fps} fps, preset xuất ${fps} fps.`, { expected: fps, actual: sequence.fps }));
        if (sequence && Number.isInteger(input.expected_frames) && input.expected_frames !== sequenceFrameCount(sequence)) {
            problems.push(sequenceProblem(`Timeline có ${sequenceFrameCount(sequence)} khung, yêu cầu ghim ${input.expected_frames} khung.`, { expected: input.expected_frames, actual: sequenceFrameCount(sequence) }));
        }
        if (sequence && typeof document !== 'undefined') {
            const probe = document.createElement('canvas').getContext('2d');
            for (const boundary of sequence.boundaries) {
                if (boundary.effect !== 'dip') continue;
                probe.fillStyle = '#010203';
                probe.fillStyle = boundary.colour;
                if (probe.fillStyle === '#010203' && String(boundary.colour).toLowerCase() !== '#010203') problems.push(sequenceProblem(`Màu dip ${JSON.stringify(boundary.colour)} vào ${boundary.to} không phải màu vẽ được.`, { shot_id: boundary.to, actual: boundary.colour }));
            }
        }
        this.assetSets = new Map();
        if (problems.length === 0) {
            for (const [index, shot] of shots.entries()) {
                if (!isObject(shot) || !isObject(shot.assets)) continue;
                const key = String(shot.assets.sha256);
                if (this.assetSets.has(key)) continue;
                const loaded = await loadPinnedAssets(shot.assets);
                if (loaded.ok) this.assetSets.set(key, loaded);
                else for (const item of loaded.problems) problems.push({ ...item, shot_id: shot.shot_id ?? null, path: `/shots/${index}${item.path}` });
            }
        }
        if (problems.length > 0) {
            for (const loaded of this.assetSets.values()) loaded.dispose();
            this.assetSets.clear();
            this.problems = problems;
            this.reportValue = refusedReport(input, problems);
            return refused(problems);
        }
        this.sequence = sequence;
        this.canvas = document.createElement('canvas');
        this.canvas.width = width;
        this.canvas.height = height;
        this.canvas.style.width = `${Math.round(width / 4)}px`;
        this.canvas.style.height = `${Math.round(height / 4)}px`;
        (this.host || document.body).appendChild(this.canvas);
        this.composite = document.createElement('canvas');
        this.composite.width = width;
        this.composite.height = height;
        this.renderer = createRenderer({ canvas: this.canvas, width, height, pixelRatio: 1, preserveDrawingBuffer: true });
        this.environmentMap = createEnvironmentMap(this.renderer);
        const executable = [];
        for (const shot of sequence.shots) {
            if (!shot.execution) continue;
            const state = this.slotState(shot.index, shot.local_start_ms);
            if (!isObject(state.execution)) executable.push(runtimeUnsupported(`${shot.shot_id}: bộ dựng 3D này không trả trạng thái thực thi (state.execution) — không dựng thay bằng kế hoạch đơn giản.`, { shot_id: shot.shot_id }));
        }
        const continuity = executable.length > 0
            ? { ok: true, boundaries: [], problems: [] }
            : sequenceContinuity(sequence, null, { tolerances: input.tolerances || null, stateOf: (shot, localMs) => this.slotState(shot.index, localMs) });
        const aspect = width / height;
        const render = executable.length > 0 ? null : await measureSequenceRenderLayer({
            renderer: this.renderer, sequence, width, height, tolerances: input.tolerances || null, behaviors: input.behaviors || null,
            slot: async (index) => {
                const slot = await this.slotReady(index);
                return { stage: slot.stage, apply: (state, t) => { slot.stage.apply(state, aspect); slot.stage.environment.update(this.renderer, t); } };
            },
        });
        const policyFor = (problem) => inputPolicy(sequence.shots.find((shot) => shot.shot_id === problem.shot_id) || null, input);
        if (render) {
            render.problems = render.problems.map((problem) => applyPolicy([problem], policyFor(problem))[0]);
            continuity.problems = continuity.problems.map((problem) => applyPolicy([problem], policyFor(problem))[0]);
            continuity.ok = !continuity.problems.some(isError);
        }
        this.evict(0);
        const performance = render === null
            ? layerOf({ ok: false, problems: [], skipped: true })
            : { ...layerOf({ ok: continuity.ok && !render.problems.some(isError), problems: [...continuity.problems, ...render.problems] }), render: render.summary };
        this.layers = {
            data: layerOf({ ok: true, problems: [] }),
            executable: layerOf({ ok: executable.length === 0, problems: executable }),
            performance,
        };
        const failing = failingProblems(this.layers);
        const content = contentFailures(this.layers, policyFor);
        this.failure = failing.length === 0 || content.length > 0 ? null : { code: executable.length > 0 ? EXECUTION_RUNTIME_UNSUPPORTED : EXECUTION_CHECK_FAILED, problems: failing };
        this.reportValue = sequenceReport({ input, sequence, layers: this.layers, continuity });
        if (content.length > 0) this.reportValue = { ...this.reportValue, content: { ok: false, problems: content } };
        await this.slotReady(0);
        await this.renderFrame(0);
        await nextFrame();
        return {
            valid: true,
            problems: [],
            frame_count: this.frameCount(),
            duration_ms: sequence.total_ms,
            width,
            height,
            fps,
            renderer_version: RENDERER_VERSION,
            build_errors: [],
            warnings: this.input.options.catalog ? [] : ['environment catalogue not given: the template of the sets was not checked'],
        };
    }

    /**
     * The scene of one shot of the sequence, built once from its own model, plan and execution.
     * @param {number} index
     * @return {{stage:object, pipeline:FramePipeline, compiled:boolean}}
     */
    slot(index) {
        let slot = this.slots.get(index);
        if (slot) return slot;
        const shot = this.sequence.shots[index];
        const raw = this.input.raw;
        const pinned = Array.isArray(raw.shots) && isObject(raw.shots[index]) && isObject(raw.shots[index].assets) ? this.assetSets.get(String(raw.shots[index].assets.sha256)) : null;
        const stage = createStage({
            model: shot.model, plan: shot.plan, mode: 'shot', width: this.preset.width, height: this.preset.height, catalog: shot.catalog || this.input.options.catalog,
            ...(shot.execution ? { execution: shot.execution, props: raw.props || null, tolerances: raw.tolerances || null } : {}),
            ...(pinned ? { loadedAssets: pinned, ownsAssets: false } : {}),
            ...(Array.isArray(raw.shots) && isObject(raw.shots[index]) && isObject(raw.shots[index].studio) ? { studio: raw.shots[index].studio } : {}),
        });
        stage.scene.environment = this.environmentMap;
        this.cut(stage, shot.model, shot.execution, inputPolicy(shot, raw), raw);
        slot = { stage, pipeline: new FramePipeline(this.renderer, stage.scene, stage.camera, this.preset.width, this.preset.height), compiled: false };
        this.slots.set(index, slot);
        return slot;
    }

    /**
     * @param {number} index a shot of the sequence
     * @param {number} localMs a time of that shot
     * @return {object} the state of the shot then, from the stage it is rendered with; every scene further than one shot from it is freed
     */
    slotState(index, localMs) {
        this.evict(index);
        return this.slot(index).stage.stateAt(localMs);
    }

    /**
     * @param {number} index
     * @return {Promise<{stage:object, pipeline:FramePipeline, compiled:boolean}>} the scene of that shot with its shaders compiled; every scene further than one shot from it is freed
     */
    async slotReady(index) {
        const slot = this.slot(index);
        this.evict(index);
        if (!slot.compiled) {
            if (this.renderer.compileAsync) await this.renderer.compileAsync(slot.stage.scene, slot.stage.camera);
            else this.renderer.compile(slot.stage.scene, slot.stage.camera);
            slot.compiled = true;
        }
        return slot;
    }

    /**
     * @param {number} index
     * @return {void}
     */
    evict(index) {
        for (const [other, slot] of this.slots) {
            if (Math.abs(other - index) <= 1) continue;
            slot.pipeline.dispose();
            slot.stage.dispose();
            this.slots.delete(other);
        }
    }

    /**
     * What decides whether the loaded input may be exported, read by the executor before the first frame.
     * @return {{valid:boolean, errors:Array<{code:string, path:string, message:string}>, frame_count:number, issues:Array<object>, code?:string|null, layers?:object}} errors = the problems of the contract (valid false), or what the executed plan contradicts, or the errors of a failing check layer of an execution or a sequence (code names the failure)
     */
    checkPlan() {
        if (!this.input) throw new Error('load first');
        if (this.problems.length > 0) return { valid: false, errors: this.problems, frame_count: 0, issues: [], ...(this.problems.every((problem) => String(problem.code).startsWith('asset.')) ? { code: ASSET_CHECK_FAILED } : {}) };
        if (this.mode === 'model') return { valid: true, errors: [], frame_count: 0, issues: [] };
        if (!this.checked && this.mode === 'sequence') {
            this.checked = { valid: true, errors: this.failure ? this.failure.problems : [], frame_count: this.frameCount(), issues: [], code: this.failure ? this.failure.code : null, layers: this.layers };
        }
        if (!this.checked) {
            const result = checkPlan(this.input.model, this.input.plan, this.input.options);
            this.checked = { valid: result.valid, errors: result.errors, frame_count: result.frame_count, issues: result.issues };
            if (this.input.execution) {
                const failing = result.errors.length === 0 && this.failure ? this.failure.problems : [];
                this.checked = { ...this.checked, errors: [...result.errors, ...failing], code: failing.length > 0 ? this.failure.code : null, layers: this.layers };
            }
        }
        return this.checked;
    }

    /**
     * @return {object|null} the check report of the loaded input: a shot with an execution, or a sequence; null for a legacy shot or a model
     */
    report() {
        if (!this.input) throw new Error('load first');
        return this.reportValue;
    }

    /**
     * Refuses to draw an input that failed the contract.
     * @return {void}
     */
    need() {
        if (this.problems.length > 0) {
            throw new Error(`refused, ${this.problems.length} problem(s) of the 3D contract: ${this.problems.slice(0, 3).map(problemText).join(' | ')}`);
        }
        if (!this.stage && !this.sequence) throw new Error('load first');
    }

    /**
     * @return {number}
     */
    frameCount() {
        if (this.mode === 'sequence') return this.sequence ? sequenceFrameCount(this.sequence) : 0;
        if (!this.stage || this.mode !== 'shot') return 0;
        return Math.floor((this.stage.duration_ms * this.preset.fps) / 1000);
    }

    /**
     * @param {object} state
     * @param {number} t
     * @return {void}
     */
    applyShotState(state, t) {
        const aspect = this.preset.width / this.preset.height;
        this.stage.apply(state, aspect);
        if (this.mode !== 'shot') {
            applyCameraState(this.stage.camera, checkViewState('three_quarter', this.stage.restBox(), aspect), aspect);
        }
        this.stage.environment.update(this.renderer, t);
    }

    /**
     * @param {number} n frame index 0 .. frameCount - 1
     * @return {Promise<string>} data URL (image/png)
     */
    async renderFrame(n) {
        this.need();
        if (this.mode === 'sequence') return this.renderSequenceFrame(n);
        if (this.mode !== 'shot') throw new Error('load a shot first');
        const count = this.frameCount();
        if (!Number.isInteger(n) || n < 0 || n >= count) throw new Error(`frame ${n} outside 0..${count - 1}`);
        const t = frameTimeMs(n, this.preset.fps);
        const state = this.stage.stateAt(t);
        this.applyShotState(state, t);
        this.pipeline.render(state.camera);
        return this.canvas.toDataURL('image/png');
    }

    /**
     * Frame n of the whole timeline: the located shot at its local time from its own stage, the dip colour over it.
     * @param {number} n
     * @return {Promise<string>}
     */
    async renderSequenceFrame(n) {
        const count = this.frameCount();
        if (!Number.isInteger(n) || n < 0 || n >= count) throw new Error(`frame ${n} outside 0..${count - 1}`);
        const t = frameTimeMs(n, this.preset.fps);
        const at = locate(this.sequence, t);
        const slot = await this.slotReady(at.index);
        const state = slot.stage.stateAt(at.localMs);
        slot.stage.apply(state, this.preset.width / this.preset.height);
        slot.stage.environment.update(this.renderer, at.localMs);
        slot.pipeline.render(state.camera);
        const blend = blendAt(this.sequence, t);
        if (!blend || !(blend.alpha > 0)) return this.canvas.toDataURL('image/png');
        const context = this.composite.getContext('2d');
        context.globalCompositeOperation = 'source-over';
        context.globalAlpha = 1;
        context.clearRect(0, 0, this.preset.width, this.preset.height);
        context.drawImage(this.canvas, 0, 0, this.preset.width, this.preset.height);
        context.globalAlpha = Math.min(1, blend.alpha);
        context.fillStyle = blend.colour;
        context.fillRect(0, 0, this.preset.width, this.preset.height);
        context.globalAlpha = 1;
        return this.composite.toDataURL('image/png');
    }

    /**
     * @param {number} ms a time of the shot, or of the film in sequence mode
     * @return {object} the state; in sequence mode {format, t_ms, index, shot_id, local_ms, blend, state} of the shot shown then
     */
    stateAt(ms) {
        this.need();
        if (this.mode === 'sequence') {
            const at = locate(this.sequence, ms);
            return { format: 'moto-3d-sequence-state-v1', t_ms: at.t_ms, index: at.index, shot_id: at.shot_id, local_ms: at.localMs, at_end: at.at_end, blend: blendAt(this.sequence, at.t_ms), state: this.slotState(at.index, at.localMs) };
        }
        return this.stage.stateAt(ms);
    }

    /**
     * The last frame an export renders, frame frameCount - 1: its index, its time and its state. It is what the end of the
     * file shows; the instant of the duration is never a frame.
     * @return {{frame:number, t_ms:number, discrete:object, state:object}|null} discrete = the part of the state final_state is held to on that frame; null when the shot has no frame
     */
    lastFrame() {
        this.need();
        if (this.mode === 'sequence') throw new Error('a sequence has no end state of one shot');
        const count = this.frameCount();
        if (count < 1) return null;
        const t = frameTimeMs(count - 1, this.preset.fps);
        const state = this.stage.stateAt(t);
        return { frame: count - 1, t_ms: t, discrete: discreteState(state), state };
    }

    /**
     * The end-state evidence of an export: the state at ms (the duration of the shot) with its discrete part, and under
     * `last_frame` the state of the last rendered frame beside it.
     * @param {number} ms
     * @return {object}
     */
    endState(ms) {
        this.need();
        if (this.mode === 'sequence') throw new Error('a sequence has no end state of one shot');
        const state = this.stage.stateAt(ms);
        return { ...state, discrete: discreteState(state), last_frame: this.mode === 'shot' ? this.lastFrame() : null };
    }

    /**
     * Standard check view of the model at rest (front, rear, left, right, side, top, three_quarter), or "shot" (frame 0).
     * @param {string} name
     * @return {Promise<string>}
     */
    async renderView(name) {
        this.need();
        if (this.mode === 'sequence') throw new Error('a sequence has no check views');
        if (name === 'shot') return this.renderFrame(0);
        if (!CHECK_VIEWS.includes(name)) throw new Error(`unknown view ${name}`);
        const aspect = this.preset.width / this.preset.height;
        this.stage.apply(stateAt(0, this.stage.manifest, null), aspect);
        const view = checkViewState(name, this.stage.restBox(), aspect, 70);
        applyCameraState(this.stage.camera, view, aspect);
        const hidden = [];
        if (this.mode === 'shot') {
            for (const object of [this.stage.environment.root, ...[...this.stage.characters.values()].map((c) => c.root)]) {
                if (object.visible) { hidden.push(object); object.visible = false; }
            }
            this.stage.model.root.visible = true;
        }
        this.pipeline.render(null, this.stage.camera);
        const url = this.canvas.toDataURL('image/png');
        for (const object of hidden) object.visible = true;
        if (this.mode === 'shot') this.applyShotState(this.stage.stateAt(0), 0);
        return url;
    }

    /**
     * GLB of the vehicle model at rest (an export of the manifest, never edited apart from it).
     * @return {Promise<string>} base64
     */
    async exportGlb() {
        this.need();
        if (this.mode === 'sequence') throw new Error('a sequence has no single model to export');
        const fresh = buildModel(this.stage.manifest);
        if (fresh.errors.length > 0) {
            fresh.dispose();
            throw new Error(`refused, the model cannot be built whole: ${fresh.errors.slice(0, 3).map(problemText).join(' | ')}`);
        }
        fresh.root.userData.renderer_version = RENDERER_VERSION;
        const exporter = new GLTFExporter();
        const result = await exporter.parseAsync(fresh.root, { binary: true, onlyVisible: true, includeCustomExtensions: false });
        fresh.dispose();
        return toBase64(result);
    }

    /**
     * @return {void}
     */
    dispose() {
        for (const slot of this.slots.values()) {
            slot.pipeline.dispose();
            slot.stage.dispose();
        }
        this.slots.clear();
        for (const loaded of this.assetSets.values()) loaded.dispose();
        this.assetSets.clear();
        if (this.environmentMap && typeof this.environmentMap.dispose === 'function') this.environmentMap.dispose();
        if (this.pipeline) this.pipeline.dispose();
        if (this.stage) this.stage.dispose();
        if (this.renderer) this.renderer.dispose();
        if (this.canvas && this.canvas.parentNode) this.canvas.parentNode.removeChild(this.canvas);
        this.stage = null;
        this.renderer = null;
        this.pipeline = null;
        this.canvas = null;
        this.composite = null;
        this.environmentMap = null;
        this.sequence = null;
        this.input = null;
        this.problems = [];
        this.checked = null;
        this.layers = null;
        this.failure = null;
        this.reportValue = null;
    }
}

/**
 * Installs window.Moto3DCapture on a host element (default document.body).
 * @param {HTMLElement|null} host
 * @return {object}
 */
export function installCapture(host = null) {
    const session = new CaptureSession(host);
    const api = {
        load: (input) => session.load(input),
        checkPlan: () => session.checkPlan(),
        frameCount: () => session.frameCount(),
        renderFrame: (n) => session.renderFrame(n),
        stateAt: (ms) => session.stateAt(ms),
        lastFrame: () => session.lastFrame(),
        endState: (ms) => session.endState(ms),
        renderView: (name) => session.renderView(name),
        exportGlb: () => session.exportGlb(),
        report: () => session.report(),
        version: RENDERER_VERSION,
        supports: [...SUPPORTS],
        session,
    };
    window.Moto3DCapture = api;
    return api;
}

if (typeof window !== 'undefined' && typeof document !== 'undefined' && !window.Moto3DCapture) {
    installCapture(null);
}
