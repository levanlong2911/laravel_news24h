/** Production editor + GLB preview in Chrome; every application request is intercepted by an in-memory mock. */
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFileSync, writeFileSync, mkdirSync, mkdtempSync, existsSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('../..', import.meta.url));
const out = resolve(root, 'storage/app/exports/studio-ui-offline-proof');
mkdirSync(out, { recursive: true });
const fixture = JSON.parse(readFileSync(resolve(out, 'fixture.json')));
const panel = readFileSync(resolve(out, 'panel.html'), 'utf8').replace(/<script type="module"[^>]*>\s*<\/script>/g, '');
const requests = [], errors = [], cases = [], externalRequests = [], blockedExternal = [];
const blockedNetworkIds = new Set();
const report = { mode: 'offline-mock', cases, requests, errors, external_attempts: externalRequests, blocked_external_requests: blockedExternal, real_api_requests: 0 };
const assets = resolve(root, 'public/assets');
let origin, chrome, socket, cdp, evaluate, sessionId;
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const until = async (fn, message, timeout = 20000) => {
    const end = Date.now() + timeout;
    while (Date.now() < end) { if (await fn()) return; await pause(100); }
    throw new Error(message);
};
const server = createServer((req, res) => {
    const path = new URL(req.url, origin).pathname;
    requests.push({ method: req.method, path });
    res.setHeader('Content-Security-Policy', "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self' blob:");
    try {
        if (req.method !== 'GET') throw new Error('Offline server accepts only static GET files');
        if (path === '/favicon.ico') { res.writeHead(204).end(); return; }
        if (path === '/') {
            res.setHeader('Content-Type', 'text/html; charset=utf-8');
            res.end('<!doctype html><meta charset="utf-8"><meta name="csrf-token" content="offline">'
                + '<script type="importmap">{"imports":{"three":"/assets/vendor/three/three.module.js","three/addons/":"/assets/vendor/three/addons/"}}</script>'
                + panel.replaceAll('http://offline.fixture', origin)
                + '<script type="module">import { installStudioMock } from "/proof/mock.mjs"; const fixture=await (await fetch("/fixture.json")).json(); installStudioMock(fixture); await import("/assets/js/video-3d-studio.js");</script>');
            return;
        }
        if (path === '/fixture.json') { res.setHeader('Content-Type', 'application/json'); res.end(JSON.stringify(fixture)); return; }
        if (path === '/proof/mock.mjs') { res.setHeader('Content-Type', 'text/javascript'); res.end(readFileSync(resolve(root, 'scripts/moto3d/studio-ui-mock.mjs'))); return; }
        if (!path.startsWith('/assets/')) throw new Error('Application/API requests must never reach this static server: ' + path);
        const file = resolve(root, 'public', '.' + decodeURIComponent(path));
        if (!file.startsWith(assets + sep)) throw new Error('Asset path escapes public/assets');
        res.setHeader('Content-Type', file.endsWith('.js') ? 'text/javascript' : 'application/octet-stream');
        res.end(readFileSync(file));
    } catch (error) {
        errors.push(error.message); res.writeHead(500).end(error.message);
    }
});
await new Promise((done) => server.listen(0, '127.0.0.1', done));
origin = `http://127.0.0.1:${server.address().port}`;
try {
    const profile = mkdtempSync(resolve(out, 'chrome-profile-'));
    chrome = spawn(process.env.VIDEO_3D_CHROME_BIN || 'C:/Program Files/Google/Chrome/Application/chrome.exe', [
        '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--disable-background-networking', '--disable-component-update', '--disable-sync',
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost',
        '--no-first-run', '--no-default-browser-check', '--window-size=1600,1100', 'about:blank',
    ], { windowsHide: true, stdio: 'ignore' });
    await until(() => existsSync(resolve(profile, 'DevToolsActivePort')), 'Chrome did not start');
    const [port, path] = readFileSync(resolve(profile, 'DevToolsActivePort'), 'utf8').trim().split(/\r?\n/);
    socket = new WebSocket(`ws://127.0.0.1:${port}${path}`);
    await new Promise((done, reject) => { socket.addEventListener('open', done, { once: true }); socket.addEventListener('error', reject, { once: true }); });
    const calls = new Map(); let serial = 0;
    socket.addEventListener('message', ({ data }) => {
        const message = JSON.parse(data);
        if (message.id) { const call = calls.get(message.id); calls.delete(message.id); message.error ? call?.reject(new Error(message.error.message)) : call?.resolve(message.result); }
        if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
        if (message.method === 'Network.requestWillBeSent') {
            const url = message.params.request.url;
            if (/^https?:/.test(url) && new URL(url).origin !== origin) externalRequests.push({ request_id: message.params.requestId, url });
        }
        if (message.method === 'Fetch.requestPaused') {
            const request = message.params;
            const url = new URL(request.request.url);
            if (url.origin === origin || ['data:', 'blob:'].includes(url.protocol)) {
                cdp('Fetch.continueRequest', { requestId: request.requestId }, message.sessionId).catch((error) => errors.push(error.message));
            } else {
                if (request.networkId) blockedNetworkIds.add(request.networkId);
                blockedExternal.push({ request_id: request.networkId, url: request.request.url });
                cdp('Fetch.failRequest', { requestId: request.requestId, errorReason: 'BlockedByClient' }, message.sessionId).catch((error) => errors.push(error.message));
            }
        }
    });
    cdp = (method, params = {}, attached = sessionId) => new Promise((resolve, reject) => {
        const id = ++serial; calls.set(id, { resolve, reject }); socket.send(JSON.stringify({ id, method, params, ...(attached ? { sessionId: attached } : {}) }));
    });
    const { targetId } = await cdp('Target.createTarget', { url: 'about:blank' });
    ({ sessionId } = await cdp('Target.attachToTarget', { targetId, flatten: true }));
    evaluate = async (expression) => {
        const result = await cdp('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    };
    const click = (selector) => evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
    const edit = (selector, value) => evaluate(`(() => { const e=document.querySelector(${JSON.stringify(selector)}); if(!e) throw new Error('Missing editor control'); e.value=${JSON.stringify(String(value))}; e.dispatchEvent(new Event('change',{bubbles:true})); })()`);
    const value = (selector) => evaluate(`document.querySelector(${JSON.stringify(selector)})?.value`);
    const step = async (label, work) => { await work(); cases.push(label); writeFileSync(resolve(out, 'report.json'), JSON.stringify(report, null, 2)); console.log('PASS ' + label); };
    await cdp('Runtime.enable');
    await cdp('Network.enable');
    // Enable before navigation, including scripts injected by software outside the application.
    await cdp('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] });
    await cdp('Page.navigate', { url: origin });
    await until(() => evaluate('!!window.__studioFixture && !!document.querySelector("#m3d-studio")'), 'Offline panel missing');
    await evaluate('document.querySelector("#m3d-studio").open=true; window.confirm=()=>true; window.prompt=()=>"Mẫu camera offline";');
    await until(() => evaluate('!!document.querySelector("[data-field=title]")'), 'Editor did not load');

    await step('structured gesture and contact controls; saved draft is explicit', async () => {
        assert.equal(await value('[data-action="0:3"][data-key="contact_point"]'), 'point:P25_left_grip');
        assert.equal(await evaluate('document.querySelectorAll(".st-tl-action").length'), 5);
        await edit('[data-field="output"]', '9x16_1080p24');
        const angle = '[data-cparam="1"][data-key="azimuth_deg"]';
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify(angle)}).placeholder`), '30');
        await edit(angle, '47');
        await edit('[data-field="output"]', '16x9_720p24');
        assert.equal(await value(angle), '47', 'Changing output replaced an authored camera angle');
        await edit(angle, '');
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify(angle)}).placeholder`), '35');
        await click('[data-act="ix-add"][data-list="interactions"]');
        await edit('[data-ix-path="interactions.1.behavior_id"]', 'present_subject');
        await edit('[data-ix-path="interactions.1.parameters.gesture"]', 'tap');
        await edit('[data-ix-path="interactions.1.objects.contact"]', 'point:P25_left_grip');
        assert.equal(await value('[data-ix-path="interactions.1.objects.contact"]'), 'point:P25_left_grip');
        await click('[data-act="ix-delete"][data-list="interactions"][data-k="1"]');
        await edit('[data-field="title"]', 'Edited offline draft');
        assert.equal(await evaluate('window.__studioFixture.draft.title'), 'Offline editor fixture');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.title === "Edited offline draft"'), 'Draft was not saved');
    });
    await step('overhead frame orientation is a typed field and survives output changes and save', async () => {
        const preset = '[data-scene="1"][data-key="camera.preset"]';
        const angle = '[data-cparam="1"][data-key="screen_up_deg"]';
        await edit(preset, 'top_down');
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify(angle)}).type`), 'number');
        await edit(angle, '90');
        await edit('[data-field="output"]', '9x16_1080p24');
        assert.equal(await value(angle), '90');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.scenes[1].camera.params?.screen_up_deg === 90'), 'Overhead orientation was not saved');
        await edit('[data-field="output"]', '16x9_720p24');
        await edit(preset, 'hero_three_quarter');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.scenes[1].camera.preset === "hero_three_quarter"'), 'Temporary overhead camera was not reset');
    });
    await step('typed bloom/vignette controls save explicit settings and restore look defaults', async () => {
        await click('[data-fx-panel] summary');
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify('[data-fx="bloom.enabled"]')}).checked`), false);
        await click('[data-fx="bloom.enabled"]');
        await edit('[data-fx="bloom.strength"]', '0.45');
        await edit('[data-fx="bloom.threshold"]', '2.1');
        await edit('[data-fx="bloom.radius"]', '3');
        assert.equal(await evaluate('document.querySelector("[data-fx-panel]").open'), true, 'Editing an effect collapsed its controls');
        await click('[data-fx="vignette.enabled"]');
        await edit('[data-fx="vignette.strength"]', '0.32');
        assert.equal(await value('[data-fx="bloom.strength"]'), '0.45');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.postprocess?.bloom.strength === 0.45'), 'Effect settings were not saved');
        assert.deepEqual(await evaluate('window.__studioFixture.draft.postprocess'), { bloom: { enabled: true, strength: 0.45, threshold: 2.1, radius: 3 }, vignette: { enabled: true, strength: 0.32 } });
        await click('[data-act="fx-reset"]');
        assert.equal(await evaluate(`document.querySelector(${JSON.stringify('[data-fx="bloom.enabled"]')}).checked`), false);
        await click('[data-act="save"]');
        await until(() => evaluate('!window.__studioFixture.draft.postprocess'), 'Reset left authored effect settings behind');
    });
    await step('an elevated scene prop can be chosen as the camera subject and saved', async () => {
        await click('[data-act="prop-add"][data-i="0"]');
        await edit('[data-prop="0:0"][data-key="y"]', '0.75');
        assert.equal(await value('[data-prop="0:0"][data-key="y"]'), '0.75');
        const aim = '[data-scene="0"][data-key="camera.aim"]';
        await edit(aim, 'object:OP01');
        assert.equal(await value(aim), 'object:OP01');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.scenes[0].camera.aim === "object:OP01"'), 'Object camera subject was not saved');
        assert.equal(await evaluate('window.__studioFixture.draft.scenes[0].props[0].position[1]'), 0.75);
        await click('[data-act="prop-del"][data-i="0"][data-k="0"]');
        assert.equal(await value(aim), 'object:OP01', 'Removing a subject silently selected a different camera target');
        await edit(aim, 'all');
        await click('[data-act="save"]');
        await until(() => evaluate('window.__studioFixture.draft.scenes[0].props.length === 0'), 'Temporary proof prop was not removed');
    });
    await step('old revision opens into an unsaved draft with its own scene scope', async () => {
        await evaluate('window.__studioFixture.failNextRevision=true');
        await edit('[data-render="revision"]', '51000000-0000-4000-8000-000000000021');
        await until(() => evaluate('!!document.querySelector("[data-act=reload-render-revision]")'), 'Interrupted revision read has no retry control');
        await click('[data-act="reload-render-revision"]');
        await until(() => evaluate('!!document.querySelector("[data-render=scope] option[value=S09]")'), 'Old revision scene scope was taken from the current draft');
        await click('[data-act="open-revision"]');
        await until(() => value('[data-field="title"]').then((v) => v === 'Frozen older revision'), 'Old revision did not open');
        assert.equal(await evaluate('window.__studioFixture.draft.title'), 'Edited offline draft');
        await edit('[data-field="title"]', 'Unsaved change to old contents');
        assert.equal(await evaluate('window.__studioFixture.revisions[1].draft.title'), 'Frozen older revision');
        await edit('[data-render="revision"]', '51000000-0000-4000-8000-000000000022');
        await click('[data-act="open-revision"]');
        await until(() => value('[data-field="title"]').then((v) => v === 'Offline editor fixture'), 'Latest fixture revision did not open');
    });
    await step('GLB preview loads, seeks and plays without application requests', async () => {
        await click('[data-act="preview"]');
        await until(() => evaluate('!!document.querySelector("[data-preview-host] canvas")'), 'GLB preview did not mount', 45000);
        await evaluate('window.__proofCanvas=document.querySelector("[data-preview-host] canvas"); const scrub=document.querySelector("[data-scrub]"); scrub.value="10500"; scrub.dispatchEvent(new Event("input",{bubbles:true}));');
        await until(() => evaluate('document.querySelector("[data-preview-time]").textContent.startsWith("10.5 /")'), 'Preview seek failed');
        await click('[data-act="play"]');
        await until(() => evaluate('document.querySelector("[data-act=play]").textContent === "Tạm dừng"'), 'Preview play failed');
        await edit('[data-act="preview-scene"]', '1');
        await until(() => evaluate('!!document.querySelector("[data-preview-host] canvas") && document.querySelector("[data-scrub]").max === "4000"'), 'Changing preview scene did not reset the scrub duration');
        assert.equal(await evaluate('document.querySelector("[data-act=play]").textContent'), 'Phát');
        await evaluate('document.querySelector("[data-preview-host]").scrollIntoView({block:"center"})');
        const male = await cdp('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        writeFileSync(resolve(out, 'preview-male.png'), Buffer.from(male.data, 'base64'));
        await edit('[data-act="preview-scene"]', '0');
        await until(() => evaluate('!!document.querySelector("[data-preview-host] canvas") && document.querySelector("[data-scrub]").max === "18000"'), 'Switching back did not restore the scene duration');
        await evaluate('window.__proofCanvas=document.querySelector("[data-preview-host] canvas")');
        const female = await cdp('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        writeFileSync(resolve(out, 'preview-female.png'), Buffer.from(female.data, 'base64'));
    });
    await step('custom preset save keeps the mounted preview', async () => {
        await click('[data-act="save-preset"]');
        await until(() => evaluate('window.__studioFixture.presets.length === 1'), 'Custom preset not saved');
        assert.equal(await evaluate('document.querySelector("[data-preview-host] canvas") === window.__proofCanvas'), true, 'Saving a preset destroyed the preview');
    });
    await step('render polling preserves revision, output, scope and preview', async () => {
        await edit('[data-render="output"]', '9x16_1080p30');
        await edit('[data-render="scope"]', 'S01');
        await click('[data-act="render"]');
        await until(() => evaluate('window.__studioFixture.renders.length === 1'), 'Render request was not mocked');
        assert.equal(await evaluate('window.__studioFixture.renders[0].output'), '9x16_1080p30');
        await evaluate('window.__studioFixture.renders[0].status="running"; window.__studioFixture.renders[0].progress={stage:"frames",frame:120,frames:432};');
        await until(() => evaluate('document.querySelector(".st-progress + span")?.textContent.includes("120/432")'), 'Render progress was not shown');
        assert.equal(await value('[data-render="output"]'), '9x16_1080p30');
        assert.equal(await value('[data-render="scope"]'), 'S01');
        assert.equal(await evaluate('document.querySelector("[data-preview-host] canvas") === window.__proofCanvas'), true, 'Polling destroyed the preview');
    });
    await step('cancel and retry create the next attempt; failed jobs show their reason', async () => {
        await click('[data-act="cancel"]');
        await until(() => evaluate('!document.querySelector("[data-act=cancel]")'), 'Cancelled job remained live');
        await click('[data-act="render"]');
        await until(() => evaluate('window.__studioFixture.renders[0].attempt === 2'), 'Retry did not retain the same render selection');
        await evaluate('window.__studioFixture.renders[0].status="failed"; window.__studioFixture.renders[0].error="Offline fixture: render process stopped";');
        await until(() => evaluate('document.body.innerText.includes("Offline fixture: render process stopped")'), 'Failure reason was not shown');
        await click('[data-act="render"]');
        await until(() => evaluate('window.__studioFixture.renders[0].attempt === 3'), 'Failed job was not retried');
        await click('[data-act="cancel"]');
    });
    await step('conflicting save retains the unsaved draft and shows 409', async () => {
        await evaluate('window.__studioFixture.conflictNextSave=true');
        await edit('[data-field="title"]', 'Keep my unsaved title');
        await click('[data-act="save"]');
        await until(() => evaluate('document.querySelector(".st-msg.bad")?.textContent.includes("cửa sổ khác")'), 'Save conflict was not shown');
        assert.equal(await value('[data-field="title"]'), 'Keep my unsaved title');
        assert.equal(await evaluate('window.__studioFixture.draft.title'), 'Edited offline draft');
    });
    await step('revision save commits the explicit draft version and reloads the new revision', async () => {
        await click('[data-act="revision"]');
        await until(() => evaluate('document.querySelector(".st-msg.ok")?.textContent.includes("phiên bản #3")'), 'Revision did not save and reopen');
        assert.equal(await evaluate('window.__studioFixture.revisions[0].draft.title'), 'Keep my unsaved title');
        assert.equal(await value('[data-render="revision"]'), '51000000-0000-4000-8000-000000000003');
        assert.equal(await evaluate('document.querySelectorAll("[data-render=scope] option").length'), 3);
    });
    report.mock_calls = await evaluate('window.__studioFixture.calls');
    assert.equal(report.mock_calls.some((call) => call.status === 501), false, 'Unexpected application request in offline proof');
    assert.deepEqual(errors, []);
    assert.deepEqual(externalRequests.filter((request) => !blockedNetworkIds.has(request.request_id)), [], 'An external HTTP attempt escaped interception');
    assert.equal(requests.some((r) => r.path.startsWith(fixture.base)), false, 'An application request escaped the mock');
    const screenshot = await cdp('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    writeFileSync(resolve(out, 'editor.png'), Buffer.from(screenshot.data, 'base64'));
    report.ok = true;
} catch (error) {
    report.ok = false; report.failure = error.stack; process.exitCode = 1;
    if (evaluate) report.page_text = await evaluate('document.body.innerText').catch(() => 'unavailable');
} finally {
    report.real_api_requests = requests.filter((request) => request.path.startsWith(fixture.base)).length
        + externalRequests.filter((request) => !blockedNetworkIds.has(request.request_id)).length;
    if (cdp) await cdp('Browser.close', {}, undefined).catch(() => {});
    socket?.close();
    if (chrome && chrome.exitCode === null) chrome.kill();
    await new Promise((done) => server.close(done));
    writeFileSync(resolve(out, 'report.json'), JSON.stringify(report, null, 2));
    console.log(JSON.stringify({ ok: report.ok, cases, failure: report.failure, real_api_requests: report.real_api_requests }));
}
