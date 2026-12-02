<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Models\VideoPlanningStage;

/**
 * One queued QA run a worker took: it is prepared for the set the project would send now, never the one it was queued
 * with, so a set that changed or closed meanwhile stops it before any model call.
 */
final class ModelSheetQaQueuedRun
{
    /** @param \Closure(): VideoPlanningStage $currentSet the set the project would send to QA now; it throws when there is none */
    public function __construct(
        private readonly \Closure $currentSet,
        private readonly ModelSheetQaInputBuilder $inputs,
    ) {}

    /** @return array<string, mixed> the queued run prepared for the worker */
    public function prepare(): array
    {
        return $this->inputs->build(($this->currentSet)());
    }
}
