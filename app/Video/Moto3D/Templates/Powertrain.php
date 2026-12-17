<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/** Engine, gearbox, covers, intake and exhaust. Every recipe writes its pieces in the frame of the part and returns what it assumed. */
final class Powertrain
{
    /** @var float degrees each cylinder of a twin leans from upright */
    private const LEAN = 22.5;

    /** @return list<string> */
    public static function engine(PartFrame $f, Pieces $p, int $cylinders): array
    {
        $e = self::layout($f, $cylinders) ?? throw new RuntimeException("Part {$f->id}: chưa có extent để dựng hình.");
        [$cx, $cy, $cz] = $e['crank'];
        $s = $e['scale'];
        $wide = $f->max[0] - $cx;
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $main = $f->surfaces->first();
        $edge = $f->surfaces->cut();
        $tube = $f->surfaces->of('stainless', 'chrome') ?? $bare;
        $case = min(0.12 * $s * max(1.0, count($e['cylinders']) > 2 ? 1.5 : 1.0), $wide * 0.62);
        $floor = $f->min[1] + 0.002;
        $outline = array_map(static fn (array $q): array => [max($floor, $cy + $q[1] * $s), max($f->min[2] + 0.002, min($f->max[2] - 0.002, $cz + $q[0] * $s))], [[-0.22, -0.105], [-0.15, -0.14], [0.13, -0.14], [0.22, -0.085], [0.21, 0.025], [0.15, 0.105], [-0.14, 0.105], [-0.22, 0.035]]);
        $p->add(Shape::plate(Shape::rounded($outline, 0.035 * $s, 4), 2 * $case, 'yz', 0.026 * $s, [], 4), null, [$cx, 0.0, 0.0]);

        $cylinder = $p->set();
        $fin = static fn (float $a, float $b, float $thick, float $round, float $bevel): array => Shape::plate(Shape::rounded([[-$a / 2 * $s, -$b / 2 * $s], [$a / 2 * $s, -$b / 2 * $s], [$a / 2 * $s, $b / 2 * $s], [-$a / 2 * $s, $b / 2 * $s]], $round * $s, 4), $thick * $s, 'xz', $bevel * $s, [], 1);
        $stack = static fn (array $g, int $n, float $from, float $step): array => Shape::repeat($g, $n, 'y', 0.0, [0.0, $step * $s, 0.0], Shape::pose([0.0, $from * $s, 0.0]));
        $cylinder->add(Shape::rod([0.0, 0.07 * $s, 0.0], [0.0, 0.31 * $s, 0.0], 0.058 * $s, 32));
        $cylinder->add($stack($fin(0.148, 0.136, 0.0046, 0.03, 0.001), 13, 0.118, 0.0128));
        if ($edge !== null) {
            $cylinder->add($stack($fin(0.1496, 0.1376, 0.0016, 0.0305, 0.0003), 13, 0.118, 0.0128), $edge);
        }
        $cylinder->add($stack($fin(0.152, 0.15, 0.0055, 0.022, 0.0014), 4, 0.292, 0.0115));
        $cylinder->add($fin(0.14, 0.135, 0.05, 0.02, 0.004), null, [0.0, 0.312 * $s, 0.0]);
        $cylinder->add($fin(0.15, 0.16, 0.006, 0.02, 0.001), $bare, [0.0, 0.337 * $s, 0.0]);
        $rows = array_map(static fn (array $q): array => ['at' => $q[0] * $s, 'half' => $q[1] * $s, 'top' => $q[2] * $s, 'bottom' => 0.336 * $s, 'belt' => 0.25, 'upper' => 3.2, 'lower' => 6.0], [[-0.079, 0.07, 0.376], [-0.04, 0.072, 0.386], [0.0, 0.072, 0.387], [0.04, 0.072, 0.386], [0.079, 0.07, 0.376]]);
        $cylinder->add(Shape::skin($rows, ['along' => 14, 'around' => 40, 'round_m' => [0.016 * $s, 0.016 * $s]]));
        foreach ([-0.071, 0.071] as $z) {
            $cylinder->add(Shape::repeat(Shape::bolt(0.0065 * $s, 'y'), 2, 'y', 0.0, [0.132 * $s, 0.0, 0.0], Shape::pose([-0.066 * $s, 0.34 * $s, $z * $s])), $bare);
        }
        foreach ([-0.022, 0.022] as $z) {
            $rod = static fn (float $a, float $b, float $r): array => Shape::rod([(-0.088 + 0.004 * ($a - 0.075) / 0.25) * $s, $a * $s, $z * $s], [(-0.088 + 0.004 * ($b - 0.075) / 0.25) * $s, $b * $s, $z * $s], $r * $s, 16);
            $cylinder->add($rod(0.075, 0.325, 0.0105), $tube)->add($rod(0.075, 0.1, 0.0155), $bare)->add($rod(0.3, 0.325, 0.0145), $bare);
        }
        foreach ($e['cylinders'] as [$x, $lean]) {
            $p->place($cylinder, [$x, $cy, $cz], [$lean, 0.0, 0.0]);
        }

        // Where the pipe starts at the face of its own extent, the neck from the head to there belongs to the engine.
        foreach (self::ports($f) as $port) {
            if (Vec::distance($port['head'], $port['start']) < 0.02) {
                continue;
            }
            $start = $f->inside($port['start'], $port['radius'] + 0.001);
            $out = Vec::add($port['head'], [0.0, -0.012, $port['way'] * 0.04]);
            $p->add(Shape::pipe([$port['head'], $f->inside($out, $port['radius'] + 0.001), $start], $port['radius'], 0.045), $port['material']);
            $p->add(Shape::rod($port['head'], Vec::mix($port['head'], $out, 0.35), $port['radius'] * 1.4, 24), $bare);
        }

        $inlet = $f->point('throttle');
        $mouth = [$cx - 0.1 * $s, $cy + 0.28 * $s, $cz];
        $p->add(Shape::rod([$cx - 0.01, $cy + 0.28 * $s, $cz], $inlet ?? $mouth, 0.026 * $s, 24), $dark);
        $p->add(Shape::rod([$cx, $cy + 0.28 * $s, $cz - 0.07 * $s], [$cx, $cy + 0.28 * $s, $cz + 0.07 * $s], 0.022 * $s, 20), $dark);

        $covered = $f->partsOf('cover') !== [];
        $out = max(0.16, min($wide - 0.004, 0.225));
        if (! $covered) {
            $at = [$cx, $cy, $cz + 0.015 * $s];
            $p->add(Shape::turned([[0.0, -$case * 0.9], [0.092 * $s, -$case * 0.9], [0.09 * $s, -$out * 0.88], [0.08 * $s, -$out * 0.95], [0.062 * $s, -$out * 0.975], [0.05 * $s, -$out * 0.975], [0.047 * $s, -$out * 0.945], [0.0, -$out * 0.945]], 'x', 56), null, $at);
            $p->add(Shape::turned([[0.047 * $s, -$out * 0.95], [0.045 * $s, -$out * 0.992], [0.0, -$out]], 'x', 48), $bare, $at);
            $p->add(Shape::boltCircle(8, 0.083 * $s, 0.0062 * $s, 'x', -1, -$out * 0.915), $bare, $at);
        }
        if (! $covered && $f->partsOf('primary_drive') === []) {
            [$big, $small] = [0.108 * $s, 0.086 * $s];
            $front = [$cy - 0.005 * $s, $cz + 0.015 * $s, $big];
            $rear = [$cy + 0.02 * $s, max($cz - 0.275 * $s, $f->min[2] + $small + 0.003), $small];
            $hull = Shape::hull($front, $rear, 16);
            $p->add(Shape::plate($hull, $out * 0.9 - $case * 0.85, 'yz', 0.02, [], 5), null, [$cx + ($out * 0.9 + $case * 0.85) / 2, 0.0, 0.0]);
            foreach ([[$front, 0.066 * $s], [$rear, 0.048 * $s]] as [$circle, $r]) {
                $p->add(Shape::turned([[$r, $out * 0.88], [$r * 0.97, $out * 0.95], [$r * 0.88, $out * 0.968], [$r * 0.84, $out * 0.955], [$r * 0.8, $out * 0.985], [0.0, $out]], 'x', 48), null, [$cx, $circle[0], $circle[1]]);
                $p->add(Shape::boltCircle(5, $r * 0.62, 0.0048 * $s, 'x', 1, $out * 0.99, 17.0), $bare, [$cx, $circle[0], $circle[1]]);
            }
            foreach (array_keys($hull) as $k) {
                if ($k % 4 === 1) {
                    $middle = $k <= 16 ? $front : $rear;
                    $p->add(Shape::bolt(0.0052 * $s, 'x'), $bare, [$cx + $out * 0.9 - 0.006, $hull[$k][0] + ($middle[0] - $hull[$k][0]) * 0.17, $hull[$k][1] + ($middle[1] - $hull[$k][1]) * 0.17]);
                }
            }
        }
        $nose = $cz + 0.215 * $s;
        if ($f->max[2] - $nose > 0.02) {
            $p->add(Shape::turned([[0.0, 0.0], [0.034 * $s, 0.0], [0.036 * $s, 0.006], [0.036 * $s, min(0.075, $f->max[2] - $nose) - 0.01], [0.03 * $s, min(0.075, $f->max[2] - $nose) - 0.002], [0.0, min(0.075, $f->max[2] - $nose) - 0.002]], 'z', 32), $dark, [$cx, $cy - 0.03 * $s, $nose - 0.004]);
        }

        return ['Engine: '.count($e['cylinders']).' finned cylinder(s)'.(count($e['cylinders']) === 2 ? ' in a V of 45 degrees along the motorcycle' : '').' over one crankcase, sized to the extent from the crank up; rocker covers, pushrods on the right'.($covered ? '; its side covers are the cover parts of the design' : ', a round cover on the right and a primary cover on the left').'. No internal mechanics, no CAD geometry.'];
    }

