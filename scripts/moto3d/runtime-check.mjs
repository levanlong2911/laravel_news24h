/**
 * The runtime check of a candidate plan and its execution without a browser (App\Video\Moto3D\Moto3DRuntimeCheck, the
 * runtime_check the layout solver asks about its best candidates): the checks of the capture page (runShotChecks of
 * shot-checks.js — the data, executable and performance layers: the executed state of every exported frame against the
 * tolerances, every expected result counted on the frames of its step, the end state against final_state, and the
 * camera numbers on the frames) on a stage made of the pure stateAt of timeline-evaluator.js. No renderer: the render
 * layer of the capture page is not run here. The input is the runtime input of a shot (CONTRACT §2: model, plan,
 * execution, props, tolerances, behaviors, catalog and their sha256), as Moto3DStructure::runtime() writes it.
 * Usage: node scripts/moto3d/runtime-check.mjs <input.json>
 * Prints one JSON line {format, ok, frames, layers, problems}; exit code 0 when the check ran (whatever it found), 2 when
 * the file is not such an input.
 */

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { register } from 'node:module';
import { runShotChecks } from '../../public/assets/js/moto3d/shot-checks.js';
import { stateAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';
import { terrainProblems } from '../../public/assets/js/moto3d/studio-terrain-check.js';

/** @var {string} v2: a contact an action needs carries contact_required, and the tip that cuts a mark to a depth is held to the bottom of the cut; v3: the camera check of a plan of COUNTED_VERSIONS never lowers min_frames to the frames it has (camera-check.js v3) */
export const RUNTIME_CHECK_FORMAT = 'moto-3d-runtime-check-v3';

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * The checks of the capture page on every exported frame of the shot, without a renderer.
 * @param {{model:object, plan:object, execution:object|null, props?:object|null}} input the runtime input of a shot
 * @return {{format:string, ok:boolean, frames:number, layers:Object<string, {ok:boolean, skipped:boolean}>, problems:Array<object>}} problems of every layer, each with its `layer`
 */
export function runtimeCheck(input, options = {}) {
    const { model, plan } = input;
    const execution = isObject(input.execution) ? input.execution : null;
    const stage = { manifest: model, plan, stateAt: (t) => stateAt(t, model, plan, execution, { props: input.props || null, ...options }) };
    const result = runShotChecks(stage, input, { frames: null });
    const terrain = terrainProblems(model, plan, input.studio?.backdrop, { ...options, execution, props: input.props || null });
    if (terrain.length) {
        result.performance.problems.push(...terrain);
        result.performance.ok = false;
    }
    const problems = [];
    const layers = {};
    for (const name of ['data', 'executable', 'performance']) {
        layers[name] = { ok: result[name].ok === true, skipped: result[name].skipped === true };
        for (const problem of result[name].problems || []) problems.push({ layer: name, ...problem });
    }
    return {
        format: RUNTIME_CHECK_FORMAT,
        ok: Object.values(layers).every((layer) => layer.ok && !layer.skipped),
        frames: result.frames.length,
        layers,
        problems,
    };
}

let registered = false;
/**
 * The CLI and layout solver evaluate the same pinned clips as browser preview/capture. No GPU or network needed.
 * @param {object} input the runtime input of a shot
 * @param {function(object, object=): object} run what reads the shot with its pinned people and clips: the runtime check, or the camera bindings of camera-bindings.mjs
 * @return {Promise<object>} what `run` returns, or a failed runtime check when the pinned assets cannot be used
 */
export async function runtimeCheckWithAssets(input, run = runtimeCheck) {
    if (!input.assets) return run(input);
    if (!registered) {
        const three = new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href;
        register(`data:text/javascript,${encodeURIComponent(`export function resolve(s,c,n){return s==='three'?{url:${JSON.stringify(three)},shortCircuit:true}:n(s,c);}`)}`, import.meta.url);
        registered = true;
    }
    const { loadPinnedAssets } = await import('../../public/assets/js/moto3d/asset-loader.js');
    const { characterAnimations } = await import('../../public/assets/js/moto3d/character-animation.js');
    const { pinnedPeoplePlan } = await import('../../public/assets/js/moto3d/character-skin.js');
    const root = new URL('../../public/assets/moto3d/assets/', import.meta.url);
    const loaded = await loadPinnedAssets(input.assets, { decodeImages: false, read: async (path) => {
        try { return new Uint8Array(readFileSync(new URL(path, root))); } catch { return null; }
    } });
    let animations;
    try {
        if (!loaded.ok) throw Object.assign(new Error('Tài nguyên animation không dùng được'), { problems: loaded.problems });
        animations = characterAnimations(loaded);
        return run({ ...input, plan: pinnedPeoplePlan(input.plan, loaded.pins) }, { characterAnimations: animations });
    } catch (error) {
        return { format: RUNTIME_CHECK_FORMAT, ok: false, frames: 0,
            layers: { data: { ok: false, skipped: false } },
            problems: error.problems || [{ code: 'asset.animation_unsupported', severity: 'error', message: error.message }] };
    } finally {
        for (const animation of animations?.values() || []) animation.dispose();
        loaded.dispose();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    let input = null;
    try {
        input = JSON.parse(readFileSync(process.argv[2], 'utf8'));
    } catch (error) {
        input = null;
    }
    if (!isObject(input) || !isObject(input.model) || !isObject(input.plan)) {
        process.stdout.write(JSON.stringify({ format: RUNTIME_CHECK_FORMAT, ok: false, frames: 0, layers: {}, problems: [], error: 'not a runtime input' }) + '\n');
        process.exit(2);
    }
    process.stdout.write(JSON.stringify(await runtimeCheckWithAssets(input)) + '\n');
}
