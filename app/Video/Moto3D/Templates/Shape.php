<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

/**
 * Writes the generators of Moto3DModel@1.1.0 (public/assets/js/moto3d/generators.js, shapes.js): metres, frame of the part
 * or of the piece, +X the rider's left, +Y up, +Z the front. A profile is a list of [radius, height].
 */
final class Shape
{
    /** @var float the angle in degrees from which a corner of a profile is drawn as an edge instead of a curve */
    private const EDGE_DEG = 35.0;

    /** @return array{type: string, params: array<string, mixed>} a straight round bar */
    public static function rod(array $from, array $to, float $radius, int $sides = 20): array
    {
        return ['type' => 'tube', 'params' => ['path' => [$from, $to], 'radius_m' => $radius, 'radial_segments' => $sides, 'closed' => false]];
    }

    /**
     * @param  list<list<float>>  $path
     * @param  float  $bend  the length of each run given to the rounding of its corners
     * @return array{type: string, params: array<string, mixed>} a bent tube: straight runs with rounded corners, never outside the angle of a corner
     */
    public static function pipe(array $path, float $radius, float $bend = 0.05, int $sides = 18): array
    {
        $points = [];
        foreach ($path as $point) {
            if ($points === [] || Vec::distance($points[count($points) - 1], $point) > 0.0005) {
                $points[] = $point;
            }
        }

        return count($points) < 3
            ? self::rod($points[0], $points[1] ?? Vec::add($points[0], [0.0, 0.001, 0.0]), $radius, $sides)
            : ['type' => 'tube', 'params' => ['path' => $points, 'radius_m' => $radius, 'radial_segments' => $sides, 'closed' => false, 'bend_m' => $bend]];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $profile
     * @return array{type: string, params: array<string, mixed>} a turned body; a corner sharper than EDGE_DEG is an edge
     */
    public static function turned(array $profile, string $axis = 'y', int $segments = 48): array
    {
        return ['type' => 'lathe', 'params' => ['profile' => self::edged($profile), 'axis' => $axis, 'segments' => $segments]];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $profile  closed: its last point is its first
     * @param  array{0: float, 1: float}  $arc  degrees
     * @param  array{length_m: float, width: float}|null  $tip
     * @return array{type: string, params: array<string, mixed>} part of a turn of a profile
     */
    public static function arc(array $profile, string $axis, array $arc, int $segments = 48, ?array $tip = null): array
    {
        return ['type' => 'lathe', 'params' => ['profile' => self::edged($profile), 'axis' => $axis, 'segments' => $segments, 'arc_deg' => $arc] + ($tip === null ? [] : ['tip' => $tip])];
    }

    /** @return array{type: string, params: array<string, mixed>} a round wire bent into a circle about the axis, centred on the origin */
    public static function ring(float $radius, float $wire, string $axis = 'y', int $segments = 48, float $at = 0.0, int $sides = 8): array
    {
        $profile = [];
        for ($i = 0; $i <= $sides; $i++) {
            $turn = 2 * M_PI * $i / $sides;
            $profile[] = [$radius + $wire * cos($turn), $at + $wire * sin($turn)];
        }

        return ['type' => 'lathe', 'params' => ['profile' => $profile, 'axis' => $axis, 'segments' => $segments]];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $outline
     * @param  list<list<array{0: float, 1: float}>>  $holes
     * @return array{type: string, params: array<string, mixed>} a plate with a rounded edge: plane yz [y, z] thick along X, xy [x, y] along Z, xz [x, z] along Y
     */
    public static function plate(array $outline, float $depth, string $plane, float $bevel = 0.002, array $holes = [], int $steps = 2): array
    {
        return ['type' => 'extrude', 'params' => ['shape' => $outline, 'depth_m' => $depth, 'plane' => $plane, 'bevel_m' => $bevel, 'bevel_segments' => $steps] + ($holes === [] ? [] : ['holes' => $holes])];
    }

    /** @return array{type: string, params: array<string, mixed>} a block with rounded corners; $a and $b are the sides of the plane */
    public static function block(float $a, float $b, float $depth, string $plane, float $corner = 0.006, float $bevel = 0.003): array
    {
        return self::plate(self::rounded([[-$a / 2, -$b / 2], [$a / 2, -$b / 2], [$a / 2, $b / 2], [-$a / 2, $b / 2]], $corner), $depth, $plane, min($bevel, $depth * 0.4, $a * 0.2, $b * 0.2));
    }

    /**
     * @param  list<array<string, float>>  $rows
     * @param  array<string, mixed>  $options  along, around, round_m, band, cap_ends
     * @return array{type: string, params: array<string, mixed>}
     */
    public static function skin(array $rows, array $options = []): array
    {
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $kept = [];
        foreach ($rows as $row) {
            if ($kept === [] || $row['at'] - $kept[count($kept) - 1]['at'] > 0.0005) {
                $kept[] = $row;
            }
        }

        return ['type' => 'skin', 'params' => ['rows' => $kept] + $options];
    }

    /** @return array{type: string, params: array<string, mixed>} */
    public static function rotor(float $radius, float $inner, float $thickness, int $holes, int $rows, float $hole, string $axis = 'x'): array
    {
        return ['type' => 'rotor', 'params' => ['radius_m' => $radius, 'inner_m' => $inner, 'thickness_m' => $thickness, 'axis' => $axis, 'holes' => $holes, 'rows' => $rows, 'hole_m' => $hole]];
    }

    /** @return array{type: string, params: array<string, mixed>} */
    public static function coil(float $radius, float $wire, float $turns, float $length, string $axis = 'y'): array
    {
        return ['type' => 'coil', 'params' => ['radius_m' => $radius, 'wire_m' => $wire, 'turns' => $turns, 'length_m' => $length, 'axis' => $axis]];
    }

    /**
     * @param  array{position: list<float>, rotation_deg: list<float>, scale: list<float>}|null  $first  the pose of the first copy
     * @return array{type: string, params: array<string, mixed>}
     */
    public static function repeat(array $generator, int $count, string $axis, float $stepDeg, array $step = [0.0, 0.0, 0.0], ?array $first = null): array
    {
        return ['type' => 'repeat', 'params' => ['generator' => $generator] + ($first === null ? [] : ['transform' => $first]) + ['count' => $count, 'axis' => $axis, 'step_deg' => $stepDeg, 'step_m' => $step]];
    }

    /** @return array{type: string, params: array<string, mixed>} a hexagon bolt head standing on the plane across the axis, towards +axis (or -axis) */
    public static function bolt(float $radius, string $axis, int $way = 1): array
    {
        $height = $way * $radius * 0.8;

        return ['type' => 'lathe', 'params' => ['profile' => self::edged([[0.0, 0.0], [$radius, 0.0], [$radius, $height * 0.8], [$radius * 0.86, $height], [0.0, $height]]), 'axis' => $axis, 'segments' => 6]];
    }

    /** @return array{type: string, params: array<string, mixed>} bolts in a circle about the axis, the first at $from degrees */
    public static function boltCircle(int $count, float $circle, float $radius, string $axis, int $way = 1, float $at = 0.0, float $from = 0.0): array
    {
        $turn = deg2rad($from);
        [$a, $b] = [$circle * cos($turn), $circle * sin($turn)];
        $position = ['x' => [$at, $a, $b], 'y' => [$b, $at, $a], 'z' => [$a, $b, $at]][$axis];

        return self::repeat(self::bolt($radius, $axis, $way), $count, $axis, 360 / $count, [0.0, 0.0, 0.0], self::pose($position));
    }

    /** @return array{position: list<float>, rotation_deg: list<float>, scale: list<float>} */
    public static function pose(array $position, array $rotation = [0.0, 0.0, 0.0], array $scale = [1, 1, 1]): array
    {
        return ['position' => $position, 'rotation_deg' => $rotation, 'scale' => $scale];
    }

    /** @return list<float> the rotation that takes +Y onto a direction */
    public static function aim(array $direction): array
    {
        [$x, $y, $z] = Vec::unit($direction);

        return [rad2deg(atan2($z, $y)), 0.0, rad2deg(-asin(max(-1.0, min(1.0, $x))))];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $corners
     * @param  float|list<float>  $radius  of every corner, or of each
     * @return list<array{0: float, 1: float}> the polygon with its corners rounded; inside the first one where that one is convex
     */
    public static function rounded(array $corners, float|array $radius, int $steps = 5): array
    {
        $count = count($corners);
        $outline = [];
        foreach ($corners as $i => $corner) {
            [$before, $after] = [$corners[($i + $count - 1) % $count], $corners[($i + 1) % $count]];
            $size = is_array($radius) ? $radius[$i] : $radius;
            $towards = static function (array $other) use ($corner, $size): array {
                $length = hypot($other[0] - $corner[0], $other[1] - $corner[1]);
                $share = $length > 0 ? min($size, $length * 0.48) / $length : 0.0;

                return [$corner[0] + ($other[0] - $corner[0]) * $share, $corner[1] + ($other[1] - $corner[1]) * $share];
            };
            if ($size <= 0) {
                $outline[] = $corner;

                continue;
            }
            [$enter, $leave] = [$towards($before), $towards($after)];
            for ($k = 0; $k <= $steps; $k++) {
                $t = $k / $steps;
                $outline[] = [(1 - $t) ** 2 * $enter[0] + 2 * $t * (1 - $t) * $corner[0] + $t * $t * $leave[0], (1 - $t) ** 2 * $enter[1] + 2 * $t * (1 - $t) * $corner[1] + $t * $t * $leave[1]];
            }
        }

        return $outline;
    }

    /**
     * A smooth value between the rows of a table that passes none of them by (Fritsch and Carlson).
     *
     * @param  list<list<float>>  $table  rows that start with their place, in order
     */
    public static function between(array $table, float $at, int $column): float
    {
        $last = count($table) - 1;
        for ($i = 0; $i < $last - 1 && $at > $table[$i + 1][0]; $i++);
        $gap = static fn (int $k): float => max(1e-9, $table[$k + 1][0] - $table[$k][0]);
        $rise = static fn (int $k): float => ($table[$k + 1][$column] - $table[$k][$column]) / $gap($k);
        $slope = static function (int $k) use ($last, $gap, $rise): float {
            if ($k === 0 || $k === $last) {
                return $rise($k === 0 ? 0 : $last - 1);
            }
            if ($rise($k - 1) * $rise($k) <= 0) {
                return 0.0;
            }
            [$a, $b] = [2 * $gap($k) + $gap($k - 1), $gap($k) + 2 * $gap($k - 1)];

            return ($a + $b) / ($a / $rise($k - 1) + $b / $rise($k));
        };
        $h = $gap($i);
        $t = max(0.0, min(1.0, ($at - $table[$i][0]) / $h));

        return (2 * $t ** 3 - 3 * $t ** 2 + 1) * $table[$i][$column] + ($t ** 3 - 2 * $t ** 2 + $t) * $h * $slope($i)
            + (3 * $t ** 2 - 2 * $t ** 3) * $table[$i + 1][$column] + ($t ** 3 - $t ** 2) * $h * $slope($i + 1);
    }

    /** @return list<array{0: float, 1: float}> the outline around two circles given as [u, v, radius] */
    public static function hull(array $a, array $b, int $steps = 20): array
    {
        $apart = hypot($b[0] - $a[0], $b[1] - $a[1]);
        if ($apart <= abs($a[2] - $b[2]) + 1e-6) {
            return self::circle(...($a[2] >= $b[2] ? $a : $b), steps: $steps * 2);
        }
        $line = atan2($b[1] - $a[1], $b[0] - $a[0]);
        $open = acos(max(-1.0, min(1.0, ($a[2] - $b[2]) / $apart)));
        $outline = [];
        for ($k = 0; $k <= $steps; $k++) {
            $turn = $line + $open + (2 * M_PI - 2 * $open) * $k / $steps;
            $outline[] = [$a[0] + $a[2] * cos($turn), $a[1] + $a[2] * sin($turn)];
        }
        for ($k = 0; $k <= $steps; $k++) {
            $turn = $line - $open + 2 * $open * $k / $steps;
            $outline[] = [$b[0] + $b[2] * cos($turn), $b[1] + $b[2] * sin($turn)];
        }

        return $outline;
    }

    /** @return list<array{0: float, 1: float}> */
    public static function circle(float $u, float $v, float $radius, int $steps = 40): array
    {
        return array_map(static fn (int $k): array => [$u + $radius * cos(2 * M_PI * $k / $steps), $v + $radius * sin(2 * M_PI * $k / $steps)], range(0, $steps - 1));
    }

    /**
     * @param  list<array{0: float, 1: float}>  $profile
     * @return list<array{0: float, 1: float}> the profile with every corner sharper than EDGE_DEG given twice: the renderer then shades the two sides apart
     */
    private static function edged(array $profile): array
    {
        $profile = array_values(array_filter($profile, static fn (array $point, int $i): bool => $i === 0 || hypot($point[0] - $profile[$i - 1][0], $point[1] - $profile[$i - 1][1]) > 1e-6, ARRAY_FILTER_USE_BOTH));
        $points = [];
        $last = count($profile) - 1;
        foreach ($profile as $i => $point) {
            $point = [max(0.0, $point[0]), $point[1]];
            $points[] = $point;
            if ($i === 0 || $i === $last || $point[0] <= 0.0) {
                continue;
            }
            $in = atan2($point[1] - $profile[$i - 1][1], $point[0] - $profile[$i - 1][0]);
            $out = atan2($profile[$i + 1][1] - $point[1], $profile[$i + 1][0] - $point[0]);
            if (abs(rad2deg(atan2(sin($out - $in), cos($out - $in)))) > self::EDGE_DEG) {
                $points[] = $point;
            }
        }

        return $points;
    }
}
