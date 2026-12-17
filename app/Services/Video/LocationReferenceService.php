<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\DesignImageStatus;
use App\Models\VideoDesignImage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\Location\LocationRenderOperationService;
use App\Video\Locations\LocationReferencePrompt;
use App\Video\Media\MediaModelRegistry;
use App\Video\Media\SpecRouting;
use App\Video\Moto\MotoLocationGuide;
use App\Video\Moto\MotoLocationImagePlan;
use App\Video\Moto\MotoLocationLayout;
use App\Video\Queue\ProviderRateLimit;
use App\Video\Queue\VideoQueues;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class LocationReferenceService implements QueuedImageService
{
    public const NOT_CHECKED = 'Ô ảnh này chưa được kiểm nguồn cho lượt gửi này — không gửi request.';

    private const STEP = 'location';

    /** @var string a cell the running transaction may send: new, or taken again by a retry */
    private const ACCEPTED = 'accepted';

    private const INVALID_OPERATION = 'Mã thao tác không hợp lệ — tải lại trang.';

    /** @var array<string, array<string, mixed>> the source checkQueued() let a cell through with, by image: the run of the job sends it with that source */
    private array $checked = [];

    public function __construct(
        private readonly LocationSourceService $sources,
        private readonly DesignImageStore $store,
        private readonly DesignImageDirectRenderer $renderer,
        private readonly DesignImageQueue $queue,
        private readonly MediaModelRegistry $registry,
        private readonly LocationRenderOperationService $operations,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoDesignImageRepositoryInterface $images,
    ) {}

    /**
     * @param  array{provider_model?: mixed, quality?: mixed, size?: mixed, aspect_ratio?: mixed, image_size?: mixed, variations?: mixed, guide?: mixed}  $settings  guide asks for the two image trial (MotoLocationGuide)
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string, prompt_sha256: string, source_hash: string, selection_version: int, environment_hash?: ?string}  $shown  what the page showed: the description, its prompt set, the prompt of this image and what its plate is rendered from; a description that is not in use yet, or whose prompts changed, is put in use with exactly these prompts in the same act as the render — both or neither
     * @param  ?array{id: string, name: string}  $requester  who sent the render; a queued render waits on that person's image queue
     * @return array{0: ?VideoDesignImage, 1: string} reason queued when the cell and its job were stored together, rendered when the image is there; the same operation sent again answers what the first one became (LocationRenderOperationService::checkReplay())
     */
    public function render(string $projectId, string $creator, string $requestId, array $settings, string $operationId, array $shown, ?string $reviewerId = null, ?array $requester = null): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, self::INVALID_OPERATION];
        }

        $operationId = Str::lower($operationId);
        $payload = $this->operations->buildRenderPayloadHash($projectId, $requestId, $settings, $shown);
        $replay = $this->operations->checkReplay($projectId, $operationId, $payload);

        if ($replay !== null) {
            return $replay;
        }

        try {
            $prepared = $this->sources->prepareSource($projectId, $shown, $shown['selection_version']);
            $spec = $this->spec($prepared['text'], $requestId, $settings, $operationId);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return [null, $e->getMessage()];
        }

        if ($spec['prompt_sha256'] !== $shown['prompt_sha256']) {
            return [null, "Prompt của {$requestId} trên trang khác prompt sẽ gửi — tải lại trang để xem prompt mới."];
        }

        return $this->accept($projectId, $requestId, $operationId, LocationRenderOperationService::RENDER, $payload, $prepared, function (array $text) use ($projectId, $creator, $requestId, $spec, $shown): array {
            $reference = $this->sources->referenceOf($text, $requestId, null, false);

            if ($reference['problem'] !== null) {
                return [null, $reference['problem']];
            }

            if (! hash_equals(LocationSourceService::sourceHash($reference), $shown['source_hash']) || ($reference['source'] === null ? [] : [$reference['source']]) !== array_slice($spec['sources'], 0, 1)) {
                return [null, LocationSourceService::STANDARD_MOVED];
            }

            [$image, $reason] = $this->store->createLocationReference($projectId, $creator, ['text_approval_id' => (string) $text['selection']['text']['approval_id']] + $spec);

            return $reason === 'created' ? [$image, self::ACCEPTED] : [null, "Không tạo được ô ảnh cho {$requestId} ({$reason}) — tải lại trang."];
        }, $reviewerId, $requester);
    }

    /**
     * @param  string  $requestId  the background the page showed the cell under
     * @param  string  $operationId  a new one for every retry a person sends; the same one sent again never sends the cell twice
     * @param  ?array{id: string, name: string}  $requester  who sent the render; a queued render waits on that person's image queue
     * @return array{0: ?VideoDesignImage, 1: string} a failed or unfinished cell sent again with its own spec, only while its prompt is still the approved one; reason queued when a worker sends it later
     */
    public function retry(string $projectId, string $imageId, string $requestId, string $operationId, ?array $requester = null): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, self::INVALID_OPERATION];
        }

        $operationId = Str::lower($operationId);
        $image = $this->images->findForProjectOfType($projectId, DesignImageStore::LOCATION_REFERENCE_TYPE, $imageId);

        if ($image === null) {
            return [null, 'Không tìm thấy ô ảnh Phase 5 này.'];
        }

        $payload = $this->operations->buildRetryPayloadHash($projectId, $requestId, $image);
        $replay = $this->operations->checkReplay($projectId, $operationId, $payload);

        if ($replay !== null) {
            return $replay;
        }

        if (($image->prompt_spec_json['request_id'] ?? null) !== $requestId) {
            return [null, "Ô ảnh này không thuộc bối cảnh {$requestId} — tải lại trang."];
        }

        try {
            $prepared = $this->prepareCell($image);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return [null, $e->getMessage()];
        }

        return $this->accept($projectId, $requestId, $operationId, LocationRenderOperationService::RETRY, $payload, $prepared, function (array $text) use ($projectId, $imageId): array {
            $image = $this->images->lockForProjectOfType($projectId, DesignImageStore::LOCATION_REFERENCE_TYPE, $imageId);

            if ($image === null || ImageRenderQueue::busy($image) || ! in_array($image->status, DesignImageStatus::enqueueableValues(), true)) {
                return [null, 'Ô ảnh này đang chờ render, đang render hoặc đã có ảnh — không gửi thêm lượt. Tải lại trang để xem trạng thái.'];
            }

            $problem = $this->cellProblem($image, $text, false);

            return $problem === null ? [$image, self::ACCEPTED] : [null, $problem];
        }, $requester['id'] ?? null, $requester);
    }

    /** @return ?string why a queued cell may no longer be sent: its prompt is no longer the approved one of the set in use, or — in a set rendered under the shared reference — the plan no longer gives its plate the role it was made for, or the image in use for the standard plate is no longer the source the cell carries. The job then stops before the provider is called and its operation is written as failed; the source of today is never put into an old cell */
    public function checkQueued(VideoDesignImage $image): ?string
    {
        try {
            $this->checked[(string) $image->id] = $this->prepareCell($image);
        } catch (RuntimeException|InvalidArgumentException $e) {
            $operationId = $this->operations->openOperation($image);

            if ($operationId !== null) {
                $this->operations->recordOperationResult((string) $image->project_id, (string) $image->id, $operationId, LocationRenderOperationService::FAILED);
            }

            return $e->getMessage();
        }

        return null;
    }

    /** @return array{0: ?VideoDesignImage, 1: string, 2: ?array<string, mixed>} what the cell checkQueued() let through became; a cell it did not check is not sent */
    public function sendQueued(VideoDesignImage $image): array
    {
        $imageId = (string) $image->id;
        $prepared = $this->checked[$imageId] ?? null;
        unset($this->checked[$imageId]);

        if ($prepared === null) {
            return [null, self::NOT_CHECKED, null];
        }

        $operationId = $this->operations->openOperation($image);
        $answer = $this->renderer->renderQueued($image, $this->locationClaimCheck($prepared), $this->locationBeforeSendCheck($prepared, $image));
        $status = $operationId === null ? null : $this->queuedOutcome($image, $answer);

        if ($status !== null) {
            $this->operations->recordOperationResult((string) $image->project_id, $imageId, $operationId, $status);
        }

        return $answer;
    }

    /**
     * @param  string  $kind  LocationRenderOperationService::RENDER or RETRY
     * @param  string  $payload  the hash of what the person asked for
     * @param  array{text: array<string, mixed>, state: string, approval: ?array<string, mixed>}  $prepared  LocationSourceService::prepareSource(): everything that takes long was checked on it before the lock
     * @param  \Closure(array<string, mixed>): array{0: ?VideoDesignImage, 1: string}  $cell  the cell to send, made or taken under the project lock from the set as it stands then; reason ACCEPTED, or why there is none
     * @return array{0: ?VideoDesignImage, 1: string} one operation accepted in one transaction — the set put in use when it was not, the cell, the operation and its job or its claim — or nothing of it written at all. Without the queue the cell is claimed in that transaction and sent after it, under that same claim
     */
    private function accept(string $projectId, string $requestId, string $operationId, string $kind, string $payload, array $prepared, \Closure $cell, ?string $actorId, ?array $requester): array
    {
        $open = function () use ($projectId, $operationId, $payload, $prepared, $cell, $actorId): array {
            $project = $this->projects->lockProjectOrNull($projectId);

            if ($project === null) {
                return [null, 'Không tìm thấy dự án.'];
            }

            $replay = $this->operations->checkReplay($projectId, $operationId, $payload);

            if ($replay !== null) {
                return $replay;
            }

            [$text, $reason] = $this->sources->confirmSource($project, $prepared, $operationId, $actorId);

            return $text === null ? [null, $reason] : $cell($text);
        };
        $record = fn (VideoDesignImage $image, string $status) => $this->operations->recordAcceptedOperation($image, $operationId, $kind, $payload, $requestId, $actorId, $status);

        if (VideoQueues::enabled()) {
            return app(ImageRenderQueue::class)->createQueued(self::STEP, $open, static function (VideoDesignImage $image, string $reason) use ($record): ?array {
                if ($reason !== self::ACCEPTED) {
                    return [$image, $reason];
                }

                $record($image, LocationRenderOperationService::PENDING);

                return null;
            }, $requester);
        }

        $claimToken = null;
        DB::beginTransaction();

        try {
            [$image, $reason] = $open();

            if ($reason === self::ACCEPTED) {
                $record($image, LocationRenderOperationService::RENDERING);
                [$image, $claimToken, $reason] = $this->queue->claimForDirectRender((string) $image->id, DesignImageDirectRenderer::leaseSeconds());
                [$image, $reason] = $claimToken === null ? [null, "Không render được ({$reason})."] : [$image, $reason];
            }

            $image === null ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $claimToken === null ? [$image, $reason] : $this->sendClaimed($image, $claimToken, $operationId, $prepared);
    }

    /**
     * @param  VideoDesignImage  $image  the cell this request accepted and holds the claim of
     * @return array{0: ?VideoDesignImage, 1: string}
     */
    private function sendClaimed(VideoDesignImage $image, string $claimToken, string $operationId, array $prepared): array
    {
        [$done, $reason, , $unanswered] = $this->renderer->renderClaimed($image, $claimToken, $this->locationBeforeSendCheck($prepared, $image));

        $this->operations->recordOperationResult((string) $image->project_id, (string) $image->id, $operationId, match (true) {
            $reason === 'rendered' => LocationRenderOperationService::SUCCEEDED,
            $reason === 'failed' && ! $unanswered => LocationRenderOperationService::FAILED,
            default => LocationRenderOperationService::UNKNOWN,
        });

        return match ($reason) {
            'rendered' => [$done, 'rendered'],
            'failed' => [null, 'Render lỗi: '.($done?->render_error ?? 'không rõ')],
            default => [null, "Không render được ({$reason})."],
        };
    }

    /**
     * @param  array{0: ?VideoDesignImage, 1: string, 2: ?array<string, mixed>}  $answer  what the render of the job became
     * @return ?string the outcome of its operation, null while there is none yet: the job waits again for the rate limit of the provider, or it no longer holds the cell — what the cell says then tells it
     */
    private function queuedOutcome(VideoDesignImage $image, array $answer): ?string
    {
        [$done, $reason, $refusal] = $answer;

        if ($reason === 'rendered') {
            return LocationRenderOperationService::SUCCEEDED;
        }

        if ($reason === 'failed') {
            $limit = $refusal === null ? null : ProviderRateLimit::ofImage(SpecRouting::provider((array) $image->prompt_spec_json), $refusal);

            return match (true) {
                ($limit['kind'] ?? null) === ProviderRateLimit::RATE_LIMIT => null,
                is_int($done?->render_queue['unanswered_at'] ?? null) => LocationRenderOperationService::UNKNOWN,
                default => LocationRenderOperationService::FAILED,
            };
        }

        $now = $this->images->findForProjectOfType((string) $image->project_id, DesignImageStore::LOCATION_REFERENCE_TYPE, (string) $image->id);

        return match (true) {
            is_int($now?->render_queue['sent_at'] ?? null) => LocationRenderOperationService::UNKNOWN,
            $now?->status === DesignImageStatus::FAILED->value => LocationRenderOperationService::FAILED,
            default => null,
        };
    }

    /**
     * @return array{text: array<string, mixed>, state: string, approval: null} LocationSourceService::prepareSource() of the set in use, once the cell may be sent from it: the whole check, with the file of its source read and hashed. Asked before every send — on a retry and by the worker before it claims the cell — and never under a lock
     *
     * @throws RuntimeException when the set in use no longer serves or the cell may not be sent from it
     */
    private function prepareCell(VideoDesignImage $image): array
    {
        $prepared = $this->sources->prepareSource((string) $image->project_id);
        $problem = $this->cellProblem($image, $prepared['text'], true);

        return $problem === null ? $prepared : throw new RuntimeException($problem);
    }

    /**
     * @param  array<string, mixed>  $prepared  prepareSource() of the set the cell was checked against
     * @return \Closure(VideoDesignImage, VideoProject): ?string why the cell may not be claimed, asked by claimForDirectRender() with the project and the cell it has locked: the sources changed since the check, another set is in use, or the cell no longer fits it — its background, prompt, identity, model, settings and standard image
     */
    private function locationClaimCheck(array $prepared): \Closure
    {
        return function (VideoDesignImage $image, VideoProject $project) use ($prepared): ?string {
            [$text, $reason] = $this->sources->confirmSource($project, $prepared);

            return $text === null ? $reason : $this->cellProblem($image, $text, false);
        };
    }

    /**
     * @param  array<string, mixed>  $prepared  prepareSource() of the set the cell was checked against
     * @param  VideoDesignImage  $sent  the cell the request was built from
     * @return \Closure(VideoDesignImage, VideoProject): ?string why the request may not go out now, asked by authorizeProviderSend() before every HTTP request with the project and the cell it has locked: short reads only — the sources and the set in use are still those checked, the cell is still the one sent, and the image of its standard plate is still its source
     */
    private function locationBeforeSendCheck(array $prepared, VideoDesignImage $sent): \Closure
    {
        $identity = (string) $sent->prompt_sha256;

        return function (VideoDesignImage $image, VideoProject $project) use ($prepared, $identity): ?string {
            [$text, $reason] = $this->sources->confirmSource($project, $prepared);
            $spec = (array) $image->prompt_spec_json;

            return match (true) {
                $text === null => $reason,
                ! hash_equals($identity, (string) $image->prompt_sha256) || ! $this->store->locationIdentityMatches($image) => self::changedCell((string) ($spec['request_id'] ?? '')),
                default => $this->sources->referenceOf($text, (string) $spec['request_id'], $spec, false)['problem'],
            };
        };
    }

    /**
     * @param  array<string, mixed>  $text  LocationSourceService::approvedText() of the set in use
     * @param  bool  $bytes  the file of the standard image is read and hashed; false under a lock, where it is only looked for
     * @return ?string why the cell may not be sent: it belongs to another set, its prompt is not the approved one any more, what it stores is not what its identity was taken from, under the shared reference it no longer belongs to the image plan with the source it carries (LocationSourceService::referenceOf), its model no longer serves its role with its settings, or its size is not of the shape the set pins
     */
    private function cellProblem(VideoDesignImage $image, array $text, bool $bytes): ?string
    {
        $spec = (array) $image->prompt_spec_json;
        $requestId = (string) ($spec['request_id'] ?? '');

        if (($spec['locations_stage_id'] ?? null) !== (string) $text['stage']->id) {
            return 'Ô ảnh này thuộc một bộ bối cảnh khác bộ đang dùng — không render.';
        }

        $request = $this->sources->request($text, $requestId);

        if ($request === null) {
            return 'Bộ bối cảnh đang dùng không còn bối cảnh của ô này.';
        }

        if ($request['blocked']) {
            return "Bối cảnh {$requestId} còn xung đột kịch bản / thiết kế chưa giải quyết — không render.";
        }

        $approved = (array) ($text['prompts']['images'][$requestId] ?? []);

        if (($spec['prompt_sha256'] ?? null) !== ($approved['sha256'] ?? null)) {
            return "Ô này mang prompt cũ của {$requestId} — không gửi lại ô cũ. Bấm Render Plate ở {$requestId} để dựng với prompt hiện tại; ô cũ vẫn được giữ.";
        }

        $whole = ($spec['project_id'] ?? null) === (string) $image->project_id
            && ($spec['operation'] ?? null) === LocationReferencePrompt::OPERATION
            && ($spec['task'] ?? null) === LocationReferencePrompt::TASK
            && ($spec['environment_key'] ?? null) === $requestId
            && (string) $image->environment_key === $requestId
            && ($spec['locations_content_hash'] ?? null) === (string) $text['evaluation']['content_hash']
            && ($spec['prompt'] ?? null) === ($approved['prompt'] ?? '')
            && $this->store->locationIdentityMatches($image);

        if (! $whole) {
            return self::changedCell($requestId);
        }

        $layout = $text['selection']['text'][MotoLocationLayout::KEY] ?? null;
        $held = $spec[MotoLocationLayout::KEY] ?? null;

        // A set without floor plans pins nothing, and neither does a cell of it.
        if (($layout !== null || $held !== null) && ! MotoLocationLayout::matchesBackgroundPin((array) $held, MotoLocationLayout::pinOf($layout, $requestId) ?? [])) {
            return "Mặt bằng 3D của {$requestId} đã đổi sau khi tạo ô này — không gửi lại ô cũ. Bấm Render Plate ở {$requestId} để dựng theo mặt bằng hiện tại; ô cũ vẫn được giữ.";
        }

        $reference = $this->sources->referenceOf($text, $requestId, $spec, $bytes);

        if ($reference['problem'] !== null) {
            return $reference['problem'];
        }

        try {
            $problem = $reference['mechanism'] === null
                ? $this->modelProblem($spec, MotoLocationImagePlan::STANDARD, $requestId)
                : $this->requestProblem($spec, (string) $reference['role'], $requestId, $reference['role'] === MotoLocationImagePlan::VARIANT ? $this->instruction($text, $reference, $requestId, MotoLocationGuide::used($spec)) : null);

            return $problem ?? $this->settingsProblem($spec, $requestId) ?? self::shapeProblem($text, (array) $this->modelOf($spec), $spec, $requestId);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    private static function changedCell(string $requestId): string
    {
        return "Dữ liệu lưu của ô ảnh này không còn khớp định danh lúc tạo ô — không gửi request. Bấm Render Plate ở {$requestId} để tạo ô mới; ô cũ vẫn được giữ.";
    }

    /**
     * @param  array<string, mixed>  $spec  the stored spec of a cell of a set rendered under the shared reference
     * @param  string  $role  the role the image plan gives its plate now
     * @param  ?string  $instruction  the words of the mechanism for the plate as they are joined now (instruction()); null for a standard
     * @return ?string why the cell may not be sent as it is stored, checked again before every provider call: its trace and its sources no longer say one thing, its model is gone from the registry or no longer declares what the role needs, or the words of the mechanism for its plate changed since the cell was made. The model, the provider and the settings of the cell are never replaced by others
     */
    private function requestProblem(array $spec, string $role, string $requestId, ?string $instruction): ?string
    {
        if (($problem = MotoLocationImagePlan::specProblem($spec) ?? $this->modelProblem($spec, $role, $requestId)) !== null) {
            return $problem;
        }

        return $role === MotoLocationImagePlan::VARIANT && ! hash_equals(CanonicalJson::hashString((string) $instruction), (string) ($spec['reference']['instruction_sha256'] ?? ''))
            ? "Chỉ dẫn cố định của cơ chế ảnh chuẩn đã đổi sau khi tạo ô này — không gửi lại ô cũ. Bấm Render Plate ở {$requestId} để dựng với chỉ dẫn hiện tại; ô cũ vẫn được giữ."
            : null;
    }

    /** @return ?string why the model of the cell cannot render it: it is gone from the registry, or no longer declares what the role needs */
    private function modelProblem(array $spec, string $role, string $requestId): ?string
    {
        $entry = $this->modelOf($spec);

        return match (true) {
            $entry === null => "Model của ô này không còn trong danh sách của Phase 5 — không gửi lại ô cũ. Bấm Render Plate ở {$requestId} để chọn model; ô cũ vẫn được giữ.",
            MotoLocationGuide::used($spec) => MotoLocationGuide::modelProblem(self::guideSettings(), $entry),
            default => MotoLocationImagePlan::modelProblem($entry, $role),
        };
    }

    /** @return ?array<string, mixed> the registry entry of the model the cell stores */
    private function modelOf(array $spec): ?array
    {
        return $this->registry->find(LocationReferencePrompt::TASK, (string) ($spec['provider'] ?? '').':'.(string) ($spec['model'] ?? ''));
    }

    /** @return ?string why the settings the cell stores may not be sent: its model no longer offers one of them, or the stored size is not the one they give */
    private function settingsProblem(array $spec, string $requestId): ?string
    {
        $entry = $this->modelOf($spec);
        $render = $entry === null ? null : self::renderSettings($entry, $spec);

        return $render === null || $render['size'] !== ($spec['size'] ?? null)
            ? "Thiết lập render của ô này không còn hợp lệ với model của nó — không gửi lại ô cũ. Bấm Render Plate ở {$requestId} để chọn thiết lập; ô cũ vẫn được giữ."
            : null;
    }

    /**
     * @param  array<string, mixed>  $text  approvedText() of the set in use
     * @param  array<string, mixed>  $entry  the model, as the registry declares it
     * @param  array<string, mixed>  $render  renderSettings() of it, or the spec of a stored cell
     * @return ?string why the picture would not have the shape of the frame the set pins and a person approved in 3D; null for a set that pins none. Another size is never put in its place here
     */
    private static function shapeProblem(array $text, array $entry, array $render, string $requestId): ?string
    {
        $plate = $text['evaluation']['derived']['frame']['plate'] ?? null;

        if ($plate === null) {
            return null;
        }

        $framed = MediaModelRegistry::framed($entry, $plate);

        return match (true) {
            $framed === null => "{$entry['label']} không có khổ {$plate} của khung nền {$requestId} — chọn model khác.",
            self::renderSettings($framed, $render) === null => "{$requestId} cần ảnh khổ {$plate} đúng khung đã duyệt, khổ {$render['size']} không khớp — tải lại trang rồi bấm Render Plate ở {$requestId}.",
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $entry  the model, as the registry declares it
     * @param  array<string, mixed>  $settings  what the person chose, or the spec of a stored cell
     * @return ?array<string, mixed> the render settings of the spec, null when the model does not offer one of them
     */
    private static function renderSettings(array $entry, array $settings): ?array
    {
        $controls = $entry['controls'];
        $choice = static fn (string $field, string $list): ?string => is_string($settings[$field] ?? null) && in_array($settings[$field], (array) ($controls[$list] ?? []), true) ? $settings[$field] : null;
        $variations = filter_var($settings['variations'] ?? null, FILTER_VALIDATE_INT);

        if ($variations === false || $variations < 1 || $variations > $entry['max_variations']) {
            return null;
        }

        if ($entry['provider'] === 'openai') {
            $size = $choice('size', 'sizes');
            $quality = $choice('quality', 'qualities');

            return $size === null || $quality === null ? null : ['variations' => $variations, 'size' => $size, 'quality' => $quality];
        }

        $aspect = $choice('aspect_ratio', 'aspect_ratios');
        $imageSize = $choice('image_size', 'image_sizes');

        return $aspect === null || $imageSize === null ? null : [
            'variations' => $variations,
            'size' => $aspect.'@'.$imageSize,
            'quality' => null,
            'api_version' => $entry['api_version'],
            'shape' => $entry['shape'],
            'aspect_ratio' => $aspect,
            'image_size' => $imageSize,
            'unit_cost_usd' => $controls['prices'][$imageSize] ?? null,
            'pricing_version' => $entry['pricing_version'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $text  approvedText() of the set in use
     * @param  array<string, mixed>  $reference  LocationSourceService::referenceOf() of a variant plate
     * @param  bool  $guided  the plate is sent in the two image trial, whose words first say what each image is for
     * @return string LocationSourceService::instructions() of that plate
     */
    private function instruction(array $text, array $reference, string $requestId, bool $guided = false): string
    {
        $instruction = LocationSourceService::instructions($text, [$requestId => (string) $reference['standard_plate']])[$requestId];

        return $guided ? MotoLocationGuide::instruction(self::guideSettings(), $instruction) : $instruction;
    }

    /** @return array<string, mixed> */
    private static function guideSettings(): array
    {
        return (array) config('video.moto.locations.shared_reference.guide');
    }

    /**
     * @param  array<string, mixed>  $text
     * @param  array<string, mixed>  $entry  the model the person chose
     * @return array<string, mixed> the still of the camera of the plate, as the second source of the render asked for
     *
     * @throws RuntimeException when the trial may not be used for this plate with this model, or no still was drawn yet: the render is refused, never sent with one image in its place
     */
    private function guide(array $text, string $requestId, string $role, array $entry): array
    {
        if ($role !== MotoLocationImagePlan::VARIANT) {
            throw new RuntimeException("{$requestId} là ảnh chuẩn, dựng từ chữ của chính nó — không gửi kèm ảnh góc máy 3D.");
        }

        $pin = MotoLocationLayout::pinOf($text['selection']['text'][MotoLocationLayout::KEY] ?? null, $requestId);

        if (($problem = MotoLocationGuide::unsupported($requestId, $pin) ?? MotoLocationGuide::modelProblem(self::guideSettings(), $entry)) !== null) {
            throw new RuntimeException($problem);
        }

        return $this->sources->cameraGuide($text, $requestId) ?? throw new RuntimeException("Chưa có ảnh góc máy 3D của {$requestId} theo bản dựng đang dùng — tạo bằng lệnh video:location-guide rồi render lại.");
    }

    /**
     * @param  array<string, mixed>  $text  LocationSourceService::approvedText() of the set the render is made on
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed> the snapshot a render is stored and sent with. A set rendered plate by plate gets the spec it always got. A set rendered under the shared reference (moto-locations-v4) is held plate by plate by its image plan: the role of the plate is read from the plan, never from the request; a standard is generated from its own approved prompt with no source; a variant carries, as its one source, the image in use for the standard plate of its place, and needs a model the registry declares for edit_sources; asked for in the two image trial it carries the still of its camera after it (guide()). The spec then keeps the trace of the request under reference, beside the stage, content hash, approved prompt hash, model, settings and operation id it already keeps. The decision that put the set in use is added where the cell is made, under the project lock
     *
     * @throws RuntimeException when the plate may not be rendered now: every plate of its place is held, its standard has no chosen image or that image cannot be used, the model does not serve the role, or the size is not of the shape the set pins — no other model, provider or way of rendering is taken instead
     */
    private function spec(array $text, string $requestId, array $settings, string $operationId): array
    {
        $request = $this->sources->request($text, $requestId) ?? throw new RuntimeException("Bộ bối cảnh đang dùng không có bối cảnh {$requestId}.");

        if ($request['blocked']) {
            throw new RuntimeException("Bối cảnh {$requestId} còn xung đột kịch bản / thiết kế chưa giải quyết — không render.");
        }

        $approved = $text['prompts']['images'][$requestId] ?? throw new RuntimeException("Chưa có prompt đang dùng cho {$requestId} — tải lại trang rồi bấm Render Plate.");
        $reference = $this->sources->referenceOf($text, $requestId);

        if ($reference['problem'] !== null) {
            throw new RuntimeException($reference['problem']);
        }

        $role = $reference['role'] ?? MotoLocationImagePlan::STANDARD;
        $entry = $this->registry->find(LocationReferencePrompt::TASK, (string) ($settings['provider_model'] ?? '')) ?? throw new RuntimeException('Model ảnh không có trong danh sách của Phase 5.');

        if (($problem = MotoLocationImagePlan::modelProblem($entry, $role)) !== null) {
            throw new RuntimeException($problem);
        }

        $guide = filter_var($settings['guide'] ?? false, FILTER_VALIDATE_BOOL) ? $this->guide($text, $requestId, $role, $entry) : null;
        $render = self::renderSettings($entry, $settings) ?? throw new RuntimeException('Thiết lập render không hợp lệ cho model này.');

        if (($problem = self::shapeProblem($text, $entry, $render, $requestId)) !== null) {
            throw new RuntimeException($problem);
        }

        $pin = MotoLocationLayout::pinOf($text['selection']['text'][MotoLocationLayout::KEY] ?? null, $requestId);

        return [
            'project_id' => (string) $text['stage']->project_id,
            'operation' => LocationReferencePrompt::OPERATION,
            'task' => LocationReferencePrompt::TASK,
            'spec_version' => (string) $text['prompts']['composer'],
            'environment_key' => $requestId,
            'request_id' => $requestId,
            'locations_stage_id' => (string) $text['stage']->id,
            'locations_content_hash' => (string) $text['evaluation']['content_hash'],
            'prompt' => (string) $approved['prompt'],
            'prompt_sha256' => (string) $approved['sha256'],
            'provider' => (string) $entry['provider'],
            'model' => (string) $entry['model'],
            'pricing' => (string) $entry['pricing'],
            'sources' => array_values(array_filter([$reference['source'], $guide])),
            'attempt' => $operationId,
        ] + $render + ($pin === null ? [] : [MotoLocationLayout::KEY => $pin]) + ($reference['mechanism'] === null ? [] : [
            'reference' => $guide === null
                ? MotoLocationImagePlan::trace($reference, $role === MotoLocationImagePlan::VARIANT ? $this->instruction($text, $reference, $requestId) : null, (string) $approved['sha256'])
                : MotoLocationGuide::trace($reference, $this->instruction($text, $reference, $requestId, true), (string) $approved['sha256'], $guide),
        ]);
    }
}
