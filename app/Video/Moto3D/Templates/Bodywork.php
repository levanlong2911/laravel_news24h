<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/** Tank, seat, tail, side panels and fenders: smooth surfaces that follow the top line of the design and its technical points. */
final class Bodywork
{
    /**
     * @param  ?array<string, mixed>  $binding  a crest_under_tube binding (Moto3DPartGeometryBindings): the top of the tank stays under its tube
     * @return list<string>
     */
    public static function tank(PartFrame $f, Pieces $p, ?array $binding = null): array
    {
        $mid = $f->centreline();
        $wide = min($f->max[0] - $mid, $mid - $f->min[0]);
        $length = $f->size[2];
        // A body part as wide as the tank right behind it: the tank runs into it instead of narrowing to a tail of its own.
        $next = array_filter(array_map($f->box(...), $f->partsOf('side_panel', 'tail', 'cover')), static fn (array $b): bool => abs($b['max'][2] - $f->min[2]) < 0.08 && $b['max'][1] > $f->min[1] && $b['max'][0] - $mid > $wide * 0.8);
        $rear = $next === [] ? [0.36, 0.62, 0.88] : [0.93, 0.95, 0.98];
        $shape = [[0.0, $rear[0], 0.12], [0.18, $rear[1], 0.05], [0.42, $rear[2], 0.015], [0.64, 0.985, 0.008], [0.84, 0.93, 0.02], [0.95, 0.77, 0.07], [1.0, 0.64, 0.14]];
        $cap = $f->point('filler') ?? $f->point('cap');
        $crest = $f->point('crest');
        $zones = $f->surfaces->zones();
        // A crest that the design colours apart is a fine ridge: the crest point lies on it, the shell just below.
        $ridge = $crest !== null && $zones !== [] ? 0.0035 : 0.0;
        $given = array_filter(['crest' => $crest, 'filler' => $cap]);
        $crest = $crest === null ? null : [$crest[0], $crest[1] - $ridge, $crest[2]];
        $rows = [];
        $points = array_values(array_filter([$crest, $cap]));
        $line = static fn (float $z): float => min($f->max[1] - 0.001 - $ridge, $f->top($z, 0.075) ?? $f->min[1] + $f->size[1] * (0.62 + 0.38 * sin(M_PI * min(1.0, 0.18 + 0.75 * ($z - $f->min[2]) / $length))));
        // The top line is lifted or lowered to the technical points over a hand's breadth on both sides, so no point makes a bump.
        $lift = static function (float $z) use ($points, $line): float {
            [$sum, $weight] = [0.0, 0.0];
            foreach ($points as $point) {
                $w = max(0.0, 1 - (($z - $point[2]) / 0.32) ** 2) ** 2;
                $sum += $w * ($point[1] - $line($point[2]));
                $weight += $w;
            }

            return $sum / max(1.0, $weight);
        };
        foreach ([0.0, 0.07, 0.17, 0.3, 0.44, 0.58, 0.71, 0.83, 0.93, 1.0] as $t) {
            $z = $f->min[2] + 0.001 + ($length - 0.002) * $t;
            $bottom = $f->min[1] + $f->size[1] * Shape::between($shape, $t, 2) + 0.001;
            $top = min($f->max[1] - 0.001 - $ridge, $line($z) + $lift($z));
            $rows[] = ['at' => $z, 'half' => $wide * Shape::between($shape, $t, 1), 'top' => max($top, $bottom + $f->size[1] * 0.24), 'bottom' => $bottom, 'centre' => $mid, 'belt' => 0.32, 'upper' => 2.5, 'lower' => 3.6, 'tuck' => 0.86];
        }
        $rows = self::through($f, $rows, array_filter(['crest' => $crest, 'filler' => $cap]));
        $tube = $binding['tube'] ?? null;
        if ($tube !== null) {
            $rows = BoundTube::under($f, $rows, $tube, $given, $ridge);
        }
        Powertrain::banded($p, $rows, ['along' => 56, 'around' => 72, 'round_m' => [$next === [] ? min(0.06, $length * 0.1) : 0.018, min(0.075, $length * 0.13)]], $zones, $f->surfaces->cuts());
        $trim = $f->surfaces->trim() ?? Surfaces::bare();
        $line = static fn (float $z): float => Shape::between(array_map(static fn (array $row): array => [$row['at'], $row['top']], $rows), $z, 1);
        if ($ridge > 0) {
            $path = [];
            foreach (range(0, 12) as $i) {
                $z = $f->min[2] + $length * (0.07 + 0.8 * $i / 12);
                $path[] = [$mid, min($line($z) + $ridge - 0.004, $f->max[1] - 0.0042), $z];
            }
            $p->add(['type' => 'tube', 'params' => ['path' => $path, 'radius_m' => 0.004, 'radial_segments' => 12, 'closed' => false]], $trim);
        }
        $z = $cap[2] ?? $f->min[2] + $length * 0.66;
        $x = $cap[0] ?? $mid;
        $y = $line($z);
        $slope = rad2deg(atan2($line($z + 0.02) - $line($z - 0.02), 0.04));
        $height = min(0.016, max(0.004, $f->max[1] - $y));
        // Under a tube the cap keeps the height the tube leaves above its higher edge.
        $under = $tube === null ? null : BoundTube::over($tube, $x, $z, 0.036);
        $height = $under === null ? $height : min($height, $under - $y - 0.036 * abs(sin(deg2rad($slope))));
        $capped = $height >= 0.004;
        $notes = $tube === null ? [] : ["Crest under tube {$tube['part_id']} (binding {$binding['binding_id']}, design relation {$binding['relation']['type']} → {$binding['relation']['target']}; tube of binding {$tube['binding_id']} from anchor {$tube['start_anchor']} to anchor {$tube['end_anchor']}, radius {$tube['diameter']['value']} {$tube['diameter']['unit']} / 2): wherever the tube passes over the body its outline stays at or under the underside of the tube across the band the tube covers — its top comes down, its widths, underside and middle stay.".($capped ? '' : ' The filler cap has no room under the tube and is not drawn.')];
        if ($capped) {
            $p->add(Shape::turned([[0.0, -0.012], [0.034, -0.012], [0.036, $height * 0.2], [0.034, $height * 0.45], [0.029, $height * 0.5], [0.029, $height * 0.82], [0.026, $height], [0.0, $height]], 'y', 48), $trim, [$x, $y, $z], [-$slope, 0.0, 0.0]);
            $p->add(Shape::ring(0.0285, 0.0016, 'y', 48, $height * 0.66), Surfaces::dark(), [$x, $y, $z], [-$slope, 0.0, 0.0]);
        }

        return [...$notes, 'Tank: its top follows the top line of the design'.($cap !== null || $crest !== null ? ' and passes through the filler and crest points the design gives' : '').'; its widths along the length follow the template'.($next !== [] ? ', wide at the rear where it meets the next body part' : ', narrowing to the rear').'.'.($zones !== [] ? ' The surfaces of one material in several colours are zones from the top to the underside, divided at even heights, an edge narrower; a curved dividing line given in words is not read.' : '')];
    }

