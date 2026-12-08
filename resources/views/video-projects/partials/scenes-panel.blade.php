@php
    $shown = $step['shown'];
    $check = $shown['check'] ?? null;
    $plan = $shown['plan'] ?? null;
    $seconds = static fn (?int $ms): string => $ms === null ? '—' : rtrim(rtrim(number_format($ms / 1000, 2, '.', ''), '0'), '.');
    $evidence = static fn (array $item): string => $item['path'].(array_key_exists('quote', $item) ? ': "'.$item['quote'].'"' : ' = '.json_encode($item['value'], JSON_UNESCAPED_UNICODE));
    $detached = ['being_made' => 'đang làm', 'awaiting_install' => 'chờ lắp', 'removed' => 'đã tháo'];
    $where = ['on_motorcycle' => 'trên xe', 'off_motorcycle' => 'ngoài xe'];
    $listed = static fn (?array $items, \Closure $label): string => $items === null ? 'chưa xác lập' : ($items === [] ? 'không có' : implode(', ', array_map($label, $items)));
    $continuity = static fn (array $c): array => [
        'Vị trí' => $c['placement'] ?? 'chưa xác lập',
        'Bộ phận rời' => $listed($c['detached_parts'], static fn (array $item): string => $item['part'].' ('.$detached[$item['status']].')'),
    ] + (array_key_exists('unknown_location_parts', $c) ? ['Đang làm, chưa rõ vị trí' => $listed($c['unknown_location_parts'], static fn (string $part): string => $part)] : []) + [
        'Đèn bật' => $listed($c['lights_on'], static fn (string $id): string => $id),
        'Bề mặt' => $c['surface_condition'] ?? 'chưa xác lập',
        'Bảo hộ' => $c['protection'] === [] ? '—' : implode(' · ', array_map(static fn (array $entry): string => $entry['character'].': '.$listed($entry['items'], static fn (string $item): string => $item), $c['protection'])),
        'Thời tiết' => $c['weather'] ?? 'chưa xác lập',
    ];
    $shotShown = $shots['shown'] ?? null;
    $shotCheck = $shotShown['check'] ?? null;
    $shotPlan = $shotShown['plan'] ?? null;
    $readinessLabels = ['ready' => ['ok', 'ĐỦ TÀI NGUYÊN'], 'waiting_background' => ['amber', 'CHỜ NỀN'], 'waiting_reference' => ['amber', 'CHỜ ẢNH THAM CHIẾU'], 'unknown' => ['mute', 'CHƯA XÁC ĐỊNH TÀI NGUYÊN']];
    $presentationLabels = ['installed' => 'đã lắp', 'being_made' => 'đang làm', 'awaiting_install' => 'chờ lắp', 'removed' => 'đã tháo', 'drawing' => 'bản vẽ', 'model' => 'mô hình'];
    $shotNotes = static fn (string $shotId, ?array $check): array => $check === null ? [] : array_values(array_filter([...$check['issues'], ...$check['warnings']], static fn (string $line): bool => str_contains($line, $shotId)));
@endphp

