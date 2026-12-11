<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\RenderVideoService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class RenderVideoController extends VideoController
{
    public function action(Request $request, RenderVideoService $videos, string $id, string $shot, string $action)
    {
        $this->ownedProject($id);
        if (($refused = $this->refusedClipStep()) !== null) { return $refused; }
        abort_unless($videos->usesShotClipFlow($id), 404);

        // The Render video screen of clips by shot without an execution policy was removed: such a project is told so, nothing runs.
        if (($refused = $this->refusedUnsupported($videos->usesClipExecution($id))) !== null) {
            return $refused;
        }

        if ($action !== 'input') {
            return $this->clipAction($request, $videos, $id, $shot, $action);
        }

        $data = $request->validate(['mode' => 'required|in:keyframe,references', 'include' => 'nullable|array', 'include.*' => 'uuid', 'expected_revision' => 'nullable|integer|min:0', 'expected_source_stage' => 'nullable|uuid', 'expected_source_hash' => 'nullable|string|max:100']);
        $page = route('video-projects.render-video', $id);
        $result = $videos->saveInput($id, $shot, $data);

        return $request->expectsJson()
            ? response()->json(['ok' => $result['ok'], 'message' => $result['message']])
            : redirect()->to($page)->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response one action on a shot of the Render video screen of a release with an execution policy — its settings, its video prompt, a render, a poll, or a decision on a render — answered with the part of that shot and the notice when the page script sent it (vpAjaxPage), else by going back to the shot on the page. Changing a choice never writes a prompt or renders; a save made from an older revision of the settings is refused with 409 and the shot read again. An action that names the shot plan its page was drawn from (expected_source_stage, expected_source_hash: every save and every prompt run must) is held to it before anything else, a form that fails validation included: from a page drawn for another approved shot plan it is refused with 409 and the notice alone — the shot is not drawn again as if the page were current, nothing is written or sent to a model, the person reloads the page
     */
    private function clipAction(Request $request, RenderVideoService $videos, string $id, string $shot, string $action)
    {
        $note = 'nullable|string|max:'.\App\Services\Video\MotoClipSelectionService::NOTE_MAX_CHARS;
        $rules = match ($action) {
            'settings' => ['expected_revision' => 'required|integer|min:0', 'expected_source_stage' => 'required|uuid', 'expected_source_hash' => 'required|string|max:100', 'motion_method' => 'nullable|in:'.implode(',', \App\Video\Moto\MotoClipPlanBuilder::MOTIONS), 'input_mode' => 'nullable|in:'.implode(',', \App\Video\Moto\MotoClipPlanBuilder::INPUTS),
                'model' => 'nullable|string|max:100', 'resolution' => 'nullable|string|max:20', 'audio_policy' => 'nullable|in:'.implode(',', \App\Video\Moto\MotoClipPlanBuilder::AUDIO_POLICIES), 'images' => 'nullable|array', 'images.*' => 'uuid', 'images_sent' => 'nullable|boolean', 'source_3d_render_id' => 'nullable|uuid', 'confirm_layout_only' => 'nullable|boolean',
                'crop_at_ms' => 'nullable|integer|min:1', 'crop_x0' => 'nullable|integer|min:0', 'crop_y0' => 'nullable|integer|min:0', 'crop_w0' => 'nullable|integer|min:1', 'crop_h0' => 'nullable|integer|min:1',
                'crop_x1' => 'nullable|integer|min:0', 'crop_y1' => 'nullable|integer|min:0', 'crop_w1' => 'nullable|integer|min:1', 'crop_h1' => 'nullable|integer|min:1'],
            'render' => ['expected_clip_hash' => 'required|string|max:100', 'expected_settings' => 'required|integer|min:0', 'expected_intent_version' => 'required|integer|min:0', 'operation_id' => 'required|uuid',
                'model_id' => 'required|string|max:100', 'resolution' => 'required|string|max:20', 'aspect_ratio' => 'required|string|max:10', 'duration_seconds' => 'required|integer|min:1', 'confirm_cost' => 'accepted'],
            'approve' => ['render_id' => 'required|uuid', 'expected_intent_version' => 'required|integer|min:0', 'operation_id' => 'required|uuid', 'review_key' => 'nullable|string|size:64'],
            'reject' => ['render_id' => 'required|uuid', 'operation_id' => 'required|uuid', 'faults' => 'required|array|min:1', 'faults.*' => 'in:'.implode(',', array_keys(\App\Services\Video\MotoClipSelectionService::REVIEW_GROUPS)), 'note' => $note, 'marks' => 'nullable|string|max:200', 'review_key' => 'nullable|string|size:64'],
            'revoke' => ['render_id' => 'required|uuid', 'expected_intent_version' => 'required|integer|min:0', 'operation_id' => 'required|uuid', 'note' => $note],
            'poll' => ['render_id' => 'required|uuid'],
            'prompt' => ['operation_id' => 'required|uuid', 'confirm_cost' => 'accepted', 'regenerate' => 'nullable|boolean', 'expected_source_stage' => 'required|uuid', 'expected_source_hash' => 'required|string|max:100'],
            'prompt-approve' => ['stage_id' => 'required|uuid'],
            default => abort(404),
        };
        $requester = auth()->id() === null ? null : ['id' => (string) auth()->id(), 'name' => (string) auth()->user()?->name];
        $reviewer = auth()->id() === null ? null : (string) auth()->id();
        $page = route('video-projects.render-video', $id).'#clip-'.$shot;
        $part = static fn (string $key, string $text, int $status = 200, ?array $motoClips = null) => response(view('video-projects.partials.moto-reference-flash', ['flashId' => 'clipsFlash', $key => $text])->render()
            .($motoClips !== null ? view('video-projects.partials.moto-clips-panel', ['id' => $id, 'motoClips' => $motoClips, 'fragment' => true])->render() : ''), $status)->header('X-Vp-Fragment', '1');
        $pageSource = static fn (): ?array => is_string($request->input('expected_source_stage')) && is_string($request->input('expected_source_hash')) && $request->filled('expected_source_stage') && $request->filled('expected_source_hash')
            ? ['stage_id' => (string) $request->input('expected_source_stage'), 'content_hash' => (string) $request->input('expected_source_hash')]
            : null;

        if ($pageSource() !== null && ($changed = $videos->sourceProblem($id, $pageSource())) !== null) {
            return $this->wantsReferencePart($request) ? $part('error', $changed, 409) : redirect()->to($page)->with('error', $changed);
        }

        try {
            $data = $request->validate($rules);
        } catch (ValidationException $e) {
            if (! $this->wantsReferencePart($request)) {
                throw $e;
            }

            return $part('error', implode(' ', Arr::flatten($e->errors())), 200, $videos->shotPanel($id, $shot));
        }

        if ($action === 'render') {
            ignore_user_abort(true);
            @set_time_limit((int) config('video.omni.timeout') + 60);
        }

        $result = $videos->action($id, $shot, $action, $data, $reviewer, $requester, true, $pageSource(), $this->sentFields($request), $this->wantsReferencePart($request));
        $key = $result['ok'] ? 'success' : 'error';

        return $this->wantsReferencePart($request) ? $part($key, $result['message'], $result['status'], $result['panel']) : redirect()->to($page)->with($key, $result['message']);
    }

    /** @return array{crop_at_ms: bool, images_sent: bool} whether the crop form was sent (crop_at_ms filled) and whether the settings form showed the reference images (images_sent true), as the request carries them */
    private function sentFields(Request $request): array
    {
        return ['crop_at_ms' => $request->filled('crop_at_ms'), 'images_sent' => $request->boolean('images_sent')];
    }

    /** @return \Illuminate\Http\Response the strip of review stills of one render of a shot of this project, as a part the page puts beside its player; a render that has none says why */
    public function review(RenderVideoService $videos, string $id, string $shot, string $render)
    {
        $this->ownedProject($id);
        if (($refused = $this->refusedClipStep()) !== null) { return $refused; }
        $review = $videos->review($id, $shot, $render);
        abort_if($review === null, 404);

        return response(view('video-projects.partials.moto-clip-strip', ['id' => $id, 'strip' => $review['strip'], 'error' => $review['error']])->render());
    }

    /** @return \Symfony\Component\HttpFoundation\Response one still of a strip of a render of this project, streamed only when the strip is of that render's file and the still is the bytes it recorded */
    public function still(RenderVideoService $videos, string $id, string $render, string $key, string $index)
    {
        $this->ownedProject($id);
        if (($refused = $this->refusedClipStep()) !== null) { return $refused; }
        $still = $videos->still($id, $render, $key, (int) $index);
        abort_if($still === null, 404);

        $disk = app(\Illuminate\Contracts\Filesystem\Factory::class)->disk($still['disk']);
        abort_unless($disk->exists($still['path']), 404);

        return $disk->response($still['path'], basename($still['path']), ['Content-Type' => $still['mime'], 'Cache-Control' => 'private, max-age=86400']);
    }

    public function index(RenderVideoService $videos, string $id)
    {

        $this->ownedProject($id);
        if (! $videos->usesShotClipFlow($id) || ! $videos->usesClipExecution($id)) {
            return view('video-projects.render-video', $this->chrome() + app(\App\Services\Video\VideoProjectHistoryService::class)->screen($id, 'render'));
        }
        if (($refused = $this->refusedClipStep()) !== null) { return $refused; }
        // The Render video screen of clips by shot without an execution policy was removed: such a project is told so.
        if (($refused = $this->refusedUnsupported($videos->usesShotClipFlow($id) && $videos->usesClipExecution($id))) !== null) { return $refused; }

        $page = $videos->page($id);

        return view($page['view'], $this->chrome() + $page['data']);
    }

    /**
     * Clip nam tren disk rieng chu khong phai public, nen no chi ra khoi may qua
     * day — sau khi da kiem du an va kiem hang render thuoc du an do.
     */
    public function sceneFile(RenderVideoService $videos, string $id, string $render)
    {
        $this->ownedProject($id);
        // Reads a stored clip file only: a clip of an earlier flow stays readable as history (RenderVideoService::clipFile).
        // Stored media is authorized by project ownership, independent of a current shot-plan approval.

        $file = $videos->clipFile($id, $render);
        $disk = app(\Illuminate\Contracts\Filesystem\Factory::class)->disk($file['disk']);
        $path = $file['path'];

        abort_if($path === '' || ! $disk->exists($path), 404);

        $headers = [
            'Content-Type' => 'video/mp4',
            // Trinh duyet doi seek duoc moi ve duoc khung hinh dau; khong noi minh
            // chap nhan range thi the <video> chi hien mot o den.
            'Accept-Ranges' => 'bytes',
        ];

        if ($disk instanceof \Illuminate\Filesystem\FilesystemAdapter && $disk->getAdapter() instanceof \League\Flysystem\Local\LocalFilesystemAdapter) {
            return new \App\Http\Responses\RangeFileResponse($disk->path($path), 200, $headers, false, 'inline', false, false);
        }

        return $disk->response($path, basename($path), $headers);
    }
}
