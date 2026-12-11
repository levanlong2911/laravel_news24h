<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\SceneSourceService;
use App\Services\Video\SceneWriterService;
use App\Services\Video\ShotSourceService;
use App\Services\Video\ShotWriterService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class SceneController extends VideoController
{
    public function run(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $request->validate(['operation_id' => ['required', 'uuid']], ['operation_id.*' => 'Thiếu mã thao tác — tải lại trang.']);
        [$stage, $reason] = app(SceneWriterService::class)->run($id, $request->boolean('rewrite'), (string) $data['operation_id'], $this->requester());

        if ($stage === null) {
            return back()->with('error', $reason);
        }

        if ($reason === 'queued') {
            return $this->queued($request, $id, $stage, 'chia scene', route('video-projects.scene', $id));
        }

        return redirect()->route('video-projects.scene', ['id' => $id, 'stage' => $stage->id])->with('success', match ($reason) {
            'cached' => 'Nguồn và prompt không đổi — dùng lại bản chia scene đã lưu, không gọi model.',
            'replayed' => 'Thao tác này đã chạy trước đó — không gọi model lần nữa.',
            default => 'Đã lưu bản chia scene — xem kết quả kiểm rồi duyệt.',
        });
    }

    public function reset(string $id)
    {
        $this->ownedProject($id);

        [$done, $reason] = app(SceneWriterService::class)->reset($id);

        return $done ? back()->with('success', $reason === 'pending' ? self::CANCELLED : 'Đã reset lượt chia scene bị kẹt — bản đã duyệt giữ nguyên.') : back()->with('error', $reason);
    }

    public function index(string $id, ?string $scene = null, ?string $step = null)
    {
        $this->ownedProject($id);
        // The storyboard of scenes of the earlier flow was removed: a project the current scene step does not read is told so.
        if (! app(SceneSourceService::class)->supports($id)) {
            return view('video-projects.scene', $this->chrome() + app(\App\Services\Video\VideoProjectHistoryService::class)->screen($id, 'scene'));
        }

        $shown = request()->query('stage');
        $shots = request()->query('shots');

        return view('video-projects.scene', $this->chrome() + [
            'id' => $id,
            'scenesPanel' => app(SceneWriterService::class)->panel($id, is_string($shown) && Str::isUuid($shown) ? $shown : null),
            'shotsPanel' => app(ShotSourceService::class)->supports($id)
                ? app(ShotWriterService::class)->panel($id, is_string($shots) && Str::isUuid($shots) ? $shots : null)
                : null,
        ]);
    }
}
