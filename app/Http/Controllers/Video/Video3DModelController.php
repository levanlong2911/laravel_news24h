<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\MotionReferenceModelBlockService;
use App\Services\Video\Video3DAssetScreenService;
use App\Services\Video\Video3DModelService;
use App\Services\Video\Video3DRenderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The 3D model of the motorcycle: the block "Mô hình Moto 3D" of the screen "Tham chiếu 3D" (routes video-projects.3d-model*) and the
 * screen "Tạo Tài Sản 3D" (route video-projects.3d-assets), which shows the same model and sends the same actions:
 * - screen(): that screen, or its state alone, or its tab of the floor plans of Phase 5; panel(): the state of the block; manifest(): the documents its 3D viewer loads;
 * - buildFromDesign(): the local template build from the approved design;
 * - approve(): a revision brought into use under the version its page showed;
 * - export(), glb(), view(): the background export of its GLB and check views, and those files.
 * No action calls a model. With the module on and tables missing, actions refuse with the reason of the service.
 * Every action receives the services it uses as its own parameters (method injection), so a request builds only those.
 */
final class Video3DModelController extends Video3DController
{
    /** @var string where the screen goes back to after an action of the block */
    private const ANCHOR = '#moto3dModel';

    /**
     * @param  Video3DAssetScreenService  $video3DAssetScreenService  reads what the screen shows
     * @return Response the screen "Tạo Tài Sản 3D"; for its script, which draws the state again after an action and while an export runs,
     * that state alone; with ?tab=environment the tab of the floor plans, opened on the set (stage) and the background (bg) the
     * link names. Reading writes nothing and calls no model
     */
    public function screen(Request $request, Video3DAssetScreenService $video3DAssetScreenService, string $id): Response
    {
        $this->open($id);

        if ($request->query('tab') === 'environment') {
            $stage = $request->query('stage');
            $background = $request->query('bg');

            return response()->view('video-projects.moto-3d-assets', $this->chrome() + [
                'id' => $id,
                'tab' => 'environment',
                'asset' => $video3DAssetScreenService->environment($id, Str::isUuid($stage) ? $stage : null, is_string($background) ? $background : null),
                'flashId' => self::FLASH,
            ]);
        }

        $data = ['id' => $id, 'tab' => 'model', 'asset' => $video3DAssetScreenService->screen($id)];

        return $request->ajax()
            ? $this->blockResponse('video-projects.partials.moto-3d-assets-state', $data)
            : response()->view('video-projects.moto-3d-assets', $this->chrome() + $data + ['flashId' => self::FLASH]);
    }

    /**
     * @param  MotionReferenceModelBlockService  $motionReferenceModelBlockService  reads the state of the block
     * @return Response the state of the block as a part its script loads into it; reading it writes nothing and calls no model
     */
    public function panel(MotionReferenceModelBlockService $motionReferenceModelBlockService, string $id): Response
    {
        $this->open($id);

        $block = $motionReferenceModelBlockService->block($id);

        return $this->blockResponse('video-projects.partials.moto-3d-model-panel', ['id' => $id, 'moto3dModel' => $block]);
    }

