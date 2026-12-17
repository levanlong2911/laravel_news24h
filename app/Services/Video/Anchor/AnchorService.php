<?php

declare(strict_types=1);

namespace App\Services\Video\Anchor;

use App\Enums\DesignImageStatus;
use App\Enums\PlanningStageName;
use App\Models\Admin;
use App\Models\AiJsonSchema;
use App\Models\AiPhase;
use App\Models\AiPhaseSchema;
use App\Models\VideoArtifact;
use App\Models\VideoCostEntry;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Models\VideoReviewDecision;
use App\Repositories\Anchor\AnchorAiJsonSchemaRepository;
use App\Repositories\Anchor\AnchorAiPhaseRepository;
use App\Repositories\Anchor\AnchorCategoryRepository;
use App\Repositories\Anchor\AnchorVideoArtifactRepository;
use App\Repositories\Anchor\AnchorVideoCostEntryRepository;
use App\Repositories\Anchor\AnchorVideoDesignImageRepository;
use App\Repositories\Anchor\AnchorVideoPlanningStageRepository;
use App\Repositories\Anchor\AnchorVideoProjectRepository;
use App\Repositories\Anchor\AnchorVideoReviewDecisionRepository;
use App\Repositories\Interfaces\AiJsonSchemaRepositoryInterface;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\CategoryRepositoryInterface;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoCostEntryRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Services\Video\Design\DesignService;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\DesignImageStore;
use App\Services\Video\Inspiration\InspirationService;
use App\Services\Video\LocationSourceService;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\Script\ScriptService;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;

final class AnchorService
{
    private const WORKFLOW_KEY = 'workflow';

    private const DESIGN_FIRST = 'design_first_v1';

    private const DETAIL_ROUNDS = 2;

    private const ACTIONS = ['spec.inspiration', 'spec.dna', 'spec.design', 'spec.script_ideas', 'spec.script'];

    public function __construct(
        private readonly Container $container,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly VideoDesignImageRepositoryInterface $designImages,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly VideoCostEntryRepositoryInterface $costs,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
    ) {}

    public function getProject(string $projectId, ?Admin $viewer): ?VideoProject
    {
        return $this->projects->findForAnchor($projectId, $viewer);
    }

    /** @return array<string, mixed> */
    public function getAnchorData(VideoProject $project, ?string $scriptId, string $creator): array
    {
        return $this->panels($this->buildReadContext($project, $scriptId), $scriptId, $creator);
    }

    /** @return array<string, mixed> */
    public function panels(AnchorReadContext $context, ?string $scriptId, string $creator): array
    {
        $project = $context->project();
        $designFirst = $this->isDesignFirst($project);
        [$brief, $dna, $design, $modelSheet, $scriptStep] = $this->within($context, function () use ($context, $designFirst, $scriptId, $creator): array {
            $brief = $this->container->make(InspirationService::class)->panelFromContext($context);
            $dna = $this->container->make(DesignDnaService::class)->panelFromContext($context, $brief);
            $design = $designFirst ? $this->container->make(DesignService::class)->panelFromContext($context, $dna) : null;
            $modelSheet = null;
            $scriptStep = null;

            if ($designFirst && $brief['phase_one']) {
                $modelSheet = $this->container->make(ModelSheetService::class)->panelFromContext($context, $creator, $design);
                $scriptStep = $this->container->make(ScriptService::class)->panelFromContext($context, $scriptId);
            }

            return [$brief, $dna, $design, $modelSheet, $scriptStep];
        });

        return [
            'route' => 'video-projects',
            'action' => 'video-projects-index',
            'menu' => 'menu-open',
            'active' => 'active',
            'project' => $project,
            'brief' => $brief,
            'dna' => $dna,
            'yacht' => $design,
            'modelSheet' => $modelSheet,
            'scriptStep' => $scriptStep,
            'designFirst' => $designFirst,
        ];
    }

