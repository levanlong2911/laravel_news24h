import { checkPlan, executionFrameReport, frameTimeMs } from './timeline-evaluator.js';
import { inputProblems } from './model-builder.js';
import { checkExecution, executionProblem, inputPolicy, policyProblem, policyWarning } from './execution-contract.js';
import { compileExecution } from './execution-runtime.js';
import { cameraProblems, checkedFrames, cutawayOf, cutawayProblems } from './camera-check.js';

/**
 * The shot check aggregator of the capture page (CONTRACT §5, §7 E; SPEC §13, II.7): never one `ok` for everything.
 * `runShotChecks(stage, input, options)` answers three layers, each {ok, problems} (ok when no problem is an error; a
 * layer not evaluated is {ok: false, problems: [], skipped: true}), the file layer being PHP's:
 * - data: the core contract of the model and the plan (inputProblems of model-builder.js, as the export refuses today)
 *   and the data layer of the execution (checkExecution of execution-contract.js: schema, references, pins, times, one
 *   binding per approved step and actor).
 * - executable: what the executed plan contradicts by itself (checkPlan errors motion.path_too_short,
 *   motion.wheel_unrigged, camera.start_overridden), the executable layer of the execution (behaviors, parameters,
 *   resources, durations, write conflicts), and a runtime that cannot play the execution (execution.runtime_unsupported:
 *   it cannot compile it, or the stage gives a state without its execution part). Skipped while data fails.
 * - performance: the end state against final_state (checkPlan errors state.final_mismatch, state.final_parent,
 *   ref.character_unknown), the execution state of EVERY exported frame against the tolerances and every expected
 *   result counted on the exported frames of its step (executionFrameReport of timeline-evaluator.js: contacts, tips,
 *   feet, holds, execution.result_not_visible; its `results` are returned beside the layers), and the camera on the
 *   sampled frames (cameraProblems of camera-check.js; its motion always on every frame). Skipped while data or
 *   executable fails.
 * A code is put in its layer by LAYER_OF; a code of the execution check it does not list stays in the layer the check
 * gave it. For a layout-only reference (input reference_kind "layout_only" and its unperformed bindings) an error of a
 * binding it does not perform never skips the layers after its own: what the reference shows is still checked, and
 * capture.js sets those errors apart as not performed. A run without an execution (`input.execution` null: a legacy plan) is decided exactly as today: the camera
 * problems are reported with severity "warning", so only what checkPlan already refuses fails a layer. A per-frame
 * problem of the runtime stands once in its layer (the first frame of each code and path, as the report keeps it) and
 * on every frame it has in `samples` (the sampled frames, and every other frame with a problem).
 * The render policy the input pins (inputPolicy of execution-contract.js: `policy`, `policy_document`) decides what
 * an error does. Without one, or in the mode strict, everything above holds as written. In a relaxed mode every
 * problem of the execution, of the plan and of the camera goes through policyProblem(): an error the policy lists is
 * kept as a warning with its frame and numbers, so a layer fails — and the layers after it are skipped — only for an
 * error the policy blocks; the problems of the core contract always block. The cutaway of the shot (cutawayOf of
 * camera-check.js, or the one the caller already hid on its stage: options.cutaway) is answered under `cutaway`, its
 * solids are left out of the occlusion the camera checks measure and each is a `camera.cutaway` warning. A relaxed
 * mode pinned without its policy document is a data error (`execution.pin_mismatch` at /policy): nothing is guessed.
 * With `prompt_lines` in the input the time-coded Camera and Action lines of the approved prompt are held to what is
 * active in their range (promptConformance(): `conformance`, a `prompt.unmapped` warning for a line nothing plays).
 */

/** @var {string} */
export const SHOT_CHECKS_VERSION = 'moto-3d-shot-checks-v1';

