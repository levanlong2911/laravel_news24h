/**
 * Floor paths of a person on a set from a Recast navigation mesh (recast-navigation 0.44.0, vendored under
 * public/assets/vendor/recast-navigation, MIT; Recast & Detour inside it, Zlib), without a browser: the path engine of
 * the layout solver (App\Video\Moto3D\Moto3DNavigation, Moto3DShotLayoutSolver::pathsNavmesh()).
 * Two inputs are answered. The first one written here, {floor, boxes, from, to, radius} → {engine, success, path}
 * (findNavPath(), Moto3DNavigation::route()), is kept as it is. The second, `moto-3d-navmesh-input-v1` → `moto-3d-navmesh-v1`
 * (navmeshPaths(), Moto3DNavigation::paths()), is:
 *   floor {origin [x, y, z], half [hx, hz], heading_deg}, the rectangle people walk on;
 *   walls, components, vehicle, people, zones: lists of floor boxes {id, centre [x, y, z], half [hx, hz], heading (degrees,
 *   azimuth: 0 = +Z, 90 = +X), y [lowest, highest], body?: false (does not stop a body), load?: false (does not stop the
 *   carried load: the support it is taken from, the place it is brought to)} — the boxes of the solver, as they are;
 *   agent {radius_m, height_m}; load null or {half [across, along], offset [right, forward] from the root, band [lowest,
 *   highest], turn_m?}: the box a person carries, held in front; cell_m? (the cell of the mesh);
 *   start, goal: [x, y, z] or {position, heading_deg?}, or queries [{id?, start, goal}] for several walks on one set.
 * Out, one line: {format, ok, engine, paths: [{id, ok, source: straight|navmesh, waypoints, length_m, direct_m,
 * clearance {body_m, body_at, floor_m, load_m, load_at}, load: null | {feasible, mode: lane|free_turn|body_path, inflate_m,
 * headings_deg, turns, unchecked}, snapped} | {id, ok: false, reason, blocked_by, ...}]}.
 * A body is the vertical cylinder of the agent: every box whose heights meet it is kept its radius away, by the rule of
 * the solver (the box grown by the radius, touching within 1 mm allowed), and the root stays the radius inside the floor.
 * The mesh is built on the plan of the set: the floor shrunk by the radius is the walkable surface and every stopping box,
 * grown by the radius, is a low ceiling over it; the mesh is eroded by two cells so that what Recast simplifies stays
 * outside the boxes. Detour finds the corridor and its straight path; every segment is then held to the exact rule above
 * and corners that a clear chord skips are removed. Nothing a segment fails is ever returned as a path.
 * A carried load is swept as the oriented box it is, not as a disc: the engine keys the heading of a walker at a waypoint
 * to the direction of the next one and turns it evenly along the segment before, so the path of a carry gets a waypoint
 * `turn_m` before every corner and its end (and after its start): the load faces along the walk on the straights and
 * turns over that last stretch. The box is tested at every 2 cm and 1 degree of that motion against the boxes whose
 * heights it meets. Mode `lane` keeps those boxes half the width of the load away; when a turn still hits, mode
 * `free_turn` keeps them the whole reach of the load away, where it can face any way; last, mode `body_path` sweeps the
 * load along the path of the body alone. A walk no mode carries the load through is `load_blocked`, with the box it
 * meets. A start or arrival heading the
 * input does not give is taken as the direction of the walk there and named in `unchecked`.
 * Deterministic: the same input gives the same line. No randomness, no clock.
 * Usage: node scripts/moto3d/navmesh.mjs <input.json> — one JSON line; exit code 0 when it ran (whatever it found), 2
 * when the file is neither input.
 */

import { readFileSync } from 'node:fs';
import { register } from 'node:module';
import { pathToFileURL } from 'node:url';
import { init, NavMeshQuery } from '../../public/assets/vendor/recast-navigation/core/index.mjs';
import wasmFactory from '../../public/assets/vendor/recast-navigation/wasm/recast-navigation.wasm.js';

const coreUrl = new URL('../../public/assets/vendor/recast-navigation/core/index.mjs', import.meta.url).href;
register(`data:text/javascript,${encodeURIComponent(`export async function resolve(s,c,n){ return s==='@recast-navigation/core' ? {url:${JSON.stringify(coreUrl)},shortCircuit:true}:n(s,c); }`)}`, import.meta.url);
const { generateSoloNavMesh } = await import('../../public/assets/vendor/recast-navigation/generators/index.mjs');
const wasm = readFileSync(new URL('../../public/assets/vendor/recast-navigation/wasm/recast-navigation.wasm.wasm', import.meta.url));
await init(() => wasmFactory({ wasmBinary: wasm, print: () => {}, printErr: () => {} }));

