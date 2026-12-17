<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\PlanningStageStore;
use App\Services\Video\QueuedStageService;
use App\Services\Video\SpecStageRunner;
use App\Video\Llm\LlmClient;
use App\Video\Queue\VideoQueues;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Phase 4 (script) of a project, the way Phase 1–3 run:
 * - run(): SpecStageRunner takes the run; the prepare step is the named method of a ScriptPreparation made for it and
 *   the output step is ScriptAnswer::output(). A release whose Phase 4 runs in two steps first has ScriptIdeaService
 *   propose three ideas (stage script_ideas) and, only once they are stored and pass their check, writes the script from
 *   them under the same operation id: create (ideas, reused when every input of theirs still matches, then the script),
 *   continue (only the step that failed or never ran) and new ideas (a new set of ideas, then the script).
 * - execute(): a worker runs a queued run (RunPlanningStageJob, step 'script' or 'script_ideas'), prepared again the
 *   same way; a queued ideas run that passes queues the script run after it.
 * - revise(), saveBrief(), panel(), reset(): the hand revision (ScriptRevision), the brief (ScriptBrief), what the
 *   anchor page shows (ScriptPanel) and the reset of a stuck or queued run.
 * The run is prepared by ScriptInputBuilder; the approval of a run is ScriptApproval.
 */
final class ScriptService implements QueuedStageService
{
    /** @var string the step of RunPlanningStageJob; stored in queued jobs, so it never changes */
    public const STEP = 'script';

    /** @var string run the ideas step, reused when every input of it still matches a stored run, then the script */
    public const MODE_CREATE = 'create';

    /** @var string run only the step that failed or never ran: the script from the newest ideas, or the ideas again when they failed */
    public const MODE_CONTINUE = 'continue';

    /** @var string a new set of ideas, then the script */
    public const MODE_NEW_IDEAS = 'new_ideas';

    /** @var string a new script from the stored ideas the user chose, written by the writing step alone even when a script of the same input exists; the ideas step is never called */
    public const MODE_REWRITE_SCRIPT = 'rewrite_script';

    /** @var list<string> */
    public const MODES = [self::MODE_CREATE, self::MODE_CONTINUE, self::MODE_NEW_IDEAS, self::MODE_REWRITE_SCRIPT];

