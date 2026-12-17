<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Inspiration\PhaseOneEvidence;

/**
 * What both 3D checks read the same way: the released schema with its values (types, enums, ranges), the values code
 * fixed in a draft, and the numbers of a document. Structure only: no text of an answer is ever judged.
 */
final class Moto3DStructure
{
    /** @var float how far a fixed number may move and still be the number given (a JSON round trip only) */
    public const TOLERANCE = 1e-9;

    /** @var int the most violations of one kind a check reports */
    public const MAX_ERRORS = 40;

    /**
     * @param  array<string, mixed>  $document
     * @return list<string> the violations of the document against the released schema file, values included
     */
    public static function schemaErrors(array $document, string $schemaFile, string $schemaId): array
    {
        $content = (string) file_get_contents(base_path($schemaFile));
        $decoded = json_decode(self::encode(self::typed($document, $schemaFile)));

        return array_slice(PhaseOneEvidence::schemaErrors(is_object($decoded) ? $decoded : (object) [], [['content' => $content, 'json_schema_id' => $schemaId]]), 0, self::MAX_ERRORS);
    }

    /** @var int how every document of the 3D module is written as JSON when it leaves PHP: text and slashes as they are, 1.0 kept 1.0, a value JSON cannot hold is an error */
    public const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var int how deep a schema is followed through, allOf, oneOf and if without taking a step into the value */
    private const SCHEMA_DEPTH = 24;

    /** @var array<string, array<string, mixed>> the released schema files read in this process, by file */
    private static array $schemas = [];

    /**
     * The one way a 3D model or a 3D plan leaves PHP as JSON. A record gives its document as PHP arrays, which no longer tell an
     * empty JSON object from an empty list; the released schema of the document does. The schema is walked beside the value
     * ($ref, properties, additionalProperties, items, prefixItems, allOf, oneOf, anyOf, if/then/else): an empty value where the
     * schema takes an object and no list becomes an empty object; an empty value where it takes a list, or both, or says
     * nothing, stays an empty list; a value that is not empty keeps the form PHP gives it, and every number, string, boolean
     * and null is left as it is. Nothing is repaired: a document the schema refuses is still refused after it.
     * The hash of a document (Moto3DModelDraft::hash(), Moto3DShotDraft::hash(), CanonicalJson) is taken from the arrays of the
     * record, before this, and CanonicalJson writes {} and [] alike, so a typed document read back hashes to the same pin.
     *
     * @param  mixed  $document  a manifest or a plan as a record or a request holds it
     * @param  string  $schemaFile  the released schema of the document, such as Moto3DShotDraft::SCHEMA_FILE
     * @return mixed the document for json_encode(): a stdClass wherever it is a JSON object, a list wherever it is a JSON list
     */
    public static function typed(mixed $document, string $schemaFile): mixed
    {
        $root = self::$schemas[$schemaFile] ??= (array) json_decode((string) file_get_contents(base_path($schemaFile)), true, 512, JSON_THROW_ON_ERROR);

        return self::cast($document, [$root], $root);
    }

    /** @return mixed a manifest of a 3D model (Moto3DModel@1.1.0, or @1.0.0 when it states that schema_version) typed by its schema, see typed() */
    public static function model(mixed $manifest): mixed
    {
        return self::typed($manifest, Moto3DModelDraft::schemaFile($manifest));
    }

    /** @return mixed a 3D shot plan (Moto3DShotPlan@1.0.0, or @1.1.0 when it states that schema_version) typed by its schema, see typed() */
    public static function plan(mixed $plan): mixed
    {
        return self::typed($plan, Moto3DShotDraft::schemaFile($plan));
    }

    /** @var string the internal schema of the execution that goes with a 3D plan revision (format moto-3d-execution-v1, contract moto/Moto3DExecution@1.0.0) */
    public const EXECUTION_SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DExecution-1.0.0.schema.json';

    /** @var string the of that schema */
    public const EXECUTION_SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DExecution';

