<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;
use RuntimeException;

final class Moto3DPropCatalog
{
    public const FILE = 'resources/ai/moto/3d/Moto3DPropCatalog-1.0.0.json';

    /** @var string the release the shots of the film handoff pinned before 1.2.0: 1.0.0 with the study panel, the strip, the cloth gloves, the mill head and the cradle and mill components */
    public const PREVIOUS_FILM_FILE = 'resources/ai/moto/3d/Moto3DPropCatalog-1.1.0.json';

    /** @var string the release the shots of the film handoff pin: 1.1.0 with the charcoal stick */
    public const FILM_FILE = 'resources/ai/moto/3d/Moto3DPropCatalog-1.2.0.json';

    /** @var list<string> every release, oldest first; the last one holds every entry of the others unchanged */
    public const RELEASES = [self::FILE, self::PREVIOUS_FILM_FILE, self::FILM_FILE];

    public const FORMAT = 'moto-3d-prop-catalog-v1';

    /** @var list<string> the kinds of an interaction point, as the execution schema names them */
    public const POINT_KINDS = ['grip', 'mount', 'support', 'pivot', 'contact', 'socket', 'tool_tip', 'surface', 'seat', 'foot_rest'];

    /** @var list<string> the hand grips a point may name, as the execution schema names them */
    public const GRIPS = ['open', 'relaxed', 'point', 'pinch', 'pen', 'power', 'cylinder', 'flat', 'push', 'key', 'button', 'hook', 'glove_pull'];

    /** @var list<string> the shapes a part of a prop is built of */
    public const SHAPES = ['box', 'cylinder', 'sphere', 'tube'];

    /** @var list<string> the deformations a prop may take, as the execution schema names them */
    public const DEFORMABLE = ['tube_bend', 'sheet_curve'];