/** Conservative floor raster, expanded by body/load radius, followed by Detour path finding. Caller verifies swept load. */
export function findNavPath({ floor, boxes = [], from, to, radius = 0.15 }) {
    if (!floor || ![...from, ...to, ...floor.position, ...floor.size, radius].every(Number.isFinite)) throw new TypeError('Invalid navigation geometry');
    const minX = floor.position[0] - floor.size[0] / 2;
    const minZ = floor.position[2] - floor.size[2] / 2;
    const cell = Math.max(0.08, Math.max(floor.size[0], floor.size[2]) / 180);
    const nx = Math.ceil(floor.size[0] / cell), nz = Math.ceil(floor.size[2] / cell);
    const blocked = (x, z) => boxes.some((b) => {
        const angle = -(b.heading || 0) * Math.PI / 180;
        const dx = x - b.centre[0], dz = z - b.centre[2];
        const localX = dx * Math.cos(angle) + dz * Math.sin(angle);
        const localZ = -dx * Math.sin(angle) + dz * Math.cos(angle);
        return Math.abs(localX) <= b.half[0] + radius + cell && Math.abs(localZ) <= b.half[1] + radius + cell;
    });
    const positions = [], indices = [];
    for (let x = 0; x < nx; x++) for (let z = 0; z < nz; z++) {
        const x0 = minX + x * cell, z0 = minZ + z * cell;
        const x1 = Math.min(minX + floor.size[0], x0 + cell), z1 = Math.min(minZ + floor.size[2], z0 + cell);
        if (x0 < minX + radius || z0 < minZ + radius || x1 > minX + floor.size[0] - radius || z1 > minZ + floor.size[2] - radius || blocked((x0 + x1) / 2, (z0 + z1) / 2)) continue;
        const n = positions.length / 3, y = floor.position[1];
        positions.push(x0,y,z0, x0,y,z1, x1,y,z1, x1,y,z0);
        indices.push(n,n+1,n+2,n,n+2,n+3);
    }
    const result = generateSoloNavMesh(positions, indices, { cs: cell / 2, ch: 0.05, walkableHeight: 2, walkableClimb: 0.1, walkableRadius: 0, minRegionArea: 0, mergeRegionArea: 0 });
    if (!result.success) return { engine: 'recast-navigation-0.44.0', success: false, path: [] };
    const query = new NavMeshQuery(result.navMesh);
    try {
        const v = (p) => ({ x:p[0], y:p[1], z:p[2] });
        const answer = query.computePath(v(from), v(to), { halfExtents: { x:cell * 3, y:1, z:cell * 3 } });
        // Detour can return a successful *partial* path to a disconnected island. Never join that gap ourselves.
        const last = answer.path?.at(-1);
        const reached = answer.success && last && Math.hypot(last.x - to[0], last.z - to[2]) <= cell * 2;
        return { engine: 'recast-navigation-0.44.0', success: Boolean(reached), path: reached ? [from, ...answer.path.slice(1,-1).map((p) => [p.x, from[1], p.z]), to] : [] };
    } finally { query.destroy(); result.navMesh.destroy(); }
}

/** @var {string} */
export const NAVMESH_FORMAT = 'moto-3d-navmesh-v1';

/** @var {string} */
export const NAVMESH_INPUT_FORMAT = 'moto-3d-navmesh-input-v1';

/** @var {string} */
export const NAVMESH_ENGINE = JSON.parse(readFileSync(new URL('../../public/assets/vendor/recast-navigation/VENDOR.json', import.meta.url), 'utf8')).version;

/** @var {Readonly<Object<string, number>>} radius_m / height_m: the agent when the input gives none; erode_cells / simplify_cells: the margin of the mesh and the most Recast may straighten a contour, in cells; snap_m: how far a start or goal may be from the mesh; eps_m: touching, not overlapping (SWEEP_EPS_M of the solver); turn_m: the stretch a carried load turns over; sample_m / sample_deg: the steps of the load sweep; max_cells: the cells of a mesh, which sets its cell; min_cell_m / max_cell_m: its bounds; meshes: how many a process keeps */
export const NAVMESH_DEFAULTS = Object.freeze({ radius_m: 0.15, height_m: 1.75, erode_cells: 2, simplify_cells: 1.0, snap_m: 0.75, eps_m: 0.001, turn_m: 0.3, sample_m: 0.02, sample_deg: 1, max_cells: 400000, min_cell_m: 0.025, max_cell_m: 0.1, meshes: 16 });

/** @var {string[]} the lists of boxes of an input, in the order they are read */
export const NAVMESH_GROUPS = ['walls', 'components', 'vehicle', 'people', 'zones'];

/** @var {number} the height of a mesh cell and of the ceiling a stopping box is drawn as, in metres */
const CELL_HEIGHT_M = 0.25;

/** @var {Map<string, object|null>} */
const meshes = new Map();

/**
 * @param {*} value
 * @return {boolean}
 */
function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * @param {*} value
 * @return {boolean}
 */
function finite(value) {
    return typeof value === 'number' && Number.isFinite(value);
}

