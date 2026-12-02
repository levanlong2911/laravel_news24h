<?php

namespace App\Video\Render\Video;

use App\Models\VideoArtifact;
use App\Models\VideoRender;
use App\Models\VideoRenderScene;
use App\Models\VideoShot;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoProviderSubmissionReceiptRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoRenderSceneRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\Mp4Probe;
use App\Video\Media\VideoModelRegistry;
use App\Video\Render\Enums\RenderStatus;
use App\Video\Render\RenderDispatchService;
use App\Video\Scene\Services\ShotIntentService;
use App\Video\Scene\Services\ShotSelectionReconciler;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Clip sinh ra TU khung hinh da duyet cua chinh scene do, nen no thua ca bo hash
 * cua lan render khung hinh ay. Khong dung lai bo hash nay thi hai lan render
 * cung mot scene co the khai hai canonical khac nhau.
 *
 * Anh nguon duoc dong bang ca `disk` chu khong chi `path`: `artifact_path` cua
 * duong cu co the tro ra ngoai moi disk cua Laravel, va luc do clip khong tai lap
 * duoc — phai bao ngay o day chu khong phai sau khi da tra tien.
 */
final class SceneClipDispatchService
{
    public const TASK = 'scene_clip';

    // v5 them `end_frame` vao request. Phai doi version de request_hash khong the
    // tro lai hang da tao theo wire contract cu — va de executor tu choi thang mot
    // hang v4 con dang cho, thay vi gui di mot payload thieu nua hop dong.
    //
    // Hang v4 tro thanh LICH SU CHI DOC. Retry khong hoi sinh hang cu (xem
    // `idempotencyKey()`), no dung mot hang moi — nen hang moi luon la v5.
    public const PROVIDER_PAYLOAD_VERSION = 'veo-image-to-video-v5';

    public const PURPOSE_PRODUCTION = 'production';

    public const PURPOSE_CANARY = 'canary';

    /** @var string a 3D motion reference video made on this machine: never a film clip, never sent to a provider worker or poll */
    public const PURPOSE_MOTION_REFERENCE = 'motion_reference';

    public const FILM_TASK = 'film_segment';

    public function __construct(
        private readonly RenderDispatchService $dispatch,
        private readonly VideoModelRegistry $registry,
        private readonly FilesystemFactory $storage,
        private readonly Mp4Probe $probe,
        private readonly ShotIntentService $intents,
        private readonly \App\Services\Video\MotoKeyframeFramingService $framing,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly VideoRenderSceneRepositoryInterface $scenes,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly VideoProviderSubmissionReceiptRepositoryInterface $receipts,
        private readonly VideoShotRepositoryInterface $shots,
    ) {}

