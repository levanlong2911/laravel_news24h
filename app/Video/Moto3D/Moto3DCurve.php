<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The path of the vehicle as the runtime reads it: an open centripetal Catmull-Rom curve through the points of the plan
 * (the polynomial of THREE.CatmullRomCurve3 with curveType "centripetal"), its length from the same number of equal
 * steps of the curve parameter the runtime sums, and the distance a list of speed keys covers. Same arithmetic as
 * public/assets/js/moto3d (timeline-evaluator.js, mechanical-rig.js); tests/Fixtures/moto3d/curves.json holds the
 * vectors both sides are tested against.
 */
final class Moto3DCurve
{
    /** @var int the steps of the curve parameter the length is summed over */
    public const DIVISIONS = 200;

    /** @var float below it two points count as one and the spacing of the segment is taken as 1 */
    private const REPEATED = 1e-4;

    /**
     * @param  list<array{0: float|int, 1: float|int, 2: float|int}>  $points  at least two
     * @param  float  $t  the curve parameter, 0 at the first point and 1 at the last
     * @return array{0: float, 1: float, 2: float}
     */
    public static function point(array $points, float $t): array
    {
        $count = count($points);
        $p = ($count - 1) * $t;
        $index = (int) floor($p);
        $weight = $p - $index;

        if ($weight == 0.0 && $index === $count - 1) {
            $index = $count - 2;
            $weight = 1.0;
        }

        $p1 = $points[$index];
        $p2 = $points[$index + 1];
        $p0 = $index > 0 ? $points[$index - 1] : self::beyond($points[0], $points[1]);
        $p3 = $index + 2 < $count ? $points[$index + 2] : self::beyond($points[$count - 1], $points[$count - 2]);
        $dt1 = self::spacing($p1, $p2);
        $dt1 = $dt1 < self::REPEATED ? 1.0 : $dt1;
        $dt0 = self::spacing($p0, $p1);
        $dt0 = $dt0 < self::REPEATED ? $dt1 : $dt0;
        $dt2 = self::spacing($p2, $p3);
        $dt2 = $dt2 < self::REPEATED ? $dt1 : $dt2;
        $point = [];

        for ($axis = 0; $axis < 3; $axis++) {
            [$x0, $x1, $x2, $x3] = [(float) $p0[$axis], (float) $p1[$axis], (float) $p2[$axis], (float) $p3[$axis]];
            $t1 = (($x1 - $x0) / $dt0 - ($x2 - $x0) / ($dt0 + $dt1) + ($x2 - $x1) / $dt1) * $dt1;
            $t2 = (($x2 - $x1) / $dt1 - ($x3 - $x1) / ($dt1 + $dt2) + ($x3 - $x2) / $dt2) * $dt1;
            $c2 = -3 * $x1 + 3 * $x2 - 2 * $t1 - $t2;
            $c3 = 2 * $x1 - 2 * $x2 + $t1 + $t2;
            $point[] = $x1 + $t1 * $weight + $c2 * $weight ** 2 + $c3 * $weight ** 3;
        }

        return $point;
    }

    /**
     * @param  list<array{0: float|int, 1: float|int, 2: float|int}>  $points
     * @return float the length of the curve in metres: the sum of the chords between DIVISIONS equal steps of its parameter; 0 for fewer than two points
     */
    public static function length(array $points, int $divisions = self::DIVISIONS): float
    {
        if (count($points) < 2) {
            return 0.0;
        }

        $sum = 0.0;
        $last = self::point($points, 0.0);

        for ($step = 1; $step <= $divisions; $step++) {
            $current = self::point($points, $step / $divisions);
            $sum += sqrt(($current[0] - $last[0]) ** 2 + ($current[1] - $last[1]) ** 2 + ($current[2] - $last[2]) ** 2);
            $last = $current;
        }

        return $sum;
    }

    /**
     * @param  list<array{t_ms: int|float, mps: int|float}>  $keys  in time order
     * @return float the speed in metres per second at a time: linear between two keys, the first value before the first key, the last after the last, 0 without keys
     */
    public static function speedAt(array $keys, float $ms): float
    {
        if ($keys === []) {
            return 0.0;
        }

        if ($ms <= $keys[0]['t_ms']) {
            return (float) $keys[0]['mps'];
        }

        for ($i = 0; $i < count($keys) - 1; $i++) {
            [$a, $b] = [$keys[$i], $keys[$i + 1]];

            if ($ms <= $b['t_ms']) {
                return $b['t_ms'] <= $a['t_ms'] ? (float) $b['mps'] : $a['mps'] + ($b['mps'] - $a['mps']) * ($ms - $a['t_ms']) / ($b['t_ms'] - $a['t_ms']);
            }
        }

        return (float) $keys[count($keys) - 1]['mps'];
    }

    /**
     * @param  list<array{t_ms: int|float, mps: int|float}>  $keys  in time order
     * @return float the metres covered from 0 to a time: the exact integral of the piecewise-linear speed
     */
    public static function distance(array $keys, float $ms): float
    {
        if ($keys === [] || $ms <= 0) {
            return 0.0;
        }

        $points = [[0.0, self::speedAt($keys, 0.0)]];

        foreach ($keys as $key) {
            if ($key['t_ms'] > 0 && $key['t_ms'] < $ms) {
                $points[] = [(float) $key['t_ms'], (float) $key['mps']];
            }
        }

        $points[] = [$ms, self::speedAt($keys, $ms)];
        $metres = 0.0;

        for ($i = 0; $i < count($points) - 1; $i++) {
            $metres += ($points[$i][1] + $points[$i + 1][1]) / 2 * ($points[$i + 1][0] - $points[$i][0]) / 1000;
        }

        return $metres;
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $end
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $inner
     * @return array{0: float, 1: float, 2: float} the point one segment beyond an end of the curve, on the line of its last segment
     */
    private static function beyond(array $end, array $inner): array
    {
        return [2 * $end[0] - $inner[0], 2 * $end[1] - $inner[1], 2 * $end[2] - $inner[2]];
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $a
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $b
     * @return float the centripetal spacing of two points: the square root of their distance
     */
    private static function spacing(array $a, array $b): float
    {
        return (($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2) ** 0.25;
    }
}
