/**
 * The 3D export executor. It starts a fresh headless Chrome with its own profile inside --out, talks to it over the Chrome
 * DevTools Protocol with the global WebSocket of Node, opens the signed capture page of one render, loads the pinned input
 * through window.Moto3DCapture.load(), fails with the errors of window.Moto3DCapture.checkPlan() when the plan may not be
 * exported, and else writes, in shot mode, frame_%06d.png for every frame n = 0..frames-1 (state at n*1000/fps ms,
 * computed by the page; the last frame is frames-1, never the instant of the duration) plus state_start.json (0 ms) and
 * state_end.json: the state at --state-at ms with, under `last_frame`, the state of the last frame it rendered,
 * or, in sequence mode, frame_%06d.png for every frame of the whole timeline (frame n at n*1000/fps ms of the film, each
 * shot at its own local time inside the range the film keeps of it, a dip laid over by the page),
 * or, in model mode, view_<name>.png for every standard view and model.glb. It reports one JSON line per event on stdout (export-lib.mjs, PROTOCOL) and never encodes
 * video: App\Video\Moto3D\Moto3DExportRunner runs FFmpeg on the frames. It kills only the Chrome it started.
 * When the page gives a report (window.Moto3DCapture.report(): a shot that carries an execution, or a sequence), the
 * executor writes it as report.json and copies the frame of every key frame it names to keyframe_%06d.png; a run whose
 * check fails before the first frame still writes report.json, so the problems reach PHP whole.
 *
 * Usage: node scripts/moto3d/export.mjs --url=<capture url> --out=<dir> --chrome=<chrome.exe> --mode=shot|sequence --frames=72
 *        --width=1080 --height=1920 [--state-at=3000] [--views=front,...] [--load-timeout=ms] [--frame-timeout=ms]
 *        [--total-timeout=ms] [--chrome-flag=...]... [--watch-stdin]
 *        [--verify-seek=keyframes|true] [--verify-existing]
 * --verify-existing runs the normal load/plan gates and seek checks against existing PNGs, without exporting frames again.
 */

import { spawn, spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import {
    EXIT,
    REPORT_FILE,
    chromeArguments,
    decodeDataUrl,
    endStateProblem,
    exceptionText,
    frameFileName,
    glbProblem,
    keyframeFileName,
    keyframeFrames,
    parseArgs,
    parseDevToolsActivePort,
    planCheckFailure,
    pngSize,
    progressLine,
    readConfig,
    localCaptureRequestAllowed,
    reportProblem,
} from './export-lib.mjs';

/**
 * An error of the executor with the code reported to PHP.
 */
class ExportError extends Error {
    /**
     * @param {string} code
     * @param {string} message
     */
    constructor(code, message) {
        super(message);
        this.code = code;
    }
}

/**
 * A minimal CDP client over one browser WebSocket, with flat sessions.
 */
class CdpClient {
    /**
     * @param {WebSocket} socket
     */
    constructor(socket) {
        this.socket = socket;
        this.nextId = 1;
        this.pending = new Map();
        this.listeners = [];
        this.closed = false;
        socket.addEventListener('message', (message) => this.receive(message.data));
        socket.addEventListener('close', () => this.fail(new ExportError('cdp_closed', 'Chrome closed the DevTools connection')));
        socket.addEventListener('error', () => this.fail(new ExportError('cdp_closed', 'the DevTools connection failed')));
    }

    /**
     * @param {string} url
     * @param {number} timeoutMs
     * @return {Promise<CdpClient>}
     */
    static connect(url, timeoutMs) {
        return new Promise((resolve, reject) => {
            const socket = new WebSocket(url);
            const timer = setTimeout(() => reject(new ExportError('devtools_timeout', `no DevTools connection to ${url} within ${timeoutMs} ms`)), timeoutMs);
            socket.addEventListener('open', () => {
                clearTimeout(timer);
                resolve(new CdpClient(socket));
            }, { once: true });
            socket.addEventListener('error', () => {
                clearTimeout(timer);
                reject(new ExportError('devtools_timeout', `cannot connect to ${url}`));
            }, { once: true });
        });
    }

    /**
     * @param {string|Blob|ArrayBuffer} data
     */
    receive(data) {
        const message = JSON.parse(typeof data === 'string' ? data : Buffer.from(data).toString('utf8'));

        if (message.id !== undefined && this.pending.has(message.id)) {
            const { resolve, reject } = this.pending.get(message.id);
            this.pending.delete(message.id);

            if (message.error) {
                reject(new ExportError('cdp_error', `${message.error.message ?? 'CDP error'} (${message.error.code ?? '?'})`));
            } else {
                resolve(message.result ?? {});
            }

            return;
        }

        for (const listener of this.listeners) {
            if (listener.method === message.method && (listener.sessionId === null || listener.sessionId === message.sessionId)) {
                listener.handler(message.params ?? {});
            }
        }
    }

    /**
     * @param {Error} error
     */
    fail(error) {
        if (this.closed) {
            return;
        }

        this.closed = true;

        for (const { reject } of this.pending.values()) {
            reject(error);
        }

        this.pending.clear();
    }

    /**
     * @param {string} method
     * @param {Object} params
     * @param {string|null} sessionId
     * @return {Promise<Object>}
     */
    send(method, params = {}, sessionId = null) {
        if (this.closed) {
            return Promise.reject(new ExportError('cdp_closed', 'the DevTools connection is closed'));
        }

        const id = this.nextId++;
        const message = { id, method, params };

        if (sessionId !== null) {
            message.sessionId = sessionId;
        }

        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.socket.send(JSON.stringify(message));
        });
    }

    /**
     * @param {string} method
     * @param {string|null} sessionId
     * @param {function(Object): void} handler
     */
    on(method, sessionId, handler) {
        this.listeners.push({ method, sessionId, handler });
    }

    close() {
        this.closed = true;

        try {
            this.socket.close();
        } catch {
            this.pending.clear();
        }
    }
}

