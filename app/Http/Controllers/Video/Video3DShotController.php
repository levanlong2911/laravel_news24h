<?php

namespace App\Http\Controllers\Video;

use App\Models\Video3DShotPlan;
use App\Services\Video\MotionReferenceShotBlockService;
use App\Services\Video\Video3DRenderService;
use App\Services\Video\Video3DShotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The block "Tham chiếu chuyển động 3D" of one shot on the screen "Tham chiếu 3D" (routes video-projects.3d-shot*):
 * - panel(): its state; data(): the documents its 3D preview loads;
 * - build(): "Lập bằng code", the 3D motion of the shot planned by code, free;
 * - approve(): a plan brought into use under the version its page showed;
 * - export(), progress(), cancel(), file(): the free local export of the "Video tham chiếu chuyển động" and its file.
 * The export is a reference only: nothing here approves it as a clip, marks a shot ready or changes the clip in use; a person makes
 * it the input of the AI clip through the settings action of the screen. No action calls a model.
 * Every action receives the services it uses as its own parameters (method injection), so a request builds only those.
 */
final class Video3DShotController extends Video3DController
{
    /**
     * @param  MotionReferenceShotBlockService  $motionReferenceShotBlockService  reads the state of the block
     * @return Response the state of the block of one shot as a part its script loads into it; reading it writes nothing, calls no model and renders nothing
     */
    public function panel(MotionReferenceShotBlockService $motionReferenceShotBlockService, string $id, string $shot): Response
    {
        $this->open($id);

        $block = $motionReferenceShotBlockService->block($id, $shot);

        return $this->blockResponse('video-projects.partials.moto-3d-shot-panel', ['id' => $id, 'shotId' => $shot, 'moto3dShot' => $block]);
    }

