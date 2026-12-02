<?php

declare(strict_types=1);

namespace App\Video\Screenplay;

final class ScreenplayValidator
{
    /** @var list<string> A response is a whole film. */
    public const CONTRACTS = ['screenplay_v2', 'screenplay_v3', 'screenplay_v4', 'screenplay_v5', 'screenplay_v6', 'screenplay_v7', 'screenplay_v8'];

    /** @var list<string> */
    public const FILM_CONTRACTS = ['screenplay_v8', VesselDesign::SCENES_CONTRACT];

    /** @var array{0: int, 1: int} */
    public const PROGRESS_LIMITS = [3, 600];

    /** @var array<string, array{0: int, 1: int}> */
    private const CONFIGURATION_LIMITS = [
        'part' => [2, 80],
        'state' => [2, 120],
    ];

    /**
     * @param  array<string, mixed>  $profile
     * @return list<string> why the profile's film_cut cannot hold the film the scenes are written for
     */
    public static function filmCutViolations(array $profile): array
    {
        $film = is_array($profile['film_cut'] ?? null) ? $profile['film_cut'] : [];
        $errors = [];

        foreach (['total_ms', 'min_shot_ms'] as $key) {
            if (! is_int($film[$key] ?? null) || $film[$key] < 1) {
                $errors[] = "profile film_cut.{$key}: must be a positive integer";
            }
        }

        foreach (['segment_count', 'segment_ms'] as $key) {
            if (array_key_exists($key, $film)) {
                $errors[] = "profile film_cut.{$key}: the film is no longer cut into segments";
            }
        }

        return $errors;
    }

    /** @return list<string> */
    public function subjectMomentViolations(string $where, mixed $moment, bool $progressRequired = true): array
    {
        if (! is_array($moment) || array_is_list($moment)) {
            return ["{$where}: must be an object with progress and configuration"];
        }

        $violations = [];

        foreach (array_diff(array_keys($moment), ['progress', 'configuration']) as $extra) {
            $violations[] = "{$where}.{$extra}: is not part of the contract";
        }

        $progress = $moment['progress'] ?? null;

        if (is_string($progress)) {
            $violations = array_merge($violations, $this->lengthViolations("{$where}.progress", $progress, ...self::PROGRESS_LIMITS));
        } elseif ($progress !== null || $progressRequired) {
            $violations[] = "{$where}.progress: must be ".($progressRequired ? 'a string' : 'a string or null');
        }

        $configuration = $moment['configuration'] ?? null;

        if (! is_array($configuration) || ! array_is_list($configuration)) {
            return [...$violations, "{$where}.configuration: must be a list"];
        }

        $parts = [];

        foreach ($configuration as $index => $item) {
            $at = "{$where}.configuration[{$index}]";

            if (! is_array($item)) {
                $violations[] = "{$at}: must be an object";

                continue;
            }

            foreach (array_diff(array_keys($item), ['part', 'state']) as $extra) {
                $violations[] = "{$at}.{$extra}: is not part of the contract";
            }

            foreach (self::CONFIGURATION_LIMITS as $field => [$min, $max]) {
                $violations = is_string($item[$field] ?? null)
                    ? array_merge($violations, $this->lengthViolations("{$at}.{$field}", $item[$field], $min, $max))
                    : [...$violations, "{$at}.{$field}: must be a string"];
            }

            $part = is_string($item['part'] ?? null) ? trim($item['part']) : null;

            if ($part !== null && isset($parts[$part])) {
                $violations[] = "{$at}.part: {$part} is already listed";
            }

            if ($part !== null) {
                $parts[$part] = true;
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private function lengthViolations(string $where, string $value, int $min, int $max): array
    {
        $length = mb_strlen(trim($value));

        if ($length < $min) {
            return ["{$where}: must hold at least {$min} characters, holds {$length}"];
        }

        return $length > $max ? ["{$where}: must hold at most {$max} characters, holds {$length}"] : [];
    }

}
