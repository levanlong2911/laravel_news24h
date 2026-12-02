@extends('layouts.base', ['title' => 'Sửa JSON Schema nháp'])
@section('title', 'Sửa JSON Schema nháp')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header"><h4 class="mb-0">{{ $schema->namespace }}/{{ $schema->schema_key }} · {{ $schema->version }}</h4></div>
        <div class="card-body">
            <div class="alert alert-info py-2">Bạn đang sửa bản nháp. Nếu người khác đã lưu sau khi bạn mở trang, hệ thống từ chối ghi đè. Khi có xung đột, sao chép phần đang sửa rồi <a href="{{ route('ai-json-schema.update', $schema->id) }}">tải lại bản mới nhất</a>.</div>
            <form method="POST" action="{{ route('ai-json-schema.update', $schema->id) }}">
                @csrf
                <input type="hidden" name="expected_stamp" value="{{ old('expected_stamp', $schema->draftStamp()) }}">
                @include('ai-json-schema._form', ['editing' => true])
                <div class="catalog-form-footer">
                    <button type="submit" class="btn btn-primary">Lưu bản nháp</button>
                    <a href="{{ route('ai-json-schema.detail', $schema->id) }}" class="btn btn-outline-secondary">Quay lại chi tiết</a>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
