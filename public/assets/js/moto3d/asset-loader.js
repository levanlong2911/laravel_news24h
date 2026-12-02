import * as THREE from '../../vendor/three/three.module.js';
import { GLTFLoader } from '../../vendor/three/addons/loaders/GLTFLoader.js';
import { clone as cloneSkinned } from '../../vendor/three/addons/utils/SkeletonUtils.js';

/**
 * The local asset store on the page: the asset pins of a render request (moto-3d-asset-pins-v1, made by PHP
 * Moto3DAssetCatalog::pins()) name every file the scene may load besides the engine; loadPinnedAssets() reads exactly
 * those files from public/assets/moto3d/assets, checks the sha256 and the length of each against its record BEFORE it is
 * parsed, and parses a GLB with readGlb(): the rules of Moto3DAssetCatalog::compatible() first (glTF 2.0 binary, the
 * extensions Moto3DAssetCatalog::EXTENSIONS names, embedded PNG/JPEG, triangles, no CUBICSPLINE), then GLTFLoader r160
 * on the verified bytes. A file that is missing, off its pin or not playable is a problem with its code
 * (asset.file_missing, asset.hash_mismatch, asset.incompatible, asset.pins_invalid) — never a box drawn in its place.
 * applyAssetBindings() then draws each bound asset fitted into what it stands for (a component of the set, a prop of the
 * execution) and hides the meshes the builders made for it, so the scene keeps every size of the source. cloneAsset()
 * copies a loaded scene with its own skeletons (SkeletonUtils.clone of three r160). The same bytes and the same pins
 * give the same scene.
 */

/** @var {string} the reader of model files, named in what a scene was built with */
export const READER = 'three-gltfloader-r160';

/** @var {string} the format of the asset pins of a request */
export const PINS_FORMAT = 'moto-3d-asset-pins-v1';

/** @var {string} where the files of the store are served from, beside the engine modules */
export const ASSET_BASE = new URL('../../moto3d/assets/', import.meta.url).href;

/** @var {string[]} the glTF extensions a file may require (Moto3DAssetCatalog::EXTENSIONS) */
export const EXTENSIONS = Object.freeze(['KHR_materials_unlit', 'KHR_texture_transform', 'KHR_materials_emissive_strength', 'KHR_mesh_quantization']);

/** @var {string} the label a preview shows when it draws without a pinned asset; such a preview never counts as an output */
export const DIAGNOSTIC_LABEL = 'chẩn đoán';

export const MISSING = 'asset.file_missing';
export const MISMATCH = 'asset.hash_mismatch';
export const INCOMPATIBLE = 'asset.incompatible';
export const PINS_INVALID = 'asset.pins_invalid';
export const BINDING_UNSUPPORTED = 'asset.binding_unsupported';

/** @var {Object<string, number>} the turn about +Y that brings the forward axis of a file to +Z */
const FORWARD_TURN = { '+Z': 0, '-Z': Math.PI, '+X': -Math.PI / 2, '-X': Math.PI / 2 };

const SHA_K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
    0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
    0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
    0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
]);

/**
 * SHA-256 of bytes in plain JS (for pages without crypto.subtle, such as a capture page on a host that is not secure).
 * @param {Uint8Array} bytes
 * @return {string} lowercase hex
 */
export function sha256Hex(bytes) {
    const length = bytes.length;
    const padded = new Uint8Array(Math.ceil((length + 9) / 64) * 64);
    padded.set(bytes);
    padded[length] = 0x80;
    const view = new DataView(padded.buffer);
    view.setUint32(padded.length - 8, Math.floor(length / 0x20000000), false);
    view.setUint32(padded.length - 4, (length << 3) >>> 0, false);
    const h = new Uint32Array([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]);
    const w = new Uint32Array(64);
    for (let offset = 0; offset < padded.length; offset += 64) {
        for (let i = 0; i < 16; i++) w[i] = view.getUint32(offset + i * 4, false);
        for (let i = 16; i < 64; i++) {
            const a = w[i - 15];
            const b = w[i - 2];
            const s0 = ((a >>> 7) | (a << 25)) ^ ((a >>> 18) | (a << 14)) ^ (a >>> 3);
            const s1 = ((b >>> 17) | (b << 15)) ^ ((b >>> 19) | (b << 13)) ^ (b >>> 10);
            w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
        }
        let [a, b, c, d, e, f, g, k] = h;
        for (let i = 0; i < 64; i++) {
            const s1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
            const t1 = (k + s1 + ((e & f) ^ (~e & g)) + SHA_K[i] + w[i]) >>> 0;
            const s0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
            const t2 = (s0 + ((a & b) ^ (a & c) ^ (b & c))) >>> 0;
            k = g; g = f; f = e; e = (d + t1) >>> 0; d = c; c = b; b = a; a = (t1 + t2) >>> 0;
        }
        h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += k;
    }
    return [...h].map((value) => value.toString(16).padStart(8, '0')).join('');
}

