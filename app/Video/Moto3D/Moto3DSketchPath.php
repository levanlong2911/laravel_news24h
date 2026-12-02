<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The design drawing on a drawing surface of the set, in two layers, all in the frame of that surface (metres):
 * the sketch already on the paper when the shot starts (what the shot names as drawn: the parts it presents as a
 * drawing — a wheel as the circle of its extent round the centre of its extent, the body as its top profile) and the
 * stroke drawn in the shot, the top profile of the body parts drawn (every drawn part but the wheels) from the front
 * end of the first to the rear end of the last.
 *
 * Paper: the first point of the surface in the prop catalogue of kind surface, else support, that has an area (a set
 * component: frac of its size; a prop: size_m times its scale); its centre is the point, its normal the point normal.
 * The drawing lies in the side view of the design (x along the vehicle, z up, millimetres): the front of the vehicle
 * toward −right, up toward the area axis y when the area stands, else away from the front of the surface (−Z);
 * the box of every drawn part is fitted into the area less MARGIN_SHARE on each side at one scale, centred across
 * and standing on the lower margin (a side view stands on its ground line; on a lying area the lower margin is the
 * edge at the front of the surface, where the person drawing stands, so the profile stays within reach).
 *
 * Top profile: from the design only. A part that contains another drawn part (a `contains` relation) leaves the span
 * of that part to it. On the span left to a part: its design points in the upper half of its extent; the top of its
 * extent (z_max) at the middle of the longest stretch without a point when no point reaches it within
 * PEAK_TOLERANCE_MM; a contained part also at both its ends; the first and last part at the outer ends; an end takes
 * the height of the nearest sample of its part. Every sample that is not a design point is a gap of the design the
 * result names, with what it assumed. The line is the monotone cubic through the samples (it passes every sample, never
 * overshoots between two), resampled every STEP_M on the paper. A drawn part without an extent, or no body part, leaves
 * the stroke null with the gap named: no straight line stands in for it.
 */
final class Moto3DSketchPath
{
    public const VERSION = 'moto-3d-sketch-path-v1';

    /** @var float the share of the paper area kept free on each side of the drawing */
    public const MARGIN_SHARE = 0.1;

    /** @var float a design point this close under the top of its part's extent, in millimetres, is that top */
    public const PEAK_TOLERANCE_MM = 5.0;

    /** @var float the spacing of the drawn line on the paper, in metres */
    public const STEP_M = 0.01;

    /** @var int the segments of a wheel circle */
    public const CIRCLE_SEGMENTS = 48;

    /** @var int the most points one line may hold (the path of a draw_stroke) */
    public const MAX_POINTS = 256;

    /** @var float two samples closer than this along the vehicle, in millimetres, are one */
    private const SAME_X_MM = 0.5;

    /**
     * The drawing of a shot on a surface: null when the shot presents no part as a drawing.
     *
     * @param  array<string, mixed>  $shot  the approved shot (its parts with their presentation)
     * @param  array<string, array<string, mixed>>  $designParts  the parts of the approved design by id
     * @param  array<string, array<string, mixed>>  $modelParts  the parts of the 3D model manifest by part_id (a wheel is a part with an anchor of kind axle)
     * @param  ?array{type: string, size: list<float>}  $component  the set component drawn on, null for a prop
     * @param  ?array{prop_id: string, scale?: float}  $prop  the prop drawn on, null for a set component
     * @param  float  $liftM  how far the lines sit off the face along its normal
     * @return ?array<string, mixed> build()
     */
    public static function forShot(array $shot, array $designParts, array $modelParts, ?array $component, ?array $prop = null, float $liftM = 0.0): ?array
    {
        $drawn = [];

        foreach ((array) ($shot['parts'] ?? []) as $row) {
            if (is_array($row) && ($row['presentation'] ?? null) === 'drawing' && is_string($row['part'] ?? null) && ! in_array($row['part'], $drawn, true)) {
                $drawn[] = $row['part'];
            }
        }

        if ($drawn === []) {
            return null;
        }

        $wheels = array_values(array_filter($drawn, static function (string $id) use ($modelParts): bool {
            foreach ((array) ($modelParts[$id]['anchors'] ?? []) as $anchor) {
                if (is_array($anchor) && ($anchor['kind'] ?? null) === 'axle') {
                    return true;
                }
            }

            return false;
        }));
        $paper = match (true) {
            $component !== null => self::componentPaper((string) ($component['type'] ?? ''), (array) ($component['size'] ?? [])),
            $prop !== null => self::propPaper((string) ($prop['prop_id'] ?? ''), (float) ($prop['scale'] ?? 1.0)),
            default => null,
        };

        return self::build($designParts, $drawn, $wheels, $paper, $liftM);
    }

