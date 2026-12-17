<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/** Wheels, brakes, fork, swingarm, shock and final drive. Every recipe writes its pieces in the frame of the part and returns what it assumed. */
final class RunningGear
{
    /** @return list<string> */
    public static function wheel(PartFrame $f, Pieces $p, int $spokes): array
    {
        $axle = $f->point('axle') ?? throw new RuntimeException("Part {$f->id}: thiếu điểm axle để đặt hình bánh xe.");
        $radius = $f->size[1] / 2;
        if (abs($f->size[2] - $f->size[1]) > max(0.02, $f->size[1] * 0.03)) {
            throw new RuntimeException("Part {$f->id}: extent bánh xe không tròn trên mặt phẳng YZ.");
        }
        [$rim, $stated] = $f->rim($f->kind, $radius, $f->size[0]);
        if ($rim >= $radius || $rim <= 0 || $spokes > 96) {
            throw new RuntimeException("Part {$f->id}: bán kính vành hoặc số nan ngoài khả năng template.");
        }
        $h = $f->size[0] / 2;
        $s = $radius - $rim;
        $w = $p->set();
        $tyre = Surfaces::tread($f->surfaces->of('rubber') ?? Surfaces::plain('rubber', 'tyre rubber'));
        $half = self::curve([[$rim - 0.004, $h * 0.72], [$rim + $s * 0.12, $h * 0.86], [$rim + $s * 0.48, $h], [$rim + $s * 0.74, $h * 0.93], [$rim + $s * 0.9, $h * 0.72], [$rim + $s * 0.985, $h * 0.38], [$radius, 0.0]], 3, $radius, $h);
        $w->add(['type' => 'lathe', 'params' => ['profile' => [...$half, ...array_map(static fn (array $q): array => [$q[0], -$q[1]], array_reverse(array_slice($half, 0, -1)))], 'axis' => 'x', 'segments' => 120]], $tyre);

        $b = $h * 0.74;
        $side = [[$rim - 0.012, $b], [$rim - 0.002, $b + 0.004], [$rim + 0.007, $b + 0.004], [$rim + 0.007, $b - 0.003], [$rim - 0.004, $b - 0.008], [$rim - 0.022, $b * 0.6]];
        $mirror = static fn (array $points): array => array_map(static fn (array $q): array => [$q[0], -$q[1]], array_reverse($points));
        $w->add(Shape::turned([...$side, ...$mirror($side), [$rim - 0.03, -$b * 0.6], [$rim - 0.03, $b * 0.6], $side[0]], 'x', 96));
        $trim = $f->surfaces->trim();
        $bare = Surfaces::bare();
        // A wheel with open spokes shows its trim on the lip of the rim; on a closed one only the cap of the hub is trim.
        $lip = $spokes > 0 ? ($trim ?? $bare) : $bare;
        $deep = $spokes > 0 && $trim !== null ? 0.013 : 0.004;
        foreach ([1, -1] as $k) {
            $w->add(Shape::turned([[$rim - $deep, $k * ($b + 0.0045)], [$rim + 0.002, $k * ($b + 0.0058)], [$rim + 0.0075, $k * ($b + 0.0045)]], 'x', 96), $lip);
        }

        $hub = $radius * 0.14;
        $reach = min($h * 0.62, 0.075);
        $outer = $rim - 0.028;
        $notes = [];
        if ($spokes === 0) {
            $face = self::curve([[$radius * 0.1, $reach], [$radius * 0.2, $h * 0.56], [$rim * 0.45, $h * 0.43], [$rim * 0.75, $h * 0.38], [$outer + 0.004, $h * 0.3]], 4, $outer + 0.004, $h);
            $w->add(Shape::turned([[0.0, $reach], ...$face, ...array_map(static fn (array $q): array => [$q[0], -$q[1]], array_reverse($face)), [0.0, -$reach]], 'x', 96));
            foreach ([1, -1] as $k) {
                foreach ([0.48, 0.78] as $share) {
                    $at = $share < 0.6 ? 0.425 : 0.37;
                    $w->add(Shape::ring($rim * $share, 0.0014, 'x', 72, $k * $h * $at), $bare);
                }
            }
            $notes[] = 'The design counts no spokes or openings: a closed spun disc fills the rim.';
        } elseif ($spokes > 24) {
            foreach ([1, -1] as $k) {
                $each = intdiv($spokes + ($k > 0 ? 1 : 0), 2);
                $step = 360 / $each;
                $lean = 0.42 * $k;
                $w->add(Shape::repeat(Shape::rod([$k * $reach * 0.7, $hub * 0.95, 0.0], [0.0, ($rim - 0.022) * cos($lean), ($rim - 0.022) * sin($lean)], 0.0019, 8), $each, 'x', $step, [0.0, 0.0, 0.0], Shape::pose([0.0, 0.0, 0.0], [$k > 0 ? 0.0 : $step / 2, 0.0, 0.0])), $bare);
            }
        } else {
            $twin = $spokes <= 12;
            $middle = ($hub + $outer) / 2;
            $wide = min(0.024, M_PI * $radius * 0.24 / $spokes) * ($twin ? 0.5 : 0.9);
            $leaf = Shape::plate(Shape::rounded([[$hub * 0.75, -$wide], [$hub * 0.75, $wide], [$middle, $wide * 0.6], [$outer, $wide * 0.9], [$outer, -$wide * 0.9], [$middle, -$wide * 0.6]], [0.0, 0.0, 0.06, 0.0, 0.0, 0.06], 4), min(0.026, $h * 0.4), 'yz', min(0.004, $wide * 0.35));
            foreach ($twin ? [1, -1] : [0] as $k) {
                $w->add(Shape::repeat($leaf, $spokes, 'x', 360 / $spokes, [0.0, 0.0, 0.0], Shape::pose([0.0, 0.0, 0.0], [$k * min(9.0, 78 / $spokes), 0.0, 0.0])));
            }
        }
        if ($spokes > 0) {
            $w->add(Shape::turned([[0.0, $reach], [$radius * 0.07, $reach], [$radius * 0.085, $reach - 0.006], [$radius * 0.095, $reach * 0.5], [$hub, $reach * 0.35], [$hub, -$reach * 0.35], [$radius * 0.095, -$reach * 0.5], [$radius * 0.085, -$reach + 0.006], [$radius * 0.07, -$reach], [0.0, -$reach]], 'x', 48));
        }
        foreach ([1, -1] as $k) {
            $w->add(Shape::turned([[$radius * 0.066, $k * $reach], [$radius * 0.062, $k * ($reach + 0.004)], [$radius * 0.04, $k * ($reach + 0.0075)], [0.0, $k * ($reach + 0.009)]], 'x', 36), $trim ?? $bare);
        }
        $p->place($w, $axle);

        return [...$notes, 'Wheel: tyre, rim, hub and spokes are pieces of their own, centred on the axle; the count of the design is drawn as plain even spokes, a shape of the openings given in words is not read.', ...($stated ? [] : ['Rim radius = .7 × outer radius because no structured rim size was supplied.'])];
    }

