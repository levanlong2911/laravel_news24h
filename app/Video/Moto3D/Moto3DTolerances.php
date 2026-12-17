<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;
use RuntimeException;

/**
 * The tolerances of the 3D execution checks as released (Moto3DTolerances-1.0.0.json): one entry per kind of interaction,
 * each with its version, its limits, the checks that say which measured value is held to which limit (le: not above it,
 * ge: not below it) and fixtures of samples that must pass and must fail. An execution pins the file by version and
 * sha256; the JS checks read the same document by the same keys (execution-contract.js tolerance()). Every reader takes
 * the release an execution pins (pinOf()); with no pin, 1.0.0.
 */
final class Moto3DTolerances
{
    public const FILE = 'resources/ai/moto/3d/Moto3DTolerances-1.0.0.json';

    /** The shots of the film handoff: 1.0.0 unchanged plus the speed of the vehicle across a boundary (continuity.speed_mps). */
    public const FILM_FILE = 'resources/ai/moto/3d/Moto3DTolerances-1.1.0.json';

    /** @var list<string> every release this process reads, the default first */
    public const FILES = [self::FILE, self::FILM_FILE];

    public const FORMAT = 'moto-3d-tolerances-v1';

    /** @var list<string> the keys of the document that are not an entry */
    public const HEADER = ['format', 'version', 'description'];

    /** @var list<string> how a measured value is held to its limit: le not above it, ge not below it */
    public const OPERATORS = ['le', 'ge'];

    /** @var array<string, array{json: string, document: array<string, mixed>, sha256: string}> the releases read, by file */
    private static array $loaded = [];

    /** @return string the file as released, line ends as LF */
    public static function json(?string $sha256 = null): string
    {
        return self::load($sha256)['json'];
    }

    /** @return array<string, mixed> */
    public static function document(?string $sha256 = null): array
    {
        return self::load($sha256)['document'];
    }

    /** @return string "sha256:" and the hash of the file as released, which an execution pins as pins.tolerances.sha256 */
    public static function sha256(?string $sha256 = null): string
    {
        return self::load($sha256)['sha256'];
    }

    /** @return string the version of the file, which an execution pins as pins.tolerances.version */
    public static function version(?string $sha256 = null): string
    {
        return (string) self::document($sha256)['version'];
    }

    /** @return array{version: string, sha256: string} the pin of the release in an execution (pins.tolerances) */
    public static function pin(?string $sha256 = null): array
    {
        return ['version' => self::version($sha256), 'sha256' => self::sha256($sha256)];
    }

    /** @return string the pin of the release the shots of the film handoff are planned and checked with */
    public static function filmSha256(): string
    {
        return self::loadFile(self::FILM_FILE)['sha256'];
    }

    /** @return bool whether a pinned hash names a release this process reads */
    public static function known(string $sha256): bool
    {
        foreach (self::FILES as $file) {
            if (self::loadFile($file)['sha256'] === 'sha256:'.preg_replace('/^sha256:/', '', $sha256)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $execution  an execution document
     * @return ?string the release the execution pins when this process reads it, null for 1.0.0 (no pin, or one unknown here)
     */
    public static function pinOf(mixed $execution): ?string
    {
        $sha256 = is_array($execution) ? ($execution['pins']['tolerances']['sha256'] ?? null) : null;

        return is_string($sha256) && self::known($sha256) ? $sha256 : null;
    }

    /** @return list<string> the keys of every entry, in the order of the file */
    public static function keys(?array $document = null): array
    {
        return array_values(array_diff(array_keys($document ?? self::document()), self::HEADER));
    }

    /**
     * @param  ?string  $sha256  the release pinned (pinOf()), null for 1.0.0
     * @return array<string, mixed> the entry of a key: its version, its limits, its checks and its fixtures
     *
     * @throws InvalidArgumentException when the file has no entry of that key
     */
    public static function get(string $key, ?string $sha256 = null): array
    {
        $entry = in_array($key, self::HEADER, true) ? null : (self::document($sha256)[$key] ?? null);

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
     * @param  ?string  $sha256  the release pinned, null for 1.0.0
     * @return array{json: string, document: array<string, mixed>, sha256: string}
     *
     * @throws RuntimeException when no release this process reads has that hash
     */
    private static function load(?string $sha256 = null): array
    {
        if ($sha256 === null) {
            return self::loadFile(self::FILE);
        }

        foreach (self::FILES as $file) {
            $release = self::loadFile($file);

            if ($release['sha256'] === 'sha256:'.preg_replace('/^sha256:/', '', $sha256)) {
                return $release;
            }
        }

        throw new RuntimeException("Không có bộ dung sai 3D nào có hash {$sha256}.");
    }

    /**
     * @return array{json: string, document: array<string, mixed>, sha256: string}
     *
     * @throws RuntimeException when the file cannot be read or is not of its format
     */
    private static function loadFile(string $file): array
    {
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }

        $content = file_get_contents(base_path($file));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Bộ dung sai 3D ('.$file.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Bộ dung sai 3D ('.$file.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded[$file] = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
