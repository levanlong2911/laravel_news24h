<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Services\Video\StageAnswerRejected;
use App\Video\Inspiration\PhaseOneEvidence;
use App\Video\Llm\JsonAnswer;
use RuntimeException;

/**
 * Assembly protocol moto-design-assembly-v1: the model writes the design it is asked to design, the code fills the values that are fixed — by the pinned DNA, the schema of the design record and the pinned model-sheet cameras — and the two are joined into one design record of the pinned MotoDesign schema.
 *
 * Nothing here writes design content: a value the model left out stays out, and the check of the record reports it.
 */
final class MotoDesignAssembly
{
    public const PROTOCOL = 'moto-design-assembly-v1';

    /** @var string the key of the answer that maps every kept feature, must-avoid item and identity cue of the DNA to the identity rules that carry it; it is read here and never part of the design record */
    public const COVERAGE = 'dna_coverage';

    /** @var string the name the check of a joined record carries in place of the reduced technical schema: the record is held to the whole pinned schema */
    public const FINAL_SCHEMA_CHECK = 'moto-design-pinned-schema-v1';

    /** @var string the version of fromApiEntries(), which a run answered through the API in MotoDesignApiOutput pins: the three objects with free keys the API cannot hold come back as lists of {key, value} entries and are turned into those objects before the answer is joined */
    public const API_CONVERTER = 'moto-design-api-entries-v1';

    /** @var int how many faults against the generation schema the reason of a rejected answer quotes */
    private const SHOWN_ERRORS = 8;

    public const API_COMPACT_CONVERTER = 'moto-design-api-compact-v1';

    /** Compact transport column order; schema 2.0.0 describes these same rows. */
    private const COMPACT_COLUMNS = [
        '/$defs/participant_role' => ['row' => [['id', 'description'], false]],
        '/$defs/tyre' => ['row' => [['value', 'basis'], true]],
        '/$defs/measure' => ['texts' => [['unit', 'basis'], false]],
        '/$defs/box' => ['row' => [['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'], false]],
        '/$defs/configuration' => ['texts' => [['id', 'name', 'description'], false]],
        '/$defs/light' => ['row' => [['id', 'source', 'position', 'serves', 'installed', 'operable'], false]],
        '/$defs/motorcycle' => ['texts' => [['name', 'concept', 'symmetry', 'silhouette', 'engineering_notes'], false]],
        '/$defs/motorcycle/properties/signature_moments/items' => ['texts' => [['id', 'description', 'time_light'], true]],
        '/$defs/motorcycle/properties/specs/properties/justifications/items' => ['row' => [['key', 'value'], false]],
        '/$defs/motorcycle/properties/palette/items' => ['row' => [['id', 'role', 'name', 'hex', 'finish', 'applied_to'], false]],
        '/$defs/motorcycle/properties/materials/items' => ['row' => [['element', 'material', 'finish'], false]],
        '/$defs/motorcycle/properties/markings/items' => ['texts' => [['part', 'kind', 'description', 'technique', 'placement', 'coverage', 'from_state'], false]],
        '/$defs/part' => ['texts' => [['id', 'kind', 'name', 'origin', 'parent', 'description', 'from_state', 'until_state'], true]],
        '/$defs/part/properties/faces/items' => ['row' => [['facing', 'description'], false]],
        '/$defs/part/properties/surfaces/items' => ['row' => [['element', 'color_id', 'material', 'finish'], true]],
        '/$defs/part/properties/relations/items' => ['row' => [['type', 'target', 'note'], false]],
        '/$defs/part/properties/elements/items' => ['texts' => [['element', 'arrangement', 'size'], true]],
        '/$defs/line' => ['row' => [['id', 'kind', 'function', 'from', 'to', 'routing', 'exposure'], false]],
        '/$defs/system' => ['texts' => [['id', 'kind', 'name', 'function', 'service_access'], false]],
        '/$defs/rider_interface' => ['texts' => [['riding_position', 'controls_use'], false]],
        '/$defs/rider_interface/properties/contact_points/items' => ['row' => [['part', 'contact', 'description'], false]],
        '/$defs/connection' => ['texts' => [['id', 'kind', 'description'], false]],
        '/$defs/feature' => ['texts' => [['purpose', 'principle', 'visible_expression', 'effect', 'from_state'], true]],
        '/$defs/feature/properties/modes/items' => ['texts' => [['id', 'name', 'effect'], true]],
        '/$defs/condition' => ['texts' => [['quantity', 'comparator'], false]],
        '/$defs/limit' => ['texts' => [['id', 'feature', 'otherwise', 'basis'], false]],
        '/$defs/limit/properties/applies_to' => ['row' => [['kind', 'id'], true]],
        '/$defs/design_stage' => ['texts' => [['text', 'setting_brief', 'outcome'], false]],
        '/$defs/build_state' => ['texts' => [['text', 'setting_brief', 'outcome'], false]],
        '/$defs/checkpoint' => ['texts' => [['id', 'label', 'surface'], true]],
        '/$defs/checkpoint/properties/in_progress/items' => ['row' => [['part', 'description'], false]],
        '/$defs/checkpoint/properties/exceptions/items' => ['row' => [['part', 'presence', 'configuration', 'description'], true]],
        '/$defs/identity_rule' => ['texts' => [['id', 'kind', 'description', 'from_state'], true]],
        '/$defs/source_issue' => ['texts' => [['id', 'problem', 'impact'], false]],
        '/$defs/view_detail/properties/camera' => ['row' => [['azimuth_deg', 'elevation_deg'], false]],
    ];

    /** @var string the version of fromApiRows(), which a run answered in MotoDesignApiOutput 3.0.0 pins: every value comes as a cell of a row, a row of a list of rows starts with its kind, and the rows are turned into the compact answer fromApiCompact() reads */
    public const API_ROWS_CONVERTER = 'moto-design-api-rows-v1';

    /** @var string the format a MotoDesignApiOutput 3.0.0 answer declares */
    private const ROWS_FORMAT = 'moto-design-rows-v1';

    /** @var list<string> the stages that are the design and have no checkpoints; every other stage is a physical stage */
    private const DESIGN_STAGES = ['BS01', 'BS02'];

    /** @var list<string> the specs that are a tyre size, written with a value cell and a basis cell; every other spec is a number */
    private const TYRE_SPECS = ['front_tyre', 'rear_tyre'];

    /** @var list<string> the keys of the rider points, each written in one rider_point row */
    private const RIDER_POINTS = ['seat', 'grip_left', 'grip_right', 'peg_left', 'peg_right'];

    /** @var array<string, array<string, string>> the columns of the single rows of MotoDesignApiOutput 3.0.0, in the order its schema states them, each with how its cell is read: text one string; cell [] or one string, kept as the cell; nullable [] or one string, read as null or the string; list any strings; number one number; number_cell [] or one number; numbers any numbers; integer one integer; integer_cell [] or one integer; boolean "true" or "false" */
    private const SINGLE_ROW_COLUMNS = [
        'motorcycle' => ['name' => 'text', 'concept' => 'text', 'symmetry' => 'text', 'silhouette' => 'text', 'engineering_notes' => 'text', 'base_engine' => 'text', 'lighting_text' => 'text', 'lighting_sources' => 'list'],
        'part' => ['id' => 'cell', 'kind' => 'cell', 'name' => 'cell', 'origin' => 'cell', 'parent' => 'cell', 'description' => 'cell', 'from_state' => 'cell', 'until_state' => 'cell', 'present' => 'boolean', 'extent' => 'numbers'],
        'feature' => ['purpose' => 'cell', 'principle' => 'cell', 'visible_expression' => 'cell', 'effect' => 'cell', 'from_state' => 'cell', 'parts' => 'list', 'use_sequence' => 'list', 'risks' => 'list'],
        'stage' => ['id' => 'text', 'text' => 'text', 'setting_brief' => 'text', 'outcome' => 'text', 'refs' => 'list', 'participant_roles' => 'list', 'model_medium' => 'cell', 'scale_denominator' => 'integer_cell'],
    ];