<div class="container-fluid vp" id="scenesPage">

    <div id="scenesFlash" hidden data-ajax-part data-ajax-flash data-success="{{ session('success') }}" data-error="{{ session('error') ?? (isset($errors) ? $errors->first() : '') }}"></div>

    <div class="vp-crumb">
        <a href="{{ route('video-projects.index') }}">Video Projects</a>
        <span class="sep">/</span>
        <a href="{{ route('video-projects.anchor', $id) }}">Kịch bản</a>
        <span class="sep">·</span>
        <a href="{{ route('video-projects.locations', $id) }}">Locations & Sets</a>
        <span class="sep">·</span>
        <b>Scenes</b>
        <span class="sep">·</span>
        <a href="{{ route('video-projects.reference', $id) }}">Reference →</a>
        @if($shots !== null)
            <span class="sep">·</span>
            <a href="{{ route('video-projects.keyframes', $id) }}">Keyframes →</a>
        @endif
        @if(app(\App\Services\Video\ShotSourceService::class)->selection($id) !== null)
            <span class="sep">·</span>
            <a href="{{ route('video-projects.render-video', $id) }}">Render video →</a>
        @endif
        <span class="grow"></span>
        @if($plan !== null)
            <span class="m">{{ count($plan['scenes']) }} scene · {{ $seconds($plan['total_ms']) }} s</span>
        @endif
    </div>

    <div class="vp-panel" id="scenesText" data-ajax-part>
        <div class="va-head">
            <span class="n">1</span>
            <b>SCENE VÀ CONTINUITY</b>
            <em>Phase 6 — gom các beat đã duyệt thành scene; thời gian, nhân vật, nền và trạng thái xe do code tính từ nguồn đã ghim</em>
            <span class="grow"></span>
            @if($step['running'])
                <button class="vp-btn sm" disabled>Đang chia…</button>
            @elseif($step['pending'])
                @include('video-projects.partials.task-pending', ['reset' => route('video-projects.scenes-reset', $id), 'ajax' => true])
            @elseif($step['stuck'])
                <form method="POST" action="{{ route('video-projects.scenes-reset', $id) }}" data-ajax-whole>
                    @csrf
                    <button class="vp-btn sm dg" data-busy="Đang reset…">Reset lượt bị kẹt</button>
                </form>
            @elseif($step['can_run'] || $step['can_rewrite'])
                <form method="POST" action="{{ route('video-projects.scenes-write', $id) }}" id="scenesWriteForm" data-modal="confirmScenesWrite" data-ajax-whole onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $step['operation_id'] }}">
                    @if($step['can_rewrite'])<input type="hidden" name="rewrite" value="1">@endif
                </form>
                <button type="button" class="vp-btn sm pri" data-toggle="modal" data-target="#confirmScenesWrite" data-busy="Đang chia scene…">{{ $step['can_rewrite'] ? 'Chia lại scene' : 'Tạo scene' }}</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmScenesWrite',
                    'form' => 'scenesWriteForm',
                    'content' => 'Gọi '.$step['model'].' (effort '.$step['effort'].') một lần để dàn dựng scene từ kịch bản đã duyệt — 1 lượt gọi, tính tiền. Tự duyệt khi bản scene đạt kiểm cấu trúc và model trả status ok; không đạt thì giữ để xem, không tự sửa.',
                    'detail' => 'Tối đa '.number_format((int) $step['max_tokens'], 0, ',', '.').' token đầu ra, chờ tối đa '.$step['timeout_minutes'].' phút; trả về dạng stream, tiến độ xem được khi tải lại trang.',
                ])
            @else
                <button class="vp-btn sm" disabled title="{{ $step['run_error'] }}">Tạo scene</button>
            @endif
        </div>

        <div class="va-body">
            <div class="va-brief">
                <div class="line"><span class="k">Nguồn</span><span class="v">kịch bản đã duyệt, bộ bối cảnh Phase 5 đã duyệt chữ và trạng thái thiết kế mà bộ bối cảnh đã ghim @if($step['prompt'] !== null) &middot; {{ $step['prompt'] }} &middot; {{ $step['model'] }} (effort {{ $step['effort'] }}) @endif</span></div>
                @if($step['run_error'] !== null)
                    <div class="line"><span class="k">Chưa tạo được</span><span class="v" style="color:var(--vp-red)">{{ $step['run_error'] }}</span></div>
                @endif
                @include('video-projects.partials.task-state', ['task' => $step['task'], 'projectId' => $id])
                @include('video-projects.partials.stream-state', ['stream' => $step['stream']])
                @if($step['error'] !== null)
                    <div class="line"><span class="k">Lượt gần nhất lỗi</span><span class="v" style="color:var(--vp-red)">{{ $step['error'] }}</span></div>
                @endif
                @if($step['approved_error'] !== null)
                    <div class="line"><span class="k">Bản đã duyệt</span><span class="v" style="color:var(--vp-red)">{{ $step['approved_error'] }}</span></div>
                @endif
                @if($step['history'] !== [])
                    <div class="line"><span class="k">Các lượt</span><span class="v">
                        @foreach($step['history'] as $row)
                            <a href="{{ route('video-projects.scene', ['id' => $id, 'stage' => $row['id']]) }}">rev {{ $row['revision'] }}</a>
                            {{ $row['status'] }}{{ $row['verdict'] ? ' · '.$row['verdict'] : '' }}{{ $row['check_version'] ? ' ('.$row['check_version'].')' : '' }}{{ $row['model_status'] ? ' · '.$row['model_status'] : '' }}{{ $row['revision_of'] !== null ? ' · sửa tay từ rev '.$row['revision_of'] : '' }}{{ $row['approved'] ? ' · đã duyệt' : '' }}{{ $row['stale'] === true ? ' · cần cập nhật' : '' }}@if(! $loop->last) &middot; @endif
                        @endforeach
                    </span></div>
                @endif
                <div class="line"><span class="k">Shot</span><span class="v" style="color:var(--vp-amber-fg)">{{ $step['shot_plan_problem'] }}</span></div>
            </div>

            @if($shown !== null)
                <div class="va-lbl">
                    BẢN REV {{ $shown['revision'] }}
                    @if($shown['approved'])<span class="va-tag ok">ĐÃ CHỌN THEO KIỂM KỸ THUẬT</span>@endif
                    @if($shown['source_problem'] !== null)<span class="va-tag amber">CẦN CẬP NHẬT</span>@endif
                    @if($check !== null)<span class="va-tag {{ $check['verdict'] === 'PASS' ? 'ok' : 'dg' }}">RULE: {{ $check['verdict'] }}</span><span class="va-tag mute">STATUS: {{ $check['status'] ?? '—' }}</span><span class="va-tag mute">Nội dung: người duyệt đánh giá</span>@endif
                    @if($shown['cost_usd'] !== null)<em>{{ $shown['tokens']['in'] }}/{{ $shown['tokens']['out'] }} token · ${{ number_format($shown['cost_usd'], 3) }}</em>@endif
                </div>
                @if($check !== null)
                    @include('video-projects.partials.check-versions', ['check' => $check, 'stored' => $shown['stored_check'] ?? null])
                @endif
                @if($shown['integrity_error'] !== null)
                    <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">Không dùng được bản này: {{ $shown['integrity_error'] }}</div>
                @endif
                @if(($shown['derived_problem'] ?? null) !== null)
                    <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">{{ $shown['derived_problem'] }}</div>
                @endif
                @if($shown['revised'] !== null)
                    <div class="va-lbl" style="font-weight:400">Bản sửa tay từ rev {{ $shown['revised']['revision'] }} (không gọi AI): {{ $shown['revised']['reason'] }}</div>
                    @foreach($shown['revised']['changes'] as $change)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-dim)">{{ $change['path'] }}: {{ $change['before'] }} → {{ $change['after'] }}</div>
                    @endforeach
                @endif
                @if($shown['source_problem'] !== null)
                    <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">Nguồn đã đổi — bản này giữ lại làm lịch sử và cần cập nhật: {{ $shown['source_problem'] }}</div>
                @endif
                @if($check !== null)
                    @if($check['error'] !== null)<div class="va-lbl" style="font-weight:400;color:var(--vp-red)">{{ $check['error'] }}</div>@endif
                    @foreach(array_merge($check['schema'], $check['issues']) as $issue)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">RULE: {{ $issue }}</div>
                    @endforeach
                    @include('video-projects.partials.check-findings', ['check' => $check])
                @endif
                @if($shown['flags'] !== [])
                    <div class="va-lbl">GHI CHÚ CỦA MODEL (FLAGS — chưa được hệ thống kiểm chứng)</div>
                    @foreach($shown['flags'] as $flag)
                        <div class="va-lbl" style="font-weight:400">{{ $flag }}</div>
                    @endforeach
                @endif
            @endif
        </div>
    </div>



    @if($plan !== null && ($plan['version'] ?? null) === \App\Video\Moto\MotoScenePlanner::FILM_VERSION)
        @php
            $cells = static fn (?array $row, array $keys): string => $row === null ? '—' : implode(' · ', array_map(static fn (string $key): string => $key.': '.$row[$key], array_values(array_filter($keys, static fn (string $key): bool => ($row[$key] ?? '') !== ''))));
            $refs = static fn (array $items): string => $items === [] ? '—' : implode(', ', $items);
            $paces = ['slow' => 'chậm', 'steady' => 'đều', 'brisk' => 'nhanh'];
            $filmBeats = array_column($plan['beats'], null, 'id');
        @endphp
        <div class="vs-c vs-timeline-box">
            <b>Dòng thời gian {{ $seconds($plan['total_ms']) }} s</b>
            <div class="vs-timeline">
                @foreach($plan['scenes'] as $row)
                    <span style="flex:{{ max(1, (int) $row['duration_ms']) }}" title="{{ $row['id'] }} · {{ $seconds($row['start_ms']) }}–{{ $seconds($row['end_ms']) }} s · {{ implode(', ', $row['beats']) }}">{{ $row['id'] }}</span>
                @endforeach
            </div>
            <div class="d">Danh mục thao tác {{ $plan['operations']['version'] }} · {{ count($plan['actions']) }} thao tác · nhạc: {{ is_string($plan['music_brief']) ? $plan['music_brief'] : json_encode($plan['music_brief'], JSON_UNESCAPED_UNICODE) }}</div>
        </div>

        @if($plan['resources'] !== [])
            <div class="vs-c vs-timeline-box">
                <b>Đạo cụ</b>
                @foreach($plan['resources'] as $resource)
                    <div>{{ $resource['ref'] }} — {{ $cells($resource, ['name', 'kind', 'design_ref', 'evidence_ref', 'basis']) }}</div>
                @endforeach
            </div>
        @endif

        @if($plan['conflicts'] !== [])
            <div class="vs-c vs-timeline-box">
                <b>Xung đột</b>
                @foreach($plan['conflicts'] as $conflict)
                    <div>
                        <span class="va-tag {{ $conflict['blocking'] === 'true' ? 'dg' : 'mute' }}">{{ $conflict['blocking'] === 'true' ? 'CHẶN' : 'GHI CHÚ' }}</span>
                        {{ $cells($conflict, ['scene', 'beat', 'action']) }} — {{ $conflict['note'] }}
                        <span style="color:var(--vp-dim)">({{ $conflict['evidence_ref'] }})</span>
                    </div>
                @endforeach
            </div>
        @endif

        @if($plan['execution_gaps'] !== [])
            <div class="vs-c vs-timeline-box">
                <b>Thao tác chưa có hành vi dựng đầy đủ</b>
                @foreach($plan['execution_gaps'] as $gap)
                    <div>{{ $gap['source_action_id'] }} · {{ $gap['operation'] }} · {{ $gap['behavior_id'] ?? 'không có behavior' }} · {{ $gap['support_status'] }}{{ $gap['limits'] === [] ? '' : ' — '.implode('; ', $gap['limits']) }}{{ $gap['missing'] === [] ? '' : ' · còn thiếu: '.implode('; ', array_map(static fn (array $missing): string => $missing['behavior_role'].' ← '.($missing['staging_ref'] ?? $missing['from']).' ('.$missing['status'].($missing['conversion'] !== null ? ' '.$missing['conversion'] : '').')', $gap['missing'])) }}</div>
                @endforeach
            </div>
        @endif

        @if($plan['evidence'] !== [])
            <div class="vs-c vs-timeline-box">
                <b>Dẫn chứng của lượt này</b>
                @foreach($plan['evidence'] as $entry)
                    <div>{{ $entry['id'] }} · {{ $entry['path'] }} — {{ is_string($entry['value']) ? $entry['value'] : json_encode($entry['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</div>
                @endforeach
            </div>
        @endif

        <div class="vs-grid vs-scenes">
            <div class="vs-h"><b>1</b> Scene</div>
            <div class="vs-h"><b>2</b> Beat · nền · thao tác</div>
            <div class="vs-h"><b>3</b> Vị trí · trạng thái · liên kết</div>

            @foreach($plan['scenes'] as $row)
                @php($staging = $row['staging'] ?? null)
                <div class="vs-row">
                    <div class="vs-c vs-plan">
                        <span class="o">{{ $row['id'] }}</span>
                        <span class="t">{{ $staging['purpose'] ?? '—' }}</span>
                        <span class="ph">{{ $seconds($row['start_ms']) }}–{{ $seconds($row['end_ms']) }} s</span>
                        <div class="d">Beat: {{ $refs($row['beats']) }}</div>
                        @if($staging !== null)
                            <div class="d">Nhịp: {{ $paces[$staging['pace']] ?? $staging['pace'] }} · Cảm xúc mở cảnh: {{ $staging['emotion_start'] }} · Cảm xúc kết cảnh: {{ $staging['emotion_end'] }}</div>
                            <div class="d">Bố trí: {{ $staging['set_brief'] }}</div>
                            <div class="d">Dàn cảnh: {{ $staging['blocking'] }}</div>
                        @endif
                        <div class="d">Vào cảnh: {{ $cells($row['transition'] ?? null, ['from_scene', 'kind', 'description', 'evidence_ref']) }}</div>
                        @foreach($row['assumptions'] as $assumption)<div class="d">Giả định: {{ $assumption }}</div>@endforeach
                        @foreach($row['conflicts'] as $conflict)
                            <div class="d" style="color:{{ $conflict['blocking'] === 'true' ? 'var(--vp-red)' : 'var(--vp-amber-fg)' }}">Xung đột: {{ $conflict['note'] }}</div>
                        @endforeach
                    </div>
                    <div class="vs-c">
                        @foreach($row['beats'] as $beatId)
                            @php($beat = $filmBeats[$beatId] ?? null)
                            <div class="d" style="margin-bottom:6px">
                                <b>{{ $beatId }}</b>
                                @if($beat !== null)
                                    {{ $seconds($beat['start_ms']) }}–{{ $seconds($beat['end_ms']) }} s · {{ $beat['act'] }}
                                    <div style="color:var(--vp-dim)">Hình: {{ $beat['visual_intent'] }}</div>
                                    <div style="color:var(--vp-dim)">Chuyển: {{ $beat['transition_intent'] }}</div>
                                    <div style="color:var(--vp-dim)">Âm thanh: {{ $beat['sound_intent'] }}</div>
                                    @if(($beat['overlay_text'] ?? '') !== '')<div style="color:var(--vp-dim)">Chữ trên hình: "{{ $beat['overlay_text'] }}"</div>@endif
                                @endif
                                @foreach(array_filter($plan['uses'], static fn (array $use): bool => $use['beat'] === $beatId) as $use)
                                    <div>{{ $use['id'] }} · {{ $use['background'] === '' ? 'không nền' : $use['background'].' · '.$use['location'].($use['zone'] !== '' ? ' '.$use['zone'] : '') }} — phần {{ $use['sequence'] }}: {{ $use['portion'] }}</div>
                                @endforeach
                                @foreach(array_filter($plan['actions'], static fn (array $action): bool => $action['scene_id'] === $row['id'] && in_array($beatId, $action['source_beat_ids'], true)) as $action)
                                    <div style="margin-top:4px">
                                        <b>{{ $action['source_action_id'] }}</b> · {{ $action['operation'] }}{{ ($action['hand'] ?? '') !== '' ? ' · tay '.$action['hand'] : '' }} · người làm: {{ $refs($action['actor_refs']) }} · đối tượng: {{ $refs($action['subject_refs']) }}
                                        <div style="color:var(--vp-dim)">Vai: {{ implode('; ', array_map(static fn (array $role): string => $role['role'].' = '.$role['ref'].' ('.$role['basis'].')', $action['roles'])) }}</div>
                                        <div style="color:var(--vp-dim)">Bắt đầu: {{ $action['start_condition'] }} → Kết thúc: {{ $action['end_condition'] }} → Kết quả: {{ $action['result'] }}</div>
                                        <div style="color:var(--vp-faint)">Use: {{ $refs($action['use_ids']) }} · bằng chứng: {{ $refs($action['evidence_refs']) }}</div>
                                        @if($action['execution'] !== null)
                                            <div style="color:var(--vp-faint)">Thực thi: {{ $action['execution']['execution_kind'] }} · {{ $action['execution']['behavior_id'] ?? 'không có behavior' }} · {{ $action['execution']['support_status'] }}{{ $action['execution']['limits'] === [] ? '' : ' — '.implode('; ', $action['execution']['limits']) }}</div>
                                            @if($action['execution']['bindings'] !== [])
                                                <div style="color:var(--vp-faint)">Gắn vai hành vi: {{ implode('; ', array_map(static fn (array $binding): string => $binding['behavior_role'].' ← '.($binding['staging_ref'] ?? $binding['from']).' · '.$binding['status'].($binding['conversion'] !== null ? ' '.$binding['conversion'].' → '.implode('/', $binding['to_kinds']).($binding['converter'] === null ? ' (chưa có bộ chuyển)' : ' ('.$binding['converter'].')') : '').($binding['needs'] !== null ? ' · cần '.$binding['needs'] : ''), $action['execution']['bindings'])) }}</div>
                                            @endif
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                    <div class="vs-c">
                        <div class="va-lbl">Vị trí</div>
                        @forelse($row['placements'] as $placement)
                            <div class="d">{{ $cells($placement, \App\Video\Moto\MotoScenesFilmCheck::COLUMNS['placements']) }}</div>
                        @empty
                            <div class="d">—</div>
                        @endforelse
                        <div class="va-lbl">Trạng thái</div>
                        @forelse($row['states'] as $state)
                            <div class="d">{{ $cells($state, \App\Video\Moto\MotoScenesFilmCheck::COLUMNS['states']) }}</div>
                        @empty
                            <div class="d">—</div>
                        @endforelse
                        @if($row['connections'] !== [])
                            <div class="va-lbl">Liên kết</div>
                            @foreach($row['connections'] as $connection)
                                <div class="d">{{ $cells($connection, \App\Video\Moto\MotoScenesFilmCheck::COLUMNS['connections']) }}</div>
                            @endforeach
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @elseif($plan !== null)
        <div class="vs-c vs-timeline-box">
            <b>Dòng thời gian {{ $seconds($plan['total_ms']) }} s</b>
            <div class="vs-timeline">
                @foreach($plan['scenes'] as $row)
                    <span style="flex:{{ max(1, (int) $row['duration_ms']) }}" title="{{ $row['id'] }} · {{ $seconds($row['start_ms']) }}–{{ $seconds($row['end_ms']) }} s · {{ implode(', ', $row['beats']) }}">{{ $row['id'] }}</span>
                @endforeach
            </div>
        </div>

        @if($plan['conflicts'] !== [] || $plan['source_conflicts'] !== [])
            <div class="vs-c vs-timeline-box">
                <b>Xung đột</b>
                @foreach($plan['conflicts'] as $conflict)
                    <div>
                        <span class="va-tag {{ $conflict['blocking'] ? 'dg' : 'mute' }}">{{ $conflict['blocking'] ? 'CHẶN' : 'GHI CHÚ' }}</span>
                        {{ implode(', ', array_merge($conflict['scenes'], $conflict['beats'])) }} — {{ $conflict['note'] }}
                        <span style="color:var(--vp-dim)">({{ implode(' / ', array_map($evidence, $conflict['evidence'])) }})</span>
                    </div>
                @endforeach
                @foreach($plan['source_conflicts'] as $conflict)
                    <div>
                        <span class="va-tag dg">CHẶN · BỘ BỐI CẢNH</span>
                        {{ implode(', ', array_merge($conflict['beats'], $conflict['backgrounds'])) }} — {{ $conflict['note'] }}
                    </div>
                @endforeach
            </div>
        @endif

        <div class="vs-grid vs-scenes">
            <div class="vs-h"><b>1</b> Scene</div>
            <div class="vs-h"><b>2</b> Beat · nền · trạng thái</div>
            <div class="vs-h"><b>3</b> Continuity</div>

            @foreach($plan['scenes'] as $row)
                <div class="vs-row">
                    <div class="vs-c vs-plan">
                        <span class="o">{{ $row['id'] }}</span>
                        <span class="t">{{ $row['purpose'] }}</span>
                        <span class="ph">{{ $seconds($row['start_ms']) }}–{{ $seconds($row['end_ms']) }} s</span>
                        <span class="ph">{{ $row['state'] ?? 'chưa xác lập state' }}</span>
                        <div class="d">Nơi: {{ $row['places'] === [] ? 'chưa xác lập' : implode(', ', $row['places']) }}{{ $row['backgrounds'] === [] ? '' : ' · nền '.implode(', ', $row['backgrounds']) }} · nhân vật: {{ $row['characters'] === [] ? '—' : implode(', ', $row['characters']) }}</div>
                        @if($row['set_brief'] !== null)<div class="d">Bố trí: {{ $row['set_brief'] }}</div>@endif
                        @if(array_key_exists('pace', $row))
                            <div class="d">Nhịp: {{ ['slow' => 'chậm', 'steady' => 'đều', 'brisk' => 'nhanh'][$row['pace']] ?? $row['pace'] }} · Cảm xúc mở cảnh: {{ $row['emotion']['start'] ?? '—' }} · Cảm xúc kết cảnh: {{ $row['emotion']['end'] ?? '—' }}</div>
                        @else
                            <div class="d" style="color:var(--vp-faint)">Nhịp và cảm xúc: chưa khai theo hợp đồng cũ.</div>
                        @endif
                        @if(($row['blocking'] ?? null) !== null)<div class="d">Dàn cảnh: {{ $row['blocking'] }}</div>@endif
                        <div class="d">Vào cảnh: {{ $row['transition_in'] === null ? '—' : $row['transition_in']['kind'].' — '.$row['transition_in']['description'] }}
                            @if($row['transition_in'] !== null && $row['transition_in']['evidence'] !== [])<span style="color:var(--vp-faint)">({{ implode(' / ', array_map($evidence, $row['transition_in']['evidence'])) }})</span>@endif
                        </div>
                        @if($row['continuity_from'] !== null)<div class="d">Liền mạch từ {{ $row['continuity_from'] }}</div>@endif
                        @foreach($row['assumptions'] as $assumption)<div class="d">Giả định: {{ $assumption }}</div>@endforeach
                        @foreach(array_merge($row['conflicts'], $row['source_conflicts']) as $conflict)
                            <div class="d" style="color:{{ $conflict['blocking'] ? 'var(--vp-red)' : 'var(--vp-amber-fg)' }}">Xung đột: {{ $conflict['note'] }}</div>
                        @endforeach
                    </div>
                    <div class="vs-c">
                        @foreach($row['beat_rows'] as $beat)
                            <div class="d" style="margin-bottom:6px">
                                <b>{{ $beat['id'] }}</b> {{ $seconds($beat['start_ms']) }}–{{ $seconds($beat['end_ms']) }} s · {{ $beat['state'] ?? 'state null' }}{{ $beat['time_jump'] !== 'none' ? ' · '.$beat['time_jump'] : '' }} · {{ $beat['characters'] === [] ? 'không nhân vật' : implode(', ', $beat['characters']) }}{{ $beat['configurations'] === [] ? '' : ' · '.implode(', ', $beat['configurations']) }}{{ $beat['situation'] === null ? '' : ' · '.$beat['situation']['mode'] }}
                                <div style="color:var(--vp-dim)">{{ $beat['visual'] }}</div>
                                @foreach($beat['events'] ?? [] as $event)
                                    <div>{{ $event['id'] }}{{ $event['character_ids'] === [] ? '' : ' · '.implode(', ', $event['character_ids']) }} — {{ $event['action'] }} → {{ $event['result'] }}</div>
                                @endforeach
                                @foreach($beat['uses'] as $use)
                                    <div>{{ $use['background'] }} · {{ $use['location'] }}{{ $use['place'] !== null ? ' '.$use['place'] : '' }} — {{ $use['part'] }}{{ $use['support'] === [] ? '' : ' · support '.implode(', ', $use['support']) }}{{ $use['ground'] === null ? '' : ' · mặt đường '.$use['ground'] }}</div>
                                @endforeach
                                @foreach($beat['unplated'] as $entry)
                                    <div>Không nền{{ $entry['location'] !== null ? ' ('.$entry['location'].')' : '' }} — {{ $entry['part'] }}: {{ $entry['reason'] }}</div>
                                @endforeach
                                @if($beat['uses'] === [] && $beat['unplated'] === [])
                                    <div style="color:var(--vp-red)">Chưa có nền — bộ bối cảnh còn xung đột chặn beat này.</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="vs-c">
                        @foreach(['continuity_start' => 'Đầu scene', 'continuity_end' => 'Cuối scene'] as $key => $label)
                            <div class="va-lbl">{{ $label }}</div>
                            @foreach($continuity($row[$key]) as $name => $value)
                                <div class="d">{{ $name }}: {{ $value }}</div>
                            @endforeach
                        @endforeach
                        @if(($row['work'] ?? null) !== null && $row['work'] !== [])
                            <div class="va-lbl">Công việc trên part</div>
                            @foreach($row['work'] as $item)
                                <div class="d">{{ $item['id'] }} · {{ $item['beat'] }} {{ $item['part'] }}{{ $item['with'] === [] ? '' : ' cùng '.implode(', ', $item['with']) }} · {{ $item['operation'] }}: {{ $where[$item['location_start']] }} → {{ $where[$item['location_end']] }}
                                    <span style="color:var(--vp-faint)">({{ implode(' / ', array_map($evidence, $item['evidence'])) }})</span>
                                    @foreach($item['events'] ?? [] as $event)
                                        <div style="color:var(--vp-dim)">{{ $event['id'] }} — {{ $event['action'] }} → {{ $event['result'] }}</div>
                                    @endforeach
                                    @foreach($item['connection_changes'] ?? [] as $change)
                                        <div style="color:var(--vp-dim)">{{ $change['change'] === 'attach' ? 'Gắn' : 'Tách' }} {{ $change['part'] }} {{ $change['change'] === 'attach' ? 'vào' : 'khỏi' }} {{ $change['parent'] }} <span style="color:var(--vp-faint)">({{ implode(' / ', array_map($evidence, $change['evidence'])) }})</span></div>
                                    @endforeach
                                </div>
                            @endforeach
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
    @section('vsShotRows')
    @if($shotPlan !== null)
        <div class="vs-grid vs-shots" id="shotRows">
            <div class="vs-h"><b>1</b> Planning</div>

            @foreach($shotPlan['shots'] as $shot)
                @php($closesScene = ($shotPlan['shots'][$loop->index + 1]['scene'] ?? null) !== $shot['scene'])
                <div class="vs-row" id="shot_{{ $shot['id'] }}">
                            <div class="vs-c vs-plan">
                                <span class="o">{{ $shot['id'] }}</span>
                                <span class="t">{{ $shot['purpose'] }}</span>
                                <span class="ph">{{ $seconds($shot['tl_in_ms']) }}–{{ $seconds($shot['tl_out_ms']) }} s</span>
                                @unless($shot['film'] ?? false)
                                    <span class="ph">{{ $shot['state'] ?? 'state null' }}</span>
                                @endunless
                                @foreach($shot['omitted_before'] ?? [] as $gap)
                                    <div class="d">Lược trước shot: {{ implode(', ', [...$gap['event_ids'], ...$gap['work_ids']]) }} — {{ $gap['reason'] }}</div>
                                @endforeach
                                @if($closesScene)
                                    @foreach(collect($shotPlan['omissions'] ?? [])->where('scene', $shot['scene'])->whereNull('before_shot') as $gap)
                                        <div class="d">Lược sau shot cuối của scene: {{ implode(', ', [...$gap['event_ids'], ...$gap['work_ids']]) }} — {{ $gap['reason'] }}</div>
                                    @endforeach
                                @endif
                                @foreach($shot['coverage_spans'] as $item)
                                    @if(isset($item['event_ids']))
                                        <div class="d">{{ $item['beat'] }} · sự kiện {{ implode(', ', $item['event_ids']) }}</div>
                                    @else
                                        <div class="d">{{ $item['beat'] }} · {{ $item['part'] }} · {{ $seconds($item['used_duration_ms']) }} s (clip {{ $item['clip_from_ms'] }}–{{ $item['clip_to_ms'] }} ms){{ $item['result_at_ms'] !== null ? ' · kết quả ở '.$item['result_at_ms'].' ms' : '' }}</div>
                                    @endif
                                @endforeach
                                @unless($shot['film'] ?? false)
                                    <div class="d">Render {{ $seconds($shot['render_duration_ms']) }} s · {{ $shot['mode'] }} · giữ {{ $shot['used_start_ms'] }}–{{ $shot['used_start_ms'] + $shot['used_duration_ms'] }} ms</div>
                                @endunless
                                <div class="d">Chủ thể: {{ $shot['camera']['target'] }}{{ $shot['camera']['target_part'] !== null ? ' '.$shot['camera']['target_part'] : '' }}</div>
                                @if($shot['parts_named'] !== [])<div class="d">Part: {{ implode('; ', array_map(static fn (array $item): string => $item['part'].' '.($item['name'] ?? '').' ('.($presentationLabels[$item['presentation']] ?? $item['presentation']).')', $shot['parts_named'])) }}</div>@endif
                                @foreach($shot['work_items'] ?? [] as $item)<div class="d">Công việc {{ $item['id'] }} · {{ $item['operation'] }}: {{ implode('; ', array_map(static fn (array $place): string => $place['part'].' '.$where[$place['start']].' → '.$where[$place['end']], $item['parts'])) }}</div>@endforeach
                                @if($shot['people'] !== [])<div class="d">Người: {{ implode('; ', array_map(static fn (array $person): string => $person['character'].' ('.(isset($person['framing']) ? $person['framing'].', mặt '.$person['face_visibility'] : $person['view']).')', $shot['people'])) }}</div>@endif
                                @foreach($shot['event_progress'] ?? [] as $progress)
                                    <div class="d">Tiến trình {{ $progress['event_id'] }}: {{ $progress['phase'] }} · {{ implode(', ', $progress['step_ids']) }}</div>
                                @endforeach
                                @if(isset($shot['composition']))
                                    @foreach(['primary_focus' => 'Tâm điểm', 'foreground' => 'Tiền cảnh', 'background' => 'Hậu cảnh', 'spatial_relationship' => 'Quan hệ không gian', 'depth_and_framing' => 'Chiều sâu và khung hình'] as $key => $label)
                                        @if($shot['composition'][$key] !== null)<div class="d">{{ $label }}: {{ $shot['composition'][$key] }}</div>@endif
                                    @endforeach
                                @endif
                                <div class="d">Khung đầu: {{ $shot['first_frame'] }}</div>
                                @if(isset($shot['action_timeline']))
                                    @foreach($shot['action_timeline'] as $beatStep)
                                        <div class="d">{{ $beatStep['start_ms'] }}–{{ $beatStep['end_ms'] }} ms{{ $beatStep['event_ids'] === [] ? '' : ' · '.implode(', ', $beatStep['event_ids']) }}{{ $beatStep['actor_ids'] === [] ? '' : ' · '.implode(', ', $beatStep['actor_ids']) }}: {{ $beatStep['action'] }} → {{ $beatStep['result'] }}</div>
                                    @endforeach
                                    @if(isset($shot['result']))<div class="d">Kết quả: {{ $shot['result'] }}</div>@endif
                                    @foreach($shot['camera']['path'] as $segment)
                                        <div class="d">Máy quay {{ $segment['start_ms'] }}–{{ $segment['end_ms'] }} ms · {{ $segment['move'] }} · {{ $segment['framing'] }}: {{ $segment['description'] }} — nhìn vào {{ $segment['look_at'] }}</div>
                                    @endforeach
                                    @foreach(($shot['film'] ?? false) ? [] : ['operating_start' => 'Vận hành lúc đầu', 'operating_end' => 'Vận hành lúc cuối'] as $key => $label)
                                        <div class="d">{{ $label }}: {{ $shot[$key]['vehicle_motion'] }} · máy {{ $shot[$key]['engine'] === null ? '—' : $shot[$key]['engine']['part_id'].' '.$shot[$key]['engine']['state'] }}{{ $shot[$key]['configurations'] === [] ? '' : ' · '.implode(', ', $shot[$key]['configurations']) }}{{ $shot[$key]['lights'] === [] ? '' : ' · đèn '.implode(', ', array_map(static fn (array $light): string => $light['light_id'].' '.$light['state'], $shot[$key]['lights'])) }}{{ $shot[$key]['support_refs'] === [] ? '' : ' · đỡ bởi '.implode(', ', $shot[$key]['support_refs']) }}</div>
                                    @endforeach
                                @else
                                    <div class="d">Hành động: {{ $shot['action'] }} → {{ $shot['result'] }}</div>
                                @endif
                                @if($shot['end_frame'] !== null)<div class="d">Khung cuối: {{ $shot['end_frame'] }}</div>@endif
                                @if($shot['continuity']['changes'] !== [])<div class="d">Thay đổi: {{ implode('; ', $shot['continuity']['changes']) }}</div>@endif
                                @if($shot['continuity']['carries'] !== [])<div class="d">Truyền sang shot sau: {{ implode('; ', $shot['continuity']['carries']) }}</div>@endif
                                <div class="d">Nền: {{ $shot['environment']['mode'] === 'background' ? $shot['environment']['background'] : ($shot['environment']['mode'] === 'unplated' ? 'không nền (unplated)' : 'yêu cầu nền: '.$shot['environment']['request']) }}</div>
                                @if(is_array($shot['transition_in']))<div class="d">Vào shot: {{ $shot['transition_in']['kind'] }}</div>@endif
                                @foreach($shot['cards'] as $card)<div class="d">Thẻ chữ {{ $card['type'] }}: "{{ $card['text'] }}" ({{ $card['from_ms'] }}–{{ $card['to_ms'] }} ms)</div>@endforeach
                                @if($shot['links']['match_from'] !== null || $shot['links']['motif'] !== null || $shot['links']['repeat_reason'] !== null)
                                    <div class="d">Liên kết: {{ implode(' · ', array_filter([$shot['links']['match_from'] !== null ? 'match từ '.$shot['links']['match_from'] : null, $shot['links']['motif'], $shot['links']['repeat_reason']])) }}</div>
                                @endif
                                @foreach($shot['assumptions'] as $assumption)<div class="d">Giả định: {{ $assumption }}</div>@endforeach
                                @foreach($shotNotes($shot['id'], $shotCheck) as $note)<div class="d" style="color:var(--vp-amber-fg)">{{ $note }}</div>@endforeach
                            </div>
                </div>
            @endforeach
        </div>
    @endif
    @endsection
    @if($shots !== null)
        <div class="vp-panel" id="shotsText" data-ajax-part>
            <div class="va-head">
                <span class="n">2</span>
                <b>KẾ HOẠCH SHOT</b>
                <em>Phase 7 — thiết kế cách quay từ bản chia scene đã duyệt; thời gian, nguồn và ảnh tham chiếu do code tính; prompt keyframe và prompt video do AI viết ở các màn sau</em>
                <span class="grow"></span>
                @if($shots['running'])
                    <button class="vp-btn sm" disabled>Đang lập…</button>
                @elseif($shots['pending'])
                    @include('video-projects.partials.task-pending', ['reset' => route('video-projects.shots-reset', $id), 'ajax' => true])
                @elseif($shots['stuck'])
                    <form method="POST" action="{{ route('video-projects.shots-reset', $id) }}" data-ajax-whole>
                        @csrf
                        <button class="vp-btn sm dg" data-busy="Đang reset…">Reset lượt bị kẹt</button>
                    </form>
                @elseif($shots['can_run'] || $shots['can_rewrite'])
                    <form method="POST" action="{{ route('video-projects.shots-write', $id) }}" id="shotsWriteForm" data-modal="confirmShotsWrite" data-ajax-whole onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ $shots['operation_id'] }}">
                        @if($shots['can_rewrite'])<input type="hidden" name="rewrite" value="1">@endif
                    </form>
                    <button type="button" class="vp-btn sm pri" data-toggle="modal" data-target="#confirmShotsWrite" data-busy="Đang lập shot…">{{ $shots['can_rewrite'] ? 'Tạo lại kế hoạch shot' : 'Tạo kế hoạch shot' }}</button>
                    @include('modal.confirm_action', [
                        'id' => 'confirmShotsWrite',
                        'form' => 'shotsWriteForm',
                        'content' => 'Gọi '.$shots['model'].' (effort '.$shots['effort'].') một lần để lập shot cho toàn phim từ bản chia scene đã duyệt — tác vụ này tính tiền. Bản đầu tiên đạt kiểm được tự duyệt; tạo lại giữ kế hoạch đang dùng còn hợp lệ và lưu bản mới để duyệt. Tác vụ này không tạo ảnh và không render.',
                        'detail' => 'Tối đa '.number_format((int) $shots['max_tokens'], 0, ',', '.').' token đầu ra, chờ tối đa '.$shots['timeout_minutes'].' phút; trả về dạng stream, tiến độ xem được khi tải lại trang.',
                    ])
                @else
                    <button class="vp-btn sm" disabled title="{{ $shots['run_error'] }}">Tạo kế hoạch shot</button>
                @endif
            </div>

            <div class="va-body">
                <div class="va-brief">
                    <div class="line"><span class="k">Nguồn</span><span class="v">bản chia scene đã duyệt và các nguồn nó ghim (kịch bản, bộ bối cảnh, thiết kế) @if($shots['prompt'] !== null) &middot; {{ $shots['prompt'] }} &middot; {{ $shots['model'] }} (effort {{ $shots['effort'] }}) @endif</span></div>
                    @if($shots['run_error'] !== null)
                        <div class="line"><span class="k">Chưa tạo được</span><span class="v" style="color:var(--vp-red)">{{ $shots['run_error'] }}</span></div>
                    @endif
                    @include('video-projects.partials.task-state', ['task' => $shots['task'], 'projectId' => $id])
                    @include('video-projects.partials.stream-state', ['stream' => $shots['stream']])
                    @if($shots['error'] !== null)
                        <div class="line"><span class="k">Lượt gần nhất lỗi</span><span class="v" style="color:var(--vp-red)">{{ $shots['error'] }}</span></div>
                    @endif
                    @if($shots['approved_error'] !== null)
                        <div class="line"><span class="k">Bản đã duyệt</span><span class="v" style="color:var(--vp-red)">{{ $shots['approved_error'] }}</span></div>
                    @endif
                    @if($shots['history'] !== [])
                        <div class="line"><span class="k">Các lượt</span><span class="v">
                            @foreach($shots['history'] as $row)
                                <a href="{{ route('video-projects.scene', ['id' => $id, 'shots' => $row['id']]) }}">rev {{ $row['revision'] }}</a>
                                {{ $row['status'] }}{{ $row['verdict'] ? ' · '.$row['verdict'] : '' }}{{ $row['check_version'] ? ' ('.$row['check_version'].')' : '' }}{{ $row['model_status'] ? ' · '.$row['model_status'] : '' }}{{ $row['revision_of'] !== null ? ' · sửa tay từ rev '.$row['revision_of'] : '' }}{{ $row['approved'] ? ' · đã duyệt' : '' }}{{ $row['stale'] === true ? ' · cần cập nhật' : '' }}{{ $row['cost_usd'] !== null ? ' · $'.number_format($row['cost_usd'], 3) : '' }}@if(! $loop->last) &middot; @endif
                            @endforeach
                        </span></div>
                    @endif
                    <div class="line"><span class="k">Chi phí render</span><span class="v" style="color:var(--vp-dim)">{{ $shots['cost_note'] }}</span></div>
                </div>

                @if($shotShown !== null)
                    <div class="va-lbl">
                        BẢN REV {{ $shotShown['revision'] }}
                        @if($shotShown['approved'])<span class="va-tag ok">ĐÃ DUYỆT</span>@endif
                        @if($shotShown['source_problem'] !== null)<span class="va-tag amber">CẦN CẬP NHẬT</span>@endif
                        @if($shotCheck !== null)<span class="va-tag {{ $shotCheck['verdict'] === 'PASS' ? 'ok' : 'dg' }}">RULE: {{ $shotCheck['verdict'] }}</span><span class="va-tag mute">STATUS: {{ $shotCheck['status'] ?? '—' }}</span><span class="va-tag mute">{{ $shotShown['approved'] ? 'Nội dung: đã chấp nhận' : 'Nội dung: người duyệt đánh giá' }}</span>@endif
                        @if($shotPlan !== null)<span class="va-tag mute">{{ count($shotPlan['shots']) }} SHOT</span>@endif
                        @foreach($shotShown['readiness'] as $state => $count)<span class="va-tag {{ $readinessLabels[$state][0] ?? 'mute' }}">{{ $count }} {{ $readinessLabels[$state][1] ?? $state }}</span>@endforeach
                        @if($shotShown['cost_usd'] !== null)<em>{{ $shotShown['tokens']['in'] }}/{{ $shotShown['tokens']['out'] }} token · ${{ number_format($shotShown['cost_usd'], 3) }}</em>@endif
                    </div>
                    @if($shotCheck !== null)
                        @include('video-projects.partials.check-versions', ['check' => $shotCheck, 'stored' => $shotShown['stored_check'] ?? null])
                    @endif
                    @if($shotShown['integrity_error'] !== null)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">Không dùng được bản này: {{ $shotShown['integrity_error'] }}</div>
                    @endif
                    @if($shotShown['source_problem'] !== null)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">Nguồn đã đổi — bản này giữ lại làm lịch sử và cần cập nhật: {{ $shotShown['source_problem'] }}</div>
                    @endif
                    @if($shotShown['derived_problem'] !== null)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">{{ $shotShown['derived_problem'] }}</div>
                    @endif
                    @if($shotShown['revised'] !== null)
                        <div class="va-lbl" style="font-weight:400">Bản sửa tay từ rev {{ $shotShown['revised']['revision'] }} (không gọi AI): {{ $shotShown['revised']['reason'] }}</div>
                        @foreach($shotShown['revised']['changes'] as $change)
                            <div class="va-lbl" style="font-weight:400;color:var(--vp-dim)">{{ $change['path'] }}: {{ $change['before'] }} → {{ $change['after'] }}</div>
                        @endforeach
                    @endif
                    @if($shotCheck !== null)
                        @if($shotCheck['error'] !== null)<div class="va-lbl" style="font-weight:400;color:var(--vp-red)">{{ $shotCheck['error'] }}</div>@endif
                        @foreach(array_merge($shotCheck['schema'], $shotCheck['issues']) as $issue)
                            <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">RULE: {{ $issue }}</div>
                        @endforeach
                        @include('video-projects.partials.check-findings', ['check' => $shotCheck])
                        @foreach($shotCheck['warnings'] as $warning)
                            <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">WARN: {{ $warning }}</div>
                        @endforeach
                    @endif
                    @if($shotShown['flags'] !== [])
                        <div class="va-lbl">GHI CHÚ CỦA MODEL (FLAGS — chưa được hệ thống kiểm chứng)</div>
                        @foreach($shotShown['flags'] as $flag)
                            <div class="va-lbl" style="font-weight:400">{{ $flag }}</div>
                        @endforeach
                    @endif
                    @if($shotShown['approvable'])
                        <form method="POST" action="{{ route('video-projects.shots-approve', $id) }}" id="shotsApproveForm" data-ajax-whole onsubmit="return vpLockForm(this)" style="margin-top:8px">
                            @csrf
                            <input type="hidden" name="stage_id" value="{{ $shotShown['id'] }}">
                            <input type="hidden" name="content_hash" value="{{ $shotShown['content_hash'] }}">
                            <input type="hidden" name="selection_version" value="{{ $shots['selection_version'] }}">
                            <input type="hidden" name="operation_id" value="{{ $shots['operation_id'] }}">
                            <button class="vp-btn sm pri" data-busy="Đang duyệt…">Duyệt kế hoạch shot</button>
                        </form>
                    @endif
                @endif
            </div>
            @yield('vsShotRows')
        </div>
    @endif
</div>
