@php
    $m3d = $moto3dTimeline ?? null;
@endphp
@if($m3d === null)
<details class="vk-edit m3d-block m3d-shot m3d-timeline" id="m3d-timeline" data-keep-open="m3d-timeline" data-m3d-block="timeline"
         @if(($moto3dOffline ?? null) === null) data-m3d-url="{{ route('video-projects.3d-timeline', $id) }}" @endif
         @if(($moto3dOffline ?? null) === null && ($moto3dTimelineInitial ?? null) !== null) data-m3d-loaded @endif>
    <summary class="vp-btn sm">Xem trước toàn timeline 3D</summary>
    <div class="m3d-body">
        @if(($moto3dOffline ?? null) !== null)
            <div class="m3d-line warn">{{ $moto3dOffline }}</div>
        @else
            <div class="m3d-tools">
                <span class="m3d-line dim">Mọi shot của kế hoạch shot đã duyệt theo đúng thứ tự và thời lượng của nó — để kiểm continuity và chuyển cảnh; chỉ xem được khi mọi shot đã có kế hoạch 3D được duyệt</span>
                <button type="button" class="vp-btn sm" data-m3d-reload>↻ Tải lại</button>
            </div>
            <div class="m3d-state" data-m3d-state>
                @if(($moto3dTimelineInitial ?? null) !== null)
                    @include('video-projects.partials.moto-3d-timeline-panel', ['moto3dTimeline' => $moto3dTimelineInitial['timeline'], 'moto3dBatch' => $moto3dTimelineInitial['batch'], 'moto3dTimelineInitial' => null])
                @else
                    <div class="m3d-line dim">Mở khối để tải trạng thái…</div>
                @endif
            </div>
            <div class="m3d-stage" data-m3d-stage hidden></div>
        @endif
    </div>
</details>
@elseif(! $m3d['supported'])
    <div class="m3d-line warn">{{ $m3d['error'] }}</div>
