<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoShotFilmPlanner;
use App\Video\Moto\MotoShotFilmSource;

/**
 * Compiles native AC references into renderer step IDs. Source data and the common action clocks stay in context.
 * The opening and the closing state are the states the first and the last frame of the shot show
 * (MotoShotFilmPlanner::stateAtFrame(), states.frames) when the handoff carries them: states.after is the state at the
 * boundary where the shot ends, so an action that completes exactly on the cut is not drawn finished in the last frame.
 * A handoff that carries no frame states is read as before, from states.before and states.after.
 * A typed camera (moto-shots-handoff-v2) is handed on whole in native_source, where Moto3DCameraCompiler reads it. The
 * layout solver places the set before any camera is compiled, so it is given the opening numbers it can read without a
 * binding: the height or the elevation the model chose (vertical_mode), the distance, and the azimuth only when it is
 * measured from the vehicle (frame_ref); the camera it lays the set out for is replaced by the compiled one.
 */
final class Moto3DFilmShotAdapter
{
    public static function shot(array $source, array $model): array
    {
        if (! MotoShotFilmSource::isShot($source)) {
            return $source;
        }

        $fps = is_int($source['timeline']['fps'] ?? null) ? $source['timeline']['fps'] : Moto3DShotDraft::FPS;
        $duration = (int) ceil($source['timeline']['frame_count'] * 1000 / $fps);
        $time = static fn (int $ms): int => max(0, intdiv((MotoShotFilmPlanner::boundaryFrame($source['timeline']['film_start_ms'] + $ms, $fps) - $source['timeline']['start_frame']) * 1000, $fps));
        $steps = [];

        foreach ($source['actions'] as $index => $action) {
            $actors = array_values(array_map(static fn (string $ref): string => substr($ref, 10), array_filter($action['actor_refs'], static fn (string $ref): bool => str_starts_with($ref, 'character:'))));
            $steps[] = [
                'id' => sprintf('STEP%02d', $index + 1), 'source_action_id' => $action['action_id'], 'source_action' => $action,
                'start_ms' => $time($action['start_ms']), 'end_ms' => min($duration, $time($action['end_ms'])),
                'actor_ids' => $actors, 'event_ids' => [], 'action' => $action['operation'].': '.($action['start_condition'] ?? '').' → '.($action['end_condition'] ?? ''), 'result' => $action['result'],
            ];
        }

        $camera = $source['camera'];
        $target = (string) $camera['target_ref'];
        $cameraRefs = MotoShotFilmSource::typedCamera($source)
            ? array_values(array_map('strval', array_column((array) $camera['bindings'], 'ref')))
            : array_values(array_unique([$target, ...array_column($camera['path'], 'look_at_ref')]));
        $unboundCamera = array_values(array_filter($cameraRefs, static fn (string $ref): bool => str_starts_with($ref, 'feature:') || str_starts_with($ref, 'zone:')));
        $camera['target'] = match (true) {
            $target === 'vehicle' => 'motorcycle', str_starts_with($target, 'part:') => 'part', str_starts_with($target, 'character:') => 'person', default => 'place'
        };
        $camera['target_part'] = str_starts_with($target, 'part:') ? substr($target, 5) : null;
        $camera['path'] = array_map(static fn (array $segment): array => array_replace($segment, ['start_ms' => $time($segment['start_ms']), 'end_ms' => $time($segment['end_ms']), 'look_at' => $segment['look_at_ref']]), $camera['path']);

        if ($camera['path'] !== []) {
            $camera['path'][count($camera['path']) - 1]['end_ms'] = $duration;
        }

        if (MotoShotFilmSource::typedCamera($source)) {
            $vertical = $camera['vertical_mode'] ?? null;
            $camera['height_m'] = $vertical === 'height' ? $camera['vertical_value'] : null;
            $camera['elevation_deg'] = $vertical === 'elevation' ? $camera['vertical_value'] : null;
            $camera['azimuth_deg'] = ($camera['frame_ref'] ?? null) === 'vehicle' ? ($camera['azimuth_deg'] ?? null) : null;
        }

        $before = $source['states']['frames']['first'] ?? $source['states']['before'];
        $last = $source['states']['frames']['last'] ?? $source['states']['after'];
        $finished = ($before['states']['vehicle|completion']['value'] ?? null) === 'finished';
        $parts = [];
        $held = [];
        $absent = [];
        $unknown = [];

        foreach ((array) ($model['manifest']['parts'] ?? []) as $part) {
            $id = (string) $part['part_id'];
            $ref = 'part:'.$id;
            $placement = $before['placements'][$ref] ?? null;
            $connection = $before['connections'][$ref] ?? null;
            $on = $finished || (($connection['change'] ?? null) === 'attach' && (($connection['parent_ref'] ?? null) === 'vehicle' || str_starts_with((string) ($connection['parent_ref'] ?? ''), 'part:')));

            if (($placement['presence'] ?? null) === 'absent' || (! in_array('vehicle', $source['in_frame'], true) && ! in_array($ref, $source['in_frame'], true))) {
                $absent[] = ['part' => $id];
            } elseif ($on) {
                $parts[] = ['part' => $id, 'presentation' => 'installed'];
            } elseif (is_array($placement)) {
                $held[$id] = ['location' => 'off_motorcycle', 'status' => 'source_placement', 'source' => $placement];
                $parts[] = ['part' => $id, 'presentation' => 'source_placement'];
            } elseif (($part['present'] ?? false) === true) {
                $unknown[] = $ref;
            }
        }

        $operating = static function (array $state): array {
            $lights = [];

            foreach ($state['states'] as $row) {
                if ($row['property'] === 'light' && str_starts_with($row['subject_ref'], 'part:')) {
                    $lights[] = ['light_id' => substr($row['subject_ref'], 5), 'state' => $row['value']];
                }
            }

            return ['vehicle_motion' => $state['states']['vehicle|motion']['value'] ?? null, 'engine' => ['state' => $state['states']['vehicle|engine']['value'] ?? null], 'lights' => $lights, 'support_refs' => []];
        };

        return [
            'id' => $source['id'], 'scene' => $source['scene'], 'purpose' => $source['purpose'], 'first_frame' => $source['first_frame'], 'end_frame' => $source['end_frame'],
            'native_source' => $source, 'native_unplaced' => $unknown, 'native_fps' => $fps,
            'native_unbound_camera' => $unboundCamera,
            'native_unresolved_refs' => array_values(array_unique(array_filter([...$source['in_frame'], ...$cameraRefs], static fn (string $ref): bool => str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')))),
            'render_duration_ms' => $duration, 'used_start_ms' => 0, 'used_duration_ms' => $duration,
            'camera' => $camera, 'action_timeline' => $steps, 'people' => MotoShotFilmSource::people($source), 'parts' => $parts, 'held_parts' => $held, 'absent_parts' => $absent,
            'operating_start' => $operating($before), 'operating_end' => $operating($last),
            'environment' => ['mode' => 'background', 'background' => $source['uses'][0]['background'] ?? null],
            'composition' => $source['composition'], 'continuity' => ['changes' => [], 'carries' => []],
        ];
    }
}
