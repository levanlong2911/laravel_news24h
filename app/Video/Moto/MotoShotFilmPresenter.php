<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The shot rows of a moto-shots-v4 handoff in the keys the shot screen already reads. Every line is a value of the
 * handoff written out; what the handoff does not hold — a build state, a render length, a mode, events or
 * checkpoints — is left empty, never filled in. Source overlays populate cards; film true hides legacy state lines.
 */
final class MotoShotFilmPresenter
{
    /**
     * @param  array<string, mixed>  $plan  the handoff of a moto-shots-v4 plan (MotoShotFilmPlanner::plan())
     * @return array{format: string, film: true, shots: list<array<string, mixed>>, omissions: list<mixed>} the plan as the shot screen reads it
     */
    public static function panel(array $plan): array
    {
        return [
            'format' => MotoContract::SHOTS_FORMAT_V4,
            'film' => true,
            'shots' => array_values(array_map(static fn (array $shot): array => self::shot($shot), (array) ($plan['shots'] ?? []))),
            'omissions' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @return array<string, mixed>
     */
    private static function shot(array $shot): array
    {
        $camera = (array) ($shot['camera'] ?? []);
        $number = static fn (mixed $value, string $unit): string => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').$unit;
        $characters = array_values(array_filter((array) $shot['in_frame'], static fn (string $ref): bool => str_starts_with($ref, 'character:')));
        $appearance = array_column((array) ($shot['appearance'] ?? []), 'data', 'ref');
        $name = static function (string $ref) use ($appearance): ?string {
            $data = $appearance[$ref] ?? [];

            return $data['name'] ?? ($appearance['role:'.($data['role_id'] ?? '')]['name'] ?? $data['description'] ?? null);
        };
        $typed = MotoShotFilmSource::typedCamera($shot);
        $pairs = static fn (array $rows, string $name, string $value): string => implode(', ', array_map(static fn (array $row): string => $row[$name].' '.(is_string($row[$value]) ? $row[$value] : $number($row[$value], '')), $rows));
        $results = array_map(static fn (array $row): string => implode(', ', $row['source_refs'])." ở {$row['at_ms']}–{$row['until_ms']} ms (khung {$row['start_frame']}–{$row['end_frame']}) trên ".implode(', ', $row['must_show_refs']).': '.implode(' / ', array_map(static fn (array $text): string => (string) ($text['text'] ?? ''), $row['texts'])), (array) $shot['results']);

        return [
            'film' => true,
            'id' => $shot['id'],
            'scene' => $shot['scene'],
            'purpose' => $shot['purpose'],
            'tl_in_ms' => $shot['timeline']['film_start_ms'],
            'tl_out_ms' => $shot['timeline']['film_end_ms'],
            'omitted_before' => [],
            'coverage_spans' => [],
            'camera' => [
                'target' => implode(' · ', array_filter([
                    (string) ($camera['target_ref'] ?? ''),
                    (string) ($camera['scale'] ?? ''),
                    $number($camera['lens_mm'] ?? null, ' mm'),
                    ...($typed ? [
                        (string) $camera['pose_mode'],
                        'khung hình theo '.$camera['framing_ref'],
                        $number($camera['distance_m'], ' m cách'),
                        $camera['azimuth_deg'] === null ? '' : $number($camera['azimuth_deg'], '° azimuth').($camera['frame_ref'] === null ? '' : ' theo '.$camera['frame_ref']),
                        $camera['vertical_mode'] === null ? '' : $camera['vertical_mode'].' '.$number($camera['vertical_value'], ''),
                        $camera['focus_ref'] === null ? '' : 'nét '.$camera['focus_ref'].($camera['aperture_f'] === null ? '' : ' f/'.$number($camera['aperture_f'], '')),
                    ] : [
                        $number($camera['height_m'] ?? null, ' m cao'),
                        $number($camera['distance_m'] ?? null, ' m cách'),
                        $number($camera['azimuth_deg'] ?? null, '° azimuth'),
                        $number($camera['elevation_deg'] ?? null, '° elevation'),
                    ]),
                    "khung {$shot['timeline']['start_frame']}–{$shot['timeline']['end_frame']} ({$shot['timeline']['frame_count']})",
                ], static fn (string $part): bool => $part !== '')),
                'target_part' => null,
                'path' => $typed ? [
                    ...array_values(array_map(static fn (array $segment): array => [
                        'start_ms' => $segment['start_ms'],
                        'end_ms' => $segment['end_ms'],
                        'move' => implode(' · ', array_filter([
                            $segment['id'].' '.$segment['technique'].' '.$segment['direction'].' '.$segment['path_shape'],
                            $pairs((array) $segment['params'], 'key', 'value'),
                            $pairs((array) $segment['refs'], 'role', 'ref'),
                            'easing '.$segment['easing'],
                            'join '.$segment['join'],
                            "khung {$segment['start_frame']}–{$segment['end_frame']}",
                        ], static fn (string $part): bool => $part !== '')),
                        'framing' => $segment['framing'].' '.$segment['framing_ref'],
                        'description' => $segment['description'],
                        'look_at' => $segment['look_mode'].($segment['look_at_ref'] === null ? '' : ' '.$segment['look_at_ref']),
                    ], (array) $camera['path'])),
                    ...array_values(array_map(static fn (array $effect): array => [
                        'start_ms' => $effect['start_ms'],
                        'end_ms' => $effect['end_ms'],
                        'move' => implode(' · ', array_filter([
                            $effect['id'].' '.$effect['technique'].' '.$effect['direction'],
                            $pairs((array) $effect['params'], 'key', 'value'),
                            'easing '.$effect['easing'],
                            "khung {$effect['start_frame']}–{$effect['end_frame']}",
                        ], static fn (string $part): bool => $part !== '')),
                        'framing' => 'hiệu ứng',
                        'description' => $effect['description'],
                        'look_at' => $effect['refs'] === [] ? '—' : $pairs((array) $effect['refs'], 'role', 'ref'),
                    ], (array) $camera['effects'])),
                ] : array_values(array_map(static fn (array $segment): array => [
                    'start_ms' => $segment['start_ms'],
                    'end_ms' => $segment['end_ms'],
                    'move' => $segment['id'].' '.$segment['move'],
                    'framing' => $segment['framing'],
                    'description' => $segment['description'],
                    'look_at' => $segment['look_at_ref'],
                ], (array) ($camera['path'] ?? []))),
            ],
            'parts_named' => [
                ...array_map(static fn (string $ref): array => ['part' => $ref, 'name' => $name($ref), 'presentation' => 'trong khung'], array_values(array_diff((array) $shot['in_frame'], $characters))),
                ...array_map(static fn (array $row): array => ['part' => $row['ref'], 'name' => $name($row['ref']), 'presentation' => 'ngoài khung — '.$row['effect']], (array) $shot['off_frame']),
                ...array_map(static fn (array $row): array => ['part' => $row['ref'], 'name' => $name($row['ref']), 'presentation' => "phải thấy {$row['start_ms']}–{$row['end_ms']} ms: {$row['detail']}"], (array) $shot['must_show']),
            ],
            'work_items' => [],
            'people' => array_map(static fn (string $ref): array => ['character' => $ref.($name($ref) === null ? '' : ' '.$name($ref)), 'view' => 'trong khung'], $characters),
            'event_progress' => array_values(array_map(static fn (array $action): array => [
                'event_id' => $action['action_id'],
                'phase' => $action['phase']." · tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms",
                'step_ids' => $action['use_ids'],
            ], (array) $shot['actions'])),
            'composition' => $shot['composition'],
            'first_frame' => $shot['first_frame'],
            'action_timeline' => array_values(array_map(static fn (array $action): array => [
                'start_ms' => $action['start_ms'],
                'end_ms' => $action['end_ms'],
                'event_ids' => [],
                'actor_ids' => [],
                'action' => $action['action_id'].' '.$action['operation']." ({$action['phase']}, khung {$action['start_frame']}–{$action['end_frame']})",
                'result' => $action['completes'] ? 'hoàn thành trong shot' : 'tiếp ở shot sau',
            ], (array) $shot['actions'])),
            'result' => $results === [] ? null : implode(' · ', $results),
            'end_frame' => $shot['end_frame'],
            'continuity' => [
                'changes' => array_values(array_map(static fn (array $change): string => "{$change['at_ms']} ms (khung {$change['frame']}) {$change['moment']}: ".self::rows($change), (array) ($shot['states']['changes'] ?? []))),
                'carries' => self::carries((array) ($shot['states']['after'] ?? [])),
            ],
            'environment' => [
                'mode' => in_array($shot['location'], [null, ''], true) ? 'unplated' : 'background',
                'background' => implode('; ', array_map(static fn (array $use): string => $use['use_id'].' '.($use['background'] === '' ? 'unplated' : $use['background'].' '.$use['zone'])." {$use['start_ms']}–{$use['end_ms']} ms", (array) $shot['uses'])),
                'request' => null,
            ],
            'transition_in' => $shot['transition_in'] === null ? null : ['kind' => $shot['transition_in']['kind'].($shot['transition_in']['from_shot'] === '' ? '' : ' từ '.$shot['transition_in']['from_shot']).($shot['transition_in']['intent'] === '' ? '' : ' — '.$shot['transition_in']['intent'])],
            'cards' => array_values(array_map(static fn (array $row): array => ['type' => 'overlay', 'text' => $row['overlay_text'], 'from_ms' => $row['start_ms'], 'to_ms' => $row['end_ms'], 'beat' => $row['beat']], array_filter((array) ($shot['overlay'] ?? []), static fn (array $row): bool => is_string($row['overlay_text']) && trim($row['overlay_text']) !== ''))),
            'links' => ['match_from' => null, 'motif' => $shot['evidence'] === [] ? null : 'dẫn chứng '.implode(', ', array_column((array) $shot['evidence'], 'id')), 'repeat_reason' => null],
            'assumptions' => $shot['assumptions'],
        ];
    }

    /**
     * @param  array<string, mixed>  $change  a change of state inside a shot
     * @return string its placement, state and connection rows written out
     */
    private static function rows(array $change): string
    {
        return implode('; ', [
            ...array_map(static fn (array $row): string => trim("{$row['subject_ref']} {$row['presence']} {$row['location']}/{$row['zone']} {$row['relation']} {$row['anchor_ref']} {$row['pose']} {$row['condition']}"), (array) ($change['placements'] ?? [])),
            ...array_map(static fn (array $row): string => "{$row['subject_ref']} {$row['property']} {$row['value']}", (array) ($change['states'] ?? [])),
            ...array_map(static fn (array $row): string => "{$row['child_ref']} {$row['change']} {$row['parent_ref']}", (array) ($change['connections'] ?? [])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $state  the state when the shot ends (MotoShotFilmPlanner::stateAt())
     * @return list<string> what the shot hands on: every declared placement, state and connection change, and every action still in progress with its progress; what no row declares is not written
     */
    private static function carries(array $state): array
    {
        return [
            ...array_values(array_map(static fn (array $row): string => trim("{$row['subject_ref']} {$row['presence']} {$row['location']}/{$row['zone']} {$row['relation']} {$row['anchor_ref']} {$row['pose']}"), (array) ($state['placements'] ?? []))),
            ...array_values(array_map(static fn (array $row): string => "{$row['subject_ref']} {$row['property']} {$row['value']}", (array) ($state['states'] ?? []))),
            ...array_values(array_map(static fn (array $row): string => "{$row['child_ref']} {$row['change']} {$row['parent_ref']}", (array) ($state['connections'] ?? []))),
            ...array_values(array_map(static fn (array $cursor): string => "{$cursor['action_id']} đang chạy {$cursor['progress_ms']}/{$cursor['duration_ms']} ms", (array) ($state['cursors'] ?? []))),
        ];
    }
}
