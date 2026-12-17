import * as THREE from '../../vendor/three/three.module.js';
import { buildGeneratorObject, applyTransform, meshFault, mergeGeometries } from './generators.js';
import { finishMaterial } from './finishes.js';
import { moveGeometry, wholeNormals } from './shapes.js';
import { extentToThreeBox } from './coordinates.js';
import { problem, validateInput } from './contract.js';

/**
 * buildModel(manifest) turns a Moto3DModel into Three.js objects: one group per present Part ID at its rest transform
 * (vehicle space, metres), variant objects by state_id, clay-readable MeshStandardMaterials from the manifest colours.
 * Absent parts (present=false or generator null) are not built. A part whose mesh cannot be built is never boxed and
 * never left out in silence: it is the error `model.mesh_unbuildable` with the path of its generator, in `errors` of
 * buildModel and in meshProblems(). inputProblems() is the gate of every preview, export and GLB: the runtime contract
 * (contract.js), then every mesh of the model — a model with one such part is not built, drawn or exported at all.
 * A part whose light is on (`setLit`, from the "light" state of stateAt) is drawn with an emissive twin of its materials;
 * of a lamp (LAMP_KINDS) only the lens glows (splitLampLens), its housing keeps its own material.
 * A 1.1.0 model gives its pieces materials of their own (finishes.js): the pieces of a part that share one become one mesh
 * (mergePieces), so a detailed part costs as many draws as it has materials. A 1.0.0 model is built as it always was.
 */

/** @var {number} */
export const LIT_INTENSITY = 1.6;

/** @var {string[]} the part kinds that are lamps: only their lens glows when they are lit */
export const LAMP_KINDS = ['headlight', 'taillight', 'turn_signal'];

/**
 * Marks the lens of a lamp (`userData.lamp_lens`), the only mesh of it that glows when lit and that the lit-point mask
 * measures. The lens comes from the design: a lamp built by moto-procedural-templates-v8 or later carries its lens
 * faces as flat lathes — from v12 a strip lamp as flat lofts — (generators.js `flat_face`, placed on the end of the lamp's axis its lens_centre lies on), and
 * those faces alone are the lens — nothing is split or guessed. A model built before (one lathe per lamp, no lens face)
 * falls back to separating the existing front-cap triangles and their beveled rim from the housing, without adding
 * geometry or changing its extent: headlights face +Z, taillights -Z, paired signals expose their two end caps; a
 * sloping front face in the terminal quarter of the depth belongs to the lens, the axial barrel and rear cap remain
 * housing. A piece a 1.1.0 model marks `lens` is the lens as it stands. A generator with no such face keeps no lens, so a required lit-lens measurement fails instead of counting
 * its shell.
 * @param {THREE.Object3D} object generated in part-local coordinates
 * @param {object} part model part
 * @return {THREE.Object3D}
 */
