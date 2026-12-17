/**
 * Outdoor backdrop of a set: the three.js r160 Sky addon (official file, vendored at
 * /assets/vendor/three/addons/objects/Sky.js, MIT) behind a set built from a template of an exterior ground.
 *
 * The backdrop is built for the templates OUTDOOR_TEMPLATES lists (the environment catalogue describes yard and road as
 * open ground outside a building) and, in the environment of a floor plan, for a place without a ceiling and for a room
 * whose light comes in through an opening; every other set is left exactly as before. Nothing in it depends on time:
 * the sun stands where the directional light of the approved set stands, or, when the set gives no directional light,
 * at the fixed DEFAULT_SUN, which the result reports as an assumption. The same plan therefore gives the same sky on
 * every frame, in any order of rendering.
 */
import * as THREE from '../../vendor/three/three.module.js';
import { Sky } from '../../vendor/three/addons/objects/Sky.js';

/** @var {string[]} the templates of the environment catalogue that are exterior grounds */
export const OUTDOOR_TEMPLATES = ['yard', 'road'];

/** @var {{elevation_deg: number, azimuth_deg: number}} the sun when the set gives no directional light */
export const DEFAULT_SUN = Object.freeze({ elevation_deg: 35, azimuth_deg: 135 });

/** @var {{turbidity: number, rayleigh: number, mie_coefficient: number, mie_directional_g: number}} a clear daylight sky */
export const SKY_PARAMETERS = Object.freeze({ turbidity: 2, rayleigh: 1, mie_coefficient: 0.005, mie_directional_g: 0.8 });

/** @var {number} edge of the sky box in metres: inside the far plane of the stage camera (200 m) from anywhere in it */
export const SKY_SIZE_M = 150;

/**
 * @var {number} scale of the sky colour before tone mapping. The renderer keeps exposure 1.0 for every set (indoor
 * sets must not change); the Preetham sky is made for an exposure about half that, so at 1.0 it clips to white. Only
 * the sky's own colour is scaled.
 */
export const SKY_EXPOSURE = 0.5;

/** @var {string} the line of the Sky addon fragment shader that writes its colour */
const SKY_COLOR_LINE = 'gl_FragColor = vec4( retColor, 1.0 );';

/**
 * @param {?object} environment the environment of a plan (template_id, instance.lights)
 * @return {boolean} whether the set is an exterior ground, or a room daylight enters, that gets the sky backdrop
 */
export function isOutdoor(environment) {
    const instance = environment && environment.instance;
    const planned = Boolean(instance) && Array.isArray(instance.structure);
    const daylight = planned && (instance.lights || []).some((light) => light.kind === 'directional');
    return Boolean(environment) && (planned ? instance.structure.length === 0 || (instance.openings.length > 0 && daylight) : OUTDOOR_TEMPLATES.includes(environment.template_id));
}

/** @var {string} what an opening of a room without daylight looks out on */
export const NIGHT_COLOR = '#141a22';

/**
 * @param {?object} environment the environment of a plan
 * @return {boolean} whether the set is a room with openings and no daylight: the sky outside is dark
 */
export function isNightRoom(environment) {
    const instance = environment && environment.instance;
    return Boolean(instance) && Array.isArray(instance.structure) && instance.structure.length > 0 && instance.openings.length > 0 && !isOutdoor(environment);
}

/**
 * @param {?object} environment the environment of a plan
 * @return {{direction: number[], basis: string}} the unit vector toward the sun, and where it comes from
 */
export function sunDirection(environment) {
    const lights = environment && environment.instance && Array.isArray(environment.instance.lights) ? environment.instance.lights : [];
    const sun = lights.find((light) => light && light.kind === 'directional' && Array.isArray(light.position));
    if (sun) {
        const vector = new THREE.Vector3(...sun.position);
        if (Array.isArray(sun.target)) vector.sub(new THREE.Vector3(...sun.target));
        if (vector.lengthSq() > 0) {
            vector.normalize();
            return { direction: [vector.x, vector.y, vector.z], basis: 'set.directional_light' };
        }
    }
    const elevation = THREE.MathUtils.degToRad(DEFAULT_SUN.elevation_deg);
    const azimuth = THREE.MathUtils.degToRad(DEFAULT_SUN.azimuth_deg);
    return {
        direction: [Math.cos(elevation) * Math.sin(azimuth), Math.sin(elevation), Math.cos(elevation) * Math.cos(azimuth)],
        basis: 'default_sun',
    };
}

/**
 * The sky behind an exterior set; an empty group for any other set.
 * @param {?object} environment the environment of a plan
 * @return {{root: THREE.Group, sky: ?Sky, sun: ?{direction: number[], basis: string}, assumptions: string[], dispose: function(): void}}
 */
export function buildOutdoorBackdrop(environment) {
    const root = new THREE.Group();
    root.name = 'outdoor_backdrop';
    if (!isOutdoor(environment)) {
        return { root, sky: null, sun: null, assumptions: [], dispose() {} };
    }
    const sky = new Sky();
    sky.name = 'sky';
    sky.scale.setScalar(SKY_SIZE_M);
    sky.userData = { backdrop: true };
    const size = environment.instance && Array.isArray(environment.instance.structure) ? environment.instance.parameters : null;
    if (size) {
        // The world origin of a floor plan is its south-west corner: the sky is centred on the place and reaches past it.
        sky.position.set(size.length_m / 2, 0, -size.width_m / 2);
        sky.scale.setScalar(Math.max(SKY_SIZE_M, 3 * Math.max(size.length_m, size.width_m)));
    }
    const uniforms = sky.material.uniforms;
    uniforms.turbidity.value = SKY_PARAMETERS.turbidity;
    uniforms.rayleigh.value = SKY_PARAMETERS.rayleigh;
    uniforms.mieCoefficient.value = SKY_PARAMETERS.mie_coefficient;
    uniforms.mieDirectionalG.value = SKY_PARAMETERS.mie_directional_g;
    const sun = sunDirection(environment);
    uniforms.sunPosition.value.set(sun.direction[0], sun.direction[1], sun.direction[2]);
    if (!sky.material.fragmentShader.includes(SKY_COLOR_LINE)) {
        throw new Error('bản Sky.js đã ghim không còn dòng màu dự kiến — không áp được độ sáng bầu trời');
    }
    sky.material.fragmentShader = sky.material.fragmentShader.replace(SKY_COLOR_LINE, `gl_FragColor = vec4( retColor * ${SKY_EXPOSURE.toFixed(3)}, 1.0 );`);
    root.add(sky);
    const assumptions = sun.basis === 'default_sun'
        ? [`Bầu trời ngoài trời: bối cảnh không có đèn hướng nên mặt trời đặt mặc định cao ${DEFAULT_SUN.elevation_deg}°, phương vị ${DEFAULT_SUN.azimuth_deg}°.`]
        : [];
    return {
        root,
        sky,
        sun,
        assumptions,
        dispose() {
            sky.geometry.dispose();
            sky.material.dispose();
        },
    };
}
