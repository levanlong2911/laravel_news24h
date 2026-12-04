/**
 * The vertices of a skinned hand mesh that belong to each digit and to the palm, by skin weight (shared by the hold fitter
 * fit-prop-grips.mjs and the contact gate check-grip-contact.mjs, so both measure the same skin regions).
 */
import { FINGERS } from '../../public/assets/js/moto3d/hand-rig.js';

/**
 * @param {object} skin createCharacterSkin()
 * @param {object} record the asset record (rig.bone_map)
 * @param {'hand_l'|'hand_r'} hand
 * @return {{mesh:object, lists:Object<string, number[]>, count:number}}
 */
export function handDigitVertices(skin, record, hand) {
    const mesh = skin.meshes.get(hand);
    const geometry = mesh.geometry;
    const names = mesh.skeleton.bones.map((bone) => bone.userData.source_bone || bone.name);
    const owner = Object.fromEntries([...FINGERS.flatMap((digit) => [0, 1, 2].map((joint) => [record.rig.bone_map[`${hand}_${digit}_${joint}`], digit])), [record.rig.bone_map[hand], 'palm']]);
    const lists = Object.fromEntries([...FINGERS, 'palm'].map((digit) => [digit, []]));
    for (let vertex = 0; vertex < geometry.attributes.position.count; vertex++) {
        const weights = {};
        for (let i = 0; i < 4; i++) {
            const digit = owner[names[geometry.attributes.skinIndex.getComponent(vertex, i)]];
            if (digit) weights[digit] = (weights[digit] || 0) + geometry.attributes.skinWeight.getComponent(vertex, i);
        }
        const [digit, weight] = Object.entries(weights).sort((a, b) => b[1] - a[1])[0] || [null, 0];
        if (digit && weight >= (digit === 'palm' ? 0.6 : 0.5)) lists[digit].push(vertex);
    }
    return { mesh, lists, count: geometry.attributes.position.count };
}
