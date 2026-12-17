<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/** Frame, handlebar, controls, mirrors and side stand. Every recipe writes its pieces in the frame of the part and returns what it assumed. */
final class Chassis
{
    /** @return list<string> */
    public static function frame(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $wide = min($f->max[0] - $mid, $mid - $f->min[0]);
        $r = min(0.0165, $wide * 0.14, $f->size[1] * 0.05);
        $thin = $r * 0.74;
        $bare = Surfaces::bare();
        $engine = $f->boxOf('engine');
        $tank = $f->boxOf('fuel_tank');
        $seat = $f->boxOf('seat');
        $tail = $f->boxOf('tail');
        $wheel = $f->wheel('rear_wheel');
        $hold = static fn (array $q, float $by): array => $f->inside($q, $by + 0.001);
        $head = $hold($f->point('steering') ?? $f->point('head') ?? $f->joint('front_suspension') ?? [$mid, $f->max[1] * 0.85, $f->max[2] * 0.9], 0.0);
        $pivot = $hold($f->point('pivot') ?? $f->joint('swingarm') ?? [$mid, $f->min[1] * 0.5, $f->min[2] * 0.2], 0.0);
        $rake = deg2rad($f->rake());
        $up = [0.0, cos($rake), -sin($rake)];
        $down = Vec::times($up, -1.0);
        $neck = min(0.034, max(0.014, $f->room($head) + 0.002));
        // The flat end of a leaning tube stands higher at its edge than in its middle.
        $above = min(0.07, $f->travel($head, $up, $neck * 1.1 * sin($rake) + 0.011));
        $below = max(0.07 - $above, min(0.16 - $above, $f->travel($head, $down, $neck)));
        $top = Vec::add($head, Vec::times($up, $above));
        $base = Vec::add($head, Vec::times($down, $below));
        $p->add(Shape::rod($base, $top, $neck, 32));
        foreach ([$base, Vec::mix($base, $top, 0.93)] as $at) {
            $p->add(Shape::rod($at, Vec::add($at, Vec::times($up, 0.009)), $neck * 1.1, 32), $bare);
        }

        $rail = min($wide - $r - 0.002, 0.135);
        $front = min($base[2] - 0.01, ($engine['max'][2] ?? $pivot[2] + 0.42) + $r + 0.012);
        $floor = $f->min[1] + $r + 0.001;
        $spine = $hold([$mid, ($tank['min'][1] ?? $head[1] - 0.06) + 0.012, $tank === null ? ($head[2] + $pivot[2]) / 2 : ($tank['min'][2] + $tank['max'][2]) / 2], 0.022);
        $rearTop = $hold([$mid, min($spine[1], ($seat['max'][1] ?? $spine[1]) - 0.03), ($seat['max'][2] ?? $pivot[2] + 0.02) + 0.01], 0.022);
        $p->add(Shape::pipe([Vec::mix($base, $top, 0.45), $spine, $rearTop], min(0.022, $r * 1.35), 0.09, 22));
        $track = min($wide - $thin - 0.002, max(0.085, ($wheel['half'] ?? 0.08) + $thin + 0.008));
        $under = ($seat['min'][1] ?? $rearTop[1]) - $thin - 0.006;
        $last = $f->min[2] + $thin + 0.004;
        $fender = $f->joint('rear_fender');
        $end = match (true) {
            $tail !== null && $tail['max'][2] > $last => $tail['min'][1] - $thin - 0.004,
            $fender !== null => $fender[1],
            default => $under + 0.03,
        };
        foreach ([1, -1] as $k) {
            $side = static fn (float $x, float $y, float $z) => [$mid + $k * $x, $y, $z];
            $foot = $side($rail, $pivot[1], $pivot[2]);
            $p->add(Shape::pipe([
                $hold(Vec::add(Vec::mix($base, $top, 0.12), [$k * $neck * 0.5, 0.0, 0.0]), $r), $hold($side($rail * 0.62, $base[1] - 0.13, ($base[2] + $front) / 2 + 0.01), $r), $hold($side($rail, ($base[1] + $floor) / 2 - 0.05, $front), $r),
                $hold($side($rail, $floor + 0.05, $front - 0.012), $r), $hold($side($rail, $floor, $front - 0.085), $r), $hold($side($rail, $floor, $pivot[2] + 0.09), $r), $foot,
            ], $r, 0.07, 18));
            $p->add(Shape::pipe([$hold(Vec::add($rearTop, [$k * 0.02, -0.004, 0.02]), $thin), $hold($side($rail * 0.8, ($rearTop[1] * 2 + $pivot[1]) / 3, ($rearTop[2] + $pivot[2]) / 2), $thin), $foot], $thin, 0.07, 16));
            $middle = $seat === null ? ($rearTop[2] + $last) / 2 : ($seat['min'][2] + $seat['max'][2]) / 2;
            $rails = [$hold(Vec::add($rearTop, [$k * 0.018, -0.006, 0.012]), $thin), $hold($side($track, $under, min($rearTop[2] - 0.05, $middle + 0.04)), $thin)];
            if ($seat !== null && $seat['min'][2] > $last + 0.06) {
                $rails[] = $hold($side($track, ($under * 2 + $end) / 3, $seat['min'][2] + 0.02), $thin);
            }
            $rails[] = $hold($side($track, $end, $last), $thin);
            $p->add(Shape::pipe($rails, $thin, 0.06, 16));
            $p->add(Shape::pipe([$foot, $hold($side(($rail + $track) / 2, ($pivot[1] + $under) / 2, $pivot[2] + ($middle - $pivot[2]) * 0.4 - 0.02), $thin), Vec::mix($rails[1], $rails[count($rails) - 1], 0.35)], $thin, 0.06, 16));
            $plate = Shape::rounded([[$pivot[1] - 0.055, $pivot[2] + 0.05], [$pivot[1] + 0.075, $pivot[2] + 0.035], [$pivot[1] + 0.075, $pivot[2] - 0.008], [$pivot[1] + 0.01, $pivot[2] - 0.036], [$pivot[1] - 0.04, $pivot[2] - 0.025]], 0.016);
            $plate = array_map(static fn (array $q): array => [max($f->min[1] + 0.001, min($f->max[1] - 0.001, $q[0])), max($f->min[2] + 0.001, min($f->max[2] - 0.001, $q[1]))], $plate);
            $p->add(Shape::plate($plate, min(0.011, ($wide - $rail) * 0.9), 'yz', 0.002), null, [$mid + $k * $rail, 0.0, 0.0]);
            $p->add(Shape::bolt(0.011, 'x', $k), $bare, [$mid + $k * ($rail + min(0.0055, ($wide - $rail) * 0.45)), $pivot[1], $pivot[2]]);
            $gusset = Shape::rounded([[$base[1] + 0.004, $base[2] + 0.004], [$base[1] + 0.07, $base[2] - 0.035], [$spine[1] - 0.004, $base[2] - 0.12], [$base[1] - 0.05, $base[2] - 0.045]], 0.012);
            if (abs($spine[1] - $base[1]) < 0.16) {
                $p->add(Shape::plate(array_map(static fn (array $q): array => [max($f->min[1], min($f->max[1], $q[0])), $q[1]], $gusset), 0.005, 'yz', 0.001), null, [$mid + $k * $neck * 0.7, 0.0, 0.0]);
            }
        }
        $cross = static fn (array $at, float $x, float $radius): array => Shape::rod([$mid - $x, $at[1], $at[2]], [$mid + $x, $at[1], $at[2]], $radius, 20);
        $p->add($cross($pivot, $rail, $r * 1.3));
        $p->add($cross([0.0, $floor, $front - 0.1], $rail, $thin));
        if (! $f->inWheel([$mid, $end, $last])) {
            $p->add($cross($hold([0.0, $end, $last], $thin), $track, $thin));
        }

        return ['Frame: a steering head along the rake, one spine under the tank, two cradle tubes around the engine to the swingarm pivot and two rails under the seat to the rear end of the extent; the run of the tubes is an assumption, the steering head and the pivot are the points of the design.'];
    }

