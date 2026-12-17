{{-- What the script asks of a background and how it is laid out on the floor plan: by its measured camera in a set that has
     them ($view['framing']), else by the viewpoint, the things and the space the set gives in words and numbers. Takes $view and $place (a background and
     its place in LocationEnvironmentService::panel()), $beats (its beats) and $open (whether the two areas are open). --}}
@php
    $frame = $view['framing'];
    $nameOf = static fn (string $ref): string => $ref.(($place['names'][$ref] ?? '') === '' ? '' : ' '.$place['names'][$ref]);
    $space = $view['action_space'];
    $lens = $frame === null ? null : round(12 / tan(deg2rad($frame['vfov_deg'] / 2)));
    $delivery = $view['camera']['frame']['delivery'] ?? null;
    $kept = $view['camera'] === null ? null : (int) round($view['camera']['action_in_crop'] * 100);
@endphp
<details class="vl-more" @if($open ?? false) open @endif>
    <summary>Yêu cầu từ kịch bản</summary>
    @foreach($view['uses'] as $use)
        @php $beat = $beats[$use['beat']] ?? null; @endphp
        <div class="ve-key"><b>{{ $use['beat'] }}</b> · {{ $use['part'] }} (thứ tự {{ $use['sequence'] }}) · vùng {{ $nameOf((string) $use['zone']) }}
            @if($beat !== null)
                <br><em>Hành động:</em> {{ $beat['action'] }}
                <br><em>Cần thấy:</em> {{ $beat['visual_intent'] }}
            @endif
        </div>
    @endforeach
</details>
<details class="vl-more" @if($open ?? false) open @endif>
    <summary>{{ $frame === null ? 'Bối cảnh' : 'Khung hình' }}</summary>
    <div class="ve-key"><b>Bố cục:</b> {{ $view['composition'] }}</div>
    @if($frame === null)
        <div class="ve-key"><b>Góc nhìn của ảnh nền:</b> {{ $view['words'] }}</div>
    @else
    <div class="ve-key"><b>Máy quay:</b> x {{ $frame['camera_m']['x_m'] }} · y {{ $frame['camera_m']['y_m'] }} · cao {{ $frame['camera_m']['h_m'] }} m, nhìn vào x {{ $frame['target_m']['x_m'] }} · y {{ $frame['target_m']['y_m'] }} · cao {{ $frame['target_m']['h_m'] }} m · góc mở dọc {{ $frame['vfov_deg'] }}° (cỡ ống kính {{ $lens }} mm)</div>
    @endif
    @if($view['camera'] !== null)
        <div class="ve-key"><b>Khung nền và vùng cắt:</b> nền {{ $view['camera']['frame']['plate'] }}, bản xuất {{ $view['camera']['frame']['delivery'] }} cắt giữa, rộng {{ round($view['camera']['crop']['width'] * 100, 1) }}% bề ngang</div>
    @endif
    <div class="ve-key"><b>Vùng hành động (bắt buộc):</b> x {{ $space['footprint']['x_m'] }} · y {{ $space['footprint']['y_m'] }} · {{ $space['footprint']['size_x_m'] }} × {{ $space['footprint']['size_y_m'] }} m, cao từ {{ $space['from_m'] }} tới {{ $space['to_m'] }} m
        @if($kept !== null)
            — <span style="color:var({{ $kept < 100 ? '--vp-amber-fg' : '--vp-green-fg' }})">{{ $kept < 100 ? "{$kept}% trong vùng cắt {$delivery}, phần còn lại bị cắt" : "trọn trong vùng cắt {$delivery}" }}</span>
        @endif
    </div>
    <div class="ve-key"><b>Mốc nhận diện (phụ):</b>
        @forelse($view['landmarks'] as $ref)
            {{ $nameOf($ref) }}@if($view['camera'] !== null) — {{ $view['camera']['landmark_in_crop'][$ref] ?? false ? "thấy trong vùng cắt {$delivery}" : 'chỉ thấy ở khung rộng, bị cắt khỏi phim' }}@endif{{ $loop->last ? '' : '; ' }}
        @empty
            —
        @endforelse
    </div>
    <div class="ve-key"><b>{{ $frame === null ? 'Vật cần thấy trong ảnh' : 'Trong khung' }}:</b> {{ implode('; ', array_map($nameOf, $view['visible'])) ?: '—' }}@if($frame !== null) · <b>Đường chân trời:</b> {{ $frame['horizon'] }}@endif</div>
    <div class="ve-key"><b>{{ $frame === null ? 'Ánh sáng' : 'Ánh sáng theo góc máy' }}:</b> {{ $view['lighting'] }}</div>
    @foreach($place['issues'] as $issue)
        @if(str_starts_with((string) ($issue['path'] ?? ''), $view['id']))
            <div class="ve-key" style="color:var({{ $issue['blocking'] ? '--vp-red' : '--vp-amber-fg' }})">{{ $issue['message'] }}</div>
        @endif
    @endforeach
</details>
