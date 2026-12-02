@php
    $linkRows = [];
    if (session()->hasOldInput('links_sent')) {
        $linkRows = old('links', []) ?? [];
    } elseif ($phase !== null) {
        $linkRows = $phase->schemaLinks->map->only(['role', 'slot_key', 'schema_id', 'data_pointer', 'validation_mode', 'is_required'])->all();
    }
    $linkRows = is_array($linkRows) ? array_values($linkRows) : [];
@endphp
<fieldset class="mb-4" data-link-editor>
    <legend class="h5">JSON Schema liên kết</legend>
    <p class="text-muted small">Chọn schema đã phát hành cho từng vai trò và slot. Các liên kết được lưu cùng revision prompt. Bỏ hết các dòng để tạo revision không có liên kết.</p>
    <input type="hidden" name="links_sent" value="1">
    <div data-link-rows>
        @foreach($linkRows as $linkRow)
            @include('ai-phase._link-row', ['rowIndex' => $loop->index, 'linkRow' => is_array($linkRow) ? $linkRow : []])
        @endforeach
    </div>
    <template>
        @include('ai-phase._link-row', ['rowIndex' => '__INDEX__', 'linkRow' => []])
    </template>
    <button type="button" class="btn btn-outline-primary btn-sm" data-add-link><i class="fas fa-plus mr-1" aria-hidden="true"></i>Thêm liên kết schema</button>
    <a href="{{ route('ai-json-schema.index', ['status' => 'published']) }}" class="btn btn-link btn-sm" target="_blank" rel="noopener">Xem thư viện schema <span class="sr-only">(mở tab mới)</span></a>
    @if($schemas->isEmpty())
        <div class="text-muted small mt-2">Chưa có schema đã phát hành để chọn. Bạn vẫn có thể lưu prompt nháp.</div>
    @endif
</fieldset>