/** @var {Object<string, 'data'|'executable'|'performance'>} the layer of each code the aggregator places itself */
export const LAYER_OF = Object.freeze({
    'execution.schema': 'data',
    'execution.ref_missing': 'data',
    'execution.pin_mismatch': 'data',
    'execution.binding_missing': 'data',
    'execution.binding_extra': 'data',
    'execution.step_mismatch': 'data',
    'execution.time_order': 'data',
    'execution.id_duplicate': 'data',
    'execution.source_changed': 'data',
    'camera.source_changed': 'data',
    'execution.unsupported_behavior': 'executable',
    'execution.parameter_invalid': 'executable',
    'execution.duration_conflict': 'executable',
    'execution.segment_order': 'executable',
    'execution.write_conflict': 'executable',
    'execution.resource_unfounded': 'executable',
    'execution.runtime_unsupported': 'executable',
    'execution.writes_mismatch': 'executable',
    'execution.result_missing': 'executable',
    'motion.path_too_short': 'executable',
    'motion.wheel_unrigged': 'executable',
    'camera.start_overridden': 'executable',
    'execution.contact_lost': 'performance',
    'execution.result_not_visible': 'performance',
    'execution.continuity_mismatch': 'performance',
    'execution.joint_limit': 'performance',
    'execution.clearance_lost': 'performance',
    'state.final_mismatch': 'performance',
    'state.final_parent': 'performance',
    'ref.character_unknown': 'performance',
    'camera.zone_exit': 'performance',
    'camera.obstructed': 'performance',
    'camera.subject_unreadable': 'performance',
    'camera.detail_unreadable': 'performance',
    'camera.speed': 'performance',
    'camera.jerk': 'performance',
});

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {Array<object>} problems
 * @return {{ok:boolean, problems:Array<object>}}
 */
function layer(problems) {
    return { ok: !problems.some((item) => item.severity === 'error'), problems };
}

/**
 * @return {{ok:boolean, problems:Array<object>, skipped:boolean}}
 */
function skipped() {
    return { ok: false, problems: [], skipped: true };
}

/**
 * The bindings a layout-only reference does not perform: the input is a render request of reference_kind
 * "layout_only" and `unperformed` names each by its binding id or its step id; none for any other input.
 * @param {object} input
 * @param {object|null} execution
 * @return {Set<string>} binding ids
 */
function unperformedOf(input, execution) {
    if (!isObject(input) || input.reference_kind !== 'layout_only' || !Array.isArray(input.unperformed)) return new Set();
    const named = new Set(input.unperformed.filter((id) => typeof id === 'string'));
    const bindings = isObject(execution) && Array.isArray(execution.bindings) ? execution.bindings.filter(isObject) : [];
    return new Set(bindings.filter((binding) => named.has(binding.binding_id) || named.has(binding.step_id)).map((binding) => binding.binding_id));
}

/**
 * @param {{ok:boolean, problems:Array<object>}} result a layer
 * @param {Set<string>} unperformed unperformedOf()
 * @return {boolean} whether the layer stops the layers after it: an error of a binding the reference performs (or of none); the errors of a binding a layout-only reference does not perform never do
 */
function stops(result, unperformed) {
    return !result.ok && result.problems.some((item) => item.severity === 'error' && !(typeof item.binding_id === 'string' && unperformed.has(item.binding_id)));
}

/**
 * A problem of the core checks (code, path, message and extras) in the format of CONTRACT §4.
 * @param {object} item
 * @param {string|null} shotId
 * @param {'error'|'warning'} severity
 * @return {object}
 */
function coreProblem(item, shotId, severity = 'error') {
    if (Array.isArray(item.event_ids) && 'severity' in item && 'binding_id' in item) return item;
    return executionProblem({
        code: item.code,
        severity,
        shot_id: shotId,
        t_ms: item.t_ms ?? null,
        frame: item.frame ?? null,
        path: item.path,
        expected: item.expected ?? null,
        actual: item.actual ?? null,
        message: item.message,
    });
}

/**
 * The layer a problem goes in: LAYER_OF, else the one its origin gives.
 * @param {object} problem
 * @param {'data'|'executable'|'performance'} origin
 * @return {'data'|'executable'|'performance'}
 */
export function layerOf(problem, origin) {
    return LAYER_OF[problem.code] || origin;
}

/**
 * The frames to sample: the frames named (exported frames only), every k-th frame and the last for a whole number k,
 * every exported frame by default.
 * @param {object} plan
 * @param {number[]|number|null|undefined} frames
 * @return {number[]}
 */