    /** @return list<string> */
    public static function seat(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $wide = min($f->max[0] - $mid, $mid - $f->min[0]);
        $point = $f->point('seat');
        $high = $f->max[1] - 0.004;
        $length = $f->size[2];
        $above = 0;
        foreach (range(0, 10) as $i) {
            $above += ($f->top($f->min[2] + $length * $i / 10) ?? INF) > $f->max[1] + 0.004 ? 1 : 0;
        }
        $low = $point[1] ?? $f->min[1] + $f->size[1] * 0.72;
        $at = $point === null ? 0.46 : ($point[2] - $f->min[2]) / $length;
        $profiled = $above <= 4 && $point === null;
        $top = static function (float $t) use ($f, $profiled, $low, $high, $at, $length): float {
            if ($profiled) {
                return min($high, max($f->min[1] + 0.03, (float) $f->top($f->min[2] + $length * $t, 0.05)));
            }
            $away = $t < $at ? ($at - $t) / max(0.05, $at) : ($t - $at) / max(0.05, 1 - $at);

            return min($high, $low + ($high - $low) * $away ** 1.7);
        };
        $shape = [[0.0, 0.84], [0.16, 0.95], [0.4, 0.97], [0.62, 0.86], [0.82, 0.66], [1.0, 0.5]];
        $thick = min(0.075, max(0.03, $f->size[1] * 0.6));
        $hide = in_array($f->surfaces->first()['finish'] ?? '', ['leather'], true);
        // Where the seat runs on below the tank only its pan does: the padding ends under the edge of the tank.
        $tank = $f->boxOf('fuel_tank');
        $under = $tank !== null && $tank['min'][1] >= $f->max[1] && $tank['min'][2] > $f->min[2] + $length * 0.5 && $tank['min'][2] < $f->max[2];
        $padded = $under ? min(1.0, ($tank['min'][2] + 0.012 - $f->min[2]) / $length) : 1.0;
        $body = static function (float $grow, float $share) use ($f, $top, $shape, $mid, $wide, $thick, $length, $hide, $padded): array {
            $rows = [];
            $steps = $hide && $grow === 0.0 ? 40 : 12;
            foreach (range(0, $steps) as $i) {
                $t = $i / $steps * ($grow === 0.0 ? $padded : 1.0);
                // Stitched channels across the middle of a hide.
                $pleat = $hide && $grow === 0.0 && $t > 0.14 && $t < 0.8 ? 0.0034 * (1 - abs(sin(($t - 0.14) * M_PI * 14)) ** 0.5) : 0.0;
                $y = $top($t);
                $floor = max($f->min[1] + 0.004, $y - $thick);
                $rows[] = ['at' => $f->min[2] + 0.002 + ($length - 0.004) * $t, 'half' => min($wide - 0.001, $wide * Shape::between($shape, $t, 1) * 0.985 + $grow), 'top' => $share < 1.0 ? $floor + ($y - $floor) * $share : $y - $pleat, 'bottom' => $share < 1.0 ? max($f->min[1] + 0.001, $floor - 0.003) : $floor, 'centre' => $mid, 'belt' => 0.42, 'upper' => $share < 1.0 ? 5.0 : 3.0, 'lower' => 5.0];
            }

            return $rows;
        };
        $round = [min(0.05, $length * 0.12), min(0.045, $length * 0.11)];
        $p->add(Shape::skin($body(0.0, 1.0), ['along' => 80, 'around' => 44, 'round_m' => $round]));
        $p->add(Shape::skin($body(0.002, 0.24), ['along' => 20, 'around' => 40, 'round_m' => $round]), $f->surfaces->notOf(1) ?? Surfaces::plain('plastic', 'seat pan'));

        return ['Seat: a padded saddle on a pan'.($point !== null ? ', lowest at the seat point of the design and rising to both ends' : ($profiled ? ' under the top line of the design' : ', lowest near its middle')).'; width and padding follow the template.'.($under ? ' Below the tank only the pan runs on.' : '').($hide ? ' The stitched channels of the hide are an assumption.' : '')];
    }

