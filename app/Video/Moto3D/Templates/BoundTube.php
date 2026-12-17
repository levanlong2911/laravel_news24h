<?php

declare(strict_types=1);

namespace App\Video\Moto3D\Templates;

use RuntimeException;

/**
 * What a geometry binding of the design (Moto3DPartGeometryBindings) builds: a straight tube between two technical points,
 * and the crest of a body that runs under such a tube. Every number of the tube is the design's; nothing is moved.
 */
final class BoundTube
{
    /** @var float metres from one section of a body under a tube to the next: between two of them the surface runs as straight as the tube does */
    private const STEP = 0.012;

    /**
     * @param  array<string, mixed>  $binding  straight_tube, as Moto3DPartGeometryBindings::resolve() gives it
     * @return list<string>
     *
     * @throws RuntimeException naming the binding and the field when an end, its coordinates, the length or the diameter does not make a tube
     */
    public static function straight(PartFrame $f, Pieces $p, array $binding): array
    {
        $bound = "Part {$f->id} · binding {$binding['binding_id']}";
        $ends = [];
        foreach (['start_anchor', 'end_anchor'] as $role) {
            $end = $f->anchors[$binding[$role]] ?? throw new RuntimeException("{$bound} · {$role}: part không có anchor {$binding[$role]}.");
            if (count($end) !== 3 || array_filter($end, static fn (float|int $value): bool => ! is_finite((float) $value)) !== []) {
                throw new RuntimeException("{$bound} · {$role}: anchor {$binding[$role]} phải có ba tọa độ hữu hạn.");
            }
            $ends[] = $end;
        }
        if (Vec::distance($ends[0], $ends[1]) <= 1e-9) {
            throw new RuntimeException("{$bound} · end_anchor: hai đầu {$binding['start_anchor']} và {$binding['end_anchor']} trùng nhau — đường ống có chiều dài bằng 0.");
        }
        $diameter = $binding['diameter'];
        if ($diameter['unit'] !== 'mm') {
            throw new RuntimeException("{$bound} · diameter_source.unit: đơn vị {$diameter['unit']} không được hỗ trợ (chỉ mm).");
        }
        if ((! is_int($diameter['value']) && ! is_float($diameter['value'])) || ! is_finite((float) $diameter['value']) || $diameter['value'] <= 0) {
            throw new RuntimeException("{$bound} · diameter_source: đường kính phải là số hữu hạn lớn hơn 0.");
        }
        $p->add(Shape::rod($ends[0], $ends[1], $diameter['value'] / 2000));

        return ["Straight tube of binding {$binding['binding_id']}: from anchor {$binding['start_anchor']} to anchor {$binding['end_anchor']} of the design; radius = {$diameter['feature_id']}.measures.{$diameter['measure_key']} {$diameter['value']} {$diameter['unit']} (basis ".($diameter['basis'] ?? 'not given').') / 2; its 20 sides are a tessellation assumption.'];
    }

