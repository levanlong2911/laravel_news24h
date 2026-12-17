<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The Moto3DModel document code writes from the approved design before a model fills it in: every SOURCE number copied
 * (extent, points, design parent, presence), every DERIVED number computed by a named formula (the anchor of the axes,
 * the rest transform of each part, wheel axles and rolling radii, the steering axis, wheel spin and steer joints), and the
 * fields only a model may propose (generator, material, the in-work variant, the kickstand axis and range) left empty and
 * listed in `fill`. `fixed` lists every value the answer must give back unchanged, so the check can hold it to them.
 * A design point that lacks a coordinate is an anchor with the coordinates the design gives converted and the one it
 * lacks left null: `fill[].points` names it, its known coordinates and the axis a model supplies. Code never takes 0 for it.
 * A wheel whose `axle` is such a point has no rig in the draft; rigged() derives it by the same formula from the anchor
 * the answer completed, and rigRules() gives the check the values an answer is then held to.
 */
final class Moto3DModelDraft
{
    public const FORMAT = 'moto-3d-model-v1';

    /** @var string the schema a new model is written in */
    public const SCHEMA_VERSION = '1.1.0';

    /** @var string the contract of the output slot (ScriptEvaluation::contract() starts with it) */
    public const CONTRACT = 'moto/Moto3DModel@1.1.0';

    public const SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DModel-1.1.0.schema.json';

    /** @var string the schema of the models built before 1.1.0; they stay valid in it */
    public const SCHEMA_VERSION_FIRST = '1.0.0';

    public const SCHEMA_FILE_FIRST = 'resources/ai/moto/3d/Moto3DModel-1.0.0.schema.json';

    public const SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DModel';

    /** @var string the formulas of this class, recorded with every draft */
    public const DRAFT_VERSION = 'moto-3d-model-draft-v1';

    /** @var list<string> design part kinds that are a wheel with an axle */
    public const WHEEL_KINDS = ['front_wheel', 'rear_wheel'];

    /** @var array<string, string> design part kinds that turn with a wheel, by the kind of that wheel */
    public const FOLLOWER_KINDS = ['front_brake' => 'front_wheel', 'rear_brake' => 'rear_wheel'];

    public const STEERING_KIND = 'front_suspension';

    public const STAND_KIND = 'side_stand';

    /** @var string the variant of a part while it is made */
    public const MADE = 'being_made';

    /** @var list<string> the origins of a design part kept from the base motorcycle; every other part is made in the film */
    public const BASE_ORIGINS = ['base'];

    /** @var array{color: string, roughness: int, metalness: int, label: string} the material an absent part carries, never drawn */
    public const ABSENT_MATERIAL = ['color' => '#808080', 'roughness' => 1, 'metalness' => 0, 'label' => 'absent'];

    /** @var array<string, int> the index, in a vehicle-space [X, Y, Z], of what each design axis becomes under design-mm-v1 (X = y, Y = z, Z = x_anchor - x) */
    public const AXIS_INDEX = ['x' => 2, 'y' => 0, 'z' => 1];

    /** @var string the form of a design point name that becomes an anchor id */
    private const POINT_NAME = '/^[a-z][a-z0-9_]*$/';

