<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\ProjectOwnershipService;
use Illuminate\Http\Request;

/** Phase 2 (Design DNA) of a project: run and reset. Depends only on its own service and on who owns the project. */
final class DesignDnaController extends OwnedProjectController
{
    public function __construct(
        ProjectOwnershipService $ownership,
        private readonly DesignDnaService $designDna,
    ) {
        parent::__construct($ownership);
    }

    public function run(Request $request, string $id)
    {
        // Quyền trên dự án được kiểm trước khi đọc input hay tạo lượt nào.
        $this->ownedProject($id);
        $data = $request->validate(['operation_id' => ['required', 'uuid']], ['operation_id.*' => 'Thiếu mã thao tác — tải lại trang.']);

        [$stage, $reason] = $this->designDna->run(
            projectId: $id,
            regenerate: $request->boolean('regenerate'),
            operationId: (string) $data['operation_id'],
            requester: $this->requester(),
        );

        if ($stage === null) {
            return back()->with('error', $reason);
        }

        if ($reason === 'queued') {
            return $this->queued($request, $id, $stage, 'tạo DNA', route('video-projects.anchor', $id));
        }

        return back()->with('success', match ($reason) {
            'cached' => 'Prompt Phase 2 và kết quả Phase 1 không đổi — dùng lại DNA đã lưu, không gọi model.',
            'replayed' => 'Thao tác này đã chạy trước đó — không gọi model lần nữa.',
            default => 'Đã lưu Design DNA theo prompt Phase 2.',
        });
    }

    public function reset(string $id)
    {
        $this->ownedProject($id);

        [$done, $reason] = $this->designDna->reset($id);

        return $done
            ? back()->with('success', $reason === 'pending' ? self::CANCELLED : 'Đã reset lượt tạo DNA bị kẹt.')
            : back()->with('error', $reason);
    }
}
