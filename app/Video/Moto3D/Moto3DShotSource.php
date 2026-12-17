<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\ShotSourceService;
use RuntimeException;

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

    /**
     * @return array{stage_id: string, revision: int, token: array<string, mixed>, plan: array<string, mixed>} approved() as its run stored it, for a page that only shows it (ShotSourceService::storedSource())
     *
     * @throws RuntimeException when no shot plan is approved or the stored one is not the one approved
     */
    public function stored(string $projectId): array
    {
        return array_intersect_key($this->shots->storedSource($projectId), array_flip(['stage_id', 'revision', 'token', 'plan']));
    }
}
