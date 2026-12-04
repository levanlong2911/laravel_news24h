/**
 * Pure helpers of the 3D export executor (scripts/moto3d/export.mjs): argument parsing, the progress line protocol read by
 * App\Video\Moto3D\Moto3DExportRunner, the DevToolsActivePort file of Chrome, and checks of the PNG and GLB bytes the
 * capture page returns. Nothing here starts a process or touches the disk.
 */

/** @var {string} the version of the progress line protocol */
export const PROTOCOL = 'moto3d-export-progress-v1';

/** @var {Object<string, number>} exit codes of the executor */
export const EXIT = Object.freeze({ done: 0, error: 1, stopped: 2, bad_args: 64 });

/** @var {string[]} the standard check views of a model export, in order, as name=captureView (capture.js CHECK_VIEWS names the sides left and right) */
export const STANDARD_VIEWS = Object.freeze(['front', 'side_left=left', 'side_right=right', 'rear', 'top', 'three_quarter']);

/** @var {string[]} the modes of a run: one shot (frames of its plan), one model (views and GLB), or the whole timeline (frames of a sequence of shots) */
export const MODES = Object.freeze(['shot', 'model', 'sequence']);

/** @var {string} the file the executor writes the check report of a run into, when the capture page gives one */
export const REPORT_FILE = 'report.json';

/** @var {string[]} the formats of a report the capture page may give: one shot, the whole timeline */
export const REPORT_FORMATS = Object.freeze(['moto-3d-shot-report-v1', 'moto-3d-sequence-report-v1']);

/** @var {string[]} options that take no value */
const FLAGS = ['watch-stdin', 'verify-existing', 'local-origin-only'];

/** @var {string[]} options that may repeat */
const REPEATED = ['chrome-flag'];

/**
 * @param {string[]} argv the arguments after the script path
 * @return {{options: Object<string, (string|boolean|string[])>, errors: string[]}} the options by name and why some cannot be read
 */
export function parseArgs(argv) {
    const options = { 'chrome-flag': [] };
    const errors = [];

    for (let index = 0; index < argv.length; index++) {
        const argument = argv[index];

        if (!argument.startsWith('--')) {
            errors.push(`unexpected argument ${argument}`);
            continue;
        }

        const equals = argument.indexOf('=');
        const name = equals === -1 ? argument.slice(2) : argument.slice(2, equals);
        let value;

        if (FLAGS.includes(name)) {
            if (equals !== -1) {
                errors.push(`--${name} takes no value`);
            }

            options[name] = true;
            continue;
        }

        if (equals !== -1) {
            value = argument.slice(equals + 1);
        } else if (index + 1 < argv.length && !argv[index + 1].startsWith('--')) {
            value = argv[++index];
        } else {
            errors.push(`--${name} needs a value`);
            continue;
        }

        if (REPEATED.includes(name)) {
            options[name].push(value);
        } else {
            options[name] = value;
        }
    }

    return { options, errors };
}

/**
 * @param {string|undefined} value
 * @param {string} name
 * @param {string[]} errors
 * @param {{min?: number, fallback?: number|null}} rule
 * @return {number|null}
 */
function integer(value, name, errors, { min = 0, fallback = null } = {}) {
    if (value === undefined || value === '') {
        if (fallback === null) {
            errors.push(`--${name} is required`);
        }

        return fallback;
    }

    if (!/^-?\d+$/.test(String(value)) || Number(value) < min) {
        errors.push(`--${name} must be a whole number of at least ${min}, got ${value}`);

        return fallback;
    }

    return Number(value);
}

/**
 * @param {Object<string, (string|boolean|string[])>} options parseArgs().options
 * @return {{config: Object|null, errors: string[]}} the run the options describe, every number checked, or why not
 */
