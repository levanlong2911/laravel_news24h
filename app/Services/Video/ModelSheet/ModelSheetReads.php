<?php

declare(strict_types=1);

namespace App\Services\Video\ModelSheet;

/**
 * One chain of source checks that writes nothing (ModelSheetService::readOnce): while it runs, the design panel, the
 * approved design and the approved sheet of a project are read once, whichever service instance asks; nothing is kept
 * once it ends, also when it throws. Outside a chain nothing is kept here.
 */
final class ModelSheetReads
{
    /** @var ?array{panel?: array<string, array<string, mixed>>, sheet?: array<string, array<int, array<string, string>>>, source?: array<string, array{0: \App\Models\VideoPlanningStage, 1: string}>, approved?: array<string, array<string, mixed>>, bags?: array<string, array<string, mixed>>} what the running chain has read, each by project (approved: successful sourceOnce() checks by caller; bags: readBag() reads by caller); null outside a chain */
    private static ?array $chain = null;

    /**
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public static function once(\Closure $read): mixed
    {
        if (self::$chain !== null) {
            return $read();
        }

        self::$chain = [];

        try {
            return $read();
        } finally {
            self::$chain = null;
        }
    }

    public static function running(): bool
    {
        return self::$chain !== null;
    }

    /**
     * @template T
     *
     * @param  'panel'|'sheet'|'source'  $kind
     * @param  \Closure(): T  $read
     * @return T the value the chain already read for this key, or read now and kept for the rest of the chain; a read that throws keeps nothing
     */
    public static function remember(string $kind, string $projectId, \Closure $read, int|string|null $variant = null): mixed
    {
        if (self::$chain === null) {
            return $read();
        }

        if ($variant === null) {
            return self::$chain[$kind][$projectId] ??= $read();
        }

        return self::$chain[$kind][$projectId][$variant] ??= $read();
    }

    /** @return bool whether the chain already read this key */
    public static function has(string $kind, string $projectId, int|string $variant): bool
    {
        return isset(self::$chain[$kind][$projectId][$variant]);
    }

    public static function get(string $kind, string $projectId, int|string $variant): mixed
    {
        return self::$chain[$kind][$projectId][$variant] ?? null;
    }

    /**
     * Reuses a successful source check only inside a chain. The key includes the source service and project;
     * failures are never kept. Callers must start a new read after a write or before a decision under a lock.
     * Outside a read-only chain every call checks its sources again, including in long-lived workers.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public static function sourceOnce(string $kind, string $projectId, \Closure $read): mixed
    {
        if (self::$chain === null) {
            return $read();
        }

        return self::$chain['approved'][$kind][$projectId] ??= $read();
    }

    /**
     * The reads one kind of caller shares inside a chain: a reference into the chain, so what one call has read the next call of
     * the same chain reuses, and nothing is kept once the chain ends. Outside a chain every call gets an empty array of its own, so it
     * reads everything again. Only reads go in it: a caller writes nothing into a chain.
     *
     * @param  string  $kind  the caller and the project the reads are of, e.g. Video3DSourceService:read:<project>
     * @return array<string, mixed> the shared reads, by reference
     */
    public static function &readBag(string $kind): array
    {
        if (self::$chain === null) {
            $own = [];

            return $own;
        }

        self::$chain['bags'][$kind] ??= [];

        return self::$chain['bags'][$kind];
    }
}
