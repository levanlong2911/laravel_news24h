import * as THREE from '../../vendor/three/three.module.js';
import { characterColor, characterDimensions } from './character-rig.js';
import { FINGERS, REST_GRIP, handPose, handGripProfile, NEUTRAL_SURFACE_GRIP_PROFILE_ID } from './hand-rig.js';
import { createCharacterIK } from './character-ik.js';
import { holdProfile } from './grip-fit.js';

/**
 * Skinned characters driven by OUR solved pose. A character asset of the store (Moto3DAssetCatalog, kind character) is
 * a GLB of a rigged neutral body (MakeHuman / MPFB, game_engine skeleton with fingers, built by
 * scripts/moto3d/assets/build_characters.py) and its record: `rig` (bone_map convention key -> bone of the file,
 * height_m of the internal convention, bones, root_bone) and `points` (tip_<finger>_<side> on the last bone of each
 * finger, sole_l / sole_r under the feet, each in the frame of its bone). The asset store loads and checks the file
 * (asset-loader.js); this module never loads a file.
 *
 * One character state: stateAt solves the mannequin (character-rig.js: base pose at t, path and heading of the
 * timeline, IK contacts, locked feet, palm placements); the grips of the execution give the fingers (hand-rig.js
 * handPose, the same math the mannequin hand uses); skinPose() maps that result onto the skeleton: the root on the
 * timeline's ground point and heading (no clip, no root motion), the limb joints exactly on the solved joints, every
 * bone turned by its convention frame (a limb: its segment and the hint the solver uses; the hand: fingers along -Y,
 * thumb on +Z; a finger segment: its direction and the thumb side of the hand; torso, head and feet: the solved bone
 * frame), the torso and the fingers keeping the lengths of the asset, the body scaled uniformly to the height of the
 * person (the build puts the sole at the convention ankle height). applySkinPose() writes the bones; the render, the
 * mask pass and every check read that skinned mesh. Pure: the same state gives the same bones, whatever came before.
 */

/** @var {string} the format of the rig file the build writes beside a GLB (rest heads and tails, calibration) */
export const SKIN_RIG_FORMAT = 'moto3d-character-rig';

/** @var {number} how far a rest head of the GLB skeleton may lie from the rig file of the build (metres) */
export const REST_TOLERANCE_M = 1e-4;

/** @var {number} how far the sole of an asset may lie from the convention ankle height below its ankle (metres) */
export const SOLE_TOLERANCE_M = 1e-3;

/** @var {string} the motion of a skin: the procedural solver of character-rig.js, no clip */
export const SKIN_MOTION = 'procedural';

/** @var {Object<string, string>} the material role of each part of a character GLB (node <id>.<part>) */
export const PART_ROLES = Object.freeze({ body: 'skin', hand_l: 'skin', hand_r: 'skin', eyes: 'eyes', clothes: 'clothes', shoes: 'shoes', hair: 'hair', eyebrows: 'eyebrows', eyelashes: 'eyelashes' });

/** @var {string[]} roles whose texture alpha cuts the shape (hair cards, brows, lashes of the textured 1.2.0 people): drawn alpha-tested, both sides */
const ALPHA_ROLES = Object.freeze(['hair', 'eyebrows', 'eyelashes']);

/** @var {Object<string, number>} roughness of the textured roles (the asset's own textures carry the colour) */
const TEXTURED_ROUGHNESS = Object.freeze({ skin: 0.6, eyes: 0.25, clothes: 0.86, shoes: 0.55, hair: 0.7, eyebrows: 0.8, eyelashes: 0.8 });

/**
 * The material of one role of a textured asset: its own diffuse texture (and normal map), white unless the person is
 * given a colour of that role, alpha-tested for hair, brows and lashes. Null when the asset draws that role untextured.
 * @param {object} template
 * @param {string} role
 * @param {string} id
 * @param {object} given colours given to the person, or null
 * @return {THREE.MeshStandardMaterial|null}
 */
function texturedRoleMaterial(template, role, id, given) {
    const source = template.parts.find((part) => part.role === role && part.material && part.material.map)?.material;
    if (!source) return null;
    const alpha = ALPHA_ROLES.includes(role);
    return new THREE.MeshStandardMaterial({
        name: `${id}-${role}`, map: source.map, normalMap: alpha ? null : (source.normalMap || null),
        color: given && typeof given[role] === 'string' ? given[role] : '#ffffff', roughness: TEXTURED_ROUGHNESS[role] ?? 0.8, metalness: 0,
        ...(alpha ? { alphaTest: 0.5, transparent: false, side: THREE.DoubleSide } : {}),
    });
}

/** @var {Object<string, string>} the convention key that drives the hint of a limb frame */
const LIMB_HINTS = Object.freeze({
    shoulder_l: 'up', shoulder_r: 'up', upper_arm_l: 'forward', upper_arm_r: 'forward', lower_arm_l: 'forward', lower_arm_r: 'forward',
    thigh_l: 'back', thigh_r: 'back', shin_l: 'back', shin_r: 'back',
});

