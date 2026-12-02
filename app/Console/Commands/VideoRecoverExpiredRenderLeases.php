<?php

namespace App\Console\Commands;

use App\Video\Render\Claims\ExpiredRenderLeaseRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class VideoRecoverExpiredRenderLeases extends Command
{
    protected $signature = 'video:recover-expired-render-leases {--limit=100} {--render=* : Chỉ thu hồi các render này (id); bỏ trống là mọi render hết lease}';

    protected $description = 'Recover renders whose worker lease expired: requeue pre-submit ones, mark post-submit ones provider_unknown';

    public function __construct(private ExpiredRenderLeaseRecovery $recovery)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $limit = (int) $this->option('limit');

        if ($limit < 1) {
            $this->error('--limit must be at least 1.');

            return self::FAILURE;
        }

        $only = array_map(static fn (mixed $id): string => trim((string) $id), (array) $this->option('render'));
        $invalid = array_values(array_filter($only, static fn (string $id): bool => ! Str::isUuid($id)));

        if ($invalid !== []) {
            $this->error('--render must name the id of a render; got '.implode(', ', array_map(static fn (string $id): string => $id === '' ? '(empty)' : $id, $invalid)).'. Leave --render out to recover every render whose lease ran out.');

            return self::FAILURE;
        }

        $recovered = $this->recovery->recover($limit, $only);

        if ($recovered > 0) {
            Log::info('video:recover-expired-render-leases: recovered renders with an expired lease', [
                'recovered' => $recovered,
                'only' => $only,
            ]);
        }

        $this->info("Recovered {$recovered} render(s).");

        return self::SUCCESS;
    }
}
