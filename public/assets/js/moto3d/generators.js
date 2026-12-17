import * as THREE from '../../vendor/three/three.module.js';
import { GENERATOR_TYPES } from './contract.js';
import { TREAD_TILE_M } from './finishes.js';
import { arcGeometry, bentPath, coilGeometry, creasedNormals, projectUv, repeatGeometry, rotorGeometry, runs, scaleUv, seam, skinGeometry } from './shapes.js';

/**
 * Parametric mesh generators of `Moto3DModel@1.0.0` and `@1.1.0` (all params in metres, part-local frame). Deterministic, no DOM.
 * A generator that cannot be built throws with the reason in Vietnamese: the model builder reports it as the problem
 * `model.mesh_unbuildable` a person reads, and nothing is drawn in its place.
 * Conventions:
 * - tube: centripetal Catmull-Rom through `path` (two points: straight), open ends capped.
 * - lathe: profile [[r, h], ...] revolved around `axis` (h measured along that axis).
 * - extrude: shape [[u, v], ...] (+ holes) extruded `depth_m` centred on the plane; xy: u->X v->Y depth Z;
 *   yz: u->Y v->Z depth X; xz: u->X v->Z depth Y. Bevel stays inside the shape and the depth.
 * - loft: sections across `axis` at `at`; z: (u, v) -> (X, Y); x: (u, v) -> (Y, Z); y: (u, v) -> (X, Z).
 * - wheel: axle along local X, origin at the axle centre; disc on the rider's right (-X) unless `disc.offset_m` is given.
 * Every surface is oriented outward whatever the winding of the source polygon (the design map is a reflection).
 * - a lathe whose profile stays at one height, or a loft whose sections all stand at one station, is a face, not a solid
 *   (a lamp lens): its mesh carries `userData.flat_face`.
 * What 1.1.0 adds (shapes.js, extrude.bevel_segments, the material and the marks of a child of an assembly) is named by no
 * 1.0.0 document, so the meshes of one are the ones of before. Texture coordinates come only with `options.textured`.
 */

export { GENERATOR_TYPES };

/**
 * @param {number[]} p
 * @return {THREE.Vector3}
 */
function v3(p) {
    return new THREE.Vector3(p[0], p[1], p[2]);
}

/**
 * @param {*} value
 * @param {string} label
 * @return {number}
 */
export function positive(value, label) {
    if (typeof value !== 'number' || !Number.isFinite(value) || value <= 0) {
        throw new Error(`${label} phải là số lớn hơn 0, nhận ${JSON.stringify(value)}`);
    }
    return value;
}

/**
 * @param {Array<number[]>} points
 * @return {Array<number[]>}
 */
export function withoutClosingDuplicate(points) {
    if (points.length > 2) {
        const a = points[0];
        const b = points[points.length - 1];
        if (Math.abs(a[0] - b[0]) < 1e-12 && Math.abs(a[1] - b[1]) < 1e-12) return points.slice(0, -1);
    }
    return points;
}

/**
 * @param {Array<number[]>} points 2D
 * @return {number} signed area (> 0 counter-clockwise)
 */
export function signedArea(points) {
    let area = 0;
    for (let i = 0; i < points.length; i++) {
        const a = points[i];
        const b = points[(i + 1) % points.length];
        area += a[0] * b[1] - b[0] * a[1];
    }
    return area / 2;
}

/**
 * Reverses every triangle and negates normals.
 * @param {THREE.BufferGeometry} geometry
 * @return {THREE.BufferGeometry}
 */
export function flipGeometry(geometry) {
    if (geometry.index) {
        const array = geometry.index.array;
        for (let i = 0; i < array.length; i += 3) {
            const t = array[i + 1];
            array[i + 1] = array[i + 2];
            array[i + 2] = t;
        }
        geometry.index.needsUpdate = true;
    } else {
        for (const name of Object.keys(geometry.attributes)) {
            const attribute = geometry.attributes[name];
            const size = attribute.itemSize;
            const array = attribute.array;
            for (let i = 0; i < attribute.count; i += 3) {
                for (let k = 0; k < size; k++) {
                    const t = array[(i + 1) * size + k];
                    array[(i + 1) * size + k] = array[(i + 2) * size + k];
                    array[(i + 2) * size + k] = t;
                }
            }
            attribute.needsUpdate = true;
        }
    }
    const normal = geometry.getAttribute('normal');
    if (normal) {
        for (let i = 0; i < normal.array.length; i++) normal.array[i] = -normal.array[i];
        normal.needsUpdate = true;
    }
    return geometry;
}

