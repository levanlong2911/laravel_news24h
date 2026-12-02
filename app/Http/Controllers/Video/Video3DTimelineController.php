<?php

namespace App\Http\Controllers\Video;

use App\Models\Video3DBatch;
use App\Services\Video\MotionReferenceTimelineBlockService;
use App\Services\Video\Video3DBatchService;
use App\Services\Video\Video3DTimelineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The block "Xem trước toàn timeline 3D" of the screen "Tham chiếu 3D" (routes video-projects.3d-timeline*):
 * - panel(): its state; data(): the documents its preview loads;
 * - concat(), file(): the whole-timeline reference joined from the exports of the shots, and its file;
 * - batchPrepare(), batchApprove(), batchResume(), batchCancel(): the run of the whole film (Video3DBatchService) —
 *   "Chuẩn bị toàn bộ" (the missing plans made by code), "Duyệt và xuất toàn bộ", "Tiếp tục" and "Hủy lượt".
 * The joined file is a reference only: it is no render of a shot and nothing can approve or select it as a clip. No action calls a model.
 * Every action receives the services it uses as its own parameters (method injection), so a request builds only those.
 */
final class Video3DTimelineController extends Video3DController
{
    /** @var string where the screen goes back to after an action of the block */
    private const ANCHOR = '#m3d-timeline';

    /** @var array<string, string> the form of "Duyệt và xuất toàn bộ": the version of the batch and exactly the revisions the page showed */
    private const BATCH_APPROVE_RULES = [
        'lock_version' => 'required|integer|min:0',
        'refs' => 'required|array|min:1',
        'refs.*.plan_id' => 'required|uuid',
        'refs.*.lock_version' => 'required|integer|min:0',
        'refs.*.plan_sha256' => 'required|string|max:71',
        'refs.*.execution_sha256' => 'required|string|max:71',
    ];

    /**
     * @param  MotionReferenceTimelineBlockService  $motionReferenceTimelineBlockService  reads the state of the block
     * @return Response the state of the block as a part its script loads into it: the shots of the approved shot plan in order, which
     * have an approved 3D plan and which lack one and why, the continuity differences between consecutive plans, the whole-timeline
     * reference videos and the run of the whole film. Reading it writes nothing, calls no model and renders nothing
     */
    public function panel(MotionReferenceTimelineBlockService $motionReferenceTimelineBlockService, string $id): Response
    {
        $this->open($id);

        $block = $motionReferenceTimelineBlockService->block($id);

        return $this->blockResponse('video-projects.partials.moto-3d-timeline-panel', ['id' => $id, 'moto3dTimeline' => $block['timeline'], 'moto3dBatch' => $block['batch']]);
    }

    /**
     * @param  Video3DTimelineService  $video3DTimelineService  reads the documents of the preview
     * @return JsonResponse every shot of the timeline with the document of its approved 3D plan and the 3D models those plans pin, as
     * the whole-timeline preview loads them; not found, with the shots that lack a plan, while the timeline is not ready
     */
    public function data(Video3DTimelineService $video3DTimelineService, string $id): JsonResponse
    {
        $this->open($id);

        try {
            $previewInput = $video3DTimelineService->preview($id);
        } catch (RuntimeException $e) {
            return $this->notFoundResponse($e->getMessage());
        }

        return $this->previewResponse($previewInput);
    }

    /**
     * @param  Video3DTimelineService  $video3DTimelineService  joins the whole timeline
     * @return HttpResponse the finished motion reference videos of every shot joined in timeline order into one reference file by stream
     * copy: free, on this machine, no AI, no re-encode. Refused, with what is missing, unless every shot has a finished export of its
     * approved plan
     */
    public function concat(Request $request, Video3DTimelineService $video3DTimelineService, string $id): HttpResponse
    {
        $this->open($id);

        try {
            $reference = $video3DTimelineService->concat($id, $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage());
        }

        return $this->answer($request, $id, self::ANCHOR, true, self::joinedMessage($reference), 200, ['reference' => $reference]);
    }

    /**
     * @param  Video3DTimelineService  $video3DTimelineService  finds the stored reference (Video3DTimelineService::referenceFile())
     * @return HttpResponse the MP4 of one stored whole-timeline reference, streamed with ranges for the player, or as a download with ?download=1
     */
    public function file(Request $request, Video3DTimelineService $video3DTimelineService, string $id, string $key): HttpResponse
    {
        $this->open($id);

        $file = $video3DTimelineService->referenceFile($id, $key);
        abort_if($file === null, 404);

        return $this->videoResponse($request, $file['disk'], $file['path'], $file['name']);
    }