    /**
     * Where the engine of the design stands, in the frame of the part asked for.
     *
     * @return array{crank: list<float>, scale: float, cylinders: list<array{0: float, 1: float}>}|null cylinders: X of each and its lean in degrees towards the front
     */
    public static function layout(PartFrame $f, ?int $cylinders = null): ?array
    {
        $box = $f->boxOf('engine');
        if ($box === null) {
            return null;
        }
        $count = $cylinders ?? self::cylinders($f->part($f->partsOf('engine')[0]));
        [$height, $depth] = [$box['max'][1] - $box['min'][1], $box['max'][2] - $box['min'][2]];
        $x = ($box['min'][0] + $box['max'][0]) / 2;
        $given = $f->pointOf('engine', 'crank');
        $crank = [$x, $given[1] ?? $box['min'][1] + $height * 0.24, $given[2] ?? $box['min'][2] + $depth * 0.5];
        $scale = min(($box['max'][1] - $crank[1] - 0.003) / ($count === 2 ? 0.387 : 0.392), min($box['max'][2] - $crank[2], $crank[2] - $box['min'][2]) / ($count === 2 ? 0.226 : 0.15), ($box['max'][0] - $x) / 0.1, 1.15);
        $scale = max(0.3, $scale);
        $list = match (true) {
            $count === 2 => [[$x, self::LEAN], [$x, -self::LEAN]],
            $count <= 1 => [[$x, 0.0]],
            default => array_map(static fn (int $i): array => [$x + ($i - ($count - 1) / 2) * min(0.152 * $scale, ($box['max'][0] - $box['min'][0] - 0.16 * $scale) / max(1, $count - 1)), 6.0], range(0, $count - 1)),
        };

        return ['crank' => $crank, 'scale' => $scale, 'cylinders' => $list];
    }

