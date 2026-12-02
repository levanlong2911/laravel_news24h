<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\ShotSourceService;
use RuntimeException;

/**
 * The approved shot plan a 3D export checks its plan against, read through ShotSourceService::approvedSource() (never "latest
 * succeeded"), with the planning revision of its stage. A seam of its own so a test can give an approved plan without building the
 * whole chain of approvals that precedes it.
 */
class Moto3DShotSource
{
    public function __construct(private readonly ShotSourceService $shots) {}

    /**
     * @return array{stage_id: string, revision: int, token: array<string, mixed>, plan: array<string, mixed>} the approved shot plan of the project
     *
     * @throws RuntimeException when no shot plan is approved or it is no longer valid
     */
    public function approved(string $projectId): array
    {
        $approved = $this->shots->approvedSource($projectId);
        $stage = $this->shots->shotStage($projectId, (string) $approved['stage_id']) ?? throw new RuntimeException('Kế hoạch shot đã duyệt không còn hoặc không thuộc dự án.');

        return ['stage_id' => (string) $approved['stage_id'], 'revision' => (int) $stage->planning_revision, 'token' => (array) $approved['token'], 'plan' => (array) $approved['plan']];
    }
}