export function sampledFrames(plan, frames) {
    return checkedFrames(plan, frames ?? null);
}

/** @var {string} the warning of a time-coded line of the approved prompt that nothing of the shot plays in its range */
export const PROMPT_UNMAPPED = 'prompt.unmapped';

/** @var {string[]} the kinds of a time-coded line */
export const PROMPT_LINE_KINDS = ['camera', 'action'];

/**
 * The conformance table of a shot to its approved prompt: each time-coded line (`Camera [a–b s]`, `Action [a–b s]`, as
 * PHP hands them with whole milliseconds; the lines of the ShotSpec — the camera path segments and the action steps —
 * for a shot without an approved prompt) against what is active in its range [start_ms, end_ms). A camera line maps
 * to the camera functions of the plan whose time overlaps the range and to a camera track with a key in it; an action
 * line to the bindings of the execution whose time overlaps it and that the reference performs (the actions of the
 * plan for a plan without an execution). `match` says how well: "ref" when one of them is the segment or the step the
 * line names, "time" when one spans exactly its range, "overlap" otherwise, null when nothing is active — the only
 * mismatch. Only the times and the ids are read, never the words of a line. Pure.
 * @param {object} plan
 * @param {object|null} execution
 * @param {{source?:string, prompt?:object|null, lines:Array<{kind:string, ref?:string|null, start_ms:number, end_ms:number, text?:string}>}|null} promptLines `input.prompt_lines`
 * @param {{unperformed?:Set<string>}} options unperformed = the bindings a layout-only reference does not perform
 * @return {{source:string|null, prompt:object|null, rows:Array<{index:number, kind:string, ref:string|null, start_ms:number, end_ms:number, text:string, first_frame:number, last_frame:number, active:Array<object>, covered_ms:number, mapped:boolean, match:string|null}>, mapped:number, unmapped:number}|null} null when the input gives no lines
 */
