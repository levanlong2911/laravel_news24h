/** Compare the local GLB's fingertips for every existing grip. No application/provider HTTP. */
import { readFileSync, writeFileSync } from 'node:fs';
import { register } from 'node:module';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { characterDimensions, poseTargets, rootMatrix, solveCharacter } from '../../public/assets/js/moto3d/character-rig.js';
import { GRIPS, palmFrame } from '../../public/assets/js/moto3d/hand-rig.js';
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, applySkinState, skinJoints, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('This probe only reads local files.'); };
const catalog = JSON.parse(readFileSync(new URL('../../resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json', import.meta.url)));
const rows = [];
for (const record of catalog.assets.filter((row) => ['character.neutral_male', 'character.neutral_female'].includes(row.id))) {
    const gltf = await readGlb(readFileSync(new URL(`../../public/assets/moto3d/assets/${record.path}`, import.meta.url)), { decodeImages: false });
    const skin = createCharacterSkin(skinTemplate(gltf.scene, record), { id: 'CH01' });
    const dims = characterDimensions(1.75), root = rootMatrix([0, 0, 0], 0);
    const targets = poseTargets('stand', dims, root);
    const pose = { ...solveCharacter({ dims, root, targets }, { pockets: { hand_l: true, hand_r: true } }), position: [0, 0, 0], heading_deg: 0, height_m: 1.75 };
    try {
        for (const grip of GRIPS) {
            applySkinState(skin, pose, { execution: { hands: { 'CH01.hand_l': { grip, weight: 1 }, 'CH01.hand_r': { grip, weight: 1 } } } });
            const tips = skinJoints(skin).tips;
            for (const side of ['l', 'r']) {
                const frame = new THREE.Matrix4().fromArray(pose.bones[`hand_${side}`]);
                const palm = new THREE.Vector3().setFromMatrixPosition(palmFrame(frame, side, dims));
                const local = frame.clone().invert();
                const fingers = Object.fromEntries(Object.entries(tips).filter(([key]) => key.startsWith(`hand_${side}_`)).map(([key, value]) => {
                    const point = new THREE.Vector3(...value);
                    return [key.replace(`hand_${side}_`, ''), { point: point.clone().applyMatrix4(local).toArray(), distance_to_palm_m: point.distanceTo(palm) }];
                }));
                rows.push({ asset: record.id, grip, side, fingers });
            }
        }
    } finally { disposeSkin(skin); }
}
const out = process.argv[2];
if (out) writeFileSync(out, JSON.stringify({ convention: 'Real GLB fingertips relative to the solved hand bone; palm at grip target. Distances alone do not prove a grasp.', rows }, null, 2));
console.log(JSON.stringify(rows.filter((row) => row.side === 'r').map(({ asset, grip, fingers }) => ({ asset, grip, mm_from_palm: Object.fromEntries(Object.entries(fingers).map(([name, point]) => [name, +(point.distance_to_palm_m * 1000).toFixed(1)])) }))));
