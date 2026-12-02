@extends('layouts.base', ['title' => 'Chi tiết prompt phase'])
@section('title', 'Chi tiết prompt phase')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between catalog-toolbar">
            <h4 class="mb-0">{{ $phase->name }} · rev {{ $phase->revision }}</h4>
            <div>
                <a href="{{ route('ai-phase.update', $phase->id) }}" class="btn btn-warning btn-sm">Tạo revision từ bản này</a>
                <a href="{{ route('ai-phase.index') }}" class="btn btn-outline-secondary btn-sm">Danh sách</a>
            </div>
        </div>
        <div class="card-body">
            <dl class="row catalog-meta">
                <dt class="col-md-2">Chủ đề</dt><dd class="col-md-4">{{ $phase->category?->name }}</dd>
                <dt class="col-md-2">Trạng thái</dt><dd class="col-md-4">@include('ai-catalog.status', ['status' => $phase->status, 'current' => $phase->is_current])</dd>
                <dt class="col-md-2">Workflow / Phase</dt><dd class="col-md-10"><code>{{ $phase->workflow_code }} / {{ $phase->phase_code }}</code></dd>
                <dt class="col-md-2">Người tạo</dt><dd class="col-md-4">{{ $phase->created_by }}</dd>
                <dt class="col-md-2">Thời gian tạo</dt><dd class="col-md-4">{{ $phase->created_at?->format('d/m/Y H:i:s') }}</dd>
                <dt class="col-md-2">Revision gốc</dt><dd class="col-md-10">@if($phase->based_on_id)<a href="{{ route('ai-phase.detail', $phase->based_on_id) }}">{{ $phase->based_on_id }}</a>@else Bản đầu tiên @endif</dd>
                <dt class="col-md-2">SHA-256 prompt</dt><dd class="col-md-10 catalog-code">{{ $phase->content_sha256 }}</dd>
                <dt class="col-md-2">Ghi chú</dt><dd class="col-md-10">{{ $phase->change_note }}</dd>
            </dl>
            <p class="small text-muted">Trạng thái trong thư viện không thay đổi release mà các project đã ghim. Revision này được giữ làm lịch sử.</p>
            <h5>Nội dung prompt</h5>
            <pre class="catalog-content catalog-code border rounded p-3 bg-light">{{ $phase->prompt_content }}</pre>
            <h5 class="mt-4">JSON Schema liên kết</h5>
            <div class="table-responsive">
                <table class="table table-bordered table-sm">
                    <thead class="bg-th-blue"><tr><th>Vai trò / Slot</th><th>Schema</th><th>JSON Pointer</th><th>Cách kiểm tra</th><th>Bắt buộc</th></tr></thead>
                    <tbody>
                        @forelse($phase->schemaLinks as $link)
                            <tr>
                                <td><code>{{ $link->role }} / {{ $link->slot_key }}</code></td>
                                <td><a href="{{ route('ai-json-schema.detail', $link->schema_id) }}">@if($link->schema){{ $link->schema->namespace }}/{{ $link->schema->schema_key.'@'.$link->schema->version }}@else{{ $link->schema_id }}@endif</a></td>
                                <td><code>{{ $link->data_pointer === '' ? '(toàn bộ câu trả lời)' : $link->data_pointer }}</code></td>
                                <td>{{ $link->validation_mode }}</td><td>{{ $link->is_required ? 'Có' : 'Không' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted text-center">Revision này chưa liên kết schema.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="card card-default">
        <div class="card-header"><h5 class="mb-0">Lịch sử revision · {{ $history->total() }} bản</h5></div>
        <div class="card-body table-responsive">
            <table class="table table-bordered table-striped">
                <thead class="bg-th-blue"><tr><th>Revision</th><th>Trạng thái</th><th>Ghi chú</th><th>Người tạo</th><th>Thời gian</th></tr></thead>
                <tbody>
                    @foreach($history as $revision)
                        <tr @if($revision->id === $phase->id) class="table-primary" @endif>
                            <td><a href="{{ route('ai-phase.detail', $revision->id) }}">rev {{ $revision->revision }}</a>@if($revision->id === $phase->id) <span class="small">(đang xem)</span>@endif</td>
                            <td>@include('ai-catalog.status', ['status' => $revision->status, 'current' => $revision->is_current])</td>
                            <td>{{ $revision->change_note }}</td><td>{{ $revision->created_by }}</td><td>{{ $revision->created_at?->format('d/m/Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            {{ $history->links('pagination::bootstrap-4') }}
        </div>
    </div>
</div>
@endsection
