<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoPlanningStageRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Video\DesignDna\DnaCheck;
use Illuminate\Support\Collection;

final class AnchorVideoPlanningStageRepository extends VideoPlanningStageRepository
{
    use ReadsAnchorContext;

    private const AREA = 'stages';

    private const LISTED = ['id', 'planning_revision', 'status', 'cost_usd', 'claim_token', 'lease_expires_at', 'error_message', 'started_at', 'listed_verdict', 'listed_model_status', 'listed_revision_of'];

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findStageWithSnapshot(?string $stageId): ?VideoPlanningStage
    {
        return $this->known($stageId)
            ? $this->withSnapshot($stageId, __FUNCTION__, func_get_args())
            : $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
    }

    public function findStageWithSnapshotOrFail(?string $stageId): VideoPlanningStage
    {
        return $this->known($stageId)
            ? $this->withSnapshot($stageId, __FUNCTION__, func_get_args())
            : $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
    }

    public function findRequestSnapshot(string $stageId): mixed
    {
        return $this->known($stageId) && $this->anchor->hasSnapshot($stageId)
            ? $this->anchor->snapshot($stageId)
            : $this->fallback(__FUNCTION__, $stageId, func_get_args());
    }

    public function findStageForProject(string $projectId, ?string $stageId): ?VideoPlanningStage
    {
        return $this->ownsProject($projectId) && $this->known($stageId)
            ? $this->detail($stageId, __FUNCTION__, func_get_args())
            : $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
    }

    public function findStageForProjectOrFail(string $projectId, ?string $stageId): VideoPlanningStage
    {
        return $this->ownsProject($projectId) && $this->known($stageId)
            ? $this->detail($stageId, __FUNCTION__, func_get_args())
            : $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
    }

    public function findStageForProjectWithSnapshot(string $projectId, ?string $stageId): ?VideoPlanningStage
    {
        return $this->ownsProject($projectId) && $this->known($stageId)
            ? $this->withSnapshot($stageId, __FUNCTION__, func_get_args())
            : $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
    }

    public function findStagesForProject(string $projectId, array|Collection $stageIds): Collection
    {
        $ids = self::normalizeIds($stageIds);

        if (! $this->ownsProject($projectId) || array_filter($ids, fn (string $id): bool => ! $this->known($id)) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return $this->details($ids, __FUNCTION__, func_get_args());
    }

    public function findSucceededStageOfKind(string $projectId, ?string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
        }

        return $this->succeeded($stageId, $stage)
            ? $this->detail((string) $stageId, __FUNCTION__, func_get_args())
            : null;
    }