/**
 * Area-weighted sum of face normal . (centroid - centre(centroid)); negative means the surface faces inward.
 * @param {THREE.BufferGeometry} geometry
 * @param {function(THREE.Vector3): THREE.Vector3} centreOf
 * @return {number}
 */
export function outwardScore(geometry, centreOf) {
    const position = geometry.getAttribute('position');
    const index = geometry.index ? geometry.index.array : null;
    const count = index ? index.length : position.count;
    const a = new THREE.Vector3();
    const b = new THREE.Vector3();
    const c = new THREE.Vector3();
    const ab = new THREE.Vector3();
    const ac = new THREE.Vector3();
    const centroid = new THREE.Vector3();
    let score = 0;
    for (let i = 0; i < count; i += 3) {
        a.fromBufferAttribute(position, index ? index[i] : i);
        b.fromBufferAttribute(position, index ? index[i + 1] : i + 1);
        c.fromBufferAttribute(position, index ? index[i + 2] : i + 2);
        ab.subVectors(b, a);
        ac.subVectors(c, a);
        ab.cross(ac);
        centroid.copy(a).add(b).add(c).multiplyScalar(1 / 3);
        score += ab.dot(centroid.clone().sub(centreOf(centroid)));
    }
    return score;
}

/**
 * Merges geometries into one indexed geometry with position + normal, and the texture coordinates when asked.
 * @param {THREE.BufferGeometry[]} geometries
 * @param {{uv?:boolean}} options uv: keep the texture coordinates (0 where a geometry has none)
 * @return {THREE.BufferGeometry}
 */
export function mergeGeometries(geometries, options = {}) {
    let vertexCount = 0;
    let indexCount = 0;
    for (const geometry of geometries) {
        vertexCount += geometry.getAttribute('position').count;
        indexCount += geometry.index ? geometry.index.count : geometry.getAttribute('position').count;
    }
    const positions = new Float32Array(vertexCount * 3);
    const normals = new Float32Array(vertexCount * 3);
    const uvs = options.uv ? new Float32Array(vertexCount * 2) : null;
    const indices = vertexCount > 65535 ? new Uint32Array(indexCount) : new Uint16Array(indexCount);
    let vertexOffset = 0;
    let indexOffset = 0;
    for (const geometry of geometries) {
        if (!geometry.getAttribute('normal')) geometry.computeVertexNormals();
        const position = geometry.getAttribute('position');
        const normal = geometry.getAttribute('normal');
        for (let i = 0; i < position.count; i++) {
            positions[(vertexOffset + i) * 3] = position.getX(i);
            positions[(vertexOffset + i) * 3 + 1] = position.getY(i);
            positions[(vertexOffset + i) * 3 + 2] = position.getZ(i);
            normals[(vertexOffset + i) * 3] = normal.getX(i);
            normals[(vertexOffset + i) * 3 + 1] = normal.getY(i);
            normals[(vertexOffset + i) * 3 + 2] = normal.getZ(i);
        }
        const uv = uvs ? geometry.getAttribute('uv') : null;
        for (let i = 0; uv && i < uv.count; i++) {
            uvs[(vertexOffset + i) * 2] = uv.getX(i);
            uvs[(vertexOffset + i) * 2 + 1] = uv.getY(i);
        }
        if (geometry.index) {
            for (let i = 0; i < geometry.index.count; i++) indices[indexOffset + i] = geometry.index.getX(i) + vertexOffset;
            indexOffset += geometry.index.count;
        } else {
            for (let i = 0; i < position.count; i++) indices[indexOffset + i] = i + vertexOffset;
            indexOffset += position.count;
        }
        vertexOffset += position.count;
    }
    const merged = new THREE.BufferGeometry();
    merged.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    merged.setAttribute('normal', new THREE.BufferAttribute(normals, 3));
    if (uvs) merged.setAttribute('uv', new THREE.BufferAttribute(uvs, 2));
    merged.setIndex(new THREE.BufferAttribute(indices, 1));
    merged.computeBoundingBox();
    merged.computeBoundingSphere();
    return merged;
}

/**
 * Triangle fan cap whose faces point along `normal`.
 * @param {THREE.Vector3} centre
 * @param {THREE.Vector3[]} ring
 * @param {THREE.Vector3} normal
 * @return {THREE.BufferGeometry}
 */
export function fanCap(centre, ring, normal) {
    const positions = [centre.x, centre.y, centre.z];
    const normals = [normal.x, normal.y, normal.z];
    for (const p of ring) {
        positions.push(p.x, p.y, p.z);
        normals.push(normal.x, normal.y, normal.z);
    }
    const indices = [];
    const ab = new THREE.Vector3();
    const ac = new THREE.Vector3();
    for (let j = 0; j < ring.length; j++) {
        const i1 = 1 + j;
        const i2 = 1 + ((j + 1) % ring.length);
        ab.subVectors(ring[j], centre);
        ac.subVectors(ring[(j + 1) % ring.length], centre);
        if (ab.cross(ac).dot(normal) >= 0) indices.push(0, i1, i2); else indices.push(0, i2, i1);
    }
    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('normal', new THREE.Float32BufferAttribute(normals, 3));
    geometry.setIndex(indices);
    return geometry;
}

