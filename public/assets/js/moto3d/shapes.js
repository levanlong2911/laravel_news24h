import * as THREE from '../../vendor/three/three.module.js';
import { applyTransform, axisVector, buildGeneratorObject, fanCap, flipGeometry, mergeGeometries, outwardScore, planeBasis, positive, withoutClosingDuplicate, yToAxis } from './generators.js';

/**
 * The shapes `Moto3DModel@1.1.0` adds to generators.js, and the texture coordinates (metres on the surface) its meshes
 * carry. Deterministic, no DOM, metres, part-local frame. Called through buildGeneratorObject() only.
 * - tube.bend_m: straight runs whose corners are rounded with that radius, instead of a curve through the points.
 * - lathe.arc_deg [from, to]: part of a turn, closed at both ends when the profile is closed; 0 is +Y (+Z for axis y),
 *   positive towards +Z (axis x) or +X (axes y and z). tip {length_m, width}: towards both ends the heights narrow to that
 *   share over that length.
 * - skin: one smooth surface along Z through rows of rounded sections; no value passes those of the rows beside it.
 * - rotor: a drilled brake disc. coil: a spring. repeat: one generator many times, turned about an axis and moved a step.
 */

/** @var {number} metres: a length around a closed surface is rounded to whole steps of this, so a texture meets itself */
const SEAM_M = 0.05;

/**
 * @param {number} length metres around a closed surface
 * @return {number}
 */
export function seam(length) {
    return Math.max(1, Math.round(length / SEAM_M)) * SEAM_M;
}

/**
 * @param {THREE.BufferGeometry} geometry
 * @param {number} u
 * @param {number} v
 * @return {void}
 */
export function scaleUv(geometry, u, v) {
    const uv = geometry.getAttribute('uv');
    for (let i = 0; i < uv.count; i++) uv.setXY(i, uv.getX(i) * u, uv.getY(i) * v);
}

/**
 * Texture coordinates in metres for a mesh that has none of its own: the two axes the surface faces least.
 * @param {THREE.BufferGeometry} geometry
 * @return {THREE.BufferGeometry}
 */
export function projectUv(geometry) {
    const position = geometry.getAttribute('position');
    const normal = geometry.getAttribute('normal');
    const uv = new Float32Array(position.count * 2);
    for (let i = 0; i < position.count; i++) {
        const facing = [Math.abs(normal.getX(i)), Math.abs(normal.getY(i)), Math.abs(normal.getZ(i))];
        const at = [position.getX(i), position.getY(i), position.getZ(i)];
        const [u, v] = facing[0] >= facing[1] && facing[0] >= facing[2] ? [2, 1] : (facing[1] >= facing[2] ? [2, 0] : [0, 1]);
        uv[i * 2] = at[u];
        uv[i * 2 + 1] = at[v];
    }
    geometry.setAttribute('uv', new THREE.BufferAttribute(uv, 2));
    return geometry;
}

/**
 * The length run along a line of points, at each of them.
 * @param {Array<number[]>} points 2D
 * @return {number[]}
 */
export function runs(points) {
    const run = [0];
    for (let i = 1; i < points.length; i++) run.push(run[i - 1] + Math.hypot(points[i][0] - points[i - 1][0], points[i][1] - points[i - 1][1]));
    return run;
}

/**
 * Shades the faces that meet at less than an angle as one surface and keeps every sharper edge sharp.
 * @param {THREE.BufferGeometry} geometry without an index, as an extrusion is
 * @param {number} crease radians
 * @return {THREE.BufferGeometry} the same geometry
 */
export function creasedNormals(geometry, crease) {
    const position = geometry.getAttribute('position');
    const least = Math.cos(crease);
    const faces = [];
    const around = new Map();
    const keys = [];
    const a = new THREE.Vector3();
    const b = new THREE.Vector3();
    const c = new THREE.Vector3();
    for (let i = 0; i < position.count; i++) {
        const key = `${Math.round(position.getX(i) * 1e6)},${Math.round(position.getY(i) * 1e6)},${Math.round(position.getZ(i) * 1e6)}`;
        keys.push(key);
        if (!around.has(key)) around.set(key, []);
        around.get(key).push(Math.floor(i / 3));
    }
    for (let i = 0; i < position.count; i += 3) {
        a.fromBufferAttribute(position, i);
        b.fromBufferAttribute(position, i + 1);
        c.fromBufferAttribute(position, i + 2);
        const weighted = b.clone().sub(a).cross(c.sub(a));
        faces.push({ weighted, unit: weighted.clone().normalize() });
    }
    const normal = new Float32Array(position.count * 3);
    const sum = new THREE.Vector3();
    for (let i = 0; i < position.count; i++) {
        const own = faces[Math.floor(i / 3)];
        sum.set(0, 0, 0);
        for (const face of around.get(keys[i])) if (faces[face].unit.dot(own.unit) > least) sum.add(faces[face].weighted);
        if (sum.lengthSq() === 0) sum.copy(own.unit);
        sum.normalize().toArray(normal, i * 3);
    }
    geometry.setAttribute('normal', new THREE.BufferAttribute(normal, 3));
    return geometry;
}

