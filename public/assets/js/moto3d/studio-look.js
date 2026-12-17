import * as THREE from '../../vendor/three/three.module.js';
import { Sky } from '../../vendor/three/addons/objects/Sky.js';
import { terrainData } from './studio-terrain.js';
import { wetRoad } from './studio-reflection.js';
import { cityLayout } from './studio-city.js';

/**
 * The look of a studio scene, drawn over a stage that is otherwise exactly the one of its plan (stage.js createStage with
 * options.studio): the kit backdrop (its shared solids and terrain are checked by studio-scenes/terrain-check),
 * the sky and the fog, the material of every part for the look "design_materials" (studio-scenes.js
 * resolveMaterials), and the toon look (banded shading and outlines). Nothing here depends on time: every frame of a
 * scene shows the same backdrop and materials, in any order of rendering.
 *
 * Backdrops (StudioSceneCatalog kits): cyclorama (a floor that curves up into a round wall, white or any colour),
 * showroom (dark gloss floor, podium, light walls), mountains (road strip with its lines, grass, a ring of peaks), city
 * (dark road, sidewalks, blocks with lit windows, neon signs, street lamps), dunes (sand and a ring of low dunes).
 * Skies: none (background colour), day, sunset (the Sky addon, MIT, vendored), night (dark colour and stars), set (the sky
 * the stage already drew for the floor plan of the project: outdoor.js).
 */

/** @var {string} */
export const STUDIO_LOOK_VERSION = 'studio-look-v1';

/**
 * @param {{scene:THREE.Scene, model:object, environment:object, characters:Map}} stage parts of createStage()
 * @param {{look:string, backdrop:object, materials?:Object<string, object>, toon?:object|null, template_id?:string}} studio
 * @return {{root:THREE.Group, dispose:function():void}}
 */
export function applyStudioLook(stage, studio) {
    const root = new THREE.Group();
    root.name = 'studio-look';
    const owned = [];
    const keep = (thing) => { owned.push(thing); return thing; };
    const backdrop = studio.backdrop || { type: 'none', sky: 'none' };
    const builders = { cyclorama, showroom, mountains, city, dunes };
    if (builders[backdrop.type]) root.add(builders[backdrop.type](backdrop, keep));
    sky(stage.scene, root, backdrop, keep);
    if (backdrop.fog) stage.scene.fog = new THREE.Fog(new THREE.Color(backdrop.fog.color), backdrop.fog.near, backdrop.fog.far);
    if (builders[backdrop.type]) hideFloor(stage.environment);
    stage.scene.add(root);
    if (studio.look === 'design_materials' && studio.materials) designMaterials(stage.model, studio.materials, keep);
    if (studio.look === 'toon') toon(stage.scene, studio.toon || {}, keep);
    return {
        root,
        dispose() {
            stage.scene.remove(root);
            for (const thing of owned) if (thing && typeof thing.dispose === 'function') thing.dispose();
        },
    };
}

/** The floor of the set stays a solid for the checks; its plane and grid are hidden where the backdrop draws its own ground. */
function hideFloor(environment) {
    if (!environment || !environment.root) return;
    environment.root.traverse((node) => {
        if (node.name === 'floor:FLOOR') node.visible = false;
    });
}

/** @return {THREE.Mesh} */
function mesh(geometry, material, keep, name) {
    const m = new THREE.Mesh(keep(geometry), keep(material));
    m.name = name;
    m.receiveShadow = true;
    return m;
}

/** A floor that curves up into a round wall: a lathe of an L profile with a quarter-circle cove. */
function cyclorama(spec, keep) {
    const r = spec.radius_m;
    const c = spec.cove_m;
    const profile = [new THREE.Vector2(0, 0), new THREE.Vector2(r - c, 0)];
    for (let i = 1; i <= 12; i++) {
        const a = (i / 12) * (Math.PI / 2);
        profile.push(new THREE.Vector2(r - c + Math.sin(a) * c, c - Math.cos(a) * c));
    }
    profile.push(new THREE.Vector2(r, spec.height_m));
    const material = new THREE.MeshStandardMaterial({ color: spec.color, roughness: 0.92, metalness: 0, side: THREE.BackSide });
    const cove = mesh(new THREE.LatheGeometry(profile, 96), material, keep, 'studio-cyclorama');
    const group = new THREE.Group();
    group.add(cove);
    return group;
}