/**
 * @param {Promise<*>} promise
 * @param {number} ms
 * @param {string} code
 * @param {string} message
 * @return {Promise<*>}
 */
function within(promise, ms, code, message) {
    let timer;

    return Promise.race([
        promise.finally(() => clearTimeout(timer)),
        new Promise((_, reject) => {
            timer = setTimeout(() => reject(new ExportError(code, message)), ms);
        }),
    ]);
}

/**
 * @param {number} ms
 * @return {Promise<void>}
 */
function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * @param {string} event
 * @param {Object} fields
 */
function emit(event, fields = {}) {
    process.stdout.write(progressLine(event, fields));
}

const state = { chrome: null, cdp: null, portFile: null, stopping: false, logs: [], failedRequests: [] };

/**
 * Stops the Chrome this executor started and only that one: Browser.close first, then its own process tree.
 *
 * @return {Promise<void>}
 */
async function stopChrome() {
    const chrome = state.chrome;

    if (state.cdp === null && state.portFile && existsSync(state.portFile)) {
        try {
            const endpoint = parseDevToolsActivePort(readFileSync(state.portFile, 'utf8'));
            state.cdp = await CdpClient.connect(`ws://127.0.0.1:${endpoint.port}${endpoint.path}`, 1000);
        } catch { /* No reachable browser on this run's own profile endpoint. */ }
    }

    if (state.cdp !== null) {
        await within(state.cdp.send('Browser.close').catch(() => null), 3000, 'close_timeout', 'Browser.close').catch(() => null);
        state.cdp.close();
        state.cdp = null;
    }

    if (chrome === null) {
        return;
    }

    const exited = chrome.exitCode !== null || chrome.signalCode !== null
        ? true
        : await within(new Promise((resolve) => chrome.once('exit', () => resolve(true))), 5000, 'close_timeout', 'chrome exit').catch(() => false);

    if (!exited && chrome.pid !== undefined) {
        if (process.platform === 'win32') {
            spawnSync('taskkill', ['/PID', String(chrome.pid), '/T', '/F'], { stdio: 'ignore', windowsHide: true });
        } else {
            try {
                process.kill(-chrome.pid, 'SIGKILL');
            } catch {
                chrome.kill('SIGKILL');
            }
        }

        await within(new Promise((resolve) => chrome.once('exit', resolve)), 5000, 'close_timeout', 'chrome kill').catch(() => null);
    }

    state.chrome = null;
    state.portFile = null;
}

/**
 * @param {Object} config readConfig().config
 * @return {Promise<{cdp: CdpClient, sessionId: string}>}
 */