/**
 * Straight runs between the points with every corner rounded; the curve stays inside the angle of each corner.
 * @param {THREE.Vector3[]} points
 * @param {number} bend the length of each run given to the corner, at most half the run
 * @return {THREE.CurvePath}
 */
export function bentPath(points, bend) {
    const curve = new THREE.CurvePath();
    let from = points[0];
    for (let i = 1; i < points.length - 1; i++) {
        const corner = points[i];
        const enter = corner.clone().lerp(points[i - 1], Math.min(0.5, bend / corner.distanceTo(points[i - 1])));
        const leave = corner.clone().lerp(points[i + 1], Math.min(0.5, bend / corner.distanceTo(points[i + 1])));
        if (from.distanceTo(enter) > 1e-6) curve.add(new THREE.LineCurve3(from, enter));
        curve.add(new THREE.QuadraticBezierCurve3(enter, corner, leave));
        from = leave;
    }
    const end = points[points.length - 1];
    if (from.distanceTo(end) > 1e-6) curve.add(new THREE.LineCurve3(from, end));
    return curve;
}

/**
 * Part of a turn of a profile: the swept surface and, when the profile is closed, its two ends.
 * @param {Array<number[]>} profile [[r, h], ...]
 * @param {{axis?:'x'|'y'|'z', segments?:number, arc_deg:number[], tip?:{length_m:number, width:number}}} params
 * @return {THREE.BufferGeometry}
 */
