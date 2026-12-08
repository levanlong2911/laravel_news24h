/** Inspect the actual deformed hand triangles, not only bone tips. Offline diagnostic, not a collision certificate. */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { pathToFileURL } from 'node:url';
import { register } from 'node:module';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { stateAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';
import { propPointPositions } from '../../public/assets/js/moto3d/props-builder.js';
import { GRIP_POSES } from '../../public/assets/js/moto3d/hand-rig.js';
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, applySkinState, skinPose, applySkinPose, skinJoints, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('This diagnostic only reads local files.'); };
const root = process.argv[2] ? pathToFileURL(resolve(process.argv[2]) + sep) : new URL('../../storage/app/exports/studio-tool-hand-proof/', import.meta.url);
const input = JSON.parse(readFileSync(new URL('input.json', root)));
const candidatePath = process.argv.slice(3).find((arg) => !arg.startsWith('--'));
const candidate = candidatePath ? JSON.parse(readFileSync(candidatePath)) : null;
const requireContact = process.argv.includes('--require-contact');
if (requireContact && candidate) throw new Error('A rebased candidate comparison cannot pass the production contact gate.');
const rows = [];
for (const shot of input.shots) {
    const binding = shot.execution.bindings.find((row) => row.behavior_id === 'fasten');
    const hand = binding.parameters.hand || 'hand_r';
    const assetBinding = shot.assets.bindings.find((row) => row.applies_to.includes(`character:${binding.actor}`));
    const record = shot.assets.assets.find((row) => row.id === assetBinding.asset);
    const gltf = await readGlb(readFileSync(new URL(`../../public/assets/moto3d/assets/${record.path}`, import.meta.url)), { decodeImages: false });
    const skin = createCharacterSkin(skinTemplate(gltf.scene, record), { id: binding.actor });
    const mesh = skin.meshes.get(hand), geometry = mesh.geometry;
    const resource = shot.execution.resources.find((row) => row.id === binding.objects.tool);
    const definition = input.props.props[resource.prop_id];
    const grip = new THREE.Vector3(...propPointPositions(definition, { scale: resource.scale }).grip.position);
    const handle = definition.parts.find((part) => part.name === 'long_arm');
    if (!handle || handle.shape !== 'cylinder') throw new Error('This diagnostic expects the catalog hex-key lever.');
    const axisLocal = new THREE.Vector3(...({ x: [1, 0, 0], y: [0, 1, 0], z: [0, 0, 1] }[handle.axis])).applyEuler(new THREE.Euler(...handle.rotation_deg.map((v) => v * Math.PI / 180)));
    const radius = handle.radius * resource.scale;
    const names = mesh.skeleton.bones.map((bone) => bone.userData.source_bone || bone.name);
    const fingerBones = Object.fromEntries(['thumb', 'index', 'middle', 'ring', 'little'].map((digit) => [digit,
        new Set([0, 1, 2].map((joint) => record.rig.bone_map[`${hand}_${digit}_${joint}`]))]));
    const weights = Array.from({ length: geometry.attributes.position.count }, (_, vertex) => {
        const index = new THREE.Vector4().fromBufferAttribute(geometry.attributes.skinIndex, vertex);
        const weight = new THREE.Vector4().fromBufferAttribute(geometry.attributes.skinWeight, vertex);
        return Object.fromEntries(Object.entries(fingerBones).map(([digit, bones]) => [digit,
            [0, 1, 2, 3].reduce((sum, i) => sum + (bones.has(names[index.getComponent(i)]) ? weight.getComponent(i) : 0), 0)]));
    });
    const faces = [];
    const count = geometry.index ? geometry.index.count : geometry.attributes.position.count;
    for (let offset = 0; offset < count; offset += 3) {
        const vertices = [0, 1, 2].map((i) => geometry.index ? geometry.index.getX(offset + i) : offset + i);
        const [digit, influence] = Object.keys(fingerBones).map((name) => [name, vertices.reduce((sum, vertex) => sum + weights[vertex][name] / 3, 0)]).sort((a, b) => b[1] - a[1])[0];
        if (influence < 0.35) continue;
        const rest = vertices.map((vertex) => new THREE.Vector3().fromBufferAttribute(geometry.attributes.position, vertex).applyMatrix4(mesh.bindMatrix));
        faces.push({ vertices, digit, restArea: new THREE.Triangle(...rest).getArea(), restEdges: [rest[0].distanceTo(rest[1]), rest[1].distanceTo(rest[2]), rest[2].distanceTo(rest[0])] });
    }
    const operate = binding.segments.find((row) => row.stage === 'operate');
    try {
        const times = new Set([operate.start_ms, (operate.start_ms + operate.end_ms) / 2, operate.end_ms]);
        if (requireContact || process.argv.includes('--all-frames')) {
            const first = Math.ceil(operate.start_ms * shot.plan.output.fps / 1000);
            const last = Math.floor(operate.end_ms * shot.plan.output.fps / 1000);
            for (let frame = first; frame <= last; frame++) times.add(frame * 1000 / shot.plan.output.fps);
        }
        for (const time of [...times].sort((a, b) => a - b)) {
            const state = stateAt(time, shot.model, shot.plan, shot.execution, { props: input.props });
            skin.root.position.set(0, 0, 0);
            const applied = applySkinState(skin, state.characters[binding.actor], state);
            const matrix = new THREE.Matrix4().fromArray(state.tools[resource.id.slice(5)].world);
            const centre = grip.clone().applyMatrix4(matrix), axis = axisLocal.clone().transformDirection(matrix);
            if (candidate) {
                // Candidate comparison only: centre the whole skin on the grip after applying its finger pose.
                // This is not production arm placement and is labelled separately in the output.
                const grips = Object.fromEntries(['hand_l', 'hand_r'].map((side) => [side, state.execution.hands[`${binding.actor}.${side}`] || { grip: 'relaxed' }]));
                grips[hand] = { ...grips[hand], profile: { key: { ...GRIP_POSES.key, thumb: candidate.thumb } }, rotation_basis: candidate.rotation_basis };
                const posed = skinPose(skin, state.characters[binding.actor], grips);
                applySkinPose(skin, posed);
                skin.ik.solve(state.characters[binding.actor]);
                const tips = skinJoints(skin).tips;
                const midpoint = new THREE.Vector3(...tips[`${hand}_thumb`]).add(new THREE.Vector3(...tips[`${hand}_index`])).multiplyScalar(0.5);
                const bias = new THREE.Vector3(...(candidate.pocket_bias_right_per_height || [0, 0, 0]));
                if (hand === 'hand_l') bias.x *= -1;
                bias.multiplyScalar(state.characters[binding.actor].height_m).applyQuaternion(new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().fromArray(state.characters[binding.actor].bones[hand])));
                skin.root.position.copy(centre).sub(midpoint.add(bias));
                // SkinnedMesh overrides updateMatrixWorld to refresh its attached bind inverse.
                skin.root.updateMatrixWorld(true);
            }
            const points = Array.from({ length: geometry.attributes.position.count }, (_, vertex) => mesh.getVertexPosition(vertex, new THREE.Vector3()).applyMatrix4(mesh.matrixWorld));
            const fingers = Object.fromEntries(Object.keys(fingerBones).map((digit) => [digit, { faces: 0, min_area_ratio: Infinity, min_edge_ratio: Infinity, max_edge_ratio: 0,
                min_distance_at_grip_m: Infinity, min_distance_to_axis_near_grip_m: Infinity }]));
            for (const face of faces) {
                const points3 = face.vertices.map((vertex) => points[vertex]);
                const triangle = new THREE.Triangle(...points3), row = fingers[face.digit];
                const edges = [points3[0].distanceTo(points3[1]), points3[1].distanceTo(points3[2]), points3[2].distanceTo(points3[0])];
                const areaRatio = triangle.getArea() / (face.restArea * applied.scale ** 2);
                row.faces++;
                row.min_area_ratio = Math.min(row.min_area_ratio, areaRatio);
                edges.forEach((edge, i) => {
                    const ratio = edge / (face.restEdges[i] * applied.scale);
                    row.min_edge_ratio = Math.min(row.min_edge_ratio, ratio); row.max_edge_ratio = Math.max(row.max_edge_ratio, ratio);
                });
                row.min_distance_at_grip_m = Math.min(row.min_distance_at_grip_m, triangle.closestPointToPoint(centre, new THREE.Vector3()).distanceTo(centre));
                for (let millimetre = -15; millimetre <= 15; millimetre++) {
                    const point = centre.clone().addScaledVector(axis, millimetre / 1000);
                    row.min_distance_to_axis_near_grip_m = Math.min(row.min_distance_to_axis_near_grip_m, triangle.closestPointToPoint(point, new THREE.Vector3()).distanceTo(point));
                }
            }
            rows.push({ shot: shot.shot_id, asset: record.id, hand, t_ms: time, handle_radius_m: radius, fingers });
        }
    } finally { disposeSkin(skin); }
}
const report = { note: 'Unsigned distances to weighted finger faces and triangle strain. Axis sampled every 1 mm for ±15 mm around grip. This does not classify inside/outside or certify collision-free contact.',
    candidate_comparison_only: candidate ? { thumb: candidate.thumb, rotation_basis: candidate.rotation_basis, rebased_to_pinch_midpoint: true } : null, rows };
