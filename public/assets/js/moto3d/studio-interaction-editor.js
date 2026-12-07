/** Structured interaction forms. The server owns compilation, reachability and contact validation. */
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const labels = { gesture: 'Động tác', contact: 'Điểm chạm (bắt buộc khi chạm)', object: 'Vật nhận', from: 'Nhận từ', part: 'Vật mang', mount: 'Điểm đặt', target: 'Đích thao tác', tool: 'Dụng cụ', destination: 'Điểm đến',
    seat: 'Điểm ngồi', grip_l: 'Tay trái', grip_r: 'Tay phải', peg_l: 'Gác chân trái', peg_r: 'Gác chân phải',
    hands: 'Số tay', hand: 'Tay sử dụng', hold_at: 'Vị trí giữ (m)', stand_azimuth_deg: 'Hướng tiếp cận (độ)', stand_distance_m: 'Khoảng đứng (m)',
    lower_m: 'Khoảng hạ vật (m)', max_carry_speed_mps: 'Tốc độ mang tối đa (m/s)', attach: 'Cách đặt', look_offset: 'Độ lệch nhìn (m)',
    max_speed_mps: 'Tốc độ tối đa (m/s)', face: 'Hướng mặt', turns: 'Số vòng siết', axis: 'Trục thao tác', mark_length_m: 'Chiều dài dấu (m)',
    side: 'Phía lên xe', accel_mps2: 'Gia tốc (m/s²)', speed_from_mps: 'Tốc độ đầu (m/s)', speed_to_mps: 'Tốc độ cuối (m/s)', stop_at: 'Vị trí dừng (m)', foot_spread_m: 'Khoảng hai chân (m)', portion: 'Giai đoạn' };
const values = { point: 'Chỉ tay', tap: 'Chạm', crouch_inspect: 'Cúi kiểm tra', one: 'Một tay', two: 'Hai tay', hand_l: 'Tay trái', hand_r: 'Tay phải', mount: 'Gắn vào điểm đặt', rest: 'Đặt tự do', left: 'Trái', right: 'Phải', target: 'Nhìn về đích', keep: 'Giữ hướng', whole: 'Toàn bộ', ride_in: 'Chạy vào', stop: 'Dừng' };