    /**
     * @param  list<float>  $size  [x, height, z] of the component
     * @return ?array{point: string, origin: list<float>, normal: list<float>, right: list<float>, up: list<float>, size_m: list<float>} the paper on a set component, null when its type has no point with an area
     */
    public static function componentPaper(string $type, array $size): ?array
    {
        $entry = Moto3DPropCatalog::component($type);

        if ($entry === null || count($size) !== 3) {
            return null;
        }

        $resolved = Moto3DPropCatalog::componentPoints($type, array_map('floatval', array_values($size)));

        foreach (['surface', 'support'] as $kind) {
            foreach ((array) $entry['points'] as $name => $point) {
                $area = $point['area'] ?? null;

                if (($point['kind'] ?? null) === $kind && is_array($area) && isset($resolved[$name])) {
                    $axes = array_values((array) $area['axes']);
                    $frac = array_values((array) $area['frac']);
                    $index = ['x' => 0, 'y' => 1, 'z' => 2];

                    return self::paperFrame((string) $name, $resolved[$name]['position'], $resolved[$name]['normal'], $axes, [(float) $frac[0] * (float) $size[$index[$axes[0]]], (float) $frac[1] * (float) $size[$index[$axes[1]]]]);
                }
            }
        }

        return null;
    }

    /** @return ?array{point: string, origin: list<float>, normal: list<float>, right: list<float>, up: list<float>, size_m: list<float>} the paper on a prop at a scale, null when the prop has no point with an area */
    public static function propPaper(string $propId, float $scale = 1.0): ?array
    {
        $entry = Moto3DPropCatalog::prop($propId);

        if ($entry === null) {
            return null;
        }

        $resolved = Moto3DPropCatalog::propPoints($propId, $scale);

        foreach (['surface', 'support'] as $kind) {
            foreach ((array) $entry['points'] as $name => $point) {
                $area = $point['area'] ?? null;

                if (($point['kind'] ?? null) === $kind && is_array($area) && isset($resolved[$name])) {
                    $size = array_values((array) $area['size_m']);

                    return self::paperFrame((string) $name, $resolved[$name]['position'], $resolved[$name]['normal'], array_values((array) $area['axes']), [(float) $size[0] * $scale, (float) $size[1] * $scale]);
                }
            }
        }

        return null;
    }