/** @var {Object<string, string>} the convention key of the bone whose head ends a limb segment */
const LIMB_ENDS = Object.freeze({
    shoulder_l: 'upper_arm_l', shoulder_r: 'upper_arm_r', upper_arm_l: 'lower_arm_l', upper_arm_r: 'lower_arm_r',
    lower_arm_l: 'hand_l', lower_arm_r: 'hand_r', thigh_l: 'shin_l', thigh_r: 'shin_r', shin_l: 'foot_l', shin_r: 'foot_r',
});

/** @var {Object<string, string>} the solved joint each limb bone starts on (solveCharacter joints) */
const LIMB_JOINTS = Object.freeze({
    upper_arm_l: 'shoulder_l', upper_arm_r: 'shoulder_r', lower_arm_l: 'elbow_l', lower_arm_r: 'elbow_r', hand_l: 'wrist_l', hand_r: 'wrist_r',
    thigh_l: 'hip_l', thigh_r: 'hip_r', shin_l: 'knee_l', shin_r: 'knee_r', foot_l: 'ankle_l', foot_r: 'ankle_r',
});

/** @var {Object<string, string>} torso bones: the solved bone whose frame turns them (spine_1 halfway from spine to chest) */
const TORSO = Object.freeze({ pelvis: 'pelvis', spine: 'spine', spine_1: 'spine', chest: 'chest', neck: 'neck', head: 'head' });

/** @var {RegExp} a finger key of the bone map: hand, finger, joint */
const FINGER_KEY = /^(hand_[lr])_(thumb|index|middle|ring|little)_([012])$/;

/**
 * @param {number[]|THREE.Vector3} value
 * @return {THREE.Vector3}
 */
function vec(value) {
    return value instanceof THREE.Vector3 ? value.clone() : new THREE.Vector3().fromArray(value);
}

/**
 * Rotation of a convention frame: -Y along `direction`, Z toward `hint` (limbFrame of character-rig.js).
 * @param {THREE.Vector3} direction
 * @param {THREE.Vector3} hint
 * @return {THREE.Quaternion}
 */
export function limbRotation(direction, hint) {
    const y = direction.clone().normalize().negate();
    let x = new THREE.Vector3().crossVectors(y, hint);
    if (x.lengthSq() < 1e-10) x = new THREE.Vector3().crossVectors(y, new THREE.Vector3(0, 0, 1));
    if (x.lengthSq() < 1e-10) x = new THREE.Vector3(1, 0, 0);
    x.normalize();
    const z = new THREE.Vector3().crossVectors(x, y).normalize();
    return new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().makeBasis(x, y, z));
}

/**
 * Rotation of a hand or finger convention frame: -Y along `direction` (toward the fingertips), Z the thumb side made
 * perpendicular to it, X = Y x Z (hand-rig.js hand bone frame).
 * @param {THREE.Vector3} direction
 * @param {THREE.Vector3} thumbSide
 * @return {THREE.Quaternion}
 */
export function handRotation(direction, thumbSide) {
    const y = direction.clone().normalize().negate();
    const z = thumbSide.clone().sub(y.clone().multiplyScalar(thumbSide.dot(y)));
    if (z.lengthSq() < 1e-12) return limbRotation(direction, new THREE.Vector3(0, 0, 1));
    z.normalize();
    const x = new THREE.Vector3().crossVectors(y, z).normalize();
    return new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().makeBasis(x, y, z));
}

/**
 * Problem of a character asset that does not fit its record (CONTRACT problem fields).
 * @param {string} message
 * @param {object} extra path, expected, actual
 * @return {object}
 */
function rigProblem(message, extra = {}) {
    return { code: 'asset.rig_mismatch', severity: 'error', shot_id: null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null, path: extra.path ?? null, expected: extra.expected ?? null, actual: extra.actual ?? null, message };
}

/**
 * @param {string} message
 * @param {object[]} problems
 * @return {Error}
 */
function rigError(message, problems) {
    const error = new Error(message);
    error.problems = problems;
    return error;
}

/**
 * The name a node has in the file (asset-loader.js readGlb keeps it in userData.gltf_name, GLTFLoader in userData.name).
 * @param {THREE.Object3D} node
 * @return {string}
 */
function fileName(node) {
    if (node.userData && typeof node.userData.gltf_name === 'string') return node.userData.gltf_name;
    return node.userData && typeof node.userData.name === 'string' ? node.userData.name : node.name;
}

/**
 * Template of a character asset: its skeleton and part meshes read from a loaded glTF scene and checked against the
 * record (a bone map and a height; the bone count and root bone of the record; every mapped bone, fingertip and sole
 * point present) and, when given, the rig file of the build (every bone with its parent, rest heads within
 * REST_TOLERANCE_M). Throws (error.problems, code asset.rig_mismatch) instead of returning a template that does not fit.
 * @param {THREE.Object3D} scene the scene of a loaded GLB (asset-loader.js readGlb, GLTFLoader shape)
 * @param {{id?:string, version?:string, sha256?:string, rig:object, points?:object[]}} record the catalogue record of the asset
 * @param {object|null} rigFile the rig file of the build (moto3d-character-rig), for build checks
 * @return {object}
 * @throws {Error} when the scene does not fit the record
 */
