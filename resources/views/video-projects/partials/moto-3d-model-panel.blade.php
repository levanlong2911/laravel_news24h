@php
    $m3d = $moto3dModel ?? null;
@endphp
@if($m3d === null)
<div class="vp-panel va-anchor m3d-block" id="moto3dModel" data-m3d-block="model" data-m3d-auto data-m3d-url="{{ route('video-projects.3d-model', $id) }}" @if(($moto3dModelInitial ?? null) !== null) data-m3d-loaded @endif>
    <div class="va-head">
        <b>Mô hình Moto 3D</b>
        <em>dựng từ thiết kế, model sheet và Parts Detail đã duyệt — mỗi part một nhóm hình học; xem, kiểm từng góc rồi duyệt</em>
        <span class="grow"></span>
        <button type="button" class="vp-btn sm" data-m3d-reload>↻ Tải lại</button>
    </div>
    <div class="va-body">
        <div class="m3d-state" data-m3d-state>
            @if(($moto3dModelInitial ?? null) !== null)
                @include('video-projects.partials.moto-3d-model-panel', ['moto3dModel' => $moto3dModelInitial, 'moto3dModelInitial' => null])
            @else
                <div class="m3d-line dim">Đang tải trạng thái Mô hình Moto 3D…</div>
            @endif
        </div>
        <div class="m3d-stage" data-m3d-stage hidden></div>
    </div>
</div>
@elseif(! $m3d['supported'])
    <div class="m3d-line warn">{{ $m3d['error'] }}</div>