    /**
     * The sections of a body (Shape::skin()) brought under the tube a crest_under_tube binding runs over it. In a plane
     * across Z the tube is an ellipse: the band it covers across the body (half width) and its underside (half height)
     * follow from its axis and radius. Where the tube passes over the body a section stands every STEP; the top of each
     * comes down until its outline, over the whole band the tube covers, is at or under the underside of the tube. Widths,
     * undersides and centres stay.
     *
     * @param  list<array<string, float>>  $rows  in the frame of the part
     * @param  array{binding_id: string, part_id: string, start_anchor: string, end_anchor: string, start: list<float>, end: list<float>, radius_m: float}  $tube  in the frame of the part
     * @param  array<string, list<float>>  $points  the technical points the body passes through, where the design gives them, by name
     * @param  float  $above  what stands out above the sections along the middle (a ridge)
     * @return list<array<string, float>>
     *
     * @throws RuntimeException with the section and the coordinates (frame of the part, mm) when the tube has no length, runs across Z or over no part of the body, a technical point would have to come down, or a section keeps less than 4 % of the height of the extent under the tube
     */
    public static function under(PartFrame $f, array $rows, array $tube, array $points, float $above): array
    {
        $where = "Part {$f->id} · ống {$tube['part_id']} (binding {$tube['binding_id']})";
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $ellipse = self::across($tube, $where);
        $first = $rows[0]['at'];
        $last = $rows[count($rows) - 1]['at'];
        [$from, $to] = [$ellipse['from'], $ellipse['to']];
        if ($to < $first || $from > $last) {
            throw new RuntimeException("{$where}: ống chạy từ Z ".self::mm($from).' tới '.self::mm($to).' mm, ngoài thân (Z '.self::mm($first).' – '.self::mm($last).' mm, khung part); không có đỉnh nào nằm dưới nó.');
        }
        foreach ($points as $name => $point) {
            $under = self::underside($ellipse, $point[2], $point[0]);
            if ($under !== null && $point[1] > $under + 1e-6) {
                throw new RuntimeException("{$where} · xung đột: điểm kỹ thuật {$name} cao hơn đáy ống — tiết diện Z ".self::mm($point[2]).' mm (khung part): đáy ống ở Y '.self::mm($under).' mm, điểm ở Y '.self::mm($point[1]).' mm; template không tự dời điểm.');
            }
        }
        $fields = array_keys($rows[0]);
        $table = array_map(static fn (array $row): array => array_map(static fn (string $field): float => (float) $row[$field], $fields), $rows);
        [$start, $end] = [max($from, $first), min($to, $last)];
        $steps = max(1, (int) ceil(($end - $start) / self::STEP));
        for ($i = 0; $i <= $steps; $i++) {
            $z = $start + ($end - $start) * $i / $steps;
            if (array_filter($rows, static fn (array $row): bool => abs($row['at'] - $z) < self::STEP / 4) === []) {
                $rows[] = ['at' => $z] + array_combine($fields, array_map(static fn (int $column): float => Shape::between($table, $z, $column), array_keys($fields)));
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        foreach ($rows as $index => $row) {
            if ($row['at'] < $from - self::STEP / 4 || $row['at'] > $to + self::STEP / 4) {
                continue;
            }
            $highest = self::highest($row, $ellipse, $above);
            if ($highest === null || $row['top'] <= $highest) {
                continue;
            }
            if ($highest - $row['bottom'] < 0.04 * $f->size[1]) {
                throw new RuntimeException("{$where} · xung đột: dưới ống không còn đủ chiều cao cho thân (cần ít nhất ".self::mm(0.04 * $f->size[1]).' mm, còn '.self::mm($highest - $row['bottom']).' mm) — tiết diện Z '.self::mm($row['at']).' mm (khung part): đỉnh thân Y '.self::mm($row['top']).' mm, đáy thân Y '.self::mm($row['bottom']).' mm.');
            }
            $rows[$index]['top'] = $highest;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $tube  see under()
     * @return ?float the height of the underside of the tube over a place, in the frame of the part; null where it does not pass over it
     */
    public static function over(array $tube, float $x, float $z, float $around = 0.0): ?float
    {
        return self::underside(self::across($tube, "ống {$tube['part_id']} (binding {$tube['binding_id']})"), $z, $x, $around);
    }

    /**
     * What else of a body reaches into the tube a crest_under_tube binding runs its crest under: a lug the template runs to
     * a joint of the design reaches into the tube by design only when that joint joins the part to the part of the tube — a
     * link the design draws there, kept as built and recorded with its joint and coordinates; a lug reaching into the tube
     * at any other joint covers the tube by accident and is a conflict.
     *
     * @param  list<array{joint: string, from: list<float>, to: list<float>, radius: float}>  $lugs  Pieces::built()
     * @param  array{binding_id: string, part_id: string, start: list<float>, end: list<float>, radius_m: float}  $tube  in the frame of the part
     * @return list<string> one assumption for each lug that reaches into the tube at a joint of the part and the part of the tube
     *
     * @throws RuntimeException with the joint and the coordinates (frame of the part, mm) when a lug reaches into the tube at a joint that does not join the part to the part of the tube
     */
    public static function links(PartFrame $f, array $lugs, array $tube): array
    {
        $found = [];
        foreach ($lugs as $lug) {
            $gap = self::gap($lug['from'], $lug['to'], array_map('floatval', $tube['start']), array_map('floatval', $tube['end']));
            if ($gap >= $tube['radius_m'] + $lug['radius'] - 1e-9) {
                continue;
            }
            $joint = null;
            foreach ((array) ($f->design['connections'] ?? []) as $n => $connection) {
                if ((string) ($connection['id'] ?? $n) === $lug['joint']) {
                    $joint = $connection;
                }
            }
            $others = array_values(array_diff(array_map('strval', (array) ($joint['between'] ?? [])), [$f->id]));
            $kind = (string) ($joint['kind'] ?? '');
            $point = '('.implode(', ', array_map(static fn (string $axis): string => (string) round((float) ($joint['point'][$axis] ?? 0), 1), ['x', 'y', 'z'])).') mm';
            if (! in_array($tube['part_id'], $others, true)) {
                throw new RuntimeException("Part {$f->id} · ống {$tube['part_id']} (binding {$tube['binding_id']}) · xung đột: vấu tới khớp {$lug['joint']} ({$kind} giữa {$f->id} và ".implode(', ', $others)." tại điểm thiết kế {$point}) lồng vào ống — đầu vấu [".implode(', ', array_map(self::mm(...), $lug['to'])).'] mm (khung part), vấu cách trục ống '.self::mm($gap).' mm, bán kính ống '.self::mm($tube['radius_m']).' mm, bán kính vấu '.self::mm($lug['radius'])." mm; thiết kế không nối {$f->id} với {$tube['part_id']} ở đó, template không tự dời khớp.");
            }
            $found[] = "Link to tube {$tube['part_id']}: the lug to joint {$lug['joint']} ({$kind} between {$f->id} and ".implode(', ', $others)." at design point {$point}) reaches into the tube — it comes within ".self::mm($gap).' mm of its axis (radius '.self::mm($tube['radius_m']).' mm, lug radius '.self::mm($lug['radius']).' mm); the design joins the two parts there, so this is the link, not the body covering the tube, and it is kept as built.';
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $tube
     * @return array{start: list<float>, direction: list<float>, from: float, to: float, half_height: float, half_width: float} the tube as a plane across Z cuts it
     *
     * @throws RuntimeException when it has no length or does not run along Z
     */
    private static function across(array $tube, string $where): array
    {
        $start = array_map('floatval', $tube['start']);
        $end = array_map('floatval', $tube['end']);
        $direction = Vec::less($end, $start);
        $length = Vec::length($direction);
        if ($length <= 1e-9) {
            throw new RuntimeException("{$where}: hai đầu {$tube['start_anchor']} và {$tube['end_anchor']} của ống trùng nhau — đường ống có chiều dài bằng 0.");
        }
        if (abs($direction[2]) <= 1e-6 * $length) {
            throw new RuntimeException("{$where}: ống không chạy dọc thân (từ [".implode(', ', array_map(self::mm(...), $start)).'] tới ['.implode(', ', array_map(self::mm(...), $end)).'] mm, khung part) nên không có đỉnh nào nằm dưới nó.');
        }
        [$dx, $dy, $dz] = Vec::times($direction, 1 / $length);
        $radius = (float) $tube['radius_m'];
        $sideways = $dx ** 2 + $dy ** 2;
        $reach = $radius * sqrt($sideways);

        return [
            'start' => $start,
            'direction' => $direction,
            'from' => min($start[2], $end[2]) - $reach,
            'to' => max($start[2], $end[2]) + $reach,
            'half_height' => $sideways <= 1e-18 ? $radius : $radius * sqrt(($dy ** 2 + $dx ** 2 * $dz ** 2) / ($dz ** 2 * $sideways)),
            'half_width' => $sideways <= 1e-18 ? $radius : $radius * sqrt(($dx ** 2 + $dy ** 2 * $dz ** 2) / ($dz ** 2 * $sideways)),
        ];
    }

    /**
     * @param  array<string, mixed>  $ellipse  across()
     * @param  float  $around  metres around the place that count with it
     */
    private static function underside(array $ellipse, float $z, float $x, float $around = 0.0): ?float
    {
        if ($z < $ellipse['from'] - $around || $z > $ellipse['to'] + $around) {
            return null;
        }
        $at = static fn (float $z): array => [$ellipse['start'][0] + ($z - $ellipse['start'][2]) / $ellipse['direction'][2] * $ellipse['direction'][0], $ellipse['start'][1] + ($z - $ellipse['start'][2]) / $ellipse['direction'][2] * $ellipse['direction'][1]];
        if (abs($at($z)[0] - $x) > $ellipse['half_width'] + $around) {
            return null;
        }

        return min(array_map(static fn (float $z): float => $at($z)[1], [$z - $around, $z, $z + $around])) - $ellipse['half_height'];
    }

    /**
     * @param  array<string, float>  $row  a section: half, bottom, centre, belt and upper as Shape::skin() takes them
     * @param  array<string, mixed>  $ellipse
     * @return ?float the highest its top may be; null when the tube passes beside it
     */
    private static function highest(array $row, array $ellipse, float $above): ?float
    {
        $x = $ellipse['start'][0] + ($row['at'] - $ellipse['start'][2]) / $ellipse['direction'][2] * $ellipse['direction'][0];
        $off = max(0.0, abs($row['centre'] - $x) - $ellipse['half_width']);
        if ($off >= $row['half']) {
            return null;
        }
        $under = $ellipse['start'][1] + ($row['at'] - $ellipse['start'][2]) / $ellipse['direction'][2] * $ellipse['direction'][1] - $ellipse['half_height'];
        $belt = $row['belt'] ?? 0.5;
        $upper = $row['upper'] ?? 2.4;
        $share = $belt + (1 - $belt) * (1 - ($off / $row['half']) ** $upper) ** (1 / $upper);

        return $off > 0.0 ? $row['bottom'] + ($under - $row['bottom']) / $share : $under - $above;
    }

    /** @return float the least distance between the segment p1–q1 and the segment p2–q2 */
    private static function gap(array $p1, array $q1, array $p2, array $q2): float
    {
        $d1 = Vec::less($q1, $p1);
        $d2 = Vec::less($q2, $p2);
        $r = Vec::less($p1, $p2);
        [$a, $e, $f, $c, $b] = [Vec::dot($d1, $d1), Vec::dot($d2, $d2), Vec::dot($d2, $r), Vec::dot($d1, $r), Vec::dot($d1, $d2)];
        $clamp = static fn (float $value): float => max(0.0, min(1.0, $value));
        [$s, $t] = [0.0, 0.0];
        if ($a <= 1e-18 && $e > 1e-18) {
            $t = $clamp($f / $e);
        } elseif ($a > 1e-18 && $e <= 1e-18) {
            $s = $clamp(-$c / $a);
        } elseif ($a > 1e-18) {
            $denominator = $a * $e - $b * $b;
            $s = $denominator > 1e-18 ? $clamp(($b * $f - $c * $e) / $denominator) : 0.0;
            $t = ($b * $s + $f) / $e;
            if ($t < 0 || $t > 1) {
                $t = $clamp($t);
                $s = $clamp(($b * $t - $c) / $a);
            }
        }

        return Vec::distance(Vec::add($p1, Vec::times($d1, $s)), Vec::add($p2, Vec::times($d2, $t)));
    }

    private static function mm(float $value): string
    {
        return (string) round($value * 1000, 1);
    }
}
