import * as THREE from '../../vendor/three/three.module.js';
import { createCameraControls } from './camera-rig.js';
import { prepareRaycast } from './raycast.js';
import { inputPolicy, applyPolicy } from './execution-contract.js';
import { cutawayOf } from './camera-check.js';
import { createStage, checkViewState } from './stage.js';
import { loadPinnedAssets, DIAGNOSTIC_LABEL } from './asset-loader.js';
import { createRenderer, createEnvironmentMap, createStudioEnvironmentMap, createStudioLights, FramePipeline } from './render-passes.js';
import { executionFrameReport, frameTimeMs, planErrors, stateAt } from './timeline-evaluator.js';
import { modelOfShot, sequenceFrameCount, sequenceOf, sequenceStateAt } from './timeline-sequence.js';
import { problem, problemText } from './contract.js';
import { inputProblems } from './model-builder.js';

/**
 * Preview player (window-free class, also exposed as window.Moto3DPreview):
 * Moto3DPreview.mount(element, {model, plan|null, mode:'model'|'shot', onState, onSelect, onProblems, loop, catalog, catalogSha256})
 * -> {play, pause, seek(ms), step(+-1), setView(name), setOverlay(name, on), setPartVisible(id, on), selectPart(id),
 *     setWireframe(on), meshStats(), home(), fit(), zoom(factor), setDrag('rotate'|'pan'), listParts(), getState(), getProblems(),
 *     valid, resize(), destroy}. `workbench: true` (mode "model") draws the model on a dark floor grid with the axes in a corner.
 * Views: "shot" (the plan camera, 9:16, never moved by the viewer), "orbit" (free viewer camera) and check views
 * "front" | "rear" | "left" | "right" | "side" | "top" | "three_quarter" (viewer camera presets).
 * Overlays: "camera_path", "trajectories", "contacts" (3D, drawn in viewer views), "safe_area" (frame box in the shot view).
 * Every frame comes from stateAt(t) of the frozen model + plan (the same function the export uses).
 * mount() first checks the model and the plan against the runtime contract (contract.js) and that every mesh of the model
 * can be built (inputProblems of model-builder.js; a part that cannot is `model.mesh_unbuildable`). With a problem nothing is
 * built or played: the element lists the problems, `valid` is false and every control does nothing. A valid plan plays; what its
 * executed state contradicts (final_state against the state at duration_ms, the path against the speed) is listed over
 * the preview and given as `problems` of every onState event — those refuse the export, not the preview.
 * A shot mounted with `execution` (and `props`, `tolerances`, CONTRACT §2) plays stateAt(t, model, plan, execution) on a
 * stage built for it (stage.js), and the problems of its exported frames (executionFrameReport) are listed with the others.
 * A timeline entry may carry its `execution` the same way.
 */

/** @var {string[]} */
export const OVERLAYS = ['camera_path', 'trajectories', 'contacts', 'safe_area'];

/**
 * The list of problems of a preview, as an element laid over it.
 * @param {Array<{code:string, path?:string, message:string, shot_id?:string}>} problems
 * @param {boolean} refused true when nothing is played because of them
 * @param {boolean} model true when the problems are of the model alone
 * @return {HTMLElement}
 */
function problemBox(problems, refused, model = false) {
    const box = document.createElement('details');
    box.className = `moto3d-problems${refused ? ' moto3d-problems-refused' : ''}`;
    box.open = refused;
    box.style.cssText = `position:absolute;left:8px;right:8px;${refused ? 'top:8px;' : ''}bottom:8px;max-height:${refused ? 'none' : '45%'};overflow:auto;padding:8px 10px;background:rgba(32,12,12,.94);color:#ffd9d4;font:12px/1.45 system-ui,sans-serif;border:1px solid #c0392b;border-radius:4px;text-align:left;z-index:2;`;
    const title = document.createElement('summary');
    title.style.cssText = 'cursor:pointer;font-weight:600;';
    const subject = model ? 'Mô hình 3D' : 'Kế hoạch 3D';
    const errors = problems.filter((item) => item.severity !== 'warning').length;
    title.textContent = !refused && errors === 0
        ? `${subject}: ${problems.length} cảnh báo — vẫn xuất được video tham chiếu`
        : refused
        ? `${subject} không hợp lệ — không phát và không xuất được (${problems.length} lỗi)`
        : `${subject} còn ${problems.length} lỗi — xem trước được, chưa xuất được video`;
    box.appendChild(title);
    const list = document.createElement('ul');
    list.style.cssText = 'margin:6px 0 0;padding-left:18px;';
    for (const item of problems) {
        const row = document.createElement('li');
        row.dataset.code = item.code;
        row.textContent = `${item.shot_id ? `${item.shot_id} · ` : ''}${problemText(item)}`;
        list.appendChild(row);
    }
    box.appendChild(list);
    return box;
}

/**
 * The handle of a preview that was refused: the problems on the element, controls that do nothing.
 * @param {HTMLElement} element
 * @param {object} options mount options
 * @param {Array<object>} problems
 * @param {string[]} controls names of the controls of the handle
 * @return {object}
 */
function refusedPreview(element, options, problems, controls) {
    const wrapper = document.createElement('div');
    wrapper.className = 'moto3d-preview moto3d-preview-refused';
    wrapper.style.cssText = 'position:relative;width:100%;height:100%;min-height:160px;overflow:hidden;background:#1f2328;';
    wrapper.appendChild(problemBox(problems, true, problems.every((item) => item.document === 'model')));
    element.appendChild(wrapper);
    const handle = { valid: false, problems, getProblems: () => problems, getState: () => null, listParts: () => [], sequence: null };
    for (const name of controls) if (!(name in handle)) handle[name] = () => null;
    handle.destroy = () => { if (wrapper.parentNode) wrapper.parentNode.removeChild(wrapper); };
    if (typeof options.onProblems === 'function') options.onProblems(problems, { valid: false });
    if (typeof options.onState === 'function') {
        options.onState({ t_ms: 0, total_ms: 0, duration_ms: 0, frame: 0, frame_count: 0, playing: false, view: null, state: null, valid: false, problems });
    }
    return handle;
}

/** @var {Object<string, string>} */
const EFFECTOR_COLORS = { hand_l: '#1e88e5', hand_r: '#e53935', foot_l: '#43a047', foot_r: '#fb8c00', head: '#8e24aa' };

/**
 * @param {Array<number[]>} points
 * @param {string} color
 * @return {THREE.Line}
 */