    /** @return int the cylinders the design counts on its engine: its first count, two when it gives none */
    public static function cylinders(array $part): int
    {
        foreach ((array) ($part['elements'] ?? []) as $element) {
            if (is_int($element['count'] ?? null) && $element['count'] > 0) {
                return min(6, $element['count']);
            }
        }

        return 2;
    }

    /**
     * The exhaust port of each head and where its pipe starts inside the extent of the exhaust, in the frame of the part asked for.
     *
     * @return list<array{head: list<float>, start: list<float>, way: int, radius: float, material: array<string, mixed>}> the front port first
     */
    public static function ports(PartFrame $f): array
    {
        $e = self::layout($f);
        $ids = $f->partsOf('exhaust');
        if ($e === null || $ids === []) {
            return [];
        }
        $box = $f->box($ids[0]);
        $s = $e['scale'];
        $size = Vec::less($box['max'], $box['min']);
        $radius = min(0.0215, $size[1] * 0.1, $size[0] * 0.14);
        $side = ($box['min'][0] + $box['max'][0]) / 2 >= $e['crank'][0] ? 1 : -1;
        $material = (new Surfaces($f->part($ids[0]), $f->design, 'exhaust'))->first();
        $ports = [];
        foreach ($e['cylinders'] as [$x, $lean]) {
            $way = $lean >= 0 ? 1 : -1;
            [$y, $z] = [0.287 * $s, $way * 0.07 * $s];
            $turn = deg2rad($lean);
            $head = [$x + $side * 0.035 * $s, $e['crank'][1] + $y * cos($turn) - $z * sin($turn), $e['crank'][2] + $y * sin($turn) + $z * cos($turn)];
            $start = array_map(static fn (float $v, float $low, float $high): float => max($low + $radius + 0.002, min($high - $radius - 0.002, $v)), Vec::add($head, [$side * 0.02, -0.01, $way * 0.035]), $box['min'], $box['max']);
            $ports[] = ['head' => $head, 'start' => $start, 'way' => $way, 'radius' => $radius, 'material' => $material];
        }

        return $ports;
    }