export function promptConformance(plan, execution, promptLines, options = {}) {
    if (!isObject(promptLines) || !Array.isArray(promptLines.lines)) return null;
    const number = (value) => typeof value === 'number' && Number.isFinite(value);
    const output = (isObject(plan) && plan.output) || {};
    const fps = Number(output.fps) || 24;
    const count = Math.floor(((Number(output.duration_ms) || 0) * fps) / 1000);
    const frame = (n) => Math.min(Math.max(count - 1, 0), Math.max(0, n));
    const unperformed = options.unperformed instanceof Set ? options.unperformed : new Set();
    const functions = (isObject(plan) && isObject(plan.camera) && Array.isArray(plan.camera.functions) ? plan.camera.functions : [])
        .map((fn, index) => ({ type: 'camera_function', kind: fn.kind ?? null, ref: fn.segment_id ?? null, start_ms: fn.start_ms, end_ms: fn.end_ms, path: `/camera/functions/${index}` }));
    const tracks = (isObject(plan) && Array.isArray(plan.tracks) ? plan.tracks : [])
        .map((track, index) => ({ track, index }))
        .filter(({ track }) => isObject(track) && track.target === 'camera' && Array.isArray(track.keys) && track.keys.length > 0)
        .map(({ track, index }) => ({ type: 'camera_track', kind: track.property ?? null, ref: null, start_ms: Math.min(...track.keys.map((key) => key.t_ms)), end_ms: Math.max(...track.keys.map((key) => key.t_ms)), path: `/tracks/${index}` }));
    const bindings = isObject(execution)
        ? (Array.isArray(execution.bindings) ? execution.bindings : []).map((binding, index) => ({ binding, index }))
            .filter(({ binding }) => isObject(binding) && !unperformed.has(binding.binding_id))
            .map(({ binding, index }) => ({ type: 'binding', kind: binding.behavior_id ?? null, ref: binding.step_id ?? null, binding_id: binding.binding_id ?? null, actor: binding.actor ?? null, start_ms: binding.start_ms, end_ms: binding.end_ms, path: `/bindings/${index}` }))
        : (isObject(plan) && Array.isArray(plan.actions) ? plan.actions : []).map((action, index) => ({ type: 'action', kind: action.kind ?? null, ref: action.id ?? null, actor: action.actor ?? null, start_ms: action.start_ms, end_ms: action.end_ms, path: `/actions/${index}` }));
    const rows = promptLines.lines.map((line, index) => {
        const kind = isObject(line) && PROMPT_LINE_KINDS.includes(line.kind) ? line.kind : null;
        const start = isObject(line) && number(line.start_ms) ? line.start_ms : null;
        const end = isObject(line) && number(line.end_ms) ? line.end_ms : null;
        const ranged = kind !== null && start !== null && end !== null && end > start;
        const pool = kind === 'camera' ? [...functions, ...tracks] : bindings;
        const active = !ranged ? [] : pool.filter((item) => number(item.start_ms) && number(item.end_ms)
            && (item.end_ms > item.start_ms ? item.start_ms < end && item.end_ms > start : item.start_ms >= start && item.start_ms < end));
        const spans = active.map((item) => [Math.max(start, item.start_ms), Math.min(end, item.end_ms)]).filter(([a, b]) => b > a).sort((a, b) => a[0] - b[0]);
        let covered = 0;
        let reach = start;
        for (const [a, b] of spans) {
            if (b <= reach) continue;
            covered += b - Math.max(a, reach);
            reach = b;
        }
        const ref = isObject(line) && typeof line.ref === 'string' && line.ref !== '' ? line.ref : null;
        const match = active.length === 0 ? null
            : (ref !== null && active.some((item) => item.ref === ref) ? 'ref'
                : (active.some((item) => item.start_ms === start && item.end_ms === end) ? 'time' : 'overlap'));
        return {
            index, kind: isObject(line) ? line.kind ?? null : null, ref, start_ms: start, end_ms: end, text: isObject(line) && typeof line.text === 'string' ? line.text : '',
            first_frame: ranged ? frame(Math.ceil((start * fps) / 1000 - 1e-9)) : 0,
            last_frame: ranged ? frame(Math.ceil((end * fps) / 1000 - 1e-9) - 1) : 0,
            active, covered_ms: covered, mapped: active.length > 0, match,
        };
    });
    return {
        source: typeof promptLines.source === 'string' ? promptLines.source : null,
        prompt: isObject(promptLines.prompt) ? promptLines.prompt : null,
        rows,
        mapped: rows.filter((row) => row.mapped).length,
        unmapped: rows.filter((row) => !row.mapped).length,
    };
}

/**
 * @param {object} plan
 * @param {{rows:Array<object>}} conformance promptConformance()
 * @param {object} policy renderPolicy()
 * @return {Array<object>} one `prompt.unmapped` warning for each line nothing plays in its range, at the first frame of the range
 */
export function conformanceProblems(plan, conformance, policy) {
    const fps = Number(isObject(plan) && plan.output && plan.output.fps) || 24;
    return conformance.rows.filter((row) => !row.mapped).map((row) => policyWarning(PROMPT_UNMAPPED, policy, {
        shot_id: isObject(plan) && typeof plan.shot_id === 'string' ? plan.shot_id : null,
        step_id: row.kind === 'action' ? row.ref : null,
        t_ms: frameTimeMs(row.first_frame, fps), frame: row.first_frame, path: `/prompt_lines/lines/${row.index}`,
        expected: { measure: 'active_in_range', kind: row.kind, ref: row.ref, start_ms: row.start_ms, end_ms: row.end_ms },
        actual: { active: 0, frames: [row.first_frame, row.last_frame] },
        message: `dòng ${row.kind === 'camera' ? 'Camera' : (row.kind === 'action' ? 'Action' : JSON.stringify(row.kind))} thứ ${row.index + 1} của prompt đã duyệt [${row.start_ms}–${row.end_ms} ms]${row.ref ? ` (${row.ref})` : ''} không có ${row.kind === 'camera' ? 'hàm camera' : 'binding'} nào chạy trong khoảng đó — video vẫn dựng, báo cáo ghi lệch`,
    }));
}

