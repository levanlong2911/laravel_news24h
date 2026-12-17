<?php

return (static function (): array {
    $at = '2026-12-12 12:00:00';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/moto-cinematic-3s-v26/';
    $read = static function (string $file) use ($dir): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto video prompt revision 26: '.$file.' is missing or empty.');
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
            'source_file' => 'resources/ai/moto/releases/moto-cinematic-3s-v26/'.$file,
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
    $phaseId = 'd05e9e16-fcf6-451b-8bbd-505561200faf';
    $planSchema = '279c4909-9d9c-4753-89c4-6dd930ac287f';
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
    $prompt = $read('phase-10-rev26.md');

    return [
        'schemas' => [
            $schema($planSchema, 'MotoClipPlan', '3.2.0', 'MotoClipPlan-3.2.0.schema.json', 'Moto Phase 10 — clip plan under an execution policy (moto-clip-plan-v3), schema 3.2.0 with MAGI-2 reference to video on the 3D motion reference input',
                'MotoClipPlan 3.2.0: như 3.1.0, thêm MAGI-2 (Sand.ai) cho input_mode video_3d — render.mode reference_to_video, transport sandGenerations; source_video ghim với send_as reference_video; clip có reference_video (nguồn render + hash, thời lượng sinh G giây, chuyển động 0→nội dung, giữ khung cuối hold_ms, used); media_policy kiểm video nguồn theo moto-clip-source-video-policy-v2 (không luật kích thước/24 fps của Omni) và video tham chiếu theo moto-clip-reference-video-policy-v1. Omni (video_edit, interactions, source_video) giữ nguyên.'),
        ],
        'phases' => [
            [
                'category' => 'moto',
                'id' => $phaseId,
                'workflow_code' => 'harley_custom_v1',
                'phase_code' => 'phase-10',
                'revision' => 26,
                'kind' => 'phase',
                'name' => 'Phase 10 — Video prompt writer, by keyframe, references, 3D motion reference edited by Omni or read by MAGI-2, on the approved timeline',
                'sort_order' => 10,
                'prompt_content' => $prompt,
                'content_sha256' => hash('sha256', $prompt),
                'needs' => null,
                'parallel_with' => null,
                'stop' => null,
                'status' => 'published',
                'is_current' => 1,
                'based_on_id' => '614b92f3-f57a-47f9-bcad-97987da85a3f',
                'source_file' => null,
                'source_section_key' => null,
                'change_note' => 'Phase 10 moto revision 26 (release moto-cinematic-3s-v26, đầu vào moto-clip-prompt-input-v13; schema MotoClipPrompt@1.0.1 như revision 25 + MotoClipPlan@3.2.0): revision 25 với đầu vào v13 — execution thêm model, render (mode, transport, adapter) và reference_video của MAGI-2; thêm đoạn Reference video mode (video cho hành động, bố cục, camera; từng ảnh cho ngoại hình, vật liệu, màu, bối cảnh; hành động xong trong nội dung; phần còn lại giữ trạng thái cuối, không sự kiện hay chuyển động camera mới; timeline phủ đúng thời lượng sinh; một cảnh liên tục) và dòng Hold [motion.end–duration] khi hold_ms > 0. Revision 25 và đầu vào v12 giữ nguyên.',
                'created_by' => 'db:seed AiPhaseSeeder',
                'created_at' => $at,
                'published_at' => $at,
            ],
        ],
        'links' => [
            $link('ed968136-5279-4d1d-8d3a-2559a8f21601', $planSchema, 'clip_plan'),
            $link('1f01b3c6-e8c6-4e83-a140-a865ac41c165', $promptSchema, 'clip_prompt'),
        ],
    ];
})();