    /**
     * The two layers of a design drawing (see the class comment).
     *
     * @param  array<string, array<string, mixed>>  $designParts  the parts of the approved design by id
     * @param  list<string>  $drawn  the parts drawn, in the order of the shot
     * @param  list<string>  $wheels  the drawn parts that are wheels
     * @param  ?array<string, mixed>  $paper  componentPaper() or propPaper(); null when the surface has none
     * @return array{version: string, status: string, paper: ?array<string, mixed>, scale: ?float, stroke: ?list<list<float>>, stroke_parts: list<string>, samples: list<array{part: string, basis: string, name: ?string, x_mm: float, z_mm: float}>, underlay: list<array{part: string, kind: string, path: list<list<float>>}>, gaps: list<array{part: ?string, field: string, basis: string, assumed: ?array<string, float>}>}
     */
    public static function build(array $designParts, array $drawn, array $wheels, ?array $paper, float $liftM = 0.0): array
    {
        $gaps = [];
        $boxes = [];

        foreach ($drawn as $id) {
            $box = self::box($designParts[$id] ?? null);

            if ($box === null) {
                $gaps[] = ['part' => $id, 'field' => 'extent', 'basis' => "Thiết kế không có extent (x_from, x_to, z_min, z_max) của part {$id} được vẽ — không biết nó nằm đâu trên bản vẽ.", 'assumed' => null];
            } else {
                $boxes[$id] = $box;
            }
        }

        $body = array_values(array_filter(array_keys($boxes), static fn (string $id): bool => ! in_array($id, $wheels, true)));

        if ($body === []) {
            $gaps[] = ['part' => null, 'field' => 'parts', 'basis' => 'Shot không vẽ part thân xe nào có extent (chỉ bánh xe hoặc không có part) — không có đường hình dáng để vẽ.', 'assumed' => null];
        }

        if ($paper === null) {
            $gaps[] = ['part' => null, 'field' => 'paper', 'basis' => 'Mặt vẽ không có điểm có vùng (area) trong thư viện đạo cụ — không biết khổ giấy.', 'assumed' => null];
        }

        $result = ['version' => self::VERSION, 'status' => 'missing', 'paper' => $paper, 'scale' => null, 'stroke' => null, 'stroke_parts' => $body, 'samples' => [], 'underlay' => [], 'gaps' => $gaps];

        if (array_filter($gaps, static fn (array $gap): bool => $gap['assumed'] === null) !== []) {
            return $result;
        }

        $all = array_values($boxes);
        $x0 = min(array_column($all, 'x_from'));
        $x1 = max(array_column($all, 'x_to'));
        $z0 = min(array_column($all, 'z_min'));
        $z1 = max(array_column($all, 'z_max'));
        $inner = 1 - 2 * self::MARGIN_SHARE;
        $scale = min($paper['size_m'][0] * $inner / max($x1 - $x0, 1e-9), $paper['size_m'][1] * $inner / max($z1 - $z0, 1e-9));
        $centre = ($x0 + $x1) / 2;
        $ground = -$paper['size_m'][1] / 2 + self::MARGIN_SHARE * $paper['size_m'][1];
        $map = static function (float $x, float $z) use ($paper, $scale, $centre, $ground, $z0, $liftM): array {
            $u = ($x - $centre) * $scale;
            $v = $ground + ($z - $z0) * $scale;
            $out = [];

            for ($k = 0; $k < 3; $k++) {
                $out[] = $paper['origin'][$k] + $paper['right'][$k] * $u + $paper['up'][$k] * $v + $paper['normal'][$k] * $liftM;
            }

            return $out;
        };
        [$samples, $gaps] = self::samples($designParts, $body, $boxes, $gaps);
        $line = self::curve($samples, $scale);
        $stroke = array_map(static fn (array $p): array => $map($p[0], $p[1]), $line);
        $underlay = [];

        foreach ($drawn as $id) {
            if (in_array($id, $wheels, true) && isset($boxes[$id])) {
                $box = $boxes[$id];
                $cx = ($box['x_from'] + $box['x_to']) / 2;
                $cz = ($box['z_min'] + $box['z_max']) / 2;
                $r = min($box['x_to'] - $box['x_from'], $box['z_max'] - $box['z_min']) / 2;
                $circle = [];

                for ($k = 0; $k <= self::CIRCLE_SEGMENTS; $k++) {
                    $a = 2 * M_PI * ($k % self::CIRCLE_SEGMENTS) / self::CIRCLE_SEGMENTS;
                    $circle[] = $map($cx + $r * cos($a), $cz + $r * sin($a));
                }

                $underlay[] = ['part' => $id, 'kind' => 'wheel', 'path' => $circle];
            }
        }

        $underlay[] = ['part' => implode(',', $body), 'kind' => 'profile', 'path' => $stroke];

        return ['version' => self::VERSION, 'status' => $gaps === [] ? 'complete' : 'assumed', 'paper' => $paper, 'scale' => $scale, 'stroke' => $stroke, 'stroke_parts' => $body, 'samples' => $samples, 'underlay' => $underlay, 'gaps' => $gaps];
    }

