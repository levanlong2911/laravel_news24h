<?php

return (static function (): array {
    $at = '2026-12-05 21:00:00';
    $release = 'moto-cinematic-3s-v18';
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

    $scenesSchema = '4b5b2fcb-f18b-4ed4-ba8a-7b975475fe58';
    $phaseSix = '704e3f11-99e4-419a-aed4-21f66ce4cfc2';

    return [
        'schemas' => [
            $schema($scenesSchema, 'MotoScenes', '4.0.0', 'MotoScenes-4.0.0.schema.json', 'Moto Phase 6 — staging of an approved film script (format moto-scenes-v4)',
                'MotoScenes 4.0.0 (release moto-cinematic-3s-v18): dàn dựng phim từ kịch bản moto-script-v4 — resources (prop PRxx), scene SCxx gồm các beat liên tiếp, staging một hàng, action ACxx với beat, use_ids, actor_refs, subject_refs, evidence_refs, detail một hàng (operation, tay, điều kiện đầu/cuối, kết quả) và roles theo catalog operation; placements, states, connections, transition một hàng, assumptions; conflicts. Mọi bản ghi lặp là hàng chuỗi có cột cố định. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
        ],
        'phases' => [
            $phase($phaseSix, 'phase-6', 17, 'Phase 6 — Staging of an approved film script', 6, 'phase-6-rev17.md', '64b44bf3-55d3-4e5e-b981-bb871d7c4133',
                'Phase 6 moto revision 17 (release moto-cinematic-3s-v18; đầu vào moto-scenes-input-v9, format moto-scenes-v4, schema MotoScenes@4.0.0 gửi qua API): đọc trường đã chọn của kịch bản moto-script-v4 đã duyệt, của thiết kế mà kịch bản ghim (part beat nhắc, part của feature, part nối trực tiếp) và chữ địa điểm đang dùng; PHP tạo bảng use U001…, chỉ mục dẫn chứng SRC_… và gửi catalog operation MotoSceneOperations 1.0.0. Gom beat liên tiếp thành scene; mỗi beat có ít nhất một action với operation và vai theo catalog; vị trí, trạng thái, thay đổi kết nối, chuyển cảnh, giả định và xung đột. Không toạ độ 3D, camera, keyframe, thời điểm thao tác; không viết lại thời lượng, chữ overlay hay nhạc.'),
        ],
        'links' => [
            $link('06ada34f-3c48-4470-93eb-e368ef6d65bc', $phaseSix, $scenesSchema, 'output', 'scenes'),
            $link('6287202d-e7c1-48ca-83ef-1b2a0b056970', $phaseSix, $scenesSchema, 'input', 'api_output_template'),
        ],
    ];
})();
