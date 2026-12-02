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

        if ($supported) {
            try {
                $run = $this->inputs->build($projectId);
            } catch (\Throwable $e) {
                $runError = $e->getMessage();
            }
        }

        $stages = $this->stages->findListedScriptRuns($projectId);
        $latest = $stages->first();
        $served = $run !== null && $this->stageStore->hasSucceededForProject($projectId, PlanningStageName::SCRIPT, $run['input']);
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
            'brief_form' => $briefForm,
            'operation_id' => (string) Str::uuid(),
            'running' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest !== null && $latest->status === VideoPlanningStageStatus::PENDING->value && $latest->claim_token !== null,
            'task' => PlanningStageStore::taskOf($latest),
            'stuck' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest !== null && $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'stream' => PlanningStageStore::streamOf($latest),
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
            ],
            'selection_version' => (int) ($selection['version'] ?? 0),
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

    /** @return array<string, string> the names of the rooms, zones, parts, systems, features and moments the stage's payload holds */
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