    /** @return list<string> */
    public static function tail(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $wide = min($f->max[0] - $mid, $mid - $f->min[0]);
        $length = $f->size[2];
        $lamps = array_filter(array_map($f->box(...), $f->partsOf('taillight', 'license_plate', 'turn_signal')), static fn (array $b): bool => abs($b['min'][2] - $f->min[2]) < 0.06 && $b['min'][1] < $f->max[1] && $b['max'][1] > $f->min[1]);
        $face = $lamps === [] ? 0.0 : max(array_map(static fn (array $b): float => min($b['max'][0] - $mid, $wide), $lamps));
        $rear = max(0.5, min(1.0, ($face + 0.004) / $wide));
        $mount = $f->point('lamp') ?? $f->point('taillight');
        // Lamps and a plate let into the rear face stand a little proud of it.
        $start = $f->min[2] + ($lamps === [] ? 0.001 : 0.008);
        $length = $f->max[2] - 0.001 - $start;
        $shape = [[0.0, $rear], [0.3, max($rear, 0.8)], [0.65, max($rear, 0.96)], [1.0, max($rear, 0.94)]];
        $rows = [];
        foreach (range(0, 8) as $i) {
            $t = $i / 8;
            $z = $start + $length * $t;
            $top = min($f->max[1] - 0.001, max($f->min[1] + $f->size[1] * 0.45, $f->top($z, 0.05) ?? $f->max[1] - $f->size[1] * 0.1 * $t));
            $bottom = $f->min[1] + 0.001 + $f->size[1] * ($rear > 0.8 ? 0.05 * (1 - $t) : 0.4 * (1 - $t) ** 1.4);
            $rows[] = ['at' => $z, 'half' => $wide * Shape::between($shape, $t, 1) - 0.0005, 'top' => max($top, $bottom + 0.02), 'bottom' => $bottom, 'centre' => $mid, 'belt' => 0.45, 'upper' => 4.4, 'lower' => 5.6, 'tuck' => 0.97];
        }
        $rows = self::through($f, $rows, array_filter(['lamp' => $mount]), false);
        $notes = [];
        foreach ($f->partsOf('seat') as $id) {
            $seat = $f->box($id);
            if ($seat['min'][2] >= $f->max[2] || $seat['max'][2] <= $f->min[2] || $seat['min'][1] >= $f->max[1] || $seat['max'][1] <= $f->min[1] || $seat['min'][0] >= $f->max[0] || $seat['max'][0] <= $f->min[0]) {
                continue;
            }
            foreach ($rows as $i => $row) {
                if ($row['at'] >= $seat['min'][2] && $row['at'] <= $seat['max'][2]) {
                    $rows[$i]['top'] = max($row['bottom'] + 0.01, min($row['top'], $seat['min'][1]));
                }
            }
            $notes[] = "Recess for seat {$id}: over the length of its extent the top of the shell comes down to its underside.";
        }
        Powertrain::banded($p, $rows, ['along' => 40, 'around' => 72, 'round_m' => [min(0.014, $length * 0.06), min(0.045, $length * 0.16)]], $f->surfaces->zones(), $f->surfaces->cuts());

        return ['Tail: one shell under the top line of the design'.($rear > 0.8 ? ', its rear face wide enough for the lamps and the plate it carries.' : ', narrowing to the rear.'), ...$notes];
    }

