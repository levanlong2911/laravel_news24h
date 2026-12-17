<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

/** Where the pieces of a part can be joined to: every straight run of a tube and the middle line of every solid, in the frame of the part, with the test whether a point lies in the piece. */
final class Reach
{
    /** @var float metres: a joint this near to a piece is reached */
    private const NEAR = 0.002;

    /** @var list<array{from: list<float>, to: list<float>, radius: float}> */
    private array $runs = [];

    /** @var list<array{from: list<float>, to: list<float>, holds: \Closure(list<float>): bool}> */
    private array $solids = [];

    /** @param  list<array<string, mixed>>  $children */
    public function __construct(array $children)
    {
        $this->read($children, [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]], [0.0, 0.0, 0.0]);
    }

    /** @return list<list<float>> the points of the pieces nearest to a target, equally near ones once each; none when a piece holds the target */
    public function feet(array $target): array
    {
        $feet = [];
        foreach ($this->runs as $run) {
            $foot = Vec::nearest($target, $run['from'], $run['to']);
            if (Vec::distance($target, $foot) <= $run['radius'] + self::NEAR) {
                return [];
            }
            $feet[] = $foot;
        }
        foreach ($this->solids as $solid) {
            if (($solid['holds'])($target)) {
                return [];
            }
            $feet[] = Vec::nearest($target, $solid['from'], $solid['to']);
        }
        if ($feet === []) {
            return [];
        }
        $least = min(array_map(static fn (array $foot): float => Vec::distance($target, $foot), $feet));
        $kept = [];
        foreach ($feet as $foot) {
            if (Vec::distance($target, $foot) <= $least + 0.001 && array_filter($kept, static fn (array $other): bool => Vec::distance($other, $foot) < 0.001) === []) {
                $kept[] = $foot;
            }
        }

        return $kept;
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @param  list<list<float>>  $turn  the columns of the turn and scale of the frame the children stand in
     * @param  list<float>  $at
     */
    private function read(array $children, array $turn, array $at): void
    {
        foreach ($children as $child) {
            $own = self::columns($child['transform']);
            $columns = array_map(static fn (array $c): array => self::apply($turn, $c), $own);
            $place = Vec::add(self::apply($turn, array_map('floatval', $child['transform']['position'])), $at);
            $generator = $child['generator'];
            if ($generator['type'] === 'assembly') {
                $this->read($generator['params']['children'], $columns, $place);

                continue;
            }
            $this->piece($generator['type'], $generator['params'], $columns, $place);
        }
    }

    private function piece(string $type, array $p, array $columns, array $at): void
    {
        $out = static fn (array $q): array => Vec::add(self::apply($columns, $q), $at);
        $in = static function (array $q) use ($columns, $at): array {
            $v = Vec::less($q, $at);

            // The columns stay at right angles: no piece is turned inside a pressed frame.
            return array_map(static fn (array $c): float => Vec::dot($v, $c) / max(1e-12, Vec::dot($c, $c)), $columns);
        };
        if ($type === 'tube') {
            for ($i = 1; $i < count($p['path']); $i++) {
                $this->runs[] = ['from' => $out($p['path'][$i - 1]), 'to' => $out($p['path'][$i]), 'radius' => (float) $p['radius_m']];
            }

            return;
        }
        [$from, $to, $holds] = match ($type) {
            'lathe' => isset($p['arc_deg']) ? self::arc($p) : self::turned($p['profile'], $p['axis']),
            'extrude' => self::plate($p),
            'skin' => self::skin($p['rows']),
            default => [null, null, null],
        };
        if ($from !== null) {
            $this->solids[] = ['from' => $out($from), 'to' => $out($to), 'holds' => static fn (array $q): bool => $holds($in($q))];
        }
    }

    /** @return array{0: list<float>, 1: list<float>, 2: \Closure(list<float>): bool} */
    private static function turned(array $profile, string $axis): array
    {
        $i = array_search($axis, ['x', 'y', 'z'], true);
        $heights = array_column($profile, 1);
        $end = static fn (float $h): array => [$i === 0 ? $h : 0.0, $i === 1 ? $h : 0.0, $i === 2 ? $h : 0.0];

        return [$end(min($heights)), $end(max($heights)), static function (array $q) use ($profile, $i): bool {
            $h = $q[$i];
            $r = sqrt(max(0.0, Vec::dot($q, $q) - $h * $h));
            $reach = -1.0;
            for ($k = 1; $k < count($profile); $k++) {
                [[$r0, $h0], [$r1, $h1]] = [$profile[$k - 1], $profile[$k]];
                if (abs($h1 - $h0) < 1e-12) {
                    $reach = abs($h - $h0) <= self::NEAR ? max($reach, $r0, $r1) : $reach;
                } elseif (($h - $h0) * ($h - $h1) <= 0) {
                    $reach = max($reach, $r0 + ($r1 - $r0) * ($h - $h0) / ($h1 - $h0));
                }
            }

            return $r <= $reach + self::NEAR;
        }];
    }

    /** @return array{0: list<float>, 1: list<float>, 2: \Closure(list<float>): bool} the middle of the arc and the ring its section sweeps */
    private static function arc(array $p): array
    {
        $radii = array_column($p['profile'], 0);
        $heights = array_column($p['profile'], 1);
        [$low, $high] = [min($radii), max($radii)];
        $middle = deg2rad(array_sum($p['arc_deg']) / 2);
        $place = static fn (float $r, float $h, float $turn): array => match ($p['axis']) {
            'x' => [$h, $r * cos($turn), $r * sin($turn)],
            'y' => [$r * sin($turn), $h, $r * cos($turn)],
            default => [$r * sin($turn), $r * cos($turn), $h],
        };
        $h = (min($heights) + max($heights)) / 2;

        return [$place($high, $h, $middle - 0.02), $place($high, $h, $middle + 0.02), static function (array $q) use ($p, $low, $high, $heights): bool {
            [$a, $b, $h] = match ($p['axis']) {
                'x' => [$q[1], $q[2], $q[0]],
                'y' => [$q[2], $q[0], $q[1]],
                default => [$q[1], $q[0], $q[2]],
            };
            $turn = rad2deg(atan2($b, $a));
            $middle = array_sum($p['arc_deg']) / 2;
            $off = abs(fmod($turn - $middle + 540.0 + 360.0 * 4, 360.0) - 180.0);

            return $off <= ($p['arc_deg'][1] - $p['arc_deg'][0]) / 2 && hypot($a, $b) >= $low - self::NEAR && hypot($a, $b) <= $high + self::NEAR && $h >= min($heights) - self::NEAR && $h <= max($heights) + self::NEAR;
        }];
    }

    /** @return array{0: list<float>, 1: list<float>, 2: \Closure(list<float>): bool} */
    private static function plate(array $p): array
    {
        // The axes of the outline (u, v) and of the depth: xy: X Y Z; yz: Y Z X; xz: X Z Y.
        [$iu, $iv, $id] = ['xy' => [0, 1, 2], 'yz' => [1, 2, 0], 'xz' => [0, 2, 1]][$p['plane']];
        $half = $p['depth_m'] / 2;
        $u = array_sum(array_column($p['shape'], 0)) / count($p['shape']);
        $v = array_sum(array_column($p['shape'], 1)) / count($p['shape']);
        $put = static function (float $d) use ($iu, $iv, $id, $u, $v): array {
            $point = [0.0, 0.0, 0.0];
            [$point[$iu], $point[$iv], $point[$id]] = [$u, $v, $d];

            return $point;
        };

        return [$put(-$half), $put($half), static fn (array $q): bool => abs($q[$id]) <= $half + self::NEAR && self::within($p['shape'], $q[$iu], $q[$iv])];
    }

    /** @return array{0: list<float>, 1: list<float>, 2: \Closure(list<float>): bool} */
    private static function skin(array $rows): array
    {
        $middle = static fn (array $row): array => [(float) ($row['centre'] ?? 0), ($row['top'] + $row['bottom']) / 2, (float) $row['at']];

        return [$middle($rows[0]), $middle($rows[count($rows) - 1]), static function (array $q) use ($rows): bool {
            for ($i = 1; $i < count($rows); $i++) {
                [$a, $b] = [$rows[$i - 1], $rows[$i]];
                if ($q[2] < $a['at'] - self::NEAR || $q[2] > $b['at'] + self::NEAR) {
                    continue;
                }
                $t = max(0.0, min(1.0, ($q[2] - $a['at']) / max(1e-9, $b['at'] - $a['at'])));
                $mix = static fn (string $field): float => ($a[$field] ?? 0.0) + (($b[$field] ?? 0.0) - ($a[$field] ?? 0.0)) * $t;
                if (abs($q[0] - $mix('centre')) <= $mix('half') + self::NEAR && $q[1] <= $mix('top') + self::NEAR && $q[1] >= $mix('bottom') - self::NEAR) {
                    return true;
                }
            }

            return false;
        }];
    }

    private static function within(array $polygon, float $u, float $v): bool
    {
        $inside = false;
        for ($i = 0, $count = count($polygon), $j = $count - 1; $i < $count; $j = $i++) {
            [[$ui, $vi], [$uj, $vj]] = [$polygon[$i], $polygon[$j]];
            $foot = Vec::nearest([$u, $v, 0.0], [$ui, $vi, 0.0], [$uj, $vj, 0.0]);
            if (hypot($u - $foot[0], $v - $foot[1]) <= self::NEAR) {
                return true;
            }
            if (($vi > $v) !== ($vj > $v) && $u < ($uj - $ui) * ($v - $vi) / ($vj - $vi) + $ui) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** @return list<list<float>> the columns of the turn and scale of a transform (Euler XYZ: Z first, then Y, then X) */
    private static function columns(array $transform): array
    {
        [$x, $y, $z] = array_map(static fn (float|int $v): float => deg2rad((float) $v), $transform['rotation_deg']);
        $columns = [];
        foreach ([0, 1, 2] as $i) {
            $p = [0.0, 0.0, 0.0];
            $p[$i] = (float) $transform['scale'][$i];
            $p = [$p[0] * cos($z) - $p[1] * sin($z), $p[0] * sin($z) + $p[1] * cos($z), $p[2]];
            $p = [$p[0] * cos($y) + $p[2] * sin($y), $p[1], -$p[0] * sin($y) + $p[2] * cos($y)];
            $columns[] = [$p[0], $p[1] * cos($x) - $p[2] * sin($x), $p[1] * sin($x) + $p[2] * cos($x)];
        }

        return $columns;
    }

    /** @return list<float> */
    private static function apply(array $columns, array $p): array
    {
        return Vec::add(Vec::add(Vec::times($columns[0], (float) $p[0]), Vec::times($columns[1], (float) $p[1])), Vec::times($columns[2], (float) $p[2]));
    }
}
