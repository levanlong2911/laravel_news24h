<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

/** Points and directions as lists of three numbers. */
final class Vec
{
    /** @return list<float> */
    public static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    /** @return list<float> $a minus $b */
    public static function less(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    /** @return list<float> */
    public static function times(array $a, float $by): array
    {
        return [$a[0] * $by, $a[1] * $by, $a[2] * $by];
    }

    /** @return list<float> the point at a share of the way from $a to $b */
    public static function mix(array $a, array $b, float $t): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t];
    }

    public static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    public static function length(array $a): float
    {
        return sqrt(self::dot($a, $a));
    }

    public static function distance(array $a, array $b): float
    {
        return self::length(self::less($a, $b));
    }

    /** @return list<float> a direction of length 1; up when the vector has none */
    public static function unit(array $a): array
    {
        $length = self::length($a);

        return $length > 1e-12 ? self::times($a, 1 / $length) : [0.0, 1.0, 0.0];
    }

    /** @return list<float> the point of the segment nearest to the point */
    public static function nearest(array $point, array $from, array $to): array
    {
        $line = self::less($to, $from);
        $length = self::dot($line, $line);

        return self::mix($from, $to, $length > 0 ? max(0.0, min(1.0, self::dot(self::less($point, $from), $line) / $length)) : 0.0);
    }
}
