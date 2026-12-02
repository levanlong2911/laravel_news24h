<?php

declare(strict_types=1);

namespace App\Services\Video\DesignDna;

use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Video\Moto\MotoPipelineRelease;

/**
 * One Phase 2 run being sent: the steps StageQueue calls for it, as named methods, and what they share — the project,
 * whether a stored DNA may be replaced, and the project read under the claim lock. Made for one run and dropped after
 * it, so two runs never share this state.
 */
final class DesignDnaSubmission
{
    /** the project as guardClaim() read it under the claim lock, which keepRelease() writes the release on */
    private ?VideoProject $held = null;

    /**
     * @param  ?VideoProject  $loaded  that project when the request already read it, with its article and category: the run is prepared from it and it is not read again
     */
    public function __construct(
        private readonly string $projectId,
        private readonly bool $regenerate,
        private readonly ?VideoProject $loaded,
        private readonly DesignDnaService $service,
        private readonly DesignDnaInputBuilder $inputs,
        private readonly DesignDnaAnswer $answers,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /** @return array<string, mixed> the run to send: prepared from the project the request read when it is the same one, under the release it would keep */
    public function prepare(): array
    {
        $loaded = $this->loaded;
        $project = $loaded !== null && (string) $loaded->id === $this->projectId && $loaded->article !== null ? $loaded : $this->inputs->project($this->projectId);
        $release = $this->inputs->release($project);

        return $this->inputs->build($release === null ? $project : DesignDnaInputBuilder::under($project, $release), release: $release);
    }

    /** @param array<string, mixed> $run @return bool whether "Tạo lại DNA" replaces the DNA already stored for the same input: only one that failed its technical check */
    public function shouldReplaceStoredRun(VideoPlanningStage $served, array $run): bool
    {
        return $this->regenerate && $this->answers->replaceable($served, $run);
    }

    /**
     * @param  array<string, mixed>  $run
     * @return ?array{0: null, 1: string} the answer when a succeeded DNA of the same input failed its technical check; null keeps the default one
     */
    public function answerRefusedClaim(?VideoPlanningStage $stage, string $reason, array $run): ?array
    {
        return $reason === 'already_succeeded' && $stage !== null && $this->answers->replaceable($stage, $run)
            ? [null, 'DNA đã lưu cho đúng Phase 1 và prompt này chưa đạt kiểm kỹ thuật — bấm "Tạo lại DNA" để tạo bản mới. Không gọi model.']
            : null;
    }

    /** @param array<string, mixed> $run @return ?string read under the project lock: why the run may not open — the approved design, or a release or contract moved since it was prepared */
    public function guardClaim(array $run): ?string
    {
        return $this->service->refusal($this->projectId) ?? $this->moved($run);
    }

    /** @param array<string, mixed> $run inside the claim: the release the run was prepared under is kept on the project as guardClaim() read it */
    public function keepRelease(array $run): void
    {
        if ($this->held !== null && is_string($run['release'] ?? null) && ($metadata = MotoPipelineRelease::withRelease($this->held, $run['release'])) !== null) {
            $this->projects->saveLockedMetadata($this->held, $metadata);
        }
    }

    /**
     * Reads the project as it is stored now, inside the claim transaction under its lock, into $held, so what the claim
     * stores is written from that copy and never from the one the run was prepared with.
     *
     * @param  array<string, mixed>  $run  the prepared run, with the release and the contract it was prepared under
     * @return ?string why the run may not open: the release of the project, or the Phase 2 contract it pinned, is no longer the one the run was prepared under; null when both still are, and for a workflow without releases. Reads only
     */
    private function moved(array $run): ?string
    {
        if (! is_string($run['release'] ?? null)) {
            return null;
        }

        $this->held = $this->projects->findProjectWithCategory($this->projectId);

        if ($this->held === null) {
            return 'Không tìm thấy dự án.';
        }

        $now = $this->inputs->release($this->held);

        if ($now !== $run['release']) {
            return "Bản phát hành của dự án đã đổi từ {$run['release']} sang {$now} trong lúc chuẩn bị — bấm lại để chạy theo bản hiện tại.";
        }

        $pinned = $this->held->metadata_json[DesignDnaService::CONTRACT_KEY]['bundle_hash'] ?? null;

        return is_string($pinned) && ! hash_equals($pinned, (string) $run['input']['bundle_hash'])
            ? 'Hợp đồng Phase 2 của dự án vừa được ghim khác với hợp đồng lượt này đã chuẩn bị — bấm lại để chạy theo hợp đồng đã ghim.'
            : null;
    }
}
