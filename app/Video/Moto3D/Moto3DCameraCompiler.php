<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoCameraCatalog;
use App\Video\Moto\MotoShotFilmPlanner;
use App\Video\Moto\MotoShotFilmSource;

/**
 * Compiles the typed camera of one shot of moto-shots-handoff-v2 into the numbers the 3D runtime plays
 * (moto-3d-camera-plan-v1) and evaluates that plan at any time, independent of the frames before it.
 * The plan is written on the frames of the shot: a segment runs from its start frame to its end frame, frame n is
 * shown n / fps seconds after the shot opens, so no segment is rounded on its own and summed.
 * The base camera comes first (its position and its line of sight by the technique of the segment), then the focal
 * length and the focus distance, then the handheld sway added last; the state returned is the camera after all three.
 * A decision of the shot is never changed to make a plan: a binding that is missing, a pose or a path that has no
 * solution, a join that cannot keep what it states and a motion past the limits of the profile are returned as errors
 * and no plan is returned.
 */
final class Moto3DCameraCompiler
{
    public const VERSION = 'moto-3d-camera-compiler-v3';

    /** @var list<string> the framings of the catalog that show the whole subject: a subject with a body framed so lies wholly inside the view (framing()) */
    public const WHOLE_FRAMINGS = ['extreme_wide', 'wide'];

    public const FORMAT = 'moto-3d-camera-plan-v1';

    public const CONTRACT = 'moto/Moto3DCameraPlan@1.1.0';

    public const SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DCameraPlan-1.1.0.schema.json';

    /** @var array<string, string> the schema of every contract a stored camera plan can carry, so a plan of an earlier compiler is read against its own */
    public const SCHEMA_FILES = [
        'moto/Moto3DCameraPlan@1.0.0' => 'resources/ai/moto/3d/Moto3DCameraPlan-1.0.0.schema.json',
        self::CONTRACT => self::SCHEMA_FILE,
    ];

    public const SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DCameraPlan';

    public const STEP = '3d_camera_compile';

    /** @var int the chords the length of a curve is measured on */
    public const ARC_STEPS = 64;

    /** @var float the blur disc, in mm on a 36 mm film gauge, from which a depth reads as out of focus */
    public const CIRCLE_OF_CONFUSION_MM = 0.03;

    public const FILM_GAUGE_MM = 36.0;

    /** @var float the step, in frames, the velocity on either side of a join is measured on */
    public const VELOCITY_STEP_FRAMES = 0.02;

    /** @var list<string> the techniques that read their target at the time of the source, never through an easing */
    public const SOURCE_TIME = ['tracking', 'follow', 'pov'];

    /** @var list<string> the needs of a binding and what a resolved binding gives for each */
    public const NEEDS = ['position', 'bounds', 'transform', 'focus_distance', 'trajectory', 'heading', 'rig_transform'];

    private const EPS = 1e-9;

    /**
     * @param  array<string, mixed>  $shot  a shot of moto-shots-handoff-v2 with a typed camera
     * @param  array<string, array<string, mixed>>  $bindings  by reference: state "ready", track (samples {frame, position, heading_deg, forward, box?} on the frames of the shot, one sample for what stands still; box the world box {min, max} a reference with a volume fills on that frame) and radius_m
     * @param  array<string, mixed>  $catalog  the camera catalog the shot plan pinned
     * @param  int  $seed  the noise seed of the shot
     * @return array{plan: ?array<string, mixed>, errors: list<array<string, mixed>>, warnings?: list<array<string, mixed>>} the camera plan, null when an error stands; each error names its code, the step, the shot, segment or effect, the path, what was expected, what was found and the source it comes from; warnings, in the same form, what a plan that compiled leaves for the solver or the approved numbers to answer (a subject a whole framing cuts, framing())
     */
    public static function compile(array $shot, array $bindings, array $catalog, int $seed): array
    {
        $errors = [];
        $shotId = (string) ($shot['id'] ?? '');
        $fail = static function (string $code, string $subject, string $path, mixed $expected, mixed $actual, array $source = []) use (&$errors, $shotId): void {
            $errors[] = ['code' => $code, 'step' => self::STEP, 'subject' => $subject === '' ? $shotId : "{$shotId}/{$subject}", 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'source' => $source];
        };

        if (! MotoShotFilmSource::isShot($shot) || ! MotoShotFilmSource::typedCamera($shot) || MotoCameraCatalog::problems($catalog) !== []) {
            $fail('camera.source', '', 'camera', 'một shot của moto-shots-handoff-v2 có camera theo catalog '.MotoCameraCatalog::FORMAT, $shot['format'] ?? null);

            return ['plan' => null, 'errors' => $errors];
        }

        $camera = (array) $shot['camera'];
        $fps = (int) $shot['timeline']['fps'];
        $first = (int) $shot['timeline']['start_frame'];
        $frames = (int) $shot['timeline']['frame_count'];
        $profile = (array) $catalog['profile'];
        $techniques = MotoCameraCatalog::techniques($catalog);
        $tracks = self::tracks($camera, $bindings, (float) $profile['joins']['position_m'], $fail);

        if ($errors !== []) {
            return ['plan' => null, 'errors' => $errors];
        }

        $opening = self::opening($camera, $tracks, $fail);

        if ($opening === null) {
            return ['plan' => null, 'errors' => $errors];
        }

        $position = $opening['position'];
        $direction = $opening['direction'];
        $segments = [];

        foreach (array_values((array) $camera['path']) as $index => $row) {
            $segment = self::segment($row, $techniques[$row['technique']] ?? [], $position, $direction, $first, $tracks, $catalog, $fail, "camera.path.{$index}");

            if ($segment === null) {
                return ['plan' => null, 'errors' => $errors];
            }

            $segments[] = $segment;
            [$position, $direction] = self::pose($tracks, $segment, (float) $segment['end_frame']);
        }

        if ($segments === [] || $segments[0]['start_frame'] !== 0 || $segments[count($segments) - 1]['end_frame'] !== $frames) {
            $fail('camera.source', '', 'camera.path', "các đoạn phủ đủ frame 0–{$frames} của shot", array_map(static fn (array $segment): array => [$segment['start_frame'], $segment['end_frame']], $segments));

            return ['plan' => null, 'errors' => $errors];
        }

        $segments = self::timed($segments, $tracks, $fps, $fail);
        $controls = self::controls($camera, $first, $fps, $seed, $catalog, $fail);
        $plan = [
            'contract' => self::CONTRACT,
            'version' => self::FORMAT,
            'shot' => $shotId,
            'fps' => $fps,
            'frame_count' => $frames,
            'seed' => $seed,
            'film_gauge_mm' => self::FILM_GAUGE_MM,
            'pins' => [
                'camera_intent_hash' => (string) $camera['intent_hash'],
                'camera_catalog' => MotoCameraCatalog::pin($catalog),
                'compiler' => self::VERSION,
                'curve' => (string) $catalog['curve']['version'],
                'handheld_envelope' => (string) $catalog['effects']['handheld_envelope']['version'],
                'profile' => (string) $profile['version'],
            ],
            'tracks' => $tracks,
            'opening' => $opening,
            'segments' => $segments,
            'lens' => $controls['lens'],
            'focus' => $controls['focus'],
            'handheld' => $controls['handheld'],
            'joins' => [],
        ];

        if ($errors !== []) {
            return ['plan' => null, 'errors' => $errors];
        }

        $plan['joins'] = self::joins($plan, $profile, $fail);
        $plan = MotoShotFilmPlanner::whole($plan);
        self::limits($plan, $profile, $fail);
        self::optics($plan, $camera, $fail);
        $warnings = [];
        self::framing($plan, $camera, $fail, static function (string $code, string $subject, string $path, mixed $expected, mixed $actual, array $source = []) use (&$warnings, $shotId): void {
            $warnings[] = ['code' => $code, 'step' => self::STEP, 'subject' => $subject === '' ? $shotId : "{$shotId}/{$subject}", 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'source' => $source];
        });

        return ['plan' => $errors === [] ? $plan : null, 'errors' => $errors, 'warnings' => $errors === [] ? $warnings : []];
    }

