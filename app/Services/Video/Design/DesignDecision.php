<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use App\Video\YachtDesign\DesignRunPolicy;

/**
 * What the stored design and a prepared run allow, read from the rows as they are now: whether a design is created,
 * regenerated, kept or locked, and whether a design was written from a given input. No model call and no write.
 */
final class DesignDecision
{
    public function __construct(
        private readonly DesignApprovalLock $approval,
        private readonly PlanningStageStore $stageStore,
        private readonly DesignAnswer $answers,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @param  ?array{input: array<string, mixed>, payload: string}  $run
     * @return array{design: ?VideoPlanningStage, locked: bool, exact: bool, integrity_error: ?string, changes: array{design: list<string>, next_sheet: list<string>, next_run: list<string>, payload_unread: bool}, history_unverified: bool, evaluated: ?array{0: ?object, 1: array<string, mixed>}, create: bool, regenerate: bool, status: string}
     */
    public function of(string $projectId, ?array $run): array
    {
        return $this->forWorkflow($projectId, $run, DesignInputBuilder::workflowOf($this->projects->getById($projectId)), false);
    }

    /**
     * @param  ?array<string, mixed>  $run
     * @param  bool  $live  check a design of the current input again with the current code, as the page does; the claim leaves that to its force closure
     * @return array{design: ?VideoPlanningStage, locked: bool, exact: bool, integrity_error: ?string, changes: array{design: list<string>, next_sheet: list<string>, next_run: list<string>, payload_unread: bool}, history_unverified: bool, evaluated: ?array{0: ?object, 1: array<string, mixed>}, create: bool, regenerate: bool, status: string}
     */
    public function forWorkflow(string $projectId, ?array $run, string $workflow, bool $live): array
    {
        $design = $this->approval->currentDesign($projectId);
        $locked = $design !== null && $this->approval->approves($projectId, $design);
        $exact = $design !== null && $run !== null && $this->sameInput($design, $run['input']);
        $integrity = $design === null ? null : $this->approval->integrityProblem($projectId, $design, $workflow);
        $check = $design === null ? [] : $this->approval->checkOf($design);
        $usable = $integrity === null && MotoCheckRules::usable($check);
        $clean = ($check['warnings'] ?? []) === [];
        $evaluated = null;

        if ($exact && $live && ! $locked) {
            $evaluated = $this->answers->evaluate((string) ($design->output_json['raw_text'] ?? ''), $run, DesignAnswer::manifestOf($design));
            $clean = MotoCheckRules::usable($evaluated[1]) && $evaluated[1]['warnings'] === [];
            $usable = $integrity === null && $clean;
        }

        $stored = $design === null || $exact ? null : self::payloadOf($this->stageStore->snapshotOf((string) $design->id));
        $changes = $design === null || $run === null ? DesignRunPolicy::NO_CHANGES : DesignRunPolicy::changes(is_array($design->input_json) ? $design->input_json : [], $run['input'], $stored, (string) $run['payload']);

        return [
            'design' => $design,
            'locked' => $locked,
            'exact' => $exact,
            'integrity_error' => $integrity,
            'changes' => $changes,
            'history_unverified' => $design !== null && ! $exact && $stored === null,
            'evaluated' => $evaluated,
        ] + DesignRunPolicy::decide($run !== null, $design !== null, $locked, $exact, $usable, $clean, $changes);
    }

    /**
     * @param  array<string, mixed>  $input  the input of the prepared run
     * @return bool the design was written from this input: a run of the model by its own input hash, a hand revision by the input of the run it revises
     */
    public function sameInput(VideoPlanningStage $design, array $input): bool
    {
        $wanted = $this->stageStore->inputHash($input);

        if (hash_equals((string) $design->input_hash, $wanted)) {
            return true;
        }

        $stored = is_array($design->input_json) ? $design->input_json : [];

        return is_string($stored['revision_of'] ?? null) && hash_equals($this->stageStore->inputHash(DesignRunPolicy::sourceInput($stored)), $wanted);
    }

    /** @return ?string the payload a stored request snapshot kept */
    private static function payloadOf(?string $snapshot): ?string
    {
        $decoded = $snapshot === null ? null : json_decode($snapshot, true);

        return is_array($decoded) && is_string($decoded['payload'] ?? null) ? $decoded['payload'] : null;
    }
}
