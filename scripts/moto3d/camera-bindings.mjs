/**
 * The bindings of the camera of a shot, read from the runtime without a browser (App\Video\Moto3D\Moto3DCameraBindings):
 * where every reference the typed camera of the shot binds is on each frame of the shot, as the pure stateAt runtime of
 * timeline-evaluator.js places it (cameraBindingsAt). The input is the runtime input of a shot (CONTRACT §2: model,
 * plan, execution, props) with `camera_refs` ([{ref, node, runtime}], runtime being what the film set registry says the
 * runtime built for a semantic reference, Moto3DFilmSet::runtimeTarget()), `fps` and `frame_count`. Frames 0..frame_count are read:
 * the frame after the last one is the pose the last segment ends on.
 * Usage: node scripts/moto3d/camera-bindings.mjs <input.json>
 * Prints one JSON line {format, fps, frame_count, bindings}; a binding is {state:"ready", radius_m, track:[{frame,
 * position, heading_deg, forward, box?}]} — box, the world box a reference with a volume fills on that frame — or
 * {state:"missing"} for a reference the runtime has no geometry for. People are
 * read with the pinned clips of the shot when the input carries `assets`, as the runtime check reads them; when those
 * assets cannot be used the line is the failed runtime check of runtime-check.mjs. Exit code 0 when the input was
 * read, 2 when the file is not such an input.
 */

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { cameraBindingsAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';

/** @var {string} */
export const CAMERA_BINDINGS_FORMAT = 'moto-3d-camera-bindings-v1';

/**
 * @param {{model:object, plan:object, execution:object|null, props?:object|null, camera_refs:{ref:string, node:string|null, runtime?:object|null}[], fps:number, frame_count:number}} input
 * @param {{characterAnimations?:object|null}} options
 * @return {{format:string, fps:number, frame_count:number, bindings:Object<string, object>}}
 */
export function cameraBindings(input, options = {}) {
    const execution = input.execution !== null && typeof input.execution === 'object' && !Array.isArray(input.execution) ? input.execution : null;
    const bindings = {};
    for (const { ref } of input.camera_refs) bindings[ref] = { state: 'ready', radius_m: null, track: [] };
    for (let frame = 0; frame <= input.frame_count; frame++) {
        const at = cameraBindingsAt((frame * 1000) / input.fps, input.model, input.plan, execution, { props: input.props || null, ...options }, input.camera_refs);
        for (const { ref } of input.camera_refs) {
            if (at[ref] === null || bindings[ref].state !== 'ready') {
                bindings[ref] = { state: 'missing' };
                continue;
            }
            bindings[ref].radius_m = at[ref].radius_m;
            bindings[ref].track.push({ frame, position: at[ref].position, heading_deg: at[ref].heading_deg, forward: at[ref].forward, ...(at[ref].box ? { box: at[ref].box } : {}) });
        }
    }
    return { format: CAMERA_BINDINGS_FORMAT, fps: input.fps, frame_count: input.frame_count, bindings };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    let input = null;
    try {
        input = JSON.parse(readFileSync(process.argv[2], 'utf8'));
    } catch {
        input = null;
    }
    if (!input || !input.model || !input.plan || !Array.isArray(input.camera_refs) || ![24, 30].includes(input.fps) || !Number.isInteger(input.frame_count)) {
        process.stderr.write('camera-bindings: not a runtime input with camera_refs, fps and frame_count\n');
        process.exit(2);
    }
    const { runtimeCheckWithAssets } = await import('./runtime-check.mjs');
    process.stdout.write(`${JSON.stringify(await runtimeCheckWithAssets(input, cameraBindings))}\n`);
}
