<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The codec of a shot plan answered as moto-shots-v5. decode() reads the rows strictly: a table with another number of
 * rows than it must hold, a row with another number of cells, a cell that is not a string, a time that is not whole
 * digits, a camera number that is not a decimal or a description left empty or as "-" is an error, never repaired and
 * never cast. canonical() turns a decoded answer whose schedule MotoShotsScheduleCheck accepted into the shot
 * structure of moto-shots-v4: film times become times of the scene and of the shot, every use and action is cut where
 * it meets each shot, the phase and the uses of each cut are derived, camera segments get their ids and starts, and
 * the incoming transition gets the shot before it. Every filming decision of the answer is copied as it is.
 */
final class MotoShotsCompactCodec
{
    public const VERSION = 'moto-shots-compact-codec-v1';

    /** @var array<string, list<string>> the cells of every table of moto-shots-v5, in their fixed order */
    public const COLUMNS = [
        'uses' => ['use_id', 'end_ms'],
        'actions' => ['action_id', 'start_ms', 'end_ms'],
        'off_frame' => ['ref', 'effect'],
        'must_show' => ['ref', 'start_ms', 'end_ms', 'detail'],
        'camera' => ['target_ref', 'scale', 'lens_mm', 'height_m', 'distance_m', 'azimuth_deg', 'elevation_deg'],
        'camera_path' => ['end_ms', 'move', 'framing', 'look_at_ref', 'description'],
        'composition' => ['primary_focus', 'foreground', 'background', 'spatial_relationship', 'depth_and_framing'],
        'results' => ['source_refs', 'at_ms', 'until_ms', 'must_show_refs'],
        'cut' => ['kind', 'intent'],
        'conflicts' => ['shot', 'ref', 'blocking', 'evidence_ref', 'note'],
    ];

    /** @var list<string> the tables that hold exactly one row */
    public const SINGLE_ROW = ['camera', 'composition', 'cut'];

    /** @var array<string, list<string>> the cells of each table that hold a film time in whole milliseconds */
    public const TIME_CELLS = ['uses' => ['end_ms'], 'actions' => ['start_ms', 'end_ms'], 'must_show' => ['start_ms', 'end_ms'], 'camera_path' => ['end_ms'], 'results' => ['at_ms', 'until_ms']];

    /** @var list<string> the cells of the camera row that hold a decimal number; azimuth_deg alone may be "" */
    public const NUMBER_CELLS = ['lens_mm', 'height_m', 'distance_m', 'azimuth_deg', 'elevation_deg'];

    /** @var array<string, list<string>> the cells of each table that must hold a description */
    public const TEXT_CELLS = ['off_frame' => ['effect'], 'must_show' => ['detail'], 'camera_path' => ['description'], 'composition' => ['primary_focus'], 'conflicts' => ['note']];

    /** @var list<string> the cuts a shot that is not the first of its scene may be entered by */
    public const CUTS = ['cut', 'match_cut', 'continuous'];

    /** @var int the most digits of a time cell: a longer one is refused before it is read as a number */
    private const TIME_DIGITS = 9;

    /**
     * @param  array<string, mixed>  $document  an answer of moto-shots-v5 that passed its schema
     * @return array{data: ?array{uses: list<array{use_id: string, end_ms: int}>, actions: list<array{action_id: string, start_ms: int, end_ms: int}>, shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}, errors: list<array{code: string, subject: string, path: string, expected: string, actual: string}>} the tables read into named cells with every time as an int, or null with every row, cell and number that could not be read
     */
    public static function decode(array $document): array
    {
        $read = self::read($document, false);

        return ['data' => $read['errors'] === [] ? $read['data'] : null, 'errors' => $read['errors']];
    }

