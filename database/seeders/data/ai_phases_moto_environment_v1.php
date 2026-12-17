<?php

/**
 * The new revisions of the moto release moto-current-db-20261216-environment-v1, with their schema and links: Phase 5
 * revision 12 (from revision 11) with MotoLocations 7.0.0, which the Anthropic API refuses as a grammar that is too large;
 * revision 13, which was sent that schema in its system prompt; revision 14, the text of revision 12 with MotoLocations
 * 7.1.0, the same floor plans on the structure of 6.0.1 with every measure in the rows of one field, environment_3d,
 * which the API takes; and revision 15, the one the release pins, with MotoLocations 7.2.0. Phase 5 is sent
 * moto-locations-input-v8 — the input of revision 11 with the frame of a background and, when the design states it, the
 * size of the finished motorcycle. Revisions 12 to 14 answer moto-locations-v7: each place as a floor plan in metres and
 * each background as one camera in it; revision 15 answers moto-locations-v8: the source of each place once and no
 * measured camera. Revision 11 and MotoLocations 6.0.1 stay as they are for the projects that pinned them. Everything is
 * stored as published history (is_current 0); no stored row is changed.
 * Loaded by MotoEnvironmentV1Seeder after the data files of the releases it extends, and by AiPhaseSeeder with every
 * ai_phases*.php.
 */
