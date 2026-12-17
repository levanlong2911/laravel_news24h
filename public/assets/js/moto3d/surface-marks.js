import * as THREE from '../../vendor/three/three.module.js';
import { clamp } from './interpolation.js';
import { deformAll } from './deformation.js';

/**
 * Marks that appear on a surface while a person works (`execution.surface_events`, CONTRACT §3): pen strokes and
 * signatures, stitches, machined grooves, torque marks, the sheen a cloth leaves, measure marks and the model a screen
 * shows. A mark is drawn in the frame of its target (a part, a prop, a set component) and its look at a time is a pure
 * function of its progress p(t) = clamp((t − start_ms) / (end_ms − start_ms)) (a mark of zero length is whole from
 * start_ms on): `along_path` draws the path up to arc length p·L — its head is the path point there —, `fade` draws the
 * whole mark with opacity p, `at_end` draws it whole from p = 1. Every setProgress rebuilds the drawn part from the rest
 * path kept at build time, so scrubbing back never leaves a stroke drawn and never doubles one.
 * screen_model draws, on the display plane of its target, the model as lines seen from its side and turned about its
 * vertical axis by yaw_from_deg + p·(yaw_to_deg − yaw_from_deg) (shown from 0 ms at yaw_from_deg, flattened onto the
 * plane), its centres as dots when show_centres, and the measure line from `measure.from` toward `measure.to` up to p
 * (both in the vehicle frame, drawn through the same projection as the model). Marks are lifted off their surface by a
 * polygon offset, never by moving them, so a mark lies exactly on the path the data gives.
 * A groove with `params.rings` = n is n concentric rings cut where the tool passed: centred on the point of the line of
 * its path nearest the origin of its target, in the plane through that line square to the ring axis (the normal the
 * mark is given when it is not along the path, else the axis X, Y, Z of the target most square to the path, in that
 * order on a tie), at the radii (i + ½) / n of the band the path crosses; along_path shows ring i whole once the head has
 * passed (i + ½) / n of the path, fade and at_end show every ring. A mark on a deformed target bends with it:
 * setProgress(p, deformations) rebuilds the mark from its rest path, then moves every vertex it drew by deformAll of
 * deformation.js (frame of the target), so the mark lies on the deformed surface at every progress of both.
 * Two layers: a mark nothing draws that is whole from its start (end_ms ≤ start_ms, drawn_by null) is what was on the
 * surface before (the sketch already on a drawing at the first frame, `existing`); every other mark is made in the shot
 * (`drawn`). An existing mark lies under every drawn one (a smaller polygon offset, an earlier render order), so a
 * stroke drawn over a line of the sketch always shows on top of it and the sketch never covers the stroke.
 */

/** @var {string[]} */
export const SURFACE_KINDS = Object.freeze(['stroke', 'signature', 'stitch', 'groove', 'torque_mark', 'wipe_sheen', 'measure_mark', 'screen_model']);

/** @var {string[]} */
export const REVEALS = Object.freeze(['along_path', 'fade', 'at_end']);

/** @var {{existing:{offset:number, order:number}, drawn:{offset:number, order:number}}} the polygon offset (factor and units) and render order of each layer */
export const LAYERS = Object.freeze({ existing: Object.freeze({ offset: -2, order: 0 }), drawn: Object.freeze({ offset: -4, order: 1 }) });

/** @var {number} */
const EPSILON = 1e-12;

/**
 * @param {{start_ms:number, end_ms:number, drawn_by?:string|null}} surface
 * @return {'existing'|'drawn'} existing: whole from its start and drawn by nothing (on the surface before the shot); drawn: made in the shot
 */
export function markLayer(surface) {
    return !(surface.end_ms > surface.start_ms) && (surface.drawn_by === null || surface.drawn_by === undefined) ? 'existing' : 'drawn';
}

/** @var {{display_width_m:number, display_height_m:number, lift_m:number, dot_scale:number, line_scale:number}} what a screen model is drawn at when the screen gives no display */
export const SCREEN_DEFAULTS = Object.freeze({ display_width_m: 0.4, display_height_m: 0.3, lift_m: 0.002, dot_scale: 0.025, line_scale: 0.006 });

/**
 * @param {{start_ms:number, end_ms:number}} surface
 * @param {number} t
 * @return {number} p(t)
 */
export function revealProgress(surface, t) {
    if (!(surface.end_ms > surface.start_ms)) return t >= surface.start_ms ? 1 : 0;
    return clamp((t - surface.start_ms) / (surface.end_ms - surface.start_ms), 0, 1);
}

/**
 * @param {{cumulative:number[], total:number}} lengths pathLengths() of the path of an along_path mark
 * @param {number} start the start of the mark, in whole ms
 * @param {number} end its end, in whole ms
 * @return {number[]} the whole ms at which the mark reaches each vertex of its path: the start for the first, start + round((end − start) × run / length) for the next ones, the end for the last (Moto3DBehaviorCompiler::vertexTimes())
 */
export function vertexTimes(lengths, start, end) {
    const last = lengths.cumulative.length - 1;
    return lengths.cumulative.map((run, i) => (i === 0 ? start : (i === last ? end : (lengths.total > 0 ? start + Math.round(((end - start) * run) / lengths.total) : start))));
}

