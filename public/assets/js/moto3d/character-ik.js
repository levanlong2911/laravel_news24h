import * as THREE from '../../vendor/three/three.module.js';
import { CCDIKSolver } from '../../vendor/three/addons/animation/CCDIKSolver.js';

export const CHARACTER_IK_ENGINE = 'CCDIKSolver-r160';
const CHAINS = {
    hand_l: ['lower_arm_l', 'upper_arm_l'], hand_r: ['lower_arm_r', 'upper_arm_r'],
    foot_l: ['shin_l', 'thigh_l'], foot_r: ['shin_r', 'thigh_r'],
};
const JOINTS = { hand_l: 'wrist_l', hand_r: 'wrist_r', foot_l: 'ankle_l', foot_r: 'ankle_r' };

/** CCD uses the real render bones; virtual targets have no skin weights and never become visible objects. */
export function createCharacterIK(skin) {
    const map = skin.template.rig.bone_map;
    const mesh = skin.meshes.get('body') || skin.meshes.values().next().value;
    const original = mesh.skeleton;
    const bones = [...original.bones];
    const inverses = original.boneInverses.map((matrix) => matrix.clone());
    const rows = [];
    for (const [effector, links] of Object.entries(CHAINS)) {
        const end = skin.bones.get(map[effector]);
        const chain = links.map((key) => skin.bones.get(map[key]));
        if (!end || chain.some((bone) => !bone) || end.parent !== chain[0] || chain[0].parent !== chain[1]) {
            throw new Error(`Rig nhân vật ${skin.id} thiếu chuỗi CCD ${effector}`);
        }
        const target = new THREE.Bone();
        target.name = `${skin.id}.ik_target_${effector}`;
        skin.root.add(target);
        const ik = { target: bones.length, effector: bones.indexOf(end), links: chain.map((bone) => ({ index: bones.indexOf(bone) })), iteration: 12, maxAngle: 0.15 };
        bones.push(target); inverses.push(new THREE.Matrix4());
        rows.push({ effector, end, chain, target, ik });
    }
    mesh.skeleton = new THREE.Skeleton(bones, inverses);
    original.dispose();
    const solver = new CCDIKSolver(mesh, rows.map((row) => row.ik));
    let report = [];
    return {
        engine: CHARACTER_IK_ENGINE,
        solver,
        /** The caller seeds all local matrices for this timestamp before every solve; no previous-frame warm start. */
        solve(pose) {
            for (const bone of skin.bones.values()) {
                bone.matrix.decompose(bone.position, bone.quaternion, bone.scale);
                bone.matrixAutoUpdate = true;
            }
            skin.root.updateWorldMatrix(true, true);
            const inverseRoot = skin.root.matrixWorld.clone().invert();
            report = [];
            for (const row of rows) {
                // CCD moves the anatomical end bone. A palm-pocket pose reports a separate logical grip
                // point in effectors; pulling the wrist there would undo the solved palm placement.
                const goal = pose.joints?.[JOINTS[row.effector]] || pose.effectors?.[row.effector];
                if (!Array.isArray(goal) || goal.length !== 3 || !goal.every(Number.isFinite)) continue;
                const target = new THREE.Vector3(...goal);
                row.target.position.copy(target).applyMatrix4(inverseRoot);
                row.target.updateMatrixWorld(true);
                const before = row.end.getWorldPosition(new THREE.Vector3()).distanceTo(target);
                const orientation = row.end.getWorldQuaternion(new THREE.Quaternion());
                const seed = row.chain.map((bone) => bone.matrix.clone());
                // Relative limits retain the anatomical bend already solved by the base rig, including its pole choice.
                row.ik.links.forEach((link, i) => {
                    const euler = row.chain[i].rotation;
                    const margin = i === 0 ? 0.35 : 0.45;
                    link.rotationMin = new THREE.Vector3(euler.x - margin, euler.y - margin, euler.z - margin);
                    link.rotationMax = new THREE.Vector3(euler.x + margin, euler.y + margin, euler.z + margin);
                });
                solver.updateOne(row.ik);
                let after = row.end.getWorldPosition(new THREE.Vector3()).distanceTo(target);
                const accepted = Number.isFinite(after) && after <= before + 1e-7;
                if (!accepted) {
                    row.chain.forEach((bone, i) => seed[i].decompose(bone.position, bone.quaternion, bone.scale));
                    row.chain.at(-1).updateMatrixWorld(true);
                    after = before;
                }
                // Keep the authored wrist/ankle orientation, so fingers, grips and the soles retain their direction.
                const parentRotation = row.end.parent.getWorldQuaternion(new THREE.Quaternion());
                row.end.quaternion.copy(parentRotation.invert().multiply(orientation));
                row.end.updateMatrixWorld(true);
                report.push({ effector: row.effector, before_m: before, after_m: after, accepted });
            }
            for (const bone of skin.bones.values()) {
                bone.updateMatrix();
                bone.matrixAutoUpdate = false;
            }
            skin.root.updateMatrixWorld(true);
            return report;
        },
        report() { return report.map((row) => ({ ...row })); },
        dispose() { for (const row of rows) row.target.removeFromParent(); },
    };
}
