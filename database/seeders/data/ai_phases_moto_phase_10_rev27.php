<?php

return (static function (): array {
    $at = '2026-12-13 12:00:00';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/moto-cinematic-3s-v27/';
    $read = static function (string $file) use ($dir): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto video prompt revision 27: '.$file.' is missing or empty.');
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
            'source_file' => 'resources/ai/moto/releases/moto-cinematic-3s-v27/'.$file,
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
    $phaseId = '3d875757-bb20-4fd9-8e51-5ea2fd4c11f8';
    $planSchema = '3daa51f5-1e39-4f4a-a058-795c8d176569';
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
    $prompt = $read('phase-10-rev27.md');

    return [
        'schemas' => [
            $schema($planSchema, 'MotoClipPlan', '3.3.0', 'MotoClipPlan-3.3.0.schema.json', 'Moto Phase 10 — clip plan under an execution policy (moto-clip-plan-v3), schema 3.3.0 with Omni reference to video on the 3D motion reference input',
                'MotoClipPlan 3.3.0: như 3.2.0, thêm Omni đọc Video tham chiếu 3D làm video tham chiếu cho input_mode video_3d — render.mode reference_to_video, transport interactions, adapter omni-reference-video-v1, task reference_to_video; source_video ghim với send_as reference_video; reference_video là chính file nguồn (duration_ms = nội dung, hold_ms 0); media_policy kiểm video nguồn theo moto-clip-source-video-policy-v2 với giới hạn video tham chiếu của Omni, không có bộ xử lý FFmpeg; thời lượng file yêu cầu theo registry. Ràng buộc riêng từng tổ hợp: references chỉ ảnh, Omni video_edit (source_video, policy v1), Omni reference_to_video, MAGI-2 (sandGenerations, policy v2 + reference_video) và clip video tham chiếu bị chặn trước khi lập được (transport, adapter, duration_ms null, không reference_video). Sửa luật source_video null của 3.2.0 (oneOf khớp cả hai nhánh).'),
        ],
        'phases' => [
            [
                'category' => 'moto',
                'id' => $phaseId,
                'workflow_code' => 'harley_custom_v1',
                'phase_code' => 'phase-10',
                'revision' => 27,
                'kind' => 'phase',
                'name' => 'Phase 10 — Video prompt writer, by keyframe, references, 3D motion reference edited by Omni or read as a reference video by Omni or MAGI-2, on the approved timeline',
                'sort_order' => 10,
                'prompt_content' => $prompt,
                'content_sha256' => hash('sha256', $prompt),
                'needs' => null,
                'parallel_with' => null,
                'stop' => null,
                'status' => 'published',
                'is_current' => 1,
                'based_on_id' => 'd05e9e16-fcf6-451b-8bbd-505561200faf',
                'source_file' => null,
                'source_section_key' => null,
                'change_note' => 'Phase 10 moto revision 27 (release moto-cinematic-3s-v27, đầu vào moto-clip-prompt-input-v13 giữ nguyên; schema MotoClipPrompt@1.0.1 như revision 26 + MotoClipPlan@3.3.0): viết lại ba đoạn của revision 26 — mô tả execution (reference_to_video trên video_3d cho mọi model, reference_video.duration_ms là độ dài video tham chiếu thực gửi, hold_ms 0 khi gửi nguyên bản); đoạn Reference video mode (clip mới, theo video trong used.duration_ms đầu, hành động và camera còn dở tại điểm cắt viết là còn dở); mục 4 (bỏ luật mọi hành động phải xong trong nội dung và giữ hình đến hết file: bước start/continue còn đang diễn tại điểm cắt, kết quả chỉ khi nguồn xác nhận, camera kết thúc theo path; file dài hơn nội dung mà không có Hold thì một câu cuối dòng Action cuối nói chuyển động tiếp tục mượt, không sự kiện, kết quả hay góc mới; Hold chỉ khi hold_ms > 0 và nói khung cuối được giữ sau điểm cắt). Revision 26 giữ nguyên.',
                'created_by' => 'db:seed AiPhaseSeeder',
                'created_at' => $at,
                'published_at' => $at,
            ],
        ],
        'links' => [
            $link('cfdad407-b792-4b54-9f8a-03fcbe46e6b4', $planSchema, 'clip_plan'),
            $link('36ede778-1b28-443f-877d-4bd1ebeaf38b', $promptSchema, 'clip_prompt'),
        ],
    ];
})();