/**
 * @param {{path:Array<number[]>, radius_m:number, radial_segments?:number, closed?:boolean, bend_m?:number}} params bend_m: straight runs with rounded corners
 * @param {{textured?:boolean}} options
 * @return {THREE.BufferGeometry}
 */
export function tubeGeometry(params, options = {}) {
    const path = params.path || [];
    if (path.length < 2) throw new Error('tube.path cần ít nhất 2 điểm');
    const radius = positive(params.radius_m, 'tube.radius_m');
    const closed = params.closed === true;
    const bent = params.bend_m !== undefined && !closed;
    const points = path.map(v3).filter((point, i, all) => !bent || i === 0 || point.distanceTo(all[i - 1]) > 1e-6);
    if (points.length < 2) throw new Error('tube.path cần ít nhất 2 điểm khác nhau');
    const curve = points.length === 2 && !closed
        ? new THREE.LineCurve3(points[0], points[1])
        : (bent ? bentPath(points, Math.max(1e-4, params.bend_m)) : new THREE.CatmullRomCurve3(points, closed, 'centripetal'));
    const length = curve.getLength();
    const radial = Math.max(3, Math.min(64, Math.round(params.radial_segments ?? 12)));
    const straight = points.length === 2 && !closed && options.textured === true; // one run is enough; a 1.0.0 model keeps the mesh it had
    const tubular = straight ? 1 : Math.max(points.length === 2 ? 1 : 8, Math.min(400, Math.max(points.length * 12, Math.ceil(length / 0.02))));
    const tube = new THREE.TubeGeometry(curve, tubular, radius, radial, closed);
    const keep = { uv: options.textured === true };
    if (keep.uv) scaleUv(tube, length, seam(2 * Math.PI * radius));
    if (closed) return mergeGeometries([tube], keep);
    const position = tube.getAttribute('position');
    const ring = (row) => {
        const list = [];
        for (let j = 0; j < radial; j++) list.push(new THREE.Vector3().fromBufferAttribute(position, row * (radial + 1) + j));
        return list;
    };
    const startCap = fanCap(curve.getPointAt(0), ring(0), curve.getTangentAt(0).clone().negate());
    const endCap = fanCap(curve.getPointAt(1), ring(tubular), curve.getTangentAt(1).clone());
    return mergeGeometries([tube, startCap, endCap], keep);
}

/**
 * Rotation taking the Y axis onto the named axis (proper rotation, winding kept).
 * @param {'x'|'y'|'z'} axis
 * @return {THREE.Matrix4}
 */
export function yToAxis(axis) {
    if (axis === 'x') return new THREE.Matrix4().makeRotationZ(-Math.PI / 2);
    if (axis === 'z') return new THREE.Matrix4().makeRotationX(Math.PI / 2);
    return new THREE.Matrix4();
}

/**
 * @param {Array<number[]>|undefined} profile [[r, h], ...] of a lathe
 * @return {boolean} whether the profile stays at one height with a radius above 0: the lathe is a flat face (Moto3DProceduralTemplates lamp lens)
 */
export function isFlatProfile(profile) {
    if (!Array.isArray(profile) || profile.length < 2) return false;
    const height = profile[0][1];
    return profile.every((point) => Math.abs(point[1] - height) < 1e-12) && profile.some((point) => point[0] > 0);
}

/**
 * @param {{profile:Array<number[]>, axis?:'x'|'y'|'z', segments?:number, arc_deg?:number[], tip?:{length_m:number, width:number}}} params
 * @param {{textured?:boolean, fit?:boolean}} options fit: the picture covers the profile once across and goes whole times around (the tread)
 * @return {THREE.BufferGeometry}
 */