/**
 * @param {Uint8Array} bytes
 * @return {Promise<string>} "sha256:" and the hex digest (crypto.subtle when the page has it)
 */
export async function digest(bytes) {
    const subtle = globalThis.crypto && globalThis.crypto.subtle;
    if (subtle && typeof subtle.digest === 'function') {
        const hash = new Uint8Array(await subtle.digest('SHA-256', bytes));
        return `sha256:${[...hash].map((value) => value.toString(16).padStart(2, '0')).join('')}`;
    }
    return `sha256:${sha256Hex(bytes)}`;
}

/**
 * @param {string} code
 * @param {string} message
 * @param {object} fields asset_id, path
 * @return {object} a problem of the shape the checks report
 */
export function assetProblem(code, message, fields = {}) {
    return { code, severity: 'error', asset_id: fields.asset_id ?? null, shot_id: null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null, path: fields.path ?? '/assets', expected: fields.expected ?? null, actual: fields.actual ?? null, message };
}

/**
 * @param {*} pins
 * @return {object[]} what makes a block not one the store made (structure only: PHP checks its hash)
 */
export function pinsProblems(pins) {
    if (!pins || typeof pins !== 'object' || pins.format !== PINS_FORMAT || !Array.isArray(pins.assets) || !Array.isArray(pins.bindings) || pins.assets.length === 0) {
        return [assetProblem(PINS_INVALID, `Khối ghim tài nguyên 3D không phải ${PINS_FORMAT} có tài nguyên — không dựng.`)];
    }
    const problems = [];
    const ids = new Set();
    pins.assets.forEach((record, index) => {
        if (!record || typeof record.id !== 'string' || typeof record.path !== 'string' || !/^sha256:[0-9a-f]{64}$/.test(String(record.sha256)) || !Number.isInteger(record.bytes)) {
            problems.push(assetProblem(PINS_INVALID, `Bản ghi tài nguyên số ${index} của khối ghim thiếu mã, đường dẫn, sha256 hoặc độ dài.`, { path: `/assets/assets/${index}` }));
            return;
        }
        if (/(^|\/)\.\.?(\/|$)|^\/|\\/.test(record.path)) problems.push(assetProblem(PINS_INVALID, `Đường dẫn ${record.path} của tài nguyên ${record.id} ra ngoài thư mục tài nguyên.`, { asset_id: record.id, path: `/assets/assets/${index}/path` }));
        ids.add(record.id);
    });
    pins.bindings.forEach((binding, index) => {
        if (!binding || !ids.has(binding.asset) || !Array.isArray(binding.applies_to)) problems.push(assetProblem(PINS_INVALID, `Gán số ${index} của khối ghim nêu tài nguyên ${binding && binding.asset} không có trong khối.`, { path: `/assets/bindings/${index}` }));
    });
    return problems;
}

/**
 * @param {string} path a path of a record
 * @param {string} base
 * @return {Promise<Uint8Array|null>} the bytes served at that path, null when there is no file
 */
async function fetchBytes(path, base) {
    let response = null;
    try {
        response = await fetch(new URL(path, base).href, { cache: 'no-store', credentials: 'same-origin' });
    } catch (error) {
        return null;
    }
    if (!response.ok) return null;
    return new Uint8Array(await response.arrayBuffer());
}