/**
 * The share of the length of an along_path mark revealed at t. A mark of a compiler that keys what draws it on the
 * whole ms of its vertices (wholeMs: Moto3DBehaviorCompiler v6 and later) reaches each vertex at its whole ms
 * (vertexTimes()) and runs at an even speed from one vertex to the next — a vertex reached at the same ms as the next
 * one is passed at once —, so the tool keyed on the same times (Moto3DBehaviorCompiler::revealShareAt()) and the head
 * of the mark are at one point at every time; any other mark runs at an even speed over its window (revealProgress()).
 * @param {{reveal:string, start_ms:number, end_ms:number}} surface
 * @param {{cumulative:number[], total:number}} lengths pathLengths() of its path
 * @param {number} t
 * @param {boolean} wholeMs
 * @return {number} in [0, 1]
 */
export function revealShare(surface, lengths, t, wholeMs = false) {
    const even = revealProgress(surface, t);
    if (!wholeMs || surface.reveal !== 'along_path' || !(surface.end_ms > surface.start_ms) || !lengths || !(lengths.total > 0) || !Array.isArray(lengths.cumulative) || lengths.cumulative.length < 2) return even;
    if (t <= surface.start_ms) return 0;
    if (t >= surface.end_ms) return 1;
    const times = vertexTimes(lengths, surface.start_ms, surface.end_ms);
    for (let i = 1; i < times.length; i++) {
        if (times[i - 1] <= t && t < times[i]) {
            const step = lengths.cumulative[i] - lengths.cumulative[i - 1];
            return (lengths.cumulative[i - 1] + (step * (t - times[i - 1])) / (times[i] - times[i - 1])) / lengths.total;
        }
    }
    return 1;
}

/**
 * Cumulative arc lengths of a polyline.
 * @param {Array<number[]>} path
 * @return {{cumulative:number[], total:number}}
 */
export function pathLengths(path) {
    const cumulative = [0];
    for (let i = 1; i < path.length; i++) {
        const a = path[i - 1];
        const b = path[i];
        cumulative.push(cumulative[i - 1] + Math.hypot(b[0] - a[0], b[1] - a[1], b[2] - a[2]));
    }
    return { cumulative, total: cumulative[cumulative.length - 1] || 0 };
}

/**
 * The point at an arc length along a polyline, and the index of its segment.
 * @param {Array<number[]>} path
 * @param {{cumulative:number[], total:number}} lengths
 * @param {number} distance
 * @return {{point:number[], segment:number}}
 */
export function pathPointAt(path, lengths, distance) {
    if (path.length === 0) return { point: [0, 0, 0], segment: 0 };
    if (path.length === 1 || distance <= 0) return { point: path[0].slice(), segment: 0 };
    if (distance >= lengths.total) return { point: path[path.length - 1].slice(), segment: path.length - 2 };
    let low = 0;
    let high = path.length - 1;
    while (high - low > 1) {
        const middle = (low + high) >> 1;
        if (lengths.cumulative[middle] <= distance) low = middle; else high = middle;
    }
    const span = lengths.cumulative[low + 1] - lengths.cumulative[low];
    const u = span > EPSILON ? (distance - lengths.cumulative[low]) / span : 0;
    const a = path[low];
    const b = path[low + 1];
    return { point: [a[0] + (b[0] - a[0]) * u, a[1] + (b[1] - a[1]) * u, a[2] + (b[2] - a[2]) * u], segment: low };
}

/**
 * Head of an along_path mark at a progress, in the frame of its target; null for the other reveals and for a path
 * without length.
 * @param {{reveal:string, path:Array<number[]>}} surface
 * @param {{cumulative:number[], total:number}} lengths
 * @param {number} p
 * @return {number[]|null}
 */
export function surfaceHead(surface, lengths, p) {
    if (surface.reveal !== 'along_path' || !Array.isArray(surface.path) || surface.path.length < 2) return null;
    return pathPointAt(surface.path, lengths, clamp(p, 0, 1) * lengths.total).point;
}

/**
 * The normal of the plane a path lies in (Newell), or null when the path is a straight line.
 * @param {Array<number[]>} path
 * @return {THREE.Vector3|null}
 */
function pathPlaneNormal(path) {
    const n = new THREE.Vector3();
    const centre = new THREE.Vector3();
    for (const p of path) centre.add(new THREE.Vector3(p[0], p[1], p[2]));
    centre.divideScalar(Math.max(1, path.length));
    for (let i = 0; i < path.length; i++) {
        const a = new THREE.Vector3(...path[i]).sub(centre);
        const b = new THREE.Vector3(...path[(i + 1) % path.length]).sub(centre);
        n.x += (a.y - b.y) * (a.z + b.z);
        n.y += (a.z - b.z) * (a.x + b.x);
        n.z += (a.x - b.x) * (a.y + b.y);
    }
    const length = n.length();
    const extent = path.reduce((max, p) => Math.max(max, new THREE.Vector3(...p).distanceTo(centre)), 0);
    if (length < 1e-3 * extent * extent || length < 1e-14) return null;
    return n.divideScalar(length);
}

/**
 * The normal a flat mark lies against: the one given (the surface normal at the mark), else the plane of a curved
 * path, else +Y of the target.
 * @param {Array<number[]>} path
 * @param {number[]|null} given
 * @return {THREE.Vector3}
 */
function markNormal(path, given) {
    if (Array.isArray(given) && Math.hypot(given[0], given[1], given[2]) > EPSILON) return new THREE.Vector3(given[0], given[1], given[2]).normalize();
    return pathPlaneNormal(path) || new THREE.Vector3(0, 1, 0);
}

