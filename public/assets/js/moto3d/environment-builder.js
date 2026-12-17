import * as THREE from '../../vendor/three/three.module.js';
import { buildModel } from './model-builder.js';
import { COMPONENT_TYPES, componentParam, environmentLayout, problem } from './contract.js';
import { attachComponentMechanism } from './props-builder.js';
import { buildScreenFitRider } from './screen-fit-model.js';
import { buildBeyond, buildStructure, buildTerrain, metreUv, setSurface, wallPieces } from './environment-surfaces.js';

/**
 * The set of a shot, built from the instance of its environment (`plan.environment.instance`): every component goes
 * through the builder of its catalogue type — floor, wall, door, window, table, jig, lift, lamp, shelf, screen, machine,
 * tool, obstacle — never a photo on a plane and never a box for a type the catalogue does not have (that component is
 * left out and reported in `errors`). Component frame: origin at the centre of the footprint on the floor, size
 * [local X, height, local Z], +Z its front, heading about +Y (0 = +Z, 90 = +X). The lights are `instance.lights`.
 * The environment of a floor plan (`layout.planned`) also has its walls cut at the openings, a ceiling, frames, terrain
 * and the finish of every surface (environment-surfaces.js); a component without those params is built as it always was.
 * A screen whose param `shows` is "vehicle_model" renders the frozen model at rest into a texture (turntable angle from
 * t); "drawing" renders an orthographic side elevation in line colours.
 */

/**
 * @param {string} color
 * @param {number} roughness
 * @param {number} metalness
 * @return {THREE.MeshStandardMaterial}
 */
function setMaterial(color, roughness = 0.85, metalness = 0.05) {
    return new THREE.MeshStandardMaterial({ color: new THREE.Color(color), roughness, metalness });
}

/**
 * @param {THREE.BufferGeometry} geometry
 * @param {THREE.Material} material
 * @param {number[]} position
 * @return {THREE.Mesh}
 */
function mesh(geometry, material, position) {
    const m = new THREE.Mesh(geometry, material);
    m.position.set(position[0], position[1], position[2]);
    m.castShadow = true;
    m.receiveShadow = true;
    return m;
}

/**
 * A box standing on y = `base`, centred on (x, z).
 * @param {number} sx
 * @param {number} sy
 * @param {number} sz
 * @param {THREE.Material} material
 * @param {number[]} at [x, base, z]
 * @return {THREE.Mesh}
 */
function block(sx, sy, sz, material, at = [0, 0, 0]) {
    return mesh(new THREE.BoxGeometry(Math.max(sx, 0.001), Math.max(sy, 0.001), Math.max(sz, 0.001)), material, [at[0], at[1] + sy / 2, at[2]]);
}

/**
 * Four legs under a top of sx by sz, up to height.
 * @param {number} sx
 * @param {number} sz
 * @param {number} height
 * @param {THREE.Material} material
 * @param {number} leg
 * @return {THREE.Mesh[]}
 */
function legs(sx, sz, height, material, leg = 0.05) {
    const list = [];
    for (const x of [-1, 1]) for (const z of [-1, 1]) list.push(block(leg, height, leg, material, [x * Math.max(sx / 2 - leg, 0), 0, z * Math.max(sz / 2 - leg, 0)]));
    return list;
}

/** @var {string} */
const METAL = '#7d858d';

/**
 * @param {{params?:object}} spec
 * @param {string} color what the builder uses when the plan names no material
 * @param {number} roughness
 * @param {number} metalness
 * @return {THREE.MeshStandardMaterial}
 */
function look(spec, color, roughness = 0.85, metalness = 0.05) {
    return setSurface(spec.params || {}, { color, roughness, metalness });
}

/**
 * @param {{type:string, params?:object}} spec
 * @param {{catalog?:object|null}} context
 * @return {number} radians a top, or a thin thing that lies on one, slopes about its own X axis, its front (+Z) lower; put on a group inside the component, so the heading turns the two together
 */
function tiltOf(spec, context) {
    return ((Number(componentParam(spec, 'tilt_deg', context.catalog)) || 0) * Math.PI) / 180;
}

/**
 * A body with a row of fronts on its +Z face: the doors of a cabinet or the drawers of a chest.
 * @param {{size:number[], params:object}} spec
 * @return {{object:THREE.Group}}
 */
function buildStorage(spec) {
    const [sx, sy, sz] = spec.size;
    const group = new THREE.Group();
    const body = look(spec, '#6f7d86', 0.55, 0.3);
    const front = body.clone();
    front.color.multiplyScalar(1.12);
    const steel = setMaterial(METAL, 0.4, 0.6);
    const drawers = spec.params.style === 'drawers';
    const foot = Math.min(0.08, sy * 0.1);
    const reveal = 0.012;
    group.add(block(sx, sy - foot, sz - 0.02, body, [0, foot, -0.01]), block(sx * 0.94, foot, sz * 0.9, setMaterial('#2f3337', 0.7), [0, 0, -0.01]));
    const count = drawers ? Math.max(2, Math.min(8, Math.round((sy - foot) / 0.16))) : Math.max(1, Math.min(6, Math.round(sx / 0.5)));
    for (let k = 0; k < count; k++) {
        const [wide, high] = drawers ? [sx, (sy - foot) / count] : [sx / count, sy - foot];
        const [x, y] = drawers ? [0, foot + k * high] : [-sx / 2 + (k + 0.5) * wide, foot];
        group.add(block(wide - reveal, high - reveal, 0.02, front, [x, y + reveal / 2, sz / 2 - 0.01]),
            drawers ? block(wide * 0.6, 0.015, 0.02, steel, [x, y + high * 0.7, sz / 2 + 0.005]) : block(0.015, high * 0.25, 0.02, steel, [x + wide * 0.4 * (k % 2 === 0 ? 1 : -1), y + high * 0.42, sz / 2 + 0.005]));
    }
    return { object: group };
}