function polyline(points, color) {
    const geometry = new THREE.BufferGeometry().setFromPoints(points.map((p) => new THREE.Vector3(p[0], p[1], p[2])));
    const line = new THREE.Line(geometry, new THREE.LineBasicMaterial({ color, depthTest: false, transparent: true, opacity: 0.9 }));
    line.renderOrder = 10;
    return line;
}

/**
 * @param {number[]} p
 * @param {string} color
 * @param {number} radius
 * @return {THREE.Mesh}
 */
function marker(p, color, radius = 0.025) {
    const sphere = new THREE.Mesh(new THREE.SphereGeometry(radius, 12, 8), new THREE.MeshBasicMaterial({ color, depthTest: false }));
    sphere.position.set(p[0], p[1], p[2]);
    sphere.renderOrder = 11;
    return sphere;
}

/**
 * Preview controller.
 */
export class Moto3DPreview {
    /** @return {Promise<object>} preview with the export's pinned local assets; any explicitly requested diagnostic fallback remains labelled and cannot count as output */
    static async mountWithAssets(element, options) {
        if (!options.assets) return this.mount(element, options);
        const loaded = await loadPinnedAssets(options.assets, options.read ? { read: options.read } : {});
        if (!loaded.ok && options.diagnostic !== true) {
            throw new Error(loaded.problems.map((item) => item.message).join(' | '));
        }
        try {
            const player = this.mount(element, { ...options, loadedAssets: loaded.ok ? loaded : null, ownsAssets: loaded.ok,
                diagnosticState: loaded.ok ? null : { label: DIAGNOSTIC_LABEL, counts_as_output: false, problems: loaded.problems } });
            if (player.valid === false && loaded.ok) loaded.dispose();
            return player;
        } catch (error) {
            if (loaded.ok && typeof loaded.dispose === 'function') loaded.dispose();
            throw error;
        }
    }

    /** @return {Promise<object>} all timeline scenes load their own pinned files before the preview can play; no silent fallback */
    static async mountTimelineWithAssets(element, options) {
        const assets = [];
        try {
            for (const entry of options.entries || []) {
                if (!entry.assets) { assets.push(null); continue; }
                const loaded = await loadPinnedAssets(entry.assets, options.read ? { read: options.read } : {});
                if (!loaded.ok) throw new Error(loaded.problems.map((item) => item.message).join(' | '));
                assets.push(loaded);
            }
            const player = this.mountTimeline(element, { ...options, loadedAssetsByShot: assets });
            if (player.valid === false) assets.forEach((loaded) => { if (loaded) loaded.dispose(); });
            return player;
        } catch (error) {
            assets.forEach((loaded) => { if (loaded) loaded.dispose(); });
            throw error;
        }
    }

    /**
     * @param {HTMLElement} element
     * @param {{model:object, plan?:object|null, mode?:'model'|'shot', onState?:function(object):void, onSelect?:function(object|null):void, loop?:boolean}} options
     * @return {object}
     */
    static mount(element, options) {
        const shot = options.mode === 'shot' && options.plan ? options.plan : null;
        const invalid = inputProblems(options.model, shot, { catalog: options.catalog || null, catalogSha256: options.catalogSha256 || null });
        if (invalid.length > 0) {
            return refusedPreview(element, options, invalid, ['play', 'pause', 'seek', 'step', 'setView', 'setOverlay', 'setPartVisible', 'selectPart', 'setWireframe', 'meshStats', 'home', 'fit', 'zoom', 'setDrag', 'resize']);
        }
        const player = new Moto3DPreview(element, options);
        return {
            valid: true,
            getProblems: () => player.problems,
            play: () => player.play(),
            pause: () => player.pause(),
            seek: (ms) => player.seek(ms),
            step: (delta) => player.step(delta),
            setView: (name) => player.setView(name),
            setOverlay: (name, on) => player.setOverlay(name, on),
            setPartVisible: (id, on) => player.setPartVisible(id, on),
            selectPart: (id) => player.selectPart(id),
            setWireframe: (on) => player.setWireframe(on),
            meshStats: () => player.meshStats(),
            home: () => player.home(),
            fit: () => player.fit(true),
            zoom: (factor) => player.zoom(factor),
            setDrag: (name) => player.setDrag(name),
            listParts: () => player.listParts(),
            getState: () => player.state,
            resize: () => player.resize(),
            destroy: () => player.destroy(),
        };
    }

    /**
     * Whole-timeline preview: every shot played with its own plan, model and camera on the time of the film.
     * @param {HTMLElement} element
     * @param {{entries:Array<object>, models:object, onState?:function(object):void, loop?:boolean}} options entries as sequenceOf() takes them; models is one manifest or manifests by model id
     * @return {{play:function, pause:function, seek:function(number):object, step:function(number):object, seekShot:function(number):object, getState:function():object, sequence:object, resize:function, destroy:function}}
     */
    static mountTimeline(element, options) {
        const check = { catalog: options.catalog || null, catalogSha256: options.catalogSha256 || null };
        const models = options.models || options.model;
        const invalid = [];
        const contradicted = [];
        for (const [index, entry] of (Array.isArray(options.entries) ? options.entries : []).entries()) {
            const plan = entry && entry.plan;
            const shotId = String((entry && entry.shot_id) || (plan && plan.shot_id) || `#${index + 1}`);
            let model = null;
            try {
                model = modelOfShot(models, { shot_id: shotId, model_id: (entry && entry.model_id) || (plan && plan.model_id) || null });
            } catch (error) {
                invalid.push({ ...problem('schema.invalid', '/model_id', 'không có mô hình 3D mà kế hoạch của shot ghim'), shot_id: shotId, document: 'plan' });
                continue;
            }
            const libraries = entry?.catalog ? {catalog:entry.catalog, catalogSha256:entry.catalog_sha256} : check;
            const found = planErrors(model, plan, libraries).map((item) => ({ ...item, shot_id: shotId }));
            (found.some((item) => item.document) ? invalid : contradicted).push(...found);
        }
        if (invalid.length > 0) {
            return refusedPreview(element, options, invalid, ['play', 'pause', 'seek', 'step', 'seekShot', 'resize']);
        }
        const player = new Moto3DTimelinePreview(element, { ...options, problems: contradicted });
        return {
            valid: true,
            getProblems: () => contradicted,
            play: () => player.play(),
            pause: () => player.pause(),
            seek: (ms) => player.seek(ms),
            step: (delta) => player.step(delta),
            seekShot: (index) => player.seekShot(index),
            getState: () => player.at,
            sequence: player.sequence,
            resize: () => player.resize(),
            destroy: () => player.destroy(),
        };
    }

