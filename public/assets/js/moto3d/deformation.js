import * as THREE from '../../vendor/three/three.module.js';
import { clamp } from './interpolation.js';

/**
 * Continuous deformation of a prop or a part by a progress 0..1 (`execution.deformations`, CONTRACT §3), never by the
 * blank / being_made / finished variants. Every value is a pure function of (kind, params, progress, rest point): the
 * geometry is always rebuilt from the rest positions kept at build time, so setting 0.8 after 0.3 after 0.9 gives the
 * same vertices as setting 0.8 once — nothing accumulates while a preview is scrubbed.
 * tube_bend {bend_start_m, radius_m, angle_deg, plane_normal}: in the frame of the target the tube runs along its local
 * +X from its start (x = 0). At progress p the section past x = bend_start_m is bent by p·angle_deg about an axis along
 * plane_normal (its part along X removed) through the centre of curvature at radius_m on the side of plane_normal × X
 * (the other side for a negative angle); the neutral line keeps its length and the part past the arc stays straight.
 * sheet_curve {axis, radius_m, direction}: the sheet lies in its local XZ plane (normal +Y) centred on the origin; at
 * progress p it curls about a line parallel to `axis` (x: the sheet curves along z; z: along x) with a radius of
 * radius_m / p toward +Y (direction 1) or -Y (-1), the line through the origin keeping its place. p = 0 is the rest
 * geometry exactly, p = 1 the final curve of radius_m.
 * Several tube bends of one target compose: the one farthest along the tube first, each classified by the rest x.
 */

/** @var {string[]} */
export const DEFORMATION_KINDS = Object.freeze(['tube_bend', 'sheet_curve']);

/** @var {number} */
const EPSILON = 1e-9;

/**
 * @param {number[]} a
 * @param {number[]} b
 * @return {number[]}
 */
function cross(a, b) {
    return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
}

/**
 * @param {number[]} a
 * @param {number[]} b
 * @return {number}
 */
function dot(a, b) {
    return a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
}

/**
 * Rotation of a vector about a unit axis (Rodrigues).
 * @param {number[]} v
 * @param {number[]} axis unit
 * @param {number} angle radians
 * @return {number[]}
 */
function rotate(v, axis, angle) {
    const c = Math.cos(angle);
    const s = Math.sin(angle);
    const k = cross(axis, v);
    const d = dot(axis, v) * (1 - c);
    return [v[0] * c + k[0] * s + axis[0] * d, v[1] * c + k[1] * s + axis[1] * d, v[2] * c + k[2] * s + axis[2] * d];
}

/**
 * The bend of tube_bend params at a progress: unit axis, unit side toward the centre, centre, radius, angle.
 * @param {{bend_start_m:number, radius_m:number, angle_deg:number, plane_normal:number[]}} params
 * @param {number} progress
 * @return {{start:number, radius:number, angle:number, axis:number[], side:number[], centre:number[], tangent:number[]}|null} null when nothing bends
 */
export function tubeBend(params, progress) {
    const p = clamp(Number(progress) || 0, 0, 1);
    const signed = (p * Number(params.angle_deg || 0) * Math.PI) / 180;
    if (Math.abs(signed) < EPSILON) return null;
    const radius = Number(params.radius_m) > 0 ? Number(params.radius_m) : 0.1;
    let normal = Array.isArray(params.plane_normal) ? params.plane_normal.map(Number) : [0, 0, 1];
    normal = [0, normal[1], normal[2]];
    let length = Math.hypot(normal[1], normal[2]);
    if (length < EPSILON) {
        normal = [0, 0, 1];
        length = 1;
    }
    const sign = signed < 0 ? -1 : 1;
    const axis = [0, (sign * normal[1]) / length, (sign * normal[2]) / length];
    const side = cross(axis, [1, 0, 0]);
    const start = Number(params.bend_start_m) || 0;
    const angle = Math.abs(signed);
    return {
        start,
        radius,
        angle,
        axis,
        side,
        centre: [start + radius * side[0], radius * side[1], radius * side[2]],
        tangent: rotate([1, 0, 0], axis, angle),
    };
}

/**
 * Where one point of the tube goes under one bend, and the rotation its neighbourhood takes.
 * @param {object|null} bend tubeBend()
 * @param {number} restX the x of the point at rest (its place along the tube)
 * @param {number[]} point the point before this bend
 * @return {{point:number[], angle:number}} angle about bend.axis, radians
 */
