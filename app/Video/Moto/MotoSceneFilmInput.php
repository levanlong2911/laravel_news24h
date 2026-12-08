<?php

declare(strict_types=1);

namespace App\Video\Moto;

use RuntimeException;

/**
 * The input of the staging of a film (moto-scenes-input-v9 and moto-scenes-input-v10): selected fields of the approved
 * moto-script-v4, of the design that script pinned and of the approved location text, the uses (U001, …) and the
 * evidence index (SRC_…) PHP builds from them, and the operation catalog the release pins. Every value is sent as its
 * source has it; nothing is summarised, estimated or added. The tables the check and the hand-off read (uses, evidence
 * ids with their paths and values, the ids each reference may take and the script fields PHP passes on) are returned in
 * the context, so a run checked again later, and every step reading its hand-off, reads the same ids and the same values.
 * The two inputs differ in the design alone: v9 sends the parts the beats reach, v10 every part and connection.
 */
final class MotoSceneFilmInput
{
    /** @var list<string> the inputs this class builds */
    public const INPUT_FORMATS = [MotoContract::SCENES_INPUT_V9, MotoContract::SCENES_INPUT_V10];

    /** @var list<string> the fields of the story the staging is sent */
    public const STORY_KEYS = ['main_idea', 'logline', 'hero_beat', 'final_payoff'];

    /** @var list<string> the fields of a character the staging is sent */
    public const CHARACTER_KEYS = ['id', 'role_id', 'description'];

    /** @var list<string> the fields of a beat the staging is sent, in this order */
    public const BEAT_KEYS = ['id', 'act', 'duration_ms', 'purpose', 'visual_intent', 'action', 'result', 'character_ids', 'part_refs', 'feature_refs', 'transition_intent'];

    /** @var list<string> the fields of a beat PHP passes on to the steps after Phase 6 without sending them to the model */
    public const HANDOFF_BEAT_KEYS = ['id', 'act', 'duration_ms', 'visual_intent', 'transition_intent', 'sound_intent', 'overlay_text'];

    /** @var list<string> the fields of a part the staging is sent: no surface, colour or material */
    public const PART_KEYS = ['id', 'kind', 'name', 'description', 'extent'];

    /** @var list<string> the fields of a feature the staging is sent */
    public const FEATURE_KEYS = ['id', 'name', 'purpose', 'visible_expression', 'parts'];

    /** @var list<string> the fields of a connection the staging is sent */
    public const CONNECTION_KEYS = ['id', 'kind', 'between', 'description'];

    /** @var list<string> the fields of an object of a location the staging is sent */
    public const OBJECT_KEYS = ['id', 'name', 'zone', 'description', 'material', 'position', 'condition', 'present'];

    /** @var list<string> the fields of a background the staging is sent besides its id, name, location, uses, visible objects and changes */
    public const BACKGROUND_KEYS = ['time_of_day', 'lighting', 'weather', 'ground'];

