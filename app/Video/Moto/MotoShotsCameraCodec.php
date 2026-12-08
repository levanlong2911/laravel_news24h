<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The codec of a shot plan answered as moto-shots-v6 (moto-shots-compact-codec-v2), moto-shots-v7
 * (moto-shots-compact-codec-v3) or moto-shots-v8 (moto-shots-compact-codec-v4). The schedule and every compact table
 * are read as moto-shots-v5 reads them (MotoShotsCompactCodec::read()); the camera, its path segments and its effects
 * are typed objects, read strictly: an object with another set of fields, a number that is not a JSON number, a time
 * that is not a JSON integer, a field that is null where its definition allows none, or a description left empty or
 * as "-" is an error, never repaired, trimmed or cast. In moto-shots-v7 each field of SLOTS is written as [] for null
 * or [value] for one value of its kind, and is read back to that null or value before the typed object is read; any
 * other slot is an error. In moto-shots-v8 every value but the enums is a string cell in the order of CELLS, followed
 * by one cell per param key and one per reference the technique requires in the pinned catalog; the cells are read
 * back to the typed objects of moto-shots-v6, field by field, before any check of the camera. canonical() turns a
 * decoded answer whose schedule holds into moto-shots-canonical-v1: everything but the camera as the shot structure
 * of moto-shots-v4, the camera as the typed objects of the answer with the segment ids, effect ids and starts PHP
 * derives, times of the shot from its start.
 */
final class MotoShotsCameraCodec
{
    public const VERSION = 'moto-shots-compact-codec-v2';

    public const SLOTS_VERSION = 'moto-shots-compact-codec-v3';

    public const CELLS_VERSION = 'moto-shots-compact-codec-v4';

    /** @var array<string, list<string>> the fields of each object of moto-shots-v8: its enums and its cells */
    public const CELL_FIELDS = [
        'camera' => ['pose_mode', 'scale', 'vertical_mode', 'cells'],
        'segment' => ['technique', 'framing', 'look_mode', 'direction', 'path_shape', 'easing', 'join', 'param_keys', 'cells'],
        'effect' => ['technique', 'direction', 'easing', 'param_keys', 'cells'],
    ];

    /** @var array<string, array<string, string>> the cells each object of moto-shots-v8 opens with, in order, each named by the field it decodes to with its kind: time, ref, ?ref, number, ?number or text; a segment and an effect follow them with one number per param key, in the order of param_keys, then one ref per role its technique requires, in the order of the catalog */
    public const CELLS = [
        'camera' => ['target_ref' => 'ref', 'framing_ref' => 'ref', 'lens_mm' => 'number', 'frame_ref' => '?ref', 'distance_m' => '?number', 'azimuth_deg' => '?number', 'vertical_value' => '?number', 'focus_ref' => '?ref', 'aperture_f' => '?number'],
        'segment' => ['end_ms' => 'time', 'framing_ref' => 'ref', 'look_at_ref' => '?ref', 'description' => 'text'],
        'effect' => ['start_ms' => 'time', 'end_ms' => 'time', 'description' => 'text'],
    ];

    /** @var string the syntax of a number cell of moto-shots-v8: an optional minus, an integer part with no leading zero, and at most one fraction; no space, unit, plus sign, exponent or bare point */
    private const CELL_NUMBER = '/\A-?(0|[1-9][0-9]*)(\.[0-9]+)?\z/';

    /** @var array<string, array<string, string>> the fields of moto-shots-v7 written as slots, by the object that holds them, each with the kind of the one value it may hold: string, number or vertical_mode (a vertical mode of the pinned camera catalog) */
    public const SLOTS = [
        'camera' => ['frame_ref' => 'string', 'distance_m' => 'number', 'azimuth_deg' => 'number', 'vertical_mode' => 'vertical_mode', 'vertical_value' => 'number', 'focus_ref' => 'string', 'aperture_f' => 'number'],
        'segment' => ['look_at_ref' => 'string'],
    ];

    /** @var array<string, string> the fields of the opening camera and the kind of value each holds: string, ?string, number, ?number */
    public const CAMERA = ['pose_mode' => 'string', 'target_ref' => 'string', 'framing_ref' => 'string', 'frame_ref' => '?string', 'scale' => 'string', 'lens_mm' => 'number', 'distance_m' => '?number', 'azimuth_deg' => '?number', 'vertical_mode' => '?string', 'vertical_value' => '?number', 'focus_ref' => '?string', 'aperture_f' => '?number'];

    /** @var array<string, string> the fields of a camera path segment */
    public const SEGMENT = ['end_ms' => 'time', 'technique' => 'string', 'framing' => 'string', 'framing_ref' => 'string', 'look_mode' => 'string', 'look_at_ref' => '?string', 'direction' => 'string', 'path_shape' => 'string', 'easing' => 'string', 'join' => 'string', 'params' => 'params', 'refs' => 'refs', 'description' => 'text'];

    /** @var array<string, string> the fields of a camera effect */
    public const EFFECT = ['start_ms' => 'time', 'end_ms' => 'time', 'technique' => 'string', 'direction' => 'string', 'easing' => 'string', 'params' => 'params', 'refs' => 'refs', 'description' => 'text'];

