<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;

/**
 * One background camera of a moto-locations-v7 place: where it stands and looks in world metres, the frame it fills and
 * the delivery crop inside it, what falls in either, and the words that say so. The numbers of the framing are the only
 * source of the viewpoint: the image prompt, the 3D preview and the checks all read them here, so none of them can tell
 * another camera. World: X = x_m, Y = height, Z = -y_m (Moto3DCoordinates). A bearing is a compass angle, 0 north and
 * 90 east; a pitch is positive looking up.
 */
final class MotoEnvironmentView
{
    /** @var int the rays across and down the plate surfaces() and coverage() read the frame with */
    private const RAYS = [32, 18];

    /** @var int the points along one side of a box shareOf() reads it with */
    private const SAMPLES = 7;

    /** @var float the height in mm of the full-frame sensor an angle of view is told as a lens of */
    private const SENSOR_MM = 24.0;

    /**
     * @param  array<string, mixed>  $framing  the framing of a background, as MotoLocationPlanner::layoutData() reads it
     * @param  array{plate: string, delivery: string}  $frame  the aspect ratio of the plate and of the centred crop that is delivered
     * @return array{position: list<float>, target: list<float>, forward: list<float>, right: list<float>, up: list<float>, distance_m: float, bearing_deg: float, pitch_deg: float, vfov_deg: float, half: array{0: float, 1: float}, crop_half: array{0: float, 1: float}, crop: array{x: float, y: float, width: float, height: float}} half and crop_half are the half width and half height of the plate and of the crop at a distance of one metre, crop the rectangle of the delivery in the plate, each side 0–1 from the top left
     *
     * @throws InvalidArgumentException when the camera stands on its target or its angle of view is not between 0 and 180 degrees
     */
    public static function camera(array $framing, array $frame): array
    {
        $position = self::world($framing['camera_m']);
        $target = self::world($framing['target_m']);
        $forward = self::minus($target, $position);
        $distance = self::length($forward);
        $vfov = (float) $framing['vfov_deg'];

        if ($distance < 0.01) {
            throw new InvalidArgumentException('điểm nhìn trùng điểm đặt máy');
        }

        if (! ($vfov > 0.0 && $vfov < 180.0)) {
            throw new InvalidArgumentException('góc mở '.self::number($vfov).'° không nằm giữa 0 và 180');
        }

        $forward = self::scale($forward, 1 / $distance);
        $flat = hypot($forward[0], $forward[2]);
        // Straight up or down there is no side to keep level: the top of the frame is north.
        $right = $flat < 0.001 ? [1.0, 0.0, 0.0] : [-$forward[2] / $flat, 0.0, $forward[0] / $flat];
        $halfHeight = tan(deg2rad($vfov / 2));
        $plate = self::ratio($frame['plate']);
        $delivery = self::ratio($frame['delivery']);
        $half = [$halfHeight * $plate, $halfHeight];
        $cropHalf = $delivery <= $plate ? [$halfHeight * $delivery, $halfHeight] : [$half[0], $half[0] / $delivery];
        $width = $cropHalf[0] / $half[0];
        $height = $cropHalf[1] / $half[1];

        return [
            'position' => $position,
            'target' => $target,
            'forward' => $forward,
            'right' => $right,
            'up' => self::cross($right, $forward),
            'distance_m' => $distance,
            'bearing_deg' => Moto3DCoordinates::normalizeDeg(rad2deg(atan2($forward[0], -$forward[2]))),
            'pitch_deg' => rad2deg(asin(max(-1.0, min(1.0, $forward[1])))),
            'vfov_deg' => $vfov,
            'half' => $half,
            'crop_half' => $cropHalf,
            'crop' => ['x' => (1 - $width) / 2, 'y' => (1 - $height) / 2, 'width' => $width, 'height' => $height],
        ];
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  list<float>  $point  world metres
     * @return ?array{0: float, 1: float, 2: float} where the point falls in the plate, -1 to 1 from left to right and from bottom to top, and its depth in metres; null behind the camera
     */
    public static function project(array $camera, array $point): ?array
    {
        $from = self::minus($point, $camera['position']);
        $depth = self::dot($from, $camera['forward']);

        if ($depth < 0.05) {
            return null;
        }

        return [self::dot($from, $camera['right']) / $depth / $camera['half'][0], self::dot($from, $camera['up']) / $depth / $camera['half'][1], $depth];
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  array{min: list<float>, max: list<float>}  $box  world metres
     * @return array{plate: float, crop: float} the share of the box, read at points spread through it, that falls in the plate and in the delivery crop; what stands before it is not asked (coverage())
     */
    public static function shareOf(array $camera, array $box): array
    {
        $axes = array_map(static function (int $axis) use ($box): array {
            $size = $box['max'][$axis] - $box['min'][$axis];

            return $size < 0.02
                ? [($box['min'][$axis] + $box['max'][$axis]) / 2]
                : array_map(static fn (int $step): float => $box['min'][$axis] + $size * $step / (self::SAMPLES - 1), range(0, self::SAMPLES - 1));
        }, [0, 1, 2]);
        [$total, $plate, $crop] = [0, 0, 0];

        foreach ($axes[0] as $x) {
            foreach ($axes[1] as $y) {
                foreach ($axes[2] as $z) {
                    $total++;
                    $at = self::project($camera, [$x, $y, $z]);

                    if ($at === null || abs($at[0]) > 1.0001 || abs($at[1]) > 1.0001) {
                        continue;
                    }

                    $plate++;
                    $crop += abs($at[0]) <= $camera['crop']['width'] + 0.0001 && abs($at[1]) <= $camera['crop']['height'] + 0.0001 ? 1 : 0;
                }
            }
        }

        // PHP divides two whole numbers to a whole number, and 0 is not 0.0 to a reader that asks for nothing at all.
        return ['plate' => (float) ($plate / $total), 'crop' => (float) ($crop / $total)];
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  array<string, mixed>  $place  a location as MotoLocationPlanner::layoutData() reads it
     * @param  array<string, array{min: list<float>, max: list<float>, sheet?: array{support_id: string, corners: list<list<float>>}}>  $boxes  the things that stand in it by their id, world metres; none reads the bare surfaces. sheet: a thin thing on a sloped top, by that top and its own corners
     * @return array<string, array{plate: float, crop: float, x: float, y: float, depth_m: float}> by what a ray through the frame meets first — an id of $boxes, a TR id of the terrain, floor, ceiling, wall_north, wall_south, wall_east, wall_west or sky — its share of the plate and of the delivery crop, the middle of it in the plate (-1 to 1) and its mean distance. A thing is read as its box, so a table hides what stands behind its legs; a sheet is read as its own face, which the top it lies on hides from below and never from above
     */
    public static function coverage(array $camera, array $place, array $boxes = []): array
    {
        [$across, $down] = self::RAYS;
        $solids = $boxes;

        foreach ((array) ($place['terrain'] ?? []) as $strip) {
            if ($strip['height_m'] > 0) {
                $solids[$strip['id']] = self::boxOf($strip['footprint'], 0.0, (float) $strip['height_m']);
            }
        }

        $sheets = array_filter($solids, static fn (array $box): bool => isset($box['sheet']));
        $solids = array_diff_key($solids, $sheets);
        $faces = array_map(static fn (array $box): array => self::face($camera['position'], $box['sheet']['corners']) + ['on' => $box['sheet']['support_id'], 'others' => array_diff_key($solids, [$box['sheet']['support_id'] => true])], $sheets);
        $seen = [];
        $crop = 0;

        for ($row = 0; $row < $down; $row++) {
            $ny = 1 - (2 * $row + 1) / $down;

            for ($column = 0; $column < $across; $column++) {
                $nx = (2 * $column + 1) / $across - 1;
                $ray = self::plus($camera['forward'], self::plus(self::scale($camera['right'], $nx * $camera['half'][0]), self::scale($camera['up'], $ny * $camera['half'][1])));
                [$id, $distance] = self::surfaceOf($camera['position'], $ray, $place);

                foreach ($solids as $solid => $box) {
                    $met = self::meets($camera['position'], $ray, $box);

                    if ($met !== null && $met < $distance) {
                        [$id, $distance] = [(string) $solid, $met];
                    }
                }

                foreach ($faces as $sheet => $face) {
                    $met = self::meetsFace($camera['position'], $ray, $face);

                    if ($met !== null && ($met < $distance || ($id === $face['on'] && self::reaches($camera['position'], $ray, $met, $face['others'])))) {
                        [$id, $distance] = [(string) $sheet, $met];
                    }
                }

                $inCrop = abs($nx) <= $camera['crop']['width'] && abs($ny) <= $camera['crop']['height'];
                $crop += $inCrop ? 1 : 0;
                $seen[$id] ??= ['plate' => 0, 'crop' => 0, 'x' => 0.0, 'y' => 0.0, 'depth_m' => 0.0];
                $seen[$id]['plate']++;
                $seen[$id]['crop'] += $inCrop ? 1 : 0;
                $seen[$id]['x'] += $nx;
                $seen[$id]['y'] += $ny;
                $seen[$id]['depth_m'] += is_finite($distance) ? $distance : 0.0;
            }
        }

        return array_map(static fn (array $hit): array => [
            'plate' => $hit['plate'] / ($across * $down),
            'crop' => $crop === 0 ? 0.0 : $hit['crop'] / $crop,
            'x' => $hit['x'] / $hit['plate'],
            'y' => $hit['y'] / $hit['plate'],
            'depth_m' => $hit['depth_m'] / $hit['plate'],
        ], $seen);
    }

    /** @return bool whether the horizon line crosses the delivery crop of the camera at its middle */
    public static function horizonInFrame(array $camera): bool
    {
        return abs($camera['pitch_deg']) < rad2deg(atan($camera['crop_half'][1]));
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  string  $ground  what the camera stands on: floor or ground
     * @return string the viewpoint in words
     */
    public static function words(array $camera, string $ground): string
    {
        $pitch = (int) round($camera['pitch_deg']);
        $tilt = match (true) {
            $pitch <= -70 => 'looking almost straight down',
            $pitch <= -30 => 'looking steeply down at '.abs($pitch).' degrees',
            $pitch <= -5 => 'looking down at '.abs($pitch).' degrees',
            $pitch < 5 => 'looking level',
            default => "looking up at {$pitch} degrees",
        };
        $lens = (int) round(self::SENSOR_MM / (2 * tan(deg2rad($camera['vfov_deg'] / 2))));

        return 'Camera '.self::number($camera['position'][1])." m above the {$ground}, ".self::number($camera['distance_m'])." m from the middle of the frame, {$tilt}, with the angle of view of a {$lens} mm lens on a full-frame camera";
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  list<float>  $point  world metres
     * @return ?string the side of the frame and the depth a point stands at, null outside the plate
     */
    public static function placed(array $camera, array $point): ?string
    {
        $at = self::project($camera, $point);

        if ($at === null || abs($at[0]) > 1 || abs($at[1]) > 1) {
            return null;
        }

        return self::side($at[0]).', '.self::depth($camera, $at[2]);
    }

    /** @return string the side of the frame, from -1 at the left edge to 1 at the right one */
    public static function side(float $x): string
    {
        return match (true) {
            $x < -0.33 => 'at the left of the frame',
            $x > 0.33 => 'at the right of the frame',
            default => 'at the centre of the frame',
        };
    }

    /** @return string how far a depth in metres is, told against the distance of the middle of the frame */
    public static function depth(array $camera, float $depth): string
    {
        return match (true) {
            $depth < $camera['distance_m'] * 0.6 => 'in the foreground',
            $depth > $camera['distance_m'] * 1.5 => 'in the background',
            default => 'in the middle ground',
        };
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  list<float>  $toward  a world direction from the scene to a source of light
     * @return string the side that light comes from as the frame shows it; a camera that turns changes the words, never the source
     */
    public static function lightFrom(array $camera, array $toward): string
    {
        $flat = hypot($toward[0], $toward[2]);

        if ($flat < 0.2 * max(self::length($toward), 0.0001)) {
            return 'from above';
        }

        $bearing = rad2deg(atan2($toward[0], -$toward[2]));
        $turn = fmod($bearing - $camera['bearing_deg'] + 540.0, 360.0) - 180.0;
        $side = $turn < 0 ? 'left' : 'right';

        return match (true) {
            abs($turn) <= 25 => 'from behind the scene, toward the camera',
            abs($turn) <= 70 => "from behind the scene on the {$side}",
            abs($turn) <= 110 => "from the {$side} of the frame",
            abs($turn) <= 155 => "from the camera side on the {$side}",
            default => 'from behind the camera',
        };
    }

    /**
     * @param  array<string, mixed>  $camera  camera()
     * @param  string  $runs  east-west or north-south
     * @return string how a strip that runs that way crosses the frame
     */
    public static function crossing(array $camera, string $runs): string
    {
        $axis = $runs === 'east-west' ? 90.0 : 0.0;
        $turn = fmod(abs($camera['bearing_deg'] - $axis), 180.0);
        $turn = min($turn, 180.0 - $turn);

        return match (true) {
            $turn < 20 => 'running away from the camera',
            $turn < 65 => 'running diagonally across the frame',
            default => 'crossing the frame from side to side',
        };
    }

    /** @return list<float> the unit vector from the ground to the sun: azimuth 0 north increasing to the east, elevation above the horizon */
    public static function sun(float $azimuthDeg, float $elevationDeg): array
    {
        $flat = cos(deg2rad($elevationDeg));

        return [sin(deg2rad($azimuthDeg)) * $flat, sin(deg2rad($elevationDeg)), -cos(deg2rad($azimuthDeg)) * $flat];
    }

    /** @param  array{x_m: int|float, y_m: int|float, h_m: int|float}  $point  @return list<float> the world metres of a point of the floor plan */
    public static function world(array $point): array
    {
        return [(float) $point['x_m'], (float) $point['h_m'], -(float) $point['y_m'] + 0.0];
    }

    /**
     * @param  array{x_m: int|float, y_m: int|float, size_x_m: int|float, size_y_m: int|float}  $footprint
     * @return array{min: list<float>, max: list<float>} the world box that stands on the footprint from one height to another
     */
    public static function boxOf(array $footprint, float $from, float $to): array
    {
        return [
            'min' => [(float) $footprint['x_m'], $from, -((float) $footprint['y_m'] + (float) $footprint['size_y_m'])],
            'max' => [(float) $footprint['x_m'] + (float) $footprint['size_x_m'], $to, -(float) $footprint['y_m'] + 0.0],
        ];
    }

    /** @return string a measure as it is read: two decimals at most, no trailing zero */
    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** @return float the width of an aspect ratio written W:H over its height */
    public static function ratio(string $ratio): float
    {
        if (preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/', $ratio, $found) !== 1) {
            throw new InvalidArgumentException("tỷ lệ khung \"{$ratio}\" không đọc được, cần dạng 16:9");
        }

        return (int) $found[1] / (int) $found[2];
    }

    /**
     * @param  list<float>  $from
     * @param  list<float>  $ray
     * @param  array<string, mixed>  $place
     * @return array{0: string, 1: float} the bare surface a ray meets and how far: the walls, floor and ceiling of a room from inside it, the flat strip of ground or the sky anywhere else
     */
    private static function surfaceOf(array $from, array $ray, array $place): array
    {
        $height = $place['dimensions']['height_m']['value'] ?? null;

        if ($place['setting'] === 'interior' && $height !== null) {
            $faces = [
                [$ray[0] < 0 ? 'wall_west' : 'wall_east', $ray[0], ($ray[0] < 0 ? 0.0 : $place['dimensions']['length_m']['value']) - $from[0]],
                [$ray[1] < 0 ? 'floor' : 'ceiling', $ray[1], ($ray[1] < 0 ? 0.0 : $height) - $from[1]],
                [$ray[2] < 0 ? 'wall_north' : 'wall_south', $ray[2], ($ray[2] < 0 ? -$place['dimensions']['width_m']['value'] : 0.0) - $from[2]],
            ];
            $near = ['sky', INF];

            foreach ($faces as [$name, $slope, $gap]) {
                $distance = abs($slope) < 1e-9 ? INF : max($gap / $slope, 0.0);

                if ($distance < $near[1]) {
                    $near = [$name, $distance];
                }
            }

            return $near;
        }

        if ($ray[1] >= -1e-6) {
            return ['sky', INF];
        }

        $distance = -$from[1] / $ray[1];
        $x = $from[0] + $ray[0] * $distance;
        $y = -($from[2] + $ray[2] * $distance);

        foreach (array_reverse((array) ($place['terrain'] ?? [])) as $strip) {
            $print = $strip['footprint'];

            if ($x >= $print['x_m'] && $x <= $print['x_m'] + $print['size_x_m'] && $y >= $print['y_m'] && $y <= $print['y_m'] + $print['size_y_m']) {
                return [(string) $strip['id'], $distance];
            }
        }

        return ['floor', $distance];
    }

    /**
     * @param  list<float>  $from
     * @param  list<float>  $ray
     * @param  array{min: list<float>, max: list<float>}  $box
     * @return ?float how far along the ray the box is first met, null when it is not or the ray starts inside it
     */
    private static function meets(array $from, array $ray, array $box): ?float
    {
        [$in, $out] = [-INF, INF];

        foreach ([0, 1, 2] as $axis) {
            if (abs($ray[$axis]) < 1e-9) {
                if ($from[$axis] < $box['min'][$axis] || $from[$axis] > $box['max'][$axis]) {
                    return null;
                }

                continue;
            }

            $a = ($box['min'][$axis] - $from[$axis]) / $ray[$axis];
            $b = ($box['max'][$axis] - $from[$axis]) / $ray[$axis];
            $in = max($in, min($a, $b));
            $out = min($out, max($a, $b));
        }

        return $in > 0 && $in <= $out ? $in : null;
    }

    /**
     * @param  list<float>  $from
     * @param  list<list<float>>  $corners  of a flat face, seen from above in turn: from the first, the second lies along its width and the last down its slope
     * @return array{corner: list<float>, width: list<float>, depth: list<float>, up: list<float>, off: float} what meetsFace() reads of it for every ray of one camera; off is below 0 when the camera is above the face
     */
    private static function face(array $from, array $corners): array
    {
        [$width, $depth] = [self::minus($corners[1], $corners[0]), self::minus($corners[3], $corners[0])];
        $up = self::cross($depth, $width);

        return ['corner' => $corners[0], 'width' => $width, 'depth' => $depth, 'up' => $up, 'off' => self::dot(self::minus($corners[0], $from), $up)];
    }

    /**
     * @param  list<float>  $from
     * @param  list<float>  $ray
     * @param  array<string, mixed>  $face  face() of the same camera
     * @return ?float how far along the ray the face is met from above, null when it is not
     */
    private static function meetsFace(array $from, array $ray, array $face): ?float
    {
        $fall = self::dot($ray, $face['up']);

        if ($fall >= 0 || $face['off'] >= 0) {
            return null;
        }

        $distance = $face['off'] / $fall;
        $at = self::minus(self::plus($from, self::scale($ray, $distance)), $face['corner']);
        [$along, $down] = [self::dot($at, $face['width']), self::dot($at, $face['depth'])];

        return $along >= 0 && $along <= self::dot($face['width'], $face['width']) && $down >= 0 && $down <= self::dot($face['depth'], $face['depth']) ? $distance : null;
    }

    /** @param list<float> $from @param list<float> $ray @param array<string, array{min: list<float>, max: list<float>}> $boxes @return bool whether none of the boxes is met before that distance */
    private static function reaches(array $from, array $ray, float $distance, array $boxes): bool
    {
        foreach ($boxes as $box) {
            if ((self::meets($from, $ray, $box) ?? INF) < $distance) {
                return false;
            }
        }

        return true;
    }

    /** @param list<float> $a @param list<float> $b @return list<float> */
    private static function minus(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    /** @param list<float> $a @param list<float> $b @return list<float> */
    private static function plus(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    /** @param list<float> $a @return list<float> */
    private static function scale(array $a, float $by): array
    {
        return [$a[0] * $by, $a[1] * $by, $a[2] * $by];
    }

    /** @param list<float> $a @param list<float> $b */
    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    /** @param list<float> $a @param list<float> $b @return list<float> */
    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    /** @param list<float> $a */
    private static function length(array $a): float
    {
        return sqrt(self::dot($a, $a));
    }
}