export function skinTemplate(scene, record, rigFile = null) {
    const rig = record && record.rig ? record.rig : null;
    if (!rig || !rig.bone_map || typeof rig.bone_map !== 'object' || !(Number(rig.height_m) > 0)) {
        throw rigError('bản ghi nhân vật thiếu rig (bone_map, height_m)', [rigProblem('bản ghi nhân vật thiếu rig (bone_map, height_m)', { path: '/rig' })]);
    }
    const problems = [];
    scene.updateMatrixWorld(true);
    const meshes = [];
    scene.traverse((node) => { if (node.isSkinnedMesh) meshes.push(node); });
    if (meshes.length === 0) throw rigError('GLB nhân vật không có lưới có da (SkinnedMesh)', [rigProblem('GLB nhân vật không có lưới có da (SkinnedMesh)', { path: '/meshes' })]);
    const skeleton = meshes[0].skeleton;
    const names = skeleton.bones.map(fileName);
    const index = new Map(names.map((name, i) => [name, i]));
    const bindMatrix = meshes[0].bindMatrix.clone();
    const restWorld = new Map();
    skeleton.bones.forEach((bone, i) => restWorld.set(names[i], bindMatrix.clone().multiply(skeleton.boneInverses[i].clone().invert())));
    const parentOf = new Map(skeleton.bones.map((bone, i) => [names[i], bone.parent && bone.parent.isBone ? fileName(bone.parent) : null]));
    if (Number.isInteger(rig.bones) && rig.bones !== names.length) problems.push(rigProblem(`GLB có ${names.length} xương, bản ghi ghi ${rig.bones}`, { path: '/rig/bones', expected: rig.bones, actual: names.length }));
    if (typeof rig.root_bone === 'string' && (!index.has(rig.root_bone) || parentOf.get(rig.root_bone) !== null)) problems.push(rigProblem(`xương gốc ${rig.root_bone} không phải gốc của bộ xương GLB`, { path: '/rig/root_bone', expected: rig.root_bone }));
    for (const [key, name] of Object.entries(rig.bone_map)) {
        if (!index.has(name)) problems.push(rigProblem(`bone_map ${key} → ${name}: xương không có trong GLB`, { path: `/rig/bone_map/${key}`, expected: name, actual: null }));
    }
    for (const mesh of meshes.slice(1)) {
        if (mesh.skeleton.bones.map(fileName).join('|') !== names.join('|')) problems.push(rigProblem(`lưới ${fileName(mesh)} dùng bộ xương khác`, { path: '/meshes' }));
    }
    if (rigFile) {
        for (const [i, entry] of (rigFile.bones || []).entries()) {
            if (!index.has(entry.name)) {
                problems.push(rigProblem(`xương ${entry.name} của tệp rig không có trong GLB`, { path: `/rig_file/bones/${i}`, expected: entry.name, actual: null }));
                continue;
            }
            if (parentOf.get(entry.name) !== entry.parent) problems.push(rigProblem(`xương ${entry.name}: cha trong GLB là ${parentOf.get(entry.name)}, tệp rig ghi ${entry.parent}`, { path: `/rig_file/bones/${i}/parent`, expected: entry.parent, actual: parentOf.get(entry.name) }));
            const head = new THREE.Vector3().setFromMatrixPosition(restWorld.get(entry.name));
            const gap = head.distanceTo(vec(entry.head));
            if (!(gap <= REST_TOLERANCE_M)) problems.push(rigProblem(`xương ${entry.name}: đầu xương ở tư thế gốc lệch ${gap.toFixed(6)} m so với tệp rig`, { path: `/rig_file/bones/${i}/head`, expected: entry.head, actual: head.toArray() }));
        }
    }
    const points = new Map((Array.isArray(record.points) ? record.points : []).map((point) => [point.name, point]));
    const pointWorld = (name, bone) => {
        const point = points.get(name);
        if (!point || point.bone !== bone || !restWorld.has(bone)) {
            problems.push(rigProblem(`bản ghi thiếu điểm ${name} trên xương ${bone}`, { path: '/points', expected: { name, bone }, actual: point ? { name, bone: point.bone } : null }));
            return null;
        }
        return vec(point.position).applyMatrix4(restWorld.get(bone));
    };
    const tips = new Map();
    for (const side of ['l', 'r']) {
        for (const finger of FINGERS) {
            const bone = rig.bone_map[`hand_${side}_${finger}_2`];
            if (bone) tips.set(bone, pointWorld(`tip_${finger}_${side}`, bone));
        }
    }
    const soles = {};
    for (const side of ['l', 'r']) {
        const bone = rig.bone_map[`foot_${side}`];
        if (bone) soles[`foot_${side}`] = pointWorld(`sole_${side}`, bone);
    }
    if (problems.length > 0) throw rigError(`GLB nhân vật ${record.id || ''} không khớp bản ghi: ${problems.map((p) => p.message).join(' | ')}`, problems);
    const order = [];
    const placed = new Set();
    while (order.length < names.length) {
        const before = order.length;
        for (const name of names) {
            if (placed.has(name) || (parentOf.get(name) !== null && !placed.has(parentOf.get(name)))) continue;
            order.push(name);
            placed.add(name);
        }
        if (order.length === before) throw rigError('bộ xương GLB có xương mồ côi', [rigProblem('bộ xương GLB có xương mồ côi', { path: '/meshes' })]);
    }
    const parts = meshes.map((mesh) => {
        const node = fileName(mesh.parent && !mesh.parent.isScene && fileName(mesh.parent).includes('.') && !fileName(mesh).includes('.') ? mesh.parent : mesh);
        const part = node.includes('.') ? node.slice(node.lastIndexOf('.') + 1) : node;
        return {
            part,
            role: PART_ROLES[part] || 'clothes',
            name: node,
            geometry: mesh.geometry,
            material: mesh.material,
            bindMatrix: mesh.bindMatrix.clone(),
            bones: mesh.skeleton.bones.map(fileName),
            inverses: mesh.skeleton.boneInverses.map((matrix) => matrix.clone()),
        };
    });
    const ankle = rig.bone_map.foot_l ? new THREE.Vector3().setFromMatrixPosition(restWorld.get(rig.bone_map.foot_l)) : null;
    const ankleToSole = ankle && soles.foot_l ? ankle.y - soles.foot_l.y : null;
    const soleHeight = characterDimensions(1).ankle_height * Number(rig.height_m);
    if (ankleToSole !== null && !(Math.abs(ankleToSole - soleHeight) <= SOLE_TOLERANCE_M)) {
        const message = `đế giày của ${record.id || ''} cách cổ chân ${ankleToSole.toFixed(4)} m, quy ước cần ${soleHeight.toFixed(4)} m — dựng lại tài nguyên`;
        throw rigError(message, [rigProblem(message, { path: '/points', expected: soleHeight, actual: ankleToSole })]);
    }
    return {
        rig,
        record: { id: record.id || null, version: record.version || null, sha256: record.sha256 || null },
        order, parentOf, restWorld, tips, parts,
        ankle_to_sole_m: ankleToSole,
        rest: restFrames(rig, restWorld, tips),
    };
}

