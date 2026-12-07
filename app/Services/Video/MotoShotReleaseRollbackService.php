<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Restores one recorded Phase 7 rollout and its prior selection atomically; history and assets remain intact. */
final class MotoShotReleaseRollbackService
{
    /** @var array<string, string> the releases whose rollout changed Phase 7 alone, each with the release it rolls back to: the one it extends */
    private const ROLLOUTS = [
        MotoPipelineRelease::CINEMATIC_V20 => MotoPipelineRelease::CINEMATIC_V19,
        MotoPipelineRelease::CINEMATIC_V21 => MotoPipelineRelease::CINEMATIC_V20,
        MotoPipelineRelease::CINEMATIC_V22 => MotoPipelineRelease::CINEMATIC_V21,
        MotoPipelineRelease::CINEMATIC_V24 => MotoPipelineRelease::CINEMATIC_V22,
    ];

    public function __construct(private readonly PhaseResolver $resolver, private readonly ShotSourceService $shots) {}

    public function rollback(string $projectId, string $to, int $expectedVersion, string $reason, bool $apply): array
    {
        if (trim($reason) === '') {
            throw new RuntimeException('Cần lý do quay lui.');
        }

        return DB::transaction(function () use ($projectId, $to, $expectedVersion, $reason, $apply): array {
            $project = VideoProject::query()->with('article.category')->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $metadata = (array) $project->metadata_json;

            if (! \App\Video\Moto\MotoContract::is(config('video.superyacht.contracts.categories')[$project->article?->category?->slug ?? ''] ?? null)) {
                throw new RuntimeException('Quay lui Phase 7 này chỉ áp dụng cho dự án moto.');
            }

            $from = MotoPipelineRelease::of($project);
            $history = array_values((array) ($metadata[MotoPipelineRelease::HISTORY_KEY] ?? []));
            $last = $history === [] ? null : $history[count($history) - 1];

            if ((self::ROLLOUTS[$from] ?? null) !== $to || ! is_array($last) || ($last['from'] ?? null) !== $to || ($last['to'] ?? null) !== $from || ! array_key_exists('shots', (array) ($last['selection_snapshot'] ?? []))) {
                throw new RuntimeException('Chỉ quay lui lượt chuyển gần nhất của Phase 7 ('.implode(', ', array_map(static fn (string $release, string $before): string => "{$before} → {$release}", array_keys(self::ROLLOUTS), self::ROLLOUTS)).') có snapshot lựa chọn shot; không đoán lựa chọn từ lịch sử cũ.');
            }

            $current = $metadata[ShotSourceService::SELECTION_KEY] ?? null;

            if ((int) ($current['version'] ?? 0) !== $expectedVersion) {
                throw new RuntimeException('Lựa chọn shot đã đổi — xem lại preview và selection version trước khi quay lui.');
            }

            if (VideoPlanningStage::query()->where('project_id', $projectId)->whereNull('input_json->orphan_of_stage_id')->whereIn('status', [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value])->exists()) {
                throw new RuntimeException('Dự án còn lượt chờ hoặc đang chạy — chưa quay lui.');
            }

            $restore = $last['selection_snapshot']['shots'];
            $copy = clone $project;
            $copy->metadata_json = [MotoPipelineRelease::KEY => $to] + $metadata;
            $bundle = $this->resolver->forProject($copy, 'spec.shots');

            if (! $bundle->ready()) {
                throw new RuntimeException('Hợp đồng release quay lui chưa sẵn sàng: '.implode('; ', $bundle->mismatches()));
            }

            $result = ['from' => $from, 'to' => $to, 'restore_stage_id' => $restore['stage_id'] ?? null, 'expected_selection_version' => $expectedVersion, 'snapshot_hash' => CanonicalJson::hash($last), 'applied' => $apply];

            if (! $apply) {
                return $result;
            }

            if (is_array($restore)) {
                $restore['version'] = $expectedVersion + 1;
                $metadata[ShotSourceService::SELECTION_KEY] = $restore;
            } else {
                unset($metadata[ShotSourceService::SELECTION_KEY]);
            }

            $metadata[MotoPipelineRelease::KEY] = $to;
            $metadata[MotoPipelineRelease::HISTORY_KEY][] = ['from' => $from, 'to' => $to, 'reason' => $reason, 'actor' => 'video:moto-release-rollback', 'at' => now()->toIso8601String(), 'rollback_of' => $result['snapshot_hash'], 'selection_snapshot' => ['shots' => $current], 'restored_selection' => $restore];
            $project->metadata_json = $metadata;
            $project->save();

            if (is_array($restore)) {
                ModelSheet\ModelSheetService::readOnce(fn (): array => $this->shots->approvedSource($projectId));
            }

            return $result;
        });
    }
}
