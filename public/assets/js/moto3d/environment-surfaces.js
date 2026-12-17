import * as THREE from '../../vendor/three/three.module.js';
import { grain, normals, series, texture } from './finishes.js';

/**
 * What the environment of a floor plan (moto-environment-v1) is drawn with beyond its components: the materials of the
 * finishes its plan names, walls cut where the openings are, the ceiling and frames of a room and the terrain of an open
 * place. Everything is computed from the instance and fixed numbers — no image file, no chance — so one environment gives
 * the same picture from every camera, in the viewer, the Studio and an export.
 */

/**
 * The look of each finish of the catalogue: roughness, metalness, and the pattern of its surface with the metres one
 * picture of it covers.
 * @var {Object<string, {roughness:number, metalness:number, pattern?:string, tile?:number|number[], depth?:number}>}
 */
export const SET_FINISHES = Object.freeze({
    wood: { roughness: 0.62, metalness: 0, pattern: 'planks', tile: 0.72, depth: 0.5 },
    metal: { roughness: 0.42, metalness: 0.65, pattern: 'fine', tile: 0.25, depth: 0.12 },
    painted: { roughness: 0.6, metalness: 0.05, pattern: 'fine', tile: 0.4, depth: 0.15 },
    concrete: { roughness: 0.9, metalness: 0, pattern: 'coarse', tile: 1.6, depth: 0.22 },
    masonry: { roughness: 0.92, metalness: 0, pattern: 'bricks', tile: [0.96, 0.6], depth: 0.9 },
    plaster: { roughness: 0.94, metalness: 0, pattern: 'fine', tile: 0.8, depth: 0.2 },
    glass: { roughness: 0.08, metalness: 0 },
    fabric: { roughness: 0.96, metalness: 0, pattern: 'fine', tile: 0.12, depth: 0.5 },
    leather: { roughness: 0.6, metalness: 0, pattern: 'fine', tile: 0.15, depth: 0.5 },
    rubber: { roughness: 0.88, metalness: 0, pattern: 'fine', tile: 0.1, depth: 0.4 },
    plastic: { roughness: 0.5, metalness: 0 },
    paper: { roughness: 0.95, metalness: 0 },
    sand: { roughness: 1, metalness: 0, pattern: 'ripples', tile: 1.8, depth: 0.7 },
    gravel: { roughness: 1, metalness: 0, pattern: 'coarse', tile: 0.7, depth: 1 },
    asphalt: { roughness: 0.95, metalness: 0, pattern: 'coarse', tile: 0.5, depth: 0.5 },
    earth: { roughness: 1, metalness: 0, pattern: 'coarse', tile: 2.2, depth: 0.7 },
    grass: { roughness: 1, metalness: 0, pattern: 'coarse', tile: 0.6, depth: 1 },
    stone: { roughness: 0.9, metalness: 0, pattern: 'coarse', tile: 1.2, depth: 0.6 },
    water: { roughness: 0.08, metalness: 0.1, pattern: 'ripples', tile: 2.4, depth: 0.25 },
});

/** @var {number} pixels on a side of a pattern */
const SIZE = 256;

/** @var {Object<string, function(): Float32Array>} the heights of each pattern, in pixels, repeating at its edges */
const PATTERNS = {
    fine: () => grain(SIZE, 41, 1, 1.1),
    coarse: () => {
        const large = grain(SIZE, 59, 6, 1.6);
        return grain(SIZE, 67, 1, 1.6).map((value, index) => value + large[index]);
    },
    ripples: () => {
        const drift = grain(SIZE, 71, 9, 7);
        return Float32Array.from({ length: SIZE * SIZE }, (_, index) => 1.6 * Math.sin(((Math.floor(index / SIZE) + drift[index]) * 2 * Math.PI * 9) / SIZE));
    },
    planks: () => {
        const next = series(83);
        const boards = 6;
        const streaks = Float32Array.from({ length: SIZE }, () => next() * 0.5);
        const wide = SIZE / boards;
        return Float32Array.from({ length: SIZE * SIZE }, (_, index) => {
            const y = Math.floor(index / SIZE);
            return (y % wide < 1.6 ? -3 : 0) + streaks[y];
        });
    },
    bricks: () => {
        const grains = grain(SIZE, 97, 2, 0.6);
        return Float32Array.from({ length: SIZE * SIZE }, (_, index) => {
            const y = Math.floor(index / SIZE);
            const course = Math.floor(y / 32);
            const x = (index % SIZE) + (course % 2) * 32;
            return (y % 32 < 3 || x % 64 < 3 ? -3 : 0) + grains[index];
        });
    },
};

