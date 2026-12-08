<?php

declare(strict_types=1);

namespace App\Video\Moto;

use RuntimeException;

/**
 * The operation catalog of the Phase 6 staging (moto-scene-operations-v1): the operations an action may take, the
 * staging roles each one fills with source references, how each role turns into a binding of the 3D execution and
 * how far that mapping goes, and the one vocabulary of every coded cell of a moto-scenes-v4 answer. The release pins
 * the file by version and hash (MotoPipelineRelease::sceneOperations()); a run keeps the content it was made with in
 * its context, so the input, the prompt and the check of one run read the same lists.
 */
final class MotoSceneOperations
{
    public const FORMAT = 'moto-scene-operations-v1';

    /** @var list<string> the reference kinds of a staging reference, in the order of the contract */
    public const REF_KINDS = ['character', 'vehicle', 'part', 'object', 'prop'];

    /** @var list<string> the vocabulary lists every catalog must declare */
    public const VOCABULARY_KEYS = ['basis', 'hand', 'paces', 'resource_kinds', 'relations', 'poses', 'presence', 'state_properties', 'connection_changes', 'transition_kinds', 'blocking', 'moments'];

    /** @var list<string> the keys of an operation, in the order of the contract */
    public const OPERATION_KEYS = ['id', 'description', 'actor_kinds', 'actor_role', 'actor_count', 'staging_roles', 'detail_unknown_allowed', 'execution_kind', 'behavior_id', 'execution_requirements', 'support_status', 'limits'];

    /** @var string the accepts value of a reference kind a behavior takes as it is */
    public const DIRECT = 'direct';

    /** @var list<string> the actor kinds an operation may name */
    public const ACTOR_KINDS = ['character', 'vehicle'];

    /** @var list<string> the cells of a detail row that an operation may let be "unknown" */
    public const DETAIL_UNKNOWN_CELLS = ['hand', 'start_condition', 'end_condition', 'result'];

