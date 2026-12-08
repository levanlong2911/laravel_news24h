<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Script\CheckedWorkflow;
use App\Video\Script\StructureChecked;

/**
 * The answer of the first step of a two-step Phase 4 (stage script_ideas): three directions in moto-script-ideas-v1,
 * held to the one schema its run sent (ChecksJsonStructure) and then to MotoScriptIdeasCheck. Its input is prepared by
 * ScriptInputBuilder from the film subject MotoScript selects; this class only reads and checks the answer.
 */
final class MotoScriptIdeas implements CheckedWorkflow, StructureChecked
{
    use ChecksJsonStructure;

    /** @var string the projection an ideas answer stores beside it: the ids of its ideas, which the writing step pins */
    public const PROJECTION_VERSION = 'moto-script-ideas-ids-v1';

    public function format(): string
    {
        return MotoContract::SCRIPT_IDEAS_FORMAT;
    }

    public function checkVersion(): string
    {
        return MotoScriptIdeasCheck::VERSION;
    }

    public function projectionVersion(): string
    {
        return self::PROJECTION_VERSION;
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return MotoScriptIdeasCheck::evaluate($response, $context, $schema);
    }

    /** @return array{version: string, idea_ids: list<string>} */
    public function derive(array $document, array $context): array
    {
        return ['version' => self::PROJECTION_VERSION, 'idea_ids' => MotoScriptIdeasCheck::ideaIds($document)];
    }
}