export function interactionEditor(scene, index, catalog, kit, modelPoints = []) {
    if (!catalog) return '';
    const props = Array.isArray(catalog.props) ? catalog.props : Object.entries(catalog.props || {}).map(([id, spec]) => ({ ...spec, id }));
    const attrs = (path) => `data-ix-scene="${index}" data-ix-path="${esc(path)}"`;
    const number = (path, value, label, schema = {}) => `<label>${esc(label)}<input type="number" step="any" ${attrs(path)} value="${value ?? ''}" ${schema.minimum === undefined ? '' : `min="${schema.minimum}"`} ${schema.maximum === undefined ? '' : `max="${schema.maximum}"`} style="width:90px"></label>`;
    const choose = (path, current, choices, label) => `<label>${esc(label)}<select ${attrs(path)}><option value="">— chọn —</option>${choices.map(([v, l]) => `<option value="${esc(v)}" ${v === current ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>`;
    const vector = (path, value, label) => `<span>${esc(label)} ${[0, 1, 2].map((a) => number(`${path}.${a}`, value?.[a], ['x', 'y', 'z'][a])).join(' ')}</span>`;
    const remove = (list, k) => `<button type="button" class="vp-btn sm" data-act="ix-delete" data-i="${index}" data-list="${list}" data-k="${k}">Xóa</button>`;
    const add = (list, label) => `<button type="button" class="vp-btn sm" data-act="ix-add" data-i="${index}" data-list="${list}">${label}</button>`;
    const refs = [ ...(scene.vehicle?.present ? [['vehicle', 'Xe']] : []), ...(kit.components || []).filter((p) => /^[A-Z]{2}\d+$/.test(p.id)).map((p) => [`object:${p.id}`, p.id]),
        ...(scene.props || []).map((p) => [`object:${p.id}`, p.id]), ...(scene.resources || []).map((p) => [p.id, p.id]),
        ...(scene.interaction_points || []).map((p) => [p.id, p.id]), ...(scene.characters || []).map((p) => [`character:${p.id}`, p.id]) ];
    const frames = [['world', 'Thế giới'], ...refs.filter(([v]) => !v.startsWith('point:') && !v.startsWith('character:'))];
    let html = '<div class="st-sub"><b>Tương tác và đạo cụ cầm được</b><p>Đặt đạo cụ, xác định điểm tiếp xúc rồi chọn hành vi. Tọa độ tính bằng mét trong hệ của vật cha; thời gian bên dưới tính bằng mili giây. Bấm Kiểm tra để kiểm chứng tầm với và va chạm.</p>';
    for (const [k, p] of (scene.resources || []).entries()) {
        const base = `resources.${k}`;
        html += `<div class="st-row"><b>${esc(p.id)}</b>${choose(`${base}.prop_id`, p.prop_id, props.map((x) => [x.id, x.title_vi || x.id]), 'Đạo cụ')}${choose(`${base}.parent_at_start`, p.parent_at_start, frames.filter(([v]) => v !== p.id), 'Vật cha')}${vector(`${base}.position`, p.position, 'Vị trí')}${vector(`${base}.rotation_deg`, p.rotation_deg, 'Xoay (độ)')}${number(`${base}.scale`, p.scale, 'Tỷ lệ', { minimum: 0.01 })}${remove('resources', k)}</div>`;
    }
    html += add('resources', '+ Đạo cụ cầm được');
    for (const [k, p] of (scene.interaction_points || []).entries()) {
        const base = `interaction_points.${k}`;
        if (/^point:P[0-9]{2,3}_[a-z][a-z0-9_]*$/.test(p.id || '')) {
            html += `<div class="st-row"><b>${esc(p.id)}</b><span>Điểm gốc của mô hình · ${esc(p.kind)} · [${(p.position || []).map(esc).join(', ')}] m</span>${remove('interaction_points', k)}</div>`;
            continue;
        }
        html += `<div class="st-row"><b>${esc(p.id)}</b>${choose(`${base}.frame`, p.frame, frames, 'Gắn vào')}${choose(`${base}.kind`, p.kind, [['support', 'Mặt đỡ'], ['grip', 'Điểm nắm'], ['mount', 'Điểm lắp'], ['seat', 'Điểm ngồi'], ['foot_rest', 'Gác chân'], ['contact', 'Tiếp xúc'], ['socket', 'Ổ cắm'], ['surface', 'Bề mặt']], 'Loại điểm')}${vector(`${base}.position`, p.position, 'Điểm tiếp xúc')}${vector(`${base}.normal`, p.normal, 'Hướng bề mặt')}${remove('interaction_points', k)}</div>`;
    }
    html += add('interaction_points', '+ Điểm tiếp xúc');
    if (modelPoints.length) html += `<div class="st-row"><label>Điểm có sẵn trên mô hình<select data-ix-model-point="${index}">${modelPoints.map((p) => `<option value="${esc(p.id)}">${esc(p.id)}</option>`).join('')}</select></label><button type="button" class="vp-btn sm" data-act="ix-model-point" data-i="${index}">Lấy điểm từ mô hình</button></div>`;
    for (const [k, row] of (scene.interactions || []).entries()) {
        const base = `interactions.${k}`;
        const behavior = catalog.behaviors.find((b) => b.id === row.behavior_id);
        html += `<div class="st-sub"><div class="st-row">${choose(`${base}.actor`, row.actor, (scene.characters || []).map((p) => [p.id, p.id]), 'Người thực hiện')}${choose(`${base}.behavior_id`, row.behavior_id, catalog.behaviors.map((b) => [b.id, b.title_vi]), 'Hành vi')}${number(`${base}.start_ms`, row.start_ms, 'Bắt đầu (ms)')}${number(`${base}.end_ms`, row.end_ms, 'Kết thúc (ms)')}${remove('interactions', k)}</div><div class="st-row">`;
        for (const [role, spec] of Object.entries(behavior?.objects || {})) {
            const options = refs.filter(([ref]) => spec.kinds.includes(ref.split(':')[0]));
            html += choose(`${base}.objects.${role}`, row.objects?.[role], options, (labels[role] || role) + (spec.required ? ' *' : ''));
        }
        for (const [key, schema] of Object.entries(behavior?.parameters?.properties || {})) {
            const value = row.parameters?.[key] ?? schema.default;
            const path = `${base}.parameters.${key}`;
            const label = labels[key] || key;
            if (schema.enum) html += choose(path, value, schema.enum.map((v) => [v, values[v] || v]), label);
            else if (schema.type === 'array') html += vector(path, value, label);
            else html += number(path, value, label, schema);
        }
        if (row.behavior_id === 'ride_in_stop') html += '<span>Bỏ trống cả ba tọa độ dừng để tính từ vị trí xe trước bước, tốc độ và thời lượng. Điểm nhập tay phải nối liên tục với bước trước.</span>';
        if (row.behavior_id === 'present_subject') html += '<span>Chạm cần chọn điểm tiếp xúc nằm trên vật. Điểm ngoài tầm tay sẽ bị từ chối khi kiểm tra.</span>';
        html += '</div></div>';
    }
    return html + add('interactions', '+ Hành vi tương tác') + '</div>';
}

export function editInteraction(scene, path, value, catalog = null) {
    const keys = path.split('.');
    if (!['resources', 'interaction_points', 'interactions'].includes(keys[0]) || keys.some((k) => ['__proto__', 'constructor', 'prototype'].includes(k))) return;
    if (keys[0] === 'interactions' && keys[2] === 'parameters' && keys.length === 5) {
        const row = scene.interactions[Number(keys[1])];
        const schema = catalog?.behaviors.find((b) => b.id === row.behavior_id)?.parameters?.properties?.[keys[3]];
        row.parameters ??= {};
        row.parameters[keys[3]] ??= [...(schema?.default || [0, 0, 0])];
    }
    let at = scene;
    for (let i = 0; i < keys.length - 1; i++) {
        at[keys[i]] ??= /^\d+$/.test(keys[i + 1]) ? [] : {};
        at = at[keys[i]];
    }
    if (value === '') delete at[keys.at(-1)]; else at[keys.at(-1)] = value;
    if (keys.at(-1) === 'behavior_id') { at.objects = {}; at.parameters = {}; }
}

export function addInteractionItem(scene, list) {
    if (!['resources', 'interaction_points', 'interactions'].includes(list)) return;
    scene[list] ??= [];
    let n = 1;
    const prefix = list === 'resources' ? 'tool:prop_' : 'point:contact_';
    while (scene[list].some((p) => p.id === `${prefix}${n}`)) n++;
    const evidence = [{ source: 'shot', pointer: `/scenes/${scene.id}/${list}`, value: 'User-authored studio placement' }];
    if (list === 'resources') scene[list].push({ id: `${prefix}${n}`, prop_id: 'document_folder', parent_at_start: 'world', position: [0, 0.75, 0], rotation_deg: [0, 0, 0], scale: 1, evidence, assumption: 'Hình đạo cụ lấy từ thư viện, vị trí do người dựng chọn.' });
    else if (list === 'interaction_points') scene[list].push({ id: `${prefix}${n}`, frame: 'world', position: [0, 0.75, 0], normal: [0, 1, 0], kind: 'support', evidence });
    else {
        const start = Math.max(0, ...(scene.interactions || []).map((a) => a.end_ms), ...(scene.actions || []).map((a) => a.end_ms));
        scene[list].push({ actor: scene.characters?.[0]?.id || '', behavior_id: 'carry_place', start_ms: Math.min(start, scene.duration_ms - 1000), end_ms: scene.duration_ms, objects: {}, parameters: {} });
    }
}