    /**
     * The run of the left half of the handlebar, shared by the bar and by the controls on it, in the frame of the part asked for.
     *
     * @return array{end: list<float>, inner: list<float>, rise: list<float>, clamp: list<float>, yaw: float, ahead: float, own: bool} end: the outer end; inner: where the straight grip section ends; yaw: degrees the grip points back; ahead: the room before the grip for a lever
     */
    public static function bar(PartFrame $f): array
    {
        $bar = $f->boxOf('handlebar') ?? $f->boxOf('hand_controls');
        $hands = $f->boxOf('hand_controls') ?? $bar;
        $mid = $f->centreline();
        $grip = $f->pointOf('handlebar', 'grip', 'left') ?? $f->pointOf('hand_controls', 'grip', 'left') ?? [$mid + ($bar['max'][0] - $mid) * 0.9, $bar['min'][1] + ($bar['max'][1] - $bar['min'][1]) * 0.62, $bar['min'][2] + ($bar['max'][2] - $bar['min'][2]) * 0.35];
        $clamp = $f->jointOf('handlebar', 'front_suspension') ?? [$mid, $bar['min'][1] + 0.02, $bar['max'][2] - 0.03];
        $clamp = [$mid, max($bar['min'][1] + 0.0145, min($bar['max'][1] - 0.0145, $clamp[1])), max($bar['min'][2] + 0.0145, min($bar['max'][2] - 0.0145, $clamp[2]))];
        $end = max($grip[0] + 0.01, min($bar['max'][0], $hands['max'][0]) - 0.003);
        $room = min($hands['max'][2], $bar['max'][2] + 0.04) - $grip[2];
        $slope = max(0.04, min(0.25, ($room - 0.05) / 0.13));
        $inner = [max($mid + 0.11, $end - 0.15), $grip[1], $grip[2] + $slope * ($grip[0] - max($mid + 0.11, $end - 0.15))];
        $rise = [$mid + 0.075 + 0.28 * max(0.0, $inner[0] - $mid - 0.1), $clamp[1] + 0.78 * ($grip[1] - $clamp[1]), $clamp[2] + 0.1 * ($grip[2] - $clamp[2])];

        return ['end' => [$end, $grip[1], $grip[2] - $slope * ($end - $grip[0])], 'inner' => $inner, 'rise' => $rise, 'clamp' => [$mid + 0.052, $clamp[1], $clamp[2]], 'yaw' => rad2deg(atan($slope)), 'ahead' => $hands['max'][2] - $inner[2], 'own' => self::barHasGrips($f)];
    }

