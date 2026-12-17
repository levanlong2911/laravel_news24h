/**
 * Page glue of the 3D blocks of the screen Tham chiếu 3D ("Mô hình Moto 3D", the whole timeline and "Tham chiếu chuyển động 3D", one per
 * shot) and of the screen Tạo Tài Sản 3D, which is one block.
 * The state of a shot block is drawn in tabs ([data-m3d-tab] panes, [data-m3d-tab-go] buttons): the block keeps the tab shown in its
 * data-tab, so a redraw of its state stays on it. The viewer tabs of the screen Tạo Tài Sản 3D (data-m3d-tab-attr="data-vtab") set
 * data-vtab instead, whose "wireframe" draws the open model as its wireframe.
 * That screen opens its viewer by itself on the revision marked [data-m3d-default], in a bare holder ([data-m3d-bare]: the picture
 * alone, no head and no controls), and drives it from its own parts: the tools [data-m3da-tool], the revision pick [data-m3da-pick],
 * the part rows [data-m3da-part]; what belongs to one revision is in groups [data-m3da-rev] that follow the revision open (sync()).
 * A block is an element [data-m3d-block] with the address of its state (data-m3d-url), a holder for that state ([data-m3d-state]) and a
 * holder for its viewer ([data-m3d-stage]). This script loads the state as an HTML part, follows a running export, and mounts the
 * preview of the JS engine. The engine and Three.js are imported only when a viewer is opened, never on page load.
 * Forms of a block are sent by vpAjaxPage of the page; the page calls vpMoto3d.after() when one was answered and vpMoto3d.scan()
 * when it drew its parts again, vpMoto3d.release() when it stops showing a block and vpMoto3d.close() to close its viewer.
 * A block whose state came with the page is not read again when it is shown: it only follows what runs in it.
 * A block the page let go of keeps the state it read to the end: shown again, it follows what runs in it again without reading it;
 * a state it had not read to the end, or one an answer changed while it was away, is read again when it is shown.
 * A block raises m3d:state each time its state was drawn again and m3d:stage ({open}) when its viewer opens or closes.
 */