/**
 * A door that rises in sections: its frame, its tracks and the part of the curtain still down; what is up hangs level
 * under the top of the frame, inside the room (-Z).
 * @param {{size:number[], params:object}} spec
 * @param {number} open 0 down, 1 up
 * @return {{object:THREE.Group}}
 */
function buildSectionalDoor(spec, open) {
    const [sx, sy, sz] = spec.size;
    const group = new THREE.Group();
    const frame = setMaterial('#4f555b', 0.6, 0.3);
    const curtain = look(spec, '#b9bec2', 0.5, 0.3);
    const post = Math.min(0.1, sx * 0.05);
    const depth = Math.max(sz, 0.06);
    group.add(block(post, sy, depth, frame, [-(sx - post) / 2, 0, 0]), block(post, sy, depth, frame, [(sx - post) / 2, 0, 0]), block(sx, post, depth, frame, [0, sy - post, 0]));
    const inner = sy - post;
    const sections = Math.max(3, Math.round(inner / 0.5));
    const each = inner / sections;
    const raised = Math.min(Math.max(open, 0), 1) * inner;
    for (let k = 0; k < sections; k++) {
        const base = k * each + raised;
        if (base > inner - 0.02) {
            const back = base - inner;
            group.add(block(sx - 2 * post, 0.04, each - 0.02, curtain, [0, inner - 0.04, -(depth / 2 + 0.08 + back + each / 2)]));
        } else {
            const high = Math.min(each - 0.015, inner - base);
            group.add(block(sx - 2 * post, high, 0.04, curtain, [0, base, 0]));
        }
    }
    for (const side of [-1, 1]) group.add(block(0.04, 0.04, inner + 0.1, frame, [side * (sx / 2 - post / 2), inner - 0.02, -(depth + inner) / 2]));
    return { object: group };
}

/**
 * A seat of the set (an obstacle with seat_kind chair or stool): a pan at seat_height_m on four legs and, for a chair, a
 * back behind the pan (-Z) up to the height of size; the height of size when seat_height_m is absent.
 * @param {{size:number[], params:{seat_kind:string, seat_height_m?:number}}} spec
 * @return {{object:THREE.Group}}
 */
function buildSeat(spec) {
    const [width, height, depth] = spec.size;
    const seat = spec.params.seat_height_m > 0 ? Math.min(spec.params.seat_height_m, height) : height;
    const group = new THREE.Group();
    const material = look(spec, '#536779');
    group.add(block(width, 0.05, depth, material, [0, seat - 0.05, 0]));
    for (const x of [-0.38, 0.38]) for (const z of [-0.38, 0.38]) group.add(block(0.035, seat - 0.05, 0.035, material, [width * x, 0, depth * z]));
    if (spec.params.seat_kind === 'chair') group.add(block(width, Math.max(height - seat, 0.4), 0.04, material, [0, seat, -depth / 2 + 0.02]));
    return { object: group };
}

/**
 * One builder per component type of the environment catalogue. Each takes the component and returns its group in the
 * component frame, with `panel` for a screen (the face that shows content).
 * @var {Object<string, function(object, object): {object:THREE.Group, panel?:THREE.Mesh|null}>}
 */
