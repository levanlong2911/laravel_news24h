<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use RuntimeException;

final class Moto3DProceduralTemplates
{
    public const VERSION = 'moto-procedural-templates-v14';

    /** @var float the share of the room between the tyre and the top of the extent of a fender that stays free over the tyre */
    public const FENDER_GAP_SHARE = 0.4;

    /** @var float how far the lip of a fender hangs beside the tyre below its top, as a share of the room between the tyre and the top of the extent */
    public const FENDER_LIP_SHARE = 0.6;

    /** @var array{0: float, 1: float} the thinnest lip a fender gets beside its tyre and the thickest, in metres */
    public const FENDER_LIP_M = [0.002, 0.008];

    /** @var int how many stretches a fender is lofted in round its wheel */
    public const FENDER_SECTIONS = 14;

    /** @var list<string> the technical points of a turn signal part that each place one lamp, in build order */
    public const SIGNAL_POINTS = ['signal_left', 'signal_right'];

    public const RECIPES = [
        'frame' => 'frame', 'front_suspension' => 'fork', 'rear_suspension' => 'shock',
        'front_wheel' => 'wheel', 'rear_wheel' => 'wheel',
        'front_brake' => 'disc', 'rear_brake' => 'disc',
        'engine' => 'engine', 'transmission' => 'gearbox', 'primary_drive' => 'dial', 'intake' => 'dial',
        'cover' => 'covers', 'side_panel' => 'panels', 'exhaust' => 'exhaust', 'fuel_tank' => 'tank',
        'seat' => 'seat', 'front_fender' => 'fender', 'rear_fender' => 'fender', 'tail' => 'tail',
        'swingarm' => 'swingarm', 'final_drive' => 'belt', 'handlebar' => 'bar',
        'hand_controls' => 'hands', 'foot_controls' => 'feet', 'instruments' => 'instrument',
        'headlight' => 'headlight', 'taillight' => 'taillight', 'turn_signal' => 'signals',
        'mirror' => 'mirror', 'license_plate' => 'plate', 'side_stand' => 'stand', 'electrics' => 'electrics',
    ];

    /** @var array<string, list<string>> the kinds built only from a geometry binding of Moto3DPartGeometryBindings, with the profiles each takes */
    public const PROFILES = ['equipment' => ['straight_tube']];

    /** @var array<string, list<string>> the kinds built by the recipe of their kind that a geometry binding may refine, with the profiles each takes: the recipe stays, the binding brings what the design relates to it */
    public const OPTIONAL_PROFILES = ['fuel_tank' => ['crest_under_tube']];

    /** @var float a lamp whose lens face has room across its axis at least this many times longer one way than the other is a strip (a stadium), not a disc: a production assumption of VERSION */
    public const STRIP_ASPECT = 2.0;

    /** @var array<string, array{0: int, 1: int, 2: int}> for each lamp axis: the axes of the lens face (u, v) as a loft along that axis maps them, and the sign of u × v along the axis */
    private const FACE_AXES = ['x' => [1, 2, 1], 'y' => [0, 2, -1], 'z' => [0, 1, 1]];

    /** @var list<string> the recipes built of tubes that carry other parts: their geometry is brought to every joint the design gives them */
    public const CARRIERS = ['frame', 'fork', 'swingarm', 'bar'];

    /** @var list<string> the recipes that repeat an element as many times as the design counts it: only they read elements[].count */
    public const COUNTED = ['wheel', 'exhaust', 'signals', 'covers'];

    public static function hash(): string
    {
        return 'sha256:'.hash_file('sha256', __FILE__);
    }

    /**
     * @param  string  $kind  the kind of a part
     * @return list<string> the profiles of Moto3DPartGeometryBindings a part of that kind may be built by: those it is built only by (PROFILES), then those that refine the recipe of its kind (OPTIONAL_PROFILES)
     */
    public static function profilesOf(string $kind): array
    {
        return [...(self::PROFILES[$kind] ?? []), ...(self::OPTIONAL_PROFILES[$kind] ?? [])];
    }