    /**
     * @param  list<float>  $origin
     * @param  ?list<float>  $normal
     * @param  list<string>  $axes  the two axes of the area
     * @param  list<float>  $size  the area along those axes
     * @return array{point: string, origin: list<float>, normal: list<float>, right: list<float>, up: list<float>, size_m: list<float>}
     */
    private static function paperFrame(string $name, array $origin, ?array $normal, array $axes, array $size): array
    {
        $unit = ['x' => [1.0, 0.0, 0.0], 'y' => [0.0, 1.0, 0.0], 'z' => [0.0, 0.0, 1.0]];
        $upAxis = in_array('y', $axes, true) ? 'y' : 'z';
        $rightAxis = $axes[0] === $upAxis ? $axes[1] : $axes[0];
        $up = $upAxis === 'y' ? $unit['y'] : [0.0, 0.0, -1.0];
        $width = $axes[0] === $rightAxis ? $size[0] : $size[1];
        $height = $axes[0] === $rightAxis ? $size[1] : $size[0];

        return ['point' => $name, 'origin' => array_map('floatval', $origin), 'normal' => $normal === null ? [0.0, 1.0, 0.0] : array_map('floatval', $normal), 'right' => $unit[$rightAxis], 'up' => $up, 'size_m' => [$width, $height]];
    }

    /** @return ?array{x_from: float, x_to: float, z_min: float, z_max: float} the side view of a design part's extent, null without one */
    private static function box(mixed $part): ?array
    {
        $extent = is_array($part) && ($part['present'] ?? true) !== false ? ($part['extent'] ?? null) : null;

        foreach (['x_from', 'x_to', 'z_min', 'z_max'] as $key) {
            if (! is_array($extent) || ! is_int($extent[$key] ?? null) && ! is_float($extent[$key] ?? null)) {
                return null;
            }
        }

        $box = ['x_from' => (float) $extent['x_from'], 'x_to' => (float) $extent['x_to'], 'z_min' => (float) $extent['z_min'], 'z_max' => (float) $extent['z_max']];

        return $box['x_to'] > $box['x_from'] && $box['z_max'] > $box['z_min'] ? $box : null;
    }