export const COMPONENT_BUILDERS = Object.freeze({
    floor(spec, context = {}) {
        const [sx, , sz] = spec.size;
        const group = new THREE.Group();
        const plane = new THREE.Mesh(new THREE.PlaneGeometry(sx, sz), look(spec, '#c9c6bf', 0.95));
        plane.rotation.x = -Math.PI / 2;
        plane.receiveShadow = true;
        plane.name = 'floor';
        group.add(plane);
        if (context.planned) return { object: group };
        const span = Math.max(sx, sz, 1);
        const grid = new THREE.GridHelper(span, Math.max(1, Math.round(span)), '#a19d95', '#b5b1a9');
        grid.position.y = 0.001;
        grid.scale.set(sx / span, 1, sz / span);
        group.add(grid);
        return { object: group };
    },
    wall(spec, context = {}) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        if (context.planned) {
            const surface = look(spec, '#d8d5ce', 0.95);
            for (const piece of wallPieces(spec, context.openings)) {
                const part = new THREE.Mesh(new THREE.BoxGeometry(piece.width, piece.height, sz), surface);
                part.geometry.translate(piece.x, piece.y + piece.height / 2, 0);
                part.castShadow = true;
                part.receiveShadow = true;
                group.add(part);
            }
            return { object: group };
        }
        const slab = block(sx, sy, sz, setMaterial('#d8d5ce', 0.95));
        slab.castShadow = false;
        group.add(slab);
        return { object: group };
    },
    door(spec, context) {
        if (componentParam(spec, 'style', context.catalog) === 'sectional') return buildSectionalDoor(spec, Number(componentParam(spec, 'open_ratio', context.catalog)) || 0);
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const frame = setMaterial('#6f6a62', 0.7);
        const post = sx * 0.1;
        const depth = Math.max(sz, 0.06);
        group.add(block(post, sy, depth, frame, [-(sx - post) / 2, 0, 0]), block(post, sy, depth, frame, [(sx - post) / 2, 0, 0]), block(sx, post, depth, frame, [0, sy - post, 0]));
        const hinge = new THREE.Group();
        hinge.name = 'leaf';
        hinge.position.set(-(sx / 2 - post), 0, 0);
        const swing = context.jointed && context.jointed.door ? Object.values(context.jointed.door.joints || {}).find((joint) => joint.node === 'leaf') : null;
        hinge.rotation.y = swing && swing.default_param === 'open_deg' ? 0 : ((Number(componentParam(spec, 'open_deg', context.catalog)) || 0) * Math.PI) / 180;
        hinge.add(block(sx - 2 * post, sy - post, 0.04, look(spec, '#a58f72', 0.75), [(sx - 2 * post) / 2, 0, 0]));
        group.add(hinge);
        return { object: group };
    },
    window(spec, context = {}) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const frame = spec.params?.finish === 'glass' ? setMaterial('#4a5057', 0.6, 0.3) : look(spec, '#6f6a62', 0.7);
        const bar = Math.min(0.06, sx * 0.1, sy * 0.1);
        const depth = Math.max(sz, 0.06);
        group.add(block(bar, sy, depth, frame, [-(sx - bar) / 2, 0, 0]), block(bar, sy, depth, frame, [(sx - bar) / 2, 0, 0]),
            block(sx, bar, depth, frame, [0, 0, 0]), block(sx, bar, depth, frame, [0, sy - bar, 0]));
        const glass = new THREE.MeshStandardMaterial({ color: '#bcd7e6', roughness: 0.1, metalness: 0, transparent: true, opacity: 0.35 });
        const pane = block(sx - 2 * bar, sy - 2 * bar, 0.01, glass, [0, bar, 0]);
        pane.castShadow = false;
        group.add(pane);
        if (context.planned) {
            // Mullions about a metre apart, and the glass of a window the light comes through.
            const across = Math.max(1, Math.round(sx / 1.1));
            for (let k = 1; k < across; k++) group.add(block(bar * 0.7, sy - 2 * bar, depth * 0.7, frame, [-sx / 2 + (sx * k) / across, bar, 0]));
            if (componentParam(spec, 'lit', context.catalog) === true) Object.assign(glass, { emissive: new THREE.Color('#eaf2ff'), emissiveIntensity: 0.55, opacity: 0.5 });
        }
        return { object: group };
    },
    table(spec, context = {}) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const top = Math.min(0.05, sy);
        const tilt = tiltOf(spec, context);
        if (componentParam(spec, 'style', context.catalog) === 'cart') {
            const steel = setMaterial('#4a5057', 0.5, 0.4);
            const wheel = Math.min(0.12, sy * 0.2);
            const tray = look(spec, '#8d8a83', 0.6, 0.3);
            group.add(block(sx, top, sz, tray, [0, sy - top, 0]), block(sx * 0.94, 0.03, sz * 0.94, tray, [0, wheel + 0.08, 0]));
            for (const x of [-1, 1]) for (const z of [-1, 1]) {
                const turning = mesh(new THREE.CylinderGeometry(wheel / 2, wheel / 2, 0.035, 18), setMaterial('#22262a', 0.8), [x * (sx / 2 - 0.05), wheel / 2, z * (sz / 2 - 0.05)]);
                turning.rotation.x = Math.PI / 2;
                group.add(block(0.035, sy - top - wheel, 0.035, steel, [x * (sx / 2 - 0.03), wheel, z * (sz / 2 - 0.03)]), turning);
            }
            group.add(block(0.03, 0.03, sz * 0.9, steel, [-sx / 2 - 0.05, sy - 0.06, 0]), block(0.06, 0.03, 0.03, steel, [-sx / 2 - 0.02, sy - 0.06, sz * 0.42]), block(0.06, 0.03, 0.03, steel, [-sx / 2 - 0.02, sy - 0.06, -sz * 0.42]));
            return { object: group };
        }
        if (tilt > 0) {
            // The top turns about the middle of its depth, its front edge lower; each leg stands upright and ends under it.
            const board = block(sx, top, sz, look(spec, '#8d8a83'), [0, -top, 0]);
            const pivot = new THREE.Group();
            pivot.name = 'table_top';
            pivot.position.set(0, sy, 0);
            pivot.rotation.x = tilt;
            pivot.add(board, block(sx, 0.03, 0.02, setMaterial(METAL, 0.5), [0, 0, sz / 2 - 0.01]));
            group.add(pivot);
            const steel = setMaterial(METAL, 0.5);
            for (const x of [-1, 1]) for (const z of [-1, 1]) {
                const inward = 0.82;
                const at = z * inward * (sz / 2) * Math.cos(tilt);
                const high = Math.max(sy - top / Math.cos(tilt) - at * Math.tan(tilt), 0.05);
                group.add(block(0.05, high, 0.05, steel, [x * Math.max(sx / 2 - 0.06, 0), 0, at]));
            }
            return { object: group };
        }
        group.add(block(sx, top, sz, look(spec, '#8d8a83'), [0, sy - top, 0]), ...legs(sx, sz, sy - top, setMaterial(METAL, 0.5)));
        return { object: group };
    },
    jig(spec, context = {}) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const rail = Math.min(0.06, sy * 0.3, sz * 0.3);
        const steel = look(spec, '#5d646b', 0.55, 0.4);
        group.add(block(sx, rail, rail, steel, [0, sy - rail, -(sz - rail) / 2]), block(sx, rail, rail, steel, [0, sy - rail, (sz - rail) / 2]),
            block(rail, rail, sz, steel, [-(sx - rail) / 2, sy - rail, 0]), block(rail, rail, sz, steel, [(sx - rail) / 2, sy - rail, 0]),
            ...legs(sx, sz, sy - rail, steel, rail));
        if (context.mechanical) {
            const clampMaterial = setMaterial('#3d4349', 0.5, 0.5);
            for (const [name, side] of [['clamp_front', 1], ['clamp_rear', -1]]) {
                const clamp = block(Math.min(0.08, sx * 0.1), Math.min(0.08, Math.max(sy * 0.4, 0.03)), Math.min(0.14, sz * 0.8), clampMaterial, [side * 0.45 * sx, sy, 0]);
                clamp.name = name;
                group.add(clamp);
            }
        }
        return { object: group };
    },
    lift(spec, context = {}) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        if (componentParam(spec, 'style', context.catalog) === 'platform') {
            const deckTop = Math.min(0.03, sy * 0.3);
            const deckMesh = block(sx, deckTop, sz, look(spec, METAL, 0.5, 0.4), [0, sy - deckTop, 0]);
            deckMesh.name = 'deck';
            const skirt = block(sx * 0.96, sy - deckTop, sz * 0.96, setMaterial('#3a3f44', 0.7), [0, 0, 0]);
            skirt.name = 'column';
            group.add(deckMesh, skirt);
            const still = Math.max(sy - deckTop, 0.001);
            return { object: group, follow: { deck(value) { const height = Math.max(still + value, 0.001); skirt.scale.y = height / still; skirt.position.y = height / 2; } } };
        }
        const deck = Math.min(0.06, sy * 0.2);
        const top = block(sx, deck, sz, look(spec, METAL, 0.5, 0.4), [0, sy - deck, 0]);
        top.name = 'deck';
        const column = block(sx * 0.3, sy - deck, sz * 0.3, setMaterial('#5d646b', 0.6), [0, 0, 0]);
        column.name = 'column';
        group.add(top, column, block(sx * 0.7, Math.min(0.04, sy * 0.2), sz * 0.7, setMaterial('#4a5057', 0.6), [0, 0, 0]));
        const rest = Math.max(sy - deck, 0.001);
        return {
            object: group,
            follow: {
                deck(value) {
                    const height = Math.max(rest + value, 0.001);
                    column.scale.y = height / rest;
                    column.position.y = height / 2;
                },
            },
        };
    },
    lamp(spec, context) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        if (componentParam(spec, 'style', context.catalog) === 'ceiling') {
            const shines = componentParam(spec, 'on', context.catalog) !== false;
            const thin = Math.min(0.02, sy * 0.3);
            const face = block(sx * 0.94, thin, sz * 0.94, new THREE.MeshStandardMaterial({ color: '#f5f1e6', roughness: 0.5, metalness: 0, emissive: new THREE.Color(shines ? '#fff6df' : '#000000'), emissiveIntensity: shines ? 2.2 : 0 }), [0, 0, 0]);
            face.name = 'lamp_head';
            face.userData.on = shines;
            face.castShadow = false;
            const housing = block(sx, sy - thin, sz, look(spec, '#8b9197', 0.5, 0.3), [0, thin, 0]);
            housing.castShadow = false;
            group.add(face, housing);
            return { object: group };
        }
        const head = Math.min(0.18, sy * 0.25);
        const span = Math.max(Math.min(sx, sz), 0.04);
        group.add(mesh(new THREE.CylinderGeometry(span * 0.45, span * 0.5, 0.03, 20), setMaterial('#4a5057', 0.6), [0, 0.015, 0]),
            mesh(new THREE.CylinderGeometry(0.015, 0.015, Math.max(sy - head, 0.01), 10), setMaterial(METAL, 0.5, 0.4), [0, (sy - head) / 2, 0]));
        const on = componentParam(spec, 'on', context.catalog) !== false;
        const shade = new THREE.MeshStandardMaterial({ color: '#f3ead0', roughness: 0.4, metalness: 0, emissive: new THREE.Color(on ? '#fff1c4' : '#000000'), emissiveIntensity: on ? 1.8 : 0 });
        const bulb = mesh(new THREE.CylinderGeometry(span * 0.3, span * 0.5, head, 20), shade, [0, sy - head / 2, 0]);
        bulb.name = 'lamp_head';
        bulb.userData.on = on;
        group.add(bulb);
        return { object: group };
    },
    shelf(spec, context = {}) {
        if (['cabinet', 'drawers'].includes(componentParam(spec, 'style', context.catalog))) return buildStorage(spec);
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const steel = setMaterial(METAL, 0.5, 0.4);
        const board = look(spec, '#8d8a83');
        const post = Math.min(0.04, sx * 0.1);
        for (const x of [-1, 1]) for (const z of [-1, 1]) group.add(block(post, sy, post, steel, [x * (sx - post) / 2, 0, z * (sz - post) / 2]));
        const levels = Math.max(2, Math.min(6, Math.round(sy / 0.45) + 1));
        for (let k = 0; k < levels; k++) group.add(block(sx, 0.025, sz, board, [0, ((sy - 0.025) * k) / (levels - 1), 0]));
        return { object: group };
    },
    screen(spec) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const metal = setMaterial(METAL, 0.5);
        const panelHeight = sy * 0.62;
        group.add(block(sx * 0.4, 0.04, Math.max(sz, 0.3), metal, [0, 0, 0]), block(0.06, sy - panelHeight, 0.06, metal, [0, 0, 0]),
            block(sx, panelHeight, Math.max(sz * 0.5, 0.02), look(spec, '#2b2f33', 0.6), [0, sy - panelHeight, 0]));
        const panel = new THREE.Mesh(new THREE.PlaneGeometry(sx * 0.94, panelHeight * 0.92), new THREE.MeshBasicMaterial({ color: '#111418' }));
        panel.position.set(0, sy - panelHeight / 2, Math.max(sz * 0.25, 0.01) + 0.002);
        group.add(panel);
        return { object: group, panel };
    },
    machine(spec) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const base = Math.min(0.08, sy * 0.15);
        group.add(block(sx, base, sz, setMaterial('#4a5057', 0.6), [0, 0, 0]), block(sx * 0.92, (sy - base) * 0.7, sz * 0.92, look(spec, '#6f7d86', 0.55, 0.3), [0, base, 0]),
            block(sx * 0.6, (sy - base) * 0.3, sz * 0.6, setMaterial('#8a949b', 0.5, 0.3), [0, base + (sy - base) * 0.7, 0]));
        return { object: group };
    },
    mill(spec) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const paint = setMaterial('#5f7380', 0.5, 0.3);
        const iron = setMaterial('#4a5057', 0.6, 0.4);
        const base = Math.min(0.1, sy * 0.06);
        const armHeight = Math.min(0.16, sy * 0.1);
        const armBottom = sy * 0.84;
        const front = sz / 2 + 0.3 + 0.14;
        const back = -sz * 0.3;
        group.add(block(sx, base, sz, iron, [0, 0, 0]),
            block(sx * 0.7, sy * 0.45 - base, sz * 0.8, paint, [0, base, 0]),
            block(sx * 0.45, armBottom + armHeight - sy * 0.45, sz * 0.45, paint, [0, sy * 0.45, -sz * 0.2]),
            block(sx * 0.4, armHeight, front - back, paint, [0, armBottom, (front + back) / 2]));
        const lamp = block(0.06, 0.06, 0.06, setMaterial('#d9d2b5', 0.4), [sx * 0.35, sy * 0.55, sz * 0.4]);
        lamp.name = 'switch';
        group.add(lamp);
        return { object: group };
    },
    cradle(spec) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        const wood = setMaterial('#a7804f', 0.8);
        const felt = setMaterial('#4c5a4a', 1.0);
        const plate = Math.min(0.02, sy * 0.25);
        group.add(block(sx, plate, sz, wood, [0, 0, 0]));
        for (const x of [-0.32, 0.32]) {
            group.add(block(sx * 0.12, sy - plate, sz * 0.9, wood, [x * sx, plate, 0]),
                block(sx * 0.14, Math.min(0.012, sy * 0.2), sz * 0.92, felt, [x * sx, sy - Math.min(0.012, sy * 0.2), 0]));
        }
        return { object: group };
    },
    tool(spec) {
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        group.add(block(sx * 0.6, sy, sz, look(spec, '#d04a2a', 0.5), [-sx * 0.2, 0, 0]), block(sx * 0.4, sy * 1.6, sz * 1.6, setMaterial(METAL, 0.5), [sx * 0.3, 0, 0]));
        return { object: group };
    },
    obstacle(spec, context = {}) {
        if (['chair', 'stool'].includes(spec.params?.seat_kind)) return buildSeat(spec);
        const [sx, sy, sz] = spec.size;
        const group = new THREE.Group();
        if (spec.params?.style === 'sheet') {
            const slats = Math.max(1, Math.round(sy / 0.09));
            const cloth = look(spec, '#d9d5c8', 0.95);
            for (let k = 0; k < slats; k++) group.add(block(sx, (sy / slats) * 0.86, Math.min(sz, 0.02), cloth, [0, (sy * k) / slats, 0]));
            return { object: group };
        }
        const body = block(sx, sy, sz, look(spec, '#9a9893'));
        const tilt = tiltOf(spec, context);
        if (tilt > 0) {
            // It turns about the middle of its underside, which is the point of the top its position is.
            const pivot = new THREE.Group();
            pivot.rotation.x = tilt;
            group.add(pivot.add(body));
        } else {
            group.add(body);
        }
        return { object: group };
    },
});