/**
 * Side vectors of a ribbon along a path: across the path, in the plane the mark lies against.
 * @param {Array<number[]>} path
 * @param {THREE.Vector3} plane markNormal()
 * @return {Array<THREE.Vector3>}
 */
function ribbonSides(path, plane) {
    const sides = [];
    for (let i = 0; i < path.length; i++) {
        const a = new THREE.Vector3(...path[Math.max(0, i - 1)]);
        const b = new THREE.Vector3(...path[Math.min(path.length - 1, i + 1)]);
        const tangent = b.sub(a);
        if (tangent.lengthSq() < EPSILON) tangent.set(1, 0, 0);
        tangent.normalize();
        let up = plane.clone();
        if (Math.abs(up.dot(tangent)) > 0.999) up = Math.abs(tangent.z) < 0.9 ? new THREE.Vector3(0, 0, 1) : new THREE.Vector3(0, 1, 0);
        const side = new THREE.Vector3().crossVectors(tangent, up);
        if (side.lengthSq() < EPSILON) side.set(0, 0, 1);
        sides.push(side.normalize());
    }
    return sides;
}

/**
 * @param {object} surface
 * @return {THREE.MeshStandardMaterial}
 */
function markMaterial(surface) {
    const sheen = surface.kind === 'wipe_sheen';
    const groove = surface.kind === 'groove';
    const layer = LAYERS[markLayer(surface)];
    return new THREE.MeshStandardMaterial({
        color: surface.color || '#202020',
        roughness: sheen ? 0.08 : (groove ? 0.85 : 0.55),
        metalness: sheen ? 0.3 : 0,
        transparent: sheen || surface.reveal === 'fade',
        opacity: sheen ? 0.55 : 1,
        side: THREE.DoubleSide,
        polygonOffset: true,
        polygonOffsetFactor: layer.offset,
        polygonOffsetUnits: layer.offset,
        depthWrite: !sheen,
        name: `surface:${surface.id}`,
    });
}

/**
 * A ribbon drawn up to an arc length of its path: n + 1 vertex pairs (the last pair is the head), rebuilt from the rest
 * path on every call.
 * @param {Array<number[]>} path
 * @param {number} width
 * @param {THREE.Material} material
 * @param {THREE.Vector3} plane markNormal()
 * @return {{mesh:THREE.Mesh, lengths:object, drawTo:function(number):void, written:function():number}}
 */
function ribbon(path, width, material, plane) {
    const lengths = pathLengths(path);
    const sides = ribbonSides(path, plane);
    const half = width / 2;
    const pairs = path.length + 1;
    let written = 0;
    const positions = new Float32Array(pairs * 2 * 3);
    const indices = [];
    for (let i = 0; i < pairs - 1; i++) {
        const a = i * 2;
        indices.push(a, a + 1, a + 2, a + 1, a + 3, a + 2);
    }
    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    geometry.setIndex(indices);
    const normals = new Float32Array(pairs * 2 * 3);
    geometry.setAttribute('normal', new THREE.BufferAttribute(normals, 3));
    const mesh = new THREE.Mesh(geometry, material);
    mesh.frustumCulled = false;
    /**
     * @param {number} slot pair index
     * @param {number[]} point
     * @param {THREE.Vector3} side
     * @return {void}
     */
    const writePair = (slot, point, side) => {
        positions.set([point[0] + side.x * half, point[1] + side.y * half, point[2] + side.z * half], slot * 6);
        positions.set([point[0] - side.x * half, point[1] - side.y * half, point[2] - side.z * half], slot * 6 + 3);
        normals.set([plane.x, plane.y, plane.z, plane.x, plane.y, plane.z], slot * 6);
    };
    return {
        mesh,
        lengths,
        /**
         * @param {number} distance arc length drawn
         * @return {void}
         */
        drawTo(distance) {
            const d = clamp(distance, 0, lengths.total);
            positions.fill(0);
            normals.fill(0);
            written = 0;
            if (!(d > 0)) {
                geometry.attributes.position.needsUpdate = true;
                geometry.attributes.normal.needsUpdate = true;
                geometry.setDrawRange(0, 0);
                return;
            }
            const head = pathPointAt(path, lengths, d);
            for (let i = 0; i <= head.segment; i++) writePair(i, path[i], sides[i]);
            const k = head.segment;
            const side = sides[k].clone().lerp(sides[k + 1], 0.5).normalize();
            writePair(k + 1, head.point, side.lengthSq() > EPSILON ? side : sides[k]);
            written = (k + 2) * 2;
            geometry.attributes.position.needsUpdate = true;
            geometry.attributes.normal.needsUpdate = true;
            geometry.setDrawRange(0, (k + 1) * 6);
            geometry.computeBoundingSphere();
        },
        /**
         * @return {number} the vertices the last drawTo wrote
         */
        written() {
            return written;
        },
    };
}

/**
 * The axis concentric rings of a groove turn about: the normal given when it is not along the path, else the axis of
 * the target frame most square to the path (X, then Y, then Z on a tie), made square to the path.
 * @param {number[]} along unit direction of the path
 * @param {number[]|null} given
 * @return {THREE.Vector3}
 */
