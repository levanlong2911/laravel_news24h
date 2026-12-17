<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/** Lamps, instruments, licence plate and electrics. The lit face of every lamp is a piece of its own marked lens. */
final class Fittings
{
    /** @var list<string> the technical points of a turn signal part that each place one lamp, in build order */
    public const SIGNAL_POINTS = ['signal_left', 'signal_right'];

    /** @var float a lamp whose lens face has room across its axis at least this many times longer one way than the other is a strip (a stadium), not a disc */
    public const STRIP_ASPECT = 2.0;

    /** @var float the share a lamp takes of the room from its lens point to the nearest faces of the extent */
    private const ROOM = 0.92;

    /** @return list<string> */
    public static function headlight(PartFrame $f, Pieces $p): array
    {
        $given = $f->point('lens');
        $way = $given !== null && abs($given[2]) > 1e-9 ? ($given[2] > 0 ? 1 : -1) : 1;
        $at = [$given[0] ?? 0.0, $given[1] ?? 0.0, 0.0];
        $r = min($f->max[0] - $at[0], $at[0] - $f->min[0], $f->max[1] - $at[1], $at[1] - $f->min[1]) - 0.0015;
        if ($r <= 0.01) {
            throw new RuntimeException("Part {$f->id}: điểm tâm nằm ngoài extent; template không dựng được hình tròn quanh nó.");
        }
        $half = $f->size[2] / 2 - 0.001;
        [$across, $up] = self::face($f, $at);
        if (max($across, $up) >= self::STRIP_ASPECT * min($across, $up)) {
            self::strip($p, $at, [2 * $across, 2 * $up, 2 * $half], $way, $f->surfaces->notOf(0, 'glass') ?? Surfaces::dark(), Surfaces::lens(null, '#E8EDF2'));

            return [self::faces($given !== null && abs($given[2]) > 1e-9, $way), self::stripNote('Headlight', $across, $up)];
        }
        $z = static fn (float $t): float => $way * (-$half + 2 * $half * $t);
        $zones = $f->surfaces->zones();
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $long = $f->size[2] > $r * 1.6;
        // The bucket: a deep one narrows to the rear like a nacelle, a shallow one is a round cup.
        $shell = $long
            ? [[$r * 0.18, $z(0.0)], [$r * 0.42, $z(0.04)], [$r * 0.7, $z(0.2)], [$r * 0.9, $z(0.45)], [$r * 0.97, $z(0.66)], [$r * 0.97, $z(0.86)]]
            : [[$r * 0.3, $z(0.0)], [$r * 0.62, $z(0.05)], [$r * 0.84, $z(0.2)], [$r * 0.95, $z(0.42)], [$r * 0.965, $z(0.7)], [$r * 0.965, $z(0.82)]];
        $shell = RunningGear::curve($shell, 3, $r, $half);
        if ($zones !== []) {
            $inner = array_map(static fn (array $q): array => [max(0.0, $q[0] - 0.003), $q[1]], array_reverse($shell));
            $closed = [...$shell, ...$inner, $shell[0]];
            foreach (Powertrain::arcs($zones, $f->surfaces->cuts()) as [$from, $to, $material]) {
                $p->add(Shape::arc($closed, 'z', [$from, $to], 32), $material, $at);
            }
            $p->add(Shape::turned([[0.0, $z(0.004)], [$shell[0][0], $z(0.004)]], 'z', 32), $zones[0], $at);
        } else {
            $p->add(Shape::turned([[0.0, $z(0.0)], ...$shell], 'z', 56), null, $at);
            if (! $long) {
                $p->add(Shape::repeat(Shape::ring($r * 0.955, 0.0016, 'z', 48), 5, 'z', 0.0, [0.0, 0.0, $way * $half * 0.1], Shape::pose([$at[0], $at[1], $z(0.36)])), $dark);
            }
        }
        $glass = $f->surfaces->of('glass');
        $p->add(Shape::turned([[$r * 0.955, $z(0.8)], [$r, $z(0.84)], [$r, $z(0.93)], [$r * 0.95, $z(0.975)], [$r * 0.88, $z(0.955)], [$r * 0.86, $z(0.88)]], 'z', 64), $f->surfaces->trim() ?? $bare, $at);
        $p->add(Shape::turned([[$r * 0.3, $z(0.52)], [$r * 0.62, $z(0.62)], [$r * 0.84, $z(0.8)], [$r * 0.88, $z(0.88)]], 'z', 56), Surfaces::plain('chrome', 'reflector'), $at);
        $p->add(Shape::turned([[0.0, $z(0.8)], [$r * 0.2, $z(0.798)], [$r * 0.46, $z(0.78)], [$r * 0.6, $z(0.745)], [$r * 0.6, $z(0.7)]], 'z', 48), Surfaces::lens(null, '#E8EDF2'), $at, [0.0, 0.0, 0.0], ['lens']);
        $p->add(Shape::ring($r * 0.63, $r * 0.028, 'z', 56, $z(0.765)), $dark, $at);
        $p->add(Shape::ring($r * 0.78, $r * 0.03, 'z', 64, $z(0.85)), Surfaces::lens(null, '#E8EDF2'), $at, [0.0, 0.0, 0.0], ['lens']);
        $p->add(Shape::turned([[0.0, $z(0.998)], [$r * 0.4, $z(0.988)], [$r * 0.7, $z(0.965)], [$r * 0.89, $z(0.93)]], 'z', 56), ['finish' => 'glass', 'color' => '#E9EFF3', 'roughness' => 0.03, 'metalness' => 0.0] + ($glass ?? Surfaces::plain('glass', 'headlamp glass')), $at);

        return [self::faces($given !== null && abs($given[2]) > 1e-9, $way), 'Headlight: a round bucket with bezel, reflector, lamp and a clear glass in front; the lamp and its ring alone glow.'];
    }

