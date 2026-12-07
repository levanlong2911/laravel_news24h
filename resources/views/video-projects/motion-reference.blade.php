@extends('layouts.base', ['title' => 'Tham chiếu 3D'])
@section('title', 'Tham chiếu 3D')

@section('css')
<link rel="stylesheet" href="{{ asset('assets/css/video-producer.css') }}?v={{ filemtime(public_path('assets/css/video-producer.css')) }}">
<script type="importmap">{ "imports": { "three": "/assets/vendor/three/three.module.js", "three/addons/": "/assets/vendor/three/addons/" } }</script>
@endsection

@section('content')
@php
    $shots = $screen['shots'];
    $clock = static fn (int $ms): string => sprintf('%02d:%04.1f', intdiv($ms, 60000), ($ms % 60000) / 1000);
@endphp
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
        @include('video-projects.partials.moto-3d-model-panel', ['moto3dModelInitial' => $modelBlock ?? null])
    @else
        @include('video-projects.partials.motion-reference-overview', ['part' => 'head'])
        @if($screen['clip_problem'] !== null)
            <div class="vp-panel"><div class="m3d-line warn">Chưa đọc được thiết lập clip của dự án: {{ $screen['clip_problem'] }}</div></div>
        @endif
        @include('video-projects.partials.motion-reference-overview', ['part' => 'strip'])

        @include('video-projects.partials.moto-3d-model-panel', ['moto3dModelInitial' => $modelBlock ?? null])
        @include('video-projects.partials.moto-3d-timeline-panel', ['moto3dOffline' => null, 'moto3dTimelineInitial' => $timelineBlock ?? null])
        @if(config('video.moto3d.studio_enabled'))
            @include('video-projects.partials.moto-3d-studio-panel', ['id' => $id])
        @endif

        <div class="mref-main">
            <aside class="vp-panel mref-list">
                <div class="mref-list-head">
                    <b>Danh sách shot ({{ count($shots) }})</b>
                    <input type="search" class="form-control form-control-sm" placeholder="Tìm mã hoặc mô tả" data-mref-filter>
                </div>
                @include('video-projects.partials.motion-reference-overview', ['part' => 'items'])
            </aside>

            <section class="mref-detail">
                @foreach($shots as $index => $shot)
                    <div class="vp-panel mref-shot" id="m3d-shot-{{ $shot['shot_id'] }}" data-m3d-block="shot" data-m3d-shot="{{ $shot['shot_id'] }}" data-m3d-url="{{ route('video-projects.3d-shot', [$id, $shot['shot_id']]) }}" data-tab="video" data-view="mp4" @if(isset($shotBlocks[$shot['shot_id']])) data-m3d-loaded @endif hidden>
                        <div class="mref-shot-head">
                            <span class="mref-shot-id">{{ $shot['shot_id'] }}</span>
                            <div class="mref-shot-what">
                                <div class="mref-shot-purpose">{{ $shot['purpose'] ?? '—' }}</div>
                                <div class="m3d-line dim">{{ $clock($shot['start_ms']) }}–{{ $clock($shot['start_ms'] + $shot['duration_ms']) }} · dài {{ number_format($shot['duration_ms'] / 1000, 1) }} s · scene {{ $shot['scene_id'] ?? '—' }}<span data-mref-head-reason>{{ $shot['reason'] === null ? '' : ' · '.$shot['reason'] }}</span></div>
                            </div>
                            <span class="mref-shot-state" data-mref-head-state="{{ $shot['shot_id'] }}">@include('video-projects.partials.motion-reference-badge', ['shot' => $shot, 'full' => true])</span>
                            <button type="button" class="vp-btn sm" data-mref-step="-1" @if($index === 0) disabled @endif>← Trước</button>
                            <button type="button" class="vp-btn sm" data-mref-step="1" @if($index === count($shots) - 1) disabled @endif>Sau →</button>
                            <button type="button" class="vp-btn sm" data-m3d-reload title="Đọc lại trạng thái của shot">↻</button>
                        </div>
                        <div class="mref-body">
                            <div class="mref-viewer">
                                <div class="mref-switch" role="group" aria-label="Khung xem">
                                    <button type="button" class="vp-btn sm" data-mref-view="mp4">Video MP4</button>
                                    <button type="button" class="vp-btn sm" data-mref-view="model" disabled>Mô hình 3D</button>
                                </div>
                                <video class="mref-mp4" controls playsinline preload="metadata" data-mref-mp4 hidden></video>
                                <div class="mref-empty" data-mref-empty>Đang tải…</div>
                                <div class="m3d-line dim" data-mref-caption></div>
                                <div class="m3d-stage" data-m3d-stage hidden></div>
                            </div>
                            <div class="mref-side">
                                <div class="mref-tabs" role="tablist">
                                    <button type="button" class="mref-tab" data-m3d-tab-go="plan">Kế hoạch</button>
                                    <button type="button" class="mref-tab" data-m3d-tab-go="video">Video</button>
                                    <button type="button" class="mref-tab" data-m3d-tab-go="review">Duyệt <span class="mref-count" data-mref-warn hidden></span></button>
                                </div>
                                <div class="m3d-state" data-m3d-state>
                                    @if(isset($shotBlocks[$shot['shot_id']]))
                                        @include('video-projects.partials.moto-3d-shot-panel', ['shotId' => $shot['shot_id'], 'moto3dShot' => $shotBlocks[$shot['shot_id']]])
                                    @else
                                        <div class="m3d-line dim">Đang tải trạng thái…</div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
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
    var page = document.getElementById('m3dPage');
    var blocks = Array.prototype.slice.call(document.querySelectorAll('#m3dPage .mref-shot'));
    var POLL = 10000;
    var LOADING = 'Đang tải…';
    var THUMB_WIDTH = 160;
    var THUMB_WAIT = 15000;
    var THUMB_FALLBACK = 10000;
    var thumbQueue = [];
    var thumbBusy = false;
    var thumbsAllowed = false;
    var marks = {};
    var drawnAt = {};
    var summaries = {};
    var thumbs = {};
    var shown = null;
    var timer = null;
    var poll = null;
    var fetching = false;
    var again = false;

    /**
     * @param {HTMLElement} block
     * @param {string} view mp4 or model
     * @return {void}
     */
    function setView(block, view) {
        var video = block.querySelector('[data-mref-mp4]');

        block.setAttribute('data-view', view);
        block.querySelectorAll('[data-mref-view]').forEach(function (button) {
            button.classList.toggle('pri', button.getAttribute('data-mref-view') === view);
        });
        if (view === 'model' && video !== null) { video.pause(); }
    }

    /**
     * Lets go of the shot the page stops showing: its MP4 is unloaded, its viewer closes and frees the GPU, its loading and what it
     * followed stop; the state it read stays drawn for when it is shown again (vpMoto3d.release()).
     * @param {HTMLElement} block
     * @return {void}
     */
    function leave(block) {
        var video = block.querySelector('[data-mref-mp4]');

        if (window.vpMoto3d) { window.vpMoto3d.release(block); }
        if (video !== null && video.hasAttribute('src')) {
            video.pause();
            video.removeAttribute('src');
            video.load();
        }
        setView(block, 'mp4');
    }

    /**
     * @param {string} shotId
     * @return {?HTMLElement} the state of the shot in the summary, which carries its newest video (data-mref-src) and the mark of what it shows (data-mref-mark)
     */
    function itemOf(shotId) {
        return document.querySelector('#mref-items [data-mref-state="' + shotId + '"]');
    }

    /**
     * @param {HTMLElement} block
     * @return {boolean} whether the state a block shows holds: it came with the page or an answer of its own drew it, and the summary
     * has not changed for its shot since (stale())
     */
    function holds(block) {
        return drawnAt[block.getAttribute('data-m3d-shot')] !== undefined;
    }

    /**
     * The state a block drew no longer holds: it is read again the next time it is shown (now, if it is shown) and until its answer
     * comes its frame shows what the summary says (present()).
     * @param {HTMLElement} block
     * @return {void}
     */
    function stale(block) {
        delete drawnAt[block.getAttribute('data-m3d-shot')];
        block.removeAttribute('data-m3d-loaded');
    }

    /**
     * Shows in the frame of the shot shown its video at once: the one its state drew while that state holds (holds()), else the
     * newest video the summary holds of its shot, none when it holds none; a block the page does not show plays nothing.
     * @param {HTMLElement} block
     * @return {void}
     */
    function present(block) {
        var video = block.querySelector('[data-mref-mp4]');
        var empty = block.querySelector('[data-mref-empty]');
        var caption = block.querySelector('[data-mref-caption]');
        var carrier = block.querySelector('[data-mref-featured]');
        var item = itemOf(block.getAttribute('data-m3d-shot'));
        var held = carrier !== null && holds(block);
        var src = block !== shown ? '' : (held ? (carrier.getAttribute('data-src') || '') : (item === null ? '' : (item.getAttribute('data-mref-src') || '')));

        if (src !== '' && video.getAttribute('src') !== src) {
            video.setAttribute('src', src);
        } else if (src === '' && video.hasAttribute('src')) {
            video.pause();
            video.removeAttribute('src');
            video.load();
        }
        video.hidden = src === '';
        empty.hidden = src !== '';
        empty.textContent = held ? (carrier.getAttribute('data-empty') || '') : LOADING;
        caption.textContent = held && src !== '' ? (carrier.getAttribute('data-caption') || '') : '';
    }

    /**
     * Shows one shot: the shot shown before is let go of (leave()) and its video plays at once (present()). Its state came with the
     * page, so nothing is read, unless the summary said it changed or it was left before an answer of its own came (holds()).
     * @param {string} shotId
     * @param {boolean} scroll
     * @return {void}
     */
    function select(shotId, scroll) {
        var block = document.getElementById('m3d-shot-' + shotId);

        if (block === null) { return; }

        if (shown !== block) {
            if (shown !== null) { leave(shown); }
            if (!holds(block) || !block.hasAttribute('data-m3d-loaded')) { stale(block); }
        }
        shown = block;
        blocks.forEach(function (other) { other.hidden = other !== block; });
        mark();
        setView(block, block.getAttribute('data-view') || 'mp4');
        present(block);
        block.setAttribute('data-m3d-auto', '1');
        if (window.vpMoto3d) { window.vpMoto3d.scan(); }
        window.history.replaceState(null, '', '#m3d-shot-' + shotId);
        if (scroll) { block.scrollIntoView({ block: 'start', behavior: 'smooth' }); }
    }

    /** @return {void} */
    function mark() {
        var shotId = shown === null ? null : shown.getAttribute('data-m3d-shot');

        document.querySelectorAll('#m3dPage [data-mref-go]').forEach(function (link) {
            link.classList.toggle('active', link.getAttribute('data-mref-go') === shotId);
        });
    }

    /** @return {void} */
    function filter() {
        var input = document.querySelector('#m3dPage [data-mref-filter]');
        var words = input === null ? '' : input.value.trim().toLowerCase();

        document.querySelectorAll('#mref-items [data-mref-text]').forEach(function (item) {
            item.parentNode.hidden = words !== '' && item.getAttribute('data-mref-text').indexOf(words) === -1;
        });
    }

    /**
     * Keeps the frame a video of the timeline shows now as the thumbnail of its export (thumbs).
     * @param {HTMLVideoElement} video
     * @return {void}
     */
    function keep(video) {
        var canvas = document.createElement('canvas');

        canvas.width = THUMB_WIDTH;
        canvas.height = Math.round(THUMB_WIDTH * video.videoHeight / video.videoWidth);
        try {
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
            thumbs[video.getAttribute('data-mref-render')] = canvas.toDataURL('image/jpeg', 0.7);
        } catch (error) {
            return;
        }
    }

    /**
     * Shows the thumbnail of the export of a video of the timeline, when it has one, as the poster of its tile.
     * @param {HTMLVideoElement} video
     * @return {void}
     */
    function show(video) {
        var url = thumbs[video.getAttribute('data-mref-render')];

        if (url && video.poster !== url) { video.poster = url; }
    }

    /**
     * Reads one video of the timeline only long enough to draw its frame at 0.1 s (keep()), then lets go of its file, so it holds no
     * connection of the browser; done is called once, whether the frame was drawn, the file failed or it took longer than THUMB_WAIT.
     * @param {HTMLVideoElement} video
     * @param {function(): void} done
     * @return {void}
     */
    function capture(video, done) {
        var ended = false;
        var timer;

        function finish() {
            if (ended) { return; }
            ended = true;
            window.clearTimeout(timer);
            video.removeEventListener('loadedmetadata', seek);
            video.removeEventListener('seeked', grab);
            video.removeEventListener('error', finish);
            video.removeAttribute('src');
            video.preload = 'none';
            video.load();
            show(video);
            paint();
            done();
        }

        function seek() {
            video.currentTime = 0.1;
        }

        function grab() {
            if (video.videoWidth > 0) { keep(video); }
            finish();
        }

        video.addEventListener('loadedmetadata', seek);
        video.addEventListener('seeked', grab);
        video.addEventListener('error', finish);
        timer = window.setTimeout(finish, THUMB_WAIT);
        video.preload = 'auto';
        video.src = video.getAttribute('data-mref-src');
    }

    /**
     * Captures the next video of the queue of the timeline, one at a time, once thumbnails are allowed (allowThumbs()); a video the
     * summary drew again in the meantime is skipped.
     * @return {void}
     */
    function nextThumb() {
        var video;

        if (thumbBusy || !thumbsAllowed) { return; }

        while (thumbQueue.length > 0 && !thumbQueue[0].isConnected) { thumbQueue.shift(); }
        video = thumbQueue.shift();

        if (video === undefined) { return; }

        thumbBusy = true;
        capture(video, function () {
            thumbBusy = false;
            nextThumb();
        });
    }

    /**
     * Lets the thumbnails of the timeline be read, after the state of the shot shown was drawn (or after THUMB_FALLBACK when it never
     * is), so the strip never holds the connections that state needs.
     * @return {void}
     */
    function allowThumbs() {
        if (thumbsAllowed) { return; }
        thumbsAllowed = true;
        nextThumb();
    }

    /** @return {void} */
    function paint() {
        document.querySelectorAll('#mref-strip video[data-mref-render]').forEach(function (video) {
            var url = thumbs[video.getAttribute('data-mref-render')];
            var box = document.querySelector('#mref-items [data-mref-thumb="' + video.getAttribute('data-mref-frame') + '"]');

            if (url && box !== null) { box.style.backgroundImage = 'url(' + url + ')'; }
        });
    }

    /**
     * Shows the thumbnail every video of the timeline already has, and puts the others in the queue of nextThumb().
     * @return {void}
     */
    function frames() {
        document.querySelectorAll('#mref-strip video[data-mref-render]').forEach(function (video) {
            if (thumbs[video.getAttribute('data-mref-render')]) {
                show(video);

                return;
            }

            if (!video.m3dQueued) {
                video.m3dQueued = true;
                thumbQueue.push(video);
            }
        });
        paint();
        nextThumb();
    }

    /**
     * Puts the summary the server drew in place of the one shown: a video of the timeline whose export did not change is kept, so
     * it is not loaded again. A shot whose mark in the summary changed has a state that no longer holds (stale()): the shot shown
     * shows the video of the summary at once and reads its state again. Then the block of the whole timeline no longer holds either:
     * it reads its state again now when it is open, else when it is opened.
     * @param {string} html
     * @return {void}
     */
    function place(html) {
        var fresh = new DOMParser().parseFromString(html, 'text/html');
        var whole = document.getElementById('m3d-timeline');
        var changed = false;

        ['mref-head', 'mref-strip', 'mref-items'].forEach(function (id) {
            var next = fresh.getElementById(id);
            var old = document.getElementById(id);

            if (next === null || old === null) { return; }

            next.querySelectorAll('video[data-mref-render]').forEach(function (video) {
                var slot;

                if (old.querySelector('video[data-mref-render="' + video.getAttribute('data-mref-render') + '"]') !== null) {
                    slot = fresh.createElement('i');
                    slot.setAttribute('data-mref-slot', video.getAttribute('data-mref-render'));
                    video.replaceWith(slot);
                }
            });
            next = document.importNode(next, true);
            next.querySelectorAll('[data-mref-slot]').forEach(function (slot) {
                slot.replaceWith(old.querySelector('video[data-mref-render="' + slot.getAttribute('data-mref-slot') + '"]'));
            });
            old.replaceWith(next);
        });
        blocks.forEach(function (block) {
            var shotId = block.getAttribute('data-m3d-shot');
            var state = itemOf(shotId);
            var head = block.querySelector('[data-mref-head-state]');
            var reason = block.querySelector('[data-mref-head-reason]');

            if (state === null) { return; }
            if (head !== null) { head.innerHTML = state.innerHTML; }
            if (reason !== null) { reason.textContent = state.getAttribute('data-mref-reason') ? ' · ' + state.getAttribute('data-mref-reason') : ''; }
            if (summaries[shotId] !== state.getAttribute('data-mref-mark')) {
                summaries[shotId] = state.getAttribute('data-mref-mark');
                stale(block);
                changed = true;
            }
        });
        if (changed && whole !== null) { whole.removeAttribute('data-m3d-loaded'); }
        if (shown !== null) { present(shown); }
        if (window.vpMoto3d) { window.vpMoto3d.scan(); }
        mark();
        filter();
        frames();
    }

    /** @return {void} */
    function follow() {
        var head = document.getElementById('mref-head');

        if (poll === null && head !== null && head.getAttribute('data-mref-busy') === '1') {
            poll = window.setTimeout(function () {
                poll = null;
                if (document.hidden) { follow(); } else { read(); }
            }, POLL);
        }
    }

    /** @return {void} */
    function read() {
        if (fetching) {
            again = true;

            return;
        }

        fetching = true;
        fetch(page.getAttribute('data-mref-url'), { credentials: 'same-origin', headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-Mref-Part': 'overview' } })
            .then(function (response) {
                if (response.headers.get('X-Mref-Fragment') !== '1') { throw new Error('HTTP ' + response.status); }

                return response.text();
            })
            .then(place)
            .catch(function () { })
            .then(function () {
                fetching = false;
                if (again) {
                    again = false;
                    refresh();
                }
                follow();
            });
    }

    /** @return {void} */
    function refresh() {
        window.clearTimeout(timer);
        timer = window.setTimeout(read, 300);
    }

    /**
     * Shows in the frame of a shot what its state says — the one that came with the page, or the one an answer of its own just drew:
     * the state holds from now (holds()), the video and its caption or why there is none (present()), the warnings of the review and
     * whether a plan can be shown in 3D. The summary is read again when the state changed since it was last drawn.
     * @param {HTMLElement} block
     * @return {void}
     */
    function sync(block) {
        var carrier = block.querySelector('[data-mref-featured]');
        var warn = block.querySelector('[data-mref-warn]');
        var model = block.querySelector('[data-mref-view="model"]');
        var shotId = block.getAttribute('data-m3d-shot');
        var count;

        if (carrier === null) { return; }

        count = Number(carrier.getAttribute('data-warnings') || 0);
        drawnAt[shotId] = Date.now();
        present(block);
        allowThumbs();
        warn.hidden = count === 0;
        warn.textContent = '⚠ ' + count;
        model.disabled = block.querySelector('[data-mref-main]') === null;

        if (marks[shotId] !== undefined && marks[shotId] !== carrier.getAttribute('data-mark')) { refresh(); }
        marks[shotId] = carrier.getAttribute('data-mark');
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        var go = target === null ? null : target.closest('#m3dPage [data-mref-go]');
        var step = target === null ? null : target.closest('#m3dPage [data-mref-step]');
        var timeline = target === null ? null : target.closest('#m3dPage [data-mref-timeline]');
        var view = target === null ? null : target.closest('#m3dPage [data-mref-view]');
        var block = view === null ? null : view.closest('.mref-shot');
        var main;
        var at;
        var whole;

        if (go !== null) {
            event.preventDefault();
            select(go.getAttribute('data-mref-go'), go.classList.contains('mref-tile'));
        } else if (step !== null && shown !== null) {
            at = blocks.indexOf(shown) + Number(step.getAttribute('data-mref-step'));
            if (at >= 0 && at < blocks.length) { select(blocks[at].getAttribute('data-m3d-shot'), false); }
        } else if (timeline !== null) {
            whole = document.getElementById('m3d-timeline');
            event.preventDefault();
            if (whole !== null) {
                whole.open = true;
                whole.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        } else if (block !== null && view.getAttribute('data-mref-view') === 'mp4') {
            if (window.vpMoto3d) { window.vpMoto3d.close(block); }
            setView(block, 'mp4');
        } else if (block !== null) {
            main = block.querySelector('[data-mref-main]');
            if (main !== null) { main.click(); }
        }
    });

    document.addEventListener('input', function (event) {
        if (event.target instanceof Element && event.target.matches('#m3dPage [data-mref-filter]')) { filter(); }
    });

    page.addEventListener('m3d:state', function (event) {
        if (event.target.matches('.mref-shot')) { sync(event.target); }
    });

    page.addEventListener('m3d:stage', function (event) {
        if (event.target.matches('.mref-shot')) { setView(event.target, event.detail && event.detail.open ? 'model' : 'mp4'); }
    });

    function redrawn(parts, form, done) {
        if (window.vpMoto3d) { window.vpMoto3d.after(parts, form, done); }
        refresh();
    }

    var hash = /^#m3d-shot-(SC\d+_SH\d+)$/.exec(window.location.hash);

    blocks.forEach(function (block) {
        var item = itemOf(block.getAttribute('data-m3d-shot'));

        summaries[block.getAttribute('data-m3d-shot')] = item === null ? null : item.getAttribute('data-mref-mark');
        if (block.hasAttribute('data-m3d-loaded')) { sync(block); }
    });
    if (blocks.length > 0) { select(hash ? hash[1] : blocks[0].getAttribute('data-m3d-shot'), false); }
    frames();
    window.setTimeout(allowThumbs, THUMB_FALLBACK);
    follow();
    vpAjaxPage('m3dPage', redrawn, redrawn);
})();
</script>
@endsection