    public function findSucceededStageOfKindWithSnapshot(string $projectId, ?string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, (string) $stageId, func_get_args());
        }

        return $this->succeeded($stageId, $stage)
            ? $this->withSnapshot((string) $stageId, __FUNCTION__, func_get_args())
            : null;
    }

    public function findSucceededSourceStage(string $projectId, string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->ownsProject($projectId) || ! $this->known($stageId)) {
            return $this->fallback(__FUNCTION__, $stageId, func_get_args());
        }

        return $this->succeeded($stageId, $stage) && ! self::orphan($this->anchor->stageSummary($stageId))
            ? $this->withSnapshot($stageId, __FUNCTION__, func_get_args())
            : null;
    }

    public function findSucceededSourceStageWithoutSnapshot(string $projectId, string $stageId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stageId, func_get_args());
        }

        return $this->succeeded($stageId, $stage) && ! self::orphan($this->anchor->stageSummary($stageId))
            ? $this->detail($stageId, __FUNCTION__, func_get_args())
            : null;
    }

    public function findSucceededStagesOfKind(string $projectId, PlanningStageName $stage, array|Collection $stageIds): Collection
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $wanted = collect($stageIds)->map(static fn (mixed $id): string => (string) $id)->all();
        $ids = $this->rows($stage)
            ->filter(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value && in_array((string) $row->id, $wanted, true))
            ->keys()->map(static fn (mixed $id): string => (string) $id)->sort()->values()->all();

        return $this->details($ids, __FUNCTION__, func_get_args());
    }

    public function findLatestStageOfKindWithSnapshot(string $projectId, PlanningStageName $stage, bool $skipOrphans): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $row = $this->rows($stage)->first(static fn (VideoPlanningStage $row): bool => ! $skipOrphans || ! self::orphan($row));

        return $row === null ? null : $this->withSnapshot((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function findLatestSucceededStageOfKindWithSnapshot(string $projectId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $row = $this->rows($stage)->first(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value);

        return $row === null ? null : $this->withSnapshot((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function findCurrentDesign(string $projectId): ?VideoPlanningStage
    {
        if (! $this->served($projectId, PlanningStageName::YACHT_DESIGN)) {
            return $this->fallback(__FUNCTION__, $projectId, func_get_args());
        }

        $row = $this->rows(PlanningStageName::YACHT_DESIGN)->first(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value && ! self::orphan($row));

        return $row === null ? null : $this->detail((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function succeededStageExists(string $projectId, string $stageId, PlanningStageName $stage): bool
    {
        return $this->served($projectId, $stage)
            ? $this->succeeded($stageId, $stage)
            : $this->fallback(__FUNCTION__, $stageId, func_get_args());
    }

    public function succeededStageExistsForInputHashes(string $projectId, PlanningStageName $stage, array $inputHashes): bool
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        return $this->rows($stage)->contains(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value && in_array($row->input_hash, $inputHashes, true));
    }

    public function findSucceededStageByInputHashWithSnapshot(string $projectId, PlanningStageName $stage, string $inputHash): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $row = $this->rows($stage)->first(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value && $row->input_hash === $inputHash);

        return $row === null ? null : $this->withSnapshot((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function findOpenStages(string $projectId, PlanningStageName $stage): Collection
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $ids = $this->rows($stage)
            ->filter(static fn (VideoPlanningStage $row): bool => in_array($row->status, [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value], true))
            ->sortBy(static fn (VideoPlanningStage $row): int => (int) $row->planning_revision)
            ->keys()->map(static fn (mixed $id): string => (string) $id)->values()->all();

        return $this->details($ids, __FUNCTION__, func_get_args());
    }

    public function findStageOutputOrFail(string $stageId): VideoPlanningStage
    {
        $detail = $this->known($stageId) ? $this->anchor->stageDetail($stageId) : null;

        if ($detail === null) {
            return $this->fallback(__FUNCTION__, $stageId, func_get_args());
        }

        return (new VideoPlanningStage)->newFromBuilder(['id' => $detail->getRawOriginal('id'), 'output_json' => $detail->getRawOriginal('output_json')]);
    }

    public function findFirstPassedDnaRunFor(string $projectId, string $execution, string $phaseId, string $bundleHash, string $inspirationStageId): ?VideoPlanningStage
    {
        if (! $this->served($projectId, PlanningStageName::DESIGN_DNA)) {
            return $this->fallback(__FUNCTION__, $inspirationStageId, func_get_args());
        }

        $row = $this->rows(PlanningStageName::DESIGN_DNA)
            ->filter(static fn (VideoPlanningStage $row): bool => self::passedDna($row)
                && $row->anchor_execution === $execution
                && $row->anchor_phase_id === $phaseId
                && $row->anchor_bundle_hash === $bundleHash
                && $row->anchor_inspiration_stage_id === $inspirationStageId)
            ->sortBy(static fn (VideoPlanningStage $row): string => (string) $row->getRawOriginal('created_at'))
            ->first();

        if ($row === null) {
            return null;
        }

        $detail = $this->anchor->stageDetail((string) $row->id);

        if ($detail === null) {
            return $this->fallback(__FUNCTION__, (string) $row->id, func_get_args());
        }

        return (new VideoPlanningStage)->newFromBuilder(['id' => $detail->getRawOriginal('id'), 'input_json' => $detail->getRawOriginal('input_json')]);
    }

    public function findStagesByIdsWithColumns(array|Collection $stageIds, array $columns): Collection
    {
        $ids = self::normalizeIds($stageIds);

        if ($ids === []) {
            return collect();
        }

        if (in_array('request_snapshot', $columns, true)) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        $rows = [];

        foreach ($ids as $id) {
            $row = $this->anchor->stageDetail($id);
            $history = $row === null ? $this->anchor->historyStage($id) : null;

            if ($row === null && ($history === null || array_diff($columns, ['id', 'project_id', 'output_json']) !== [])) {
                return $this->fallback(__FUNCTION__, $id, func_get_args());
            }

            $rows[] = (new VideoPlanningStage)->newFromBuilder(array_intersect_key(($row ?? $history)->getRawOriginal(), array_flip($columns)));
        }

        return collect($rows);
    }

    public function findLatestModelSheetSet(string $projectId, array $executions): ?VideoPlanningStage
    {
        if (! $this->served($projectId, PlanningStageName::MODEL_SHEET)) {
            return $this->fallback(__FUNCTION__, $projectId, func_get_args());
        }

        $row = $this->rows(PlanningStageName::MODEL_SHEET)->first(static fn (VideoPlanningStage $row): bool => $row->status === VideoPlanningStageStatus::SUCCEEDED->value
            && ! self::orphan($row)
            && in_array($row->anchor_execution, $executions, true));

        return $row === null ? null : $this->withSnapshot((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function findLatestStageOfKind(string $projectId, PlanningStageName $stage): ?VideoPlanningStage
    {
        if (! $this->served($projectId, $stage)) {
            return $this->fallback(__FUNCTION__, $stage->value, func_get_args());
        }

        $row = $this->rows($stage)->first(static fn (VideoPlanningStage $row): bool => ! self::orphan($row));

        return $row === null ? null : $this->detail((string) $row->id, __FUNCTION__, func_get_args());
    }

    public function findListedScriptRuns(string $projectId): Collection
    {
        if (! $this->served($projectId, PlanningStageName::SCRIPT)) {
            return $this->fallback(__FUNCTION__, $projectId, func_get_args());
        }

        return $this->rows(PlanningStageName::SCRIPT)
            ->reject(static fn (VideoPlanningStage $row): bool => self::orphan($row))
            ->map(static fn (VideoPlanningStage $row): VideoPlanningStage => (new VideoPlanningStage)->newFromBuilder(array_intersect_key($row->getRawOriginal(), array_flip(self::LISTED))))
            ->values();
    }

    public function findScriptRunsFromIdeas(string $projectId, string $ideasStageId): Collection
    {
        if (! $this->served($projectId, PlanningStageName::SCRIPT)) {
            return $this->fallback(__FUNCTION__, $ideasStageId, func_get_args());
        }

        return $this->rows(PlanningStageName::SCRIPT)
            ->filter(static fn (VideoPlanningStage $row): bool => ! self::orphan($row) && $row->anchor_script_ideas_stage_id === $ideasStageId)
            ->map(static fn (VideoPlanningStage $row): VideoPlanningStage => (new VideoPlanningStage)->newFromBuilder(array_intersect_key($row->getRawOriginal(), array_flip(['id', 'planning_revision', 'status']))))
            ->values();
    }

    private function served(string $projectId, PlanningStageName $stage): bool
    {
        return $this->ownsProject($projectId) && $this->anchor->coversStages($stage);
    }

    private function known(?string $stageId): bool
    {
        return $stageId !== null && $this->anchor->stageSummary($stageId) !== null;
    }

    private function succeeded(?string $stageId, PlanningStageName $stage): bool
    {
        $row = $this->anchor->stageSummary($stageId);

        return $row !== null && $row->stage === $stage->value && $row->status === VideoPlanningStageStatus::SUCCEEDED->value;
    }

    /** @return Collection<string, VideoPlanningStage> */
    private function rows(PlanningStageName $stage): Collection
    {
        return $this->anchor->stageSummaries()->filter(static fn (VideoPlanningStage $row): bool => $row->stage === $stage->value);
    }

    private function detail(string $stageId, string $method, array $arguments): ?VideoPlanningStage
    {
        $detail = $this->anchor->stageDetail($stageId);

        return $detail === null ? $this->fallback($method, $stageId, $arguments) : self::copyModel($detail);
    }

    private function withSnapshot(string $stageId, string $method, array $arguments): ?VideoPlanningStage
    {
        $detail = $this->anchor->stageDetail($stageId);

        if ($detail === null || ! $this->anchor->hasSnapshot($stageId)) {
            return $this->fallback($method, $stageId, $arguments);
        }

        return (new VideoPlanningStage)->newFromBuilder($detail->getRawOriginal() + ['request_snapshot' => $this->anchor->snapshot($stageId)]);
    }

    /**
     * @param  list<string>  $stageIds
     * @return Collection<int, VideoPlanningStage>
     */
    private function details(array $stageIds, string $method, array $arguments): Collection
    {
        $rows = [];

        foreach ($stageIds as $id) {
            $detail = $this->anchor->stageDetail($id);

            if ($detail === null) {
                return $this->fallback($method, $id, $arguments);
            }

            $rows[] = self::copyModel($detail);
        }

        return collect($rows);
    }

    private static function orphan(VideoPlanningStage $row): bool
    {
        return (int) $row->anchor_orphan === 1;
    }

    private static function passedDna(VideoPlanningStage $row): bool
    {
        return $row->stage === PlanningStageName::DESIGN_DNA->value
            && $row->status === VideoPlanningStageStatus::SUCCEEDED->value
            && ! self::orphan($row)
            && $row->anchor_check_verdict === DnaCheck::PASS
            && (int) $row->anchor_requirements_open === 0;
    }
}