    /** @return bool whether the design makes the grips a surface of the handlebar: a second surface of the bar, while the controls list no rubber or leather */
    private static function barHasGrips(PartFrame $f): bool
    {
        $bars = $f->partsOf('handlebar');
        if ($bars === [] || (new Surfaces($f->part($bars[0]), $f->design, 'handlebar'))->count() < 2) {
            return false;
        }
        $hands = $f->partsOf('hand_controls');

        return $hands === [] || (new Surfaces($f->part($hands[0]), $f->design, 'hand_controls'))->of('rubber', 'leather', 'cloth') === null;
    }

    /** @return list<string> */
    public static function handlebar(PartFrame $f, Pieces $p): array
    {
        $run = self::bar($f);
        $mid = $f->centreline();
        $r = min(0.0127, $f->size[1] * 0.2);
        $left = array_map(static fn (array $q): array => $f->inside($q, $r + 0.0005), [$run['end'], $run['inner'], $run['rise'], $run['clamp']]);
        $p->add(Shape::pipe([...$left, ...array_map(static fn (array $q): array => $f->across($q), array_reverse($left))], $r, 0.075, 24));
        $bare = Surfaces::bare();
        $foot = $f->min[1] + 0.001;
        foreach ([1, -1] as $k) {
            $x = $mid + $k * 0.046;
            [$y, $z] = [$left[3][1], $left[3][2]];
            $p->add(Shape::rod([$x, $foot, $z], [$x, $y, $z], 0.0155, 24));
            $p->add(Shape::rod([$x - 0.0135, $y, $z], [$x + 0.0135, $y, $z], min(0.0215, $f->size[1] / 2 - 0.001, $f->room([$x, $y, $z]) - 0.001), 28));
            $p->add(Shape::bolt(0.0042, 'y'), $bare, [$x, min($f->max[1] - 0.004, $y + min(0.0205, $f->room([$x, $y, $z]) - 0.002)), $z]);
        }
        if ($run['own']) {
            $grip = $f->surfaces->of('rubber', 'leather', 'cloth') ?? $f->surfaces->notOf(1);
            foreach ([1, -1] as $k) {
                $at = $k > 0 ? $run['end'] : $f->across($run['end']);
                $p->place(self::grip($p, $k, $grip, $f->surfaces->trim() ?? $bare), $at, [0.0, $k * $run['yaw'], 0.0]);
            }
        }

        return ['Handlebar: one bent tube from the clamp on the fork through the grip points of the design, its bends an assumption, held by two risers.'.($run['own'] ? ' The grips are its second surface.' : '')];
    }