/**
 * @param {string} name a key of PATTERNS
 * @param {number|number[]} tile metres one picture covers
 * @return {{normalMap:THREE.DataTexture, map:THREE.DataTexture}} the relief of the pattern and its light and dark
 */
function pattern(name, tile) {
    const key = `set-${name}-${[tile].flat().join('x')}`;
    let heights = null;
    const of = () => { heights = heights || PATTERNS[name](); return heights; };
    return {
        normalMap: texture(`${key}-normal`, SIZE, (data) => normals(data, of(), SIZE), { tile }),
        map: texture(`${key}-shade`, SIZE, (data) => {
            of().forEach((height, index) => {
                const value = Math.round(255 * Math.min(1, Math.max(0.55, 0.93 + height * 0.05)));
                data.set([value, value, value, 255], index * 4);
            });
        }, { tile, color: true }),
    };
}

/**
 * The material of a component: the finish and colour its plan names, else the colour the builder of its type has always used.
 * @param {{finish?:string, color?:string|null}} params
 * @param {{color:string, roughness?:number, metalness?:number}} usual what the builder uses when the plan names nothing
 * @return {THREE.MeshStandardMaterial}
 */
export function setSurface(params, usual) {
    const finish = params && SET_FINISHES[params.finish] ? SET_FINISHES[params.finish] : null;
    const color = (params && params.color) || usual.color;
    if (!finish) return new THREE.MeshStandardMaterial({ color: new THREE.Color(color), roughness: usual.roughness ?? 0.85, metalness: usual.metalness ?? 0.05 });
    const material = new THREE.MeshStandardMaterial({ color: new THREE.Color(color), roughness: finish.roughness, metalness: finish.metalness, ...(finish.pattern ? pattern(finish.pattern, finish.tile) : {}) });
    if (finish.pattern) material.normalScale.set(finish.depth, finish.depth);
    if (params.finish === 'glass') Object.assign(material, { transparent: true, opacity: 0.35 });
    material.userData.finish = params.finish;
    return material;
}

/**
 * Writes the texture coordinates of a geometry in metres, read from the two axes each face lies along, so a pattern has
 * its real size on every box, wall and ground.
 * @param {THREE.BufferGeometry} geometry with normals
 * @return {THREE.BufferGeometry} the same geometry
 */
export function metreUv(geometry) {
    const at = geometry.attributes.position;
    const normal = geometry.attributes.normal;
    const uv = new Float32Array(at.count * 2);
    for (let index = 0; index < at.count; index++) {
        const [x, y, z] = [Math.abs(normal.getX(index)), Math.abs(normal.getY(index)), Math.abs(normal.getZ(index))];
        const flat = y >= x && y >= z;
        uv.set(flat ? [at.getX(index), at.getZ(index)] : [x > z ? at.getZ(index) : at.getX(index), at.getY(index)], index * 2);
    }
    geometry.setAttribute('uv', new THREE.BufferAttribute(uv, 2));
    return geometry;
}

/**
 * The solid pieces of a wall around its openings, in the frame of the wall: x along it from its middle, y up.
 * @param {{id:string, position:number[], size:number[], heading_deg?:number}} wall
 * @param {Array<{wall:string, offset_m:number, width_m:number, height_m:number, sill_m:number}>} openings offset_m from the west end of the north and south walls, from the south end of the others
 * @return {Array<{x:number, y:number, width:number, height:number}>} rectangles by centre x and base y that cover the wall and leave every opening free, none of them overlapping
 */
