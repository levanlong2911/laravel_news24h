<?php

declare(strict_types=1);

namespace App\Services\Video\Location;

use App\Enums\DesignImageStatus;
use App\Models\VideoDesignImage;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\DesignImageStore;
use App\Services\Video\ImageRenderQueue;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;

/**
 * The render operations of the Phase 5 images: one entry for every render or retry a person sent, kept in
 * video_design_images.metadata_json of the image it was accepted for. An operation is known by its project and its
 * UUID; it is accepted once, whatever it asks for, and its entry is never taken away or written over by a later one.
 */
final class LocationRenderOperationService
{
    public const KEY = 'location_render_operations';

    public const RENDER = 'render';

    public const RETRY = 'retry';

    public const PENDING = 'pending';

    public const RENDERING = 'rendering';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const UNKNOWN = 'unknown';

    /** @var list<string> the statuses of an operation whose outcome is not written yet */
    private const OPEN = [self::PENDING, self::RENDERING];

    /** @var list<string> */
    private const SETTINGS = ['provider_model', 'quality', 'size', 'aspect_ratio', 'image_size'];

    /** @var list<string> */
    private const SHOWN = ['content_hash', 'prompts_hash', 'prompt_sha256', 'source_hash'];

    public function __construct(
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /** @return ?array{image: VideoDesignImage, entry: ?array<string, mixed>} the image that accepted the operation with its entry; entry null for an image made before the history was kept, which only names the operation in its spec */
    public function findAcceptedOperation(string $projectId, string $operationId): ?array
    {
        $image = $this->images->findLocationImageByOperation($projectId, $operationId);

        return $image === null ? null : ['image' => $image, 'entry' => self::historyOf($image)[$operationId] ?? null];
    }

    /**
     * @param  array<string, mixed>  $settings  the settings the person sent
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string, prompt_sha256: string, source_hash: string, environment_hash?: ?string}  $shown  what the page showed; a set with floor plans also names the group of environments it showed
     * @return string the hash of what the person asked for, read from the request alone: the source of today never enters it, so the same request sent again later has the same hash
     */
    public function buildRenderPayloadHash(string $projectId, string $requestId, array $settings, array $shown): string
    {
        $asked = [];

        foreach (self::SETTINGS as $field) {
            $value = $settings[$field] ?? null;
            $asked[$field] = is_string($value) && $value !== '' ? $value : null;
        }

        $variations = filter_var($settings['variations'] ?? null, FILTER_VALIDATE_INT);

        return CanonicalJson::hash([
            'kind' => self::RENDER,
            'project_id' => $projectId,
            'locations_stage_id' => $shown['stage_id'],
            'request_id' => $requestId,
            'variations' => $variations === false ? null : $variations,
        ] + $asked + array_intersect_key($shown, array_flip(self::SHOWN)) + (($shown['environment_hash'] ?? '') === '' ? [] : ['environment_hash' => $shown['environment_hash']])
            + (filter_var($settings['guide'] ?? false, FILTER_VALIDATE_BOOL) ? ['guide' => true] : []));
    }

    public function buildRetryPayloadHash(string $projectId, string $requestId, VideoDesignImage $image): string
    {
        return CanonicalJson::hash([
            'kind' => self::RETRY,
            'project_id' => $projectId,
            'request_id' => $requestId,
            'image_id' => (string) $image->id,
            'original_image_identity' => (string) $image->prompt_sha256,
        ]);
    }

    /** @return ?array{0: ?VideoDesignImage, 1: string} the answer to an operation sent again: the result the first one has now — queued, rendering, already_exists, or why it gave none — or why it is refused when it asks for something else; null while the operation was never accepted. Nothing is sent or written */
    public function checkReplay(string $projectId, string $operationId, string $payloadHash): ?array
    {
        $accepted = $this->findAcceptedOperation($projectId, $operationId);

        if ($accepted === null) {
            return null;
        }

        ['image' => $image, 'entry' => $entry] = $accepted;

        if ($entry === null) {
            return [null, 'Mã thao tác này đã dùng cho một lượt render cũ không còn đủ dữ liệu để đối chiếu — không gửi lại, tải lại trang.'];
        }

        if (! hash_equals((string) ($entry['payload_sha256'] ?? ''), $payloadHash)) {
            return [null, 'Mã thao tác này đã dùng cho một yêu cầu render khác — không gửi lại, tải lại trang.'];
        }

        return match (self::statusOf($image, $entry)) {
            self::PENDING => [$image, 'queued'],
            self::RENDERING => [$image, 'rendering'],
            self::SUCCEEDED => [$image, 'already_exists'],
            self::UNKNOWN => [null, 'Lượt render này đã gửi nhưng chưa rõ kết quả, nhà cung cấp có thể đã tính tiền — không gửi lại. Tải lại trang; muốn render lại phải bấm một lượt mới.'],
            default => [null, 'Lượt render này đã thất bại — không gửi lại. Tải lại trang; muốn render lại phải bấm một lượt mới.'.(self::isLatest($image, $entry) && (string) $image->render_error !== '' ? ' Lỗi: '.$image->render_error : '')],
        };
    }

    /**
     * @param  VideoDesignImage  $image  the image the operation renders, held by the transaction that accepts the operation
     * @param  string  $kind  RENDER or RETRY
     * @param  string  $status  PENDING while a job waits for it, RENDERING when the request that accepted it sends it itself
     * @return void the operation is written beside the ones the image already had; those whose outcome is known by now get it, before the new render takes over the queue state it is read from
     */
    public function recordAcceptedOperation(VideoDesignImage $image, string $operationId, string $kind, string $payloadHash, string $requestId, ?string $acceptedBy, string $status): void
    {
        $history = array_map(static fn (array $entry): array => ['status' => self::statusOf($image, $entry)] + $entry, self::historyOf($image));
        $history[$operationId] = [
            'kind' => $kind,
            'payload_sha256' => $payloadHash,
            'request_id' => $requestId,
            'accepted_at' => now()->toIso8601String(),
            'accepted_by' => $acceptedBy,
            'status' => $status,
        ];

        $this->images->saveLockedMetadata($image, [self::KEY => $history] + (array) $image->metadata_json);
    }

    /** @return ?string the operation of the image whose outcome is not written yet: the one its job, or the claim it is rendered under, was given to; null for a cell queued before the history was kept */
    public function openOperation(VideoDesignImage $image): ?string
    {
        $open = array_keys(array_filter(self::historyOf($image), static fn (array $entry): bool => in_array($entry['status'] ?? null, self::OPEN, true)));

        return $open === [] ? null : (string) $open[count($open) - 1];
    }

    /** @return void the outcome of that one operation, written by the process that sent it; the other operations of the image keep theirs */
    public function recordOperationResult(string $projectId, string $imageId, string $operationId, string $status): void
    {
        DB::transaction(function () use ($projectId, $imageId, $operationId, $status): void {
            $this->projects->lockProject($projectId);
            $image = $this->images->lockForProjectOfType($projectId, DesignImageStore::LOCATION_REFERENCE_TYPE, $imageId);
            $history = $image === null ? [] : self::historyOf($image);

            if (isset($history[$operationId])) {
                $history[$operationId] = ['status' => $status] + $history[$operationId];
                $this->images->saveLockedMetadata($image, [self::KEY => $history] + (array) $image->metadata_json);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return string the status written for the operation or, while its outcome is not written, what the image says of it now. A render that was sent and never answered, and one whose process stopped before it could write the answer, are unknown: the provider may have billed them
     */
    private static function statusOf(VideoDesignImage $image, array $entry): string
    {
        $status = (string) ($entry['status'] ?? self::UNKNOWN);

        if (! in_array($status, self::OPEN, true)) {
            return $status;
        }

        $queue = (array) ($image->render_queue ?? []);
        $sent = is_int($queue['sent_at'] ?? null);

        return match (true) {
            ImageRenderQueue::busy($image) => ($queue['state'] ?? null) === ImageRenderQueue::WAITING ? self::PENDING : self::RENDERING,
            in_array($image->status, DesignImageStatus::leasedValues(), true) => $image->lease_expires_at?->isFuture() === true ? self::RENDERING : self::UNKNOWN,
            in_array($image->status, [DesignImageStatus::RENDERED->value, DesignImageStatus::APPROVED->value, DesignImageStatus::SUPERSEDED->value], true) => self::SUCCEEDED,
            $status === self::RENDERING => self::UNKNOWN,
            $sent && (is_int($queue['unanswered_at'] ?? null) || ($queue['state'] ?? null) !== 'done') => self::UNKNOWN,
            default => self::FAILED,
        };
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return bool whether no operation was accepted for the image after this one, so the error the image shows is still its own
     */
    private static function isLatest(VideoDesignImage $image, array $entry): bool
    {
        return max(array_map(static fn (array $row): string => (string) ($row['accepted_at'] ?? ''), self::historyOf($image))) === (string) ($entry['accepted_at'] ?? '');
    }

    /** @return array<string, array<string, mixed>> */
    private static function historyOf(VideoDesignImage $image): array
    {
        return array_filter((array) ($image->metadata_json[self::KEY] ?? []), 'is_array');
    }
}