    /** @return list<string> */
    public static function brake(PartFrame $f, Pieces $p): array
    {
        $wheel = $f->wheel($f->kind === 'front_brake' ? 'front_wheel' : 'rear_wheel');
        $given = $f->point('disc') ?? $f->point('rotor');
        $centre = $wheel['axle'] ?? $given ?? [0.0, 0.0, 0.0];
        $face = min($f->max[1] - $centre[1], $centre[1] - $f->min[1], $f->max[2] - $centre[2], $centre[2] - $f->min[2]);
        if ($face <= 0.02) {
            throw new RuntimeException("Part {$f->id}: điểm tâm nằm ngoài extent; template không dựng được hình tròn quanh nó.");
        }
        $radius = min($face * 0.985, $wheel === null ? INF : $wheel['rim'] - 0.028);
        $notes = [];
        $slabs = [];
        if ($wheel !== null) {
            foreach ([[$f->min[0], min($wheel['axle'][0] - $wheel['half'], $f->max[0])], [max($wheel['axle'][0] + $wheel['half'], $f->min[0]), $f->max[0]]] as $i => [$from, $to]) {
                if ($to - $from >= 0.004) {
                    // The disc stands near the wheel, the caliper has the rest of the slab.
                    $slabs[] = $i === 0 ? $to - min(0.014, ($to - $from) * 0.35) : $from + min(0.014, ($to - $from) * 0.35);
                }
            }
            $notes[] = "Brake discs: one on each side where the extent of the brake reaches past the side of wheel {$wheel['id']} (".count($slabs).' here), centred on its axle, about which the part turns.';
        }
        if ($given !== null) {
            $slabs = count($slabs) > 1 ? [-abs($given[0]), abs($given[0])] : [$given[0]];
            $notes[] = 'The disc stands at the disc point of the design across the motorcycle.';
        }
        $disc = $f->surfaces->of('stainless', 'iron', 'steel', 'chrome') ?? $f->surfaces->first();
        $body = $f->surfaces->notOf(1) ?? $f->surfaces->of('aluminium') ?? $f->surfaces->first();
        $carrier = Surfaces::plain('aluminium', 'disc carrier', ['color' => '#4A4D52', 'metalness' => 0.9]);
        $star = []; // ten arms that carry the ring
        for ($k = 0; $k < 10; $k++) {
            foreach ([[-4.5, 0.69], [4.5, 0.69], [10.0, 0.5], [26.0, 0.5]] as [$turn, $share]) {
                $star[] = [$radius * $share * cos(deg2rad(36 * $k + $turn)), $radius * $share * sin(deg2rad(36 * $k + $turn))];
            }
        }
        // The corner of the extent with the most room beside the axle: behind a front wheel and ahead of a rear one when both are alike.
        $ahead = $f->max[2] - $centre[2];
        $behind = $centre[2] - $f->min[2];
        $turn = abs($ahead - $behind) < 0.002 ? ($f->kind === 'front_brake' ? -45.0 : 45.0) : ($ahead > $behind ? 45.0 : -45.0);
        foreach ($slabs === [] ? [0.0] : $slabs as $x) {
            $at = [$x, $centre[1], $centre[2]];
            $side = $x >= $f->centreline() ? 1 : -1;
            $p->add(Shape::rotor($radius, $radius * 0.66, 0.005, 30, 3, $radius * 0.021), $disc, $at);
            $p->add(Shape::plate(Shape::rounded($star, 0.005, 1), 0.004, 'yz', 0.0008, [Shape::circle(0.0, 0.0, $radius * 0.22, 28)], 1), $carrier, $at);
            $p->add(Shape::boltCircle(10, $radius * 0.675, 0.0052, 'x', $side, $side * 0.002), Surfaces::bare(), $at);
            $thick = max(0.008, min(0.021, $f->max[0] - 0.001 - $x, $x - $f->min[0] - 0.001));
            $caliper = $p->set();
            $grip = Shape::rounded([[$radius * 0.72, -$radius * 0.17], [$radius * 0.72, $radius * 0.17], [$radius * 0.9, $radius * 0.215], [$radius * 1.1, $radius * 0.19], [$radius * 1.1, -$radius * 0.19], [$radius * 0.9, -$radius * 0.215]], 0.011);
            foreach ([1, -1] as $k) {
                $caliper->add(Shape::plate($grip, $thick - 0.0035, 'yz', 0.004), $body, [$k * ($thick + 0.0035) / 2, 0.0, 0.0]);
            }
            $caliper->add(Shape::plate(Shape::rounded([[$radius * 1.025, -$radius * 0.15], [$radius * 1.025, $radius * 0.15], [$radius * 1.095, $radius * 0.15], [$radius * 1.095, -$radius * 0.15]], 0.004), 0.011, 'yz', 0.0012), $body);
            foreach ([-0.095, 0.095] as $v) {
                $caliper->add(Shape::turned([[0.0, $side * $thick], [0.0125, $side * $thick], [0.0125, $side * ($thick - 0.0008)]], 'x', 24), $carrier, [$side * 0.0002, $radius * 0.865, $radius * $v]);
                $caliper->add(Shape::bolt(0.005, 'x', $side), Surfaces::bare(), [$side * ($thick - 0.0035), $radius * 1.04, $radius * $v * 1.55]);
            }
            $p->place($caliper, $at, [$turn, 0.0, 0.0], ['still']);
        }
        $notes[] = 'Each disc has a caliper at the corner of the extent with the most room beside the axle; the caliper stays still while the wheel turns. Where the design words place it otherwise is not read.';

        return $notes;
    }

