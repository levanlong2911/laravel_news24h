<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Services\Video\DesignApprovalLock;
use RuntimeException;

/**
 * One queued Phase 3 run a worker took: it is prepared again from the sources as they are when the worker runs it; a
 * design approved meanwhile stops it before any model call.
 */
final class DesignQueuedRun
{
    public function __construct(
        private readonly string $projectId,
        private readonly DesignInputBuilder $inputs,
        private readonly DesignApprovalLock $approval,
    ) {}

    /** @return array<string, mixed> the queued run prepared for the worker */
    public function prepare(): array
    {
        if ($this->approval->holds($this->projectId)) {
            throw new RuntimeException(DesignApprovalLock::MESSAGE);
        }

        return $this->inputs->build($this->inputs->project($this->projectId));
    }
}