    /**
     * @param  array<string, mixed>  $script  the data of the approved moto-script-v4 answer
     * @param  array{aspect_ratio: string, actual_duration_ms: int}  $variables  the aspect ratio the script pinned and the length of its checked timeline
     * @param  array<string, mixed>  $design  the data of the moto-design-v4 design the script pinned, decoded as its run pinned it
     * @param  array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, unplated: list<array<string, mixed>>}  $locations  the approved location text, decoded from its compact rows (MotoLocationPlanner::compactData())
     * @param  array<string, mixed>  $catalog  the readable operation catalog the release pins
     * @param  string  $inputFormat  one of INPUT_FORMATS: moto-scenes-input-v9 sends the parts the beats reach, moto-scenes-input-v10 the whole design
     * @return array{payload: array<string, mixed>, context: array<string, mixed>}
     *
     * @throws RuntimeException when the input format is not one this class builds, a beat, feature or connection names a part or feature the design does not have, a use names a beat the script does not have or a portion without a positive sequence, two uses share their beat, sequence and background, or two evidence entries get one id: no run, no model call
     */
    public static function build(array $script, array $variables, array $design, array $locations, array $catalog, string $inputFormat = MotoContract::SCENES_INPUT_V9): array
    {
        if (! in_array($inputFormat, self::INPUT_FORMATS, true)) {
            throw new RuntimeException("Đầu vào dàn dựng {$inputFormat} không có trong ".implode(', ', self::INPUT_FORMATS).' — không dựng được đầu vào, không gọi model.');
        }

        $beats = array_values(array_map(
            static fn (array $beat): array => array_combine(self::BEAT_KEYS, array_map(static fn (string $key): mixed => $beat[$key] ?? null, self::BEAT_KEYS)),
            array_values(array_filter((array) ($script['beats'] ?? []), 'is_array')),
        ));
        $story = array_combine(self::STORY_KEYS, array_map(static fn (string $key): mixed => $script['story'][$key] ?? null, self::STORY_KEYS));
        $characters = array_values(array_map(
            static fn (array $character): array => array_combine(self::CHARACTER_KEYS, array_map(static fn (string $key): mixed => $character[$key] ?? null, self::CHARACTER_KEYS)),
            array_values(array_filter((array) ($script['characters'] ?? []), 'is_array')),
        ));
        $designInput = self::designInput($beats, $design, $inputFormat === MotoContract::SCENES_INPUT_V10);
        $uses = self::uses($beats, $locations);
        $placesInput = array_values(array_map(static fn (array $place): array => [
            'id' => (string) $place['id'],
            'name' => $place['name'],
            'setting' => $place['setting'],
            'space' => $place['space'],
            'architecture' => $place['set_design']['architecture'],
            'zones' => array_values(array_map(static fn (array $zone): array => array_intersect_key($zone, array_flip(['id', 'name', 'purpose', 'description'])), (array) $place['zones'])),
            'objects' => array_values(array_map(
                static fn (array $object): array => ['ref' => self::objectRef((string) $place['id'], (string) $object['id'])] + array_combine(self::OBJECT_KEYS, array_map(static fn (string $key): mixed => $object[$key] ?? null, self::OBJECT_KEYS)),
                (array) $place['set_design']['objects'],
            )),
        ], (array) $locations['locations']));
        $backgroundsInput = array_values(array_map(static function (array $background) use ($uses): array {
            $location = (string) $background['location'];

            return [
                'id' => (string) $background['id'],
                'name' => $background['name'],
                'location' => $location,
                'uses' => array_values(array_column(array_filter($uses, static fn (array $use): bool => $use['background'] === (string) $background['id']), 'id')),
            ] + array_combine(self::BACKGROUND_KEYS, array_map(static fn (string $key): mixed => $background[$key] ?? null, self::BACKGROUND_KEYS)) + [
                'visible_objects' => array_values(array_map(static fn (mixed $id): string => self::objectRef($location, (string) $id), (array) $background['visible_objects'])),
                'set_changes' => array_values(array_map(static fn (array $change): array => ['ref' => self::objectRef($location, (string) $change['ref'])] + array_diff_key($change, ['ref' => true]), (array) $background['set_state']['changes'])),
            ];
        }, (array) $locations['backgrounds']));
        $operations = MotoSceneOperations::forModel($catalog);
        $evidence = self::evidence($story, $characters, $beats, $designInput, $placesInput, $backgroundsInput, $uses);

        $payload = [
            'input_format' => $inputFormat,
            'variables' => ['aspect_ratio' => $variables['aspect_ratio'], 'actual_duration_ms' => $variables['actual_duration_ms']],
            'story' => $story,
            'characters' => $characters,
            'beats' => $beats,
            'design' => $designInput,
            'locations' => $placesInput,
            'backgrounds' => $backgroundsInput,
            'uses' => $uses,
            'operations' => $operations,
            'evidence' => $evidence,
        ];

        return [
            'payload' => $payload,
            'context' => [
                'beats' => array_values(array_map(static fn (array $beat): array => ['id' => (string) $beat['id']], $beats)),
                'characters' => array_values(array_map(static fn (array $character): string => (string) $character['id'], $characters)),
                'parts' => array_values(array_column($designInput['parts'], 'id')),
                'features' => array_values(array_column($designInput['features'], 'id')),
                'locations' => array_combine(
                    array_column($placesInput, 'id'),
                    array_map(static fn (array $place): array => ['zones' => array_values(array_column($place['zones'], 'id')), 'objects' => array_values(array_map('strval', array_column($place['objects'], 'id')))], $placesInput),
                ),
                'uses' => $uses,
                'evidence' => array_combine(
                    array_column($evidence, 'id'),
                    array_map(static fn (array $entry): array => ['path' => $entry['path'], 'value' => $entry['value']], $evidence),
                ),
                'operations' => $catalog,
                'script' => [
                    'beats' => array_values(array_map(
                        static fn (array $beat): array => array_combine(self::HANDOFF_BEAT_KEYS, array_map(static fn (string $key): mixed => $beat[$key] ?? null, self::HANDOFF_BEAT_KEYS)),
                        array_values(array_filter((array) ($script['beats'] ?? []), 'is_array')),
                    )),
                    'music_brief' => $script['music_brief'] ?? null,
                    'total_ms' => $variables['actual_duration_ms'],
                ],
            ],
        ];
    }