export function wallPieces(wall, openings) {
    const [length, height] = wall.size;
    const heading = ((wall.heading_deg || 0) * Math.PI) / 180;
    // The local axis runs west to east or south to north, or the other way round, by the heading of the wall.
    const way = Math.abs(Math.cos(heading)) > 0.5 ? Math.sign(Math.cos(heading)) : Math.sign(Math.sin(heading));
    const holes = openings.filter((opening) => opening.wall === wall.id).map((opening) => {
        const from = opening.offset_m - length / 2;
        const ends = [from * way, (from + opening.width_m) * way].sort((a, b) => a - b);
        return { left: Math.max(ends[0], -length / 2), right: Math.min(ends[1], length / 2), bottom: Math.max(opening.sill_m, 0), top: Math.min(opening.sill_m + opening.height_m, height) };
    }).filter((hole) => hole.right - hole.left > 1e-6 && hole.top - hole.bottom > 1e-6);
    const cuts = [...new Set([-length / 2, length / 2, ...holes.flatMap((hole) => [hole.left, hole.right])])].sort((a, b) => a - b);
    const pieces = [];
    for (let index = 1; index < cuts.length; index++) {
        const [left, right] = [cuts[index - 1], cuts[index]];
        if (right - left < 1e-6) continue;
        const middle = (left + right) / 2;
        let base = 0;
        for (const hole of holes.filter((item) => item.left < middle && item.right > middle).sort((a, b) => a.bottom - b.bottom)) {
            if (hole.bottom - base > 1e-6) pieces.push({ x: middle, y: base, width: right - left, height: hole.bottom - base });
            base = Math.max(base, hole.top);
        }
        if (height - base > 1e-6) pieces.push({ x: middle, y: base, width: right - left, height: height - base });
    }
    return pieces;
}

/** @var {number} steps of a ridge along it and across it at most */
const RELIEF_STEPS = Object.freeze({ along: 160, across: 64 });

/**
 * @param {number} seed
 * @param {number} waves how many waves the longest of the three has from end to end
 * @return {function(number): number} a smooth line from 0 to 1 over 0…1, the same for the same seed
 */
function swell(seed, waves) {
    const next = series((seed % 2147483646) + 1);
    next();
    const parts = [[1, waves], [0.55, waves * 2.3], [0.3, waves * 4.9]].map(([strength, count]) => ({ strength, count, phase: next() * 2 * Math.PI }));
    const total = parts.reduce((sum, part) => sum + part.strength, 0);
    return (t) => 0.5 + parts.reduce((sum, part) => sum + part.strength * Math.sin(t * 2 * Math.PI * part.count + part.phase), 0) / total / 2;
}

/**
 * The heights of a strip of dunes or hills: one ridge along its run whose crest wanders and rises and falls, a long slope
 * on one side and, for dunes, a steep slip face on the other, reaching height_m at its highest and 0 at its edges.
 * @param {{kind:string, runs:string, size:number[], height_m:number, seed:number}} strip
 * @return {{columns:number, rows:number, heights:Float32Array}} heights row by row, columns along world X, rows along world Z
 */
export function reliefHeights(strip) {
    const eastWest = strip.runs === 'east-west';
    const along = Math.max(8, Math.min(RELIEF_STEPS.along, Math.ceil((eastWest ? strip.size[0] : strip.size[1]) / 1.2)));
    const across = Math.max(8, Math.min(RELIEF_STEPS.across, Math.ceil((eastWest ? strip.size[1] : strip.size[0]) / 0.8)));
    const length = eastWest ? strip.size[0] : strip.size[1];
    const crest = swell(strip.seed, Math.max(1, length / 90));
    const rise = swell(strip.seed + 7, Math.max(1.5, length / 45));
    const ease = (t) => t * t * (3 - 2 * t);
    const heights = new Float32Array((eastWest ? (along + 1) * (across + 1) : (across + 1) * (along + 1)));
    const columns = (eastWest ? along : across) + 1;
    let top = 0;
    for (let i = 0; i <= along; i++) {
        const s = i / along;
        const line = strip.kind === 'dunes' ? 0.42 + 0.3 * crest(s) : 0.4 + 0.2 * crest(s);
        const high = (0.55 + 0.45 * rise(s)) * ease(Math.min(1, Math.min(s, 1 - s) / 0.06));
        for (let j = 0; j <= across; j++) {
            const u = j / across;
            const slope = u <= line ? ease(u / line) : (strip.kind === 'dunes' ? Math.pow((1 - u) / (1 - line), 1.15) : ease((1 - u) / (1 - line)));
            const height = high * Math.max(0, slope);
            heights[eastWest ? j * columns + i : i * columns + j] = height;
            top = Math.max(top, height);
        }
    }
    const scale = top > 0 ? strip.height_m / top : 0;
    for (let index = 0; index < heights.length; index++) heights[index] *= scale;
    return { columns, rows: heights.length / columns, heights };
}

