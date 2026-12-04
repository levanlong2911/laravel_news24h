<?php

namespace App\Console\Commands;

use App\Services\Video\Video3DStudioService;
use Illuminate\Console\Command;

class Video3DStudioRecover extends Command
{
    protected $signature = 'video:3d-studio-recover {--older-than=600 : Minimum inactive age in seconds (at least 300)}';

    protected $description = 'Recover abandoned studio renders after verifying no worker holds their OS lock';

    public function handle(Video3DStudioService $studio): int
    {
        $count = $studio->recover((int) $this->option('older-than'));
        $this->line('Recovered '.$count.' studio render attempts.');

        return self::SUCCESS;
    }
}