@else
    @php
        $sources = $m3d['sources'];
        $inUse = $m3d['in_use'];
        $latest = $m3d['latest'];
        $exports = $m3d['exports'] ?? [];
        $proposal = $latest !== null && ($inUse === null || $latest['id'] !== $inUse['id']) ? $latest : null;
        $shown = array_values(array_filter([['role' => 'in_use', 'title' => 'Đang dùng', 'view' => $inUse], ['role' => 'proposed', 'title' => 'Bản mới nhất', 'view' => $proposal]], static fn (array $entry): bool => $entry['view'] !== null));
        $statusNames = ['draft' => ['mute', 'Nháp'], 'running' => ['blue', 'Đang dựng'], 'proposed' => ['amber', 'Đề xuất — chờ duyệt'], 'approved' => ['ok', 'Đã duyệt'], 'superseded' => ['mute', 'Đã thay'], 'failed' => ['dg', 'Lỗi'], 'stale' => ['amber', 'Cần cập nhật']];
        $kindNames = ['design' => 'thiết kế', 'model_sheet' => 'model sheet', 'parts_detail' => 'Parts Detail', 'character_reference' => 'ảnh nhân vật'];
        $viewNames = ['front' => 'Trước', 'side_left' => 'Trái', 'side_right' => 'Phải', 'rear' => 'Sau', 'top' => 'Trên', 'three_quarter' => '3/4'];
        $short = static fn (?string $value, int $length = 12): string => $value === null || $value === '' ? '—' : substr((string) preg_replace('/^sha256:/', '', $value), 0, $length);
        $size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : number_format($bytes / 1024, 0).' KB';
        $tag = static fn (array $view): string => '<span class="va-tag '.e($statusNames[$view['status']][0] ?? 'mute').'">'.e($statusNames[$view['status']][1] ?? $view['status']).'</span>'
            .($view['stale'] && $view['status'] !== 'stale' ? ' <span class="va-tag amber">Cần cập nhật</span>' : '');
        $partsOf = static fn (array $view): array => array_values(array_filter((array) ($view['manifest']['parts'] ?? []), 'is_array'));
        $issueName = ['conflict' => 'Mâu thuẫn', 'gap' => 'Thiếu dữ kiện'];
    @endphp

    <div class="va-brief">
        @if($sources['ready'])
            <div class="line">
                <span class="k">Nguồn đã duyệt</span>
                <span class="v">
                    @foreach($sources['sources'] as $source)
                        {{ $kindNames[$source['kind']] ?? $source['kind'] }} {{ substr((string) $source['id'], 0, 8) }} ({{ $short($source['sha256']) }}){{ $loop->last ? '' : ' ·' }}
                    @endforeach
                    · dấu nguồn {{ $short($sources['source_fingerprint']) }}
                </span>
            </div>
        @else
            @foreach($sources['missing'] as $missing)
                <div class="line"><span class="k">Thiếu nguồn</span><span class="v" style="color:var(--vp-red)">{{ $missing }}</span></div>
            @endforeach
        @endif
        @foreach($sources['gaps'] as $gap)
            <div class="line"><span class="k">Thiếu dữ kiện</span><span class="v" style="color:var(--vp-amber-fg)">{{ is_string($gap) ? $gap : json_encode($gap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</span></div>
        @endforeach
        <div class="line">
            <span class="k">Đang dùng</span>
            <span class="v">
                @if($inUse !== null)
                    bản {{ $inUse['revision'] }} {!! $tag($inUse) !!} · {{ $short($inUse['model_sha256']) }}{{ $inUse['approved_at'] ? ' · duyệt lúc '.$inUse['approved_at'] : '' }}
                    @if($inUse['stale'])
                        <span style="color:var(--vp-amber-fg)"> · nguồn đã đổi sau khi dựng — tạo lại và duyệt bản mới; bản này và lịch sử duyệt vẫn giữ</span>
                    @endif
                @else
                    chưa có mô hình nào được duyệt — các shot chưa lập được kế hoạch chuyển động 3D
                @endif
            </span>
        </div>
    </div>

    <div class="vk-actions">
        <form method="POST" action="{{ route('video-projects.3d-model-build', $id) }}" data-ajax-form onsubmit="return vpLockForm(this)">
            @csrf
            <input type="hidden" name="operation_id" value="{{ $m3d['operation_id'] }}">
            <button class="vp-btn pri" data-busy="Đang dựng hình…" @if(! ($m3d['can_build_from_design'] ?? false)) disabled @endif>Dựng mô hình 3D từ thiết kế</button>
        </form>
        @if($inUse !== null && $proposal !== null)
            <button type="button" class="vp-btn sm" data-m3d-compare>So sánh cạnh nhau: đang dùng ↔ bản mới nhất</button>
        @endif
    </div>
    @foreach(($m3d['build_problems'] ?? []) as $problem)
        <div class="m3d-line warn">Chưa dựng bằng code: {{ $problem }}</div>
    @endforeach
    <div class="m3d-line dim">Dựng bằng code không gọi AI: giữ số đo và điểm thiết kế, bổ sung hình dạng bằng template. Xem các giả định của bản đề xuất trước khi duyệt. Không cần nhập toạ độ.</div>

    @foreach($shown as $entry)
        @php
            $view = $entry['view'];
            $parts = $partsOf($view);
            $built = count(array_filter($parts, static fn (array $part): bool => ($part['present'] ?? false) === true && ($part['generator'] ?? null) !== null));
            $proposed = count(array_filter(array_merge(...array_map(static fn (array $part): array => array_values(array_filter((array) ($part['provenance'] ?? []), 'is_array')), $parts ?: [[]])), static fn (array $row): bool => ($row['kind'] ?? null) === 'ai'));
            $export = $exports[$view['id']] ?? ['running' => false, 'last' => null, 'at' => null];
            $files = (array) ($view['previews']['views'] ?? []);
            $approvable = $entry['role'] === 'proposed' && $view['status'] === 'proposed' && ! $view['stale'] && (($view['validation']['check']['ok'] ?? false) === true);
            $gate = array_values(array_filter((array) ($view['problems'] ?? []), 'is_array'));
            $blocked = $approvable && $gate !== [];
        @endphp
        <div class="m3d-rev">
            <div class="m3d-rev-head">
                <b>{{ $entry['title'] }} — bản {{ $view['revision'] }}</b> {!! $tag($view) !!}
                <span class="m3d-line dim">{{ $short($view['model_sha256']) }} · tạo lúc {{ $view['created_at'] ?? '—' }} · {{ $built }}/{{ count($parts) }} part có hình · {{ $proposed }} mục do AI đề xuất (có ghi căn cứ)</span>
            </div>
            @if(($view['validation']['build']['mode'] ?? null) === 'procedural')
                <div class="m3d-line dim">Dựng bằng code · {{ $view['validation']['build']['template_version'] }} · {{ ($view['summary']['textures'] ?? 0) > 0 ? 'vật liệu theo bề mặt trong thiết kế, texture vẽ bằng code' : 'một vật liệu mỗi part' }}, hình dạng tham chiếu xấp xỉ.</div>
                <details class="vk-edit" data-m3d-open="model-assumptions-{{ $view['id'] }}">
                    <summary>Giả định hình học và vật liệu ({{ count($view['validation']['build']['assumptions'] ?? []) }})</summary>
                    @foreach(($view['validation']['build']['assumptions'] ?? []) as $assumption)
                        <div class="m3d-line">{{ $assumption['part_id'] }} · {{ $assumption['path'] }}: {{ $assumption['basis'] }}</div>
                    @endforeach
                </details>
            @endif
            @if($view['feedback'])
                <div class="m3d-line">Sửa từ bản trước theo góp ý: “{{ $view['feedback'] }}”</div>
            @endif
            @foreach((array) ($view['manifest']['issues'] ?? []) as $issue)
                <div class="m3d-line warn">{{ $issueName[$issue['kind'] ?? ''] ?? 'Ghi nhận' }}: {{ implode(', ', (array) ($issue['paths'] ?? [])) }} — {{ $issue['basis'] ?? '' }}</div>
            @endforeach
            @if(($view['problems'] ?? []) !== [])
                <div class="m3d-line warn" data-m3d-problems>
                    Bản này chưa qua kiểm hợp đồng dữ liệu — chưa dựng được để xem trước hay xuất video.
                    <details><summary>{{ count($view['problems']) }} lỗi kiểm</summary>@foreach($view['problems'] as $problem)<div>[{{ $problem['code'] ?? '—' }}] {{ ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ' }}{{ $problem['message'] ?? '' }}</div>@endforeach</details>
                </div>
            @endif
            <div class="vk-actions">
                <button type="button" class="vp-btn sm pri" data-m3d-show data-m3d-mode="model" data-m3d-role="{{ $entry['role'] }}" data-m3d-key="{{ $view['model_sha256'] }}"
                        data-m3d-label="{{ $entry['title'] }} · bản {{ $view['revision'] }}" data-m3d-url="{{ route('video-projects.3d-model-manifest', [$id, $view['id']]) }}">Mở trình xem 3D</button>
                @if($approvable)
                    <form method="POST" action="{{ route('video-projects.3d-model-approve', [$id, $view['id']]) }}" data-ajax-form onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="lock_version" value="{{ $view['lock_version'] }}">
                        <button class="vp-btn sm ok" data-busy="Đang duyệt…" data-m3d-approve="{{ $view['model_sha256'] }}"
                                @if($blocked) disabled title="Kiểm hợp đồng dữ liệu hiện hành còn {{ count($gate) }} lỗi — chưa duyệt được" @endif>✓ Duyệt và dùng mô hình này</button>
                    </form>
                @endif
                @if(is_string($view['glb_sha256']) && $view['glb_sha256'] !== '')
                    <a class="vp-btn sm" href="{{ route('video-projects.3d-model-glb', [$id, $view['id']]) }}">⬇ Tải GLB</a>
                @elseif(! $export['running'])
                    <form method="POST" action="{{ route('video-projects.3d-model-export', [$id, $view['id']]) }}" data-ajax-form data-m3d-export-form="{{ $view['id'] }}" onsubmit="return vpLockForm(this)">
                        @csrf
                        <button class="vp-btn sm" data-busy="Đang khởi động…">Xuất GLB</button>
                    </form>
                @endif
            </div>
            @if($blocked)
                <div class="m3d-line warn" data-m3d-approve-blocked>Chưa duyệt được bản này: kiểm hợp đồng dữ liệu chạy lại lúc này còn {{ count($gate) }} lỗi — {{ implode(' | ', array_map(static fn (array $problem): string => ($problem['code'] ?? '—').(($problem['path'] ?? '') === '' ? '' : ' ở '.$problem['path']).': '.($problem['message'] ?? ''), array_slice($gate, 0, 3))) }}{{ count($gate) > 3 ? ' | …' : '' }} Tạo lại mô hình 3D rồi duyệt bản mới.</div>
            @elseif($approvable)
                <div class="m3d-line dim" data-m3d-approve-note>Duyệt đưa bản này vào dùng thay bản đang dùng; kế hoạch chuyển động 3D dựng trên bản khác được đánh dấu cần cập nhật. Không gọi AI, không render.</div>
            @elseif($entry['role'] === 'proposed' && $view['status'] === 'proposed' && $view['stale'])
                <div class="m3d-line warn">Nguồn đã đổi sau khi dựng bản này — không duyệt được; tạo lại mô hình từ nguồn hiện hành.</div>
            @endif
            @if(is_string($view['glb_sha256']) && $view['glb_sha256'] !== '')
                <div class="m3d-line dim">GLB sha256 {{ $short($view['glb_sha256']) }} · {{ $size((int) ($view['previews']['glb']['bytes'] ?? 0)) }} · xuất lúc {{ $view['previews']['exported_at'] ?? '—' }} — GLB là bản xuất của dữ liệu mô hình bản {{ $view['revision'] }}, không sửa riêng.</div>
                @if($files !== [])
                    <details class="vk-edit" data-m3d-open="model-views-{{ $view['id'] }}">
                        <summary class="vp-btn sm">Ảnh {{ count($files) }} góc chuẩn</summary>
                        <div class="m3d-views">
                            @foreach($files as $name => $file)
                                @php
                                    $url = route('video-projects.3d-model-view', [$id, $view['id'], $name]).'?v='.substr((string) ($file['sha256'] ?? ''), 0, 12);
                                @endphp
                                <a href="{{ $url }}" target="_blank" rel="noopener">
                                    <img src="{{ $url }}" alt="{{ $viewNames[$name] ?? $name }}" loading="lazy" width="{{ (int) ($file['width'] ?? 0) }}" height="{{ (int) ($file['height'] ?? 0) }}">
                                    <span>{{ $viewNames[$name] ?? $name }}</span>
                                </a>
                            @endforeach
                        </div>
                    </details>
                @endif
            @else
                <div data-m3d-export="{{ $view['id'] }}" data-running="{{ $export['running'] ? 1 : 0 }}" data-log-at="{{ (int) $export['at'] }}">
                    @if($export['running'])
                        <div class="m3d-line"><span class="m3d-dot"></span>Đang xuất GLB và ảnh 6 góc chuẩn trên máy này (tiến trình nền) — khối này tự cập nhật khi xong.</div>
                    @else
                        <div class="m3d-line dim" data-m3d-export-idle>Xuất GLB và ảnh 6 góc chuẩn (trước, trái, phải, sau, trên, 3/4) bằng Chrome headless trên máy này — không gọi AI, không tính tiền.</div>
                        <div class="m3d-line" data-m3d-export-wait hidden><span class="m3d-dot"></span>Đã gửi lệnh xuất GLB — đang chờ tiến trình nền bắt đầu…</div>
                        @if($export['last'] !== null)
                            <div class="m3d-line bad">Lượt xuất GLB gần nhất không tạo được file: {{ $export['last'] }}</div>
                        @endif
                    @endif
                </div>
            @endif
        </div>
    @endforeach

    @if($m3d['revisions'] !== [])
        <details class="vk-edit" data-m3d-open="model-history">
            <summary class="vp-btn sm">Lịch sử {{ count($m3d['revisions']) }} bản</summary>
            @foreach($m3d['revisions'] as $view)
                <div class="m3d-history">
                    <b>bản {{ $view['revision'] }}</b> {!! $tag($view) !!}
                    <span class="m3d-line dim">
                        {{ $short($view['model_sha256']) }} · tạo lúc {{ $view['created_at'] ?? '—' }}{{ $view['approved_at'] ? ' · duyệt lúc '.$view['approved_at'] : '' }}{{ $view['selected'] ? ' · đang dùng' : '' }}
                        · dấu nguồn {{ $short($view['source_fingerprint']) }}{{ $view['feedback'] ? ' · góp ý: “'.$view['feedback'].'”' : '' }}{{ $view['glb_sha256'] ? ' · GLB '.$short($view['glb_sha256']) : '' }}
                    </span>
                    @if($view['model_sha256'])
                        <button type="button" class="vp-btn sm" data-m3d-show data-m3d-mode="model" data-m3d-role="history" data-m3d-key="{{ $view['model_sha256'] }}"
                                data-m3d-label="Bản {{ $view['revision'] }}" data-m3d-url="{{ route('video-projects.3d-model-manifest', [$id, $view['id']]) }}">Xem bản này</button>
                    @endif
                </div>
            @endforeach
        </details>
    @endif
@endif
