<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\AiPhase;
use App\Models\AiPhaseSchema;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\AiPhaseRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use Illuminate\Support\Collection;

final class AnchorAiPhaseRepository extends AiPhaseRepository
{
    use ReadsAnchorContext;

    private const AREA = 'phases';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findPhase(?string $phaseId): ?AiPhase
    {
        if ($phaseId === null) {
            return null;
        }

        $phase = $this->loaded($phaseId);

        return $phase === null ? $this->fallback(__FUNCTION__, $phaseId, func_get_args()) : $this->copy($phase);
    }

    public function findPhaseOrFail(?string $phaseId): AiPhase
    {
        $phase = $this->loaded($phaseId);

        return $phase === null ? $this->fallback(__FUNCTION__, (string) $phaseId, func_get_args()) : $this->copy($phase);
    }

    public function findPhasesByIds(array $phaseIds): Collection
    {
        $ids = self::normalizeIds($phaseIds);
        $phases = collect($ids)->map(fn (string $id): ?AiPhase => $this->loaded($id));

        if ($phases->contains(null)) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return $phases->map(fn (AiPhase $phase): AiPhase => $this->copy($phase))->values();
    }

    public function findRevisionsOfPhase(string $categoryId, string $workflow, string $phaseCode): array
    {
        $rows = $this->anchor->phaseRevisions($categoryId, $workflow, $phaseCode);

        return $rows === null
            ? $this->fallback(__FUNCTION__, $phaseCode, func_get_args())
            : $rows->map(fn (AiPhase $phase): AiPhase => $this->copy($phase))->values()->all();
    }

    public function findCurrentRevisions(string $categoryId, string $workflow, string $phaseCode): Collection
    {
        $rows = $this->anchor->phaseRevisions($categoryId, $workflow, $phaseCode);

        return $rows === null
            ? $this->fallback(__FUNCTION__, $phaseCode, func_get_args())
            : $rows->filter(static fn (AiPhase $phase): bool => (bool) $phase->is_current)->map(fn (AiPhase $phase): AiPhase => $this->copy($phase))->values();
    }

    public function findSchemaLinksWithSchemas(AiPhase $phase): Collection
    {
        $links = $this->anchor->schemaLinksOf((string) $phase->id);

        if ($links === null) {
            return $this->fallback(__FUNCTION__, (string) $phase->id, func_get_args());
        }

        return $links->map(static function (AiPhaseSchema $link): AiPhaseSchema {
            $schema = $link->getRelation('schema');

            return self::copyModel($link)->setRelation('schema', $schema === null ? null : self::copyModel($schema));
        })->values();
    }

    private function loaded(?string $phaseId): ?AiPhase
    {
        $phase = $this->anchor->phase($phaseId);

        return $phase !== null && (int) $phase->anchor_content === 1 ? $phase : null;
    }

    private function copy(AiPhase $phase): AiPhase
    {
        return (new AiPhase)->newFromBuilder(array_diff_key($phase->getRawOriginal(), ['anchor_content' => true]));
    }
}
