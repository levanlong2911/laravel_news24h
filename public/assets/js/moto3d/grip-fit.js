import * as THREE from '../../vendor/three/three.module.js';

/**
 * Hold fits (execution 1.6.0, studio hand convention neutral_fit_v1): how a drawn hand closes on the part of a catalog
 * prop it holds. Pure math, shared by the runtime (character-rig.js places the hand, character-skin.js closes the
 * fingers), the offline fitter (scripts/moto3d/fit-prop-grips.mjs) and the contact gate (check-grip-contact.mjs).
 *
 * A hold names a prop, a point on it (prop-local, unscaled), a grip (hand-rig.js GRIPS), the primitive the fingers close
 * on (`cylinder` of one catalog part, `slab` = the box parts of the prop together, `sphere` of one part) and the axis of
 * that primitive (prop-local; its sign is meaningful for tools: it points to the working end). Its fit is the hand
 * relative to the primitive frame, measured on the real neutral GLBs: `rotation` (quaternion F, the convention hand bone
 * in the hold frame at roll 0), `pocket_per_height` (the hold point in the hand bone frame, in units of the height) and
 * `fingers` (joint angles of the grip for this size, hand-rig.js layout). The hold frame: x = the axis; y = the slab
 * normal, the outward sphere direction, or a fixed perpendicular of a cylinder; z = x × y; origin = the hold point
 * (projected on the axis of a cylinder). The roll about x (cylinder, sphere) or the half-turn about z (slab, symmetric
 * cylinder) is not fitted: the runtime picks the one closest to the canonical held-hand orientation of the body, so the
 * hand keeps a fixed relation to the prop while it is held and turns with it.
 */

/** @var {string} the hold-fit convention of execution 1.6.0 */
export const GRIP_FIT_VERSION = 'neutral-fit-v1';

/** @var {string[]} primitives a hold may close on */
export const HOLD_SHAPES = Object.freeze(['cylinder', 'slab', 'sphere']);

/** @var {Object<string, string[]>} the digits (and the palm of a flat hand) that must touch the primitive, by grip */
export const HOLD_CONTACT_DIGITS = Object.freeze({
    power: ['thumb', 'index', 'middle', 'ring', 'little'], cylinder: ['thumb', 'index', 'middle', 'ring', 'little'], hook: ['index', 'middle', 'ring'],
    pen: ['thumb', 'index', 'middle'], pinch: ['thumb', 'index'], key: ['thumb', 'index'], flat: ['palm', 'index', 'middle', 'ring'],
});

/**
 * @var {{contact_max_m:number, contact_min_m:number, penetration_min_m:number}} the contact gate of a held hand: the
 * closest deformed vertex of every required digit lies between 1.5 mm inside and 2 mm outside the primitive surface, and
 * no vertex of the hand is more than 1.5 mm inside it (unsigned skin thickness of a low-poly mesh, not a soft-body model)
 */
export const HOLD_GATE = Object.freeze({ contact_max_m: 0.002, contact_min_m: -0.0015, penetration_min_m: -0.0015 });

const DEG = Math.PI / 180;

const AXES = { x: [1, 0, 0], y: [0, 1, 0], z: [0, 0, 1] };

/**
 * @param {object} part a catalog part
 * @return {THREE.Quaternion}
 */
function partRotation(part) {
    const r = part.rotation_deg || [0, 0, 0];
    return new THREE.Quaternion().setFromEuler(new THREE.Euler(r[0] * DEG, r[1] * DEG, r[2] * DEG, 'XYZ'));
}

/**
 * The primitive a hold closes on, in prop-local coordinates of the prop at `scale`.
 * @param {object} definition the catalog prop
 * @param {{position:number[], shape:string, part?:string|null, axis:number[]}} hold
 * @param {number} scale
 * @return {{shape:string, centre:number[], axis:number[], radius?:number, half_length?:number, normal?:number[], half?:number[], point:number[]}}
 * @throws {Error} when the named part is missing or has another shape
 */