    /**
     * The samples of the top profile and the gaps they assume (see the class comment), in order along the vehicle.
     *
     * @param  array<string, array<string, mixed>>  $designParts
     * @param  list<string>  $body
     * @param  array<string, array{x_from: float, x_to: float, z_min: float, z_max: float}>  $boxes
     * @param  list<array<string, mixed>>  $gaps
     * @return array{0: list<array{part: string, basis: string, name: ?string, x_mm: float, z_mm: float}>, 1: list<array<string, mixed>>}
     */
    private static function samples(array $designParts, array $body, array $boxes, array $gaps): array
    {
        usort($body, static fn (string $a, string $b): int => [$boxes[$a]['x_from'], $boxes[$a]['x_to'], $a] <=> [$boxes[$b]['x_from'], $boxes[$b]['x_to'], $b]);
        $contained = [];
        $covers = array_fill_keys($body, []);

        foreach ($body as $id) {
            foreach ((array) ($designParts[$id]['relations'] ?? []) as $relation) {
                $target = is_array($relation) ? ($relation['target'] ?? null) : null;

                if (($relation['type'] ?? null) === 'contains' && is_string($target) && $target !== $id && in_array($target, $body, true)) {
                    $covers[$id][] = [$boxes[$target]['x_from'], $boxes[$target]['x_to']];
                    $contained[$target] = true;
                }
            }
        }

        $samples = [];
        $own = [];

        foreach ($body as $id) {
            $box = $boxes[$id];
            $pieces = self::subtract([$box['x_from'], $box['x_to']], $covers[$id]);
            $middle = ($box['z_min'] + $box['z_max']) / 2;
            $points = [];

            foreach ((array) ($designParts[$id]['points'] ?? []) as $name => $point) {
                $x = $point['x'] ?? null;
                $z = $point['z'] ?? null;

                if ((is_int($x) || is_float($x)) && (is_int($z) || is_float($z)) && (float) $z >= $middle && self::inside((float) $x, $pieces)) {
                    $points[] = ['part' => $id, 'basis' => 'point', 'name' => (string) $name, 'x_mm' => (float) $x, 'z_mm' => (float) $z];
                }
            }

            usort($points, static fn (array $a, array $b): int => [$a['x_mm'], $a['name']] <=> [$b['x_mm'], $b['name']]);
            $own[$id] = $points;
            $highest = $points === [] ? -INF : max(array_column($points, 'z_mm'));

            if ($highest < $box['z_max'] - self::PEAK_TOLERANCE_MM && $pieces !== []) {
                $x = self::longestGapMiddle($pieces, array_column($points, 'x_mm'));
                $own[$id][] = ['part' => $id, 'basis' => 'extent_top', 'name' => null, 'x_mm' => $x, 'z_mm' => $box['z_max']];
                $gaps[] = ['part' => $id, 'field' => 'points', 'basis' => "Thiết kế cho đỉnh của part {$id} cao z_max {$box['z_max']} mm (extent) nhưng không có điểm thiết kế nào ở đó — đường đặt đỉnh ở x ".round($x, 1).' mm, giữa đoạn dài nhất không có điểm của phần đỉnh để lại cho nó.', 'assumed' => ['x_mm' => $x, 'z_mm' => $box['z_max']]];
            }
        }

        $first = $body[0];
        $last = $body[0];

        foreach ($body as $id) {
            $last = $boxes[$id]['x_to'] > $boxes[$last]['x_to'] ? $id : $last;
        }

        $ends = [];

        foreach ($body as $id) {
            if (isset($contained[$id]) || $id === $first) {
                $ends[] = [$id, $boxes[$id]['x_from']];
            }

            if (isset($contained[$id]) || $id === $last) {
                $ends[] = [$id, $boxes[$id]['x_to']];
            }
        }

        foreach ($ends as [$id, $x]) {
            if ($own[$id] === []) {
                continue;
            }

            $near = $own[$id][0];

            foreach ($own[$id] as $sample) {
                $near = abs($sample['x_mm'] - $x) < abs($near['x_mm'] - $x) ? $sample : $near;
            }

            if (abs($near['x_mm'] - $x) < self::SAME_X_MM) {
                continue;
            }

            $own[$id][] = ['part' => $id, 'basis' => 'end', 'name' => null, 'x_mm' => $x, 'z_mm' => $near['z_mm']];
            $gaps[] = ['part' => $id, 'field' => 'end_height', 'basis' => "Thiết kế không cho độ cao mặt trên ở đầu x {$x} mm của part {$id} — đường giữ độ cao ".round($near['z_mm'], 1).' mm của mẫu gần nhất ('.($near['name'] ?? $near['basis']).').', 'assumed' => ['x_mm' => $x, 'z_mm' => $near['z_mm']]];
        }

        foreach ($own as $list) {
            array_push($samples, ...$list);
        }

        usort($samples, static fn (array $a, array $b): int => [$a['x_mm'], -$a['z_mm'], $a['part']] <=> [$b['x_mm'], -$b['z_mm'], $b['part']]);
        $kept = [];

        foreach ($samples as $sample) {
            $previous = $kept === [] ? null : $kept[count($kept) - 1];

            if ($previous !== null && abs($sample['x_mm'] - $previous['x_mm']) < self::SAME_X_MM) {
                continue;
            }

            $kept[] = $sample;
        }

        return [$kept, $gaps];
    }

