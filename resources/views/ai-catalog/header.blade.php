<div class="card card-default mb-3">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between">
        <div class="mb-2 mb-md-0">
            <strong>Thư viện cấu hình AI cho video</strong>
            <div class="text-muted small">Quản lý prompt theo chủ đề và các phiên bản JSON Schema. Lưu bản nháp chưa thay đổi cấu hình đang chạy.</div>
        </div>
        <nav class="btn-group" aria-label="Thư viện cấu hình AI">
            <a href="{{ route('ai-phase.index') }}" class="btn btn-sm {{ $route === 'ai-phase' ? 'btn-primary' : 'btn-outline-primary' }}" @if($route === 'ai-phase') aria-current="page" @endif>Prompt phase</a>
            <a href="{{ route('ai-json-schema.index') }}" class="btn btn-sm {{ $route === 'ai-json-schema' ? 'btn-primary' : 'btn-outline-primary' }}" @if($route === 'ai-json-schema') aria-current="page" @endif>JSON Schema</a>
        </nav>
    </div>
</div>
