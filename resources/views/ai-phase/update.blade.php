@extends('layouts.base', ['title' => 'Tạo revision prompt'])
@section('title', 'Tạo revision prompt')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header"><h4 class="mb-0">{{ $phase->name }} · từ revision {{ $phase->revision }}</h4></div>
        <div class="card-body">
            <div class="alert alert-info py-2">Mỗi lần lưu tạo một revision nháp mới từ revision {{ $phase->revision }}. Bản gốc và cấu hình đang chạy được giữ nguyên.</div>
            <p class="catalog-meta"><strong>{{ $phase->category?->name }}</strong> · <code>{{ $phase->workflow_code }}</code> · <code>{{ $phase->phase_code }}</code></p>
            <form method="POST" action="{{ route('ai-phase.update', $phase->id) }}">
                @csrf
                @include('ai-phase._form')
                <div class="catalog-form-footer">
                    <button type="submit" class="btn btn-primary">Lưu revision mới</button>
                    <a href="{{ route('ai-phase.detail', $phase->id) }}" class="btn btn-outline-secondary">Quay lại bản gốc</a>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