    /** @var list<string> what PHP derives of a converted shot, beside what the model chose: every other field of the shot is the answer's */
    public const DERIVED = ['scene', 'start_ms', 'use_spans', 'action_spans', 'camera_path.*.id', 'camera_path.*.start_ms', 'camera_effects.*.id', 'transition_in.from_shot', 'transition_in of the first shot of a scene'];

    /**
     * @param  array<string, mixed>  $document  an answer that passed its schema
     * @param  string  $wireFormat  the format the run pinned the answer to: moto-shots-v6, moto-shots-v7 whose fields of SLOTS are slots, or moto-shots-v8 whose values are cells — never the format the answer names
     * @param  array<string, mixed>  $catalog  the camera catalog the run pins; moto-shots-v7 reads a slot of vertical_mode by its vertical_modes, moto-shots-v8 reads its vertical modes, the parameters and references of each technique
     * @return array{data: ?array<string, mixed>, errors: list<array{code: string, subject: string, path: string, expected: string, actual: string, field?: string}>} the tables read into named cells with every time as an int and the camera objects as moto-shots-v6 holds them, each slot or cell read back to its null or value, or null with every row, cell, field, slot and number that could not be read; an error of a moto-shots-v8 object also names the field it decodes to
     *
     * @throws \InvalidArgumentException when the wire format is none of moto-shots-v6, moto-shots-v7 and moto-shots-v8, or the run pins no catalog the format reads by: a fault of the run, not of the answer
     */
    public static function decode(array $document, string $wireFormat = MotoContract::SHOTS_FORMAT_V6, array $catalog = []): array
    {
        if ($wireFormat === MotoContract::SHOTS_FORMAT_V8) {
            return self::decodeCells($document, $catalog);
        }

        $slots = match ($wireFormat) {
            MotoContract::SHOTS_FORMAT_V6 => [],
            MotoContract::SHOTS_FORMAT_V7 => self::SLOTS,
            default => throw new \InvalidArgumentException('MotoShotsCameraCodec đọc '.MotoContract::SHOTS_FORMAT_V6.', '.MotoContract::SHOTS_FORMAT_V7.' hoặc '.MotoContract::SHOTS_FORMAT_V8.", không đọc {$wireFormat}."),
        };
        $verticalModes = $slots === [] ? [] : (array) ($catalog['vertical_modes'] ?? []);

        if ($slots !== [] && ($verticalModes === [] || ! array_is_list($verticalModes))) {
            throw new \InvalidArgumentException('Lượt '.MotoContract::SHOTS_FORMAT_V7.' không ghim catalog camera có vertical_modes — không đọc được slot vertical_mode.');
        }

        $read = MotoShotsCompactCodec::read($document, true);
        $errors = $read['errors'];

        if ($read['data'] === null) {
            return ['data' => null, 'errors' => $errors];
        }

        $fail = static function (string $code, string $subject, string $path, string $expected, mixed $actual) use (&$errors): void {
            $errors[] = ['code' => 'MotoShotsCameraCodec.'.$code, 'subject' => $subject, 'path' => $path, 'expected' => $expected, 'actual' => is_string($actual) ? $actual : (string) json_encode($actual, JSON_UNESCAPED_UNICODE)];
        };
        $data = $read['data'];

        foreach ($data['shots'] as $i => $shot) {
            $path = "data.shots.{$i}";
            $id = $shot['id'] !== '' ? $shot['id'] : $path;
            $data['shots'][$i]['camera'] = self::object($shot['camera'], self::CAMERA, "{$path}.camera", $id, $fail, $slots['camera'] ?? [], $verticalModes);

            foreach (['camera_path' => [self::SEGMENT, $slots['segment'] ?? []], 'camera_effects' => [self::EFFECT, []]] as $table => [$fields, $tableSlots]) {
                $rows = $shot[$table];

                if (! is_array($rows) || ! array_is_list($rows)) {
                    $fail('object.1', $id, "{$path}.{$table}", 'một mảng object', $rows);
                    $data['shots'][$i][$table] = [];

                    continue;
                }

                $data['shots'][$i][$table] = array_values(array_filter(array_map(static fn (mixed $row, int $j): ?array => self::object($row, $fields, "{$path}.{$table}.{$j}", $id, $fail, $tableSlots, $verticalModes), $rows, array_keys($rows)), 'is_array'));
            }
        }

        return ['data' => $errors === [] ? $data : null, 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>  $document  an answer of moto-shots-v8 that passed its whole schema
     * @param  array<string, mixed>  $catalog  the camera catalog the run pins
     * @return array{data: ?array<string, mixed>, errors: list<array<string, string>>} the tables read as decode() reads them, the camera, every path segment and every effect read back from their cells to the typed objects of moto-shots-v6; null with every error otherwise
     *
     * @throws \InvalidArgumentException when the catalog is not one MotoCameraCatalog reads, or one of its techniques takes an optional reference, which no cell of moto-shots-v8 holds: a fault of the run, not of the answer
     */
    private static function decodeCells(array $document, array $catalog): array
    {
        if ($catalog === [] || MotoCameraCatalog::problems($catalog) !== []) {
            throw new \InvalidArgumentException('Lượt '.MotoContract::SHOTS_FORMAT_V8.' không ghim catalog camera hợp lệ — không đọc được cells, không đọc theo định dạng khác.');
        }

        foreach (MotoCameraCatalog::techniques($catalog) as $id => $technique) {
            if ((array) ($technique['refs']['allowed'] ?? []) !== []) {
                throw new \InvalidArgumentException("Catalog camera {$catalog['version']}: kỹ thuật {$id} có ref tuỳ chọn (refs.allowed) mà codec ".self::CELLS_VERSION.' không đọc — lỗi cấu hình, không đọc câu trả lời.');
            }
        }

        $read = MotoShotsCompactCodec::read($document, true);
        $errors = $read['errors'];

        if ($read['data'] === null) {
            return ['data' => null, 'errors' => $errors];
        }

        $fail = static function (string $code, string $subject, string $path, string $field, string $expected, mixed $actual) use (&$errors): void {
            $errors[] = ['code' => 'MotoShotsCameraCodec.'.$code, 'subject' => $subject, 'path' => $path, 'field' => $field, 'expected' => $expected, 'actual' => is_string($actual) ? $actual : (string) json_encode($actual, JSON_UNESCAPED_UNICODE)];
        };
        $data = $read['data'];

        foreach ($data['shots'] as $i => $shot) {
            $path = "data.shots.{$i}";
            $id = $shot['id'] !== '' ? $shot['id'] : $path;
            $data['shots'][$i]['camera'] = self::cellObject($shot['camera'], 'camera', $catalog, "{$path}.camera", $id, $fail);

            foreach (['camera_path' => 'segment', 'camera_effects' => 'effect'] as $table => $kind) {
                $rows = $shot[$table];

                if (! is_array($rows) || ! array_is_list($rows)) {
                    $fail('object.fields', $id, "{$path}.{$table}", $table, 'một mảng object', $rows);
                    $data['shots'][$i][$table] = [];

                    continue;
                }

                $data['shots'][$i][$table] = array_values(array_filter(array_map(static fn (mixed $row, int $j): ?array => self::cellObject($row, $kind, $catalog, "{$path}.{$table}.{$j}", $id, $fail), $rows, array_keys($rows)), 'is_array'));
            }
        }

        return ['data' => $errors === [] ? $data : null, 'errors' => $errors];
    }

    /**
     * @param  mixed  $value  the object as the answer wrote it
     * @param  string  $kind  camera, segment or effect
     * @param  array<string, mixed>  $catalog  the camera catalog the run pins
     * @return ?array<string, mixed> the typed object of moto-shots-v6 the object decodes to, its fields in the order of CAMERA, SEGMENT or EFFECT, its parameters as {key, value} in the order of param_keys and its references as {role, ref} in the order its technique requires them; null with every error otherwise
     */
    private static function cellObject(mixed $value, string $kind, array $catalog, string $path, string $subject, \Closure $fail): ?array
    {
        $fields = self::CELL_FIELDS[$kind];
        $names = is_array($value) && ($value === [] || ! array_is_list($value)) ? array_map('strval', array_keys($value)) : null;
        $wanted = $fields;

        if ($names !== null) {
            sort($names);
            sort($wanted);
        }

        if ($names === null || $names !== $wanted) {
            $fail('object.fields', $subject, $path, $kind, 'object có đúng các trường '.implode(', ', $fields), is_array($value) ? array_keys($value) : $value);

            return null;
        }

        $enumFields = array_values(array_diff($fields, ['vertical_mode', 'param_keys', 'cells']));
        $valid = true;

        foreach ($enumFields as $field) {
            if (! is_string($value[$field])) {
                $fail('field.type', $subject, "{$path}.{$field}", $field, 'chuỗi', $value[$field]);
                $valid = false;
            }
        }

        $layout = self::CELLS[$kind];
        $keys = [];
        $roles = [];
        $verticalMode = null;

        if ($kind === 'camera') {
            [$modeRead, $verticalMode] = self::verticalMode($value['vertical_mode'], array_values((array) $catalog['vertical_modes']), "{$path}.vertical_mode", $subject, $fail);
            $valid = $valid && $modeRead;
        } else {
            $technique = is_string($value['technique']) ? MotoCameraCatalog::technique($catalog, $value['technique']) : null;

            if ($technique === null) {
                if (is_string($value['technique'])) {
                    $fail('technique.unsupported', $subject, "{$path}.technique", 'technique', 'một kỹ thuật của catalog camera '.$catalog['version'], $value['technique']);
                }

                return null;
            }

            [$keys, $keysRead] = self::paramKeys($value['param_keys'], $technique, "{$path}.param_keys", $subject, $fail);

            if ($keys === null) {
                return null;
            }

            $valid = $valid && $keysRead;
            $roles = array_values((array) $technique['refs']['required']);

            foreach ($keys as $key) {
                $layout["params.{$key}"] = 'number';
            }

            foreach ($roles as $role) {
                $layout["refs.{$role}"] = 'ref';
            }
        }

        $cells = self::cells($value['cells'], $layout, "{$path}.cells", $subject, $fail);

        if ($cells === null || ! $valid) {
            return null;
        }

        $object = array_intersect_key($value, array_flip($enumFields)) + array_intersect_key($cells, self::CELLS[$kind]);

        if ($kind === 'camera') {
            $object['vertical_mode'] = $verticalMode;
        } else {
            $object['params'] = array_map(static fn (string $key): array => ['key' => $key, 'value' => $cells["params.{$key}"]], $keys);
            $object['refs'] = array_map(static fn (string $role): array => ['role' => $role, 'ref' => $cells["refs.{$role}"]], $roles);
        }

        $typedFields = match ($kind) {
            'camera' => self::CAMERA,
            'segment' => self::SEGMENT,
            'effect' => self::EFFECT,
        };
        $typed = [];

        foreach (array_keys($typedFields) as $field) {
            $typed[$field] = $object[$field];
        }

        return $typed;
    }

    /**
     * @param  mixed  $value  vertical_mode as the answer wrote it
     * @param  list<string>  $modes  the vertical modes of the pinned catalog
     * @return array{0: bool, 1: ?string} whether vertical_mode is [] or a list of one mode of the catalog, with null for [] and that mode for [mode]; false and null with the error otherwise
     */
    private static function verticalMode(mixed $value, array $modes, string $path, string $subject, \Closure $fail): array
    {
        $expected = '[] hoặc [một trong '.implode(', ', $modes).']';

        if (! is_array($value) || ! array_is_list($value)) {
            $fail('vertical_mode.type', $subject, $path, 'vertical_mode', $expected, $value);

            return [false, null];
        }

        if (count($value) > 1) {
            $fail('vertical_mode.cardinality', $subject, $path, 'vertical_mode', $expected.' — tối đa một phần tử', count($value).' phần tử: '.json_encode($value, JSON_UNESCAPED_UNICODE));

            return [false, null];
        }

        if ($value === []) {
            return [true, null];
        }

        if (! is_string($value[0]) || ! in_array($value[0], $modes, true)) {
            $fail('vertical_mode.item', $subject, "{$path}.0", 'vertical_mode', 'một trong '.implode(', ', $modes), $value[0]);

            return [false, null];
        }

        return [true, $value[0]];
    }

    /**
     * @param  mixed  $keys  param_keys as the answer wrote it
     * @param  array<string, mixed>  $technique  the technique of the pinned catalog the object names
     * @return array{0: ?list<string>, 1: bool} the param keys as written when they are a list of distinct strings, null otherwise since the cells that follow cannot be placed; and whether each is a parameter the technique takes and every parameter it requires is there
     */
    private static function paramKeys(mixed $keys, array $technique, string $path, string $subject, \Closure $fail): array
    {
        if (! is_array($keys) || ! array_is_list($keys) || array_filter($keys, static fn (mixed $key): bool => ! is_string($key)) !== []) {
            $fail('param_keys.type', $subject, $path, 'params', 'mảng tên tham số, mỗi tên là chuỗi', $keys);

            return [null, false];
        }

        $repeated = array_keys(array_filter(array_count_values($keys), static fn (int $count): bool => $count > 1));

        if ($repeated !== []) {
            $fail('param_keys.duplicate', $subject, $path, 'params', 'mỗi tham số một lần', 'lặp '.implode(', ', $repeated));

            return [null, false];
        }

        $required = array_values((array) $technique['params']['required']);
        $taken = [...$required, ...array_values((array) $technique['params']['allowed'])];
        $valid = true;
        $unsupported = array_values(array_diff($keys, $taken));

        if ($unsupported !== []) {
            $fail('param_keys.unsupported', $subject, $path, 'params', "tham số {$technique['id']} nhận: ".($taken === [] ? 'không có' : implode(', ', $taken)), 'ngoài kỹ thuật: '.implode(', ', $unsupported));
            $valid = false;
        }

        $missing = array_values(array_diff($required, $keys));

        if ($missing !== []) {
            $fail('param_keys.missing', $subject, $path, 'params', "tham số {$technique['id']} bắt buộc: ".implode(', ', $required), 'thiếu '.implode(', ', $missing));
            $valid = false;
        }

        return [$keys, $valid];
    }

    /**
     * @param  mixed  $cells  the cells as the answer wrote them
     * @param  array<string, string>  $layout  each cell the object must hold, in order, named by the field it decodes to with its kind: time, ref, ?ref, number, ?number or text
     * @return ?array<string, mixed> the value of each cell by its name — an int for a time, an int or a float for a number, the string as written for a reference or a description, null for "" in a nullable cell; null with every error otherwise
     */
    private static function cells(mixed $cells, array $layout, string $path, string $subject, \Closure $fail): ?array
    {
        $names = array_keys($layout);

        if (! is_array($cells) || ! array_is_list($cells) || count($cells) !== count($layout)) {
            $fail('cells.count', $subject, $path, 'cells', count($layout).' ô theo thứ tự: '.implode(', ', $names), is_array($cells) && array_is_list($cells) ? count($cells).' ô: '.json_encode($cells, JSON_UNESCAPED_UNICODE) : $cells);

            return null;
        }

        $values = [];
        $valid = true;

        foreach ($names as $index => $name) {
            $kind = $layout[$name];
            $nullable = str_starts_with($kind, '?');
            $cell = $cells[$index];

            if ($nullable && $cell === '') {
                $values[$name] = null;

                continue;
            }

            $base = ltrim($kind, '?');
            $orNull = $nullable ? ', hoặc "" cho null' : '';
            [$read, $value, $expected] = match ($base) {
                'time' => self::cellTime($cell),
                'number' => self::cellNumber($cell),
                'ref' => [is_string($cell) && $cell !== '', $cell, 'tham chiếu khác rỗng, giữ nguyên văn'],
                'text' => [is_string($cell) && ! in_array(trim($cell), ['', '-'], true), $cell, 'câu mô tả có nội dung, không để trống hay "-"'],
            };

            if (! $read) {
                $fail('cells.'.$base, $subject, "{$path}.{$index}", $name, $expected.$orNull, $cell);
                $valid = false;

                continue;
            }

            $values[$name] = $value;
        }

        return $valid ? $values : null;
    }

    /**
     * @return array{0: bool, 1: ?int, 2: string} whether a cell is a time as MotoShotsCompactCodec::time() reads one, its whole milliseconds, and what a time cell takes
     */
    private static function cellTime(mixed $cell): array
    {
        $milliseconds = is_string($cell) ? MotoShotsCompactCodec::time($cell) : null;

        return [$milliseconds !== null, $milliseconds, 'chuỗi chữ số ASCII mili-giây trên phim: không dấu, đơn vị, phần thập phân, số mũ hay số 0 thừa đầu, tối đa 9 chữ số'];
    }

    /**
     * @return array{0: bool, 1: int|float|null, 2: string} whether a cell is a number: a string, of the syntax of CELL_NUMBER, read as JSON reads that number — an int when it has no fraction and fits one, a float otherwise — finite, and not zero when it names a number other than zero; its value, and what a number cell takes with the step that refused it
     */
    private static function cellNumber(mixed $cell): array
    {
        $expected = 'số thập phân hữu hạn theo cú pháp -?(0|[1-9][0-9]*)(\.[0-9]+)?';

        if (! is_string($cell)) {
            return [false, null, $expected.' — ô không phải chuỗi'];
        }

        if (preg_match(self::CELL_NUMBER, $cell) !== 1) {
            return [false, null, $expected.' — sai cú pháp'];
        }

        $value = json_decode($cell);

        if (! is_int($value) && ! is_float($value)) {
            return [false, null, $expected.' — không chuyển được thành số'];
        }

        if (is_float($value) && ! is_finite($value)) {
            return [false, null, $expected.' — không hữu hạn'];
        }

        if ($value == 0 && preg_match('/[1-9]/', $cell) === 1) {
            return [false, null, $expected.' — số khác 0 bị đọc thành 0'];
        }

        return [true, $value, $expected];
    }

    /**
     * @param  array<string, mixed>  $document  the answer of moto-shots-v6 the data was decoded from
     * @param  array<string, mixed>  $data  decode() of that answer
     * @param  array{uses: array<string, array{0: int, 1: int}>, actions: array<string, array{0: int, 1: int}>, shots: list<array{id: string, scene: string, start: int, end: int}>}  $schedule  the film times MotoShotsScheduleCheck accepted
     * @param  array<string, mixed>  $input  the input the run pinned
     * @return array<string, mixed> the plan as moto-shots-canonical-v1
     */
    public static function canonical(array $document, array $data, array $schedule, array $input): array
    {
        return MotoShotsCompactCodec::canonical($document, $data, $schedule, $input, static function (array $shot, int $start): array {
            $path = [];
            $cursor = $start;

            foreach ($shot['camera_path'] as $index => $segment) {
                $path[] = ['id' => 'SEG'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT), 'start_ms' => $cursor - $start, 'end_ms' => $segment['end_ms'] - $start] + array_diff_key($segment, ['end_ms' => true]);
                $cursor = $segment['end_ms'];
            }

            return [
                'camera' => $shot['camera'],
                'camera_path' => $path,
                'camera_effects' => array_values(array_map(static fn (array $effect, int $index): array => ['id' => 'EFF'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT), 'start_ms' => $effect['start_ms'] - $start, 'end_ms' => $effect['end_ms'] - $start] + array_diff_key($effect, ['start_ms' => true, 'end_ms' => true]), $shot['camera_effects'], array_keys($shot['camera_effects']))),
            ];
        }, MotoContract::SHOTS_CANONICAL_V1);
    }

