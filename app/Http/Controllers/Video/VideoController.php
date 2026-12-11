<?php

namespace App\Http\Controllers\Video;

use App\Enums\VideoPlanningStageStatus;
use App\Form\AdminCustomValidator;
use App\Http\Middleware\RefuseWithoutShotPlan;
use App\Models\VideoPlanningStage;
use App\Services\Video\MotoClipSourceService;
use App\Services\Video\ProjectOwnershipService;
use App\Services\Video\ShotSourceService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the video screens. Who may act on a project, the requester and the answer to
 * a queued run come from OwnedProjectController, which a phase controller extends on its own.
 */
abstract class VideoController extends OwnedProjectController
{
    protected const SHOT_PLAN_APPROVED = 'Đã duyệt kế hoạch shot thành công — kế hoạch đạt kiểm nên được duyệt tự động.';

    /** @var string what a project of a removed flow (yacht v6.3, storyboard, retired moto formats) is told: its data and history are kept, no step of the removed flow runs */
    protected const RETIRED_FLOW = 'Dự án này thuộc luồng cũ đã gỡ khỏi hệ thống — dữ liệu và lịch sử được giữ nguyên, bước này không chạy cho dự án. Chỉ luồng moto hiện hành (Phase 1–12) còn hoạt động.';

    protected AdminCustomValidator $form;

    public function __construct(AdminCustomValidator $form, ProjectOwnershipService $ownership)
    {
        parent::__construct($ownership);
        $this->form = $form;
    }

    /** @return array<string, string> */
    protected function chrome(): array
    {
        return [
            'route' => 'video-projects',
            'action' => 'admin-video-projects',
            'menu' => 'menu-open',
            'active' => 'active',
        ];
    }

    /** @return bool whether the page script of the Reference screen sent the form (vpAjaxPage) and takes only the panel the action changed, with its notice, instead of the whole page again */
    protected function wantsReferencePart(Request $request): bool
    {
        return $request->header('X-Vp-Ajax') === '1';
    }

    /** @return bool whether the shot run is the shot plan the project uses now: a run that passed was approved by rule pass when it finished */
    protected function shotPlanChosen(string $id, VideoPlanningStage $stage): bool
    {
        return $stage->status === VideoPlanningStageStatus::SUCCEEDED->value
            && (app(ShotSourceService::class)->selection($id)['stage_id'] ?? null) === (string) $stage->id;
    }

    /**
     * @param  class-string  $check  RefuseWithoutShotPlan, run on the request of this action
     * @param  ?string  $parameter  what the check is told: 'clips' or nothing
     * @return ?Response the answer of the check when it refuses the request, null when it lets it through
     */
    protected function refusedBy(string $check, ?string $parameter = null): ?Response
    {
        $pass = response('');
        $answer = app($check)->handle(request(), static fn (): Response => $pass, $parameter);

        return $answer === $pass ? null : $answer;
    }

    /**
     * @param  bool  $supported  whether the current moto flow of this step reads the project (the supports() of the step's service)
     * @return ?Response a clear refusal for a project of a removed flow — never the removed screen or action — null when the step reads it
     */
    protected function refusedUnsupported(bool $supported): ?Response
    {
        if ($supported) {
            return null;
        }

        $request = request();
        $id = $request->route('id');

        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'message' => self::RETIRED_FLOW], 409);
        }

        return $request->isMethod('GET') && is_string($id)
            ? redirect()->route('video-projects.anchor', $id)->with('error', self::RETIRED_FLOW)
            : back()->with('error', self::RETIRED_FLOW);
    }

    /** @return ?Response the answer when the clip and film steps refuse the project — no approved shot plan, or a project the moto clip flow does not read — null when they open */
    protected function refusedClipStep(): ?Response
    {
        $id = request()->route('id');

        return $this->refusedBy(RefuseWithoutShotPlan::class, 'clips')
            ?? $this->refusedUnsupported(is_string($id) && app(MotoClipSourceService::class)->supports($id));
    }
}