return (static function (): array {
    $at = '2026-12-16 12:00:00';
    $release = 'moto-current-db-20261216-environment-v1';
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
    $phase = static function (string $id, string $code, int $revision, string $name, int $sortOrder, string $file, string $basedOnId, string $note) use ($read, $at): array {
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
            'is_current' => 0,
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

    $locationsBase = '2132e4b9-3ad5-41f2-b5db-bcfeed773f20';
    $locations = '7bf6aea8-0ef9-40fe-889a-a20753551708';
    $locationsInPrompt = 'bd3f2329-e6d7-49f0-b4ed-6afc47ec7e2b';
    $locationsSchema = '5516a15d-37e5-4c01-acca-bc26cba55deb';
    $locationsInRows = 'b053bcc1-635d-47e2-891d-6bfa75ae7787';
    $rowsSchema = '95289628-8587-4928-a7ea-d7fe86578a66';
    $locationsSource = '0722ac8d-e60e-46e8-b83d-64c4cad93b0f';
    $sourceSchema = '663916c5-a1dc-4c41-b56e-021240d34288';

    return [
        'schemas' => [
            $schema($locationsSchema, 'MotoLocations', '7.0.0', 'MotoLocations-7.0.0.schema.json', 'Moto Phase 5 — floor plans in metres and one camera for every empty background view of an approved film script (format moto-locations-v7)',
                'MotoLocations 7.0.0 (release moto-current-db-20261216-environment-v1): mỗi địa điểm là một mặt bằng số — kích thước, vùng, kiến trúc, địa hình, vật và trạng thái ánh sáng kèm số đo; mỗi ảnh nền là một khung hình framing (camera_m, target_m, vfov_deg, vùng chừa cho hành động, mốc bắt buộc). Cùng một dữ liệu ghép prompt ảnh và dựng môi trường 3D. Format moto-locations-v7; 6.0.1 giữ nguyên cho dự án đã ghim. Một schema duy nhất cho API và PHP, câu trả lời lưu nguyên dạng.'),
            $schema($rowsSchema, 'MotoLocations', '7.1.0', 'MotoLocations-7.1.0.schema.json', 'Moto Phase 5 — floor plans in metres and one camera for every empty background view of an approved film script, every measure in one field of rows (format moto-locations-v7)',
                'MotoLocations 7.1.0 (release moto-current-db-20261216-environment-v1): cùng nội dung với 7.0.0, viết trên bộ khung của 6.0.1 để API biên dịch được grammar (7.0.0 bị từ chối với HTTP 400 "The compiled grammar is too large"; bản này được nhận ngày 16/12/2026). locations và backgrounds giữ tên, công dụng và mô tả; mọi kích thước, tọa độ, vật liệu, ánh sáng và camera nằm trong environment_3d, mỗi hàng một loại theo mã ở ô đầu. Mọi ô là chuỗi, PHP kiểm số ô, số và từ theo đường dẫn. Format moto-locations-v7 giữ nguyên.'),
            $schema($sourceSchema, 'MotoLocations', '7.2.0', 'MotoLocations-7.2.0.schema.json', 'Moto Phase 5 — the source of every place in metres and the empty background views of an approved film script, with no measured camera (format moto-locations-v8)',
                'MotoLocations 7.2.0 (release moto-current-db-20261216-environment-v1): giữ nguyên bộ khung của 7.1.0 mà API đã nhận, đổi nội dung các hàng. Bỏ mọi camera hình học (CAM, SURFACE, SEEN); mỗi vật thể một hàng duy nhất gồm cả kích thước, hướng, độ nghiêng và vật liệu; vật liệu khai một lần cho mỗi địa điểm (MAT) rồi dùng chung; sáu mặt chuẩn của phòng chỉ khai vật liệu ở ROOM, PHP tự dựng từ SIZE. Ảnh nền còn một câu camera và danh sách ngắn visible_objects. Format moto-locations-v8; 7.0.0, 7.1.0 và format moto-locations-v7 giữ nguyên cho các bản đã có.'),
        ],
        'phases' => [
            $phase($locations, 'phase-5', 12, 'Phase 5 — Places, floor plans and empty background views developed from an approved film script', 5, 'phase-5-rev12.md', $locationsBase,
                'Phase 5 moto revision 12 (release moto-current-db-20261216-environment-v1; nền là revision 11; đầu vào moto-locations-input-v8, format moto-locations-v7, schema MotoLocations@7.0.0): lập mặt bằng số của từng địa điểm một lần, rồi đặt một camera có tọa độ cho mỗi ảnh nền; khai vùng trống hành động cần, hướng nắng theo la bàn, trạng thái ánh sáng dùng chung cho cùng một thời điểm; set_state chỉ ghi phần khác trạng thái gốc; tự kiểm mã tham chiếu, vật nằm trong vùng, cửa và lối không bị chắn, vùng hành động và mốc nằm trong góc nhìn trước khi trả. Giữ các luật về kịch bản, môi trường và lịch sử của revision 11.'),
            $phase($locationsInPrompt, 'phase-5', 13, 'Phase 5 — Places, floor plans and empty background views developed from an approved film script', 5, 'phase-5-rev13.md', $locations,
                'Phase 5 moto revision 13 (release moto-current-db-20261216-environment-v1; nền là revision 12; đầu vào moto-locations-input-v8, format moto-locations-v7 và schema MotoLocations@7.0.0 giữ nguyên): không gửi JSON Schema qua API nữa vì API từ chối schema của revision 12 với HTTP 400 "The compiled grammar is too large" (lượt a3793dcd ngày 16/12/2026, 0 token); schema nằm trong system prompt và PHP kiểm câu trả lời theo đúng schema đó. Chỉ thay câu nói về định dạng trả về ở mục Output, phần còn lại giữ nguyên chữ.'),
            $phase($locationsInRows, 'phase-5', 14, 'Phase 5 — Places, floor plans and empty background views developed from an approved film script', 5, 'phase-5-rev14.md', $locations,
                'Phase 5 moto revision 14 (release moto-current-db-20261216-environment-v1; nền là revision 12, giữ nguyên từng chữ; đầu vào moto-locations-input-v8, format moto-locations-v7): chỉ đổi schema sang MotoLocations@7.1.0 để gửi lại JSON Schema qua API, thay cho revision 13 gửi schema trong prompt (lượt ngày 16/12/2026 trả 21 hàng sai dạng).'),
            $phase($locationsSource, 'phase-5', 15, 'Phase 5 — Places, floor plans and empty background views developed from an approved film script', 5, 'phase-5-rev15.md', $locationsInRows,
                'Phase 5 moto revision 15 (release moto-current-db-20261216-environment-v1; nền là revision 14; đầu vào moto-locations-input-v8 giữ nguyên, format moto-locations-v8, schema MotoLocations@7.2.0): AI chỉ cung cấp dữ liệu nguồn và quyết định sáng tạo, ứng dụng tự suy ra và kiểm hình học. Bỏ phần đặt camera có tọa độ và phần tự kiểm góc nhìn; mỗi địa điểm khai một lần, mỗi vật thể khai một lần, vật liệu khai chung; ảnh nền chỉ cần bố cục, một câu về góc nhìn và vài vật phải thấy. Giữ các luật về kịch bản, môi trường và lịch sử của revision 14.'),
        ],
        'links' => [
            $link('863ea0ca-dee5-432c-8c8b-88bf400358a7', $locations, $locationsSchema, 'input', 'api_output_template'),
            $link('498bafa5-f5da-4787-803c-255a256d53f3', $locations, $locationsSchema, 'output', 'locations'),
            $link('19d92e23-a502-4877-a4e6-2187651498f4', $locationsInPrompt, $locationsSchema, 'output', 'locations'),
            $link('ba7afed0-eed7-4805-9f2b-7e22f887c87f', $locationsInRows, $rowsSchema, 'input', 'api_output_template'),
            $link('1d640608-3562-404d-8094-0ae8511d6ace', $locationsInRows, $rowsSchema, 'output', 'locations'),
            $link('0fbcaf9d-d5bf-47ba-9698-ee345989ad2d', $locationsSource, $sourceSchema, 'input', 'api_output_template'),
            $link('e34c844c-08dc-4823-8b16-d63bc338a4ec', $locationsSource, $sourceSchema, 'output', 'locations'),
        ],
    ];
})();