/** @var {number} the share of the reflection room (render-passes.js) that lights the surfaces of a floor plan: its own sources light it, so shadows and colours stay its own */
const ROOM_SHARE = 0.28;

/** @var {number} how many lamps and openings of a floor plan throw shadows: the key source first */
const SHADED_POINTS = 2;

/** @var {number} metres around what a shot is about that the key light throws shadows on at most */
const SHADOW_REACH_M = 32;

/**
 * @param {object} layout environmentLayout()
 * @return {?{middle:number[], reach:number}} world x, z of the middle of the subject zones and the metres their shadows need around it, null without one
 */
function subjectFocus(layout) {
    const zones = Array.isArray(layout.zones.subject) ? layout.zones.subject : [];
    if (zones.length === 0) return null;
    const side = (axis, sign) => zones.map((zone) => zone.center[axis] + (sign * zone.size[axis]) / 2);
    const [west, east, north, south] = [Math.min(...side(0, -1)), Math.max(...side(0, 1)), Math.min(...side(1, -1)), Math.max(...side(1, 1))];
    return { middle: [(west + east) / 2, (north + south) / 2], reach: Math.min(SHADOW_REACH_M, Math.hypot(east - west, south - north) / 2 + 8) };
}

/**
 * A light of the instance. One with a target (an environment of a floor plan) shines from its position toward it, and
 * the sun keeps that direction while its shadows are drawn around the subject zones.
 * @param {object} spec light
 * @param {?{middle:number[], reach:number}} focus subjectFocus()
 * @return {THREE.Light}
 */
