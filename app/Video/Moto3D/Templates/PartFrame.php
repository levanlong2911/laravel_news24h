<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\Moto3DModelDraft;
use RuntimeException;

/**
 * One part of the design as a recipe sees it: metres from the middle of its extent (+X the rider's left, +Y up, +Z the
 * front), with the parts around it, the joints, the technical points and the top line of the design in the same frame.
 */
final class PartFrame
{
    public readonly string $id;

    public readonly string $kind;

    /** @var array{0: float, 1: float, 2: float} */
    public readonly array $size;

    /** @var array{0: float, 1: float, 2: float} */
    public readonly array $min;

    /** @var array{0: float, 1: float, 2: float} */
    public readonly array $max;

    /** @var array<string, list<float>> the technical points by name */
    public readonly array $anchors;

    /** @var array<string, array{at: list<float>, other: string, kind: string, inside: bool}> the joints of the design with a full point, by id */
    public readonly array $joints;

    public readonly Surfaces $surfaces;

    /** @var list<float> the middle of the extent in vehicle space */
    private readonly array $centre;

    private readonly float $anchorMm;

    /** @var array<string, array<string, mixed>> the present parts with a full extent, by id */
    private readonly array $parts;

    /** @var list<array{0: float, 1: float}> the top line of the design: Z from rear to front, Y */
    private readonly array $profile;