(function () {
    var ENGINE = '/assets/js/moto3d/preview-player.js';
    var MAX_PLAYERS = 4;
    var VIEWS = [['front', 'Trước'], ['left', 'Trái'], ['right', 'Phải'], ['rear', 'Sau'], ['top', 'Trên'], ['three_quarter', '3/4']];
    var OVERLAYS = [['camera_path', 'Đường camera'], ['trajectories', 'Quỹ đạo'], ['contacts', 'Điểm chạm'], ['safe_area', 'Vùng an toàn']];
    var engine = null;
    var owned = new WeakMap();
    var stages = [];

    /**
     * The record of a block. A block whose state came with the page (data-m3d-loaded before this script read it) counts as read to the
     * end and not yet followed: scan() makes it follow what runs in it once it is shown, without reading it again.
     * triangles: the triangle count the engine gave for a model hash once it was mounted; opened: the default revision the block
     * last opened its viewer on by itself.
     * @param {HTMLElement} block
     * @return {{load: number, bind: number, exporting: Object<string, {at: number, logAt: string}>, stage: ?object, problems: Object<string, Array<object>>, triangles: Object<string, number>, opened: string, drawn: boolean, away: boolean}}
     */
    function own(block) {
        var given;

        if (!owned.has(block)) {
            given = block.hasAttribute('data-m3d-loaded');
            owned.set(block, { load: 0, bind: 0, exporting: {}, stage: null, problems: {}, triangles: {}, opened: '', drawn: given, away: given });
        }

        return owned.get(block);
    }

    /**
     * @param {Array<object>} server the problems the documents of a preview came with: the gate of the server, which the state of the block lists itself
     * @param {Array<object>} runtime the problems the engine found when it loaded those documents
     * @return {Array<{code: string, path: string, message: string}>} what the engine found beyond the gate of the server, a problem of the same rule and path once
     */
    function engineProblems(server, runtime) {
        var seen = {};

        (server || []).forEach(function (problem) {
            if (problem && typeof problem === 'object') { seen[(problem.code || '') + '|' + (problem.path || '')] = true; }
        });

        return (runtime || []).filter(function (problem) {
            var key;

            if (!problem || typeof problem !== 'object') { return false; }

            key = (problem.code || '') + '|' + (problem.path || '');

            if (seen[key]) { return false; }

            seen[key] = true;

            return true;
        }).map(function (problem) {
            return { code: String(problem.code || '—'), path: String(problem.path || ''), message: String(problem.message || '') };
        });
    }

    /**
     * Keeps the approve button of a revision closed while the preview opened on it reports a problem, and says why under it. The
     * state of the block already draws that button disabled, with its reason, when the gate of the server finds a problem; this
     * adds what the engine found beyond that gate when it loaded the same documents, and holds it through every redraw of the
     * state. A revision is named by its hash (data-m3d-approve of the button, data-m3d-key of the preview), so a new revision
     * starts with nothing held against it. The server refuses the approval on its own gate whatever the page shows.
     * @param {HTMLElement} block
     * @return {void}
     */
    function gate(block) {
        var state = block.querySelector('[data-m3d-state]');
        var mine = own(block);

        if (state === null) { return; }

        state.querySelectorAll('[data-m3d-approve-engine]').forEach(function (line) { line.remove(); });
        state.querySelectorAll('button[data-m3d-approve]').forEach(function (button) {
            var problems = mine.problems[button.getAttribute('data-m3d-approve')] || [];
            var actions = button.closest('.vk-actions');
            var line;

            if (problems.length === 0) { return; }

            button.disabled = true;
            button.title = 'Bản xem trước báo ' + problems.length + ' lỗi — chưa duyệt được';

            if (actions === null || actions.parentNode === null) { return; }

            line = make('div', 'm3d-line warn', 'Chưa duyệt được bản này: bản xem trước báo ' + problems.length + ' lỗi — ' + problems.slice(0, 3).map(function (problem) {
                return problem.code + (problem.path ? ' ở ' + problem.path : '') + ': ' + problem.message;
            }).join(' | ') + (problems.length > 3 ? ' | …' : '') + ' Lập lại bản đạt kiểm rồi duyệt bản mới.');
            line.setAttribute('data-m3d-approve-engine', button.getAttribute('data-m3d-approve'));
            actions.parentNode.insertBefore(line, actions.nextSibling);
        });
    }

    /**
     * @param {string} text
     * @param {boolean} ok
     * @return {void}
     */
    function notify(text, ok) {
        if (window.toastr && text) { window.toastr[ok ? 'success' : 'error'](text); }
    }

    /**
     * @param {string} tag
     * @param {?string} className
     * @param {?string} text
     * @return {HTMLElement}
     */
    function make(tag, className, text) {
        var element = document.createElement(tag);

        if (className) { element.className = className; }
        if (text !== undefined && text !== null) { element.textContent = text; }

        return element;
    }

    /**
     * @param {string} url
     * @return {Promise<object>}
     */
    function json(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (body) {
                    if (!response.ok) { throw new Error(body && body.message ? body.message : 'HTTP ' + response.status); }

                    return body;
                });
            });
    }

    /**
     * @param {HTMLElement} state
     * @return {boolean} whether the state must not be drawn again now: a confirm dialog of it is open
     */
    function held(state) {
        return state.querySelector('.modal.show') !== null;
    }

    /**
     * Draws the state of a block again from HTML, keeping the sections a person opened in it.
     * @param {HTMLElement} state
     * @param {string} html
     * @return {void}
     */
    function swap(state, html) {
        var opened = {};

        state.querySelectorAll('details[data-m3d-open]').forEach(function (details) { opened[details.getAttribute('data-m3d-open')] = details.open; });
        state.innerHTML = html;
        state.querySelectorAll('details[data-m3d-open]').forEach(function (details) {
            if (opened[details.getAttribute('data-m3d-open')]) { details.open = true; }
        });
    }

    /**
     * Loads the state of a block and follows what is running in it.
     * @param {HTMLElement} block
     * @return {void}
     */
    function load(block) {
        var state = block.querySelector('[data-m3d-state]');
        var mine = own(block);
        var seq = ++mine.load;

        if (state === null || !block.getAttribute('data-m3d-url')) { return; }

        mine.drawn = false;
        block.setAttribute('data-m3d-loaded', '1');
        fetch(block.getAttribute('data-m3d-url'), { credentials: 'same-origin', headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                if (response.headers.get('X-M3d-Fragment') !== '1') { throw new Error(response.ok ? 'phiên làm việc có thể đã hết — tải lại trang' : 'HTTP ' + response.status); }

                return response.text();
            })
            .then(function (html) {
                if (seq !== mine.load || !block.isConnected) { return; }

                if (held(state)) {
                    window.setTimeout(function () { if (seq === mine.load) { load(block); } }, 2000);

                    return;
                }

                swap(state, html);
                mine.drawn = true;
                mine.away = false;
                bind(block);
                wake(block);
                block.dispatchEvent(new CustomEvent('m3d:state', { bubbles: true }));
            })
            .catch(function (error) {
                var note;

                if (seq !== mine.load || !block.isConnected) { return; }

                note = state.querySelector('[data-m3d-load-error]') || make('div', 'm3d-line bad');
                note.setAttribute('data-m3d-load-error', '1');
                note.textContent = 'Không tải được trạng thái của khối 3D (' + error.message + ') — bấm ↻ Tải lại.';
                state.insertBefore(note, state.firstChild);
            });
    }

    /**
     * Lets the videos of a block that is shown read what their player shows before play: a video drawn with preload none and
     * data-m3d-preload (the block may be drawn with the page while it is closed) takes that preload once its block is open, so a closed
     * block reads none of its files.
     * @param {HTMLElement} block
     * @return {void}
     */
    function wake(block) {
        if (block.tagName === 'DETAILS' && !block.open) { return; }

        block.querySelectorAll('video[data-m3d-preload]').forEach(function (video) {
            video.preload = video.getAttribute('data-m3d-preload');
            video.removeAttribute('data-m3d-preload');
        });
    }

    /**
     * Follows what the state of a block shows as running: the exports of a shot, the export of a GLB, the run of the whole film.
     * Then it shows what belongs to the model in view (sync()), and opens the viewer once on each revision the state marks as the
     * default ([data-m3d-show][data-m3d-default]), without scrolling the page to it.
     * @param {HTMLElement} block
     * @return {void}
     */
    function bind(block) {
        var state = block.querySelector('[data-m3d-state]');
        var mine = own(block);
        var seq = ++mine.bind;
        var first;

        function alive() {
            return seq === mine.bind && block.isConnected;
        }

        function follow(url, every, onData) {
            window.setTimeout(function tick() {
                if (!alive()) { return; }

                if (document.hidden) {
                    window.setTimeout(tick, every);

                    return;
                }

                json(url)
                    .then(function (data) {
                        if (!alive()) { return; }
                        if (onData(data) !== false) { window.setTimeout(tick, every); }
                    })
                    .catch(function () {
                        if (alive()) { window.setTimeout(tick, every * 2); }
                    });
            }, every);
        }

        state.querySelectorAll('[data-m3d-progress]').forEach(function (box) {
            follow(box.getAttribute('data-url'), 1500, function (data) {
                var bar = box.querySelector('[data-m3d-bar]');
                var text = box.querySelector('[data-m3d-progress-text]');

                if (data.done) {
                    load(block);

                    return false;
                }

                if (bar !== null) { bar.style.width = Number(data.percent || 0) + '%'; }
                if (text !== null) { text.textContent = data.message + ' · khung ' + data.frame + '/' + data.frames + ' · ' + Number(data.percent || 0) + '%'; }

                return true;
            });
        });

        Object.keys(mine.exporting).forEach(function (id) {
            if (state.querySelector('[data-m3d-export="' + id + '"]') === null) { delete mine.exporting[id]; }
        });
        state.querySelectorAll('[data-m3d-export]').forEach(function (box) {
            var id = box.getAttribute('data-m3d-export');
            var started = mine.exporting[id];
            var idle = box.querySelector('[data-m3d-export-idle]');
            var wait = box.querySelector('[data-m3d-export-wait]');
            var button = state.querySelector('form[data-m3d-export-form="' + id + '"] button');

            if (box.getAttribute('data-running') === '1') {
                window.setTimeout(function () { if (alive()) { load(block); } }, 3000);

                return;
            }

            if (!started) { return; }

            if (box.getAttribute('data-log-at') !== started.logAt || Date.now() - started.at > 45000) {
                delete mine.exporting[id];

                return;
            }

            if (idle !== null) { idle.hidden = true; }
            if (wait !== null) { wait.hidden = false; }
            if (button !== null) { button.disabled = true; }
            window.setTimeout(function () { if (alive()) { load(block); } }, 3000);
        });

        gate(block);
        sync(block);

        first = state.querySelector('[data-m3d-show][data-m3d-default]');

        if (first !== null && targetOf(first).key !== mine.opened) {
            mine.opened = targetOf(first).key;
            openStage(block, [targetOf(first)], true);
        }
    }

    /**
     * Shows in the state of a block what belongs to the model its viewer has open, else to its default revision: the groups
     * [data-m3da-rev] of that model hash, its row [data-m3da-ver], that revision in the pick, the triangle count the engine gave for
     * it ([data-m3d-stat="polygons"]), and which parts are shown and selected. A block without those parts is left as it is.
     * @param {HTMLElement} block
     * @return {void}
     */
    function sync(block) {
        var state = block.querySelector('[data-m3d-state]');
        var mine = own(block);
        var stage = mine.stage;
        var first = state === null ? null : state.querySelector('[data-m3d-show][data-m3d-default]');
        var key = stage !== null && stage.targets.length === 1 ? stage.targets[0].key : (first === null ? '' : targetOf(first).key);
        var hidden = {};

        if (state === null) { return; }

        if (stage !== null && stage.bare && stage.players.length > 0) {
            stage.players[0].listParts().forEach(function (part) { hidden[part.part_id] = part.hidden === true; });
        }

        state.querySelectorAll('[data-m3da-rev]').forEach(function (group) { group.hidden = group.getAttribute('data-m3da-rev') !== key; });
        state.querySelectorAll('[data-m3da-ver]').forEach(function (row) { row.classList.toggle('on', row.getAttribute('data-m3da-ver') === key); });
        state.querySelectorAll('select[data-m3da-pick] option').forEach(function (option) { if (option.getAttribute('data-m3d-key') === key) { option.selected = true; } });
        state.querySelectorAll('[data-m3d-stat="polygons"]').forEach(function (cell) {
            cell.textContent = mine.triangles[key] === undefined ? '—' : Number(mine.triangles[key]).toLocaleString('vi-VN');
        });
        state.querySelectorAll('[data-m3da-part]').forEach(function (row) {
            var id = row.getAttribute('data-m3da-part');

            row.querySelector('input').checked = hidden[id] !== true;
            row.classList.toggle('on', stage !== null && stage.part === id);
        });
    }

    /**
     * Puts the open viewer of a block in the mode its own controls show: the wireframe while the viewer tab "wireframe" is chosen
     * (data-vtab of the block), and the drag tool that is on ([data-m3da-tool].on). A block without them is left as it is.
     * @param {HTMLElement} block
     * @return {void}
     */
    function dress(block) {
        var stage = own(block).stage;
        var drag = block.querySelector('[data-m3da-tool].on');

        if (stage === null || stage.timeline) { return; }

        stage.players.forEach(function (player) {
            if (block.hasAttribute('data-vtab')) { player.setWireframe(block.getAttribute('data-vtab') === 'wireframe'); }
            if (drag !== null) { player.setDrag(drag.getAttribute('data-m3da-tool')); }
        });
    }

    /**
     * A tool of the bare viewer: home and fit place the camera, zoom brings it closer, rotate and pan choose what dragging does and
     * stay on, full shows the viewport [data-m3da-viewport] on the whole screen or leaves it.
     * @param {HTMLElement} block
     * @param {HTMLElement} button
     * @return {void}
     */
    function useTool(block, button) {
        var name = button.getAttribute('data-m3da-tool');
        var stage = own(block).stage;
        var screen = button.closest('[data-m3da-viewport]');

        if (name === 'full') {
            if (document.fullscreenElement) {
                document.exitFullscreen().catch(function () { });
            } else if (screen !== null && typeof screen.requestFullscreen === 'function') {
                screen.requestFullscreen().catch(function () { notify('Trình duyệt không cho xem toàn màn hình.', false); });
            }

            return;
        }

        if (name === 'rotate' || name === 'pan') {
            block.querySelectorAll('[data-m3da-tool]').forEach(function (other) { other.classList.toggle('on', other === button); });
            dress(block);

            return;
        }

        if (stage === null) { return; }

        stage.players.forEach(function (player) {
            if (name === 'home') { player.home(); }
            if (name === 'fit') { player.fit(); }
            if (name === 'zoom') { player.zoom(1.25); }
        });
    }

    /**
     * Selects a part in every picture of the bare viewer and marks its row; a part clicked on the model brings its row into view.
     * @param {object} stage
     * @param {?string} id
     * @param {boolean} reveal
     * @return {void}
     */
    function choosePart(stage, id, reveal) {
        var row;

        stage.part = id;
        stage.players.forEach(function (player) { player.selectPart(id); });
        sync(stage.block);

        row = reveal && id ? stage.block.querySelector('[data-m3da-rev]:not([hidden]) [data-m3da-part="' + CSS.escape(id) + '"]') : null;
        if (row !== null && row.offsetParent !== null) { row.scrollIntoView({ block: 'nearest' }); }
    }

    /**
     * @return {Promise<object>} the preview module of the engine, imported once, with Three.js, when a viewer is first opened
     */
    function loadEngine() {
        if (engine === null) {
            engine = import(ENGINE).catch(function (error) {
                engine = null;

                throw error;
            });
        }

        return engine;
    }

    /**
     * @param {number} value
     * @return {string}
     */
    function metres(value) {
        return (Math.round(Number(value) * 1000) / 1000).toString();
    }

    /**
     * @param {number[]} point
     * @return {string}
     */
    function triple(point) {
        return '[' + (point || []).map(metres).join(', ') + ']';
    }

    /**
     * Closes the viewer of a block and frees its WebGL contexts.
     * @param {object} stage
     * @return {void}
     */
    function closeStage(stage) {
        var index = stages.indexOf(stage);

        stage.players.forEach(function (player) {
            try { player.destroy(); } catch (error) { }
        });
        stage.players = [];

        if (index !== -1) { stages.splice(index, 1); }
        if (stage.host.isConnected) {
            stage.host.innerHTML = '';
            stage.host.hidden = true;
        }

        own(stage.block).stage = null;
        if (stage.block.isConnected) {
            sync(stage.block);
            stage.block.dispatchEvent(new CustomEvent('m3d:stage', { bubbles: true, detail: { open: false } }));
        }
    }

    /**
     * Writes what the engine knows of one part: its sizes, link points, joints, states and where each number comes from.
     * @param {object} stage
     * @param {?object} info
     * @return {void}
     */
    function showInfo(stage, info) {
        var box = stage.info;
        var extent;
        var counts;
        var pick;
        var button;

        box.innerHTML = '';

        if (!info) {
            box.appendChild(make('div', 'm3d-line dim', 'Bấm vào một part trên mô hình hoặc trong danh sách để xem kích thước, điểm liên kết và khớp.'));

            return;
        }

        box.appendChild(make('div', 'm3d-line', info.part_id + ' · ' + (info.name || '') + ' (' + (info.kind || '—') + ') · dựng bằng ' + (info.generator || '—') + (info.design_parent ? ' · gắn theo thiết kế vào ' + info.design_parent : '')));

        if (info.extent_mm) {
            extent = info.extent_mm;
            box.appendChild(make('div', 'm3d-line', 'Kích thước theo thiết kế (mm): dài ' + (extent.x_to - extent.x_from) + ' (x ' + extent.x_from + ' → ' + extent.x_to + ') · rộng ' + (extent.y_max - extent.y_min) + ' (y ' + extent.y_min + ' → ' + extent.y_max + ') · cao ' + (extent.z_max - extent.z_min) + ' (z ' + extent.z_min + ' → ' + extent.z_max + ')'));
        }

        if (info.built_box_m) {
            box.appendChild(make('div', 'm3d-line', 'Hình đã dựng (m): ngang ' + metres(info.built_box_m.size[0]) + ' × cao ' + metres(info.built_box_m.size[1]) + ' × dọc ' + metres(info.built_box_m.size[2])));
        }

        box.appendChild(make('div', 'm3d-line', 'Điểm liên kết (' + (info.anchors || []).length + ')' + ((info.anchors || []).length ? ':' : '')));
        (info.anchors || []).forEach(function (anchor) {
            box.appendChild(make('div', 'm3d-line dim', anchor.id + ' · ' + anchor.kind + ' · ' + triple(anchor.position) + ' m'));
        });
        box.appendChild(make('div', 'm3d-line', 'Khớp (' + (info.joints || []).length + ')' + ((info.joints || []).length ? ':' : '')));
        (info.joints || []).forEach(function (joint) {
            box.appendChild(make('div', 'm3d-line dim', joint.id + ' · ' + joint.kind + ' · ' + joint.role + ' · tâm ' + triple(joint.pivot) + ' · trục ' + triple(joint.axis) + (joint.min === null || joint.min === undefined ? ' · không giới hạn' : ' · ' + joint.min + ' → ' + joint.max + ' ' + joint.unit)));
        });

        if ((info.variants || []).length) { box.appendChild(make('div', 'm3d-line', 'Trạng thái dựng sẵn: ' + info.variants.join(', '))); }

        counts = { source: 0, derived: 0, ai: 0 };
        (info.provenance || []).forEach(function (row) { if (counts[row.kind] !== undefined) { counts[row.kind] += 1; } });
        box.appendChild(make('div', 'm3d-line', 'Nguồn số liệu: ' + counts.source + ' lấy nguyên từ thiết kế · ' + counts.derived + ' tính theo công thức · ' + counts.ai + ' do AI đề xuất'));
        (info.provenance || []).forEach(function (row) {
            if (row.kind === 'ai') { box.appendChild(make('div', 'm3d-line dim', 'AI đề xuất ' + row.path + ' — ' + (row.basis || ''))); }
        });

        pick = stage.block.querySelector('[data-m3d-state] input[name="part_ids[]"][value="' + info.part_id + '"]');

        if (pick !== null) {
            button = make('button', 'vp-btn sm', pick.checked ? 'Đã đưa ' + info.part_id + ' vào yêu cầu sửa' : 'Đưa ' + info.part_id + ' vào yêu cầu sửa');
            button.type = 'button';
            button.addEventListener('click', function () {
                var current = stage.block.querySelector('[data-m3d-state] input[name="part_ids[]"][value="' + info.part_id + '"]');
                var details = current === null ? null : current.closest('details');

                if (current === null) { return; }

                current.checked = true;
                if (details !== null) { details.open = true; }
                button.textContent = 'Đã đưa ' + info.part_id + ' vào yêu cầu sửa';
            });
            box.appendChild(button);
        }
    }

    /**
     * Builds the controls of a mounted viewer: transport and camera of a shot, standard views, overlays, the part list and the inspection box.
     * @param {object} stage
     * @param {boolean} shot
     * @return {void}
     */
    function buildControls(stage, shot) {
        var side = stage.side;
        var primary = stage.players[0];
        var row;
        var parts;
        var list;

        function button(label, onClick, className) {
            var element = make('button', className || 'vp-btn sm', label);

            element.type = 'button';
            element.addEventListener('click', onClick);

            return element;
        }

        function each(call) {
            stage.players.forEach(function (player) { call(player); });
        }

        function observer(on) {
            stage.observer = on;
            stage.cameraButtons[0].classList.toggle('pri', !on);
            stage.cameraButtons[1].classList.toggle('pri', on);
            stage.viewButtons.forEach(function (element) { element.disabled = !on; });
        }

        side.innerHTML = '';

        if (shot) {
            row = make('div', 'vk-actions');
            row.appendChild(button('▶ Phát', function () { primary.play(); }));
            row.appendChild(button('⏸ Dừng', function () { primary.pause(); }));
            row.appendChild(button('◀ −1 khung', function () { primary.step(-1); }));
            row.appendChild(button('+1 khung ▶', function () { primary.step(1); }));
            side.appendChild(row);

            stage.scrub = make('input', 'm3d-scrub');
            stage.scrub.type = 'range';
            stage.scrub.min = '0';
            stage.scrub.step = '1';
            stage.scrub.value = '0';
            stage.scrub.setAttribute('aria-label', 'Thời điểm, ms');
            stage.scrub.addEventListener('input', function () {
                var at = Number(stage.scrub.value);

                primary.pause();
                primary.seek(at);
            });
            side.appendChild(stage.scrub);
            stage.readout = make('div', 'm3d-line', '0 ms');
            side.appendChild(stage.readout);

            row = make('div', 'vk-actions');
            stage.cameraButtons = [
                button('Camera của shot', function () { primary.setView('shot'); observer(false); }, 'vp-btn sm pri'),
                button('Góc quan sát', function () { primary.setView('three_quarter'); observer(true); })
            ];
            row.appendChild(stage.cameraButtons[0]);
            row.appendChild(stage.cameraButtons[1]);
            side.appendChild(row);
            side.appendChild(make('div', 'm3d-line dim', 'Camera của shot là khung 9:16 đúng như video xuất ra, không xoay được. Góc quan sát xoay và phóng bằng chuột, không đổi kế hoạch.'));
        }

        row = make('div', 'vk-actions');
        stage.viewButtons = VIEWS.map(function (view) {
            var element = button(view[1], function () { each(function (player) { player.setView(view[0]); }); });

            element.disabled = shot;
            row.appendChild(element);

            return element;
        });
        side.appendChild(row);

        if (shot) {
            row = make('div', 'vk-checks');
            OVERLAYS.forEach(function (overlay) {
                var label = make('label');
                var box = make('input');

                box.type = 'checkbox';
                box.addEventListener('change', function () { primary.setOverlay(overlay[0], box.checked); });
                label.appendChild(box);
                label.appendChild(document.createTextNode(' ' + overlay[1]));
                row.appendChild(label);
            });
            side.appendChild(row);
            side.appendChild(make('div', 'm3d-line dim', 'Đường camera, quỹ đạo và điểm chạm hiện ở Góc quan sát; vùng an toàn hiện ở Camera của shot.'));
        } else {
            side.appendChild(make('div', 'm3d-line dim', 'Kéo chuột để xoay, lăn chuột để phóng; các nút trên đưa về góc kiểm tra chuẩn.'));
        }

        parts = make('details', 'vk-edit');
        parts.open = !shot;
        parts.appendChild(make('summary', 'vp-btn sm', 'Part (' + primary.listParts().length + ')'));
        row = make('div', 'vk-actions');
        row.appendChild(button('Hiện tất cả', function () {
            list.querySelectorAll('input').forEach(function (box) { box.checked = true; });
            primary.listParts().forEach(function (part) { each(function (player) { player.setPartVisible(part.part_id, true); }); });
        }));
        row.appendChild(button('Ẩn tất cả', function () {
            list.querySelectorAll('input').forEach(function (box) { box.checked = false; });
            primary.listParts().forEach(function (part) { each(function (player) { player.setPartVisible(part.part_id, false); }); });
        }));
        parts.appendChild(row);
        list = make('div', 'm3d-parts');
        primary.listParts().forEach(function (part) {
            var line = make('div', 'm3d-part');
            var box = make('input');
            var name = button(part.part_id + ' · ' + (part.name || ''), function () {
                var info = primary.selectPart(part.part_id);

                stage.players.slice(1).forEach(function (player) { player.selectPart(part.part_id); });
                showInfo(stage, info);
            }, 'm3d-part-name');

            box.type = 'checkbox';
            box.checked = !part.hidden;
            box.setAttribute('aria-label', 'Hiện ' + part.part_id);
            box.addEventListener('change', function () { each(function (player) { player.setPartVisible(part.part_id, box.checked); }); });
            line.appendChild(box);
            line.appendChild(name);
            list.appendChild(line);
        });
        parts.appendChild(list);
        side.appendChild(parts);

        stage.info = make('div', 'm3d-info');
        side.appendChild(stage.info);
        showInfo(stage, null);
    }

    /**
     * Opens the viewer of a block on one target, or on two side by side, importing the engine on first use. A bare holder
     * ([data-m3d-bare]) shows the picture alone: no head, no controls of its own, its status laid over the picture.
     * @param {HTMLElement} block
     * @param {Array<{url: string, key: string, label: string, mode: string}>} targets
     * @param {boolean} [quiet] true: the page is not scrolled to the viewer (a viewer the block opens by itself)
     * @return {void}
     */
    function openStage(block, targets, quiet) {
        var host = block.querySelector('[data-m3d-stage]');
        var mine = own(block);
        var shot = targets[0].mode === 'shot';
        var bare = host !== null && host.hasAttribute('data-m3d-bare');
        var stage;
        var head;
        var main;
        var canvases;

        if (host === null) { return; }
        if (mine.stage !== null) { closeStage(mine.stage); }

        while (stages.length > 0 && stages.reduce(function (count, open) { return count + open.targets.length; }, 0) + targets.length > MAX_PLAYERS) {
            notify('Đã đóng trình xem 3D mở trước đó để giải phóng bộ nhớ đồ hoạ.', true);
            closeStage(stages[0]);
        }

        stage = { block: block, host: host, targets: targets, players: [], observer: !shot, viewButtons: [], cameraButtons: [], scrub: null, readout: null, info: null, side: null, bare: bare, part: null };
        mine.stage = stage;
        stages.push(stage);
        block.dispatchEvent(new CustomEvent('m3d:stage', { bubbles: true, detail: { open: true } }));

        host.hidden = false;
        host.innerHTML = '';
        head = make('div', 'm3d-stage-head');
        head.appendChild(make('b', null, targets.map(function (target) { return target.label; }).join('  ↔  ')));
        stage.status = make('span', 'm3d-line dim', 'Đang tải bộ dựng 3D và dữ liệu…');
        head.appendChild(stage.status);
        head.appendChild(make('span', 'grow'));
        head.appendChild((function () {
            var close = make('button', 'vp-btn sm', 'Đóng trình xem');

            close.type = 'button';
            close.addEventListener('click', function () { closeStage(stage); });

            return close;
        })());
        host.appendChild(bare ? stage.status : head);
        main = make('div', 'm3d-stage-main');
        canvases = make('div', 'm3d-canvases' + (shot ? ' shot' : '') + (targets.length > 1 ? ' pair' : ''));
        stage.views = targets.map(function (target) {
            var figure = make('figure', 'm3d-canvas');
            var view = make('div', 'm3d-view');

            if (targets.length > 1) { figure.appendChild(make('figcaption', null, target.label)); }
            figure.appendChild(view);
            canvases.appendChild(figure);

            return view;
        });
        main.appendChild(canvases);
        stage.side = make('div', 'm3d-side');
        if (!bare) { main.appendChild(stage.side); }
        host.appendChild(main);

        if (!quiet && typeof host.scrollIntoView === 'function') { host.scrollIntoView({ block: 'nearest' }); }

        Promise.all([loadEngine()].concat(targets.map(function (target) { return json(target.url); })))
            .then(function (loaded) {
                var Preview = loaded[0].Moto3DPreview || window.Moto3DPreview;

                if (mine.stage !== stage || !host.isConnected) { return; }

                return Promise.allSettled(targets.map(function (target, index) {
                    var data = loaded[index + 1];

                    return Preview.mountWithAssets(stage.views[index], {
                        model: data.model,
                        plan: data.plan || null,
                        mode: target.mode,
                        catalog: data.catalog || null,
                        catalogSha256: data.catalog_sha256 || null,
                        execution: data.execution || null,
                        props: data.props || null,
                        policy: data.policy || null,
                        policy_document: data.policy_document || null,
                        tolerances: data.tolerances || null,
                        assets: data.assets || null,
                        diagnostic: true,
                        workbench: bare,
                        onState: index === 0 && shot ? function (event) {
                            if (stage.scrub === null) { return; }

                            stage.scrub.max = String(event.duration_ms || 0);
                            if (document.activeElement !== stage.scrub) { stage.scrub.value = String(Math.round(event.t_ms)); }
                            stage.readout.textContent = (Math.round(event.t_ms * 10) / 10) + ' ms / ' + event.duration_ms + ' ms · khung ' + (event.frame + 1) + '/' + event.frame_count + (event.playing ? ' · đang phát' : '');
                        } : null,
                        onSelect: function (info) {
                            if (bare) {
                                choosePart(stage, info ? info.part_id : null, true);

                                return;
                            }

                            stage.players.forEach(function (player, other) { if (other !== index) { player.selectPart(info ? info.part_id : null); } });
                            showInfo(stage, info);
                        }
                    });
                })).then(function (results) {
                var players = results.filter(function (result) { return result.status === 'fulfilled'; }).map(function (result) { return result.value; });
                var failed = results.find(function (result) { return result.status === 'rejected'; });
                if (failed || mine.stage !== stage || !host.isConnected) {
                    players.forEach(function (player) { player.destroy(); });
                    if (failed) { throw failed.reason; }
                    return;
                }
                stage.players = players;
                if (!bare) { buildControls(stage, shot); }
                stage.status.textContent = shot ? 'Xem trước dựng từ đúng hàm trạng thái mà bản xuất video dùng.' : '';
                if (!shot) {
                    targets.forEach(function (target, index) {
                        var player = stage.players[index];

                        if (target.key && player && typeof player.meshStats === 'function' && player.valid !== false) { mine.triangles[target.key] = player.meshStats().triangles; }
                    });
                    dress(block);
                }
                sync(block);
                targets.forEach(function (target, index) {
                    var player = stage.players[index];
                    var server = loaded[index + 1].problems || [];
                    var found = engineProblems(server, player && typeof player.getProblems === 'function' ? player.getProblems() : []);
                    var drawn = target.key ? block.querySelector('[data-m3d-state] button[data-m3d-approve="' + target.key + '"]') : null;

                    if (!target.key) { return; }
                    if (found.length > 0) { mine.problems[target.key] = found; } else { delete mine.problems[target.key]; }
                    if (server.length > 0 && drawn !== null && !drawn.disabled) { load(block); }
                });
                gate(block);

                if (shot) { stage.players[0].seek(0); }
                });
            })
            .catch(function (error) {
                if (mine.stage !== stage) { return; }

                stage.status.className = 'm3d-line bad';
                stage.status.textContent = 'Không mở được trình xem 3D: ' + (error && error.message ? error.message : error);
            });
    }

    /**
     * Opens the preview of the whole timeline in the block "Xem trước toàn timeline 3D": every shot with its own plan, model and
     * camera on the time of the film, a marker at every shot boundary, the shot shown now, play, pause, seek and frame steps.
     * @param {HTMLElement} block
     * @param {{url: string, key: string, label: string, mode: string}} target
     * @return {void}
     */
    function openTimeline(block, target) {
        var host = block.querySelector('[data-m3d-stage]');
        var mine = own(block);
        var stage;
        var head;
        var main;
        var canvases;
        var figure;
        var close;

        if (host === null) { return; }
        if (mine.stage !== null) { closeStage(mine.stage); }

        while (stages.length > 0 && stages.reduce(function (count, open) { return count + open.targets.length; }, 0) + 1 > MAX_PLAYERS) {
            notify('Đã đóng trình xem 3D mở trước đó để giải phóng bộ nhớ đồ hoạ.', true);
            closeStage(stages[0]);
        }

        stage = { block: block, host: host, targets: [target], players: [], timeline: true, scrub: null, readout: null, now: null, head: null, segments: [], side: null };
        mine.stage = stage;
        stages.push(stage);

        host.hidden = false;
        host.innerHTML = '';
        head = make('div', 'm3d-stage-head');
        head.appendChild(make('b', null, target.label));
        stage.status = make('span', 'm3d-line dim', 'Đang tải bộ dựng 3D và kế hoạch của mọi shot…');
        head.appendChild(stage.status);
        head.appendChild(make('span', 'grow'));
        close = make('button', 'vp-btn sm', 'Đóng trình xem');
        close.type = 'button';
        close.addEventListener('click', function () { closeStage(stage); });
        head.appendChild(close);
        host.appendChild(head);
        main = make('div', 'm3d-stage-main');
        canvases = make('div', 'm3d-canvases shot');
        figure = make('figure', 'm3d-canvas');
        stage.view = make('div', 'm3d-view');
        figure.appendChild(stage.view);
        canvases.appendChild(figure);
        main.appendChild(canvases);
        stage.side = make('div', 'm3d-side');
        main.appendChild(stage.side);
        host.appendChild(main);

        if (typeof host.scrollIntoView === 'function') { host.scrollIntoView({ block: 'nearest' }); }

        Promise.all([loadEngine(), json(target.url)])
            .then(async function (loaded) {
                var Preview = loaded[0].Moto3DPreview || window.Moto3DPreview;
                var data = loaded[1];
                var player;

                if (mine.stage !== stage || !host.isConnected) { return; }

                player = await Preview.mountTimelineWithAssets(stage.view, {
                    entries: data.entries,
                    models: data.models,
                    catalog: data.catalog || null,
                    catalogSha256: data.catalog_sha256 || null,
                    props: data.props || null,
                    tolerances: data.tolerances || null,
                    onState: function (event) {
                        var blend = event.blend;

                        if (stage.scrub === null) { return; }

                        if (document.activeElement !== stage.scrub) { stage.scrub.value = String(Math.round(event.t_ms)); }
                        stage.head.style.left = (event.total_ms > 0 ? (event.t_ms / event.total_ms) * 100 : 0) + '%';
                        stage.segments.forEach(function (segment, index) { segment.classList.toggle('on', index === event.index); });
                        stage.now.textContent = event.shot_id + ' · shot ' + (event.index + 1) + '/' + stage.segments.length + ' · ' + (Math.round(event.local_ms * 10) / 10) + ' ms trong shot';
                        stage.readout.textContent = (Math.round(event.t_ms * 10) / 10) + ' ms / ' + event.total_ms + ' ms · khung ' + (event.frame + 1) + '/' + event.frame_count
                            + (blend ? ' · đang ' + blend.effect + ' ' + Math.round(blend.alpha * 100) + '%' : '') + (event.playing ? ' · đang phát' : '');
                    }
                });
                if (mine.stage !== stage || !host.isConnected) { player.destroy(); return; }
                stage.players = [player];
                buildTimelineControls(stage, player);
                stage.status.textContent = 'Mỗi shot dựng từ đúng hàm trạng thái mà bản xuất video của shot đó dùng.';
                player.seek(0);
            })
            .catch(function (error) {
                if (mine.stage !== stage) { return; }

                stage.status.className = 'm3d-line bad';
                stage.status.textContent = 'Không mở được bản xem trước toàn timeline: ' + (error && error.message ? error.message : error);
            });
    }

    /**
     * Builds the transport of the whole-timeline preview: play, pause, frame and shot steps, the name of the shot shown now, a
     * track with one segment per shot (its left edge is the boundary marker; a dip is marked dark), the playhead and the scrub.
     * @param {object} stage
     * @param {object} player Moto3DPreview.mountTimeline()
     * @return {void}
     */
    function buildTimelineControls(stage, player) {
        var side = stage.side;
        var sequence = player.sequence;
        var row = make('div', 'vk-actions');
        var track = make('div', 'm3d-tl-track');

        function button(label, onClick) {
            var element = make('button', 'vp-btn sm', label);

            element.type = 'button';
            element.addEventListener('click', onClick);
            row.appendChild(element);
        }

        function shotStep(delta) {
            var at = player.getState();

            player.seekShot((at ? at.index : 0) + delta);
        }

        side.innerHTML = '';
        button('▶ Phát', function () { player.play(); });
        button('⏸ Dừng', function () { player.pause(); });
        button('◀ −1 khung', function () { player.step(-1); });
        button('+1 khung ▶', function () { player.step(1); });
        button('⏮ Shot trước', function () { shotStep(-1); });
        button('Shot sau ⏭', function () { shotStep(1); });
        side.appendChild(row);

        stage.now = make('div', 'm3d-tl-now', '');
        side.appendChild(stage.now);

        stage.segments = sequence.shots.map(function (shot) {
            var segment = make('div', 'm3d-tl-seg' + (shot.transition_in && shot.transition_in.effect === 'dip' ? ' dip' : ''), shot.shot_id);

            segment.style.left = (shot.offset_ms / sequence.total_ms) * 100 + '%';
            segment.style.width = (shot.duration_ms / sequence.total_ms) * 100 + '%';
            segment.title = shot.shot_id + ' · ' + shot.offset_ms + '–' + shot.end_ms + ' ms' + (shot.transition_in ? ' · vào bằng ' + (shot.transition_in.kind || 'nối thẳng') : '');
            track.appendChild(segment);

            return segment;
        });
        stage.head = make('div', 'm3d-tl-head');
        track.appendChild(stage.head);
        track.addEventListener('click', function (event) {
            var box = track.getBoundingClientRect();

            player.pause();
            player.seek(box.width > 0 ? ((event.clientX - box.left) / box.width) * sequence.total_ms : 0);
        });
        side.appendChild(track);

        stage.scrub = make('input', 'm3d-scrub');
        stage.scrub.type = 'range';
        stage.scrub.min = '0';
        stage.scrub.max = String(sequence.total_ms);
        stage.scrub.step = '1';
        stage.scrub.value = '0';
        stage.scrub.setAttribute('aria-label', 'Thời điểm trên timeline, ms');
        stage.scrub.addEventListener('input', function () {
            var at = Number(stage.scrub.value);

            player.pause();
            player.seek(at);
        });
        side.appendChild(stage.scrub);
        stage.readout = make('div', 'm3d-line', '0 ms');
        side.appendChild(stage.readout);
        side.appendChild(make('div', 'm3d-line dim', sequence.shots.length + ' shot · ' + sequence.boundaries.length + ' điểm nối · tổng ' + sequence.total_ms + ' ms ở ' + sequence.fps + ' fps. Vạch trắng trên thanh là điểm nối hai shot; vạch đậm là điểm nối có dip. Khung hình là camera 9:16 của từng shot, không xoay được.'));
        side.appendChild(make('div', 'm3d-line dim', 'Chuyển cảnh chỉ xảy ra ở điểm nối và theo kế hoạch shot đã duyệt; mỗi shot giữ nguyên thời lượng và đường camera của nó. Danh sách khác biệt continuity ở phía trên — bấm “Tới điểm nối” để xem ngay chỗ đó.'));
    }

    /**
     * @param {HTMLElement} button a [data-m3d-show] button of a state, or an option of a revision pick with the same attributes
     * @return {{url: string, key: string, label: string, mode: string}}
     */
    function targetOf(button) {
        var mode = button.getAttribute('data-m3d-mode');

        return { url: button.getAttribute('data-m3d-url'), key: button.getAttribute('data-m3d-key') || '', label: button.getAttribute('data-m3d-label') || '', mode: mode === 'shot' || mode === 'timeline' ? mode : 'model' };
    }

    /**
     * Finds the blocks of the page: frees the viewers of blocks that left it, loads the state of every block that shows it at once
     * or was opened, and makes a block shown again after release() follow what runs in the state it kept.
     * @return {void}
     */
    function scan() {
        stages.slice().forEach(function (stage) {
            if (!stage.block.isConnected) { closeStage(stage); }
        });
        document.querySelectorAll('[data-m3d-block][data-m3d-url]').forEach(function (block) {
            var shown = block.hasAttribute('data-m3d-auto') || (block.tagName === 'DETAILS' && block.open);
            var mine;

            if (!shown) { return; }

            if (!block.hasAttribute('data-m3d-loaded')) {
                load(block);

                return;
            }

            mine = own(block);
            if (mine.away) {
                mine.away = false;
                bind(block);
            }
        });
    }

    /**
     * Reads the state of a block again now; a block the page let go of reads it when it is shown again.
     * @param {HTMLElement} block
     * @return {void}
     */
    function renew(block) {
        if (own(block).away) {
            block.removeAttribute('data-m3d-loaded');
        } else {
            load(block);
        }
    }

    /**
     * Called by the page when vpAjaxPage answered a form: the block of that form, and the block of every shot whose part was drawn
     * again, read their state again (renew()) if they read it before.
     * @param {Array<HTMLElement>|HTMLElement|null} parts
     * @param {?HTMLFormElement} form
     * @param {boolean} done
     * @return {void}
     */
    function after(parts, form, done) {
        var block = form ? (form.m3dBlock || (form.closest ? form.closest('[data-m3d-block]') : null)) : null;
        var mine;
        var model;
        var box;

        if (block && block.isConnected) {
            mine = own(block);
            model = form.getAttribute('data-m3d-export-form');

            if (done && model) {
                box = block.querySelector('[data-m3d-export="' + model + '"]');
                mine.exporting[model] = { at: Date.now(), logAt: box === null ? '' : box.getAttribute('data-log-at') };
            }

            if (block.hasAttribute('data-m3d-loaded')) { renew(block); }
        }

        (Array.isArray(parts) ? parts : []).forEach(function (part) {
            var shotBlock = part && part.id && part.id.indexOf('clip-') === 0 ? document.getElementById('m3d-shot-' + part.id.slice(5)) : null;

            if (shotBlock !== null && shotBlock !== block && shotBlock.hasAttribute('data-m3d-loaded')) { renew(shotBlock); }
        });
    }

    document.addEventListener('toggle', function (event) {
        var block = event.target;
        var mine;

        if (!(block instanceof HTMLElement) || !block.matches('details[data-m3d-block]')) { return; }

        if (block.open) {
            mine = own(block);

            if (block.getAttribute('data-m3d-url') && !block.hasAttribute('data-m3d-loaded')) {
                load(block);
            } else if (mine.away) {
                mine.away = false;
                bind(block);
            }

            wake(block);

            return;
        }

        mine = own(block);
        if (mine.stage !== null) { closeStage(mine.stage); }
    }, true);

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        var show = target === null ? null : target.closest('[data-m3d-show]');
        var compare = target === null ? null : target.closest('[data-m3d-compare]');
        var reload = target === null ? null : target.closest('[data-m3d-reload]');
        var pair = target === null ? null : target.closest('[data-m3d-pair-play]');
        var seek = target === null ? null : target.closest('[data-m3d-seek]');
        var tab = target === null ? null : target.closest('[data-m3d-tab-go]');
        var tool = target === null ? null : target.closest('[data-m3da-tool]');
        var part = target === null ? null : target.closest('[data-m3da-part] button');
        var block = target === null ? null : target.closest('[data-m3d-block]');
        var left;
        var right;
        var open;
        var attr;

        if (block === null) { return; }

        if (tab !== null) {
            attr = tab.getAttribute('data-m3d-tab-attr') === 'data-vtab' ? 'data-vtab' : 'data-tab';
            block.setAttribute(attr, tab.getAttribute('data-m3d-tab-go'));
            if (attr === 'data-vtab') { dress(block); }
        } else if (tool !== null) {
            useTool(block, tool);
        } else if (part !== null) {
            open = own(block).stage;
            if (open !== null && open.bare) { choosePart(open, part.parentNode.getAttribute('data-m3da-part'), false); }
        } else if (show !== null && show.getAttribute('data-m3d-mode') === 'timeline') {
            openTimeline(block, targetOf(show));
        } else if (seek !== null) {
            open = own(block).stage;

            if (open === null || !open.timeline || open.players.length === 0) {
                notify('Bấm “Xem trước toàn timeline” trước, rồi bấm lại để tới điểm nối này.', false);
            } else {
                open.players[0].pause();
                open.players[0].seek(Number(seek.getAttribute('data-m3d-seek')));
                if (typeof open.host.scrollIntoView === 'function') { open.host.scrollIntoView({ block: 'nearest' }); }
            }
        } else if (show !== null) {
            openStage(block, [targetOf(show)]);
        } else if (compare !== null) {
            left = block.querySelector('[data-m3d-show][data-m3d-role="in_use"]');
            right = block.querySelector('[data-m3d-show][data-m3d-role="proposed"]');
            if (left !== null && right !== null) { openStage(block, [targetOf(left), targetOf(right)]); }
        } else if (reload !== null) {
            load(block);
        } else if (pair !== null) {
            pair.closest('[data-m3d-pair]').querySelectorAll('video').forEach(function (video) {
                var played;

                video.currentTime = 0;
                played = video.play();
                if (played && typeof played.catch === 'function') { played.catch(function () { }); }
            });
        }
    });

    // The pick of a revision opens the option chosen, which carries the target of its viewer as a [data-m3d-show] button does; the box of
    // a part row shows or hides that part in the open viewer.
    document.addEventListener('change', function (event) {
        var input = event.target instanceof HTMLElement ? event.target : null;
        var block = input === null ? null : input.closest('[data-m3d-block]');
        var row = block === null ? null : input.closest('[data-m3da-part]');
        var option = block !== null && input.matches('select[data-m3da-pick]') ? input.options[input.selectedIndex] : null;
        var stage = block === null ? null : own(block).stage;

        if (row !== null && stage !== null && stage.bare) {
            stage.players.forEach(function (player) { player.setPartVisible(row.getAttribute('data-m3da-part'), input.checked); });
        } else if (option) {
            openStage(block, [targetOf(option)], true);
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var shot;
        var live;
        var part;

        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-m3d-choose')) { return; }

        shot = form.getAttribute('data-m3d-choose');
        live = document.getElementById('cpSettings' + shot);
        part = document.getElementById('clip-' + shot);

        if (part !== null && part.matches('.vp-pending, .vp-saving, .vp-unsaved')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            notify('Thiết lập của shot chưa lưu xong — chờ lưu xong rồi chọn lại.', false);

            return;
        }

        if (live !== null) {
            ['expected_revision', 'expected_source_stage', 'expected_source_hash'].forEach(function (name) {
                if (live.elements[name] && form.elements[name]) { form.elements[name].value = live.elements[name].value; }
            });
        }
    }, true);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var block = form instanceof HTMLFormElement ? form.closest('[data-m3d-block]') : null;

        if (block !== null) { form.m3dBlock = block; }
    });

    /**
     * Closes the viewer of a block, if it has one open.
     * @param {HTMLElement} block
     * @return {void}
     */
    function close(block) {
        var mine = own(block);

        if (mine.stage !== null) { closeStage(mine.stage); }
    }

    /**
     * Lets go of a block the page no longer shows: a state still loading is dropped, what its state followed stops, its viewer
     * closes and frees its WebGL contexts, and its videos pause. The state it read to the end stays drawn: scan() makes it follow
     * again once the page shows it again, and reads only a state it had not read to the end.
     * @param {HTMLElement} block
     * @return {void}
     */
    function release(block) {
        var mine = own(block);

        if (!mine.drawn) { block.removeAttribute('data-m3d-loaded'); }
        mine.away = true;
        mine.load += 1;
        mine.bind += 1;
        close(block);
        block.querySelectorAll('video').forEach(function (video) { video.pause(); });
        block.removeAttribute('data-m3d-auto');
    }

    window.vpMoto3d = { scan: scan, after: after, close: close, release: release };
    scan();
})();
