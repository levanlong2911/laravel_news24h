<?php

declare(strict_types=1);

namespace App\Video\Llm;

/**
 * What of a JSON Schema sent in output_config.format the Anthropic Messages API is known to refuse, found before a
 * request is sent. The schema is read as it is and never changed; nothing here calls the network, the database or a
 * provider. Every node of the schema is read where it stands — properties, items, $defs, definitions and each branch
 * of an anyOf, with what stands beside a $ref — and every local $ref is followed with the stack of the references in
 * progress, so a definition used many times is not taken for a recursion. The schema a $ref points to is read where it
 * stands as well, wherever that is in the document, and each node is read once.
 */
final class AnthropicSchemaCompatibility
{
    public const ENUM_UNION_TYPE = 'schema.anthropic.enum_union_type';

    public const ANYOF_SHAPE = 'schema.anthropic.anyof_shape';

    public const REF_MISSING = 'schema.anthropic.ref_missing';

    public const REF_CYCLE = 'schema.anthropic.ref_cycle';

    public const OBJECT_OPEN = 'schema.anthropic.object_open';

    /** @var list<string> the keywords that give a value its shape, so beside an anyOf they conflict with its branches */
    private const BESIDE_ANY_OF = ['type', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'items', '$ref'];

    /** @var list<string> the keywords a branch of an anyOf holds at least one of to be a schema this check reads */
    private const BRANCH_KEYWORDS = ['type', 'enum', 'const', '$ref', 'anyOf'];

    /** @var list<string> the keywords whose value holds named schemas that are definitions, not part of the value */
    private const DEFINITION_KEYWORDS = ['$defs', 'definitions'];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param  string  $schemaContent  the schema as it is sent
     * @return list<array{code: string, path: string, message: string}> each problem with the JSON pointer of the node it stands at; [] when the rules this check holds find none
     *
     * @throws \JsonException when the content is not JSON
     */
    public static function problems(string $schemaContent): array
    {
        $root = json_decode($schemaContent, false, 512, JSON_THROW_ON_ERROR);
        $problems = [];
        $definitions = [];
        $read = [];

        self::readNode($root, $root, '#', $problems, $definitions, $read);

        $explored = [];
        self::followReferences($root, $root, '#', ['#'], $problems, $definitions, $read, $explored);
        $explored['#'] = true;

        while (($unexplored = array_diff_key($definitions, $explored)) !== []) {
            foreach ($unexplored as $pointer => $definition) {
                if (! isset($explored[$pointer])) {
                    self::followReferences($definition, $root, $pointer, [$pointer], $problems, $definitions, $read, $explored);
                    $explored[$pointer] = true;
                }
            }
        }

        return $problems;
    }

