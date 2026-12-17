<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\VideoArtifact;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoArtifactRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\DesignImageStore;
use Illuminate\Support\Collection;

final class AnchorVideoArtifactRepository extends VideoArtifactRepository
{
    use ReadsAnchorContext;

    private const AREA = 'artifacts';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findOwnedArtifact(string $projectId, ?string $artifactId): ?VideoArtifact
    {
        $artifact = $this->ownsProject($projectId) && $artifactId !== null ? $this->anchor->artifacts()->get($artifactId) : null;

        return $artifact === null ? $this->fallback(__FUNCTION__, (string) $artifactId, func_get_args()) : self::copyModel($artifact);
    }

    public function findOwnedArtifactsByIds(string $projectId, array|Collection $artifactIds): Collection
    {
        $ids = self::normalizeIds($artifactIds);

        if (! $this->ownsProject($projectId) || array_filter($ids, fn (string $id): bool => ! $this->anchor->artifacts()->has($id)) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return collect($ids)->map(fn (string $id): VideoArtifact => self::copyModel($this->anchor->artifacts()->get($id)))->values();
    }

    public function findFirstArtifactOfImage(string $designImageId): ?VideoArtifact
    {
        $artifacts = $this->anchor->artifactsByImage($designImageId);

        if ($artifacts === null) {
            return $this->fallback(__FUNCTION__, $designImageId, func_get_args());
        }

        $artifact = $artifacts->first();

        return $artifact === null ? null : self::copyModel($artifact);
    }

    public function findArtifactsByImageIds(string $projectId, array $imageIds): Collection
    {
        if (! $this->ownsProject($projectId) || array_filter($imageIds, fn (string $id): bool => ! $this->anchor->hasImage($id)) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $imageIds), func_get_args());
        }

        return $this->anchor->artifacts()
            ->filter(static fn (VideoArtifact $artifact): bool => in_array((string) $artifact->design_image_id, $imageIds, true))
            ->map(static fn (VideoArtifact $artifact): VideoArtifact => self::copyModel($artifact))
            ->values();
    }

    public function findSheetCropsByMasterIds(string $projectId, array $masterArtifactIds, string $role): Collection
    {
        if (! $this->covers($projectId) || $role !== DesignImageStore::MODEL_SHEET_CROP_ROLE
            || array_filter($masterArtifactIds, fn (string $id): bool => $this->anchor->cropsOf($id) === null) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $masterArtifactIds), func_get_args());
        }

        return collect(array_values(array_unique($masterArtifactIds)))
            ->flatMap(fn (string $id): Collection => $this->anchor->cropsOf($id))
            ->map(static fn (VideoArtifact $crop): VideoArtifact => self::copyModel($crop))
            ->values();
    }

    private function covers(string $projectId): bool
    {
        return $this->anchor->mediaLoaded() && $this->ownsProject($projectId);
    }
}
