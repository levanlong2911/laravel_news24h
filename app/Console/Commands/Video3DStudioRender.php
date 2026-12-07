<?php

namespace App\Console\Commands;

use App\Services\Video\Video3DStudioService;
use Illuminate\Console\Command;

/**
 * Runs one queued render of the 3D animation studio to its end (Video3DStudioService::run): the background process
 * Video3DStudioService::requestRender() launches. A render that is not queued any more (taken, cancelled) is left as it is.
 */
class Video3DStudioRender extends Command
{
    protected $signature = 'video:3d-studio-render {render : the id of the render}';

    protected $description = 'Dựng video của một lượt render trong "Dựng video 3D" (bản dựng → MP4)';

    public function handle(Video3DStudioService $studio): int
    {
        $render = $studio->run((string) $this->argument('render'));
        $this->line($render->status.($render->error ? ': '.$render->error : ''));

        return $render->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }
}
