<?php

return (static function (): array {
    $at = '2026-12-05 09:00:00';
    $release = 'moto-cinematic-3s-v14';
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

    $ideasSchema = 'f10af37b-dcc4-4de5-aee0-3c78c6325f4b';
    $scriptSchema = '877cd163-402b-42c4-a3f0-62b11f59a7ae';
    $phaseFour = 'f5b83169-c01d-4cfd-b95e-61a3bbb57512';
    $phaseFourIdeas = 'd5fa82c4-706f-4b17-b243-db5cf8b87cbe';

    return [
        'schemas' => [
            $schema($ideasSchema, 'MotoScriptIdeas', '1.0.0', 'MotoScriptIdeas-1.0.0.schema.json', 'Moto Phase 4 ideas — three storytelling directions for one 20-second custom motorcycle film (format moto-script-ideas-v1)',
                'MotoScriptIdeas 1.0.0 (release moto-cinematic-3s-v14): một schema duy nhất cho bước đề xuất ý tưởng của Phase 4 — gửi API trong output_config.format, PHP kiểm câu trả lời bằng chính nó, câu trả lời lưu nguyên dạng. Format moto-script-ideas-v1: data.ideas gồm đúng ba ý tưởng IDEA01–IDEA03, mỗi ý tưởng có title, core_idea, feature_refs, part_refs, opening, design_assembly, reveal, ride, ending, sound_direction, difference_from_history, risks; status, flags. Không beat, shot list hay kế hoạch lắp ráp. Chưa thử với API thật.'),
            $schema($scriptSchema, 'MotoScript', '4.1.0', 'MotoScript-4.1.0.schema.json', 'Moto Phase 4 — one cinematic custom motorcycle story of 20 seconds written from a chosen idea (format moto-script-v4)',
                'MotoScript 4.1.0 (release moto-cinematic-3s-v14): MotoScript 4.0.0 thêm đúng một trường data.story.selected_idea_id — id của ý tưởng (IDEA01–IDEA03) mà kịch bản phát triển, rỗng khi status fail. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng; PHP kiểm id đó thuộc bộ ý tưởng mà lượt viết đã ghim. Phần còn lại giữ nguyên 4.0.0. Chưa thử với API thật.'),
        ],
        'phases' => [
            $phase($phaseFourIdeas, 'phase-4-ideas', 1, 'Phase 4 ideas — Three story directions for one custom motorcycle film', 4, 'phase-4-ideas-rev1.md', null,
                'Phase 4 ideas revision 1 (release moto-cinematic-3s-v14; đầu vào moto-script-ideas-input-v1, format moto-script-ideas-v1, schema MotoScriptIdeas@1.0.0 — schema duy nhất cho API và PHP): bước một của Phase 4 hai bước, chạy bằng Claude Haiku 5.5. Đề xuất đúng ba hướng kể chuyện khác nhau cho phim 20 giây (10 s thiết kế + lắp ráp, 10 s ra mắt + chạy), mỗi hướng một trọng tâm sáng tạo bám film_subject, khác nhau ở cách phát triển câu chuyện chứ không ở camera, biết lịch sử phim cùng chủ sở hữu, nằm trong execution_constraints. Không mặc định nét bút, tia lửa, bộ phận bay vào, xe chạy đi ở cuối. Không bịa tính năng, cơ chế, thông số. Không beat, shot list, đường camera hay kế hoạch lắp ráp. Tự kiểm; thiếu nguồn thì trả fail có lý do. Tám mục.'),
            $phase($phaseFour, 'phase-4', 22, 'Phase 4 — A cinematic custom motorcycle story from one chosen idea (Harley-Davidson custom)', 4, 'phase-4-rev22.md', 'e8679930-e6c1-423f-a6b9-c7b563cac35b',
                'Phase 4 moto revision 22 (release moto-cinematic-3s-v14; đầu vào moto-script-input-v8, format moto-script-v4, schema MotoScript@4.1.0 — schema duy nhất cho API và PHP; viết lại từ revision 21): bước hai của Phase 4 hai bước, chạy bằng Claude Sonnet 5.5. Đầu vào thêm execution_constraints, story_history và idea_candidates (ba ý tưởng của lượt script_ideas đã ghim). Thứ tự: đọc thiết kế trước, đọc lịch sử như dữ liệu, cân ba ý tưởng theo ưu tiên (đúng và làm nổi thiết kế; hook và phát triển rõ trong 20 s; làm được trong khả năng sản xuất; khác lịch sử; cơ hội hình ảnh, chuyển cảnh, âm thanh), chọn đúng một và ghi data.story.selected_idea_id; được tinh chỉnh, không trộn cả ba; không ghi điểm hay lập luận. Giữ bốn act theo thứ tự, 10000 + 10000 ms, ba vai, số beat tự do, mỗi beat một trọng tâm hình ảnh, chuyển cảnh nối nhau, trạng thái xe nhất quán, chi tiết nhận diện rõ trên xe hoàn chỉnh khung 9:16, ý đồ camera bằng lời. Không ý tưởng nào dùng được thì trả fail có lý do. Chín mục.'),
        ],
        'links' => [
            $link('ff2a55ae-1433-455a-bd02-2189d32a7995', $phaseFourIdeas, $ideasSchema, 'output', 'ideas'),
            $link('3a43ee8e-f8f8-40a1-9dfa-707f826e395c', $phaseFourIdeas, $ideasSchema, 'input', 'api_output_template'),
            $link('2014165b-26b1-42cf-a5fc-b9621d8e734d', $phaseFour, $scriptSchema, 'output', 'script'),
            $link('d859d714-f275-415c-83b4-8951f4587003', $phaseFour, $scriptSchema, 'input', 'api_output_template'),
        ],
    ];
})();