/** Dark gloss floor, a round podium under the subject, light walls behind the set walls. */
function showroom(spec, keep) {
    const group = new THREE.Group();
    const floor = mesh(new THREE.CircleGeometry(40, 64), new THREE.MeshStandardMaterial({ color: spec.floor_color, roughness: spec.floor_roughness, metalness: 0.2 }), keep, 'studio-showroom-floor');
    floor.rotation.x = -Math.PI / 2;
    floor.position.y = 0.001;
    group.add(floor);
    const podium = mesh(new THREE.CylinderGeometry(spec.podium_radius_m, spec.podium_radius_m * 1.03, spec.podium_height_m, 96), new THREE.MeshStandardMaterial({ color: '#d8d6d0', roughness: 0.35, metalness: 0.1 }), keep, 'studio-podium');
    podium.position.y = spec.podium_height_m / 2;
    podium.castShadow = true;
    group.add(podium);
    const ring = mesh(new THREE.TorusGeometry(spec.podium_radius_m * 1.01, 0.012, 8, 128), new THREE.MeshStandardMaterial({ color: '#ffffff', emissive: '#ffffff', emissiveIntensity: 1.5 }), keep, 'studio-podium-light');
    ring.rotation.x = Math.PI / 2;
    ring.position.y = spec.podium_height_m - 0.01;
    group.add(ring);
    return group;
}

/** Road strip with edge and centre lines, grass, and a ring of peaks far away. */
function mountains(spec, keep) {
    const group = road(spec, keep, '#6f7d4f');
    const rock = keep(new THREE.MeshStandardMaterial({ color: '#5d6672', roughness: 1, flatShading: true }));
    const snow = keep(new THREE.MeshStandardMaterial({ color: '#eef2f6', roughness: 0.9, flatShading: true }));
    for (let i = 0; i < 18; i++) {
        const a = (i / 18) * Math.PI * 2 + 0.17 * Math.sin(i * 7.3);
        const h = 18 + 14 * (0.5 + 0.5 * Math.sin(i * 2.71));
        const w = 22 + 8 * (0.5 + 0.5 * Math.cos(i * 1.93));
        const peak = new THREE.Mesh(keep(new THREE.ConeGeometry(w, h, 7, 1)), rock);
        peak.position.set(Math.sin(a) * spec.ring_radius_m, h / 2 - 1, Math.cos(a) * spec.ring_radius_m);
        peak.rotation.y = i;
        const cap = new THREE.Mesh(keep(new THREE.ConeGeometry(w * 0.32, h * 0.32, 7, 1)), snow);
        cap.position.y = h * 0.34;
        peak.add(cap);
        group.add(peak);
    }
    return group;
}

