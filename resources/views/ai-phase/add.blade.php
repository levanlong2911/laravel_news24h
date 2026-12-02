@extends('layouts.base', ['title' => 'Thêm prompt phase'])
@section('title', 'Thêm prompt phase')
@include('ai-catalog.assets')
@section('content')
<div class="container-fluid ai-catalog">
    @include('ai-catalog.header')
    @include('ai-catalog.feedback')
    <div class="card card-default">
        <div class="card-header"><h4 class="mb-0">Tạo bản nháp đầu tiên của phase</h4></div>
        <div class="card-body">
            <p class="text-muted">Chọn chủ đề đã cấu hình workflow. Nếu phase đã tồn tại, mở revision đó và chọn “Tạo revision”.</p>
            @if($topics->isEmpty())
                <div class="alert alert-warning">Chưa có chủ đề hỗ trợ workflow. Cần cấu hình chủ đề trước khi tạo phase.</div>
            @endif
            <form method="POST" action="{{ route('ai-phase.add') }}">
                @csrf
                @include('ai-phase._form', ['phase' => null])
                <div class="catalog-form-footer">
                    <button type="submit" class="btn btn-primary" @disabled($topics->isEmpty())>Lưu bản nháp</button>
                    <a href="{{ route('ai-phase.index') }}" class="btn btn-outline-secondary">Quay lại danh sách</a>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
