import * as THREE from '../../vendor/three/three.module.js';
import { tubeGeometry } from './generators.js';

/**
 * Props of the 3D execution and the moving parts of set components, built from the prop catalogue
 * (`resources/ai/moto/3d/Moto3DPropCatalog-1.0.0.json`, format `moto-3d-prop-catalog-v1`): every prop only from its parts
 * (box, cylinder, sphere, tube), no file and no image. Prop frame: metres, +Y up as it lies at rest, the origin its catalogue
 * entry names. A joint is an outer group at its pivot holding an inner group at minus the pivot, so `set(value)` replaces the
 * pose (a turn about the axis or a move along it) and never adds to the last one; a child joint sits inside the inner group of
 * its parent. Points are empty objects named `point:<name>` that ride on their joint; `propPointPositions` and
 * `componentPointPositions` give the same positions without Three.js, with the arithmetic of `App\Video\Moto3D\Moto3DPropCatalog`.
 */

/** @var {string[]} the kinds of an interaction point */
export const POINT_KINDS = Object.freeze(['grip', 'mount', 'support', 'pivot', 'contact', 'socket', 'tool_tip', 'surface', 'seat', 'foot_rest']);

/** @var {string[]} the shapes a part of a prop is built of */
export const PART_SHAPES = Object.freeze(['box', 'cylinder', 'sphere', 'tube']);

/** @var {{color:string, roughness:number, metalness:number}} the material of a part whose material the catalogue does not hold */
const NEUTRAL = Object.freeze({ color: '#9a9893', roughness: 0.7, metalness: 0.1 });

/**
 * Sine and cosine of degrees, exact on multiples of 90 (as Moto3DCoordinates::sinCosDeg).
 * @param {number} degrees
 * @return {{sin:number, cos:number}}
 */
function sinCosDeg(degrees) {
    const n = ((degrees % 360) + 360) % 360;
    if (n === 0) return { sin: 0, cos: 1 };
    if (n === 90) return { sin: 1, cos: 0 };
    if (n === 180) return { sin: 0, cos: -1 };
    if (n === 270) return { sin: -1, cos: 0 };
    const radians = (degrees * Math.PI) / 180;
    return { sin: Math.sin(radians), cos: Math.cos(radians) };
}

/**
 * @param {number[]} vector
 * @return {number[]}
 */
function unit(vector) {
    const length = Math.hypot(vector[0], vector[1], vector[2]);
    return [vector[0] / length, vector[1] / length, vector[2] / length];
}

/**
 * Rodrigues turn of a vector about a unit axis (right hand).
 * @param {number[]} vector
 * @param {number[]} axis unit
 * @param {number} degrees
 * @return {number[]}
 */
function rotate(vector, axis, degrees) {
    const { sin, cos } = sinCosDeg(degrees);
    const dot = axis[0] * vector[0] + axis[1] * vector[1] + axis[2] * vector[2];
    const cross = [axis[1] * vector[2] - axis[2] * vector[1], axis[2] * vector[0] - axis[0] * vector[2], axis[0] * vector[1] - axis[1] * vector[0]];
    return [0, 1, 2].map((i) => vector[i] * cos + cross[i] * sin + axis[i] * dot * (1 - cos));
}

/**
 * @param {number|null|undefined} value
 * @param {{default:number}} joint
 * @return {number} the value as given (a value outside the range is drawn as given; the joint_limit check reports it), the default when none is given
 */
function jointValue(value, joint) {
    return typeof value === 'number' && Number.isFinite(value) ? value : joint.default;
}

/**
 * @param {{range:number[]|null}} joint
 * @param {number} value
 * @return {boolean} whether the value lies inside the range of the joint (a joint without range takes any value)
 */
export function jointInRange(joint, value) {
    return !joint.range || (value >= joint.range[0] && value <= joint.range[1]);
}

/**
 * @param {number[]} position the point before its joints
 * @param {object} point catalogue point
 * @param {Object<string, {joint:object, pivot:number[]}>} resolved joints with their pivots in the frame
 * @param {Object<string, number>} values
 * @return {{position:number[], normal:number[]|null, kind:string, grip:string|null}}
 */
