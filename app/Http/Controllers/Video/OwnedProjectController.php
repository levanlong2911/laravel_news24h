<?php

namespace App\Http\Controllers\Video;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Services\Video\ProjectOwnershipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The base of a controller that acts on one video project: who may act on it, who sent the request, and the answer to
 * a run taken into the queue. It needs nothing of VideoProjectService, so a controller of one phase (Phase 1, Phase 2)
 * depends only on the service of its phase; VideoController adds what the older screens still read from
 * VideoProjectService.
 */
abstract class OwnedProjectController extends Controller
{
    protected const CANCELLED = 'Đã huỷ lượt đang chờ trong hàng đợi — job sẽ bỏ qua lượt này, không gọi model.';

    public function __construct(protected ProjectOwnershipService $ownership) {}

    /** @return void 404 when the project does not exist, 403 when the signed-in admin may not work on it; only its id and owner are read */
    protected function ownedProject(string $id): void
    {
        $project = $this->ownership->find($id);

        abort_if($project === null, 404);

        $this->authorizeProject($project);
    }

    protected function authorizeProject(VideoProject $project): void
    {
        $actor = $this->actor();

        if ($actor === null || Gate::forUser($actor)->denies('update', $project)) {
            abort(403);
        }
    }

    protected function actor(): ?Admin
    {
        $user = auth()->user();

        return $user instanceof Admin ? $user : null;
    }

    protected function actorId(): ?string
    {
        $actor = auth()->id();

        return $actor === null ? null : (string) $actor;
    }

    /** @return ?array{id: string, name: string} */
    protected function requester(): ?array
    {
        $user = auth()->user();

        return $user === null ? null : ['id' => (string) $user->getAuthIdentifier(), 'name' => (string) ($user->name ?? '')];
    }

    /** @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse a run taken into the queue: 202 for a script, the page with a notice for a form */
    protected function queued(Request $request, string $id, VideoPlanningStage $stage, string $label, string $page)
    {
        return $request->expectsJson()
            ? response()->json(['status' => (string) $stage->status, 'stage_id' => (string) $stage->id, 'status_url' => route('video-projects.stage-status', [$id, $stage->id])], 202)
            : redirect()->to($page)->with('success', "Đã đưa lượt {$label} vào hàng đợi — chạy nền trên server; đóng trang vẫn chạy tiếp, trang tự cập nhật khi xong.");
    }
}