export function latheGeometry(params, options = {}) {
    const profile = params.profile || [];
    if (profile.length < 2) throw new Error('lathe.profile cần ít nhất 2 điểm');
    for (const point of profile) {
        if (!(point[0] >= 0)) throw new Error('bán kính của lathe.profile không được nhỏ hơn 0');
    }
    if (params.arc_deg) return arcGeometry(profile, params);
    const segments = Math.max(3, Math.min(128, Math.round(params.segments ?? 32)));
    const lathe = new THREE.LatheGeometry(profile.map((p) => new THREE.Vector2(p[0], p[1])), segments);
    if (options.textured === true) {
        const run = runs(profile);
        const around = 2 * Math.PI * Math.max(...profile.map((point) => point[0]));
        const u = options.fit ? Math.max(1, Math.round(around / TREAD_TILE_M)) : seam(around);
        const uv = lathe.getAttribute('uv');
        for (let i = 0; i < uv.count; i++) uv.setXY(i, uv.getX(i) * u, run[i % profile.length] / (options.fit ? run[run.length - 1] : 1));
    }
    const geometry = mergeGeometries([lathe], { uv: options.textured === true });
    if (outwardScore(geometry, (c) => new THREE.Vector3(0, c.y, 0)) < 0) flipGeometry(geometry);
    geometry.applyMatrix4(yToAxis(params.axis || 'y'));
    geometry.computeBoundingBox();
    return geometry;
}

/**
 * Basis taking the shape plane (u, v) and the depth w into vehicle axes; every basis is a proper rotation.
 * @param {'xy'|'yz'|'xz'} plane
 * @return {THREE.Matrix4}
 */
export function planeBasis(plane) {
    if (plane === 'yz') return new THREE.Matrix4().makeBasis(new THREE.Vector3(0, 1, 0), new THREE.Vector3(0, 0, 1), new THREE.Vector3(1, 0, 0));
    if (plane === 'xz') return new THREE.Matrix4().makeBasis(new THREE.Vector3(1, 0, 0), new THREE.Vector3(0, 0, 1), new THREE.Vector3(0, -1, 0));
    return new THREE.Matrix4();
}

/** @var {number} radians: faces that meet at less than this shade as one surface when an extrude names bevel_segments */
const CREASE = 0.62;

/**
 * @param {{shape:Array<number[]>, holes?:Array<Array<number[]>>, depth_m:number, plane?:'xy'|'yz'|'xz', bevel_m?:number, bevel_segments?:number}} params
 * @param {{textured?:boolean}} options
 * @return {THREE.BufferGeometry}
 */
export function extrudeGeometry(params, options = {}) {
    const outline = withoutClosingDuplicate(params.shape || []);
    if (outline.length < 3) throw new Error('extrude.shape cần ít nhất 3 điểm khác nhau (điểm cuối trùng điểm đầu không tính)');
    const depth = positive(params.depth_m, 'extrude.depth_m');
    const shape = new THREE.Shape(outline.map((p) => new THREE.Vector2(p[0], p[1])));
    for (const hole of params.holes || []) {
        const points = withoutClosingDuplicate(hole);
        if (points.length >= 3) shape.holes.push(new THREE.Path(points.map((p) => new THREE.Vector2(p[0], p[1]))));
    }
    const bevel = Math.max(0, Math.min(params.bevel_m || 0, depth * 0.45));
    const core = Math.max(depth - 2 * bevel, depth * 0.05);
    const extruded = new THREE.ExtrudeGeometry(shape, {
        depth: core,
        steps: 1,
        curveSegments: 8,
        bevelEnabled: bevel > 0,
        bevelThickness: bevel,
        bevelSize: bevel,
        bevelOffset: -bevel,
        bevelSegments: params.bevel_segments ?? 2,
    });
    extruded.translate(0, 0, -core / 2);
    const smooth = params.bevel_segments === undefined ? extruded : creasedNormals(extruded, CREASE);
    const geometry = mergeGeometries([smooth], { uv: options.textured === true });
    geometry.applyMatrix4(planeBasis(params.plane || 'xy'));
    geometry.computeBoundingBox();
    return geometry;
}

/**
 * @param {'x'|'y'|'z'} axis
 * @return {function(number, number, number): THREE.Vector3}
 */
function loftMapping(axis) {
    if (axis === 'x') return (u, v, at) => new THREE.Vector3(at, u, v);
    if (axis === 'y') return (u, v, at) => new THREE.Vector3(u, at, v);
    return (u, v, at) => new THREE.Vector3(u, v, at);
}

/**
 * @param {'x'|'y'|'z'} axis
 * @return {THREE.Vector3}
 */
export function axisVector(axis) {
    if (axis === 'x') return new THREE.Vector3(1, 0, 0);
    if (axis === 'y') return new THREE.Vector3(0, 1, 0);
    return new THREE.Vector3(0, 0, 1);
}

/**
 * @param {{sections?:Array<{at:number}>}} params of a loft
 * @return {boolean} whether all its sections stand at one station: the loft is one flat face, not a solid (the lens of a Moto3DProceduralTemplates strip lamp)
 */
export function isFlatLoft(params) {
    const sections = Array.isArray(params?.sections) ? params.sections : [];
    return sections.length >= 2 && sections.every((section) => Math.abs(section.at - sections[0].at) < 1e-12);
}