function resolvePoint(position, point, resolved, values) {
    let p = [...position];
    let normal = point.normal ? [...point.normal] : null;
    let name = point.joint || null;
    while (name) {
        const { joint, pivot } = resolved[name];
        const value = typeof values[name] === 'number' ? values[name] : joint.default;
        const axis = unit(joint.axis);
        if (joint.type === 'prismatic') {
            p = [p[0] + axis[0] * value, p[1] + axis[1] * value, p[2] + axis[2] * value];
        } else {
            const turned = rotate([p[0] - pivot[0], p[1] - pivot[1], p[2] - pivot[2]], axis, value);
            p = [turned[0] + pivot[0], turned[1] + pivot[1], turned[2] + pivot[2]];
            if (normal) normal = rotate(normal, axis, value);
        }
        name = joint.parent || null;
    }
    return { position: p.map((v) => v + 0), normal: normal ? normal.map((v) => v + 0) : null, kind: point.kind, grip: point.grip ?? null };
}

/**
 * @param {object} owner a prop or component entry
 * @param {Object<string, number>} values
 */
function assertJointNames(owner, values) {
    for (const name of Object.keys(values || {})) {
        if (!owner.joints || !owner.joints[name]) throw new Error(`không có khớp ${name} trong mục thư viện đạo cụ này`);
    }
}

/**
 * @param {object} propDef a prop of the catalogue
 * @param {number} scale
 */
function assertScale(propDef, scale) {
    const range = propDef.scale || null;
    if (range === null ? Math.abs(scale - 1) > 1e-12 : !(scale >= range.min && scale <= range.max)) {
        throw new Error(`đạo cụ không nhận scale ${scale}`);
    }
}

/**
 * Every point of a prop in its own frame at a scale and joint values (a joint not given stands at its default).
 * @param {object} propDef a prop of the catalogue
 * @param {{scale?:number, joints?:Object<string, number>}} options
 * @return {Object<string, {position:number[], normal:number[]|null, kind:string, grip:string|null}>}
 */
export function propPointPositions(propDef, options = {}) {
    const scale = options.scale ?? 1;
    const values = options.joints || {};
    assertScale(propDef, scale);
    assertJointNames(propDef, values);
    const resolved = {};
    for (const [name, joint] of Object.entries(propDef.joints || {})) resolved[name] = { joint, pivot: joint.pivot.map((v) => v * scale) };
    const points = {};
    for (const [name, point] of Object.entries(propDef.points || {})) points[name] = resolvePoint(point.position.map((v) => v * scale), point, resolved, values);
    return points;
}

/**
 * @param {number[]} at fractions of the size
 * @param {number[]} offset metres
 * @param {number[]} size [along X, height, along Z]
 * @return {number[]}
 */
function atSize(at, offset, size) {
    return [at[0] * size[0] + offset[0], at[1] * size[1] + offset[1], at[2] * size[2] + offset[2]];
}

/**
 * Every point of an environment component type in the component frame (the centre of its footprint on the floor, +Z its front,
 * before heading_deg) for a component of that size.
 * @param {object} componentDef `propCatalog.components[type]`
 * @param {number[]} size the size of the component
 * @param {{joints?:Object<string, number>}} options
 * @return {Object<string, {position:number[], normal:number[]|null, kind:string, grip:string|null}>}
 */
export function componentPointPositions(componentDef, size, options = {}) {
    const values = options.joints || {};
    assertJointNames(componentDef, values);
    const resolved = {};
    for (const [name, joint] of Object.entries(componentDef.joints || {})) resolved[name] = { joint, pivot: atSize(joint.pivot_at, joint.pivot_offset_m, size) };
    const points = {};
    for (const [name, point] of Object.entries(componentDef.points || {})) points[name] = resolvePoint(atSize(point.at, point.offset_m, size), point, resolved, values);
    return points;
}

/**
 * @param {Object<string, object>} joints
 * @return {string[]} the joint names with every parent before its children, in the order of the catalogue otherwise
 */
