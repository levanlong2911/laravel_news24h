<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use RuntimeException;

/**
 * The 3D environment library: one manifest file with the component types code builds and the templates that turn an
 * approved location into a set. A template says how to build; the sizes and the layout are copied from the approved
 * location (SOURCE) or derived from them by the formulas named here (the floor and walls from the size of the place,
 * the world position of each object from its footprint), and a value only the template gives is recorded as an
 * assumption. A plan pins the template, its version and the hash of the catalogue it was written with.
 */
final class Moto3DEnvironmentCatalog
{
    public const FILE = 'resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.0.0.json';

    public const FORMAT = 'moto-3d-environment-catalog-v1';

    public const EXTENDED_FILE = 'resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.1.0.json';

    /** @var string the release of the sets Moto3DFilmSet lays out from a location of the film handoff: 1.1.0 with the cradle and mill types */
    public const FILM_FILE = 'resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.2.0.json';

    /** @var string the release the floor plans of moto-locations-v7 and later are built with (MotoEnvironmentBuilder); instance() never takes it, so a plan of an earlier format keeps the release it has */
    public const LAYOUT_FILE = 'resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.3.0.json';

    /** @var string the release of the floor plans before sheets were laid on sloped tops, numbered 1.2.0 beside FILM_FILE: what was built with it names it by hash and is still read with it */
    public const FLAT_LAYOUT_FILE = 'resources/ai/moto/3d/Moto3DEnvironmentCatalog-1.2.0-floor-plan.json';

    /** @var list<string> every release, the default first */
    private const FILES = [self::FILE, self::EXTENDED_FILE, self::FILM_FILE, self::LAYOUT_FILE, self::FLAT_LAYOUT_FILE];

    public const FLOOR = 'FLOOR';

    /** @var array<string, array{0: float, 1: float, 2: float, 3: bool}> by wall id: the share of the length its centre stands at along X, the share of the width against Z, its heading, whether it runs along the length */
    private const WALLS = [
        'WALL_S' => [0.5, 0.0, 0.0, true],
        'WALL_E' => [1.0, 0.5, 90.0, false],
        'WALL_N' => [0.5, 1.0, 180.0, true],
        'WALL_W' => [0.0, 0.5, 270.0, false],
    ];

    /** @var float how far a zone may reach over the edge of the floor, in metres */
    public const ZONE_SLACK_M = 0.01;

    /** @var ?array<string, array{json: string, document: array<string, mixed>, sha256: string}> immutable releases, loaded once per process */
    private static ?array $loaded = null;

    /** @return string the manifest as released, line ends as LF */
    public static function json(): string
    {
        return self::load()['json'];
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return self::load()['document'];
    }