function ringAxis(along, given) {
    const d = new THREE.Vector3(along[0], along[1], along[2]);
    const candidates = [];
    if (Array.isArray(given) && Math.hypot(given[0], given[1], given[2]) > EPSILON) candidates.push(new THREE.Vector3(given[0], given[1], given[2]).normalize());
    const axes = [new THREE.Vector3(1, 0, 0), new THREE.Vector3(0, 1, 0), new THREE.Vector3(0, 0, 1)];
    let best = axes[0];
    for (const axis of axes) if (Math.abs(axis.dot(d)) < Math.abs(best.dot(d)) - 1e-9) best = axis;
    candidates.push(best);
    for (const axis of candidates) {
        const square = axis.clone().sub(d.clone().multiplyScalar(axis.dot(d)));
        if (square.lengthSq() > 1e-6) return square.normalize();
    }
    return new THREE.Vector3(0, 1, 0);
}

/** @var {number} the segments of one groove ring */
const RING_SEGMENTS = 64;

/**
 * The geometry of the concentric rings of a groove in the frame of its target (see the module doc): their centre (the
 * point of the path line nearest the origin), axis, the two in-plane directions and, for each ring i of n, its radius
 * at (i+½)/n of the band the path covers and one closed loop of `segments` + 1 points (first = last).
 * @param {Array<number[]>} path
 * @param {number[]|null} normal the normal the mark is given
 * @param {number} count rings
 * @param {number} segments points of a loop
 * @return {{axis:THREE.Vector3, rings:Array<{centre:number[], radius:number, axis:number[], share:number, loop:Array<number[]>}>}}
 */
function ringGeometry(path, normal, count, segments) {
    const first = new THREE.Vector3(...path[0]);
    const last = new THREE.Vector3(...path[path.length - 1]);
    const along = last.clone().sub(first);
    if (along.lengthSq() < EPSILON) along.set(1, 0, 0);
    along.normalize();
    const axis = ringAxis(along.toArray(), normal);
    const centre = first.clone().sub(along.clone().multiplyScalar(first.dot(along)));
    const from = first.distanceTo(centre);
    const to = last.distanceTo(centre);
    const e1 = along.clone();
    const e2 = new THREE.Vector3().crossVectors(axis, e1).normalize();
    const rings = [];
    for (let i = 0; i < count; i++) {
        const share = (i + 0.5) / count;
        const radius = from + share * (to - from);
        const loop = [];
        for (let k = 0; k <= segments; k++) {
            const angle = (2 * Math.PI * (k % segments)) / segments;
            loop.push(centre.clone().add(e1.clone().multiplyScalar(radius * Math.cos(angle))).add(e2.clone().multiplyScalar(radius * Math.sin(angle))).toArray());
        }
        rings.push({ centre: centre.toArray(), radius, axis: axis.toArray(), share, loop });
    }
    return { axis, rings };
}

/**
 * The points a groove with rings draws, in the frame of its target: `samples` points on each ring (ringGeometry), the
 * same rings buildSurfaceMark lays — what a camera reads of the mark, not only the line its head runs along.
 * @param {Array<number[]>} path
 * @param {number[]|null} normal the normal the mark is given
 * @param {number} count rings
 * @param {number} samples points per ring
 * @return {Array<number[]>}
 */
export function grooveRingPoints(path, normal, count, samples = 8) {
    if (!Array.isArray(path) || path.length < 2 || !(count > 0)) return [];
    return ringGeometry(path, normal, Math.round(count), samples).rings.flatMap((ring) => ring.loop.slice(0, samples));
}

/**
 * The rings of a groove (see the module doc), each a closed ribbon of the mark width in the plane square to the axis.
 * @param {Array<number[]>} path
 * @param {number} width
 * @param {THREE.Material} material
 * @param {number[]|null} normal the normal the mark is given
 * @param {number} count rings
 * @return {{mesh:THREE.Mesh, lengths:object, drawTo:function(number):void, written:function():number, rings:Array<{centre:number[], radius:number, axis:number[], at_m:number}>}}
 */
function ringSet(path, width, material, normal, count) {
    const lengths = pathLengths(path);
    const geometryOfRings = ringGeometry(path, normal, count, RING_SEGMENTS);
    const axis = geometryOfRings.axis;
    const rings = [];
    const loops = [];
    for (const ring of geometryOfRings.rings) {
        rings.push({ centre: ring.centre, radius: ring.radius, axis: ring.axis, at_m: ring.share * lengths.total });
        loops.push({ loop: ring.loop, sides: ribbonSides(ring.loop, axis) });
    }
    const half = width / 2;
    const perRing = (RING_SEGMENTS + 1) * 2;
    const positions = new Float32Array(count * perRing * 3);
    const normals = new Float32Array(count * perRing * 3);
    const indices = [];
    for (let i = 0; i < count; i++) {
        for (let k = 0; k < RING_SEGMENTS; k++) {
            const a = i * perRing + k * 2;
            indices.push(a, a + 1, a + 2, a + 1, a + 3, a + 2);
        }
    }
    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    geometry.setAttribute('normal', new THREE.BufferAttribute(normals, 3));
    geometry.setIndex(indices);
    const mesh = new THREE.Mesh(geometry, material);
    mesh.frustumCulled = false;
    let written = 0;
    return {
        mesh,
        lengths,
        rings,
        /**
         * @param {number} distance arc length of the path the head has passed
         * @return {void}
         */
        drawTo(distance) {
            const d = clamp(distance, 0, lengths.total);
            positions.fill(0);
            normals.fill(0);
            let shown = 0;
            for (let i = 0; i < count; i++) {
                if (!(d > 0) || rings[i].at_m > d + 1e-12) break;
                const { loop, sides } = loops[i];
                for (let k = 0; k <= RING_SEGMENTS; k++) {
                    const p = loop[k];
                    const s = sides[k % RING_SEGMENTS];
                    const slot = (i * perRing + k * 2) * 3;
                    positions.set([p[0] + s.x * half, p[1] + s.y * half, p[2] + s.z * half, p[0] - s.x * half, p[1] - s.y * half, p[2] - s.z * half], slot);
                    normals.set([axis.x, axis.y, axis.z, axis.x, axis.y, axis.z], slot);
                }
                shown = i + 1;
            }
            written = shown * perRing;
            geometry.attributes.position.needsUpdate = true;
            geometry.attributes.normal.needsUpdate = true;
            geometry.setDrawRange(0, shown * RING_SEGMENTS * 6);
            geometry.computeBoundingSphere();
        },
        /**
         * @return {number}
         */
        written() {
            return written;
        },
    };
}

