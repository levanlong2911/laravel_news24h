<?php

/**
 * The three prompt revisions and three schema versions of the moto release moto-current-db-20261210-story-world-v1,
 * with their schema links: Phase 4 ideas revision 3 (from revision 2) with MotoScriptIdeas 1.1.0, Phase 4 revision 24
 * (from revision 23) with MotoScript 4.3.0, and Phase 5 revision 11 (from revision 10) with MotoLocations 6.0.1. Each
 * revision links its new schema in the slots its base revision links (input api_output_template, output ideas/script/
 * locations). The answer formats stay moto-script-ideas-v1, moto-script-v4 and moto-locations-v6; MotoLocations 6.0.1
 * changes descriptions only. Everything is stored as published history (is_current 0): the release pins it by id and
 * content hash, so no stored row — the current flag of the base revisions included — is changed.
 * Loaded by MotoStoryWorldSeeder after the baseline and cruiser data files, and by AiPhaseSeeder with every ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-10 18:00:00';
    $release = 'moto-current-db-20261210-story-world-v1';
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

    $ideasBase = '8d4e601e-9eb7-4b2e-a3f5-a21503c013fe';
    $scriptBase = 'bd3dfec0-70cc-4778-8665-871337f60a6b';
    $locationsBase = '8631ed0c-eb84-4866-9a7f-b5a9b7fbe091';
    $ideas = '11515349-a828-48a5-add9-e976b3dfe9b3';
    $script = '8879c71f-089b-4ae9-877c-e3a32d9d111c';
    $locations = '2132e4b9-3ad5-41f2-b5db-bcfeed773f20';
    $ideasSchema = 'ac53c2d8-ad17-41d4-8776-3e0d04006110';
    $scriptSchema = 'e3334f43-24b7-4341-9f93-f270a7dac436';
    $locationsSchema = 'e0ef61f7-4027-4c1f-9c4c-93b1280be91b';

    return [
        'schemas' => [
            $schema($ideasSchema, 'MotoScriptIdeas', '1.1.0', 'MotoScriptIdeas-1.1.0.schema.json', 'Moto Phase 4 ideas — three story directions, each with the environment it proposes (format moto-script-ideas-v1)',
                'MotoScriptIdeas 1.1.0 (release moto-current-db-20261210-story-world-v1): cấu trúc 1.0.1 giữ nguyên, mỗi ý tưởng thêm object bắt buộc world (design_place, assembly_place, reveal_place, ride_place, design_connection — năm chuỗi, mỗi trường một câu ngắn, không nhận trường ngoài schema). Format moto-script-ideas-v1 giữ nguyên. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
            $schema($scriptSchema, 'MotoScript', '4.3.0', 'MotoScript-4.3.0.schema.json', 'Moto Phase 4 — one cinematic custom motorcycle story of at most 20 seconds written from a chosen idea, with its final environment (format moto-script-v4)',
                'MotoScript 4.3.0 (release moto-current-db-20261210-story-world-v1): cấu trúc 4.2.0 giữ nguyên, data.story thêm object bắt buộc world cùng năm trường của idea.world — môi trường cuối cùng của phim mà Phase 5 đọc; khi status fail các chuỗi để rỗng, không bỏ khóa. Format moto-script-v4 giữ nguyên. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
            $schema($locationsSchema, 'MotoLocations', '6.0.1', 'MotoLocations-6.0.1.schema.json', 'Moto Phase 5 — physical locations, working zones and empty background views of an approved film script, one kind of information per field (format moto-locations-v6)',
                'MotoLocations 6.0.1 (release moto-current-db-20261210-story-world-v1): cấu trúc 6.0.0 giữ nguyên từng khóa và từng cột, chỉ sửa mô tả trách nhiệm từng trường — space, architecture, identity_rules, objects, composition, camera, lighting, set_state.changes, avoid — để mỗi thông tin nói một lần. Format moto-locations-v6 giữ nguyên. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
        ],
        'phases' => [
            $phase($ideas, 'phase-4-ideas', 3, 'Phase 4 ideas — Three story directions for one custom motorcycle film, each with its environment', 4, 'phase-4-ideas-rev3.md', $ideasBase,
                'Phase 4 ideas revision 3 (release moto-current-db-20261210-story-world-v1; nền là revision 2; đầu vào moto-script-ideas-input-v3, format moto-script-ideas-v1, schema MotoScriptIdeas@1.1.0): nhận thêm story_context (design_concept, dna_hero_moment, design_hero_moments sao chép từ thiết kế và DNA đang ghim) và location_history; thứ tự ưu tiên nguồn; mỗi ý tưởng chọn môi trường world theo xe, ngữ cảnh và lịch sử, không mặc định xưởng tối, đường vắng hay hoàng hôn; giữ câu chỉ đổi bối cảnh chưa thành hướng kể mới; đọc luật kèm phạm vi, không biến điều cấm trên xe thành điều cấm địa điểm; ngân sách khoảng 180–260 từ tính cả world, là hướng dẫn không phải chỉ tiêu.'),
            $phase($script, 'phase-4', 24, 'Phase 4 — A cinematic custom motorcycle story of at most 20 seconds from one chosen idea, in its chosen world (Harley-Davidson custom)', 4, 'phase-4-rev24.md', $scriptBase,
                'Phase 4 revision 24 (release moto-current-db-20261210-story-world-v1; nền là revision 23; đầu vào moto-script-input-v10, format moto-script-v4, schema MotoScript@4.3.0): nhận story_context và location_history cùng bản đã ghim của lượt ý tưởng; thứ tự ưu tiên nguồn; dựng beat trên world của ý tưởng đã chọn, được làm rõ chi tiết chưa chốt nhưng không âm thầm đổi điều kiện nguồn; ghi môi trường cuối cùng vào data.story.world; không thêm cuộc họp, bàn giao hay địa điểm chỉ để đủ quy trình; đọc luật kèm phạm vi; khi fail các chuỗi world để rỗng. Thời lượng giữ nguyên.'),
            $phase($locations, 'phase-5', 11, 'Phase 5 — Locations and empty backgrounds developed from the world of an approved film script', 5, 'phase-5-rev11.md', $locationsBase,
                'Phase 5 moto revision 11 (release moto-current-db-20261210-story-world-v1; nền là revision 10; đầu vào moto-locations-input-v7, format moto-locations-v6, schema MotoLocations@6.0.1): nhận story.world của kịch bản đã duyệt và location_history kịch bản đã ghim; cụ thể hóa địa điểm từ world và beats, không thay môi trường kịch bản đã chọn; phân biệt điều kiện đã khóa với chi tiết được sáng tạo; mỗi trường một loại thông tin; không suy xưởng tối thành ban đêm; không đổi ánh sáng chỉ để khác; trạng thái đèn nhất quán sau trạng thái gốc và changes; avoid không cấm môi trường kịch bản đã chọn; ảnh nhiều beat là một góc tham chiếu của nơi đó.'),
        ],
        'links' => [
            $link('77a55d0f-1518-40f0-ae6b-71840e9412d0', $ideas, $ideasSchema, 'input', 'api_output_template'),
            $link('eeb59bb4-7d9b-4621-8530-2e563aaf54fd', $ideas, $ideasSchema, 'output', 'ideas'),
            $link('9f454d4b-5b0b-471f-bdc6-c9ae06bec77a', $script, $scriptSchema, 'input', 'api_output_template'),
            $link('01d830a9-5c6e-4fcb-a4f9-7edf8a99ab91', $script, $scriptSchema, 'output', 'script'),
            $link('c0b2f350-390e-44a3-ba2e-6c65196dca96', $locations, $locationsSchema, 'input', 'api_output_template'),
            $link('ff44f613-3345-44d8-af49-d9fb7c595884', $locations, $locationsSchema, 'output', 'locations'),
        ],
    ];
})();
