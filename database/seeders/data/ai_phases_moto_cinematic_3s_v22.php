<?php

return (static function (): array {
    $at = '2026-12-07 12:00:00';
    $release = 'moto-cinematic-3s-v22';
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

    $shotsSchema = 'f78bd28b-6809-45fe-9608-118aef80800f';
    $phaseSeven = 'c0bee867-b46e-4593-9aaa-e813f9dfc58b';

    return [
        'schemas' => [
            $schema($shotsSchema, 'MotoShots', '6.0.0', 'MotoShots-6.0.0.schema.json', 'Moto Phase 7 — shot plan with a typed camera (format moto-shots-v6)',
                'MotoShots 6.0.0 (release moto-cinematic-3s-v22): câu trả lời moto-shots-v6 — lịch use/action khai một lần như moto-shots-v5; mỗi shot 16 trường (thêm camera_effects); camera, từng đoạn camera_path và từng camera_effects là object đóng khoá có tên trường: camera mở shot (pose_mode, target_ref, framing_ref, frame_ref, scale, lens_mm, distance_m, azimuth_deg, vertical_mode, vertical_value, focus_ref, aperture_f), đoạn (end_ms, technique trong 16 kỹ thuật của catalog moto-camera-catalog-v1, framing, framing_ref, look_mode, look_at_ref, direction, path_shape, easing, join, params [{key, value}], refs [{role, ref}], description), hiệu ứng (start_ms, end_ms, technique rack_focus/zoom/handheld, direction, easing, params, refs, description). Số là số JSON thật; thời gian camera là số nguyên mili-giây tuyệt đối trên phim. PHP giải chặt (moto-shots-compact-codec-v2), kiểm lịch (moto-shots-schedule-check-v1), kiểm camera theo catalog đã ghim (moto-shots-camera-check-v1), chuyển sang moto-shots-canonical-v1 rồi dựng handoff moto-shots-handoff-v2. Schema chỉ kiểm hình dạng và enum; một schema gửi API và PHP kiểm câu trả lời nguyên bản.'),
        ],
        'phases' => [
            $phase($phaseSeven, 'phase-7', 26, 'Phase 7 — Shot plan with a typed camera', 7, 'phase-7-rev26.md', '310fdff9-93e1-4629-a899-e379ae5e13ad',
                'Phase 7 moto revision 26 (release moto-cinematic-3s-v22; đầu vào moto-shots-input-v17, format moto-shots-v6, schema MotoShots@6.0.0 gửi qua API): giữ lịch use/action khai một lần; làm rõ action nằm trong các use của nó và chạm mọi use nhưng không phải lấp kín, kết quả chỉ được đọc từ lúc hoàn thành (mili-giây và khung hình); camera là object có tên trường theo catalog camera ghim trong policy.camera — camera mở shot đo trong frame_ref hợp lệ lúc mở shot hoặc theo rig, đoạn camera có technique, hướng, dạng đường, look_mode, easing, join, tham số số và ref; framing là enum, câu mô tả nằm ở description; hiệu ứng rack_focus/zoom/handheld khai ở cấp shot; chỉ lên chuyển động camera 3D thực hiện được: giới hạn tốc độ/tốc độ quay/gia tốc (policy.camera.motion_limits) tính cả hiệu ứng, công thức đỉnh tốc độ và gia tốc của smooth, linear chạy đều nên mở shot hoặc đi sau continue, continue chỉ nối cùng kỹ thuật và hướng với nhịp không lệch quá 3 lần, settle dừng hẳn, handheld từ 600 ms với biên độ và tần số trong mức đường bao 150 ms chịu được. Đầu vào thêm policy.camera (catalog, kèm motion_limits) và policy.results (thời gian đọc kết quả khuyến nghị, kết quả hero/payoff).'),
        ],
        'links' => [
            $link('0f1243ea-31b5-4a67-8535-6f187ccea373', $phaseSeven, $shotsSchema, 'output', 'shots'),
            $link('4ec56ffa-9c8a-4277-bc47-254a9813df91', $phaseSeven, $shotsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