    /** @return mixed the execution of a 3D plan revision (Moto3DExecution@1.0.0) typed by its schema, see typed() */
    public static function execution(mixed $execution): mixed
    {
        $version = is_array($execution) ? ($execution['schema_version'] ?? null) : ($execution->schema_version ?? null);

        return self::typed($execution, match ($version) {
            '1.1.0' => 'resources/ai/moto/3d/Moto3DExecution-1.1.0.schema.json',
            '1.2.0' => 'resources/ai/moto/3d/Moto3DExecution-1.2.0.schema.json',
            '1.6.0' => 'resources/ai/moto/3d/Moto3DExecution-1.6.0.schema.json',
            '1.7.0' => 'resources/ai/moto/3d/Moto3DExecution-1.7.0.schema.json',
            default => self::EXECUTION_SCHEMA_FILE,
        });
    }

    /**
     * What a page, the capture view or a whole-timeline preview hands the JS engine, with every document in it typed by its
     * schema: `model` a manifest, `plan` a plan, `execution` the execution of that plan, `models` manifests by id (always a
     * JSON object), `entries` rows of a timeline and `shots` shots of a sequence that each carry their own `model`, `plan`
     * and `execution`, `catalog` the environment catalogue, which is replaced by the released file with its own objects kept
     * (Moto3DEnvironmentCatalog::runtime()). A document that is null (a legacy run has `execution: null`) stays null; every
     * other key is left as it is.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the payload for a JSON answer or for encode()
     */
    public static function runtime(array $payload): array
    {
        $payload = self::documents($payload);

        if (is_array($payload['models'] ?? null)) {
            $payload['models'] = (object) array_map(self::model(...), $payload['models']);
        }

        foreach (['entries', 'shots'] as $rows) {
            if (is_array($payload[$rows] ?? null)) {
                $payload[$rows] = array_map(static fn (mixed $row): mixed => is_array($row) ? self::documents($row) : $row, $payload[$rows]);
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed> the row with its `model`, `plan` and `execution` typed by their schemas where they are documents; every other key as it was
     */
    private static function documents(array $row): array
    {
        if (array_key_exists('catalog', $row)) {
            $row['catalog'] = Moto3DEnvironmentCatalog::runtime($row['catalog_sha256'] ?? null);
        }
        foreach (['model' => self::model(...), 'plan' => self::plan(...), 'execution' => self::execution(...)] as $key => $typed) {
            if (is_array($row[$key] ?? null)) {
                $row[$key] = $typed($row[$key]);
            }
        }

        return $row;
    }

    /**
     * @param  mixed  $value  what typed() or runtime() gave, or any value that holds them
     * @param  int  $flags  more JSON flags, such as the JSON_HEX_* of a value written into a page
     * @return string the JSON of the value under the flags of the module (JSON)
     */
    public static function encode(mixed $value, int $flags = 0): string
    {
        return json_encode($value, self::JSON | $flags);
    }

    /**
     * @param  list<mixed>  $schemas  every schema the value is held to
     * @param  array<string, mixed>  $root  the schema file they are of, which a $ref points into
     */
    private static function cast(mixed $value, array $schemas, array $root): mixed
    {
        $given = $value instanceof \stdClass;

        if ($given) {
            $value = get_object_vars($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $nodes = [];

        foreach ($schemas as $schema) {
            $nodes = [...$nodes, ...self::applicable($schema, $value, $given, $root, 0)];
        }

        $object = $given || $value !== [] && ! array_is_list($value);

        if (! $given && $value === []) {
            $kinds = array_map(self::own(...), $nodes);
            $object = ! in_array(false, array_column($kinds, 0), true) && in_array(false, array_column($kinds, 1), true);
        }

        $typed = [];

        foreach ($value as $key => $item) {
            $inner = [];

            foreach ($nodes as $node) {
                $inner[] = match (true) {
                    $object && is_array($node['properties'] ?? null) && array_key_exists($key, $node['properties']) => $node['properties'][$key],
                    $object => $node['additionalProperties'] ?? null,
                    is_array($node['prefixItems'] ?? null) && array_key_exists($key, $node['prefixItems']) => $node['prefixItems'][$key],
                    default => $node['items'] ?? null,
                };
            }

            $typed[$key] = self::cast($item, array_values(array_filter($inner, 'is_array')), $root);
        }

        return $object ? (object) $typed : $typed;
    }

    /**
     * @param  array<int|string, mixed>  $value  the value the schema is read for
     * @param  bool  $given  whether the value came as an object
     * @return list<array<string, mixed>> the schema and every schema it brings in for that value: the target of its $ref, each part of its allOf, the then or the else its if chooses, and the one branch of its oneOf or anyOf that takes the form of the value; when several branches do, only the forms they take together
     */
    private static function applicable(mixed $schema, array $value, bool $given, array $root, int $depth): array
    {
        if (! is_array($schema) || $depth > self::SCHEMA_DEPTH) {
            return [];
        }

        $nodes = [$schema];
        $parts = is_array($schema['allOf'] ?? null) ? array_values($schema['allOf']) : [];

        if (is_string($schema['$ref'] ?? null)) {
            $parts[] = self::resolve($schema['$ref'], $root);
        }

        if (array_key_exists('if', $schema)) {
            $parts[] = self::holds($schema['if'], $value, $root, 0) ? ($schema['then'] ?? null) : ($schema['else'] ?? null);
        }

        foreach (['oneOf', 'anyOf'] as $choice) {
            if (! is_array($schema[$choice] ?? null)) {
                continue;
            }

            $object = $given || $value !== [] && ! array_is_list($value);
            $list = ! $given && $value !== [] && array_is_list($value);
            $fits = [];
            $forms = [false, false];

            foreach ($schema[$choice] as $branch) {
                [$takesObject, $takesList] = self::forms($branch, $root, 0);

                if ($object ? $takesObject : ($list ? $takesList : $takesObject || $takesList)) {
                    $fits[] = $branch;
                    $forms = [$forms[0] || $takesObject, $forms[1] || $takesList];
                }
            }

            if (count($fits) === 1) {
                $parts[] = $fits[0];
            } else {
                $nodes[] = ['type' => [...($forms[0] ? ['object'] : []), ...($forms[1] ? ['array'] : [])]];
            }
        }

        foreach ($parts as $part) {
            $nodes = [...$nodes, ...self::applicable($part, $value, $given, $root, $depth + 1)];
        }

        return $nodes;
    }

    /**
     * @param  array<string, mixed>  $node  one schema, read for its own keywords only
     * @return array{0: bool, 1: bool} whether it takes a JSON object and whether it takes a JSON list, by its type, const and enum; both when it names none of them
     */
    private static function own(array $node): array
    {
        $object = true;
        $list = true;

        if (array_key_exists('type', $node)) {
            $object = in_array('object', (array) $node['type'], true);
            $list = in_array('array', (array) $node['type'], true);
        }

        foreach ([array_key_exists('const', $node) ? [$node['const']] : null, is_array($node['enum'] ?? null) ? $node['enum'] : null] as $values) {
            if ($values !== null) {
                $object = $object && array_filter($values, static fn (mixed $one): bool => is_array($one) && ($one === [] || ! array_is_list($one))) !== [];
                $list = $list && array_filter($values, static fn (mixed $one): bool => is_array($one) && array_is_list($one)) !== [];
            }
        }

        return [$object, $list];
    }

    /**
     * @return array{0: bool, 1: bool} whether a schema takes a JSON object and whether it takes a JSON list, its $ref, allOf, oneOf and anyOf followed; both when it cannot be told
     */
    private static function forms(mixed $schema, array $root, int $depth): array
    {
        if (! is_array($schema) || $depth > self::SCHEMA_DEPTH) {
            return [true, true];
        }

        [$object, $list] = self::own($schema);
        $every = is_array($schema['allOf'] ?? null) ? array_values($schema['allOf']) : [];

        if (is_string($schema['$ref'] ?? null)) {
            $every[] = self::resolve($schema['$ref'], $root);
        }

        foreach ($every as $part) {
            [$partObject, $partList] = self::forms($part, $root, $depth + 1);
            $object = $object && $partObject;
            $list = $list && $partList;
        }

        foreach (['oneOf', 'anyOf'] as $choice) {
            if (is_array($schema[$choice] ?? null)) {
                $any = array_map(static fn (mixed $branch): array => self::forms($branch, $root, $depth + 1), $schema[$choice]);
                $object = $object && in_array(true, array_column($any, 0), true);
                $list = $list && in_array(true, array_column($any, 1), true);
            }
        }

        return [$object, $list];
    }

    /**
     * @return bool whether a value meets the condition of an `if`, read for the keywords the released schemas put there: properties, required, const, enum, pattern, type and $ref. A condition with any other keyword is not taken as met
     */
    private static function holds(mixed $condition, mixed $value, array $root, int $depth): bool
    {
        if (! is_array($condition) || $depth > self::SCHEMA_DEPTH) {
            return $condition === true;
        }

        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        foreach ($condition as $keyword => $rule) {
            $met = match ($keyword) {
                'description', 'title', '$comment' => true,
                '$ref' => is_string($rule) && self::holds(self::resolve($rule, $root), $value, $root, $depth + 1),
                'const' => self::same($rule, $value) && is_array($rule) === is_array($value),
                'enum' => is_array($rule) && array_filter($rule, static fn (mixed $one): bool => self::same($one, $value) && is_array($one) === is_array($value)) !== [],
                'pattern' => ! is_string($value) || is_string($rule) && @preg_match('/'.str_replace('/', '\/', $rule).'/u', $value) === 1,
                'type' => array_filter((array) $rule, static fn (mixed $type): bool => match ($type) {
                    'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                    'array' => is_array($value) && array_is_list($value),
                    'string' => is_string($value),
                    'boolean' => is_bool($value),
                    'null' => $value === null,
                    'integer' => is_int($value) || is_float($value) && floor($value) === $value,
                    'number' => is_int($value) || is_float($value),
                    default => false,
                }) !== [],
                'required' => is_array($rule) && is_array($value) && array_diff($rule, array_keys($value)) === [],
                'properties' => is_array($rule) && (! is_array($value) || array_filter(array_keys($rule), static fn (int|string $name): bool => array_key_exists($name, $value) && ! self::holds($rule[$name], $value[$name], $root, $depth + 1)) === []),
                default => false,
            };

            if (! $met) {
                return false;
            }
        }

        return true;
    }

    /** @return mixed the schema a $ref of the file points at ("#/$defs/…"), null when it points nowhere in the file */
    private static function resolve(string $ref, array $root): mixed
    {
        if (! str_starts_with($ref, '#')) {
            return null;
        }

        [$found, $schema] = self::at($root, substr($ref, 1));

        return $found ? $schema : null;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{values: array<string, mixed>, items: list<array{list: string, key: string, value: array<string, mixed>, fields: ?list<string>}>}  $fixed
     * @return list<string> every fixed value the document does not give back as it was given: a value by its JSON pointer, an item of a list by its key and the fields that are fixed
     */
    public static function fixedErrors(array $document, array $fixed): array
    {
        $errors = [];

        foreach ($fixed['values'] as $pointer => $value) {
            [$found, $actual] = self::at($document, (string) $pointer);

            if (! $found || ! self::same($value, $actual)) {
                $errors[] = "{$pointer}: giá trị nguồn/công thức đã đổi hoặc bị bỏ — phải giữ nguyên ".self::show($value).'.';
            }
        }

        foreach ($fixed['items'] as $rule) {
            [$found, $list] = self::at($document, $rule['list']);
            $wanted = $rule['fields'] === null ? $rule['value'] : array_intersect_key($rule['value'], array_flip($rule['fields']));
            $matched = false;

            foreach ($found && is_array($list) ? $list : [] as $item) {
                if (is_array($item) && self::same($rule['value'][$rule['key']] ?? null, $item[$rule['key']] ?? null) && self::same($wanted, array_intersect_key($item, $wanted))) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                $errors[] = "{$rule['list']}: mục {$rule['key']} = ".self::show($rule['value'][$rule['key']] ?? null).' do code ghi đã đổi hoặc bị bỏ'.($rule['fields'] === null ? '' : ' (giữ '.implode(', ', $rule['fields']).')').'.';
            }
        }

        return array_slice($errors, 0, self::MAX_ERRORS);
    }

    /**
     * @return array{0: bool, 1: mixed} whether the JSON pointer names a value of the document, and that value
     */
    public static function at(array $document, string $pointer): array
    {
        $node = $document;

        foreach ($pointer === '' ? [] : explode('/', ltrim($pointer, '/')) as $step) {
            $step = str_replace(['~1', '~0'], ['/', '~'], $step);

            if (! is_array($node) || ! array_key_exists(ctype_digit($step) ? (int) $step : $step, $node)) {
                return [false, null];
            }

            $node = $node[ctype_digit($step) ? (int) $step : $step];
        }

        return [true, $node];
    }

    /** @return bool whether two decoded JSON values are the same: numbers within TOLERANCE, objects key by key, lists in order */
    public static function same(mixed $a, mixed $b): bool
    {
        if (is_object($a)) {
            $a = (array) $a;
        }

        if (is_object($b)) {
            $b = (array) $b;
        }

        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return abs((float) $a - (float) $b) <= self::TOLERANCE * max(1.0, abs((float) $a));
        }

        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b) || array_is_list($a) !== array_is_list($b) && ($a !== [] && $b !== [])) {
                return false;
            }

            foreach ($a as $key => $value) {
                if (! array_key_exists($key, $b) || ! self::same($value, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * @return list<string> every number of the document that is not finite, by path
     */
    public static function infiniteNumbers(mixed $node, string $path = ''): array
    {
        if (is_float($node)) {
            return is_finite($node) ? [] : [($path === '' ? '/' : $path).': số không hữu hạn.'];
        }

        if (! is_array($node)) {
            return [];
        }

        $errors = [];

        foreach ($node as $key => $value) {
            $errors = [...$errors, ...self::infiniteNumbers($value, $path.'/'.$key)];
        }

        return $errors;
    }

    /**
     * @param  string  $code  the key of the rule, the same in the PHP checks and the JS runtime
     * @param  string  $path  the JSON pointer of what breaks it
     * @return array{code: string, path: string, message: string}
     */
    public static function problem(string $code, string $path, string $message): array
    {
        return ['code' => $code, 'path' => $path, 'message' => $message];
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @return list<string> each problem as the line a screen shows: its path, then its message
     */
    public static function lines(array $problems): array
    {
        return array_values(array_map(static fn (array $problem): string => $problem['path'] === '' ? $problem['message'] : $problem['path'].': '.$problem['message'], $problems));
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array{code: string, path: string, message: string}> the violations of the released schema file, each under the pointer the validator names
     */
    public static function schemaProblems(array $document, string $schemaFile, string $schemaId): array
    {
        return array_map(static function (string $error): array {
            [$path, $message] = array_pad(explode(': ', $error, 2), 2, '');

            return self::problem('schema.invalid', $path === '(gốc)' ? '' : $path, 'Schema: '.($message === '' ? $error : $message));
        }, self::schemaErrors($document, $schemaFile, $schemaId));
    }

    /**
     * @return list<array{code: string, path: string, message: string}> every number of the document that is not finite
     */
    public static function infiniteProblems(array $document): array
    {
        return array_map(static function (string $error): array {
            [$path, $message] = array_pad(explode(': ', $error, 2), 2, '');

            return self::problem('number.not_finite', $path, $message);
        }, self::infiniteNumbers($document));
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array{values: array<string, mixed>, items: list<array<string, mixed>>}  $fixed
     * @return list<array{code: string, path: string, message: string}> every fixed value of the draft the document changed or dropped
     */
    public static function fixedProblems(array $document, array $fixed): array
    {
        return array_map(static function (string $error): array {
            [$path, $message] = array_pad(explode(': ', $error, 2), 2, '');

            return self::problem('source.changed', $path, $message);
        }, self::fixedErrors($document, $fixed));
    }

    /** @return bool whether the value is a list of three finite numbers */
    public static function vec3(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 3 && array_filter($value, static fn (mixed $n): bool => ! Moto3DCoordinates::finite($n)) === [];
    }

    private static function show(mixed $value): string
    {
        $text = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_strlen($text) > 160 ? mb_substr($text, 0, 157).'…' : $text;
    }
}
