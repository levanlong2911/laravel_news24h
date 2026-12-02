@if($status === \App\Models\AiPhase::PUBLISHED)
    <span class="badge badge-success">Đã phát hành</span>
@else
    <span class="badge badge-secondary">Bản nháp</span>
@endif
@if($current ?? false)
    <span class="badge badge-primary">Hiện hành thư viện</span>
@endif
