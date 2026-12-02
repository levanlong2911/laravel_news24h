@if($phase === null)
    <div class="row">
        <div class="col-md-6 form-group">
            <label for="category-id">Chủ đề <span class="catalog-required">*</span></label>
            <select id="category-id" name="category_id" class="form-control" required>
                <option value="">Chọn chủ đề</option>
                @foreach($topics as $topic)
                    <option value="{{ $topic->id }}" @selected(old('category_id') === (string) $topic->id)>{{ $topic->name }} · {{ $topic->workflow_code }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-4 form-group">
            <label for="phase-code">Mã phase <span class="catalog-required">*</span></label>
            <input id="phase-code" name="phase_code" value="{{ old('phase_code') }}" class="form-control" maxlength="64" pattern="[a-z0-9][a-z0-9\-]*" placeholder="phase-3" required>
            <small class="text-muted">Chữ thường, số và dấu gạch ngang.</small>
        </div>
        <div class="col-md-2 form-group">
            <label for="sort-order">Thứ tự <span class="catalog-required">*</span></label>
            <input id="sort-order" type="number" name="sort_order" value="{{ old('sort_order', 0) }}" min="0" max="65535" class="form-control" required>
        </div>
    </div>
    <div class="form-group">
        <label for="phase-name">Tên hiển thị <span class="catalog-required">*</span></label>
        <input id="phase-name" name="name" value="{{ old('name') }}" maxlength="255" class="form-control" placeholder="Phase 3 — Thiết kế" required>
    </div>
@endif
<div class="form-group">
    <label for="prompt-content">Nội dung prompt <span class="catalog-required">*</span></label>
    <textarea id="prompt-content" name="prompt_content" rows="20" class="form-control catalog-code catalog-editor" data-character-count="prompt-count" spellcheck="false" required>
{{ old('prompt_content', $phase?->prompt_content ?? '') }}</textarea>
    <div class="text-right"><small id="prompt-count" class="text-muted" aria-live="polite"></small></div>
</div>
@include('ai-phase._links')
<div class="form-group">
    <label for="phase-change-note">Ghi chú thay đổi <span class="catalog-required">*</span></label>
    <textarea id="phase-change-note" name="change_note" rows="3" maxlength="2000" class="form-control" placeholder="Nêu lý do tạo hoặc thay đổi revision này" required>{{ old('change_note') }}</textarea>
</div>