/**
 * One flat face through a ring of a loft at its station, every triangle and vertex normal facing `normal`.
 * @param {Array<number[]>} ring (u, v) points of the loft
 * @param {number} at the station of the ring along the axis of the loft
 * @param {function(number, number, number): THREE.Vector3} map loftMapping() of the loft
 * @param {THREE.Vector3} normal unit, along the axis of the loft
 * @return {THREE.BufferGeometry}
 */
function planeFace(ring, at, map, normal) {
    const triangles = THREE.ShapeUtils.triangulateShape(ring.map((p) => new THREE.Vector2(p[0], p[1])), []);
    const positions = [];
    const normals = [];
    for (const p of ring) {
        const point = map(p[0], p[1], at);
        positions.push(point.x, point.y, point.z);
        normals.push(normal.x, normal.y, normal.z);
    }
    const indices = [];
    const pa = new THREE.Vector3();
    const pb = new THREE.Vector3();
    const pc = new THREE.Vector3();
    for (const [i0, i1, i2] of triangles) {
        pa.fromArray(positions, i0 * 3);
        pb.fromArray(positions, i1 * 3);
        pc.fromArray(positions, i2 * 3);
        const n = pb.clone().sub(pa).cross(pc.clone().sub(pa));
        if (n.dot(normal) >= 0) indices.push(i0, i1, i2); else indices.push(i0, i2, i1);
    }
    const face = new THREE.BufferGeometry();
    face.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    face.setAttribute('normal', new THREE.Float32BufferAttribute(normals, 3));
    face.setIndex(indices);
    return face;
}

/**
 * Loft through sections with the same point count: smooth sides, flat caps. A loft whose sections all stand at one
 * station (isFlatLoft) and are the same is one flat face through them instead, facing the side from which its points
 * run counter-clockwise in vehicle space (z: +Z when counter-clockwise in (u, v); x: +X; y: -Y).
 * @param {{axis?:'x'|'y'|'z', sections:Array<{at:number, points:Array<number[]>}>, cap_ends?:boolean}} params
 * @return {THREE.BufferGeometry}
 */
export function loftGeometry(params) {
    const axis = params.axis || 'z';
    const sections = [...(params.sections || [])].sort((a, b) => a.at - b.at)
        .map((section) => ({ at: section.at, points: withoutClosingDuplicate(section.points || []) }));
    if (sections.length < 2) throw new Error('loft.sections cần ít nhất 2 mặt cắt');
    const count = sections[0].points.length;
    if (count < 3) throw new Error('mặt cắt loft cần ít nhất 3 điểm khác nhau (điểm cuối trùng điểm đầu không tính)');
    for (const section of sections) {
        if (section.points.length !== count) throw new Error('các mặt cắt loft phải cùng số điểm');
    }
    if (isFlatLoft(params)) {
        const ring = sections[0].points;
        if (sections.some((section) => section.points.some((p, i) => Math.abs(p[0] - ring[i][0]) > 1e-12 || Math.abs(p[1] - ring[i][1]) > 1e-12))) {
            throw new Error('loft phẳng (mọi mặt cắt cùng at) phải có các mặt cắt trùng nhau');
        }
        const area = signedArea(ring);
        if (Math.abs(area) < 1e-12) throw new Error('mặt phẳng của loft (mọi mặt cắt cùng at) phải có diện tích lớn hơn 0');
        const map = loftMapping(axis);
        const axisDir = axisVector(axis);
        const handed = Math.sign(map(1, 0, 0).cross(map(0, 1, 0)).dot(axisDir));
        return planeFace(ring, sections[0].at, map, axisDir.multiplyScalar(Math.sign(area) * handed));
    }
    const reference = sections.find((section) => Math.abs(signedArea(section.points)) > 1e-12) || sections[0];
    const reverse = signedArea(reference.points) < 0;
    const rings = sections.map((section) => (reverse ? [...section.points].reverse() : section.points));
    const map = loftMapping(axis);
    const positions = [];
    rings.forEach((ring, r) => {
        for (const p of ring) {
            const point = map(p[0], p[1], sections[r].at);
            positions.push(point.x, point.y, point.z);
        }
    });
    const indices = [];
    for (let r = 0; r < rings.length - 1; r++) {
        for (let j = 0; j < count; j++) {
            const a = r * count + j;
            const b = (r + 1) * count + j;
            const c = (r + 1) * count + ((j + 1) % count);
            const d = r * count + ((j + 1) % count);
            indices.push(a, b, d, b, c, d);
        }
    }
    const sides = new THREE.BufferGeometry();
    sides.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    sides.setIndex(indices);
    sides.computeVertexNormals();
    const centres = sections.map((section, r) => {
        let u = 0;
        let v = 0;
        for (const p of rings[r]) { u += p[0]; v += p[1]; }
        return { at: section.at, u: u / count, v: v / count };
    });
    const axisDir = axisVector(axis);
    const centreOf = (point) => {
        const at = point.dot(axisDir);
        let k = 0;
        while (k < centres.length - 2 && centres[k + 1].at < at) k++;
        const a = centres[k];
        const b = centres[k + 1];
        const w = b.at > a.at ? Math.max(0, Math.min(1, (at - a.at) / (b.at - a.at))) : 0;
        return map(a.u + (b.u - a.u) * w, a.v + (b.v - a.v) * w, at);
    };
    if (outwardScore(sides, centreOf) < 0) flipGeometry(sides);
    const parts = [sides];
    if (params.cap_ends !== false) {
        for (const [r, normal] of [[0, axisDir.clone().negate()], [rings.length - 1, axisDir.clone()]]) {
            if (Math.abs(signedArea(rings[r])) < 1e-12) continue;
            parts.push(planeFace(rings[r], sections[r].at, map, normal));
        }
    }
    return mergeGeometries(parts);
}