/**
 * @param {number} value
 * @return {number}
 */
function round6(value) {
    const rounded = Math.round(value * 1e6) / 1e6;
    return rounded === 0 ? 0 : rounded;
}

/**
 * Sine and cosine of degrees, exact on the quarter turns (Moto3DCoordinates::sinCosDeg).
 * @param {number} deg
 * @return {{sin:number, cos:number}}
 */
function trig(deg) {
    const n = ((deg % 360) + 360) % 360;
    if (n === 0) return { sin: 0, cos: 1 };
    if (n === 90) return { sin: 1, cos: 0 };
    if (n === 180) return { sin: 0, cos: -1 };
    if (n === 270) return { sin: -1, cos: 0 };
    return { sin: Math.sin(deg * Math.PI / 180), cos: Math.cos(deg * Math.PI / 180) };
}

/**
 * A floor vector [x, z] turned by a heading (Moto3DCoordinates::rotateByHeading).
 * @param {number[]} v
 * @param {number} deg
 * @return {number[]}
 */
function turn(v, deg) {
    const { sin, cos } = trig(deg);
    return [v[0] * cos + v[1] * sin, -v[0] * sin + v[1] * cos];
}

/**
 * The azimuth of a floor direction: 0 = +Z, 90 = +X.
 * @param {number[]} from [x, z]
 * @param {number[]} to [x, z]
 * @return {number} degrees in [0, 360)
 */
function azimuth(from, to) {
    const deg = Math.atan2(to[0] - from[0], to[1] - from[1]) * 180 / Math.PI;
    return ((deg % 360) + 360) % 360;
}

/**
 * The heading nearest to the one before that names the same direction (Moto3DBehaviorCompiler::nearest).
 * @param {number} before
 * @param {number} heading
 * @return {number}
 */
function nearest(before, heading) {
    const delta = ((((heading - before + 180) % 360) + 360) % 360) - 180;
    return before + delta;
}

/**
 * @param {number[]} a [x, z]
 * @param {number[]} b [x, z]
 * @return {number}
 */
function distance(a, b) {
    return Math.hypot(b[0] - a[0], b[1] - a[1]);
}

/**
 * A point in the frame of a box.
 * @param {number[]} p [x, z]
 * @param {{c:number[], heading:number}} box
 * @return {number[]}
 */
function local(p, box) {
    return turn([p[0] - box.c[0], p[1] - box.c[1]], -box.heading);
}

/**
 * Whether a floor segment comes within a distance of a box: the box grown by it, Liang–Barsky
 * (Moto3DShotLayoutSolver::segmentBox).
 * @param {number[]} from [x, z]
 * @param {number[]} to [x, z]
 * @param {object} box
 * @param {number} grow
 * @return {boolean}
 */
function segmentHits(from, to, box, grow) {
    const a = local(from, box);
    const b = local(to, box);
    let t0 = 0;
    let t1 = 1;
    for (const k of [0, 1]) {
        const half = box.half[k] + grow;
        const d = b[k] - a[k];
        for (const [p, q] of [[-d, a[k] + half], [d, half - a[k]]]) {
            if (Math.abs(p) < 1e-12) {
                if (q < 0) return false;
                continue;
            }
            const r = q / p;
            if (p < 0) t0 = Math.max(t0, r);
            else t1 = Math.min(t1, r);
            if (t0 > t1) return false;
        }
    }
    return true;
}

/**
 * @param {number[]} l a point in the frame of a rectangle
 * @param {number[]} half
 * @return {number} its distance to the rectangle, 0 inside
 */
function pointRect(l, half) {
    return Math.hypot(Math.max(0, Math.abs(l[0]) - half[0]), Math.max(0, Math.abs(l[1]) - half[1]));
}

/**
 * @param {number[]} p
 * @param {number[]} a
 * @param {number[]} b
 * @return {number} the distance from a point to a segment
 */
function pointSegment(p, a, b) {
    const d = [b[0] - a[0], b[1] - a[1]];
    const n = d[0] * d[0] + d[1] * d[1];
    const t = n < 1e-18 ? 0 : Math.min(1, Math.max(0, ((p[0] - a[0]) * d[0] + (p[1] - a[1]) * d[1]) / n));
    return Math.hypot(p[0] - a[0] - d[0] * t, p[1] - a[1] - d[1] * t);
}

/**
 * The distance between a floor segment and the footprint of a box, 0 when they meet.
 * @param {number[]} from
 * @param {number[]} to
 * @param {object} box
 * @return {number}
 */
function segmentDistance(from, to, box) {
    if (segmentHits(from, to, box, 0)) return 0;
    const a = local(from, box);
    const b = local(to, box);
    let least = Math.min(pointRect(a, box.half), pointRect(b, box.half));
    for (const x of [-1, 1]) for (const z of [-1, 1]) least = Math.min(least, pointSegment([x * box.half[0], z * box.half[1]], a, b));
    return least;
}