/** Dark road, sidewalks, two rows of blocks with lit windows, neon signs and street lamps on each side. */
function city(spec, keep) {
    if (spec.layout_version === 2) return cityV2(spec, keep);
    const group = road(spec, keep, '#202227');
    const half = spec.road_width_m / 2;
    const walk = keep(new THREE.MeshStandardMaterial({ color: '#2c2e33', roughness: 0.8 }));
    const windows = keep(windowTexture());
    const neon = ['#ff3fa4', '#35d6ff', '#ffd23f', '#7cff6b'];
    for (const side of [-1, 1]) {
        const sidewalk = new THREE.Mesh(keep(new THREE.BoxGeometry(4, 0.15, 120)), walk);
        sidewalk.position.set(side * (half + 2), 0.075, 0);
        sidewalk.receiveShadow = true;
        group.add(sidewalk);
        for (let row = 0; row < spec.block_rows; row++) {
            for (let k = -6; k <= 6; k++) {
                const height = 9 + ((k * 7 + row * 3 + (side > 0 ? 5 : 0)) % 5) * 4;
                const depth = 8;
                const material = keep(new THREE.MeshStandardMaterial({ color: '#15171c', roughness: 0.7, emissive: '#ffffff', emissiveMap: windows, emissiveIntensity: 0.55 }));
                const block = new THREE.Mesh(keep(new THREE.BoxGeometry(depth, height, 8.6)), material);
                block.position.set(side * (half + 4 + depth / 2 + row * 10), height / 2, k * 9.2);
                group.add(block);
                if (row === 0 && k % 2 === 0) {
                    const color = neon[(k + 6 + (side > 0 ? 1 : 0)) % neon.length];
                    const sign = new THREE.Mesh(keep(new THREE.BoxGeometry(0.15, 0.7, 3)), keep(new THREE.MeshStandardMaterial({ color, emissive: color, emissiveIntensity: 2.2 })));
                    sign.position.set(side * (half + 4 - 0.1), 3.6, k * 9.2);
                    group.add(sign);
                }
            }
            for (let k = -5; k <= 5; k++) {
                const pole = new THREE.Mesh(keep(new THREE.CylinderGeometry(0.06, 0.08, 5, 8)), walk);
                pole.position.set(side * (half + 0.6), 2.5, k * 11 + 5);
                const head = new THREE.Mesh(keep(new THREE.BoxGeometry(0.6, 0.12, 0.3)), keep(new THREE.MeshStandardMaterial({ color: '#fff3d1', emissive: '#ffe3a1', emissiveIntensity: 2 })));
                head.position.set(-side * 0.3, 2.5, 0);
                pole.add(head);
                group.add(pole);
            }
        }
    }
    return group;
}

function cityV2(spec, keep) {
    const group = road(spec, keep, '#202227');
    const layout = cityLayout(spec);
    const walk = keep(new THREE.MeshStandardMaterial({ color: '#2c2e33', roughness: 0.8 }));
    const windows = keep(windowTexture());
    const blockMaterial = keep(new THREE.MeshStandardMaterial({ color: '#15171c', roughness: 0.7, emissive: '#ffffff', emissiveMap: windows, emissiveIntensity: 0.55 }));
    const box = (row, material, name) => {
        const node = mesh(new THREE.BoxGeometry(...row.size), material, keep, name);
        node.position.fromArray(row.position); group.add(node); return node;
    };
    layout.sidewalks.forEach((row) => box(row, walk, 'studio-sidewalk'));
    layout.blocks.forEach((row) => box(row, blockMaterial, 'studio-city-block'));
    layout.signs.forEach((row) => box(row, new THREE.MeshStandardMaterial({ color: row.color, emissive: row.color, emissiveIntensity: 2.2 }), 'studio-neon'));
    for (const row of layout.lamps) {
        const pole = mesh(new THREE.CylinderGeometry(0.06, 0.08, 5, 8), walk, keep, 'studio-street-lamp');
        pole.position.fromArray(row.position);
        const material = new THREE.MeshStandardMaterial({ color: '#fff3d1', emissive: '#ffe3a1', emissiveIntensity: 2 });
        const head = mesh(new THREE.BoxGeometry(0.6, 0.12, 0.3), material, keep, 'studio-street-lamp-head');
        head.position.set(-row.side * 0.3, 2.5, 0); pole.add(head); group.add(pole);
    }
    return group;
}

/** Sand and a ring of low dunes. */
function dunes(spec, keep) {
    const group = new THREE.Group();
    const sand = keep(new THREE.MeshStandardMaterial({ color: spec.ground_color, roughness: 1 }));
    const ground = new THREE.Mesh(keep(new THREE.CircleGeometry(160, 64)), sand);
    ground.rotation.x = -Math.PI / 2;
    ground.position.y = -0.002;
    ground.receiveShadow = true;
    group.add(ground);
    for (let i = 0; i < 26; i++) {
        const a = (i / 26) * Math.PI * 2;
        const dune = new THREE.Mesh(keep(new THREE.SphereGeometry(1, 24, 12)), sand);
        dune.scale.set(14 + 6 * Math.sin(i * 1.7), 3.5 + 2.5 * (0.5 + 0.5 * Math.cos(i * 2.3)), 9);
        dune.position.set(Math.sin(a) * (spec.ring_radius_m + 6 * Math.sin(i * 3.1)), -0.6, Math.cos(a) * (spec.ring_radius_m + 6 * Math.sin(i * 3.1)));
        dune.rotation.y = a;
        group.add(dune);
    }
    return group;
}

