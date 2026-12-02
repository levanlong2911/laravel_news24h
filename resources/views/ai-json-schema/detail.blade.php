@extends('layouts.base', ['title' => 'Chi tiết JSON Schema'])
@section('title', 'Chi tiết JSON Schema')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between catalog-toolbar">
            <h4 class="mb-0">{{ $schema->name }} · {{ $schema->version }}</h4>
            <div class="catalog-form-footer">
                @if($schema->status === \App\Models\AiJsonSchema::DRAFT)
                    <a href="{{ route('ai-json-schema.update', $schema->id) }}" class="btn btn-warning btn-sm">Sửa bản nháp</a>
                @endif
                <a href="{{ route('ai-json-schema.add', ['from' => $schema->id]) }}" class="btn btn-outline-primary btn-sm">Tạo version mới</a>
                <a href="{{ route('ai-json-schema.index') }}" class="btn btn-outline-secondary btn-sm">Danh sách</a>
            </div>
        </div>
        <div class="card-body">
            @if($schema->status === \App\Models\AiJsonSchema::PUBLISHED)
                <div class="alert alert-info py-2">Schema đã phát hành được giữ nguyên. Chọn “Tạo version mới” để chuẩn bị thay đổi.</div>
            @endif
            <dl class="row catalog-meta">
                <dt class="col-md-2">Namespace / Key</dt><dd class="col-md-4 catalog-code">{{ $schema->namespace }}/{{ $schema->schema_key }}</dd>
                <dt class="col-md-2">Trạng thái</dt><dd class="col-md-4">@include('ai-catalog.status', ['status' => $schema->status])</dd>
                <dt class="col-md-2">ID bản ghi</dt><dd class="col-md-10 catalog-code">{{ $schema->id }}</dd>
                <dt class="col-md-2">$id trong JSON</dt><dd class="col-md-10 catalog-code">{{ $schema->json_schema_id ?? 'Chưa khai báo' }}</dd>
                <dt class="col-md-2">Dialect ($schema)</dt><dd class="col-md-10 catalog-code">{{ $schema->json_schema_dialect ?? 'Chưa khai báo' }}</dd>
                <dt class="col-md-2">SHA-256 JSON</dt><dd class="col-md-10 catalog-code">{{ $schema->schema_sha256 }}</dd>
                <dt class="col-md-2">Người tạo</dt><dd class="col-md-4">{{ $schema->created_by }}</dd>
                <dt class="col-md-2">Thời gian tạo</dt><dd class="col-md-4">{{ $schema->created_at?->format('d/m/Y H:i:s') }}</dd>
                <dt class="col-md-2">Ghi chú</dt><dd class="col-md-10">{{ $schema->change_note }}</dd>
            </dl>
            <h5>Nội dung JSON Schema</h5>
            <pre class="catalog-content catalog-code border rounded p-3 bg-light">{{ $schema->schema_content }}</pre>
            <h5 class="mt-4">Dependency đã lưu</h5>
            <div class="table-responsive">
                <table class="table table-bordered table-sm">
                    <thead class="bg-th-blue"><tr><th>URI tham chiếu</th><th>Schema ID</th></tr></thead>
                    <tbody>
                        @forelse(($schema->dependencies ?? []) as $uri => $dependencyId)
                            <tr><td class="catalog-code catalog-meta">{{ $uri }}</td><td class="catalog-code catalog-meta"><a href="{{ route('ai-json-schema.detail', $dependencyId) }}">{{ $dependencyId }}</a></td></tr>
                        @empty
                            <tr><td colspan="2" class="text-muted text-center">Chưa có dependency được lưu.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <h5 class="mt-4">Revision prompt đang liên kết · {{ $schema->phase_links_count }} liên kết</h5>
            @if($schema->phase_links_count > $schema->phaseLinks->count())
                <p class="small text-muted">Hiển thị {{ $schema->phaseLinks->count() }} liên kết mới nhất trong tổng số {{ $schema->phase_links_count }}.</p>
            @endif
            <div class="table-responsive">
                <table class="table table-bordered table-striped table-sm">
                    <thead class="bg-th-blue"><tr><th>Chủ đề</th><th>Phase / Revision</th><th>Vai trò / Slot</th><th>Trạng thái prompt</th></tr></thead>
                    <tbody>
                        @forelse($schema->phaseLinks as $link)
                            <tr>
                                <td>{{ $link->phase?->category?->name }}</td>
                                <td><a href="{{ route('ai-phase.detail', $link->phase_id) }}">{{ $link->phase?->phase_code }} · rev {{ $link->phase?->revision }}</a></td>
                                <td class="catalog-code">{{ $link->role }} / {{ $link->slot_key }}</td>
                                <td>@if($link->phase)@include('ai-catalog.status', ['status' => $link->phase->status, 'current' => $link->phase->is_current])@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-muted text-center">Chưa có revision prompt liên kết schema này.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