/**
 * @param {{size:number[]}} params
 * @return {THREE.BufferGeometry}
 */
export function boxGeometry(params) {
    const size = params.size || [];
    return new THREE.BoxGeometry(positive(size[0], 'box.size[0]'), positive(size[1], 'box.size[1]'), positive(size[2], 'box.size[2]'));
}

/**
 * Cylinder between two points.
 * @param {THREE.Vector3} from
 * @param {THREE.Vector3} to
 * @param {number} radius
 * @param {number} segments
 * @return {THREE.BufferGeometry}
 */
function cylinderBetween(from, to, radius, segments) {
    const direction = to.clone().sub(from);
    const length = direction.length();
    const geometry = new THREE.CylinderGeometry(radius, radius, Math.max(length, 1e-4), segments, 1, false);
    const quaternion = new THREE.Quaternion().setFromUnitVectors(new THREE.Vector3(0, 1, 0), direction.normalize());
    const matrix = new THREE.Matrix4().compose(from.clone().add(to).multiplyScalar(0.5), quaternion, new THREE.Vector3(1, 1, 1));
    geometry.applyMatrix4(matrix);
    return geometry;
}

/**
 * Material derived from a base material with its colour scaled (wheel tyre, hub, disc readability).
 * @param {THREE.MeshStandardMaterial} base
 * @param {number} factor
 * @param {{roughness?:number, metalness?:number, name?:string}} overrides
 * @return {THREE.MeshStandardMaterial}
 */
export function derivedMaterial(base, factor, overrides = {}) {
    const material = base.clone();
    material.color = base.color.clone().multiplyScalar(factor);
    if (overrides.roughness !== undefined) material.roughness = overrides.roughness;
    if (overrides.metalness !== undefined) material.metalness = overrides.metalness;
    material.name = overrides.name || `${base.name}-derived`;
    return material;
}

/**
 * Wheel geometry sets (axle along X, origin at the axle centre).
 * @param {{rim_radius_m:number, tyre_section_m:number, width_m:number, spokes:number, hub_radius_m:number, disc:{radius_m:number, thickness_m:number, offset_m?:number}|null}} params
 * @return {{tyre:THREE.BufferGeometry, rim:THREE.BufferGeometry, hub:THREE.BufferGeometry, spokes:THREE.BufferGeometry|null, disc:THREE.BufferGeometry|null}}
 */