    /**
     * @param  array{0: float, 1: float}  $span
     * @param  list<array{0: float, 1: float}>  $holes
     * @return list<array{0: float, 1: float}> the span less the holes, in order
     */
    private static function subtract(array $span, array $holes): array
    {
        usort($holes, static fn (array $a, array $b): int => $a <=> $b);
        $pieces = [];
        $from = $span[0];

        foreach ($holes as [$a, $b]) {
            if ($a > $from) {
                $pieces[] = [$from, min($a, $span[1])];
            }

            $from = max($from, $b);
        }

        if ($from < $span[1]) {
            $pieces[] = [$from, $span[1]];
        }

        return array_values(array_filter($pieces, static fn (array $piece): bool => $piece[1] > $piece[0]));
    }

    /** @param list<array{0: float, 1: float}> $pieces */
    private static function inside(float $x, array $pieces): bool
    {
        foreach ($pieces as [$a, $b]) {
            if ($x >= $a - self::SAME_X_MM && $x <= $b + self::SAME_X_MM) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pieces
     * @param  list<float>  $cuts  the x of the design points on those pieces
     * @return float the middle of the longest stretch of the pieces between two cuts or a cut and a piece end (the first on a tie)
     */
    private static function longestGapMiddle(array $pieces, array $cuts): float
    {
        $best = null;

        foreach ($pieces as [$a, $b]) {
            $marks = array_values(array_filter($cuts, static fn (float $x): bool => $x > $a && $x < $b));
            sort($marks);
            $stops = [$a, ...$marks, $b];

            for ($k = 1; $k < count($stops); $k++) {
                $length = $stops[$k] - $stops[$k - 1];

                if ($best === null || $length > $best[0] + 1e-9) {
                    $best = [$length, ($stops[$k] + $stops[$k - 1]) / 2];
                }
            }
        }

        return $best[1];
    }

    /**
     * The monotone cubic through the samples (Fritsch–Carlson slopes), every sample kept, resampled so that one step is
     * at most STEP_M on the paper (wider when the line would pass MAX_POINTS).
     *
     * @param  list<array{x_mm: float, z_mm: float}>  $samples
     * @return list<array{0: float, 1: float}> design millimetres (x, z)
     */
    private static function curve(array $samples, float $scale): array
    {
        $xs = array_column($samples, 'x_mm');
        $zs = array_column($samples, 'z_mm');
        $n = count($xs);

        if ($n === 1) {
            return [[$xs[0], $zs[0]], [$xs[0], $zs[0]]];
        }

        $h = [];
        $d = [];

        for ($i = 0; $i < $n - 1; $i++) {
            $h[$i] = $xs[$i + 1] - $xs[$i];
            $d[$i] = ($zs[$i + 1] - $zs[$i]) / $h[$i];
        }

        $m = [$d[0]];

        for ($i = 1; $i < $n - 1; $i++) {
            if ($d[$i - 1] * $d[$i] <= 0) {
                $m[$i] = 0.0;
            } else {
                $w1 = 2 * $h[$i] + $h[$i - 1];
                $w2 = $h[$i] + 2 * $h[$i - 1];
                $m[$i] = ($w1 + $w2) / ($w1 / $d[$i - 1] + $w2 / $d[$i]);
            }
        }

        $m[$n - 1] = $d[$n - 2];
        $step = self::STEP_M;

        do {
            $counts = [];

            for ($i = 0; $i < $n - 1; $i++) {
                $counts[$i] = max(1, (int) ceil($h[$i] * $scale / $step - 1e-9));
            }

            $step *= 1.25;
        } while (array_sum($counts) + 1 > self::MAX_POINTS);

        $out = [];

        for ($i = 0; $i < $n - 1; $i++) {
            for ($k = 0; $k < $counts[$i]; $k++) {
                $t = $k / $counts[$i];
                $t2 = $t * $t;
                $t3 = $t2 * $t;
                $z = (2 * $t3 - 3 * $t2 + 1) * $zs[$i] + ($t3 - 2 * $t2 + $t) * $h[$i] * $m[$i] + (-2 * $t3 + 3 * $t2) * $zs[$i + 1] + ($t3 - $t2) * $h[$i] * $m[$i + 1];
                $out[] = [$xs[$i] + $t * $h[$i], $z];
            }
        }

        $out[] = [$xs[$n - 1], $zs[$n - 1]];

        return $out;
    }
}