    /** @return list<string> */
    public static function fork(PartFrame $f, Pieces $p): array
    {
        $wheel = $f->wheel('front_wheel');
        $axle = $f->point('axle') ?? $wheel['axle'] ?? [0.0, $f->min[1] * 0.85, $f->max[2] * 0.85];
        $axle = [$f->centreline(), $axle[1], $axle[2]];
        $rake = deg2rad($f->rake());
        $up = [0.0, cos($rake), -sin($rake)];
        $ahead = [0.0, sin($rake), cos($rake)];
        $wide = $f->max[0] - $f->centreline();
        $zones = $f->surfaces->zones();
        $steel = $f->surfaces->of('steel', 'stainless', 'chrome');
        // Two or more surfaces, one of them steel: polished tubes in lowers of their own. One surface: the thick tube is above, the slider below.
        $lowers = $f->surfaces->count() > 1 && $steel !== null;
        $thick = min($zones !== [] ? 0.035 : 0.029, $wide * 0.24);
        $thin = $thick * ($zones !== [] ? 0.62 : 0.72);
        $track = max(0.02, min($wide - $thick - 0.004, max(($wheel['half'] ?? 0.06) + 0.012, $wide * 0.72) + $thick));
        $length = min(($f->max[1] - $thick - 0.004 - $axle[1]) / cos($rake), ($axle[2] - $f->min[2] - $thick - 0.004) / sin($rake));
        $on = static fn (float $x, float $t, float $o = 0.0): array => [$axle[0] + $x, $axle[1] + $up[1] * $t + $ahead[1] * $o, $axle[2] + $up[2] * $t + $ahead[2] * $o];
        $turn = Shape::aim($up);
        $main = $f->surfaces->first();
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $cast = $lowers ? ($f->surfaces->notOf(0, 'steel', 'stainless', 'chrome') ?? $main) : $main;
        $lug = max(0.012, min($thick, $f->room([0.0, $axle[1], $axle[2]]) - 0.002));
        foreach ([1, -1] as $k) {
            $x = $k * $track;
            if ($lowers) {
                $end = $length * 0.47;
                $p->add(Shape::rod($on($x, $end * 0.8), $on($x, $length), $thin, 32), $steel);
                $sleeve = static fn (float $from, float $to, bool $top): array => Shape::turned([[0.0, $from], [$thick * ($from <= 0.0 ? 0.78 : 1.0), $from], [$thick, $from + min(0.03, ($to - $from) * 0.4)], [$thick, $to - ($top ? 0.008 : 0.0)], [$thick * ($top ? 0.88 : 1.0), $to], [0.0, $to]], 'y', 40);
                $cuts = [0.0, ...$f->surfaces->cuts(), 1.0];
                foreach ($zones === [] ? [$cast] : $zones as $i => $material) {
                    [$to, $from] = $zones === [] ? [1.0, 0.0] : [1 - $cuts[$i], 1 - $cuts[$i + 1]];
                    $p->add($sleeve($end * $from, $end * $to, $i === 0), $material, $on($x, 0.0), $turn);
                }
                $p->add(Shape::turned([[$thin + 0.0005, $end - 0.002], [$thick * 0.9, $end], [$thick * 0.86, $end + 0.008], [$thin + 0.0005, $end + 0.011]], 'y', 32), $dark, $on($x, 0.0), $turn);
            } else {
                $p->add(Shape::rod($on($x, 0.0), $on($x, $length * 0.52), $thin, 32), $bare);
                $p->add(Shape::turned([[0.0, $length * 0.46], [$thick * 0.93, $length * 0.46], [$thick, $length * 0.475], [$thick, $length * 0.985], [$thick * 0.9, $length], [0.0, $length]], 'y', 40), $main, $on($x, 0.0), $turn);
                $p->add(Shape::turned([[$thin, $length * 0.44], [$thick * 1.04, $length * 0.443], [$thick * 1.04, $length * 0.462], [$thick * 0.9, $length * 0.466]], 'y', 32), $dark, $on($x, 0.0), $turn);
                $p->add(Shape::turned([[0.0, 0.0], [$lug, 0.0], [$lug, 0.035], [$thin * 1.16, 0.07], [$thin * 1.1, 0.1], [$thin, 0.102]], 'y', 32), $main, $on($x, 0.0), $turn);
            }
            $p->add(Shape::turned([[0.0, $length - 0.002], [$thin * 0.95, $length - 0.002], [$thin * 0.95, $length + 0.0022], [$thin * 0.6, $length + 0.003], [0.0, $length + 0.003]], 'y', 24), $bare, $on($x, 0.0), $turn);
            $p->add(Shape::turned([[0.0, -$thick * 0.85], [$lug, -$thick * 0.85], [$lug, $thick * 0.85], [0.0, $thick * 0.85]], 'x', 28), $cast, $on($x, 0.0));
            $cap = min($x * $k + $thick, $wide - 0.001);
            $p->add(Shape::turned([[0.0, 0.0], [0.013, 0.0], [0.013, 0.003], [0.009, 0.004], [0.0, 0.004]], 'x', 6), $bare, [$axle[0] + $k * ($cap - 0.004), $axle[1], $axle[2]], $k > 0 ? [0.0, 0.0, 0.0] : [0.0, 180.0, 0.0]);
        }
        $p->add(Shape::rod($on(-$track, 0.0), $on($track, 0.0), min(0.0095, $lug * 0.6), 20), $bare);
        $head = $f->joint('frame') ?? $f->pointOf('frame', 'steering', 'head');
        $stem = $head === null ? 0.0 : max(-0.075, min(0.04, Vec::dot(Vec::less($head, $axle), $ahead)));
        $low = max($length * 0.7, ($wheel['radius'] ?? 0.3) + 0.05);
        $high = $length * 0.955;
        $stem = max($stem, ($f->min[2] + 0.028 - $axle[2] - $up[2] * $high) / $ahead[2]);
        $low = $low > $high - 0.05 ? $high - 0.05 : $low;
        $span = min($track + $thick + 0.009, $wide - 0.001);
        $grip = $thick + 0.009;
        $plate = Shape::rounded([[-$span, -$grip], [-$track * 0.45, -$grip * 0.75 + min(0.0, $stem)], [$track * 0.45, -$grip * 0.75 + min(0.0, $stem)], [$span, -$grip], [$span, $grip], [$track * 0.4, $grip * 0.72 + max(0.0, $stem)], [-$track * 0.4, $grip * 0.72 + max(0.0, $stem)], [-$span, $grip]], [0.02, 0.03, 0.03, 0.02, 0.02, 0.03, 0.03, 0.02]);
        foreach ([$low, $high] as $t) {
            $p->add(Shape::plate($plate, $t === $low ? 0.034 : 0.024, 'xz', 0.004), $zones !== [] ? $dark : ($lowers ? $cast : $main), $on(0.0, $t), $turn);
            foreach ([1, -1] as $k) {
                $p->add(Shape::bolt(0.0055, 'z'), $bare, $on($k * ($track - $thick - 0.006), $t, $grip * 0.78), [-rad2deg($rake), 0.0, 0.0]);
            }
        }
        $p->add(Shape::rod($on(0.0, $low, $stem), $on(0.0, $high, $stem), 0.019, 24), $dark);
        $p->add(Shape::turned([[0.0, $high + 0.011], [0.017, $high + 0.011], [0.017, $high + 0.0145], [0.0, $high + 0.0155]], 'y', 6), $bare, $on(0.0, 0.0, $stem), $turn);

        return ['Fork: two legs from the axle along the rake of the design, as long as the extent allows, held by two clamps and a stem; '.($lowers ? 'polished tubes in lowers, as the design lists a steel surface beside another.' : 'the thick tube is above, as the design lists one surface.')];
    }