    /**
     * "Lập bằng code": the 3D plan and the execution of the shot made by code from its approved sources
     * (Video3DShotService::buildFromSources()), free, no model called; the same click returns the plan it made, a plan of the same
     * planning key is reused. A shot code cannot plan is answered with its problems. It exports nothing and changes no plan in use.
     * The request goes on when the person leaves the page (ignore_user_abort), so a plan being stored is never cut half way.
     *
     * @param  Video3DShotService  $video3DShotService  plans the 3D motion of the shot
     * @return HttpResponse the notice of the action, with plan_id for a script that asked for JSON
     */
    public function build(Request $request, Video3DShotService $video3DShotService, string $id, string $shot): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::OPERATION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::anchorOf($shot), $e);
        }

        ignore_user_abort(true);

        try {
            $plan = $video3DShotService->buildFromSources($id, $shot, (string) $form['operation_id'], $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::anchorOf($shot), false, $e->getMessage(), self::failureStatus($e));
        }

        return $this->answer($request, $id, self::anchorOf($shot), true, self::builtMessage($plan, $shot), 200, ['plan_id' => (string) $plan->id]);
    }

    /**
     * A proposed plan brought into use for its shot, in two service steps: requirePlanOfShot() — the plan is a plan of the shot the
     * URL names, else it is not found and nothing changes — then approve() under the lock_version its page showed; a page drawn before
     * another selection is answered CONFLICT with the notice to reload. Approving exports nothing.
     *
     * @param  Video3DShotService  $video3DShotService  checks and approves the plan
     * @return HttpResponse the notice of the action
     */
    public function approve(Request $request, Video3DShotService $video3DShotService, string $id, string $shot, string $plan): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::LOCK_VERSION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::anchorOf($shot), $e);
        }

        try {
            $video3DShotService->requirePlanOfShot($id, $shot, $plan);
            $record = $video3DShotService->approve($id, $plan, (int) $form['lock_version'], $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::anchorOf($shot), false, self::failureMessage($e, 'Không tìm thấy kế hoạch 3D này trong dự án — tải lại trang.'), self::failureStatus($e));
        }

        return $this->answer($request, $id, self::anchorOf($shot), true, 'Đã duyệt kế hoạch chuyển động 3D bản '.$record->revision.' của '.$record->shot_id.' — đây là kế hoạch đang dùng; chưa xuất video, không gọi AI.');
    }

    /**
     * The documents the 3D preview of one plan of the shot loads (Video3DRenderService::shotPreview()): the plan in use or the newest
     * plan of the shot with the 3D model it was planned on, with problems — what the gate before a preview, an approval or an export
     * finds in that model and that plan, empty when both pass — and the environment catalogue the set of the plan is built from with
     * its hash.
     *
     * @param  Video3DRenderService  $video3DRenderService  reads the documents of the preview
     * @return JsonResponse those documents; not found for any other plan, or when they cannot be read
     */
    public function data(Video3DRenderService $video3DRenderService, string $id, string $shot, string $plan): JsonResponse
    {
        $this->open($id);

        try {
            $previewInput = $video3DRenderService->shotPreview($id, $shot, $plan);
        } catch (RuntimeException $e) {
            return $this->notFoundResponse($e->getMessage());
        }

        if ($previewInput === null) {
            return $this->notFoundResponse('Chỉ xem trước được kế hoạch đang dùng và kế hoạch mới nhất của '.$shot.' — tải lại khối này.');
        }

        return $this->previewResponse($previewInput);
    }

    /**
     * The export of the motion reference video of an approved plan started in the background, in two service steps:
     * Video3DShotService::requirePlanOfShot() — the plan is a plan of the shot the URL names, else it is not found and nothing is
     * started — then Video3DRenderService::export(). The answer comes back at once with the id of its render, never after the frames;
     * a second click on the same plan returns the same render. Free: this machine renders it, no provider is called.
     *
     * @param  Video3DShotService  $video3DShotService  checks the plan belongs to the shot
     * @param  Video3DRenderService  $video3DRenderService  starts the export
     * @return HttpResponse the notice of the action, with render_id, reused and progress for a script that asked for JSON
     */
    public function export(Request $request, Video3DShotService $video3DShotService, Video3DRenderService $video3DRenderService, string $id, string $shot, string $plan): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::OPERATION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::anchorOf($shot), $e);
        }

        try {
            $video3DShotService->requirePlanOfShot($id, $shot, $plan);
            $state = $video3DRenderService->export($id, $plan, (string) $form['operation_id'], $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::anchorOf($shot), false, self::failureMessage($e, 'Không tìm thấy kế hoạch 3D này trong dự án — tải lại trang.'));
        }

        $extra = ['render_id' => $state['render_id'], 'reused' => $state['reused'], 'progress' => Arr::except($state, ['reused'])];

        return $this->answer($request, $id, self::anchorOf($shot), true, self::exportMessage($state, $shot), 200, $extra);
    }

    /**
     * Where one export of the shot stands, in two service steps: requireExportOfShot() — the export is of the shot the URL names,
     * else it is not found and nothing is read or changed — then progress(), which closes a lost process or a timeout first, so it
     * never stays running.
     *
     * @param  Video3DRenderService  $video3DRenderService  checks the export and reads where it stands
     * @return JsonResponse stage, frame, percent, message, error and file facts, and done once it has ended (Video3DRenderService::ended())
     */
    public function progress(Video3DRenderService $video3DRenderService, string $id, string $shot, string $render): JsonResponse
    {
        $this->open($id);

        try {
            $video3DRenderService->requireExportOfShot($id, $shot, $render);
            $state = $video3DRenderService->progress($id, $render);
        } catch (RuntimeException $e) {
            return $this->notFoundResponse(self::failureMessage($e, 'Không tìm thấy lượt xuất này.'));
        }

        $done = Video3DRenderService::ended((string) $state['status']);

        return response()->json($state + ['done' => $done], 200, ['Cache-Control' => self::NO_STORE]);
    }

    /**
     * A running export cancelled, in two service steps: requireExportOfShot() — the export is an export of the shot the URL names,
     * else it is not found and nothing changes — then cancel(): its row ends at once and its process stops itself; an ended export is
     * left as it is.
     *
     * @param  Video3DRenderService  $video3DRenderService  checks and cancels the export
     * @return HttpResponse the notice of the action, with progress for a script that asked for JSON
     */
    public function cancel(Request $request, Video3DRenderService $video3DRenderService, string $id, string $shot, string $render): HttpResponse
    {
        $this->open($id);

        try {
            $video3DRenderService->requireExportOfShot($id, $shot, $render);
            $state = $video3DRenderService->cancel($id, $render);
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::anchorOf($shot), false, self::failureMessage($e, 'Không tìm thấy lượt xuất này.'));
        }

        return $this->answer($request, $id, self::anchorOf($shot), true, self::cancelMessage($state), 200, ['progress' => $state]);
    }

    /**
     * @param  Video3DRenderService  $video3DRenderService  finds the file of the export (Video3DRenderService::exportFile())
     * @return HttpResponse the MP4 of one finished export of the shot, streamed with ranges for the player, or as a download with ?download=1
     */
    public function file(Request $request, Video3DRenderService $video3DRenderService, string $id, string $shot, string $render): HttpResponse
    {
        $this->open($id);

        $file = $video3DRenderService->exportFile($id, $shot, $render);
        abort_if($file === null, 404);

        return $this->videoResponse($request, $file['disk'], $file['path'], $file['name']);
    }

    /** @return string where the screen goes back to after an action of the shot: its block */
    private static function anchorOf(string $shot): string
    {
        return '#m3d-shot-'.$shot;
    }

    /** @return string what "Lập bằng code" tells the person: a plan that performs every step, or one of camera and layout only with the steps it does not perform */
    private static function builtMessage(Video3DShotPlan $plan, string $shot): string
    {
        $unperformed = Video3DShotService::unperformedOf($plan);

        if ($unperformed === []) {
            return 'Đã lập bằng code kế hoạch chuyển động 3D bản '.$plan->revision.' của '.$shot.' — diễn đủ mọi bước; xem trước rồi duyệt. Không gọi AI, không tính tiền; chưa xuất video, kế hoạch đang dùng không đổi.';
        }

        return 'Đã lập bằng code bản '.$plan->revision.' của '.$shot.' — chỉ camera và bố cục, chưa diễn: '.implode(', ', $unperformed).' (nguồn đã duyệt mâu thuẫn ở các bước đó). Đây là tham chiếu phụ, không tính là shot đã diễn xong. Không gọi AI.';
    }

    /**
     * @param  array<string, mixed>  $state  Video3DRenderService::export()
     * @return string what the export tells the person: an export of the plan reused, or a new export started in the background
     */
    private static function exportMessage(array $state, string $shot): string
    {
        if ($state['reused']) {
            return 'Kế hoạch này đã có lượt xuất '.Video3DRenderService::LABEL.' ('.$state['message'].') — không tạo lượt mới.';
        }

        return 'Đã bắt đầu xuất '.Video3DRenderService::LABEL.' của '.($state['shot_id'] ?? $shot).' trên máy này (tiến trình nền, không tính tiền, không gọi AI) — tiến độ hiện ngay bên dưới.';
    }

    /**
     * @param  array<string, mixed>  $state  Video3DRenderService::cancel()
     * @return string what the cancel tells the person: the export cancelled, or already ended
     */
    private static function cancelMessage(array $state): string
    {
        if ($state['status'] === 'cancelled') {
            return 'Đã huỷ lượt xuất '.Video3DRenderService::LABEL.' — không có file nào được dùng.';
        }

        return 'Lượt xuất này đã kết thúc ('.$state['message'].') — không có gì để huỷ.';
    }
}