    /** @return list<string> */
    public static function gearbox(PartFrame $f, Pieces $p): array
    {
        [$wide, $high, $long] = [$f->size[0] / 2, $f->size[1] / 2, $f->size[2] / 2];
        $bare = Surfaces::bare();
        $outline = Shape::rounded([[-$high * 0.97, -$long * 0.62], [-$high * 0.97, $long * 0.7], [-$high * 0.5, $long * 0.98], [$high * 0.6, $long * 0.98], [$high * 0.97, $long * 0.55], [$high * 0.8, -$long * 0.85], [$high * 0.2, -$long * 0.98], [-$high * 0.5, -$long * 0.98]], min($high, $long) * 0.22, 4);
        $p->add(Shape::plate($outline, $wide * 1.62, 'yz', min(0.02, $wide * 0.2), [], 4));
        $r = min($high, $long) * 0.62;
        foreach ([1, -1] as $k) {
            $p->add(Shape::turned([[0.0, $k * $wide * 0.78], [$r, $k * $wide * 0.78], [$r, $k * $wide * 0.88], [$r * 0.92, $k * $wide * 0.95], [$r * 0.7, $k * $wide * 0.965], [$r * 0.66, $k * $wide * 0.94], [0.0, $k * $wide * 0.94]], 'x', 48));
            $p->add(Shape::boltCircle(6, $r * 0.81, min(0.0055, $r * 0.08), 'x', $k, $k * $wide * 0.955), $bare);
        }
        $p->add(Shape::repeat(Shape::block($wide * 1.3, $long * 1.5, 0.004, 'xz', 0.006, 0.001), 4, 'y', 0.0, [0.0, $high * 0.13, 0.0], Shape::pose([0.0, -$high * 0.9, 0.0])));

        return ['Gearbox: one rounded case filling the extent with a bolted cover on each side; no shafts or gears.'];
    }

    /** @return list<string> */
    public static function covers(PartFrame $f, Pieces $p, int $count): array
    {
        if ($count > 16) {
            throw new RuntimeException('Cover template supports up to 16 elements.');
        }
        $zones = $f->surfaces->zones();
        $bare = Surfaces::bare();
        $trim = $f->surfaces->trim() ?? $bare;
        $mid = $f->centreline();
        [$high, $long] = [$f->size[1] / 2, $f->size[2] / 2];
        $sides = $f->spansBothSides(0.1) ? [1, -1] : [$f->max[0] + $f->min[0] >= 2 * $mid ? 1 : -1];
        if (count($sides) === 1 && $f->size[0] < 0.28 * min($f->size[1], $f->size[2])) {
            $half = $f->size[0] / 2;
            $outline = Shape::rounded([[-$high * 0.98, -$long * 0.8], [-$high * 0.98, $long * 0.72], [$high * 0.1, $long * 0.98], [$high * 0.98, $long * 0.7], [$high * 0.98, -$long * 0.85], [-$high * 0.2, -$long * 0.98]], min($high, $long) * 0.35);
            self::pillow($p, $outline, 0.0, $half * 0.96, min($half, 0.02), $zones, $f->surfaces->cuts());
            $slot = Shape::plate(Shape::hull([0.0, -$long * 0.13, $high * 0.055], [0.0, $long * 0.13, $high * 0.055], 8), 0.0016, 'yz', 0.0);
            foreach ([-0.42, 0.0, 0.42] as $row) {
                $p->add(Shape::repeat($slot, 3, 'x', 0.0, [0.0, 0.0, $long * 0.42], Shape::pose([$sides[0] * $half * 0.955, $high * $row, -$long * 0.42])), Surfaces::dark());
            }

            return ['Cover: a thin shield with nine slots filling the extent; slots are an assumption.'];
        }
        $case = (self::layout($f)['scale'] ?? 0.9) * 0.1;
        foreach ($sides as $k) {
            $outer = count($sides) > 1 ? min($f->max[0] - $mid, 0.24) * 0.96 : ($k > 0 ? $f->max[0] - 0.003 : -$f->min[0] - 0.003);
            $inner = count($sides) > 1 ? max($outer - 0.1, $case) : ($k > 0 ? $f->min[0] + 0.002 : -$f->max[0] + 0.002);
            $x = count($sides) > 1 ? $mid : 0.0;
            $big = min($high * 0.97, $long * 0.6);
            $outline = $k > 0
                ? Shape::hull([0.0, $long - $big - 0.002, $big], [$high * 0.06, -$long + $big * 0.82 + 0.002, $big * 0.82], 22)
                : Shape::hull([0.0, $long * 0.3, $big * 0.9], [-$high * 0.08, $long * 0.3 - $big * 0.75, $big * 0.72], 22);
            self::pillow($p, $outline, $x + $k * ($inner + $outer) / 2, ($outer - $inner) / 2, 0.03, $zones, $f->surfaces->cuts());
            if (count($sides) > 1 && $inner > $case + 0.004) {
                $p->add(Shape::plate(array_map(static fn (array $q): array => [$q[0] * 0.9, $q[1] * 0.92], $outline), $inner - $case + 0.02, 'yz', 0.004), Surfaces::dark(), [$x + $k * ($inner + $case + 0.01) / 2, 0.0, 0.0]);
            }
            $r = $big * 0.5;
            $spot = [0.0, $k > 0 ? $long - $big - 0.002 : $long * 0.3];
            $p->add(Shape::turned([[$r, $k * ($outer - 0.01)], [$r, $k * ($outer - 0.0012)], [$r * 0.94, $k * ($outer + 0.0012)], [$r * 0.86, $k * ($outer + 0.0012)], [$r * 0.84, $k * ($outer - 0.0005)], [0.0, $k * ($outer + 0.002)]], 'x', 48), $trim, [$x, $spot[0], $spot[1]]);
            $p->add(Shape::boltCircle(5, $r * 0.7, min(0.005, $r * 0.1), 'x', $k, $k * ($outer + 0.0005), 18.0), $bare, [$x, $spot[0], $spot[1]]);
        }

        return [count($sides) > 1 ? 'Covers: one against each side of the engine, the left one long, the right one round, with a bolted lid each; their outlines given in words are not read.' : 'Cover: one rounded cover with a bolted lid filling the extent.'];
    }