    /** @return list<string> */
    public static function taillight(PartFrame $f, Pieces $p): array
    {
        $given = $f->point('lens');
        $way = $given !== null && abs($given[2]) > 1e-9 ? ($given[2] > 0 ? 1 : -1) : -1;
        $glass = $f->surfaces->of('glass');
        $lens = Surfaces::lens($glass, '#A01418');
        $trim = $f->surfaces->notOf(0, 'glass') ?? Surfaces::dark();
        [$w, $h, $d] = [$f->size[0] - 0.002, $f->size[1] - 0.002, $f->size[2] - 0.002];
        if ($w < $h * 1.5 && $h < $w * 1.5) {
            $r = min($w, $h) / 2;
            $z = static fn (float $t): float => $way * ($t - 0.5) * $d;
            $p->add(Shape::turned([[0.0, $z(0.0)], [$r * 0.45, $z(0.0)], [$r * 0.8, $z(0.14)], [$r * 0.96, $z(0.4)], [$r, $z(0.55)], [$r, $z(0.74)], [$r * 0.9, $z(0.78)], [$r * 0.86, $z(0.7)]], 'z', 48), $trim);
            $p->add(Shape::turned([[$r * 0.88, $z(0.7)], [$r * 0.86, $z(0.84)], [$r * 0.66, $z(0.94)], [$r * 0.35, $z(0.985)], [0.0, $z(1.0)]], 'z', 48), $lens, [0.0, 0.0, 0.0], [0.0, 0.0, 0.0], ['lens']);
        } else {
            $round = min($w, $h) * 0.48;
            $p->add(Shape::block($w, $h, $d * 0.72, 'xy', $round, min(0.003, $h * 0.12)), $trim, [0.0, 0.0, -$way * $d * 0.14]);
            $p->add(Shape::block($w * 0.955, $h * ($h < 0.03 ? 0.62 : 0.78), $d * 0.4, 'xy', $round * 0.78, min(0.003, $h * 0.1)), $lens, [0.0, 0.0, $way * $d * 0.3], [0.0, 0.0, 0.0], ['lens']);
        }

        return [self::faces($given !== null && abs($given[2]) > 1e-9, $way), 'Tail lamp: a housing as large as the extent with its lens to the rear; the lens alone glows.'];
    }