    /** @return list<string> */
    public static function panels(PartFrame $f, Pieces $p): array
    {
        $mid = $f->centreline();
        $wide = min($f->max[0] - $mid, $mid - $f->min[0]);
        $length = $f->size[2];
        $half = min(0.024, $wide * 0.16);
        $tall = $f->size[1] > $length * 0.85;
        $zones = $f->surfaces->zones();
        $sides = $f->spansBothSides(0.05) ? [1, -1] : [$f->max[0] + $f->min[0] >= 2 * $mid ? 1 : -1];
        $top = fn (float $z): float => min($f->max[1] - 0.002, max($f->min[1] + $f->size[1] * 0.6, ($f->top($z) ?? INF) - 0.004));
        [$front, $rear] = [$f->max[2] - 0.002, $f->min[2] + 0.002];
        $floor = $f->min[1] + 0.002;
        // A tall panel narrows to a foot near the front; a low one keeps its length and rises at the rear.
        $corners = $tall
            ? [[$top($front), $front], [$f->min[1] + $f->size[1] * 0.5, $front], [$floor, $front - $length * 0.14], [$floor + $f->size[1] * 0.01, $front - $length * 0.28], [$f->min[1] + $f->size[1] * 0.55, $front - $length * 0.74], [$f->min[1] + $f->size[1] * 0.7, $rear], [$top($rear), $rear]]
            : [[$top($front), $front - $length * 0.03], [$floor + $f->size[1] * 0.12, $front], [$floor, $front - $length * 0.16], [$floor, $front - $length * 0.58], [$floor + $f->size[1] * 0.34, $rear + $length * 0.06], [$top($rear), $rear]];
        $radii = $tall ? [0.008, 0.09, 0.034, 0.04, 0.09, 0.03, 0.02] : [0.05, 0.04, 0.04, 0.06, 0.06, 0.04];
        $seat = $f->boxOf('seat');
        $sunk = $tall && count($sides) > 1 && $seat !== null && $seat['max'][1] < $top($front) - 0.03 && $seat['min'][2] < $front && $seat['max'][2] > $rear;
        // Beside a seat that lies below them the upper edges fall to just under its top, so the seat is seen from the side, and rise again to the hips.
        $edge = $sunk ? max($floor + $f->size[1] * 0.3, $seat['max'][1] - 0.022) : 0.0;
        if ($sunk) {
            $corners = [...$corners, [$edge, $rear + $length * 0.32], [$edge, $front - $length * 0.28]];
            $radii = [...$radii, 0.085, 0.075];
        }
        $corners = array_map(static fn (array $q): array => [min($q[0], $f->max[1] - 0.002), $q[1]], $corners);
        $outline = Shape::rounded($corners, $radii, 6);
        foreach ($sides as $k) {
            $x = (count($sides) > 1 ? $mid : 0.0) + $k * ((count($sides) > 1 ? $wide : $f->size[0] / 2) - $half - 0.001);
            Powertrain::pillow($p, $outline, $x, $half, 0.03, $zones, $f->surfaces->cuts());
            $spot = [$floor + $f->size[1] * ($tall ? 0.24 : 0.5), $front - $length * ($tall ? 0.23 : 0.4)];
            $p->add(Shape::turned([[0.0, 0.0], [0.011, 0.0], [0.011, 0.0012], [0.007, 0.002], [0.0, 0.002]], 'x', 24), $f->surfaces->trim() ?? Surfaces::bare(), [$x + $k * ($half - 0.0012), $spot[0], $spot[1]], $k > 0 ? [0.0, 0.0, 0.0] : [0.0, 180.0, 0.0]);
        }

        if ($sunk) {
            // Walls that curve down to the seat join the two panels before and behind it; a deck under its edge closes the gap beside it.
            $bed = max($floor + 0.02, $seat['max'][1] - 0.012);
            // [height, way in]: steep at the upper edge, level where it meets the seat.
            $curve = static fn (float $high, float $run): array => [[$bed - 0.02, 0.0], [$high, 0.0], [$high, 0.008], ...array_map(static fn (int $i): array => [$high - 0.003 - ($high - 0.003 - $bed) * sin(deg2rad(10 * $i)), 0.011 + ($run - 0.011) * (1 - cos(deg2rad(10 * $i)))], range(0, 9)), [$bed - 0.02, $run]];
            foreach ([[$front, -1, 0.035], [$rear, 1, 0.045]] as [$z, $way, $run]) {
                $wall = array_map(static fn (array $q): array => [$q[0], $z + $way * $q[1]], $curve($top($z) - 0.003, $run));
                $p->add(Shape::plate($wall, 2 * ($wide - $half), 'yz', 0.0006, [], 1), $zones[0] ?? null, [$mid, 0.0, 0.0]);
            }
            $p->add(Shape::plate([[$edge - 0.018, $rear + 0.02], [$edge - 0.018, $front - 0.02], [$edge - 0.005, $front - 0.02], [$edge - 0.005, $rear + 0.02]], 2 * ($wide - $half), 'yz', 0.0006, [], 1), $zones[0] ?? null, [$mid, 0.0, 0.0]);
        }

        return ['Side panels: '.(count($sides) > 1 ? 'one against each side of the extent' : 'one panel').($sunk ? ', joined by a wall before and behind the seat' : '').', the upper edge under the top line of the design'.($sunk ? ', except beside the seat: the design places the seat below that line, so the edge falls to just under the top of the seat and the seat is seen from the side' : '').', '.($tall ? 'narrowing to a foot' : 'rising to the rear').'; an outline the design gives only in words is not read.'];
    }

