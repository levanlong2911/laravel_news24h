<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Superyacht\Support\CanonicalJson;

/** Native v4 queries shared by consumers. These never manufacture work, build states, events or checkpoints. */
final class MotoShotFilmSource
{
    /** @var list<string> the formats a film handoff and its shots name: the shot structure of moto-shots-v4 (moto-shots-handoff-v1), and moto-shots-canonical-v1, the same structure with a typed camera (moto-shots-handoff-v2) */
    public const FORMATS = [MotoContract::SHOTS_FORMAT_V4, MotoContract::SHOTS_CANONICAL_V1];

    public static function isShot(array $shot): bool
    {
        return in_array($shot['format'] ?? null, self::FORMATS, true);
    }

    public static function isPlan(array $plan): bool
    {
        return in_array($plan['format'] ?? null, self::FORMATS, true);
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of a film handoff
     * @return bool whether its camera is the typed camera of moto-shots-handoff-v2: an opening pose with a pose_mode, path segments with a technique and effects
     */
    public static function typedCamera(array $shot): bool
    {
        return is_array($shot['camera'] ?? null) && array_key_exists('pose_mode', $shot['camera']);
    }

    public static function characters(array $context): array
    {
        return array_column((array) ($context['input']['characters'] ?? $context['content']['characters'] ?? []), 'description', 'id');
    }

    public static function people(array $shot): array
    {
        return array_values(array_map(static fn (string $ref): array => ['character' => substr($ref, 10), 'ref' => $ref, 'view' => 'not_stated', 'protection' => null], array_filter((array) ($shot['in_frame'] ?? []), static fn (string $ref): bool => str_starts_with($ref, 'character:'))));
    }

    public static function parts(array $shot): array
    {
        $refs = [...(array) ($shot['in_frame'] ?? []), ...array_column((array) ($shot['must_show'] ?? []), 'ref')];

        if (str_starts_with((string) ($shot['camera']['target_ref'] ?? ''), 'feature:')) {
            $appearance = array_column((array) ($shot['appearance'] ?? []), 'data', 'ref');
            $refs = [...$refs, ...array_map(static fn (string $id): string => 'part:'.$id, (array) ($appearance[$shot['camera']['target_ref']]['parts'] ?? []))];
        }

        return array_values(array_unique(array_map(static fn (string $ref): string => substr($ref, 5), array_filter($refs, static fn (string $ref): bool => str_starts_with($ref, 'part:')))));
    }

    public static function needs(array $shot): array
    {
        $needs = [];

        if (in_array('vehicle', (array) $shot['in_frame'], true) || self::parts($shot) !== []) {
            $needs[] = ['kind' => 'identity', 'target' => null, 'purpose' => 'Vehicle identity and design geometry only; scene state comes from the shot.'];
        }

        foreach (self::parts($shot) as $part) {
            $needs[] = ['kind' => 'design', 'target' => $part, 'purpose' => 'Geometry of '.$part.'; preserve the placements and states declared by this shot.'];
        }

        foreach (array_values(array_unique(array_filter(array_column((array) $shot['uses'], 'background')))) as $background) {
            $needs[] = ['kind' => 'environment', 'target' => $background, 'purpose' => 'The source plate and its declared set state.'];
        }

        if (($shot['transition_in']['kind'] ?? null) === 'continuous' && ($shot['transition_in']['from_shot'] ?? '') !== '') {
            $needs[] = ['kind' => 'continuity', 'target' => $shot['transition_in']['from_shot'], 'purpose' => 'Appearance continuity; action progress is fixed by the common action clock.'];
        }

        return $needs;
    }

    public static function fingerprint(array $shot): string
    {
        return CanonicalJson::hash($shot);
    }

    public static function execution(array $policy, array $shot): array
    {
        if (self::isShot($shot)) {
            $policy['content_duration_ms'] = (int) $shot['timeline']['duration_ms'];
        }

        return $policy;
    }

    /** Execution bindings and implementation gaps belong to code, not to a model's filming instructions. */
    public static function promptShot(array $shot): array
    {
        $shot['actions'] = array_map(static fn (array $action): array => array_diff_key($action, ['execution' => true, 'execution_gap' => true]), (array) $shot['actions']);

        return $shot;
    }
}