    /**
     * @param  list<PlanningStageName>  $plans  the kinds of plan after the script whose approved run the read checks too: the runs the project has in use are loaded
     *                                          with their phase, schemas and decisions in the same queries. The Anchor screen reads none
     * @param  list<string>  $additionalActions  the actions of the plans whose own screen is drawn, resolved beside the Anchor ones: the newest run of each plan, the run picked on the page and the Phase 5 images of the runs shown are then loaded too
     * @param  ?string  $viewedStageId  the run of a plan picked on the page
     */
    public function buildReadContext(VideoProject $project, ?string $scriptId, array $plans = [], array $additionalActions = [], ?string $viewedStageId = null): AnchorReadContext
    {
        $projectId = (string) $project->id;
        $summaries = $this->stages->findAnchorStageSummaries($projectId, [...AnchorReadContext::STAGES, ...$plans]);
        [$planned, $anchored] = $summaries->partition(static fn (VideoPlanningStage $stage): bool => in_array(PlanningStageName::tryFrom((string) $stage->stage), $plans, true));
        $planIds = $this->idsIn($this->selections($project), $planned);
        $viewed = $additionalActions === [] ? null : $this->viewedPlan($planned, $viewedStageId);
        $screenIds = $additionalActions === [] ? [] : array_values(array_unique([...$this->planHeads($planned), ...($viewed === null ? [] : [$viewed])]));
        $locationStageIds = $additionalActions === [] ? [] : $this->locationStageIds($planned, $planIds, $viewed);
        $heads = $this->heads($anchored);
        $mediaLoaded = $locationStageIds !== [] || $summaries->contains(static fn (VideoPlanningStage $stage): bool => in_array($stage->stage, [PlanningStageName::YACHT_DESIGN->value, PlanningStageName::MODEL_SHEET->value], true));
        $masterSetIds = $mediaLoaded ? array_values(array_filter($heads, static fn (string $id): bool => $summaries->get($id)?->stage === PlanningStageName::MODEL_SHEET->value)) : [];
        $images = $mediaLoaded ? $this->designImages->findAnchorImages($projectId, $masterSetIds, $locationStageIds) : collect();
        [$modelSheetImages, $locationImages] = $images->partition(static fn (VideoDesignImage $image): bool => $image->image_type === DesignImageStore::MODEL_SHEET_MASTER_TYPE);
        $approvedSets = $modelSheetImages
            ->filter(static fn (VideoDesignImage $image): bool => $image->status === DesignImageStatus::APPROVED->value)
            ->map(static fn (VideoDesignImage $image): mixed => ((array) $image->prompt_spec_json)['model_sheet_set_id'] ?? null)
            ->filter(static fn (mixed $id): bool => is_string($id) && $summaries->has($id))
            ->values()
            ->all();
        $snapshotIds = array_values(array_unique([...$heads, ...$approvedSets, ...$planIds, ...($scriptId !== null && $summaries->has($scriptId) ? [$scriptId] : [])]));
        $details = $this->stages->findAnchorStageDetails($projectId, $this->firstDetailIds($summaries, [...$snapshotIds, ...$screenIds], $project, $modelSheetImages), $snapshotIds);
        $snapshots = collect(array_intersect_key($details->all(), array_flip($snapshotIds)))->map(static fn (VideoPlanningStage $stage): mixed => $stage->getRawOriginal('request_snapshot'));
        $details = $details->map(static fn (VideoPlanningStage $stage): VideoPlanningStage => (new VideoPlanningStage)->newFromBuilder(array_diff_key($stage->getRawOriginal(), ['request_snapshot' => true])));

        for ($round = 0; $round < self::DETAIL_ROUNDS; $round++) {
            $referenced = array_values(array_diff($this->referencedIds($details, $summaries), $details->keys()->all()));

            if ($referenced === []) {
                break;
            }

            $details = $details->union($this->stages->findAnchorStageDetails($projectId, $referenced));
        }

        $historyIds = $details
            ->flatMap(static fn (VideoPlanningStage $stage): array => array_values(array_filter((array) ($stage->input_json['concept_history_stage_ids'] ?? []), 'is_string')))
            ->unique()
            ->reject(static fn (string $id): bool => $summaries->has($id))
            ->values()
            ->all();

        [$phases, $phaseRevisions, $schemaLinks, $schemas] = $this->catalogue($project, $anchored, $details, [...$planIds, ...$screenIds], array_values(array_unique([...self::ACTIONS, ...$additionalActions])));
        [$artifacts, $crops, $costs] = $mediaLoaded ? $this->media($projectId, $images, $modelSheetImages) : [collect(), collect(), collect()];
        $selected = $project->metadata_json[ScriptSourceService::SELECTION_KEY]['stage_id'] ?? null;
        $scriptIds = is_string($selected) && $selected !== '' ? [$selected] : [];
        $reviews = $this->decisions->findAnchorReviewDecisions($projectId, $planIds === [] ? ScriptSourceService::ENTITY_TYPE : null, [...$scriptIds, ...$planIds])
            ->toBase()
            ->groupBy(static fn (VideoReviewDecision $decision): string => $decision->entity_type.'|'.$decision->entity_id)
            ->union(array_fill_keys([
                ...array_map(static fn (string $id): string => ScriptSourceService::ENTITY_TYPE.'|'.$id, $scriptIds),
                ...array_map(static fn (string $id): string => LocationSourceService::TEXT_ENTITY.'|'.$id, $planIds),
            ], collect()));

        return new AnchorReadContext(
            project: $project,
            stageSummaries: $summaries,
            stageDetails: $details,
            snapshots: $snapshots,
            historyStages: $this->stages->findAnchorHistoryStages($historyIds),
            phases: $phases,
            phaseRevisions: $phaseRevisions,
            schemaLinks: $schemaLinks,
            schemas: $schemas,
            modelSheetImages: $modelSheetImages,
            locationImages: $locationImages,
            artifacts: $artifacts,
            crops: $crops,
            costs: $costs,
            reviews: $reviews,
            mediaLoaded: $mediaLoaded,
            masterSetIds: $masterSetIds,
            locationStageIds: $locationStageIds,
            stageKinds: [...AnchorReadContext::STAGES, ...$plans],
        );
    }