    /** @return list<string> */
    public static function fender(PartFrame $f, Pieces $p): array
    {
        $wheel = $f->wheel($f->kind === 'front_fender' ? 'front_wheel' : 'rear_wheel');
        $centre = $wheel['axle'] ?? [$f->centreline(), $f->min[1] - $f->size[1] * 0.2, 0.0];
        $zones = $f->surfaces->zones();
        $trim = $f->surfaces->trim();
        $wide = min($f->max[0] - $centre[0], $centre[0] - $f->min[0]) - 0.0015;
        $ridge = $trim !== null && $zones !== [] ? 0.004 : 0.0;
        $top = $f->max[1] - $centre[1] - 0.001 - $ridge;
        [$front, $back] = [$f->max[2] - $centre[2] - 0.002, $centre[2] - $f->min[2] - 0.002];
        $reach = max(0.05, $front, $back);
        $clear = ($wheel['radius'] ?? $top * 0.9) + 0.012;
        $over = $wheel === null || $wide > $wheel['half'] + 0.006;
        if ($top <= ($wheel['radius'] ?? 0.0) + 0.004) {
            throw new RuntimeException("Part {$f->id}: chắn bùn thấp hơn mặt trên của lốp, không dựng được vỏ ôm bánh.");
        }
        // The circle through the highest point of the extent and the two ends that clear the tyre.
        $end = min($top - 0.004, max($f->min[1] - $centre[1] + ($over ? 0.002 : 0.009), sqrt(max(0.0, $clear ** 2 - $reach ** 2))));
        $drop = ($top ** 2 - $reach ** 2 - $end ** 2) / (2 * ($top - $end));
        $radius = $top - $drop;
        if ($radius < $reach) {
            $radius = $reach + 0.001;
            $drop = $top - $radius;
        }
        $angle = static fn (float $to): float => rad2deg(asin(max(-1.0, min(1.0, $to / $radius))));
        $arc = [-$angle($back), $angle($front)];
        $at = [$centre[0], $centre[1] + $drop, $centre[2]];
        $skirt = $over ? min($wide * 0.95, max(0.03, $radius - ($wheel['rim'] ?? $radius * 0.6) * 1.12), $f->size[1] * 0.5) : min(0.008, max(0.004, ($top - ($wheel['radius'] ?? 0.0)) * 0.5));
        $power = $over ? 2.9 : 2.3;
        $thick = 0.003;
        $outer = static function (float $u) use ($radius, $skirt, $wide, $power): array {
            // The section by its turn: 0 the crown, 1 the edge of the side.
            $turn = abs($u) * M_PI / 2;

            return [$radius - $skirt * (1 - cos($turn) ** (2 / $power)), ($u < 0 ? -1 : 1) * $wide * sin($turn) ** (2 / $power)];
        };
        $inner = static function (float $u) use ($outer, $thick): array {
            [$r, $x] = $outer($u);
            $turn = abs($u) * M_PI / 2;

            return [$r - $thick * max(0.15, cos($turn)), $x - ($x < 0 ? -1 : 1) * $thick * min(1.0, 1.4 * sin($turn))];
        };
        $piece = static function (float $from, float $to, int $steps) use ($outer, $inner): array {
            $line = [];
            for ($i = 0; $i <= $steps; $i++) {
                $line[] = $outer($from + ($to - $from) * $i / $steps);
            }
            for ($i = $steps; $i >= 0; $i--) {
                $line[] = $inner($from + ($to - $from) * $i / $steps);
            }
            $line[] = $line[0];

            return $line;
        };
        $tip = ['length_m' => min(0.07, deg2rad($arc[1] - $arc[0]) * $radius * 0.2), 'width' => 0.62];
        $turns = max(20, (int) round(($arc[1] - $arc[0]) / 3.2));
        $bands = [[-1.0, 1.0, 26, null]];
        if ($zones !== []) {
            $cuts = [...$f->surfaces->cuts(), 1.0];
            $bands = [[-$cuts[0], $cuts[0], 16, $zones[0]]];
            foreach (array_slice($zones, 1) as $i => $material) {
                $steps = max(4, (int) round(20 * ($cuts[$i + 1] - $cuts[$i])));
                $bands = [...$bands, [$cuts[$i], $cuts[$i + 1], $steps, $material], [-$cuts[$i + 1], -$cuts[$i], $steps, $material]];
            }
        }
        foreach ($bands as [$from, $to, $steps, $material]) {
            $p->add(Shape::arc($piece($from, $to, $steps), 'x', $arc, $turns, $tip), $material, $at);
        }
        if ($over) {
            foreach ([1, -1] as $k) {
                [$r, $x] = $outer((float) $k);
                $bead = [];
                for ($i = 0; $i <= 8; $i++) {
                    $bead[] = [$r + 0.0026 * cos(2 * M_PI * $i / 8), $x - $k * 0.0014 + 0.0026 * sin(2 * M_PI * $i / 8)];
                }
                $p->add(Shape::arc($bead, 'x', $arc, $turns, $tip), $zones !== [] ? end($zones) : null, $at);
            }
        }
        if ($ridge > 0) {
            $p->add(Shape::arc([[$radius - 0.001, -0.006], [$radius + $ridge, -0.0016], [$radius + $ridge, 0.0016], [$radius - 0.001, 0.006], [$radius - 0.001, -0.006]], 'x', [$arc[0] * 0.94, $arc[1] * 0.94], $turns), $trim, $at);
        }

        return ['Fender: a thin shell on a circle through the highest point of its extent and its two ends, '.($over ? 'its sides reaching down beside the tyre' : 'a blade above the tyre').', clear of the tyre by at least 12 mm.'.($zones !== [] ? ' The surfaces of one material in several colours are zones from the crown to the edge, divided at even shares, an edge narrower.' : '')];
    }

