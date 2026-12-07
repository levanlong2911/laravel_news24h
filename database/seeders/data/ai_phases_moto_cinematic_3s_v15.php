<?php

return (static function (): array {
    $at = '2026-12-05 15:00:00';
    $release = 'moto-cinematic-3s-v15';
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
    $phase = static function (string $id, string $code, int $revision, string $name, int $sortOrder, string $file, ?string $basedOnId, string $note) use ($read, $at): array {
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

    $ideasSchema = 'f4d48ccf-6c60-448b-b102-2eb24a4c991f';
    $scriptSchema = 'aa313c73-9881-45d3-98c0-e6230c2659b6';
    $phaseFourIdeas = '8d4e601e-9eb7-4b2e-a3f5-a21503c013fe';
    $phaseFour = 'bd3dfec0-70cc-4778-8665-871337f60a6b';

    return [
        'schemas' => [
            $schema($ideasSchema, 'MotoScriptIdeas', '1.0.1', 'MotoScriptIdeas-1.0.1.schema.json', 'Moto Phase 4 ideas — three storytelling directions for one custom motorcycle film of no more than 20 seconds (format moto-script-ideas-v1)',
                'MotoScriptIdeas 1.0.1 (release moto-cinematic-3s-v15): cấu trúc giữ nguyên 1.0.0, chỉ sửa mô tả thành phim tối đa 20 giây. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
            $schema($scriptSchema, 'MotoScript', '4.2.0', 'MotoScript-4.2.0.schema.json', 'Moto Phase 4 — one cinematic custom motorcycle story of at most 20 seconds written from a chosen idea (format moto-script-v4)',
                'MotoScript 4.2.0 (release moto-cinematic-3s-v15): cấu trúc giữ nguyên 4.1.0, chỉ sửa mô tả thời lượng — phim tối đa 20000 ms, design + assembly bằng reveal + ride trên thời lượng thực. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
        ],
        'phases' => [
            $phase($phaseFourIdeas, 'phase-4-ideas', 2, 'Phase 4 ideas — Three story directions for one custom motorcycle film', 4, 'phase-4-ideas-rev2.md', 'd5fa82c4-706f-4b17-b243-db5cf8b87cbe',
                'Phase 4 ideas revision 2 (release moto-cinematic-3s-v15; đầu vào moto-script-ideas-input-v2, format moto-script-ideas-v1, schema MotoScriptIdeas@1.0.1; viết lại từ revision 1): phim tối đa 20 giây, ngắn hơn vẫn hợp lệ khi ý tưởng trọn vẹn, không thêm chất liệu để lấp đầy; thiết kế + lắp ráp chiếm một nửa thời lượng thực. Ba hướng khác nhau ở cách phát triển và kết thúc, không đổi một kết mặc định sang một kết chung khác. supported_actions là giới hạn năng lực, không phải danh sách phải đưa vào. Tả trải nghiệm chạy và chuyển động, không tả chuỗi lên xe, khởi động, đánh lái, dừng. 120–180 từ cho toàn bộ văn bản mỗi ý tưởng, không tính id và danh sách tham chiếu.'),
            $phase($phaseFour, 'phase-4', 23, 'Phase 4 — A cinematic custom motorcycle story of at most 20 seconds from one chosen idea (Harley-Davidson custom)', 4, 'phase-4-rev23.md', 'f5b83169-c01d-4cfd-b95e-61a3bbb57512',
                'Phase 4 moto revision 23 (release moto-cinematic-3s-v15; đầu vào moto-script-input-v9, format moto-script-v4, schema MotoScript@4.2.0; viết lại từ revision 22): chọn thời lượng ngắn nhất kể trọn câu chuyện, tối đa 20000 ms; thiết kế + lắp ráp một nửa thời lượng thực, ra mắt + chạy nửa còn lại; tính hai tổng trước khi trả. Lịch sử dùng để tránh lặp cả cách kể lẫn khuôn nhân vật. Mỗi beat một diễn biến chính vừa thời lượng. Phân biệt mẫu thiết kế, chi tiết đang chế tạo và xe hoàn chỉnh. Mô-típ phát triển qua phim, không lặp cùng cách thể hiện. Chuyển động trên đường có mục đích, không viết thao tác điều khiển hay chuỗi lên xuống xe. Ý đồ camera giải thích được người xem khám phá điều gì; không đổi góc chỉ để khác; không mặc định orbit, ánh sáng quét, tia lửa, xe chạy xa ở cuối; chuyển cảnh và âm thanh có nguồn hợp lý.'),
        ],
        'links' => [
            $link('06420990-b6e2-4ea6-ad83-f4819e7538f6', $phaseFourIdeas, $ideasSchema, 'output', 'ideas'),
            $link('92484185-82ad-48b5-a39f-23c350342598', $phaseFourIdeas, $ideasSchema, 'input', 'api_output_template'),
            $link('6f25c0e7-5004-4855-9474-3af4763fab5b', $phaseFour, $scriptSchema, 'output', 'script'),
            $link('ed333338-b24a-46eb-aadc-8e34dc8a0623', $phaseFour, $scriptSchema, 'input', 'api_output_template'),
        ],
    ];
})();
