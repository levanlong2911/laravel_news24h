@extends('layouts.base', ['title' => 'Tham chiếu 3D'])
@section('title', 'Tham chiếu 3D')

@section('css')
<link rel="stylesheet" href="{{ asset('assets/css/video-producer.css') }}?v={{ filemtime(public_path('assets/css/video-producer.css')) }}">
<script type="importmap">{ "imports": { "three": "/assets/vendor/three/three.module.js", "three/addons/": "/assets/vendor/three/addons/" } }</script>
@endsection

@section('content')
<div class="container-fluid vp mref" id="m3dPage" data-mref-url="{{ route('video-projects.motion-reference', $id) }}">
    @include('video-projects.partials.moto-reference-flash', ['flashId' => $flashId])

    <div class="vp-crumb">
        @include('video-projects.partials.moto-crumb-steps', ['current' => 'motion-reference'])
    </div>

    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    @if($offline !== null)
        <div class="vp-panel"><div class="m3d-line warn">{{ $offline }}</div></div>
    @elseif(! $screen['supported'])
        <div class="vp-panel"><div class="m3d-line warn">{{ $screen['error'] }}</div></div>
        @include('video-projects.partials.moto-3d-model-panel')
    @else
        @include('video-projects.partials.motion-reference-overview', ['part' => 'head'])
        @if($screen['clip_problem'] !== null)
            <div class="vp-panel"><div class="m3d-line warn">Chưa đọc được thiết lập clip của dự án: {{ $screen['clip_problem'] }}</div></div>
        @endif

        @include('video-projects.partials.moto-3d-model-panel')
        @include('video-projects.partials.moto-3d-timeline-panel')
        @if(config('video.moto3d.studio_enabled'))
            @include('video-projects.partials.moto-3d-studio-panel', ['id' => $id])
        @endif

        <div class="mref-main">
            <aside class="vp-panel mref-list">
                <div class="mref-list-head">
                    <b>Danh sách shot ({{ count($screen['shots']) }})</b>
                    <input type="search" class="form-control form-control-sm" placeholder="Tìm mã hoặc mô tả" data-mref-filter>
                </div>
                @include('video-projects.partials.motion-reference-overview', ['part' => 'items'])
            </aside>

            <section class="mref-detail">
                @if($screen['shots'] !== [])
                    <div class="vp-panel mref-shot" data-m3d-block="shot" data-mref-shot-url="{{ route('video-projects.3d-shot', [$id, 'SHOT']) }}" data-tab="video" data-view="mp4" hidden>
                        <div class="mref-shot-head">
                            <span class="mref-shot-id" data-mref-head-id></span>
                            <div class="mref-shot-what">
                                <div class="mref-shot-purpose" data-mref-head-purpose></div>
                                <div class="m3d-line dim" data-mref-head-line></div>
                            </div>
                            <button type="button" class="vp-btn sm" data-mref-step="-1">← Trước</button>
                            <button type="button" class="vp-btn sm" data-mref-step="1">Sau →</button>
                            <button type="button" class="vp-btn sm" data-m3d-reload title="Đọc lại trạng thái của shot">↻</button>
                        </div>
                        <div class="mref-body">
                            <div class="mref-viewer">
                                <div class="mref-switch" role="group" aria-label="Khung xem">
                                    <button type="button" class="vp-btn sm" data-mref-view="mp4">Video MP4</button>
                                    <button type="button" class="vp-btn sm" data-mref-view="model" disabled>Mô hình 3D</button>
                                </div>
                                <video class="mref-mp4" controls playsinline preload="metadata" data-mref-mp4 hidden></video>
                                <div class="mref-empty" data-mref-empty></div>
                                <div class="m3d-line dim" data-mref-caption></div>
                                <div class="m3d-stage" data-m3d-stage hidden></div>
                            </div>
                            <div class="mref-side">
                                <div class="mref-tabs" role="tablist">
                                    <button type="button" class="mref-tab" data-m3d-tab-go="plan">Kế hoạch</button>
                                    <button type="button" class="mref-tab" data-m3d-tab-go="video">Video</button>
                                    <button type="button" class="mref-tab" data-m3d-tab-go="review">Duyệt <span class="mref-count" data-mref-warn hidden></span></button>
                                </div>
                                <div class="m3d-state" data-m3d-state></div>
                            </div>
                        </div>
                    </div>
                @endif
            </section>
        </div>
    @endif