/**
 * @param {{c:number[], half:number[], heading:number}} box
 * @return {Array<number[]>} its four corners on the floor
 */
function cornersOf(box) {
    const out = [];
    for (const [x, z] of [[-1, -1], [1, -1], [1, 1], [-1, 1]]) {
        const offset = turn([x * box.half[0], z * box.half[1]], box.heading);
        out.push([box.c[0] + offset[0], box.c[1] + offset[1]]);
    }
    return out;
}

/**
 * Whether two floor boxes overlap (separating axes); touching is not overlapping.
 * @param {object} a
 * @param {object} b
 * @return {boolean}
 */
function boxesOverlap(a, b) {
    const ca = cornersOf(a);
    const cb = cornersOf(b);
    for (const box of [a, b]) {
        for (const axis of [[1, 0], [0, 1]]) {
            const n = turn(axis, box.heading);
            const pa = ca.map((c) => c[0] * n[0] + c[1] * n[1]);
            const pb = cb.map((c) => c[0] * n[0] + c[1] * n[1]);
            if (Math.max(...pa) <= Math.min(...pb) + 1e-9 || Math.max(...pb) <= Math.min(...pa) + 1e-9) return false;
        }
    }
    return true;
}

/**
 * The distance between two floor boxes, 0 when they overlap.
 * @param {object} a
 * @param {object} b
 * @return {number}
 */
function boxDistance(a, b) {
    if (boxesOverlap(a, b)) return 0;
    const ca = cornersOf(a);
    const cb = cornersOf(b);
    let least = Infinity;
    for (let i = 0; i < 4; i++) {
        for (let j = 0; j < 4; j++) {
            least = Math.min(least, pointSegment(ca[i], cb[j], cb[(j + 1) % 4]), pointSegment(cb[j], ca[i], ca[(i + 1) % 4]));
        }
    }
    return least;
}

/**
 * @param {*} value [x, y, z] or {position, heading_deg?}
 * @return {{p:number[], y:number, heading:number|null}|null}
 */
function place(value) {
    const position = isObject(value) ? value.position : value;
    if (!Array.isArray(position) || position.length !== 3 || !position.every(finite)) return null;
    const heading = isObject(value) && finite(value.heading_deg) ? value.heading_deg : null;
    return { p: [position[0], position[2]], y: position[1], heading };
}

/**
 * The set of an input as the checks read it; null when the input is not one.
 * @param {object} input
 * @return {object|null}
 */
function readScene(input) {
    if (!isObject(input) || input.format !== NAVMESH_INPUT_FORMAT) return null;
    const floor = input.floor;
    if (!isObject(floor) || !Array.isArray(floor.origin) || floor.origin.length !== 3 || !floor.origin.every(finite) || !Array.isArray(floor.half) || floor.half.length !== 2 || !floor.half.every((v) => finite(v) && v > 0)) return null;
    const agent = isObject(input.agent) ? input.agent : {};
    const radius = finite(agent.radius_m) && agent.radius_m > 0 ? agent.radius_m : NAVMESH_DEFAULTS.radius_m;
    const height = finite(agent.height_m) && agent.height_m > 0 ? agent.height_m : NAVMESH_DEFAULTS.height_m;
    const boxes = [];
    for (const group of NAVMESH_GROUPS) {
        if (input[group] === undefined || input[group] === null) continue;
        if (!Array.isArray(input[group])) return null;
        for (const [index, row] of input[group].entries()) {
            const centre = isObject(row) ? row.centre : null;
            if (!Array.isArray(centre) || (centre.length !== 2 && centre.length !== 3) || !centre.every(finite) || !Array.isArray(row.half) || row.half.length !== 2 || !row.half.every((v) => finite(v) && v >= 0)) return null;
            const y = Array.isArray(row.y) && row.y.length === 2 && row.y.every(finite) ? row.y : [-1e9, 1e9];
            const heading = finite(row.heading) ? row.heading : (finite(row.heading_deg) ? row.heading_deg : 0);
            boxes.push({ id: typeof row.id === 'string' && row.id !== '' ? row.id : `${group}:${index}`, group, c: centre.length === 3 ? [centre[0], centre[2]] : [centre[0], centre[1]], half: [row.half[0], row.half[1]], heading, y: [y[0], y[1]], body: row.body !== false, load: row.load !== false });
        }
    }
    let load = null;
    if (isObject(input.load)) {
        const l = input.load;
        if (!Array.isArray(l.half) || l.half.length !== 2 || !l.half.every((v) => finite(v) && v >= 0) || !Array.isArray(l.band) || l.band.length !== 2 || !l.band.every(finite)) return null;
        const offset = Array.isArray(l.offset) && l.offset.length === 2 && l.offset.every(finite) ? l.offset : [0, 0];
        load = { half: [l.half[0], l.half[1]], offset: [offset[0], offset[1]], band: [l.band[0], l.band[1]], turn: finite(l.turn_m) && l.turn_m > 0 ? l.turn_m : NAVMESH_DEFAULTS.turn_m };
        load.lane = Math.max(radius, Math.abs(load.offset[0]) + load.half[0]);
        load.reach = Math.max(radius, Math.hypot(Math.abs(load.offset[0]) + load.half[0], Math.abs(load.offset[1]) + load.half[1]));
    } else if (input.load !== undefined && input.load !== null) {
        return null;
    }
    const y = floor.origin[1];
    const scene = {
        floor: { c: [floor.origin[0], floor.origin[2]], half: [floor.half[0], floor.half[1]], heading: finite(floor.heading_deg) ? floor.heading_deg : 0 },
        y,
        radius,
        height,
        load,
        body: boxes.filter((box) => box.body && box.y[1] > y && box.y[0] < y + height),
        carried: load ? boxes.filter((box) => box.load && box.y[1] > load.band[0] && box.y[0] < load.band[1]) : [],
    };
    const area = 4 * scene.floor.half[0] * scene.floor.half[1];
    const cell = finite(input.cell_m) && input.cell_m > 0 ? input.cell_m : Math.ceil(Math.sqrt(area / NAVMESH_DEFAULTS.max_cells) * 1000) / 1000;
    scene.cell = Math.min(NAVMESH_DEFAULTS.max_cell_m, Math.max(NAVMESH_DEFAULTS.min_cell_m, cell));
    return scene;
}