function jointOrder(joints) {
    const depth = (name, seen = new Set()) => {
        const parent = joints[name].parent;
        if (!parent || seen.has(name)) return 0;
        seen.add(name);
        return 1 + depth(parent, seen);
    };
    const names = Object.keys(joints);
    return names.map((name, index) => ({ name, index, depth: depth(name) })).sort((a, b) => a.depth - b.depth || a.index - b.index).map((row) => row.name);
}

/**
 * A joint as two groups: the outer one at the pivot (it turns or moves), the inner one at minus the pivot (it holds the parts).
 * @param {string} name
 * @param {object} joint catalogue joint
 * @param {number[]} pivot in the frame the joint lives in
 * @param {number} unitScale the scale of the frame the joint lives in: a prismatic value in metres moves value / unitScale there
 * @param {function(number):void|null} follow what else moves with the joint (a builder detail), called with the applied value
 * @return {{outer:THREE.Group, inner:THREE.Group, handle:{type:string, unit:string, range:number[]|null, states:object|null, set:function(number):number, get:function():number}}}
 */
function jointGroups(name, joint, pivot, unitScale = 1, follow = null) {
    const outer = new THREE.Group();
    outer.name = `joint:${name}`;
    outer.position.set(pivot[0], pivot[1], pivot[2]);
    const inner = new THREE.Group();
    inner.position.set(-pivot[0], -pivot[1], -pivot[2]);
    outer.add(inner);
    const axis = new THREE.Vector3(...unit(joint.axis));
    let current = jointValue(null, joint);
    const handle = {
        type: joint.type,
        unit: joint.unit,
        axis: axis.toArray(),
        pivot: [...pivot],
        unitScale,
        range: joint.range || null,
        states: joint.states || null,
        set(value) {
            current = jointValue(value, joint);
            if (joint.type === 'prismatic') {
                outer.quaternion.identity();
                outer.position.set(pivot[0] + (axis.x * current) / unitScale, pivot[1] + (axis.y * current) / unitScale, pivot[2] + (axis.z * current) / unitScale);
            } else {
                outer.position.set(pivot[0], pivot[1], pivot[2]);
                outer.quaternion.setFromAxisAngle(axis, (current * Math.PI) / 180);
            }
            if (follow) follow(current);
            return current;
        },
        get() {
            return current;
        },
    };
    handle.set(current);
    return { outer, inner, handle };
}

/**
 * @param {object} part catalogue part
 * @return {THREE.BufferGeometry}
 */
function partGeometry(part) {
    switch (part.shape) {
        case 'box': {
            const [nx, ny, nz] = part.segments || [1, 1, 1];
            return new THREE.BoxGeometry(part.size[0], part.size[1], part.size[2], nx, ny, nz);
        }
        case 'cylinder': {
            const geometry = new THREE.CylinderGeometry(part.radius_top ?? part.radius, part.radius, part.length, part.radial_segments ?? 16, part.length_segments ?? 1, false);
            if (part.axis === 'x') geometry.rotateZ(-Math.PI / 2);
            if (part.axis === 'z') geometry.rotateX(Math.PI / 2);
            return geometry;
        }
        case 'sphere': {
            const rad = (deg) => (deg * Math.PI) / 180;
            const geometry = new THREE.SphereGeometry(part.radius, part.width_segments ?? 24, part.height_segments ?? 16, rad(part.phi_start ?? 0), rad(part.phi_length ?? 360), rad(part.theta_start ?? 0), rad(part.theta_length ?? 180));
            if (part.scale) geometry.scale(part.scale[0], part.scale[1], part.scale[2]);
            return geometry;
        }
        case 'tube':
            return tubeGeometry({ path: part.path, radius_m: part.radius, radial_segments: part.radial_segments ?? 8 });
        default:
            throw new Error(`phần ${part.name} có hình ${JSON.stringify(part.shape)} không thuộc ${PART_SHAPES.join(', ')}`);
    }
}

/**
 * @param {object|undefined} spec catalogue material
 * @return {THREE.MeshStandardMaterial}
 */