/**
 * Rest data of the mapped bones: the rest rotation and the convention frame of the rest pose (the inverse that maps a
 * solved frame onto the bone), the offset the pelvis keeps from the hips.
 * @param {object} rig
 * @param {Map<string, THREE.Matrix4>} restWorld
 * @param {Map<string, THREE.Vector3>} tips the rest fingertip of the last bone of each finger
 * @return {object}
 */
function restFrames(rig, restWorld, tips) {
    const map = rig.bone_map;
    const head = (key) => new THREE.Vector3().setFromMatrixPosition(restWorld.get(map[key]));
    const rotation = (name) => new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().extractRotation(restWorld.get(name)));
    const up = new THREE.Vector3(0, 1, 0);
    const hints = { up, forward: new THREE.Vector3(0, 0, 1), back: new THREE.Vector3(0, 0, -1) };
    const bones = {};
    for (const key of Object.keys(LIMB_HINTS)) {
        if (!map[key] || !map[LIMB_ENDS[key]]) continue;
        const frame = limbRotation(head(LIMB_ENDS[key]).sub(head(key)), hints[LIMB_HINTS[key]]);
        bones[key] = { name: map[key], offset: frame.clone().invert().multiply(rotation(map[key])) };
    }
    for (const side of ['l', 'r']) {
        const key = `hand_${side}`;
        if (!map[key] || !map[`${key}_middle_0`] || !map[`${key}_index_0`] || !map[`${key}_little_0`]) continue;
        const frame = handRotation(head(`${key}_middle_0`).sub(head(key)), head(`${key}_index_0`).sub(head(`${key}_little_0`)));
        bones[key] = { name: map[key], offset: frame.clone().invert().multiply(rotation(map[key])) };
        const thumb = new THREE.Vector3(0, 0, 1).applyQuaternion(frame);
        for (const finger of FINGERS) {
            for (let j = 0; j < 3; j++) {
                const fingerKey = `${key}_${finger}_${j}`;
                if (!map[fingerKey]) continue;
                const next = j < 2 && map[`${key}_${finger}_${j + 1}`] ? head(`${key}_${finger}_${j + 1}`) : tips.get(map[fingerKey]).clone();
                const segment = handRotation(next.sub(head(fingerKey)), thumb);
                bones[fingerKey] = { name: map[fingerKey], offset: segment.clone().invert().multiply(rotation(map[fingerKey])) };
            }
        }
    }
    for (const key of [...Object.keys(TORSO), 'foot_l', 'foot_r', 'root']) {
        if (map[key]) bones[key] = { name: map[key], offset: rotation(map[key]) };
    }
    const hipCentre = map.thigh_l && map.thigh_r ? head('thigh_l').add(head('thigh_r')).multiplyScalar(0.5) : new THREE.Vector3();
    const pelvisOffset = map.pelvis ? head('pelvis').sub(hipCentre) : new THREE.Vector3();
    return { bones, pelvisOffset };
}

/**
 * The bone map of a rig inverted: bone of the file -> convention key.
 * @param {object} rig
 * @return {Map<string, string>}
 */
function sourceKeys(rig) {
    const out = new Map();
    for (const [key, name] of Object.entries(rig.bone_map)) out.set(name, key);
    return out;
}

