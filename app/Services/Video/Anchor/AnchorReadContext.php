<?php

declare(strict_types=1);

namespace App\Services\Video\Anchor;

use App\Enums\PlanningStageName;
use App\Models\AiPhase;
use App\Models\AiJsonSchema;
use App\Models\VideoArtifact;
use App\Models\VideoCostEntry;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Models\VideoReviewDecision;
use Illuminate\Support\Collection;

final class AnchorReadContext
{
    public const STAGES = [
        PlanningStageName::INSPIRATION,
        PlanningStageName::DESIGN_DNA,
        PlanningStageName::YACHT_DESIGN,
        PlanningStageName::MODEL_SHEET,
        PlanningStageName::MODEL_SHEET_PROMPT,
        PlanningStageName::MODEL_SHEET_PROMPT_APPROVAL,
        PlanningStageName::MODEL_SHEET_REVIEW,
        PlanningStageName::SCRIPT_IDEAS,
        PlanningStageName::SCRIPT,
    ];

    /** @var list<string> */
    private array $misses = [];

    /**
     * @param  Collection<string, VideoPlanningStage>  $stageSummaries
     * @param  Collection<string, VideoPlanningStage>  $stageDetails
     * @param  Collection<string, ?string>  $snapshots
     * @param  Collection<string, VideoPlanningStage>  $historyStages
     * @param  Collection<string, AiPhase>  $phases
     * @param  Collection<string, Collection<int, AiPhase>>  $phaseRevisions
     * @param  Collection<string, Collection<int, \App\Models\AiPhaseSchema>>  $schemaLinks
     * @param  Collection<string, AiJsonSchema>  $schemas
     * @param  Collection<string, VideoDesignImage>  $modelSheetImages
     * @param  Collection<string, VideoDesignImage>  $locationImages
     * @param  Collection<string, VideoArtifact>  $artifacts
     * @param  Collection<string, Collection<int, VideoArtifact>>  $crops
     * @param  Collection<string, VideoCostEntry>  $costs
     * @param  Collection<string, Collection<int, VideoReviewDecision>>  $reviews
     * @param  list<string>  $masterSetIds
     * @param  list<string>  $locationStageIds
     * @param  list<PlanningStageName>  $stageKinds
     */
    public function __construct(
        private readonly VideoProject $project,
        private readonly Collection $stageSummaries,
        private readonly Collection $stageDetails,
        private readonly Collection $snapshots,
        private readonly Collection $historyStages,
        private readonly Collection $phases,
        private readonly Collection $phaseRevisions,
        private readonly Collection $schemaLinks,
        private readonly Collection $schemas,
        private readonly Collection $modelSheetImages,
        private readonly Collection $locationImages,
        private readonly Collection $artifacts,
        private readonly Collection $crops,
        private readonly Collection $costs,
        private readonly Collection $reviews,
        private readonly bool $mediaLoaded,
        private readonly array $masterSetIds,
        private readonly array $locationStageIds,
        private readonly array $stageKinds,
    ) {}

    public function project(): VideoProject
    {
        return $this->project;
    }

    public function projectId(): string
    {
        return (string) $this->project->id;
    }

    public function ownsProject(?string $projectId): bool
    {
        return $projectId !== null && $projectId === $this->projectId();
    }

    public function coversStages(PlanningStageName $stage): bool
    {
        return in_array($stage, $this->stageKinds, true);
    }

    /** @return Collection<string, VideoPlanningStage> */
    public function stageSummaries(): Collection
    {
        return $this->stageSummaries;
    }

    public function stageSummary(?string $stageId): ?VideoPlanningStage
    {
        return $stageId === null ? null : $this->stageSummaries->get($stageId);
    }

    public function stageDetail(?string $stageId): ?VideoPlanningStage
    {
        return $stageId === null ? null : $this->stageDetails->get($stageId);
    }

    public function hasSnapshot(?string $stageId): bool
    {
        return $stageId !== null && $this->snapshots->has($stageId);
    }

    public function snapshot(string $stageId): ?string
    {
        return $this->snapshots->get($stageId);
    }

    public function historyStage(string $stageId): ?VideoPlanningStage
    {
        return $this->historyStages->get($stageId);
    }

    public function phase(?string $phaseId): ?AiPhase
    {
        return $phaseId === null ? null : $this->phases->get($phaseId);
    }

    /** @return ?Collection<int, AiPhase> */
    public function phaseRevisions(string $categoryId, string $workflow, string $code): ?Collection
    {
        return $this->phaseRevisions->get(self::phaseKey($categoryId, $workflow, $code));
    }

    /** @return ?Collection<int, \App\Models\AiPhaseSchema> */
    public function schemaLinksOf(string $phaseId): ?Collection
    {
        return $this->schemaLinks->get($phaseId);
    }

    public function schema(string $schemaId): ?AiJsonSchema
    {
        return $this->schemas->get($schemaId);
    }

    public function mediaLoaded(): bool
    {
        return $this->mediaLoaded;
    }

    public function coversMastersOf(?string $setId): bool
    {
        return $this->mediaLoaded && $setId !== null && in_array($setId, $this->masterSetIds, true);
    }

    /** @return Collection<string, VideoDesignImage> */
    public function modelSheetImages(): Collection
    {
        return $this->modelSheetImages;
    }

    /** @return Collection<string, VideoDesignImage> */
    public function locationImages(): Collection
    {
        return $this->locationImages;
    }

    /** @return ?Collection<string, VideoDesignImage> */
    public function locationImagesByStage(string $stageId): ?Collection
    {
        return in_array($stageId, $this->locationStageIds, true)
            ? $this->locationImages->filter(static fn (VideoDesignImage $image): bool => (((array) $image->prompt_spec_json)['locations_stage_id'] ?? null) === $stageId)
            : null;
    }

    public function hasImage(string $imageId): bool
    {
        return $this->modelSheetImages->has($imageId) || $this->locationImages->has($imageId);
    }

    /** @return Collection<string, VideoArtifact> */
    public function artifacts(): Collection
    {
        return $this->artifacts;
    }

    /** @return ?Collection<int, VideoArtifact> */
    public function artifactsByImage(string $imageId): ?Collection
    {
        return $this->hasImage($imageId)
            ? $this->artifacts->filter(static fn (VideoArtifact $artifact): bool => (string) $artifact->design_image_id === $imageId)->values()
            : null;
    }

    /** @return ?Collection<int, VideoArtifact> */
    public function cropsOf(string $masterArtifactId): ?Collection
    {
        return $this->crops->get($masterArtifactId);
    }

    public function costsByImage(string $imageId): ?VideoCostEntry
    {
        return $this->costs->get($imageId);
    }

    /** @return ?Collection<int, VideoReviewDecision> */
    public function reviewsOf(string $entityType, string $entityId): ?Collection
    {
        return $this->reviews->get($entityType.'|'.$entityId);
    }

    public function missed(string $what): void
    {
        $this->misses[] = $what;
    }

    /** @return list<string> */
    public function misses(): array
    {
        return $this->misses;
    }

    public static function phaseKey(string $categoryId, string $workflow, string $code): string
    {
        return $categoryId.'|'.$workflow.'|'.$code;
    }
}
