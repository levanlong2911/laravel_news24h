<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/** Explicit seated blocking, represented by existing support constraints, not a changed ShotPlan contract. */
final class Moto3DWorkPosture
{
    public const VERSION = 'moto-3d-work-posture-v1';

    public static function fromSources(array $source, array $plan): array
    {
        $blocking = (string) ($source['scene']['blocking'] ?? '');
        if (! preg_match('/\b(?:seated|sits?|sitting)\b.*\b(?:chair|table)\b/i', $blocking)) {
            return [];
        }
        $components = (array) ($plan['environment']['instance']['components'] ?? []);
        $tables = array_values(array_filter($components, static fn (array $c): bool => $c['type'] === 'table' && str_contains($blocking, $c['id'])));
        if (count($tables) !== 1) {
            return []; // Do not infer an unidentified work surface.
        }
        $table = $tables[0];
        $texts = [...(array) ($source['shot']['assumptions'] ?? []), (string) ($source['shot']['composition']['spatial_relationship'] ?? ''), $blocking];
        $actors = array_column((array) ($plan['initial_state']['characters'] ?? []), 'id');
        $seatedActors = [];
        preg_match_all('/([^.;]*?)\b(?:are|is) seated\b/i', $blocking, $groups);
        foreach ($groups[1] as $group) {
            preg_match_all('/\bCH\d{2}\b/', $group, $ids);
            $seatedActors = [...$seatedActors, ...$ids[0]];
        }
        preg_match_all('/\b(CH\d{2})\s+(?:sits?|is sitting)\b/i', $blocking, $individuals);
        $seatedActors = [...$seatedActors, ...$individuals[1]];
        $out = [];
        foreach ($actors as $index => $actor) {
            if (! in_array($actor, $seatedActors, true)) {
                continue;
            }
            $side = null;
            foreach ($texts as $text) {
                if (! is_string($text)) { continue; }
                if (preg_match('/'.preg_quote($actor, '/').'\b(?:(?!CH\d{2})[^.;]){0,100}?\b(north|south|west|east)\b/i', $text, $m)) {
                    $side = strtolower($m[1]);
                    break;
                }
            }
            // When only opposite long sides are specified, choose the two opposite seats as a production choice.
            $side ??= $index % 2 === 0 ? 'north' : 'south';
            [$dx, $dz, $heading] = match ($side) {
                'west' => [-$table['size'][0] / 2 - 0.18, 0, 90],
                'east' => [$table['size'][0] / 2 + 0.18, 0, 270],
                'north' => [0, -$table['size'][2] / 2 - 0.18, 0],
                default => [0, $table['size'][2] / 2 + 0.18, 180],
            };
            $position = [$table['position'][0] + $dx, $table['position'][1], $table['position'][2] + $dz];
            $out[$actor] = ['posture' => 'sit_chair', 'position' => $position, 'heading_deg' => $heading,
                'seat_height_m' => max(0.30, min(0.55, $table['size'][1] - 0.30)), 'table' => 'object:'.$table['id'],
                'basis' => 'scenes.'.$source['shot']['scene'].'.blocking: '.$blocking.' Seat height and 0.18 m setback are production choices; '.$side.' seat.'];
        }
        return $out;
    }
}