</div>
@endsection

@section('script')
<script src="{{ asset('assets/js/video-producer.js') }}?v={{ filemtime(public_path('assets/js/video-producer.js')) }}"></script>
<script src="{{ asset('assets/js/video-producer-moto3d.js') }}?v={{ filemtime(public_path('assets/js/video-producer-moto3d.js')) }}"></script>
<script>
(function () {
    var POLL = 10000;
    var SOON = 300;
    var BURST = 250;
    var THUMB_WIDTH = 160;
    var THUMB_WAIT = 15000;
    var THUMB_FALLBACK = 10000;
    var page = document.getElementById('m3dPage');
    var frame = page.querySelector('.mref-shot');
    var model = document.getElementById('moto3dModel');
    var whole = document.getElementById('m3d-timeline');
    var moto3d = window.vpMoto3d;
    var shown = null;
    var shownAt = 0;
    var opening = null;
    var drawn = null;
    var answered = null;
    var batch = false;
    var timer = null;
    var request = null;
    var settled = false;
    var thumbs = {};
    var thumbQueue = [];
    var reader = document.createElement('video');
    var reading = null;
    var readingLimit = null;
    var seen = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) { return; }

            seen.unobserve(entry.target);
            entry.target.mrefSeen();
        });
    });

    /**
     * Makes a call once an element comes into the view of the person.
     * @param {HTMLElement} element
     * @param {function(): void} call
     * @return {void}
     */
    function whenSeen(element, call) {
        element.mrefSeen = call;
        seen.observe(element);
    }

    /** @return {Array<HTMLElement>} the state of every shot in the list, in its order: it carries the shot (data-mref-state), its newest video (data-mref-src) and the mark of what it shows (data-mref-mark) */
    function items() {
        return Array.prototype.slice.call(document.querySelectorAll('#mref-items [data-mref-state]'));
    }

    /**
     * @param {?string} shotId
     * @return {?HTMLElement} the state of the shot in the list (items())
     */
    function itemOf(shotId) {
        return items().find(function (item) { return item.getAttribute('data-mref-state') === shotId; }) || null;
    }

    /**
     * @param {string} view mp4 or model
     * @return {void}
     */
    function setView(view) {
        frame.setAttribute('data-view', view);
        frame.querySelectorAll('[data-mref-view]').forEach(function (button) {
            button.classList.toggle('pri', button.getAttribute('data-mref-view') === view);
        });
        if (view === 'model') { frame.querySelector('[data-mref-mp4]').pause(); }
    }

    /**
     * Writes in the frame what the list says of the shot shown.
     * @return {void}
     */
    function head() {
        var all = items();
        var item = itemOf(shown);
        var row = item === null ? null : item.closest('.mref-item');
        var text = row === null ? null : row.querySelector('.mref-item-text');

        if (item === null) { return; }

        frame.querySelector('[data-mref-head-id]').textContent = shown;
        frame.querySelector('[data-mref-head-purpose]').textContent = text === null ? '—' : text.textContent;
        frame.querySelector('[data-mref-head-line]').textContent = row.querySelector('.mref-item-time').textContent + ' · ' + item.getAttribute('data-mref-line');
        frame.querySelector('[data-mref-step="-1"]').disabled = item === all[0];
        frame.querySelector('[data-mref-step="1"]').disabled = item === all[all.length - 1];
    }

    /**
     * Shows in the frame the video of the shot shown: the one its state drew, until then the newest one of the list. A video that
     * does not change goes on playing.
     * @param {boolean} [waiting] shows none yet
     * @return {void}
     */
    function present(waiting) {
        var video = frame.querySelector('[data-mref-mp4]');
        var empty = frame.querySelector('[data-mref-empty]');
        var state = frame.querySelector('[data-mref-featured]');
        var item = itemOf(shown);
        var src = state !== null ? state.getAttribute('data-src') : (item === null || waiting ? '' : item.getAttribute('data-mref-src'));

        if (src === '' && video.hasAttribute('src')) {
            video.pause();
            video.removeAttribute('src');
            video.load();
        } else if (src !== '' && video.getAttribute('src') !== src) {
            video.setAttribute('src', src);
        }
        video.hidden = src === '';
        empty.hidden = src !== '';
        empty.textContent = state === null ? 'Đang tải…' : state.getAttribute('data-empty');
        frame.querySelector('[data-mref-caption]').textContent = state === null || src === '' ? '' : state.getAttribute('data-caption');
    }

    /** @return {void} shows the video of the shot shown and reads its state */
    function bring() {
        present();
        moto3d.load(frame);
    }

    /**
     * Shows one shot in the frame: what it showed before leaves it (vpMoto3d.release()), the list gives its heading and its video
     * at once, and its state is read. While the person goes through shots faster than BURST, only the one they stop at is read.
     * @param {string} shotId
     * @return {void}
     */
    function select(shotId) {
        if (itemOf(shotId) === null) { return; }

        if (shotId !== shown) {
            shown = shotId;
            drawn = null;
            frame.hidden = false;
            moto3d.release(frame);
            frame.id = 'm3d-shot-' + shotId;
            frame.setAttribute('data-m3d-url', frame.getAttribute('data-mref-shot-url').replace('SHOT', shotId));
            frame.querySelector('[data-mref-warn]').hidden = true;
            frame.querySelector('[data-mref-view="model"]').disabled = true;
            setView('mp4');
            head();
            mark();
            window.clearTimeout(opening);
            if (Date.now() - shownAt < BURST) {
                present(true);
                opening = window.setTimeout(bring, BURST);
            } else {
                bring();
            }
            shownAt = Date.now();
        }
        window.history.replaceState(null, '', '#m3d-shot-' + shotId);
    }

    /** @return {void} */
    function mark() {
        page.querySelectorAll('[data-mref-go]').forEach(function (link) {
            link.classList.toggle('active', link.getAttribute('data-mref-go') === shown);
        });
    }

    /** @return {void} */
    function filter() {
        var input = page.querySelector('[data-mref-filter]');
        var words = input === null ? '' : input.value.trim().toLowerCase();

        document.querySelectorAll('#mref-items [data-mref-text]').forEach(function (item) {
            item.parentNode.hidden = words !== '' && item.getAttribute('data-mref-text').indexOf(words) === -1;
        });
    }

    /**
     * Shows on every shot of the list the thumbnail its video already has (thumbs, by the address of the file: a new export has its
     * own); a video without one is queued (nextThumb()) when its shot comes into view.
     * @return {void}
     */
    function frames() {
        items().forEach(function (item) {
            var file = item.getAttribute('data-mref-src');
            var box = item.closest('.mref-item').querySelector('.mref-thumb');

            if (thumbs[file]) {
                box.style.backgroundImage = 'url(' + thumbs[file] + ')';
            } else if (file !== '' && !(file in thumbs) && !box.mrefSeen) {
                whenSeen(box, function () {
                    thumbQueue.push(item);
                    nextThumb();
                });
            }
        });
    }

    /**
     * Reads the next video of the queue with the one reader of the page, only long enough to keep its frame at 0.1 s (keep()), once
     * the shot shown has what it needs (settle()). A video is read once; a shot the list drew again in the meantime is skipped.
     * @return {void}
     */
    function nextThumb() {
        var item;

        if (reading !== null || !settled) { return; }

        do {
            item = thumbQueue.shift();
        } while (item !== undefined && (!item.isConnected || item.getAttribute('data-mref-src') in thumbs));

        if (item === undefined) { return; }

        reading = item.getAttribute('data-mref-src');
        thumbs[reading] = '';
        readingLimit = window.setTimeout(finish, THUMB_WAIT);
        reader.src = reading;
    }

    /**
     * Keeps the frame the reader shows now as the thumbnail of the file it reads.
     * @return {void}
     */
    function keep() {
        var canvas = document.createElement('canvas');

        canvas.width = THUMB_WIDTH;
        canvas.height = Math.round(THUMB_WIDTH * reader.videoHeight / reader.videoWidth);
        try {
            canvas.getContext('2d').drawImage(reader, 0, 0, canvas.width, canvas.height);
            thumbs[reading] = canvas.toDataURL('image/jpeg', 0.7);
        } catch (error) {
            thumbs[reading] = '';
        }
        finish();
    }

    /**
     * Lets go of the file the reader read, so it holds no connection of the browser, and goes on with the next one: whether its frame
     * was kept, the file failed or it took longer than THUMB_WAIT.
     * @return {void}
     */
    function finish() {
        window.clearTimeout(readingLimit);
        reading = null;
        reader.removeAttribute('src');
        reader.load();
        frames();
        nextThumb();
    }

    /**
     * Once the state of the first shot was drawn (or after THUMB_FALLBACK when it never is): the thumbnails may be read, and the 3D
     * model when its block comes into view, so neither holds back the shot.
     * @return {void}
     */
    function settle() {
        if (settled) { return; }
        settled = true;
        nextThumb();
        if (model !== null) { whenSeen(model, function () { moto3d.load(model); }); }
    }

    /** @return {Object<string, string>} the mark of what the list shows of every shot, by shot */
    function marks() {
        var found = {};

        items().forEach(function (item) { found[item.getAttribute('data-mref-state')] = item.getAttribute('data-mref-mark'); });

        return found;
    }

    /**
     * Puts the list the server drew in place of the one shown. The shot shown and the whole timeline read their state again when the
     * list says something of theirs changed, except the block whose own answer told it.
     * @param {string} html
     * @param {?HTMLElement} fresh the block that read its state again since the change (answered)
     * @return {void}
     */
    function place(html, fresh) {
        var next = new DOMParser().parseFromString(html, 'text/html');
        var before = marks();
        var after;

        ['mref-head', 'mref-items'].forEach(function (id) {
            document.getElementById(id).replaceWith(next.getElementById(id));
        });
        mark();
        filter();
        frames();
        after = marks();

        if (whole !== fresh && whole.hasAttribute('data-m3d-loaded') && JSON.stringify(before) !== JSON.stringify(after)) { moto3d.renew(whole); }
        if (before[shown] === after[shown]) { return; }

        head();
        if (frame !== fresh) {
            drawn = null;
            moto3d.load(frame);
        }
    }

    /**
     * Reads the list again after a delay, in place of a read still under way: after an answer, and while something runs.
     * @param {number} delay
     * @return {void}
     */
    function schedule(delay) {
        window.clearTimeout(timer);
        if (request !== null) { request.abort(); }
        request = null;
        timer = window.setTimeout(function () {
            timer = null;
            moto3d.whenVisible(read);
        }, delay);
    }

    /**
     * Goes on reading the list while a shot or the run of the whole film is running, and only then.
     * @return {void}
     */
    function follow() {
        var summary = document.getElementById('mref-head');

        if (timer === null && request === null && summary !== null && ((batch && whole.open) || summary.getAttribute('data-mref-busy') === '1')) { schedule(POLL); }
    }

    /** @return {void} */
    function read() {
        var mine = new AbortController();

        if (request !== null || document.getElementById('mref-head') === null) { return; }

        request = mine;
        fetch(page.getAttribute('data-mref-url'), { credentials: 'same-origin', signal: mine.signal, headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-Mref-Part': 'overview' } })
            .then(function (response) {
                if (response.headers.get('X-Mref-Fragment') !== '1') { throw new Error('HTTP ' + response.status); }

                return response.text();
            })
            .then(function (html) {
                var fresh = answered;

                if (request !== mine) { return; }

                answered = null;
                place(html, fresh);
            })
            .catch(function () { })
            .then(function () {
                if (request !== mine) { return; }

                request = null;
                follow();
            });
    }

    /**
     * Shows in the frame what the state of the shot shown says, just drawn: its video and its caption or why there is none, the
     * warnings of the review and whether a plan can be shown in 3D. The list is read again when that state changed by itself, as at
     * the end of an export.
     * @return {void}
     */
    function sync() {
        var state = frame.querySelector('[data-mref-featured]');
        var warn = frame.querySelector('[data-mref-warn]');
        var before = drawn;

        settle();
        if (state === null) { return; }

        drawn = state.getAttribute('data-mark');
        warn.hidden = state.getAttribute('data-warnings') === '0';
        warn.textContent = '⚠ ' + state.getAttribute('data-warnings');
        frame.querySelector('[data-mref-view="model"]').disabled = frame.querySelector('[data-mref-main]') === null;
        present();

        if (before !== null && before !== drawn) {
            answered = frame;
            schedule(SOON);
        }
    }

    /**
     * Follows the run of the whole film while the timeline shows it running, and reads the list once when it ended.
     * @return {void}
     */
    function followBatch() {
        var ran = batch;

        batch = whole.querySelector('[data-running="1"]') !== null;
        follow();
        if (ran && !batch) {
            answered = whole;
            schedule(SOON);
        }
    }

    /**
     * An answer of a form was drawn: its block reads its state again, then the list does.
     * @param {Array<HTMLElement>|HTMLElement} parts
     * @param {HTMLFormElement} form
     * @param {boolean} done
     * @return {void}
     */
    function redrawn(parts, form, done) {
        answered = moto3d.after(form, done);
        if (answered === frame) { drawn = null; }
        schedule(SOON);
    }

    page.addEventListener('click', function (event) {
        var go = event.target.closest('[data-mref-go]');
        var step = event.target.closest('[data-mref-step]');
        var view = event.target.closest('[data-mref-view]');
        var all;
        var next;

        if (go !== null) {
            event.preventDefault();
            select(go.getAttribute('data-mref-go'));
        } else if (step !== null) {
            all = items();
            next = all[all.indexOf(itemOf(shown)) + Number(step.getAttribute('data-mref-step'))];
            if (next) { select(next.getAttribute('data-mref-state')); }
        } else if (event.target.closest('[data-mref-timeline]') !== null) {
            event.preventDefault();
            whole.open = true;
            whole.scrollIntoView({ block: 'start', behavior: 'smooth' });
        } else if (view !== null && view.getAttribute('data-mref-view') === 'mp4') {
            moto3d.close(frame);
            setView('mp4');
        } else if (view !== null) {
            frame.querySelector('[data-mref-main]').click();
        }
    });

    page.addEventListener('input', function (event) {
        if (event.target.matches('[data-mref-filter]')) { filter(); }
    });

    page.addEventListener('m3d:state', function (event) {
        if (event.target === frame) { sync(); }
        if (event.target === whole) { followBatch(); }
    });

    page.addEventListener('m3d:stage', function (event) {
        if (event.target === frame) { setView(event.detail.open ? 'model' : 'mp4'); }
    });

    reader.muted = true;
    reader.preload = 'auto';
    reader.addEventListener('loadedmetadata', function () { reader.currentTime = 0.1; });
    reader.addEventListener('seeked', keep);
    reader.addEventListener('error', finish);
    frames();
    if (frame === null) {
        settle();
    } else {
        select((itemOf(window.location.hash.replace('#m3d-shot-', '')) || items()[0]).getAttribute('data-mref-state'));
        window.setTimeout(settle, THUMB_FALLBACK);
    }
    follow();
    vpAjaxPage('m3dPage', redrawn, redrawn);
})();
</script>
@endsection