/**
 * Loads exactly the pinned files: each one read, its length and sha256 held to its record before anything is parsed,
 * then a GLB parsed by readGlb() and an image decoded as a texture. Every record is tried, so all the problems are named.
 * @param {object} pins render_request_json.assets (moto-3d-asset-pins-v1)
 * @param {{read?:function(string):Promise<Uint8Array|ArrayBuffer|null>, base?:string, decodeImages?:boolean}} options read: how a path is read (default: fetch under ASSET_BASE); decodeImages false leaves textures out (no image decoder)
 * @return {Promise<{ok:boolean, problems:object[], pins:object|null, assets:Map<string, {record:object, sha256:string, gltf:object|null, texture:THREE.Texture|null}>, bindings:object[], dispose:function():void}>}
 */
export async function loadPinnedAssets(pins, options = {}) {
    const assets = new Map();
    const done = (problems) => ({
        ok: problems.length === 0,
        problems,
        pins: problems.length === 0 ? pins : null,
        assets: problems.length === 0 ? assets : new Map(),
        bindings: problems.length === 0 ? pins.bindings.map((binding) => ({ ...binding, applies_to: [...binding.applies_to] })) : [],
        dispose() { for (const asset of assets.values()) disposeLoaded(asset); },
    });
    const invalid = pinsProblems(pins);
    if (invalid.length > 0) return done(invalid);
    const read = typeof options.read === 'function' ? options.read : (path) => fetchBytes(path, options.base || ASSET_BASE);
    const problems = [];
    for (const [index, record] of pins.assets.entries()) {
        const at = { asset_id: record.id, path: `/assets/assets/${index}` };
        let bytes = null;
        try {
            const raw = await read(record.path);
            bytes = raw instanceof Uint8Array ? raw : raw instanceof ArrayBuffer ? new Uint8Array(raw) : null;
        } catch (error) {
            bytes = null;
        }
        if (!bytes) {
            problems.push(assetProblem(MISSING, `Thiếu file ${record.path} của tài nguyên 3D ${record.id} — không dựng thay bằng hình khối.`, at));
            continue;
        }
        const sha = await digest(bytes);
        if (sha !== record.sha256 || bytes.length !== record.bytes) {
            problems.push(assetProblem(MISMATCH, `File ${record.path} của tài nguyên 3D ${record.id} khác bản đã ghim (ghim ${record.sha256.slice(7, 19)}, ${record.bytes} byte; tải về ${sha.slice(7, 19)}, ${bytes.length} byte).`, { ...at, expected: record.sha256, actual: sha }));
            continue;
        }
        try {
            if (record.media_type === 'model/gltf-binary') {
                assets.set(record.id, { record, sha256: sha, gltf: await readGlb(bytes, { decodeImages: options.decodeImages !== false }), texture: null });
            } else {
                assets.set(record.id, { record, sha256: sha, gltf: null, texture: options.decodeImages === false ? null : await decodeTexture(bytes, record.media_type) });
            }
        } catch (error) {
            problems.push(assetProblem(INCOMPATIBLE, `Tài nguyên 3D ${record.id}: ${error.message}.`, at));
        }
    }
    if (problems.length > 0) {
        for (const asset of assets.values()) disposeLoaded(asset);
        assets.clear();
    }
    return done(problems);
}

/**
 * @param {Uint8Array} bytes
 * @param {string} type
 * @return {Promise<THREE.Texture>}
 */
async function decodeTexture(bytes, type) {
    if (typeof createImageBitmap !== 'function' || typeof Blob !== 'function') throw new Error('trang không giải mã được ảnh (thiếu createImageBitmap)');
    const bitmap = await createImageBitmap(new Blob([bytes], { type }), { premultiplyAlpha: 'none', colorSpaceConversion: 'none' });
    const texture = new THREE.Texture(bitmap);
    texture.flipY = false;
    texture.needsUpdate = true;
    return texture;
}

/**
 * @param {object} asset an entry of loadPinnedAssets().assets
 * @return {void}
 */
function disposeLoaded(asset) {
    if (asset.texture) asset.texture.dispose();
    if (!asset.gltf) return;
    const textures = new Set();
    asset.gltf.scene.traverse((node) => {
        if (!node.isMesh) return;
        node.geometry.dispose();
        for (const material of Array.isArray(node.material) ? node.material : [node.material]) {
            for (const value of Object.values(material)) if (value && value.isTexture) textures.add(value);
            material.dispose();
        }
    });
    for (const texture of textures) texture.dispose();
}

