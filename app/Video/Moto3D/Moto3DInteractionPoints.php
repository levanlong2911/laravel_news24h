<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;

/**
 * The interaction points of a vehicle as the approved design gives them, in the form of execution.interaction_points: every
 * connection of the design with a whole point becomes point:<Jnn> in the vehicle frame and point:<Jnn>_<Pnn> in the frame of
 * each present part it joins; every named point of a present part becomes point:<Pnn>_<name> in the frame of that part. The
 * positions are the design millimetres through Moto3DCoordinates (design-mm-v1) and the model manifest (x_anchor_mm, the rest
 * transform of each part); the kind of a joint point follows the kind of its connection, the kind and normal of a part point
 * follow the anchor of the model. A point the design does not give whole is left out and named in gaps(): nothing is invented.
 */
final class Moto3DInteractionPoints
{
    /** @var array<string, string> the kind of an anchor of the model (Moto3DModel@1.0.0) to the kind of an interaction point */
    public const ANCHOR_KINDS = ['mount' => 'mount', 'grip' => 'grip', 'tool' => 'tool_tip', 'contact' => 'contact', 'seat' => 'seat', 'peg' => 'foot_rest', 'axle' => 'pivot'];

    /** @var array<string, string> the kind of a design connection that is not a mount, to the kind of an interaction point */
    public const CONNECTION_KINDS = ['pivot' => 'pivot'];

    /**
     * @param  array<string, mixed>  $design  the approved design: parts (id, points {name: {x, y, z}}) and connections (id, kind, between, point {x, y, z}) in millimetres
     * @param  array<string, mixed>  $model  the model manifest (Moto3DModel@1.0.0) the points are used with
     * @return list<array{id: string, frame: string, position: array{0: float, 1: float, 2: float}, normal: ?array{0: float, 1: float, 2: float}, kind: string, evidence: list<array{source: string, pointer: string, value: string|int|float|null}>}> the joint points by connection id (vehicle frame first, then the frame of each part in the order of between), then the part points by part id and point name
     *
     * @throws InvalidArgumentException when the model gives no x_anchor_mm
     */
    public static function fromDesign(array $design, array $model): array
    {
        return self::read($design, $model)['points'];
    }

    /**
     * The seat point of a vehicle whose design names no point of kind seat: on the one present part of the model of kind
     * seat, its anchor named seat (else its only anchor), else the middle of the top of its box, in the frame of that part.
     *
     * @param  array<string, mixed>  $model  the model manifest (Moto3DModel@1.0.0)
     * @return ?array{id: string, frame: string, position: array{0: float, 1: float, 2: float}, normal: null, kind: string, evidence: list<array{source: string, pointer: string, value: string|int|float|null}>} null when the model has no single seat part
     */
    public static function seatOf(array $model): ?array
    {
        $seats = array_values(array_filter((array) ($model['parts'] ?? []), static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? false) === true && ($part['kind'] ?? null) === 'seat' && is_array($part['transform'] ?? null)));

        if (count($seats) !== 1 || ! Moto3DCoordinates::finite($model['coordinate']['x_anchor_mm'] ?? null)) {
            return null;
        }

        $part = $seats[0];
        $anchors = array_values(array_filter((array) ($part['anchors'] ?? []), static fn (mixed $anchor): bool => is_array($anchor) && Moto3DStructure::vec3($anchor['position'] ?? null)));
        $named = array_values(array_filter($anchors, static fn (array $anchor): bool => ($anchor['id'] ?? null) === 'seat'));
        $anchor = $named[0] ?? (count($anchors) === 1 ? $anchors[0] : null);
        $partId = (string) $part['part_id'];

