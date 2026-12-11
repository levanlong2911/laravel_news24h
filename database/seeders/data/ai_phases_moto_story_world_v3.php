<?php

/**
 * The two prompt revisions of the moto release moto-current-db-20261210-story-world-v3, with their schema links: Phase 4
 * ideas revision 5 (from revision 4) and Phase 4 revision 25 → 26 (from revision 25). Each revision differs from its base
 * only where the creative freedom is stated: "You must not assert an origin, event or design property…" is replaced by
 * "Create fictional story actions within the approved design and production constraints. Do not invent the
 * motorcycle's provenance, technical properties or claims of real-world events.", and sentences said elsewhere are cut
 * so that no prompt grows. No schema is added: each revision links the schema its base links (MotoScriptIdeas 1.1.1 and
 * MotoScript 4.3.1, seeded by ai_phases_moto_story_world_v2.php) in the same slots. Everything is stored as published
 * history (is_current 0); no stored row is changed.
 * Loaded by MotoStoryWorldV3Seeder after the data files of the releases it extends, and by AiPhaseSeeder with every
 * ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-10 22:00:00';
    $release = 'moto-current-db-20261210-story-world-v3';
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

    $ideasBase = '5e1a0ef0-ce96-495f-9378-d6c28d87bf98';
    $scriptBase = '0cae681a-804c-4c00-9732-1d7084b4f157';
    $ideas = '9cbbd543-204e-46cf-ad05-88f6d5f981c1';
    $script = 'bec35482-2849-4b30-ad0e-569dfbcd0702';
    $ideasSchema = 'a5cfa7c8-e5a9-4d75-b62a-bda8c94d2d53';
    $scriptSchema = '90750c92-84de-4bb5-b5af-b151861eb056';

    return [
        'schemas' => [],
        'phases' => [
            $phase($ideas, 'phase-4-ideas', 5, 'Phase 4 ideas — Three story directions for one custom motorcycle film, each with its environment', 4, 'phase-4-ideas-rev5.md', $ideasBase,
                'Phase 4 ideas revision 5 (release moto-current-db-20261210-story-world-v3; nền là revision 4; đầu vào moto-script-ideas-input-v3, format moto-script-ideas-v1, schema MotoScriptIdeas@1.1.1 giữ nguyên): thay câu "You must not assert an origin, event or design property…" — chữ event quá rộng, có thể bị hiểu là cấm cả hành động hư cấu của phim — bằng "Create fictional story actions within the approved design and production constraints. Do not invent the motorcycle\'s provenance, technical properties or claims of real-world events."; bỏ hai câu đã nói ở chỗ khác để không dài hơn revision 4. Mọi đoạn khác giữ nguyên.'),
            $phase($script, 'phase-4', 26, 'Phase 4 — A cinematic custom motorcycle story of at most 20 seconds from one chosen idea, in its chosen world (Harley-Davidson custom)', 4, 'phase-4-rev26.md', $scriptBase,
                'Phase 4 revision 26 (release moto-current-db-20261210-story-world-v3; nền là revision 25; đầu vào moto-script-input-v10, format moto-script-v4, schema MotoScript@4.3.1 giữ nguyên): thay câu "You must not assert an origin, event or design property…" bằng "Create fictional story actions within the approved design and production constraints. Do not invent the motorcycle\'s provenance, technical properties or claims of real-world events."; giữ giới hạn bộ phận, tính năng, thông số và số đo người lái trong câu kế tiếp; bỏ câu "Write no scores…" (đã có ở phần trả kết quả) để không dài hơn revision 25. Mọi đoạn khác giữ nguyên.'),
        ],
        'links' => [
            $link('d021773c-3aca-4f86-b87e-5710cd1611a1', $ideas, $ideasSchema, 'input', 'api_output_template'),
            $link('7bb501c0-8c38-461f-8780-ac76c8e85329', $ideas, $ideasSchema, 'output', 'ideas'),
            $link('79928cd9-2c9c-4b35-9e70-f6e786c3c196', $script, $scriptSchema, 'input', 'api_output_template'),
            $link('bff39cf2-28dc-42b8-bf39-812b30d8bb07', $script, $scriptSchema, 'output', 'script'),
        ],
    ];
})();
