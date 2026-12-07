<?php

return (static function (): array {
    $at = '2026-12-06 12:00:00';
    $release = 'moto-cinematic-3s-v20';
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

    $shotsSchema = '5e97b50e-555e-41ef-8d82-717d887f0e93';
    $phaseSeven = '7ff7b260-ce61-42aa-b6c2-3d8af6c2f9cd';

    return [
        'schemas' => [
            $schema($shotsSchema, 'MotoShots', '4.0.0', 'MotoShots-4.0.0.schema.json', 'Moto Phase 7 — shot plan of an approved film staging (format moto-shots-v4)',
                'MotoShots 4.0.0 (release moto-cinematic-3s-v20): kế hoạch shot từ handoff dàn dựng moto-scenes-v4 — shot SCxx_SHyy với start_ms/end_ms tính từ đầu scene, purpose; bảng hàng chuỗi use_spans, action_spans (phase whole/start/continue/finish), off_frame, must_show, camera một hàng (target_ref, scale, lens_mm, height_m, distance_m, azimuth_deg, elevation_deg), camera_path, composition một hàng, results, transition_in một hàng, conflicts; in_frame, first_frame, end_frame, assumptions, evidence_refs; status ok/partial/fail; không có thời lượng render, provider, UUID hay hash; một schema gửi API và PHP kiểm.'),
        ],
        'phases' => [
            $phase($phaseSeven, 'phase-7', 24, 'Phase 7 — Shot plan of an approved film staging', 7, 'phase-7-rev24.md', '0d3de56f-e045-4083-a9c8-1a0317154212',
                'Phase 7 moto revision 24 (release moto-cinematic-3s-v20; đầu vào moto-shots-input-v15, format moto-shots-v4, schema MotoShots@4.0.0 gửi qua API): viết mới, không kế thừa luật event/work/BS/3 s/thẻ chữ; quay bản dàn dựng đã duyệt thành shot SCxx_SHyy phủ liền từng scene, use_spans phủ từng shot và đúng cửa sổ beat, action_spans whole hoặc start→continue→finish trên shot liền nhau, in_frame/off_frame/must_show, camera một hàng và camera_path, composition, khung đầu/cuối, results sau khi action hoàn thành, transition_in theo transition của scene, dẫn chứng SRC_ hoặc IN:<đường dẫn>, conflicts và status.'),
        ],
        'links' => [
            $link('cba2c781-5b5b-41d4-a0da-f623cf48ea1e', $phaseSeven, $shotsSchema, 'output', 'shots'),
            $link('b84abd0f-a616-45cf-b789-aebb37344119', $phaseSeven, $shotsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
