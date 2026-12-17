import * as THREE from '../../vendor/three/three.module.js';

/**
 * The diagnostic layer of an environment of a floor plan: the space its action needs, the hull of the vehicle, the crop
 * that is delivered, a metre grid, the names of things and the ray of the sun. It is a group of its own that the viewer
 * turns on and off; nothing of it is in the environment, so a clean frame or a guide image never has it.
 */

/** @var {string[]} the parts of the layer, each a child group by this name */
export const GUIDE_PARTS = ['action', 'hull', 'crop', 'grid', 'labels', 'sun'];

/** @var {number} height of a name, as a share of the height of the picture, whatever the lens */
const NAME_HEIGHT = 0.034;

/**
 * @param {number[]} min
 * @param {number[]} max
 * @param {string} color
 * @param {number} opacity
 * @return {THREE.Group} a see-through box with its edges drawn
 */
function cage(min, max, color, opacity) {
    const group = new THREE.Group();
    const box = new THREE.BoxGeometry(...max.map((value, axis) => Math.max(value - min[axis], 0.001)));
    const middle = max.map((value, axis) => (value + min[axis]) / 2);
    const body = new THREE.Mesh(box, new THREE.MeshBasicMaterial({ color, transparent: true, opacity, depthWrite: false, toneMapped: false }));
    const edges = new THREE.LineSegments(new THREE.EdgesGeometry(box), new THREE.LineBasicMaterial({ color, toneMapped: false }));
    body.position.set(...middle);
    edges.position.set(...middle);
    group.add(body, edges);
    return group;
}

/**
 * @param {string} text
 * @return {?THREE.Sprite} the text on a dark plate that always faces the camera; null without a document to write it with
 */
function label(text) {
    if (typeof document === 'undefined') return null;
    const canvas = document.createElement('canvas');
    const paint = canvas.getContext('2d');
    const font = '600 40px system-ui, sans-serif';
    paint.font = font;
    canvas.width = Math.ceil(paint.measureText(text).width) + 32;
    canvas.height = 60;
    paint.font = font;
    paint.fillStyle = 'rgba(18, 22, 28, .82)';
    paint.fillRect(0, 0, canvas.width, canvas.height);
    paint.fillStyle = '#ffffff';
    paint.textBaseline = 'middle';
    paint.fillText(text, 16, 31);
    const picture = new THREE.CanvasTexture(canvas);
    picture.colorSpace = THREE.SRGBColorSpace;
    const sprite = new THREE.Sprite(new THREE.SpriteMaterial({ map: picture, depthTest: false, toneMapped: false, sizeAttenuation: false }));
    sprite.scale.set(canvas.width / canvas.height, 1, 1);
    sprite.renderOrder = 10;
    return sprite;
}

/**
 * @param {object} environment the environment block of a background (MotoEnvironmentBuilder::view())
 * @param {?object} camera the pinned camera of that background, null for the base set and for a floor plan without cameras: no crop then
 * @param {{subject?:?{length:number, width:number, height:number}, names?:Object<string, string>, space?:?{min:number[], max:number[]}}} options subject: the size of the finished motorcycle; names: what each component is called; space: the space of the action where no camera holds it
 * @return {{root:THREE.Group, show:function(string, boolean):void, follow:function(THREE.PerspectiveCamera):void, dispose:function():void}} the layer, every part of it hidden until it is asked for; follow() keeps the crop lines, and the shade over what they cut off, in front of the camera that is drawn and the names the same size in any lens
 */
