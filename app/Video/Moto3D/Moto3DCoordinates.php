<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;

/**
 * Design millimetre space to Three.js vehicle space (format `design-mm-v1`), the same arithmetic as
 * public/assets/js/moto3d/coordinates.js, both held to tests/Fixtures/moto3d/coordinates.json.
 * Design: x = mm rearward from the front axle centre, y = mm from the centreline (+ rider's left), z = mm above the ground.
 * Three.js: metres, +Y up, +Z vehicle front, +X rider's left: X = y / 1000, Y = z / 1000, Z = (x_anchor_mm - x) / 1000.
 * The map is a reflection (determinant -1), so a polygon converted point by point reverses its winding.
 * Azimuth in degrees, counter-clockwise seen from above: 0 front = +Z, 90 rider's left = +X, 180 rear = -Z, 270 rider's right = -X.
 * A location floor plan (x_m east, y_m north, metres) maps to world X = x_m, Y = height, Z = -y_m, which keeps the plan unmirrored.
 */
final class Moto3DCoordinates
{
    /** @var string the conversion a manifest names in coordinate.source */
    public const SOURCE = 'design-mm-v1';

    /** @var string the conversion of a location floor plan to world metres */
    public const LOCATION_SOURCE = 'location-floor-v1';

    /** @var array{units: string, up: string, forward: string, left: string, source: string} */
    public const FRAME = ['units' => 'm', 'up' => '+Y', 'forward' => '+Z', 'left' => '+X', 'source' => self::SOURCE];

    /**
     * @param  list<?array<string, mixed>>  $extents  design extents in millimetres
     * @return float (min(x_from) + max(x_to)) / 2 over the extents that give both numbers
     *
     * @throws InvalidArgumentException when no extent gives x_from and x_to
     */
    public static function xAnchorMm(array $extents): float
    {
        $min = INF;
        $max = -INF;
        $found = false;

        foreach ($extents as $extent) {
            if (! is_array($extent) || ! self::finite($extent['x_from'] ?? null) || ! self::finite($extent['x_to'] ?? null)) {
                continue;
            }

            $found = true;
            $min = min($min, (float) $extent['x_from']);
            $max = max($max, (float) $extent['x_to']);
        }

        if (! $found) {
            throw new InvalidArgumentException('x_anchor_mm needs at least one extent with x_from and x_to');
        }

        return ($min + $max) / 2;
    }

