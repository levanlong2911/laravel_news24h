@extends('layouts.base', ['title' => 'JSON Schema video'])
@section('title', 'JSON Schema video')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between catalog-toolbar mb-3">
                <form method="GET" action="{{ route('ai-json-schema.index') }}" class="d-flex flex-wrap catalog-filters">
                    <div class="form-group">
                        <label for="schema-search">Tên hoặc schema key</label>
                        <input id="schema-search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" class="form-control form-control-sm" placeholder="Ví dụ: MotoDesign">
                    </div>
                    <div class="form-group">
                        <label for="schema-namespace">Namespace</label>
                        <input id="schema-namespace" name="namespace" value="{{ $filters['namespace'] ?? '' }}" maxlength="64" class="form-control form-control-sm" placeholder="moto">
                    </div>
                    <div class="form-group">
                        <label for="schema-status">Trạng thái</label>
                        <select id="schema-status" name="status" class="form-control form-control-sm">
                            <option value="">Tất cả</option>
                            <option value="draft" @selected(($filters['status'] ?? '') === 'draft')>Bản nháp</option>
                            <option value="published" @selected(($filters['status'] ?? '') === 'published')>Đã phát hành</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <button type="submit" class="btn btn-primary btn-sm">Tìm kiếm</button>
                        <a href="{{ route('ai-json-schema.index') }}" class="btn btn-outline-secondary btn-sm">Xóa bộ lọc</a>
                    </div>
                </form>
                <a href="{{ route('ai-json-schema.add') }}" class="btn btn-primary btn-sm align-self-end"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Thêm schema</a>
            </div>
            <form id="schema-delete-form" method="POST" action="{{ route('ai-json-schema.delete') }}" data-schema-delete-form>
                @csrf
                @method('DELETE')
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 catalog-toolbar">
                    <span class="small text-muted">Chỉ chọn bản nháp trên trang này. Server giữ lại schema đang được liên kết hoặc tham chiếu.</span>
                    <button type="button" class="btn btn-outline-danger btn-sm" data-delete-selected data-toggle="modal" data-target="#schema-delete-confirm" disabled>Xóa bản nháp đã chọn (<span data-selected-count>0</span>)</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped mb-0">
                        <thead class="bg-th-blue"><tr>
                            <th class="text-center"><input type="checkbox" data-select-all aria-label="Chọn tất cả bản nháp trên trang"></th>
                            <th>Schema</th><th>Version</th><th>Trạng thái</th><th>Liên kết prompt</th><th>Người tạo / Thời gian</th><th>Thao tác</th>
                        </tr></thead>
                        <tbody>
                            @forelse($list as $schema)
                                <tr>
                                    <td class="text-center align-middle">
                                        @if($schema->status === \App\Models\AiJsonSchema::DRAFT)
                                            <input type="checkbox" name="ids[]" value="{{ $schema->id }}" aria-label="Chọn {{ $schema->schema_key }} version {{ $schema->version }}">
                                        @else
                                            <i class="fas fa-lock text-muted" title="Schema đã phát hành được giữ nguyên" aria-hidden="true"></i><span class="sr-only">Không thể xóa schema đã phát hành</span>
                                        @endif
                                    </td>
                                    <td><a href="{{ route('ai-json-schema.detail', $schema->id) }}" class="font-weight-bold">{{ $schema->name }}</a><div class="catalog-code text-muted">{{ $schema->namespace }}/{{ $schema->schema_key }}</div></td>
                                    <td><span class="badge badge-light">{{ $schema->version }}</span></td>
                                    <td>@include('ai-catalog.status', ['status' => $schema->status])</td>
                                    <td>{{ $schema->phase_links_count }}</td>
                                    <td class="small">{{ $schema->created_by }}<div class="text-muted">{{ $schema->created_at?->format('d/m/Y H:i') }}</div></td>
                                    <td class="catalog-actions">
                                        <a href="{{ route('ai-json-schema.detail', $schema->id) }}" class="btn btn-sm btn-outline-primary">Chi tiết</a>
                                        @if($schema->status === \App\Models\AiJsonSchema::DRAFT)
                                            <a href="{{ route('ai-json-schema.update', $schema->id) }}" class="btn btn-sm btn-outline-warning">Sửa bản nháp</a>
                                        @else
                                            <a href="{{ route('ai-json-schema.add', ['from' => $schema->id]) }}" class="btn btn-sm btn-outline-warning">Tạo version mới</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted py-4">Không có schema phù hợp. Thử đổi bộ lọc hoặc thêm schema mới.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-between">
            <span class="small text-muted">{{ $list->total() }} schema</span>
            {{ $list->links('pagination::bootstrap-4') }}
        </div>
    </div>
    @include('modal.confirm_action', [
        'id' => 'schema-delete-confirm',
        'form' => 'schema-delete-form',
        'content' => 'Xóa các bản nháp đã chọn trên trang này?',
        'detail' => 'Schema đã phát hành, đang được prompt liên kết hoặc schema khác tham chiếu sẽ được giữ lại.',
        'agree' => 'Xóa bản nháp',
    ])
</div>
@endsection