function buildLight(spec, focus = null) {
    const color = new THREE.Color(spec.color || '#ffffff');
    const intensity = typeof spec.intensity === 'number' ? spec.intensity : 1;
    let light;
    if (spec.kind === 'hemisphere') {
        light = new THREE.HemisphereLight(color, new THREE.Color('#4a4a48'), intensity);
    } else if (spec.kind === 'point') {
        light = new THREE.PointLight(color, intensity, 0, 2);
    } else {
        light = new THREE.DirectionalLight(color, intensity);
        light.castShadow = true;
        light.shadow.mapSize.set(2048, 2048);
        const cam = light.shadow.camera;
        cam.left = -8; cam.right = 8; cam.top = 8; cam.bottom = -8; cam.near = 0.5; cam.far = 40;
        light.shadow.bias = -0.0004;
    }
    if (spec.position) light.position.set(spec.position[0], spec.position[1], spec.position[2]);
    if (light.isDirectionalLight && Array.isArray(spec.target)) {
        const toward = new THREE.Vector3(...spec.position).sub(new THREE.Vector3(...spec.target)).normalize();
        const middle = focus ? focus.middle : [spec.target[0], spec.target[2]];
        const reach = focus ? focus.reach : SHADOW_REACH_M;
        light.target.position.set(middle[0], 0, middle[1]);
        light.position.copy(light.target.position).addScaledVector(toward, reach * 2 + 20);
        Object.assign(light.shadow.camera, { left: -reach, right: reach, top: reach, bottom: -reach, near: 0.5, far: reach * 4 + 40 });
        light.shadow.normalBias = 0.02;
    }
    return light;
}