export function wheelGeometries(params) {
    const rim = positive(params.rim_radius_m, 'wheel.rim_radius_m');
    const section = typeof params.tyre_section_m === 'number' && params.tyre_section_m > 0 ? params.tyre_section_m : 0;
    const width = positive(params.width_m, 'wheel.width_m');
    const hubRadius = positive(params.hub_radius_m, 'wheel.hub_radius_m');
    const spokeCount = Math.max(0, Math.round(params.spokes || 0));
    let tyre = null;
    if (section > 0) {
        tyre = new THREE.TorusGeometry(rim + section / 2, section / 2, 16, 72);
        tyre.applyMatrix4(new THREE.Matrix4().makeRotationY(Math.PI / 2));
        tyre.applyMatrix4(new THREE.Matrix4().makeScale(width / section, 1, 1));
    }
    const half = (width / 2) * 0.85;
    const rimInner = rim * 0.93;
    const rimGeometry = latheGeometry({ profile: [[rimInner, -half], [rim, -half], [rim, half], [rimInner, half], [rimInner, -half]], axis: 'x', segments: 64 });
    const hubLength = Math.max(width * 0.9, 0.05);
    const hub = latheGeometry({ profile: [[0, -hubLength / 2], [hubRadius, -hubLength / 2], [hubRadius, hubLength / 2], [0, hubLength / 2]], axis: 'x', segments: 32 });
    let spokes = null;
    if (spokeCount > 0) {
        const pieces = [];
        const cast = spokeCount <= 12;
        const radius = cast ? Math.max(rim * 0.035, 0.006) : 0.0025;
        for (let k = 0; k < spokeCount; k++) {
            const angle = (2 * Math.PI * k) / spokeCount;
            const dir = new THREE.Vector3(0, Math.cos(angle), Math.sin(angle));
            const flange = cast ? 0 : (k % 2 === 0 ? 1 : -1) * hubLength * 0.35;
            const from = dir.clone().multiplyScalar(hubRadius * 0.9).add(new THREE.Vector3(flange, 0, 0));
            const to = dir.clone().multiplyScalar(rimInner);
            pieces.push(cylinderBetween(from, to, radius, cast ? 8 : 5));
        }
        spokes = mergeGeometries(pieces);
    } else {
        spokes = latheGeometry({ profile: [[hubRadius, -width * 0.08], [rimInner, -width * 0.08], [rimInner, width * 0.08], [hubRadius, width * 0.08], [hubRadius, -width * 0.08]], axis: 'x', segments: 64 });
    }
    let disc = null;
    if (params.disc) {
        const discRadius = positive(params.disc.radius_m, 'wheel.disc.radius_m');
        const thickness = positive(params.disc.thickness_m, 'wheel.disc.thickness_m');
        const offset = typeof params.disc.offset_m === 'number' ? params.disc.offset_m : -(hubLength / 2 + thickness / 2 + 0.004);
        disc = latheGeometry({ profile: [[hubRadius * 1.05, -thickness / 2], [discRadius, -thickness / 2], [discRadius, thickness / 2], [hubRadius * 1.05, thickness / 2], [hubRadius * 1.05, -thickness / 2]], axis: 'x', segments: 64 });
        disc.translate(offset, 0, 0);
    }
    return { tyre: tyre ? mergeGeometries([tyre]) : null, rim: rimGeometry, hub, spokes, disc };
}

/**
 * Applies a `{position, rotation_deg, scale}` transform (Euler XYZ, degrees) to an object.
 * @param {THREE.Object3D} object
 * @param {{position?:number[], rotation_deg?:number[], scale?:number[]}|null} transform
 * @return {THREE.Object3D}
 */
export function applyTransform(object, transform) {
    if (!transform) return object;
    const p = transform.position || [0, 0, 0];
    const r = transform.rotation_deg || [0, 0, 0];
    const s = transform.scale || [1, 1, 1];
    object.position.set(p[0], p[1], p[2]);
    object.rotation.set((r[0] * Math.PI) / 180, (r[1] * Math.PI) / 180, (r[2] * Math.PI) / 180, 'XYZ');
    object.scale.set(s[0], s[1], s[2]);
    return object;
}

/**
 * @param {{position?:number[], rotation_deg?:number[], scale?:number[]}|null} transform
 * @return {THREE.Matrix4}
 */
export function transformMatrix(transform) {
    const object = applyTransform(new THREE.Object3D(), transform);
    object.updateMatrix();
    return object.matrix.clone();
}

/**
 * Builds the object of one generator.
 * @param {{type:string, params:object}} generator
 * @param {THREE.Material} material
 * @param {{name?:string, textured?:boolean, materialOf?:function(object): THREE.Material}} options textured: texture coordinates in metres on every mesh; materialOf: the material of a child of an assembly that carries its own (left out: the child takes `material`)
 * @return {THREE.Object3D}
 */
