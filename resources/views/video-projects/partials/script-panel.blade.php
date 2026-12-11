    @php
        $step = $scriptStep;
        $shown = $step['shown'];
        $doc = $shown['document']['data'] ?? null;
        $check = $shown['check'] ?? null;
        $brief = $step['brief'];
        $storyFilm = $step['story_film'] ?? null;
        $twoStep = $step['two_step'] ?? null;
        $estimate = $twoStep['estimate'] ?? null;
        $estimateText = $estimate === null ? null : $estimate['ideas']['model'].' ≈ $'.number_format($estimate['ideas']['usd'], 3).' (nếu dùng hết trần token ra ≈ $'.number_format($estimate['ideas']['max_usd'], 3).') · '.$estimate['writer']['model'].' ≈ $'.number_format($estimate['writer']['usd'], 3).' (nếu dùng hết trần token ra ≈ $'.number_format($estimate['writer']['max_usd'], 3).') · tổng ≈ $'.number_format($estimate['total_usd'], 3).' (nếu dùng hết trần ≈ $'.number_format($estimate['total_max_usd'], 3).'); token vào ước theo độ dài chữ, không phải mức phí bảo đảm';
        $latestIdeas = $twoStep['latest_ideas'] ?? null;
        $progress = $twoStep === null ? null : ($twoStep['progress'] ?? ($shown !== null && $shown['approvable'] && ! $shown['selected'] ? 'Chờ duyệt' : null));
        $shownIdeasSet = $shown['ideas'] ?? null;
        $rewriteFrom = $shownIdeasSet !== null && ! $shownIdeasSet['missing'] && $shownIdeasSet['rewritable']
            ? ['id' => $shownIdeasSet['id'], 'revision' => $shownIdeasSet['revision']]
            : ($latestIdeas !== null && $latestIdeas['rewritable'] ? ['id' => $latestIdeas['id'], 'revision' => $latestIdeas['revision']] : null);
        $seconds = static fn (int $milliseconds): string => rtrim(rtrim(number_format($milliseconds / 1000, 1, ',', ''), '0'), ',');
        $filmLimit = $storyFilm === null ? null : (isset($storyFilm['duration_mode'])
            ? 'phim tối đa '.$seconds((int) $storyFilm['max_total_duration_ms']).' giây: thiết kế + lắp ráp '.$storyFilm['design_assembly_share_percent'].'%, ra mắt + chạy '.$storyFilm['reveal_ride_share_percent'].'% thời lượng thực'
            : 'phim '.$storyFilm['total_duration_ms'].' ms: thiết kế + lắp ráp '.$storyFilm['design_assembly_duration_ms'].' ms, ra mắt + chạy '.$storyFilm['reveal_ride_duration_ms'].' ms');
    @endphp

    <div class="vp-panel va-anchor" id="scriptPanel" data-ajax-part>
        <div class="va-head">
            <span class="n">6</span>
            <b>KỊCH BẢN PHIM</b>
            <em>Phase 4 — câu chuyện + kịch bản hình ảnh từ model sheet đã duyệt</em>
            <span class="grow"></span>
            @if($step['selection'] !== null && $step['selected_error'] === null)<span class="va-tag ok">Đang dùng: bản rev {{ collect($step['history'])->firstWhere('selected', true)['revision'] ?? '—' }}</span>
                <a class="vp-btn sm" href="{{ route('video-projects.locations', $project->id) }}">Phase 5 — Địa điểm →</a>@endif
            @if($step['running'])
                <button class="vp-btn sm" disabled>{{ $twoStep['progress'] ?? 'Đang viết' }}…</button>
            @elseif($step['pending'])
                @include('video-projects.partials.task-pending', ['reset' => route('video-projects.script-reset', $project->id)])
            @elseif($step['stuck'])
                <form method="POST" action="{{ route('video-projects.script-reset', $project->id) }}">
                    @csrf
                    <button class="vp-btn sm dg">Reset lượt bị kẹt</button>
                </form>
            @elseif($twoStep !== null && ($step['can_run'] || $step['can_rewrite']))
                @if($twoStep['continue'] !== null)
                    <form method="POST" action="{{ route('video-projects.script', $project->id) }}"
                          id="scriptContinueForm" data-modal="confirmScriptContinue" onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ $twoStep['operation_ids']['continue'] }}">
                        <input type="hidden" name="mode" value="continue">
                    </form>
                    <button type="button" class="vp-btn sm" data-toggle="modal" data-target="#confirmScriptContinue"
                            data-busy="Đang chạy…">Tiếp tục bước lỗi (tính phí)</button>
                    @include('modal.confirm_action', [
                        'id' => 'confirmScriptContinue',
                        'form' => 'scriptContinueForm',
                        'content' => $twoStep['continue'] === 'script'
                            ? 'Dùng lại bộ ý tưởng rev '.($latestIdeas['revision'] ?? '—').' đã đạt kiểm tra; chỉ gọi '.$twoStep['writer_model'].' chọn một ý tưởng và viết kịch bản — tác vụ này tính tiền.'
                            : 'Bước đề xuất ý tưởng lần trước lỗi: gọi '.$twoStep['ideas_model'].' đề xuất ba ý tưởng (dùng lại bộ cùng nguồn đã đạt nếu có) rồi '.$twoStep['writer_model'].' chọn và viết — tác vụ này tính tiền.',
                        'detail' => $estimateText === null ? '' : 'Dự toán: '.$estimateText.'.',
                    ])
                @endif
                <form method="POST" action="{{ route('video-projects.script', $project->id) }}"
                      id="scriptCreateForm" data-modal="confirmScriptCreate" onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $twoStep['operation_ids']['create'] }}">
                    <input type="hidden" name="mode" value="create">
                </form>
                <button type="button" class="vp-btn sm pri" data-toggle="modal" data-target="#confirmScriptCreate"
                        data-busy="Đang đề xuất ý tưởng…">Tạo kịch bản</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmScriptCreate',
                    'form' => 'scriptCreateForm',
                    'content' => 'Gọi '.$twoStep['ideas_model'].' đề xuất ba ý tưởng, rồi '.$twoStep['writer_model'].' chọn một và viết kịch bản — hai lượt gọi tính tiền. Bộ ý tưởng cùng thiết kế, brief, lịch sử, ràng buộc, prompt và model đã có thì dùng lại, không gọi lại bước đó; kịch bản cùng nguồn đã có cũng dùng lại. Bản đang dùng giữ nguyên đến khi duyệt bản mới.',
                    'detail' => ($estimateText === null ? '' : 'Dự toán: '.$estimateText.'. ').'Tối đa '.number_format((int) ($estimate['ideas']['max_output_tokens'] ?? 0), 0, ',', '.').' + '.number_format((int) ($estimate['writer']['max_output_tokens'] ?? 0), 0, ',', '.').' token đầu ra (tính cả phần suy nghĩ); tiến độ xem được khi tải lại trang.',
                ])
                <form method="POST" action="{{ route('video-projects.script', $project->id) }}"
                      id="scriptNewIdeasForm" data-modal="confirmScriptNewIdeas" onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $twoStep['operation_ids']['new_ideas'] }}">
                    <input type="hidden" name="mode" value="new_ideas">
                </form>
                <button type="button" class="vp-btn sm" data-toggle="modal" data-target="#confirmScriptNewIdeas"
                        data-busy="Đang đề xuất ý tưởng…">Tạo hướng ý tưởng mới (tính phí)</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmScriptNewIdeas',
                    'form' => 'scriptNewIdeasForm',
                    'content' => 'Gọi '.$twoStep['ideas_model'].' đề xuất BA Ý TƯỞNG MỚI (không dùng lại bộ cũ), rồi '.$twoStep['writer_model'].' chọn một và viết kịch bản — hai lượt gọi tính tiền. Bản đang dùng giữ nguyên đến khi duyệt bản mới.',
                    'detail' => $estimateText === null ? '' : 'Dự toán: '.$estimateText.'.',
                ])
                @if($rewriteFrom !== null)
                    @include('video-projects.partials.script-rewrite', [
                        'operationId' => $twoStep['operation_ids']['rewrite_script'],
                        'ideasStageId' => $rewriteFrom['id'],
                        'revision' => $rewriteFrom['revision'],
                        'writerModel' => $twoStep['writer_model'] ?? 'Sonnet',
                        'writerEstimate' => $estimate['writer'] ?? null,
                    ])
                @endif
            @elseif($step['can_run'] || $step['can_rewrite'])
                <form method="POST" action="{{ route('video-projects.script', $project->id) }}"
                      id="scriptWriteForm" data-modal="confirmScriptWrite" onsubmit="return vpLockForm(this)">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ $step['operation_id'] }}">
                    @if($step['can_rewrite'])<input type="hidden" name="rewrite" value="1">@endif
                </form>
                <button type="button" class="vp-btn sm pri" data-toggle="modal" data-target="#confirmScriptWrite"
                        data-busy="Đang viết…">{{ $step['can_rewrite'] ? 'Viết lại (tính phí)' : 'Viết kịch bản' }}</button>
                @include('modal.confirm_action', [
                    'id' => 'confirmScriptWrite',
                    'form' => 'scriptWriteForm',
                    'content' => $step['can_rewrite']
                        ? 'Gọi '.$step['model'].' viết một bản kịch bản MỚI cho cùng nguồn và prompt. Bản đang dùng và các bản cũ được giữ nguyên — tác vụ này tính tiền.'
                        : 'Gọi '.$step['model'].' viết câu chuyện và kịch bản hình ảnh từ bản thiết kế mà model sheet đã duyệt tham chiếu — tác vụ này tính tiền.',
                    'detail' => 'Tối đa '.number_format((int) $step['max_tokens'], 0, ',', '.').' token đầu ra (tính cả phần suy nghĩ), chờ tối đa '.$step['timeout_minutes'].' phút; trả về dạng stream, tiến độ xem được khi tải lại trang ở tab khác.',
                ])
            @else
                <button class="vp-btn sm" disabled title="{{ $step['run_error'] }}">{{ $twoStep !== null ? 'Tạo kịch bản' : 'Viết kịch bản' }}</button>
            @endif
        </div>

        <div class="va-body">
            <div class="va-brief">
                @if($step['run_error'] !== null)
                    <div class="line"><span class="k">Chưa viết được</span><span class="v" style="color:var(--vp-red)">{{ $step['run_error'] }}</span></div>
                @endif
                @if($brief !== null && $storyFilm !== null)
                    <div class="line"><span class="k">Brief</span><span class="v">{{ $filmLimit }} · {{ \App\Video\Moto\MotoScript::FILM_STORY_ASPECT_RATIO }} · {{ $brief['platform'] }}@if(($brief['tone_notes'] ?? '') !== '') · {{ $brief['tone_notes'] }}@endif</span></div>
                @elseif($brief !== null)
                    <div class="line"><span class="k">Brief</span><span class="v">{{ \App\Video\Moto\MotoPipelineRelease::cinematic($project) ? 'mỗi shot 3 s, không đặt tổng thời lượng' : $brief['video_length'].' s' }} · {{ $brief['aspect_ratio'] }} · {{ $brief['platform'] }}@if(($brief['tone_notes'] ?? '') !== '') · {{ $brief['tone_notes'] }}@endif</span></div>
                @endif
                @if($twoStep !== null)
                    <div class="line"><span class="k">Hai bước</span><span class="v">{{ $twoStep['ideas_model'] ?? '—' }} đề xuất ba ý tưởng → {{ $twoStep['writer_model'] ?? '—' }} chọn một và viết kịch bản</span></div>
                    @if($step['prompt'] !== null)
                        <div class="line"><span class="k">Prompt ý tưởng</span><span class="v">{{ $step['prompt'] }}</span></div>
                    @endif
                    <div class="line"><span class="k">Lịch sử phim</span><span class="v">Cùng chủ sở hữu, cùng workflow, tối đa 5 kịch bản đã duyệt — đọc và ghim khi bấm tạo</span></div>
                    @if($estimateText !== null)
                        <div class="line"><span class="k">Dự toán một lần tạo</span><span class="v">{{ $estimateText }} — {{ $twoStep['history_from_revision'] === null ? 'chưa tính lịch sử phim' : 'tính '.$twoStep['history_count'].' kịch bản lịch sử đã ghim ở lượt ý tưởng rev '.$twoStep['history_from_revision'] }}</span></div>
                    @endif
                    @if($progress !== null)
                        <div class="line"><span class="k">Tiến độ</span><span class="v">{{ $progress }}</span></div>
                    @endif
                @elseif($step['prompt'] !== null)
                    <div class="line"><span class="k">Prompt</span><span class="v">{{ $step['prompt'] }} · {{ $step['model'] }}</span></div>
                    <div class="line"><span class="k">Lịch sử kênh</span><span class="v">Tắt — chưa có nguồn xác định kênh, không so với phim khác</span></div>
                @endif
                @include('video-projects.partials.task-state', ['task' => $step['task'], 'projectId' => $project->id])
                @include('video-projects.partials.stream-state', ['stream' => $step['stream']])
                @if($step['error'] !== null)
                    <div class="line"><span class="k">Lượt gần nhất lỗi</span><span class="v" style="color:var(--vp-red)">{{ $step['error'] }}</span></div>
                @endif
                @if($latestIdeas !== null)
                    <div class="line"><span class="k">Ý tưởng rev {{ $latestIdeas['revision'] }}</span><span class="v">{{ $latestIdeas['status'] }}@if($latestIdeas['verdict'] !== null) · {{ $latestIdeas['verdict'] === 'PASS' ? 'đạt RULE' : 'chưa đạt RULE' }}@endif · {{ $latestIdeas['model'] ?? '—' }}@if($latestIdeas['provider_model'] !== null) ({{ $latestIdeas['provider_model'] }})@endif @if($latestIdeas['cost_usd'] !== null) · {{ $latestIdeas['tokens']['in'] }}/{{ $latestIdeas['tokens']['out'] }} token · ${{ number_format($latestIdeas['cost_usd'], 3) }}@endif</span></div>
                    @if($latestIdeas['error'] !== null)
                        <div class="line"><span class="k">Bước ý tưởng lỗi</span><span class="v" style="color:var(--vp-red)">{{ $latestIdeas['error'] }}</span></div>
                    @endif
                    @if($latestIdeas['problem'] !== null)
                        <div class="line"><span class="k">Bộ ý tưởng</span><span class="v" style="color:var(--vp-red)">{{ $latestIdeas['problem'] }} Không viết kịch bản từ bộ này.</span></div>
                    @elseif($latestIdeas['rewrite_problem'] !== null)
                        <div class="line"><span class="k">Bộ ý tưởng</span><span class="v" style="color:var(--vp-amber-fg)">Không còn phù hợp để viết lại dưới cấu hình hiện tại: {{ $latestIdeas['rewrite_problem'] }}</span></div>
                    @endif
                    @foreach($latestIdeas['warnings'] as $warning)
                        <div class="line"><span class="k">Cảnh báo ý tưởng</span><span class="v" style="color:var(--vp-amber-fg)">{{ $warning }}</span></div>
                    @endforeach
                    @if($latestIdeas['ideas'] !== [])
                        @include('video-projects.partials.script-ideas', ['ideas' => $latestIdeas['ideas'], 'selectedIdeaId' => null, 'label' => 'Ba ý tưởng rev '.$latestIdeas['revision']])
                    @endif
                @endif
                @if($step['selected_error'] !== null)
                    <div class="line"><span class="k">Bản đang chọn</span><span class="v" style="color:var(--vp-red)">rev {{ $step['selected_revision'] ?? '—' }} — {{ $step['selected_error'] }}</span></div>
                @endif
                @if($step['brief_form'] !== null)
                    @php
                        $briefValues = $step['brief_form']['values'];
                    @endphp
                    <details>
                        <summary class="va-lbl">Brief {{ $step['brief_form']['custom'] ? 'theo dự án' : 'mặc định' }} — sửa</summary>
                        <form method="POST" action="{{ route('video-projects.script-brief', $project->id) }}" onsubmit="return vpLockForm(this)">
                            @csrf
                            @if($storyFilm !== null)
                                <div class="line"><span class="k">Thời lượng</span><span class="v">Bản phát hành đặt {{ $filmLimit }}; kịch bản viết cho khung {{ \App\Video\Moto\MotoScript::FILM_STORY_ASPECT_RATIO }}, bước dựng đổi khung.</span></div>
                            @elseif(\App\Video\Moto\MotoPipelineRelease::cinematic($project))
                                <div class="line"><span class="k">Thời lượng</span><span class="v">Mỗi shot 3 s; tổng thời lượng cộng từ các shot. Mốc thời gian muốn cố định cho một shot ghi ở ô ghi chú bên dưới.</span></div>
                            @elseif($step['brief_form']['options']['video_length'][0] === $step['brief_form']['options']['video_length'][1])
                                <div class="line"><span class="k">Thời lượng</span><span class="v">{{ $step['brief_form']['options']['video_length'][0] }} s (phim final cố định)</span></div>
                            @else
                                <div class="line"><span class="k">Thời lượng (s)</span><span class="v"><input type="number" name="video_length" min="{{ $step['brief_form']['options']['video_length'][0] }}" max="{{ $step['brief_form']['options']['video_length'][1] }}" value="{{ $briefValues['video_length'] }}"></span></div>
                            @endif
                            <div class="line"><span class="k">Tỷ lệ khung</span><span class="v">
                                <select name="aspect_ratio">
                                    @foreach($step['brief_form']['options']['aspect_ratios'] as $ratio)
                                        <option value="{{ $ratio }}" @selected($ratio === $briefValues['aspect_ratio'])>{{ $ratio }}</option>
                                    @endforeach
                                </select>
                            </span></div>
                            <div class="line"><span class="k">Nền tảng</span><span class="v"><input type="text" name="platform" maxlength="{{ $step['brief_form']['options']['platform_max'] }}" value="{{ $briefValues['platform'] }}"></span></div>
                            @if(\App\Video\Moto\MotoPipelineRelease::cinematic($project))
                                <div class="line"><span class="k">Ghi chú · mốc thời gian của shot</span><span class="v"><textarea name="tone_notes" rows="6" maxlength="{{ $step['brief_form']['options']['tone_notes_max'] }}">{{ $briefValues['tone_notes'] }}</textarea></span></div>
                            @else
                                <div class="line"><span class="k">Giọng điệu</span><span class="v"><input type="text" name="tone_notes" maxlength="{{ $step['brief_form']['options']['tone_notes_max'] }}" value="{{ $briefValues['tone_notes'] }}"></span></div>
                            @endif
                            <div class="va-foot"><button type="submit" class="vp-btn sm" data-busy="Đang lưu…">Lưu brief</button></div>
                        </form>
                    </details>
                @endif
                @if($step['history'] !== [])
                    <div class="line"><span class="k">Các bản</span><span class="v">
                        @foreach($step['history'] as $row)
                            <a href="{{ route('video-projects.anchor', ['id' => $project->id, 'script' => $row['id']]) }}#scriptPanel">rev {{ $row['revision'] }}</a>
                            ({{ $row['status'] === 'succeeded' ? ($row['verdict'] === 'PASS' ? 'đạt' : 'chưa đạt') : $row['status'] }}{{ $row['model_status'] !== null && $row['model_status'] !== 'ok' ? ' · '.$row['model_status'] : '' }}{{ $row['revision_of'] !== null ? ' · sửa tay từ rev '.$row['revision_of'] : '' }}{{ $row['selected'] ? ' · đang dùng' : '' }}){{ $loop->last ? '' : ' ·' }}
                        @endforeach
                    </span></div>
                @endif
            </div>
        </div>

        @if($shown !== null)
            <div class="va-body" style="border-top:1px solid var(--vp-line)">
                <div class="va-lbl">
                    Bản rev {{ $shown['revision'] }}
                    @if($shown['selected'])<span class="va-tag ok">Đang dùng</span>@endif
                    @if($check !== null)
                        <span class="va-tag {{ $check['verdict'] === 'PASS' ? 'ok' : 'dg' }}">{{ $check['verdict'] === 'PASS' ? 'Đạt RULE' : ($check['verdict'] === 'FAIL' ? 'Chưa đạt RULE' : 'Chưa kiểm được') }}</span>
                        @if($shown['has_requirements'])<span class="va-tag dg">Chưa đủ điều kiện duyệt</span>@endif
                        @if($check['status'] !== null && $check['status'] !== 'ok')<span class="va-tag amber">status {{ $check['status'] }}</span>@endif
                        <span class="va-tag mute">JUDGE: chưa chạy</span>
                    @endif
                    @if($shown['cost_usd'] !== null)<em>{{ $shown['tokens']['in'] }}/{{ $shown['tokens']['out'] }} token · ${{ number_format($shown['cost_usd'], 3) }}</em>@endif
                </div>
                @if($check !== null)
                    @include('video-projects.partials.check-versions', ['check' => $check, 'stored' => $shown['stored_check'] ?? null])
                @endif

                @if($shown['integrity_error'] !== null)
                    <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">Không dùng được bản này: {{ $shown['integrity_error'] }}</div>
                @endif
                <div class="va-lbl" style="font-weight:400;color:{{ $shown['source_problem'] === null ? 'var(--vp-dim)' : 'var(--vp-red)' }}">Nguồn của bản rev {{ $shown['revision'] }}: {{ $shown['source_problem'] === null ? 'thiết kế và model sheet đang duyệt' : 'cũ — '.$shown['source_problem'] }}</div>
                @if($shown['duration'] !== null)
                    @php
                        $shownFilm = $shown['duration']['film'];
                    @endphp
                    <div class="va-lbl" style="font-weight:400">
                        Giới hạn: {{ isset($shownFilm['duration_mode']) ? 'tối đa '.$seconds((int) $shownFilm['max_total_duration_ms']).' giây' : 'đúng '.$seconds((int) $shownFilm['total_duration_ms']).' giây' }}
                        · Thời lượng bản viết: {{ $seconds($shown['duration']['total_ms']) }} giây
                        · Thiết kế + lắp ráp: {{ $seconds($shown['duration']['design_assembly_ms']) }} giây
                        · Reveal + vận hành: {{ $seconds($shown['duration']['reveal_ride_ms']) }} giây
                    </div>
                @endif
                @if($shown['ideas'] !== null)
                    @php
                        $shownIdeas = $shown['ideas'];
                        $chosenIdea = collect($shownIdeas['ideas'] ?? [])->firstWhere('id', $shownIdeas['selected_idea_id']);
                    @endphp
                    @if($shownIdeas['missing'])
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">Lượt ý tưởng {{ $shownIdeas['stage_id'] }} mà bản này viết từ đó không còn.</div>
                    @else
                        <div class="va-lbl" style="font-weight:400">Ý tưởng đã chọn: {{ $shownIdeas['selected_idea_id'] ?? '—' }}@if($chosenIdea !== null) — {{ $chosenIdea['title'] ?? '' }}@endif (từ bộ ý tưởng rev {{ $shownIdeas['revision'] }})</div>
                        @if($shownIdeas['rewrite_problem'] !== null)
                            <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">Bộ ý tưởng rev {{ $shownIdeas['revision'] }} không còn phù hợp để viết lại dưới cấu hình hiện tại: {{ $shownIdeas['rewrite_problem'] }}</div>
                        @endif
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-dim)">Chi phí: {{ $shownIdeas['model'] ?? '—' }}@if($shownIdeas['provider_model'] !== null) ({{ $shownIdeas['provider_model'] }})@endif ${{ number_format((float) ($shownIdeas['cost_usd'] ?? 0), 3) }} · {{ $shown['model'] ?? '—' }}@if($shown['provider_model'] !== null) ({{ $shown['provider_model'] }})@endif ${{ number_format((float) ($shown['cost_usd'] ?? 0), 3) }} · tổng ${{ number_format($shownIdeas['total_cost_usd'], 3) }}</div>
                        @include('video-projects.partials.script-ideas', ['ideas' => $shownIdeas['ideas'], 'selectedIdeaId' => $shownIdeas['selected_idea_id'], 'label' => 'Ba ý tưởng của bộ rev '.$shownIdeas['revision']])
                    @endif
                @endif
                @if($shown['revised'] !== null)
                    <div class="va-lbl" style="font-weight:400">Bản sửa tay từ rev {{ $shown['revised']['revision'] }} (không gọi AI): {{ $shown['revised']['reason'] }}</div>
                    @foreach($shown['revised']['changes'] as $change)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-dim)">{{ $change['path'] }}: {{ $change['before'] }} → {{ $change['after'] }}</div>
                    @endforeach
                @endif

                @if($check !== null)
                    @if($check['error'] !== null)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">{{ $check['error'] }}</div>
                    @endif
                    @foreach($check['schema'] as $line)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">Cấu trúc: {{ $line }}</div>
                    @endforeach
                    @foreach($check['issues'] as $line)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-red)">RULE: {{ $line }}</div>
                    @endforeach
                    @include('video-projects.partials.check-findings', ['check' => $check])
                    @foreach($check['warnings'] as $line)
                        <div class="va-lbl" style="font-weight:400;color:var(--vp-amber-fg)">WARN: {{ $line }}</div>
                    @endforeach
                @endif

                @if(is_array($doc) && in_array($shown['document']['format'] ?? null, [\App\Video\Moto\MotoContract::SCRIPT_FORMAT, \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V2, \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V3], true))
                    @php
                        $story = $doc['story'];
                        $eventful = in_array($shown['document']['format'] ?? null, [\App\Video\Moto\MotoContract::SCRIPT_FORMAT_V2, \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V3], true);
                    @endphp
                    <div class="va-brief">
                        @foreach(['theme' => 'Chủ đề', 'message' => 'Thông điệp', 'audience' => 'Khán giả', 'emotional_goal' => 'Cảm xúc'] as $key => $label)
                            @if(isset($story[$key]))
                                <div class="line"><span class="k">{{ $label }}</span><span class="v">{{ $story[$key] }}</span></div>
                            @endif
                        @endforeach
                        <div class="line"><span class="k">Logline</span><span class="v">{{ $story['logline'] }}</span></div>
                        <div class="line"><span class="k">Trục phim</span><span class="v">{{ $story['spine'] }}</span></div>
                        @if(is_array($story['client'] ?? null))
                            <div class="line"><span class="k">Khách {{ $story['client']['character'] }} · {{ $story['client']['want_beat'] }} → {{ $story['client']['change_beat'] }}</span><span class="v">Muốn: {{ $story['client']['want'] }} — Vì: {{ $story['client']['reason'] }} — Thay đổi: {{ $story['client']['change'] }}</span></div>
                        @endif
                        @if(is_array($story['motorcycle'] ?? null))
                            <div class="line"><span class="k">Chiếc xe · rõ hình ở {{ $story['motorcycle']['shape_beat'] }}</span><span class="v">{{ $story['motorcycle']['from'] }} → {{ $story['motorcycle']['to'] }}</span></div>
                        @endif
                        <div class="line"><span class="k">Hero</span><span class="v">{{ $story['hero_beat'] }}</span></div>
                        @foreach($story['obstacles'] as $obstacle)
                            <div class="line"><span class="k">{{ $obstacle['id'] }} · {{ $obstacle['problem_beat'] }} → {{ $obstacle['solution_beat'] }}</span><span class="v">{{ $obstacle['problem'] }} → {{ $obstacle['solution'] }}</span></div>
                        @endforeach
                        @foreach($story['loops'] as $motif)
                            <div class="line"><span class="k">Loop {{ $motif['plant'] }} → {{ $motif['payoff'] }}</span><span class="v">{{ $motif['motif'] }}</span></div>
                        @endforeach
                        @foreach($doc['characters'] as $name => $character)
                            @if(is_array($character))
                                <div class="line"><span class="k">{{ $character['id'] }} · {{ implode(', ', $character['role_ids']) }}</span><span class="v">{{ $character['description'] }}</span></div>
                            @else
                                <div class="line"><span class="k">{{ $name }}</span><span class="v">{{ $character }}</span></div>
                            @endif
                        @endforeach
                        @foreach($doc['shot_directives'] ?? [] as $directive)
                            <div class="line"><span class="k">{{ $directive['id'] }} · {{ implode(', ', $directive['beat_ids']) }}</span><span class="v">{{ implode(' · ', array_map(static fn (array $anchor): string => $anchor['event_id'].' '.$anchor['start_ms'].'–'.$anchor['end_ms'].' ms', $directive['event_anchors'])) }} — mở: {{ $directive['required_first_frame'] }} — kết: {{ $directive['required_end_frame'] }}</span></div>
                        @endforeach
                    </div>

                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead>
                                <tr><th>Beat</th><th>Hình</th><th>Địa điểm · thời điểm</th><th>Thiết kế · cấu hình</th><th>Tình huống</th><th>Âm thanh</th><th>Mối nối</th></tr>
                            </thead>
                            <tbody>
                                @foreach($doc['beats'] as $beat)
                                    <tr>
                                        <td><b>{{ $beat['id'] }}</b><br><span class="va-tag mute">{{ $beat['time_jump'] }}</span><br>hồi: {{ $beat['act'] }}@if(! $eventful)<br>s: {{ $beat['duration_s'] }}@endif<br>BS: {{ $beat['state'] ?? '—' }}@if(array_key_exists('checkpoint_start', $beat))<br>mốc: {{ $beat['checkpoint_start'] ?? '—' }} → {{ $beat['checkpoint_end'] ?? '—' }}@endif<br>hé lộ: {{ $beat['reveal'] }}</td>
                                        <td>{{ $beat['visual'] }}<br><em>{{ $beat['purpose'] }}</em><br><span class="va-tag mute">{{ implode(', ', $beat['on_screen']) ?: '—' }}</span>
                                            @foreach($beat['events'] ?? [] as $event)
                                                <br><b>{{ $event['id'] }}</b>{{ $event['character_ids'] === [] ? '' : ' ('.implode(', ', $event['character_ids']).')' }}: {{ $event['action'] }} → {{ $event['result'] }}
                                                <br><span style="color:var(--vp-dim)">{{ $event['operating_start']['vehicle_motion'] }}, máy {{ $event['operating_start']['engine']['state'] ?? '—' }}{{ $event['operating_start']['configurations'] === [] ? '' : ', '.implode(', ', $event['operating_start']['configurations']) }} → {{ $event['operating_end']['vehicle_motion'] }}, máy {{ $event['operating_end']['engine']['state'] ?? '—' }}{{ $event['operating_end']['configurations'] === [] ? '' : ', '.implode(', ', $event['operating_end']['configurations']) }}</span>
                                            @endforeach
                                        </td>
                                        <td>{{ $beat['location'] }} · {{ $beat['time_light'] }}</td>
                                        <td>{{ collect($beat['design_refs'])->map(fn ($id) => isset($shown['places'][$id]) ? $id.' '.$shown['places'][$id] : $id)->implode(', ') }}<br><em>{{ implode(', ', $beat['configurations']) ?: '—' }}</em><br>Đang dùng: {{ implode(', ', $beat['in_use'] ?? []) ?: '—' }}</td>
                                        <td>@if($beat['situation'] !== null){{ $beat['situation']['mode'] }} · máy {{ $beat['situation']['engine'] ?? '—' }} · chân chống {{ $beat['situation']['side_stand'] ?? '—' }} · {{ $beat['situation']['speed_kmh'] ?? '—' }} km/h · nghiêng {{ isset($beat['situation']['lean_angle_deg']) ? $beat['situation']['lean_angle_deg'].'°' : '—' }} · đường {{ ($beat['situation']['dry_road'] ?? null) === null ? '—' : ($beat['situation']['dry_road'] ? 'khô' : 'không khô') }} · quy trình {{ implode(', ', $beat['situation']['procedures'] ?? []) ?: '—' }}@else — @endif</td>
                                        <td>{{ implode(', ', $beat['sfx']) }}</td>
                                        <td>{{ $beat['link'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead><tr><th>Card</th><th>Beat</th><th>{{ $eventful ? 'Sự kiện' : 'Từ giây' }}</th><th>Loại</th><th>{{ $eventful ? 'Mã' : 's' }}</th><th>Nguồn</th></tr></thead>
                            <tbody>
                                @foreach($doc['text_cards'] as $card)
                                    <tr><td>{{ $card['text'] }}</td><td>{{ $card['beat'] }}</td><td>{{ $eventful ? ($card['event'] ?? '—') : $card['offset_s'] }}</td><td>{{ $card['type'] }}</td><td>{{ $eventful ? $card['id'] : $card['sec'] }}</td><td>{{ $card['source_ref'] ?? '—' }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="va-brief">
                        <div class="line"><span class="k">Nhạc</span><span class="v">{{ implode('–', $doc['music_brief']['bpm']) }} BPM · {{ implode(', ', $doc['music_brief']['instruments']) }}</span></div>
                        <div class="line"><span class="k">Năng lượng</span><span class="v">{{ $doc['music_brief']['energy'] }}</span></div>
                        <div class="line"><span class="k">Điểm nhấn</span><span class="v">{{ collect($doc['music_brief']['hits'])->map(fn ($h) => $h['moment'].' '.$h['beat'])->implode(' · ') }}</span></div>
                    </div>
                @elseif(is_array($doc) && ($shown['document']['format'] ?? null) === \App\Video\Moto\MotoContract::SCRIPT_FORMAT_V4)
                    @php
                        $story = $doc['story'];
                        $named = static fn (array $ids): string => collect($ids)->map(fn ($id) => isset($shown['places'][$id]) ? $id.' '.$shown['places'][$id] : $id)->implode(', ') ?: '—';
                    @endphp
                    <div class="va-brief">
                        <div class="line"><span class="k">Ý chính</span><span class="v">{{ $story['main_idea'] }}</span></div>
                        <div class="line"><span class="k">Logline</span><span class="v">{{ $story['logline'] }}</span></div>
                        <div class="line"><span class="k">Hero</span><span class="v">{{ $story['hero_beat'] }}</span></div>
                        <div class="line"><span class="k">Khép lại</span><span class="v">{{ $story['final_payoff'] }}</span></div>
                        @if(is_array($story['world'] ?? null))
                            @include('video-projects.partials.story-world', ['world' => $story['world']])
                        @endif
                        @foreach($doc['characters'] as $character)
                            <div class="line"><span class="k">{{ $character['id'] }} · {{ $character['role_id'] }}</span><span class="v">{{ $character['description'] }}</span></div>
                        @endforeach
                    </div>

                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead>
                                <tr><th>Beat</th><th>Mục đích · hình</th><th>Hành động → kết quả</th><th>Nhân vật</th><th>Bộ phận · tính năng</th><th>Chuyển cảnh</th><th>Âm thanh</th><th>Chữ</th></tr>
                            </thead>
                            <tbody>
                                @foreach($doc['beats'] as $beat)
                                    <tr>
                                        <td><b>{{ $beat['id'] }}</b><br>hồi: {{ $beat['act'] }}<br>{{ $beat['duration_ms'] }} ms</td>
                                        <td><em>{{ $beat['purpose'] }}</em><br>{{ $beat['visual_intent'] }}</td>
                                        <td>{{ $beat['action'] }} → {{ $beat['result'] }}</td>
                                        <td>{{ implode(', ', $beat['character_ids']) ?: '—' }}</td>
                                        <td>{{ $named($beat['part_refs']) }}<br><em>{{ $named($beat['feature_refs']) }}</em></td>
                                        <td>{{ $beat['transition_intent'] !== '' ? $beat['transition_intent'] : '—' }}</td>
                                        <td>{{ $beat['sound_intent'] }}</td>
                                        <td>{{ $beat['overlay_text'] !== '' ? $beat['overlay_text'] : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="va-brief">
                        <div class="line"><span class="k">Nhạc</span><span class="v">{{ $doc['music_brief'] }}</span></div>
                    </div>
                @elseif(is_array($doc))
                    @php
                        $story = $doc['story'];
                        $script = $doc['script'];
                    @endphp
                    <div class="va-brief">
                        <div class="line"><span class="k">Logline</span><span class="v">{{ $script['logline'] }}</span></div>
                        <div class="line"><span class="k">Trục phim</span><span class="v">{{ $story['spine'] }}</span></div>
                        <div class="line"><span class="k">Loại</span><span class="v">{{ $story['type'] }}</span></div>
                        @if($story['central_question'] !== null)
                            <div class="line"><span class="k">Câu hỏi trung tâm</span><span class="v">{{ $story['central_question'] }} — card “{{ $story['question_card'] }}”</span></div>
                            <div class="line"><span class="k">Cái giá</span><span class="v">{{ $story['stakes'] }}</span></div>
                        @endif
                        @if($story['countdown'] !== null)
                            <div class="line"><span class="k">Đếm ngược</span><span class="v">{{ $story['countdown'] }}</span></div>
                        @endif
                        <div class="line"><span class="k">Motif</span><span class="v">{{ $story['motifs']['visual'] }} · {{ $story['motifs']['sound'] }} · {{ $story['motifs']['first_last_rhyme'] }}</span></div>
                        @foreach($story['obstacles'] as $obstacle)
                            <div class="line"><span class="k">{{ $obstacle['id'] }} · {{ $obstacle['beat'] }}</span><span class="v">{{ $obstacle['problem'] }} → {{ $obstacle['sign'] }} → {{ $obstacle['action'] }} → {{ $obstacle['proof'] }}</span></div>
                        @endforeach
                        <div class="line"><span class="k">Loop</span><span class="v">{{ collect($story['loops'])->map(fn ($l) => $l['id'].': '.$l['plant'].' → '.$l['payoff'])->implode(' · ') }}</span></div>
                        @foreach($story['money_shots'] as $shot)
                            <div class="line"><span class="k">Money shot {{ $shot['beat'] }}</span><span class="v">{{ $shot['text'] }}{{ $shot['from_suggestions'] ? ' (từ gợi ý)' : '' }}</span></div>
                        @endforeach
                        @if(trim($story['notes']) !== '')
                            <div class="line"><span class="k">Ghi chú</span><span class="v">{{ $story['notes'] }}</span></div>
                        @endif
                        @foreach($doc['anchors']['character'] as $name => $anchor)
                            <div class="line"><span class="k">{{ $name }}</span><span class="v">{{ $anchor }}</span></div>
                        @endforeach
                    </div>

                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead>
                                <tr><th>Beat</th><th>Act</th><th>s</th><th>BS · H · cảm xúc</th><th>Hình</th><th>Âm thanh</th><th>Địa điểm · thời điểm · camera</th><th>Phòng</th><th>Mối nối · điều chỉnh</th></tr>
                            </thead>
                            <tbody>
                                @foreach($script['beats'] as $beat)
                                    <tr>
                                        <td><b>{{ $beat['id'] }}</b>@if($beat['progress'])<br><span class="va-tag mute">PROGRESS</span>@endif</td>
                                        <td>{{ $beat['act'] }}</td>
                                        <td>{{ $beat['target_sec'] }}</td>
                                        <td>{{ $beat['bs'] }} · {{ $beat['reveal'] }} · {{ $beat['emotion'] }}</td>
                                        <td>{{ $beat['visual'] }}<br><em>{{ $beat['purpose'] }} — {{ $beat['action'] }}</em></td>
                                        <td>{{ $beat['sound'] }}</td>
                                        <td>{{ $beat['location'] }} · {{ $beat['time_light'] }} · {{ $beat['camera_family'] }}</td>
                                        <td>{{ collect($beat['rooms'])->map(fn ($r) => $r['id'].' '.$r['set_state'])->implode(', ') }}</td>
                                        <td>{{ $beat['link'] ?? '—' }}@if($beat['adaptation'] !== null)<br><span class="va-tag amber">Điều chỉnh</span> {{ $beat['adaptation'] }}@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @php
                        $placeSeconds = collect($script['tour']['stops'])->groupBy('source_id')->map(fn ($stops) => $stops->sum('sec'));
                    @endphp
                    <div class="va-lbl">TOUR B14 <em>{{ collect($script['tour']['stops'])->sum('sec') }} s · {{ $placeSeconds->count() }} địa điểm</em></div>
                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead><tr><th>Địa điểm</th><th>s</th><th>Tổng địa điểm</th><th>Hình</th><th>Góc bare</th></tr></thead>
                            <tbody>
                                @foreach($script['tour']['stops'] as $stop)
                                    <tr>
                                        <td><b>{{ $stop['source_id'] }}</b>@if(isset($shown['places'][$stop['source_id']]))<br><em>{{ $shown['places'][$stop['source_id']] }}</em>@endif</td>
                                        <td>{{ $stop['sec'] }}</td>
                                        <td>{{ $placeSeconds[$stop['source_id']] }}</td>
                                        <td>{{ $stop['visual'] }}</td>
                                        <td>{{ $stop['match_bare_beat'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="vs-script-scroll">
                        <table class="vr-needs">
                            <thead><tr><th>Card</th><th>Beat</th><th>Loại</th><th>s</th></tr></thead>
                            <tbody>
                                @foreach($script['text_cards'] as $card)
                                    <tr><td>{{ $card['text'] }}</td><td>{{ $card['beat'] }}</td><td>{{ $card['type'] }}</td><td>{{ $card['sec'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="va-brief">
                        <div class="line"><span class="k">Nhạc</span><span class="v">{{ $script['music_brief']['length'] }} s · {{ implode('–', $script['music_brief']['bpm']) }} BPM · {{ implode(' · ', $script['music_brief']['sections']) }}</span></div>
                        @foreach($script['sfx_plan'] as $sfx)
                            <div class="line"><span class="k">SFX {{ $sfx['beat'] }}</span><span class="v">{{ implode(', ', $sfx['sfx']) }}</span></div>
                        @endforeach
                    </div>
                @endif

                @if($shown['approvable'] && ! $shown['selected'])
                    <form method="POST" action="{{ route('video-projects.script-approve', $project->id) }}" onsubmit="return vpLockForm(this)">
                        @csrf
                        <input type="hidden" name="stage_id" value="{{ $shown['id'] }}">
                        <input type="hidden" name="content_hash" value="{{ $shown['content_hash'] }}">
                        <input type="hidden" name="selection_version" value="{{ $step['selection_version'] }}">
                        <input type="hidden" name="operation_id" value="{{ $step['operation_id'] }}">
                        <div class="va-foot">
                            <button type="submit" class="vp-btn sm pri" data-busy="Đang duyệt…">Duyệt và dùng bản này</button>
                        </div>
                    </form>
                @elseif($check !== null && ! $shown['approvable'])
                    <div class="va-lbl" style="font-weight:400;color:var(--vp-dim)">Bản này chỉ để xem: chỉ bản status ok, đạt RULE và viết từ nguồn đang duyệt mới duyệt được.</div>
                @endif
            </div>
        @endif
    </div>
