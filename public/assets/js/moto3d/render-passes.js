import * as THREE from '../../vendor/three/three.module.js';
import { RoomEnvironment } from '../../vendor/three/addons/environments/RoomEnvironment.js';
import { EffectComposer } from '../../vendor/three/addons/postprocessing/EffectComposer.js';
import { RenderPass } from '../../vendor/three/addons/postprocessing/RenderPass.js';
import { BokehPass } from '../../vendor/three/addons/postprocessing/BokehPass.js';
import { OutputPass } from '../../vendor/three/addons/postprocessing/OutputPass.js';
import { StudioEffectsPass } from './studio-effects-pass.js';
import { effectsEnabled } from './studio-effects-policy.js';

/**
 * Clay-look rendering: ACES tone mapping, sRGB output, hemisphere + directional light, a room environment map for
 * metal readability, optional depth of field (BokehPass) driven by camera focus_m + aperture (f-number) for rack focus,
 * and catalog-pinned studio bloom/vignette before the final tone mapping and colour-space conversion.
 * The canvas keeps its drawing buffer so a frame can be read right after it is rendered.
 */

/**
 * @param {{canvas?:HTMLCanvasElement, width:number, height:number, pixelRatio?:number, preserveDrawingBuffer?:boolean}} options
 * @return {THREE.WebGLRenderer}
 */
export function createRenderer(options) {
    const renderer = new THREE.WebGLRenderer({
        canvas: options.canvas,
        antialias: true,
        preserveDrawingBuffer: options.preserveDrawingBuffer !== false,
        alpha: false,
        powerPreference: 'high-performance',
    });
    renderer.setPixelRatio(options.pixelRatio || 1);
    renderer.setSize(options.width, options.height, false);
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.0;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.PCFSoftShadowMap;
    return renderer;
}

/**
 * Room environment map (deterministic) for reflections.
 * @param {THREE.WebGLRenderer} renderer
 * @return {THREE.Texture}
 */
export function createEnvironmentMap(renderer) {
    const pmrem = new THREE.PMREMGenerator(renderer);
    const texture = pmrem.fromScene(new RoomEnvironment(renderer), 0.04).texture;
    pmrem.dispose();
    return texture;
}

/**
 * A photo studio for the viewer of a model: soft boxes above, beside, ahead and behind in a dark room, so paint and metal
 * show their shape by what they mirror. The frames of a shot never use it.
 * @param {THREE.WebGLRenderer} renderer
 * @return {THREE.Texture}
 */
export function createStudioEnvironmentMap(renderer) {
    const room = new THREE.Scene();
    room.background = new THREE.Color('#1a1b1f');
    const owned = [];
    const box = (width, height, power, position, color = '#ffffff') => {
        const geometry = new THREE.PlaneGeometry(width, height);
        const material = new THREE.MeshBasicMaterial({ color: new THREE.Color(color).multiplyScalar(power), side: THREE.DoubleSide });
        const lamp = new THREE.Mesh(geometry, material);
        lamp.position.set(...position);
        lamp.lookAt(0, 0.4, 0);
        room.add(lamp);
        owned.push(geometry, material);
    };
    box(5, 2.4, 7, [0, 5, 0]);
    box(1, 5, 9, [5, 2.2, 1.5]);
    box(1, 5, 8, [-5, 2.2, 1.2]);
    box(5, 0.8, 5, [0, 2.6, 5.5]);
    box(4, 0.8, 4, [0, 2.2, -5.5], '#dfe9ff');
    const floor = new THREE.Mesh(new THREE.CircleGeometry(9, 40), new THREE.MeshBasicMaterial({ color: '#34363b' }));
    floor.rotation.x = -Math.PI / 2;
    floor.position.y = -0.6;
    room.add(floor);
    owned.push(floor.geometry, floor.material);
    const pmrem = new THREE.PMREMGenerator(renderer);
    const texture = pmrem.fromScene(room, 0.015).texture;
    pmrem.dispose();
    for (const thing of owned) thing.dispose();
    return texture;
}

/**
 * The lights that go with createStudioEnvironmentMap(): one key with a close, sharp shadow; the soft boxes do the rest.
 * @return {THREE.Group}
 */
export function createStudioLights() {
    const group = new THREE.Group();
    group.name = 'studio-lights';
    const key = new THREE.DirectionalLight('#ffffff', 1.6);
    key.position.set(1.8, 4, 1.6);
    key.castShadow = true;
    key.shadow.mapSize.set(2048, 2048);
    Object.assign(key.shadow.camera, { left: -1.8, right: 1.8, top: 1.8, bottom: -1.8, near: 0.5, far: 9 });
    key.shadow.bias = -0.0004;
    key.shadow.normalBias = 0.006;
    key.shadow.radius = 4;
    group.add(key);
    group.add(key.target);
    return group;
}

/**
 * Default clay lights (used when the plan gives none, and always in model mode).
 * @return {THREE.Group}
 */
