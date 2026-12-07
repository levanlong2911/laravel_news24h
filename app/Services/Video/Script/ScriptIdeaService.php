<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Video\SpecStageRunner;
use App\Video\Llm\LlmClient;
use App\Video\Moto\MotoCheckRules;

/**
 * The first step of a two-step Phase 4: one call that proposes three ideas (stage script_ideas), run by SpecStageRunner
 * like every planning step and stored with ScriptAnswer::output(). It never calls the writing step; ScriptService does,
 * once this step stored its answer and the answer passed its check.
 */
final class ScriptIdeaService
{
    /** @var string the step of RunPlanningStageJob; stored in queued jobs, so it never changes */
    public const STEP = 'script_ideas';

    private const LABEL = 'đề xuất ý tưởng kịch bản';

    private const LOG = 'script_ideas';

    public function __construct(
        private readonly SpecStageRunner $runner,
        private readonly ScriptInputBuilder $inputs,
        private readonly ScriptAnswer $answers,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
    ) {}

    /**
     * @param  bool  $regenerate  true opens a new set of ideas even when a succeeded run of the same input exists
     * @param  ?array{id: string, name: string}  $requester
     * @param  ?\Closure(array<string, mixed>): ?string  $guard  read under the project lock before the claim; a text refuses the run
     * @param  ?\Closure(?VideoPlanningStage, string, array<string, mixed>): ?array{0: ?VideoPlanningStage, 1: string}  $refusal  the answer to a refused claim
     * @return array{0: ?VideoPlanningStage, 1: string} reason queued|cached|replayed|ok, or why nothing ran
     */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester, ?\Closure $guard = null, ?\Closure $refusal = null): array
    {
        $preparation = new ScriptPreparation($projectId, $this->inputs);

        return $this->runner->submit(
            step: self::STEP,
            projectId: $projectId,
            name: PlanningStageName::SCRIPT_IDEAS,
            prepare: $preparation->prepareIdeas(...),
            regenerate: $regenerate,
            operationId: $operationId,
            llm: $this->llm,
            output: $this->answers->output(...),
            label: self::LABEL,
            log: self::LOG,
            requester: $requester,
            guard: $guard,
            refusal: $refusal,
        );
    }

    /**
     * @param  VideoPlanningStage  $stage  the queued script_ideas run, read with its input
     * @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it; it is prepared again with the story history it pinned when it was queued
     */
    public function execute(VideoPlanningStage $stage, string $token): array
    {
        $preparation = new ScriptPreparation((string) $stage->project_id, $this->inputs, null, is_array($stage->input_json) ? $stage->input_json : []);

        return $this->runner->execute(
            stageId: (string) $stage->id,
            token: $token,
            prepare: $preparation->prepareIdeas(...),
            llm: $this->llm,
            output: $this->answers->output(...),
            label: self::LABEL,
            log: self::LOG,
        );
    }

    /**
     * @return ?string why the stored answer of a script_ideas run cannot be written from: a run that did not succeed, a status fail, a schema violation, an error or a requirement of its check; null when the writing step may read it
     */
    public static function problem(VideoPlanningStage $stage): ?string
    {
        $check = is_array($stage->output_json['check'] ?? null) ? $stage->output_json['check'] : [];

        if ($stage->status !== VideoPlanningStageStatus::SUCCEEDED->value) {
            return 'Lượt đề xuất ý tưởng rev '.$stage->planning_revision.' chưa chạy xong.';
        }

        if (($check['status'] ?? null) === 'ok' && MotoCheckRules::usable($check)) {
            return null;
        }

        $reasons = [
            ...(is_string($check['error'] ?? null) ? [$check['error']] : []),
            ...array_map('strval', (array) ($check['schema'] ?? [])),
            ...array_map('strval', (array) ($check['issues'] ?? [])),
            ...array_map('strval', (array) ($check['requirements'] ?? [])),
        ];

        return 'Bộ ý tưởng rev '.$stage->planning_revision.' chưa đạt kiểm tra'.($reasons === [] ? '' : ': '.implode('; ', $reasons)).'.';
    }

    /** @return ?VideoPlanningStage the newest script_ideas run of the project, of any status */
    public function latest(string $projectId): ?VideoPlanningStage
    {
        return $this->stages->findLatestStageOfKind($projectId, PlanningStageName::SCRIPT_IDEAS);
    }
}