    /** @return list<string> */
    public static function intake(PartFrame $f, Pieces $p): array
    {
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $paper = $f->surfaces->of('paper', 'cloth') ?? Surfaces::plain('paper', 'filter element');
        $mouth = $f->point('mouth');
        $inlet = $f->point('throttle');
        $side = $f->max[0] + $f->min[0] >= 2 * $f->centreline() ? 1 : -1;
        if ($mouth !== null && $inlet !== null && abs($mouth[2] - $inlet[2]) > 0.05) {
            $way = $mouth[2] > $inlet[2] ? 1 : -1;
            $end = $way > 0 ? $f->max[2] - 0.006 : $f->min[2] + 0.006;
            $half = [min(0.072, $f->size[0] * 0.38), min(0.075, $f->size[1] * 0.38)];
            $at = [max($f->min[0] + $half[0] + 0.002, min($f->max[0] - $half[0] - 0.002, $mouth[0])), max($f->min[1] + $half[1] + 0.002, min($f->max[1] - $half[1] - 0.002, $mouth[1]))];
            $throat = min(0.03, $half[0], max(0.012, $f->room([$inlet[0], $inlet[1], 0.0]) - 0.001));
            $rows = [];
            $from = $inlet[2] - $way * min(0.024, abs($inlet[2] - ($way > 0 ? $f->min[2] : $f->max[2])) - 0.001);
            foreach ([[0.0, 0.0, 0.0], [0.14, 0.06, 0.12], [0.38, 0.42, 0.5], [0.66, 0.84, 0.86], [0.88, 1.0, 1.0], [1.0, 1.0, 1.0]] as [$t, $move, $grow]) {
                $w = $throat + ($half[0] - $throat) * $grow;
                $h = $throat + ($half[1] - $throat) * $grow;
                $y = $inlet[1] + ($at[1] - $inlet[1]) * $move;
                $rows[] = ['at' => $from + ($end - $way * 0.014 - $from) * $t, 'half' => $w, 'top' => $y + $h, 'bottom' => $y - $h, 'centre' => $inlet[0] + ($at[0] - $inlet[0]) * $move, 'upper' => 2.2 + 2.2 * $grow, 'lower' => 2.2 + 2.2 * $grow];
            }
            $p->add(Shape::skin($rows, ['along' => 40, 'around' => 56]));
            $frame = static fn (float $by): array => Shape::rounded([[$at[0] - $half[0] * $by, $at[1] - $half[1] * $by], [$at[0] + $half[0] * $by, $at[1] - $half[1] * $by], [$at[0] + $half[0] * $by, $at[1] + $half[1] * $by], [$at[0] - $half[0] * $by, $at[1] + $half[1] * $by]], min($half) * 0.5 * $by);
            $metal = $f->surfaces->notOf(1, 'paper', 'cloth', 'glass') ?? $bare;
            $p->add(Shape::plate($frame(1.015), 0.016, 'xy', 0.005, [$frame(0.83)], 3), $metal, [0.0, 0.0, $end - $way * 0.009]);
            $p->add(Shape::plate($frame(0.86), 0.004, 'xy', 0.0005), $paper, [0.0, 0.0, $end - $way * 0.024]);
            [$w, $h] = [$half[0] * 0.8, $half[1] * 0.8];
            $z = $end - $way * 0.012;
            $p->add(Shape::repeat(Shape::rod([0.0, -$h, 0.0], [0.0, $h, 0.0], 0.0013, 6), 9, 'y', 0.0, [$w / 5, 0.0, 0.0], Shape::pose([$at[0] - $w * 0.8, $at[1], $z])), $metal);
            $p->add(Shape::repeat(Shape::rod([-$w, 0.0, 0.0], [$w, 0.0, 0.0], 0.0013, 6), 9, 'y', 0.0, [0.0, $h / 5, 0.0], Shape::pose([$at[0], $at[1] - $h * 0.8, $z])), $metal);
            $p->add(Shape::rod($inlet, $f->inside([$inlet[0] - $side * 0.03, $inlet[1], $inlet[2]]), $throat * 0.9, 24), $dark);

            return ['Intake: one duct from the throttle inlet to the mouth the design gives, with a framed grille and the filter behind it.'];
        }
        $r = min($f->size[1], $f->size[2]) / 2 - 0.002;
        $half = $f->size[0] / 2;
        $x = static fn (float $t): float => $side * (-$half + 2 * $half * $t);
        $zones = $f->surfaces->zones();
        $p->add(Shape::turned([[0.0, $x(0.01)], [$r * 0.3, $x(0.01)], [$r * 0.34, $x(0.24)], [$r * 0.9, $x(0.28)], [$r * 0.97, $x(0.31)], [$r * 0.97, $x(0.37)], [0.0, $x(0.37)]], 'x', 64), $dark);
        $p->add(Shape::turned([[0.0, $x(0.36)], [$r * 0.86, $x(0.36)], [$r * 0.86, $x(0.64)], [0.0, $x(0.64)]], 'x', 48), $paper);
        $p->add(Shape::repeat(Shape::rod([$x(0.37), $r * 0.865, 0.0], [$x(0.63), $r * 0.865, 0.0], $r * 0.013, 6), 60, 'x', 6.0), $paper);
        if ($zones !== []) {
            self::pillow($p, Shape::circle(0.0, 0.0, $r, 48), $x(0.78), $half * 0.4, $r * 0.45, $zones, $f->surfaces->cuts());
        } else {
            $p->add(Shape::turned([[0.0, $x(0.62)], [$r * 0.99, $x(0.62)], [$r, $x(0.66)], [$r, $x(0.78)], [$r * 0.95, $x(0.86)], [$r * 0.8, $x(0.92)], [$r * 0.74, $x(0.925)], [$r * 0.72, $x(0.9)], [$r * 0.5, $x(0.935)], [$r * 0.2, $x(0.955)], [0.0, $x(0.96)]], 'x', 72));
            $p->add(Shape::ring($r * 0.965, $r * 0.018, 'x', 72, $x(0.845)), $f->surfaces->trim() ?? $bare);
        }
        $p->add(Shape::turned([[$r * 0.13, $x(0.94)], [$r * 0.13, $x(0.975)], [$r * 0.1, $x(0.995)], [0.0, $x(0.995)]], 'x', 6), $f->surfaces->trim() ?? $bare);

        return ['Intake: a round air cleaner facing the side of the motorcycle, as wide as the extent: back plate, pleated filter and cover.'];
    }

