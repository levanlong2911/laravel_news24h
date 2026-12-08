<?php

return (static function (): array {
    $at = '2026-12-04 12:00:00';
    $release = 'moto-cinematic-3s-v12';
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

    $designSchema = '6974f999-3232-4f52-bd37-b76dc746a690';
    $phaseThree = '70384b1d-584a-4f77-b6c0-29dc4b71c69d';
    $designNamedSchema = '9756381d-19ac-458d-80d8-201cebedbc88';
    $phaseThreeNamed = '93e8b8e1-6d76-48c0-bdb2-11fa9df3370f';

    return [
        'schemas' => [
            $schema($designSchema, 'MotoDesign', '4.0.0', 'MotoDesign-4.0.0.schema.json', 'Moto Phase 3 — the finished custom motorcycle as rows by kind (format moto-design-v4)',
                'MotoDesign 4.0.0 (release moto-cinematic-3s-v12): một schema duy nhất cho Phase 3 — gửi API trong output_config.format, PHP kiểm câu trả lời bằng chính nó, câu trả lời lưu nguyên dạng. Format moto-design-v4: chỉ thiết kế chiếc xe hoàn chỉnh, ba vai ROLE01 Lead Designer, ROLE02 Master Fabricator, ROLE03 Test Rider; không build_states, giai đoạn, checkpoint, from_state/until_state, installed/operable hay id BS. Dữ liệu là hàng theo kind, mỗi giá trị một ô (danh sách chuỗi, [] là null, số và boolean viết thành chuỗi); data gồm motorcycle (row + departures), parts, features và rows chung. Giá trị cố định (base, người lái, tên/kind/visible_at_rest của feature, tên vai, đơn vị, camera ghim) PHP lấy từ snapshot đầu vào của lượt. Description của schema khai mọi luật PHP kiểm sau cấu trúc. Chưa thử với API thật: chưa chứng minh Anthropic biên dịch được schema này.'),
            $schema($designNamedSchema, 'MotoDesign', '4.1.0', 'MotoDesign-4.1.0.schema.json', 'Moto Phase 3 — the finished custom motorcycle, its motorcycle and operational limits as objects with named fields (format moto-design-v4)',
                'MotoDesign 4.1.0 (release moto-cinematic-3s-v12): lượt thật a360aa5c (04/12/2026, rev21, schema 4.0.0) được API nhận schema nhưng PHP từ chối đúng luật vì 4/248 hàng lệch cột: hàng motorcycle 7 ô (concept và symmetry gộp trong một ô), ba hàng limit 11 ô (thiếu ô feature) — 4.0.0 khai mọi hàng bằng kiểu hàng chung, số cột chỉ nằm trong description nên API không giữ được. Bản này đổi data.motorcycle thành object có trường bắt buộc name, concept, symmetry, silhouette, engineering_notes, base_engine, lighting_text (chuỗi), lighting_sources (danh sách chuỗi), departures; thêm data.limits: mỗi limit là object có trường bắt buộc id, feature, otherwise, basis, applies_to_kind, applies_to_id (chuỗi hoặc null), requires, procedures, governs, otherwise_configurations, static_display (boolean), conditions (object quantity, comparator, value số); rows bỏ kind limit và condition. Phần còn lại giữ nguyên 4.0.0. Vẫn một schema cho API và PHP; câu trả lời lưu nguyên dạng; lượt 4.0.0 cũ vẫn đọc theo schema nó đã ghim. Sau khi bung $ref: 9 object, 44 trường, 72 nút (4.0.0: 7/21/44, đã được API nhận). Chưa thử 4.1.0 với API thật.'),
        ],
        'phases' => [
            $phase($phaseThree, 'phase-3', 21, 'Phase 3 — The finished custom motorcycle and its three roles (Harley-Davidson custom)', 3, 'phase-3-rev21.md', '1e2c6adc-5198-4459-9484-52fb31c31041',
                'Phase 3 moto revision 21 (release moto-cinematic-3s-v12; đầu vào moto-design-input-v2, format moto-design-v4, schema MotoDesign@4.0.0 — schema duy nhất cho API và PHP; nền là revision 20): Phase 3 chỉ thiết kế chiếc xe hoàn chỉnh. Bỏ tiến trình BS01–BS07, checkpoint, setting_brief, BS01.text và mọi trường giai đoạn; lý do chọn hướng chuyển vào motorcycle.concept. Ba vai ROLE01 Lead Designer, ROLE02 Master Fabricator, ROLE03 Test Rider. Chín mục: vai trò/mục tiêu; nguồn và quyền của DNA; ngôn ngữ thiết kế/nguyên bản/nhận diện; thông số/hình học; bộ phận/bề mặt/hệ thống/liên kết; tính năng/vận hành; ba vai; model sheet; tự kiểm và Output. Thêm: coverage là hiện thực thật trên bộ phận và luật; ảnh cần dữ kiện lặp lại được; 20–35 bộ phận là hướng dẫn, không phải trần; tự kiểm sửa ngay trong câu trả lời, kiểm coverage theo bộ phận/luật, kiểm chữ không có tên cấm, id và từ cấm, không hạ yêu cầu đã duyệt. Output chỉ tả moto-design-v4 (payload design_keys), không schema trong system prompt hay payload, không Assembly protocol. Mỗi bánh xe có mặt mang điểm axle; một bộ phận chuyển động có đúng một configuration default. 2.392 từ.'),
            $phase($phaseThreeNamed, 'phase-3', 22, 'Phase 3 — The finished custom motorcycle and its three roles (Harley-Davidson custom)', 3, 'phase-3-rev22.md', $phaseThree,
                'Phase 3 moto revision 22 (release moto-cinematic-3s-v12; đầu vào moto-design-input-v2, format moto-design-v4, schema MotoDesign@4.1.0 — schema duy nhất cho API và PHP; nền là revision 21): lượt thật a360aa5c của revision 21 bị từ chối vì hàng motorcycle gộp concept với symmetry trong một ô và ba hàng limit thiếu ô feature. Viết lại mục Output: motorcycle và mỗi limit là object có trường tên, mỗi trường chỉ giữ giá trị của chính nó; part và feature vẫn có row và rows; quy tắc số và boolean viết thành chuỗi chỉ áp cho ô; fail thì motorcycle, data và dna_coverage chỉ giữ giá trị rỗng. Mục 1 bỏ chữ "sent as rows". Phần còn lại giữ nguyên chữ. 2.400 từ.'),
        ],
        'links' => [
            $link('8ad1e48e-a34b-45f9-892d-840c8c13961e', $phaseThree, $designSchema, 'output', 'design'),
            $link('dc0f7fcf-3fac-428a-b156-7923ac60a52f', $phaseThree, $designSchema, 'input', 'api_output_template'),
            $link('6cd8687b-06d5-4c0d-8af6-f391dde1b0e6', $phaseThreeNamed, $designNamedSchema, 'output', 'design'),
            $link('1bcdc5f5-a1fc-4d92-a768-a8b9f035810e', $phaseThreeNamed, $designNamedSchema, 'input', 'api_output_template'),
        ],
    ];
})();
