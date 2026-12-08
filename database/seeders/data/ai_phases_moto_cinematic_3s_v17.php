<?php

return (static function (): array {
    $at = '2026-12-05 19:00:00';
    $release = 'moto-cinematic-3s-v17';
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

    $locationsSchema = '61650d20-78b0-49f6-b4c2-72db8fd4f393';
    $phaseFive = '8631ed0c-eb84-4866-9a7f-b5a9b7fbe091';

    return [
        'schemas' => [
            $schema($locationsSchema, 'MotoLocations', '6.0.0', 'MotoLocations-6.0.0.schema.json', 'Moto Phase 5 — physical locations, working zones and empty background views of an approved film script (format moto-locations-v6)',
                'MotoLocations 6.0.0 (release moto-cinematic-3s-v17): địa điểm LOCxx với khu vực Zxx và thiết kế bối cảnh một lần (kiến trúc, đồ vật ở trạng thái gốc, luật nhận diện); ảnh nền BGxx là một góc nhìn tĩnh của một địa điểm, ánh xạ beat qua uses[] (beat, part, sequence, zone), trạng thái đồ vật là thay đổi so với trạng thái gốc; continuity giữ cùng địa điểm và liệt kê được đổi gì; unplated cho phần beat chưa có ảnh. Không trường kích thước, câu trích hay trạng thái lắp ráp xe. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
        ],
        'phases' => [
            $phase($phaseFive, 'phase-5', 10, 'Phase 5 — Locations and empty backgrounds of an approved film script', 5, 'phase-5-rev10.md', '700769ea-c72f-4df0-9b3b-323441c0bf12',
                'Phase 5 moto revision 10 (release moto-cinematic-3s-v17; đầu vào moto-locations-input-v6, format moto-locations-v6, schema MotoLocations@6.0.0 gửi qua API): đọc trường đã chọn của kịch bản moto-script-v4 đã duyệt (variables, story, beats theo thứ tự gốc), không đọc thiết kế. Gom các lần dùng cùng một nơi vào một địa điểm có khu vực; một ảnh nền phục vụ nhiều beat, một beat đi qua nhiều khu vực theo thứ tự phần; không thêm hành động, không chia lại thời lượng, không tạo shot. Ảnh nền là môi trường trống, camera là một góc nhìn tĩnh; nguồn sáng xác định được, không mặc định hoàng hôn, xưởng tối, đường chân trời thành phố hay vệt sáng quét.'),
        ],
        'links' => [
            $link('b313f156-7ea6-4d45-9f75-7b87197e0633', $phaseFive, $locationsSchema, 'output', 'locations'),
            $link('edf6be9a-e799-4217-9ee0-ba02f38c1799', $phaseFive, $locationsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