    /**
     * What is checked of the schema of a moto-shots-v6 run before the provider is called: it is JSON, it answers in
     * moto-shots-v6, every $ref names a definition it holds and no definition reaches itself, every object is closed
     * with each of its properties required, each of its camera vocabularies is the vocabulary of the pinned catalog, and
     * vertical_mode takes exactly the vertical modes of that catalog and null, however its schema writes them.
     *
     * @param  string  $content  the schema the run sends to the API and checks the answer by
     * @param  array<string, mixed>  $catalog  the camera catalog the run pins
     * @param  string  $wireFormat  the format the run answers in: moto-shots-v6, or moto-shots-v8 (cellSchemaProblem())
     * @return ?string why the schema must not be sent, null when it may
     */
    public static function schemaProblem(string $content, array $catalog, string $wireFormat = MotoContract::SHOTS_FORMAT_V6): ?string
    {
        if ($wireFormat === MotoContract::SHOTS_FORMAT_V8) {
            return self::cellSchemaProblem($content, $catalog);
        }

        if ($wireFormat !== MotoContract::SHOTS_FORMAT_V6) {
            return 'MotoShotsCameraCodec chỉ kiểm schema '.MotoContract::SHOTS_FORMAT_V6.' hoặc '.MotoContract::SHOTS_FORMAT_V8.", không kiểm {$wireFormat}";
        }

        if (($problem = MotoShotsCompactCodec::schemaProblem($content, MotoContract::SHOTS_FORMAT_V6)) !== null) {
            return $problem;
        }

        $definitions = (array) (json_decode($content, true)['$defs'] ?? []);
        $segment = (array) ($definitions['segment']['properties'] ?? []);
        $held = [
            'techniques' => [$segment['technique']['enum'] ?? null, array_keys(MotoCameraCatalog::techniques($catalog))],
            'scales' => [$definitions['scale']['enum'] ?? null, $catalog['scales'] ?? null],
            'directions' => [$definitions['direction']['enum'] ?? null, $catalog['directions'] ?? null],
            'easings' => [$definitions['easing']['enum'] ?? null, $catalog['easings'] ?? null],
            'look_modes' => [$segment['look_mode']['enum'] ?? null, $catalog['look_modes'] ?? null],
            'path_shapes' => [$segment['path_shape']['enum'] ?? null, $catalog['path_shapes'] ?? null],
            'joins' => [$segment['join']['enum'] ?? null, $catalog['joins'] ?? null],
            'params' => [$definitions['params']['items']['properties']['key']['enum'] ?? null, array_keys((array) ($catalog['params'] ?? []))],
            'ref_roles' => [$definitions['refs']['items']['properties']['role']['enum'] ?? null, $catalog['ref_roles'] ?? null],
            'effects' => [$definitions['effect']['properties']['technique']['enum'] ?? null, $catalog['effects']['techniques'] ?? null],
            'pose_modes' => [$definitions['camera']['properties']['pose_mode']['enum'] ?? null, $catalog['pose_modes'] ?? null],
        ];

        foreach ($held as $name => [$schema, $expected]) {
            if ($schema !== $expected) {
                return "enum {$name} của schema không phải danh sách của catalog camera ".($catalog['version'] ?? '?');
            }
        }

        $verticalModes = self::valuesOf($definitions['camera']['properties']['vertical_mode'] ?? null);
        $expectedModes = [...(array) ($catalog['vertical_modes'] ?? []), null];

        if ($verticalModes === null || self::sortedValues($verticalModes) !== self::sortedValues($expectedModes)) {
            return 'miền giá trị vertical_mode của schema ('.($verticalModes === null ? 'không giới hạn hoặc không đọc được' : json_encode($verticalModes)).') không phải '.json_encode($expectedModes).' — các vertical_modes của catalog camera '.($catalog['version'] ?? '?').' cùng null cho pose_mode rig';
        }

        return null;
    }