    /**
     * @param  array<string, mixed>  $catalog  the content of a catalog file
     * @return list<string> why the catalog cannot be read as moto-scene-operations-v1, empty when it can
     */
    public static function problems(array $catalog): array
    {
        $problems = [];

        if (($catalog['format'] ?? null) !== self::FORMAT || ! is_string($catalog['version'] ?? null)) {
            $problems[] = 'format phải là '.self::FORMAT.' và có version.';
        }

        if (! is_array($catalog['ref_kinds'] ?? null) || array_keys($catalog['ref_kinds']) !== self::REF_KINDS) {
            $problems[] = 'ref_kinds phải khai đúng '.implode(', ', self::REF_KINDS).' theo thứ tự.';
        }

        $vocabulary = is_array($catalog['vocabulary'] ?? null) ? $catalog['vocabulary'] : [];

        foreach (self::VOCABULARY_KEYS as $key) {
            if (! is_array($vocabulary[$key] ?? null) || $vocabulary[$key] === [] || array_is_list($vocabulary[$key])) {
                $problems[] = "vocabulary.{$key} phải là danh sách giá trị có mô tả.";
            }
        }

        foreach ((array) ($vocabulary['state_properties'] ?? []) as $property => $definition) {
            $kinds = is_array($definition) ? ($definition['subject_kinds'] ?? null) : null;
            $values = is_array($definition) ? ($definition['values'] ?? null) : null;

            if (! is_array($kinds) || $kinds === [] || array_diff($kinds, self::REF_KINDS) !== [] || ! is_array($values) || $values === [] || array_is_list($values)) {
                $problems[] = "vocabulary.state_properties.{$property} phải có subject_kinds thuộc ".implode(', ', self::REF_KINDS).' và values có mô tả.';
            }
        }

        $parentRelations = $catalog['parent_relations'] ?? null;

        if (! is_array($parentRelations) || $parentRelations === [] || ! array_is_list($parentRelations) || array_diff($parentRelations, array_keys((array) ($vocabulary['relations'] ?? []))) !== []) {
            $problems[] = 'parent_relations phải là danh sách quan hệ có trong vocabulary.relations.';
        }

        $conversions = $catalog['reference_conversions'] ?? null;

        if (! is_array($conversions) || ($conversions !== [] && array_is_list($conversions))) {
            $problems[] = 'reference_conversions phải là danh sách chuyển đổi theo id.';
            $conversions = [];
        }

        foreach ($conversions as $conversionId => $conversion) {
            $toKinds = is_array($conversion) ? ($conversion['to_kinds'] ?? null) : null;

            if (! is_string($conversion['description'] ?? null) || ! is_array($toKinds) || $toKinds === [] || ! array_is_list($toKinds) || array_filter($toKinds, 'is_string') !== $toKinds || ! array_key_exists('converter', $conversion) || ($conversion['converter'] !== null && ! is_string($conversion['converter']))) {
                $problems[] = "reference_conversions.{$conversionId}: cần description, to_kinds không rỗng và converter là chuỗi hoặc null.";
            }
        }

        $kinds = array_keys((array) ($catalog['execution_kinds'] ?? []));
        $statuses = array_keys((array) ($catalog['support_statuses'] ?? []));
        $seen = [];

        foreach ((array) ($catalog['operations'] ?? []) as $index => $operation) {
            $id = is_array($operation) && is_string($operation['id'] ?? null) ? $operation['id'] : "#{$index}";

            if (! is_array($operation) || array_keys($operation) !== self::OPERATION_KEYS) {
                $problems[] = "operation {$id}: cần đúng các khoá ".implode(', ', self::OPERATION_KEYS).'.';

                continue;
            }

            if (isset($seen[$id])) {
                $problems[] = "operation {$id} khai hai lần.";
            }

            $seen[$id] = true;
            $roles = [];

            foreach ((array) $operation['staging_roles'] as $role) {
                $name = is_array($role) ? ($role['role'] ?? null) : null;

                if (! is_string($name) || $name === '' || isset($roles[$name]) || ! is_array($role['ref_kinds'] ?? null) || $role['ref_kinds'] === [] || array_diff($role['ref_kinds'], self::REF_KINDS) !== [] || ! is_bool($role['required'] ?? null) || ! is_bool($role['unknown_allowed'] ?? null)) {
                    $problems[] = "operation {$id}: mỗi staging role cần role riêng, ref_kinds thuộc ".implode(', ', self::REF_KINDS).', required và unknown_allowed kiểu bool.';

                    continue;
                }

                $roles[$name] = $role;
            }

            if (! is_array($operation['actor_kinds']) || array_diff($operation['actor_kinds'], self::ACTOR_KINDS) !== []) {
                $problems[] = "operation {$id}: actor_kinds chỉ gồm ".implode(', ', self::ACTOR_KINDS).'.';
            } elseif ($operation['actor_kinds'] === [] ? $operation['actor_role'] !== '' : ! isset($roles[$operation['actor_role']]) || array_diff($roles[$operation['actor_role']]['ref_kinds'], $operation['actor_kinds']) !== []) {
                $problems[] = "operation {$id}: actor_role phải là một staging role có ref_kinds thuộc actor_kinds, hoặc rỗng khi không có actor_kinds.";
            }

            if (! is_int($operation['actor_count']) || ($operation['actor_kinds'] === [] ? $operation['actor_count'] !== 0 : $operation['actor_count'] < 1)) {
                $problems[] = "operation {$id}: actor_count là số actor_refs của một hành động — 0 khi không có actor_kinds, từ 1 khi có.";
            }

            if (! is_array($operation['detail_unknown_allowed']) || array_diff($operation['detail_unknown_allowed'], self::DETAIL_UNKNOWN_CELLS) !== []) {
                $problems[] = "operation {$id}: detail_unknown_allowed chỉ gồm ".implode(', ', self::DETAIL_UNKNOWN_CELLS).'.';
            }

            if (! in_array($operation['execution_kind'], $kinds, true) || ! in_array($operation['support_status'], $statuses, true)) {
                $problems[] = "operation {$id}: execution_kind hoặc support_status không có trong catalog.";
            }

            if ($operation['behavior_id'] !== null && ! is_string($operation['behavior_id'])) {
                $problems[] = "operation {$id}: behavior_id là chuỗi hoặc null.";
            }

            foreach ((array) ($operation['execution_requirements']['bindings'] ?? null) as $binding) {
                $from = is_array($binding) ? ($binding['from'] ?? null) : null;

                if (! is_string($from) || (str_starts_with($from, 'role:') && ! isset($roles[substr($from, 5)]))) {
                    $problems[] = "operation {$id}: binding ".json_encode($binding).' lấy từ một staging role không có.';

                    continue;
                }

                if (! str_starts_with($from, 'role:')) {
                    if (array_key_exists('accepts', $binding)) {
                        $problems[] = "operation {$id}: binding {$from} không lấy từ staging role nên không có accepts.";
                    }

                    continue;
                }

                $accepts = $binding['accepts'] ?? null;
                $roleKinds = $roles[substr($from, 5)]['ref_kinds'];

                if (! is_array($accepts) || $accepts === [] || array_is_list($accepts) || array_diff(array_keys($accepts), $roleKinds) !== [] || array_diff($roleKinds, array_keys($accepts)) !== []) {
                    $problems[] = "operation {$id}: binding {$from} cần accepts khai đúng mọi loại tham chiếu của role (".implode(', ', $roleKinds).').';

                    continue;
                }

                foreach ($accepts as $refKind => $accepted) {
                    if (! is_string($accepted) || ($accepted !== self::DIRECT && ! isset($conversions[$accepted]))) {
                        $problems[] = "operation {$id}: binding {$from} nhận {$refKind} bằng ".json_encode($accepted).' — chỉ được '.self::DIRECT.' hoặc một id trong reference_conversions.';
                    }
                }
            }
        }

        if ($seen === []) {
            $problems[] = 'Catalog không có operation nào.';
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, mixed> the catalog when it can be read
     *
     * @throws RuntimeException naming every problem when it cannot: no run, no model call
     */
    public static function require(array $catalog): array
    {
        $problems = self::problems($catalog);

        if ($problems !== []) {
            throw new RuntimeException('Catalog operation không đọc được: '.implode('; ', $problems).' — không gọi model.');
        }

        return $catalog;
    }

    /**
     * @param  array<string, mixed>  $catalog  a readable catalog
     * @return array{version: string, ref_kinds: array<string, array{form: string, description: string}>, vocabulary: array<string, mixed>, parent_relations: list<string>, operations: list<array<string, mixed>>} what the model is sent: the reference kinds, the vocabulary, the relations that make the anchor a parent, and every operation with its description, actor kinds, actor role, actor count, staging roles and the detail cells it may leave unknown; nothing of the execution
     */
    public static function forModel(array $catalog): array
    {
        return [
            'version' => (string) $catalog['version'],
            'ref_kinds' => array_map(static fn (array $kind): array => ['form' => (string) $kind['form'], 'description' => (string) $kind['description']], (array) $catalog['ref_kinds']),
            'vocabulary' => (array) $catalog['vocabulary'],
            'parent_relations' => self::parentRelations($catalog),
            'operations' => array_values(array_map(
                static fn (array $operation): array => array_intersect_key($operation, array_flip(['id', 'description', 'actor_kinds', 'actor_role', 'actor_count', 'staging_roles', 'detail_unknown_allowed'])),
                (array) $catalog['operations'],
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return list<string> the placement relations that make the anchor the parent of the subject
     */
    public static function parentRelations(array $catalog): array
    {
        return array_values(array_map('strval', (array) ($catalog['parent_relations'] ?? [])));
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, array{description: string, to_kinds: list<string>, converter: ?string}> every reference conversion by its id
     */
    public static function conversions(array $catalog): array
    {
        return (array) ($catalog['reference_conversions'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, array<string, mixed>> every operation by its id
     */
    public static function operations(array $catalog): array
    {
        return array_column((array) $catalog['operations'], null, 'id');
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @param  string  $list  a key of the vocabulary
     * @return list<string> the values of that list
     */
    public static function values(array $catalog, string $list): array
    {
        return array_values(array_map('strval', array_keys((array) ($catalog['vocabulary'][$list] ?? []))));
    }
}