    /**
     * @param  array<string, mixed>  $design  the data of the approved design (output_json.design.data)
     * @param  list<array{kind: string, id: string, sha256: string}>  $sources  the pinned sources
     * @param  string  $schemaVersion  the schema of the document; that of the revision when one already stored is checked again
     * @return array{document: array<string, mixed>, fixed: array{values: array<string, mixed>, items: list<array{list: string, key: string, value: array<string, mixed>, fields: ?list<string>}>}, fill: list<array{part_id: string, fields: list<string>, bounds_m: ?array{min: list<float>, max: list<float>}, points?: list<array{anchor: string, design_mm: array<string, float|int>, missing_axes: list<string>, position: list<?float>, missing_index: list<int>}>}>, gaps: list<string>, required_variants: array<string, list<string>>}
     *
     * @throws \InvalidArgumentException when no part present in the default configuration has an extent
     */
    public static function build(string $projectId, int $revision, array $design, array $sources, string $fingerprint, string $schemaVersion = self::SCHEMA_VERSION): array
    {
        $parts = array_values(array_filter((array) ($design['parts'] ?? []), 'is_array'));
        $anchor = Moto3DCoordinates::xAnchorFromParts($parts);
        $byId = array_column($parts, null, 'id');
        $gaps = [];
        $fixed = ['values' => [], 'items' => []];
        $fill = [];
        $required = [];
        $rows = [];

        foreach ($parts as $index => $part) {
            [$row, $partFill, $partGaps] = self::part($part, $anchor);
            $rows[] = $row;
            $gaps = [...$gaps, ...$partGaps];
            $at = '/parts/'.$index;

            if ($partFill === null) {
                $fixed['values'][$at] = $row;

                continue;
            }

            foreach (['part_id', 'present', 'kind', 'name', 'design_parent', 'transform', 'extent_mm'] as $key) {
                $fixed['values'][$at.'/'.$key] = $row[$key];
            }

            foreach ($row['anchors'] as $item) {
                $fixed['items'][] = ['list' => $at.'/anchors', 'key' => 'id', 'value' => $item, 'fields' => in_array(null, $item['position'], true) ? ['id', 'kind', 'normal'] : null];
            }

            foreach ($row['provenance'] as $item) {
                $fixed['items'][] = ['list' => $at.'/provenance', 'key' => 'path', 'value' => $item, 'fields' => null];
            }

            $fill[] = $partFill;

            if (in_array('variants.'.self::MADE, $partFill['fields'], true)) {
                $required[(string) $part['id']] = [self::MADE];
            }
        }

        [$vehicle, $rows, $vehicleGaps, $jointRules, $jointFill] = self::vehicle($design, $byId, $rows, $anchor);
        $gaps = [...$gaps, ...$vehicleGaps];

        foreach ($rows as $index => $row) {
            foreach ($row['joints'] as $joint) {
                $rule = $jointRules[$row['part_id'].'.'.$joint['id']] ?? null;
                $fixed['items'][] = ['list' => '/parts/'.$index.'/joints', 'key' => 'id', 'value' => $joint, 'fields' => $rule];
            }

            foreach ($row['variants'] as $variant) {
                $fixed['items'][] = ['list' => '/parts/'.$index.'/variants', 'key' => 'state_id', 'value' => $variant, 'fields' => ['state_id']];
            }

            foreach ($row['provenance'] as $item) {
                if (str_starts_with((string) $item['path'], 'joints.')) {
                    $fixed['items'][] = ['list' => '/parts/'.$index.'/provenance', 'key' => 'path', 'value' => $item, 'fields' => null];
                }
            }
        }

        foreach ($fill as $key => $entry) {
            $fill[$key]['fields'] = [...$entry['fields'], ...($jointFill[$entry['part_id']] ?? [])];
        }

        $document = [
            'format' => self::FORMAT,
            'schema_version' => $schemaVersion,
            'project_id' => $projectId,
            'revision' => $revision,
            'sources' => array_values($sources),
            'source_fingerprint' => $fingerprint,
            'coordinate' => Moto3DCoordinates::FRAME + ['x_anchor_mm' => $anchor],
            'vehicle' => $vehicle,
            'parts' => $rows,
            'issues' => [],
        ];

        foreach (['format', 'schema_version', 'project_id', 'revision', 'sources', 'source_fingerprint', 'coordinate', 'vehicle'] as $key) {
            $fixed['values']['/'.$key] = $document[$key];
        }

        return ['document' => $document, 'fixed' => $fixed, 'fill' => $fill, 'gaps' => $gaps, 'required_variants' => $required];
    }

    /**
     * @param  mixed  $document  a model, as arrays or as the objects of its JSON
     * @return string the released schema file the model is held to: the one of the schema_version it states
     */
    public static function schemaFile(mixed $document): string
    {
        $version = is_object($document) ? ($document->schema_version ?? null) : (is_array($document) ? ($document['schema_version'] ?? null) : null);

        return $version === self::SCHEMA_VERSION_FIRST ? self::SCHEMA_FILE_FIRST : self::SCHEMA_FILE;
    }

