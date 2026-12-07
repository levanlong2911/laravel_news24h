import * as THREE from '../../vendor/three/three.module.js';

/** Horizontal planar reflection. Fresh camera/target on every draw; no temporal accumulation or external textures. */
export function reflectedCamera(source, height) {
    const camera = source.clone();
    const position = source.getWorldPosition(new THREE.Vector3());
    const forward = source.getWorldDirection(new THREE.Vector3());
    const rotation = source.getWorldQuaternion(new THREE.Quaternion());
    const up = new THREE.Vector3(0, 1, 0).applyQuaternion(rotation);
    position.y = 2 * height - position.y;
    forward.y *= -1;
    up.y *= -1;
    camera.position.copy(position);
    camera.up.copy(up);
    camera.lookAt(position.clone().add(forward));
    camera.updateMatrixWorld(true);
    return camera;
}

/** Oblique near plane in the virtual camera. Global renderer clipping would leak into the outer render pass. */
export function clipReflectionCamera(camera, height) {
    const plane = new THREE.Plane(new THREE.Vector3(0, 1, 0), -height).applyMatrix4(camera.matrixWorldInverse);
    const clip = new THREE.Vector4(plane.normal.x, plane.normal.y, plane.normal.z, plane.constant);
    const p = camera.projectionMatrix.elements;
    const corner = new THREE.Vector4((Math.sign(clip.x) + p[8]) / p[0], (Math.sign(clip.y) + p[9]) / p[5], -1, (1 + p[10]) / p[14]);
    clip.multiplyScalar(2 / clip.dot(corner));
    p[2] = clip.x; p[6] = clip.y; p[10] = clip.z + 1; p[14] = clip.w;
    camera.projectionMatrixInverse.copy(camera.projectionMatrix).invert();
}

/** A planar ribbon and discs following the same road footprint as studio-look's asphalt. Local XY, normal +Z. */
export function roadReflectionGeometry(spec) {
    const path = spec.road_path?.length >= 2 ? spec.road_path.map((p) => new THREE.Vector2(p[0], p[2])) : [new THREE.Vector2(0, -160), new THREE.Vector2(0, 160)];
    if (path.length === 2 && Math.abs(path[0].x) < 1e-6 && Math.abs(path[1].x) < 1e-6) return new THREE.PlaneGeometry(spec.road_width_m, 320);
    const first = path[0].clone().sub(path[1]).normalize().multiplyScalar(160).add(path[0]);
    const last = path.at(-1).clone().sub(path.at(-2)).normalize().multiplyScalar(160).add(path.at(-1));
    const all = [first, ...path, last], positions = [];
    const vertex = (p) => positions.push(p.x, -p.y, 0);
    const half = spec.road_width_m / 2;
    for (let i = 1; i < all.length; i++) {
        const a = all[i - 1], b = all[i], delta = b.clone().sub(a);
        if (delta.lengthSq() < 1e-12) continue;
        const n = new THREE.Vector2(delta.y, -delta.x).normalize().multiplyScalar(half);
        const al = a.clone().add(n), ar = a.clone().sub(n), bl = b.clone().add(n), br = b.clone().sub(n);
        [al, ar, bl, ar, br, bl].forEach(vertex);
        if (i < all.length - 1) for (let k = 0; k < 32; k++) {
            const theta = -k * Math.PI / 16, next = -(k + 1) * Math.PI / 16;
            [b, b.clone().add(new THREE.Vector2(Math.cos(theta), Math.sin(theta)).multiplyScalar(half)), b.clone().add(new THREE.Vector2(Math.cos(next), Math.sin(next)).multiplyScalar(half))].forEach(vertex);
        }
    }
    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.computeVertexNormals();
    return geometry;
}