/**
 * The three check layers of a loaded shot (see the module comment).
 * @param {object} stage createStage() of the shot (manifest, plan, stateAt(t) as the page renders it)
 * @param {object} input the runtime input of CONTRACT §2 (model, plan, execution, catalog, catalog_sha256, props, tolerances, behaviors…, and optional approved_steps / context for the execution check)
 * @param {{frames?:number[]|number|null, stepMs?:number, cutaway?:object|null}} options frames = the exported frames to sample (every frame by default); stepMs = the sampling of checkPlan (every frame by default); cutaway = cutawayOf() of the shot when the caller already hid it on the stage
 * @return {{format:string, version:string, shot_id:string|null, legacy:boolean, frames:number[], data:object, executable:object, performance:object, samples:Array<{frame:number, t_ms:number, problems:Array<object>}>, results:Object<string, {frames:number, shown:number, needed:number}>, core:{valid:boolean, frame_count:number, issues:Array<object>}, policy:{id:string|null, version:string|null, sha256:string|null, mode:string, relaxed:boolean}, cutaway?:object, conformance?:object}} cutaway only under a relaxed policy; conformance only when the input gives prompt_lines
 */
export function runShotChecks(stage, input, options = {}) {
    const model = stage.manifest || input.model;
    const plan = stage.plan || input.plan;
    const execution = isObject(input.execution) ? input.execution : null;
    const legacy = execution === null;
    const shotId = isObject(plan) && typeof plan.shot_id === 'string' ? plan.shot_id : null;
    const libraries = { catalog: input.catalog || null, catalogSha256: input.catalog_sha256 || null };
    const result = {
        format: 'moto-3d-shot-checks-v1',
        version: SHOT_CHECKS_VERSION,
        shot_id: shotId,
        legacy,
        frames: [],
        data: skipped(),
        executable: skipped(),
        performance: skipped(),
        samples: [],
        results: {},
        core: { valid: false, frame_count: 0, issues: [] },
    };
    const policy = inputPolicy(input);
    result.policy = { id: policy.id, version: policy.version, sha256: policy.sha256, mode: policy.mode, relaxed: policy.relaxed };
    const contract = inputProblems(model, plan, libraries).map((item) => coreProblem(item, shotId));
    const placed = { data: [...contract], executable: [], performance: [] };
    /**
     * @param {object} problem
     * @param {'data'|'executable'|'performance'} origin
     * @return {object} the problem as the policy treats it, placed in the layer of the code it came with
     */
    const place = (problem, origin) => {
        const held = policyProblem(problem, policy);
        placed[layerOf(problem, origin)].push(held);
        return held;
    };
    if (policy.problem !== null) {
        placed.data.push(executionProblem({ code: 'execution.pin_mismatch', shot_id: shotId, path: '/policy', expected: 'moto-3d-render-policy-v1', actual: policy.mode, message: `${policy.problem} — không tự đoán chính sách, không dựng` }));
    }
    let executionLayers = null;
    if (!legacy) {
        const context = { ...(isObject(input.context) ? input.context : {}) };
        for (const key of ['approved_steps', 'behaviors', 'behaviors_sha256', 'props', 'props_sha256', 'tolerances', 'tolerances_sha256']) {
            if (input[key] !== undefined && input[key] !== null) context[key] = input[key];
        }
        executionLayers = checkExecution(model, plan, execution, context).layers;
        for (const problem of executionLayers.data.problems) place(problem, 'data');
    }
    result.data = layer(placed.data);
    const unperformed = unperformedOf(input, execution);
    if (stops(result.data, unperformed)) return result;
    if (executionLayers) {
        for (const problem of executionLayers.executable.problems) place(problem, 'executable');
    }
    const core = checkPlan(model, plan, { ...libraries, ...(options.stepMs ? { stepMs: options.stepMs } : {}) });
    result.core = { valid: core.valid, frame_count: core.frame_count, issues: core.issues };
    for (const item of core.errors) place(coreProblem(item, shotId), 'performance');
    let compiled = null;
    if (!legacy) {
        try {
            compiled = compileExecution(model, plan, execution, { props: input.props || null, tolerances: input.tolerances || null });
        } catch (error) {
            placed.executable.push(executionProblem({
                code: 'execution.runtime_unsupported', shot_id: shotId, path: '',
                message: `bộ dựng 3D không dựng được execution này (${error && error.message ? error.message : error}) — không dựng thay bằng kế hoạch đơn giản`,
            }));
        }
    }
    const frames = sampledFrames(plan, options.frames);
    result.frames = frames;
    const fps = Number(plan.output && plan.output.fps) || 24;
    const states = new Map();
    const stateOf = (t) => {
        const key = String(t);
        if (!states.has(key)) states.set(key, stage.stateAt(t));
        return states.get(key);
    };
    const perFrame = new Map(frames.map((n) => [n, []]));
    let report = null;
    if (compiled) {
        const missing = frames.find((n) => !isObject(stateOf(frameTimeMs(n, fps)).execution));
        if (missing !== undefined) {
            placed.executable.push(executionProblem({
                code: 'execution.runtime_unsupported', shot_id: shotId, t_ms: frameTimeMs(missing, fps), frame: missing, path: '',
                message: `khung ${missing}: bộ dựng không trả phần thực thi của trạng thái (state.execution) cho kế hoạch có execution — không dựng thay bằng kế hoạch đơn giản`,
            }));
        } else {
            try {
                report = executionFrameReport(model, plan, execution, { props: input.props || null, tolerances: input.tolerances || null });
            } catch (error) {
                placed.executable.push(executionProblem({
                    code: 'execution.runtime_unsupported', shot_id: shotId, path: '',
                    message: `bộ dựng 3D không chạy được execution này trên các khung xuất (${error && error.message ? error.message : error}) — không dựng thay bằng kế hoạch đơn giản`,
                }));
            }
        }
    }
    result.executable = layer(placed.executable);
    if (stops(result.executable, unperformed)) {
        result.samples = frames.map((n) => ({ frame: n, t_ms: frameTimeMs(n, fps), problems: [] }));
        return result;
    }
    if (report) {
        result.results = report.results;
        for (const problem of report.problems) place(executionProblem(problem), 'performance');
        for (const sample of report.samples) {
            if (!perFrame.has(sample.frame)) perFrame.set(sample.frame, []);
            perFrame.get(sample.frame).push(...sample.problems.map((problem) => policyProblem(executionProblem({ ...problem, frame: problem.frame ?? sample.frame }), policy)));
        }
    }
    /**
     * @param {object} problem a warning the checks raise by themselves
     * @return {void}
     */
    const warn = (problem) => {
        placed.performance.push(problem);
        if (!perFrame.has(problem.frame)) perFrame.set(problem.frame, []);
        perFrame.get(problem.frame).push(problem);
    };
    const reading = { tolerances: input.tolerances || null, props: input.props || null, catalog: input.catalog || null, behaviors: input.behaviors || null, stateAt: (t) => stateOf(t) };
    let cutaway = null;
    if (policy.relaxed) {
        cutaway = isObject(options.cutaway) && Array.isArray(options.cutaway.hidden) ? options.cutaway : cutawayOf(model, plan, execution, reading);
        result.cutaway = cutaway;
        for (const problem of cutawayProblems(plan, cutaway, (code, fields) => policyWarning(code, policy, fields))) warn(problem);
    }
    const camera = cameraProblems(model, plan, execution, {
        ...reading,
        samples: frames,
        people: Array.isArray(input.people) ? input.people : [],
        ...(cutaway ? { hidden: cutaway.hidden } : {}),
    }).map((problem) => (legacy ? { ...problem, severity: 'warning' } : problem));
    for (const problem of camera) {
        const held = place(problem, 'performance');
        if (perFrame.has(problem.frame)) perFrame.get(problem.frame).push(held);
    }
    const conformance = promptConformance(plan, execution, input.prompt_lines, { unperformed });
    if (conformance) {
        result.conformance = conformance;
        for (const problem of conformanceProblems(plan, conformance, policy)) warn(problem);
    }
    result.performance = layer(placed.performance);
    result.samples = [...perFrame.keys()].sort((a, b) => a - b).map((n) => ({ frame: n, t_ms: frameTimeMs(n, fps), problems: perFrame.get(n) }));
    return result;
}