async function launch(config) {
    const userDataDir = mkdtempSync(join(config.out, 'chrome-profile-'));
    const portFile = join(userDataDir, 'DevToolsActivePort');
    state.portFile = portFile;
    const stderr = [];
    const chrome = spawn(config.chrome, chromeArguments({ userDataDir, width: config.width, height: config.height, flags: config.chromeFlags }), {
        stdio: ['ignore', 'ignore', 'pipe'],
        windowsHide: true,
        detached: process.platform !== 'win32',
    });
    state.chrome = chrome;
    chrome.stderr.on('data', (chunk) => {
        stderr.push(String(chunk));

        if (stderr.length > 40) {
            stderr.shift();
        }
    });
    const launchError = new Promise((_, reject) => {
        chrome.once('error', (error) => reject(new ExportError('chrome_launch_failed', `cannot start Chrome ${config.chrome}: ${error.message}`)));
        chrome.once('exit', (code) => {
            // Windows Chrome can hand launch off to another process and exit 0 while this profile's DevTools opens.
            // The profile endpoint, bounded by loadTimeoutMs, is authoritative; do not abandon a live browser.
            if (process.platform === 'win32' && code === 0) return;
            reject(new ExportError('chrome_launch_failed', `Chrome exited with code ${code} before DevTools opened: ${stderr.join('').trim().slice(-400)}`));
        });
    });
    launchError.catch(() => null);
    const deadline = Date.now() + config.loadTimeoutMs;
    let endpoint = null;

    while (endpoint === null) {
        await Promise.race([sleep(100), launchError]);

        if (existsSync(portFile)) {
            try {
                endpoint = parseDevToolsActivePort(readFileSync(portFile, 'utf8'));
            } catch (error) {
                if (error?.code !== 'EBUSY' && error?.code !== 'EPERM') {
                    throw error;
                }
            }
        }

        if (endpoint === null && Date.now() > deadline) {
            throw new ExportError('devtools_timeout', `Chrome wrote no DevToolsActivePort within ${config.loadTimeoutMs} ms`);
        }
    }

    const cdp = await CdpClient.connect(`ws://127.0.0.1:${endpoint.port}${endpoint.path}`, 10000);
    state.cdp = cdp;
    const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });

    cdp.on('Runtime.exceptionThrown', sessionId, (params) => {
        const text = exceptionText(params.exceptionDetails);
        state.logs.push(text);
        emit('log', { level: 'error', text });
    });
    cdp.on('Runtime.consoleAPICalled', sessionId, (params) => {
        if (params.type === 'error' || params.type === 'warning') {
            const text = (params.args ?? []).map((arg) => arg.value ?? arg.description ?? '').join(' ').slice(0, 600);
            state.logs.push(text);
            emit('log', { level: params.type, text });
        }
    });
    cdp.on('Network.responseReceived', sessionId, (params) => {
        if ((params.response?.status ?? 200) >= 400) {
            state.failedRequests.push(`${params.response.url} (${params.response.status})`);
        }
    });
    cdp.on('Network.loadingFailed', sessionId, (params) => {
        if (!params.canceled) {
            state.failedRequests.push(`${params.requestId}: ${params.errorText}`);
        }
    });

    await cdp.send('Page.enable', {}, sessionId);
    await cdp.send('Runtime.enable', {}, sessionId);
    await cdp.send('Network.enable', {}, sessionId);
    if (config.localOriginOnly) {
        const origin = new URL(config.url).origin;
        const blocked = [];
        cdp.on('Fetch.requestPaused', sessionId, (request) => {
            const allowed = localCaptureRequestAllowed(request.request.url, origin);
            if (!allowed) {
                blocked.push({ url: request.request.url, network_id: request.networkId ?? null });
                writeFileSync(join(config.out, 'network-policy.json'), JSON.stringify({ mode: 'local-origin-only', origin, blocked }));
            }
            cdp.send(allowed ? 'Fetch.continueRequest' : 'Fetch.failRequest', {
                requestId: request.requestId, ...(allowed ? {} : { errorReason: 'BlockedByClient' }),
            }, sessionId).catch((error) => state.failedRequests.push('Request interception: ' + error.message));
        });
        writeFileSync(join(config.out, 'network-policy.json'), JSON.stringify({ mode: 'local-origin-only', origin, blocked }));
        await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] }, sessionId);
    }
    await cdp.send('Emulation.setDeviceMetricsOverride', { width: config.width, height: config.height, deviceScaleFactor: 1, mobile: false }, sessionId);

    return { cdp, sessionId };
}

