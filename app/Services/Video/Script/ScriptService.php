<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\SpecStageRunner;
use App\Video\Llm\LlmClient;

/**
 * Phase 4 (script) of a project, the way Phase 1–3 run:
 * - run(): SpecStageRunner takes the run; the prepare step is the named method of a ScriptPreparation made for it and
 *   the output step is ScriptAnswer::output().
 * - execute(): a worker runs a queued run (RunPlanningStageJob, step 'script'), prepared again the same way.
 * - revise(), saveBrief(), panel(), reset(): the hand revision (ScriptRevision), the brief (ScriptBrief), what the
 *   anchor page shows (ScriptPanel) and the reset of a stuck or queued run.
 * The run is prepared by ScriptInputBuilder; the approval of a run is ScriptApproval.
 */
final class ScriptService implements QueuedStageService
{
    /** @var string the step of RunPlanningStageJob; stored in queued jobs, so it never changes */
    public const STEP = 'script';

    private const LABEL = 'viết kịch bản';

    private const LOG = 'script';

    public function __construct(
        private readonly SpecStageRunner $runner,
        private readonly PlanningStageStore $stageStore,
        private readonly ScriptInputBuilder $inputs,
        private readonly ScriptAnswer $answers,
        private readonly ScriptPanel $panels,
        private readonly ScriptRevision $revisions,
        private readonly ScriptBrief $briefs,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    /**
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued when a worker runs it later
     */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null): array
    {
        $preparation = new ScriptPreparation($projectId, $this->inputs);

        return $this->runner->submit(
            step: self::STEP,
            projectId: $projectId,
            name: PlanningStageName::SCRIPT,
            prepare: $preparation->prepare(...),
            regenerate: $regenerate,
            operationId: $operationId,
            llm: $this->llm,
            output: $this->answers->output(...),
            label: self::LABEL,
            log: self::LOG,
            requester: $requester,
        );
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = $this->stages->findProjectIdOfStage($stageId);

        if ($projectId === null) {
            return [null, 'Lượt viết kịch bản không còn — bỏ qua.'];
        }

        $preparation = new ScriptPreparation($projectId, $this->inputs);

        return $this->runner->execute(
            stageId: $stageId,
            token: $token,
            prepare: $preparation->prepare(...),
            llm: $this->llm,
            output: $this->answers->output(...),
            label: self::LABEL,
            log: self::LOG,
        );
    }

    /**
     * @param  array{reason?: mixed, beats?: mixed}  $patch
     * @return array<string, mixed> see ScriptRevision::revise()
     */
    public function revise(string $projectId, string $stageId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        return $this->revisions->revise($projectId, $stageId, $patch, $write, $expected, $actor);
    }

    /**
     * @param  array{video_length?: mixed, aspect_ratio?: mixed, platform?: mixed, tone_notes?: mixed}  $brief  empty values fall back to the default
     * @return array{0: bool, 1: string}
     */
    public function saveBrief(string $projectId, array $brief): array
    {
        return $this->briefs->save($projectId, $brief);
    }

    /** @return array{0: bool, 1: string} */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::SCRIPT, 'Chưa có lượt viết kịch bản nào.');
    }

    /** @return array<string, mixed> */
    public function panel(string $projectId, ?string $viewStageId = null): array
    {
        // The page only reads: its source checks share one chain, so the approved design and sheet are read once for the whole panel.
        return ModelSheetService::readOnce(fn (): array => $this->panels->read($projectId, $viewStageId));
    }
}
