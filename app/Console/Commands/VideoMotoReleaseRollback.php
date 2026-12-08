<?php

namespace App\Console\Commands;

use App\Services\Video\MotoShotReleaseRollbackService;
use Illuminate\Console\Command;
use RuntimeException;

final class VideoMotoReleaseRollback extends Command
{
    protected $signature = 'video:moto-release-rollback {project} {--to=moto-cinematic-3s-v19} {--expected-shot-version=} {--reason=} {--apply}';

    protected $description = 'Preview or atomically undo the last recorded Phase 7 rollout of a moto project (v19 → v20 with --to=moto-cinematic-3s-v19, v20 → v21 with --to=moto-cinematic-3s-v20) and restore the shot selection its snapshot kept; no API call or deletion.';

    public function handle(MotoShotReleaseRollbackService $rollback): int
    {
        $version = $this->option('expected-shot-version');

        if (! is_string($version) || preg_match('/^(0|[1-9]\d*)$/', $version) !== 1) {
            $this->error('Cần --expected-shot-version là phiên bản lựa chọn đang dùng (0 khi chưa chọn).');

            return self::FAILURE;
        }

        try {
            $result = $rollback->rollback((string) $this->argument('project'), (string) $this->option('to'), (int) $version, (string) $this->option('reason'), (bool) $this->option('apply'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(($result['applied'] ? 'APPLY' : 'PREVIEW').' '.$result['from'].' → '.$result['to']);
        $this->line('Khôi phục lựa chọn shot: '.($result['restore_stage_id'] ?? 'chưa chọn').' · snapshot '.$result['snapshot_hash']);

        return self::SUCCESS;
    }
}
