<?php

declare(strict_types=1);

namespace App\Repositories\Anchor\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

trait ReadsAnchorContext
{
    private array $fallbacks = [];

    private static function copyModel(Model $model): Model
    {
        return $model->newFromBuilder($model->getRawOriginal());
    }

    private static function normalizeIds(array|Collection $ids): array
    {
        return collect($ids)->map(static fn (mixed $id): string => (string) $id)->unique()->sort()->values()->all();
    }

    private function ownsProject(?string $projectId): bool
    {
        return $this->anchor->ownsProject($projectId);
    }

    private function recordContextMiss(string $method, string $key): void
    {
        $this->anchor->missed(self::AREA.".{$method}:{$key}");
    }

    private function fallback(string $method, string $key, array $arguments): mixed
    {
        $slot = $method.'|'.serialize(array_map(static fn (mixed $argument): mixed => $argument instanceof Model ? [$argument::class, $argument->getKey()] : $argument, $arguments));

        if (! array_key_exists($slot, $this->fallbacks)) {
            $this->recordContextMiss($method, $key);
            $this->fallbacks[$slot] = parent::$method(...$arguments);
        }

        $read = $this->fallbacks[$slot];

        return is_object($read) ? unserialize(serialize($read)) : $read;
    }
}