export function holdPrimitive(definition, hold, scale = 1) {
    if (!HOLD_SHAPES.includes(hold.shape)) throw new Error(`unknown hold shape: ${hold.shape}`);
    const point = new THREE.Vector3().fromArray(hold.position).multiplyScalar(scale);
    const wanted = new THREE.Vector3().fromArray(hold.axis).normalize();
    if (hold.shape === 'slab') {
        const boxes = (definition.parts || []).filter((part) => part.shape === 'box' && (!hold.part || part.name === hold.part));
        if (!boxes.length) throw new Error(`${definition.title_vi || 'prop'}: no box part for a slab hold`);
        const box = new THREE.Box3();
        for (const part of boxes) {
            const size = new THREE.Vector3().fromArray(part.size).multiplyScalar(scale * 0.5);
            const centre = new THREE.Vector3().fromArray(part.position).multiplyScalar(scale);
            const rotation = partRotation(part);
            for (const sx of [-1, 1]) for (const sy of [-1, 1]) for (const sz of [-1, 1]) {
                box.expandByPoint(new THREE.Vector3(sx * size.x, sy * size.y, sz * size.z).applyQuaternion(rotation).add(centre));
            }
        }
        const half = box.getSize(new THREE.Vector3()).multiplyScalar(0.5).toArray();
        const thin = half.indexOf(Math.min(...half));
        // A pinch closes across the thinnest side; a flat hand lies on the face the hold names.
        let normal = [0, 0, 0];
        normal[thin] = 1;
        if (Array.isArray(hold.normal)) normal = new THREE.Vector3().fromArray(hold.normal).normalize().toArray();
        return { shape: 'slab', centre: box.getCenter(new THREE.Vector3()).toArray(), half, normal, axis: wanted.toArray(), point: point.toArray() };
    }
    const part = (definition.parts || []).find((row) => row.name === hold.part);
    if (!part) throw new Error(`hold part ${hold.part} is missing`);
    const centre = new THREE.Vector3().fromArray(part.position).multiplyScalar(scale);
    if (hold.shape === 'sphere') {
        if (part.shape !== 'sphere') throw new Error(`hold part ${hold.part} is not a sphere`);
        return { shape: 'sphere', centre: centre.toArray(), radius: part.radius * scale, axis: wanted.toArray(), point: point.toArray() };
    }
    if (part.shape !== 'cylinder') throw new Error(`hold part ${hold.part} is not a cylinder`);
    const axis = new THREE.Vector3().fromArray(AXES[part.axis]).applyQuaternion(partRotation(part)).normalize();
    if (axis.dot(wanted) < 0) axis.negate();
    const along = point.clone().sub(centre).dot(axis);
    return { shape: 'cylinder', centre: centre.toArray(), axis: axis.toArray(), radius: part.radius * scale, half_length: part.length * scale * 0.5,
        point: centre.clone().addScaledVector(axis, along).toArray() };
}

/**
 * Signed distance from a point to the surface of a primitive (negative inside), both in the same frame.
 * @param {object} primitive holdPrimitive()
 * @param {THREE.Vector3} p
 * @return {number}
 */
export function signedDistance(primitive, p) {
    const c = new THREE.Vector3().fromArray(primitive.centre);
    if (primitive.shape === 'sphere') return p.distanceTo(c) - primitive.radius;
    if (primitive.shape === 'cylinder') {
        const axis = new THREE.Vector3().fromArray(primitive.axis);
        const d = p.clone().sub(c);
        const along = d.dot(axis);
        const radial = d.addScaledVector(axis, -along).length() - primitive.radius;
        const axial = Math.abs(along) - primitive.half_length;
        if (axial <= 0) return radial <= 0 ? Math.max(radial, axial) : radial;
        return radial <= 0 ? axial : Math.hypot(radial, axial);
    }
    const q = [Math.abs(p.x - c.x) - primitive.half[0], Math.abs(p.y - c.y) - primitive.half[1], Math.abs(p.z - c.z) - primitive.half[2]];
    const outside = Math.hypot(Math.max(q[0], 0), Math.max(q[1], 0), Math.max(q[2], 0));
    return outside + Math.min(Math.max(q[0], q[1], q[2]), 0);
}

