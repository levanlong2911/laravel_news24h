<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\AiJsonSchema;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\AiJsonSchemaRepository;
use App\Services\Video\Anchor\AnchorReadContext;
use Illuminate\Support\Collection;

final class AnchorAiJsonSchemaRepository extends AiJsonSchemaRepository
{
    use ReadsAnchorContext;

    private const AREA = 'schemas';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findSchemasByIds(array $schemaIds): Collection
    {
        $ids = self::normalizeIds($schemaIds);
        $schemas = collect($ids)->map(fn (string $id): ?AiJsonSchema => $this->anchor->schema($id));

        if ($schemas->contains(null)) {
            return $this->fallback(__FUNCTION__, implode(',', $ids), func_get_args());
        }

        return $schemas->map(static fn (AiJsonSchema $schema): AiJsonSchema => self::copyModel($schema))->values();
    }
}
