<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The check of the typed camera of a shot plan of moto-shots-canonical-v1, held to the camera catalog the run pinned.
 * It decides only what code can decide: that the opening camera states one pose — spherical in a frame of reference
 * valid when the shot opens, or the pose of a rig for a point of view — within the ranges of the catalog; that every
 * path segment and every effect names a technique of the catalog with a direction, a path shape, a look mode, an
 * easing, parameters and references that technique takes, each parameter once and within its range, so a technique
 * that moves never states a travel or an angle of zero; that segments join as the place of each in the shot allows;
 * that a zoom starts from the focal length in force and a rack focus from the focus in force, with an aperture; and
 * that no two effects, and no effect and base segment, write one camera property at once. Whether the framing reads,
 * the subject is seen or the move is beautiful is not judged here: geometry is checked where a 3D build has it.
 */
final class MotoShotsCameraCheck
{
    public const VERSION = 'moto-shots-camera-check-v1';

    /** @var list<string> the kinds a rig a point of view is taken from may be */
    public const RIG_KINDS = ['character', 'vehicle', 'part', 'prop', 'object'];

    /**
     * @param  array<string, mixed>  $shot  a shot of the canonical document, its camera, camera_path and camera_effects typed
     * @param  int  $length  the length of the shot in milliseconds
     * @param  array<string, true>  $inFrame  the references of in_frame
     * @param  ?string  $location  the location of the shot
     * @param  array<string, mixed>  $index  MotoShotFilmInput::index() of the input
     * @param  array<string, mixed>  $catalog  the camera catalog the run pinned
     * @param  list<string>  $frames  MotoShotFrameResolver::frames() when the shot opens
     * @param  \Closure(string, string, string, string, string): void  $fail
     * @param  \Closure(int, int): int  $frameCount  the frames of an interval of the shot, in milliseconds from its start
     */
    public static function issues(array $shot, string $path, int $length, array $inFrame, ?string $location, array $index, array $catalog, array $frames, \Closure $fail, \Closure $frameCount): void
    {
        $id = $shot['id'];
        $show = static fn (mixed $value): string => is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        $aimed = static function (mixed $ref) use ($inFrame, $location, $index): bool {
            if (! is_string($ref)) {
                return false;
            }

            $kind = MotoShotFilmInput::kindOf($ref, $index, MotoShotsFilmCheck::AIM_KINDS);
            $placed = ! in_array($kind, ['location', 'zone'], true) || $location === null || $ref === "location:{$location}" || str_starts_with($ref, "zone:{$location}/");

            return $kind !== null && $placed && (! in_array($kind, MotoShotsFilmCheck::FRAME_KINDS, true) || isset($inFrame[$ref]));
        };
        $inRange = static fn (mixed $value, array $range): bool => (is_int($value) || is_float($value)) && $value >= $range['min'] && $value <= $range['max'];
        $camera = (array) $shot['camera'];
        $opening = (array) $catalog['opening'];
        $segments = array_values((array) $shot['camera_path']);
        $effects = array_values((array) $shot['camera_effects']);
        $techniques = MotoCameraCatalog::techniques($catalog);

        if (! in_array($camera['pose_mode'], (array) $catalog['pose_modes'], true) || ! in_array($camera['scale'], (array) $catalog['scales'], true)) {
            $fail('camera.open.1', $id, "{$path}.camera", 'pose_mode '.implode('/', (array) $catalog['pose_modes']).', scale '.implode('/', (array) $catalog['scales']), $camera['pose_mode'].' '.$camera['scale']);
        }

        foreach (['target_ref', 'framing_ref'] as $field) {
            if (! $aimed($camera[$field])) {
                $fail('camera.open.2', $id, "{$path}.camera.{$field}", 'tham chiếu của in_frame, location/zone của shot hoặc feature', $show($camera[$field]));
            }
        }

        if (! $inRange($camera['lens_mm'], $opening['lens_mm'])) {
            $fail('camera.open.3', $id, "{$path}.camera.lens_mm", "số trong [{$opening['lens_mm']['min']}, {$opening['lens_mm']['max']}]", $show($camera['lens_mm']));
        }

        $spherical = ['frame_ref', 'distance_m', 'azimuth_deg', 'vertical_mode', 'vertical_value'];

        if ($camera['pose_mode'] === 'rig') {
            $stated = array_values(array_filter($spherical, static fn (string $field): bool => $camera[$field] !== null));

            if ($stated !== [] || ($segments[0]['technique'] ?? null) !== 'pov') {
                $fail('camera.open.5', $id, "{$path}.camera", 'pose_mode rig: '.implode(', ', $spherical).' là null và đoạn camera đầu là pov', ($stated === [] ? '' : 'khai '.implode(', ', $stated).'; ').'đoạn đầu '.$show($segments[0]['technique'] ?? null));
            }
        } elseif ($camera['pose_mode'] === 'spherical') {
            if (! is_string($camera['frame_ref']) || ! in_array($camera['frame_ref'], $frames, true)) {
                $fail('camera.open.4', $id, "{$path}.camera.frame_ref", 'hệ quy chiếu xác định được lúc mở shot: '.($frames === [] ? 'không có' : implode(', ', $frames)), $show($camera['frame_ref']));
            }

            foreach (['distance_m', 'azimuth_deg'] as $field) {
                if (! $inRange($camera[$field], $opening[$field])) {
                    $fail('camera.open.3', $id, "{$path}.camera.{$field}", "số trong [{$opening[$field]['min']}, {$opening[$field]['max']}], đo trong frame_ref", $show($camera[$field]));
                }
            }

            $range = match ($camera['vertical_mode']) {
                'height' => $opening['height_m'],
                'elevation' => $opening['elevation_deg'],
                default => null,
            };

            if ($range === null || ! $inRange($camera['vertical_value'], $range)) {
                $fail('camera.open.3', $id, "{$path}.camera.vertical_value", 'vertical_mode '.implode('/', (array) $catalog['vertical_modes']).' với vertical_value trong khoảng của mode'.($range === null ? '' : " [{$range['min']}, {$range['max']}]"), $show($camera['vertical_mode']).' '.$show($camera['vertical_value']));
            }
        }

        if (($camera['focus_ref'] === null) !== ($camera['aperture_f'] === null) || ($camera['focus_ref'] !== null && ! $aimed($camera['focus_ref'])) || ($camera['aperture_f'] !== null && ! $inRange($camera['aperture_f'], $opening['aperture_f']))) {
            $fail('camera.open.6', $id, "{$path}.camera.focus_ref", "focus_ref và aperture_f cùng null (không yêu cầu DOF) hoặc cùng có: ref ngắm hợp lệ và f trong [{$opening['aperture_f']['min']}, {$opening['aperture_f']['max']}]", $show($camera['focus_ref']).' / '.$show($camera['aperture_f']));
        }

        $lensEvents = [];
        $focusEvents = [];
        $writes = [];

        foreach ($segments as $j => $segment) {
            $cellPath = "{$path}.camera_path.{$j}";
            $technique = $techniques[$segment['technique']] ?? null;
            $last = $j === count($segments) - 1;

            if ($technique === null) {
                $fail('camera.path.1', $id, "{$cellPath}.technique", 'kỹ thuật của catalog camera: '.implode(', ', array_keys($techniques)), $segment['technique']);

                continue;
            }

            if (! in_array($segment['framing'], (array) $catalog['scales'], true) || ! $aimed($segment['framing_ref'])) {
                $fail('camera.path.2', $id, "{$cellPath}.framing", 'framing '.implode('/', (array) $catalog['scales']).' trên framing_ref ngắm được', $segment['framing'].' '.$show($segment['framing_ref']));
            }

            self::shapeIssues($segment, $technique, $cellPath, $id, $fail);
            $look = $segment['look_mode'];

            if (in_array($look, ['fixed', 'rig'], true) ? $segment['look_at_ref'] !== null : ! $aimed($segment['look_at_ref'])) {
                $fail('camera.path.4', $id, "{$cellPath}.look_at_ref", in_array($look, ['fixed', 'rig'], true) ? "look_mode {$look}: look_at_ref null" : "look_mode {$look}: ref ngắm của in_frame, location/zone của shot hoặc feature", $show($segment['look_at_ref']));
            }

            $params = self::paramIssues($segment, $technique, $catalog, $cellPath, $id, $fail);
            self::refIssues($segment, $technique, $cellPath, $id, $index, $aimed, $fail);

            if (in_array('framing_close_or_macro', (array) $technique['rules'], true) && ! in_array($segment['framing'], ['close', 'macro'], true)) {
                $fail('camera.path.6', $id, "{$cellPath}.framing", "{$technique['id']}: framing close hoặc macro", $segment['framing']);
            }

            if (in_array('bulge_with_curve_only', (array) $technique['rules'], true) && (($segment['path_shape'] === 'curve') !== array_key_exists('curve_bulge_m', $params))) {
                $fail('camera.path.6', $id, "{$cellPath}.params", "{$technique['id']}: curve_bulge_m có khi path_shape là curve và chỉ khi đó", $segment['path_shape'].' '.$show(array_keys($params)));
            }

            if ($last ? ! in_array($segment['join'], ['settle', 'cut'], true) : ! in_array($segment['join'], ['continue', 'settle'], true)) {
                $fail('camera.path.8', $id, "{$cellPath}.join", $last ? 'đoạn cuối của shot: settle hoặc cut' : 'đoạn còn đoạn sau trong shot: continue hoặc settle', $segment['join']);
            }

            $event = ['at' => $segment['start_ms'], 'end' => $segment['end_ms'], 'path' => $cellPath, 'params' => $params, 'row' => $segment];

            if ($technique['id'] === 'zoom') {
                $lensEvents[] = $event;
            } elseif ($technique['id'] === 'rack_focus') {
                $focusEvents[] = $event;
            }

            if (in_array($technique['id'], (array) $catalog['effects']['techniques'], true)) {
                $writes[] = ['control' => $catalog['effects']['controls'][$technique['id']], 'from' => $segment['start_ms'], 'to' => $segment['end_ms'], 'path' => $cellPath, 'base' => true];
            }
        }

        foreach ($effects as $j => $effect) {
            $cellPath = "{$path}.camera_effects.{$j}";
            $technique = in_array($effect['technique'], (array) $catalog['effects']['techniques'], true) ? ($techniques[$effect['technique']] ?? null) : null;

            if ($technique === null) {
                $fail('camera.effect.1', $id, "{$cellPath}.technique", 'hiệu ứng của catalog camera: '.implode(', ', (array) $catalog['effects']['techniques']), $effect['technique']);

                continue;
            }

            [$from, $to] = [$effect['start_ms'], $effect['end_ms']];

            if ($from < 0 || $from >= $to || $to > $length || $frameCount($from, $to) < 1) {
                $fail('camera.effect.2', $id, $cellPath, "khoảng trong shot: 0 ≤ start < end ≤ {$length} ms, ít nhất một khung hình", "[{$from}, {$to})");

                continue;
            }

            self::shapeIssues(['path_shape' => $technique['path_shapes'][0], 'look_mode' => $technique['look_modes'][0]] + $effect, $technique, $cellPath, $id, $fail);
            $params = self::paramIssues($effect, $technique, $catalog, $cellPath, $id, $fail);
            self::refIssues($effect, $technique, $cellPath, $id, $index, $aimed, $fail);
            $event = ['at' => $from, 'end' => $to, 'path' => $cellPath, 'params' => $params, 'row' => $effect];

            if ($technique['id'] === 'zoom') {
                $lensEvents[] = $event;
            } elseif ($technique['id'] === 'rack_focus') {
                $focusEvents[] = $event;
            }

            $writes[] = ['control' => $catalog['effects']['controls'][$technique['id']], 'from' => $from, 'to' => $to, 'path' => $cellPath, 'base' => false];
        }

        foreach ($writes as $a => $one) {
            foreach (array_slice($writes, $a + 1) as $other) {
                if ($one['control'] === $other['control'] && $one['from'] < $other['to'] && $other['from'] < $one['to'] && ! ($one['base'] && $other['base'])) {
                    $fail('camera.effect.3', $id, $other['path'], "không hai thành phần cùng điều khiển {$one['control']} trong một khoảng", "{$one['path']} [{$one['from']}, {$one['to']}) và {$other['path']} [{$other['from']}, {$other['to']})");
                }
            }
        }

        usort($lensEvents, static fn (array $one, array $other): int => $one['at'] <=> $other['at']);
        $lens = $camera['lens_mm'];

        foreach ($lensEvents as $event) {
            $end = $event['params']['end_lens_mm'] ?? null;
            $direction = $event['row']['direction'];

            if ($end !== null && ($direction === 'in' ? $end <= $lens : $end >= $lens)) {
                $fail('camera.lens.1', $id, $event['path'].'.params', "zoom {$direction} từ tiêu cự hiện hành {$lens} mm: end_lens_mm ".($direction === 'in' ? 'lớn hơn' : 'nhỏ hơn').' tiêu cự đó', $show($end));
            }

            $lens = $end ?? $lens;
        }

        usort($focusEvents, static fn (array $one, array $other): int => $one['at'] <=> $other['at']);
        $focus = $camera['focus_ref'];

        foreach ($focusEvents as $event) {
            $roles = array_column((array) $event['row']['refs'], 'ref', 'role');
            [$from, $to] = [$roles['focus_from'] ?? null, $roles['focus_to'] ?? null];

            if ($camera['aperture_f'] === null || $focus === null || $from !== $focus || $to === null || $to === $from) {
                $fail('camera.focus.1', $id, $event['path'].'.refs', 'rack focus: camera có aperture_f và focus_ref, focus_from là nét hiện hành ('.$show($focus).'), focus_to là một ref khác', $show($from).' → '.$show($to));
            }

            $focus = $to ?? $focus;
        }
    }