export function createClayLights() {
    const group = new THREE.Group();
    group.name = 'clay-lights';
    group.add(new THREE.HemisphereLight('#ffffff', '#5a5852', 1.1));
    const key = new THREE.DirectionalLight('#ffffff', 1.7);
    key.position.set(3, 6, 4);
    key.castShadow = true;
    key.shadow.mapSize.set(2048, 2048);
    Object.assign(key.shadow.camera, { left: -4, right: 4, top: 4, bottom: -4, near: 0.5, far: 30 });
    key.shadow.bias = -0.0004;
    group.add(key);
    group.add(key.target);
    const fill = new THREE.DirectionalLight('#dfe7ff', 0.5);
    fill.position.set(-4, 3, -3);
    group.add(fill);
    return group;
}

/**
 * BokehShader blur factor per metre of depth difference for a thin lens: CoC = f^2 |d - s| / (N (s - f) d),
 * as a fraction of the film height, converted to the shader's UV units.
 * @param {{focal_mm:number, aperture:number, focus_m:number, film_gauge_mm:number}} camera
 * @param {number} aspect
 * @return {number}
 */
export function bokehAperture(camera, aspect) {
    const f = camera.focal_mm / 1000;
    const s = Math.max(camera.focus_m, f * 1.5);
    const filmHeight = (camera.film_gauge_mm || 36) / 1000 / Math.max(aspect, 1);
    const cocPerMetre = (f * f) / (camera.aperture * (s - f) * s * filmHeight);
    return (cocPerMetre * 1.25) / Math.max(aspect, 1e-3);
}

/**
 * Frame pipeline: plain render, or one shared composer for depth of field and the scene's pinned studio effects.
 */
export class FramePipeline {
    /**
     * @param {THREE.WebGLRenderer} renderer
     * @param {THREE.Scene} scene
     * @param {THREE.PerspectiveCamera} camera
     * @param {number} width
     * @param {number} height
     */
    constructor(renderer, scene, camera, width, height) {
        this.renderer = renderer;
        this.scene = scene;
        this.camera = camera;
        this.width = width;
        this.height = height;
        this.composer = null;
        this.bokeh = null;
        this.effects = scene.userData.studio_effects || null;
        this.effectsPass = null;
    }

    /**
     * @return {void}
     */
    ensureComposer() {
        if (this.composer) return;
        const target = new THREE.WebGLRenderTarget(this.width, this.height, { type: THREE.HalfFloatType, samples: 4 });
        this.composer = new EffectComposer(this.renderer, target);
        this.composer.setPixelRatio(1);
        this.composer.setSize(this.width, this.height);
        this.renderPass = new RenderPass(this.scene, this.camera);
        this.composer.addPass(this.renderPass);
        this.bokeh = new BokehPass(this.scene, this.camera, { focus: 2, aperture: 0.01, maxblur: 0.02 });
        this.composer.addPass(this.bokeh);
        if (effectsEnabled(this.effects)) {
            this.effectsPass = new StudioEffectsPass(this.effects);
            this.composer.addPass(this.effectsPass);
        }
        this.outputPass = new OutputPass();
        this.composer.addPass(this.outputPass);
    }

    /**
     * @param {number} width
     * @param {number} height
     * @return {void}
     */
    setSize(width, height) {
        this.width = width;
        this.height = height;
        this.renderer.setSize(width, height, false);
        if (this.composer) this.composer.setSize(width, height);
    }

    /**
     * @param {{focus_m:number|null, aperture:number|null, focal_mm:number, film_gauge_mm:number}|null} cameraState
     * @param {THREE.Camera|null} camera another camera (viewer orbit) without depth of field
     * @return {void}
     */
    render(cameraState, camera = null) {
        const useDof = !camera && cameraState && typeof cameraState.focus_m === 'number' && typeof cameraState.aperture === 'number' && cameraState.aperture > 0;
        if (!useDof && !effectsEnabled(this.effects)) {
            this.renderer.setRenderTarget(null);
            this.renderer.render(this.scene, camera || this.camera);
            return;
        }
        this.ensureComposer();
        this.renderPass.camera = camera || this.camera;
        this.bokeh.enabled = !!useDof;
        const aspect = this.width / this.height;
        if (useDof) {
            this.bokeh.uniforms.focus.value = cameraState.focus_m;
            this.bokeh.uniforms.aperture.value = bokehAperture(cameraState, aspect);
            this.bokeh.uniforms.maxblur.value = 0.02;
        }
        this.composer.render(0);
    }

    /**
     * @return {void}
     */
    dispose() {
        if (this.composer) {
            this.composer.renderTarget1.dispose();
            this.composer.renderTarget2.dispose();
            if (this.bokeh) this.bokeh.dispose();
            if (this.effectsPass) this.effectsPass.dispose();
            this.outputPass.dispose();
            this.composer.copyPass.dispose();
        }
    }
}

/** @var {number} the size of the ID pass against the output frame (a quarter of 1080 x 1920 is 270 x 480) */
export const MASK_SCALE = 0.25;

/** @var {number} a subject that covers fewer pixels than this in the ID pass is counted again at the size of the output frame: a lamp of ten pixels falls between the pixels of the pass on one frame and not on the next */
export const MASK_MIN_COUNT = 256;

/** @var {number} the red value from which a pixel of a mask belongs to the subject */
export const MASK_THRESHOLD = 127;

/** @var {number} how many times wider than the frame the drawing of a subject alone is that measures what of it lies outside the frame */
export const CROP_ZOOM = 3;

/** @var {string} the owner the ID pass names for a pixel no reference of the stage owns (the room, the floor) */
export const OWNER_SCENE = 'scene';

