{{-- The tab "Môi trường" of the screen "Tạo Tài Sản 3D": the places of a Phase 5 set with floor plans, each background from its
     pinned camera, or from above where the set has none. Looking around is local to the page (environment-tab.js) and stores nothing. Takes $id and $environment
     (Video3DAssetScreenService::environment()). --}}
@php
    $set = $environment['set'];
    $layout = $environment['layout'];
    $locationsUrl = $set === null ? route('video-projects.locations', $id) : route('video-projects.locations', ['id' => $id, 'stage' => $set['stage_id']]);
    $documentUrl = static fn (string $environmentId): string => route('video-projects.3d-environment', ['id' => $id, 'environment' => $environmentId]);
@endphp
<section class="m3da-card m3de-head" id="m3deHead">
    <div>
        <b>Mặt bằng và khung hình của các địa điểm</b>
        @if($set !== null)
            <span class="va-tag {{ $set['in_use'] ? 'ok' : 'mute' }}">BỘ REV {{ $set['revision'] }} · {{ $set['in_use'] ? 'ĐANG DÙNG' : 'CHƯA DÙNG' }}</span>
        @endif
    </div>
    <a class="vp-btn sm" href="{{ $locationsUrl }}">← Phase 5 — Locations</a>
</section>

@if($environment['problem'] !== null)
    <div class="m3da-card m3de-note bad">Không đọc được bộ bối cảnh: {{ $environment['problem'] }}</div>
@elseif($set === null)
    <div class="m3da-card m3de-note">Dự án chưa có bộ địa điểm và bối cảnh nào — tạo ở Phase 5 trước.</div>
@elseif($layout === null)
    <div class="m3da-card m3de-note">Bộ rev {{ $set['revision'] }} không có mặt bằng số. Ảnh cũ vẫn xem được ở Phase 5; cần tạo một bộ {{ \App\Video\Moto\MotoContract::LOCATIONS_FORMAT_V8 }} để dựng mặt bằng đầy đủ.</div>
@else
    <div class="m3da-card m3de-plan">
        @include('video-projects.partials.location-layout')
    </div>

    <div class="m3de" data-env data-env-open="{{ $environment['open'] }}">
        <nav class="m3da-card m3de-list" aria-label="Ảnh nền theo địa điểm">
            @foreach($layout['places'] as $place)
                <div class="m3de-place">
                    <b>{{ $place['location'] }} · {{ $place['name'] }}</b>
                    @php
                        $versions = array_filter([
                            $place['environment_id'] === null ? null : ['id' => $place['environment_id'], 'label' => 'rev '.$place['revision'].($place['in_use']['id'] ?? null ? ($place['in_use']['id'] === $place['environment_id'] ? ' · đang dùng' : ' · nháp') : ' · nháp')],
                            $place['in_use'] === null || $place['in_use']['id'] === $place['environment_id'] ? null : ['id' => $place['in_use']['id'], 'label' => 'rev '.$place['in_use']['revision'].' · đang dùng'],
                        ]);
                    @endphp
                    @forelse($versions as $version)
                        <em>{{ $version['label'] }}</em>
                        @foreach($place['backgrounds'] as $background)
                            <button type="button" class="m3de-bg" data-env-bg="{{ $background['id'] }}" data-env-url="{{ $documentUrl($version['id']) }}"><b>{{ $background['id'] }}</b> {{ $background['name'] }}</button>
                        @endforeach
                    @empty
                        <em>chưa có bản dựng để xem</em>
                        @foreach($place['backgrounds'] as $background)
                            <button type="button" class="m3de-bg" data-env-bg="{{ $background['id'] }}"><b>{{ $background['id'] }}</b> {{ $background['name'] }}</button>
                        @endforeach
                    @endforelse
                </div>
            @endforeach
        </nav>

        <section class="m3da-card m3de-view">
            <div class="m3de-bar">
                <div role="group" aria-label="Góc xem">
                    <button type="button" class="m3de-go on" data-env-view="plate" data-env-pinned>Về camera của ảnh nền</button>
                    <button type="button" class="m3de-go" data-env-view="free">Xem tự do</button>
                    <button type="button" class="m3de-go" data-env-view="top">Nhìn từ trên</button>
                </div>
                <div role="group" aria-label="Lớp kiểm tra">
                    <label data-env-pinned><input type="checkbox" data-env-guide="crop" checked> Vùng cắt</label>
                    <label><input type="checkbox" data-env-guide="action" checked> Vùng hành động</label>
                    <label><input type="checkbox" data-env-guide="hull"> Khối xe</label>
                    <label><input type="checkbox" data-env-guide="labels"> Tên vật</label>
                    <label><input type="checkbox" data-env-guide="grid"> Lưới 1 m</label>
                    <label><input type="checkbox" data-env-guide="sun"> Hướng nắng</label>
                </div>
            </div>
            <div class="m3de-stage" data-env-stage></div>
            <div class="m3de-line" data-env-line role="status"></div>
        </section>

        <aside class="m3da-card m3de-info">
            @foreach($layout['places'] as $place)
                @foreach($place['backgrounds'] as $background)
                    <div data-env-info="{{ $background['id'] }}" hidden>
                        <h3>{{ $background['id'] }} · {{ $background['name'] }}</h3>
                        @include('video-projects.partials.location-view', ['view' => $background, 'place' => $place, 'beats' => $layout['beats'], 'open' => true])
                    </div>
                @endforeach
            @endforeach
            <p class="m3de-hint">Góc nào chưa đúng: ghi lại mã BG rồi tạo bản chữ mới ở Phase 5. Xoay, phóng và bật lớp kiểm tra ở đây không lưu gì.</p>
        </aside>
    </div>
@endif