    /** @var array<string, array{json: string, document: array<string, mixed>, sha256: string}> releases by file, loaded once per process */
    private static array $loaded = [];

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return string the file as released, line ends as LF
     */
    public static function json(?string $sha256 = null): string
    {
        return self::load($sha256)['json'];
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return array<string, mixed>
     */
    public static function document(?string $sha256 = null): array
    {
        return self::load($sha256)['document'];
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return \stdClass the catalogue as the JS runtime is handed it: the released JSON with its own objects kept (`joints: {}`, `params: {}`)
     */
    public static function runtime(?string $sha256 = null): \stdClass
    {
        return json_decode(self::json($sha256), false, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return string "sha256:" and the hash of the file as released, which an execution pins as pins.props.sha256
     */
    public static function sha256(?string $sha256 = null): string
    {
        return self::load($sha256)['sha256'];
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return string the version of the file, which an execution pins as pins.props.version
     */
    public static function version(?string $sha256 = null): string
    {
        return (string) self::document($sha256)['version'];
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return array{version: string, sha256: string} the pin of the catalogue in an execution (pins.props)
     */
    public static function pin(?string $sha256 = null): array
    {
        return ['version' => self::version($sha256), 'sha256' => self::sha256($sha256)];
    }

    /** @return string the pin of the release the shots of the film handoff are planned with */
    public static function filmSha256(): string
    {
        return self::loadFile(self::FILM_FILE)['sha256'];
    }

    /**
     * @param  string  $file  a release of RELEASES
     * @return string the pin of that release
     *
     * @throws InvalidArgumentException when the file is not a release
     */
    public static function releaseSha256(string $file): string
    {
        if (! in_array($file, self::RELEASES, true)) {
            throw new InvalidArgumentException("{$file} không phải một bản phát hành của thư viện đạo cụ 3D.");
        }

        return self::loadFile($file)['sha256'];
    }

    /** @return bool whether the hash is the sha256 of a release */
    public static function knows(mixed $sha256): bool
    {
        if (! is_string($sha256)) {
            return false;
        }

        try {
            return self::load($sha256)['sha256'] === $sha256;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * @param  mixed  $execution  an execution document
     * @return ?string the props pin of the execution when it is a release, else null (1.0.0)
     */
    public static function pinOf(mixed $execution): ?string
    {
        $sha256 = is_array($execution) ? ($execution['pins']['props']['sha256'] ?? null) : null;

        return self::knows($sha256) ? $sha256 : null;
    }

    /** @return ?array<string, mixed> the catalogue entry of a prop, null when no release has a prop of that id */
    public static function prop(string $id): ?array
    {
        $prop = self::newest()['document']['props'][$id] ?? null;

        return is_array($prop) ? $prop : null;
    }

    /** @return ?array<string, mixed> the points and joints of an environment component type, null when no release gives the type any */
    public static function component(string $type): ?array
    {
        $component = self::newest()['document']['components'][$type] ?? null;

        return is_array($component) ? $component : null;
    }

    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return list<string> the ids of every prop of the release, in the order of the file
     */
    public static function ids(?string $sha256 = null): array
    {
        return array_map('strval', array_keys((array) self::document($sha256)['props']));
    }

    /**
     * @param  array<string, float|int>  $joints  joint values by name; a joint not given stands at its default
     * @return array<string, array{position: array{0: float, 1: float, 2: float}, normal: ?array{0: float, 1: float, 2: float}, kind: string, grip: ?string}> every point of the prop in its own frame at that scale and those joint values
     *
     * @throws InvalidArgumentException when the catalogue has no such prop, the scale is not one the prop allows, or a joint is unknown
     */
    public static function propPoints(string $id, float $scale = 1.0, array $joints = []): array
    {
        $prop = self::prop($id) ?? throw new InvalidArgumentException("Thư viện đạo cụ 3D không có đạo cụ {$id}.");
        self::assertScale($id, $prop, $scale);
        $resolved = [];

        foreach ((array) $prop['joints'] as $name => $joint) {
            $resolved[(string) $name] = ['joint' => $joint, 'pivot' => self::times((array) $joint['pivot'], $scale)];
        }

        self::assertJoints($id, $resolved, $joints);
        $points = [];

        foreach ((array) $prop['points'] as $name => $point) {
            $points[(string) $name] = self::resolve(self::times((array) $point['position'], $scale), $point, $resolved, $joints);
        }

        return $points;
    }

    /**
     * @param  string  $point  the working tip of a tool that leaves a line
     * @return ?float how wide a line the tool leaves with that tip at that scale: the diameter of the end of the part that ends at the tip, null when no round part of the prop ends there
     */
    public static function tipWidth(string $id, float $scale = 1.0, string $point = 'tip'): ?float
    {
        $prop = self::prop($id);
        $tip = $prop['points'][$point]['position'] ?? null;

        if (! Moto3DStructure::vec3($tip)) {
            return null;
        }

        foreach ((array) ($prop['parts'] ?? []) as $part) {
            $along = array_search($part['axis'] ?? null, ['x', 'y', 'z'], true);

            if (($part['shape'] ?? null) !== 'cylinder' || $along === false || array_filter((array) ($part['rotation_deg'] ?? [])) !== []) {
                continue;
            }

            foreach ([-1 => (float) $part['radius'], 1 => (float) ($part['radius_top'] ?? $part['radius'])] as $side => $radius) {
                $end = array_map('floatval', (array) $part['position']);
                $end[$along] += $side * (float) $part['length'] / 2;

                if (max(array_map(static fn (float $a, mixed $b): float => abs($a - (float) $b), $end, $tip)) < 1e-6) {
                    return 2 * $radius * $scale;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params  the params of one component of the environment instance
     * @return array<string, float> the value each joint of the component type stands at with no mechanism, for a joint that takes it from a param of the component (default_param: the opening a set gives a door); a joint without one stands at its catalogue default and is not listed
     */
    public static function componentJointDefaults(string $type, array $params): array
    {
        $defaults = [];

        foreach ((array) (self::component($type)['joints'] ?? []) as $name => $joint) {
            $param = $joint['default_param'] ?? null;

            if (is_string($param)) {
                $defaults[(string) $name] = Moto3DCoordinates::finite($params[$param] ?? null) ? (float) $params[$param] : (float) $joint['default'];
            }
        }

        return $defaults;
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $size  the size of the component [along its X, height, along its Z]
     * @param  array<string, float|int>  $joints  joint values by name; a joint not given stands at its default
     * @return array<string, array{position: array{0: float, 1: float, 2: float}, normal: ?array{0: float, 1: float, 2: float}, kind: string, grip: ?string}> every point of the component type in the component frame (the centre of its footprint on the floor, +Z its front, before heading_deg)
     *
     * @throws InvalidArgumentException when the catalogue has no entry for the type or a joint is unknown
     */
    public static function componentPoints(string $type, array $size, array $joints = []): array
    {
        $component = self::component($type) ?? throw new InvalidArgumentException("Thư viện đạo cụ 3D không có điểm tương tác cho loại thành phần {$type}.");
        $resolved = [];

        foreach ((array) $component['joints'] as $name => $joint) {
            $resolved[(string) $name] = ['joint' => $joint, 'pivot' => self::at((array) $joint['pivot_at'], (array) $joint['pivot_offset_m'], $size)];
        }

        self::assertJoints($type, $resolved, $joints);
        $points = [];

        foreach ((array) $component['points'] as $name => $point) {
            $points[(string) $name] = self::resolve(self::at((array) $point['at'], (array) $point['offset_m'], $size), $point, $resolved, $joints);
        }

        return $points;
    }

    /**
     * @param  ?array<string, mixed>  $document  another catalogue of the same format, the released file when null
     * @return list<array{code: string, path: string, message: string}> what the catalogue does not hold together: a part of an unknown shape or material, a point of an unknown kind or grip, a joint that names an unknown parent or loops, a range or default that does not fit, a deformable part that is not there, a component type the environment catalogue does not have
     */
    public static function problems(?array $document = null): array
    {
        $document ??= self::document();
        $problems = [];
        $materials = (array) ($document['materials'] ?? []);
        $add = static function (string $path, string $message) use (&$problems): void {
            $problems[] = Moto3DStructure::problem('props.catalog_invalid', $path, $message);
        };

        foreach ((array) ($document['props'] ?? []) as $id => $prop) {
            $at = "/props/{$id}";

            if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $id) !== 1 || ! is_array($prop)) {
                $add($at, "Mã đạo cụ {$id} không hợp lệ.");

                continue;
            }

            $scale = $prop['scale'] ?? null;

            if ($scale !== null && (! is_array($scale) || ! Moto3DCoordinates::finite($scale['min'] ?? null) || ! Moto3DCoordinates::finite($scale['max'] ?? null) || $scale['min'] <= 0 || $scale['min'] > 1 || $scale['max'] < 1)) {
                $add("{$at}/scale", "Đạo cụ {$id}: khoảng scale phải chứa 1 và lớn hơn 0.");
            }

            $joints = (array) ($prop['joints'] ?? []);
            $parts = [];

            foreach ((array) ($prop['parts'] ?? []) as $index => $part) {
                $path = "{$at}/parts/{$index}";
                $parts[(string) ($part['name'] ?? '')] = true;

                if (! in_array($part['shape'] ?? null, self::SHAPES, true)) {
                    $add("{$path}/shape", "Đạo cụ {$id}: phần {$index} có hình không thuộc ".implode(', ', self::SHAPES).'.');
                }

                if (! isset($materials[$part['material'] ?? ''])) {
                    $add("{$path}/material", "Đạo cụ {$id}: phần {$index} dùng vật liệu không có trong thư viện.");
                }

                if (($part['joint'] ?? null) !== null && ! isset($joints[$part['joint']])) {
                    $add("{$path}/joint", "Đạo cụ {$id}: phần {$index} gắn vào khớp {$part['joint']} không có.");
                }

                if (! Moto3DStructure::vec3($part['position'] ?? null) || ! Moto3DStructure::vec3($part['rotation_deg'] ?? null)) {
                    $add($path, "Đạo cụ {$id}: phần {$index} thiếu position hoặc rotation_deg.");
                }
            }

            if (count($parts) !== count((array) ($prop['parts'] ?? [])) || isset($parts[''])) {
                $add("{$at}/parts", "Đạo cụ {$id}: tên các phần phải khác nhau và không rỗng.");
            }

            $problems = [...$problems, ...self::pointProblems($at, (string) $id, (array) ($prop['points'] ?? []), $joints, 'position'), ...self::jointProblems($at, (string) $id, $joints, 'pivot')];
            $deformable = $prop['deformable'] ?? null;

            if ($deformable !== null && (! in_array($deformable['kind'] ?? null, self::DEFORMABLE, true) || ! isset($parts[$deformable['part'] ?? '']))) {
                $add("{$at}/deformable", "Đạo cụ {$id}: phần biến dạng phải là tube_bend hoặc sheet_curve trên một phần có thật.");
            }
        }

        $environment = (array) Moto3DEnvironmentCatalog::released(Moto3DEnvironmentCatalog::releaseFor(['film_set' => []])['sha256'])['document']['components'];

        foreach ((array) ($document['components'] ?? []) as $type => $component) {
            $at = "/components/{$type}";

            if (! isset($environment[$type])) {
                $add($at, "Loại thành phần {$type} không có trong thư viện bối cảnh 3D.");

                continue;
            }

            $joints = (array) ($component['joints'] ?? []);
            $problems = [...$problems, ...self::pointProblems($at, (string) $type, (array) ($component['points'] ?? []), $joints, 'at'), ...self::jointProblems($at, (string) $type, $joints, 'pivot_at')];

            foreach ($joints as $name => $joint) {
                if (! is_string($joint['node'] ?? null) || $joint['node'] === '') {
                    $add("{$at}/joints/{$name}/node", "Thành phần {$type}: khớp {$name} phải nêu node nó làm chuyển động.");
                }

                $param = $joint['default_param'] ?? null;
                $rule = is_string($param) ? ($environment[$type]['params'][$param] ?? null) : null;

                if ($param !== null && (! is_array($rule) || ! Moto3DCoordinates::finite($rule['default'] ?? null) || (float) $rule['default'] !== (float) ($joint['default'] ?? NAN) || ! Moto3DCoordinates::finite($rule['min'] ?? null) || ! Moto3DCoordinates::finite($rule['max'] ?? null) || $rule['min'] < ($joint['range'][0] ?? INF) || $rule['max'] > ($joint['range'][1] ?? -INF))) {
                    $add("{$at}/joints/{$name}/default_param", "Thành phần {$type}: khớp {$name} lấy mặc định từ tham số {$param}, tham số đó phải là số của loại thành phần trong thư viện bối cảnh, cùng mặc định với khớp và nằm trong khoảng giới hạn của khớp.");
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $points
     * @param  array<string, mixed>  $joints
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function pointProblems(string $at, string $owner, array $points, array $joints, string $field): array
    {
        $problems = [];

        foreach ($points as $name => $point) {
            $path = "{$at}/points/{$name}";

            if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $name) !== 1 || ! Moto3DStructure::vec3($point[$field] ?? null) || ($field === 'at' && ! Moto3DStructure::vec3($point['offset_m'] ?? null))) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', $path, "{$owner}: điểm {$name} thiếu toạ độ hoặc tên không hợp lệ.");
            }

            if (! in_array($point['kind'] ?? null, self::POINT_KINDS, true)) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/kind", "{$owner}: điểm {$name} có loại không thuộc ".implode(', ', self::POINT_KINDS).'.');
            }

            if (($point['grip'] ?? null) !== null && ! in_array($point['grip'], self::GRIPS, true)) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/grip", "{$owner}: điểm {$name} có dáng cầm không thuộc ".implode(', ', self::GRIPS).'.');
            }

            if (($point['normal'] ?? null) !== null && ! Moto3DStructure::vec3($point['normal'])) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/normal", "{$owner}: điểm {$name} có pháp tuyến không phải vec3.");
            }

            if (($point['joint'] ?? null) !== null && ! isset($joints[$point['joint']])) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/joint", "{$owner}: điểm {$name} gắn vào khớp {$point['joint']} không có.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $joints
     * @return list<array{code: string, path: string, message: string}>
     */
    private static function jointProblems(string $at, string $owner, array $joints, string $pivotField): array
    {
        $problems = [];

        foreach ($joints as $name => $joint) {
            $path = "{$at}/joints/{$name}";
            $range = $joint['range'] ?? null;
            $default = $joint['default'] ?? null;
            $axis = $joint['axis'] ?? null;

            if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $name) !== 1 || ! in_array($joint['type'] ?? null, ['revolute', 'prismatic'], true) || ($joint['unit'] ?? null) !== (($joint['type'] ?? null) === 'revolute' ? 'deg' : 'm')) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', $path, "{$owner}: khớp {$name} phải là revolute (deg) hoặc prismatic (m).");
            }

            if (! Moto3DStructure::vec3($axis) || abs((float) $axis[0]) + abs((float) $axis[1]) + abs((float) $axis[2]) === 0.0 || ! Moto3DStructure::vec3($joint[$pivotField] ?? null)) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/axis", "{$owner}: khớp {$name} cần trục khác 0 và điểm xoay.");
            }

            if ($range !== null && (! is_array($range) || count($range) !== 2 || ! Moto3DCoordinates::finite($range[0] ?? null) || ! Moto3DCoordinates::finite($range[1] ?? null) || $range[0] > $range[1])) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/range", "{$owner}: khớp {$name} có khoảng giới hạn không hợp lệ.");
                $range = null;
            }

            if ($range === null && ($joint['type'] ?? null) === 'prismatic') {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/range", "{$owner}: khớp trượt {$name} phải có khoảng giới hạn.");
            }

            $fits = static fn (mixed $value): bool => Moto3DCoordinates::finite($value) && ($range === null || ($value >= $range[0] && $value <= $range[1]));

            if (! $fits($default)) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/default", "{$owner}: giá trị mặc định của khớp {$name} nằm ngoài khoảng giới hạn.");
            }

            foreach ((array) ($joint['states'] ?? []) as $state => $value) {
                if (! $fits($value)) {
                    $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/states/{$state}", "{$owner}: trạng thái {$state} của khớp {$name} nằm ngoài khoảng giới hạn.");
                }
            }

            if (array_key_exists('max_speed', $joint) && (! Moto3DCoordinates::finite($joint['max_speed']) || $joint['max_speed'] <= 0)) {
                $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/max_speed", "{$owner}: tốc độ tối đa của khớp {$name} phải là số dương (đơn vị khớp mỗi giây).");
            }

            $seen = [(string) $name => true];
            $parent = $joint['parent'] ?? null;

            while ($parent !== null) {
                if (! isset($joints[$parent]) || isset($seen[$parent])) {
                    $problems[] = Moto3DStructure::problem('props.catalog_invalid', "{$path}/parent", "{$owner}: khớp cha của {$name} không có hoặc tạo vòng.");

                    break;
                }

                $seen[$parent] = true;
                $parent = $joints[$parent]['parent'] ?? null;
            }
        }

        return $problems;
    }

    /**
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $position  the point before its joints
     * @param  array<string, mixed>  $point
     * @param  array<string, array{joint: array<string, mixed>, pivot: array{0: float, 1: float, 2: float}}>  $resolved
     * @param  array<string, float|int>  $values
     * @return array{position: array{0: float, 1: float, 2: float}, normal: ?array{0: float, 1: float, 2: float}, kind: string, grip: ?string} the point after its joint and every parent of that joint, the child first
     */
    private static function resolve(array $position, array $point, array $resolved, array $values): array
    {
        $normal = ($point['normal'] ?? null) === null ? null : array_map('floatval', (array) $point['normal']);
        $name = $point['joint'] ?? null;

        while ($name !== null) {
            $joint = $resolved[$name]['joint'];
            $value = (float) ($values[$name] ?? $joint['default']);
            $axis = self::unit((array) $joint['axis']);

            if ($joint['type'] === 'prismatic') {
                $position = [$position[0] + $axis[0] * $value, $position[1] + $axis[1] * $value, $position[2] + $axis[2] * $value];
            } else {
                $pivot = $resolved[$name]['pivot'];
                $turned = self::rotate([$position[0] - $pivot[0], $position[1] - $pivot[1], $position[2] - $pivot[2]], $axis, $value);
                $position = [$turned[0] + $pivot[0], $turned[1] + $pivot[1], $turned[2] + $pivot[2]];
                $normal = $normal === null ? null : self::rotate($normal, $axis, $value);
            }

            $name = $joint['parent'] ?? null;
        }

        return ['position' => array_map(static fn (float|int $v): float => (float) $v + 0.0, $position), 'normal' => $normal === null ? null : array_map(static fn (float $v): float => $v + 0.0, $normal), 'kind' => (string) $point['kind'], 'grip' => $point['grip'] ?? null];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $vector
     * @param  array{0: float, 1: float, 2: float}  $axis  a unit vector
     * @return array{0: float, 1: float, 2: float} the vector turned by degrees about the axis (right hand), exact on multiples of 90
     */
    public static function rotate(array $vector, array $axis, float $degrees): array
    {
        $trig = Moto3DCoordinates::sinCosDeg($degrees);
        $dot = $axis[0] * $vector[0] + $axis[1] * $vector[1] + $axis[2] * $vector[2];
        $cross = [$axis[1] * $vector[2] - $axis[2] * $vector[1], $axis[2] * $vector[0] - $axis[0] * $vector[2], $axis[0] * $vector[1] - $axis[1] * $vector[0]];
        $out = [];

        for ($i = 0; $i < 3; $i++) {
            $out[$i] = $vector[$i] * $trig['cos'] + $cross[$i] * $trig['sin'] + $axis[$i] * $dot * (1 - $trig['cos']);
        }

        return $out;
    }

    /**
     * @param  list<float|int>  $vector
     * @return array{0: float, 1: float, 2: float}
     */
    private static function unit(array $vector): array
    {
        $length = sqrt($vector[0] ** 2 + $vector[1] ** 2 + $vector[2] ** 2);

        return [$vector[0] / $length, $vector[1] / $length, $vector[2] / $length];
    }

    /**
     * @param  list<float|int>  $vector
     * @return array{0: float, 1: float, 2: float}
     */
    private static function times(array $vector, float $scale): array
    {
        return [(float) $vector[0] * $scale, (float) $vector[1] * $scale, (float) $vector[2] * $scale];
    }

    /**
     * @param  list<float|int>  $at  fractions of the size: x and z across the footprint from its centre, y of the height from the floor
     * @param  list<float|int>  $offset  metres added after
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $size
     * @return array{0: float, 1: float, 2: float}
     */
    private static function at(array $at, array $offset, array $size): array
    {
        return [(float) $at[0] * (float) $size[0] + (float) $offset[0], (float) $at[1] * (float) $size[1] + (float) $offset[1], (float) $at[2] * (float) $size[2] + (float) $offset[2]];
    }

    /**
     * @param  array<string, mixed>  $prop
     *
     * @throws InvalidArgumentException when the prop allows no such scale
     */
    private static function assertScale(string $id, array $prop, float $scale): void
    {
        $range = $prop['scale'] ?? null;

        if ($range === null ? abs($scale - 1.0) > 1e-12 : ($scale < $range['min'] || $scale > $range['max'])) {
            throw new InvalidArgumentException("Đạo cụ {$id} không nhận scale {$scale}.");
        }
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, float|int>  $values
     *
     * @throws InvalidArgumentException when a value names a joint the entry does not have
     */
    private static function assertJoints(string $owner, array $resolved, array $values): void
    {
        foreach (array_keys($values) as $name) {
            if (! isset($resolved[$name])) {
                throw new InvalidArgumentException("{$owner} không có khớp {$name}.");
            }
        }
    }

    /**
     * @return array{json: string, document: array<string, mixed>, sha256: string}
     *
     * @throws RuntimeException when the file cannot be read or is not of its format
     */
    /**
     * @param  ?string  $sha256  the pin of a release, null for 1.0.0
     * @return array{json: string, document: array<string, mixed>, sha256: string}
     *
     * @throws RuntimeException when no release has that hash
     */
    private static function load(?string $sha256 = null): array
    {
        if ($sha256 === null) {
            return self::loadFile(self::FILE);
        }

        foreach (self::RELEASES as $file) {
            $release = self::loadFile($file);

            if (hash_equals($release['sha256'], $sha256)) {
                return $release;
            }
        }

        throw new RuntimeException('Thư viện đạo cụ 3D đã ghim không còn được hỗ trợ ('.$sha256.') — lập lại kế hoạch từ nguồn hiện hành.');
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} the newest release, which holds every entry of the others unchanged */
    private static function newest(): array
    {
        return self::loadFile(self::RELEASES[count(self::RELEASES) - 1]);
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function loadFile(string $file): array
    {
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }

        $content = file_get_contents(base_path($file));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Thư viện đạo cụ 3D ('.$file.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Thư viện đạo cụ 3D ('.$file.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded[$file] = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
