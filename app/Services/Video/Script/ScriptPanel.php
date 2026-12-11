<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the anchor page shows of Phase 4: whether a run may be written or rewritten, the list of runs, the run shown
 * with its check and document, the selection and the brief form. Reads only; only the shown run and an open latest run
 * are read whole.
 */
final class ScriptPanel
{
    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly ScriptInputBuilder $inputs,
        private readonly PlanningStageStore $stageStore,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /** @return array<string, mixed> */
    public function read(string $projectId, ?string $viewStageId): array
    {
        $run = null;
        $runError = null;
        $supported = true;

        try {
            $this->sources->workflowFor($projectId);
        } catch (RuntimeException $e) {
            $supported = false;
            $runError = $e->getMessage();
        }

        $twoStep = false;
        $estimate = null;
        $latestIdeas = null;
        $historyFromRevision = null;
        $preview = null;

        if ($supported) {
            try {
                $twoStep = $this->inputs->twoStep($projectId);
                $latestIdeas = $twoStep ? $this->stages->findLatestStageOfKind($projectId, PlanningStageName::SCRIPT_IDEAS) : null;

                if ($twoStep) {
                    $preview = $this->inputs->buildIdeasPreview($projectId, $latestIdeas);
                    $run = $preview['run'];
                    $historyFromRevision = $preview['history_from_revision'];
                    $estimate = $this->inputs->estimate($projectId, $run);
                } else {
                    $run = $this->inputs->build($projectId);
                }
            } catch (\Throwable $e) {
                $runError = $e->getMessage();
            }
        }

        $stages = $this->stages->findListedScriptRuns($projectId);
        $latest = $stages->first();
        $served = ! $twoStep && $run !== null && $this->stageStore->hasSucceededForProject($projectId, PlanningStageName::SCRIPT, $run['input']);
        $ideasOpen = $latestIdeas !== null && in_array($latestIdeas->status, [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value], true);
        $selection = $this->sources->selection($projectId);
        $succeeded = $stages->where('status', VideoPlanningStageStatus::SUCCEEDED->value);
        // The run the page shows is chosen from the list as before: the one asked for, else the selected one, else the newest that succeeded.
        $shown = ($viewStageId === null ? null : $succeeded->firstWhere('id', $viewStageId))
            ?? ($selection === null ? null : $succeeded->firstWhere('id', $selection['stage_id']))
            ?? $succeeded->first();
        // Only that run is read whole, and the latest one when it has not succeeded: its task and progress are kept in its input.
        $open = $latest !== null && $latest->status !== VideoPlanningStageStatus::SUCCEEDED->value;
        $whole = array_values(array_unique(array_filter([$shown?->id, $open ? $latest->id : null])));
        $rows = $whole === [] ? collect() : $this->stages->findStagesForProject($projectId, $whole)->keyBy('id');
        $shown = $shown === null ? null : $rows->get($shown->id);
        $latest = $open ? ($rows->get($latest->id) ?? $latest) : $latest;
        $active = $ideasOpen ? $latestIdeas : $latest;
        $selected = null;

        if ($selection !== null) {
            try {
                // The page writes nothing: when the run it shows is the selected one, the row read for the page is the row the source check reads.
                $selected = $this->sources->approvedSource($projectId, $shown);
            } catch (RuntimeException $e) {
                $selected = ['error' => $e->getMessage()];
            }
        }

        $settings = $run['settings'] ?? null;
        // Whether a script may still be written from a stored ideas run is the check the script step makes before any model call
        // (ScriptInputBuilder::ideasRewriteProblem()); each ideas run is checked once per page, the newest one on the run the page already built.
        $rewriteProblems = [];
        $rewriteProblem = function (VideoPlanningStage $ideasStage) use ($projectId, $preview, &$rewriteProblems): ?string {
            $id = (string) $ideasStage->id;

            if (! array_key_exists($id, $rewriteProblems)) {
                $rewriteProblems[$id] = $this->inputs->ideasRewriteProblem($projectId, $ideasStage, $preview);
            }

            return $rewriteProblems[$id];
        };
        [$evaluation, $integrity] = $shown === null ? [[], null] : $this->sources->inspect($projectId, $shown);
        $briefForm = null;
        $sourceProblem = null;

        if ($supported) {
            $sourceProblem = $shown === null ? null : $this->sources->workflowFor($projectId)['adapter']->sourceProblem($projectId, (array) (PlanningStageStore::metadataOf(is_array($shown->input_json) ? $shown->input_json : null)['source'] ?? []));
            $defaults = $this->sources->workflowFor($projectId)['adapter']->settings();
            $override = $this->projects->findProject($projectId)?->metadata_json[ScriptBrief::KEY] ?? null;
            $briefForm = [
                'values' => (is_array($override) ? array_intersect_key($override, $defaults['brief']) : []) + $defaults['brief'],
                'custom' => is_array($override),
                'options' => $defaults['brief_options'],
            ];
        }
        $check = $integrity === null && is_array($evaluation['check'] ?? null) ? $evaluation['check'] : null;

        return [
            'run_error' => $runError,
            'can_run' => $run !== null && ! $served,
            'can_rewrite' => $run !== null && $served,
            'prompt' => $run === null ? null : 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision,
            'model' => $settings === null ? null : $settings['model'].' (effort '.$settings['effort'].')',
            'max_tokens' => $settings['max_tokens'] ?? null,
            'timeout_minutes' => $settings === null ? null : intdiv((int) $settings['timeout_seconds'], 60),
            'brief' => $run['metadata']['brief'] ?? null,
            'story_film' => $run['metadata']['context']['film'] ?? null,
            'brief_form' => $briefForm,
            'operation_id' => (string) Str::uuid(),
            'running' => $active !== null && $active->status === VideoPlanningStageStatus::RUNNING->value && $active->lease_expires_at?->isFuture() === true,
            'pending' => $active !== null && $active->status === VideoPlanningStageStatus::PENDING->value && $active->claim_token !== null,
            'task' => PlanningStageStore::taskOf($active),
            'stuck' => $active !== null && $active->status === VideoPlanningStageStatus::RUNNING->value && $active->lease_expires_at?->isFuture() !== true,
            'error' => $latest !== null && $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'stream' => PlanningStageStore::streamOf($active),
            'two_step' => $twoStep ? $this->twoStepState($projectId, $latestIdeas, $ideasOpen, $latest, $historyFromRevision, $estimate, $run, $rewriteProblem) : null,
            'history' => $stages->map(static fn (VideoPlanningStage $stage): array => [
                'id' => (string) $stage->id,
                'revision' => (int) $stage->planning_revision,
                'status' => $stage->status,
                'verdict' => self::listed($stage, 'listed_verdict'),
                'model_status' => self::listed($stage, 'listed_model_status'),
                'selected' => $selection !== null && $selection['stage_id'] === (string) $stage->id,
                'revision_of' => self::listed($stage, 'listed_revision_of'),
                'cost_usd' => $stage->cost_usd === null ? null : (float) $stage->cost_usd,
            ])->values()->all(),
            'selection' => $selection,
            'selected_revision' => $selection === null || $stages->firstWhere('id', $selection['stage_id']) === null ? null : (int) $stages->firstWhere('id', $selection['stage_id'])->planning_revision,
            'selected_error' => $selected['error'] ?? null,
            'shown' => $shown === null ? null : [
                'id' => (string) $shown->id,
                'revision' => (int) $shown->planning_revision,
                'revised' => self::revisionOf($shown),
                'source_problem' => $sourceProblem,
                'selected' => $selection !== null && $selection['stage_id'] === (string) $shown->id && ! isset($selected['error']),
                'integrity_error' => $integrity,
                'places' => $this->places($shown),
                'content_hash' => $integrity === null ? ($evaluation['content_hash'] ?? null) : null,
                'check' => $check,
                'stored_check' => array_intersect_key((array) ($shown->output_json['check'] ?? []), array_flip(['verdict', 'version', 'technical_schema'])),
                // The panel lays a script out field by field, so only an answer that holds its structure and says ok is laid out;
                // one that failed its schema, or says no script could be written (`data` is {}), shows its check and nothing more.
                'document' => $check !== null && $check['schema'] === [] && $check['status'] === 'ok' ? ($evaluation['document'] ?? null) : null,
                'approvable' => $check !== null && MotoCheckRules::usable($check) && $check['status'] === 'ok' && $sourceProblem === null,
                'tokens' => ['in' => (int) $shown->tokens_in, 'out' => (int) $shown->tokens_out],
                'cost_usd' => $shown->cost_usd === null ? null : (float) $shown->cost_usd,
                'model' => $shown->model,
                'provider_model' => $shown->provider_model,
                'ideas' => $this->ideasOfScript($projectId, $shown, $evaluation['document'] ?? null, $rewriteProblem),
                'duration' => self::durationOf($shown, $integrity === null ? ($evaluation['derived'] ?? null) : null),
                'has_requirements' => $check !== null && (array) ($check['requirements'] ?? []) !== [],
            ],
            'selection_version' => (int) ($selection['version'] ?? 0),
        ];
    }

