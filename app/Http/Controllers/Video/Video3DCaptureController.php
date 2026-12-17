<?php

namespace App\Http\Controllers\Video;

use App\Http\Controllers\Controller;
use App\Services\Video\Location\LocationCameraGuideService;
use App\Services\Video\Video3DRenderService;
use App\Services\Video\Video3DStudioService;
use App\Services\Video\Video3DTimelineService;
use App\Video\Moto3D\Moto3DStructure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The capture page the headless Chrome of a 3D export opens. No login: only a temporary signed URL (relative signature, made by
 * Video3DRenderService::captureUrl() for one project and one render, modelCaptureUrl() for one 3D model revision, or
 * Video3DTimelineService::sequenceCaptureUrl() for one whole-timeline composition, LocationCameraGuideService for the still of one
 * background) reaches it, and the page holds only the
 * input the request PINNED — never the latest records.
 */
final class Video3DCaptureController extends Controller
{
    public function sequence(Request $request, Video3DTimelineService $timelines, string $id, string $key)
    {
        abort_unless($request->hasValidRelativeSignature() && Str::isUuid($id) && preg_match('/^[a-f0-9]{64}$/', $key) === 1, 403);

        try {
            $input = $timelines->sequenceInput($id, $key);
        } catch (RuntimeException) {
            abort(404);
        }

        return $this->page($input);
    }

    /** The capture page of a render of the 3D animation studio: the shots of its revision, as Video3DStudioService pinned them. */
    public function studio(Request $request, Video3DStudioService $studio, string $id, string $render)
    {
        abort_unless($request->hasValidRelativeSignature() && Str::isUuid($id) && Str::isUuid($render), 403);

        try {
            $input = $studio->captureInput($render);
        } catch (RuntimeException) {
            abort(404);
        }

        return $this->page($input);
    }

    public function shot(Request $request, Video3DRenderService $exports, string $id, string $render)
    {
        abort_unless($request->hasValidRelativeSignature() && Str::isUuid($id) && Str::isUuid($render), 403);

        try {
            $input = $exports->captureInput($id, $render);
        } catch (RuntimeException) {
            abort(404);
        }

        return $this->page($input);
    }

    public function model(Request $request, Video3DRenderService $exports, string $id, string $model)
    {
        abort_unless($request->hasValidRelativeSignature() && Str::isUuid($id) && Str::isUuid($model), 403);

        try {
            $input = $exports->modelCaptureInput($id, $model);
        } catch (RuntimeException) {
            abort(404);
        }

        return $this->page($input);
    }

    /** The capture page of one still: an approved environment from the camera of one of its backgrounds. */
    public function environment(Request $request, LocationCameraGuideService $guides, string $id, string $environment, string $background)
    {
        abort_unless($request->hasValidRelativeSignature() && Str::isUuid($id) && Str::isUuid($environment), 403);

        try {
            $input = $guides->captureInput($id, $environment, $background);
        } catch (RuntimeException) {
            abort(404);
        }

        return $this->page($input);
    }

    /**
     * @param  array<string, mixed>  $input  the input of a capture: its model, its plan and the environment catalogue leave PHP typed by their schemas (Moto3DStructure::runtime()), written into the page with the JSON_HEX_* flags of an inline script
     */
    private function page(array $input)
    {
        return response()
            ->view('video-projects.moto3d-capture', ['input' => $input, 'json' => Moto3DStructure::encode(Moto3DStructure::runtime($input), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)])
            ->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex');
    }
}