function partMaterial(spec) {
    const m = spec || NEUTRAL;
    return new THREE.MeshStandardMaterial({ color: new THREE.Color(m.color), roughness: m.roughness, metalness: m.metalness, side: THREE.DoubleSide });
}

/**
 * @param {string} name
 * @param {object} point catalogue point
 * @param {number[]} position
 * @return {THREE.Object3D}
 */
function pointObject(name, point, position) {
    const object = new THREE.Object3D();
    object.name = `point:${name}`;
    object.position.set(position[0], position[1], position[2]);
    object.userData = { point: name, kind: point.kind, grip: point.grip ?? null, normal: point.normal ? [...point.normal] : null, area: point.area || null };
    return object;
}

/**
 * One prop from its catalogue entry. The root is where an execution resource places it (position and rotation in the frame of
 * its parent); inside it the body carries the scale.
 * @param {object} propDef a prop of the catalogue
 * @param {{scale?:number, materials?:Object<string, object>|null, id?:string}} options materials = `propCatalog.materials`
 * @return {{root:THREE.Group, points:Map<string, THREE.Object3D>, joints:Map<string, {type:string, unit:string, range:number[]|null, states:object|null, set:function(number):number, get:function():number}>, deformable:string|null, deformTarget:THREE.Mesh|null, restGeometry:THREE.BufferGeometry|null, dispose:function():void}}
 */
export function buildProp(propDef, options = {}) {
    const scale = options.scale ?? 1;
    assertScale(propDef, scale);
    const materials = options.materials || {};
    const root = new THREE.Group();
    root.name = options.id ? `prop:${options.id}` : 'prop';
    const body = new THREE.Group();
    body.name = 'body';
    body.scale.setScalar(scale);
    root.add(body);
    const joints = new Map();
    const inners = new Map();
    const defs = propDef.joints || {};
    for (const name of jointOrder(defs)) {
        const joint = defs[name];
        const { outer, inner, handle } = jointGroups(name, joint, joint.pivot, scale);
        (joint.parent ? inners.get(joint.parent) : body).add(outer);
        inners.set(name, inner);
        joints.set(name, handle);
    }
    const holder = (jointName) => {
        if (!jointName) return body;
        const inner = inners.get(jointName);
        if (!inner) throw new Error(`không có khớp ${jointName} trong đạo cụ`);
        return inner;
    };
    let deformTarget = null;
    for (const part of propDef.parts || []) {
        const mesh = new THREE.Mesh(partGeometry(part), partMaterial(materials[part.material]));
        mesh.name = `part:${part.name}`;
        mesh.position.set(part.position[0], part.position[1], part.position[2]);
        const r = part.rotation_deg || [0, 0, 0];
        mesh.rotation.set((r[0] * Math.PI) / 180, (r[1] * Math.PI) / 180, (r[2] * Math.PI) / 180, 'XYZ');
        mesh.castShadow = true;
        mesh.receiveShadow = true;
        if (propDef.deformable && propDef.deformable.part === part.name) {
            mesh.userData.deformable = propDef.deformable.kind;
            deformTarget = mesh;
        }
        holder(part.joint).add(mesh);
    }
    const points = new Map();
    for (const [name, point] of Object.entries(propDef.points || {})) {
        const object = pointObject(name, point, point.position);
        holder(point.joint).add(object);
        points.set(name, object);
    }
    return {
        root,
        points,
        joints,
        deformable: propDef.deformable ? propDef.deformable.kind : null,
        deformTarget,
        restGeometry: deformTarget ? deformTarget.geometry : null,
        dispose() {
            root.traverse((node) => {
                if (node.isMesh) {
                    node.geometry.dispose();
                    node.material.dispose();
                }
            });
        },
    };
}

/**
 * Every prop an execution uses, by its tool id, from `execution.resources` and the prop catalogue. The root of each is named
 * `tool:<id>` and carries the position and rotation the resource gives in the frame of `parent_at_start`; attaching it to that
 * parent is the runtime's work.
 * @param {Array<{id:string, prop_id:string, parent_at_start:string, position:number[], rotation_deg:number[], scale?:number}>} resources
 * @param {{props:Object<string, object>, materials?:Object<string, object>}} propCatalog
 * @return {Map<string, ReturnType<typeof buildProp>>}
 */