    /** @return list<string> */
    public static function exhaust(PartFrame $f, Pieces $p, int $count): array
    {
        if ($count > 8) {
            throw new RuntimeException('Exhaust template supports up to 8 pipes.');
        }
        $side = $f->max[0] + $f->min[0] >= 2 * $f->centreline() ? 1 : -1;
        $ports = self::ports($f);
        $r = $ports[0]['radius'] ?? min(0.0215, $f->size[1] * 0.1, $f->size[0] * 0.14);
        $bare = Surfaces::bare();
        $zones = $f->surfaces->zones();
        $trim = $zones === [] ? $f->surfaces->trim() : null;
        $given = $f->joint('engine');
        if ($given !== null && $f->room($given) < -1e-9) {
            $given = null;
        }
        $starts = array_map(static fn (array $port): array => ['at' => $port['start'], 'way' => $port['way']], $ports);
        if ($starts === []) {
            $starts = [['at' => $f->inside($given ?? [0.0, $f->max[1], $f->max[2] * 0.9], $r + 0.002), 'way' => 1]];
        } elseif ($given !== null) {
            // The joint of the design is the port of the head nearest to it; a head on the other side of the crank has its port mirrored.
            $crank = self::layout($f)['crank'][2];
            $near = array_reduce(array_keys($starts), static fn (?int $best, int $i): int => $best === null || Vec::distance($starts[$i]['at'], $given) < Vec::distance($starts[$best]['at'], $given) ? $i : $best);
            if (Vec::distance($starts[$near]['at'], $given) < 0.13) {
                foreach ($starts as $i => $start) {
                    $starts[$i]['at'] = $f->inside($i === $near ? $given : [$given[0], $given[1], 2 * $crank - $given[2]], $r + 0.002);
                }
            }
        }
        $lines = max(1, $count);
        $big = min(0.05, ($f->size[1] - 0.006) / (2 * $lines) * 0.92, $f->size[0] / 2 - 0.004);
        $x = $side > 0 ? $f->max[0] - $big - 0.004 : $f->min[0] + $big + 0.004;
        $back = $f->min[2] + 0.004;
        $long = min(0.46, $f->size[2] * 0.44);
        $hold = static fn (array $q): array => $f->inside($q, $r + 0.0015);
        $notes = [];
        for ($i = 0; $i < $lines; $i++) {
            $up = $lines - 1 - $i; // the first line of the design is the upper one
            $tip = $lines > 1 ? ($i === 0 ? $f->point('tip', 'upper') : ($i === 1 ? $f->point('tip', 'lower') : null)) : $f->point('tip');
            $y = $tip !== null ? max($f->min[1] + $big + 0.002, min($f->max[1] - $big - 0.002, $tip[1])) : $f->min[1] + $big + 0.003 + $up * 2.14 * $big;
            $end = $tip !== null ? max($back, $tip[2]) : $back + $up * min(0.08, $f->size[2] * 0.07);
            $begin = $end + $long;
            // The line nearest to the ground takes the front head, so the pipes do not cross.
            $feeds = $lines === 1 ? $starts : [$starts[min(count($starts) - 1, $up === 0 ? 0 : 1)] ?? $starts[0]];
            foreach ($feeds as $n => $feed) {
                $from = $feed['at'];
                $out = $x - $side * ($lines === 1 && $n > 0 ? 0.012 : 0.0);
                $drop = $from[1] - $y;
                $path = [$from];
                if ($drop > 0.09) {
                    $path[] = $hold([$from[0] + ($out - $from[0]) * 0.45, $from[1] - 0.012, $from[2] + $feed['way'] * 0.045]);
                    $path[] = $hold([$out, $from[1] - $drop * 0.42, $from[2] + ($feed['way'] > 0 ? 0.052 : 0.02)]);
                    $path[] = $hold([$out, $y + min(0.06, $drop * 0.25), $from[2] + ($feed['way'] > 0 ? 0.02 : 0.045)]);
                } elseif (abs($from[0] - $out) > 0.02) {
                    $path[] = $hold([$out, $from[1] - $drop * 0.3, $from[2] - 0.03]);
                }
                $path[] = $hold([$out, $y, max($begin + 0.1, $from[2] - ($feed['way'] > 0 ? 0.09 : 0.03))]);
                $path[] = $hold([$x, $y, max($begin + 0.02, min($begin + 0.06, $from[2] - 0.05))]);
                $path[] = [$x, $y, $begin - 0.01];
                $p->add(Shape::pipe($path, $r, 0.065, 22));
                $p->add(Shape::rod($from, Vec::mix($from, $path[1], min(0.5, 0.016 / max(0.001, Vec::distance($from, $path[1])))), min($r * 1.4, max($r, $f->room($from))), 24), $bare);
            }
            $at = [$x, $y, 0.0];
            if ($lines === 1 && count($feeds) > 1) {
                $p->add(Shape::turned([[0.0, $begin + 0.075], [$r * 1.28, $begin + 0.075], [$r * 1.36, $begin + 0.05], [$r * 1.2, $begin - 0.004], [0.0, $begin - 0.004]], 'z', 32), null, $at);
            }
            $bell = $zones !== [] ? min(0.17, $long * 0.4) : 0.0;
            $m = $zones !== [] ? $big * 0.76 : $big;
            $stop = $end + $bell;
            $p->add(Shape::turned([[0.0, $begin], [$r * 1.22, $begin], [$r * 1.35, $begin - $long * 0.1], [$m * 0.94, $begin - $long * 0.2], [$m * 0.97, $begin - $long * 0.23], [$m, $begin - $long * 0.235], [$m * 0.97, $begin - $long * 0.245], [$m * 0.97, $stop + 0.055], [$m, $stop + 0.05], [$m, $stop + 0.032], [$m * 0.95, $stop + 0.012], [$m * 0.84, $stop + 0.002], [$m * 0.78, $stop + 0.004], [$m * 0.72, $stop + 0.05], [$m * 0.7, $stop + 0.12]], 'z', 56), null, $at);
            $p->add(Shape::turned([[0.0, $stop + 0.11], [$m * 0.71, $stop + 0.11]], 'z', 40), Surfaces::dark(), $at);
            if ($zones !== []) {
                $inner = $m * 0.8;
                $shape = [[$inner, $stop + 0.01], [$inner * 1.04, $end + $bell * 0.6], [$big * 0.86, $end + $bell * 0.25], [$big, $end + 0.004], [$big, $end], [$big * 0.965, $end], [$big * 0.82, $end + $bell * 0.25], [$inner * 0.94, $end + $bell * 0.6], [$inner * 0.9, $stop + 0.01], [$inner, $stop + 0.01]];
                foreach (self::arcs($zones, $f->surfaces->cuts()) as [$from, $to, $material]) {
                    $p->add(Shape::arc($shape, 'z', [$from, $to], 28), $material, $at);
                }
            } elseif ($trim !== null) {
                $cover = [[$m + 0.0035, $begin - $long * 0.25], [$m + 0.0055, $begin - $long * 0.27], [$m + 0.0055, $end + $long * 0.3], [$m + 0.0035, $end + $long * 0.28], [$m + 0.0015, $end + $long * 0.28], [$m + 0.0015, $begin - $long * 0.25], [$m + 0.0035, $begin - $long * 0.25]];
                $p->add(Shape::arc($cover, 'z', $side > 0 ? [10.0, 130.0] : [-130.0, -10.0], 32), $trim, $at);
                $slot = Shape::plate(Shape::hull([-0.012, 0.0, 0.0035], [0.012, 0.0, 0.0035], 6), 0.001, 'xz', 0.0);
                $p->add(Shape::repeat($slot, 5, 'z', 0.0, [0.0, 0.0, -$long * 0.075], Shape::pose([$side * ($m + 0.0056) * sin(deg2rad(70)), ($m + 0.0056) * cos(deg2rad(70)), $begin - $long * 0.34], [0.0, 0.0, -$side * 70.0])), Surfaces::dark(), $at);
            } else {
                foreach ([0.2, 0.86] as $t) {
                    $p->add(Shape::ring($m * 0.99, 0.0022, 'z', 56, $begin + ($end - $begin) * ($t + 0.05)), $bare, $at);
                }
            }
        }
        if ($zones !== []) {
            $notes[] = 'Each pipe ends in a bell whose copper zones follow the order of the design from its top to its underside.';
        }

        return ['Exhaust: '.($lines === 1 ? count($starts).' pipe(s) joined into one muffler' : $lines.' pipes, each with its own muffler, the upper above the lower').', laid inside the extent from the ports of the heads to its rear face; where the ports lie outside the extent the engine carries the pipe as far as the extent.', ...$notes];
    }

