/**
 * Fits every hold of scripts/moto3d/prop-holds.source.json on the real neutral GLB hands (character.neutral_male_v2 and
 * character.neutral_female_v2 at 1.75 m, both hands) through the runtime path: solveCharacter with the hold
 * (character-rig.js, grip-fit.js), skinPose with the fitted finger angles, the skin's CCD, then the deformed hand mesh
 * measured against the hold primitive (grip-fit.js signedDistance). Bounded coordinate descent from an analytic start;
 * nothing random, no HTTP, no database. Writes resources/ai/moto/3d/Moto3DPropHolds-<version>.json (default 1.1.0); a
 * released file is never rewritten with other content (release a new version). Since 1.1.0 every hold carries its
 * canonical point: the declared point projected on the axis of a cylinder hold (grip-fit.js holdPrimitive().point), the
 * one the compiler, the fitter, the runtime and the contact gate all use.
 *
 *   node scripts/moto3d/fit-prop-grips.mjs [--version=1.1.0] [--props=1.0.0] [--only=prop_id,...]
 *
 * --props names the release of Moto3DPropCatalog the props are read from; --only fits the props it lists and keeps the
 * others of the file being written as they are (a new file then holds only the listed ones). Moto3DPropHolds-1.2.0.json
 * holds the writing tools of the film: --version=1.2.0 --props=1.2.0 --only=pencil,pen,paint_pen,charcoal_stick
 */
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { register } from 'node:module';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { characterDimensions, poseTargets, rootMatrix, solveCharacter, canonicalHeldHand } from '../../public/assets/js/moto3d/character-rig.js';
import { GRIP_POSES, palmMatrix } from '../../public/assets/js/moto3d/hand-rig.js';
import { handDigitVertices } from './hand-digits.mjs';
import { GRIP_FIT_VERSION, HOLD_CONTACT_DIGITS, HOLD_GATE, holdPrimitive, holdFrame, signedDistance } from '../../public/assets/js/moto3d/grip-fit.js';
register(`data:text/javascript,${encodeURIComponent(`
    let three;
    export function initialize(data) { three = data.three; }
    export async function resolve(name, context, next) {
        return name === 'three' ? { url: three, shortCircuit: true } : next(name, context);
    }
`)}`, { parentURL: import.meta.url, data: { three: new URL('../../public/assets/vendor/three/three.module.js', import.meta.url).href } });
const { readGlb } = await import('../../public/assets/js/moto3d/asset-loader.js');
const { skinTemplate, createCharacterSkin, skinPose, applySkinPose, skinJoints, disposeSkin } = await import('../../public/assets/js/moto3d/character-skin.js');
globalThis.fetch = () => { throw new Error('The grip fit only reads local files.'); };

const base = new URL('../../', import.meta.url);
const read = (path) => readFileSync(new URL(path, base));
const sha = (bytes) => `sha256:${createHash('sha256').update(bytes).digest('hex')}`;
const source = JSON.parse(read('scripts/moto3d/prop-holds.source.json'));
const propsVersion = process.argv.find((arg) => arg.startsWith('--props='))?.slice(8) || '1.0.0';
const propCatalogBytes = read(`resources/ai/moto/3d/Moto3DPropCatalog-${propsVersion}.json`);
const props = JSON.parse(propCatalogBytes).props;
const assets = JSON.parse(read('resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json')).assets;
const ASSETS = ['character.neutral_male_v2', 'character.neutral_female_v2'];
const HEIGHT = 1.75;
const MM = 0.001;
const GATE = HOLD_GATE;
const CONTACT = HOLD_CONTACT_DIGITS;
const only = process.argv.find((arg) => arg.startsWith('--only='))?.slice(7).split(',') || null;
const dims = characterDimensions(HEIGHT);
const root = rootMatrix([0, 0, 0], 0);
const standing = poseTargets('stand', dims, root);

// The real hands: vertex lists of each digit and of the palm, by skin weight.
const skins = [];
for (const id of ASSETS) {
    const record = assets.find((row) => row.id === id);
    const gltf = await readGlb(read(`public/assets/moto3d/assets/${record.path}`), { decodeImages: false });
    const skin = createCharacterSkin(skinTemplate(gltf.scene, record), { id: 'CH01', height_m: HEIGHT });
    const groups = { hand_l: handDigitVertices(skin, record, 'hand_l'), hand_r: handDigitVertices(skin, record, 'hand_r') };
    skins.push({ record, skin, groups });
}

