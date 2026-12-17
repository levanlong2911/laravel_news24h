<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Jobs\Video\SubmitClipRenderJob;
use App\Models\VideoArtifact;
use App\Models\VideoProject;
use App\Models\VideoRender;
use App\Models\VideoSession;
use App\Models\VideoShot;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoProviderSubmissionReceiptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoSessionEventRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Video\Media\FfmpegRunner;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\Mp4Probe;
use App\Video\Media\VideoModelRegistry;
use App\Video\Moto\MotionReferenceStale;
use App\Video\Moto\MotoClipPlanBuilder;
use App\Video\Moto\MotoClipPrompt;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Queue\VideoQueues;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\Video\SceneClipDispatchService;
use App\Video\Render\Video\SceneShotFactory;
use App\Video\Render\Video\VideoRenderExecutionService;
use App\Video\Render\VideoProviderCheckpointService;
use App\Video\Scene\Services\ShotIntentService;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Dispatches one shot of the approved plan through the shared render path. Every check runs before the request is frozen, and the transaction ends before the provider is called.
 */
final class MotoClipRenderService
{
    public const SHOT_TYPE = 'moto_clip';

    public const REQUEST_VERSION = 'moto-clip-request-v4';

    /** @var string the request of a clip of an execution plan (MotoContract::CLIP_PLAN_FORMAT_V3): it freezes how the clip is moved, the images it sends with their roles, the settings revision, the keyframe set, the length of the file and the part kept, the audio rule and the file checks, and only ever becomes a candidate when it finishes */
    public const REQUEST_VERSION_V3 = 'moto-clip-request-v5';

    /** @var string the one processor of the reference video MAGI-2 is sent (referenceVideoArguments()): the media policy of a clip names it, and a plan naming another is never sent */
    public const REFERENCE_VIDEO_PROCESSOR = 'ffmpeg-hold-last-frame-v1';

    /** @var string what a refusal says when what the page shows is no longer what would be sent */
    public const RELOAD = 'Prompt, model, keyframe hoặc nguồn đã đổi so với bản đang xem — tải lại trang để xem bản mới, chưa có gì được gửi.';

    /** @var string how render() answers an operation of an execution plan sent again: its attempt exists, and nothing was sent or run for this call */
    public const REPLAYED = 'replayed';

    /** @var list<RenderStatus> the statuses of an attempt that never reached the provider, so replacing it costs nothing */
    private const UNSENT = [RenderStatus::QUEUED, RenderStatus::RETRY_WAIT];

    /** @var list<RenderStatus> the statuses of an attempt that is over, which a new render of its shot leaves alone */
    private const SETTLED = [RenderStatus::SUCCEEDED, RenderStatus::FAILED, RenderStatus::CANCELLED];

    /** @var string retirement(): the attempt is a row of the local processor no worker holds, closed as lost by the next render of its shot */
    public const RETIRE_CLOSE = 'close';

    /** @var string retirement(): the attempt never left this machine, cancelled by the next render of its shot */
    public const RETIRE_CANCEL = 'cancel';

    /** @var string retirement(): the attempt is on its way or its outcome is unknown, and stops a new render of its shot until it is settled */
    public const RETIRE_WAIT = 'wait';

    public function __construct(
        private readonly MotoClipPlanService $plans,
        private readonly SceneShotFactory $factory,
        private readonly ShotIntentService $intents,
        private readonly SceneClipDispatchService $clips,
        private readonly VideoRenderExecutionService $execution,
        private readonly VideoProviderCheckpointService $checkpoints,
        private readonly FilesystemFactory $storage,
        private readonly FfmpegRunner $ffmpeg,
        private readonly MotoDynamicCropService $crops,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly VideoShotRepositoryInterface $shots,
        private readonly VideoSessionEventRepositoryInterface $events,
        private readonly VideoProviderSubmissionReceiptRepositoryInterface $receipts,
        private readonly MotoClipVideo3DService $video3d,
        private readonly Mp4Probe $probe,
    ) {}

    /**
     * @param  array{model_id: string, resolution: string, aspect_ratio: string, duration_ms: int}  $controls  what the page shows: the model, the resolution, the frame and the length of the file the plan asks for (render.duration_ms); for a dynamic crop, model_id is the processor of the clip (render.processor)
     * @param  string  $expectedHash  the hash of the clip the page shows
     * @param  ?int  $expectedSettings  under an execution plan, the revision of the shot settings the page holds; null leaves it to the page hash, which covers the revision too
     * @param  ?string  $requesterId  who asked, which names the queue lane of a dynamic crop where the video queue is on
     * @return array{0: VideoRender, 1: bool, 2: string} the attempt with how its submit went: the same operation sent again returns its own attempt and is never sent twice. For a clip of an execution plan that second call neither submits nor runs anything, whatever the attempt is doing: it answers [the attempt as it stands, true, REPLAYED], and the caller reads the state from the row. A dynamic crop is never submitted to a provider: where the video queue is on its job is queued with the row (queued), else this request makes the file itself after the row is committed (succeeded or the failure code)
     *
     * @throws RuntimeException when the clip cannot be sent; nothing was charged. A clip edited from a 3D motion reference whose sources changed since its 3D model or plan was made is refused with what changed, and those 3D records stay marked as needing an update after the dispatch is rolled back
     */
    public function render(string $projectId, string $shotId, array $controls, int $expectedIntent, string $operationId, string $expectedHash, ?int $expectedSettings = null, ?string $requesterId = null): array
    {
        if (! Str::isUuid($operationId)) {
            throw new RuntimeException('Mã thao tác render không hợp lệ — tải lại trang.');
        }

        $queued = VideoQueues::enabled();

        if ($queued && ($problem = VideoQueues::problem(SubmitClipRenderJob::seconds())) !== null) {
            throw new RuntimeException('Chưa nhận lượt render: '.$problem.' Chưa có gì được gửi.');
        }

        try {
            [$render, $replayed] = DB::transaction(function () use ($projectId, $shotId, $controls, $expectedIntent, $operationId, $expectedHash, $expectedSettings, $requesterId, $queued): array {
                [$render, $replayed] = $this->dispatch($projectId, $shotId, $controls, $expectedIntent, $operationId, $expectedHash, $expectedSettings, $requesterId);

                if ($queued && ! $replayed && $render->provider !== MotoClipPlanBuilder::LOCAL) {
                    SubmitClipRenderJob::dispatch((string) $render->id)
                        ->onConnection(VideoQueues::CONNECTION)
                        ->onQueue(VideoQueues::name(VideoQueues::API, $requesterId))
                        ->beforeCommit();
                }

                return [$render, $replayed];
            }, attempts: 3);
        } catch (MotionReferenceStale $e) {
            $this->video3d->markStale($e->records);

            throw new RuntimeException($e->getMessage().' Chưa có gì được gửi.', 0, $e);
        }

        if ($replayed && self::executionRow($render)) {
            return [$render, true, self::REPLAYED];
        }

        if ($render->provider === MotoClipPlanBuilder::LOCAL) {
            [$ok, $reason] = match (true) {
                $render->execution_status !== RenderStatus::QUEUED => [! in_array($render->execution_status, [RenderStatus::FAILED, RenderStatus::CANCELLED], true), $render->execution_status->value],
                VideoQueues::enabled() => [true, 'queued'],
                default => $this->crops->run((string) $render->id),
            };

            return [$this->renders->refreshRender($render), $ok, $reason];
        }

        if ($queued) {
            $render = $this->renders->refreshRender($render);

            return [$render, ! in_array($render->execution_status, [RenderStatus::FAILED, RenderStatus::CANCELLED], true), $render->execution_status === RenderStatus::QUEUED ? 'queued' : $render->execution_status->value];
        }

        [$ok, $reason] = $this->execution->submit((string) $render->id);

        return [$this->renders->refreshRender($render), $ok, $reason];
    }