    /**
     * @param  mixed  $node  a node of the schema, decoded with its objects as objects
     * @param  mixed  $root  the whole schema the local $ref of the node resolve in
     * @param  string  $path  the JSON pointer of the node
     * @param  list<array{code: string, path: string, message: string}>  $problems  the problems found so far
     * @param  array<string, mixed>  $definitions  the definitions found so far, by their JSON pointer
     * @param  array<string, true>  $read  the JSON pointers of the nodes read so far
     */
    private static function readNode(mixed $node, mixed $root, string $path, array &$problems, array &$definitions, array &$read): void
    {
        if (! $node instanceof \stdClass || isset($read[$path])) {
            return;
        }

        $read[$path] = true;

        if (property_exists($node, '$ref') && self::resolve($root, $node->{'$ref'}) === null) {
            self::add($problems, self::REF_MISSING, "{$path}/\$ref", '$ref '.json_encode($node->{'$ref'}, self::JSON).' không trỏ tới schema con nào trong schema này');
        }

        if (property_exists($node, 'type') && is_array($node->type) && property_exists($node, 'enum')) {
            self::add($problems, self::ENUM_UNION_TYPE, $path, 'type dạng mảng '.json_encode($node->type, self::JSON).' đi cùng enum '.json_encode($node->enum, self::JSON).' — Anthropic từ chối enum đặt cạnh type dạng mảng');
        }

        if (self::takesObject($node) && ($node->additionalProperties ?? null) !== false) {
            self::add($problems, self::OBJECT_OPEN, $path, 'object không đóng khoá: additionalProperties phải là false khi gửi Anthropic, đang là '.(property_exists($node, 'additionalProperties') ? json_encode($node->additionalProperties, self::JSON) : 'không khai'));
        }

        if (property_exists($node, 'anyOf')) {
            self::readAnyOf($node, $root, $path, $problems, $definitions, $read);
        }

        if (($node->properties ?? null) instanceof \stdClass) {
            foreach (get_object_vars($node->properties) as $name => $property) {
                self::readNode($property, $root, "{$path}/properties/".self::escape((string) $name), $problems, $definitions, $read);
            }
        }

        self::readItems($node, $root, $path, $problems, $definitions, $read);

        foreach (self::DEFINITION_KEYWORDS as $keyword) {
            if (($node->{$keyword} ?? null) instanceof \stdClass) {
                foreach (get_object_vars($node->{$keyword}) as $name => $definition) {
                    $pointer = "{$path}/{$keyword}/".self::escape((string) $name);
                    $definitions[$pointer] = $definition;
                    self::readNode($definition, $root, $pointer, $problems, $definitions, $read);
                }
            }
        }
    }

