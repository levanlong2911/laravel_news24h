<?php

declare(strict_types=1);

namespace App\Video\Moto;

final class MotoLocationPlanner
{
    public const VERSION = 'moto-locations-plan-v1';

    /** @var string the plan of a location dossier (moto-locations-v3): plates composed from the layout and the conditions of their use, each with the fit code read from the numbers (MotoLocationsCheck::fit) — fits only when at least one comparison was made and none failed or went unverified, with what was verified and what was not; a plan of VERSION is built exactly as before */
    public const DOSSIER_VERSION = 'moto-locations-plan-v2';

    /** @var string the plan of a set design dossier (moto-locations-v4): the plan of a dossier whose plate prompts are joined by code from the one design of the place, the state its set stands in for the plate, the camera and the lighting plan — no description the answer wrote a second time */
    public const SET_DESIGN_VERSION = 'moto-locations-plan-v3';

    /** @var string the plan of the locations of a film (moto-locations-v5): every background of a known location with the prompt parts code joins from the fields of the answer — the space and architecture of its place, the objects it shows as they stand in this view, its composition and camera, its time, light, weather and ground, what it avoids — beside the record the Locations screen shows; the beats each continuity entry and each portion of a beat reach are derived from the uses of the backgrounds */
    public const FILM_VERSION = 'moto-locations-plan-v4';

    public const COMPACT_VERSION = 'moto-locations-plan-v5';

    /** @var string the plan of the story world release (moto-locations-v6 with moto-locations-input-v7): the plan of COMPACT_VERSION whose prompt parts are joined cleanly — each piece of a joined list loses the commas, semicolons, colons and full stops left at its end before it is joined, and a weather of "indoor" adds no part. Taken only by a run that pins it as its context's planner_version; every other run of moto-locations-v6 derives COMPACT_VERSION as before */
    public const STORY_WORLD_VERSION = 'moto-locations-plan-v6';

    /** @var list<string> the kinds of place rendered in the style of open ground */
    private const OPEN_KINDS = ['yard', 'road'];

    /**
     * @param  array<string, mixed>  $reference  video.moto.locations.reference
     * @param  string  $version  the planner version whose look is asked for
     * @return array<string, string> the look code gives every plate of a dossier of that planner, by plate style
     */
    public static function style(array $reference, string $version = self::DOSSIER_VERSION): array
    {
        return array_map('strval', (array) ($reference['variants'][$version]['style'] ?? []));
    }

