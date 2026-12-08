<?php

return (static function (): array {
    $at = '2026-12-05 23:00:00';
    $release = 'moto-cinematic-3s-v19';
    $dir = dirname(__DIR__, 3).'/resources/ai/moto/releases/'.$release.'/';
    $read = static function (string $file) use ($dir, $release): string {
        $content = file_get_contents($dir.$file);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Moto release '.$release.': '.$file.' is missing or empty.');
        }

        return str_replace("\r\n", "\n", $content);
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

    $scenesSchema = '4b5b2fcb-f18b-4ed4-ba8a-7b975475fe58';
    $phaseSix = '9625bf2b-2e05-464b-b267-fdfda820d93e';
    $phaseSixRevision19 = '9404b108-7d86-49e6-963f-63d11de68d18';

    return [
        'schemas' => [],
        'phases' => [
            $phase($phaseSix, 'phase-6', 18, 'Phase 6 — Staging of an approved film script', 6, 'phase-6-rev18.md', '704e3f11-99e4-419a-aed4-21f66ce4cfc2',
                'Phase 6 moto revision 18 (release moto-cinematic-3s-v19; đầu vào moto-scenes-input-v10, format moto-scenes-v4, schema MotoScenes@4.0.0 gửi qua API): như revision 17 nhưng nhận toàn bộ part (kèm extent gốc) và toàn bộ connection của thiết kế mà kịch bản ghim, feature beat nhắc; tách ba trường hợp nguồn không nói — giả định dàn dựng (ghi staging_assumption), thông tin thực thi cho bước sau (toạ độ, mount point, đường chuyển động, thời điểm thao tác; không phải xung đột), và thiếu/trái nội dung nguồn (dựng bằng ID có sẵn, chỉ khi không dựng được mới ghi xung đột chặn); máy gia công ở trạng thái chạy lúc thao tác, được chuyển từ tắt sang chạy ngay trước thao tác; không được bỏ yêu cầu rõ của nguồn rồi ghi xung đột không chặn để trả ok; khối repair khi được hỏi lại sau kiểm nội dung.'),
            $phase($phaseSixRevision19, 'phase-6', 19, 'Phase 6 — Staging of an approved film script', 6, 'phase-6-rev19.md', $phaseSix,
                'Phase 6 moto revision 19 (release moto-cinematic-3s-v19; đầu vào moto-scenes-input-v10, format moto-scenes-v4, schema MotoScenes@4.0.0 gửi qua API): như revision 18, một lượt gọi; bỏ đoạn giới thiệu repair và mục REPAIR; trạng thái động cơ/đèn chỉ khai khi nguồn nói rõ trạng thái vật lý, tín hiệu âm thanh (kể cả trong transition_intent) không đủ căn cứ; một operation có thể gộp các bước liên quan khi thứ tự, điều kiện và kết quả vẫn rõ; conflict chỉ ghi vấn đề nguồn chưa giải quyết, không giải thích lựa chọn dàn dựng; phần mềm thực thi thao tác là thông tin thực thi; SELF-REVIEW đối chiếu từng beat với phần dàn dựng.'),
        ],
        'links' => [
            $link('0ad74d4c-2319-45eb-85c8-2aac8ed0f746', $phaseSix, $scenesSchema, 'output', 'scenes'),
            $link('b9b593bc-c783-4c19-bfa6-7c92bc4a8ca1', $phaseSix, $scenesSchema, 'input', 'api_output_template'),
            $link('1f946163-1db8-4416-8439-d609030e551e', $phaseSixRevision19, $scenesSchema, 'output', 'scenes'),
            $link('682736e9-4042-4d99-bb28-ed41426c4630', $phaseSixRevision19, $scenesSchema, 'input', 'api_output_template'),
        ],
    ];
})();
