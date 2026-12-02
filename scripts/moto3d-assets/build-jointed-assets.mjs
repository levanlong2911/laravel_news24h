#!/usr/bin/env node
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Builds the jointed models of the 3D asset store that are made here (Moto3DAssetCatalog-1.0.0.json, records whose
 * source.build.script is this file) from jointed-assets.build.json: every model is a tree of named nodes, each node a set
 * of boxes of one material each in the frame of the node (metres, +Y up, the front of the model to +Z, the origin of the
 * model at the centre of its footprint on the floor). A moving node has its origin on its hinge line or at its rest
 * place, so the joint of its record turns or moves that node alone. The output is a GLB of glTF 2.0 (one buffer, plain
 * PBR factors, no texture, no extension, triangles) written byte for byte the same on every run: no time, no random
 * value, no machine name. Without --write it compares with the files under --root and changes nothing; with --write it
 * writes them there.
 *
 * Usage: node scripts/moto3d-assets/build-jointed-assets.mjs [--root=<asset root>] [--only=<file>] [--write] [--spec=<file>]
 * Exit code 0 when every file is the one the spec gives (or was written), 1 otherwise.
 */

/** @var {string} */
const REPO = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

/**
 * @param {string[]} argv
 * @return {{root:string, only:string, write:boolean, spec:string}}
 */
function options(argv) {
    const value = (name) => {
        const found = argv.find((arg) => arg.startsWith(`--${name}=`));
        return found ? found.slice(name.length + 3) : null;
    };
    return {
        root: value('root') || join(REPO, 'public', 'assets', 'moto3d', 'assets'),
        only: value('only') || '',
        write: argv.includes('--write'),
        spec: value('spec') || join(dirname(fileURLToPath(import.meta.url)), 'jointed-assets.build.json'),
    };
}

/** @var {Array<{normal:number[], corners:number[][]}>} the six faces of a box, corners counter-clockwise seen from outside (0 = min, 1 = max on each axis) */
const FACES = [
    { normal: [1, 0, 0], corners: [[1, 0, 1], [1, 0, 0], [1, 1, 0], [1, 1, 1]] },
    { normal: [-1, 0, 0], corners: [[0, 0, 0], [0, 0, 1], [0, 1, 1], [0, 1, 0]] },
    { normal: [0, 1, 0], corners: [[0, 1, 1], [1, 1, 1], [1, 1, 0], [0, 1, 0]] },
    { normal: [0, -1, 0], corners: [[0, 0, 0], [1, 0, 0], [1, 0, 1], [0, 0, 1]] },
    { normal: [0, 0, 1], corners: [[0, 0, 1], [1, 0, 1], [1, 1, 1], [0, 1, 1]] },
    { normal: [0, 0, -1], corners: [[1, 0, 0], [0, 0, 0], [0, 1, 0], [1, 1, 0]] },
];

/**
 * @param {Array<{min:number[], max:number[]}>} boxes boxes of one material in the frame of their node
 * @return {{positions:Float32Array, normals:Float32Array, indices:Uint16Array, min:number[], max:number[]}}
 */
function boxGeometry(boxes) {
    const positions = [];
    const normals = [];
    const indices = [];
    for (const box of boxes) {
        for (const face of FACES) {
            const base = positions.length / 3;
            for (const corner of face.corners) {
                positions.push(...corner.map((side, axis) => (side ? box.max[axis] : box.min[axis])));
                normals.push(...face.normal);
            }
            indices.push(base, base + 1, base + 2, base, base + 2, base + 3);
        }
    }
    const typed = new Float32Array(positions);
    const min = [Infinity, Infinity, Infinity];
    const max = [-Infinity, -Infinity, -Infinity];
    for (let i = 0; i < typed.length; i += 3) {
        for (let axis = 0; axis < 3; axis++) {
            min[axis] = Math.min(min[axis], typed[i + axis]);
            max[axis] = Math.max(max[axis], typed[i + axis]);
        }
    }
    return { positions: typed, normals: new Float32Array(normals), indices: new Uint16Array(indices), min, max };
}

/**
 * @param {object} model a model of the spec
 * @param {Object<string, {color:number[], metallic:number, roughness:number}>} palette the materials of the spec
 * @return {Uint8Array} the GLB
 * @throws {Error} when the model names a parent or a material the spec does not have, a node twice, or a box that is not min < max
 */