/** @var {Object<string, number>} which flat strip lies over which where two meet */
const LAYERS = Object.freeze({ ground: 1, water: 2, shoulder: 3, road: 4, dunes: 0, hills: 0 });

/** @var {Object<string, string>} the colour of a strip whose material could not be read */
const USUAL_GROUND = Object.freeze({ road: '#4b4b4c', shoulder: '#8d8069', ground: '#a9987c', dunes: '#cdb285', hills: '#8f8566', water: '#56707c' });

/**
 * One strip of the terrain on the world floor.
 * @param {{id:string, kind:string, runs:string, center:number[], size:number[], height_m:number, seed:number, finish?:string, color?:string|null}} strip
 * @return {THREE.Mesh}
 */
export function buildTerrain(strip) {
    const [width, depth] = strip.size;
    const raised = strip.height_m > 0;
    const relief = raised ? reliefHeights(strip) : null;
    const geometry = new THREE.PlaneGeometry(width, depth, relief ? relief.columns - 1 : 1, relief ? relief.rows - 1 : 1);
    geometry.rotateX(-Math.PI / 2);
    if (relief) {
        relief.heights.forEach((height, index) => geometry.attributes.position.setY(index, height));
        geometry.computeVertexNormals();
    }
    const uv = new Float32Array(geometry.attributes.position.count * 2);
    for (let index = 0; index < uv.length / 2; index++) uv.set([geometry.attributes.position.getX(index), geometry.attributes.position.getZ(index)], index * 2);
    geometry.setAttribute('uv', new THREE.BufferAttribute(uv, 2));
    const material = setSurface(strip, { color: USUAL_GROUND[strip.kind] || '#a9987c', roughness: 1, metalness: 0 });
    // Flat strips lie on the floor: each is drawn over the one below it instead of being lifted off the ground.
    const layer = LAYERS[strip.kind] ?? 1;
    Object.assign(material, { polygonOffset: true, polygonOffsetFactor: -layer, polygonOffsetUnits: -4 * layer });
    const ground = new THREE.Mesh(geometry, material);
    ground.name = `terrain:${strip.id}`;
    ground.userData = { terrain_id: strip.id, type: strip.kind };
    ground.position.set(strip.center[0], 0.001 * layer, strip.center[1]);
    ground.castShadow = raised;
    ground.receiveShadow = true;
    return ground;
}

/**
 * The ceiling of a room or a frame across it.
 * @param {{id:string, kind:string, boxes:Array<{position:number[], size:number[]}>, finish?:string, color?:string|null}} part
 * @return {THREE.Group}
 */
export function buildStructure(part) {
    const group = new THREE.Group();
    group.name = `structure:${part.id}`;
    group.userData = { structure_id: part.id, type: part.kind };
    const material = setSurface(part, part.kind === 'ceiling' ? { color: '#dcdad4', roughness: 0.95 } : { color: '#5d646b', roughness: 0.55, metalness: 0.4 });
    for (const box of part.boxes) {
        const piece = new THREE.Mesh(metreUv(new THREE.BoxGeometry(...box.size)), material);
        piece.position.set(box.position[0], box.position[1] + box.size[1] / 2, box.position[2]);
        piece.castShadow = true;
        piece.receiveShadow = true;
        group.add(piece);
    }
    return group;
}

/** @var {number} metres the ground goes on past the place, to the far plane of the stage camera */
const BEYOND_M = 420;

/**
 * The ground past the edges of the place: what an open place stands on to the horizon, and what an opening looks out on.
 * @param {number[]} middle world x, z of the place
 * @param {{finish?:string, color?:string|null}} params the material of the floor for an open place, nothing for a room
 * @return {THREE.Mesh}
 */
export function buildBeyond(middle, params) {
    const geometry = new THREE.PlaneGeometry(BEYOND_M, BEYOND_M);
    geometry.rotateX(-Math.PI / 2);
    const ground = new THREE.Mesh(metreUv(geometry), setSurface(params, { color: '#a8a296', roughness: 1, metalness: 0 }));
    ground.name = 'ground_beyond';
    ground.position.set(middle[0], -0.04, middle[1]);
    ground.receiveShadow = true;
    return ground;
}
