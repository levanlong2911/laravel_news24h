<?php

namespace App\Console\Commands;

use App\Services\Video\Location\LocationCameraGuideService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/** Draws the still the two image trial of Phase 5 sends as its second image; no model is called. The trial itself stays off until it is switched on (MotoLocationGuide). */
class VideoLocationGuide extends Command
{
    protected $signature = 'video:location-guide
        {project : id của dự án}
        {background : mã bối cảnh, ví dụ BG03}
        {--base-url= : scheme và host mở trang chụp, ví dụ http://127.0.0.1}';

    protected $description = 'Vẽ ảnh góc máy 3D của một bối cảnh đã duyệt mặt bằng (thử nghiệm gửi hai ảnh, không gọi AI)';

    public function handle(LocationCameraGuideService $guides): int
    {
        $project = (string) $this->argument('project');
        $base = $this->option('base-url');

        if (! Str::isUuid($project)) {
            $this->error('Mã dự án phải là uuid.');

            return self::FAILURE;
        }

        try {
            $still = $guides->draw($project, (string) $this->argument('background'), is_string($base) && preg_match('#^https?://[^/?\#]+/?$#', $base) === 1 ? $base : null);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Ảnh góc máy {$still->metadata_json['background']} · {$still->metadata_json['location']} rev {$still->metadata_json['revision']} · {$still->width}×{$still->height} · sha256 {$still->sha256}");

        return self::SUCCESS;
    }
}