    /**
     * @param  ?array<string, mixed>  $geometryBinding  the binding Moto3DPartGeometryBindings::resolve() gave the part; null for a part without one
     * @return array{generator: array, assumptions: list<string>, recipe: string} the recipe the part was built by: its profile when its kind is built only by a binding, the recipe of its kind otherwise (a binding of OPTIONAL_PROFILES refines it)
     */
    public static function build(array $row, array $source, array $design, ?array $geometryBinding = null): array
    {
        $recipe = match (true) {
            $geometryBinding !== null => self::profile($row, $geometryBinding),
            isset(self::PROFILES[$row['kind']]) => throw new RuntimeException("Part {$row['part_id']}: loại {$row['kind']} chỉ dựng theo binding hình học (profile ".implode(', ', self::PROFILES[$row['kind']]).'); chưa có binding cho part này trong '.Moto3DPartGeometryBindings::FILE.'.'),
            default => self::RECIPES[$row['kind']] ?? throw new RuntimeException("Part {$row['part_id']}: chưa có template cho loại {$row['kind']}."),
        };
        $e = $row['extent_mm'];
        $size = [($e['y_max'] - $e['y_min']) / 1000, ($e['z_max'] - $e['z_min']) / 1000, ($e['x_to'] - $e['x_from']) / 1000];
        if (min($size) <= 0) {
            throw new RuntimeException("Part {$row['part_id']}: extent phải có kích thước lớn hơn 0 trên cả ba trục.");
        }
        $point = static fn (array $p): array => array_map(static fn ($v, $s): float => $v * $s, $p, $size);
        $anchors = [];
        foreach ($row['anchors'] as $a) {
            if (in_array(null, $a['position'], true)) {
                throw new RuntimeException("Part {$row['part_id']}: điểm {$a['id']} thiếu tọa độ; template không tự điền điểm kỹ thuật.");
            }
            $anchors[$a['id']] = array_map(static fn ($v, $c): float => $v - $c, $a['position'], $row['transform']['position']);
        }
        $at = static fn (string $name, array $fallback): array => $anchors[$name] ?? $point($fallback);
        $kinds = array_column((array) ($design['parts'] ?? []), 'kind', 'id');
        $centreline = ($e['y_min'] + $e['y_max']) / 2000;
        $mounts = [];
        $beyond = [];
        $carriers = [];
        $partners = [];
        foreach ((array) ($design['connections'] ?? []) as $connection) {
            $p = $connection['point'] ?? null;
            if (! in_array($row['part_id'], (array) ($connection['between'] ?? []), true) || ! is_array($p) || ! is_numeric($p['x'] ?? null) || ! is_numeric($p['y'] ?? null) || ! is_numeric($p['z'] ?? null)) {
                continue;
            }
            $local = [$p['y'] / 1000 - $centreline, $p['z'] / 1000 - ($e['z_min'] + $e['z_max']) / 2000, (($e['x_from'] + $e['x_to']) / 2 - $p['x']) / 1000];
            $key = (string) ($connection['id'] ?? count($mounts) + count($beyond));
            $partners[$key] = ['parts' => array_values(array_diff((array) $connection['between'], [$row['part_id']])), 'kind' => (string) ($connection['kind'] ?? ''), 'point' => [(float) $p['x'], (float) $p['y'], (float) $p['z']]];
            if (abs($local[0]) <= $size[0] / 2 + 1e-9 && abs($local[1]) <= $size[1] / 2 + 1e-9 && abs($local[2]) <= $size[2] / 2 + 1e-9) {
                $mounts[$key] = $local;
                $carriers[$key] = (string) ($kinds[array_values(array_diff((array) $connection['between'], [$row['part_id']]))[0] ?? ''] ?? '');
            } else {
                $beyond[$key] = $local;
            }
        }
        ksort($mounts, SORT_STRING);
        ksort($beyond, SORT_STRING);
        $across = static fn (array $p): array => [-$p[0] - 2 * $centreline, $p[1], $p[2]];
        $room = static fn (array $p): float => min($size[0] / 2 - abs($p[0]), $size[1] / 2 - abs($p[1]), $size[2] / 2 - abs($p[2]));
        $span = static fn (array $a, array $b): float => sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
        $children = [];
        $add = static function (array $g, array $position = [0, 0, 0], array $rotation = [0, 0, 0]) use (&$children): void {
            $children[] = ['generator' => $g, 'transform' => ['position' => $position, 'rotation_deg' => $rotation, 'scale' => [1, 1, 1]]];
        };
        $tube = static function (array $path, ?float $r = null, bool $closed = false) use ($size): array {
            $radius = $r ?? min(0.012, min($size) * 0.08);
            $segment = static fn (array $a, array $b): array => ['type' => 'tube', 'params' => ['path' => [$a, $b], 'radius_m' => $radius, 'radial_segments' => 12, 'closed' => false]];
            if (count($path) === 2 && ! $closed) {
                return $segment($path[0], $path[1]);
            }
            if ($closed) {
                $path[] = $path[0];
            }
            $segments = [];
            for ($i = 1; $i < count($path); $i++) {
                if ($path[$i - 1] === $path[$i]) {
                    continue;
                }
                $segments[] = ['generator' => $segment($path[$i - 1], $path[$i]), 'transform' => ['position' => [0, 0, 0], 'rotation_deg' => [0, 0, 0], 'scale' => [1, 1, 1]]];
            }

            return ['type' => 'assembly', 'params' => ['children' => $segments]];
        };
        $count = in_array($recipe, self::COUNTED, true) ? self::count($source) : 0;
        $assumptions = ["{$recipe}: topology and unspecified sections follow ".self::VERSION.'; design extent and anchors retained.'];
        switch ($recipe) {
            case 'wheel':
                if (! isset($anchors['axle'])) {
                    throw new RuntimeException("Part {$row['part_id']}: thiếu điểm axle để đặt hình bánh xe.");
                }
                $radius = $size[1] / 2;
                if (abs($size[2] - $size[1]) > max(0.02, $size[1] * 0.03)) {
                    throw new RuntimeException("Part {$row['part_id']}: extent bánh xe không tròn trên mặt phẳng YZ.");
                }
                $prefix = $row['kind'] === 'front_wheel' ? 'front' : 'rear';
                $spec = $design['motorcycle']['specs'][$prefix.'_wheel_diameter'] ?? null;
                $rim = is_array($spec) && ($spec['unit'] ?? null) === 'in' && is_numeric($spec['value'] ?? null) ? $spec['value'] * 0.0254 / 2 : null;
                $tyre = $design['motorcycle']['specs'][$prefix.'_tyre']['value'] ?? null;
                if (is_string($tyre) && preg_match('~^(\d{2,3})/(\d{2,3})[BRZ]*(\d{2})$~i', $tyre, $m)) {
                    $tyreRim = (int) $m[3] * 0.0254 / 2;
                    if (($rim !== null && abs($rim - $tyreRim) > 0.001) || abs((int) $m[1] / 1000 - $size[0]) > 0.01 || abs($tyreRim + (int) $m[1] * (int) $m[2] / 100000 - $radius) > 0.015) {
                        throw new RuntimeException("Part {$row['part_id']}: thông số lốp/vành mâu thuẫn với extent bánh xe.");
                    }
                    $rim = $tyreRim;
                }
                if ($rim === null) {
                    $rim = $radius * 0.78;
                    $assumptions[] = 'Rim radius = .78 × outer radius because no structured rim size was supplied.';
                }
                if ($rim >= $radius || $rim <= 0 || $count > 96) {
                    throw new RuntimeException("Part {$row['part_id']}: bán kính vành hoặc số nan ngoài khả năng template.");
                }
                $add(['type' => 'wheel', 'params' => ['rim_radius_m' => $rim, 'tyre_section_m' => $radius - $rim, 'width_m' => $size[0], 'spokes' => $count ?: 16, 'hub_radius_m' => $radius * 0.14, 'disc' => null]], $anchors['axle']);
                $assumptions[] = 'Hub radius = .14 × outer radius; generic spokes; one material for tyre, rim and hub. Missing spoke count defaults to 16.';
                break;
            case 'disc':
            case 'dial':
            case 'instrument':
            case 'headlight':
            case 'taillight':
                $axis = in_array($recipe, ['headlight', 'taillight'], true) ? 'z' : ($recipe === 'instrument' ? 'y' : 'x');
                $centre = $anchors[['disc' => 'disc_centre', 'dial' => 'centre', 'headlight' => 'lens_centre', 'taillight' => 'lens_centre'][$recipe] ?? ''] ?? null;
                $offset = [0.0, 0.0, 0.0];
                if ($centre !== null) {
                    $offset = $centre;
                    $offset[array_search($axis, ['x', 'y', 'z'], true)] = 0.0;
                    $assumptions[] = 'Centred on its source point across its axis (a disc turns about the axle it follows); along the axis it stays at the middle of the extent; radius limited by the nearest face of the extent.';
                }
                if (in_array($recipe, ['headlight', 'taillight'], true)) {
                    $faces = self::lensFaces($centre, 2);
                    foreach (self::lamp($size, $axis, $offset, (string) $row['part_id'], $faces, $assumptions) as $piece) {
                        $add($piece, $offset);
                    }
                    $assumptions[] = self::lensAssumption($faces);
                    break;
                }
                $brake = $recipe === 'disc' ? self::brakeSlabs($row, $design) : null;
                if ($brake !== null && $brake['slabs'] !== []) {
                    foreach ($brake['slabs'] as [$from, $to]) {
                        $add(self::disc([$to - $from, $size[1], $size[2]], 'x', $offset, (string) $row['part_id']), [($from + $to) / 2, $offset[1], $offset[2]]);
                    }
                    $assumptions[] = "Brake discs: one on each side where the extent of the brake reaches past the side of wheel {$brake['wheel']}, the wheel the design joins it to (".count($brake['slabs']).' here), each filling the slab between that side of the wheel and the face of the extent; elements and their counts are not read; calipers are not drawn.';
                    break;
                }
                $add(self::disc($size, $axis, $offset, (string) $row['part_id']), $offset);
                break;
            case 'frame':
                $head = $at('steering_head', [0, 0.4, 0.4]);
                $pivot = $at('swingarm_pivot', [0, -0.25, -0.15]);
                $radius = min(0.012, min($size) * 0.08);
                $reach = $size[0] / 2 - $radius - 0.001;
                $apart = static fn (array $a, array $b): bool => abs($a[0] - $b[0]) + abs($a[1] - $b[1]) + abs($a[2] - $b[2]) > 0.001;
                $joints = array_values(array_filter($mounts, static fn (array $m): bool => $apart($m, $head) && $apart($m, $pivot)));
                $spine = array_values(array_filter($joints, static fn (array $m): bool => abs($m[0] + $centreline) <= 0.02 && $m[1] > 0));
                usort($spine, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
                $sides = array_values(array_filter($joints, static fn (array $m): bool => abs($m[0] + $centreline) > 0.02 && $m[1] < 0));
                usort($sides, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
                if ($spine !== []) {
                    $add($tube([$head, ...$spine, $pivot]));
                    $assumptions[] = 'Spine runs from the steering head through the central joints of the frame above its middle (the design connections), then to the swingarm pivot.';
                }
                foreach ([-1, 1] as $side) {
                    if ($spine === []) {
                        $add($tube([$head, $point([$side * 0.33, 0.12, -0.24]), $pivot]));
                    }
                    $own = array_values(array_filter($sides, static fn (array $m): bool => $side * ($m[0] + $centreline) > 0));
                    $through = array_map(static fn (array $m): array => [max(-$reach, min($reach, $m[0])), $m[1], $m[2]], $own !== [] ? $own : array_map($across, $sides));
                    $add($tube([$head, ...$through, $point([$side * 0.33, -0.43, 0.24]), $point([$side * 0.33, -0.43, -0.34]), $pivot]));
                }
                if ($sides !== []) {
                    $assumptions[] = 'Each cradle tube passes through the side joints the design gives on its own side below the middle of the frame; a side without a joint takes those of the other side mirrored about the centreline of the vehicle; held inside the extent by the tube radius.';
                }
                break;
            case 'fork':
                $bottom = $at('axle', [0, -0.4, 0.4]);
                $top = $at('upper_clamp', [0, 0.4, -0.4]);
                foreach ([-1, 1] as $side) {
                    $offset = $side * $size[0] * 0.32;
                    $add($tube([[$offset, $bottom[1], $bottom[2]], [$offset, $top[1], $top[2]]], min(0.025, min($size) * 0.12)));
                }
                $add($tube([[-$size[0] * 0.32, $top[1], $top[2]], [$size[0] * 0.32, $top[1], $top[2]]]));
                break;
            case 'swingarm':
                $pivot = $at('pivot', [0, 0, 0.4]);
                $axle = $at('axle', [0, 0, -0.4]);
                foreach ([-1, 1] as $side) {
                    $add($tube([$pivot, [$side * $size[0] * 0.38, $pivot[1], $pivot[2] - $size[2] * 0.1], [$side * $size[0] * 0.38, $axle[1], $axle[2]], $axle]));
                }
                break;
            case 'shock':
                $ends = [$point([0, 0.3, 0.38]), $point([0, -0.3, -0.38])];
                $body = min($size) * 0.2;
                $given = array_values($mounts);
                usort($given, static fn (array $a, array $b): int => [$b[2], $b[1], $b[0]] <=> [$a[2], $a[1], $a[0]]);
                if (count($given) > 1 && $span($given[0], $given[count($given) - 1]) <= 0.001) {
                    $given = [$given[0]];
                }
                if ($given === []) {
                    $add($tube($ends, $body));
                    $assumptions[] = 'No joint with coordinates in the design: the shock lies on the diagonal of its extent.';
                    break;
                }
                $ends = count($given) > 1
                    ? [$given[0], $given[count($given) - 1]]
                    : [$given[0], $span($given[0], $ends[0]) >= $span($given[0], $ends[1]) ? $ends[0] : $ends[1]];
                $along = static fn (float $t): array => [$ends[0][0] + $t * ($ends[1][0] - $ends[0][0]), $ends[0][1] + $t * ($ends[1][1] - $ends[0][1]), $ends[0][2] + $t * ($ends[1][2] - $ends[0][2])];
                $eye = min($body * 0.45, max(0.004, min($room($ends[0]), $room($ends[1]))));
                $add($tube([$ends[0], $along(0.15)], $eye));
                $add($tube([$along(0.15), $along(0.85)], max($eye, min($body, $room($along(0.15)), $room($along(0.85))))));
                $add($tube([$along(0.85), $ends[1]], $eye));
                $assumptions[] = count($given) > 1
                    ? 'The shock runs between the two joints the design gives it (the two furthest apart along the motorcycle); thin eyes at the joints, body radius limited by the extent.'
                    : 'The design gives the shock one joint: it runs from that joint to the far corner of its extent; thin eye at the joint.';
                break;
            case 'bar':
                $add($tube([$at('grip_left', [0.45, 0.3, -0.2]), $point([0.22, -0.28, 0.1]), $point([-0.22, -0.28, 0.1]), $at('grip_right', [-0.45, 0.3, -0.2])]));
                break;
            case 'stand':
                $path = [$at('pivot', [-0.4, 0.3, 0.2]), $point([0.3, -0.3, -0.35]), $point([0.38, -0.38, -0.4])];
                $leg = min($size) * 0.07;
                $neck = array_map(static fn (float $a, float $b): float => $a + 0.15 * ($b - $a), $path[0], $path[1]);
                $eye = min($leg, max(0.004, $room($path[0])));
                if ($eye >= $leg) {
                    $add($tube($path, $leg));
                    break;
                }
                $add($tube([$path[0], $neck], $eye));
                $add($tube([$neck, $path[1], $path[2]], max($eye, min($leg, $room($neck), $room($path[1]), $room($path[2])))));
                $assumptions[] = 'The pivot lies too near a face of the extent for the leg: the stand starts with a thin eye centred on the pivot (radius '.round($eye * 1000, 1).' mm, at least 4 mm), then the leg; leg radius limited by the extent.';
                break;
            case 'exhaust':
                if (($count ?: 1) > 8) {
                    throw new RuntimeException('Exhaust template supports up to 8 pipes.');
                }
                for ($i = 0; $i < ($count ?: 1); $i++) {
                    $y = ($count <= 1 ? 0 : 0.3 - 0.6 * $i / ($count - 1));
                    $tip = $anchors[$i === 0 ? 'tip_upper' : 'tip_lower'] ?? $point([0, $y, -0.45]);
                    $add($tube([$point([0, $y, 0.43]), $point([0, $y, 0.05]), $tip], min($size) * 0.18));
                }
                break;
            case 'engine':
                $add(self::disc([$size[0] * 0.85, $size[1] * 0.45, $size[2] * 0.6], 'x'), $point([0, -0.23, 0]));
                foreach ([-1, 1] as $side) {
                    $add($tube([$point([0, -0.05, $side * 0.1]), $point([0, 0.30, $side * 0.28])], min($size) * 0.16));
                }
                $assumptions[] = 'Generic two-cylinder V silhouette; no CAD engine geometry or internal mechanics.';
                break;
            case 'hands':
            case 'feet':
                if ($recipe === 'feet' && isset($anchors['peg_left'], $anchors['peg_right'])) {
                    $ranks = array_map(static fn (string $kind): int => ['frame' => 0, 'engine' => 1, 'swingarm' => 2][$kind] ?? 3, $carriers);
                    $carried = $ranks === [] ? [] : array_values(array_intersect_key($mounts, array_filter($ranks, static fn (int $rank): bool => $rank === min($ranks))));
                    if ($carried === []) {
                        $add($tube([$anchors['peg_left'], $anchors['peg_right']], min($size) * 0.1));
                        $assumptions[] = 'No joint to a carrying part in the design: one cross bar joins the two source pegs; no bracket or lever geometry.';
                        break;
                    }
                    $mirrored = [];
                    foreach (['peg_left' => 1, 'peg_right' => -1] as $name => $side) {
                        $from = array_values(array_filter($carried, static fn (array $m): bool => $side * ($m[0] + $centreline) > 0.02));
                        if ($from === []) {
                            $from = array_map($across, array_values(array_filter($carried, static fn (array $m): bool => $side * ($m[0] + $centreline) < -0.02)));
                            if ($from !== []) {
                                $mirrored[] = $name;
                            }
                        }
                        if ($from === []) {
                            $from = $carried;
                        }
                        usort($from, static fn (array $a, array $b): int => $span($a, $anchors[$name]) <=> $span($b, $anchors[$name]));
                        if ($room($from[0]) < -1e-9) {
                            throw new RuntimeException("Part {$row['part_id']}: điểm nối đối xứng qua tim xe cho {$name} nằm ngoài extent; thiết kế cần cho điểm nối của bên này.");
                        }
                        $add($tube([$from[0], $anchors[$name]], min($size) * 0.1));
                    }
                    $assumptions[] = 'Each peg hangs on a straight bracket from the joint to its carrying part (frame first, then engine, then swingarm) that the design gives on the side of the peg, the nearest to it when there are several; no lever geometry.'
                        .($mirrored === [] ? '' : ' No joint is given on the side of '.implode(', ', $mirrored).': the joint of the other side is mirrored about the centreline of the vehicle.');
                    break;
                }
                foreach ([-1, 1] as $side) {
                    $end = $recipe === 'feet' ? $at($side === 1 ? 'peg_left' : 'peg_right', [$side * 0.44, 0, 0]) : $point([$side * 0.44, 0, 0]);
                    $add($tube([[$end[0] * 0.55, $end[1], $end[2] + $size[2] * 0.1], $end], min($size) * 0.1));
                }
                break;
            case 'signals':
                if (($count ?: 1) > 8) {
                    throw new RuntimeException('Signal template supports up to 8 elements.');
                }
                $faces = self::lensFaces($anchors['lens_centre'] ?? null, 2);
                $sides = array_intersect_key($anchors, array_flip(self::SIGNAL_POINTS));
                if ($sides !== []) {
                    if ($count !== 0 && $count !== count($sides)) {
                        throw new RuntimeException("Part {$row['part_id']}: thiết kế đếm {$count} đèn nhưng cho ".count($sides).' điểm '.implode(', ', array_keys($sides)).'; template không tự chọn bố trí.');
                    }
                    foreach (self::SIGNAL_POINTS as $name) {
                        if (! isset($sides[$name])) {
                            continue;
                        }
                        $centre = [$sides[$name][0], $sides[$name][1], 0.0];
                        foreach (self::lamp([$size[0], $size[1], $size[2] * 0.8], 'z', $centre, (string) $row['part_id'], $faces, $assumptions) as $piece) {
                            $add($piece, $centre);
                        }
                    }
                    $assumptions[] = 'One lamp centred across and up on each signal point the design gives ('.implode(', ', array_keys($sides)).'), its axis along the vehicle through the middle of the extent; radius = 92 % of the room from the point to the nearest side or top face of the extent, length = 72 % of the extent along the vehicle.';
                    $assumptions[] = self::lensAssumption($faces);
                    break;
                }
                for ($i = 0; $i < ($count ?: 1); $i++) {
                    $x = $count <= 1 ? 0 : (-0.4 + 0.8 * $i / ($count - 1)) * $size[0];
                    foreach (self::lamp([min($size[0] / max(1, $count) * 0.5, $size[1]), $size[1] * 0.8, $size[2] * 0.8], 'z', [0.0, 0.0, 0.0], (string) $row['part_id'], $faces, $assumptions) as $piece) {
                        $add($piece, [$x, 0, 0]);
                    }
                }
                $assumptions[] = self::lensAssumption($faces);
                break;
            case 'mirror':
                $foot = $point([0, -0.42, 0.2]);
                $given = array_values($mounts);
                usort($given, static fn (array $a, array $b): int => [$a[1], $a[2], $a[0]] <=> [$b[1], $b[2], $b[0]]);
                if ($given !== []) {
                    $foot = $given[0];
                    $assumptions[] = 'The stem starts at the joint the design gives the mirror (the lowest when there are several) and runs to the head.';
                }
                $add($tube([$foot, $point([0, 0.15, 0])]));
                $add(self::disc([$size[0] * 0.85, $size[1] * 0.48, $size[2] * 0.2], 'z'), $point([0, 0.2, 0]));
                break;
            case 'belt':
                $add($tube(array_map($point, [[0, -0.3, -0.4], [0, 0.3, -0.4], [0, 0.3, 0.4], [0, -0.3, 0.4]]), min($size) * 0.08, true));
                break;
            case 'covers':
                if (($count ?: 1) > 16) {
                    throw new RuntimeException('Cover template supports up to 16 elements.');
                }
                $columns = (int) ceil(sqrt($count ?: 1));
                $rows = (int) ceil(($count ?: 1) / $columns);
                for ($i = 0; $i < ($count ?: 1); $i++) {
                    $add(self::loft([$size[0] / $columns * 0.85, $size[1] * 0.8, $size[2] / $rows * 0.85], 'cover'), [(($i % $columns + 0.5) / $columns - 0.5) * $size[0], 0, ((intdiv($i, $columns) + 0.5) / $rows - 0.5) * $size[2]]);
                }
                break;
            case 'plate':
                $w = $size[0] * 0.46;
                $h = $size[1] * 0.46;
                $add(['type' => 'extrude', 'params' => ['shape' => [[-$w, -$h], [$w, -$h], [$w, $h], [-$w, $h]], 'depth_m' => min(0.004, $size[2] * 0.1), 'plane' => 'xy', 'bevel_m' => 0]]);
                if (isset($anchors['mount'])) {
                    $add($tube([$anchors['mount'], $point([0, 0.3, 0])]));
                }
                break;
            case 'electrics':
                $add(self::loft($size, 'cover'));
                break;
            case 'gearbox':
                $add(self::loft($size, 'cover'));
                $assumptions[] = 'Gearbox: one rounded case filling the extent; no shafts, gears or separate primary case.';
                break;
            case 'panels':
                $depth = min(0.006, $size[0] * 0.05);
                $u = $size[1] * 0.46;
                $v = $size[2] * 0.46;
                foreach ([-1, 1] as $side) {
                    $add(['type' => 'extrude', 'params' => ['shape' => [[-$u, -$v], [$u, -$v], [$u, $v], [-$u, $v]], 'depth_m' => $depth, 'plane' => 'yz', 'bevel_m' => 0]], [$side * ($size[0] / 2 - $depth / 2), 0, 0]);
                }
                $assumptions[] = 'Side panels: two flat plates, one against each side face of the extent, '.round($depth * 1000, 1).' mm thick, 92 % of its height and length; an outline the design gives only in words is not read.';
                break;
            case 'tank':
            case 'seat':
            case 'tail':
                $recesses = $recipe === 'tail' ? self::recesses($row, $design) : [];
                $crest = ($geometryBinding['profile'] ?? null) === 'crest_under_tube' ? $geometryBinding['tube'] : null;
                $add(self::body($size, $recipe, $anchors, (string) $row['part_id'], $recesses, $crest));
                $assumptions[] = match ($recipe) {
                    'tank' => 'Teardrop: widest near the front, flat underside; one section of its own stands at filler_dial and at crest_rear where the design gives them, so its crest passes through both.',
                    'seat' => 'Flat pad whose top is at seat_point where the design gives it.',
                    'tail' => 'Shell under the top of the extent that narrows to the rear and closes on lamp_mount where the design gives it.',
                };
                if ($crest !== null) {
                    $assumptions[] = "Crest under tube {$crest['part_id']} (binding {$geometryBinding['binding_id']}, design relation {$geometryBinding['relation']['type']} → {$geometryBinding['relation']['target']}; tube of binding {$crest['binding_id']} from anchor {$crest['start_anchor']} to anchor {$crest['end_anchor']}, radius {$crest['diameter']['value']} {$crest['diameter']['unit']} / 2): every section the tube passes over, and one added where the tube ends over the body, keeps its outline at or under the underside of the tube across the band the tube covers — its top comes down, its underside, width and centre stay; the tube and every anchor keep their coordinates.";
                }
                foreach ($recesses as $recess) {
                    $assumptions[] = "Recess for seat {$recess['part_id']}: over the length of its extent the top of the shell comes down to the underside of that extent (".round($recess['floor_mm'], 1).' mm), across the whole width of the shell, with a step of 2 % of the length at each end inside the shell.';
                }
                break;
            case 'fender':
                $wheel = self::coveredWheel($row, $design);
                $arch = $wheel === null ? [] : self::arch($size, $wheel);
                foreach ($arch === [] ? [self::loft($size, $recipe)] : $arch as $shell) {
                    $add($shell);
                }
                $assumptions[] = $arch === []
                    ? 'Fender: a bent plate under the top of the extent; the design gives no wheel whose top lies under that top and inside its length.'
                    : "Fender over wheel {$wheel['part_id']}: a shell that follows the wheel about its axle between the tyre and the top of the extent, ".round(($size[1] / 2 - $wheel['up'] - $wheel['radius']) * 1000, 1).' mm apart over the axle — the tyre keeps the lower '.round(self::FENDER_GAP_SHARE * 100).' % of that room free and the shell fills the rest up to the top — as far round as the length and the lower face of the extent let it; '
                        .(count($arch) === 1 ? 'the extent is no wider than the tyre, so the shell has no lip.' : 'where the extent is wider than the tyre a lip hangs from the edge of the shell beside the tyre, '.round(self::FENDER_LIP_SHARE * 100).' % of that room below the top of the tyre.');
                break;
            case 'straight_tube':
                $bound ="Part {$row['part_id']} · binding {$geometryBinding['binding_id']}";
                $origin = $row['transform']['position'] ?? null;
                if (! is_array($origin) || count($origin) !== 3 || array_filter($origin, static fn ($value): bool => (! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) !== []) {
                    throw new RuntimeException("{$bound} · transform.position: phải có ba số hữu hạn.");
                }
                $ends = [];
                foreach (['start_anchor', 'end_anchor'] as $role) {
                    $end = $anchors[$geometryBinding[$role]] ?? throw new RuntimeException("{$bound} · {$role}: part không có anchor {$geometryBinding[$role]}.");
                    if (count($end) !== 3 || array_filter($end, static fn (float|int $value): bool => ! is_finite((float) $value)) !== []) {
                        throw new RuntimeException("{$bound} · {$role}: anchor {$geometryBinding[$role]} phải có ba tọa độ hữu hạn.");
                    }
                    $ends[] = $end;
                }
                if ($span($ends[0], $ends[1]) <= 1e-9) {
                    throw new RuntimeException("{$bound} · end_anchor: hai đầu {$geometryBinding['start_anchor']} và {$geometryBinding['end_anchor']} trùng nhau — đường ống có chiều dài bằng 0.");
                }
                $diameter = $geometryBinding['diameter'];
                if ($diameter['unit'] !== 'mm') {
                    throw new RuntimeException("{$bound} · diameter_source.unit: đơn vị {$diameter['unit']} không được hỗ trợ (chỉ mm).");
                }
                if ((! is_int($diameter['value']) && ! is_float($diameter['value'])) || ! is_finite((float) $diameter['value']) || $diameter['value'] <= 0) {
                    throw new RuntimeException("{$bound} · diameter_source: đường kính phải là số hữu hạn lớn hơn 0.");
                }
                $add($tube($ends, $diameter['value'] / 2000));
                $assumptions[] = "Straight tube of binding {$geometryBinding['binding_id']}: from anchor {$geometryBinding['start_anchor']} to anchor {$geometryBinding['end_anchor']} of the design; radius = {$diameter['feature_id']}.measures.{$diameter['measure_key']} {$diameter['value']} {$diameter['unit']} (basis ".($diameter['basis'] ?? 'not given').') / 2; radial_segments=12 is a tessellation assumption.';
                break;
            default:
                $add(self::loft($size, $recipe));
        }
        $lugs = [];
        if ($recipe !== 'feet' || ! isset($anchors['peg_left'], $anchors['peg_right'])) {
            $segments = [];
            $cores = [];
            foreach ($children as $child) {
                self::reach($child['generator'], $child['transform']['position'], $segments, $cores);
            }
            $lugged = [];
            $short = [];
            foreach ($mounts + $beyond as $id => $joint) {
                $target = array_map(static fn (float $v, float $s): float => max(-$s / 2, min($s / 2, $v)), $joint, $size);
                if (isset($beyond[$id])) {
                    $short[] = $id.' ('.round($span($joint, $target) * 1000, 1).' mm)';
                }
                $feet = [];
                foreach ($segments as [$from, $to, $radius]) {
                    $foot = self::nearest($target, $from, $to);
                    if ($span($target, $foot) <= $radius) {
                        continue 2;
                    }
                    $feet[] = $foot;
                }
                foreach ($cores as [$from, $to, $inside]) {
                    if ($inside($target)) {
                        continue 2;
                    }
                    $feet[] = self::nearest($target, $from, $to);
                }
                $least = $feet === [] ? 0.0 : min(array_map(static fn (array $foot): float => $span($target, $foot), $feet));
                $built = [];
                foreach ($feet as $foot) {
                    if ($span($target, $foot) > $least + 0.001 || array_filter($built, static fn (array $other): bool => $span($other, $foot) < 0.001) !== []) {
                        continue;
                    }
                    $built[] = $foot;
                    $radius = min(min(0.012, min($size) * 0.08), max(0.004, $room($target)));
                    $add($tube([$foot, $target], $radius));
                    $lugs[] = ['joint' => (string) $id, 'from' => $foot, 'to' => $target, 'radius' => $radius];
                }
                if ($built !== []) {
                    $lugged[] = $id;
                }
            }
            if ($lugged !== []) {
                $assumptions[] = 'A joint of the design the geometry does not reach is reached by a straight lug from the nearest point of a tube or of the axis of a solid, from each when several are equally near: '.implode(', ', $lugged).'.';
            }
            if ($short !== []) {
                $assumptions[] = 'A joint outside the extent of the part is reached only as far as the face of the extent; distance left to the joint: '.implode(', ', $short).'.';
            }
        }
        if (($geometryBinding['profile'] ?? null) === 'crest_under_tube') {
            $assumptions = [...$assumptions, ...self::tubeLinks($lugs, $geometryBinding['tube'], $partners, (string) $row['part_id'])];
        }

        return ['generator' => count($children) === 1 && $children[0]['transform']['position'] === [0, 0, 0] && $children[0]['transform']['rotation_deg'] === [0, 0, 0] ? $children[0]['generator'] : ['type' => 'assembly', 'params' => ['children' => $children]], 'assumptions' => $assumptions, 'recipe' => $recipe];
    }

    /**
     * @param  array<string, mixed>  $row  the part of the draft
     * @param  array<string, mixed>  $geometryBinding  the binding Moto3DPartGeometryBindings::resolve() gave it
     * @return string the recipe the part is built by: the profile for a kind built only by a binding (PROFILES), the recipe of its kind for one the binding refines (OPTIONAL_PROFILES)
     *
     * @throws RuntimeException when the binding is of another part or its kind is not built by that profile
     */
    private static function profile(array $row, array $geometryBinding): string
    {
        if (($geometryBinding['part_id'] ?? null) !== $row['part_id'] || ! in_array($geometryBinding['profile'] ?? null, self::profilesOf((string) $row['kind']), true)) {
            throw new RuntimeException("Part {$row['part_id']} · binding ".($geometryBinding['binding_id'] ?? '?').' · profile: loại '.$row['kind'].' không dựng theo profile '.($geometryBinding['profile'] ?? '?').'.');
        }

        return isset(self::PROFILES[$row['kind']]) ? $geometryBinding['profile'] : self::RECIPES[$row['kind']];
    }

    /**
     * @param  array<string, mixed>  $generator
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $at  where the generator stands in the part frame
     * @param  list<array{0: array, 1: array, 2: float}>  $segments  filled: from, to, radius of every tube piece
     * @param  list<array{0: array, 1: array, 2: \Closure(array): bool}>  $cores  filled: from, to of the axis of every solid and its inside test
     */
    private static function reach(array $generator, array $at, array &$segments, array &$cores): void
    {
        $shift = static fn (array $p): array => [$p[0] + $at[0], $p[1] + $at[1], $p[2] + $at[2]];
        $params = $generator['params'];
        $within = static function (array $polygon, float $u, float $v): bool {
            $inside = false;
            $count = count($polygon);
            for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                [$ui, $vi] = $polygon[$i];
                [$uj, $vj] = $polygon[$j];
                $du = $uj - $ui;
                $dv = $vj - $vi;
                $length = $du * $du + $dv * $dv;
                $t = $length > 0 ? max(0.0, min(1.0, (($u - $ui) * $du + ($v - $vi) * $dv) / $length)) : 0.0;
                if (($u - $ui - $t * $du) ** 2 + ($v - $vi - $t * $dv) ** 2 <= 1e-18) {
                    return true;
                }
                if (($vi > $v) !== ($vj > $v) && $u < $du * ($v - $vi) / $dv + $ui) {
                    $inside = ! $inside;
                }
            }

            return $inside;
        };
        switch ($generator['type']) {
            case 'assembly':
                foreach ($params['children'] as $child) {
                    self::reach($child['generator'], $shift($child['transform']['position']), $segments, $cores);
                }
                break;
            case 'tube':
                for ($i = 1; $i < count($params['path']); $i++) {
                    $segments[] = [$shift($params['path'][$i - 1]), $shift($params['path'][$i]), (float) $params['radius_m']];
                }
                break;
            case 'lathe':
                $axis = array_search($params['axis'], ['x', 'y', 'z'], true);
                $heights = array_column($params['profile'], 1);
                $end = static fn (float $h): array => $shift([$axis === 0 ? $h : 0.0, $axis === 1 ? $h : 0.0, $axis === 2 ? $h : 0.0]);
                $profile = $params['profile'];
                $cores[] = [$end(min($heights)), $end(max($heights)), static function (array $p) use ($at, $axis, $profile): bool {
                    $local = [$p[0] - $at[0], $p[1] - $at[1], $p[2] - $at[2]];
                    $h = $local[$axis];
                    $r = sqrt(array_sum(array_map(static fn (float $v, int $k): float => $k === $axis ? 0.0 : $v * $v, $local, [0, 1, 2])));
                    $reach = -1.0;
                    for ($i = 1; $i < count($profile); $i++) {
                        [$r0, $h0] = $profile[$i - 1];
                        [$r1, $h1] = $profile[$i];
                        if (abs($h1 - $h0) < 1e-12) {
                            $reach = abs($h - $h0) <= 1e-9 ? max($reach, $r0, $r1) : $reach;
                        } elseif (($h - $h0) * ($h - $h1) <= 0) {
                            $reach = max($reach, $r0 + ($r1 - $r0) * ($h - $h0) / ($h1 - $h0));
                        }
                    }

                    return $r <= $reach + 1e-9;
                }];
                break;
            case 'wheel':
                $half = $params['width_m'] * 0.45;
                $cores[] = [$shift([-$half, 0.0, 0.0]), $shift([$half, 0.0, 0.0]), static function (array $p) use ($at, $params): bool {
                    $local = [$p[0] - $at[0], $p[1] - $at[1], $p[2] - $at[2]];
                    $r = sqrt($local[1] ** 2 + $local[2] ** 2);
                    $hub = abs($local[0]) <= max($params['width_m'] * 0.9, 0.05) / 2 && $r <= $params['hub_radius_m'];
                    $ring = abs($local[0]) <= $params['width_m'] / 2 && $r >= $params['rim_radius_m'] * 0.93 && $r <= $params['rim_radius_m'] + $params['tyre_section_m'];

                    return $hub || $ring;
                }];
                break;
            case 'loft':
                if ($params['axis'] !== 'z') {
                    break;
                }
                $sections = $params['sections'];
                usort($sections, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
                $centres = array_map(static fn (array $s): array => $shift([array_sum(array_column($s['points'], 0)) / count($s['points']), array_sum(array_column($s['points'], 1)) / count($s['points']), $s['at']]), $sections);
                for ($i = 1; $i < count($centres); $i++) {
                    $cores[] = [$centres[$i - 1], $centres[$i], static function (array $p) use ($at, $sections, $within): bool {
                        $z = $p[2] - $at[2];
                        if ($z < $sections[0]['at'] - 1e-9 || $z > $sections[count($sections) - 1]['at'] + 1e-9) {
                            return false;
                        }
                        $k = 1;
                        while ($k < count($sections) - 1 && $sections[$k]['at'] < $z) {
                            $k++;
                        }
                        [$a, $b] = [$sections[$k - 1], $sections[$k]];
                        $w = $b['at'] > $a['at'] ? max(0.0, min(1.0, ($z - $a['at']) / ($b['at'] - $a['at']))) : 0.0;
                        $polygon = array_map(static fn (array $pa, array $pb): array => [$pa[0] + ($pb[0] - $pa[0]) * $w, $pa[1] + ($pb[1] - $pa[1]) * $w], $a['points'], $b['points']);

                        return $within($polygon, $p[0] - $at[0], $p[1] - $at[1]);
                    }];
                }
                break;
            case 'extrude':
                $axes = ['xy' => [0, 1, 2], 'yz' => [1, 2, 0], 'xz' => [0, 2, 1]][$params['plane'] ?? 'xy'] ?? null;
                if ($axes === null) {
                    break;
                }
                [$iu, $iv, $id] = $axes;
                $shape = $params['shape'];
                $depth = (float) $params['depth_m'];
                $u = array_sum(array_column($shape, 0)) / count($shape);
                $v = array_sum(array_column($shape, 1)) / count($shape);
                $put = static function (float $d) use ($iu, $iv, $id, $u, $v): array {
                    $p = [0.0, 0.0, 0.0];
                    [$p[$iu], $p[$iv], $p[$id]] = [$u, $v, $d];

                    return $p;
                };
                $cores[] = [$shift($put(-$depth / 2)), $shift($put($depth / 2)), static fn (array $p): bool => abs($p[$id] - $at[$id]) <= $depth / 2 + 1e-9 && $within($shape, $p[$iu] - $at[$iu], $p[$iv] - $at[$iv])];
                break;
        }
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $point
     * @param  array{0: float, 1: float, 2: float}  $from
     * @param  array{0: float, 1: float, 2: float}  $to
     * @return array{0: float, 1: float, 2: float} the point of the segment nearest to the point
     */
    private static function nearest(array $point, array $from, array $to): array
    {
        $line = [$to[0] - $from[0], $to[1] - $from[1], $to[2] - $from[2]];
        $length = $line[0] ** 2 + $line[1] ** 2 + $line[2] ** 2;
        $t = $length > 0 ? max(0.0, min(1.0, (($point[0] - $from[0]) * $line[0] + ($point[1] - $from[1]) * $line[1] + ($point[2] - $from[2]) * $line[2]) / $length)) : 0.0;

        return [$from[0] + $t * $line[0], $from[1] + $t * $line[1], $from[2] + $t * $line[2]];
    }

    /**
     * @return ?array{wheel: string, slabs: list<array{0: float, 1: float}>} each slab from–to across the motorcycle (local X, metres, from the middle of the brake's extent); null when the design joins the brake to no wheel, or to more than one, or the wheel has no extent
     */
    private static function brakeSlabs(array $row, array $design): ?array
    {
        $parts = array_column(array_filter((array) ($design['parts'] ?? []), 'is_array'), null, 'id');
        $wheels = [];
        foreach ((array) ($design['connections'] ?? []) as $connection) {
            $between = (array) ($connection['between'] ?? []);
            if (! in_array($row['part_id'], $between, true)) {
                continue;
            }
            foreach (array_diff($between, [$row['part_id']]) as $other) {
                if (in_array($parts[$other]['kind'] ?? null, ['front_wheel', 'rear_wheel'], true)) {
                    $wheels[$other] = true;
                }
            }
        }
        $wheel = count($wheels) === 1 ? (string) array_key_first($wheels) : null;
        $outer = $wheel === null ? null : ($parts[$wheel]['extent'] ?? null);
        if (! is_array($outer) || ! is_numeric($outer['y_min'] ?? null) || ! is_numeric($outer['y_max'] ?? null)) {
            return null;
        }
        $e = $row['extent_mm'];
        $centre = ($e['y_min'] + $e['y_max']) / 2;
        $slabs = [];
        foreach ([[$e['y_min'], min((float) $outer['y_min'], $e['y_max'])], [max((float) $outer['y_max'], $e['y_min']), $e['y_max']]] as [$from, $to]) {
            if ($to - $from >= 4) {
                $slabs[] = [($from - $centre) / 1000, ($to - $centre) / 1000];
            }
        }

        return ['wheel' => $wheel, 'slabs' => $slabs];
    }

    private static function count(array $part): int
    {
        $counts = array_values(array_filter(array_column((array) ($part['elements'] ?? []), 'count'), static fn ($n): bool => is_int($n) && $n > 0));
        if (count($counts) > 1) {
            throw new RuntimeException("Part {$part['id']}: nhiều nhóm phần tử; template chưa hỗ trợ cách bố trí này.");
        }

        return $counts[0] ?? 0;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $offset  where its centre sits from the middle of the extent; its radius stops short of the nearest face
     */
    private static function disc(array $size, string $axis, array $offset = [0.0, 0.0, 0.0], string $partId = ''): array
    {
        $i = array_search($axis, ['x', 'y', 'z'], true);
        $room = [];
        foreach ($size as $j => $length) {
            if ($j !== $i) {
                $room[] = $length / 2 - abs($offset[$j]);
            }
        }
        $r = min($room) * 0.92;
        if ($r <= 0) {
            throw new RuntimeException("Part {$partId}: điểm tâm nằm ngoài extent; template không dựng được hình tròn quanh nó.");
        }
        $h = $size[$i] * 0.45;

        return ['type' => 'lathe', 'params' => ['axis' => $axis, 'segments' => 48, 'profile' => [[0, -$h], [$r * 0.9, -$h], [$r, -$h * 0.7], [$r, $h * 0.7], [$r * 0.9, $h], [0, $h]]]];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}|null  $centre  lens_centre from the middle of the extent, null when the design gives none
     * @param  int  $axis  0, 1 or 2: the axis of the lamp in the part frame
     * @return list<int> 1 the positive end, -1 the negative end; both when the design gives no point or one in the middle of the axis
     */
    private static function lensFaces(?array $centre, int $axis): array
    {
        if ($centre === null || abs((float) $centre[$axis]) <= 1e-9) {
            return [-1, 1];
        }

        return [$centre[$axis] > 0 ? 1 : -1];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $size
     * @param  array{0: float, 1: float, 2: float}  $offset
     * @param  list<int>  $faces  lensFaces()
     * @param  list<string>  $assumptions  filled: the assumption of a strip, once for the same text
     * @return list<array> the housing first (of a strip: its body and bevels), then one lens face per end, negative end first
     */
    private static function lamp(array $size, string $axis, array $offset, string $partId, array $faces, array &$assumptions = []): array
    {
        $strip = self::strip($size, $axis, $offset, $partId, $faces);
        if ($strip !== null) {
            if (! in_array($strip['assumption'], $assumptions, true)) {
                $assumptions[] = $strip['assumption'];
            }

            return $strip['pieces'];
        }
        $profile = self::disc($size, $axis, $offset, $partId)['params']['profile'];
        $last = count($profile) - 1;
        $housing = array_slice($profile, in_array(-1, $faces, true) ? 1 : 0, $last + 1 - (in_array(-1, $faces, true) ? 1 : 0) - (in_array(1, $faces, true) ? 1 : 0));
        $pieces = [['type' => 'lathe', 'params' => ['axis' => $axis, 'segments' => 48, 'profile' => $housing]]];
        foreach ([-1, 1] as $face) {
            if (in_array($face, $faces, true)) {
                $pieces[] = ['type' => 'lathe', 'params' => ['axis' => $axis, 'segments' => 48, 'profile' => $face < 0 ? [$profile[0], $profile[1]] : [$profile[$last - 1], $profile[$last]]]];
            }
        }

        return $pieces;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $size
     * @param  array{0: float, 1: float, 2: float}  $offset  where the lens point sits across the axis from the middle of the extent
     * @param  list<int>  $faces  lensFaces()
     * @return ?array{pieces: list<array>, assumption: string} the housing first (body, then one bevel per lens face, negative end first), then one lens face per end, negative end first; null when the room is not that long one way (disc())
     *
     * @throws RuntimeException when the lens point lies outside the extent
     */
    private static function strip(array $size, string $axis, array $offset, string $partId, array $faces): ?array
    {
        [$iu, $iv, $handed] = self::FACE_AXES[$axis];
        $room = [$size[$iu] / 2 - abs($offset[$iu]), $size[$iv] / 2 - abs($offset[$iv])];
        if (min($room) <= 0) {
            throw new RuntimeException("Part {$partId}: điểm tâm nằm ngoài extent; template không dựng được đèn quanh nó.");
        }
        if (max($room) < self::STRIP_ASPECT * min($room)) {
            return null;
        }
        $radius = min($room) * 0.92;
        $straight = max($room) * 0.92 - $radius;
        $stadium = static function (float $round) use ($straight, $room): array {
            $outline = [];
            foreach ([[$straight, -M_PI / 2], [-$straight, M_PI / 2]] as [$centre, $from]) {
                for ($k = 0; $k <= 8; $k++) {
                    $angle = $from + M_PI * $k / 8;
                    $outline[] = [$centre + $round * cos($angle), $round * sin($angle)];
                }
            }

            return $room[1] > $room[0] ? array_reverse(array_map(static fn (array $point): array => [$point[1], $point[0]], $outline)) : $outline;
        };
        $outer = $stadium($radius);
        $rim = $stadium($radius * 0.9);
        $depth = $size[array_search($axis, ['x', 'y', 'z'], true)] * 0.45;
        $section = static fn (float $at, array $points): array => ['at' => $at, 'points' => $points];
        $body = [$section(-$depth * 0.7, $outer), $section($depth * 0.7, $outer)];
        $bevels = [];
        $lenses = [];
        foreach ([-1, 1] as $face) {
            if (! in_array($face, $faces, true)) {
                $body[] = $section($face * $depth, $rim);
                continue;
            }
            $bevels[] = ['type' => 'loft', 'params' => ['axis' => $axis, 'sections' => [$section($face * $depth * 0.7, $outer), $section($face * $depth, $rim)], 'cap_ends' => false]];
            $points = $face * $handed > 0 ? $rim : array_reverse($rim);
            $lenses[] = ['type' => 'loft', 'params' => ['axis' => $axis, 'sections' => [$section($face * $depth, $points), $section($face * $depth, $points)], 'cap_ends' => true]];
        }
        $long = round(2 * ($straight + $radius) * 1000, 1);
        $short = round(2 * $radius * 1000, 1);

        return ['pieces' => [['type' => 'loft', 'params' => ['axis' => $axis, 'sections' => $body, 'cap_ends' => true]], ...$bevels, ...$lenses], 'assumption' => 'Strip lamp: the room of its lens face across the axis is '.round(2 * max($room) * 1000, 1).' × '.round(2 * min($room) * 1000, 1).' mm, at least '.self::STRIP_ASPECT." times longer one way, so the lamp is a stadium {$long} × {$short} mm (two half circles joined by straight sides, 92 % of that room, 8 segments per half circle) instead of a disc, in the sections of disc() along the axis (90 % of the extent): the closed body runs between 70 % of the depth each way, and at each lens face an open bevel takes it in to the rim — the stadium with half circles of 90 % of the radius, the lens of disc() being 90 % of its radius — where the lens closes it; a face without a lens closes on the rim. Each lens face is that rim as a flat stadium facing out of the lamp."];
    }

    /**
     * @param  list<int>  $faces  lensFaces()
     * @return string the assumption a lamp records about its lens
     */
    private static function lensAssumption(array $faces): string
    {
        return count($faces) === 1
            ? 'Lens: the flat end face of the lamp on the side of lens_centre along its axis (the face of the extent nearest that point); it alone glows when the lamp is on, the housing (barrel, bevel, rear) stays unlit.'
            : 'Lens: the design gives no lens_centre off the middle of the axis, so both flat end faces of the lamp are lenses; they alone glow when the lamp is on, the housing (barrel, bevel) stays unlit.';
    }

    /**
     * @param  array<string, array{0: float, 1: float, 2: float}>  $anchors  the technical points of the part from the middle of its extent
     * @param  list<array{part_id: string, from: float, to: float, floor: float, floor_mm: float}>  $recesses  stretches along Z (from rear to front, frame of the part) where the top comes down to a floor height, from recesses()
     * @param  ?array<string, mixed>  $tube  the tube a crest_under_tube binding runs the crest under (its start, end and radius_m in the frame of the part), see underTube(); null for none
     *
     * @throws RuntimeException when a technical point lies outside the extent, two of them share a station without agreeing, no section fits around one, or the body cannot stay under the tube
     */
    private static function body(array $size, string $shape, array $anchors, string $partId = '', array $recesses = [], ?array $tube = null): array
    {
        [$stations, $widths, $tops, $bottoms] = match ($shape) {
            'tank' => [[-0.48, -0.32, -0.12, 0.08, 0.26, 0.4, 0.48], [0.2, 0.48, 0.74, 0.93, 1, 0.82, 0.4], [0.1, 0.3, 0.4, 0.45, 0.46, 0.38, 0.15], [-0.2, -0.4, -0.46, -0.46, -0.46, -0.42, -0.2]],
            'seat' => [[-0.48, -0.24, 0, 0.24, 0.48], [0.6, 0.9, 1, 0.95, 0.7], [0.4, 0.4, 0.4, 0.4, 0.4], [-0.4, -0.4, -0.4, -0.4, -0.4]],
            'tail' => [[-0.48, -0.24, 0, 0.24, 0.48], [0.3, 0.6, 0.85, 1, 0.9], [0.2, 0.36, 0.44, 0.46, 0.46], [-0.02, 0.02, 0.04, 0.04, 0.06]],
        };
        $template = [];
        foreach ($stations as $i => $station) {
            $template[] = ['at' => $station * $size[2], 'half' => $size[0] * 0.46 * $widths[$i], 'top' => $tops[$i] * $size[1], 'bottom' => $bottoms[$i] * $size[1], 'centre' => 0.0];
        }
        $rows = $template;
        $given = static function (string $name) use ($anchors, $size, $partId): ?array {
            foreach ($anchors[$name] ?? [] as $i => $value) {
                if (abs($value) > $size[$i] / 2 + 1e-9) {
                    throw new RuntimeException("Part {$partId}: điểm {$name} nằm ngoài extent; template không dựng thân vỏ đi qua nó và không tự dời điểm kỹ thuật.");
                }
            }

            return $anchors[$name] ?? null;
        };
        $between = static function (string $field, float $at) use ($template): float {
            for ($i = 1; $i < count($template); $i++) {
                if ($at <= $template[$i]['at']) {
                    $t = max(0.0, ($at - $template[$i - 1]['at']) / ($template[$i]['at'] - $template[$i - 1]['at']));

                    return $template[$i - 1][$field] + $t * ($template[$i][$field] - $template[$i - 1][$field]);
                }
            }

            return $template[count($template) - 1][$field];
        };
        $gap = $size[2] * 0.02;
        if ($shape === 'tank') {
            $placed = [];
            foreach (['crest_rear', 'filler_dial'] as $name) {
                $p = $given($name);
                if ($p === null) {
                    continue;
                }
                foreach ($placed as $other => $q) {
                    if (abs($q['at'] - $p[2]) < 1e-6) {
                        if (abs($q['top'] - $p[1]) > 1e-6 || abs($q['centre'] - $p[0]) > 1e-6) {
                            throw new RuntimeException("Part {$partId}: {$other} và {$name} cùng vị trí dọc xe nhưng khác cao độ hoặc lệch tâm; một tiết diện không đi qua được cả hai điểm.");
                        }

                        continue 2;
                    }
                }
                $placed[$name] = ['at' => $p[2], 'half' => min($between('half', $p[2]), $size[0] / 2 - abs($p[0])), 'top' => $p[1], 'bottom' => max(-$size[1] / 2, min($between('bottom', $p[2]), $p[1] - $size[1] * 0.04)), 'centre' => $p[0], 'point' => $name];
            }
            $rows = array_filter($rows, static fn (array $row): bool => array_filter($placed, static fn (array $q): bool => abs($q['at'] - $row['at']) < $gap) === []);
            $rows = [...array_values($rows), ...array_values($placed)];
        }
        if ($shape === 'seat' && ($p = $given('seat_point')) !== null) {
            foreach ($rows as $i => $row) {
                $rows[$i]['top'] = $p[1];
                $rows[$i]['bottom'] = max(-0.495 * $size[1], $p[1] - 0.8 * $size[1]);
            }
        }
        if ($shape === 'tail' && ($p = $given('lamp_mount')) !== null) {
            $half = min(($rows[0]['top'] - $rows[0]['bottom']) / 2, $size[1] / 2 - abs($p[1]));
            $rear = ['at' => $p[2], 'half' => min($rows[0]['half'], $size[0] / 2 - abs($p[0])), 'top' => $p[1] + $half, 'bottom' => $p[1] - $half, 'centre' => $p[0]];
            $rows = [$rear, ...array_values(array_filter($rows, static fn (array $row): bool => $row['at'] >= $p[2] + $gap))];
        }
        foreach ($recesses as $recess) {
            usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $first = $rows[0]['at'];
            $last = $rows[count($rows) - 1]['at'];
            $from = max($first, $recess['from']);
            $to = min($last, $recess['to']);
            if ($to - $from <= $gap) {
                continue;
            }
            $from = $from - $gap <= $first ? $first : $from;
            $to = $to + $gap >= $last ? $last : $to;
            $level = max(-0.455 * $size[1], min(0.495 * $size[1], $recess['floor']));
            $along = static function (float $at) use ($rows): array {
                for ($i = 1; $i < count($rows); $i++) {
                    if ($at <= $rows[$i]['at'] + 1e-12) {
                        $t = $rows[$i]['at'] > $rows[$i - 1]['at'] ? max(0.0, min(1.0, ($at - $rows[$i - 1]['at']) / ($rows[$i]['at'] - $rows[$i - 1]['at']))) : 0.0;
                        $row = ['at' => $at];
                        foreach (['half', 'top', 'bottom', 'centre'] as $field) {
                            $row[$field] = $rows[$i - 1][$field] + $t * ($rows[$i][$field] - $rows[$i - 1][$field]);
                        }

                        return $row;
                    }
                }

                return ['at' => $at] + $rows[count($rows) - 1];
            };
            $cut = static function (array $row) use ($level, $size): array {
                $row['top'] = min($row['top'], $level);
                $row['bottom'] = max(-0.495 * $size[1], min($row['bottom'], $row['top'] - 0.04 * $size[1]));

                return $row;
            };
            $edges = [];
            if ($from > $first) {
                $edges[] = $along($from - $gap);
                $edges[] = $cut($along($from));
            }
            if ($to < $last) {
                $edges[] = $cut($along($to));
                $edges[] = $along($to + $gap);
            }
            $kept = [];
            foreach ($rows as $row) {
                if ($row['at'] >= $from - 1e-12 && $row['at'] <= $to + 1e-12) {
                    $kept[] = $cut($row);
                } elseif (($from > $first && $row['at'] < $from - $gap - 1e-9) || ($to < $last && $row['at'] > $to + $gap + 1e-9)) {
                    $kept[] = $row;
                }
            }
            $rows = [...$kept, ...$edges];
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        if ($tube !== null) {
            $rows = self::underTube(array_values($rows), $tube, $size, $partId);
        }
        if (count($rows) < 2) {
            throw new RuntimeException("Part {$partId}: không còn đủ hai tiết diện để dựng thân vỏ quanh điểm kỹ thuật.");
        }
        $sections = [];
        foreach ($rows as $row) {
            $cy = ($row['top'] + $row['bottom']) / 2;
            $ry = ($row['top'] - $row['bottom']) / 2;
            if ($ry <= 1e-6 || $row['half'] <= 1e-6) {
                throw new RuntimeException("Part {$partId}: điểm kỹ thuật nằm sát mặt extent nên không còn chỗ cho tiết diện quanh nó; template không tự dời điểm.");
            }
            $points = [];
            for ($v = 0; $v < 16; $v++) {
                $a = 2 * M_PI * $v / 16;
                $points[] = [$row['centre'] + $row['half'] * cos($a), $cy + $ry * sin($a)];
            }
            $sections[] = ['at' => $row['at'], 'points' => $points];
        }

        return ['type' => 'loft', 'params' => ['axis' => 'z', 'sections' => $sections, 'cap_ends' => true]];
    }

    /**
     * @param  list<array{at: float, half: float, top: float, bottom: float, centre: float, point?: string}>  $rows  the sections of the body in the frame of the part, ordered along Z; point names the technical point a section stands at
     * @param  array{binding_id: string, part_id: string, start_anchor: string, end_anchor: string, start: list<float>, end: list<float>, radius_m: float}  $tube  the tube in the frame of the part
     * @param  array{0: float, 1: float, 2: float}  $size
     * @return list<array{at: float, half: float, top: float, bottom: float, centre: float, point?: string}> the sections, ordered along Z
     *
     * @throws RuntimeException with the section and the coordinates (frame of the part, mm) when the tube has no length, runs across Z or over no part of the body, a section of a technical point would have to come down, or a section keeps less than 4 % of the height of the extent under the tube
     */
    private static function underTube(array $rows, array $tube, array $size, string $partId): array
    {
        $where = "Part {$partId} · ống {$tube['part_id']} (binding {$tube['binding_id']})";
        $mm = static fn (float $value): string => (string) round($value * 1000, 1);
        $start = array_map('floatval', $tube['start']);
        $end = array_map('floatval', $tube['end']);
        $direction = [$end[0] - $start[0], $end[1] - $start[1], $end[2] - $start[2]];
        $length = sqrt($direction[0] ** 2 + $direction[1] ** 2 + $direction[2] ** 2);
        if ($length <= 1e-9) {
            throw new RuntimeException("{$where}: hai đầu {$tube['start_anchor']} và {$tube['end_anchor']} của ống trùng nhau — đường ống có chiều dài bằng 0.");
        }
        if (abs($direction[2]) <= 1e-6 * $length) {
            throw new RuntimeException("{$where}: ống không chạy dọc thân (từ [".implode(', ', array_map($mm, $start)).'] tới ['.implode(', ', array_map($mm, $end)).'] mm, khung part) nên không có đỉnh nào nằm dưới nó.');
        }
        [$dx, $dy, $dz] = array_map(static fn (float $value): float => $value / $length, $direction);
        $across = $dx ** 2 + $dy ** 2;
        $radius = (float) $tube['radius_m'];
        $halfHeight = $across <= 1e-18 ? $radius : $radius * sqrt(($dy ** 2 + $dx ** 2 * $dz ** 2) / ($dz ** 2 * $across));
        $halfWidth = $across <= 1e-18 ? $radius : $radius * sqrt(($dx ** 2 + $dy ** 2 * $dz ** 2) / ($dz ** 2 * $across));
        $endReach = $radius * sqrt($across);
        $from = min($start[2], $end[2]) - $endReach;
        $to = max($start[2], $end[2]) + $endReach;
        $axisAt = static function (float $z) use ($start, $direction): array {
            $t = ($z - $start[2]) / $direction[2];

            return [$start[0] + $t * $direction[0], $start[1] + $t * $direction[1]];
        };
        $first = $rows[0]['at'];
        $last = $rows[count($rows) - 1]['at'];
        if ($to < $first || $from > $last) {
            throw new RuntimeException("{$where}: ống chạy từ Z {$mm($from)} tới {$mm($to)} mm, ngoài thân (Z {$mm($first)} – {$mm($last)} mm, khung part); không có đỉnh nào nằm dưới nó.");
        }
        foreach ([$from, $to] as $z) {
            if ($z <= $first + 1e-6 || $z >= $last - 1e-6 || array_filter($rows, static fn (array $row): bool => abs($row['at'] - $z) <= 1e-6) !== []) {
                continue;
            }
            $k = 1;
            while ($rows[$k]['at'] < $z) {
                $k++;
            }
            [$a, $b] = [$rows[$k - 1], $rows[$k]];
            $w = ($z - $a['at']) / ($b['at'] - $a['at']);
            $added = ['at' => $z];
            foreach (['half', 'top', 'bottom', 'centre'] as $field) {
                $added[$field] = $a[$field] + $w * ($b[$field] - $a[$field]);
            }
            array_splice($rows, $k, 0, [$added]);
        }
        foreach ($rows as $index => $row) {
            if ($row['at'] < $from - 1e-9 || $row['at'] > $to + 1e-9) {
                continue;
            }
            [$x, $y] = $axisAt($row['at']);
            $underside = $y - $halfHeight;
            $off = max(0.0, abs($row['centre'] - $x) - $halfWidth);
            if ($off >= $row['half']) {
                continue;
            }
            $k = sqrt(1 - ($off / $row['half']) ** 2);
            $highest = (2 * $underside - $row['bottom'] * (1 - $k)) / (1 + $k);
            if ($row['top'] <= $highest + 1e-9) {
                continue;
            }
            $section = "tiết diện Z {$mm($row['at'])} mm (khung part): đáy ống ở Y {$mm($underside)} mm, tâm ống X {$mm($x)} mm, dải ống ±{$mm($halfWidth)} mm; đỉnh thân Y {$mm($row['top'])} mm, đáy thân Y {$mm($row['bottom'])} mm";
            if (isset($row['point'])) {
                throw new RuntimeException("{$where} · xung đột: điểm kỹ thuật {$row['point']} cao hơn đáy ống — {$section}; template không tự dời điểm.");
            }
            if ($highest - $row['bottom'] < 0.04 * $size[1]) {
                throw new RuntimeException("{$where} · xung đột: dưới ống không còn đủ chiều cao cho thân (cần ít nhất ".$mm(0.04 * $size[1])." mm, còn {$mm($highest - $row['bottom'])} mm) — {$section}.");
            }
            $rows[$index]['top'] = $highest;
        }

        return $rows;
    }

    /**
     * @param  list<array{joint: string, from: array{0: float, 1: float, 2: float}, to: array{0: float, 1: float, 2: float}, radius: float}>  $lugs  the lugs the template built, in the frame of the part, by the joint each runs to
     * @param  array{binding_id: string, part_id: string, start: list<float>, end: list<float>, radius_m: float}  $tube  the tube in the frame of the part
     * @param  array<string, array{parts: list<string>, kind: string, point: array{0: float, 1: float, 2: float}}>  $partners  by joint, the other parts of the joint, its kind and its point in the design (mm)
     * @return list<string> one assumption for each lug that reaches into the tube at a joint of the part and the part of the tube
     *
     * @throws RuntimeException with the joint and the coordinates (frame of the part, mm) when a lug reaches into the tube at a joint that does not join the part to the part of the tube
     */
    private static function tubeLinks(array $lugs, array $tube, array $partners, string $partId): array
    {
        $mm = static fn (float $value): string => (string) round($value * 1000, 1);
        $start = array_map('floatval', $tube['start']);
        $end = array_map('floatval', $tube['end']);
        $radius = (float) $tube['radius_m'];
        $found = [];
        foreach ($lugs as $lug) {
            $gap = self::segmentGap($lug['from'], $lug['to'], $start, $end);
            if ($gap >= $radius + $lug['radius'] - 1e-9) {
                continue;
            }
            $joint = $partners[$lug['joint']];
            $point = '('.implode(', ', array_map(static fn (float $value): string => (string) round($value, 1), $joint['point'])).') mm';
            $between = "{$joint['kind']} giữa {$partId} và ".implode(', ', $joint['parts']);
            $reach = "đầu vấu [".implode(', ', array_map($mm, $lug['to']))."] mm (khung part), vấu cách trục ống {$mm($gap)} mm, bán kính ống {$mm($radius)} mm, bán kính vấu {$mm($lug['radius'])} mm";
            if (! in_array($tube['part_id'], $joint['parts'], true)) {
                throw new RuntimeException("Part {$partId} · ống {$tube['part_id']} (binding {$tube['binding_id']}) · xung đột: vấu tới khớp {$lug['joint']} ({$between} tại điểm thiết kế {$point}) lồng vào ống — {$reach}; thiết kế không nối {$partId} với {$tube['part_id']} ở đó, template không tự dời khớp.");
            }
            $found[] = "Link to tube {$tube['part_id']}: the lug to joint {$lug['joint']} ({$joint['kind']} between {$partId} and ".implode(', ', $joint['parts'])." at design point {$point}) reaches into the tube — it comes within {$mm($gap)} mm of its axis (radius {$mm($radius)} mm, lug radius {$mm($lug['radius'])} mm); the design joins the two parts there, so this is the link, not the body covering the tube, and it is kept as built.";
        }

        return $found;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $p1
     * @param  array{0: float, 1: float, 2: float}  $q1
     * @param  array{0: float, 1: float, 2: float}  $p2
     * @param  array{0: float, 1: float, 2: float}  $q2
     * @return float the least distance between the segment p1–q1 and the segment p2–q2
     */
    private static function segmentGap(array $p1, array $q1, array $p2, array $q2): float
    {
        $sub = static fn (array $a, array $b): array => [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
        $dot = static fn (array $a, array $b): float => $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
        $clamp = static fn (float $value): float => max(0.0, min(1.0, $value));
        $d1 = $sub($q1, $p1);
        $d2 = $sub($q2, $p2);
        $r = $sub($p1, $p2);
        $a = $dot($d1, $d1);
        $e = $dot($d2, $d2);
        $f = $dot($d2, $r);
        $s = 0.0;
        $t = 0.0;
        if ($a <= 1e-18 && $e > 1e-18) {
            $t = $clamp($f / $e);
        } elseif ($a > 1e-18) {
            $c = $dot($d1, $r);
            if ($e <= 1e-18) {
                $s = $clamp(-$c / $a);
            } else {
                $b = $dot($d1, $d2);
                $denominator = $a * $e - $b * $b;
                $s = $denominator > 1e-18 ? $clamp(($b * $f - $c * $e) / $denominator) : 0.0;
                $t = ($b * $s + $f) / $e;
                if ($t < 0) {
                    $t = 0.0;
                    $s = $clamp(-$c / $a);
                } elseif ($t > 1) {
                    $t = 1.0;
                    $s = $clamp(($b - $c) / $a);
                }
            }
        }
        $closest = $sub([$p1[0] + $d1[0] * $s, $p1[1] + $d1[1] * $s, $p1[2] + $d1[2] * $s], [$p2[0] + $d2[0] * $t, $p2[1] + $d2[1] * $t, $p2[2] + $d2[2] * $t]);

        return sqrt($dot($closest, $closest));
    }

    /**
     * @param  array<string, mixed>  $row  the tail part as the model draft gives it (part_id, extent_mm)
     * @param  array<string, mixed>  $design
     * @return list<array{part_id: string, from: float, to: float, floor: float, floor_mm: float}>
     */
    private static function recesses(array $row, array $design): array
    {
        $e = $row['extent_mm'];
        $cx = ($e['x_from'] + $e['x_to']) / 2;
        $cz = ($e['z_min'] + $e['z_max']) / 2;
        $found = [];
        foreach ((array) ($design['parts'] ?? []) as $part) {
            $box = is_array($part) ? ($part['extent'] ?? null) : null;
            if (! is_array($box) || ($part['present'] ?? true) !== true || ($part['id'] ?? null) === $row['part_id'] || (self::RECIPES[$part['kind'] ?? ''] ?? null) !== 'seat') {
                continue;
            }
            foreach (['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'] as $key) {
                if (! is_numeric($box[$key] ?? null)) {
                    continue 2;
                }
            }
            if ($box['x_from'] >= $e['x_to'] || $box['x_to'] <= $e['x_from'] || $box['y_min'] >= $e['y_max'] || $box['y_max'] <= $e['y_min'] || $box['z_min'] >= $e['z_max'] || $box['z_max'] <= $e['z_min']) {
                continue;
            }
            $found[] = ['part_id' => (string) $part['id'], 'from' => ($cx - $box['x_to']) / 1000, 'to' => ($cx - $box['x_from']) / 1000, 'floor' => ($box['z_min'] - $cz) / 1000, 'floor_mm' => (float) $box['z_min']];
        }
        usort($found, static fn (array $a, array $b): int => [$a['from'], $a['part_id']] <=> [$b['from'], $b['part_id']]);

        return $found;
    }

    /**
     * @param  array<string, mixed>  $row  the fender as the model draft gives it (part_id, extent_mm)
     * @param  array<string, mixed>  $design
     * @return ?array{part_id: string, up: float, along: float, radius: float, sides: array{0: float, 1: float}} the wheel of the design the fender covers: the one whose middle lies inside the length and the width of the extent and whose top lies under the top of it, the nearest along the motorcycle; its middle from the middle of the fender up and along +Z, its radius, and how far its two sides lie along X from the middle of the fender, in metres; null when there is none
     */
    private static function coveredWheel(array $row, array $design): ?array
    {
        $e = $row['extent_mm'];
        $best = null;

        foreach ((array) ($design['parts'] ?? []) as $part) {
            $box = is_array($part) ? ($part['extent'] ?? null) : null;

            if (! is_array($box) || ($part['present'] ?? true) !== true || (self::RECIPES[$part['kind'] ?? ''] ?? null) !== 'wheel' || array_filter(['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'], static fn (string $key): bool => ! is_numeric($box[$key] ?? null)) !== []) {
                continue;
            }

            $x = ($box['x_from'] + $box['x_to']) / 2;
            $y = ($box['y_min'] + $box['y_max']) / 2;

            if ($x <= $e['x_from'] || $x >= $e['x_to'] || $y <= $e['y_min'] || $y >= $e['y_max'] || $box['z_max'] >= $e['z_max'] || $box['z_max'] <= $e['z_min']) {
                continue;
            }

            $along = (($e['x_from'] + $e['x_to']) / 2 - $x) / 1000;

            if ($best === null || abs($along) < abs($best['along'])) {
                $best = ['part_id' => (string) $part['id'], 'up' => (($box['z_min'] + $box['z_max']) - ($e['z_min'] + $e['z_max'])) / 2000, 'along' => $along, 'radius' => ($box['z_max'] - $box['z_min']) / 2000,
                    'sides' => [(2 * $box['y_min'] - $e['y_min'] - $e['y_max']) / 2000, (2 * $box['y_max'] - $e['y_min'] - $e['y_max']) / 2000]];
            }
        }

        return $best;
    }

    /**
     * @param  list<float>  $size  the extent of the fender
     * @param  array{up: float, along: float, radius: float, sides: array{0: float, 1: float}}  $wheel  coveredWheel()
     * @return list<array<string, mixed>> lofts along the motorcycle: the shell, whose sections lie between two circles about the axle, the inner one FENDER_GAP_SHARE of the room over the tyre and the outer one through the top of the extent, and a lip from its edge down to FENDER_LIP_SHARE of that room below the top of the tyre on each side where the extent leaves room beside the tyre; empty when the extent leaves it no length
     */
    private static function arch(array $size, array $wheel): array
    {
        $outer = $size[1] / 2 - $wheel['up'];
        $inner = $wheel['radius'] + ($outer - $wheel['radius']) * self::FENDER_GAP_SHARE;
        $edge = $wheel['radius'] - ($outer - $wheel['radius']) * self::FENDER_LIP_SHARE;
        $half = $size[0] / 2;
        $lips = array_filter([[-$half, min($wheel['sides'][0], -$half + self::FENDER_LIP_M[1])], [max($wheel['sides'][1], $half - self::FENDER_LIP_M[1]), $half]], static fn (array $lip): bool => $lip[1] - $lip[0] >= self::FENDER_LIP_M[0]);
        $lowest = max(0.0, -$size[1] / 2 - $wheel['up']);
        $reach = min(0.96 * $inner, sqrt(max(0.0, $inner * $inner - $lowest * $lowest)));
        $from = max(-$size[2] / 2, $wheel['along'] - $reach);
        $to = min($size[2] / 2, $wheel['along'] + $reach);

        if ($to - $from < 0.1 * $size[2]) {
            return [];
        }

        $sections = [];
        $hanging = array_fill_keys(array_keys($lips), []);
        $first = asin(($from - $wheel['along']) / $inner);
        $last = asin(($to - $wheel['along']) / $inner);

        for ($i = 0; $i <= self::FENDER_SECTIONS; $i++) {
            $off = $inner * sin($first + ($last - $first) * $i / self::FENDER_SECTIONS);
            $high = sqrt($outer * $outer - $off * $off);
            $low = sqrt(max(0.0, $inner * $inner - $off * $off));
            $width = $lips === [] ? 0.46 * $size[0] * (1 - 0.2 * max(0.0, abs(2 * $i / self::FENDER_SECTIONS - 1) - 0.5) / 0.5) : $half;
            $points = [];

            for ($v = 0; $v < 16; $v++) {
                $a = 2 * M_PI * $v / 16;
                $points[] = [$width * cos($a), $wheel['up'] + ($high + $low) / 2 + ($high - $low) / 2 * sin($a)];
            }

            $sections[] = ['at' => $wheel['along'] + $off, 'points' => $points];
            $top = $wheel['up'] + ($high + $low) / 2;
            $bottom = $wheel['up'] + max($lowest, sqrt(max(0.0, $edge * $edge - $off * $off)));

            foreach ($lips as $side => [$near, $far]) {
                $hanging[$side][] = ['at' => $wheel['along'] + $off, 'points' => [[$near, $bottom], [$far, $bottom], [$far, $top], [$near, $top]]];
            }
        }

        return array_map(static fn (array $rings): array => ['type' => 'loft', 'params' => ['axis' => 'z', 'sections' => $rings, 'cap_ends' => true]], [$sections, ...array_values($hanging)]);
    }

    private static function loft(array $size, string $shape): array
    {
        $widths = match ($shape) {
            'tank' => [0.12, 0.72, 1, 0.82, 0.2],
            'seat' => [0.55, 0.95, 1, 0.8, 0.45],
            'tail' => [0.5, 0.85, 1, 0.85, 0.3],
            default => [0.8, 1, 1, 1, 0.8],
        };
        $sections = [];
        foreach ($widths as $i => $width) {
            $points = [];
            $fender = $shape === 'fender';
            $verticalRadius = $fender ? $size[1] * 0.1 : $size[1] * 0.45 * $width;
            $cy = $fender ? (1 - abs($i - 2) / 2) * $size[1] * 0.65 - $size[1] * 0.32 : 0;
            for ($v = 0; $v < 16; $v++) {
                $a = 2 * M_PI * $v / 16;
                $points[] = [$size[0] * 0.46 * $width * cos($a), $cy + $verticalRadius * sin($a)];
            }
            $sections[] = ['at' => ($i / 4 - 0.5) * $size[2] * 0.96, 'points' => $points];
        }

        return ['type' => 'loft', 'params' => ['axis' => 'z', 'sections' => $sections, 'cap_ends' => true]];
    }
}