function bendPoint(bend, restX, point) {
    if (!bend) return { point, angle: 0 };
    const s = restX - bend.start;
    if (s <= 0) return { point, angle: 0 };
    const arc = bend.radius * bend.angle;
    const c = bend.centre;
    if (s <= arc) {
        const phi = s / bend.radius;
        const q = [point[0] - s - c[0], point[1] - c[1], point[2] - c[2]];
        const r = rotate(q, bend.axis, phi);
        return { point: [c[0] + r[0], c[1] + r[1], c[2] + r[2]], angle: phi };
    }
    const r = rotate([point[0] - c[0], point[1] - c[1], point[2] - c[2]], bend.axis, bend.angle);
    return {
        point: [c[0] + r[0] - arc * bend.tangent[0], c[1] + r[1] - arc * bend.tangent[1], c[2] + r[2] - arc * bend.tangent[2]],
        angle: bend.angle,
    };
}

/**
 * The curl of sheet_curve params at a progress.
 * @param {{axis:'x'|'z', radius_m:number, direction:number}} params
 * @param {number} progress
 * @return {{u:number, radius:number, direction:number}|null} u = index of the coordinate the sheet curves along; null at rest
 */
export function sheetCurl(params, progress) {
    const p = clamp(Number(progress) || 0, 0, 1);
    if (p < EPSILON) return null;
    const radius = Number(params.radius_m) > 0 ? Number(params.radius_m) : 1;
    return { u: params.axis === 'z' ? 0 : 2, radius: radius / p, direction: Number(params.direction) < 0 ? -1 : 1 };
}

/**
 * @param {object|null} curl sheetCurl()
 * @param {number[]} point
 * @return {{point:number[], angle:number}} angle: the turn of the (u, y) plane, radians
 */
function curlPoint(curl, point) {
    if (!curl) return { point, angle: 0 };
    const d = curl.direction;
    const phi = point[curl.u] / curl.radius;
    const r = curl.radius - d * point[1];
    const out = point.slice();
    out[curl.u] = r * Math.sin(phi);
    out[1] = d * (curl.radius - r * Math.cos(phi));
    return { point: out, angle: d * phi };
}

/**
 * @param {object|null} curl
 * @param {number[]} vector
 * @param {number} angle from curlPoint
 * @return {number[]}
 */
function curlVector(curl, vector, angle) {
    if (!curl || angle === 0) return vector;
    const c = Math.cos(angle);
    const s = Math.sin(angle);
    const out = vector.slice();
    out[curl.u] = vector[curl.u] * c - vector[1] * s;
    out[1] = vector[curl.u] * s + vector[1] * c;
    return out;
}

/**
 * The compiled steps of a list of deformations of one target, in the order they apply.
 * @param {Array<{kind:string, params:object, progress:number}>} entries
 * @return {Array<{kind:string, bend?:object|null, curl?:object|null}>}
 */
function steps(entries) {
    const bends = [];
    const curls = [];
    for (const entry of entries) {
        if (entry.kind === 'tube_bend') bends.push({ kind: 'tube_bend', start: Number(entry.params.bend_start_m) || 0, bend: tubeBend(entry.params, entry.progress) });
        else if (entry.kind === 'sheet_curve') curls.push({ kind: 'sheet_curve', curl: sheetCurl(entry.params, entry.progress) });
    }
    bends.sort((a, b) => b.start - a.start);
    return [...bends, ...curls];
}

/**
 * A rest point and an optional rest direction under several deformations of one target.
 * @param {Array<{kind:string, params:object, progress:number}>} entries
 * @param {number[]} point rest point in the frame of the target
 * @param {number[]|null} direction rest direction (a normal) or null
 * @return {{point:number[], direction:number[]|null}}
 */
export function deformAll(entries, point, direction = null) {
    return applySteps(steps(entries), point, direction);
}

/**
 * @param {Array<object>} compiled steps()
 * @param {number[]} point rest point
 * @param {number[]|null} direction rest direction or null
 * @return {{point:number[], direction:number[]|null}}
 */
function applySteps(compiled, point, direction) {
    let current = [Number(point[0]), Number(point[1]), Number(point[2])];
    let vector = direction ? [Number(direction[0]), Number(direction[1]), Number(direction[2])] : null;
    for (const step of compiled) {
        if (step.kind === 'tube_bend') {
            const moved = bendPoint(step.bend, Number(point[0]), current);
            if (vector && moved.angle) vector = rotate(vector, step.bend.axis, moved.angle);
            current = moved.point;
        } else {
            const moved = curlPoint(step.curl, current);
            if (vector) vector = curlVector(step.curl, vector, moved.angle);
            current = moved.point;
        }
    }
    return { point: current, direction: vector };
}