/**
 * How far inside the floor a point is (negative outside).
 * @param {object} scene
 * @param {number[]} p
 * @return {number}
 */
function floorMargin(scene, p) {
    const l = local(p, scene.floor);
    return Math.min(scene.floor.half[0] - Math.abs(l[0]), scene.floor.half[1] - Math.abs(l[1]));
}

/**
 * What a body standing at a point runs into: the floor edge or a box; null when it stands clear.
 * @param {object} scene
 * @param {number[]} p
 * @return {string|null}
 */
function standing(scene, p) {
    if (floorMargin(scene, p) < scene.radius - 1e-9) return 'floor';
    for (const box of scene.body) {
        if (pointRect(local(p, box), box.half) < scene.radius - NAVMESH_DEFAULTS.eps_m) return box.id;
    }
    return null;
}

/**
 * What the walk along a segment runs into: a box of the body, or (carried > 0) a box of the load kept that far; null
 * when it is clear.
 * @param {object} scene
 * @param {number[]} a
 * @param {number[]} b
 * @param {number} carried how far the boxes of the load are kept from the segment; 0 for the body alone
 * @return {string|null}
 */
function walking(scene, a, b, carried = 0) {
    const grow = Math.max(0, scene.radius - NAVMESH_DEFAULTS.eps_m);
    for (const box of scene.body) {
        if (segmentHits(a, b, box, grow)) return box.id;
    }
    if (carried > 0) {
        for (const box of scene.carried) {
            if (segmentHits(a, b, box, Math.max(0, carried - NAVMESH_DEFAULTS.eps_m))) return box.id;
        }
    }
    return null;
}

/**
 * The mesh of a set with the boxes of the load kept a distance away (0: the body alone); kept by its geometry.
 * @param {object} scene
 * @param {number} carried
 * @return {{query:object, navMesh:object}|null} null when there is no floor left to walk on or Recast builds nothing
 */
