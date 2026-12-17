<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\VideoReviewDecision;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoReviewDecisionRepository;
use App\Services\Video\Anchor\AnchorReadContext;

final class AnchorVideoReviewDecisionRepository extends VideoReviewDecisionRepository
{
    use ReadsAnchorContext;

    private const AREA = 'reviews';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findDecisionFor(string $projectId, ?string $decisionId, string $entityType, string $entityId): ?VideoReviewDecision
    {
        $decisions = $this->ownsProject($projectId) ? $this->anchor->reviewsOf($entityType, $entityId) : null;

        if ($decisions === null) {
            return $this->fallback(__FUNCTION__, $entityType.'|'.$entityId, func_get_args());
        }

        $decision = $decisionId === null ? null : $decisions->first(static fn (VideoReviewDecision $row): bool => (string) $row->id === $decisionId);

        return $decision === null ? null : self::copyModel($decision);
    }

    public function findApprovalFor(string $projectId, ?string $decisionId, string $entityType, string $entityId): ?VideoReviewDecision
    {
        $decisions = $this->ownsProject($projectId) ? $this->anchor->reviewsOf($entityType, $entityId) : null;

        if ($decisions === null) {
            return $this->fallback(__FUNCTION__, $entityType.'|'.$entityId, func_get_args());
        }

        $decision = $decisionId === null ? null : $decisions->first(static fn (VideoReviewDecision $row): bool => (string) $row->id === $decisionId && $row->decision === 'approved');

        return $decision === null ? null : self::copyModel($decision);
    }

    public function findLatestForEntity(string $entityType, string $entityId): ?VideoReviewDecision
    {
        $decisions = $this->anchor->reviewsOf($entityType, $entityId);

        if ($decisions === null) {
            return $this->fallback(__FUNCTION__, $entityType.'|'.$entityId, func_get_args());
        }

        $decision = $decisions->first();

        return $decision === null ? null : self::copyModel($decision);
    }
}
