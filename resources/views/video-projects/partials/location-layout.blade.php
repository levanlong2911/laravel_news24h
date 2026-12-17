{{-- Where the 3D floor plans of a Phase 5 set stand, with the two actions on them: on the Locations screen and on the tab
     "Môi trường" of "Tạo Tài Sản 3D". Takes $id, $layout (LocationEnvironmentService::panel()) and $set (stage_id, revision,
     content_hash, prompts_hash, version, in_use, usable). --}}
@php
    $environmentOn = (bool) config('video.moto3d.enabled');
    $placeStates = [
        \App\Services\Video\Location\LocationEnvironmentService::APPROVED => ['ok', 'ĐANG DÙNG'],
        \App\Services\Video\Location\LocationEnvironmentService::READY => ['blue', 'NHÁP — CHƯA DUYỆT'],
        \App\Services\Video\Location\LocationEnvironmentService::BUILDING => ['mute', 'ĐANG DỰNG'],
        \App\Services\Video\Location\LocationEnvironmentService::FAILED => ['dg', 'DỰNG CHƯA ĐẠT'],
        \App\Services\Video\Location\LocationEnvironmentService::MISSING => ['mute', 'CHƯA DỰNG'],
    ];
    $layoutPlaces = collect($layout['places']);
    $toBuild = $layoutPlaces->whereIn('state', [\App\Services\Video\Location\LocationEnvironmentService::MISSING, \App\Services\Video\Location\LocationEnvironmentService::FAILED])->pluck('location')->all();
    $isBuilding = $layoutPlaces->contains('state', \App\Services\Video\Location\LocationEnvironmentService::BUILDING);