    /**
     * @param  array<string, mixed>  $plan  the shot plan the factory receives
     * @param  list<array<string, mixed>>  $references  the segment's approved keyframes and design images, in send order
     * @param  array<string, mixed>  $controls  model_id, resolution, aspect_ratio, duration_seconds
     */
    public function createFilmSegment(
        VideoShot $shot,
        VideoRenderScene $owner,
        array $plan,
        array $references,
        array $controls,
        int $expectedIntentVersion,
        string $operationId,
    ): VideoRender {
        $payloadHash = hash('sha256', json_encode([
            'shot_id' => (string) $shot->id,
            'references' => array_column($references, 'artifact_id'),
            'controls' => $this->canonical($controls),
            'expected_intent_version' => $expectedIntentVersion,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        [$updated, $render, $reason] = $this->intents->dispatch(
            $shot,
            $expectedIntentVersion,
            $operationId,
            $payloadHash,
            fn (VideoShot $locked): VideoRender => $this->buildFilmSegment($locked, $owner, $plan, $references, $controls),
        );

        if ($updated === null || $render === null) {
            throw new RuntimeException($reason);
        }

        $shot->setRawAttributes($updated->getAttributes(), true);

        return $render;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $references
     * @param  array<string, mixed>  $controls
     */
    private function buildFilmSegment(VideoShot $shot, VideoRenderScene $owner, array $plan, array $references, array $controls): VideoRender
    {
        $request = $this->freezeFilmSegment($owner, $plan, $references, $controls);
        $requestJson = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $requestHash = hash('sha256', $requestJson);

        if (trim((string) $shot->compiled_prompt) !== $request['compiled_prompt']['prompt']) {
            throw new RuntimeException('film_segment_prompt_mismatch: prompt của shot khác prompt sẽ gửi.');
        }

        return $this->dispatch->create(
            sessionId: null,
            assetId: (string) $owner->id,
            provider: (string) $request['provider'],
            model: (string) $request['model'],
            idempotencyKey: $this->idempotencyKey($shot, $requestHash, self::PURPOSE_PRODUCTION),
            requestJson: $requestJson,
            requestHash: $requestHash,
            canonicalRevisionId: '',
            canonicalHash: '',
            projectionHash: '',
            constraintSetHash: hash('sha256', (string) json_encode(array_column($request['references'], 'sent_sha256'))),
            promptSpecHash: hash('sha256', (string) $request['compiled_prompt']['prompt']),
            providerPromptPlanHash: '',
            promptHash: hash('sha256', (string) $request['compiled_prompt']['prompt']),
            renderKind: 'video',
            shotId: $shot->id,
            executionPurpose: self::PURPOSE_PRODUCTION,
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $manifest
     * @param  array<string, mixed>  $controls
     * @return array<string, mixed>
     */
    private function freezeFilmSegment(VideoRenderScene $owner, array $plan, array $manifest, array $controls): array
    {
        $missing = $this->probe->problem();

        if ($missing !== null) {
            throw new RuntimeException('Khong do duoc video vi '.$missing.' Chua sua duoc thi khong tao doan phim.');
        }

        $entry = $this->registry->find(self::FILM_TASK, (string) ($controls['model_id'] ?? ''));

        if ($entry === null) {
            throw new RuntimeException('Model doan phim ngoai registry: '.(string) ($controls['model_id'] ?? ''));
        }

        foreach (['aspect_ratio' => 'aspect_ratios', 'resolution' => 'resolutions'] as $key => $allowed) {
            if (! in_array($controls[$key] ?? null, (array) ($entry['controls'][$allowed] ?? []), true)) {
                throw new RuntimeException($key.' '.var_export($controls[$key] ?? null, true).' ngoai registry cua '.$entry['model'].'.');
            }
        }

        $seconds = (int) ($controls['duration_seconds'] ?? 0);

        if ($seconds !== (int) ($plan['duration_seconds'] ?? 0) || $seconds > (int) ($entry['controls']['max_seconds'] ?? 0)) {
            throw new RuntimeException(sprintf(
                'storyboard_duration_mismatch: doan phim da duyet %ds, luot render chon %ds, model toi da %ds.',
                (int) ($plan['duration_seconds'] ?? 0), $seconds, (int) ($entry['controls']['max_seconds'] ?? 0),
            ));
        }

        $policy = (array) config('video.omni.reference');
        $references = [];

        foreach ($manifest as $item) {
            $artifact = is_array($item) ? $this->artifacts->findArtifact($item['artifact_id'] ?? null) : null;

            if ($artifact === null) {
                throw new RuntimeException('Anh tham chieu "'.(is_array($item) ? ($item['label'] ?? '?') : '?').'" khong con artifact.');
            }

            $frame = $this->freezeFrame($artifact, null);

            if (! hash_equals((string) ($item['original_sha256'] ?? ''), $frame['sha256'])) {
                throw new RuntimeException('Anh tham chieu "'.($item['label'] ?? '?').'" khac sha256 da duyet trong ke hoach.');
            }

            $references[] = $this->sentReference($frame, $policy) + [
                'role' => (string) ($item['role'] ?? ''),
                'label' => (string) ($item['label'] ?? ''),
                'candidate_id' => (string) ($item['candidate_id'] ?? ''),
            ];
        }

        if (count($references) > (int) ($entry['controls']['max_reference_images'] ?? 0)) {
            throw new RuntimeException(count($references).' anh vuot gioi han '.(int) $entry['controls']['max_reference_images'].' anh cua model.');
        }

        $sentBytes = array_sum(array_column($references, 'sent_bytes'));

        if ($sentBytes > (int) config('video.omni.max_reference_bytes')) {
            throw new RuntimeException(sprintf(
                'Tong anh gui di %.1f MB vuot gioi han %.1f MB cua mot request Omni.',
                $sentBytes / 1048576, (int) config('video.omni.max_reference_bytes') / 1048576,
            ));
        }

        $prompt = trim((string) ($plan['video_prompt'] ?? ''));

        if ($prompt === '') {
            throw new RuntimeException('Doan phim chua co prompt.');
        }

        return [
            'kind' => self::FILM_TASK,
            'provider_payload_version' => GeminiOmniVideoClient::PAYLOAD_VERSION,
            'provider' => $entry['provider'],
            'model' => $entry['model'],
            'api_version' => $entry['api_version'],
            'task' => $entry['controls']['task'] ?? null,
            'compiled_prompt' => ['prompt' => $prompt],
            'compile_version' => FilmSegmentPrompt::VERSION,
            'duration_seconds' => $seconds,
            'response_duration' => ($entry['controls']['duration_control'] ?? null) === 'request_field' ? $seconds.'s' : null,
            'aspect_ratio' => (string) $controls['aspect_ratio'],
            'resolution' => (string) $controls['resolution'],
            'audio' => (string) config('video.film_cut.preset.audio', ''),
            'store' => true,
            'segment_owner_id' => (string) $owner->id,
            'segment' => (int) ($owner->state_json['film']['segment'] ?? 0),
            'derivative_policy' => $policy,
            'references' => $references,
            'motion_spec_hash' => ShotSelectionReconciler::motionSpecHash(new VideoShot([
                'spec_json' => SceneShotFactory::specOf($plan),
                'to_state_id' => $plan['scene_state'] ?? null,
                'from_state_id' => $plan['state_before'] ?? null,
            ])),
        ];
    }

    /**
     * @param  array{artifact_id: string, scene_id: ?string, disk: string, path: string, sha256: string, mime: string, bytes: int, width: int, height: int}  $frame
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    private function sentReference(array $frame, array $policy): array
    {
        $sent = GeminiOmniVideoClient::reference((string) $this->storage->disk($frame['disk'])->get($frame['path']), $frame['mime'], $policy);

        if (! $sent['ok']) {
            throw new RuntimeException('Anh '.$frame['path'].' khong dung duoc lam tham chieu: '.$sent['error']);
        }

        return $frame + [
            'sent_sha256' => $sent['sent_sha256'],
            'sent_mime' => $sent['mime'],
            'sent_bytes' => $sent['sent_bytes'],
            'sent_width' => $sent['sent_width'],
            'sent_height' => $sent['sent_height'],
            'transform' => $sent['transform'],
        ];
    }

    /**
     * Duong cua man hinh. Anh cuoi do CHINH dich vu nay tra ra tu ban ke hoach,
     * khong bao gio do nguoi goi truyen vao — controller khong co cach nao chi
     * dinh mot anh cuoi tuy y.
     *
     * @param  VideoArtifact  $source  anh DA DUYET cua chinh scene nay
     * @param  array<string, mixed>  $controls
     * @param  array<string, mixed>  $frozen  what a caller freezes into the request beside what this service freezes, so the request hash covers it; empty adds nothing
     * @param  ?array{task: ?string, references: list<array{artifact: VideoArtifact, role: string, label: string}>}  $input  for a clip made from reference images: the images to send in their order, with $source the first of them, and the task to send or null for none; null sends $source alone as the first frame
     * @param  ?array{task: ?string}  $opening  for a clip of an execution plan opened on $source: the task its plan names, sent through interactions as the task of the first frame, and for a long-running model $source as its image with never a last frame, whatever the registry says of last frames; null keeps the first frame of the registry as before
     * @param  ?array{render_id: string, source_kind: string, disk: string, path: string, sha256: string, bytes: int, mime: string, duration_ms: int, width: int, height: int, fps: ?int}  $video  for a clip edited from a 3D motion reference: its source video, sent first through interactions with $input as the identity images (provider payload GeminiOmniVideoClient::EDIT_PAYLOAD_VERSION); the render row records it as source_render_id with source_kind; null sends no video
     */
    public function create(
        VideoShot $shot,
        VideoArtifact $source,
        string $modelId,
        array $controls = [],
        ?int $expectedIntentVersion = null,
        ?string $operationId = null,
        array $frozen = [],
        ?array $input = null,
        ?array $opening = null,
        ?array $video = null,
    ): VideoRender {
        if ($input !== null && $opening !== null) {
            throw new RuntimeException('Một clip mở từ một khung hình hoặc từ ảnh tham chiếu, không cả hai — chưa có gì được gửi.');
        }

        if ($video !== null && $input === null) {
            throw new RuntimeException('Clip sửa từ Video tham chiếu chuyển động gửi kèm ảnh nhận diện — chưa có gì được gửi.');
        }

        // HTTP callers must carry the ETag and operation identity they rendered
        // into the page. Direct unit tests exercise the same transaction with a
        // fresh operation instead of duplicating these transport-only values.
        if ($expectedIntentVersion === null || $operationId === null) {
            if (! app()->runningUnitTests()) {
                throw new RuntimeException('Scene clip dispatch requires intent version and operation id.');
            }

            $expectedIntentVersion = (int) $this->shots->refreshShot($shot)->intent_version;
            $operationId = (string) Str::uuid();
        }

        $payloadHash = hash('sha256', json_encode([
            'shot_id' => (string) $shot->id,
            'source_artifact_id' => (string) $source->id,
            'model_id' => $modelId,
            'controls' => $this->canonical($controls),
            'expected_intent_version' => $expectedIntentVersion,
        ] + ($input === null ? [] : ['input' => ['task' => $input['task'], 'references' => array_map(static fn (array $reference): string => (string) $reference['artifact']->id, array_values($input['references']))]])
        + ($opening === null ? [] : ['opening' => ['task' => $opening['task']]])
        + ($video === null ? [] : ['video' => ['render_id' => $video['render_id'], 'sha256' => $video['sha256']]]),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        [$updated, $render, $reason] = $this->intents->dispatch(
            $shot,
            $expectedIntentVersion,
            $operationId,
            $payloadHash,
            fn (VideoShot $locked): VideoRender => $this->build(
                $locked,
                $source,
                self::PURPOSE_PRODUCTION,
                $modelId,
                $controls,
                null,
                $frozen,
                $input,
                $opening,
                $video,
            ),
        );

        if ($updated === null || $render === null) {
            throw new RuntimeException($reason);
        }

        $shot->setRawAttributes($updated->getAttributes(), true);

        return $render;
    }

    /**
     * Duong canary: KHONG doc co `last_frame`, va chi den tu Artisan.
     *
     * Anh cuoi van phai do `successorFrame()` tra ra. Mot cap anh tuy y chi chung
     * minh Veo nhan hai anh; no khong chung minh duong scene chay dung.
     *
     * @param  array<string, mixed>  $controls
     */
    public function createCanary(
        VideoShot $shot,
        VideoArtifact $source,
        string $modelId,
        array $controls = [],
        ?string $expectedRequestHash = null,
    ): VideoRender {
        return $this->build($shot, $source, self::PURPOSE_CANARY, $modelId, $controls, $expectedRequestHash);
    }

    /**
     * Dong bang request va tra ve DE XEM, khong tao hang nao.
     *
     * Lenh canary phai hoi nguoi dung truoc khi tieu tien, ma cau hoi do chi co
     * nghia khi nguoi doc thay DUNG cai sap duoc gui. Va neu ho tu choi, hoac neu
     * anh cuoi khong phai cai ho mong doi, thi khong duoc de lai mot hang queued
     * nao — mot hang nhu the van an mot `attempt_no` va van bi worker nhin thay.
     *
     * @param  array<string, mixed>  $controls
     * @return array{request: array<string, mixed>, request_hash: string}
     */
    public function preflight(VideoShot $shot, VideoArtifact $source, string $modelId, array $controls = []): array
    {
        [, , $request] = $this->freezeRequest($shot, $source, self::PURPOSE_CANARY, $modelId, $controls);

        return ['request' => $request, 'request_hash' => $this->hashOf($request)];
    }

    /**
     * @param  array<string, mixed>  $controls
     * @param  array<string, mixed>  $frozen
     * @param  ?array{task: ?string}  $opening
     * @param  ?array<string, mixed>  $video  the source video of an edit, create()
     */
    private function build(
        VideoShot $shot,
        VideoArtifact $source,
        string $purpose,
        string $modelId,
        array $controls,
        ?string $expectedRequestHash = null,
        array $frozen = [],
        ?array $input = null,
        ?array $opening = null,
        ?array $video = null,
    ): VideoRender {
        [$entry, $keyframe, $request] = $this->freezeRequest($shot, $source, $purpose, $modelId, $controls, $input, $opening, $video);
        $request += $frozen;

        $requestJson = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $requestHash = hash('sha256', $requestJson);

        // Giua luc nguoi dung doc man hinh xac nhan va luc ho go "y", ban ke hoach
        // co the da doi. Chan TRUOC khi tao hang: cai duoc duyet phai la cai duoc gui.
        if ($expectedRequestHash !== null && ! hash_equals($expectedRequestHash, $requestHash)) {
            throw new RuntimeException(
                'Request da doi ke tu luc ban xem — chua tao hang nao. Chay lai de xem ban moi.',
            );
        }

        // CHECK `video_renders_one_owner` cho dung MOT chu so huu. Chu cua clip la
        // shot; session suy ra duoc qua shot, con dat ca hai la vi pham rang buoc.
        $render = $this->dispatch->create(
            sessionId: null,
            assetId: (string) ($shot->scene_id ?? $shot->shot_code),
            provider: (string) $entry['provider'],
            model: (string) $entry['model'],
            idempotencyKey: $this->idempotencyKey($shot, $requestHash, $purpose),
            requestJson: $requestJson,
            requestHash: $requestHash,
            canonicalRevisionId: (string) $keyframe->canonical_concept_revision_id,
            canonicalHash: (string) $keyframe->canonical_hash,
            projectionHash: (string) $keyframe->projection_hash,
            constraintSetHash: (string) $keyframe->constraint_set_hash,
            promptSpecHash: (string) $keyframe->prompt_spec_hash,
            providerPromptPlanHash: (string) $keyframe->provider_prompt_plan_hash,
            promptHash: hash('sha256', (string) $request['compiled_prompt']['prompt']),
            renderKind: 'video',
            shotId: $shot->id,
            executionPurpose: $purpose,
        );

        if ($video !== null && $render->source_render_id === null) {
            $this->renders->saveRender($render, ['source_render_id' => (string) $video['render_id'], 'source_kind' => (string) $video['source_kind']]);
        }

        return $render;
    }

    /** @param array<string, mixed> $request */
    private function hashOf(array $request): string
    {
        return hash('sha256', (string) json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $controls
     * @param  ?array{task: ?string}  $opening
     * @param  ?array<string, mixed>  $video  the source video of an edit, create()
     * @return array{0: array<string, mixed>, 1: VideoRender, 2: array<string, mixed>}
     */
    private function freezeRequest(
        VideoShot $shot,
        VideoArtifact $source,
        string $purpose,
        string $modelId,
        array $controls,
        ?array $input = null,
        ?array $opening = null,
        ?array $video = null,
    ): array {
        // Thieu ffprobe la loi cau hinh may, khong phai loi cua render: chan o day
        // thi khong o nao bi tao ra roi danh that bai vinh vien.
        $missing = $this->probe->problem();

        if ($missing !== null) {
            throw new RuntimeException(
                'Khong do duoc video vi '.$missing
                .' Chua sua duoc thi khong tao clip, de khoi tra tien cho mot file khong xac minh duoc.',
            );
        }

        $entry = $this->registry->find(self::TASK, $modelId);

        if ($entry === null) {
            throw new RuntimeException('Model clip ngoai registry: '.$modelId);
        }

        if (($entry['method'] ?? null) === VideoModelRegistry::INTERACTIONS) {
            if ($purpose !== self::PURPOSE_PRODUCTION) {
                throw new RuntimeException('Canary khung cuoi chi danh cho model predictLongRunning; '.$entry['model'].' khong nhan khung cuoi.');
            }

            return $this->freezeOmniRequest($shot, $source, $entry, $controls, $input, $opening, $video);
        }

        if ($video !== null) {
            throw new RuntimeException('Model '.$entry['model'].' khong sua video — Video tham chieu chuyen dong chi gui qua interactions.');
        }

        if ($input !== null) {
            throw new RuntimeException('Model '.$entry['model'].' khong nhan anh tham chieu — clip tu anh tham chieu chi gui qua interactions.');
        }

        // Canary khong doc co: no ton tai de CHUNG MINH co nay co duoc bat khong.
        $attach = $purpose === self::PURPOSE_CANARY
            || ($opening === null && ($entry['controls']['last_frame'] ?? false) === true);

        $end = $attach ? $this->successorFrame($shot) : null;

        if ($purpose === self::PURPOSE_CANARY && $end === null) {
            throw new RuntimeException(
                'Scene nay khong co scene ke noi tiep — canary phai chay tren mot scene co scene ke,'
                .' vi no can chung minh dung duong scene chu khong phai mot cap anh bat ky.',
            );
        }

        // Anh nguon la ARTIFACT DA DUYET, khong phai trang thai cua hang render:
        // duyet la hanh dong cua nguoi, va file kem sha256 moi la bang chung.
        //
        // Hang render cua no van duoc doc — nhung chi de thua lai bo hash canonical,
        // de hai lan render cung mot scene khong khai hai canonical khac nhau.
        $keyframe = $source->render_id === null
            ? null
            : $this->renders->findRender($source->render_id);

        if ($keyframe === null) {
            throw new RuntimeException('Anh da duyet khong gan voi lan render nao — khong truy duoc canonical.');
        }

        if ($purpose === self::PURPOSE_PRODUCTION && $shot->scene_id !== null) {
            $stillSelected = $this->images->isSelectedApprovedSceneKeyframe($shot->scene_id, $source->id);

            if (! $stillSelected && ! $this->framing->inUse($source, (string) $shot->scene_id)) {
                throw new RuntimeException(
                    'source_keyframe_changed: anh nguon khong con la keyframe duoc duyet cua scene.',
                );
            }
        }

        $prompt = trim((string) $shot->compiled_prompt);

        if ($prompt === '') {
            throw new RuntimeException('Shot chua co compiled_prompt cho chuyen dong.');
        }

        $request = [
            'kind' => self::TASK,
            // Provider tu choi `inlineData` trong canary dau tien. Wire shape la
            // mot phan cua request da dong bang, de retry khong am tham doi bytes.
            'provider_payload_version' => self::PROVIDER_PAYLOAD_VERSION,
            'provider' => $entry['provider'],
            'model' => $entry['model'],
            'api_version' => $entry['api_version'],
            'compiled_prompt' => ['prompt' => $prompt],
            'duration_seconds' => $this->choice($entry, $controls, 'durations', 'default_duration', 'duration_seconds'),
            'aspect_ratio' => $this->choice($entry, $controls, 'aspect_ratios', 'default_aspect_ratio', 'aspect_ratio'),
            'resolution' => $this->choice($entry, $controls, 'resolutions', 'default_resolution', 'resolution'),
            // Hop dong: image-to-video CHI nhan `allow_adult`
            // (veo_video_contract_2026_09_15.json). No la hang so cua hop dong, nhung
            // van phai nam trong spec — thu gi da gui di thi phai doc lai duoc tu day,
            // va request_hash phai phu duoc len no.
            'person_generation' => 'allow_adult',
            'source_render_id' => $keyframe->id,
            'source_artifact_id' => (string) $source->id,
            'source_artifact' => $this->freezeFrame($source, $shot->scene_id),
            // Khoa LUON co mat, ke ca khi khong co anh cuoi: `null` cung di vao
            // request_hash, nen "co end frame" va "khong co" khong bao gio ra cung
            // mot hash cho cung mot scene.
            'end_frame' => $end === null
                ? null
                : $this->freezeFrame($end['artifact'], $end['scene_id']),
            'motion_spec_hash' => ShotSelectionReconciler::motionSpecHash($shot),
        ];

        $this->assertPlannedDuration($shot, $entry, $request);
        $this->assertCombination($entry, $request, $purpose);
        $this->assertFramesAgree($request);

        return [$entry, $keyframe, $request];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $controls
     * @param  ?array{task: ?string}  $opening
     * @param  ?array<string, mixed>  $video  the source video of an edit, create(): the request then freezes it (source_video) with how it is sent (video_transport) under EDIT_PAYLOAD_VERSION, and asks for no duration, since the edit keeps the length of its source
     * @return array{0: array<string, mixed>, 1: VideoRender, 2: array<string, mixed>}
     */
    private function freezeOmniRequest(VideoShot $shot, VideoArtifact $source, array $entry, array $controls, ?array $input = null, ?array $opening = null, ?array $video = null): array
    {
        $keyframe = $source->render_id === null ? null : $this->renders->findRender($source->render_id);

        if ($keyframe === null) {
            throw new RuntimeException('Anh da duyet khong gan voi lan render nao — khong truy duoc canonical.');
        }

        if ($input === null && $shot->scene_id !== null && ! $this->images->isSelectedApprovedSceneKeyframe($shot->scene_id, $source->id)
            && ! $this->framing->inUse($source, (string) $shot->scene_id)) {
            throw new RuntimeException('source_keyframe_changed: anh nguon khong con la keyframe duoc duyet cua scene.');
        }

        $prompt = trim((string) $shot->compiled_prompt);

        if ($prompt === '') {
            throw new RuntimeException('Shot chua co compiled_prompt cho chuyen dong.');
        }

        $policy = (array) config('video.omni.reference');
        $seconds = $this->choice($entry, $controls, 'durations', 'default_duration', 'duration_seconds');
        $references = $input === null
            ? [$this->sentReference($this->freezeFrame($source, $shot->scene_id), $policy) + ['role' => 'first_frame', 'label' => (string) ($shot->shot_code ?? ''), 'candidate_id' => '']]
            : array_map(fn (array $reference): array => $this->sentReference($this->freezeFrame($reference['artifact'], null), $policy) + ['role' => (string) $reference['role'], 'label' => (string) $reference['label'], 'candidate_id' => ''], array_values($input['references']));

        if ($references === [] || count($references) > (int) ($entry['controls']['max_reference_images'] ?? 0)) {
            throw new RuntimeException(count($references).' anh tham chieu ngoai gioi han 1–'.(int) ($entry['controls']['max_reference_images'] ?? 0).' anh cua model.');
        }

        if (array_sum(array_column($references, 'sent_bytes')) > (int) config('video.omni.max_reference_bytes')) {
            throw new RuntimeException('Tong anh gui di vuot gioi han cua mot request Omni.');
        }

        $inline = (int) config('video.omni.files.inline_video_max_bytes', 0);
        $request = [
            'kind' => self::TASK,
            'provider_payload_version' => $video === null ? GeminiOmniVideoClient::PAYLOAD_VERSION : GeminiOmniVideoClient::EDIT_PAYLOAD_VERSION,
            'provider' => $entry['provider'],
            'model' => $entry['model'],
            'api_version' => $entry['api_version'],
            'task' => match (true) {
                $opening !== null => $opening['task'],
                $input === null => $entry['controls']['task'] ?? null,
                default => $input['task'],
            },
            'compiled_prompt' => ['prompt' => $prompt],
            'duration_seconds' => $seconds,
            'response_duration' => $video === null && ($entry['controls']['duration_control'] ?? null) === 'request_field' ? $seconds.'s' : null,
            'aspect_ratio' => $this->choice($entry, $controls, 'aspect_ratios', 'default_aspect_ratio', 'aspect_ratio'),
            'resolution' => $this->choice($entry, $controls, 'resolutions', 'default_resolution', 'resolution'),
            'audio' => '',
            'store' => true,
            'source_render_id' => $keyframe->id,
            'source_artifact_id' => (string) $source->id,
            'derivative_policy' => $policy,
            'references' => $references,
            'motion_spec_hash' => ShotSelectionReconciler::motionSpecHash($shot),
        ] + ($video === null ? [] : [
            'source_video' => array_intersect_key($video, array_flip(['render_id', 'source_kind', 'disk', 'path', 'sha256', 'bytes', 'mime', 'duration_ms', 'width', 'height', 'fps'])),
            'video_transport' => $inline > 0 && (int) $video['bytes'] <= $inline ? GeminiOmniVideoClient::VIDEO_INLINE : GeminiOmniVideoClient::VIDEO_FILES_API,
        ]);

        $this->assertPlannedDuration($shot, $entry, $request);

        return [$entry, $keyframe, $request];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $request
     */
    private function assertPlannedDuration(VideoShot $shot, array $entry, array $request): void
    {
        $planned = is_array($shot->spec_json) ? ($shot->spec_json['duration_seconds'] ?? null) : null;

        if (! is_int($planned) || $request['duration_seconds'] === $planned) {
            return;
        }

        if (! in_array($planned, (array) ($entry['controls']['durations'] ?? []), true)) {
            throw new RuntimeException(sprintf(
                'storyboard_duration_unsupported: storyboard đã duyệt %ds cho shot này nhưng model %s không làm được %ds — chọn model khác hoặc lập lại storyboard.',
                $planned, (string) $entry['model'], $planned,
            ));
        }

        throw new RuntimeException(sprintf(
            'storyboard_duration_mismatch: storyboard đã duyệt %ds cho shot này, lượt render đang chọn %ds — chọn đúng %ds hoặc lập lại storyboard.',
            $planned, (int) $request['duration_seconds'], $planned,
        ));
    }

    /**
     * Lam lai mot luot DA HONG phai la mot HANG MOI, khong phai hoi sinh hang cu:
     * `VideoRender` la su kien da xay ra, bat bien.
     *
     * Nhung chi duoc lam lai khi KHONG con bien lai nao: co bien lai nghia la
     * provider da nhan job va tien da di. Luc do gui lai la tra tien lan hai cho
     * cung mot canh — phai de nguoi doi soat quyet, khong phai mot cu bam.
     */
    private function idempotencyKey(VideoShot $shot, string $requestHash, string $purpose): string
    {
        // Hai duong phai co hai DONG idempotency rieng.
        //
        // Khi `last_frame` bat, request cua production va cua canary giong nhau TUNG
        // BYTE — `purpose` nam o cot chu khong nam trong request. Dung chung mot tien
        // to thi hai duong tra ve chinh hang cua nhau: canary nhan lai hang production,
        // va te hon, mot cu bam Render sau canary se nhan lai hang CANARY — ma man hinh
        // loc canary di, nen clip cua nguoi dung bien mat trong khi tien da tieu.
        $prefix = $purpose === self::PURPOSE_CANARY ? 'scene-clip-canary:' : 'scene-clip:';
        $base = $prefix.$shot->id.':'.$requestHash;

        $existing = $this->renders->findByShotIdempotencyPrefix($shot->id, $base);

        if ($existing->isEmpty()) {
            return $base;
        }

        // Luot chua ket thuc thi dung lai chinh no — day moi la idempotency that.
        $live = $existing->first(static fn (VideoRender $render): bool => ! in_array(
            $render->execution_status,
            [RenderStatus::FAILED, RenderStatus::CANCELLED],
            true,
        ));

        if ($live !== null) {
            return (string) $live->idempotency_key;
        }

        $paid = $this->receipts->existsForRenders($existing->pluck('id'));

        if ($paid) {
            throw new RuntimeException(
                'Luot truoc da duoc provider nhan job — khong tu dung lai, de khoi tra tien hai lan cho cung mot canh.',
            );
        }

        return $base.':r'.$existing->count();
    }

    /**
     * Anh da duyet duoc dong bang thanh BANG CHUNG, khong phai mot con tro: doc lai
     * dung file nay tu dia thi phai ra dung nhung byte nay.
     *
     * `scene_id` nam TRONG snapshot chu khong ngoai no, vi voi anh cuoi thi "lay tu
     * scene nao" la du lieu chiu luc — no chung minh resolver da chon dung scene ke.
     *
     * @return array{artifact_id: string, scene_id: ?string, disk: string, path: string,
     *               sha256: string, mime: string, bytes: int, width: int, height: int}
     */
    private function freezeFrame(VideoArtifact $source, ?string $sceneId): array
    {
        $disk = (string) $source->storage_disk;
        $path = (string) $source->storage_path;
        $maxBytes = (int) config('video.veo.max_source_bytes', 33554432);

        if ($path === '') {
            throw new RuntimeException('Anh da duyet khong co storage_path.');
        }

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true)) {
            throw new RuntimeException('Anh da duyet nam tren disk khong duoc phep: '.$disk);
        }

        $filesystem = $this->storage->disk($disk);

        if (! $filesystem->exists($path)) {
            throw new RuntimeException('Khong thay file anh da duyet tren disk '.$disk.': '.$path);
        }

        $size = (int) $filesystem->size($path);

        if ($size <= 0 || $size > $maxBytes) {
            throw new RuntimeException('Anh da duyet co kich thuoc khong hop le: '.$size);
        }

        $bytes = (string) $filesystem->get($path);

        if (! hash_equals((string) $source->sha256, hash('sha256', $bytes))) {
            throw new RuntimeException('File anh da duyet khac sha256 da ghi trong artifact.');
        }

        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $width = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int) ($info[1] ?? 0) : 0;

        if (! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            throw new RuntimeException('Anh da duyet khong phai PNG/JPEG: '.($mime !== '' ? $mime : 'khong doc duoc'));
        }

        if ($width <= 0 || $height <= 0) {
            throw new RuntimeException('Khong doc duoc kich thuoc anh da duyet: '.$path);
        }

        return ['artifact_id' => (string) $source->id, 'scene_id' => $sceneId,
            'disk' => $disk, 'path' => $path, 'sha256' => hash('sha256', $bytes),
            'mime' => $mime, 'bytes' => $size, 'width' => $width, 'height' => $height];
    }

    /**
     * Registry noi tung o duoc chon gi, nhung khong noi hai o co di duoc voi nhau
     * khong. Rang buoc cheo nam o day, va chan TRUOC khi request roi khoi may.
     *
     * @param  array<string, mixed>  $request
     */
    private function assertCombination(array $entry, array $request, string $purpose): void
    {
        $this->assertLongResolutionDuration($entry, $request);
        $this->assertLastFrameAllowed($entry, $request, $purpose);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $request
     */
    private function assertLongResolutionDuration(array $entry, array $request): void
    {
        $long = (array) ($entry['controls']['long_resolutions'] ?? []);
        $required = $entry['controls']['long_resolution_duration'] ?? null;

        if ($long === [] || $required === null) {
            return;
        }

        $resolution = (string) $request['resolution'];
        $duration = (int) $request['duration_seconds'];

        if (in_array($resolution, $long, true) && $duration !== (int) $required) {
            throw new RuntimeException(sprintf(
                '%s chi nhan thoi luong %ds, dang chon %ds.',
                $resolution,
                (int) $required,
                $duration,
            ));
        }
    }

    /**
     * `last_frame` trong registry mang BA trang thai, khong phai hai:
     *
     *   - khong co khoa  => model nay chua he duoc khai cho lastFrame. Tu choi ca
     *     canary: khong co gi de thu, vi chua ai noi model nay nhan duoc anh cuoi.
     *   - `false`        => da khai nhung CHUA CO BANG CHUNG. Production tu choi;
     *     canary duoc di, vi canary ton tai dung de bien `false` thanh `true`.
     *   - `true`         => canary da di qua, production duoc dung.
     *
     * Hai trang thai thi canary tu ket lieu minh: no phai bat co production len moi
     * chay duoc, ma bat co production len chinh la thu no phai chung minh truoc.
     *
     * Va KHONG co luat `last_frame => 8 giay` o day. Tai lieu Veo chi bat 8 giay cho
     * extension, reference images va 1080p/4k; no khong noi gi ve `lastFrame`. Ghi mot
     * luat chua co bang chung vao registry la bien phong doan thanh hop dong.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $request
     */
    private function assertLastFrameAllowed(array $entry, array $request, string $purpose): void
    {
        if (($request['end_frame'] ?? null) === null) {
            return;
        }

        if (! array_key_exists('last_frame', (array) ($entry['controls'] ?? []))) {
            throw new RuntimeException(
                'Model '.((string) $request['model']).' khong khai `last_frame` trong registry.',
            );
        }

        if ($purpose === self::PURPOSE_CANARY) {
            return;
        }

        if ($entry['controls']['last_frame'] !== true) {
            throw new RuntimeException(
                'Model '.((string) $request['model']).' chua bat `last_frame` trong registry.',
            );
        }
    }

    /**
     * Hai khung lech ti le thi model tu cat hoac keo, ma checksum van dung ca hai nen
     * khong co gi bao. Chan o day, TRUOC khi request roi khoi may.
     *
     * Chi so HAI KHUNG VOI NHAU, khong so voi `aspect_ratio` cua lan render: mot khung
     * nguon lech ti le output van chay duoc tu truoc toi nay, va khong co bang chung
     * nao noi no hong. Them rang buoc do o day la doi hanh vi dang chay, khong phai
     * chan cai rui ro that.
     *
     * So bang phan so nguyen chu khong bang so thuc: 1152x2048, 1080x1920 va 720x1280
     * deu la 9:16 nhung khac pixel, nen ep cung kich thuoc la sai.
     *
     * @param  array<string, mixed>  $request
     */
    private function assertFramesAgree(array $request): void
    {
        $start = $request['source_artifact'] ?? null;
        $end = $request['end_frame'] ?? null;

        if (! is_array($start) || ! is_array($end)) {
            return;
        }

        $sw = (int) $start['width'];
        $sh = (int) $start['height'];
        $ew = (int) $end['width'];
        $eh = (int) $end['height'];

        // Nhan cheo, sai lech cho phep 1%.
        $left = $sw * $eh;
        $right = $sh * $ew;

        if (abs($left - $right) * 100 > max($left, $right)) {
            throw new RuntimeException(sprintf(
                'Anh dau %dx%d va anh cuoi %dx%d khac ti le — model se tu cat hoac keo mot trong hai.',
                $sw,
                $sh,
                $ew,
                $eh,
            ));
        }
    }

    /**
     * Anh cuoi cua clip scene N la keyframe DA DUYET cua scene N+1.
     *
     * Bon dieu kien chu khong phai ba: `continuity_group` cung phai khop, vi hang trong
     * DB co the bi chinh thang va `source_scene_code` mot minh khong du de noi hai scene
     * that su cung mot mach.
     *
     * Ba ket qua, va chung KHAC NHAU:
     *   - khong co scene ke  => null. Clip khong bi rang trang thai ket thuc, day la
     *     scene cuoi cua nhom va do la hop le.
     *   - co scene ke, keyframe da duyet => tra ve anh do.
     *   - co scene ke, keyframe CHUA duyet => NEM. Render tiep se sinh ra mot clip ket
     *     thuc o dau khong ai biet, roi scene ke bat dau tu mot anh khac: nhay hinh. Tra
     *     tien cho mot clip chac chan phai lam lai la sai.
     *
     * @return array{artifact: VideoArtifact, scene_id: string, scene_code: string}|null
     */
    private function successorFrame(VideoShot $shot): ?array
    {
        $sceneId = (string) ($shot->scene_id ?? '');

        if ($sceneId === '') {
            return null;
        }

        $scene = $this->scenes->findScene($sceneId);

        if ($scene === null || (string) ($scene->scene_code ?? '') === '') {
            return null;
        }

        $next = $this->scenes->findContinuationSuccessor($scene);

        if ($next === null) {
            return null;
        }

        $keyframe = $this->images->findApprovedSceneKeyframe($next->id);

        $artifact = $keyframe === null || $keyframe->selected_artifact_id === null
            ? null
            : $this->artifacts->findArtifactOfImage($keyframe->selected_artifact_id, $keyframe->id);

        if ($artifact === null) {
            $name = (string) ($next->title ?? '');

            throw new RuntimeException(sprintf(
                'successor_keyframe_unapproved: scene ke "%s" chua co anh duyet.'
                .' Clip cua scene nay phai ket thuc dung o do, nen duyet keyframe scene "%s" truoc da.',
                $name !== '' ? $name : (string) $next->scene_code,
                (string) $next->scene_code,
            ));
        }

        return [
            'artifact' => $artifact,
            'scene_id' => (string) $next->id,
            'scene_code' => (string) $next->scene_code,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $controls
     * @return mixed
     */
    private function choice(array $entry, array $controls, string $listKey, string $defaultKey, string $input)
    {
        $allowed = $entry['controls'][$listKey];
        $value = $controls[$input] ?? $entry['controls'][$defaultKey];

        if (! in_array($value, $allowed, true)) {
            throw new RuntimeException($input.' ngoai registry: '.var_export($value, true));
        }

        return $value;
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $child) {
            $value[$key] = $this->canonical($child);
        }

        return $value;
    }
}