    /**
     * A cushion-shaped cover: an outline in the plane of the side, as thick as given in the middle and rounded at its edge.
     *
     * @param  list<array{0: float, 1: float}>  $outline  [y, z], convex along y at every z
     * @param  float  $x  the middle across the motorcycle
     * @param  float  $half  half the thickness
     * @param  float  $edge  the length over which the front and rear ends thin out
     * @param  list<array<string, mixed>>  $zones  materials from the top to the underside; none for the material of the part
     * @param  list<float>  $cuts  Surfaces::cuts()
     */
    public static function pillow(Pieces $p, array $outline, float $x, float $half, float $edge, array $zones = [], array $cuts = []): void
    {
        $zs = array_column($outline, 1);
        [$first, $last] = [min($zs), max($zs)];
        $rows = [];
        $steps = 22;
        for ($i = 0; $i <= $steps; $i++) {
            $z = ($first + $last) / 2 - ($last - $first) / 2 * cos(M_PI * ($i === 0 ? 0.035 : ($i === $steps ? $steps - 0.035 : $i)) / $steps);
            $hits = [];
            foreach ($outline as $k => $a) {
                $b = $outline[($k + 1) % count($outline)];
                if (($a[1] - $z) * ($b[1] - $z) <= 0 && abs($b[1] - $a[1]) > 1e-9) {
                    $hits[] = $a[0] + ($b[0] - $a[0]) * ($z - $a[1]) / ($b[1] - $a[1]);
                }
            }
            if (count($hits) < 2 || max($hits) - min($hits) < 0.0008) {
                continue;
            }
            $left = min(1.0, min($z - $first, $last - $z) / $edge);
            $rows[] = ['at' => $z, 'half' => $half * max(0.12, sqrt(max(0.0, 1 - (1 - $left) ** 2))), 'top' => max($hits), 'bottom' => min($hits), 'centre' => $x, 'upper' => 4.2, 'lower' => 4.2];
        }
        self::banded($p, $rows, ['along' => 32, 'around' => 56], $zones, $cuts);
    }