    /** @return list<string> */
    public static function swingarm(PartFrame $f, Pieces $p): array
    {
        $wheel = $f->wheel('rear_wheel');
        $mid = $f->centreline();
        $pivot = $f->point('pivot') ?? $f->joint('frame') ?? [$mid, 0.0, $f->max[2] * 0.9];
        $axle = $f->point('axle') ?? $wheel['axle'] ?? [$mid, 0.0, $f->min[2] * 0.85];
        $wide = $f->max[0] - $mid;
        $depth = min(0.036, $wide * 0.22);
        $x = $wide - $depth / 2 - 0.008;
        $along = static fn (float $t): array => Vec::mix($pivot, $axle, $t);
        $hold = static fn (float $y, float $z): array => [max($f->min[1] + 0.002, min($f->max[1] - 0.002, $y)), max($f->min[2] + 0.001, min($f->max[2] - 0.001, $z))];
        $tall = min(0.034, $f->size[1] * 0.2);
        $upper = [];
        $lower = [];
        foreach ([[-0.03, 0.85], [0.12, 1.0], [0.45, 0.78], [0.8, 0.68], [0.95, 0.85]] as [$t, $share]) {
            $at = $along($t);
            $upper[] = $hold($at[1] + $tall * $share, $at[2]);
            $lower[] = $hold($at[1] - $tall * $share, $at[2]);
        }
        $tail = $hold($axle[1] + $tall * 0.75, $axle[2] - 0.036);
        $foot = $hold($axle[1] - $tall * 0.75, $axle[2] - 0.036);
        $outline = Shape::rounded([...$upper, $tail, $foot, ...array_reverse($lower)], 0.022, 4);
        $bare = Surfaces::bare();
        // A pivot or an axle at the face of the extent has room for little round it.
        $fits = static fn (array $at, float $radius): float => max(0.008, min($radius, $f->room([$mid, $at[1], $at[2]]) - 0.001));
        $nut = $fits($axle, 0.024);
        $cap = $fits($pivot, 0.02);
        foreach ([1, -1] as $k) {
            $p->add(Shape::plate($outline, $depth, 'yz', 0.007, [], 4), null, [$mid + $k * $x, 0.0, 0.0]);
            $p->add(Shape::turned([[0.0, 0.0], [$nut, 0.0], [$nut, 0.004], [$nut * 0.67, 0.005], [$nut * 0.67, 0.0075], [0.0, 0.0075]], 'x', 6), $bare, [$mid + $k * ($x + $depth / 2), $axle[1], $axle[2]], $k > 0 ? [0.0, 0.0, 0.0] : [0.0, 180.0, 0.0]);
            $p->add(Shape::turned([[0.0, 0.0], [$cap, 0.0], [$cap, 0.005], [0.0, 0.006]], 'x', 24), $bare, [$mid + $k * ($x + $depth / 2), $pivot[1], $pivot[2]], $k > 0 ? [0.0, 0.0, 0.0] : [0.0, 180.0, 0.0]);
        }
        $p->add(Shape::rod([$mid - $x, $pivot[1], $pivot[2]], [$mid + $x, $pivot[1], $pivot[2]], $fits($pivot, 0.024), 28));
        $p->add(Shape::rod([$mid - $x, $axle[1], $axle[2]], [$mid + $x, $axle[1], $axle[2]], min(0.011, $nut), 20), $bare);
        $brace = $axle[2] + ($wheel['radius'] ?? 0.33) + 0.032;
        if ($brace < $pivot[2] - 0.05) {
            $t = ($brace - $pivot[2]) / ($axle[2] - $pivot[2]);
            $at = $along($t);
            $p->add(Shape::rod([$mid - $x, $at[1], $at[2]], [$mid + $x, $at[1], $at[2]], 0.019, 24));
        }
        $shock = $f->joint('rear_suspension');
        if ($shock !== null && $f->room($shock) > 0.004) {
            foreach ([1, -1] as $k) {
                $p->add(Shape::plate(Shape::rounded([[$shock[1] - 0.016, $shock[2] - 0.02], [$shock[1] + 0.016, $shock[2] - 0.014], [$shock[1] + 0.016, $shock[2] + 0.014], [$shock[1] - 0.016, $shock[2] + 0.02]], 0.008), 0.007, 'yz', 0.001), null, [$shock[0] + $k * 0.021, 0.0, 0.0]);
            }
            $p->add(Shape::rod([$mid - $x, $shock[1] - 0.004, $shock[2]], [$mid + $x, $shock[1] - 0.004, $shock[2]], 0.011, 16));
        }

        return ['Swingarm: two arms against the sides of the extent from the pivot to the axle, a tube at the pivot and a brace ahead of the tyre.'];
    }

