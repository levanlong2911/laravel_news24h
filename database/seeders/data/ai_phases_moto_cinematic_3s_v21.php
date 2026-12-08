<?php

return (static function (): array {
    $at = '2026-12-06 23:00:00';
    $release = 'moto-cinematic-3s-v21';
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

    $shotsSchema = '5c4d6fcd-aac1-4aee-a919-29a7f5c194eb';
    $phaseSeven = '310fdff9-93e1-4629-a899-e379ae5e13ad';

    return [
        'schemas' => [
            $schema($shotsSchema, 'MotoShots', '5.0.0', 'MotoShots-5.0.0.schema.json', 'Moto Phase 7 — shot plan with one schedule of uses and actions (format moto-shots-v5)',
                'MotoShots 5.0.0 (release moto-cinematic-3s-v21): câu trả lời rút gọn moto-shots-v5 — data.uses [use_id, end_ms] và data.actions [action_id, start_ms, end_ms] khai một lần trên timeline phim; mỗi shot 15 trường (id, end_ms, purpose, in_frame, off_frame, must_show, camera, camera_path, composition, first_frame, end_frame, results, cut, assumptions, evidence_refs); mọi thời gian là mili-giây tuyệt đối trên phim; PHP giải hàng chặt (moto-shots-compact-codec-v1), kiểm lịch (moto-shots-schedule-check-v1), chuyển sang cấu trúc shot v4 nội bộ rồi kiểm nghiệp vụ và dựng handoff moto-shots-handoff-v1. Schema chỉ kiểm hình dạng; một schema gửi API và PHP kiểm câu trả lời nguyên bản.'),
        ],
        'phases' => [
            $phase($phaseSeven, 'phase-7', 25, 'Phase 7 — Shot plan with one schedule of uses and actions', 7, 'phase-7-rev25.md', '7ff7b260-ce61-42aa-b6c2-3d8af6c2f9cd',
                'Phase 7 moto revision 25 (release moto-cinematic-3s-v21; đầu vào moto-shots-input-v16, format moto-shots-v5, schema MotoShots@5.0.0 gửi qua API): AI khai lịch use và action một lần, chỗ cắt shot và các quyết định quay (trong/ngoài khung, must_show, camera mở đầu, đường máy có mô tả, composition, khung đầu, khung cuối, khoảng đọc kết quả, cut có intent, dẫn chứng IN:); PHP tính giao khoảng, phase, tiến độ, ID đoạn camera, shot trước, trạng thái và khung hình. Đầu vào bỏ danh mục evidence lặp, thêm policy (shots_max, concurrency) và source_facts.'),
        ],
        'links' => [
            $link('259af24c-4c73-4511-84bf-2cb45e4314a1', $phaseSeven, $shotsSchema, 'output', 'shots'),
            $link('305b398b-4824-480e-8431-7513a933ec7b', $phaseSeven, $shotsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