    /**
     * @param  list<array<string, float>>  $rows  of a skin
     * @param  list<array<string, mixed>>  $zones
     * @param  list<float>  $cuts  the shares of the girth at which one zone gives way to the next (Surfaces::cuts())
     */
    public static function banded(Pieces $p, array $rows, array $options, array $zones, array $cuts): void
    {
        if ($zones === []) {
            $p->add(Shape::skin($rows, $options));

            return;
        }
        $cuts = [0.0, ...$cuts, 1.0];
        foreach ($zones as $i => $material) {
            $p->add(Shape::skin($rows, $options + ['band' => [$cuts[$i], $cuts[$i + 1]]]), $material);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $zones
     * @param  list<float>  $cuts  Surfaces::cuts()
     * @return list<array{0: float, 1: float, 2: array<string, mixed>}> the arcs about Z (0 up) each zone covers, from the top to the underside
     */
    public static function arcs(array $zones, array $cuts): array
    {
        $turns = array_map(static fn (float $cut): float => 180 * $cut, $cuts);
        $last = count($zones) - 1;
        $arcs = [[-$turns[0], $turns[0], $zones[0]]];
        for ($i = 1; $i < $last; $i++) {
            $arcs = [...$arcs, [$turns[$i - 1], $turns[$i], $zones[$i]], [-$turns[$i], -$turns[$i - 1], $zones[$i]]];
        }

        return [...$arcs, [$turns[$last - 1], 360 - $turns[$last - 1], $zones[$last]]];
    }
}