export function readConfig(options) {
    const errors = [];
    const mode = options.mode === undefined ? 'shot' : String(options.mode);
    const verifySeek = options['verify-seek'] ?? false;
    if (verifySeek !== false && !['true', 'keyframes'].includes(verifySeek)) errors.push('--verify-seek must be true or keyframes');
    if (options['verify-existing'] && (mode === 'model' || !verifySeek)) errors.push('--verify-existing requires shot/sequence mode and --verify-seek');

    if (!MODES.includes(mode)) {
        errors.push(`--mode must be shot or model (or sequence for a whole timeline), got ${mode}`);
    }

    for (const name of ['url', 'out', 'chrome']) {
        if (typeof options[name] !== 'string' || options[name] === '') {
            errors.push(`--${name} is required`);
        }
    }

    if (typeof options.url === 'string' && !/^https?:\/\//.test(options.url)) {
        errors.push('--url must be an http(s) URL');
    }

    if (options['local-origin-only']) {
        try {
            if (!['127.0.0.1', 'localhost', '[::1]'].includes(new URL(options.url).hostname)) errors.push('--local-origin-only requires a loopback URL');
        } catch { errors.push('--local-origin-only requires a loopback URL'); }
    }

    const config = {
        mode,
        verifySeek,
        verifyExisting: options['verify-existing'] === true,
        localOriginOnly: options['local-origin-only'] === true,
        url: options.url ?? null,
        out: options.out ?? null,
        chrome: options.chrome ?? null,
        chromeFlags: Array.isArray(options['chrome-flag']) ? options['chrome-flag'] : [],
        width: integer(options.width, 'width', errors, { min: 16 }),
        height: integer(options.height, 'height', errors, { min: 16 }),
        frames: mode === 'shot' || mode === 'sequence' ? integer(options.frames, 'frames', errors, { min: 1 }) : 0,
        stateAtMs: mode === 'shot' ? integer(options['state-at'], 'state-at', errors, { min: 0, fallback: -1 }) : -1,
        views: mode === 'model' ? parseViews(String(options.views ?? STANDARD_VIEWS.join(','))) : [],
        loadTimeoutMs: integer(options['load-timeout'], 'load-timeout', errors, { min: 1000, fallback: 120000 }),
        frameTimeoutMs: integer(options['frame-timeout'], 'frame-timeout', errors, { min: 1000, fallback: 60000 }),
        totalTimeoutMs: integer(options['total-timeout'], 'total-timeout', errors, { min: 1000, fallback: 2400000 }),
        watchStdin: options['watch-stdin'] === true,
    };

    if (mode === 'model' && config.views.some((view) => !/^[a-z_]+$/.test(view.name) || !/^[a-z_]+$/.test(view.capture))) {
        errors.push('--views must be a comma list of view names, each name=captureView or a name');
    }

    if (mode === 'model' && config.views.length === 0) {
        errors.push('--views is empty');
    }

    return { config: errors.length === 0 ? config : null, errors };
}

/** The local fixture renderer never needs an application API or an external host. */
export function localCaptureRequestAllowed(url, origin) {
    try {
        const parsed = new URL(url);
        return parsed.origin === origin || ['blob:', 'data:'].includes(parsed.protocol);
    } catch { return false; }
}

/**
 * @param {string} text a comma list of views, each `name=captureView` (the file view_<name>.png, rendered by
 *                      Moto3DCapture.renderView(captureView)) or a bare name rendered under its own name
 * @return {{name: string, capture: string}[]}
 */
export function parseViews(text) {
    return String(text).split(',').map((entry) => entry.trim()).filter((entry) => entry !== '').map((entry) => {
        const equals = entry.indexOf('=');

        return equals === -1 ? { name: entry, capture: entry } : { name: entry.slice(0, equals).trim(), capture: entry.slice(equals + 1).trim() };
    });
}

/**
 * @param {string} event
 * @param {Object} fields
 * @return {string} one progress line: a JSON object with the protocol, the event and its fields, ended by a newline
 */
export function progressLine(event, fields = {}) {
    return JSON.stringify({ protocol: PROTOCOL, event, ...fields }) + '\n';
}

/**
 * @param {string} line
 * @return {Object|null} the event of a progress line of this protocol, null for any other line
 */
export function parseProgressLine(line) {
    const text = String(line).trim();

    if (!text.startsWith('{')) {
        return null;
    }

    try {
        const value = JSON.parse(text);

        return value !== null && typeof value === 'object' && value.protocol === PROTOCOL && typeof value.event === 'string' ? value : null;
    } catch {
        return null;
    }
}

/** @var {number} the longest message of a failed plan check: the error line carries at most 1000 characters */
const CHECK_MESSAGE_MAX = 900;

/**
 * Reads what window.Moto3DCapture.checkPlan() answered before any frame is rendered.
 *
 * @param {*} result {errors: [{code, path, message}], code?} — the problems of the contract, or what the executed plan contradicts, or the problems of a failing check layer of an execution or a sequence; `code`, when the page gives one, names the failure (execution_check_failed, execution_runtime_unsupported)
 * @return {{code: string, message: string}|null} the error that fails the export, null when the plan may be rendered
 */