/**
 * @param {Uint8Array} bytes
 * @return {{json:object, bin:Uint8Array|null}} the chunks of a GLB of glTF 2.0
 * @throws {Error} in Vietnamese when it is not one
 */
export function glbChunks(bytes) {
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    if (bytes.byteLength < 20 || view.getUint32(0, true) !== 0x46546c67) throw new Error('không phải file GLB (thiếu mã glTF ở đầu)');
    if (view.getUint32(4, true) !== 2 || view.getUint32(8, true) !== bytes.byteLength) throw new Error(`GLB không phải glTF 2.0 hợp lệ (phiên bản ${view.getUint32(4, true)}, độ dài khai ${view.getUint32(8, true)})`);
    let offset = 12;
    let json = null;
    let bin = null;
    while (offset + 8 <= bytes.byteLength) {
        const length = view.getUint32(offset, true);
        const type = view.getUint32(offset + 4, true);
        if (offset + 8 + length > bytes.byteLength) throw new Error('khối của GLB vượt quá độ dài file');
        if (type === 0x4e4f534a && json === null) json = JSON.parse(new TextDecoder('utf-8').decode(bytes.subarray(offset + 8, offset + 8 + length)));
        else if (type === 0x004e4942 && bin === null) bin = bytes.subarray(offset + 8, offset + 8 + length);
        offset += 8 + length;
    }
    if (!json || typeof json !== 'object') throw new Error('GLB không có khối JSON');
    return { json, bin };
}

/**
 * @param {object} json
 * @return {string[]} what keeps the reader from playing the file (the rules of Moto3DAssetCatalog::compatible())
 */
export function glbProblems(json) {
    const problems = [];
    if (!json.asset || json.asset.version !== '2.0') problems.push(`glTF phiên bản ${JSON.stringify(json.asset && json.asset.version)}, bộ đọc chỉ đọc 2.0`);
    for (const extension of json.extensionsRequired || []) if (!EXTENSIONS.includes(extension)) problems.push(`file bắt buộc phần mở rộng ${extension}, bộ đọc của runtime không có`);
    (json.buffers || []).forEach((buffer, index) => { if (buffer.uri !== undefined) problems.push(`buffer ${index} nằm ngoài file (uri) — tài nguyên phải là một file GLB`); });
    (json.images || []).forEach((image, index) => { if (image.uri !== undefined || !['image/png', 'image/jpeg'].includes(image.mimeType)) problems.push(`ảnh ${index} không phải PNG/JPEG nằm trong file`); });
    (json.meshes || []).forEach((mesh, index) => { for (const primitive of mesh.primitives || []) if ((primitive.mode ?? 4) !== 4) problems.push(`mesh ${index} có primitive không phải tam giác (mode ${primitive.mode})`); });
    for (const animation of json.animations || []) for (const sampler of animation.samplers || []) if (sampler.interpolation === 'CUBICSPLINE') problems.push(`clip ${animation.name} dùng nội suy CUBICSPLINE, bộ đọc của runtime không có`);
    return problems;
}

/**
 * A GLB of a JSON chunk and a binary chunk (the JSON padded with spaces, the binary with zeros, glTF 2.0 layout).
 * @param {object} json
 * @param {Uint8Array|null} bin
 * @return {Uint8Array}
 */
function packGlb(json, bin) {
    const raw = new TextEncoder().encode(JSON.stringify(json));
    const text = new Uint8Array(raw.length + ((4 - (raw.length % 4)) % 4)).fill(0x20);
    text.set(raw);
    const data = bin ? new Uint8Array(bin.length + ((4 - (bin.length % 4)) % 4)) : null;
    if (data) data.set(bin);
    const total = 12 + 8 + text.length + (data ? 8 + data.length : 0);
    const out = new Uint8Array(total);
    const view = new DataView(out.buffer);
    view.setUint32(0, 0x46546c67, true);
    view.setUint32(4, 2, true);
    view.setUint32(8, total, true);
    view.setUint32(12, text.length, true);
    view.setUint32(16, 0x4e4f534a, true);
    out.set(text, 20);
    if (data) {
        view.setUint32(20 + text.length, data.length, true);
        view.setUint32(24 + text.length, 0x004e4942, true);
        out.set(data, 28 + text.length);
    }
    return out;
}