export function buildEnvironmentGuides(environment, camera, options = {}) {
    const root = new THREE.Group();
    root.name = 'guides';
    const parts = Object.fromEntries(GUIDE_PARTS.map((name) => {
        const group = new THREE.Group();
        group.name = name;
        group.visible = false;
        root.add(group);
        return [name, group];
    }));
    const instance = environment.instance;
    const { length_m: length, width_m: width } = instance.parameters;

    const reach = Math.max(length, width);
    const step = reach > 60 ? 10 : 1;
    const points = [];
    for (let x = 0; x <= length + 1e-6; x += step) points.push(x, 0.02, 0, x, 0.02, -width);
    for (let y = 0; y <= width + 1e-6; y += step) points.push(0, 0.02, -y, length, 0.02, -y);
    parts.grid.add(new THREE.LineSegments(new THREE.BufferGeometry().setAttribute('position', new THREE.Float32BufferAttribute(points, 3)), new THREE.LineBasicMaterial({ color: '#2f6fed', transparent: true, opacity: 0.45, toneMapped: false })));

    const action = camera?.action ?? options.space ?? null;
    if (action) {
        parts.action.add(cage(action.min, action.max, '#19a35b', 0.14));
        const size = options.subject || null;
        const room = Math.max(action.max[0] - action.min[0], action.max[2] - action.min[2]);
        if (size && room >= size.length * 0.8) {
            // A space made for the motorcycle: it lies along the longer side, on the level the space starts from.
            const middle = action.max.map((value, axis) => (value + action.min[axis]) / 2);
            const alongX = action.max[0] - action.min[0] >= action.max[2] - action.min[2];
            const [dx, dz] = alongX ? [size.length / 2, size.width / 2] : [size.width / 2, size.length / 2];
            parts.hull.add(cage([middle[0] - dx, action.min[1], middle[2] - dz], [middle[0] + dx, action.min[1] + size.height, middle[2] + dz], '#e0762b', 0.2));
        }
    }

    if (camera) {
        const near = 0.5;
        const half = Math.tan((camera.vfov_deg * Math.PI) / 360) * near;
        const [wide, high] = camera.frame.plate.split(':').map(Number);
        const edge = half * (wide / high);
        const x = edge * camera.crop.width;
        const y = half * camera.crop.height;
        // What the delivery cuts off is dimmed up to the edges of the plate: left, right, above and below the crop.
        const cut = [[-edge, -half, -x, half], [x, -half, edge, half], [-x, y, x, half], [-x, -half, x, -y]].filter(([left, low, right, top]) => right - left > 1e-6 && top - low > 1e-6);
        const shade = new THREE.Mesh(
            new THREE.BufferGeometry().setAttribute('position', new THREE.Float32BufferAttribute(cut.flatMap(([left, low, right, top]) => [left, low, -near, right, low, -near, right, top, -near, left, low, -near, right, top, -near, left, top, -near]), 3)),
            new THREE.MeshBasicMaterial({ color: '#000000', transparent: true, opacity: 0.45, depthTest: false, depthWrite: false, toneMapped: false }),
        );
        shade.name = 'cut';
        shade.renderOrder = 8;
        if (cut.length) parts.crop.add(shade);
        const crop = new THREE.LineSegments(
            new THREE.BufferGeometry().setAttribute('position', new THREE.Float32BufferAttribute([-x, -y, -near, -x, y, -near, x, -y, -near, x, y, -near, -x, y, -near, x, y, -near, -x, -y, -near, x, -y, -near], 3)),
            new THREE.LineBasicMaterial({ color: '#ffd23f', depthTest: false, toneMapped: false }),
        );
        crop.renderOrder = 9;
        parts.crop.add(crop);
    }

    for (const component of instance.components) {
        if (component.type === 'floor' || component.type === 'wall') continue;
        const sprite = label(`${component.id} ${(options.names || {})[component.id] || component.type.replaceAll('_', ' ')}`);
        if (!sprite) continue;
        sprite.position.set(component.position[0], component.position[1] + component.size[1] + 0.12, component.position[2]);
        // Things one above another (a lamp over a platform) have their names stacked, so both are read from above too.
        const under = parts.labels.children.filter((other) => Math.hypot(other.position.x - sprite.position.x, other.position.z - sprite.position.z) < 0.8).length;
        sprite.center.set(0.5, -1.1 * under);
        sprite.userData.wide = sprite.scale.x;
        parts.labels.add(sprite);
    }

    const sun = (instance.lights || []).find((light) => light.kind === 'directional' && Array.isArray(light.target));
    if (sun) {
        const toward = new THREE.Vector3(...sun.position).sub(new THREE.Vector3(...sun.target)).normalize();
        const foot = action ? new THREE.Vector3((action.min[0] + action.max[0]) / 2, action.min[1], (action.min[2] + action.max[2]) / 2) : new THREE.Vector3(length / 2, 0, -width / 2);
        parts.sun.add(new THREE.ArrowHelper(toward.clone().negate(), foot.clone().addScaledVector(toward, Math.min(6, reach)), Math.min(6, reach), '#f2a100', 0.35, 0.18));
    }

    return {
        root,
        show(name, on) {
            if (parts[name]) parts[name].visible = on;
        },
        follow(view) {
            view.getWorldPosition(parts.crop.position);
            view.getWorldQuaternion(parts.crop.quaternion);
            const high = NAME_HEIGHT * 2 * Math.tan((view.fov * Math.PI) / 360);
            for (const name of parts.labels.children) name.scale.set(name.userData.wide * high, high, 1);
        },
        dispose() {
            root.traverse((node) => {
                if (node.geometry) node.geometry.dispose();
                if (node.material) {
                    if (node.material.map) node.material.map.dispose();
                    node.material.dispose();
                }
            });
        },
    };
}