/** @var {string} the owner the ID pass names for a contact patch drawn over the subject */
export const OWNER_COVER = 'cover';

/**
 * The reference each mesh of a stage belongs to, for the ID pass to name what hides a subject: a part of the model
 * part:Pnn (a part held in a hand stays that part), a prop of the stage by its tool ref, a generic tool tool:<id>, a
 * component of the set object:<id>, a person character:CHnn (with what they wear), any other mesh of the model vehicle;
 * the most specific reference first, each mesh once.
 * @param {object} stage
 * @return {Map<THREE.Object3D, string>}
 */
export function stageOwners(stage) {
    const owners = new Map();
    const claim = (ref, object) => {
        const root = object && object.root && object.root.isObject3D ? object.root : object;
        if (root && root.isObject3D) root.traverse((node) => { if (node.material && !owners.has(node)) owners.set(node, ref); });
    };
    const each = (map, visit) => { if (map && typeof map.forEach === 'function') map.forEach(visit); };
    if (stage.model) each(stage.model.parts, (group, id) => claim(`part:${id}`, group));
    each(stage.props, (prop, ref) => claim(String(ref), prop));
    each(stage.tools, (tool, id) => claim(`tool:${id}`, tool));
    if (stage.environment) each(stage.environment.objects, (object, id) => claim(`object:${id}`, object));
    each(stage.characters, (person, id) => claim(`character:${id}`, person));
    if (stage.model) claim('vehicle', stage.model.root);
    return owners;
}

/**
 * The Three.js objects a reference names in a stage (createStage): "vehicle" the root of the model, part:Pnn its part,
 * character:CHnn the root of the mannequin, object:XXnn the component of the set, tool:<id> the prop of the stage
 * (stage.props by tool ref, when the stage builds props) or its generic tool, a hand CHnn.hand_l / CHnn.hand_r (or
 * effector:CHnn.hand_x) the hand mesh of the person's skin (character-skin.js, posed, gloved or not) or else the hand
 * bone of that mannequin with its fingers, gloves and what it wears (the whole mannequin when it has no such bone),
 * another effector CHnn.<effector> the person (mannequin root, with its skin and clothes), surface:<id> the mark of
 * that surface event (stage.visuals.marks, execution-runtime.js buildExecutionVisuals). A part measured on its lens (a
 * lit point, `lit_point`, or a requirement on the lens region of the part regions contract, `region.kind` lens) is its
 * lens faces alone (`userData.lamp_lens`), none when the lamp has no lens.
 * @param {object} stage
 * @param {string} ref
 * @param {{lit_point?:boolean, region?:{kind:string}|null}} options
 * @return {THREE.Object3D[]}
 */
export function subjectObjects(stage, ref, options = {}) {
    const found = [];
    const add = (object) => { if (object) found.push(object.root && object.root.isObject3D ? object.root : object); };
    const surface = /^surface:(.+)$/.exec(ref);
    if (surface) {
        const mark = stage.visuals && stage.visuals.marks && typeof stage.visuals.marks.get === 'function' ? stage.visuals.marks.get(surface[1]) : null;
        if (mark && mark.object3d && mark.object3d.isObject3D) found.push(mark.object3d);
        return found;
    }
    const hand = /^(?:effector:)?(CH\d+)\.(hand_l|hand_r)$/.exec(ref);
    const mannequin = hand && stage.characters && typeof stage.characters.get === 'function' ? stage.characters.get(hand[1]) : null;
    const skinned = mannequin && mannequin.skin && mannequin.skin.meshes ? mannequin.skin.meshes.get(hand[2]) : null;
    if (skinned && skinned.isObject3D) return [skinned];
    if (mannequin && mannequin.bones && mannequin.bones[hand[2]] && mannequin.bones[hand[2]].isObject3D) return [mannequin.bones[hand[2]]];
    if (ref === 'vehicle') add(stage.model && stage.model.root);
    const part = /^part:(P\d+)$/.exec(ref);
    if (part && (options.lit_point || (options.region && options.region.kind === 'lens')) && stage.model && stage.model.parts) {
        const group = stage.model.parts.get(part[1]);
        if (group) group.traverse((node) => { if (node.isMesh && node.userData.lamp_lens === true) found.push(node); });
        return found;
    }
    if (part && stage.model && stage.model.parts) add(stage.model.parts.get(part[1]));
    const person = /^(?:character:|effector:)?(CH\d+)(?:\.[a-z_]+)?$/.exec(ref);
    if (person && stage.characters) add(stage.characters.get(person[1]));
    const object = /^object:(.+)$/.exec(ref);
    if (object && stage.environment && stage.environment.objects) add(stage.environment.objects.get(object[1]));
    const tool = /^tool:(.+)$/.exec(ref);
    if (tool) {
        if (stage.props && typeof stage.props.get === 'function' && stage.props.get(ref)) add(stage.props.get(ref));
        else if (stage.tools) add(stage.tools.get(tool[1]));
    }
    return found.filter((item) => item && item.isObject3D);
}

/**
 * @param {THREE.Object3D} node a lens face of a lamp (model-builder.js splitLampLens)
 * @return {boolean} whether it glows on the frame drawn now: its material is emissive with a colour and an intensity above 0
 */