    /** @return string the reference of an object of a location: the object id of the set within the location it belongs to */
    public static function objectRef(string $location, string $object): string
    {
        return "object:{$location}/{$object}";
    }

    /**
     * The parts of the design the staging is sent. The whole design (moto-scenes-input-v10): every part and every
     * connection of the design, in its order, whatever the beats reference. Otherwise (moto-scenes-input-v9) taken in
     * this order and never further: the part_refs of the beats; the parts of the features the beats reference; the other
     * end of every connection that joins one of those parts. Each part once, with its extent and units as the design
     * states them; the features are those the beats reference in both.
     *
     * @param  list<array<string, mixed>>  $beats
     * @param  array<string, mixed>  $design
     * @param  bool  $whole  whether every part and connection of the design is sent (moto-scenes-input-v10)
     * @return array{coordinate_system: mixed, parts: list<array<string, mixed>>, features: list<array<string, mixed>>, connections: list<array<string, mixed>>}
     *
     * @throws RuntimeException when a beat or feature names a part or feature the design does not have, or a connection sent names no part or a part the design does not have
     */
    private static function designInput(array $beats, array $design, bool $whole): array
    {
        $parts = array_column(array_values(array_filter((array) ($design['parts'] ?? []), 'is_array')), null, 'id');
        $features = array_column(array_values(array_filter((array) ($design['features'] ?? []), 'is_array')), null, 'id');
        $wanted = [];
        $wantedFeatures = [];

        foreach ($beats as $beat) {
            foreach ((array) $beat['part_refs'] as $part) {
                isset($parts[$part]) || throw new RuntimeException("Beat {$beat['id']} nhắc part {$part}, thiết kế mà kịch bản ghim không có — không dựng được đầu vào dàn dựng, không gọi model.");
                $wanted[$part] = true;
            }

            foreach ((array) $beat['feature_refs'] as $feature) {
                isset($features[$feature]) || throw new RuntimeException("Beat {$beat['id']} nhắc feature {$feature}, thiết kế mà kịch bản ghim không có — không dựng được đầu vào dàn dựng, không gọi model.");
                $wantedFeatures[$feature] = true;
            }
        }

        foreach (array_keys($wantedFeatures) as $feature) {
            foreach ((array) $features[$feature]['parts'] as $part) {
                isset($parts[$part]) || throw new RuntimeException("Feature {$feature} nhắc part {$part}, thiết kế mà kịch bản ghim không có — không dựng được đầu vào dàn dựng, không gọi model.");
                $wanted[$part] = true;
            }
        }

        if ($whole) {
            $wanted = array_fill_keys(array_keys($parts), true);
        }

        $direct = $wanted;
        $connections = [];

        foreach (array_values(array_filter((array) ($design['connections'] ?? []), 'is_array')) as $connection) {
            $between = array_values(array_map('strval', (array) ($connection['between'] ?? [])));

            if ($whole && $between === []) {
                throw new RuntimeException("Connection {$connection['id']} của thiết kế mà kịch bản ghim không nối part nào — không dựng được đầu vào dàn dựng, không gọi model.");
            }

            if (! $whole && array_intersect($between, array_keys($direct)) === []) {
                continue;
            }

            foreach ($between as $part) {
                isset($parts[$part]) || throw new RuntimeException("Connection {$connection['id']} nối part {$part}, thiết kế mà kịch bản ghim không có — không dựng được đầu vào dàn dựng, không gọi model.");
                $wanted[$part] = true;
            }

            $connections[] = array_combine(self::CONNECTION_KEYS, array_map(static fn (string $key): mixed => $connection[$key] ?? null, self::CONNECTION_KEYS));
        }

        return [
            'coordinate_system' => $design['motorcycle']['coordinate_system'] ?? null,
            'parts' => array_values(array_map(
                static fn (array $part): array => array_combine(self::PART_KEYS, array_map(static fn (string $key): mixed => $part[$key] ?? null, self::PART_KEYS)),
                array_values(array_filter($parts, static fn (array $part): bool => isset($wanted[$part['id']]))),
            )),
            'features' => array_values(array_map(
                static fn (array $feature): array => array_combine(self::FEATURE_KEYS, array_map(static fn (string $key): mixed => $feature[$key] ?? null, self::FEATURE_KEYS)),
                array_values(array_filter($features, static fn (array $feature): bool => isset($wantedFeatures[$feature['id']]))),
            )),
            'connections' => $connections,
        ];
    }