const quatOf = (v) => {
    const angle = Math.hypot(v[0], v[1], v[2]);
    return angle < 1e-12 ? new THREE.Quaternion() : new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(v[0] / angle, v[1] / angle, v[2] / angle), angle);
};
const clampAngles = (row, finger) => finger === 'thumb' ? row.map((v, i) => Math.max([-10, -45, -90, -10, -10][i], Math.min([95, 95, 90, 80, 90][i], v)))
    : [row[0], Math.max(-10, Math.min(95, row[1])), Math.max(0, Math.min(110, row[2])), Math.max(0, Math.min(85, row[3]))];

/** The hand-bone-frame axes and point of the analytic start of a hold. */
function startOf(hold, primitive, hand) {
    const sign = hand === 'hand_l' ? 1 : -1;
    const palm = palmMatrix(hand, dims);
    const palmOrigin = new THREE.Vector3().setFromMatrixPosition(palm);
    const palmNormal = new THREE.Vector3(-sign, 0, 0);
    const fingers = new THREE.Vector3(0, -1, 0);
    const thumb = new THREE.Vector3(0, 0, 1);
    // Tips of the base grip on the first real hand, in the hand bone frame.
    const pose = { ...solveCharacter({ dims, root, targets: standing }), position: [0, 0, 0], heading_deg: 0, height_m: HEIGHT };
    const one = skins[0];
    applySkinPose(one.skin, skinPose(one.skin, pose, { [hand]: { grip: hold.grip, weight: 1, from: 'relaxed' } }));
    one.skin.ik.solve(pose);
    const tips = skinJoints(one.skin).tips;
    const inverse = new THREE.Matrix4().fromArray(pose.bones[hand]).invert();
    const tip = (digit) => new THREE.Vector3(...tips[`${hand}_${digit}`]).applyMatrix4(inverse);
    const size = primitive.radius ?? Math.min(...(primitive.half || [0.01]));
    let x;
    let y;
    let point;
    if (hold.grip === 'flat') {
        point = palmOrigin.clone().addScaledVector(palmNormal, 0.004);
        if (primitive.shape === 'sphere') { x = palmNormal.clone().negate(); y = fingers.clone(); } else { x = fingers.clone(); y = palmNormal.clone().negate(); }
    } else if (hold.grip === 'pen') {
        point = tip('thumb').add(tip('index')).multiplyScalar(0.5);
        x = fingers.clone().multiplyScalar(0.8).addScaledVector(palmNormal, 0.45).addScaledVector(thumb, -0.3).normalize();
        y = palmNormal.clone();
    } else if (hold.grip === 'pinch' || hold.grip === 'key') {
        point = tip('thumb').add(tip('index')).multiplyScalar(0.5);
        const closing = tip('index').sub(tip('thumb')).normalize();
        if (primitive.shape === 'slab') { y = closing; x = new THREE.Vector3().crossVectors(closing, fingers.clone().negate()).normalize(); } else { y = closing; x = new THREE.Vector3().crossVectors(closing, fingers).normalize(); }
    } else {
        const reach = hold.grip === 'hook' ? 0.045 : 0.012;
        point = palmOrigin.clone().addScaledVector(palmNormal, size + 0.012).addScaledVector(fingers, reach);
        x = thumb.clone();
        y = palmNormal.clone();
    }
    y.addScaledVector(x, -y.dot(x)).normalize();
    const z = new THREE.Vector3().crossVectors(x, y).normalize();
    const q0 = new THREE.Quaternion().setFromRotationMatrix(new THREE.Matrix4().makeBasis(x, y, z));
    const angles = GRIP_POSES[hold.grip];
    return { q0, p0: point.toArray(), thumb: angles.thumb.slice() };
}