/**
 * Moves the vertices a mark drew onto its deformed target (frame of the target), from the rest positions drawTo just
 * wrote.
 * @param {{mesh:THREE.Mesh, written:function():number}} drawn
 * @param {Array<{kind:string, params:object, progress:number}>|null} deformations
 * @return {void}
 */
function bendDrawn(drawn, deformations) {
    const entries = Array.isArray(deformations) ? deformations.filter((entry) => entry && Number(entry.progress) > 0) : [];
    if (entries.length === 0) return;
    const geometry = drawn.mesh.geometry;
    const position = geometry.attributes.position;
    const normal = geometry.attributes.normal;
    const count = Math.min(drawn.written(), position.count);
    for (let i = 0; i < count; i++) {
        const moved = deformAll(entries, [position.getX(i), position.getY(i), position.getZ(i)], normal ? [normal.getX(i), normal.getY(i), normal.getZ(i)] : null);
        position.setXYZ(i, moved.point[0], moved.point[1], moved.point[2]);
        if (normal && moved.direction) {
            const n = new THREE.Vector3(moved.direction[0], moved.direction[1], moved.direction[2]);
            if (n.lengthSq() > EPSILON) n.normalize();
            normal.setXYZ(i, n.x, n.y, n.z);
        }
    }
    position.needsUpdate = true;
    if (normal) normal.needsUpdate = true;
    geometry.computeBoundingSphere();
}

/**
 * Stitches as separate dashes along the path every spacing_m, each 60 % of a spacing long; a dash the head is inside is
 * drawn up to the head.
 * @param {Array<number[]>} path
 * @param {number} width
 * @param {number} spacing
 * @param {THREE.Material} material
 * @param {THREE.Vector3} plane markNormal()
 * @return {{mesh:THREE.Mesh, lengths:object, drawTo:function(number):void, written:function():number}}
 */
function dashes(path, width, spacing, material, plane) {
    let written = 0;
    const lengths = pathLengths(path);
    const step = spacing > 0 ? spacing : Math.max(lengths.total / 12, 1e-3);
    const count = Math.max(1, Math.floor(lengths.total / step + 1e-9));
    const sides = ribbonSides(path, plane);
    const half = width / 2;
    const positions = new Float32Array(count * 4 * 3);
    const normals = new Float32Array(count * 4 * 3);
    const indices = [];
    for (let i = 0; i < count; i++) indices.push(i * 4, i * 4 + 1, i * 4 + 2, i * 4 + 1, i * 4 + 3, i * 4 + 2);
    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    geometry.setAttribute('normal', new THREE.BufferAttribute(normals, 3));
    geometry.setIndex(indices);
    const mesh = new THREE.Mesh(geometry, material);
    mesh.frustumCulled = false;
    /**
     * @param {number} slot vertex index
     * @param {number} distance
     * @return {void}
     */
    const write = (slot, distance) => {
        const at = pathPointAt(path, lengths, distance);
        const side = sides[at.segment];
        positions.set([at.point[0] + side.x * half, at.point[1] + side.y * half, at.point[2] + side.z * half], slot * 3);
        positions.set([at.point[0] - side.x * half, at.point[1] - side.y * half, at.point[2] - side.z * half], (slot + 1) * 3);
        normals.set([plane.x, plane.y, plane.z, plane.x, plane.y, plane.z], slot * 3);
    };
    return {
        mesh,
        lengths,
        /**
         * @param {number} distance
         * @return {void}
         */
        drawTo(distance) {
            const d = clamp(distance, 0, lengths.total);
            positions.fill(0);
            normals.fill(0);
            let shown = 0;
            for (let i = 0; i < count; i++) {
                const from = i * step + step * 0.2;
                if (from >= d) break;
                const to = Math.min(from + step * 0.6, d);
                write(i * 4, from);
                write(i * 4 + 2, to);
                shown = i + 1;
            }
            written = shown * 4;
            geometry.attributes.position.needsUpdate = true;
            geometry.attributes.normal.needsUpdate = true;
            geometry.setDrawRange(0, shown * 6);
            geometry.computeBoundingSphere();
        },
        /**
         * @return {number}
         */
        written() {
            return written;
        },
    };
}

/**
 * The display plane a screen model is drawn on, in the frame of the target.
 * @param {object} surface
 * @param {{center?:number[], normal?:number[], up?:number[], width_m?:number, height_m?:number}|null} display
 * @return {{center:THREE.Vector3, normal:THREE.Vector3, up:THREE.Vector3, right:THREE.Vector3, width:number, height:number}}
 */
