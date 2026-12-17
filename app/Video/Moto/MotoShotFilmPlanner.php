<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The handoff of a shot plan of moto-shots-v4: the shots as the answer states them, with what code derives from the
 * answer and the input the run pinned — film times and frames, the progress of every action across its shots, the
 * states before and after each shot and every change inside it, the references each shot depends on, the objects of
 * its plates, the sound and overlay of its beats copied from the script, and the evidence it cites. Nothing is read
 * from a render, an image or the model registry, so the same stored run always gives the same handoff.
 */
final class MotoShotFilmPlanner
{
    public const VERSION = 'moto-shots-handoff-v1';

    /** @var string the handoff of a plan whose camera is typed (moto-shots-canonical-v1): everything of moto-shots-handoff-v1 but the camera, which is handed on as the model chose it — the opening camera, its path segments and its effects — beside what PHP derives of it (ids, starts, frames, the focal length and the focus in force, the frames of reference valid when the shot opens, the references it must be bound to) and the hash of that intent */
    public const VERSION_CAMERA = 'moto-shots-handoff-v2';

    /** @var list<string> the fields of the opening camera the model chose; every other key of a handed-on camera is derived by PHP */
    public const CAMERA_SOURCE = ['pose_mode', 'target_ref', 'framing_ref', 'frame_ref', 'scale', 'lens_mm', 'distance_m', 'azimuth_deg', 'vertical_mode', 'vertical_value', 'focus_ref', 'aperture_f'];

    /** @var list<string> the fields of a path segment the model chose */
    public const SEGMENT_SOURCE = ['end_ms', 'technique', 'framing', 'framing_ref', 'look_mode', 'look_at_ref', 'direction', 'path_shape', 'easing', 'join', 'params', 'refs', 'description'];

    /** @var list<string> the fields of an effect the model chose */
    public const EFFECT_SOURCE = ['start_ms', 'end_ms', 'technique', 'direction', 'easing', 'params', 'refs', 'description'];

    /** @var string how code turns milliseconds into frames: a boundary at t ms is frame floor(t × fps / 1000 + 0.5) of the cumulative film time, and an interval [start, end) holds the frames from the boundary of its start to the boundary of its end */
    public const FRAME_POLICY = 'moto-shots-frames-v1';

    /** @var string how the state a frame shows is told: frames run from start_frame, included, to end_frame, excluded, so the last frame of a shot is end_frame − 1; frame k shows every row whose moment, turned into a frame by FRAME_POLICY, is not after k, applied in the order of events(). states.after is the state at the boundary where the shot ends and is never the picture of its last frame */
    public const FRAME_STATE = 'moto-shots-frame-state-v1';

    /**
     * @return int the frame boundary of a film time: floor(t × fps / 1000 + 0.5), in whole numbers
     */
    public static function boundaryFrame(int $filmMs, int $fps): int
    {
        return intdiv(2 * $filmMs * $fps + 1000, 2000);
    }

    /**
     * @return array{start_frame: int, end_frame: int, frame_count: int} the frames of a film interval [start, end)
     */
    public static function frames(int $filmStartMs, int $filmEndMs, int $fps): array
    {
        $start = self::boundaryFrame($filmStartMs, $fps);
        $end = self::boundaryFrame($filmEndMs, $fps);

        return ['start_frame' => $start, 'end_frame' => $end, 'frame_count' => $end - $start];
    }

    /** Signed rounding error in milliseconds, kept as an exact fraction to survive JSON round trips. */
    public static function quantization(int $startMs, int $endMs, int $fps): array
    {
        return [
            'start_error_ms' => ['numerator' => self::boundaryFrame($startMs, $fps) * 1000 - $startMs * $fps, 'denominator' => $fps],
            'end_error_ms' => ['numerator' => self::boundaryFrame($endMs, $fps) * 1000 - $endMs * $fps, 'denominator' => $fps],
        ];
    }

    /** Events use scene time. At a shared boundary completion precedes the next action's precondition. */
    public static function events(array $scene, array $times): array
    {
        $events = [['at_ms' => 0, 'priority' => -1, 'order' => -1, 'moment' => 'start', 'action_id' => null]];

        foreach ((array) $scene['action_ids'] as $order => $id) {
            if (! isset($times[$id])) {
                continue;
            }

            $events[] = ['at_ms' => $times[$id]['start'], 'priority' => 1, 'order' => $order, 'moment' => 'before:'.$id, 'action_id' => $id];
            $events[] = ['at_ms' => $times[$id]['end'], 'priority' => 0, 'order' => $order, 'moment' => 'after:'.$id, 'action_id' => $id];
        }

        $events[] = ['at_ms' => (int) $scene['duration_ms'], 'priority' => 2, 'order' => count((array) $scene['action_ids']), 'moment' => 'end', 'action_id' => null];
        usort($events, static fn (array $a, array $b): int => [$a['at_ms'], $a['priority'], $a['order']] <=> [$b['at_ms'], $b['priority'], $b['order']]);

        return array_map(static fn (array $event): array => $event + [
            'placements' => array_values(array_filter((array) $scene['placements'], static fn (array $row): bool => $row['moment'] === $event['moment'])),
            'states' => array_values(array_filter((array) $scene['states'], static fn (array $row): bool => $row['moment'] === $event['moment'])),
            'connections' => str_starts_with($event['moment'], 'after:') ? array_values(array_filter((array) $scene['connections'], static fn (array $row): bool => $row['action'] === $event['action_id'])) : [],
        ], $events);
    }