function meshOf(scene, carried) {
    const rows = [];
    for (const box of scene.body) rows.push([box.c[0], box.c[1], box.half[0] + scene.radius, box.half[1] + scene.radius, box.heading]);
    if (carried > 0) for (const box of scene.carried) rows.push([box.c[0], box.c[1], box.half[0] + carried, box.half[1] + carried, box.heading]);
    const half = [scene.floor.half[0] - scene.radius, scene.floor.half[1] - scene.radius];
    const key = JSON.stringify([scene.floor, scene.y, scene.height, scene.cell, half, rows]);
    if (meshes.has(key)) return meshes.get(key);
    let built = null;
    if (half[0] > 0 && half[1] > 0) {
        const positions = [];
        const indices = [];
        const quad = (c, h, heading, y, up) => {
            const base = positions.length / 3;
            for (const [x, z] of [[-1, -1], [1, -1], [1, 1], [-1, 1]]) {
                const offset = turn([x * h[0], z * h[1]], heading);
                positions.push(c[0] + offset[0], y, c[1] + offset[1]);
            }
            indices.push(...(up ? [0, 2, 1, 0, 3, 2] : [0, 1, 2, 0, 2, 3]).map((i) => base + i));
        };
        quad(scene.floor.c, half, scene.floor.heading, scene.y, true);
        const ceiling = scene.y + 2 * CELL_HEIGHT_M;
        for (const row of rows) quad([row[0], row[1]], [row[2], row[3]], row[4], ceiling, false);
        const xs = [];
        const zs = [];
        for (let i = 0; i < 4; i++) {
            xs.push(positions[i * 3]);
            zs.push(positions[i * 3 + 2]);
        }
        const result = generateSoloNavMesh(positions, indices, {
            cs: scene.cell,
            ch: CELL_HEIGHT_M,
            walkableSlopeAngle: 45,
            walkableHeight: Math.max(3, Math.ceil(scene.height / CELL_HEIGHT_M)),
            walkableClimb: 0,
            walkableRadius: NAVMESH_DEFAULTS.erode_cells,
            maxEdgeLen: 0,
            maxSimplificationError: NAVMESH_DEFAULTS.simplify_cells,
            minRegionArea: 0,
            mergeRegionArea: 20,
            maxVertsPerPoly: 6,
            detailSampleDist: 6,
            detailSampleMaxError: 1,
            bounds: [[Math.min(...xs) - scene.cell, scene.y - CELL_HEIGHT_M, Math.min(...zs) - scene.cell], [Math.max(...xs) + scene.cell, ceiling + CELL_HEIGHT_M, Math.max(...zs) + scene.cell]],
        });
        if (result.success) built = { query: new NavMeshQuery(result.navMesh), navMesh: result.navMesh };
    }
    if (meshes.size >= NAVMESH_DEFAULTS.meshes) {
        const oldest = meshes.keys().next().value;
        const dropped = meshes.get(oldest);
        meshes.delete(oldest);
        if (dropped) {
            dropped.query.destroy();
            dropped.navMesh.destroy();
        }
    }
    meshes.set(key, built);
    return built;
}

/**
 * The corners Detour gives between two floor points on a mesh: the start, the points of the straight path through the
 * corridor between the mesh points nearest to both, the goal; null when the mesh does not join them.
 * @param {object} scene
 * @param {object} mesh meshOf()
 * @param {number[]} from [x, z]
 * @param {number[]} to [x, z]
 * @return {{points:Array<number[]>, snapped:{start_m:number, goal_m:number}}|null}
 */
function corridor(scene, mesh, from, to) {
    const halfExtents = { x: NAVMESH_DEFAULTS.snap_m, y: 4 * CELL_HEIGHT_M, z: NAVMESH_DEFAULTS.snap_m };
    const a = mesh.query.findNearestPoly({ x: from[0], y: scene.y, z: from[1] }, { halfExtents });
    const b = mesh.query.findNearestPoly({ x: to[0], y: scene.y, z: to[1] }, { halfExtents });
    if (!a.success || !b.success || !a.nearestRef || !b.nearestRef) return null;
    const found = mesh.query.findPath(a.nearestRef, b.nearestRef, a.nearestPoint, b.nearestPoint, { maxPathPolys: 1024 });
    if (!found.success || found.polys.size <= 0 || found.polys.get(found.polys.size - 1) !== b.nearestRef) return null;
    const straight = mesh.query.findStraightPath(a.nearestPoint, b.nearestPoint, found.polys, { maxStraightPathPoints: 1024 });
    if (!straight.success || straight.straightPathCount < 1) return null;
    const points = [from];
    for (let i = 0; i < straight.straightPathCount; i++) points.push([straight.straightPath.get(i * 3), straight.straightPath.get(i * 3 + 2)]);
    points.push(to);
    const kept = [points[0]];
    for (const point of points.slice(1, -1)) {
        if (distance(kept[kept.length - 1], point) > 1e-6 && distance(point, to) > 1e-6) kept.push(point);
    }
    kept.push(to);
    return { points: kept, snapped: { start_m: round6(distance(from, [a.nearestPoint.x, a.nearestPoint.z])), goal_m: round6(distance(to, [b.nearestPoint.x, b.nearestPoint.z])) } };
}

/**
 * The corners of a path held to the exact rule: null when a segment of it is not clear, else the path with every
 * corner a clear chord skips removed (from each corner, the farthest one it reaches in a clear straight line).
 * @param {object} scene
 * @param {Array<number[]>} points
 * @param {number} carried
 * @return {Array<number[]>|null}
 */
function pulled(scene, points, carried) {
    for (let i = 1; i < points.length; i++) {
        if (walking(scene, points[i - 1], points[i], carried) !== null) return null;
        if (i < points.length - 1 && standing(scene, points[i]) !== null) return null;
    }
    const out = [points[0]];
    let at = 0;
    while (at < points.length - 1) {
        let next = at + 1;
        for (let j = points.length - 1; j > at + 1; j--) {
            if (walking(scene, points[at], points[j], carried) === null) {
                next = j;
                break;
            }
        }
        out.push(points[next]);
        at = next;
    }
    return out;
}

/**
 * The waypoints of a carry and the heading the engine gives the walker at each (see the module comment).
 * @param {Array<number[]>} corners the corners of the path
 * @param {number|null} startHeading
 * @param {number|null} goalHeading
 * @param {number} stretch turn_m
 * @return {{points:Array<number[]>, headings:number[], unchecked:string[]}}
 */
