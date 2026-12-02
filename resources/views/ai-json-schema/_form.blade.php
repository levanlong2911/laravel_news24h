<div class="row">
    <div class="col-md-4 form-group">
        <label for="schema-namespace-input">Namespace <span class="catalog-required">*</span></label>
        <input id="schema-namespace-input" name="namespace" value="{{ old('namespace', $schema?->namespace) }}" maxlength="64" pattern="[a-z][a-z0-9_\-]*" class="form-control catalog-code" placeholder="moto" required>
    </div>
    <div class="col-md-5 form-group">
        <label for="schema-key">Schema key <span class="catalog-required">*</span></label>
        <input id="schema-key" name="schema_key" value="{{ old('schema_key', $schema?->schema_key) }}" maxlength="64" pattern="[A-Za-z][A-Za-z0-9_.\-]*" class="form-control catalog-code" placeholder="MotoDesign" required>
    </div>
    <div class="col-md-3 form-group">
        <label for="schema-version">Version <span class="catalog-required">*</span></label>
        <input id="schema-version" name="version" value="{{ old('version', $editing ? $schema->version : ($schema ? '' : '1.0.0')) }}" maxlength="32" pattern="[0-9]+\.[0-9]+\.[0-9]+" class="form-control catalog-code" placeholder="MAJOR.MINOR.PATCH" required>
        <small class="text-muted">Ví dụ 1.2.0. Version phải chưa tồn tại với namespace và key này.</small>
    </div>
</div>
<div class="form-group">
    <label for="schema-name">Tên hiển thị <span class="catalog-required">*</span></label>
    <input id="schema-name" name="name" value="{{ old('name', $schema?->name) }}" maxlength="255" class="form-control" placeholder="Schema thiết kế motorcycle" required>
</div>
<div class="form-group">
    <div class="d-flex flex-wrap justify-content-between align-items-center catalog-toolbar mb-2">
        <label for="schema-content" class="mb-0">Nội dung JSON Schema <span class="catalog-required">*</span></label>
        <button type="button" class="btn btn-outline-primary btn-sm" data-check-json="schema-content" data-result="schema-json-result">Kiểm tra cú pháp JSON</button>
    </div>
    <textarea id="schema-content" name="schema_content" rows="24" class="form-control catalog-code catalog-editor" data-character-count="schema-count" spellcheck="false" required>
{{ old('schema_content', $schema?->schema_content ?? '') }}</textarea>
    <div class="text-right"><small id="schema-count" class="text-muted" aria-live="polite"></small></div>
    <div id="schema-json-result" role="status" aria-live="polite"></div>
    <small class="text-muted">Nội dung phải là một JSON object. Lưu ở đây chỉ tạo hoặc sửa bản nháp; chưa phát hành và chưa xác nhận tương thích với code.</small>
</div>
<div class="form-group">
    <label for="schema-change-note">Ghi chú thay đổi <span class="catalog-required">*</span></label>
    <textarea id="schema-change-note" name="change_note" rows="3" maxlength="2000" class="form-control" placeholder="Nêu mục đích và các trường thay đổi" required>{{ old('change_note', $editing ? $schema->change_note : '') }}</textarea>
</div>