export function litLens(node) {
    const materials = Array.isArray(node.material) ? node.material : [node.material];
    return materials.some((material) => material && material.emissive && material.emissive.getHex() !== 0 && Number(material.emissiveIntensity) > 0);
}

/**
 * What a person wears at a state, as objects of the stage: every tool the state marks worn by that person
 * (state.tools[id].worn "CHnn.<slot>") and shows. The stage places a worn item in the world, not under the mannequin, so
 * the render layer adds it to the person it is part of (a helmet on the head of its wearer hides nothing of them).
 * @param {object} stage
 * @param {object} state a result of stage.stateAt
 * @param {string} id CHnn
 * @return {THREE.Object3D[]}
 */
export function wornObjects(stage, state, id) {
    const found = [];
    for (const [key, tool] of Object.entries((state && state.tools) || {}).sort((a, b) => (a[0] < b[0] ? -1 : 1))) {
        if (tool && tool.visible !== false && typeof tool.worn === 'string' && tool.worn.startsWith(`${id}.`)) found.push(...subjectObjects(stage, `tool:${key}`));
    }
    return found;
}

/**
 * The hands of the action on a reference at a state: the hands that hold it (the grip of state.execution.hands whose
 * `holds` names it, or state.holding of that hand) and the hands a contact constraint of the execution puts on it at
 * that time (subject CHnn.hand_x, target the reference, start_ms ≤ t ≤ end_ms): the hand bones of the mannequins of
 * the stage, with their fingers and gloves. They are named on a measure of the render layer; they hide the reference
 * like every other mesh and never make it more readable.
 * @param {object} stage
 * @param {object} state a result of stage.stateAt
 * @param {string|null} ref
 * @param {Array<object>} constraints the constraints of the execution
 * @return {{hands:string[], objects:THREE.Object3D[]}} hands as CHnn.hand_l / CHnn.hand_r, sorted
 */
export function actionHands(stage, state, ref, constraints = []) {
    const hands = new Set();
    if (typeof ref === 'string' && ref !== '' && state) {
        const grips = (state.execution && state.execution.hands) || {};
        for (const [key, grip] of Object.entries(grips)) if (grip && grip.holds === ref && /^CH\d+\.hand_[lr]$/.test(key)) hands.add(key);
        for (const [key, held] of Object.entries(state.holding || {})) {
            const hand = /^(CH\d+)\.(l|r)$/.exec(key);
            if (hand && Array.isArray(held) && held.includes(ref)) hands.add(`${hand[1]}.hand_${hand[2]}`);
        }
        const t = Number(state.t_ms);
        for (const row of Array.isArray(constraints) ? constraints : []) {
            if (!row || row.kind !== 'contact' || row.target !== ref || !/^CH\d+\.hand_[lr]$/.test(String(row.subject))) continue;
            if (Number.isFinite(t) && row.start_ms <= t && t <= row.end_ms) hands.add(row.subject);
        }
    }
    const sorted = [...hands].sort();
    const objects = [];
    for (const key of sorted) {
        const [id, side] = key.split('.');
        const mannequin = stage.characters && typeof stage.characters.get === 'function' ? stage.characters.get(id) : null;
        const skinned = mannequin && mannequin.skin && mannequin.skin.meshes ? mannequin.skin.meshes.get(side) : null;
        const bone = skinned || (mannequin && mannequin.bones ? mannequin.bones[side] : null);
        if (bone && bone.isObject3D) objects.push(bone);
    }
    return { hands: sorted, objects };
}

/**
 * The pixels of an RGBA buffer that belong to a mask (red channel above MASK_THRESHOLD) and their box.
 * @param {Uint8Array} buffer width x height x 4 bytes
 * @param {number} width
 * @param {number} height
 * @return {{count:number, bbox:{x0:number, y0:number, x1:number, y1:number}|null}} bbox in pixels of the buffer, y from the bottom row as WebGL reads it
 */
export function maskCoverage(buffer, width, height) {
    let count = 0;
    let bbox = null;
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            if (buffer[(y * width + x) * 4] <= MASK_THRESHOLD) continue;
            count += 1;
            bbox = bbox ? { x0: Math.min(bbox.x0, x), y0: Math.min(bbox.y0, y), x1: Math.max(bbox.x1, x), y1: Math.max(bbox.y1, y) } : { x0: x, y0: y, x1: x, y1: y };
        }
    }
    return { count, bbox };
}

/**
 * The pixels of a mask inside a box of the same buffer (maskCoverage() bbox: inclusive, y from the bottom row).
 * @param {Uint8Array} buffer width x height x 4 bytes
 * @param {number} width
 * @param {{x0:number, y0:number, x1:number, y1:number}} box
 * @return {number}
 */
export function maskCoverageIn(buffer, width, box) {
    let count = 0;
    for (let y = box.y0; y <= box.y1; y++) {
        for (let x = box.x0; x <= box.x1; x++) if (buffer[(y * width + x) * 4] > MASK_THRESHOLD) count += 1;
    }
    return count;
}