    /**
     * @param  array<string, mixed>  $plan  a camera plan (moto-3d-camera-plan-v1)
     * @param  float  $ms  the time since the shot opened on the clock of its frames: frame n is n × 1000 / fps
     * @return array<string, mixed> the camera after its effects, see stateAtFrame()
     */
    public static function stateAt(array $plan, float $ms): array
    {
        return self::stateAtFrame($plan, $ms * $plan['fps'] / 1000);
    }

    /**
     * @param  array<string, mixed>  $plan  a camera plan (moto-3d-camera-plan-v1)
     * @param  float  $frame  a time in frames since the shot opened; it need not be whole
     * @return array{position: list<float>, look_at: list<float>, direction: list<float>, roll_deg: float, focal_mm: float, focus_m: ?float, aperture: ?float, film_gauge_mm: float, segment: string, base: array{position: list<float>, direction: list<float>}} the camera after its effects, and the base camera under them
     */
    public static function stateAtFrame(array $plan, float $frame): array
    {
        $segment = self::segmentAt($plan, $frame);
        [$position, $direction] = self::pose($plan['tracks'], $segment, $frame);
        $focal = (float) $plan['opening']['focal_mm'];

        foreach ($plan['lens'] as $window) {
            if ($frame >= $window['start_frame']) {
                $focal = $window['from_mm'] + ($window['to_mm'] - $window['from_mm']) * self::ease(self::progress($frame, $window['start_frame'], $window['end_frame']), $window['easing']);
            }
        }

        $distance = static fn (?string $ref): ?float => $ref === null ? null : self::length(self::minus(self::sample($plan['tracks'][$ref]['samples'], $frame)['position'], $position));
        $focus = $distance($plan['opening']['focus_ref']);

        foreach ($plan['focus'] as $window) {
            if ($frame >= $window['start_frame']) {
                $from = (float) $distance($window['from_ref']);
                $focus = $from + ((float) $distance($window['to_ref']) - $from) * self::ease(self::progress($frame, $window['start_frame'], $window['end_frame']), $window['easing']);
            }
        }

        $reach = (float) $plan['opening']['reach_m'];
        $base = ['position' => $position, 'direction' => $direction];
        $look = self::plus($position, self::scale($direction, $reach));
        $roll = 0.0;

        foreach ($plan['handheld'] as $sway) {
            if ($frame < $sway['start_frame'] || $frame > $sway['end_frame']) {
                continue;
            }

            $weight = min(self::ease(self::progress($frame, $sway['start_frame'], $sway['start_frame'] + $sway['edge_frames']), 'smooth'), 1 - self::ease(self::progress($frame, $sway['end_frame'] - $sway['edge_frames'], $sway['end_frame']), 'smooth'));
            $amplitude = $sway['amplitude_m'] * $weight;
            $rotation = $sway['amplitude_deg'] * $weight * M_PI / 180;
            $x = $frame / $plan['fps'] * $sway['frequency_hz'];
            $offset = [Moto3DCameraCheck::shakeNoise($sway['seed'], 1, $x) * $amplitude, Moto3DCameraCheck::shakeNoise($sway['seed'], 2, $x) * $amplitude, Moto3DCameraCheck::shakeNoise($sway['seed'], 3, $x) * $amplitude];
            $view = self::minus($look, $position);
            $far = self::length($view);
            $flat = [$view[0], 0.0, $view[2]];
            $right = self::length($flat) > 1e-6 ? self::unit(self::cross(self::unit($flat), [0.0, 1.0, 0.0])) : [-1.0, 0.0, 0.0];
            $side = tan($rotation * Moto3DCameraCheck::shakeNoise($sway['seed'], 4, $x)) * $far;
            $lift = tan($rotation * Moto3DCameraCheck::shakeNoise($sway['seed'], 5, $x)) * $far;
            $position = self::plus($position, $offset);
            $look = self::plus(self::plus($look, $offset), [$right[0] * $side, $right[1] * $side + $lift, $right[2] * $side]);
            $roll += $rotation * 0.5 * Moto3DCameraCheck::shakeNoise($sway['seed'], 6, $x) * 180 / M_PI;
        }

        return [
            'position' => $position,
            'look_at' => $look,
            'direction' => self::unit(self::minus($look, $position)),
            'roll_deg' => $roll,
            'focal_mm' => $focal,
            'focus_m' => $focus,
            'aperture' => $plan['opening']['aperture_f'],
            'film_gauge_mm' => (float) $plan['film_gauge_mm'],
            'segment' => $segment['id'],
            'base' => $base,
        ];
    }

    /**
     * @param  array<string, mixed>  $camera  the typed camera of the shot
     * @param  array<string, array<string, mixed>>  $bindings
     * @return array<string, array{radius_m: ?float, samples: list<array{frame: float, position: list<float>, heading_deg: ?float, forward: ?list<float>, box?: array{min: list<float>, max: list<float>}}>}> the track of every reference the camera binds, by reference, with the world box a reference with a volume fills on each frame the binding gives one; a binding that is missing or gives less than the camera needs of it is an error that names the reference
     */
    private static function tracks(array $camera, array $bindings, float $still, \Closure $fail): array
    {
        $tracks = [];

        foreach ((array) $camera['bindings'] as $index => $binding) {
            $ref = (string) $binding['ref'];
            $given = $bindings[$ref] ?? null;
            $source = ['ref' => $ref, 'roles' => $binding['roles'], 'by' => $binding['by']];
            $samples = [];

            foreach (is_array($given) && ($given['state'] ?? null) === 'ready' ? (array) ($given['track'] ?? []) : [] as $sample) {
                if (! self::vector($sample['position'] ?? null) || ! Moto3DCoordinates::finite($sample['frame'] ?? null)) {
                    $samples = [];

                    break;
                }

                $box = is_array($sample['box'] ?? null) && self::vector($sample['box']['min'] ?? null) && self::vector($sample['box']['max'] ?? null)
                    ? ['min' => array_map('floatval', array_values($sample['box']['min'])), 'max' => array_map('floatval', array_values($sample['box']['max']))]
                    : null;
                $samples[] = [
                    'frame' => (float) $sample['frame'],
                    'position' => array_map('floatval', array_values($sample['position'])),
                    'heading_deg' => Moto3DCoordinates::finite($sample['heading_deg'] ?? null) ? (float) $sample['heading_deg'] : null,
                    'forward' => self::vector($sample['forward'] ?? null) && self::length($sample['forward']) > self::EPS ? self::unit(array_map('floatval', array_values($sample['forward']))) : null,
                ] + ($box !== null ? ['box' => $box] : []);
            }

            if ($samples === []) {
                $fail('camera.binding_missing', '', "camera.bindings.{$index}", "binding sẵn sàng của {$ref} (vị trí theo frame của shot)", is_array($given) ? ($given['state'] ?? null) : null, $source);

                continue;
            }

            usort($samples, static fn (array $one, array $other): int => $one['frame'] <=> $other['frame']);
            $radius = Moto3DCoordinates::finite($given['radius_m'] ?? null) ? (float) $given['radius_m'] : null;
            $moved = max(array_map(static fn (array $sample): float => self::length(self::minus($sample['position'], $samples[0]['position'])), $samples));
            $has = [
                'position' => true,
                'focus_distance' => true,
                'bounds' => $radius !== null,
                'transform' => $samples[0]['heading_deg'] !== null,
                'trajectory' => count($samples) > 1 && $moved > $still,
                'heading' => ! in_array(null, array_column($samples, 'heading_deg'), true),
                'rig_transform' => ! in_array(null, array_column($samples, 'forward'), true),
            ];

            foreach ((array) $binding['needs'] as $need) {
                if (! ($has[$need] ?? false)) {
                    $fail('camera.binding_missing', '', "camera.bindings.{$index}", "{$ref} có {$need}", 'binding không có '.$need, $source + ['need' => $need]);
                }
            }

            $tracks[$ref] = ['radius_m' => $radius, 'samples' => $samples];
        }

        return $tracks;
    }

