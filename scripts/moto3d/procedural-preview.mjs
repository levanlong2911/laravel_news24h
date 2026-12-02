/** Local preview of an already-built manifest. Serves only this input and vendored assets on loopback;
 * uses the production capture engine and executor to export six PNG views and GLB. No application DB writes.
 * node scripts/moto3d/procedural-preview.mjs <model.json> <output-directory> [chrome.exe] [--verify-seek=true|keyframes] [--verify-existing]
 */
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { dirname, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
if (!process.argv[2] || !process.argv[3]) throw new Error('Expected model.json and output directory');
const document = JSON.parse(readFileSync(resolve(process.argv[2]), 'utf8'));
const shot = document.mode === 'shot' && document.plan;
const payload = shot ? document : { mode: 'model', model: document, preset: { width: 1280, height: 720, fps: 24 } };
const input = JSON.stringify(payload).replaceAll('<', '\\u003c');
const html = `<!doctype html><meta charset="utf-8"><script type="importmap">{"imports":{"three":"/assets/vendor/three/three.module.js","three/addons/":"/assets/vendor/three/addons/"}}</script><script id="moto3d-capture-input" type="application/json">${input}</script><script type="module" src="/assets/js/moto3d/capture.js"></script><body></body>`;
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
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const chrome = process.argv[4] && !process.argv[4].startsWith('--') ? process.argv[4] : process.env.VIDEO_3D_CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
/** @var {string} the ANGLE backend of a proof run: VIDEO_3D_PROOF_ANGLE may pick the local GPU; production exports keep their own flags */
const angle = process.env.VIDEO_3D_PROOF_ANGLE || 'swiftshader';
/** @var {string} the seek check of a shot: --verify-seek=true compares every frame, keyframes (default) the keyframes and uniform samples */
const seek = process.argv.find((arg) => arg.startsWith('--verify-seek=')) || '--verify-seek=keyframes';
try {
    const args = ['--mode=' + payload.mode, '--width=' + payload.preset.width, '--height=' + payload.preset.height];
    if (shot) args.push('--frames=' + payload.expected_frames, '--state-at=' + payload.plan.output.duration_ms, '--total-timeout=3600000', seek);
    if (process.argv.includes('--verify-existing')) args.push('--verify-existing');
    const childArgs = [resolve(root, 'scripts/moto3d/export.mjs'), '--url=http://127.0.0.1:' + server.address().port, '--out=' + resolve(process.argv[3]), '--chrome=' + chrome, ...args, '--chrome-flag=--use-angle=' + angle, '--chrome-flag=--enable-unsafe-swiftshader'];
    const child = spawn(process.execPath, childArgs, { cwd: root, windowsHide: true, stdio: 'inherit' });
    process.exitCode = await new Promise((resolve, reject) => { child.on('error', reject); child.on('close', code => resolve(code ?? 1)); });
} finally { await new Promise(resolve => server.close(resolve)); }
