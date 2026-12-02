// Rebuild local, original GLB assets from the existing prop generators. No downloads or paid provider.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
import { register } from 'node:module';
import { buildProp } from '../../public/assets/js/moto3d/props-builder.js';
import { COMPONENT_BUILDERS } from '../../public/assets/js/moto3d/environment-builder.js';

const threeUrl = new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href;
register('data:text/javascript,' + encodeURIComponent(`export async function resolve(s,c,n){return s==='three'?{url:${JSON.stringify(threeUrl)},shortCircuit:true}:n(s,c)}`));
const { GLTFExporter } = await import('../../public/assets/vendor/three/addons/exporters/GLTFExporter.js');

globalThis.FileReader ??= class {
    readAsArrayBuffer(blob) { blob.arrayBuffer().then((value) => { this.result = value; this.onloadend?.(); }); }
};
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const catalogPath = path.join(root, 'resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json');
const catalog = JSON.parse(fs.readFileSync(catalogPath, 'utf8'));
const props = JSON.parse(fs.readFileSync(path.join(root, 'resources/ai/moto/3d/Moto3DPropCatalog-1.0.0.json'), 'utf8'));
const directory = path.join(root, 'public/assets/moto3d/assets/mechanisms');
fs.mkdirSync(directory, { recursive: true });
const license = 'Original procedural assets generated from this project prop catalogue. Dedicated to the public domain under CC0 1.0.\nhttps://creativecommons.org/publicdomain/zero/1.0/\n';
fs.writeFileSync(path.join(directory, 'LICENSE.txt'), license);
const sha = (bytes) => 'sha256:' + createHash('sha256').update(bytes).digest('hex');
for (const id of ['tool_cabinet', 'toolbox', 'chair', 'stool']) {
    const seat = id === 'chair' || id === 'stool';
    const def = seat ? {size_m:[0.45,0.45,0.43], joints:{}, points:{seat:{kind:'seat',grip:null,position:[0,0.45,0],normal:[0,1,0],joint:null}}} : props.props[id];
    const seatRoot = seat ? COMPONENT_BUILDERS.obstacle({size:def.size_m,params:{seat_kind:id}}).object : null;
    const built = seat ? {root:seatRoot, dispose(){seatRoot.traverse((node)=>{if(node.isMesh){node.geometry.dispose();node.material.dispose();}});}} : buildProp(def, { materials: props.materials });
    built.root.traverse((node) => { node.name = node.name.replace(/[^A-Za-z0-9_-]/g, '_'); });
    const buffer = await new GLTFExporter().parseAsync(built.root, { binary: true });
    const bytes = Buffer.from(buffer);
    fs.writeFileSync(path.join(directory, id + '.glb'), bytes);
    const record = {
        id: 'local.mechanisms.' + id, version: '1.0.0', kind: seat ? 'environment' : 'prop', title: 'Original procedural ' + id,
        media_type: 'model/gltf-binary', path: 'mechanisms/' + id + '.glb', sha256: sha(bytes), bytes: bytes.length,
        source: { name: 'Existing procedural prop generator', author: 'news24h project', page_url: 'https://creativecommons.org/publicdomain/zero/1.0/', file_url: null, archive: null, build: { script: 'scripts/moto3d-assets/build-mechanism-glbs.mjs', inputs: [] }, retrieved_on: '2026-12-01' },
        license: { spdx: 'CC0-1.0', url: 'https://creativecommons.org/publicdomain/zero/1.0/', file: 'mechanisms/LICENSE.txt', sha256: sha(license) },
        dependencies: [], units: 'm', axes: { up: '+Y', forward: '+Z' }, bounds: null,
        nominal_size_m: def.size_m, fit: seat ? 'none' : 'source_size', rig: null,
        points: Object.entries(def.points).map(([name, point]) => ({ name, kind: point.kind, grip: point.grip, position: point.joint ? point.position.map((v, i) => v - def.joints[point.joint].pivot[i]) : point.position, normal: point.normal, bone: null, ...(point.joint ? { node: 'joint_' + point.joint } : {}) })),
        joints: Object.entries(def.joints).map(([name, joint]) => ({ name, type: joint.type, node: 'joint_' + name, axis: joint.axis, pivot: joint.pivot, range: joint.range, unit: joint.unit, default: joint.default })),
        clips: [], assumption: 'Geometry, handles, pivots and limits are copied from the same procedural prop catalogue used by the compiler.'
    };
    built.root.updateMatrixWorld(true);
    const { Box3 } = await import('../../public/assets/vendor/three/three.module.js');
    const box = new Box3().setFromObject(built.root);
    record.bounds = { min: box.min.toArray(), max: box.max.toArray() };
    record.nominal_size_m = record.bounds.max.map((v, i) => v - record.bounds.min[i]);
    catalog.assets = catalog.assets.filter((row) => row.id !== record.id);
    catalog.assets.push(record);
    built.dispose();
    process.stdout.write(id + ': ' + bytes.length + ' bytes ' + record.sha256 + '\n');
}
fs.writeFileSync(catalogPath, JSON.stringify(catalog, null, 2) + '\n');
