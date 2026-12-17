import { EnvironmentViewer } from './environment-viewer.js';

/**
 * The tab "Môi trường" of the screen "Tạo Tài Sản 3D": picks a background, loads the built environment of its place once and
 * shows it. Nothing here is stored: the view, the layers and the camera a person looks from stay on the page.
 */

/** @var {?{host:HTMLElement, viewer:?EnvironmentViewer, url:?string, asked:number}} the tab on the page */
let tab = null;

/** @var {Map<string, Promise<object>>} the built environments read since the page was opened, by address: a build never changes */
const documents = new Map();

/**
 * @param {string} url
 * @return {Promise<object>} LocationEnvironmentService::document()
 */
function load(url) {
    if (!documents.has(url)) {
        documents.set(url, fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(async (response) => {
            const answer = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(answer.message || `Máy chủ trả lỗi ${response.status}.`);
            return answer;
        }));
        documents.get(url).catch(() => documents.delete(url));
    }
    return documents.get(url);
}

/**
 * @param {object} at what the viewer looks at (EnvironmentViewer onView)
 * @return {string}
 */
function sentence(at) {
    if (at.view === 'plate') return `${at.background} — đúng camera đã ghim, khung nền nguyên vẹn.`;
    if (at.view === 'top') return 'Nhìn từ trên xuống, phía bắc ở trên. Trần được ẩn để thấy mặt bằng.';
    const metres = (value) => value.toFixed(1);
    return `Xem thử: máy ở x ${metres(at.position[0])} · y ${metres(-at.position[2])} · cao ${metres(at.position[1])} m, nhìn về ${Math.round((at.bearing_deg + 360) % 360)}° tính từ hướng bắc. Góc này không được lưu.`;
}

/**
 * @param {string} name
 * @param {string} value
 * @return {void}
 */
function remember(name, value) {
    const here = new URL(window.location.href);
    here.searchParams.set(name, value);
    window.history.replaceState(null, '', here);
}

/**
 * @param {HTMLButtonElement} button a background of the list
 * @return {Promise<void>}
 */
async function openBackground(button) {
    const { host } = tab;
    const id = button.dataset.envBg;
    const url = button.dataset.envUrl || null;
    const line = host.querySelector('[data-env-line]');
    const asked = ++tab.asked;
    host.querySelectorAll('[data-env-bg]').forEach((row) => row.classList.toggle('on', row === button));
    host.querySelectorAll('[data-env-info]').forEach((row) => { row.hidden = row.dataset.envInfo !== id; });
    remember('bg', id);
    if (url === null) {
        if (tab.viewer) tab.viewer.dispose();
        Object.assign(tab, { viewer: null, url: null });
        line.textContent = 'Địa điểm này chưa có bản dựng đạt — bấm “Dựng mặt bằng 3D” ở trên.';
        return;
    }
    line.textContent = 'Đang tải mặt bằng…';
    try {
        const data = await load(url);
        if (tab === null || tab.host !== host || tab.asked !== asked) return;
        if (tab.url !== url) {
            if (tab.viewer) tab.viewer.dispose();
            tab.url = url;
            tab.viewer = new EnvironmentViewer(host.querySelector('[data-env-stage]'), { ...data, onView: (at) => { line.textContent = sentence(at); } });
            host.querySelectorAll('[data-env-guide]').forEach((box) => tab.viewer.guide(box.dataset.envGuide, box.checked));
        }
        tab.viewer.open(id);
        // A floor plan without pinned cameras has no plate to go back to and no crop to show.
        host.querySelectorAll('[data-env-pinned]').forEach((part) => { part.hidden = tab.viewer.pinned === null; });
        mark(tab.viewer.view);
    } catch (error) {
        if (tab !== null && tab.asked === asked) line.textContent = `Không mở được mặt bằng: ${error.message}`;
    }
}

/**
 * @param {string} view
 * @return {void}
 */
function mark(view) {
    tab.host.querySelectorAll('[data-env-view]').forEach((button) => button.classList.toggle('on', button.dataset.envView === view));
}

/**
 * Wires the tab of the page, again after its content was drawn again.
 * @return {void}
 */
export function mountEnvironmentTab() {
    const host = document.querySelector('[data-env]');
    if (tab !== null && tab.host === host) return;
    if (tab !== null && tab.viewer) tab.viewer.dispose();
    tab = host === null ? null : { host, viewer: null, url: null, asked: 0 };
    if (tab === null) return;
    host.addEventListener('click', (event) => {
        const background = event.target.closest('[data-env-bg]');
        const view = event.target.closest('[data-env-view]');
        if (background) openBackground(background);
        if (view && tab.viewer) {
            tab.viewer.setView(view.dataset.envView);
            mark(view.dataset.envView);
        }
    });
    host.addEventListener('change', (event) => {
        if (event.target.matches('[data-env-guide]') && tab.viewer) tab.viewer.guide(event.target.dataset.envGuide, event.target.checked);
    });
    const first = host.querySelector(`[data-env-bg="${CSS.escape(host.dataset.envOpen)}"]`) || host.querySelector('[data-env-bg]');
    if (first) openBackground(first);
}