    /** @return Pieces a grip along X from the outer end (the origin) inwards, with rings where a hand holds it */
    private static function grip(Pieces $p, int $k, array $material, array $cap): Pieces
    {
        $set = $p->set();
        $x = static fn (float $t): float => -$k * $t;
        $set->add(Shape::turned([[0.0, $x(0.0)], [0.0145, $x(0.0)], [0.0165, $x(0.0025)], [0.0165, $x(0.009)], [0.0, $x(0.009)]], 'x', 32), $cap);
        $set->add(Shape::turned([[0.0, $x(0.009)], [0.0162, $x(0.009)], [0.017, $x(0.03)], [0.0174, $x(0.065)], [0.0168, $x(0.11)], [0.0168, $x(0.116)], [0.0195, $x(0.1175)], [0.0195, $x(0.122)], [0.0, $x(0.122)]], 'x', 36), $material);
        $set->add(Shape::repeat(Shape::ring(0.0169, 0.0014, 'x', 24, 0.0, 6), 13, 'x', 0.0, [-$k * 0.0078, 0.0, 0.0], Shape::pose([$x(0.015), 0.0, 0.0])), $material);

        return $set;
    }

    /** @return list<string> */
    public static function hands(PartFrame $f, Pieces $p): array
    {
        $run = self::bar($f);
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $trim = $f->surfaces->trim() ?? $bare;
        $grip = $f->surfaces->of('rubber', 'leather', 'cloth') ?? Surfaces::plain('rubber', 'grip rubber');
        $reach = max(0.026, min(0.054, $run['ahead'] - 0.007));
        $high = min(0.018, $f->size[1] * 0.3);
        foreach ([1, -1] as $k) {
            $set = $p->set();
            if (! $run['own']) {
                $set->place(self::grip($p, $k, $grip, $trim));
            }
            $x = static fn (float $t): float => -$k * $t;
            $set->add(Shape::block(0.028, $high * 2, 0.044, 'xy', 0.007, 0.005), $dark, [$x(0.14), -0.001, 0.0]);
            foreach ([0.006, -0.007] as $y) {
                $set->add(Shape::block(0.013, 0.008, 0.006, 'xy', 0.002, 0.001), $bare, [$x(0.14), $y, -0.0225]);
            }
            $set->add(Shape::turned([[0.013, $x(0.158)], [0.0185, $x(0.158)], [0.0185, $x(0.178)], [0.013, $x(0.178)], [0.013, $x(0.158)]], 'x', 28), null);
            $set->add(Shape::block(0.019, 0.02, $reach * 0.62, 'xy', 0.006, 0.003), null, [$x(0.168), -0.002, $reach * 0.38]);
            $set->add(Shape::turned([[0.0, -0.0125], [0.0052, -0.0125], [0.0052, 0.0105], [0.0, 0.0105]], 'y', 20), $trim, [$x(0.163), -0.002, $reach * 0.66]);
            $set->add(Shape::pipe([[$x(0.166), -0.003, $reach * 0.62], [$x(0.142), -0.004, $reach - 0.005], [$x(0.075), -0.006, $reach - 0.007], [$x(0.014), -0.006, $reach * 0.8]], 0.0046, 0.025, 14));
            $set->add(Shape::turned([[0.0, -0.0072], [0.0048, -0.0054], [0.0072, 0.0], [0.0048, 0.0054], [0.0, 0.0072]], 'y', 18), null, [$x(0.013), -0.006, $reach * 0.79]);
            $tank = min(0.02, $f->max[1] - $run['inner'][1] - 0.012);
            if ($tank > 0.008) {
                $set->add(Shape::block(0.036, 0.026, $tank, 'xz', 0.008, 0.003), $dark, [$x(0.172), 0.011 + $tank / 2, $reach * 0.34]);
                $set->add(Shape::block(0.0365, 0.0265, 0.0025, 'xz', 0.008, 0.0008), $bare, [$x(0.172), 0.0105 + $tank, $reach * 0.34]);
            }
            $p->place($set, $k > 0 ? $run['end'] : $f->across($run['end']), [0.0, $k * $run['yaw'], 0.0]);
        }

        return ['Hand controls: on each bar end '.($run['own'] ? '' : 'a grip, ').'a switch housing, a lever on its perch and a reservoir, along the line of the handlebar; sizes follow the template.'];
    }

