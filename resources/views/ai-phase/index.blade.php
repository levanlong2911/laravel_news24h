@extends('layouts.base', ['title' => 'Prompt phase video'])
@section('title', 'Prompt phase video')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between catalog-toolbar mb-3">
                <form method="GET" action="{{ route('ai-phase.index') }}" class="d-flex flex-wrap catalog-filters">
                    <div class="form-group">
                        <label for="phase-search">Tên hoặc mã phase</label>
                        <input id="phase-search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" class="form-control form-control-sm" placeholder="Ví dụ: phase-3">
                    </div>
                    <div class="form-group">
                        <label for="phase-category">Chủ đề</label>
                        <select id="phase-category" name="category_id" class="form-control form-control-sm">
                            <option value="">Tất cả chủ đề</option>
                            @foreach($topics as $topic)
                                <option value="{{ $topic->id }}" @selected(($filters['category_id'] ?? '') === (string) $topic->id)>{{ $topic->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="phase-code-filter">Mã phase chính xác</label>
                        <input id="phase-code-filter" name="phase_code" value="{{ $filters['phase_code'] ?? '' }}" maxlength="64" class="form-control form-control-sm" placeholder="phase-3">
                    </div>
                    <div class="form-group">
                        <label for="phase-status">Trạng thái</label>
                        <select id="phase-status" name="status" class="form-control form-control-sm">
                            <option value="">Tất cả</option>
                            <option value="draft" @selected(($filters['status'] ?? '') === 'draft')>Bản nháp</option>
                            <option value="published" @selected(($filters['status'] ?? '') === 'published')>Đã phát hành</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <button class="btn btn-primary btn-sm" type="submit">Tìm kiếm</button>
                        <a href="{{ route('ai-phase.index') }}" class="btn btn-outline-secondary btn-sm">Xóa bộ lọc</a>
                    </div>
                </form>
                <a href="{{ route('ai-phase.add') }}" class="btn btn-primary btn-sm align-self-end"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Thêm phase</a>
            </div>
            <p class="text-muted small">Mỗi dòng là một revision. Chọn “Tạo revision” để chỉnh sửa từ bản đó; nội dung đã lưu luôn được giữ lại.</p>
            <div class="table-responsive">
                <table class="table table-bordered table-striped mb-0">
                    <thead class="bg-th-blue"><tr><th>Phase</th><th>Chủ đề / Workflow</th><th>Revision</th><th>Trạng thái</th><th>Người tạo / Thời gian</th><th>Thao tác</th></tr></thead>
                    <tbody>
                        @forelse($list as $phase)
                            <tr>
                                <td><a href="{{ route('ai-phase.detail', $phase->id) }}" class="font-weight-bold">{{ $phase->name }}</a><div class="catalog-code text-muted">{{ $phase->phase_code }}</div></td>
                                <td>{{ $phase->category?->name ?? 'Chủ đề không còn tồn tại' }}<div class="catalog-code text-muted">{{ $phase->workflow_code }}</div></td>
                                <td><span class="badge badge-light">rev {{ $phase->revision }}</span></td>
                                <td>@include('ai-catalog.status', ['status' => $phase->status, 'current' => $phase->is_current])</td>
                                <td class="small">{{ $phase->created_by }}<div class="text-muted">{{ $phase->created_at?->format('d/m/Y H:i') }}</div></td>
                                <td class="catalog-actions">
                                    <a href="{{ route('ai-phase.detail', $phase->id) }}" class="btn btn-sm btn-outline-primary">Chi tiết</a>
                                    <a href="{{ route('ai-phase.update', $phase->id) }}" class="btn btn-sm btn-outline-warning">Tạo revision</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">Không có revision phù hợp. Thử đổi bộ lọc hoặc thêm phase mới.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-between">
            <span class="small text-muted">{{ $list->total() }} revision</span>
            {{ $list->links('pagination::bootstrap-4') }}
        </div>
    </div>
</div>
@endsection