/** A road strip along Z with its lines over a large ground. */
function road(spec, keep, groundColor) {
    const group = new THREE.Group();
    const terrain = terrainData(spec);
    const groundGeometry = terrain ? new THREE.BufferGeometry() : new THREE.CircleGeometry(160, 64);
    if (terrain) {
        groundGeometry.setAttribute('position', new THREE.BufferAttribute(terrain.positions, 3));
        groundGeometry.setIndex(new THREE.BufferAttribute(terrain.indices, 1));
        groundGeometry.computeVertexNormals();
    }
    const ground = new THREE.Mesh(keep(groundGeometry), keep(new THREE.MeshStandardMaterial({ color: spec.ground_color || groundColor, roughness: 1 })));
    if (!terrain) { ground.rotation.x = -Math.PI / 2; ground.position.y = -0.003; }
    ground.receiveShadow = true;
    group.add(ground);
    if (spec.reflection) group.add(keep(wetRoad(spec)));
    const asphalt = keep(new THREE.MeshStandardMaterial({ color: spec.road_color, roughness: spec.road_roughness ?? 0.85, metalness: 0 }));
    const line = keep(new THREE.MeshStandardMaterial({ color: spec.line_color, roughness: 0.6 }));
    const path = Array.isArray(spec.road_path) && spec.road_path.length >= 2 ? spec.road_path : null;
    if (path && !(path.length === 2 && Math.abs(path[0][0]) < 1e-6 && Math.abs(path[1][0]) < 1e-6)) {
        // A road that follows the route of the vehicle: one strip per segment, extended 160 m before the first point and
        // after the last, a disc at every bend, a centre line on every segment.
        const pts = path.map((p) => new THREE.Vector3(p[0], 0, p[2]));
        const first = pts[0].clone().sub(pts[1]).normalize().multiplyScalar(160).add(pts[0]);
        const last = pts[pts.length - 1].clone().sub(pts[pts.length - 2]).normalize().multiplyScalar(160).add(pts[pts.length - 1]);
        const all = [first, ...pts, last];
        for (let i = 1; i < all.length; i++) {
            const a = all[i - 1];
            const b = all[i];
            const length = a.distanceTo(b);
            const heading = Math.atan2(b.x - a.x, b.z - a.z);
            const piece = new THREE.Mesh(keep(new THREE.PlaneGeometry(spec.road_width_m, length)), asphalt);
            piece.rotation.set(-Math.PI / 2, 0, heading, 'YXZ');
            piece.rotation.order = 'YXZ';
            piece.rotation.y = heading;
            piece.rotation.x = -Math.PI / 2;
            piece.position.set((a.x + b.x) / 2, 0.002, (a.z + b.z) / 2);
            piece.receiveShadow = true;
            group.add(piece);
            const centreLine = new THREE.Mesh(keep(new THREE.PlaneGeometry(0.15, length)), line);
            centreLine.rotation.order = 'YXZ';
            centreLine.rotation.y = heading;
            centreLine.rotation.x = -Math.PI / 2;
            centreLine.position.set((a.x + b.x) / 2, 0.004, (a.z + b.z) / 2);
            group.add(centreLine);
            if (i < all.length - 1) {
                const bend = new THREE.Mesh(keep(new THREE.CircleGeometry(spec.road_width_m / 2, 32)), asphalt);
                bend.rotation.x = -Math.PI / 2;
                bend.position.set(b.x, 0.0021, b.z);
                group.add(bend);
            }
        }
        return group;
    }
    const strip = new THREE.Mesh(keep(new THREE.PlaneGeometry(spec.road_width_m, 320)), asphalt);
    strip.rotation.x = -Math.PI / 2;
    strip.position.y = 0.002;
    strip.receiveShadow = true;
    group.add(strip);
    for (const x of [-spec.road_width_m / 2 + 0.25, spec.road_width_m / 2 - 0.25]) {
        const edge = new THREE.Mesh(keep(new THREE.PlaneGeometry(0.15, 320)), line);
        edge.rotation.x = -Math.PI / 2;
        edge.position.set(x, 0.004, 0);
        group.add(edge);
    }
    for (let z = -158; z < 160; z += 6) {
        const dash = new THREE.Mesh(keep(new THREE.PlaneGeometry(0.15, 3)), line);
        dash.rotation.x = -Math.PI / 2;
        dash.position.set(0, 0.004, z);
        group.add(dash);
    }
    return group;
}