    /** @return list<string> */
    public static function feet(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $bare = Surfaces::bare();
        $trim = $f->surfaces->trim() ?? $bare;
        $rubber = $f->surfaces->of('rubber') ?? Surfaces::plain('rubber', 'peg rubber');
        // A surface of its own for the pegs: the first of several.
        $peg = $f->surfaces->first();
        $arm = $f->surfaces->notOf(1, 'rubber', 'brass') ?? $peg;
        $wall = 0.0;
        foreach ($f->partsOf('frame', 'engine') as $id) {
            $wall = max($wall, $f->box($id)['max'][0] - $mid);
        }
        $ranks = ['frame' => 0, 'engine' => 1, 'swingarm' => 2];
        $joints = array_filter($f->joints, static fn (array $j): bool => $j['inside'] && isset($ranks[$j['kind']]));
        uasort($joints, static fn (array $a, array $b): int => $ranks[$a['kind']] <=> $ranks[$b['kind']]);
        $joint = array_values($joints)[0]['at'] ?? null;
        $made = [];
        $mirrored = false;
        foreach ([['left', 1], ['right', -1]] as [$name, $k]) {
            $at = $f->point('peg', $name) ?? $f->point('peg', 'footpeg', $name);
            if ($at === null) {
                $other = $f->point('peg', $name === 'left' ? 'right' : 'left');
                $at = $other !== null ? $f->across($other) : [$mid + $k * ($f->max[0] - $mid) * 0.82, 0.0, 0.0];
            }
            if (! $f->spansBothSides(0.05) && $k * ($f->max[0] + $f->min[0] - 2 * $mid) < 0) {
                continue;
            }
            $own = $joint;
            if ($joint !== null && $k * ($joint[0] - $mid) < -0.02) {
                $own = $f->across($joint);
                $mirrored = true;
            }
            $out = $k > 0 ? $f->max[0] - 0.002 : -$f->min[0] - 0.002;
            $out = min($out, $k * $at[0] + 0.062);
            $in = min($k * $at[0] - 0.055, max($own !== null ? $k * $own[0] + 0.004 : 0.0, $k * $mid + min($wall, 0.24) - 0.01));
            $in = max($in, $out - 0.17);
            $r = min(0.0135, $f->room([$mid, $at[1], $at[2]]) - 0.002);
            $x = static fn (float $t): float => $k * ($in + ($out - $in) * $t);
            $p->add(Shape::turned([[0.0, $x(0.0)], [$r * 0.95, $x(0.0)], [$r * 0.95, $x(0.2)], [$r * 0.7, $x(0.22)], [$r * 0.7, $x(0.94)], [0.0, $x(0.94)]], 'x', 24), $arm, [0.0, $at[1], $at[2]]);
            $p->add(Shape::repeat(Shape::turned([[$r * 0.6, -0.0026], [$r, -0.0026], [$r, 0.0026], [$r * 0.6, 0.0026]], 'x', 24), 10, 'x', 0.0, [$k * ($out - $in) * 0.072, 0.0, 0.0], Shape::pose([$x(0.26), $at[1], $at[2]])), $f->surfaces->count() > 1 || $f->surfaces->of('rubber') !== null ? $peg : $rubber);
            $p->add(Shape::turned([[0.0, $x(0.94)], [$r, $x(0.94)], [$r, $x(0.985)], [$r * 0.8, $x(1.0)], [0.0, $x(1.0)]], 'x', 24), $trim, [0.0, $at[1], $at[2]]);
            $root = $own !== null ? [$k * min($in, $k * $own[0] + 0.004), $own[1], $own[2]] : [$k * $in, min($f->max[1] - 0.02, $at[1] + $f->size[1] * 0.22), $at[2] - min(0.05, $f->size[2] * 0.2)];
            $root = $f->inside($root, 0.006);
            $spread = max(0.012, min(0.02, $f->size[1] * 0.18));
            $line = Vec::distance([0.0, $root[1], $root[2]], [0.0, $at[1], $at[2]]);
            if ($line > 0.02) {
                $p->add(Shape::plate(Shape::hull([$at[1], $at[2], $spread], [$root[1], $root[2], $spread * 0.85], 10), 0.011, 'yz', 0.002), $arm, [$k * ($in + 0.004), 0.0, 0.0]);
            }
            if (abs($k * $root[0] - $in) > 0.006 || $line > 0.02) {
                $p->add(Shape::rod([$k * min($in, $k * $root[0]), $root[1], $root[2]], [$k * ($in + 0.008), $root[1], $root[2]], 0.011, 18), $arm);
            }
            // The lever or the pedal ahead of the peg.
            $front = min($f->max[2] - 0.011, $at[2] + 0.135);
            if ($front - $at[2] > 0.045) {
                $y = min($f->max[1] - 0.012, $at[1] + 0.016);
                $base = $k * ($in + 0.016);
                $p->add(Shape::pipe([[$base, $at[1], $at[2]], [$base, $at[1] - 0.004, $at[2] + ($front - $at[2]) * 0.45], [$base, $y, $front]], 0.0058, 0.03, 14), $arm);
                if ($k > 0) {
                    $p->add(Shape::rod([$base, $y, $front], [$base + $k * 0.046, $y, $front], 0.0085, 20), $f->surfaces->of('rubber') ?? $rubber);
                } else {
                    $p->add(Shape::block(0.056, 0.032, 0.008, 'xz', 0.007, 0.002), $arm, [$base + $k * 0.026, $y, $front - 0.006]);
                }
            }
            $made[] = $name;
        }

        return ['Foot controls: on the '.implode(' and ', $made).' side a peg on a bracket with a lever or pedal ahead of it'.($joint !== null ? ', the bracket from the joint the design gives to its carrying part' : '; the design gives no joint to a carrying part, so the bracket starts beside the frame').($mirrored ? ', mirrored about the centreline on the side without a joint' : '').'.'];
    }

