<?php

namespace App\Console\Commands;

use App\Services\Video\Video3DRenderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The executor of the 3D module on this machine: the export of one motion reference video (started hidden in the background by a
 * click, or by Export3DReferenceJob through the same service), the GLB and check views of one 3D model revision, or the closing of
 * every export whose process is gone.
 */
class Video3DExport extends Command
{
    protected $signature = 'video:3d-export
        {render? : id của lượt xuất Video tham chiếu chuyển động (video_renders, purpose motion_reference)}
        {--model= : xuất GLB và ảnh kiểm tra của bản mô hình 3D này thay vì một video}
        {--project= : dự án của --model}
        {--base-url= : scheme và host mở trang chụp, ví dụ http://127.0.0.1}
        {--recover : chỉ đóng các lượt xuất mất tiến trình, không chạy gì}';

    protected $description = 'Export a 3D motion reference video (Chrome headless frames, FFmpeg MP4, ffprobe check), a 3D model GLB, or close lost exports';

    public function handle(Video3DRenderService $exports): int
    {
        $base = $this->option('base-url');
        $base = is_string($base) && preg_match('#^https?://[^/?\#]+/?$#', $base) === 1 ? rtrim($base, '/') : null;

        if ($this->option('recover')) {
            $this->info('Đã đóng '.$exports->recoverStale().' lượt xuất mất tiến trình.');

            return self::SUCCESS;
        }

        $model = $this->option('model');

        if (is_string($model) && $model !== '') {
            $project = (string) $this->option('project');

            if (! Str::isUuid($model) || ! Str::isUuid($project)) {
                $this->error('--model và --project phải là id (uuid).');

                return self::FAILURE;
            }

            try {
                $artifacts = $exports->exportModel($project, $model, $base);
            } catch (Throwable $e) {
                Log::warning('video:3d-export: model export failed', ['model_id' => $model, 'error' => $e->getMessage()]);
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info('GLB '.$artifacts['glb']['path'].' sha256 '.$artifacts['glb']['sha256'].', '.count($artifacts['views']).' ảnh kiểm tra.');

            return self::SUCCESS;
        }

        $render = (string) $this->argument('render');

        if (! Str::isUuid($render)) {
            $this->error('Cần id của lượt xuất (uuid), hoặc --model=… --project=…, hoặc --recover.');

            return self::FAILURE;
        }

        [$ok, $reason] = $exports->run($render, $base);
        Log::info('video:3d-export: the export ended', ['render_id' => $render, 'ok' => $ok, 'reason' => $reason]);
        $ok ? $this->info('Xuất xong: '.$render) : $this->warn('Không xuất: '.$reason);

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