export function planCheckFailure(result) {
    if (result === null || typeof result !== 'object' || !Array.isArray(result.errors)) {
        return { code: 'plan_check_missing', message: 'trang dựng 3D không trả kết quả kiểm tra kế hoạch (checkPlan)' };
    }

    if (result.errors.length === 0) {
        return null;
    }

    const lines = result.errors.map((error) => {
        const path = typeof error?.path === 'string' && error.path !== '' ? `${error.document === 'model' ? 'mô hình' : ''}${error.path}: ` : '';

        return `${path}${String(error?.message ?? 'lỗi không có mô tả').trim()} [${String(error?.code ?? '?')}]`;
    });
    const head = `${lines.length} lỗi — `;
    let message = head;
    let shown = 0;

    for (const line of lines) {
        const rest = lines.length - shown - 1;
        const tail = rest > 0 ? ` … và ${rest} lỗi khác` : '';
        const next = (shown === 0 ? '' : ' | ') + line;

        if (shown > 0 && (message + next + tail).length > CHECK_MESSAGE_MAX) {
            break;
        }

        message += shown === 0 ? next.slice(0, CHECK_MESSAGE_MAX - head.length - 24) : next;
        shown++;
    }

    if (shown < lines.length) {
        message += ` … và ${lines.length - shown} lỗi khác`;
    }

    const named = typeof result.code === 'string' && /^[a-z][a-z0-9_]*$/.test(result.code) ? result.code : null;

    return { code: named ?? (result.valid === false ? 'plan_invalid' : 'plan_check_failed'), message };
}

/**
 * @param {number} frame
 * @return {string} the file name of the key frame of a report (0-based): keyframe_%06d.png, the same picture as frame_%06d.png
 */
export function keyframeFileName(frame) {
    return `keyframe_${frameFileName(frame).slice('frame_'.length)}`;
}

/**
 * Reads the report the capture page gave for a run before it is written beside the frames.
 *
 * @param {*} report the value of window.Moto3DCapture.report()
 * @param {number} frames the pinned frame count of the run
 * @return {string|null} why it is not a report of that run — another format, layers that are not {ok, problems}, a key frame outside the frames or with another file name, samples outside the frames — null when it is one
 */
export function reportProblem(report, frames) {
    if (report === null || typeof report !== 'object' || Array.isArray(report)) {
        return 'the capture page gave no report object';
    }

    if (!REPORT_FORMATS.includes(report.format)) {
        return `the report is ${JSON.stringify(report.format)}, expected one of ${REPORT_FORMATS.join(', ')}`;
    }

    const layers = report.layers;

    if (layers === null || typeof layers !== 'object') {
        return 'the report has no layers';
    }

    for (const name of ['data', 'executable', 'performance']) {
        const layer = layers[name];

        if (layer === null || typeof layer !== 'object' || typeof layer.ok !== 'boolean' || !Array.isArray(layer.problems)) {
            return `the report layer ${name} is not {ok, problems}`;
        }
    }

    for (const [index, keyframe] of (Array.isArray(report.keyframes) ? report.keyframes : [null]).entries()) {
        if (keyframe === null || typeof keyframe !== 'object' || !Number.isInteger(keyframe.frame) || keyframe.frame < 0 || keyframe.frame >= frames) {
            return `key frame ${index} is not a frame of the run (0..${frames - 1})`;
        }

        if (keyframe.file !== keyframeFileName(keyframe.frame) || typeof keyframe.reason !== 'string' || keyframe.reason === '') {
            return `key frame ${index} (frame ${keyframe.frame}) names the file ${JSON.stringify(keyframe.file)} or no reason`;
        }
    }

    for (const [index, sample] of (Array.isArray(report.samples) ? report.samples : []).entries()) {
        if (sample === null || typeof sample !== 'object' || !Number.isInteger(sample.frame) || sample.frame < 0 || sample.frame >= frames || !Array.isArray(sample.problems)) {
            return `sample ${index} is not a frame of the run with its problems`;
        }
    }

    return null;
}

/**
 * @param {{keyframes: Array<{frame: number}>}} report a report reportProblem() accepts
 * @return {number[]} every frame a key frame of the report shows, once, in order
 */
export function keyframeFrames(report) {
    return [...new Set(report.keyframes.map((keyframe) => keyframe.frame))].sort((a, b) => a - b);
}

/**
 * Reads the end-state evidence the page answered (window.Moto3DCapture.endState): the state at the duration with, under
 * `last_frame`, the state of the last frame the executor rendered.
 *
 * @param {string} json
 * @param {number} frames the pinned frame count of the run
 * @return {string|null} why the evidence does not record the last rendered frame, null when it does
 */
