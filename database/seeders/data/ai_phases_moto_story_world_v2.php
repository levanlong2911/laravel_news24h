<?php

/**
 * The two prompt revisions and two schema versions of the moto release moto-current-db-20261210-story-world-v2, with
 * their schema links: Phase 4 ideas revision 4 (from revision 3) with MotoScriptIdeas 1.1.1 and Phase 4 revision 25
 * (from revision 24) with MotoScript 4.3.1. Each revision links its new schema in the slots its base revision links
 * (input api_output_template, output ideas/script). Both schemas change descriptions only: the keys, types and required
 * lists of 1.1.0 and 4.3.0 stay, and the answer formats stay moto-script-ideas-v1 and moto-script-v4. Everything is
 * stored as published history (is_current 0): the release pins it by id and content hash, so no stored row — the
 * current flag of the base revisions included — is changed. Phase 5 keeps revision 11 of story-world-v1.
 * Loaded by MotoStoryWorldV2Seeder after the data files of the releases it extends, and by AiPhaseSeeder with every
 * ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-10 20:00:00';
    $release = 'moto-current-db-20261210-story-world-v2';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/'.$release.'/';
    $read = static function (string $file) use ($dir, $release): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto release '.$release.': '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
    };
    $schema = static function (string $id, string $key, string $version, string $file, string $name, string $note) use ($read, $at, $release): array {
        $content = $read($file);
        json_decode($content, false, 512, JSON_THROW_ON_ERROR);

        return [
            'id' => $id,
            'namespace' => 'moto',
            'schema_key' => $key,
            'version' => $version,
            'name' => $name,
            'source_file' => 'resources/ai/moto/releases/'.$release.'/'.$file,
            'dependencies' => '[]',
            'status' => 'published',
            'created_by' => 'db:seed AiPhaseSeeder',
            'schema_content' => $content,
            'schema_sha256' => hash('sha256', $content),
            'created_at' => $at,
            'json_schema_id' => 'https://superyacht.local/schemas/'.$key,
            'json_schema_dialect' => 'https://json-schema.org/draft/2020-12/schema',
            'change_note' => $note,
            'published_at' => $at,
        ];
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

    $ideasBase = '11515349-a828-48a5-add9-e976b3dfe9b3';
    $scriptBase = '8879c71f-089b-4ae9-877c-e3a32d9d111c';
    $ideas = '5e1a0ef0-ce96-495f-9378-d6c28d87bf98';
    $script = '0cae681a-804c-4c00-9732-1d7084b4f157';
    $ideasSchema = 'a5cfa7c8-e5a9-4d75-b62a-bda8c94d2d53';
    $scriptSchema = '90750c92-84de-4bb5-b5af-b151861eb056';

    return [
        'schemas' => [
            $schema($ideasSchema, 'MotoScriptIdeas', '1.1.1', 'MotoScriptIdeas-1.1.1.schema.json', 'Moto Phase 4 ideas — three story directions, each with the environment it proposes (format moto-script-ideas-v1)',
                'MotoScriptIdeas 1.1.1 (release moto-current-db-20261210-story-world-v2): cấu trúc 1.1.0 giữ nguyên từng khóa, kiểu và danh sách bắt buộc; chỉ sửa mô tả trách nhiệm của core_idea, opening, design_assembly, reveal, ride, ending, world, world.design_connection và risks — mỗi trường một loại thông tin, môi trường hỗ trợ chủ đề đã duyệt chứ không lập nguồn gốc thiết kế khác, kết không dựa vào chuỗi thao tác. Format moto-script-ideas-v1 giữ nguyên.'),
            $schema($scriptSchema, 'MotoScript', '4.3.1', 'MotoScript-4.3.1.schema.json', 'Moto Phase 4 — one cinematic custom motorcycle story of at most 20 seconds written from a chosen idea, with its final environment (format moto-script-v4)',
                'MotoScript 4.3.1 (release moto-current-db-20261210-story-world-v2): cấu trúc 4.3.0 giữ nguyên từng khóa, kiểu và danh sách bắt buộc; chỉ sửa mô tả duration_ms, visual_intent, action, result, transition_intent, sound_intent và world.design_connection — một hành động chính hoặc một hình giữ có chủ đích mỗi beat, một trọng tâm hình ảnh, âm thanh và chuyển cảnh kể cùng diễn biến, môi trường không lập nguồn gốc thiết kế khác. Format moto-script-v4 giữ nguyên.'),
        ],
        'phases' => [
            $phase($ideas, 'phase-4-ideas', 4, 'Phase 4 ideas — Three story directions for one custom motorcycle film, each with its environment', 4, 'phase-4-ideas-rev4.md', $ideasBase,
                'Phase 4 ideas revision 4 (release moto-current-db-20261210-story-world-v2; nền là revision 3; đầu vào moto-script-ideas-input-v3 giữ nguyên, format moto-script-ideas-v1, schema MotoScriptIdeas@1.1.1): thay các đoạn tương ứng, không nối phụ lục — câu chuyện đủ nhỏ cho thời lượng, được lược công đoạn giữa hai hình ảnh, kết không dựa vào chuỗi thao tác; quyền sáng tạo, dữ kiện phải giữ (điều kiện của khoảnh khắc hero đang dùng) và điều không được tự khẳng định; môi trường không lập nguồn gốc thiết kế khác; mỗi trường một loại thông tin, tự cắt phần lặp; lịch sử là ví dụ đầu ra cũ, không ràng buộc phim mới; đổi cách khám phá, phát triển và kết thay vì chỉ đổi chất liệu, bối cảnh hay mô-típ. Không dài hơn revision 3.'),
            $phase($script, 'phase-4', 25, 'Phase 4 — A cinematic custom motorcycle story of at most 20 seconds from one chosen idea, in its chosen world (Harley-Davidson custom)', 4, 'phase-4-rev25.md', $scriptBase,
                'Phase 4 revision 25 (release moto-current-db-20261210-story-world-v2; nền là revision 24; đầu vào moto-script-input-v10 giữ nguyên, format moto-script-v4, schema MotoScript@4.3.1): thay phần pacing — mỗi beat một hành động chính hoặc một hình giữ có chủ đích, xét thời gian theo điều phải diễn ra trên hình, năm bước xử lý khi ý tưởng vượt thời gian; một trọng tâm hình ảnh; hình, hành động, kết quả, âm thanh và chuyển cảnh kể cùng diễn biến; trạng thái máy và đèn tách riêng trừ khi thiết kế liên kết; đoạn chạy ngắn là một phần hành trình; quyền sáng tạo và dữ kiện phải giữ; lịch sử không ràng buộc phim mới; chống lặp cách kể. Số beat và thời lượng không khóa. Không dài hơn revision 24.'),
        ],
        'links' => [
            $link('e0a75550-722e-48c3-8106-0b34b81061b7', $ideas, $ideasSchema, 'input', 'api_output_template'),
            $link('ec33d623-0da8-4ced-8ca9-45bb2d396288', $ideas, $ideasSchema, 'output', 'ideas'),
            $link('949dcbc8-4fbb-4e91-ba9f-7317851cadad', $script, $scriptSchema, 'input', 'api_output_template'),
            $link('b5ea2032-973c-4588-8658-bc51de4931f7', $script, $scriptSchema, 'output', 'script'),
        ],
    ];
})();
