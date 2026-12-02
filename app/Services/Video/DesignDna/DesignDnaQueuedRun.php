<?php

declare(strict_types=1);

namespace App\Services\Video\DesignDna;

use App\Models\VideoPlanningStage;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\PlanningStageStore;
use RuntimeException;

/**
 * One queued Phase 2 run a worker took: it is prepared again under the concept history and the contract it was queued
 * with, so what changed while it waited changes nothing; a design approved meanwhile stops it before any model call.
 */
final class DesignDnaQueuedRun
{
    public function __construct(
        private readonly VideoPlanningStage $stage,
        private readonly DesignDnaInputBuilder $inputs,
        private readonly DesignApprovalLock $approval,
    ) {}

    /** @return array<string, mixed> the queued run prepared for the worker */
    public function prepare(): array
    {
        if ($this->approval->holds((string) $this->stage->project_id)) {
            throw new RuntimeException(DesignApprovalLock::MESSAGE);
        }

        $input = is_array($this->stage->input_json) ? $this->stage->input_json : null;
        $history = $input === null ? null : ($input['concept_history_stage_ids'] ?? null);
        $queued = PlanningStageStore::metadataOf($input)['manifest'] ?? null;

        return $this->inputs->build($this->inputs->project((string) $this->stage->project_id), is_array($history) ? $history : null, null, is_array($queued) ? $queued : null);
    }
}