    /**
     * @param {HTMLElement} element
     * @param {object} options
     */
    constructor(element, options) {
        this.element = element;
        this.options = options;
        this.mode = options.mode === 'shot' && options.plan ? 'shot' : 'model';
        this.plan = this.mode === 'shot' ? options.plan : null;
        this.execution = this.plan && options.execution ? options.execution : null;
        this.policy = inputPolicy(options);
        if (this.policy.problem) throw new Error(this.policy.problem);
        this.problems = this.plan ? planErrors(options.model, this.plan, { catalog: options.catalog || null, catalogSha256: options.catalogSha256 || null }) : [];
        if (this.execution) this.problems = [...this.problems, ...executionFrameReport(options.model, this.plan, this.execution, { props: options.props || null, tolerances: options.tolerances || null }).problems];
        this.problems = applyPolicy(this.problems, this.policy);
        const extra = {
            ...(this.execution ? { execution: this.execution, props: options.props || null, tolerances: options.tolerances || null } : {}),
            ...(this.plan && options.studio ? { studio: options.studio } : {}),
        };
        this.stage = createStage({ model: options.model, plan: this.plan, mode: this.mode, catalog: options.catalog || null, loadedAssets: options.loadedAssets || null, ownsAssets: options.ownsAssets === true, diagnostic: options.diagnosticState || null, ...extra });
        if (this.policy.relaxed && this.plan) {
            this.stage.environment.cutaway(cutawayOf(options.model, this.plan, this.execution, { props: options.props || null, tolerances: options.tolerances || null, behaviors: options.behaviors || null, stateAt: (t) => this.stage.stateAt(t) }).hidden);
        }
        if (this.stage.diagnostic) this.problems.push(...this.stage.diagnostic.problems);
        this.wrapper = document.createElement('div');
        this.wrapper.className = 'moto3d-preview';
        this.wrapper.style.cssText = 'position:relative;width:100%;height:100%;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#1f2328;';
        this.canvas = document.createElement('canvas');
        this.canvas.style.display = 'block';
        this.canvas.style.touchAction = 'none';
        this.wrapper.appendChild(this.canvas);
        if (this.stage.diagnostic) {
            const label = document.createElement('div');
            label.className = 'm3d-diagnostic-label';
            label.textContent = 'CHẨN ĐOÁN — đang dùng hình thay thế, không tính là video đạt';
            this.wrapper.appendChild(label);
        }
        this.safeBox = document.createElement('div');
        this.safeBox.className = 'moto3d-safe-area';
        this.safeBox.style.cssText = 'position:absolute;border:1px dashed rgba(255,214,0,.9);pointer-events:none;display:none;box-sizing:border-box;';
        this.wrapper.appendChild(this.safeBox);
        if (this.problems.length > 0) this.wrapper.appendChild(problemBox(this.problems, false));
        if (typeof options.onProblems === 'function') options.onProblems(this.problems, { valid: true });
        element.appendChild(this.wrapper);
        this.renderer = createRenderer({ canvas: this.canvas, width: 2, height: 2, pixelRatio: Math.min(window.devicePixelRatio || 1, 2), preserveDrawingBuffer: false });
        this.stage.scene.environment = this.mode === 'model' ? createStudioEnvironmentMap(this.renderer) : createEnvironmentMap(this.renderer);
        if (this.mode === 'model') this.lightStudio();
        this.pipeline = new FramePipeline(this.renderer, this.stage.scene, this.stage.camera, 2, 2);
        this.viewer = new THREE.PerspectiveCamera(40, 1, 0.03, 200);
        this.controls = createCameraControls(this.viewer, this.canvas);
        this.controls.smoothTime = 0.18;
        this.controls.draggingSmoothTime = 0.08;
        this.controls.dollyToCursor = true;
        this.controlsRaf = 0;
        this.controls.addEventListener('control', () => this.animateControls());
        this.overlayGroup = new THREE.Group();
        this.overlayGroup.name = 'overlays';
        this.stage.scene.add(this.overlayGroup);
        this.overlays = { camera_path: null, trajectories: null, contacts: null, selection: null };
        this.overlayOn = new Set();
        this.cameraHelper = null;
        this.view = this.mode === 'shot' ? 'shot' : 'three_quarter';
        this.t = 0;
        this.playing = false;
        this.raf = 0;
        this.samples = null;
        this.selected = null;
        this.pointer = null;
        this.onPointerDown = (event) => { this.pointer = [event.clientX, event.clientY]; };
        this.onPointerUp = (event) => this.pick(event);
        this.canvas.addEventListener('pointerdown', this.onPointerDown);
        this.canvas.addEventListener('pointerup', this.onPointerUp);
        this.resizeObserver = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => this.resize()) : null;
        if (this.resizeObserver) this.resizeObserver.observe(element);
        this.axes = null;
        if (options.workbench === true && this.mode === 'model') this.layWorkbench();
        this.home();
        this.seek(0);
    }

    /**
     * The model alone is shown in a photo studio (render-passes.js) instead of the clay lights of the check frames.
     * @return {void}
     */
    lightStudio() {
        const clay = this.stage.scene.getObjectByName('clay-lights');
        if (clay) clay.removeFromParent();
        this.stage.scene.add(createStudioLights());
        this.renderer.toneMappingExposure = 1.05;
    }

    /**
     * @return {number}
     */
    frameCount() {
        return this.stage.frameCount();
    }

    /**
     * @return {void}
     */
    resize() {
        const width = Math.max(2, this.element.clientWidth || 360);
        const height = Math.max(2, this.element.clientHeight || Math.round(width * (this.view === 'shot' ? 16 / 9 : 0.75)));
        let canvasWidth = width;
        let canvasHeight = height;
        if (this.view === 'shot') {
            const aspect = this.stage.width / this.stage.height;
            if (width / height > aspect) canvasWidth = Math.round(height * aspect); else canvasHeight = Math.round(width / aspect);
        }
        this.canvas.style.width = `${canvasWidth}px`;
        this.canvas.style.height = `${canvasHeight}px`;
        const ratio = this.renderer.getPixelRatio();
        this.pipeline.setSize(Math.round(canvasWidth * ratio), Math.round(canvasHeight * ratio));
        this.renderer.setSize(canvasWidth, canvasHeight, false);
        this.viewer.aspect = canvasWidth / canvasHeight;
        this.viewer.updateProjectionMatrix();
        this.updateSafeBox(canvasWidth, canvasHeight, width, height);
        this.render();
    }

    /**
     * @param {number} canvasWidth
     * @param {number} canvasHeight
     * @param {number} width
     * @param {number} height
     * @return {void}
     */
    updateSafeBox(canvasWidth, canvasHeight, width, height) {
        const safe = this.plan && this.plan.composition && this.plan.composition.safe_area;
        const show = this.view === 'shot' && this.overlayOn.has('safe_area') && safe;
        this.safeBox.style.display = show ? 'block' : 'none';
        if (!show) return;
        const left = (width - canvasWidth) / 2;
        const top = (height - canvasHeight) / 2;
        this.safeBox.style.left = `${left + safe.x * canvasWidth}px`;
        this.safeBox.style.top = `${top + safe.y * canvasHeight}px`;
        this.safeBox.style.width = `${safe.w * canvasWidth}px`;
        this.safeBox.style.height = `${safe.h * canvasHeight}px`;
    }

    /**
     * @param {string} name
     * @return {void}
     */
    setView(name) {
        const shot = name === 'shot' && this.mode === 'shot';
        this.view = shot ? 'shot' : (name === 'shot' ? 'three_quarter' : name);
        this.controls.enabled = !shot;
        if (shot && this.controlsRaf) { cancelAnimationFrame(this.controlsRaf); this.controlsRaf = 0; }
        if (!shot && name !== 'orbit') {
            const state = checkViewState(this.view, this.stage.restBox(), this.viewer.aspect || 1, 40);
            if (this.state && this.mode === 'shot') {
                const vehicle = new THREE.Matrix4().fromArray(this.state.vehicle.matrix);
                state.position = new THREE.Vector3().fromArray(state.position).applyMatrix4(vehicle).toArray();
                state.look_at = new THREE.Vector3().fromArray(state.look_at).applyMatrix4(vehicle).toArray();
            }
            this.viewer.setFocalLength(40);
            this.controls.setLookAt(...state.position, ...state.look_at, false);
            this.controls.update(0);
        }
        this.resize();
    }

    /**
     * The view the preview opens on: the plan camera of a shot, the three-quarter check view of a model; on a workbench the same
     * side from a lower height, filled with the model.
     * @return {void}
     */
    home() {
        this.setView(this.mode === 'shot' ? 'shot' : 'three_quarter');
        if (!this.axes) return;
        this.controls.rotateTo(0.86, 1.33, false);
        this.controls.update(0);
        this.fit(false);
    }

    /**
     * Moves the viewer camera, without turning it, to the distance at which the whole model fits the frame (its rest box, whose
     * corners are empty, may reach a little over the edge).
     * @param {boolean} moving whether the camera travels there instead of jumping
     * @return {void}
     */
    fit(moving) {
        if (this.view === 'shot') return;
        const { min, max } = this.stage.restBox();
        const centre = new THREE.Vector3((min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2);
        const turn = this.viewer.quaternion.clone().invert();
        const back = new THREE.Vector3(0, 0, 1).applyQuaternion(this.viewer.quaternion);
        const high = Math.tan(THREE.MathUtils.degToRad(this.viewer.fov) / 2);
        let distance = 0;
        for (const x of [min[0], max[0]]) for (const y of [min[1], max[1]]) for (const z of [min[2], max[2]]) {
            const corner = new THREE.Vector3(x, y, z).sub(centre).applyQuaternion(turn);
            distance = Math.max(distance, corner.z + Math.max(Math.abs(corner.x) / (high * this.viewer.aspect), Math.abs(corner.y) / high));
        }
        this.lookFrom(centre.clone().addScaledVector(back, distance * 0.92), centre, moving);
    }

    /**
     * @param {number} factor above 1 = closer
     * @return {void}
     */
    zoom(factor) {
        if (this.view === 'shot' || !(factor > 0)) return;
        const target = this.controls.getTarget(new THREE.Vector3());
        const offset = this.controls.getPosition(new THREE.Vector3()).sub(target);
        this.lookFrom(target.clone().addScaledVector(offset, 1 / factor), target, true);
    }

    /**
     * @param {THREE.Vector3} position
     * @param {THREE.Vector3} target
     * @param {boolean} moving
     * @return {void}
     */
    lookFrom(position, target, moving) {
        this.controls.setLookAt(position.x, position.y, position.z, target.x, target.y, target.z, moving);
        if (moving) {
            this.animateControls();
            return;
        }
        this.controls.update(0);
        this.render();
    }

    /**
     * @param {string} name what dragging with the main button or one finger does: 'pan' moves the model in the frame, else it turns
     * @return {void}
     */
    setDrag(name) {
        const { ACTION } = this.controls.constructor;
        this.controls.mouseButtons.left = name === 'pan' ? ACTION.TRUCK : ACTION.ROTATE;
        this.controls.touches.one = name === 'pan' ? ACTION.TOUCH_TRUCK : ACTION.TOUCH_ROTATE;
    }

    /**
     * Dresses the model view as a workbench: a dark room whose floor is a half-metre grid that fades out, and the world axes drawn
     * in the corner (X left of the motorcycle, Y up, Z forward). Only a page that mounts with `workbench` has it, so the check
     * views and the exports keep their own set.
     * @return {void}
     */
    layWorkbench() {
        const reach = 9;
        const cell = 0.5;
        const points = [];
        const colors = [];
        const fade = (x, z) => 0.5 * Math.max(0, 1 - Math.hypot(x, z) / reach) ** 1.5;
        const add = (x, z) => { points.push(x, 0, z); colors.push(1, 1, 1, fade(x, z)); };
        for (let line = -reach; line <= reach; line += cell) {
            for (let at = -reach; at < reach; at += cell) {
                add(line, at); add(line, at + cell);
                add(at, line); add(at + cell, line);
            }
        }
        const geometry = new THREE.BufferGeometry();
        geometry.setAttribute('position', new THREE.Float32BufferAttribute(points, 3));
        geometry.setAttribute('color', new THREE.Float32BufferAttribute(colors, 4));
        const grid = new THREE.LineSegments(geometry, new THREE.LineBasicMaterial({ vertexColors: true, transparent: true, depthWrite: false }));
        grid.name = 'workbench';
        grid.position.y = 0.001;
        this.stage.scene.add(grid);
        this.stage.scene.background = new THREE.Color('#4a4d51');
        const floor = this.stage.scene.getObjectByName('turntable');
        if (floor) {
            floor.material.dispose();
            floor.material = new THREE.ShadowMaterial({ opacity: 0.35 });
        }
        this.axes = document.createElement('div');
        this.axes.className = 'moto3d-axes';
        this.axes.style.cssText = 'position:absolute;left:10px;bottom:8px;width:92px;height:92px;pointer-events:none;';
        this.wrapper.appendChild(this.axes);
    }

    /**
     * Draws the axes in the corner as the viewer camera sees them, the farthest first.
     * @return {void}
     */
    drawAxes() {
        const turn = this.viewer.quaternion.clone().invert();
        const arms = [['X', '#ff3b30', [1, 0, 0]], ['Y', '#2bd94f', [0, 1, 0]], ['Z', '#2f8bff', [0, 0, 1]]]
            .map(([name, color, axis]) => ({ name, color, tip: new THREE.Vector3(...axis).applyQuaternion(turn) }))
            .sort((a, b) => a.tip.z - b.tip.z);
        this.axes.innerHTML = `<svg viewBox="-46 -46 92 92" width="92" height="92" aria-hidden="true">${arms.map(({ name, color, tip }) => {
            const at = (length) => `x${length ? 2 : 1}="${(tip.x * length).toFixed(1)}" y${length ? 2 : 1}="${(-tip.y * length).toFixed(1)}"`;
            return `<line ${at(0)} ${at(30)} stroke="${color}" stroke-width="2.5" stroke-linecap="round"/>`
                + `<circle cx="${(tip.x * 30).toFixed(1)}" cy="${(-tip.y * 30).toFixed(1)}" r="3.5" fill="${color}"/>`
                + `<text x="${(tip.x * 40).toFixed(1)}" y="${(-tip.y * 40 + 4).toFixed(1)}" text-anchor="middle" font-size="12" font-weight="700" fill="${color}">${name}</text>`;
        }).join('')}</svg>`;
    }

    /** Advance interactive damping only while the viewer camera has movement left. */
    animateControls() {
        if (this.controlsRaf || this.view === 'shot' || !this.renderer) return;
        let previous = performance.now();
        const tick = (now) => {
            this.controlsRaf = 0;
            if (!this.renderer || this.view === 'shot') return;
            const changed = this.controls.update(Math.min(0.1, Math.max(0, (now - previous) / 1000)));
            previous = now;
            if (changed) {
                this.render();
                this.controlsRaf = requestAnimationFrame(tick);
            }
        };
        this.controlsRaf = requestAnimationFrame(tick);
    }

    /** @param {number} ms @return {object} */
    seek(ms) {
        const duration = this.stage.duration_ms;
        this.t = this.mode === 'shot' ? Math.min(Math.max(0, Number(ms) || 0), duration) : 0;
        this.state = this.mode === 'shot' ? this.stage.stateAt(this.t) : stateAt(0, this.stage.manifest, null);
        this.stage.apply(this.state, this.stage.width / this.stage.height);
        if (this.overlays.contacts) this.rebuildContacts();
        this.render();
        this.emit();
        return this.state;
    }

    /**
     * @param {number} delta +1 / -1 frame
     * @return {object}
     */
    step(delta) {
        if (this.mode !== 'shot') return this.state;
        this.pause();
        const fps = this.stage.fps;
        const count = this.frameCount();
        const current = Math.round((this.t * fps) / 1000);
        const next = Math.min(Math.max(0, current + Math.sign(delta || 1)), Math.max(0, count - 1));
        return this.seek(frameTimeMs(next, fps));
    }

    /**
     * @return {void}
     */
    play() {
        if (this.mode !== 'shot' || this.playing) return;
        const lastFrame = frameTimeMs(Math.max(0, this.frameCount() - 1), this.stage.fps);
        if (this.t >= lastFrame) this.t = 0;
        this.playing = true;
        const startWall = performance.now();
        const startT = this.t;
        const tick = () => {
            if (!this.playing) return;
            let t = startT + (performance.now() - startWall);
            if (t > lastFrame) {
                if (this.options.loop) {
                    this.playing = false;
                    this.seek(0);
                    this.play();
                    return;
                }
                t = lastFrame;
                this.playing = false;
            }
            this.seek(t);
            if (this.playing) this.raf = requestAnimationFrame(tick);
        };
        this.raf = requestAnimationFrame(tick);
        this.emit();
    }

    /**
     * @return {void}
     */
    pause() {
        this.playing = false;
        if (this.raf) cancelAnimationFrame(this.raf);
        this.raf = 0;
        this.emit();
    }

    /**
     * @return {void}
     */
    emit() {
        if (typeof this.options.onState !== 'function' || !this.state) return;
        const fps = this.stage.fps;
        this.options.onState({
            t_ms: this.t,
            frame: this.mode === 'shot' ? Math.min(Math.floor((this.t * fps) / 1000 + 1e-9), Math.max(0, this.frameCount() - 1)) : 0,
            frame_count: this.frameCount(),
            duration_ms: this.stage.duration_ms,
            playing: this.playing,
            view: this.view,
            state: this.state,
            valid: true,
            problems: this.problems,
        });
    }

    /**
     * @return {void}
     */
    render() {
        if (!this.renderer || !this.state) return;
        this.applyWireframe();
        this.stage.environment.update(this.renderer, this.t);
        const shot = this.view === 'shot';
        this.overlayGroup.visible = !shot;
        if (this.cameraHelper) this.cameraHelper.update();
        if (shot) this.pipeline.render(this.state.camera);
        else this.pipeline.render(null, this.viewer);
        if (this.axes) this.drawAxes();
    }

    /**
     * States sampled at every export frame (for overlays).
     * @return {Array<object>}
     */
    sampleStates() {
        if (this.samples) return this.samples;
        this.samples = [];
        const count = this.frameCount();
        for (let n = 0; n < count; n++) this.samples.push(this.stage.stateAt(frameTimeMs(n, this.stage.fps)));
        return this.samples;
    }

    /**
     * @param {string} name
     * @param {boolean} on
     * @return {void}
     */
    setOverlay(name, on) {
        if (!OVERLAYS.includes(name)) return;
        if (on) this.overlayOn.add(name); else this.overlayOn.delete(name);
        if (name === 'safe_area') {
            this.resize();
            return;
        }
        if (this.overlays[name]) {
            this.overlayGroup.remove(this.overlays[name]);
            this.overlays[name] = null;
        }
        if (name === 'camera_path' && this.cameraHelper) {
            this.stage.scene.remove(this.cameraHelper);
            this.cameraHelper = null;
        }
        if (on && this.mode === 'shot') {
            if (name === 'camera_path') this.overlays.camera_path = this.buildCameraPath();
            if (name === 'trajectories') this.overlays.trajectories = this.buildTrajectories();
            if (name === 'contacts') this.rebuildContacts();
            if (this.overlays[name] && name !== 'contacts') this.overlayGroup.add(this.overlays[name]);
        }
        this.render();
    }

    /**
     * @return {THREE.Group}
     */
    buildCameraPath() {
        const group = new THREE.Group();
        const states = this.sampleStates();
        group.add(polyline(states.map((s) => s.camera.position), '#ffd600'));
        group.add(polyline(states.map((s) => s.camera.look_at), '#00bcd4'));
        this.cameraHelper = new THREE.CameraHelper(this.stage.camera);
        this.cameraHelper.renderOrder = 12;
        this.stage.scene.add(this.cameraHelper);
        return group;
    }

    /**
     * @return {THREE.Group}
     */
    buildTrajectories() {
        const group = new THREE.Group();
        const states = this.sampleStates();
        if (!states.length) return group;
        group.add(polyline(states.map((s) => [s.vehicle.position[0], 0.01, s.vehicle.position[2]]), '#ffffff'));
        for (const id of Object.keys(states[0].characters)) {
            group.add(polyline(states.map((s) => [s.characters[id].position[0], 0.012, s.characters[id].position[2]]), '#cfd8dc'));
            for (const effector of Object.keys(EFFECTOR_COLORS)) {
                group.add(polyline(states.map((s) => s.characters[id].effectors[effector]), EFFECTOR_COLORS[effector]));
            }
        }
        for (const id of Object.keys(states[0].parts)) {
            const path = states.map((s) => s.parts[id].world.slice(12, 15));
            const moved = path.some((p) => Math.hypot(p[0] - path[0][0], p[1] - path[0][1], p[2] - path[0][2]) > 0.05);
            if (moved && states.some((s) => s.parts[id].parent !== 'vehicle')) group.add(polyline(path, '#ff8a00'));
        }
        return group;
    }

    /**
     * Contact markers: every contact target at its contact time, active contacts at the current time.
     * @return {void}
     */
    rebuildContacts() {
        if (this.overlays.contacts) this.overlayGroup.remove(this.overlays.contacts);
        this.overlays.contacts = null;
        if (!this.overlayOn.has('contacts') || this.mode !== 'shot') return;
        const group = new THREE.Group();
        for (const action of this.plan.actions || []) {
            for (const contact of action.contacts || []) {
                const state = this.stage.stateAt(contact.t_ms);
                const name = String(contact.effector).split('.').pop();
                const hit = (state.contacts || []).find((c) => c.action === action.id && c.effector === name && c.anchor === contact.anchor);
                if (hit) group.add(marker(hit.target, EFFECTOR_COLORS[name] || '#ffffff', 0.03));
            }
        }
        for (const contact of this.state.contacts || []) {
            const pose = this.state.characters[contact.character];
            if (pose) group.add(polyline([pose.effectors[contact.effector], contact.target], EFFECTOR_COLORS[contact.effector] || '#ffffff'));
        }
        this.overlays.contacts = group;
        this.overlayGroup.add(group);
    }

    /**
     * @param {string} id
     * @param {boolean} on
     * @return {void}
     */
    setPartVisible(id, on) {
        this.stage.model.setPartVisible(id, on);
        this.render();
    }

    /**
     * Draws every mesh of the model as its wireframe, or as its surfaces again. Only the viewer of a page asks it; an export
     * never does, so its frames stay surfaces.
     * @param {boolean} on
     * @return {void}
     */
    setWireframe(on) {
        this.wireframe = on === true;
        this.render();
    }

    /**
     * Puts the wireframe asked by setWireframe() on the materials a mesh draws with now, and on those a highlight or a light
     * keeps aside to restore (userData.baseMaterial, userData.unlitMaterial), so a part selected or lit stays in the same mode.
     * Walks the model only while the wireframe is on or right after it was turned off.
     * @return {void}
     */
    applyWireframe() {
        const on = this.wireframe === true;
        if (!on && !this.wireDrawn) return;
        this.stage.model.root.traverse((node) => {
            if (!node.isMesh) return;
            for (const material of [node.material, node.userData.baseMaterial, node.userData.unlitMaterial].flat()) {
                if (material && 'wireframe' in material) material.wireframe = on;
            }
        });
        this.wireDrawn = on;
    }

    /**
     * @return {{triangles:number, meshes:number}} the triangles and meshes of the model as it is drawn now (visible groups)
     */
    meshStats() {
        let triangles = 0;
        let meshes = 0;
        this.stage.model.root.traverseVisible((node) => {
            if (!node.isMesh || !node.geometry) return;
            const geometry = node.geometry;
            const vertices = geometry.index ? geometry.index.count : (geometry.attributes.position ? geometry.attributes.position.count : 0);
            triangles += Math.floor(vertices / 3) * (node.isInstancedMesh ? node.count : 1);
            meshes += 1;
        });
        return { triangles, meshes };
    }

    /**
     * @return {Array<{part_id:string, name:string, kind:string}>}
     */
    listParts() {
        return [...this.stage.model.parts.keys()].map((id) => {
            const info = this.stage.model.partInfo(id);
            return { part_id: id, name: info.name, kind: info.kind, hidden: info.hidden };
        });
    }

    /**
     * Highlights a part, shows its anchors and joint axes (and its extent box, except on the workbench), returns its inspection data.
     * @param {string|null} id
     * @return {object|null}
     */
    selectPart(id) {
        this.stage.model.highlight(id);
        if (this.overlays.selection) {
            this.overlayGroup.remove(this.overlays.selection);
            this.overlays.selection = null;
        }
        this.selected = id && this.stage.model.parts.has(id) ? id : null;
        if (!this.selected) {
            this.render();
            return null;
        }
        const info = this.stage.model.partInfo(this.selected);
        const group = new THREE.Group();
        const partWorld = this.state && this.state.parts[this.selected]
            ? new THREE.Matrix4().fromArray(this.state.parts[this.selected].world)
            : new THREE.Matrix4();
        const rest = this.stage.compiled.parts.get(this.selected);
        const toWorld = rest ? partWorld.clone().multiply(rest.restInv) : partWorld;
        for (const anchor of info.anchors) {
            group.add(marker(new THREE.Vector3().fromArray(anchor.position).applyMatrix4(toWorld).toArray(), '#00e676', 0.018));
        }
        for (const joint of info.joints) {
            const pivot = new THREE.Vector3().fromArray(joint.pivot).applyMatrix4(toWorld);
            const axis = new THREE.Vector3().fromArray(joint.axis).transformDirection(toWorld);
            group.add(new THREE.ArrowHelper(axis, pivot, 0.25, joint.kind === 'prismatic' ? 0x2979ff : 0xff1744, 0.05, 0.03));
        }
        if (info.extent_m && !this.axes) {
            const box = new THREE.Box3(new THREE.Vector3().fromArray(info.extent_m.min), new THREE.Vector3().fromArray(info.extent_m.max));
            const helper = new THREE.Box3Helper(box, 0xffd600);
            helper.matrixAutoUpdate = false;
            helper.matrix.copy(this.mode === 'shot' ? new THREE.Matrix4().fromArray(this.state.vehicle.matrix) : new THREE.Matrix4());
            group.add(helper);
        }
        this.overlays.selection = group;
        this.overlayGroup.add(group);
        this.render();
        return info;
    }

    /**
     * Click-to-inspect in viewer views.
     * @param {PointerEvent} event
     * @return {void}
     */
    pick(event) {
        if (this.view === 'shot' || !this.pointer) return;
        if (Math.hypot(event.clientX - this.pointer[0], event.clientY - this.pointer[1]) > 4) return;
        const rect = this.canvas.getBoundingClientRect();
        const ndc = new THREE.Vector2(((event.clientX - rect.left) / rect.width) * 2 - 1, -((event.clientY - rect.top) / rect.height) * 2 + 1);
        const raycaster = new THREE.Raycaster();
        prepareRaycast(this.stage.model.root);
        raycaster.setFromCamera(ndc, this.viewer);
        const hits = raycaster.intersectObject(this.stage.model.root, true).filter((hit) => hit.object.visible && hit.object.userData.part_id);
        const info = this.selectPart(hits.length ? hits[0].object.userData.part_id : null);
        if (typeof this.options.onSelect === 'function') this.options.onSelect(info);
    }

    /**
     * @return {void}
     */
    destroy() {
        this.pause();
        if (this.controlsRaf) cancelAnimationFrame(this.controlsRaf);
        if (this.resizeObserver) this.resizeObserver.disconnect();
        this.canvas.removeEventListener('pointerdown', this.onPointerDown);
        this.canvas.removeEventListener('pointerup', this.onPointerUp);
        this.controls.dispose();
        this.pipeline.dispose();
        this.stage.dispose();
        this.renderer.dispose();
        if (this.wrapper.parentNode) this.wrapper.parentNode.removeChild(this.wrapper);
        this.renderer = null;
    }
}

