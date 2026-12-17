<?php

namespace App\Video\Render\Video;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoProviderSubmissionReceiptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderAttemptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Services\Video\MotoClipVideo3DService;
use App\Video\Media\FfmpegRunner;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\GeminiVeoVideoClient;
use App\Video\Media\Mp4Probe;
use App\Video\Media\SandMagiVideoClient;
use App\Video\Concept\Support\Clock;
use App\Video\Media\VideoModelRegistry;
use App\Video\Moto\MotoClipPlanBuilder;
use App\Video\Moto\MotoContract;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Queue\VideoQueues;
use App\Video\Render\Attempts\RenderAttemptService;
use App\Video\Render\Claims\RenderClaimService;
use App\Video\Render\Claims\RenderLeaseService;
use App\Video\Render\DTO\RenderAttemptUsage;
use App\Video\Render\Enums\RenderFailureClass;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\RenderCheckpointService;
use App\Video\Render\RenderFailureService;
use App\Video\Render\VideoProviderCheckpointService;
use App\Video\Scene\Services\VideoShotCheckpointService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hai loi vao thu cong: submit gui mot lan roi tra trang, poll hoi mot lan.
 * Khong ngu, khong vong lap, khong tu gui lai khi ket qua mo ho.
 *
 * Service nay KHONG tu quan ly trang thai: no goi lai dung chuoi checkpoint da co
 * (claim -> preparing -> submitting -> provider_running -> polling ->
 * artifact_writing -> checkpointing -> succeeded).
 */
final class VideoRenderExecutionService
{
    public const WORKER = 'laravel:direct';

    /** @var string the evidence a file checked against a media policy moto-clip-media-policy-v2 keeps with its render: what was measured, the decode of the whole file and the verdict */
    public const MEDIA_CHECK_VERSION = 'moto-clip-media-check-v1';

    /** @var string the proof of a file checked that way: ffprobe measured it, ffmpeg decoded all of it and its bytes were hashed */
    public const PROOF_DECODED = 'ffprobe_decode_sha256';

    /** @var list<string> the arguments ffmpeg decodes a whole file with, the file going after -i; any error it prints fails the file */
    private const DECODE = ['-v', 'error', '-nostdin', '-i', '{file}', '-f', 'null', '-'];

    /** @var list<RenderFailureClass> the failures of a poll request that say nothing of the job: the provider was unreachable, rate limited or answered with a server error while the operation was not finished, so the job may still be running and the poll is asked again later */
    private const POLL_RETRY_LATER = [RenderFailureClass::TRANSIENT_NETWORK, RenderFailureClass::RATE_LIMIT, RenderFailureClass::PROVIDER_5XX];

    public function __construct(
        private readonly RenderClaimService $claims,
        private readonly RenderAttemptService $attempts,
        private readonly VideoProviderCheckpointService $provider,
        private readonly RenderCheckpointService $checkpoint,
        private readonly RenderFailureService $failures,
        private readonly VideoShotCheckpointService $shots,
        private readonly VideoModelRegistry $registry,
        private readonly GeminiVeoVideoClient $veo,
        private readonly GeminiOmniVideoClient $omni,
        private readonly Mp4Probe $probe,
        private readonly FilesystemFactory $storage,
        private readonly RenderLeaseService $lease,
        private readonly Clock $clock,
        private readonly FfmpegRunner $ffmpeg,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoRenderAttemptRepositoryInterface $renderAttempts,
        private readonly VideoProviderSubmissionReceiptRepositoryInterface $receipts,
        private readonly VideoShotRepositoryInterface $videoShots,
        private readonly Container $container,
        private readonly SandMagiVideoClient $sand,
    ) {}

    /** @return int the lease of the claim a submit holds: the longest time a provider of the video registry may take to answer the submit (Omni, Veo, or Sand: every upload of the request within the time they share, the wait for the turn of the create within one window of its limit, and the create), plus the margin of the video queue, so the answer, a failure or an unknown outcome is still written under the lease that sent it; a submit that outlives it stays submitting and is reconciled, never sent again */
    public static function submitLeaseSeconds(): int
    {
        return VideoQueues::jobTimeout(max(
            (int) config('video.omni.timeout'),
            (int) config('video.veo.timeout'),
            (int) config('video.sand.upload_timeout') + (int) config('video.sand.rate_limit.window_seconds') + (int) config('video.sand.timeout'),
        ));
    }

