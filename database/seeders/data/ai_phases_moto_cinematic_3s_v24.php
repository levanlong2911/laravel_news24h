<?php

return (static function (): array {
    $at = '2026-12-07 18:00:00';
    $release = 'moto-cinematic-3s-v24';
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

    $shotsSchema = '6e42bfbd-fb6d-4fa5-a0a2-710689cb2416';
    $phaseSeven = '319203b0-7adb-46f4-b282-869657b55269';
    $phaseSevenBase = 'c0bee867-b46e-4593-9aaa-e813f9dfc58b';
    $phaseSevenRefs = '7c67f081-7756-4a2d-9608-5e8160954b68';

    return [
        'schemas' => [
            $schema($shotsSchema, 'MotoShots', '8.0.0', 'MotoShots-8.0.0.schema.json', 'Moto Phase 7 — shot plan with a typed camera in cells (format moto-shots-v8)',
                'MotoShots 8.0.0 (release moto-cinematic-3s-v24): câu trả lời moto-shots-v8 — lịch use/action khai một lần như moto-shots-v5; camera, đoạn camera_path và camera_effects giữ lựa chọn bằng enum có kiểu (camera: pose_mode, scale, vertical_mode là mảng [] hoặc [height|elevation]; đoạn: technique trong 16 kỹ thuật của catalog moto-camera-catalog-v1, framing, look_mode, direction, path_shape, easing, join, param_keys; effect: technique rack_focus/zoom/handheld, direction, easing, param_keys), mọi giá trị khác là mảng chuỗi cells theo thứ tự cố định — camera 9 ô (target_ref, framing_ref, lens_mm, frame_ref, distance_m, azimuth_deg, vertical_value, focus_ref, aperture_f); đoạn end_ms, framing_ref, look_at_ref, description, rồi một ô cho mỗi param key và mỗi ref kỹ thuật bắt buộc; effect start_ms, end_ms, description, tham số, ref. Không union. Đúng candidate D đã qua probe, chỉ đổi format const moto-shots-v7 → moto-shots-v8 (file sha 7abd93f6…, compact 8f062c56…). PHP kiểm toàn bộ schema gồm enum trên object gốc, đọc cells chặt (moto-shots-compact-codec-v4) về camera có tên trường của moto-shots-v6, kiểm lịch, kiểm camera theo catalog đã ghim, chuyển sang moto-shots-canonical-v1 rồi dựng handoff moto-shots-handoff-v2. Một schema gửi API và PHP kiểm câu trả lời nguyên bản.'),
        ],
        'phases' => [
            $phase($phaseSeven, 'phase-7', 29, 'Phase 7 — Shot plan with a typed camera in cells', 7, 'phase-7-rev29.md', $phaseSevenBase,
                'Phase 7 moto revision 29 (release moto-cinematic-3s-v24; đầu vào moto-shots-input-v17, format moto-shots-v8, schema MotoShots@8.0.0 gửi qua API): dựa trên revision 26, giữ nguyên luật nguồn, lịch use/action, kết quả chỉ sau khi hoàn thành (mili-giây và khung hình), catalog camera, giới hạn chuyển động, nối đoạn, effect, bảng compact và status; chỉ thay cách biểu diễn camera: enum có kiểu, giá trị khác là ô chuỗi — camera 9 ô, đoạn 4 ô + một ô mỗi param key + một ô mỗi ref bắt buộc (pov rig; rack_focus focus_from, focus_to), effect 3 ô + tham số + ref; ô số là số thập phân thuần, "" là null chỉ ở ô đánh dấu ?, vertical_mode ["height"]/["elevation"] hoặc [] cho rig.'),
            $phase($phaseSevenRefs, 'phase-7', 30, 'Phase 7 — Shot plan with a typed camera in cells', 7, 'phase-7-rev30.md', $phaseSeven,
                'Phase 7 moto revision 30 (release moto-cinematic-3s-v24; đầu vào moto-shots-input-v17, format moto-shots-v8, schema MotoShots@8.0.0 như revision 29): chỉ viết lại hai đoạn về miền tham chiếu mà lượt thật a3676642 cho thấy mơ hồ ("shown refs" không được định nghĩa trong khi camera được ngắm feature:Fx, model ghi feature:F1 vào in_frame — lỗi MotoShotsFilmCheck.relations.3). Ref hiển thị chỉ là vehicle, character:, part:, prop:, object: (đúng MotoShotsFilmCheck::FRAME_KINDS); feature:Fx thể hiện qua các part thiết kế của nó; must_show và must_show_refs của result lấy ref của in_frame; điểm ngắm là ref của in_frame, location, zone hoặc feature (đúng AIM_KINDS). Mọi luật khác giữ nguyên revision 29; luật chặn PHP không đổi.'),
        ],
        'links' => [
            $link('9d9c2dd4-659c-4728-952d-458fe11579fb', $phaseSeven, $shotsSchema, 'output', 'shots'),
            $link('b8cd4ef4-a1e5-42f0-b33b-bd61cee30605', $phaseSeven, $shotsSchema, 'input', 'api_output_template'),
            $link('b07f0fae-132b-46ce-93b5-bf2a1248739a', $phaseSevenRefs, $shotsSchema, 'output', 'shots'),
            $link('d2ea6c73-a519-4584-9a5b-709dd793e97d', $phaseSevenRefs, $shotsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
