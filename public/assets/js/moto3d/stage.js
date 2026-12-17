import * as THREE from '../../vendor/three/three.module.js';
import { buildModel } from './model-builder.js';
import { buildEnvironment } from './environment-builder.js';
import { buildMannequin, applyCharacterPose } from './character-rig.js';
import { applyCameraState, disposeCameraControls } from './camera-rig.js';
import { applyState, compileShot, frameCount, stateAt, vehicleRestBox } from './timeline-evaluator.js';
import { createClayLights } from './render-passes.js';
import { buildProps } from './props-builder.js';
import { buildExecutionVisuals } from './execution-runtime.js';
import { applyAssetBindings, loadPinnedAssets, DIAGNOSTIC_LABEL } from './asset-loader.js';
import { applySkinState, attachSkin, characterAsset, createCharacterSkin, disposeSkin, pinnedPeoplePlan, skinReport, skinTemplate } from './character-skin.js';
import { buildWorkSeats } from './work-posture.js';
import { buildLampSpill } from './lamp-spill.js';
import { buildOutdoorBackdrop, isNightRoom, NIGHT_COLOR } from './outdoor.js';
import { characterAnimations } from './character-animation.js';
import { raycastScene } from './raycast.js';
import { applyStudioLook } from './studio-look.js';
import { studioEffects } from './studio-effects-policy.js';
import { terrainProblems } from './studio-terrain-check.js';

/**
 * One scene assembly shared by the preview player and the capture page, so both draw the same objects from the same
 * `stateAt` output. mode "model": the vehicle model at rest; mode "shot": model + set + characters + tools of a plan.
 * A shot with an execution (CONTRACT §2: `execution`, `props` = the prop catalogue, `tolerances`) is built with what it
 * needs beyond the plan: mannequins with fingered hands, the props of its resources (props-builder.js), the set with
 * the joints of its components, deformable meshes and surface marks (execution-runtime.js buildExecutionVisuals), and
 * stage.stateAt(t) is stateAt(t, model, plan, execution, {props}). Without an execution the stage is the one of before.
 */

/**
 * Generic held tool (a tool id that is not an environment object).
 * @param {string} id
 * @return {THREE.Group}
 */
function genericTool(id) {
    const group = new THREE.Group();
    group.name = `tool:${id}`;
    const handle = new THREE.Mesh(new THREE.BoxGeometry(0.03, 0.03, 0.16), new THREE.MeshStandardMaterial({ color: '#d04a2a', roughness: 0.5 }));
    handle.position.set(0, 0, 0.06);
    const head = new THREE.Mesh(new THREE.BoxGeometry(0.06, 0.05, 0.06), new THREE.MeshStandardMaterial({ color: '#7d858d', roughness: 0.4, metalness: 0.6 }));
    head.position.set(0, 0, 0.16);
    group.add(handle, head);
    return group;
}

/**
 * The stage of an input that may pin assets (`assets`: moto-3d-asset-pins-v1): the pinned files are loaded and checked
 * first (asset-loader.js loadPinnedAssets), then the stage is built with them. A pinned file missing, off its sha256 or not
 * playable refuses the stage (`problems` of the error, codes asset.*); only a preview that asks for it (diagnostic) is
 * built without them, marked `diagnostic: {label: 'chẩn đoán', counts_as_output: false, problems}`. Without `assets` it is
 * createStage(options).
 * @param {object} options createStage() options and `assets`
 * @param {{diagnostic?:boolean, read?:function(string):Promise<Uint8Array|ArrayBuffer|null>}} settings read: how a pinned path is read (default fetch)
 * @return {Promise<object>} the stage
 * @throws {Error} with `problems` when a pinned asset cannot be used and the stage is not a diagnostic preview, or when createStage() throws
 */
export async function createStageWithAssets(options, settings = {}) {
    if (!options.assets) return createStage(options);
    const loaded = await loadPinnedAssets(options.assets, settings.read ? { read: settings.read } : {});
    if (loaded.ok) return createStage({ ...options, loadedAssets: loaded, ownsAssets: true });
    if (settings.diagnostic === true) return createStage({ ...options, loadedAssets: null, diagnostic: { label: DIAGNOSTIC_LABEL, counts_as_output: false, problems: loaded.problems } });
    const error = new Error(`tài nguyên 3D đã ghim không dùng được: ${loaded.problems.map((item) => item.message).join(' | ')}`);
    error.problems = loaded.problems;
    throw error;
}