    /** @return array{0: bool, 1: string} [$ok, $reason]; a row of a local processor (MotoClipPlanBuilder::LOCAL) is never claimed or sent here: local_processor */
    public function submit(string $renderId): array
    {
        if ($this->renders->findProviderOf($renderId) === MotoClipPlanBuilder::LOCAL) {
            return [false, 'local_processor'];
        }

        // Thieu binary la loi may, khong duoc dot mot attempt vi no.
        if (! $this->probe->available()) {
            return [false, 'ffprobe_missing'];
        }

        $claim = $this->claims->claimById($renderId, self::WORKER, self::submitLeaseSeconds());

        if ($claim === null) {
            return [false, 'not_claimable'];
        }

        $render = $this->renders->findRenderOrFail($renderId);

        // A clip queued before its project's workflow was retired is failed here, before any provider call. The project is
        // read through the owner the row names (a clip is owned by its shot, whose session names the project); a row whose
        // owner cannot be read is never sent either.
        $projectId = $this->renders->findProjectIdOfRender($renderId);

        if ($projectId === null) {
            return $this->failOrLose($renderId, $claim->claimToken, RenderFailureClass::INVALID_REQUEST, 'owner_unknown', 'Không xác định được dự án của render này qua session, shot hay ảnh thiết kế — không gửi provider.');
        }

        if (($retired = RetiredWorkflow::problemOf($projectId)) !== null) {
            return $this->failOrLose($renderId, $claim->claimToken, RenderFailureClass::INVALID_REQUEST, 'workflow_retired', $retired);
        }

        $spec = json_decode($claim->renderRequestJson, true);

        if (! is_array($spec)) {
            return $this->failOrLose($renderId, $claim->claimToken,
                RenderFailureClass::INVALID_REQUEST, 'bad_request_json', 'render_request_json hong.');
        }

        $omni = $this->isOmni($spec);
        $sand = $this->isSand($spec);
        $entry = $render->render_kind !== 'video' ? null : $this->entryFor($spec);

        $blocked = match (true) {
            $render->render_kind !== 'video' => 'render nay khong phai video',
            $entry === null => 'model ngoai registry',
            ! in_array($spec['provider_payload_version'] ?? null, match (true) {
                $omni => [GeminiOmniVideoClient::PAYLOAD_VERSION, GeminiOmniVideoClient::EDIT_PAYLOAD_VERSION, GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION],
                $sand => [SandMagiVideoClient::PAYLOAD_VERSION],
                default => [SceneClipDispatchService::PROVIDER_PAYLOAD_VERSION],
            }, true)
                => 'provider payload contract khong duoc ho tro',
            $omni !== (($entry['method'] ?? null) === VideoModelRegistry::INTERACTIONS)
                || $sand !== (($entry['method'] ?? null) === VideoModelRegistry::SAND_GENERATIONS)
                => 'hop dong payload khong khop cach goi cua model',
            ! hash_equals($claim->requestHash, hash('sha256', $claim->renderRequestJson)) => 'request hash lech',
            default => null,
        };

        if ($blocked !== null) {
            return $this->failOrLose($renderId, $claim->claimToken,
                RenderFailureClass::INVALID_REQUEST, 'precondition_failed', $blocked);
        }

        if ($omni) {
            return $this->submitFilm($render, $claim->claimToken, $spec);
        }

        if ($sand) {
            return $this->submitSand($render, $claim->claimToken, $spec, $entry);
        }

        $source = $this->frame($spec, 'source_artifact');

        if (! $source['ok']) {
            return $this->failOrLose($renderId, $claim->claimToken,
                RenderFailureClass::ARTIFACT_INTEGRITY, 'source_artifact_invalid', (string) $source['error']);
        }

        // `end_frame` la tuy chon trong hop dong v5, nhung neu spec co khai thi no
        // phai doc lai duoc y nguyen. Mot anh cuoi hong ma van gui di se tra tien
        // cho mot clip khong bao gio ket thuc dung cho.
        $end = ($spec['end_frame'] ?? null) === null
            ? null
            : $this->frame($spec, 'end_frame');

        if ($end !== null && ! $end['ok']) {
            return $this->failOrLose($renderId, $claim->claimToken,
                RenderFailureClass::ARTIFACT_INTEGRITY, 'end_frame_invalid', (string) $end['error']);
        }

        try {
            $this->attempts->markPreparing($renderId, $claim->claimToken);
            $this->attempts->markSubmitting($renderId, $claim->claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        return $this->accepted($render, $claim->claimToken, $this->veo->submit($this->target($spec), $this->payload($spec, $source, $end)));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{0: bool, 1: string}
     */
    private function accepted(VideoRender $render, string $claimToken, array $result): array
    {
        $renderId = (string) $render->id;

        if ($result['ambiguous']) {
            try {
                $this->attempts->markAmbiguous($renderId, $claimToken,
                    'provider_unknown', (string) $result['error']);
            } catch (Throwable $e) {
                Log::warning('Không ghi được kết quả chưa rõ của lượt gửi provider: lượt đã mất quyền ghi', [
                    'render_id' => $renderId,
                    'failure' => $result['failure']?->value,
                    'provider_error' => (string) $result['error'],
                    'cause' => $e->getMessage(),
                ]);

                return [false, 'lease_lost_before_ambiguous'];
            }

            return [false, 'provider_unknown'];
        }

        if (! $result['ok']) {
            return $this->failOrLose($renderId, $claimToken,
                $result['failure'], 'submit_failed', (string) $result['error']);
        }

        // Provider da nhan job. Tu day tro di khong duoc de bat ky loi nao lam mat
        // operation id: mat no la mat duong poll toi thu da tra tien.
        if (! $this->keepJobId($render, $claimToken, $result)) {
            return [false, 'ownership_lost_after_submit'];
        }

        try {
            $this->lease->heartbeat($renderId, $claimToken, self::WORKER);
            $this->provider->markProviderRunning($render, $claimToken,
                (string) $result['job_id'], $result['request_id'], $result['response']);
        } catch (Throwable $e) {
            Log::warning('Provider đã nhận job nhưng không cập nhật được trạng thái lượt; biên nhận đã ghi, vòng theo dõi sẽ nhận lại job', [
                'render_id' => $renderId,
                'provider_job_id' => (string) $result['job_id'],
                'cause' => $e->getMessage(),
            ]);

            return [false, 'checkpoint_failed_after_submit'];
        }

        return [true, 'provider_running'];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: bool, 1: string}
     */
    private function submitFilm(VideoRender $render, string $claimToken, array $spec): array
    {
        $images = [];

        foreach ((array) ($spec['references'] ?? []) as $index => $reference) {
            $image = $this->filmReference(is_array($reference) ? $reference : [], (array) ($spec['derivative_policy'] ?? []));

            if ($image['error'] !== null) {
                return $this->failOrLose((string) $render->id, $claimToken, RenderFailureClass::ARTIFACT_INTEGRITY,
                    'reference_invalid', 'anh tham chieu '.($index + 1).': '.$image['error']);
            }

            $images[] = ['mime' => $image['mime'], 'base64' => $image['base64']];
        }

        if (in_array($spec['provider_payload_version'] ?? null, [GeminiOmniVideoClient::EDIT_PAYLOAD_VERSION, GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION], true)) {
            return $this->submitEdit($render, $claimToken, $spec, $images);
        }

        if (isset($spec['source_video']) || isset($spec['reference_video'])) {
            return $this->failOrLose((string) $render->id, $claimToken, RenderFailureClass::INVALID_REQUEST, 'precondition_failed', 'request chi gui anh nhung co dong bang video — khong gui.');
        }

        try {
            $this->attempts->markPreparing((string) $render->id, $claimToken);
            $this->attempts->markSubmitting((string) $render->id, $claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        return $this->accepted($render, $claimToken, $this->omni->submit($this->target($spec), GeminiOmniVideoClient::specPayload($spec, $images)));
    }

    /**
     * An Omni video edit: the frozen source video is read again and must still be the pinned bytes, and the motion reference it is must still be the approved one of its shot with the sources of its 3D model and plan unchanged (motionReferenceRefusal(), before anything is uploaded or sent); it goes up through the Files API (resumable upload, then waited for until ACTIVE, an expired or vanished file uploaded once more) or inline when the request froze that, and the edit is sent once with it, the identity images and the prompt. Nothing is sent twice: an ambiguous answer is left to the reconciliation of the render, as for every Omni submit. The file the upload made is recorded with the answer, so the receipt says which video the job read.
     *
     * A request of REFERENCE_VIDEO_PAYLOAD_VERSION goes the same way with the same checks, its reference video being that very source file: it must name the frozen source by hash and path with no processor, go through the Files API, and carry the length and the task of a reference to video; its body is the reference video body, never the edit body nor the images-only one.
     *
     * @param  array<string, mixed>  $spec  the frozen request (EDIT_PAYLOAD_VERSION or REFERENCE_VIDEO_PAYLOAD_VERSION)
     * @param  list<array{mime: string, base64: string}>  $images  the identity images it froze, read again
     * @return array{0: bool, 1: string}
     */
    private function submitEdit(VideoRender $render, string $claimToken, array $spec, array $images): array
    {
        $renderId = (string) $render->id;
        $video = (array) ($spec['source_video'] ?? []);
        $disk = (string) ($video['disk'] ?? '');
        $path = (string) ($video['path'] ?? '');

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true) || $path === '' || ! $this->storage->disk($disk)->exists($path)) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::ARTIFACT_INTEGRITY, 'source_video_missing', 'video nguon (Video tham chieu chuyen dong) khong con tren dia: '.$path);
        }

        $bytes = (string) $this->storage->disk($disk)->get($path);

        if (! hash_equals((string) ($video['sha256'] ?? ''), hash('sha256', $bytes))) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::ARTIFACT_INTEGRITY, 'source_video_changed', 'video nguon khac hash da dong bang — khong gui.');
        }

        $reference = ($spec['provider_payload_version'] ?? null) === GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION;
        $planned = (array) ($spec['reference_video'] ?? []);