function displayPlane(surface, display) {
    const given = display || {};
    const center = new THREE.Vector3(...(given.center || (surface.path && surface.path[0]) || [0, 0, 0]));
    const normal = new THREE.Vector3(...(given.normal || [0, 0, 1])).normalize();
    let up = new THREE.Vector3(...(given.up || [0, 1, 0]));
    up.sub(normal.clone().multiplyScalar(up.dot(normal)));
    if (up.lengthSq() < EPSILON) up = Math.abs(normal.y) < 0.9 ? new THREE.Vector3(0, 1, 0) : new THREE.Vector3(0, 0, -1);
    up.normalize();
    const right = new THREE.Vector3().crossVectors(up, normal).normalize();
    return { center, normal, up, right, width: given.width_m || SCREEN_DEFAULTS.display_width_m, height: given.height_m || SCREEN_DEFAULTS.display_height_m };
}

/**
 * A screen model: wire boxes of the model seen from its side, turned by the yaw of the progress and flattened on the
 * display, centre dots and a measure line, all rebuilt from the boxes at each progress; plus the content region (a quad
 * that draws nothing, userData.mask_region: the rectangle of the display that holds what is drawn at that progress) the
 * ID pass of the render layer measures the screen on.
 * @param {object} surface
 * @param {{display?:object|null, boxes?:Array<{min:number[], max:number[]}>, centres?:Array<number[]>}} options boxes and centres in the vehicle frame
 * @return {{object3d:THREE.Group, setProgress:function(number):void, dispose:function():void}}
 */
function screenProjection(surface, options) {
    const params = surface.params || {};
    const plane = displayPlane(surface, options.display || null);
    const boxes = Array.isArray(options.boxes) && options.boxes.length ? options.boxes : [{ min: [-0.4, 0, -1], max: [0.4, 1.1, 1] }];
    const centres = params.show_centres ? (Array.isArray(options.centres) ? options.centres : []) : [];
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (const box of boxes) for (let k = 0; k < 3; k++) { min[k] = Math.min(min[k], box.min[k]); max[k] = Math.max(max[k], box.max[k]); }
    const middle = [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2];
    const reach = Math.max(Math.hypot(max[0] - min[0], max[2] - min[2]), 1e-6);
    const scale = Math.min((plane.width * 0.9) / reach, (plane.height * 0.9) / Math.max(max[1] - min[1], 1e-6));
    const project = (v, yaw) => {
        const x = v[0] - middle[0];
        const z = v[2] - middle[2];
        const along = -x * Math.sin(yaw) + z * Math.cos(yaw);
        return plane.center.clone().addScaledVector(plane.right, along * scale)
            .addScaledVector(plane.up, (v[1] - middle[1]) * scale).addScaledVector(plane.normal, SCREEN_DEFAULTS.lift_m);
    };
    return { plane, boxes, centres, project };
}

/** The exact display-plane grid covering the content drawn by screenModel at progress p; no monitor housing or stand. */
export function screenContentPoints(surface, options, p) {
    const { plane, boxes, centres, project } = screenProjection(surface, options);
    const params = surface.params || {};
    const from = Number(params.yaw_from_deg) || 0;
    const to = Number(params.yaw_to_deg ?? from) || 0;
    const yaw = (from + (to - from) * clamp(p, 0, 1)) * Math.PI / 180;
    const points = [];
    for (const box of boxes) for (const x of [box.min[0], box.max[0]]) for (const y of [box.min[1], box.max[1]]) for (const z of [box.min[2], box.max[2]]) points.push(project([x, y, z], yaw));
    for (const center of centres) points.push(project(center, yaw).addScaledVector(plane.normal, SCREEN_DEFAULTS.lift_m));
    if (p > 0 && params.measure?.from && params.measure?.to) {
        const a = project(params.measure.from, yaw);
        const b = project(params.measure.from.map((value, k) => value + (params.measure.to[k] - value) * clamp(p, 0, 1)), yaw);
        const across = new THREE.Vector3().crossVectors(b.clone().sub(a), plane.normal);
        if (across.lengthSq() < EPSILON) across.copy(plane.up);
        across.normalize().multiplyScalar(plane.height * SCREEN_DEFAULTS.line_scale / 2);
        points.push(a.clone().add(across), a.clone().sub(across), b.clone().add(across), b.clone().sub(across));
    }
    const along = points.map((q) => q.clone().sub(plane.center).dot(plane.right));
    const up = points.map((q) => q.clone().sub(plane.center).dot(plane.up));
    const out = [];
    for (const a of [Math.min(...along), (Math.min(...along) + Math.max(...along)) / 2, Math.max(...along)]) {
        for (const b of [Math.min(...up), (Math.min(...up) + Math.max(...up)) / 2, Math.max(...up)]) {
            out.push(plane.center.clone().addScaledVector(plane.right, a).addScaledVector(plane.up, b).addScaledVector(plane.normal, SCREEN_DEFAULTS.lift_m).toArray());
        }
    }
    return out;
}

