// Renders every shot of <dir>/input-render.json on its own into <dir>/one/<shot>/ and writes <dir>/one/summary.json.
// usage: node scripts/moto3d/render-each-shot.mjs <project root> <proof dir>   (e.g. storage/app/exports/studio-hold-proof)
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

const [root, dir] = process.argv.slice(2);
const input = JSON.parse(fs.readFileSync(path.join(dir, 'input-render.json'), 'utf8'));
const one = path.join(dir, 'one');
fs.mkdirSync(one, { recursive: true });
const summary = [];
for (const shot of input.shots) {
    const id = shot.shot_id;
    const file = path.join(one, `${id}.json`);
    fs.writeFileSync(file, JSON.stringify({ ...input, shots: [{ ...shot, transition_in: null }] }));
    const out = path.join(one, id);
    fs.rmSync(out, { recursive: true, force: true });
    const run = spawnSync(process.execPath, [path.join(root, 'scripts/moto3d/studio-render.mjs'), file, out, '--angle=d3d11'], { cwd: root, encoding: 'utf8', maxBuffer: 64 << 20 });
    const log = (run.stdout || '') + (run.stderr || '');
    fs.writeFileSync(path.join(one, `${id}.log`), log);
    const video = fs.existsSync(path.join(out, 'video.mp4'));
    const error = log.split('\n').filter((l) => l.includes('"event":"error"')).map((l) => { try { return JSON.parse(l).message; } catch { return l; } })[0] || null;
    summary.push({ shot: id, exit: run.status, video, error });
    fs.rmSync(file, { force: true });
    for (const name of fs.existsSync(out) ? fs.readdirSync(out) : []) {
        if (name.startsWith('chrome-profile-')) fs.rmSync(path.join(out, name), { recursive: true, force: true });
        // The video keeps every frame; a few stills stay beside it for a contact sheet.
        const frame = /^frame_(\d+)\.png$/.exec(name);
        if (frame && video && ![60, 100, 140, 200, 235].includes(Number(frame[1]))) fs.rmSync(path.join(out, name), { force: true });
    }
    process.stdout.write(`${id} ${video ? 'video' : 'REFUSED ' + (error || run.status)}\n`.slice(0, 400));
}
fs.writeFileSync(path.join(one, 'summary.json'), JSON.stringify(summary, null, 1));
console.log('rendered', summary.filter((s) => s.video).length, 'of', summary.length);
