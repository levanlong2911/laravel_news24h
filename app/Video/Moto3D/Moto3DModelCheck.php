<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use Closure;

final class Moto3DModelCheck
{
    public const VERSION = 'moto-3d-model-check-v1';

    /** @var string a size of a generator code builds no mesh from */
    public const GENERATOR_SIZE = 'model.generator_size';

    /** @var string a scale with a component of 0 */
    public const TRANSFORM_SCALE = 'model.transform_scale';

    /** @var array<string, array<string, array{0: 'above'|'from'|'whole_from', 1: int}>> by generator type, the least value of each number the builder needs: above it, from it, or a whole number from it */
    public const SIZE_RULES = [
        'tube' => ['radius_m' => ['above', 0], 'radial_segments' => ['whole_from', 3]],
        'lathe' => ['segments' => ['whole_from', 3]],
        'extrude' => ['depth_m' => ['above', 0], 'bevel_m' => ['from', 0]],
        'wheel' => ['rim_radius_m' => ['above', 0], 'tyre_section_m' => ['from', 0], 'width_m' => ['above', 0], 'spokes' => ['whole_from', 0], 'hub_radius_m' => ['above', 0]],
    ];

    /** @var array<string, array{0: 'above'|'from'|'whole_from', 1: int}> the numbers of the disc of a wheel */
    public const DISC_RULES = ['radius_m' => ['above', 0], 'thickness_m' => ['above', 0]];

    /** @var list<string> the kinds of a provenance entry that name an anchor or a joint the draft did not hold */
    public const ADDED_KINDS = ['ai', 'derived'];

    /** @var float the least slack of the extent check, in metres */
    public const EXTENT_SLACK_M = 0.01;

    /** @var float the slack of the extent check as a share of the size of the extent along each axis */
    public const EXTENT_SLACK_SHARE = 0.03;

    /** @var float the largest side of a part extent a box generator may stand for */
    public const BOX_MAX_SIDE_M = 0.35;

    /** @var float how much wider than what a child of an assembly fills the box is that a point is first held to, in metres: past the rounding of its corners */
    private const BODY_SPARE_M = 1e-6;

    /** @var int how many bodies of solid() are kept */
    private const BODIES_KEPT = 512;

    /** @var array<string, array<string, mixed>> the bodies of the last generators asked, by the hash of the generator (solid()) */
    private static array $bodies = [];

    /**
     * @param  array<string, mixed>  $document  the answer, decoded
     * @param  array{fixed: array<string, mixed>, fill: list<array<string, mixed>>, part_ids: list<string>, revise_part_ids?: ?list<string>}  $context  the draft the answer was asked for
     * @return array{version: string, ok: bool, errors: list<string>, problems: list<array{code: string, path: string, message: string}>, parts: array<string, array{bounds_m: ?array{min: list<float>, max: list<float>}}>}
     */
    public static function check(array $document, array $context): array
    {
        return self::checkWithProvenance($document, $context, 'ai');
    }

    public static function procedural(array $document, array $context): array
    {
        return self::checkWithProvenance($document, $context, 'derived');
    }

    private static function checkWithProvenance(array $document, array $context, string $provenanceKind): array
    {
        $schema = Moto3DStructure::schemaProblems($document, Moto3DModelDraft::SCHEMA_FILE, Moto3DModelDraft::SCHEMA_ID);

        if ($schema !== []) {
            return self::result(array_slice([...$schema, ...self::sizesOf($document)], 0, Moto3DStructure::MAX_ERRORS * 2), []);
        }

        $fixed = Moto3DModelDraft::rigRules((array) $context['fixed'], $document);
        $problems = [...Moto3DStructure::fixedProblems($document, $fixed), ...Moto3DStructure::infiniteProblems($document)];
        $parts = array_values((array) $document['parts']);
        $ids = array_map(static fn (array $part): string => (string) $part['part_id'], $parts);

        if ($ids !== array_values(array_map('strval', (array) $context['part_ids']))) {
            $problems[] = Moto3DStructure::problem('model.parts_order', '/parts', 'phải đúng các part của thiết kế đã duyệt, đúng thứ tự ('.implode(', ', (array) $context['part_ids']).').');
        }

        $byId = [];
        $report = [];
        $given = self::given($fixed);

        foreach ($parts as $index => $part) {
            $byId[(string) $part['part_id']] = $part;
            $whole = array_key_exists("/parts/{$index}", (array) ($fixed['values'] ?? []));
            $fill = self::fillOf($context, (string) $part['part_id']);
            if ($whole && $fill !== null) {
                $fill['fields'] = [];
            }
            [$partProblems, $bounds] = self::part($part, "/parts/{$index}", $fill, $whole ? null : $given[$index] ?? ['anchors' => [], 'joints' => []], $provenanceKind);
            $problems = [...$problems, ...$partProblems];
            $report[(string) $part['part_id']] = ['bounds_m' => $bounds];
        }

        $problems = [...$problems, ...self::parents($parts, $byId), ...self::vehicle((array) $document['vehicle'], $byId)];

        return self::result(array_slice($problems, 0, Moto3DStructure::MAX_ERRORS * 2), $report);
    }