    /** @return list<string> */
    public static function signals(PartFrame $f, Pieces $p, int $count): array
    {
        if ($count > 8) {
            throw new RuntimeException('Signal template supports up to 8 elements.');
        }
        $given = $f->point('lens');
        $mid = $f->centreline();
        $both = $f->spansBothSides(0.05);
        $way = $given !== null && abs($given[2]) > 1e-9 ? ($given[2] > 0 ? 1 : -1) : ($f->ahead() ? 1 : -1);
        $lamps = $count > 0 ? $count : ($both ? 2 : 1);
        $lens = Surfaces::lens($f->surfaces->of('glass'), '#D0761C');
        $body = $f->surfaces->notOf(0, 'glass') ?? Surfaces::dark();
        [$h, $d] = [$f->size[1] - 0.002, $f->size[2] - 0.002];
        $spots = array_intersect_key($f->anchors, array_flip(self::SIGNAL_POINTS));
        if ($spots !== []) {
            return self::placedSignals($f, $p, $count, $spots, $way, $body, $lens);
        }
        $bullet = $d > $h * 1.2;
        $r = min($h / 2, $bullet ? 0.02 : 0.03, $f->size[0] / (2 * $lamps));
        $joint = array_values(array_filter($f->joints, static fn (array $j): bool => $j['inside']))[0]['at'] ?? null;
        for ($i = 0; $i < $lamps; $i++) {
            $t = $lamps === 1 ? 0.0 : 1 - 2 * $i / ($lamps - 1);
            $x = $t * ($f->size[0] / 2 - $r - 0.001);
            if ($bullet) {
                $z = static fn (float $s): float => $way * ($s - 0.5) * min($d, $r * 4.2);
                $at = [$x, 0.0, $way * max(0.0, ($d - $r * 4.2) / 2)];
                $p->add(Shape::turned([[0.0, $z(0.0)], [$r * 0.4, $z(0.03)], [$r * 0.78, $z(0.2)], [$r * 0.97, $z(0.46)], [$r, $z(0.66)], [$r * 0.96, $z(0.72)], [$r * 0.85, $z(0.7)]], 'z', 36), $body, $at);
                $p->add(Shape::turned([[$r * 0.86, $z(0.68)], [$r * 0.84, $z(0.8)], [$r * 0.6, $z(0.92)], [0.0, $z(1.0)]], 'z', 36), $lens, $at, [0.0, 0.0, 0.0], ['lens']);
                // An arm inwards to the part that carries it.
                $side = $x >= $mid ? 1 : -1;
                $to = $joint !== null ? ($side * ($joint[0] - $mid) >= 0 ? $joint : $f->across($joint)) : [$x - $side * 0.05, 0.0, -$way * $d * 0.2];
                if (abs($to[0] - $x) > $r && abs($x - $mid) > 0.03) {
                    $p->add(Shape::rod([$x - $side * $r * 0.7, $at[1], $at[2] + $z(0.35)], $f->inside($to, 0.0055), 0.0052, 14), $body);
                }
            } else {
                $w = min(2 * $r, $f->size[0] / $lamps * 0.9);
                $x = $t * ($f->size[0] / 2 - $w / 2 - 0.001);
                $p->add(Shape::block($w, $h * 0.9, $d * 0.7, 'xy', min($w, $h) * 0.26, 0.002), $body, [$x, 0.0, -$way * $d * 0.14]);
                $p->add(Shape::block($w * 0.84, $h * 0.74, $d * 0.4, 'xy', min($w, $h) * 0.2, 0.002), $lens, [$x, 0.0, $way * $d * 0.29], [0.0, 0.0, 0.0], ['lens']);
            }
        }

        return [self::faces($given !== null && abs($given[2]) > 1e-9, $way), 'Turn signals: '.$lamps.($bullet ? ' bullet lamp(s) on short arms' : ' flush lamp(s)').' spread across the extent; the lens of each alone glows.'];
    }