/** Build the screen meshes using the same projection as the numeric camera check. */
function screenModel(surface, options) {
    const params = surface.params || {};
    const { plane, boxes, centres, project } = screenProjection(surface, options);
    const colour = new THREE.Color(surface.color || '#4fc3f7');
    const group = new THREE.Group();
    group.name = `surface:${surface.id}`;
    const edges = [];
    for (const box of boxes) {
        const c = [[box.min[0], box.min[1], box.min[2]], [box.max[0], box.min[1], box.min[2]], [box.max[0], box.max[1], box.min[2]], [box.min[0], box.max[1], box.min[2]],
            [box.min[0], box.min[1], box.max[2]], [box.max[0], box.min[1], box.max[2]], [box.max[0], box.max[1], box.max[2]], [box.min[0], box.max[1], box.max[2]]];
        for (const [a, b] of [[0, 1], [1, 2], [2, 3], [3, 0], [4, 5], [5, 6], [6, 7], [7, 4], [0, 4], [1, 5], [2, 6], [3, 7]]) edges.push(c[a], c[b]);
    }
    const lineGeometry = new THREE.BufferGeometry();
    lineGeometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(edges.length * 3), 3));
    const lineMaterial = new THREE.LineBasicMaterial({ color: colour, transparent: surface.reveal === 'fade', opacity: 1 });
    const lines = new THREE.LineSegments(lineGeometry, lineMaterial);
    lines.frustumCulled = false;
    group.add(lines);
    const dotGeometry = new THREE.CircleGeometry(plane.height * SCREEN_DEFAULTS.dot_scale, 16);
    const dotMaterial = new THREE.MeshBasicMaterial({ color: '#ffd54f', side: THREE.DoubleSide, transparent: surface.reveal === 'fade' });
    const dots = centres.map(() => {
        const dot = new THREE.Mesh(dotGeometry, dotMaterial);
        dot.quaternion.setFromRotationMatrix(new THREE.Matrix4().makeBasis(plane.right, plane.up, plane.normal));
        group.add(dot);
        return dot;
    });
    const measure = params.measure && Array.isArray(params.measure.from) && Array.isArray(params.measure.to) ? params.measure : null;
    const measureMaterial = new THREE.MeshBasicMaterial({ color: '#ff7043', side: THREE.DoubleSide, transparent: surface.reveal === 'fade' });
    const measureMesh = measure ? new THREE.Mesh(new THREE.BufferGeometry(), measureMaterial) : null;
    if (measureMesh) {
        measureMesh.geometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(12), 3));
        measureMesh.geometry.setIndex([0, 1, 2, 1, 3, 2]);
        measureMesh.frustumCulled = false;
        group.add(measureMesh);
    }
    const regionGeometry = new THREE.BufferGeometry();
    regionGeometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(12), 3));
    regionGeometry.setIndex([0, 1, 2, 0, 2, 3]);
    const regionMaterial = new THREE.MeshBasicMaterial({ colorWrite: false, depthWrite: false, side: THREE.DoubleSide });
    const region = new THREE.Mesh(regionGeometry, regionMaterial);
    region.name = `surface:${surface.id}.region`;
    region.userData.mask_region = true;
    region.frustumCulled = false;
    group.add(region);
    /**
     * The content region: the rectangle of the display (right, up) that holds every drawn point, lifted like them.
     * @param {THREE.Vector3[]} drawn
     * @return {void}
     */
    const fitRegion = (drawn) => {
        let a0 = Infinity; let a1 = -Infinity; let b0 = Infinity; let b1 = -Infinity;
        for (const q of drawn) {
            const d = q.clone().sub(plane.center);
            a0 = Math.min(a0, d.dot(plane.right)); a1 = Math.max(a1, d.dot(plane.right));
            b0 = Math.min(b0, d.dot(plane.up)); b1 = Math.max(b1, d.dot(plane.up));
        }
        const lift = plane.normal.clone().multiplyScalar(SCREEN_DEFAULTS.lift_m);
        const corner = (a, b) => plane.center.clone().add(plane.right.clone().multiplyScalar(a)).add(plane.up.clone().multiplyScalar(b)).add(lift);
        const corners = Number.isFinite(a0) ? [corner(a0, b0), corner(a1, b0), corner(a1, b1), corner(a0, b1)] : [0, 1, 2, 3].map(() => plane.center.clone());
        const position = regionGeometry.attributes.position;
        corners.forEach((v, i) => position.setXYZ(i, v.x, v.y, v.z));
        position.needsUpdate = true;
        regionGeometry.computeBoundingSphere();
    };
    /**
     * @param {number[]} v vehicle-frame point
     * @param {number} yaw radians
     * @return {THREE.Vector3} the point on the display
     */
    const from = Number(params.yaw_from_deg) || 0;
    const to = Number(params.yaw_to_deg ?? from) || 0;
    return {
        object3d: group,
        /**
         * @param {number} p
         * @return {void}
         */
        setProgress(p) {
            const u = clamp(p, 0, 1);
            const yaw = ((from + (to - from) * u) * Math.PI) / 180;
            const attribute = lineGeometry.attributes.position;
            const drawn = [];
            edges.forEach((v, i) => {
                const q = project(v, yaw);
                attribute.setXYZ(i, q.x, q.y, q.z);
                drawn.push(q);
            });
            attribute.needsUpdate = true;
            centres.forEach((c, i) => {
                dots[i].position.copy(project(c, yaw).add(plane.normal.clone().multiplyScalar(SCREEN_DEFAULTS.lift_m)));
                drawn.push(dots[i].position.clone());
            });
            if (measureMesh) {
                const a = project(measure.from, yaw);
                const target = measure.from.map((value, k) => value + (measure.to[k] - value) * u);
                const b = project(target, yaw);
                const across = new THREE.Vector3().crossVectors(b.clone().sub(a), plane.normal);
                if (across.lengthSq() < EPSILON) across.copy(plane.up);
                across.normalize().multiplyScalar((plane.height * SCREEN_DEFAULTS.line_scale) / 2);
                const quad = [a.clone().add(across), a.clone().sub(across), b.clone().add(across), b.clone().sub(across)];
                const position = measureMesh.geometry.attributes.position;
                quad.forEach((v, i) => position.setXYZ(i, v.x, v.y, v.z));
                position.needsUpdate = true;
                measureMesh.visible = u > 0;
                if (u > 0) drawn.push(...quad);
            }
            fitRegion(drawn);
            const opacity = surface.reveal === 'fade' ? u : 1;
            lineMaterial.opacity = opacity;
            dotMaterial.opacity = opacity;
            measureMaterial.opacity = opacity;
            group.visible = surface.reveal === 'at_end' ? u >= 1 : (surface.reveal === 'fade' ? u > 0 : true);
        },
        /**
         * @return {void}
         */
        dispose() {
            lineGeometry.dispose();
            lineMaterial.dispose();
            dotGeometry.dispose();
            dotMaterial.dispose();
            if (measureMesh) measureMesh.geometry.dispose();
            measureMaterial.dispose();
            regionGeometry.dispose();
            regionMaterial.dispose();
        },
    };
}

