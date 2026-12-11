<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

final class MotoDesignCheck
{
    public const VERSION = 'moto-design-check-v3';

    /** @var string the words only the length problem of a model-sheet prompt carries */
    public const LENGTH_ISSUE = 'vượt max_chars';

    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNSCORED = 'UNSCORED';

    /** @var list<string> the physical build states of a legacy design, in order; a design of moto-design-v3 reads its own (MotoDesignStates) */
    public const PHYSICAL_STATES = MotoDesignStates::LEGACY_PHYSICAL;

    /** @var list<string> the facings the eight panels need described */
    private const FACINGS = ['left', 'right', 'front', 'rear', 'top'];

    /** @var list<string> the views whose camera must equal the pinned camera field by field */
    private const FIXED_VIEWS = ['MS1', 'MS2', 'MS3', 'MS4', 'MS5', 'MS6', 'MS7'];

    private const PROMPT_IDS = '/\b(?:P\d{2,3}(?:-[KL]\d{2})?|S\d{2}(?:-W\d{2})?|J\d{2,3}|F[1-3](?:-M\d{2})?|L\d{2,3}|M\d{1,2}|BS\d{2}|C[1-9]\d*|SI\d{2,3}|MS[1-8]|D[1-5])\b/';

    private const PLACEHOLDER = '/[{}<>]|\bTODO\b|\bTBD\b/';

    /** @var array<string, string> the id forms MotoDesign 4.0.0 and 4.1.0 declare, by kind */
    private const ROWS_IDS = [
        'part' => '/^P[0-9]{2,3}$/',
        'configuration' => '/^P[0-9]{2,3}-K[0-9]{2}$/',
        'light' => '/^P[0-9]{2,3}-L[0-9]{2}$/',
        'system' => '/^S[0-9]{2}$/',
        'line' => '/^S[0-9]{2}-W[0-9]{2}$/',
        'connection' => '/^J[0-9]{2,3}$/',
        'feature' => '/^F[1-3]$/',
        'mode' => '/^F[1-3]-M[0-9]{2}$/',
        'limit' => '/^L[0-9]{2,3}$/',
        'moment' => '/^M[0-9]+$/',
        'color' => '/^C[1-9][0-9]*$/',
        'issue' => '/^SI[0-9]{2,3}$/',
        'rule' => '/^[A-Z0-9]+-[A-Z0-9-]{1,40}$/',
        'snake' => '/^[a-z][a-z0-9_]*$/',
        'hex' => '/^#[0-9A-Fa-f]{6}$/',
    ];

    /** @var array<string, list<string>> the values MotoDesign 4.0.0 and 4.1.0 allow a field or column, by the field or column */
    private const ROWS_ENUMS = [
        'part_kind' => ['frame', 'front_suspension', 'rear_suspension', 'swingarm', 'front_wheel', 'rear_wheel', 'front_brake', 'rear_brake', 'engine', 'primary_drive', 'transmission', 'final_drive', 'intake', 'exhaust', 'fuel_tank', 'oil_tank', 'seat', 'front_fender', 'rear_fender', 'side_panel', 'tail', 'fairing', 'bags', 'handlebar', 'hand_controls', 'foot_controls', 'instruments', 'headlight', 'taillight', 'turn_signal', 'mirror', 'license_plate', 'side_stand', 'electrics', 'cover', 'equipment'],
        'origin' => ['base', 'modified', 'new'],
        'facing' => ['left', 'right', 'both_sides', 'front', 'rear', 'top', 'bottom'],
        'relation' => ['covers', 'overhangs', 'adjoins', 'contains'],
        'color_role' => ['primary', 'secondary', 'accent'],
        'marking' => ['graphic', 'engraving', 'inlay', 'surface_pattern', 'lettering', 'number'],
        'system' => ['powertrain', 'drivetrain', 'front_suspension', 'rear_suspension', 'steering', 'brakes', 'wheels', 'fuel', 'oil', 'cooling', 'electrical', 'lighting', 'intake', 'exhaust', 'controls'],
        'line' => ['cable', 'hose', 'wire', 'pipe'],
        'exposure' => ['hidden', 'partial', 'exposed'],
        'contact' => ['hands', 'feet', 'seat', 'knees', 'legs'],
        'connection' => ['mount', 'rubber_mount', 'pivot', 'hinge', 'clamp', 'bolted_joint', 'weld', 'quick_release', 'interface'],
        'applies_to' => ['feature', 'part', 'system', 'activity'],
        'requires' => ['stationary', 'engine_off', 'engine_running', 'side_stand_down', 'dry_road'],
        'quantity' => ['speed', 'lean_angle'],
        'comparator' => ['<', '<='],
        'rule' => ['must_keep', 'must_not'],
        'spec_basis' => ['CONCEPT_ASSUMPTION', 'DERIVED', 'BASE_NOMINAL', 'UNKNOWN'],
        'tyre_basis' => ['CONCEPT_ASSUMPTION', 'UNKNOWN'],
        'measure_basis' => ['CONCEPT_ASSUMPTION', 'DERIVED', 'BASE_NOMINAL'],
        'measure_unit' => ['mm', 'deg', 'kg', 'l', 'cc'],
    ];

    /** @var array<string, array{0: int, 1: int}> the range MotoDesign 4.0.0 and 4.1.0 declare for each coordinate, in millimetres */
    private const ROWS_RANGES = ['x' => [-800, 3500], 'y' => [-800, 800], 'z' => [0, 2200]];

    /** @var list<string> the specs every design writes */
    private const ROWS_REQUIRED_SPECS = ['wheelbase', 'rake', 'trail', 'seat_height', 'ground_clearance', 'dry_weight', 'displacement', 'fuel_capacity', 'front_wheel_diameter', 'rear_wheel_diameter', 'front_tyre', 'rear_tyre'];

    /** @var list<string> every spec a design may write and justify */
    private const ROWS_SPECS = [...self::ROWS_REQUIRED_SPECS, 'power', 'torque'];

    /** @var list<string> the kinds of part present on every design */
    private const ROWS_PRESENT_KINDS = ['frame', 'front_suspension', 'front_wheel', 'rear_wheel', 'front_brake', 'rear_brake', 'engine', 'final_drive', 'intake', 'exhaust', 'fuel_tank', 'seat', 'handlebar', 'hand_controls', 'foot_controls', 'headlight', 'taillight', 'side_stand'];

    /** @var list<string> the kinds of part every design declares, present or not */
    private const ROWS_DECLARED_KINDS = ['rear_suspension', 'swingarm', 'front_fender', 'rear_fender', 'mirror', 'instruments', 'turn_signal', 'license_plate'];

    /** @var string a stage or checkpoint id, which a design of the finished motorcycle never holds */
    private const PROGRESS_ID = '/\bBS[0-9]{2}(?:-CP[0-9]{2})?\b/';

    /**
     * @param  ?array<string, mixed>  $response  the decoded answer
     * @param  array<string, mixed>  $dna  the DNA the run sent
     * @param  array<string, mixed>  $sourceIdentity  the source identity the run sent
     * @param  array<string, mixed>  $modelSheet  the pinned model-sheet presentation the run sent
     * @param  list<string>  $forbidden  the forbidden words of the pinned prompt
     * @param  list<string>  $schemaErrors  the answer's violations of the pinned schema
     * @param  string  $format  the answer format the run pinned
     * @param  ?string  $rowsSchema  for a moto-design-v4 answer, the schema the run pinned, such as MotoDesign 4.1.0: the rules of rowsIssues() name it as their basis
     * @return array{version: string, format: string, verdict: string, status: ?string, issues: list<string>, warnings: list<string>, error: ?string, design_hash: ?string, parts_by_state: array<string, list<string>>}
     *
     * @throws RuntimeException when a moto-design-v4 design is checked without the schema its run pinned
     */
    public static function evaluate(?array $response, string $projectId, string $promptVersion, array $dna, array $sourceIdentity, array $modelSheet, array $forbidden, array $schemaErrors, string $format = MotoContract::DESIGN_FORMAT, bool $assembled = false, ?string $rowsSchema = null): array
    {
        return ['format' => $format] + self::scored($response, $projectId, $promptVersion, $dna, $sourceIdentity, $modelSheet, $forbidden, $schemaErrors, $format, $assembled, $rowsSchema);
    }