/**
 * The JSON of a GLB with every image, texture and sampler taken out and every material keeping its factors only.
 * @param {object} json
 * @return {object}
 */
function withoutTextures(json) {
    const copy = structuredClone(json);
    delete copy.images;
    delete copy.textures;
    delete copy.samplers;
    for (const material of copy.materials || []) {
        if (material.pbrMetallicRoughness) {
            delete material.pbrMetallicRoughness.baseColorTexture;
            delete material.pbrMetallicRoughness.metallicRoughnessTexture;
        }
        delete material.normalTexture;
        delete material.occlusionTexture;
        delete material.emissiveTexture;
    }
    return copy;
}

/**
 * Parses a GLB (glTF 2.0 binary) with GLTFLoader r160, after the rules of Moto3DAssetCatalog::compatible() (glbProblems)
 * passed: the loader's own scene (a node with a mesh is that mesh, a joint of a skin is a Bone, a skinned mesh bound to
 * its skeleton, names sanitized and made unique, glTF extras in userData, clips as AnimationClips). Every node object
 * also gets userData.gltf_name / gltf_node (its name and index in the file) and userData.nodes of the result maps each
 * name of the file to its object (the first node of that name). decodeImages false parses the file without its images.
 * @param {Uint8Array|ArrayBuffer} input
 * @param {{decodeImages?:boolean}} options decodeImages false leaves every texture out
 * @return {Promise<{scene:THREE.Group, scenes:THREE.Group[], animations:THREE.AnimationClip[], asset:object, parser:object, userData:{reader:string, nodes:Map<string, THREE.Object3D>, extensionsUsed:string[]}}>}
 * @throws {Error} in Vietnamese when the file is not one the reader plays
 */
export async function readGlb(input, options = {}) {
    const bytes = input instanceof Uint8Array ? input : new Uint8Array(input);
    const { json, bin } = glbChunks(bytes);
    const refused = glbProblems(json);
    if (refused.length > 0) throw new Error(refused.join('; '));
    const pictures = (json.images || []).length > 0;
    if (pictures && options.decodeImages !== false && typeof createImageBitmap !== 'function' && typeof document === 'undefined') throw new Error('trang không giải mã được ảnh (thiếu createImageBitmap)');
    const source = pictures && options.decodeImages === false ? packGlb(withoutTextures(json), bin) : bytes;
    let gltf;
    try {
        gltf = await new GLTFLoader().parseAsync(source.buffer.slice(source.byteOffset, source.byteOffset + source.byteLength), '');
    } catch (error) {
        throw new Error(`GLTFLoader không đọc được file: ${error && error.message ? error.message : String(error)}`);
    }
    const named = [];
    for (const [object, mapping] of gltf.parser.associations) {
        if (object && object.isObject3D && mapping && Number.isInteger(mapping.nodes)) named.push([mapping.nodes, object]);
    }
    named.sort((a, b) => a[0] - b[0]);
    const nodes = new Map();
    for (const [index, object] of named) {
        const name = json.nodes[index].name;
        object.userData.gltf_name = name ?? null;
        object.userData.gltf_node = index;
        if (typeof name === 'string' && !nodes.has(name)) nodes.set(name, object);
    }
    gltf.scene.updateMatrixWorld(true);
    gltf.userData = { ...(gltf.userData || {}), reader: READER, nodes, extensionsUsed: [...(json.extensionsUsed || [])] };
    return gltf;
}

/**
 * A copy of a loaded scene whose skinned meshes have their own skeletons of the copied bones (SkeletonUtils.clone of
 * three r160); geometries are shared, materials too unless asked.
 * @param {THREE.Object3D} source
 * @param {{materials?:boolean}} options materials: every material copied, so the copy may be coloured apart
 * @return {THREE.Object3D}
 */
export function cloneAsset(source, options = {}) {
    const copy = cloneSkinned(source);
    if (options.materials) {
        copy.traverse((node) => {
            if (node.material) node.material = Array.isArray(node.material) ? node.material.map((material) => material.clone()) : node.material.clone();
        });
    }
    return copy;
}