export function arcGeometry(profile, params) {
    const axis = params.axis || 'y';
    const [from, to] = params.arc_deg.map((degrees) => (degrees * Math.PI) / 180);
    if (!(to > from)) throw new Error('lathe.arc_deg phải đi từ góc nhỏ tới góc lớn');
    const outer = Math.max(...profile.map((point) => point[0]));
    const steps = Math.max(2, Math.min(128, Math.round(params.segments ?? 32)));
    const place = (r, h, angle) => {
        const a = r * Math.cos(angle);
        const b = r * Math.sin(angle);
        if (axis === 'x') return [h, a, b];
        return axis === 'y' ? [b, h, a] : [b, a, h];
    };
    const narrow = (angle) => {
        if (!params.tip) return 1;
        const left = Math.min(1, (Math.min(angle - from, to - angle) * outer) / params.tip.length_m);
        return params.tip.width + (1 - params.tip.width) * Math.sqrt(Math.max(0, 1 - (1 - left) ** 2));
    };
    const run = runs(profile);
    const n = profile.length;
    const positions = [];
    const uvs = [];
    const indices = [];
    const angles = new Set();
    for (let i = 0; i <= steps; i++) angles.add(from + ((to - from) * i) / steps);
    // A narrowing end needs its stations close to the end.
    for (let i = 1; params.tip && i < 8; i++) {
        const left = (params.tip.length_m / outer) * (1 - Math.cos((i * Math.PI) / 16));
        if (left < (to - from) / 2) angles.add(from + left).add(to - left);
    }
    const turns = [...angles].sort((a, b) => a - b);
    for (const angle of turns) {
        const width = narrow(angle);
        profile.forEach((point, j) => {
            positions.push(...place(point[0], point[1] * width, angle));
            uvs.push((angle - from) * outer, run[j]);
        });
    }
    for (let i = 0; i < turns.length - 1; i++) {
        for (let j = 0; j < n - 1; j++) {
            const a = i * n + j;
            indices.push(a, a + n, a + 1, a + 1, a + n, a + n + 1);
        }
    }
    const sides = new THREE.BufferGeometry();
    sides.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    sides.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
    sides.setIndex(indices);
    sides.computeVertexNormals();
    const closed = Math.hypot(profile[0][0] - profile[n - 1][0], profile[0][1] - profile[n - 1][1]) < 1e-9;
    if (!closed) {
        const spine = (point) => new THREE.Vector3(axis === 'x' ? point.x : 0, axis === 'y' ? point.y : 0, axis === 'z' ? point.z : 0);
        if (outwardScore(sides, spine) < 0) flipGeometry(sides);
        return mergeGeometries([sides], { uv: true });
    }
    // Outward is away from the middle of the section, on the ring through it.
    const middle = profile.slice(0, -1).reduce((sum, point) => [sum[0] + point[0] / (n - 1), sum[1] + point[1] / (n - 1)], [0, 0]);
    const centreOf = (point) => {
        const at = axis === 'x' ? [point.y, point.z] : (axis === 'y' ? [point.z, point.x] : [point.y, point.x]);
        return new THREE.Vector3(...place(middle[0], middle[1], Math.atan2(at[1], at[0])));
    };
    if (outwardScore(sides, centreOf) < 0) flipGeometry(sides);
    const parts = [sides];
    const ring = withoutClosingDuplicate(profile).filter((point, j, all) => j === 0 || Math.hypot(point[0] - all[j - 1][0], point[1] - all[j - 1][1]) > 1e-9);
    const triangles = THREE.ShapeUtils.triangulateShape(ring.map((point) => new THREE.Vector2(point[0], point[1])), []);
    for (const [angle, sign] of [[from, -1], [to, 1]]) {
        const width = narrow(angle);
        const points = ring.map((point) => new THREE.Vector3(...place(point[0], point[1] * width, angle)));
        const normal = new THREE.Vector3(...place(1, 0, angle + (sign * Math.PI) / 2));
        const faces = [];
        for (const [a, b, c] of triangles) {
            const facing = points[b].clone().sub(points[a]).cross(points[c].clone().sub(points[a])).dot(normal);
            faces.push(...(facing >= 0 ? [a, b, c] : [a, c, b]));
        }
        const cap = new THREE.BufferGeometry();
        cap.setAttribute('position', new THREE.Float32BufferAttribute(points.flatMap((point) => point.toArray()), 3));
        cap.setAttribute('normal', new THREE.Float32BufferAttribute(points.flatMap(() => normal.toArray()), 3));
        cap.setAttribute('uv', new THREE.Float32BufferAttribute(ring.flat(), 2));
        cap.setIndex(faces);
        parts.push(cap);
    }
    return mergeGeometries(parts, { uv: true });
}

/**
 * The value of every field of the rows at a station, between the two rows beside it: a cubic whose slopes are held so no
 * value passes those two (Fritsch and Carlson), so the surface stays inside the rows PHP measured.
 * @param {Array<object>} rows in order of `at`
 * @param {string[]} fields
 * @return {function(number): Object<string, number>}
 */
export function rowsCurve(rows, fields) {
    const gaps = rows.slice(1).map((row, i) => row.at - rows[i].at);
    const slopes = {};
    for (const field of fields) {
        const rise = gaps.map((gap, i) => (rows[i + 1][field] - rows[i][field]) / gap);
        slopes[field] = rows.map((row, i) => {
            if (i === 0) return rise[0];
            if (i === rows.length - 1) return rise[rise.length - 1];
            if (rise[i - 1] * rise[i] <= 0) return 0;
            const a = 2 * gaps[i] + gaps[i - 1];
            const b = gaps[i] + 2 * gaps[i - 1];
            return (a + b) / (a / rise[i - 1] + b / rise[i]);
        });
        rise.forEach((value, i) => {
            for (const k of [i, i + 1]) {
                const sign = Math.sign(value);
                slopes[field][k] = value === 0 ? 0 : sign * Math.min(3 * Math.abs(value), Math.max(0, slopes[field][k] * sign));
            }
        });
    }
    return (at) => {
        let i = 0;
        while (i < rows.length - 2 && at > rows[i + 1].at) i++;
        const h = gaps[i];
        const t = Math.min(1, Math.max(0, (at - rows[i].at) / h));
        const out = {};
        for (const field of fields) {
            const a = rows[i][field];
            const b = rows[i + 1][field];
            const value = (2 * t ** 3 - 3 * t * t + 1) * a + (t ** 3 - 2 * t * t + t) * h * slopes[field][i]
                + (3 * t * t - 2 * t ** 3) * b + (t ** 3 - t * t) * h * slopes[field][i + 1];
            out[field] = Math.min(Math.max(a, b), Math.max(Math.min(a, b), value));
        }
        return out;
    };
}

