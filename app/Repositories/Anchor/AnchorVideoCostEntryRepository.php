<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\VideoCostEntry;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\VideoCostEntryRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use Illuminate\Support\Collection;

final class AnchorVideoCostEntryRepository extends VideoCostEntryRepository
{
    use ReadsAnchorContext;

    private const AREA = 'costs';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function summarizeDesignImageCosts(string $projectId, array $imageIds): Collection
    {
        $ids = array_values(array_unique(array_map('strval', $imageIds)));

        if (! $this->ownsProject($projectId) || array_filter($ids, fn (string $id): bool => ! $this->anchor->hasImage($id)) !== []) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return collect($ids)
            ->map(fn (string $id): ?VideoCostEntry => $this->anchor->costsByImage($id))
            ->filter()
            ->map(static fn (VideoCostEntry $row): VideoCostEntry => self::copyModel($row))
            ->values();
    }
}
