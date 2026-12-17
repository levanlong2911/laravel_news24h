<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Enums\DesignImageStatus;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoDesignImageRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\DesignImageStore;
use Illuminate\Support\Collection;

final class AnchorVideoDesignImageRepository extends VideoDesignImageRepository
{
    use ReadsAnchorContext;

    private const AREA = 'images';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findForProject(string $projectId, ?string $imageId): ?VideoDesignImage
    {
        $image = $this->covers($projectId) && $imageId !== null ? $this->anchor->modelSheetImages()->get($imageId) : null;

        return $image === null ? $this->fallback(__FUNCTION__, (string) $imageId, func_get_args()) : self::copyModel($image);
    }

    public function findForProjectOfType(string $projectId, string $imageType, ?string $imageId): ?VideoDesignImage
    {
        if ($imageId === null) {
            return null;
        }

        $image = $this->covers($projectId) && $imageType === DesignImageStore::MODEL_SHEET_MASTER_TYPE ? $this->anchor->modelSheetImages()->get($imageId) : null;

        return $image === null ? $this->fallback(__FUNCTION__, $imageId, func_get_args()) : self::copyModel($image);
    }

    public function findApprovedModelSheetMasters(string $projectId, string $designStageId): Collection
    {
        if (! $this->covers($projectId)) {
            return $this->fallback(__FUNCTION__, $designStageId, func_get_args());
        }

        return $this->anchor->modelSheetImages()
            ->filter(static fn (VideoDesignImage $image): bool => $image->status === DesignImageStatus::APPROVED->value
                && (((array) $image->prompt_spec_json)['design_stage_id'] ?? null) === $designStageId)
            ->sortByDesc(static fn (VideoDesignImage $image): string => (string) $image->getRawOriginal('approved_at'))
            ->map(static fn (VideoDesignImage $image): VideoDesignImage => self::copyModel($image))
            ->values();
    }

    public function findApprovedSelectedModelSheetMasters(string $projectId, string $designStageId): Collection
    {
        if (! $this->covers($projectId)) {
            return $this->fallback(__FUNCTION__, $designStageId, func_get_args());
        }

        return $this->anchor->modelSheetImages()
            ->filter(static fn (VideoDesignImage $image): bool => $image->status === DesignImageStatus::APPROVED->value
                && $image->selected_artifact_id !== null
                && (((array) $image->prompt_spec_json)['design_stage_id'] ?? null) === $designStageId)
            ->map(static fn (VideoDesignImage $image): VideoDesignImage => self::copyModel($image))
            ->values();
    }

    public function findModelSheetMastersOfSet(string $projectId, string $setId): Collection
    {
        if (! $this->ownsProject($projectId) || ! $this->anchor->coversMastersOf($setId)) {
            return $this->fallback(__FUNCTION__, $setId, func_get_args());
        }

        return $this->anchor->modelSheetImages()
            ->filter(static fn (VideoDesignImage $image): bool => (((array) $image->prompt_spec_json)['model_sheet_set_id'] ?? null) === $setId)
            ->map(fn (VideoDesignImage $image): VideoDesignImage => self::copyModel($image)->setRelation('artifacts', (new VideoArtifact)->newCollection(
                $this->anchor->artifactsByImage((string) $image->id)->map(static fn (VideoArtifact $artifact): VideoArtifact => self::copyModel($artifact))->all(),
            )))
            ->values();
    }

    public function findPlateImagesByIds(string $projectId, array|Collection $imageIds): Collection
    {
        $ids = self::normalizeIds($imageIds);

        if (! $this->ownsProject($projectId) || array_filter($ids, fn (string $id): bool => ! $this->anchor->hasImage($id)) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return collect($ids)->map(fn (string $id): VideoDesignImage => self::copyModel($this->anchor->locationImages()->get($id) ?? $this->anchor->modelSheetImages()->get($id)));
    }

    public function findLocationImagesForStages(string $projectId, array $stageIds): Collection
    {
        $loaded = $this->ownsProject($projectId) ? array_map(fn (string $id): ?Collection => $this->anchor->locationImagesByStage($id), array_values(array_unique($stageIds))) : [null];

        if (in_array(null, $loaded, true)) {
            return $this->fallback(__FUNCTION__, implode(',', $stageIds), func_get_args());
        }

        return collect($loaded)
            ->flatMap(static fn (Collection $images): Collection => $images)
            ->sortBy([
                static fn (VideoDesignImage $a, VideoDesignImage $b): int => $a->getRawOriginal('created_at') <=> $b->getRawOriginal('created_at'),
                static fn (VideoDesignImage $a, VideoDesignImage $b): int => (string) $a->id <=> (string) $b->id,
            ])
            ->map(static fn (VideoDesignImage $image): VideoDesignImage => self::copyModel($image))
            ->values();
    }

    private function covers(string $projectId): bool
    {
        return $this->anchor->mediaLoaded() && $this->ownsProject($projectId);
    }
}
