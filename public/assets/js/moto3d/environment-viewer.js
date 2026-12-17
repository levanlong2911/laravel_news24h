import * as THREE from '../../vendor/three/three.module.js';
import { buildEnvironment } from './environment-builder.js';
import { buildEnvironmentGuides } from './environment-guides.js';
import { createCameraControls } from './camera-rig.js';
import { buildOutdoorBackdrop, isNightRoom, NIGHT_COLOR } from './outdoor.js';
import { createEnvironmentMap, createRenderer } from './render-passes.js';

/**
 * The viewer of the environments of a floor plan: the set exactly as the engine builds it for a shot — the same builder,
 * sky, lights and renderer — seen from the pinned camera of a background, from above, or freely. A floor plan without
 * pinned cameras opens from above. Looking around changes nothing that is stored: the pinned cameras are read from the
 * page and only copied.
 */

/** @var {{near:number, far:number}} the clip planes of the stage camera of a shot */
const CLIP = Object.freeze({ near: 0.03, far: 200 });

/** @var {{fov:number, eye_m:number, inset:number}} how a floor plan without a pinned camera is looked at freely: the lens, the height of the eyes and how far from its edge the look starts, as a share of its size */
const WALK = Object.freeze({ fov: 50, eye_m: 1.7, inset: 0.08 });

/**
 * @param {object} environment the environment block of a background (MotoEnvironmentBuilder::view())
 * @param {?object} catalog the environment catalogue, for the defaults of params
 * @return {{scene:THREE.Scene, environment:object, backdrop:object, dispose:function():void}} the set with its sky and lights, as stage.js puts it behind a shot
 */
export function createEnvironmentScene(environment, catalog = null) {
    const scene = new THREE.Scene();
    scene.background = new THREE.Color(isNightRoom(environment) ? NIGHT_COLOR : '#b9b6ae');
    const set = buildEnvironment(environment, { catalog });
    const backdrop = buildOutdoorBackdrop(environment);
    scene.add(set.root, backdrop.root);
    return {
        scene,
        environment: set,
        backdrop,
        dispose() {
            backdrop.dispose();
            set.dispose();
        },
    };
}

/**
 * @param {object} pinned a camera of the environment (cameras_json)
 * @param {THREE.PerspectiveCamera} camera set to it, in the shape of the plate
 * @return {THREE.PerspectiveCamera} the same camera
 */
export function applyPlateCamera(pinned, camera = new THREE.PerspectiveCamera(50, 1, CLIP.near, CLIP.far)) {
    const [wide, high] = pinned.frame.plate.split(':').map(Number);
    camera.aspect = wide / high;
    camera.fov = pinned.vfov_deg;
    camera.position.fromArray(pinned.position);
    camera.up.fromArray(pinned.up);
    camera.lookAt(...pinned.target);
    camera.up.set(0, 1, 0);
    camera.updateProjectionMatrix();
    camera.updateMatrixWorld(true);
    return camera;
}

/**
 * @param {{length_m:number, width_m:number, height_m:?number}} size parameters of the environment
 * @param {?{min:number[], max:number[]}} space the space the action of the background takes, null to look at the middle of the place
 * @return {{position:number[], target:number[]}} where a floor plan without a pinned camera is first looked at freely from: its corner farthest from that space, at the height of the eyes and no farther than the space can be read from
 */
export function walkIn(size, space = null) {
    const target = space ? space.max.map((value, axis) => (value + space.min[axis]) / 2) : [size.length_m / 2, 1, -size.width_m / 2];
    const corner = [size.length_m, size.width_m].map((side, axis) => {
        const at = axis === 0 ? target[0] : -target[2];
        return at > side / 2 ? side * WALK.inset : side * (1 - WALK.inset);
    });
    const away = [corner[0] - target[0], -corner[1] - target[2]];
    const reach = Math.hypot(...away) || 1;
    const wide = space ? Math.max(space.max[0] - space.min[0], space.max[2] - space.min[2]) : Math.max(size.length_m, size.width_m);
    const share = Math.min(1, Math.max(4, wide * 2) / reach);
    const eye = size.height_m ? Math.min(WALK.eye_m, size.height_m * 0.7) : WALK.eye_m;
    return { position: [target[0] + away[0] * share, eye, target[2] + away[1] * share], target };
}

/** The interactive viewer of one place. */
export class EnvironmentViewer {
    /**
     * @param {HTMLElement} element the box it fills
     * @param {{views:Object<string, object>, cameras:Object<string, object>, spaces?:Object<string, object>, names?:Object<string, string>, subject?:object|null, catalog?:object|null, onView?:function(object):void}} data views, cameras and, for a floor plan without cameras, the spaces of the actions by background id, as the page gives them
     */
    constructor(element, data) {
        this.element = element;
        this.data = data;
        this.canvas = document.createElement('canvas');
        element.appendChild(this.canvas);
        this.renderer = createRenderer({ canvas: this.canvas, width: 2, height: 2, pixelRatio: Math.min(window.devicePixelRatio || 1, 2), preserveDrawingBuffer: false });
        this.surroundings = createEnvironmentMap(this.renderer);
        this.camera = new THREE.PerspectiveCamera(50, 1, CLIP.near, CLIP.far);
        this.controls = createCameraControls(this.camera, this.canvas);
        this.controls.smoothTime = 0.15;
        this.raf = 0;
        this.controls.addEventListener('control', () => this.animate());
        this.guideOn = new Set();
        this.view = 'plate';
        this.observer = new ResizeObserver(() => this.resize());
        this.observer.observe(element);
    }