/**
 * How a file is placed to stand for a thing of a box: turned so its forward axis is +Z, then scaled on each axis so its
 * bounds fill the box (fit source_size) or kept at its size (fit none), then moved so its bounds sit in the box (centred
 * on X and Z, its bottom on the bottom of the box). Pure arithmetic.
 * @param {{bounds:{min:number[], max:number[]}, axes:{forward:string}, fit:string}} record
 * @param {{min:number[], max:number[]}} box in the frame of the thing
 * @return {{turn_y:number, scale:number[], position:number[]}} the outer group is position and scale, the inner one turns
 */
export function fitTransform(record, box) {
    const turn = FORWARD_TURN[record.axes && record.axes.forward] ?? 0;
    const cos = Math.round(Math.cos(turn));
    const sin = Math.round(Math.sin(turn));
    const min = [Infinity, record.bounds.min[1], Infinity];
    const max = [-Infinity, record.bounds.max[1], -Infinity];
    for (const x of [record.bounds.min[0], record.bounds.max[0]]) {
        for (const z of [record.bounds.min[2], record.bounds.max[2]]) {
            const tx = x * cos + z * sin;
            const tz = -x * sin + z * cos;
            min[0] = Math.min(min[0], tx); max[0] = Math.max(max[0], tx);
            min[2] = Math.min(min[2], tz); max[2] = Math.max(max[2], tz);
        }
    }
    const scale = [0, 1, 2].map((k) => {
        const extent = max[k] - min[k];
        return record.fit === 'source_size' && extent > 1e-9 ? (box.max[k] - box.min[k]) / extent : 1;
    });
    const position = [
        (box.min[0] + box.max[0]) / 2 - ((min[0] + max[0]) / 2) * scale[0],
        box.min[1] - min[1] * scale[1],
        (box.min[2] + box.max[2]) / 2 - ((min[2] + max[2]) / 2) * scale[2],
    ];
    return { turn_y: turn, scale, position };
}

/**
 * @param {THREE.Object3D} model what to place (a clone)
 * @param {object} record
 * @param {{min:number[], max:number[]}} box
 * @param {string} id
 * @return {THREE.Group} the group named asset:<id> that holds the placed model
 */
export function placeAsset(model, record, box, id) {
    const fit = fitTransform(record, box);
    const outer = new THREE.Group();
    outer.name = `asset:${id}`;
    outer.position.fromArray(fit.position);
    outer.scale.fromArray(fit.scale);
    const inner = new THREE.Group();
    inner.rotation.y = fit.turn_y;
    inner.add(model);
    outer.add(inner);
    outer.userData = { asset_id: record.id, asset_version: record.version, asset_sha256: record.sha256, fit: record.fit };
    return outer;
}

/**
 * @param {THREE.Object3D} root
 * @return {{min:number[], max:number[]}|null} the box of the meshes under root in the frame of root
 */
function localBox(root) {
    root.updateMatrixWorld(true);
    const inverse = root.matrixWorld.clone().invert();
    const box = new THREE.Box3();
    const part = new THREE.Box3();
    root.traverse((node) => {
        if (!node.isMesh || !node.geometry) return;
        if (!node.geometry.boundingBox) node.geometry.computeBoundingBox();
        part.copy(node.geometry.boundingBox).applyMatrix4(new THREE.Matrix4().multiplyMatrices(inverse, node.matrixWorld));
        box.union(part);
    });
    return box.isEmpty() ? null : { min: box.min.toArray(), max: box.max.toArray() };
}

/**
 * Draws every bound asset of the pins in the scene of a stage: a component:<id> gets the file fitted to the size of that
 * component (its footprint centred, its bottom on the floor), a tool:<id> the file fitted to the box of the prop the
 * builder made; the meshes the builders made for the thing are hidden (their points, joints and boxes stay what the
 * checks read). Jointed assets must map every handle and grip to the existing mechanism. An incompatible mechanism,
 * a deformable prop, or a thing the stage does not have is a problem (asset.binding_unsupported). Persons
 * (character:CHnn) are left to the character builder.
 * @param {{environment:{components:Map<string, THREE.Object3D>, mechanisms?:Map<string, object>}, tools:Map<string, THREE.Object3D>, props?:Map<string, object>, layout?:Map<string, object>}} stage the parts of a stage being built
 * @param {{assets:Map<string, object>, bindings:object[]}} loaded loadPinnedAssets()
 * @return {{applied:Array<{thing:string, asset:string, object:THREE.Group}>, problems:object[], dispose:function():void}}
 */