/**
 * Screen content renderer (render-to-texture of the frozen vehicle model).
 * @param {object} manifest
 * @param {'vehicle_model'|'drawing'} shows
 * @param {number} aspect panel width / height
 * @return {{target:THREE.WebGLRenderTarget, update:function(THREE.WebGLRenderer, number):void, dispose:function():void}}
 */
function screenContent(manifest, shows, aspect) {
    const height = 512;
    const width = Math.max(64, Math.round(height * aspect));
    const target = new THREE.WebGLRenderTarget(width, height, { samples: 4 });
    target.texture.colorSpace = THREE.SRGBColorSpace;
    const scene = new THREE.Scene();
    const built = buildModel(manifest);
    const drawing = shows === 'drawing';
    scene.background = new THREE.Color(drawing ? '#f4f1e8' : '#1d2a36');
    if (drawing) {
        const line = new THREE.MeshBasicMaterial({ color: '#25303a', wireframe: true });
        built.root.traverse((node) => { if (node.isMesh) node.material = line; });
    }
    scene.add(built.root);
    const rider = shows === 'vehicle_fit_model' ? buildScreenFitRider(manifest) : null;
    if (rider) scene.add(rider.root);
    const ground = rider ? new THREE.GridHelper(4,16,'#64758a','#34465b') : null;
    if (ground) { ground.position.y = manifest.vehicle?.ground_y || 0; scene.add(ground); }
    scene.add(new THREE.HemisphereLight('#ffffff', '#334455', 1.2));
    const key = new THREE.DirectionalLight('#ffffff', 1.5);
    key.position.set(2, 4, 3);
    scene.add(key);
    const box = new THREE.Box3().setFromObject(built.root);
    if (rider) box.union(new THREE.Box3().setFromObject(rider.root));
    const centre = box.getCenter(new THREE.Vector3());
    const size = box.getSize(new THREE.Vector3());
    const span = Math.max(size.x, size.y, size.z);
    const camera = drawing
        ? new THREE.OrthographicCamera(-span * 0.6 * aspect, span * 0.6 * aspect, span * 0.6, -span * 0.6, 0.01, 50)
        : new THREE.PerspectiveCamera(30, aspect, 0.05, 50);
    return {
        target,
        update(renderer, t) {
            if (drawing) {
                camera.position.set(centre.x + span * 3, centre.y, centre.z);
            } else {
                const angle = ((40 + (rider ? 0 : (t / 1000) * 24)) * Math.PI) / 180;
                camera.position.set(centre.x + Math.sin(angle) * span * 2.2, centre.y + span * 0.45, centre.z + Math.cos(angle) * span * 2.2);
            }
            camera.lookAt(centre);
            camera.updateMatrixWorld(true);
            const previous = renderer.getRenderTarget();
            renderer.setRenderTarget(target);
            renderer.render(scene, camera);
            renderer.setRenderTarget(previous);
        },
        dispose() {
            target.dispose();
            if (rider) rider.dispose();
            if (ground) { ground.geometry.dispose(); ground.material.dispose(); }
            built.dispose();
        },
    };
}

/**
 * With `props` (the prop catalogue) every component whose type `props.components` lists gets its joints and points
 * (`mechanisms.get(componentId)`: `joints` by name with `set(value)`, `points` by name as objects in the component frame);
 * a jig is then built with its clamp blocks. Without `props` the set is built exactly as before and `mechanisms` is empty.
 * @param {object|null} environment plan.environment (template pins + instance)
 * @param {{model?:object|null, catalog?:object|null, props?:object|null}} options model = Moto3DModel manifest for screens; catalog = the environment catalogue, for param defaults; props = the prop catalogue
 * @return {{root:THREE.Group, components:Map<string, THREE.Object3D>, objects:Map<string, THREE.Object3D>, structure:Map<string, THREE.Group>, mechanisms:Map<string, {joints:Map<string, object>, points:Map<string, THREE.Object3D>}>, lights:THREE.Light[], screens:Array<object>, errors:Array<{code:string, path:string, message:string}>, update:function(THREE.WebGLRenderer, number):void, blankScreen:function(string):boolean, cutaway:function(string[]):string[], dispose:function():void}}
 */
