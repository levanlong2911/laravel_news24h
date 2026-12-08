<?php

return (static function (): array {
    $at = '2026-12-02 18:00:00';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/moto-cinematic-3s-v10/';
    $read = static function (string $file) use ($dir): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto release moto-cinematic-3s-v10: '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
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
    $link = static fn (string $id, string $phaseId, string $schemaId, string $slot): array => [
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
            $phase('480ac737-1368-453c-9048-d4afe36d3e17', 'phase-2', 6, 'Phase 2 — Custom Motorcycle Design DNA, chosen among directions and readable on film', 2, 'phase-2-rev6.md', '43bec9e0-22aa-4b7b-ab75-b095c6bffef8',
                'Phase 2 moto revision 6 (release moto-cinematic-3s-v10; đầu vào moto-dna-input-v3, format moto-dna-v2 và schema MotoDna@2.0.0 giữ nguyên; nền là revision 5): bỏ dáng mặc định "low, long custom" và các câu kéo về tiết chế (chủ đề chỉ ở "selected assemblies", không yêu cầu ornament, nhấn kim loại cổ điển); thay bằng mục Choose the direction — phác ít nhất ba hướng khác nhau ở các lựa chọn brief để mở (loại chủ đề, phong cách và dáng, bảng màu, mật độ ornament), so với nguồn và concept_history — không lặp tổ hợp nhận diện của concept trước, được dùng lại màu, dáng hay kỹ thuật phổ biến khi brief yêu cầu hoặc tổ hợp vẫn khác rõ — rồi chọn một, phát triển đến nơi (chủ đề đổi hình khối, cấu trúc hoặc vật liệu, không chỉ màu hay hoa văn); mục Make it readable on film — nhận ra xe ở cảnh toàn, trung, cận trong khung dọc, không dựa vào chi tiết vài milimét hay một kiểu ánh sáng; theme là một ý cụ thể nhìn thấy được; ít nhất một identity cue đọc được ở cảnh toàn; hero_moment cho thấy điều làm concept khác biệt; thêm hai mục rà (không lặp tổ hợp nhận diện của concept trước; theme hiện ra ở hình khối). concept_history của đầu vào v3 có thêm color_direction, motif_placement và emotion của mỗi concept trước.'),
            $phase('681ba77e-362f-485d-8bdd-a0e184ea3d01', 'phase-3', 17, 'Phase 3 — Custom design in seven stages, assembled, at the density the DNA chose (Harley-Davidson custom)', 3, 'phase-3-rev17.md', 'a34305c2-c8c0-4af8-8494-6a16e7345651',
                'Phase 3 moto revision 17 (release moto-cinematic-3s-v10; format moto-design-v3, đầu vào moto-design-input-v2, protocol moto-design-assembly-v1 và schema MotoDesign@3.0.0 giữ nguyên; nền là revision 16): viết lại "One coherent idea" thành "One coherent idea, at the density the DNA chose" — DNA để trơn thì giữ trơn, DNA phủ chủ đề thì mỗi cụm một cách xử lý cùng ngôn ngữ, không rút DNA phong phú thành vài điểm nhấn và không trang trí DNA tối giản; thay "Coherent, not cluttered" bằng "Readable at every scale" — nhận ra xe ở cảnh toàn, trung, cận trong khung dọc, ornament và marking đủ lớn ở nơi phim cho thấy; mỗi identity cue thành must_keep rule có refs là các part mang nó và các part đó quyết định hình, cỡ, vật liệu, hoàn thiện. Phần còn lại giữ nguyên chữ.'),
            $phase('666c0b9c-234b-4394-b2de-af7c5ef8f36d', 'phase-4', 20, 'Phase 4 — Story and script with the amount of action planned against the takes', 4, 'phase-4-rev20.md', 'bc9cd138-32a6-4df1-be68-2db1324c5cbc',
                'Phase 4 moto revision 20 (release moto-cinematic-3s-v10; đầu vào moto-script-input-v6, format moto-script-v3 và schema MotoScript@3.1.0 giữ nguyên; nền là revision 19): ngân sách đã có nhưng lượt Razor vẫn dồn hành động (5 shot ba sự kiện trong 3 giây) — thay đoạn "The whole script… holds at most film.events_max" bằng bước Amount of action lập trước khi viết sự kiện: mỗi beat nhận số take hành động của nó cần ở nhịp tự nhiên (chuẩn bị, di chuyển, thao tác, lúc đọc kết quả), tổng take kể cả ending trong film.shots_max, không vừa thì kể ít hành động hơn, không ép nhiều hành động vào một take; mục rà Amount cộng take thay vì đếm sự kiện; hành động trong sức người: phần mà kích thước hay khối lượng của design cho thấy quá nặng hoặc quá lớn thì do người hoặc thiết bị tạm của build state di chuyển, không một người; nguồn không cho cách di chuyển thì chỉ bỏ thao tác khỏi các beat khi checkpoint và quãng thời gian cho phép, beat sau mở đúng trạng thái nguồn, beat bắt buộc thể hiện thao tác thì ghi vào flags, không tự chuyển vị trí; nhân vật đi cùng khung phân biệt bằng dáng, tóc, kiểu và màu quần áo, một dấu hiệu rõ, cả khi đồ bảo hộ che mặt; Idea kể bằng ít sự kiện nhất để chiếc xe chiếm phần lớn phim; hero là câu trả lời cho câu hỏi hình ảnh của cảnh mở và có đủ take; want/change hiện bằng hành động hoặc phản ứng nhìn thấy; kết nối kết với mở bằng một motif quay lại.'),
            $phase('0d3de56f-e045-4083-a9c8-1a0317154212', 'phase-7', 23, 'Phase 7 — Shot plan in seven steps, each event given the time it takes', 7, 'phase-7-rev23.md', '1ba3290f-6b0a-4ccd-b42c-e9d0313c0097',
                'Phase 7 moto revision 23 (release moto-cinematic-3s-v10; đầu vào moto-shots-input-v14, format moto-shots-v3 và schema MotoShots@3.0.0 giữ nguyên; nền là revision 22): thay "prefer one or two events when practical" bằng cách giao thời gian — mỗi sự kiện được thời gian nó cần ở nhịp tự nhiên (chuẩn bị, di chuyển, thao tác, lúc đọc kết quả), nhiều sự kiện chung một take chỉ khi cộng lại vừa 3000 ms, sự kiện dài chạy qua các shot liền kề start/continue/finish; azimuth là vị trí camera quanh xe tính từ đầu xe, trái–sau nằm giữa 90 và 180; số camera và start_pose là camera ở 0 ms, nơi đoạn path đầu bắt đầu, end_pose là nơi đoạn cuối kết thúc ở 3000 ms, các đoạn nối không nhảy, lời tả tư thế nằm đúng chỗ số đặt (lượt Razor SC09_SH01 ghi 70 nhưng lời là trái–sau); điều shot phải cho đọc được đủ lớn trong khung 9:16 và đủ lâu; cỡ hình chọn theo điều shot phải truyền đạt, cận khi chi tiết cần hiểu không đọc được ở cỡ rộng hơn, không macro, shot hay góc thêm chỉ để đa dạng.'),
            $phase('ec5bbd46-3abf-42ad-bf01-63ae8504e7e7', 'phase-9', 9, 'Phase 9 — Keyframe image prompt, composed or edited, for a master and a delivery frame, with the camera azimuth convention', 9, 'phase-9-rev9.md', '45bce594-6272-45b5-a029-e3a8ca9b3f6a',
                'Phase 9 moto revision 9 (release moto-cinematic-3s-v10; đầu vào moto-keyframe-prompt-input-v6 và schema giữ nguyên; nền là revision 8): khai quy ước camera mà lượt Razor SC09_SH01 phải đoán và gắn cờ "Please confirm" — azimuth là vị trí camera quanh xe tính từ đầu xe (0 trước, 90 trái người lái, 180 sau, 270 phải), elevation 0 ngang, dương nhìn xuống; khi lời tả tư thế camera của shot đứng khác số thì nêu cả hai thành conflict, không tự chọn; tên xe và mọi tên nội bộ không đưa vào prompt (lượt Razor chép "Indigo Bezel" vào văn bản gửi model ảnh), chỉ tả xe bằng điều camera thấy. Phần còn lại giữ nguyên chữ.'),
        ],
        'links' => [
            $link('e7c9b70c-8bcb-4b3e-ad20-86df1f67a57e', '480ac737-1368-453c-9048-d4afe36d3e17', 'c8514b0c-c340-4d94-bbd0-eaced2c9f259', 'dna'),
            $link('d2349e62-25dc-46ff-bd8e-fa02fdc36a73', '681ba77e-362f-485d-8bdd-a0e184ea3d01', 'f6005287-dbc4-4408-9aa8-40e59da93c7d', 'design'),
            $link('b9a699c8-1951-4dc8-a635-2aa08bb503c2', '666c0b9c-234b-4394-b2de-af7c5ef8f36d', '90f0c0e8-c75a-4177-9dff-560c74799beb', 'script'),
            $link('c115bf48-08ad-48dc-8de5-f632499edbf9', '0d3de56f-e045-4083-a9c8-1a0317154212', '213e1afe-f1a3-4cb2-81e0-94f7d2e916e3', 'shots'),
            $link('09f1fab3-ed7f-48c9-a91d-81000e5f26c7', 'ec5bbd46-3abf-42ad-bf01-63ae8504e7e7', 'd1c66641-1ff7-41ef-900d-7c08bf57b3a2', 'keyframe_prompt'),
        ],
    ];
})();
