<?php

declare(strict_types=1);

namespace App\Services\Video\Design;

use App\Models\VideoPlanningStage;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Video\Moto\MotoContract;

/**
 * One Phase 3 run being sent: the steps StageQueue calls for it, as named methods, and what they share — the project
 * and whether the person chose the paid action that replaces a kept design. Made for one run and dropped after it.
 */
final class DesignSubmission
{
    public function __construct(
        private readonly string $projectId,
        private readonly bool $regenerate,
        private readonly DesignService $service,
        private readonly DesignInputBuilder $inputs,
        private readonly DesignAnswer $answers,
        private readonly DesignDnaService $dna,
    ) {}

    /** @return array<string, mixed> the run of the project now */
    public function prepare(): array
    {
        return $this->inputs->build($this->inputs->project($this->projectId));
    }

    /** @param array<string, mixed> $run @return bool whether "Thiết kế lại" replaces the design stored for the same input */
    public function shouldReplaceStoredRun(VideoPlanningStage $served, array $run): bool
    {
        return $this->service->mayReplace($served, $run, $this->regenerate);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return ?array{0: null, 1: string} the answer when a succeeded design of the same input fails RULE or keeps warnings; null keeps the default one
     */
    public function answerRefusedClaim(?VideoPlanningStage $stage, string $reason, array $run): ?array
    {
        return $reason === 'already_succeeded' && $stage !== null && $this->answers->replaceable($stage, $run)
            ? [null, 'Bản thiết kế đã lưu cho đúng DNA và prompt này chưa đạt kiểm RULE hoặc còn cảnh báo — bấm "Thiết kế lại" nếu muốn tạo bản mới. Không gọi model.']
            : null;
    }

    /** @param array<string, mixed> $run @return ?string read under the project lock: why the run may not open — what the stored design allows, or the Phase 2 contract it stands on */
    public function guardClaim(array $run): ?string
    {
        return $this->service->refusal($this->projectId, $run, $this->regenerate) ?? $this->dnaContractProblem($run);
    }

    /**
     * @param  array{input: array<string, mixed>}  $run  the prepared design run
     * @return ?string why the design run may not start: the Phase 2 contract of the DNA it stands on could not be kept with the project. Read under the project lock, in the transaction that opens the run, so the contract is pinned before the run exists and neither is written without the other; a design run of another workflow pins nothing. A project that has no design yet pins nothing and takes the Phase 2 revision its release lists
     */
    private function dnaContractProblem(array $run): ?string
    {
        if (! MotoContract::is($run['input']['workflow'] ?? null)) {
            return null;
        }

        $problem = $this->dna->pinContract($this->projectId, (string) ($run['input']['dna_stage_id'] ?? ''));

        return $problem === null ? null : 'không giữ được hợp đồng Phase 2 của DNA mà thiết kế dựng trên đó ('.$problem.') — chưa gửi lượt thiết kế.';
    }
}