/** The runtime pose of one candidate and its contact measures on every real hand. */
function measure(hold, primitive, frameLocal, hand, params) {
    const q = params.q0.clone().multiply(quatOf(params.rot));
    const fit = q.clone().invert();
    const canonical = canonicalHeldHand(hand);
    const target = [hand === 'hand_l' ? 0.17 : -0.17, 1.05, 0.33];
    const frame = new THREE.Matrix4().compose(new THREE.Vector3(...target), canonical.clone().multiply(q), new THREE.Vector3(1, 1, 1));
    const propWorld = frame.clone().multiply(frameLocal.clone().invert());
    const toProp = propWorld.clone().invert();
    const fingers = { thumb: clampAngles(params.thumb, 'thumb') };
    ['index', 'middle', 'ring', 'little'].forEach((digit, i) => {
        const b = GRIP_POSES[hold.grip][digit];
        fingers[digit] = clampAngles([b[0], b[1] + params.flex[i], b[2] + 0.8 * params.flex[i], b[3] + 0.5 * params.flex[i]], digit);
    });
    const solved = solveCharacter({ dims, root, targets: { ...standing, [hand]: target } }, { pockets: { [hand]: { grip: hold.grip,
        hold: { frame: frame.toArray(), shape: primitive.shape, symmetric: Boolean(hold.symmetric), fit: { rotation: fit.toArray(), pocket_per_height: params.p.map((v) => v / HEIGHT) }, weight: 1 } } } });
    const pose = { ...solved, position: [0, 0, 0], heading_deg: 0, height_m: HEIGHT };
    const rows = [];
    for (const one of skins) {
        applySkinPose(one.skin, skinPose(one.skin, pose, { [hand]: { grip: hold.grip, weight: 1, from: 'relaxed', profile: { [hold.grip]: fingers } } }));
        one.skin.ik.solve(pose);
        one.skin.root.updateMatrixWorld(true);
        const group = one.groups[hand];
        const v = new THREE.Vector3();
        const distance = (vertex) => signedDistance(primitive, group.mesh.getVertexPosition(vertex, v).applyMatrix4(group.mesh.matrixWorld).applyMatrix4(toProp));
        let lowest = Infinity;
        for (let vertex = 0; vertex < group.count; vertex++) lowest = Math.min(lowest, distance(vertex));
        const digits = {};
        for (const digit of CONTACT[hold.grip]) digits[digit] = Math.min(...group.lists[digit].map(distance));
        rows.push({ asset: one.record.id, lowest_m: lowest, contacts_m: digits, drift_m: solved.palms?.[hand]?.drift_m ?? null });
    }
    return { rows, fingers, fit, pocket_per_height: params.p.map((v) => v / HEIGHT) };
}

function cost(result, params, start) {
    let sum = 0;
    for (const row of result.rows) {
        for (const d of Object.values(row.contacts_m)) {
            if (d > 0.8 * MM) sum += ((d - 0.8 * MM) / MM) ** 2;
            if (d < -0.5 * MM) sum += 4 * ((d + 0.5 * MM) / (0.5 * MM)) ** 2;
        }
        if (row.lowest_m < -1.2 * MM) sum += 6 * ((row.lowest_m + 1.2 * MM) / (0.5 * MM)) ** 2;
    }
    sum += 0.02 * (Math.hypot(...params.rot) / (10 * Math.PI / 180)) ** 2;
    sum += 0.02 * (Math.hypot(params.p[0] - start.p0[0], params.p[1] - start.p0[1], params.p[2] - start.p0[2]) / (5 * MM)) ** 2;
    return sum;
}

/** Bounded coordinate descent of one start; returns the best parameters and their cost. */
function descend(hold, primitive, frameLocal, hand, params, start) {
    let best = cost(measure(hold, primitive, frameLocal, hand, params), params, start);
    const deg = Math.PI / 180;
    const levels = [[12 * deg, 8 * MM, 16, 12], [6 * deg, 4 * MM, 8, 6], [3 * deg, 2 * MM, 4, 3], [1.5 * deg, 1 * MM, 2, 1.5], [0.7 * deg, 0.5 * MM, 1, 0.7], [0.35 * deg, 0.25 * MM, 0.5, 0.35]];
    for (const [rotStep, pStep, flexStep, thumbStep] of levels) {
        for (let round = 0; round < 8; round++) {
            let improved = false;
            for (const [key, count, step] of [['p', 3, pStep], ['rot', 3, rotStep], ['flex', 4, flexStep], ['thumb', 5, thumbStep]]) {
                for (let i = 0; i < count; i++) {
                    for (const direction of [1, -1]) {
                        const trial = { ...params, [key]: params[key].slice() };
                        trial[key][i] += direction * step;
                        if (key === 'flex') trial[key][i] = Math.max(-25, Math.min(60, trial[key][i]));
                        const value = cost(measure(hold, primitive, frameLocal, hand, trial), trial, start);
                        if (value < best - 1e-12) { best = value; params = trial; improved = true; break; }
                    }
                }
            }
            if (!improved) break;
        }
    }
    return { params, best };
}

/** The parameters of a right-hand fit mirrored to the left hand (the hand bone frames mirror about their X = 0 plane). */
function mirrored(params) {
    const m = new THREE.Matrix4().makeScale(-1, 1, 1);
    const q = new THREE.Matrix4().makeRotationFromQuaternion(params.q0.clone().multiply(quatOf(params.rot)));
    const left = m.clone().multiply(q).multiply(new THREE.Matrix4().makeScale(1, 1, -1));
    return { q0: new THREE.Quaternion().setFromRotationMatrix(left), rot: [0, 0, 0], p: [-params.p[0], params.p[1], params.p[2]], thumb: params.thumb.slice(), flex: params.flex.slice() };
}

