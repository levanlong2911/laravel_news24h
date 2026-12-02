<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\Inspiration\InspirationService;
use App\Services\Video\ProjectOwnershipService;
use Illuminate\Http\Request;

/** Phase 1 (Inspiration) of a project: run and reset. Depends only on its own service and on who owns the project. */
final class InspirationController extends OwnedProjectController
{
    public function __construct(
        ProjectOwnershipService $ownership,
        private readonly InspirationService $inspiration,
    ) {
        parent::__construct($ownership);
    }

    public function run(Request $request, string $id)
    {
        // Quyền trên dự án được kiểm trước khi đọc input hay tạo lượt nào.
        $this->ownedProject($id);
        $data = $request->validate(['operation_id' => ['required', 'uuid']], ['operation_id.*' => 'Thiếu mã thao tác — tải lại trang.']);

        [$stage, $reason] = $this->inspiration->run(
            projectId: $id,
            operationId: (string) $data['operation_id'],
            requester: $this->requester(),
        );

        if ($stage === null) {
            return back()->with('error', $reason);
        }

        if ($reason === 'queued') {
            return $this->queued($request, $id, $stage, 'phân tích', route('video-projects.anchor', $id));
        }

        return back()->with('success', match ($reason) {
            'cached' => 'Prompt Phase 1 và nội dung bài không đổi — dùng lại phản hồi đã lưu, không gọi Haiku.',
            'replayed' => 'Thao tác này đã chạy trước đó — không gọi model lần nữa.',
            default => 'Đã lưu phản hồi Haiku theo prompt Phase 1 — chưa kiểm nội dung.',
        });
    }

    public function reset(string $id)
    {
        $this->ownedProject($id);

        [$done, $reason] = $this->inspiration->reset($id);

        return $done
            ? back()->with('success', $reason === 'pending' ? self::CANCELLED : 'Đã reset — bấm Gọi Haiku để chạy lại.')
            : back()->with('error', $reason);
    }
}