    /**
     * Chỉ đọc lịch sử for every format before moto-design-v4: the panel still scores a stored design of those formats so its
     * history reads as before the cleanup; no run of them is written any more (DesignInputBuilder runs MotoDesign 4.x only).
     *
     * @param  ?array<string, mixed>  $response
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $sourceIdentity
     * @param  array<string, mixed>  $modelSheet
     * @param  list<string>  $forbidden
     * @param  list<string>  $schemaErrors
     * @return array{version: string, format: string, verdict: string, status: ?string, issues: list<string>, warnings: list<string>, error: ?string, design_hash: ?string, parts_by_state: array<string, list<string>>}
     */
    private static function scored(?array $response, string $projectId, string $promptVersion, array $dna, array $sourceIdentity, array $modelSheet, array $forbidden, array $schemaErrors, string $format, bool $assembled = false, ?string $rowsSchema = null): array
    {
        $themed = $format !== MotoContract::DESIGN_FORMAT;

        if ($response === null) {
            return self::result(self::UNSCORED, null, [], 'Phản hồi không đọc được JSON.');
        }

        if (($response['format'] ?? null) !== $format) {
            return self::result(self::UNSCORED, null, [], 'Lượt này ghim hợp đồng '.$format.' nhưng phản hồi khai format '.json_encode($response['format'] ?? null).' — sai hợp đồng, không dùng tiếp.');
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;
        // A schema error is an error of the JSON structure: a RULE failure.
        $issues = array_map(static fn (string $error): Finding => Finding::blocking('MotoDesignCheck.schema', "Schema: {$error}"), $schemaErrors);

        if ($status === 'fail') {
            $reasons = array_values(array_filter(array_map(static fn (mixed $flag): string => is_string($flag) ? rtrim(trim($flag), '.') : '', (array) ($response['flags'] ?? []))));

            return self::result(self::FAIL, $status, ['AI báo status fail — không tạo được hồ sơ thiết kế dùng được: '.($reasons !== [] ? implode('; ', $reasons) : 'không nêu lý do').'.', ...$issues]);
        }

        if (($response['project_id'] ?? null) !== $projectId) {
            $issues[] = Finding::blocking('MotoDesignCheck.scored.1', 'project_id không phải dự án này.');
        }

        if (($response['prompt_version'] ?? null) !== $promptVersion) {
            $issues[] = Finding::blocking('MotoDesignCheck.scored.2', 'prompt_version là '.json_encode($response['prompt_version'] ?? null, JSON_UNESCAPED_UNICODE)."; lượt chạy này dùng {$promptVersion}.");
        }

        if ($schemaErrors !== []) {
            return self::result(self::FAIL, $status, $issues);
        }

        $data = $response['data'];

        if ($format === MotoContract::DESIGN_FORMAT_V4) {
            return self::scoredRows($data, $status, $issues, $dna, $modelSheet, $rowsSchema ?? throw new RuntimeException('Kiểm bản '.MotoContract::DESIGN_FORMAT_V4.' cần schema MotoDesign mà lượt đã ghim.'));
        }

        if ($format === MotoContract::DESIGN_FORMAT_V3) {
            // The seven stages, their checkpoints and every moment that names one are ids the later steps look up: nothing below reads states a broken layout does not have.
            $layout = MotoDesignStates::layoutProblems($data);

            if ($layout !== []) {
                return self::result(self::FAIL, $status, [...$issues, ...$layout]);
            }
        }

        // The physical states as every later step reads them: a v3 design by its checkpoints, a legacy design as it is.
        $states = MotoDesignStates::normalize($response);
        $ids = self::ids($data);
        $geometry = self::geometryIssues($data, $ids);
        $warnings = $geometry['warnings'];
        $issues = [
            ...$issues,
            ...$ids['issues'],
            ...self::referenceIssues($states, $ids, $themed),
            ...self::dnaIssues($data, $dna, $assembled),
            ...($assembled ? self::inheritedIssues($data, $dna) : []),
            ...$geometry['issues'],
            ...self::configurationIssues($data, $ids, $themed),
            ...($themed ? self::storyIssues($data, $ids) : []),
            ...self::stateIssues($states, $ids),
            ...self::viewIssues($data, $ids, (array) ($modelSheet['cameras'] ?? [])),
            ...(isset($data['model_sheet']['final_prompt']) ? self::promptIssues($data, $modelSheet) : MotoSheetPrompt::composedProblems($data)),
        ];

        if ($status === 'partial') {
            $blocking = array_values(array_filter($data['source_issues'], static fn (array $issue): bool => $issue['blocking'] === true));
            $issues[] = Finding::requirement('MotoDesignCheck.scored.3', 'AI báo status partial — hồ sơ được lưu nhưng không render model sheet: '.implode('; ', array_map(static fn (array $issue): string => "{$issue['id']} {$issue['problem']}", $blocking)).'.');
        }

        return self::result($issues === [] ? self::PASS : self::FAIL, $status, $issues, null, CanonicalJson::hash($data), self::partsByState($states), $warnings);
    }

    /**
     * @param  array<string, mixed>  $data  the data of a moto-design-v4 design as MotoDesignAssembly::decodeV4() gives it
     * @param  list<mixed>  $issues  the findings of its envelope
     * @param  array<string, mixed>  $dna  the DNA the run pinned
     * @param  array<string, mixed>  $modelSheet  the pinned model-sheet presentation
     * @param  string  $rowsSchema  the schema the run pinned, such as MotoDesign 4.1.0
     * @return array{version: string, format: string, verdict: string, status: ?string, issues: list<string>, warnings: list<string>, error: ?string, design_hash: ?string, parts_by_state: array<string, list<string>>} the check of the finished motorcycle: what that schema declares of each field, column and of the whole design, the ids and every reference, the values fixed by the DNA and the pinned cameras, the numbers it relates and the model-sheet prompt it composes; a design without build states has no parts by state
     */
    private static function scoredRows(array $data, ?string $status, array $issues, array $dna, array $modelSheet, string $rowsSchema): array
    {
        $ids = self::ids($data);
        $geometry = self::geometryIssues($data, $ids);
        $issues = [
            ...$issues,
            ...$ids['issues'],
            ...self::rowsIssues($data, $status, $rowsSchema),
            ...self::referenceIssues($data, $ids),
            ...self::dnaIssues($data, $dna, true),
            ...self::inheritedIssues($data, $dna),
            ...$geometry['issues'],
            ...self::configurationIssues($data, $ids, true),
            ...self::viewIssues($data, $ids, (array) ($modelSheet['cameras'] ?? [])),
            ...MotoSheetPrompt::composedProblems($data),
        ];

        if ($status === 'partial') {
            $blocking = array_values(array_filter($data['source_issues'], static fn (array $issue): bool => $issue['blocking'] === true));
            $issues[] = Finding::requirement('MotoDesignCheck.scored.3', 'AI báo status partial — hồ sơ được lưu nhưng không render model sheet: '.implode('; ', array_map(static fn (array $issue): string => "{$issue['id']} {$issue['problem']}", $blocking)).'.');
        }

        return self::result($issues === [] ? self::PASS : self::FAIL, $status, $issues, null, CanonicalJson::hash($data), [], $geometry['warnings']);
    }

    /**
     * @param  array<string, mixed>  $data  the data of a moto-design-v4 design
     * @param  ?string  $status  the status the answer declares
     * @param  string  $rowsSchema  the schema the run pinned, which every rule names as its basis: MotoDesign 4.0.0 or 4.1.0, both declaring these rules
     * @return list<Finding> every value that breaks what that schema declares of its field, column or of the whole design, each with its path, the value it holds and the rule: id forms, allowed values, non-empty texts, coordinate ranges, specs and measures above 0, a value [] exactly when its basis is UNKNOWN, the specs and kinds of part every design has, the least number of each list, the side stand positions, the limits that cannot hold together, the three roles in order, a point outside the box of its own part, a wheel whose box misses the axle the coordinate system and the wheelbase put it on, the source issues the status declares, and any stage or checkpoint id
     */
    private static function rowsIssues(array $data, ?string $status, string $rowsSchema): array
    {
        $issues = [];
        $fail = static function (string $path, mixed $value, string $rule) use (&$issues, $rowsSchema): void {
            $issues[] = Finding::blocking('MotoDesignCheck.rowsIssues', "{$path} = ".json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).": {$rule} ({$rowsSchema}).");
        };
        $text = static function (string $path, mixed $value, bool $nullable = false) use ($fail): void {
            if (! ($nullable && $value === null) && (! is_string($value) || preg_match('/\S/u', $value) !== 1)) {
                $fail($path, $value, $nullable ? 'phải là [] hoặc chữ không rỗng' : 'phải là chữ không rỗng');
            }
        };
        $texts = static function (string $path, array $values) use ($text): void {
            foreach ($values as $index => $value) {
                $text("{$path}[{$index}]", $value);
            }
        };
        $enum = static function (string $path, mixed $value, string $enum) use ($fail): void {
            if (! in_array($value, self::ROWS_ENUMS[$enum], true)) {
                $fail($path, $value, 'phải là một trong '.implode(', ', self::ROWS_ENUMS[$enum]));
            }
        };
        $id = static function (string $path, mixed $value, string ...$kinds) use ($fail): void {
            foreach ($kinds as $kind) {
                if (is_string($value) && preg_match(self::ROWS_IDS[$kind], $value) === 1) {
                    return;
                }
            }

            $fail($path, $value, 'phải có dạng id '.implode(' hoặc ', $kinds));
        };
        $idList = static function (string $path, array $values, array $kinds, bool $unique = false) use ($id, $fail): void {
            foreach ($values as $index => $value) {
                $id("{$path}[{$index}]", $value, ...$kinds);
            }

            if ($unique && count($values) !== count(array_unique($values, SORT_REGULAR))) {
                $fail($path, $values, 'không được lặp phần tử');
            }
        };
        $least = static function (string $path, array $values, int $min, ?int $max = null) use ($fail): void {
            if (count($values) < $min || ($max !== null && count($values) > $max)) {
                $fail("{$path} (số mục)", count($values), match (true) {
                    $max === null => "phải có ít nhất {$min} mục",
                    $max === $min => "phải có đúng {$min} mục",
                    default => "phải có {$min}–{$max} mục",
                });
            }
        };
        $coordinate = static function (string $path, mixed $value, string $axis) use ($fail): void {
            [$min, $max] = self::ROWS_RANGES[$axis];

            if ((! is_int($value) && ! is_float($value)) || $value < $min || $value > $max) {
                $fail($path, $value, "{$axis} phải trong khoảng {$min} đến {$max} mm");
            }
        };
        $point = static function (string $path, array $point) use ($coordinate): void {
            foreach (array_keys(self::ROWS_RANGES) as $axis) {
                if (array_key_exists($axis, $point)) {
                    $coordinate("{$path}.{$axis}", $point[$axis], $axis);
                }
            }
        };
        $measured = static function (string $path, array $spec, string $basis) use ($enum, $fail, $text): void {
            $enum("{$path}.basis", $spec['basis'] ?? null, $basis);
            $value = $spec['value'] ?? null;

            if ((($spec['basis'] ?? null) === 'UNKNOWN') !== ($value === null)) {
                $fail("{$path}.value", $value, 'là [] khi và chỉ khi basis là UNKNOWN');
            } elseif ($value !== null && $basis === 'tyre_basis') {
                $text("{$path}.value", $value);
            } elseif ($value !== null && ((! is_int($value) && ! is_float($value)) || $value <= 0)) {
                $fail("{$path}.value", $value, 'phải là số lớn hơn 0');
            }
        };

        $motorcycle = $data['motorcycle'];
        $text('motorcycle.name', $motorcycle['name']);

        if (is_string($motorcycle['name']) && (mb_strlen($motorcycle['name']) < 2 || mb_strlen($motorcycle['name']) > 30)) {
            $fail('motorcycle.name', $motorcycle['name'], 'phải dài 2 đến 30 ký tự');
        }

        foreach (['concept', 'symmetry', 'silhouette', 'engineering_notes'] as $key) {
            $text("motorcycle.{$key}", $motorcycle[$key]);
        }

        $text('motorcycle.base.engine', $motorcycle['base']['engine']);

        foreach ($motorcycle['departures'] as $departure) {
            $least("motorcycle.departures {$departure['departure']}.refs", $departure['refs'], 1);
            $text("motorcycle.departures {$departure['departure']}.note", $departure['note']);
        }

        $moments = $motorcycle['signature_moments'];
        $least('motorcycle.signature_moments', $moments, 2, 4);

        if (! in_array(true, array_column($moments, 'hero'), true)) {
            $fail('motorcycle.signature_moments hero', array_column($moments, 'hero'), 'phải có một moment hero true');
        }

        foreach ($moments as $index => $moment) {
            $at = "motorcycle.signature_moments[{$index}]";
            $id("{$at}.id", $moment['id'], 'moment');
            $text("{$at}.description", $moment['description']);
            $text("{$at}.time_light", $moment['time_light'], true);
            $idList("{$at}.parts", $moment['parts'], ['part']);
            $idList("{$at}.configurations", $moment['configurations'], ['configuration']);
            $idList("{$at}.limits", $moment['limits'], ['limit']);
        }

        $specs = $motorcycle['specs'];

        foreach (array_diff(self::ROWS_REQUIRED_SPECS, array_keys($specs)) as $key) {
            $fail("motorcycle.specs.{$key}", null, 'thiếu hàng spec — mọi thiết kế ghi thông số này');
        }

        foreach (array_diff_key($specs, ['justifications' => true]) as $key => $spec) {
            $measured("motorcycle.specs.{$key}", $spec, in_array($key, ['front_tyre', 'rear_tyre'], true) ? 'tyre_basis' : 'spec_basis');
        }

        foreach ((array) ($specs['justifications'] ?? []) as $key => $justification) {
            if (! in_array($key, self::ROWS_SPECS, true)) {
                $fail("motorcycle.specs.justifications.{$key}", $key, 'key phải là một spec: '.implode(', ', self::ROWS_SPECS));
            }

            $text("motorcycle.specs.justifications.{$key}", $justification);
        }

        $least('motorcycle.profile_curve', $motorcycle['profile_curve'], 12);

        foreach ($motorcycle['profile_curve'] as $index => $values) {
            $coordinate("motorcycle.profile_curve[{$index}].x", $values[0], 'x');
            $coordinate("motorcycle.profile_curve[{$index}].z", $values[1], 'z');
            $previousX = $index > 0 ? $motorcycle['profile_curve'][$index - 1][0] : null;

            if ($previousX !== null && $values[0] <= $previousX) {
                $fail("motorcycle.profile_curve[{$index}].x", $values[0], "x phải tăng dần — lớn hơn x của điểm trước ({$previousX})");
            }
        }

        $least('motorcycle.palette', $motorcycle['palette'], 1);

        foreach ($motorcycle['palette'] as $index => $color) {
            $at = "motorcycle.palette[{$index}]";
            $id("{$at}.id", $color['id'], 'color');
            $enum("{$at}.role", $color['role'], 'color_role');
            $id("{$at}.hex", $color['hex'], 'hex');

            foreach (['name', 'finish', 'applied_to'] as $key) {
                $text("{$at}.{$key}", $color[$key]);
            }
        }

        $least('motorcycle.materials', $motorcycle['materials'], 2);

        foreach ($motorcycle['materials'] as $index => $material) {
            $texts("motorcycle.materials[{$index}]", array_values($material));
        }

        foreach ($motorcycle['markings'] as $index => $marking) {
            $at = "motorcycle.markings[{$index}]";
            $id("{$at}.part", $marking['part'], 'part');
            $enum("{$at}.kind", $marking['kind'], 'marking');
            $idList("{$at}.color_ids", $marking['color_ids'], ['color'], true);

            foreach (['description', 'technique', 'placement', 'coverage'] as $key) {
                $text("{$at}.{$key}", $marking[$key]);
            }
        }

        $text('motorcycle.lighting_signature.text', $motorcycle['lighting_signature']['text']);
        $least('motorcycle.lighting_signature.sources', $motorcycle['lighting_signature']['sources'], 1);
        $idList('motorcycle.lighting_signature.sources', $motorcycle['lighting_signature']['sources'], ['light'], true);

        $roles = array_column($data['participant_roles'], 'id');

        if ($roles !== array_keys(MotoDesignAssembly::ROLES_V4)) {
            $fail('participant_roles', $roles, 'phải đúng '.implode(', ', array_keys(MotoDesignAssembly::ROLES_V4)).' theo thứ tự');
        }

        foreach ($data['participant_roles'] as $role) {
            $text("participant_roles {$role['id']}.description", $role['description']);
        }

        $parts = $data['parts'];
        $least('parts', $parts, 18);

        foreach (self::ROWS_PRESENT_KINDS as $kind) {
            if (array_filter($parts, static fn (array $part): bool => $part['kind'] === $kind && $part['present'] === true) === []) {
                $fail('parts kind', $kind, 'thiếu bộ phận loại này có present true — mọi thiết kế có nó');
            }
        }

        foreach (self::ROWS_DECLARED_KINDS as $kind) {
            if (array_filter($parts, static fn (array $part): bool => $part['kind'] === $kind) === []) {
                $fail('parts kind', $kind, 'thiếu bộ phận loại này — mọi thiết kế khai nó, có mặt hoặc present false');
            }
        }

        $wheelbase = $specs['wheelbase']['value'] ?? null;

        foreach ($parts as $index => $part) {
            $at = 'parts '.(is_string($part['id']) ? $part['id'] : "[{$index}]");
            $box = $part['extent'];
            $id("{$at}.id", $part['id'], 'part');
            $enum("{$at}.kind", $part['kind'], 'part_kind');
            $enum("{$at}.origin", $part['origin'], 'origin');
            $text("{$at}.name", $part['name']);
            $text("{$at}.description", $part['description']);

            if ($part['parent'] !== null) {
                $id("{$at}.parent", $part['parent'], 'part');
            }

            if ($part['present'] && ! is_array($box)) {
                $fail("{$at}.extent", $box, 'bộ phận có mặt (present true) phải có extent 6 số');
            }

            if (! $part['present']) {
                foreach (['extent' => $box, 'configurations' => $part['configurations'], 'lighting' => $part['lighting']] as $key => $value) {
                    if ($value !== null && $value !== []) {
                        $fail("{$at}.{$key}", $value, 'bộ phận không có mặt (present false) không có '.$key);
                    }
                }
            }

            if (is_array($box)) {
                foreach (['x_from' => 'x', 'x_to' => 'x', 'y_min' => 'y', 'y_max' => 'y', 'z_min' => 'z', 'z_max' => 'z'] as $key => $axis) {
                    $coordinate("{$at}.extent.{$key}", $box[$key], $axis);
                }
            }

            if ($part['kind'] === 'side_stand' && $part['present']) {
                $names = array_column($part['configurations'], 'name');
                sort($names);

                if ($names !== ['down', 'up']) {
                    $fail("{$at}.configurations", array_column($part['configurations'], 'name'), 'chân chống có mặt có đúng hai configuration tên up và down');
                }
            }

            $defaults = array_column($part['configurations'], 'default');

            if ($part['configurations'] !== [] && count(array_keys($defaults, true, true)) !== 1) {
                $fail("{$at}.configurations default", $defaults, 'phải có đúng một configuration default true');
            }

            foreach ($part['configurations'] as $configuration) {
                $id("{$at}.configurations.id", $configuration['id'], 'configuration');
                $text("{$at}.configurations {$configuration['id']}.name", $configuration['name']);
                $text("{$at}.configurations {$configuration['id']}.description", $configuration['description']);
            }

            foreach ($part['lighting'] as $light) {
                $id("{$at}.lighting.id", $light['id'], 'light');

                foreach (['source', 'position', 'serves'] as $key) {
                    $text("{$at}.lighting {$light['id']}.{$key}", $light[$key]);
                }
            }

            foreach ($part['faces'] as $face) {
                $enum("{$at}.faces.facing", $face['facing'], 'facing');
                $text("{$at}.faces {$face['facing']}.description", $face['description']);
            }

            foreach ($part['surfaces'] as $surface) {
                $text("{$at}.surfaces.element", $surface['element']);
                $text("{$at}.surfaces.material", $surface['material']);
                $text("{$at}.surfaces.finish", $surface['finish']);

                if ($surface['color_id'] !== null) {
                    $id("{$at}.surfaces.color_id", $surface['color_id'], 'color');
                }
            }

            foreach ($part['relations'] as $relation) {
                $enum("{$at}.relations.type", $relation['type'], 'relation');
                $id("{$at}.relations.target", $relation['target'], 'part');
                $text("{$at}.relations.note", $relation['note']);
            }

            foreach ($part['elements'] as $element) {
                if ($element['count'] < 1) {
                    $fail("{$at}.elements.count", $element['count'], 'phải là số nguyên từ 1');
                }

                $text("{$at}.elements.element", $element['element']);
                $text("{$at}.elements.arrangement", $element['arrangement']);
                $text("{$at}.elements.size", $element['size'], true);
            }

            foreach ($part['points'] as $key => $value) {
                $id("{$at}.points key", (string) $key, 'snake');
                $point("{$at}.points.{$key}", $value);

                if (is_array($box) && ($value['x'] < $box['x_from'] || $value['x'] > $box['x_to'] || $value['z'] < $box['z_min'] || $value['z'] > $box['z_max'] || (isset($value['y']) && ($value['y'] < $box['y_min'] || $value['y'] > $box['y_max'])))) {
                    $fail("{$at}.points.{$key}", $value, 'điểm của bộ phận phải nằm trong extent của chính nó');
                }
            }

            if ($part['present'] && is_array($box) && $part['kind'] === 'front_wheel' && ($box['x_from'] > 0 || $box['x_to'] < 0)) {
                $fail("{$at}.extent x", [$box['x_from'], $box['x_to']], 'bánh trước phải chứa trục trước x = 0 (gốc toạ độ)');
            }

            if ($part['present'] && is_array($box) && $part['kind'] === 'rear_wheel' && (is_int($wheelbase) || is_float($wheelbase)) && ($box['x_from'] > $wheelbase || $box['x_to'] < $wheelbase)) {
                $fail("{$at}.extent x", [$box['x_from'], $box['x_to']], "bánh sau phải chứa trục sau x = wheelbase {$wheelbase}");
            }

            if ($part['present'] && in_array($part['kind'], ['front_wheel', 'rear_wheel'], true)) {
                $axle = $part['points']['axle'] ?? null;
                $axleX = $part['kind'] === 'front_wheel' ? 0 : $wheelbase;

                if ($axle === null) {
                    $fail("{$at}.points.axle", null, 'bánh xe có mặt phải có điểm axle (tâm trục bánh)');
                } elseif ((is_int($axleX) || is_float($axleX)) && ($axle['x'] ?? null) != $axleX) {
                    $fail("{$at}.points.axle.x", $axle['x'] ?? null, $part['kind'] === 'front_wheel' ? 'trục bánh trước ở x = 0 (gốc toạ độ)' : "trục bánh sau ở x = wheelbase {$wheelbase}");
                }

                if (is_array($box) && $box['z_min'] != 0) {
                    $fail("{$at}.extent.z_min", $box['z_min'], 'hộp của bánh xe (gồm lốp) bắt đầu ở z = 0 (mặt đất)');
                }
            }
        }

        $seatHeight = $specs['seat_height']['value'] ?? null;
        $seatZ = $data['rider_interface']['seat_point']['z'] ?? null;

        if ($seatHeight != $seatZ || $seatHeight === null) {
            $fail('motorcycle.specs.seat_height.value', $seatHeight, "seat_height = z của rider_interface.seat_point ({$seatZ})");
        }

        $clearedParts = array_filter($parts, static fn (array $part): bool => $part['present'] && is_array($part['extent']) && ! in_array($part['kind'], ['front_wheel', 'rear_wheel', 'side_stand'], true));
        $groundClearance = $specs['ground_clearance']['value'] ?? null;

        if ($clearedParts !== []) {
            $lowest = min(array_map(static fn (array $part): int|float => $part['extent']['z_min'], $clearedParts));

            if ($groundClearance != $lowest || $groundClearance === null) {
                $fail('motorcycle.specs.ground_clearance.value', $groundClearance, "ground_clearance = z_min thấp nhất của bộ phận có mặt trừ bánh xe và chân chống ({$lowest})");
            }
        }

        $least('systems', $data['systems'], 6);

        foreach ($data['systems'] as $system) {
            $at = "systems {$system['id']}";
            $id("{$at}.id", $system['id'], 'system');
            $enum("{$at}.kind", $system['kind'], 'system');

            foreach (['name', 'function', 'service_access'] as $key) {
                $text("{$at}.{$key}", $system[$key]);
            }

            $least("{$at}.parts", $system['parts'], 1);
            $idList("{$at}.parts", $system['parts'], ['part'], true);

            foreach ($system['lines'] as $line) {
                $id("{$at}.lines.id", $line['id'], 'line');
                $enum("{$at}.lines {$line['id']}.kind", $line['kind'], 'line');
                $enum("{$at}.lines {$line['id']}.exposure", $line['exposure'], 'exposure');
                $id("{$at}.lines {$line['id']}.from", $line['from'], 'part', 'connection');
                $id("{$at}.lines {$line['id']}.to", $line['to'], 'part', 'connection');
                $text("{$at}.lines {$line['id']}.function", $line['function']);
                $text("{$at}.lines {$line['id']}.routing", $line['routing']);
            }
        }

        $interface = $data['rider_interface'];
        $text('rider_interface.riding_position', $interface['riding_position']);
        $text('rider_interface.controls_use', $interface['controls_use']);
        $text('rider_interface.clearances.heat', $interface['clearances']['heat']);
        $least('rider_interface.contact_points', $interface['contact_points'], 3);

        foreach ($interface['contact_points'] as $index => $contact) {
            $id("rider_interface.contact_points[{$index}].part", $contact['part'], 'part');
            $enum("rider_interface.contact_points[{$index}].contact", $contact['contact'], 'contact');
            $text("rider_interface.contact_points[{$index}].description", $contact['description']);
        }

        if ($interface['passenger']['allowed'] === false && $interface['passenger']['parts'] !== []) {
            $fail('rider_interface.passenger.parts', $interface['passenger']['parts'], 'là [] khi passenger_allowed false');
        }

        $idList('rider_interface.passenger.parts', $interface['passenger']['parts'], ['part']);

        foreach (['lean_angle_left', 'lean_angle_right', 'steering_lock'] as $key) {
            $measured("rider_interface.clearances.{$key}", $interface['clearances'][$key], 'spec_basis');
        }

        $riderPoints = [
            'seat_point' => [$interface['seat_point'], null, ['seat']],
            'grip_points.left' => [$interface['grip_points']['left'], 'left', ['handlebar', 'hand_controls']],
            'grip_points.right' => [$interface['grip_points']['right'], 'right', ['handlebar', 'hand_controls']],
            'peg_points.left' => [$interface['peg_points']['left'], 'left', ['foot_controls']],
            'peg_points.right' => [$interface['peg_points']['right'], 'right', ['foot_controls']],
        ];

        foreach ($riderPoints as $path => [$value, $side, $kinds]) {
            $point("rider_interface.{$path}", $value);
            $y = $value['y'] ?? null;

            if ($side === 'left' && ! ((is_int($y) || is_float($y)) && $y > 0)) {
                $fail("rider_interface.{$path}.y", $y, 'điểm bên trái có y lớn hơn 0');
            }

            if ($side === 'right' && ! ((is_int($y) || is_float($y)) && $y < 0)) {
                $fail("rider_interface.{$path}.y", $y, 'điểm bên phải có y nhỏ hơn 0');
            }

            $holders = array_filter($parts, static fn (array $part): bool => $part['present'] && in_array($part['kind'], $kinds, true) && is_array($part['extent'])
                && $value['x'] >= $part['extent']['x_from'] && $value['x'] <= $part['extent']['x_to']
                && $value['z'] >= $part['extent']['z_min'] && $value['z'] <= $part['extent']['z_max']
                && ($y === null || ($y >= $part['extent']['y_min'] && $y <= $part['extent']['y_max'])));

            if ($holders === []) {
                $fail("rider_interface.{$path}", $value, 'phải nằm trong extent của một bộ phận có mặt loại '.implode(' hoặc ', $kinds));
            }
        }

        $least('connections', $data['connections'], 6);

        foreach ($data['connections'] as $connection) {
            $at = "connections {$connection['id']}";
            $id("{$at}.id", $connection['id'], 'connection');
            $enum("{$at}.kind", $connection['kind'], 'connection');
            $least("{$at}.between", $connection['between'], 2, 2);
            $idList("{$at}.between", $connection['between'], ['part']);
            $point("{$at}.point", $connection['point']);
            $text("{$at}.description", $connection['description']);
        }

        foreach ($data['features'] as $feature) {
            $at = "features {$feature['id']}";

            foreach (['purpose', 'principle', 'visible_expression'] as $key) {
                $text("{$at}.{$key}", $feature[$key]);
            }

            $text("{$at}.effect", $feature['effect'], true);
            $least("{$at}.parts", $feature['parts'], 1);
            $idList("{$at}.parts", $feature['parts'], ['part']);
            $texts("{$at}.use_sequence", $feature['use_sequence']);
            $texts("{$at}.risks", $feature['risks']);

            foreach ($feature['modes'] as $mode) {
                $id("{$at}.modes.id", $mode['id'], 'mode');
                $text("{$at}.modes {$mode['id']}.name", $mode['name']);
                $text("{$at}.modes {$mode['id']}.effect", $mode['effect'], true);
                $least("{$at}.modes {$mode['id']}.configurations", $mode['configurations'], 1);
                $idList("{$at}.modes {$mode['id']}.configurations", $mode['configurations'], ['configuration']);
            }

            foreach ($feature['measures'] as $key => $measure) {
                $id("{$at}.measures key", (string) $key, 'snake');
                $enum("{$at}.measures.{$key}.unit", $measure['unit'], 'measure_unit');
                $enum("{$at}.measures.{$key}.basis", $measure['basis'], 'measure_basis');

                if ($measure['value'] <= 0) {
                    $fail("{$at}.measures.{$key}.value", $measure['value'], 'phải là số lớn hơn 0');
                }
            }
        }

        foreach ($data['operational_limits'] as $limit) {
            $at = "operational_limits {$limit['id']}";
            $id("{$at}.id", $limit['id'], 'limit');
            $id("{$at}.feature", $limit['feature'], 'snake');
            $enum("{$at}.applies_to.kind", $limit['applies_to']['kind'], 'applies_to');
            $text("{$at}.otherwise", $limit['otherwise']);
            $text("{$at}.basis", $limit['basis']);
            $idList("{$at}.procedures", $limit['procedures'], ['snake']);
            $idList("{$at}.governs", $limit['governs'], ['configuration']);
            $idList("{$at}.otherwise_configurations", $limit['otherwise_configurations'], ['configuration']);

            if ($limit['applies_to']['kind'] === 'activity') {
                if ($limit['applies_to']['id'] !== null || $limit['governs'] !== []) {
                    $fail("{$at}.applies_to", ['id' => $limit['applies_to']['id'], 'governs' => $limit['governs']], 'giới hạn của một activity không có applies_to_id ([] ở 4.0.0, null ở 4.1.0) và có governs []');
                }
            } elseif (in_array($limit['applies_to']['kind'], ['feature', 'part', 'system'], true)) {
                $id("{$at}.applies_to.id", $limit['applies_to']['id'], $limit['applies_to']['kind']);
            }

            foreach ($limit['requires'] as $index => $required) {
                $enum("{$at}.requires[{$index}]", $required, 'requires');
            }

            if (count($limit['requires']) !== count(array_unique($limit['requires']))) {
                $fail("{$at}.requires", $limit['requires'], 'không được lặp phần tử');
            }

            if (in_array('engine_off', $limit['requires'], true) && in_array('engine_running', $limit['requires'], true)) {
                $fail("{$at}.requires", $limit['requires'], 'engine_off và engine_running không cùng đúng được');
            }

            if ($limit['static_display'] && in_array('engine_running', $limit['requires'], true)) {
                $fail("{$at}.static_display", $limit['requires'], 'giới hạn static_display true không cần engine_running');
            }

            foreach ($limit['conditions'] as $index => $condition) {
                $enum("{$at}.conditions[{$index}].quantity", $condition['quantity'], 'quantity');
                $enum("{$at}.conditions[{$index}].comparator", $condition['comparator'], 'comparator');

                if ($condition['value'] < 0 || ($condition['comparator'] === '<' && $condition['value'] <= 0)) {
                    $fail("{$at}.conditions[{$index}].value", $condition['value'], 'không nhỏ hơn 0, và lớn hơn 0 khi comparator là <');
                }
            }
        }

        $least('identity_rules', $data['identity_rules'], 1);

        foreach ($data['identity_rules'] as $rule) {
            $at = "identity_rules {$rule['id']}";
            $id("{$at}.id", $rule['id'], 'rule');
            $enum("{$at}.kind", $rule['kind'], 'rule');
            $text("{$at}.description", $rule['description']);
            $least("{$at}.scope", $rule['scope'], 1);
            $idList("{$at}.scope", array_values(array_diff($rule['scope'], ['MOTORCYCLE'])), ['part']);
            $idList("{$at}.refs", $rule['refs'], ['part', 'feature', 'system'], true);

            if (count($rule['scope']) !== count(array_unique($rule['scope']))) {
                $fail("{$at}.scope", $rule['scope'], 'không được lặp phần tử');
            }

            if (is_string($rule['description']) && (mb_strlen($rule['description']) > 240 || preg_match('/^(?:do not|no|not)\b/i', $rule['description']) === 1)) {
                $fail("{$at}.description", $rule['description'], 'dài tối đa 240 ký tự và không mở đầu bằng Do not, No hoặc Not');
            }
        }

        foreach ($data['source_issues'] as $issue) {
            $at = "source_issues {$issue['id']}";
            $id("{$at}.id", $issue['id'], 'issue');
            $text("{$at}.problem", $issue['problem']);
            $text("{$at}.impact", $issue['impact']);
            $least("{$at}.paths", $issue['paths'], 1);
        }

        $blocking = array_filter($data['source_issues'], static fn (array $issue): bool => $issue['blocking'] === true);

        if (($status === 'ok' && $blocking !== []) || ($status === 'partial' && $blocking === [])) {
            $fail('status', $status, 'ok khi không có source issue blocking, partial khi có ít nhất một');
        }

        $sheet = $data['model_sheet'];
        $idList('model_sheet.display_configuration', $sheet['display_configuration'], ['configuration'], true);

        foreach ($sheet['views'] as $view) {
            $text("model_sheet.views {$view['id']}.target", $view['target']);
            $idList("model_sheet.views {$view['id']}.issues", $view['issues'], ['issue']);

            foreach (['visible', 'partial', 'uncertain'] as $key) {
                if (count($view[$key]) !== count(array_unique($view[$key]))) {
                    $fail("model_sheet.views {$view['id']}.{$key}", $view[$key], 'không được lặp phần tử');
                }
            }
        }

        foreach (self::progressIds($data, 'data') as $path => $value) {
            $fail($path, $value, 'thiết kế xe hoàn chỉnh không có id giai đoạn hay checkpoint (BS…)');
        }

        return $issues;
    }