export function splitLampLens(object, part) {
    if (!LAMP_KINDS.includes(part.kind)) return object;
    const faces = [];
    let marked = false;
    object.traverse((node) => { if (node.isMesh && node.userData.lamp_lens === true) marked = true; });
    if (marked) return object;
    object.traverse((node) => { if (node.isMesh && node.userData.flat_face === true) faces.push(node); });
    if (faces.length > 0) {
        for (const face of faces) face.userData.lamp_lens = true;
        return object;
    }
    if (object.isMesh) {
        const root = new THREE.Group();
        root.name = object.name;
        root.add(object);
        object = root;
    }
    object.updateMatrixWorld(true);
    const meshes = [];
    object.traverse((node) => { if (node.isMesh) meshes.push(node); });
    const bounds = new THREE.Box3().setFromObject(object);
    for (const mesh of meshes) {
        const geometry = mesh.geometry;
        const position = geometry.getAttribute('position');
        if (!position) continue;
        const indices = geometry.index ? Array.from(geometry.index.array) : Array.from({ length: position.count }, (_, index) => index);
        const lens = [];
        const housing = [];
        for (let i = 0; i < indices.length; i += 3) {
            const triangle = indices.slice(i, i + 3);
            const [a, b, c] = triangle.map((index) => new THREE.Vector3().fromBufferAttribute(position, index).applyMatrix4(mesh.matrixWorld));
            const normal = b.clone().sub(a).cross(c.clone().sub(a)).normalize();
            const front = part.kind === 'headlight' ? 1 : part.kind === 'taillight' ? -1 : Math.sign(normal.z);
            const z = (a.z + b.z + c.z) / 3;
            const edge = front > 0 ? bounds.max.z : bounds.min.z;
            const frontBand = (bounds.max.z - bounds.min.z) * 0.25;
            const cap = front !== 0 && normal.z * front > 0.2 && (edge - z) * front <= frontBand + 0.0015;
            (cap ? lens : housing).push(...triangle);
        }
        if (lens.length === 0) continue;
        const portion = (selected) => {
            const copy = geometry.clone();
            copy.setIndex(selected);
            copy.clearGroups();
            const result = copy.toNonIndexed();
            copy.dispose();
            return result;
        };
        const face = new THREE.Mesh(portion(lens), mesh.material);
        face.name = `${mesh.name}.lens`;
        face.userData = { ...mesh.userData, lamp_lens: true };
        face.matrixAutoUpdate = false;
        face.matrix.copy(mesh.matrix);
        mesh.parent.add(face);
        mesh.geometry = portion(housing);
        geometry.dispose();
    }
    return object;
}

/**
 * @param {object} manifest
 * @return {boolean} whether the model gives its pieces materials and finishes of their own (schema 1.1.0 and later)
 */
export function hasPieceMaterials(manifest) {
    return typeof manifest.schema_version === 'string' && manifest.schema_version !== '1.0.0';
}

/**
 * Joins the meshes of one shape that share a material and the same marks (lens, still) into one mesh each, in the order
 * their first piece stands in the generator.
 * @param {THREE.Object3D} object what buildGeneratorObject() returned; its geometries are freed
 * @return {THREE.Group} in the frame of the part, under the name of the object
 */
export function mergePieces(object) {
    const holder = new THREE.Group();
    holder.add(object);
    holder.updateMatrixWorld(true);
    const groups = new Map();
    object.traverse((node) => {
        if (!node.isMesh) return;
        const marks = ['own_material', 'lamp_lens', 'still'].filter((mark) => node.userData[mark] === true);
        const key = `${node.material.uuid}|${marks.join('|')}`;
        if (!groups.has(key)) groups.set(key, { material: node.material, marks, geometries: [] });
        groups.get(key).geometries.push(wholeNormals(moveGeometry(node.geometry, node.matrixWorld)));
    });
    const merged = new THREE.Group();
    merged.name = object.name;
    for (const { material, marks, geometries } of groups.values()) {
        const mesh = new THREE.Mesh(mergeGeometries(geometries, { uv: true }), material);
        mesh.name = `${object.name}.${merged.children.length + 1}`;
        for (const mark of marks) mesh.userData[mark] = true;
        merged.add(mesh);
        for (const geometry of geometries) geometry.dispose();
    }
    return merged;
}

/** @var {string} the code of a part whose mesh cannot be built from its generator */
export const MESH_UNBUILDABLE = 'model.mesh_unbuildable';

/** @var {number} */
const FAULT_CACHE_MAX = 4096;

/** @var {Map<string, string|null>} why a generator cannot be built, by its JSON: building is deterministic */
const faults = new Map();

/** @var {THREE.MeshStandardMaterial} */
const probeMaterial = new THREE.MeshStandardMaterial();

/**
 * Builds a generator once to learn whether the builder can make its meshes.
 * @param {object} generator
 * @return {string|null} the reason it cannot be built, null when it can
 */
export function generatorFault(generator) {
    const key = JSON.stringify(generator);
    if (faults.has(key)) return faults.get(key);
    let fault = null;
    try {
        const object = buildGeneratorObject(generator, probeMaterial, { name: 'generator' });
        fault = meshFault(object);
        object.traverse((node) => { if (node.isMesh) node.geometry.dispose(); });
    } catch (error) {
        fault = error.message;
    }
    if (faults.size >= FAULT_CACHE_MAX) faults.clear();
    faults.set(key, fault);
    return fault;
}