    /**
     * The uses of the staging: one beat portion on one background, or a portion no background serves, from the
     * assignments of the approved location text; ordered by the beat in the script, then by the sequence of the portion,
     * then by the background id (a portion two backgrounds serve is two uses), and numbered U001, U002, … in that order.
     *
     * @param  list<array<string, mixed>>  $beats
     * @param  array{backgrounds: list<array<string, mixed>>, unplated: list<array<string, mixed>>}  $locations
     * @return list<array{id: string, beat: string, portion: string, sequence: int, background: string, location: string, zone: string}>
     *
     * @throws RuntimeException when a use names a beat the script does not have, has no portion or no positive sequence, or two uses share their beat, sequence and background
     */
    private static function uses(array $beats, array $locations): array
    {
        $position = array_flip(array_values(array_map(static fn (array $beat): string => (string) $beat['id'], $beats)));
        $entries = [];

        foreach ((array) $locations['backgrounds'] as $background) {
            foreach ((array) $background['uses'] as $use) {
                $entries[] = ['beat' => (string) ($use['beat'] ?? ''), 'portion' => (string) ($use['part'] ?? ''), 'sequence' => $use['sequence'] ?? null, 'background' => (string) $background['id'], 'location' => (string) $background['location'], 'zone' => (string) ($use['zone'] ?? '')];
            }
        }

        foreach ((array) ($locations['unplated'] ?? []) as $entry) {
            $entries[] = ['beat' => (string) ($entry['beat'] ?? ''), 'portion' => (string) ($entry['part'] ?? ''), 'sequence' => $entry['sequence'] ?? null, 'background' => '', 'location' => '', 'zone' => ''];
        }

        $keys = [];

        foreach ($entries as $entry) {
            if (! isset($position[$entry['beat']]) || trim($entry['portion']) === '' || ! is_int($entry['sequence']) || $entry['sequence'] < 1) {
                throw new RuntimeException('Phân công phần beat '.json_encode($entry, JSON_UNESCAPED_UNICODE).' của bộ địa điểm thiếu beat có trong kịch bản, tên phần hoặc thứ tự nguyên dương — không tạo bảng use, không gọi model.');
            }

            $key = $entry['beat'].'|'.$entry['sequence'].'|'.$entry['background'];

            if (isset($keys[$key])) {
                throw new RuntimeException("Bộ địa điểm khai hai lần phần thứ {$entry['sequence']} của {$entry['beat']} trên ".($entry['background'] === '' ? 'unplated' : $entry['background']).' — không tạo bảng use, không gọi model.');
            }

            $keys[$key] = true;
        }

        usort($entries, static fn (array $one, array $other): int => [$position[$one['beat']], $one['sequence'], $one['background']] <=> [$position[$other['beat']], $other['sequence'], $other['background']]);
        $width = max(3, strlen((string) count($entries)));

        return array_values(array_map(
            static fn (array $entry, int $index): array => ['id' => 'U'.str_pad((string) ($index + 1), $width, '0', STR_PAD_LEFT)] + $entry,
            $entries,
            array_keys($entries),
        ));
    }

