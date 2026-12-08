<?php

return (static function (): array {
    $at = '2026-12-03 18:00:00';
    $release = 'moto-cinematic-3s-v11';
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

    $evidenceApiSchema = '88de685b-b661-471f-8b37-48c50c1d7d97';
    $evidenceApiEntriesSchema = '3bb5de35-595b-4734-a36d-458c53b15494';
    $dnaApiSchema = '65896df5-4568-4cc4-aa90-5b1c0e08da82';
    $designApiSchema = '32b734ed-6d86-4d82-b483-874adf039885';
    $phaseOne = 'b129075a-143d-4e19-9a35-7de8db9b16a1';
    $phaseOneEntries = 'f19f5237-dac8-46aa-b0ea-70df8c1b93b7';
    $phaseTwo = '85674279-bf65-4102-8f79-31c40ec949a7';
    $phaseThree = 'ddf3ee0a-5dc8-48aa-916e-d4d5f9cbe957';
    $designCompactSchema = '29fd3134-61ee-4f98-82b4-e5afce493cff';
    $phaseThreeCompact = 'dc26644a-a0dd-46a7-a95b-f0ca89890c51';
    $designRowsSchema = '8cb1682f-30be-41c7-a882-22c2398932e6';
    $phaseThreeRows = '1e2c6adc-5198-4459-9484-52fb31c31041';

    return [
        'schemas' => [
            $schema($evidenceApiSchema, 'MotoEvidenceApiOutput', '1.0.0', 'MotoEvidenceApiOutput-1.0.0.schema.json', 'Moto Phase 1 — the answer moto-evidence-v1 as the API holds it (Structured Outputs)',
                'MotoEvidenceApiOutput 1.0.0 (release moto-cinematic-3s-v11): schema gửi API trong output_config.format cho Phase 1, cùng các trường của MotoEvidence 1.0.0, viết trong tập con JSON Schema mà Structured Outputs nhận (không minLength, không \S, không lượng từ mở, không alternation trong pattern). Những luật API không giữ được — luật trạng thái của subject, tám mục self_check theo thứ tự, số lượng, pattern ID — vẫn do PHP kiểm bằng MotoEvidence 1.0.0 như trước. Phase 1 liên kết nó là input/api_output_template, không phải output.'),
            $schema($evidenceApiEntriesSchema, 'MotoEvidenceApiOutput', '2.0.0', 'MotoEvidenceApiOutput-2.0.0.schema.json', 'Moto Phase 1 — the answer as facts and features entries the API can compile (Structured Outputs)',
                'MotoEvidenceApiOutput 2.0.0 (release moto-cinematic-3s-v11): bản 1.0.0 bị Anthropic từ chối khi gọi thật (HTTP 400 "The compiled grammar is too large", lượt a35ea810 ngày 03/12/2026); dò bằng API thật cho thấy ngưỡng theo tổng số object và trường sau khi bung $ref, regex rất nặng, bỏ union hay bỏ regex riêng lẻ không đủ. Bản này giữ mọi giá trị của MotoEvidence 1.0.0 dưới dạng gọn: 11 giá trị đơn của source_identity và base cùng intent thành inspiration.facts [{field, value, evidence}] (designers mỗi người một entry), năm danh sách signatures, styling, chassis, powertrain, technology thành inspiration.features [{group, id, feature, applies_to, evidence}]; subject, specs, visuals, claims, issues, self_check giữ nguyên. format là moto-evidence-entries-v1. Code (converter moto-evidence-api-entries-v1) đổi về bản ghi moto-evidence-v1 — giá trị không có entry thành null, từ chối trường lặp, value rỗng, id sai tiền tố nhóm — rồi lưu bản ghi đó; phản hồi gốc của API lưu riêng. Đã thử đúng file này với API: được nhận (HTTP 200).'),
            $schema($dnaApiSchema, 'MotoDnaApiOutput', '1.0.0', 'MotoDnaApiOutput-1.0.0.schema.json', 'Moto Phase 2 — the answer moto-dna-v2 as the API holds it (Structured Outputs)',
                'MotoDnaApiOutput 1.0.0 (release moto-cinematic-3s-v11): schema gửi API trong output_config.format cho Phase 2, cùng các trường của MotoDna 2.0.0 trong tập con JSON Schema của Structured Outputs; method là enum 42 giá trị thay pattern alternation; chiều cao người lái là integer, khoảng 140–210 để PHP kiểm. Số lượng phần tử, khoảng chiều cao, chữ limits theo basis và feature thấy khi đứng yên vẫn do PHP kiểm bằng MotoDna 2.0.0. Phase 2 liên kết nó là input/api_output_template.'),
            $schema($designApiSchema, 'MotoDesignApiOutput', '1.0.0', 'MotoDesignApiOutput-1.0.0.schema.json', 'Moto Phase 3 — the generation answer of moto-design-assembly-v1 as the API holds it, its open objects written as entries (Structured Outputs)',
                'MotoDesignApiOutput 1.0.0 (release moto-cinematic-3s-v11): schema gửi API cho Phase 3, cùng các trường của generation schema moto-design-assembly-v1. Ba object có khoá không biết trước — parts[].points, features[].measures, motorcycle.specs.justifications — viết thành danh sách entry {key, value} vì Structured Outputs buộc additionalProperties false và tài liệu chỉ dùng mảng khi không biết trước khoá; code (converter moto-design-api-entries-v1) đổi lại thành object, từ chối khoá trùng, rồi PHP ghép và kiểm như cũ. Enum id feature, departure và nguồn dna_coverage điền lúc chạy từ nguồn của lượt. Phase 3 liên kết nó là input/api_output_template; bản thiết kế lưu vẫn là MotoDesign 3.0.0.'),
            $schema($designCompactSchema, 'MotoDesignApiOutput', '2.0.0', 'MotoDesignApiOutput-2.0.0.schema.json', 'Moto Phase 3 - compact rows for one Structured Outputs response',
                'Static compact transport: repeated scalar fields use documented typed columns, nullable values use zero/one value lists, numeric specs share a keyed table. Converter moto-design-api-compact-v1 restores every field, then the existing assembly validates the full generation schema and MotoDesign@3.0.0. Old 1.0.0 and revision 18 remain immutable. Local round-trip and regression tests only; provider compilation and speed require a real approved run.'),
            $schema($designRowsSchema, 'MotoDesignApiOutput', '3.0.0', 'MotoDesignApiOutput-3.0.0.schema.json', 'Moto Phase 3 — the design as rows by kind, every value a cell (Structured Outputs)',
                'MotoDesignApiOutput 3.0.0 (release moto-cinematic-3s-v11): bản 2.0.0 vẫn bị Anthropic từ chối "compiled grammar is too large" (lượt a35ee6c3 ngày 03/12/2026, 41 object, 297 nút sau khi bung $ref). Giới hạn grammar của Anthropic phụ thuộc nhiều yếu tố, không có ngưỡng công bố; số nút sau khi bung $ref chỉ là thước đo cục bộ: trong các lượt thử 03/12, bản không regex qua ở ≤110 nút và trượt từ 167 nút. Bản này 53 nút: data gồm motorcycle (row + departures), parts, features, build_states (mỗi mục một row và rows) và rows chung; mỗi hàng của rows mở đầu bằng ô kind, mỗi giá trị là một ô — danh sách chuỗi, [] là null, số và boolean viết thành chuỗi. Giữ enum id feature, departure và khoá dna_coverage điền lúc chạy. Converter moto-design-api-rows-v1 đặt từng ô vào cột của câu trả lời compact rồi đi tiếp moto-design-api-compact-v1, PHP kiểm đầy đủ generation schema và MotoDesign@3.0.0 như cũ; bước compact đọc MotoDesignApiOutput 2.0.0 và 1.0.0 từ thư mục release như trước. Đã thử API thật trước khi seed (haiku5, max_tokens 64): HTTP 200 — chỉ chứng minh API biên dịch được schema, chưa chứng minh model sinh đủ thiết kế.'),
        ],
        'phases' => [
            $phase($phaseOne, 'phase-1', 3, 'Phase 1 — Inspiration evidence (custom motorcycle)', 1, 'phase-1-rev3.md', 'a31f316f-fcdd-4ae1-afe2-d181998df529',
                'Phase 1 moto revision 3 (release moto-cinematic-3s-v11; đầu vào phase1-article-v1, format moto-evidence-v1 và schema MotoEvidence@1.0.0 giữ nguyên; nền là revision 2): câu trả lời trả qua API Structured Outputs theo MotoEvidenceApiOutput@1.0.0. Viết lại đoạn đầu mục Output — API giữ trường và kiểu, code kiểm phần còn lại theo JSON Schema dưới prompt (luật trạng thái của subject, tám mục rà theo thứ tự, pattern ID, issue mà mục rà mở phải có); chỉ trả kết quả cuối, không bản nháp, không báo cáo suy luận. Phần còn lại giữ nguyên chữ.'),
            $phase($phaseOneEntries, 'phase-1', 4, 'Phase 1 — Inspiration evidence (custom motorcycle)', 1, 'phase-1-rev4.md', $phaseOne,
                'Phase 1 moto revision 4 (release moto-cinematic-3s-v11; đầu vào phase1-article-v1, bản ghi moto-evidence-v1 và schema MotoEvidence@1.0.0 giữ nguyên; nền là revision 3): trả qua API theo MotoEvidenceApiOutput@2.0.0 (format moto-evidence-entries-v1) vì schema 1.0.0 của revision 3 bị API từ chối "compiled grammar is too large". Viết lại mục Output — tách rõ định dạng đầu ra API (moto-evidence-entries-v1) và bản ghi lưu (moto-evidence-v1); giá trị đơn của source_identity, base và intent thành inspiration.facts (chỉ designers được nhiều fact), năm danh sách đặc điểm thành inspiration.features có group, code đổi về bản ghi moto-evidence-v1; bỏ câu nói code kiểm luật trạng thái và pattern ID theo schema dưới prompt (bộ kiểm chỉ kiểm cấu trúc). Viết lại các câu theo dạng mới: giá trị thiếu là không có fact (không còn "null"), quy ước ID ghi rõ năm danh sách trong features giữ số riêng, field của issue là đường dẫn của bản ghi chứ không phải của facts/features, mục rà completeness và contract, câu "missing fact, [] hoặc issue". Phần còn lại giữ nguyên chữ.'),
            $phase($phaseTwo, 'phase-2', 7, 'Phase 2 — Custom Motorcycle Design DNA, chosen among directions and readable on film', 2, 'phase-2-rev7.md', '480ac737-1368-453c-9048-d4afe36d3e17',
                'Phase 2 moto revision 7 (release moto-cinematic-3s-v11; đầu vào moto-dna-input-v3, format moto-dna-v2 và schema MotoDna@2.0.0 giữ nguyên; nền là revision 6): câu trả lời trả qua API Structured Outputs theo MotoDnaApiOutput@1.0.0. Viết lại câu về định dạng trả lời — API giữ trường và kiểu, code kiểm theo schema phần API không giữ được (số phần tử, khoảng chiều cao người lái, chữ limits theo basis, feature thấy khi đứng yên); điền mọi trường bắt buộc bằng tiếng Anh ngắn, cụ thể, không bình luận hay bản nháp. Phần còn lại giữ nguyên chữ.'),
            $phase($phaseThree, 'phase-3', 18, 'Phase 3 — Custom design in seven stages, assembled, at the density the DNA chose (Harley-Davidson custom)', 3, 'phase-3-rev18.md', '681ba77e-362f-485d-8bdd-a0e184ea3d01',
                'Phase 3 moto revision 18 (release moto-cinematic-3s-v11; format moto-design-v3, đầu vào moto-design-input-v2, protocol moto-design-assembly-v1 và schema MotoDesign@3.0.0 giữ nguyên; nền là revision 17): câu trả lời trả qua API Structured Outputs theo MotoDesignApiOutput@1.0.0. Viết lại mục Output — API giữ trường và kiểu; points, measures và specs.justifications viết thành danh sách entry {"key", "value"}, mỗi khoá một entry, không lặp khoá, part không có điểm tên thì points: []; code đổi lại thành object rồi PHP ghép bản ghi, chỉ dùng khi bản đã đổi khớp đúng generation schema. Câu dẫn generation schema và câu về specs.justifications đổi theo dạng entry. Phần còn lại giữ nguyên chữ.'),
            $phase($phaseThreeCompact, 'phase-3', 19, 'Phase 3 - complete custom design through compact Structured Outputs', 3, 'phase-3-rev19.md', $phaseThree,
                'Revision 19 keeps all design requirements and assembly protocol moto-design-assembly-v1, but writes the single response in moto-design-compact-v1 through MotoDesignApiOutput@2.0.0. Explicit column layouts, numeric specs and nullable encoding replace repeated wire objects; PHP restores names and types, without inventing design content, before the existing full checks. No repair call or prompt-only fallback.'),
            $phase($phaseThreeRows, 'phase-3', 20, 'Phase 3 — Custom design in seven stages, assembled, at the density the DNA chose (Harley-Davidson custom)', 3, 'phase-3-rev20.md', $phaseThreeCompact,
                'Phase 3 moto revision 20 (release moto-cinematic-3s-v11; format moto-design-v3, đầu vào moto-design-input-v2, protocol moto-design-assembly-v1 và schema MotoDesign@3.0.0 giữ nguyên; nền là revision 19): trả qua API theo MotoDesignApiOutput@3.0.0 (format moto-design-rows-v1) vì schema 2.0.0 của revision 19 vẫn bị API từ chối "compiled grammar is too large". Viết lại mục Output — mỗi giá trị là một ô (danh sách chuỗi, [] là null, số và boolean viết thành chuỗi; trường một giá trị có đúng một giá trị, cột danh sách giữ mọi phần tử); data gồm motorcycle, parts, features, build_states và rows chung, hàng mở đầu bằng ô kind; chi tiết của part, mode và measure của feature, checkpoint của giai đoạn là hàng của chính nó; line, condition, in_progress, exception nêu cha ở cột đầu; điểm là cột x, y, z; một hàng spec cho mỗi thông số bắt buộc kể cả hai lốp; đúng một hàng rider, năm rider_point, một display; part cố định không có hàng configuration; fail thì row motorcycle và mọi danh sách của data là []. Câu về cách mã hoá ở mục Task và Sources, câu về specs.justifications đổi theo dạng hàng. Phần còn lại giữ nguyên chữ.'),
        ],
        'links' => [
            $link('dedc5d12-d617-4e77-b34a-c14d6e9280ad', $phaseOne, 'a31f28be-df0c-495d-8d37-57edb3568385', 'output', 'evidence'),
            $link('186e6ccc-b99c-4443-b977-13e4d6365491', $phaseOne, $evidenceApiSchema, 'input', 'api_output_template'),
            $link('20e4e41f-4430-4f17-9bf5-656bab9e2e66', $phaseOneEntries, 'a31f28be-df0c-495d-8d37-57edb3568385', 'output', 'evidence'),
            $link('c9a3cfe6-a467-4ca9-aa91-d3f1ef3e7d13', $phaseOneEntries, $evidenceApiEntriesSchema, 'input', 'api_output_template'),
            $link('4a904ab5-52dd-4b92-9a3e-5b4b2efa547b', $phaseTwo, 'c8514b0c-c340-4d94-bbd0-eaced2c9f259', 'output', 'dna'),
            $link('6d406438-c159-463a-b3c9-454e6e3855f1', $phaseTwo, $dnaApiSchema, 'input', 'api_output_template'),
            $link('1ef1ac1d-4499-4156-a447-80a3966d9212', $phaseThree, 'f6005287-dbc4-4408-9aa8-40e59da93c7d', 'output', 'design'),
            $link('5d0de9fb-0749-4010-9ed4-bfe97e7ab178', $phaseThree, $designApiSchema, 'input', 'api_output_template'),
            $link('a681cab8-b05e-4faa-978c-2659703670ce', $phaseThreeCompact, 'f6005287-dbc4-4408-9aa8-40e59da93c7d', 'output', 'design'),
            $link('b45e8165-67a6-498f-94c8-e45cc39e44fb', $phaseThreeCompact, $designCompactSchema, 'input', 'api_output_template'),
            $link('14eba12c-2baf-494a-95ef-a3bcb14cdbbe', $phaseThreeRows, 'f6005287-dbc4-4408-9aa8-40e59da93c7d', 'output', 'design'),
            $link('fd7f40c9-cfd5-4b85-b26a-7ff3e99ef666', $phaseThreeRows, $designRowsSchema, 'input', 'api_output_template'),
        ],
    ];
})();