    /**
     * Rows that pass through technical points: each point has a row of its own whose top lies on it; the rows right beside it are left out.
     *
     * @param  list<array<string, float>>  $rows
     * @param  array<string, list<float>>  $points
     * @param  bool  $onTop  whether the point lies on the top of the body; otherwise on the middle of its height
     * @return list<array<string, float>>
     */
    private static function through(PartFrame $f, array $rows, array $points, bool $onTop = true): array
    {
        $first = $rows[0]['at'];
        $last = $rows[count($rows) - 1]['at'];
        foreach ($points as $name => $point) {
            if ($f->room($point) < -1e-9) {
                throw new RuntimeException("Part {$f->id}: điểm {$name} nằm ngoài extent; template không dựng thân vỏ đi qua nó và không tự dời điểm kỹ thuật.");
            }
            $z = max($first, min($last, $point[2]));
            $row = [];
            foreach (array_keys($rows[0]) as $field) {
                $row[$field] = self::at($rows, $z, $field);
            }
            if ($onTop) {
                $row['top'] = $point[1];
                $row['bottom'] = min($row['bottom'], $point[1] - 0.02);
            } else {
                $half = min(($row['top'] - $row['bottom']) / 2, $f->size[1] / 2 - abs($point[1]));
                if ($half < 0.004) {
                    continue;
                }
                $row = ['top' => max($row['top'], $point[1] + 0.004), 'bottom' => min($row['bottom'], $point[1] - 0.004)] + $row;
            }
            $gap = ($last - $first) * 0.045;
            $rows = [...array_values(array_filter($rows, static fn (array $other): bool => abs($other['at'] - $z) >= $gap)), ['at' => $z] + $row];
            usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        }

        return $rows;
    }

    /** @param  list<array<string, float>>  $rows */
    private static function at(array $rows, float $z, string $field): float
    {
        for ($i = 1; $i < count($rows) - 1 && $z > $rows[$i]['at']; $i++);
        [$a, $b] = [$rows[$i - 1], $rows[$i]];
        $t = max(0.0, min(1.0, ($z - $a['at']) / max(1e-9, $b['at'] - $a['at'])));

        return $a[$field] + ($b[$field] - $a[$field]) * $t;
    }
}
