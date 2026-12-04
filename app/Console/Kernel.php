<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // Fetch trending news mỗi 6 tiếng → lưu vào raw_articles (không AI)
        $schedule->command('news:dispatch')
            ->everySixHours()
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: news:dispatch failed'));

        // Tự xóa raw_articles hết hạn (expires_at < now, TTL 24h)
        $schedule->command('model:prune', ['--model' => \App\Models\RawArticle::class])
            ->hourly();

        // Tự xóa articles hết hạn (TTL 48h) — mỗi ngày lúc 3:00 AM
        $schedule->command('model:prune', ['--model' => \App\Models\Article::class])
            ->dailyAt('03:00');

        // O thiet ke anh dung cung chu ky lease 600s, nen cung nhip thu hoi.
        $schedule->command('video:reclaim-expired-design-image-leases')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: video:reclaim-expired-design-image-leases failed'));

        // Lease render 120s (§14.89): heartbeat 30s nen mot phut du bat kip,
        // va worker chet o SUBMITTING phai duoc danh provider_unknown som.
        $schedule->command('video:recover-expired-render-leases')
            ->everyMinute()
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: video:recover-expired-render-leases failed'));

        $schedule->command('video:moto-clips-poll')
            ->everyMinute()
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: video:moto-clips-poll failed'));

        $schedule->command('video:3d-export --recover')
            ->everyMinute()
            ->withoutOverlapping()
            ->when(fn (): bool => (bool) config('video.moto3d.enabled'))
            ->onFailure(fn () => \Log::error('Scheduler: video:3d-export --recover failed'));

        $schedule->command('video:3d-film --recover')
            ->everyMinute()
            ->withoutOverlapping()
            ->when(fn (): bool => (bool) config('video.moto3d.enabled'))
            ->onFailure(fn () => \Log::error('Scheduler: video:3d-film --recover failed'));

        $schedule->command('video:3d-studio-recover')
            ->everyMinute()
            ->withoutOverlapping()
            ->when(fn (): bool => (bool) config('video.moto3d.studio_enabled'))
            ->onFailure(fn () => \Log::error('Scheduler: video:3d-studio-recover failed'));

        $schedule->command('video:recover-expired-planning-stages')
            ->everyMinute()
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: video:recover-expired-planning-stages failed'));

        $schedule->command('video:prune-runner-logs')
            ->dailyAt('03:30')
            ->withoutOverlapping()
            ->onFailure(fn () => \Log::error('Scheduler: video:prune-runner-logs failed'));
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
