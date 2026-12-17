<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoContract;
use App\Video\Superyacht\Support\CanonicalJson;
use InvalidArgumentException;

/**
 * The environment of one place of a floor plan set, built once and shared by every background of it: the base set, what
 * each background changes, its lighting states and, for a moto-locations-v7 place, one camera per background; a place of
 * moto-locations-v8 has none, and its backgrounds carry the space their action needs (SOURCE_VERSION). Everything is read
 * from the numbers of the floor plan (MotoLocationPlanner::read()); no meaning is taken from a name or a sentence, and what
 * the plan does not give is recorded as an assumption. problems() is the one place the geometry of a floor plan is judged: the check of
 * the answer, the build and the approval all take it from here. Nothing here reads the database, a file of the project or
 * a provider.
 */
final class MotoEnvironmentBuilder
{
    public const VERSION = 'moto-environment-builder-v2';

    /** @var string the builder of a place without measured cameras (moto-locations-v8): the geometry of VERSION, and each background known by its state instead of a camera */
    public const SOURCE_VERSION = 'moto-environment-builder-v3';

    public const FORMAT = 'moto-environment-v1';

    /** @var list<string> the architecture that covers a whole side of a room */
    private const SURFACES = ['floor', 'ceiling', 'wall'];

    /** @var list<string> the architecture cut through its wall */
    private const OPENINGS = ['window', 'door', 'open_door', 'sectional_door', 'open_sectional_door', 'opening'];

    /** @var list<string> the terrain that rises above the ground */
    private const RELIEF = ['dunes', 'hills'];

    /** @var float metres an edge may pass another before it counts */
    private const SLACK_M = 0.05;

    /** @var float degrees a top, and what lies on it, may slope at most */
    private const TILT_MAX_DEG = 75.0;

    /** @var array{thick_m: float, tilt_deg: float, contact_m: float} what makes a prop a sheet on a sloped top: how thick it is at most, how far its slope may be from that of the top, and how far past the edge still counts as on it. How far the height it states may be from the top is SLACK_M */
    private const SHEET = ['thick_m' => 0.02, 'tilt_deg' => 1.0, 'contact_m' => 0.001];

    /** @var float metres in front of a door that stay free for a person and a trolley */
    private const DOOR_CLEAR_M = 0.9;

    /** @var float metres above the floor over which a hanging thing blocks nobody */
    private const HEADROOM_M = 2.0;

    /** @var float metres a wall and the box of what is set in it are thick */
    private const WALL_M = 0.1;

    /** @var list<string> what makes a camera the one it is; the rest of a camera row is read from these */
    private const CAMERA_KEYS = ['background_id', 'position', 'target', 'up', 'vfov_deg', 'frame', 'crop', 'action', 'horizon', 'landmarks', 'lighting_id'];

    /** @var list<string> what a plan or a Studio revision keeps of the pin its environment was taken from (environment.pin of Moto3DShotPlan-1.7.0); the state of the background is in the block itself */
    private const PLAN_PIN = ['location', 'environment_id', 'revision', 'manifest_sha256', 'camera_sha256', 'group_sha256'];

    /** @var array{camera_m: float, turn_deg: float, vfov_deg: float} how little two cameras of one place may differ before their plates are the same picture */
    private const TWIN = ['camera_m' => 0.5, 'turn_deg' => 10.0, 'vfov_deg' => 8.0];