export function applyAssetBindings(stage, loaded) {
    const applied = [];
    const problems = [];
    for (const binding of loaded.bindings || []) {
        const asset = loaded.assets.get(binding.asset);
        for (const thing of binding.applies_to) {
            if (thing.startsWith('character:')) continue;
            const refuse = (why) => problems.push(assetProblem(BINDING_UNSUPPORTED, `Không vẽ được tài nguyên 3D ${binding.asset} cho ${thing}: ${why} — không dựng.`, { asset_id: binding.asset, path: '/assets/bindings' }));
            if (!asset || !asset.gltf || !asset.record.bounds) { refuse('tài nguyên không phải mô hình có khung bao'); continue; }
            let holder = null;
            let box = null;
            let mechanism = null;
            const component = /^component:(.+)$/.exec(thing);
            const tool = /^tool:(.+)$/.exec(thing);
            if (component) {
                holder = stage.environment && stage.environment.components ? stage.environment.components.get(component[1]) : null;
                const spec = stage.layout ? stage.layout.get(component[1]) : null;
                mechanism = stage.environment && stage.environment.mechanisms ? stage.environment.mechanisms.get(component[1]) : null;
                if (!holder || !spec) { refuse('bối cảnh không có thành phần này'); continue; }
                box = { min: [-spec.size[0] / 2, 0, -spec.size[2] / 2], max: [spec.size[0] / 2, spec.size[1], spec.size[2] / 2] };
            } else if (tool) {
                const prop = stage.props ? stage.props.get(thing) : null;
                mechanism = prop;
                holder = prop ? prop.root : stage.tools ? stage.tools.get(tool[1]) : null;
                if (!holder) { refuse('execution không có đạo cụ này'); continue; }
                if (prop && prop.deformable) { refuse('đạo cụ biến dạng, tài nguyên tĩnh không thay được'); continue; }
                box = localBox(holder);
                if (!box) { refuse('đạo cụ không có hình để đo khung'); continue; }
            } else {
                refuse('đích không phải component:<mã> hay tool:<mã>');
                continue;
            }
            const own = [];
            holder.traverse((node) => { if (node.isMesh && node.visible) own.push(node); });
            const placed = placeAsset(cloneAsset(asset.gltf.scene), asset.record, box, binding.asset);
            let jointLayer;
            try {
                jointLayer = bindAssetJoints(placed, asset.record, mechanism ? { ...mechanism, root: holder } : null);
            } catch (failure) {
                refuse(failure.message);
                continue;
            }
            for (const mesh of own) {
                mesh.visible = false;
                mesh.userData.asset_replaced = binding.asset;
            }
            holder.add(placed);
            holder.userData.asset_id = binding.asset;
            applied.push({ thing, asset: binding.asset, object: placed, hidden: own, jointLayer });
        }
    }
    return {
        applied,
        problems,
        dispose() {
            for (const entry of applied) {
                entry.jointLayer.dispose();
                entry.object.removeFromParent();
                for (const mesh of entry.hidden) mesh.visible = true;
            }
        },
    };
}

/**
 * Binds the moving nodes of a jointed GLB to the handles of the mechanism the builders made for the thing: each joint of
 * the record turns or slides its node about the same axis, pivot, range and unit as the handle of that name, and the grip
 * points the record puts on a node sit where the mechanism has them (compared at rest, in the frame of the holder, before
 * the file is attached). Setting a handle sets the node from the value alone, so any seek order reads the same.
 * @param {THREE.Object3D} placed the fitted file, not yet attached to its holder
 * @param {{joints?:object[], points?:object[]}} record the asset record
 * @param {{joints?:Map<string, object>, points?:Map<string, THREE.Object3D>, root?:THREE.Object3D}|null} mechanism
 * @return {{dispose:function():void}} restores the handles
 * @throws {Error} a record that does not fit the mechanism, by name
 */