/**
 * One rest point of a target under one deformation at a progress (frame of the target).
 * @param {'tube_bend'|'sheet_curve'} kind
 * @param {object} params
 * @param {number} progress 0..1
 * @param {number[]} point
 * @return {number[]}
 */
export function deformPoint(kind, params, progress, point) {
    return deformAll([{ kind, params, progress }], point).point;
}

/**
 * The rigid motion the neighbourhood of a rest point takes (frame of the target): what a point, a mark or a tool tip
 * fixed on the deformed surface follows.
 * @param {Array<{kind:string, params:object, progress:number}>} entries
 * @param {number[]} point
 * @return {THREE.Matrix4} maps rest coordinates near the point to deformed ones
 */
export function deformFrameAt(entries, point) {
    const origin = deformAll(entries, point).point;
    const axes = [[1, 0, 0], [0, 1, 0], [0, 0, 1]].map((axis) => deformAll(entries, point, axis).direction);
    const m = new THREE.Matrix4().makeBasis(new THREE.Vector3(...axes[0]), new THREE.Vector3(...axes[1]), new THREE.Vector3(...axes[2]));
    const rotated = new THREE.Vector3(...point).applyMatrix4(m);
    return m.setPosition(origin[0] - rotated.x, origin[1] - rotated.y, origin[2] - rotated.z);
}

/**
 * Rest data of one mesh in the frame of the target root.
 * @param {THREE.Mesh} mesh
 * @param {THREE.Matrix4} toRoot mesh-local to root frame
 * @return {object}
 */
function meshRest(mesh, toRoot) {
    if (!mesh.geometry || !mesh.geometry.attributes || !mesh.geometry.attributes.position) return null;
    mesh.geometry = mesh.geometry.clone();
    const position = mesh.geometry.attributes.position;
    const normal = mesh.geometry.attributes.normal || null;
    const fromRoot = toRoot.clone().invert();
    const normalTo = new THREE.Matrix3().getNormalMatrix(toRoot);
    const normalFrom = new THREE.Matrix3().getNormalMatrix(fromRoot);
    const rest = new Float64Array(position.count * 3);
    const restNormals = normal ? new Float64Array(normal.count * 3) : null;
    const v = new THREE.Vector3();
    for (let i = 0; i < position.count; i++) {
        v.fromBufferAttribute(position, i).applyMatrix4(toRoot);
        rest[i * 3] = v.x;
        rest[i * 3 + 1] = v.y;
        rest[i * 3 + 2] = v.z;
        if (normal) {
            v.fromBufferAttribute(normal, i).applyMatrix3(normalTo).normalize();
            restNormals[i * 3] = v.x;
            restNormals[i * 3 + 1] = v.y;
            restNormals[i * 3 + 2] = v.z;
        }
    }
    return { mesh, position, normal, rest, restNormals, fromRoot, normalFrom };
}

/**
 * Writes the deformed positions of one mesh from its rest data.
 * @param {object} data meshRest()
 * @param {Array<{kind:string, params:object, progress:number}>} entries
 * @return {void}
 */
function writeMesh(data, entries) {
    const v = new THREE.Vector3();
    const count = data.position.count;
    const compiled = steps(entries);
    for (let i = 0; i < count; i++) {
        const point = [data.rest[i * 3], data.rest[i * 3 + 1], data.rest[i * 3 + 2]];
        const normal = data.restNormals ? [data.restNormals[i * 3], data.restNormals[i * 3 + 1], data.restNormals[i * 3 + 2]] : null;
        const out = applySteps(compiled, point, normal);
        v.set(out.point[0], out.point[1], out.point[2]).applyMatrix4(data.fromRoot);
        data.position.setXYZ(i, v.x, v.y, v.z);
        if (data.normal && out.direction) {
            v.set(out.direction[0], out.direction[1], out.direction[2]).applyMatrix3(data.normalFrom).normalize();
            data.normal.setXYZ(i, v.x, v.y, v.z);
        }
    }
    data.position.needsUpdate = true;
    if (data.normal) data.normal.needsUpdate = true;
    data.mesh.geometry.computeBoundingBox();
    data.mesh.geometry.computeBoundingSphere();
}