    /**
     * What is checked of the schema of a moto-shots-v8 run before the provider is called: the run pins a catalog
     * MotoCameraCatalog reads and none of its techniques takes an optional reference; the schema is JSON, answers in
     * moto-shots-v8, every $ref names a definition it holds and no definition reaches itself, every object is closed
     * with each of its properties required; the camera, the segment and the effect hold exactly the fields of
     * CELL_FIELDS, their cells are arrays of strings, and each enum is a string enum of exactly the list of the pinned
     * catalog — vertical_mode and param_keys arrays of such enums.
     *
     * @param  string  $content  the schema the run sends to the API and checks the answer by
     * @param  array<string, mixed>  $catalog  the camera catalog the run pins
     * @return ?string why the schema must not be sent, null when it may
     */
    private static function cellSchemaProblem(string $content, array $catalog): ?string
    {
        if ($catalog === [] || MotoCameraCatalog::problems($catalog) !== []) {
            return 'lượt '.MotoContract::SHOTS_FORMAT_V8.' không ghim catalog camera hợp lệ — lỗi cấu hình';
        }

        foreach (MotoCameraCatalog::techniques($catalog) as $id => $technique) {
            if ((array) ($technique['refs']['allowed'] ?? []) !== []) {
                return "kỹ thuật {$id} của catalog camera {$catalog['version']} có ref tuỳ chọn (refs.allowed) mà codec ".self::CELLS_VERSION.' không đọc — lỗi cấu hình';
            }
        }

        if (($problem = MotoShotsCompactCodec::schemaProblem($content, MotoContract::SHOTS_FORMAT_V8)) !== null) {
            return $problem;
        }

        $definitions = (array) (json_decode($content, true)['$defs'] ?? []);
        $resolve = static function (mixed $node) use ($definitions): mixed {
            return is_array($node) && is_string($node['$ref'] ?? null) && str_starts_with($node['$ref'], '#/$defs/') ? ($definitions[substr($node['$ref'], 8)] ?? null) : $node;
        };

        foreach (self::CELL_FIELDS as $kind => $fields) {
            $properties = (array) ($definitions[$kind]['properties'] ?? []);

            if (array_map('strval', array_keys($properties)) !== $fields) {
                return "object {$kind} của schema phải có đúng các trường ".implode(', ', $fields);
            }

            $cells = $resolve($properties['cells']);

            if (! is_array($cells) || ($cells['type'] ?? null) !== 'array' || ($cells['items'] ?? null) !== ['type' => 'string']) {
                return "{$kind}.cells của schema phải là mảng chuỗi";
            }
        }

        $stringEnum = static fn (mixed $node): mixed => is_array($node) && ($node['type'] ?? null) === 'string' ? ($node['enum'] ?? null) : null;
        $arrayEnum = static fn (mixed $node): mixed => is_array($node) && ($node['type'] ?? null) === 'array' ? $stringEnum($node['items'] ?? null) : null;
        $property = static fn (string $kind, string $field): mixed => $resolve($definitions[$kind]['properties'][$field]);
        $params = array_keys((array) $catalog['params']);
        $held = [
            'camera.pose_mode' => [$stringEnum($property('camera', 'pose_mode')), $catalog['pose_modes']],
            'camera.scale' => [$stringEnum($property('camera', 'scale')), $catalog['scales']],
            'camera.vertical_mode' => [$arrayEnum($property('camera', 'vertical_mode')), $catalog['vertical_modes']],
            'segment.technique' => [$stringEnum($property('segment', 'technique')), array_keys(MotoCameraCatalog::techniques($catalog))],
            'segment.framing' => [$stringEnum($property('segment', 'framing')), $catalog['scales']],
            'segment.look_mode' => [$stringEnum($property('segment', 'look_mode')), $catalog['look_modes']],
            'segment.direction' => [$stringEnum($property('segment', 'direction')), $catalog['directions']],
            'segment.path_shape' => [$stringEnum($property('segment', 'path_shape')), $catalog['path_shapes']],
            'segment.easing' => [$stringEnum($property('segment', 'easing')), $catalog['easings']],
            'segment.join' => [$stringEnum($property('segment', 'join')), $catalog['joins']],
            'segment.param_keys' => [$arrayEnum($property('segment', 'param_keys')), $params],
            'effect.technique' => [$stringEnum($property('effect', 'technique')), $catalog['effects']['techniques'] ?? null],
            'effect.direction' => [$stringEnum($property('effect', 'direction')), $catalog['directions']],
            'effect.easing' => [$stringEnum($property('effect', 'easing')), $catalog['easings']],
            'effect.param_keys' => [$arrayEnum($property('effect', 'param_keys')), $params],
        ];

        foreach ($held as $name => [$schema, $expected]) {
            if ($schema !== $expected) {
                return "enum {$name} của schema không phải enum chuỗi đúng danh sách của catalog camera {$catalog['version']}";
            }
        }

        return null;
    }

