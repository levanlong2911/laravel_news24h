<?php

return (static function (): array {
    $at = '2026-11-28 12:00:00';
    $file = dirname(__DIR__, 3).'/resources/ai/moto/releases/moto-cinematic-3s-v9/phase-10-rev24.md';
    $content = file_get_contents($file);

    if ($content === false || trim($content) === '') {
        throw new RuntimeException('Moto video prompt revision 24: phase-10-rev24.md is missing or empty.');
    }

    $prompt = str_replace("\r\n", "\n", $content);
    $phaseId = '9d094a52-251f-471b-8197-b971ac8e81c9';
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

    return [
        'schemas' => [],
        'phases' => [
            [
                'category' => 'moto',
                'id' => $phaseId,
                'workflow_code' => 'harley_custom_v1',
                'phase_code' => 'phase-10',
                'revision' => 24,
                'kind' => 'phase',
                'name' => 'Phase 10 — Video prompt writer, by keyframe or references, on the approved timeline',
                'sort_order' => 10,
                'prompt_content' => $prompt,
                'content_sha256' => hash('sha256', $prompt),
                'needs' => null,
                'parallel_with' => null,
                'stop' => null,
                'status' => 'published',
                'is_current' => 1,
                'based_on_id' => '11c1281c-da19-41ca-be10-76a0d35c5a9f',
                'source_file' => null,
                'source_section_key' => null,
                'change_note' => 'Phase 10 moto revision 24 (release moto-cinematic-3s-v9, cùng đầu vào moto-clip-prompt-input-v12, schema MotoClipPrompt@1.0.1 + MotoClipPlan@3.0.0 như revision 23): xoá các câu bắt AI trả ghi chú "Risk:" / "Suggest:" — bỏ bước tìm "điều rủi ro và điều chỉ giúp thêm" ở phần 1, bỏ câu một thay đổi sự kiện/người/camera là flag "Suggest:" ở phần 5, bỏ cả mục flags "Risk:"… "write it as approved and report the risk" ở phần 6; flags chỉ có câu khi status fail, nói đầu vào hỏng ở đâu. Người dùng trả tiền cho prompt đúng, không cho danh sách rủi ro.',
                'created_by' => 'db:seed AiPhaseSeeder',
                'created_at' => $at,
                'published_at' => $at,
            ],
        ],
        'links' => [
            $link('0955000c-126d-4ed6-b541-6ce868095128', '8330ac00-5f19-4b69-8d61-d1fa22769c93', 'clip_plan'),
            $link('c500ef1e-e81a-41ce-a3c0-a5c5fe2f975d', '8e0da8b5-5e72-490d-b9db-5a2d68986fbe', 'clip_prompt'),
        ],
    ];
})();
