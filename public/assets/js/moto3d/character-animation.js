import * as THREE from '../../vendor/three/three.module.js';
import { cloneAsset, assetProblem } from './asset-loader.js';

export const MOTION_RIG = 'moto-effector-clips-v1';
const TARGETS = ['pelvis', 'hand_l', 'hand_r', 'foot_l', 'foot_r'];

/** A separate mixer per actor. Absolute clip time makes reverse and shuffled seeks deterministic. */
export function createCharacterAnimation(asset) {
    if (!asset?.record.clips?.length) return null;
    const rig = asset.gltf?.scene.userData.motion_reference;
    const refuse = (message) => {
        const error = new Error(`Không phát được animation ${asset.record.id}: ${message}`);
        error.problems = [assetProblem('asset.animation_unsupported', error.message, { asset_id: asset.record.id })];
        throw error;
    };
    if (rig?.format !== MOTION_RIG || !(rig.height_m > 0) || !(rig.stride_m > 0)) refuse('thiếu ánh xạ effector của clip');
    const root = cloneAsset(asset.gltf.scene);
    const nodes = Object.fromEntries(TARGETS.map((key) => [key, root.getObjectByName(rig.targets?.[key])]));
    const pitch = root.getObjectByName(rig.pitch);
    if (Object.values(nodes).some((node) => !node) || !pitch) refuse('thiếu node tư thế trong GLB');
    // The mixer samples target nodes only. The separately rendered skin must not be evaluated a second time here.
    const keep = new Set([root]);
    for (const node of [...Object.values(nodes), pitch]) for (let parent = node; parent; parent = parent.parent) keep.add(parent);
    const remove = [];
    root.traverse((node) => { if (node !== root && !keep.has(node)) remove.push(node); });
    for (const node of remove) node.removeFromParent();
    const mixer = new THREE.AnimationMixer(root);
    const clips = new Map();
    for (const definition of asset.record.clips) {
        const clip = asset.gltf.animations.find((item) => item.name === definition.name);
        if (!clip || Math.abs(clip.duration * 1000 - definition.duration_ms) > 1) refuse(`clip ${definition.name} không khớp bản ghi`);
        if (definition.root_motion !== 'removed') refuse('root motion phải do timeline điều khiển');
        const allowed = new Set([...Object.values(nodes), pitch].map((node) => node.name));
        for (const track of clip.tracks) {
            const binding = THREE.PropertyBinding.parseTrackName(track.name);
            if (!allowed.has(binding.nodeName) || !['position', 'quaternion'].includes(binding.propertyName)) refuse(`track ${track.name} không thuộc rig effector`);
        }
        const action = mixer.clipAction(clip);
        action.setLoop(THREE.LoopOnce, 1);
        action.clampWhenFinished = true;
        clips.set(clip.name, { clip, action, definition });
    }
    let disposed = false;
    return {
        asset: asset.record.id,
        clips: [...clips.keys()],
        /** Normalised character-local clip targets become world targets before the existing contact/IK solver. */
        sample(name, phase, dims, placement) {
            if (disposed) throw new Error('Animation đã được giải phóng');
            const row = clips.get(name);
            if (!row) return null;
            mixer.stopAllAction();
            row.action.reset().play();
            const progress = row.definition.loop ? ((phase % 1) + 1) % 1 : THREE.MathUtils.clamp(phase, 0, 1);
            mixer.setTime(progress * row.clip.duration);
            root.updateMatrixWorld(true);
            const inverse = root.matrixWorld.clone().invert();
            const targets = {};
            for (const key of TARGETS) {
                targets[key] = nodes[key].getWorldPosition(new THREE.Vector3()).applyMatrix4(inverse)
                    .multiplyScalar(dims.height / rig.height_m).applyMatrix4(placement).toArray();
            }
            targets.pitch_deg = THREE.MathUtils.radToDeg(pitch.rotation.x);
            return targets;
        },
        stride(dims) { return rig.stride_m * dims.height / rig.height_m; },
        dispose() {
            if (disposed) return;
            mixer.stopAllAction();
            mixer.uncacheRoot(root);
            disposed = true;
        },
    };
}

/** Only explicitly bound, verified character assets may supply motion; no Internet or guessed rig retargeting. */
export function characterAnimations(loaded) {
    const result = new Map();
    try {
        for (const binding of loaded?.bindings || []) {
            const asset = loaded.assets.get(binding.asset);
            if (asset?.record.kind !== 'character') continue;
            for (const target of binding.applies_to) {
                if (!target.startsWith('character:')) continue;
                const animation = createCharacterAnimation(asset);
                if (animation) result.set(target.slice(10), animation);
            }
        }
    } catch (error) {
        for (const animation of result.values()) animation.dispose();
        throw error;
    }
    return result;
}
