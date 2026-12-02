<?php

return (static function (): array {
    $at = '2026-11-28 18:00:00';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/moto-cinematic-3s-v9/';
    $read = static function (string $file) use ($dir): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto video prompt revision 25: '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
    };
    $schema = static function (string $id, string $key, string $version, string $file, string $name, string $note) use ($read, $at): array {
        $content = $read($file);
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return [
            'id' => $id,
            'namespace' => 'moto',
            'schema_key' => $key,
            'version' => $version,
            'name' => $name,
            'source_file' => 'resources/ai/moto/releases/moto-cinematic-3s-v9/'.$file,
            'dependencies' => '[]',
            'status' => 'published',
            'created_by' => 'db:seed AiPhaseSeeder',
            'schema_content' => $content,
            'schema_sha256' => hash('sha256', $content),
            'created_at' => $at,
            'json_schema_id' => $decoded['$id'],
            'json_schema_dialect' => $decoded['$schema'],
            'change_note' => $note,
            'published_at' => $at,
        ];
    };
    $phaseId = '614b92f3-f57a-47f9-bcad-97987da85a3f';
    $planSchema = '4e8b743e-961b-41c2-8074-6b762639ea90';
    $promptSchema = '8e0da8b5-5e72-490d-b9db-5a2d68986fbe';
    $link = static fn (string $id, string $schemaId, string $slot): array => [
        'id' => $id,
        'phase_id' => $phaseId,
        'schema_id' => $schemaId,
        'role' => 'output',
        'slot_key' => $slot,
        'data_pointer' => '',
        'validation_mode' => 'whole',
        'is_required' => 1,
        'created_at' => $at,
    ];
    $prompt = $read('phase-10-rev25.md');

    return [
        'schemas' => [
            $schema($planSchema, 'MotoClipPlan', '3.1.0', 'MotoClipPlan-3.1.0.schema.json', 'Moto Phase 10 — clip plan under an execution policy (moto-clip-plan-v3), schema 3.1.0 with the 3D motion reference input',
                'MotoClipPlan 3.1.0: như 3.0.0, thêm input_mode video_3d — clip AI Video sửa từ Video tham chiếu chuyển động 3D đã duyệt của shot (Omni video editing) kèm ảnh nhận diện; clip ghim source_video (lượt render motion_reference, kế hoạch 3D và mô hình 3D theo id/revision/hash, file + hash, thời lượng, kích thước, fps), render.mode video_edit, offer send source_video, media_policy thêm source_video (thời lượng nội dung ± dung sai, tối đa 15 s, kích thước, 24 fps, video/mp4) và các mã chặn motion_reference_*. 3.0.0 giữ làm lịch sử.'),
        ],
        'phases' => [
            [
                'category' => 'moto',
                'id' => $phaseId,
                'workflow_code' => 'harley_custom_v1',
                'phase_code' => 'phase-10',
                'revision' => 25,
                'kind' => 'phase',
                'name' => 'Phase 10 — Video prompt writer, by keyframe, references or 3D motion reference, on the approved timeline',
                'sort_order' => 10,
                'prompt_content' => $prompt,
                'content_sha256' => hash('sha256', $prompt),
                'needs' => null,
                'parallel_with' => null,
                'stop' => null,
                'status' => 'published',
                'is_current' => 1,
                'based_on_id' => '9d094a52-251f-471b-8197-b971ac8e81c9',
                'source_file' => null,
                'source_section_key' => null,
                'change_note' => 'Phase 10 moto revision 25 (release moto-cinematic-3s-v9, cùng đầu vào moto-clip-prompt-input-v12, khai thêm Video input moto-clip-video-3d-input-v1; schema MotoClipPrompt@1.0.1 như revision 24 + MotoClipPlan@3.1.0): revision 24 thêm một đoạn cho chế độ video_3d — video gửi kèm là bản 3D của chính shot, cho hành động, camera, bố cục và thời điểm; ảnh cho nhận diện xe, bộ phận, người và bối cảnh; yêu cầu biến thành cảnh quay thật, giữ nguyên chuyển động nguồn; các dòng Camera/Action giữ thời điểm của shot; không dán dữ liệu, luật hay bước dựng 3D vào prompt. Câu "In both modes" thành "In every mode". Hai chế độ keyframe và references giữ nguyên chữ.',
                'created_by' => 'db:seed AiPhaseSeeder',
                'created_at' => $at,
                'published_at' => $at,
            ],
        ],
        'links' => [
            $link('2d82e4ca-7de6-4f66-b550-cc2ca437f38a', $planSchema, 'clip_plan'),
            $link('f185e45a-0531-4fb3-8347-8fbb4f405fa0', $promptSchema, 'clip_prompt'),
        ],
    ];
})();
