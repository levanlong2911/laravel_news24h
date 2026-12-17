import * as THREE from '../../vendor/three/three.module.js';

/**
 * The finishes of `Moto3DModel@1.1.0`: what the surface of a material is made like (`material.finish`). The colour, the
 * roughness and the metalness stay the numbers of the model; a finish adds the clear coat, the transparency and the
 * texture. Every texture is computed here from fixed numbers (no image file, no DOM, no chance), so the same model gives
 * the same picture everywhere, in Node too. Texture coordinates are metres on the surface (generators.js), except the
 * tyre tread, whose picture covers the whole profile of the tyre once across and a whole number of times around.
 * The textures are shared by every model of the page and are never freed with one of them.
 */

/** @var {string[]} the finishes a material may name; the enum of the released schema */
export const FINISHES = ['plain', 'gloss', 'powder', 'cast', 'brushed', 'machined', 'leather', 'rubber', 'tread', 'glass', 'lens'];

/** @var {number} the share of light a clear glass lets through is 1 - this: below .5, so the masks look through it (render-passes.js) */
export const GLASS_OPACITY = 0.22;

/** @var {number} metres around the tyre one tread picture covers */
export const TREAD_TILE_M = 0.17;

/** @var {Map<string, THREE.DataTexture>} */
const textures = new Map();

/**
 * @param {number} seed
 * @return {function(): number} a fixed series of numbers in [0, 1)
 */
export function series(seed) {
    let value = seed;
    return () => {
        value = (value * 16807) % 2147483647;
        return value / 2147483647;
    };
}

/**
 * @param {string} key
 * @param {number} size side of the picture in pixels
 * @param {function(Uint8Array): void} fill writes RGBA bytes
 * @param {{tile:number|number[], color?:boolean}} options tile: metres one picture covers
 * @return {THREE.DataTexture}
 */
export function texture(key, size, fill, options) {
    if (textures.has(key)) return textures.get(key);
    const data = new Uint8Array(size * size * 4);
    fill(data);
    const made = new THREE.DataTexture(data, size, size, THREE.RGBAFormat);
    made.name = `finish-${key}`;
    made.wrapS = THREE.RepeatWrapping;
    made.wrapT = THREE.RepeatWrapping;
    const [u, v] = Array.isArray(options.tile) ? options.tile : [options.tile, options.tile];
    made.repeat.set(1 / u, 1 / v);
    made.magFilter = THREE.LinearFilter;
    made.minFilter = THREE.LinearMipmapLinearFilter;
    made.generateMipmaps = true;
    made.anisotropy = 8;
    if (options.color) made.colorSpace = THREE.SRGBColorSpace;
    made.needsUpdate = true;
    textures.set(key, made);
    return made;
}

/**
 * Writes the normal map of a height field that repeats.
 * @param {Uint8Array} data
 * @param {Float32Array} height size × size, in pixels of height
 * @param {number} size
 * @return {void}
 */
export function normals(data, height, size) {
    const at = (x, y) => height[((y + size) % size) * size + ((x + size) % size)];
    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const nx = (at(x - 1, y) - at(x + 1, y)) / 2;
            const ny = (at(x, y - 1) - at(x, y + 1)) / 2;
            const length = Math.hypot(nx, ny, 1);
            data.set([Math.round(((nx / length) * 0.5 + 0.5) * 255), Math.round(((ny / length) * 0.5 + 0.5) * 255), Math.round(((1 / length) * 0.5 + 0.5) * 255), 255], (y * size + x) * 4);
        }
    }
}

/**
 * Random heights, each smoothed over its neighbours, that repeat.
 * @param {number} size
 * @param {number} seed
 * @param {number} passes how many times the heights are smoothed
 * @param {number} strength pixels of height
 * @return {Float32Array}
 */
export function grain(size, seed, passes, strength) {
    const next = series(seed);
    let field = Float32Array.from({ length: size * size }, () => next() - 0.5);
    for (let pass = 0; pass < passes; pass++) {
        const smooth = new Float32Array(size * size);
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                let sum = 0;
                for (let j = -1; j <= 1; j++) for (let i = -1; i <= 1; i++) sum += field[((y + j + size) % size) * size + ((x + i + size) % size)];
                smooth[y * size + x] = sum / 9;
            }
        }
        field = smooth;
    }
    let top = 0;
    for (const value of field) top = Math.max(top, Math.abs(value));
    return field.map((value) => (value / (top || 1)) * strength);
}

/** @return {THREE.DataTexture} fine streaks along u: roughness in green, full metalness in blue */
function brushedMap() {
    const size = 256;
    return texture('brushed', size, (data) => {
        const next = series(11);
        for (let y = 0; y < size; y++) {
            const line = 0.72 + 0.28 * next();
            let drift = 0;
            for (let x = 0; x < size; x++) {
                drift = drift * 0.96 + (next() - 0.5) * 0.05;
                data.set([255, Math.round(255 * Math.min(1, Math.max(0.5, line + drift))), 255, 255], (y * size + x) * 4);
            }
        }
    }, { tile: [0.2, 0.05] });
}

/** @return {THREE.DataTexture} */
function castNormal() {
    return texture('cast', 256, (data) => normals(data, grain(256, 23, 2, 2.2), 256), { tile: 0.06 });
}