export function buildGlb(model, palette) {
    const materialNames = [];
    const chunks = [];
    let length = 0;
    const bufferViews = [];
    const accessors = [];
    const meshes = [];
    const push = (typed, target) => {
        const bytes = new Uint8Array(typed.buffer, typed.byteOffset, typed.byteLength);
        const padded = new Uint8Array(Math.ceil(bytes.length / 4) * 4);
        padded.set(bytes);
        bufferViews.push({ buffer: 0, byteOffset: length, byteLength: bytes.length, target });
        chunks.push(padded);
        length += padded.length;
        return bufferViews.length - 1;
    };
    const names = model.nodes.map((node) => node.name);
    if (new Set(names).size !== names.length) throw new Error(`${model.file}: a node name is written twice`);
    const nodes = model.nodes.map((node) => {
        const byMaterial = new Map();
        for (const box of node.boxes || []) {
            if (!palette[box.material]) throw new Error(`${model.file}: node ${node.name} names material ${box.material}, not in the spec`);
            if (![0, 1, 2].every((axis) => box.max[axis] > box.min[axis])) throw new Error(`${model.file}: node ${node.name} has a box that is not min < max`);
            if (!byMaterial.has(box.material)) byMaterial.set(box.material, []);
            byMaterial.get(box.material).push(box);
        }
        const out = { name: node.name };
        if (node.translation && node.translation.some((value) => value !== 0)) out.translation = node.translation;
        if (byMaterial.size > 0) {
            const primitives = [];
            for (const [material, boxes] of byMaterial) {
                if (!materialNames.includes(material)) materialNames.push(material);
                const geometry = boxGeometry(boxes);
                const position = accessors.push({ bufferView: push(geometry.positions, 34962), componentType: 5126, count: geometry.positions.length / 3, type: 'VEC3', min: geometry.min, max: geometry.max }) - 1;
                const normal = accessors.push({ bufferView: push(geometry.normals, 34962), componentType: 5126, count: geometry.normals.length / 3, type: 'VEC3' }) - 1;
                const index = accessors.push({ bufferView: push(geometry.indices, 34963), componentType: 5123, count: geometry.indices.length, type: 'SCALAR' }) - 1;
                primitives.push({ attributes: { POSITION: position, NORMAL: normal }, indices: index, material: materialNames.indexOf(material), mode: 4 });
            }
            out.mesh = meshes.push({ name: node.name, primitives }) - 1;
        }
        return out;
    });
    const roots = [];
    model.nodes.forEach((node, index) => {
        if (node.parent === null || node.parent === undefined) {
            roots.push(index);
            return;
        }
        const parent = names.indexOf(node.parent);
        if (parent < 0 || parent === index) throw new Error(`${model.file}: node ${node.name} names parent ${node.parent}, not a node of the model`);
        (nodes[parent].children = nodes[parent].children || []).push(index);
    });
    const json = {
        asset: { version: '2.0', generator: 'news24h scripts/moto3d-assets/build-jointed-assets.mjs' },
        scene: 0,
        scenes: [{ name: model.file.replace(/\.glb$/, ''), nodes: roots }],
        nodes,
        meshes,
        materials: materialNames.map((name) => ({ name, pbrMetallicRoughness: { baseColorFactor: [...palette[name].color, 1], metallicFactor: palette[name].metallic, roughnessFactor: palette[name].roughness } })),
        accessors,
        bufferViews,
        buffers: [{ byteLength: length }],
    };
    const raw = new TextEncoder().encode(JSON.stringify(json));
    const text = new Uint8Array(Math.ceil(raw.length / 4) * 4).fill(0x20);
    text.set(raw);
    const total = 12 + 8 + text.length + 8 + length;
    const out = new Uint8Array(total);
    const view = new DataView(out.buffer);
    view.setUint32(0, 0x46546c67, true);
    view.setUint32(4, 2, true);
    view.setUint32(8, total, true);
    view.setUint32(12, text.length, true);
    view.setUint32(16, 0x4e4f534a, true);
    out.set(text, 20);
    view.setUint32(20 + text.length, length, true);
    view.setUint32(24 + text.length, 0x004e4942, true);
    let offset = 28 + text.length;
    for (const chunk of chunks) {
        out.set(chunk, offset);
        offset += chunk.length;
    }
    return out;
}

/**
 * @param {Uint8Array} bytes
 * @return {string} "sha256:" and the hex digest
 */
function sha(bytes) {
    return `sha256:${createHash('sha256').update(bytes).digest('hex')}`;
}

/**
 * @param {string[]} argv
 * @return {number} the exit code
 */
function main(argv) {
    const settings = options(argv);
    const spec = JSON.parse(readFileSync(settings.spec, 'utf8'));
    let failed = 0;
    for (const model of spec.models) {
        if (settings.only && model.file !== settings.only) continue;
        const bytes = buildGlb(model, spec.materials);
        const target = join(settings.root, ...String(spec.folder).split('/'), model.file);
        if (settings.write) {
            mkdirSync(dirname(target), { recursive: true });
            writeFileSync(target, bytes);
            console.log(`written ${spec.folder}/${model.file} ${bytes.length} bytes ${sha(bytes)}`);
            continue;
        }
        const same = existsSync(target) && Buffer.compare(readFileSync(target), Buffer.from(bytes)) === 0;
        console.log(`${same ? 'same' : 'DIFFERENT'} ${spec.folder}/${model.file} ${bytes.length} bytes ${sha(bytes)}`);
        if (!same) failed += 1;
    }
    return failed === 0 ? 0 : 1;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exit(main(process.argv.slice(2)));
