<div class="catalog-link-row" data-link-row>
    <div class="row">
        <div class="col-md-2 form-group">
            <label for="link-{{ $rowIndex }}-role">Vai trò</label>
            <select id="link-{{ $rowIndex }}-role" name="links[{{ $rowIndex }}][role]" class="form-control form-control-sm" required>
                @foreach(['output' => 'Đầu ra (output)', 'input' => 'Đầu vào (input)', 'lock' => 'Khóa (lock)', 'review' => 'Review'] as $roleValue => $roleLabel)
                    <option value="{{ $roleValue }}" @selected(($linkRow['role'] ?? 'output') === $roleValue)>{{ $roleLabel }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3 form-group">
            <label for="link-{{ $rowIndex }}-slot">Slot <span class="catalog-required">*</span></label>
            <input id="link-{{ $rowIndex }}-slot" name="links[{{ $rowIndex }}][slot_key]" value="{{ $linkRow['slot_key'] ?? '' }}" maxlength="64" pattern="[a-z][a-z0-9_]*" class="form-control form-control-sm catalog-code" placeholder="script" required>
        </div>
        <div class="col-md-7 form-group">
            <label for="link-{{ $rowIndex }}-schema">Schema <span class="catalog-required">*</span></label>
            <select id="link-{{ $rowIndex }}-schema" name="links[{{ $rowIndex }}][schema_id]" class="form-control form-control-sm" required>
                <option value="">Chọn schema và version</option>
                @if(!empty($linkRow['schema_id']) && !$schemas->contains('id', $linkRow['schema_id']))
                    <option value="{{ $linkRow['schema_id'] }}" selected>Schema đang liên kết: {{ $linkRow['schema_id'] }} (không có trong danh sách đã phát hành)</option>
                @endif
                @foreach($schemas as $schemaOption)
                    <option value="{{ $schemaOption->id }}" @selected(($linkRow['schema_id'] ?? '') === (string) $schemaOption->id)>{{ $schemaOption->namespace }}/{{ $schemaOption->schema_key.'@'.$schemaOption->version }} · {{ $schemaOption->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="row align-items-end">
        <div class="col-md-5 form-group mb-md-0">
            <label for="link-{{ $rowIndex }}-pointer">JSON Pointer</label>
            <input id="link-{{ $rowIndex }}-pointer" name="links[{{ $rowIndex }}][data_pointer]" value="{{ $linkRow['data_pointer'] ?? '' }}" maxlength="255" class="form-control form-control-sm catalog-code" placeholder="/data hoặc để trống">
        </div>
        <div class="col-md-3 form-group mb-md-0">
            <label for="link-{{ $rowIndex }}-mode">Cách kiểm tra</label>
            <select id="link-{{ $rowIndex }}-mode" name="links[{{ $rowIndex }}][validation_mode]" class="form-control form-control-sm" required>
                <option value="whole" @selected(($linkRow['validation_mode'] ?? 'whole') === 'whole')>Toàn bộ (whole)</option>
                <option value="each_item" @selected(($linkRow['validation_mode'] ?? '') === 'each_item')>Từng phần tử (each_item)</option>
            </select>
        </div>
        <div class="col-md-2 form-group mb-md-0">
            <input type="hidden" name="links[{{ $rowIndex }}][is_required]" value="0">
            <div class="form-check py-1">
                <input id="link-{{ $rowIndex }}-required" type="checkbox" name="links[{{ $rowIndex }}][is_required]" value="1" class="form-check-input" @checked($linkRow['is_required'] ?? true)>
                <label for="link-{{ $rowIndex }}-required" class="form-check-label">Bắt buộc</label>
            </div>
        </div>
        <div class="col-md-2 text-md-right mt-2 mt-md-0"><button type="button" class="btn btn-outline-danger btn-sm" data-remove-link>Bỏ liên kết</button></div>
    </div>
</div>