@else
    @php
        $shots = $m3d['shots'];
        $reference = $m3d['reference'];
        $policy = $m3d['transitions'];
        $label = \App\Services\Video\Video3DTimelineService::LABEL;
        $have = count(array_filter($shots, static fn (array $shot): bool => $shot['ready']));
        $exported = count(array_filter($shots, static fn (array $shot): bool => $shot['export'] !== null));
        $statusNames = ['draft' => ['mute', 'Nháp'], 'running' => ['blue', 'Đang lập'], 'proposed' => ['amber', 'Đề xuất — chờ duyệt'], 'approved' => ['ok', 'Đã duyệt'], 'superseded' => ['mute', 'Đã thay'], 'failed' => ['dg', 'Lỗi'], 'stale' => ['amber', 'Cần cập nhật']];
        $reasonNames = ['no_plan' => ['dg', 'Chưa có kế hoạch 3D'], 'not_approved' => ['amber', 'Chưa duyệt'], 'stale' => ['amber', 'Cần cập nhật'], 'invalid' => ['dg', 'Thiếu dữ liệu'], 'model' => ['amber', 'Mô hình 3D chưa dùng được'], 'duration' => ['dg', 'Ngắn hơn đoạn timeline giữ']];
        $fieldNames = ['parent' => 'gắn vào', 'variant' => 'trạng thái dựng', 'visible' => 'hiển thị'];
        $short = static fn (?string $value, int $length = 12): string => $value === null || $value === '' ? '—' : substr((string) preg_replace('/^sha256:/', '', $value), 0, $length);
        $size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : number_format($bytes / 1024, 0).' KB';
        $at = static fn (?string $time): string => $time === null || $time === '' ? '—' : \Illuminate\Support\Carbon::parse($time)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $value = static fn (mixed $given): string => match (true) {
            $given === null => '—',
            is_bool($given) => $given ? 'có' : 'không',
            is_string($given) => $given,
            default => (string) json_encode($given, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
        $fact = static fn (array $row, array $edge): string => match ($row['kind'].'/'.$row['field']) {
            'part/listed' => $row['subject'].': '.($row['from'] ? 'có' : 'không có').' trong trạng thái cuối của '.$edge['from'].', '.($row['to'] ? 'có' : 'không có').' trong trạng thái đầu của '.$edge['to'],
            'held/holder' => $row['subject'].' · tay cầm: '.($row['from'] ?? 'không tay nào').' → '.($row['to'] ?? 'không tay nào'),
            'character/present' => $row['subject'].': '.($row['from'] ? 'có mặt' : 'không có mặt').' ở cuối '.$edge['from'].', '.($row['to'] ? 'có mặt' : 'không có mặt').' ở đầu '.$edge['to'],
            'model/model_sha256' => 'Mô hình 3D mà hai kế hoạch ghim: '.$short($row['from']).' → '.$short($row['to']),
            default => $row['subject'].' · '.($fieldNames[$row['field']] ?? $row['field']).': '.$value($row['from']).' → '.$value($row['to']),
        };
        $fileUrl = static fn (string $key): string => route('video-projects.3d-timeline-file', [$id, $key]);
        $differing = count(array_filter($m3d['continuity'], static fn (array $edge): bool => $edge['differences'] !== []));
    @endphp

    <div class="va-brief">
        <div class="line">
            <span class="k">Kế hoạch shot</span>
            <span class="v">rev {{ $m3d['source']['revision'] }} · {{ substr($m3d['source']['stage_id'], 0, 8) }} · {{ $short($m3d['source']['content_hash']) }} — thứ tự, thời lượng và chuyển cảnh của timeline lấy nguyên từ bản đã duyệt này</span>
        </div>
        <div class="line">
            <span class="k">Timeline</span>
            <span class="v">{{ count($shots) }} shot · tổng {{ $m3d['total_ms'] }} ms · {{ $have }}/{{ count($shots) }} shot có kế hoạch 3D đã duyệt · {{ $exported }}/{{ count($shots) }} shot có {{ \App\Services\Video\Video3DRenderService::LABEL }} xuất xong</span>
        </div>
        <div class="line">
            <span class="k">Chuyển cảnh</span>
            <span class="v">
                @if($policy['problem'] !== null)
                    <span style="color:var(--vp-amber-fg)">Chưa đọc được chính sách chuyển cảnh Phase 11 ({{ $policy['problem'] }}) — chỉ dựng được chuyển cảnh nối thẳng.</span>
                @else
                    theo chính sách Phase 11: {{ implode(', ', $policy['allowed']) }}{{ $policy['dip'] !== null ? ' · dip '.$policy['dip']['each_side_ms'].' ms mỗi bên qua màu '.$policy['dip']['colour'] : '' }} — chỉ ở điểm nối hai shot, không đổi thời lượng shot nào
                @endif
            </span>
        </div>
        <div class="line">
            <span class="k">Trạng thái</span>
            <span class="v">
                @if($m3d['ready'])
                    <span style="color:var(--vp-green-fg)">Đủ kế hoạch 3D đã duyệt cho mọi shot — xem trước được toàn timeline.</span>
                @else
                    <span style="color:var(--vp-red)">Chưa xem trước được toàn timeline: {{ count($m3d['missing']) }} shot thiếu kế hoạch 3D đã duyệt{{ $m3d['problems'] !== [] ? ', '.count($m3d['problems']).' vấn đề của timeline' : '' }}.</span>
                @endif
            </span>
        </div>
        @foreach($m3d['missing'] as $missing)
            <div class="line"><span class="k">Thiếu</span><span class="v" style="color:var(--vp-red)">{{ $missing['message'] }}</span></div>
        @endforeach
        @foreach($m3d['problems'] as $problem)
            <div class="line"><span class="k">Timeline</span><span class="v" style="color:var(--vp-red)">{{ $problem['message'] }}</span></div>
        @endforeach
    </div>

    <div class="vk-actions">
        <button type="button" class="vp-btn pri" data-m3d-show data-m3d-mode="timeline" data-m3d-key="{{ $m3d['source']['content_hash'] }}"
                data-m3d-label="Toàn timeline · {{ count($shots) }} shot · {{ $m3d['total_ms'] }} ms" data-m3d-url="{{ route('video-projects.3d-timeline-data', $id) }}"
                @if(! $m3d['ready']) disabled title="Cần kế hoạch 3D đã duyệt cho mọi shot" @endif>▶ Xem trước toàn timeline</button>
    </div>
    <div class="m3d-line dim">Bản xem trước phát từng shot bằng đúng kế hoạch 3D, mô hình 3D và camera của shot đó, theo thời gian thật của timeline: không kéo dài, không lặp, không bỏ sự kiện. Đây là tham chiếu chuyển động, không phải clip phim.</div>

    <div class="va-lbl">Shot trên timeline <span>(thứ tự và mốc ms theo kế hoạch shot đã duyệt)</span></div>
    <div class="m3d-tl-list">
        @foreach($shots as $shot)
            @php
                $end = $shot['offset_ms'] + (int) $shot['used_duration_ms'];
                $trimmed = $shot['used_start_ms'] !== 0 || ($shot['render_duration_ms'] !== null && $shot['used_duration_ms'] !== $shot['render_duration_ms']);
                $transition = $shot['transition_in'];
            @endphp
            <div class="m3d-tl-row">
                <span class="o">{{ $shot['order'] }}</span>
                <span class="s"><b>{{ $shot['shot_id'] }}</b> · {{ $shot['scene_id'] ?? '—' }}</span>
                <span class="t">{{ $shot['offset_ms'] }}–{{ $end }} ms · dài {{ $shot['used_duration_ms'] ?? '—' }} ms{{ $trimmed ? ' · giữ ['.$shot['used_start_ms'].', '.($shot['used_start_ms'] + (int) $shot['used_duration_ms']).') của '.($shot['render_duration_ms'] ?? '—').' ms' : '' }}</span>
                <span class="x">
                    @if($transition === null)
                        mở đầu phim
                    @elseif($transition['problem'] !== null)
                        <span style="color:var(--vp-red)">vào bằng {{ $transition['kind'] ?? '—' }} — chưa dựng được</span>
                    @else
                        vào bằng {{ $transition['kind'] }}{{ $transition['effect'] === 'dip' ? ' ('.$transition['each_side_ms'].' ms mỗi bên)' : '' }}
                    @endif
                </span>
                <span class="p">
                    @if($shot['ready'])
                        <span class="va-tag ok">Kế hoạch 3D bản {{ $shot['plan']['revision'] }} đã duyệt</span> {{ $short($shot['plan']['sha256']) }} · mô hình bản {{ $shot['model']['revision'] }} ({{ $short($shot['model']['sha256']) }})
                    @else
                        <span class="va-tag {{ $reasonNames[$shot['reason']['code']][0] ?? 'dg' }}">{{ $reasonNames[$shot['reason']['code']][1] ?? $shot['reason']['code'] }}</span>
                        @if($shot['plan'] !== null)
                            bản {{ $shot['plan']['revision'] }} · {{ $statusNames[$shot['plan']['status']][1] ?? $shot['plan']['status'] }}
                        @endif
                    @endif
                </span>
                <span class="e">
                    @if($shot['export'] !== null)
                        {{ \App\Services\Video\Video3DRenderService::LABEL }}: lượt {{ substr($shot['export']['render_id'], 0, 8) }} · {{ $shot['export']['frames'] }} khung · {{ $shot['export']['duration_ms'] }} ms
                    @elseif($shot['ready'])
                        chưa xuất video tham chiếu từ kế hoạch này
                    @else
                        —
                    @endif
                </span>
            </div>
        @endforeach
    </div>

    <div class="va-lbl">Continuity giữa các shot liền nhau <span>({{ count($m3d['continuity']) }} điểm nối · {{ $differing }} điểm có khác biệt cấu trúc — so trạng thái cuối của shot trước với trạng thái đầu của shot sau; chỉ liệt kê, không phán đúng sai)</span></div>
    @foreach($m3d['continuity'] as $edge)
        <div class="m3d-tl-edge">
            <div class="m3d-line">
                <b>{{ $edge['from'] }} → {{ $edge['to'] }}</b> · tại {{ $edge['at_ms'] }} ms · {{ $edge['transition'] ?? 'không ghi chuyển cảnh' }}
                · {{ $edge['same_scene'] ? 'cùng scene' : 'sang scene khác' }}{{ $edge['carried'] ? ' · shot sau khai nối tiếp shot trước' : '' }}
                · bối cảnh {{ $edge['locations'][0] ?? '—' }} → {{ $edge['locations'][1] ?? '—' }}
                <button type="button" class="vp-btn sm" data-m3d-seek="{{ $edge['at_ms'] }}" title="Đưa bản xem trước đang mở tới điểm nối này">Tới điểm nối</button>
            </div>
            @if(! $edge['compared'])
                <div class="m3d-line dim">Chưa so được: một trong hai shot chưa có kế hoạch 3D đã duyệt.</div>
            @elseif($edge['differences'] === [])
                <div class="m3d-line dim">Không có khác biệt cấu trúc: part, đồ đang cầm và nhân vật ở cuối {{ $edge['from'] }} trùng với ở đầu {{ $edge['to'] }}.</div>
            @else
                @foreach($edge['differences'] as $row)
                    <div class="m3d-line warn">{{ $fact($row, $edge) }}</div>
                @endforeach
            @endif
        </div>
    @endforeach
    @if($m3d['continuity'] === [])
        <div class="m3d-line dim">Timeline chỉ có một shot — không có điểm nối nào.</div>
    @endif

    <div class="va-lbl">{{ $label }} <span>(nối thẳng các video tham chiếu đã xuất của từng shot, không dựng lại khung; chỉ là tham chiếu: không duyệt làm clip phim, không gửi cho AI)</span></div>
    <form method="POST" action="{{ route('video-projects.3d-timeline-concat', $id) }}" onsubmit="return vpLockForm(this)">
        @csrf
        <div class="vk-actions">
            <button class="vp-btn sm pri" data-busy="Đang ghép…" @if(! $reference['ready']) disabled title="Cần video tham chiếu xuất xong của mọi shot" @endif>Ghép video tham chiếu toàn timeline</button>
        </div>
    </form>
    @foreach($reference['reasons'] as $reason)
        <div class="m3d-line warn">{{ $reason }}</div>
    @endforeach
    @if($reference['ready'])
        <div class="m3d-line dim">Ghép bằng FFmpeg trên máy này (stream copy, giữ nguyên codec và từng khung của mỗi shot) — không tính tiền, không gọi AI. Cùng các lượt xuất thì chỉ ghép một lần.</div>
    @endif
    @foreach($reference['files'] as $index => $file)
        <div class="m3d-export">
            <div class="m3d-line">
                <b>{{ $label }}</b>
                <span class="va-tag {{ $file['current'] ? 'ok' : 'mute' }}">{{ $file['current'] ? 'Từ các lượt xuất hiện hành' : 'Từ các lượt xuất cũ' }}</span>
                {{ $file['shots'] }} shot · ghép lúc {{ $at($file['created_at']) }}
            </div>
            <div class="m3d-line dim">{{ $file['width'] }}×{{ $file['height'] }} · {{ $file['fps'] }} fps · {{ $file['frames'] }} khung · {{ $file['duration_ms'] }} ms · {{ $size($file['bytes']) }} · sha256 {{ $short($file['sha256']) }} · {{ implode(', ', $file['shot_ids']) }}</div>
            <video class="m3d-video" controls playsinline preload="none" data-m3d-preload="{{ $index === 0 ? 'metadata' : 'none' }}" src="{{ $fileUrl($file['key']) }}"></video>
            <div class="vk-actions">
                <a class="vp-btn sm" href="{{ $fileUrl($file['key']) }}?download=1">⬇ Tải về</a>
            </div>
        </div>
    @endforeach

    @php
        $film = $moto3dBatch ?? null;
    @endphp
    @if($film !== null)
        <div class="va-lbl">{{ \App\Services\Video\Video3DBatchService::LABEL }} <span>(chuẩn bị mọi shot, duyệt đúng các bản đã chuẩn bị trong một thao tác, xuất từng shot rồi dựng toàn timeline trên máy này — không tự gọi AI, không tính tiền)</span></div>
        @if(! $film['supported'])
            <div class="m3d-line warn">{{ $film['error'] }}</div>
        @else
            @php
                $batch = $film['batch'];
                $needNames = ['reusable' => ['ok', 'Dùng lại được'], 'needs_code' => ['blue', 'Cần lập bằng code'], 'layout_only' => ['amber', 'Chỉ camera và bố cục'], 'blocked' => ['dg', 'Bị chặn']];
                $runNames = ['waiting' => ['mute', 'Chờ xuất'], 'exporting' => ['blue', 'Đang xuất'], 'succeeded' => ['ok', 'Đã xuất'], 'failed' => ['dg', 'Lỗi kỹ thuật'], 'blocked' => ['dg', 'Bị chặn'], 'cancelled' => ['mute', 'Đã huỷ']];
                $layerNames = ['data' => 'Dữ liệu hợp lệ', 'executable' => 'Có thể thực thi', 'performance' => 'Diễn đạt kiểm', 'file' => 'File đạt', 'acceptance' => 'Phim được nghiệm thu'];
                $planNames = ['waiting' => ['mute', 'Chờ lập bằng code'], 'running' => ['blue', 'Đang lập bằng code'], 'applied' => ['ok', 'Đã lập bằng code'], 'reused' => ['ok', 'Dùng lại, không lập lại'], 'layout_only' => ['amber', 'Chỉ camera và bố cục'], 'blocked' => ['dg', 'Code không lập được'], 'failed' => ['dg', 'Lập bằng code lỗi kỹ thuật'], 'cancelled' => ['mute', 'Đã dừng']];
                $planning = $batch['planning'] ?? null;
                $planned = array_column((array) ($planning['shots'] ?? []), null, 'shot_id');
                $following = $batch !== null && $batch['working'] && ($batch['worker']['held'] || in_array($batch['status'], ['pending', 'ready'], true) || (($planning['active'] ?? false) && $batch['worker']['lease_expires_at'] === null));
                $stopped = $batch !== null && $batch['working'] && ! $following && $batch['status'] !== 'cancelling';
                $coverage = $batch['coverage'] ?? null;
                $composed = is_array($batch['timeline']['file'] ?? null) ? $batch['timeline']['file'] : null;
            @endphp
            <div class="m3d-batch" @if($following) data-m3d-export="batch-{{ $batch['id'] }}" data-running="1" @endif>
                <div class="vk-actions">
                    <form method="POST" action="{{ route('video-projects.3d-timeline-batch-prepare', $id) }}" onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ $film['operation_id'] }}">
                        <button class="vp-btn sm pri" data-busy="Đang chuẩn bị…" @if(! $film['can_prepare']) disabled title="{{ $film['busy'] }}" @endif>Chuẩn bị toàn bộ — Lập bằng code</button>
                    </form>
                    @if($batch !== null)
                        <form method="POST" action="{{ route('video-projects.3d-timeline-batch-approve', [$id, $batch['id']]) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <input type="hidden" name="lock_version" value="{{ $batch['lock_version'] }}">
                            @foreach($batch['refs'] as $index => $ref)
                                <input type="hidden" name="refs[{{ $index }}][plan_id]" value="{{ $ref['plan_id'] }}">
                                <input type="hidden" name="refs[{{ $index }}][lock_version]" value="{{ $ref['lock_version'] }}">
                                <input type="hidden" name="refs[{{ $index }}][plan_sha256]" value="{{ $ref['plan_sha256'] }}">
                                <input type="hidden" name="refs[{{ $index }}][execution_sha256]" value="{{ $ref['execution_sha256'] }}">
                            @endforeach
                            <button class="vp-btn sm ok" data-busy="Đang duyệt…" @if(! $batch['actions']['approve']) disabled title="{{ $batch['status'] === 'needs_review' ? $batch['message'] : 'Chỉ duyệt được lượt đã chuẩn bị và đang chờ duyệt' }}" @endif>Duyệt và xuất toàn bộ</button>
                        </form>
                        <form method="POST" action="{{ route('video-projects.3d-timeline-batch-resume', [$id, $batch['id']]) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <button class="vp-btn sm" data-busy="Đang tiếp tục…" @if(! $batch['actions']['resume']) disabled title="Chỉ tiếp tục được lượt đã duyệt bị dừng, lỗi, bị chặn hoặc mất tiến trình" @endif>Tiếp tục</button>
                        </form>
                        <form method="POST" action="{{ route('video-projects.3d-timeline-batch-cancel', [$id, $batch['id']]) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            <button class="vp-btn sm dg" data-busy="Đang huỷ…" @if(! $batch['actions']['cancel']) disabled title="Lượt này đã kết thúc" @endif>Hủy lượt</button>
                        </form>
                    @else
                        <button type="button" class="vp-btn sm ok" disabled title="Chưa có lượt nào — bấm Chuẩn bị toàn bộ trước">Duyệt và xuất toàn bộ</button>
                        <button type="button" class="vp-btn sm" disabled title="Chưa có lượt nào">Tiếp tục</button>
                        <button type="button" class="vp-btn sm dg" disabled title="Chưa có lượt nào">Hủy lượt</button>
                    @endif
                </div>
                <div class="m3d-line dim">Chuẩn bị toàn bộ đọc nguồn đã duyệt, kế hoạch và execution dùng lại được rồi chạy kiểm — không render. Shot chưa có kế hoạch dùng lại được được lập bằng code, lần lượt theo timeline trên máy chạy nền — không gọi AI, không tính tiền; shot code không lập được bị chặn kèm lý do.</div>

                @if($batch === null)
                    <div class="m3d-line dim">Dự án chưa có {{ mb_strtolower(\App\Services\Video\Video3DBatchService::LABEL) }} nào.</div>
                @else
                    <div class="va-brief">
                        <div class="line">
                            <span class="k">Lượt</span>
                            <span class="v">{{ $batch['short'] }} <span class="va-tag {{ $batch['tone'] }}">{{ $batch['label'] }}</span> · tạo lúc {{ $at($batch['created_at']) }}{{ $batch['started_at'] ? ' · bắt đầu xuất '.$at($batch['started_at']) : '' }}{{ $batch['finished_at'] ? ' · kết thúc '.$at($batch['finished_at']) : '' }} · kế hoạch shot {{ substr((string) ($batch['source']['stage_id'] ?? ''), 0, 8) }} ({{ $short($batch['source']['content_hash'] ?? null) }})</span>
                        </div>
                        <div class="line"><span class="k">Tình trạng</span><span class="v">{{ $batch['message'] }}</span></div>
                        @if($stopped)
                            <div class="line"><span class="k">Người chạy</span><span class="v" style="color:var(--vp-amber-fg)">Tiến trình chạy lượt đã dừng{{ $batch['worker']['lease_expires_at'] ? ' (hết hạn giữ lượt lúc '.$at($batch['worker']['lease_expires_at']).')' : '' }} — bấm Tiếp tục để chạy tiếp từ chỗ đã dừng.</span></div>
                        @endif
                        @if($coverage !== null)
                            <div class="line">
                                <span class="k">Bao phủ</span>
                                @if(($coverage['format'] ?? null) === \App\Services\Video\Video3DBatchService::COVERAGE)
                                    <span class="v">{{ $coverage['covered_shots'] }}/{{ $coverage['shots'] }} shot được bao phủ · {{ $coverage['executed_actions'] }}/{{ $coverage['actions'] }} action nguồn · {{ $coverage['mapped_segments'] }}/{{ $coverage['segments'] }} đoạn action trong shot có ánh xạ · {{ $coverage['executed_segments'] }}/{{ $coverage['segments'] }} đoạn đã thực thi · {{ $coverage['dropped_actions'] }} action bị bỏ hoặc không thực hiện{{ ($coverage['unread'] ?? []) !== [] ? ' · không đọc được action nguồn của '.implode(', ', $coverage['unread']) : '' }}</span>
                                @else
                                    <span class="v">{{ $coverage['shots'] }} shot · {{ $coverage['steps'] }} step · {{ $coverage['covered_pairs'] }}/{{ $coverage['pairs'] }} cặp actor–step có binding · {{ $coverage['covered_events'] }}/{{ $coverage['events'] }} event được diễn đủ</span>
                                @endif
                            </div>
                        @endif
                        @if($planning !== null)
                            <div class="line">
                                <span class="k">Lập bằng code</span>
                                <span class="v">{{ $planning['done'] }}/{{ count($planned) }} shot đã thử · {{ $planning['succeeded'] ?? 0 }}/{{ count($planned) }} lập thành công · bắt đầu lúc {{ $at($planning['confirmed_at'] ?? null) }} · không gọi AI, không tính tiền{{ $planning['active'] ? ' — đang lập lần lượt theo timeline' : '' }}</span>
                            </div>
                        @endif
                        @if(($batch['layout_only'] ?? []) !== [] || is_array($batch['completed'] ?? null))
                            <div class="line">
                                <span class="k">Diễn đủ</span>
                                <span class="v" style="color:var(--vp-amber-fg)">
                                    @if(is_array($batch['completed'] ?? null))
                                        {{ $batch['completed']['performed'] }}/{{ $batch['completed']['total'] }} shot diễn đủ và đạt mọi kiểm ·
                                    @endif
                                    {{ count($batch['layout_only'] ?? []) }} shot chỉ camera và bố cục ({{ implode(', ', (array) ($batch['layout_only'] ?? [])) }}) — tham chiếu phụ, không tính là shot đã diễn xong
                                </span>
                            </div>
                        @endif
                        @if(is_array($batch['content'] ?? null))
                            <div class="line">
                                <span class="k">Nội dung</span>
                                <span class="v"><span class="va-tag dg">{{ $batch['content']['label'] }}</span> {{ implode(', ', (array) ($batch['content']['shots'] ?? [])) }} — file chẩn đoán và báo cáo được giữ; không tính bản đạt, không dùng lại</span>
                            </div>
                        @endif
                        @if($batch['layers'] !== null)
                            <div class="line">
                                <span class="k">Kiểm</span>
                                <span class="v">
                                    @foreach($layerNames as $key => $name)
                                        @php
                                            $passed = is_array($batch['layers'][$key] ?? null) ? ($batch['layers'][$key]['ok'] ?? null) : false;
                                        @endphp
                                        <span class="va-tag {{ $passed === true ? 'ok' : ($passed === null ? 'amber' : 'dg') }}">{{ $name }}: {{ $passed === true ? 'đạt' : ($passed === null ? ($key === 'acceptance' ? 'chờ người duyệt' : 'chưa thực hiện') : 'chưa đạt') }}</span>
                                    @endforeach
                                </span>
                            </div>
                        @endif
                    </div>

                    <div class="va-lbl">Shot của lượt <span>(thứ tự timeline · kế hoạch được chuẩn bị · lượt xuất; “dùng lại” là lượt xuất đã có với đúng các bản ghim)</span></div>
                    <div class="m3d-tl-list">
                        @foreach($batch['shots'] as $shot)
                            @php
                                $exported = $shot['run'] ?? [];
                                $renderId = is_string($exported['render_id'] ?? null) ? $exported['render_id'] : null;
                            @endphp
                            <div class="m3d-batch-row">
                                <span class="o">{{ $shot['order'] }}</span>
                                <span class="s"><b>{{ $shot['shot_id'] }}</b></span>
                                <span class="n">
                                    @if((array) ($shot['content'] ?? []) !== [])
                                        <span class="va-tag dg" title="Yêu cầu bắt buộc chưa đạt: {{ implode(', ', (array) $shot['content']) }}">{{ \App\Video\Moto3D\Moto3DRenderPolicy::CONTENT_LABEL }}</span>
                                    @else
                                        <span class="va-tag {{ $needNames[$shot['state']][0] ?? 'mute' }}">{{ $needNames[$shot['state']][1] ?? $shot['state'] }}</span>
                                    @endif
                                </span>
                                <span class="p">{{ $shot['plan'] === null ? '—' : 'bản '.$shot['plan']['revision'].' · '.$shot['plan']['status'].' · '.$short($shot['plan']['plan_sha256']).' · execution '.$short($shot['plan']['execution_sha256']) }}</span>
                                <span class="r">
                                    @if($batch['approved'] !== null)
                                        <span class="va-tag {{ $runNames[$exported['status'] ?? 'waiting'][0] ?? 'mute' }}">{{ $runNames[$exported['status'] ?? 'waiting'][1] ?? ($exported['status'] ?? '') }}</span>
                                        @if($exported['reused'] ?? false)
                                            <span class="va-tag blue">Dùng lại</span>
                                        @endif
                                        {{ ($exported['attempts'] ?? 0) > 1 ? 'lần '.$exported['attempts'].' · ' : '' }}{{ $exported['message'] ?? '' }}
                                    @elseif(isset($planned[$shot['shot_id']]))
                                        @php
                                            $plannedShot = $planned[$shot['shot_id']];
                                        @endphp
                                        <span class="va-tag {{ $planNames[$plannedShot['status']][0] ?? 'mute' }}">{{ $planNames[$plannedShot['status']][1] ?? $plannedShot['status'] }}</span>
                                        {{ (int) ($plannedShot['attempts'] ?? 0) > 1 ? 'lần '.$plannedShot['attempts'].' · ' : '' }}{{ $plannedShot['message'] ?? '' }}
                                    @else
                                        {{ $shot['reason'] !== '' ? $shot['reason'] : '—' }}
                                    @endif
                                </span>
                                <span class="f">
                                    @if($renderId !== null && ($exported['status'] ?? null) === 'succeeded')
                                        <a href="{{ route('video-projects.3d-shot-file', [$id, $shot['shot_id'], $renderId]) }}" target="_blank" rel="noopener">MP4 {{ substr($renderId, 0, 8) }}</a>
                                    @elseif($renderId !== null)
                                        lượt {{ substr($renderId, 0, 8) }}
                                    @else
                                        —
                                    @endif
                                </span>
                            </div>
                        @endforeach
                    </div>

                    @if($batch['problems'] !== [])
                        <div class="va-lbl">Lỗi và cảnh báo <span>({{ count($batch['problems']) }} · theo shot, step, actor, event và thời điểm)</span></div>
                        <div class="m3d-tl-list">
                            <div class="m3d-batch-row m3d-batch-problem head"><span>Shot</span><span>Step</span><span>Actor</span><span>Event</span><span>t (ms)</span><span>Mã</span><span>Nội dung</span></div>
                            @foreach($batch['problems'] as $problem)
                                <div class="m3d-batch-row m3d-batch-problem {{ $problem['severity'] === 'warning' ? 'warn' : 'bad' }}">
                                    <span>{{ $problem['shot_id'] ?? '—' }}</span>
                                    <span>{{ $problem['step_id'] ?? '—' }}</span>
                                    <span>{{ $problem['actor'] ?? '—' }}</span>
                                    <span>{{ $problem['event_ids'] === [] ? '—' : implode(', ', $problem['event_ids']) }}</span>
                                    <span>{{ $problem['t_ms'] ?? ($problem['frame'] !== null ? 'khung '.$problem['frame'] : '—') }}</span>
                                    <span>{{ $problem['code'] }}</span>
                                    <span>{{ $problem['message'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($composed !== null)
                        <div class="m3d-export">
                            <div class="m3d-line"><b>MP4 toàn timeline của lượt {{ $batch['short'] }}</b> · {{ $composed['width'] ?? '—' }}×{{ $composed['height'] ?? '—' }} · {{ $composed['fps'] ?? '—' }} fps · {{ $composed['frames'] ?? '—' }} khung{{ isset($composed['duration_ms']) ? ' · '.$composed['duration_ms'].' ms' : '' }}{{ isset($composed['sha256']) ? ' · sha256 '.$short((string) $composed['sha256']) : '' }}</div>
                            @if(is_string($composed['key'] ?? null))
                                <video class="m3d-video" controls playsinline preload="none" data-m3d-preload="metadata" src="{{ $fileUrl($composed['key']) }}"></video>
                                <div class="vk-actions">
                                    <a class="vp-btn sm" href="{{ $fileUrl($composed['key']) }}?download=1">⬇ Tải về</a>
                                </div>
                            @endif
                        </div>
                    @endif
                @endif
            </div>
        @endif
    @endif
@endif