/**
 * @param {CdpClient} cdp
 * @param {string} sessionId
 * @param {string} expression
 * @param {number} timeoutMs
 * @param {string} code
 * @return {Promise<*>} the value the expression returns, awaited when it is a promise
 */
async function evaluate(cdp, sessionId, expression, timeoutMs, code) {
    const result = await within(
        cdp.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }, sessionId),
        timeoutMs,
        code === 'frame_failed' ? 'frame_timeout' : `${code}_timeout`,
        `${expression.slice(0, 80)} did not answer within ${timeoutMs} ms`,
    );

    if (result.exceptionDetails) {
        throw new ExportError(code, exceptionText(result.exceptionDetails));
    }

    return result.result?.value;
}

/**
 * Opens the capture page, loads the pinned input and reads window.Moto3DCapture.checkPlan() before anything is rendered:
 * a model or a plan with a problem of the contract (error code plan_invalid), or a plan whose executed state contradicts
 * it — final_state against the state at duration_ms, the path against the speed — (plan_check_failed), or a failing check
 * layer of an execution or of a sequence (the code the page names, such as execution_check_failed) fails the export
 * here with the problems in the message. All happen inside the stage "load": no frame or view is written; the report of
 * the page, when it gives one, is written first so the problems reach PHP whole.
 *
 * @param {CdpClient} cdp
 * @param {string} sessionId
 * @param {Object} config
 * @return {Promise<{count: number|null, report: Object|null}>} what frameCount() of the loaded page says (null in model mode) and the report it gives (null when it gives none)
 */
async function openCapture(cdp, sessionId, config) {
    emit('stage', { stage: 'load' });
    const loaded = new Promise((resolve) => cdp.on('Page.loadEventFired', sessionId, resolve));
    const navigation = await cdp.send('Page.navigate', { url: config.url }, sessionId);

    if (navigation.errorText) {
        throw new ExportError('load_failed', `cannot open the capture page: ${navigation.errorText}`);
    }

    await within(loaded, config.loadTimeoutMs, 'load_timeout', `the capture page did not load within ${config.loadTimeoutMs} ms`);
    const deadline = Date.now() + config.loadTimeoutMs;

    while (await evaluate(cdp, sessionId, "typeof window.Moto3DCapture === 'object' && window.Moto3DCapture !== null && typeof window.Moto3DCapture.load === 'function'", 10000, 'load_failed') !== true) {
        if (Date.now() > deadline) {
            const why = [...state.failedRequests, ...state.logs].slice(0, 6).join('; ');
            throw new ExportError('capture_missing', `window.Moto3DCapture is not defined after ${config.loadTimeoutMs} ms${why === '' ? '' : ': ' + why}`);
        }

        await sleep(100);
    }

    const answer = await evaluate(cdp, sessionId, `(async () => {
        const input = JSON.parse(document.getElementById('moto3d-capture-input').textContent);
        await window.Moto3DCapture.load(input);
        const check = typeof window.Moto3DCapture.checkPlan === 'function' ? window.Moto3DCapture.checkPlan() : null;
        const mode = input.mode || (input.plan ? 'shot' : 'model');
        return JSON.stringify({
            count: mode !== 'model' ? window.Moto3DCapture.frameCount() : null,
            check: check === null ? null : { valid: check.valid, errors: check.errors, code: check.code ?? null },
            report: typeof window.Moto3DCapture.report === 'function' ? window.Moto3DCapture.report() : null,
        });
    })()`, config.loadTimeoutMs, 'load_failed');
    let answered = null;

    try {
        answered = JSON.parse(String(answer));
    } catch {
        throw new ExportError('load_failed', 'the capture page did not answer load() with JSON');
    }

    const report = answered?.report ?? null;
    const failure = planCheckFailure(answered?.check ?? null);

    if (failure !== null) {
        if (report !== null && typeof report === 'object') {
            writeFileSync(join(config.out, REPORT_FILE), JSON.stringify(report));
        }

        throw new ExportError(failure.code, failure.message);
    }

    return { count: answered.count === null || answered.count === undefined ? null : Number(answered.count), report };
}

