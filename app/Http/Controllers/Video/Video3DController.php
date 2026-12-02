<?php

namespace App\Http\Controllers\Video;

use App\Http\Responses\RangeFileResponse;
use App\Video\Moto3D\Moto3DStructure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * What every controller of the screen "Tham chiếu 3D" shares (MotionReferenceController, Video3DShotController,
 * Video3DTimelineController, Video3DModelController):
 * - open(): every action answers 404 while the 3D module is switched off (video.moto3d.enabled), then 404 or 403 by the project;
 * - the rules of the forms (OPERATION_RULES, LOCK_VERSION_RULES) and what a form that fails validation is told (MESSAGES);
 * - the answers: the state of a block as a part its script loads (blockResponse()), the documents a 3D preview loads
 *   (previewResponse(), notFoundResponse()), the notice of an action (answer(), invalid(), failureStatus(), failureMessage())
 *   and an MP4 streamed with ranges (videoResponse()).
 * No action calls a model.
 */
abstract class Video3DController extends VideoController
{
    /** @var string the id of the notice part of the screen Tham chiếu 3D, which its page script reads after an action of a shot, of the timeline or of the model; the settings action of the Render video screen answers with the same id */
    public const FLASH = 'clipsFlash';

    /** @var array<string, string> the form of an action a click starts once: the uuid of the click, so a retry of it returns what it made */
    protected const OPERATION_RULES = ['operation_id' => 'required|uuid'];

    /** @var array<string, string> the form of an approval: the version of the record the page showed */
    protected const LOCK_VERSION_RULES = ['lock_version' => 'required|integer|min:0'];

    /** @var array<string, string> what a form that fails validation is told */
    protected const MESSAGES = [
        'operation_id.*' => 'Thiếu mã thao tác — tải lại trang.',
        'lock_version.*' => 'Thiếu phiên bản của trang — tải lại trang.',
        'refs*' => 'Thiếu tập kế hoạch đã chuẩn bị của trang — tải lại trang.',
    ];

    /** @var string the answer header that tells the script of a block the answer is the state of that block, not a whole page */
    protected const BLOCK_HEADER = 'X-M3d-Fragment';

    /** @var string the answer header that tells the page script (vpAjaxPage) the answer is the notice part of an action */
    protected const NOTICE_HEADER = 'X-Vp-Fragment';

    /** @var string the Cache-Control of every answer that shows a state: never kept by a cache */
    protected const NO_STORE = 'no-store, private';

    /** @var int the status of an action refused because the page was drawn before another change: the page must be loaded again */
    protected const CONFLICT = 409;

    /** @return void 404 while the 3D module is switched off, before anything is read; then 404 or 403 by the project */
    protected function open(string $id): void
    {
        abort_unless((bool) config('video.moto3d.enabled'), 404);
        $this->ownedProject($id);
    }

    /**
     * @param  string  $view  the partial that draws the state of the block
     * @param  array<string, mixed>  $data  what the partial reads
     * @return Response the state of a block as a part its script loads into it, marked with BLOCK_HEADER and never kept by a cache
     */
    protected function blockResponse(string $view, array $data): Response
    {
        $html = view($view, $data)->render();

        return response($html)
            ->header(self::BLOCK_HEADER, '1')
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * @param  array<string, mixed>  $input  the documents of a 3D preview (Moto3DStructure::runtime() reads them)
     * @return JsonResponse those documents in the runtime form the preview of the engine loads, never kept by a cache
     */
    protected function previewResponse(array $input): JsonResponse
    {
        $json = Moto3DStructure::encode(Moto3DStructure::runtime($input));

        return JsonResponse::fromJsonString($json, 200, ['Cache-Control' => self::NO_STORE]);
    }

    /** @return JsonResponse 404 with the message the script of the block shows */
    protected function notFoundResponse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 404);
    }

    /** @return int the status of a refused action: CONFLICT when the service refused it as made from a page that is out of date (code 409), else 200 */
    protected static function failureStatus(Throwable $e): int
    {
        return $e->getCode() === self::CONFLICT ? self::CONFLICT : 200;
    }

    /**
     * @param  string  $notFound  what the person is told when the record of the action is not found in the project
     * @return string what the person is told of a refused action: $notFound for a record that is not found, else the reason of the service
     */
    protected static function failureMessage(Throwable $e, string $notFound): string
    {
        return $e instanceof ModelNotFoundException ? $notFound : $e->getMessage();
    }

    /**
     * @param  string  $anchor  where the screen goes back to: the block the form belongs to
     * @return HttpResponse a form that fails validation: its errors as the notice for the page script; for a form sent without the
     * page script, the usual answer of a failed form
     */
    protected function invalid(Request $request, string $id, string $anchor, ValidationException $e): HttpResponse
    {
        if (! $this->wantsReferencePart($request)) {
            throw $e;
        }

        $errors = implode(' ', Arr::flatten($e->errors()));

        return $this->answer($request, $id, $anchor, false, $errors);
    }

    /**
     * @param  string  $anchor  where the screen goes back to: the block the action belongs to
     * @param  int  $status  200, or CONFLICT for an action from a page that is out of date
     * @param  array<string, mixed>  $extra  what a script that asked for JSON also reads
     * @return HttpResponse the notice of an action:
     * 1. for the page script (vpAjaxPage): the notice part alone, after which it loads the state of the block again;
     * 2. for a script that asked for JSON: ok, message and $extra;
     * 3. else: back to the block on the screen "Tham chiếu 3D", with the notice
     */
    protected function answer(Request $request, string $id, string $anchor, bool $ok, string $message, int $status = 200, array $extra = []): HttpResponse
    {
        $kind = $ok ? 'success' : 'error';

        if ($this->wantsReferencePart($request)) {
            $notice = view('video-projects.partials.moto-reference-flash', ['flashId' => self::FLASH, $kind => $message])->render();

            return response($notice, $status)->header(self::NOTICE_HEADER, '1');
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message] + $extra, $status);
        }

        return redirect()->to(route('video-projects.motion-reference', $id).$anchor)->with($kind, $message);
    }

    /**
     * @param  string  $diskName  the disk that holds the video
     * @param  string  $name  the name of the file when it is downloaded
     * @return HttpResponse an MP4 of a disk, streamed with ranges for a player, or as a download named $name with ?download=1;
     * not found when the disk does not hold it
     */
    protected function videoResponse(Request $request, string $diskName, string $path, string $name): HttpResponse
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($diskName);
        abort_unless($disk->exists($path), 404);

        $download = $request->boolean('download');
        $headers = ['Content-Type' => 'video/mp4', 'Accept-Ranges' => 'bytes'];

        if ($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $response = new RangeFileResponse($disk->path($path), 200, $headers, false, $download ? 'attachment' : 'inline', false, false);

            return $download ? $response->setContentDisposition('attachment', $name) : $response;
        }

        return $download ? $disk->download($path, $name, $headers) : $disk->response($path, $name, $headers);
    }
}