/**
 * @param {object} part
 * @param {number} index of the part in manifest.parts
 * @param {string|null} stateId null for the generator of the part, else the variant
 * @param {string} reason
 * @return {{code:string, path:string, message:string, part_id:string, document:string}}
 */
function unbuildable(part, index, stateId, reason) {
    const path = stateId === null ? `/parts/${index}/generator` : `/parts/${index}/variants/${stateId}/generator`;
    const what = stateId === null ? `part ${part.part_id}` : `biến thể ${stateId} của part ${part.part_id}`;
    return problem(MESH_UNBUILDABLE, path, `không dựng được hình của ${what}: ${reason}`, { part_id: part.part_id, document: 'model' });
}

/**
 * Every part of the model whose mesh the builder cannot make, its variants included. Nothing is kept of what is built.
 * @param {object} manifest Moto3DModel that passed validateModel
 * @return {Array<{code:string, path:string, message:string, part_id:string, document:string}>}
 */
export function meshProblems(manifest) {
    const out = [];
    (Array.isArray(manifest && manifest.parts) ? manifest.parts : []).forEach((part, index) => {
        if (!part || part.present === false || !part.generator) return;
        const fault = generatorFault(part.generator);
        if (fault) out.push(unbuildable(part, index, null, fault));
        for (const variant of part.variants || []) {
            const variantFault = variant.generator ? generatorFault(variant.generator) : null;
            if (variantFault) out.push(unbuildable(part, index, variant.state_id, variantFault));
        }
    });
    return out;
}

/**
 * The gate before anything is built for a preview, an export or a GLB: the problems of the runtime contract (model,
 * then plan), else the parts of the model whose mesh cannot be built. An empty list means the scene can be built whole.
 * @param {object} model Moto3DModel manifest
 * @param {object|null} plan Moto3DShotPlan, null for the model alone
 * @param {{catalog?:object|null, catalogSha256?:string|null}} options
 * @return {Array<{code:string, path:string, message:string, document:string}>}
 */
export function inputProblems(model, plan, options = {}) {
    const inModel = validateInput(model, null, options);
    if (inModel.length > 0) return inModel;
    const unbuilt = meshProblems(model);
    if (unbuilt.length > 0 || plan === null || plan === undefined) return unbuilt;
    return validateInput(model, plan, options);
}

/**
 * @param {{color:string, roughness:number, metalness:number, label?:string}|null} spec
 * @param {string} name
 * @return {THREE.MeshStandardMaterial}
 */
export function clayMaterial(spec, name) {
    const material = new THREE.MeshStandardMaterial({
        color: new THREE.Color(spec && spec.color ? spec.color : '#b9bec4'),
        roughness: spec && typeof spec.roughness === 'number' ? spec.roughness : 0.6,
        metalness: spec && typeof spec.metalness === 'number' ? Math.min(spec.metalness, 0.85) : 0.1,
        side: THREE.DoubleSide,
    });
    material.name = (spec && spec.label) || name;
    return material;
}

/**
 * @param {THREE.Object3D} object
 * @param {string} partId
 * @return {void}
 */
function tagMeshes(object, partId) {
    object.traverse((node) => {
        node.userData.part_id = partId;
        if (node.isMesh) {
            node.castShadow = true;
            node.receiveShadow = true;
        }
    });
}

/**
 * @param {object} manifest Moto3DModel
 * @param {{stateId?:string|null}} options
 * @return {{root:THREE.Group, parts:Map<string, THREE.Group>, joints:Map<string, object>, anchors:Map<string, object>, wheels:Array<object>, steering:object|null, errors:Array<{code:string, path:string, message:string, part_id:string, document:string}>, xAnchorMm:number, setVariant:function(string, string|null):void, holdStill:function(string, number[]|null):void, setPartVisible:function(string, boolean):void, setLit:function(string, boolean):void, isLit:function(string):boolean, partInfo:function(string):object|null, highlight:function(string|null):void, dispose:function():void}} errors = the parts whose mesh could not be built (`model.mesh_unbuildable`); a caller that draws or exports the model refuses it while the list is not empty
 */