    /**
     * moto-locations-v6 plans through film(); every earlier format is chỉ đọc lịch sử — kept so a stored location set of the
     * retired flow derives the same plan when its run is read again. No run of those formats is prepared any more.
     *
     * @param  array<string, mixed>  $document  a moto Phase 5 document that passed its schema
     * @param  array<string, mixed>  $context  the check context pinned with the run
     * @return array{version: string, locations: list<array<string, mixed>>, images: list<array<string, mixed>>, unplated: list<array<string, mixed>>, unresolved: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, continuity: list<array<string, mixed>>, script_continuity: list<array<string, mixed>>} the places of the answer, then every plate in the order the script first uses it, each with the parts its prompt is built from; only a blocking conflict holds a plate back, in the shape the Locations screen and the shot hand-off read
     */
    public static function plan(array $document, array $context): array
    {
        if (($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V6) {
            $clean = ($context['planner_version'] ?? null) === self::STORY_WORLD_VERSION;

            return ['version' => $clean ? self::STORY_WORLD_VERSION : self::COMPACT_VERSION] + self::film(self::compactData($document['data']), $context, $clean);
        }

        if (($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V5) {
            return self::film((array) $document['data'], $context);
        }

        $setDesign =($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V4;
        $data = $setDesign ? MotoSetDesign::normalize((array) $document['data']) : (array) $document['data'];
        $places = array_column(array_values((array) $data['locations']), null, 'id');
        $position = array_flip(array_column((array) $context['beats'], 'id'));
        $blocking = array_values(array_map(self::conflict(...), array_filter((array) $data['conflicts'], static fn (array $conflict): bool => (bool) $conflict['blocking'])));
        $continuity = array_values((array) $data['continuity']);
        $backgrounds = array_values((array) $data['backgrounds']);
        $first = static fn (array $background): int => min(array_map(static fn (array $use): int => $position[$use['beat']] ?? PHP_INT_MAX, (array) $background['uses']));
        usort($backgrounds, static fn (array $a, array $b): int => $first($a) <=> $first($b));
        $rows = [];
        $dossier = $setDesign || ($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V3;
        $fit = $dossier ? MotoLocationsCheck::fit($data, $context) : ['findings' => [], 'verified' => [], 'skipped' => []];
        $usability = $fit['findings'];
        $held = array_values(array_map(static fn (array $finding): array => array_intersect_key($finding, array_flip(['kind', 'beats', 'backgrounds', 'evidence', 'blocking', 'note'])) + ['origin' => 'code'], array_filter($usability, static fn (array $finding): bool => $finding['blocking'])));

        foreach ($backgrounds as $background) {
            $id = (string) $background['id'];
            $beats = array_values(array_unique(array_column((array) $background['uses'], 'beat')));
            $mine = [
                ...array_values(array_filter($blocking, static fn (array $conflict): bool => in_array($id, $conflict['backgrounds'], true) || array_intersect($beats, $conflict['beats']) !== [])),
                ...array_map(self::conflict(...), array_values(array_filter($held, static fn (array $conflict): bool => in_array($id, $conflict['backgrounds'], true)))),
            ];
            $place = $places[$background['location']] ?? null;
            $read = array_values(array_filter($usability, static fn (array $finding): bool => in_array($id, $finding['backgrounds'], true)));
            $zone = $dossier && $background['subject_zone'] !== null ? (array_column((array) ($place['zones'] ?? []), null, 'id')[$background['subject_zone']] ?? null) : null;
            $passed = array_values((array) ($fit['verified'][$id] ?? []));
            $rows[] = [
                'id' => $id,
                'name' => (string) $background['name'],
                'kind' => 'location',
                'style' => ($dossier ? ($place['setting'] ?? null) === 'exterior' : in_array($place['kind'] ?? null, self::OPEN_KINDS, true)) ? 'open_ground' : 'location',
                'source' => ['type' => 'location', 'id' => (string) $background['location'], 'state' => null, 'evidence' => [], 'reason' => null],
                'state' => null,
                'location' => $place,
                'uses' => $beats,
                'parts' => array_map(static fn (array $use): array => $use + ['tour_stop' => null], (array) $background['uses']),
                'sharing' => (string) $background['sharing'],
                'light' => [
                    'description' => $background['light']['description'],
                    'evidence' => $background['light']['evidence'] === null ? null : $background['light']['evidence'] + ['tour_stop' => null],
                    'reason' => $background['light']['reason'],
                ],
                'condition' => [],
                'details' => array_map(static fn (array $detail): array => ['evidence' => $detail['evidence'] === null ? null : $detail['evidence'] + ['tour_stop' => null]] + $detail, (array) $background['details']),
                'support' => array_values((array) $background['support']),
                'ground' => $background['ground'],
                'design_refs' => [],
                'lighting_signature' => false,
                'must_show' => array_values((array) $background['must_show']),
                'avoid' => array_values((array) $background['avoid']),
                'shot_changes' => array_values((array) $background['shot_changes']),
                'assumptions' => array_values((array) $background['assumptions']),
                'conflicts' => $mine,
                'blocked' => $mine !== [],
                'continuity' => array_values(array_filter($continuity, static fn (array $entry): bool => in_array($id, (array) $entry['backgrounds'], true))),
                'script_continuity' => [],
                'prompt_parts' => match (true) {
                    $setDesign => self::setDesignParts($background, $place, $zone),
                    $dossier => self::dossierParts($background, $place, $zone),
                    default => self::promptParts($background, $place),
                },
                'order' => count($rows),
            ] + ($setDesign ? [
                'camera' => $background['camera'],
                'lighting_plan' => $background['lighting_plan'],
                'set' => $background['set'],
                'visible' => $place === null ? [] : MotoSetDesign::shown($place, $background),
            ] : []) + ($dossier ? [
                'subject_zone' => $zone,
                'landmarks' => array_values((array) $background['landmarks']),
                'conditions' => [
                    'time_of_day' => $background['time_of_day'],
                    'light_direction' => $background['light']['direction'],
                    'light_quality' => $background['light']['quality'],
                    'weather' => $background['weather'],
                    'atmosphere' => $background['atmosphere'],
                    'ambient_sound' => $background['ambient_sound'],
                ],
                'usability' => [
                    'verdict' => match (true) {
                        array_filter($read, static fn (array $finding): bool => $finding['verdict'] === MotoLocationsCheck::CONTRADICTS) !== [] => MotoLocationsCheck::CONTRADICTS,
                        $read !== [] => MotoLocationsCheck::UNVERIFIED,
                        $passed !== [] => MotoLocationsCheck::FITS,
                        default => null,
                    },
                    'lines' => array_values(array_column($read, 'message')),
                    'verified' => $passed,
                    'not_compared' => array_values((array) ($fit['skipped'][$id] ?? [])),
                ],
            ] : []);
        }

        $plan = [
            'version' => match (true) {
                $setDesign => self::SET_DESIGN_VERSION,
                $dossier => self::DOSSIER_VERSION,
                default => self::VERSION,
            },
            'locations' => array_values($places),
            'images' => $rows,
            'unplated' => array_map(static fn (array $entry): array => $entry + [
                'tour_stop' => null,
                'space' => is_string($entry['location']) ? ['kind' => 'location', 'id' => $entry['location'], 'state' => null] : null,
            ], array_values((array) $data['unplated'])),
            'unresolved' => [],
            'conflicts' => [...$blocking, ...array_map(self::conflict(...), $held)],
            'continuity' => $continuity,
            'script_continuity' => [],
        ];

        return $dossier ? $plan + ['connections' => array_values((array) $data['connections']), 'held' => $held, 'usability' => $usability] : $plan;
    }

    /**
     * @param  array<string, mixed>  $data  the data of a moto-locations-v5 answer that passed its schema
     * @param  array<string, mixed>  $context  the check context pinned with the run: the beats of the script in their order
     * @return array{version: string, locations: list<array<string, mixed>>, images: list<array<string, mixed>>, unplated: list<array<string, mixed>>, unresolved: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, continuity: list<array<string, mixed>>, script_continuity: list<array<string, mixed>>, beats: list<array{beat: string, portions: list<array<string, mixed>>}>} the locations as answered; one row for every background whose location the answer holds, in the order the script first uses it, with the fields the Locations screen, the image plan and the hand-off read; the unplated portions; each continuity entry with the beats its backgrounds serve; and, for every beat of the script in its order, its portions in their order with the backgrounds and zones that serve each or why none does
     */
    private static function film(array $data, array $context, bool $clean = false): array
    {
        $places = array_column(array_values((array) $data['locations']), null, 'id');
        $order = array_values(array_map('strval', array_column((array) ($context['beats'] ?? []), 'id')));
        $position = array_flip($order);
        $answered = array_values((array) $data['backgrounds']);
        $served = [];

        foreach ($answered as $background) {
            $served[(string) $background['id']] = array_values(array_unique(array_map('strval', array_column((array) $background['uses'], 'beat'))));
        }

        $continuity = array_map(
            static fn (array $entry): array => $entry + ['beats' => self::reached((array) $entry['backgrounds'], $served, $position)],
            array_values((array) $data['continuity']),
        );
        $backgrounds = $answered;
        $first = static fn (array $background): int => min([PHP_INT_MAX, ...array_map(static fn (array $use): int => $position[$use['beat']] ?? PHP_INT_MAX, (array) $background['uses'])]);
        usort($backgrounds, static fn (array $a, array $b): int => $first($a) <=> $first($b));
        $rows = [];

        foreach ($backgrounds as $background) {
            $place = $places[$background['location']] ?? null;

            if ($place === null) {
                continue;
            }

            $id = (string) $background['id'];
            $objects = self::inView($place, $background);
            $rows[] = [
                'id' => $id,
                'name' => (string) $background['name'],
                'kind' => 'location',
                'style' => (string) $place['setting'],
                'source' => ['type' => 'location', 'id' => (string) $place['id'], 'state' => null, 'evidence' => [], 'reason' => null],
                'state' => null,
                'location' => $place,
                'uses' => $served[$id],
                'parts' => array_map(static fn (array $use): array => $use + ['tour_stop' => null], array_values((array) $background['uses'])),
                'sharing' => (string) $background['sharing'],
                'light' => ['description' => (string) $background['lighting'], 'evidence' => null, 'reason' => null],
                'condition' => [],
                'details' => [],
                'support' => [],
                'ground' => (string) $background['ground'],
                'design_refs' => [],
                'lighting_signature' => false,
                'must_show' => [],
                'avoid' => array_values((array) $background['avoid']),
                'shot_changes' => [],
                'assumptions' => [],
                'conflicts' => [],
                'blocked' => false,
                'continuity' => array_values(array_filter($continuity, static fn (array $entry): bool => in_array($id, (array) $entry['backgrounds'], true))),
                'script_continuity' => [],
                'prompt_parts' => self::filmParts($background, $place, $objects, $clean),
                'order' => count($rows),
                'view' => $background,
                'objects' => $objects,
            ];
        }

        return [
            'version' => self::FILM_VERSION,
            'locations' => array_values($places),
            'images' => $rows,
            'unplated' => array_map(static fn (array $entry): array => $entry + ['tour_stop' => null, 'space' => null], array_values((array) $data['unplated'])),
            'unresolved' => [],
            'conflicts' => [],
            'continuity' => $continuity,
            'script_continuity' => [],
            'beats' => self::portions($answered, array_values((array) $data['unplated']), $order),
        ];
    }

    /**
     * Read the compact records into the existing location/image plan. The provider document stays
     * unchanged and is checked against its one API schema. These are fixed columns, not summaries
     * or repairs: a missing cell or invalid scalar is rejected before any image can be rendered.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function compactData(array $data): array
    {
        $row = static function (array $values, array $columns, string $path): array {
            if (! array_is_list($values) || count($values) !== count($columns)
                || count(array_filter($values, 'is_string')) !== count($columns)) {
                throw new \InvalidArgumentException($path.': cần đúng '.count($columns).' ô chuỗi ('.implode(', ', $columns).').');
            }

            return array_combine($columns, $values);
        };
        $boolean = static function (string $value, string $path): bool {
            if (! in_array($value, ['true', 'false'], true)) {
                throw new \InvalidArgumentException($path.': phải là chuỗi true hoặc false.');
            }

            return $value === 'true';
        };
        $sequence = static function (string $value, string $path): int {
            $number = filter_var($value, FILTER_VALIDATE_INT);
            if ($number === false || $number < 1 || (string) $number !== $value) {
                throw new \InvalidArgumentException($path.': phải là số nguyên dương viết bằng chữ số.');
            }

            return $number;
        };
        $locations = [];
        foreach ($data['locations'] as $i => $place) {
            $zones = [];
            foreach ($place['zones'] as $j => $values) {
                $zones[] = $row($values, ['id', 'name', 'purpose', 'description'], "data.locations.{$i}.zones.{$j}");
            }
            $objects = [];
            foreach ($place['objects'] as $j => $values) {
                $path = "data.locations.{$i}.objects.{$j}";
                $object = $row($values, ['id', 'name', 'zone', 'description', 'material', 'position', 'condition', 'present'], $path);
                $object['present'] = $boolean($object['present'], $path.'.present');
                $objects[] = $object;
            }
            $locations[] = [
                'id' => $place['id'], 'name' => $place['name'], 'setting' => $place['setting'], 'space' => $place['space'], 'zones' => $zones,
                'set_design' => ['architecture' => $place['architecture'], 'objects' => $objects, 'identity_rules' => $place['identity_rules']],
            ];
        }
        $backgrounds = [];
        foreach ($data['backgrounds'] as $i => $background) {
            $view = $row($background['view'], ['sharing', 'composition', 'camera', 'time_of_day', 'lighting', 'weather', 'atmosphere', 'ground'], "data.backgrounds.{$i}.view");
            if (! in_array($view['ground'], ['dry', 'wet', 'unspecified'], true)) {
                throw new \InvalidArgumentException("data.backgrounds.{$i}.view.ground: phải là dry, wet hoặc unspecified.");
            }
            $uses = [];
            foreach ($background['uses'] as $j => $values) {
                $path = "data.backgrounds.{$i}.uses.{$j}";
                $use = $row($values, ['beat', 'part', 'sequence', 'zone'], $path);
                $use['sequence'] = $sequence($use['sequence'], $path.'.sequence');
                $uses[] = $use;
            }
            $changes = [];
            foreach ($background['set_state']['changes'] as $j => $values) {
                $path = "data.backgrounds.{$i}.set_state.changes.{$j}";
                $change = $row($values, ['ref', 'zone', 'position', 'condition', 'present'], $path);
                $change['present'] = $boolean($change['present'], $path.'.present');
                $changes[] = $change;
            }
            $backgrounds[] = [
                'id' => $background['id'], 'name' => $background['name'], 'location' => $background['location'], 'uses' => $uses,
                ...$view, 'visible_objects' => $background['visible_objects'],
                'set_state' => ['name' => $background['set_state']['name'], 'changes' => $changes], 'avoid' => $background['avoid'],
            ];
        }
        $unplated = [];
        foreach ($data['unplated'] as $i => $values) {
            $path = "data.unplated.{$i}";
            $entry = $row($values, ['beat', 'part', 'sequence', 'reason'], $path);
            $entry['sequence'] = $sequence($entry['sequence'], $path.'.sequence');
            $unplated[] = $entry;
        }

        return ['locations' => $locations, 'backgrounds' => $backgrounds, 'continuity' => $data['continuity'], 'unplated' => $unplated];
    }

    /**
     * @param  list<string>  $backgrounds  the backgrounds a continuity entry connects
     * @param  array<string, list<string>>  $served  the beats each background of the answer serves, from its uses
     * @param  array<string, int>  $position  the place of each beat in the script
     * @return list<string> every beat those backgrounds serve, once, in the order of the script
     */
    private static function reached(array $backgrounds, array $served, array $position): array
    {
        $beats = array_values(array_unique(array_merge([], ...array_map(static fn (string $id): array => $served[$id] ?? [], array_map('strval', $backgrounds)))));
        usort($beats, static fn (string $a, string $b): int => ($position[$a] ?? PHP_INT_MAX) <=> ($position[$b] ?? PHP_INT_MAX));

        return $beats;
    }

    /**
     * @param  list<array<string, mixed>>  $backgrounds  the backgrounds of the answer, in its order
     * @param  list<array<string, mixed>>  $unplated  the unplated portions of the answer
     * @param  list<string>  $order  the beat ids of the script, in its order
     * @return list<array{beat: string, portions: list<array{part: string, sequence: int, backgrounds: list<array{background: string, location: string, zone: string}>, unplated: ?string}>}> the lookup of the uses: every beat of the script in its order — and after them any other beat the answer names — with each of its portions in their order, the backgrounds that serve it with their location and zone, and the reason the answer gives when it is unplated
     */
    private static function portions(array $backgrounds, array $unplated, array $order): array
    {
        $table = array_fill_keys($order, []);
        $portion = static function (string $part, int $sequence): array {
            return ['part' => $part, 'sequence' => $sequence, 'backgrounds' => [], 'unplated' => null];
        };

        foreach ($backgrounds as $background) {
            foreach ((array) $background['uses'] as $use) {
                $key = $use['sequence'].'|'.$use['part'];
                $table[$use['beat']][$key] ??= $portion((string) $use['part'], (int) $use['sequence']);
                $table[$use['beat']][$key]['backgrounds'][] = ['background' => (string) $background['id'], 'location' => (string) $background['location'], 'zone' => (string) $use['zone']];
            }
        }

        foreach ($unplated as $entry) {
            $key = $entry['sequence'].'|'.$entry['part'];
            $table[$entry['beat']][$key] ??= $portion((string) $entry['part'], (int) $entry['sequence']);
            $table[$entry['beat']][$key]['unplated'] = (string) $entry['reason'];
        }

        $lookup = [];

        foreach ($table as $beat => $list) {
            $list = array_values($list);
            usort($list, static fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);
            $lookup[] = ['beat' => (string) $beat, 'portions' => $list];
        }

        return $lookup;
    }

    /**
     * @param  array<string, mixed>  $place  a location of a moto-locations-v5 answer
     * @param  array<string, mixed>  $background  one of its backgrounds
     * @return list<array<string, mixed>> the objects of the place the background lists as visible, in its order, each as it stands in this view: its base state with the change set_state states for its id applied — a zone, position or condition left "" keeps the base value, present is the one the change states — and whether a change applied. An id the place does not hold is left out
     */
    private static function inView(array $place, array $background): array
    {
        $objects = array_column((array) $place['set_design']['objects'], null, 'id');
        $changes = array_column((array) $background['set_state']['changes'], null, 'ref');
        $shown = [];

        foreach ((array) $background['visible_objects'] as $ref) {
            $object = $objects[$ref] ?? null;

            if ($object === null) {
                continue;
            }

            $change = $changes[$ref] ?? null;

            if ($change !== null) {
                foreach (['zone', 'position', 'condition'] as $field) {
                    if ($change[$field] !== '') {
                        $object[$field] = $change[$field];
                    }
                }

                $object['present'] = $change['present'];
            }

            $shown[] = $object + ['changed' => $change !== null];
        }

        return $shown;
    }

    /**
     * @param  array<string, mixed>  $place  a location of a moto-locations-v5 answer
     * @param  array<string, mixed>  $background  one of its backgrounds
     * @return list<array<string, mixed>> every object of the place, in the order the place lists them, that is absent in this view: present false in the change set_state states for its id, or in the base state where it states none — whether or not the background lists it as visible. A variant edits the image of whichever plate is the standard of its place, and that image may show an object this view does not have, so an object is removed only when the description names it
     */
    private static function absent(array $place, array $background): array
    {
        $changes = array_column((array) $background['set_state']['changes'], null, 'ref');
        $absent = [];

        foreach ((array) $place['set_design']['objects'] as $object) {
            $change = $changes[$object['id']] ?? null;
            $present = $change === null ? $object['present'] : $change['present'];

            if ($present === false) {
                $absent[] = $object;
            }
        }

        return $absent;
    }

    /**
     * @param  array<string, mixed>  $background  a background of a moto-locations-v5 answer
     * @param  array<string, mixed>  $place  its location
     * @param  list<array<string, mixed>>  $objects  inView() of the background
     * @param  bool  $clean  STORY_WORLD_VERSION: every piece of a joined list loses the punctuation left at its end before it is joined, and a weather of "indoor" adds no part
     * @return list<array{key: string, text: string, source: string}> what the still image must show, each part a field of the answer joined by code, in this order: the composition with the space left empty and the viewpoint of the frame; the objects the view shows that stand in the place in this view, each with its description, material, condition and position in this view; the light, the time of day, the weather, the atmosphere and the ground; then the space, architecture and identity rules of the place; every object of the place that is absent in this view (absent()), each with its description and material; what to avoid. The style comes before them and the empty-environment requirement after them (LocationReferencePrompt::compose()). A ground left unspecified adds nothing
     */
    private static function filmParts(array $background, array $place, array $objects, bool $clean = false): array
    {
        $parts = [];
        $add = static function (string $key, mixed $text, string $source) use (&$parts): void {
            if (is_string($text) && trim($text) !== '') {
                $parts[] = ['key' => $key, 'text' => $text, 'source' => $source];
            }
        };
        // Clean joins only: a piece keeps its words, only the punctuation at its end goes, so "grain." and "asphalt" join as "grain, asphalt".
        $piece = $clean
            ? static fn (mixed $text): string => (string) preg_replace('/[\s.,;:]+$/u', '', trim((string) $text))
            : static fn (mixed $text): string => (string) $text;
        $plate = (string) $background['id'];
        $id = (string) $place['id'];
        $described = static function (array $object) use ($piece): string {
            $details = array_values(array_filter(array_map($piece, array_filter([$object['description'], $object['material'], $object['condition'], $object['position']], static fn (mixed $text): bool => is_string($text) && trim($text) !== '')), static fn (string $text): bool => trim($text) !== ''));

            return $details === [] ? (string) $object['name'] : $object['name'].': '.implode(', ', $details);
        };

        $identified = static function (array $object) use ($piece): string {
            $details = array_values(array_filter(array_map($piece, array_filter([$object['description'], $object['material']], static fn (mixed $text): bool => is_string($text) && trim($text) !== '')), static fn (string $text): bool => trim($text) !== ''));

            return $details === [] ? (string) $object['name'] : $object['name'].': '.implode(', ', $details);
        };
        $listed = $clean
            ? static fn (array $items): array => array_values(array_filter(array_map($piece, $items), static fn (string $text): bool => trim($text) !== ''))
            : static fn (array $items): array => $items;
        $weather = $background['weather'];

        if ($clean && is_string($weather) && mb_strtolower(trim($weather)) === 'indoor') {
            $weather = '';
        }

        $add('composition', $background['composition'], $plate);
        $add('camera', $background['camera'], $plate);
        $add('equipment', implode('; ', array_map($described, array_values(array_filter($objects, static fn (array $object): bool => $object['present'] === true)))), $plate);
        $add('light', $background['lighting'], $plate);
        $add('time', $background['time_of_day'], $plate);
        $add('weather', $weather, $plate);
        $add('atmosphere', $background['atmosphere'], $plate);
        $add('ground', $background['ground'] === 'unspecified' ? '' : $background['ground'], $plate);
        $add('space', $place['space'], $id);
        $add('architecture', $place['set_design']['architecture'], $id);
        $add('identity', implode('; ', $listed(array_map('strval', (array) $place['set_design']['identity_rules']))), $id);
        $add('absent', implode('; ', array_map($identified, self::absent($place, $background))), $plate);
        $add('avoid', implode(', ', $listed(array_map('strval', (array) $background['avoid']))), $plate);

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $background  a plate of a set design dossier, as MotoSetDesign::normalize() gives it
     * @param  ?array<string, mixed>  $place  its place
     * @param  ?array<string, mixed>  $zone  the subject zone the frame leaves empty
     * @return list<array{key: string, text: string, source: string}> what the still image must show, each part joined by code from the structured source and told once: the place and its size, its surfaces and objects as they stand in the state of this plate, what marks the place, what the frame shows, the space left for the subject, what holds the subject, what differs from the base state, the purpose of the frame, its camera and framing, the conditions of the use and its light — the sources, where the sources stand that the frame must not show, the bright and dark areas and how the subject stands against the frame. The ambient sound never enters a still image
     */
    private static function setDesignParts(array $background, ?array $place, ?array $zone): array
    {
        $parts = [];
        $add = static function (string $key, mixed $text, string $source) use (&$parts): void {
            if (is_string($text) && trim($text) !== '') {
                $parts[] = ['key' => $key, 'text' => $text, 'source' => $source];
            }
        };
        $plate = (string) $background['id'];
        $state = $background['set'];
        $light = MotoSetDesign::light((array) $background['lighting_plan']);

        if ($place !== null && is_array($state)) {
            $id = (string) $place['id'];
            $add('space', $place['space'], $id);
            $add('setting', $place['setting'], $id);
            $add('dimensions', self::size((array) $place['dimensions']), $id);
            $add('surfaces', MotoSetDesign::surfaces($state), $id);
            $add('equipment', MotoSetDesign::objects($state, false), $id);
            $add('identity', implode('; ', (array) $place['set_design']['identity_rules']), $id);
            $add('in_frame', implode('; ', MotoSetDesign::shown($place, $background)), $plate);
            $add('subject_space', $zone === null ? '' : (string) $zone['position'], $zone === null ? $plate : "{$id}.{$zone['id']}");
            $add('support', MotoSetDesign::objects($state, true), $plate);
            $add('set_state', MotoSetDesign::changes($state), $plate);
        }

        $add('ground', $background['ground'], $plate);
        $add('composition', $background['composition'], $plate);
        $add('camera', MotoSetDesign::camera((array) $background['camera']), $plate);
        $add('framing', $background['camera']['framing'], $plate);
        $add('time', $background['time_of_day'], $plate);
        $add('light', $light['sources'], $plate);
        $add('light_hidden', $light['hidden'], $plate);
        $add('bright', $light['bright'], $plate);
        $add('dark', $light['dark'], $plate);
        $add('exposure', $light['exposure'], $plate);
        $add('weather', $background['weather'], $plate);
        $add('atmosphere', $background['atmosphere'], $plate);
        $add('avoid', implode(', ', (array) $background['avoid']), $plate);

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $background  a plate of a location dossier
     * @param  ?array<string, mixed>  $place  its place
     * @param  ?array<string, mixed>  $zone  the subject zone the frame leaves empty
     * @return list<array{key: string, text: string, source: string}> what the still image must show, each part with the record it comes from: the fixed description of the place with its setting and layers, then what this plate adds — the landmarks in frame, the space left for the subject, the temporary equipment, the composition and the conditions of the use. Limits of access and movement stay in the hand-off to the shot step, and the ambient sound never enters a still image
     */
    private static function dossierParts(array $background, ?array $place, ?array $zone): array
    {
        $parts = [];
        $add = static function (string $key, mixed $text, string $source) use (&$parts): void {
            if (is_string($text) && trim($text) !== '') {
                $parts[] = ['key' => $key, 'text' => $text, 'source' => $source];
            }
        };
        $plate = (string) $background['id'];

        if ($place !== null) {
            $id = (string) $place['id'];
            $add('space', $place['space'], $id);
            $add('setting', $place['setting'], $id);
            $add('dimensions', self::size((array) $place['dimensions']), $id);
            $add('surfaces', implode(', ', (array) $place['surfaces']), $id);
            $add('equipment', implode(', ', (array) $place['fixed_equipment']), $id);
            $add('palette', implode(', ', (array) $place['palette']), $id);
            $add('foreground', $place['spatial_layers']['foreground'], $id);
            $add('midground', $place['spatial_layers']['midground'], $id);
            $add('background', $place['spatial_layers']['background'], $id);
        }

        $add('landmarks', implode('; ', (array) $background['landmarks']), $plate);
        $add('subject_space', $zone === null ? '' : (string) $zone['position'], $zone === null ? $plate : (string) ($place['id'] ?? $plate).'.'.$zone['id']);
        $add('support', implode(', ', array_map(static fn (string $item): string => str_replace('_', ' ', $item), (array) $background['support'])), $plate);
        $add('ground', $background['ground'], $plate);
        $add('props', implode('; ', array_column((array) $background['details'], 'text')), $plate);
        $add('composition', $background['composition'], $plate);
        $add('time', $background['time_of_day'], $plate);
        $add('light', $background['light']['description'], $plate);
        $add('light_direction', $background['light']['direction'], $plate);
        $add('light_quality', $background['light']['quality'], $plate);
        $add('weather', $background['weather'], $plate);
        $add('atmosphere', $background['atmosphere'], $plate);
        $add('must_show', implode('; ', (array) $background['must_show']), $plate);
        $add('avoid', implode(', ', (array) $background['avoid']), $plate);

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $background
     * @param  ?array<string, mixed>  $place
     * @return list<array{key: string, text: string, source: string}> the place's fixed description once, then what this plate adds to it, each part with the record it comes from
     */
    private static function promptParts(array $background, ?array $place): array
    {
        $parts = [];
        $add = static function (string $key, string $text, string $source) use (&$parts): void {
            if (trim($text) !== '') {
                $parts[] = ['key' => $key, 'text' => $text, 'source' => $source];
            }
        };
        $plate = (string) $background['id'];

        if ($place !== null) {
            $add('space', (string) $place['space'], (string) $place['id']);
            $add('dimensions', self::size((array) $place['dimensions']), (string) $place['id']);
            $add('surfaces', implode(', ', (array) $place['surfaces']), (string) $place['id']);
            $add('equipment', implode(', ', (array) $place['fixed_equipment']), (string) $place['id']);
            $add('palette', implode(', ', (array) $place['palette']), (string) $place['id']);
        }

        $add('support', implode(', ', array_map(static fn (string $item): string => str_replace('_', ' ', $item), (array) $background['support'])), $plate);
        $add('ground', (string) ($background['ground'] ?? ''), $plate);
        $add('props', implode('; ', array_column((array) $background['details'], 'text')), $plate);
        $add('composition', (string) $background['composition'], $plate);
        $add('light', (string) $background['light']['description'], $plate);
        $add('must_show', implode('; ', (array) $background['must_show']), $plate);
        $add('avoid', implode('; ', (array) $background['avoid']), $plate);

        return $parts;
    }

    /** @param array<string, array{value: int|float|null, basis: string}> $dimensions */
    private static function size(array $dimensions): string
    {
        $words = ['length_m' => 'long', 'width_m' => 'wide', 'height_m' => 'high'];
        $known = [];

        foreach ($words as $axis => $word) {
            $value = $dimensions[$axis]['value'] ?? null;

            if (is_numeric($value)) {
                $known[] = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.')." m {$word}";
            }
        }

        return implode(', ', $known);
    }

    /**
     * @param  array<string, mixed>  $conflict
     * @return array<string, mixed> a blocking conflict with the beat, plate, field and the design and script evidence the Locations screen shows: the beat's own text and situation are the script's, every other path the design's
     */
    private static function conflict(array $conflict): array
    {
        $script = static fn (array $evidence): bool => preg_match('/^beats\.B\d+\.(location|time_light|visual|purpose|link|situation\.)/', $evidence['path']) === 1;
        $shown = static fn (bool $fromScript): string => implode(' / ', array_map(
            static fn (array $evidence): string => array_key_exists('quote', $evidence) ? "{$evidence['path']}: {$evidence['quote']}" : "{$evidence['path']} = ".json_encode($evidence['value'], JSON_UNESCAPED_UNICODE),
            array_values(array_filter((array) $conflict['evidence'], static fn (array $evidence): bool => $script($evidence) === $fromScript)),
        ));

        return $conflict + [
            'beat' => $conflict['beats'] === [] ? null : implode(', ', $conflict['beats']),
            'background' => $conflict['backgrounds'] === [] ? null : implode(', ', $conflict['backgrounds']),
            'field' => (string) $conflict['kind'],
            'design' => $shown(false) !== '' ? $shown(false) : '—',
            'script' => $shown(true) !== '' ? $shown(true) : '—',
        ];
    }
}
