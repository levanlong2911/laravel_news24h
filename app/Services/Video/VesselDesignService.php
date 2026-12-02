<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Video\Screenplay\VesselDesign;
use Illuminate\Support\Facades\DB;

final class VesselDesignService
{
    public const REFERENCE_SELECTION_KEY = 'design_reference_selection';

    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly VideoArtifactRepositoryInterface $artifacts,
    ) {}

    public function currentStage(string $projectId): ?VideoPlanningStage
    {
        $selected = $this->projects->findProject($projectId)?->metadata_json[VesselDesign::SELECTION_KEY]['stage_id'] ?? null;

        return $this->stages->findSucceededStagesOfKindWithSnapshot($projectId, PlanningStageName::VESSEL_DESIGN)
            ->first(static fn (VideoPlanningStage $stage): bool => VesselDesign::isDesign($stage->output_json)
                && (! self::isCorrection($stage) || (string) $stage->id === $selected));
    }

    public static function isCorrection(VideoPlanningStage $stage): bool
    {
        return is_string($stage->input_json[VesselDesign::CORRECTION_INPUT_KEY] ?? null);
    }

    public function stageById(string $projectId, ?string $stageId): ?VideoPlanningStage
    {
        if ($stageId === null || $stageId === '') {
            return null;
        }

        $stage = $this->stages->findSucceededStageOfKindWithSnapshot($projectId, $stageId, PlanningStageName::VESSEL_DESIGN);

        return VesselDesign::isDesign($stage?->output_json)
            ? $stage
            : null;
    }

    /**
     * @param  mixed  $source  the `source_design` block a downstream stage recorded
     */
    public function verifiedSource(string $projectId, mixed $source): ?VideoPlanningStage
    {
        if (! is_array($source)) {
            return null;
        }

        $stage = $this->stageById($projectId, is_string($source['stage_id'] ?? null) ? $source['stage_id'] : null);

        return $stage !== null && hash_equals((string) ($source['content_hash'] ?? ''), VesselDesign::contentHash((array) $stage->output_json))
            ? $stage
            : null;
    }

    /** @return array<string, mixed> */
    public function vessel(VideoPlanningStage $stage): array
    {
        return VesselDesign::vesselRow((array) $stage->output_json) + [
            'design_stage_id' => (string) $stage->id,
            'design_content_hash' => VesselDesign::contentHash((array) $stage->output_json),
        ];
    }

    /** @return array<string, mixed> */
    public function anchorExtract(VideoPlanningStage $stage): array
    {
        $snapshot = PlanningStageStore::metadataOf($stage->input_json)[ScreenplayExpansionService::PROFILE_SNAPSHOT_KEY] ?? null;
        $policy = is_array($snapshot) && is_array($snapshot['prompt_compilation_policy'] ?? null)
            ? $snapshot['prompt_compilation_policy']
            : null;

        return VesselDesign::anchorDesign((array) $stage->output_json, $policy);
    }

    /** @return array<string, mixed> */
    public function anchorPromptSource(VideoPlanningStage $stage): array
    {
        return VesselDesign::anchorPromptSource((array) $stage->output_json, $this->anchorExtract($stage));
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  bool  $extractBlockers  also refuse a design the compiled anchor extract cannot use; false for a prompt written from the whole design
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    public function stageForSpec(string $projectId, array $spec, bool $extractBlockers = true): array
    {
        $current = $this->currentStage($projectId);
        $stageId = $spec['design_stage_id'] ?? null;

        if ($current === null || ! is_string($stageId) || $stageId !== (string) $current->id) {
            return [null, 'anchor_prompt_other_design'];
        }

        if (! hash_equals(VesselDesign::contentHash((array) $current->output_json), (string) ($spec['design_content_hash'] ?? ''))) {
            return [null, 'anchor_prompt_other_design'];
        }

        $blockers = $extractBlockers
            ? VesselDesign::anchorBlockers((array) $current->output_json)
            : CharacterAnchorPromptService::geometryBlockers((array) $current->output_json);

        return $blockers === [] ? [$current, 'ok'] : [null, $blockers[0]];
    }

    /** @return array<string, mixed>|null */
    public function anchorSelection(?VideoProject $project): ?array
    {
        $selection = $project?->metadata_json['design_anchor_selection']
            ?? $project?->metadata_json[VesselDesign::LOCK_KEY] ?? null;

        if (! is_array($selection) || $project === null) {
            return null;
        }

        // Legacy approvals remain usable only for their exact design revision.
        return ($selection['design_stage_id'] ?? null) === $this->currentStage((string) $project->id)?->id
            ? $selection : null;
    }

    /**
     * @param  array<string, mixed>  $anchorLock
     * @return list<array{view: string, image_id: string, artifact_id: string, artifact_sha256: string}>
     */
    public function approvedReferences(string $projectId, array $anchorLock): array
    {
        $references = [];
        $images = VideoDesignImage::query()
            ->where('project_id', $projectId)
            ->where('image_type', DesignImageStore::REFERENCE_TYPE)
            ->where('status', \App\Enums\DesignImageStatus::APPROVED->value)
            ->whereNotNull('selected_artifact_id')
            ->with('artifact')
            ->orderBy('approved_at')
            ->get();

        foreach ($images as $image) {
            $spec = is_array($image->prompt_spec_json) ? $image->prompt_spec_json : [];
            $artifact = $image->artifact;

            if (($spec['reference_mode'] ?? null) === \App\Video\Reference\ReferenceSheet::MODE
                || ($spec['source_artifact_id'] ?? null) !== ($anchorLock['artifact_id'] ?? null)
                || ($spec['source_artifact_sha256'] ?? null) !== ($anchorLock['artifact_sha256'] ?? null)
                || $artifact === null || ! is_string($artifact->sha256) || $artifact->sha256 === '') {
                continue;
            }

            $references[] = [
                'view' => (string) ($spec['view_key'] ?? ''),
                'image_id' => (string) $image->id,
                'artifact_id' => (string) $artifact->id,
                'artifact_sha256' => (string) $artifact->sha256,
            ];
        }

        return $references;
    }

    /** @return array{0: bool, 1: string} */
    public function lockReferences(string $projectId, ?string $adminId): array
    {
        return DB::transaction(function () use ($projectId, $adminId): array {
            $project = VideoProject::query()->whereKey($projectId)->lockForUpdate()->first();

            if ($project === null) {
                return [false, 'project_not_found'];
            }

            if (! VesselDesign::isDesignFirst($project)) {
                return [false, 'workflow_not_design_first'];
            }

            $anchor = $this->anchorSelection($project);

            if ($anchor === null) {
                return [false, 'design_anchor_not_approved'];
            }

            $references = $this->approvedReferences($projectId, $anchor);

            if ($references === []) {
                return [false, 'design_references_none_approved'];
            }

            $metadata = $project->metadata_json ?? [];
            $metadata[self::REFERENCE_SELECTION_KEY] = [
                'design_stage_id' => (string) $anchor['design_stage_id'],
                'design_content_hash' => (string) $anchor['design_content_hash'],
                'anchor_image_id' => (string) $anchor['image_id'],
                'anchor_artifact_id' => (string) $anchor['artifact_id'],
                'anchor_artifact_sha256' => (string) $anchor['artifact_sha256'],
                'references' => $references,
                'approved_by' => $adminId,
                'approved_at' => now()->toIso8601String(),
            ];
            $project->metadata_json = $metadata;
            $project->save();

            return [true, 'design_references_locked'];
        });
    }

    /** @return array<string, mixed>|null */
    public function referenceSelection(?VideoProject $project): ?array
    {
        $lock = $project?->metadata_json[self::REFERENCE_SELECTION_KEY] ?? null;
        $anchor = $this->anchorSelection($project);

        if (! is_array($lock) || $anchor === null || ! is_array($lock['references'] ?? null) || $lock['references'] === []) {
            return null;
        }

        foreach (['design_stage_id' => 'design_stage_id', 'design_content_hash' => 'design_content_hash', 'anchor_image_id' => 'image_id',
            'anchor_artifact_id' => 'artifact_id', 'anchor_artifact_sha256' => 'artifact_sha256'] as $own => $anchored) {
            if (($lock[$own] ?? null) !== ($anchor[$anchored] ?? null)) {
                return null;
            }
        }

        foreach ($lock['references'] as $reference) {
            $approved = VideoDesignImage::query()
                ->whereKey((string) ($reference['image_id'] ?? ''))
                ->where('project_id', (string) $project->id)
                ->where('status', \App\Enums\DesignImageStatus::APPROVED->value)
                ->where('selected_artifact_id', (string) ($reference['artifact_id'] ?? ''))
                ->exists();
            $kept = ! $approved ? null : VideoArtifact::query()
                ->whereKey((string) ($reference['artifact_id'] ?? ''))
                ->where('design_image_id', (string) ($reference['image_id'] ?? ''))
                ->where('project_id', (string) $project->id)
                ->value('sha256');

            if (! is_string($kept) || ! hash_equals((string) ($reference['artifact_sha256'] ?? ''), $kept)) {
                return null;
            }
        }

        return $lock;
    }

    /** @param array<string, mixed> $lock */
    public function anchorBySource(string $projectId, array $lock): ?VideoDesignImage
    {
        $image = $this->images->findForProjectOfType($projectId, DesignImageStore::ANCHOR_TYPE, (string) ($lock['image_id'] ?? ''));
        $artifact = $image === null ? null : $this->artifacts->findArtifactOfImage((string) ($lock['artifact_id'] ?? ''), $image->id);

        if ($artifact === null || ! hash_equals((string) ($lock['artifact_sha256'] ?? ''), (string) $artifact->sha256)) {
            return null;
        }

        $image->selected_artifact_id = $artifact->id;
        $image->syncOriginalAttribute('selected_artifact_id');
        $image->setRelation('artifact', $artifact);

        return $image;
    }

    /**
     * @param  array<string, mixed>  $locked  the anchor a screenplay was written against
     * @param  array<string, mixed>  $sourceDesign  the design that screenplay was written from
     * @return VideoDesignImage|null the anchor approved since for the very same design, when it superseded the locked one intact; null otherwise
     */
    public function replacementAnchor(VideoProject $project, array $locked, array $sourceDesign): ?VideoDesignImage
    {
        $projectId = (string) $project->id;
        $previous = $this->anchorBySource($projectId, $locked);
        $current = $this->anchorSelection($project);

        if ($previous === null || $previous->status !== \App\Enums\DesignImageStatus::SUPERSEDED->value || $current === null
            || (string) ($current['image_id'] ?? '') === (string) $previous->id
            || ! is_string($locked['subject_key'] ?? null) || ($current['subject_key'] ?? null) !== $locked['subject_key']
            || (string) ($current['design_stage_id'] ?? '') !== (string) ($sourceDesign['stage_id'] ?? '')
            || ! hash_equals((string) ($sourceDesign['content_hash'] ?? ''), (string) ($current['design_content_hash'] ?? ''))
            || $this->verifiedSource($projectId, $sourceDesign) === null) {
            return null;
        }

        $image = $this->anchorBySource($projectId, $current);
        $selected = $image === null ? null : $this->images->findSelectedArtifactId($image->id);

        return $image !== null
            && $image->status === \App\Enums\DesignImageStatus::APPROVED->value
            && (string) $selected === (string) ($current['artifact_id'] ?? '')
            && ($image->prompt_spec_json['subject_key'] ?? null) === $locked['subject_key']
            ? $image : null;
    }

}