    /** @return list<string> */
    public static function shock(PartFrame $f, Pieces $p): array
    {
        $given = array_values(array_map(static fn (array $j): array => $j['at'], array_filter($f->joints, static fn (array $j): bool => $j['inside'])));
        usort($given, static fn (array $a, array $b): int => [$b[2], $b[1], $b[0]] <=> [$a[2], $a[1], $a[0]]);
        if (count($given) > 1 && Vec::distance($given[0], $given[count($given) - 1]) <= 0.05) {
            $given = [$given[0]];
        }
        $mid = $f->centreline();
        $corners = [[$mid, $f->size[1] * 0.28, $f->size[2] * 0.38], [$mid, -$f->size[1] * 0.28, -$f->size[2] * 0.38]];
        [$ends, $note] = match (true) {
            $given === [] => [$corners, 'No joint with coordinates in the design: the shock lies on the diagonal of its extent.'],
            count($given) > 1 => [[$given[0], $given[count($given) - 1]], 'The shock runs between the two joints the design gives it (the two furthest apart along the motorcycle).'],
            default => [[$given[0], Vec::distance($given[0], $corners[0]) >= Vec::distance($given[0], $corners[1]) ? $corners[0] : $corners[1]], 'The design gives the shock one joint: it runs from that joint to the far corner of its extent.'],
        };
        $length = Vec::distance($ends[0], $ends[1]);
        $direction = Vec::unit(Vec::less($ends[1], $ends[0]));
        $turn = Shape::aim($direction);
        $room = min(array_map(static fn (float $t): float => $f->room(Vec::mix($ends[0], $ends[1], $t)), [0.2, 0.35, 0.5, 0.65, 0.8]));
        $coil = max(0.012, min(0.046, $room * 0.96, $length * 0.22));
        $wire = $coil * 0.15;
        $body = $coil - 2 * $wire - 0.001;
        $eye = max(0.006, min($coil * 0.55, $f->room($ends[0]) - 0.001, $f->room($ends[1]) - 0.001));
        $at = $ends[0];
        $main = $f->surfaces->first();
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $p->add(Shape::turned([[0.0, $length * 0.06], [$body * 0.7, $length * 0.06], [$body, $length * 0.1], [$body, $length * 0.5], [$body * 0.86, $length * 0.53], [0.0, $length * 0.53]], 'y', 32), $main, $at, $turn);
        $p->add(Shape::turned([[0.0, $length * 0.5], [$body * 0.42, $length * 0.5], [$body * 0.42, $length * 0.94], [0.0, $length * 0.94]], 'y', 24), $bare, $at, $turn);
        foreach ([0.14, 0.86] as $t) {
            $p->add(Shape::turned([[0.0, $length * $t - 0.0035], [$coil * 0.98, $length * $t - 0.0035], [$coil * 0.98, $length * $t + 0.0035], [0.0, $length * $t + 0.0035]], 'y', 36), $main, $at, $turn);
        }
        $spring = $length * 0.72 - 0.007;
        $p->add(Shape::coil($coil - $wire, $wire, max(4.0, min(9.0, round($spring / ($wire * 3.6), 1))), $spring), $dark, Vec::mix($ends[0], $ends[1], 0.5), $turn);
        foreach ($ends as $end) {
            $p->add(Shape::turned([[$eye * 0.42, -$eye * 0.8], [$eye, -$eye * 0.8], [$eye, $eye * 0.8], [$eye * 0.42, $eye * 0.8], [$eye * 0.42, -$eye * 0.8]], 'x', 24), $main, $end);
            $p->add(Shape::rod([$end[0] - $eye * 1.15, $end[1], $end[2]], [$end[0] + $eye * 1.15, $end[1], $end[2]], $eye * 0.4, 12), $bare);
        }
        $p->add(Shape::rod($ends[0], Vec::mix($ends[0], $ends[1], 0.1), $eye * 0.6, 16), $main);
        $p->add(Shape::rod(Vec::mix($ends[0], $ends[1], 0.9), $ends[1], $eye * 0.6, 16), $main);

        return [$note.' Damper, rod, spring and an eye at each end; their radius is limited by the extent.'];
    }

