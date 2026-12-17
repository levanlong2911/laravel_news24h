<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\MotoEnvironmentBuilder;
use App\Video\Moto3D\MotoEnvironmentView;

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

    /** @var string the plan of an environment release (moto-locations-v7 with moto-locations-input-v8): the rows of the film plan, whose prompt parts are joined from the floor plan as one camera sees it (layoutParts()) */
    public const LAYOUT_VERSION = 'moto-locations-plan-v7';

    /** @var string the plan of floor plans without a measured camera (moto-locations-v8 with moto-locations-input-v8): the rows of the film plan, whose prompt parts are those of STORY_WORLD_VERSION, joined cleanly from the viewpoint, the composition and the objects the answer names (filmParts()) */
    public const SOURCE_VERSION = 'moto-locations-plan-v8';

    /** @var array{plate: string, delivery: string} the frame of a floor plan whose run pinned none: a wide plate and the centred upright crop */
    public const FRAME = ['plate' => '16:9', 'delivery' => '9:16'];

    /** @var list<string> the kinds of zone the environment catalogue places */
    private const ZONE_KINDS = ['work', 'subject', 'staging', 'route', 'camera', 'blocked'];

    /** @var array<string, list<string>> the cells of every row of environment_3d (MotoLocations 7.1.0) after its code, in the order its schema documents: the first is the place or the background the row belongs to */
    private const ENVIRONMENT_ROWS = [
        'SIZE' => ['place', 'kind', 'length_m', 'width_m', 'height_m'],
        'AR' => ['place', 'id', 'kind', 'wall', 'offset_m', 'width_m', 'height_m', 'sill_m'],
        'TR' => ['place', 'id', 'kind', 'runs', 'x_m', 'y_m', 'size_x_m', 'size_y_m', 'height_m'],
        'OB' => ['place', 'id', 'x_m', 'y_m', 'size_x_m', 'size_y_m', 'base_m', 'height_m', 'tilt_deg'],
        'MAT' => ['place', 'ref', 'finish', 'colour', 'words'],
        'LS' => ['place', 'id', 'time_of_day', 'weather', 'atmosphere', 'ground', 'quality', 'sun_azimuth_deg', 'sun_elevation_deg'],
        'LIGHT' => ['place', 'lighting_id', 'source'],
        'ASSUME' => ['place', 'words'],
        'CAM' => ['background', 'x_m', 'y_m', 'h_m', 'target_x_m', 'target_y_m', 'target_h_m', 'vfov_deg'],
        'SPACE' => ['background', 'x_m', 'y_m', 'size_x_m', 'size_y_m', 'from_h_m', 'to_h_m'],
        'SURFACE' => ['background', 'surface'],
        'SEEN' => ['background', 'ref'],
        'LANDMARK' => ['background', 'ref'],
    ];

    /** @var list<string> the rows of environment_3d an owner may have several of with nothing to tell them apart */
    private const ENVIRONMENT_LISTS = ['LIGHT', 'ASSUME', 'SURFACE', 'SEEN', 'LANDMARK'];

    /** @var array<string, array<string, list<string>>> the words a cell of environment_3d may hold where the code reads it as one of a closed list */
    private const ENVIRONMENT_WORDS = [
        'SIZE' => ['kind' => ['studio', 'workshop', 'assembly_bay', 'paint_booth', 'yard', 'road', 'other']],
        'AR' => [
            'kind' => ['floor', 'ceiling', 'wall', 'window', 'door', 'open_door', 'sectional_door', 'open_sectional_door', 'opening', 'column', 'portal_frame'],
            'wall' => ['north', 'south', 'east', 'west', 'none'],
        ],
        'TR' => ['kind' => ['road', 'shoulder', 'ground', 'dunes', 'hills', 'water'], 'runs' => ['east-west', 'north-south']],
        'LS' => ['ground' => ['dry', 'wet', 'unspecified']],
    ];

    /** @var array<string, list<string>> the cells of every row of environment_3d of MotoLocations 7.2.0 after its code, as ENVIRONMENT_ROWS states those of 7.1.0: a material is stated once for its place and named by its id, an object is one row of its location, and no row says what a camera sees */
    private const SOURCE_ROWS = [
        'SIZE' => self::ENVIRONMENT_ROWS['SIZE'],
        'ROOM' => ['place', 'floor', 'ceiling', 'north', 'south', 'east', 'west'],
        'MAT' => ['place', 'id', 'finish', 'color', 'words'],
        'AR' => [...self::ENVIRONMENT_ROWS['AR'], 'material'],
        'TR' => [...self::ENVIRONMENT_ROWS['TR'], 'material'],
        'LS' => self::ENVIRONMENT_ROWS['LS'],
        'LIGHT' => self::ENVIRONMENT_ROWS['LIGHT'],
        'ASSUME' => self::ENVIRONMENT_ROWS['ASSUME'],
        'SPACE' => self::ENVIRONMENT_ROWS['SPACE'],
        'LANDMARK' => self::ENVIRONMENT_ROWS['LANDMARK'],
    ];

    /** @var list<string> the cells of an object of MotoLocations 7.2.0: the one record of it in the answer */
    private const OBJECT_CELLS = ['id', 'kind', 'name', 'zone', 'x_m', 'y_m', 'base_m', 'size_x_m', 'size_y_m', 'height_m', 'facing', 'tilt_deg', 'material', 'condition', 'present'];

    /** @var array<string, array{0: string, 1: string, 2: string}> the surfaces every room has, built from its size: the id, the kind and the wall of each, by its cell in the ROOM row */
    private const ROOM_SURFACES = [
        'floor' => ['AR01', 'floor', 'none'], 'ceiling' => ['AR02', 'ceiling', 'none'],
        'north' => ['AR03', 'wall', 'north'], 'south' => ['AR04', 'wall', 'south'], 'east' => ['AR05', 'wall', 'east'], 'west' => ['AR06', 'wall', 'west'],
    ];

    /** @var list<string> */
    private const FOOTPRINT = ['x_m', 'y_m', 'size_x_m', 'size_y_m'];

    /** @var array<string, string> what a strip of terrain is called where its kind alone does not say it */
    private const STRIP_NAMES = ['dunes' => 'dune ridge', 'shoulder' => 'roadside shoulder', 'ground' => 'open ground'];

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
     * moto-locations-v5 and later plan through film(), a floor plan (moto-locations-v7, moto-locations-v8) with its frame beside the version; every earlier format is chỉ đọc lịch sử — kept so a stored location set of the
     * retired flow derives the same plan when its run is read again. No run of those formats is prepared any more.
     *
     * @param  array<string, mixed>  $document  a moto Phase 5 document that passed its schema
     * @param  array<string, mixed>  $context  the check context pinned with the run
     * @return array{version: string, locations: list<array<string, mixed>>, images: list<array<string, mixed>>, unplated: list<array<string, mixed>>, unresolved: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, continuity: list<array<string, mixed>>, script_continuity: list<array<string, mixed>>} the places of the answer, then every plate in the order the script first uses it, each with the parts its prompt is built from; only a blocking conflict holds a plate back, in the shape the Locations screen and the shot hand-off read
     */
    public static function plan(array $document, array $context): array
    {
        if (($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V8) {
            return ['version' => self::SOURCE_VERSION, 'frame' => $context['frame'] ?? self::FRAME] + self::film(
                self::environmentData((array) $document['data']),
                $context,
                // Where a thing stands in metres is for the 3D build; the composition tells an image where it is.
                parts: static fn (array $background, array $place, array $objects): array => self::filmParts($background, self::pictured($place), array_map(static fn (array $object): array => ['position' => ''] + $object, $objects), true),
            );
        }

        if (($context['format'] ?? null) === MotoContract::LOCATIONS_FORMAT_V7) {
            $frame = $context['frame'] ?? self::FRAME;

            return ['version' => self::LAYOUT_VERSION, 'frame' => $frame] + self::film(
                self::layoutData((array) $document['data'], $frame),
                $context,
                parts: static fn (array $background, array $place, array $objects): array => self::layoutParts($background, $place, $objects, $frame),
            );
        }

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
     * @param  ?\Closure  $parts  how the prompt parts of a background are joined from it, its place and the objects it shows; filmParts() when none is given
     * @return array{version: string, locations: list<array<string, mixed>>, images: list<array<string, mixed>>, unplated: list<array<string, mixed>>, unresolved: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, continuity: list<array<string, mixed>>, script_continuity: list<array<string, mixed>>, beats: list<array{beat: string, portions: list<array<string, mixed>>}>} the locations as answered; one row for every background whose location the answer holds, in the order the script first uses it, with the fields the Locations screen, the image plan and the hand-off read; the unplated portions; each continuity entry with the beats its backgrounds serve; and, for every beat of the script in its order, its portions in their order with the backgrounds and zones that serve each or why none does
     */
    private static function film(array $data, array $context, bool $clean = false, ?\Closure $parts = null): array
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
                'prompt_parts' => $parts === null ? self::filmParts($background, $place, $objects, $clean) : $parts($background, $place, $objects),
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
     * Read the floor plans of a moto-locations-v7 answer into the shape every reader of locations shares with
     * compactData() — a place with its zones and set_design, a background with its composition, camera, lighting and
     * set_state — beside the numbers only this format has: kind, dimensions, footprints, openings, terrain, lighting
     * states and the framing of each background. The words of a position, a camera and a light are told by code from the
     * numbers, so a camera has one source. The document stays unchanged; a row with a missing cell, a number that is not
     * one, or a word outside the closed lists is refused with its path. An answer of MotoLocations 7.1.0 holds its
     * measures in the rows of environment_3d; they are put in their fields first (environmentRows()).
     *
     * @param  array<string, mixed>  $data  the data of a moto-locations-v7 answer that passed its schema
     * @param  ?array{plate: string, delivery: string}  $frame  the frame the run pinned; FRAME for a run that names none
     * @return array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: list<array<string, mixed>>, unplated: list<array<string, mixed>>}
     *
     * @throws \InvalidArgumentException
     */
    public static function layoutData(array $data, ?array $frame = null): array
    {
        $frame ??= self::FRAME;
        $data = isset($data['environment_3d']) ? self::environmentRows($data) : $data;
        $row = self::row(...);
        $numbers = static function (mixed $values, array $columns, string $path): array {
            if (! is_array($values) || ! array_is_list($values) || count($values) !== count($columns) || count(array_filter($values, Moto3DCoordinates::finite(...))) !== count($columns)) {
                throw new \InvalidArgumentException($path.': cần đúng '.count($columns).' số ('.implode(', ', $columns).').');
            }

            return array_combine($columns, array_map('floatval', $values));
        };
        $footprint = self::FOOTPRINT;
        $surface = static fn (mixed $values, string $path): array => $row($values, ['finish', 'color', 'words'], $path);
        $locations = [];

        foreach ($data['locations'] as $i => $place) {
            $at = "data.locations.{$i}";
            $interior = $place['setting'] === 'interior';
            $size = $numbers($place['dimensions_m'], $interior ? ['length_m', 'width_m', 'height_m'] : ['length_m', 'width_m'], "{$at}.dimensions_m");
            $zones = self::zoneRows($place['zones'], $at);
            $items = array_map(static fn (array $item, int $j): array => [
                ...array_intersect_key($item, array_flip(['id', 'kind', 'wall'])),
                ...array_map('floatval', array_intersect_key($item, array_flip(['offset_m', 'width_m', 'height_m', 'sill_m']))),
                'surface' => $surface($item['material'], "{$at}.architecture.{$j}.material"),
            ], $place['architecture'], array_keys($place['architecture']));
            $objects = [];

            foreach ($place['objects'] as $j => $object) {
                $path = "{$at}.objects.{$j}";
                $cells = $row($object['cells'], ['id', 'kind', 'name', 'zone', 'facing', 'condition', 'present'], "{$path}.cells");
                $box = $numbers($object['box_m'], [...$footprint, 'base_m', 'height_m'], "{$path}.box_m");
                $objects[] = self::objectRecord($cells, $box, (float) $object['tilt_deg'], $surface($object['material'], "{$path}.material"), ['true', 'false'], $path);
            }

            $locations[] = self::placeRecord($place, $size, $zones, $items, $objects, [
                'terrain' => array_map(static fn (array $strip, int $j): array => [
                    ...array_intersect_key($strip, array_flip(['id', 'kind', 'runs'])),
                    'footprint' => $numbers($strip['footprint'], $footprint, "{$at}.terrain.{$j}.footprint"),
                    'height_m' => (float) $strip['height_m'],
                    'surface' => $surface($strip['material'], "{$at}.terrain.{$j}.material"),
                ], $place['terrain'], array_keys($place['terrain'])),
                'lighting_states' => array_map(static fn (array $light, int $j): array => [
                    ...array_diff_key($light, ['sun_deg' => true]),
                    'sun' => $light['sun_deg'] === [] ? null : $numbers($light['sun_deg'], ['azimuth_deg', 'elevation_deg'], "{$at}.lighting_states.{$j}.sun_deg"),
                ], $place['lighting_states'], array_keys($place['lighting_states'])),
                'assumptions' => $place['assumptions'],
            ]);
        }

        $places = array_column($locations, null, 'id');
        $backgrounds = [];

        foreach ($data['backgrounds'] as $i => $background) {
            $at = "data.backgrounds.{$i}";
            $place = $places[$background['location']] ?? null;
            $framing = $background['framing'];
            $light = self::lightOf($place, $background['lighting_id']);
            $read = self::backgroundRecord($background, $framing['composition'], $place, $light, ['true', 'false'], $at, ['visible_architecture' => $background['visible_architecture']]);
            $space = $numbers($framing['action_space_m'], [...$footprint, 'from_m', 'to_m'], "{$at}.framing.action_space_m");
            $read += [
                'framing' => [
                    'camera_m' => $numbers($framing['camera_m'], ['x_m', 'y_m', 'h_m'], "{$at}.framing.camera_m"),
                    'target_m' => $numbers($framing['target_m'], ['x_m', 'y_m', 'h_m'], "{$at}.framing.target_m"),
                    'vfov_deg' => (float) $framing['vfov_deg'],
                    'composition' => $framing['composition'],
                    'visible_surfaces' => $framing['visible_surfaces'],
                    'action_space' => ['footprint' => array_intersect_key($space, array_flip($footprint)), 'from_m' => $space['from_m'], 'to_m' => $space['to_m']],
                    'horizon' => $framing['horizon'],
                    'required_landmarks' => $framing['required_landmarks'],
                ],
            ];

            try {
                $camera = MotoEnvironmentView::camera($read['framing'], $frame);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException("{$background['id']}.framing: ".$e->getMessage().'.');
            }

            $read['camera'] = MotoEnvironmentView::words($camera, ($place['setting'] ?? null) === 'interior' ? 'floor' : 'ground');
            $read['lighting'] = $place === null || $light === null ? $read['lighting'] : self::lit($place, $light, $camera);
            $backgrounds[] = $read;
        }

        return ['locations' => $locations, 'backgrounds' => $backgrounds, 'continuity' => $data['continuity'], 'unplated' => self::portionRows($data['unplated'], 'reason', 'data.unplated')];
    }

    /**
     * Read the floor plans of a moto-locations-v8 answer (MotoLocations 7.2.0) into the shape layoutData() gives, with no
     * camera to measure: its viewpoint is the sentence of the answer. A place is told apart by its format. The rows go
     * straight into that shape — the surfaces of a room are built from its size, a thing finds its material by its id — and
     * a missing row or cell, a number that is not one, a word outside its list and an id that names nothing are refused with
     * their path.
     *
     * @param  array<string, mixed>  $data  the data of a moto-locations-v8 answer that passed its schema
     * @return array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: list<array<string, mixed>>, unplated: list<array<string, mixed>>} as layoutData(), each background with its action_space and landmarks in place of a framing
     *
     * @throws \InvalidArgumentException
     */
    private static function environmentData(array $data): array
    {
        $rows = self::environmentTable($data, self::SOURCE_ROWS);
        $only = static fn (array $line, string ...$columns): array => array_intersect_key($line, array_flip($columns));
        $locations = [];
        $backgrounds = [];

        foreach ($data['locations'] as $i => $place) {
            $at = "data.locations.{$i}";
            $id = $place['id'];
            $size = self::sizeRow($rows, $place);
            $materials = self::materialMap($rows['MAT'][$id] ?? []);
            $items = self::roomSurfaces($rows, $place, $materials);

            foreach ($rows['AR'][$id] ?? [] as $item) {
                self::one($item['kind'], array_values(array_diff(self::ENVIRONMENT_WORDS['AR']['kind'], ['floor', 'ceiling', 'wall'])), "{$item['path']}.kind");
                $items[] = $only($item, 'id', 'kind', 'wall', 'offset_m', 'width_m', 'height_m', 'sill_m') + ['surface' => self::surfaceOf($materials, $item['material'], "{$item['path']}.material")];
            }

            $terrain = array_map(static fn (array $strip): array => $only($strip, 'id', 'kind', 'runs') + [
                'footprint' => $only($strip, ...self::FOOTPRINT), 'height_m' => $strip['height_m'], 'surface' => self::surfaceOf($materials, $strip['material'], "{$strip['path']}.material"),
            ], $rows['TR'][$id] ?? []);
            $lights = [];

            foreach ($rows['LS'][$id] ?? [] as $light) {
                $lights[] = $only($light, 'id', 'time_of_day', 'weather', 'atmosphere', 'ground', 'quality') + [
                    'sources' => self::lightSources($rows, $id, $light['id']),
                    'sun' => $light['sun_azimuth_deg'] === '' ? null : ['azimuth_deg' => $light['sun_azimuth_deg'], 'elevation_deg' => $light['sun_elevation_deg']],
                ];
            }

            $locations[] = self::placeRecord(['kind' => $size['kind']] + $place, $size, self::zoneRows($place['zones'], $at), $items, self::environmentObjects($place['objects'], $materials, $at), [
                'terrain' => array_values($terrain), 'lighting_states' => $lights, 'assumptions' => array_column($rows['ASSUME'][$id] ?? [], 'words'), 'format' => MotoContract::LOCATIONS_FORMAT_V8,
            ]);
        }

        $places = array_column($locations, null, 'id');

        foreach ($data['backgrounds'] as $i => $background) {
            $at = "data.backgrounds.{$i}";
            $view = self::row($background['view'], ['sharing', 'lighting_id', 'composition', 'camera'], "{$at}.view");

            foreach (['composition', 'camera'] as $field) {
                if (trim($view[$field]) === '') {
                    throw new \InvalidArgumentException("{$at}.view.{$field}: đang để trống, cần một câu mô tả.");
                }
            }

            $place = $places[$background['location']] ?? null;
            $light = self::lightOf($place, $view['lighting_id']);
            $read = self::backgroundRecord($view + $background, $view['composition'], $place, $light, ['yes', 'no'], $at);
            $space = self::takeRow($rows, 'SPACE', $background['id']);
            $backgrounds[] = array_replace($read, ['camera' => $view['camera'], 'lighting' => $light === null ? '' : self::lit($place, $light, null)]) + [
                'action_space' => ['footprint' => $only($space, ...self::FOOTPRINT), 'from_m' => $space['from_h_m'], 'to_m' => $space['to_h_m']],
                'landmarks' => array_column($rows['LANDMARK'][$background['id']] ?? [], 'ref'),
            ];
        }

        self::leftRows($rows, ['LIGHT' => 'hàng LS nào của']);

        return ['locations' => $locations, 'backgrounds' => $backgrounds, 'continuity' => $data['continuity'], 'unplated' => self::portionRows($data['unplated'], 'reason', 'data.unplated')];
    }

    /** @param array<string, array<string, mixed>> $rows the MAT rows of one place by id @return array<string, array{finish: string, color: string, words: string}> its materials by id */
    private static function materialMap(array $rows): array
    {
        return array_map(static fn (array $line): array => ['finish' => $line['finish'], 'color' => $line['color'], 'words' => $line['words']], $rows);
    }

    /** @param array<string, array{finish: string, color: string, words: string}> $materials materialMap() of the place @return array{finish: string, color: string, words: string} */
    private static function surfaceOf(array $materials, string $id, string $path): array
    {
        return $materials[$id] ?? throw new \InvalidArgumentException("{$path}: vật liệu \"{$id}\" không có hàng MAT nào trong địa điểm này.");
    }

    /**
     * @param  array<string, array<string, array<int|string, array<string, mixed>>>>  $rows  environmentTable()
     * @param  array<string, array{finish: string, color: string, words: string}>  $materials  materialMap() of the place
     * @return list<array<string, mixed>> the floor, the ceiling and the four walls of a room with the materials its ROOM row names, as architecture items; none for a place that is no room
     */
    private static function roomSurfaces(array &$rows, array $place, array $materials): array
    {
        if ($place['setting'] !== 'interior') {
            return ($room = $rows['ROOM'][$place['id']][''] ?? null) === null ? [] : throw new \InvalidArgumentException("{$room['path']}: chỉ khai khi setting của {$place['id']} là interior.");
        }

        $room = self::takeRow($rows, 'ROOM', $place['id']);

        return array_map(static fn (string $cell, array $surface): array => [
            'id' => $surface[0], 'kind' => $surface[1], 'wall' => $surface[2], 'offset_m' => 0.0, 'width_m' => 0.0, 'height_m' => 0.0, 'sill_m' => 0.0,
            'surface' => self::surfaceOf($materials, $room[$cell], "{$room['path']}.{$cell}"),
        ], array_keys(self::ROOM_SURFACES), array_values(self::ROOM_SURFACES));
    }

    /**
     * @param  list<list<string>>  $objects  the objects of a location, one row each
     * @param  array<string, array{finish: string, color: string, words: string}>  $materials  materialMap() of the place
     * @return list<array<string, mixed>>
     */
    private static function environmentObjects(array $objects, array $materials, string $at): array
    {
        return array_map(static function (array $values, int $j) use ($materials, $at): array {
            $path = "{$at}.objects.{$j}";
            $cells = self::row($values, self::OBJECT_CELLS, $path);
            $box = [];

            foreach ([...self::FOOTPRINT, 'base_m', 'height_m', 'tilt_deg'] as $column) {
                $box[$column] = self::decimal($cells[$column], "{$path}.{$column}");
            }

            return self::objectRecord($cells, $box, $box['tilt_deg'], self::surfaceOf($materials, $cells['material'], "{$path}.material"), ['yes', 'no'], $path);
        }, $objects, array_keys($objects));
    }

    /** @param list<list<string>> $rows the zones of a location @return list<array<string, mixed>> */
    private static function zoneRows(array $rows, string $at): array
    {
        return array_map(static function (array $values, int $j) use ($at): array {
            $path = "{$at}.zones.{$j}";
            $zone = self::row($values, ['id', 'kind', 'name', 'purpose', ...self::FOOTPRINT], $path);

            return [
                'id' => $zone['id'], 'kind' => self::one($zone['kind'], self::ZONE_KINDS, "{$path}.kind"), 'name' => $zone['name'], 'purpose' => $zone['purpose'], 'description' => '',
                'footprint' => array_combine(self::FOOTPRINT, array_map(static fn (string $key): float => self::decimal($zone[$key], "{$path}.{$key}"), self::FOOTPRINT)),
            ];
        }, $rows, array_keys($rows));
    }

    /**
     * @param  array<string, string>  $cells  the words of the object: id, kind, name, zone, facing, condition, present
     * @param  array<string, float>  $box  its footprint, base_m and height_m
     * @param  array{finish: string, color: string, words: string}  $surface
     * @param  array{0: string, 1: string}  $words  how its format says that a thing is there, and that it is not
     * @return array<string, mixed>
     */
    private static function objectRecord(array $cells, array $box, float $tilt, array $surface, array $words, string $path): array
    {
        $facing = self::one($cells['facing'], array_keys(Moto3DCoordinates::COMPASS_DEG), "{$path}.facing");
        $print = array_intersect_key($box, array_flip(self::FOOTPRINT));

        return [
            'id' => $cells['id'], 'kind' => $cells['kind'], 'name' => $cells['name'], 'zone' => $cells['zone'], 'description' => '', 'material' => $surface['words'],
            'position' => self::standing($print, $box['base_m'], $facing), 'condition' => $cells['condition'], 'present' => self::one($cells['present'], $words, "{$path}.present") === $words[0],
            'footprint' => $print, 'base_m' => $box['base_m'], 'height_m' => ['value' => $box['height_m']], 'facing' => $facing, 'tilt_deg' => $tilt, 'surface' => $surface,
        ];
    }

    /**
     * @param  array<string, mixed>  $place  a location of the answer, with its kind
     * @param  array<string, mixed>  $size  its length_m, width_m and, of a room, height_m
     * @param  array<string, mixed>  $rest  its terrain, lighting states and assumptions
     * @return array<string, mixed>
     */
    private static function placeRecord(array $place, array $size, array $zones, array $items, array $objects, array $rest): array
    {
        $height = $size['height_m'] ?? null;

        return [
            'id' => $place['id'], 'name' => $place['name'], 'kind' => $place['kind'], 'setting' => $place['setting'], 'space' => $place['space'],
            'dimensions' => ['length_m' => ['value' => $size['length_m']], 'width_m' => ['value' => $size['width_m']], 'height_m' => ['value' => $height === '' ? null : $height]],
            'zones' => $zones,
            'set_design' => [
                'architecture' => implode('; ', array_map(static fn (array $item): string => self::fixture($item), $items)),
                'objects' => $objects, 'identity_rules' => $place['identity_rules'], 'items' => $items,
            ],
        ] + $rest;
    }

    /**
     * @param  array<string, mixed>  $background  a background of the answer, with its sharing and lighting_id
     * @param  ?array<string, mixed>  $place  its place as placeRecord() gives it, null when the answer has none of that id
     * @param  ?array<string, mixed>  $light  the lighting state it names
     * @param  array{0: string, 1: string}  $words  how its format says that a thing is there, and that it is not
     * @param  array<string, mixed>  $seen  what only a measured camera says of it
     * @return array<string, mixed> what both readers of a floor plan know of a background; its viewpoint and its light in words are for the reader to add
     */
    private static function backgroundRecord(array $background, string $composition, ?array $place, ?array $light, array $words, string $at, array $seen = []): array
    {
        $uses = self::portionRows($background['uses'], 'zone', "{$at}.uses");
        $objects = array_column($place['set_design']['objects'] ?? [], null, 'id');
        [$changes, $moves] = [[], []];

        foreach ($background['set_state'] as $j => $values) {
            $path = "{$at}.set_state.{$j}";
            $change = self::row($values, ['ref', 'zone', 'x_m', 'y_m', 'condition', 'present'], $path);
            $object = $objects[$change['ref']] ?? null;

            if ($object !== null && ($change['x_m'] !== '' || $change['y_m'] !== '')) {
                $moves[$change['ref']] = ['x_m' => self::decimal($change['x_m'], "{$path}.x_m"), 'y_m' => self::decimal($change['y_m'], "{$path}.y_m")] + $object['footprint'];
            }

            $changes[] = [
                'ref' => $change['ref'], 'zone' => $change['zone'], 'position' => isset($moves[$change['ref']]) ? self::standing($moves[$change['ref']], $object['base_m'], $object['facing']) : '',
                'condition' => $change['condition'], 'present' => self::one($change['present'], $words, "{$path}.present") === $words[0],
            ];
        }

        return [
            'id' => $background['id'], 'name' => $background['name'], 'location' => $background['location'], 'uses' => $uses, 'sharing' => $background['sharing'],
            'composition' => $composition, 'camera' => '', 'time_of_day' => $light['time_of_day'] ?? '', 'lighting' => $light['quality'] ?? '', 'weather' => $light['weather'] ?? '',
            'atmosphere' => $light['atmosphere'] ?? '', 'ground' => $light['ground'] ?? 'unspecified',
            'visible_objects' => $background['visible_objects'], ...$seen,
            'set_state' => ['name' => '', 'changes' => $changes, 'moves' => $moves], 'avoid' => $background['avoid'],
            'lighting_id' => $background['lighting_id'],
        ];
    }

    /** @return ?array<string, mixed> the lighting state of a place by its id */
    private static function lightOf(?array $place, string $id): ?array
    {
        return array_column($place['lighting_states'] ?? [], null, 'id')[$id] ?? null;
    }

    /** @param list<list<string>> $rows the uses of a background, or the portions no background serves @param string $last the name of their last cell @return list<array<string, mixed>> */
    private static function portionRows(array $rows, string $last, string $at): array
    {
        return array_map(static function (array $values, int $j) use ($last, $at): array {
            $entry = self::row($values, ['beat', 'part', 'sequence', $last], "{$at}.{$j}");

            if (preg_match('/^[1-9][0-9]*$/', $entry['sequence']) !== 1) {
                throw new \InvalidArgumentException("{$at}.{$j}.sequence: phải là số nguyên dương viết bằng chữ số.");
            }

            return array_replace($entry, ['sequence' => (int) $entry['sequence']]);
        }, $rows, array_keys($rows));
    }

    /**
     * The rows of environment_3d (MotoLocations 7.1.0) put into the fields MotoLocations 7.0.0 names, so layoutData()
     * reads both alike. Every row is told by its code and belongs to a place or a background of the answer. Nothing is
     * repaired or filled in: a row of an unknown code or owner, with a missing cell, a number that is not one or a word
     * outside its list, a row stated twice, a row the place or the background needs and does not have, and a row that
     * belongs to nothing are refused with their path.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private static function environmentRows(array $data): array
    {
        $rows = self::environmentTable($data, self::ENVIRONMENT_ROWS);
        $take = static function (string $code, string $owner, string $id = '') use (&$rows): array {
            return self::takeRow($rows, $code, $owner, $id);
        };
        $pick = static fn (array $line, array $columns): array => array_map(static fn (string $column): mixed => $line[$column], $columns);
        $footprint = self::FOOTPRINT;

        foreach ($data['locations'] as $i => $place) {
            $id = $place['id'];
            $size = self::sizeRow($rows, $place);
            $material = static fn (string $ref): array => $pick($take('MAT', $id, $ref), ['finish', 'colour', 'words']);

            $objects = [];

            foreach ($place['objects'] as $j => $values) {
                $ref = self::row($values, ['id', 'kind', 'name', 'zone', 'facing', 'condition', 'present'], "data.locations.{$i}.objects.{$j}")['id'];
                $box = $take('OB', $id, $ref);
                $objects[] = ['cells' => $values, 'box_m' => $pick($box, [...$footprint, 'base_m', 'height_m']), 'tilt_deg' => $box['tilt_deg'], 'material' => $material($ref)];
            }

            $lights = [];

            foreach ($rows['LS'][$id] ?? [] as $light) {
                $lights[] = array_intersect_key($light, array_flip(['id', 'time_of_day', 'weather', 'atmosphere', 'ground', 'quality']))
                    + ['sources' => self::lightSources($rows, $id, $light['id']), 'sun_deg' => $light['sun_azimuth_deg'] === '' ? [] : $pick($light, ['sun_azimuth_deg', 'sun_elevation_deg'])];
            }

            $data['locations'][$i] = [
                ...$place, 'kind' => $size['kind'], 'dimensions_m' => array_values(array_filter($pick($size, ['length_m', 'width_m', 'height_m']), 'is_float')),
                'architecture' => array_values(array_map(static fn (array $item): array => array_diff_key($item, ['code' => true, 'place' => true, 'path' => true]) + ['material' => $material($item['id'])], $rows['AR'][$id] ?? [])),
                'objects' => $objects,
                'terrain' => array_values(array_map(static fn (array $strip): array => array_intersect_key($strip, array_flip(['id', 'kind', 'runs', 'height_m'])) + ['footprint' => $pick($strip, $footprint), 'material' => $material($strip['id'])], $rows['TR'][$id] ?? [])),
                'lighting_states' => $lights,
                'assumptions' => array_column($rows['ASSUME'][$id] ?? [], 'words'),
            ];
        }

        foreach ($data['backgrounds'] as $i => $background) {
            $id = $background['id'];
            $view = self::row($background['view'], ['sharing', 'lighting_id', 'composition', 'horizon'], "data.backgrounds.{$i}.view");
            $camera = $take('CAM', $id);
            $data['backgrounds'][$i] = [
                ...$background, 'sharing' => $view['sharing'], 'lighting_id' => $view['lighting_id'],
                'framing' => [
                    'camera_m' => $pick($camera, ['x_m', 'y_m', 'h_m']), 'target_m' => $pick($camera, ['target_x_m', 'target_y_m', 'target_h_m']), 'vfov_deg' => $camera['vfov_deg'],
                    'composition' => $view['composition'], 'visible_surfaces' => array_column($rows['SURFACE'][$id] ?? [], 'surface'),
                    'action_space_m' => $pick($take('SPACE', $id), [...$footprint, 'from_h_m', 'to_h_m']),
                    'horizon' => self::one($view['horizon'], ['visible', 'excluded', 'unrestricted'], "data.backgrounds.{$i}.view.horizon"),
                    'required_landmarks' => array_column($rows['LANDMARK'][$id] ?? [], 'ref'),
                ],
                'visible_architecture' => array_column($rows['SEEN'][$id] ?? [], 'ref'),
            ];
        }

        self::leftRows($rows, ['OB' => 'vật thể nào của', 'MAT' => 'hàng AR, TR hay OB nào của', 'LIGHT' => 'hàng LS nào của']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data  the data of an answer that holds environment_3d
     * @param  array<string, list<string>>  $layout  the cells of its rows by their code
     * @return array<string, array<string, array<int|string, array<string, mixed>>>> the rows by their code, their owner and the id they have within it, each cell by its name and every number read, with the path of the row
     *
     * @throws \InvalidArgumentException
     */
    private static function environmentTable(array $data, array $layout): array
    {
        $known = ['place' => array_column($data['locations'], 'id'), 'background' => array_column($data['backgrounds'], 'id')];
        $rows = [];

        foreach ($data['environment_3d'] as $i => $cells) {
            $path = "data.environment_3d.{$i}";
            $code = self::one(is_array($cells) ? (string) ($cells[0] ?? '') : '', array_keys($layout), "{$path}.0");
            $path .= " ({$code})";
            $line = self::row($cells, ['code', ...$layout[$code]], $path);
            $owner = $layout[$code][0];
            $id = $line['id'] ?? ($code === 'MAT' ? $line['ref'] : '');

            if (! in_array($line[$owner], $known[$owner], true)) {
                throw new \InvalidArgumentException("{$path}: \"{$line[$owner]}\" không có trong ".($owner === 'place' ? 'locations' : 'backgrounds').'.');
            }

            foreach ($line as $column => $value) {
                // Only a place with a ceiling has a height, and only a state the sun lights has its two angles.
                $none = $value === '' && ($code === 'SIZE' ? $column === 'height_m' : $code === 'LS' && $line['sun_azimuth_deg'] === $line['sun_elevation_deg']);

                if (! $none && (str_ends_with($column, '_m') || str_ends_with($column, '_deg'))) {
                    $line[$column] = self::decimal($value, "{$path}.{$column}");
                } elseif (isset(self::ENVIRONMENT_WORDS[$code][$column])) {
                    self::one($value, self::ENVIRONMENT_WORDS[$code][$column], "{$path}.{$column}");
                }
            }

            if (in_array($code, self::ENVIRONMENT_LISTS, true)) {
                $rows[$code][$line[$owner]][] = $line + ['path' => $path];
            } elseif (isset($rows[$code][$line[$owner]][$id])) {
                throw new \InvalidArgumentException("{$path}: {$line[$owner]} đã có hàng {$code}".($id === '' ? '' : " của {$id}").'.');
            } else {
                $rows[$code][$line[$owner]][$id] = $line + ['path' => $path];
            }
        }

        return $rows;
    }

    /** @param array<string, array<string, array<int|string, array<string, mixed>>>> $rows environmentTable(), from which the row is taken @return array<string, mixed> */
    private static function takeRow(array &$rows, string $code, string $owner, string $id = ''): array
    {
        $line = $rows[$code][$owner][$id] ?? throw new \InvalidArgumentException("data.environment_3d: {$owner} thiếu hàng {$code}".($id === '' ? '' : " của {$id}").'.');
        unset($rows[$code][$owner][$id]);

        return $line;
    }

    /** @param array<string, array<string, array<int|string, array<string, mixed>>>> $rows environmentTable() @return array<string, mixed> the SIZE row of a place: with a height for a room and for nothing else */
    private static function sizeRow(array &$rows, array $place): array
    {
        $size = self::takeRow($rows, 'SIZE', $place['id']);

        if (($size['height_m'] !== '') !== ($place['setting'] === 'interior')) {
            throw new \InvalidArgumentException("{$size['path']}.height_m: chỉ khai và phải khai khi setting của {$place['id']} là interior.");
        }

        return $size;
    }

    /** @param array<string, array<string, array<int|string, array<string, mixed>>>> $rows environmentTable(), from which the rows are taken @return list<string> the sources of a lighting state, in the order of its LIGHT rows */
    private static function lightSources(array &$rows, string $place, string $light): array
    {
        $mine = array_filter($rows['LIGHT'][$place] ?? [], static fn (array $line): bool => $line['lighting_id'] === $light);
        $rows['LIGHT'][$place] = array_diff_key($rows['LIGHT'][$place] ?? [], $mine);

        return array_column($mine, 'source');
    }

    /**
     * @param  array<string, array<string, array<int|string, array<string, mixed>>>>  $rows  what is left of environmentTable()
     * @param  array<string, string>  $owned  what a row of each code must belong to
     *
     * @throws \InvalidArgumentException for a row that belongs to nothing
     */
    private static function leftRows(array $rows, array $owned): void
    {
        foreach ($owned as $code => $what) {
            foreach ($rows[$code] ?? [] as $owner => $left) {
                foreach ($left as $line) {
                    throw new \InvalidArgumentException("{$line['path']}: \"".($line['id'] ?? $line['ref'] ?? $line['lighting_id'])."\" không phải {$what} {$owner}.");
                }
            }
        }
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, string> the cells of a row by the name of their column
     */
    private static function row(mixed $values, array $columns, string $path): array
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) !== count($columns) || count(array_filter($values, 'is_string')) !== count($columns)) {
            throw new \InvalidArgumentException($path.': cần đúng '.count($columns).' ô chuỗi ('.implode(', ', $columns).').');
        }

        return array_combine($columns, $values);
    }

    private static function decimal(string $value, string $path): float
    {
        if (preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $value) !== 1 || ! is_finite((float) $value)) {
            throw new \InvalidArgumentException($path.": \"{$value}\" phải là số thập phân viết bằng chữ số.");
        }

        return (float) $value;
    }

    /** @param list<string> $allowed */
    private static function one(string $value, array $allowed, string $path): string
    {
        if (! in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException($path.": \"{$value}\" phải là ".implode(', ', $allowed).'.');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $document  the document of a location run of a script of moto-script-v4
     * @param  ?array{plate: string, delivery: string}  $frame  the frame a floor plan was asked for, as its plan carries it
     * @return array{locations: list<array<string, mixed>>, backgrounds: list<array<string, mixed>>, continuity: mixed, unplated: list<array<string, mixed>>} its data in the shape every later step reads, by the reader of its own format; a set in words is never read as a floor plan
     *
     * @throws \InvalidArgumentException when the format is not one of those or a row cannot be read
     */
    public static function read(array $document, ?array $frame = null): array
    {
        $format = $document['format'] ?? null;

        return match (MotoContract::locationFamily($format)) {
            'layout' => $format === MotoContract::LOCATIONS_FORMAT_V8 ? self::environmentData((array) $document['data']) : self::layoutData((array) $document['data'], $frame),
            'compact' => self::compactData((array) $document['data']),
            'film' => (array) $document['data'],
            default => throw new \InvalidArgumentException('Định dạng địa điểm '.json_encode($format, JSON_UNESCAPED_UNICODE).' không đọc được ở bước này (đọc được '.implode(', ', [MotoContract::LOCATIONS_FORMAT_V5, MotoContract::LOCATIONS_FORMAT_V6, MotoContract::LOCATIONS_FORMAT_V7, MotoContract::LOCATIONS_FORMAT_V8]).').'),
        };
    }

    /** @param array<string, float> $print @return string where a thing stands on the floor plan, told from its numbers */
    private static function standing(array $print, float $base, string $facing): string
    {
        $number = MotoEnvironmentView::number(...);

        return $number($print['x_m']).' m from the west side, '.$number($print['y_m']).' m from the south side, '.($base > 0 ? $number($base).' m above the floor, ' : '').'facing '.$facing;
    }

    /** @param array<string, mixed> $item an architecture item of a floor plan @param bool $measured whether its place along the wall and its size are told @return string the item with the wall it belongs to and its material */
    private static function fixture(array $item, bool $measured = true): string
    {
        $kind = str_replace('_', ' ', $item['kind']);

        if (in_array($item['kind'], ['floor', 'ceiling', 'wall'], true)) {
            return ($item['kind'] === 'wall' ? "{$item['wall']} wall" : $kind).": {$item['surface']['words']}";
        }

        $number = MotoEnvironmentView::number(...);
        $start = in_array($item['wall'], ['north', 'south'], true) ? 'west' : 'south';
        $where = "{$kind} ".($item['kind'] === 'portal_frame' ? 'set along the' : 'in the')." {$item['wall']} wall";

        return ! $measured ? "{$where}: {$item['surface']['words']}" : "{$where}, ".$number($item['offset_m'])." m from its {$start} end, ".$number($item['width_m']).' m wide and '.$number($item['height_m']).' m high'
            .($item['sill_m'] > 0 ? ', its lower edge '.$number($item['sill_m']).' m above the floor' : '').": {$item['surface']['words']}";
    }

    /**
     * @param  array<string, mixed>  $place  a place layoutData() read
     * @param  array<string, mixed>  $light  one of its lighting states
     * @param  ?array<string, mixed>  $camera  MotoEnvironmentView::camera(), null for a background without a measured one
     * @return string the quality of the light, then each source with the side of this frame its light comes from, read from where the source stands and where the camera looks; without a camera, with its side of the world
     */
    private static function lit(array $place, array $light, ?array $camera): string
    {
        $words = [];
        $clean = static fn (string $text): string => rtrim(trim($text), " .,;:\n");

        foreach ((array) $light['sources'] as $index => $id) {
            if ($id === 'sun') {
                if ($light['sun'] !== null) {
                    $from = $camera === null
                        ? 'from the '.['north', 'north-east', 'east', 'south-east', 'south', 'south-west', 'west', 'north-west'][(int) round($light['sun']['azimuth_deg'] / 45) % 8]
                        : MotoEnvironmentView::lightFrom($camera, MotoEnvironmentView::sun($light['sun']['azimuth_deg'], $light['sun']['elevation_deg']));
                    $words[] = "sunlight coming {$from}, the sun ".MotoEnvironmentView::number($light['sun']['elevation_deg']).' degrees above the horizon';
                }

                continue;
            }

            $source = MotoEnvironmentBuilder::sourceOf($place, (string) $id);

            if ($source !== null) {
                $wall = array_column($place['set_design']['items'], 'wall', 'id')[$id] ?? null;
                $words[] = "the {$source['name']} ".($camera === null && $wall !== null ? "in the {$wall} wall " : '').($index === 0 ? 'is the key light' : 'adds light')
                    .($camera === null ? '' : ', coming '.MotoEnvironmentView::lightFrom($camera, array_map(static fn (float $a, float $b): float => $a - $b, $source['center'], $camera['target'])));
            }
        }

        return implode('; ', array_filter([$clean((string) $light['quality']), ...$words]));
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
                // A floor plan also says where the thing now stands; a set in words has no such key.
                $object = array_filter(['footprint' => $background['set_state']['moves'][$ref] ?? null]) + $object;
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
     * @param  array<string, mixed>  $background  a background layoutData() read
     * @param  array<string, mixed>  $place  its location
     * @param  list<array<string, mixed>>  $objects  inView() of the background
     * @param  array{plate: string, delivery: string}  $frame  the frame the run pinned
     * @return list<array{key: string, text: string, source: string}> what the still image must show, told once and only as far as this camera sees it, in this order: the frame, the viewpoint, the space left empty, the surfaces, openings and objects the background lists with the side and depth they have in the frame, the light from the side this camera has it, the moment, the few features that mark the place, what the standard image may show that this view lacks, what to avoid. The whole room and a second sentence about the camera never follow
     */
    private static function layoutParts(array $background, array $place, array $objects, array $frame): array
    {
        $parts = [];
        $plate = (string) $background['id'];
        $id = (string) $place['id'];
        $piece = static fn (mixed $text): string => rtrim(trim((string) $text), " .,;:\n");
        $join = static fn (array $texts, string $by): string => implode($by, array_values(array_filter(array_map($piece, $texts), static fn (string $text): bool => $text !== '')));
        $add = static function (string $key, string $text, string $source) use (&$parts): void {
            if (trim($text) !== '') {
                $parts[] = ['key' => $key, 'text' => $text, 'source' => $source];
            }
        };
        $camera = MotoEnvironmentView::camera($background['framing'], $frame);
        // Only what this camera meets is told: a thing listed but outside the frame would pull the picture toward it.
        $inFrame = static fn (array $box): bool => MotoEnvironmentView::shareOf($camera, $box)['plate'] > 0;
        $fixtures = array_values(array_filter(
            $place['set_design']['items'],
            static fn (array $item): bool => in_array($item['id'], $background['visible_architecture'], true) && $inFrame(MotoEnvironmentBuilder::itemBox($place, $item)),
        ));
        $shown = array_values(array_filter($objects, static fn (array $object): bool => $object['present'] === true && $inFrame(MotoEnvironmentBuilder::objectBox($object))));

        $add('composition', $piece($background['composition']), $plate);
        $add('camera', $background['camera'], $plate);
        $add('empty', self::emptySpace($background['framing']['action_space'], $camera), $plate);
        $add('surfaces', $join(self::surfacesInFrame($place, $background, $camera), '; '), $plate);
        $add('architecture', $join(array_map(static fn (array $item): string => $join([
            str_replace('_', ' ', $item['kind']).': '.$piece($item['surface']['words']),
            MotoEnvironmentView::placed($camera, MotoEnvironmentBuilder::center(MotoEnvironmentBuilder::itemBox($place, $item))) ?? 'at the edge of the frame',
        ], ', '), $fixtures), '; '), $plate);
        $add('equipment', $join(array_map(static fn (array $object): string => $object['name'].': '.$join([
            $object['material'], $object['condition'],
            MotoEnvironmentView::placed($camera, MotoEnvironmentBuilder::center(MotoEnvironmentBuilder::objectBox($object))) ?? 'at the edge of the frame',
        ], ', '), $shown), '; '), $plate);
        $add('light', $background['lighting'], $plate);
        $add('time', $piece($background['time_of_day']), $plate);
        $add('weather', $piece($background['weather']), $plate);
        $add('atmosphere', $piece($background['atmosphere']), $plate);
        $add('ground', $background['ground'] === 'unspecified' ? '' : $background['ground'], $plate);
        $add('identity', $join([$place['name'], ...array_map('strval', (array) $place['set_design']['identity_rules'])], '; '), $id);
        $add('absent', $join(array_map(static fn (array $object): string => $join([$object['name'], $object['material']], ': '), self::absent($place, $background)), '; '), $plate);
        $add('avoid', $join((array) $background['avoid'], ', '), $plate);

        return $parts;
    }

    /** @param array<string, mixed> $place a place environmentData() read @return array<string, mixed> the place as filmParts() tells an image of it: its name first among what marks it, and its architecture and terrain by their materials, alike ones together, with no measure */
    private static function pictured(array $place): array
    {
        $alike = [];

        foreach ([
            ...array_map(static fn (array $item): string => self::fixture($item, false), $place['set_design']['items']),
            ...array_map(static fn (array $strip): string => (self::STRIP_NAMES[$strip['kind']] ?? $strip['kind']).": {$strip['surface']['words']}", $place['terrain']),
        ] as $told) {
            [$name, $words] = explode(': ', $told, 2);
            $alike[rtrim(trim($words), ' .,;:')][] = $name;
        }

        return ['set_design' => [
            'architecture' => implode('; ', array_map(static fn (array $names, int|string $words): string => implode(', ', array_unique($names)).($words === '' ? '' : ": {$words}"), $alike, array_keys($alike))),
            'identity_rules' => [$place['name'], ...$place['set_design']['identity_rules']],
        ] + $place['set_design']] + $place;
    }

    /** @param array<string, mixed> $space @param array<string, mixed> $camera @return string the box the action will occupy, as this frame shows it */
    private static function emptySpace(array $space, array $camera): string
    {
        $number = MotoEnvironmentView::number(...);
        $print = $space['footprint'];
        $at = MotoEnvironmentView::placed($camera, MotoEnvironmentBuilder::center(MotoEnvironmentView::boxOf($print, $space['from_m'], $space['to_m'])));

        return 'A clear space of about '.$number(max($print['size_x_m'], $print['size_y_m'])).' m by '.$number(min($print['size_x_m'], $print['size_y_m'])).' m, from '.$number($space['from_m']).' to '.$number($space['to_m']).' m high'
            .($at === null ? '' : ', '.$at).'; nothing stands in it';
    }

    /**
     * @param  array<string, mixed>  $place
     * @param  array<string, mixed>  $background
     * @param  array<string, mixed>  $camera
     * @return list<string> each surface the background lists that the camera meets, with its material and how it lies in this frame
     */
    private static function surfacesInFrame(array $place, array $background, array $camera): array
    {
        $seen = MotoEnvironmentView::coverage($camera, $place);
        $strips = array_column($place['terrain'], null, 'id');
        $told = [];

        foreach ($background['framing']['visible_surfaces'] as $id) {
            $hit = $seen[$id] ?? null;

            if ($hit === null) {
                continue;
            }

            $strip = $strips[$id] ?? null;
            $where = match (true) {
                $strip !== null && $strip['height_m'] > 0 => MotoEnvironmentView::depth($camera, $hit['depth_m']),
                $strip !== null && in_array($strip['kind'], ['road', 'shoulder'], true) => MotoEnvironmentView::crossing($camera, $strip['runs']),
                str_starts_with($id, 'wall_') => MotoEnvironmentView::side($hit['x']),
                default => '',
            };
            $name = match (true) {
                $strip !== null => self::STRIP_NAMES[$strip['kind']] ?? $strip['kind'],
                str_starts_with($id, 'wall_') => 'wall',
                default => $id,
            };
            $words = $strip['surface']['words'] ?? MotoEnvironmentBuilder::surfaceItem($place, $id)['surface']['words'] ?? '';
            $told[] = $name.($words === '' ? '' : ': '.rtrim(trim($words), ' .,;:')).($where === '' ? '' : ', '.$where).($hit['crop'] >= 0.6 ? ', filling most of the frame' : '');
        }

        return $told;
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