/**
 * The ID pass of the render layer: how much of each required subject the rendered frame really shows. For a subject,
 * render A draws its meshes white and every other mesh black (writing depth, so other geometry hides it), render B draws
 * its meshes alone; occluded_frac = 1 - A / B. Lines, points, sprites and see-through meshes (opacity below 0.5) draw
 * nothing in either render; the background is black. A mesh whose userData.mask_region is true (the content region of
 * a screen: surface-marks.js) draws nothing in a normal render and here only as the subject it belongs to. The flat
 * materials keep the polygon offset of the material they stand for, so a mark drawn on its surface stays in front of it.
 * A subject may be measured at its own scale (a thin mark at the size of the output frame). Render A is the real scene:
 * every mesh that is not the subject hides it, the hands that hold or touch it included — nothing is drawn through and
 * nothing is merged with the subject. Every material, the background, the clear colour, the render target and the
 * shadow update of the renderer are put back after each measure, so the next frame renders as before.
 */
export class SubjectMaskPass {
    /**
     * @param {THREE.WebGLRenderer} renderer
     * @param {THREE.Scene} scene
     * @param {THREE.Camera} camera
     * @param {{width:number, height:number, scale?:number}} options the output frame size and the scale of the pass
     */
    constructor(renderer, scene, camera, options) {
        this.renderer = renderer;
        this.scene = scene;
        this.camera = camera;
        this.frame = { width: options.width, height: options.height };
        this.scale = options.scale || MASK_SCALE;
        this.width = Math.max(1, Math.round(options.width * this.scale));
        this.height = Math.max(1, Math.round(options.height * this.scale));
        this.target = new THREE.WebGLRenderTarget(this.width, this.height);
        this.buffer = new Uint8Array(this.width * this.height * 4);
        this.slots = new Map([[this.scale, { scale: this.scale, width: this.width, height: this.height, target: this.target, buffer: this.buffer }]]);
        this.materials = new Map();
        this.hidden = new THREE.MeshBasicMaterial({ colorWrite: false, depthWrite: false });
        this.ownerIndex = new Map();
        this.ownerRefs = [OWNER_SCENE];
    }

    /**
     * @param {string} ref
     * @return {number} the index the ID pass draws the reference in, from 1 (0 is the background)
     */
    indexOf(ref) {
        if (!this.ownerIndex.has(ref)) {
            this.ownerIndex.set(ref, this.ownerRefs.length);
            this.ownerRefs.push(ref);
        }
        return this.ownerIndex.get(ref);
    }

    /**
     * The flat colour of an index, five bits a channel set in the middle of an eight-step band, so a channel read back
     * a few steps off still names it.
     * @param {number} index
     * @param {THREE.Material} source the material the flat one stands for (side and polygon offset)
     * @return {THREE.MeshBasicMaterial}
     */
    ownerMaterial(index, source) {
        const side = source.side ?? THREE.FrontSide;
        const offset = source.polygonOffset === true;
        const factor = offset ? Number(source.polygonOffsetFactor) || 0 : 0;
        const units = offset ? Number(source.polygonOffsetUnits) || 0 : 0;
        const key = `owner|${index}|${side}|${offset ? `${factor}|${units}` : '-'}`;
        if (!this.materials.has(key)) {
            const channel = (shift) => ((((index >> shift) & 31) << 3) | 4) / 255;
            const material = new THREE.MeshBasicMaterial({ side, toneMapped: false, polygonOffset: offset, polygonOffsetFactor: factor, polygonOffsetUnits: units });
            material.color.setRGB(channel(0), channel(5), channel(10), THREE.LinearSRGBColorSpace);
            this.materials.set(key, material);
        }
        return this.materials.get(key);
    }

    /**
     * Draws every mesh of the scene in the colour of the reference it belongs to (stageOwners(); none: OWNER_SCENE, a
     * contact patch: OWNER_COVER), with depth, see-through meshes and screen regions drawing nothing as in draw().
     * @param {Map<THREE.Object3D, string>} owners
     * @param {{width:number, height:number, target:THREE.WebGLRenderTarget, buffer:Uint8Array}} slot
     * @return {Uint8Array} a copy of the pixels
     */
    drawOwners(owners, slot) {
        const swapped = [];
        this.scene.traverse((node) => {
            if (!node.material) return;
            const materials = Array.isArray(node.material) ? node.material : [node.material];
            const region = node.userData && node.userData.mask_region === true;
            const cover = node.userData && node.userData.mask_cover === true;
            const clear = !node.isMesh || (!region && !cover && materials.some((material) => material.transparent && material.opacity < 0.5));
            const replacement = clear || region ? this.hidden : this.ownerMaterial(this.indexOf(cover ? OWNER_COVER : (owners.get(node) || OWNER_SCENE)), materials[0]);
            swapped.push([node, node.material]);
            node.material = Array.isArray(node.material) ? node.material.map(() => replacement) : replacement;
        });
        this.renderer.setRenderTarget(slot.target);
        this.renderer.render(this.scene, this.camera);
        this.renderer.readRenderTargetPixels(slot.target, 0, 0, slot.width, slot.height, slot.buffer);
        for (const [node, material] of swapped) node.material = material;
        return slot.buffer.slice();
    }

