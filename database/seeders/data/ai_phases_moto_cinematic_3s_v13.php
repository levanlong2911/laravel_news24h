<?php

return (static function (): array {
    $at = '2026-12-04 18:00:00';
    $release = 'moto-cinematic-3s-v13';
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
            'is_current' => 1,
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

    $scriptSchema = 'c9db9664-a1be-4a7f-9510-99a7e8a22e49';
    $phaseFour = 'e8679930-e6c1-423f-a6b9-c7b563cac35b';

    return [
        'schemas' => [
            $schema($scriptSchema, 'MotoScript', '4.0.0', 'MotoScript-4.0.0.schema.json', 'Moto Phase 4 — one cinematic custom motorcycle story of 20 seconds (format moto-script-v4)',
                'MotoScript 4.0.0 (release moto-cinematic-3s-v13): một schema duy nhất cho Phase 4 — gửi API trong output_config.format, PHP kiểm câu trả lời bằng chính nó, câu trả lời lưu nguyên dạng. Format moto-script-v4: story (main_idea, logline, hero_beat, final_payoff), đúng ba nhân vật theo ROLE01–ROLE03, beats theo bốn act design, assembly, reveal, ride, mỗi beat có duration_ms, purpose, visual_intent, action, result, character_ids, part_refs, feature_refs, transition_intent, sound_intent, overlay_text; music_brief; flags. Phim 20000 ms: design + assembly = 10000 ms, reveal + ride = 10000 ms; số beat và cách chia trong mỗi nửa tự do. Lắp ráp cơ khí do Three.js điều khiển, câu trả lời chỉ ghi ý đồ hình ảnh. Không build state, checkpoint, danh sách lắp đặt hay quy trình vận hành. Chưa thử với API thật.'),
        ],
        'phases' => [
            $phase($phaseFour, 'phase-4', 21, 'Phase 4 — A cinematic custom motorcycle story (Harley-Davidson custom)', 4, 'phase-4-rev21.md', '666c0b9c-234b-4394-b2de-af7c5ef8f36d',
                'Phase 4 moto revision 21 (release moto-cinematic-3s-v13; đầu vào moto-script-input-v7, format moto-script-v4, schema MotoScript@4.0.0 — schema duy nhất cho API và PHP; nền là revision 20): kịch bản một phim custom moto 20 giây kể thiết kế → lắp ráp → xe hoàn chỉnh → chạy trên đường. Thiết kế + lắp ráp đúng 10000 ms, ra mắt + chạy đúng 10000 ms; số beat và độ dài từng act tự chọn. Đầu vào gồm variables, film_subject (PHP trích từ bản thiết kế moto-design-v4 đã duyệt, không gửi nguyên bản thiết kế) và style_reference. Ba nhân vật CH01/ROLE01 Lead Designer, CH02/ROLE02 Master Fabricator, CH03/ROLE03 Test Rider. Three.js điều khiển lắp ráp cơ khí; Phase 4 chỉ viết ý đồ. Chín mục: nhiệm vụ; đầu vào; một câu chuyện cho thiết kế này; biến hoá và nhịp; ba nhân vật; thiết kế và lắp ráp; ra mắt và chạy; hình ảnh, chuyển cảnh và âm thanh; tự kiểm và Output. Không schema trong system prompt hay payload. 770 từ.'),
        ],
        'links' => [
            $link('1ff8cf5c-885b-4ec8-9aba-f027c440811a', $phaseFour, $scriptSchema, 'output', 'script'),
            $link('b724f2dd-e868-446c-8680-cfa533c4f70c', $phaseFour, $scriptSchema, 'input', 'api_output_template'),
        ],
    ];
})();