/** @var {Object<string, number>} the fields of a row of a skin that may be left out */
const ROW_DEFAULTS = { centre: 0, belt: 0.5, upper: 2.4, lower: 2.4, tuck: 1 };

/**
 * A surface along Z through rounded sections (superellipses). Each row: at (Z), half (half width where it is widest), top
 * and bottom (Y), centre (X of the middle), belt (share of the height at which it is widest), upper and lower (how square
 * the two halves are: 2 an ellipse, more squarer), tuck (share of the half width left at the bottom). round_m [rear,
 * front]: the length over which each end closes like a dome. band [from, to]: only that share of the girth, 0 the middle of
 * the top, 1 the middle of the bottom, on both sides.
 * @param {{rows:Array<object>, along?:number, around?:number, round_m?:number[], band?:number[], cap_ends?:boolean}} params
 * @return {THREE.BufferGeometry}
 */
export function skinGeometry(params) {
    const fields = ['half', 'top', 'bottom', ...Object.keys(ROW_DEFAULTS)];
    const rows = [...(params.rows || [])].sort((a, b) => a.at - b.at).map((row) => ({ ...ROW_DEFAULTS, ...row }));
    if (rows.length < 2) throw new Error('skin.rows cần ít nhất 2 mặt cắt');
    for (let i = 1; i < rows.length; i++) if (rows[i].at - rows[i - 1].at < 1e-6) throw new Error('hai mặt cắt của skin ở cùng một vị trí');
    const value = rowsCurve(rows, fields);
    const along = Math.max(2, Math.min(192, Math.round(params.along ?? 64)));
    const around = Math.max(8, Math.min(192, Math.round(params.around ?? 64)));
    const first = rows[0].at;
    const last = rows[rows.length - 1].at;
    const [rear, front] = params.round_m || [0, 0];
    const side = (length, left) => (length > 0 && left < length ? Math.sqrt(Math.max(0.0025, 1 - (1 - left / length) ** 2)) : 1);
    const shrink = (at) => Math.min(side(rear, at - first), side(front, last - at));
    const stations = new Set([first, last]);
    for (let i = 0; i <= along; i++) stations.add(first + ((last - first) * i) / along);
    // A dome needs its stations close to its end.
    for (const [length, end, way] of [[rear, first, 1], [front, last, -1]]) {
        for (let i = 1; length > 0 && i < 10; i++) stations.add(end + way * length * (1 - Math.cos((i * Math.PI) / 20)));
    }
    const list = [...stations].sort((a, b) => a - b).filter((at, i, all) => i === 0 || at - all[i - 1] > 1e-7);
    const [bandFrom, bandTo] = params.band || [0, 1];
    if (!(bandTo > bandFrom)) throw new Error('skin.band phải đi từ nhỏ tới lớn');
    const whole = bandFrom <= 0 && bandTo >= 1;
    const halfCount = Math.max(3, Math.round((around / 2) * (bandTo - bandFrom)));
    /** The half turns a ring walks: the whole turn, or the band on one side then on the other. */
    const sweeps = whole ? [[0, 2, around]] : [[bandFrom, bandTo, halfCount], [2 - bandTo, 2 - bandFrom, halfCount]];
    const widest = Math.max(...rows.map((row) => 2 * row.half + row.top - row.bottom)) * Math.PI * 0.5;
    const pieces = [];
    for (const [from, to, count] of sweeps) {
        const positions = [];
        const uvs = [];
        const n = count + 1;
        for (const at of list) {
            const q = value(at);
            const size = shrink(at);
            const belt = q.bottom + (q.top - q.bottom) * q.belt;
            for (let j = 0; j <= count; j++) {
                const turn = from + ((to - from) * j) / count;
                const sin = Math.sin(turn * Math.PI);
                const cos = Math.cos(turn * Math.PI);
                const power = 2 / (cos >= 0 ? q.upper : q.lower);
                const wide = Math.sign(sin) * Math.abs(sin) ** power;
                const high = Math.sign(cos) * Math.abs(cos) ** power;
                const half = q.half * (cos >= 0 ? 1 : 1 - (1 - q.tuck) * Math.abs(high));
                positions.push(q.centre + wide * half * size, belt + high * (cos >= 0 ? q.top - belt : belt - q.bottom) * size, at);
                uvs.push((turn / 2) * (whole ? seam(widest) : widest), at - first);
            }
        }
        const indices = [];
        for (let i = 0; i < list.length - 1; i++) {
            for (let j = 0; j < count; j++) {
                const a = i * n + j;
                indices.push(a, a + 1, a + n, a + 1, a + n + 1, a + n);
            }
        }
        const surface = new THREE.BufferGeometry();
        surface.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
        surface.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
        surface.setIndex(indices);
        surface.computeVertexNormals();
        const centreOf = (point) => {
            const q = value(point.z);
            return new THREE.Vector3(q.centre, (q.top + q.bottom) / 2, point.z);
        };
        if (outwardScore(surface, centreOf) < 0) flipGeometry(surface);
        if (whole) closeSeam(surface, list.length, count);
        pieces.push(surface);
        if (params.cap_ends === false) continue;
        for (const [i, way] of [[0, -1], [list.length - 1, 1]]) {
            const q = value(list[i]);
            const ring = [];
            for (let j = 0; j <= count; j++) ring.push(new THREE.Vector3().fromArray(positions, (i * n + j) * 3));
            const cap = fanCap(new THREE.Vector3(q.centre, q.bottom + (q.top - q.bottom) * q.belt, list[i]), ring, new THREE.Vector3(0, 0, way));
            if (!whole) cap.setIndex(Array.from(cap.index.array).slice(0, -3)); // a band is open: its two edges do not meet
            pieces.push(projectUv(cap));
        }
    }
    return mergeGeometries(pieces, { uv: true });
}