    /**
     * @param  mixed  $node  a schema of the answer, decoded as arrays
     * @return ?list<mixed> every value the schema takes when they are finitely many — the enum or const its type allows, null for type null, the values of its anyOf branches together; null when it takes values without end or its shape is not one of these
     */
    private static function valuesOf(mixed $node): ?array
    {
        if (! is_array($node)) {
            return null;
        }

        if (array_key_exists('anyOf', $node)) {
            if (! is_array($node['anyOf']) || $node['anyOf'] === [] || ! array_is_list($node['anyOf'])) {
                return null;
            }

            $values = [];

            foreach ($node['anyOf'] as $branch) {
                $branchValues = self::valuesOf($branch);

                if ($branchValues === null) {
                    return null;
                }

                $values = [...$values, ...$branchValues];
            }

            return $values;
        }

        $types = array_key_exists('type', $node) ? (array) $node['type'] : null;

        if (array_key_exists('enum', $node)) {
            $listed = is_array($node['enum']) && array_is_list($node['enum']) ? $node['enum'] : null;
        } elseif (array_key_exists('const', $node)) {
            $listed = [$node['const']];
        } else {
            return $types === ['null'] ? [null] : null;
        }

        if ($listed === null) {
            return null;
        }

        if ($types === null) {
            return $listed;
        }

        return array_values(array_filter($listed, static fn (mixed $value): bool => array_intersect(self::jsonTypesOf($value), $types) !== []));
    }