/**
 * Whole-timeline preview controller (Moto3DPreview.mountTimeline). One canvas and one renderer; the scene of a shot is built
 * when the playhead reaches it and the next one is built ahead, so at most three scenes are alive. Every frame is
 * sequenceStateAt(t): stateAt of the located shot with its own plan and model, drawn through the shot camera in 9:16.
 * A dip is a colour laid over the canvas with the alpha the sequence gives; a cut is the switch of scene at the boundary.
 * Playing reads the wall clock and seeks: nothing accumulates, so scrubbing backwards shows the frames played forwards.
 */
export class Moto3DTimelinePreview {
    /**
     * @param {HTMLElement} element
     * @param {{entries:Array<object>, models:object, onState?:function(object):void, loop?:boolean}} options
     */
    constructor(element, options) {
        this.element = element;
        this.options = options;
        this.sequence = sequenceOf(options.entries);
        this.models = options.models || options.model;
        this.wrapper = document.createElement('div');
        this.wrapper.className = 'moto3d-preview moto3d-timeline';
        this.wrapper.style.cssText = 'position:relative;width:100%;height:100%;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#1f2328;';
        this.canvas = document.createElement('canvas');
        this.canvas.style.display = 'block';
        this.wrapper.appendChild(this.canvas);
        this.cover = document.createElement('div');
        this.cover.className = 'moto3d-transition-cover';
        this.cover.style.cssText = 'position:absolute;pointer-events:none;opacity:0;background:#000;';
        this.wrapper.appendChild(this.cover);
        this.problems = Array.isArray(options.problems) ? options.problems : [];
        if (this.problems.length > 0) this.wrapper.appendChild(problemBox(this.problems, false));
        if (typeof options.onProblems === 'function') options.onProblems(this.problems, { valid: true });
        element.appendChild(this.wrapper);
        this.renderer = createRenderer({ canvas: this.canvas, width: 2, height: 2, pixelRatio: Math.min(window.devicePixelRatio || 1, 2), preserveDrawingBuffer: false });
        this.environmentMap = createEnvironmentMap(this.renderer);
        this.slots = new Map();
        this.pixels = [2, 2];
        this.t = 0;
        this.at = null;
        this.playing = false;
        this.raf = 0;
        this.warm = 0;
        this.resizeObserver = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => this.resize()) : null;
        if (this.resizeObserver) this.resizeObserver.observe(element);
        this.resize();
        this.seek(0);
    }

    /**
     * @return {number}
     */
    frameCount() {
        return sequenceFrameCount(this.sequence);
    }

    /**
     * The scene of one shot, built once from its own plan and the model that plan pins.
     * @param {number} index
     * @return {{stage:object, pipeline:FramePipeline}}
     */
    slot(index) {
        let slot = this.slots.get(index);
        if (slot) return slot;
        const shot = this.sequence.shots[index];
        const extra = shot.execution ? { execution: shot.execution, props: this.options.props || null, tolerances: this.options.tolerances || null } : {};
        const loaded = this.options.loadedAssetsByShot && this.options.loadedAssetsByShot[index];
        const stage = createStage({ model: modelOfShot(this.models, shot), plan: shot.plan, mode: 'shot', catalog: shot.catalog || this.options.catalog || null, loadedAssets: loaded || null, ownsAssets: false, ...extra });
        if (inputPolicy(shot, this.options).relaxed) stage.environment.cutaway(cutawayOf(stage.manifest, shot.plan, shot.execution, { props: this.options.props || null, tolerances: this.options.tolerances || null, stateAt: (t) => stage.stateAt(t) }).hidden);
        stage.scene.environment = this.environmentMap;
        slot = { stage, pipeline: new FramePipeline(this.renderer, stage.scene, stage.camera, this.pixels[0], this.pixels[1]) };
        this.slots.set(index, slot);
        return slot;
    }

    /**
     * Frees every scene further than one shot from the current one.
     * @param {number} index
     * @return {void}
     */
    evict(index) {
        for (const [other, slot] of this.slots) {
            if (Math.abs(other - index) <= 1) continue;
            slot.pipeline.dispose();
            slot.stage.dispose();
            this.slots.delete(other);
        }
    }

    /**
     * Builds the scene of the next shot ahead of the boundary and compiles its shaders.
     * @param {number} index
     * @return {void}
     */
    prepare(index) {
        if (index >= this.sequence.shots.length || this.slots.has(index) || this.warm) return;
        this.warm = window.setTimeout(() => {
            this.warm = 0;
            if (!this.renderer || this.slots.has(index)) return;
            const slot = this.slot(index);
            if (typeof this.renderer.compile === 'function') this.renderer.compile(slot.stage.scene, slot.stage.camera);
        }, 0);
    }

    /**
     * @return {void}
     */
    resize() {
        const first = this.sequence.shots[0].plan.output;
        const aspect = (first.width || 1080) / (first.height || 1920);
        const width = Math.max(2, this.element.clientWidth || 360);
        const height = Math.max(2, this.element.clientHeight || Math.round(width / aspect));
        let canvasWidth = width;
        let canvasHeight = height;
        if (width / height > aspect) canvasWidth = Math.round(height * aspect); else canvasHeight = Math.round(width / aspect);
        this.canvas.style.width = `${canvasWidth}px`;
        this.canvas.style.height = `${canvasHeight}px`;
        this.cover.style.left = `${(width - canvasWidth) / 2}px`;
        this.cover.style.top = `${(height - canvasHeight) / 2}px`;
        this.cover.style.width = `${canvasWidth}px`;
        this.cover.style.height = `${canvasHeight}px`;
        const ratio = this.renderer.getPixelRatio();
        this.pixels = [Math.round(canvasWidth * ratio), Math.round(canvasHeight * ratio)];
        for (const slot of this.slots.values()) slot.pipeline.setSize(this.pixels[0], this.pixels[1]);
        this.renderer.setSize(canvasWidth, canvasHeight, false);
        this.render();
    }

    /**
     * @param {number} ms time of the film
     * @return {object} sequenceStateAt(ms)
     */
    seek(ms) {
        this.at = sequenceStateAt(ms, this.models, this.sequence);
        this.t = this.at.t_ms;
        const slot = this.slot(this.at.index);
        slot.stage.apply(this.at.state, slot.stage.width / slot.stage.height);
        this.evict(this.at.index);
        this.render();
        this.emit();
        this.prepare(this.at.index + 1);
        return this.at;
    }

    /**
     * @param {number} index
     * @return {object} the state at the first instant of that shot
     */
    seekShot(index) {
        const shots = this.sequence.shots;
        this.pause();
        return this.seek(shots[Math.min(Math.max(0, Math.round(Number(index) || 0)), shots.length - 1)].offset_ms);
    }

    /**
     * @param {number} delta +1 / -1 frame of the film
     * @return {object}
     */
    step(delta) {
        this.pause();
        const fps = this.sequence.fps;
        const current = Math.round((this.t * fps) / 1000);
        const next = Math.min(Math.max(0, current + Math.sign(delta || 1)), Math.max(0, this.frameCount() - 1));
        return this.seek(frameTimeMs(next, fps));
    }

    /**
     * @return {void}
     */
    play() {
        if (this.playing) return;
        const lastFrame = frameTimeMs(Math.max(0, this.frameCount() - 1), this.sequence.fps);
        if (this.t >= lastFrame) this.t = 0;
        this.playing = true;
        const startWall = performance.now();
        const startT = this.t;
        const tick = () => {
            if (!this.playing) return;
            let t = startT + (performance.now() - startWall);
            if (t > lastFrame) {
                this.playing = false;
                if (this.options.loop) {
                    this.seek(0);
                    this.play();
                    return;
                }
                t = lastFrame;
            }
            this.seek(t);
            if (this.playing) this.raf = requestAnimationFrame(tick);
        };
        this.raf = requestAnimationFrame(tick);
        this.emit();
    }

    /**
     * @return {void}
     */
    pause() {
        this.playing = false;
        if (this.raf) cancelAnimationFrame(this.raf);
        this.raf = 0;
        this.emit();
    }

    /**
     * @return {void}
     */
    emit() {
        if (typeof this.options.onState !== 'function' || !this.at) return;
        const fps = this.sequence.fps;
        this.options.onState({
            t_ms: this.t,
            total_ms: this.sequence.total_ms,
            duration_ms: this.sequence.total_ms,
            frame: Math.min(Math.floor((this.t * fps) / 1000 + 1e-9), Math.max(0, this.frameCount() - 1)),
            frame_count: this.frameCount(),
            playing: this.playing,
            index: this.at.index,
            shot_id: this.at.shot_id,
            local_ms: this.at.local_ms,
            blend: this.at.blend,
            state: this.at.state,
            valid: true,
            problems: this.problems,
        });
    }

    /**
     * @return {void}
     */
    render() {
        if (!this.renderer || !this.at) return;
        const slot = this.slot(this.at.index);
        slot.stage.environment.update(this.renderer, this.at.local_ms);
        slot.pipeline.render(this.at.state.camera);
        const blend = this.at.blend;
        this.cover.style.background = blend ? blend.colour : '#000';
        this.cover.style.opacity = blend ? String(blend.alpha) : '0';
    }

    /**
     * @return {void}
     */
    destroy() {
        this.pause();
        if (this.warm) window.clearTimeout(this.warm);
        this.warm = 0;
        if (this.resizeObserver) this.resizeObserver.disconnect();
        for (const slot of this.slots.values()) {
            slot.pipeline.dispose();
            slot.stage.dispose();
        }
        this.slots.clear();
        for (const loaded of this.options.loadedAssetsByShot || []) if (loaded) loaded.dispose();
        this.environmentMap.dispose();
        this.renderer.dispose();
        if (this.wrapper.parentNode) this.wrapper.parentNode.removeChild(this.wrapper);
        this.renderer = null;
    }
}

if (typeof window !== 'undefined') window.Moto3DPreview = Moto3DPreview;