    /**
     * Shows a background: its set with its light and changes, from its pinned camera or, where it has none, from above.
     * @param {string} id background id
     * @return {void}
     */
    open(id) {
        if (this.scene) this.scene.dispose();
        if (this.guides) this.guides.dispose();
        this.background = id;
        this.pinned = this.data.cameras[id] || null;
        this.space = (this.data.spaces || {})[id] || null;
        this.scene = createEnvironmentScene(this.data.views[id], this.data.catalog || null);
        this.scene.scene.environment = this.surroundings;
        this.guides = buildEnvironmentGuides(this.data.views[id], this.pinned, { subject: this.data.subject || null, names: this.data.names || {}, space: this.space });
        this.scene.scene.add(this.guides.root);
        for (const name of this.guideOn) this.guides.show(name, true);
        this.setView(this.pinned ? 'plate' : 'top');
    }

    /**
     * @param {'plate'|'top'|'free'} asked plate: the pinned camera, whatever was looked at before, or from above where there is none; top: the floor plan, north up; free: look around from where the pinned camera is, or from inside the place
     * @return {void}
     */
    setView(asked) {
        const view = asked === 'plate' && !this.pinned ? 'top' : asked;
        this.view = view;
        this.controls.stop();
        this.controls.enabled = view !== 'plate';
        // From above the ceiling would be all there is to see: it is not drawn then, and still keeps the sky out.
        for (const part of this.scene.environment.structure.values()) part.traverse((node) => {
            if (node.isMesh) Object.assign(node.material, { colorWrite: view !== 'top', depthWrite: view !== 'top' });
        });
        // The crop belongs to a camera that takes the picture, not to the floor plan.
        this.guides.show('crop', this.guideOn.has('crop') && view !== 'top');
        this.camera.fov = view === 'top' ? 30 : this.pinned?.vfov_deg ?? WALK.fov;
        this.resize();
        if (view === 'free') {
            const from = this.pinned ?? walkIn(this.data.views[this.background].instance.parameters, this.space);
            this.controls.setLookAt(...from.position, ...from.target, false);
            this.controls.update(0);
        }
        if (view === 'top') {
            const size = this.data.views[this.background].instance.parameters;
            const middle = [size.length_m / 2, -size.width_m / 2];
            const span = Math.max(size.width_m, size.length_m / this.camera.aspect) * 1.12;
            this.controls.setLookAt(middle[0], Math.min(CLIP.far - 10, span / 2 / Math.tan((15 * Math.PI) / 180)), middle[1] + 0.01, middle[0], 0, middle[1], false);
            this.controls.update(0);
        }
        this.render();
    }

    /**
     * @param {string} name a part of the diagnostic layer (GUIDE_PARTS)
     * @param {boolean} on
     * @return {void}
     */
    guide(name, on) {
        this.guideOn[on ? 'add' : 'delete'](name);
        if (this.guides) this.guides.show(name, on && !(name === 'crop' && this.view === 'top'));
        this.render();
    }

    /** @return {void} */
    resize() {
        if (!this.scene) return;
        const width = Math.max(2, this.element.clientWidth);
        const height = Math.max(2, this.element.clientHeight);
        // The plate keeps its own shape; looking around uses the whole box.
        const plate = this.view === 'plate';
        const [wide, high] = plate ? this.pinned.frame.plate.split(':').map(Number) : [width, height];
        const shown = plate ? (width / height > wide / high ? [Math.round((height * wide) / high), height] : [width, Math.round((width * high) / wide)]) : [width, height];
        this.canvas.style.width = `${shown[0]}px`;
        this.canvas.style.height = `${shown[1]}px`;
        this.renderer.setSize(shown[0], shown[1], false);
        if (plate) applyPlateCamera(this.pinned, this.camera);
        else {
            this.camera.aspect = shown[0] / shown[1];
            this.camera.updateProjectionMatrix();
        }
        this.render();
    }

    /** @return {void} */
    animate() {
        if (this.raf) return;
        const clock = new THREE.Clock();
        const step = () => {
            const moving = this.controls.update(clock.getDelta());
            this.render();
            this.raf = moving ? requestAnimationFrame(step) : 0;
        };
        this.raf = requestAnimationFrame(step);
    }

    /** @return {void} */
    render() {
        if (!this.scene) return;
        this.camera.updateMatrixWorld(true);
        this.guides.follow(this.camera);
        this.renderer.render(this.scene.scene, this.camera);
        if (typeof this.data.onView === 'function') {
            const toward = this.camera.getWorldDirection(new THREE.Vector3());
            this.data.onView({ background: this.background, view: this.view, position: this.camera.position.toArray(), bearing_deg: (Math.atan2(toward.x, -toward.z) * 180) / Math.PI });
        }
    }

    /** @return {void} */
    dispose() {
        if (this.raf) cancelAnimationFrame(this.raf);
        this.observer.disconnect();
        this.controls.dispose();
        if (this.scene) this.scene.dispose();
        if (this.guides) this.guides.dispose();
        this.surroundings.dispose();
        this.renderer.dispose();
        this.canvas.remove();
    }
}