    /**
     * @return list<string> the JSON Schema types a decoded JSON value is of
     */
    private static function jsonTypesOf(mixed $value): array
    {
        return match (true) {
            $value === null => ['null'],
            is_bool($value) => ['boolean'],
            is_int($value) => ['integer', 'number'],
            is_float($value) => ['number'],
            is_string($value) => ['string'],
            is_array($value) && array_is_list($value) => ['array'],
            default => ['object'],
        };
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string> the values as JSON, each once, in order
     */
    private static function sortedValues(array $values): array
    {
        $encoded = array_values(array_unique(array_map(static fn (mixed $value): string => (string) json_encode($value), $values)));
        sort($encoded);

        return $encoded;
    }

    /**
     * @param  array<string, string>  $fields  the fields the object must hold, each with the kind of its value
     * @param  array<string, string>  $slots  the fields written as slots, each with the kind of its one value: read back to null or that value before its kind is checked
     * @param  list<string>  $verticalModes  the vertical modes a slot of kind vertical_mode takes
     * @return ?array<string, mixed> the object read by the names of its fields, in the order of the contract, when every field is there, of its kind and no other field is — the order the answer wrote them in is not part of the contract; null with every error otherwise
     */
    private static function object(mixed $value, array $fields, string $path, string $subject, \Closure $fail, array $slots = [], array $verticalModes = []): ?array
    {
        $names = is_array($value) && ($value === [] || ! array_is_list($value)) ? array_map('strval', array_keys($value)) : null;
        $wanted = array_keys($fields);

        if ($names !== null) {
            sort($names);
            sort($wanted);
        }

        if ($names === null || $names !== $wanted) {
            $fail('object.1', $subject, $path, 'object có đúng các trường '.implode(', ', array_keys($fields)), is_array($value) ? array_keys($value) : $value);

            return null;
        }

        $value = array_replace(array_fill_keys(array_keys($fields), null), $value);

        $valid = true;

        foreach ($fields as $field => $kind) {
            if (isset($slots[$field])) {
                [$read, $value[$field]] = self::slot($value[$field], $slots[$field], $verticalModes, "{$path}.{$field}", $subject, $fail);

                if (! $read) {
                    $valid = false;

                    continue;
                }
            }

            $cell = $value[$field];
            $ok = match ($kind) {
                'string' => is_string($cell),
                '?string' => $cell === null || is_string($cell),
                'number' => self::number($cell),
                '?number' => $cell === null || self::number($cell),
                'time' => is_int($cell) && $cell >= 0,
                'text' => is_string($cell) && ! in_array(trim($cell), ['', '-'], true),
                'params' => self::pairs($cell, 'key', static fn (mixed $entry): bool => self::number($entry['value'] ?? null)),
                'refs' => self::pairs($cell, 'role', static fn (mixed $entry): bool => is_string($entry['ref'] ?? null) && $entry['ref'] !== ''),
            };

            if (! $ok) {
                $fail($kind === 'text' ? 'text.1' : 'type.1', $subject, "{$path}.{$field}", match ($kind) {
                    'string' => 'chuỗi', '?string' => 'chuỗi hoặc null', 'number' => 'số JSON hữu hạn', '?number' => 'số JSON hữu hạn hoặc null',
                    'time' => 'số nguyên JSON không âm (mili-giây trên phim)', 'text' => 'có nội dung, không để trống hay "-"',
                    'params' => 'danh sách {key, value} với value là số JSON', 'refs' => 'danh sách {role, ref}',
                }, $cell);
                $valid = false;
            }
        }

        return $valid ? $value : null;
    }

    /**
     * @param  mixed  $slot  the field as the answer wrote it
     * @param  string  $kind  the kind of the one value the slot may hold: string, number or vertical_mode
     * @param  list<string>  $verticalModes  the vertical modes a slot of kind vertical_mode takes
     * @return array{0: bool, 1: mixed} whether the slot is [] or a list of exactly one value of its kind, with null for [] and that value for [value] — 0 stays 0 and "" stays "", nothing is cast, trimmed or picked from a longer list; false and null with the error otherwise
     */
    private static function slot(mixed $slot, string $kind, array $verticalModes, string $path, string $subject, \Closure $fail): array
    {
        $item = match ($kind) {
            'string' => 'chuỗi',
            'number' => 'số JSON hữu hạn',
            'vertical_mode' => implode('/', $verticalModes),
        };

        if (! is_array($slot) || ! array_is_list($slot)) {
            $fail('slot.type', $subject, $path, "[] hoặc [{$item}]", $slot);

            return [false, null];
        }

        if (count($slot) > 1) {
            $fail('slot.cardinality', $subject, $path, "[] hoặc [{$item}] — tối đa một phần tử", count($slot).' phần tử: '.json_encode($slot, JSON_UNESCAPED_UNICODE));

            return [false, null];
        }

        if ($slot === []) {
            return [true, null];
        }

        $value = $slot[0];
        $held = match ($kind) {
            'string' => is_string($value),
            'number' => self::number($value),
            'vertical_mode' => is_string($value) && in_array($value, $verticalModes, true),
        };

        if (! $held) {
            $fail('slot.item', $subject, "{$path}.0", $item, $value);

            return [false, null];
        }

        return [true, $value];
    }

    /**
     * @return bool whether a value is a JSON number: an int or a finite float, never a boolean, a string or null
     */
    private static function number(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /**
     * @param  string  $name  the field that names each entry: key or role
     * @param  \Closure(array<string, mixed>): bool  $holds  whether the other field of an entry is of its kind
     * @return bool whether a value is a list of objects of exactly two fields, the named one a non-empty string
     */
    private static function pairs(mixed $value, string $name, \Closure $holds): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $entry) {
            if (! is_array($entry) || count($entry) !== 2 || ! is_string($entry[$name] ?? null) || $entry[$name] === '' || ! $holds($entry)) {
                return false;
            }
        }

        return true;
    }
}
