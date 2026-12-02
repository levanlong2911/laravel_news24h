@php
    $states = \App\Services\Video\MotionReferenceScreenService::STATES;
    $shots = $screen['shots'];
    $parts = $part === null ? ['head', 'strip', 'items'] : [$part];
    $clock = static fn (int $ms): string => sprintf('%02d:%04.1f', intdiv($ms, 60000), ($ms % 60000) / 1000);
    $fileUrl = static fn (string $shotId, string $render): string => route('video-projects.3d-shot-file', [$id, $shotId, $render]);
@endphp
@if(in_array('head', $parts, true))
    <div class="vp-panel mref-head" id="mref-head" data-mref-busy="{{ $screen['busy'] ? 1 : 0 }}">
        <div class="mref-fact mref-title">
            <span class="k">Tham chiếu 3D</span>
            <b>{{ $screen['project']['title'] !== '' ? $screen['project']['title'] : $id }}</b>
        </div>
        <div class="mref-fact"><span class="k">Định dạng video</span><b>9:16 · {{ $screen['format']['width'] }}×{{ $screen['format']['height'] }} · {{ $screen['format']['fps'] }} fps</b></div>
        <div class="mref-fact"><span class="k">Timeline</span><b>{{ $clock($screen['total_ms']) }} ({{ count($shots) }} shot)</b></div>
        <div class="mref-fact"><span class="k">Có video</span><b>{{ $screen['with_video'] }}/{{ count($shots) }}</b></div>
        <div class="mref-fact"><span class="k">Chờ duyệt</span><b>{{ $screen['counts']['proposed'] }}</b></div>
        <div class="mref-fact mref-ready">
            @if($screen['complete'])
                <span class="va-tag ok">✓ Đủ video cho Render video</span>
            @else
                <span class="va-tag amber">{{ $screen['with_video'] }}/{{ count($shots) }} shot có video</span>
            @endif
        </div>
    </div>
@endif
@if(in_array('strip', $parts, true))
    <div class="vp-panel mref-strip" id="mref-strip">
        <div class="mref-strip-head">
            <b>Timeline 3D ({{ count($shots) }} shot)</b>
            <span class="m3d-line dim">{{ $clock($screen['total_ms']) }} · thứ tự và thời lượng của kế hoạch shot đã duyệt</span>
            <span class="grow"></span>
            @foreach($states as $key => [$tone, $name])
                @if($screen['counts'][$key] > 0)
                    <span class="va-tag {{ $tone }}">{{ $name }} ({{ $screen['counts'][$key] }})</span>
                @endif
            @endforeach
            <a class="vp-btn sm" href="#m3d-timeline" data-mref-timeline>▶ Xem toàn timeline</a>
        </div>
        <ol class="mref-tiles">
            @foreach($shots as $shot)
                <li>
                    <a class="mref-tile" href="#m3d-shot-{{ $shot['shot_id'] }}" data-mref-go="{{ $shot['shot_id'] }}" title="{{ $shot['purpose'] }}">
                        @if($shot['export'] !== null)
                            <video muted playsinline preload="none" data-mref-src="{{ $fileUrl($shot['shot_id'], $shot['export']['render_id']) }}" data-mref-frame="{{ $shot['shot_id'] }}" data-mref-render="{{ $shot['export']['render_id'] }}"></video>
                        @else
                            <span class="mref-blank"></span>
                        @endif
                        <span class="mref-tile-id">{{ $shot['shot_id'] }} · {{ number_format($shot['duration_ms'] / 1000, 1) }}s</span>
                        @include('video-projects.partials.motion-reference-badge', ['shot' => $shot])
                    </a>
                </li>
            @endforeach
        </ol>
    </div>
@endif
@if(in_array('items', $parts, true))
    <ol id="mref-items">
        @foreach($shots as $shot)
            <li>
                <button type="button" class="mref-item" data-mref-go="{{ $shot['shot_id'] }}" data-mref-text="{{ mb_strtolower($shot['shot_id'].' '.$shot['purpose']) }}">
                    <span class="mref-thumb" data-mref-thumb="{{ $shot['shot_id'] }}"></span>
                    <span class="mref-item-main">
                        <span class="mref-item-top"><span class="mref-item-id">{{ $shot['shot_id'] }}</span><span class="mref-item-time">{{ $clock($shot['start_ms']) }}–{{ $clock($shot['start_ms'] + $shot['duration_ms']) }}</span></span>
                        <span class="mref-item-state" data-mref-state="{{ $shot['shot_id'] }}" data-mref-reason="{{ $shot['reason'] ?? '' }}" data-mref-src="{{ $shot['export'] === null ? '' : $fileUrl($shot['shot_id'], $shot['export']['render_id']) }}" data-mref-mark="{{ implode('|', [$shot['state'], $shot['plan_revision'] ?? '', $shot['export']['render_id'] ?? '', $shot['job']['render_id'] ?? '', $shot['job']['status'] ?? '', $shot['chosen'] ?? '', $shot['warnings'], $shot['reason'] ?? '']) }}">@include('video-projects.partials.motion-reference-badge', ['shot' => $shot, 'full' => true])</span>
                        @if($shot['purpose'] !== null)
                            <span class="mref-item-text">{{ $shot['purpose'] }}</span>
                        @endif
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
@endif
