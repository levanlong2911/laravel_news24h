<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

/**
 * The prepare step of one Phase 4 run, sent or queued: it holds the project, so the runner calls a named method instead
 * of a closure. The run is prepared from the sources as they are when it is called, also when a worker takes it.
 */
final class ScriptPreparation
{
    public function __construct(
        private readonly string $projectId,
        private readonly ScriptInputBuilder $inputs,
    ) {}

    /** @return array<string, mixed> the run of the project now */
    public function prepare(): array
    {
        return $this->inputs->build($this->projectId);
    }
}