    /**
     * One lamp on each signal point the design gives, its axis along the motorcycle through the middle of the extent.
     *
     * @param  array<string, list<float>>  $spots
     * @return list<string>
     */
    private static function placedSignals(PartFrame $f, Pieces $p, int $count, array $spots, int $way, array $body, array $lens): array
    {
        if ($count !== 0 && $count !== count($spots)) {
            throw new RuntimeException("Part {$f->id}: thiết kế đếm {$count} đèn nhưng cho ".count($spots).' điểm '.implode(', ', array_keys($spots)).'; template không tự chọn bố trí.');
        }
        $depth = $f->size[2] - 0.002;
        $notes = [];
        foreach (array_intersect(self::SIGNAL_POINTS, array_keys($spots)) as $name) {
            $at = [$spots[$name][0], $spots[$name][1], 0.0];
            [$across, $up] = self::face($f, $at);
            if (max($across, $up) >= self::STRIP_ASPECT * min($across, $up)) {
                self::strip($p, $at, [2 * $across, 2 * $up, $depth], $way, $body, $lens);
                $notes[] = self::stripNote("Turn signal at {$name}", $across, $up);

                continue;
            }
            $r = min($across, $up);
            $z = static fn (float $s): float => $way * ($s - 0.5) * $depth;
            $p->add(Shape::turned([[0.0, $z(0.0)], [$r * 0.4, $z(0.03)], [$r * 0.78, $z(0.2)], [$r * 0.97, $z(0.46)], [$r, $z(0.66)], [$r * 0.96, $z(0.72)], [$r * 0.85, $z(0.7)]], 'z', 36), $body, $at);
            $p->add(Shape::turned([[$r * 0.86, $z(0.68)], [$r * 0.84, $z(0.8)], [$r * 0.6, $z(0.92)], [0.0, $z(1.0)]], 'z', 36), $lens, $at, [0.0, 0.0, 0.0], ['lens']);
        }

        return [self::faces(($f->point('lens')[2] ?? 0.0) !== 0.0, $way), 'Turn signals: one lamp centred across and up on each signal point the design gives ('.implode(', ', array_keys($spots)).'), as large as '.round(self::ROOM * 100).' % of the room from the point to the nearest faces of the extent; the lens of each alone glows.', ...array_values(array_unique($notes))];
    }

    /**
     * @param  list<float>  $at  the middle of the lamp across its axis
     * @return array{0: float, 1: float} half the width and half the height a lamp around it may take
     *
     * @throws RuntimeException when it lies outside the extent
     */
    private static function face(PartFrame $f, array $at): array
    {
        $room = [min($f->max[0] - $at[0], $at[0] - $f->min[0]), min($f->max[1] - $at[1], $at[1] - $f->min[1])];
        if (min($room) <= 0) {
            throw new RuntimeException("Part {$f->id}: điểm tâm nằm ngoài extent; template không dựng được đèn quanh nó.");
        }

        return [$room[0] * self::ROOM, $room[1] * self::ROOM];
    }

    /**
     * A strip lamp: a stadium (two half circles joined by straight sides) housing with its lens as a piece of its own on the side it faces.
     *
     * @param  list<float>  $at
     * @param  list<float>  $size  width, height, depth
     */
    private static function strip(Pieces $p, array $at, array $size, int $way, array $body, array $lens): void
    {
        [$w, $h, $d] = $size;
        $round = min($w, $h) * 0.49;
        $bevel = min(0.003, min($w, $h) * 0.1);
        $p->add(Shape::block($w, $h, $d * 0.72, 'xy', $round, $bevel), $body, [$at[0], $at[1], -$way * $d * 0.14]);
        $p->add(Shape::block($w - min($w, $h) * 0.16, $h - min($w, $h) * 0.16, $d * 0.4, 'xy', $round * 0.84, $bevel), $lens, [$at[0], $at[1], $way * $d * 0.3], [0.0, 0.0, 0.0], ['lens']);
    }