/** A grid of lit and dark windows, fixed by its seed so every frame shows the same city. */
function windowTexture() {
    const canvas = typeof OffscreenCanvas !== 'undefined' ? new OffscreenCanvas(64, 128) : document.createElement('canvas');
    canvas.width = 64;
    canvas.height = 128;
    const g = canvas.getContext('2d');
    g.fillStyle = '#000000';
    g.fillRect(0, 0, 64, 128);
    let seed = 7;
    const next = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
    for (let y = 4; y < 124; y += 10) {
        for (let x = 4; x < 60; x += 10) {
            if (next() < 0.42) {
                g.fillStyle = next() < 0.7 ? '#ffd9a0' : '#bfe0ff';
                g.fillRect(x, y, 5, 6);
            }
        }
    }
    const texture = new THREE.CanvasTexture(canvas);
    texture.wrapS = THREE.RepeatWrapping;
    texture.wrapT = THREE.RepeatWrapping;
    texture.repeat.set(2, 2);
    texture.colorSpace = THREE.SRGBColorSpace;
    return texture;
}

/** none: plain colour; day and sunset: the Sky addon with a sun high or low; night: dark colour and stars. */
function sky(scene, root, spec, keep) {
    if (spec.sky === 'set') return;
    if (spec.sky === 'none') {
        scene.background = new THREE.Color(spec.color || spec.wall_color || '#d9d7d2');
        return;
    }
    if (spec.sky === 'night') {
        scene.background = new THREE.Color('#070a14');
        const positions = [];
        let seed = 11;
        const next = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
        for (let i = 0; i < 600; i++) {
            const a = next() * Math.PI * 2;
            const e = 0.08 + next() * 1.3;
            positions.push(Math.cos(e) * Math.sin(a) * 150, Math.sin(e) * 150, Math.cos(e) * Math.cos(a) * 150);
        }
        const geometry = keep(new THREE.BufferGeometry());
        geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
        const stars = new THREE.Points(geometry, keep(new THREE.PointsMaterial({ color: '#ffffff', size: 0.6, sizeAttenuation: true, fog: false })));
        stars.name = 'studio-stars';
        root.add(stars);
        return;
    }
    const sky = new Sky();
    sky.name = 'studio-sky';
    sky.scale.setScalar(180);
    const elevation = spec.sky === 'sunset' ? 3 : 38;
    const azimuth = spec.sky === 'sunset' ? 230 : 150;
    const phi = THREE.MathUtils.degToRad(90 - elevation);
    const theta = THREE.MathUtils.degToRad(azimuth);
    const u = sky.material.uniforms;
    u.turbidity.value = spec.sky === 'sunset' ? 6 : 2;
    u.rayleigh.value = spec.sky === 'sunset' ? 2.5 : 1;
    u.mieCoefficient.value = 0.005;
    u.mieDirectionalG.value = 0.8;
    u.sunPosition.value.setFromSphericalCoords(1, phi, theta);
    sky.material.fog = false;
    keep(sky.geometry);
    keep(sky.material);
    root.add(sky);
}

/**
 * Every part with a resolved material gets it on the meshes of its finished shape ("<part>.default"); a region of it
 * ("<part>#<n>", the n-th child of that shape) may have its own. The shape of a variant keeps the material the model gives
 * it (an unfinished state stays unfinished): only a variant without a material of its own shows the finished part. A piece
 * with a material of its own (a 1.1.0 model: tyre, bolts, glass) keeps it when the whole part is given another.
 */