    /**
     * The state of a scene at a moment, from its rows and the times its actions play: the rows of moment start; then,
     * chronologically, the before: rows once an action has started and its after: rows and
     * connection changes once it has completed; the rows of moment end once the scene has ended. A later row of the same
     * key replaces an earlier one; a key no row states stays out — it is unknown, never off, absent or removed. An action
     * that has started and not completed is a cursor with its progress.
     *
     * @param  array<string, mixed>  $scene  a scene of the input's scene plan
     * @param  array<string, array{start: int, end: int}>  $times  the scene time each action of the scene starts and completes
     * @param  int  $at  milliseconds from the scene's start
     * @return array{placements: array<string, array<string, mixed>>, states: array<string, array<string, mixed>>, connections: array<string, array<string, mixed>>, cursors: list<array{action_id: string, progress_ms: int, duration_ms: int}>}
     */
    public static function stateAt(array $scene, array $times, int $at): array
    {
        $state = ['placements' => [], 'states' => [], 'connections' => [], 'cursors' => []];
        foreach (self::events($scene, $times) as $event) {
            if ($event['at_ms'] > $at) {
                break;
            }

            foreach ($event['placements'] as $row) {
                $state['placements'][$row['subject_ref']] = $row;
            }

            foreach ($event['states'] as $row) {
                $state['states'][$row['subject_ref'].'|'.$row['property']] = $row;
            }

            foreach ($event['connections'] as $row) {
                $state['connections'][$row['child_ref']] = $row;
            }
        }

        foreach (array_intersect_key($times, array_flip((array) $scene['action_ids'])) as $actionId => $time) {
            if ($time['start'] <= $at && $at < $time['end']) {
                $state['cursors'][] = ['action_id' => (string) $actionId, 'progress_ms' => $at - $time['start'], 'duration_ms' => $time['end'] - $time['start']];
            }
        }

        return $state;
    }