const errors = [];
let maxSurfaceError = 0;
for (const row of rows) for (const digit of ['thumb', 'index']) {
    const error = Math.abs(row.fingers[digit].min_distance_at_grip_m - row.handle_radius_m);
    maxSurfaceError = Math.max(maxSurfaceError, error);
    if (error > 0.001) errors.push({ shot: row.shot, t_ms: row.t_ms, finger: digit, error_m: error });
}
report.anchor_surface_proximity = { ok: errors.length === 0, scope: 'Unsigned finger-surface distance to the grip anchor versus handle radius, within 1 mm. Not a whole-handle collision check.',
    required: requireContact, samples: rows.length * 2, max_error_m: maxSurfaceError, errors: errors.slice(0, 20), failed_samples: errors.length };
writeFileSync(new URL(candidate ? 'surface-candidate.json' : 'surface-check.json', root), JSON.stringify(report, null, 2));
console.log(JSON.stringify({ candidate: Boolean(candidate), anchor_surface_proximity: report.anchor_surface_proximity,
    shots: [...new Set(rows.map((row) => row.shot))].map((shot) => {
        const subset = rows.filter((row) => row.shot === shot);
        return { shot, frames: subset.length, thumb_surface_mm: subset.map((row) => row.fingers.thumb.min_distance_at_grip_m * 1000).reduce((range, value) => [Math.min(range[0], value), Math.max(range[1], value)], [Infinity, 0]),
            index_surface_mm: subset.map((row) => row.fingers.index.min_distance_at_grip_m * 1000).reduce((range, value) => [Math.min(range[0], value), Math.max(range[1], value)], [Infinity, 0]) };
    }) }));
process.exitCode = requireContact && errors.length ? 1 : 0;
