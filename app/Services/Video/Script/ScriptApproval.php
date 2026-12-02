<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Models\VideoReviewDecision;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A person approves a stored script run and selects it as the source of the later steps: checked again by the contract
 * it pinned, under the project lock, once per operation, against the selection the page was made with.
 */
final class ScriptApproval
{
    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
    ) {}

    /** @return array{0: ?VideoReviewDecision, 1: string} */
    public function approve(string $projectId, string $stageId, string $expectedHash, int $expectedVersion, string $operationId, ?string $reviewerId): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, 'Mã thao tác duyệt không hợp lệ — tải lại trang.'];
        }

        try {
            $flow = $this->sources->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        return DB::transaction(function () use ($projectId, $stageId, $expectedHash, $expectedVersion, $operationId, $reviewerId, $flow): array {
            $project = $this->projects->lockProjectOrNull($projectId);

            if ($project === null) {
                return [null, 'Không tìm thấy dự án.'];
            }

            $payloadHash = hash('sha256', json_encode([
                'project_id' => $projectId,
                'stage_id' => $stageId,
                'decision' => 'approved',
                'content_hash' => $expectedHash,
                'selection_version' => $expectedVersion,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            $replayed = $this->decisions->findByOperation($projectId, ScriptSourceService::ENTITY_TYPE, $operationId);

            if ($replayed !== null) {
                return hash_equals((string) ($replayed->metadata_json['operation_payload_hash'] ?? ''), $payloadHash)
                    ? [$replayed, 'replayed']
                    : [null, 'Mã thao tác này đã dùng cho một lần duyệt khác — tải lại trang.'];
            }

            $stage = $this->sources->scriptStage($projectId, $stageId);

            if ($stage === null) {
                return [null, 'Bản kịch bản này không thuộc dự án hoặc chưa chạy thành công.'];
            }

            // The adapter is the one workflowFor() read above: inspect() reads it from the same instance.
            [$evaluation, $problem] = $this->sources->inspect($projectId, $stage);

            if ($problem !== null) {
                return [null, $problem];
            }

            if (! hash_equals($evaluation['content_hash'], $expectedHash)) {
                return [null, 'Trang đang hiển thị một nội dung khác bản đã lưu — tải lại trang.'];
            }

            $selection = (array) ($project->metadata_json[ScriptSourceService::SELECTION_KEY] ?? []);
            $version = (int) ($selection['version'] ?? 0);

            if ($version !== $expectedVersion) {
                return [null, 'Lựa chọn kịch bản đã đổi ở một tab khác — tải lại trang rồi duyệt lại.'];
            }

            $check = $evaluation['check'];

            if (! MotoCheckRules::usable($check)) {
                return [null, $check['verdict'] !== 'PASS' ? 'Bản kịch bản này chưa đạt kiểm RULE — không duyệt được.' : 'Bản kịch bản này còn điều kiện chưa đạt để dùng cho bước sau: '.implode('; ', (array) $check['requirements']).' — không duyệt được.'];
            }

            if ($check['status'] !== 'ok') {
                return [null, 'Model trả status '.json_encode($check['status']).' — bản này chỉ để xem; viết lại để có bản ok.'];
            }

            $meta = PlanningStageStore::metadataOf($stage->input_json);

            if (($problem = $flow['adapter']->sourceProblem($projectId, (array) ($meta['source'] ?? []))) !== null) {
                return [null, 'Nguồn của bản kịch bản không còn hợp lệ: '.$problem];
            }

            $revision = 1 + $this->decisions->maxRevisionFor(ScriptSourceService::ENTITY_TYPE, $stageId);
            $decision = $this->decisions->createDecision([
                'project_id' => $projectId,
                'session_id' => null,
                'entity_type' => ScriptSourceService::ENTITY_TYPE,
                'entity_id' => $stageId,
                'decision' => 'approved',
                'revision' => $revision,
                'reviewer_id' => $reviewerId,
                'reason' => null,
                'metadata_json' => [
                    'operation_id' => $operationId,
                    'operation_payload_hash' => $payloadHash,
                    'content_hash' => $evaluation['content_hash'],
                    'contract' => $evaluation['contract'],
                    'format' => $flow['adapter']->format(),
                    'check_version' => $check['version'],
                    'judge' => $check['judge'],
                    'planning_revision' => $stage->planning_revision,
                    'selection_version' => $version + 1,
                ],
            ]);

            $metadata = $project->metadata_json ?? [];
            $metadata[ScriptSourceService::SELECTION_KEY] = [
                'stage_id' => (string) $stage->id,
                'content_hash' => $evaluation['content_hash'],
                'approval_id' => (string) $decision->id,
                'version' => $version + 1,
                'selected_at' => now()->toIso8601String(),
            ];
            $this->projects->saveLockedMetadata($project, $metadata);

            return [$decision, 'approved'];
        });
    }
}