/**
 * A skinned character of one person, independent of every other instance of the same template: its own bones,
 * skeletons, meshes and materials (the geometry is shared, never written). Colours: `colors` when given
 * ({skin, eyes, clothes, shoes, glove} hex), else the asset's own skin / eyes / shoe colours and the clothes in the
 * person's colour of character-rig.js characterColor (the colour that tells the people of a film apart).
 * @param {object} template skinTemplate()
 * @param {{id:string, height_m?:number, colors?:object}} spec
 * @return {{id:string, root:THREE.Group, bones:Map<string, THREE.Bone>, meshes:Map<string, THREE.SkinnedMesh>, materials:object, template:object, scale:number, height_m:number, colors:object, gloves:{hand_l:boolean, hand_r:boolean}}}
 */
export function createCharacterSkin(template, spec) {
    const dims = characterDimensions(spec.height_m);
    const scale = dims.height / Number(template.rig.height_m);
    const root = new THREE.Group();
    root.name = `skin:${spec.id}`;
    root.userData = { character_id: spec.id, skin: template.record.id };
    const bones = new Map();
    for (const name of template.order) {
        const bone = new THREE.Bone();
        bone.name = `${spec.id}.${name}`;
        bone.userData = { source_bone: name };
        bone.matrixAutoUpdate = false;
        const parent = template.parentOf.get(name);
        const parentWorld = parent ? template.restWorld.get(parent) : new THREE.Matrix4();
        bone.matrix.copy(parentWorld.clone().invert().multiply(template.restWorld.get(name)));
        (parent ? bones.get(parent) : root).add(bone);
        bones.set(name, bone);
    }
    const colors = skinColors(template, spec);
    const materials = {};
    const given = spec.colors && typeof spec.colors === 'object' ? spec.colors : null;
    for (const role of ['skin', 'eyes', 'clothes', 'shoes', 'glove']) {
        materials[role] = texturedRoleMaterial(template, role, spec.id, given)
            || new THREE.MeshStandardMaterial({ color: colors[role], roughness: role === 'glove' ? 0.9 : 0.78, metalness: 0, name: `${spec.id}-${role}` });
    }
    for (const role of ALPHA_ROLES) {
        const material = texturedRoleMaterial(template, role, spec.id, given);
        if (material) materials[role] = material;
    }
    const meshes = new Map();
    for (const part of template.parts) {
        const mesh = new THREE.SkinnedMesh(part.geometry, materials[part.role] || materials.clothes);
        mesh.name = `${spec.id}.${part.part}`;
        mesh.userData = { character_id: spec.id, skin_part: part.part, role: part.role };
        mesh.frustumCulled = false;
        root.add(mesh);
        mesh.bind(new THREE.Skeleton(part.bones.map((name) => bones.get(name)), part.inverses.map((matrix) => matrix.clone())), part.bindMatrix.clone());
        meshes.set(part.part, mesh);
    }
    const skin = { id: spec.id, root, bones, meshes, materials, template, scale, height_m: dims.height, colors, gloves: { hand_l: false, hand_r: false } };
    skin.ik = createCharacterIK(skin);
    return skin;
}

/**
 * The colours of a person's skin (hex strings by role).
 * @param {object} template
 * @param {{id:string, colors?:object}} spec
 * @return {{skin:string, eyes:string, clothes:string, shoes:string, glove:string, source:string}}
 */
function skinColors(template, spec) {
    const own = {};
    for (const part of template.parts) {
        const material = part.material;
        if (part.role && material && material.color && !own[part.role]) own[part.role] = `#${material.color.getHexString()}`;
    }
    const given = spec.colors && typeof spec.colors === 'object' ? spec.colors : null;
    const pick = (role, fallback) => (given && typeof given[role] === 'string' ? given[role] : fallback);
    return {
        skin: pick('skin', own.skin || '#c8b4a0'),
        eyes: pick('eyes', own.eyes || own.skin || '#b9a592'),
        clothes: pick('clothes', `#${characterColor(spec.id).getHexString()}`),
        shoes: pick('shoes', own.shoes || '#2f2c2a'),
        glove: pick('glove', '#2e2a27'),
        source: given ? 'given' : 'asset+characterColor',
    };
}

/**
 * World matrices of every bone of a skin for a solved character pose (a character of stateAt) and the grips of its
 * hands. Root on the ground point and heading of the pose; pelvis on the solved pelvis; spine, neck and head along the
 * asset's own torso, turned by the solved torso frames; clavicles turned toward the solved shoulder joints; upper and
 * lower arms, hands, thighs, shins and feet on the solved joints, turned by the convention frame of each solved segment;
 * fingers turned by the segments of handPose for the grip (same math as the mannequin hand), keeping the asset's
 * finger lengths; toes rigid on the feet. Every matrix carries the uniform scale of the skin and nothing else (the
 * asset's sole already lies at the convention ankle height, skinTemplate checks it), so no part of the mesh stretches
 * against another.
 * @param {object} skin createCharacterSkin()
 * @param {{position:number[], heading_deg:number, height_m:number, bones:Object<string, number[]>, joints:Object<string, number[]>}} pose
 * @param {{hand_l?:{grip:string|null, weight?:number, from?:string|null, profile?:object, rotation_basis?:string, rotation_weight?:number}, hand_r?:object}} grips
 * @return {{worlds:Map<string, THREE.Matrix4>, scale:number}}
 */