export function bindAssetJoints(placed, record, mechanism) {
    const definitions = record.joints || [];
    const handles = mechanism?.joints || new Map();
    if (definitions.length !== handles.size) throw new Error('khớp GLB không khớp với cơ chế đích');
    const prepared = [];
    const fit = placed.scale.toArray();
    if (definitions.length > 0 && (Math.abs(fit[0] - fit[1]) > 1e-6 || Math.abs(fit[0] - fit[2]) > 1e-6)) throw new Error('GLB có khớp chỉ hỗ trợ tỷ lệ đồng nhất');
    placed.updateWorldMatrix(true, true);
    for (const def of definitions) {
        const handle = handles.get(def.name);
        const node = placed.getObjectByName(def.node);
        if (!handle || !node || !Array.isArray(def.pivot) || def.axis.every((v) => v === 0)) throw new Error(`thiếu node, pivot hoặc khớp GLB ${def.name}`);
        if (handle.type !== def.type || handle.unit !== def.unit || !handle.range || def.range.some((v, i) => Math.abs(v - handle.range[i]) > 1e-6)) throw new Error(`giới hạn hoặc loại khớp GLB ${def.name} không khớp đích`);
        for (let parent = node.parent; parent && parent !== placed; parent = parent.parent) {
            if (definitions.some((joint) => joint.node === parent.name)) throw new Error('GLB có khớp lồng nhau chưa được hỗ trợ');
        }
        const parentMatrix = node.parent.matrixWorld;
        const parentScale = new THREE.Vector3().setFromMatrixScale(parentMatrix);
        if (parentMatrix.determinant() <= 0 || Math.abs(parentScale.x - parentScale.y) > 1e-6 || Math.abs(parentScale.x - parentScale.z) > 1e-6) throw new Error('Khung cha của khớp GLB phải có tỷ lệ đồng nhất dương');
        const axis = new THREE.Vector3(...def.axis).normalize();
        const turnedAxis = axis.clone().transformDirection(parentMatrix);
        if (!handle.axis || turnedAxis.distanceTo(new THREE.Vector3(...handle.axis)) > 1e-5) throw new Error(`trục khớp GLB ${def.name} không khớp đích`);
        const pivotInTarget = new THREE.Vector3(...def.pivot).applyMatrix4(parentMatrix);
        if (!handle.pivot || pivotInTarget.distanceTo(new THREE.Vector3(...handle.pivot).multiplyScalar(handle.unitScale || 1)) > 1e-5) throw new Error(`tâm khớp GLB ${def.name} không khớp đích`);
        const position = node.position.clone();
        const rotation = node.quaternion.clone();
        const pivot = new THREE.Vector3(...def.pivot);
        const apply = (value) => {
            if (def.type === 'prismatic') {
                node.position.copy(position).addScaledVector(axis, (value - def.default) / parentScale.x);
                node.quaternion.copy(rotation);
            } else {
                const turn = new THREE.Quaternion().setFromAxisAngle(axis, THREE.MathUtils.degToRad(value - def.default));
                node.position.copy(position).sub(pivot).applyQuaternion(turn).add(pivot);
                node.quaternion.copy(turn).multiply(rotation);
            }
        };
        prepared.push({ def, handle, apply, previous: handle.set });
    }
    for (const row of prepared) row.apply(row.handle.get());
    placed.updateWorldMatrix(true, true);
    mechanism?.root?.updateWorldMatrix(true, true);
    const inverseHolder = mechanism?.root ? mechanism.root.matrixWorld.clone().invert() : new THREE.Matrix4();
    for (const point of record.points || []) {
        if (!point.node) continue;
        const node = placed.getObjectByName(point.node);
        const expected = mechanism?.points?.get(point.name);
        if (!node || !expected) throw new Error(`thiếu ánh xạ điểm GLB ${point.name}`);
        expected.updateWorldMatrix(true, false);
        const local = new THREE.Vector3(...point.position).applyMatrix4(node.matrixWorld);
        const actual = expected.getWorldPosition(new THREE.Vector3()).applyMatrix4(inverseHolder);
        const entry = definitions.find((joint) => joint.node === point.node);
        if (!entry || entry.default !== 0) throw new Error(`điểm GLB ${point.name} cần tư thế nghỉ bằng 0`);
        if (local.distanceTo(actual) > 1e-4) throw new Error(`điểm cầm GLB ${point.name} không khớp đích`);
    }
    for (const row of prepared) {
        row.handle.set = function (value) { const actual = row.previous.call(this, value); row.apply(actual); return actual; };
        row.apply(row.handle.get());
    }
    return { dispose() { for (const row of prepared) row.handle.set = row.previous; } };
}