function carryMotion(corners, startHeading, goalHeading, stretch) {
    const points = [corners[0]];
    for (let i = 1; i < corners.length; i++) {
        const a = corners[i - 1];
        const b = corners[i];
        const length = distance(a, b);
        const at = (d) => [a[0] + (b[0] - a[0]) * d / length, a[1] + (b[1] - a[1]) * d / length];
        if (length > 0.05) {
            const first = i === 1;
            const lead = Math.min(stretch, length / (first ? 3 : 2));
            if (first) points.push(at(lead));
            if (length - lead > (first ? lead : 0) + 1e-6) points.push(at(length - lead));
        }
        points.push(b);
    }
    const headings = [];
    const unchecked = [];
    const along = (k) => azimuth(points[k], points[k + 1]);
    if (startHeading === null) unchecked.push('start_turn');
    if (goalHeading === null) unchecked.push('goal_turn');
    headings.push(startHeading === null ? along(0) : startHeading);
    for (let k = 1; k < points.length - 1; k++) headings.push(nearest(headings[k - 1], along(k)));
    headings.push(nearest(headings[headings.length - 1], goalHeading === null ? along(points.length - 2) : goalHeading));
    return { points, headings, unchecked };
}

/**
 * The carried box swept along the motion of a carry: where it first meets a box of the set, and how near it comes.
 * @param {object} scene
 * @param {{points:Array<number[]>, headings:number[]}} motion
 * @return {{feasible:boolean, blocked:object|null, least:number|null, at:object|null}}
 */
function carrySweep(scene, motion) {
    const load = scene.load;
    let least = null;
    let where = null;
    for (let k = 0; k + 1 < motion.points.length; k++) {
        const a = motion.points[k];
        const b = motion.points[k + 1];
        const h0 = motion.headings[k];
        const h1 = motion.headings[k + 1];
        const steps = Math.max(1, Math.ceil(distance(a, b) / NAVMESH_DEFAULTS.sample_m), Math.ceil(Math.abs(h1 - h0) / NAVMESH_DEFAULTS.sample_deg));
        const slack = distance(a, b) / steps / 2 + load.reach * Math.sin(Math.abs(h1 - h0) / steps / 2 * Math.PI / 180);
        for (let i = k === 0 ? 0 : 1; i <= steps; i++) {
            const s = i / steps;
            const heading = h0 + (h1 - h0) * s;
            const root = [a[0] + (b[0] - a[0]) * s, a[1] + (b[1] - a[1]) * s];
            const offset = turn(load.offset, heading);
            const held = { c: [root[0] + offset[0], root[1] + offset[1]], half: load.half, heading };
            const swept = { c: held.c, half: [load.half[0] + slack, load.half[1] + slack], heading };
            for (const box of scene.carried) {
                if (boxesOverlap(swept, box)) {
                    return { feasible: false, blocked: { obstacle: box.id, segment: k, share: round6(s), position: [round6(root[0]), round6(root[1])], heading_deg: round6(heading) }, least: 0, at: { segment: k, obstacle: box.id } };
                }
                const gap = boxDistance(held, box);
                if (least === null || gap < least) {
                    least = gap;
                    where = { segment: k, obstacle: box.id };
                }
            }
        }
    }
    return { feasible: true, blocked: null, least, at: where };
}

/**
 * @param {object} scene
 * @param {Array<number[]>} points
 * @return {{body_m:number|null, body_at:object|null, floor_m:number}} how near the axis of the walk comes to a box of the body and to the edge of the floor
 */
function bodyClearance(scene, points) {
    let least = null;
    let where = null;
    let floor = Infinity;
    for (let i = 0; i < points.length; i++) {
        floor = Math.min(floor, floorMargin(scene, points[i]));
        if (i === 0) continue;
        for (const box of scene.body) {
            const gap = segmentDistance(points[i - 1], points[i], box);
            if (least === null || gap < least) {
                least = gap;
                where = { segment: i - 1, obstacle: box.id };
            }
        }
    }
    return { body_m: least === null ? null : round6(least), body_at: where, floor_m: round6(floor) };
}

/**
 * One walk on a set.
 * @param {object} scene
 * @param {{id:string|null, start:object, goal:object}} query
 * @return {object} a row of `paths`
 */