export function wetRoad(spec) {
    const policy = spec.reflection;
    const target = new THREE.WebGLRenderTarget(policy.resolution, policy.resolution, { type: THREE.HalfFloatType, depthBuffer: true });
    const textureMatrix = new THREE.Matrix4();
    const material = new THREE.ShaderMaterial({
        fog: true,
        uniforms: { ...THREE.UniformsUtils.clone(THREE.UniformsLib.fog), reflectionMap: { value: target.texture }, textureMatrix: { value: textureMatrix },
            baseColor: { value: new THREE.Color(spec.road_color) }, strength: { value: policy.strength }, texel: { value: 1 / policy.resolution }, roughness: { value: policy.roughness } },
        vertexShader: `#include <common>
            #include <fog_pars_vertex>
            uniform mat4 textureMatrix; varying vec4 reflectionUv; varying vec3 roadWorld;
            void main() { reflectionUv=textureMatrix*vec4(position,1.0); roadWorld=(modelMatrix*vec4(position,1.0)).xyz; vec4 mvPosition=modelViewMatrix*vec4(position,1.0); gl_Position=projectionMatrix*mvPosition;
                #include <fog_vertex>
            }`,
        fragmentShader: `#include <common>
            #include <fog_pars_fragment>
            uniform sampler2D reflectionMap; uniform vec3 baseColor; uniform float strength; uniform float texel; uniform float roughness; varying vec4 reflectionUv; varying vec3 roadWorld;
            void main() { vec2 uv=reflectionUv.xy/reflectionUv.w; float spread=texel*(1.0+roughness*8.0);
                vec3 reflected=texture2D(reflectionMap,uv).rgb*0.4;
                reflected+=(texture2D(reflectionMap,uv+vec2(spread,0.0)).rgb+texture2D(reflectionMap,uv-vec2(spread,0.0)).rgb+texture2D(reflectionMap,uv+vec2(0.0,spread)).rgb+texture2D(reflectionMap,uv-vec2(0.0,spread)).rgb)*0.15;
                float facing=clamp(normalize(cameraPosition-roadWorld).y,0.0,1.0);
                float fresnel=0.08+0.92*pow(1.0-facing,5.0);
                float wetness=0.9+0.1*sin(roadWorld.x*2.3)*cos(roadWorld.z*1.9);
                gl_FragColor=vec4(mix(baseColor,reflected,strength*(0.35+0.65*fresnel)*wetness),1.0);
                #include <tonemapping_fragment>
                #include <colorspace_fragment>
                #include <fog_fragment>
            }`,
    });
    const mirror = new THREE.Mesh(roadReflectionGeometry(spec), material);
    mirror.name = 'studio-wet-road';
    mirror.userData.planar_reflection = true;
    mirror.rotation.x = -Math.PI / 2;
    mirror.position.y = 0.003;
    let busy = false;
    mirror.onBeforeRender = (renderer, scene, camera) => {
        // Pixel-mask passes replace this material; reflections must never become extra subject pixels in a mask.
        if (busy || scene.overrideMaterial || mirror.material !== material || camera.getWorldPosition(new THREE.Vector3()).y <= mirror.position.y) return;
        busy = true;
        const saved = { target: renderer.getRenderTarget(), xr: renderer.xr.enabled,
            shadows: renderer.shadowMap.autoUpdate, autoClear: renderer.autoClear, viewport: renderer.getViewport(new THREE.Vector4()) };
        try {
            if (!renderer.extensions.has('EXT_color_buffer_float')) target.texture.type = THREE.UnsignedByteType;
            const reflected = reflectedCamera(camera, mirror.position.y);
            textureMatrix.set(0.5, 0, 0, 0.5, 0, 0.5, 0, 0.5, 0, 0, 0.5, 0.5, 0, 0, 0, 1)
                .multiply(reflected.projectionMatrix).multiply(reflected.matrixWorldInverse).multiply(mirror.matrixWorld);
            clipReflectionCamera(reflected, mirror.position.y);
            mirror.visible = false;
            renderer.xr.enabled = false;
            renderer.shadowMap.autoUpdate = false;
            renderer.autoClear = true;
            renderer.setRenderTarget(target);
            renderer.render(scene, reflected);
        } finally {
            mirror.visible = true;
            renderer.xr.enabled = saved.xr;
            renderer.shadowMap.autoUpdate = saved.shadows;
            renderer.autoClear = saved.autoClear;
            renderer.setRenderTarget(saved.target);
            renderer.setViewport(saved.viewport);
            busy = false;
        }
    };
    mirror.dispose = () => { target.dispose(); material.dispose(); mirror.geometry.dispose(); };
    return mirror;
}
