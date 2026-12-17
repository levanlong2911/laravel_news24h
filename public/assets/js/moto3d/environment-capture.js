import { applyPlateCamera, createEnvironmentScene } from './environment-viewer.js';
import { createEnvironmentMap, createRenderer } from './render-passes.js';

/**
 * The capture page of one still of an approved environment (LocationCameraGuideService): the set from the pinned camera of
 * a background, with nothing laid over it. It answers the same calls as capture.js, which the executor
 * scripts/moto3d/export.mjs asks of every capture page: one frame, always the same.
 */

/** @var {?{renderer:import('three').WebGLRenderer, scene:object, camera:object, canvas:HTMLCanvasElement}} what load() made */
let still = null;

window.Moto3DCapture = {
    /**
     * @param {{environment:object, camera:object, environment_catalog:?object, preset:{width:number, height:number}}} input LocationCameraGuideService::captureInput()
     * @return {Promise<{valid:boolean}>}
     */
    async load(input) {
        const canvas = document.createElement('canvas');
        document.body.appendChild(canvas);
        const renderer = createRenderer({ canvas, width: input.preset.width, height: input.preset.height, pixelRatio: 1 });
        const scene = createEnvironmentScene(input.environment, input.environment_catalog || null);
        scene.scene.environment = createEnvironmentMap(renderer);
        still = { renderer, scene, camera: applyPlateCamera(input.camera), canvas };
        await renderer.compileAsync(scene.scene, still.camera);
        return { valid: true };
    },
    checkPlan: () => ({ valid: still !== null, errors: [] }),
    frameCount: () => 1,
    /** @return {string} the still as a PNG data URL */
    renderFrame() {
        still.renderer.render(still.scene.scene, still.camera);
        return still.canvas.toDataURL('image/png');
    },
};
