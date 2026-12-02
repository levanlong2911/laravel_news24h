@php
    $screenStates = \App\Services\Video\MotionReferenceScreenService::class;
    $states = $screenStates::STATES;
    $job = in_array($shot['state'], $screenStates::WITH_VIDEO, true) ? ($screenStates::JOBS[$shot['job']['status'] ?? ''] ?? null) : null;
@endphp
<span class="va-tag {{ $states[$shot['state']][0] }}">{{ $states[$shot['state']][1] }}</span>
@if($job !== null)
    <span class="va-tag {{ $job[0] }}" title="{{ $shot['job']['message'] ?? '' }}">{{ $job[1] }}</span>
@endif
@if(($full ?? false) && $shot['state'] === 'in_use' && ! $shot['chosen_newest'])
    <span class="mref-note">clip AI dùng lượt {{ substr((string) $shot['chosen'], 0, 8) }}, mới nhất {{ substr((string) ($shot['export']['render_id'] ?? ''), 0, 8) }}</span>
@endif
@if(($full ?? false) && $shot['warnings'] > 0)
    <span class="mref-count" title="{{ $shot['warnings'] }} cảnh báo">⚠ {{ $shot['warnings'] }}</span>
@endif
