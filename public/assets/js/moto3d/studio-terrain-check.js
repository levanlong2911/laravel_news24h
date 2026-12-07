import { compilePlan, stateAt, targetSamplePoints } from './timeline-evaluator.js';
import { boxSamplePoints } from './camera-rig.js';
import { terrainHeightAt, terrainBlocksRay } from './studio-terrain.js';

/** Terrain is real geometry: check the executed subjects and camera, including behavior-driven motion. */
export function terrainProblems(model, plan, spec, options = {}) {
    if (!spec?.terrain || !plan) return [];
    const compiled = compilePlan(model, plan);
    const found = new Map();
    const problem = (code, actor, t, message) => {
        const key = `${code}:${actor || ''}`;
        if (!found.has(key)) found.set(key, { code, severity: 'error', actor, t_ms: Math.round(t), message });
    };
    for (let frame = 0; frame <= Math.ceil(plan.output.duration_ms * 12 / 1000); frame++) {
        const t = Math.min(plan.output.duration_ms, frame * 1000 / 12);
        const state = stateAt(t, model, plan, options.execution || null, options);
        const eye = state.camera.position;
        if (eye[1] < terrainHeightAt(spec, eye[0], eye[2]) + 0.05) problem('camera.terrain_inside', null, t, `Camera chạm địa hình ở ${(t / 1000).toFixed(1)} s — nâng máy hoặc đưa máy về vùng đường.`);
        if (plan.vehicle.presentation !== 'absent') {
            const p = state.vehicle.position;
            if (p[1] < terrainHeightAt(spec, p[0], p[2]) - 0.02) problem('scene.terrain_vehicle', 'vehicle', t, `Xe nằm trong địa hình ở ${(t / 1000).toFixed(1)} s — đặt xe trên phần đường đã dựng.`);
        }
        for (const [id, pose] of Object.entries(state.characters)) if (pose.visible !== false) {
            const feet = [pose.effectors.foot_l, pose.effectors.foot_r];
            if (feet.some((p) => p[1] < terrainHeightAt(spec, p[0], p[2]) - 0.02)) problem('scene.terrain_actor', id, t, `${id} đi vào địa hình ở ${(t / 1000).toFixed(1)} s — sửa vị trí hoặc đường đi.`);
        }
        for (const row of plan.composition.required || []) {
            if (t < row.from_ms || t > row.to_ms) continue;
            const points = targetSamplePoints(compiled, state, row.target);
            if (!points.length) continue;
            const min = [0, 1, 2].map((axis) => Math.min(...points.map((p) => p[axis])));
            const max = [0, 1, 2].map((axis) => Math.max(...points.map((p) => p[axis])));
            const samples = boxSamplePoints(min, max, 2);
            const hidden = samples.filter((p) => terrainBlocksRay(spec, eye, p)).length / samples.length;
            if (hidden > 0.25) problem('camera.terrain_obstructed', row.target, t, `Địa hình che ${Math.round(hidden * 100)}% ${row.target} ở ${(t / 1000).toFixed(1)} s — sửa góc máy hoặc vị trí chủ thể.`);
        }
    }
    return [...found.values()];
}