    /**
     * The lens stands where target_ref places it; it looks at target_ref, or — when the first segment locks its aim, which
     * holds throughout and so from the first frame — at the look_at_ref of that segment.
     *
     * @param  array<string, mixed>  $camera
     * @param  array<string, array<string, mixed>>  $tracks
     * @return ?array<string, mixed> the camera as the shot opens: its position, its line of sight, how far its look point lies, its focal length and its focus; null when the stated numbers give no position
     */
    private static function opening(array $camera, array $tracks, \Closure $fail): ?array
    {
        $target = self::sample($tracks[$camera['target_ref']]['samples'], 0.0)['position'];
        $first = (array) ($camera['path'][0] ?? []);
        $aim = ($first['look_mode'] ?? null) === 'lock' && is_string($first['look_at_ref'] ?? null) && isset($tracks[$first['look_at_ref']])
            ? self::sample($tracks[$first['look_at_ref']]['samples'], 0.0)['position']
            : $target;

        if ($camera['pose_mode'] === 'rig') {
            $rig = array_column((array) ($camera['path'][0]['refs'] ?? []), 'ref', 'role')['rig'] ?? null;

            if (! is_string($rig) || ! isset($tracks[$rig])) {
                $fail('camera.binding_missing', 'SEG01', 'camera.path.0.refs', 'một ref role rig có binding', $rig, ['ref' => $rig, 'need' => 'rig_transform']);

                return null;
            }

            $at = self::sample($tracks[$rig]['samples'], 0.0);
            $position = $at['position'];
            $direction = (array) $at['forward'];
        } else {
            $heading = (float) self::sample($tracks[$camera['frame_ref']]['samples'], 0.0)['heading_deg'];
            $distance = (float) $camera['distance_m'];

            if ($camera['vertical_mode'] === 'elevation') {
                $position = Moto3DCoordinates::cameraPositionFromAzimuth($target, (float) $camera['azimuth_deg'], (float) $camera['vertical_value'], $distance, $heading);
            } else {
                $rise = (float) $camera['vertical_value'] - $target[1];

                if (abs($rise) >= $distance) {
                    $fail('camera.pose_unsolvable', '', 'camera.vertical_value', "máy cao hơn hoặc thấp hơn {$camera['target_ref']} ít hơn khoảng cách {$distance} m", ['height_m' => $camera['vertical_value'], 'target_height_m' => round($target[1], 4)], ['ref' => $camera['target_ref'], 'frame_ref' => $camera['frame_ref']]);

                    return null;
                }

                $flat = sqrt($distance * $distance - $rise * $rise);
                $side = Moto3DCoordinates::azimuthToDirection((float) $camera['azimuth_deg'] + $heading);
                $position = [$target[0] + $side[0] * $flat, (float) $camera['vertical_value'], $target[2] + $side[2] * $flat];
            }

            if (self::length(self::minus($aim, $position)) <= self::EPS) {
                $aim = $target;
            }

            $direction = self::unit(self::minus($aim, $position));
        }

        return [
            'pose_mode' => $camera['pose_mode'],
            'position' => array_map('floatval', $position),
            'direction' => array_map('floatval', $direction),
            'reach_m' => max(0.05, self::length(self::minus($camera['pose_mode'] === 'rig' ? $target : $aim, $position))),
            'focal_mm' => (float) $camera['lens_mm'],
            'focus_ref' => $camera['focus_ref'],
            'aperture_f' => $camera['aperture_f'] === null ? null : (float) $camera['aperture_f'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row  a segment of the handoff
     * @param  array<string, mixed>  $technique  its technique in the catalog
     * @param  list<float>  $position  the base camera where the segment starts
     * @param  list<float>  $direction  its line of sight where the segment starts
     * @return ?array<string, mixed> the segment with the geometry of its position and of its line of sight; null when the technique has no path from that pose
     */
    private static function segment(array $row, array $technique, array $position, array $direction, int $first, array $tracks, array $catalog, \Closure $fail, string $path): ?array
    {
        $id = (string) $row['id'];
        $name = (string) $row['technique'];
        $params = array_map('floatval', array_column((array) $row['params'], 'value', 'key')) + ['travel_m' => 0.0, 'angle_deg' => 0.0, 'end_height_m' => (float) $position[1]];
        $start = (int) $row['start_frame'] - $first;
        $end = (int) $row['end_frame'] - $first;
        $ref = $row['look_at_ref'];
        $still = (float) $catalog['profile']['joins']['position_m'];
        $source = ['technique' => $name, 'direction' => $row['direction'], 'params' => $row['params']];
        $degenerate = static function (string $expected, mixed $actual) use ($fail, $id, $path, $source): null {
            $fail('camera.path_degenerate', $id, $path, $expected, $actual, $source);

            return null;
        };

        if ($end <= $start) {
            return $degenerate('đoạn có ít nhất một frame', ['start_frame' => $start, 'end_frame' => $end]);
        }

        $flat = [$direction[0], 0.0, $direction[2]];
        $level = self::length($flat) > 1e-6 ? self::unit($flat) : null;
        $right = $level === null ? null : self::unit(self::cross($level, [0.0, 1.0, 0.0]));
        $sign = in_array($row['direction'], ['in', 'right', 'up', 'forward', 'counterclockwise'], true) ? 1.0 : -1.0;
        $line = static fn (array $to): array => ['kind' => 'line', 'from' => $position, 'to' => $to];
        $geometry = ['kind' => 'hold', 'at' => $position];
        $length = 0.0;

        switch ($name) {
            case 'dolly':
                $geometry = $line(self::plus($position, self::scale($direction, $sign * $params['travel_m'])));
                break;
            case 'truck':
            case 'macro_slide':
                if ($right === null) {
                    return $degenerate('hướng nhìn không thẳng đứng để có trục ngang của camera', ['direction' => $direction]);
                }

                $geometry = $line(self::plus($position, self::scale($right, $sign * $params['travel_m'])));
                break;
            case 'pedestal':
                $geometry = $line(self::plus($position, [0.0, $sign * $params['travel_m'], 0.0]));
                break;
            case 'crane':
            case 'drone':
                if ($level === null || $right === null) {
                    return $degenerate('hướng nhìn không thẳng đứng để có hướng tới trước của camera', ['direction' => $direction]);
                }

                $along = match ($row['direction']) {
                    'forward' => $level, 'backward' => self::scale($level, -1.0), 'right' => $right, default => self::scale($right, -1.0),
                };
                $to = [$position[0] + $along[0] * $params['travel_m'], $params['end_height_m'], $position[2] + $along[2] * $params['travel_m']];

                if ($name === 'crane' && abs($to[1] - $position[1]) <= $still) {
                    return $degenerate('crane đổi cả tầm ngang và độ cao', ['start_height_m' => round($position[1], 4), 'end_height_m' => $to[1]]);
                }

                if ($row['path_shape'] !== 'curve') {
                    $geometry = $line($to);
                    break;
                }

                $bulge = $params['curve_bulge_m'] ?? 0.0;
                $middle = self::plus(self::scale(self::plus($position, $to), 0.5), [0.0, $bulge, 0.0]);

                if (self::length(self::cross(self::minus($middle, $position), self::minus($to, $position))) <= $still * max(1.0, self::length(self::minus($to, $position)))) {
                    return $degenerate('ba điểm của đường cong không thẳng hàng', ['p0' => $position, 'p1' => $middle, 'p2' => $to]);
                }

                $arc = [0.0];
                $before = $position;

                for ($step = 1; $step <= self::ARC_STEPS; $step++) {
                    $point = self::bezier($position, $middle, $to, $step / self::ARC_STEPS);
                    $arc[] = $arc[$step - 1] + self::length(self::minus($point, $before));
                    $before = $point;
                }

                $geometry = ['kind' => 'bezier', 'p0' => $position, 'p1' => $middle, 'p2' => $to, 'arc' => $arc];
                $length = $arc[self::ARC_STEPS];
                break;
            case 'orbit':
                $centre = self::sample($tracks[$ref]['samples'], (float) $start)['position'];
                $offset = self::minus($position, $centre);
                $radius = hypot($offset[0], $offset[2]);

                if ($radius <= $still) {
                    return $degenerate("máy đứng lệch khỏi trục đứng qua {$ref} để quay quanh nó", ['radius_m' => $radius]);
                }

                $geometry = ['kind' => 'orbit', 'centre_ref' => $ref, 'offset' => $offset, 'angle_deg' => $sign * $params['angle_deg']];
                $length = $radius * deg2rad($params['angle_deg']);
                break;
            case 'tracking':
            case 'follow':
                $at = self::sample($tracks[$ref]['samples'], (float) $start);
                $geometry = $name === 'tracking'
                    ? ['kind' => 'world_offset', 'target_ref' => $ref, 'offset' => self::minus($position, $at['position'])]
                    : ['kind' => 'heading_offset', 'target_ref' => $ref, 'offset' => self::turn(self::minus($position, $at['position']), -(float) $at['heading_deg'])];
                $length = self::travel($tracks[$ref]['samples'], $start, $end);

                if ($length <= $still) {
                    $fail('camera.path_degenerate', $id, $path, "{$ref} di chuyển trên các frame {$start}–".($end - 1)." mà đoạn {$name} hiện ra để máy bám theo", ['target_travel_m' => round($length, 6), 'start_frame' => $start, 'last_shown_frame' => $end - 1], $source + ['ref' => $ref]);

                    return null;
                }
                break;
            case 'pov':
                $geometry = ['kind' => 'rig', 'rig_ref' => array_column((array) $row['refs'], 'ref', 'role')['rig'] ?? null];

                if (! is_string($geometry['rig_ref']) || ! isset($tracks[$geometry['rig_ref']])) {
                    $fail('camera.binding_missing', $id, "{$path}.refs", 'một ref role rig có binding', $geometry['rig_ref'], ['ref' => $geometry['rig_ref'], 'need' => 'rig_transform']);

                    return null;
                }
                break;
        }

        if ($geometry['kind'] === 'line') {
            $length = self::length(self::minus($geometry['to'], $geometry['from']));
        }

        if (($technique['motion'] ?? null) === 'position' && ! in_array($name, self::SOURCE_TIME, true) && $length <= $still) {
            return $degenerate('máy thực sự dịch chuyển', ['length_m' => $length]);
        }

        $segment = [
            'id' => $id, 'technique' => $name, 'direction' => $row['direction'], 'start_frame' => $start, 'end_frame' => $end,
            'easing' => $row['easing'], 'join' => $row['join'], 'framing_ref' => $row['framing_ref'],
            'time' => in_array($name, self::SOURCE_TIME, true) ? ['mode' => 'source'] : ['mode' => 'hermite', 'm0' => 1.0, 'm1' => 1.0],
            'position' => $geometry,
            'look' => ['kind' => 'fixed', 'direction' => $direction],
            'length_m' => $length,
            'sweep_deg' => 0.0,
        ];

        if ($name === 'pan' || $name === 'tilt') {
            $signed = (in_array($row['direction'], ['left', 'up'], true) ? 1.0 : -1.0) * $params['angle_deg'];
            $pitch = rad2deg(asin(max(-1.0, min(1.0, $direction[1]))));
            $limit = (float) $catalog['opening']['elevation_deg']['max'];

            if ($name === 'tilt' && abs($pitch + $signed) > $limit + self::EPS) {
                $fail('camera.pitch_limit', $id, "{$path}.params", "hướng nhìn nghiêng trong ±{$limit}°", ['start_pitch_deg' => round($pitch, 4), 'end_pitch_deg' => round($pitch + $signed, 4)], $source);

                return null;
            }

            if ($name === 'pan' && $level === null) {
                return $degenerate('hướng nhìn không thẳng đứng để xoay ngang', ['direction' => $direction]);
            }

            $segment['look'] = ['kind' => 'sweep', 'axis' => $name === 'pan' ? 'yaw' : 'pitch', 'azimuth_deg' => rad2deg(atan2($direction[0], $direction[2])), 'pitch_deg' => $pitch, 'angle_deg' => $signed];
            $segment['sweep_deg'] = (float) $params['angle_deg'];
            [, $swept] = self::pose($tracks, $segment, (float) $end);
            $aim = self::minus(self::sample($tracks[$ref]['samples'], (float) $end)['position'], $position);
            $far = self::length($aim);
            $allowed = (float) $catalog['profile']['joins']['look_deg'] + ($far > self::EPS ? rad2deg(asin(min(1.0, ($tracks[$ref]['radius_m'] ?? 0.0) / $far))) : 180.0);
            $miss = $far <= self::EPS ? 0.0 : ($name === 'pan'
                ? abs(self::wrap(rad2deg(atan2($aim[0], $aim[2])) - rad2deg(atan2($swept[0], $swept[2]))))
                : abs(rad2deg(asin(max(-1.0, min(1.0, $aim[1] / $far)))) - rad2deg(asin(max(-1.0, min(1.0, $swept[1]))))));

            if ($miss > $allowed) {
                $fail('camera.look_target_missed', $id, "{$path}.params", "sau khi xoay {$params['angle_deg']}° {$row['direction']}, hướng nhìn tới vùng của {$ref} (lệch tối đa ".round($allowed, 3).'°)', ['miss_deg' => round($miss, 3)], $source + ['ref' => $ref]);

                return null;
            }
        } elseif ($row['look_mode'] === 'lock') {
            $segment['look'] = ['kind' => 'lock', 'ref' => $ref, 'fallback' => $direction];
        } elseif ($row['look_mode'] === 'rig') {
            $segment['look'] = ['kind' => 'rig', 'rig_ref' => $geometry['rig_ref'] ?? null];
        } elseif ($row['look_mode'] === 'transition') {
            [$arrive] = self::pose($tracks, $segment, (float) $end);
            $aim = self::minus(self::sample($tracks[$ref]['samples'], (float) $end)['position'], $arrive);

            if (self::length($aim) <= self::EPS || self::angle($direction, self::unit($aim)) > 180.0 - 1e-3) {
                return $degenerate("hướng nhìn cuối đoạn tới {$ref} xác định được mặt phẳng xoay", ['from' => $direction, 'aim' => $aim]);
            }

            $segment['look'] = ['kind' => 'turn', 'from' => $direction, 'to' => self::unit($aim)];
            $segment['sweep_deg'] = self::angle($direction, self::unit($aim));
        }

        return $segment;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @return list<array<string, mixed>> the segments with the slope of their progress at either end: linear keeps one speed along its path, smooth starts and ends at rest where the chain of moves starts or settles, keeps the speed across a join that continues and is left free at a cut; a slope that would run the path backwards or past its end is an error
     */
    private static function timed(array $segments, array $tracks, int $fps, \Closure $fail): array
    {
        $seconds = static fn (array $segment): float => ($segment['end_frame'] - $segment['start_frame']) / $fps;
        $measure = static fn (array $segment): array => match (true) {
            $segment['time']['mode'] === 'source' => ['source', 0.0],
            $segment['length_m'] > 1e-9 => ['m', (float) $segment['length_m']],
            $segment['sweep_deg'] > 1e-9 => ['deg', (float) $segment['sweep_deg']],
            default => ['none', 0.0],
        };
        $smooth = static fn (array $segment): bool => $segment['time']['mode'] === 'hermite' && $segment['easing'] === 'smooth';
        $rate = static function (array $segment, string $unit, float $frame, float $side) use ($tracks, $fps, $measure, $seconds): float {
            [$own, $size] = $measure($segment);

            if ($own !== 'source') {
                return $own === $unit ? $size / $seconds($segment) : 0.0;
            }

            [$here, $look] = self::pose($tracks, $segment, $frame);
            [$there, $next] = self::pose($tracks, $segment, $frame + $side * self::VELOCITY_STEP_FRAMES);

            return ($unit === 'm' ? self::length(self::minus($there, $here)) : self::angle($look, $next)) * $fps / self::VELOCITY_STEP_FRAMES;
        };
        $count = count($segments);

        foreach ($segments as $index => $segment) {
            if (! $smooth($segment)) {
                continue;
            }

            [$unit, $size] = $measure($segment);
            $slope = static fn (float $speed): float => $size > 0.0 ? $speed * $seconds($segment) / $size : 0.0;
            $before = $index > 0 && $segments[$index - 1]['join'] === 'continue' ? $segments[$index - 1] : null;
            $after = $index < $count - 1 && $segment['join'] === 'continue' ? $segments[$index + 1] : null;
            $shared = static function (array $other, float $frame, float $side) use ($segment, $unit, $size, $smooth, $measure, $seconds, $rate): float {
                if (! $smooth($other)) {
                    return $rate($other, $unit, $frame, $side);
                }

                [$otherUnit, $otherSize] = $measure($other);

                return $otherUnit === $unit && $unit !== 'none' ? ($size + $otherSize) / ($seconds($segment) + $seconds($other)) : 0.0;
            };
            $m0 = $before === null ? 0.0 : $slope($shared($before, (float) $segment['start_frame'], -1.0));
            $m1 = match (true) {
                $after !== null => $slope($shared($after, (float) $segment['end_frame'], 1.0)),
                $segment['join'] === 'cut' && $unit !== 'none' => (3.0 - $m0) / 2,
                default => 0.0,
            };

            foreach (['m0' => $m0, 'm1' => $m1] as $name => $value) {
                if ($value < -1e-9 || $value > 3.0 + 1e-9) {
                    $fail('camera.join_incompatible', $segment['id'], "segments.{$index}.time.{$name}", 'smooth giữ vận tốc qua mối nối mà đường đi không lùi và không vượt điểm cuối (độ dốc tiến độ 0–3)', round($value, 4), ['join' => $name === 'm0' ? 'continue từ đoạn trước' : $segment['join'], 'easing' => $segment['easing']]);
                }
            }

            $segments[$index]['time'] = ['mode' => 'hermite', 'm0' => $m0, 'm1' => $m1];
        }

        return $segments;
    }

    /**
     * @param  array<string, mixed>  $camera
     * @return array{lens: list<array<string, mixed>>, focus: list<array<string, mixed>>, handheld: list<array<string, mixed>>} what writes the focal length, the focus distance and the sway, each on the frames of the shot: a zoom starts from the focal length in force, a rack focus from the focus in force, a sway carries its own seed and the frames its envelope rises and falls on
     */
    private static function controls(array $camera, int $first, int $fps, int $seed, array $catalog, \Closure $fail): array
    {
        $writers = [];

        foreach ([...(array) $camera['path'], ...(array) $camera['effects']] as $row) {
            $writers[$row['id']] = $row;
        }

        $window = static fn (array $row): array => ['by' => $row['by'], 'start_frame' => (int) $writers[$row['by']]['start_frame'] - $first, 'end_frame' => (int) $writers[$row['by']]['end_frame'] - $first, 'easing' => $writers[$row['by']]['easing']];
        $lens = [];
        $focus = [];
        $handheld = [];
        $focalNow = (float) $camera['lens_mm'];
        $focusNow = $camera['focus_ref'];

        foreach ((array) $camera['derived']['lens'] as $index => $row) {
            if (abs((float) $row['from_mm'] - $focalNow) > 1e-9) {
                $fail('camera.optics_state', (string) $row['by'], "camera.derived.lens.{$index}.from_mm", "zoom bắt đầu từ tiêu cự đang dùng {$focalNow} mm", $row['from_mm'], ['by' => $row['by']]);
            }

            $lens[] = $window($row) + ['from_mm' => (float) $row['from_mm'], 'to_mm' => (float) $row['to_mm']];
            $focalNow = (float) $row['to_mm'];
        }

        foreach ((array) $camera['derived']['focus'] as $index => $row) {
            $stated = array_column((array) $writers[$row['by']]['refs'], 'ref', 'role')['focus_from'] ?? null;

            if ($camera['aperture_f'] === null || $focusNow === null || $row['from_ref'] !== $focusNow || $stated !== $focusNow) {
                $fail('camera.optics_state', (string) $row['by'], "camera.derived.focus.{$index}", 'rack focus bắt đầu từ điểm nét đang dùng và camera có khẩu độ', ['focus_in_force' => $focusNow, 'focus_from' => $stated, 'aperture_f' => $camera['aperture_f']], ['by' => $row['by']]);
            }

            $focus[] = $window($row) + ['from_ref' => $row['from_ref'], 'to_ref' => $row['to_ref']];
            $focusNow = $row['to_ref'];
        }

        $envelope = (array) $catalog['effects']['handheld_envelope'];

        foreach ($writers as $id => $row) {
            if ($row['technique'] !== 'handheld') {
                continue;
            }

            $params = array_map('floatval', array_column((array) $row['params'], 'value', 'key'));
            $start = (int) $row['start_frame'] - $first;
            $end = (int) $row['end_frame'] - $first;
            $handheld[] = [
                'by' => $id, 'start_frame' => $start, 'end_frame' => $end,
                'amplitude_m' => $params['amplitude_m'] ?? 0.0, 'amplitude_deg' => $params['amplitude_deg'] ?? 0.0, 'frequency_hz' => $params['frequency_hz'] ?? 0.0,
                'seed' => Moto3DCameraCheck::hash32($seed, count($handheld) + 1),
                'edge_frames' => min((float) $envelope['edge_ms'] * $fps / 1000, (float) $envelope['edge_share'] * ($end - $start)),
            ];
        }

        foreach ([...$lens, ...$focus, ...$handheld] as $row) {
            if ($row['end_frame'] <= $row['start_frame']) {
                $fail('camera.path_degenerate', (string) $row['by'], 'camera.effects', 'hiệu ứng có ít nhất một frame', ['start_frame' => $row['start_frame'], 'end_frame' => $row['end_frame']], ['by' => $row['by']]);
            }
        }

        return ['lens' => $lens, 'focus' => $focus, 'handheld' => $handheld];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $profile  the profile of the camera catalog
     * @return list<array<string, mixed>> what was measured where the shot opens and at every join: the gap of the position and of the line of sight, the gap of the velocity where the move continues, the speed left where it settles — a segment that settles comes to rest in the motion it performs: the turn of a line of sight locked on a subject is measured with the subject held where it is on that frame, the subject moving on being its own motion and not the camera's; a gap past the thresholds of the profile is camera.join_incompatible
     */
    private static function joins(array $plan, array $profile, \Closure $fail): array
    {
        $limits = (array) $profile['joins'];
        $fps = $plan['fps'];
        $step = self::VELOCITY_STEP_FRAMES;
        $velocity = static function (array $segment, float $frame, float $side, ?array $tracks = null) use ($plan, $fps, $step): array {
            $tracks ??= $plan['tracks'];
            [$here, $look] = self::pose($tracks, $segment, $frame);
            [$there, $next] = self::pose($tracks, $segment, $frame + $side * $step);

            return [self::scale(self::minus($there, $here), $side * $fps / $step), self::scale(self::minus($next, $look), $side * $fps / $step * 180 / M_PI)];
        };
        $rows = [];
        $segments = $plan['segments'];
        [$position, $look] = self::pose($plan['tracks'], $segments[0], 0.0);
        $rows[] = ['at' => 'open', 'frame' => 0, 'after' => null, 'before' => $segments[0]['id'], 'join' => 'open',
            'position_gap_m' => self::length(self::minus($position, $plan['opening']['position'])), 'look_gap_deg' => self::angle($look, $plan['opening']['direction']),
            'linear_velocity_gap_m_s' => null, 'angular_velocity_gap_deg_s' => null];

        foreach ($segments as $index => $segment) {
            $next = $segments[$index + 1] ?? null;
            $frame = (float) $segment['end_frame'];
            [$out, $turnOut] = $velocity($segment, $frame, -1.0);
            $row = ['at' => 'join', 'frame' => $segment['end_frame'], 'after' => $segment['id'], 'before' => $next['id'] ?? null, 'join' => $segment['join'],
                'position_gap_m' => 0.0, 'look_gap_deg' => 0.0, 'linear_velocity_gap_m_s' => null, 'angular_velocity_gap_deg_s' => null];

            if ($next !== null) {
                [$endPosition, $endLook] = self::pose($plan['tracks'], $segment, $frame);
                [$startPosition, $startLook] = self::pose($plan['tracks'], $next, $frame);
                $row['position_gap_m'] = self::length(self::minus($startPosition, $endPosition));
                $row['look_gap_deg'] = self::angle($startLook, $endLook);
            }

            if ($segment['join'] === 'continue' && $next !== null) {
                [$in, $turnIn] = $velocity($next, $frame, 1.0);
                $row['linear_velocity_gap_m_s'] = self::length(self::minus($in, $out));
                $row['angular_velocity_gap_deg_s'] = self::length(self::minus($turnIn, $turnOut));
            } elseif ($segment['join'] === 'settle') {
                $held = $plan['tracks'];

                if ($segment['look']['kind'] === 'lock') {
                    $held[$segment['look']['ref']]['samples'] = [['frame' => $frame] + self::sample($plan['tracks'][$segment['look']['ref']]['samples'], $frame)];
                }

                $row['linear_velocity_gap_m_s'] = self::length($out);
                $row['angular_velocity_gap_deg_s'] = self::length($velocity($segment, $frame, -1.0, $held)[1]);
            }

            $rows[] = $row;
        }

        foreach ($rows as $row) {
            $over = array_filter([
                'position_m' => $row['position_gap_m'] > $limits['position_m'] ? $row['position_gap_m'] : null,
                'look_deg' => $row['look_gap_deg'] > $limits['look_deg'] ? $row['look_gap_deg'] : null,
                'linear_velocity_m_s' => $row['linear_velocity_gap_m_s'] !== null && $row['linear_velocity_gap_m_s'] > $limits['linear_velocity_m_s'] ? $row['linear_velocity_gap_m_s'] : null,
                'angular_velocity_deg_s' => $row['angular_velocity_gap_deg_s'] !== null && $row['angular_velocity_gap_deg_s'] > $limits['angular_velocity_deg_s'] ? $row['angular_velocity_gap_deg_s'] : null,
            ], static fn (?float $value): bool => $value !== null);

            if ($over !== []) {
                $fail('camera.join_incompatible', (string) ($row['after'] ?? $row['before']), $row['at'] === 'open' ? 'opening' : 'joins.'.$row['after'],
                    array_intersect_key($limits, $over) + ['join' => $row['join']], array_map(static fn (float $value): float => round($value, 5), $over),
                    ['after' => $row['after'], 'before' => $row['before'], 'frame' => $row['frame'], 'join' => $row['join']]);
            }
        }

        return $rows;
    }

    /**
     * Checks the camera the shot shows — the base camera with its effects, the handheld sway included — on the frames the
     * shot exports, by finite differences, against the limits of the profile: its speed, the speed its line of sight
     * turns at and its acceleration, across its joins as within its segments. A camera that keeps pace with a target is
     * measured against that target, a camera on a rig against the rig, so what is measured is the motion the camera adds.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $profile
     */
    private static function limits(array $plan, array $profile, \Closure $fail): void
    {
        $limits = (array) $profile['motion'];
        $fps = $plan['fps'];
        $worst = ['linear_speed_m_s' => [0.0, 0], 'angular_speed_deg_s' => [0.0, 0], 'linear_acceleration_m_s2' => [0.0, 0]];
        $before = null;
        $speedBefore = null;

        for ($frame = 0; $frame < $plan['frame_count']; $frame++) {
            $segment = self::segmentAt($plan, (float) $frame);
            $state = self::stateAtFrame($plan, (float) $frame);
            $position = $state['position'];
            $look = $state['direction'];
            $geometry = $segment['position'];
            [$key, $anchor] = match ($geometry['kind']) {
                'world_offset', 'heading_offset' => ['target:'.$geometry['target_ref'], self::sample($plan['tracks'][$geometry['target_ref']]['samples'], (float) $frame)['position']],
                'rig' => ['rig:'.$geometry['rig_ref'], self::sample($plan['tracks'][$geometry['rig_ref']]['samples'], (float) $frame)['position']],
                default => ['world', [0.0, 0.0, 0.0]],
            };
            $relative = self::minus($position, $anchor);

            if ($before !== null && $before['key'] === $key) {
                $speed = self::scale(self::minus($relative, $before['relative']), (float) $fps);
                $measured = ['linear_speed_m_s' => self::length($speed), 'angular_speed_deg_s' => self::angle($look, $before['look']) * $fps];

                if ($speedBefore !== null) {
                    $measured['linear_acceleration_m_s2'] = self::length(self::minus($speed, $speedBefore)) * $fps;
                }

                foreach ($measured as $name => $value) {
                    if ($value > $worst[$name][0]) {
                        $worst[$name] = [$value, $frame];
                    }
                }

                $speedBefore = $speed;
            } else {
                $speedBefore = null;
            }

            $before = ['key' => $key, 'relative' => $relative, 'look' => $look];
        }

        foreach ($worst as $name => [$value, $frame]) {
            if ($value > $limits[$name] + 1e-6) {
                $fail('camera.motion_limit', self::segmentAt($plan, (float) $frame)['id'], 'segments', [$name => $limits[$name]], [$name => round($value, 4), 'frame' => $frame], ['profile' => $profile['version']]);
            }
        }
    }

    /**
     * Checks that a rack focus has two depths that read apart: with the focus on one reference, the other lies outside
     * the depth of field of the lens and aperture in force, where the shift starts and where it ends.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $camera
     */
    private static function optics(array $plan, array $camera, \Closure $fail): void
    {
        foreach ($plan['focus'] as $index => $window) {
            foreach (['start_frame' => [$window['from_ref'], $window['to_ref']], 'end_frame' => [$window['to_ref'], $window['from_ref']]] as $edge => [$sharp, $soft]) {
                $state = self::stateAtFrame($plan, (float) $window[$edge]);
                $position = $state['base']['position'];
                $focus = self::length(self::minus(self::sample($plan['tracks'][$sharp]['samples'], (float) $window[$edge])['position'], $position));
                $depth = self::length(self::minus(self::sample($plan['tracks'][$soft]['samples'], (float) $window[$edge])['position'], $position));
                $focal = $state['focal_mm'] / 1000;
                $focus = max($focus, $focal * 1.5);
                $disc = $depth <= self::EPS ? 0.0 : $focal * $focal * abs($depth - $focus) / ((float) $plan['opening']['aperture_f'] * ($focus - $focal) * $depth) * 1000;

                if ($disc < self::CIRCLE_OF_CONFUSION_MM) {
                    $fail('camera.focus_depths_indistinct', (string) $window['by'], "focus.{$index}", ['blur_disc_mm_min' => self::CIRCLE_OF_CONFUSION_MM, 'sharp' => $sharp, 'soft' => $soft],
                        ['blur_disc_mm' => round($disc, 5), 'sharp_distance_m' => round($focus, 4), 'soft_distance_m' => round($depth, 4), 'focal_mm' => $state['focal_mm'], 'aperture_f' => $plan['opening']['aperture_f'], 'frame' => $window[$edge]],
                        ['by' => $window['by'], 'focus_from' => $window['from_ref'], 'focus_to' => $window['to_ref'], 'aperture_f' => $camera['aperture_f']]);
                }
            }
        }
    }

    /**
     * Checks, with the camera after its effects, that the reference a segment frames lies inside the frame where the
     * shot states its framing: the first frame the shot exports (the framing reference and scale of the camera), the
     * last frame of each segment, and every frame of a segment whose camera holds still (its position kind hold), since
     * the composition it states lasts as long as it holds. Each frame reads the reference where its track places it on
     * that frame, so a subject that moves while the camera holds is followed through the frames it is shown.
     * A reference whose track pins the box it fills on that frame (a volume: a zone, a feature, a part, the vehicle, an
     * object, a tool) is in frame unless the whole box lies beyond one side of the view or behind the lens; any other
     * reference by its point. The frames that fail make one error (camera.framing_out_of_view), with the first, the
     * last, their count and the worst offset. Under a framing of WHOLE_FRAMINGS a subject with a body (not a zone or a
     * location, which are places) is also held wholly inside the view, every corner of its box in front of the lens and
     * inside the frame: the frames in frame that cut it make one warning (camera.subject_cut), measured the same way, for
     * what places the subject to answer (the solver) or for the approved numbers to be changed; the camera is not moved.
     * The plan carries what is read, so the camera compiled again from the pinned tracks is held to the same frame.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $camera
     */
    private static function framing(array $plan, array $camera, \Closure $fail, \Closure $warn): void
    {
        $moments = [['frames' => [0], 'ref' => $camera['framing_ref'], 'framing' => (string) ($camera['scale'] ?? ''), 'subject' => '', 'path' => 'opening']];

        foreach ($plan['segments'] as $index => $segment) {
            $still = ($segment['position']['kind'] ?? null) === 'hold';
            $moments[] = [
                'frames' => $still ? range((int) $segment['start_frame'], (int) $segment['end_frame'] - 1) : [(int) $segment['end_frame'] - 1],
                'ref' => $segment['framing_ref'],
                'framing' => (string) ($camera['path'][$index]['framing'] ?? ''),
                'subject' => $segment['id'],
                'path' => "segments.{$index}",
            ];
        }

        foreach ($moments as $moment) {
            if (! is_string($moment['ref']) || ! isset($plan['tracks'][$moment['ref']])) {
                continue;
            }

            $whole = in_array($moment['framing'], self::WHOLE_FRAMINGS, true) && preg_match('/^(zone|location):/', $moment['ref']) !== 1;
            $failed = [];
            $cut = [];

            foreach ($moment['frames'] as $frame) {
                $seen = self::outOfView($plan, $moment['ref'], (float) $frame, false);

                if ($seen !== null) {
                    $failed[] = ['frame' => $frame, 'seen' => $seen];
                } elseif ($whole && ($seen = self::outOfView($plan, $moment['ref'], (float) $frame, true)) !== null) {
                    $cut[] = ['frame' => $frame, 'seen' => $seen];
                }
            }

            $source = static fn (array $frames): array => ['ref' => $moment['ref'], 'frame' => min(array_column($frames, 'frame')), 'framing' => $moment['framing']];

            if ($failed !== []) {
                $fail('camera.framing_out_of_view', $moment['subject'], $moment['path'], "{$moment['ref']} nằm trong khung hình của camera sau hiệu ứng", self::framesFailed($failed, false), $source($failed));
            }

            if ($cut !== []) {
                $warn('camera.subject_cut', $moment['subject'], $moment['path'], "{$moment['ref']} nằm trọn trong khung hình của camera sau hiệu ứng (cỡ cảnh {$moment['framing']} thấy cả chủ thể)", self::framesFailed($cut, true), $source($cut));
            }
        }
    }

    /**
     * @param  list<array{frame: int, seen: list<float>}>  $failed  the frames that fail, with how far the reference lies (outOfView())
     * @return array{frame: int, frames: list<int>, count: int, worst_frame: int, whole: bool, offset_of_half_frame: list<float>} what a framing problem measured: the first and last frame, their count, the worst frame and its offset in half frames (-1 behind the lens)
     */
    private static function framesFailed(array $failed, bool $whole): array
    {
        usort($failed, static fn (array $a, array $b): int => [max($b['seen']), $a['frame']] <=> [max($a['seen']), $b['frame']]);
        $frames = array_column($failed, 'frame');

        return [
            'frame' => min($frames),
            'frames' => [min($frames), max($frames)],
            'count' => count($frames),
            'worst_frame' => $failed[0]['frame'],
            'whole' => $whole,
            'offset_of_half_frame' => array_map(static fn (float $value): float => is_finite($value) ? round($value, 3) : -1.0, $failed[0]['seen']),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  bool  $whole  whether the reference must lie wholly inside the view
     * @return ?list<float> null when the reference is framed on the frame; else how far it lies from the middle of the frame, in half frames across and up (the largest over the corners of its box when it must lie wholly inside, the nearest corner when it lies wholly beyond one side), INF behind the lens
     */
    private static function outOfView(array $plan, string $ref, float $frame, bool $whole): ?array
    {
        $aspect = Moto3DShotDraft::WIDTH / Moto3DShotDraft::HEIGHT;
        $state = self::stateAtFrame($plan, $frame);
        $forward = $state['direction'];
        $flat = [$forward[0], 0.0, $forward[2]];
        $right = self::length($flat) > 1e-6 ? self::unit(self::cross(self::unit($flat), [0.0, 1.0, 0.0])) : [-1.0, 0.0, 0.0];
        $up = self::cross($right, $forward);
        $to = self::minus(self::sample($plan['tracks'][$ref]['samples'], $frame)['position'], $state['position']);
        $half = [$state['film_gauge_mm'] * min($aspect, 1.0) / 2 / $state['focal_mm'], $state['film_gauge_mm'] / max($aspect, 1.0) / 2 / $state['focal_mm']];
        $offset = static function (array $at) use ($forward, $right, $up, $half): array {
            $depth = self::dot($at, $forward);

            return $depth > self::EPS ? [abs(self::dot($at, $right)) / $depth / $half[0], abs(self::dot($at, $up)) / $depth / $half[1]] : [INF, INF];
        };
        $box = self::boxAt($plan['tracks'][$ref]['samples'], $frame);

        if ($box === null) {
            if (self::length($to) <= self::EPS) {
                return null;
            }

            $seen = $offset($to);

            return max($seen) > 1.0 ? $seen : null;
        }

        $corners = [];

        foreach ([$box['min'][0], $box['max'][0]] as $x) {
            foreach ([$box['min'][1], $box['max'][1]] as $y) {
                foreach ([$box['min'][2], $box['max'][2]] as $z) {
                    $corners[] = self::minus([$x, $y, $z], $state['position']);
                }
            }
        }

        $offsets = array_map($offset, $corners);

        if ($whole) {
            $widest = [max(array_column($offsets, 0)), max(array_column($offsets, 1))];

            return max($widest) > 1.0 ? $widest : null;
        }

        $beyond = array_filter([
            static fn (array $at): float => self::dot($at, $right) - $half[0] * self::dot($at, $forward),
            static fn (array $at): float => -self::dot($at, $right) - $half[0] * self::dot($at, $forward),
            static fn (array $at): float => self::dot($at, $up) - $half[1] * self::dot($at, $forward),
            static fn (array $at): float => -self::dot($at, $up) - $half[1] * self::dot($at, $forward),
            static fn (array $at): float => -self::dot($at, $forward),
        ], static fn (\Closure $side): bool => min(array_map($side, $corners)) > 0.0);

        return $beyond === [] ? null : array_reduce($offsets, static fn (?array $best, array $seen): array => $best === null || max($seen) < max($best) ? $seen : $best);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed> the segment that holds a frame: the one it starts in, the last one from the end of the shot on
     */
    private static function segmentAt(array $plan, float $frame): array
    {
        foreach ($plan['segments'] as $segment) {
            if ($frame < $segment['end_frame']) {
                return $segment;
            }
        }

        return $plan['segments'][count($plan['segments']) - 1];
    }

    /**
     * @param  array<string, array<string, mixed>>  $tracks
     * @param  array<string, mixed>  $segment
     * @return array{0: list<float>, 1: list<float>} the position and the line of sight of the base camera of a segment at a frame; before its first frame it stands at its start, after its last at its end, and what it reads of a target it reads at that frame
     */
    private static function pose(array $tracks, array $segment, float $frame): array
    {
        $tau = self::progress($frame, (float) $segment['start_frame'], (float) $segment['end_frame']);
        $time = $segment['time'];
        $u = $time['mode'] === 'hermite'
            ? ($tau * $tau * $tau - 2 * $tau * $tau + $tau) * $time['m0'] + (-2 * $tau * $tau * $tau + 3 * $tau * $tau) + ($tau * $tau * $tau - $tau * $tau) * $time['m1']
            : $tau;
        $geometry = $segment['position'];

        switch ($geometry['kind']) {
            case 'line':
                $position = self::plus($geometry['from'], self::scale(self::minus($geometry['to'], $geometry['from']), $u));
                break;
            case 'bezier':
                $arc = $geometry['arc'];
                $steps = count($arc) - 1;
                $want = $u * $arc[$steps];
                $at = 0;

                while ($at < $steps - 1 && $arc[$at + 1] < $want) {
                    $at++;
                }

                $chord = $arc[$at + 1] - $arc[$at];
                $position = self::bezier($geometry['p0'], $geometry['p1'], $geometry['p2'], ($at + ($chord > 0.0 ? ($want - $arc[$at]) / $chord : 0.0)) / $steps);
                break;
            case 'orbit':
                $position = self::plus(self::sample($tracks[$geometry['centre_ref']]['samples'], $frame)['position'], self::turn($geometry['offset'], $geometry['angle_deg'] * $u));
                break;
            case 'world_offset':
                $position = self::plus(self::sample($tracks[$geometry['target_ref']]['samples'], $frame)['position'], $geometry['offset']);
                break;
            case 'heading_offset':
                $target = self::sample($tracks[$geometry['target_ref']]['samples'], $frame);
                $position = self::plus($target['position'], self::turn($geometry['offset'], (float) $target['heading_deg']));
                break;
            case 'rig':
                $position = self::sample($tracks[$geometry['rig_ref']]['samples'], $frame)['position'];
                break;
            default:
                $position = $geometry['at'];
        }

        $look = $segment['look'];

        switch ($look['kind']) {
            case 'lock':
                $aim = self::minus(self::sample($tracks[$look['ref']]['samples'], $frame)['position'], $position);
                $direction = self::length($aim) > 1e-9 ? self::unit($aim) : $look['fallback'];
                break;
            case 'sweep':
                $azimuth = deg2rad($look['azimuth_deg'] + ($look['axis'] === 'yaw' ? $look['angle_deg'] * $u : 0.0));
                $pitch = deg2rad($look['pitch_deg'] + ($look['axis'] === 'pitch' ? $look['angle_deg'] * $u : 0.0));
                $direction = [sin($azimuth) * cos($pitch), sin($pitch), cos($azimuth) * cos($pitch)];
                break;
            case 'turn':
                $omega = acos(max(-1.0, min(1.0, self::dot($look['from'], $look['to']))));
                $direction = $omega < 1e-9
                    ? $look['from']
                    : self::unit(self::plus(self::scale($look['from'], sin((1 - $u) * $omega) / sin($omega)), self::scale($look['to'], sin($u * $omega) / sin($omega))));
                break;
            case 'rig':
                $direction = (array) self::sample($tracks[$look['rig_ref']]['samples'], $frame)['forward'];
                break;
            default:
                $direction = $look['direction'];
        }

        return [$position, $direction];
    }

    /**
     * @param  list<array<string, mixed>>  $samples  the pinned samples of a track
     * @return ?array{min: list<float>, max: list<float>} the world box the reference fills on a frame: the sample of that frame, else the only sample of what stands still; null when the track pins none
     */
    private static function boxAt(array $samples, float $frame): ?array
    {
        $sample = count($samples) === 1 ? $samples[0] : (array_values(array_filter($samples, static fn (array $row): bool => abs((float) $row['frame'] - $frame) <= self::EPS))[0] ?? null);

        return is_array($sample['box'] ?? null) ? $sample['box'] : null;
    }

    /**
     * @param  list<array{frame: float, position: list<float>, heading_deg: ?float, forward: ?list<float>}>  $samples  in the order of their frames
     * @return array{position: list<float>, heading_deg: ?float, forward: ?list<float>} the track at a frame: between two samples the position runs straight, the heading turns the short way and the forward axis is renormalised; outside them the nearest sample holds
     */
    private static function sample(array $samples, float $frame): array
    {
        $last = count($samples) - 1;

        if ($last === 0 || $frame <= $samples[0]['frame']) {
            return $samples[0];
        }

        if ($frame >= $samples[$last]['frame']) {
            return $samples[$last];
        }

        $at = 0;

        while ($at < $last - 1 && $samples[$at + 1]['frame'] <= $frame) {
            $at++;
        }

        $one = $samples[$at];
        $two = $samples[$at + 1];
        $w = ($frame - $one['frame']) / ($two['frame'] - $one['frame']);

        return [
            'position' => self::plus($one['position'], self::scale(self::minus($two['position'], $one['position']), $w)),
            'heading_deg' => $one['heading_deg'] === null || $two['heading_deg'] === null ? null : $one['heading_deg'] + self::wrap($two['heading_deg'] - $one['heading_deg']) * $w,
            'forward' => $one['forward'] === null || $two['forward'] === null ? null : self::unit(self::plus($one['forward'], self::scale(self::minus($two['forward'], $one['forward']), $w))),
        ];
    }

    /**
     * @param  list<array{frame: float, position: list<float>, heading_deg: ?float, forward: ?list<float>}>  $samples  a track, in the order of its frames
     * @param  int  $start  the first frame a segment shows
     * @param  int  $end  the frame the segment ends on, which it does not show: the next segment starts there, or the shot has ended
     * @return float how far the reference of the track travels over the frames the segment shows, measured frame by frame
     */
    private static function travel(array $samples, int $start, int $end): float
    {
        $travel = 0.0;
        $before = self::sample($samples, (float) $start)['position'];

        for ($frame = $start + 1; $frame < $end; $frame++) {
            $here = self::sample($samples, (float) $frame)['position'];
            $travel += self::length(self::minus($here, $before));
            $before = $here;
        }

        return $travel;
    }

    /** @return float where a time stands between a start and an end, from 0 to 1 */
    private static function progress(float $t, float $start, float $end): float
    {
        return $end <= $start ? ($t >= $start ? 1.0 : 0.0) : max(0.0, min(1.0, ($t - $start) / ($end - $start)));
    }

    /** @return float a progress as is for linear, eased in and out for smooth */
    private static function ease(float $u, string $easing): float
    {
        return $easing === 'linear' ? $u : $u * $u * (3 - 2 * $u);
    }

    /** @return list<float> the point of a quadratic Bézier curve at s */
    private static function bezier(array $p0, array $p1, array $p2, float $s): array
    {
        $a = (1 - $s) * (1 - $s);
        $b = 2 * (1 - $s) * $s;
        $c = $s * $s;

        return [$a * $p0[0] + $b * $p1[0] + $c * $p2[0], $a * $p0[1] + $b * $p1[1] + $c * $p2[1], $a * $p0[2] + $b * $p1[2] + $c * $p2[2]];
    }

    /** @return list<float> a vector turned about the vertical axis of the world by an angle that raises its azimuth */
    private static function turn(array $v, float $deg): array
    {
        $sin = sin(deg2rad($deg));
        $cos = cos(deg2rad($deg));

        return [$v[0] * $cos + $v[2] * $sin, $v[1], -$v[0] * $sin + $v[2] * $cos];
    }

    /** @return float an angle in degrees brought into (-180, 180] */
    private static function wrap(float $deg): float
    {
        $value = fmod($deg, 360.0);

        return $value > 180.0 ? $value - 360.0 : ($value <= -180.0 ? $value + 360.0 : $value);
    }

    /** @return float the angle between two unit vectors, in degrees */
    private static function angle(array $a, array $b): float
    {
        return rad2deg(atan2(self::length(self::cross($a, $b)), self::dot($a, $b)));
    }

    private static function vector(mixed $value): bool
    {
        return is_array($value) && count($value) === 3 && count(array_filter($value, [Moto3DCoordinates::class, 'finite'])) === 3;
    }

    private static function plus(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    private static function minus(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    private static function scale(array $a, float $k): array
    {
        return [$a[0] * $k, $a[1] * $k, $a[2] * $k];
    }

    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    private static function length(array $a): float
    {
        return sqrt($a[0] * $a[0] + $a[1] * $a[1] + $a[2] * $a[2]);
    }

    private static function unit(array $a): array
    {
        $length = self::length($a);

        return $length > 0.0 ? [$a[0] / $length, $a[1] / $length, $a[2] / $length] : [0.0, 0.0, 1.0];
    }
}