    private static function stripNote(string $lamp, float $across, float $up): string
    {
        return "{$lamp}: the room of its lens face is at least ".self::STRIP_ASPECT.' times longer one way, so the lamp is a strip of '.round(2000 * $across, 1).' × '.round(2000 * $up, 1).' mm ('.round(self::ROOM * 100).' % of that room) instead of a disc.';
    }

    /** @return list<string> */
    public static function instrument(PartFrame $f, Pieces $p): array
    {
        [$w, $h, $d] = $f->size;
        $bare = Surfaces::bare();
        $dark = Surfaces::dark();
        $main = $f->surfaces->notOf(0, 'glass') ?? $dark;
        $glass = $f->surfaces->of('glass') ?? Surfaces::plain('glass', 'instrument glass');
        if ($h > 2 * max($w, $d)) {
            $r = min($w, $d) / 2 - 0.001;
            $y = static fn (float $t): float => -$h / 2 + $h * $t;
            foreach ([[0.0, 0.1], [0.9, 1.0]] as [$from, $to]) {
                $p->add(Shape::turned([[0.0, $y($from) + 0.0005], [$r * 0.8, $y($from) + 0.0005], [$r, $y($from + 0.02)], [$r, $y($to - 0.02)], [$r * 0.8, $y($to) - 0.0005], [0.0, $y($to) - 0.0005]], 'y', 36), $main);
            }
            $p->add(Shape::turned([[0.0, $y(0.1)], [$r * 0.44, $y(0.1)], [$r * 0.44, $y(0.62)], [0.0, $y(0.62)]], 'y', 24), ['color' => '#9C5A1E', 'roughness' => 0.2, 'metalness' => 0.0, 'label' => 'fluid in the column', 'finish' => 'lens']);
            $p->add(Shape::turned([[$r * 0.55, $y(0.1)], [$r * 0.55, $y(0.9)]], 'y', 32), $glass);
            $p->add(Shape::repeat(Shape::rod([$r * 0.84, $y(0.08), 0.0], [$r * 0.84, $y(0.92), 0.0], max(0.0012, $r * 0.07), 10), 4, 'y', 90.0), $main);
            $p->add(Shape::repeat(Shape::ring($r * 0.84, max(0.001, $r * 0.05), 'y', 36), 3, 'y', 0.0, [0.0, $h * 0.2, 0.0], Shape::pose([0.0, $y(0.3), 0.0])), $main);

            return ['Instrument: much taller than wide, drawn as an upright glass column between two ferrules in a cage.'];
        }
        $tilt = 30.0;
        $r = min($w / 2, $d / 2 / cos(deg2rad($tilt)) * 0.98, $h * 0.78) - 0.001;
        $deep = min($h * 0.62, $r * 0.9);
        $set = $p->set();
        $set->add(Shape::turned([[0.0, -$deep / 2], [$r * 0.6, -$deep / 2], [$r * 0.9, -$deep * 0.28], [$r * 0.97, $deep * 0.1], [$r * 0.97, $deep * 0.32], [0.0, $deep * 0.32]], 'y', 48), $main);
        $set->add(Shape::turned([[$r * 0.97, $deep * 0.3], [$r, $deep * 0.36], [$r, $deep * 0.45], [$r * 0.94, $deep * 0.5], [$r * 0.88, $deep * 0.44], [$r * 0.86, $deep * 0.34]], 'y', 56), $f->surfaces->trim() ?? $bare);
        $set->add(Shape::turned([[0.0, $deep * 0.35], [$r * 0.88, $deep * 0.35]], 'y', 48), ['color' => '#101318', 'roughness' => 0.2, 'metalness' => 0.0, 'label' => 'instrument face', 'finish' => 'plain']);
        $set->add(Shape::repeat(Shape::block($r * 0.03, $r * 0.11, 0.0008, 'xz', 0.0, 0.0), 21, 'y', 12.0, [0.0, 0.0, 0.0], Shape::pose([0.0, $deep * 0.36, -$r * 0.74])), ['color' => '#E6ECEF', 'roughness' => 0.4, 'metalness' => 0.0, 'label' => 'instrument marks', 'finish' => 'plain'], [0.0, 0.0, 0.0], [0.0, -120.0, 0.0]);
        $set->add(Shape::turned([[0.0, $deep * 0.45], [$r * 0.6, $deep * 0.44], [$r * 0.88, $deep * 0.42]], 'y', 48), $glass);
        $p->place($set, [0.0, 0.0, 0.0], [-$tilt, 0.0, 0.0]);

        return ['Instrument: one round gauge tilted 30 degrees to the rider; its face is an assumption.'];
    }

