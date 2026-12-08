/**
 * Contact gate of fitted holds (execution 1.6.0) on a capture input: for every hand action that holds a catalog prop at
 * a fitted hold, every output frame while the hold is fully on (plus its first and last such instant) is evaluated with
 * the production stateAt and applySkinState on the pinned GLB, and the deformed hand mesh is measured against the hold
 * primitive in the prop's world frame (grip-fit.js): each required digit's closest vertex must lie within HOLD_GATE of
 * the surface and no hand vertex may sink deeper than HOLD_GATE.penetration_min_m. While the held prop is attached to a
 * hand of the person (the plan's attachments) the logical hand must be on the hold point: a frame where it is more than
 * 2 mm off, or where the hold is not fully on, is a failure, never a skipped sample. Outside that span (the hand still
 * reaching, the grip blending) a frame is measured only when the hand is on the point. Every held hand action must have
 * at least MIN_SAMPLES measured samples, or it fails as unmeasured. No HTTP, no database.
 *
 *   node scripts/moto3d/check-grip-contact.mjs <export folder holding input.json> [--require]
 * Writes grip-contact.json beside input.json; with --require the exit code is 1 when any sample fails.
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { pathToFileURL } from 'node:url';
import { register } from 'node:module';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { stateAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';
import { HOLD_CONTACT_DIGITS, HOLD_GATE, heldSpans, holdPrimitive, signedDistance } from '../../public/assets/js/moto3d/grip-fit.js';
import { handDigitVertices } from './hand-digits.mjs';
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, applySkinState, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('The contact gate only reads local files.'); };

const folder = pathToFileURL(resolve(process.argv[2] || '.') + sep);
const input = JSON.parse(readFileSync(new URL('input.json', folder)));
const require = process.argv.includes('--require');
// --only=S01,S02 measures those scenes; --dump keeps every sample in the report (diagnosis).
const only = process.argv.find((arg) => arg.startsWith('--only='))?.slice(7).split(',') || null;
const dump = process.argv.includes('--dump');
const samplesOut = [];
/** @var {number} the fewest measured samples a held hand action may have */
const MIN_SAMPLES = 6;
const templates = new Map();
const rows = [];
const failures = [];
let holds = 0;