    /**
     * @param  list<array<string, mixed>>  $parts  design parts
     * @return float xAnchorMm() over the parts present in the default configuration: present is not false and an extent is given
     */
    public static function xAnchorFromParts(array $parts): float
    {
        return self::xAnchorMm(array_values(array_map(
            static fn (array $part): array => (array) $part['extent'],
            array_filter($parts, static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? true) !== false && is_array($part['extent'] ?? null)),
        )));
    }

    /** @return array{0: float, 1: float, 2: float} [X, Y, Z] in metres */
    public static function designMmToThree(float $x, float $y, float $z, float $anchorMm): array
    {
        return [$y / 1000, $z / 1000, ($anchorMm - $x) / 1000];
    }

    /**
     * @param  array<string, mixed>  $point  a design point {x, y, z} in millimetres
     * @param  'error'|'centerline'|float|int  $missingY  what a point without y means: an error, the centreline because the data or a symmetry rule says so, or the mirrored value the caller gives
     * @return array{0: float, 1: float, 2: float}
     *
     * @throws Moto3DMissingCoordinate when x or z is missing, or y is missing and nothing says where it lies
     */
    public static function designToThree(array $point, float $anchorMm, string|float|int $missingY = 'error', ?string $label = null): array
    {
        if (! self::finite($point['x'] ?? null)) {
            throw new Moto3DMissingCoordinate('x', $label);
        }

        if (! self::finite($point['z'] ?? null)) {
            throw new Moto3DMissingCoordinate('z', $label);
        }

        $y = $point['y'] ?? null;

        if (! self::finite($y)) {
            $y = match (true) {
                $missingY === 'centerline' => 0.0,
                is_int($missingY) || is_float($missingY) => (float) $missingY,
                default => throw new Moto3DMissingCoordinate('y', $label),
            };
        }

        return self::designMmToThree((float) $point['x'], (float) $y, (float) $point['z'], $anchorMm);
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $position  [X, Y, Z] metres
     * @return array{x: float, y: float, z: float} design millimetres
     */
    public static function threeToDesign(array $position, float $anchorMm): array
    {
        return ['x' => $anchorMm - $position[2] * 1000, 'y' => $position[0] * 1000, 'z' => $position[1] * 1000];
    }

    /**
     * @param  array<string, mixed>  $extent  {x_from, x_to, y_min, y_max, z_min, z_max} in millimetres
     * @return array{min: list<float>, max: list<float>, center: list<float>, size: list<float>} the axis-aligned box of the extent in vehicle space
     */
    public static function extentToThreeBox(array $extent, float $anchorMm): array
    {
        $zA = ($anchorMm - (float) $extent['x_to']) / 1000;
        $zB = ($anchorMm - (float) $extent['x_from']) / 1000;
        $min = [(float) $extent['y_min'] / 1000, (float) $extent['z_min'] / 1000, min($zA, $zB)];
        $max = [(float) $extent['y_max'] / 1000, (float) $extent['z_max'] / 1000, max($zA, $zB)];

        return [
            'min' => $min,
            'max' => $max,
            'center' => [($min[0] + $max[0]) / 2, ($min[1] + $max[1]) / 2, ($min[2] + $max[2]) / 2],
            'size' => [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]],
        ];
    }

    /**
     * @param  list<?array<string, mixed>>  $extents  design extents in millimetres
     * @return ?array{length: float, width: float, height: float} the size in metres of the box around every extent that gives all six numbers (length along x, width along y, height along z), null when none does
     */
    public static function overallSizeM(array $extents): ?array
    {
        $keys = ['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'];
        $min = ['x' => INF, 'y' => INF, 'z' => INF];
        $max = ['x' => -INF, 'y' => -INF, 'z' => -INF];
        $found = false;

        foreach ($extents as $extent) {
            if (! is_array($extent) || array_filter($keys, static fn (string $key): bool => ! self::finite($extent[$key] ?? null)) !== []) {
                continue;
            }

            $found = true;
            $min = ['x' => min($min['x'], (float) $extent['x_from'], (float) $extent['x_to']), 'y' => min($min['y'], (float) $extent['y_min']), 'z' => min($min['z'], (float) $extent['z_min'])];
            $max = ['x' => max($max['x'], (float) $extent['x_from'], (float) $extent['x_to']), 'y' => max($max['y'], (float) $extent['y_max']), 'z' => max($max['z'], (float) $extent['z_max'])];
        }

        return $found ? ['length' => ($max['x'] - $min['x']) / 1000, 'width' => ($max['y'] - $min['y']) / 1000, 'height' => ($max['z'] - $min['z']) / 1000] : null;
    }

    /** @return bool true: the design-to-Three map reverses triangle winding (determinant -1) */
    public static function flipsWinding(): bool
    {
        return true;
    }

    /** @var array<string, float> the heading each compass word of the sources names: 0 faces +Z (south), 90 +X (east) */
    public const COMPASS_DEG = ['south' => 0.0, 'east' => 90.0, 'north' => 180.0, 'west' => 270.0];

    /** @return ?float the heading a facing of the sources names when it is one compass word (any case, outer spaces aside), else null */
    public static function compassDeg(mixed $facing): ?float
    {
        return is_string($facing) ? (self::COMPASS_DEG[strtolower(trim($facing))] ?? null) : null;
    }

    /** @return float degrees in [0, 360) */
    public static function normalizeDeg(float $deg): float
    {
        $value = fmod($deg, 360.0);

        return $value < 0 ? $value + 360 : $value + 0;
    }

    /** @return array{sin: float, cos: float} exact on multiples of 90 */
    public static function sinCosDeg(float $deg): array
    {
        $n = self::normalizeDeg($deg);

        return match (true) {
            $n == 0.0 => ['sin' => 0.0, 'cos' => 1.0],
            $n == 90.0 => ['sin' => 1.0, 'cos' => 0.0],
            $n == 180.0 => ['sin' => 0.0, 'cos' => -1.0],
            $n == 270.0 => ['sin' => -1.0, 'cos' => 0.0],
            default => ['sin' => sin($deg * M_PI / 180), 'cos' => cos($deg * M_PI / 180)],
        };
    }

    /** @return array{0: float, 1: float, 2: float} the horizontal unit direction of an azimuth: 0 = +Z, 90 = +X, 180 = -Z, 270 = -X */
    public static function azimuthToDirection(float $deg): array
    {
        $trig = self::sinCosDeg($deg);

        return [$trig['sin'], 0.0, $trig['cos']];
    }

    /** @param  array{0: float|int, 1: float|int, 2: float|int}  $direction */
    public static function directionToAzimuth(array $direction): float
    {
        if (abs((float) $direction[0]) < 1e-12 && abs((float) $direction[2]) < 1e-12) {
            return 0.0;
        }

        return self::normalizeDeg(atan2((float) $direction[0], (float) $direction[2]) * 180 / M_PI);
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $vector  a vehicle-space vector
     * @return array{0: float, 1: float, 2: float} the vector turned by a heading (yaw about +Y, the azimuth convention)
     */
    public static function rotateByHeading(array $vector, float $headingDeg): array
    {
        $trig = self::sinCosDeg($headingDeg);

        return [
            (float) $vector[0] * $trig['cos'] + (float) $vector[2] * $trig['sin'],
            (float) $vector[1],
            -(float) $vector[0] * $trig['sin'] + (float) $vector[2] * $trig['cos'],
        ];
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $position  a world point that rides on a frame
     * @param  array{position: array<int, float|int>, heading_deg: float|int}  $from  the frame (place and heading) when the point is there
     * @param  array{position: array<int, float|int>, heading_deg: float|int}  $to  the frame later
     * @return array{position: array{0: float, 1: float, 2: float}, turn_deg: float} where the frame carries the point (the same place relative to it) and how far it turns it
     */
    public static function carried(array $position, array $from, array $to): array
    {
        $local = self::rotateByHeading([(float) $position[0] - (float) $from['position'][0], (float) $position[1] - (float) $from['position'][1], (float) $position[2] - (float) $from['position'][2]], -(float) $from['heading_deg']);
        $world = self::rotateByHeading($local, (float) $to['heading_deg']);

        return [
            'position' => [(float) $to['position'][0] + $world[0], (float) $to['position'][1] + $world[1], (float) $to['position'][2] + $world[2]],
            'turn_deg' => (float) $to['heading_deg'] - (float) $from['heading_deg'],
        ];
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $target  what the camera looks at, metres
     * @param  float  $azimuthDeg  around the target, relative to the vehicle heading
     * @param  float  $elevationDeg  above the target when positive
     * @return array{0: float, 1: float, 2: float} the camera position
     */
    public static function cameraPositionFromAzimuth(array $target, float $azimuthDeg, float $elevationDeg, float $distanceM, float $headingDeg = 0.0): array
    {
        $elevation = self::sinCosDeg($elevationDeg);
        $direction = self::azimuthToDirection($azimuthDeg + $headingDeg);
        $horizontal = $distanceM * $elevation['cos'];

        return [
            (float) $target[0] + $direction[0] * $horizontal,
            (float) $target[1] + $distanceM * $elevation['sin'],
            (float) $target[2] + $direction[2] * $horizontal,
        ];
    }

    /** @return array{0: float, 1: float, 2: float} a point of a location floor plan (x_m east, y_m north) at a height, in world metres */
    public static function locationToWorld(float $xM, float $yM, float $heightM = 0.0): array
    {
        return [$xM, $heightM, -$yM + 0];
    }

    /**
     * @param  array<string, mixed>  $footprint  {x_m, y_m, size_x_m, size_y_m}: the corner of least x and y and the sizes along x and y
     * @return array{center: array{0: float, 1: float, 2: float}, size_x: float, size_z: float} the centre of the footprint on the floor in world metres and its sizes along world X and Z
     */
    public static function footprintToWorld(array $footprint): array
    {
        $sizeX = (float) $footprint['size_x_m'];
        $sizeY = (float) $footprint['size_y_m'];

        return [
            'center' => self::locationToWorld((float) $footprint['x_m'] + $sizeX / 2, (float) $footprint['y_m'] + $sizeY / 2),
            'size_x' => $sizeX,
            'size_z' => $sizeY,
        ];
    }

    public static function finite(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }
}