export function skinPose(skin, pose, grips = {}) {
    const template = skin.template;
    const rig = template.rig;
    const rest = template.rest;
    const dims = characterDimensions(pose.height_m ?? skin.height_m);
    const scale = dims.height / Number(rig.height_m);
    const heading = THREE.MathUtils.degToRad(Number(pose.heading_deg) || 0);
    const forward = new THREE.Vector3(Math.sin(heading), 0, Math.cos(heading));
    const hints = { up: new THREE.Vector3(0, 1, 0), forward, back: forward.clone().negate() };
    const unit = new THREE.Vector3(scale, scale, scale);
    const solved = (name) => new THREE.Matrix4().fromArray(pose.bones[name]);
    const solvedRotation = (name) => new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().extractRotation(solved(name)));
    const worlds = new Map();
    const keyOf = sourceKeys(rig);
    const fingerFrames = {};
    for (const side of ['hand_l', 'hand_r']) {
        const grip = grips[side] || { grip: REST_GRIP, weight: 1, from: REST_GRIP };
        fingerFrames[side] = handPose(pose.bones[side], side, dims, grip.grip ?? REST_GRIP, grip.weight ?? 1, grip.from || REST_GRIP, grip.profile || null);
    }
    const compose = (position, quaternion) => new THREE.Matrix4().compose(position, quaternion, unit);
    const restLocal = (name) => template.restWorld.get(template.parentOf.get(name)).clone().invert().multiply(template.restWorld.get(name));
    const chained = (name, quaternion) => compose(new THREE.Vector3().setFromMatrixPosition(restLocal(name)).applyMatrix4(worlds.get(template.parentOf.get(name))), quaternion);
    for (const name of template.order) {
        const key = keyOf.get(name) || null;
        const offset = key && rest.bones[key] ? rest.bones[key].offset.clone() : null;
        const finger = key ? FINGER_KEY.exec(key) : null;
        let world;
        if (key === 'root') {
            world = compose(vec(pose.position), new THREE.Quaternion().setFromAxisAngle(hints.up, heading).multiply(offset));
        } else if (key === 'pelvis') {
            const rotation = solvedRotation('pelvis');
            world = compose(new THREE.Vector3().setFromMatrixPosition(solved('pelvis')).add(rest.pelvisOffset.clone().multiplyScalar(scale).applyQuaternion(rotation)), rotation.clone().multiply(offset));
        } else if (key && TORSO[key]) {
            const rotation = key === 'spine_1' ? solvedRotation('spine').slerp(solvedRotation('chest'), 0.5) : solvedRotation(TORSO[key]);
            world = chained(name, rotation.multiply(offset));
        } else if (key && LIMB_HINTS[key] && offset) {
            const origin = LIMB_JOINTS[key] ? vec(pose.joints[LIMB_JOINTS[key]]) : new THREE.Vector3().setFromMatrixPosition(chained(name, new THREE.Quaternion()));
            const end = vec(pose.joints[LIMB_JOINTS[LIMB_ENDS[key]]]);
            const direction = end.sub(origin);
            const rotation = limbRotation(direction, hints[LIMB_HINTS[key]]);
            const side = key.endsWith('_l') ? 'hand_l' : 'hand_r';
            const grip = grips[side];
            if ((key.startsWith('lower_arm') || key.startsWith('upper_arm')) && grip?.arm_twist_weight > 0 && grip.reference_rotation) {
                // Distribute pronation through the arm rather than twisting all wrist seam weights at once.
                // Track relative to the first authored hand frame, so a 120-degree stroke stays continuous
                // even when its absolute heading crosses 180 degrees.
                const referenceHint = new THREE.Vector3(0, 0, 1).applyQuaternion(new THREE.Quaternion().fromArray(grip.reference_rotation));
                const currentHint = new THREE.Vector3(0, 0, 1).applyQuaternion(solvedRotation(side));
                const reference = limbRotation(direction, referenceHint);
                const current = limbRotation(direction, currentHint);
                const share = key.startsWith('lower_arm') ? 0.85 : 0.35;
                const target = reference.clone().slerp(current, share);
                if (key.startsWith('upper_arm')) rotation.slerp(target, 0.35 * grip.arm_twist_weight);
                else rotation.slerp(target, grip.arm_twist_weight);
            }
            world = compose(origin, rotation.multiply(offset));
        } else if ((key === 'hand_l' || key === 'hand_r') && offset) {
            world = compose(vec(pose.joints[LIMB_JOINTS[key]]), solvedRotation(key).multiply(offset));
        } else if (key === 'foot_l' || key === 'foot_r') {
            world = compose(vec(pose.joints[LIMB_JOINTS[key]]), solvedRotation(key).multiply(offset));
        } else if (finger && offset) {
            const [, hand, digit, joint] = finger;
            const frames = fingerFrames[hand];
            const j = Number(joint);
            const from = new THREE.Vector3().setFromMatrixPosition(new THREE.Matrix4().fromArray(frames.joints[digit][j]));
            const to = j < 2 ? new THREE.Vector3().setFromMatrixPosition(new THREE.Matrix4().fromArray(frames.joints[digit][j + 1])) : vec(frames.tips[digit]);
            const thumb = new THREE.Vector3(0, 0, 1).applyQuaternion(solvedRotation(hand));
            const rotation = handRotation(to.sub(from), thumb);
            if (grips[hand]?.rotation_basis === 'joint') {
                // Preserve authored opposition/twist, with a continuous blend when entering/leaving the key pose.
                const full = new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().fromArray(frames.joints[digit][j]));
                rotation.slerp(full, Math.max(0, Math.min(1, grips[hand].rotation_weight ?? 1)));
            }
            world = chained(name, rotation.multiply(offset));
        } else if (template.parentOf.get(name) !== null) {
            world = worlds.get(template.parentOf.get(name)).clone().multiply(restLocal(name));
        } else {
            world = compose(vec(pose.position), new THREE.Quaternion().setFromAxisAngle(hints.up, heading)).multiply(template.restWorld.get(name).clone().setPosition(0, 0, 0));
        }
        worlds.set(name, world);
    }
    return { worlds, scale };
}