    /** @return list<string> */
    public static function drive(PartFrame $f, Pieces $p): array
    {
        $wheel = $f->wheel('rear_wheel');
        $gear = $f->joint('transmission', 'engine', 'primary_drive');
        $rear = $wheel !== null ? [$wheel['axle'][1], $wheel['axle'][2]] : [0.0, $f->min[2] + $f->size[1] / 2];
        $space = static fn (float $y, float $z): float => min($f->max[1] - $y, $y - $f->min[1], $f->max[2] - $z, $z - $f->min[2]);
        $big = min($space($rear[0], $rear[1]), 0.125) - 0.004;
        if ($big < 0.02) {
            $rear = [0.0, $f->min[2] + $f->size[1] / 2];
            $big = $f->size[1] / 2 - 0.004;
        }
        $small = min($big * 0.55, 0.055);
        $front = [$gear !== null ? max($f->min[1] + $small + 0.003, min($f->max[1] - $small - 0.003, $gear[1])) : $rear[0], $f->max[2] - $small - 0.003];
        $width = min(0.028, $f->size[0] * 0.5);
        $rubber = $f->surfaces->of('rubber') ?? Surfaces::plain('rubber', 'drive belt');
        $metal = $f->surfaces->of('aluminium', 'steel', 'stainless', 'titanium') ?? Surfaces::plain('aluminium', 'drive pulley');
        $outer = Shape::hull([$rear[0], $rear[1], $big], [$front[0], $front[1], $small], 24);
        $inner = Shape::hull([$rear[0], $rear[1], $big - 0.0055], [$front[0], $front[1], $small - 0.0055], 24);
        $p->add(Shape::plate($outer, $width, 'yz', 0.001, [$inner], 1), $rubber);
        $side = -$f->centreline() >= 0 ? 1 : -1;
        foreach ([[$rear, $big], [$front, $small]] as $i => [$at, $radius]) {
            $r = $radius - 0.006;
            $p->add(Shape::turned([[$r * 0.8, -$width * 0.54], [$r, -$width * 0.54], [$r, $width * 0.54], [$r * 0.8, $width * 0.54], [$r * 0.8, -$width * 0.54]], 'x', 64), $metal, [0.0, $at[0], $at[1]]);
            if ($i === 0) {
                $arm = Shape::plate(Shape::rounded([[$r * 0.24, -$r * 0.11], [$r * 0.24, $r * 0.11], [$r * 0.84, $r * 0.075], [$r * 0.84, -$r * 0.075]], 0.004), $width * 0.5, 'yz', 0.002);
                $p->add(Shape::repeat($arm, 7, 'x', 360 / 7), $metal, [0.0, $at[0], $at[1]]);
            }
            $hub = $i === 0 ? $r * 0.32 : $r * 0.84;
            $p->add(Shape::turned([[0.0, -$width * 0.4], [$hub, -$width * 0.4], [$hub, $width * 0.4], [$hub * 0.8, $width * 0.5], [0.0, $width * 0.5]], 'x', 36), $metal, [0.0, $at[0], $at[1]], $side > 0 ? [0.0, 0.0, 0.0] : [0.0, 180.0, 0.0]);
            $p->add(Shape::boltCircle($i === 0 ? 5 : 6, $hub * 0.66, 0.0042, 'x', $side, $side * $width * ($i === 0 ? 0.5 : 0.5)), Surfaces::bare(), [0.0, $at[0], $at[1]]);
        }

        return ['Final drive: a belt around two pulleys in the middle of the extent across the motorcycle; the rear pulley turns about the rear axle and is as large as the nearest face of the extent allows, the front one stands at the front of the extent.'];
    }

    /**
     * A Catmull-Rom curve through [radius, height] points, held inside a radius and a height.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function curve(array $points, int $steps, float $radius, float $height): array
    {
        $out = [];
        $last = count($points) - 1;
        for ($i = 0; $i < $last; $i++) {
            [$a, $b, $c, $d] = [$points[max(0, $i - 1)], $points[$i], $points[$i + 1], $points[min($last, $i + 2)]];
            for ($k = 0; $k < $steps; $k++) {
                $t = $k / $steps;
                $point = [];
                foreach ([0, 1] as $n) {
                    $point[] = 0.5 * (2 * $b[$n] + ($c[$n] - $a[$n]) * $t + (2 * $a[$n] - 5 * $b[$n] + 4 * $c[$n] - $d[$n]) * $t ** 2 + (3 * $b[$n] - $a[$n] - 3 * $c[$n] + $d[$n]) * $t ** 3);
                }
                $out[] = [max(0.0, min($radius, $point[0])), max(-$height, min($height, $point[1]))];
            }
        }
        $out[] = $points[$last];

        return $out;
    }
}