/** @return {THREE.DataTexture} */
function powderNormal() {
    return texture('powder', 256, (data) => normals(data, grain(256, 37, 1, 0.9), 256), { tile: 0.035 });
}

/** @return {THREE.DataTexture} the creases between the cells of a hide */
function leatherNormal() {
    const size = 256;
    return texture('leather', size, (data) => {
        const next = series(53);
        const cells = 22;
        const points = Array.from({ length: cells * cells }, (_, i) => [((i % cells) + 0.1 + 0.8 * next()) * (size / cells), (Math.floor(i / cells) + 0.1 + 0.8 * next()) * (size / cells)]);
        const height = new Float32Array(size * size);
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                const cx = Math.floor((x * cells) / size);
                const cy = Math.floor((y * cells) / size);
                let first = Infinity;
                let second = Infinity;
                for (let j = -1; j <= 1; j++) {
                    for (let i = -1; i <= 1; i++) {
                        const point = points[((cy + j + cells) % cells) * cells + ((cx + i + cells) % cells)];
                        let dx = Math.abs(point[0] - x);
                        let dy = Math.abs(point[1] - y);
                        if (dx > size / 2) dx = size - dx;
                        if (dy > size / 2) dy = size - dy;
                        const distance = Math.hypot(dx, dy);
                        if (distance < first) { second = first; first = distance; } else if (distance < second) second = distance;
                    }
                }
                height[y * size + x] = 2.4 * Math.min(1, (second - first) / 3.2);
            }
        }
        normals(data, height, size);
    }, { tile: 0.075 });
}

/**
 * How deep the tread is cut at a point of its picture: u around the tyre, v across it, the crown at .5. Curved grooves run
 * from beside the crown to the shoulders, the two sides half a step apart; the sidewalls are smooth.
 * @param {number} u 0…1
 * @param {number} v 0…1
 * @return {number} 0 the rubber, 1 the bottom of a groove
 */
function groove(u, v) {
    const side = v < 0.5 ? 0 : 0.5;
    const from = Math.abs(v - 0.5);
    if (from > 0.27) return 0;
    let deep = 0;
    for (const [start, length, sweep, width] of [[0.02, 0.23, 0.34, 0.042], [0.1, 0.15, 0.3, 0.026]]) {
        const along = (from - start) / length;
        if (along < -0.02 || along > 1.02) continue;
        const centre = side + (width > 0.03 ? 0 : 0.27) + sweep * Math.max(0, along) ** 1.35;
        let distance = Math.abs(u - centre) % 1;
        if (distance > 0.5) distance = 1 - distance;
        deep = Math.max(deep, Math.min(1, Math.max(0, (width - distance) / 0.012)));
    }
    return deep;
}

/** @return {THREE.DataTexture} */
function treadNormal() {
    const size = 512;
    return texture('tread-normal', size, (data) => {
        const height = new Float32Array(size * size);
        for (let y = 0; y < size; y++) for (let x = 0; x < size; x++) height[y * size + x] = -4 * groove((x + 0.5) / size, (y + 0.5) / size);
        normals(data, height, size);
    }, { tile: 1 });
}

/** @return {THREE.DataTexture} the same grooves, darker */
function treadColour() {
    const size = 512;
    return texture('tread-colour', size, (data) => {
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                const value = Math.round(255 * (1 - 0.72 * groove((x + 0.5) / size, (y + 0.5) / size)));
                data.set([value, value, value, 255], (y * size + x) * 4);
            }
        }
    }, { tile: 1, color: true });
}

/** @var {Object<string, function(): object>} what each finish adds to the numbers of the material */
const ADDED = {
    plain: () => ({}),
    gloss: () => ({ physical: true, clearcoat: 1, clearcoatRoughness: 0.05 }),
    powder: () => ({ normalMap: powderNormal(), normalScale: 0.35 }),
    cast: () => ({ normalMap: castNormal(), normalScale: 0.4 }),
    brushed: () => ({ roughnessMap: brushedMap(), metalnessMap: brushedMap() }),
    machined: () => ({}),
    leather: () => ({ normalMap: leatherNormal(), normalScale: 0.75 }),
    rubber: () => ({ normalMap: powderNormal(), normalScale: 0.5 }),
    tread: () => ({ map: treadColour(), normalMap: treadNormal(), normalScale: 1 }),
    glass: () => ({ physical: true, clearcoat: 1, clearcoatRoughness: 0.02, transparent: true, opacity: GLASS_OPACITY, depthWrite: false }),
    lens: () => ({ physical: true, clearcoat: 1, clearcoatRoughness: 0.03 }),
};

/**
 * @param {{color:string, roughness:number, metalness:number, label?:string, finish?:string}} spec a material of the model
 * @param {string} name used when the material has no label
 * @return {THREE.MeshStandardMaterial}
 */
export function finishMaterial(spec, name) {
    const added = (ADDED[spec.finish] || ADDED.plain)();
    const { physical, normalScale, ...rest } = added;
    const numbers = { color: new THREE.Color(spec.color), roughness: spec.roughness, metalness: spec.metalness, side: THREE.DoubleSide, ...rest };
    const material = physical ? new THREE.MeshPhysicalMaterial(numbers) : new THREE.MeshStandardMaterial(numbers);
    if (normalScale) material.normalScale.set(normalScale, normalScale);
    material.name = spec.label || name;
    material.userData.finish = spec.finish || 'plain';
    return material;
}
