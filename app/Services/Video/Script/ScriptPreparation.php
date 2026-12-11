<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

/**
 * The prepare step of one Phase 4 run, sent or queued: it holds the project, so the runner calls a named method instead
 * of a closure. The run is prepared from the sources as they are when it is called, also when a worker takes it. For a
 * two-step release it also holds the ideas run the script is written from, or the stored input of a queued ideas run,
 * whose pinned story history the worker prepares it with again.
 */
final class ScriptPreparation
{
    /**
     * @param  ?string  $ideasStageId  the script_ideas run the script is written from; null for a release whose Phase 4 is one call
     * @param  ?array<string, mixed>  $pinnedIdeasInput  the stored input of a queued script_ideas run; null reads the story history as it is now
     */
    public function __construct(
        private readonly string $projectId,
        private readonly ScriptInputBuilder $inputs,
        private readonly ?string $ideasStageId = null,
        private readonly ?array $pinnedIdeasInput = null,
    ) {}

    /** @return array<string, mixed> the run of the project now */
    public function prepare(): array
    {
        return $this->inputs->build($this->projectId, $this->ideasStageId);
    }

    /** @return array<string, mixed> the run of the step that proposes the ideas, with the story history and the location history it pinned when it was queued */
    public function prepareIdeas(): array
    {
        return $this->inputs->buildIdeas(
            $this->projectId,
            $this->pinnedIdeasInput === null ? null : ScriptHistoryBuilder::pinnedOf($this->pinnedIdeasInput),
            $this->pinnedIdeasInput === null ? null : LocationHistoryBuilder::pinnedOf($this->pinnedIdeasInput),
        );
    }
}