export function buildProps(resources, propCatalog) {
    const built = new Map();
    for (const resource of resources || []) {
        const def = propCatalog && propCatalog.props ? propCatalog.props[resource.prop_id] : null;
        if (!def) throw new Error(`thư viện đạo cụ 3D không có đạo cụ ${JSON.stringify(resource.prop_id)} (${resource.id})`);
        if (built.has(resource.id)) throw new Error(`đạo cụ ${resource.id} có hai lần trong resources`);
        const prop = buildProp(def, { scale: resource.scale ?? 1, materials: propCatalog.materials || {}, id: resource.prop_id });
        prop.root.name = resource.id;
        const p = resource.position || [0, 0, 0];
        const r = resource.rotation_deg || [0, 0, 0];
        prop.root.position.set(p[0], p[1], p[2]);
        prop.root.rotation.set((r[0] * Math.PI) / 180, (r[1] * Math.PI) / 180, (r[2] * Math.PI) / 180, 'XYZ');
        prop.root.userData = { tool_id: resource.id, prop_id: resource.prop_id, parent_at_start: resource.parent_at_start ?? null };
        built.set(resource.id, prop);
    }
    return built;
}

/**
 * The joints of a component type for one component: a joint that takes its default from a param of the component
 * (default_param: the opening a set gives a door) stands there with no mechanism, every other joint at its catalogue
 * default. The catalogue requires that default to be the default of the param (Moto3DPropCatalog::problems), so a
 * component that leaves the param out stands where the catalogue says.
 * @param {object} componentDef `propCatalog.components[type]`
 * @param {{params?:object}} spec the component of the environment instance
 * @return {Object<string, object>} the catalogue joints, each with the default of this component
 */
export function componentJoints(componentDef, spec) {
    const out = {};
    for (const [name, joint] of Object.entries(componentDef.joints || {})) {
        const params = spec && spec.params && typeof spec.params === 'object' ? spec.params : {};
        const value = typeof joint.default_param === 'string' ? Number(params[joint.default_param]) : NaN;
        out[name] = Number.isFinite(value) && params[joint.default_param] !== null ? { ...joint, default: value } : joint;
    }
    return out;
}

/**
 * Gives a built set component the joints and points of its type: every joint wraps the node of the component it names (the
 * builder made it) and stands at the default componentJoints gives this component, every point is an empty object at its
 * place in the component frame, riding on its joint.
 * @param {THREE.Object3D} object the component group (component frame)
 * @param {{size:number[]}} spec the component of the environment instance
 * @param {object} componentDef `propCatalog.components[type]`
 * @param {Object<string, function(number):void>} follow what else a joint moves, by joint name (a builder detail)
 * @return {{joints:Map<string, object>, points:Map<string, THREE.Object3D>, errors:string[]}}
 */
export function attachComponentMechanism(object, spec, componentDef, follow = {}) {
    const joints = new Map();
    const inners = new Map();
    const errors = [];
    const defs = componentJoints(componentDef, spec);
    for (const name of jointOrder(defs)) {
        const joint = defs[name];
        const node = object.getObjectByName(joint.node);
        const pivot = atSize(joint.pivot_at, joint.pivot_offset_m, spec.size);
        const { outer, inner, handle } = jointGroups(name, joint, pivot, 1, follow[name] || null);
        const host = joint.parent ? inners.get(joint.parent) : object;
        if (node) {
            node.parent.remove(node);
            inner.add(node);
        } else {
            errors.push(`thành phần không có node ${joint.node} cho khớp ${name}`);
        }
        host.add(outer);
        inners.set(name, inner);
        joints.set(name, handle);
    }
    const points = new Map();
    for (const [name, point] of Object.entries(componentDef.points || {})) {
        const p = pointObject(name, point, atSize(point.at, point.offset_m, spec.size));
        (point.joint ? inners.get(point.joint) : object).add(p);
        points.set(name, p);
    }
    return { joints, points, errors };
}
