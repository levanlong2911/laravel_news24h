<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Models\Video3DEnvironment;
use App\Video\Moto3D\MotoEnvironmentBuilder;
use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The floor plans of a moto-locations-v7 or v8 set as one group: what each place is built from, and the group of built
 * environments — one for every place — that is approved together with the text. The group is what the selection of
 * Phase 5 pins (backgrounds_selection.text.environment) and what the approval decision records; the steps after it
 * take the environment of a background from there, never the newest build. A background is pinned by its camera in an
 * environment that has cameras and by its state in one that has none (MotoEnvironmentBuilder::hasCameras()); a use that
 * plays on no background is pinned by neither. Nothing here reads a database or a file.
 */
final class MotoLocationLayout
{
    public const VERSION = 'locations-layout-v1';

    /** @var string inside the text entry of the selection and inside the approval decision, the approved group */
    public const KEY = 'environment';

    /** @param array<string, mixed> $evaluation a Phase 5 stage as LocationSourceService reads it @return bool whether its places have a floor plan, so that they are built and approved before an image is rendered */
    public static function applies(array $evaluation): bool
    {
        return MotoContract::locationFamily($evaluation['document']['format'] ?? null) === 'layout' && is_array($evaluation['derived'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $evaluation
     * @param  ?array{length: float, width: float, height: float}  $subject  the size of the finished motorcycle the run pinned
     * @return array<string, array{place: array<string, mixed>, backgrounds: list<array<string, mixed>>, frame: array{plate: string, delivery: string}, content_hash: string, subject: ?array<string, float>, source_sha256: string, builder_version: string}> what each place of the set is built from and by which builder, by place in the order of their ids
     */
    public static function sources(array $evaluation, ?array $subject): array
    {
        $plan = (array) $evaluation['derived'];
        $views = [];

        foreach ((array) $plan['images'] as $row) {
            $views[$row['view']['location']][] = $row['view'];
        }

        $sources = [];

        foreach ((array) $plan['locations'] as $place) {
            $source = ['place' => $place, 'backgrounds' => $views[$place['id']] ?? [], 'frame' => $plan['frame'], 'content_hash' => (string) $evaluation['content_hash'], 'subject' => $subject];
            $sources[(string) $place['id']] = $source + [
                'source_sha256' => MotoEnvironmentBuilder::sourceHash($source['place'], $source['backgrounds'], $source['frame'], $source['content_hash'], $subject),
                'builder_version' => MotoEnvironmentBuilder::versionFor($source['place']),
            ];
        }

        ksort($sources);

        return $sources;
    }

    /** @param array<string, mixed> $source one row of sources() @return list<string> the backgrounds its build must hold, each once */
    public static function backgroundsOf(array $source): array
    {
        return array_map('strval', array_column((array) $source['backgrounds'], 'id'));
    }

    /**
     * @param  iterable<Video3DEnvironment>  $environments  one built environment for each place
     * @return array{version: string, places: array<string, array{environment_id: string, revision: int, source_sha256: string, manifest_sha256: string, cameras?: array<string, string>, backgrounds?: array<string, string>}>, hash: string} the group as it is pinned, each place with the hash of the camera of every background or, where there is no camera, of the state of every background: the hash is taken over the places in the order of their ids, and never enters itself
     */
    public static function group(iterable $environments): array
    {
        $places = [];

        foreach ($environments as $environment) {
            $places[(string) $environment->location_key] = [
                'environment_id' => (string) $environment->id,
                'revision' => (int) $environment->revision,
                'source_sha256' => (string) $environment->source_sha256,
                'manifest_sha256' => (string) $environment->manifest_sha256,
            ] + self::backgroundPins($environment);
        }

        ksort($places);
        $group = ['version' => self::VERSION, 'places' => $places];

        return $group + ['hash' => CanonicalJson::hash($group)];
    }

    /** @return array{cameras: array<string, string>}|array{backgrounds: array<string, string>} what pins every background of an environment, by background */
    private static function backgroundPins(Video3DEnvironment $environment): array
    {
        if (MotoEnvironmentBuilder::hasCameras((string) $environment->builder_version)) {
            $cameras = array_map(static fn (mixed $camera): string => is_array($camera) ? (string) ($camera['sha256'] ?? '') : '', $environment->cameras());
            ksort($cameras);

            return ['cameras' => $cameras];
        }

        $manifest = $environment->manifest();
        $backgrounds = [];

        foreach (array_keys((array) ($manifest['backgrounds'] ?? [])) as $background) {
            $backgrounds[$background] = (string) MotoEnvironmentBuilder::backgroundHash($manifest, (string) $background);
        }

        ksort($backgrounds);

        return ['backgrounds' => $backgrounds];
    }

    /**
     * @param  array<string, mixed>  $group  a group as the selection or the decision stores it
     * @param  iterable<Video3DEnvironment>  $environments  the environments it names, as they are stored now
     * @return ?string why the group may not be used: an environment is gone, is not approved, or is no longer the one that was pinned
     */
    public static function problem(array $group, iterable $environments): ?string
    {
        $rows = [];

        foreach ($environments as $environment) {
            $rows[(string) $environment->location_key] = $environment;
        }

        foreach ((array) ($group['places'] ?? []) as $location => $pin) {
            $row = $rows[$location] ?? null;

            if ($row === null || (string) $row->id !== ($pin['environment_id'] ?? null)) {
                return "Bản dựng 3D đã duyệt của {$location} không còn — dựng và duyệt lại mặt bằng.";
            }

            if ($row->status !== Video3DEnvironment::STATUS_APPROVED || ! $row->intact()) {
                return "Bản dựng 3D đã duyệt của {$location} không còn nguyên vẹn — dựng và duyệt lại mặt bằng.";
            }
        }

        return $rows !== [] && ($group['version'] ?? null) === self::VERSION && hash_equals((string) ($group['hash'] ?? ''), self::group($rows)['hash'])
            ? null
            : 'Nhóm mặt bằng đã duyệt không khớp các bản dựng đang lưu — dựng và duyệt lại mặt bằng.';
    }

    /**
     * @param  array<string, mixed>  $group  the approved group the run of the shot plan pinned
     * @param  list<array<string, mixed>>  $uses  the uses a shot plays, each with its id, times, location and background
     * @return list<array{use_id: mixed, start_ms: mixed, end_ms: mixed, location: ?string, background: ?string, zone: ?string, environment: ?array<string, mixed>}> the environment every use of the shot plays in, use by use: a use without a plate keeps the environment of its place with no camera, and one whose place has none is null — it needs no image and stops nothing but its own 3D
     */
    public static function usesOf(array $group, array $uses): array
    {
        return array_map(static function (array $use) use ($group): array {
            $background = (string) ($use['background'] ?? '');
            $pin = $background === '' ? self::placePin($group, (string) ($use['location'] ?? '')) : self::pinOf($group, $background);

            return array_intersect_key($use, array_flip(['use_id', 'start_ms', 'end_ms', 'location', 'background', 'zone']))
                + ['environment' => ($pin['location'] ?? null) === ($use['location'] ?? null) ? $pin : null];
        }, $uses);
    }

    /**
     * What one continuous shot is built in. Every use is held by its own pin first (pinProblem()). Several backgrounds of one
     * place are one set seen by one moving camera; two places, or two states of the same things, are not, and are reported
     * with the uses that ask for them instead of the first one being taken for the whole shot.
     *
     * @param  list<array<string, mixed>>  $uses  usesOf() as the approved shot plan holds it
     * @param  array<string, Video3DEnvironment>  $environments  the intact environments of the project by id
     * @param  ?array<string, mixed>  $inUse  the group approved now
     * @return array{layout: ?array{pin: array<string, mixed>, background: ?string, manifest: array<string, mixed>, stands: list<array{position: list<float>, axis: ?string, bearing_deg: ?float}>, assumptions: list<string>}, problems: list<array{ref: string, state: string, blocking: bool, message: string}>}
     */
    public static function ofShot(string $shotId, array $uses, array $environments, ?array $inUse): array
    {
        $problems = [];
        $add = static function (array $rows, string $state, string $message, bool $blocking = true) use (&$problems, $shotId): void {
            $problems[] = ['ref' => implode(',', array_column($rows, 'use_id')), 'state' => $state, 'blocking' => $blocking, 'message' => "Shot {$shotId}, ".implode('; ', array_map(static fn (array $use): string => "{$use['use_id']} ({$use['start_ms']}–{$use['end_ms']} ms".implode('', array_map(static fn (string $id): string => ', '.$id, array_filter([$use['location'], $use['background']]))).')', $rows)).": {$message}"];
        };
        $placed = array_values(array_filter($uses, static fn (array $use): bool => $use['environment'] !== null));
        $without = array_values(array_filter($uses, static fn (array $use): bool => $use['environment'] === null));

        if ($without !== []) {
            $add($without, 'missing', 'không ghim được mặt bằng nào — phần 3D của lần dùng này chưa dựng được; ảnh và video 2D không bị ảnh hưởng.', $placed === []);
        }

        $first = $placed[0] ?? null;

        if ($first === null) {
            return ['layout' => null, 'problems' => $problems];
        }

        if (count(array_unique(array_column(array_column($placed, 'environment'), 'location'))) > 1) {
            $add($placed, 'unsupported', 'một shot liên tục đổi địa điểm — bản 3D không dựng được hai nơi trong một cú máy. Tách shot ở kế hoạch Phase 7.');

            return ['layout' => null, 'problems' => $problems];
        }

        $stale = [];

        foreach ($placed as $use) {
            $problem = self::pinProblem($use, $environments[$use['environment']['environment_id']] ?? null, $inUse['places'][$use['environment']['location']] ?? null);

            if ($problem !== null) {
                $stale[$problem][] = $use;
            }
        }

        foreach ($stale as $problem => $rows) {
            $add($rows, 'stale', $problem);
        }

        if ($stale !== []) {
            return ['layout' => null, 'problems' => $problems];
        }

        $environment = $environments[$first['environment']['environment_id']];
        $manifest = $environment->manifest();
        $plated = array_values(array_filter($placed, static fn (array $use): bool => self::pinsBackground($use['environment'])));
        $states = [];

        foreach ($plated as $use) {
            // What stands in the set and how it is lit must be the same; the space an action takes may move along in one shot.
            $states[CanonicalJson::hash(array_intersect_key($manifest['backgrounds'][$use['background']], ['lighting_id' => true, 'objects' => true, 'absent' => true]))][] = $use;
        }

        if (count($states) > 1) {
            $add(array_merge(...array_values($states)), 'unsupported', 'các ảnh nền của shot cần vật thể hoặc ánh sáng khác nhau mà không có mốc đổi trạng thái — tách shot ở kế hoạch Phase 7 hoặc dùng chung một trạng thái ở Phase 5.');

            return ['layout' => null, 'problems' => $problems];
        }

        $shown = $plated[0] ?? $first;
        $cameras = $environment->cameras();
        $stands = array_filter(array_map(static fn (array $use): ?array => MotoEnvironmentBuilder::stand($manifest, $cameras[$use['background'] ?? ''] ?? null, $use['zone'] ?? null, $use['background'] ?? null), $placed));

        return [
            'layout' => ['pin' => $shown['environment'], 'background' => $shown['background'], 'manifest' => $manifest, 'stands' => array_values(array_unique($stands, SORT_REGULAR)), 'assumptions' => array_values((array) $environment->assumptions_json)],
            'problems' => $problems,
        ];
    }

    /**
     * @param  array<string, mixed>  $use  a use of usesOf() that has an environment
     * @param  ?Video3DEnvironment  $pinned  the intact environment its pin names, null when it is gone or no longer whole
     * @param  ?array<string, mixed>  $now  the place of that use in the group approved now
     * @return ?string why the pin of the use no longer holds: the build it names is not there as it was pinned, or the place — and, for a use with a plate, the camera or the state of that plate — approved now is another. A background the use does not play on is not asked about, and neither is the id of the build in use: a build made again with the same set and the same background is the same environment
     */
    private static function pinProblem(array $use, ?Video3DEnvironment $pinned, ?array $now): ?string
    {
        $pin = $use['environment'];
        $background = (string) ($use['background'] ?? '');

        if ($pinned === null || (string) $pinned->location_key !== $pin['location'] || $use['location'] !== $pin['location'] || ! hash_equals((string) $pinned->manifest_sha256, (string) $pin['manifest_sha256'])) {
            return "bản dựng 3D của {$pin['location']} mà shot ghim không còn nguyên vẹn — dựng, duyệt lại mặt bằng rồi lập lại kế hoạch shot.";
        }

        if (($now['manifest_sha256'] ?? null) !== $pin['manifest_sha256']) {
            return "mặt bằng {$pin['location']} đang dùng không phải bản dựng rev {$pin['revision']} mà shot ghim — duyệt lại bản đó hoặc lập lại kế hoạch shot.";
        }

        if ($background === '') {
            return null;
        }

        if (! MotoEnvironmentBuilder::hasCameras((string) $pinned->builder_version)) {
            return self::matchesBackgroundPin($pin, ['location' => $pin['location'], 'background' => $background, 'manifest_sha256' => $now['manifest_sha256'], 'background_sha256' => $now['backgrounds'][$background] ?? ''])
                ? null
                : "trạng thái bối cảnh {$background} đang dùng không phải trạng thái mà shot ghim ở bản dựng rev {$pin['revision']} — duyệt lại mặt bằng rồi lập lại kế hoạch shot.";
        }

        return match (true) {
            $pin['camera_sha256'] === null, ($pinned->cameras()[$background]['sha256'] ?? null) !== $pin['camera_sha256'] => "bản dựng rev {$pin['revision']} của {$pin['location']} không còn góc máy {$background} mà shot ghim — dựng, duyệt lại mặt bằng rồi lập lại kế hoạch shot.",
            ($now['cameras'][$background] ?? null) !== $pin['camera_sha256'] => "góc máy {$background} đang dùng không phải góc mà shot ghim ở bản dựng rev {$pin['revision']} — lập lại kế hoạch shot theo góc mới.",
            default => null,
        };
    }

    /** @param array<string, mixed> $group @return ?array<string, mixed> pinOf() for a place seen without a plate: its environment with no background */
    private static function placePin(array $group, string $location): ?array
    {
        $place = $group['places'][$location] ?? null;

        return $place === null ? null : self::pin($group, $location, $place, null);
    }

    /** @param array<string, mixed> $pin @return bool whether a pin names a background — by its camera or by its state — and not a place alone */
    private static function pinsBackground(array $pin): bool
    {
        return ($pin['camera_sha256'] ?? null) !== null || ($pin['background_sha256'] ?? null) !== null;
    }

    /**
     * The one answer to whether something made for a background — an image, a shot — still stands for it. The id and the
     * revision of the environment are not asked: a build made again with the same set and the same background is the same.
     *
     * @param  array<string, mixed>  $storedPin  the pin kept with what was made, empty when it keeps none
     * @param  array<string, mixed>  $currentPin  pinOf() of the background now, empty when it has none
     * @return bool for a background pinned by its state: the place, the background, the set and the state are all there and the same. For one pinned by its camera: the camera is the same, as it always was asked. A pin that misses what its kind needs, or is of the other kind, never matches
     */
    public static function matchesBackgroundPin(array $storedPin, array $currentPin): bool
    {
        $keys = array_key_exists('background_sha256', $currentPin) || array_key_exists('background_sha256', $storedPin)
            ? ['location', 'background', 'manifest_sha256', 'background_sha256']
            : ['camera_sha256'];

        foreach ($keys as $key) {
            if (! is_string($currentPin[$key] ?? null) || $currentPin[$key] === '' || ($storedPin[$key] ?? null) !== $currentPin[$key]) {
                return false;
            }
        }

        return true;
    }

    /** @param ?array<string, mixed> $group @return bool whether a group read back from a run is whole: its hash is the one of its places */
    public static function whole(?array $group): bool
    {
        return is_array($group) && ($group['version'] ?? null) === self::VERSION && is_string($group['hash'] ?? null)
            && hash_equals($group['hash'], CanonicalJson::hash(array_diff_key($group, ['hash' => true])));
    }

    /**
     * @param  ?array<string, mixed>  $group  the approved group, null for a set without floor plans
     * @return ?array{location: string, environment_id: string, revision: int, manifest_sha256: string, camera_sha256: ?string, group_sha256: string, background?: string, background_sha256?: string} what an image, a hand-off and a shot name of the environment of one background; null when the group has none. A background without a camera is named by itself and by the hash of its state, its camera_sha256 null
     */
    public static function pinOf(?array $group, string $background): ?array
    {
        foreach ((array) ($group['places'] ?? []) as $location => $place) {
            if (isset($place['cameras'][$background])) {
                return self::pin($group, (string) $location, $place, (string) $place['cameras'][$background]);
            }

            if (isset($place['backgrounds'][$background])) {
                return self::pin($group, (string) $location, $place, null) + ['background' => $background, 'background_sha256' => (string) $place['backgrounds'][$background]];
            }
        }

        return null;
    }

    /** @return array{location: string, environment_id: string, revision: int, manifest_sha256: string, camera_sha256: ?string, group_sha256: string} */
    private static function pin(array $group, string $location, array $place, ?string $camera): array
    {
        return [
            'location' => $location,
            'environment_id' => (string) $place['environment_id'],
            'revision' => (int) $place['revision'],
            'manifest_sha256' => (string) $place['manifest_sha256'],
            'camera_sha256' => $camera,
            'group_sha256' => (string) $group['hash'],
        ];
    }
}