        if ($anchor !== null) {
            $vehicle = array_map('floatval', (array) $anchor['position']);
            $evidence = [['source' => 'design', 'pointer' => "parts/{$partId}/kind", 'value' => 'seat'], ['source' => 'design', 'pointer' => "model/parts/{$partId}/anchors/".(string) ($anchor['id'] ?? ''), 'value' => (string) ($anchor['id'] ?? '')]];
        } elseif (is_array($part['extent_mm'] ?? null)) {
            $box = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], (float) $model['coordinate']['x_anchor_mm']);
            $vehicle = [(float) $box['center'][0], (float) $box['center'][1] + (float) $box['size'][1] / 2, (float) $box['center'][2]];
            $evidence = [['source' => 'design', 'pointer' => "parts/{$partId}/kind", 'value' => 'seat'], ['source' => 'design', 'pointer' => "parts/{$partId}/extent", 'value' => 'top']];
        } else {
            return null;
        }

        return ['id' => "point:{$partId}_seat", 'frame' => "part:{$partId}", 'position' => self::clean(self::local($part['transform'], [$vehicle[0], $vehicle[1], $vehicle[2]])), 'normal' => null, 'kind' => 'seat', 'evidence' => $evidence];
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $model
     * @return list<string> every connection or part point of the design that gives no interaction point, and why (Vietnamese)
     */
    public static function gaps(array $design, array $model): array
    {
        return self::read($design, $model)['gaps'];
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $model
     * @return array{points: list<array<string, mixed>>, gaps: list<string>}
     */
    private static function read(array $design, array $model): array
    {
        $anchor = $model['coordinate']['x_anchor_mm'] ?? null;

        if (! Moto3DCoordinates::finite($anchor)) {
            throw new InvalidArgumentException('Mô hình 3D không có coordinate.x_anchor_mm để đặt điểm tương tác của thiết kế.');
        }

        $anchor = (float) $anchor;
        $parts = [];

        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? false) === true && is_string($part['part_id'] ?? null) && is_array($part['transform'] ?? null)) {
                $parts[$part['part_id']] = $part;
            }
        }

        $points = [];
        $gaps = [];
        $connections = array_values(array_filter((array) ($design['connections'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['id'] ?? null)));
        usort($connections, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        foreach ($connections as $connection) {
            $id = $connection['id'];
            $point = $connection['point'] ?? null;

            if (preg_match('/^[A-Za-z0-9_]+$/', $id) !== 1) {
                $gaps[] = "Mối nối {$id}: mã không dùng được làm mã điểm tương tác.";

                continue;
            }

            if (! is_array($point) || array_filter(['x', 'y', 'z'], static fn (string $axis): bool => ! Moto3DCoordinates::finite($point[$axis] ?? null)) !== []) {
                $gaps[] = "Mối nối {$id}: thiết kế không cho đủ toạ độ x, y, z — không có điểm tương tác.";

                continue;
            }

            $vehicle = Moto3DCoordinates::designToThree($point, $anchor);
            $kind = self::CONNECTION_KINDS[(string) ($connection['kind'] ?? '')] ?? 'mount';
            $evidence = [
                ['source' => 'design', 'pointer' => "connections/{$id}/point/x", 'value' => $point['x']],
                ['source' => 'design', 'pointer' => "connections/{$id}/point/y", 'value' => $point['y']],
                ['source' => 'design', 'pointer' => "connections/{$id}/point/z", 'value' => $point['z']],
                ['source' => 'design', 'pointer' => "connections/{$id}/kind", 'value' => is_string($connection['kind'] ?? null) ? $connection['kind'] : null],
            ];
            $points[] = ['id' => "point:{$id}", 'frame' => 'vehicle', 'position' => self::clean($vehicle), 'normal' => null, 'kind' => $kind, 'evidence' => $evidence];

            foreach (array_values(array_unique(array_filter((array) ($connection['between'] ?? []), 'is_string'))) as $index => $partId) {
                if (! isset($parts[$partId])) {
                    $gaps[] = "Mối nối {$id}: part {$partId} không có trong mô hình — không có điểm trong hệ của part đó.";

                    continue;
                }

                $points[] = [
                    'id' => "point:{$id}_{$partId}",
                    'frame' => "part:{$partId}",
                    'position' => self::clean(self::local($parts[$partId]['transform'], $vehicle)),
                    'normal' => null,
                    'kind' => $kind,
                    'evidence' => [...$evidence, ['source' => 'design', 'pointer' => "connections/{$id}/between/{$index}", 'value' => $partId]],
                ];
            }
        }

        $designParts = array_values(array_filter((array) ($design['parts'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['id'] ?? null)));
        usort($designParts, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        foreach ($designParts as $part) {
            $partId = $part['id'];
            $named = is_array($part['points'] ?? null) ? $part['points'] : [];
            ksort($named, SORT_STRING);

            if ($named === []) {
                continue;
            }

            if (! isset($parts[$partId])) {
                $gaps[] = "Part {$partId}: không có trong mô hình — các điểm của nó không thành điểm tương tác.";

                continue;
            }

            $anchors = array_column(array_filter((array) $parts[$partId]['anchors'], 'is_array'), null, 'id');

            foreach ($named as $name => $point) {
                $name = (string) $name;

                if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
                    $gaps[] = "Part {$partId}: điểm {$name} có tên không dùng được làm mã điểm tương tác.";

                    continue;
                }

                if (! is_array($point) || array_filter(['x', 'y', 'z'], static fn (string $axis): bool => ! Moto3DCoordinates::finite($point[$axis] ?? null)) !== []) {
                    $gaps[] = "Part {$partId}: điểm {$name} thiếu toạ độ trong thiết kế — không có điểm tương tác.";

                    continue;
                }

                $modelAnchor = $anchors[$name] ?? null;
                $normal = is_array($modelAnchor) && Moto3DStructure::vec3($modelAnchor['normal'] ?? null) ? self::localDirection($parts[$partId]['transform'], $modelAnchor['normal']) : null;
                $points[] = [
                    'id' => "point:{$partId}_{$name}",
                    'frame' => "part:{$partId}",
                    'position' => self::clean(self::local($parts[$partId]['transform'], Moto3DCoordinates::designToThree($point, $anchor))),
                    'normal' => $normal === null ? null : self::clean($normal),
                    'kind' => self::ANCHOR_KINDS[(string) ($modelAnchor['kind'] ?? '')] ?? 'mount',
                    'evidence' => [
                        ['source' => 'design', 'pointer' => "parts/{$partId}/points/{$name}/x", 'value' => $point['x']],
                        ['source' => 'design', 'pointer' => "parts/{$partId}/points/{$name}/y", 'value' => $point['y']],
                        ['source' => 'design', 'pointer' => "parts/{$partId}/points/{$name}/z", 'value' => $point['z']],
                    ],
                ];
            }
        }

        return ['points' => $points, 'gaps' => $gaps];
    }

    /**
     * @param  array<string, mixed>  $transform  {position, rotation_deg (intrinsic XYZ), scale} of the part in vehicle space
     * @param  array{0: float, 1: float, 2: float}  $vehicle
     * @return array{0: float, 1: float, 2: float} the point in the frame of the part: the inverse of its rest transform
     */
    private static function local(array $transform, array $vehicle): array
    {
        $t = (array) $transform['position'];
        $s = (array) ($transform['scale'] ?? [1, 1, 1]);
        $r = self::transposed(self::matrix((array) ($transform['rotation_deg'] ?? [0, 0, 0])), [$vehicle[0] - $t[0], $vehicle[1] - $t[1], $vehicle[2] - $t[2]]);

        return [$r[0] / $s[0], $r[1] / $s[1], $r[2] / $s[2]];
    }

    /**
     * @param  array<string, mixed>  $transform
     * @param  list<float|int>  $direction  a direction in vehicle space
     * @return ?array{0: float, 1: float, 2: float} the unit direction in the frame of the part (normals follow the transpose of the inverse), null for a zero direction
     */
    private static function localDirection(array $transform, array $direction): ?array
    {
        $s = (array) ($transform['scale'] ?? [1, 1, 1]);
        $r = self::transposed(self::matrix((array) ($transform['rotation_deg'] ?? [0, 0, 0])), [(float) $direction[0], (float) $direction[1], (float) $direction[2]]);
        $d = [$r[0] * $s[0], $r[1] * $s[1], $r[2] * $s[2]];
        $length = sqrt($d[0] ** 2 + $d[1] ** 2 + $d[2] ** 2);

        return $length < 1e-12 ? null : [$d[0] / $length, $d[1] / $length, $d[2] / $length];
    }

    /**
     * @param  list<float|int>  $degrees  Euler [x, y, z], intrinsic XYZ (Three.js order 'XYZ')
     * @return array{0: array{0: float, 1: float, 2: float}, 1: array{0: float, 1: float, 2: float}, 2: array{0: float, 1: float, 2: float}} the rotation matrix Rx * Ry * Rz by rows
     */
    private static function matrix(array $degrees): array
    {
        $x = Moto3DCoordinates::sinCosDeg((float) $degrees[0]);
        $y = Moto3DCoordinates::sinCosDeg((float) $degrees[1]);
        $z = Moto3DCoordinates::sinCosDeg((float) $degrees[2]);
        [$a, $b] = [$x['cos'], $x['sin']];
        [$c, $d] = [$y['cos'], $y['sin']];
        [$e, $f] = [$z['cos'], $z['sin']];

        return [
            [$c * $e, -$c * $f, $d],
            [$a * $f + $b * $e * $d, $a * $e - $b * $f * $d, -$b * $c],
            [$b * $f - $a * $e * $d, $b * $e + $a * $f * $d, $a * $c],
        ];
    }

    /**
     * @param  array<int, array{0: float, 1: float, 2: float}>  $m
     * @param  array{0: float, 1: float, 2: float}  $v
     * @return array{0: float, 1: float, 2: float} the transpose of the matrix times the vector
     */
    private static function transposed(array $m, array $v): array
    {
        return [
            $m[0][0] * $v[0] + $m[1][0] * $v[1] + $m[2][0] * $v[2],
            $m[0][1] * $v[0] + $m[1][1] * $v[1] + $m[2][1] * $v[2],
            $m[0][2] * $v[0] + $m[1][2] * $v[1] + $m[2][2] * $v[2],
        ];
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $vector
     * @return array{0: float, 1: float, 2: float} the vector as floats with negative zeros made positive, so the same point always encodes the same
     */
    private static function clean(array $vector): array
    {
        return [(float) $vector[0] + 0.0, (float) $vector[1] + 0.0, (float) $vector[2] + 0.0];
    }
}