    /** @return string the hash of a manifest, without what the server writes into it */
    public static function hash(array $document): string
    {
        return CanonicalJson::hash(array_diff_key($document, ['validation' => true]));
    }

    /**
     * @param  array<string, mixed>  $part  a design part
     * @return array<string, array{given: array<string, float|int>, missing: list<string>}> by name, every point of the part that gives at least one of x, y, z and lacks another: the coordinates it gives, as the design writes them, and the axes it lacks
     */
    public static function incompletePoints(array $part): array
    {
        $found = [];

        foreach ((array) ($part['points'] ?? []) as $name => $point) {
            if (! is_array($point) || preg_match(self::POINT_NAME, (string) $name) !== 1) {
                continue;
            }

            $given = [];

            foreach (array_keys(self::AXIS_INDEX) as $axis) {
                if (Moto3DCoordinates::finite($point[$axis] ?? null)) {
                    $given[$axis] = $point[$axis];
                }
            }

            if ($given !== [] && count($given) < count(self::AXIS_INDEX)) {
                $found[(string) $name] = ['given' => $given, 'missing' => array_values(array_diff(array_keys(self::AXIS_INDEX), array_keys($given)))];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $part  a design part
     * @return array{0: array<string, mixed>, 1: ?array{part_id: string, fields: list<string>, bounds_m: ?array{min: list<float>, max: list<float>}, points?: list<array<string, mixed>>}, 2: list<string>} the row of the part, what a model fills in it (null for an absent part, which is fixed whole) and the gaps of its points
     */
    private static function part(array $part, float $anchor): array
    {
        $id = (string) $part['id'];
        $present = ($part['present'] ?? true) !== false;
        $extent = self::extent($part['extent'] ?? null);
        $source = static fn (string $path, string $field): array => ['path' => $path, 'kind' => 'source', 'basis' => "design parts[{$id}].{$field}"];
        $row = [
            'part_id' => $id,
            'present' => $present,
            'kind' => (string) ($part['kind'] ?? 'part'),
            'name' => (string) ($part['name'] ?? $id),
            'design_parent' => is_string($part['parent'] ?? null) && $part['parent'] !== '' ? $part['parent'] : null,
            'generator' => null,
            'transform' => ['position' => [0.0, 0.0, 0.0], 'rotation_deg' => [0, 0, 0], 'scale' => [1, 1, 1]],
            'extent_mm' => $extent,
            'material' => null,
            'anchors' => [],
            'joints' => [],
            'variants' => [],
            'provenance' => [$source('present', 'present'), $source('design_parent', 'parent')],
        ];

        if (! $present) {
            $row['material'] = self::ABSENT_MATERIAL;

            if ($extent !== null) {
                $row['provenance'][] = $source('extent_mm', 'extent');
            }

            return [$row, null, []];
        }

        $gaps = [];
        $bounds = null;

        if ($extent !== null) {
            $box = Moto3DCoordinates::extentToThreeBox($extent, $anchor);
            $row['transform']['position'] = $box['center'];
            $bounds = [
                'min' => array_map(static fn (float $value, float $center): float => $value - $center, $box['min'], $box['center']),
                'max' => array_map(static fn (float $value, float $center): float => $value - $center, $box['max'], $box['center']),
            ];
            $row['provenance'][] = $source('extent_mm', 'extent');
            $row['provenance'][] = ['path' => 'transform', 'kind' => 'derived', 'basis' => "centre of design parts[{$id}].extent by ".Moto3DCoordinates::SOURCE.' (Moto3DCoordinates::extentToThreeBox), no rotation, unit scale'];
        } else {
            $gaps[] = "Part {$id} có mặt nhưng thiết kế không cho extent — không có vị trí để dựng hình.";
        }

        $incomplete = self::incompletePoints($part);
        $points = [];

        foreach ((array) ($part['points'] ?? []) as $name => $point) {
            $name = (string) $name;

            if (! is_array($point) || preg_match(self::POINT_NAME, $name) !== 1) {
                continue;
            }

            if (isset($incomplete[$name])) {
                ['given' => $given, 'missing' => $missing] = $incomplete[$name];
                $position = Moto3DCoordinates::designMmToThree((float) ($given['x'] ?? 0), (float) ($given['y'] ?? 0), (float) ($given['z'] ?? 0), $anchor);
                $indexes = array_map(static fn (string $axis): int => self::AXIS_INDEX[$axis], $missing);
                sort($indexes);

                foreach ($indexes as $index) {
                    $position[$index] = null;
                }

                $row['anchors'][] = ['id' => $name, 'kind' => self::anchorKind($name), 'position' => $position, 'normal' => null];
                $row['provenance'][] = ['path' => 'anchors.'.$name, 'kind' => 'source', 'basis' => "design parts[{$id}].points.{$name} (".implode(', ', array_keys($given)).') by '.Moto3DCoordinates::SOURCE.'; '.implode(', ', $missing).(count($missing) === 1 ? ' is' : ' are').' not given'];
                $points[] = ['anchor' => $name, 'design_mm' => $given, 'missing_axes' => $missing, 'position' => $position, 'missing_index' => $indexes];
                $gaps[] = "Điểm {$name} của part {$id} thiếu toạ độ ".implode(', ', $missing).' trong thiết kế — giữ nguyên toạ độ thiết kế cho, trục thiếu do mô hình đề xuất kèm cơ sở, không tự lấy 0.';

                continue;
            }

            try {
                $position = Moto3DCoordinates::designToThree($point, $anchor, 'error', "{$id}.{$name}");
            } catch (Moto3DMissingCoordinate) {
                $gaps[] = "Điểm {$name} của part {$id} không có toạ độ x, y, z nào trong thiết kế — không thành điểm neo.";

                continue;
            }

            $row['anchors'][] = ['id' => $name, 'kind' => self::anchorKind($name), 'position' => $position, 'normal' => null];
            $row['provenance'][] = ['path' => 'anchors.'.$name, 'kind' => 'source', 'basis' => "design parts[{$id}].points.{$name} by ".Moto3DCoordinates::SOURCE];
        }

        $fields = ['generator', 'material'];

        if (! in_array($part['origin'] ?? null, self::BASE_ORIGINS, true)) {
            $row['variants'][] = ['state_id' => self::MADE, 'generator' => null, 'material' => null, 'visible' => true];
            $fields[] = 'variants.'.self::MADE;
        }

        foreach ($points as $point) {
            $fields[] = 'anchors.'.$point['anchor'];
        }

        return [$row, ['part_id' => $id, 'fields' => $fields, 'bounds_m' => $bounds] + ($points === [] ? [] : ['points' => $points]), $gaps];
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, array<string, mixed>>  $byId  the design parts by id
     * @param  list<array<string, mixed>>  $rows  the rows of the parts
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<string>, 3: array<string, ?list<string>>, 4: array<string, list<string>>} the vehicle block, the rows with the joints code gives, the gaps, by part.joint the fields of a joint the answer must keep (null keeps all of it) and by part the joints a model completes
     */
    private static function vehicle(array $design, array $byId, array $rows, float $anchor): array
    {
        $index = array_flip(array_column($rows, 'part_id'));
        $gaps = [];
        $rules = [];
        $fill = [];
        $wheels = [];
        $present = static fn (string $id): bool => isset($byId[$id]) && ($byId[$id]['present'] ?? true) !== false;

        foreach ($byId as $id => $part) {
            $id = (string) $id;

            if (! $present($id) || ! in_array($part['kind'] ?? null, self::WHEEL_KINDS, true)) {
                continue;
            }

            $rig = self::wheelRig($rows[$index[$id]], $rows, false);

            if ($rig === null) {
                $lacking = self::incompletePoints($part)['axle']['missing'] ?? null;
                $gaps[] = $lacking !== null && $rows[$index[$id]]['extent_mm'] !== null
                    ? "Bánh xe {$id}: điểm axle thiếu toạ độ ".implode(', ', $lacking).' trong thiết kế — trục quay của bánh do code dựng lại từ điểm axle khi toạ độ thiếu đã được điền.'
                    : "Bánh xe {$id} thiếu điểm axle hoặc extent trong thiết kế — không dựng được trục quay.";

                continue;
            }

            $wheels[] = $rig['wheel'];
            $rows[$index[$id]]['joints'][] = $rig['joint'];
            $rows[$index[$id]]['provenance'][] = $rig['provenance'];
            $rules[$id.'.spin'] = null;
        }

        $steering = null;
        $fork = null;

        foreach ($byId as $id => $part) {
            if ($present((string) $id) && ($part['kind'] ?? null) === self::STEERING_KIND) {
                $fork = (string) $id;

                break;
            }
        }

        if ($fork !== null) {
            $pivot = self::steeringPivot($design, $fork, $anchor);
            $rake = $design['motorcycle']['specs']['rake']['value'] ?? null;
            $lock = $design['rider_interface']['clearances']['steering_lock']['value'] ?? null;

            if ($pivot === null || ! Moto3DCoordinates::finite($rake)) {
                $gaps[] = "Thiết kế không cho đủ trục lái của {$fork} (khớp pivot với khung và góc rake) — chưa có trục lái.";
            } else {
                $trig = Moto3DCoordinates::sinCosDeg((float) $rake);
                $axis = [0.0, $trig['cos'], -$trig['sin']];
                $steering = ['part_ids' => self::steered($byId, $fork, $present), 'axis_point' => $pivot, 'axis_dir' => $axis, 'joint' => $fork.'.steer'];
                $known = Moto3DCoordinates::finite($lock);
                $rows[$index[$fork]]['joints'][] = ['id' => 'steer', 'kind' => 'revolute', 'pivot' => $pivot, 'axis' => $axis, 'min' => $known ? -(float) $lock : null, 'max' => $known ? (float) $lock : null, 'unit' => 'deg', 'role' => 'steer'];
                $rows[$index[$fork]]['provenance'][] = ['path' => 'joints.steer', 'kind' => 'derived', 'basis' => 'design connections pivot of '.$fork.' with its parent; axis tilted rearward by motorcycle.specs.rake'.($known ? '; range ± rider_interface.clearances.steering_lock' : '')];
                $rules[$fork.'.steer'] = $known ? null : ['id', 'kind', 'pivot', 'axis', 'unit', 'role'];

                if (! $known) {
                    $fill[$fork][] = 'joints.steer';
                }
            }
        }

        foreach ($byId as $id => $part) {
            $id = (string) $id;

            if (! $present($id) || ($part['kind'] ?? null) !== self::STAND_KIND) {
                continue;
            }

            $pivot = self::anchorOf($rows[$index[$id]], 'pivot');

            if ($pivot === null) {
                $gaps[] = "Chân chống {$id} không có điểm pivot trong thiết kế — chưa có khớp chân chống.";

                continue;
            }

            $rows[$index[$id]]['joints'][] = ['id' => 'stand', 'kind' => 'revolute', 'pivot' => $pivot, 'axis' => [1, 0, 0], 'min' => 0, 'max' => 0, 'unit' => 'deg', 'role' => 'kickstand'];
            $rows[$index[$id]]['provenance'][] = ['path' => 'joints.stand', 'kind' => 'source', 'basis' => "pivot = design parts[{$id}].points.pivot; axis and range are proposed"];
            $rules[$id.'.stand'] = ['id', 'kind', 'pivot', 'unit', 'role'];
            $fill[$id][] = 'joints.stand';
        }

        return [['wheels' => $wheels, 'steering' => $steering, 'ground_y' => 0], $rows, $gaps, $rules, $fill];
    }

    /**
     * The rig of a wheel, by the one formula of this class: the axle is the `axle` anchor of the part, the rolling radius
     * half the height of its extent, the wheel spins about the lateral +X, the brake parts of its kind turn with it.
     *
     * @param  mixed  $row  the row of a wheel part: of the draft, or of an answer (read defensively)
     * @param  array<int, mixed>  $rows  every row of the document, for the parts that follow the wheel
     * @param  bool  $completed  whether the axle is a design point a model completed, for the basis of the provenance
     * @return ?array{part_id: string, wheel: array{part_id: string, axle: list<float|int>, rolling_radius_m: float, spin_joint: string, followers: list<string>}, joint: array<string, mixed>, provenance: array{path: string, kind: string, basis: string}} null when the part has no whole axle anchor or no extent
     */
    private static function wheelRig(mixed $row, array $rows, bool $completed): ?array
    {
        if (! is_array($row) || ! is_string($row['part_id'] ?? null)) {
            return null;
        }

        $id = $row['part_id'];
        $axle = null;

        foreach (is_array($row['anchors'] ?? null) ? $row['anchors'] : [] as $anchor) {
            if (is_array($anchor) && ($anchor['id'] ?? null) === 'axle' && Moto3DStructure::vec3($anchor['position'] ?? null)) {
                $axle = array_values($anchor['position']);
            }
        }

        $extent = $row['extent_mm'] ?? null;

        if ($axle === null || ! is_array($extent) || ! Moto3DCoordinates::finite($extent['z_max'] ?? null) || ! Moto3DCoordinates::finite($extent['z_min'] ?? null)) {
            return null;
        }

        $followers = [];

        foreach ($rows as $other) {
            if (is_array($other) && ($other['present'] ?? null) === true && is_string($other['part_id'] ?? null) && is_string($other['kind'] ?? null) && (self::FOLLOWER_KINDS[$other['kind']] ?? null) === ($row['kind'] ?? null)) {
                $followers[] = $other['part_id'];
            }
        }

        $point = $completed ? "anchors.axle of {$id}: design parts[{$id}].points.axle with the coordinate the design lacks supplied" : "design parts[{$id}].points.axle";

        return [
            'part_id' => $id,
            'wheel' => ['part_id' => $id, 'axle' => $axle, 'rolling_radius_m' => ((float) $extent['z_max'] - (float) $extent['z_min']) / 2000, 'spin_joint' => 'spin', 'followers' => $followers],
            'joint' => ['id' => 'spin', 'kind' => 'revolute', 'pivot' => $axle, 'axis' => [1, 0, 0], 'min' => null, 'max' => null, 'unit' => 'deg', 'role' => 'wheel_spin'],
            'provenance' => ['path' => 'joints.spin', 'kind' => 'derived', 'basis' => $point.'; axis along the lateral +X; rolling radius = (extent.z_max - extent.z_min) / 2000'],
        ];
    }

    /**
     * The wheels of an answer the draft could give no rig, because the design lacked a coordinate of their axle, whose
     * axle the answer now gives whole: each with the rig code derives for it from the completed anchor.
     *
     * @param  array<string, mixed>  $document  an answer, of any form
     * @param  array<string, mixed>  $fixed  the fixed values of the draft the answer was asked for
     * @return list<array{index: int, part_id: string, wheel: array<string, mixed>, joint: array<string, mixed>, provenance: array{path: string, kind: string, basis: string}}> by the index of the part in the document
     */
    private static function completedWheels(array $document, array $fixed): array
    {
        $parts = $document['parts'] ?? null;
        $vehicle = $fixed['values']['/vehicle'] ?? null;

        if (! is_array($parts) || ! array_is_list($parts) || ! is_array($vehicle)) {
            return [];
        }

        $rigged = array_column(array_filter((array) ($vehicle['wheels'] ?? []), 'is_array'), 'part_id');
        $found = [];

        foreach ($parts as $index => $part) {
            if (! is_array($part) || ($part['present'] ?? null) !== true || ! in_array($part['kind'] ?? null, self::WHEEL_KINDS, true) || in_array($part['part_id'] ?? null, $rigged, true)) {
                continue;
            }

            $rig = self::wheelRig($part, $parts, true);

            if ($rig !== null) {
                $found[] = ['index' => $index] + $rig;
            }
        }

        return $found;
    }

    /**
     * @param  list<mixed>  $wheels  entries of vehicle.wheels
     * @param  array<int, mixed>  $parts  the parts of the document
     * @return list<mixed> the entries in the order of their parts in the document, as the draft writes them; an entry that names no part goes last
     */
    private static function inPartOrder(array $wheels, array $parts): array
    {
        $order = [];

        foreach ($parts as $index => $part) {
            if (is_array($part) && is_string($part['part_id'] ?? null)) {
                $order[$part['part_id']] ??= $index;
            }
        }

        $at = static fn (mixed $wheel): int => is_array($wheel) && is_string($wheel['part_id'] ?? null) ? $order[$wheel['part_id']] ?? PHP_INT_MAX : PHP_INT_MAX;
        $wheels = array_values($wheels);
        usort($wheels, static fn (mixed $a, mixed $b): int => $at($a) <=> $at($b));

        return $wheels;
    }

    /**
     * Writes into an answer the rig only code gives: for every wheel the draft left without one because its design axle
     * lacked a coordinate, and whose axle anchor the answer completed, the vehicle.wheels entry, the spin joint and its
     * provenance (kind derived) by the formula of the draft. Whatever the answer wrote in those three places is replaced:
     * a model never writes them. Everything else of the answer is left as it is, so the check still reads what was answered.
     *
     * @param  array<string, mixed>  $document  the answer, decoded; of any form
     * @param  array<string, mixed>  $fixed  the fixed values of the draft the answer was asked for
     * @return array<string, mixed> the answer with those rigs
     */
    public static function rigged(array $document, array $fixed): array
    {
        $completed = self::completedWheels($document, $fixed);

        if ($completed === [] || ! is_array($document['vehicle'] ?? null) || ! is_array($document['vehicle']['wheels'] ?? null)) {
            return $document;
        }

        $ids = array_column($completed, 'part_id');
        $kept = array_filter($document['vehicle']['wheels'], static fn (mixed $wheel): bool => ! is_array($wheel) || ! in_array($wheel['part_id'] ?? null, $ids, true));
        $document['vehicle']['wheels'] = self::inPartOrder([...array_values($kept), ...array_column($completed, 'wheel')], $document['parts']);

        foreach ($completed as $rig) {
            $part = $document['parts'][$rig['index']];

            if (! is_array($part['joints'] ?? null) || ! is_array($part['provenance'] ?? null)) {
                continue;
            }

            $part['joints'] = self::placed(array_values($part['joints']), $rig['joint'], static fn (mixed $joint): bool => is_array($joint) && ($joint['id'] ?? null) === $rig['joint']['id'], true);
            $part['provenance'] = self::placed(array_values($part['provenance']), $rig['provenance'], static fn (mixed $entry): bool => is_array($entry) && ($entry['path'] ?? null) === $rig['provenance']['path'] && ($entry['kind'] ?? null) === $rig['provenance']['kind'], false);
            $document['parts'][$rig['index']] = $part;
        }

        return $document;
    }

    /**
     * @param  array{values: array<string, mixed>, items: list<array<string, mixed>>}  $fixed  the fixed values of the draft the answer was asked for
     * @param  array<string, mixed>  $document  the answer
     * @return array{values: array<string, mixed>, items: list<array<string, mixed>>} the fixed values with the rig of every wheel whose axle the answer completed (rigged()): vehicle with those wheels in part order, the spin joint and its provenance entry of each. The check holds an answer to them, so a rig a model wrote that differs from the formula is refused
     */
    public static function rigRules(array $fixed, array $document): array
    {
        $completed = self::completedWheels($document, $fixed);

        if ($completed === []) {
            return $fixed;
        }

        $fixed['values']['/vehicle']['wheels'] = self::inPartOrder([...array_values((array) ($fixed['values']['/vehicle']['wheels'] ?? [])), ...array_column($completed, 'wheel')], $document['parts']);

        foreach ($completed as $rig) {
            $fixed['items'][] = ['list' => "/parts/{$rig['index']}/joints", 'key' => 'id', 'value' => $rig['joint'], 'fields' => null];
            $fixed['items'][] = ['list' => "/parts/{$rig['index']}/provenance", 'key' => 'path', 'value' => $rig['provenance'], 'fields' => null];
        }

        return $fixed;
    }

    /**
     * @param  array<string, mixed>  $manifest  a model manifest
     * @return list<string> every part present in the model that is a wheel (WHEEL_KINDS) and that no entry of vehicle.wheels names: a wheel code cannot turn
     */
    public static function unriggedWheels(array $manifest): array
    {
        $rigged = array_column(array_filter((array) ($manifest['vehicle']['wheels'] ?? []), 'is_array'), 'part_id');
        $found = [];

        foreach ((array) ($manifest['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? null) === true && in_array($part['kind'] ?? null, self::WHEEL_KINDS, true) && ! in_array($part['part_id'] ?? null, $rigged, true)) {
                $found[] = (string) $part['part_id'];
            }
        }

        return $found;
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, mixed>  $item
     * @param  \Closure(mixed): bool  $same  whether an item of the list is the one to replace
     * @param  bool  $first  where the item goes when the list has none to replace: first, else last
     * @return list<mixed> the list with the item in the place of the one it replaces
     */
    private static function placed(array $list, array $item, \Closure $same, bool $first): array
    {
        foreach ($list as $index => $existing) {
            if ($same($existing)) {
                $list[$index] = $item;

                return $list;
            }
        }

        return $first ? [$item, ...$list] : [...$list, $item];
    }

    /**
     * @param  array<string, mixed>  $design
     * @return ?array{0: float, 1: float, 2: float} the point of the pivot connection between the steered part and its design parent, else of any pivot connection of the steered part
     */
    private static function steeringPivot(array $design, string $fork, float $anchor): ?array
    {
        $parent = null;

        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['id'] ?? null) === $fork) {
                $parent = $part['parent'] ?? null;
            }
        }

        $candidates = array_values(array_filter((array) ($design['connections'] ?? []), static fn (mixed $row): bool => is_array($row) && ($row['kind'] ?? null) === 'pivot' && in_array($fork, (array) ($row['between'] ?? []), true) && is_array($row['point'] ?? null)));
        usort($candidates, static fn (array $a, array $b): int => (int) ! in_array($parent, (array) $a['between'], true) <=> (int) ! in_array($parent, (array) $b['between'], true));

        foreach ($candidates as $connection) {
            try {
                return Moto3DCoordinates::designToThree((array) $connection['point'], $anchor, 'error', (string) ($connection['id'] ?? 'pivot'));
            } catch (Moto3DMissingCoordinate) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     * @param  \Closure(string): bool  $present
     * @return list<string> the steered part and every present part mounted below it by design parent, in design order. A front wheel the design gives no parent turns with it too: the fork holds its axle
     */
    private static function steered(array $byId, string $fork, \Closure $present): array
    {
        $group = [$fork => true];

        foreach ($byId as $id => $part) {
            if (($part['kind'] ?? null) === 'front_wheel' && ($part['parent'] ?? null) === null && $present((string) $id)) {
                $group[(string) $id] = true;
            }
        }

        $grew = true;

        while ($grew) {
            $grew = false;

            foreach ($byId as $id => $part) {
                $parent = $part['parent'] ?? null;

                if (! isset($group[$id]) && is_string($parent) && isset($group[$parent]) && $present((string) $id)) {
                    $group[(string) $id] = true;
                    $grew = true;
                }
            }
        }

        return array_values(array_filter(array_map('strval', array_keys($byId)), static fn (string $id): bool => isset($group[$id])));
    }

    /** @return ?array<string, float|int> the six numbers of a design extent, null when it gives none of that shape */
    private static function extent(mixed $extent): ?array
    {
        if (! is_array($extent)) {
            return null;
        }

        $kept = [];

        foreach (['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'] as $key) {
            if (! Moto3DCoordinates::finite($extent[$key] ?? null)) {
                return null;
            }

            $kept[$key] = $extent[$key];
        }

        return $kept;
    }

    /** @return ?list<float> the position of an anchor the design gives whole; null when the part has no such anchor or the design lacks one of its coordinates */
    private static function anchorOf(array $row, string $id): ?array
    {
        foreach ($row['anchors'] as $anchor) {
            if ($anchor['id'] === $id) {
                return in_array(null, $anchor['position'], true) ? null : $anchor['position'];
            }
        }

        return null;
    }

    /** @return string the kind of an anchor named by its design point */
    private static function anchorKind(string $name): string
    {
        return match (true) {
            $name === 'axle' => 'axle',
            str_starts_with($name, 'grip') => 'grip',
            str_starts_with($name, 'peg') => 'peg',
            $name === 'seat_point' => 'seat',
            default => 'mount',
        };
    }
}