    /**
     * "Chuẩn bị toàn bộ", in three service steps: start() makes the batch of the click (the same click returns the same batch),
     * prepare() decides in this request what each shot reuses and what the code planner must make (handed to the worker of the batch
     * at once), report() reads the coverage and every problem. No model is called and nothing is rendered.
     *
     * @param  Video3DBatchService  $video3DBatchService  runs the whole film
     * @return HttpResponse the notice of the action, with the report of the batch for a script that asked for JSON
     */
    public function batchPrepare(Request $request, Video3DBatchService $video3DBatchService, string $id): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::OPERATION_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::ANCHOR, $e);
        }

        try {
            $started = $video3DBatchService->start($id, (string) $form['operation_id'], $this->actorId());
            $prepared = $video3DBatchService->prepare((string) $started->id);
            $report = $video3DBatchService->report($id, (string) $prepared->id);
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage(), self::failureStatus($e));
        }

        $ready = $report['status'] === 'needs_review' || ($report['planning']['active'] ?? false);

        return $this->answer($request, $id, self::ANCHOR, $ready, Video3DBatchService::LABEL.' '.$report['short'].': '.$report['label'].' — '.$report['message'], 200, ['batch' => $report]);
    }

    /**
     * @param  Video3DBatchService  $video3DBatchService  approves the plans and starts the exports
     * @return HttpResponse "Duyệt và xuất toàn bộ": exactly the revisions the page showed approved in one action, under the version of
     * the batch the page showed, and its worker started; a page drawn before is answered CONFLICT with the notice to reload. Free:
     * this machine renders, no model is called
     */
    public function batchApprove(Request $request, Video3DBatchService $video3DBatchService, string $id, string $batch): HttpResponse
    {
        $this->open($id);

        try {
            $form = $request->validate(self::BATCH_APPROVE_RULES, self::MESSAGES);
        } catch (ValidationException $e) {
            return $this->invalid($request, $id, self::ANCHOR, $e);
        }

        try {
            $record = $video3DBatchService->approveAndExport($id, $batch, (int) $form['lock_version'], array_values((array) $form['refs']), $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage(), self::failureStatus($e));
        }

        return $this->answer($request, $id, self::ANCHOR, true, 'Đã duyệt '.count($form['refs']).' kế hoạch 3D trong một thao tác và bắt đầu '.Video3DBatchService::LABEL.' '.self::shortId($record).' trên máy này (không tính tiền, không gọi AI) — tiến độ hiện ngay bên dưới.');
    }

    /**
     * @param  Video3DBatchService  $video3DBatchService  resumes the run
     * @return HttpResponse "Tiếp tục": a batch that stopped goes on — finished shots of the same pins are reused, the rest rendered
     * again — or a batch whose worker stopped gets a new one
     */
    public function batchResume(Request $request, Video3DBatchService $video3DBatchService, string $id, string $batch): HttpResponse
    {
        $this->open($id);

        try {
            $record = $video3DBatchService->resume($id, $batch, $this->actorId());
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage(), self::failureStatus($e));
        }

        return $this->answer($request, $id, self::ANCHOR, true, 'Đã tiếp tục '.Video3DBatchService::LABEL.' '.self::shortId($record).': shot đã đạt với đúng bản ghim được dùng lại, shot dở hoặc lỗi được dựng lại — không gọi AI.');
    }

    /**
     * @param  Video3DBatchService  $video3DBatchService  cancels the run
     * @return HttpResponse "Hủy lượt": no new export starts and the running exports of the batch are cancelled; an ended batch is left as it is
     */
    public function batchCancel(Request $request, Video3DBatchService $video3DBatchService, string $id, string $batch): HttpResponse
    {
        $this->open($id);

        try {
            $record = $video3DBatchService->cancel($id, $batch);
        } catch (RuntimeException $e) {
            return $this->answer($request, $id, self::ANCHOR, false, $e->getMessage());
        }

        return $this->answer($request, $id, self::ANCHOR, true, self::cancelledMessage($record));
    }

    /** @return string the first 8 characters of the id of a batch, as the screen names it */
    private static function shortId(Video3DBatch $record): string
    {
        return substr((string) $record->id, 0, 8);
    }

    /**
     * @param  array<string, mixed>  $reference  Video3DTimelineService::concat()
     * @return string what the join tells the person: a reference of the same exports reused, or a new one joined by stream copy
     */
    private static function joinedMessage(array $reference): string
    {
        $facts = $reference['shots'].' shot · '.$reference['duration_ms'].' ms · '.$reference['frames'].' khung';

        if ($reference['reused']) {
            return 'Đã có '.Video3DTimelineService::LABEL.' ghép từ đúng các lượt xuất này ('.$facts.') — không ghép lại.';
        }

        return 'Đã ghép '.Video3DTimelineService::LABEL.' ('.$facts.') bằng cách nối thẳng các video tham chiếu của từng shot — không dựng lại khung, không gọi AI; đây chỉ là tham chiếu, không phải clip phim.';
    }

    /** @return string what "Hủy lượt" tells the person by the status of the batch after it: cancelled, being cancelled, or already ended */
    private static function cancelledMessage(Video3DBatch $record): string
    {
        $status = (string) $record->status;

        return match ($status) {
            'cancelled' => 'Đã huỷ '.Video3DBatchService::LABEL.' '.self::shortId($record).' — các lượt xuất đang chạy của nó đã dừng.',
            'cancelling' => 'Đang huỷ '.Video3DBatchService::LABEL.' '.self::shortId($record).' — không phát việc mới, các lượt xuất đang chạy đã được yêu cầu dừng.',
            default => Video3DBatchService::LABEL.' '.self::shortId($record).' đã kết thúc ('.(Video3DBatchService::STATUS_TEXT[$status][1] ?? $record->status).') — không có gì để huỷ.',
        };
    }
}