    /**
     * @return \stdClass the manifest as the JS engine is handed it: the released JSON read with its own objects kept, so a component that takes no params carries `params: {}` and one without anchors `anchors: []`, as the file writes them. document() is the same manifest as PHP arrays, for PHP to read; it is never what is written out as JSON
     */
    public static function runtime(?string $hash = null): \stdClass
    {
        return json_decode(self::released($hash)['json'], false, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  ?string  $hash  the catalog_sha256 a plan pins, null for 1.0.0
     * @return array{json: string, document: array<string, mixed>, sha256: string} the release of that hash, so an old plan is never read with a newer catalogue
     */
    public static function released(?string $hash = null): array
    {
        foreach (self::FILES as $file) {
            $release = self::load($file);

            if ($hash === null || $hash === $release['sha256']) {
                return $release;
            }
        }

        throw new RuntimeException('Thư viện bối cảnh 3D đã đổi hoặc bản đã ghim không còn được hỗ trợ ('.$hash.') — lập lại kế hoạch từ nguồn hiện hành.');
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} the release of LAYOUT_FILE */
    public static function layoutRelease(): array
    {
        return self::load(self::LAYOUT_FILE);
    }

    /** @return list<string> every component type some release builds */
    public static function componentTypes(): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (string $file): array => array_keys((array) self::load($file)['document']['components']), self::FILES))));
    }

    /**
     * @param  array<string, mixed>  $environment  the environment block of a plan
     * @return array<string, mixed> the document of the release it pins
     */
    public static function forEnvironment(array $environment): array
    {
        return self::released($environment['catalog_sha256'] ?? null)['document'];
    }

    /** @return bool whether the hash is the catalog_sha256 of a release */
    public static function knows(mixed $hash): bool
    {
        if (! is_string($hash)) return false;
        try { return self::released($hash)['sha256'] === $hash; }
        catch (RuntimeException) { return false; }
    }

    /**
     * @param  ?array<string, mixed>  $location  the approved location of a shot
     * @return array{json: string, document: array<string, mixed>, sha256: string} the release an instance of the location is built with: 1.2.0 for a location Moto3DFilmSet laid out (film_set), 1.1.0 when a present object with a footprint is one of its named_objects (a seat, a hinged door), else 1.0.0, so a location without them keeps the plans it has
     */
    public static function releaseFor(?array $location): array
    {
        if (is_array($location['film_set'] ?? null)) {
            return self::load(self::FILM_FILE);
        }

        $extended = self::load(self::EXTENDED_FILE);

        foreach ((array) ($location['set_design']['objects'] ?? []) as $object) {
            if (is_array($object) && ($object['present'] ?? true) !== false && is_array($object['footprint'] ?? null) && self::namedRule((array) $extended['document']['named_objects'], $object) !== null) {
                return $extended;
            }
        }

        return self::load();
    }

    /**
     * @param  array<string, mixed>  $named  named_objects of a release, [] for one without
     * @param  array<string, mixed>  $object  a set object of a location
     * @return ?array<string, mixed> the first rule of named_objects that builds the object: of one of its kinds, its name with a word of the rule and none of its unless words; null when none
     */
    private static function namedRule(array $named, array $object): ?array
    {
        if (! in_array($object['kind'] ?? null, (array) ($named['kinds'] ?? []), true)) {
            return null;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) ($object['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ((array) ($named['rules'] ?? []) as $rule) {
            if (array_intersect($words, (array) $rule['words']) !== [] && array_intersect($words, (array) $rule['unless']) === []) {
                return $rule;
            }
        }

        return null;
    }

    /** @return string "sha256:" and the hash of the manifest as released, which a plan pins as catalog_sha256 */
    public static function sha256(): string
    {
        return self::load()['sha256'];
    }

    /** @return ?array<string, mixed> */
    public static function template(string $id): ?array
    {
        foreach ((array) self::document()['templates'] as $template) {
            if ($template['template_id'] === $id) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @param  ?array<string, mixed>  $location  the approved location, null for a shot that names no place
     * @param  ?array<string, mixed>  $document  the document of the release to choose in, null for 1.0.0
     * @return array<string, mixed> the first template bound to the kind and the setting of the location, else the default template
     */
    public static function choose(?array $location, ?array $document = null): array
    {
        $document ??= self::document();

        foreach ($location === null ? [] : (array) $document['templates'] as $template) {
            $binding = (array) $template['binding'];

            if (in_array($location['kind'] ?? null, (array) $binding['location_kinds'], true) && ($binding['settings'] === null || in_array($location['setting'] ?? null, (array) $binding['settings'], true))) {
                return $template;
            }
        }

        return array_column((array) $document['templates'], null, 'template_id')[$document['default_template']] ?? throw new RuntimeException('Thư viện bối cảnh 3D không có template mặc định '.$document['default_template'].'.');
    }

    /**
     * @return string what a plan may fill in the components of an instance of the template: the component types the template builds and the parameters each type takes, as the catalogue lists them
     */
    public static function offer(string $templateId, ?string $hash = null): string
    {
        $document = self::released($hash)['document'];
        $template = collect($document['templates'])->firstWhere('template_id', $templateId);
        $params = [];

        foreach ((array) ($template['supports'] ?? []) as $type) {
            foreach ((array) ($document['components'][$type]['params'] ?? []) as $name => $rule) {
                $params[] = "{$type}.{$name} ".match ($rule['type']) {
                    'number' => "{$rule['min']}–{$rule['max']}",
                    'color' => '#rrggbb|null',
                    default => implode('|', array_map(static fn (mixed $value): string => (string) json_encode($value), (array) $rule['values'])),
                };
            }
        }

        return 'types of template '.$templateId.': '.implode(', ', (array) ($template['supports'] ?? [])).($params === [] ? '' : '; params: '.implode(', ', $params));
    }

    /**
     * @param  ?array<string, mixed>  $location  the approved location of the shot
     * @param  ?string  $backgroundId  the background plate the shot names
     * @return array{environment: array<string, mixed>, fixed: array{values: array<string, mixed>, items: list<array<string, mixed>>}, gaps: list<string>, assumptions: list<array{path: string, value: mixed, basis: string}>, supports: array<string, list<array{position: list<float>}>>, source: array{objects: list<string>, architecture: list<string>}} the environment block of a plan in instance form, what of it the answer keeps, what the location does not give, what only the template gives, the objects that hold the subject by support kind, and the ids of the location a component may name
     */
    public static function instance(?array $location, ?string $backgroundId): array
    {
        $release = self::releaseFor($location);
        $template = collect($release['document']['templates'])->firstWhere('template_id', self::choose($location)['template_id']);
        $named = (array) ($release['document']['named_objects'] ?? []);
        $id = $location === null ? null : (string) ($location['id'] ?? '');
        $gaps = [];
        $assumptions = [];
        $supports = [];
        $parameters = [];

        foreach ((array) $template['parameters'] as $name => $rule) {
            $value = $rule['source'] === null ? $rule['default'] : ($location === null ? null : data_get($location, (string) $rule['source']));
            $parameters[$name] = Moto3DCoordinates::finite($value) && $value > 0 ? $value : null;
        }

        $length = $parameters['length_m'];
        $width = $parameters['width_m'];
        $height = $parameters['height_m'];
        $sized = $length !== null && $width !== null;
        $components = [];
        $items = [];

        if ($sized) {
            $floor = self::component(self::FLOOR, 'floor', [$length / 2, 0, -$width / 2], [$length, 0, $width], 0, 'dimensions', "locations/{$id}/dimensions");
            $items[] = ['list' => '/environment/instance/components', 'key' => 'id', 'value' => $floor, 'fields' => ['id', 'type', 'position', 'size', 'heading_deg', 'source']];
        } else {
            $size = [$template['parameters']['length_m']['default'], 0, $template['parameters']['width_m']['default']];
            $floor = self::component(self::FLOOR, 'floor', $location === null ? [0, 0, 0] : [$size[0] / 2, 0, -$size[2] / 2], $size, 0, 'template', "templates/{$template['template_id']}/parameters");
            $items[] = ['list' => '/environment/instance/components', 'key' => 'id', 'value' => $floor, 'fields' => ['id', 'type', 'source']];
            $assumptions[] = ['path' => 'environment.instance.components.FLOOR.size', 'value' => $size, 'basis' => "Default floor of template {$template['template_id']}: the location gives no length and width."];
            $gaps[] = $location === null
                ? 'Shot không gắn địa điểm (places) — bối cảnh chỉ là sàn mặc định của template '.$template['template_id'].'.'
                : "Địa điểm {$id} không cho kích thước (length_m, width_m) — sàn lấy mặc định của template {$template['template_id']}.";
        }

        $components[] = $floor;

        if ($sized && $height !== null && $location !== null && in_array($location['setting'] ?? null, (array) $template['walls']['when_setting'], true)) {
            foreach (self::walls((string) $id, $length, $width, $height, $parameters['wall_thickness_m']) as $wall) {
                $components[] = $wall;
                $items[] = ['list' => '/environment/instance/components', 'key' => 'id', 'value' => $wall, 'fields' => ['id', 'type', 'position', 'size', 'heading_deg', 'source']];
            }
        }

        $kinds = (array) $release['document']['object_kinds'];
        $source = ['objects' => [], 'architecture' => []];

        foreach ($location === null ? [] : (array) ($location['set_design']['architecture'] ?? []) as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $source['architecture'][] = $item['id'];
            }
        }

        foreach ($location === null ? [] : (array) ($location['set_design']['objects'] ?? []) as $object) {
            if (! is_array($object) || ($object['present'] ?? true) === false || ! is_string($object['id'] ?? null) || preg_match('/^[A-Z]{2}[0-9]{2,3}$/', $object['id']) !== 1) {
                continue;
            }

            $source['objects'][] = $object['id'];
            $footprint = $object['footprint'] ?? null;

            if (! is_array($footprint) || ! Moto3DCoordinates::finite($footprint['x_m'] ?? null) || ! Moto3DCoordinates::finite($footprint['y_m'] ?? null)
                || ! Moto3DCoordinates::finite($footprint['size_x_m'] ?? null) || ! Moto3DCoordinates::finite($footprint['size_y_m'] ?? null)) {
                $gaps[] = "Đồ vật {$object['id']} của địa điểm {$id} không có footprint — vị trí là giả định.";

                continue;
            }

            $world = Moto3DCoordinates::footprintToWorld($footprint);
            $objectHeight = $object['height_m']['value'] ?? null;
            $known = Moto3DCoordinates::finite($objectHeight) && $objectHeight > 0;
            $rule = self::namedRule($named, $object);
            $type = is_string($object['component_type'] ?? null) ? $object['component_type'] : ($rule['type'] ?? $kinds[(string) ($object['kind'] ?? '')] ?? 'obstacle');
            $name = (string) ($object['name'] ?? '');

            if (Moto3DCoordinates::finite($object['elevation_m'] ?? null)) {
                $world['center'][1] = (float) $object['elevation_m'];
            }

            if (! in_array($type, (array) $template['supports'], true)) {
                if ($rule !== null) {
                    $gaps[] = "Template {$template['template_id']} không dựng {$type}: {$object['id']} ({$name}) của địa điểm {$id} chỉ là vật cản, không có cơ cấu.";
                }

                [$type, $rule] = ['obstacle', null];
            }

            $size = [$world['size_x'], $known ? $objectHeight : 0, $world['size_z']];
            $heading = 0;
            $params = [];
            $fields = $known ? ['id', 'type', 'position', 'size', 'heading_deg', 'source'] : ['id', 'type', 'position', 'heading_deg', 'source'];

            if (Moto3DCoordinates::finite($object['heading_deg'] ?? null)) {
                $heading = (float) $object['heading_deg'];
                $size = in_array($heading, [90.0, 270.0], true) ? [$size[2], $size[1], $size[0]] : $size;
                $params = (array) ($object['component_params'] ?? []);
                $fields[] = 'params';
            } elseif ($rule !== null) {
                $facing = json_encode($object['facing'] ?? null, JSON_UNESCAPED_UNICODE);
                $heading = Moto3DCoordinates::compassDeg($object['facing'] ?? null);

                if ($heading === null) {
                    $gaps[] = "Hướng {$facing} của {$object['id']} ({$name}) không phải một hướng la bàn north/south/east/west — giả định quay về nam (0°).";
                    $assumptions[] = ['path' => "environment.instance.components.{$object['id']}.heading_deg", 'value' => 0, 'basis' => "Địa điểm {$id} không cho hướng la bàn của {$object['id']} (facing {$facing}); quay về nam (0°)."];
                }

                $heading ??= 0.0;
                $size = in_array($heading, [90.0, 270.0], true) ? [$size[2], $size[1], $size[0]] : $size;
                $params = (array) $rule['params'];

                if (isset($params['seat_kind'])) {
                    $params['seat_height_m'] = $rule['seat_height_m'] === null ? (float) $size[1] : min((float) $rule['seat_height_m'], (float) $size[1]);

                    if ($rule['seat_height_m'] !== null && $known) {
                        $assumptions[] = ['path' => "environment.instance.components.{$object['id']}.params.seat_height_m", 'value' => $params['seat_height_m'], 'basis' => "Địa điểm {$id} cho {$object['id']} ({$name}) cao {$size[1]} m tới đỉnh lưng ghế, không cho chiều cao mặt ngồi — lấy mặt ngồi mặc định của thư viện bối cảnh."];
                    }
                }

                if ($type === 'door') {
                    $assumptions[] = ['path' => "environment.instance.components.{$object['id']}.params.open_deg", 'value' => 0, 'basis' => "Địa điểm {$id} không nói cửa {$object['id']} ({$name}) mở bao nhiêu và bản lề bên nào — cửa đứng đóng, bản lề ở cạnh -X của cánh theo thư viện đạo cụ."];
                }

                $fields[] = 'params';
            }

            $row = self::component($object['id'], $type, $world['center'], $size, $heading, 'object', "locations/{$id}/set_design/objects/".(is_string($object['source_id'] ?? null) ? $object['source_id'] : $object['id']));
            $row['params'] = $params === [] ? $row['params'] : $params;
            $components[] = $row;
            $items[] = ['list' => '/environment/instance/components', 'key' => 'id', 'value' => $row, 'fields' => $fields];

            if (! $known) {
                $gaps[] = "Đồ vật {$object['id']} của địa điểm {$id} không cho chiều cao — chiều cao là giả định.";
            }

            if (is_string($object['support_kind'] ?? null) && $known) {
                $supports[$object['support_kind']][] = ['position' => [$world['center'][0], (float) $objectHeight, $world['center'][2]]];
            }
        }

        $zones = self::zones($location === null ? [] : (array) ($location['zones'] ?? []), $template);
        $environment = [
            'template_id' => (string) $template['template_id'],
            'template_version' => (string) $template['version'],
            'catalog_sha256' => $release['sha256'],
            'instance' => [
                'location_id' => $id,
                'background_id' => $backgroundId,
                'parameters' => $parameters,
                'components' => $components,
                'zones' => $zones,
                'lights' => [],
            ],
        ];
        $values = [];

        foreach (['template_id', 'template_version', 'catalog_sha256'] as $key) {
            $values['/environment/'.$key] = $environment[$key];
        }

        foreach (['location_id', 'background_id', 'parameters', 'zones'] as $key) {
            $values['/environment/instance/'.$key] = $environment['instance'][$key];
        }

        return ['environment' => $environment, 'fixed' => ['values' => $values, 'items' => $items], 'gaps' => $gaps, 'assumptions' => $assumptions, 'supports' => $supports, 'source' => $source];
    }

    /**
     * The set of a shot that pinned a floor plan: the view of that environment in the state of the background the shot
     * plays on, every value of it given by the approved numbers — nothing is filled in from a template.
     *
     * @param  array{pin: array<string, mixed>, background: ?string, manifest: array<string, mixed>, assumptions: list<string>}  $layout  MotoLocationLayout::ofShot()
     * @return array{environment: array<string, mixed>, fixed: array{values: array<string, mixed>, items: list<array<string, mixed>>}, gaps: list<string>, assumptions: list<array{path: string, value: mixed, basis: string}>, supports: array<string, list<array<string, mixed>>>, source: array{objects: list<string>, architecture: list<string>}} instance()
     */
    public static function layoutInstance(array $layout): array
    {
        $environment = MotoEnvironmentBuilder::view($layout['manifest'], $layout['background'], $layout['pin']);
        $components = $environment['instance']['components'];
        $values = [];

        foreach (['template_id', 'template_version', 'catalog_sha256', 'pin'] as $key) {
            $values['/environment/'.$key] = $environment[$key];
        }

        foreach (array_diff(array_keys($environment['instance']), ['components']) as $key) {
            $values['/environment/instance/'.$key] = $environment['instance'][$key];
        }

        $from = static fn (string $kind): array => array_values(array_column(array_filter($components, static fn (array $component): bool => $component['source']['kind'] === $kind), 'id'));

        return [
            'environment' => $environment,
            'fixed' => ['values' => $values, 'items' => array_map(static fn (array $component): array => ['list' => '/environment/instance/components', 'key' => 'id', 'value' => $component, 'fields' => ['id', 'type', 'position', 'size', 'heading_deg', 'params', 'source']], $components)],
            'gaps' => [],
            'assumptions' => array_map(static fn (string $basis): array => ['path' => 'environment.instance', 'value' => null, 'basis' => $basis], $layout['assumptions']),
            'supports' => [],
            'source' => ['objects' => $from('object'), 'architecture' => $from('architecture')],
        ];
    }

    /**
     * @param  string  $ref  an object of the set as a shot names it, object:LOC02/OB01
     * @param  array<string, mixed>  $environment  the environment block of a plan
     * @return ?string that object as the runtime names it, object:OB01; null when the block is not a floor plan of that place or the object does not stand in it
     */
    public static function builtObject(string $ref, array $environment): ?string
    {
        return preg_match('#^object:(LOC[0-9]{2,3})/([A-Z]{2}[0-9]{2,3})$#', $ref, $found) === 1 && ($environment['pin']['location'] ?? null) === $found[1]
            && in_array($found[2], array_column($environment['instance']['components'], 'id'), true) ? 'object:'.$found[2] : null;
    }

    /**
     * @param  array{pin: array<string, mixed>, background: ?string, manifest: array<string, mixed>}  $layout  the floor plan a shot pinned (MotoLocationLayout::ofShot())
     * @return array<string, string> every object that stands in it, as a shot names it (object:LOC02/OB01) and as the runtime does (object:OB01)
     */
    public static function floorPlanObjects(array $layout): array
    {
        $environment = MotoEnvironmentBuilder::view($layout['manifest'], $layout['background'], $layout['pin']);
        $objects = [];

        foreach ((array) $environment['instance']['components'] as $component) {
            $ref = 'object:'.$environment['pin']['location'].'/'.$component['id'];
            $built = self::builtObject($ref, $environment);

            if ($built !== null) {
                $objects[$ref] = $built;
            }
        }

        return $objects;
    }

    /**
     * @return list<array<string, mixed>> the four walls of a room of that size, each a component standing on the edge of its floor
     */
    public static function walls(string $location, float|int $length, float|int $width, float|int $height, float|int $thickness): array
    {
        $walls = [];

        foreach (self::WALLS as $wallId => [$alongX, $alongZ, $heading, $lengthwise]) {
            $walls[] = self::component($wallId, 'wall', [$length * $alongX, 0, -$width * $alongZ + 0], [$lengthwise ? $length : $width, $height, $thickness], $heading, 'dimensions', "locations/{$location}/dimensions");
        }

        return $walls;
    }

    /**
     * @param  list<mixed>  $zones  the zones of a location
     * @param  array<string, mixed>  $template
     * @return array{subject: list<array<string, mixed>>, camera: list<array<string, mixed>>, routes: list<array<string, mixed>>, obstacles: list<array<string, mixed>>} the zones with a footprint, by what the template takes their kind for, on the world floor
     */
    public static function zones(array $zones, array $template): array
    {
        $placed = ['subject' => [], 'camera' => [], 'routes' => [], 'obstacles' => []];

        foreach ($zones as $zone) {
            $footprint = is_array($zone) ? ($zone['footprint'] ?? null) : null;

            if (! is_array($footprint) || ! is_string($zone['id'] ?? null) || array_filter(['x_m', 'y_m', 'size_x_m', 'size_y_m'], static fn (string $key): bool => ! Moto3DCoordinates::finite($footprint[$key] ?? null)) !== []) {
                continue;
            }

            $world = Moto3DCoordinates::footprintToWorld($footprint);

            foreach ((array) $template['zones'] as $group => $zoneKinds) {
                if (in_array($zone['kind'] ?? null, (array) $zoneKinds, true)) {
                    $placed[$group][] = ['id' => $zone['id'], 'kind' => (string) $zone['kind'], 'center' => [$world['center'][0], $world['center'][2]], 'size' => [$world['size_x'], $world['size_z']]];
                }
            }
        }

        return $placed;
    }

    /**
     * @param  array<string, mixed>  $environment  the environment block of a plan
     * @return list<array{code: string, path: string, message: string}> what the catalogue does not hold of it: its template, version or hash, a component type the template does not build, a parameter the type does not take, ids used twice, a zone outside the floor
     */
    public static function problems(array $environment): array
    {
        $problems = [];
        $at = '/environment';
        try { $release = self::released($environment['catalog_sha256']); }
        catch (RuntimeException $e) { return [Moto3DStructure::problem('environment.catalog_changed', "{$at}/catalog_sha256", $e->getMessage())]; }
        $template = collect($release['document']['templates'])->firstWhere('template_id', $environment['template_id']);

        if ($template === null) {
            return [Moto3DStructure::problem('environment.template_unknown', "{$at}/template_id", "Thư viện bối cảnh 3D không có template {$environment['template_id']}.")];
        }

        if ($template['version'] !== $environment['template_version']) {
            $problems[] = Moto3DStructure::problem('environment.template_version', "{$at}/template_version", "Template {$template['template_id']} hiện ở bản {$template['version']}, kế hoạch ghim bản {$environment['template_version']}.");
        }

        if ($environment['catalog_sha256'] !== $release['sha256']) {
            $problems[] = Moto3DStructure::problem('environment.catalog_changed', "{$at}/catalog_sha256", 'Thư viện bối cảnh 3D đã đổi sau khi lập kế hoạch này — lập kế hoạch mới từ thư viện hiện hành.');
        }

        $catalogue = (array) $release['document']['components'];
        $instance = (array) $environment['instance'];
        $seen = [];
        $floor = null;

        foreach ((array) $instance['components'] as $index => $component) {
            $path = "{$at}/instance/components/{$index}";
            $id = (string) $component['id'];
            $type = (string) $component['type'];

            if (isset($seen[$id])) {
                $problems[] = Moto3DStructure::problem('environment.component_duplicate', "{$path}/id", "Thành phần {$id} có hai lần trong bối cảnh.");
            }

            $seen[$id] = true;

            if (($id === self::FLOOR) !== ($type === 'floor') || (isset(self::WALLS[$id]) && $type !== 'wall')) {
                $problems[] = Moto3DStructure::problem('environment.component_unsupported', "{$path}/type", "Thành phần {$id} không thể có loại {$type}: FLOOR là sàn duy nhất, WALL_S/E/N/W là tường.");
            }

            if ($type === 'floor') {
                $floor = $component;
            }

            if (! isset($catalogue[$type]) || ! in_array($type, (array) $template['supports'], true)) {
                $problems[] = Moto3DStructure::problem('environment.component_unsupported', "{$path}/type", "Template {$template['template_id']} không dựng loại thành phần {$type} (hỗ trợ: ".implode(', ', (array) $template['supports']).').');

                continue;
            }

            foreach ((array) $component['params'] as $name => $value) {
                $rule = $catalogue[$type]['params'][$name] ?? null;
                $fits = match ($rule['type'] ?? null) {
                    'number' => Moto3DCoordinates::finite($value) && $value >= $rule['min'] && $value <= $rule['max'],
                    'enum' => in_array($value, (array) $rule['values'], true),
                    'color' => $value === null || (is_string($value) && preg_match('/^#[0-9a-f]{6}$/', $value) === 1),
                    default => false,
                };

                if (! $fits) {
                    $problems[] = Moto3DStructure::problem('environment.param_invalid', "{$path}/params/{$name}", "Loại thành phần {$type} không nhận tham số {$name} với giá trị này.");
                }
            }
        }

        if ($floor === null) {
            $problems[] = Moto3DStructure::problem('environment.component_duplicate', "{$at}/instance/components", 'Bối cảnh phải có đúng một thành phần sàn (FLOOR).');

            return $problems;
        }

        if ($instance['parameters']['length_m'] === null || $instance['parameters']['width_m'] === null) {
            return $problems;
        }

        foreach ((array) $instance['zones'] as $group => $zones) {
            foreach ((array) $zones as $index => $zone) {
                foreach ([0 => 0, 1 => 2] as $axis => $floorAxis) {
                    $reach = (float) $floor['size'][$floorAxis] / 2 + self::ZONE_SLACK_M;

                    if (abs((float) $zone['center'][$axis] - (float) $floor['position'][$floorAxis]) + (float) $zone['size'][$axis] / 2 > $reach) {
                        $problems[] = Moto3DStructure::problem('environment.zone_outside', "{$at}/instance/zones/{$group}/{$index}", "Vùng {$zone['id']} vượt ra ngoài sàn của địa điểm.");

                        break;
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $environment
     * @param  array{objects: list<string>, architecture: list<string>}  $source  the ids of the approved location
     * @return list<array{code: string, path: string, message: string}> every component that names an object or an architecture item the approved location does not have
     */
    public static function sourceProblems(array $environment, array $source): array
    {
        $problems = [];

        foreach ((array) $environment['instance']['components'] as $index => $component) {
            $kind = (string) $component['source']['kind'];
            $known = match ($kind) {
                'object' => in_array($component['id'], $source['objects'], true),
                'architecture' => in_array($component['id'], $source['architecture'], true),
                'dimensions' => $component['id'] === self::FLOOR || isset(self::WALLS[$component['id']]),
                default => true,
            };

            if (! $known) {
                $problems[] = Moto3DStructure::problem('environment.source_unknown', "/environment/instance/components/{$index}/source", "Thành phần {$component['id']} khai nguồn {$kind} nhưng địa điểm đã duyệt không có mục đó.");
            }
        }

        return $problems;
    }

    /**
     * @param  list<float|int>  $position
     * @param  list<float|int>  $size
     * @return array<string, mixed>
     */
    public static function component(string $id, string $type, array $position, array $size, float|int $heading, string $sourceKind, string $sourcePath): array
    {
        return ['id' => $id, 'type' => $type, 'position' => array_values($position), 'size' => array_values($size), 'heading_deg' => $heading, 'params' => (object) [], 'source' => ['kind' => $sourceKind, 'path' => $sourcePath]];
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(string $file = self::FILE): array
    {
        if (isset(self::$loaded[$file])) {
            return self::$loaded[$file];
        }

        $content = file_get_contents(base_path($file));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Thư viện bối cảnh 3D ('.$file.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Thư viện bối cảnh 3D ('.$file.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded[$file] = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