/**
 * Builds one surface mark in the frame of its target and, when a frame object is given, adds it there.
 * @param {object} surface a surface event of the execution
 * @param {THREE.Object3D|null} frameObject3D the object whose local frame is the frame of the target
 * @param {{normal?:number[]|null, display?:object|null, boxes?:Array<object>, centres?:Array<number[]>}} options normal: the surface normal a flat mark lies against (frame of the target); screen_model: the display plane of the target and the model it shows
 * @return {{object3d:THREE.Object3D, setProgress:function(number, Array<object>=):void, progress:function():number, dispose:function():void}}
 * @throws {RangeError} for a kind or a reveal the contract does not have
 */
export function buildSurfaceMark(surface, frameObject3D = null, options = {}) {
    if (!SURFACE_KINDS.includes(surface.kind)) throw new RangeError(`unknown surface kind ${JSON.stringify(surface.kind)}`);
    if (!REVEALS.includes(surface.reveal)) throw new RangeError(`unknown reveal ${JSON.stringify(surface.reveal)}`);
    let current = 0;
    let mark;
    if (surface.kind === 'screen_model') {
        mark = screenModel(surface, options);
    } else {
        const path = (surface.path || []).map((p) => [Number(p[0]), Number(p[1]), Number(p[2])]);
        const material = markMaterial(surface);
        const width = Number(surface.width_m) > 0 ? Number(surface.width_m) : 0.002;
        const plane = markNormal(path, options.normal || null);
        const rings = surface.kind === 'groove' && Number.isInteger(surface.params && surface.params.rings) && surface.params.rings >= 1 && path.length >= 2 ? surface.params.rings : 0;
        let drawn;
        if (rings > 0) drawn = ringSet(path, width, material, options.normal || null, rings);
        else if (surface.kind === 'stitch') drawn = dashes(path, width, Number(surface.params && surface.params.spacing_m) || 0, material, plane);
        else drawn = ribbon(path, width, material, plane);
        const group = new THREE.Group();
        group.name = `surface:${surface.id}`;
        drawn.mesh.name = `surface:${surface.id}.mark`;
        drawn.mesh.renderOrder = LAYERS[markLayer(surface)].order;
        group.add(drawn.mesh);
        group.userData.layer = markLayer(surface);
        if (drawn.rings) group.userData.rings = drawn.rings;
        const baseOpacity = material.opacity;
        mark = {
            object3d: group,
            /**
             * @param {number} p
             * @param {Array<{kind:string, params:object, progress:number}>|null} deformations of the target, frame of the target
             * @return {void}
             */
            setProgress(p, deformations = null) {
                const u = clamp(p, 0, 1);
                if (surface.reveal === 'along_path') {
                    drawn.drawTo(u * drawn.lengths.total);
                    group.visible = u > 0;
                } else {
                    drawn.drawTo(drawn.lengths.total);
                    group.visible = surface.reveal === 'at_end' ? u >= 1 : u > 0;
                    material.opacity = surface.reveal === 'fade' ? baseOpacity * u : baseOpacity;
                }
                bendDrawn(drawn, deformations);
            },
            /**
             * @return {void}
             */
            dispose() {
                drawn.mesh.geometry.dispose();
                material.dispose();
            },
        };
    }
    mark.object3d.userData.surface_id = surface.id;
    if (frameObject3D) frameObject3D.add(mark.object3d);
    mark.setProgress(0);
    return {
        object3d: mark.object3d,
        /**
         * @param {number} p
         * @param {Array<{kind:string, params:object, progress:number}>|null} deformations the deformations of the target at that time (a mark bends with its target); none for a screen model
         * @return {void}
         */
        setProgress(p, deformations = null) {
            current = clamp(Number(p) || 0, 0, 1);
            mark.setProgress(current, deformations);
        },
        /**
         * @return {number}
         */
        progress() {
            return current;
        },
        dispose: mark.dispose,
    };
}
