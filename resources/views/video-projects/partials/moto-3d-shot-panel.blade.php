@php
    $m3d = $moto3dShot;
@endphp
@if(! $m3d['panel']['supported'])
    <div class="m3d-line warn">{{ $m3d['panel']['error'] }}</div>
@else
    @php
        $panel = $m3d['panel'];
        $exports = $m3d['exports'];
        $clip = $m3d['clip'];
        $sources = $panel['sources'];
        $shotCamera = (array) ($sources['shot']['camera'] ?? []);
        $move = $shotCamera['move'] ?? ($shotCamera['path'][0]['move'] ?? null);
        $camera = array_values(array_filter([
            is_string($move) ? 'chuyển động '.$move.(is_numeric($shotCamera['move_value'] ?? null) ? ' '.$shotCamera['move_value'].' '.($shotCamera['move_unit'] ?? '') : '') : null,
            is_string($shotCamera['scale'] ?? null) ? 'cỡ '.$shotCamera['scale'] : null,
            is_numeric($shotCamera['lens_mm'] ?? null) ? 'ống kính '.$shotCamera['lens_mm'].' mm' : null,
            is_numeric($shotCamera['distance_m'] ?? null) ? 'cách '.$shotCamera['distance_m'].' m' : null,
            is_numeric($shotCamera['height_m'] ?? null) ? 'cao '.$shotCamera['height_m'].' m' : null,
            is_numeric($shotCamera['azimuth_deg'] ?? null) ? 'phương vị '.$shotCamera['azimuth_deg'].'°' : null,
            is_numeric($shotCamera['elevation_deg'] ?? null) ? 'góc nâng '.$shotCamera['elevation_deg'].'°' : null,
            is_string($shotCamera['target'] ?? null) ? 'nhìn '.$shotCamera['target'].(is_string($shotCamera['target_part'] ?? null) ? ' '.$shotCamera['target_part'] : '') : null,
        ]));
        $inUse = $panel['in_use'];
        $latest = $panel['latest'];
        $label = \App\Services\Video\Video3DRenderService::LABEL;
        $proposal = $latest !== null && ($inUse === null || $latest['id'] !== $inUse['id']) ? $latest : null;
        $shown = array_values(array_filter([['role' => 'in_use', 'title' => 'Đang dùng', 'view' => $inUse], ['role' => 'proposed', 'title' => 'Bản mới nhất', 'view' => $proposal]], static fn (array $entry): bool => $entry['view'] !== null));
        $exportable = $inUse !== null && $inUse['status'] === 'approved' && ! $inUse['stale'];
        $statusNames = ['draft' => ['mute', 'Nháp'], 'running' => ['blue', 'Đang lập'], 'proposed' => ['amber', 'Đề xuất — chờ duyệt'], 'approved' => ['ok', 'Đã duyệt'], 'superseded' => ['mute', 'Đã thay'], 'failed' => ['dg', 'Lỗi'], 'stale' => ['amber', 'Cần cập nhật']];
        $exportNames = ['queued' => ['blue', 'Đang chờ'], 'running' => ['blue', 'Đang xuất'], 'succeeded' => ['ok', 'Đã xuất'], 'failed' => ['dg', 'Lỗi'], 'cancelled' => ['mute', 'Đã huỷ']];
        $issueName = ['conflict' => 'Mâu thuẫn', 'gap' => 'Thiếu dữ kiện'];
        $short = static fn (?string $value, int $length = 12): string => $value === null || $value === '' ? '—' : substr((string) preg_replace('/^sha256:/', '', $value), 0, $length);
        $size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : number_format($bytes / 1024, 0).' KB';
        $seekText = static fn (?array $seek): string => match ($seek['status'] ?? null) {
            'passed' => 'Kiểm tua: đạt — '.(int) ($seek['reverse'] ?? 0).' khung tua ngược và '.(int) ($seek['shuffled'] ?? 0).' khung tua xáo trộn trùng khớp lượt xuất tuần tự ('.(($seek['scope'] ?? '') === 'all_frames' ? 'mọi khung' : 'khung chính và mẫu rải đều').').',
            'failed' => 'Kiểm tua: thất bại — '.($seek['message'] ?? 'khung tua lại khác lượt xuất tuần tự').'.',
            default => 'Kiểm tua: chưa kiểm ở lượt này.',
        };
        $at = static fn (?string $time): string => $time === null || $time === '' ? '—' : \Illuminate\Support\Carbon::parse($time)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $json = static fn (mixed $value): string => is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tag = static fn (array $view): string => '<span class="va-tag '.e($statusNames[$view['status']][0] ?? 'mute').'">'.e($statusNames[$view['status']][1] ?? $view['status']).'</span>'
            .($view['stale'] && $view['status'] !== 'stale' ? ' <span class="va-tag amber">Cần cập nhật</span>' : '')
            .(($view['method'] ?? null) === 'code' ? ' <span class="va-tag blue">Lập bằng code</span>' : '')
            .(($view['layout_only'] ?? false) ? ' <span class="va-tag amber" data-m3d-layout-only>Chỉ camera và bố cục — chưa diễn: '.e(implode(', ', (array) $view['unperformed'])).'</span>' : '')
            .((array) ($view['content'] ?? []) !== [] ? ' <span class="va-tag dg" data-m3d-content>'.e(\App\Video\Moto3D\Moto3DRenderPolicy::CONTENT_LABEL).'</span>' : '');
        $layoutOnly = static fn (?array $reference): ?string => ($reference['kind'] ?? null) === 'layout_only' ? 'Chỉ camera và bố cục — chưa diễn: '.implode(', ', (array) ($reference['unperformed'] ?? [])) : null;
        $fileUrl = static fn (string $render): string => route('video-projects.3d-shot-file', [$id, $shotId, $render]);
        $finished = array_column(array_filter($exports, static fn (array $export): bool => $export['status'] === 'succeeded' && $export['artifact'] !== null), null, 'render_id');
        $usable = static fn (array $export): bool => $export['status'] === 'succeeded' && $exportable && ($export['plan']['id'] ?? null) === $inUse['id'] && ($export['plan']['sha256'] ?? null) === $inUse['plan_sha256'];
        $chosen = $clip !== null && $clip['motion'] === 'ai_video' && $clip['mode'] === 'video_3d' ? $clip['chosen'] : null;
        $open = array_values(array_filter($exports, static fn (array $export): bool => in_array($export['status'], ['queued', 'running'], true)));
        $ended = array_values(array_filter($exports, static fn (array $export): bool => ! in_array($export['status'], ['queued', 'running'], true)));
        $featured = collect($finished)->first($usable) ?? collect($finished)->first();
        $others = array_values(array_filter($ended, static fn (array $export): bool => $featured === null || $export['render_id'] !== $featured['render_id']));
        $roles = ['in_use' => 'Đang dùng', 'proposed' => 'Bản mới nhất'];
        $reviewRole = $proposal !== null ? 'proposed' : ($inUse !== null ? 'in_use' : null);
        $review = $proposal ?? $inUse;
        $currentRole = $inUse !== null ? 'in_use' : ($latest !== null ? 'proposed' : null);
        $current = $inUse ?? $latest;
        $currentPlan = (array) ($current['plan'] ?? []);
        $currentOutput = (array) ($currentPlan['output'] ?? []);
        $filmFps = is_int($sources['shot']['timeline']['fps'] ?? null) ? $sources['shot']['timeline']['fps'] : null;
        $cameraSegments = static fn (array $plan): int => is_array($plan['camera']['plan'] ?? null) ? count((array) ($plan['camera']['plan']['segments'] ?? [])) : count((array) ($plan['camera']['functions'] ?? []));
        $steps = array_values(array_filter((array) ($current['execution']['bindings'] ?? []), 'is_array'));
        $said = static fn (array $binding): ?string => collect((array) ($binding['evidence'] ?? []))->first(static fn (mixed $row): bool => is_array($row) && ($row['source'] ?? null) === 'shot' && is_string($row['value'] ?? null))['value'] ?? null;
        $preview = static fn (array $view, string $role, string $title): string => '<button type="button" class="vp-btn sm pri" data-m3d-show data-m3d-mode="shot" data-m3d-role="'.e($role).'" data-m3d-key="'.e($view['plan_sha256']).'" data-m3d-label="'.e($shotId.' · '.$title.' · bản '.$view['revision']).'" data-m3d-url="'.e(route('video-projects.3d-shot-data', [$id, $shotId, $view['id']])).'">▶ Xem trước 3D</button>';
        $choosable = static fn (array $export): bool => $clip !== null && $usable($export) && $chosen !== $export['render_id'];
    @endphp

    <div hidden data-mref-featured
         data-src="{{ $featured === null ? '' : $fileUrl($featured['render_id']) }}"
         data-caption="{{ $featured === null ? '' : 'lượt '.substr($featured['render_id'], 0, 8).' · kế hoạch bản '.($featured['plan']['revision'] ?? '—').' · '.$featured['artifact']['width'].'×'.$featured['artifact']['height'].' · '.$featured['artifact']['fps'].' fps · '.$featured['artifact']['duration_ms'].' ms · '.$size((int) $featured['artifact']['bytes']).($usable($featured) ? '' : ' · không phải bản xuất của kế hoạch đang dùng') }}"
         data-empty="{{ $exportable ? 'Kế hoạch đã duyệt — chưa có '.$label.'. Bấm “Xuất video tham chiếu”.' : 'Chưa có '.$label.' — duyệt kế hoạch 3D ở tab Duyệt rồi xuất.' }}"
         data-warnings="{{ $review === null ? 0 : count($review['warnings']) }}"
         data-mark="{{ implode('|', [$inUse['id'] ?? '', ($inUse['stale'] ?? false) ? 1 : 0, $latest['id'] ?? '', $latest['status'] ?? '', ($latest['stale'] ?? false) ? 1 : 0, $exports[0]['render_id'] ?? '', $exports[0]['status'] ?? '', $chosen ?? '']) }}"></div>

    <section class="mref-pane" data-m3d-tab="video">
        @if($current !== null)
            <button type="button" hidden data-mref-main data-m3d-show data-m3d-mode="shot" data-m3d-role="{{ $currentRole }}" data-m3d-key="{{ $current['plan_sha256'] }}" data-m3d-label="{{ $shotId }} · {{ $roles[$currentRole] }} · bản {{ $current['revision'] }}" data-m3d-url="{{ route('video-projects.3d-shot-data', [$id, $shotId, $current['id']]) }}"></button>
        @endif
        <div class="mref-video-grid">
            <div class="mref-setup">
                <div class="va-lbl">Thiết lập 3D</div>
                <dl class="mref-facts">
                    <dt>Mô hình</dt>
                    <dd>{{ $panel['model'] === null ? '—' : substr((string) $panel['model']['id'], 0, 8).' · bản '.($panel['model']['revision'] ?? '—') }}</dd>
                    <dt>Kế hoạch</dt>
                    <dd>@if($current !== null)bản {{ $current['revision'] }} {!! $tag($current) !!}@else chưa có @endif</dd>
                    <dt>Camera</dt>
                    <dd>
                        @if($camera !== [])
                            {{ implode(' · ', $camera) }}
                        @else
                            —
                        @endif
                        <div class="m3d-line dim">{{ $cameraSegments($currentPlan) }} đoạn camera trong kế hoạch{{ isset($currentPlan['camera']['start']['focal_mm']) ? ' · ống kính '.$currentPlan['camera']['start']['focal_mm'].' mm' : '' }}</div>
                    </dd>
                    <dt>Đầu ra</dt>
                    <dd>{{ $currentOutput['duration_ms'] ?? '—' }} ms · {{ $currentOutput['fps'] ?? $filmFps ?? '—' }} fps · {{ $currentOutput['width'] ?? '—' }}×{{ $currentOutput['height'] ?? '—' }}</dd>
                </dl>
                @if(is_string($sources['shot']['purpose'] ?? null))
                    <div class="va-lbl">Ghi chú kế hoạch</div>
                    <div class="mref-notes">{{ $sources['shot']['purpose'] }}</div>
                @endif
                <div class="va-lbl">Các bước chuyển động ({{ count($steps) }})</div>
                @if($steps === [])
                    <div class="m3d-line dim">Chưa có kế hoạch thực thi.</div>
                @else
                    <ol class="mref-steps">
                        @foreach($steps as $binding)
                            <li>
                                <b>{{ $binding['binding_id'] ?? '—' }}</b> <span class="m3d-line dim">{{ $binding['start_ms'] ?? '—' }}–{{ $binding['end_ms'] ?? '—' }} ms · {{ $binding['behavior_id'] ?? '—' }}</span>
                                @if($said($binding) !== null)
                                    <div class="mref-said">{{ $said($binding) }}</div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>

            <div class="mref-actions">
                <div class="va-lbl">Hành động</div>
                @if($exportable)
                    <form method="POST" action="{{ route('video-projects.3d-shot-export', [$id, $shotId, $inUse['id']]) }}" onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <button class="vp-btn {{ $featured !== null && $usable($featured) ? '' : 'pri ' }}mref-wide" data-busy="Đang khởi động…">{{ $featured !== null && $usable($featured) ? 'Xuất theo bộ dựng hiện tại' : 'Xuất video tham chiếu' }}</button>
                    </form>
                    @if($featured !== null && $usable($featured))
                        <div class="m3d-line dim" data-m3d-export-same>Kế hoạch này đã có video. Cùng kế hoạch, mô hình và tài nguyên 3D thì bộ dựng cho đúng video đó: bấm sẽ dùng lại video này, chỉ xuất lượt mới khi tài nguyên hoặc bộ dựng 3D đã đổi. Muốn chuyển động khác thì lập và duyệt kế hoạch mới.</div>
                    @endif
                    <div class="m3d-line dim">{{ $label }} {{ $currentOutput['width'] ?? '—' }}×{{ $currentOutput['height'] ?? '—' }}, {{ $currentOutput['fps'] ?? $filmFps ?? '—' }} fps, H.264, không tiếng — dựng trên máy này, không tính tiền, không gọi AI; chạy nền, đóng trang vẫn chạy tiếp.</div>
                @else
                    <div class="m3d-line dim">Xuất video sau khi kế hoạch 3D được duyệt (tab Duyệt).</div>
                @endif
                @foreach($open as $export)
                    <div class="m3d-export" data-m3d-progress data-url="{{ route('video-projects.3d-shot-progress', [$id, $shotId, $export['render_id']]) }}">
                        <div class="m3d-line"><b>{{ $label }}</b> <span class="va-tag {{ $exportNames[$export['status']][0] }}">{{ $exportNames[$export['status']][1] }}</span>@if($layoutOnly($export['reference'] ?? null) !== null) <span class="va-tag amber">{{ $layoutOnly($export['reference']) }}</span>@endif lượt {{ substr($export['render_id'], 0, 8) }} · kế hoạch bản {{ $export['plan']['revision'] ?? '—' }} · mô hình bản {{ $export['model']['revision'] ?? '—' }} · bắt đầu {{ $at($export['created_at']) }}</div>
                        <div class="m3d-bar"><i data-m3d-bar style="width:{{ (int) $export['percent'] }}%"></i></div>
                        <div class="m3d-line" data-m3d-progress-text>{{ $export['message'] }} · khung {{ $export['frame'] }}/{{ $export['frames'] }} · {{ (int) $export['percent'] }}%</div>
                        <form method="POST" action="{{ route('video-projects.3d-shot-cancel', [$id, $shotId, $export['render_id']]) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <button class="vp-btn sm dg" data-busy="Đang huỷ…">Huỷ lượt xuất</button>
                        </form>
                    </div>
                @endforeach
                @if($featured !== null)
                    <a class="vp-btn mref-wide" href="{{ $fileUrl($featured['render_id']) }}?download=1">⬇ Tải về</a>
                    @if($choosable($featured))
                        @include('video-projects.partials.moto-3d-choose', ['export' => $featured, 'lacking' => $layoutOnly($featured['reference'] ?? null)])
                    @endif
                @endif

                <div class="va-lbl">Video nguồn cho clip AI</div>
                @if($clip === null)
                    <div class="m3d-line warn">Chưa đọc được thiết lập clip của shot: {{ $m3d['clip_problem'] ?? '—' }}</div>
                @elseif($chosen !== null)
                    <div class="mref-chosen">
                        <span class="va-tag blue">Đang là đầu vào của clip AI</span>
                        <div class="m3d-line">lượt {{ substr($chosen, 0, 8) }}@if(isset($finished[$chosen])) · kế hoạch bản {{ $finished[$chosen]['plan']['revision'] ?? '—' }} · {{ $finished[$chosen]['artifact']['duration_ms'] }} ms · {{ $size((int) $finished[$chosen]['artifact']['bytes']) }}@endif</div>
                    </div>
                @elseif($clip['mode'] === 'video_3d')
                    <div class="m3d-line" style="color:var(--vp-amber-fg)">Shot đang ở chế độ video_3d nhưng chưa chọn {{ $label }} nào.</div>
                @else
                    <div class="m3d-line dim">Shot chưa dùng {{ $label }} — clip AI đang làm từ {{ $clip['mode'] === 'references' ? 'ảnh tham chiếu' : ($clip['motion'] === 'dynamic_crop' ? 'Dynamic Crop' : 'bộ keyframe') }}.</div>
                @endif
                @if($clip !== null && $clip['blocked'] !== null)
                    <div class="m3d-line" style="color:var(--vp-amber-fg)">{{ $clip['blocked'] }}</div>
                @endif
            </div>
        </div>

        @if($others !== [])
            <details class="vk-edit" data-m3d-open="exports-{{ $shotId }}">
                <summary class="vp-btn sm">{{ $featured === null ? 'Các lượt xuất' : 'Các lượt xuất khác' }} ({{ count($others) }})</summary>
                @foreach($others as $export)
                    @php
                        $file = $export['artifact'];
                    @endphp
                    <div class="m3d-export">
                        <div class="m3d-line">
                            <b>{{ $label }}</b> <span class="va-tag {{ $exportNames[$export['status']][0] ?? 'mute' }}">{{ $exportNames[$export['status']][1] ?? $export['status'] }}</span>
                            lượt {{ substr($export['render_id'], 0, 8) }} · {{ $at($export['created_at']) }} · kế hoạch bản {{ $export['plan']['revision'] ?? '—' }} ({{ $short($export['plan']['sha256'] ?? null) }}) · mô hình bản {{ $export['model']['revision'] ?? '—' }} ({{ $short($export['model']['sha256'] ?? null) }})
                            @if($chosen !== null && $chosen === $export['render_id'])
                                <span class="va-tag blue">Đang là đầu vào của clip AI</span>
                            @endif
                            @if($layoutOnly($export['reference'] ?? null) !== null)
                                <span class="va-tag amber" data-m3d-layout-only>{{ $layoutOnly($export['reference']) }}</span>
                            @endif
                        </div>
                        @if($export['status'] === 'succeeded' && $file !== null)
                            <div class="m3d-line dim">{{ $file['width'] }}×{{ $file['height'] }} · {{ $file['fps'] }} fps · {{ $file['frames'] }} khung · {{ $file['duration_ms'] }} ms · {{ $size((int) $file['bytes']) }} · sha256 {{ $short($file['sha256']) }}</div>
                            <div class="m3d-line {{ ($export['seek_check']['status'] ?? null) === 'passed' ? 'dim' : 'warn' }}" data-m3d-seek-check>{{ $seekText($export['seek_check'] ?? null) }}</div>
                            <video class="m3d-video" controls playsinline preload="none" src="{{ $fileUrl($export['render_id']) }}"></video>
                            <div class="vk-actions">
                                <a class="vp-btn sm" href="{{ $fileUrl($export['render_id']) }}?download=1">⬇ Tải về</a>
                                @if($choosable($export))
                                    @include('video-projects.partials.moto-3d-choose', ['export' => $export, 'lacking' => $layoutOnly($export['reference'] ?? null)])
                                @endif
                            </div>
                            @if(! $usable($export))
                                <div class="m3d-line dim">Lượt này xuất từ một kế hoạch 3D không còn là bản đã duyệt đang dùng của shot — chỉ xem và tải về, không gửi cho AI.</div>
                            @endif
                        @elseif($export['status'] === 'failed')
                            <div class="m3d-line bad">{{ $export['error']['message'] ?? $export['message'] }}{{ ($export['error']['code'] ?? '') !== '' ? ' ('.$export['error']['code'].')' : '' }}</div>
                            @if(($export['seek_check']['status'] ?? null) === 'failed')
                                <div class="m3d-line bad" data-m3d-seek-check>{{ $seekText($export['seek_check']) }}</div>
                            @endif
                        @else
                            <div class="m3d-line dim">{{ $export['message'] }}</div>
                        @endif
                    </div>
                @endforeach
            </details>
        @endif
        @if($featured !== null)
            <div class="m3d-line dim"><b>{{ $label }}</b> {{ $featured['artifact']['width'] }}×{{ $featured['artifact']['height'] }} · {{ $featured['artifact']['fps'] }} fps · {{ $featured['artifact']['frames'] }} khung · {{ $featured['artifact']['duration_ms'] }} ms · {{ $size((int) $featured['artifact']['bytes']) }} · sha256 {{ $short($featured['artifact']['sha256']) }} — chỉ là tham chiếu chuyển động cho AI, không duyệt làm clip phim. Chọn làm đầu vào chỉ lưu thiết lập của shot (AI Video, đầu vào video_3d): không render, không gọi AI, không đổi clip đang dùng.</div>
        @endif

        @if($clip !== null && $clip['pairs'] !== [])
            <details class="vk-edit" data-m3d-open="pairs-{{ $shotId }}">
                <summary class="vp-btn sm">So sánh {{ $label }} ↔ clip AI ({{ count($clip['pairs']) }})</summary>
                @foreach($clip['pairs'] as $pair)
                    <div class="m3d-pair" data-m3d-pair>
                        <figure>
                            <figcaption><b>{{ $label }}</b> · lượt {{ substr($pair['reference_id'], 0, 8) }}</figcaption>
                            @if(isset($finished[$pair['reference_id']]))
                                <video class="m3d-video" controls muted playsinline preload="none" src="{{ $fileUrl($pair['reference_id']) }}"></video>
                            @else
                                <div class="m3d-line dim">File tham chiếu của lượt này không còn trong lịch sử xuất.</div>
                            @endif
                        </figure>
                        <figure>
                            <figcaption><b>Clip AI</b> · lượt {{ $pair['attempt_no'] }} · {{ $pair['model_label'] }} · {{ $pair['at'] }} <span class="va-tag {{ $pair['technical']['tone'] ?? 'mute' }}">{{ $pair['technical']['label'] ?? '' }}</span>@if(($pair['content']['state'] ?? 'none') !== 'none') <span class="va-tag {{ $pair['content']['tone'] ?? 'mute' }}">{{ $pair['content']['label'] ?? '' }}</span>@endif</figcaption>
                            @if($pair['file_url'] !== null)
                                <video class="m3d-video" controls playsinline preload="none" src="{{ $pair['file_url'] }}"></video>
                            @else
                                <div class="m3d-line dim">Clip AI của lượt này chưa có file.</div>
                            @endif
                        </figure>
                        <button type="button" class="vp-btn sm" data-m3d-pair-play>▶ Phát cùng lúc</button>
                    </div>
                @endforeach
            </details>
        @endif
    </section>

    <section class="mref-pane" data-m3d-tab="plan">
        <div class="va-brief">
            @if($sources['ready'])
                <div class="line">
                    <span class="k">Nguồn đã duyệt</span>
                    <span class="v">
                        kế hoạch shot {{ substr((string) ($sources['shot_token']['stage_id'] ?? ''), 0, 8) }} ({{ $short($sources['shot_token']['content_hash'] ?? null) }})
                        · scene {{ substr((string) ($sources['scene_token']['stage_id'] ?? ''), 0, 8) }}
                        · bối cảnh {{ $sources['location_id'] ?? '—' }} ({{ $short($sources['environment_fingerprint'] ?? null) }})
                        · ảnh nền {{ $sources['plate']['background'] ?? '—' }}
                        · nhân vật {{ $sources['characters'] === [] ? '—' : implode(', ', array_column($sources['characters'], 'id')) }}
                        · Mô hình Moto 3D {{ substr((string) ($panel['model']['id'] ?? ''), 0, 8) }} ({{ $short($panel['model']['sha256'] ?? null) }})
                    </span>
                </div>
            @else
                @foreach($sources['missing'] as $missing)
                    <div class="line"><span class="k">Thiếu nguồn</span><span class="v" style="color:var(--vp-red)">{{ $missing }}</span></div>
                @endforeach
            @endif
            @foreach($sources['gaps'] as $gap)
                <div class="line"><span class="k">Thiếu dữ kiện</span><span class="v" style="color:var(--vp-amber-fg)">{{ $json($gap) }}</span></div>
            @endforeach
            <div class="line">
                <span class="k">Kế hoạch đang dùng</span>
                <span class="v">
                    @if($inUse !== null)
                        bản {{ $inUse['revision'] }} {!! $tag($inUse) !!} · {{ $short($inUse['plan_sha256']) }}{{ $inUse['approved_at'] ? ' · duyệt lúc '.$inUse['approved_at'] : '' }}
                        @if($inUse['stale'])
                            <span style="color:var(--vp-amber-fg)"> · nguồn hoặc mô hình 3D đã đổi sau khi lập — lập lại và duyệt bản mới; bản này và lịch sử vẫn giữ</span>
                        @endif
                    @else
                        chưa có kế hoạch chuyển động 3D nào được duyệt cho {{ $shotId }}
                    @endif
                </span>
            </div>
        </div>

        <div class="vk-actions">
            <span class="m3d-line dim">{{ $latest === null ? 'Lập kế hoạch chuyển động 3D từ ShotSpec' : 'Lập lại kế hoạch chuyển động 3D từ ShotSpec' }}:</span>
            <form method="POST" action="{{ route('video-projects.3d-shot-build', [$id, $shotId]) }}" onsubmit="return vpLockForm(this)">
                @csrf
                <input type="hidden" name="operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                <button class="vp-btn pri" data-busy="Đang lập bằng code…" data-m3d-build="{{ $shotId }}"
                        @if(! $sources['ready']) disabled title="{{ implode(' ', $sources['missing']) }}" @endif>Lập bằng code</button>
            </form>
        </div>
        <div class="m3d-line dim">Hành động, mốc ms và kích thước bối cảnh lấy từ nguồn đã duyệt. Lập bằng code không gọi AI, không tính tiền. Chế độ tham chiếu ưu tiên thấy thao tác: nếu góc pan gốc che phần việc tiếp theo, code có thể chọn góc mở đầu khác và ghi cảnh báo; ShotSpec đã duyệt không đổi. Không cần nhập toạ độ.</div>

        @foreach($shown as $entry)
            @php
                $view = $entry['view'];
                $plan = (array) ($view['plan'] ?? []);
                $output = (array) ($plan['output'] ?? []);
                $frames = isset($output['duration_ms'], $output['fps']) ? intdiv((int) $output['duration_ms'] * (int) $output['fps'], 1000) : null;
            @endphp
            <div class="m3d-rev">
                <div class="m3d-rev-head">
                    <b>{{ $entry['title'] }} — bản {{ $view['revision'] }}</b> {!! $tag($view) !!}
                    <span class="m3d-line dim">
                        {{ $short($view['plan_sha256']) }} · tạo lúc {{ $view['created_at'] ?? '—' }} · {{ $output['duration_ms'] ?? '—' }} ms · {{ $output['fps'] ?? '—' }} fps · {{ $frames ?? '—' }} khung · {{ $output['width'] ?? '—' }}×{{ $output['height'] ?? '—' }}
                        · xe: {{ $plan['vehicle']['presentation'] ?? '—' }} · {{ count((array) ($plan['initial_state']['characters'] ?? [])) }} nhân vật · {{ count((array) ($plan['actions'] ?? [])) }} hành động · {{ $cameraSegments($plan) }} đoạn camera
                    </span>
                </div>
                @if($view['feedback'])
                    <div class="m3d-line">Sửa từ bản trước theo góp ý: “{{ $view['feedback'] }}”</div>
                @endif
                <details class="vk-edit" data-m3d-open="plan-{{ $view['id'] }}">
                    <summary class="vp-btn sm">Nội dung kế hoạch</summary>
                    @if(is_array($plan['camera']['plan'] ?? null))
                        @foreach((array) ($plan['camera']['plan']['segments'] ?? []) as $segment)
                            <div class="m3d-line"><b>Camera {{ $segment['id'] ?? '—' }} [khung {{ $segment['start_frame'] ?? '—' }}–{{ $segment['end_frame'] ?? '—' }}]</b> {{ $segment['technique'] ?? '—' }}{{ is_string($segment['direction'] ?? null) ? ' '.$segment['direction'] : '' }} · nhìn {{ $segment['framing_ref'] ?? '—' }}</div>
                        @endforeach
                    @else
                        @foreach((array) ($plan['camera']['functions'] ?? []) as $function)
                            <div class="m3d-line"><b>Camera {{ $function['segment_id'] ?? '—' }} [{{ $function['start_ms'] ?? '—' }}–{{ $function['end_ms'] ?? '—' }} ms]</b> {{ $function['kind'] ?? '—' }} {{ $json($function['params'] ?? []) }}</div>
                        @endforeach
                    @endif
                    @if(is_array($plan['camera']['start'] ?? null))
                        <div class="m3d-line"><b>Camera mở đầu</b> {{ $json($plan['camera']['start']) }} · film gauge {{ $plan['camera']['film_gauge_mm'] ?? '—' }} mm</div>
                    @endif
                    @foreach((array) ($plan['actions'] ?? []) as $action)
                        <div class="m3d-line"><b>{{ $action['id'] ?? '—' }} [{{ $action['start_ms'] ?? '—' }}–{{ $action['end_ms'] ?? '—' }} ms]</b> {{ $action['actor'] ?? '—' }} · {{ $action['kind'] ?? '—' }}{{ ($action['object'] ?? null) !== null ? ' · '.$action['object'] : '' }} · {{ count((array) ($action['contacts'] ?? [])) }} điểm chạm</div>
                    @endforeach
                    @foreach((array) ($plan['composition']['required'] ?? []) as $required)
                        <div class="m3d-line"><b>Phải thấy</b> {{ $required['target'] ?? '—' }} [{{ $required['from_ms'] ?? '—' }}–{{ $required['to_ms'] ?? '—' }} ms] tối thiểu {{ $required['min_visible'] ?? '—' }}</div>
                    @endforeach
                    @foreach((array) ($plan['assumptions'] ?? []) as $assumption)
                        <div class="m3d-line"><b>AI đề xuất</b> {{ $assumption['path'] ?? '—' }} = {{ $json($assumption['value'] ?? null) }} — {{ $assumption['basis'] ?? '' }}</div>
                    @endforeach
                    @if(is_array($view['execution'] ?? null))
                        <div class="m3d-line" data-m3d-execution="{{ $view['execution_sha256'] ?? '' }}"><b>Kế hoạch thực thi</b> {{ $short($view['execution_sha256'] ?? null) }} · {{ count((array) ($view['execution']['bindings'] ?? [])) }} binding · {{ count((array) ($view['execution']['resources'] ?? [])) }} đạo cụ · {{ count((array) ($view['execution']['expected_results'] ?? [])) }} kết quả cần thấy</div>
                        @foreach((array) ($view['execution']['bindings'] ?? []) as $binding)
                            <div class="m3d-line"><b>{{ $binding['binding_id'] ?? '—' }} [{{ $binding['start_ms'] ?? '—' }}–{{ $binding['end_ms'] ?? '—' }} ms]</b> {{ implode(', ', (array) ($binding['event_ids'] ?? [])) ?: '—' }} · {{ $binding['behavior_id'] ?? '—' }} v{{ $binding['behavior_version'] ?? '—' }} · {{ $binding['phase'] ?? '—' }}</div>
                        @endforeach
                        @foreach((array) ($view['execution']['assumptions'] ?? []) as $assumption)
                            <div class="m3d-line"><b>AI đề xuất</b> {{ $assumption['path'] ?? '—' }} — {{ $assumption['basis'] ?? '' }}</div>
                        @endforeach
                        <div class="va-brief"><pre class="raw">{{ json_encode($view['execution'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) }}</pre></div>
                    @endif
                </details>
                <div class="vk-actions">{!! $preview($view, $entry['role'], $entry['title']) !!}</div>
            </div>
        @endforeach

        @if($panel['revisions'] !== [])
            <details class="vk-edit" data-m3d-open="plan-history-{{ $shotId }}">
                <summary class="vp-btn sm">Lịch sử {{ count($panel['revisions']) }} bản kế hoạch</summary>
                @foreach($panel['revisions'] as $view)
                    <div class="m3d-history">
                        <b>bản {{ $view['revision'] }}</b> {!! $tag($view) !!}
                        <span class="m3d-line dim">
                            {{ $short($view['plan_sha256']) }} · mô hình {{ substr((string) $view['model_id'], 0, 8) }} · tạo lúc {{ $view['created_at'] ?? '—' }}{{ $view['approved_at'] ? ' · duyệt lúc '.$view['approved_at'] : '' }}{{ $view['selected'] ? ' · đang dùng' : '' }}
                            · dấu nguồn {{ $short($view['source_fingerprint']) }}{{ $view['feedback'] ? ' · góp ý: “'.$view['feedback'].'”' : '' }}
                        </span>
                    </div>
                @endforeach
            </details>
        @endif
    </section>

    <section class="mref-pane" data-m3d-tab="review">
        @if($review === null)
            <div class="mref-empty">Chưa có kế hoạch 3D để duyệt — lập ở tab Kế hoạch.</div>
        @else
            @php
                $approvable = $reviewRole === 'proposed' && $review['status'] === 'proposed' && ! $review['stale'] && (($review['validation']['check']['ok'] ?? false) === true);
                $gate = array_values(array_filter((array) ($review['problems'] ?? []), 'is_array'));
                $blocked = $approvable && $gate !== [];
            @endphp
            <div class="m3d-rev">
                <div class="m3d-rev-head">
                    <b>{{ $roles[$reviewRole] }} — bản {{ $review['revision'] }}</b> {!! $tag($review) !!}
                    @if($reviewRole === 'in_use' && $review['approved_at'])
                        <span class="m3d-line dim">duyệt lúc {{ $review['approved_at'] }}</span>
                    @endif
                </div>
                @foreach((array) ($review['plan']['issues'] ?? []) as $issue)
                    <div class="m3d-line warn">{{ $issueName[$issue['kind'] ?? ''] ?? 'Ghi nhận' }}: {{ implode(', ', (array) ($issue['paths'] ?? [])) }} — {{ $issue['basis'] ?? '' }}</div>
                @endforeach
                @if($gate !== [])
                    <div class="m3d-line warn" data-m3d-problems>
                        Bản này chưa qua kiểm hợp đồng dữ liệu — chưa xem trước hay xuất video được.
                        <details open><summary>{{ count($gate) }} lỗi kiểm</summary>@foreach($gate as $problem)<div>[{{ $problem['code'] ?? '—' }}] {{ ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ' }}{{ $problem['message'] ?? '' }}</div>@endforeach</details>
                    </div>
                @endif
                @if($review['layout_only'] ?? false)
                    <div class="m3d-line warn" data-m3d-not-performed>
                        Chỉ camera và bố cục — chưa diễn: {{ implode(', ', (array) $review['unperformed']) }}. Bản này là tham chiếu phụ: bối cảnh, xe và người ở vị trí đầu/cuối của nguồn với toàn bộ đường camera của nguồn; các hành động trên không được diễn vì nguồn đã duyệt mâu thuẫn ở đó, nên shot không tính là đã diễn xong.
                        @if(($review['not_performed'] ?? []) !== [])
                            <details><summary>{{ count($review['not_performed']) }} kiểm chưa thực hiện</summary>@foreach($review['not_performed'] as $problem)<div>[{{ $problem['code'] ?? '—' }}] {{ $problem['binding_id'] ?? '' }} — chưa thực hiện: {{ $problem['message'] ?? '' }}</div>@endforeach</details>
                        @endif
                    </div>
                @endif
                @if((array) ($review['content'] ?? []) !== [])
                    <div class="m3d-line warn" data-m3d-content>
                        {{ \App\Video\Moto3D\Moto3DRenderPolicy::CONTENT_LABEL }}: {{ count($review['content']) }} yêu cầu bắt buộc của nguồn chưa đạt. Xuất được file chẩn đoán kèm báo cáo; bản này không tính là bản đạt và không được dùng lại cho phim.
                        <details open><summary>{{ count($review['content']) }} yêu cầu chưa đạt</summary>@foreach($review['content'] as $problem)<div>[{{ $problem['code'] ?? '—' }}] {{ $problem['requirement_id'] ?? '' }} — {{ $problem['message'] ?? '' }}</div>@endforeach</details>
                    </div>
                @endif
                @if($review['warnings'] !== [])
                    <div class="m3d-line warn" data-m3d-reference-policy>Chế độ video tham chiếu: cho xuất cùng {{ count($review['warnings']) }} cảnh báo dưới đây về tốc độ, tiếp xúc và khung hình; giữ nguyên các bước và thời gian của shot. Xem trước 3D rồi mới duyệt.</div>
                    <ul class="mref-warnings">
                        @foreach($review['warnings'] as $warning)
                            <li><code>{{ $warning['code'] ?? '' }}</code> {{ $warning['binding_id'] ?? '' }} — {{ $warning['message'] ?? '' }}</li>
                        @endforeach
                    </ul>
                @else
                    <div class="m3d-line dim">Không có cảnh báo nào.</div>
                @endif
                <div class="vk-actions">
                    {!! $preview($review, $reviewRole, $roles[$reviewRole]) !!}
                    @if($approvable)
                        <form method="POST" action="{{ route('video-projects.3d-shot-approve', [$id, $shotId, $review['id']]) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $review['lock_version'] }}">
                            <button class="vp-btn sm ok" data-busy="Đang duyệt…" data-m3d-approve="{{ $review['plan_sha256'] }}"
                                    @if($blocked) disabled title="Kiểm hợp đồng dữ liệu hiện hành còn {{ count($gate) }} lỗi — chưa duyệt được" @endif>✓ Duyệt kế hoạch này</button>
                        </form>
                    @endif
                </div>
                @if($blocked)
                    <div class="m3d-line warn" data-m3d-approve-blocked>Chưa duyệt được bản này: kiểm hợp đồng dữ liệu chạy lại lúc này còn {{ count($gate) }} lỗi — {{ implode(' | ', array_map(static fn (array $problem): string => ($problem['code'] ?? '—').(($problem['path'] ?? '') === '' ? '' : ' ở '.$problem['path']).': '.($problem['message'] ?? ''), array_slice($gate, 0, 3))) }}{{ count($gate) > 3 ? ' | …' : '' }} Lập lại kế hoạch 3D từ nguồn hiện hành rồi duyệt bản mới.</div>
                @elseif($approvable)
                    <div class="m3d-line dim" data-m3d-approve-note>Duyệt đưa bản này vào dùng cho {{ $shotId }}: không xuất video, không gọi AI. Video tham chiếu chỉ xuất từ kế hoạch đã duyệt.</div>
                @elseif($reviewRole === 'proposed' && $review['status'] === 'proposed' && $review['stale'])
                    <div class="m3d-line warn">Nguồn đã đổi sau khi lập bản này — không duyệt được; lập lại kế hoạch từ nguồn hiện hành.</div>
                @elseif($reviewRole === 'in_use')
                    <div class="m3d-line dim">Bản này đang dùng — xuất video ở tab Video.</div>
                @endif
            </div>
        @endif
    </section>
@endif