/**
 * The frames of a shot or of a whole timeline, then, for a shot, its start and end states, and, when the page gave a
 * report, the key frames it names (copies of the frames already written) and report.json.
 *
 * @param {CdpClient} cdp
 * @param {string} sessionId
 * @param {Object} config
 * @return {Promise<string[]>} the files written
 */
async function captureShot(cdp, sessionId, config) {
    const { count, report } = await openCapture(cdp, sessionId, config);

    if (count !== config.frames) {
        throw new ExportError('frame_count_mismatch', `the page says ${count} frames, the pinned request ${config.frames}`);
    }

    const reportFailure = report === null ? null : reportProblem(report, config.frames);

    if (reportFailure !== null) {
        throw new ExportError('report_invalid', reportFailure);
    }

    if (config.verifyExisting) {
        await verifyFrames(cdp, sessionId, config, report);
        return ['seek-check.json'];
    }

    emit('stage', { stage: 'frames', frames: config.frames });
    const files = [];

    for (let index = 0; index < config.frames; index++) {
        const dataUrl = await evaluate(cdp, sessionId, `window.Moto3DCapture.renderFrame(${index})`, config.frameTimeoutMs, 'frame_failed');
        const bytes = decodeDataUrl(dataUrl, 'image/png');
        const size = bytes === null ? null : pngSize(bytes);

        if (size === null || size.width !== config.width || size.height !== config.height) {
            throw new ExportError('frame_invalid', `frame ${index} is ${size === null ? 'no PNG' : size.width + 'x' + size.height}, expected ${config.width}x${config.height}`);
        }

        const name = frameFileName(index);
        writeFileSync(join(config.out, name), bytes);
        files.push(name);
        emit('frame', { frame: index + 1, frames: config.frames });
    }

    if (config.mode === 'shot' && config.stateAtMs >= 0) {
        emit('stage', { stage: 'state' });

        for (const [name, read] of [['state_start.json', 'stateAt(0)'], ['state_end.json', `endState(${config.stateAtMs})`]]) {
            const json = await evaluate(cdp, sessionId, `JSON.stringify(window.Moto3DCapture.${read})`, config.frameTimeoutMs, 'state_failed');
            const problem = name === 'state_end.json' ? endStateProblem(String(json), config.frames) : null;

            if (problem !== null) {
                throw new ExportError('state_failed', problem);
            }

            writeFileSync(join(config.out, name), String(json));
            files.push(name);
        }
    }

    if (report !== null) {
        emit('stage', { stage: 'report', keyframes: report.keyframes.length });

        for (const frame of keyframeFrames(report)) {
            copyFileSync(join(config.out, frameFileName(frame)), join(config.out, keyframeFileName(frame)));
            files.push(keyframeFileName(frame));
        }

        writeFileSync(join(config.out, REPORT_FILE), JSON.stringify(report));
        files.push(REPORT_FILE);
    }

    if (config.verifySeek) await verifyFrames(cdp, sessionId, config, report);

    return files;
}

/** Verify existing PNGs through the same checked capture page, CDP client and timeouts as a full export. */
async function verifyFrames(cdp, sessionId, config, report) {
    const resultFile = join(config.out, 'seek-check.json');
    if (existsSync(resultFile)) unlinkSync(resultFile);
    const samples = config.verifySeek === 'keyframes'
        ? [...new Set([0, config.frames - 1, ...(report === null ? [] : keyframeFrames(report)), ...Array.from({length: 25}, (_, i) => Math.floor((config.frames - 1) * i / 24))])].sort((a,b)=>a-b)
        : Array.from({ length: config.frames }, (_, i) => i);
    const reverse = [...samples].reverse();
    let seed = 7;
    const shuffled = [...reverse].map((i) => [i, seed = (seed * 1664525 + 1013904223) >>> 0]).sort((a, b) => a[1] - b[1]).map(([i]) => i);
    const verification = {scope: config.verifySeek === 'keyframes' ? 'keyframes_and_uniform_samples' : 'all_frames', total_frames:config.frames};
    for (const [name, order] of [['reverse', reverse], ['shuffled', shuffled]]) {
        for (const index of order) {
            const bytes = decodeDataUrl(await evaluate(cdp, sessionId, `window.Moto3DCapture.renderFrame(${index})`, config.frameTimeoutMs, 'frame_failed'), 'image/png');
            if (bytes === null || !bytes.equals(readFileSync(join(config.out, frameFileName(index))))) throw new ExportError('seek_mismatch', `${name} frame ${index} differs from the sequential export`);
        }
        verification[name] = { frames: order.length, identical: order.length };
        emit('stage', {stage: 'verify_' + name, frames: order.length});
    }
    writeFileSync(resultFile, JSON.stringify(verification));
}