export function buildGeneratorObject(generator, material, options = {}) {
    if (!generator || typeof generator.type !== 'string') throw new Error('generator thiếu type');
    const params = generator.params || {};
    const name = options.name || generator.type;
    const textured = options.textured === true;
    let object;
    switch (generator.type) {
        case 'tube':
            object = new THREE.Mesh(tubeGeometry(params, { textured }), material);
            break;
        case 'lathe':
            object = new THREE.Mesh(latheGeometry(params, { textured, fit: material.userData.finish === 'tread' }), material);
            if (isFlatProfile(params.profile)) object.userData.flat_face = true;
            break;
        case 'extrude':
            object = new THREE.Mesh(extrudeGeometry(params, { textured }), material);
            break;
        case 'loft':
            object = new THREE.Mesh(textured ? projectUv(loftGeometry(params)) : loftGeometry(params), material);
            if (isFlatLoft(params)) object.userData.flat_face = true;
            break;
        case 'skin':
            object = new THREE.Mesh(skinGeometry(params), material);
            break;
        case 'rotor':
            object = new THREE.Mesh(rotorGeometry(params, { textured }), material);
            break;
        case 'coil':
            object = new THREE.Mesh(coilGeometry(params, { textured }), material);
            break;
        case 'repeat':
            object = new THREE.Mesh(repeatGeometry(params, { textured }), material);
            break;
        case 'box':
            object = new THREE.Mesh(textured ? projectUv(boxGeometry(params)) : boxGeometry(params), material);
            break;
        case 'wheel': {
            const set = wheelGeometries(params);
            object = new THREE.Group();
            const tyreMaterial = derivedMaterial(material, 0.28, { roughness: 0.9, metalness: 0, name: `${material.name}-tyre` });
            const hubMaterial = derivedMaterial(material, 1.15, { name: `${material.name}-hub` });
            if (set.tyre) object.add(Object.assign(new THREE.Mesh(set.tyre, tyreMaterial), { name: `${name}.tyre` }));
            object.add(Object.assign(new THREE.Mesh(set.rim, material), { name: `${name}.rim` }));
            object.add(Object.assign(new THREE.Mesh(set.hub, hubMaterial), { name: `${name}.hub` }));
            if (set.spokes) object.add(Object.assign(new THREE.Mesh(set.spokes, material), { name: `${name}.spokes` }));
            if (set.disc) {
                const discMaterial = derivedMaterial(material, 0.8, { roughness: 0.35, metalness: 0.6, name: `${material.name}-disc` });
                object.add(Object.assign(new THREE.Mesh(set.disc, discMaterial), { name: `${name}.disc` }));
            }
            break;
        }
        case 'assembly': {
            object = new THREE.Group();
            (params.children || []).forEach((child, index) => {
                const own = child.material && options.materialOf ? options.materialOf(child.material) : null;
                const childObject = buildGeneratorObject(child.generator, own || material, { ...options, name: `${name}.${index + 1}` });
                childObject.traverse((node) => {
                    if (!node.isMesh) return;
                    if (own) node.userData.own_material = true;
                    if (child.lens === true) node.userData.lamp_lens = true;
                    if (child.still === true) node.userData.still = true;
                });
                applyTransform(childObject, child.transform || null);
                object.add(childObject);
            });
            break;
        }
        default:
            throw new Error(`không có generator loại ${generator.type} (${GENERATOR_TYPES.join(', ')})`);
    }
    object.name = name;
    return object;
}

/** @var {number} the least area, in square metres, a triangle needs to count as a face */
const FACE_AREA_MIN = 1e-12;

/**
 * @param {THREE.BufferGeometry} geometry
 * @return {boolean} whether one triangle of the geometry has an area: a geometry without one draws nothing
 */
function hasFace(geometry) {
    const position = geometry.getAttribute('position');
    const index = geometry.index;
    const count = index ? index.count : position.count;
    const a = new THREE.Vector3();
    const b = new THREE.Vector3();
    const c = new THREE.Vector3();
    for (let i = 0; i + 2 < count; i += 3) {
        a.fromBufferAttribute(position, index ? index.getX(i) : i);
        b.fromBufferAttribute(position, index ? index.getX(i + 1) : i + 1);
        c.fromBufferAttribute(position, index ? index.getX(i + 2) : i + 2);
        if (b.sub(a).cross(c.sub(a)).length() / 2 > FACE_AREA_MIN) return true;
    }
    return false;
}

/**
 * What is wrong with the meshes a generator produced, when the builder did not throw: a mesh with a vertex that is no
 * finite number, or without one triangle that has an area (a curve of length 0, a profile that stays on its axis).
 * @param {THREE.Object3D} object the object buildGeneratorObject returned
 * @return {string|null} the reason in Vietnamese, null when every mesh of the object can be drawn
 */
export function meshFault(object) {
    let fault = null;
    let meshes = 0;
    object.traverse((node) => {
        if (!node.isMesh || fault) return;
        meshes += 1;
        const position = node.geometry.getAttribute('position');
        if (!position || position.count === 0) {
            fault = `hình ${node.name || object.name} không có đỉnh nào`;
            return;
        }
        for (let i = 0; i < position.array.length; i++) {
            if (!Number.isFinite(position.array[i])) {
                fault = `hình ${node.name || object.name} có toạ độ đỉnh không phải số hữu hạn`;
                return;
            }
        }
        if (!hasFace(node.geometry)) fault = `hình ${node.name || object.name} không có mặt nào có diện tích (kích thước bằng 0)`;
    });
    return fault || (meshes === 0 ? `generator ${object.name} không tạo ra hình nào` : null);
}