    /**
     * @param  array<string, mixed>  $data  the decoded data of the canonical document
     * @param  array<string, mixed>  $profile  the check profile of the camera catalog
     * @param  list<string>  $hero  the result references the policy marks hero or payoff
     * @param  array<string, mixed>  $catalog  the camera catalog the run pinned
     * @return array{metrics: array<string, mixed>, warnings: list<array{code: string, subject: string, message: string}>} what the film shows of its camera — how long the base camera holds still, how much of that lies on a result being read, how long the position or the line of sight moves, how long only the lens, the focus or a sway changes — and the quality warnings of the profile: none of them fails a plan
     */
    public static function quality(array $data, array $profile, array $hero, array $catalog): array
    {
        $techniques = MotoCameraCatalog::techniques($catalog);
        $metrics = ['total_ms' => 0, 'static_ms' => 0, 'static_on_result_ms' => 0, 'moving_ms' => 0, 'lens_focus_noise_only_ms' => 0, 'fully_static_shots' => []];
        $warnings = [];
        $limit = (float) ($profile['quality']['static_share_warning'] ?? 1);
        $previousStatic = false;

        foreach ($data['shots'] as $shot) {
            $length = MotoShotFilmPlanner::ms($shot['end_ms']) - MotoShotFilmPlanner::ms($shot['start_ms']);
            $still = 0;
            $onResult = 0;

            foreach ((array) $shot['camera_path'] as $segment) {
                $span = $segment['end_ms'] - $segment['start_ms'];
                $motion = $techniques[$segment['technique']]['motion'] ?? 'none';

                if (in_array($motion, ['position', 'look'], true)) {
                    $metrics['moving_ms'] += $span;

                    continue;
                }

                $still += $span;
                $metrics[$motion === 'none' ? 'static_ms' : 'lens_focus_noise_only_ms'] += $span;

                foreach ((array) $shot['results'] as $row) {
                    $onResult += max(0, min($segment['end_ms'], MotoShotFilmPlanner::ms($row['until_ms'])) - max($segment['start_ms'], MotoShotFilmPlanner::ms($row['at_ms'])));
                }
            }

            $metrics['total_ms'] += $length;
            $metrics['static_on_result_ms'] += min($still, $onResult);
            $wholly = $length > 0 && $still === $length;

            if ($wholly) {
                $metrics['fully_static_shots'][] = $shot['id'];
            }

            if ($length > 0 && $still / $length > $limit) {
                $warnings[] = ['code' => 'camera.quality.static_share', 'subject' => $shot['id'], 'message' => "camera cơ sở đứng yên {$still}/{$length} ms của shot, quá ".(int) round($limit * 100).'%'];
            }

            if ($wholly && $previousStatic) {
                $warnings[] = ['code' => 'camera.quality.static_run', 'subject' => $shot['id'], 'message' => 'hai shot liền nhau hoàn toàn tĩnh'];
            }

            $previousStatic = $wholly;

            foreach ((array) $shot['results'] as $row) {
                $read =MotoShotFilmPlanner::ms($row['until_ms']) - MotoShotFilmPlanner::ms($row['at_ms']);
                $refs = MotoShotFilmPlanner::words($row['source_refs']);
                $marked = array_intersect($refs, $hero) !== [];
                $need = (int) ($profile['quality'][$marked ? 'hero_read_ms' : 'result_read_ms'] ?? 0);

                if ($read < $need) {
                    $warnings[] = ['code' => 'camera.quality.result_read', 'subject' => $shot['id'], 'message' => 'kết quả '.implode(' ', $refs)." chỉ được đọc {$read} ms, dưới mức khuyến nghị {$need} ms".($marked ? ' của hero/payoff' : '')];
                }
            }
        }

        $stillShare = $metrics['total_ms'] > 0 ? ($metrics['static_ms'] + $metrics['lens_focus_noise_only_ms']) / $metrics['total_ms'] : 0.0;

        if ($stillShare > $limit) {
            $warnings[] = ['code' => 'camera.quality.static_share', 'subject' => 'film', 'message' => 'camera cơ sở đứng yên '.($metrics['static_ms'] + $metrics['lens_focus_noise_only_ms'])."/{$metrics['total_ms']} ms của phim, quá ".(int) round($limit * 100).'%'];
        }

        return ['metrics' => $metrics, 'warnings' => $warnings];
    }