    /**
     * @param  array<string, mixed>  $manifest  a model manifest, as stored or as about to be built
     * @return list<array{code: string, path: string, message: string}> what stops the model from being built for a preview or an export: the released schema, numbers that are not finite, a part or an id written twice, a part present without a generator or absent with one, a size code builds no mesh from, a scale of 0, a joint code cannot move, loft sections of different sizes, a wheel or a steering group that names nothing; empty when it may be built
     */
    public static function problems(array $manifest): array
    {
        $schema = Moto3DStructure::schemaProblems($manifest, Moto3DModelDraft::SCHEMA_FILE, Moto3DModelDraft::SCHEMA_ID);

        if ($schema !== []) {
            return array_slice([...$schema, ...self::sizesOf($manifest)], 0, Moto3DStructure::MAX_ERRORS * 2);
        }

        $problems = Moto3DStructure::infiniteProblems($manifest);
        $byId = [];

        foreach (array_values((array) $manifest['parts']) as $index => $part) {
            if (isset($byId[(string) $part['part_id']])) {
                $problems[] = Moto3DStructure::problem('model.part_duplicate', "/parts/{$index}/part_id", "part {$part['part_id']} có hai lần trong mô hình.");
            }

            $byId[(string) $part['part_id']] = $part;
            $problems = [...$problems, ...self::part($part, "/parts/{$index}", null)[0]];
        }

        return array_slice([...$problems, ...self::parents(array_values((array) $manifest['parts']), $byId), ...self::vehicle((array) $manifest['vehicle'], $byId)], 0, Moto3DStructure::MAX_ERRORS * 2);
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     * @param  array<string, array<string, mixed>>  $byId
     * @return list<array{code: string, path: string, message: string}> every design_parent that names no part of the model, or the part itself
     */
    private static function parents(array $parts, array $byId): array
    {
        $problems = [];

        foreach ($parts as $index => $part) {
            $parent = $part['design_parent'];

            if ($parent !== null && (! isset($byId[$parent]) || $parent === $part['part_id'])) {
                $problems[] = Moto3DStructure::problem('ref.part_unknown', "/parts/{$index}/design_parent", "part {$part['part_id']} khai gắn trên {$parent}, không phải một part khác của mô hình.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $part
     * @param  ?array<string, mixed>  $fill  what the draft left to fill in the part, null for an absent part and for a model checked without its draft
     * @param  ?array{anchors: list<string>, joints: list<string>}  $given  the anchors and joints the draft held for the part, by id; null for a model checked without its draft and for a part the draft fixes whole
     * @return array{0: list<array{code: string, path: string, message: string}>, 1: ?array{min: list<float>, max: list<float>}}
     */
    private static function part(array $part, string $at, ?array $fill, ?array $given = null, string $provenanceKind = 'ai'): array
    {
        $problems = [];
        $id = (string) $part['part_id'];

        foreach (['anchors' => 'id', 'joints' => 'id', 'variants' => 'state_id'] as $list => $key) {
            $values = array_column((array) $part[$list], $key);

            if (count($values) !== count(array_unique($values))) {
                $problems[] = Moto3DStructure::problem('model.id_duplicate', "{$at}/{$list}", "{$key} trùng nhau trong part {$id}.");
            }
        }

        if ($part['present'] !== true) {
            if ($part['generator'] !== null || $part['variants'] !== []) {
                $problems[] = Moto3DStructure::problem('model.absent_part', $at, "part {$id} vắng mặt phải có generator null và không có biến thể.");
            }

            return [$problems, null];
        }

        if ($part['generator'] === null) {
            $problems[] = Moto3DStructure::problem('model.generator_missing', "{$at}/generator", "part {$id} có mặt nhưng chưa có generator.");
        }

        $problems = [...$problems, ...self::scaleProblems($part['transform'], "{$at}/transform")];

        foreach ((array) $part['joints'] as $joint) {
            $problems = [...$problems, ...self::joint($joint, "{$at}/joints/{$joint['id']}")];
        }

        foreach ((array) ($fill['points'] ?? []) as $point) {
            $problems = [...$problems, ...self::point($part, $point, $at)];
        }

        foreach ($given === null ? [] : ['anchors' => 'điểm neo', 'joints' => 'khớp'] as $list => $label) {
            foreach ((array) $part[$list] as $item) {
                $path = $list.'.'.$item['id'];
                $named = array_filter((array) $part['provenance'], static fn (array $entry): bool => in_array($entry['kind'], self::ADDED_KINDS, true) && ($entry['path'] === $path || str_starts_with((string) $entry['path'], $path.'.')));

                if (! in_array($item['id'], $given[$list] ?? [], true) && $named === []) {
                    $problems[] = Moto3DStructure::problem('model.provenance_missing', "{$at}/{$list}/{$item['id']}", "{$label} {$item['id']} của part {$id} không có trong bản nháp nên cần một mục provenance path {$path}, kind ai (kèm cơ sở) hoặc derived.");
                }
            }
        }

        foreach ((array) ($fill['fields'] ?? []) as $field) {
            if (str_starts_with((string) $field, 'variants.') && ! in_array(substr((string) $field, 9), array_column((array) $part['variants'], 'state_id'), true)) {
                $problems[] = Moto3DStructure::problem('model.variant_missing', "{$at}/variants", 'thiếu biến thể '.substr((string) $field, 9)." của part {$id}.");
            }

            $proposed = array_filter((array) $part['provenance'], static fn (array $entry): bool => $entry['kind'] === $provenanceKind && ($entry['path'] === $field || str_starts_with((string) $entry['path'], $field.'.')));

            if ($proposed === []) {
                $problems[] = Moto3DStructure::problem('model.provenance_missing', "{$at}/provenance", "thiếu mục kind {$provenanceKind} cho {$field} của part {$id} (cơ sở của giá trị đề xuất).");
            }
        }

        $kinds = array_map(static fn (array $entry): string => $entry['path'].'|'.$entry['kind'], array_values(array_filter((array) $part['provenance'], static fn (array $entry): bool => $entry['kind'] !== 'ai')));

        if (count($kinds) !== count(array_unique($kinds))) {
            $problems[] = Moto3DStructure::problem('model.provenance_duplicate', "{$at}/provenance", "mục source/derived trùng nhau trong part {$id}.");
        }

        $generators = [['generator' => $part['generator'], 'path' => "{$at}/generator"]];

        foreach ((array) $part['variants'] as $variant) {
            $generators[] = ['generator' => $variant['generator'], 'path' => "{$at}/variants/{$variant['state_id']}/generator"];
        }

        foreach ($generators as $entry) {
            if (is_array($entry['generator'])) {
                $problems = [...$problems, ...self::generatorProblems($entry['generator'], $entry['path'])];
            }
        }

        $bounds = is_array($part['generator']) ? self::bounds($part['generator']) : null;
        $limit = $fill['bounds_m'] ?? null;

        if (is_array($part['generator']) && $part['generator']['type'] === 'box' && is_array($limit)) {
            $largest = max(array_map(static fn (float|int $max, float|int $min): float => (float) $max - (float) $min, $limit['max'], $limit['min']));

            if ($largest > self::BOX_MAX_SIDE_M) {
                $problems[] = Moto3DStructure::problem('model.box_too_large', "{$at}/generator", 'box chỉ dùng cho part nhỏ (cạnh extent lớn nhất ≤ '.self::BOX_MAX_SIDE_M." m); part {$id} dài ".round($largest, 3).' m.');
            }
        }

        if ($bounds !== null && is_array($limit)) {
            foreach ([0 => 'X', 1 => 'Y', 2 => 'Z'] as $axis => $name) {
                $size = (float) $limit['max'][$axis] - (float) $limit['min'][$axis];
                $slack = max(self::EXTENT_SLACK_M, self::EXTENT_SLACK_SHARE * $size);

                if ($bounds['min'][$axis] < (float) $limit['min'][$axis] - $slack || $bounds['max'][$axis] > (float) $limit['max'][$axis] + $slack) {
                    $problems[] = Moto3DStructure::problem('model.extent_exceeded', "{$at}/generator", "hình của part {$id} theo trục {$name} là [".round($bounds['min'][$axis], 4).', '.round($bounds['max'][$axis], 4).'] m, vượt extent của thiết kế ['.round((float) $limit['min'][$axis], 4).', '.round((float) $limit['max'][$axis], 4).'] m (cấu hình mặc định).');
                }
            }
        }

        return [$problems, $bounds];
    }

    /**
     * @param  array<string, mixed>  $joint
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function joint(array $joint, string $at): array
    {
        $problems = [];

        if (self::length((array) $joint['axis']) < 1e-9) {
            $problems[] = Moto3DStructure::problem('model.joint_axis', "{$at}/axis", 'trục khớp có độ dài 0.');
        }

        if (($joint['min'] === null || $joint['max'] === null) && $joint['role'] !== 'wheel_spin') {
            $problems[] = Moto3DStructure::problem('model.joint_range', $at, 'chỉ khớp wheel_spin được bỏ min/max.');
        }

        if ($joint['min'] !== null && $joint['max'] !== null && (float) $joint['min'] > (float) $joint['max']) {
            $problems[] = Moto3DStructure::problem('model.joint_range', $at, 'min lớn hơn max.');
        }

        if (($joint['kind'] === 'revolute') !== ($joint['unit'] === 'deg')) {
            $problems[] = Moto3DStructure::problem('model.joint_unit', "{$at}/unit", 'khớp revolute dùng deg, khớp prismatic dùng m.');
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $vehicle
     * @param  array<string, array<string, mixed>>  $byId
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function vehicle(array $vehicle, array $byId): array
    {
        $problems = [];
        $joints = static fn (string $part): array => array_column((array) ($byId[$part]['joints'] ?? []), 'id');

        foreach ((array) $vehicle['wheels'] as $index => $wheel) {
            $part = (string) $wheel['part_id'];

            if (($byId[$part]['present'] ?? false) !== true) {
                $problems[] = Moto3DStructure::problem('model.wheel_ref', "/vehicle/wheels/{$index}", "bánh {$part} không có mặt trong mô hình.");
            } elseif (! in_array($wheel['spin_joint'], $joints($part), true)) {
                $problems[] = Moto3DStructure::problem('model.wheel_ref', "/vehicle/wheels/{$index}/spin_joint", "part {$part} không có khớp {$wheel['spin_joint']}.");
            }

            foreach ((array) ($wheel['followers'] ?? []) as $follower) {
                if (($byId[$follower]['present'] ?? false) !== true) {
                    $problems[] = Moto3DStructure::problem('model.wheel_ref', "/vehicle/wheels/{$index}/followers", "part {$follower} không có mặt trong mô hình.");
                }
            }
        }

        $steering = $vehicle['steering'];

        if (is_array($steering)) {
            foreach ((array) $steering['part_ids'] as $part) {
                if (($byId[$part]['present'] ?? false) !== true) {
                    $problems[] = Moto3DStructure::problem('model.steering_ref', '/vehicle/steering/part_ids', "part {$part} không có mặt trong mô hình.");
                }
            }

            [$part, $joint] = explode('.', (string) $steering['joint'], 2);

            if (! in_array($joint, $joints($part), true)) {
                $problems[] = Moto3DStructure::problem('model.steering_ref', '/vehicle/steering/joint', "không có khớp {$steering['joint']}.");
            }

            if (self::length((array) $steering['axis_dir']) < 1e-9) {
                $problems[] = Moto3DStructure::problem('model.joint_axis', '/vehicle/steering/axis_dir', 'trục lái có độ dài 0.');
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $generator  a generator the schema accepts in form
     * @return list<array{code: string, path: string, message: string}> what code cannot build from the generator, in it or in a child of an assembly: a size it builds no mesh from, a scale of 0, loft sections of different sizes
     */
    public static function generatorProblems(array $generator, string $at): array
    {
        $params = (array) $generator['params'];
        $problems = self::sizeProblems($generator, $at, false);

        if ($generator['type'] === 'loft') {
            $counts = array_unique(array_map(static fn (array $section): int => count((array) $section['points']), (array) $params['sections']));

            if (count($counts) > 1) {
                $problems[] = Moto3DStructure::problem('model.loft_sections', $at, 'các mặt cắt loft phải cùng số điểm.');
            }
        }

        if ($generator['type'] === 'assembly') {
            foreach ((array) $params['children'] as $index => $child) {
                $problems = [...$problems, ...self::generatorProblems((array) $child['generator'], "{$at}/children/{$index}"), ...self::scaleProblems($child['transform'] ?? null, "{$at}/children/{$index}/transform")];
            }
        }

        return $problems;
    }

    /**
     * @param  mixed  $generator
     * @param  bool  $deep  whether the children of an assembly are read as well, with their scale
     * @return list<array{code: string, path: string, message: string}> every number of the generator below what the builder needs (SIZE_RULES, each side of a box above 0, each radius of a lathe profile from 0, DISC_RULES), by the path of the number
     */
    public static function sizeProblems(mixed $generator, string $at, bool $deep = true): array
    {
        $type = is_array($generator) ? $generator['type'] ?? null : null;
        $params = is_array($generator) && is_array($generator['params'] ?? null) ? $generator['params'] : null;

        if (! is_string($type) || $params === null) {
            return [];
        }

        $problems = [];
        $base = "{$at}/params";

        foreach ($type === 'box' && is_array($params['size'] ?? null) ? $params['size'] : [] as $index => $side) {
            $problems = [...$problems, ...self::sized($side, ['above', 0], "{$base}/size/{$index}", "cạnh {$index} của box")];
        }

        foreach ($type === 'lathe' && is_array($params['profile'] ?? null) ? $params['profile'] : [] as $index => $point) {
            $problems = [...$problems, ...self::sized(is_array($point) ? $point[0] ?? null : null, ['from', 0], "{$base}/profile/{$index}/0", "bán kính điểm {$index} của profile lathe")];
        }

        foreach (self::SIZE_RULES[$type] ?? [] as $name => $rule) {
            $problems = [...$problems, ...self::sized($params[$name] ?? null, $rule, "{$base}/{$name}", "{$name} của {$type}")];
        }

        foreach ($type === 'wheel' && is_array($params['disc'] ?? null) ? self::DISC_RULES : [] as $name => $rule) {
            $problems = [...$problems, ...self::sized($params['disc'][$name] ?? null, $rule, "{$base}/disc/{$name}", "disc.{$name} của wheel")];
        }

        foreach ($deep && $type === 'assembly' && is_array($params['children'] ?? null) ? $params['children'] : [] as $index => $child) {
            if (is_array($child)) {
                $problems = [...$problems, ...self::sizeProblems($child['generator'] ?? null, "{$at}/children/{$index}"), ...self::scaleProblems($child['transform'] ?? null, "{$at}/children/{$index}/transform")];
            }
        }

        return $problems;
    }

    /**
     * @param  mixed  $transform  {position, rotation_deg, scale}
     * @return list<array{code: string, path: string, message: string}> every component of the scale that is 0: the mesh would lose a dimension
     */
    public static function scaleProblems(mixed $transform, string $at): array
    {
        $problems = [];

        foreach (is_array($transform) && is_array($transform['scale'] ?? null) ? $transform['scale'] : [] as $index => $factor) {
            if (Moto3DCoordinates::finite($factor) && (float) $factor === 0.0) {
                $problems[] = Moto3DStructure::problem(self::TRANSFORM_SCALE, "{$at}/scale/{$index}", 'scale không được bằng 0 — hình mất một chiều.');
            }
        }

        return $problems;
    }

    /**
     * @param  array{0: 'above'|'from'|'whole_from', 1: int}  $rule
     * @param  string  $label  what the number is, for the message
     * @return list<array{code: string, path: string, message: string}> the number against its least value; a value that is no finite number is left to the schema
     */
    private static function sized(mixed $value, array $rule, string $path, string $label): array
    {
        if (! Moto3DCoordinates::finite($value)) {
            return [];
        }

        [$kind, $least] = $rule;
        $fits = match ($kind) {
            'above' => $value > $least,
            'from' => $value >= $least,
            default => is_int($value) || floor((float) $value) === (float) $value ? $value >= $least : false,
        };

        if ($fits) {
            return [];
        }

        $wanted = match ($kind) {
            'above' => "phải lớn hơn {$least}",
            'from' => "không được nhỏ hơn {$least}",
            default => "phải là số nguyên từ {$least} trở lên",
        };

        return [Moto3DStructure::problem(self::GENERATOR_SIZE, $path, "{$label} {$wanted}, nhận ".json_encode($value).' — không dựng được hình.')];
    }

    /**
     * @param  array<string, mixed>  $document  a model of any form
     * @return list<array{code: string, path: string, message: string}> sizeProblems() and scaleProblems() of every generator and transform of the document, for one the schema refuses
     */
    private static function sizesOf(array $document): array
    {
        $problems = [];

        foreach (is_array($document['parts'] ?? null) ? array_values($document['parts']) : [] as $index => $part) {
            if (! is_array($part)) {
                continue;
            }

            $at = "/parts/{$index}";
            $problems = [...$problems, ...self::scaleProblems($part['transform'] ?? null, "{$at}/transform"), ...self::sizeProblems($part['generator'] ?? null, "{$at}/generator")];

            foreach (is_array($part['variants'] ?? null) ? $part['variants'] : [] as $variant) {
                if (is_array($variant) && is_string($variant['state_id'] ?? null)) {
                    $problems = [...$problems, ...self::sizeProblems($variant['generator'] ?? null, "{$at}/variants/{$variant['state_id']}/generator")];
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array{values?: array<string, mixed>, items?: list<array{list: string, key: string, value: array<string, mixed>}>}  $fixed  the fixed values of the draft
     * @return array<int, array{anchors: list<string>, joints: list<string>}> by the index of its part, the ids of the anchors and the joints the draft held
     */
    private static function given(array $fixed): array
    {
        $given = [];

        foreach ((array) ($fixed['items'] ?? []) as $rule) {
            if (preg_match('#^/parts/(\d+)/(anchors|joints)$#', (string) ($rule['list'] ?? ''), $match) === 1) {
                $given[(int) $match[1]] ??= ['anchors' => [], 'joints' => []];
                $given[(int) $match[1]][$match[2]][] = (string) ($rule['value'][$rule['key']] ?? '');
            }
        }

        return $given;
    }

    /**
     * @param  array<string, mixed>  $part
     * @param  array{anchor: string, missing_axes: list<string>, position: list<?float>}  $point  a design point that lacks a coordinate, as the draft listed it in fill
     * @return list<array{code: string, path: string, message: string}> the anchor of the point left out, or a coordinate the design gives no longer the one the draft converted
     */
    private static function point(array $part, array $point, string $at): array
    {
        $name = (string) $point['anchor'];
        $missing = implode(', ', (array) $point['missing_axes']);

        foreach ((array) $part['anchors'] as $anchor) {
            if ($anchor['id'] !== $name) {
                continue;
            }

            $problems = [];

            foreach ((array) $point['position'] as $index => $known) {
                if ($known !== null && ! Moto3DStructure::same($known, $anchor['position'][$index] ?? null)) {
                    $problems[] = Moto3DStructure::problem('source.changed', "{$at}/anchors/{$name}/position/{$index}", "toạ độ thiết kế cho của điểm {$name} đã đổi — chỉ điền trục thiết kế thiếu ({$missing}); phải giữ nguyên ".json_encode($known).'.');
                }
            }

            return $problems;
        }

        return [Moto3DStructure::problem('source.changed', "{$at}/anchors/{$name}", "điểm {$name} của thiết kế đã bị bỏ — phải giữ toạ độ thiết kế cho và điền trục còn thiếu ({$missing}).")];
    }

    /**
     * @param  array<string, mixed>  $generator
     * @return ?array{min: list<float>, max: list<float>} the box that holds the geometry of a generator in the frame of its part
     */
    public static function bounds(array $generator): ?array
    {
        $p = (array) $generator['params'];

        return match ($generator['type']) {
            'box' => self::box(array_map(static fn (float|int $v): float => -(float) $v / 2, $p['size']), array_map(static fn (float|int $v): float => (float) $v / 2, $p['size'])),
            'tube' => self::grown(self::points((array) $p['path']), (float) $p['radius_m']),
            'lathe' => self::lathe((array) $p['profile'], (string) $p['axis']),
            'extrude' => self::extrude($p),
            'loft' => self::loft($p),
            'wheel' => self::wheel($p),
            'assembly' => self::assembly((array) $p['children']),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $generator  a generator of a part, in the frame of its part
     * @param  list<float>  $point  a point in that frame
     * @return ?bool whether the point lies inside the solid the generator builds: exact for a box and a loft (its ring at the station of the point interpolated between the two sections around it, as generators.js loftGeometry() builds its sides) and for an assembly of them through the transform of each child; null for any other generator, whose surface is not known here
     */
    public static function inside(array $generator, array $point): ?bool
    {
        $p = (array) ($generator['params'] ?? []);

        return match ($generator['type'] ?? null) {
            'box', 'loft' => self::occupies($generator, $point),
            'assembly' => self::insideAssembly((array) ($p['children'] ?? []), $point),
            default => null,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @param  list<float>  $point
     * @return ?bool true when the point is inside a child; false when it is inside none and the surface of one at least is known; null when none is
     */
    private static function insideAssembly(array $children, array $point): ?bool
    {
        $known = false;

        foreach ($children as $child) {
            $inside = self::inside((array) ($child['generator'] ?? []), self::childPoint($child, $point));

            if ($inside === true) {
                return true;
            }

            $known = $known || $inside === false;
        }

        return $known ? false : null;
    }

    /**
     * @param  array<string, mixed>  $child  a child of an assembly
     * @param  list<float>  $point  a point in the frame of the assembly
     * @return list<float> the point in the frame of the generator of the child
     */
    private static function childPoint(array $child, array $point): array
    {
        $transform = (array) ($child['transform'] ?? []);
        $offset = array_map(static fn (float|int $value, float|int $by): float => (float) $value - (float) $by, $point, (array) ($transform['position'] ?? [0, 0, 0]));
        $turned = self::unrotateXyz($offset, (array) ($transform['rotation_deg'] ?? [0, 0, 0]));

        return array_map(static fn (float $value, float|int $scale): float => abs((float) $scale) < 1e-12 ? INF : $value / (float) $scale, $turned, (array) ($transform['scale'] ?? [1, 1, 1]));
    }

    /**
     * @param  array<string, mixed>  $generator  a generator of a part, in the frame of its part
     * @param  list<float>  $point  a point in that frame
     * @return bool whether the point lies in the body of the part: inside() where the surface is exact, and for the other generators the body they fill, close enough to tell whether two parts run through each other: a tube by the straight lines between the points of its path, a lathe by its profile closed on the axis, a wheel by its tyre, its rim and its hub (the spokes left out), an extrusion by its shape between its two faces (the bevel and the holes left out)
     */
    public static function occupies(array $generator, array $point): bool
    {
        return self::fills(self::body($generator), (float) $point[0], (float) $point[1], (float) $point[2]);
    }

    /**
     * @param  array<string, mixed>  $generator  a generator of a part, in the frame of its part
     * @return Closure(list<float>): bool occupies() of that generator for many points: what does not depend on the point is worked out once, and kept for the process
     */
    public static function solid(array $generator): Closure
    {
        $key = hash('xxh128', serialize($generator));

        if (! isset(self::$bodies[$key])) {
            self::$bodies = array_slice(self::$bodies, 1 - self::BODIES_KEPT, null, true) + [$key => self::body($generator)];
        }

        $body = self::$bodies[$key];

        return static fn (array $point): bool => self::fills($body, (float) $point[0], (float) $point[1], (float) $point[2]);
    }

    /**
     * @param  array<string, mixed>  $generator
     * @return array<string, mixed> the body of a generator as fills() reads it: the sections of a loft in the order of their stations, and the children of an assembly with their turn worked out and the box each can fill
     */
    private static function body(array $generator): array
    {
        $p = (array) ($generator['params'] ?? []);
        $type = $generator['type'] ?? null;

        return ['type' => $type] + match ($type) {
            'box' => ['half' => [(float) $p['size'][0] / 2, (float) $p['size'][1] / 2, (float) $p['size'][2] / 2]],
            'tube' => ['path' => array_values((array) $p['path']), 'radius' => (float) $p['radius_m'], 'closed' => (bool) ($p['closed'] ?? false)],
            'lathe' => ['ring' => self::ring((array) $p['profile']), 'axes' => self::axes((string) ($p['axis'] ?? 'y'), 1)],
            'wheel' => ['params' => $p],
            'extrude' => ['ring' => self::ring((array) $p['shape']), 'half' => (float) $p['depth_m'] / 2, 'axes' => self::axes(['yz' => 'x', 'xz' => 'y'][(string) ($p['plane'] ?? 'xy')] ?? 'z', 2)],
            'loft' => ['spans' => self::loftSpans($p), 'axes' => self::axes((string) ($p['axis'] ?? 'z'), 2)],
            'assembly' => ['children' => self::childBodies((array) ($p['children'] ?? []))],
            default => [],
        };
    }

    /**
     * @param  int  $otherwise  the axis of a name that is none
     * @return array{0: int, 1: int, 2: int} the index of the axis, then those of the two others in the order x, y, z
     */
    private static function axes(string $name, int $otherwise): array
    {
        $axis = ['x' => 0, 'y' => 1, 'z' => 2][$name] ?? $otherwise;

        return [$axis, ...array_values(array_diff([0, 1, 2], [$axis]))];
    }

    /**
     * @param  array<string, mixed>  $p  the params of a loft
     * @return list<array{from: float, to: float, ring: ?list<array{0: float, 1: float, 2: float, 3: float}>}> the lengths between two sections, by station: every point of the ring at the first and how far it moves to the second; no ring where the two have not the same points
     */
    private static function loftSpans(array $p): array
    {
        $sections = array_values(array_filter((array) ($p['sections'] ?? []), 'is_array'));
        usort($sections, static fn (array $a, array $b): int => (float) $a['at'] <=> (float) $b['at']);
        $spans = [];

        for ($k = 0; $k + 1 < count($sections); $k++) {
            [$from, $to] = [(float) $sections[$k]['at'], (float) $sections[$k + 1]['at']];

            if ($to - $from < 1e-12) {
                continue;
            }

            [$a, $b] = [self::ring((array) $sections[$k]['points']), self::ring((array) $sections[$k + 1]['points'])];
            $spans[] = ['from' => $from, 'to' => $to, 'ring' => count($a) !== count($b) || count($a) < 3
                ? null
                : array_map(static fn (array $u, array $v): array => [(float) $u[0], (float) $u[1], (float) $v[0] - (float) $u[0], (float) $v[1] - (float) $u[1]], $a, $b)];
        }

        return $spans;
    }

    /**
     * @param  list<array<string, mixed>>  $children  the children of an assembly
     * @return list<array{body: array<string, mixed>, min: list<float>, max: list<float>, at: list<float>, turn: list<array{sin: float, cos: float}>, scale: list<float>}> those that fill anything: the body of each, the box it can fill in the frame of the assembly (BODY_SPARE_M wider), and its transform as childPoint() undoes it
     */
    private static function childBodies(array $children): array
    {
        $bodies = [];

        foreach ($children as $child) {
            $body = self::body((array) ($child['generator'] ?? []));
            $reach = self::reach($body);

            if ($reach === null) {
                continue;
            }

            $transform = (array) ($child['transform'] ?? []);
            $box = self::grown(self::points(array_map(static fn (array $corner): array => self::placed($corner, $transform), self::corners($reach))), self::BODY_SPARE_M);
            $bodies[] = [
                'body' => $body,
                'min' => $box['min'],
                'max' => $box['max'],
                'at' => array_map('floatval', (array) ($transform['position'] ?? [0, 0, 0])),
                'turn' => array_map(static fn (float|int $degrees): array => Moto3DCoordinates::sinCosDeg(-(float) $degrees), (array) ($transform['rotation_deg'] ?? [0, 0, 0])),
                'scale' => array_map('floatval', (array) ($transform['scale'] ?? [1, 1, 1])),
            ];
        }

        return $bodies;
    }

    /**
     * @param  array<string, mixed>  $body  body()
     * @return ?array{min: list<float>, max: list<float>} a box outside which fills() finds nothing of the body; null when it fills nothing
     */
    private static function reach(array $body): ?array
    {
        if ($body['type'] === 'box') {
            return self::box(array_map(static fn (float $half): float => -abs($half), $body['half']), array_map('abs', $body['half']));
        }

        if ($body['type'] === 'tube') {
            return self::grown(self::points($body['path']), abs($body['radius']));
        }

        if ($body['type'] === 'wheel') {
            $rim = (float) $body['params']['rim_radius_m'];
            $radius = max((float) $body['params']['hub_radius_m'], $rim, $rim + (float) ($body['params']['tyre_section_m'] ?? 0));
            $half = (float) $body['params']['width_m'] / 2;

            return self::box([-$half, -$radius, -$radius], [$half, $radius, $radius]);
        }

        if ($body['type'] === 'assembly') {
            return self::points([...array_column($body['children'], 'min'), ...array_column($body['children'], 'max')]);
        }

        $points = match ($body['type']) {
            'lathe' => array_merge(...array_map(static fn (array $point): array => [[(float) $point[1], -abs((float) $point[0]), -abs((float) $point[0])], [(float) $point[1], abs((float) $point[0]), abs((float) $point[0])]], $body['ring'])),
            'extrude' => array_merge(...array_map(static fn (array $point): array => [[-$body['half'], (float) $point[0], (float) $point[1]], [$body['half'], (float) $point[0], (float) $point[1]]], $body['ring'])),
            'loft' => array_merge(...array_map(static fn (array $span): array => array_merge(...array_map(static fn (array $point): array => [[$span['from'], $point[0], $point[1]], [$span['to'], $point[0] + $point[2], $point[1] + $point[3]]], $span['ring'] ?? [])), $body['spans'])),
            default => [],
        };
        $box = self::points($points);

        if ($box === null) {
            return null;
        }

        $order = array_flip($body['axes']);

        return ['min' => [$box['min'][$order[0]], $box['min'][$order[1]], $box['min'][$order[2]]], 'max' => [$box['max'][$order[0]], $box['max'][$order[1]], $box['max'][$order[2]]]];
    }

    /**
     * @param  array<string, mixed>  $body  body()
     * @return bool whether the point lies in the body, as occupies() tells
     */
    private static function fills(array $body, float $x, float $y, float $z): bool
    {
        switch ($body['type']) {
            case 'assembly':
                foreach ($body['children'] as $child) {
                    [$min, $max] = [$child['min'], $child['max']];

                    if ($x < $min[0] || $x > $max[0] || $y < $min[1] || $y > $max[1] || $z < $min[2] || $z > $max[2]) {
                        continue;
                    }

                    [$rx, $ry, $rz] = $child['turn'];
                    [$px, $py, $pz] = [$x - $child['at'][0], $y - $child['at'][1], $z - $child['at'][2]];
                    [$py, $pz] = [$py * $rx['cos'] - $pz * $rx['sin'], $py * $rx['sin'] + $pz * $rx['cos']];
                    [$px, $pz] = [$px * $ry['cos'] + $pz * $ry['sin'], -$px * $ry['sin'] + $pz * $ry['cos']];
                    [$px, $py] = [$px * $rz['cos'] - $py * $rz['sin'], $px * $rz['sin'] + $py * $rz['cos']];
                    [$sx, $sy, $sz] = $child['scale'];

                    if (self::fills($child['body'], abs($sx) < 1e-12 ? INF : $px / $sx, abs($sy) < 1e-12 ? INF : $py / $sy, abs($sz) < 1e-12 ? INF : $pz / $sz)) {
                        return true;
                    }
                }

                return false;

            case 'loft':
                $point = [$x, $y, $z];
                [$at, $u, $v] = [$point[$body['axes'][0]], $point[$body['axes'][1]], $point[$body['axes'][2]]];

                foreach ($body['spans'] as $span) {
                    if ($at < $span['from'] - 1e-12 || $at > $span['to'] + 1e-12) {
                        continue;
                    }

                    if ($span['ring'] === null) {
                        return false;
                    }

                    $share = ($at - $span['from']) / ($span['to'] - $span['from']);
                    $inside = false;
                    $last = $span['ring'][count($span['ring']) - 1];
                    [$uj, $vj] = [$last[0] + $last[2] * $share, $last[1] + $last[3] * $share];

                    foreach ($span['ring'] as [$u0, $v0, $du, $dv]) {
                        [$ui, $vi] = [$u0 + $du * $share, $v0 + $dv * $share];

                        if (($vi > $v) !== ($vj > $v) && $u < ($uj - $ui) * ($v - $vi) / ($vj - $vi) + $ui) {
                            $inside = ! $inside;
                        }

                        [$uj, $vj] = [$ui, $vi];
                    }

                    return $inside;
                }

                return false;

            case 'box':
                return abs($x) <= $body['half'][0] && abs($y) <= $body['half'][1] && abs($z) <= $body['half'][2];

            case 'tube':
                return self::alongTube($body['path'], $body['radius'], $body['closed'], [$x, $y, $z]);

            case 'wheel':
                return self::insideWheel($body['params'], abs($x), hypot($y, $z));

            case 'lathe':
                $point = [$x, $y, $z];

                return self::inPolygon($body['ring'], hypot($point[$body['axes'][1]], $point[$body['axes'][2]]), $point[$body['axes'][0]]);

            case 'extrude':
                $point = [$x, $y, $z];

                return abs($point[$body['axes'][0]]) <= $body['half'] && self::inPolygon($body['ring'], $point[$body['axes'][1]], $point[$body['axes'][2]]);

            default:
                return false;
        }
    }

    /**
     * @param  array<string, mixed>  $generator  a generator of a part
     * @param  list<float>  $point  a point in its frame
     * @param  list<float>  $scale  the scale of the part
     * @return ?array{from: list<float>, to: list<float>, radius: float} the straight length of round bar the point lies in (a tube between two points of its path), in the scaled frame of the part; null when the point lies in none
     */
    public static function barAt(array $generator, array $point, array $scale = [1.0, 1.0, 1.0]): ?array
    {
        $p = (array) ($generator['params'] ?? []);
        $at = array_map(static fn (float|int $value, float|int $by): float => abs((float) $by) < 1e-12 ? INF : (float) $value / (float) $by, $point, $scale);

        if (($generator['type'] ?? null) === 'assembly') {
            foreach ((array) ($p['children'] ?? []) as $child) {
                $transform = (array) ($child['transform'] ?? []);
                $size = array_map('floatval', (array) ($transform['scale'] ?? [1, 1, 1]));
                $bar = self::barAt((array) ($child['generator'] ?? []), array_map(static fn (float $value, float $by): float => $value * $by, self::childPoint($child, $at), $size), $size);

                if ($bar !== null) {
                    $place = static fn (array $local): array => array_map(static fn (float $value, float|int $by, float|int $factor): float => ($value + (float) $by) * (float) $factor, self::rotateXyz($local, (array) ($transform['rotation_deg'] ?? [0, 0, 0])), (array) ($transform['position'] ?? [0, 0, 0]), $scale);

                    return ['from' => $place($bar['from']), 'to' => $place($bar['to']), 'radius' => $bar['radius'] * max(array_map('abs', $scale))];
                }
            }

            return null;
        }

        if (($generator['type'] ?? null) !== 'tube') {
            return null;
        }

        $path = array_values((array) $p['path']);
        $count = count($path);
        $radius = (float) $p['radius_m'];

        for ($k = 0; $k + (($p['closed'] ?? false) ? 0 : 1) < $count; $k++) {
            $ends = [array_map('floatval', $path[$k]), array_map('floatval', $path[($k + 1) % $count])];

            if (self::alongTube($ends, $radius, false, $at)) {
                return ['from' => array_map(static fn (float $a, float|int $s): float => $a * $s, $ends[0], $scale), 'to' => array_map(static fn (float $a, float|int $s): float => $a * $s, $ends[1], $scale), 'radius' => $radius * max(array_map('abs', $scale))];
            }
        }

        return null;
    }

    /**
     * @param  list<list<float|int>>  $path
     * @param  list<float>  $point
     */
    private static function alongTube(array $path, float $radius, bool $closed, array $point): bool
    {
        $path = array_values($path);
        $count = count($path);

        for ($k = 0; $k + ($closed ? 0 : 1) < $count; $k++) {
            [$ax, $ay, $az] = $path[$k];
            [$bx, $by, $bz] = $path[($k + 1) % $count];
            $length = ($bx - $ax) ** 2 + ($by - $ay) ** 2 + ($bz - $az) ** 2;
            $share = $length < 1e-18 ? 0.0 : max(0.0, min(1.0, (($point[0] - $ax) * ($bx - $ax) + ($point[1] - $ay) * ($by - $ay) + ($point[2] - $az) * ($bz - $az)) / $length));

            if (($point[0] - $ax - $share * ($bx - $ax)) ** 2 + ($point[1] - $ay - $share * ($by - $ay)) ** 2 + ($point[2] - $az - $share * ($bz - $az)) ** 2 <= $radius * $radius) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $p  the params of a wheel
     * @param  float  $side  how far the point lies from the middle plane of the wheel
     * @param  float  $radius  how far it lies from the axle
     */
    private static function insideWheel(array $p, float $side, float $radius): bool
    {
        $rim = (float) $p['rim_radius_m'];
        $half = (float) $p['width_m'] / 2;
        $tyre = (float) ($p['tyre_section_m'] ?? 0) / 2;

        return $side <= $half && $radius <= (float) $p['hub_radius_m']
            || $side <= $half * 0.85 && $radius >= $rim * 0.93 && $radius <= $rim
            || $tyre > 0 && (($radius - $rim - $tyre) / $tyre) ** 2 + ($side / $half) ** 2 <= 1.0;
    }

    /**
     * @param  list<list<float|int>>  $points  a section of a loft
     * @return list<list<float|int>> its points without a last one that closes the ring on the first (generators.js withoutClosingDuplicate())
     */
    private static function ring(array $points): array
    {
        $points = array_values($points);
        $count = count($points);

        if ($count > 2 && abs((float) $points[0][0] - (float) $points[$count - 1][0]) < 1e-12 && abs((float) $points[0][1] - (float) $points[$count - 1][1]) < 1e-12) {
            array_pop($points);
        }

        return $points;
    }

    /**
     * @param  list<list<float>>  $ring
     * @return bool whether (u, v) lies inside the ring (crossings of a ray along +u)
     */
    private static function inPolygon(array $ring, float $u, float $v): bool
    {
        $inside = false;
        $count = count($ring);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$ui, $vi] = $ring[$i];
            [$uj, $vj] = $ring[$j];

            if (($vi > $v) !== ($vj > $v) && $u < ($uj - $ui) * ($v - $vi) / ($vj - $vi) + $ui) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** @return array{min: list<float>, max: list<float>} */
    private static function box(array $min, array $max): array
    {
        return ['min' => array_map('floatval', array_values($min)), 'max' => array_map('floatval', array_values($max))];
    }

    /**
     * @param  list<list<float|int>>  $points
     * @return ?array{min: list<float>, max: list<float>}
     */
    private static function points(array $points): ?array
    {
        if ($points === []) {
            return null;
        }

        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];

        foreach ($points as $point) {
            for ($axis = 0; $axis < 3; $axis++) {
                $min[$axis] = min($min[$axis], (float) $point[$axis]);
                $max[$axis] = max($max[$axis], (float) $point[$axis]);
            }
        }

        return ['min' => $min, 'max' => $max];
    }

    /** @param  ?array{min: list<float>, max: list<float>}  $box */
    private static function grown(?array $box, float $by): ?array
    {
        return $box === null ? null : ['min' => array_map(static fn (float $v): float => $v - $by, $box['min']), 'max' => array_map(static fn (float $v): float => $v + $by, $box['max'])];
    }

    /**
     * @param  list<list<float|int>>  $profile
     * @return array{min: list<float>, max: list<float>}
     */
    private static function lathe(array $profile, string $axis): array
    {
        $radius = max(array_map(static fn (array $point): float => abs((float) $point[0]), $profile));
        $heights = array_map(static fn (array $point): float => (float) $point[1], $profile);

        return self::along($axis, min($heights), max($heights), [-$radius, -$radius], [$radius, $radius]);
    }

    /** @param  array<string, mixed>  $p */
    private static function extrude(array $p): array
    {
        $u = array_map(static fn (array $point): float => (float) $point[0], (array) $p['shape']);
        $v = array_map(static fn (array $point): float => (float) $point[1], (array) $p['shape']);
        $half = (float) $p['depth_m'] / 2;
        $bevel = (float) $p['bevel_m'];
        $axis = ['xy' => 'z', 'yz' => 'x', 'xz' => 'y'][(string) $p['plane']];

        return self::grown(self::along($axis, -$half, $half, [min($u), min($v)], [max($u), max($v)]), $bevel);
    }

    /** @param  array<string, mixed>  $p */
    private static function loft(array $p): array
    {
        $at = array_map(static fn (array $section): float => (float) $section['at'], (array) $p['sections']);
        $points = array_merge(...array_map(static fn (array $section): array => (array) $section['points'], (array) $p['sections']));
        $u = array_map(static fn (array $point): float => (float) $point[0], $points);
        $v = array_map(static fn (array $point): float => (float) $point[1], $points);

        return self::along((string) $p['axis'], min($at), max($at), [min($u), min($v)], [max($u), max($v)]);
    }

    /** @param  array<string, mixed>  $p */
    private static function wheel(array $p): array
    {
        $radius = max((float) $p['rim_radius_m'] + (float) $p['tyre_section_m'], (float) ($p['disc']['radius_m'] ?? 0));
        $half = (float) $p['width_m'] / 2;

        return ['min' => [-$half, -$radius, -$radius], 'max' => [$half, $radius, $radius]];
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @return ?array{min: list<float>, max: list<float>}
     */
    private static function assembly(array $children): ?array
    {
        $corners = [];

        foreach ($children as $child) {
            $box = self::bounds((array) $child['generator']);

            if ($box === null) {
                continue;
            }

            foreach (self::corners($box) as $corner) {
                $corners[] = self::placed($corner, (array) $child['transform']);
            }
        }

        return self::points($corners);
    }

    /**
     * @param  array{min: list<float>, max: list<float>}  $box
     * @return list<list<float>>
     */
    private static function corners(array $box): array
    {
        $corners = [];

        foreach (['min', 'max'] as $x) {
            foreach (['min', 'max'] as $y) {
                foreach (['min', 'max'] as $z) {
                    $corners[] = [$box[$x][0], $box[$y][1], $box[$z][2]];
                }
            }
        }

        return $corners;
    }

    /**
     * @param  list<float|int>  $point  a point in the frame a transform places
     * @param  array<string, mixed>  $transform  position, rotation_deg and scale
     * @return list<float> the point in the frame the transform is given in
     */
    public static function placed(array $point, array $transform): array
    {
        $scaled = array_map(static fn (float|int $value, float|int $scale): float => (float) $value * (float) $scale, $point, $transform['scale'] ?? [1, 1, 1]);
        $turned = self::rotateXyz($scaled, $transform['rotation_deg'] ?? [0, 0, 0]);

        return array_map(static fn (float $value, float|int $offset): float => $value + (float) $offset, $turned, $transform['position'] ?? [0, 0, 0]);
    }

    /**
     * @param  array<string, mixed>  $generator
     * @return list<list<float>> points the geometry of a generator reaches, in the frame of its part: the path of every tube and the corners of the box round everything else
     */
    public static function marks(array $generator): array
    {
        $p = (array) ($generator['params'] ?? []);

        if (($generator['type'] ?? null) === 'tube') {
            return array_map(static fn (array $point): array => array_map('floatval', $point), array_values((array) $p['path']));
        }

        if (($generator['type'] ?? null) !== 'assembly') {
            $box = self::bounds($generator);

            return $box === null ? [] : self::corners($box);
        }

        $marks = [];

        foreach ((array) ($p['children'] ?? []) as $child) {
            foreach (self::marks((array) $child['generator']) as $point) {
                $marks[] = self::placed($point, (array) $child['transform']);
            }
        }

        return $marks;
    }

    /**
     * @param  list<float>  $point
     * @param  list<float|int>  $degrees  Euler angles in the order XYZ of Three.js: the point is turned about Z, then Y, then X
     * @return list<float>
     */
    private static function rotateXyz(array $point, array $degrees): array
    {
        [$x, $y, $z] = $point;
        $rz = Moto3DCoordinates::sinCosDeg((float) $degrees[2]);
        [$x, $y] = [$x * $rz['cos'] - $y * $rz['sin'], $x * $rz['sin'] + $y * $rz['cos']];
        $ry = Moto3DCoordinates::sinCosDeg((float) $degrees[1]);
        [$x, $z] = [$x * $ry['cos'] + $z * $ry['sin'], -$x * $ry['sin'] + $z * $ry['cos']];
        $rx = Moto3DCoordinates::sinCosDeg((float) $degrees[0]);
        [$y, $z] = [$y * $rx['cos'] - $z * $rx['sin'], $y * $rx['sin'] + $z * $rx['cos']];

        return [$x, $y, $z];
    }

    /**
     * @param  list<float>  $point
     * @param  list<float|int>  $degrees  Euler angles in the order XYZ of Three.js
     * @return list<float> the point turned back by them: rotateXyz() undone, about X, then Y, then Z by the opposite angles
     */
    private static function unrotateXyz(array $point, array $degrees): array
    {
        [$x, $y, $z] = $point;
        $rx = Moto3DCoordinates::sinCosDeg(-(float) $degrees[0]);
        [$y, $z] = [$y * $rx['cos'] - $z * $rx['sin'], $y * $rx['sin'] + $z * $rx['cos']];
        $ry = Moto3DCoordinates::sinCosDeg(-(float) $degrees[1]);
        [$x, $z] = [$x * $ry['cos'] + $z * $ry['sin'], -$x * $ry['sin'] + $z * $ry['cos']];
        $rz = Moto3DCoordinates::sinCosDeg(-(float) $degrees[2]);
        [$x, $y] = [$x * $rz['cos'] - $y * $rz['sin'], $x * $rz['sin'] + $y * $rz['cos']];

        return [$x, $y, $z];
    }

    /**
     * @param  string  $axis  the axis the first range runs along
     * @param  array{0: float, 1: float}  $planeMin  the least [u, v] of the other two axes, in the order x, y, z without the axis
     * @param  array{0: float, 1: float}  $planeMax
     * @return array{min: list<float>, max: list<float>}
     */
    private static function along(string $axis, float $from, float $to, array $planeMin, array $planeMax): array
    {
        return match ($axis) {
            'x' => ['min' => [$from, $planeMin[0], $planeMin[1]], 'max' => [$to, $planeMax[0], $planeMax[1]]],
            'y' => ['min' => [$planeMin[0], $from, $planeMin[1]], 'max' => [$planeMax[0], $to, $planeMax[1]]],
            default => ['min' => [$planeMin[0], $planeMin[1], $from], 'max' => [$planeMax[0], $planeMax[1], $to]],
        };
    }

    /** @param  list<float|int>  $vector */
    private static function length(array $vector): float
    {
        return sqrt(array_sum(array_map(static fn (float|int $v): float => (float) $v * (float) $v, $vector)));
    }

    /** @return ?array<string, mixed> */
    private static function fillOf(array $context, string $partId): ?array
    {
        foreach ((array) $context['fill'] as $entry) {
            if (($entry['part_id'] ?? null) === $partId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @param  array<string, array<string, mixed>>  $parts
     * @return array{version: string, ok: bool, errors: list<string>, problems: list<array{code: string, path: string, message: string}>, parts: array<string, array{bounds_m: ?array{min: list<float>, max: list<float>}}>}
     */
    private static function result(array $problems, array $parts): array
    {
        $problems = array_values($problems);

        return ['version' => self::VERSION, 'ok' => $problems === [], 'errors' => Moto3DStructure::lines($problems), 'problems' => $problems, 'parts' => $parts];
    }
}