/**
 * Writes a skinPose() result into the bones of a skin (local matrices from the world ones, relative to the skin root)
 * and updates their world matrices, so a check that reads the skin right away reads this pose.
 * @param {object} skin createCharacterSkin()
 * @param {{worlds:Map<string, THREE.Matrix4>}} posed
 * @return {void}
 */
export function applySkinPose(skin, posed) {
    skin.root.updateWorldMatrix(true, false);
    const rootInverse = skin.root.matrixWorld.clone().invert();
    for (const name of skin.template.order) {
        const bone = skin.bones.get(name);
        const parent = skin.template.parentOf.get(name);
        const local = parent ? posed.worlds.get(parent).clone().invert().multiply(posed.worlds.get(name)) : rootInverse.clone().multiply(posed.worlds.get(name));
        bone.matrix.copy(local);
        bone.matrixAutoUpdate = false;
        bone.matrixWorldNeedsUpdate = true;
    }
    skin.root.updateMatrixWorld(true);
}

/**
 * Puts the gloves of one hand on or off: the hand mesh wears the glove material (dark leather) instead of the skin.
 * @param {object} skin
 * @param {'hand_l'|'hand_r'} side
 * @param {boolean} on
 * @return {boolean}
 */
export function setSkinGloves(skin, side, on) {
    const mesh = skin.meshes.get(side);
    const gloved = Boolean(on);
    if (mesh) mesh.material = gloved ? skin.materials.glove : skin.materials.skin;
    skin.gloves[side] = gloved;
    return gloved;
}

/**
 * Poses a skin from a state: the character's solved pose, the grips of its hands (state.execution.hands, the rest grip
 * when an execution names none) and its gloves (state.execution.wear when it names the hand, else `gloves`); hidden
 * with the person. Returns what was applied (scale, grips).
 * @param {object} skin createCharacterSkin()
 * @param {object|null} pose state.characters[id]
 * @param {object|null} state the state of stateAt
 * @param {{hand_l?:boolean, hand_r?:boolean}} gloves the glove state of the mannequin of the person
 * @return {{visible:boolean, scale?:number, grips?:object}}
 */
export function applySkinState(skin, pose, state = null, gloves = {}) {
    if (!pose) {
        skin.root.visible = false;
        return { visible: false };
    }
    skin.root.visible = pose.visible !== false;
    const execution = state && state.execution ? state.execution : null;
    const profile = handGripProfile(execution?.hand_profile);
    const grips = {};
    for (const side of ['hand_l', 'hand_r']) {
        const key = `${skin.id}.${side}`;
        const grip = execution && execution.hands ? execution.hands[key] : null;
        grips[side] = grip ? { grip: grip.grip ?? REST_GRIP, weight: grip.weight ?? 1, from: grip.from || REST_GRIP } : { grip: REST_GRIP, weight: 1, from: REST_GRIP };
        // Execution 1.6.0: a hand on a fitted hold closes to the angles measured for that hold (grip-fit.js).
        const held = grip && grip.hold ? holdProfile(grip.hold, side) : null;
        if (profile || held) grips[side].profile = { ...(profile || {}), ...(held || {}) };
        if (execution?.hand_profile === NEUTRAL_SURFACE_GRIP_PROFILE_ID && !held) {
            const entry = grips[side];
            const keyWeight = entry.grip === 'key' ? entry.weight : (entry.from === 'key' ? 1 - entry.weight : 0);
            if (keyWeight > 0) Object.assign(entry, { rotation_basis: 'joint', rotation_weight: keyWeight });
            if (grip?.orientation_reference_quaternion) Object.assign(entry, { arm_twist_weight: grip.orientation_weight ?? 1, reference_rotation: grip.orientation_reference_quaternion });
        }
        const worn = execution && execution.wear && Object.prototype.hasOwnProperty.call(execution.wear, key) ? Boolean(execution.wear[key]) : Boolean(gloves[side]);
        setSkinGloves(skin, side, worn);
    }
    const posed = skinPose(skin, pose, grips);
    applySkinPose(skin, posed);
    const ik = skin.ik.solve(pose);
    return { visible: skin.root.visible, scale: posed.scale, grips, ik };
}

/**
 * The meshes of a skin that show a hand (the hand part, gloved or not).
 * @param {object} skin
 * @param {'hand_l'|'hand_r'} side
 * @return {THREE.SkinnedMesh[]}
 */
export function skinHandMeshes(skin, side) {
    const mesh = skin && skin.meshes ? skin.meshes.get(side) : null;
    return mesh ? [mesh] : [];
}