/**
 * The hold frame in prop-local coordinates (see the file comment).
 * @param {object} primitive holdPrimitive()
 * @return {THREE.Matrix4}
 */
export function holdFrame(primitive) {
    let x = new THREE.Vector3().fromArray(primitive.axis).normalize();
    let y;
    if (primitive.shape === 'slab') {
        y = new THREE.Vector3().fromArray(primitive.normal);
    } else if (primitive.shape === 'sphere') {
        // A hand on a sphere turns freely about the surface normal: x is the outward normal, y the hold axis across it.
        y = x;
        x = new THREE.Vector3().fromArray(primitive.point).sub(new THREE.Vector3().fromArray(primitive.centre)).normalize();
    } else {
        const up = Math.abs(x.y) < 0.9 ? new THREE.Vector3(0, 1, 0) : new THREE.Vector3(0, 0, 1);
        y = up.addScaledVector(x, -up.dot(x));
    }
    y.addScaledVector(x, -y.dot(x)).normalize();
    const z = new THREE.Vector3().crossVectors(x, y).normalize();
    return new THREE.Matrix4().makeBasis(x, y, z).setPosition(new THREE.Vector3().fromArray(primitive.point));
}

/**
 * The world rotation of the convention hand bone holding a hold: G · R(free) · F, the free roll (cylinder, sphere) or
 * half-turn (slab, symmetric cylinder) chosen closest to `canonical`.
 * @param {THREE.Quaternion} frame world rotation of the hold frame
 * @param {{shape:string, symmetric?:boolean}} hold
 * @param {THREE.Quaternion} fit F
 * @param {THREE.Quaternion} canonical world rotation of the canonical held hand
 * @return {THREE.Quaternion}
 */
export function heldHandRotation(frame, hold, fit, canonical) {
    const variants = [frame.clone()];
    if (hold.shape === 'slab' || hold.symmetric) variants.push(frame.clone().multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 0, 1), Math.PI)));
    const c = new THREE.Matrix4().makeRotationFromQuaternion(canonical);
    const f = new THREE.Matrix4().makeRotationFromQuaternion(fit);
    let best = null;
    let bestScore = -Infinity;
    for (const g of variants) {
        let roll = 0;
        if (hold.shape !== 'slab') {
            // maximise trace(C^T · G · Rx(roll) · F) = n00 + (n11 + n22) cos + (n12 - n21) sin, with N = F · C^T · G
            const n = f.clone().multiply(c.clone().transpose()).multiply(new THREE.Matrix4().makeRotationFromQuaternion(g)).elements;
            const at = (row, col) => n[col * 4 + row];
            roll = Math.atan2(at(1, 2) - at(2, 1), at(1, 1) + at(2, 2));
        }
        const rotation = g.clone().multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), roll)).multiply(fit);
        const score = Math.abs(rotation.dot(canonical));
        if (score > bestScore + 1e-12) {
            best = rotation;
            bestScore = score;
        }
    }
    return best.normalize();
}

/**
 * The joint angles a hold closes its hand with (a hand-rig.js profile for one grip name), or null without a fit.
 * @param {object|null} hold execution hand_actions[].hold
 * @param {string} side 'hand_l'|'hand_r'
 * @return {Object<string, object>|null}
 */
export function holdProfile(hold, side) {
    const fit = hold?.fit?.[side] || hold?.fit;
    return fit && fit.fingers ? { [hold.grip]: fit.fingers } : null;
}