    /** @return list<string> */
    public static function mirror(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $both = $f->spansBothSides(0.1);
        $glass = ['color' => '#CFD6DC', 'roughness' => 0.04, 'metalness' => 1.0, 'label' => 'mirror glass', 'finish' => 'plain'];
        $given = array_values(array_filter($f->joints, static fn (array $j): bool => $j['inside']));
        usort($given, static fn (array $a, array $b): int => $a['at'][1] <=> $b['at'][1]);
        $tall = min(0.052, $f->size[1] * 0.4, $f->size[2] * 0.9);
        $broad = min($tall * 1.45, ($both ? $f->max[0] - $mid : $f->size[0] / 2) * 0.3, 0.075);
        $deep = min(0.026, $f->size[2] * 0.4);
        foreach ($both ? [1, -1] : [$f->max[0] + $f->min[0] >= 2 * $mid ? 1 : -1] as $k) {
            $edge = $k > 0 ? $f->max[0] : -$f->min[0];
            $head = [$k * ($edge - $broad - 0.003), $f->max[1] - $tall - 0.002, 0.0];
            $outline = [];
            for ($i = 0; $i < 48; $i++) {
                $turn = 2 * M_PI * $i / 48;
                $outline[] = [$broad * (cos($turn) <=> 0) * abs(cos($turn)) ** 0.8, $tall * (sin($turn) <=> 0) * abs(sin($turn)) ** 0.8];
            }
            $set = $p->set();
            $set->add(Shape::plate($outline, $deep, 'xy', $deep * 0.42, [], 5));
            $set->add(Shape::plate(array_map(static fn (array $q): array => [$q[0] * 0.86, $q[1] * 0.86], $outline), 0.002, 'xy', 0.0004, [], 1), $glass, [0.0, 0.0, -$deep / 2 - 0.0002]);
            $p->place($set, $head, [0.0, $k * 7.0, 0.0]);
            $foot = $given === [] ? [$k * ($edge - $broad * 1.9), $f->min[1] + 0.006, $deep] : ($k * ($given[0]['at'][0] - $mid) >= 0 ? $given[0]['at'] : $f->across($given[0]['at']));
            $low = [$head[0], $head[1] - $tall * 0.8, $head[2] + $deep * 0.2];
            $p->add(Shape::pipe([$foot, $f->inside([($foot[0] + $head[0]) / 2 + $k * 0.012, $foot[1] + ($low[1] - $foot[1]) * 0.35, $foot[2]], 0.006), $low], 0.0052, 0.02, 14));
            $p->add(Shape::turned([[0.0, -0.009], [0.0095, -0.009], [0.0105, 0.0], [0.0095, 0.009], [0.0, 0.009]], 'y', 20), null, $f->inside($foot, 0.0105));
        }

        return ['Mirrors: '.($both ? 'one on each side' : 'one').', an oval housing with its glass to the rear at the upper outer corner of the extent, on a stem from '.($given === [] ? 'the foot of the extent.' : 'the joint the design gives.')];
    }

