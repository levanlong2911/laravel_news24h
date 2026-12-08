/** Measure the frozen tool fixture's actual evaluator transforms, not its generated key labels. No HTTP/DB. */
import { readFileSync, writeFileSync } from 'node:fs';
import { register } from 'node:module';
import { resolve, sep } from 'node:path';
import { pathToFileURL } from 'node:url';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { stateAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';
import { propPointPositions } from '../../public/assets/js/moto3d/props-builder.js';
import { characterDimensions } from '../../public/assets/js/moto3d/character-rig.js';
import { palmFrame } from '../../public/assets/js/moto3d/hand-rig.js';

// Match the browser's vendored import map without HTTP or an installed Three.js npm package.
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, applySkinState, skinJoints, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('This proof forbids HTTP; read pinned assets from local disk.'); };

const root = process.argv[2] ? pathToFileURL(resolve(process.argv[2]) + sep) : new URL('../../storage/app/exports/studio-tool-proof/', import.meta.url);
const input = JSON.parse(readFileSync(new URL('input.json', root)));
const rows = [];
for (const shot of input.shots) {
    const binding = shot.execution.bindings.find((row) => row.behavior_id === 'fasten');
    const assetBinding = shot.assets.bindings.find((row) => row.applies_to.includes(`character:${binding.actor}`));
    const record = shot.assets.assets.find((row) => row.id === assetBinding.asset);
    const gltf = await readGlb(readFileSync(new URL(`../../public/assets/moto3d/assets/${record.path}`, import.meta.url)), { decodeImages: false });
    const skin = createCharacterSkin(skinTemplate(gltf.scene, record), { id: binding.actor });
    const hand = binding.parameters.hand || 'hand_r';
    const pocket = shot.studio.hands === 'palm_pocket';
    const keyPocket = ['neutral_grip_pocket_v1', 'neutral_grip_pocket_v2', 'neutral_key_strokes_v1'].includes(shot.studio.hands);
    const stroked = binding.behavior_version >= 3 && shot.execution.schema_version === '1.5.0';
    const operate = binding.segments.find((row) => row.stage === 'operate');
    const contacts = shot.execution.constraints.filter((row) => row.kind === 'contact' && row.subject === binding.objects.tool && row.tolerance === 'tool_tip');
    const contact = contacts[0];
    const resource = shot.execution.resources.find((row) => row.id === binding.objects.tool);
    const definition = input.props.props[resource.prop_id];
    const points = propPointPositions(definition, { scale: resource.scale });
    const tip = new THREE.Vector3(...points.tip.position), grip = new THREE.Vector3(...points.grip.position);
    const localAxis = new THREE.Vector3(...points.tip.normal).multiplyScalar(-1).normalize();
    const axis = new THREE.Vector3(...binding.parameters.axis).normalize();
    const times = new Set([contact.start_ms, operate.start_ms, operate.end_ms]);
    for (const row of contacts) { times.add(row.start_ms); times.add(row.end_ms); }
    const frames = Math.floor(shot.plan.output.duration_ms * shot.plan.output.fps / 1000);
    for (let frame = 0; frame < frames; frame++) {
        const time = frame * 1000 / shot.plan.output.fps;
        if (time >= contact.start_ms && time <= operate.end_ms) times.add(time);
    }
    let maxTipGap = 0, maxGripGap = 0, maxAxisError = 0, totalTurn = 0, previous = null;
    let maxDrawnWristGap = 0, maxDrawnPalmGap = 0;
    let maxPinchCentreGap = 0, maxPinchTipGap = 0;
    let previousContact = null, previousAny = null, absoluteToolTurn = 0, maxWithdraw = 0, maxHandAxisError = 0, maxHandSweep = 0, maxWristBend = 0, initialHand = null;
    let firstBolt = null, lastBolt = null, boltBackwards = false, boltMovedWhileReset = false;
    const fingertipDistances = {};
    for (const time of [...times].sort((a, b) => a - b)) {
        const state = stateAt(time, shot.model, shot.plan, shot.execution, { props: input.props });
        const matrix = new THREE.Matrix4().fromArray(state.tools[resource.id.slice(5)].world);
        const fastener = new THREE.Matrix4().fromArray(state.tools[binding.objects.fastener.slice(5)].world);
        const target = new THREE.Vector3().setFromMatrixPosition(fastener);
        const pose = state.characters[binding.actor];
        const wrist = new THREE.Vector3(...pose.effectors[hand]);
        applySkinState(skin, pose, state);
        const drawn = skinJoints(skin);
        const bone = skin.bones.get(record.rig.bone_map[hand]);
        const palmRotation = bone.getWorldQuaternion(new THREE.Quaternion()).multiply(skin.template.rest.bones[hand].offset.clone().invert());
        const frame = new THREE.Matrix4().compose(bone.getWorldPosition(new THREE.Vector3()), palmRotation, new THREE.Vector3(1, 1, 1));
        const palm = new THREE.Vector3().setFromMatrixPosition(palmFrame(frame, hand, characterDimensions(pose.height_m)));
        const worldGrip = grip.clone().applyMatrix4(matrix);
        const thumb = new THREE.Vector3(...drawn.tips[`${hand}_thumb`]), index = new THREE.Vector3(...drawn.tips[`${hand}_index`]);
        maxPinchCentreGap = Math.max(maxPinchCentreGap, thumb.clone().add(index).multiplyScalar(0.5).distanceTo(worldGrip));
        maxPinchTipGap = Math.max(maxPinchTipGap, thumb.distanceTo(worldGrip), index.distanceTo(worldGrip));
        maxDrawnWristGap = Math.max(maxDrawnWristGap, new THREE.Vector3(...drawn.joints[hand]).distanceTo(new THREE.Vector3(...pose.joints[hand === 'hand_r' ? 'wrist_r' : 'wrist_l'])));
        maxDrawnPalmGap = Math.max(maxDrawnPalmGap, palm.distanceTo(worldGrip));
        for (const [name, tipPosition] of Object.entries(drawn.tips).filter(([name]) => name.startsWith(`${hand}_`))) {
            const gap = new THREE.Vector3(...tipPosition).distanceTo(worldGrip);
            const range = fingertipDistances[name] ||= { min: Infinity, max: 0 };
            range.min = Math.min(range.min, gap); range.max = Math.max(range.max, gap);
        }
        const activeContact = contacts.findIndex((row) => time >= row.start_ms && time <= row.end_ms);
        const tipGap = tip.clone().applyMatrix4(matrix).distanceTo(target);
        if (activeContact >= 0) maxTipGap = Math.max(maxTipGap, tipGap);
        else maxWithdraw = Math.max(maxWithdraw, tipGap);
        maxGripGap = Math.max(maxGripGap, grip.clone().applyMatrix4(matrix).distanceTo(wrist));
        const rotation = new THREE.Quaternion().setFromRotationMatrix(matrix);
        maxAxisError = Math.max(maxAxisError, localAxis.clone().applyQuaternion(rotation).angleTo(axis) * 180 / Math.PI);
        if (time >= operate.start_ms) {
            if (activeContact >= 0) {
                if (previous && previousContact === activeContact) totalTurn += previous.angleTo(rotation) * 180 / Math.PI;
                previous = rotation;
            } else previous = null;
            previousContact = activeContact;
            if (previousAny) absoluteToolTurn += previousAny.angleTo(rotation) * 180 / Math.PI;
            previousAny = rotation;
            if (stroked) {
                const elbow = new THREE.Vector3(...drawn.joints[hand === 'hand_l' ? 'lower_arm_l' : 'lower_arm_r']);
                const forearm = new THREE.Vector3(...drawn.joints[hand]).sub(elbow).normalize();
                maxWristBend = Math.max(maxWristBend, forearm.angleTo(new THREE.Vector3(0, -1, 0).applyQuaternion(palmRotation)) * 180 / Math.PI);
                const lever = new THREE.Vector3(hand === 'hand_l' ? -1 : 1, 0, 0).transformDirection(matrix);
                maxHandAxisError = Math.max(maxHandAxisError, new THREE.Vector3(0, 0, 1).applyQuaternion(palmRotation).angleTo(lever) * 180 / Math.PI);
                initialHand ||= palmRotation.clone();
                maxHandSweep = Math.max(maxHandSweep, initialHand.angleTo(palmRotation) * 180 / Math.PI);
                const bolt = state.execution.mechanisms[`${binding.objects.fastener}.joint:turn`];
                if (typeof bolt === 'number') {
                    firstBolt ??= bolt;
                    if (lastBolt !== null) {
                        if (bolt < lastBolt - 1e-6) boltBackwards = true;
                        if (activeContact < 0 && Math.abs(bolt - lastBolt) > 1e-6) boltMovedWhileReset = true;
                    }
                    lastBolt = bolt;
                }
            }
        }
    }
    const expectedTurn = (binding.parameters.turns ?? 1.5) * 360;
    rows.push({ shot: shot.shot_id, samples: times.size, max_tip_gap_m: maxTipGap, max_grip_gap_m: maxGripGap,
        max_drawn_wrist_gap_m: maxDrawnWristGap, max_drawn_palm_to_grip_gap_m: maxDrawnPalmGap,
        max_drawn_pinch_centre_to_grip_gap_m: maxPinchCentreGap, max_pinch_tip_to_grip_gap_m: maxPinchTipGap,
        ...(stroked ? { seated_strokes: contacts.length, max_withdraw_m: maxWithdraw, absolute_tool_motion_deg: absoluteToolTurn,
            actual_fastener_turn_deg: lastBolt - firstBolt, fastener_backwards: boltBackwards, fastener_moved_during_reset: boltMovedWhileReset,
            max_hand_lever_axis_error_deg: maxHandAxisError, max_hand_sweep_deg: maxHandSweep, max_wrist_bend_deg: maxWristBend } : {}),
        fingertip_to_grip_distance_m: fingertipDistances,
        max_axis_error_deg: maxAxisError, actual_turn_deg: totalTurn, expected_turn_deg: expectedTurn,
        ok: maxTipGap <= 0.002 && maxGripGap <= 0.015 && maxDrawnWristGap < 1e-6 && (!pocket || maxDrawnPalmGap < 0.002)
            && (!keyPocket || (maxPinchCentreGap < 0.002 && maxPinchTipGap < 0.012)) && maxAxisError < 0.1 && Math.abs(totalTurn - expectedTurn) < 0.1
            && (!stroked || (maxHandAxisError < 0.1 && maxHandSweep < 120.1 && !boltBackwards && !boltMovedWhileReset
                && Math.abs(lastBolt - firstBolt - expectedTurn) < 0.1 && (contacts.length === 1 || (maxWithdraw >= 0.010 && maxWithdraw <= 0.014)))) });
    disposeSkin(skin);
}
const report = { ok: rows.every((row) => row.ok), convention: 'Logical grip/tip plus actual GLB wrist, palm and thumb/index tips after CCD. The new key profile gates the pinch centre; bone-tip distances do not certify mesh surface contact or a collision-free anatomical grasp.', shots: rows };
writeFileSync(new URL('motion-check.json', root), JSON.stringify(report, null, 2));
console.log(JSON.stringify(report));
process.exitCode = report.ok ? 0 : 1;
