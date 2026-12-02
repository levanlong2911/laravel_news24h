@php
    $chooseId = 'm3dChoose'.$shotId.substr($export['render_id'], 0, 8);
    $closed = is_array($clip['offer']) && ! $clip['offer']['available'];
@endphp
<form method="POST" action="{{ route('video-projects.clip-prompt-action', [$id, $shotId, 'settings']) }}" data-m3d-choose="{{ $shotId }}" onsubmit="return vpLockForm(this)" @if($lacking !== null) id="{{ $chooseId }}" data-modal="confirm{{ $chooseId }}" @endif>
    @csrf
    <input type="hidden" name="expected_revision" value="{{ $clip['revision'] }}">
    <input type="hidden" name="expected_source_stage" value="{{ $clip['stage']['id'] }}">
    <input type="hidden" name="expected_source_hash" value="{{ $clip['stage']['content_hash'] }}">
    <input type="hidden" name="motion_method" value="ai_video">
    <input type="hidden" name="input_mode" value="video_3d">
    <input type="hidden" name="source_3d_render_id" value="{{ $export['render_id'] }}">
    @if($lacking === null)
        <button class="vp-btn sm pri mref-wide" data-busy="Đang lưu…" @if($closed) disabled title="{{ $clip['offer']['reason'] }}" @endif>✓ Dùng video này làm đầu vào của clip AI</button>
    @else
        <input type="hidden" name="confirm_layout_only" value="1">
        <button type="button" class="vp-btn sm mref-wide" data-toggle="modal" data-target="#confirm{{ $chooseId }}" data-busy="Đang lưu…" @if($closed) disabled title="{{ $clip['offer']['reason'] }}" @endif>Dùng video chỉ camera và bố cục làm đầu vào…</button>
    @endif
</form>
@if($lacking !== null)
    @include('modal.confirm_action', ['id' => 'confirm'.$chooseId, 'form' => $chooseId,
        'content' => 'Video '.substr($export['render_id'], 0, 8).' của '.$shotId.' CHỈ CÓ CAMERA VÀ BỐ CỤC — chưa diễn: '.implode(', ', (array) ($export['reference']['unperformed'] ?? [])).'. Clip AI làm từ video này sẽ thiếu các hành động đó; shot không tính là đã diễn xong.',
        'detail' => 'Chỉ lưu thiết lập của shot (AI Video, đầu vào video_3d): không render, không gọi AI.',
        'agree' => 'Vẫn dùng video thiếu hành động'])
@endif
