<?php

namespace App\Services\Video;

use Illuminate\Support\Str;
use Throwable;

/**
 * The block "Mô hình Moto 3D" of the screen "Tham chiếu 3D", read only (block()). A state that cannot be read is its reason alone,
 * never an error page.
 */
final class MotionReferenceModelBlockService
{
    /**
     * @param  Video3DModelService  $video3DModelService  the revisions of the 3D model
     * @param  Video3DRenderService  $video3DRenderService  where the background export of a revision stands
     */
    public function __construct(
        private readonly Video3DModelService $video3DModelService,
        private readonly Video3DRenderService $video3DRenderService,
    ) {}

    /**
     * The block, in two steps:
     * 1. panel(): Video3DModelService::panel();
     * 2. for the revision in use and the newest revision, where its background export stands (Video3DRenderService::modelExportState()).
     *
     * @return array<string, mixed> the panel with exports: the export state by revision id
     */
    public function block(string $projectId): array
    {
        $panel = $this->panel($projectId);
        $exports = [];

        foreach (array_filter([$panel['in_use'], $panel['latest']], 'is_array') as $revision) {
            $exports[(string) $revision['id']] = $this->video3DRenderService->modelExportState($projectId, (string) $revision['id']);
        }

        return $panel + ['exports' => $exports];
    }

    /** @return array<string, mixed> Video3DModelService::panel(); when it cannot be read, a panel that is not supported with the reason and nothing it can build */
    private function panel(string $projectId): array
    {
        try {
            return $this->video3DModelService->panel($projectId);
        } catch (Throwable $e) {
            report($e);

            return [
                'supported' => false,
                'error' => 'Không đọc được trạng thái Mô hình Moto 3D: '.$e->getMessage(),
                'sources' => null,
                'in_use' => null,
                'latest' => null,
                'revisions' => [],
                'can_build_from_design' => false,
                'build_problems' => [],
                'operation_id' => (string) Str::uuid(),
            ];
        }
    }
}