/**
 * Gives the first and the last point of every ring of a whole turn one normal, so no line shows where they meet.
 * @param {THREE.BufferGeometry} surface
 * @param {number} rings
 * @param {number} count steps of a ring
 * @return {void}
 */
function closeSeam(surface, rings, count) {
    const normal = surface.getAttribute('normal');
    const joined = new THREE.Vector3();
    for (let i = 0; i < rings; i++) {
        const a = i * (count + 1);
        const b = a + count;
        joined.set(normal.getX(a) + normal.getX(b), normal.getY(a) + normal.getY(b), normal.getZ(a) + normal.getZ(b)).normalize();
        normal.setXYZ(a, joined.x, joined.y, joined.z);
        normal.setXYZ(b, joined.x, joined.y, joined.z);
    }
}

/**
 * A brake disc: a flat ring drilled in rows, each row turned a little from the one before it.
 * @param {{radius_m:number, inner_m:number, thickness_m:number, axis?:'x'|'y'|'z', holes?:number, rows?:number, hole_m?:number}} params
 * @param {{textured?:boolean}} options
 * @return {THREE.BufferGeometry}
 */
export function rotorGeometry(params, options = {}) {
    const radius = positive(params.radius_m, 'rotor.radius_m');
    const thickness = positive(params.thickness_m, 'rotor.thickness_m');
    const inner = params.inner_m;
    if (!(inner >= 0 && inner < radius)) throw new Error('rotor.inner_m phải từ 0 tới nhỏ hơn radius_m');
    const circle = (x, y, r, count, way) => Array.from({ length: count }, (_, k) => new THREE.Vector2(x + r * Math.cos((way * 2 * Math.PI * k) / count), y + r * Math.sin((way * 2 * Math.PI * k) / count)));
    const shape = new THREE.Shape(circle(0, 0, radius, 96, 1));
    if (inner > 0) shape.holes.push(new THREE.Path(circle(0, 0, inner, 72, -1)));
    const rows = Math.max(0, Math.round(params.rows ?? 0));
    const holes = Math.max(0, Math.round(params.holes ?? 0));
    const hole = params.hole_m ?? 0;
    const step = (radius - inner) / (rows + 1);
    // Holes that would touch each other or an edge are left out: the ring stays whole.
    if (hole > 0 && hole * 2.3 < step) {
        for (let row = 0; row < rows; row++) {
            const at = inner + step * (row + 1);
            for (let k = 0; k < holes && 2 * Math.PI * at > holes * hole * 2.3; k++) {
                const angle = (2 * Math.PI * (k + row / rows)) / holes;
                shape.holes.push(new THREE.Path(circle(at * Math.cos(angle), at * Math.sin(angle), hole, 10, -1)));
            }
        }
    }
    const extruded = new THREE.ExtrudeGeometry(shape, { depth: thickness, bevelEnabled: false, steps: 1 });
    extruded.translate(0, 0, -thickness / 2);
    const geometry = mergeGeometries([extruded], { uv: options.textured === true });
    if (params.axis !== 'z') geometry.applyMatrix4(planeBasis(params.axis === 'y' ? 'xz' : 'yz'));
    geometry.computeBoundingBox();
    return geometry;
}