for (const shot of input.shots) {
    if (only && !only.includes(shot.shot_id)) continue;
    const execution = shot.execution;
    const actions = (execution?.hand_actions || []).filter((row) => row.hold);
    if (!actions.length) continue;
    const fps = shot.plan.output.fps;
    for (const action of actions) {
        holds++;
        const binding = shot.assets.bindings.find((row) => row.applies_to.includes(`character:${action.actor}`));
        const record = shot.assets.assets.find((row) => row.id === binding.asset);
        if (!templates.has(record.id)) {
            const gltf = await readGlb(readFileSync(new URL(`../../public/assets/moto3d/assets/${record.path}`, import.meta.url)), { decodeImages: false });
            templates.set(record.id, skinTemplate(gltf.scene, record));
        }
        const skin = createCharacterSkin(templates.get(record.id), { id: action.actor });
        const group = handDigitVertices(skin, record, action.hand);
        const resource = execution.resources.find((row) => row.id === action.hold.resource);
        const primitive = holdPrimitive(input.props.props[action.hold.prop_id], action.hold, Number(resource.scale) || 1);
        const digits = HOLD_CONTACT_DIGITS[action.hold.grip];
        // Fully on: after the grip has blended in, before the action ends.
        const from = action.start_ms + (action.blend_ms || 0);
        const until = action.end_ms;
        const times = new Set([from, until]);
        for (let frame = Math.ceil(from * fps / 1000); frame * 1000 / fps <= until; frame++) times.add(frame * 1000 / fps);
        // Spans in which the prop hangs on a hand of this person: there the hand must hold it.
        const held = heldSpans(shot.plan.attachments, action.hold.resource, action.actor);
        const required = (t) => held.some((span) => t >= span.from && t < span.until);
        for (const span of held) {
            for (const t of [span.from, Math.min(span.until, until)]) if (t >= from && t <= until) times.add(t);
        }
        const summary = { shot: shot.shot_id, action: action.id, asset: record.id, hand: action.hand, hold: `${action.hold.prop_id}.${action.hold.name}`, grip: action.hold.grip,
            samples: 0, failed: 0, required: 0, separated: 0, reaching: 0, farthest_contact_mm: -Infinity, nearest_contact_mm: Infinity, deepest_mm: Infinity };
        const fail = (t, reason, extra = {}) => {
            summary.failed++;
            if (failures.length < 60) failures.push({ shot: shot.shot_id, action: action.id, t_ms: Math.round(t * 1000) / 1000, reason, ...extra });
        };
        try {
            for (const t of [...times].sort((a, b) => a - b)) {
                const state = stateAt(t, shot.model, shot.plan, execution, { props: input.props });
                const hand = state.execution?.hands?.[`${action.actor}.${action.hand}`];
                const must = required(t);
                if (must) summary.required++;
                if (!hand?.hold || hand.hold_weight < 1 - 1e-9) {
                    if (must) fail(t, 'hold_not_on', { hold_weight: hand?.hold_weight ?? 0 });
                    continue;
                }
                const holdPoint = new THREE.Vector3().fromArray(primitive.point).applyMatrix4(new THREE.Matrix4().fromArray(state.tools[action.hold.resource.slice(5)].world));
                const off = holdPoint.distanceTo(new THREE.Vector3(...state.characters[action.actor].effectors[action.hand]));
                if (off > 0.002) {
                    // A hand still reaching may pre-shape; a hand that should hold the prop must be on its hold point.
                    if (must) { summary.separated++; fail(t, 'separated', { off_mm: Math.round(off * 1e4) / 10 }); } else summary.reaching++;
                    continue;
                }
                applySkinState(skin, state.characters[action.actor], state);
                skin.root.updateMatrixWorld(true);
                const toProp = new THREE.Matrix4().fromArray(state.tools[action.hold.resource.slice(5)].world).invert();
                const v = new THREE.Vector3();
                const distance = (vertex) => signedDistance(primitive, group.mesh.getVertexPosition(vertex, v).applyMatrix4(group.mesh.matrixWorld).applyMatrix4(toProp));
                let deepest = Infinity;
                for (let vertex = 0; vertex < group.count; vertex++) deepest = Math.min(deepest, distance(vertex));
                const contacts = Object.fromEntries(digits.map((digit) => [digit, Math.min(...group.lists[digit].map(distance))]));
                const bad = deepest < HOLD_GATE.penetration_min_m || Object.values(contacts).some((d) => d > HOLD_GATE.contact_max_m || d < HOLD_GATE.contact_min_m);
                summary.samples++;
                if (dump) samplesOut.push({ shot: shot.shot_id, action: action.id, t_ms: Math.round(t), deepest_mm: Math.round(deepest * 1e4) / 10, contacts_mm: Object.fromEntries(Object.entries(contacts).map(([k, d]) => [k, Math.round(d * 1e4) / 10])), bad });
                summary.deepest_mm = Math.min(summary.deepest_mm, deepest * 1000);
                for (const d of Object.values(contacts)) {
                    summary.farthest_contact_mm = Math.max(summary.farthest_contact_mm, d * 1000);
                    summary.nearest_contact_mm = Math.min(summary.nearest_contact_mm, d * 1000);
                }
                if (bad) fail(t, 'contact', { deepest_mm: deepest * 1000, contacts_mm: Object.fromEntries(Object.entries(contacts).map(([k, d]) => [k, Math.round(d * 1e6) / 1000])) });
            }
        } finally { disposeSkin(skin); }
        summary.unmeasured = summary.samples < MIN_SAMPLES;
        if (summary.unmeasured && failures.length < 60) failures.push({ shot: shot.shot_id, action: action.id, reason: 'unmeasured', samples: summary.samples, min: MIN_SAMPLES });
        rows.push(summary);
    }
}
const samples = rows.reduce((sum, row) => sum + row.samples, 0);
const failed = rows.reduce((sum, row) => sum + row.failed, 0);
const unmeasured = rows.filter((row) => row.unmeasured).length;
const separated = rows.reduce((sum, row) => sum + row.separated, 0);
const required = rows.reduce((sum, row) => sum + row.required, 0);
const report = {
    scope: 'Closest deformed vertex of each required digit to the hold primitive, and the deepest hand vertex inside it, on the pinned GLB, every frame a fitted hold is fully on. Unsigned skin of a low-poly mesh; not a soft-body or friction model.',
    gate: { contact_max_mm: HOLD_GATE.contact_max_m * 1000, contact_min_mm: HOLD_GATE.contact_min_m * 1000, penetration_min_mm: HOLD_GATE.penetration_min_m * 1000, digits: HOLD_CONTACT_DIGITS },
    min_samples_per_action: MIN_SAMPLES,
    ok: holds > 0 && failed === 0 && unmeasured === 0, holds, samples, failed, unmeasured, required_frames: required, separated, rows, failures, ...(dump ? { samples_dump: samplesOut } : {}),
};
writeFileSync(new URL(only ? 'grip-contact-only.json' : 'grip-contact.json', folder), `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify({ ok: report.ok, holds, samples, failed, unmeasured, required_frames: required, separated, worst: rows.map((row) => `${row.shot} ${row.hand} ${row.hold}: ${row.samples} samples, contact ${row.nearest_contact_mm.toFixed(2)}..${row.farthest_contact_mm.toFixed(2)} mm, deepest ${row.deepest_mm.toFixed(2)} mm, failed ${row.failed}`) }, null, 1));
process.exitCode = require && !report.ok ? 1 : 0;