    /** @return list<string> */
    public static function plate(PartFrame $f, Pieces $p): array
    {
        [$w, $h, $d] = [$f->size[0] - 0.002, $f->size[1] - 0.002, $f->size[2] - 0.002];
        $thick = min(0.006, $d * 0.4);
        $z = -$d / 2 + $thick;
        $hole = Shape::rounded([[-$w * 0.45, -$h * 0.42], [$w * 0.45, -$h * 0.42], [$w * 0.45, $h * 0.42], [-$w * 0.45, $h * 0.42]], 0.006);
        $p->add(Shape::plate(Shape::rounded([[-$w / 2, -$h / 2], [$w / 2, -$h / 2], [$w / 2, $h / 2], [-$w / 2, $h / 2]], 0.01), $thick, 'xy', min(0.002, $thick * 0.3), [$hole]), null, [0.0, 0.0, $z]);
        $p->add(Shape::block($w * 0.92, $h * 0.86, $thick * 0.45, 'xy', 0.006, 0.0006), ['color' => '#E9E9E4', 'roughness' => 0.45, 'metalness' => 0.1, 'label' => 'blank plate', 'finish' => 'plain'], [0.0, 0.0, $z - $thick * 0.15]);
        foreach ([-1, 1] as $k) {
            $p->add(Shape::bolt(min(0.0045, $h * 0.05), 'z', -1), Surfaces::bare(), [$k * $w * 0.36, $h * 0.3, $z - $thick * 0.37]);
        }
        $p->add(Shape::block($w * 0.4, $h * 0.5, max(0.002, $d - $thick * 1.2), 'xy', 0.004, 0.001), Surfaces::dark(), [0.0, 0.0, $thick * 0.55]);

        return ['Licence plate: a blank plate in a frame facing the rear; no text.'];
    }

    /** @return list<string> */
    public static function electrics(PartFrame $f, Pieces $p): array
    {
        [$w, $h, $d] = array_map(static fn (float $v): float => $v * 0.94, $f->size);
        $p->add(Shape::plate(Shape::rounded([[-$w / 2, -$d / 2], [$w / 2, -$d / 2], [$w / 2, $d / 2], [-$w / 2, $d / 2]], min($w, $d) * 0.08), $h * 0.8, 'xz', min(0.006, $h * 0.1)), null, [0.0, -$h * 0.09, 0.0]);
        $dark = Surfaces::dark();
        $p->add(Shape::plate(Shape::rounded([[-$w * 0.48, -$d * 0.48], [$w * 0.48, -$d * 0.48], [$w * 0.48, $d * 0.48], [-$w * 0.48, $d * 0.48]], min($w, $d) * 0.08), $h * 0.1, 'xz', 0.003), $dark, [0.0, $h * 0.36, 0.0]);
        foreach ([-1, 1] as $k) {
            $p->add(Shape::rod([$k * $w * 0.3, $h * 0.4, $d * 0.3], [$k * $w * 0.3, $h * 0.47, $d * 0.3], min(0.008, $w * 0.06), 16), Surfaces::bare());
        }

        return ['Electrics: one closed box with a lid and two terminals; wiring is not drawn.'];
    }

    private static function faces(bool $given, int $way): string
    {
        return $given
            ? 'Lens: on the side of lens_centre along the motorcycle (the face of the extent nearest that point); it alone glows when the lamp is on, the housing stays unlit.'
            : 'Lens: the design gives no lens_centre off the middle of the axis, so the lens faces the '.($way > 0 ? 'front' : 'rear').' as its kind does; it alone glows when the lamp is on.';
    }
}