    /**
     * The state a frame of the film shows (FRAME_STATE): the rows of every event of the scene whose film time falls on
     * a frame not after this one, in the order of events(); an action whose first frame is not after this one and whose
     * end falls on a later frame is a cursor with the frames it has played. The keyframe and the 3D module read the
     * first and the last frame of a shot through this one function.
     *
     * @param  array<string, mixed>  $scene  a scene of the input's scene plan
     * @param  array<string, array{start: int, end: int}>  $times  the scene time each action of the scene starts and completes
     * @param  int  $frame  a frame of the film
     * @return array{frame: int, placements: array<string, array<string, mixed>>, states: array<string, array<string, mixed>>, connections: array<string, array<string, mixed>>, cursors: list<array{action_id: string, progress_frames: int, duration_frames: int}>}
     */
    public static function stateAtFrame(array $scene, array $times, int $frame, int $fps): array
    {
        $sceneStart = (int) ($scene['start_ms'] ?? 0);
        $state = ['frame' => $frame, 'placements' => [], 'states' => [], 'connections' => [], 'cursors' => []];

        foreach (self::events($scene, $times) as $event) {
            if (self::boundaryFrame($sceneStart + $event['at_ms'], $fps) > $frame) {
                continue;
            }

            foreach ($event['placements'] as $row) {
                $state['placements'][$row['subject_ref']] = $row;
            }

            foreach ($event['states'] as $row) {
                $state['states'][$row['subject_ref'].'|'.$row['property']] = $row;
            }

            foreach ($event['connections'] as $row) {
                $state['connections'][$row['child_ref']] = $row;
            }
        }

        foreach (array_intersect_key($times, array_flip((array) $scene['action_ids'])) as $actionId => $time) {
            $from = self::boundaryFrame($sceneStart + $time['start'], $fps);
            $to = self::boundaryFrame($sceneStart + $time['end'], $fps);

            if ($from <= $frame && $frame < $to) {
                $state['cursors'][] = ['action_id' => (string) $actionId, 'progress_frames' => $frame - $from, 'duration_frames' => $to - $from];
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $document  a moto-shots-v4 document that passed its schema
     * @param  array<string, mixed>  $context  the check context pinned with the run (MotoShotFilmInput::build() and the format)
     * @return array<string, mixed> the handoff: version, format, status, frame policy, film, sources, shots, coverage, ledger, conflicts, blocking, execution gaps, flags and every reference that resolved to nothing
     */
    public static function plan(array $document, array $context): array
    {
        [$data] = MotoShotsFilmCheck::read((array) ($document['data'] ?? []));
        $input = (array) ($context['input'] ?? []);
        $index = MotoShotFilmInput::index($input);
        $fps = max(1, (int) ($input['film']['fps'] ?? 1));
        $scenes = array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id');
        $actions = array_column((array) ($input['scene_plan']['actions'] ?? []), null, 'id');
        $uses = array_column((array) ($input['scene_plan']['uses'] ?? []), null, 'id');
        $beats = array_column((array) ($input['beats'] ?? []), null, 'id');
        $plates = (array) ($context['plate_objects'] ?? []);
        $originalPlaces = array_column((array) ($context['originals']['locations']['locations'] ?? []), null, 'id');
        $originalBackgrounds = array_column((array) ($context['originals']['locations']['backgrounds'] ?? []), null, 'id');
        $gaps = array_column((array) ($context['execution_gaps'] ?? []), null, 'source_action_id');
        $times = self::actionTimes($data['shots']);
        $sceneTimes = [];

        foreach ($times as $actionId => $time) {
            $sceneTimes[(string) ($actions[$actionId]['scene'] ?? '')][$actionId] = $time;
        }

        $shots = [];
        $unresolved = [];
        $compact = isset($context['codec_version']);
        $typed = isset($context['camera_catalog']);
        $catalog = $typed ? (array) $context['camera_catalog'] : [];
        $cameraRules = $typed ? ['catalog' => MotoCameraCatalog::pin($catalog), 'camera_check' => $context['camera_check_version'] ?? MotoShotsCameraCheck::VERSION, 'frame_resolver' => $context['frame_resolver_version'] ?? MotoShotFrameResolver::VERSION, 'codec' => $context['codec_version'] ?? MotoShotsCameraCodec::VERSION] : [];
        $format = $typed ? MotoContract::SHOTS_CANONICAL_V1 : MotoContract::SHOTS_FORMAT_V4;
        $cited = [];

        foreach ((array) ($context['provenance']['evidence'] ?? []) as $evidenceId => $entry) {
            $cited[(string) $entry['ref']][] = (string) $evidenceId;
        }

        $previousScene = null;

        foreach ($data['shots'] as $order => $shot) {
            $scene = $scenes[$shot['scene']] ?? null;
            $sceneStart = (int) ($scene['start_ms'] ?? 0);
            $start = self::ms($shot['start_ms']);
            $end = self::ms($shot['end_ms']);
            $film = static fn (int $ms): int => $sceneStart + $start + $ms;
            $span = static fn (int $from, int $to): array => ['film_start_ms' => $film($from), 'film_end_ms' => $film($to), 'quantization' => self::quantization($film($from), $film($to), $fps)] + self::frames($film($from), $film($to), $fps);
            $shotUses = array_values(array_map(static function (array $row) use ($uses, $span): array {
                $use = $uses[$row['use_id']] ?? [];

                return ['use_id' => $row['use_id'], 'beat' => $use['beat'] ?? null, 'portion' => $use['portion'] ?? null, 'background' => $use['background'] ?? null, 'location' => $use['location'] ?? null, 'zone' => $use['zone'] ?? null, 'start_ms' => self::ms($row['start_ms']), 'end_ms' => self::ms($row['end_ms'])] + $span(self::ms($row['start_ms']), self::ms($row['end_ms']));
            }, $shot['use_spans']));
            $shotActions = array_values(array_map(static function (array $row) use ($actions, $times, $gaps, $span, $start, $context): array {
                $from = self::ms($row['start_ms']);
                $to = self::ms($row['end_ms']);
                $time = $times[$row['action_id']] ?? ['start' => $start + $from, 'end' => $start + $to];

                return [
                    'action_id' => $row['action_id'],
                    'source_action_id' => $row['action_id'],
                    'operation' => $actions[$row['action_id']]['operation'] ?? null,
                    'actor_refs' => $actions[$row['action_id']]['actor_refs'] ?? [],
                    'subject_refs' => $actions[$row['action_id']]['subject_refs'] ?? [],
                    'roles' => $actions[$row['action_id']]['roles'] ?? [],
                    'hand' => $actions[$row['action_id']]['hand'] ?? null,
                    'start_condition' => $actions[$row['action_id']]['start_condition'] ?? null,
                    'end_condition' => $actions[$row['action_id']]['end_condition'] ?? null,
                    'result' => $actions[$row['action_id']]['result'] ?? null,
                    'execution' => $context['executions'][$row['action_id']] ?? null,
                    'phase' => $row['phase'],
                    'start_ms' => $from,
                    'end_ms' => $to,
                    'use_ids' => self::words($row['use_ids']),
                    'progress_start_ms' => $start + $from - $time['start'],
                    'progress_end_ms' => $start + $to - $time['start'],
                    'duration_ms' => $time['end'] - $time['start'],
                    'starts' => in_array($row['phase'], ['whole', 'start'], true),
                    'completes' => in_array($row['phase'], ['whole', 'finish'], true),
                    'execution_gap' => isset($gaps[$row['action_id']]),
                ] + $span($from, $to);
            }, $shot['action_spans']));
            $appearance = MotoShotFilmInput::dependencies(self::shownRefs($shot, $actions), $input, $index, $shot['scene']);
            $unresolved = [...$unresolved, ...array_map(static fn (array $entry): array => ['shot' => $shot['id']] + $entry, $appearance['unresolved'])];
            $backgrounds = array_values(array_unique(array_filter(array_column($shotUses, 'background'), static fn (mixed $id): bool => is_string($id) && $id !== '')));
            $evidence = [];

            foreach ($shot['evidence_refs'] as $id) {
                $evidence[] = MotoShotFilmInput::evidence($input, $id) ?? ['id' => $id, 'source' => null, 'path' => null, 'value' => null];
            }

            $sceneActionTimes = $sceneTimes[$shot['scene']] ?? [];
            $states = $scene === null ? null : self::shotStates($scene, $sceneActionTimes, $start, $end, $sceneStart, $fps, $compact);
            $provenance = $compact ? ['source_provenance' => self::sourceProvenance($scene, $previousScene !== $shot['scene'], array_column($shot['action_spans'], 'action_id'), (array) ($states['changes'] ?? []), $actions, $input, $cited)] : [];
            $previousScene = $shot['scene'];
            $shots[] = [
                'format' => $format,
                'id' => $shot['id'],
                'scene' => $shot['scene'],
                'order' => $order + 1,
                'timeline' => ['start_ms' => $start, 'end_ms' => $end, 'duration_ms' => $end - $start] + $span(0, $end - $start) + ($typed ? ['fps' => $fps] : []),
                'purpose' => $shot['purpose'],
                'location' => $shotUses[0]['location'] ?? null,
                'uses' => $shotUses,
                'actions' => $shotActions,
                'in_frame' => $shot['in_frame'],
                'off_frame' => $shot['off_frame'],
                'must_show' => array_values(array_map(static fn (array $row): array => ['ref' => $row['ref'], 'start_ms' => self::ms($row['start_ms']), 'end_ms' => self::ms($row['end_ms']), 'detail' => $row['detail']] + $span(self::ms($row['start_ms']), self::ms($row['end_ms'])), $shot['must_show'])),
                'camera' => $shot['camera'] === null ? null : ($typed ? self::typedCamera($shot, $span, $film(0), $film($end - $start), $catalog, $cameraRules,$scene === null ? [] : MotoShotFrameResolver::frames(self::stateAt($scene, $sceneActionTimes, $start), $shotUses[0]['location'] ?? null, $index), $index) : [
                    'target_ref' => $shot['camera']['target_ref'],
                    'scale' => $shot['camera']['scale'],
                    'lens_mm' => self::number($shot['camera']['lens_mm']),
                    'height_m' => self::number($shot['camera']['height_m']),
                    'distance_m' => self::number($shot['camera']['distance_m']),
                    'azimuth_deg' => self::number($shot['camera']['azimuth_deg']),
                    'elevation_deg' => self::number($shot['camera']['elevation_deg']),
                    'path' => array_values(array_map(static fn (array $row): array => ['id' => $row['id'], 'start_ms' => self::ms($row['start_ms']), 'end_ms' => self::ms($row['end_ms']), 'move' => $row['move'], 'framing' => $row['framing'], 'look_at_ref' => $row['look_at_ref'], 'description' => $row['description']], $shot['camera_path'])),
                ]),
                'composition' => $shot['composition'],
                'first_frame' => $shot['first_frame'],
                'end_frame' => $shot['end_frame'],
                'results' => array_values(array_map(static fn (array $row): array => [
                    'source_refs' => self::words($row['source_refs']),
                    'texts' => array_values(array_map(static fn (string $ref): array => ['ref' => $ref, 'text' => self::resultText($ref, $actions, $beats)], self::words($row['source_refs']))),
                    'at_ms' => self::ms($row['at_ms']),
                    'until_ms' => self::ms($row['until_ms']),
                    'must_show_refs' => self::words($row['must_show_refs']),
                ] + $span(self::ms($row['at_ms']), self::ms($row['until_ms'])), $shot['results'])),
                'transition_in' => $shot['transition_in'],
                'states' => $states,
                'appearance' => array_map(static fn (array $entry): array => $entry + ['data' => self::referenceData($entry['ref'], $input, $index)], $appearance['refs']),
                'environment' => [
                    'location' => $shotUses[0]['location'] ?? null,
                    'place' => $originalPlaces[$shotUses[0]['location'] ?? ''] ?? $index['location'][$shotUses[0]['location'] ?? ''] ?? null,
                    'backgrounds' => array_values(array_map(static fn (string $id): array => ['id' => $id, 'objects' => array_values((array) ($plates[$id] ?? [])), 'source_record' => $originalBackgrounds[$id] ?? null] + ($index['background'][$id] ?? []), $backgrounds)),
                    'continuity' => $input['location_continuity'] ?? null,
                ] + (isset($context[MotoLocationLayout::KEY]) ? ['uses' => MotoLocationLayout::usesOf($context[MotoLocationLayout::KEY], $shotUses)] : []),
                'sound' => self::beatContent($shotUses, $beats, 'sound_intent'),
                'overlay' => self::beatContent($shotUses, $beats, 'overlay_text'),
                'evidence' => $evidence,
                'assumptions' => $shot['assumptions'],
            ] + $provenance;
        }

        $conflicts = $data['conflicts'];
        $blocking = array_filter($conflicts, static fn (array $row): bool => $row['blocking'] === 'true') !== [];
        $total = (int) ($input['film']['total_ms'] ?? 0);

        return [
            'version' => $typed ? self::VERSION_CAMERA : self::VERSION,
            'format' => $format,
            'status' => is_string($document['status'] ?? null) ? $document['status'] : null,
            'frame_policy' => ['version' => self::FRAME_POLICY, 'fps' => $fps, 'boundary' => 'floor(t_ms * fps / 1000 + 0.5)', 'interval' => '[start, end)'],
            'film' => ['aspect_ratio' => $input['film']['aspect_ratio'] ?? null, 'fps' => $fps, 'total_ms' => $total, 'total_frames' => self::boundaryFrame($total, $fps), 'music_brief' => $input['film']['music_brief'] ?? null],
            'sources' => (array) ($context['sources'] ?? []),
            'versions' => ['input' => is_string($context['input_format'] ?? null) ? $context['input_format'] : MotoContract::SHOTS_INPUT_V15, 'check' => $context['check_version'] ?? MotoShotsFilmCheck::VERSION, 'planner' => $typed ? self::VERSION_CAMERA : self::VERSION, 'frame_policy' => self::FRAME_POLICY] + (array) ($context['contract_pins'] ?? [])
                + ($compact ? ['wire_format' => $context['wire_format'] ?? MotoContract::SHOTS_FORMAT_V5, 'canonical_format' => $format, 'codec' => $context['codec_version'], 'schedule_check' => $context['schedule_check_version'] ?? null, 'frame_state' => self::FRAME_STATE, 'provenance' => $context['provenance']['version'] ?? null] : [])
                + ($typed ? ['camera_catalog' => $cameraRules['catalog'], 'camera_check' => $cameraRules['camera_check'], 'frame_resolver' => $cameraRules['frame_resolver']] : []),
            ...($typed ? ['camera_intent_hash' => \App\Video\Superyacht\Support\CanonicalJson::hash(array_map(static fn (array $shot): array => ['shot' => $shot['id'], 'intent_hash' => $shot['camera']['intent_hash'] ?? null], $shots))] : []),
            'content' => $input,
            'execution_catalog' => (array) ($context['operations'] ?? []),
            'shots' => $shots,
            'coverage' => self::coverage($shots),
            'ledger' => self::ledger($shots, $scenes, $actions, $fps),
            'conflicts' => $conflicts,
            'blocking' => $blocking,
            'execution_gaps' => array_values($gaps),
            'flags' => ['status' => $document['status'] ?? null, 'blocking' => $blocking, 'execution_gap_actions' => array_values(array_map('strval', array_keys($gaps)))],
            'unresolved' => $unresolved,
        ];
    }

    /**
     * The camera of a shot of moto-shots-handoff-v2. Every field the model chose is handed on under the name the answer
     * gives it (CAMERA_SOURCE, SEGMENT_SOURCE, EFFECT_SOURCE), a whole number as an int; what PHP derives is the id and
     * the start of each segment, the id of each effect, the film times and frames of both, the focal length and the
     * focus in force through the shot, the frames of reference valid when the shot opens, and the references the camera
     * must be bound to in a 3D build. Nothing here is geometry: a height from an elevation, an offset or a path in
     * metres is solved where a build has the transforms.
     *
     * @param  array<string, mixed>  $shot  a decoded shot of moto-shots-canonical-v1
     * @param  \Closure(int, int): array<string, mixed>  $span  the film times and frames of an interval of the shot
     * @param  array<string, mixed>  $catalog  the camera catalog the run pinned
     * @param  array<string, mixed>  $rules  the pins of the catalog and of the versioned camera rules
     * @param  list<string>  $frames  MotoShotFrameResolver::frames() when the shot opens
     * @param  array<string, mixed>  $index  MotoShotFilmInput::index() of the input
     * @return array<string, mixed>
     */
    private static function typedCamera(array $shot, \Closure $span, int $filmStart, int $filmEnd, array $catalog, array $rules, array $frames, array $index): array
    {
        $camera = self::whole(array_intersect_key((array) $shot['camera'], array_flip(self::CAMERA_SOURCE)));
        $techniques = MotoCameraCatalog::techniques($catalog);
        $controls = (array) ($catalog['effects']['controls'] ?? []);
        $path = array_values(array_map(static fn (array $segment): array => self::whole($segment) + $span($segment['start_ms'], $segment['end_ms']), (array) $shot['camera_path']));
        $effects = array_values(array_map(static fn (array $effect): array => self::whole($effect) + $span($effect['start_ms'], $effect['end_ms']), (array) ($shot['camera_effects'] ?? [])));
        $writers = [...$path, ...$effects];
        usort($writers, static fn (array $one, array $other): int => $one['start_ms'] <=> $other['start_ms']);
        $lens = [];
        $focus = [];
        $lensNow = $camera['lens_mm'];
        $focusNow = $camera['focus_ref'];

        foreach ($writers as $row) {
            $control = $controls[$row['technique']] ?? null;
            $window = ['by' => $row['id'], 'start_ms' => $row['start_ms'], 'end_ms' => $row['end_ms']];

            if ($control === 'focal_length') {
                $to = array_column((array) $row['params'], 'value', 'key')['end_lens_mm'] ?? $lensNow;
                $lens[] = $window + ['from_mm' => $lensNow, 'to_mm' => $to];
                $lensNow = $to;
            } elseif ($control === 'focus') {
                $to = array_column((array) $row['refs'], 'ref', 'role')['focus_to'] ?? $focusNow;
                $focus[] = $window + ['from_ref' => $focusNow, 'to_ref' => $to];
                $focusNow = $to;
            }
        }

        $bindings = [];
        $bind = static function (mixed $ref, string $role, string $by, array $needs) use (&$bindings, $index): void {
            if (! is_string($ref) || $ref === '') {
                return;
            }

            $bindings[$ref] ??= ['ref' => $ref, 'kind' => MotoShotFilmInput::kindOf($ref, $index, MotoShotsFilmCheck::AIM_KINDS), 'roles' => [], 'needs' => [], 'by' => []];
            $bindings[$ref]['roles'] = array_values(array_unique([...$bindings[$ref]['roles'], $role]));
            $bindings[$ref]['needs'] = array_values(array_unique([...$bindings[$ref]['needs'], ...$needs]));
            $bindings[$ref]['by'] = array_values(array_unique([...$bindings[$ref]['by'], $by]));
        };
        $bind($camera['target_ref'], 'target', 'camera', ['position']);
        $bind($camera['framing_ref'], 'framing', 'camera', ['bounds']);
        $bind($camera['frame_ref'], 'frame', 'camera', ['transform']);
        $bind($camera['focus_ref'], 'focus', 'camera', ['focus_distance']);

        foreach ($writers as $row) {
            $declared = (array) ($techniques[$row['technique']]['bindings'] ?? []);
            $bind($row['framing_ref'] ?? null, 'framing', $row['id'], ['bounds']);
            $bind($row['look_at_ref'] ?? null, 'look_at', $row['id'], ['position', ...array_values(array_intersect($declared, ['trajectory', 'heading']))]);

            foreach ((array) $row['refs'] as $entry) {
                $bind($entry['ref'], (string) $entry['role'], $row['id'], $entry['role'] === 'rig' ? ['rig_transform'] : ['focus_distance']);
            }
        }

        $intent = ['camera' => $camera, 'path' => array_map(static fn (array $segment): array => array_intersect_key($segment, array_flip(['start_ms', ...self::SEGMENT_SOURCE])), $path), 'effects' => array_map(static fn (array $effect): array => array_intersect_key($effect, array_flip(self::EFFECT_SOURCE)), $effects), 'timeline' => ['film_start_ms' => $filmStart, 'film_end_ms' => $filmEnd], 'rules' => $rules];

        return $camera + [
            'path' => $path,
            'effects' => $effects,
            'derived' => [
                'fields' => ['path.*.id', 'path.*.start_ms', 'path.*.film_start_ms', 'path.*.film_end_ms', 'path.*.start_frame', 'path.*.end_frame', 'path.*.frame_count', 'path.*.quantization', 'effects.*.id', 'effects.*.film_start_ms', 'effects.*.film_end_ms', 'effects.*.start_frame', 'effects.*.end_frame', 'effects.*.frame_count', 'effects.*.quantization', 'derived', 'bindings', 'intent_hash'],
                'frames_at_open' => $frames,
                'lens' => $lens,
                'focus' => $focus,
            ],
            'bindings' => array_values($bindings),
            'intent_hash' => \App\Video\Superyacht\Support\CanonicalJson::hash($intent),
        ];
    }

    /**
     * @return mixed the same value with every whole float as an int, at any depth, so a handoff or a camera plan reads the same after it is stored as JSON
     */
    public static function whole(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $entry): mixed => self::whole($entry), $value);
        }

        return is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /**
     * @param  list<array<string, mixed>>  $shots  the decoded shots
     * @return array<string, array{start: int, end: int}> the scene time each action starts (its first span) and completes (the end of its whole or finish span; the end of its last span when it has none)
     */
    public static function actionTimes(array $shots): array
    {
        $times = [];

        foreach ($shots as $shot) {
            $offset = self::ms($shot['start_ms']);

            foreach ($shot['action_spans'] as $row) {
                $from = $offset + self::ms($row['start_ms']);
                $to = $offset + self::ms($row['end_ms']);
                $time = $times[$row['action_id']] ?? null;
                $times[$row['action_id']] = ['start' => $time === null ? $from : min($time['start'], $from), 'end' => $time === null ? $to : max($time['end'], $to)];
            }
        }

        return $times;
    }

    /**
     * @param  array<string, mixed>  $shot  a decoded shot
     * @param  array<string, array<string, mixed>>  $actions  the actions of the scene plan by id
     * @return list<string> the references the shot shows or plays: its in_frame, what its camera aims at, frames and focuses on — the target, and for a typed camera also the framing references, the focus and the two ends of a rack focus — then the actors and subjects of every action it plays, each once; never unknown. The frame of reference an angle is measured in and the rig of a point of view are not shown by being named: they are bindings of the camera (typedCamera())
     */
    public static function shownRefs(array $shot, array $actions): array
    {
        $refs = [...$shot['in_frame'], ...array_column((array) ($shot['off_frame'] ?? []), 'ref'), ...(isset($shot['camera']['target_ref']) ? [$shot['camera']['target_ref']] : []), ...array_column((array) ($shot['camera_path'] ?? []), 'look_at_ref')];

        if (MotoShotsFilmCheck::typed($shot)) {
            $refs = [...$refs, $shot['camera']['framing_ref'] ?? null, $shot['camera']['focus_ref'] ?? null, ...array_column((array) $shot['camera_path'], 'framing_ref')];

            foreach ([...(array) $shot['camera_path'], ...(array) ($shot['camera_effects'] ?? [])] as $row) {
                $refs = [...$refs, ...array_column(array_filter((array) ($row['refs'] ?? []), static fn (array $entry): bool => ($entry['role'] ?? null) !== 'rig'), 'ref')];
            }
        }

        foreach ($shot['action_spans'] as $row) {
            $refs = [...$refs, ...(array) ($actions[$row['action_id']]['actor_refs'] ?? []), ...(array) ($actions[$row['action_id']]['subject_refs'] ?? []), ...array_column((array) ($actions[$row['action_id']]['roles'] ?? []), 'ref')];
        }

        return array_values(array_unique(array_filter(array_map('strval', $refs), static fn (string $ref): bool => $ref !== '' && $ref !== MotoScenesFilmCheck::UNKNOWN)));
    }

    public static function referenceData(string $ref, array $input, array $index): ?array
    {
        if ($ref === 'vehicle') {
            return (array) ($input['design']['motorcycle'] ?? []) + ['rider_interface' => $input['design']['rider_interface'] ?? [], 'operational_limits' => $input['design']['operational_limits'] ?? []];
        }

        [$kind, $id] = array_pad(explode(':', $ref, 2), 2, '');
        $data = $index[$kind][$id] ?? null;

        if (in_array($kind, ['configuration', 'light'], true) && is_string($data)) {
            $rows = $index['part'][$data][$kind === 'light' ? 'lighting' : 'configurations'] ?? [];

            return array_column($rows, null, 'id')[$id] ?? null;
        }

        return is_array($data) ? $data : null;
    }

    private static function beatContent(array $uses, array $beats, string $field): array
    {
        $rows = [];

        foreach ($uses as $use) {
            $id = $use['beat'];
            $rows[] = ['beat' => $id, 'use_id' => $use['use_id'], 'start_ms' => $use['start_ms'], 'end_ms' => $use['end_ms'], $field => $beats[$id][$field] ?? null];
        }

        return $rows;
    }

    /**
     * @return int a decimal cell of whole milliseconds, 0 when it holds none (the check refuses such a cell)
     */
    public static function ms(mixed $cell): int
    {
        return is_int($cell) ? $cell : (is_string($cell) && preg_match('/^(0|[1-9]\d{0,8})$/', $cell) === 1 ? (int) $cell : 0);
    }

    /**
     * @return list<string> the space-separated words of a cell
     */
    public static function words(string $cell): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($cell)) ?: [], static fn (string $word): bool => $word !== ''));
    }

    /**
     * @return int|float|null a decimal cell, a whole number as an int so the handoff reads the same after it is stored as JSON; null for "" or a cell that is not a number
     */
    private static function number(string $cell): int|float|null
    {
        if (preg_match('/^-?\d+(\.\d+)?$/', $cell) !== 1) {
            return null;
        }

        $value = (float) $cell;

        return floor($value) === $value ? (int) $value : $value;
    }

    /**
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, array<string, mixed>>  $beats
     * @return mixed the result text a result reference names, copied from the scene plan or the script; null for a reference that names none
     */
    private static function resultText(string $ref, array $actions, array $beats): mixed
    {
        if (preg_match('/^(action|beat):([^:]+):result$/', $ref, $match) !== 1) {
            return null;
        }

        return $match[1] === 'action' ? ($actions[$match[2]]['result'] ?? null) : ($beats[$match[2]]['result'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $scene
     * @param  array<string, array{start: int, end: int}>  $times
     * @return array{before: array<string, mixed>, after: array<string, mixed>, changes: list<array<string, mixed>>} the state when the shot starts, the state when it ends, and every moment inside it where rows apply, with its time and frame
     */
    private static function shotStates(array $scene, array $times, int $start, int $end, int $sceneStart, int $fps, bool $frames = false): array
    {
        $changes = [];

        foreach (self::events($scene, $times) as $event) {
            $at = $event['at_ms'];
            $rows = array_intersect_key($event, array_flip(['placements', 'states', 'connections']));

            if ($at > $start && $at < $end && array_filter($rows) !== []) {
                $changes[] = ['moment' => $event['moment'], 'action_id' => $event['action_id'], 'at_ms' => $at - $start, 'film_ms' => $sceneStart + $at, 'frame' => self::boundaryFrame($sceneStart + $at, $fps)] + $rows;
            }
        }

        return ['before' => self::stateAt($scene, $times, $start), 'after' => self::stateAt($scene, $times, $end), 'changes' => $changes]
            + ($frames ? ['frames' => [
                'policy' => self::FRAME_STATE,
                'first' => self::stateAtFrame($scene, $times, self::boundaryFrame($sceneStart + $start, $fps), $fps),
                'last' => self::stateAtFrame($scene, $times, self::boundaryFrame($sceneStart + $end, $fps) - 1, $fps),
            ]] : []);
    }

    /**
     * @param  ?array<string, mixed>  $scene  the scene of the shot
     * @param  bool  $opensScene  whether the shot is the first of its scene, entered by the transition the source holds
     * @param  list<string>  $actionIds  the actions the shot plays
     * @param  list<array<string, mixed>>  $changes  the rows that apply inside the shot
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $cited  the evidence ids of the scene run each IN: path stands for
     * @return list<array{ref: string, source_ids: list<string>, about: list<string>, path: ?string, value: mixed}> the source PHP itself finds the shot rests on, apart from what the model cites: the transition into its scene, the actions it plays and the rows that change inside it, each with the field of the input that holds it
     */
    private static function sourceProvenance(?array $scene, bool $opensScene, array $actionIds, array $changes, array $actions, array $input, array $cited): array
    {
        $refs = [];
        $note = static function (mixed $ref, string $about) use (&$refs): void {
            if (is_string($ref) && $ref !== '') {
                $refs[$ref][] = $about;
            }
        };

        if ($opensScene) {
            $note($scene['transition']['evidence_ref'] ?? null, 'transition');
        }

        foreach ($actionIds as $actionId) {
            foreach ((array) ($actions[$actionId]['evidence_refs'] ?? []) as $ref) {
                $note($ref, 'action:'.$actionId);
            }
        }

        foreach ($changes as $change) {
            foreach (['placements', 'states', 'connections'] as $group) {
                foreach ((array) ($change[$group] ?? []) as $row) {
                    $note($row['evidence_ref'] ?? null, $change['moment']);
                }
            }
        }

        return array_values(array_map(static function (string $ref, array $about) use ($input, $cited): array {
            $read = MotoShotFilmInput::evidence($input, $ref);

            return ['ref' => $ref, 'source_ids' => $cited[$ref] ?? [], 'about' => array_values(array_unique($about)), 'path' => $read['path'] ?? null, 'value' => $read['value'] ?? null];
        }, array_map('strval', array_keys($refs)), $refs));
    }

    /**
     * @param  list<array<string, mixed>>  $shots  the shots of the handoff
     * @return array{uses: list<array{use_id: string, shots: list<string>}>, beats: list<array{beat: string, shots: list<string>}>, actions: list<array{action_id: string, shots: list<array{shot: string, phase: string}>}>} which shots play every use, beat and action
     */
    private static function coverage(array $shots): array
    {
        $uses = [];
        $beats = [];
        $actions = [];
        $scenes = [];
        $backgrounds = [];

        foreach ($shots as $shot) {
            $scenes[$shot['scene']][] = ['shot' => $shot['id']] + $shot['timeline'];

            foreach ($shot['uses'] as $use) {
                $uses[$use['use_id']][] = $shot['id'];

                if (is_string($use['background']) && $use['background'] !== '') {
                    $backgrounds[$use['background']][] = ['shot' => $shot['id']] + $use;
                }

                if (is_string($use['beat'])) {
                    $beats[$use['beat']][] = $shot['id'];
                }
            }

            foreach ($shot['actions'] as $action) {
                $actions[$action['action_id']][] = ['shot' => $shot['id'], 'phase' => $action['phase']];
            }
        }

        return [
            'uses' => array_values(array_map(static fn (string $id, array $ids): array => ['use_id' => $id, 'shots' => array_values(array_unique($ids))], array_map('strval', array_keys($uses)), $uses)),
            'beats' => array_values(array_map(static fn (string $id, array $ids): array => ['beat' => $id, 'shots' => array_values(array_unique($ids))], array_map('strval', array_keys($beats)), $beats)),
            'actions' => array_values(array_map(static fn (string $id, array $entries): array => ['action_id' => $id, 'shots' => $entries], array_map('strval', array_keys($actions)), $actions)),
            'scenes' => array_values(array_map(static fn (string $id, array $entries): array => ['scene' => $id, 'spans' => $entries], array_map('strval', array_keys($scenes)), $scenes)),
            'backgrounds' => array_values(array_map(static fn (string $id, array $entries): array => ['background' => $id, 'spans' => $entries], array_map('strval', array_keys($backgrounds)), $backgrounds)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $shots  the shots of the handoff
     * @param  array<string, array<string, mixed>>  $scenes
     * @param  array<string, array<string, mixed>>  $actions
     * @return list<array<string, mixed>> every action played, in film order: its film times and frames, the shots it starts and completes in, and the rows it applies before it starts and after it completes
     */
    private static function ledger(array $shots, array $scenes, array $actions, int $fps): array
    {
        $ledger = [];

        foreach ($shots as $shot) {
            foreach ($shot['actions'] as $span) {
                $id = $span['action_id'];
                $entry = $ledger[$id] ?? ['action_id' => $id, 'source_action_id' => $id, 'scene' => $shot['scene'], 'operation' => $actions[$id]['operation'] ?? null, 'film_start_ms' => $span['film_start_ms'], 'start_shot' => $shot['id'], 'segments' => []]
                    + array_intersect_key($span, array_flip(['roles', 'actor_refs', 'subject_refs', 'hand', 'start_condition', 'end_condition', 'result', 'execution', 'duration_ms']));
                $entry['film_end_ms'] = $span['film_end_ms'];
                $entry['end_shot'] = $shot['id'];
                $entry['segments'][] = ['shot' => $shot['id']] + array_intersect_key($span, array_flip(['phase', 'use_ids', 'start_ms', 'end_ms', 'film_start_ms', 'film_end_ms', 'start_frame', 'end_frame', 'frame_count', 'progress_start_ms', 'progress_end_ms']));
                $ledger[$id] = $entry;
            }
        }

        return array_values(array_map(static function (array $entry) use ($scenes, $fps): array {
            $scene = (array) ($scenes[$entry['scene']] ?? []);
            $moment = static fn (string $name): array => [
                'placements' => array_values(array_filter((array) ($scene['placements'] ?? []), static fn (array $row): bool => $row['moment'] === $name)),
                'states' => array_values(array_filter((array) ($scene['states'] ?? []), static fn (array $row): bool => $row['moment'] === $name)),
            ];

            return $entry + self::frames($entry['film_start_ms'], $entry['film_end_ms'], $fps) + [
                'clock' => ['start_ms' => 0, 'end_ms' => $entry['film_end_ms'] - $entry['film_start_ms'], 'timebase' => 'action', 'unit' => 'ms'],
                'quantization' => self::quantization($entry['film_start_ms'], $entry['film_end_ms'], $fps),
                'before' => $moment('before:'.$entry['action_id']),
                'after' => $moment('after:'.$entry['action_id']) + ['connections' => array_values(array_filter((array) ($scene['connections'] ?? []), static fn (array $row): bool => $row['action'] === $entry['action_id']))],
            ];
        }, $ledger));
    }
}