    /** @var array{run_shots: int, long_shot_ms: int, hero_shot_ms: int} the review thresholds of choreography(): the shots in a row whose camera repeats before one note names the run, the length from which a shot is long enough to be asked about a second move, and the length from which a shot that shows a hero or payoff result is asked about its reveal */
    public const REVIEW = ['run_shots' => 3, 'long_shot_ms' => 2000, 'hero_shot_ms' => 3000];

    /**
     * @param  array<string, mixed>  $data  the decoded data of the canonical document
     * @param  array<string, mixed>  $profile  the check profile of the camera catalog
     * @param  list<string>  $hero  the result references the policy marks hero or payoff
     * @param  array<string, mixed>  $catalog  the camera catalog the run pinned
     * @return array{metrics: array<string, mixed>, shots: list<array<string, mixed>>, notes: list<array{code: string, subject: string, shots: list<string>, measure: array<string, mixed>, message: string}>, warnings: list<array{code: string, subject: string, message: string}>} the report of how the camera of a film is put together, beside the check a run stores and never part of it: the numbers of quality() as they are, the base segments and effects counted in one pass, the shots of several segments and of several moving techniques, the changes of aim and of focus, how often and how long each base technique runs, the still time on a result counted once where result windows overlap, a row for every shot, the review notes of REVIEW and the warnings of quality(); a note asks a person to look and never fails a plan
     */
    public static function choreography(array $data, array $profile, array $hero, array $catalog): array
    {
        $techniques = MotoCameraCatalog::techniques($catalog);
        $quality = self::quality($data, $profile, $hero, $catalog);
        $metrics = [
            'segment_count' => 0, 'moving_segment_count' => 0, 'static_segment_count' => 0, 'optical_segment_count' => 0, 'effect_count' => 0,
            'multi_segment_shots' => [], 'multi_move_shots' => [], 'effect_shots' => [], 'attention_transitions' => 0, 'focus_changes' => 0,
            'technique_distribution' => [], 'unique_static_on_result_ms' => 0,
        ];
        $rows = [];

        foreach ($data['shots'] as $shot) {
            $id = (string) $shot['id'];
            $segments = array_values((array) $shot['camera_path']);
            $effects = array_values((array) ($shot['camera_effects'] ?? []));
            $moving = [];
            $still = [];
            $holds = 0;
            $aims = 0;

            foreach ($segments as $segment) {
                $technique = (string) $segment['technique'];
                $motion = $techniques[$technique]['motion'] ?? 'none';
                $span = $segment['end_ms'] - $segment['start_ms'];
                $metrics['technique_distribution'][$technique] ??= ['count' => 0, 'ms' => 0];
                $metrics['technique_distribution'][$technique]['count']++;
                $metrics['technique_distribution'][$technique]['ms'] += $span;

                if (in_array($motion, ['position', 'look'], true)) {
                    $moving[] = $technique;
                } else {
                    $still[] = [$segment['start_ms'], $segment['end_ms']];
                    $holds += $motion === 'none' ? 1 : 0;
                    $metrics['optical_segment_count'] += $motion === 'none' ? 0 : 1;
                }

                $aims += $segment['look_mode'] === 'transition' ? 1 : 0;
                $metrics['focus_changes'] += $technique === 'rack_focus' ? 1 : 0;
            }

            foreach ($effects as $effect) {
                $metrics['focus_changes'] += $effect['technique'] === 'rack_focus' ? 1 : 0;
            }

            $metrics['segment_count'] += count($segments);
            $metrics['moving_segment_count'] += count($moving);
            $metrics['static_segment_count'] += $holds;
            $metrics['effect_count'] += count($effects);
            $metrics['attention_transitions'] += $aims;

            if (count($segments) >= 2) {
                $metrics['multi_segment_shots'][] = ['shot' => $id, 'segments' => count($segments), 'static_segments' => $holds];
            }

            if (count(array_unique($moving)) >= 2) {
                $metrics['multi_move_shots'][] = $id;
            }

            if ($effects !== []) {
                $metrics['effect_shots'][] = $id;
            }

            $windows = [];
            $marked = false;

            foreach ((array) $shot['results'] as $row) {
                $from = MotoShotFilmPlanner::ms($row['at_ms']);
                $to = MotoShotFilmPlanner::ms($row['until_ms']);
                $marked = $marked || array_intersect(MotoShotFilmPlanner::words($row['source_refs']), $hero) !== [];

                if ($to > $from) {
                    $windows[] = [$from, $to];
                }
            }

            $read = self::overlap(self::merged($windows), $still);
            $metrics['unique_static_on_result_ms'] += $read;
            $last = $segments === [] ? null : $segments[count($segments) - 1];
            $compared = $last !== null && count($segments) > 1 && ($techniques[(string) $last['technique']]['motion'] ?? 'none') === 'none' ? array_slice($segments, 0, -1) : $segments;
            $rows[] = [
                'id' => $id,
                'scene' => (string) ($shot['scene'] ?? ''),
                'start_ms' => MotoShotFilmPlanner::ms($shot['start_ms']),
                'length_ms' => MotoShotFilmPlanner::ms($shot['end_ms']) - MotoShotFilmPlanner::ms($shot['start_ms']),
                'path' => array_map(static fn (array $segment): string => (string) $segment['technique'], $segments),
                'moving_techniques' => array_values(array_unique($moving)),
                'static_segments' => $holds,
                'effects' => array_map(static fn (array $effect): string => (string) $effect['technique'], $effects),
                'aim_transitions' => $aims,
                'unique_static_on_result_ms' => $read,
                'single_view' => count($moving) <= 1 && $aims === 0 && $effects === [],
                'hero' => $marked,
                'signature' => (string) json_encode([$shot['camera']['scale'] ?? null, array_map(static fn (array $segment): array => [$segment['technique'], $segment['direction'], $segment['look_mode']], $compared)]),
            ];
        }

        $notes = [];
        $run = [];

        foreach ([...$rows, null] as $row) {
            if ($row !== null && ($run === [] || $run[0]['signature'] === $row['signature'])) {
                $run[] = $row;

                continue;
            }

            if (count($run) >= self::REVIEW['run_shots']) {
                $notes[] = ['code' => 'camera.review.repeated_pattern', 'subject' => $run[0]['id'], 'shots' => array_column($run, 'id'), 'measure' => ['shots_in_a_row' => count($run), 'length_ms' => array_sum(array_column($run, 'length_ms'))],
                    'message' => count($run).' shot liền nhau cùng cỡ mở, cùng thứ tự kỹ thuật, hướng và kiểu ngắm (không tính đoạn giữ cuối) — xem nội dung đã đổi mà cách quay có lặp không.'];
            }

            $run = $row === null ? [] : [$row];
        }

        $long = array_values(array_filter($rows, static fn (array $row): bool => $row['length_ms'] >= self::REVIEW['long_shot_ms']));

        if (count($long) >= self::REVIEW['run_shots'] && array_filter($long, static fn (array $row): bool => ! $row['single_view']) === []) {
            $notes[] = ['code' => 'camera.review.single_move_film', 'subject' => 'film', 'shots' => array_column($long, 'id'), 'measure' => ['long_shots' => count($long), 'long_shot_ms' => self::REVIEW['long_shot_ms']],
                'message' => 'Cả '.count($long).' shot dài từ '.self::REVIEW['long_shot_ms'].' ms chỉ có một chuyển động chính, không đổi hướng ngắm, không hiệu ứng — xem lại sự lặp nhịp; một đường máy bám hành động liên tục vẫn có thể giữ.'];
        }

        foreach ($rows as $row) {
            if ($row['hero'] && $row['single_view'] && $row['length_ms'] >= self::REVIEW['hero_shot_ms']) {
                $notes[] = ['code' => 'camera.review.hero_single_view', 'subject' => $row['id'], 'shots' => [$row['id']], 'measure' => ['length_ms' => $row['length_ms'], 'hero_shot_ms' => self::REVIEW['hero_shot_ms']],
                    'message' => "Shot hero/payoff dài {$row['length_ms']} ms dùng một cách quan sát xuyên suốt — xem có cần tiết lộ hình khối thêm không."];
            }
        }

        return [
            'metrics' => $metrics + ['quality' => $quality['metrics']],
            'shots' => array_map(static fn (array $row): array => array_diff_key($row, ['signature' => true]), $rows),
            'notes' => $notes,
            'warnings' => $quality['warnings'],
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $intervals  intervals [start, end) in any order
     * @return list<array{0: int, 1: int}> the same time as intervals in order, those that overlap or touch joined into one
     */
    private static function merged(array $intervals): array
    {
        usort($intervals, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        $merged = [];

        foreach ($intervals as [$from, $to]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);

                continue;
            }

            $merged[] = [$from, $to];
        }

        return $merged;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $one  intervals [start, end) in order, none overlapping another
     * @param  list<array{0: int, 1: int}>  $other  intervals [start, end) in order, none overlapping another
     * @return int the time both lists cover, read in one pass over the two
     */
    private static function overlap(array $one, array $other): int
    {
        $shared = 0;
        $i = 0;
        $j = 0;

        while ($i < count($one) && $j < count($other)) {
            $shared += max(0, min($one[$i][1], $other[$j][1]) - max($one[$i][0], $other[$j][0]));

            if ($one[$i][1] <= $other[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $shared;
    }

    /**
     * @param  array<string, mixed>  $row  a segment or an effect
     * @param  array<string, mixed>  $technique  its technique in the catalog
     */
    private static function shapeIssues(array $row, array $technique, string $path, string $id, \Closure $fail): void
    {
        foreach (['direction' => 'directions', 'path_shape' => 'path_shapes', 'look_mode' => 'look_modes', 'easing' => 'easings'] as $field => $allowed) {
            if (! in_array($row[$field], (array) $technique[$allowed], true)) {
                $fail('camera.path.3', $id, "{$path}.{$field}", "{$technique['id']}: {$field} ".implode('/', (array) $technique[$allowed]), (string) $row[$field]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row  a segment or an effect
     * @param  array<string, mixed>  $technique
     * @param  array<string, mixed>  $catalog
     * @return array<string, int|float> the parameters by key
     */
    private static function paramIssues(array $row, array $technique, array $catalog, string $path, string $id, \Closure $fail): array
    {
        $params = [];
        $required = (array) $technique['params']['required'];
        $allowed = [...$required, ...(array) $technique['params']['allowed']];

        foreach ((array) $row['params'] as $k => $entry) {
            $key = (string) $entry['key'];
            $range = $catalog['params'][$key] ?? null;
            $value = $entry['value'];

            if ($range === null || ! in_array($key, $allowed, true) || array_key_exists($key, $params)) {
                $fail('camera.path.5', $id, "{$path}.params.{$k}.key", "{$technique['id']}: tham số ".($allowed === [] ? 'không có' : implode(', ', $allowed)).', mỗi khoá một lần', $key.(array_key_exists($key, $params) ? ' (lặp)' : ''));

                continue;
            }

            $params[$key] = $value;
            $low = ($range['exclusive_min'] ?? false) ? $value > $range['min'] : $value >= $range['min'];

            if (! $low || $value > $range['max'] || (($range['nonzero'] ?? false) && (float) $value === 0.0)) {
                $fail('camera.path.5', $id, "{$path}.params.{$k}.value", "{$key} trong ".(($range['exclusive_min'] ?? false) ? '(' : '[')."{$range['min']}, {$range['max']}] {$range['unit']}".(($range['nonzero'] ?? false) ? ', khác 0' : ''), (string) json_encode($value));
            }
        }

        $missing = array_diff($required, array_keys($params));

        if ($missing !== []) {
            $fail('camera.path.5', $id, "{$path}.params", "{$technique['id']}: đủ tham số bắt buộc ".implode(', ', $required), 'thiếu '.implode(', ', $missing));
        }

        if (in_array('one_amplitude_positive', (array) $technique['rules'], true) && ($params['amplitude_m'] ?? 0) <= 0 && ($params['amplitude_deg'] ?? 0) <= 0) {
            $fail('camera.path.5', $id, "{$path}.params", "{$technique['id']}: ít nhất một biên độ (amplitude_m, amplitude_deg) lớn hơn 0", (string) json_encode($params));
        }

        return $params;
    }

    /**
     * @param  array<string, mixed>  $row  a segment or an effect
     * @param  array<string, mixed>  $technique
     * @param  array<string, mixed>  $index
     * @param  \Closure(mixed): bool  $aimed  whether a reference may be looked at in this shot
     */
    private static function refIssues(array $row, array $technique, string $path, string $id, array $index, \Closure $aimed, \Closure $fail): void
    {
        $required = (array) $technique['refs']['required'];
        $allowed = [...$required, ...(array) $technique['refs']['allowed']];
        $seen = [];

        foreach ((array) $row['refs'] as $k => $entry) {
            $role = (string) $entry['role'];
            $valid = $role === 'rig' ? MotoShotFilmInput::kindOf((string) $entry['ref'], $index, self::RIG_KINDS) !== null : $aimed($entry['ref']);

            if (! in_array($role, $allowed, true) || isset($seen[$role]) || ! $valid) {
                $fail('camera.path.7', $id, "{$path}.refs.{$k}", "{$technique['id']}: role ".($allowed === [] ? 'không có' : implode(', ', $allowed)).', mỗi role một lần, ref có trong đầu vào'.($role === 'rig' ? '' : ' và ngắm được trong shot'), $role.' '.$entry['ref']);
            }

            $seen[$role] = true;
        }

        $missing = array_diff($required, array_keys($seen));

        if ($missing !== []) {
            $fail('camera.path.7', $id, "{$path}.refs", "{$technique['id']}: đủ role ".implode(', ', $required), 'thiếu '.implode(', ', $missing));
        }
    }
}