    /**
     * @param  \stdClass  $node  a node that holds anyOf
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @param  array<string, mixed>  $definitions
     * @param  array<string, true>  $read
     */
    private static function readAnyOf(\stdClass $node, mixed $root, string $path, array &$problems, array &$definitions, array &$read): void
    {
        $branches = $node->anyOf;

        if (! is_array($branches) || $branches === [] || ! array_is_list($branches)) {
            self::add($problems, self::ANYOF_SHAPE, "{$path}/anyOf", 'anyOf phải là một danh sách schema không rỗng, đang là '.json_encode($branches, self::JSON));

            return;
        }

        $beside = array_values(array_filter(self::BESIDE_ANY_OF, static fn (string $keyword): bool => property_exists($node, $keyword)));

        if ($beside !== []) {
            self::add($problems, self::ANYOF_SHAPE, $path, 'anyOf đứng cùng cấp với '.implode(', ', $beside).' — ràng buộc của giá trị phải nằm trong từng nhánh của anyOf');
        }

        foreach ($branches as $index => $branch) {
            $branchPath = "{$path}/anyOf/{$index}";

            if (! $branch instanceof \stdClass) {
                self::add($problems, self::ANYOF_SHAPE, $branchPath, 'nhánh của anyOf phải là một object schema, đang là '.json_encode($branch, self::JSON));

                continue;
            }

            if (array_intersect(self::BRANCH_KEYWORDS, array_keys(get_object_vars($branch))) === []) {
                self::add($problems, self::ANYOF_SHAPE, $branchPath, 'nhánh của anyOf không khai '.implode(', ', self::BRANCH_KEYWORDS).' nên không phải schema bộ kiểm đọc được');
            }

            self::readNode($branch, $root, $branchPath, $problems, $definitions, $read);
        }
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @param  array<string, mixed>  $definitions
     * @param  array<string, true>  $read
     */
    private static function readItems(\stdClass $node, mixed $root, string $path, array &$problems, array &$definitions, array &$read): void
    {
        if (! property_exists($node, 'items')) {
            return;
        }

        if ($node->items instanceof \stdClass) {
            self::readNode($node->items, $root, "{$path}/items", $problems, $definitions, $read);

            return;
        }

        if (is_array($node->items)) {
            foreach ($node->items as $index => $item) {
                self::readNode($item, $root, "{$path}/items/{$index}", $problems, $definitions, $read);
            }
        }
    }

    /**
     * @param  mixed  $node  a node the value is checked by
     * @param  string  $path  the JSON pointer of the node
     * @param  list<string>  $stack  the JSON pointers of the references in progress, the start of the walk first
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @param  array<string, mixed>  $definitions
     * @param  array<string, true>  $read  the JSON pointers of the nodes read so far: the target of a reference not read yet is read where it stands
     * @param  array<string, true>  $explored  the JSON pointers whose every reference has been followed
     */
    private static function followReferences(mixed $node, mixed $root, string $path, array $stack, array &$problems, array &$definitions, array &$read, array &$explored): void
    {
        if (! $node instanceof \stdClass) {
            return;
        }

        if (property_exists($node, '$ref') && ($target = self::resolve($root, $node->{'$ref'})) !== null) {
            [$schema, $pointer] = $target;

            if (in_array($pointer, $stack, true)) {
                self::add($problems, self::REF_CYCLE, "{$path}/\$ref", '$ref '.json_encode($node->{'$ref'}, self::JSON).' quay lại '.$pointer.' khi '.$pointer.' còn đang được duyệt — tham chiếu vòng (đệ quy)');
            } elseif (! isset($explored[$pointer])) {
                self::readNode($schema, $root, $pointer, $problems, $definitions, $read);
                self::followReferences($schema, $root, $pointer, [...$stack, $pointer], $problems, $definitions, $read, $explored);
                $explored[$pointer] = true;
            }
        }

        if (($node->properties ?? null) instanceof \stdClass) {
            foreach (get_object_vars($node->properties) as $name => $property) {
                self::followReferences($property, $root, "{$path}/properties/".self::escape((string) $name), $stack, $problems, $definitions, $read, $explored);
            }
        }

        if (($node->items ?? null) instanceof \stdClass) {
            self::followReferences($node->items, $root, "{$path}/items", $stack, $problems, $definitions, $read, $explored);
        } elseif (is_array($node->items ?? null)) {
            foreach ($node->items as $index => $item) {
                self::followReferences($item, $root, "{$path}/items/{$index}", $stack, $problems, $definitions, $read, $explored);
            }
        }

        if (is_array($node->anyOf ?? null)) {
            foreach ($node->anyOf as $index => $branch) {
                self::followReferences($branch, $root, "{$path}/anyOf/{$index}", $stack, $problems, $definitions, $read, $explored);
            }
        }
    }

    /**
     * @param  mixed  $reference  the value of a $ref
     * @return ?array{0: \stdClass, 1: string} the schema a local reference points to and its JSON pointer, written as the paths of this check write it; null when the reference is not a local JSON pointer to a schema object
     */
    private static function resolve(mixed $root, mixed $reference): ?array
    {
        if (! is_string($reference) || ($reference !== '#' && ! str_starts_with($reference, '#/'))) {
            return null;
        }

        $node = $root;
        $pointer = '#';

        foreach ($reference === '#' ? [] : explode('/', substr($reference, 2)) as $segment) {
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));

            if ($node instanceof \stdClass && property_exists($node, $name)) {
                $node = $node->{$name};
            } elseif (is_array($node) && preg_match('/\A(0|[1-9][0-9]*)\z/', $name) === 1 && array_key_exists((int) $name, $node)) {
                $node = $node[(int) $name];
            } else {
                return null;
            }

            $pointer .= '/'.self::escape($name);
        }

        return $node instanceof \stdClass ? [$node, $pointer] : null;
    }

    private static function takesObject(\stdClass $node): bool
    {
        $type = $node->type ?? null;

        return $type === 'object' || (is_array($type) && in_array('object', $type, true));
    }

    private static function escape(string $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     */
    private static function add(array &$problems, string $code, string $path, string $message): void
    {
        foreach ($problems as $problem) {
            if ($problem['code'] === $code && $problem['path'] === $path) {
                return;
            }
        }

        $problems[] = ['code' => $code, 'path' => $path, 'message' => $message];
    }
}