@endphp
<div id="locationsLayout" data-ajax-part>
    <div class="va-lbl">
        MẶT BẰNG VÀ KHUNG HÌNH 3D
        @if($layout['approved'])
            <span class="va-tag ok">ĐÃ DUYỆT CÙNG BỘ CHỮ</span>
        @elseif($layout['approved_hash'] !== null)
            <span class="va-tag blue">CÓ BẢN MỚI CHƯA DUYỆT — BẢN ĐANG DÙNG VẪN HOẠT ĐỘNG</span>
        @else
            <span class="va-tag mute">CHƯA DUYỆT</span>
        @endif
    </div>
    <div class="vs-script-scroll">
        <table class="vr-needs">
            <thead><tr><th>Địa điểm</th><th>Bản dựng</th><th>Ảnh nền</th><th>Cần xem lại</th><th>Giả định</th></tr></thead>
            <tbody>
                @foreach($layout['places'] as $place)
                    <tr>
                        <td><b>{{ $place['location'] }}</b><br><em>{{ $place['name'] }}</em></td>
                        <td>
                            <span class="va-tag {{ $placeStates[$place['state']][0] }}">{{ $placeStates[$place['state']][1] }}</span>
                            @if($place['revision'] !== null)<br>rev {{ $place['revision'] }}@endif
                            @if($place['in_use'] !== null && $place['in_use']['id'] !== $place['environment_id'])<br><em>đang dùng rev {{ $place['in_use']['revision'] }}</em>@endif
                        </td>
                        <td>
                            @foreach($place['backgrounds'] as $background)
                                @if($environmentOn)
                                    <a href="{{ route('video-projects.3d-assets', ['id' => $id, 'tab' => 'environment', 'stage' => $set['stage_id'], 'bg' => $background['id']]) }}">{{ $background['id'] }}</a>
                                @else
                                    {{ $background['id'] }}
                                @endif
                                {{ $background['name'] }}@if(! $loop->last)<br>@endif
                            @endforeach
                        </td>
                        <td>
                            @forelse($place['issues'] as $issue)
                                <div style="color:var({{ $issue['blocking'] ? '--vp-red' : '--vp-amber-fg' }})">{{ $issue['blocking'] ? 'CHẶN' : 'LƯU Ý' }}: {{ $issue['message'] }}</div>
                            @empty
                                {{ $place['revision'] === null ? '—' : 'Không có' }}
                            @endforelse
                        </td>
                        <td>@foreach($place['assumptions'] as $assumption)· {{ is_array($assumption) ? implode(' — ', array_filter(array_map(static fn (mixed $part): string => is_scalar($part) ? (string) $part : '', $assumption))) : $assumption }}<br>@endforeach</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="va-foot vl-acts">
        @if(! $environmentOn)
            <div class="ve-locked">Module 3D đang tắt (VIDEO_3D_ENABLED) — chưa dựng và chưa duyệt được mặt bằng.</div>
        @elseif(! $set['usable'])
            <div class="ve-locked">Bộ chữ này chưa đạt RULE — chưa dựng mặt bằng.</div>
        @else
            @if($isBuilding)
                <button type="button" class="vp-btn sm" disabled>Đang dựng mặt bằng…</button>
            @elseif($toBuild !== [])
                <form method="POST" action="{{ route('video-projects.3d-environment-build', $id) }}" data-ajax-whole onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="stage_id" value="{{ $set['stage_id'] }}">
                    <input type="hidden" name="content_hash" value="{{ $set['content_hash'] }}">
                    <input type="hidden" name="prompts_hash" value="{{ $set['prompts_hash'] }}">
                    <input type="hidden" name="expected_version" value="{{ $set['version'] }}">
                    <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                    @foreach($toBuild as $location)<input type="hidden" name="locations[]" value="{{ $location }}">@endforeach
                    <button class="vp-btn sm pri" data-busy="Đang dựng…" title="Dựng hình học bằng code từ bộ chữ này — không gọi AI, không đổi nội dung">Dựng mặt bằng 3D ({{ implode(', ', $toBuild) }})</button>
                </form>
            @endif
            @if($layout['approvable'])
                <form method="POST" action="{{ route('video-projects.locations-approve-layout', $id) }}" id="approveLayoutForm" data-modal="confirmApproveLayout" data-ajax-whole onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="stage_id" value="{{ $set['stage_id'] }}">
                    <input type="hidden" name="content_hash" value="{{ $set['content_hash'] }}">
                    <input type="hidden" name="prompts_hash" value="{{ $set['prompts_hash'] }}">
                    <input type="hidden" name="environment_hash" value="{{ $layout['hash'] }}">
                    <input type="hidden" name="expected_version" value="{{ $set['version'] }}">
                    <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                    @foreach($layout['members'] as $location => $member)
                        <input type="hidden" name="environments[{{ $location }}][id]" value="{{ $member['id'] }}">
                        <input type="hidden" name="environments[{{ $location }}][manifest_sha256]" value="{{ $member['manifest_sha256'] }}">
                    @endforeach
                </form>
                <button type="button" class="vp-btn sm ok" data-toggle="modal" data-target="#confirmApproveLayout" data-busy="Đang duyệt…">Duyệt chữ và mặt bằng</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmApproveLayout',
                    'form' => 'approveLayoutForm',
                    'content' => 'Duyệt bộ chữ rev '.$set['revision'].' cùng mặt bằng của '.implode(', ', array_keys($layout['members'])).' — không gọi AI, không tính tiền và không tự render.',
                    'detail' => $set['in_use']
                        ? 'Bộ chữ này đang dùng: ảnh đã chọn chỉ được giữ khi chứng minh được đầu vào của nó không đổi.'
                        : 'Bộ chữ này chưa phải bộ đang dùng: duyệt sẽ chuyển sang dùng bộ này; ảnh, lượt render và quyết định của bộ trước vẫn giữ trong lịch sử.',
                ])
            @elseif(! $layout['approved'])
                <button type="button" class="vp-btn sm" disabled>Duyệt chữ và mặt bằng</button>
                <span class="ve-key">Cần đủ một bản dựng đạt cho mỗi địa điểm rồi mới duyệt được.</span>
            @endif
        @endif
    </div>
</div>