export function endStateProblem(json, frames) {
    let value = null;

    try {
        value = JSON.parse(json);
    } catch {
        return 'the capture page did not answer endState() with JSON';
    }

    const last = value !== null && typeof value === 'object' ? value.last_frame : null;

    if (last === null || typeof last !== 'object' || last.state === null || typeof last.state !== 'object' || typeof last.t_ms !== 'number') {
        return 'the end state does not carry the state of the last rendered frame (last_frame)';
    }

    return last.frame === frames - 1 ? null : `the end state records frame ${last.frame} as the last one, the run rendered frame ${frames - 1}`;
}

/**
 * @param {number} index
 * @return {string} the file name of frame index (0-based), the pattern frame_%06d.png FFmpeg reads
 */
export function frameFileName(index) {
    if (!Number.isInteger(index) || index < 0 || index > 999999) {
        throw new RangeError(`frame index ${index} is outside 0..999999`);
    }

    return `frame_${String(index).padStart(6, '0')}.png`;
}

/**
 * @param {string} text the content of DevToolsActivePort in the user data dir of Chrome
 * @return {{port: number, path: string}|null} the port and the browser WebSocket path, null when the file is not complete yet
 */
export function parseDevToolsActivePort(text) {
    const lines = String(text).split(/\r?\n/).map((line) => line.trim()).filter((line) => line !== '');

    if (lines.length < 2 || !/^\d+$/.test(lines[0]) || !lines[1].startsWith('/devtools/browser/')) {
        return null;
    }

    const port = Number(lines[0]);

    return port > 0 && port < 65536 ? { port, path: lines[1] } : null;
}

/**
 * @param {string} chrome
 * @param {{userDataDir: string, width: number, height: number, flags?: string[]}} options
 * @return {string[]} the arguments that start a fresh headless Chrome with its own profile and a DevTools port chosen by the system
 */
export function chromeArguments({ userDataDir, width, height, flags = [] }) {
    return [
        '--headless=new',
        `--user-data-dir=${userDataDir}`,
        '--remote-debugging-port=0',
        '--remote-debugging-address=127.0.0.1',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-extensions',
        '--disable-background-networking',
        '--disable-background-timer-throttling',
        '--disable-backgrounding-occluded-windows',
        '--disable-renderer-backgrounding',
        '--disable-sync',
        '--disable-default-apps',
        '--disable-component-update',
        '--metrics-recording-only',
        '--mute-audio',
        '--hide-scrollbars',
        '--force-device-scale-factor=1',
        `--window-size=${width},${height}`,
        ...flags,
        'about:blank',
    ];
}

/**
 * @param {string} dataUrl
 * @param {string} mime
 * @return {Buffer|null} the bytes of a base64 data URL of that type, null for anything else
 */
export function decodeDataUrl(dataUrl, mime) {
    const prefix = `data:${mime};base64,`;

    if (typeof dataUrl !== 'string' || !dataUrl.startsWith(prefix)) {
        return null;
    }

    return Buffer.from(dataUrl.slice(prefix.length), 'base64');
}

/**
 * @param {Buffer} bytes
 * @return {{width: number, height: number}|null} the size a PNG declares in its IHDR chunk, null when the bytes are no PNG
 */
export function pngSize(bytes) {
    const signature = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

    if (!Buffer.isBuffer(bytes) || bytes.length < 33 || signature.some((byte, index) => bytes[index] !== byte) || bytes.toString('ascii', 12, 16) !== 'IHDR') {
        return null;
    }

    return { width: bytes.readUInt32BE(16), height: bytes.readUInt32BE(20) };
}

/**
 * @param {Buffer} bytes
 * @return {string|null} why the bytes are not one binary glTF 2.0 file of their own length, null when they are
 */
export function glbProblem(bytes) {
    if (!Buffer.isBuffer(bytes) || bytes.length < 20) {
        return 'GLB is shorter than its header';
    }

    if (bytes.readUInt32LE(0) !== 0x46546c67) {
        return 'GLB does not start with glTF';
    }

    if (bytes.readUInt32LE(4) !== 2) {
        return `GLB version ${bytes.readUInt32LE(4)}, expected 2`;
    }

    if (bytes.readUInt32LE(8) !== bytes.length) {
        return `GLB header declares ${bytes.readUInt32LE(8)} bytes, file has ${bytes.length}`;
    }

    return null;
}

/**
 * @param {*} details exceptionDetails of a CDP Runtime.evaluate result
 * @return {string} the message of the exception thrown in the page
 */
export function exceptionText(details) {
    if (details === null || typeof details !== 'object') {
        return 'unknown page error';
    }

    const description = details.exception?.description ?? details.exception?.value ?? null;

    return String(description ?? details.text ?? 'unknown page error').split('\n').slice(0, 4).join(' | ').slice(0, 600);
}