/**
 * World positions of the convention joints on a posed skin (the heads of the mapped bones) and of its fingertips (the
 * tip points of the record on the last finger bones), read from the bones' world matrices: what the skin is drawn with.
 * @param {object} skin
 * @return {{joints:Object<string, number[]>, tips:Object<string, number[]>}}
 */
export function skinJoints(skin) {
    const template = skin.template;
    const joints = {};
    for (const [key, name] of Object.entries(template.rig.bone_map)) {
        const bone = skin.bones.get(name);
        if (bone) joints[key] = new THREE.Vector3().setFromMatrixPosition(bone.matrixWorld).toArray();
    }
    const tips = {};
    for (const side of ['hand_l', 'hand_r']) {
        for (const finger of FINGERS) {
            const name = template.rig.bone_map[`${side}_${finger}_2`];
            if (!name || !template.tips.get(name)) continue;
            const local = template.tips.get(name).clone().applyMatrix4(template.restWorld.get(name).clone().invert());
            tips[`${side}_${finger}`] = local.applyMatrix4(skin.bones.get(name).matrixWorld).toArray();
        }
    }
    return { joints, tips };
}

/**
 * The loaded character asset the pins give a person: the first binding whose applies_to names character:<id> and
 * whose asset is a loaded GLB of kind character (asset-loader.js loadPinnedAssets result); null when the pins give the
 * person none (the mannequin stays).
 * @param {{assets:Map<string, {record:object, gltf:object|null}>, bindings:Array<{asset:string, applies_to:string[]}>}|null} loaded
 * @param {string} id CHnn
 * @return {{record:object, gltf:object}|null}
 */
export function characterAsset(loaded, id) {
    if (!loaded || !loaded.assets || !Array.isArray(loaded.bindings)) return null;
    for (const binding of loaded.bindings) {
        if (!Array.isArray(binding.applies_to) || !binding.applies_to.includes(`character:${id}`)) continue;
        const asset = loaded.assets.get(binding.asset);
        if (asset && asset.gltf && asset.record && asset.record.kind === 'character') return asset;
    }
    return null;
}

/**
 * The plan a stage draws and checks when its pins say how tall each person is (`people` of the pins block,
 * Moto3DCharacterBody): a copy whose initial_state.characters carry the pinned height_m of each person, so the mannequin,
 * the skin, the solver and every check of the stage read one height. A person the pins give no number keeps the default
 * height of the runtime; without `people` the plan itself is returned.
 * @param {object|null} plan
 * @param {{people?:{characters?:Array<{id:string, height_m:number|null}>}}|null} pins
 * @return {object|null}
 */
export function pinnedPeoplePlan(plan, pins) {
    const rows = pins && pins.people && Array.isArray(pins.people.characters) ? pins.people.characters : [];
    const heights = new Map(rows.filter((row) => row && typeof row.height_m === 'number' && row.height_m > 0).map((row) => [row.id, row.height_m]));
    if (!plan || !plan.initial_state || !Array.isArray(plan.initial_state.characters) || heights.size === 0) return plan;
    const characters = plan.initial_state.characters.map((character) => (heights.has(character.id) ? { ...character, height_m: heights.get(character.id) } : character));
    return { ...plan, initial_state: { ...plan.initial_state, characters } };
}

/**
 * Dresses a mannequin in its skin: the skin root goes under the mannequin root (shown and hidden with the person), the
 * mannequin's own meshes are hidden (its bone objects keep their solved matrices for the frames read from them), and
 * `mannequin.skin` names the skin.
 * @param {{root:THREE.Group, bones:Object<string, THREE.Object3D>}} mannequin
 * @param {object} skin createCharacterSkin()
 * @return {object} the skin
 */
export function attachSkin(mannequin, skin) {
    for (const bone of Object.values(mannequin.bones)) bone.visible = false;
    mannequin.root.add(skin.root);
    Object.defineProperty(mannequin, 'skin', { value: skin, enumerable: false, writable: true, configurable: true });
    return skin;
}

/**
 * Report of the skins of a stage for the render data: asset, version, sha256, motion (procedural: no clip), height,
 * scale and colours of each person.
 * @param {Map<string, object>} skins
 * @return {Array<{character:string, asset_id:string|null, version:string|null, sha256:string|null, motion:string, clips:string[], height_m:number, scale:number, colors:object}>}
 */
export function skinReport(skins) {
    return [...skins.values()].sort((a, b) => (a.id < b.id ? -1 : 1)).map((skin) => ({
        character: skin.id,
        asset_id: skin.template.record.id,
        version: skin.template.record.version,
        sha256: skin.template.record.sha256,
        motion: SKIN_MOTION,
        ik: skin.ik.engine,
        clips: [],
        height_m: Number(skin.height_m.toFixed(6)),
        scale: Number(skin.scale.toFixed(6)),
        colors: { ...skin.colors },
    }));
}

/**
 * Releases what a skin owns (its materials and skeletons; the shared geometry belongs to the template).
 * @param {object} skin
 * @return {void}
 */
export function disposeSkin(skin) {
    skin.ik.dispose();
    for (const material of Object.values(skin.materials)) material.dispose();
    for (const mesh of skin.meshes.values()) if (mesh.skeleton) mesh.skeleton.dispose();
    skin.root.removeFromParent();
}