        if ($reference !== isset($spec['reference_video']) || ($reference && (($planned['sha256'] ?? null) !== ($video['sha256'] ?? null) || ($planned['path'] ?? null) !== $path || ($planned['processor'] ?? null) !== null
            || ($spec['video_transport'] ?? null) !== GeminiOmniVideoClient::VIDEO_FILES_API || ! is_string($spec['response_duration'] ?? null) || ($spec['task'] ?? null) !== GeminiOmniVideoClient::REFERENCE_VIDEO_TASK))) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::INVALID_REQUEST, 'precondition_failed', 'video tham chieu cua request khong khop hop dong payload '.($spec['provider_payload_version'] ?? '').' — khong gui.');
        }

        $refused = $this->motionReferenceRefusal($spec);

        if ($refused !== null) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::INVALID_REQUEST, $refused['code'], $refused['message']);
        }

        try {
            $this->attempts->markPreparing($renderId, $claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        $mime = (string) ($video['mime'] ?? 'video/mp4');
        $sent = ['mime' => $mime, 'base64' => base64_encode($bytes)];
        $file = null;

        if ($reference || ($spec['video_transport'] ?? null) !== GeminiOmniVideoClient::VIDEO_INLINE) {
            $file = $this->uploadedVideo($spec, $bytes, $mime, $renderId);

            if (! $file['ok']) {
                return $this->failOrLose($renderId, $claimToken, $file['failure'] ?? RenderFailureClass::INTERNAL, 'source_video_'.($file['code'] ?? 'upload_failed'), (string) $file['error']);
            }

            if (! $this->renew($renderId, $claimToken)) {
                return [false, 'lease_lost_before_submit'];
            }

            $sent = ['mime' => $mime, 'uri' => (string) $file['uri']];
        }

        try {
            $this->attempts->markSubmitting($renderId, $claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        $result = $this->omni->submit($this->target($spec), $reference ? GeminiOmniVideoClient::specReferenceVideoPayload($spec, $sent, $images) : GeminiOmniVideoClient::specEditPayload($spec, $sent, $images));
        $result['response'] = (array) $result['response'] + ['source_video_file' => [
            'transport' => $file === null ? GeminiOmniVideoClient::VIDEO_INLINE : GeminiOmniVideoClient::VIDEO_FILES_API,
            'name' => $file['name'] ?? null,
            'uri' => $file['uri'] ?? null,
            'expires_at' => $file['expires_at'] ?? null,
            'sha256' => (string) $video['sha256'],
            'render_id' => (string) ($video['render_id'] ?? ''),
        ]];

        return $this->accepted($render, $claimToken, $result);
    }

    /**
     * A MAGI-2 clip: the reference video made for it, its source video and every identity image are read again and must still be the pinned bytes, the reference video must name that source, and the motion reference must still be the approved one of its shot with the sources of its 3D model and plan unchanged (motionReferenceRefusal()) — all before anything is uploaded. The render is preparing while the reference video and the images go up as Sand assets in their order, each waiting for its turn in the limit Sand keeps for the organization, and the asset ids are kept on the attempt as each upload answers (RenderAttemptService::recordUploadedAssets()); a worker that stops there leaves a render the lease recovery puts back to retry, since no generation can exist yet. The turn of the create is waited for while still preparing; only then is the render submitting and the generation created once. An answer lost after the create is ambiguous and left to the reconciliation of the render, never sent again. The claim lease covers every step (submitLeaseSeconds()), so it is not renewed between them. The first poll comes after the pace of Sand (pacePoll()).
     *
     * @param  array<string, mixed>  $spec  the frozen request (SandMagiVideoClient::PAYLOAD_VERSION)
     * @param  array<string, mixed>  $entry  the registry entry of the model
     * @return array{0: bool, 1: string}
     */
    private function submitSand(VideoRender $render, string $claimToken, array $spec, array $entry): array
    {
        $renderId = (string) $render->id;
        $reference = (array) ($spec['reference_video'] ?? []);
        $source = (array) ($spec['source_video'] ?? []);
        $video = $this->pinnedBytes($reference);
        $original = $this->pinnedBytes($source);
        $problem = match (true) {
            is_array($video) => 'video tham chieu MAGI-2: '.$video['error'],
            is_array($original) => 'video nguon cua video tham chieu MAGI-2: '.$original['error'],
            default => null,
        };

        if ($problem !== null) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::ARTIFACT_INTEGRITY, 'reference_video_invalid', $problem.' — khong gui.');
        }

        if (($reference['source'] ?? null) !== ['render_id' => (string) ($source['render_id'] ?? ''), 'sha256' => (string) ($source['sha256'] ?? '')]) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::INVALID_REQUEST, 'reference_video_unpinned', 'video tham chieu MAGI-2 khong ghi dung video nguon da dong bang — khong gui.');
        }

        $media = [['type' => SandMagiVideoClient::REFERENCE_VIDEO, 'bytes' => $video, 'mime' => (string) ($reference['mime'] ?? ''), 'filename' => 'reference-'.$renderId.'.mp4', 'sha256' => (string) $reference['sha256']]];

        foreach ((array) ($spec['references'] ?? []) as $index => $image) {
            $bytes = $this->pinnedBytes(is_array($image) ? $image : []);

            if (! is_string($bytes)) {
                return $this->failOrLose($renderId, $claimToken, RenderFailureClass::ARTIFACT_INTEGRITY, 'reference_invalid', 'anh tham chieu '.($index + 1).': '.$bytes['error']);
            }

            $media[] = ['type' => SandMagiVideoClient::REFERENCE_IMAGE, 'bytes' => $bytes, 'mime' => (string) $image['mime'], 'filename' => 'image-'.($index + 1).($image['mime'] === 'image/png' ? '.png' : '.jpg'), 'sha256' => (string) $image['sha256']];
        }

        $refused = $this->motionReferenceRefusal($spec);

        if ($refused !== null) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::INVALID_REQUEST, $refused['code'], $refused['message']);
        }

        try {
            $this->attempts->markPreparing($renderId, $claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        $uploadDeadline = $this->sand->uploadDeadline();
        $assets = [];

        foreach ($media as $index => $item) {
            $uploaded = $this->sand->uploadAsset($item, $uploadDeadline);

            if ($uploaded['asset_id'] === null) {
                return $this->failOrLose($renderId, $claimToken, $uploaded['failure'] ?? RenderFailureClass::INTERNAL, 'upload_failed', 'Tải tệp thứ '.($index + 1).'/'.count($media).' lên Sand thất bại: '.$uploaded['error'].' — chưa tạo generation, không tốn phí.'.($assets === [] ? '' : ' Asset đã tải: '.implode(', ', array_column($assets, 'asset_id')).'.'));
            }

            $assets[] = ['type' => $item['type'], 'sha256' => $item['sha256'], 'bytes' => strlen($item['bytes']), 'asset_id' => $uploaded['asset_id']];

            try {
                $this->attempts->recordUploadedAssets($renderId, $claimToken, $assets);
            } catch (Throwable) {
                return [false, 'lease_lost_before_submit'];
            }
        }

        $createDeadline = $this->sand->createDeadline();
        $turn = $this->sand->reserveCreate($createDeadline);

        if ($turn !== null) {
            return $this->failOrLose($renderId, $claimToken, RenderFailureClass::RATE_LIMIT, 'create_rate_limited', $turn.' — chưa tạo generation, không tốn phí. Asset đã tải: '.implode(', ', array_column($assets, 'asset_id')).'.');
        }

        try {
            $this->attempts->markSubmitting($renderId, $claimToken);
        } catch (Throwable) {
            return [false, 'lease_lost_before_submit'];
        }

        $accepted = $this->accepted($render, $claimToken, $this->sand->create($entry, [
            'text' => (string) ($spec['compiled_prompt']['prompt'] ?? ''),
            'duration' => (int) $spec['duration_seconds'],
            'aspect_ratio' => (string) $spec['aspect_ratio'],
            'resolution' => (string) $spec['resolution'],
            'generate_audio' => (bool) $spec['generate_audio'],
            'enhance_prompt' => (bool) $spec['enhance_prompt'],
        ], $assets, $createDeadline));

        if ($accepted[0]) {
            $this->pacePoll($renderId);
        }

        return $accepted;
    }

    /**
     * @param  array<string, mixed>  $file  a file a request froze: its disk, path and hash
     * @return string|array{error: string} its bytes read again, or why they are not the ones pinned: a disk outside the allowed ones, a file gone, or another hash
     */
    private function pinnedBytes(array $file): string|array
    {
        $disk = (string) ($file['disk'] ?? '');
        $path = (string) ($file['path'] ?? '');

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true) || $path === '' || ! $this->storage->disk($disk)->exists($path)) {
            return ['error' => 'file khong con tren disk duoc phep: '.$path];
        }

        $bytes = (string) $this->storage->disk($disk)->get($path);

        return hash_equals((string) ($file['sha256'] ?? ''), hash('sha256', $bytes)) ? $bytes : ['error' => 'file khac hash da dong bang: '.$path];
    }

    /**
     * @param  int  $retryAfter  the seconds Sand or its shared limit asked to wait, when longer than the pace
     * @return void the next poll of a Sand generation set to the pace of Sand: poll_seconds from now, or $retryAfter when longer, plus up to poll_jitter_seconds, so generations started together are not asked together
     */
    private function pacePoll(string $renderId, int $retryAfter = 0): void
    {
        $seconds = max(1, (int) config('video.sand.poll_seconds', 20), $retryAfter) + random_int(0, max(0, (int) config('video.sand.poll_jitter_seconds', 0)));
        $this->renders->postponeNextPoll($renderId, $this->clock->now()->modify('+'.$seconds.' seconds'));
    }

    /**
     * The check a worker makes on the source video of an edit before anything goes to the provider. The row may have waited in the queue or for a later attempt since the click that made it, and the sources of the 3D model and 3D plan its motion reference was exported from may have changed meanwhile: the reference is read again strictly (MotoClipVideo3DService::refusal(), which reads the approved sources of the shot and of the model again and marks the records that are behind them). That read and its marks are made here, outside any database transaction and before the failure of the render is written in its own, so the marks stay whatever becomes of that failure. The service is taken from the container at this moment: the 3D module that answers the approval is itself built on this service.
     *
     * @param  array<string, mixed>  $spec  the frozen request (EDIT_PAYLOAD_VERSION or REFERENCE_VIDEO_PAYLOAD_VERSION): moto_clip names the project, the shot and the pin of the reference (source_video)
     * @return ?array{code: string, message: string} null when the reference may be sent; else the failure code and the reason in Vietnamese: motion_reference_stale with what changed, another reason of MotoClipVideo3DService::reference(), motion_reference_changed, motion_reference_unpinned for a request that does not name what it edits, or motion_reference_check_failed when the check itself could not be made. Nothing is sent on any of them
     */
    private function motionReferenceRefusal(array $spec): ?array
    {
        $clip = (array) ($spec['moto_clip'] ?? []);
        $pin = $clip['source_video'] ?? null;
        $projectId = $clip['project_id'] ?? null;
        $shotId = $clip['shot_id'] ?? null;
        $video = (array) ($spec['source_video'] ?? []);

        if (! is_array($pin) || ! is_string($projectId) || ! is_string($shotId) || ($pin['render_id'] ?? null) !== ($video['render_id'] ?? null) || ($pin['artifact']['sha256'] ?? null) !== ($video['sha256'] ?? null)) {
            return ['code' => 'motion_reference_unpinned', 'message' => 'Yêu cầu sửa video không ghi đúng Video tham chiếu chuyển động mà nó sửa (dự án, shot, kế hoạch 3D, mô hình 3D, file) — không kiểm lại được nguồn; chưa có gì được gửi.'];
        }

        try {
            $refusal = $this->container->make(MotoClipVideo3DService::class)->refusal($projectId, $shotId, $pin);
        } catch (Throwable $e) {
            Log::error('Không kiểm lại được nguồn của Video tham chiếu chuyển động trước khi gửi clip', ['project_id' => $projectId, 'shot_id' => $shotId, 'reference_render_id' => $pin['render_id'] ?? null, 'exception' => $e]);

            return ['code' => 'motion_reference_check_failed', 'message' => 'Không kiểm lại được nguồn của Video tham chiếu chuyển động trước khi gửi ('.$e->getMessage().') — chưa có gì được gửi.'];
        }

        return $refusal === null ? null : ['code' => (string) $refusal['code'], 'message' => $refusal['message'].' Lượt render dừng ở worker, trước khi tải video lên provider — chưa có gì được gửi.'];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string, code?: ?string} the source video as an ACTIVE Files API file, its state read after the upload; a file that vanished or expires before the model can read it is uploaded once more and a second miss is the answer; a file the provider could not process (FAILED), one still processing at the deadline, or a failed upload or read is the answer at once
     */
    private function uploadedVideo(array $spec, string $bytes, string $mime, string $renderId): array
    {
        $files = (array) config('video.omni.files');
        $file = ['ok' => false, 'failure' => RenderFailureClass::INTERNAL, 'error' => 'chua upload', 'code' => 'upload_failed'];

        for ($round = 0; $round < 2; $round++) {
            $uploaded = $this->omni->uploadVideo($this->target($spec), $bytes, $mime, 'moto-3d-reference-'.$renderId);

            if (! $uploaded['ok']) {
                return $uploaded + ['code' => 'upload_failed'];
            }

            $file = $this->omni->waitForActive($this->target($spec), (string) $uploaded['name'], (int) ($files['active_timeout_seconds'] ?? 300), (int) ($files['poll_interval_ms'] ?? 2000), (int) ($files['expiry_margin_seconds'] ?? 600));

            if ($file['ok'] || ($file['code'] ?? null) !== 'file_expired') {
                return $file;
            }
        }

        return $file;
    }

    /**
     * @param  array<string, mixed>  $reference
     * @param  array<string, mixed>  $policy
     * @return array{error: ?string, mime: ?string, base64: ?string}
     */
    private function filmReference(array $reference, array $policy): array
    {
        $disk = (string) ($reference['disk'] ?? '');
        $path = (string) ($reference['path'] ?? '');

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true)) {
            return ['error' => 'disk ngoai danh sach cho phep: '.$disk, 'mime' => null, 'base64' => null];
        }

        $filesystem = $this->storage->disk($disk);

        if ($path === '' || ! $filesystem->exists($path)) {
            return ['error' => 'file khong con tren dia: '.$path, 'mime' => null, 'base64' => null];
        }

        $bytes = (string) $filesystem->get($path);

        if (! hash_equals((string) ($reference['sha256'] ?? ''), hash('sha256', $bytes))) {
            return ['error' => 'file khac hash da dong bang', 'mime' => null, 'base64' => null];
        }

        $sent = GeminiOmniVideoClient::reference($bytes, (string) ($reference['mime'] ?? ''), [
            'max_long_edge' => (int) ($policy['max_long_edge'] ?? 0),
            'max_bytes' => (int) ($policy['max_bytes'] ?? 0),
            'jpeg_quality' => (int) ($policy['jpeg_quality'] ?? 0),
            'processor' => (string) ($policy['processor'] ?? ''),
        ]);

        if (! $sent['ok']) {
            return ['error' => (string) $sent['error'], 'mime' => null, 'base64' => null];
        }

        if (! hash_equals((string) ($reference['sent_sha256'] ?? ''), (string) $sent['sent_sha256'])) {
            return ['error' => 'ban dan xuat khac sha256 da dong bang', 'mime' => null, 'base64' => null];
        }

        return ['error' => null, 'mime' => (string) $sent['mime'], 'base64' => (string) $sent['base64']];
    }

    /**
     * @param  array<string, mixed>  $probed
     * @param  array<string, mixed>  $spec
     */
    private function filmOutputMismatch(array $probed, array $spec, int $expectedMs, int $tolerance): ?string
    {
        $policy = $this->mediaPolicy($spec);
        $size = $policy !== null
            ? ($policy['output_size'] ?? null)
            : config('video.omni.output_sizes.'.($spec['aspect_ratio'] ?? '').'.'.($spec['resolution'] ?? ''));

        if ($policy === null && (! is_array($size) || count($size) !== 2)) {
            return 'khong co kich thuoc dau ra cho '.($spec['aspect_ratio'] ?? '?').' '.($spec['resolution'] ?? '?');
        }

        if ($size !== null && ((int) $probed['width'] !== (int) $size[0] || (int) $probed['height'] !== (int) $size[1])) {
            return sprintf('kich thuoc %dx%d, yeu cau %dx%d', (int) $probed['width'], (int) $probed['height'], (int) $size[0], (int) $size[1]);
        }

        if ((int) ($probed['video_count'] ?? 0) !== 1 || ! is_numeric($probed['video']['duration'] ?? null)) {
            return 'can dung mot luong hinh co thoi luong doc duoc, file co '.(int) ($probed['video_count'] ?? 0);
        }

        $videoMs = (int) round((float) $probed['video']['duration'] * 1000);

        if (abs($videoMs - $expectedMs) > $tolerance) {
            return sprintf('luong hinh dai %dms, yeu cau %dms', $videoMs, $expectedMs);
        }

        if ($policy !== null && min($videoMs, (int) $probed['duration_ms']) < (int) $policy['used_end_ms']) {
            return sprintf('file dai %dms, doan phim giu lai ket thuc o %dms', min($videoMs, (int) $probed['duration_ms']), (int) $policy['used_end_ms']);
        }

        if (in_array($spec['audio'] ?? null, ['ambient_only', 'music_and_effects'], true)) {
            $audioMs = is_numeric($probed['audio']['duration'] ?? null) ? (int) round((float) $probed['audio']['duration'] * 1000) : null;
            $drift = (int) ($policy['av_drift_ms'] ?? config('video.omni.target.av_drift_tolerance_ms', 100));

            if ((int) ($probed['audio_count'] ?? 0) !== 1 || $audioMs === null) {
                return 'can dung mot luong tieng co thoi luong doc duoc, file co '.(int) ($probed['audio_count'] ?? 0);
            }

            if (abs($audioMs - $videoMs) > $drift) {
                return sprintf('luong tieng dai %dms, luong hinh %dms, lech qua %dms', $audioMs, $videoMs, $drift);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return ?array<string, mixed> the file checks the request froze when it was made, which a later change of config or registry cannot loosen; null for a request that froze none and reads them from config
     */
    private function mediaPolicy(array $spec): ?array
    {
        return is_array($spec['media_policy'] ?? null) ? $spec['media_policy'] : null;
    }

    /** @param array<string, mixed> $spec */
    private function isFilm(array $spec): bool
    {
        return ($spec['kind'] ?? null) === SceneClipDispatchService::FILM_TASK;
    }

    /** @param array<string, mixed> $spec */
    private function isOmni(array $spec): bool
    {
        return $this->isFilm($spec) || in_array($spec['provider_payload_version'] ?? null, [GeminiOmniVideoClient::PAYLOAD_VERSION, GeminiOmniVideoClient::EDIT_PAYLOAD_VERSION, GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION], true);
    }

    /** @param array<string, mixed> $spec */
    private function isSand(array $spec): bool
    {
        return ! $this->isFilm($spec) && ($spec['provider_payload_version'] ?? null) === SandMagiVideoClient::PAYLOAD_VERSION;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>|null
     */
    private function entryFor(array $spec): ?array
    {
        return $this->registry->find(
            $this->isFilm($spec) ? SceneClipDispatchService::FILM_TASK : SceneClipDispatchService::TASK,
            ($spec['provider'] ?? '').':'.($spec['model'] ?? ''),
        );
    }

    /** @return array{0: bool, 1: string} [$ok, $reason]; a row of a local processor has no provider job to ask for: not_running. A Sand generation is asked at the pace of Sand and within the limit Sand keeps for the organization — a call before its next poll is due asks nothing and reads it as running, a question that must wait for its turn or that Sand refused with a 429 moves the next poll after the wait —, ends in the cancelled state the render has (provider_canceled) when Sand canceled it. The file of every provider — Sand, Omni and Veo — is fetched while the row still reads as running, so a download the network breaks, cuts or runs past its deadline (or a 429 or 5xx of the file host) leaves nothing behind and is asked again of the same job at the next poll, with the address that poll reads, instead of failing a paid job or making a new one (download_retry_later) */
    public function poll(string $renderId): array
    {
        $render = $this->renders->findRenderOrFail($renderId);

        if ($render->provider === MotoClipPlanBuilder::LOCAL) {
            return [false, 'not_running'];
        }

        if ($render->execution_status !== RenderStatus::PROVIDER_RUNNING) {
            // Job da gui thanh cong nhung checkpoint hong thi render ket o submitting
            // hoac provider_unknown. Vot no lai bang chinh job id da giu.
            $render = $this->provider->adoptKnownJob($render);

            if ($render === null) {
                return [false, 'not_running'];
            }
        }

        $spec = (array) json_decode((string) $render->render_request_json, true);

        $entry = $this->entryFor($spec);

        if ($entry === null && $this->mediaPolicy($spec) === null) {
            return [false, 'model_gone_from_registry'];
        }

        $sand = $this->isSand($spec);

        if ($sand && $render->execution_status === RenderStatus::PROVIDER_RUNNING && $render->provider_next_poll_at !== null && $render->provider_next_poll_at > $this->clock->now()) {
            return [true, 'provider_running'];
        }

        $token = (string) Str::uuid();
        $render = $this->provider->claimPoll($render, $token, self::WORKER);

        $poll = match (true) {
            $sand => $this->sand->poll((array) $entry, (string) $render->provider_job_id),
            $this->isOmni($spec) => $this->omni->poll($this->target($spec), (string) $render->provider_job_id),
            default => $this->veo->poll($this->target($spec), (string) $render->provider_job_id),
        };

        if (! $poll['ok'] && ! $poll['done'] && in_array($poll['failure'], self::POLL_RETRY_LATER, true)) {
            return $this->stillRunning($render, $token, $poll['response'], $sand, 'poll_retry_later', false, (int) ($poll['retry_after'] ?? 0));
        }

        if ($sand && ($poll['status'] ?? null) === 'canceled') {
            return $this->cancelOrLose($render, $token, $poll['response'], (string) $poll['error']);
        }

        if (! $poll['ok']) {
            return $this->failOrLose($render->id, $token, $poll['failure'], 'poll_failed', (string) $poll['error']);
        }

        if (! $poll['done']) {
            return $this->stillRunning($render, $token, $poll['response'], $sand, 'provider_running', true);
        }

        if ($poll['video_uri'] === null) {
            return $this->failOrLose($render->id, $token, RenderFailureClass::UNSUPPORTED_CAPABILITY,
                'no_video_sample', 'operation xong nhung khong co video nao trong response.');
        }

        if (! $this->renew($render->id, $token, $sand ? self::sandDownloadLeaseSeconds() : self::geminiDownloadLeaseSeconds())) {
            return [false, 'lease_lost_before_artifact'];
        }

        $path = 'video/'.$render->id.'/clip.mp4';
        $file = match (true) {
            $sand => $this->sand->download((string) $poll['video_uri'], $path),
            $this->isOmni($spec) => $this->omni->download((string) $poll['video_uri'], $path),
            default => $this->veo->download((string) $poll['video_uri'], $path),
        };

        if (! $file['ok'] && in_array($file['failure'], self::POLL_RETRY_LATER, true)) {
            return $this->stillRunning($render, $token, $poll['response'], $sand, 'download_retry_later', false);
        }

        if (! $file['ok']) {
            return $this->failOrLose($render->id, $token, $file['failure'], 'download_failed', (string) $file['error']);
        }

        return $this->writeArtifact($render, $token, $spec, $poll['response'], $file, $path);
    }

    /** @return int the lease an Omni or Veo poll holds while GeminiVeoVideoClient::download() fetches the file: it starts no request and takes no part of the body past its shared deadline (video.veo.timeout), and each wait on the network is bounded by the time its request was given, at most that deadline, so the download ends before twice it; plus the margin of the video queue */
    private static function geminiDownloadLeaseSeconds(): int
    {
        return VideoQueues::jobTimeout(2 * (int) config('video.veo.timeout'));
    }

    /** @return int the lease a Sand poll holds while it downloads the file: SandMagiVideoClient::download() starts no request and takes no part of the body past its shared deadline (video.sand.upload_timeout), and each wait on the network is bounded by the time its request was given, at most that deadline, so the download ends before twice it; plus the margin of the video queue */
    private static function sandDownloadLeaseSeconds(): int
    {
        return VideoQueues::jobTimeout(2 * (int) config('video.sand.upload_timeout'));
    }

    /** @return int the lease a worker holds while it measures and decodes a downloaded file whole (checkClipFile()): the longest ffmpeg may run (video.veo.ffmpeg_timeout) plus the margin of the video queue */
    private static function checkLeaseSeconds(): int
    {
        return VideoQueues::jobTimeout((int) config('video.veo.ffmpeg_timeout', 600));
    }

    /**
     * @param  array<string, mixed>  $response  what the poll answered
     * @param  bool  $sand  the render is a Sand generation, whose next poll keeps the pace of Sand (pacePoll())
     * @param  int  $retryAfter  the seconds Sand or its shared limit asked to wait before the next question, 0 when none
     * @return array{0: bool, 1: string} the render left running for a later poll, with $reason
     */
    private function stillRunning(VideoRender $render, string $token, array $response, bool $sand, string $reason, bool $ok, int $retryAfter = 0): array
    {
        $this->provider->markStillRunning($render, $token, $response);

        if ($sand) {
            $this->pacePoll((string) $render->id, $retryAfter);
        }

        return [$ok, $reason];
    }

    /**
     * @param  array<string, mixed>  $response  the answer that names the generation canceled
     * @return array{0: bool, 1: string} the render ended in the cancelled state the render already has (provider_canceled), or the lease lost before it could be written
     */
    private function cancelOrLose(VideoRender $render, string $token, array $response, string $message): array
    {
        try {
            $this->provider->markProviderCanceled($render, $token, $response, 'provider_canceled', $message);
        } catch (Throwable $e) {
            Log::warning('Không ghi được trạng thái huỷ của generation: lượt đã mất quyền ghi', [
                'render_id' => (string) $render->id,
                'message' => $message,
                'cause' => $e->getMessage(),
            ]);

            return [false, 'lease_lost_before_cancel'];
        }

        return [false, 'provider_canceled'];
    }

    /**
     * Danh that bai cung can lease. Mat lease giua chung thi khong duoc dong vao
     * hang nua — bao mat quyen, de nguoi dang giu no quyet dinh.
     *
     * @return array{0: bool, 1: string}
     */
    private function failOrLose(
        string $renderId,
        string $token,
        RenderFailureClass $class,
        string $reason,
        string $message,
    ): array {
        try {
            $this->failures->fail($renderId, $token, $class, $reason, $message, self::WORKER);
        } catch (Throwable $e) {
            Log::warning('Không ghi được thất bại của lượt render: lượt đã mất quyền ghi', [
                'render_id' => $renderId,
                'reason' => $reason,
                'failure' => $class->value,
                'message' => $message,
                'cause' => $e->getMessage(),
            ]);

            return [false, 'lease_lost_before_failure'];
        }

        return [false, $reason];
    }

    /** @param  ?int  $seconds  how long the lease must run for the step that follows; null keeps the usual lease of RenderLeaseService */
    private function renew(string $renderId, string $token, ?int $seconds = null): bool
    {
        try {
            $this->lease->heartbeat($renderId, $token, self::WORKER, $seconds);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Bien lai duoc ghi TRUOC khi dong vao bat ky trang thai nao, va khong phu thuoc
     * lease: provider da nhan job thi khoan tien do ton tai du ta con quyen ghi hay
     * khong. CAS ben duoi chi la duong nhanh cap nhat trang thai hien tai.
     *
     * @param  array<string, mixed>  $result
     */
    private function keepJobId(VideoRender $render, string $claimToken, array $result): bool
    {
        if (! $this->recordReceipt($render, $claimToken, $result)) {
            // Provider da nhan job ma ta khong ghi noi bang chung. Khong duoc di tiep
            // nhu the da ghi: dung lai va noi dung ten van de.
            Log::error('Khong ghi duoc bien lai submit — job da tra tien khong co bang chung ben', [
                'render_id' => $render->id,
                'attempt_no' => $render->attempt_count,
                'claim_generation' => $render->claim_generation,
                'provider_job_id' => $result['job_id'],
            ]);

            return false;
        }

        $written = $this->renders->recordSubmittedJobIfLeaseHeld(
            $render->id,
            $claimToken,
            self::WORKER,
            $this->clock->now(),
            (string) $result['job_id'],
            json_encode($result['response'], JSON_UNESCAPED_UNICODE),
        );

        if ($written === 1) {
            return true;
        }

        // Mat quyen ghi trang thai — nhung bien lai o tren da ghi roi, nen job khong
        // mat. Attempt van duoc va them mot lan neu no con la cua minh, de nguoi doc
        // hang thay ngay ma khong phai tra cuu bien lai.
        $this->renderAttempts->recordJobOnOwnAttemptIfMissing(
            $render->id,
            $render->attempt_count,
            $claimToken,
            (string) $result['job_id'],
            json_encode($result['response'], JSON_UNESCAPED_UNICODE),
        );

        Log::warning('Veo submit thanh cong nhung mat quyen ghi trang thai', [
            'render_id' => $render->id,
            'attempt_no' => $render->attempt_count,
            'claim_generation' => $render->claim_generation,
            'provider_job_id' => $result['job_id'],
        ]);

        return false;
    }

    /**
     * Idempotent theo cap (attempt_id, provider_job_id): gui lai cung mot job cho
     * cung mot attempt khong duoc de ra hai bien lai.
     *
     * @param  array<string, mixed>  $result
     */
    private function recordReceipt(VideoRender $render, string $claimToken, array $result): bool
    {
        // Bien lai phai gan vao dung luot da tra tien, nen attempt phai khop ca
        // claim_token lan generation — khong duoc lay bua attempt cung so thu tu.
        $attempt = $this->renderAttempts->findAttemptForClaim($render->id, $render->attempt_count, $claimToken, $render->claim_generation);

        if ($attempt === null) {
            return false;
        }

        $jobId = (string) $result['job_id'];

        // `insertOrIgnore` nuot MOI loi chu khong rieng trung khoa, nen khong duoc
        // coi no la da ghi: phai doc lai moi biet bien lai co that hay khong.
        $this->receipts->insertReceiptOrIgnore([
            'id' => (string) Str::uuid(),
            'render_id' => $render->id,
            'attempt_id' => $attempt->id,
            'attempt_no' => (int) $render->attempt_count,
            'claim_generation' => (int) $attempt->claim_generation,
            'claim_token' => $claimToken,
            'provider' => (string) $render->provider,
            'model' => (string) $render->model,
            'provider_job_id' => $jobId,
            'provider_request_id' => $result['request_id'],
            'response_json' => json_encode($result['response'], JSON_UNESCAPED_UNICODE),
            'observed_at' => $this->clock->now(),
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ]);

        $receipt = $this->receipts->findReceiptForAttemptJob($attempt->id, $jobId);

        if ($receipt === null) {
            return false;
        }

        // Ton tai chua du: mot dong CUNG job nhung khac claim/generation/provider la
        // bien lai cua lan khac, khong phai bang chung cho lan nay.
        return $receipt->render_id === $render->id
            && $receipt->attempt_no === (int) $render->attempt_count
            && $receipt->claim_generation === (int) $attempt->claim_generation
            && hash_equals((string) $receipt->claim_token, $claimToken)
            && $receipt->provider === (string) $render->provider
            && $receipt->model === (string) $render->model;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $pollResponse
     * @param  array{sha256: string, bytes: int, mime: string, local_path: string}  $file  the file poll() already fetched from the job, on the video disk at $path with a local copy; a download that failed never comes here, so a job whose file could not be fetched is still running and asked again
     * @param  string  $path  where the file is on the video disk: video/{render id}/clip.mp4
     * @return array{0: bool, 1: string} the render taken to artifact_writing and judged; the lease is held for checkLeaseSeconds() from here on, so the whole decode runs under it, and a lease lost on the way leaves no file behind
     */
    private function writeArtifact(
        VideoRender $render,
        string $token,
        array $spec,
        array $pollResponse,
        array $file,
        string $path,
    ): array {
        $dir = dirname($path);

        try {
            $render = $this->provider->markArtifactWriting($render, $token, $pollResponse);
        } catch (Throwable $e) {
            @unlink((string) $file['local_path']);
            $this->storage->disk((string) config('video.veo.disk'))->delete($path);

            throw $e;
        }

        if (! $this->renew($render->id, $token, self::checkLeaseSeconds())) {
            @unlink((string) $file['local_path']);
            $this->storage->disk((string) config('video.veo.disk'))->delete($path);

            return [false, 'lease_lost_before_artifact'];
        }

        if (($this->mediaPolicy($spec)['version'] ?? null) === MotoClipPlanBuilder::POLICY_VERSION_V2) {
            return $this->storeCheckedFile($render, $token, $spec, $file, $path);
        }

        $probed = $this->probe->inspect((string) $file['local_path']);
        @unlink((string) $file['local_path']);

        $expectedMs = (int) round(((float) ($spec['duration_seconds'] ?? 0)) * 1000);
        $policy = $this->mediaPolicy($spec);
        $tolerance = match (true) {
            $policy !== null => (int) $policy['duration_tolerance_ms'],
            $this->isOmni($spec) => (int) config('video.omni.target.duration_tolerance_ms', 500),
            default => (int) config('video.veo.duration_tolerance_ms', 1500),
        };

        if (! $probed['ok']) {
            $this->storage->disk((string) config('video.veo.disk'))->delete($path);

            return $this->failOrLose($render->id, $token, RenderFailureClass::ARTIFACT_INTEGRITY,
                'probe_failed', (string) $probed['error']);
        }

        $mismatch = $this->isOmni($spec) || $policy !== null ? $this->filmOutputMismatch($probed, $spec, $expectedMs, $tolerance) : null;

        if ($mismatch !== null) {
            return $this->failOrLose($render->id, $token, RenderFailureClass::ARTIFACT_INTEGRITY,
                'output_contract_mismatch', $mismatch.' — file da tra phi giu lai o '.$path.' de doi soat, khong duoc chon.');
        }

        if ($expectedMs > 0 && abs((int) $probed['duration_ms'] - $expectedMs) > $tolerance) {
            if ($policy !== null) {
                return $this->failOrLose($render->id, $token, RenderFailureClass::ARTIFACT_INTEGRITY,
                    'output_contract_mismatch',
                    sprintf('duration lech: file %dms, yeu cau %dms — file da tra phi giu lai o %s de doi soat, khong duoc chon.', (int) $probed['duration_ms'], $expectedMs, $path));
            }

            $this->storage->disk((string) config('video.veo.disk'))->delete($path);

            return $this->failOrLose($render->id, $token, RenderFailureClass::ARTIFACT_INTEGRITY,
                'duration_mismatch',
                sprintf('duration lech: file %dms, yeu cau %dms', (int) $probed['duration_ms'], $expectedMs));
        }

        $written = $this->renders->recordArtifactIfLeaseHeld($render->id, $token, self::WORKER, $this->clock->now(), [
            'artifact_path' => $path,
            'artifact_dir' => $dir,
            'bytes' => $file['bytes'],
            'duration_ms' => $probed['duration_ms'],
            'width' => $probed['width'],
            'height' => $probed['height'],
            'proof_method' => 'ffprobe_sha256',
            'proof_verified' => true,
        ]);

        if ($written !== 1) {
            $this->storage->disk((string) config('video.veo.disk'))->delete($path);

            return [false, 'lease_lost_before_artifact'];
        }

        $render = $this->renders->refreshRender($render);

        $this->checkpoint->complete(
            renderId: $render->id,
            claimToken: $token,
            requestHash: (string) $render->request_hash,
            providerRequestId: $render->provider_request_id,
            artifactManifest: [
                'render_id' => $render->id,
                'request_hash' => $render->request_hash,
                'canonical_hash' => $render->canonical_hash,
                'artifacts' => [[
                    'kind' => 'generated_video',
                    'path' => $path,
                    'sha256' => $file['sha256'],
                    'bytes' => $file['bytes'],
                    'mime' => $file['mime'],
                    'duration_ms' => $probed['duration_ms'],
                    'width' => $probed['width'],
                    'height' => $probed['height'],
                ] + ($policy === null ? [] : [
                    'audio_count' => (int) ($probed['audio_count'] ?? 0),
                    'has_audio' => (int) ($probed['audio_count'] ?? 0) > 0,
                ])],
            ],
            usage: new RenderAttemptUsage(null, null, null, null, null),
        );

        $render = $this->renders->refreshRender($render);
        $shot = $this->videoShots->loadShotOfRender($render);

        if ($shot !== null) {
            $this->shots->markVideoReady($shot, $render, (string) ($spec['motion_spec_hash'] ?? ''));
        }

        return [true, 'succeeded'];
    }

    /**
     * The file of a render whose request froze a media policy moto-clip-media-policy-v2 is measured, decoded whole and judged by that policy alone. A file that fails stays on its disk, its evidence and why written to the render, which fails and is never selectable; a file that passes is checkpointed with its evidence and handed to the shot, which takes it as the clip in use only when the request allows it. A local processor calls this the same way once it wrote its file.
     *
     * @param  VideoRender  $render  the render this worker (WORKER) holds by $token, in a state that may go on to checkpointing or failed (artifact_writing)
     * @param  array<string, mixed>  $spec  its frozen request
     * @param  array{sha256: string, bytes: int, mime: string, local_path: string}  $file  the file as written to the video disk at $path, and a local copy of it, which this removes
     * @param  string  $path  where the file is on the video disk: video/{render id}/clip.mp4
     * @return array{0: bool, 1: string} [$ok, $reason]
     */
    public function storeCheckedFile(VideoRender $render, string $token, array $spec, array $file, string $path): array
    {
        $check = $this->checkClipFile((string) $file['local_path'], (array) $spec['media_policy'], ['path' => $path, 'sha256' => (string) $file['sha256'], 'bytes' => (int) $file['bytes'], 'mime' => (string) $file['mime']]);
        @unlink((string) $file['local_path']);
        $disk = $this->storage->disk((string) config('video.veo.disk'));
        $measured = $check['measured'];
        $entry = [
            'kind' => 'generated_video',
            'path' => $path,
            'sha256' => (string) $file['sha256'],
            'bytes' => (int) $file['bytes'],
            'mime' => (string) $file['mime'],
            'duration_ms' => $measured['duration_ms'],
            'width' => $measured['width'],
            'height' => $measured['height'],
            'audio_count' => $measured['audio_streams'],
            'has_audio' => $measured['has_audio'],
            'media_check' => $check,
        ];
        $manifest = ['render_id' => (string) $render->id, 'request_hash' => (string) $render->request_hash, 'canonical_hash' => $render->canonical_hash, 'artifacts' => [$entry]];

        if (! $this->renew($render->id, $token)) {
            $disk->delete($path);

            return [false, 'lease_lost_before_artifact'];
        }

        if (! $check['passed']) {
            $this->renders->recordArtifactIfLeaseHeld($render->id, $token, self::WORKER, $this->clock->now(), [
                'artifact_manifest' => json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            return $this->failOrLose($render->id, $token, RenderFailureClass::ARTIFACT_INTEGRITY, (string) $check['code'],
                $check['reason'].' — file đã trả phí giữ lại ở '.$path.' (sha256 '.$file['sha256'].') để đối soát, không được chọn.');
        }

        $written = $this->renders->recordArtifactIfLeaseHeld($render->id, $token, self::WORKER, $this->clock->now(), [
            'artifact_path' => $path,
            'artifact_dir' => dirname($path),
            'bytes' => (int) $file['bytes'],
            'duration_ms' => $measured['duration_ms'],
            'width' => $measured['width'],
            'height' => $measured['height'],
            'proof_method' => self::PROOF_DECODED,
            'proof_verified' => true,
        ]);

        if ($written !== 1) {
            $disk->delete($path);

            return [false, 'lease_lost_before_artifact'];
        }

        $render = $this->renders->refreshRender($render);
        $this->checkpoint->complete(
            renderId: $render->id,
            claimToken: $token,
            requestHash: (string) $render->request_hash,
            providerRequestId: $render->provider_request_id,
            artifactManifest: $manifest,
            usage: new RenderAttemptUsage(null, null, null, null, null),
        );
        $render = $this->renders->refreshRender($render);
        $shot = $this->videoShots->loadShotOfRender($render);

        if ($shot !== null) {
            $this->shots->markVideoReady($shot, $render, (string) ($spec['motion_spec_hash'] ?? ''));
        }

        return [true, 'succeeded'];
    }

    /**
     * @param  string  $localFile  a local copy of the file
     * @param  array<string, mixed>  $policy  the media policy moto-clip-media-policy-v2 the request froze
     * @param  array{path: string, sha256: string, bytes: int, mime: string}  $file  the file as stored
     * @return array{version: string, passed: bool, code: ?string, reason: ?string, policy: array<string, mixed>, file: array<string, mixed>, measured: array<string, mixed>, decode: array{command: string, ok: bool, exit_code: ?int, errors: ?string}} the evidence of the file: what ffprobe measured, whether ffmpeg decoded all of it without an error, and why it fails the policy (probe_failed, decode_failed or output_contract_mismatch) or null when it passes
     */
    public function checkClipFile(string $localFile, array $policy, array $file): array
    {
        $probed = $this->probe->inspect($localFile);
        $decode = $probed['ok'] ? $this->decode($localFile) : ['command' => self::decodeCommand(), 'ok' => false, 'exit_code' => null, 'errors' => 'không giải mã vì ffprobe không đọc được file'];
        $measured = self::measured($probed);
        $problem = $probed['ok'] && $decode['ok'] ? self::mediaProblem($measured, $policy) : null;
        [$code, $reason] = match (true) {
            ! $probed['ok'] => ['probe_failed', 'không đọc được file video: '.$probed['error']],
            ! $decode['ok'] => ['decode_failed', 'giải mã toàn bộ file báo lỗi: '.$decode['errors']],
            $problem !== null => ['output_contract_mismatch', $problem],
            default => [null, null],
        };

        return ['version' => self::MEDIA_CHECK_VERSION, 'passed' => $code === null, 'code' => $code, 'reason' => $reason, 'policy' => $policy, 'file' => $file, 'measured' => $measured, 'decode' => $decode];
    }

    /**
     * @param  array<string, mixed>  $measured  measured() of a file
     * @param  array<string, mixed>  $policy  a media policy moto-clip-media-policy-v2
     * @return ?string why the file fails the policy: not one video stream with a readable length, a display rotation that cannot be read, another size as the file is shown once its rotation is applied, a length of file off the one asked for beyond the tolerance, a part kept that is not inside the file, more than one audio stream, under require_audio no readable audio stream, a stream that does not say when it starts or a sound that starts or ends off the picture beyond the drift, or the frame rate, frames, codec, pixel format or pixel shape the policy declares; null when it passes
     */
    public static function mediaProblem(array $measured, array $policy): ?string
    {
        $wanted = (int) $policy['duration_ms'];
        $tolerance = (int) $policy['duration_tolerance_ms'];
        $video = $measured['video_duration_ms'];
        $size = is_array($policy['output_size'] ?? null) ? array_map('intval', array_values($policy['output_size'])) : null;
        $turn = self::quarterTurns($measured['rotation'] ?? null);
        $shown = $turn === null ? null : ($turn % 2 === 1 ? [$measured['height'], $measured['width']] : [$measured['width'], $measured['height']]);
        [$start, $end] = [(int) $policy['used_start_ms'], (int) $policy['used_end_ms']];
        $audio = $policy['audio'] ?? null;
        $require = $audio === MotoContract::AUDIO_REQUIRE;
        $drift = $policy['av_drift_ms'] ?? null;
        $declared = static fn (string $key): bool => ($policy[$key] ?? null) !== null;

        return match (true) {
            ! in_array($audio, MotoClipPlanBuilder::AUDIO_POLICIES, true) => 'chính sách âm thanh '.json_encode($audio).' không phải chính sách code biết',
            $measured['video_streams'] !== 1 || $video === null => sprintf('cần đúng một luồng hình có thời lượng đọc được, file có %d luồng hình', $measured['video_streams']),
            $shown === null => sprintf('không đọc được hướng hiển thị của luồng hình (rotation %s)', json_encode($measured['rotation'] ?? null, JSON_UNESCAPED_UNICODE)),
            $size !== null && $shown !== $size && $turn === 0 => sprintf('kích thước %dx%d, yêu cầu %dx%d', (int) $measured['width'], (int) $measured['height'], $size[0], $size[1]),
            $size !== null && $shown !== $size => sprintf('kích thước hiển thị %dx%d (file %dx%d, xoay %d°), yêu cầu %dx%d', (int) $shown[0], (int) $shown[1], (int) $measured['width'], (int) $measured['height'], $turn * 90, $size[0], $size[1]),
            abs($video - $wanted) > $tolerance => sprintf('luồng hình dài %d ms, yêu cầu file %d ms (±%d ms)', $video, $wanted, $tolerance),
            abs((int) $measured['duration_ms'] - $wanted) > $tolerance => sprintf('file dài %d ms, yêu cầu %d ms (±%d ms)', (int) $measured['duration_ms'], $wanted, $tolerance),
            $start < 0 || $end <= $start || min($video, (int) $measured['duration_ms']) < $end => sprintf('file dài %d ms, phần phim giữ %d–%d ms không nằm trọn trong file', min($video, (int) $measured['duration_ms']), $start, $end),
            $measured['audio_streams'] > 1 => sprintf('file có %d luồng tiếng, cần nhiều nhất một', $measured['audio_streams']),
            $require && ($measured['audio_streams'] !== 1 || $measured['audio_duration_ms'] === null) => sprintf('chính sách require_audio cần đúng một luồng tiếng đọc được, file có %d luồng tiếng', $measured['audio_streams']),
            $require && ! is_int($drift) => 'chính sách require_audio không khai giới hạn lệch hình/tiếng (av_drift_ms)',
            $require && ! is_int($measured['av_drift_ms'] ?? null) => 'chính sách require_audio cần thời điểm bắt đầu của luồng hình và luồng tiếng, file không khai đủ',
            $require && abs($measured['av_drift_ms']) > $drift => sprintf('luồng tiếng %d–%d ms, luồng hình %d–%d ms, lệch quá %d ms', (int) $measured['audio_start_ms'], (int) $measured['audio_start_ms'] + (int) $measured['audio_duration_ms'], (int) $measured['video_start_ms'], (int) $measured['video_start_ms'] + $video, $drift),
            $declared('fps') && (! self::rateIs($measured['fps'], (int) $policy['fps']) || ! self::rateIs($measured['avg_frame_rate'], (int) $policy['fps'])) => sprintf('nhịp khung %s (trung bình %s), yêu cầu %d fps', (string) ($measured['fps'] ?? '?'), (string) ($measured['avg_frame_rate'] ?? '?'), (int) $policy['fps']),
            $declared('frames') && $measured['frames'] !== (int) $policy['frames'] => sprintf('file có %s frame, yêu cầu %d', $measured['frames'] === null ? 'không rõ' : (string) $measured['frames'], (int) $policy['frames']),
            $declared('codec') && $measured['codec'] !== $policy['codec'] => sprintf('codec %s, yêu cầu %s', (string) ($measured['codec'] ?? '?'), (string) $policy['codec']),
            $declared('pixel_format') && $measured['pixel_format'] !== $policy['pixel_format'] => sprintf('pixel format %s, yêu cầu %s', (string) ($measured['pixel_format'] ?? '?'), (string) $policy['pixel_format']),
            $declared('sar') && $measured['sar'] !== $policy['sar'] => sprintf('SAR %s, yêu cầu %s', (string) ($measured['sar'] ?? '?'), (string) $policy['sar']),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $probed  Mp4Probe::inspect()
     * @return array{duration_ms: ?int, video_duration_ms: ?int, audio_duration_ms: ?int, video_start_ms: ?int, audio_start_ms: ?int, av_start_offset_ms: ?int, av_end_offset_ms: ?int, av_drift_ms: ?int, width: ?int, height: ?int, video_streams: int, audio_streams: int, other_streams: int, has_audio: bool, fps: ?string, avg_frame_rate: ?string, frames: ?int, codec: ?string, pixel_format: ?string, sar: ?string, rotation: ?string, audio_codec: ?string} what ffprobe read of the file, the start and the length of each stream in whole milliseconds; how far the sound starts and ends after the picture (negative when before), and av_drift_ms, the larger of the two, null when a stream gives no start or no length
     */
    private static function measured(array $probed): array
    {
        $video = (array) ($probed['video'] ?? []);
        $audio = (array) ($probed['audio'] ?? []);
        $ms = static fn (mixed $seconds): ?int => is_numeric($seconds) ? (int) round((float) $seconds * 1000) : null;
        $picture = $ms($video['duration'] ?? null);
        $sound = $ms($audio['duration'] ?? null);
        $pictureAt = $ms($video['start_time'] ?? null);
        $soundAt = $ms($audio['start_time'] ?? null);
        $timed = $picture !== null && $sound !== null && $pictureAt !== null && $soundAt !== null;
        $opens = $timed ? $soundAt - $pictureAt : null;
        $closes = $timed ? ($soundAt + $sound) - ($pictureAt + $picture) : null;

        return [
            'duration_ms' => $probed['duration_ms'],
            'video_duration_ms' => $picture,
            'audio_duration_ms' => $sound,
            'video_start_ms' => $pictureAt,
            'audio_start_ms' => $soundAt,
            'av_start_offset_ms' => $opens,
            'av_end_offset_ms' => $closes,
            'av_drift_ms' => $timed ? (abs($opens) >= abs($closes) ? $opens : $closes) : null,
            'width' => $probed['width'],
            'height' => $probed['height'],
            'video_streams' => (int) $probed['video_count'],
            'audio_streams' => (int) $probed['audio_count'],
            'other_streams' => (int) $probed['other_count'],
            'has_audio' => (int) $probed['audio_count'] > 0,
            'fps' => $video['r_frame_rate'] ?? null,
            'avg_frame_rate' => $video['avg_frame_rate'] ?? null,
            'frames' => $video['nb_frames'] ?? null,
            'codec' => $video['codec_name'] ?? null,
            'pixel_format' => $video['pix_fmt'] ?? null,
            'sar' => $video['sample_aspect_ratio'] ?? null,
            'rotation' => $video['rotation'] ?? null,
            'audio_codec' => $audio['codec_name'] ?? null,
        ];
    }

    /**
     * @param  ?string  $rotation  the display rotation of the video stream as Mp4Probe read it, null when the file states none
     * @return ?int how many quarter turns the picture is shown by, 0 to 3: 0 when the file states no rotation; null when what it states is not a whole number of quarter turns in degrees, such as a display matrix written out, which this check does not interpret
     */
    private static function quarterTurns(?string $rotation): ?int
    {
        if ($rotation === null) {
            return 0;
        }

        if (! is_numeric($rotation) || fmod((float) $rotation, 90.0) !== 0.0) {
            return null;
        }

        return (((int) round((float) $rotation / 90)) % 4 + 4) % 4;
    }

    /** @return array{command: string, ok: bool, exit_code: ?int, errors: ?string} whether ffmpeg decoded every frame of the file it picks with no error printed */
    private function decode(string $file): array
    {
        $result = $this->ffmpeg->run(array_map(static fn (string $arg): string => $arg === '{file}' ? $file : $arg, self::DECODE));
        $errors = trim($result->stderr);

        return ['command' => self::decodeCommand(), 'ok' => $result->successful && $errors === '', 'exit_code' => $result->exitCode, 'errors' => $errors === '' ? ($result->successful ? null : 'ffmpeg thoát mã '.var_export($result->exitCode, true)) : Str::limit($errors, 2000)];
    }

    private static function decodeCommand(): string
    {
        return 'ffmpeg '.implode(' ', self::DECODE);
    }

    /** @return bool whether a frame rate ffprobe wrote as num/den is exactly that many frames a second */
    private static function rateIs(?string $rate, int $fps): bool
    {
        return is_string($rate) && preg_match('#^([0-9]+)/([1-9][0-9]*)$#', $rate, $parts) === 1 && (int) $parts[1] === $fps * (int) $parts[2];
    }

    /**
     * Doc lai mot khung hinh DA DONG BANG trong spec va kiem no chua doi.
     *
     * Dung chung cho ca anh dau lan anh cuoi: hai khung di cung mot request thi phai
     * chiu cung mot muc kiem, khong duoc mot cai nghiem mot cai long.
     *
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, mime: ?string, data: ?string, error: ?string}
     */
    private function frame(array $spec, string $key): array
    {
        $source = $spec[$key] ?? null;

        if (! is_array($source)) {
            return $this->noSource('spec khong co '.$key.' da dong bang');
        }

        $disk = (string) ($source['disk'] ?? '');
        $path = (string) ($source['path'] ?? '');

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true)) {
            return $this->noSource('disk nguon ngoai danh sach cho phep: '.$disk);
        }

        $filesystem = $this->storage->disk($disk);

        if ($path === '' || ! $filesystem->exists($path)) {
            return $this->noSource('khung hinh nguon khong con tren dia: '.$path);
        }

        $size = (int) $filesystem->size($path);

        if ($size <= 0 || $size > (int) config('video.veo.max_source_bytes', 33554432)) {
            return $this->noSource('khung hinh nguon co kich thuoc khong hop le: '.$size);
        }

        $bytes = (string) $filesystem->get($path);

        if (! hash_equals((string) ($source['sha256'] ?? ''), hash('sha256', $bytes))) {
            return $this->noSource('file nguon khac hash da dong bang');
        }

        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';

        if ($mime === '' || $mime !== (string) ($source['mime'] ?? '')) {
            return $this->noSource('mime nguon khac luc dong bang: '.($mime !== '' ? $mime : 'khong doc duoc'));
        }

        $width = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int) ($info[1] ?? 0) : 0;

        if ($width !== (int) ($source['width'] ?? 0) || $height !== (int) ($source['height'] ?? 0)) {
            return $this->noSource(sprintf(
                'kich thuoc khac luc dong bang: %dx%d, spec ghi %dx%d',
                $width, $height, (int) ($source['width'] ?? 0), (int) ($source['height'] ?? 0),
            ));
        }

        return ['ok' => true, 'mime' => $mime, 'data' => base64_encode($bytes), 'error' => null];
    }

    /** @return array{ok: bool, mime: ?string, data: ?string, error: ?string} */
    private function noSource(string $message): array
    {
        return ['ok' => false, 'mime' => null, 'data' => null, 'error' => $message];
    }

    /**
     * Dia chi goi lay tu spec DA DONG BANG chu khong phai entry registry hom nay:
     * registry la cai CHO PHEP, con spec la cai DA CHOT. Hai thu lech nhau thi
     * request_hash khong con phu duoc len thu that su duoc gui.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function target(array $spec): array
    {
        return [
            'api_version' => (string) $spec['api_version'],
            'model' => (string) $spec['model'],
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array{ok: bool, mime: ?string, data: ?string, error: ?string}  $source
     * @param  array{ok: bool, mime: ?string, data: ?string, error: ?string}|null  $end
     * @return array<string, mixed>
     */
    private function payload(array $spec, array $source, ?array $end = null): array
    {
        // Canary that bi Veo tu choi da chung minh `inlineData` khong duoc nhan
        // o predictLongRunning. Endpoint nay nhan image Vertex-style.
        //   - anh di trong `image.bytesBase64Encoded`, kem `mimeType`
        //   - `durationSeconds` la so nguyen; canary thu hai da bi tu choi khi gui chuoi
        //   - khong co `sampleCount`: moi request tra ve dung mot video
        //   - image-to-video chi nhan `personGeneration = allow_adult`
        $instance = [
            'prompt' => (string) $spec['compiled_prompt']['prompt'],
            'image' => [
                'bytesBase64Encoded' => $source['data'],
                'mimeType' => $source['mime'],
            ],
        ];

        // `lastFrame` di CUNG CHO voi `image`, trong instances[0].
        //
        // Tai lieu Veo minh hoa `lastFrame.inlineData` — dung cai hinh dang ma chinh
        // endpoint nay DA TU CHOI cho `image` hom 2026-09-15. Nen o day dung lai hinh
        // dang da co bang chung (`bytesBase64Encoded`), va canary la thu quyet dinh no
        // dung hay sai — khong phai tai lieu.
        if ($end !== null) {
            $instance['lastFrame'] = [
                'bytesBase64Encoded' => $end['data'],
                'mimeType' => $end['mime'],
            ];
        }

        return [
            'instances' => [$instance],
            'parameters' => [
                'aspectRatio' => (string) $spec['aspect_ratio'],
                'resolution' => (string) $spec['resolution'],
                'durationSeconds' => (int) $spec['duration_seconds'],
                'personGeneration' => (string) $spec['person_generation'],
            ],
        ];
    }
}