function designMaterials(model, materials, keep) {
    if (!model || !model.root) return;
    const made = new Map();
    const bases = new Map();
    model.root.traverse((node) => { if (node.userData && node.userData.part_id && !bases.has(node.userData.part_id)) bases.set(node.userData.part_id, baseMaterialOf(node)); });
    model.root.traverse((node) => {
        if (!node.isMesh) return;
        let part = node;
        let shape = null;
        let region = null;
        while (part && !(part.userData && part.userData.part_id)) {
            if (part.parent && /^P[0-9]{2,3}\./.test(part.parent.name || '')) { shape = part.parent; region = part.parent.children.indexOf(part); }
            if (/^P[0-9]{2,3}\./.test(part.name || '')) shape = shape || part;
            part = part.parent;
        }
        if (!part) return;
        const id = part.userData.part_id;
        if (shape && !shape.name.endsWith('.default') && node.material !== bases.get(id)) return;
        const key = region !== null && materials[`${id}#${region}`] ? `${id}#${region}` : id;
        const spec = materials[key];
        if (!spec || (key === id && node.userData.own_material === true)) return;
        if (!made.has(key)) {
            const material = new THREE.MeshPhysicalMaterial({
                color: new THREE.Color(spec.color), roughness: spec.roughness, metalness: spec.metalness, clearcoat: spec.clearcoat || 0, clearcoatRoughness: 0.08,
                emissive: new THREE.Color(spec.emissive || '#000000'), emissiveIntensity: spec.emissive_intensity || 0,
                transparent: typeof spec.opacity === 'number' && spec.opacity < 1, opacity: typeof spec.opacity === 'number' ? spec.opacity : 1, side: THREE.DoubleSide,
            });
            material.name = `${key}.${spec.material_id}`;
            made.set(key, keep(material));
        }
        node.material = made.get(key);
    });
}

/** @return {THREE.Material|null} the material of the finished shape of a part (the first mesh of "<part>.default") */
function baseMaterialOf(part) {
    const shape = part.children.find((child) => (child.name || '').endsWith('.default'));
    let found = null;
    if (shape) shape.traverse((node) => { if (!found && node.isMesh) found = node.material; });
    return found;
}

/** Banded shading on every lit mesh and an outline along the hard edges of the solid ones (never on skinned meshes). */
function toon(scene, spec, keep) {
    const bands = Math.max(2, spec.bands || 3);
    const data = new Uint8Array(bands * 4);
    for (let i = 0; i < bands; i++) data.set([0, 0, 0, 255].map((v, k) => (k < 3 ? Math.round((255 * (i + 0.5)) / bands) : v)), i * 4);
    const gradient = keep(new THREE.DataTexture(data, bands, 1, THREE.RGBAFormat));
    gradient.minFilter = THREE.NearestFilter;
    gradient.magFilter = THREE.NearestFilter;
    gradient.needsUpdate = true;
    const outline = spec.outline ? keep(new THREE.LineBasicMaterial({ color: spec.outline.color })) : null;
    const meshes = [];
    scene.traverse((node) => { if (node.isMesh && node.material && !(node.material instanceof THREE.ShaderMaterial)) meshes.push(node); });
    for (const node of meshes) {
        const source = Array.isArray(node.material) ? node.material[0] : node.material;
        const material = keep(new THREE.MeshToonMaterial({
            color: source.color ? source.color.clone() : new THREE.Color('#cccccc'), gradientMap: gradient,
            emissive: source.emissive ? source.emissive.clone() : new THREE.Color('#000000'), emissiveIntensity: source.emissiveIntensity ?? 1,
            emissiveMap: source.emissiveMap || null, transparent: source.transparent, opacity: source.opacity ?? 1, side: source.side,
        }));
        node.material = material;
        if (outline && !node.isSkinnedMesh && node.geometry && node.geometry.attributes.position.count < 60000 && !/^studio-(sky|cyclorama|showroom-floor)/.test(node.name)) {
            const edges = new THREE.LineSegments(keep(new THREE.EdgesGeometry(node.geometry, spec.outline.threshold_deg || 30)), outline);
            edges.name = `${node.name}.outline`;
            edges.raycast = () => {};
            node.add(edges);
        }
    }
}
