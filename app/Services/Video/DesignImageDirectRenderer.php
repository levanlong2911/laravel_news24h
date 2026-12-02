<?php

namespace App\Services\Video;

use App\Services\Video\ModelSheet\ModelSheetService;
use App\Enums\DesignImageStatus;
use App\Enums\ImageModel;
use App\Enums\ImageQuality;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoRender;
use App\Video\Locations\LocationReferencePrompt;
use App\Video\Media\RenderPriceSnapshot;
use App\Video\Media\SpecRouting;
use App\Video\ModelSheet\ModelSheetMaster;
use App\Video\Moto\MotoLocationImagePlan;
use App\Video\Queue\ProviderRateLimit;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Duong render dong bo: Laravel giu o, goi thang OpenAI, tu ghi so cai.
 *
 * Cung hinh dang voi duong Haiku/Sonnet dang chay: claim + lease NGAY TREN HANG
 * DU LIEU roi moi goi provider. Boc mot Job ra ngoai sau nay khong phai sua gi
 * ben trong.
 *
 * Ba chot giu tien:
 *   1. dedupe theo prompt hash o `DesignImageStore::createCandidate()`
 *   2. `claimForDirectRender()` — bam lan hai trong luc render gap `rendering`
 *   3. claim token kiem lai truoc khi ghi so cai
 *
 * Con thieu so voi duong hang doi: khong co outbox. Tien trinh chet SAU khi
 * provider da tinh tien thi khong co gi phat lai.
 */
