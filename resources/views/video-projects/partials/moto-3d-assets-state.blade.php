{{-- The state of the screen "Tạo Tài Sản 3D": every part is a cell of the grid .m3da. What belongs to one revision is in a group
     [data-m3da-rev] named by its model hash; the script shows the group of the revision open in the viewer. --}}
@php
    $model = $asset['model'];
    $current = $asset['current'];
    $soon = 'Chưa có chức năng — bổ sung sau';
@endphp
@if(! $model['supported'])
    <div class="m3d-line warn">{{ $model['error'] }}</div>
@else
    @php
        $project = $asset['project'];
        $revisions = $asset['revisions'];
        $viewable = array_values(array_filter($revisions, static fn (array $revision): bool => $revision['viewable']));
        $design = $model['design'];
        $sources = $model['sources'];
        $images = $sources['images'] ?? [];
        $statusNames = ['draft' => 'Nháp', 'running' => 'Đang dựng', 'proposed' => 'Chờ duyệt', 'approved' => 'Đã duyệt', 'superseded' => 'Đã thay', 'failed' => 'Lỗi', 'stale' => 'Cần cập nhật'];
        $kindNames = ['design' => 'Thiết kế', 'model_sheet' => 'Model sheet', 'parts_detail' => 'Parts Detail'];
        $viewNames = ['front' => 'Trước', 'side_left' => 'Trái', 'side_right' => 'Phải', 'rear' => 'Sau', 'top' => 'Trên', 'three_quarter' => '3/4'];
        $issueNames = ['conflict' => 'Mâu thuẫn', 'gap' => 'Thiếu dữ kiện'];
        $stateOf = static fn (array $revision): string => $revision['stale'] ? $statusNames['stale'] : ($statusNames[$revision['status']] ?? $revision['status']);
        $when = static fn (?string $time): string => $time === null ? '—' : \Illuminate\Support\Carbon::parse($time)->format('d/m/Y H:i');
        $short = static fn (?string $hash): string => $hash === null || $hash === '' ? '—' : substr((string) preg_replace('/^sha256:/', '', $hash), 0, 12);
        $sizeOf = static fn (?array $size): string => $size === null ? '—' : implode(' × ', array_map(static fn (float $side): string => number_format($side, 2), [$size['length'], $size['width'], $size['height']])).' m';
        $swatch = static fn (mixed $color): string => is_string($color) && preg_match('/^#[0-9A-Fa-f]{3,8}$/', $color) === 1 ? $color : 'transparent';
        $viewUrl = static fn (array $revision, string $view): string => route('video-projects.3d-model-view', [$id, $revision['id'], $view]).'?v='.substr((string) ($revision['files'][$view]['sha256'] ?? ''), 0, 12);
        $hiddenUnless = static fn (array $revision): string => $current !== null && $revision['id'] === $current['id'] ? '' : 'hidden';
        $sheet = collect($images)->firstWhere('kind', 'model_sheet');
        $thumb = match (true) {
            isset($current['files']['three_quarter']) => $viewUrl($current, 'three_quarter'),
            $sheet !== null => route('video-artifacts.show', $sheet['artifact_id']),
            default => null,
        };
        $inUse = collect($revisions)->firstWhere('role', 'in_use');
        $proposed = collect($revisions)->firstWhere('role', 'proposed');
    @endphp

    <section class="m3da-card m3da-bar">
        <div class="m3da-thumb">@if($thumb !== null)<img src="{{ $thumb }}" alt="{{ $design['name'] ?? 'Mô hình xe' }}">@else<i class="fas fa-motorcycle"></i>@endif</div>
        <div class="m3da-fact project"><span>Project</span><b title="{{ $project['title'] }}">{{ $project['title'] }}</b></div>
        <span class="m3da-badge {{ $sources['ready'] ? 'ok' : 'warn' }}"><i class="fas {{ $sources['ready'] ? 'fa-check' : 'fa-exclamation' }}"></i> {{ $sources['ready'] ? 'Nguồn đã duyệt' : 'Thiếu nguồn' }}</span>
        <div class="m3da-fact"><span>Danh mục</span><b>{{ $project['category'] ?? '—' }}</b></div>
        <div class="m3da-fact"><span>Phiên bản</span><b>{{ $current === null ? 'Chưa dựng' : $current['name'].' (R'.$current['revision'].')' }}</b></div>
        <div class="m3da-fact"><span>Mục đích</span><b>Video 3D</b></div>
        <div class="m3da-fact" title="{{ $soon }}"><span>Độ phân giải mô hình</span><b class="soon">Chưa đặt</b></div>
        <div class="m3da-fact"><span>Trạng thái tài sản</span><b>{{ $current === null ? 'Chưa có' : $stateOf($current) }}</b></div>
        <button type="button" class="m3da-btn soft" disabled title="{{ $soon }}"><i class="fas fa-layer-group"></i> Quản lý tài sản 3D</button>
    </section>

    <nav class="m3da-card m3da-steps" aria-label="Các bước tạo mô hình">
        @foreach(['info' => 'Thông tin thiết kế', 'blockout' => 'Thiết kế hình khối (Blockout)', 'material' => 'Chi tiết & Vật liệu (Detail/Material)', 'review' => 'Kiểm tra & Duyệt', 'export' => 'Xuất mô hình (Export)'] as $step => $label)
            <button type="button" class="m3da-step" data-m3d-tab-go="{{ $step }}"><span>{{ $loop->iteration }}</span>{{ $label }}</button>
        @endforeach
    </nav>

    <section class="m3da-card m3da-pane" data-m3d-tab="info">
        <h2>1.&ensp;Thông tin thiết kế xe mô tô</h2>
        @foreach(array_merge($sources['ready'] ? [] : $sources['missing'], $sources['ready'] ? $model['build_problems'] : []) as $problem)
            <div class="m3d-line warn">{{ $problem }}</div>
        @endforeach
        <div class="m3da-form">
            <label class="wide"><span>Mã tài sản <i>*</i></span>
                @forelse($viewable as $revision)
                    <input data-m3da-rev="{{ $revision['model_sha256'] }}" value="MDL_{{ strtoupper(substr($revision['id'], 0, 8)) }}" readonly title="Lấy từ mã của bản dựng" {{ $hiddenUnless($revision) }}>
                @empty
                    <input value="—" readonly title="Có khi dựng xong mô hình">
                @endforelse
            </label>
            <label class="wide"><span>Tên mô hình <i>*</i></span><input value="{{ $design['name'] ?? '—' }}" readonly title="Tên trong thiết kế đã duyệt"></label>
            <label><span>Phiên bản</span>
                <select data-m3da-pick @disabled($viewable === [])>
                    @forelse($viewable as $revision)
                        <option data-m3d-mode="model" data-m3d-key="{{ $revision['model_sha256'] }}" data-m3d-label="{{ $revision['name'] }}" data-m3d-url="{{ route('video-projects.3d-model-manifest', [$id, $revision['id']]) }}" @selected($current !== null && $revision['id'] === $current['id'])>{{ $revision['name'] }}</option>
                    @empty
                        <option>Chưa dựng</option>
                    @endforelse
                </select>
            </label>
            <label><span>Loại</span><select disabled title="Màn này mới có xe mô tô"><option>Motorcycle</option></select></label>
            <div class="wide">
                <span>Nguồn thiết kế (Design Reference)</span>
                <div class="m3da-refs">
                    @foreach($images as $image)
                        <a href="{{ route('video-artifacts.show', $image['artifact_id']) }}" target="_blank" rel="noopener" title="{{ $kindNames[$image['kind']] ?? $image['kind'] }} — {{ $image['image_code'] }}"><img src="{{ route('video-artifacts.show', $image['artifact_id']) }}" alt="{{ $kindNames[$image['kind']] ?? $image['kind'] }}" loading="lazy"></a>
                    @endforeach
                    <button type="button" disabled title="{{ $soon }}"><i class="fas fa-plus"></i>Thêm ảnh</button>
                </div>
            </div>
            <label class="wide"><span>Mô tả thiết kế / Design DNA</span>
                <textarea rows="3" readonly title="Lấy từ thiết kế đã duyệt">{{ $design['concept'] ?? '' }}</textarea>
                <small>{{ mb_strlen((string) ($design['concept'] ?? '')) }} ký tự</small>
            </label>
            <h3 class="wide">Yêu cầu kỹ thuật mô hình</h3>
            <label title="{{ $soon }}"><span>Độ chi tiết</span><select disabled><option>High (Production)</option></select></label>
            <label title="Mô hình dựng theo mét"><span>Hệ đo</span><select disabled><option>Metric (m)</option></select></label>
            <label title="{{ $soon }}"><span>Đa giác (Target)</span><select disabled><option>2 – 5 triệu</option></select></label>
            <label title="{{ $soon }}"><span>UV / Texture</span><select disabled><option>PBR (4K)</option></select></label>
        </div>
        <div class="m3da-submit">
            <button type="button" class="m3da-btn gray" disabled title="{{ $soon }}"><i class="far fa-save"></i> Lưu nháp</button>
            <form method="POST" action="{{ route('video-projects.3d-model-build', $id) }}" data-ajax-form onsubmit="return vpLockForm(this)">
                @csrf
                <input type="hidden" name="operation_id" value="{{ $model['operation_id'] }}">
                <button class="m3da-btn pri" data-busy="Đang dựng hình…" title="Dựng bằng code từ thiết kế đã duyệt, không gọi AI; bản đang dùng không đổi" @disabled(! $model['can_build_from_design'])><i class="fas fa-cube"></i> Tạo mô hình 3D</button>
            </form>
        </div>
    </section>

    <section class="m3da-card m3da-pane" data-m3d-tab="blockout">
        <h2>2.&ensp;Thiết kế hình khối (Blockout)</h2>
        @forelse($viewable as $revision)
            <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                <p class="m3da-note">{{ $revision['name'] }} · {{ $revision['summary']['parts'] }} part{{ $revision['template'] === null ? '' : ' · '.$revision['template'] }}</p>
                @foreach($revision['issues'] as $issue)
                    <div class="m3d-line warn">{{ $issueNames[$issue['kind'] ?? ''] ?? 'Ghi nhận' }}: {{ implode(', ', (array) ($issue['paths'] ?? [])) }} — {{ $issue['basis'] ?? '' }}</div>
                @endforeach
                @if($revision['parts'] === [])
                    <p class="m3da-note">Danh sách part chỉ hiện cho bản đang dùng và bản mới nhất.</p>
                @endif
                <div class="m3da-parts">
                    @foreach($revision['parts'] as $part)
                        <div class="m3da-part" data-m3da-part="{{ $part['id'] }}">
                            <input type="checkbox" checked aria-label="Hiện {{ $part['name'] }}" @disabled(! $part['built'])>
                            <button type="button" title="Tô sáng part này trên mô hình">{{ $part['name'] }}</button>
                            <span>{{ $part['built'] ? $sizeOf($part['size_m']) : 'không có trên xe' }}</span>
                        </div>
                    @endforeach
                </div>
                @if($revision['assumptions'] !== [])
                    <details class="m3da-more" data-m3d-open="assumptions-{{ $revision['id'] }}">
                        <summary>Giả định khi dựng ({{ count($revision['assumptions']) }})</summary>
                        @foreach($revision['assumptions'] as $assumption)
                            <div class="m3d-line dim">{{ $assumption['part_id'] ?? '—' }} · {{ $assumption['path'] ?? '' }}: {{ $assumption['basis'] ?? '' }}</div>
                        @endforeach
                    </details>
                @endif
            </div>
        @empty
            <p class="m3da-note">Chưa có mô hình — bấm “Tạo mô hình 3D” ở bước 1.</p>
        @endforelse
    </section>

    <section class="m3da-card m3da-pane" data-m3d-tab="material">
        <h2>3.&ensp;Chi tiết &amp; Vật liệu</h2>
        @forelse($viewable as $revision)
            <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                <p class="m3da-note">{{ $revision['name'] }} · {{ count($revision['summary']['materials']) }} vật liệu{{ $revision['summary']['textures'] > 0 ? ', '.$revision['summary']['textures'].' loại bề mặt có texture vẽ bằng code' : ' màu phẳng, chưa có texture và UV' }}</p>
                @foreach($revision['summary']['materials'] as $material)
                    <div class="m3da-material">
                        <i style="background: {{ $swatch($material['color']) }}"></i>
                        <div>
                            <b>{{ $material['label'] ?? 'Không tên' }}</b>
                            <span>{{ $material['color'] ?? '—' }} · nhám {{ is_numeric($material['roughness']) ? $material['roughness'] : '—' }} · kim loại {{ is_numeric($material['metalness']) ? $material['metalness'] : '—' }}</span>
                            <span>{{ implode(', ', $material['parts']) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        @empty
            <p class="m3da-note">Chưa có mô hình — bấm “Tạo mô hình 3D” ở bước 1.</p>
        @endforelse
    </section>

    <section class="m3da-card m3da-pane" data-m3d-tab="review">
        <h2>4.&ensp;Kiểm tra &amp; Duyệt</h2>
        <h3>Nguồn đã duyệt</h3>
        @foreach($sources['sources'] ?? [] as $source)
            <div class="m3da-row"><span>{{ $kindNames[$source['kind']] ?? $source['kind'] }}</span><b>{{ $short($source['sha256']) }}</b></div>
        @endforeach
        @foreach(array_merge($sources['ready'] ? [] : $sources['missing'], $sources['gaps']) as $gap)
            <div class="m3d-line warn">{{ is_string($gap) ? $gap : json_encode($gap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</div>
        @endforeach
        <h3>Mô hình</h3>
        @forelse($viewable as $revision)
            <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                <div class="m3da-row"><span>Bản đang xem</span><b>{{ $revision['name'] }} – {{ $stateOf($revision) }}</b></div>
                <div class="m3da-row"><span>Tạo lúc</span><b>{{ $when($revision['created_at']) }}</b></div>
                @if($revision['approved_at'] !== null)
                    <div class="m3da-row"><span>Duyệt lúc</span><b>{{ $when($revision['approved_at']) }}</b></div>
                @endif
                @if($revision['role'] !== 'history')
                    <div class="m3da-row"><span>Kiểm dữ liệu dựng</span><b>{{ $revision['problems'] === [] ? 'Đạt' : count($revision['problems']).' lỗi' }}</b></div>
                @endif
                @foreach($revision['problems'] as $problem)
                    <div class="m3d-line warn">[{{ $problem['code'] ?? '—' }}] {{ ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ' }}{{ $problem['message'] ?? '' }}</div>
                @endforeach
                @if($revision['stale'])
                    <div class="m3d-line warn">Nguồn đã đổi sau khi dựng bản này — tạo lại mô hình rồi duyệt bản mới.</div>
                @elseif($revision['approvable'] && ! $revision['blocked'])
                    <p class="m3da-note">Duyệt sẽ đưa {{ $revision['name'] }} vào dùng; kế hoạch chuyển động 3D dựng trên bản khác được đánh dấu cần cập nhật.</p>
                @endif
            </div>
        @empty
            <p class="m3da-note">Chưa có mô hình để duyệt.</p>
        @endforelse
        @if($inUse !== null && $proposed !== null && $proposed['viewable'])
            <button type="button" class="m3da-btn" data-m3d-compare><i class="fas fa-columns"></i> So sánh {{ $inUse['name'] }} ↔ {{ $proposed['name'] }}</button>
        @endif
    </section>

    <section class="m3da-card m3da-pane" data-m3d-tab="export">
        <h2>5.&ensp;Xuất mô hình (Export)</h2>
        @forelse($viewable as $revision)
            <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                @if($revision['glb'] !== null)
                    <div class="m3da-row"><span>{{ $revision['name'] }} – GLB</span><b>{{ number_format($revision['glb']['bytes'] / 1048576, 1) }} MB</b></div>
                    <div class="m3da-row"><span>Xuất lúc</span><b>{{ $when($revision['glb']['at']) }}</b></div>
                    <div class="m3da-views">
                        @foreach($revision['files'] as $name => $file)
                            <a href="{{ $viewUrl($revision, $name) }}" target="_blank" rel="noopener"><img src="{{ $viewUrl($revision, $name) }}" alt="{{ $viewNames[$name] ?? $name }}" loading="lazy"><span>{{ $viewNames[$name] ?? $name }}</span></a>
                        @endforeach
                    </div>
                @elseif($revision['export'] !== null)
                    <div data-m3d-export="{{ $revision['id'] }}" data-running="{{ $revision['export']['running'] ? 1 : 0 }}" data-log-at="{{ (int) $revision['export']['at'] }}">
                        @if($revision['export']['running'])
                            <div class="m3d-line"><span class="m3d-dot"></span>Đang xuất GLB và ảnh 6 góc của {{ $revision['name'] }} — màn này tự cập nhật khi xong.</div>
                        @else
                            <p class="m3da-note" data-m3d-export-idle>{{ $revision['name'] }} chưa xuất. Nút “Xuất mô hình” tạo file GLB và ảnh 6 góc chuẩn ngay trên máy chủ, không gọi AI.</p>
                            <div class="m3d-line" data-m3d-export-wait hidden><span class="m3d-dot"></span>Đã gửi lệnh xuất — đang chờ bắt đầu…</div>
                            @if($revision['export']['last'] !== null)
                                <div class="m3d-line bad">Lượt xuất gần nhất không tạo được file: {{ $revision['export']['last'] }}</div>
                            @endif
                        @endif
                    </div>
                @else
                    <p class="m3da-note">{{ $revision['name'] }} là bản cũ và chưa từng xuất file.</p>
                @endif
            </div>
        @empty
            <p class="m3da-note">Chưa có mô hình để xuất.</p>
        @endforelse
        <p class="m3da-note">Định dạng hiện có: GLB (glTF nhị phân). OBJ bổ sung sau.</p>
    </section>

    {{-- Laid over the viewport of the viewer while its tab "Vật liệu" or "Thông số" is chosen. --}}
    <div class="m3da-over">
        <div class="m3da-vpane" data-m3da-vtab="materials">
            @foreach($viewable as $revision)
                <div class="m3da-swatches" data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                    @foreach($revision['summary']['materials'] as $material)
                        <div><i style="background: {{ $swatch($material['color']) }}"></i><b>{{ $material['label'] ?? 'Không tên' }}</b><span>{{ count($material['parts']) }} part</span></div>
                    @endforeach
                </div>
            @endforeach
        </div>
        <div class="m3da-vpane" data-m3da-vtab="specs">
            @foreach($viewable as $revision)
                <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                    <div class="m3da-row"><span>Phiên bản</span><b>{{ $revision['name'] }} – {{ $stateOf($revision) }}</b></div>
                    <div class="m3da-row"><span>Dài × Rộng × Cao</span><b>{{ $sizeOf($revision['summary']['size_m']) }}</b></div>
                    <div class="m3da-row"><span>Part</span><b>{{ $revision['summary']['parts'] }}</b></div>
                    <div class="m3da-row"><span>Đơn vị</span><b>mét, tỷ lệ 1.00</b></div>
                    <div class="m3da-row"><span>Trục</span><b>X trái · Y lên · Z đầu xe</b></div>
                    <div class="m3da-row"><span>Mã mô hình</span><b>{{ $short($revision['model_sha256']) }}</b></div>
                    <div class="m3da-row"><span>Dấu nguồn</span><b>{{ $short($revision['source_fingerprint']) }}</b></div>
                </div>
            @endforeach
        </div>
    </div>

    <aside class="m3da-side">
        <section class="m3da-card">
            @forelse($viewable as $revision)
                <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                    <h2>Thông số mô hình ({{ $revision['name'] }})</h2>
                    <div class="m3da-row"><span>Số đa giác</span><b data-m3d-stat="polygons">—</b></div>
                    <div class="m3da-row"><span>Số vật liệu</span><b>{{ count($revision['summary']['materials']) }}</b></div>
                    <div class="m3da-row"><span>Texture</span><b>{{ $revision['summary']['textures'] > 0 ? $revision['summary']['textures'].' loại, vẽ bằng code' : 'Chưa có (màu phẳng)' }}</b></div>
                    <div class="m3da-row"><span>Kích thước (L × W × H)</span><b>{{ $sizeOf($revision['summary']['size_m']) }}</b></div>
                    <div class="m3da-row"><span>Tỷ lệ</span><b>1.00 (Real scale)</b></div>
                </div>
            @empty
                <h2>Thông số mô hình</h2>
                <p class="m3da-note">Có khi dựng xong mô hình đầu tiên.</p>
            @endforelse
        </section>

        <section class="m3da-card" id="m3daVersions">
            <h2>Phiên bản</h2>
            @forelse($revisions as $revision)
                @php $target = 'data-m3d-mode="model" data-m3d-role="'.$revision['role'].'" data-m3d-key="'.e($revision['model_sha256']).'" data-m3d-label="'.e($revision['name']).'" data-m3d-url="'.e(route('video-projects.3d-model-manifest', [$id, $revision['id']])).'"'; @endphp
                <div class="m3da-ver" data-m3da-ver="{{ $revision['model_sha256'] }}">
                    <button type="button" class="m3da-ver-main" title="Mở bản này trong trình xem" @if($revision['viewable']) data-m3d-show {!! $target !!} @else disabled @endif @if($current !== null && $revision['id'] === $current['id']) data-m3d-default @endif>
                        <i class="{{ $revision['role'] === 'in_use' ? 'fas fa-check-circle' : 'far fa-arrow-alt-circle-up' }}"></i>
                        <b>{{ $revision['name'] }} – {{ $stateOf($revision) }}</b>
                        <span>{{ $when($revision['approved_at'] ?? $revision['created_at']) }}</span>
                    </button>
                    <div class="dropdown">
                        <button type="button" class="m3da-dots" data-toggle="dropdown" aria-label="Tuỳ chọn của {{ $revision['name'] }}" @disabled(! $revision['viewable'])><i class="fas fa-ellipsis-h"></i></button>
                        <div class="dropdown-menu dropdown-menu-right">
                            <button type="button" class="dropdown-item" data-m3d-show {!! $target !!}>Xem bản này</button>
                            @if($revision['glb'] !== null)
                                <a class="dropdown-item" href="{{ route('video-projects.3d-model-glb', [$id, $revision['id']]) }}">Tải GLB</a>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <p class="m3da-note">Chưa có phiên bản nào.</p>
            @endforelse
        </section>

        <section class="m3da-card">
            <h2>Hành động</h2>
            @forelse($viewable as $revision)
                <div data-m3da-rev="{{ $revision['model_sha256'] }}" {{ $hiddenUnless($revision) }}>
                    @if($revision['approvable'])
                        <form class="vk-actions" method="POST" action="{{ route('video-projects.3d-model-approve', [$id, $revision['id']]) }}" data-ajax-form onsubmit="return vpLockForm(this)">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $revision['lock_version'] }}">
                            <button class="m3da-btn pri" data-busy="Đang duyệt…" data-m3d-approve="{{ $revision['model_sha256'] }}" @if($revision['blocked']) disabled title="Còn {{ count($revision['problems']) }} lỗi kiểm — xem bước 4" @endif><i class="fas fa-check"></i> Duyệt mô hình {{ $revision['name'] }}</button>
                        </form>
                    @else
                        <button type="button" class="m3da-btn pri" disabled title="{{ $revision['role'] === 'in_use' ? 'Bản này đang dùng' : 'Chỉ duyệt được bản mới nhất đang chờ duyệt' }}"><i class="fas fa-check"></i> {{ $revision['role'] === 'in_use' ? 'Đã duyệt '.$revision['name'] : 'Duyệt mô hình' }}</button>
                    @endif
                    @if($revision['glb'] !== null)
                        <a class="m3da-btn" href="{{ route('video-projects.3d-model-glb', [$id, $revision['id']]) }}"><i class="fas fa-download"></i> Tải mô hình (GLB)</a>
                    @elseif($revision['export'] !== null && ! $revision['export']['running'])
                        <form method="POST" action="{{ route('video-projects.3d-model-export', [$id, $revision['id']]) }}" data-ajax-form data-m3d-export-form="{{ $revision['id'] }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <button class="m3da-btn" data-busy="Đang khởi động…"><i class="fas fa-download"></i> Xuất mô hình (GLB)</button>
                        </form>
                    @else
                        <button type="button" class="m3da-btn" disabled><i class="fas fa-download"></i> {{ $revision['export'] === null ? 'Xuất mô hình (GLB)' : 'Đang xuất…' }}</button>
                    @endif
                </div>
            @empty
                <button type="button" class="m3da-btn pri" disabled><i class="fas fa-check"></i> Duyệt mô hình</button>
                <button type="button" class="m3da-btn" disabled><i class="fas fa-download"></i> Xuất mô hình (GLB)</button>
            @endforelse
            <button type="button" class="m3da-btn" disabled title="{{ $soon }}"><i class="fas fa-layer-group"></i> Đưa vào thư viện dự án</button>
        </section>
    </aside>
@endif
