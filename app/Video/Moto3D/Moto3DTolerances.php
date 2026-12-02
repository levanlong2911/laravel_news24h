<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;
use RuntimeException;

/**
 * The tolerances of the 3D execution checks as released (Moto3DTolerances-1.0.0.json): one entry per kind of interaction,
 * each with its version, its limits, the checks that say which measured value is held to which limit (le: not above it,
 * ge: not below it) and fixtures of samples that must pass and must fail. An execution pins the file by version and
 * sha256; the JS checks read the same document by the same keys (execution-contract.js tolerance()).
 */
final class Moto3DTolerances
{
    public const FILE = 'resources/ai/moto/3d/Moto3DTolerances-1.0.0.json';

    public const FORMAT = 'moto-3d-tolerances-v1';

    /** @var list<string> the keys of the document that are not an entry */
    public const HEADER = ['format', 'version', 'description'];

    /** @var list<string> how a measured value is held to its limit: le not above it, ge not below it */
    public const OPERATORS = ['le', 'ge'];

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

    /** @return string the file as released, line ends as LF */
    public static function json(): string
    {
        return self::load()['json'];
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return self::load()['document'];
    }

    /** @return string "sha256:" and the hash of the file as released, which an execution pins as pins.tolerances.sha256 */
    public static function sha256(): string
    {
        return self::load()['sha256'];
    }

    /** @return string the version of the file, which an execution pins as pins.tolerances.version */
    public static function version(): string
    {
        return (string) self::document()['version'];
    }

    /** @return list<string> the keys of every entry, in the order of the file */
    public static function keys(?array $document = null): array
    {
        return array_values(array_diff(array_keys($document ?? self::document()), self::HEADER));
    }

    /**
     * @return array<string, mixed> the entry of a key: its version, its limits, its checks and its fixtures
     *
     * @throws InvalidArgumentException when the file has no entry of that key
     */
    public static function get(string $key): array
    {
        $entry = in_array($key, self::HEADER, true) ? null : (self::document()[$key] ?? null);

        if (! is_array($entry)) {
            throw new InvalidArgumentException("Bộ dung sai 3D không có mục {$key}.");
        }

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $sample  measured values by the names of the checks of the entry
     * @param  ?array<string, mixed>  $document  another tolerances document of the same format, the released file when null
     * @return list<array{measure: string, operator: string, limit: string, expected: int|float|null, actual: mixed}> every measured value of the sample its limit refuses, and every value the entry does not check or that is not a number (limit '' then)
     */
    public static function violations(string $key, array $sample, ?array $document = null): array
    {
        $entry = $document === null ? self::get($key) : ($document[$key] ?? null);

        if (! is_array($entry) || in_array($key, self::HEADER, true)) {
            throw new InvalidArgumentException("Bộ dung sai 3D không có mục {$key}.");
        }

        $violations = [];

        foreach ($sample as $measure => $value) {
            $rule = $entry['checks'][$measure] ?? null;
            $operator = is_array($rule) ? (string) array_key_first($rule) : '';
            $limit = is_array($rule) ? (string) ($rule[$operator] ?? '') : '';
            $bound = $entry[$limit] ?? null;

            if (! in_array($operator, self::OPERATORS, true) || ! is_int($bound) && ! is_float($bound) || ! is_int($value) && ! is_float($value)) {
                $violations[] = ['measure' => (string) $measure, 'operator' => $operator, 'limit' => '', 'expected' => is_int($bound) || is_float($bound) ? $bound : null, 'actual' => $value];

                continue;
            }

            if ($operator === 'le' ? $value > $bound : $value < $bound) {
                $violations[] = ['measure' => (string) $measure, 'operator' => $operator, 'limit' => $limit, 'expected' => $bound, 'actual' => $value];
            }
        }

        return $violations;
    }

    /**
     * @return array{json: string, document: array<string, mixed>, sha256: string}
     *
     * @throws RuntimeException when the file cannot be read or is not of its format
     */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Bộ dung sai 3D ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Bộ dung sai 3D ('.self::FILE.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