export function buildModel(manifest, options = {}) {
    const root = new THREE.Group();
    root.name = 'vehicle';
    root.userData = { format: manifest.format, revision: manifest.revision, project_id: manifest.project_id };
    const parts = new Map();
    const joints = new Map();
    const anchors = new Map();
    const errors = [];
    const variantObjects = new Map();
    const userHidden = new Set();
    const anchorMm = manifest.coordinate ? manifest.coordinate.x_anchor_mm : 0;
    const definitions = new Map();
    const rich = hasPieceMaterials(manifest);
    const shared = new Map();
    /**
     * The material a 1.1.0 model names, one for every piece that names the same.
     * @param {object} spec
     * @param {string} name
     * @return {THREE.Material}
     */
    const finished = (spec, name) => {
        const key = JSON.stringify(spec);
        if (!shared.has(key)) shared.set(key, finishMaterial(spec, name));
        return shared.get(key);
    };
    const materialFor = (spec, name) => (rich && spec ? finished(spec, name) : clayMaterial(spec, name));
    /**
     * @param {object} generator
     * @param {THREE.Material} material
     * @param {string} name
     * @return {THREE.Object3D}
     */
    const built = (generator, material, name) => {
        const object = buildGeneratorObject(generator, material, rich ? { name, textured: true, materialOf: (spec) => finished(spec, name) } : { name });
        const fault = meshFault(object);
        if (fault) throw new Error(fault);
        return rich ? mergePieces(object) : object;
    };
    for (const [index, part] of (manifest.parts || []).entries()) {
        if (part.present === false || !part.generator) continue;
        definitions.set(part.part_id, part);
        const group = new THREE.Group();
        group.name = part.part_id;
        group.userData = { part_id: part.part_id, kind: part.kind, name: part.name, design_parent: part.design_parent ?? null };
        applyTransform(group, part.transform);
        const material = materialFor(part.material, part.part_id);
        const objects = new Map();
        try {
            const object = splitLampLens(built(part.generator, material, `${part.part_id}.default`), part);
            tagMeshes(object, part.part_id);
            group.add(object);
            objects.set('', object);
        } catch (error) {
            errors.push(unbuildable(part, index, null, error.message));
        }
        for (const variant of part.variants || []) {
            const variantMaterial = variant.material ? materialFor(variant.material, `${part.part_id}.${variant.state_id}`) : material;
            let object = null;
            try {
                if (variant.generator) {
                    object = splitLampLens(built(variant.generator, variantMaterial, `${part.part_id}.${variant.state_id}`), part);
                } else if (objects.has('')) {
                    object = objects.get('').clone(true);
                    object.name = `${part.part_id}.${variant.state_id}`;
                    if (variant.material) object.traverse((node) => { if (node.isMesh) node.material = variantMaterial; });
                }
            } catch (error) {
                errors.push(unbuildable(part, index, variant.state_id, error.message));
            }
            if (object) {
                tagMeshes(object, part.part_id);
                object.visible = false;
                object.userData.variant_visible = variant.visible !== false;
                group.add(object);
                objects.set(variant.state_id, object);
            }
        }
        variantObjects.set(part.part_id, objects);
        root.add(group);
        parts.set(part.part_id, group);
        for (const joint of part.joints || []) joints.set(`${part.part_id}.${joint.id}`, { part_id: part.part_id, joint });
        for (const anchor of part.anchors || []) anchors.set(`${part.part_id}.${anchor.id}`, { part_id: part.part_id, anchor });
    }
    /**
     * @param {string} partId
     * @param {string|null} stateId
     * @return {void}
     */
    const setVariant = (partId, stateId) => {
        const objects = variantObjects.get(partId);
        if (!objects) return;
        const key = stateId && objects.has(stateId) ? stateId : '';
        for (const [id, object] of objects) object.visible = id === key && (id === '' || object.userData.variant_visible !== false);
    };
    if (options.stateId) for (const id of parts.keys()) setVariant(id, options.stateId);
    const stillMeshes = new Map();
    for (const [id, group] of parts) {
        const meshes = [];
        group.traverse((node) => { if (node.isMesh && node.userData.still === true) meshes.push(node); });
        if (meshes.length > 0) stillMeshes.set(id, meshes);
    }
    /**
     * Keeps the pieces marked `still` where they are while their part turns with a wheel.
     * @param {string} partId
     * @param {number[]|null} matrix what undoes the turn in the frame of the part, null when it does not turn
     * @return {void}
     */
    const holdStill = (partId, matrix) => {
        for (const mesh of stillMeshes.get(partId) || []) {
            mesh.matrixAutoUpdate = false;
            if (matrix) mesh.matrix.fromArray(matrix); else mesh.matrix.identity();
            mesh.matrixWorldNeedsUpdate = true;
        }
    };
    /**
     * @param {string} partId
     * @param {boolean} on
     * @return {void}
     */
    const setPartVisible = (partId, on) => {
        const group = parts.get(partId);
        if (!group) return;
        if (on) userHidden.delete(partId); else userHidden.add(partId);
        group.traverse((node) => { if (node.isMesh) node.layers.set(on ? 0 : 31); });
    };
    let highlighted = null;
    const litParts = new Set();
    const litMaterials = new Map();
    /**
     * The emissive twin of a material: the part glows in its own colour, so a lamp that is on reads in every frame.
     * @param {THREE.Material} material
     * @return {THREE.Material}
     */
    const litMaterial = (material) => {
        if (!litMaterials.has(material)) {
            const lit = material.clone();
            lit.name = `${material.name}.lit`;
            lit.emissive = material.color.clone();
            lit.emissiveIntensity = LIT_INTENSITY;
            litMaterials.set(material, lit);
        }
        return litMaterials.get(material);
    };
    /**
     * Draws a part as a light that is on (emissive material) or off (its own material).
     * @param {string} partId
     * @param {boolean} on
     * @return {void}
     */
    const setLit = (partId, on) => {
        const group = parts.get(partId);
        if (!group || litParts.has(partId) === on) return;
        const selected = highlighted === partId;
        if (selected) highlight(null);
        if (on) litParts.add(partId); else litParts.delete(partId);
        group.traverse((node) => {
            if (!node.isMesh) return;
            if (LAMP_KINDS.includes(group.userData.kind) && node.userData.lamp_lens !== true) return;
            if (on) {
                node.userData.unlitMaterial = node.material;
                node.material = litMaterial(node.material);
            } else if (node.userData.unlitMaterial) {
                node.material = node.userData.unlitMaterial;
                delete node.userData.unlitMaterial;
            }
        });
        if (selected) highlight(partId);
    };
    /**
     * @param {string|null} partId
     * @return {void}
     */
    const highlight = (partId) => {
        const apply = (id, on) => {
            const group = parts.get(id);
            if (!group) return;
            group.traverse((node) => {
                if (!node.isMesh) return;
                if (on) {
                    if (!node.userData.baseMaterial) node.userData.baseMaterial = node.material;
                    const material = node.userData.baseMaterial.clone();
                    material.emissive = new THREE.Color('#ff8a00');
                    material.emissiveIntensity = 0.45;
                    node.material = material;
                } else if (node.userData.baseMaterial) {
                    node.material.dispose();
                    node.material = node.userData.baseMaterial;
                    delete node.userData.baseMaterial;
                }
            });
        };
        if (highlighted) apply(highlighted, false);
        highlighted = partId && parts.has(partId) ? partId : null;
        if (highlighted) apply(highlighted, true);
    };
    /**
     * @param {string} partId
     * @return {object|null}
     */
    const partInfo = (partId) => {
        const part = definitions.get(partId);
        const group = parts.get(partId);
        if (!part || !group) return null;
        group.updateWorldMatrix(true, true);
        const box = new THREE.Box3();
        for (const child of group.children) if (child.visible) box.expandByObject(child);
        return {
            part_id: part.part_id,
            name: part.name,
            kind: part.kind,
            design_parent: part.design_parent ?? null,
            extent_mm: part.extent_mm || null,
            extent_m: part.extent_mm ? extentToThreeBox(part.extent_mm, anchorMm) : null,
            built_box_m: box.isEmpty() ? null : { min: box.min.toArray(), max: box.max.toArray(), size: box.getSize(new THREE.Vector3()).toArray() },
            generator: part.generator.type,
            anchors: part.anchors || [],
            joints: part.joints || [],
            variants: (part.variants || []).map((v) => v.state_id),
            provenance: part.provenance || [],
            hidden: userHidden.has(partId),
        };
    };
    /**
     * @return {void}
     */
    const dispose = () => {
        root.traverse((node) => {
            if (node.isMesh) {
                node.geometry.dispose();
                const materials = Array.isArray(node.material) ? node.material : [node.material];
                for (const material of materials) material.dispose();
            }
        });
        for (const [material, lit] of litMaterials) {
            material.dispose();
            lit.dispose();
        }
        litMaterials.clear();
    };
    return {
        root,
        parts,
        joints,
        anchors,
        wheels: (manifest.vehicle && manifest.vehicle.wheels) || [],
        steering: (manifest.vehicle && manifest.vehicle.steering) || null,
        errors,
        xAnchorMm: anchorMm,
        setVariant,
        holdStill,
        setPartVisible,
        setLit,
        isLit: (partId) => litParts.has(partId),
        partInfo,
        highlight,
        dispose,
    };
}