function fitHold(hold, primitive, frameLocal, hand, right = null) {
    const start = startOf(hold, primitive, hand);
    const starts = [{ q0: start.q0, rot: [0, 0, 0], p: start.p0.slice(), thumb: start.thumb.slice(), flex: [0, 0, 0, 0] }];
    if (right) starts.push(mirrored(right.params));
    let chosen = null;
    for (const params of starts) {
        const found = descend(hold, primitive, frameLocal, hand, params, { ...start, p0: params.p.slice() });
        if (!chosen || found.best < chosen.best - 1e-12) chosen = found;
    }
    const params = chosen.params;
    const best = chosen.best;
    const result = measure(hold, primitive, frameLocal, hand, params);
    const ok = result.rows.every((row) => row.lowest_m >= GATE.penetration_min_m && Object.values(row.contacts_m).every((d) => d <= GATE.contact_max_m && d >= GATE.contact_min_m));
    const round = (v) => Math.round(v * 1e6) / 1e6;
    return {
        rotation: result.fit.toArray().map((v) => Math.round(v * 1e9) / 1e9), pocket_per_height: result.pocket_per_height.map((v) => Math.round(v * 1e9) / 1e9),
        fingers: Object.fromEntries(Object.entries(result.fingers).map(([digit, row]) => [digit, row.map((v) => Math.round(v * 1000) / 1000)])),
        params, residual: { cost: round(best), gate_ok: ok, rows: result.rows.map((row) => ({ asset: row.asset, lowest_mm: round(row.lowest_m * 1000), contacts_mm: Object.fromEntries(Object.entries(row.contacts_m).map(([k, d]) => [k, round(d * 1000)])) })) },
    };
}

const version = process.argv.find((arg) => arg.startsWith('--version='))?.slice(10) || '1.1.0';
const outFile = new URL(`resources/ai/moto/3d/Moto3DPropHolds-${version}.json`, base);
const previous = existsSync(outFile) ? JSON.parse(readFileSync(outFile)) : null;
const out = {
    format: 'moto3d-prop-holds', version, convention: GRIP_FIT_VERSION, description: source.description,
    fitted_on: { assets: ASSETS.map((id) => ({ id, sha256: assets.find((row) => row.id === id).sha256 })), height_m: HEIGHT, prop_catalog_sha256: sha(propCatalogBytes),
        method: 'Runtime path (solveCharacter hold placement, skinPose fingers, skin CCD) on both GLBs; coordinate descent from an analytic start; contacts are the closest deformed vertices of each required digit to the hold primitive.' },
    gate: { contact_max_mm: GATE.contact_max_m / MM, contact_min_mm: GATE.contact_min_m / MM, penetration_min_mm: GATE.penetration_min_m / MM, contact_digits: CONTACT },
    props: {},
};
for (const [propId, entry] of Object.entries(source.props)) {
    if (only && !only.includes(propId)) { if (previous?.props?.[propId]) out.props[propId] = previous.props[propId]; continue; }
    if (entry.since && entry.since.localeCompare(version, 'en', { numeric: true }) > 0) continue;
    if (entry.refuse) { out.props[propId] = { refuse: entry.refuse }; continue; }
    out.props[propId] = {};
    const fitted = {};
    for (const kind of ['one', 'two']) {
        if (!entry[kind]) continue;
        out.props[propId][kind] = [];
        for (const hold of entry[kind]) {
            const declared = hold.position || props[propId].points[hold.point].position;
            const position = holdPrimitive(props[propId], { ...hold, position: declared }, 1).point.map((v) => Math.round(v * 1e9) / 1e9 + 0);
            const resolved = { ...hold, position };
            const key = JSON.stringify(resolved);
            if (!fitted[key]) {
                const primitive = holdPrimitive(props[propId], resolved, 1);
                const frameLocal = holdFrame(primitive);
                const right = fitHold(resolved, primitive, frameLocal, 'hand_r');
                const left = fitHold(resolved, primitive, frameLocal, 'hand_l', right);
                delete right.params; delete left.params;
                fitted[key] = { hand_l: left, hand_r: right };
                process.stdout.write(`${propId}.${hold.name}: l ${fitted[key].hand_l.residual.gate_ok ? 'ok' : 'FAIL'} r ${fitted[key].hand_r.residual.gate_ok ? 'ok' : 'FAIL'}\n`);
            }
            out.props[propId][kind].push({ ...resolved, fit: fitted[key] });
        }
    }
}
const text = `${JSON.stringify(out, null, 2)}\n`;
if (existsSync(outFile) && readFileSync(outFile, 'utf8').replace(/\r\n/g, '\n') !== text) {
    throw new Error(`Moto3DPropHolds-${version}.json is already released with other content; fit under a new --version.`);
}
writeFileSync(outFile, text);
for (const one of skins) disposeSkin(one.skin);