    /** @var array<string, array<string, array<string, string>>> the columns of every kind of row of MotoDesignApiOutput 3.0.0, per holder of the list of rows — data, a part, a feature or a stage — in the order its schema states them, each with how its cell is read as in SINGLE_ROW_COLUMNS */
    private const ROW_KIND_COLUMNS = [
        'data' => [
            'role' => ['id' => 'text', 'description' => 'text'],
            'moment' => ['id' => 'cell', 'description' => 'cell', 'time_light' => 'cell', 'hero' => 'boolean', 'parts' => 'list', 'configurations' => 'list', 'limits' => 'list'],
            'spec' => ['key' => 'text', 'value' => 'cell', 'basis' => 'cell'],
            'justification' => ['key' => 'text', 'text' => 'text'],
            'profile' => ['values' => 'numbers'],
            'color' => ['id' => 'text', 'role' => 'text', 'name' => 'text', 'hex' => 'text', 'finish' => 'text', 'applied_to' => 'text'],
            'material' => ['element' => 'text', 'material' => 'text', 'finish' => 'text'],
            'marking' => ['part' => 'text', 'kind' => 'text', 'description' => 'text', 'technique' => 'text', 'placement' => 'text', 'coverage' => 'text', 'from_state' => 'text', 'color_ids' => 'list', 'shown_in_model_sheet' => 'boolean'],
            'system' => ['id' => 'text', 'kind' => 'text', 'name' => 'text', 'function' => 'text', 'service_access' => 'text', 'parts' => 'list'],
            'line' => ['system' => 'text', 'id' => 'text', 'kind' => 'text', 'function' => 'text', 'from' => 'text', 'to' => 'text', 'routing' => 'text', 'exposure' => 'text'],
            'rider' => ['riding_position' => 'text', 'controls_use' => 'text', 'heat' => 'text', 'passenger_allowed' => 'boolean', 'passenger_parts' => 'list', 'lean_angle_left' => 'number_cell', 'lean_angle_left_basis' => 'text', 'lean_angle_right' => 'number_cell', 'lean_angle_right_basis' => 'text', 'steering_lock' => 'number_cell', 'steering_lock_basis' => 'text'],
            'rider_point' => ['key' => 'text', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
            'contact' => ['part' => 'text', 'contact' => 'text', 'description' => 'text'],
            'connection' => ['id' => 'text', 'kind' => 'text', 'description' => 'text', 'between' => 'list', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
            'limit' => ['id' => 'text', 'feature' => 'text', 'otherwise' => 'text', 'basis' => 'text', 'applies_to_kind' => 'cell', 'applies_to_id' => 'cell', 'requires' => 'list', 'procedures' => 'list', 'governs' => 'list', 'otherwise_configurations' => 'list', 'static_display' => 'boolean'],
            'condition' => ['limit' => 'text', 'quantity' => 'text', 'comparator' => 'text', 'value' => 'number'],
            'rule' => ['id' => 'cell', 'kind' => 'cell', 'description' => 'cell', 'from_state' => 'cell', 'scope' => 'list', 'refs' => 'list'],
            'issue' => ['id' => 'text', 'problem' => 'text', 'impact' => 'text', 'blocking' => 'boolean', 'paths' => 'list'],
            'display' => ['configurations' => 'list'],
            'view' => ['id' => 'text', 'target' => 'text', 'visible' => 'list', 'partial' => 'list', 'uncertain' => 'list', 'issues' => 'list', 'camera' => 'numbers'],
        ],
        'part' => [
            'face' => ['facing' => 'text', 'description' => 'text'],
            'surface' => ['element' => 'cell', 'color_id' => 'cell', 'material' => 'cell', 'finish' => 'cell'],
            'relation' => ['type' => 'text', 'target' => 'text', 'note' => 'text'],
            'element' => ['count' => 'integer', 'element' => 'cell', 'arrangement' => 'cell', 'size' => 'cell'],
            'configuration' => ['id' => 'text', 'name' => 'text', 'description' => 'text', 'default' => 'boolean'],
            'light' => ['id' => 'text', 'source' => 'text', 'position' => 'text', 'serves' => 'text', 'installed' => 'text', 'operable' => 'text'],
            'point' => ['key' => 'text', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
        ],
        'feature' => [
            'mode' => ['id' => 'cell', 'name' => 'cell', 'effect' => 'cell', 'configurations' => 'list'],
            'measure' => ['key' => 'text', 'value' => 'number', 'unit' => 'text', 'basis' => 'text'],
        ],
        'stage' => [
            'checkpoint' => ['id' => 'cell', 'label' => 'cell', 'surface' => 'cell', 'frame' => 'nullable', 'bodywork' => 'nullable', 'engine' => 'nullable', 'wheels' => 'nullable', 'temporary' => 'list'],
            'in_progress' => ['checkpoint' => 'text', 'part' => 'text', 'description' => 'text'],
            'exception' => ['checkpoint' => 'text', 'part' => 'cell', 'presence' => 'cell', 'configuration' => 'cell', 'description' => 'cell'],
        ],
    ];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var string the input key a run of a moto-design-v4 design pins its fixed values under; every reader of the stored design decodes its rows with these values, never with the sources of a later run */
    public const SOURCES_V4 = 'design_sources';

    /** @var string MotoDesign 4.0.0: every value of a moto-design-v4 design written in rows of cells, the motorcycle and the operational limits included */
    public const SCHEMA_ROWS = '4.0.0';

    /** @var string MotoDesign 4.1.0: the motorcycle and each operational limit written as objects with named fields, every other value in rows of cells */
    public const SCHEMA_NAMED = '4.1.0';

    /** @var list<string> the fields of the motorcycle object of MotoDesign 4.1.0 that hold a text, in the order its schema states them */
    private const MOTORCYCLE_TEXTS_NAMED = ['name', 'concept', 'symmetry', 'silhouette', 'engineering_notes', 'base_engine', 'lighting_text'];

    /** @var list<string> the fields of a limit object of MotoDesign 4.1.0 that hold a text, in the order its schema states them */
    private const LIMIT_TEXTS_NAMED = ['id', 'feature', 'otherwise', 'basis', 'applies_to_kind'];

    /** @var list<string> the fields of a limit object of MotoDesign 4.1.0 that hold a list of strings, in the order its schema states them */
    private const LIMIT_LISTS_NAMED = ['requires', 'procedures', 'governs', 'otherwise_configurations'];

    /** @var array<string, string> the three roles of a moto-design-v4 design, by id, in their order */
    public const ROLES_V4 = ['ROLE01' => 'Lead Designer', 'ROLE02' => 'Master Fabricator', 'ROLE03' => 'Test Rider'];

    /** @var string the make of every moto-design-v4 design */
    private const MAKE_V4 = 'Harley-Davidson';

    /** @var string the fictional status every moto-design-v4 design carries */
    private const FICTIONAL_STATUS_V4 = 'CUSTOM BUILD CONCEPT — NOT A REAL MOTORCYCLE';

    /** @var array<string, string> the coordinate system every moto-design-v4 design is measured in */
    private const COORDINATE_SYSTEM_V4 = [
        'x' => 'millimetres rearward from the front axle centre',
        'y' => "millimetres from the centreline, positive to the rider's left",
        'z' => 'millimetres above the ground plane',
    ];

    /** @var list<string> the model-sheet views of a moto-design-v4 design, in order */
    private const VIEWS_V4 = ['MS1', 'MS2', 'MS3', 'MS4', 'MS5', 'MS6', 'MS7', 'MS8'];

    /** @var list<string> the views whose azimuth and elevation the design writes; every other camera is the pinned one */
    private const DETAIL_VIEWS_V4 = ['MS8'];

    /** @var list<string> the keys of a camera, in the order a decoded view writes them */
    private const CAMERA_KEYS_V4 = ['azimuth_deg', 'elevation_deg', 'projection', 'lens_mm', 'front'];

    /** @var array<string, string> the unit of every numeric spec of a moto-design-v4 design */
    private const SPEC_UNITS_V4 = ['wheelbase' => 'mm', 'rake' => 'deg', 'trail' => 'mm', 'seat_height' => 'mm', 'ground_clearance' => 'mm', 'dry_weight' => 'kg', 'displacement' => 'cc', 'fuel_capacity' => 'l', 'front_wheel_diameter' => 'in', 'rear_wheel_diameter' => 'in', 'power' => 'hp', 'torque' => 'Nm'];

    /** @var list<string> the rider clearances measured in degrees */
    private const CLEARANCES_V4 = ['lean_angle_left', 'lean_angle_right', 'steering_lock'];

    /** @var array<string, array<string, string>> the columns of the single rows of MotoDesign 4.0.0, in the order its schema states them, each read as SINGLE_ROW_COLUMNS says; 4.1.0 has the same part and feature rows and writes the motorcycle as an object */
    private const SINGLE_ROW_COLUMNS_V4 = [
        'motorcycle' => ['name' => 'text', 'concept' => 'text', 'symmetry' => 'text', 'silhouette' => 'text', 'engineering_notes' => 'text', 'base_engine' => 'text', 'lighting_text' => 'text', 'lighting_sources' => 'list'],
        'part' => ['id' => 'text', 'kind' => 'text', 'name' => 'text', 'origin' => 'text', 'parent' => 'nullable', 'description' => 'text', 'present' => 'boolean', 'extent' => 'numbers'],
        'feature' => ['purpose' => 'text', 'principle' => 'text', 'visible_expression' => 'text', 'effect' => 'nullable', 'parts' => 'list', 'use_sequence' => 'list', 'risks' => 'list'],
    ];

    /** @var array<string, array<string, array<string, string>>> the columns of every kind of row of MotoDesign 4.0.0, per holder of the list of rows — data, a part or a feature — in the order its schema states them, each read as SINGLE_ROW_COLUMNS says; 4.1.0 has the same rows except limit and condition (rowKindsV4()) */
    private const ROW_KIND_COLUMNS_V4 = [
        'data' => [
            'role' => ['id' => 'text', 'description' => 'text'],
            'moment' => ['id' => 'text', 'description' => 'text', 'time_light' => 'nullable', 'hero' => 'boolean', 'parts' => 'list', 'configurations' => 'list', 'limits' => 'list'],
            'spec' => ['key' => 'text', 'value' => 'nullable', 'basis' => 'text'],
            'justification' => ['key' => 'text', 'text' => 'text'],
            'profile' => ['values' => 'numbers'],
            'color' => ['id' => 'text', 'role' => 'text', 'name' => 'text', 'hex' => 'text', 'finish' => 'text', 'applied_to' => 'text'],
            'material' => ['element' => 'text', 'material' => 'text', 'finish' => 'text'],
            'marking' => ['part' => 'text', 'kind' => 'text', 'description' => 'text', 'technique' => 'text', 'placement' => 'text', 'coverage' => 'text', 'color_ids' => 'list', 'shown_in_model_sheet' => 'boolean'],
            'system' => ['id' => 'text', 'kind' => 'text', 'name' => 'text', 'function' => 'text', 'service_access' => 'text', 'parts' => 'list'],
            'line' => ['system' => 'text', 'id' => 'text', 'kind' => 'text', 'function' => 'text', 'from' => 'text', 'to' => 'text', 'routing' => 'text', 'exposure' => 'text'],
            'rider' => ['riding_position' => 'text', 'controls_use' => 'text', 'heat' => 'text', 'passenger_allowed' => 'boolean', 'passenger_parts' => 'list', 'lean_angle_left' => 'number_cell', 'lean_angle_left_basis' => 'text', 'lean_angle_right' => 'number_cell', 'lean_angle_right_basis' => 'text', 'steering_lock' => 'number_cell', 'steering_lock_basis' => 'text'],
            'rider_point' => ['key' => 'text', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
            'contact' => ['part' => 'text', 'contact' => 'text', 'description' => 'text'],
            'connection' => ['id' => 'text', 'kind' => 'text', 'description' => 'text', 'between' => 'list', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
            'limit' => ['id' => 'text', 'feature' => 'text', 'otherwise' => 'text', 'basis' => 'text', 'applies_to_kind' => 'text', 'applies_to_id' => 'nullable', 'requires' => 'list', 'procedures' => 'list', 'governs' => 'list', 'otherwise_configurations' => 'list', 'static_display' => 'boolean'],
            'condition' => ['limit' => 'text', 'quantity' => 'text', 'comparator' => 'text', 'value' => 'number'],
            'rule' => ['id' => 'text', 'kind' => 'text', 'description' => 'text', 'scope' => 'list', 'refs' => 'list'],
            'issue' => ['id' => 'text', 'problem' => 'text', 'impact' => 'text', 'blocking' => 'boolean', 'paths' => 'list'],
            'display' => ['configurations' => 'list'],
            'view' => ['id' => 'text', 'target' => 'text', 'visible' => 'list', 'partial' => 'list', 'uncertain' => 'list', 'issues' => 'list', 'camera' => 'numbers'],
        ],
        'part' => [
            'face' => ['facing' => 'text', 'description' => 'text'],
            'surface' => ['element' => 'text', 'color_id' => 'nullable', 'material' => 'text', 'finish' => 'text'],
            'relation' => ['type' => 'text', 'target' => 'text', 'note' => 'text'],
            'element' => ['count' => 'integer', 'element' => 'text', 'arrangement' => 'text', 'size' => 'nullable'],
            'configuration' => ['id' => 'text', 'name' => 'text', 'description' => 'text', 'default' => 'boolean'],
            'light' => ['id' => 'text', 'source' => 'text', 'position' => 'text', 'serves' => 'text'],
            'point' => ['key' => 'text', 'x' => 'number', 'y' => 'number_cell', 'z' => 'number'],
        ],
        'feature' => [
            'mode' => ['id' => 'text', 'name' => 'text', 'effect' => 'nullable', 'configurations' => 'list'],
            'measure' => ['key' => 'text', 'value' => 'number', 'unit' => 'text', 'basis' => 'text'],
        ],
    ];

    /**
     * @return ?string the assembly protocol a Phase 3 prompt declares, null when it declares none and the model writes the whole record
     *
     * @throws RuntimeException when the prompt declares a protocol this code does not run
     */
    public static function protocolOf(string $prompt): ?string
    {
        if (preg_match('/Assembly protocol: `([^`\s]+)`/u', $prompt, $found) !== 1) {
            return null;
        }

        return $found[1] === self::PROTOCOL
            ? self::PROTOCOL
            : throw new RuntimeException("Prompt khai assembly protocol {$found[1]} mà code chỉ chạy ".self::PROTOCOL.' — không gọi model.');
    }

    /**
     * @param  array<string, mixed>  $dna  the DNA the design is built from
     * @param  array<string, mixed>  $modelSheet  the pinned model-sheet presentation with its cameras
     * @param  string  $finalSchema  the pinned schema of the design record, as stored
     * @return array<string, mixed> every value the code fills, read once from the pinned sources, and the order the record keeps its keys in
     *
     * @throws RuntimeException naming the source value that is missing, so no model is called for a record that could not be assembled
     */
    public static function sources(string $projectId, string $promptVersion, array $dna, array $modelSheet, string $finalSchema): array
    {
        $schema = json_decode($finalSchema, true);
        $missing = static fn (string $what): RuntimeException => new RuntimeException("Không ghép được bản thiết kế: {$what} — không gọi model.");

        if (! is_array($schema) || ! is_array($schema['$defs'] ?? null)) {
            throw $missing('schema MotoDesign đã ghim không đọc được');
        }

        $defs = $schema['$defs'];
        $const = static function (mixed $node, string $what) use ($missing): mixed {
            return is_array($node) && array_key_exists('const', $node) ? $node['const'] : throw $missing("schema MotoDesign đã ghim không cố định {$what}");
        };
        $fixed = static function (array $items, array $keys) use ($missing): array {
            $rows = [];

            foreach ($items as $index => $item) {
                $found = [];

                foreach ([$item, ...(array) ($item['allOf'] ?? [])] as $part) {
                    foreach ($keys as $key) {
                        if (is_array($part['properties'][$key] ?? null) && array_key_exists('const', $part['properties'][$key])) {
                            $found[$key] = $part['properties'][$key]['const'];
                        }
                    }
                }

                if (count($found) !== count($keys)) {
                    throw $missing('schema MotoDesign đã ghim không cố định '.implode(', ', $keys)." của mục thứ {$index}");
                }

                $rows[] = $found;
            }

            return $rows;
        };
        ['platform' => $platform, 'rider' => $rider, 'features' => $features, 'departures' => $departures, 'coverage' => $coverage] = self::fromDna($dna);

        $roles = array_column($fixed((array) ($defs['data']['properties']['participant_roles']['prefixItems'] ?? []), ['id', 'name']), 'name', 'id');
        $stages = array_column($fixed((array) ($defs['build_states']['prefixItems'] ?? []), ['id', 'kind']), 'kind', 'id');
        $viewItems = (array) ($defs['model_sheet']['properties']['views']['prefixItems'] ?? []);
        $cameraKeys = array_keys((array) ($defs['camera']['properties'] ?? []));
        $views = [];
        $detail = [];

        foreach ($fixed($viewItems, ['id']) as $index => $row) {
            $camera = $modelSheet['cameras'][$row['id']] ?? null;

            if (! is_array($camera)) {
                throw $missing("cấu hình model sheet đã ghim không có camera {$row['id']}");
            }

            $views[$row['id']] = array_intersect_key($camera, array_flip($cameraKeys));

            foreach ((array) ($viewItems[$index]['allOf'] ?? []) as $part) {
                if (isset($part['properties']['camera'])) {
                    $detail[] = $row['id'];
                }
            }
        }

        if ($roles === [] || $stages === [] || $views === []) {
            throw $missing('schema MotoDesign đã ghim không cố định vai, giai đoạn hoặc view');
        }

        return [
            'protocol' => self::PROTOCOL,
            'envelope' => [
                'format' => $const($schema['properties']['format'] ?? null, 'format'),
                'phase' => $const($schema['properties']['phase'] ?? null, 'phase'),
                'prompt_version' => $promptVersion,
                'project_id' => $projectId,
            ],
            'base' => [
                'make' => $const($defs['motorcycle']['properties']['base']['properties']['make'] ?? null, 'motorcycle.base.make'),
                'family' => $platform['family'],
                'model' => $platform['model'],
                'era' => $platform['era'],
                'engine_family' => $platform['engine_family'],
            ],
            'motorcycle' => [
                'fictional_status' => $const($defs['motorcycle']['properties']['fictional_status'] ?? null, 'motorcycle.fictional_status'),
                'coordinate_system' => array_map(static fn (mixed $axis) => $const($axis, 'motorcycle.coordinate_system'), (array) ($defs['motorcycle']['properties']['coordinate_system']['properties'] ?? [])),
            ],
            'rider' => ['height_cm' => $rider['height_cm'], 'build' => $rider['build']],
            'features' => $features,
            'departures' => array_values($departures),
            'roles' => $roles,
            'stages' => $stages,
            'views' => $views,
            'detail_views' => array_values(array_unique($detail)),
            'units' => self::unitPaths($defs, (array) $defs['data'], []),
            'coverage' => $coverage,
            'order' => [
                'top' => array_keys((array) $schema['properties']),
                'motorcycle' => array_keys((array) $defs['motorcycle']['properties']),
                'base' => array_keys((array) $defs['motorcycle']['properties']['base']['properties']),
                'rider_interface' => array_keys((array) $defs['rider_interface']['properties']),
                'feature' => array_keys((array) $defs['feature']['properties']),
                'role' => array_keys((array) $defs['participant_role']['properties']),
                'design_stage' => array_keys((array) $defs['design_stage']['properties']),
                'build_state' => array_keys((array) $defs['build_state']['properties']),
                'view' => array_keys((array) $defs['view']['properties']),
                'camera' => $cameraKeys,
                'spec' => array_keys((array) $defs['spec']['properties']),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $dna  the DNA the design is built from
     * @return array{platform: array<string, mixed>, rider: array<string, mixed>, features: array<string, array{name: string, kind: string, visible_at_rest: bool}>, departures: list<string>, coverage: array<string, string>} what the design takes from the DNA as it is: the base, the rider, the name, kind and visibility at rest of each feature, the departure ids and the source key of every kept feature, must-avoid item and identity cue
     *
     * @throws RuntimeException naming the DNA value that is missing, so no model is called
     */
    private static function fromDna(array $dna): array
    {
        $missing = static fn (string $what): RuntimeException => new RuntimeException("Không ghép được bản thiết kế: {$what} — không gọi model.");
        $platform = $dna['brief']['platform'] ?? null;
        $rider = $dna['brief']['rider'] ?? null;

        foreach (['family', 'era', 'engine_family'] as $key) {
            if (! is_string($platform[$key] ?? null) || trim($platform[$key]) === '') {
                throw $missing("dna.brief.platform.{$key} không có giá trị");
            }
        }

        if (! is_array($platform) || ! array_key_exists('model', $platform) || ! (is_string($platform['model']) || $platform['model'] === null)) {
            throw $missing('dna.brief.platform.model phải là chuỗi hoặc null');
        }

        if (! is_int($rider['height_cm'] ?? null) || ! is_string($rider['build'] ?? null) || trim($rider['build']) === '') {
            throw $missing('dna.brief.rider.height_cm hoặc build không có giá trị');
        }

        $features = [];

        foreach ((array) ($dna['features'] ?? []) as $index => $feature) {
            if (! is_string($feature['id'] ?? null) || ! is_string($feature['name'] ?? null) || ! is_string($feature['kind'] ?? null) || ! is_bool($feature['visible_at_rest'] ?? null) || isset($features[$feature['id']])) {
                throw $missing("dna.features[{$index}] thiếu id, name, kind hoặc visible_at_rest, hoặc trùng id");
            }

            $features[$feature['id']] = ['name' => $feature['name'], 'kind' => $feature['kind'], 'visible_at_rest' => $feature['visible_at_rest']];
        }

        $departures = array_column((array) ($dna['departures'] ?? []), 'id');

        if ($features === [] || $departures === [] || count($departures) !== count(array_unique($departures)) || array_filter($departures, 'is_string') !== $departures) {
            throw $missing('dna.features hoặc dna.departures rỗng hoặc trùng id');
        }

        $coverage = [];

        foreach ([
            'keep' => array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['feature'] ?? null) : $item, (array) ($dna['keep'] ?? [])),
            'must_avoid' => (array) ($dna['must_avoid'] ?? []),
            'identity_cue' => (array) ($dna['visual_identity']['identity_cues'] ?? []),
        ] as $group => $items) {
            foreach (array_values($items) as $index => $text) {
                if (is_string($text) && trim($text) !== '') {
                    $coverage[$group.':'.($index + 1)] = $text;
                }
            }
        }

        return ['platform' => $platform, 'rider' => $rider, 'features' => $features, 'departures' => array_values($departures), 'coverage' => $coverage];
    }

    /**
     * @param  array<string, mixed>  $sources  sources()
     * @return array<string, mixed> what the model is told of the assembly in its input: the protocol, the ids it writes for and the source key of every DNA item its coverage mapping must name
     */
    public static function input(array $sources): array
    {
        return [
            'protocol' => $sources['protocol'],
            'features' => array_keys($sources['features']),
            'departures' => $sources['departures'],
            'roles' => array_keys($sources['roles']),
            'stages' => array_keys($sources['stages']),
            'views' => array_keys($sources['views']),
            'coverage' => array_map(static fn (string $key, string $text): array => ['key' => $key, 'text' => $text], array_keys($sources['coverage']), array_values($sources['coverage'])),
        ];
    }

    /**
     * @param  string  $finalSchema  the pinned schema of the design record, as stored
     * @param  array<string, mixed>  $sources  sources()
     * @return array{id: string, content: string} the schema of what the model returns, derived from the pinned schema by taking out exactly the values the code fills: every other constraint is the pinned one, the ids are held to the source sets, and the coverage mapping is added
     */
    public static function generationSchema(string $finalSchema, array $sources): array
    {
        $schema = json_decode($finalSchema, false, 512, JSON_THROW_ON_ERROR);
        $defs = $schema->{'$defs'};
        $drop = static function (object $node, array $keys): void {
            foreach ($keys as $key) {
                unset($node->properties->{$key});
            }

            if (isset($node->required)) {
                $node->required = array_values(array_diff($node->required, $keys));
            }
        };
        $copy = static fn (object $node): object => json_decode((string) json_encode($node, self::JSON), false, 512, JSON_THROW_ON_ERROR);
        $schema->{'$id'} .= '/generation/'.self::PROTOCOL;
        $schema->title = 'Generation schema of '.self::PROTOCOL.': the part of the design record the model writes. '.$schema->title;
        $drop($schema, array_keys($sources['envelope']));
        $keys = array_keys($sources['coverage']);
        $schema->properties->{self::COVERAGE} = (object) [
            'description' => 'Assembly metadata, not part of the design record: one entry for every coverage key of the input, naming the identity rules of this answer that carry that DNA item.',
            'type' => 'array',
            'maxItems' => count($keys),
            'items' => $keys === [] ? false : (object) [
                'type' => 'object',
                'required' => ['source', 'rules'],
                'additionalProperties' => false,
                'properties' => (object) [
                    'source' => (object) ['enum' => $keys],
                    'rules' => (object) ['type' => 'array', 'minItems' => 1, 'uniqueItems' => true, 'items' => (object) ['$ref' => '#/$defs/rule_id']],
                ],
            ],
        ];
        $schema->required[] = self::COVERAGE;

        foreach ($schema->allOf as $branch) {
            $status = $branch->if->properties->status->const ?? null;
            $branch->then->properties->{self::COVERAGE} = (object) ($status === 'fail' ? ['maxItems' => 0] : ['minItems' => count($keys)]);
        }

        $drop($defs->motorcycle, array_keys($sources['motorcycle']));
        $drop($defs->motorcycle->properties->base, array_keys($sources['base']));
        $drop($defs->rider_interface, ['rider']);
        $drop($defs->feature, ['name', 'kind', 'visible_at_rest']);
        $defs->feature->properties->id = (object) ['enum' => array_keys($sources['features'])];
        $features = $defs->data->properties->features;
        unset($features->contains);
        $features->minItems = $features->maxItems = count($sources['features']);
        $departures = $defs->motorcycle->properties->departures;
        $departures->items->properties->departure = (object) ['enum' => $sources['departures']];
        $departures->minItems = $departures->maxItems = count($sources['departures']);
        $drop($defs->participant_role, ['name']);

        foreach ($defs->data->properties->participant_roles->prefixItems as $item) {
            if (isset($item->properties->name)) {
                unset($item->properties->name);
            }
        }

        $drop($defs->design_stage, ['kind']);
        $drop($defs->build_state, ['kind']);

        foreach ($defs->build_states->prefixItems as $item) {
            foreach ($item->allOf as $part) {
                if (isset($part->properties->kind)) {
                    unset($part->properties->kind);
                }
            }
        }

        $defs->view_fixed = $copy($defs->view);
        $drop($defs->view_fixed, ['camera']);
        $defs->view_detail = $copy($defs->view);
        $defs->view_detail->properties->camera = (object) [
            'type' => 'object',
            'required' => ['azimuth_deg', 'elevation_deg'],
            'additionalProperties' => false,
            'properties' => (object) ['azimuth_deg' => (object) ['type' => 'number'], 'elevation_deg' => (object) ['type' => 'number']],
        ];

        foreach ($defs->model_sheet->properties->views->prefixItems as $item) {
            $detail = false;

            foreach ($item->allOf as $part) {
                if (isset($part->properties->camera)) {
                    $detail = true;
                    unset($part->properties->camera);
                }
            }

            foreach ($item->allOf as $part) {
                if (($part->{'$ref'} ?? null) === '#/$defs/view') {
                    $part->{'$ref'} = $detail ? '#/$defs/view_detail' : '#/$defs/view_fixed';
                }
            }
        }

        unset($defs->view, $defs->camera);
        $defs->spec_fixed = $copy($defs->spec);
        $drop($defs->spec_fixed, ['unit']);

        foreach ($defs as $name => $def) {
            $unit = array_filter((array) ($def->allOf ?? []), static fn (mixed $part): bool => isset($part->properties->unit->const));

            if ($unit !== [] && $name !== 'spec_fixed') {
                $defs->{$name}->allOf = [(object) ['$ref' => '#/$defs/spec_fixed']];
            }
        }

        return ['id' => (string) $schema->{'$id'}, 'content' => (string) json_encode($schema, self::JSON)];
    }

    /**
     * @param  string  $template  the schema the phase links as api_output_template, as the contract pins it: the generation schema in the JSON Schema subset the API holds
     * @param  array<string, mixed>  $sources  sources()
     * @return string the schema a run sends in output_config.format: the template with the feature ids, the departure ids and the coverage keys held to the source sets of this run, as generationSchema() holds them
     *
     * @throws RuntimeException when the template has no place for those ids or the sources hold none of them: no model is called
     */
    public static function apiOutputSchema(string $template, array $sources): string
    {
        $schema = json_decode($template, false, 512, JSON_THROW_ON_ERROR);
        $features = array_keys((array) $sources['features']);
        $departures = array_values((array) $sources['departures']);
        $coverage = array_keys((array) $sources['coverage']);
        $feature = $schema->{'$defs'}->feature->properties ?? null;
        $departure = $schema->{'$defs'}->motorcycle->properties->departures->items->properties ?? null;
        $mapping = $schema->properties->{self::COVERAGE}->items->properties ?? null;

        if (! is_object($feature) || ! isset($feature->id) || ! is_object($departure) || ! isset($departure->departure) || ! is_object($mapping) || ! isset($mapping->source)) {
            throw new RuntimeException('Schema API của Phase 3 không có chỗ cho id feature, id departure hoặc khoá '.self::COVERAGE.' — không gọi model.');
        }

        if ($features === [] || $departures === [] || $coverage === []) {
            throw new RuntimeException('Không dựng được schema API của Phase 3: nguồn không có feature, departure hoặc khoá '.self::COVERAGE.' nào — không gọi model.');
        }

        $feature->id = (object) ['enum' => $features];
        $departure->departure = (object) ['enum' => $departures];
        $mapping->source = (object) ['enum' => $coverage];

        return (string) json_encode($schema, self::JSON);
    }

    /** Pin the decoder matching this schema version, including historical requests. */
    public static function apiConverter(string $label): string
    {
        return match ($label) {
            'moto/MotoDesignApiOutput@1.0.0' => self::API_CONVERTER,
            'moto/MotoDesignApiOutput@2.0.0' => self::API_COMPACT_CONVERTER,
            'moto/MotoDesignApiOutput@3.0.0' => self::API_ROWS_CONVERTER,
            default => throw new RuntimeException("Schema API Phase 3 {$label} chưa có converter — không gọi model."),
        };
    }

    /** Decode the fixed column protocol, then use the existing map and design assembly. */
    public static function fromApiCompact(string $raw): string
    {
        $parsed = JsonAnswer::parse($raw);
        $answer = $parsed[0];

        if ($parsed[1] !== null || ! is_object($answer) || ($answer->format ?? null) !== 'moto-design-compact-v1') {
            throw new StageAnswerRejected('Phản hồi API Phase 3 không phải object moto-design-compact-v1.');
        }

        $dir = base_path('resources/ai/moto/releases/moto-cinematic-3s-v11/');
        $compact = file_get_contents($dir.'MotoDesignApiOutput-2.0.0.schema.json');
        $descriptor = file_get_contents($dir.'MotoDesignApiOutput-1.0.0.schema.json');

        if ($compact === false || $descriptor === false) {
            throw new StageAnswerRejected('Thiếu schema cố định để giải mã API Phase 3.');
        }

        $errors = PhaseOneEvidence::schemaErrors($answer, [['json_schema_id' => 'https://superyacht.local/schemas/MotoDesignApiOutputCompact', 'content' => $compact, 'label' => 'MotoDesignApiOutput 2.0.0']]);

        if ($errors !== []) {
            throw new StageAnswerRejected('Phản hồi API Phase 3 sai compact schema: '.implode('; ', array_slice($errors, 0, self::SHOWN_ERRORS)).'.');
        }

        unset($answer->format);
        $schema = json_decode($descriptor, true, 512, JSON_THROW_ON_ERROR);
        $decoded = self::decodeCompact($answer, $schema, $schema['$defs'], '', '$');

        return self::fromApiEntries(json_encode($decoded, self::JSON));
    }

    /** A nullable wire cell is [] or [value]; never drop extra cells. */
    private static function compactValue(mixed $value, string $path): mixed
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 1) {
            throw new StageAnswerRejected("{$path}: giá trị nullable phải là [] hoặc [value].");
        }

        return $value === [] ? null : $value[0];
    }

    /**
     * The immutable 1.0.0 schema describes the destination names and types, not a new API schema.
     * COMPACT_COLUMNS fixes the wire order. Missing/unknown columns and duplicate specs fail.
     */
    private static function decodeCompact(mixed $value, array $node, array $defs, string $location, string $path): mixed
    {
        while (isset($node['$ref'])) {
            $location = substr($node['$ref'], 1);
            $node = $defs[substr($node['$ref'], strlen('#/$defs/'))];
        }

        if ($location === '/$defs/point') {
            if (! is_array($value) || ! in_array(count($value), [2, 3], true)) {
                throw new StageAnswerRejected("{$path}: điểm phải có [x,z] hoặc [x,z,y].");
            }

            return (object) (['x' => $value[0]] + (count($value) === 3 ? ['y' => $value[2]] : []) + ['z' => $value[1]]);
        }

        if (is_array($node['type'] ?? null) && in_array('null', $node['type'], true)) {
            return self::compactValue($value, $path);
        }

        if (isset($node['anyOf'])) {
            $branches = $node['anyOf'];
            $nullable = array_filter($branches, static fn (array $branch): bool => ($branch['type'] ?? null) === 'null');

            if ($nullable !== []) {
                $value = self::compactValue($value, $path);

                if ($value === null) {
                    return null;
                }

                $branch = array_values(array_filter($branches, static fn (array $branch): bool => ($branch['type'] ?? null) !== 'null'))[0];

                return self::decodeCompact($value, $branch, $defs, $location.'/anyOf/0', $path);
            }

            if ($location === '/properties/data') {
                $branch = is_object($value) && get_object_vars($value) === [] ? 1 : 0;
            } elseif (($branches[0]['$ref'] ?? null) === '#/$defs/design_stage') {
                $branch = in_array($value->id ?? null, self::DESIGN_STAGES, true) ? 0 : 1;
            } elseif (($branches[0]['$ref'] ?? null) === '#/$defs/view_fixed') {
                $branch = ($value->id ?? null) === 'MS8' ? 1 : 0;
            } else {
                throw new StageAnswerRejected("{$path}: nhánh compact không được hỗ trợ.");
            }

            return self::decodeCompact($value, $branches[$branch], $defs, $location.'/anyOf/'.$branch, $path);
        }

        if (($node['type'] ?? null) === 'array') {
            if (! is_array($value)) {
                throw new StageAnswerRejected("{$path}: phải là danh sách.");
            }

            return array_map(static fn (mixed $item, int $index): mixed => self::decodeCompact($item, $node['items'], $defs, $location.'/items', $path.'['.$index.']'), $value, array_keys($value));
        }

        if (($node['type'] ?? null) !== 'object') {
            return $value;
        }

        $layout = self::COMPACT_COLUMNS[$location] ?? [];
        $row = array_key_exists('row', $layout);

        if ((! $row && ! is_object($value)) || ($row && ! is_array($value))) {
            throw new StageAnswerRejected("{$path}: sai loại bản ghi compact.");
        }

        $input = $row ? [] : get_object_vars($value);
        $fields = [];

        foreach ($layout as $column => [$keys, $wrapped]) {
            $cells = $row ? $value : ($input[$column] ?? null);

            if (! is_array($cells) || count($cells) !== count($keys)) {
                throw new StageAnswerRejected("{$path}.{$column}: phải có đúng ".count($keys).' cột.');
            }

            foreach ($keys as $index => $key) {
                $fields[$key] = $wrapped ? self::compactValue($cells[$index], "{$path}.{$column}[{$index}]") : $cells[$index];
            }

            unset($input[$column]);
        }

        if ($location === '/$defs/motorcycle/properties/specs') {
            $specs = $input['numeric'] ?? null;

            if (! is_array($specs)) {
                throw new StageAnswerRejected("{$path}.numeric: thiếu danh sách thông số.");
            }

            unset($input['numeric']);

            foreach ($specs as $index => $spec) {
                $key = $spec->key ?? null;
                $ref = is_string($key) ? ($node['properties'][$key]['$ref'] ?? '') : '';

                if (! str_starts_with($ref, '#/$defs/spec_') || array_key_exists($key, $input)) {
                    throw new StageAnswerRejected("{$path}.numeric[{$index}]: thông số không hợp lệ hoặc trùng khoá.");
                }

                // value is still the wire []/[number]; the scalar decoder below restores null.
                $input[$key] = (object) ['value' => $spec->value, 'basis' => $spec->basis];
            }
        }

        $unknown = array_diff(array_keys($input), array_keys($node['properties'] ?? []));
        $missing = array_diff($node['required'] ?? [], array_keys($input), array_keys($fields));

        if ($unknown !== [] || $missing !== []) {
            throw new StageAnswerRejected("{$path}: trường thừa [".implode(', ', $unknown).'] hoặc thiếu ['.implode(', ', $missing).'].');
        }

        $object = new \stdClass;

        foreach ($node['properties'] ?? [] as $key => $child) {
            if (array_key_exists($key, $fields)) {
                $object->{$key} = $fields[$key];
            } elseif (array_key_exists($key, $input)) {
                $object->{$key} = self::decodeCompact($input[$key], $child, $defs, $location.'/properties/'.$key, $path.'.'.$key);
            }
        }

        return $object;
    }

    /**
     * @param  string  $raw  the answer of the model in MotoDesignApiOutput 3.0.0
     * @return string the answer in the generation schema, read back through fromApiCompact(): every cell of the rows is put in the column of the compact answer that holds it, nothing added, dropped or merged
     *
     * @throws StageAnswerRejected when the answer is not a rows answer, an object has other keys, a row has another number of cells or a cell another number of values than its column holds, a kind is unknown, a number or boolean cell does not read as one, or a row names a parent the answer does not have
     */
    public static function fromApiRows(string $raw): string
    {
        $parsed = JsonAnswer::parse($raw);
        $answer = $parsed[0];

        if ($parsed[1] !== null || ! is_object($answer) || ($answer->format ?? null) !== self::ROWS_FORMAT) {
            throw new StageAnswerRejected('Phản hồi API Phase 3 không phải object '.self::ROWS_FORMAT.'.');
        }

        $answer = self::objectWith($answer, ['format', 'status', 'data', 'flags', 'dna_coverage'], '$');
        $data = self::objectWith($answer->data, ['motorcycle', 'parts', 'features', 'build_states', 'rows'], 'data');
        $compactData = $answer->status === 'fail' ? self::failedRowsData($data) : self::compactRowsData($data);
        $compact = (object) [
            'format' => 'moto-design-compact-v1',
            'status' => $answer->status,
            'data' => $compactData,
            'flags' => $answer->flags,
            'dna_coverage' => $answer->dna_coverage,
        ];

        return self::fromApiCompact((string) json_encode($compact, self::JSON));
    }

    /**
     * @return object the data of a failed answer as the compact answer writes it: {}
     *
     * @throws StageAnswerRejected when a failed answer still writes a row or an item, which would be dropped
     */
    private static function failedRowsData(object $data): object
    {
        $motorcycle = self::objectWith($data->motorcycle, ['row', 'departures'], 'data.motorcycle');
        $written = [
            'data.motorcycle.row' => $motorcycle->row,
            'data.motorcycle.departures' => $motorcycle->departures,
            'data.parts' => $data->parts,
            'data.features' => $data->features,
            'data.build_states' => $data->build_states,
            'data.rows' => $data->rows,
        ];

        foreach ($written as $path => $value) {
            if ($value !== []) {
                throw new StageAnswerRejected("status fail: {$path} phải là [] — câu trả lời fail không có thiết kế.");
            }
        }

        return new \stdClass;
    }

    /**
     * @return object the data of the compact answer, every value in the column fromApiCompact() reads it from
     *
     * @throws StageAnswerRejected as fromApiRows() says
     */
    private static function compactRowsData(object $data): object
    {
        $rows = self::rowsByKind($data->rows, 'data', 'data.rows');
        $motorcycleNode = self::objectWith($data->motorcycle, ['row', 'departures'], 'data.motorcycle');
        $motorcycle = self::rowValues($motorcycleNode->row, self::SINGLE_ROW_COLUMNS['motorcycle'], 'data.motorcycle.row');
        $parts = self::listAt($data->parts, 'data.parts');
        $features = self::listAt($data->features, 'data.features');
        $stages = self::listAt($data->build_states, 'data.build_states');

        $systems = self::parentsById($rows['system'], 'id', static fn (array $system): object => (object) [
            'parts' => $system['parts'],
            'lines' => [],
            'texts' => [$system['id'], $system['kind'], $system['name'], $system['function'], $system['service_access']],
        ], 'data.rows system');

        foreach ($rows['line'] as $line) {
            self::parentNamed($systems, $line['system'], 'data.rows line')->lines[] = [$line['id'], $line['kind'], $line['function'], $line['from'], $line['to'], $line['routing'], $line['exposure']];
        }

        $limits = self::parentsById($rows['limit'], 'id', static fn (array $limit): object => (object) [
            'applies_to' => [$limit['applies_to_kind'], $limit['applies_to_id']],
            'conditions' => [],
            'requires' => $limit['requires'],
            'procedures' => $limit['procedures'],
            'governs' => $limit['governs'],
            'otherwise_configurations' => $limit['otherwise_configurations'],
            'static_display' => $limit['static_display'],
            'texts' => [$limit['id'], $limit['feature'], $limit['otherwise'], $limit['basis']],
        ], 'data.rows limit');

        foreach ($rows['condition'] as $condition) {
            self::parentNamed($limits, $condition['limit'], 'data.rows condition')->conditions[] = (object) [
                'value' => $condition['value'],
                'texts' => [$condition['quantity'], $condition['comparator']],
            ];
        }

        if (count($rows['display']) !== 1) {
            throw new StageAnswerRejected('data.rows: phải có đúng một hàng display, đang có '.count($rows['display']).'.');
        }

        $views = [];

        foreach ($rows['view'] as $view) {
            $compactView = (object) [
                'id' => $view['id'],
                'target' => $view['target'],
                'visible' => $view['visible'],
                'partial' => $view['partial'],
                'uncertain' => $view['uncertain'],
                'issues' => $view['issues'],
            ];

            if ($view['camera'] !== []) {
                $compactView->camera = $view['camera'];
            }

            $views[] = $compactView;
        }

        return (object) [
            'motorcycle' => (object) [
                'base' => (object) ['engine' => $motorcycle['base_engine']],
                'departures' => $motorcycleNode->departures,
                'signature_moments' => array_map(static fn (array $moment): object => (object) [
                    'hero' => $moment['hero'],
                    'parts' => $moment['parts'],
                    'configurations' => $moment['configurations'],
                    'limits' => $moment['limits'],
                    'texts' => [$moment['id'], $moment['description'], $moment['time_light']],
                ], $rows['moment']),
                'specs' => self::compactSpecs($rows['spec'], $rows['justification']),
                'profile_curve' => array_column($rows['profile'], 'values'),
                'palette' => array_map(static fn (array $color): array => [$color['id'], $color['role'], $color['name'], $color['hex'], $color['finish'], $color['applied_to']], $rows['color']),
                'materials' => array_map(static fn (array $material): array => [$material['element'], $material['material'], $material['finish']], $rows['material']),
                'markings' => array_map(static fn (array $marking): object => (object) [
                    'color_ids' => $marking['color_ids'],
                    'shown_in_model_sheet' => $marking['shown_in_model_sheet'],
                    'texts' => [$marking['part'], $marking['kind'], $marking['description'], $marking['technique'], $marking['placement'], $marking['coverage'], $marking['from_state']],
                ], $rows['marking']),
                'lighting_signature' => (object) ['text' => $motorcycle['lighting_text'], 'sources' => $motorcycle['lighting_sources']],
                'texts' => [$motorcycle['name'], $motorcycle['concept'], $motorcycle['symmetry'], $motorcycle['silhouette'], $motorcycle['engineering_notes']],
            ],
            'participant_roles' => array_map(static fn (array $role): array => [$role['id'], $role['description']], $rows['role']),
            'parts' => array_map(static fn (mixed $part, int $index): object => self::compactPart($part, "data.parts[{$index}]"), $parts, array_keys($parts)),
            'systems' => array_values($systems),
            'rider_interface' => self::compactRider($rows),
            'connections' => array_map(static fn (array $connection): object => (object) [
                'between' => $connection['between'],
                'point' => self::compactPoint($connection),
                'texts' => [$connection['id'], $connection['kind'], $connection['description']],
            ], $rows['connection']),
            'features' => array_map(static fn (mixed $feature, int $index): object => self::compactFeature($feature, "data.features[{$index}]"), $features, array_keys($features)),
            'operational_limits' => array_values($limits),
            'build_states' => array_map(static fn (mixed $stage, int $index): object => self::compactStage($stage, "data.build_states[{$index}]"), $stages, array_keys($stages)),
            'identity_rules' => array_map(static fn (array $rule): object => (object) [
                'scope' => $rule['scope'],
                'refs' => $rule['refs'],
                'texts' => [$rule['id'], $rule['kind'], $rule['description'], $rule['from_state']],
            ], $rows['rule']),
            'source_issues' => array_map(static fn (array $issue): object => (object) [
                'paths' => $issue['paths'],
                'blocking' => $issue['blocking'],
                'texts' => [$issue['id'], $issue['problem'], $issue['impact']],
            ], $rows['issue']),
            'model_sheet' => (object) [
                'display_configuration' => $rows['display'][0]['configurations'],
                'views' => $views,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $specs  the spec rows
     * @param  list<array<string, mixed>>  $justifications  the justification rows
     * @return object the specs of the compact answer: a tyre with its value cell and basis cell, every other spec a numeric row, the justifications as [key, text] rows
     *
     * @throws StageAnswerRejected when a tyre is written twice, or another spec has no single basis or a value that is not a number
     */
    private static function compactSpecs(array $specs, array $justifications): object
    {
        $compact = new \stdClass;
        $compact->numeric = [];

        foreach ($specs as $spec) {
            $key = $spec['key'];
            $path = "data.rows spec {$key}";

            if (in_array($key, self::TYRE_SPECS, true)) {
                if (property_exists($compact, $key)) {
                    throw new StageAnswerRejected("{$path}: viết hai lần.");
                }

                $compact->{$key} = [$spec['value'], $spec['basis']];

                continue;
            }

            if (count($spec['basis']) !== 1) {
                throw new StageAnswerRejected("{$path}: basis phải có đúng một giá trị.");
            }

            $compact->numeric[] = (object) [
                'key' => $key,
                'value' => array_map(static fn (string $text): int|float => self::numberOf($text, "{$path} value"), $spec['value']),
                'basis' => $spec['basis'][0],
            ];
        }

        $compact->justifications = array_map(static fn (array $justification): array => [$justification['key'], $justification['text']], $justifications);

        return $compact;
    }

    /**
     * @return object the part of the compact answer
     *
     * @throws StageAnswerRejected as fromApiRows() says
     */
    private static function compactPart(mixed $node, string $path): object
    {
        $node = self::objectWith($node, ['row', 'rows'], $path);
        $part = self::rowValues($node->row, self::SINGLE_ROW_COLUMNS['part'], "{$path}.row");
        $details = self::rowsByKind($node->rows, 'part', "{$path}.rows");

        return (object) [
            'present' => $part['present'],
            'extent' => $part['extent'] === [] ? [] : [$part['extent']],
            'faces' => array_map(static fn (array $face): array => [$face['facing'], $face['description']], $details['face']),
            'surfaces' => array_map(static fn (array $surface): array => [$surface['element'], $surface['color_id'], $surface['material'], $surface['finish']], $details['surface']),
            'relations' => array_map(static fn (array $relation): array => [$relation['type'], $relation['target'], $relation['note']], $details['relation']),
            'elements' => array_map(static fn (array $element): object => (object) [
                'count' => $element['count'],
                'texts' => [$element['element'], $element['arrangement'], $element['size']],
            ], $details['element']),
            'configurations' => array_map(static fn (array $configuration): object => (object) [
                'default' => $configuration['default'],
                'texts' => [$configuration['id'], $configuration['name'], $configuration['description']],
            ], $details['configuration']),
            'lighting' => array_map(static fn (array $light): array => [$light['id'], $light['source'], $light['position'], $light['serves'], $light['installed'], $light['operable']], $details['light']),
            'points' => array_map(static fn (array $point): object => (object) ['key' => $point['key'], 'value' => self::compactPoint($point)], $details['point']),
            'texts' => [$part['id'], $part['kind'], $part['name'], $part['origin'], $part['parent'], $part['description'], $part['from_state'], $part['until_state']],
        ];
    }

    /**
     * @return object the feature of the compact answer
     *
     * @throws StageAnswerRejected as fromApiRows() says
     */
    private static function compactFeature(mixed $node, string $path): object
    {
        $node = self::objectWith($node, ['id', 'row', 'rows'], $path);
        $feature = self::rowValues($node->row, self::SINGLE_ROW_COLUMNS['feature'], "{$path}.row");
        $details = self::rowsByKind($node->rows, 'feature', "{$path}.rows");

        return (object) [
            'id' => $node->id,
            'parts' => $feature['parts'],
            'modes' => array_map(static fn (array $mode): object => (object) [
                'configurations' => $mode['configurations'],
                'texts' => [$mode['id'], $mode['name'], $mode['effect']],
            ], $details['mode']),
            'use_sequence' => $feature['use_sequence'],
            'measures' => array_map(static fn (array $measure): object => (object) [
                'key' => $measure['key'],
                'value' => (object) ['value' => $measure['value'], 'texts' => [$measure['unit'], $measure['basis']]],
            ], $details['measure']),
            'risks' => $feature['risks'],
            'texts' => [$feature['purpose'], $feature['principle'], $feature['visible_expression'], $feature['effect'], $feature['from_state']],
        ];
    }

    /**
     * @return object the stage of the compact answer: a design stage with its model medium and scale when written, a physical stage with its checkpoints, each holding the work in progress and the exceptions its rows name it for
     *
     * @throws StageAnswerRejected when a design stage has checkpoint rows, a physical stage a model medium or scale, a checkpoint no id or the id of another, a row a checkpoint the stage does not have, or as fromApiRows() says
     */
    private static function compactStage(mixed $node, string $path): object
    {
        $node = self::objectWith($node, ['row', 'rows'], $path);
        $stage = self::rowValues($node->row, self::SINGLE_ROW_COLUMNS['stage'], "{$path}.row");
        $details = self::rowsByKind($node->rows, 'stage', "{$path}.rows");
        $compact = (object) [
            'id' => $stage['id'],
            'refs' => $stage['refs'],
            'participant_roles' => $stage['participant_roles'],
            'texts' => [$stage['text'], $stage['setting_brief'], $stage['outcome']],
        ];

        if (in_array($stage['id'], self::DESIGN_STAGES, true)) {
            if (array_sum(array_map('count', $details)) > 0) {
                throw new StageAnswerRejected("{$path}.rows: giai đoạn thiết kế {$stage['id']} không có checkpoint.");
            }

            foreach (['model_medium', 'scale_denominator'] as $key) {
                if ($stage[$key] !== []) {
                    $compact->{$key} = $stage[$key][0];
                }
            }

            return $compact;
        }

        if ($stage['model_medium'] !== [] || $stage['scale_denominator'] !== []) {
            throw new StageAnswerRejected("{$path}.row: model_medium và scale_denominator chỉ có ở giai đoạn thiết kế.");
        }

        $checkpoints = self::parentsById($details['checkpoint'], 'id', static fn (array $checkpoint): object => (object) [
            'surfaces' => (object) [
                'frame' => $checkpoint['frame'],
                'bodywork' => $checkpoint['bodywork'],
                'engine' => $checkpoint['engine'],
                'wheels' => $checkpoint['wheels'],
            ],
            'in_progress' => [],
            'exceptions' => [],
            'temporary' => $checkpoint['temporary'],
            'texts' => [$checkpoint['id'], $checkpoint['label'], $checkpoint['surface']],
        ], "{$path}.rows checkpoint");

        foreach ($details['in_progress'] as $work) {
            self::parentNamed($checkpoints, $work['checkpoint'], "{$path}.rows in_progress")->in_progress[] = [$work['part'], $work['description']];
        }

        foreach ($details['exception'] as $exception) {
            self::parentNamed($checkpoints, $exception['checkpoint'], "{$path}.rows exception")->exceptions[] = [$exception['part'], $exception['presence'], $exception['configuration'], $exception['description']];
        }

        $compact->checkpoints = array_values($checkpoints);

        return $compact;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $rows  the rows of data by kind
     * @return object the rider interface of the compact answer
     *
     * @throws StageAnswerRejected when there is not exactly one rider row, or not exactly one rider_point row for each rider point
     */
    private static function compactRider(array $rows): object
    {
        if (count($rows['rider']) !== 1) {
            throw new StageAnswerRejected('data.rows: phải có đúng một hàng rider, đang có '.count($rows['rider']).'.');
        }

        $rider = $rows['rider'][0];
        $points = [];

        foreach ($rows['rider_point'] as $point) {
            if (! in_array($point['key'], self::RIDER_POINTS, true) || isset($points[$point['key']])) {
                throw new StageAnswerRejected('data.rows rider_point: key '.json_encode($point['key'], JSON_UNESCAPED_UNICODE).' không thuộc '.implode(', ', self::RIDER_POINTS).' hoặc viết hai lần.');
            }

            $points[$point['key']] = self::compactPoint($point);
        }

        $missing = array_diff(self::RIDER_POINTS, array_keys($points));

        if ($missing !== []) {
            throw new StageAnswerRejected('data.rows: thiếu rider_point '.implode(', ', $missing).'.');
        }

        return (object) [
            'seat_point' => $points['seat'],
            'grip_points' => (object) ['left' => $points['grip_left'], 'right' => $points['grip_right']],
            'peg_points' => (object) ['left' => $points['peg_left'], 'right' => $points['peg_right']],
            'contact_points' => array_map(static fn (array $contact): array => [$contact['part'], $contact['contact'], $contact['description']], $rows['contact']),
            'passenger' => (object) ['allowed' => $rider['passenger_allowed'], 'parts' => $rider['passenger_parts']],
            'clearances' => (object) [
                'lean_angle_left' => (object) ['value' => $rider['lean_angle_left'], 'basis' => $rider['lean_angle_left_basis']],
                'lean_angle_right' => (object) ['value' => $rider['lean_angle_right'], 'basis' => $rider['lean_angle_right_basis']],
                'steering_lock' => (object) ['value' => $rider['steering_lock'], 'basis' => $rider['steering_lock_basis']],
                'heat' => $rider['heat'],
            ],
            'texts' => [$rider['riding_position'], $rider['controls_use']],
        ];
    }

    /**
     * @param  array<string, mixed>  $row  a row with the columns x, y and z, y [] when the point has none
     * @return list<int|float> the point as the compact answer writes it: [x, z] or [x, z, y]
     */
    private static function compactPoint(array $row): array
    {
        return [$row['x'], $row['z'], ...$row['y']];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the rows of one kind of parent
     * @param  string  $column  the column that holds the id, a text or a cell of one value
     * @param  callable(array<string, mixed>): object  $compact  how one row is written in the compact answer
     * @return array<string, object> the parents of the compact answer by id, in the order of their rows
     *
     * @throws StageAnswerRejected when a row has no id or the id of a row before it
     */
    private static function parentsById(array $rows, string $column, callable $compact, string $path): array
    {
        $parents = [];

        foreach ($rows as $row) {
            $id = is_array($row[$column]) ? ($row[$column][0] ?? null) : $row[$column];

            if ($id === null || isset($parents[$id])) {
                throw new StageAnswerRejected("{$path}: thiếu id hoặc trùng id ".json_encode($id, JSON_UNESCAPED_UNICODE).'.');
            }

            $parents[$id] = $compact($row);
        }

        return $parents;
    }

    /**
     * @param  array<string, object>  $parents  the parents of the compact answer by id
     * @return object the parent of that id, which the row is added to
     *
     * @throws StageAnswerRejected when the answer has no parent of that id
     */
    private static function parentNamed(array $parents, string $id, string $path): object
    {
        return $parents[$id] ?? throw new StageAnswerRejected("{$path}: nêu ".json_encode($id, JSON_UNESCAPED_UNICODE).' mà không có hàng nào mang id đó.');
    }

    /**
     * @param  string  $holder  data, part, feature or stage: whose list of rows it is
     * @param  array<string, array<string, array<string, string>>>  $table  the columns of every kind of row by holder: ROW_KIND_COLUMNS or ROW_KIND_COLUMNS_V4
     * @return array<string, list<array<string, mixed>>> the rows of every kind the holder has, read by their columns, in the order they were written; [] for a kind without rows
     *
     * @throws StageAnswerRejected when the value is not a list of rows, or a row does not start with the cell of one kind the holder has, or its cells do not fit the columns of its kind
     */
    private static function rowsByKind(mixed $rows, string $holder, string $path, array $table = self::ROW_KIND_COLUMNS): array
    {
        $kinds = $table[$holder];
        $found = array_fill_keys(array_keys($kinds), []);

        foreach (self::listAt($rows, $path) as $index => $row) {
            $first = is_array($row) && array_is_list($row) ? ($row[0] ?? null) : null;
            $kind = is_array($first) && count($first) === 1 && is_string($first[0] ?? null) ? $first[0] : null;

            if ($kind === null || ! isset($kinds[$kind])) {
                throw new StageAnswerRejected("{$path}[{$index}]: ô đầu phải là [kind], kind là một trong ".implode(', ', array_keys($kinds)).'.');
            }

            $found[$kind][] = self::rowValues(array_slice($row, 1), $kinds[$kind], "{$path}[{$index}] {$kind}");
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $columns  the name of every column of the row, in order, with how its cell is read
     * @return array<string, mixed> the value of every column, read as its column says
     *
     * @throws StageAnswerRejected when the row is not a list with one cell per column, or a cell does not read as its column says
     */
    private static function rowValues(mixed $row, array $columns, string $path): array
    {
        if (! is_array($row) || ! array_is_list($row) || count($row) !== count($columns)) {
            throw new StageAnswerRejected("{$path}: phải là một hàng có đúng ".count($columns).' ô ('.implode(', ', array_keys($columns)).').');
        }

        $values = [];

        foreach (array_keys($columns) as $index => $column) {
            $values[$column] = self::cellValue($row[$index], $columns[$column], "{$path} {$column}");
        }

        return $values;
    }

    /**
     * @param  string  $type  how the cell is read, as SINGLE_ROW_COLUMNS lists the types
     * @return mixed the value of the cell
     *
     * @throws StageAnswerRejected when the cell is not a list of strings, holds another number of values than its type allows, or a value does not read as a number, an integer or a boolean where the type asks for one
     */
    private static function cellValue(mixed $cell, string $type, string $path): mixed
    {
        if (! is_array($cell) || ! array_is_list($cell) || array_filter($cell, 'is_string') !== $cell) {
            throw new StageAnswerRejected("{$path}: ô phải là danh sách chuỗi.");
        }

        $single = in_array($type, ['text', 'number', 'integer', 'boolean'], true);
        $optional = in_array($type, ['cell', 'nullable', 'number_cell', 'integer_cell'], true);

        if ($single && count($cell) !== 1) {
            throw new StageAnswerRejected("{$path}: ô phải có đúng một giá trị, đang có ".count($cell).'.');
        }

        if ($optional && count($cell) > 1) {
            throw new StageAnswerRejected("{$path}: ô phải là [] hoặc một giá trị, đang có ".count($cell).'.');
        }

        return match ($type) {
            'text' => $cell[0],
            'cell', 'list' => $cell,
            'nullable' => $cell[0] ?? null,
            'number' => self::numberOf($cell[0], $path),
            'number_cell', 'numbers' => array_map(static fn (string $text): int|float => self::numberOf($text, $path), $cell),
            'integer' => self::integerOf($cell[0], $path),
            'integer_cell' => array_map(static fn (string $text): int => self::integerOf($text, $path), $cell),
            'boolean' => self::booleanOf($cell[0], $path),
        };
    }

    /**
     * @return int|float the number the text writes: an integer when it has no fraction or exponent, a float otherwise
     *
     * @throws StageAnswerRejected when the text is not written as a JSON number, or writes one PHP cannot hold as written: an integer beyond the integer range, a float beyond the float range, or a value other than zero that a float rounds to zero
     */
    private static function numberOf(string $text, string $path): int|float
    {
        if (preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $text) !== 1) {
            throw new StageAnswerRejected("{$path}: ".json_encode($text, JSON_UNESCAPED_UNICODE).' không phải một số.');
        }

        $unrepresentable = new StageAnswerRejected("{$path}: ".json_encode($text, JSON_UNESCAPED_UNICODE).' vượt quá số PHP giữ được đúng như đã viết.');

        if (preg_match('/^-?[0-9]+$/', $text) === 1) {
            $integer = filter_var($text, FILTER_VALIDATE_INT);

            return $integer !== false ? $integer : throw $unrepresentable;
        }

        $number = (float) $text;
        $mantissa = preg_split('/[eE]/', $text)[0];

        if (! is_finite($number) || ($number === 0.0 && preg_match('/[1-9]/', $mantissa) === 1)) {
            throw $unrepresentable;
        }

        return $number;
    }

    /**
     * @return int the integer the text writes
     *
     * @throws StageAnswerRejected when the text is not written as an integer
     */
    private static function integerOf(string $text, string $path): int
    {
        $integer = preg_match('/^-?(0|[1-9][0-9]*)$/', $text) === 1 ? filter_var($text, FILTER_VALIDATE_INT) : false;

        return $integer !== false ? $integer : throw new StageAnswerRejected("{$path}: ".json_encode($text, JSON_UNESCAPED_UNICODE).' không phải một số nguyên.');
    }

    /**
     * @return bool the boolean the text writes
     *
     * @throws StageAnswerRejected when the text is neither "true" nor "false"
     */
    private static function booleanOf(string $text, string $path): bool
    {
        return match ($text) {
            'true' => true,
            'false' => false,
            default => throw new StageAnswerRejected("{$path}: ".json_encode($text, JSON_UNESCAPED_UNICODE).' phải là "true" hoặc "false".'),
        };
    }

    /**
     * @param  list<string>  $keys  every key the object holds, and no other
     * @return object the value
     *
     * @throws StageAnswerRejected when the value is not an object with exactly these keys
     */
    private static function objectWith(mixed $value, array $keys, string $path): object
    {
        $found = is_object($value) ? array_keys(get_object_vars($value)) : null;

        if ($found === null || array_diff($keys, $found) !== [] || array_diff($found, $keys) !== []) {
            throw new StageAnswerRejected("{$path}: phải là object có đúng các khoá ".implode(', ', $keys).'.');
        }

        return $value;
    }

    /**
     * @return list<mixed> the value
     *
     * @throws StageAnswerRejected when the value is not a list
     */
    private static function listAt(mixed $value, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new StageAnswerRejected("{$path}: phải là danh sách.");
        }

        return $value;
    }

    /** Restore the three map-entry lists of API 1.0.0; reject duplicates without merging. */
    public static function fromApiEntries(string $raw): string
    {
        $parsed = JsonAnswer::parse($raw);
        $answer = $parsed[0];

        if ($parsed[1] !== null || ! is_object($answer)) {
            throw new StageAnswerRejected('Không đổi được phản hồi API về dạng generation schema: phản hồi của model không phải một object JSON đọc được'.($parsed[1] === null ? '' : " ({$parsed[1]})").'.');
        }

        $problems = [];
        $data = $answer->data ?? null;

        if (is_object($data)) {
            foreach (is_array($data->parts ?? null) ? $data->parts : [] as $index => $part) {
                if (is_object($part) && property_exists($part, 'points')) {
                    $part->points = self::entriesToObject($problems, "data.parts[{$index}].points", $part->points);
                }
            }

            foreach (is_array($data->features ?? null) ? $data->features : [] as $index => $feature) {
                if (is_object($feature) && property_exists($feature, 'measures')) {
                    $feature->measures = self::entriesToObject($problems, "data.features[{$index}].measures", $feature->measures);
                }
            }

            $specs = $data->motorcycle->specs ?? null;

            if (is_object($specs) && property_exists($specs, 'justifications')) {
                $specs->justifications = self::entriesToObject($problems, 'data.motorcycle.specs.justifications', $specs->justifications);
            }
        }

        if ($problems !== []) {
            throw new StageAnswerRejected('Không đổi được phản hồi API về dạng generation schema: '.implode('; ', $problems).'.');
        }

        return (string) json_encode($answer, self::JSON);
    }

    /**
     * @param  list<string>  $problems  receives why the value is not a list of {key, value} entries with distinct keys
     * @return object the object of the entries, a key for each; empty for an empty list
     */
    private static function entriesToObject(array &$problems, string $path, mixed $entries): object
    {
        $object = new \stdClass;

        if (! is_array($entries)) {
            $problems[] = "{$path} phải là danh sách entry {key, value}";

            return $object;
        }

        foreach ($entries as $index => $entry) {
            $key = is_object($entry) ? ($entry->key ?? null) : null;

            if (! is_object($entry) || ! is_string($key) || $key === '' || str_starts_with($key, "\0") || ! property_exists($entry, 'value') || count(get_object_vars($entry)) !== 2) {
                $problems[] = "{$path}[{$index}] phải là một entry {key, value} có key";

                continue;
            }

            if (property_exists($object, $key)) {
                $problems[] = "{$path} có key {$key} hai lần";

                continue;
            }

            $object->{$key} = $entry->value;
        }

        return $object;
    }

    /**
     * @param  string  $raw  the answer of the model
     * @param  array{sources: array<string, mixed>, schema: string, schema_id: string, schema_sha256: string, label: string}  $assembly  what the run pinned for its assembly
     * @return array{0: string, 1: array<string, mixed>} the design record as one JSON text, joined once from the answer and the pinned values, and what the assembly pinned: the protocol, the hashes of the generation schema and of the sources, the coverage mapping and the hash of the record
     *
     * @throws StageAnswerRejected when no record is made: the answer is not a JSON object, it breaks its generation schema in any way — a value of the wrong type, a field the code owns, an item out of its place — or its features, departures, roles, stages, views or coverage are not exactly the source sets. Nothing of the answer is dropped, filtered or overwritten to make it fit
     */
    public static function assemble(string $raw, array $assembly): array
    {
        $sources = $assembly['sources'];
        $parsed = JsonAnswer::parse($raw);
        $answer = $parsed[0];

        if ($parsed[1] !== null || ! is_object($answer)) {
            throw new StageAnswerRejected('Không ghép được bản thiết kế: phản hồi của model không phải một object JSON đọc được'.($parsed[1] === null ? '' : " ({$parsed[1]})").'.');
        }

        try {
            $generation = PhaseOneEvidence::schemaErrors($answer, [['json_schema_id' => $assembly['schema_id'], 'content' => $assembly['schema'], 'label' => $assembly['label']]]);
        } catch (\Throwable $e) {
            throw new StageAnswerRejected('Không ghép được bản thiết kế: không kiểm được phản hồi của model theo generation schema ('.$e->getMessage().').', 0, $e);
        }

        $problems = [];
        $status = $answer->status ?? null;
        $data = $answer->data ?? null;

        if (! in_array($status, ['ok', 'partial', 'fail'], true)) {
            $problems[] = 'status phải là ok, partial hoặc fail';
        }

        if (! is_array($answer->flags ?? null)) {
            $problems[] = 'flags phải là một mảng';
        }

        if (! is_object($data)) {
            $problems[] = 'data phải là một object';
        }

        $coverage = [];
        $motorcycle = $interface = null;
        $features = $departures = $roles = $stages = $views = [];

        if ($problems === [] && $status !== 'fail') {
            $motorcycle = $data->motorcycle ?? null;
            $interface = $data->rider_interface ?? null;

            foreach (['data.motorcycle' => $motorcycle, 'data.motorcycle.base' => $motorcycle->base ?? null, 'data.rider_interface' => $interface, 'data.model_sheet' => $data->model_sheet ?? null] as $path => $node) {
                if (! is_object($node)) {
                    $problems[] = "{$path} phải là một object";
                }
            }

            $features = self::matched($problems, 'data.features', $data->features ?? null, 'id', array_keys($sources['features']));
            $departures = self::matched($problems, 'data.motorcycle.departures', $motorcycle->departures ?? null, 'departure', $sources['departures']);
            $roles = self::matched($problems, 'data.participant_roles', $data->participant_roles ?? null, 'id', array_keys($sources['roles']));
            $stages = self::matched($problems, 'data.build_states', $data->build_states ?? null, 'id', array_keys($sources['stages']));
            $views = self::matched($problems, 'data.model_sheet.views', $data->model_sheet->views ?? null, 'id', array_keys($sources['views']));

            foreach ($sources['detail_views'] as $id) {
                $camera = $views[$id]->camera ?? null;

                if (isset($views[$id]) && ! (is_object($camera) && self::number($camera->azimuth_deg ?? null) && self::number($camera->elevation_deg ?? null))) {
                    $problems[] = "data.model_sheet.views {$id}: camera phải có azimuth_deg và elevation_deg là số";
                }
            }

            $coverage = self::coverage($problems, $answer->{self::COVERAGE} ?? null, array_keys($sources['coverage']), $data->identity_rules ?? null);
        }

        if ($generation !== []) {
            $problems[] = 'phản hồi sai generation schema ('.count($generation).' lỗi): '.implode('; ', array_slice($generation, 0, self::SHOWN_ERRORS)).(count($generation) > self::SHOWN_ERRORS ? '; …' : '');
        }

        if ($problems !== []) {
            throw new StageAnswerRejected('Không ghép được bản thiết kế từ phản hồi của model: '.implode('; ', $problems).'.');
        }

        if ($status !== 'fail') {
            $order = $sources['order'];

            foreach ($sources['base'] as $key => $value) {
                $motorcycle->base->{$key} = $value;
            }

            $motorcycle->base = self::ordered($motorcycle->base, $order['base']);
            $motorcycle->fictional_status = $sources['motorcycle']['fictional_status'];
            $motorcycle->coordinate_system = (object) $sources['motorcycle']['coordinate_system'];
            $motorcycle->departures = array_map(static fn (string $id): object => $departures[$id], $sources['departures']);
            $interface->rider = (object) $sources['rider'];
            $data->motorcycle = self::ordered($motorcycle, $order['motorcycle']);
            $data->rider_interface = self::ordered($interface, $order['rider_interface']);
            $data->features = [];

            foreach ($sources['features'] as $id => $fixed) {
                foreach ($fixed as $key => $value) {
                    $features[$id]->{$key} = $value;
                }

                $data->features[] = self::ordered($features[$id], $order['feature']);
            }

            $data->participant_roles = [];

            foreach ($sources['roles'] as $id => $name) {
                $roles[$id]->name = $name;
                $data->participant_roles[] = self::ordered($roles[$id], $order['role']);
            }

            $data->build_states = [];

            foreach ($sources['stages'] as $id => $kind) {
                $stages[$id]->kind = $kind;
                $data->build_states[] = self::ordered($stages[$id], property_exists($stages[$id], 'checkpoints') ? $order['build_state'] : $order['design_stage']);
            }

            $data->model_sheet->views = [];

            foreach ($sources['views'] as $id => $pinned) {
                $camera = $pinned;

                if (in_array($id, $sources['detail_views'], true)) {
                    $camera = ['azimuth_deg' => $views[$id]->camera->azimuth_deg, 'elevation_deg' => $views[$id]->camera->elevation_deg] + $pinned;
                }

                $views[$id]->camera = self::ordered((object) $camera, $order['camera']);
                $data->model_sheet->views[] = self::ordered($views[$id], $order['view']);
            }

            foreach ($sources['units'] as $path => $unit) {
                $node = $data;

                foreach (explode('.', $path) as $key) {
                    $node = is_object($node) ? ($node->{$key} ?? null) : null;
                }

                if (is_object($node)) {
                    $node->unit = $unit;
                    self::reorder($data, explode('.', $path), self::ordered($node, $order['spec']));
                }
            }
        }

        unset($answer->{self::COVERAGE});

        foreach ($sources['envelope'] as $key => $value) {
            $answer->{$key} = $value;
        }

        $record = (string) json_encode(self::ordered($answer, $sources['order']['top']), self::JSON);

        return [$record, [
            'protocol' => $sources['protocol'],
            'generation_schema_sha256' => $assembly['schema_sha256'],
            'sources_sha256' => $assembly['sources_sha256'],
            'coverage' => $coverage,
            'record_sha256' => hash('sha256', $record),
        ]];
    }

    /**
     * @param  array<string, mixed>  $defs  the definitions of the pinned schema
     * @param  array<string, mixed>  $node  an object schema reached from the design data
     * @param  list<string>  $path
     * @return array<string, string> the unit the pinned schema fixes for a measure, by the dotted path of that measure under data, through plain object properties only
     */
    private static function unitPaths(array $defs, array $node, array $path): array
    {
        $units = [];
        $guard = 0;

        while (is_string($node['$ref'] ?? null) && $guard++ < 8) {
            $name = substr($node['$ref'], strlen('#/$defs/'));

            foreach ((array) ($defs[$name]['allOf'] ?? []) as $part) {
                if (is_array($part['properties']['unit'] ?? null) && array_key_exists('const', $part['properties']['unit'])) {
                    return [implode('.', $path) => (string) $part['properties']['unit']['const']];
                }
            }

            $node = (array) ($defs[$name] ?? []);
        }

        if (count($path) > 6) {
            return [];
        }

        foreach ((array) ($node['properties'] ?? []) as $key => $child) {
            if (is_array($child)) {
                $units += self::unitPaths($defs, $child, [...$path, (string) $key]);
            }
        }

        return $units;
    }

    /**
     * @param  list<string>  $problems  receives why the list is not exactly the source set: not a list of objects, an id missing, unknown or written twice
     * @param  list<string>  $wanted  the source ids
     * @return array<string, object> the items by their matching id
     */
    private static function matched(array &$problems, string $path, mixed $items, string $key, array $wanted): array
    {
        if (! is_array($items)) {
            $problems[] = "{$path} phải là một mảng";

            return [];
        }

        $found = [];
        $twice = [];

        foreach ($items as $index => $item) {
            $id = is_object($item) ? ($item->{$key} ?? null) : null;

            if (! is_string($id)) {
                $problems[] = "{$path}[{$index}] thiếu {$key}";

                continue;
            }

            if (isset($found[$id])) {
                $twice[] = $id;
            }

            $found[$id] = $item;
        }

        foreach (['thiếu' => array_diff($wanted, array_keys($found)), 'có id lạ' => array_diff(array_keys($found), $wanted), 'trùng' => array_unique($twice)] as $what => $ids) {
            if ($ids !== []) {
                $problems[] = "{$path} {$what} ".implode(', ', $ids);
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $problems  receives why the mapping is not complete: not a list, a source key missing, unknown or written twice, or a rule that the answer does not declare
     * @param  list<string>  $keys  the coverage keys of the sources
     * @return array<string, list<string>> the identity rules named for each source key
     */
    private static function coverage(array &$problems, mixed $mapping, array $keys, mixed $rules): array
    {
        $declared = [];

        foreach (is_array($rules) ? $rules : [] as $rule) {
            if (is_object($rule) && is_string($rule->id ?? null)) {
                $declared[$rule->id] = true;
            }
        }

        $found = self::matched($problems, self::COVERAGE, $mapping, 'source', $keys);
        $coverage = [];

        foreach ($found as $source => $entry) {
            $named = is_array($entry->rules ?? null) ? array_values($entry->rules) : [];

            if ($named === [] || array_filter($named, 'is_string') !== $named) {
                $problems[] = self::COVERAGE." {$source}: rules phải là danh sách id identity rule, ít nhất một";

                continue;
            }

            $unknown = array_values(array_filter($named, static fn (string $id): bool => ! isset($declared[$id])));

            if ($unknown !== []) {
                $problems[] = self::COVERAGE." {$source} nêu identity rule không có trong câu trả lời: ".implode(', ', $unknown);
            }

            $coverage[$source] = $named;
        }

        return $coverage;
    }

    /** @param list<string> $order */
    private static function ordered(object $node, array $order): object
    {
        $sorted = new \stdClass;

        foreach ($order as $key) {
            if (property_exists($node, $key)) {
                $sorted->{$key} = $node->{$key};
            }
        }

        foreach (get_object_vars($node) as $key => $value) {
            if (! property_exists($sorted, (string) $key)) {
                $sorted->{$key} = $value;
            }
        }

        return $sorted;
    }

    /** @param list<string> $path */
    private static function reorder(object $data, array $path, object $value): void
    {
        $last = array_pop($path);
        $node = $data;

        foreach ($path as $key) {
            $node = $node->{$key};
        }

        $node->{$last} = $value;
    }

    private static function number(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    /**
     * @param  array<string, mixed>  $dna  the DNA the design is built from
     * @param  array<string, mixed>  $modelSheet  the pinned model-sheet presentation with its cameras
     * @return array<string, mixed> every value of a moto-design-v4 design the model does not write: the envelope, the base, the fixed motorcycle values, the rider, the name, kind and visibility at rest of each feature, the departure ids, the three roles, the pinned cameras, the units and the coverage keys; a run pins it in its input under SOURCES_V4
     *
     * @throws RuntimeException naming the source value that is missing, so no model is called
     */
    public static function sourcesV4(string $projectId, string $promptVersion, array $dna, array $modelSheet): array
    {
        ['platform' => $platform, 'rider' => $rider, 'features' => $features, 'departures' => $departures, 'coverage' => $coverage] = self::fromDna($dna);
        $views = [];

        foreach (self::VIEWS_V4 as $id) {
            $camera = $modelSheet['cameras'][$id] ?? null;

            if (! is_array($camera)) {
                throw new RuntimeException("Không dựng được nguồn thiết kế: cấu hình model sheet đã ghim không có camera {$id} — không gọi model.");
            }

            $views[$id] = array_intersect_key($camera, array_flip(self::CAMERA_KEYS_V4));
        }

        return [
            'envelope' => ['format' => MotoContract::DESIGN_FORMAT_V4, 'phase' => '3', 'prompt_version' => $promptVersion, 'project_id' => $projectId],
            'base' => ['make' => self::MAKE_V4, 'family' => $platform['family'], 'model' => $platform['model'], 'era' => $platform['era'], 'engine_family' => $platform['engine_family']],
            'motorcycle' => ['fictional_status' => self::FICTIONAL_STATUS_V4, 'coordinate_system' => self::COORDINATE_SYSTEM_V4],
            'rider' => ['height_cm' => $rider['height_cm'], 'build' => $rider['build']],
            'features' => $features,
            'departures' => $departures,
            'roles' => self::ROLES_V4,
            'views' => $views,
            'detail_views' => self::DETAIL_VIEWS_V4,
            'units' => ['specs' => self::SPEC_UNITS_V4, 'clearances' => array_fill_keys(self::CLEARANCES_V4, 'deg')],
            'coverage' => $coverage,
        ];
    }

    /**
     * @param  array<string, mixed>  $sources  sourcesV4()
     * @return array<string, mixed> what the model is told of the values it writes for: the feature and departure ids, the three roles, the views and the source key of every DNA item its coverage must name
     */
    public static function inputV4(array $sources): array
    {
        return [
            'features' => array_keys($sources['features']),
            'departures' => $sources['departures'],
            'roles' => array_map(static fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($sources['roles']), array_values($sources['roles'])),
            'views' => array_keys($sources['views']),
            'coverage' => array_map(static fn (string $key, string $text): array => ['key' => $key, 'text' => $text], array_keys($sources['coverage']), array_values($sources['coverage'])),
        ];
    }

    /**
     * @param  string  $label  the label of the schema a run sent the API and checks its answer with, such as moto/MotoDesign@4.1.0
     * @return string the version of MotoDesign the answer of that run is written in: SCHEMA_ROWS or SCHEMA_NAMED
     *
     * @throws RuntimeException when the label names another schema or version: the answer is not read
     */
    public static function schemaVersionV4(string $label): string
    {
        $version = preg_match('#^moto/MotoDesign@([0-9]+\.[0-9]+\.[0-9]+)$#', $label, $match) === 1 ? $match[1] : null;

        if (! in_array($version, [self::SCHEMA_ROWS, self::SCHEMA_NAMED], true)) {
            throw new RuntimeException('Schema '.self::shown($label).' của lượt không phải MotoDesign '.self::SCHEMA_ROWS.' hay '.self::SCHEMA_NAMED.' — không đọc được bản '.MotoContract::DESIGN_FORMAT_V4.'.');
        }

        return $version;
    }

    /**
     * @param  string  $raw  a moto-design-v4 answer as it is stored
     * @param  array<string, mixed>  $sources  the sourcesV4() the run that wrote it pinned
     * @param  string  $schemaVersion  the version of MotoDesign the run pinned (schemaVersionV4()): SCHEMA_ROWS reads the motorcycle and the limits from rows, SCHEMA_NAMED from objects with named fields
     * @return array<string, mixed> the design the answer writes, every value in its field and the fixed values filled from those sources: format, phase, prompt_version, project_id, status, data, flags and dna_coverage (source key => identity rule ids); data is [] for a failed answer. Nothing is added that the answer or the sources do not hold
     *
     * @throws StageAnswerRejected when the answer cannot be read: it is not a moto-design-v4 object, an object has other keys, a field is not of its type, a row has another number of cells or a cell another number of values than its column holds, a kind is unknown or not of that version, a number or boolean cell does not read as one, a row names a parent the answer does not have, a value written once per key is written twice, or the features, departures, roles, views or coverage keys are not the sets of the sources
     * @throws RuntimeException when the version is neither SCHEMA_ROWS nor SCHEMA_NAMED
     */
    public static function decodeV4(string $raw, array $sources, string $schemaVersion): array
    {
        $named = self::namedV4($schemaVersion);
        $parsed = JsonAnswer::parse($raw);
        $answer = $parsed[0];

        if ($parsed[1] !== null || ! is_object($answer) || ($answer->format ?? null) !== MotoContract::DESIGN_FORMAT_V4) {
            throw new StageAnswerRejected('Phản hồi Phase 3 không phải object '.MotoContract::DESIGN_FORMAT_V4.'.');
        }

        $answer = self::objectWith($answer, ['format', 'status', 'data', 'flags', 'dna_coverage'], '$');
        $data = self::objectWith($answer->data, $named ? ['motorcycle', 'parts', 'features', 'limits', 'rows'] : ['motorcycle', 'parts', 'features', 'rows'], 'data');
        $motorcycleNode = self::objectWith($data->motorcycle, $named ? [...self::MOTORCYCLE_TEXTS_NAMED, 'lighting_sources', 'departures'] : ['row', 'departures'], 'data.motorcycle');

        if (! in_array($answer->status, ['ok', 'partial', 'fail'], true)) {
            throw new StageAnswerRejected('status: '.self::shown($answer->status).' — phải là ok, partial hoặc fail.');
        }

        $flags = self::stringsAt($answer->flags, 'flags');
        $decoded = $sources['envelope'] + ['status' => $answer->status];

        if ($answer->status === 'fail') {
            $empty = $named
                ? ['data.motorcycle.lighting_sources' => $motorcycleNode->lighting_sources, 'data.limits' => $data->limits]
                : ['data.motorcycle.row' => $motorcycleNode->row];

            foreach ($empty + ['data.motorcycle.departures' => $motorcycleNode->departures, 'data.parts' => $data->parts, 'data.features' => $data->features, 'data.rows' => $data->rows, 'dna_coverage' => $answer->dna_coverage] as $path => $value) {
                if ($value !== []) {
                    throw new StageAnswerRejected("status fail: {$path} phải là [] — câu trả lời fail không có thiết kế.");
                }
            }

            foreach ($named ? self::MOTORCYCLE_TEXTS_NAMED : [] as $key) {
                if ($motorcycleNode->{$key} !== '') {
                    throw new StageAnswerRejected("status fail: data.motorcycle.{$key} phải là chuỗi rỗng — câu trả lời fail không có thiết kế.");
                }
            }

            return $decoded + ['data' => [], 'flags' => $flags, 'dna_coverage' => []];
        }

        $motorcycle = $named
            ? self::motorcycleNamed($motorcycleNode)
            : self::rowValues($motorcycleNode->row, self::SINGLE_ROW_COLUMNS_V4['motorcycle'], 'data.motorcycle.row');
        $rows = self::rowsByKind($data->rows, 'data', 'data.rows', self::rowKindsV4($schemaVersion));
        [$limitRows, $conditionRows, $limitsPath] = $named
            ? [...self::limitsNamed($data->limits), 'data.limits']
            : [$rows['limit'], $rows['condition'], 'data.rows limit'];
        $problems = [];
        $features = self::matched($problems, 'data.features', self::listAt($data->features, 'data.features'), 'id', array_keys($sources['features']));
        $departures = self::matched($problems, 'data.motorcycle.departures', self::listAt($motorcycleNode->departures, 'data.motorcycle.departures'), 'departure', $sources['departures']);
        $roles = self::matched($problems, 'data.rows role', array_map(static fn (array $role): object => (object) $role, $rows['role']), 'id', array_keys($sources['roles']));
        $views = self::matched($problems, 'data.rows view', array_map(static fn (array $view): object => (object) $view, $rows['view']), 'id', array_keys($sources['views']));
        $coverage = self::coverage($problems, $answer->dna_coverage, array_keys($sources['coverage']), array_map(static fn (array $rule): object => (object) ['id' => $rule['id']], $rows['rule']));

        if (count($rows['display']) !== 1) {
            $problems[] = 'data.rows: phải có đúng một hàng display, đang có '.count($rows['display']);
        }

        if ($problems !== []) {
            throw new StageAnswerRejected('Không đọc được bản thiết kế '.MotoContract::DESIGN_FORMAT_V4.': '.implode('; ', $problems).'.');
        }

        $parts = [];

        foreach (self::listAt($data->parts, 'data.parts') as $index => $node) {
            $parts[] = self::partV4($node, "data.parts[{$index}]");
        }

        return $decoded + [
            'data' => [
                'motorcycle' => [
                    'name' => $motorcycle['name'],
                    'concept' => $motorcycle['concept'],
                    'base' => $sources['base'] + ['engine' => $motorcycle['base_engine']],
                    'departures' => array_map(static fn (string $id): array => self::departureV4($departures[$id], "data.motorcycle.departures {$id}"), $sources['departures']),
                    'signature_moments' => array_map(static fn (array $moment): array => [
                        'id' => $moment['id'],
                        'hero' => $moment['hero'],
                        'description' => $moment['description'],
                        'parts' => $moment['parts'],
                        'configurations' => $moment['configurations'],
                        'limits' => $moment['limits'],
                        'time_light' => $moment['time_light'],
                    ], $rows['moment']),
                    'fictional_status' => $sources['motorcycle']['fictional_status'],
                    'specs' => self::specsV4($rows['spec'], $rows['justification'], $sources),
                    'coordinate_system' => $sources['motorcycle']['coordinate_system'],
                    'profile_curve' => self::profileV4($rows['profile']),
                    'symmetry' => $motorcycle['symmetry'],
                    'silhouette' => $motorcycle['silhouette'],
                    'palette' => $rows['color'],
                    'materials' => $rows['material'],
                    'markings' => $rows['marking'],
                    'lighting_signature' => ['text' => $motorcycle['lighting_text'], 'sources' => $motorcycle['lighting_sources']],
                    'engineering_notes' => $motorcycle['engineering_notes'],
                ],
                'participant_roles' => array_map(static fn (object $role): array => ['id' => $role->id, 'name' => $sources['roles'][$role->id], 'description' => $role->description], array_values($roles)),
                'parts' => $parts,
                'systems' => self::systemsV4($rows['system'], $rows['line']),
                'rider_interface' => self::riderV4($rows, $sources),
                'connections' => array_map(static fn (array $connection): array => [
                    'id' => $connection['id'],
                    'kind' => $connection['kind'],
                    'between' => $connection['between'],
                    'point' => self::pointV4($connection),
                    'description' => $connection['description'],
                ], $rows['connection']),
                'features' => array_map(static fn (string $id): array => self::featureV4($features[$id], $sources['features'][$id], "data.features {$id}"), array_keys($sources['features'])),
                'operational_limits' => self::limitsV4($limitRows, $conditionRows, $limitsPath),
                'identity_rules' => array_map(static fn (array $rule): array => [
                    'id' => $rule['id'],
                    'kind' => $rule['kind'],
                    'scope' => $rule['scope'],
                    'description' => $rule['description'],
                    'refs' => $rule['refs'],
                ], $rows['rule']),
                'source_issues' => $rows['issue'],
                'model_sheet' => [
                    'display_configuration' => $rows['display'][0]['configurations'],
                    'views' => self::viewsV4($views, $sources),
                ],
            ],
            'flags' => $flags,
            'dna_coverage' => array_map(static fn (string $key): array => $coverage[$key], array_combine(array_keys($sources['coverage']), array_keys($sources['coverage']))),
        ];
    }

    /**
     * @param  array<string, mixed>  $design  a design as decodeV4() gives it
     * @param  array<string, mixed>  $sources  the sourcesV4() of the run the design belongs to
     * @param  string  $schemaVersion  the version of MotoDesign the run pinned (schemaVersionV4())
     * @return string the same design as an answer of that version, which decodeV4() reads back to it; the values the sources fill are not written, and a value the design does not hold is written as an empty cell or a null field, never filled
     *
     * @throws RuntimeException when the version is neither SCHEMA_ROWS nor SCHEMA_NAMED
     */
    public static function encodeV4(array $design, array $sources, string $schemaVersion): string
    {
        $named = self::namedV4($schemaVersion);
        $text = static fn (mixed $value): string => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            default => (string) json_encode($value, self::JSON),
        };
        $cells = static function (array $columns, array $values) use ($text): array {
            $row = [];

            foreach ($columns as $column => $type) {
                $value = $values[$column] ?? null;
                $row[] = match ($type) {
                    'list', 'numbers' => array_map($text, array_values((array) $value)),
                    default => $value === null ? [] : [$text($value)],
                };
            }

            return $row;
        };
        $kindRow = static fn (string $holder, string $kind, array $values): array => [[$kind], ...$cells(self::ROW_KIND_COLUMNS_V4[$holder][$kind], $values)];
        $pointValues = static fn (array $point): array => ['x' => $point['x'] ?? null, 'y' => $point['y'] ?? null, 'z' => $point['z'] ?? null];
        $answer = ['format' => MotoContract::DESIGN_FORMAT_V4, 'status' => $design['status']];

        if ($design['status'] === 'fail') {
            $emptyData = $named
                ? ['motorcycle' => array_fill_keys(self::MOTORCYCLE_TEXTS_NAMED, '') + ['lighting_sources' => [], 'departures' => []], 'parts' => [], 'features' => [], 'limits' => [], 'rows' => []]
                : ['motorcycle' => ['row' => [], 'departures' => []], 'parts' => [], 'features' => [], 'rows' => []];

            return (string) json_encode($answer + [
                'data' => $emptyData,
                'flags' => array_values($design['flags']),
                'dna_coverage' => [],
            ], self::JSON);
        }

        $data = $design['data'];
        $motorcycle = $data['motorcycle'];
        $interface = $data['rider_interface'];
        $rows = [];

        foreach ($data['participant_roles'] as $role) {
            $rows[] = $kindRow('data', 'role', $role);
        }

        foreach ($motorcycle['signature_moments'] as $moment) {
            $rows[] = $kindRow('data', 'moment', $moment);
        }

        foreach (array_diff_key($motorcycle['specs'], ['justifications' => true]) as $key => $spec) {
            $rows[] = $kindRow('data', 'spec', ['key' => $key] + $spec);
        }

        foreach ((array) ($motorcycle['specs']['justifications'] ?? []) as $key => $justification) {
            $rows[] = $kindRow('data', 'justification', ['key' => $key, 'text' => $justification]);
        }

        foreach ($motorcycle['profile_curve'] as $values) {
            $rows[] = $kindRow('data', 'profile', ['values' => $values]);
        }

        foreach ($motorcycle['palette'] as $color) {
            $rows[] = $kindRow('data', 'color', $color);
        }

        foreach ($motorcycle['materials'] as $material) {
            $rows[] = $kindRow('data', 'material', $material);
        }

        foreach ($motorcycle['markings'] as $marking) {
            $rows[] = $kindRow('data', 'marking', $marking);
        }

        foreach ($data['systems'] as $system) {
            $rows[] = $kindRow('data', 'system', $system);

            foreach ($system['lines'] as $line) {
                $rows[] = $kindRow('data', 'line', ['system' => $system['id']] + $line);
            }
        }

        $clearances = $interface['clearances'];
        $rows[] = $kindRow('data', 'rider', [
            'riding_position' => $interface['riding_position'],
            'controls_use' => $interface['controls_use'],
            'heat' => $clearances['heat'],
            'passenger_allowed' => $interface['passenger']['allowed'],
            'passenger_parts' => $interface['passenger']['parts'],
        ] + array_merge(...array_map(static fn (string $key): array => [$key => $clearances[$key]['value'], "{$key}_basis" => $clearances[$key]['basis']], self::CLEARANCES_V4)));

        foreach (['seat' => $interface['seat_point'], 'grip_left' => $interface['grip_points']['left'], 'grip_right' => $interface['grip_points']['right'], 'peg_left' => $interface['peg_points']['left'], 'peg_right' => $interface['peg_points']['right']] as $key => $point) {
            $rows[] = $kindRow('data', 'rider_point', ['key' => $key] + $pointValues($point));
        }

        foreach ($interface['contact_points'] as $contact) {
            $rows[] = $kindRow('data', 'contact', $contact);
        }

        foreach ($data['connections'] as $connection) {
            $rows[] = $kindRow('data', 'connection', $pointValues($connection['point']) + $connection);
        }

        $limitObjects = [];

        foreach ($data['operational_limits'] as $limit) {
            $limitValues = ['applies_to_kind' => $limit['applies_to']['kind'], 'applies_to_id' => $limit['applies_to']['id']] + $limit;

            if (! $named) {
                $rows[] = $kindRow('data', 'limit', $limitValues);

                foreach ($limit['conditions'] as $condition) {
                    $rows[] = $kindRow('data', 'condition', ['limit' => $limit['id']] + $condition);
                }

                continue;
            }

            $limitObject = [];

            foreach (self::LIMIT_TEXTS_NAMED as $key) {
                $limitObject[$key] = $limitValues[$key] ?? null;
            }

            $limitObject['applies_to_id'] = $limitValues['applies_to_id'];

            foreach (self::LIMIT_LISTS_NAMED as $key) {
                $limitObject[$key] = array_values((array) ($limitValues[$key] ?? []));
            }

            $limitObject['static_display'] = $limitValues['static_display'] ?? null;
            $limitObject['conditions'] = array_map(static fn (array $condition): array => ['quantity' => $condition['quantity'], 'comparator' => $condition['comparator'], 'value' => $condition['value']], $limit['conditions']);
            $limitObjects[] = $limitObject;
        }

        foreach ($data['identity_rules'] as $rule) {
            $rows[] = $kindRow('data', 'rule', $rule);
        }

        foreach ($data['source_issues'] as $issue) {
            $rows[] = $kindRow('data', 'issue', $issue);
        }

        $rows[] = $kindRow('data', 'display', ['configurations' => $data['model_sheet']['display_configuration']]);

        foreach ($data['model_sheet']['views'] as $view) {
            $detail = in_array($view['id'], $sources['detail_views'], true);
            $rows[] = $kindRow('data', 'view', ['camera' => $detail ? [$view['camera']['azimuth_deg'] ?? null, $view['camera']['elevation_deg'] ?? null] : []] + $view);
        }

        $motorcycleValues = [
            'base_engine' => $motorcycle['base']['engine'] ?? null,
            'lighting_text' => $motorcycle['lighting_signature']['text'] ?? null,
            'lighting_sources' => $motorcycle['lighting_signature']['sources'] ?? [],
        ] + $motorcycle;
        $departures = array_map(static fn (array $departure): array => ['departure' => $departure['departure'], 'refs' => array_values($departure['refs']), 'note' => $departure['note']], $motorcycle['departures']);
        $motorcycleNode = [];

        if ($named) {
            foreach (self::MOTORCYCLE_TEXTS_NAMED as $key) {
                $motorcycleNode[$key] = $motorcycleValues[$key] ?? null;
            }

            $motorcycleNode['lighting_sources'] = array_values((array) $motorcycleValues['lighting_sources']);
        } else {
            $motorcycleNode['row'] = $cells(self::SINGLE_ROW_COLUMNS_V4['motorcycle'], $motorcycleValues);
        }

        $motorcycleNode['departures'] = $departures;

        return (string) json_encode($answer + [
            'data' => [
                'motorcycle' => $motorcycleNode,
                'parts' => array_map(static function (array $part) use ($cells, $kindRow, $pointValues): array {
                    $box = $part['extent'];
                    $details = [];

                    foreach (['face' => 'faces', 'surface' => 'surfaces', 'relation' => 'relations', 'element' => 'elements', 'configuration' => 'configurations', 'light' => 'lighting'] as $kind => $key) {
                        foreach ($part[$key] as $values) {
                            $details[] = $kindRow('part', $kind, $values);
                        }
                    }

                    foreach ($part['points'] as $key => $point) {
                        $details[] = $kindRow('part', 'point', ['key' => $key] + $pointValues($point));
                    }

                    return [
                        'row' => $cells(self::SINGLE_ROW_COLUMNS_V4['part'], ['extent' => $box === null ? [] : [$box['x_from'], $box['x_to'], $box['y_min'], $box['y_max'], $box['z_min'], $box['z_max']]] + $part),
                        'rows' => $details,
                    ];
                }, $data['parts']),
                'features' => array_map(static function (array $feature) use ($cells, $kindRow): array {
                    $details = array_map(static fn (array $mode): array => $kindRow('feature', 'mode', $mode), $feature['modes']);

                    foreach ($feature['measures'] as $key => $measure) {
                        $details[] = $kindRow('feature', 'measure', ['key' => $key] + $measure);
                    }

                    return ['id' => $feature['id'], 'row' => $cells(self::SINGLE_ROW_COLUMNS_V4['feature'], $feature), 'rows' => $details];
                }, $data['features']),
            ] + ($named ? ['limits' => $limitObjects] : []) + [
                'rows' => $rows,
            ],
            'flags' => array_values($design['flags']),
            'dna_coverage' => array_map(static fn (string $source, array $rules): array => ['source' => $source, 'rules' => array_values($rules)], array_keys($design['dna_coverage']), array_values($design['dna_coverage'])),
        ], self::JSON);
    }

    /**
     * @return array<string, mixed> the part as the design writes it
     *
     * @throws StageAnswerRejected as decodeV4() says, or when the extent is neither [] nor six numbers, or a point key is written twice
     */
    private static function partV4(mixed $node, string $path): array
    {
        $node = self::objectWith($node, ['row', 'rows'], $path);
        $part = self::rowValues($node->row, self::SINGLE_ROW_COLUMNS_V4['part'], "{$path}.row");
        $details = self::rowsByKind($node->rows, 'part', "{$path}.rows", self::ROW_KIND_COLUMNS_V4);
        $extent = match (count($part['extent'])) {
            0 => null,
            6 => array_combine(['x_from', 'x_to', 'y_min', 'y_max', 'z_min', 'z_max'], $part['extent']),
            default => throw new StageAnswerRejected("{$path}.row extent: phải là [] hoặc đúng 6 số (x_from, x_to, y_min, y_max, z_min, z_max), đang có ".count($part['extent']).' số.'),
        };

        return [
            'id' => $part['id'],
            'kind' => $part['kind'],
            'name' => $part['name'],
            'origin' => $part['origin'],
            'parent' => $part['parent'],
            'present' => $part['present'],
            'description' => $part['description'],
            'extent' => $extent,
            'faces' => $details['face'],
            'surfaces' => $details['surface'],
            'relations' => $details['relation'],
            'elements' => array_map(static fn (array $element): array => ['element' => $element['element'], 'count' => $element['count'], 'arrangement' => $element['arrangement'], 'size' => $element['size']], $details['element']),
            'configurations' => $details['configuration'],
            'lighting' => $details['light'],
            'points' => self::byKey($details['point'], "{$path}.rows point", self::pointV4(...)),
        ];
    }

    /**
     * @param  array{name: string, kind: string, visible_at_rest: bool}  $fixed  the identity of the feature in the sources
     * @return array<string, mixed> the feature as the design writes it, its identity filled from the sources
     *
     * @throws StageAnswerRejected as decodeV4() says, or when a measure key is written twice
     */
    private static function featureV4(object $node, array $fixed, string $path): array
    {
        $node = self::objectWith($node, ['id', 'row', 'rows'], $path);
        $feature = self::rowValues($node->row, self::SINGLE_ROW_COLUMNS_V4['feature'], "{$path}.row");
        $details = self::rowsByKind($node->rows, 'feature', "{$path}.rows", self::ROW_KIND_COLUMNS_V4);

        return [
            'id' => $node->id,
            'name' => $fixed['name'],
            'kind' => $fixed['kind'],
            'purpose' => $feature['purpose'],
            'principle' => $feature['principle'],
            'visible_expression' => $feature['visible_expression'],
            'effect' => $feature['effect'],
            'parts' => $feature['parts'],
            'modes' => array_map(static fn (array $mode): array => ['id' => $mode['id'], 'name' => $mode['name'], 'configurations' => $mode['configurations'], 'effect' => $mode['effect']], $details['mode']),
            'use_sequence' => $feature['use_sequence'],
            'measures' => self::byKey($details['measure'], "{$path}.rows measure", static fn (array $measure): array => ['value' => $measure['value'], 'unit' => $measure['unit'], 'basis' => $measure['basis']]),
            'visible_at_rest' => $fixed['visible_at_rest'],
            'risks' => $feature['risks'],
        ];
    }

    /**
     * @return array{departure: string, refs: list<string>, note: string}
     *
     * @throws StageAnswerRejected when the departure is not an object of exactly departure, refs and note, refs not a list of strings or note not a string
     */
    private static function departureV4(object $node, string $path): array
    {
        $node = self::objectWith($node, ['departure', 'refs', 'note'], $path);

        if (! is_string($node->note)) {
            throw new StageAnswerRejected("{$path}.note: ".self::shown($node->note).' — phải là chuỗi.');
        }

        return ['departure' => $node->departure, 'refs' => self::stringsAt($node->refs, "{$path}.refs"), 'note' => $node->note];
    }

    /**
     * @param  list<array<string, mixed>>  $specs  the spec rows
     * @param  list<array<string, mixed>>  $justifications  the justification rows
     * @param  array<string, mixed>  $sources  sourcesV4()
     * @return array<string, mixed> every spec the rows write, a tyre as {value, basis}, every other spec as {value, unit, basis} with its unit from the sources, then the justifications by spec key
     *
     * @throws StageAnswerRejected when a spec key is written twice or is not a spec of the contract, a numeric value does not read as a number, or a justification key is written twice
     */
    private static function specsV4(array $specs, array $justifications, array $sources): array
    {
        $written = [];

        foreach ($specs as $spec) {
            $path = 'data.rows spec '.self::shown($spec['key']);

            if (array_key_exists($spec['key'], $written)) {
                throw new StageAnswerRejected("{$path}: viết hai lần.");
            }

            if (in_array($spec['key'], self::TYRE_SPECS, true)) {
                $written[$spec['key']] = ['value' => $spec['value'], 'basis' => $spec['basis']];

                continue;
            }

            $unit = $sources['units']['specs'][$spec['key']] ?? throw new StageAnswerRejected("{$path}: không phải thông số của hợp đồng (".implode(', ', [...array_keys($sources['units']['specs']), ...self::TYRE_SPECS]).').');
            $written[$spec['key']] = ['value' => $spec['value'] === null ? null : self::numberOf($spec['value'], "{$path} value"), 'unit' => $unit, 'basis' => $spec['basis']];
        }

        return $written + ['justifications' => self::byKey($justifications, 'data.rows justification', static fn (array $row): string => $row['text'])];
    }

    /**
     * @param  list<array{values: list<int|float>}>  $profile  the profile rows
     * @return list<array{0: int|float, 1: int|float}> the profile curve, one [x, z] point per row
     *
     * @throws StageAnswerRejected when a row does not hold exactly two numbers
     */
    private static function profileV4(array $profile): array
    {
        $curve = [];

        foreach ($profile as $index => $row) {
            if (count($row['values']) !== 2) {
                throw new StageAnswerRejected("data.rows profile[{$index}] values: phải có đúng 2 số (x, z), đang có ".count($row['values']).'.');
            }

            $curve[] = $row['values'];
        }

        return $curve;
    }

    /**
     * @param  list<array<string, mixed>>  $systems  the system rows
     * @param  list<array<string, mixed>>  $lines  the line rows
     * @return list<array<string, mixed>> every system with the lines that name it, in the order written
     *
     * @throws StageAnswerRejected when a system id is written twice or a line names a system the answer does not have
     */
    private static function systemsV4(array $systems, array $lines): array
    {
        $byId = [];

        foreach ($systems as $system) {
            if (isset($byId[$system['id']])) {
                throw new StageAnswerRejected('data.rows system: id '.self::shown($system['id']).' viết hai lần.');
            }

            $byId[$system['id']] = ['id' => $system['id'], 'kind' => $system['kind'], 'name' => $system['name'], 'function' => $system['function'], 'parts' => $system['parts'], 'lines' => [], 'service_access' => $system['service_access']];
        }

        foreach ($lines as $line) {
            if (! isset($byId[$line['system']])) {
                throw new StageAnswerRejected('data.rows line '.self::shown($line['id']).': system '.self::shown($line['system']).' — không có hàng system nào mang id đó.');
            }

            $byId[$line['system']]['lines'][] = array_diff_key($line, ['system' => true]);
        }

        return array_values($byId);
    }

    /**
     * @return bool true when the version writes the motorcycle and the limits as objects with named fields (SCHEMA_NAMED), false when it writes them as rows (SCHEMA_ROWS)
     *
     * @throws RuntimeException when the version is neither: nothing is read or written in a version this code does not know
     */
    private static function namedV4(string $schemaVersion): bool
    {
        return match ($schemaVersion) {
            self::SCHEMA_ROWS => false,
            self::SCHEMA_NAMED => true,
            default => throw new RuntimeException('MotoDesign '.self::shown($schemaVersion).' không phải '.self::SCHEMA_ROWS.' hay '.self::SCHEMA_NAMED.' — không đọc hay ghi bản '.MotoContract::DESIGN_FORMAT_V4.'.'),
        };
    }

    /** @return array<string, array<string, array<string, string>>> the columns of every kind of row the version writes: those of MotoDesign 4.0.0, without limit and condition under 4.1.0, which writes the limits as objects */
    private static function rowKindsV4(string $schemaVersion): array
    {
        $table = self::ROW_KIND_COLUMNS_V4;

        if (self::namedV4($schemaVersion)) {
            unset($table['data']['limit'], $table['data']['condition']);
        }

        return $table;
    }

    /**
     * @param  object  $node  the motorcycle object of a MotoDesign 4.1.0 answer, its keys already checked
     * @return array<string, mixed> its values by the columns of the motorcycle row of MotoDesign 4.0.0
     *
     * @throws StageAnswerRejected when a text field is not a string, or lighting_sources is not a list of strings
     */
    private static function motorcycleNamed(object $node): array
    {
        $values = [];

        foreach (self::MOTORCYCLE_TEXTS_NAMED as $key) {
            if (! is_string($node->{$key})) {
                throw new StageAnswerRejected("data.motorcycle.{$key}: ".self::shown($node->{$key}).' — phải là chuỗi.');
            }

            $values[$key] = $node->{$key};
        }

        $values['lighting_sources'] = self::stringsAt($node->lighting_sources, 'data.motorcycle.lighting_sources');

        return $values;
    }

    /**
     * @param  mixed  $nodes  data.limits of a MotoDesign 4.1.0 answer
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the limits read as the limit rows of MotoDesign 4.0.0, and their conditions as its condition rows, each naming the id of its limit
     *
     * @throws StageAnswerRejected when data.limits is not a list of objects with exactly the fields of a limit, a field is not of its type, or a condition is not an object of a string quantity, a string comparator and a number value
     */
    private static function limitsNamed(mixed $nodes): array
    {
        $limits = [];
        $conditions = [];

        foreach (self::listAt($nodes, 'data.limits') as $index => $node) {
            $path = "data.limits[{$index}]";
            $node = self::objectWith($node, [...self::LIMIT_TEXTS_NAMED, 'applies_to_id', ...self::LIMIT_LISTS_NAMED, 'static_display', 'conditions'], $path);
            $limit = [];

            foreach (self::LIMIT_TEXTS_NAMED as $key) {
                if (! is_string($node->{$key})) {
                    throw new StageAnswerRejected("{$path}.{$key}: ".self::shown($node->{$key}).' — phải là chuỗi.');
                }

                $limit[$key] = $node->{$key};
            }

            if ($node->applies_to_id !== null && ! is_string($node->applies_to_id)) {
                throw new StageAnswerRejected("{$path}.applies_to_id: ".self::shown($node->applies_to_id).' — phải là chuỗi hoặc null.');
            }

            $limit['applies_to_id'] = $node->applies_to_id;

            foreach (self::LIMIT_LISTS_NAMED as $key) {
                $limit[$key] = self::stringsAt($node->{$key}, "{$path}.{$key}");
            }

            if (! is_bool($node->static_display)) {
                throw new StageAnswerRejected("{$path}.static_display: ".self::shown($node->static_display).' — phải là true hoặc false.');
            }

            $limit['static_display'] = $node->static_display;
            $limits[] = $limit;

            foreach (self::listAt($node->conditions, "{$path}.conditions") as $conditionIndex => $condition) {
                $conditionPath = "{$path}.conditions[{$conditionIndex}]";
                $condition = self::objectWith($condition, ['quantity', 'comparator', 'value'], $conditionPath);

                if (! is_string($condition->quantity) || ! is_string($condition->comparator)) {
                    throw new StageAnswerRejected("{$conditionPath}: quantity và comparator phải là chuỗi.");
                }

                if (! is_int($condition->value) && ! is_float($condition->value)) {
                    throw new StageAnswerRejected("{$conditionPath}.value: ".self::shown($condition->value).' — phải là số.');
                }

                $conditions[] = ['limit' => $limit['id'], 'quantity' => $condition->quantity, 'comparator' => $condition->comparator, 'value' => $condition->value];
            }
        }

        return [$limits, $conditions];
    }

    /**
     * @param  list<array<string, mixed>>  $limits  the limit rows, or the limit objects read as limit rows
     * @param  list<array<string, mixed>>  $conditions  the condition rows, or the conditions of the limit objects read as condition rows
     * @param  string  $path  where the limits are written: data.rows limit or data.limits
     * @return list<array<string, mixed>> every operational limit with the conditions that name it, in the order written
     *
     * @throws StageAnswerRejected when a limit id is written twice or a condition names a limit the answer does not have
     */
    private static function limitsV4(array $limits, array $conditions, string $path): array
    {
        $byId = [];

        foreach ($limits as $limit) {
            if (isset($byId[$limit['id']])) {
                throw new StageAnswerRejected("{$path}: id ".self::shown($limit['id']).' viết hai lần.');
            }

            $byId[$limit['id']] = [
                'id' => $limit['id'],
                'feature' => $limit['feature'],
                'applies_to' => ['kind' => $limit['applies_to_kind'], 'id' => $limit['applies_to_id']],
                'conditions' => [],
                'requires' => $limit['requires'],
                'procedures' => $limit['procedures'],
                'governs' => $limit['governs'],
                'otherwise' => $limit['otherwise'],
                'otherwise_configurations' => $limit['otherwise_configurations'],
                'static_display' => $limit['static_display'],
                'basis' => $limit['basis'],
            ];
        }

        foreach ($conditions as $condition) {
            if (! isset($byId[$condition['limit']])) {
                throw new StageAnswerRejected('data.rows condition: limit '.self::shown($condition['limit']).' — không có hàng limit nào mang id đó.');
            }

            $byId[$condition['limit']]['conditions'][] = ['quantity' => $condition['quantity'], 'comparator' => $condition['comparator'], 'value' => $condition['value']];
        }

        return array_values($byId);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $rows  the rows of data by kind
     * @param  array<string, mixed>  $sources  sourcesV4()
     * @return array<string, mixed> the rider interface, the rider filled from the sources and each clearance with its unit from them
     *
     * @throws StageAnswerRejected when there is not exactly one rider row, or not exactly one rider_point row for each rider point
     */
    private static function riderV4(array $rows, array $sources): array
    {
        if (count($rows['rider']) !== 1) {
            throw new StageAnswerRejected('data.rows: phải có đúng một hàng rider, đang có '.count($rows['rider']).'.');
        }

        $rider = $rows['rider'][0];
        $points = [];

        foreach ($rows['rider_point'] as $point) {
            if (! in_array($point['key'], self::RIDER_POINTS, true) || isset($points[$point['key']])) {
                throw new StageAnswerRejected('data.rows rider_point: key '.self::shown($point['key']).' không thuộc '.implode(', ', self::RIDER_POINTS).' hoặc viết hai lần.');
            }

            $points[$point['key']] = self::pointV4($point);
        }

        $missing = array_diff(self::RIDER_POINTS, array_keys($points));

        if ($missing !== []) {
            throw new StageAnswerRejected('data.rows: thiếu rider_point '.implode(', ', $missing).'.');
        }

        $clearances = [];

        foreach (self::CLEARANCES_V4 as $key) {
            $clearances[$key] = ['value' => $rider[$key][0] ?? null, 'unit' => $sources['units']['clearances'][$key], 'basis' => $rider["{$key}_basis"]];
        }

        return [
            'rider' => $sources['rider'],
            'seat_point' => $points['seat'],
            'grip_points' => ['left' => $points['grip_left'], 'right' => $points['grip_right']],
            'peg_points' => ['left' => $points['peg_left'], 'right' => $points['peg_right']],
            'riding_position' => $rider['riding_position'],
            'contact_points' => $rows['contact'],
            'controls_use' => $rider['controls_use'],
            'passenger' => ['allowed' => $rider['passenger_allowed'], 'parts' => $rider['passenger_parts']],
            'clearances' => $clearances + ['heat' => $rider['heat']],
        ];
    }

    /**
     * @param  array<string, object>  $views  the view rows by id
     * @param  array<string, mixed>  $sources  sourcesV4()
     * @return list<array<string, mixed>> the views in the order of the sources, each camera the pinned one, a detail view with the azimuth and elevation it writes
     *
     * @throws StageAnswerRejected when a detail view does not write exactly two numbers or another view writes any
     */
    private static function viewsV4(array $views, array $sources): array
    {
        $written = [];

        foreach ($sources['views'] as $id => $pinned) {
            $view = (array) $views[$id];
            $detail = in_array($id, $sources['detail_views'], true);

            if ($detail ? count($view['camera']) !== 2 : $view['camera'] !== []) {
                throw new StageAnswerRejected("data.rows view {$id} camera: ".self::shown($view['camera']).' — '.($detail ? 'phải có đúng 2 số (azimuth_deg, elevation_deg).' : 'phải là [], camera của view này là camera đã ghim.'));
            }

            $camera = $detail ? ['azimuth_deg' => $view['camera'][0], 'elevation_deg' => $view['camera'][1]] + $pinned : $pinned;
            $written[] = [
                'id' => $id,
                'camera' => array_merge(...array_map(static fn (string $key): array => array_key_exists($key, $camera) ? [$key => $camera[$key]] : [], self::CAMERA_KEYS_V4)),
                'target' => $view['target'],
                'visible' => $view['visible'],
                'partial' => $view['partial'],
                'uncertain' => $view['uncertain'],
                'issues' => $view['issues'],
            ];
        }

        return $written;
    }

    /**
     * @param  array<string, mixed>  $row  a row with the columns x, y and z, y [] when the point has none
     * @return array<string, int|float> the point: x, y when written, z
     */
    private static function pointV4(array $row): array
    {
        return ['x' => $row['x']] + ($row['y'] === [] ? [] : ['y' => $row['y'][0]]) + ['z' => $row['z']];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  rows with a key column
     * @param  callable(array<string, mixed>): mixed  $value  the value each row gives its key
     * @return array<string, mixed> the values by key, in the order written
     *
     * @throws StageAnswerRejected when a key is written twice
     */
    private static function byKey(array $rows, string $path, callable $value): array
    {
        $found = [];

        foreach ($rows as $row) {
            if (array_key_exists($row['key'], $found)) {
                throw new StageAnswerRejected("{$path}: key ".self::shown($row['key']).' viết hai lần.');
            }

            $found[$row['key']] = $value($row);
        }

        return $found;
    }

    /**
     * @return list<string> the value
     *
     * @throws StageAnswerRejected when the value is not a list of strings
     */
    private static function stringsAt(mixed $value, string $path): array
    {
        $list = self::listAt($value, $path);

        if (array_filter($list, 'is_string') !== $list) {
            throw new StageAnswerRejected("{$path}: phải là danh sách chuỗi.");
        }

        return $list;
    }

    /** @return string the value as JSON, as an error message quotes it */
    private static function shown(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
