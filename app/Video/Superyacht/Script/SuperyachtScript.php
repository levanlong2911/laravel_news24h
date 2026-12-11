<?php

declare(strict_types=1);

namespace App\Video\Superyacht\Script;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Llm\JsonAnswer;
use App\Video\Moto\RetiredWorkflow;
use App\Video\Script\ScriptEvaluation;
use App\Video\Script\ScriptWorkflow;
use App\Video\Superyacht\Spec\ResolvedPhase;
use RuntimeException;

/**
 * Chỉ đọc lịch sử: the Phase 4 adapter of the retired yacht workflow (superyacht_v6_3). A stored yacht script is still read,
 * checked and projected as before the cleanup; inputs() refuses, so no new yacht script is prepared or sent to a model.
 */
final class SuperyachtScript implements ScriptWorkflow
{
    public function __construct(private readonly ModelSheetService $sheets) {}

    public function format(): string
    {
        return SuperyachtScriptCheck::FORMAT;
    }

    public function checkVersion(): string
    {
        return SuperyachtScriptCheck::VERSION;
    }

    public function projectionVersion(): string
    {
        return ScriptProjection::VERSION;
    }

    public function settings(): array
    {
        $config = (array) config('video.superyacht.script');

        return [
            'execution' => (string) $config['execution'],
            'model' => (string) $config['model'],
            'effort' => (string) $config['effort'],
            'max_tokens' => (int) $config['max_tokens'],
            'timeout_seconds' => (int) $config['timeout_seconds'],
            'brief' => (array) $config['brief'],
            'brief_options' => (array) $config['brief_options'],
            'history_enabled' => (bool) $config['history']['enabled'],
        ];
    }

    public function inputs(VideoProject $project, array $brief, array $history, string $prompt): array
    {
        // The yacht workflow is retired: no script of it is prepared any more; its stored scripts stay readable below.
        throw new RuntimeException(RetiredWorkflow::message(RetiredWorkflow::of($project)));
    }

    public function sourceProblem(string $projectId, array $source): ?string
    {
        // One chain of source reads, begun and ended inside this check: a caller that holds a lock gets what is stored at that moment.
        return ModelSheetService::readOnce(function () use ($projectId, $source): ?string {
            try {
                $sheet = $this->sheets->approvedSheet($projectId, true);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            $now = [
                'design_stage_id' => $sheet['design_stage_id'],
                'review_stage_id' => $sheet['review_stage_id'],
                'master_artifact_sha256' => $sheet['master_artifact_sha256'],
            ];
            $pinned = [
                'design_stage_id' => $source['design_stage_id'] ?? null,
                'review_stage_id' => $source['model_sheet']['review_stage_id'] ?? null,
                'master_artifact_sha256' => $source['model_sheet']['master_artifact_sha256'] ?? null,
            ];

            if ($now !== $pinned) {
                return 'Model sheet đã duyệt hoặc bản thiết kế nguồn đã đổi so với lúc viết kịch bản này.';
            }

            try {
                [, , $rawSha256] = $this->pinnedDesign($projectId, $sheet);
                [, $canonicalHash] = $this->sheets->approvedSource($projectId);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            if (! hash_equals((string) ($source['design_raw_sha256'] ?? ''), $rawSha256) || $canonicalHash !== ($source['canonical_hash'] ?? null)) {
                return 'Bản thiết kế nguồn đã ghim không còn nguyên vẹn.';
            }

            return null;
        });
    }

    public function schemaViolations(object $decoded, ResolvedPhase $bundle, string $projectId): array
    {
        return ScriptEvaluation::envelopeViolations($decoded, $bundle, $projectId);
    }

    public function check(?array $response, array $context, array $schema): array
    {
        return SuperyachtScriptCheck::evaluate($response, $context, $schema, (array) $context['policy']);
    }

    public function derive(array $document, array $context): array
    {
        return ScriptProjection::of($document);
    }

    public function systemText(array $parts, array $schemas): string
    {
        return implode("\n\n", $parts);
    }

    /**
     * @param  array{set_id: string, design_stage_id: string}  $sheet
     * @return array{0: VideoPlanningStage, 1: array<string, mixed>, 2: string}
     */
    private function pinnedDesign(string $projectId, array $sheet): array
    {
        $design = $this->stage($projectId, $sheet['design_stage_id'], PlanningStageName::YACHT_DESIGN, 'bản thiết kế mà model sheet đã duyệt tham chiếu');
        $set = $this->stage($projectId, $sheet['set_id'], PlanningStageName::MODEL_SHEET, 'bộ model sheet đã duyệt');
        $rawSha256 = hash('sha256', (string) $design->raw_response);

        if (! hash_equals((string) ($set->input_json['design_raw_sha256'] ?? ''), $rawSha256)) {
            throw new RuntimeException('Phản hồi gốc của bản thiết kế không khớp sha256 mà bộ model sheet đã duyệt ghim — nguồn đã duyệt bị hỏng.');
        }

        $data = JsonAnswer::object((string) $design->raw_response)['data'] ?? null;

        if (! is_array($data) || ! is_array($data['canonical'] ?? null)) {
            throw new RuntimeException('Phản hồi gốc của bản thiết kế không có data.canonical.');
        }

        return [$design, $data, $rawSha256];
    }

    private function stage(string $projectId, mixed $stageId, PlanningStageName $name, string $label): VideoPlanningStage
    {
        // The answer, input and output of the run are read; the request it was queued with is not.
        $stage = is_string($stageId) && $stageId !== '' ? VideoPlanningStage::query()->withoutSnapshot()->whereKey($stageId)->where('project_id', $projectId)
            ->where('stage', $name->value)->where('status', VideoPlanningStageStatus::SUCCEEDED->value)->first() : null;

        return $stage ?? throw new RuntimeException("Không tìm thấy {$label} đã chạy thành công cho dự án này.");
    }
}
