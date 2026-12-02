<?php

namespace App\Services\Video;

use App\Services\Video\ModelSheet\ModelSheetService;
use Illuminate\Support\Str;
use Throwable;

/**
 * The block "Xem trước toàn timeline 3D" of the screen "Tham chiếu 3D", read only (block()). A part that cannot be read is its reason
 * alone, never an error page.
 */
final class MotionReferenceTimelineBlockService
{
    /**
     * @param  Video3DTimelineService  $video3DTimelineService  the timeline of the approved shot plan
     * @param  Video3DBatchService  $video3DBatchService  the run of the whole film
     */
    public function __construct(
        private readonly Video3DTimelineService $video3DTimelineService,
        private readonly Video3DBatchService $video3DBatchService,
    ) {}

    /**
     * The block read on its own, as its block reads it again after an action, in one chain of reads (ModelSheetService::readOnce()),
     * so every approved source is checked once for its two parts:
     * 1. timeline(): the timeline of the approved shot plan;
     * 2. blockOf(): the block with the run of the whole film.
     *
     * @return array{timeline: array<string, mixed>, batch: array<string, mixed>}
     */
    public function block(string $projectId): array
    {
        return ModelSheetService::readOnce(fn (): array => $this->blockOf($projectId, $this->timeline($projectId)));
    }

    /**
     * @param  array<string, mixed>  $timeline  Video3DTimelineService::timeline() read already, as the page reads it once for its summary and this block
     * @return array{timeline: array<string, mixed>, batch: array<string, mixed>} the block: that timeline and the run of the whole film (batch())
     */
    public function blockOf(string $projectId, array $timeline): array
    {
        return [
            'timeline' => $timeline,
            'batch' => $this->batch($projectId),
        ];
    }

    /** @return array<string, mixed> Video3DTimelineService::timeline(); when it cannot be read, a timeline that is not supported with the reason */
    private function timeline(string $projectId): array
    {
        try {
            return $this->video3DTimelineService->timeline($projectId);
        } catch (Throwable $e) {
            report($e);

            return ['supported' => false, 'error' => 'Không đọc được timeline 3D của dự án: '.$e->getMessage()];
        }
    }

    /** @return array<string, mixed> Video3DBatchService::panel(); when it cannot be read, a run that is not supported with the reason and nothing it can start */
    private function batch(string $projectId): array
    {
        try {
            return $this->video3DBatchService->panel($projectId);
        } catch (Throwable $e) {
            report($e);

            return [
                'supported' => false,
                'error' => 'Không đọc được lượt chạy cả phim 3D của dự án: '.$e->getMessage(),
                'batch' => null,
                'operation_id' => (string) Str::uuid(),
                'can_prepare' => false,
                'busy' => null,
            ];
        }
    }
}