    /**
     * @param  array<string, mixed>  $document  an answer that passed its schema
     * @param  bool  $typedCamera  an answer of moto-shots-v6: camera, camera_path and camera_effects are typed objects, left as the answer holds them for MotoShotsCameraCodec to read; every other table is read as in moto-shots-v5
     * @return array{data: ?array<string, mixed>, errors: list<array{code: string, subject: string, path: string, expected: string, actual: string}>} the tables read, also when a row could not be read — null only when the answer has no data object — and every error
     */
    public static function read(array $document, bool $typedCamera): array
    {
        $errors = [];
        $fail = static function (string $code, string $subject, string $path, string $expected, mixed $actual) use (&$errors): void {
            $errors[] = ['code' => 'MotoShotsCompactCodec.'.$code, 'subject' => $subject, 'path' => $path, 'expected' => $expected, 'actual' => is_string($actual) ? $actual : (string) json_encode($actual, JSON_UNESCAPED_UNICODE)];
        };
        $rows = static function (mixed $values, string $table, string $path, string $subject) use ($fail): array {
            $columns = self::COLUMNS[$table];
            $read = [];

            if (! is_array($values) || ! array_is_list($values)) {
                $fail('rows.1', $subject, $path, 'một mảng các hàng', $values);

                return [];
            }

            if (in_array($table, self::SINGLE_ROW, true) && count($values) !== 1) {
                $fail('rows.2', $subject, $path, 'đúng một hàng', count($values).' hàng');
            }

            foreach ($values as $index => $row) {
                if (! is_array($row) || ! array_is_list($row) || count($row) !== count($columns) || count(array_filter($row, 'is_string')) !== count($columns)) {
                    $fail('rows.3', $subject, "{$path}.{$index}", 'đúng '.count($columns).' ô chuỗi ('.implode(', ', $columns).')', $row);

                    continue;
                }

                $named = array_combine($columns, $row);
                $valid = true;

                foreach (self::TIME_CELLS[$table] ?? [] as $cell) {
                    $time = self::time($named[$cell]);

                    if ($time === null) {
                        $fail('time.1', $subject, "{$path}.{$index}.{$cell}", 'mili-giây là số nguyên viết bằng chữ số, không có số 0 thừa ở đầu, tối đa '.self::TIME_DIGITS.' chữ số', $named[$cell]);
                        $valid = false;

                        continue;
                    }

                    $named[$cell] = $time;
                }

                if ($table === 'camera') {
                    foreach (self::NUMBER_CELLS as $cell) {
                        if (! ($cell === 'azimuth_deg' && $named[$cell] === '') && ! self::decimal($named[$cell])) {
                            $fail('number.1', $subject, "{$path}.{$index}.{$cell}", 'số thập phân viết bằng chữ số'.($cell === 'azimuth_deg' ? ' hoặc ""' : ''), $named[$cell]);
                            $valid = false;
                        }
                    }
                }

                foreach (self::TEXT_CELLS[$table] ?? [] as $cell) {
                    if (! self::described($named[$cell])) {
                        $fail('text.1', $subject, "{$path}.{$index}.{$cell}", 'có nội dung, không để trống hay "-"', $named[$cell]);
                        $valid = false;
                    }
                }

                if ($valid) {
                    $read[] = $named;
                }
            }

            return $read;
        };
        $strings = static function (mixed $values, string $path, string $subject) use ($fail): array {
            if (! is_array($values) || ! array_is_list($values) || count(array_filter($values, 'is_string')) !== count($values)) {
                $fail('strings.1', $subject, $path, 'một mảng chuỗi', $values);

                return [];
            }

            return $values;
        };
        $data = $document['data'] ?? null;

        if (! is_array($data)) {
            $fail('rows.1', 'film', 'data', 'object data', $data);

            return ['data' => null, 'errors' => $errors];
        }

        $shots = [];

        if (! is_array($data['shots'] ?? null) || ! array_is_list($data['shots'])) {
            $fail('rows.1', 'film', 'data.shots', 'một mảng shot', $data['shots'] ?? null);
        }

        foreach (is_array($data['shots'] ?? null) ? array_values($data['shots']) : [] as $i => $shot) {
            $path = "data.shots.{$i}";

            if (! is_array($shot) || array_is_list($shot)) {
                $fail('rows.1', 'film', $path, 'object shot', $shot);

                continue;
            }

            $id = is_string($shot['id'] ?? null) ? $shot['id'] : $path;

            if (! is_string($shot['id'] ?? null) || $shot['id'] === '') {
                $fail('strings.1', $id, "{$path}.id", 'chuỗi id', $shot['id'] ?? null);
            }

            if (! is_int($shot['end_ms'] ?? null) || $shot['end_ms'] < 0) {
                $fail('time.2', $id, "{$path}.end_ms", 'số nguyên JSON không âm (mili-giây trên phim)', $shot['end_ms'] ?? null);
            }

            foreach (['purpose', 'first_frame', 'end_frame'] as $key) {
                if (! is_string($shot[$key] ?? null) || ! self::described($shot[$key])) {
                    $fail('text.1', $id, "{$path}.{$key}", 'có nội dung, không để trống hay "-"', $shot[$key] ?? null);
                }
            }

            $cut = $rows($shot['cut'] ?? null, 'cut', "{$path}.cut", $id)[0] ?? null;

            if ($cut !== null && $cut['kind'] !== '' && ! self::described($cut['intent'])) {
                $fail('text.1', $id, "{$path}.cut.0.intent", 'có nội dung, không để trống hay "-"', $cut['intent']);
            }

            $shots[] = [
                'id' => (string) ($shot['id'] ?? ''),
                'end_ms' => is_int($shot['end_ms'] ?? null) ? $shot['end_ms'] : null,
                'purpose' => is_string($shot['purpose'] ?? null) ? $shot['purpose'] : '',
                'in_frame' => $strings($shot['in_frame'] ?? null, "{$path}.in_frame", $id),
                'off_frame' => $rows($shot['off_frame'] ?? null, 'off_frame', "{$path}.off_frame", $id),
                'must_show' => $rows($shot['must_show'] ?? null, 'must_show', "{$path}.must_show", $id),
                'camera' => $typedCamera ? ($shot['camera'] ?? null) : ($rows($shot['camera'] ?? null, 'camera', "{$path}.camera", $id)[0] ?? null),
                'camera_path' => $typedCamera ? ($shot['camera_path'] ?? null) : $rows($shot['camera_path'] ?? null, 'camera_path', "{$path}.camera_path", $id),
                'composition' => $rows($shot['composition'] ?? null, 'composition', "{$path}.composition", $id)[0] ?? null,
                'first_frame' => is_string($shot['first_frame'] ?? null) ? $shot['first_frame'] : '',
                'end_frame' => is_string($shot['end_frame'] ?? null) ? $shot['end_frame'] : '',
                'results' => $rows($shot['results'] ?? null, 'results', "{$path}.results", $id),
                'cut' => $cut,
                'assumptions' => $strings($shot['assumptions'] ?? null, "{$path}.assumptions", $id),
                'evidence_refs' => $strings($shot['evidence_refs'] ?? null, "{$path}.evidence_refs", $id),
            ] + ($typedCamera ? ['camera_effects' => $shot['camera_effects'] ?? null] : []);
        }

        $decoded = [
            'uses' => $rows($data['uses'] ?? null, 'uses', 'data.uses', 'film'),
            'actions' => $rows($data['actions'] ?? null, 'actions', 'data.actions', 'film'),
            'shots' => $shots,
            'conflicts' => $rows($data['conflicts'] ?? null, 'conflicts', 'data.conflicts', 'film'),
        ];

        return ['data' => $decoded, 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $document  the answer of moto-shots-v5 the data was decoded from
     * @param  array{uses: list<array<string, mixed>>, actions: list<array<string, mixed>>, shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}  $data  decode() of that answer
     * @param  array{uses: array<string, array{0: int, 1: int}>, actions: array<string, array{0: int, 1: int}>, shots: list<array{id: string, scene: string, start: int, end: int}>}  $schedule  the film times MotoShotsScheduleCheck accepted
     * @param  array<string, mixed>  $input  the input the run pinned
     * @param  ?\Closure(array<string, mixed>, int): array<string, mixed>  $camera  what a decoded shot and its film start give for the camera fields of the converted shot; null converts the camera row and the path rows of moto-shots-v5 to the rows of moto-shots-v4
     * @param  string  $format  the format the converted document names
     * @return array{format: string, status: mixed, data: array{shots: list<array<string, mixed>>, conflicts: list<list<string>>}, flags: mixed} the same plan in the shot structure of moto-shots-v4, as its check and its planner read it
     */
    public static function canonical(array $document, array $data, array $schedule, array $input, ?\Closure $camera = null, string $format = MotoContract::SHOTS_FORMAT_V4): array
    {
        $camera ??= static function (array $shot, int $start): array {
            $path = [];
            $cursor = $start;

            foreach ($shot['camera_path'] as $index => $segment) {
                $path[] = ['SEG'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT), (string) ($cursor - $start), (string) ($segment['end_ms'] - $start), $segment['move'], $segment['framing'], $segment['look_at_ref'], $segment['description']];
                $cursor = $segment['end_ms'];
            }

            return ['camera' => [array_values($shot['camera'])], 'camera_path' => $path];
        };
        $scenes = array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id');
        $actions = array_column((array) ($input['scene_plan']['actions'] ?? []), null, 'id');
        $shots = [];
        $previous = null;

        foreach ($data['shots'] as $i => $shot) {
            $slot = $schedule['shots'][$i];
            $scene = (array) $scenes[$slot['scene']];
            $sceneStart = (int) $scene['start_ms'];
            $start = $slot['start'];
            $end = $slot['end'];
            $local = static fn (int $film): string => (string) ($film - $start);
            $useSpans = [];

            foreach ($schedule['uses'] as $useId => [$from, $to]) {
                if ($from < $end && $to > $start) {
                    $useSpans[] = [(string) $useId, $local(max($from, $start)), $local(min($to, $end))];
                }
            }

            $actionSpans = [];

            foreach ((array) $scene['action_ids'] as $actionId) {
                [$from, $to] = $schedule['actions'][$actionId];

                if ($from >= $end || $to <= $start) {
                    continue;
                }

                $a = max($from, $start);
                $b = min($to, $end);
                $phase = $from >= $start ? ($to <= $end ? 'whole' : 'start') : ($to <= $end ? 'finish' : 'continue');
                $played = array_values(array_filter(array_map('strval', (array) $actions[$actionId]['use_ids']), static fn (string $useId): bool => isset($schedule['uses'][$useId]) && $schedule['uses'][$useId][0] < $b && $schedule['uses'][$useId][1] > $a));
                $actionSpans[] = [(string) $actionId, $phase, $local($a), $local($b), implode(' ', $played)];
            }

            $firstOfScene = $previous === null || $previous['scene'] !== $slot['scene'];
            $transition = $firstOfScene
                ? [$previous === null ? '' : $previous['id'], $previous === null ? 'opening' : (string) ($scene['transition']['kind'] ?? ''), (string) ($scene['transition']['description'] ?? '')]
                : [$previous['id'], $shot['cut']['kind'], $shot['cut']['intent']];

            $shots[] = [
                'id' => $shot['id'],
                'scene' => $slot['scene'],
                'start_ms' => $start - $sceneStart,
                'end_ms' => $end - $sceneStart,
                'purpose' => $shot['purpose'],
                'use_spans' => $useSpans,
                'action_spans' => $actionSpans,
                'in_frame' => $shot['in_frame'],
                'off_frame' => array_map(static fn (array $row): array => [$row['ref'], $row['effect']], $shot['off_frame']),
                'must_show' => array_map(static fn (array $row): array => [$row['ref'], $local($row['start_ms']), $local($row['end_ms']), $row['detail']], $shot['must_show']),
                ...$camera($shot, $start),
                'composition' => [array_values($shot['composition'])],
                'first_frame' => $shot['first_frame'],
                'end_frame' => $shot['end_frame'],
                'results' => array_map(static fn (array $row): array => [$row['source_refs'], $local($row['at_ms']), $local($row['until_ms']), $row['must_show_refs']], $shot['results']),
                'transition_in' => [$transition],
                'assumptions' => $shot['assumptions'],
                'evidence_refs' => $shot['evidence_refs'],
            ];
            $previous = $slot;
        }

        return [
            'format' => $format,
            'status' => $document['status'] ?? null,
            'data' => ['shots' => $shots, 'conflicts' => array_map(static fn (array $row): array => array_values($row), $data['conflicts'])],
            'flags' => $document['flags'] ?? [],
        ];
    }

    /**
     * What is checked of the schema of a moto-shots-v5 run before the provider is called: it is JSON, it answers in
     * moto-shots-v5 and so is never the internal structure of moto-shots-v4, every $ref names a definition it holds and
     * no definition reaches itself, every object is closed with each of its properties required, and every anyOf is a
     * list that is not empty, each of its branches checked as any other schema of the answer is.
     *
     * @param  string  $content  the schema the run sends to the API and checks the answer by
     * @param  string  $format  the format the answer of the run must name: moto-shots-v5, or moto-shots-v6 for a run whose camera is typed
     * @return ?string why the schema must not be sent, null when it may
     */
    public static function schemaProblem(string $content, string $format = MotoContract::SHOTS_FORMAT_V5): ?string
    {
        $schema = json_decode($content, true);

        if (! is_array($schema)) {
            return 'schema không phải JSON hợp lệ';
        }

        if (($schema['properties']['format']['const'] ?? null) !== $format) {
            return 'schema không trả '.$format.' (format const '.json_encode($schema['properties']['format']['const'] ?? null).') — cấu trúc nội bộ '.MotoContract::SHOTS_FORMAT_V4.' không phải schema đầu ra API';
        }

        $definitions = (array) ($schema['$defs'] ?? []);
        $walk = static function (mixed $node, string $path, array $open) use (&$walk, $definitions): ?string {
            if (! is_array($node)) {
                return null;
            }

            if (isset($node['$ref'])) {
                $name = is_string($node['$ref']) && str_starts_with($node['$ref'], '#/$defs/') ? substr($node['$ref'], 8) : null;

                if ($name === null || ! is_array($definitions[$name] ?? null)) {
                    return "{$path}: \$ref ".json_encode($node['$ref']).' không trỏ tới định nghĩa nào của schema';
                }

                return in_array($name, $open, true) ? "{$path}: định nghĩa {$name} tự tham chiếu (đệ quy)" : $walk($definitions[$name], '#/$defs/'.$name, [...$open, $name]);
            }

            if (($node['type'] ?? null) === 'object') {
                $properties = (array) ($node['properties'] ?? []);

                if (($node['additionalProperties'] ?? null) !== false) {
                    return "{$path}: object phải đóng khoá (additionalProperties false)";
                }

                if (array_values((array) ($node['required'] ?? [])) !== array_map('strval', array_keys($properties))) {
                    return "{$path}: required phải đúng các khoá của properties, theo thứ tự";
                }

                foreach ($properties as $key => $property) {
                    if (($problem = $walk($property, "{$path}/properties/{$key}", $open)) !== null) {
                        return $problem;
                    }
                }
            }

            if (array_key_exists('anyOf', $node)) {
                if (! is_array($node['anyOf']) || $node['anyOf'] === [] || ! array_is_list($node['anyOf'])) {
                    return "{$path}/anyOf: anyOf phải là một danh sách schema không rỗng";
                }

                foreach ($node['anyOf'] as $index => $branch) {
                    if (! is_array($branch)) {
                        return "{$path}/anyOf/{$index}: nhánh của anyOf phải là một object schema";
                    }

                    if (($problem = $walk($branch, "{$path}/anyOf/{$index}", $open)) !== null) {
                        return $problem;
                    }
                }
            }

            return ($node['type'] ?? null) === 'array' ? $walk($node['items'] ?? null, "{$path}/items", $open) : null;
        };

        return $walk($schema, '#', []);
    }

    /**
     * @return ?int a time cell read as whole milliseconds: ASCII digits from its first character to its last (\A … \z, so a line end after the digits is refused as any other space is), no sign, no unit, no fraction, no exponent and no leading zero, short enough to be a PHP integer; null for any other cell
     */
    public static function time(string $cell): ?int
    {
        return preg_match('/\A(0|[1-9][0-9]*)\z/', $cell) === 1 && strlen($cell) <= self::TIME_DIGITS ? (int) $cell : null;
    }

    /**
     * @return bool whether a camera cell is a decimal number written in ASCII digits from its first character to its last: an optional minus, digits, and at most one fraction; no space, line end, unit, exponent or sign other than the minus
     */
    public static function decimal(string $cell): bool
    {
        return preg_match('/\A-?[0-9]+(\.[0-9]+)?\z/', $cell) === 1;
    }

    /**
     * @return bool whether a description is written: not empty and not the placeholder "-"
     */
    private static function described(string $text): bool
    {
        return ! in_array(trim($text), ['', '-'], true);
    }
}
