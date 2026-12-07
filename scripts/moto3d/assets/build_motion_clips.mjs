/** Bake local, code-authored effector clips into copies of the existing GLBs; no download, account or AI. */
import { readFileSync, writeFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import * as THREE from '../../../public/assets/vendor/three/three.module.js';
import { characterDimensions, poseTargets, rootMatrix, blendPoseTargets } from '../../../public/assets/js/moto3d/character-rig.js';

const base = new URL('../../../', import.meta.url);
const catalogPath = new URL('resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json', base);
const catalog = JSON.parse(readFileSync(catalogPath, 'utf8'));
const hash = (bytes) => `sha256:${createHash('sha256').update(bytes).digest('hex')}`;
const dims = characterDimensions(1.75);
const placement = rootMatrix([0, 0, 0], 0);
const stand = poseTargets('stand', dims, placement);
const seated = {
    pelvis: [0, 0.45 + 0.035 * dims.height, 0], pitch_deg: 4,
    hand_l: [0.16 * dims.height, 0.45 + 0.22 * dims.height, 0.18 * dims.height],
    hand_r: [-0.16 * dims.height, 0.45 + 0.22 * dims.height, 0.18 * dims.height],
    foot_l: [0.09 * dims.height, dims.ankle_height, 0.22 * dims.height],
    foot_r: [-0.09 * dims.height, dims.ankle_height, 0.22 * dims.height],
};
const definitions = [
    ['idle', 2000, true, (u) => ({ ...stand, pitch_deg: 2 + 0.3 * Math.sin(u * Math.PI * 2) })],
    ['walk', 1000, true, (u) => poseTargets('walk', dims, placement, { walk_distance_m: u * dims.stride })],
    ['sit_down', 1000, false, (u) => blendPoseTargets(stand, seated, u * u * (3 - 2 * u))],
    ['stand_up', 1000, false, (u) => blendPoseTargets(seated, stand, u * u * (3 - 2 * u))],
    ['seated_work', 2000, true, (u) => ({ ...seated, pitch_deg: 4 + 0.3 * Math.sin(u * Math.PI * 2) })],
];
// --ids=a,b bakes only those character records (default: the two 1.1.0 people); --version= is the asset version written.
const ids = (process.argv.find((arg) => arg.startsWith('--ids='))?.slice(6) || 'character.neutral_male,character.neutral_female').split(',');
const assetVersion = process.argv.find((arg) => arg.startsWith('--version='))?.slice(10) || '1.1.0';
for (const record of catalog.assets.filter((item) => item.kind === 'character' && ids.includes(item.id))) {
    const originalPath = `characters/${record.id.split('.').at(-1)}.glb`;
    const original = readFileSync(new URL(`public/assets/moto3d/assets/${originalPath}`, base));
    const jsonSize = original.readUInt32LE(12);
    const json = JSON.parse(original.subarray(20, 20 + jsonSize).toString('utf8'));
    const binary = original.subarray(28 + jsonSize, 28 + jsonSize + original.readUInt32LE(20 + jsonSize));
    const chunks = [binary];
    let length = binary.length;
    const add = (values, count) => {
        const floats = Float32Array.from(values);
        const data = Buffer.from(floats.buffer);
        const view = json.bufferViews.length;
        json.bufferViews.push({ buffer: 0, byteOffset: length, byteLength: data.length });
        chunks.push(data); length += data.length;
        const accessor = json.accessors.length;
        const components = Array.from({ length: count }, (_, i) => values.filter((_, n) => n % count === i));
        json.accessors.push({ bufferView: view, componentType: 5126, count: values.length / count, type: count === 1 ? 'SCALAR' : count === 3 ? 'VEC3' : 'VEC4', min: components.map((v) => Math.min(...v)), max: components.map((v) => Math.max(...v)) });
        return accessor;
    };
    const targets = {};
    for (const name of ['pelvis', 'hand_l', 'hand_r', 'foot_l', 'foot_r', 'pitch']) {
        targets[name] = json.nodes.length;
        json.nodes.push({ name: `motion_${name}` });
        json.scenes[json.scene || 0].nodes.push(targets[name]);
    }
    json.scenes[json.scene || 0].extras = { ...json.scenes[json.scene || 0].extras, motion_reference: {
        format: 'moto-effector-clips-v1', height_m: dims.height, stride_m: dims.stride,
        seat_height_m: 0.45, pitch: 'motion_pitch', targets: Object.fromEntries(Object.keys(targets).filter((key) => key !== 'pitch').map((key) => [key, `motion_${key}`])),
        provenance: 'Code-authored base motion, not motion capture; timeline and IK retain all contacts.',
    } };
    json.animations = definitions.map(([name, duration, loop, evaluate]) => {
        const samples = Array.from({ length: 49 }, (_, i) => evaluate(i / 48));
        const times = add(samples.map((_, i) => (i / 48) * duration / 1000), 1);
        const animation = { name, samplers: [], channels: [] };
        for (const key of Object.keys(targets)) {
            const values = samples.flatMap((sample) => key === 'pitch'
                ? new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), THREE.MathUtils.degToRad(sample.pitch_deg)).toArray()
                : sample[key]);
            animation.channels.push({ sampler: animation.samplers.length, target: { node: targets[key], path: key === 'pitch' ? 'rotation' : 'translation' } });
            animation.samplers.push({ input: times, output: add(values, key === 'pitch' ? 4 : 3), interpolation: 'LINEAR' });
        }
        return animation;
    });
    json.buffers[0].byteLength = length;
    const jsonText = Buffer.from(JSON.stringify(json));
    const encodedJson = Buffer.concat([jsonText, Buffer.alloc((4 - jsonText.length % 4) % 4, 0x20)]);
    const bin = Buffer.concat(chunks);
    const header = Buffer.alloc(20);
    header.writeUInt32LE(0x46546c67, 0); header.writeUInt32LE(2, 4);
    header.writeUInt32LE(28 + encodedJson.length + bin.length, 8);
    header.writeUInt32LE(encodedJson.length, 12); header.writeUInt32LE(0x4e4f534a, 16);
    const binHeader = Buffer.alloc(8); binHeader.writeUInt32LE(bin.length, 0); binHeader.writeUInt32LE(0x004e4942, 4);
    const output = Buffer.concat([header, encodedJson, binHeader, bin]);
    record.path = originalPath.replace('.glb', '.motion.glb');
    record.version = assetVersion;
    record.source.build.script = 'scripts/moto3d/assets/build_motion_clips.mjs';
    record.bytes = output.length; record.sha256 = hash(output);
    record.clips = definitions.map(([name, duration_ms, loop]) => ({ name, duration_ms, loop, root_motion: 'removed' }));
    record.assumption = 'Local code-authored base clips; contacts and root travel remain controlled by the approved timeline and IK. These are not captured human performances.';
    writeFileSync(new URL(`public/assets/moto3d/assets/${record.path}`, base), output);
    const rigFile = JSON.parse(readFileSync(new URL(`public/assets/moto3d/assets/${originalPath.replace('.glb', '.rig.json')}`, base), 'utf8'));
    rigFile.sha256 = record.sha256.slice(7);
    rigFile.motion = 'gltf-animation-mixer+ik';
    rigFile.clips = record.clips;
    writeFileSync(new URL(`public/assets/moto3d/assets/${record.path.replace('.glb', '.rig.json')}`, base), `${JSON.stringify(rigFile, null, 2)}\n`);
    process.stdout.write(`${record.id}: ${record.path}, ${record.clips.length} clips\n`);
}
writeFileSync(catalogPath, `${JSON.stringify(catalog, null, 2)}\n`);