    /**
     * @return array{0: bool, 1: string} one round of following an attempt, the same from the screen and from the background: a worker that died holding it is released, then the provider is asked once. It only ever reads what was sent and never sends again
     */
    public function track(string $renderId): array
    {
        $render = $this->renders->findRenderOrFail($renderId);
        $this->checkpoints->releaseStalledPoll($render);

        try {
            return $this->execution->poll($renderId);
        } catch (RuntimeException $e) {
            Log::info('Chưa hỏi được provider cho lượt clip', ['render_id' => $renderId, 'reason' => $e->getMessage()]);

            return [false, 'poll_busy'];
        }
    }

    /**
     * @return VideoRender the attempt closed as failed after a person checked that the provider holds no job for it, which frees the shot for a new click; the row stays in the history
     *
     * @throws RuntimeException when its outcome is not unknown or a job id is known, since that job can still be followed
     */
    public function abandon(string $renderId, string $note): VideoRender
    {
        return DB::transaction(function () use ($renderId, $note): VideoRender {
            $render = $this->renders->lockRenderOrFail($renderId);

            if ($render->execution_status !== RenderStatus::PROVIDER_UNKNOWN) {
                throw new RuntimeException('Chỉ đóng được lượt chưa rõ kết quả; lượt này đang ở '.$render->execution_status?->value.'.');
            }

            if ($this->checkpoints->knownJobId($render) !== null) {
                throw new RuntimeException('Lượt này có job đã biết — để vòng theo dõi đọc kết quả, không đóng tay.');
            }

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::FAILED,
                'failure_code' => 'abandoned_after_reconcile',
                'failure_message' => 'Đóng tay sau khi đối soát: '.$note,
                'execution_completed_at' => now(),
                'execution_version' => (int) $render->execution_version + 1,
            ]);

            return $render;
        }, attempts: 3);
    }

    /**
     * @return bool whether the row is an attempt of a clip of an execution plan (REQUEST_VERSION_V3), made by a provider or by the local processor
     */
    private static function executionRow(VideoRender $render): bool
    {
        return (((array) json_decode((string) $render->render_request_json, true))['moto_clip']['version'] ?? null) === self::REQUEST_VERSION_V3;
    }

    /**
     * @param  array{model_id: string, resolution: string, aspect_ratio: string, duration_ms: int}  $controls
     * @return array{0: VideoRender, 1: bool} the attempt of the operation and whether the operation had already made it
     */
    private function dispatch(string $projectId, string $shotId, array $controls, int $expectedIntent, string $operationId, string $expectedHash, ?int $expectedSettings, ?string $requesterId = null): array
    {
        $project = $this->projects->lockProject($projectId);
        $replayed = $this->replayed($projectId, $shotId, $controls, $operationId, $expectedHash);

        if ($replayed !== null) {
            return [$replayed, true];
        }

        $preview = $this->plans->preview($projectId);
        $clip = collect($preview['plan']['clips'])->firstWhere('shot_id', $shotId) ?? throw new RuntimeException("Shot {$shotId} không thuộc kế hoạch shot đã duyệt.");

        if (! hash_equals((string) $clip['hash'], $expectedHash)) {
            throw new RuntimeException(self::RELOAD);
        }

        if ($clip['blocked'] !== null) {
            throw new RuntimeException((string) $clip['blocked']['message']);
        }

        if (($preview['plan']['format'] ?? null) === MotoContract::CLIP_PLAN_FORMAT_V3) {
            return [$this->dispatchExecution($project, $shotId, $controls, $expectedIntent, $operationId, $preview, $clip, $expectedSettings, $requesterId), false];
        }

        $entry = collect($preview['models'])->firstWhere('id', $controls['model_id']);

        if ($entry === null || $controls['model_id'] !== $clip['render']['model']) {
            throw new RuntimeException('Model '.$controls['model_id'].' không phải model của clip này.');
        }

        // Every setting sent is one the hash of the page covers: a setting other than the plan's is refused, never sent.
        if ($controls['duration_ms'] !== $clip['render']['duration_ms'] || $controls['aspect_ratio'] !== $clip['render']['aspect_ratio'] || $controls['resolution'] !== $clip['render']['resolution']) {
            throw new RuntimeException('Thiết lập render khác bản đang xem — tải lại trang, chưa có gì được gửi.');
        }

        $seconds = self::requestSeconds($clip, $shotId);
        $source = $preview['source'];
        $row = collect($source['plan']['shots'])->firstWhere('id', $shotId);
        $session = $this->factory->sessionFor($projectId);
        $shot = $this->shot($session, $source, $row, $clip, $seconds, $expectedIntent);
        $input = $clip['input_mode'] === MotoClipPlanBuilder::REFERENCES ? $this->references($projectId, $clip) : null;
        $artifact = $input === null
            ? $this->artifacts->findArtifactOrFail($clip['keyframe']['artifact_id'])
            : (collect($input['references'])->first(static fn (array $reference): bool => $reference['artifact']->render_id !== null)['artifact'] ?? $input['references'][0]['artifact']);
        $stage = $this->plans->save($projectId, $preview);

        return [$this->clips->create($shot, $artifact, (string) $entry['id'], [
            'resolution' => $controls['resolution'],
            'aspect_ratio' => $controls['aspect_ratio'],
            'duration_seconds' => $seconds,
        ], (int) $shot->intent_version, $operationId, $this->frozen($projectId, $operationId, $preview['plan'], $clip, $entry, (string) $stage->id, $preview['audio']), $input), false];
    }

    /**
     * @param  array<string, mixed>  $clip  a clip made from reference images
     * @return array{task: string, references: list<array{artifact: VideoArtifact, role: string, label: string}>} the reference images of the clip in the order the plan gives them, each the very file the plan pins, sent with the task MotoContract::REFERENCE_TO_VIDEO so the provider takes every image as a reference and none as a frame of the clip
     *
     * @throws RuntimeException when an image is no longer the file the plan pinned
     */
    private function references(string $projectId, array $clip): array
    {
        $artifacts = $this->artifacts->findOwnedArtifactsByIds($projectId, array_column($clip['images'], 'artifact_id'))->keyBy('id');
        $references = [];

        foreach ($clip['images'] as $image) {
            $artifact = $artifacts->get($image['artifact_id']);

            if ($artifact === null || ! hash_equals((string) $image['sha256'], (string) $artifact->sha256)) {
                throw new RuntimeException('Ảnh tham chiếu '.((int) $image['position'] + 1).' của shot '.$clip['shot_id'].' không còn là file đã ghim — tải lại trang, chưa có gì được gửi.');
            }

            $references[] = ['artifact' => $artifact, 'role' => (string) $image['role'], 'label' => 'Image '.((int) $image['position'] + 1).' · '.$image['kind']];
        }

        return ['task' => MotoContract::REFERENCE_TO_VIDEO, 'references' => $references];
    }

    /**
     * @param  array{model_id: string, resolution: string, aspect_ratio: string, duration_ms: int}  $controls
     * @param  array<string, mixed>  $preview  the execution plan built now, under the lock of the project
     * @param  array<string, mixed>  $clip  its clip of the shot, not blocked and of the hash the page shows
     * @return VideoRender the attempt of a clip of an execution plan: exactly its images in their order, the delivery image of the keyframe set as the first frame or the references with the task of the plan, the length of file and resolution the plan asks for (no length for an Omni edit, whose file keeps the length of its source video), and a request that freezes every pin of the clip and only makes a candidate
     *
     * @throws RuntimeException when the saved settings are not the revision the plan was built from or the page holds, the clip is made by the local processor, the choice is no longer an offer of the policy, the images are not sent by their roles, a pinned file changed, or the settings sent are not the plan's; nothing was sent
     */
    private function dispatchExecution(VideoProject $project, string $shotId, array $controls, int $expectedIntent, string $operationId, array $preview, array $clip, ?int $expectedSettings, ?string $requesterId = null): VideoRender
    {
        $projectId = (string) $project->id;
        $planned = (int) $clip['settings']['revision'];
        $saved = MotoClipSourceService::settingsOf((array) ($project->metadata_json[MotoClipSourceService::INPUTS][$preview['source']['stage_id']][$shotId] ?? []), (array) $preview['plan']['execution_policy'], [])['revision'];

        if ($saved !== $planned || ($expectedSettings !== null && $expectedSettings !== $planned)) {
            throw new RuntimeException("Thiết lập clip của shot {$shotId} đã đổi (đã lưu revision {$saved}, trang đang giữ revision ".($expectedSettings ?? $planned).') — tải lại dữ liệu của shot; chưa có gì được gửi.');
        }

        if ($clip['render']['transport'] === MotoClipPlanBuilder::LOCAL) {
            return $this->dispatchLocal($project, $shotId, $controls, $expectedIntent, $operationId, $preview, $clip, $requesterId);
        }

        $entry = collect($preview['models'])->firstWhere('id', $controls['model_id']);

        if ($entry === null || $controls['model_id'] !== $clip['render']['model']) {
            throw new RuntimeException('Model '.$controls['model_id'].' không phải model của clip này.');
        }

        if ($controls['duration_ms'] !== $clip['render']['duration_ms'] || $controls['aspect_ratio'] !== $clip['render']['aspect_ratio'] || $controls['resolution'] !== $clip['render']['resolution']) {
            throw new RuntimeException('Thiết lập render khác bản đang xem — tải lại trang, chưa có gì được gửi.');
        }

        $seconds = self::requestSeconds($clip, $shotId);
        $row = collect($preview['source']['plan']['shots'])->firstWhere('id', $shotId);
        $execution = MotoShotFilmSource::execution((array) $preview['plan']['execution_policy'], (array) $row);
        $problem = self::offerProblem($execution, $clip, $preview['models'], (string) ($preview['source']['context']['aspect_ratio'] ?? '')) ?? self::imagesProblem($clip);

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        $promptInput = is_string($preview['prompts'][$shotId]['input_format'] ?? null) ? $preview['prompts'][$shotId]['input_format'] : null;

        if (! $this->ffmpeg->run(['-version'])->successful) {
            throw new RuntimeException('Không chạy được ffmpeg để giải mã kiểm file clip khi nhận về — chưa gửi, để khỏi trả tiền cho một file không xác minh được. Đặt VIDEO_FFMPEG_BIN rồi thử lại.');
        }

        $video3d = $clip['input_mode'] === MotoClipPlanBuilder::VIDEO_3D;
        $references = $clip['input_mode'] === MotoClipPlanBuilder::REFERENCES || $video3d;
        $input = $references ? ['task' => $clip['render']['task']] + $this->references($projectId, $clip) : null;
        $video = $video3d ? $this->sourceVideo($projectId, $shotId, $clip) : null;
        $sand = $video !== null && $clip['render']['transport'] === VideoModelRegistry::SAND_GENERATIONS;

        if ($sand) {
            $video['reference_video'] = $this->referenceVideo($shotId, $clip, $video);
        } elseif ($video !== null && MotoClipPlanBuilder::referenceVideoDuration((array) $clip['render'], (int) $clip['content_duration_ms']) !== null) {
            $video['reference_video'] = self::originalReferenceVideo($shotId, $clip, $video);
        }

        if ($references) {
            $source = collect($input['references'])->first(static fn (array $reference): bool => $reference['artifact']->render_id !== null)['artifact'] ?? $input['references'][0]['artifact'];
        } else {
            $this->pinnedFile($projectId, (array) $clip['keyframe']['master'], 'Ảnh master', $shotId);
            $source = $this->pinnedFile($projectId, (array) $clip['keyframe']['delivery'], 'Ảnh delivery', $shotId);
        }

        $shot = $this->shot($this->factory->sessionFor($projectId), $preview['source'], $row, $clip, $seconds, $expectedIntent);
        $stage = $this->plans->save($projectId, $preview);

        return $this->clips->create($shot, $source, (string) $entry['id'], [
            'resolution' => $controls['resolution'],
            'aspect_ratio' => $controls['aspect_ratio'],
        ] + ($seconds === null ? [] : ['duration_seconds' => $seconds]) + ($sand ? ['generate_audio' => $clip['audio_policy'] === MotoContract::AUDIO_REQUIRE] : []), (int) $shot->intent_version, $operationId, self::executionRequest($projectId, $operationId, $preview['plan'], $clip, $entry, (string) $stage->id, $preview['audio'], $promptInput), $input, $references ? null : ['task' => $clip['render']['task']], $video);
    }

    /**
     * @param  array<string, mixed>  $clip  a clip of input video_3d of the execution plan, not blocked
     * @return array{render_id: string, source_kind: string, disk: string, path: string, sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int} the source video the edit request freezes: the very file the clip pinned, read again and hashed, still the approved motion reference of the shot, and measured by ffprobe to pass the source_video checks of the media policy the clip pinned (MotoClipPlanBuilder::sourceVideoProblem())
     *
     * @throws RuntimeException when the reference is no longer approved or valid, its file changed or is gone, or the file ffprobe measures does not pass those checks; nothing was sent
     * @throws MotionReferenceStale when the approved sources of its 3D model or 3D plan, read again now (the strict read of MotoClipVideo3DService::stillHolds()), are no longer the ones those records pinned
     */
    private function sourceVideo(string $projectId, string $shotId, array $clip): array
    {
        $pin = is_array($clip['source_video'] ?? null) ? $clip['source_video'] : throw new RuntimeException("Shot {$shotId} chưa chọn Video tham chiếu chuyển động đã duyệt — chưa có gì được gửi.");
        if (! $this->video3d->stillHolds($projectId, $shotId, $pin, true)) {
            throw new RuntimeException("Video tham chiếu chuyển động của shot {$shotId} không còn là bản đã duyệt, hoặc nguồn 3D của nó đã đổi — tải lại trang, chưa có gì được gửi.");
        }

        $file = $this->video3d->pinnedBytes($pin);
        $probed = $this->probe->inspect($file['local_path']);

        if (! $probed['ok']) {
            throw new RuntimeException("Không đọc được Video tham chiếu chuyển động của shot {$shotId}: ".$probed['error'].' — chưa có gì được gửi.');
        }

        $rate = (string) ($probed['video']['r_frame_rate'] ?? '');
        $fps = preg_match('#^([0-9]+)/([1-9][0-9]*)$#', $rate, $parts) === 1 && (int) $parts[1] % (int) $parts[2] === 0 ? intdiv((int) $parts[1], (int) $parts[2]) : null;
        $measured = ['duration_ms' => (int) $probed['duration_ms'], 'width' => (int) $probed['width'], 'height' => (int) $probed['height'], 'fps' => $fps, 'mime' => (string) $pin['artifact']['mime']];
        $problem = MotoClipPlanBuilder::sourceVideoProblem((array) $clip['media_policy'], $measured);

        if ($problem !== null) {
            throw new RuntimeException("Shot {$shotId}: Video tham chiếu chuyển động {$problem} — chưa có gì được gửi.");
        }

        return [
            'render_id' => (string) $pin['render_id'],
            'source_kind' => MotoContract::SOURCE_KIND_MOTION_REFERENCE,
            'disk' => (string) $pin['artifact']['disk'],
            'path' => (string) $pin['artifact']['path'],
            'sha256' => (string) $pin['artifact']['sha256'],
            'bytes' => strlen($file['bytes']),
            'mime' => (string) $pin['artifact']['mime'],
            'duration_ms' => $measured['duration_ms'],
            'width' => $measured['width'],
            'height' => $measured['height'],
            'fps' => $fps,
        ];
    }

    /**
     * @param  array<string, mixed>  $clip  a clip of input video_3d sent to Omni as a reference video, with the reference video and the media policy it pinned
     * @param  array<string, mixed>  $video  sourceVideo() of the clip: its approved source video read again, hashed and measured, already passing the source_video checks of that media policy
     * @return array{processor: null, source: array{render_id: string, sha256: string}, disk: string, path: string, sha256: string, bytes: int, mime: string, duration_ms: int, planned_duration_ms: int, width: int, height: int, fps: ?int, motion: array{start_ms: int, end_ms: int}, hold_ms: int, used: array{start_ms: int, duration_ms: int}} the reference video Omni is sent: the approved source file itself — no file is made, nothing is held, padded, cut or encoded again — as long as the content, with the length ffprobe measured and the length the plan pinned
     *
     * @throws RuntimeException when the reference video of the plan is not this source sent as it is: another source, a length other than the content, a held frame, or a processor in its media policy; nothing was sent
     */
    private static function originalReferenceVideo(string $shotId, array $clip, array $video): array
    {
        $plan = (array) ($clip['reference_video'] ?? []);
        $content = (int) $clip['content_duration_ms'];
        $source = ['render_id' => (string) $video['render_id'], 'sha256' => (string) $video['sha256']];

        if (($plan['source'] ?? null) !== $source || ($plan['duration_ms'] ?? null) !== $content || ($plan['motion'] ?? null) !== ['start_ms' => 0, 'end_ms' => $content] || ($plan['hold_ms'] ?? null) !== 0
            || isset($clip['media_policy']['reference_video'])) {
            throw new RuntimeException("Shot {$shotId}: video tham chiếu Omni của kế hoạch không phải Video tham chiếu 3D nguyên bản, dài bằng nội dung và không giữ khung cuối — tải lại trang, chưa có gì được gửi.");
        }

        return [
            'processor' => null,
            'source' => $source,
            'disk' => (string) $video['disk'],
            'path' => (string) $video['path'],
            'sha256' => (string) $video['sha256'],
            'bytes' => (int) $video['bytes'],
            'mime' => (string) $video['mime'],
            'duration_ms' => (int) $video['duration_ms'],
            'planned_duration_ms' => $content,
            'width' => (int) $video['width'],
            'height' => (int) $video['height'],
            'fps' => $video['fps'],
            'motion' => ['start_ms' => 0, 'end_ms' => $content],
            'hold_ms' => 0,
            'used' => (array) $plan['used'],
        ];
    }

    /**
     * @param  array<string, mixed>  $clip  a clip of input video_3d sent to MAGI-2, with the reference video and the media policy it pinned
     * @param  array<string, mixed>  $video  sourceVideo() of the clip: its approved source video read again and measured
     * @return array{version: string, processor: string, source: array{render_id: string, sha256: string}, disk: string, path: string, manifest_path: string, sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int, motion: array{start_ms: int, end_ms: int}, hold_ms: int, used: array{start_ms: int, duration_ms: int}} the reference video MAGI-2 is sent: a file of its own beside the source, made once by REFERENCE_VIDEO_PROCESSOR from the source as it is — its motion from 0 to the end of the content, never moved, sped up or stretched, its last frame held to the length generated — kept with a manifest written once when it is made that pins what the file is made from and of: the hash of the source content (not the render that holds it, so renders of the same bytes share the file), the file made and its length, the processor, the motion and the hold; a file made before for the same source content, processor and lengths is used again only as its manifest records it (keptReference()), and a file without a manifest, which no request could have pinned, is made again; the source render of this clip is named in source of what is returned, never in the manifest
     *
     * @throws RuntimeException when the plan of the reference video is not the one of its clip, the processor of the plan is not the one this code runs, the file cannot be made, the file made does not pass the reference video checks of the media policy, or a file made before differs from its manifest; nothing was sent
     */
    private function referenceVideo(string $shotId, array $clip, array $video): array
    {
        $plan = (array) ($clip['reference_video'] ?? []);
        $rules = (array) ($clip['media_policy']['reference_video'] ?? []);
        $content = (int) ($plan['motion']['end_ms'] ?? 0);
        $generated = (int) ($plan['duration_ms'] ?? 0);
        $source = ['render_id' => (string) $video['render_id'], 'sha256' => (string) $video['sha256']];

        if (($rules['processor'] ?? null) !== self::REFERENCE_VIDEO_PROCESSOR || ($plan['source'] ?? null) !== $source || $content !== (int) $clip['content_duration_ms']
            || $generated !== (int) $clip['render']['duration_ms'] || $generated < $content || $generated < (int) $rules['min_ms'] || $generated > (int) $rules['max_ms']) {
            throw new RuntimeException("Shot {$shotId}: video tham chiếu MAGI-2 của kế hoạch không khớp video nguồn, thời lượng hoặc bộ xử lý ".self::REFERENCE_VIDEO_PROCESSOR.' — tải lại trang, chưa có gì được gửi.');
        }

        $disk = $this->storage->disk((string) $video['disk']);
        $path = 'video/sand-reference/'.$source['sha256'].'/'.self::REFERENCE_VIDEO_PROCESSOR.'-'.$content.'ms-'.intdiv($generated, 1000).'s.mp4';
        $manifestPath = substr($path, 0, -4).'.json';
        $pins = [
            'version' => MotoClipPlanBuilder::REFERENCE_VIDEO_POLICY,
            'processor' => self::REFERENCE_VIDEO_PROCESSOR,
            'source_sha256' => $source['sha256'],
            'disk' => (string) $video['disk'],
            'path' => $path,
            'manifest_path' => $manifestPath,
        ];
        $shape = [
            'motion' => ['start_ms' => 0, 'end_ms' => $content],
            'hold_ms' => $generated - $content,
            'planned_duration_ms' => $generated,
        ];

        if ($disk->exists($path) && $disk->exists($manifestPath)) {
            $made = $this->keptReference($shotId, $disk, $manifestPath, $pins + $shape, $video, $rules, $generated);
        } else {
            if ($disk->exists($path)) {
                Log::warning('moto.sand_reference.remade', ['shot_id' => $shotId, 'path' => $path, 'problem' => 'file có mà không có manifest: chưa lượt nào ghim nó']);
            }

            $made = $this->makeReference($shotId, $video, $rules, $content, $generated, $disk, $path);

            if (! $disk->put($manifestPath, json_encode($pins + $made + $shape, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
                throw new RuntimeException("Shot {$shotId}: không ghi được manifest của video tham chiếu MAGI-2 — chưa có gì được gửi.");
            }
        }

        return [
            'version' => $pins['version'],
            'processor' => $pins['processor'],
            'source' => $source,
            'disk' => $pins['disk'],
            'path' => $path,
            'manifest_path' => $manifestPath,
        ] + $made + [
            'motion' => $shape['motion'],
            'hold_ms' => $shape['hold_ms'],
            'used' => (array) $plan['used'],
        ];
    }

    /**
     * A reference video made before is used again only as the manifest written when it was made says: the same pins of source content (its sha256), processor,
     * place, motion, hold and length, and a file whose hash, size and measures are still the ones the manifest recorded and still pass the
     * reference video checks. A file that differs is never taken under a new hash nor made again over a file a request may have pinned.
     *
     * @param  array<string, mixed>  $expected  the pins and the shape the manifest must record for this clip
     * @param  array<string, mixed>  $video  sourceVideo() of the clip
     * @param  array<string, mixed>  $rules  the reference video checks of the media policy the clip pinned
     * @return array{sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int} the file as measured now, equal to its manifest
     *
     * @throws RuntimeException when the manifest cannot be read, records other pins or another file, or the file no longer passes the checks; nothing was sent
     */
    private function keptReference(string $shotId, Filesystem $disk, string $manifestPath, array $expected, array $video, array $rules, int $generated): array
    {
        $manifest = json_decode((string) $disk->get($manifestPath), true);
        $measured = $this->measuredReference($disk->path((string) $expected['path']), $video, $rules, $generated);
        $problem = match (true) {
            ! is_array($manifest) => 'manifest không đọc được',
            is_string($measured) => 'file '.$measured,
            default => null,
        };

        foreach (is_array($manifest) && is_array($measured) ? $expected + $measured : [] as $key => $value) {
            if ($problem === null && ($manifest[$key] ?? null) !== $value) {
                $problem = 'manifest ghi '.$key.' '.json_encode($manifest[$key] ?? null, JSON_UNESCAPED_SLASHES).', bây giờ là '.json_encode($value, JSON_UNESCAPED_SLASHES);
            }
        }

        if ($problem !== null) {
            Log::error('moto.sand_reference.manifest_mismatch', ['shot_id' => $shotId, 'path' => $expected['path'], 'problem' => $problem]);

            throw new RuntimeException("Shot {$shotId}: video tham chiếu MAGI-2 có sẵn ở {$expected['path']} không khớp manifest ({$problem}) — không dùng lại, không ghi đè; kiểm tra hoặc xoá file cùng manifest đó rồi bấm lại. Chưa có gì được gửi.");
        }

        return $measured;
    }

    /**
     * @param  array<string, mixed>  $video  sourceVideo() of the clip
     * @param  array<string, mixed>  $rules  the reference video checks of the media policy the clip pinned
     * @return array{sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int} the file REFERENCE_VIDEO_PROCESSOR made from the source, written to $path on $disk once it passes the checks
     *
     * @throws RuntimeException when ffmpeg fails, the file does not pass the checks or cannot be written; nothing was sent
     */
    private function makeReference(string $shotId, array $video, array $rules, int $content, int $generated, Filesystem $disk, string $path): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'moto_sand_reference_'.Str::random(8);
        File::ensureDirectoryExists($dir);
        $target = $dir.DIRECTORY_SEPARATOR.'reference.mp4';

        try {
            $result = $this->ffmpeg->run(self::referenceVideoArguments($this->storage->disk((string) $video['disk'])->path((string) $video['path']), $target, $content, $generated), MotoDynamicCropService::PROCESS_SECONDS);

            if (! $result->successful || ! is_file($target) || (int) filesize($target) === 0) {
                throw new RuntimeException("Shot {$shotId}: ffmpeg không tạo được video tham chiếu MAGI-2 — ".($result->tail() !== '' ? $result->tail() : 'mã thoát '.var_export($result->exitCode, true)).'; chưa có gì được gửi.');
            }

            $made = $this->measuredReference($target, $video, $rules, $generated);

            if (is_string($made)) {
                throw new RuntimeException("Shot {$shotId}: video tham chiếu MAGI-2 vừa tạo {$made} — chưa có gì được gửi.");
            }

            $stream = fopen($target, 'rb');
            $written = $stream !== false && $disk->put($path, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $written) {
                throw new RuntimeException("Shot {$shotId}: không ghi được video tham chiếu MAGI-2 lên đĩa — chưa có gì được gửi.");
            }

            return $made;
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * @param  string  $file  a reference video on this machine
     * @param  array<string, mixed>  $video  sourceVideo() of the clip it is made from
     * @param  array<string, mixed>  $rules  the reference video checks of the media policy the clip pinned
     * @return array{sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int}|string the file as ffprobe measures it, or why it is not the reference video of the clip: not one H.264 video stream without sound of the size and frame rate of its source, not as long as the file generated within the tolerance, or larger than the policy takes
     */
    private function measuredReference(string $file, array $video, array $rules, int $generated): array|string
    {
        $probed = $this->probe->inspect($file);
        $bytes = is_file($file) ? (int) filesize($file) : 0;

        if (! $probed['ok']) {
            return 'không đọc được: '.$probed['error'];
        }

        $rate = (string) ($probed['video']['r_frame_rate'] ?? '');
        $fps = preg_match('#^([0-9]+)/([1-9][0-9]*)$#', $rate, $parts) === 1 && (int) $parts[1] % (int) $parts[2] === 0 ? intdiv((int) $parts[1], (int) $parts[2]) : null;

        return match (true) {
            ($probed['video']['codec_name'] ?? null) !== 'h264' || $probed['audio'] !== null => 'không phải một luồng H.264 không tiếng',
            (int) $probed['width'] !== (int) $video['width'] || (int) $probed['height'] !== (int) $video['height'] => "khung {$probed['width']}×{$probed['height']} khác video nguồn {$video['width']}×{$video['height']}",
            $fps === null || $fps !== $video['fps'] => "tốc độ khung {$rate} khác video nguồn ".json_encode($video['fps']),
            abs((int) $probed['duration_ms'] - $generated) > (int) $rules['duration_tolerance_ms'] => "dài {$probed['duration_ms']} ms, cần {$generated} ms ± {$rules['duration_tolerance_ms']} ms",
            $bytes <= 0 || $bytes > (int) $rules['max_bytes'] => "nặng {$bytes} byte, ngoài giới hạn {$rules['max_bytes']} byte",
            default => ['sha256' => (string) hash_file('sha256', $file), 'bytes' => $bytes, 'mime' => (string) $rules['mime'], 'duration_ms' => (int) $probed['duration_ms'], 'width' => (int) $probed['width'], 'height' => (int) $probed['height'], 'fps' => $fps],
        };
    }

    /**
     * @param  string  $source  the approved source video on this machine
     * @param  string  $target  where the reference video is written
     * @param  int  $content  the length of the content of the shot (T) in milliseconds: the motion kept from 0
     * @param  int  $generated  the length MAGI-2 generates (G) in milliseconds: the last frame is held from T to G
     * @return list<string> the arguments of REFERENCE_VIDEO_PROCESSOR: the source cut at T from 0 with its timestamps kept, its last frame cloned for G − T, its frame rate and size unchanged, H.264 without sound
     */
    public static function referenceVideoArguments(string $source, string $target, int $content, int $generated): array
    {
        $seconds = static fn (int $ms): string => rtrim(rtrim(number_format($ms / 1000, 3, '.', ''), '0'), '.');

        return [
            '-v', 'error', '-nostdin', '-y',
            '-i', $source,
            '-vf', 'trim=start=0:end='.$seconds($content).',setpts=PTS-STARTPTS,tpad=stop_mode=clone:stop_duration='.$seconds($generated - $content),
            '-an', '-c:v', 'libx264', '-preset', 'medium', '-crf', '18', '-pix_fmt', 'yuv420p',
            '-movflags', '+faststart', $target,
        ];
    }

    /**
     * The local processor (spec §16 step 8): a clip of transport MotoClipPlanBuilder::LOCAL is made on this machine from the master of its keyframe set and its crop path, never through a provider. Its request is executionRequest() with no registry entry plus what MotoDynamicCropService freezes (the master, the processor, the output, the filter graph and the samples); its file is checked by VideoRenderExecutionService::storeCheckedFile() against the media policy it froze.
     *
     * @param  array{model_id: string, resolution: string, aspect_ratio: string, duration_ms: int}  $controls  model_id is the processor of the clip
     * @param  array<string, mixed>  $preview  the execution plan built now, under the lock of the project
     * @param  array<string, mixed>  $clip  its clip of the shot, not blocked and of the hash the page shows
     * @return VideoRender the queued row of the crop, a candidate when it finishes; nothing is rendered inside the transaction
     *
     * @throws RuntimeException when the settings sent are not the clip's, the choice is no longer an offer of the policy, the clip is not one the processor makes, a window of its path cannot be sampled, the master changed, or the machine cannot make it now; nothing was made
     */
    private function dispatchLocal(VideoProject $project, string $shotId, array $controls, int $expectedIntent, string $operationId, array $preview, array $clip, ?string $requesterId): VideoRender
    {
        $projectId = (string) $project->id;
        $execution = (array) $preview['plan']['execution_policy'];

        if ($controls['model_id'] !== $clip['render']['processor'] || $controls['duration_ms'] !== $clip['render']['duration_ms'] || $controls['aspect_ratio'] !== $clip['render']['aspect_ratio'] || $controls['resolution'] !== $clip['render']['resolution']) {
            throw new RuntimeException('Thiết lập render khác bản đang xem — clip Dynamic Crop do bộ xử lý '.$clip['render']['processor'].' tạo ở '.$clip['render']['resolution'].'; tải lại trang, chưa có gì được tạo.');
        }

        $problem = self::offerProblem($execution, $clip, $preview['models'], (string) ($preview['source']['context']['aspect_ratio'] ?? '')) ?? MotoDynamicCropService::clipProblem($clip, $execution) ?? $this->crops->problem();

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        $master = $this->pinnedFile($projectId, (array) $clip['keyframe']['master'], 'Ảnh master', $shotId);
        $row = collect($preview['source']['plan']['shots'])->firstWhere('id', $shotId);
        $shot = $this->shot($this->factory->sessionFor($projectId), $preview['source'], $row, $clip, intdiv((int) $clip['render']['duration_ms'], 1000), $expectedIntent);
        $stage = $this->plans->save($projectId, $preview);

        return $this->crops->create($shot, $master, (int) $shot->intent_version, $operationId, self::executionRequest($projectId, $operationId, $preview['plan'], $clip, null, (string) $stage->id, $preview['audio']), $clip, $execution, $requesterId);
    }

    /**
     * @param  array{artifact_id: string, sha256: string}  $pin  a file of the keyframe set as the clip pinned it
     * @return VideoArtifact the artifact of the project with that hash, whose file on its disk still holds those bytes
     *
     * @throws RuntimeException when the artifact, its recorded hash or its file is no longer the one pinned
     */
    private function pinnedFile(string $projectId, array $pin, string $what, string $shotId): VideoArtifact
    {
        $artifact = $this->artifacts->findOwnedArtifact($projectId, (string) ($pin['artifact_id'] ?? ''));
        $disk = $artifact === null || ! in_array((string) $artifact->storage_disk, (array) config('video.veo.source_disks', ['video_artifacts']), true) ? null : $this->storage->disk((string) $artifact->storage_disk);
        $stream = $disk === null || ! $disk->exists((string) $artifact->storage_path) ? null : $disk->readStream((string) $artifact->storage_path);
        $hash = null;

        if (is_resource($stream)) {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            fclose($stream);
            $hash = hash_final($context);
        }

        if ($artifact === null || $hash === null || ! hash_equals((string) ($pin['sha256'] ?? ''), (string) $artifact->sha256) || ! hash_equals((string) $artifact->sha256, $hash)) {
            throw new RuntimeException("{$what} của bộ keyframe shot {$shotId} không còn là file đã ghim — tải lại trang, chưa có gì được gửi.");
        }

        return $artifact;
    }

    /**
     * @param  array<string, mixed>  $execution  the execution policy the plan pinned, with the content length of the shot when it is a shot of a film handoff (MotoShotFilmSource::execution()), as the plan built the clip from it
     * @param  array<string, mixed>  $clip  a clip of the execution plan
     * @param  list<array<string, mixed>>  $models  the registry models the policy offers now
     * @return ?string why the way of moving, the input, the model, the resolution, the length of file and the audio rule of the clip are not, together, an available offer of the policy now; null when they are. The length of file is a positive whole number of milliseconds, and a whole number of seconds for every way but an Omni edit (render.mode video_edit), which asks for no length and keeps the length of its source video
     */
    public static function offerProblem(array $execution, array $clip, array $models, string $aspect): ?string
    {
        $subject = 'Shot '.$clip['shot_id'];
        $checked = MotoClipPlanBuilder::capability($execution, [
            'motion_method' => $clip['motion_method'],
            'input_mode' => $clip['input_mode'],
            'model' => $clip['render']['model'],
            'resolution' => $clip['render']['resolution'],
            'audio_policy' => $clip['audio_policy'],
        ], $models, $aspect, $subject);

        return match (true) {
            $checked['blocked'] !== null => (string) $checked['blocked']['message'],
            CanonicalJson::hash($checked['render']) !== CanonicalJson::hash((array) $clip['render']) || $checked['audio_policy'] !== $clip['audio_policy'] => $subject.': cách làm, model, resolution và thời lượng file của clip không còn là một lựa chọn của chính sách thực thi — tải lại trang, chưa có gì được gửi.',
            ! is_int($clip['render']['duration_ms']) || $clip['render']['duration_ms'] <= 0 => $subject.': thời lượng file '.json_encode($clip['render']['duration_ms']).' ms không phải số nguyên dương — chưa có gì được gửi.',
            $clip['render']['mode'] !== MotoClipPlanBuilder::VIDEO_EDIT && $clip['render']['duration_ms'] % 1000 !== 0 => $subject.': thời lượng file '.json_encode($clip['render']['duration_ms']).' ms không phải số giây nguyên model nhận — chưa có gì được gửi.',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $clip  a clip of the execution plan made by an AI video
     * @return ?string why the images of the clip are not sent by their roles: from a keyframe, exactly the delivery image of the approved set as the first frame; from references, only reference images, never a keyframe, in their order; null when they are
     */
    public static function imagesProblem(array $clip): ?string
    {
        $subject = 'Shot '.$clip['shot_id'];
        $images = array_values((array) $clip['images']);

        if ($clip['motion_method'] !== MotoContract::MOTION_AI_VIDEO) {
            return $subject.' không phải AI Video — clip này không gửi qua provider.';
        }

        if ($images !== [] && array_column($images, 'position') !== range(0, count($images) - 1)) {
            return $subject.': ảnh gửi đi không theo đúng thứ tự đã ghim — tải lại trang, chưa có gì được gửi.';
        }

        if (in_array($clip['input_mode'], [MotoClipPlanBuilder::REFERENCES, MotoClipPlanBuilder::VIDEO_3D], true)) {
            $wrong = array_values(array_filter($images, static fn (array $image): bool => ($image['send_as'] ?? null) !== 'reference' || ($image['kind'] ?? null) === 'keyframe'));
            $video3d = $clip['input_mode'] === MotoClipPlanBuilder::VIDEO_3D;
            $sand = $video3d && ($clip['render']['transport'] ?? null) === VideoModelRegistry::SAND_GENERATIONS;
            $original = $video3d && ! $sand ? MotoClipPlanBuilder::referenceVideoDuration((array) $clip['render'], (int) $clip['content_duration_ms']) : null;

            return match (true) {
                $images === [] => $subject.' chưa có ảnh tham chiếu nào để gửi.',
                $clip['keyframe'] !== null || $wrong !== [] => $subject.': clip từ ảnh tham chiếu chỉ gửi ảnh tham chiếu — không gửi keyframe như một ảnh tham chiếu.',
                $sand && (($clip['source_video']['send_as'] ?? null) !== MotoClipPlanBuilder::REFERENCE_VIDEO || ($clip['render']['mode'] ?? null) !== MotoContract::REFERENCE_TO_VIDEO || ! is_array($clip['reference_video'] ?? null)) => $subject.': clip MAGI-2 gửi đúng một video tham chiếu dựng từ Video tham chiếu 3D trước các ảnh nhận diện — tải lại trang, chưa có gì được gửi.',
                $original !== null && (($clip['source_video']['send_as'] ?? null) !== MotoClipPlanBuilder::REFERENCE_VIDEO || ($clip['reference_video']['duration_ms'] ?? null) !== $original || ($clip['reference_video']['hold_ms'] ?? null) !== 0) => $subject.': clip Omni gửi đúng một Video tham chiếu 3D nguyên bản, dài bằng nội dung, trước các ảnh nhận diện — tải lại trang, chưa có gì được gửi.',
                $video3d && ! $sand && $original === null && (($clip['source_video']['send_as'] ?? null) !== 'source_video' || ($clip['render']['mode'] ?? null) !== MotoClipPlanBuilder::VIDEO_EDIT || isset($clip['reference_video'])) => $subject.': clip sửa từ Video tham chiếu chuyển động gửi đúng một video nguồn trước các ảnh nhận diện — tải lại trang, chưa có gì được gửi.',
                default => null,
            };
        }

        $pin = is_array($clip['keyframe'] ?? null) ? $clip['keyframe'] : null;
        $image = count($images) === 1 ? $images[0] : null;

        if ($pin === null || $image === null || ($image['send_as'] ?? null) !== 'first_frame' || ($image['kind'] ?? null) !== 'keyframe'
            || ($image['artifact_id'] ?? null) !== $pin['artifact_id'] || ($image['artifact_id'] ?? null) !== ($pin['delivery']['artifact_id'] ?? null)
            || ($image['sha256'] ?? null) !== $pin['sha256'] || ($image['sha256'] ?? null) !== ($pin['delivery']['sha256'] ?? null)) {
            return $subject.': clip mở từ keyframe gửi đúng một ảnh — ảnh delivery của bộ keyframe đã duyệt, làm khung mở đầu; không gửi keyframe như một ảnh tham chiếu.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $plan  the execution plan
     * @param  array<string, mixed>  $clip  its clip
     * @param  ?array<string, mixed>  $entry  the registry entry of the model, null for the local processor
     * @param  array{policy: string, prefix: string, closing: list<string>}  $audio  the sound policy of the prompt
     * @param  ?string  $promptInput  the input format the run of the approved prompt pinned (ClipPromptWriterService::current() gives it as input_format); null for a clip with no prompt
     * @return array<string, mixed> what the request of a clip of an execution plan freezes beside the prompt and the sent images, so its hash covers every pin: the contract, the hash of the execution policy, the settings revision, the way of moving and the input, the render (transport, task, model, adapter, processor, frame, resolution, length of file), the part kept, the keyframe set (image, decision, master, delivery, crop), the images with their roles and hashes, the crop path, the audio rule, the approved prompt, the capability of the model and the file checks, and for a clip of input video_3d the source video it edits (source_video: the motion reference render, the 3D plan and model it was exported from, its file and hash) and, for a clip sent to MAGI-2, the reference video as planned (reference_video); it says a finished render only becomes a candidate (ShotIntentService::SELECTION_REVIEW). The writer it records for the prompt is the check that read the run that wrote it (MotoClipPrompt::checkVersionFor() of that run's input), never the one the plan writes new runs to: a prompt approved under an earlier revision keeps the name of its own check
     *
     * @throws RuntimeException when the clip has a prompt and the input its run was written from is not given
     */
    public static function executionRequest(string $projectId, string $operationId, array $plan, array $clip, ?array $entry, string $planStageId, array $audio, ?string $promptInput = null): array
    {
        if ($clip['prompt'] !== null && ($promptInput === null || $promptInput === '')) {
            throw new RuntimeException('Shot '.$clip['shot_id'].': lượt viết prompt video đã duyệt không ghi đầu vào nó được viết theo — không xác định được phép kiểm đã nhận prompt; tải lại trang, chưa có gì được gửi.');
        }

        return [
            ShotIntentService::SELECTION_KEY => ShotIntentService::SELECTION_REVIEW,
            'moto_clip' => [
                'version' => self::REQUEST_VERSION_V3,
                'project_id' => $projectId,
                'operation_id' => $operationId,
                'shot_id' => $clip['shot_id'],
                'scene_id' => $clip['scene_id'],
                'order' => $clip['order'],
                'source' => $plan['source'],
                'plan_stage_id' => $planStageId,
                'clip_hash' => $clip['hash'],
                'contract' => $plan['contract'],
                'execution_policy' => ['version' => $clip['execution_policy'], 'hash' => CanonicalJson::hash((array) $plan['execution_policy'])],
                'settings' => $clip['settings'],
                'motion_method' => $clip['motion_method'],
                'input_mode' => $clip['input_mode'],
                'content_duration_ms' => $clip['content_duration_ms'],
                'render' => $clip['render'],
                'used' => $clip['used'],
                'keyframe' => $clip['keyframe'],
                'images' => $clip['images'],
                'input' => ['mode' => $clip['input_mode'], 'images' => $clip['images']],
                'crop_plan' => $clip['crop_plan'],
                'audio_policy' => $clip['audio_policy'],
                'prompt' => $clip['prompt'] === null ? null : ['version' => $clip['prompt']['version'], 'sha256' => $clip['prompt']['sha256'], 'writer' => MotoClipPrompt::checkVersionFor($promptInput), 'stage_id' => $clip['prompt']['stage_id'], 'decision_id' => $clip['prompt']['decision_id'], 'source_fingerprint' => $clip['prompt']['source_fingerprint']],
                'capability' => [
                    'model_id' => $entry['id'] ?? null,
                    'adapter' => $clip['render']['adapter'],
                    'processor' => $clip['render']['processor'],
                    'method' => $entry['method'] ?? $clip['render']['transport'],
                    'api_version' => $entry['api_version'] ?? null,
                    'controls' => $entry['controls'] ?? null,
                ],
                'audio' => $audio,
            ] + (is_array($clip['source_video'] ?? null) ? ['source_video' => $clip['source_video']] : []) + (is_array($clip['reference_video'] ?? null) ? ['reference_video' => $clip['reference_video']] : []),
            'media_policy' => $clip['media_policy'],
        ];
    }

    /**
     * @param  array{model_id: string, resolution: string, aspect_ratio: string, duration_ms: int}  $controls
     * @return ?VideoRender the attempt this operation already made: the same shot, page hash, model or processor, resolution, frame and length of file (the render the request froze, or the seconds an older request asked for)
     *
     * @throws RuntimeException when the operation was used for something else
     */
    private function replayed(string $projectId, string $shotId, array $controls, string $operationId, string $expectedHash): ?VideoRender
    {
        $event = $this->events->findOperationForProject($projectId, $operationId);

        if ($event === null) {
            return null;
        }

        $render = $event->event_type === 'shot_render_dispatched'
            ? $this->renders->findRender($event->operation_result_json['render_id'] ?? null)
            : null;
        $request = $render === null ? [] : (array) json_decode((string) $render->render_request_json, true);
        $moto = (array) ($request['moto_clip'] ?? []);
        $length = $moto['render']['duration_ms'] ?? (is_int($request['duration_seconds'] ?? null) ? $request['duration_seconds'] * 1000 : null);

        if (($moto['shot_id'] ?? null) !== $shotId || ($moto['clip_hash'] ?? null) !== $expectedHash
            || ($moto['capability']['model_id'] ?? $moto['capability']['processor'] ?? null) !== $controls['model_id'] || ($request['resolution'] ?? null) !== $controls['resolution']
            || ($request['aspect_ratio'] ?? null) !== $controls['aspect_ratio'] || $length !== $controls['duration_ms']) {
            throw new RuntimeException('Mã thao tác này đã dùng cho một yêu cầu khác — tải lại trang.');
        }

        return $render;
    }

    /**
     * @param  array<string, mixed>  $clip  a clip sent to a model, of the length the page showed
     * @return ?int the whole seconds the request asks the model for (duration_seconds of the request and of the shot); null for an Omni edit (mode video_edit), which asks for no length and gives back the length of its source video
     *
     * @throws RuntimeException when a clip that asks for a length has one that is not whole seconds; nothing was sent
     */
    private static function requestSeconds(array $clip, string $shotId): ?int
    {
        $length = (int) $clip['render']['duration_ms'];

        if ($clip['render']['mode'] === MotoClipPlanBuilder::VIDEO_EDIT) {
            return null;
        }

        if ($length % 1000 !== 0) {
            throw new RuntimeException("Shot {$shotId}: file {$length} ms không phải số giây nguyên mà model nhận — tải lại trang, chưa có gì được gửi.");
        }

        return intdiv($length, 1000);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $clip
     * @param  ?int  $seconds  the length the request asks for, null when it asks none
     * @return VideoShot the shot of this revision of the plan, made here at the first dispatch and never when a page opens, with the prompt about to be sent
     *
     * @throws RuntimeException when another click changed the shot or an attempt is still on its way
     */
    private function shot(VideoSession $session, array $source, array $row, array $clip, ?int $seconds, int $expectedIntent): VideoShot
    {
        $shot = $this->shots->lockShotOfSession($session->id, $source['revision'], $row['id'], SceneShotFactory::KIND);

        // The row is found by its unique key; it is this shot only when its own metadata names the shot plan in force.
        if ($shot !== null &&($shot->metadata_json['moto_clip']['shot_plan_stage_id'] ?? null) !== $source['stage_id']) {
            throw new RuntimeException("Shot {$row['id']} ở revision này đang gắn với một kế hoạch shot khác — không ghi đè, chưa có gì được gửi.");
        }

        if ((int) ($shot?->intent_version ?? 0) !== $expectedIntent) {
            throw new RuntimeException('Clip đã thay đổi ở thao tác khác. Tải lại trang trước khi render.');
        }

        $inputs = [
            'compiled_prompt' => (string) ($clip['prompt']['text'] ?? ''),
            'spec_json' => SceneShotFactory::specOf(['title' => $row['id'], 'purpose' => $row['purpose'] ?? null, 'motion' => $row['action'] ?? null, 'camera' => $row['camera'] ?? null, 'duration_seconds' => $seconds]),
            'metadata_json' => ['moto_clip' => ['project_id' => $session->project_id, 'shot_plan_stage_id' => $source['stage_id'], 'shot_id' => $row['id'], 'scene_id' => $row['scene'], 'token' => $source['token']]],
            'shot_index' => (int) $clip['order'],
        ];

        if ($shot === null) {
            return $this->shots->refreshShot($this->shots->createShot($inputs + [
                'session_id' => $session->id,
                'beat' => mb_substr((string) $row['id'], 0, 40),
                'shot_code' => (string) $row['id'],
                'shot_type' => self::SHOT_TYPE,
                'kind' => SceneShotFactory::KIND,
                'plan_revision' => $source['revision'],
                'scene_status' => 'keyframe_ready',
            ]));
        }

        $this->releaseAttempts($shot);

        return $this->intents->replaceInputs($shot, $inputs);
    }

    /**
     * @param  bool  $receipts  whether a submission receipt of the attempt exists
     * @return ?string what a new render of the shot does with the attempt — the one rule the dispatch (releaseAttempts()) and the Render video screen share: null when the attempt is over and left alone; RETIRE_CLOSE for a row of the local processor that left the queue, has no receipt and whose lease ran out or was dropped; RETIRE_CANCEL for a row that never left this machine and has no receipt; RETIRE_WAIT for any other, which a provider may hold or a worker still makes
     */
    public static function retirement(VideoRender $render, bool $receipts): ?string
    {
        $unsent = in_array($render->execution_status, self::UNSENT, true);

        return match (true) {
            in_array($render->execution_status, self::SETTLED, true) => null,
            $render->provider === MotoClipPlanBuilder::LOCAL && ! $receipts && ! $unsent && ($render->lease_expires_at === null || $render->lease_expires_at->lessThanOrEqualTo(now())) => self::RETIRE_CLOSE,
            $unsent && ! $receipts => self::RETIRE_CANCEL,
            default => self::RETIRE_WAIT,
        };
    }

    /** @return ?string retirement() of the attempt with its submission receipts read now; reading it changes nothing */
    public function retirementOf(VideoRender $render): ?string
    {
        return self::retirement($render, ! in_array($render->execution_status, self::SETTLED, true) && $this->receipts->existsForRender($render->id));
    }

    /**
     * A row that never left the machine, left by a process that died before its submit, is cancelled so the click that replaces it can go, and so is a row of the local processor whose worker stopped holding it (its lease ran out or was dropped): it sent nothing anywhere. Nothing else is retired here: a job the provider may have taken blocks a new one until it is settled. Which of the three applies is retirement().
     *
     * @throws RuntimeException when an attempt is on its way or its outcome is unknown
     */
    private function releaseAttempts(VideoShot $shot): void
    {
        $open = $this->renders->lockOpenProductionRendersOfShot($shot->id, self::SETTLED);

        foreach ($open as $render) {
            $how = $this->retirementOf($render);

            if ($how === null) {
                continue;
            }

            if ($how === self::RETIRE_CLOSE) {
                $this->crops->close($render, 'không còn worker nào giữ lượt này (đang ở '.$render->execution_status->value.'); đóng để tạo lượt mới.');

                continue;
            }

            if ($how === self::RETIRE_WAIT) {
                throw new RuntimeException($render->execution_status === RenderStatus::PROVIDER_UNKNOWN
                    ? 'Lượt trước chưa rõ provider đã nhận hay chưa — không gửi lại để tránh trả tiền hai lần. Bấm Kiểm tra lại, hoặc đối soát rồi đóng lượt đó.'
                    : 'Lượt trước của shot này đang chạy — chờ kết quả rồi hãy gửi lượt mới.');
            }

            $this->renders->saveRender($render, [
                'execution_status' => RenderStatus::CANCELLED,
                'failure_code' => 'replaced_before_submit',
                'failure_message' => 'Lượt này chưa gửi đi và được thay bằng một lượt mới.',
                'execution_completed_at' => now(),
                'execution_version' => (int) $render->execution_version + 1,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $clip
     * @param  array<string, mixed>  $entry  the model as the registry describes it now
     * @param  array{policy: string, prefix: string, closing: list<string>}  $audio  the sound policy every approved video prompt follows in its own sound line
     * @return array<string, mixed> what the request freezes beside the prompt and the sent image: where the clip comes from and the parameters its execution and file checks read, so a later registry or config change cannot touch a running attempt. The file checks are the very ones the plan pinned and the page hash covered, never read again from config
     */
    private function frozen(string $projectId, string $operationId, array $plan, array $clip, array $entry, string $planStageId, array $audio): array
    {
        $interactions = ($entry['method'] ?? null) === VideoModelRegistry::INTERACTIONS;

        return [
            'moto_clip' => [
                'version' => self::REQUEST_VERSION,
                'project_id' => $projectId,
                'operation_id' => $operationId,
                'shot_id' => $clip['shot_id'],
                'scene_id' => $clip['scene_id'],
                'order' => $clip['order'],
                'source' => $plan['source'],
                'plan_stage_id' => $planStageId,
                'clip_hash' => $clip['hash'],
                'prompt' => ['version' => $clip['prompt']['version'], 'sha256' => $clip['prompt']['sha256'], 'writer' => $plan['contract']['writer'], 'stage_id' => $clip['prompt']['stage_id'], 'decision_id' => $clip['prompt']['decision_id'], 'source_fingerprint' => $clip['prompt']['source_fingerprint']],
                'contract' => $plan['contract'],
                'input' => ['mode' => $clip['input_mode'], 'images' => $clip['images']],
                'keyframe' => $clip['keyframe'],
                'capability' => [
                    'model_id' => $entry['id'],
                    'adapter' => $interactions ? GeminiOmniVideoClient::PAYLOAD_VERSION : SceneClipDispatchService::PROVIDER_PAYLOAD_VERSION,
                    'method' => $entry['method'],
                    'api_version' => $entry['api_version'],
                    'controls' => $entry['controls'],
                ],
                'audio' => $audio,
                'used' => $clip['used'],
            ],
            'media_policy' => $clip['media_policy'],
        ];
    }
}