/** @var {WeakMap<object, Map<string, Map<string, Array<{geometry:THREE.BufferGeometry, matrix:THREE.Matrix4, inverse:THREE.Matrix4, min:number[], max:number[], lens:boolean}>>>>} the meshes of the parts of a manifest, by manifest */
const PART_MESHES = new WeakMap();

/**
 * The meshes of each part of a model as buildModel() builds them, in the frame of the vehicle at rest (the frame the
 * extent of a part is given in): by Part ID, then by state ('' the default object, else the state_id of a variant), each
 * mesh with its geometry, its rest matrix (vehicle space from its own frame), the inverse, its box in vehicle space,
 * and whether it is a lens face of a lamp (`lens`: userData.lamp_lens of splitLampLens()). Lines, points, sprites and
 * see-through meshes (opacity below 0.5) are left out, as the ID pass of render-passes.js draws nothing for them. A
 * manifest is built once; its geometries are kept for the measures that read them (camera-check.js).
 * @param {object} manifest Moto3DModel
 * @return {Map<string, Map<string, Array<{geometry:THREE.BufferGeometry, matrix:THREE.Matrix4, inverse:THREE.Matrix4, min:number[], max:number[], lens:boolean}>>>}
 */
export function partMeshes(manifest) {
    if (PART_MESHES.has(manifest)) return PART_MESHES.get(manifest);
    const built = buildModel(manifest);
    const out = new Map();
    for (const [partId, group] of built.parts) {
        const states = ['', ...(((manifest.parts || []).find((part) => part.part_id === partId) || {}).variants || []).map((variant) => variant.state_id)];
        const byState = new Map();
        for (const state of states) {
            built.setVariant(partId, state || null);
            built.root.updateMatrixWorld(true);
            const meshes = [];
            group.traverse((node) => {
                if (!node.isMesh || !node.geometry || !node.geometry.attributes.position) return;
                for (let at = node; at && at !== group; at = at.parent) if (at.visible === false) return;
                const materials = Array.isArray(node.material) ? node.material : [node.material];
                if (materials.some((material) => material && material.transparent && material.opacity < 0.5)) return;
                if (!node.geometry.boundingBox) node.geometry.computeBoundingBox();
                const box = node.geometry.boundingBox.clone().applyMatrix4(node.matrixWorld);
                if (box.isEmpty()) return;
                meshes.push({ geometry: node.geometry, matrix: node.matrixWorld.clone(), inverse: node.matrixWorld.clone().invert(), min: box.min.toArray(), max: box.max.toArray(), lens: node.userData.lamp_lens === true });
            });
            byState.set(state, meshes);
        }
        built.setVariant(partId, null);
        out.set(partId, byState);
    }
    PART_MESHES.set(manifest, out);
    return out;
}
