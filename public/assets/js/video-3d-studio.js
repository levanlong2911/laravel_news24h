/**
 * Block "Dựng video 3D" of the screen "Tham chiếu 3D" (partial moto-3d-studio-panel): a form-based editor of a studio draft
 * (format studio-draft; compiled by public/assets/js/moto3d/studio-scenes.js on the server), its preview with the engine's
 * player (preview-player.js, scene by scene, with the look of the scene), its revisions and its renders. Every call goes to
 * Video3DStudioController (JSON). Nothing here decides what a scene means: the server compiles and checks it.
 */
import { interactionEditor, editInteraction, addInteractionItem } from './moto3d/studio-interaction-editor.js';
import { motionForAspect } from './moto3d/camera-shots.js';
import { studioEffects } from './moto3d/studio-effects-policy.js';
import { kitOf, projectKit } from './moto3d/studio-scenes.js';
const root = document.getElementById('m3d-studio');
if (root) {
    const base = root.dataset.studioUrl;
    const engineUrl = root.dataset.engineUrl;
    const app = root.querySelector('[data-studio-app]');
    const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    let state = null;
    let current = null;
    let dirty = false;
    let message = { text: '', kind: '' };
    let preview = { shots: [], index: 0, handle: null, playing: false, time: 0 };
    let poll = null;
    let renderChoice = null;
    let openSequence = 0;
    let previewSequence = 0;
    const revisionCache = new Map();

    function resetPreview(shots = []) {
        previewSequence++;
        preview.handle?.destroy();
        preview = { shots, index: 0, handle: null, playing: false, time: 0 };
    }

    async function readRevision(studioId, revisionId) {
        const key = `${studioId}:${revisionId}`;
        if (!revisionCache.has(key)) {
            const pending = call('GET', `/${studioId}/revisions/${revisionId}`).then((data) => data.revision);
            revisionCache.set(key, pending);
            pending.catch(() => revisionCache.delete(key));
        }
        return revisionCache.get(key);
    }

    function drawRenderPanel() {
        const host = app.querySelector('[data-studio-renders]');
        if (host) host.innerHTML = drawRenders();
    }

    async function selectRenderRevision(revisionId, redraw = true) {
        const studioId = current.studio.id;
        renderChoice.revision = revisionId;
        renderChoice.scope = 'all';
        renderChoice.scenes = [];
        renderChoice.ready = false;
        renderChoice.error = null;
        if (redraw) drawRenderPanel();
        let revision;
        try {
            revision = await readRevision(studioId, revisionId);
        } catch (error) {
            if (current?.studio.id === studioId && renderChoice.revision === revisionId) {
                renderChoice.error = error.message;
                if (redraw) drawRenderPanel();
            }
            return;
        }
        if (current?.studio.id !== studioId || renderChoice.revision !== revisionId) return;
        renderChoice.scenes = revision.draft.scenes.map((scene) => ({ id: scene.id, label: scene.label }));
        renderChoice.ready = true;
        if (redraw) drawRenderPanel();
    }

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const option = (value, label, selected, disabled = false, title = '') => `<option value="${esc(value)}"${String(value) === String(selected) ? ' selected' : ''}${disabled ? ' disabled' : ''}${title ? ` title="${esc(title)}"` : ''}>${esc(label)}</option>`;
    const seconds = (ms) => Math.round((ms || 0) / 100) / 10;

    async function call(method, path, body) {
        const response = await fetch(base + path, {
            method, credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(data.message || (data.errors ? Object.values(data.errors).flat().join(' ') : `Lỗi ${response.status}`));
            error.status = response.status;
            throw error;
        }
        return data;
    }

    function say(text, kind = '') { message = { text, kind }; draw(); }

    async function load() {
        try {
            state = await call('GET', '');
            if (state.studios.length) await open(state.studios[0].id); else draw();
        } catch (error) { app.innerHTML = `<div class="m3d-line warn">${esc(error.message)}</div>`; }
    }

    async function open(id) {
        const sequence = ++openSequence;
        if (poll) clearTimeout(poll);
        const data = await call('GET', `/${id}`);
        if (sequence !== openSequence) return;
        resetPreview();
        current = { studio: data.studio, draft: data.studio.draft, revisions: data.revisions, renders: data.renders };
        dirty = false;
        renderChoice = { revision: null, output: current.draft.output.preset, scope: 'all', scenes: [], ready: false };
        if (current.revisions.length) await selectRenderRevision(current.revisions[0].id, false);
        if (sequence !== openSequence) return;
        draw();
        watchRenders();
    }

    const cat = () => state.catalogs;
    const kits = () => cat().studio.kits;
    const places = () => state.project_environments.items;
    /** What a scene plays in; a choice that is no longer the approved one has no marks and no things to pick until it is chosen again. */
    const setOf = (scene) => kitOf(scene, cat().studio, { environments: places() }) || { gone: true, label: '', marks: {}, components: [], place: { supports: [] } };
    const profile = () => cat().camera.subject_profiles.motorcycle;
    const presetOf = (id) => cat().camera.presets.find((p) => p.id === id);

    function draw() {
        if (!state) return;
        const effectsOpen = app.querySelector('[data-fx-panel]')?.open;
        const livePreview = preview.handle && app.querySelector('[data-preview-host]');
        const studios = state.studios.map((s) => option(s.id, s.title, current && current.studio.id)).join('');
        let html = `<div class="st-row"><label>Bản dựng<select data-act="pick"><option value="">— chọn —</option>${studios}</select></label>
            <button type="button" class="vp-btn sm" data-act="create">+ Bản dựng mới</button></div>`;
        if (message.text) html += `<div class="st-msg ${message.kind}">${esc(message.text)}</div>`;
        if (current) html += drawStudio();
        app.innerHTML = html;
        if (effectsOpen && app.querySelector('[data-fx-panel]')) app.querySelector('[data-fx-panel]').open = true;
        if (livePreview) app.querySelector('[data-preview-host]')?.replaceWith(livePreview);
        else if (current && preview.shots.length) mountPreview().catch((error) => {
            const host = app.querySelector('[data-preview-host]');
            if (host) host.textContent = `Không dựng được cảnh: ${error.message}`;
        });
    }

    function drawStudio() {
        const d = current.draft;
        const outputs = Object.entries(cat().studio.outputs).map(([id, o]) => option(id, o.label, d.output.preset)).join('');
        const looks = Object.entries(cat().studio.looks).map(([id, l]) => option(id, l.label, d.look)).join('');
        let html = `<div class="st-card"><div class="st-row">
            <label>Tên<input type="text" data-field="title" value="${esc(d.title)}" size="40"></label>
            <label>Đầu ra (khi xem thử)<select data-field="output">${outputs}</select></label>
            <label>Kiểu hình<select data-field="look">${looks}</select></label>
            <span class="m3d-line dim">phiên bản nháp ${current.studio.draft_version}${dirty ? ' · chưa lưu' : ''}</span></div>`;
        html += drawEffects(d) + drawMaterials(d) + '</div>';
        html += drawTimeline(d);
        d.scenes.forEach((scene, i) => { html += drawScene(scene, i, d.scenes.length); });
        html += `<div class="st-row"><button type="button" class="vp-btn sm" data-act="add-scene">+ Thêm cảnh</button></div>
            <div class="st-row">
            <button type="button" class="vp-btn" data-act="save">Lưu bản nháp</button>
            <button type="button" class="vp-btn" data-act="check">Kiểm tra</button>
            <button type="button" class="vp-btn" data-act="preview">Xem thử</button>
            <button type="button" class="vp-btn" data-act="revision">Lưu phiên bản</button></div>`;
        html += drawPreview() + `<div data-studio-renders>${drawRenders()}</div>`;
        return html;
    }

    function drawEffects(d) {
        const defaults = cat().studio.looks[d.look]?.postprocess;
        if (!defaults) return '';
        let policy;
        try { policy = studioEffects(defaults, d.postprocess); }
        catch (error) { return `<div class="st-msg error">${esc(error.message)} <button type="button" data-act="fx-reset">Khôi phục hậu kỳ theo kiểu hình</button></div>`; }
        const field = (path, label, min, max, step) => {
            const [group, key] = path.split('.');
            return `<label>${label}<input type="number" data-fx="${path}" min="${min}" max="${max}" step="${step}" value="${policy[group][key]}"></label>`;
        };
        return `<details data-fx-panel><summary>Hậu kỳ: quầng sáng và tối viền</summary><div class="st-row">
            <label><input type="checkbox" data-fx="bloom.enabled" ${policy.bloom.enabled ? 'checked' : ''}>Quầng sáng Bloom</label>
            ${field('bloom.strength', 'Mức sáng lan', 0, 2, 0.05)}${field('bloom.threshold', 'Ngưỡng vùng sáng', 0, 10, 0.1)}${field('bloom.radius', 'Độ lan', 0.5, 6, 0.5)}
            <label><input type="checkbox" data-fx="vignette.enabled" ${policy.vignette.enabled ? 'checked' : ''}>Tối viền Vignette</label>
            ${field('vignette.strength', 'Mức tối viền', 0, 0.8, 0.02)}
            <button type="button" class="vp-btn sm" data-act="fx-reset">Theo kiểu hình</button></div>
            <div class="m3d-line dim">Hiệu ứng dùng chung khi xem thử và xuất video. Chỉnh xong chọn Xem thử để cập nhật hình.</div></details>`;
    }

    function drawMaterials(d) {
        if (d.look !== 'design_materials') return '';
        const kinds = Object.keys((cat().studio.material_defaults.motorcycle || {}).kinds || {});
        const targets = [...profile().focus.map((f) => [`focus:${f.id}`, `Điểm nhấn: ${f.label}`]), ...kinds.map((k) => [`kind:${k}`, `Loại part: ${k}`])];
        const materials = Object.entries(cat().studio.materials);
        const rows = (d.materials || []).map((m, i) => `<div class="st-row">
            <select data-mat="${i}" data-key="target">${targets.map(([v, l]) => option(v, l, m.target)).join('')}</select>
            <select data-mat="${i}" data-key="material_id">${materials.map(([id, x]) => option(id, x.label, m.material_id)).join('')}</select>
            <label>Màu riêng<input type="color" data-mat="${i}" data-key="color" value="${esc(m.color || cat().studio.materials[m.material_id].color)}"></label>
            <button type="button" class="vp-btn sm" data-act="mat-remove" data-i="${i}">Xóa</button></div>`).join('');
        return `<div class="st-sub"><b>Gán vật liệu</b> <span class="m3d-line dim">Part không được gán giữ vật liệu của mô hình lấy từ thiết kế; mô hình dựng theo mẫu cũ dùng bảng mặc định theo loại part (ghi là giả định khi lưu). Gán cho một part chỉ đổi vật liệu chính của nó, chi tiết nhỏ giữ nguyên.</span>${rows}
            <button type="button" class="vp-btn sm" data-act="mat-add">+ Gán vật liệu</button></div>`;
    }

    function drawTimeline(d) {
        const total = d.scenes.reduce((s, x) => s + (x.duration_ms || 0), 0) || 1;
        const bars = d.scenes.map((scene, i) => {
            const actions = [...(scene.actions || []), ...(scene.interactions || [])].map((a) => `<span class="st-tl-action" style="left:${(a.start_ms / scene.duration_ms) * 100}%;width:${((a.end_ms - a.start_ms) / scene.duration_ms) * 100}%" title="${esc(a.actor)} · ${esc(a.kind || a.behavior_id)}"></span>`).join('');
            return `<div class="st-tl-scene" data-act="focus-scene" data-i="${i}" style="width:${(scene.duration_ms / total) * 100}%" title="${esc(scene.label)}">${esc(scene.id)} · ${seconds(scene.duration_ms)}s${actions}</div>`;
        }).join('');
        return `<div class="m3d-line dim">Timeline: ${seconds(total)} giây, ${d.scenes.length} cảnh nối bằng cắt cảnh; vạch vàng là hành động của nhân vật.</div><div class="st-timeline">${bars}</div>`;
    }

    function drawScene(scene, i, count) {
        const kit = setOf(scene);
        const marks = Object.keys(kit.marks || {});
        const source = scene.environment ? `place:${scene.environment.background}` : scene.kit;
        const own = Object.entries(places()).map(([id, p]) => option(`place:${id}`, `${p.label} · bản dựng rev ${p.pin.revision}`, kit.gone ? '' : source)).join('');
        const kitOptions = `${kit.gone ? option('', `${scene.environment.background} — bản đã chọn không còn dùng, chọn lại`, '', true) : ''}<optgroup label="Bối cảnh mẫu">${Object.entries(kits()).map(([id, k]) => option(id, k.label, source)).join('')}</optgroup>`
            + `<optgroup label="Bối cảnh dự án">${own || option('', state.project_environments.problem || 'chưa có mặt bằng được duyệt', '-', true)}</optgroup>`;
        const lights = scene.environment ? option('', 'Theo ảnh nền của dự án', '') : Object.entries(cat().studio.light_sets).map(([id, l]) => option(id, l.label + (l.kits.includes(scene.kit) ? '' : ' (không hợp bối cảnh)'), scene.light_set || kit.default_lights, !l.kits.includes(scene.kit))).join('');
        const v = scene.vehicle || { present: false };
        const motion = v.motion || null;
        let html = `<div class="st-card" id="st-scene-${i}"><h4><input type="text" data-scene="${i}" data-key="label" value="${esc(scene.label)}" size="28"> <span class="m3d-line dim">${esc(scene.id)}</span>
            <span style="margin-left:auto"></span>
            <button type="button" class="vp-btn sm" data-act="up" data-i="${i}" ${i === 0 ? 'disabled' : ''}>↑</button>
            <button type="button" class="vp-btn sm" data-act="down" data-i="${i}" ${i === count - 1 ? 'disabled' : ''}>↓</button>
            <button type="button" class="vp-btn sm" data-act="dup" data-i="${i}">Nhân đôi</button>
            <button type="button" class="vp-btn sm" data-act="del" data-i="${i}" ${count === 1 ? 'disabled' : ''}>Xóa</button></h4>
            <div class="st-row"><label>Thời lượng (giây)<input type="number" step="0.1" min="1" max="60" data-scene="${i}" data-key="duration_s" value="${seconds(scene.duration_ms)}"></label>
            <label>Bối cảnh<select data-scene="${i}" data-key="kit">${kitOptions}</select></label>
            <label>Ánh sáng<select data-scene="${i}" data-key="light_set"${scene.environment ? ' disabled' : ''}>${lights}</select></label>
            <span class="m3d-line dim">${esc(kit.level || '')}</span></div>`;
        if (!scene.environment) html += `<div class="st-row"><label>Tỉ lệ mặt bằng bối cảnh (0,8–2)<input type="number" step="0.1" min="0.8" max="2" data-scene="${i}" data-key="kit_scale" value="${scene.kit_scale || 1}"></label></div>`;
        html += `<div class="st-sub"><b>Xe</b><div class="st-row">
            <label><span>Có xe</span><input type="checkbox" data-scene="${i}" data-key="vehicle.present" ${v.present ? 'checked' : ''}></label>
            <label>Chuyển động<select data-scene="${i}" data-key="vehicle.mode"${v.present ? '' : ' disabled'}>${option('rest', 'Đứng yên', motion ? 'route' : 'rest')}${option('route', 'Chạy theo đường', motion ? 'route' : 'rest')}</select></label>`;
        if (v.present && !motion) {
            html += placeFields(`${i}`, 'vehicle', v, marks) + `<label>Hướng (độ)<input type="number" data-scene="${i}" data-key="vehicle.heading_deg" value="${v.heading_deg || 0}"></label>`;
        } else if (v.present && motion) {
            const path = motion.path || [kit.marks[motion.from || 'start'] || [0, 0, -10], kit.marks[motion.to || 'stop'] || [0, 0, 10]].map((p) => [p[0], p[2]]);
            html += `<label>Tốc độ (m/s)<input type="number" step="0.5" data-scene="${i}" data-key="vehicle.motion.speed_mps" value="${motion.speed_mps}"></label>
                <label>Tốc độ đầu<input type="number" step="0.5" data-scene="${i}" data-key="vehicle.motion.start_mps" value="${motion.start_mps ?? 0}"></label>
                <label><span>Dừng cuối cảnh</span><input type="checkbox" data-scene="${i}" data-key="vehicle.motion.stop" ${motion.stop ? 'checked' : ''}></label></div>
                <div class="st-row"><b>Đường đi (m)</b>${path.map((p, k) => `<span>#${k + 1} x<input type="number" step="0.5" data-path="${i}:${k}:0" value="${p[0]}" style="width:64px"> z<input type="number" step="0.5" data-path="${i}:${k}:1" value="${p[1]}" style="width:64px">${path.length > 2 ? `<button type="button" class="vp-btn sm" data-act="path-del" data-i="${i}" data-k="${k}">×</button>` : ''}</span>`).join(' ')}
                <button type="button" class="vp-btn sm" data-act="path-add" data-i="${i}">+ Điểm</button>`;
        }
        html += '</div></div>' + drawProps(scene, i, kit) + drawPeople(scene, i, marks) + interactionEditor(scene, i, cat().interactions, kit, state.model_points || []) + drawCamera(scene, i) + '</div>';
        return html;
    }

    /** A mark of the kit, or a point of its own (x, z in metres). */
    function placeFields(where, key, spec, marks) {
        const custom = Array.isArray(spec.position);
        const select = `<label>Vị trí<select data-place="${where}" data-key="${key}">${marks.map((m) => option(m, m, custom ? '' : (spec.mark || 'center'))).join('')}${option('custom', 'Tọa độ riêng', custom ? 'custom' : '')}</select></label>`;
        if (!custom) return select;
        const p = spec.position.length === 3 ? [spec.position[0], spec.position[2]] : spec.position;
        return `${select}<label>x (m)<input type="number" step="0.1" data-coord="${where}:${key}:0" value="${p[0]}"></label><label>z (m)<input type="number" step="0.1" data-coord="${where}:${key}:1" value="${p[1]}"></label>`;
    }

    /** @return {string[]} the component types the template of a set can build */
    const supportsOf = (kit) => (kit.place || (cat().environment.templates || []).find((t) => t.template_id === kit.template_id) || { supports: [] }).supports;

    /** Objects of the scene placed on the set: components of the environment catalogue the template of the kit supports. */
    function drawProps(scene, i, kit) {
        const types = supportsOf(kit).filter((t) => !['floor', 'wall', 'door', 'window'].includes(t));
        const rows = (scene.props || []).map((p, k) => `<div class="st-row">${esc(p.id)}
            <select data-prop="${i}:${k}" data-key="type">${types.map((t) => option(t, t, p.type)).join('')}</select>
            <label>x<input type="number" step="0.1" data-prop="${i}:${k}" data-key="x" value="${p.position[0]}"></label>
            <label>y<input type="number" step="0.01" data-prop="${i}:${k}" data-key="y" value="${p.position[1]}"></label>
            <label>z<input type="number" step="0.1" data-prop="${i}:${k}" data-key="z" value="${p.position[2]}"></label>
            <label>Hướng (độ)<input type="number" data-prop="${i}:${k}" data-key="heading_deg" value="${p.heading_deg || 0}"></label>
            <label>Dài<input type="number" step="0.05" data-prop="${i}:${k}" data-key="sx" value="${p.size[0]}"></label>
            <label>Cao<input type="number" step="0.05" data-prop="${i}:${k}" data-key="sy" value="${p.size[1]}"></label>
            <label>Rộng<input type="number" step="0.05" data-prop="${i}:${k}" data-key="sz" value="${p.size[2]}"></label>
            <button type="button" class="vp-btn sm" data-act="prop-del" data-i="${i}" data-k="${k}">Xóa</button></div>`).join('');
        return `<div class="st-sub"><b>Đạo cụ của cảnh</b> <span class="m3d-line dim">vật của thư viện bối cảnh mà mẫu ${esc(kit.template_id || '')} cho phép; được kiểm tra va chạm và che khuất như vật của bối cảnh</span>${rows}
            <button type="button" class="vp-btn sm" data-act="prop-add" data-i="${i}" ${types.length ? '' : 'disabled'}>+ Đạo cụ</button></div>`;
    }

    function drawPeople(scene, i, marks) {
        const people = scene.characters || [];
        const actions = Object.entries(cat().studio.actions);
        const subjects = [['vehicle', 'Xe'], ...profile().focus.map((f) => [`focus:${f.id}`, f.label])];
        let html = '<div class="st-sub"><b>Nhân vật và hành động</b>';
        html += people.map((p, k) => `<div class="st-row">${esc(p.id)}
            <label>Mẫu nhân vật<select data-person="${i}:${k}" data-key="asset">${option('character.neutral_male', 'Nam', p.asset || 'character.neutral_male')}${option('character.neutral_female', 'Nữ', p.asset || 'character.neutral_male')}</select></label>
            ${placeFields(`${i}:${k}`, 'person', p, marks)}
            <label>Hướng (độ)<input type="number" data-person="${i}:${k}" data-key="heading_deg" value="${p.heading_deg || 0}"></label>
            <button type="button" class="vp-btn sm" data-act="person-del" data-i="${i}" data-k="${k}">Xóa</button></div>`).join('');
        html += (scene.actions || []).map((a, k) => {
            const def = cat().studio.actions[a.kind] || {};
            let target = '';
            if (def.target === 'mark') target = placeFields(`${i}:${k}`, 'walk', { mark: a.target, position: a.target_position }, marks);
            else if (def.target === 'subject') target = `<select data-action="${i}:${k}" data-key="target">${subjects.map(([v, l]) => option(v, l, a.target)).join('')}</select>`;
            else if (def.target === 'heading') target = `<input type="number" data-action="${i}:${k}" data-key="heading_deg" value="${a.heading_deg || 0}" title="hướng (độ)">`;
            if (a.kind === 'tap') target += `<label>Điểm chạm<select data-action="${i}:${k}" data-key="contact_point">${option('', '— chọn điểm trong phần tương tác —', a.contact_point || '')}${(scene.interaction_points || []).map((p) => option(p.id, p.id, a.contact_point)).join('')}</select></label>`;
            return `<div class="st-row">
                <select data-action="${i}:${k}" data-key="actor">${people.map((p) => option(p.id, p.id, a.actor)).join('')}</select>
                <select data-action="${i}:${k}" data-key="kind">${actions.map(([id, x]) => option(id, x.label + (x.ready ? '' : ' (chưa sẵn sàng)'), a.kind, !x.ready, x.reason || '')).join('')}</select>
                ${target}
                <label>Từ (s)<input type="number" step="0.1" data-action="${i}:${k}" data-key="start_s" value="${seconds(a.start_ms)}"></label>
                <label>Tới (s)<input type="number" step="0.1" data-action="${i}:${k}" data-key="end_s" value="${seconds(a.end_ms)}"></label>
                <button type="button" class="vp-btn sm" data-act="action-del" data-i="${i}" data-k="${k}">Xóa</button></div>`;
        }).join('');
        html += `<div class="st-row"><button type="button" class="vp-btn sm" data-act="person-add" data-i="${i}">+ Nhân vật</button>
            <button type="button" class="vp-btn sm" data-act="action-add" data-i="${i}" ${people.length ? '' : 'disabled'}>+ Hành động</button></div></div>`;
        return html;
    }

    function drawCamera(scene, i) {
        const c = scene.camera || {};
        const custom = c.custom ? `custom:${(state.presets.find((p) => p.base === c.custom.base && JSON.stringify(p.settings) === JSON.stringify(c.custom)) || {}).id || ''}` : null;
        const presets = cat().camera.presets.map((p) => option(p.id, `${p.label} (${p.id})`, custom || c.preset)).join('')
            + state.presets.map((p) => option(`custom:${p.id}`, `Mẫu riêng: ${p.label}`, custom || c.preset)).join('');
        const p = presetOf(c.custom ? c.custom.base : c.preset) || cat().camera.presets[0];
        const output = cat().studio.outputs[current.draft.output.preset];
        const aspect = output.width / output.height;
        const effective = { ...p, motion: motionForAspect(p, aspect) };
        const aims = [['subject', 'Toàn chủ thể'], ['all', 'Xe và nhân vật'], ...profile().focus.map((f) => [f.id, `Điểm nhấn: ${f.label}`]), ...(scene.characters || []).map((x) => [`character:${x.id}`, `Nhân vật ${x.id}`]),
            ...[...(setOf(scene).components || []), ...(scene.props || [])].filter((x) => !['floor', 'wall'].includes(x.type)).map((x) => [`object:${x.id}`, `Vật thể ${x.id} · ${x.type}`])];
        if (c.aim && !aims.some(([id]) => id === c.aim)) aims.push([c.aim, `Chủ thể không còn tồn tại: ${c.aim} — chọn lại`]);
        const sizes = p.sizes.map((s) => option(s, cat().camera.shot_sizes[s].label, c.size || p.default_size)).join('');
        const tempos = Object.entries(cat().camera.tempos).map(([id, t]) => option(id, t.label, c.tempo || 'standard')).join('');
        return `<div class="st-sub"><b>Camera</b> <span class="m3d-line dim">${esc(p.description)}${aspect < 1 && p.portrait ? ' Gợi ý bố cục dọc; góc nhập tay được ưu tiên.' : ''}</span><div class="st-row">
            <label>Preset<select data-scene="${i}" data-key="camera.preset">${presets}</select></label>
            <label>Nhắm vào<select data-scene="${i}" data-key="camera.aim">${aims.map(([v, l]) => option(v, l, c.aim || 'subject')).join('')}</select></label>
            <label>Cỡ cảnh<select data-scene="${i}" data-key="camera.size">${sizes}</select></label>
            <label>Nhịp<select data-scene="${i}" data-key="camera.tempo">${tempos}</select></label>
            <label>Phía<select data-scene="${i}" data-key="camera.side">${option('left', 'Trái', c.side || 'left')}${option('right', 'Phải', c.side || 'left')}</select></label>
            <label>Tiêu cự (mm)<input type="number" min="8" max="300" data-scene="${i}" data-key="camera.lens_mm" value="${c.lens_mm || ''}" placeholder="${p.lens_mm}"></label>
            ${paramFields(i, effective, c)}
            <button type="button" class="vp-btn sm" data-act="save-preset" data-i="${i}">Lưu làm mẫu riêng</button></div></div>`;
    }


    /** @var {Object<string, string>} the labels of the parameters of the presets */
    const PARAM_LABELS = { azimuth_deg: "Phương vị (độ)", elevation_deg: "Góc ngẩng (độ)", azimuth_from_deg: "Phương vị đầu (độ)", azimuth_to_deg: "Phương vị cuối (độ)",
        elevation_from_deg: "Góc ngẩng đầu (độ)", elevation_to_deg: "Góc ngẩng cuối (độ)", distance_from: "Khoảng cách đầu (×)", distance_to: "Khoảng cách cuối (×)", distance: "Khoảng cách (×)",
        along_from: "Lướt từ (× chiều dài)", along_to: "Lướt tới (× chiều dài)", slice_share: "Lát quét (× chiều cao)", direction: "Chiều quét", step_deg: "Bước cung (độ)",
        end_size: "Cỡ cảnh cuối", screen_up: "Phía trên khung", screen_up_deg: "Xoay hướng ảnh từ trên (độ)", look_ground_share: "Điểm nhìn trên nền (×)", floor_share: "Độ cao máy (× chiều cao chủ thể)", min_m: "Độ cao tối thiểu (m)" };
    const PARAM_CHOICES = { direction: [["up", "Từ dưới lên"], ["down", "Từ trên xuống"]], screen_up: [["front", "Phía trước chủ thể"], ["rear", "Phía sau chủ thể"]], end_size: [["wide", "Toàn"], ["medium", "Trung"], ["close", "Cận"]] };

    /** Every parameter of the preset as its own field: a number, a choice, or the fields of a nested group; empty keeps the preset value. */
    function paramFields(i, preset, camera) {
        const given = camera.params || {};
        const field = (path, def, value) => {
            const name = path.split(".").pop();
            const label = esc(PARAM_LABELS[name] || name);
            if (PARAM_CHOICES[name]) return `<label>${label}<select data-cparam="${i}" data-key="${path}">${option("", `mặc định (${def})`, value ?? "")}${PARAM_CHOICES[name].map(([v, l]) => option(v, l, value ?? "")).join("")}</select></label>`;
            const hint = def === "focus" ? "theo điểm nhấn" : def;
            return `<label>${label}<input type="number" step="any" data-cparam="${i}" data-key="${path}" value="${value ?? ""}" placeholder="${esc(hint)}" style="width:90px"></label>`;
        };
        const out = [];
        for (const [key, def] of Object.entries(preset.motion)) {
            if (key === "type") continue;
            if (def && typeof def === "object") {
                for (const [sub, subDef] of Object.entries(def)) {
                    if (subDef && typeof subDef === "object") for (const [leaf, leafDef] of Object.entries(subDef)) out.push(field(`${key}.${sub}.${leaf}`, leafDef, ((given[key] || {})[sub] || {})[leaf]));
                    else out.push(field(`${key}.${sub}`, subDef, (given[key] || {})[sub]));
                }
            } else out.push(field(key, def, given[key]));
        }
        return out.length ? `</div><div class="st-row"><b>Tham số</b>${out.join("")}` : "";
    }

    function drawPreview() {
        if (!preview.shots.length) return '<div class="st-row"><span class="m3d-line dim">Bấm “Xem thử” để dựng các cảnh bằng engine và xem từng cảnh qua camera của nó.</span></div>';
        const scenes = preview.shots.map((s, k) => option(k, `${s.shot_id} · ${s.label}`, preview.index)).join('');
        return `<div class="st-card"><div class="st-row"><b>Xem thử</b><select data-act="preview-scene">${scenes}</select>
            <button type="button" class="vp-btn sm" data-act="play">${preview.playing ? 'Tạm dừng' : 'Phát'}</button>
            <button type="button" class="vp-btn sm" data-act="rewind">Về đầu</button>
            <input type="range" min="0" max="${preview.shots[preview.index].plan.output.duration_ms}" step="10" value="${Math.round(preview.time || 0)}" data-scrub style="width:320px" title="Tua tới thời điểm bất kỳ">
            <span class="m3d-line dim" data-preview-time>${seconds(preview.time)} / ${seconds(preview.shots[preview.index].plan.output.duration_ms)} s</span></div>
            <div class="st-viewer" data-preview-host></div></div>`;
    }

    function drawRenders() {
        const revisions = current.revisions;
        if (!revisions.length) return '<div class="st-card"><b>Render</b><div class="m3d-line dim">Lưu một phiên bản trước khi render: render chỉ đọc phiên bản đã lưu.</div></div>';
        const outputs = Object.entries(cat().studio.outputs).map(([id, o]) => option(id, o.label, renderChoice.output)).join('');
        const scenes = [option('all', 'Toàn bộ', renderChoice.scope), ...renderChoice.scenes.map((s) => option(s.id, `${s.id} · ${s.label}`, renderChoice.scope))].join('');
        let html = `<div class="st-card"><b>Render</b><div class="st-row">
            <label>Phiên bản<select data-render="revision">${revisions.map((r) => option(r.id, `#${r.revision} · ${r.created_at}`, renderChoice.revision)).join('')}</select></label>
            <button type="button" class="vp-btn sm" data-act="open-revision">Mở nội dung phiên bản vào bản nháp</button>
            <label>Đầu ra<select data-render="output">${outputs}</select></label>
            <label>Phạm vi<select data-render="scope">${scenes}</select></label>
            <button type="button" class="vp-btn" data-act="render" ${renderChoice.ready ? '' : 'disabled'}>Render MP4</button>${renderChoice.error ? `<span class="st-msg bad">${esc(renderChoice.error)}</span><button type="button" class="vp-btn sm" data-act="reload-render-revision">Thử tải lại cảnh</button>` : renderChoice.ready ? '' : '<span>Đang đọc danh sách cảnh của phiên bản…</span>'}</div>`;
        html += current.renders.map((r) => {
            const rev = revisions.find((x) => x.id === r.revision_id);
            const p = r.progress || {};
            const share = p.frames ? Math.round((p.frame / p.frames) * 100) : 0;
            const live = r.status === 'queued' || r.status === 'running';
            return `<div class="st-row"><span>#${rev ? rev.revision : '?'} · ${esc(r.output)} · ${esc(r.scope)} · lần ${r.attempt}</span>
                <b>${esc({ queued: 'đang chờ', running: 'đang dựng', succeeded: 'xong', failed: 'lỗi', cancelled: 'đã hủy' }[r.status] || r.status)}</b>
                ${live ? `<span class="st-progress"><i style="width:${share}%"></i></span> <span class="m3d-line dim">${esc(p.stage || '')} ${p.frame || 0}/${p.frames || '?'}</span>
                <button type="button" class="vp-btn sm" data-act="cancel" data-id="${r.id}">Hủy</button>` : ''}
                ${r.status === 'failed' ? `<span class="st-msg bad">${esc(r.error)}</span>` : ''}
                ${r.file_url ? `<a class="vp-btn sm" href="${esc(r.file_url)}?download=1">Tải MP4</a>` : ''}</div>
                ${r.file_url ? `<video controls preload="metadata" src="${esc(r.file_url)}"></video>` : ''}`;
        }).join('');
        return html + '</div>';
    }

    // ---- edits -------------------------------------------------------------------------------------------------------
    function nextId(list, prefix) {
        const used = new Set(list.map((x) => x.id));
        for (let n = 1; n < 1000; n++) { const id = `${prefix}${String(n).padStart(2, '0')}`; if (!used.has(id)) return id; }
        return `${prefix}99`;
    }

    function setPath(target, path, value) {
        const keys = path.split('.');
        let at = target;
        for (const key of keys.slice(0, -1)) { if (at[key] === undefined || at[key] === null) at[key] = {}; at = at[key]; }
        if (value === undefined || value === '') delete at[keys[keys.length - 1]]; else at[keys[keys.length - 1]] = value;
    }

    function edit(event) {
        const el = event.target;
        const d = current && current.draft;
        if (!d) return;
        const value = el.type === 'checkbox' ? el.checked : el.value;
        const number = (v) => (v === '' ? undefined : Number(v));
        if (el.dataset.ixPath) { editInteraction(d.scenes[Number(el.dataset.ixScene)], el.dataset.ixPath, el.type === 'number' && value !== '' ? Number(value) : value, cat().interactions); dirty = true; draw(); return; }
        if (handlePlace(el, d, value)) { dirty = true; draw(); return; }
        if (el.dataset.field === "title") d.title = value;
        else if (el.dataset.field === 'output') d.output.preset = value;
        else if (el.dataset.field === 'look') d.look = value;
        else if (el.dataset.fx) setPath(d, `postprocess.${el.dataset.fx}`, el.type === 'number' ? number(value) : value);
        else if (el.dataset.mat !== undefined) d.materials[Number(el.dataset.mat)][el.dataset.key] = value;
        else if (el.dataset.scene !== undefined) {
            const scene = d.scenes[Number(el.dataset.scene)];
            const key = el.dataset.key;
            if (key === 'duration_s') scene.duration_ms = Math.round(Number(value) * 1000);
            else if (key === 'kit') chooseSet(scene, value);
            else if (key === 'light_set') scene.light_set = value;
            else if (key === 'vehicle.mode') { const m = setOf(scene).marks; const a = m.start || [0, 0, -8]; const b = m.stop || [0, 0, 8]; scene.vehicle = value === 'route' ? { present: true, motion: { path: [[a[0], a[2]], [b[0], b[2]]], speed_mps: 8 } } : { present: true, mark: 'center' }; }
            else if (key === 'camera.preset') {
                if (value.startsWith('custom:')) { const saved = state.presets.find((p) => `custom:${p.id}` === value); scene.camera = { aim: (scene.camera || {}).aim, custom: saved ? saved.settings : null }; }
                else scene.camera = { preset: value, aim: (scene.camera || {}).aim };
            } else if (key === 'camera.params') {
                try { setPath(scene, key, value === '' ? undefined : JSON.parse(value)); } catch { say('Tham số camera phải là JSON, ví dụ {"azimuth_from_deg": 20}.', 'bad'); return; }
            } else if (['vehicle.heading_deg', 'vehicle.motion.speed_mps', 'vehicle.motion.start_mps', 'camera.lens_mm', 'kit_scale'].includes(key)) setPath(scene, key, number(value));
            else if (key === 'camera.aim' && value === 'subject') setPath(scene, key, undefined);
            else setPath(scene, key, value);
        } else if (el.dataset.person !== undefined) {
            const [i, k] = el.dataset.person.split(':').map(Number);
            d.scenes[i].characters[k][el.dataset.key] = el.dataset.key === 'heading_deg' ? Number(value) : value;
        } else if (el.dataset.action !== undefined) {
            const [i, k] = el.dataset.action.split(':').map(Number);
            const action = d.scenes[i].actions[k];
            if (el.dataset.key === 'start_s') action.start_ms = Math.round(Number(value) * 1000);
            else if (el.dataset.key === 'end_s') action.end_ms = Math.round(Number(value) * 1000);
            else if (el.dataset.key === 'heading_deg') action.heading_deg = Number(value);
            else { action[el.dataset.key] = value; if (el.dataset.key === 'kind') action.target = defaultTarget(value, d.scenes[i]); }
        } else return;
        dirty = true;
        draw();
    }

    /**
     * The scene plays in another set: a kit of the studio, or a background of the project by the build approved now. What was
     * placed by the metres of the set before is put back on a mark of the new one.
     */
    function chooseSet(scene, value) {
        const place = value.startsWith('place:') ? places()[value.slice(6)] : null;
        const metres = Boolean(place || scene.environment);
        delete scene.environment;
        if (place) {
            scene.environment = { background: value.slice(6), environment_id: place.pin.environment_id, manifest_sha256: place.pin.manifest_sha256 };
            delete scene.kit_scale;
        } else scene.kit = value;
        const kit = place ? projectKit(place) : kits()[value];
        scene.light_set = null;
        scene.vehicle = { present: (scene.vehicle || {}).present ?? true, mark: 'center', ...(kit.heading_deg ? { heading_deg: kit.heading_deg } : {}) };
        (scene.characters || []).forEach((p) => { p.mark = Object.keys(kit.marks)[0]; if (metres) delete p.position; });
    }

/** The fields of places, coordinates, route points, props and camera parameters; true when the change was one of them. */
    function handlePlace(el, d, value) {
        const num = (v) => (v === "" ? undefined : Number(v));
        const markAt = (scene, mark) => { const p = setOf(scene).marks[mark] || [0, 0, 0]; const s = scene.kit_scale || 1; return [p[0] * s, p[2] * s]; };
        const holder = (where, key) => {
            const [i, k] = where.split(":").map(Number);
            const scene = d.scenes[i];
            if (key === "vehicle") return { scene, spec: scene.vehicle, mark: "mark", pos: "position" };
            if (key === "person") return { scene, spec: scene.characters[k], mark: "mark", pos: "position" };
            return { scene, spec: scene.actions[k], mark: "target", pos: "target_position" };
        };
        if (el.dataset.place !== undefined) {
            const h = holder(el.dataset.place, el.dataset.key);
            if (value === "custom") h.spec[h.pos] = markAt(h.scene, h.spec[h.mark] || "center");
            else { h.spec[h.mark] = value; delete h.spec[h.pos]; }
            return true;
        }
        if (el.dataset.coord !== undefined) {
            const parts = el.dataset.coord.split(":");
            const axis = Number(parts.pop());
            const key = parts.pop();
            const h = holder(parts.join(":"), key);
            h.spec[h.pos][axis] = Number(value);
            return true;
        }
        if (el.dataset.path !== undefined) {
            const [i, k, axis] = el.dataset.path.split(":").map(Number);
            const motion = d.scenes[i].vehicle.motion;
            motion.path[k][axis] = Number(value);
            return true;
        }
        if (el.dataset.prop !== undefined) {
            const [i, k] = el.dataset.prop.split(":").map(Number);
            const prop = d.scenes[i].props[k];
            const key = el.dataset.key;
            if (key === "type") prop.type = value;
            else if (key === "x") prop.position[0] = Number(value);
            else if (key === "y") prop.position[1] = Number(value);
            else if (key === "z") prop.position[2] = Number(value);
            else if (key === "heading_deg") prop.heading_deg = Number(value);
            else prop.size[{ sx: 0, sy: 1, sz: 2 }[key]] = Number(value);
            return true;
        }
        if (el.dataset.cparam !== undefined) {
            const scene = d.scenes[Number(el.dataset.cparam)];
            scene.camera = scene.camera || {};
            scene.camera.params = scene.camera.params || {};
            const keys = el.dataset.key.split(".");
            let at = scene.camera.params;
            for (const key of keys.slice(0, -1)) at = at[key] = at[key] || {};
            const parsed = el.tagName === "SELECT" ? (value || undefined) : num(value);
            if (parsed === undefined) delete at[keys[keys.length - 1]]; else at[keys[keys.length - 1]] = parsed;
            if (!Object.keys(scene.camera.params).length) delete scene.camera.params;
            return true;
        }
        return false;
    }

    function defaultTarget(kind, scene) {
        const def = cat().studio.actions[kind] || {};
        if (def.target === 'mark') return Object.keys(setOf(scene).marks)[0];
        if (def.target === 'subject') return 'vehicle';
        return undefined;
    }

    async function click(event) {
        const el = event.target.closest('[data-act]');
        if (!el || el.tagName === 'SELECT') return;
        const act = el.dataset.act;
        const d = current && current.draft;
        const i = Number(el.dataset.i);
        try {
            if (act === 'create') {
                const title = window.prompt('Tên bản dựng mới', 'Bản dựng 3D');
                if (title === null) return;
                const data = await call('POST', '', { title });
                state.studios.unshift(data.studio);
                await open(data.studio.id);
                return;
            }
            if (!d) return;
            if (act === 'ix-model-point') {
                const id = app.querySelector(`[data-ix-model-point="${i}"]`).value;
                const point = (state.model_points || []).find((p) => p.id === id);
                if (!point) return;
                const scene = d.scenes[i];
                scene.interaction_points = [...(scene.interaction_points || []).filter((p) => p.id !== id), JSON.parse(JSON.stringify(point))];
                dirty = true; draw(); return;
            }
            if (act === 'ix-add') { addInteractionItem(d.scenes[i], el.dataset.list); dirty = true; draw(); return; }
            if (act === 'ix-delete' && ['resources', 'interaction_points', 'interactions'].includes(el.dataset.list)) { d.scenes[i][el.dataset.list].splice(Number(el.dataset.k), 1); dirty = true; draw(); return; }
            if (act === 'add-scene') { const last = d.scenes[d.scenes.length - 1]; d.scenes.push({ ...JSON.parse(JSON.stringify(last)), id: nextId(d.scenes, 'S'), label: 'Cảnh mới', actions: [], interactions: [] }); }
            else if (act === 'dup') d.scenes.splice(i + 1, 0, { ...JSON.parse(JSON.stringify(d.scenes[i])), id: nextId(d.scenes, 'S'), label: `${d.scenes[i].label} (bản sao)` });
            else if (act === 'del') d.scenes.splice(i, 1);
            else if (act === 'up') [d.scenes[i - 1], d.scenes[i]] = [d.scenes[i], d.scenes[i - 1]];
            else if (act === 'down') [d.scenes[i + 1], d.scenes[i]] = [d.scenes[i], d.scenes[i + 1]];
            else if (act === 'person-add') { const scene = d.scenes[i]; scene.characters = scene.characters || []; scene.characters.push({ id: nextId(scene.characters, 'CH'), mark: Object.keys(setOf(scene).marks).pop(), heading_deg: 0 }); }
            else if (act === 'person-del') { const scene = d.scenes[i]; const gone = scene.characters.splice(Number(el.dataset.k), 1)[0]; scene.actions = (scene.actions || []).filter((a) => a.actor !== gone.id); scene.interactions = (scene.interactions || []).filter((a) => a.actor !== gone.id); }
            else if (act === 'action-add') { const scene = d.scenes[i]; scene.actions = scene.actions || []; const end = Math.max(0, ...[...scene.actions, ...(scene.interactions || [])].map((a) => a.end_ms)); scene.actions.push({ actor: scene.characters[0].id, kind: 'observe', target: 'vehicle', start_ms: Math.min(end, scene.duration_ms - 1000), end_ms: Math.min(end + 2000, scene.duration_ms) }); }
            else if (act === 'action-del') d.scenes[i].actions.splice(Number(el.dataset.k), 1);
else if (act === "prop-add") { const scene = d.scenes[i]; scene.props = scene.props || []; const kit = setOf(scene); const type = supportsOf(kit).find((x) => ["table", "tool", "shelf", "obstacle", "machine", "lamp"].includes(x)); const [x, , z] = scene.environment && kit.marks.center ? kit.marks.center : [0, 0, 0]; scene.props.push({ id: nextId(scene.props, "OP"), type, position: [x + 1.5, 0, z - 1.5], size: [0.8, 0.8, 0.6], heading_deg: 0, params: {} }); }
            else if (act === "prop-del") d.scenes[i].props.splice(Number(el.dataset.k), 1);
            else if (act === "path-add") { const path = d.scenes[i].vehicle.motion.path; const a = path[path.length - 2]; const b = path[path.length - 1]; path.push([b[0] + (b[0] - a[0]), b[1] + (b[1] - a[1])]); }
            else if (act === "path-del") d.scenes[i].vehicle.motion.path.splice(Number(el.dataset.k), 1);
            else if (act === 'fx-reset') delete d.postprocess;
            else if (act === "mat-add") { d.materials = d.materials || []; d.materials.push({ target: `focus:${profile().focus[0].id}`, material_id: 'paint_gloss' }); }
            else if (act === 'mat-remove') d.materials.splice(i, 1);
            else if (act === 'focus-scene') { document.getElementById(`st-scene-${i}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
            else if (act === 'save') { await save(); return; }
            else if (act === 'check') { await check(); return; }
            else if (act === 'preview') { await loadPreview(); return; }
            else if (act === 'revision') { await saveRevision(); return; }
            else if (act === 'open-revision') {
                if (dirty && !window.confirm('Bản nháp có thay đổi chưa lưu. Thay bằng nội dung phiên bản đã chọn?')) return;
                const studioId = current.studio.id;
                const revisionId = app.querySelector('[data-render="revision"]').value;
                const revision = await readRevision(studioId, revisionId);
                if (current?.studio.id !== studioId) return;
                resetPreview();
                current.draft = JSON.parse(JSON.stringify(revision.draft));
                dirty = true;
                say(`Đã mở nội dung phiên bản #${revision.revision} vào bản nháp chưa lưu. Xem thử sẽ dùng mô hình và thư viện hiện tại; lưu phiên bản tạo revision mới.`, 'ok');
                return;
            }
            else if (act === 'render') { await requestRender(); return; }
            else if (act === 'reload-render-revision') { await selectRenderRevision(renderChoice.revision); return; }
            else if (act === 'cancel') { await call('POST', `/${current.studio.id}/renders/${el.dataset.id}/cancel`); await refreshRenders(); return; }
            else if (act === 'save-preset') { await savePreset(d.scenes[i]); return; }
            else if (act === 'play') { if (preview.handle) { preview.playing ? preview.handle.pause() : preview.handle.play(); preview.playing = !preview.playing; el.textContent = preview.playing ? 'Tạm dừng' : 'Phát'; } return; }
            else if (act === 'rewind') { if (preview.handle) preview.handle.seek(0); return; }
            else return;
            dirty = true;
            draw();
        } catch (error) { say(error.message, 'bad'); }
    }

    async function save() {
        const data = await call('PUT', `/${current.studio.id}/draft`, { draft: JSON.stringify(current.draft), draft_version: current.studio.draft_version }).catch((error) => {
            if (error.status === 409) say(`${error.message}`, 'bad'); else throw error;
            return null;
        });
        if (!data) return false;
        current.studio = { ...current.studio, ...data.studio };
        dirty = false;
        const item = state.studios.find((s) => s.id === current.studio.id);
        if (item) item.title = data.studio.title;
        say('Đã lưu bản nháp.', 'ok');
        return true;
    }

    function report(result) {
        const lines = [];
        lines.push(result.ok ? 'Mọi cảnh qua kiểm tra của engine.' : 'Còn vấn đề cần sửa:');
        for (const p of result.problems || []) lines.push(`✗ ${p.message}`);
        for (const n of result.notes || []) lines.push(`• ${n.message}`);
        return lines.join('\n');
    }

    async function check() {
        const data = await call('POST', '/compile', { draft: JSON.stringify(current.draft) });
        say(report(data.result), data.result.ok ? 'ok' : 'bad');
    }

    async function loadPreview() {
        const studioId = current.studio.id;
        const draft = JSON.stringify(current.draft);
        say('Đang dựng các cảnh để xem thử…');
        const data = await call('POST', '/preview', { draft });
        if (current?.studio.id !== studioId || JSON.stringify(current.draft) !== draft) return;
        resetPreview(data.shots);
        say(report(data.result), data.result.ok ? 'ok' : 'bad');
    }

    async function mountPreview() {
        const sequence = ++previewSequence;
        const host = app.querySelector('[data-preview-host]');
        const shot = preview.shots[preview.index];
        if (!host || !shot) return;
        if (preview.handle && preview.handle.destroy) preview.handle.destroy();
        preview.handle = null;
        const module = await import(engineUrl);
        const Preview = module.Moto3DPreview || window.Moto3DPreview;
        if (sequence !== previewSequence || !host.isConnected || preview.shots[preview.index] !== shot) return;
        const handle = await Preview.mountWithAssets(host, { model: shot.model, plan: shot.plan, assets: shot.assets, execution: shot.execution, props: shot.props, tolerances: shot.tolerances, behaviors: shot.behaviors, mode: 'shot', catalog: shot.catalog, catalogSha256: shot.catalog_sha256, studio: shot.studio, loop: true,
            onState: (s) => {
                if (sequence !== previewSequence) return;
                if (s) preview.time = s.t_ms;
                const t = app.querySelector('[data-preview-time]');
                if (t && s) t.textContent = `${seconds(s.t_ms)} / ${seconds(shot.plan.output.duration_ms)} s`;
                const scrub = app.querySelector('[data-scrub]');
                if (scrub && s && document.activeElement !== scrub) scrub.value = String(Math.round(s.t_ms));
            } });
        if (sequence !== previewSequence || !host.isConnected || preview.shots[preview.index] !== shot) { handle.destroy(); return; }
        preview.handle = handle;
        if (preview.handle.setView) preview.handle.setView('shot');
        preview.playing = false;
    }

    async function saveRevision() {
        if (dirty && !(await save())) return;
        say('Đang biên dịch và lưu phiên bản…');
        const data = await call('POST', `/${current.studio.id}/revisions`, { draft_version: current.studio.draft_version });
        const notes = (data.notes || []).map((n) => `• ${n.message}`).join('\n');
        await open(current.studio.id);
        say(`Đã lưu phiên bản #${data.revision.revision}.${notes ? `\n${notes}` : ''}`, 'ok');
    }

    async function requestRender() {
        const value = (name) => app.querySelector(`[data-render="${name}"]`).value;
        await call('POST', `/${current.studio.id}/renders`, { revision_id: value('revision'), output: value('output'), scope: value('scope') });
        await refreshRenders();
        say('Đã gửi yêu cầu render. Gửi lại cùng phiên bản, đầu ra và phạm vi sẽ không tạo bản trùng.', 'ok');
    }

    async function refreshRenders() {
        const studioId = current.studio.id;
        const data = await call('GET', `/${studioId}`);
        if (current?.studio.id !== studioId) return;
        current.renders = data.renders;
        current.revisions = data.revisions;
        if (!current.revisions.some((r) => r.id === renderChoice.revision) && current.revisions.length) await selectRenderRevision(current.revisions[0].id, false);
        drawRenderPanel();
        watchRenders();
    }

    function watchRenders() {
        if (poll) clearTimeout(poll);
        if (current && current.renders.some((r) => r.status === 'queued' || r.status === 'running')) poll = setTimeout(() => refreshRenders().catch(() => {}), 2000);
    }

    async function savePreset(scene) {
        const c = scene.camera || {};
        if (!c.preset && !c.custom) { say('Cảnh chưa có preset camera.', 'bad'); return; }
        const label = window.prompt('Tên mẫu camera riêng', `${(presetOf(c.preset || c.custom.base) || {}).label || 'Mẫu'} — ${scene.label}`);
        if (!label) return;
        const settings = c.custom ? { ...c.custom } : { base: c.preset };
        for (const key of ['size', 'tempo', 'side', 'lens_mm', 'params']) if (c[key] !== undefined) settings[key] = c[key];
        const data = await call('POST', '/presets', { label, settings });
        state.presets = [...state.presets.filter((p) => p.label !== label), { id: data.preset.id, label: data.preset.label, base: data.preset.base, settings: data.preset.settings_json }];
        say(`Đã lưu mẫu riêng “${label}”.`, 'ok');
    }

    app.addEventListener('change', (event) => {
        const el = event.target;
        if (el.dataset.act === 'pick') { if (el.value) open(el.value).catch((e) => say(e.message, 'bad')); return; }
        if (el.dataset.act === 'preview-scene') {
            const index = Number(el.value);
            const shots = preview.shots;
            resetPreview(shots);
            preview.index = index;
            draw();
            return;
        }
        if (el.dataset.render !== undefined) {
            if (el.dataset.render === 'revision') selectRenderRevision(el.value).catch((error) => say(error.message, 'bad'));
            else renderChoice[el.dataset.render] = el.value;
            return;
        }
        edit(event);
    });
    app.addEventListener('click', click);
    app.addEventListener('input', (event) => { if (event.target.dataset.scrub !== undefined && preview.handle) preview.handle.seek(Number(event.target.value)); });
    root.addEventListener('toggle', () => { if (root.open && state === null) load(); });
    if (root.open) load();
}
