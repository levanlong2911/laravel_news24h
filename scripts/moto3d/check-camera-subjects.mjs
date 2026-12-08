/** Verify the exact local inputs, catalog pins and captured artifacts of the reusable-camera matrix. No network. */
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, statSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
import * as THREE from '../../public/assets/vendor/three/three.module.js';
import { stateAt } from '../../public/assets/js/moto3d/timeline-evaluator.js';
import { cameraFromState, boxSamplePoints } from '../../public/assets/js/moto3d/camera-rig.js';

const root = fileURLToPath(new URL('../..', import.meta.url));
const base = resolve(root, 'storage/app/exports/studio-camera-subjects-proof');
const out = resolve(base, 'oriented');
const bytes = (path) => readFileSync(path);
const read = (path) => JSON.parse(bytes(path));
const hash = (path) => 'sha256:' + createHash('sha256').update(bytes(path)).digest('hex');
const pins = read(resolve(out, 'pins.json'));
for (const pin of [...Object.values(pins).filter((pin) => !Array.isArray(pin)), ...pins.moving_inputs]) {
    assert.equal(hash(resolve(root, pin.file)), pin.sha256, `Changed source: ${pin.file}`);
}
const catalog = read(resolve(root, pins.camera.file));
const expected = catalog.presets.filter((preset) => !preset.requires.includes('moving')).map((preset) => preset.id).sort();
const all = catalog.presets.map((preset) => preset.id).sort();
assert.equal(all.length, 16);
const index = read(resolve(out, 'index.json'));
const showcase = read(resolve(out, 'showcase-index.json'));
assert.equal(index.length, 126);
assert.deepEqual(read(resolve(out, 'problems.json')), []);
const artifacts = [];

function capture(directory, inputFile) {
    const input = read(inputFile), report = read(resolve(directory, 'report.json')), seek = read(resolve(directory, 'seek-check.json'));
    assert.equal(hash(resolve(directory, 'input.json')), hash(inputFile), `Captured input changed: ${directory}`);
    const frames = Math.floor(input.shots.reduce((sum, shot) => sum + shot.used_duration_ms, 0) * input.preset.fps / 1000);
    assert.equal(report.frames, frames);
    assert.equal(report.shots.length, input.shots.length);
    for (const layer of ['data', 'executable', 'performance']) assert.equal(report.layers[layer].ok, true, `${directory}/${layer}`);
    for (const order of ['reverse', 'shuffled']) {
        assert.equal(seek[order].identical, seek[order].frames, `${directory}/${order}`);
        assert.ok(seek[order].frames > 0);
    }
    assert.equal(read(resolve(directory, 'network-policy.json')).mode, 'local-origin-only');
    assert.ok(statSync(resolve(directory, 'video.mp4')).size > 0);
    artifacts.push({ directory, input_sha256: hash(inputFile), frames, preset: input.preset, reverse: seek.reverse, shuffled: seek.shuffled,
        subject_mask_measurements: report.layers.performance.render.measured, video_bytes: statSync(resolve(directory, 'video.mp4')).size });
}

const coverage = [];
for (const [mode, output] of Object.entries({ landscape: '16x9_720p24', portrait: '9x16_1080p24', square: '1x1_1080p24' })) {
    const rows = index.filter((row) => row.output === output);
    assert.equal(rows.length, 42);
    for (const profile of ['appliance', 'furniture', 'architecture']) assert.deepEqual(rows.filter((row) => row.profile === profile).map((row) => row.id).sort(), expected);
    const input = read(resolve(out, `${output}-full.json`));
    assert.equal(input.shots.length, rows.length);
    rows.forEach((row, i) => {
        assert.equal(row.duration_ms, input.shots[i].used_duration_ms);
        assert.deepEqual(row.required, input.shots[i].plan.composition.required);
    });
    // Landscape/square full and sparse inputs are byte-identical across the orientation release.
    // Keep the original captures instead of relabelling a different input as proof of the new one.
    const samplesFolder = mode === 'portrait' ? out : base;
    if (samplesFolder === base) {
        for (const suffix of ['full', 'samples']) assert.equal(hash(resolve(out, `${output}-${suffix}.json`)), hash(resolve(base, `${output}-${suffix}.json`)));
    }
    capture(resolve(samplesFolder, mode), resolve(out, `${output}-samples.json`));
    const filmRows = showcase.filter((row) => row.output === output);
    assert.deepEqual(filmRows.map((row) => row.id).sort(), all);
    capture(resolve(out, `showcase-${mode}`), resolve(out, `${output}-showcase.json`));
    if (mode === 'portrait') for (const [name, folder] of [['before', base], ['after', out]]) {
        const fixtureRows = read(resolve(folder, 'index.json')).filter((row) => row.output === output);
        const fixture = read(resolve(folder, `${output}-full.json`));
        for (const id of ['hero_three_quarter', 'top_down', 'crane_to_top']) {
            const i = fixtureRows.findIndex((row) => row.profile === 'furniture' && row.id === id);
            const row = fixtureRows[i], shot = fixture.shots[i];
            const time = id === 'crane_to_top' ? shot.used_duration_ms : 0;
            const camera = cameraFromState(stateAt(time, shot.model, shot.plan).camera, 9 / 16);
            const points = boxSamplePoints(row.subject.min, row.subject.max, 2).map((point) => new THREE.Vector3(...point).project(camera));
            coverage.push({ name, id, width: (Math.max(...points.map((point) => point.x)) - Math.min(...points.map((point) => point.x))) / 2,
                height: (Math.max(...points.map((point) => point.y)) - Math.min(...points.map((point) => point.y))) / 2 });
        }
    }
}
const report = { ok: true, scope: 'local authored fixture matrix; no production/server or arbitrary-geometry certification', static_cases: index.length,
    showcase_cases: showcase.length, artifacts, portrait_coverage: { measurement: 'projected bounding box, not pixel silhouette', cases: coverage } };
writeFileSync(resolve(out, 'verification.json'), JSON.stringify(report, null, 2));
console.log(JSON.stringify({ ok: true, static_cases: report.static_cases, showcase_cases: report.showcase_cases, captured_artifacts: artifacts.length }));