export function buildEnvironment(environment, options = {}) {
    const root = new THREE.Group();
    root.name = 'environment';
    const components = new Map();
    const objects = new Map();
    const mechanisms = new Map();
    const lights = [];
    const screens = [];
    const errors = [];
    const cut = new Map();
    if (!environment) {
        return { root, components, objects, structure: new Map(), mechanisms, lights, screens, errors, update() {}, blankScreen() { return false; }, cutaway() { return []; }, dispose() {} };
    }
    const layout = environmentLayout(environment);
    const propCatalog = options.props || null;
    const context = { planned: layout.planned, openings: layout.openings, catalog: options.catalog || null, mechanical: Boolean(propCatalog), jointed: propCatalog && propCatalog.components ? propCatalog.components : {} };
    root.userData = { template_id: layout.template_id, template_version: layout.template_version, catalog_sha256: layout.catalog_sha256 };
    layout.components.forEach((spec, index) => {
        const builder = COMPONENT_TYPES.includes(spec.type) ? COMPONENT_BUILDERS[spec.type] : null;
        if (!builder) {
            errors.push(problem('environment.component_unsupported', `/environment/instance/components/${index}/type`, `loại thành phần ${JSON.stringify(spec.type)} không có trong thư viện bối cảnh 3D — không dựng ${spec.id}`));
            return;
        }
        const { object, panel = null, follow = {} } = builder(spec, context);
        const moves = spec.type !== 'floor' && spec.type !== 'wall';
        object.name = `${moves ? 'object' : spec.type}:${spec.id}`;
        object.userData = { component_id: spec.id, object_id: spec.id, type: spec.type };
        const mechanism = propCatalog && propCatalog.components ? propCatalog.components[spec.type] : null;
        if (mechanism) {
            const attached = attachComponentMechanism(object, spec, mechanism, follow);
            for (const message of attached.errors) errors.push(problem('environment.mechanism_missing', `/environment/instance/components/${index}`, `${spec.id}: ${message}`));
            mechanisms.set(spec.id, { joints: attached.joints, points: attached.points });
        }
        object.position.set(spec.position[0], spec.position[1], spec.position[2]);
        object.rotation.y = ((spec.heading_deg || 0) * Math.PI) / 180;
        root.add(object);
        components.set(spec.id, object);
        if (moves) objects.set(spec.id, object);
        const shows = spec.type === 'screen' ? componentParam(spec, 'shows', context.catalog) : null;
        if (panel && shows && options.model) {
            const content = screenContent(options.model, shows, panel.geometry.parameters.width / panel.geometry.parameters.height);
            panel.material = new THREE.MeshBasicMaterial({ map: content.target.texture, toneMapped: false });
            screens.push({ id: spec.id, shows, panel, ...content });
        }
    });
    const structure = new Map();
    if (layout.planned) {
        const floor = layout.floor;
        for (const strip of layout.terrain) root.add(buildTerrain(strip));
        for (const part of layout.structure) {
            const built = buildStructure(part);
            structure.set(part.id, built);
            root.add(built);
        }
        // An open place stands on ground that goes on to the horizon; a room with an opening looks out on some.
        if (floor && (layout.structure.length === 0 || layout.openings.length > 0)) root.add(buildBeyond([floor.position[0], floor.position[2]], layout.structure.length === 0 ? floor.params : {}));
        for (const object of components.values()) object.traverse((node) => {
            if (!node.isMesh) return;
            if (node.material.userData.finish) metreUv(node.geometry);
            // The light of a lamp starts inside it.
            if (object.userData.type === 'lamp') node.castShadow = false;
        });
        root.traverse((node) => { if (node.isMesh && node.material.isMeshStandardMaterial) node.material.envMapIntensity = ROOM_SHARE; });
    }
    const focus = layout.planned ? subjectFocus(layout) : null;
    let shaded = 0;
    for (const spec of layout.lights) {
        const light = buildLight(spec, focus);
        if (layout.planned && light.isPointLight && shaded < SHADED_POINTS) {
            // What stands on the floor is seen to stand on it under a lamp and beside a window too.
            shaded += 1;
            light.castShadow = true;
            light.shadow.mapSize.set(1024, 1024);
            light.shadow.bias = -0.002;
            light.shadow.normalBias = 0.03;
            light.shadow.radius = 6;
        }
        lights.push(light);
        root.add(light);
        if (light.isDirectionalLight) root.add(light.target);
    }
    return {
        root,
        components,
        objects,
        structure,
        mechanisms,
        lights,
        screens,
        errors,
        update(renderer, t) {
            for (const screen of screens) screen.update(renderer, t);
        },
        /**
         * Turns off what a screen shows by itself (its rendered model) and leaves its panel the plain background of
         * that content, for an execution that draws the content of that screen (a screen_model surface event).
         * @param {string} id component id
         * @return {boolean} whether the screen had content of its own
         */
        blankScreen(id) {
            const index = screens.findIndex((screen) => screen.id === id);
            if (index < 0) return false;
            const [screen] = screens.splice(index, 1);
            screen.panel.material.dispose();
            screen.panel.material = new THREE.MeshBasicMaterial({ color: screen.shows === 'drawing' ? '#f4f1e8' : '#1d2a36', toneMapped: false });
            screen.dispose();
            return true;
        },
        /**
         * The cutaway of the shot: hides the components named, as the solids of camera-check.js name them (a wall by
         * its id, any other component as `object:<id>`), and shows again every component an earlier call hid. Only
         * the visibility changes; nothing is moved and nothing else of the set is touched.
         * @param {string[]} refs cutawayOf().hidden
         * @return {string[]} the refs hidden now, sorted
         */
        cutaway(refs) {
            for (const [object, visible] of cut) object.visible = visible;
            cut.clear();
            const wanted = new Set(Array.isArray(refs) ? refs : []);
            const hidden = [];
            for (const [id, object] of components) {
                const ref = objects.has(id) ? `object:${id}` : id;
                if (!wanted.has(ref)) continue;
                cut.set(object, object.visible);
                object.visible = false;
                hidden.push(ref);
            }
            return hidden.sort();
        },
        dispose() {
            for (const screen of screens) screen.dispose();
            root.traverse((node) => {
                if (node.isMesh) {
                    node.geometry.dispose();
                    if (node.material && node.material.dispose) node.material.dispose();
                }
            });
        },
    };
}

