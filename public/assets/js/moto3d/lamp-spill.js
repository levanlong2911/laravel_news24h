import * as THREE from '../../vendor/three/three.module.js';

export const SPILL_KINDS = ['headlight', 'taillight', 'turn_signal'];

/** Actual light sources are independent of whether the lamp mesh itself is in the crop. */
export function buildLampSpill(manifest) {
    const root = new THREE.Group();
    root.name = 'vehicle_lamp_spill';
    const entries = [];
    for (const part of manifest.parts || []) {
        if (!SPILL_KINDS.includes(part.kind)) continue;
        const color = part.kind === 'headlight' ? '#dcecff' : part.kind === 'taillight' ? '#ff2922' : '#ffae26';
        const light = new THREE.PointLight(color, 0, part.kind === 'headlight' ? 4 : 2.5, 2);
        root.add(light);
        entries.push({ id:part.part_id, light, intensity:part.kind === 'headlight' ? 3 : 1.1 });
    }
    return { root, entries, update(state) {
        for (const entry of entries) {
            const part = state.parts[entry.id];
            entry.light.intensity = part?.lit === true ? entry.intensity : 0;
            if (part?.world) entry.light.position.setFromMatrixPosition(new THREE.Matrix4().fromArray(part.world));
        }
    }, dispose() { for (const entry of entries) entry.light.dispose(); } };
}