function walk(scene, query) {
    const { start, goal } = query;
    const id = query.id;
    const direct = round6(distance(start.p, goal.p));
    const fail = (reason, extra = {}) => ({ id, ok: false, reason, blocked_by: null, direct_m: direct, ...extra });
    const startHit = standing(scene, start.p);
    if (startHit !== null) return fail('start_blocked', { blocked_by: startHit });
    const goalHit = standing(scene, goal.p);
    if (goalHit !== null) return fail('goal_blocked', { blocked_by: goalHit });
    const load = scene.load;
    const attempts = load ? [['straight', 'lane', load.lane], ['navmesh', 'lane', load.lane], ['navmesh', 'free_turn', load.reach], ['navmesh', 'body_path', 0]] : [['straight', null, 0], ['navmesh', null, 0]];
    let last = fail('no_path', { blocked_by: walking(scene, start.p, goal.p, 0) });
    for (const [source, mode, carried] of attempts) {
        let found = null;
        if (source === 'straight') {
            found = { points: [start.p, goal.p], snapped: { start_m: 0, goal_m: 0 } };
        } else {
            const mesh = meshOf(scene, carried);
            found = mesh ? corridor(scene, mesh, start.p, goal.p) : null;
            if (found === null) continue;
        }
        const corners = direct <= 1e-9 ? [start.p, goal.p] : pulled(scene, found.points, carried);
        if (corners === null) {
            if (source === 'navmesh') last = fail('navmesh_unverified', { blocked_by: found.points.slice(1).map((point, i) => walking(scene, found.points[i], point, carried)).find((hit) => hit !== null) ?? null });
            continue;
        }
        let points = corners;
        let carry = null;
        if (load) {
            const motion = carryMotion(corners, start.heading, goal.heading, load.turn);
            const swept = carrySweep(scene, motion);
            if (!swept.feasible) {
                last = fail('load_blocked', { blocked_by: swept.blocked.obstacle, load: { feasible: false, mode, inflate_m: round6(carried), blocked: swept.blocked } });
                continue;
            }
            points = motion.points;
            const turns = [];
            for (let k = 0; k + 1 < motion.headings.length; k++) {
                if (Math.abs(motion.headings[k + 1] - motion.headings[k]) > 0.5) turns.push({ from_waypoint: k, to_waypoint: k + 1, from_deg: round6(motion.headings[k]), to_deg: round6(motion.headings[k + 1]), over_m: round6(distance(motion.points[k], motion.points[k + 1])) });
            }
            carry = { mode, inflate_m: round6(carried), headings_deg: motion.headings.map(round6), turns, unchecked: motion.unchecked, least: swept.least, at: swept.at };
        }
        let length = 0;
        for (let i = 1; i < points.length; i++) length += distance(points[i - 1], points[i]);
        return {
            id,
            ok: true,
            source,
            waypoints: points.map((point, i) => [round6(point[0]), round6(i === points.length - 1 ? goal.y : start.y), round6(point[1])]),
            length_m: round6(length),
            direct_m: direct,
            clearance: { ...bodyClearance(scene, points), load_m: carry && carry.least !== null ? round6(carry.least) : null, load_at: carry ? carry.at : null },
            load: carry ? { feasible: true, mode: carry.mode, inflate_m: carry.inflate_m, headings_deg: carry.headings_deg, turns: carry.turns, unchecked: carry.unchecked } : null,
            snapped: found.snapped,
        };
    }
    return last;
}

/**
 * The paths of a `moto-3d-navmesh-input-v1` input.
 * @param {object} input see the module comment
 * @return {{format:string, ok:boolean, engine?:object, paths:Array<object>, error?:string}}
 */
export function navmeshPaths(input) {
    const scene = readScene(input);
    const queries = [];
    if (scene !== null) {
        const rows = Array.isArray(input.queries) ? input.queries : [{ id: null, start: input.start, goal: input.goal }];
        for (const [index, row] of rows.entries()) {
            const start = isObject(row) ? place(row.start) : null;
            const goal = isObject(row) ? place(row.goal) : null;
            if (start === null || goal === null) {
                queries.length = 0;
                break;
            }
            queries.push({ id: typeof row.id === 'string' ? row.id : (rows.length > 1 ? String(index) : null), start, goal });
        }
    }
    if (scene === null || queries.length === 0) return { format: NAVMESH_FORMAT, ok: false, paths: [], error: 'not a navmesh input' };
    const paths = queries.map((query) => walk(scene, query));
    return {
        format: NAVMESH_FORMAT,
        ok: paths.every((path) => path.ok),
        engine: { name: 'recast-navigation', version: NAVMESH_ENGINE, cell_m: scene.cell, erode_cells: NAVMESH_DEFAULTS.erode_cells, radius_m: scene.radius, height_m: scene.height },
        paths,
    };
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
    let input = null;
    try {
        input = JSON.parse(readFileSync(process.argv[2], 'utf8'));
    } catch (error) {
        input = null;
    }
    if (isObject(input) && input.format === NAVMESH_INPUT_FORMAT) {
        const result = navmeshPaths(input);
        process.stdout.write(JSON.stringify(result) + '\n');
        process.exitCode = result.error ? 2 : 0;
    } else {
        try { process.stdout.write(JSON.stringify(findNavPath(input))+'\n'); }
        catch (e) { process.stderr.write(e.message+'\n'); process.exitCode = 2; }
    }
}