    /**
     * @param  array<string, mixed>  $row  the part as the model draft gives it
     * @param  array<string, mixed>  $source  the part as the design gives it
     * @param  array<string, mixed>  $design
     */
    public function __construct(array $row, public readonly array $source, public readonly array $design)
    {
        $e = $row['extent_mm'];
        $this->id = (string) $row['part_id'];
        $this->kind = (string) $row['kind'];
        $this->size = [($e['y_max'] - $e['y_min']) / 1000, ($e['z_max'] - $e['z_min']) / 1000, ($e['x_to'] - $e['x_from']) / 1000];
        if (min($this->size) <= 0) {
            throw new RuntimeException("Part {$this->id}: extent phải có kích thước lớn hơn 0 trên cả ba trục.");
        }
        $this->min = [-$this->size[0] / 2, -$this->size[1] / 2, -$this->size[2] / 2];
        $this->max = [$this->size[0] / 2, $this->size[1] / 2, $this->size[2] / 2];
        $this->centre = array_map('floatval', $row['transform']['position']);
        $this->anchorMm = $this->centre[2] * 1000 + ($e['x_from'] + $e['x_to']) / 2;
        $anchors = [];
        foreach ($row['anchors'] as $anchor) {
            if (in_array(null, $anchor['position'], true)) {
                throw new RuntimeException("Part {$this->id}: điểm {$anchor['id']} thiếu tọa độ; template không tự điền điểm kỹ thuật.");
            }
            $anchors[$anchor['id']] = Vec::less($anchor['position'], $this->centre);
        }
        $this->anchors = $anchors;
        $parts = [];
        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? true) !== false && self::full($part['extent'] ?? null)) {
                $parts[(string) $part['id']] = $part;
            }
        }
        $this->parts = $parts;
        $joints = [];
        foreach ((array) ($design['connections'] ?? []) as $n => $connection) {
            $p = $connection['point'] ?? null;
            $between = array_map('strval', (array) ($connection['between'] ?? []));
            if (! in_array($this->id, $between, true) || ! is_array($p) || ! is_numeric($p['x'] ?? null) || ! is_numeric($p['y'] ?? null) || ! is_numeric($p['z'] ?? null)) {
                continue;
            }
            $at = $this->local((float) $p['x'], (float) $p['y'], (float) $p['z']);
            $other = array_values(array_diff($between, [$this->id]))[0] ?? '';
            $joints[(string) ($connection['id'] ?? $n)] = ['at' => $at, 'other' => $other, 'kind' => (string) ($parts[$other]['kind'] ?? ''), 'inside' => $this->room($at) >= -1e-9];
        }
        ksort($joints, SORT_STRING);
        $this->joints = $joints;
        $profile = [];
        foreach ((array) ($design['motorcycle']['profile_curve'] ?? []) as $point) {
            if (is_array($point) && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
                $at = $this->local((float) $point[0], 0.0, (float) $point[1]);
                $profile[] = [$at[2], $at[1]];
            }
        }
        usort($profile, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $this->profile = $profile;
        $this->surfaces = new Surfaces($source, $design, $this->kind);
    }

    /** @return list<float> a design point (millimetres) in the frame of the part */
    public function local(float $x, float $y, float $z): array
    {
        return Vec::less(Moto3DCoordinates::designMmToThree($x, $y, $z, $this->anchorMm), $this->centre);
    }

    /** @return float the centreline of the motorcycle, as an X of the part */
    public function centreline(): float
    {
        return -$this->centre[0];
    }

    /** @return float the ground, as a Y of the part */
    public function ground(): float
    {
        return -$this->centre[1];
    }

    /** @return bool whether the part stands ahead of the middle of the motorcycle */
    public function ahead(): bool
    {
        return $this->centre[2] > 0;
    }

    /** @return list<float> the point on the other side of the motorcycle */
    public function across(array $point): array
    {
        return [2 * $this->centreline() - $point[0], $point[1], $point[2]];
    }

    /** @return bool whether the extent reaches at least $by metres past the centreline on both sides */
    public function spansBothSides(float $by = 0.02): bool
    {
        return $this->max[0] - $this->centreline() > $by && $this->centreline() - $this->min[0] > $by;
    }

    /** @return list<float>|null the first technical point whose name holds every one of the words (front_axle holds axle) */
    public function point(string ...$words): ?array
    {
        foreach ($this->anchors as $name => $at) {
            if (array_diff($words, explode('_', $name)) === []) {
                return $at;
            }
        }

        return null;
    }

    /** @return list<float>|null the joint of the design to a part of one of the kinds, the first by id */
    public function joint(string ...$kinds): ?array
    {
        foreach ($this->joints as $joint) {
            if (in_array($joint['kind'], $kinds, true)) {
                return $joint['at'];
            }
        }

        return null;
    }

    /** @return list<float>|null the point of the first joint of the design between a part of one kind and a part of one of the others */
    public function jointOf(string $kind, string ...$others): ?array
    {
        foreach ((array) ($this->design['connections'] ?? []) as $connection) {
            $p = $connection['point'] ?? null;
            $kinds = array_map(fn (mixed $id): string => (string) ($this->parts[(string) $id]['kind'] ?? ''), (array) ($connection['between'] ?? []));
            if (in_array($kind, $kinds, true) && array_intersect($others, $kinds) !== [] && is_numeric($p['x'] ?? null) && is_numeric($p['y'] ?? null) && is_numeric($p['z'] ?? null)) {
                return $this->local((float) $p['x'], (float) $p['y'], (float) $p['z']);
            }
        }

        return null;
    }

    /** @return list<string> the present parts of the kinds */
    public function partsOf(string ...$kinds): array
    {
        return array_keys(array_filter($this->parts, static fn (array $part): bool => in_array($part['kind'] ?? '', $kinds, true)));
    }

    /** @return array{min: list<float>, max: list<float>} the extent of another part */
    public function box(string $id): array
    {
        $e = $this->parts[$id]['extent'];
        $a = $this->local((float) $e['x_to'], (float) $e['y_min'], (float) $e['z_min']);
        $b = $this->local((float) $e['x_from'], (float) $e['y_max'], (float) $e['z_max']);

        return ['min' => $a, 'max' => $b];
    }

    /** @return array{min: list<float>, max: list<float>}|null the extent of the first present part of the kinds */
    public function boxOf(string ...$kinds): ?array
    {
        $ids = $this->partsOf(...$kinds);

        return $ids === [] ? null : $this->box($ids[0]);
    }

    /** @return list<float>|null a point of another part of the kinds whose name holds every one of the words */
    public function pointOf(string $kind, string ...$words): ?array
    {
        foreach ($this->partsOf($kind) as $id) {
            foreach ((array) ($this->parts[$id]['points'] ?? []) as $name => $p) {
                if (array_diff($words, explode('_', (string) $name)) === [] && is_numeric($p['x'] ?? null) && is_numeric($p['y'] ?? null) && is_numeric($p['z'] ?? null)) {
                    return $this->local((float) $p['x'], (float) $p['y'], (float) $p['z']);
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed> another part as the design gives it */
    public function part(string $id): array
    {
        return $this->parts[$id];
    }

    /** @return float|null the height of the top line of the design over a Z, evened over $window metres on both sides; null where the design gives none */
    public function top(float $z, float $window = 0.03): ?float
    {
        $count = count($this->profile);
        if ($count < 2) {
            return null;
        }
        $at = function (float $z) use ($count): float {
            for ($i = 1; $i < $count - 1 && $z > $this->profile[$i][0]; $i++);
            [$a, $b] = [$this->profile[$i - 1], $this->profile[$i]];
            $t = $b[0] > $a[0] ? max(0.0, min(1.0, ($z - $a[0]) / ($b[0] - $a[0]))) : 0.0;

            return $a[1] + ($b[1] - $a[1]) * $t;
        };
        [$sum, $weight] = [0.0, 0.0];
        for ($k = -4; $k <= 4; $k++) {
            $w = 1 - abs($k) / 5;
            $sum += $w * $at($z + $window * $k / 4);
            $weight += $w;
        }

        return $sum / $weight;
    }

    /** @return float how far a point lies inside the nearest face of the extent; below 0 outside */
    public function room(array $point): float
    {
        return min($this->size[0] / 2 - abs($point[0]), $this->size[1] / 2 - abs($point[1]), $this->size[2] / 2 - abs($point[2]));
    }

    /** @return float how far one can go from a point along a direction before coming nearer than $by to a face of the extent */
    public function travel(array $from, array $direction, float $by = 0.0): float
    {
        $far = INF;
        foreach ([0, 1, 2] as $axis) {
            if (abs($direction[$axis]) > 1e-9) {
                $far = min($far, (($direction[$axis] > 0 ? 1 : -1) * ($this->size[$axis] / 2 - $by) - $from[$axis]) / $direction[$axis]);
            }
        }

        return max(0.0, $far);
    }

    /** @return list<float> the nearest point that lies at least $by inside every face */
    public function inside(array $point, float $by = 0.0): array
    {
        return array_map(static function (float $v, float $size) use ($by): float {
            $half = max(0.0, $size / 2 - $by);

            return max(-$half, min($half, $v));
        }, $point, $this->size);
    }

    /**
     * The wheel a part belongs to: the one wheel the design joins it to, else the one present wheel of the kind given.
     *
     * @param  string|null  $kind  front_wheel or rear_wheel
     * @return array{id: string, axle: list<float>, radius: float, half: float, rim: float, joined: bool}|null
     */
    public function wheel(?string $kind = null): ?array
    {
        $joined = [];
        foreach ($this->joints as $joint) {
            if (in_array($joint['kind'], Moto3DModelDraft::WHEEL_KINDS, true) && ($kind === null || $joint['kind'] === $kind)) {
                $joined[$joint['other']] = true;
            }
        }
        $ids = $joined !== [] ? array_keys($joined) : ($kind === null ? [] : $this->partsOf($kind));
        if (count($ids) !== 1) {
            return null;
        }
        $id = (string) $ids[0];
        $box = $this->box($id);
        $axle = null;
        foreach ((array) ($this->parts[$id]['points'] ?? []) as $name => $p) {
            if (in_array('axle', explode('_', (string) $name), true) && is_numeric($p['x'] ?? null) && is_numeric($p['y'] ?? null) && is_numeric($p['z'] ?? null)) {
                $axle = $this->local((float) $p['x'], (float) $p['y'], (float) $p['z']);
            }
        }
        $radius = ($box['max'][1] - $box['min'][1]) / 2;
        $half = ($box['max'][0] - $box['min'][0]) / 2;

        return ['id' => $id, 'axle' => $axle ?? Vec::mix($box['min'], $box['max'], 0.5), 'radius' => $radius, 'half' => $half, 'rim' => $this->rim((string) $this->parts[$id]['kind'], $radius, 2 * $half)[0], 'joined' => $joined !== []];
    }

    /**
     * @param  string  $kind  front_wheel or rear_wheel
     * @param  float  $width  the width of its extent
     * @return array{0: float, 1: bool} the rim radius, and whether the design states it
     */
    public function rim(string $kind, float $radius, float $width): array
    {
        $prefix = $kind === 'front_wheel' ? 'front' : 'rear';
        $spec = $this->design['motorcycle']['specs'][$prefix.'_wheel_diameter'] ?? null;
        $rim = is_array($spec) && ($spec['unit'] ?? null) === 'in' && is_numeric($spec['value'] ?? null) ? $spec['value'] * 0.0254 / 2 : null;
        $tyre = $this->design['motorcycle']['specs'][$prefix.'_tyre']['value'] ?? null;
        if (is_string($tyre) && preg_match('~^(\d{2,3})/(\d{2,3})[BRZ]*(\d{2})$~i', $tyre, $m) === 1) {
            $stated = (int) $m[3] * 0.0254 / 2;
            if (($rim !== null && abs($rim - $stated) > 0.001) || abs((int) $m[1] / 1000 - $width) > 0.01 || abs($stated + (int) $m[1] * (int) $m[2] / 100000 - $radius) > 0.015) {
                throw new RuntimeException("Part {$this->id}: thông số lốp/vành mâu thuẫn với extent bánh xe.");
            }
            $rim = $stated;
        } elseif ($rim === null && is_string($tyre) && preg_match('~^\d{2,3}/\d{2,3}[\s-]*[BRZ]*[\s-]*(\d{2})$~i', trim($tyre), $m) === 1) {
            $rim = (int) $m[1] * 0.0254 / 2;
        }

        return [$rim ?? $radius * 0.7, $rim !== null];
    }

    /** @return float the rake of the steering axis in degrees */
    public function rake(): float
    {
        $value = $this->design['motorcycle']['specs']['rake']['value'] ?? null;

        return is_numeric($value) ? max(15.0, min(45.0, (float) $value)) : 30.0;
    }

    /** @return bool whether a point lies inside a wheel of the motorcycle: nothing fixed can stand there */
    public function inWheel(array $point): bool
    {
        foreach ($this->partsOf(...Moto3DModelDraft::WHEEL_KINDS) as $id) {
            $box = $this->box($id);
            $centre = Vec::mix($box['min'], $box['max'], 0.5);
            if (abs($point[0] - $centre[0]) < ($box['max'][0] - $box['min'][0]) / 2 && hypot($point[1] - $centre[1], $point[2] - $centre[2]) < ($box['max'][1] - $box['min'][1]) / 2) {
                return true;
            }
        }

        return false;
    }

    private static function full(mixed $extent): bool
    {
        foreach (['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'] as $key) {
            if (! is_array($extent) || ! is_numeric($extent[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
