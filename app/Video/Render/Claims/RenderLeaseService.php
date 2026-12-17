<?php

declare(strict_types=1);

namespace App\Video\Render\Claims;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Concept\Support\Clock;
use DateInterval;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RenderLeaseService
{
    public function __construct(
        private readonly Clock $clock,
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly int $leaseSeconds = 120,
    ) {
    }

    /** @param  ?int  $seconds  how long the lease runs from now: the step that follows may take longer than the usual lease (leaseSeconds) */
    public function heartbeat(string $renderId, string $claimToken, string $workerId, ?int $seconds = null): void
    {
        DB::transaction(function () use ($renderId, $claimToken, $workerId, $seconds): void {
            $render = $this->renders->lockRenderOrFail($renderId);
            $this->assertOwner($render, $claimToken, $workerId);

            if ($render->isTerminal()) {
                throw new RuntimeException('Cannot heartbeat terminal render.');
            }

            $now = $this->clock->now();

            // Lease da chet thi khong duoc hoi sinh: o co the da sang tay nguoi khac
            // qua lenh thu hoi, va gia han o day la cuop lai mot cach im lang.
            if ($render->lease_expires_at === null || $render->lease_expires_at->lessThanOrEqualTo($now)) {
                throw new RenderClaimLostException('Render claim lease expired.');
            }

            $this->renders->saveRender($render, [
                'heartbeat_at' => $now,
                'lease_expires_at' => $now->add(new DateInterval('PT'.max(1, $seconds ?? $this->leaseSeconds).'S')),
                'execution_version' => $render->execution_version + 1,
            ]);
        });
    }

    private function assertOwner(VideoRender $render, string $claimToken, string $workerId): void
    {
        if (! hash_equals((string) $render->claim_token, $claimToken)) {
            throw new RenderClaimLostException('Render claim token mismatch.');
        }

        if ($render->claimed_by !== $workerId) {
            throw new RenderClaimLostException('Render worker ownership mismatch.');
        }
    }
}

