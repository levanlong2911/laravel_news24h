@extends('layouts.base', ['title' => 'Thêm JSON Schema'])
@section('title', 'Thêm JSON Schema')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header"><h4 class="mb-0">{{ $source ? 'Tạo version schema mới' : 'Tạo schema nháp' }}</h4></div>
        <div class="card-body">
            @if($source)
                <div class="alert alert-info py-2">Nội dung được sao chép từ <a href="{{ route('ai-json-schema.detail', $source->id) }}">{{ $source->namespace }}/{{ $source->schema_key }} version {{ $source->version }}</a>. Nhập version mới; bản nguồn được giữ nguyên.</div>
                @if(!empty($source->dependencies))
                    <div class="alert alert-warning py-2">Bản nguồn có dependency. Form này chỉ sao chép nội dung JSON; các liên kết dependency chưa được sao chép. Bản mới chỉ được lưu nháp.</div>
                @endif
            @endif
            <form method="POST" action="{{ route('ai-json-schema.add') }}">
                @csrf
                @include('ai-json-schema._form', ['editing' => false, 'schema' => $source])
                <div class="catalog-form-footer">
                    <button type="submit" class="btn btn-primary">Lưu bản nháp</button>
                    <a href="{{ route('ai-json-schema.index') }}" class="btn btn-outline-secondary">Quay lại danh sách</a>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
