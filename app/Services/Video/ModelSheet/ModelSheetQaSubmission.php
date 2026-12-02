<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

use App\Models\VideoPlanningStage;

/**
 * One QA run of a model-sheet set being sent: the steps StageQueue calls for it, as named methods, and what they share —
 * the set and whether the person asked to run a stored answer that was not ready again. Made for one run.
 */
final class ModelSheetQaSubmission
{
    public function __construct(
        private readonly VideoPlanningStage $set,
        private readonly bool $retry,
        private readonly ModelSheetQaInputBuilder $inputs,
    ) {}

    /** @return array<string, mixed> the run of the set */
    public function prepare(): array
    {
        return $this->inputs->build($this->set);
    }

    /** @return bool whether "QA lại" replaces the run stored for the same input: only one whose answer is not ready */
    public function shouldReplaceStoredRun(VideoPlanningStage $served): bool
    {
        return $this->retry && ! ModelSheetQaService::ready($served);
    }

    /** @return ?array{0: ?VideoPlanningStage, 1: string} the answer when a succeeded run of the same input is not ready; null keeps the default one */
    public function answerRefusedClaim(?VideoPlanningStage $stage, string $reason): ?array
    {
        return $reason === 'already_succeeded' && ! ModelSheetQaService::ready($stage)
            ? [$stage, 'Lượt prompt đã lưu cho đúng nguồn này nhưng phản hồi chưa đọc được — bấm "QA lại" để chạy lượt mới. Không gọi Sonnet.']
            : null;
    }
}