/**
 * @param {{model:object, plan:object|null, mode:'model'|'shot', width?:number, height?:number, catalog?:object|null, execution?:object|null, props?:object|null, tolerances?:object|null, loadedAssets?:object|null, ownsAssets?:boolean, diagnostic?:object|null}} options catalog = the environment catalogue the page was given (param defaults of the set); execution / props / tolerances as CONTRACT §2; loadedAssets = loadPinnedAssets() of the pinned assets (ownsAssets: the stage frees them with itself)
 * @return {object}
 * @throws {Error} when a part of the model cannot be built; `problems` of the error lists each one (`model.mesh_unbuildable`). A scene is never assembled around a model with a part left out. Also when a pinned asset cannot be drawn for what it is bound to (`asset.binding_unsupported`)
 */
export function createStage(options) {
    const manifest = options.model;
    const given = options.mode === 'shot' ? options.plan : null;
    const loadedAssets = given && options.loadedAssets && options.loadedAssets.ok ? options.loadedAssets : null;
    const plan = pinnedPeoplePlan(given, loadedAssets ? loadedAssets.pins : null);
    const animations = characterAnimations(loadedAssets);
    const execution = plan && options.execution ? options.execution : null;
    const propCatalog = execution ? options.props || null : null;
    const terrain = terrainProblems(manifest, plan, options.studio?.backdrop, { execution, props: propCatalog, characterAnimations: animations });
    if (terrain.length) {
        for (const animation of animations.values()) animation.dispose();
        if (options.ownsAssets && loadedAssets) loadedAssets.dispose();
        throw Object.assign(new Error(terrain.map((problem) => problem.message).join(' | ')), { problems: terrain });
    }
    const model = buildModel(manifest);
    if (model.errors.length > 0) {
        const error = new Error(`mô hình 3D có part không dựng được hình: ${model.errors.map((item) => item.message).join(' | ')}`);
        error.problems = [...model.errors];
        model.dispose();
        throw error;
    }
    const scene = new THREE.Scene();
    if (options.studio?.postprocess) scene.userData.studio_effects = studioEffects(options.studio.postprocess);
    scene.background = new THREE.Color(plan ? (isNightRoom(plan.environment) ? NIGHT_COLOR : '#b9b6ae') : '#d9d7d2');
    scene.add(model.root);
    const environment = buildEnvironment(plan ? plan.environment : null, { model: manifest, catalog: options.catalog || null, ...(propCatalog ? { props: propCatalog } : {}) });
    scene.add(environment.root);
    const backdrop = buildOutdoorBackdrop(plan ? plan.environment : null);
    scene.add(backdrop.root);
    if (environment.lights.length === 0) scene.add(createClayLights());
    if (!plan) {
        const ground = new THREE.Mesh(new THREE.CircleGeometry(3, 64), new THREE.MeshStandardMaterial({ color: '#cfccc5', roughness: 0.95 }));
        ground.rotation.x = -Math.PI / 2;
        ground.receiveShadow = true;
        ground.name = 'turntable';
        scene.add(ground);
    }
    const characters = new Map();
    const workSeats = buildWorkSeats(execution);
    scene.add(workSeats.root);
    const lampSpill = buildLampSpill(manifest);
    scene.add(lampSpill.root);
    const skins = new Map();
    const templates = new Map();
    for (const character of (plan && plan.initial_state && plan.initial_state.characters) || []) {
        const mannequin = buildMannequin({ id: character.id, height_m: character.height_m, ...(execution ? { hands: true } : {}) });
        characters.set(character.id, mannequin);
        scene.add(mannequin.root);
        const asset = characterAsset(loadedAssets, character.id);
        if (!asset) continue;
        try {
            if (!templates.has(asset.record.id)) templates.set(asset.record.id, skinTemplate(asset.gltf.scene, asset.record));
        } catch (failure) {
            const error = new Error(`không dựng được nhân vật ${character.id} từ tài nguyên ${asset.record.id}: ${failure.message}`);
            error.problems = failure.problems || [];
            model.dispose();
            environment.dispose();
            if (options.ownsAssets) loadedAssets.dispose();
            throw error;
        }
        skins.set(character.id, attachSkin(mannequin, createCharacterSkin(templates.get(asset.record.id), { id: character.id, height_m: character.height_m })));
    }
    const posePerson = (mannequin, pose, state) => {
        applyCharacterPose(mannequin, pose);
        if (mannequin.skin) applySkinState(mannequin.skin, pose, state, mannequin.gloves || {});
    };
    const tools = new Map();
    const objectIds = new Set(environment.objects.keys());
    let props = new Map();
    if (execution && propCatalog) {
        try {
            props = buildProps((execution.resources || []).filter((resource) => !objectIds.has(String(resource.id).slice(5))), propCatalog);
        } catch (failure) {
            const error = new Error(`không dựng được đạo cụ của execution: ${failure.message}`);
            error.problems = [{ code: 'execution.resource_unfounded', severity: 'error', shot_id: plan.shot_id ?? null, step_id: null, actor: null, event_ids: [], binding_id: null, t_ms: null, frame: null, path: '/resources', expected: null, actual: null, message: error.message }];
            model.dispose();
            environment.dispose();
            throw error;
        }
    }
    for (const [id, prop] of props) {
        prop.root.matrixAutoUpdate = false;
        prop.root.visible = false;
        tools.set(id.slice(5), prop.root);
        scene.add(prop.root);
    }
    const resourceIds = execution ? (execution.resources || []).map((resource) => String(resource.id)) : [];
    const toolRefs = [...((plan && plan.attachments) || []).map((attachment) => attachment.child), ...resourceIds];
    for (const child of toolRefs) {
        const match = /^tool:(.+)$/.exec(child || '');
        if (!match || objectIds.has(match[1]) || tools.has(match[1])) continue;
        const tool = genericTool(match[1]);
        tool.visible = false;
        tools.set(match[1], tool);
        scene.add(tool);
    }
    const assetLayer = loadedAssets ? applyAssetBindings({ environment, tools, props, layout: new Map(((plan.environment && plan.environment.instance && plan.environment.instance.components) || []).map((spec) => [spec.id, spec])) }, loadedAssets) : null;
    if (assetLayer && assetLayer.problems.length > 0) {
        const error = new Error(`không vẽ được tài nguyên 3D đã ghim: ${assetLayer.problems.map((item) => item.message).join(' | ')}`);
        error.problems = assetLayer.problems;
        assetLayer.dispose();
        for (const prop of props.values()) prop.dispose();
        model.dispose();
        environment.dispose();
        if (options.ownsAssets) loadedAssets.dispose();
        throw error;
    }
    // A studio scene (studio-scenes.js) draws its backdrop, sky, fog and look over the stage of its plan; nothing else changes.
    const studioLook = plan && options.studio ? applyStudioLook({ scene, model, environment, characters }, options.studio) : null;
    const width = options.width || (plan && plan.output ? plan.output.width : 1080);
    const height = options.height || (plan && plan.output ? plan.output.height : 1920);
    const camera = new THREE.PerspectiveCamera(50, width / height, 0.03, 200);
    const compiled = compileShot(manifest, plan, execution, propCatalog);
    const fps = plan && plan.output ? plan.output.fps : 24;
    const durationMs = plan && plan.output ? plan.output.duration_ms : 0;
    const visuals = execution ? buildExecutionVisuals(execution, {
        scene,
        model,
        props,
        tools,
        environment,
        propCatalog,
        plan,
        boxes: [...compiled.parts.values()].map((part) => part.boxVehicle),
        centres: ((manifest.vehicle && manifest.vehicle.wheels) || []).map((wheel) => wheel.axle).filter((axle) => Array.isArray(axle) && axle.length === 3),
    }) : null;
    const objects = { model, environment, characters, tools, camera, aspect: width / height, applyCharacterPose: skins.size > 0 ? posePerson : applyCharacterPose, applyCameraState, ...(visuals ? { execution: visuals } : {}) };
    return {
        scene,
        model,
        environment,
        characters,
        tools,
        camera,
        compiled,
        manifest,
        plan,
        execution,
        props: propCatalog,
        tolerances: execution ? options.tolerances || null : null,
        built_props: props,
        visuals,
        assets: loadedAssets ? loadedAssets.assets : null,
        asset_pins: loadedAssets ? loadedAssets.pins : null,
        asset_bindings: assetLayer ? assetLayer.applied : [],
        skins,
        animations,
        character_skins: skinReport(skins).map((row) => animations.has(row.character)
            ? { ...row, motion: 'gltf-animation-mixer+ik', clips: animations.get(row.character).clips } : row),
        backdrop: { outdoor: backdrop.sky !== null, sun: backdrop.sun, assumptions: backdrop.assumptions },
        diagnostic: options.diagnostic || null,
        fps,
        duration_ms: durationMs,
        width,
        height,
        /**
         * @return {number}
         */
        frameCount() {
            return plan ? frameCount(durationMs, fps) : 0;
        },
        /**
         * @param {number} t
         * @return {object}
         */
        stateAt(t) {
            return stateAt(t, manifest, plan, execution, { props: propCatalog, characterAnimations: animations });
        },
        /** Geometry query for preview and render diagnostics; pixel masks remain the visibility measurement. */
        raycast(origin, target) {
            return raycastScene(scene, origin, target);
        },
        /**
         * @param {object} state
         * @param {number} aspect
         * @return {void}
         */
        apply(state, aspect = width / height) {
            objects.aspect = aspect;
            applyState(objects, state);
            lampSpill.update(state);
        },
        /**
         * @return {{min:number[], max:number[]}}
         */
        restBox() {
            return vehicleRestBox(compiled);
        },
        /**
         * @return {void}
         */
        dispose() {
            disposeCameraControls(camera);
            if (studioLook) studioLook.dispose();
            for (const animation of animations.values()) animation.dispose();
            workSeats.dispose();
            lampSpill.dispose();
            backdrop.dispose();
            if (visuals) visuals.dispose();
            for (const skin of skins.values()) disposeSkin(skin);
            if (assetLayer) assetLayer.dispose();
            for (const prop of props.values()) prop.dispose();
            model.dispose();
            environment.dispose();
            if (loadedAssets && options.ownsAssets) loadedAssets.dispose();
        },
    };
}

