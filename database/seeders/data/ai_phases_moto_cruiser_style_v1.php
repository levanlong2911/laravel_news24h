<?php

/**
 * The two prompt revisions of the moto release moto-current-db-20261210-cruiser-v1 and their schema links: Phase 2
 * revision 8 (from revision 7) and Phase 3 revision 23 (from revision 22). Every link of the base revision is copied
 * with a new id and the new phase_id; schema, role, slot, pointer, validation mode and required stay those of the base.
 * No schema is created or changed. The new revisions are stored as published history (is_current 0): the release pins
 * them by id and content hash, so no stored row — the current flag of revision 7 and 22 included — is changed.
 * Loaded by MotoCruiserStyleSeeder after the baseline data file, and by AiPhaseSeeder with every ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-10 12:00:00';
    $release = 'moto-current-db-20261210-cruiser-v1';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/'.$release.'/';
    $read = static function (string $file) use ($dir, $release): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto release '.$release.': '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
    };
    $phase = static function (string $id, string $code, int $revision, string $name, int $sortOrder, string $file, string $basedOnId, string $note) use ($read, $at): array {
        $prompt = $read($file);

        return [
            'category' => 'moto',
            'id' => $id,
            'workflow_code' => 'harley_custom_v1',
            'phase_code' => $code,
            'revision' => $revision,
            'kind' => 'phase',
            'name' => $name,
            'sort_order' => $sortOrder,
            'prompt_content' => $prompt,
            'content_sha256' => hash('sha256', $prompt),
            'needs' => null,
            'parallel_with' => null,
            'stop' => null,
            'status' => 'published',
            'is_current' => 0,
            'based_on_id' => $basedOnId,
            'source_file' => null,
            'source_section_key' => null,
            'change_note' => $note,
            'created_by' => 'db:seed AiPhaseSeeder',
            'created_at' => $at,
            'published_at' => $at,
        ];
    };
    $link = static fn (string $id, string $phaseId, string $schemaId, string $role, string $slot): array => [
        'id' => $id,
        'phase_id' => $phaseId,
        'schema_id' => $schemaId,
        'role' => $role,
        'slot_key' => $slot,
        'data_pointer' => '',
        'validation_mode' => 'whole',
        'is_required' => 1,
        'created_at' => $at,
    ];

    $dnaBase = '85674279-bf65-4102-8f79-31c40ec949a7';
    $designBase = '93e8b8e1-6d76-48c0-bdb2-11fa9df3370f';
    $dna = 'b4817178-5006-49cd-8366-9eaaf59ed919';
    $design = 'bdfd3227-dc6a-49f6-ab2a-db43dc909ee8';
    $dnaApiOutput = '65896df5-4568-4cc4-aa90-5b1c0e08da82';
    $dnaOutput = 'c8514b0c-c340-4d94-bbd0-eaced2c9f259';
    $designSchema = '9756381d-19ac-458d-80d8-201cebedbc88';

    return [
        'schemas' => [],
        'phases' => [
            $phase($dna, 'phase-2', 8, 'Phase 2 — Custom Motorcycle Design DNA, a muscular cruiser chosen among directions and readable on film', 2, 'phase-2-rev8.md', $dnaBase,
                'Phase 2 moto revision 8 (release moto-current-db-20261210-cruiser-v1; nền là revision 7; đầu vào moto-dna-input-v3, format moto-dna-v2, schema MotoDna@2.0.0 và MotoDnaApiOutput@1.0.0 giữ nguyên): viết lại tại chỗ các đoạn quyết định phong cách — thứ tự ưu tiên brief rồi định hướng cruiser của release; họ hình dáng cruiser cơ bắp thấp, dài, khối cong; so sánh ba hướng trong họ này; phát triển chủ đề; bánh sau có thể tích, mục tiêu concept 240–280 mm; must_avoid giữ nguyên tổ hợp, không cấm thành phần phổ biến; departures không thu nhỏ bánh hay đổi khối cong; câu tự review về lịch sử concept. Không thêm phụ lục.'),
            $phase($design, 'phase-3', 23, 'Phase 3 — The finished custom motorcycle and its three roles (Harley-Davidson custom)', 3, 'phase-3-rev23.md', $designBase,
                'Phase 3 moto revision 23 (release moto-current-db-20261210-cruiser-v1; nền là revision 22; moto-design-input-v2, moto-design-v4, MotoDesign@4.1.0 giữ nguyên): chỉ sửa hai quy tắc — thay "Never use a figure of the source bike" bằng chọn kích thước độc lập có basis (kích thước phổ biến có thể trùng nguồn, số của nguồn không phải thông số đã kiểm chứng); giữ phạm vi điều cấm của DNA (tổ hợp vẫn là tổ hợp, không tách thành cấm từng thành phần), tỷ lệ nhất quán giữa specs, extents, mô tả, identity rules, mâu thuẫn ghi source issue.'),
        ],
        'links' => [
            $link('b317b4aa-eccc-4b33-9737-87316b3b767e', $dna, $dnaApiOutput, 'input', 'api_output_template'),
            $link('7a3021fa-95d7-413d-bcca-bd480af804cf', $dna, $dnaOutput, 'output', 'dna'),
            $link('069eece4-804d-4907-994d-da2e853ca39e', $design, $designSchema, 'input', 'api_output_template'),
            $link('91c2a52d-ceed-4cc4-a7dc-c83ce78d9c63', $design, $designSchema, 'output', 'design'),
        ],
    ];
})();