    /** @return list<string> */
    public static function stand(PartFrame $f, Pieces $p): array
    {
        $size = $f->size;
        $pivot = $f->point('pivot') ?? [-0.4 * $size[0], 0.3 * $size[1], 0.2 * $size[2]];
        $leg = min($size) * 0.07;
        $path = [$pivot, [0.3 * $size[0], -0.3 * $size[1], -0.35 * $size[2]], [0.38 * $size[0], -0.38 * $size[1], -0.4 * $size[2]]];
        $neck = Vec::mix($path[0], $path[1], 0.15);
        $eye = min($leg, max(0.004, $f->room($path[0])));
        $notes = [];
        if ($eye >= $leg) {
            $p->add(Shape::pipe($path, $leg, 0.04, 18));
        } else {
            $p->add(Shape::rod($path[0], $neck, $eye, 16));
            $leg = max($eye, min($leg, $f->room($neck), $f->room($path[1]), $f->room($path[2])));
            $p->add(Shape::pipe([$neck, $path[1], $path[2]], $leg, 0.04, 18));
            $notes[] = 'The pivot lies too near a face of the extent for the leg: the stand starts with a thin eye centred on the pivot (radius '.round($eye * 1000, 1).' mm, at least 4 mm), then the leg; leg radius limited by the extent.';
        }
        // A pad at the end of the leg, across the direction in which it lies folded.
        $pad = min(0.036, $size[0] * 0.2, $size[2] * 0.2);
        $p->add(Shape::block($pad * 1.5, $pad, min(0.007, $size[1] * 0.05), 'xz', $pad * 0.4, 0.0015), null, $f->inside(Vec::add($path[2], [0.0, -$leg * 0.6, 0.0]), 0.004));
        $p->add(Shape::ring(max(0.006, $eye * 1.1), min(0.0022, $eye * 0.4), 'x', 20), Surfaces::bare(), $f->inside($pivot, 0.004));

        return ['Side stand: drawn folded, one leg from the pivot of the design towards the far corner of the extent with a foot pad.', ...$notes];
    }
}
