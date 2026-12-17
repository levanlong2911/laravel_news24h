<?php

/**
 * The one prompt revision of the moto trial release moto-current-db-20261213-camera-choreography-v1, with its schema
 * links: Phase 7 revision 31 (from revision 30). No schema is added: the revision links MotoShots 8.0.0, seeded by
 * ai_phases_moto_cinematic_3s_v24.php, in the two slots revision 30 links it in. It is stored as published history
 * (is_current 0): revision 30 stays the current revision, and only a release whose catalogue lists revision 31
 * chooses it. No stored row is changed.
 * Loaded by AiPhaseSeeder with every ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-13 18:00:00';
    $release = 'moto-current-db-20261213-camera-choreography-v1';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/'.$release.'/';
    $read = static function (string $file) use ($dir, $release): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto release '.$release.': '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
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
    $phaseSevenBase = '7c67f081-7756-4a2d-9608-5e8160954b68';
    $phaseSeven = '872beeaa-8334-4185-bde9-b0791b71965e';
    $prompt = $read('phase-7-rev31.md');

    return [
        'schemas' => [],
        'phases' => [
            [
                'category' => 'moto',
                'id' => $phaseSeven,
                'workflow_code' => 'harley_custom_v1',
                'phase_code' => 'phase-7',
                'revision' => 31,
                'kind' => 'phase',
                'name' => 'Phase 7 — Shot plan with a typed camera in cells, the camera directed before it is typed',
                'sort_order' => 7,
                'prompt_content' => $prompt,
                'content_sha256' => hash('sha256', $prompt),
                'needs' => null,
                'parallel_with' => null,
                'stop' => null,
                'status' => 'published',
                'is_current' => 0,
                'based_on_id' => $phaseSevenBase,
                'source_file' => null,
                'source_section_key' => null,
                'change_note' => 'Phase 7 moto revision 31 (gói thử moto-current-db-20261213-camera-choreography-v1; nền là revision 30; đầu vào moto-shots-input-v17, format moto-shots-v8, schema MotoShots@8.0.0 và camera catalog 1.0.0 giữ nguyên; theo bản giao FINAL 1.1 docs/video/phase7-camera-rev31-final.md): (1) thêm phần đạo diễn đặt trước phần định dạng camera — một mục tiêu nhìn cho mỗi shot, hình mở và hình cuối, so một cú máy đơn với phương án phối hợp và giữ cú đơn khi nó cho cùng thông tin, chọn đường máy rồi cách ngắm rồi hiệu ứng, năm nhóm kỹ thuật theo chức năng, gợi ý nhịp theo độ dài shot, quy tắc tại điểm nối; (2) thay hai câu ngắn cuối revision 30 về cut và dẫn chứng bằng luật có ví dụ: shot ĐẦU của MỌI scene trả đúng "cut":[["",""]], shot sau mới khai kind và intent; dẫn chứng là đường dẫn trong đầu vào (IN:scene_plan.actions.AC02, IN:scene_plan.scenes.SC02, IN:beats.B02), không dùng IN:actions.AC02 — hai lỗi lượt thật a372d6ce cho thấy (2 lỗi MotoShotsScheduleCheck.cut.1 rồi 7 lỗi MotoShotsFilmCheck.source.1). Mọi luật nguồn, lịch, kết quả, ô camera, giới hạn chuyển động, effect, bảng và status giữ nguyên văn revision 30; luật chặn PHP không đổi. Lưu là lịch sử (is_current 0): revision 30 vẫn là bản hiện hành.',
                'created_by' => 'db:seed AiPhaseSeeder',
                'created_at' => $at,
                'published_at' => $at,
            ],
        ],
        'links' => [
            $link('483f69fa-a5e9-4179-bbb0-3fabb2d86861', $phaseSeven, $shotsSchema, 'output', 'shots'),
            $link('995ecdff-0f9e-4855-800a-ae9f18d6cc92', $phaseSeven, $shotsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