    /** @var int an ideas run that finished longer ago is no longer resumed by the recovery pass */
    private const RESUME_WINDOW_SECONDS = 86400;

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
        private readonly ScriptIdeaService $ideas,
    ) {}

    /**
     * @param  bool  $regenerate  for a release whose Phase 4 is one call: a new script even when a succeeded run of the same input exists
     * @param  ?array{id: string, name: string}  $requester  who sent the run
     * @param  string  $mode  for a two-step release: create, continue, new_ideas or rewrite_script (MODES)
     * @param  ?string  $ideasStageId  the stored ideas a rewrite_script writes from, as the user chose them
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued when a worker runs it later
     */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null, string $mode = self::MODE_CREATE, ?string $ideasStageId = null): array
    {
        try {
            $twoStep = $this->inputs->twoStep($projectId);
        } catch (RuntimeException $e) {
            return [null, 'Chưa gọi model: '.$e->getMessage()];
        }

        if (! $twoStep) {
            if ($mode === self::MODE_REWRITE_SCRIPT) {
                return [null, 'Bản phát hành của dự án viết kịch bản trong một lượt — không có bộ ý tưởng để viết lại, không gọi model.'];
            }

            return $this->writeScript($projectId, null, $regenerate, $operationId, $requester);
        }

        return match ($mode) {
            self::MODE_CONTINUE => $this->continueFailedStep($projectId, $operationId, $requester),
            self::MODE_NEW_IDEAS => $this->ideasThenScript($projectId, true, $operationId, $requester),
            self::MODE_REWRITE_SCRIPT => $this->rewriteScript($projectId, $ideasStageId, $operationId, $requester),
            default => $this->ideasThenScript($projectId, false, $operationId, $requester),
        };
    }

    /**
     * @param  ?array{id: string, name: string}  $requester
     * @return array{0: ?VideoPlanningStage, 1: string} a new script run from the chosen ideas, opened even when a script of the same input exists; the same operation sent again gets the run it opened back. Nothing is called when the ideas are not a succeeded ideas run of the project, failed their check, or no longer match the inputs of the ideas step (ScriptInputBuilder refuses them before any call); the ideas step is never called and the script in use stays selected
     */
    private function rewriteScript(string $projectId, ?string $ideasStageId, string $operationId, ?array $requester): array
    {
        if ($ideasStageId === null || $ideasStageId === '') {
            return [null, 'Thiếu bộ ý tưởng cần viết lại — tải lại trang.'];
        }

        $ideas = $this->stages->findSucceededStageOfKind($projectId, $ideasStageId, PlanningStageName::SCRIPT_IDEAS);

        if ($ideas === null) {
            return [null, 'Không tìm thấy bộ ý tưởng đã chạy thành công của dự án này — không gọi model.'];
        }

        $problem = ScriptIdeaService::problem($ideas);

        if ($problem !== null) {
            return [null, $problem.' Không gọi model; bấm "Tạo hướng ý tưởng mới" để đề xuất lại.'];
        }

        return $this->writeScript($projectId, (string) $ideas->id, true, $operationId, $requester);
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $stage = $this->stages->findStage($stageId);

        if ($stage === null) {
            return [null, 'Lượt viết kịch bản không còn — bỏ qua.'];
        }

        $projectId = (string) $stage->project_id;

        if ($stage->stage === PlanningStageName::SCRIPT_IDEAS->value) {
            [$ideas, $reason] = $this->ideas->execute($stage, $token);

            if ($reason === 'requeued') {
                return [$ideas, $reason];
            }

            $stored = $this->stages->findStage($stageId);

            if ($stored === null || $stored->status !== VideoPlanningStageStatus::SUCCEEDED->value) {
                return [$ideas, $reason];
            }

            return $this->resumeScript($stored);
        }

        $ideasStageId = $stage->input_json['source']['script_ideas_stage_id'] ?? null;
        $preparation = new ScriptPreparation($projectId, $this->inputs, is_string($ideasStageId) ? $ideasStageId : null);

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

    /** @return array{0: bool, 1: string} the newest ideas run reset when it waits or runs, otherwise the newest script run */
    public function reset(string $projectId): array
    {
        $latestIdeas = $this->ideas->latest($projectId);

        if ($latestIdeas !== null && in_array($latestIdeas->status, [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value], true)) {
            return $this->stageStore->resetLatest($projectId, PlanningStageName::SCRIPT_IDEAS, 'Chưa có lượt đề xuất ý tưởng nào.');
        }

        return $this->stageStore->resetLatest($projectId, PlanningStageName::SCRIPT, 'Chưa có lượt viết kịch bản nào.');
    }

    /** @return array<string, mixed> */
    /** @return array<string, mixed> */
    public function panelFromContext(AnchorReadContext $context, ?string $viewStageId): array
    {
        return $this->panel($context->projectId(), $viewStageId);
    }

    public function panel(string $projectId, ?string $viewStageId = null): array
    {
        // The page only reads: its source checks share one chain, so the approved design and sheet are read once for the whole panel.
        return ModelSheetService::readOnce(fn (): array => $this->panels->read($projectId, $viewStageId));
    }

    /**
     * @param  int  $graceSeconds  an ideas run that finished more recently is left to the worker that ran it
     * @return int how many script runs were queued: for every ideas run that passed its check and recorded the script step after it, the newest of its project, from which no script run was ever opened — its worker stopped between saving the ideas and queueing the script — the script is queued once under the operation of the ideas, which is never called again; nothing when runs are not queued
     */
    public function resumeAfterIdeas(int $limit, int $graceSeconds): int
    {
        if (! VideoQueues::enabled()) {
            return 0;
        }

        $queued = 0;

        foreach ($this->stages->findScriptIdeasAwaitingScript($limit, $graceSeconds, self::RESUME_WINDOW_SECONDS) as $ideas) {
            [$script, $reason] = $this->resumeScript($ideas);

            if ($script !== null && $script->stage === PlanningStageName::SCRIPT->value) {
                $queued++;
            } else {
                Log::info('script: the script step after an ideas run was not queued', ['ideas_stage_id' => (string) $ideas->id, 'reason' => $reason]);
            }
        }

        return $queued;
    }

    /**
     * @param  VideoPlanningStage  $ideas  a succeeded script_ideas run, read with its input and output
     * @return array{0: ?VideoPlanningStage, 1: string} the script step the ideas run recorded after it, opened under the operation of the ideas run: a request sent twice, a job delivered again and the recovery pass open it once, and the ideas step is never called again
     */
    private function resumeScript(VideoPlanningStage $ideas): array
    {
        $metadata = PlanningStageStore::metadataOf(is_array($ideas->input_json) ? $ideas->input_json : null);

        if (($metadata['then_stage'] ?? null) !== PlanningStageName::SCRIPT->value) {
            return [$ideas, 'ok'];
        }

        $projectId = (string) $ideas->project_id;
        $operationId = (string) ($metadata['operation_id'] ?? '');
        $requester = is_array($metadata['requested_by'] ?? null) ? $metadata['requested_by'] : null;

        if ($this->stages->findStageByOperation($projectId, PlanningStageName::SCRIPT, $operationId) === null) {
            $problem = $this->resumeProblem($projectId, $ideas);

            if ($problem !== null) {
                return [null, $problem];
            }
        }

        return $this->scriptFromIdeas($projectId, $ideas, $operationId, $requester, true);
    }

    /**
     * @return ?string why the script step after a saved ideas run is not opened on its own: the ideas are no longer the newest of the project, or a script run of any status, waiting, running, failed or finished, was already opened from them — what follows it is the user's to decide; null when it may be opened
     */
    private function resumeProblem(string $projectId, VideoPlanningStage $ideas): ?string
    {
        if ((string) $this->ideas->latest($projectId)?->id !== (string) $ideas->id) {
            return 'Bộ ý tưởng rev '.$ideas->planning_revision.' đã có bộ mới hơn — không viết kịch bản từ bộ cũ.';
        }

        if ($this->stages->findScriptRunsFromIdeas($projectId, (string) $ideas->id)->isNotEmpty()) {
            return 'Bộ ý tưởng rev '.$ideas->planning_revision.' đã có lượt viết kịch bản — không tự mở thêm; bước tiếp theo do người dùng chọn.';
        }

        return null;
    }

    /**
     * @param  PlanningStageName  $otherStage  the other stage of Phase 4: the one the run about to open does not claim itself
     * @return \Closure(array<string, mixed>): ?string read under the project lock before the claim: a run of the other stage of Phase 4 that waits or runs for another operation refuses the run, so two operations never run Phase 4 at once; the steps of one operation pass
     */
    private function oneOperationAtATime(string $projectId, string $operationId, PlanningStageName $otherStage): \Closure
    {
        return function () use ($projectId, $operationId, $otherStage): ?string {
            $live = $this->stages->findOpenStages($projectId, $otherStage)->first(static fn (VideoPlanningStage $row): bool => self::live($row) && self::operationOf($row) !== $operationId);

            return $live === null ? null : self::busy($live);
        };
    }

    /**
     * @return \Closure(?VideoPlanningStage, string, array<string, mixed>): ?array{0: ?VideoPlanningStage, 1: string} a claim refused because a run of the same stage waits or runs for another operation is refused plainly, never answered with that run as if it were the result of this one
     */
    private static function notAnotherOperation(string $operationId): \Closure
    {
        return static function (?VideoPlanningStage $stage, string $reason) use ($operationId): ?array {
            if ($reason !== 'claimed_by_other' || $stage === null || self::operationOf($stage) === $operationId) {
                return null;
            }

            return [null, self::busy($stage)];
        };
    }

    private static function live(VideoPlanningStage $stage): bool
    {
        return $stage->claim_token !== null && (
            $stage->status === VideoPlanningStageStatus::PENDING->value
            || ($stage->status === VideoPlanningStageStatus::RUNNING->value && $stage->lease_expires_at?->isFuture() === true)
        );
    }

    private static function operationOf(VideoPlanningStage $stage): ?string
    {
        $operationId = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['operation_id'] ?? null;

        return is_string($operationId) ? $operationId : null;
    }

    private static function busy(VideoPlanningStage $stage): string
    {
        return 'Đang có một thao tác Phase 4 khác chờ hoặc chạy ('.($stage->stage === PlanningStageName::SCRIPT_IDEAS->value ? 'đề xuất ý tưởng' : 'viết kịch bản').' rev '.$stage->planning_revision.') — không mở thêm lượt; đợi lượt đó xong rồi tải lại trang.';
    }

    /**
     * @param  bool  $newIdeas  true opens a new set of ideas; false reuses a stored set whose every input still matches
     * @param  ?array{id: string, name: string}  $requester
     * @return array{0: ?VideoPlanningStage, 1: string} the script run, or the ideas run while it waits in the queue; null with the reason when the ideas step failed, so the script step is never called
     */
    private function ideasThenScript(string $projectId, bool $newIdeas, string $operationId, ?array $requester): array
    {
        [$ideas, $reason] = $this->ideas->run(
            $projectId,
            $newIdeas,
            $operationId,
            $requester,
            $this->oneOperationAtATime($projectId, $operationId, PlanningStageName::SCRIPT),
            self::notAnotherOperation($operationId),
        );

        if ($ideas === null) {
            return [null, $reason];
        }

        if ($reason === 'queued' || $ideas->status !== VideoPlanningStageStatus::SUCCEEDED->value) {
            return [$ideas, 'queued'];
        }

        return $this->scriptFromIdeas($projectId, $ideas, $operationId, $requester);
    }

    /**
     * @param  ?array{id: string, name: string}  $requester
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    private function continueFailedStep(string $projectId, string $operationId, ?array $requester): array
    {
        $latestIdeas = $this->ideas->latest($projectId);

        if ($latestIdeas === null || $latestIdeas->status === VideoPlanningStageStatus::FAILED->value) {
            return $this->ideasThenScript($projectId, false, $operationId, $requester);
        }

        if ($latestIdeas->status !== VideoPlanningStageStatus::SUCCEEDED->value) {
            return [null, 'Lượt đề xuất ý tưởng rev '.$latestIdeas->planning_revision.' đang chờ hoặc đang chạy — đợi xong rồi tải lại trang.'];
        }

        return $this->scriptFromIdeas($projectId, $latestIdeas, $operationId, $requester);
    }

    /**
     * @param  VideoPlanningStage  $ideas  a succeeded script_ideas run, read with its output
     * @param  ?array{id: string, name: string}  $requester
     * @param  bool  $resumed  true when no user asked for it now: a request or job that chains the step the ideas recorded, or the recovery pass
     * @return array{0: ?VideoPlanningStage, 1: string} the script run written from those ideas; nothing is called when their stored answer did not pass its check
     */
    private function scriptFromIdeas(string $projectId, VideoPlanningStage $ideas, string $operationId, ?array $requester, bool $resumed = false): array
    {
        $problem = ScriptIdeaService::problem($ideas);

        if ($problem !== null) {
            return [null, $problem.' Không gọi bước viết kịch bản; bấm "Tạo hướng ý tưởng mới" để đề xuất lại.'];
        }

        return $this->writeScript($projectId, (string) $ideas->id, false, $operationId, $requester, $resumed ? $ideas : null);
    }

    /**
     * @param  ?string  $ideasStageId  the ideas the script is written from; null for a release whose Phase 4 is one call
     * @param  ?array{id: string, name: string}  $requester
     * @param  ?VideoPlanningStage  $resumedFrom  the ideas run whose recorded step is opened without a user asking for it now: under the project lock, before the claim, it must still be the newest ideas of the project with no script run of any status opened from it, besides no other operation of Phase 4 waiting or running
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    private function writeScript(string $projectId, ?string $ideasStageId, bool $regenerate, string $operationId, ?array $requester, ?VideoPlanningStage $resumedFrom = null): array
    {
        $preparation = new ScriptPreparation($projectId, $this->inputs, $ideasStageId);
        $oneOperation = $ideasStageId === null ? null : $this->oneOperationAtATime($projectId, $operationId, PlanningStageName::SCRIPT_IDEAS);
        $guard = $resumedFrom === null || $oneOperation === null ? $oneOperation : function (array $run) use ($projectId, $resumedFrom, $oneOperation): ?string {
            return $this->resumeProblem($projectId, $resumedFrom) ?? $oneOperation($run);
        };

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
            guard: $guard,
            refusal: $ideasStageId === null ? null : self::notAnotherOperation($operationId),
        );
    }
}
