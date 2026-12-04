import * as THREE from '../../vendor/three/three.module.js';

const vertex = `varying vec2 vUv; void main(){vUv=uv;gl_Position=vec4(position.xy,0.0,1.0);}`;
const shader = (uniforms, fragmentShader) => new THREE.ShaderMaterial({ uniforms, vertexShader: vertex, fragmentShader,
    depthTest: false, depthWrite: false, blending: THREE.NoBlending, toneMapped: false });

/** Composer-compatible spatial HDR bloom + vignette. No clock, history buffer or external resources. */
export class StudioEffectsPass {
    constructor(policy) {
        this.policy = policy;
        this.enabled = true; this.needsSwap = true; this.clear = false; this.renderToScreen = false;
        this.levels = [];
        this.camera = new THREE.OrthographicCamera(-1, 1, 1, -1, 0, 1);
        const geometry = new THREE.BufferGeometry();
        geometry.setAttribute('position', new THREE.Float32BufferAttribute([-1, -1, 0, 3, -1, 0, -1, 3, 0], 3));
        geometry.setAttribute('uv', new THREE.Float32BufferAttribute([0, 0, 2, 0, 0, 2], 2));
        this.quad = new THREE.Mesh(geometry, null);
        this.quad.frustumCulled = false;
        this.extract = shader({ source: { value: null }, threshold: { value: policy.bloom.threshold } }, `varying vec2 vUv;uniform sampler2D source;uniform float threshold;
            void main(){vec3 c=texture2D(source,vUv).rgb;float b=max(c.r,max(c.g,c.b));gl_FragColor=vec4(c*smoothstep(threshold,threshold+0.5,b),1.0);}`);
        this.blur = shader({ source: { value: null }, direction: { value: new THREE.Vector2() } }, `varying vec2 vUv;uniform sampler2D source;uniform vec2 direction;
            void main(){vec3 c=texture2D(source,vUv).rgb*0.227027;
                c+=(texture2D(source,vUv+direction*1.384615).rgb+texture2D(source,vUv-direction*1.384615).rgb)*0.316216;
                c+=(texture2D(source,vUv+direction*3.230769).rgb+texture2D(source,vUv-direction*3.230769).rgb)*0.070270;
                gl_FragColor=vec4(c,1.0);}`);
        this.combine = shader({ source: { value: null }, bloom0: { value: null }, bloom1: { value: null }, bloom2: { value: null },
            bloomStrength: { value: policy.bloom.enabled ? policy.bloom.strength : 0 }, vignette: { value: policy.vignette.enabled ? policy.vignette.strength : 0 }, aspect: { value: 1 } },
        `varying vec2 vUv;uniform sampler2D source,bloom0,bloom1,bloom2;uniform float bloomStrength,vignette,aspect;
            void main(){vec4 base=texture2D(source,vUv);vec3 c=base.rgb;
                if(bloomStrength>0.0)c+=bloomStrength*(texture2D(bloom0,vUv).rgb*0.5+texture2D(bloom1,vUv).rgb*0.3+texture2D(bloom2,vUv).rgb*0.2);
                float radial=length((vUv-0.5)*vec2(aspect,1.0))/length(vec2(aspect,1.0)*0.5);
                c*=1.0-vignette*smoothstep(0.45,1.0,radial);gl_FragColor=vec4(c,base.a);}`);
    }

    setSize(width, height) {
        for (const pair of this.levels) for (const target of pair) target.dispose();
        this.levels = [];
        this.combine.uniforms.aspect.value = width / height;
        if (this.policy.bloom.enabled && this.policy.bloom.strength > 0) for (let i = 1; i <= 3; i++) {
            const options = { type: THREE.HalfFloatType, depthBuffer: false, stencilBuffer: false };
            const a = new THREE.WebGLRenderTarget(Math.max(1, Math.round(width / 2 ** i)), Math.max(1, Math.round(height / 2 ** i)), options);
            this.levels.push([a, a.clone()]);
        }
    }

    draw(renderer, target, material) {
        this.quad.material = material;
        renderer.setRenderTarget(target);
        renderer.render(this.quad, this.camera);
    }

    render(renderer, writeBuffer, readBuffer) {
        const texture = readBuffer.texture;
        if (this.levels.length) {
            this.extract.uniforms.source.value = texture;
            this.draw(renderer, this.levels[0][0], this.extract);
            for (let i = 0; i < this.levels.length; i++) {
                const [a, b] = this.levels[i];
                this.blur.uniforms.source.value = i ? this.levels[i - 1][0].texture : a.texture;
                this.blur.uniforms.direction.value.set(this.policy.bloom.radius / a.width, 0);
                this.draw(renderer, b, this.blur);
                this.blur.uniforms.source.value = b.texture;
                this.blur.uniforms.direction.value.set(0, this.policy.bloom.radius / a.height);
                this.draw(renderer, a, this.blur);
            }
        }
        this.combine.uniforms.source.value = texture;
        for (let i = 0; i < 3; i++) this.combine.uniforms[`bloom${i}`].value = this.levels[i]?.[0].texture || texture;
        this.draw(renderer, this.renderToScreen ? null : writeBuffer, this.combine);
    }

    dispose() {
        for (const pair of this.levels) for (const target of pair) target.dispose();
        this.levels = [];
        this.extract.dispose(); this.blur.dispose(); this.combine.dispose(); this.quad.geometry.dispose();
    }
}