/**
 * A deformable mesh built from a rest geometry (the geometry passed in is never written: a copy is).
 * @param {'tube_bend'|'sheet_curve'} kind
 * @param {THREE.BufferGeometry} restGeometry in the frame of the target
 * @param {object} params
 * @param {THREE.Material|null} material
 * @return {{mesh:THREE.Mesh, setProgress:function(number):void, progress:function():number}}
 * @throws {RangeError} for a kind that is not a deformation of the contract
 */
export function buildDeformable(kind, restGeometry, params, material = null) {
    if (!DEFORMATION_KINDS.includes(kind)) throw new RangeError(`unknown deformation kind ${JSON.stringify(kind)}`);
    const mesh = new THREE.Mesh(restGeometry, material || new THREE.MeshStandardMaterial({ color: '#9aa1a8', roughness: 0.45, metalness: 0.6 }));
    const data = meshRest(mesh, new THREE.Matrix4());
    let current = 0;
    return {
        mesh,
        /**
         * @param {number} p
         * @return {void}
         */
        setProgress(p) {
            current = clamp(Number(p) || 0, 0, 1);
            writeMesh(data, [{ kind, params, progress: current }]);
        },
        /**
         * @return {number}
         */
        progress() {
            return current;
        },
    };
}

/**
 * Makes every mesh under a built target (a prop root, a part group) deformable in the frame of that root: each mesh
 * gets its own copy of its geometry and keeps its rest positions in the root frame.
 * @param {THREE.Object3D} root
 * @param {Array<{id:string, kind:string, params:object}>} deformations every deformation of the target
 * @param {function(THREE.Mesh):boolean|null} only the meshes to deform (a prop names its deformable part), every mesh when null
 * @return {{root:THREE.Object3D, ids:string[], apply:function(Object<string, number>):void, meshes:number}}
 */
export function deformTarget(root, deformations, only = null) {
    const list = deformations.filter((entry) => DEFORMATION_KINDS.includes(entry.kind));
    const meshes = [];
    /**
     * @param {THREE.Object3D} node
     * @param {THREE.Matrix4} toRoot
     * @return {void}
     */
    const walk = (node, toRoot) => {
        if (node.isMesh && (!only || only(node))) {
            const data = meshRest(node, toRoot);
            if (data) meshes.push(data);
        }
        for (const child of node.children) {
            if (child.matrixAutoUpdate) child.updateMatrix();
            walk(child, toRoot.clone().multiply(child.matrix));
        }
    };
    walk(root, new THREE.Matrix4());
    let key = null;
    return {
        root,
        ids: list.map((entry) => entry.id),
        meshes: meshes.length,
        /**
         * @param {Object<string, number>} progressById
         * @return {void}
         */
        apply(progressById) {
            const entries = list.map((entry) => ({ kind: entry.kind, params: entry.params, progress: clamp(Number(progressById[entry.id]) || 0, 0, 1) }));
            const next = entries.map((entry) => entry.progress).join(',');
            if (next === key) return;
            key = next;
            for (const data of meshes) writeMesh(data, entries);
        },
    };
}

/**
 * A tube along local +X from x = 0 (the rest shape tube_bend expects), with enough rings to bend smoothly.
 * @param {number} lengthM
 * @param {number} radiusM
 * @param {number} rings rings along the length
 * @param {number} sides
 * @return {THREE.BufferGeometry}
 */
export function tubeAlongX(lengthM, radiusM, rings = 96, sides = 16) {
    const geometry = new THREE.CylinderGeometry(radiusM, radiusM, lengthM, sides, rings, false);
    geometry.rotateZ(-Math.PI / 2);
    geometry.translate(lengthM / 2, 0, 0);
    return geometry;
}

/**
 * A sheet in the local XZ plane centred on the origin, subdivided so it curls smoothly.
 * @param {number} sizeX
 * @param {number} sizeZ
 * @param {number} thickness
 * @param {number} segments along the longer side
 * @return {THREE.BufferGeometry}
 */
export function sheetXZ(sizeX, sizeZ, thickness = 0.002, segments = 64) {
    const longer = Math.max(sizeX, sizeZ);
    return new THREE.BoxGeometry(sizeX, thickness, sizeZ, Math.max(1, Math.round((segments * sizeX) / longer)), 1, Math.max(1, Math.round((segments * sizeZ) / longer)));
}