    /**
     * @return array<string, string> every text of the value, and every key, that holds a stage or checkpoint id, by its path
     */
    private static function progressIds(mixed $value, string $path): array
    {
        if (is_string($value)) {
            return preg_match(self::PROGRESS_ID, $value) === 1 ? [$path => $value] : [];
        }

        if (! is_array($value)) {
            return [];
        }

        $found = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::PROGRESS_ID, $key) === 1) {
                $found["{$path}.{$key} (key)"] = $key;
            }

            $found += self::progressIds($item, "{$path}.{$key}");
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $data  a design record that matches the schema, as MotoDesignStates::normalize() gives it
     * @return array<string, list<string>> each physical state => the ids of the parts present in it: BS06–BS12 for a legacy design, each checkpoint for a design of moto-design-v3
     */
    public static function partsByState(array $data): array
    {
        $parts = array_column($data['parts'], null, 'id');
        $layout = MotoDesignStates::of($data);
        $order = $layout->order();
        $present = [];

        foreach ($layout->physical() as $state) {
            $present[$state] = array_fill_keys(array_keys(array_filter($parts, static fn (array $part): bool => self::exists($part, $state, $order))), true);
        }

        foreach ($data['build_states'] as $buildState) {
            if (! isset($present[$buildState['id']])) {
                continue;
            }

            foreach ($buildState['exceptions'] as $exception) {
                if ($exception['presence'] === 'removed') {
                    unset($present[$buildState['id']][$exception['part']]);
                } else {
                    $present[$buildState['id']][$exception['part']] = true;
                }
            }
        }

        return array_map(static fn (array $ids): array => array_keys($ids), $present);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{issues: list<string>, parts: array<string, array<string, mixed>>, configurations: array<string, string>, lights: array<string, string>, systems: array<string, true>, lines: array<string, true>, connections: array<string, true>, features: array<string, array<string, mixed>>, modes: array<string, array<string, mixed>>, limits: array<string, array<string, mixed>>, colors: array<string, true>, rules: array<string, true>, source_issues: array<string, true>}
     */
    private static function ids(array $data): array
    {
        $issues = [];
        $seen = [];
        $add = static function (string $kind, string $id) use (&$seen, &$issues): void {
            if (isset($seen[$kind][$id])) {
                $issues[] = Finding::requirement('MotoDesignCheck.ids.1', "{$kind} {$id} khai trùng ID.");
            }

            $seen[$kind][$id] = true;
        };
        $parts = [];
        $configurations = [];
        $lights = [];

        foreach ($data['parts'] as $part) {
            $add('part', $part['id']);
            $parts[$part['id']] = $part;

            foreach ($part['configurations'] as $configuration) {
                $add('configuration', $configuration['id']);
                $configurations[$configuration['id']] = $part['id'];
            }

            foreach ($part['lighting'] as $light) {
                $add('light', $light['id']);
                $lights[$light['id']] = $part['id'];
            }
        }

        $lines = [];

        foreach ($data['systems'] as $system) {
            $add('system', $system['id']);

            foreach ($system['lines'] as $line) {
                $add('line', $line['id']);
                $lines[$line['id']] = true;

                if (! str_starts_with($line['id'], $system['id'].'-')) {
                    $issues[] = Finding::requirement('MotoDesignCheck.ids.2', "line {$line['id']} không thuộc hệ {$system['id']} theo tiền tố ID.");
                }
            }
        }

        foreach ($data['connections'] as $connection) {
            $add('connection', $connection['id']);
        }

        $limits = [];

        foreach ($data['operational_limits'] as $limit) {
            $add('limit', $limit['id']);
            $limits[$limit['id']] = $limit;
        }

        $features = [];
        $modes = [];

        foreach ($data['features'] as $feature) {
            $add('feature', $feature['id']);
            $features[$feature['id']] = $feature;

            foreach ($feature['modes'] as $mode) {
                $add('mode', $mode['id']);
                $modes[$mode['id']] = $mode;

                if (! str_starts_with($mode['id'], $feature['id'].'-')) {
                    $issues[] = Finding::requirement('MotoDesignCheck.ids.3', "mode {$mode['id']} không thuộc {$feature['id']} theo tiền tố ID.");
                }
            }
        }

        foreach ($data['motorcycle']['signature_moments'] as $moment) {
            $add('moment', $moment['id']);
        }

        foreach ($data['motorcycle']['palette'] as $color) {
            $add('color', $color['id']);
        }

        foreach ($data['identity_rules'] as $rule) {
            $add('rule', $rule['id']);
        }

        foreach ($data['source_issues'] as $issue) {
            $add('source issue', $issue['id']);
        }

        foreach ($configurations + $lights as $id => $partId) {
            if (! str_starts_with($id, $partId.'-')) {
                $issues[] = Finding::requirement('MotoDesignCheck.ids.4', "{$id} khai ở {$partId} nhưng tiền tố ID là bộ phận khác.");
            }
        }

        return [
            'issues' => $issues,
            'parts' => $parts,
            'configurations' => $configurations,
            'lights' => $lights,
            'systems' => $seen['system'] ?? [],
            'lines' => $lines,
            'connections' => $seen['connection'] ?? [],
            'features' => $features,
            'modes' => $modes,
            'limits' => $limits,
            'colors' => $seen['color'] ?? [],
            'rules' => $seen['rule'] ?? [],
            'source_issues' => $seen['source issue'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @param  bool  $themed  the record is themed: the refs of its build states follow MotoDesignRefs, by kind and by the list of that kind
     * @return list<string>
     */
    private static function referenceIssues(array $data, array $ids, bool $themed = false): array
    {
        $issues = [];
        $known = [
            'part' => $ids['parts'],
            'configuration' => $ids['configurations'],
            'light' => $ids['lights'],
            'system' => $ids['systems'],
            'line' => $ids['lines'],
            'connection' => $ids['connections'],
            'feature' => $ids['features'],
            'limit' => $ids['limits'],
            'color' => $ids['colors'],
            'rule' => $ids['rules'],
            'source issue' => $ids['source_issues'],
        ];
        $kindOf = static fn (string $id): string => match (true) {
            preg_match('/^P\d{2,3}-K\d{2}$/', $id) === 1 => 'configuration',
            preg_match('/^P\d{2,3}-L\d{2}$/', $id) === 1 => 'light',
            preg_match('/^P\d{2,3}$/', $id) === 1 => 'part',
            preg_match('/^S\d{2}-W\d{2}$/', $id) === 1 => 'line',
            preg_match('/^S\d{2}$/', $id) === 1 => 'system',
            preg_match('/^J\d{2,3}$/', $id) === 1 => 'connection',
            preg_match('/^F[1-3]$/', $id) === 1 => 'feature',
            preg_match('/^L\d{2,3}$/', $id) === 1 => 'limit',
            preg_match('/^C[1-9]\d*$/', $id) === 1 => 'color',
            preg_match('/^SI\d{2,3}$/', $id) === 1 => 'source issue',
            default => 'rule',
        };
        $check = static function (string $path, mixed $refs, bool $present = false) use (&$issues, $known, $kindOf, $ids): void {
            foreach (is_array($refs) ? $refs : [$refs] as $ref) {
                if (! is_string($ref)) {
                    continue;
                }

                if (! isset($known[$kindOf($ref)][$ref])) {
                    $issues[] = Finding::requirement('MotoDesignCheck.referenceIssues.1', "{$path}: {$ref} không có trong hồ sơ.");
                } elseif ($present && isset($ids['parts'][$ref]) && ! $ids['parts'][$ref]['present']) {
                    $issues[] = Finding::requirement('MotoDesignCheck.referenceIssues.2', "{$path}: {$ref} là bộ phận không có trên xe (present false).");
                }
            }
        };

        foreach ($data['parts'] as $part) {
            $check("{$part['id']}.parent", $part['parent']);
            $check("{$part['id']}.relations", array_column($part['relations'], 'target'));
            $check("{$part['id']}.surfaces", array_column($part['surfaces'], 'color_id'));

            if ($part['parent'] === $part['id']) {
                $issues[] = Finding::requirement('MotoDesignCheck.referenceIssues.3', "{$part['id']}.parent: bộ phận không thể là cha của chính nó.");
            }
        }

        foreach ($data['systems'] as $system) {
            $check("{$system['id']}.parts", $system['parts'], true);

            foreach ($system['lines'] as $line) {
                $check("{$line['id']}.from", $line['from']);
                $check("{$line['id']}.to", $line['to']);
            }
        }

        foreach ($data['connections'] as $connection) {
            $check("{$connection['id']}.between", $connection['between'], true);

            if ($connection['between'][0] === $connection['between'][1]) {
                $issues[] = Finding::requirement('MotoDesignCheck.referenceIssues.4', "{$connection['id']}.between: nối một bộ phận với chính nó.");
            }
        }

        foreach ($data['features'] as $feature) {
            $check("{$feature['id']}.parts", $feature['parts']);

            foreach ($feature['modes'] as $mode) {
                $check("{$mode['id']}.configurations", $mode['configurations']);
            }
        }

        foreach ($data['operational_limits'] as $limit) {
            $check("{$limit['id']}.applies_to", $limit['applies_to']['id']);
            $check("{$limit['id']}.governs", $limit['governs']);
            $check("{$limit['id']}.otherwise_configurations", $limit['otherwise_configurations']);
        }

        $motorcycle = $data['motorcycle'];

        foreach ($motorcycle['departures'] as $departure) {
            $check("motorcycle.departures.{$departure['departure']}", $departure['refs']);
        }

        foreach ($motorcycle['signature_moments'] as $moment) {
            $check("{$moment['id']}.parts", $moment['parts'], true);
            $check("{$moment['id']}.configurations", $moment['configurations']);
            $check("{$moment['id']}.limits", $moment['limits']);
        }

        $check('motorcycle.lighting_signature.sources', $motorcycle['lighting_signature']['sources']);
        $check('motorcycle.markings', array_column($motorcycle['markings'], 'part'));
        $check('rider_interface.contact_points', array_column($data['rider_interface']['contact_points'], 'part'));
        $check('rider_interface.passenger.parts', $data['rider_interface']['passenger']['parts']);

        if ($themed) {
            // A story ref is an id the next steps look up in the design.
            $issues = [...$issues, ...Finding::each(MotoCheckRules::USE, 'MotoDesignRefs.storyRefProblems', array_column(MotoDesignRefs::storyRefProblems(self::told($data)), 'message'))];
        }

        foreach ($data['build_states'] ?? [] as $state) {
            if (! $themed) {
                $check("{$state['id']}.refs", $state['refs'] ?? []);
            }

            $check("{$state['id']}.in_progress", array_column($state['in_progress'] ?? [], 'part'));
            $check("{$state['id']}.exceptions", array_column($state['exceptions'] ?? [], 'part'));
            $check("{$state['id']}.exceptions.configuration", array_column($state['exceptions'] ?? [], 'configuration'));
        }

        foreach ($data['identity_rules'] as $rule) {
            $check("{$rule['id']}.scope", array_values(array_diff($rule['scope'], ['MOTORCYCLE'])));
            $check("{$rule['id']}.refs", $rule['refs']);
        }

        $sheet = $data['model_sheet'];
        $check('model_sheet.display_configuration', $sheet['display_configuration']);

        foreach ($sheet['views'] as $view) {
            $check("{$view['id']}.visible", [...$view['visible'], ...$view['partial'], ...$view['uncertain']], true);
            $check("{$view['id']}.issues", $view['issues']);
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $dna
     * @param  bool  $assembled  the record was joined under an assembly protocol, where the features and departures of the DNA are ids the record must hold: a missing or foreign one then keeps the design from being used, instead of being a note
     * @return list<string>
     */
    private static function dnaIssues(array $data, array $dna, bool $assembled = false): array
    {
        $issues = [];
        $finding = static fn (string $code, string $message): Finding => $assembled ? Finding::requirement($code, $message) : Finding::note($code, $message);
        $wanted = array_column((array) ($dna['features'] ?? []), null, 'id');
        $found = array_column($data['features'], null, 'id');

        foreach (array_diff_key($found, $wanted) as $id => $feature) {
            $issues[] = $finding('MotoDesignCheck.dnaIssues.1', "features có {$id}, không phải signature feature của DNA (".implode(', ', array_keys($wanted)).').');
        }

        foreach (array_diff_key($wanted, $found) as $id => $feature) {
            $issues[] = $finding('MotoDesignCheck.dnaIssues.2', "features thiếu {$id} của DNA.");
        }

        $departures = array_column((array) ($dna['departures'] ?? []), 'id');
        $covered = array_column($data['motorcycle']['departures'], 'departure');

        foreach (array_diff($covered, $departures) as $id) {
            $issues[] = $finding('MotoDesignCheck.dnaIssues.3', "motorcycle.departures có {$id}, không phải departure của DNA.");
        }

        foreach (array_diff($departures, $covered) as $id) {
            $issues[] = $finding('MotoDesignCheck.dnaIssues.4', "motorcycle.departures chưa nói {$id} của DNA nằm ở đâu trong thiết kế.");
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data  the data of a record joined under an assembly protocol
     * @param  array<string, mixed>  $dna  the DNA the run pinned
     * @return list<Finding> every value the code filled from the DNA that the record no longer holds as the DNA gives it: the base, the rider's height and build, and the name, kind and visibility at rest of each DNA feature. A record changed after it was joined — by hand or otherwise — is reported, never corrected
     */
    private static function inheritedIssues(array $data, array $dna): array
    {
        $issues = [];
        $differs = static function (string $path, mixed $pinned, mixed $written) use (&$issues): void {
            if ($pinned !== $written) {
                $issues[] = Finding::blocking('MotoDesignCheck.inherited.1', "{$path} là ".json_encode($written, JSON_UNESCAPED_UNICODE).'; nguồn đã ghim của lượt chạy là '.json_encode($pinned, JSON_UNESCAPED_UNICODE).' — trường này do hệ thống điền từ DNA, không được đổi.');
            }
        };
        $platform = (array) ($dna['brief']['platform'] ?? []);

        foreach (['family', 'model', 'era', 'engine_family'] as $key) {
            $differs("motorcycle.base.{$key}", $platform[$key] ?? null, $data['motorcycle']['base'][$key] ?? null);
        }

        foreach (['height_cm', 'build'] as $key) {
            $differs("rider_interface.rider.{$key}", $dna['brief']['rider'][$key] ?? null, $data['rider_interface']['rider'][$key] ?? null);
        }

        $written = array_column((array) $data['features'], null, 'id');

        foreach ((array) ($dna['features'] ?? []) as $feature) {
            if (! isset($written[$feature['id'] ?? ''])) {
                continue;
            }

            foreach (['name', 'kind', 'visible_at_rest'] as $key) {
                $differs("features {$feature['id']}.{$key}", $feature[$key] ?? null, $written[$feature['id']][$key] ?? null);
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @return array{issues: list<string>, warnings: list<string>} the numbers code computes with: a part box with no extent, a rider point with no side, and a facing no part describes that the model-sheet panels are composed from. Whether the shape, the proportions or the positions are plausible is content the model designs and the reviewer judges: no box is compared with another
     */
    private static function geometryIssues(array $data, array $ids): array
    {
        $issues = [];
        $warnings = [];
        $present = array_filter($ids['parts'], static fn (array $part): bool => $part['present']);

        foreach ($present as $id => $part) {
            $box = $part['extent'];

            if (! is_array($box)) {
                continue;
            }

            if ($box['x_from'] >= $box['x_to'] || $box['y_min'] >= $box['y_max'] || $box['z_min'] >= $box['z_max']) {
                $issues[] = Finding::requirement('MotoDesignCheck.geometryIssues.1', "{$id}.extent rỗng hoặc đảo cận (cận dưới không nhỏ hơn cận trên).");
            }
        }

        foreach (['grip_points', 'peg_points'] as $group) {
            foreach (['left', 'right'] as $side) {
                $y = $data['rider_interface'][$group][$side]['y'] ?? null;

                if (! is_int($y) && ! is_float($y)) {
                    $issues[] = Finding::requirement('MotoDesignCheck.geometryIssues.2', "rider_interface.{$group}.{$side} thiếu y — không xác định được bên trái/phải của người lái.");
                }
            }
        }

        $facings = [];

        foreach ($present as $part) {
            foreach ($part['faces'] as $face) {
                $facings[$face['facing']] = true;

                if ($face['facing'] === 'both_sides') {
                    $facings['left'] = $facings['right'] = true;
                }
            }
        }

        foreach (array_diff(self::FACINGS, array_keys($facings)) as $facing) {
            $issues[] = Finding::requirement('MotoDesignCheck.geometryIssues.3', "Không bộ phận nào tả mặt {$facing} — các panel model sheet cần mặt này.");
        }

        return ['issues' => $issues, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @return list<string> every role a stage names that the design does not list, every listed role no stage names, every role id out of sequence, and every marking whose colour is not in the palette or whose part is not on the motorcycle at the state it appears from
     */
    private static function storyIssues(array $data, array $ids): array
    {
        $issues = [];
        $roles = array_column($data['participant_roles'], 'id');
        $used = [];

        foreach ($roles as $index => $id) {
            if ($id !== sprintf('ROLE%02d', $index + 1)) {
                $issues[] = Finding::requirement('MotoDesignCheck.storyIssues.1', "participant_roles[{$index}] có ID {$id}; ID phải đánh số liên tiếp từ ROLE01.");
            }
        }

        foreach ($data['build_states'] as $state) {
            foreach ($state['participant_roles'] as $role) {
                $used[$role] = true;

                if (! in_array($role, $roles, true)) {
                    $issues[] = Finding::requirement('MotoDesignCheck.storyIssues.2', "{$state['id']}.participant_roles: {$role} không có trong danh mục participant_roles.");
                }
            }
        }

        foreach (array_diff($roles, array_keys($used)) as $role) {
            $issues[] = Finding::note('MotoDesignCheck.storyIssues.3', "participant_roles: {$role} không được giai đoạn nào dùng.");
        }

        foreach ($data['motorcycle']['markings'] as $index => $marking) {
            foreach ($marking['color_ids'] as $color) {
                if (! isset($ids['colors'][$color])) {
                    $issues[] = Finding::requirement('MotoDesignCheck.storyIssues.4', "motorcycle.markings[{$index}].color_ids: {$color} không có trong palette.");
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @param  bool  $markingsShown  whether the contract lets the model sheet show a marking
     * @return list<string>
     */
    private static function configurationIssues(array $data, array $ids, bool $markingsShown = false): array
    {
        $issues = [];
        foreach ($ids['limits'] as $limit) {
            $owners = array_values(array_unique(array_filter(array_map(static fn (string $id): ?string => $ids['configurations'][$id] ?? null, $limit['governs']))));

            foreach ($limit['otherwise_configurations'] as $id) {
                $owner = $ids['configurations'][$id] ?? null;

                if ($owner !== null && $owners !== [] && ! in_array($owner, $owners, true)) {
                    $issues[] = Finding::requirement('MotoDesignCheck.configurationIssues.1', "{$limit['id']}: vị trí dự phòng {$id} thuộc {$owner}, không phải bộ phận mà giới hạn này kiểm soát (".implode(', ', $owners).').');
                }
            }

            if ($limit['applies_to']['kind'] === 'part') {
                foreach ($limit['governs'] as $id) {
                    if (($ids['configurations'][$id] ?? null) !== $limit['applies_to']['id']) {
                        $issues[] = Finding::requirement('MotoDesignCheck.configurationIssues.2', "{$limit['id']} áp cho bộ phận {$limit['applies_to']['id']} nhưng governs {$id} của bộ phận khác.");
                    }
                }
            }
        }

        $display = $data['model_sheet']['display_configuration'];

        foreach ($ids['parts'] as $id => $part) {
            if ($part['present'] && $part['configurations'] !== []) {
                $shown = array_filter($display, static fn (string $configuration): bool => ($ids['configurations'][$configuration] ?? null) === $id);

                if (count($shown) !== 1) {
                    $issues[] = Finding::requirement('MotoDesignCheck.configurationIssues.3', 'model_sheet.display_configuration chọn '.count($shown)." vị trí của {$id}, cần đúng một.");
                }
            }
        }

        foreach ($display as $id) {
            $partId = $ids['configurations'][$id] ?? null;

            if ($partId !== null && ! $ids['parts'][$partId]['present']) {
                $issues[] = Finding::requirement('MotoDesignCheck.configurationIssues.4', "model_sheet.display_configuration: {$id} thuộc {$partId}, bộ phận không có trên xe.");
            }
        }

        $onePerPart = static function (string $where, array $configurations) use (&$issues, $ids): void {
            $owners = array_map(static fn (string $id): string => $ids['configurations'][$id] ?? $id, $configurations);

            if (count($owners) !== count(array_unique($owners))) {
                $issues[] = Finding::requirement('MotoDesignCheck.configurationIssues.5', "{$where} đặt hai vị trí cho cùng một bộ phận.");
            }
        };

        foreach ($data['motorcycle']['signature_moments'] as $moment) {
            $onePerPart($moment['id'], $moment['configurations']);
        }

        foreach ($ids['modes'] as $id => $mode) {
            $onePerPart($id, $mode['configurations']);
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @return list<string>
     */
    private static function stateIssues(array $data, array $ids): array
    {
        $issues = [];
        $order = MotoDesignStates::of($data)->order();

        foreach ($ids['parts'] as $id => $part) {
            if ($part['until_state'] !== null && ($part['from_state'] === null || $order[$part['until_state']] < $order[$part['from_state']])) {
                $issues[] = Finding::requirement('MotoDesignCheck.stateIssues.1', "{$id}: until_state {$part['until_state']} đứng trước from_state.");
            }
        }

        foreach ($data['build_states'] as $state) {
            if (! isset($order[$state['id']])) {
                continue;
            }

            foreach ($state['exceptions'] as $exception) {
                if (! isset($ids['parts'][$exception['part']])) {
                    continue;
                }

                if (is_string($exception['configuration']) && ($ids['configurations'][$exception['configuration']] ?? null) !== $exception['part']) {
                    $issues[] = Finding::requirement('MotoDesignCheck.stateIssues.2', "{$state['id']}: cấu hình {$exception['configuration']} không thuộc {$exception['part']}.");
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ids  the result of ids()
     * @param  array<string, array<string, mixed>>  $cameras  the pinned cameras
     * @return list<string>
     */
    private static function viewIssues(array $data, array $ids, array $cameras): array
    {
        $issues = [];
        $seen = [];

        foreach ($data['model_sheet']['views'] as $view) {
            $pinned = $cameras[$view['id']] ?? null;

            if (! is_array($pinned)) {
                $issues[] = Finding::requirement('MotoDesignCheck.viewIssues.1', "{$view['id']}: không có camera đã ghim để đối chiếu.");
            } else {
                $fields = in_array($view['id'], self::FIXED_VIEWS, true)
                    ? array_keys(array_diff_key($pinned, ['target' => true]) + $view['camera'])
                    : ['projection', 'lens_mm'];

                foreach ($fields as $field) {
                    $written = $view['camera'][$field] ?? null;
                    $expected = $pinned[$field] ?? null;
                    $same = is_int($written) || is_float($written) ? (is_int($expected) || is_float($expected)) && (float) $written === (float) $expected : $written === $expected;

                    if (! $same) {
                        $issues[] = Finding::requirement('MotoDesignCheck.viewIssues.2', "{$view['id']}.camera.{$field} là ".json_encode($written, JSON_UNESCAPED_UNICODE).'; camera đã ghim là '.json_encode($expected, JSON_UNESCAPED_UNICODE).'.');
                    }
                }
            }

            $listed = [...$view['visible'], ...$view['partial'], ...$view['uncertain']];

            if (count($listed) !== count(array_unique($listed))) {
                $issues[] = Finding::requirement('MotoDesignCheck.viewIssues.3', "{$view['id']}: một ID nằm ở hai danh sách visible/partial/uncertain.");
            }

        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $modelSheet  the pinned presentation
     * @param  ?string  $prompt  the model-sheet prompt to check; the one the design wrote when null
     * @param  array<string, string>  $sources  the design texts the composer wrote into that prompt, by the path each was taken from
     * @param  array<string, int>  $blocks  the longest blocks of that prompt, by title, with their characters
     * @return list<string>
     */
    public static function promptIssues(array $data, array $modelSheet, ?string $prompt = null, array $sources = [], array $blocks = []): array
    {
        $issues = [];
        $prompt ??= (string) $data['model_sheet']['final_prompt'];
        $max = (int) ($modelSheet['max_chars'] ?? 0);

        if ($max > 0 && mb_strlen($prompt) > $max) {
            $issues[] = Finding::requirement('MotoDesignCheck.promptIssues.1', 'final_prompt dài '.mb_strlen($prompt).' ký tự, '.self::LENGTH_ISSUE." {$max}."
                .($blocks === [] ? '' : ' Các khối dài nhất: '.implode(', ', array_map(static fn (string $title, int $chars): string => "{$title} ({$chars})", array_keys($blocks), $blocks)).'.'));
        }

        $position = -1;

        foreach ((array) ($modelSheet['panels'] ?? []) as $index => $line) {
            $at = strpos($prompt, (string) $line);

            if ($at === false) {
                $issues[] = Finding::requirement('MotoDesignCheck.promptIssues.2', 'final_prompt thiếu nguyên văn dòng panel '.($index + 1).": \"{$line}\".");
            } elseif ($at < $position) {
                $issues[] = Finding::requirement('MotoDesignCheck.promptIssues.3', 'final_prompt đặt dòng panel '.($index + 1).' sai thứ tự.');
            } else {
                $position = $at;
            }
        }

        if (preg_match_all(self::PROMPT_IDS, $prompt, $match) > 0) {
            $issues[] = Finding::note('MotoDesignCheck.promptIssues.4', 'final_prompt chứa ID: '.implode(', ', array_unique($match[0])).' — prompt ảnh không được có ID.');
        }

        $fields = array_values(array_filter(self::keys($data), static fn (string $key): bool => str_contains($key, '_') && str_contains($prompt, $key)));

        if ($fields !== []) {
            $issues[] = Finding::note('MotoDesignCheck.promptIssues.5', 'final_prompt chứa tên trường: '.implode(', ', $fields).'.');
        }

        if (preg_match(self::PLACEHOLDER, $prompt, $match) === 1) {
            $issues[] = Finding::requirement('MotoDesignCheck.promptIssues.6', "final_prompt còn chỗ trống \"{$match[0]}\".");
        }

        return $issues;
    }

    /** @return list<string> every id of a design record a text holds, each once, as the model-sheet prompt check finds them */
    public static function promptIds(string $text): array
    {
        return preg_match_all(self::PROMPT_IDS, $text, $match) > 0 ? array_values(array_unique($match[0])) : [];
    }

    /**
     * @param  array<string, mixed>  $part
     * @param  array<string, int>  $order  the place of each physical state (MotoDesignStates::order())
     */
    private static function exists(array $part, string $state, array $order): bool
    {
        return $part['present'] && $part['from_state'] !== null && $order[$part['from_state']] <= $order[$state]
            && ($part['until_state'] === null || $order[$state] <= $order[$part['until_state']]);
    }

    /**
     * @param  array<string, mixed>  $data  a design as MotoDesignStates::normalize() gives it
     * @return array<string, mixed> the design with its stages as the model wrote them: a v3 design tells its refs once per stage, not once per checkpoint
     */
    private static function told(array $data): array
    {
        return MotoDesignStates::of($data)->checkpointed() ? ['build_states' => $data[MotoDesignStates::STAGES_KEY]] + $data : $data;
    }

    /** @return list<string> every object key used anywhere in a value */
    private static function keys(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $keys = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $keys[$key] = true;
            }

            foreach (self::keys($item) as $inner) {
                $keys[$inner] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @param  list<string>  $issues
     * @param  array<string, list<string>>  $partsByState
     * @param  list<string>  $warnings  coarse box comparisons shown to the user; they never fail the design
     * @return array{version: string, format: string, verdict: string, status: ?string, issues: list<string>, warnings: list<string>, error: ?string, design_hash: ?string, parts_by_state: array<string, list<string>>}
     */
    private static function result(string $verdict, ?string $status, array $issues, ?string $error = null, ?string $hash = null, array $partsByState = [], array $warnings = []): array
    {
        return [
            'version' => self::VERSION,
            'format' => MotoContract::DESIGN_FORMAT,
            'verdict' => $verdict,
            'status' => $status,
            ...Finding::fields($issues, $warnings, false),
            'error' => $error,
            'design_hash' => $hash,
            'parts_by_state' => $partsByState,
        ];
    }
}