/**
 * @param {CdpClient} cdp
 * @param {string} sessionId
 * @param {Object} config
 * @return {Promise<string[]>} the files written
 */
async function captureModel(cdp, sessionId, config) {
    await openCapture(cdp, sessionId, config);
    emit('stage', { stage: 'views', views: config.views.length });
    const files = [];

    for (const [index, view] of config.views.entries()) {
        const dataUrl = await evaluate(cdp, sessionId, `window.Moto3DCapture.renderView(${JSON.stringify(view.capture)})`, config.frameTimeoutMs, 'view_failed');
        const bytes = decodeDataUrl(dataUrl, 'image/png');

        if (bytes === null || pngSize(bytes) === null) {
            throw new ExportError('view_invalid', `view ${view.name} (${view.capture}) is no PNG`);
        }

        writeFileSync(join(config.out, `view_${view.name}.png`), bytes);
        files.push(`view_${view.name}.png`);
        emit('view', { view: view.name, index: index + 1, views: config.views.length });
    }

    emit('stage', { stage: 'glb' });
    const base64 = await evaluate(cdp, sessionId, 'window.Moto3DCapture.exportGlb()', config.loadTimeoutMs, 'glb_failed');
    const glb = Buffer.from(String(base64 ?? ''), 'base64');
    const problem = glbProblem(glb);

    if (problem !== null) {
        throw new ExportError('glb_invalid', problem);
    }

    writeFileSync(join(config.out, 'model.glb'), glb);
    files.push('model.glb');

    return files;
}

/**
 * @param {string} code
 * @param {string} message
 * @param {number} exitCode
 */
async function stop(code, message, exitCode) {
    if (state.stopping) {
        return;
    }

    state.stopping = true;
    await stopChrome().catch(() => null);
    emit('error', { code, message });
    process.exit(exitCode);
}

async function main() {
    const { options, errors: argErrors } = parseArgs(process.argv.slice(2));
    const { config, errors } = readConfig(options);

    if (argErrors.length > 0 || config === null) {
        emit('error', { code: 'bad_args', message: [...argErrors, ...errors].join('; ') });
        process.exit(EXIT.bad_args);
    }

    mkdirSync(config.out, { recursive: true });

    for (const signal of ['SIGTERM', 'SIGINT', 'SIGBREAK', 'SIGHUP']) {
        process.on(signal, () => stop('stopped', `stopped by ${signal}`, EXIT.stopped));
    }

    if (config.watchStdin) {
        process.stdin.on('end', () => stop('parent_gone', 'the PHP executor that started this process is gone', EXIT.stopped));
        process.stdin.on('error', () => stop('parent_gone', 'the PHP executor that started this process is gone', EXIT.stopped));
        process.stdin.resume();
    }

    const total = setTimeout(() => stop('total_timeout', `the export took longer than ${config.totalTimeoutMs} ms`, EXIT.error), config.totalTimeoutMs);

    try {
        emit('stage', { stage: 'launch', mode: config.mode });
        const { cdp, sessionId } = await launch(config);
        const version = await cdp.send('Browser.getVersion').catch(() => ({}));
        const files = config.mode === 'model' ? await captureModel(cdp, sessionId, config) : await captureShot(cdp, sessionId, config);
        emit('stage', { stage: 'close' });
        await stopChrome();
        clearTimeout(total);
        emit('done', { mode: config.mode, frames: config.frames, files: files.length, chrome: version.product ?? null });
        process.exit(EXIT.done);
    } catch (error) {
        clearTimeout(total);
        await stop(error instanceof ExportError ? error.code : 'internal', String(error?.message ?? error).slice(0, 1000), EXIT.error);
    }
}

main();