/**
 * Standard check view camera state of a box: front (+Z side), rear, left / side_left / side (+X, rider's left),
 * right / side_right, top, three_quarter (front-left, above).
 * @param {string} name
 * @param {{min:number[], max:number[]}} box
 * @param {number} aspect
 * @param {number} focalMm
 * @return {{position:number[], look_at:number[], focal_mm:number, film_gauge_mm:number, focus_m:null, aperture:null}}
 */
export function checkViewState(name, box, aspect, focalMm = 50) {
    const centre = [(box.min[0] + box.max[0]) / 2, (box.min[1] + box.max[1]) / 2, (box.min[2] + box.max[2]) / 2];
    const size = [box.max[0] - box.min[0], box.max[1] - box.min[1], box.max[2] - box.min[2]];
    const directions = {
        front: [0, 0, 1], rear: [0, 0, -1], left: [1, 0, 0], side: [1, 0, 0], side_left: [1, 0, 0], right: [-1, 0, 0], side_right: [-1, 0, 0],
        top: [0, 1, 0.0001], three_quarter: [0.62, 0.42, 0.66],
    };
    const dir = directions[name] || directions.three_quarter;
    const length = Math.hypot(dir[0], dir[1], dir[2]);
    const unit = dir.map((v) => v / length);
    const gauge = 36;
    const vertical = 2 * Math.atan(gauge / Math.max(aspect, 1) / (2 * focalMm));
    const horizontal = 2 * Math.atan((gauge * Math.min(aspect, 1)) / (2 * focalMm));
    const radius = Math.hypot(size[0], size[1], size[2]) / 2;
    const fit = Math.min(Math.tan(vertical / 2), Math.tan(horizontal / 2));
    const distance = (radius / fit) * 1.08;
    return {
        position: [centre[0] + unit[0] * distance, centre[1] + unit[1] * distance, centre[2] + unit[2] * distance],
        look_at: centre,
        focal_mm: focalMm,
        film_gauge_mm: gauge,
        focus_m: null,
        aperture: null,
        roll_deg: 0,
    };
}