/** @var {Map<string, {parts:Array<{min:number[], max:number[]}>, bounds:{min:number[], max:number[]}|null}>} */
const GEOMETRY_CACHE = new Map();

/**
 * The geometry of a component of the set as buildEnvironment() builds it: the box of each mesh it draws, in the frame of
 * the component (the frame its size box [-x/2, 0, -z/2]..[x/2, y, z/2] is given in), with the joints of its mechanism at
 * the values given (the joint default without one), and the bounds of those boxes. Lines, points, sprites and see-through
 * meshes (opacity below 0.5) are left out, as the ID pass of render-passes.js draws nothing for them. With `props` (the
 * prop catalogue) the component is built with its mechanism, as the stage builds it (a jig with its clamp blocks). One
 * component at one set of joint values is built once. A component of a floor plan is built with the `layout` it stands in,
 * as the stage builds it: a wall is then the pieces its openings leave.
 * @param {{id?:string, type:string, size:number[], params?:object, heading_deg?:number}} spec a component of environmentLayout()
 * @param {{catalog?:object|null, props?:object|null, joints?:Object<string, number>, layout?:object|null}} options catalog = the environment catalogue (param defaults); joints = values by joint name; layout = environmentLayout() the component is of
 * @return {{parts:Array<{min:number[], max:number[]}>, bounds:{min:number[], max:number[]}|null}} no part for a type without a builder
 */
export function componentGeometry(spec, options = {}) {
    const propCatalog = options.props || null;
    const mechanism = propCatalog && propCatalog.components ? propCatalog.components[spec.type] || null : null;
    const joints = Object.entries(options.joints || {}).filter(([, value]) => Number.isFinite(value)).sort((a, b) => (a[0] < b[0] ? -1 : 1));
    const planned = Boolean(options.layout && options.layout.planned);
    const openings = planned && spec.type === 'wall' ? options.layout.openings.filter((opening) => opening.wall === spec.id) : [];
    const key = JSON.stringify([spec.type, spec.size, spec.params || {}, Boolean(propCatalog), mechanism, options.catalog ? options.catalog.version || null : null, joints, planned, openings.length > 0 ? [spec.heading_deg || 0, openings] : null]);
    if (GEOMETRY_CACHE.has(key)) return GEOMETRY_CACHE.get(key);
    const builder = COMPONENT_TYPES.includes(spec.type) ? COMPONENT_BUILDERS[spec.type] : null;
    if (!builder) {
        const empty = { parts: [], bounds: null };
        GEOMETRY_CACHE.set(key, empty);
        return empty;
    }
    const context = { planned, openings, catalog: options.catalog || null, mechanical: Boolean(propCatalog), jointed: propCatalog && propCatalog.components ? propCatalog.components : {} };
    const { object, follow = {} } = builder(spec, context);
    if (mechanism) {
        const attached = attachComponentMechanism(object, spec, mechanism, follow);
        for (const [name, value] of joints) if (attached.joints.has(name)) attached.joints.get(name).set(value);
    }
    object.updateMatrixWorld(true);
    const parts = [];
    const bounds = new THREE.Box3();
    object.traverse((node) => {
        if (!node.isMesh || !node.geometry || (node.userData && node.userData.mask_region === true)) return;
        const materials = Array.isArray(node.material) ? node.material : [node.material];
        if (materials.some((material) => material && material.transparent && material.opacity < 0.5)) return;
        if (!node.geometry.boundingBox) node.geometry.computeBoundingBox();
        const box = node.geometry.boundingBox.clone().applyMatrix4(node.matrixWorld);
        if (box.isEmpty()) return;
        parts.push({ min: box.min.toArray(), max: box.max.toArray() });
        bounds.union(box);
    });
    object.traverse((node) => {
        if (node.isMesh || node.isLine || node.isPoints) {
            if (node.geometry) node.geometry.dispose();
            for (const material of Array.isArray(node.material) ? node.material : [node.material]) if (material && material.dispose) material.dispose();
        }
    });
    const geometry = { parts, bounds: parts.length ? { min: bounds.min.toArray(), max: bounds.max.toArray() } : null };
    GEOMETRY_CACHE.set(key, geometry);
    return geometry;
}