    /**
     * @param  Video3DModelService  $video3DModelService  builds the revision
     * @return HttpResponse the local geometry build from the approved design (Video3DModelService::buildFromDesign()): no cost
     * confirmation, paid stage or provider request; the revision in use does not change
     */
    public function buildFromDesign(Request $request, Video3DModelService $video3DModelService, string $id): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::OPERATION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::ANCHOR, $e);
        }

        try {
            $record = $video3DModelService->buildFromDesign($id, $form['operation_id'], $this->actorId());
        } catch (RuntimeException|InvalidArgumentException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage(), self::failureStatus($e));
        }

        // A build of the same sources with the same templates is the revision already stored, not a new one.
        $message = $record->wasRecentlyCreated
            ? 'Đã dựng mô hình từ thiết kế bằng code — bản '.$record->revision.'. Không gọi AI; xem hình, các giả định rồi duyệt. Mô hình đang dùng không đổi.'
            : 'Thiết kế không đổi — dùng lại bản v'.$record->revision.', không tạo bản mới.';

        return $this->answer($request, $id, self::ANCHOR, true, $message);
    }

    /**
     * @param  Video3DModelService  $video3DModelService  approves the revision
     * @return HttpResponse a proposed revision brought into use under the lock_version its page showed; a page drawn before another
     * selection is answered CONFLICT with the notice to reload
     */
    public function approve(Request $request, Video3DModelService $video3DModelService, string $id, string $model): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::LOCK_VERSION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::ANCHOR, $e);
        }

        try {
            $record = $video3DModelService->approve($id, $model, (int) $form['lock_version'], $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, self::failureMessage($e, 'Không tìm thấy bản mô hình này trong dự án — tải lại trang.'), self::failureStatus($e));
        }

        return $this->answer($request, $id, self::ANCHOR, true, 'Đã duyệt Mô hình Moto 3D bản '.$record->revision.' — đây là mô hình đang dùng; kế hoạch chuyển động 3D dựng trên bản khác được đánh dấu cần cập nhật. Không gọi AI.');
    }

    /**
     * @param  Video3DRenderService  $video3DRenderService  starts the background export (Video3DRenderService::startModelExport())
     * @return HttpResponse the export of the GLB and the standard check views of a revision started as a hidden background process on
     * this machine; nothing is rendered inside the request and no model is called
     */
    public function export(Request $request, Video3DRenderService $video3DRenderService, string $id, string $model): HttpResponse
    {
        $this->open($id);

        try {
            $started = $video3DRenderService->startModelExport($id, $model);
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage());
        }

        if (! $started) {
            return $this->answer($request, $id, self::ANCHOR, false, 'Không khởi động được tiến trình nền php artisan video:3d-export (đặt VIDEO_3D_PHP_BIN) — chưa có gì được xuất.');
        }

        return $this->answer($request, $id, self::ANCHOR, true, 'Đã bắt đầu xuất GLB và ảnh 6 góc chuẩn trên máy này (tiến trình nền, không gọi AI) — khối này tự cập nhật khi xong.', 200, ['model_id' => $model]);
    }

    /**
     * @param  Video3DRenderService  $video3DRenderService  reads the documents of the viewer (Video3DRenderService::modelPreview())
     * @return JsonResponse the manifest of one revision of the project, which the viewer builds its meshes from, with its problems; not
     * found when it cannot be read
     */
    public function manifest(Video3DRenderService $video3DRenderService, string $id, string $model): JsonResponse
    {
        $this->open($id);

        try {
            $previewInput = $video3DRenderService->modelPreview($id, $model);
        } catch (RuntimeException $e) {
            return $this->notFoundResponse($e->getMessage());
        }

        return $this->previewResponse($previewInput);
    }

    /**
     * @param  Video3DRenderService  $video3DRenderService  finds the exported file (Video3DRenderService::modelFile())
     * @return HttpResponse the exported GLB of one revision of the project, as a download
     */
    public function glb(Video3DRenderService $video3DRenderService, string $id, string $model): HttpResponse
    {
        $this->open($id);

        $file = $video3DRenderService->modelFile($id, $model, 'model.glb');
        abort_if($file === null, 404);

        return Storage::disk($file['disk'])->download($file['path'], 'moto3d-model-'.substr($model, 0, 8).'.glb', ['Content-Type' => 'model/gltf-binary']);
    }

    /**
     * @param  Video3DRenderService  $video3DRenderService  finds the exported file (Video3DRenderService::modelFile())
     * @return HttpResponse one standard check view (video.moto3d.standard_views) of one exported revision of the project
     */
    public function view(Video3DRenderService $video3DRenderService, string $id, string $model, string $view): HttpResponse
    {
        $this->open($id);
        abort_unless(array_key_exists($view, (array) config('video.moto3d.standard_views')), 404);

        $name = 'view_'.$view.'.png';
        $file = $video3DRenderService->modelFile($id, $model, $name);
        abort_if($file === null, 404);

        return Storage::disk($file['disk'])->response($file['path'], $name, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=86400']);
    }
}