    /**
     * @param  ?VideoPlanningStage  $latestIdeas  the newest script_ideas run, read with its input and output
     * @param  ?VideoPlanningStage  $latestScript  the newest script run
     * @param  ?int  $historyFromRevision  the ideas run whose pinned story history the estimate counts; null when it counts none
     * @param  ?array<string, mixed>  $estimate  ScriptInputBuilder::estimate()
     * @param  ?array<string, mixed>  $run  the ideas run the page previews (ScriptInputBuilder::buildIdeasPreview())
     * @param  callable(VideoPlanningStage): ?string  $rewriteProblem  why a script can no longer be written from a stored ideas run (ScriptInputBuilder::ideasRewriteProblem(), once per run)
     * @return array{progress: ?string, history_from_revision: ?int, continue: ?string, latest_ideas: ?array<string, mixed>, estimate: ?array<string, mixed>, ideas_model: ?string, writer_model: ?string, history_count: ?int, operation_ids: array<string, string>} what a two-step Phase 4 shows besides the runs of its script: the step that runs now, the step "continue" would run (ideas when the newest ideas failed, script when the newest ideas passed, still match the inputs of the ideas step now and no script was written from them or the newest one failed), the newest ideas — with why a script may no longer be written from them — and the estimate of one create
     */
    private function twoStepState(string $projectId, ?VideoPlanningStage $latestIdeas, bool $ideasOpen, ?VideoPlanningStage $latestScript, ?int $historyFromRevision, ?array $estimate, ?array $run, callable $rewriteProblem): array
    {
        $scriptOpen = $latestScript !== null && in_array($latestScript->status, [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value], true);
        $continue = null;
        $problem = null;
        $inputsProblem = null;

        if ($latestIdeas !== null && ! $ideasOpen && ! $scriptOpen) {
            if ($latestIdeas->status === VideoPlanningStageStatus::FAILED->value) {
                $continue = 'ideas';
            } elseif ($latestIdeas->status === VideoPlanningStageStatus::SUCCEEDED->value) {
                $problem = ScriptIdeaService::problem($latestIdeas);
                $inputsProblem = $problem === null ? $rewriteProblem($latestIdeas) : null;
                $written = $this->stages->findScriptRunsFromIdeas($projectId, (string) $latestIdeas->id)->first();

                if ($problem === null && $inputsProblem === null && ($written === null || $written->status === VideoPlanningStageStatus::FAILED->value)) {
                    $continue = 'script';
                }
            }
        }

        return [
            'progress' => match (true) {
                $ideasOpen => 'Đang đề xuất ý tưởng',
                $scriptOpen => 'Đang chọn ý tưởng và viết kịch bản',
                default => null,
            },
            'history_from_revision' => $historyFromRevision,
            'continue' => $continue,
            'latest_ideas' => $latestIdeas === null ? null : self::ideasSummary($latestIdeas) + [
                'problem' => $problem,
                'rewrite_problem' => $inputsProblem,
                'rewritable' => $latestIdeas->status === VideoPlanningStageStatus::SUCCEEDED->value && $problem === null && $inputsProblem === null,
            ],
            'estimate' => $estimate,
            'ideas_model' => $run === null ? null : $run['settings']['model'].($run['settings']['effort'] === null ? '' : ' (effort '.$run['settings']['effort'].')'),
            'writer_model' => $estimate === null ? null : (string) $estimate['writer']['model'],
            'history_count' => $run === null ? null : count((array) ($run['metadata']['history'] ?? [])),
            'operation_ids' => [
                ScriptService::MODE_CREATE => (string) Str::uuid(),
                ScriptService::MODE_CONTINUE => (string) Str::uuid(),
                ScriptService::MODE_NEW_IDEAS => (string) Str::uuid(),
                ScriptService::MODE_REWRITE_SCRIPT => (string) Str::uuid(),
            ],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $document  the answer of the shown script as its check read it
     * @param  callable(VideoPlanningStage): ?string  $rewriteProblem  why a script can no longer be written from a stored ideas run (ScriptInputBuilder::ideasRewriteProblem(), once per run)
     * @return ?array<string, mixed> the ideas run a script of a two-step release was written from, with the idea it chose, the cost of both calls and why a script may no longer be written from it; null for a script written in one call
     */
    private function ideasOfScript(string $projectId, VideoPlanningStage $shown, ?array $document, callable $rewriteProblem): ?array
    {
        $ideasStageId = is_array($shown->input_json) ? ($shown->input_json['source']['script_ideas_stage_id'] ?? null) : null;

        if (! is_string($ideasStageId)) {
            return null;
        }

        $ideasStage = $this->stages->findSucceededStageOfKind($projectId, $ideasStageId, PlanningStageName::SCRIPT_IDEAS);
        $selectedIdeaId = is_array($document) ? ($document['data']['story']['selected_idea_id'] ?? null) : null;

        if ($ideasStage === null) {
            return ['missing' => true, 'stage_id' => $ideasStageId, 'selected_idea_id' => $selectedIdeaId];
        }

        $summary = self::ideasSummary($ideasStage);
        $problem = ScriptIdeaService::problem($ideasStage);
        $inputsProblem = $problem === null ? $rewriteProblem($ideasStage) : null;

        return $summary + [
            'missing' => false,
            'rewrite_problem' => $inputsProblem,
            'rewritable' => $problem === null && $inputsProblem === null,
            'selected_idea_id' => $selectedIdeaId,
            'total_cost_usd' => (float) ($summary['cost_usd'] ?? 0) + (float) ($shown->cost_usd ?? 0),
        ];
    }

    /** @return array{id: string, revision: int, status: string, error: ?string, verdict: ?string, warnings: list<string>, model: ?string, provider_model: ?string, tokens: array{in: int, out: int}, cost_usd: ?float, ideas: list<array<string, mixed>>} a script_ideas run as the panel shows it, its ideas as its stored answer wrote them */
    private static function ideasSummary(VideoPlanningStage $ideasStage): array
    {
        return [
            'id' => (string) $ideasStage->id,
            'revision' => (int) $ideasStage->planning_revision,
            'status' => (string) $ideasStage->status,
            'error' => $ideasStage->error_message,
            'verdict' => is_string($ideasStage->output_json['check']['verdict'] ?? null) ? $ideasStage->output_json['check']['verdict'] : null,
            'warnings' => array_values(array_map('strval', (array) ($ideasStage->output_json['check']['warnings'] ?? []))),
            'model' => $ideasStage->model,
            'provider_model' => $ideasStage->provider_model,
            'tokens' => ['in' => (int) $ideasStage->tokens_in, 'out' => (int) $ideasStage->tokens_out],
            'cost_usd' => $ideasStage->cost_usd === null ? null : (float) $ideasStage->cost_usd,
            'ideas' => array_values(array_filter((array) ($ideasStage->output_json['document']['data']['ideas'] ?? []), 'is_array')),
        ];
    }

    /**
     * @param  ?array<string, mixed>  $derived  the timeline the shown run derived from its beats, as its check read it
     * @return ?array{film: array<string, mixed>, total_ms: int, design_assembly_ms: int, reveal_ride_ms: int} the film policy the run pinned and the actual lengths of its beats, for a moto-script-v4 run whose timeline could be derived; null otherwise
     */
    private static function durationOf(VideoPlanningStage $shown, ?array $derived): ?array
    {
        $film = PlanningStageStore::metadataOf(is_array($shown->input_json) ? $shown->input_json : null)['context']['film'] ?? null;

        if (! is_array($film) || ! is_array($derived) || ! isset($derived['total_duration_ms'])) {
            return null;
        }

        return [
            'film' => $film,
            'total_ms' => (int) $derived['total_duration_ms'],
            'design_assembly_ms' => (int) $derived['design_assembly_total_ms'],
            'reveal_ride_ms' => (int) $derived['reveal_ride_total_ms'],
        ];
    }

    /** @return mixed the value of a JSON text a listed run carries; null for a key the run does not have */
    private static function listed(VideoPlanningStage $stage, string $key): mixed
    {
        $json = $stage->getAttribute($key);

        return is_string($json) ? json_decode($json, true) : null;
    }

    /** @return ?array{revision: int, reason: string, changes: list<array<string, string>>} the run a hand revision revises, why and what it changed; null for a run of the model */
    private static function revisionOf(VideoPlanningStage $stage): ?array
    {
        $revision = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision'] ?? null;

        return is_array($revision) ? ['revision' => (int) $revision['of']['revision'], 'reason' => (string) $revision['reason'], 'changes' => array_values((array) $revision['changes'])] : null;
    }

    /** @return array<string, string> the names of the rooms, zones, parts, systems, features and moments the stage's payload holds, and of the parts and features of the film subject a moto-script-v4 run sent */
    private function places(VideoPlanningStage $stage): array
    {
        $payload = json_decode((string) $this->stageStore->payloadOf($stage), true);
        $lists = [
            (array) ($payload['yacht_bible']['rooms'] ?? []),
            (array) ($payload['yacht_bible']['exterior_zones'] ?? []),
            (array) ($payload['design']['parts'] ?? []),
            (array) ($payload['design']['systems'] ?? []),
            (array) ($payload['design']['features'] ?? []),
            (array) ($payload['design']['motorcycle']['signature_moments'] ?? []),
            (array) ($payload['film_subject']['part_index'] ?? []),
            (array) ($payload['film_subject']['visual_features'] ?? []),
        ];
        $places = [];

        foreach ($lists as $list) {
            foreach ($list as $place) {
                if (is_array($place) && is_string($place['id'] ?? null)) {
                    $places[$place['id']] = (string) ($place['name'] ?? $place['text'] ?? $place['description'] ?? '');
                }
            }
        }

        return $places;
    }
}