class DesignImageDirectRenderer
{
    /** @var array<string, string> */
    private const SOURCE_EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private DesignImageQueue $queue,
        private OpenAiImageClient $client,
        private FilesystemFactory $storage,
        private GeminiImageClient $gemini,
        private RenderPriceSnapshot $prices = new RenderPriceSnapshot,
    ) {}

    /**
     * @param  list<string>|null  $acceptStatuses
     * @return array{0: ?VideoDesignImage, 1: string, 2: ?array{status: int, code: string, message: string, retry_after: ?int}} [$image, $reason, $refusal]
     *                                                reason: rendered|failed|not_enqueueable|image_not_found|<chan doan>; refusal: what the provider answered when it refused the call
     */
    public function renderNow(string $imageId, ?array $acceptStatuses = null): array
    {
        $budget = $this->budgetSeconds();

        [$image, $claimToken, $reason] = $this->queue->claimForDirectRender(
            $imageId, $budget, $acceptStatuses,
        );

        if ($claimToken === null) {
            return [$image, $reason, null];
        }

        /*
         * Mot ngoai le thoat ra khoi day la claim treo toi het lease va so cai
         * khong co dong nao — trong khi provider co the da tinh tien. Nen moi
         * duong ra deu phai di qua `recordDirectResult()`.
         */
        try {
            $spec = $this->spec($image, $image->prompt_spec_json ?? [], $claimToken);

            if (! in_array($spec['provider'], ['openai', 'gemini'], true)) {
                throw new RuntimeException('Provider chua co client: '.$spec['provider']);
            }

            if ($spec['provider'] === 'gemini' && ! in_array($spec['operation'], ['environment_plate', LocationReferencePrompt::OPERATION, 'scene_keyframe'], true)) {
                throw new RuntimeException('Gemini chi duoc dung cho environment_plate, '.LocationReferencePrompt::OPERATION.' va scene_keyframe, khong cho '.$spec['operation']);
            }

            if ($spec['quality_error'] !== null) {
                throw new RuntimeException($spec['quality_error']);
            }

            // O khai co gia ma khong mang duoc DU snapshot thi day la hang hong: mot
            // lan goi co tra tien khong duoc phep di ma sau nay khong doi soat duoc.
            //
            // Ap cho MOI provider, ke ca o tao truoc Pha 3C: hang cu van doc duoc va
            // van hien dung tren man hinh, nhung khong duoc dung de mua them mot luot
            // render nua.
            if ($spec['pricing'] === 'estimated'
                && ($spec['unit_cost_usd'] === null || $spec['pricing_version'] === '')) {
                throw new RuntimeException(
                    'O khai estimated nhung snapshot gia khong day du — khong gui request.',
                );
            }

            $result = match ($spec['operation']) {
                'mirror' => $this->mirror($image, $spec, $claimToken),
                'edit' => $this->client->edit($spec, $this->sourceBytes($image, $spec), 'approved-anchor.png', $budget),
                'scene_keyframe' => $spec['provider'] === 'gemini'
                    ? $this->gemini->generate($spec, $budget, $this->manifestBytes($image, $spec))
                    : $this->sendManifest($spec, $this->manifestBytes($image, $spec), $budget),
                'parts_detail_master' => $this->partsDetailMaster($image, $spec, $budget),
                MotoCharacterReferenceService::MASTER => $this->client->generate($spec, $budget),
                'environment_plate' => $this->byProvider($spec, $budget),
                LocationReferencePrompt::OPERATION => $this->locationReference($image, $spec, $budget),
                ModelSheetService::MASTER_OPERATION => $this->modelSheetMaster($spec, $budget),
                'generate' => $this->client->generate($spec, $budget),
                default => throw new RuntimeException(
                    'Unknown render operation: '.$spec['operation'],
                ),
            };

            $result['renders'] = $this->prices->applyTo($spec, $result['renders']);
        } catch (Throwable $e) {
            Log::error('DesignImageDirectRenderer: client nem, nha claim', [
                'image_id' => $imageId,
                'exception' => $e,
            ]);

            $result = [
                'ok' => false,
                'error' => get_class($e).': '.$e->getMessage(),
                'renders' => [],
            ];
        }

        [$done, $recordReason] = $this->queue->recordDirectResult(
            $imageId,
            $claimToken,
            $result['ok'],
            $result['error'],
            $result['renders'],
        );

        if ($done === null) {
            return [$image, $recordReason, null];
        }

        return [$done, $done->status === DesignImageStatus::RENDERED->value ? 'rendered' : 'failed', is_array($result['refusal'] ?? null) ? $result['refusal'] : null];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: ?ImageQuality, 1: ?string}
     */
    private static function openAiQuality(array $spec): array
    {
        $raw = $spec['quality'] ?? null;

        if ($raw === null || $raw === '') {
            return [ImageQuality::HIGH, null];
        }

        $label = is_string($raw) ? $raw : get_debug_type($raw);
        $quality = is_string($raw) ? ImageQuality::tryFrom($raw) : null;

        if ($quality === null) {
            return [null, "Quality {$label} khong hop le — khong gui request."];
        }

        $model = ImageModel::tryFrom((string) ($spec['model'] ?? ''));

        return $model !== null && ! $model->supports($quality)
            ? [null, "Quality {$label} khong dung duoc voi model {$model->value} — khong gui request."]
            : [$quality, null];
    }

    private function partsDetailMaster(VideoDesignImage $image, array $spec, int $budget): array
    {
        app(PartsDetailService::class)->assertRenderSpec($image);
        return $this->sendManifest($spec, $this->manifestBytes($image, $spec), $budget);
    }

    private function budgetSeconds(): int
    {
        return self::leaseSeconds();
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function spec(VideoDesignImage $image, array $spec, string $claimToken): array
    {
        $provider = SpecRouting::provider($spec);
        $pricing = (string) ($spec['pricing'] ?? 'estimated');
        [$quality, $qualityError] = $provider === 'openai' ? self::openAiQuality($spec) : [null, null];
        $unit = $this->unitCost($spec, $pricing, $provider, $quality);

        return [
            'image_id' => $image->id,
            'project_id' => $image->project_id,
            'claim_token' => $claimToken,
            'prompt' => (string) ($spec['prompt'] ?? ''),
            'operation' => SpecRouting::operation($spec),
            // `null` voi `edit`/`mirror`: chung khong tra registry.
            // `GeminiImageClient` doc thang truong nay, khong suy lai.
            'task' => SpecRouting::task($spec),
            'provider' => $provider,
            'model' => (string) ($spec['model'] ?? ''),
            'quality' => $quality?->value,
            'quality_error' => $qualityError,
            'size' => (string) ($spec['size'] ?? ''),
            'variations' => (int) ($spec['variations'] ?? 1),
            'pricing' => $pricing,
            'unit_cost_usd' => $unit,
            // MOI ANH, khong phai ca o: client gan so nay vao tung render item, va
            // queue ghi mot dong so cai cho moi item. Nhan voi variations o day la
            // dem tien hai lan.
            'cost_estimate' => $unit,
            'pricing_version' => (string) ($spec['pricing_version'] ?? ''),
            'pricing_backfilled_at' => (string) ($spec['pricing_backfilled_at'] ?? ''),
            'api_version' => (string) ($spec['api_version'] ?? ''),
            'shape' => (string) ($spec['shape'] ?? ''),
            'aspect_ratio' => (string) ($spec['aspect_ratio'] ?? ''),
            'image_size' => (string) ($spec['image_size'] ?? ''),
            'source_artifact_id' => $spec['source_artifact_id'] ?? null,
            'source_artifact_sha256' => (string) ($spec['source_artifact_sha256'] ?? ''),
            'derivation_version' => (string) ($spec['derivation_version'] ?? ''),
            'render_scene_id' => $spec['render_scene_id'] ?? null,
            'environment_key' => $spec['environment_key'] ?? null,
            'reference_manifest_hash' => (string) ($spec['reference_manifest_hash'] ?? ''),
            'sources' => is_array($spec['sources'] ?? null) ? $spec['sources'] : [],
            'prompt_sha256' => (string) ($spec['prompt_sha256'] ?? ''),
            'reference' => is_array($spec['reference'] ?? null) ? $spec['reference'] : null,
            // Chi master model sheet doc: co anh mau luoi va hash luc mo bo.
            'layout_guide' => ($spec['layout_guide'] ?? false) === true,
            'guide_sha256' => (string) ($spec['guide_sha256'] ?? ''),
        ];
    }


    /**
     * Gia da dong bang luc tao o, khong phai gia hom nay: mot o render thang truoc
     * phai giu nguyen con so no da duoc bao truoc khi bam.
     *
     * @param  array<string, mixed>  $spec
     */
    private function unitCost(array $spec, string $pricing, string $provider, ?ImageQuality $quality): ?float
    {
        if ($pricing === 'unpriced') {
            return null;
        }

        $frozen = $spec['unit_cost_usd'] ?? null;

        if (is_int($frozen) || is_float($frozen)) {
            $frozen = (float) $frozen;

            return $frozen > 0 && is_finite($frozen) ? $frozen : null;
        }

        // Hang OpenAI cu chua co gia dong bang — bang gia theo quality van dung.
        return $provider === 'openai' && $quality !== null ? $quality->estimatedCostUsd() : null;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, error: ?string, renders: list<array<string, mixed>>}
     */
    private function byProvider(array $spec, int $budget): array
    {
        return $spec['provider'] === 'gemini'
            ? $this->gemini->generate($spec, $budget)
            : $this->client->generate($spec, $budget);
    }

    /**
     * @param  array<string, mixed>  $spec  the normalised spec of a Phase 5 plate
     * @return array{ok: bool, error: ?string, renders: list<array<string, mixed>>} a plate of a set rendered plate by plate is generated from its prompt, as before. Under the shared reference (MotoLocationImagePlan) the stored trace decides: a standard is generated from its own prompt and sends no file; a variant sends the bytes of its one source — read from the artifact of this project that still belongs to its candidate, with its SHA-256 compared before anything is sent — together with the fixed instruction followed by the approved prompt. A variant whose source cannot be read is never sent as a text render. Every render then records what was really sent: the role, the plates and each source with the hash and size of the bytes
     */
    private function locationReference(VideoDesignImage $image, array $spec, int $budget): array
    {
        $trace = $spec['reference'];

        if ($trace === null) {
            return $this->byProvider($spec, $budget);
        }

        if (($problem = MotoLocationImagePlan::specProblem($spec)) !== null) {
            throw new RuntimeException($problem);
        }

        $sent = [];

        if ($trace['role'] === MotoLocationImagePlan::VARIANT) {
            $images = $this->manifestBytes($image, $spec);
            $source = $spec['sources'][0];
            $sent = [[
                'position' => 0,
                'candidate_id' => (string) $source['candidate_id'],
                'artifact_id' => (string) $source['artifact_id'],
                'sha256' => hash('sha256', $images[0]['bytes']),
                'bytes' => strlen($images[0]['bytes']),
                'filename' => $images[0]['filename'],
            ]];
            $spec = [
                'prompt' => MotoLocationImagePlan::requestPrompt((string) $trace['instruction'], (string) $spec['prompt']),
                'source_artifact_id' => (string) $source['artifact_id'],
                'source_artifact_sha256' => $sent[0]['sha256'],
            ] + $spec;
            $result = $spec['provider'] === 'gemini'
                ? $this->gemini->generate($spec, $budget, $images)
                : $this->sendManifest($spec, $images, $budget);
        } else {
            $result = $this->byProvider($spec, $budget);
        }

        $record = [
            'reference' => array_diff_key($trace, ['instruction' => true]) + ['prompt_sha256' => $spec['prompt_sha256']],
            'sources' => $sent,
        ];
        $result['renders'] = array_map(static function (array $item) use ($record): array {
            $item['render']['request_json'] = $record + (is_array($item['render']['request_json'] ?? null) ? $item['render']['request_json'] : []);

            return $item;
        }, $result['renders']);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, error: ?string, renders: list<array<string, mixed>>}
     */
    private function modelSheetMaster(array $spec, int $budget): array
    {
        if (($spec['layout_guide'] ?? false) !== true) {
            return $this->client->generate($spec, $budget);
        }

        // Tuy chon thu nghiem: anh mau luoi trong (khong co hinh hoc tau). Tao lai tu config
        // va so hash luc mo bo; bo cuc da doi thi dung, khong gui request.
        $guide = ModelSheetMaster::fromConfig()->guidePng();

        if (! hash_equals((string) ($spec['guide_sha256'] ?? ''), hash('sha256', $guide))) {
            throw new RuntimeException('Ảnh mẫu lưới không còn khớp lúc mở bộ model sheet — không gửi request.');
        }

        return $this->client->edit($spec, $guide, 'model-sheet-layout.png', $budget);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array{bytes: string, filename: string}>  $images  the files of the manifest, unchanged and in its order
     * @return array{ok: bool, error: ?string, renders: list<array<string, mixed>>} one source goes in the field `image`, two to four go together in `image[]`
     */
    private function sendManifest(array $spec, array $images, int $budget): array
    {
        if ($images === [] || count($images) > OpenAiImageClient::MAX_SOURCE_IMAGES) {
            throw new RuntimeException('Scene keyframe manifest is outside the source cap.');
        }

        return count($images) === 1
            ? $this->client->edit($spec, $images[0]['bytes'], $images[0]['filename'], $budget)
            : $this->client->editWithSources($spec, $images, $budget);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<array{bytes: string, filename: string}>
     */
    private function manifestBytes(VideoDesignImage $image, array $spec): array
    {
        $sources = $spec['sources'] ?? [];

        if (! is_array($sources) || ! array_is_list($sources) || $sources === []) {
            throw new RuntimeException('Scene keyframe spec carries no source manifest.');
        }

        $images = [];

        foreach ($sources as $position => $entry) {
            if (! is_array($entry) || ($entry['position'] ?? null) !== $position) {
                throw new RuntimeException('Scene keyframe manifest is out of order.');
            }

            $artifact = VideoArtifact::query()
                ->whereKey($entry['artifact_id'] ?? null)
                ->where('project_id', $image->project_id)
                ->first();

            if ($artifact === null
                || (string) $artifact->design_image_id !== (string) ($entry['candidate_id'] ?? '')) {
                throw new RuntimeException('Scene keyframe source no longer belongs to its candidate.');
            }

            $images[] = [
                'bytes' => $this->verifiedBytes($artifact, [
                    'source_artifact_sha256' => $entry['sha256'] ?? '',
                ]),
                'filename' => 'source_'.str_pad((string) $position, 2, '0', STR_PAD_LEFT)
                    .'.'.$this->sourceExtension($artifact),
            ];
        }

        return $images;
    }

    /**
     * Duoi tep quyet dinh Content-Type cua phan multipart, nen no phai theo mime
     * that cua artifact: Gemini tra JPEG, OpenAI tra PNG.
     */
    private function sourceExtension(VideoArtifact $artifact): string
    {
        $mime = (string) $artifact->mime_type;

        if (! array_key_exists($mime, self::SOURCE_EXTENSIONS)) {
            throw new RuntimeException('Scene keyframe source carries an unsupported mime: '.$mime);
        }

        return self::SOURCE_EXTENSIONS[$mime];
    }

    /** @param array<string, mixed> $spec */
    private function sourceArtifact(VideoDesignImage $image, array $spec): VideoArtifact
    {
        $artifact = VideoArtifact::query()
            ->whereKey($spec['source_artifact_id'] ?? null)
            ->where('project_id', $image->project_id)
            ->first();

        if ($artifact === null) {
            throw new RuntimeException('Reference source artifact does not belong to project.');
        }

        return $artifact;
    }

    /** @param array<string, mixed> $spec */
    private function sourceBytes(VideoDesignImage $image, array $spec): string
    {
        return $this->verifiedBytes($this->sourceArtifact($image, $spec), $spec);
    }

    /** @param array<string, mixed> $spec */
    private function verifiedBytes(VideoArtifact $artifact, array $spec): string
    {
        $bytes = $this->storage
            ->disk((string) $artifact->storage_disk)
            ->get((string) $artifact->storage_path);

        if (! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('Reference source artifact file is missing.');
        }

        $expectedSha = trim((string) ($spec['source_artifact_sha256'] ?? ''));

        if ($expectedSha === '' || ! hash_equals($expectedSha, hash('sha256', $bytes))) {
            throw new RuntimeException('Reference source artifact checksum mismatch.');
        }

        return $bytes;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{ok: bool, error: ?string, renders: list<array<string, mixed>>}
     */
    private function mirror(VideoDesignImage $image, array $spec, string $claimToken): array
    {
        $artifact = $this->sourceArtifact($image, $spec);

        if ($artifact->render_id === null) {
            throw new RuntimeException('Reference source artifact has no render row to trace back to.');
        }

        $sourceRender = VideoRender::query()->whereKey($artifact->render_id)->first();

        if ($sourceRender === null || $sourceRender->status !== 'succeeded') {
            throw new RuntimeException('Reference source render did not succeed.');
        }

        $bytes = $this->verifiedBytes($artifact, $spec);

        @ini_set('memory_limit', (string) config('video.openai_image.memory_limit', '1024M'));
        $startedAt = microtime(true);

        $canvas = @imagecreatefromstring($bytes);

        if ($canvas === false) {
            throw new RuntimeException('Reference source artifact is not a readable image.');
        }

        try {
            imageflip($canvas, IMG_FLIP_HORIZONTAL);

            ob_start();
            imagepng($canvas);
            $flipped = (string) ob_get_clean();
            $width = imagesx($canvas);
            $height = imagesy($canvas);
        } finally {
            imagedestroy($canvas);
        }

        if ($flipped === '') {
            throw new RuntimeException('Mirrored image could not be encoded.');
        }

        $disk = (string) config('video.openai_image.disk');
        $dir = $spec['project_id'].'/'.$spec['image_id'].'/renders/'.$claimToken;
        $path = $dir.'/output_000.png';

        if (! $this->storage->disk($disk)->put($path, $flipped)) {
            throw new RuntimeException('Mirrored image could not be written to disk.');
        }

        $request = [
            'derivation' => 'horizontal_flip',
            'derivation_version' => (string) ($spec['derivation_version'] ?? ''),
            'source_artifact_id' => $artifact->id,
            'source_artifact_sha256' => (string) $artifact->sha256,
        ];

        return [
            'ok' => true,
            'error' => null,
            'renders' => [[
                'idempotency_key' => $claimToken.':0',
                'storage_disk' => $disk,
                'storage_path' => $path,
                'artifact_sha256' => hash('sha256', $flipped),
                'mime_type' => 'image/png',
                'width' => $width,
                'height' => $height,
                'bytes' => strlen($flipped),
                'cost' => 0.0,
                'pricing' => 'free',
                'provider_request_id' => null,
                'provider_usage' => null,
                'render' => [
                    'provider' => 'local',
                    'model' => 'gd',
                    'render_kind' => 'reference_mirror',
                    'sent_prompt' => (string) $spec['prompt'],
                    'source_kind' => 'image',
                    'artifact_dir' => $dir,
                    'provider_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'request_sha256' => hash('sha256', json_encode($request, JSON_THROW_ON_ERROR)),
                    'source_render_id' => $sourceRender->id,
                    'request_json' => $request,
                ],
            ]],
        ];
    }

    /** @return int how long a claimed cell is held: every call the client may send, the longest wait it keeps between them, and the time to store the result */
    public static function leaseSeconds(): int
    {
        return ProviderRateLimit::IMAGE_ATTEMPTS * max(
            (int) config('video.openai_image.timeout', 300),
            (int) config('video.gemini.image_timeout', 300),
        ) + (int) config('video.async.rate_limit.client_wait_seconds') + 60;
    }
}
