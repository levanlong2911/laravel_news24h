/** Local render of a compiled studio revision, with the production capture page (sequence mode), the export executor and FFmpeg.
 * Serves only this input and the vendored assets on loopback; writes no DB row. The application renders through
 * App\Services\Video\Video3DStudioService (signed capture route); this script is the same pipeline from the command line,
 * for the acceptance videos and for debugging a scene.
 *
 * node scripts/moto3d/studio-render.mjs <input.json> <output-directory> [--ffmpeg=path] [--chrome=path] [--angle=swiftshader|d3d11]
 * input.json: the sequence input Video3DStudioService::captureInput() writes ({mode: "sequence", preset, catalog, catalog_sha256, shots: [...]}).
 * Leaves the exact input.json, frame_%06d.png, report.json and video.mp4 in the output directory.
 */
import { createServer } from 'node:http';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const [inputFile, out] = process.argv.slice(2);
if (!inputFile || !out) throw new Error('Expected input.json and an output directory');
const option = (name, fallback) => (process.argv.find((a) => a.startsWith(`--${name}=`)) || `=${fallback}`).split('=').slice(1).join('=');
const inputBytes = readFileSync(resolve(inputFile));
const input = JSON.parse(inputBytes.toString('utf8'));
mkdirSync(resolve(out), { recursive: true });
writeFileSync(resolve(out, 'input.json'), inputBytes);
const preset = input.preset;
const total = input.shots.reduce((sum, shot) => sum + shot.used_duration_ms, 0);
const frames = Math.floor((total * preset.fps) / 1000);
const html = `<!doctype html><meta charset="utf-8"><script type="importmap">{"imports":{"three":"/assets/vendor/three/three.module.js","three/addons/":"/assets/vendor/three/addons/"}}</script><script id="moto3d-capture-input" type="application/json">${JSON.stringify(input).replaceAll('<', '\\u003c')}</script><script type="module" src="/assets/js/moto3d/capture.js"></script><body></body>`;
const assets = resolve(root, 'public/assets');
const server = createServer((req, res) => {
    try {
        const path = new URL(req.url, 'http://127.0.0.1').pathname;
        if (path === '/') { res.setHeader('Content-Type', 'text/html'); res.end(html); return; }
        if (!path.startsWith('/assets/')) { res.writeHead(404).end(); return; }
        const file = resolve(root, 'public', '.' + decodeURIComponent(path));
        if (!file.startsWith(assets + sep)) { res.writeHead(403).end(); return; }
        res.setHeader('Content-Type', file.endsWith('.js') ? 'text/javascript' : 'application/octet-stream');
        res.end(readFileSync(file));
    } catch { res.writeHead(404).end(); }
});
const run = (command, args) => new Promise((done, fail) => {
    const child = spawn(command, args, { cwd: root, windowsHide: true, stdio: 'inherit' });
    child.on('error', fail);
    child.on('close', (code) => done(code ?? 1));
});
await new Promise((ready) => server.listen(0, '127.0.0.1', ready));
const started = Date.now();
try {
    const chrome = option('chrome', process.env.VIDEO_3D_CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe');
    const code = await run(process.execPath, [resolve(root, 'scripts/moto3d/export.mjs'), `--url=http://127.0.0.1:${server.address().port}`, `--out=${resolve(out)}`, `--chrome=${chrome}`,
        '--mode=sequence', '--local-origin-only', `--frames=${frames}`, `--width=${preset.width}`, `--height=${preset.height}`, '--total-timeout=7200000',
        '--chrome-flag=--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost',
        ...(process.argv.some((a) => a.startsWith('--verify-seek=')) ? [`--verify-seek=${option('verify-seek', 'keyframes')}`] : []),
        `--chrome-flag=--use-angle=${option('angle', 'swiftshader')}`, '--chrome-flag=--enable-unsafe-swiftshader']);
    const captured = Date.now();
    process.stdout.write(`frames ${frames} captured in ${((captured - started) / 1000).toFixed(1)} s (${((captured - started) / frames).toFixed(0)} ms/frame), exit ${code}\n`);
    if (code !== 0) process.exit(code);
    const ffmpeg = option('ffmpeg', 'C:/tools/ffmpeg/bin/ffmpeg.exe');
    const encoded = await run(ffmpeg, ['-y', '-loglevel', 'error', '-framerate', String(preset.fps), '-i', resolve(out, 'frame_%06d.png'), '-c:v', 'libx264', '-preset', 'medium', '-crf', '18', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', resolve(out, 'video.mp4')]);
    process.stdout.write(`encoded in ${((Date.now() - captured) / 1000).toFixed(1)} s, exit ${encoded}\n`);
    process.exitCode = encoded;
} finally {
    await new Promise((closed) => server.close(closed));
}
