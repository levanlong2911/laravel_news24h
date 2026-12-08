/** Fit a candidate thumb opposition for a small key pinch on the actual local GLBs. No HTTP or DB. */
import { readFileSync, writeFileSync } from 'node:fs';
import { register } from 'node:module';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { characterDimensions, poseTargets, rootMatrix, solveCharacter } from '../../public/assets/js/moto3d/character-rig.js';
import { GRIP_POSES } from '../../public/assets/js/moto3d/hand-rig.js';
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, skinPose, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('This fit only reads local files.'); };
const catalog = JSON.parse(readFileSync(new URL('../../resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json', import.meta.url)));
const cases = [], skins = [];
const rotationBasis = process.argv.includes('--joint-frame') ? 'joint' : null;
const tipSeparation = Number(process.argv.find((arg) => arg.startsWith('--gap-mm='))?.split('=')[1] || 18) / 1000;
const pocketBias = Number(process.argv.find((arg) => arg.startsWith('--bias-mm='))?.split('=')[1] || 0) / 1000;
const dims = characterDimensions(1.75), root = rootMatrix([0, 0, 0], 0);
const pose = { ...solveCharacter({ dims, root, targets: poseTargets('stand', dims, root) }, { pockets: { hand_l: true, hand_r: true } }), position: [0, 0, 0], heading_deg: 0, height_m: 1.75 };
for (const record of catalog.assets.filter((row) => ['character.neutral_male', 'character.neutral_female'].includes(row.id))) {
    const gltf = await readGlb(readFileSync(new URL(`../../public/assets/moto3d/assets/${record.path}`, import.meta.url)), { decodeImages: false });
    const skin = createCharacterSkin(skinTemplate(gltf.scene, record), { id: 'CH01' });
    skins.push(skin);
    const base = skinPose(skin, pose, { hand_l: { grip: 'key' }, hand_r: { grip: 'key' } });
    for (const side of ['l', 'r']) {
        const hand = `hand_${side}`;
        const thumbBone = record.rig.bone_map[`${hand}_thumb_2`], indexBone = record.rig.bone_map[`${hand}_index_2`];
        const tipLocal = (bone) => skin.template.tips.get(bone).clone().applyMatrix4(skin.template.restWorld.get(bone).clone().invert());
        const index = tipLocal(indexBone).applyMatrix4(base.worlds.get(indexBone));
        const normal = new THREE.Vector3(side === 'r' ? 1 : -1, 0, 0).transformDirection(new THREE.Matrix4().fromArray(pose.bones[hand]));
        cases.push({ skin, hand, thumbBone, thumbLocal: tipLocal(thumbBone), index, handInverse: new THREE.Matrix4().fromArray(pose.bones[hand]).invert(), target: index.clone().addScaledVector(normal, tipSeparation) });
    }
}
const bounds = [[0, 90], [-45, 90], [-90, 90], [0, 75], [0, 80]];
const score = (angles, report = false) => {
    let sum = 0;
    const rows = [];
    for (const row of cases) {
        const profile = { key: { ...GRIP_POSES.key, thumb: angles } };
        const result = skinPose(row.skin, pose, { [row.hand]: { grip: 'key', profile, rotation_basis: rotationBasis } });
        const actual = row.thumbLocal.clone().applyMatrix4(result.worlds.get(row.thumbBone));
        const error = actual.distanceTo(row.target);
        sum += error ** 2;
        if (report) rows.push({ asset: row.skin.template.record.id, hand: row.hand, target: row.target.toArray(), actual: actual.toArray(), error_m: error,
            pocket_per_height: actual.clone().add(row.index).multiplyScalar(0.5).applyMatrix4(row.handInverse).divideScalar(dims.height).toArray() });
    }
    return report ? rows : sum / cases.length;
};
let best = null;
try {
    for (const seed of [GRIP_POSES.key.thumb, GRIP_POSES.power.thumb, [60, 70, 30, 50, 60], [90, 60, 0, 30, 30]]) {
        const angles = [...seed];
        let value = score(angles);
        for (const step of [30, 15, 7.5, 3, 1, 0.3, 0.1]) {
            for (let round = 0; round < 30; round++) {
                let changed = false;
                for (let joint = 0; joint < angles.length; joint++) {
                    const original = angles[joint];
                    let chosen = original;
                    for (const direction of [-1, 1]) {
                        angles[joint] = Math.max(bounds[joint][0], Math.min(bounds[joint][1], original + direction * step));
                        const candidate = score(angles);
                        if (candidate < value - 1e-14) { value = candidate; chosen = angles[joint]; changed = true; }
                    }
                    angles[joint] = chosen;
                }
                if (!changed) break;
            }
        }
        if (!best || value < best.mean_squared_error) best = { thumb: angles.map((angle) => +angle.toFixed(3)), mean_squared_error: value };
    }
    const fitted = score(best.thumb, true);
    const right = fitted.filter((row) => row.hand === 'hand_r');
    const result = { note: 'Candidate only; inspect rendered mesh before release.', tip_separation_m: tipSeparation, rotation_basis: rotationBasis, bounds, ...best,
        pocket_bias_right_per_height: [pocketBias / dims.height, 0, 0],
        pocket_right_per_height: [0, 1, 2].map((axis) => right.reduce((sum, row) => sum + row.pocket_per_height[axis], 0) / right.length + (axis === 0 ? pocketBias / dims.height : 0)), cases: fitted };
    if (process.argv[2]) writeFileSync(process.argv[2], JSON.stringify(result, null, 2));
    console.log(JSON.stringify(result));
} finally { skins.forEach(disposeSkin); }