    /** @param array<string, mixed> $place a location as MotoLocationPlanner reads it @return string the builder its environments are made by, told by the format the reader gave the place */
    public static function versionFor(array $place): string
    {
        return ($place['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V8 ? self::SOURCE_VERSION : self::VERSION;
    }

    /** @return bool whether an environment of that builder has one camera per background; never told by whether its list of cameras is empty */
    public static function hasCameras(string $builderVersion): bool
    {
        return $builderVersion !== self::SOURCE_VERSION;
    }

    /**
     * @param  array<string, mixed>  $place  a location as MotoLocationPlanner reads it
     * @param  list<array<string, mixed>>  $backgrounds  the backgrounds of that location
     * @param  array{plate: string, delivery: string}  $frame
     * @return list<array{code: string, path: string, message: string, blocking: bool}> what of the floor plan and its cameras cannot be built or seen as stated, each with the path of the value, the value and what to do; a problem that only deserves a look is not blocking
     */
    public static function problems(array $place, array $backgrounds, array $frame): array
    {
        [$base, $states] = self::states($place, $backgrounds);

        return self::problemsIn($place, $backgrounds, $frame, $base, $states);
    }

    /**
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $base  the first of states()
     * @param  list<array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}>  $states  the second of states(); each is given what its camera sees, for camera() to read and not to look again
     * @return list<array{code: string, path: string, message: string, blocking: bool}> problems() over states that are already read
     */
    private static function problemsIn(array $place, array $backgrounds, array $frame, array $base, array &$states): array
    {
        $found = [];
        $cameras = self::hasCameras(self::versionFor($place));
        $add = static function (bool $blocking, string $code, string $path, string $message) use (&$found, $cameras): void {
            // The two formats name two of the fields differently; a path is the one of the answer the reader has.
            $path = $cameras ? $path : str_replace(['.dimensions_m', '.box_m'], ['.dimensions', ''], $path);
            $found[] = ['code' => $code, 'path' => $path, 'message' => "{$path}: {$message}", 'blocking' => $blocking];
        };
        $id = (string) $place['id'];

        if (! self::sized($place, $add)) {
            return $found;
        }

        self::zoneProblems($place, $add);
        self::architectureProblems($place, $add);
        self::terrainProblems($place, $add);
        self::lightProblems($place, $add);
        self::objectProblems($place, $base, "{$id}.objects", array_column($base['objects'], 'id'), $add);

        if ($place['terrain'] === [] && $place['set_design']['items'] === [] && $place['set_design']['objects'] === []) {
            $add(true, 'place_empty', $id, 'không có kiến trúc, địa hình hay vật thể nào — chỉ dựng được sàn trống. Cần mô tả mặt bằng của nơi này.');
        }

        foreach ($backgrounds as $index => $background) {
            self::backgroundProblems($place, $background, $frame, $base, $states[$index], $add);
        }

        if ($cameras) {
            self::twinProblems($place, $backgrounds, $frame, $add);
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $place  a location as MotoLocationPlanner reads it
     * @param  list<array<string, mixed>>  $backgrounds  the backgrounds of that location
     * @param  array{plate: string, delivery: string}  $frame
     * @param  string  $contentHash  the hash of the location text the place was read from
     * @param  ?array{length: float, width: float, height: float}  $subject  the size of the finished motorcycle the run pinned, drawn by the viewer as a hull and never a thing of the set
     * @return array{manifest: array<string, mixed>, manifest_sha256: string, cameras: array<string, array<string, mixed>>, assumptions: list<string>, issues: list<array{code: string, path: string, message: string, blocking: bool}>, blocked: bool, source_sha256: string, catalog_sha256: string, builder_version: string} one manifest of the place — never one per background — with the camera of each background by its id, none for a place without cameras; blocked when a problem holds it back, its manifest then empty
     */
    public static function build(array $place, array $backgrounds, array $frame, string $contentHash, ?array $subject = null): array
    {
        $release = Moto3DEnvironmentCatalog::layoutRelease();
        $version = self::versionFor($place);
        $cameras = self::hasCameras($version);
        [$stands, $states] = self::states($place, $backgrounds);
        $issues = self::problemsIn($place, $backgrounds, $frame, $stands, $states);
        $result = [
            'manifest' => [], 'manifest_sha256' => '', 'cameras' => [], 'assumptions' => array_values(array_map('strval', $place['assumptions'])), 'issues' => $issues, 'blocked' => true,
            'source_sha256' => self::sourceHash($place, $backgrounds, $frame, $contentHash, $subject), 'catalog_sha256' => $release['sha256'], 'builder_version' => $version,
        ];

        if (self::blocking($issues)) {
            return $result;
        }

        $template = Moto3DEnvironmentCatalog::choose($place, $release['document']);
        $size = array_map(static fn (array $axis): ?float => $axis['value'], $place['dimensions']);
        $parameters = [...$size, 'wall_thickness_m' => self::WALL_M];
        $base = array_column($stands['objects'], null, 'id');
        $manifest = [
            'format' => self::FORMAT,
            'builder_version' => $version,
            'location_key' => (string) $place['id'],
            'template_id' => (string) $template['template_id'],
            'template_version' => (string) $template['version'],
            'catalog_sha256' => $release['sha256'],
            'setting' => $place['setting'],
            'parameters' => $parameters,
            'subject_size_m' => $subject,
            'labels' => array_column($place['set_design']['objects'], 'name', 'id'),
            'components' => self::components($place, $stands, $release['document'], $result['assumptions']),
            'openings' => self::openings($place),
            'structure' => self::structure($place),
            'terrain' => self::terrain($place),
            'zones' => Moto3DEnvironmentCatalog::zones($place['zones'], $template),
            'lighting' => array_combine(array_column($place['lighting_states'], 'id'), array_map(static fn (array $light): array => self::lighting($place, $light), $place['lighting_states'])),
            'backgrounds' => [],
        ];

        foreach ($backgrounds as $index => $background) {
            $changed = [];
            $absent = [];

            foreach ($states[$index]['objects'] as $object) {
                $lies = $states[$index]['geometry'][$object['id']] ?? null;

                // A sheet is built again too where only the desk under it is moved or away.
                if (! $object['present']) {
                    $absent[] = $object['id'];
                } elseif ($object != $base[$object['id']] || $lies != ($stands['geometry'][$object['id']] ?? null)) {
                    $changed[] = self::objectComponent($place, $object, $lies, $release['document']);
                }
            }

            $manifest['backgrounds'][$background['id']] = ['lighting_id' => $background['lighting_id'], 'objects' => $changed, 'absent' => $absent]
                + ($cameras ? [] : ['action_space' => self::actionBox($background['action_space']), 'landmarks' => array_values($background['landmarks'])]);

            if ($cameras) {
                $result['cameras'][$background['id']] = self::camera($place, $background, $frame, $states[$index]);
            }
        }

        ksort($manifest['backgrounds']);
        ksort($result['cameras']);

        foreach (array_keys($manifest['backgrounds']) as $backgroundId) {
            foreach (Moto3DEnvironmentCatalog::problems(self::view($manifest, (string) $backgroundId)) as $problem) {
                $result['issues'][] = ['code' => $problem['code'], 'path' => "{$backgroundId}{$problem['path']}", 'message' => "{$backgroundId}: {$problem['message']}", 'blocking' => true];
            }
        }

        if (self::blocking($result['issues'])) {
            return ['cameras' => []] + $result;
        }

        return ['manifest' => $manifest, 'manifest_sha256' => CanonicalJson::hash($manifest), 'blocked' => false] + $result;
    }

    /**
     * @param  array<string, mixed>  $manifest  the manifest of build()
     * @param  ?string  $backgroundId  the background whose state is asked for, null for the base set
     * @param  ?array<string, mixed>  $pin  what names the approved environment it is taken from, kept in a shot plan and in a Studio revision
     * @return array<string, mixed> the environment block the 3D engine builds: the shared set with the changes and the light of that background applied on a copy
     */
    public static function view(array $manifest, ?string $backgroundId, ?array $pin = null): array
    {
        $state = $backgroundId === null ? null : ($manifest['backgrounds'][$backgroundId] ?? throw new InvalidArgumentException("Bản dựng {$manifest['location_key']} không có ảnh nền {$backgroundId}."));
        $light = $manifest['lighting'][$state['lighting_id'] ?? array_key_first($manifest['lighting'])] ?? ['lights' => [], 'on' => []];
        $changed = array_column($state['objects'] ?? [], null, 'id');
        $components = [];

        foreach ($manifest['components'] as $component) {
            if (! in_array($component['id'], $state['absent'] ?? [], true)) {
                $components[$component['id']] = $changed[$component['id']] ?? $component;
            }
        }

        $components = array_map(static function (array $component) use ($light): array {
            $switch = ['lamp' => 'on', 'window' => 'lit'][$component['type']] ?? null;

            return $switch === null ? $component : array_replace($component, ['params' => [...$component['params'], $switch => in_array($component['id'], $light['on'], true)]]);
        }, array_values($components + $changed));

        return [
            'template_id' => $manifest['template_id'],
            'template_version' => $manifest['template_version'],
            'catalog_sha256' => $manifest['catalog_sha256'],
        ] + ($pin === null ? [] : ['pin' => array_intersect_key($pin, array_flip(self::PLAN_PIN))]) + [
            'instance' => [
                'location_id' => $manifest['location_key'],
                'background_id' => $backgroundId,
                'parameters' => $manifest['parameters'],
                'components' => $components,
                'zones' => $manifest['zones'],
                'lights' => $light['lights'],
                'openings' => $manifest['openings'],
                'structure' => $manifest['structure'],
                'terrain' => $manifest['terrain'],
            ],
        ];
    }

    /**
     * Where the motorcycle stands in a background: the middle of the zone its use names when that zone is made for the
     * subject, else the middle of the action space its plate leaves room for; in an environment without cameras the space
     * the background keeps for its action, else the zone its use names. On the top of the platform or lift below that
     * point, and along what carries it — the road it is on, or the longer side of the platform.
     *
     * @param  array<string, mixed>  $manifest  the manifest of build()
     * @param  ?array<string, mixed>  $camera  the camera of the background, null for a use without a plate and in an environment without cameras
     * @param  ?string  $backgroundId  the background of the use, null for one without a plate
     * @return ?array{position: list<float>, axis: ?string, bearing_deg: ?float} axis x runs east-west, y north-south, null when nothing under the point has a direction; bearing_deg is the way the camera of the plate looks, null without one; null when neither the zone nor the background says where
     */
    public static function stand(array $manifest, ?array $camera, ?string $zoneId, ?string $backgroundId = null): ?array
    {
        $zone = array_column(array_merge(...array_values($manifest['zones'])), null, 'id')[$zoneId] ?? null;
        $middle = static fn (array $box): array => [($box['min'][0] + $box['max'][0]) / 2, ($box['min'][2] + $box['max'][2]) / 2];
        $space = $manifest['backgrounds'][$backgroundId ?? '']['action_space'] ?? null;
        $at = match (true) {
            $space !== null => $middle($space),
            ($zone['kind'] ?? null) === 'subject' => $zone['center'],
            $camera !== null => $middle($camera['action']),
            $zone !== null && $zone['kind'] !== 'blocked' && ! self::hasCameras($manifest['builder_version']) => $zone['center'],
            default => null,
        };

        if ($at === null) {
            return null;
        }

        $bearing = $camera === null ? null : round(Moto3DCoordinates::directionToAzimuth([$camera['target'][0] - $camera['position'][0], 0.0, $camera['target'][2] - $camera['position'][2]]), 4);
        $stand = static fn (float $height, ?string $axis): array => ['position' => [round($at[0], 6), round($height, 6), round($at[1], 6)], 'axis' => $axis, 'bearing_deg' => $bearing];
        $under = static fn (array $center, array $size): bool => abs($at[0] - $center[0]) <= $size[0] / 2 && abs($at[1] - $center[1]) <= $size[1] / 2;

        foreach ($manifest['components'] as $component) {
            $turned = in_array((int) $component['heading_deg'], [90, 270], true);
            $size = [$component['size'][$turned ? 2 : 0], $component['size'][$turned ? 0 : 2]];

            if ($component['type'] === 'lift' && $under([$component['position'][0], $component['position'][2]], $size)) {
                return $stand($component['position'][1] + $component['size'][1], $size[0] >= $size[1] ? 'x' : 'y');
            }
        }

        foreach ($manifest['terrain'] as $strip) {
            if (in_array($strip['kind'], ['road', 'shoulder'], true) && $under($strip['center'], $strip['size'])) {
                return $stand(0.0, $strip['runs'] === 'east-west' ? 'x' : 'y');
            }
        }

        return $stand(0.0, null);
    }

    /**
     * @return string what a build of the place is made from: the text, the place with its backgrounds, states and cameras, the frame, the size of the subject, the catalogue and the builder; a build of the same source is the same environment. Without cameras nothing but the place, the state of each background and the space its action needs reaches the build, so a viewpoint, a composition or a frame that changes leaves the source as it is
     */
    public static function sourceHash(array $place, array $backgrounds, array $frame, string $contentHash, ?array $subject = null): string
    {
        $backgrounds = array_column($backgrounds, null, 'id');
        ksort($backgrounds);

        if (! self::hasCameras(self::versionFor($place))) {
            return CanonicalJson::hash([
                'builder_version' => self::SOURCE_VERSION,
                'catalog_sha256' => Moto3DEnvironmentCatalog::layoutRelease()['sha256'],
                'subject_size_m' => $subject,
                'seed' => self::seed($place),
                'location' => $place,
                'backgrounds' => array_map(static fn (array $background): array => array_intersect_key($background, array_flip(['id', 'lighting_id', 'set_state', 'action_space', 'landmarks'])), array_values($backgrounds)),
            ]);
        }

        return CanonicalJson::hash([
            'builder_version' => self::VERSION,
            'catalog_sha256' => Moto3DEnvironmentCatalog::layoutRelease()['sha256'],
            'content_hash' => $contentHash,
            'frame' => $frame,
            'subject_size_m' => $subject,
            'seed' => self::seed($place),
            'location' => $place,
            'backgrounds' => array_values($backgrounds),
        ]);
    }

    /** @param array<string, mixed> $camera a camera of build() @return string the hash it is pinned by */
    public static function cameraHash(array $camera): string
    {
        return CanonicalJson::hash(array_intersect_key($camera, array_flip(self::CAMERA_KEYS)));
    }

    /**
     * @param  array<string, mixed>  $manifest  a manifest of build() without cameras
     * @return ?string the hash a background is pinned by: its id, the place it belongs to, its light, what stands, moves or is away in it, the space of its action and what marks it; null for a background the manifest does not hold
     */
    public static function backgroundHash(array $manifest, string $backgroundId): ?string
    {
        $state = $manifest['backgrounds'][$backgroundId] ?? null;

        return $state === null ? null : CanonicalJson::hash(['location_key' => $manifest['location_key'] ?? null, 'background_id' => $backgroundId, 'state' => $state, 'light' => $manifest['lighting'][$state['lighting_id'] ?? ''] ?? null]);
    }

    /**
     * @param  array<string, mixed>  $manifest  a manifest as it is stored
     * @param  string  $location  the place the row of it is kept for
     * @return bool whether a manifest without cameras is of that place and holds the whole state of every background: a light it has, what changes and what is away, the space of its action and its landmarks
     */
    public static function wholeStates(array $manifest, string $location): bool
    {
        if (($manifest['builder_version'] ?? null) !== self::SOURCE_VERSION || ($manifest['location_key'] ?? null) !== $location || ! is_array($manifest['backgrounds'] ?? null)) {
            return false;
        }

        foreach ($manifest['backgrounds'] as $state) {
            if (! is_array($state) || ! isset($manifest['lighting'][$state['lighting_id'] ?? '']) || array_filter(['objects', 'absent', 'landmarks'], static fn (string $key): bool => ! is_array($state[$key] ?? null)) !== []
                || count($state['action_space']['min'] ?? []) !== 3 || count($state['action_space']['max'] ?? []) !== 3) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array{blocking: bool}> $issues @return bool whether a problem keeps the environment from being used */
    public static function blocking(array $issues): bool
    {
        return array_filter($issues, static fn (array $issue): bool => $issue['blocking']) !== [];
    }

    /**
     * @param  ?array<string, mixed>  $lies  its row of resolveObjectGeometry(), null for what stands as its own box says
     * @return array{min: list<float>, max: list<float>, sheet?: array{support_id: string, corners: list<list<float>>}} the world box an object stands in; for a sheet on a slope the one around it, with the sheet itself
     */
    public static function objectBox(array $object, ?array $lies = null): array
    {
        if (($lies['support_id'] ?? null) === null) {
            return MotoEnvironmentView::boxOf($object['footprint'], $object['base_m'], $object['base_m'] + $object['height_m']['value']);
        }

        $box = self::around($lies['corners']);
        $box['max'][1] += $object['height_m']['value'];

        return $box + ['sheet' => ['support_id' => $lies['support_id'], 'corners' => $lies['corners']]];
    }

    /** @return array{min: list<float>, max: list<float>} the world box of an architecture item: on its wall, or a frame across the room from it */
    public static function itemBox(array $place, array $item): array
    {
        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];
        $height = $place['dimensions']['height_m']['value'] ?? 0.0;
        $alongX = in_array($item['wall'], ['north', 'south'], true);
        $surface = in_array($item['kind'], self::SURFACES, true);

        if ($item['kind'] === 'floor' || $item['kind'] === 'ceiling') {
            return MotoEnvironmentView::boxOf(['x_m' => 0, 'y_m' => 0, 'size_x_m' => $length, 'size_y_m' => $width], $item['kind'] === 'floor' ? 0.0 : $height, $item['kind'] === 'floor' ? 0.0 : $height);
        }

        $from = $surface ? 0.0 : $item['offset_m'];
        $along = $surface ? ($alongX ? $length : $width) : $item['width_m'];
        $depth = match ($item['kind']) {
            'portal_frame' => $alongX ? $width : $length,
            'column' => $item['width_m'],
            default => 2 * self::WALL_M,
        };
        // What spans or stands in the room starts at its wall; what is set in a wall straddles it.
        $inward = in_array($item['kind'], ['portal_frame', 'column'], true) ? 0.0 : self::WALL_M;
        $edge = in_array($item['wall'], ['north', 'east'], true) ? ($alongX ? $width : $length) - $depth + $inward : -$inward;
        $bottom = $surface ? 0.0 : $item['sill_m'];

        return MotoEnvironmentView::boxOf(
            $alongX ? ['x_m' => $from, 'y_m' => $edge, 'size_x_m' => $along, 'size_y_m' => $depth] : ['x_m' => $edge, 'y_m' => $from, 'size_x_m' => $depth, 'size_y_m' => $along],
            $bottom,
            $bottom + ($surface ? $height : $item['height_m']),
        );
    }

    /** @param array{min: list<float>, max: list<float>} $box @return list<float> */
    public static function center(array $box): array
    {
        return [($box['min'][0] + $box['max'][0]) / 2, ($box['min'][1] + $box['max'][1]) / 2, ($box['min'][2] + $box['max'][2]) / 2];
    }

    /** @return ?array<string, mixed> the architecture item that gives floor, ceiling or wall_<side> its material */
    public static function surfaceItem(array $place, string $surface): ?array
    {
        foreach ($place['set_design']['items'] as $item) {
            if ($item['kind'] === $surface || ($item['kind'] === 'wall' && "wall_{$item['wall']}" === $surface)) {
                return $item;
            }
        }

        return null;
    }

    /** @return ?array{center: list<float>, name: string} where a source of light stands and what it is called, null for an id the place does not have */
    public static function sourceOf(array $place, string $id): ?array
    {
        $item = array_column($place['set_design']['items'], null, 'id')[$id] ?? null;

        if ($item !== null) {
            return ['center' => self::center(self::itemBox($place, $item)), 'name' => str_replace('_', ' ', $item['kind'])];
        }

        $object = array_column($place['set_design']['objects'], null, 'id')[$id] ?? null;

        return $object === null ? null : ['center' => self::center(self::objectBox($object)), 'name' => (string) $object['name']];
    }

    /**
     * @return list<array<string, mixed>> every object of the place as it stands in the background: its base state with the change of the background applied to a copy
     */
    public static function objectsIn(array $place, array $background): array
    {
        $changes = array_column($background['set_state']['changes'], null, 'ref');

        return array_map(static function (array $object) use ($changes, $background): array {
            $change = $changes[$object['id']] ?? null;

            return $change === null ? $object : [
                ...$object,
                ...array_filter(['zone' => $change['zone'], 'position' => $change['position'], 'condition' => $change['condition']], static fn (string $text): bool => $text !== ''),
                ...array_filter(['footprint' => $background['set_state']['moves'][$object['id']] ?? null]),
                'present' => $change['present'],
            ];
        }, $place['set_design']['objects']);
    }

    /**
     * @param  list<array<string, mixed>>  $backgrounds
     * @return array{0: array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}, 1: list<array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}>} the objects of the place, its sloped tops and how its sheets lie on them, read once for every check and for the build: in the base state, and in each background by its index; a background that changes nothing is the base state
     */
    private static function states(array $place, array $backgrounds): array
    {
        $catalog = Moto3DEnvironmentCatalog::layoutRelease()['document'];
        $read = static function (array $objects) use ($catalog): array {
            $tops = self::slopedTops($objects, $catalog);

            return ['objects' => $objects, 'tops' => $tops, 'geometry' => self::resolveObjectGeometry($objects, $tops)];
        };
        $base = $read($place['set_design']['objects']);

        return [$base, array_map(static function (array $background) use ($place, $base, $read): array {
            $objects = self::objectsIn($place, $background);

            return $objects === $base['objects'] ? $base : $read($objects);
        }, $backgrounds)];
    }

    /**
     * @param  list<array<string, mixed>>  $objects  the objects as they stand in one state
     * @param  array<string, mixed>  $catalog  the document of the release the place is built with
     * @return array<string, array<string, mixed>> the tops that are built sloped, by id: pose() of the table with its tilt_deg and the slope of it
     */
    private static function slopedTops(array $objects, array $catalog): array
    {
        $tops = [];

        foreach ($objects as $object) {
            // The tray of a cart is built level whatever the answer says.
            if ($object['present'] && $object['tilt_deg'] > 0 && $object['tilt_deg'] <= self::TILT_MAX_DEG
                && ($catalog['object_kinds'][$object['kind']] ?? null) === 'table' && ($catalog['kind_params'][$object['kind']]['style'] ?? null) !== 'cart') {
                $tops[$object['id']] = self::pose($object) + ['tilt_deg' => $object['tilt_deg'], 'slope' => Moto3DCoordinates::sinCosDeg($object['tilt_deg'])];
            }
        }

        return $tops;
    }

    /**
     * How the sheets of one state lie on the sloped tops of it. A box says one base height and a slope has many, so a thin
     * prop that surely lies on one sloped top takes its height and its slope from that top, and everything that needs to
     * know where it is takes it from here. A level top gives no row: on it the box of the answer is already exact.
     *
     * @param  list<array<string, mixed>>  $objects  the objects as they stand in that state
     * @param  array<string, array<string, mixed>>  $tops  slopedTops() of the same state
     * @return array<string, array{support_id: ?string, tops?: list<string>, position?: list<float>, heading_deg?: float, tilt_deg?: float, corners?: list<list<float>>, on?: array<string, mixed>}> by the id of a sheet: the top it lies on, the middle and the corners of its underside in the world, its heading and its slope; support_id null, with the tops it would fit, when there is more than one
     */
    private static function resolveObjectGeometry(array $objects, array $tops): array
    {
        if ($tops === []) {
            return [];
        }

        $sheets = array_filter($objects, static fn (array $object): bool => $object['present'] && $object['kind'] === 'prop' && $object['height_m']['value'] <= self::SHEET['thick_m']);
        usort($sheets, static fn (array $a, array $b): int => $a['base_m'] <=> $b['base_m']);
        $geometry = [];

        foreach ($sheets as $sheet) {
            $on = self::resolveSupportingSurface($sheet, $tops);

            if ($on !== null) {
                $geometry[$sheet['id']] = $on['support_id'] === null ? $on : self::resolveSupportedTransform($sheet, $on, $geometry);
            }
        }

        return $geometry;
    }

    /**
     * @param  array<string, mixed>  $object  a thin prop
     * @param  array<string, array<string, mixed>>  $tops  the sloped tops of the same state, by id
     * @return ?array{support_id: ?string, tops?: list<string>, top?: array<string, mixed>, along_m?: float, down_m?: float} the one top it lies on and where on it, from the middle of the top along its width and down its slope; support_id null with the ids when it fits more than one; null when it fits none, being of another slope or side, not at the height the top has there, or not whole on it
     */
    private static function resolveSupportingSurface(array $object, array $tops): ?array
    {
        $pose = self::pose($object);
        $fits = [];

        foreach ($tops as $id => $top) {
            if ($pose['heading_deg'] !== $top['heading_deg'] || abs($object['tilt_deg'] - $top['tilt_deg']) > self::SHEET['tilt_deg']) {
                continue;
            }

            $turn = Moto3DCoordinates::sinCosDeg($top['heading_deg']);
            [$x, $z] = [$pose['position'][0] - $top['position'][0], $pose['position'][2] - $top['position'][2]];
            $along = $x * $turn['cos'] - $z * $turn['sin'];
            $down = ($x * $turn['sin'] + $z * $turn['cos']) / $top['slope']['cos'];
            $height = $top['position'][1] + $top['size'][1] - $down * $top['slope']['sin'];

            // Both are turned the same way: all four corners are on the top when the sheet reaches no further than it does.
            if (abs($object['base_m'] - $height) <= self::SLACK_M
                && abs($along) + $pose['size'][0] / 2 <= $top['size'][0] / 2 + self::SHEET['contact_m']
                && abs($down) + $pose['size'][2] / 2 <= $top['size'][2] / 2 + self::SHEET['contact_m']) {
                $fits[$id] = ['support_id' => $id, 'top' => $top, 'along_m' => $along, 'down_m' => $down];
            }
        }

        return match (count($fits)) {
            0 => null,
            1 => reset($fits),
            default => ['support_id' => null, 'tops' => array_keys($fits)],
        };
    }

    /**
     * @param  array<string, mixed>  $object  the sheet
     * @param  array<string, mixed>  $on  resolveSupportingSurface() of it
     * @param  array<string, array<string, mixed>>  $laid  the sheets of that state that are already laid, the lower ones first: one that lies over another lies on that one, not in it
     * @return array{support_id: string, position: list<float>, heading_deg: float, tilt_deg: float, corners: list<list<float>>, on: array<string, mixed>} its underside in the world, as the 3D engine turns a top about the middle of its depth, the front edge (+Z) lower; on: its place on the top, how far off it its upper side is, and the top itself
     */
    private static function resolveSupportedTransform(array $object, array $on, array $laid): array
    {
        ['support_id' => $support, 'top' => $top, 'along_m' => $along, 'down_m' => $down] = $on;
        [$width, $thick, $depth] = self::pose($object)['size'];
        $off = 0.0;

        foreach ($laid as $under) {
            if ($under['support_id'] === $support && abs($along - $under['on']['along_m']) < ($width + $under['on']['width_m']) / 2 && abs($down - $under['on']['down_m']) < ($depth + $under['on']['depth_m']) / 2) {
                $off = max($off, $under['on']['upper_m']);
            }
        }

        $slope = $top['slope'];
        $turn = Moto3DCoordinates::sinCosDeg($top['heading_deg']);
        $world = static function (float $x, float $z) use ($top, $slope, $turn, $off): array {
            $level = $z * $slope['cos'] + $off * $slope['sin'];

            return array_map(static fn (float $value): float => round($value, 6) + 0.0, [
                $top['position'][0] + $x * $turn['cos'] + $level * $turn['sin'],
                $top['position'][1] + $top['size'][1] - $z * $slope['sin'] + $off * $slope['cos'],
                $top['position'][2] - $x * $turn['sin'] + $level * $turn['cos'],
            ]);
        };

        return [
            'support_id' => $support,
            'position' => $world($along, $down),
            'heading_deg' => $top['heading_deg'],
            'tilt_deg' => $top['tilt_deg'],
            'corners' => array_map(static fn (array $side): array => $world($along + $side[0] * $width / 2, $down + $side[1] * $depth / 2), [[-1, -1], [1, -1], [1, 1], [-1, 1]]),
            'on' => ['top' => $top, 'along_m' => $along, 'down_m' => $down, 'width_m' => $width, 'depth_m' => $depth, 'upper_m' => $off + $thick],
        ];
    }

    /** @return array{position: list<float>, size: list<float>, heading_deg: float} an object turned to its facing: the middle of its underside, and its own width, height and depth read once along its front */
    private static function pose(array $object): array
    {
        $world = Moto3DCoordinates::footprintToWorld($object['footprint']);
        $heading = Moto3DCoordinates::compassDeg($object['facing']) ?? 0.0;
        $turned = in_array($heading, [90.0, 270.0], true);

        return [
            'position' => [$world['center'][0], $object['base_m'], $world['center'][2]],
            'size' => [$turned ? $world['size_z'] : $world['size_x'], $object['height_m']['value'], $turned ? $world['size_x'] : $world['size_z']],
            'heading_deg' => $heading,
        ];
    }

    /** @param list<list<float>> $points @return array{min: list<float>, max: list<float>} the world box around them */
    private static function around(array $points): array
    {
        return ['min' => array_map(min(...), ...$points), 'max' => array_map(max(...), ...$points)];
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function sized(array $place, \Closure $add): bool
    {
        $good = true;

        foreach ($place['dimensions'] as $axis => $size) {
            if ($size['value'] !== null && ! ($size['value'] > 0.5 && $size['value'] <= 1000)) {
                $add(true, 'size_invalid', "{$place['id']}.dimensions_m.{$axis}", self::n($size['value']).' m không dùng được. Cần một số từ trên 0,5 đến 1000 m.');
                $good = false;
            }
        }

        return $good;
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function zoneProblems(array $place, \Closure $add): void
    {
        foreach ($place['zones'] as $zone) {
            $path = "{$place['id']}.zones.{$zone['id']}";

            if (($outside = self::outside($place, $zone['footprint'])) !== null) {
                $add(true, 'zone_outside', $path, "{$outside}. Đặt vùng nằm trong kích thước của địa điểm.");
            }
        }
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function architectureProblems(array $place, \Closure $add): void
    {
        $seen = [];
        $holes = [];
        $room = $place['setting'] === 'interior';

        foreach ($place['set_design']['items'] as $item) {
            $path = "{$place['id']}.architecture.{$item['id']}";

            if (preg_match('/^AR\d{2,3}$/', $item['id']) !== 1 || isset($seen[$item['id']])) {
                $add(true, 'architecture_id', $path, 'mã kiến trúc phải theo AR01, AR02, … và chỉ dùng một lần.');
            }

            $seen[$item['id']] = true;
            self::surfaceNote($item['surface'], $path, $add);

            if ($item['kind'] === 'floor') {
                continue;
            }

            if (! $room) {
                $add(true, 'architecture_open_place', $path, "{$item['kind']} cần một căn phòng, còn nơi này là {$place['setting']}. Đổi setting thành interior hoặc mô tả bằng objects và terrain.");

                continue;
            }

            if ($item['kind'] === 'ceiling') {
                continue;
            }

            if ($item['wall'] === 'none') {
                $add(true, 'architecture_wall', $path, "{$item['kind']} phải nêu tường north, south, east hoặc west.");

                continue;
            }

            if ($item['kind'] === 'wall') {
                continue;
            }

            $along = in_array($item['wall'], ['north', 'south'], true) ? $place['dimensions']['length_m']['value'] : $place['dimensions']['width_m']['value'];
            $height = $place['dimensions']['height_m']['value'];

            if ($item['width_m'] <= 0 || $item['height_m'] <= 0 || $item['offset_m'] < 0 || $item['sill_m'] < 0) {
                $add(true, 'architecture_size', $path, 'cần rộng và cao lớn hơn 0, khoảng cách và cao độ đáy không âm; đang có rộng '.self::n($item['width_m']).', cao '.self::n($item['height_m']).', cách đầu tường '.self::n($item['offset_m']).', đáy '.self::n($item['sill_m']).' m.');

                continue;
            }

            if ($item['offset_m'] + $item['width_m'] > $along + self::SLACK_M || $item['sill_m'] + $item['height_m'] > $height + self::SLACK_M) {
                $add(true, 'architecture_outside', $path, 'tới '.self::n($item['offset_m'] + $item['width_m']).' m dọc tường và '.self::n($item['sill_m'] + $item['height_m'])." m cao, vượt tường {$item['wall']} dài ".self::n($along).' m, cao '.self::n($height).' m. Thu nhỏ hoặc dời vào trong tường.');
            }

            if (! in_array($item['kind'], self::OPENINGS, true)) {
                continue;
            }

            foreach ($holes[$item['wall']] ?? [] as $other) {
                if (min($item['offset_m'] + $item['width_m'], $other['offset_m'] + $other['width_m']) - max($item['offset_m'], $other['offset_m']) > self::SLACK_M
                    && min($item['sill_m'] + $item['height_m'], $other['sill_m'] + $other['height_m']) - max($item['sill_m'], $other['sill_m']) > self::SLACK_M) {
                    $add(true, 'architecture_overlap', $path, "chồng lên {$other['id']} trên tường {$item['wall']}. Dời một trong hai.");
                }
            }

            $holes[$item['wall']][] = $item;
        }
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function terrainProblems(array $place, \Closure $add): void
    {
        $seen = [];

        if ($place['setting'] === 'interior' && $place['terrain'] !== []) {
            $add(true, 'terrain_indoor', "{$place['id']}.terrain", 'nơi interior không có địa hình. Để terrain là [] hoặc đổi setting.');

            return;
        }

        foreach ($place['terrain'] as $strip) {
            $path = "{$place['id']}.terrain.{$strip['id']}";
            $print = $strip['footprint'];
            $along = $strip['runs'] === 'east-west' ? $print['size_x_m'] : $print['size_y_m'];
            $across = $strip['runs'] === 'east-west' ? $print['size_y_m'] : $print['size_x_m'];

            if (preg_match('/^TR\d{2,3}$/', $strip['id']) !== 1 || isset($seen[$strip['id']])) {
                $add(true, 'terrain_id', $path, 'mã địa hình phải theo TR01, TR02, … và chỉ dùng một lần.');
            }

            $seen[$strip['id']] = true;
            self::surfaceNote($strip['surface'], $path, $add);

            if (($outside = self::outside($place, $print)) !== null) {
                $add(true, 'terrain_outside', $path, "{$outside}. Đặt dải đất nằm trong miền dựng hoặc tăng dimensions_m.");
            }

            if ($along < $across && in_array($strip['kind'], ['road', 'shoulder'], true)) {
                $add(true, 'terrain_axis', $path, "chạy {$strip['runs']} nhưng dài ".self::n($along).' m theo hướng đó và rộng '.self::n($across).' m. Sửa runs hoặc footprint cho khớp.');
            }

            if (in_array($strip['kind'], self::RELIEF, true) !== ($strip['height_m'] > 0)) {
                $add(true, 'terrain_height', $path, "{$strip['kind']} có height_m ".self::n($strip['height_m']).'. dunes và hills cần chiều cao lớn hơn 0, mặt phẳng cần 0.');
            }
        }
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function lightProblems(array $place, \Closure $add): void
    {
        $seen = [];
        $items = array_column($place['set_design']['items'], null, 'id');
        $objects = array_column($place['set_design']['objects'], null, 'id');

        foreach ($place['lighting_states'] as $light) {
            $path = "{$place['id']}.lighting_states.{$light['id']}";

            if (preg_match('/^LS\d{2,3}$/', $light['id']) !== 1 || isset($seen[$light['id']])) {
                $add(true, 'light_id', $path, 'mã ánh sáng phải theo LS01, LS02, … và chỉ dùng một lần.');
            }

            $seen[$light['id']] = true;

            if ($light['sources'] === []) {
                $add(true, 'light_source', "{$path}.sources", 'chưa nêu nguồn sáng nào. Cần mã cửa sổ, cửa mở, đèn của nơi này hoặc sun.');
            }

            foreach ($light['sources'] as $source) {
                $known = $source === 'sun'
                    || in_array($items[$source]['kind'] ?? null, ['window', 'open_door', 'open_sectional_door', 'opening'], true)
                    || in_array($objects[$source]['kind'] ?? null, ['lamp', 'ceiling_light', 'screen'], true);

                if (! $known) {
                    $add(true, 'light_source', "{$path}.sources", "\"{$source}\" không phải cửa sổ, cửa mở hay đèn của {$place['id']}. Dùng mã AR hoặc OB có thật, hoặc sun.");
                }
            }

            if (in_array('sun', $light['sources'], true) && $light['sun'] === null) {
                $add(true, 'light_sun', "{$path}.sun_deg", 'có nguồn sun nhưng không có hướng. Cần [azimuth, elevation].');
            }

            if ($light['sun'] !== null && ($light['sun']['azimuth_deg'] < 0 || $light['sun']['azimuth_deg'] > 360 || $light['sun']['elevation_deg'] < -5 || $light['sun']['elevation_deg'] > 90)) {
                $add(true, 'light_sun', "{$path}.sun_deg", 'đang là '.self::n($light['sun']['azimuth_deg']).'°, '.self::n($light['sun']['elevation_deg']).'°. Azimuth từ 0 đến 360, elevation từ -5 đến 90.');
            }
        }
    }

    /**
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  one state of states()
     * @param  list<string>  $judged  the ids whose own place is judged here; the others only stand in the way
     * @param  \Closure(bool, string, string, string): void  $add
     */
    private static function objectProblems(array $place, array $state, string $at, array $judged, \Closure $add): void
    {
        ['objects' => $objects, 'geometry' => $geometry] = $state;
        $zones = array_column($place['zones'], null, 'id');
        $kinds = Moto3DEnvironmentCatalog::layoutRelease()['document']['object_kinds'];
        $height = $place['dimensions']['height_m']['value'];
        $base = $at === "{$place['id']}.objects";
        $standing = array_values(array_filter($objects, static fn (array $object): bool => $object['present']));

        foreach ($objects as $object) {
            if (! in_array($object['id'], $judged, true)) {
                continue;
            }

            $path = "{$at}.{$object['id']}";
            $print = $object['footprint'];
            $top = $object['base_m'] + $object['height_m']['value'];

            if ($base) {
                if (preg_match('/^OB\d{2,3}$/', $object['id']) !== 1) {
                    $add(true, 'object_id', $path, 'mã vật thể phải theo OB01, OB02, ….');
                }

                self::surfaceNote($object['surface'], $path, $add);

                if (! isset($kinds[$object['kind']])) {
                    $add(false, 'object_kind', $path, "loại \"{$object['kind']}\" chưa có khối dựng riêng — dùng khối thay thế đúng kích thước.");
                }

                if ($object['tilt_deg'] < 0 || $object['tilt_deg'] > self::TILT_MAX_DEG) {
                    $add(true, 'object_tilt', "{$path}.tilt_deg", self::n($object['tilt_deg']).'° không dựng được. Cần từ 0 đến '.self::n(self::TILT_MAX_DEG).'.');
                } elseif ($object['tilt_deg'] > 0 && ($kinds[$object['kind']] ?? null) !== 'table' && ($geometry[$object['id']]['support_id'] ?? null) === null) {
                    $add(false, 'object_tilt', "{$path}.tilt_deg", self::builtLevel($object, $geometry[$object['id']] ?? null));
                }
            }

            if ($print['size_x_m'] <= 0 || $print['size_y_m'] <= 0 || $object['height_m']['value'] <= 0 || $object['base_m'] < 0) {
                $add(true, 'object_size', "{$path}.box_m", 'cần dài, rộng, cao lớn hơn 0 và đáy không âm; đang là '.self::n($print['size_x_m']).' × '.self::n($print['size_y_m']).' × '.self::n($object['height_m']['value']).' m, đáy '.self::n($object['base_m']).' m.');

                continue;
            }

            if (! $object['present']) {
                continue;
            }

            if (($outside = self::outside($place, $print)) !== null) {
                $add(true, 'object_outside', "{$path}.box_m", "{$outside}. Đặt {$object['name']} nằm trong địa điểm.");
            }

            if ($height !== null && $top > $height + self::SLACK_M) {
                $add(true, 'object_outside', "{$path}.box_m", 'đỉnh ở '.self::n($top).' m, cao hơn trần '.self::n($height).' m.');
            }

            $zone = $zones[$object['zone']]['footprint'] ?? null;

            if ($zone !== null && ! self::holds($zone, $print['x_m'] + $print['size_x_m'] / 2, $print['y_m'] + $print['size_y_m'] / 2)) {
                $add(true, 'object_zone', "{$path}.box_m", "tâm vật ở (".self::n($print['x_m'] + $print['size_x_m'] / 2).', '.self::n($print['y_m'] + $print['size_y_m'] / 2).") nằm ngoài vùng {$object['zone']} mà nó khai. Dời vật hoặc đổi zone.");
            }

            foreach ($place['set_design']['items'] as $item) {
                if (self::blocksDoor($place, $item, $object)) {
                    $add(true, 'door_blocked', "{$path}.box_m", "{$object['name']} chắn lối của {$item['kind']} {$item['id']} trên tường {$item['wall']} (cần trống ".self::n(self::DOOR_CLEAR_M).' m trước cửa). Dời vật hoặc cửa.');
                }
            }

            foreach ($place['zones'] as $route) {
                if ($route['kind'] === 'route' && self::obstructs($object) && min(self::shared($route['footprint'], $print)) > self::SLACK_M) {
                    $add(false, 'route_blocked', "{$path}.box_m", "{$object['name']} đứng trong lối đi {$route['id']}. Kiểm lại đường di chuyển của cảnh.");
                }
            }

            foreach ($standing as $other) {
                // The base state names each pair once; a background names every thing its moved object meets.
                if ($other['id'] === $object['id'] || ($base && strcmp($other['id'], $object['id']) < 0)) {
                    continue;
                }

                $across = min(self::shared($print, $other['footprint']));
                $up = min($top, $other['base_m'] + $other['height_m']['value']) - max($object['base_m'], $other['base_m']);

                if ($across > self::SLACK_M && $up > self::SLACK_M) {
                    $add(false, 'object_overlap', "{$path}.box_m", "{$object['name']} và {$other['name']} ({$other['id']}) chiếm chung một chỗ. Chấp nhận được khi vật này đẩy dưới vật kia.");
                }
            }
        }
    }

    /** @param ?array<string, mixed> $lies its row of resolveObjectGeometry() @return string why a thing that is said to slope is built level */
    private static function builtLevel(array $object, ?array $lies): string
    {
        return match (true) {
            $lies !== null => 'nằm vừa trên cả '.implode(', ', $lies['tops'])." nên không rõ nghiêng theo mặt bàn nào, {$object['kind']} dựng phẳng.",
            $object['kind'] === 'prop' => 'chỉ vật dày tối đa '.self::n(self::SHEET['thick_m'])." m nằm trọn và sát trên một mặt bàn nghiêng cùng góc, cùng hướng mới nghiêng theo bàn, {$object['kind']} dựng phẳng.",
            default => "chỉ mặt bàn nghiêng được, {$object['kind']} dựng phẳng.",
        };
    }

    /**
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $base  the base state of states()
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  the one of this background; things, the box of each thing in it, and seen, what the camera meets of them, are added
     * @param  \Closure(bool, string, string, string): void  $add
     */
    private static function backgroundProblems(array $place, array $background, array $frame, array $base, array &$state, \Closure $add): void
    {
        $id = (string) $background['id'];
        $objects = array_column($state['objects'], null, 'id');
        $light = array_column($place['lighting_states'], null, 'id')[$background['lighting_id']] ?? null;

        if ($light === null) {
            $add(true, 'background_light', "{$id}.lighting_id", "\"{$background['lighting_id']}\" không có trong lighting_states của {$place['id']}.");
        }

        foreach ($light['sources'] ?? [] as $source) {
            if (isset($objects[$source]) && ! $objects[$source]['present']) {
                $add(true, 'background_light', "{$id}.lighting_id", "{$background['lighting_id']} sáng từ {$source} nhưng {$source} vắng mặt trong cảnh này. Giữ đèn lại hoặc chọn ánh sáng khác.");
            }
        }

        self::objectProblems($place, $state, "{$id}.set_state", array_values(array_intersect(array_column($background['set_state']['changes'], 'ref'), array_keys($objects))), $add);

        // A sheet that slopes with its desk in the base state is level where this background takes the desk away or moves one of the two.
        foreach ($base['geometry'] as $ref => $lies) {
            $here = $state['geometry'][$ref] ?? null;

            if ($lies['support_id'] !== null && ($here['support_id'] ?? null) === null && $objects[$ref]['present'] && $objects[$ref]['tilt_deg'] > 0) {
                $add(false, 'object_tilt', "{$id}.set_state.{$ref}.tilt_deg", self::builtLevel($objects[$ref], $here));
            }
        }

        if (! self::hasCameras(self::versionFor($place))) {
            self::sourceBackgroundProblems($place, $background, $objects, $state, $add);

            return;
        }

        $path = "{$id}.framing";
        $framing = $background['framing'];
        $items = array_column($place['set_design']['items'], null, 'id');
        $strips = array_column($place['terrain'], null, 'id');

        if ($framing['vfov_deg'] < 5 || $framing['vfov_deg'] > 120) {
            $add(false, 'camera_angle', "{$path}.vfov_deg", self::n($framing['vfov_deg']).'° là góc mở hiếm dùng. Kiểm lại khung hình.');
        }

        $camera = MotoEnvironmentView::camera($framing, $frame);
        [$x, $height, $z] = $camera['position'];
        $size = $place['dimensions'];
        $stands = 'máy đứng ở ('.self::n($x).', '.self::n(-$z).', '.self::n($height).') m';

        if ($height <= 0.02) {
            $add(true, 'camera_place', "{$path}.camera_m", "{$stands}, không ở trên mặt sàn. Nâng h_m.");
        }

        if ($place['setting'] === 'interior' && ($x < 0.1 || $x > $size['length_m']['value'] - 0.1 || -$z < 0.1 || -$z > $size['width_m']['value'] - 0.1 || $height > $size['height_m']['value'] - 0.05)) {
            $add(true, 'camera_place', "{$path}.camera_m", "{$stands}, ngoài phòng ".self::n($size['length_m']['value']).' × '.self::n($size['width_m']['value']).' × '.self::n($size['height_m']['value']).' m. Đưa máy vào trong phòng và chọn góc mở rộng hơn nếu thiếu khung.');
        }

        foreach ($objects as $object) {
            if ($object['present'] && self::inside(self::objectBox($object), $camera['position'])) {
                $add(true, 'camera_place', "{$path}.camera_m", "{$stands}, nằm trong {$object['name']} ({$object['id']}). Dời máy.");
            }
        }

        foreach ($place['zones'] as $zone) {
            if ($zone['kind'] === 'blocked' && self::holds($zone['footprint'], $x, -$z)) {
                $add(false, 'zone_blocked', "{$path}.camera_m", "{$stands}, nằm trong vùng không được dùng {$zone['name']} ({$zone['id']}) — phần 3D của shot sẽ không đặt được máy ở đây. Thu nhỏ vùng này hoặc dời máy.");
            }
        }

        if ($place['setting'] !== 'interior' && $framing['horizon'] !== 'unrestricted' && MotoEnvironmentView::horizonInFrame($camera) !== ($framing['horizon'] === 'visible')) {
            $add(true, 'camera_horizon', "{$path}.horizon", "khai {$framing['horizon']} nhưng máy chúc ".self::n(round(-$camera['pitch_deg'], 1)).'° với góc mở '.self::n($framing['vfov_deg']).'° thì chân trời '.($framing['horizon'] === 'visible' ? 'nằm ngoài khung' : 'nằm trong khung').'. Sửa target_m hoặc horizon.');
        }

        $surfaces = ['floor', ...($place['setting'] === 'interior' ? ['ceiling', 'wall_north', 'wall_south', 'wall_east', 'wall_west'] : ['sky']), ...array_keys($strips)];

        foreach ($framing['visible_surfaces'] as $surface) {
            if (! in_array($surface, $surfaces, true)) {
                $add(true, 'background_reference', "{$path}.visible_surfaces", "\"{$surface}\" không phải bề mặt của {$place['id']} (có ".implode(', ', $surfaces).').');
            }
        }

        foreach ($background['visible_architecture'] as $ref) {
            if (! isset($items[$ref])) {
                $add(true, 'background_reference', "{$id}.visible_architecture", "\"{$ref}\" không có trong architecture của {$place['id']}.");
            }
        }

        $things = self::boxes($place, $state);
        $solids = self::solids($place, $things);
        $seen = MotoEnvironmentView::coverage($camera, $place, $solids);
        $state += ['things' => $things, 'seen' => $seen];

        foreach ($background['visible_objects'] as $ref) {
            if (! isset($objects[$ref])) {
                continue;
            }

            if (! $objects[$ref]['present']) {
                self::hiddenObject($id, (string) $ref, $add);
            } elseif (MotoEnvironmentView::shareOf($camera, $things[$ref])['plate'] === 0.0) {
                $add(false, 'background_unseen', "{$id}.visible_objects", "{$objects[$ref]['name']} ({$ref}) nằm ngoài khung của máy này.");
            }
        }

        foreach ($framing['required_landmarks'] as $ref) {
            $share = self::landmarkShare($camera, $ref, $strips, $things, $seen);

            if ($share === null) {
                self::unknownLandmark($place, "{$path}.required_landmarks", (string) $ref, isset($objects[$ref]), $add);
            } elseif ($share['plate'] === 0.0) {
                $add(true, 'landmark_unseen', "{$path}.required_landmarks", "mốc {$ref} nằm hoàn toàn ngoài khung. Đổi camera_m, target_m hoặc góc mở để thấy mốc này.");
            } elseif ($share['crop'] === 0.0) {
                $add(false, 'landmark_cropped', "{$path}.required_landmarks", "mốc nhận diện {$ref} chỉ thấy ở khung rộng, ngoài khung cắt {$frame['delivery']}. Giữ được nếu vùng hành động đã đủ; đổi góc nếu người xem phim cần thấy mốc này.");
            } elseif (isset($solids[$ref]) && ! isset($seen[$ref])) {
                $add(false, 'landmark_hidden', "{$path}.required_landmarks", "mốc {$ref} có thể bị vật khác che hoặc quá nhỏ. Xem lại trong bản dựng 3D.");
            }
        }

        self::actionProblems($place, $framing['action_space'], "{$path}.action_space_m", $camera, $frame, $state, $add);
    }

    /**
     * What a background without a camera names: the objects its image shows and the marks of the place are there in its state, and its action has room.
     *
     * @param  array<string, array<string, mixed>>  $objects  the objects as they stand in this background, by id
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  the state of the background
     * @param  \Closure(bool, string, string, string): void  $add
     */
    private static function sourceBackgroundProblems(array $place, array $background, array $objects, array $state, \Closure $add): void
    {
        $id = (string) $background['id'];
        $marks = [...array_column($place['set_design']['items'], 'id'), ...array_column($place['terrain'], 'id'), ...array_keys(array_filter($objects, static fn (array $object): bool => $object['present']))];

        foreach ($background['visible_objects'] as $ref) {
            if (isset($objects[$ref]) && ! $objects[$ref]['present']) {
                self::hiddenObject($id, (string) $ref, $add);
            }
        }

        foreach ($background['landmarks'] as $ref) {
            if (! in_array($ref, $marks, true)) {
                self::unknownLandmark($place, "{$id}.landmarks", (string) $ref, isset($objects[$ref]), $add);
            }
        }

        self::actionProblems($place, $background['action_space'], "{$id}.action_space", null, null, $state, $add);
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function hiddenObject(string $background, string $ref, \Closure $add): void
    {
        $add(true, 'background_hidden', "{$background}.visible_objects", "{$ref} được yêu cầu thấy nhưng vắng mặt trong cảnh này (present false). Bỏ khỏi danh sách hoặc sửa set_state.");
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function unknownLandmark(array $place, string $path, string $ref, bool $absent, \Closure $add): void
    {
        $add(true, 'landmark_unknown', $path, $absent ? "{$ref} vắng mặt trong cảnh này nên không thể làm mốc." : "\"{$ref}\" không có ở {$place['id']}.");
    }

    /**
     * @param  array<string, mixed>  $strips  the terrain of the place by id
     * @param  array<string, mixed>  $things  boxes()
     * @param  array<string, mixed>  $seen  MotoEnvironmentView::coverage() of the camera
     * @return ?array{plate: float, crop: float} how much of a landmark the plate and the delivery crop show, 0.0 for nothing of it; null for what is neither terrain nor a thing that stands in the view
     */
    private static function landmarkShare(array $camera, string $ref, array $strips, array $things, array $seen): ?array
    {
        return match (true) {
            isset($strips[$ref]) => ['plate' => $seen[$ref]['plate'] ?? 0.0, 'crop' => $seen[$ref]['crop'] ?? 0.0],
            isset($things[$ref]) => MotoEnvironmentView::shareOf($camera, $things[$ref]),
            default => null,
        };
    }

    /**
     * @param  string  $path  the path of the action space in the answer
     * @param  ?array<string, mixed>  $camera  the camera that must hold it, null for a background without one
     * @param  ?array{plate: string, delivery: string}  $frame  the frame of that camera
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  the state of the background
     * @param  \Closure(bool, string, string, string): void  $add
     */
    private static function actionProblems(array $place, array $space, string $path, ?array $camera, ?array $frame, array $state, \Closure $add): void
    {
        $print = $space['footprint'];

        if ($print['size_x_m'] <= 0 || $print['size_y_m'] <= 0 || $space['from_m'] < 0 || $space['to_m'] <= $space['from_m']) {
            $add(true, 'action_size', $path, 'vùng hành động cần dài và rộng lớn hơn 0, cao độ trên lớn hơn cao độ dưới.');

            return;
        }

        if (($outside = self::outside($place, $print)) !== null) {
            $add(true, 'action_outside', $path, "{$outside}. Đặt vùng hành động trong địa điểm.");
        }

        $box = MotoEnvironmentView::boxOf($print, $space['from_m'], $space['to_m']);
        $middle = $camera === null ? null : MotoEnvironmentView::project($camera, self::center($box));

        if ($camera !== null && ($middle === null || abs($middle[0]) > $camera['crop']['width'] || abs($middle[1]) > $camera['crop']['height'])) {
            $add(true, 'action_unseen', $path, "tâm vùng hành động không nằm trong khung cắt {$frame['delivery']}. Hướng máy vào vùng hành động hoặc lùi máy.");

            return;
        }

        $share = $camera === null ? 1.0 : MotoEnvironmentView::shareOf($camera, $box)['crop'];

        if ($share < 0.995) {
            $add(false, 'action_cropped', $path, 'chỉ khoảng '.round($share * 100)."% vùng hành động nằm trong khung cắt {$frame['delivery']}, phần còn lại người xem phim không thấy. Lùi máy, mở góc hoặc thu vùng về đúng phần hành động cần.");
        }

        foreach ($state['objects'] as $object) {
            if (! $object['present'] || min(self::shared($print, $object['footprint'])) <= self::SLACK_M) {
                continue;
            }

            [$low, $high] = [$object['base_m'], $object['base_m'] + $object['height_m']['value']];

            if (isset($state['tops'][$object['id']])) {
                // The height of a sloped desk is that of its middle: what counts is how high it is where the action is.
                $under = self::slopeUnder($state['tops'][$object['id']], $box);

                if ($under === null || self::isWorkingSurfaceContact($object, $box, $under['low_m'], $state['geometry'])) {
                    continue;
                }

                [$low, $high] = [min($low, $under['low_m']), $under['high_m']];
            }

            if (min($space['to_m'], $high) - max($space['from_m'], $low) > self::SLACK_M) {
                $add(false, 'action_occupied', $path, "{$object['name']} ({$object['id']}) đứng trong vùng hành động.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $top  one of slopedTops()
     * @param  array{min: list<float>, max: list<float>}  $work  the world box of the action space
     * @return ?array{low_m: float, high_m: float} how high the top is at the lowest and at the highest place the work is over; null when the work is over no more of it than an edge may pass another: a sloped top covers less floor than its footprint says
     */
    private static function slopeUnder(array $top, array $work): ?array
    {
        ['position' => $middle, 'size' => $size, 'slope' => $slope, 'heading_deg' => $heading] = $top;
        $turn = Moto3DCoordinates::sinCosDeg($heading);
        $x = [($work['min'][0] - $middle[0]) * $turn['sin'], ($work['max'][0] - $middle[0]) * $turn['sin']];
        $z = [($work['min'][2] - $middle[2]) * $turn['cos'], ($work['max'][2] - $middle[2]) * $turn['cos']];
        $half = $size[2] / 2 * $slope['cos'];
        $back = max(min($x) + min($z), -$half);
        $front = min(max($x) + max($z), $half);

        if ($front - $back <= self::SLACK_M) {
            return null;
        }

        $height = $middle[1] + $size[1];
        $fall = $slope['sin'] / $slope['cos'];

        return ['low_m' => $height - $front * $fall, 'high_m' => $height - $back * $fall];
    }

    /**
     * A sloped desk reaches into the work done on it: what is drawn on a sheet is drawn at the height of the slope, and the
     * box of the work starts at the lowest of it. That, and nothing deeper, is the contact of a working surface; the same
     * desk without a sheet in the work, or met below its top, is in the way like anything else.
     *
     * @param  array<string, mixed>  $object  the sloped desk that stands in the action space
     * @param  array{min: list<float>, max: list<float>}  $work  the world box of the action space
     * @param  float  $lowest  the low_m of slopeUnder() of the two
     * @param  array<string, array<string, mixed>>  $geometry  resolveObjectGeometry() of the state
     */
    private static function isWorkingSurfaceContact(array $object, array $work, float $lowest, array $geometry): bool
    {
        foreach ($geometry as $lies) {
            if ($lies['support_id'] !== $object['id']) {
                continue;
            }

            $sheet = self::around($lies['corners']);
            $over = static fn (int $axis): bool => min($work['max'][$axis], $sheet['max'][$axis]) - max($work['min'][$axis], $sheet['min'][$axis]) > min(self::SLACK_M, ($sheet['max'][$axis] - $sheet['min'][$axis]) / 2);

            if (! $over(0) || ! $over(2) || $work['min'][1] > $sheet['max'][1] + self::SLACK_M || $work['max'][1] <= $sheet['min'][1]) {
                continue;
            }

            return $work['min'][1] >= $lowest - self::SLACK_M;
        }

        return false;
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function twinProblems(array $place, array $backgrounds, array $frame, \Closure $add): void
    {
        $cameras = array_map(static fn (array $background): array => MotoEnvironmentView::camera($background['framing'], $frame), $backgrounds);

        foreach ($backgrounds as $index => $background) {
            foreach (array_slice($backgrounds, $index + 1, null, true) as $other => $twin) {
                [$a, $b] = [$cameras[$index], $cameras[$other]];
                $apart = sqrt(array_sum(array_map(static fn (float $p, float $q): float => ($p - $q) ** 2, $a['position'], $b['position'])));
                $turn = rad2deg(acos(max(-1.0, min(1.0, array_sum(array_map(static fn (float $p, float $q): float => $p * $q, $a['forward'], $b['forward']))))));

                if ($apart < self::TWIN['camera_m'] && $turn < self::TWIN['turn_deg'] && abs($a['vfov_deg'] - $b['vfov_deg']) < self::TWIN['vfov_deg']) {
                    $add(false, 'camera_twin', "{$twin['id']}.framing", "gần trùng {$background['id']} (máy cách ".self::n($apart).' m, lệch '.round($turn).'°). Dùng chung một ảnh hoặc đổi hẳn góc.');
                }
            }
        }
    }

    /** @param \Closure(bool, string, string, string): void $add */
    private static function surfaceNote(array $surface, string $path, \Closure $add): void
    {
        [$finish, $color] = self::material($surface);

        if ($finish === 'none' || $color === null) {
            $add(false, 'material', "{$path}.material", "vật liệu \"{$surface['finish']}\", \"{$surface['color']}\" không đọc được đủ — bản 3D dùng màu trung tính.");
        }
    }

    /** @return array{0: string, 1: ?string} the finish and colour the catalogue takes, `none` and null for what it does not know */
    private static function material(array $surface): array
    {
        $finishes = Moto3DEnvironmentCatalog::layoutRelease()['document']['components']['floor']['params']['finish']['values'];
        $color = strtolower(trim((string) $surface['color']));

        return [in_array($surface['finish'], $finishes, true) ? $surface['finish'] : 'none', preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : null];
    }

    /** @return ?string how far a footprint reaches out of the place, null when it does not */
    private static function outside(array $place, array $print): ?string
    {
        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];

        if ($print['size_x_m'] <= 0 || $print['size_y_m'] <= 0) {
            return 'footprint dài '.self::n($print['size_x_m']).' m, rộng '.self::n($print['size_y_m']).' m không lớn hơn 0';
        }

        if ($print['x_m'] >= -self::SLACK_M && $print['y_m'] >= -self::SLACK_M && $print['x_m'] + $print['size_x_m'] <= $length + self::SLACK_M && $print['y_m'] + $print['size_y_m'] <= $width + self::SLACK_M) {
            return null;
        }

        return 'chiếm x '.self::n($print['x_m']).'–'.self::n($print['x_m'] + $print['size_x_m']).', y '.self::n($print['y_m']).'–'.self::n($print['y_m'] + $print['size_y_m']).' m, ngoài miền '.self::n($length).' × '.self::n($width).' m';
    }

    private static function holds(array $print, float $x, float $y): bool
    {
        return $x >= $print['x_m'] - self::SLACK_M && $x <= $print['x_m'] + $print['size_x_m'] + self::SLACK_M && $y >= $print['y_m'] - self::SLACK_M && $y <= $print['y_m'] + $print['size_y_m'] + self::SLACK_M;
    }

    /** @return array{0: float, 1: float} how far two footprints share their x and their y, negative when apart */
    private static function shared(array $a, array $b): array
    {
        return [
            min($a['x_m'] + $a['size_x_m'], $b['x_m'] + $b['size_x_m']) - max($a['x_m'], $b['x_m']),
            min($a['y_m'] + $a['size_y_m'], $b['y_m'] + $b['size_y_m']) - max($a['y_m'], $b['y_m']),
        ];
    }

    /** @return bool whether the object stands on the floor in the way of a person: not a mat, not a thing hung over the head or lying on another */
    private static function obstructs(array $object): bool
    {
        return $object['base_m'] < self::HEADROOM_M && $object['base_m'] + $object['height_m']['value'] > 0.1;
    }

    private static function blocksDoor(array $place, array $item, array $object): bool
    {
        if (! in_array($item['kind'], self::OPENINGS, true) || $item['kind'] === 'window' || $item['wall'] === 'none' || $item['sill_m'] > 0.1 || ! self::obstructs($object)) {
            return false;
        }

        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];
        $clear = match ($item['wall']) {
            'south' => ['x_m' => $item['offset_m'], 'y_m' => 0.0, 'size_x_m' => $item['width_m'], 'size_y_m' => self::DOOR_CLEAR_M],
            'north' => ['x_m' => $item['offset_m'], 'y_m' => $width - self::DOOR_CLEAR_M, 'size_x_m' => $item['width_m'], 'size_y_m' => self::DOOR_CLEAR_M],
            'west' => ['x_m' => 0.0, 'y_m' => $item['offset_m'], 'size_x_m' => self::DOOR_CLEAR_M, 'size_y_m' => $item['width_m']],
            default => ['x_m' => $length - self::DOOR_CLEAR_M, 'y_m' => $item['offset_m'], 'size_x_m' => self::DOOR_CLEAR_M, 'size_y_m' => $item['width_m']],
        };

        return min(self::shared($clear, $object['footprint'])) > self::SLACK_M;
    }

    private static function inside(array $box, array $point): bool
    {
        foreach ([0, 1, 2] as $axis) {
            if ($point[$axis] <= $box['min'][$axis] || $point[$axis] >= $box['max'][$axis]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  the state of the background
     * @return array<string, array{min: list<float>, max: list<float>}> the box of everything that can be seen in the place: present objects, and architecture other than whole surfaces
     */
    private static function boxes(array $place, array $state): array
    {
        $boxes = [];

        foreach ($state['objects'] as $object) {
            if ($object['present']) {
                $boxes[$object['id']] = self::objectBox($object, $state['geometry'][$object['id']] ?? null);
            }
        }

        foreach ($place['set_design']['items'] as $item) {
            if ($item['wall'] !== 'none' && $item['kind'] !== 'wall') {
                $boxes[$item['id']] = self::itemBox($place, $item);
            }
        }

        return $boxes;
    }

    /** @param array<string, mixed> $boxes boxes() @return array<string, mixed> those that hide what stands behind them: a frame across the room is seen through */
    private static function solids(array $place, array $boxes): array
    {
        return array_diff_key($boxes, array_column(array_filter($place['set_design']['items'], static fn (array $item): bool => $item['kind'] === 'portal_frame'), null, 'id'));
    }

    /** @param array<string, float> $values @return array<string, float> */
    private static function rounded(array $values): array
    {
        return array_map(static fn (float $value): float => round($value, 6) + 0.0, $values);
    }

    /** @param array{footprint: array<string, float>, from_m: float, to_m: float} $space @return array{min: list<float>, max: list<float>} the world box the action of a background takes */
    private static function actionBox(array $space): array
    {
        $box = MotoEnvironmentView::boxOf($space['footprint'], $space['from_m'], $space['to_m']);

        return ['min' => self::rounded($box['min']), 'max' => self::rounded($box['max'])];
    }

    /** @param array{things: array<string, mixed>, seen: array<string, mixed>} $state the state of the background as backgroundProblems() left it @return array<string, mixed> one camera as the viewer, the Studio and the approval pin it */
    private static function camera(array $place, array $background, array $frame, array $state): array
    {
        $camera = MotoEnvironmentView::camera($background['framing'], $frame);
        $space = $background['framing']['action_space'];
        $box = MotoEnvironmentView::boxOf($space['footprint'], $space['from_m'], $space['to_m']);
        $round = self::rounded(...);
        $strips = array_column($place['terrain'], null, 'id');
        ['things' => $things, 'seen' => $seen] = $state;
        $core = [
            'background_id' => (string) $background['id'],
            'position' => $round($camera['position']),
            'target' => $round($camera['target']),
            'up' => $round($camera['up']),
            'vfov_deg' => $camera['vfov_deg'],
            'frame' => $frame,
            'crop' => $round($camera['crop']),
            'action' => self::actionBox($space),
            'horizon' => $background['framing']['horizon'],
            'landmarks' => array_values($background['framing']['required_landmarks']),
            'lighting_id' => (string) $background['lighting_id'],
        ];

        return $core + [
            'sha256' => self::cameraHash($core),
            'bearing_deg' => round($camera['bearing_deg'], 1),
            'pitch_deg' => round($camera['pitch_deg'], 1),
            'distance_m' => round($camera['distance_m'], 2),
            'action_in_crop' => round(MotoEnvironmentView::shareOf($camera, $box)['crop'], 2),
            'landmark_in_crop' => array_map(static fn (string $ref): bool => (self::landmarkShare($camera, $ref, $strips, $things, $seen)['crop'] ?? 0.0) > 0.0, array_combine($core['landmarks'], $core['landmarks'])),
            'seen' => array_map(static fn (array $hit): array => ['plate' => round($hit['plate'], 3), 'crop' => round($hit['crop'], 3)], $seen),
        ];
    }

    /**
     * @param  array{objects: list<array<string, mixed>>, tops: array<string, array<string, mixed>>, geometry: array<string, array<string, mixed>>}  $state  the base state of states()
     * @param  array<string, mixed>  $document  the catalogue
     * @param  list<string>  $assumptions  what the plan does not give and the build takes, added to
     * @return list<array<string, mixed>> the floor, the walls of a room, its openings and columns, and the objects present in the base state
     */
    private static function components(array $place, array $state, array $document, array &$assumptions): array
    {
        $id = (string) $place['id'];
        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];
        $height = $place['dimensions']['height_m']['value'];
        $floor = Moto3DEnvironmentCatalog::component(Moto3DEnvironmentCatalog::FLOOR, 'floor', [$length / 2, 0, -$width / 2], [$length, 0, $width], 0, 'dimensions', "locations/{$id}/dimensions");
        $components = [$floor, ...($place['setting'] === 'interior' ? Moto3DEnvironmentCatalog::walls($id, $length, $width, $height, self::WALL_M) : [])];
        $sides = ['FLOOR' => 'floor', 'WALL_N' => 'wall_north', 'WALL_S' => 'wall_south', 'WALL_E' => 'wall_east', 'WALL_W' => 'wall_west'];
        // Open ground goes on past the strips the plan draws: the floor takes the material of the largest of them.
        $ground = array_reduce(
            array_filter($place['terrain'], static fn (array $strip): bool => $strip['kind'] === 'ground'),
            static fn (?array $largest, array $strip): array => $largest === null || $strip['footprint']['size_x_m'] * $strip['footprint']['size_y_m'] > $largest['footprint']['size_x_m'] * $largest['footprint']['size_y_m'] ? $strip : $largest,
        );
        $components = array_map(static fn (array $component): array => array_replace($component, ['params' => self::look(
            self::surfaceItem($place, $sides[$component['id']])['surface'] ?? ($component['id'] === 'FLOOR' ? ($ground['surface'] ?? null) : null),
        )]), $components);

        foreach ($components as $component) {
            if ($component['params']['color'] === null && $place['terrain'] === []) {
                $assumptions[] = "{$id}: ".($component['id'] === 'FLOOR' ? 'sàn' : 'tường '.substr($sides[$component['id']], 5)).' không có vật liệu đọc được — bản 3D dùng màu trung tính.';
            }
        }

        foreach ($place['set_design']['items'] as $item) {
            $component = self::itemComponent($place, $item);

            if ($component !== null) {
                $components[] = $component;
            }
        }

        foreach ($state['objects'] as $object) {
            if ($object['present']) {
                $components[] = self::objectComponent($place, $object, $state['geometry'][$object['id']] ?? null, $document);
            }
        }

        return $components;
    }

    /** @param ?array<string, mixed> $surface @return array{finish: string, color: ?string} */
    private static function look(?array $surface): array
    {
        [$finish, $color] = $surface === null ? ['none', null] : self::material($surface);

        return ['finish' => $finish, 'color' => $color];
    }

    /** @return ?array<string, mixed> the component of a door, a window or a column; null for what is a surface, a bare hole or a frame */
    private static function itemComponent(array $place, array $item): ?array
    {
        $params = match ($item['kind']) {
            'window' => ['type' => 'window', 'lit' => false],
            'door' => ['type' => 'door', 'style' => 'hinged', 'open_deg' => 0],
            'open_door' => ['type' => 'door', 'style' => 'hinged', 'open_deg' => 90],
            'sectional_door' => ['type' => 'door', 'style' => 'sectional', 'open_ratio' => 0],
            'open_sectional_door' => ['type' => 'door', 'style' => 'sectional', 'open_ratio' => 1],
            'column' => ['type' => 'obstacle', 'style' => 'column'],
            default => null,
        };

        if ($params === null) {
            return null;
        }

        $box = self::itemBox($place, $item);
        $center = self::center($box);
        $component = Moto3DEnvironmentCatalog::component(
            $item['id'], $params['type'], [$center[0], $item['sill_m'], $center[2]], [$item['width_m'], $item['height_m'], $item['kind'] === 'column' ? $item['width_m'] : self::WALL_M + 0.02],
            ['south' => 0, 'east' => 90, 'north' => 180, 'west' => 270][$item['wall']], 'architecture', "locations/{$place['id']}/architecture/{$item['id']}",
        );

        return array_replace($component, ['params' => array_diff_key($params, ['type' => true]) + self::look($item['surface'])]);
    }

    /**
     * @param  ?array<string, mixed>  $lies  its row of resolveObjectGeometry()
     * @param  array<string, mixed>  $document
     * @return array<string, mixed> the component of an object: its box turned to its facing, and a sheet on a slope where it lies, turned and sloped as its top is
     */
    private static function objectComponent(array $place, array $object, ?array $lies, array $document): array
    {
        $type = $document['object_kinds'][$object['kind']] ?? 'obstacle';
        $pose = self::pose($object);
        $params = (array) ($document['kind_params'][$object['kind']] ?? []);

        if (isset($params['seat_height_m'])) {
            $params['seat_height_m'] = min($params['seat_height_m'], $object['height_m']['value']);
        } elseif (($params['seat_kind'] ?? null) === 'stool') {
            $params['seat_height_m'] = min(0.9, $object['height_m']['value']);
        }

        if (($lies['support_id'] ?? null) !== null) {
            $pose = ['position' => $lies['position'], 'heading_deg' => $lies['heading_deg']] + $pose;
            $params['tilt_deg'] = $lies['tilt_deg'];
        } elseif ($type === 'table' && $object['tilt_deg'] > 0) {
            $params['tilt_deg'] = $object['tilt_deg'];
        }

        $component = Moto3DEnvironmentCatalog::component($object['id'], $type, $pose['position'], $pose['size'], $pose['heading_deg'], 'object', "locations/{$place['id']}/set_design/objects/{$object['id']}");

        return array_replace($component, ['params' => $params + self::look($object['surface'])]);
    }

    /** @return list<array{id: string, wall: string, offset_m: float, width_m: float, height_m: float, sill_m: float}> what is cut out of each wall, measured from the west end of the north and south walls and the south end of the others */
    private static function openings(array $place): array
    {
        return array_values(array_map(static fn (array $item): array => [
            'id' => $item['id'], 'wall' => 'WALL_'.strtoupper($item['wall'][0]), 'offset_m' => $item['offset_m'], 'width_m' => $item['width_m'], 'height_m' => $item['height_m'], 'sill_m' => $item['sill_m'],
        ], array_filter($place['set_design']['items'], static fn (array $item): bool => in_array($item['kind'], self::OPENINGS, true))));
    }

    /** @return list<array{id: string, kind: string, boxes: list<array{position: list<float>, size: list<float>}>, finish: string, color: ?string}> the ceiling of a room and the frames across it: drawn, never a thing people go around */
    private static function structure(array $place): array
    {
        if ($place['setting'] !== 'interior') {
            return [];
        }

        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];
        $height = $place['dimensions']['height_m']['value'];
        $ceiling = self::surfaceItem($place, 'ceiling');
        $built = [['id' => $ceiling['id'] ?? 'CEILING', 'kind' => 'ceiling', 'boxes' => [['position' => [$length / 2, $height, -$width / 2], 'size' => [$length, 0.05, $width]]]] + self::look($ceiling['surface'] ?? null)];

        foreach ($place['set_design']['items'] as $item) {
            if ($item['kind'] !== 'portal_frame') {
                continue;
            }

            $member = $item['width_m'];
            $alongX = in_array($item['wall'], ['north', 'south'], true);
            $across = $alongX ? $width : $length;
            $middle = $item['offset_m'] + $member / 2;
            $at = static fn (float $over, float $base): array => $alongX ? [$middle, $base, -$over] : [$over, $base, -$middle];
            $post = [$member, $item['height_m'], $member];
            $built[] = ['id' => $item['id'], 'kind' => 'portal_frame', 'boxes' => [
                ['position' => $at($member / 2, 0.0), 'size' => $post],
                ['position' => $at($across - $member / 2, 0.0), 'size' => $post],
                ['position' => $at($across / 2, $item['height_m'] - $member), 'size' => $alongX ? [$member, $member, $across] : [$across, $member, $member]],
            ]] + self::look($item['surface']);
        }

        return $built;
    }

    /** @return list<array<string, mixed>> the strips of an open place on the world floor, the relief drawn from the seed so its ridge is the same from every camera */
    private static function terrain(array $place): array
    {
        $seed = self::seed($place);

        return array_map(static function (array $strip) use ($seed): array {
            $world = Moto3DCoordinates::footprintToWorld($strip['footprint']);

            return ['id' => $strip['id'], 'kind' => $strip['kind'], 'runs' => $strip['runs'], 'center' => [$world['center'][0], $world['center'][2]], 'size' => [$world['size_x'], $world['size_z']], 'height_m' => $strip['height_m'], 'seed' => $seed] + self::look($strip['surface']);
        }, $place['terrain']);
    }

    /** @return int the seed of the relief, read from the terrain alone: a camera, a light or an object never moves a ridge */
    private static function seed(array $place): int
    {
        return (int) hexdec(substr(hash('sha256', CanonicalJson::encode(['location' => $place['id'], 'terrain' => $place['terrain']])), 0, 7));
    }

    /**
     * @return array{sun: ?array<string, mixed>, on: list<string>, lights: list<array<string, mixed>>} one moment of the place: the sun as it stands in the world, the ids that shine, and the lights of the engine — the key source first, each from where its source really is
     */
    private static function lighting(array $place, array $light): array
    {
        $open = $place['setting'] !== 'interior';
        $length = $place['dimensions']['length_m']['value'];
        $width = $place['dimensions']['width_m']['value'];
        $middle = [$length / 2, 0.0, -$width / 2];
        $span = max($length, $width);
        $lights = [['kind' => 'hemisphere', 'position' => [$middle[0], 10.0, $middle[2]], 'target' => $middle, 'intensity' => $open ? 0.55 : 0.6, 'color' => $open ? '#dfe9f5' : '#f2f1ec', 'source' => 'ambient']];
        $directional = static fn (array $toward, float $intensity, string $color, string $source): array => [
            'kind' => 'directional', 'position' => array_map(static fn (float $a, float $b): float => round($a + $b * $span * 2, 4), $middle, $toward), 'target' => $middle, 'intensity' => $intensity, 'color' => $color, 'source' => $source,
        ];
        $items = array_column($place['set_design']['items'], null, 'id');

        foreach ($light['sources'] as $index => $id) {
            $strength = $index === 0 ? 1.0 : 0.45;

            if ($id === 'sun') {
                $height = $light['sun']['elevation_deg'];
                $lights[] = $directional(MotoEnvironmentView::sun($light['sun']['azimuth_deg'], $height), 2.8 * $strength, $height < 12 ? '#ffb778' : ($height < 25 ? '#ffd7a8' : '#fff4e2'), 'sun');
            } elseif (isset($items[$id])) {
                // Daylight enters through the opening: from outside its wall and somewhat above.
                $out = ['north' => [0.0, 0.0, -1.0], 'south' => [0.0, 0.0, 1.0], 'east' => [1.0, 0.0, 0.0], 'west' => [-1.0, 0.0, 0.0]][$items[$id]['wall']];
                $center = self::center(self::itemBox($place, $items[$id]));
                $lights[] = $directional([$out[0] * 0.8, 0.6, $out[2] * 0.8], 2.2 * $strength, '#f3f6ff', $id);
                // The sky seen through the opening: soft light from just inside it, stronger the larger it is.
                $lights[] = ['kind' => 'point', 'position' => [round($center[0] - $out[0] * 0.4, 4), $center[1], round($center[2] - $out[2] * 0.4, 4)], 'target' => $middle, 'intensity' => round(min(12.0, 2 * $items[$id]['width_m'] * $items[$id]['height_m']) * $strength, 2), 'color' => '#f3f6ff', 'source' => $id];
            } elseif (($source = self::sourceOf($place, $id)) !== null) {
                $drop = max(1.0, $source['center'][1]);
                $lights[] = ['kind' => 'point', 'position' => $source['center'], 'target' => $middle, 'intensity' => round(1.4 * $drop * $drop * $strength, 2), 'color' => '#fff3df', 'source' => $id];
            }
        }

        return ['sun' => $light['sun'], 'on' => array_values(array_diff($light['sources'], ['sun'])), 'lights' => $lights];
    }

    private static function n(float $value): string
    {
        return MotoEnvironmentView::number($value);
    }
}