    /**
     * The evidence index: one entry for each of these fields, with an id made from its path and its value copied as the
     * source has it — story main_idea, logline and final_payoff; each character's description; each beat's purpose,
     * visual_intent, action, result and transition_intent; each part's description and extent; each feature's purpose and
     * visible_expression; each connection's description; each location's space and architecture, each zone's purpose and
     * description and each object's description, position, condition and present; each background's time_of_day,
     * lighting, weather, ground, visible_objects and each of its set changes; each use's portion. An empty text is not
     * indexed. The id is SRC_ and the ids of the path in capitals joined by _, such as SRC_B01_ACTION or
     * SRC_LOC01_O02_DESCRIPTION; the path names every record by its id, such as locations.LOC01.objects.O02.description.
     *
     * @param  array<string, mixed>  $story
     * @param  list<array<string, mixed>>  $characters
     * @param  list<array<string, mixed>>  $beats
     * @param  array{parts: list<array<string, mixed>>, features: list<array<string, mixed>>, connections: list<array<string, mixed>>}  $design
     * @param  list<array<string, mixed>>  $places
     * @param  list<array<string, mixed>>  $backgrounds
     * @param  list<array<string, mixed>>  $uses
     * @return list<array{id: string, path: string, value: mixed}>
     *
     * @throws RuntimeException when two entries get one id
     */
    private static function evidence(array $story, array $characters, array $beats, array $design, array $places, array $backgrounds, array $uses): array
    {
        $index = [];
        $add = static function (array $segments, string $path, mixed $value) use (&$index): void {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                return;
            }

            $id = 'SRC_'.strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', implode('_', $segments)));

            if (isset($index[$id])) {
                throw new RuntimeException("Hai dẫn chứng cùng mã {$id} ({$index[$id]['path']} và {$path}) — không dựng được chỉ mục dẫn chứng, không gọi model.");
            }

            $index[$id] = ['id' => $id, 'path' => $path, 'value' => $value];
        };

        foreach (['main_idea', 'logline', 'final_payoff'] as $key) {
            $add(['STORY', $key], "story.{$key}", $story[$key] ?? null);
        }

        foreach ($characters as $character) {
            $add([$character['id'], 'description'], "characters.{$character['id']}.description", $character['description']);
        }

        foreach ($beats as $beat) {
            foreach (['purpose', 'visual_intent', 'action', 'result', 'transition_intent'] as $key) {
                $add([$beat['id'], $key], "beats.{$beat['id']}.{$key}", $beat[$key]);
            }
        }

        foreach ($design['parts'] as $part) {
            foreach (['description', 'extent'] as $key) {
                $add([$part['id'], $key], "design.parts.{$part['id']}.{$key}", $part[$key]);
            }
        }

        foreach ($design['features'] as $feature) {
            foreach (['purpose', 'visible_expression'] as $key) {
                $add([$feature['id'], $key], "design.features.{$feature['id']}.{$key}", $feature[$key]);
            }
        }

        foreach ($design['connections'] as $connection) {
            $add([$connection['id'], 'description'], "design.connections.{$connection['id']}.description", $connection['description']);
        }

        foreach ($places as $place) {
            foreach (['space', 'architecture'] as $key) {
                $add([$place['id'], $key], "locations.{$place['id']}.{$key}", $place[$key]);
            }

            foreach ($place['zones'] as $zone) {
                foreach (['purpose', 'description'] as $key) {
                    $add([$place['id'], $zone['id'], $key], "locations.{$place['id']}.zones.{$zone['id']}.{$key}", $zone[$key] ?? null);
                }
            }

            foreach ($place['objects'] as $object) {
                foreach (['description', 'position', 'condition', 'present'] as $key) {
                    $add([$place['id'], $object['id'], $key], "locations.{$place['id']}.objects.{$object['id']}.{$key}", $object[$key]);
                }
            }
        }

        foreach ($backgrounds as $background) {
            foreach ([...self::BACKGROUND_KEYS, 'visible_objects'] as $key) {
                $add([$background['id'], $key], "backgrounds.{$background['id']}.{$key}", $background[$key]);
            }

            foreach ($background['set_changes'] as $change) {
                $object = substr((string) strrchr($change['ref'], '/'), 1);
                $add([$background['id'], 'change', $object], "backgrounds.{$background['id']}.set_changes.{$object}", $change);
            }
        }

        foreach ($uses as $use) {
            $add([$use['id'], 'portion'], "uses.{$use['id']}.portion", $use['portion']);
        }

        return array_values($index);
    }
}