    /** @param Collection<string, VideoPlanningStage> $planned */
    private function viewedPlan(Collection $planned, ?string $viewedStageId): ?string
    {
        $row = $viewedStageId === null ? null : $planned->get($viewedStageId);

        return $row !== null && $row->status === 'succeeded' && (int) $row->anchor_orphan === 0 ? $viewedStageId : null;
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $planned
     * @return list<string>
     */
    private function planHeads(Collection $planned): array
    {
        $shown = $planned->filter(static fn (VideoPlanningStage $row): bool => (int) $row->anchor_orphan === 0)->groupBy('stage');

        return $shown->flatMap(static fn (Collection $rows): array => [$rows->first(), $rows->firstWhere('status', 'succeeded')])
            ->filter()
            ->map(static fn (VideoPlanningStage $row): string => (string) $row->id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $planned
     * @param  list<string>  $planIds
     * @return list<string>
     */
    private function locationStageIds(Collection $planned, array $planIds, ?string $viewed): array
    {
        $locations = $planned->filter(static fn (VideoPlanningStage $row): bool => $row->stage === PlanningStageName::LOCATIONS->value && (int) $row->anchor_orphan === 0);
        $shown = $viewed ?? $locations->firstWhere('status', 'succeeded')?->id;

        return array_values(array_unique(array_map('strval', array_filter([...$planIds, $shown], static fn (mixed $id): bool => $id !== null && $locations->has((string) $id)))));
    }

    /**
     * @param  Collection<string, VideoDesignImage>  $images
     * @param  Collection<string, VideoDesignImage>  $modelSheetImages
     * @return array{0: Collection<string, VideoArtifact>, 1: Collection<string, Collection<int, VideoArtifact>>, 2: Collection<string, VideoCostEntry>}
     */
    private function media(string $projectId, Collection $images, Collection $modelSheetImages): array
    {
        $imageIds = $images->keys()->map(static fn (mixed $id): string => (string) $id)->all();
        $artifacts = $this->artifacts->findArtifactsByImageIds($projectId, $imageIds)->keyBy(static fn (VideoArtifact $artifact): string => (string) $artifact->id);
        $masterIds = $artifacts->filter(static fn (VideoArtifact $artifact): bool => $modelSheetImages->has((string) $artifact->design_image_id))->keys()->map(static fn (mixed $id): string => (string) $id)->all();
        $found = DesignImageStore::groupCropsByMasterId($this->artifacts->findSheetCropsByMasterIds($projectId, $masterIds, DesignImageStore::MODEL_SHEET_CROP_ROLE));
        $crops = collect($masterIds)->mapWithKeys(static fn (string $id): array => [$id => $found->get($id, collect())->values()]);
        $costs = $imageIds === [] ? collect() : $this->costs->summarizeDesignImageCosts($projectId, $imageIds)->keyBy(static fn (VideoCostEntry $row): string => (string) $row->entity_id);

        return [$artifacts, $crops, $costs];
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $summaries
     * @param  Collection<string, VideoPlanningStage>  $details
     * @param  list<string>  $planIds  the details whose phases are of no Anchor action and are read by the code their manifest names
     * @param  list<string>  $actions
     * @return array{0: Collection<string, AiPhase>, 1: Collection<string, Collection<int, AiPhase>>, 2: Collection<string, Collection<int, AiPhaseSchema>>, 3: Collection<string, AiJsonSchema>}
     */
    private function catalogue(VideoProject $project, Collection $summaries, Collection $details, array $planIds, array $actions): array
    {
        $empty = [collect(), collect(), collect(), collect()];
        $category = $project->article?->category;
        $resolver = $this->container->make(PhaseResolver::class);
        $scope = $category === null ? null : $resolver->scopeOf($project, $category);

        if ($scope === null) {
            return $empty;
        }

        $codes = [];
        $rules = [];
        $contentIds = [];

        foreach ($actions as $key) {
            try {
                $action = $resolver->declaredAction($scope['workflow'], $scope['release'], $key);
            } catch (\RuntimeException) {
                continue;
            }

            foreach ($action === null ? [] : [$action['phase'], ...$action['instructions']] as $code) {
                $codes[$code] = true;
                $rules[$code] = $resolver->rule($scope['workflow'], $scope['release'], $code);

                foreach ((array) ($rules[$code]['revisions'] ?? []) as $revision) {
                    if (is_string($revision['id'] ?? null)) {
                        $contentIds[$revision['id']] = true;
                    }
                }
            }
        }

        if (! MotoContract::is($scope['workflow'])) {
            $codes[(string) config('video.superyacht.model_sheet.qa.phase_code')] = true;
        }

        foreach ($summaries as $summary) {
            if (is_string($summary->anchor_phase_id) && $summary->anchor_phase_id !== '') {
                $contentIds[$summary->anchor_phase_id] = true;
            }
        }

        foreach ($details as $detail) {
            $manifest = $detail->input_json[PlanningStageStore::METADATA_KEY]['manifest'] ?? null;

            foreach (is_array($manifest) ? array_filter([$manifest['phase'] ?? null, ...array_values((array) ($manifest['instructions'] ?? []))], 'is_array') : [] as $item) {
                if (is_string($item['id'] ?? null)) {
                    $contentIds[$item['id']] = true;
                }

                if (is_string($item['code'] ?? null) && in_array((string) $detail->id, $planIds, true)) {
                    $codes[$item['code']] = true;
                }
            }
        }

        $phases = $this->phases->findAnchorPhases((string) $category->id, $scope['workflow'], array_keys($codes), array_keys($contentIds));
        $grouped = $phases->groupBy('phase_code');
        $missing = [];

        foreach ($rules as $code => $rule) {
            $pick = PhaseResolver::choose($grouped->get($code, collect())->all(), $rule);

            if ($pick !== null && (int) $pick->anchor_content !== 1) {
                $missing[] = (string) $pick->id;
            }
        }

        if ($missing !== []) {
            foreach ($this->phases->findPhasesByIds($missing) as $row) {
                $row->setRawAttributes($row->getRawOriginal() + ['anchor_content' => 1], true);
                $phases->put((string) $row->id, $row);
            }

            $grouped = $phases->sortKeys()->groupBy('phase_code');
        }

        $loaded = $phases->filter(static fn (AiPhase $phase): bool => (int) $phase->anchor_content === 1)->keys()->map(static fn (mixed $id): string => (string) $id)->all();
        $links = $this->phases->findAnchorSchemaLinks($loaded)->groupBy('phase_id');
        $schemaLinks = collect(array_fill_keys($loaded, collect()))->map(static fn (Collection $none, string $id): Collection => $links->get($id, $none)->values());
        $schemas = $links->flatten(1)
            ->map(static fn (AiPhaseSchema $link): ?AiJsonSchema => $link->getRelation('schema'))
            ->filter()
            ->keyBy(static fn (AiJsonSchema $schema): string => (string) $schema->id);
        $revisions = $grouped->mapWithKeys(static fn (Collection $rows, string $code): array => [AnchorReadContext::phaseKey((string) $category->id, $scope['workflow'], $code) => $rows->values()]);

        return [$phases, $revisions, $schemaLinks, $schemas];
    }

    public function isDesignFirst(VideoProject $project): bool
    {
        return ($project->metadata_json[self::WORKFLOW_KEY] ?? self::DESIGN_FIRST) === self::DESIGN_FIRST;
    }

    /**
     * Runs $read with the repositories answering from $context; a service it needs is made inside $read (container->make()),
     * so it is built on those repositories. Shared by every read-only screen block over the same project sources.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public function within(AnchorReadContext $context, \Closure $read): mixed
    {
        $bindings = [
            VideoProjectRepositoryInterface::class => new AnchorVideoProjectRepository($context),
            CategoryRepositoryInterface::class => new AnchorCategoryRepository($context),
            VideoPlanningStageRepositoryInterface::class => new AnchorVideoPlanningStageRepository($context),
            AiPhaseRepositoryInterface::class => new AnchorAiPhaseRepository($context),
            AiJsonSchemaRepositoryInterface::class => new AnchorAiJsonSchemaRepository($context),
            VideoDesignImageRepositoryInterface::class => new AnchorVideoDesignImageRepository($context),
            VideoArtifactRepositoryInterface::class => new AnchorVideoArtifactRepository($context),
            VideoCostEntryRepositoryInterface::class => new AnchorVideoCostEntryRepository($context),
            VideoReviewDecisionRepositoryInterface::class => new AnchorVideoReviewDecisionRepository($context),
        ];
        $previous = [];

        foreach ($bindings as $abstract => $instance) {
            $previous[$abstract] = $this->container->isShared($abstract) && $this->container->resolved($abstract) ? $this->container->make($abstract) : null;
            $this->container->instance($abstract, $instance);
        }

        try {
            return $read();
        } finally {
            foreach ($bindings as $abstract => $instance) {
                $this->container->forgetInstance($abstract);

                if ($previous[$abstract] !== null) {
                    $this->container->instance($abstract, $previous[$abstract]);
                }
            }
        }
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $summaries
     * @return list<string>
     */
    private function heads(Collection $summaries): array
    {
        $ids = [];
        $orphan = static fn (VideoPlanningStage $row): bool => (int) $row->anchor_orphan === 1;
        $succeeded = static fn (VideoPlanningStage $row): bool => $row->status === 'succeeded';

        foreach ($summaries->groupBy('stage') as $rows) {
            foreach ([
                $rows->first(),
                $rows->first(static fn (VideoPlanningStage $row): bool => ! $orphan($row)),
                $rows->first($succeeded),
                $rows->first(static fn (VideoPlanningStage $row): bool => $succeeded($row) && ! $orphan($row)),
            ] as $row) {
                if ($row !== null) {
                    $ids[(string) $row->id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $summaries
     * @param  list<string>  $shown
     * @param  Collection<string, VideoDesignImage>  $images
     * @return list<string>
     */
    private function firstDetailIds(Collection $summaries, array $shown, VideoProject $project, Collection $images): array
    {
        $ids = array_fill_keys($shown, true);

        foreach ([$this->selections($project), ...$images->map(static fn (VideoDesignImage $image): array => (array) $image->prompt_spec_json)->values()->all()] as $json) {
            foreach ($this->idsIn($json, $summaries) as $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return array<string, mixed> what the project has in use, without the history of its releases */
    private function selections(VideoProject $project): array
    {
        return array_diff_key((array) $project->metadata_json, [MotoPipelineRelease::HISTORY_KEY => true]);
    }

    /**
     * @param  Collection<string, VideoPlanningStage>  $details
     * @param  Collection<string, VideoPlanningStage>  $summaries
     * @return list<string>
     */
    private function referencedIds(Collection $details, Collection $summaries): array
    {
        $order = array_flip(array_map(static fn (PlanningStageName $stage): string => $stage->value, AnchorReadContext::STAGES));
        $ids = [];

        foreach ($details as $detail) {
            $step = $order[$detail->stage] ?? -1;

            foreach ([$detail->input_json, $detail->output_json] as $json) {
                foreach ($this->idsIn(is_array($json) ? $json : [], $summaries) as $id) {
                    if (($order[$summaries->get($id)->stage] ?? PHP_INT_MAX) < $step) {
                        $ids[$id] = true;
                    }
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  array<mixed>  $value
     * @param  Collection<string, VideoPlanningStage>  $summaries
     * @return list<string>
     */
    private function idsIn(array $value, Collection $summaries): array
    {
        $ids = [];

        array_walk_recursive($value, static function (mixed $item) use ($summaries, &$ids): void {
            if (is_string($item) && strlen($item) === 36 && $summaries->has($item)) {
                $ids[$item] = true;
            }
        });

        return array_keys($ids);
    }
}