    /**
     * @param {Uint8Array} base the subject drawn alone (with its patches when it has any)
     * @param {Uint8Array} seen the subject drawn in the real scene
     * @param {Uint8Array} drawn drawOwners()
     * @param {number} count the pixels of the subject in base
     * @param {number} factor the area of a pixel of the pass in pixels of the output frame
     * @return {Array<{ref:string, px:number, frac:number}>} what draws over each pixel of the subject the real scene hides, by reference, most first: px in pixels of the output frame, frac the share of the subject it hides
     */
    occluders(base, seen, drawn, count, factor) {
        const counts = new Map();
        for (let p = 0; p < base.length; p += 4) {
            if (base[p] <= MASK_THRESHOLD || seen[p] > MASK_THRESHOLD) continue;
            const ref = this.ownerRefs[(drawn[p] >> 3) | ((drawn[p + 1] >> 3) << 5) | ((drawn[p + 2] >> 3) << 10)] || OWNER_SCENE;
            counts.set(ref, (counts.get(ref) || 0) + 1);
        }
        return [...counts].sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : 1)).map(([ref, px]) => ({ ref, px: Math.round(px * factor), frac: count > 0 ? Math.round((px / count) * 1e4) / 1e4 : 0 }));
    }

    /**
     * What of a subject lies outside the frame, when its outline drawn alone touches the edge of the frame or the frame
     * shows nothing of it: the subject alone drawn again CROP_ZOOM times wider around the same camera axis, its pixels
     * inside the middle (the frame) against all of them.
     * @param {Set<THREE.Object3D>} meshes
     * @param {{scale:number, width:number, height:number, target:THREE.WebGLRenderTarget, buffer:Uint8Array}} slot
     * @param {Set<THREE.Object3D>} selfOccluders
     * @param {{count:number, bbox:{x0:number, y0:number, x1:number, y1:number}|null}} whole the subject drawn alone on the frame
     * @param {number} factor
     * @return {{cropped_px?:number, cropped_frac?:number|null, extent_px?:number, extent_clipped?:boolean}} nothing when the subject lies inside the frame; cropped_frac null when the wider drawing shows nothing of it either (behind the camera or farther out), extent_clipped when it still reaches the edge of the wider drawing (cropped_frac then a least value)
     */
    cropped(meshes, slot, selfOccluders, whole, factor) {
        const box = whole.bbox;
        const touches = box ? box.x0 <= 0 || box.y0 <= 0 || box.x1 >= slot.width - 1 || box.y1 >= slot.height - 1 : meshes.size > 0;
        if (!touches || !this.camera || typeof this.camera.zoom !== 'number') return {};
        const zoom = this.camera.zoom;
        let wide;
        try {
            this.camera.zoom = zoom / CROP_ZOOM;
            this.camera.updateProjectionMatrix();
            wide = this.draw(meshes, true, slot, selfOccluders);
        } finally {
            this.camera.zoom = zoom;
            this.camera.updateProjectionMatrix();
        }
        if (wide.count === 0) return { cropped_px: null, cropped_frac: null, extent_px: 0, extent_clipped: true };
        const middle = { x0: Math.round(slot.width / CROP_ZOOM), y0: Math.round(slot.height / CROP_ZOOM), x1: Math.round((slot.width * (CROP_ZOOM - 1)) / CROP_ZOOM) - 1, y1: Math.round((slot.height * (CROP_ZOOM - 1)) / CROP_ZOOM) - 1 };
        const inside = maskCoverageIn(slot.buffer, slot.width, middle);
        const area = CROP_ZOOM * CROP_ZOOM * factor;
        const edge = wide.bbox.x0 <= 0 || wide.bbox.y0 <= 0 || wide.bbox.x1 >= slot.width - 1 || wide.bbox.y1 >= slot.height - 1;
        return { cropped_px: Math.round((wide.count - inside) * area), cropped_frac: Math.round((1 - inside / wide.count) * 1e4) / 1e4, extent_px: Math.round(wide.count * area), extent_clipped: edge };
    }

    /**
     * The render target of a scale (made on first use).
     * @param {number} scale
     * @return {{scale:number, width:number, height:number, target:THREE.WebGLRenderTarget, buffer:Uint8Array}}
     */
    slot(scale) {
        if (!this.slots.has(scale)) {
            const width = Math.max(1, Math.round(this.frame.width * scale));
            const height = Math.max(1, Math.round(this.frame.height * scale));
            this.slots.set(scale, { scale, width, height, target: new THREE.WebGLRenderTarget(width, height), buffer: new Uint8Array(width * height * 4) });
        }
        return this.slots.get(scale);
    }

    /**
     * @param {string} colour 'white' | 'black'
     * @param {THREE.Material} source the material the flat one stands for (side and polygon offset)
     * @param {boolean} skinned for a SkinnedMesh: its own flat material, drawn with the bone transform of the posed skin
     * @return {THREE.MeshBasicMaterial}
     */
    flat(colour, source, skinned = false) {
        const side = source.side ?? THREE.FrontSide;
        const offset = source.polygonOffset === true;
        const factor = offset ? Number(source.polygonOffsetFactor) || 0 : 0;
        const units = offset ? Number(source.polygonOffsetUnits) || 0 : 0;
        const key = `${colour}|${side}|${offset ? `${factor}|${units}` : '-'}${skinned ? '|skinned' : ''}`;
        if (!this.materials.has(key)) {
            this.materials.set(key, new THREE.MeshBasicMaterial({ color: colour === 'white' ? 0xffffff : 0x000000, side, toneMapped: false, polygonOffset: offset, polygonOffsetFactor: factor, polygonOffsetUnits: units }));
        }
        return this.materials.get(key);
    }

    /**
     * @param {Set<THREE.Object3D>} subject the meshes of the subject
     * @param {boolean} alone draw the subject only; else every other mesh is drawn black and hides it
     * @param {{width:number, height:number, target:THREE.WebGLRenderTarget, buffer:Uint8Array}|null} slot the render target (default: the one of the pass scale)
     * @param {Set<THREE.Object3D>} selfOccluders opaque parts of the subject's own housing retained in the alone baseline
     * @return {{count:number, bbox:{x0:number, y0:number, x1:number, y1:number}|null}} the pixels of the subject in the render
     */
    draw(subject, alone, slot = null, selfOccluders = new Set()) {
        const into = slot || this.slots.get(this.scale);
        const swapped = [];
        this.scene.traverse((node) => {
            if (!node.material) return;
            const materials = Array.isArray(node.material) ? node.material : [node.material];
            const mine = subject.has(node);
            const region = node.userData && node.userData.mask_region === true;
            const cover = node.userData && node.userData.mask_cover === true;
            const clear = !node.isMesh || (!region && materials.some((material) => material.transparent && material.opacity < 0.5));
            let replacement;
            if (cover) replacement = this.flat('black', materials[0]);
            else if (clear || (alone && !mine && !selfOccluders.has(node)) || (region && !mine)) replacement = this.hidden;
            else replacement = this.flat(mine ? 'white' : 'black', materials[0], node.isSkinnedMesh === true);
            swapped.push([node, node.material]);
            node.material = Array.isArray(node.material) ? node.material.map(() => replacement) : replacement;
        });
        this.renderer.setRenderTarget(into.target);
        this.renderer.render(this.scene, this.camera);
        this.renderer.readRenderTargetPixels(into.target, 0, 0, into.width, into.height, into.buffer);
        for (const [node, material] of swapped) node.material = material;
        return maskCoverage(into.buffer, into.width, into.height);
    }

    /**
     * The meshes of the contact patches of a subject (camera-check.js contactCovers(), coverCorners()): a quad on each
     * list of four world corners, seen from both sides, pulled a little toward the camera so it stays in front of the
     * face it lies on. They are in the scene only while the subject is measured.
     * @param {Array<Array<number[]>>|undefined} covers
     * @return {THREE.Mesh[]}
     */
    patches(covers) {
        return (Array.isArray(covers) ? covers : []).filter((corners) => Array.isArray(corners) && corners.length === 4).map((corners) => {
            const geometry = new THREE.BufferGeometry();
            geometry.setAttribute('position', new THREE.Float32BufferAttribute(corners.flat(), 3));
            geometry.setIndex([0, 1, 2, 0, 2, 3]);
            const mesh = new THREE.Mesh(geometry, new THREE.MeshBasicMaterial({ side: THREE.DoubleSide, polygonOffset: true, polygonOffsetFactor: -1, polygonOffsetUnits: -4 }));
            mesh.userData.mask_cover = true;
            mesh.frustumCulled = false;
            return mesh;
        });
    }

    /**
     * Measures the subjects on the frame the scene and the camera hold now, each on the real scene. A subject with
     * `clear_of` objects (the vehicle a person is read clear of) also gets the box of their outline drawn alone
     * (`other_bbox_px`, null when they show nothing) and how many pixels of the subject's own outline, drawn alone, lie
     * inside that box (`overlap_px`): what hides the person is not what makes them stand beside it.
     * A subject can supply `self_occluders`, opaque objects that remain in the baseline drawing of the subject alone, so
     * what of the subject they hide is neither seen nor hidden: the own housing of a lens (its hidden rear surface is not
     * external obstruction), or the other parts of the vehicle around an exposed structure (the assembly). The seen pass
     * still includes every occluder. A lit point (`lit`) counts only the lens faces (`userData.lamp_lens`) that glow on
     * this frame (litLens): a lens that is dark then has no pixel, so a lamp that should be lit but is not never reads as
     * lit. With `seen_box` the row also gives the box of the pixels seen (`seen_bbox_px`, null when none): the size of
     * what shows, never of the whole subject.
     * A subject of fewer than MASK_MIN_COUNT pixels at the pass scale is measured at the size of the output frame, unless
     * it names its own scale.
     * A subject with `covers` (the contact patches that lie on it: a cloth on the face it wipes) is measured on its pixels
     * outside them: each patch is drawn black in both renders, occluded_frac = 1 - A / B on what the patches leave, the
     * pixels under them (`covered_px`) neither seen nor hidden; a subject every pixel of which lies under a patch is
     * hidden whole. total_px and bbox_px stay those of the subject drawn alone without patches.
     * With `owners` (stageOwners()) a row also says what hides it and what of it the frame cuts off: `occluders`, the
     * reference drawn over each hidden pixel (drawOwners(), occluders()), most first — a part of the subject's own
     * reference among them is the subject hiding itself; and, when its outline reaches the edge of the frame or the
     * frame shows nothing of it, `cropped_px` / `cropped_frac` / `extent_px` / `extent_clipped` (cropped()). Without
     * owners the rows are as before.
     * @param {Array<{ref:string, objects:THREE.Object3D[], scale?:number, clear_of?:THREE.Object3D[], self_occluders?:THREE.Object3D[], lit?:boolean, seen_box?:boolean, covers?:Array<Array<number[]>>}>} subjects scale: the scale this subject is measured at (default the pass scale, the output frame for a small one); covers: four world corners per patch
     * @param {Map<THREE.Object3D, string>|null} owners
     * @return {Array<{ref:string, visible_px:number, total_px:number, occluded_frac:number|null, bbox_px:{x0:number, y0:number, x1:number, y1:number}|null, seen_bbox_px?:{x0:number, y0:number, x1:number, y1:number}|null, covered_px?:number, overlap_px?:number, other_bbox_px?:{x0:number, y0:number, x1:number, y1:number}|null, occluders?:Array<{ref:string, px:number, frac:number}>, cropped_px?:number|null, cropped_frac?:number|null, extent_px?:number, extent_clipped?:boolean}>} pixels of the output frame (the pass counts scaled back), bbox with y from the top
     */
    measure(subjects, owners = null) {
        const renderer = this.renderer;
        const saved = {
            target: renderer.getRenderTarget(),
            background: this.scene.background,
            clear: renderer.getClearColor(new THREE.Color()),
            alpha: renderer.getClearAlpha(),
            shadows: renderer.shadowMap ? renderer.shadowMap.autoUpdate : null,
        };
        this.scene.background = null;
        renderer.setClearColor(0x000000, 1);
        if (renderer.shadowMap) renderer.shadowMap.autoUpdate = false;
        const out = [];
        try {
            for (const subject of subjects) {
                const meshes = new Set();
                for (const object of subject.objects || []) object.traverse((node) => { if (node.material) meshes.add(node); });
                if (subject.lit === true) for (const node of [...meshes]) if (node.userData.lamp_lens === true && !litLens(node)) meshes.delete(node);
                const selfOccluders = new Set();
                for (const object of subject.self_occluders || []) object.traverse((node) => { if (node.material && !meshes.has(node)) selfOccluders.add(node); });
                let slot = this.slot(Number(subject.scale) > 0 ? Number(subject.scale) : this.scale);
                const patches = this.patches(subject.covers);
                let seen;
                let whole;
                let open;
                let base = null;
                let shown = null;
                let drawn = null;
                try {
                    whole = this.draw(meshes, true, slot, selfOccluders);
                    if (slot.scale < 1 && !(Number(subject.scale) > 0) && whole.count < MASK_MIN_COUNT) {
                        slot = this.slot(1);
                        whole = this.draw(meshes, true, slot, selfOccluders);
                    }
                    if (owners) base = slot.buffer.slice();
                    for (const patch of patches) this.scene.add(patch);
                    seen = this.draw(meshes, false, slot);
                    if (owners) shown = slot.buffer.slice();
                    open = patches.length > 0 ? this.draw(meshes, true, slot, selfOccluders) : whole;
                    if (owners && patches.length > 0) base = slot.buffer.slice();
                    if (owners && open.count > seen.count) drawn = this.drawOwners(owners, slot);
                } finally {
                    for (const patch of patches) {
                        this.scene.remove(patch);
                        patch.geometry.dispose();
                        patch.material.dispose();
                    }
                }
                const visible = seen.count;
                const total = whole.count;
                const factor = 1 / (slot.scale * slot.scale);
                const frameBox = (box) => (box ? {
                    x0: box.x0 / slot.scale, x1: (box.x1 + 1) / slot.scale,
                    y0: (slot.height - 1 - box.y1) / slot.scale, y1: (slot.height - box.y0) / slot.scale,
                } : null);
                const row = {
                    ref: subject.ref,
                    visible_px: Math.round(visible * factor),
                    total_px: Math.round(total * factor),
                    occluded_frac: open.count > 0 ? Math.max(0, 1 - visible / open.count) : (total > 0 ? 1 : null),
                    bbox_px: frameBox(whole.bbox),
                    ...(subject.seen_box === true ? { seen_bbox_px: frameBox(seen.bbox) } : {}),
                    ...(patches.length > 0 ? { covered_px: Math.round(Math.max(0, total - open.count) * factor) } : {}),
                    ...(owners ? { occluders: drawn ? this.occluders(base, shown, drawn, open.count, factor) : [], ...this.cropped(meshes, slot, selfOccluders, whole, factor) } : {}),
                };
                if (Array.isArray(subject.clear_of)) {
                    const others = new Set();
                    for (const object of subject.clear_of) object.traverse((node) => { if (node.material && !meshes.has(node)) others.add(node); });
                    const other = this.draw(others, true, slot);
                    this.draw(meshes, true, slot);
                    row.other_bbox_px = frameBox(other.bbox);
                    row.overlap_px = other.bbox ? Math.round(maskCoverageIn(slot.buffer, slot.width, other.bbox) * factor) : 0;
                }
                out.push(row);
            }
        } finally {
            this.scene.background = saved.background;
            renderer.setClearColor(saved.clear, saved.alpha);
            if (renderer.shadowMap) renderer.shadowMap.autoUpdate = saved.shadows;
            renderer.setRenderTarget(saved.target);
        }
        return out;
    }

    /**
     * @return {void}
     */
    dispose() {
        for (const slot of this.slots.values()) slot.target.dispose();
        this.slots.clear();
        this.hidden.dispose();
        for (const material of this.materials.values()) material.dispose();
        this.materials.clear();
    }
}