/**
 * A spring: a wire wound about an axis, centred on the origin.
 * @param {{radius_m:number, wire_m:number, turns:number, length_m:number, axis?:'x'|'y'|'z'}} params radius_m: from the axis to the middle of the wire
 * @param {{textured?:boolean}} options
 * @return {THREE.BufferGeometry}
 */
export function coilGeometry(params, options = {}) {
    const radius = positive(params.radius_m, 'coil.radius_m');
    const wire = positive(params.wire_m, 'coil.wire_m');
    const turns = positive(params.turns, 'coil.turns');
    const run = positive(params.length_m, 'coil.length_m') - 2 * wire;
    if (!(run > 0)) throw new Error('coil.length_m phải dài hơn hai lần wire_m');
    const count = Math.min(720, Math.max(16, Math.ceil(turns * 24)));
    const points = [];
    for (let i = 0; i <= count; i++) {
        const angle = (2 * Math.PI * turns * i) / count;
        points.push(new THREE.Vector3(radius * Math.cos(angle), -run / 2 + (run * i) / count, radius * Math.sin(angle)));
    }
    const tube = new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), count, wire, 10, false);
    if (options.textured === true) scaleUv(tube, 2 * Math.PI * radius * turns, seam(2 * Math.PI * wire));
    const geometry = mergeGeometries([tube], { uv: options.textured === true });
    geometry.applyMatrix4(yToAxis(params.axis || 'y'));
    geometry.computeBoundingBox();
    return geometry;
}

/**
 * Gives a point that only faces without area touch a normal of length 1, which a GLB asks of every point.
 * @param {THREE.BufferGeometry} geometry
 * @return {THREE.BufferGeometry} the same geometry
 */
export function wholeNormals(geometry) {
    const normal = geometry.getAttribute('normal');
    for (let i = 0; normal && i < normal.count; i++) {
        if (Math.hypot(normal.getX(i), normal.getY(i), normal.getZ(i)) < 0.5) normal.setXYZ(i, 0, 1, 0);
    }
    return geometry;
}

/**
 * Moves a geometry; under a mirror the faces are turned over, so they still face outward.
 * @param {THREE.BufferGeometry} geometry
 * @param {THREE.Matrix4} matrix
 * @return {THREE.BufferGeometry} the same geometry
 */
export function moveGeometry(geometry, matrix) {
    geometry.applyMatrix4(matrix);
    if (matrix.determinant() < 0 && geometry.index) {
        const array = geometry.index.array;
        for (let i = 0; i < array.length; i += 3) {
            const kept = array[i + 1];
            array[i + 1] = array[i + 2];
            array[i + 2] = kept;
        }
        geometry.index.needsUpdate = true;
    }
    return geometry;
}

/**
 * The same object many times as one mesh: copy k is turned k × step_deg about the axis through the origin, then moved
 * k × step_m.
 * @param {{generator:object, transform?:object, count:number, axis?:'x'|'y'|'z', step_deg?:number, step_m?:number[]}} params
 * @param {{textured?:boolean}} options
 * @return {THREE.BufferGeometry}
 */
export function repeatGeometry(params, options = {}) {
    const textured = options.textured === true;
    const one = applyTransform(buildGeneratorObject(params.generator, new THREE.MeshBasicMaterial(), { textured }), params.transform || null);
    one.updateMatrixWorld(true);
    const base = [];
    one.traverse((node) => { if (node.isMesh) base.push(moveGeometry(node.geometry, node.matrixWorld)); });
    const axis = axisVector(params.axis || 'y');
    const step = params.step_m || [0, 0, 0];
    const copies = [];
    for (let k = 0; k < Math.max(1, Math.min(128, Math.round(params.count))); k++) {
        const matrix = new THREE.Matrix4().makeRotationAxis(axis, ((params.step_deg || 0) * k * Math.PI) / 180);
        matrix.setPosition(step[0] * k, step[1] * k, step[2] * k);
        for (const geometry of base) copies.push(moveGeometry(geometry.clone(), matrix));
    }
    const merged = mergeGeometries(copies, { uv: textured });
    for (const geometry of [...base, ...copies]) geometry.dispose();
    return merged;
}
