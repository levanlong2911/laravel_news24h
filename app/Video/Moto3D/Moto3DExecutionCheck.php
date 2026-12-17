<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use Throwable;

final class Moto3DExecutionCheck
{
    public const VERSION = 'moto-3d-execution-check-v1';

    public const FORMAT = 'moto-3d-execution-v1';

    public const SCHEMA_VERSION = '1.0.0';

    public const CONTRACT = 'moto/Moto3DExecution@1.0.0';

    public const SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DExecution-1.0.0.schema.json';

    public const SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DExecution';

    /** @var string the execution a hand closes on a tool in at the hold the behavior library fits to it (hand_actions[].hold); one without such a hold stays at SCHEMA_VERSION */
    public const HOLDS_VERSION = '1.7.0';

    public static function schemaFile(array $execution): string
    {
        return match ($execution['schema_version'] ?? null) {
            '1.1.0' => 'resources/ai/moto/3d/Moto3DExecution-1.1.0.schema.json',
            '1.2.0' => 'resources/ai/moto/3d/Moto3DExecution-1.2.0.schema.json',
            '1.3.0' => 'resources/ai/moto/3d/Moto3DExecution-1.3.0.schema.json',
            '1.4.0' => 'resources/ai/moto/3d/Moto3DExecution-1.4.0.schema.json',
            '1.5.0' => 'resources/ai/moto/3d/Moto3DExecution-1.5.0.schema.json',
            '1.6.0' => 'resources/ai/moto/3d/Moto3DExecution-1.6.0.schema.json',
            '1.7.0' => 'resources/ai/moto/3d/Moto3DExecution-1.7.0.schema.json',
            default => self::SCHEMA_FILE,
        };
    }

    /** @var string the compiler an execution pins while the behavior compiler is not there to name its own version */
    public const COMPILER = Moto3DBehaviorCompiler::VERSION;

    /** @var list<string> every code a problem of the execution checks can carry */
    public const CODES = [
        'execution.schema', 'execution.ref_missing', 'execution.pin_mismatch', 'execution.binding_missing', 'execution.binding_extra',
        'execution.unsupported_behavior', 'execution.parameter_invalid', 'execution.duration_conflict', 'execution.segment_order',
        'execution.write_conflict', 'execution.resource_unfounded', 'execution.contact_lost', 'execution.result_not_visible',
        'execution.continuity_mismatch', 'execution.source_changed', 'execution.runtime_unsupported',
        'execution.step_mismatch', 'execution.time_order', 'execution.id_duplicate', 'execution.writes_mismatch', 'execution.result_missing',
        'camera.zone_exit', 'camera.obstructed', 'camera.subject_unreadable', 'camera.detail_unreadable', 'camera.speed', 'camera.jerk', 'camera.source_changed',
        'camera.evidence_missing', 'props.catalog_invalid', 'environment.mechanism_missing',
    ];

    /** @var string the version of the sorting of a problem into CATEGORIES */
    public const CATEGORY_VERSION = 'moto-3d-problem-categories-v2';

    /** @var array<string, string> the four kinds a problem of a shot is, by what has to change for it to go away: source (the approved sources are not valid or changed since they were pinned), capability (the code has no profile, recipe, binding, behavior or part for it), layout (no layout solves it within the limits in force), runtime (the runtime, a check or writing the file failed) */
    public const CATEGORIES = [
        'source' => 'Nguồn chưa hợp lệ hoặc đã thay đổi',
        'capability' => 'Code chưa có profile/recipe/binding',
        'layout' => 'Bố cục không giải được trong giới hạn hiện hành',
        'runtime' => 'Runtime hoặc quá trình xuất file bị lỗi',
    ];

    /** @var array<string, string> the category of a code that is not the category of its prefix (CATEGORY_PREFIXES) */
    public const CATEGORY_CODES = [
        'planner.sources_not_ready' => 'source', 'planner.source_conflict' => 'source', 'planner.first_frame_conflict' => 'source', 'planner.continuity_conflict' => 'source',
        'camera.source' => 'source', 'camera.source_changed' => 'source', 'camera.intent_hash' => 'source', 'execution.source_changed' => 'source', 'execution.pin_mismatch' => 'source',
        'asset.hash_mismatch' => 'source', 'asset.pins_invalid' => 'source', 'environment.catalog_changed' => 'source', 'state.location_contradiction' => 'source',
        'camera.binding_missing' => 'capability', 'camera.plan_missing' => 'capability', 'execution.binding_missing' => 'capability', 'execution.ref_missing' => 'capability',
        'execution.unsupported_behavior' => 'capability', 'execution.runtime_unsupported' => 'capability', 'execution.effect_unsupported' => 'capability', 'execution.motion_missing' => 'capability',
        'execution.result_missing' => 'capability', 'execution.resource_unfounded' => 'capability',
        'planner.solver_limit' => 'layout', 'planner.no_room' => 'layout', 'planner.policy_limit' => 'layout', 'planner.best_effort' => 'layout', 'batch.layout_only' => 'layout',
        'execution.contact_lost' => 'layout', 'execution.clearance_lost' => 'layout', 'execution.joint_limit' => 'layout', 'execution.duration_conflict' => 'layout',
        'execution.light_spill' => 'layout', 'execution.result_not_visible' => 'layout', 'execution.continuity_mismatch' => 'layout', 'environment.zone_outside' => 'layout',
        'planner.engine_error' => 'runtime', 'planner.check_failed' => 'runtime', 'planner.blocked' => 'runtime', 'camera.plan_invalid' => 'runtime', 'asset.check_failed' => 'runtime',
        'model.glb' => 'runtime', 'model.mesh_unbuildable' => 'runtime', 'camera.evidence_missing' => 'runtime',
    ];

    /** @var array<string, string> the category of a code by its prefix, the longest prefix first; a code no prefix holds is runtime */
    public const CATEGORY_PREFIXES = [
        'planner.' => 'capability', 'source.' => 'source', 'fixed.' => 'source', 'asset.' => 'capability', 'model.' => 'capability', 'props.' => 'capability',
        'environment.' => 'capability', 'state.' => 'capability', 'camera.' => 'layout', 'timing.' => 'layout', 'execution.' => 'runtime', 'schema.' => 'runtime',
        'plan.' => 'runtime', 'result.' => 'runtime', 'timeline.' => 'runtime', 'export.' => 'runtime', 'batch.' => 'runtime', 'render.' => 'runtime',
        'encode.' => 'runtime', 'capture.' => 'runtime',
    ];

    /** @var list<string> the lists whose items carry an id written once in the list */
    public const ID_LISTS =['resources', 'interaction_points', 'deformations', 'surface_events', 'hand_actions', 'mechanisms', 'constraints', 'expected_results'];

    /** @var array<string, string> the lists whose items belong to a binding, with what an item is called in a message */
    public const ITEM_LISTS = ['deformations' => 'biến dạng', 'surface_events' => 'dấu bề mặt', 'hand_actions' => 'dáng tay', 'mechanisms' => 'cơ cấu', 'constraints' => 'ràng buộc', 'expected_results' => 'kết quả'];

    /** @var list<string> the keywords the parameter schema of a behavior may use */
    public const PARAMETER_KEYWORDS = ['type', 'properties', 'required', 'enum', 'minimum', 'maximum', 'items', 'minItems', 'maxItems', 'additionalProperties', 'default', 'description', 'title', 'unit', '$comment'];

    /** @var float below it two times or shares are the same */
    public const EPSILON = 1e-9;

    /** @var string the id of a set component */
    private const OBJECT = '/^[A-Z]{2}[0-9]{2,3}$/';

    /**
     * @return string the category of a problem code (CATEGORIES): CATEGORY_CODES, else the longest of CATEGORY_PREFIXES it starts with, else runtime; a problem the render policy turned into a warning under another code keeps the category of the code it was raised with
     */
    public static function category(string $code): string
    {
        if (isset(self::CATEGORY_CODES[$code])) {
            return self::CATEGORY_CODES[$code];
        }

        $found = null;

        foreach (self::CATEGORY_PREFIXES as $prefix => $category) {
            if (str_starts_with($code, $prefix) && ($found === null || strlen($prefix) > strlen($found[0]))) {
                $found = [$prefix, $category];
            }
        }

        return $found[1] ?? 'runtime';
    }

    /**
     * @param  array<string, mixed>  $fields  any of code, severity, shot_id, step_id, actor, event_ids, binding_id, t_ms, frame, path, expected, actual, message; policy (what Moto3DRenderPolicy::apply() did to it) is kept when given; requirement_id (a requirement of composition.required the problem fails) with mandatory; contact_required true (a contact an action needs to be performed, Moto3DRenderPolicy::requiredContact()) with constraint_id (the constraint or the stroke it measures, null when none) and tolerance (the name of its entry in Moto3DTolerances)
     * @return array{code: string, severity: string, shot_id: ?string, step_id: ?string, actor: ?string, event_ids: list<string>, binding_id: ?string, t_ms: int|float|null, frame: ?int, path: string, expected: mixed, actual: mixed, message: string, category: string, policy?: array<string, mixed>, requirement_id?: string, mandatory?: bool, contact_required?: bool, constraint_id?: ?string, tolerance?: ?string} one problem with every field of the format, in its order, its category (category() of the code it was raised with), then policy for a problem the render policy turned into a warning, then the requirement it fails, then the contact an action needs that it misses
     */
    public static function problem(array $fields): array
    {
        $code = (string) ($fields['code'] ?? '');

        return [
            'code' => $code,
            'severity' => ($fields['severity'] ?? 'error') === 'warning' ? 'warning' : 'error',
            'shot_id' => isset($fields['shot_id']) ? (string) $fields['shot_id'] : null,
            'step_id' => isset($fields['step_id']) ? (string) $fields['step_id'] : null,
            'actor' => isset($fields['actor']) ? (string) $fields['actor'] : null,
            'event_ids' => array_values(array_map('strval', (array) ($fields['event_ids'] ?? []))),
            'binding_id' => isset($fields['binding_id']) ? (string) $fields['binding_id'] : null,
            't_ms' => $fields['t_ms'] ?? null,
            'frame' => isset($fields['frame']) ? (int) $fields['frame'] : null,
            'path' => (string) ($fields['path'] ?? ''),
            'expected' => $fields['expected'] ?? null,
            'actual' => $fields['actual'] ?? null,
            'message' => (string) ($fields['message'] ?? ''),
            'category' => self::category(is_string($fields['policy']['was'] ?? null) ? $fields['policy']['was'] : $code),
        ] + (is_array($fields['policy'] ?? null) ? ['policy' => $fields['policy']] : [])
            + (is_string($fields['source_action_id'] ?? null) ? ['source_action_id' => $fields['source_action_id']] : [])
            + (is_string($fields['semantic_ref'] ?? null) ? ['semantic_ref' => $fields['semantic_ref']] : [])
            + (is_string($fields['requirement_id'] ?? null) ? ['requirement_id' => $fields['requirement_id'], 'mandatory' => ($fields['mandatory'] ?? null) === true] : [])
            + (($fields['contact_required'] ?? null) === true ? ['contact_required' => true, 'constraint_id' => isset($fields['constraint_id']) ? (string) $fields['constraint_id'] : null, 'tolerance' => isset($fields['tolerance']) ? (string) $fields['tolerance'] : null] : []);
    }

    /**
     * @param  array<string, mixed>  $execution  the execution document, decoded
     * @param  array<string, mixed>  $plan  the plan it belongs to (Moto3DShotPlan@1.0.0)
     * @param  array<string, mixed>  $model  the manifest of the 3D model the plan pins
     * @param  array<string, mixed>  $context  approved_steps [{step_id, start_ms, end_ms, event_ids, actor_ids}], fps, duration_ms, last_frame_ms, model_parts, plan_tools, environment_objects; optional: characters, draft (plan pins may be null), plan_id, plan_sha256, source_fingerprint, behaviors / props / tolerances (a library document) with <name>_sha256 and <name>_version; a key left out is read from the plan, the model or the released library; policy (a mode or a pin of Moto3DRenderPolicy: in a relaxed mode the errors the policy lists come back as warnings; strict when absent)
     * @return array{layers: array{data: array{ok: bool, problems: list<array<string, mixed>>}, executable: array{ok: bool, problems: list<array<string, mixed>>, skipped?: bool}}, problems: list<array<string, mixed>>} the executable layer is skipped (ok false, no problems) while the data layer refuses the schema
     */
    public static function check(array $execution, array $plan, array $model, array $context): array
    {
        $world = self::world($execution, $plan, $model, $context);
        $schema = self::schema($execution, $world);

        if ($schema !== []) {
            return ['layers' => ['data' => self::layer($schema), 'executable' => ['ok' => false, 'problems' => [], 'skipped' => true]], 'problems' => $schema];
        }

        $index = self::index($execution);
        $mode = Moto3DRenderPolicy::of($context);
        $data = Moto3DRenderPolicy::apply([
            ...self::pins($execution, $plan, $world),
            ...self::duplicates($execution, $world),
            ...self::bindings($execution, $world, $index),
            ...self::references($execution, $world, $index),
            ...self::times($execution, $world, $index),
            ...self::derivedWrites($execution, $world, $index),
        ], $mode);
        $executable = Moto3DRenderPolicy::apply(self::executable($execution, $world, $index), $mode);

        return ['layers' => ['data' => self::layer($data), 'executable' => self::layer($executable)], 'problems' => [...$data, ...$executable]];
    }

    /**
     * @param  mixed  $value  the parameters, or a value inside them
     * @param  mixed  $schema  the schema of that value
     * @param  string  $path  the JSON pointer of the value
     * @return list<array{path: string, message: string, expected: mixed, actual: mixed}> every violation, by the pointer of the value that breaks it
     */
    public static function parameterErrors(mixed $value, mixed $schema, string $path): array
    {
        $out = [];
        self::validateParameter($value, $schema, $path, $out);

        return $out;
    }

    /**
     * @return array{component_types: array<string, string>, shot_id: ?string, fps: int, duration_ms: int, frame_count: int, last_frame_ms: float, steps: list<array{step_id: string, start_ms: int, end_ms: int, event_ids: list<string>, actor_ids: list<string>}>, parts: array<string, true>, tools: list<string>, held: list<array<string, mixed>>, objects: array<string, true>, characters: array<string, true>, draft: bool, plan_id: ?string, plan_sha256: ?string, source_fingerprint: ?string, compiler: string, behaviors: array<string, mixed>, props: array<string, mixed>, tolerances: array<string, mixed>}
     */
    private static function world(array $execution, array $plan, array $model, array $context): array
    {
        if (! isset($context['behaviors']) && isset($execution['pins']['behaviors']['sha256'])) {
            try {
                $hash = $execution['pins']['behaviors']['sha256'];
                $context['behaviors'] = Moto3DBehaviorCatalog::document($hash);
                $context['behaviors_sha256'] = Moto3DBehaviorCatalog::sha256($hash);
            } catch (Throwable) {
            }
        }

        if (! isset($context['props']) && Moto3DPropCatalog::pinOf($execution) !== null) {
            $context['props'] = Moto3DPropCatalog::document(Moto3DPropCatalog::pinOf($execution));
            $context['props_sha256'] = Moto3DPropCatalog::sha256(Moto3DPropCatalog::pinOf($execution));
        }

        if (! isset($context['tolerances']) && Moto3DTolerances::pinOf($execution) !== null) {
            $context['tolerances'] = Moto3DTolerances::document(Moto3DTolerances::pinOf($execution));
            $context['tolerances_sha256'] = Moto3DTolerances::sha256(Moto3DTolerances::pinOf($execution));
        }
        $fps =(int) ($context['fps'] ?? $plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $duration = (int) ($context['duration_ms'] ?? $plan['output']['duration_ms'] ?? 0);
        $parts = [];
        $objects = [];
        $characters = [];

        foreach (is_array($context['model_parts'] ?? null) ? $context['model_parts'] : self::presentParts($model) as $part) {
            $parts[preg_replace('/^part:/', '', (string) $part)] = true;
        }

        foreach (is_array($context['environment_objects'] ?? null) ? $context['environment_objects'] : array_column((array) ($plan['environment']['instance']['components'] ?? []), 'id') as $object) {
            $id = preg_replace('/^object:/', '', (string) $object);

            if (preg_match(self::OBJECT, $id) === 1) {
                $objects[$id] = true;
            }
        }

        foreach (is_array($context['characters'] ?? null) ? $context['characters'] : array_column((array) ($plan['initial_state']['characters'] ?? []), 'id') as $person) {
            $characters[preg_replace('/^character:/', '', (string) $person)] = true;
        }

        $tools = is_array($context['plan_tools'] ?? null) ? $context['plan_tools'] : self::planTools($plan);
        $types = [];

        foreach ((array) ($plan['environment']['instance']['components'] ?? []) as $component) {
            if (is_array($component) && is_string($component['id'] ?? null) && is_string($component['type'] ?? null)) {
                $types[$component['id']] = $component['type'];
            }
        }

        $holds = [];

        foreach ((array) ($plan['initial_state']['parts'] ?? []) as $row) {
            if (is_array($row) && is_string($row['part_id'] ?? null) && is_string($row['parent'] ?? null)) {
                $holds['part:'.$row['part_id']]['parents'][0] = $row['parent'];
            }
        }

        foreach ((array) ($plan['attachments'] ?? []) as $row) {
            if (is_array($row) && is_string($row['child'] ?? null) && is_string($row['parent'] ?? null) && is_numeric($row['t_ms'] ?? null)) {
                $holds[$row['child']]['parents'][(int) $row['t_ms']] = $row['parent'];
            }
        }

        foreach ((array) ($plan['tracks'] ?? []) as $track) {
            if (! is_array($track) || ! in_array($track['property'] ?? null, ['position', 'rotation_deg'], true) || ! str_starts_with((string) ($track['target'] ?? ''), 'part:')) {
                continue;
            }

            foreach ((array) ($track['keys'] ?? []) as $key) {
                if (is_array($key) && is_numeric($key['t_ms'] ?? null) && Moto3DStructure::vec3($key['value'] ?? null)) {
                    $holds[$track['target']][$track['property']][(int) $key['t_ms']] = array_map('floatval', array_values($key['value']));
                }
            }
        }

        return [
            'component_types' => $types,
            'part_holds' => $holds,
            'source_windows' => in_array($plan['schema_version'] ?? null, Moto3DShotDraft::REQUIREMENT_VERSIONS, true),
            'result_requirements' => self::resultRequirements($plan),
            'shot_id' => is_string($execution['shot_id'] ?? null) ? $execution['shot_id'] : null,
            'fps' => $fps,
            'duration_ms' => $duration,
            'frame_count' => Moto3DShotDraft::frameCount($duration, max(1, $fps)),
            'last_frame_ms' => isset($context['last_frame_ms']) ? (float) $context['last_frame_ms'] : Moto3DShotDraft::lastFrameMs($duration, max(1, $fps)),
            'steps' => is_array($context['approved_steps'] ?? null) ? self::steps($context['approved_steps']) : self::planSteps($plan),
            'parts' => $parts,
            'tools' => array_values(array_unique(array_map(static fn (mixed $tool): string => str_starts_with((string) $tool, 'tool:') ? (string) $tool : 'tool:'.$tool, $tools))),
            'held' => array_values(array_filter((array) ($plan['initial_state']['carried']['held'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['item'] ?? null) && is_string($row['character'] ?? null) && is_string($row['hand'] ?? null))),
            'objects' => $objects,
            'characters' => $characters,
            'draft' => ($context['draft'] ?? false) === true,
            'plan_id' => is_string($context['plan_id'] ?? null) ? $context['plan_id'] : null,
            'plan_sha256' => is_string($context['plan_sha256'] ?? null) ? $context['plan_sha256'] : ($plan === [] ? null : Moto3DShotDraft::hash($plan)),
            'source_fingerprint' => is_string($context['source_fingerprint'] ?? null) ? $context['source_fingerprint'] : null,
            'compiler' => self::compilerVersion(),
            'behaviors' => self::library('behaviors', $context, 'App\\Video\\Moto3D\\Moto3DBehaviorCatalog'),
            'props' => self::library('props', $context, 'App\\Video\\Moto3D\\Moto3DPropCatalog'),
            'tolerances' => self::library('tolerances', $context, Moto3DTolerances::class),
        ];
    }

    /** @return list<string> the parts present in the manifest */
    private static function presentParts(array $model): array
    {
        $parts = [];

        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? false) === true) {
                $parts[] = (string) $part['part_id'];
            }
        }

        return $parts;
    }

    /** @return list<string> every tool:<id> the plan names in its actions and attachments, and the gear and props its people wear and hold from the start (initial_state.carried) */
    public static function planTools(array $plan): array
    {
        $tools = [];

        foreach (['worn', 'held'] as $list) {
            foreach ((array) ($plan['initial_state']['carried'][$list] ?? []) as $row) {
                if (is_array($row) && is_string($row['item'] ?? null)) {
                    $tools[] = $row['item'];
                }
            }
        }

        foreach ((array) ($plan['actions'] ?? []) as $action) {
            if (is_array($action) && is_string($action['object'] ?? null) && str_starts_with($action['object'], 'tool:')) {
                $tools[] = $action['object'];
            }
        }

        foreach ((array) ($plan['attachments'] ?? []) as $row) {
            if (is_array($row) && is_string($row['child'] ?? null) && str_starts_with($row['child'], 'tool:')) {
                $tools[] = $row['child'];
            }
        }

        return array_values(array_unique($tools));
    }

    /** @return list<array{step_id: string, start_ms: int, end_ms: int, event_ids: list<string>, actor_ids: list<string>}> */
    private static function steps(array $steps): array
    {
        $out = [];

        foreach ($steps as $step) {
            if (is_array($step)) {
                $out[] = [
                    'step_id' => (string) ($step['step_id'] ?? $step['id'] ?? ''),
                    'start_ms' => (int) ($step['start_ms'] ?? 0),
                    'end_ms' => (int) ($step['end_ms'] ?? 0),
                    'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))),
                    'actor_ids' => array_values(array_map('strval', (array) ($step['actor_ids'] ?? []))),
                ];
            }
        }

        return $out;
    }

    /** @return list<array{step_id: string, start_ms: int, end_ms: int, event_ids: list<string>, actor_ids: list<string>}> the steps the actions of the plan give, when the approved steps are not handed in */
    private static function planSteps(array $plan): array
    {
        $steps = [];

        foreach ((array) ($plan['actions'] ?? []) as $action) {
            if (! is_array($action) || ! is_string($action['id'] ?? null)) {
                continue;
            }

            $steps[$action['id']] ??= ['step_id' => $action['id'], 'start_ms' => (int) $action['start_ms'], 'end_ms' => (int) $action['end_ms'], 'event_ids' => array_values((array) $action['event_ids']), 'actor_ids' => []];

            if (($action['actor'] ?? 'vehicle') !== 'vehicle' && ! in_array($action['actor'], $steps[$action['id']]['actor_ids'], true)) {
                $steps[$action['id']]['actor_ids'][] = (string) $action['actor'];
            }
        }

        return array_values($steps);
    }

    /** @return string the version the behavior compiler names, the contract's while it is not there */
    private static function compilerVersion(): string
    {
        $class = 'App\\Video\\Moto3D\\Moto3DBehaviorCompiler';

        return class_exists($class) && defined($class.'::VERSION') ? (string) constant($class.'::VERSION') : self::COMPILER;
    }

    /**
     * @return array{document: ?array<string, mixed>, sha256: ?string, version: ?string, class: ?string} a library as the context hands it in, else as its class releases it; nothing when neither is there
     */
    private static function library(string $name, array $context, string $class): array
    {
        $document = is_array($context[$name] ?? null) ? $context[$name] : null;
        $sha = is_string($context[$name.'_sha256'] ?? null) ? $context[$name.'_sha256'] : null;
        $version = is_string($context[$name.'_version'] ?? null) ? $context[$name.'_version'] : null;
        $from = null;

        if ($document === null && class_exists($class)) {
            try {
                $document = $class::document();
                $sha ??= $class::sha256();
                $from = $class;
            } catch (Throwable) {
                $document = null;
            }
        }

        return ['document' => $document, 'sha256' => $sha, 'version' => $version ?? (is_string($document['version'] ?? null) ? $document['version'] : null), 'class' => $from];
    }

    /** @return list<array<string, mixed>> the violations of the released schema */
    private static function schema(array $execution, array $world): array
    {
        return array_map(static function (string $error) use ($world): array {
            [$path, $message] = array_pad(explode(': ', $error, 2), 2, '');

            return self::problem(['code' => 'execution.schema', 'shot_id' => $world['shot_id'], 'path' => $path === '(gốc)' ? '' : $path, 'message' => 'Sai schema execution: '.($message === '' ? $error : $message)]);
        }, Moto3DStructure::schemaErrors($execution, self::schemaFile($execution), self::SCHEMA_ID));
    }

    /**
     * @return array{bindings: array<string, array{index: int, binding: array<string, mixed>}>, duplicates: array<int, true>, points: array<string, true>, resources: array<string, array<string, mixed>>} the first binding of each id, the indexes of the later ones, the ids of the points and the resources
     */
    private static function index(array $execution): array
    {
        $index = ['bindings' => [], 'duplicates' => [], 'points' => [], 'resources' => []];

        foreach ($execution['bindings'] as $i => $binding) {
            if (isset($index['bindings'][$binding['binding_id']])) {
                $index['duplicates'][$i] = true;
            } else {
                $index['bindings'][$binding['binding_id']] = ['index' => $i, 'binding' => $binding];
            }
        }

        foreach ($execution['interaction_points'] as $point) {
            $index['points'][$point['id']] = true;
        }

        foreach ($execution['resources'] as $resource) {
            $index['resources'][$resource['id']] ??= $resource;
        }

        return $index;
    }

    /**
     * @param  array<string, mixed>  $owner  the binding the item belongs to
     * @param  array<string, mixed>  $item  an item of the list
     * @return array{0: int, 1: int} the span an item of a binding lies in: the span of the binding, but a seated support (posture sit_chair, persistent) of the person who sits down in it lasts to the end of the shot, and one carried from the shot before (carried) from its start; the persistent contact of the hand a rest_hand binding rests, and the hand action of that hand, last from its start to the end of the shot at most; those of a rider on the grips of a ride_through last while the vehicle rolls on after it (continue_ms)
     */
    private static function itemSpan(array $world, array $owner, string $list, array $item): array
    {
        $params = (array) ($item['params'] ?? []);
        $seat = $list === 'constraints' && $item['kind'] === 'support' && ($params['persistent'] ?? false) === true && ($params['posture'] ?? null) === 'sit_chair';
        $carried = $seat && ($params['carried'] ?? false) === true;

        if ($carried || ($seat && $owner['behavior_id'] === 'sit_down' && $item['subject'] === 'character:'.$owner['actor'])) {
            return [$carried ? 0 : (int) $owner['start_ms'], (int) $world['duration_ms']];
        }

        if (self::restsHand($owner, $list, $item)) {
            $rolls = $owner['behavior_id'] === 'ride_through' ? (int) $owner['end_ms'] + max(0, (int) ($owner['parameters']['continue_ms'] ?? 0)) : (int) $world['duration_ms'];

            return [(int) $owner['start_ms'], min($rolls, (int) $world['duration_ms'])];
        }

        return [(int) $owner['start_ms'], (int) $owner['end_ms']];
    }

    /**
     * @param  array<string, mixed>  $owner  the binding the item belongs to
     * @param  array<string, mixed>  $item  an item of the list
     * @return bool whether the item keeps the hand of a rest_hand binding, or of the rider of a ride_through, on its contact: its persistent contact constraint on a hand of its actor, or the hand action of a hand of its actor
     */
    private static function restsHand(array $owner, string $list, array $item): bool
    {
        if (! in_array($owner['behavior_id'] ?? null, ['rest_hand', 'ride_through'], true)) {
            return false;
        }

        return match ($list) {
            'constraints' => ($item['kind'] ?? null) === 'contact' && (($item['params'] ?? [])['persistent'] ?? false) === true && str_starts_with((string) ($item['subject'] ?? ''), $owner['actor'].'.hand_'),
            'hand_actions' => ($item['actor'] ?? null) === $owner['actor'],
            default => false,
        };
    }

    /**
     * @param  ?array<string, mixed>  $binding
     * @return array<string, mixed> the fields of a problem that name the binding, its step, its actor and its events
     */
    private static function about(array $world, ?array $binding, ?string $bindingId = null): array
    {
        return $binding === null
            ? ['shot_id' => $world['shot_id'], 'binding_id' => $bindingId]
            : ['shot_id' => $world['shot_id'], 'step_id' => $binding['step_id'], 'actor' => $binding['actor'], 'event_ids' => $binding['event_ids'], 'binding_id' => $binding['binding_id']];
    }

    /** @return string a hash without its sha256: prefix, in lower case */
    private static function bare(?string $hash): string
    {
        return strtolower(preg_replace('/^sha256:/i', '', (string) $hash));
    }

    /** @return list<array<string, mixed>> */
    private static function pins(array $execution, array $plan, array $world): array
    {
        $problems = [];
        $pins = $execution['pins'];
        $at = ['shot_id' => $world['shot_id']];
        $mismatch = static fn (string $path, mixed $expected, mixed $actual, string $message, string $code = 'execution.pin_mismatch'): array => self::problem($at + ['code' => $code, 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'message' => $message]);

        if (is_string($plan['project_id'] ?? null) && $plan['project_id'] !== $execution['project_id']) {
            $problems[] = $mismatch('/project_id', $plan['project_id'], $execution['project_id'], 'execution thuộc dự án khác với kế hoạch.');
        }

        if (is_string($plan['shot_id'] ?? null) && $plan['shot_id'] !== $execution['shot_id']) {
            $problems[] = $mismatch('/shot_id', $plan['shot_id'], $execution['shot_id'], 'execution thuộc shot khác với kế hoạch.');
        }

        if (is_string($plan['model_id'] ?? null) && $plan['model_id'] !== $pins['model_id']) {
            $problems[] = $mismatch('/pins/model_id', $plan['model_id'], $pins['model_id'], 'execution ghim mô hình 3D khác với mô hình kế hoạch dùng.');
        }

        if (is_string($plan['model_sha256'] ?? null) && self::bare($plan['model_sha256']) !== self::bare($pins['model_sha256'])) {
            $problems[] = $mismatch('/pins/model_sha256', $plan['model_sha256'], $pins['model_sha256'], 'hash mô hình 3D execution ghim khác hash kế hoạch ghim.');
        }

        foreach (['plan_id', 'plan_sha256'] as $key) {
            if ($pins[$key] === null && ! $world['draft']) {
                $problems[] = $mismatch("/pins/{$key}", 'đã ghim', null, "execution đã lưu phải ghim {$key} của kế hoạch (chỉ bản nháp trước khi áp dụng mới để null).");
            }
        }

        if ($pins['plan_id'] !== null && $world['plan_id'] !== null && $pins['plan_id'] !== $world['plan_id']) {
            $problems[] = $mismatch('/pins/plan_id', $world['plan_id'], $pins['plan_id'], 'execution ghim một revision kế hoạch khác.');
        }

        if ($pins['plan_sha256'] !== null && $world['plan_sha256'] !== null && self::bare($pins['plan_sha256']) !== self::bare($world['plan_sha256'])) {
            $problems[] = $mismatch('/pins/plan_sha256', 'sha256:'.self::bare($world['plan_sha256']), $pins['plan_sha256'], 'hash kế hoạch execution ghim khác hash của kế hoạch hiện tại.');
        }

        if ($world['source_fingerprint'] !== null && self::bare($world['source_fingerprint']) !== self::bare($pins['source_fingerprint'])) {
            $problems[] = $mismatch('/pins/source_fingerprint', $world['source_fingerprint'], $pins['source_fingerprint'], 'nguồn đã duyệt của shot đã đổi từ lúc lập execution — cần lập lại.', 'execution.source_changed');
        }

        foreach (['behaviors' => 'thư viện động tác', 'props' => 'thư viện đạo cụ', 'tolerances' => 'bộ dung sai'] as $name => $label) {
            $known = $world[$name];

            if ($known['version'] !== null && $pins[$name]['version'] !== $known['version']) {
                $problems[] = $mismatch("/pins/{$name}/version", $known['version'], $pins[$name]['version'], "execution ghim {$label} phiên bản khác bản hiện hành.");
            }

            if ($known['sha256'] !== null && self::bare($known['sha256']) !== self::bare($pins[$name]['sha256'])) {
                $problems[] = $mismatch("/pins/{$name}/sha256", 'sha256:'.self::bare($known['sha256']), $pins[$name]['sha256'], "{$label} đã đổi từ lúc lập execution (hash khác).");
            }
        }

        if ($pins['compiler'] !== $world['compiler']) {
            $problems[] = $mismatch('/pins/compiler', $world['compiler'], $pins['compiler'], 'execution được biên dịch bằng bộ biên dịch khác bản hiện hành.');
        }

        if ($pins['checker'] !== self::VERSION) {
            $problems[] = $mismatch('/pins/checker', self::VERSION, $pins['checker'], 'execution ghim bộ kiểm khác bản hiện hành.');
        }

        return $problems;
    }

    /** @return list<array<string, mixed>> an id written twice in its list */
    private static function duplicates(array $execution, array $world): array
    {
        $problems = [];

        foreach (self::ID_LISTS as $list) {
            $seen = [];

            foreach ($execution[$list] as $i => $item) {
                if (isset($seen[$item['id']])) {
                    $problems[] = self::problem(['code' => 'execution.id_duplicate', 'shot_id' => $world['shot_id'], 'binding_id' => $item['binding_id'] ?? null, 'path' => "/{$list}/{$i}/id", 'actual' => $item['id'], 'message' => "id {$item['id']} đã có trong {$list} — mỗi id chỉ một lần."]);
                }

                $seen[$item['id']] = true;
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>> a binding written twice, for a pair the approved timeline does not have, with an id, times or events other than its step's; a pair without its binding; a phase used twice for one event
     */
    private static function bindings(array $execution, array $world, array $index): array
    {
        $problems = [];
        $wanted = [];

        foreach ($world['steps'] as $step) {
            foreach ($step['actor_ids'] === [] ? ['vehicle'] : $step['actor_ids'] as $actor) {
                $wanted[$step['step_id'].'.'.$actor] = $step + ['actor' => $actor];
            }
        }

        $present = [];

        foreach ($execution['bindings'] as $i => $binding) {
            $about = self::about($world, $binding);

            if (isset($index['duplicates'][$i])) {
                $problems[] = self::problem($about + ['code' => 'execution.binding_extra', 'path' => "/bindings/{$i}", 'actual' => $binding['binding_id'], 'message' => "binding {$binding['binding_id']} đã có — mỗi cặp step–actor đúng một binding."]);

                continue;
            }

            if ($binding['binding_id'] !== $binding['step_id'].'.'.$binding['actor']) {
                $problems[] = self::problem($about + ['code' => 'execution.step_mismatch', 'path' => "/bindings/{$i}/binding_id", 'expected' => $binding['step_id'].'.'.$binding['actor'], 'actual' => $binding['binding_id'], 'message' => 'binding_id phải là <step_id>.<actor>.']);
            }

            $key = $binding['step_id'].'.'.$binding['actor'];
            $step = $wanted[$key] ?? null;

            if ($step === null) {
                $problems[] = self::problem($about + ['code' => 'execution.binding_extra', 'path' => "/bindings/{$i}", 'actual' => $key, 'message' => "action timeline đã duyệt không có cặp {$binding['step_id']}–{$binding['actor']}."]);

                continue;
            }

            $present[$key] = true;

            if ((int) $binding['start_ms'] !== $step['start_ms'] || (int) $binding['end_ms'] !== $step['end_ms'] || array_values($binding['event_ids']) !== $step['event_ids']) {
                $problems[] = self::problem($about + [
                    'code' => 'execution.step_mismatch',
                    'path' => "/bindings/{$i}",
                    't_ms' => $step['start_ms'],
                    'expected' => ['start_ms' => $step['start_ms'], 'end_ms' => $step['end_ms'], 'event_ids' => $step['event_ids']],
                    'actual' => ['start_ms' => $binding['start_ms'], 'end_ms' => $binding['end_ms'], 'event_ids' => array_values($binding['event_ids'])],
                    'message' => "binding phải giữ đúng {$step['start_ms']}–{$step['end_ms']} ms và sự kiện ".(implode(', ', $step['event_ids']) ?: '—')." của bước {$step['step_id']}.",
                ]);
            }
        }

        foreach ($wanted as $key => $step) {
            if (! isset($present[$key])) {
                $problems[] = self::problem(['code' => 'execution.binding_missing', 'shot_id' => $world['shot_id'], 'step_id' => $step['step_id'], 'actor' => $step['actor'], 'event_ids' => $step['event_ids'], 'binding_id' => $key, 't_ms' => $step['start_ms'], 'path' => '/bindings', 'expected' => $key, 'message' => "thiếu binding của {$step['actor']} cho bước {$step['step_id']} ({$step['start_ms']}–{$step['end_ms']} ms)."]);
            }
        }

        $phases = [];

        foreach ($execution['bindings'] as $i => $binding) {
            if (isset($index['duplicates'][$i])) {
                continue;
            }

            foreach ($binding['event_ids'] as $event) {
                $key = $event.'|'.$binding['phase'];

                if (isset($phases[$key]) && $phases[$key] !== $binding['binding_id']) {
                    $problems[] = self::problem(self::about($world, $binding) + ['code' => 'execution.id_duplicate', 'path' => "/bindings/{$i}/phase", 'actual' => $binding['phase'], 'message' => "phase {$binding['phase']} của sự kiện {$event} đã dùng cho {$phases[$key]} — mỗi phần diễn của một sự kiện một phase."]);

                    break;
                }

                $phases[$key] = $binding['binding_id'];
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $index
     * @param  list<string>  $kinds  the reference kinds the field takes
     * @return ?string why the reference names nothing; null when it resolves
     */
    private static function unresolved(string $ref, array $kinds, array $world, array $index): ?string
    {
        if (in_array($ref, ['vehicle', 'world'], true)) {
            return in_array($ref, $kinds, true) ? null : "{$ref} không dùng được ở đây.";
        }

        if (preg_match('/^(CH[0-9]{2})\.(hand_l|hand_r|foot_l|foot_r|head)$/', $ref, $m) === 1) {
            return ! in_array('effector', $kinds, true) ? "{$ref} không dùng được ở đây." : (isset($world['characters'][$m[1]]) ? null : "{$m[1]} không phải người của shot.");
        }

        [$kind, $rest] = array_pad(explode(':', $ref, 2), 2, '');

        if (! in_array($kind, $kinds, true)) {
            return "{$ref} không dùng được ở đây.";
        }

        return match ($kind) {
            'part' => isset($world['parts'][$rest]) ? null : "mô hình 3D không có part {$rest} (hoặc part vắng mặt).",
            'object' => isset($world['objects'][$rest]) ? null : "bối cảnh không có thành phần {$rest}.",
            'tool' => isset($index['resources'][$ref]) ? null : "execution không có resource {$ref}.",
            'character' => isset($world['characters'][$rest]) ? null : "{$rest} không phải người của shot.",
            'point' => isset($index['points'][$ref]) ? null : "execution không có điểm tương tác {$ref}.",
            'hand' => preg_match('/^(CH[0-9]{2})\.(l|r|hand_l|hand_r)$/', $rest, $m) === 1 && isset($world['characters'][$m[1]]) ? null : "{$ref}: không phải tay của người trong shot.",
            default => "{$ref} không phải một tham chiếu của hợp đồng.",
        };
    }

    /**
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>> every reference that names nothing of the model, the shot, the set, the execution or the tolerances; a plan prop without its resource; a prop the plan opens held in a hand (initial_state.carried.held) whose resource starts elsewhere; an item whose actor or events are not its binding's
     */
    private static function references(array $execution, array $world, array $index): array
    {
        $problems = [];
        $ref = ['vehicle', 'part', 'object', 'tool', 'character', 'point'];
        $check = static function (?string $value, array $kinds, string $path, array $about) use (&$problems, $world, $index): void {
            if ($value !== null && ($why = self::unresolved($value, $kinds, $world, $index)) !== null) {
                $problems[] = self::problem($about + ['code' => 'execution.ref_missing', 'path' => $path, 'actual' => $value, 'message' => $why]);
            }
        };

        foreach ($execution['bindings'] as $i => $binding) {
            if (isset($index['duplicates'][$i])) {
                continue;
            }

            $about = self::about($world, $binding);

            foreach ($binding['objects'] as $role => $value) {
                $check((string) $value, $ref, "/bindings/{$i}/objects/{$role}", $about);
            }

            if (is_array($binding['continues']) && $binding['continues']['shot_id'] === $world['shot_id']) {
                $problems[] = self::problem($about + ['code' => 'execution.ref_missing', 'path' => "/bindings/{$i}/continues/shot_id", 'actual' => $binding['continues']['shot_id'], 'message' => 'continues phải trỏ tới binding của một shot khác.']);
            }
        }

        foreach ($execution['resources'] as $k => $resource) {
            $check($resource['parent_at_start'], ['vehicle', 'world', 'part', 'hand', 'object'], "/resources/{$k}/parent_at_start", ['shot_id' => $world['shot_id']]);
        }

        foreach ($execution['interaction_points'] as $k => $point) {
            $check($point['frame'], ['vehicle', 'world', 'part', 'object', 'tool', 'hand'], "/interaction_points/{$k}/frame", ['shot_id' => $world['shot_id']]);
        }

        $tolerances = (array) ($world['tolerances']['document'] ?? []);

        foreach (self::ITEM_LISTS as $list => $label) {
            foreach ($execution[$list] as $k => $item) {
                $owner = $index['bindings'][$item['binding_id']]['binding'] ?? null;
                $about = self::about($world, $owner, $item['binding_id']);
                $at = "/{$list}/{$k}";

                if ($owner === null) {
                    $problems[] = self::problem($about + ['code' => 'execution.ref_missing', 'path' => "{$at}/binding_id", 'actual' => $item['binding_id'], 'message' => "{$label} {$item['id']} thuộc binding {$item['binding_id']} không có trong execution."]);
                }

                $fields = match ($list) {
                    'deformations', 'mechanisms' => [['target', $item['target'], $ref]],
                    'surface_events' => [['target', $item['target'], $ref], ['drawn_by', $item['drawn_by'], ['effector', 'tool']]],
                    'hand_actions' => [['actor', 'character:'.$item['actor'], ['character']], ['holds', $item['holds'], $ref]],
                    'constraints' => [['subject', $item['subject'], [...$ref, 'effector']], ['target', $item['target'], $ref], ['params/item', is_string($item['params']['item'] ?? null) ? $item['params']['item'] : null, ['tool']]],
                    default => [['subject', $item['subject'], [...$ref, 'effector']]],
                };

                foreach ($fields as [$field, $value, $kinds]) {
                    $check($value, $kinds, "{$at}/{$field}", $about);
                }

                if ($list === 'constraints' && ! in_array($item['tolerance'], Moto3DTolerances::HEADER, true) && ! is_array($tolerances[$item['tolerance']] ?? null)) {
                    $problems[] = self::problem($about + ['code' => 'execution.ref_missing', 'path' => "{$at}/tolerance", 'actual' => $item['tolerance'], 'message' => "bộ dung sai không có mục {$item['tolerance']}."]);
                }

                if ($owner === null) {
                    continue;
                }

                if ($list === 'hand_actions' && $item['actor'] !== $owner['actor']) {
                    $problems[] = self::problem($about + ['code' => 'execution.step_mismatch', 'path' => "{$at}/actor", 'expected' => $owner['actor'], 'actual' => $item['actor'], 'message' => "dáng tay {$item['id']} phải là tay của {$owner['actor']}, người của binding."]);
                }

                if ($list === 'expected_results' && array_diff($item['event_ids'], $owner['event_ids']) !== []) {
                    $problems[] = self::problem($about + ['code' => 'execution.step_mismatch', 'path' => "{$at}/event_ids", 'expected' => $owner['event_ids'], 'actual' => array_values($item['event_ids']), 'message' => "kết quả {$item['id']} chỉ được nêu sự kiện của bước mình."]);
                }
            }
        }

        foreach ($world['tools'] as $tool) {
            if (! isset($index['resources'][$tool])) {
                $problems[] = self::problem(['code' => 'execution.ref_missing', 'shot_id' => $world['shot_id'], 'path' => '/resources', 'expected' => $tool, 'message' => "kế hoạch dùng {$tool} nhưng execution không có resource dựng nó."]);
            }
        }

        foreach ($world['held'] as $k => $row) {
            $resource = $index['resources'][$row['item']] ?? null;
            $hand = "hand:{$row['character']}.{$row['hand']}";

            if ($resource !== null && ($resource['parent_at_start'] ?? null) !== $hand) {
                $problems[] = self::problem(['code' => 'execution.continuity_mismatch', 'shot_id' => $world['shot_id'], 'path' => "/initial_state/carried/held/{$k}", 'expected' => $hand, 'actual' => $resource['parent_at_start'] ?? null, 't_ms' => 0, 'message' => "kế hoạch mở shot với {$row['character']} cầm {$row['item']} ở {$hand}, nhưng resource của nó bắt đầu ở ".json_encode($resource['parent_at_start'] ?? null).'.']);
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>> a span that runs backwards or leaves its binding or the shot, keys out of order, segments that are not contiguous inside their binding
     */
    private static function times(array $execution, array $world, array $index): array
    {
        $problems = [];
        $order = static fn (array $about, string $path, mixed $t, string $message, string $code = 'execution.time_order'): array => self::problem($about + ['code' => $code, 'path' => $path, 't_ms' => $t, 'message' => $message]);

        foreach ($execution['bindings'] as $i => $binding) {
            if (isset($index['duplicates'][$i])) {
                continue;
            }

            $about = self::about($world, $binding);
            [$start, $end] = [(int) $binding['start_ms'], (int) $binding['end_ms']];

            if ($start >= $end || ($world['duration_ms'] > 0 && $end > $world['duration_ms'])) {
                $problems[] = $order($about, "/bindings/{$i}", $start, "binding {$start}–{$end} ms phải có độ dài và nằm trong shot 0–{$world['duration_ms']} ms.");
            }

            $previous = null;

            foreach ($binding['segments'] as $k => $segment) {
                $at = "/bindings/{$i}/segments/{$k}";
                $why = match (true) {
                    $segment['start_ms'] >= $segment['end_ms'] => "chặng {$segment['stage']} {$segment['start_ms']}–{$segment['end_ms']} ms không có độ dài.",
                    $previous === null && $segment['start_ms'] < $start => "chặng {$segment['stage']} bắt đầu trước binding ({$start} ms).",
                    $previous !== null && $segment['start_ms'] !== $previous => "chặng {$segment['stage']} phải bắt đầu đúng lúc chặng trước kết thúc ({$previous} ms).",
                    $segment['end_ms'] > $end => "chặng {$segment['stage']} kết thúc sau binding ({$end} ms).",
                    default => null,
                };

                if ($why !== null) {
                    $problems[] = $order($about, $at, $segment['start_ms'], $why, 'execution.segment_order');
                }

                $previous = $segment['end_ms'];
            }
        }

        foreach (self::ITEM_LISTS as $list => $label) {
            foreach ($execution[$list] as $k => $item) {
                $owner = $index['bindings'][$item['binding_id']]['binding'] ?? null;

                if ($owner === null) {
                    continue;
                }

                $about = self::about($world, $owner);
                $at = "/{$list}/{$k}";
                [$start, $end] = self::itemSpan($world, $owner, $list, $item);
                $span = "binding {$owner['binding_id']} ({$start}–{$end} ms)";

                if (in_array($list, ['deformations', 'mechanisms'], true)) {
                    $before = null;

                    foreach ($item['keys'] as $j => $key) {
                        if ($key['t_ms'] < $start || $key['t_ms'] > $end) {
                            $problems[] = $order($about, "{$at}/keys/{$j}/t_ms", $key['t_ms'], "khoá {$key['t_ms']} ms của {$label} {$item['id']} nằm ngoài {$span}.");
                        } elseif ($before !== null && $key['t_ms'] <= $before) {
                            $problems[] = $order($about, "{$at}/keys/{$j}/t_ms", $key['t_ms'], "các khoá của {$label} {$item['id']} phải tăng dần, không trùng thời điểm.");
                        }

                        $before = $key['t_ms'];
                    }

                    continue;
                }

                if ($list === 'expected_results') {
                    if ($item['visible_from_ms'] < $start || $item['visible_from_ms'] > $end) {
                        $problems[] = $order($about, "{$at}/visible_from_ms", $item['visible_from_ms'], "kết quả {$item['id']} phải bắt đầu hiện trong {$span}.");
                    }

                    if ($item['visible_until_ms'] !== null && $item['visible_until_ms'] < $item['visible_from_ms']) {
                        $problems[] = $order($about, "{$at}/visible_until_ms", $item['visible_until_ms'], "kết quả {$item['id']} hết hiện trước khi bắt đầu hiện.");
                    }

                    continue;
                }

                $why = match (true) {
                    $item['start_ms'] > $item['end_ms'] => [$at, "{$label} {$item['id']} kết thúc trước khi bắt đầu."],
                    $item['start_ms'] < $start => ["{$at}/start_ms", "{$label} {$item['id']} bắt đầu trước {$span}."],
                    $item['end_ms'] > $end => ["{$at}/end_ms", "{$label} {$item['id']} kết thúc sau {$span}."],
                    $list === 'surface_events' && $item['start_ms'] === $item['end_ms'] && $item['reveal'] !== 'at_end' => ["{$at}/end_ms", "dấu bề mặt {$item['id']} hiện dần ({$item['reveal']}) cần thời lượng lớn hơn 0."],
                    $list === 'hand_actions' && $item['blend_ms'] > $item['end_ms'] - $item['start_ms'] => ["{$at}/blend_ms", "dáng tay {$item['id']} chuyển dáng lâu hơn chính khoảng của nó."],
                    default => null,
                };

                if ($why !== null) {
                    $problems[] = $order($about, $why[0], $item['start_ms'], $why[1]);
                }
                if ($list === 'hand_actions' && isset($item['rotation_keys'])) {
                    $before = null;
                    foreach ($item['rotation_keys'] as $j => $key) {
                        if ($key['t_ms'] < $item['start_ms'] || $key['t_ms'] > $item['end_ms'] - $item['blend_ms'] || ($before !== null && $key['t_ms'] <= $before)) {
                            $problems[] = $order($about, "{$at}/rotation_keys/{$j}/t_ms", $key['t_ms'], 'Khóa hướng tay phải tăng dần trong khoảng dáng tay, chừa blend_ms ở cuối để trả hướng tự nhiên.');
                        }
                        $before = $key['t_ms'];
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * @return ?string the property key an item of a binding drives, null for an item that drives none
     */
    private static function itemKey(string $list, array $item): ?string
    {
        return match ($list) {
            'deformations' => 'deformation:'.$item['target'],
            'mechanisms' => $item['target'].'.'.$item['property'],
            'hand_actions' => 'hand:'.$item['actor'].'.'.$item['hand'].'.grip',
            'surface_events' => 'surface:'.$item['target'],
            'constraints' => $item['kind'] === 'wear' && is_string($item['params']['slot'] ?? null) && preg_match('/^(CH[0-9]{2})\./', (string) $item['subject'], $m) === 1 ? 'wear:'.$m[1].'.'.$item['params']['slot'] : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>> the writes field of a deformation or a mechanism other than its target and property, an item driving a key its binding does not write
     */
    private static function derivedWrites(array $execution, array $world, array $index): array
    {
        $problems = [];

        foreach (self::ITEM_LISTS as $list => $label) {
            foreach ($execution[$list] as $k => $item) {
                $owner = $index['bindings'][$item['binding_id']]['binding'] ?? null;
                $key = self::itemKey($list, $item);

                if ($owner === null || $key === null) {
                    continue;
                }

                $about = self::about($world, $owner);

                if (in_array($list, ['deformations', 'mechanisms'], true) && $item['writes'] !== $key) {
                    $problems[] = self::problem($about + ['code' => 'execution.writes_mismatch', 'path' => "/{$list}/{$k}/writes", 'expected' => $key, 'actual' => $item['writes'], 'message' => "{$label} {$item['id']} ghi {$key}, không phải {$item['writes']}."]);

                    continue;
                }

                if (! in_array($key, $owner['writes'], true)) {
                    $problems[] = self::problem($about + ['code' => 'execution.writes_mismatch', 'path' => "/{$list}/{$k}", 'expected' => $key, 'actual' => array_values($owner['writes']), 'message' => "{$label} {$item['id']} điều khiển {$key} nhưng binding {$owner['binding_id']} không khai báo ghi thuộc tính này."]);
                }
            }
        }

        return $problems;
    }

    /**
     * @return ?array<string, mixed> the entry of an id in a library: through its class when the library is the released one, else read from the document handed in (a list of entries with an id, or entries by id)
     */
    private static function entry(array $library, string $list, string $method, string $id): ?array
    {
        if ($library['class'] !== null && method_exists($library['class'], $method)) {
            try {
                $found = $library['class']::$method($id);

                return is_array($found) ? $found : null;
            } catch (Throwable) {
                return null;
            }
        }

        $entries = $library['document'][$list] ?? null;

        if (! is_array($entries)) {
            return null;
        }

        if (! array_is_list($entries)) {
            return is_array($entries[$id] ?? null) ? $entries[$id] : null;
        }

        foreach ($entries as $entry) {
            if (is_array($entry) && (($entry['id'] ?? $entry['prop_id'] ?? null) === $id)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $behavior
     * @return mixed the value of a parameter of the binding, the default of the parameter schema when the binding leaves it out, null when neither is there
     */
    private static function parameter(string $name, array $binding, array $behavior): mixed
    {
        return array_key_exists($name, (array) $binding['parameters']) ? $binding['parameters'][$name] : ($behavior['parameters']['properties'][$name]['default'] ?? null);
    }

    /**
     * @return ?string a scalar as a template writes it, null for anything else
     */
    private static function scalar(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $behavior
     * @return ?list<string> every text the template expands to; null when it names a role or a parameter the binding does not give
     */
    private static function expand(string $template, array $binding, array $behavior): ?array
    {
        $texts = [''];
        $parts = preg_split('/(\{[a-z_]+(?:\.[a-z0-9_]+)?(?:#id|\[\])?\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($parts as $part) {
            $values = [$part];

            if (preg_match('/^\{([a-z_]+)(?:\.([a-z0-9_]+))?(#id|\[\])?\}$/', $part, $m) === 1) {
                $name = $m[2] ?? '';
                $suffix = $m[3] ?? '';
                $value = match ($m[1]) {
                    'actor' => $name === '' ? $binding['actor'] : null,
                    'objects' => $binding['objects'][$name] ?? null,
                    'parameters' => self::parameter($name, $binding, $behavior),
                    default => null,
                };

                $values = match (true) {
                    $suffix === '[]' => is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $item): bool => self::scalar($item) === null) === [] ? array_map(self::scalar(...), $value) : null,
                    $suffix === '#id' => is_string($value) ? [str_contains($value, ':') ? explode(':', $value, 2)[1] : $value] : null,
                    default => self::scalar($value) === null ? null : [self::scalar($value)],
                };
            }

            if ($values === null) {
                return null;
            }

            $next = [];

            foreach ($texts as $text) {
                foreach ($values as $value) {
                    $next[] = $text.$value;
                }
            }

            $texts = $next;
        }

        return array_values(array_unique($texts));
    }

    /**
     * @param  array<string, mixed>  $template  a result template of the catalogue
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $behavior
     * @return bool whether its `when` (parameter => the values it applies to) holds for the binding
     */
    private static function applies(array $template, array $binding, array $behavior): bool
    {
        foreach ((array) ($template['when'] ?? []) as $name => $values) {
            $value = self::parameter((string) $name, $binding, $behavior);

            if (array_filter((array) $values, static fn (mixed $one): bool => Moto3DStructure::same($one, $value) && is_array($one) === is_array($value)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @return array<string, string> the blend the behavior declares, by the property key it expands to for the binding
     */
    private static function blends(array $behavior, array $binding): array
    {
        $blends = [];

        foreach ((array) ($behavior['blend'] ?? []) as $template => $mode) {
            foreach (in_array($mode, ['additive', 'handoff'], true) ? self::expand((string) $template, $binding, $behavior) ?? [] : [] as $key) {
                $blends[$key] = (string) $mode;
            }
        }

        return $blends;
    }

    /**
     * @return string the kind of a reference as the roles of a behavior name it
     */
    private static function refKind(string $ref): string
    {
        return $ref === 'vehicle' ? 'vehicle' : explode(':', $ref, 2)[0];
    }

    /**
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>>
     */
    private static function executable(array $execution, array $world, array $index): array
    {
        $problems = [];
        $catalog = $world['behaviors'];
        $behaviors = [];
        $tolerance = (array) ($world['tolerances']['document']['result'] ?? []);
        $floor = (int) ($tolerance['min_frames'] ?? 1);

        if ($catalog['document'] === null) {
            $problems[] = self::problem(['code' => 'execution.unsupported_behavior', 'shot_id' => $world['shot_id'], 'path' => '/bindings', 'message' => 'chưa có thư viện động tác để kiểm khả năng thực thi.']);
        }

        foreach ($execution['bindings'] as $i => $binding) {
            if (isset($index['duplicates'][$i]) || $catalog['document'] === null) {
                continue;
            }

            $about = self::about($world, $binding);
            $at = "/bindings/{$i}";
            $behavior = self::entry($catalog, 'behaviors', 'behavior', (string) $binding['behavior_id']);
            $actorKind = $binding['actor'] === 'vehicle' ? 'vehicle' : 'person';

            if ($behavior === null) {
                $problems[] = self::problem($about + ['code' => 'execution.unsupported_behavior', 'path' => "{$at}/behavior_id", 'actual' => $binding['behavior_id'], 'message' => "thư viện động tác không có {$binding['behavior_id']}."]);

                continue;
            }

            if ((int) ($behavior['version'] ?? 0) !== (int) $binding['behavior_version']) {
                $problems[] = self::problem($about + ['code' => 'execution.unsupported_behavior', 'path' => "{$at}/behavior_version", 'expected' => $behavior['version'] ?? null, 'actual' => $binding['behavior_version'], 'message' => "động tác {$binding['behavior_id']} không có phiên bản {$binding['behavior_version']}."]);

                continue;
            }

            if (is_array($behavior['actor_kinds'] ?? null) && ! in_array($actorKind, $behavior['actor_kinds'], true)) {
                $problems[] = self::problem($about + ['code' => 'execution.unsupported_behavior', 'path' => "{$at}/actor", 'expected' => array_values($behavior['actor_kinds']), 'actual' => $actorKind, 'message' => "động tác {$binding['behavior_id']} không dành cho ".($actorKind === 'vehicle' ? 'xe' : 'người').'.']);

                continue;
            }

            $behaviors[$i] = $behavior;

            foreach (self::parameterErrors($binding['parameters'], $behavior['parameters'] ?? ['type' => 'object', 'additionalProperties' => false], "{$at}/parameters") as $error) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => $error['path'], 'expected' => $error['expected'], 'actual' => $error['actual'], 'message' => $error['message']]);
            }

            $problems = [...$problems, ...self::roles($binding, $behavior, $about, $at, $index)];
            $problems = [...$problems, ...self::stages($binding, $behavior, $about, $at, $world)];
            $problems = [...$problems, ...self::twoHands($execution, $binding, $behavior, $about, $at, $world)];

            if (is_array($behavior['writes'] ?? null)) {
                $declared = [];

                foreach ($behavior['writes'] as $template) {
                    $declared = [...$declared, ...(self::expand((string) $template, $binding, $behavior) ?? [])];
                }

                foreach ($binding['writes'] as $k => $key) {
                    if (! in_array($key, $declared, true)) {
                        $problems[] = self::problem($about + ['code' => 'execution.writes_mismatch', 'path' => "{$at}/writes/{$k}", 'expected' => array_values(array_unique($declared)), 'actual' => $key, 'message' => "động tác {$binding['behavior_id']} không khai báo ghi {$key} (chỉ ghi được các thuộc tính trong writes của động tác)."]);
                    }
                }
            }

            foreach ((array) ($behavior['results'] ?? []) as $template) {
                if (! is_array($template) || ! is_string($template['kind'] ?? null) || ! self::applies($template, $binding, $behavior)) {
                    continue;
                }

                $subjects = is_string($template['subject'] ?? null) ? self::expand($template['subject'], $binding, $behavior) : [null];

                foreach ($subjects ?? [] as $subject) {
                    $found = array_filter($execution['expected_results'], static fn (array $result): bool => $result['binding_id'] === $binding['binding_id'] && $result['kind'] === $template['kind'] && ($subject === null || $result['subject'] === $subject));

                    if ($found === []) {
                        $problems[] = self::problem($about + ['code' => 'execution.result_missing', 'path' => $at, 'expected' => ['kind' => $template['kind'], 'subject' => $subject], 'message' => "động tác {$binding['behavior_id']} cần kết quả {$template['kind']}".($subject === null ? '' : " của {$subject}").' trong expected_results.']);
                    }
                }
            }
        }

        $problems = [...$problems, ...self::conflicts($execution, $world, $index, $behaviors)];

        foreach ($execution['expected_results'] as $k => $result) {
            $owner = $index['bindings'][$result['binding_id']] ?? null;

            if ($owner === null) {
                continue;
            }

            $binding = $owner['binding'];
            $about = self::about($world, $binding);
            $at = "/expected_results/{$k}";
            $required = $floor;

            foreach ((array) ($behaviors[$owner['index']]['results'] ?? []) as $template) {
                if (is_array($template) && ($template['kind'] ?? null) === $result['kind'] && is_int($template['min_frames'] ?? null)) {
                    $required = max($required, $template['min_frames']);
                }
            }

            if ($world['source_windows']) {
                $problems = [...$problems, ...self::sourceWindowResult($result, $binding, $about, $at, $world)];

                continue;
            }

            if ($result['min_frames'] < $required) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/min_frames", 'expected' => $required, 'actual' => $result['min_frames'], 'message' => "kết quả {$result['id']} phải hiện ít nhất {$required} khung (dung sai result và động tác), không được nới."]);
            }

            [$count, $first] = self::framesInside((float) $result['visible_from_ms'], (float) $binding['end_ms'], $result['visible_until_ms'] === null ? null : (float) $result['visible_until_ms'], $world['fps'], $world['frame_count']);

            if ($count < $result['min_frames']) {
                $problems[] = self::problem($about + ['code' => 'execution.duration_conflict', 'path' => "{$at}/visible_from_ms", 't_ms' => $result['visible_from_ms'], 'frame' => $count > 0 ? $first : null, 'expected' => $result['min_frames'], 'actual' => $count, 'message' => "kết quả {$result['id']} chỉ hiện {$count} khung xuất trong bước {$binding['step_id']} (từ {$result['visible_from_ms']} ms tới {$binding['end_ms']} ms, khung n ở n × 1000 / {$world['fps']} ms), cần {$result['min_frames']} — thời lượng nguồn không đủ, phải sửa ShotSpec chứ không tăng tốc."]);
            }
        }

        return [...$problems, ...self::resources($execution, $world)];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $binding  the binding of the result
     * @param  array<string, mixed>  $about
     * @param  array<string, mixed>  $world
     * @return list<array<string, mixed>>
     */
    private static function sourceWindowResult(array $result, array $binding, array $about, string $at, array $world): array
    {
        $linked = ($result['check'] ?? null) === 'state+render' && $result['visible_until_ms'] !== null;
        $end = $linked ? (float) $world['duration_ms'] + 1000 : (float) $binding['end_ms'];
        [$count, $first] = self::framesInside((float) $result['visible_from_ms'], $end, $linked ? (float) $result['visible_until_ms'] : null, $world['fps'], $world['frame_count']);
        $needed = $linked ? max(1, (int) $result['min_frames']) : 1;

        if ($count >= $needed) {
            return [];
        }

        $requirement = $linked ? ($world['result_requirements'][(string) $result['id']] ?? null) : null;

        return [self::problem($about + (is_array($requirement) ? $requirement : []) + ['code' => 'execution.duration_conflict', 'path' => "{$at}/visible_from_ms", 't_ms' => $result['visible_from_ms'], 'frame' => $count > 0 ? $first : null, 'expected' => $needed, 'actual' => $count, 'message' => $linked
            ? "kết quả {$result['id']} chỉ hiện {$count} khung xuất trong cửa sổ nguồn {$result['visible_from_ms']}–{$result['visible_until_ms']} ms (khung n ở n × 1000 / {$world['fps']} ms), cần {$needed} — không cắt cửa sổ nguồn tại cuối bước, không tăng tốc."
            : "kết quả {$result['id']} chưa đạt trên khung xuất nào trước khi bước {$binding['step_id']} kết thúc ({$result['visible_from_ms']} ms, bước tới {$binding['end_ms']} ms) — trạng thái của bước không đạt trong video."])];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, array{requirement_id: string, mandatory: bool}> for each expected result a requirement of composition.required links (links.expected_results), the first such requirement in the order of the plan
     */
    private static function resultRequirements(array $plan): array
    {
        $found = [];

        foreach ((array) ($plan['composition']['required'] ?? []) as $requirement) {
            if (! is_array($requirement) || ! is_string($requirement['id'] ?? null)) {
                continue;
            }

            foreach ((array) ($requirement['links']['expected_results'] ?? []) as $resultId) {
                $found[(string) $resultId] ??= ['requirement_id' => $requirement['id'], 'mandatory' => ($requirement['mandatory'] ?? null) === true];
            }
        }

        return $found;
    }

    /**
     * @return array{0: int, 1: int} how many exported frames n (at n × 1000 / fps ms) lie at or after from, before the end of the step, at or before until and at or before the last frame; and the first of them
     */
    private static function framesInside(float $from, float $end, ?float $until, int $fps, int $frameCount): array
    {
        if ($frameCount <= 0 || $fps <= 0) {
            return [0, 0];
        }

        $first = max(0, (int) ceil($from * $fps / 1000 - self::EPSILON));
        $last = min($frameCount - 1, (int) ceil($end * $fps / 1000 - self::EPSILON) - 1);

        if ($until !== null) {
            $last = min($last, (int) floor($until * $fps / 1000 + self::EPSILON));
        }

        return [max(0, $last - $first + 1), $first];
    }

    /**
     * @param  array<string, mixed>  $about
     * @param  array<string, mixed>  $index
     * @return list<array<string, mixed>> a role the behavior does not have, a required role left out, a reference of a kind or a prop the role does not take
     */
    private static function roles(array $binding, array $behavior, array $about, string $at, array $index): array
    {
        $problems = [];
        $roles = (array) ($behavior['objects'] ?? []);

        foreach ($binding['objects'] as $role => $value) {
            $rule = $roles[$role] ?? null;

            if (! is_array($rule)) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/objects/{$role}", 'actual' => $role, 'message' => "động tác {$binding['behavior_id']} không có vai {$role}."]);

                continue;
            }

            $kind = self::refKind((string) $value);
            $kinds = (array) ($rule['kinds'] ?? []);

            if ($kinds !== [] && ! in_array($kind, $kinds, true) && ! ($kind === 'tool' && in_array('prop', $kinds, true))) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/objects/{$role}", 'expected' => array_values($kinds), 'actual' => $value, 'message' => "vai {$role} nhận ".implode(', ', $kinds).", không nhận {$value}."]);

                continue;
            }

            $prop = $index['resources'][$value]['prop_id'] ?? null;

            if ($kind === 'tool' && is_array($rule['prop_ids'] ?? null) && $prop !== null && ! in_array($prop, $rule['prop_ids'], true)) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/objects/{$role}", 'expected' => array_values($rule['prop_ids']), 'actual' => $prop, 'message' => "vai {$role} cần đạo cụ ".implode(', ', $rule['prop_ids']).", {$value} dựng từ {$prop}."]);
            }
        }

        foreach ($roles as $role => $rule) {
            if (is_array($rule) && ($rule['required'] ?? false) === true && ! array_key_exists($role, $binding['objects'])) {
                $problems[] = self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/objects", 'expected' => $role, 'message' => "động tác {$binding['behavior_id']} cần vai {$role}."]);
            }
        }

        return $problems;
    }

    private static function twoHands(array $execution, array $binding, array $behavior, array $about, string $at, array $world): array
    {
        $rule = $behavior['compiles_to']['two_hand'] ?? null;

        if (! is_array($rule) || (Moto3DBehaviorCatalog::parameters($behavior, (array) $binding['parameters'])['hands'] ?? null) !== 'two') {
            return [];
        }

        $objects = (array) $binding['objects'];
        $actor = (string) $binding['actor'];
        $part = (string) ($objects['part'] ?? '');

        if (isset($objects['part_2']) || isset($objects['mount_2'])) {
            return [self::problem($about + ['code' => 'execution.parameter_invalid', 'path' => "{$at}/objects", 'message' => 'hands two là hai tay cùng lắp một chi tiết; part_2 và mount_2 là hai tay lắp hai chi tiết — một binding chỉ theo một cách.'])];
        }

        if ($binding['segments'] === []) {
            return [];
        }

        $problems = [];
        $seat = null;
        $grasp = (int) $binding['start_ms'];

        foreach ($binding['segments'] as $segment) {
            if ($segment['stage'] === 'operate') {
                $seat = (int) $segment['end_ms'];
            }

            if ($segment['stage'] === 'grasp') {
                $grasp = (int) $segment['end_ms'];
            }
        }

        $holds = array_values(array_filter($execution['constraints'], static fn (array $row): bool => $row['binding_id'] === $binding['binding_id'] && $row['kind'] === 'two_hand_hold'));
        $hold = $holds[0] ?? null;
        $lost = static fn (string $path, mixed $expected, mixed $actual, string $message): array => self::problem($about + ['code' => 'execution.contact_lost', 'path' => $path, 't_ms' => $hold['start_ms'] ?? $binding['start_ms'], 'expected' => $expected, 'actual' => $actual, 'contact_required' => true, 'constraint_id' => $hold['id'] ?? $binding['binding_id'].'.hold', 'tolerance' => 'two_hand_hold', 'message' => $message]);

        if (count($holds) !== 1) {
            return [$lost("{$at}/parameters/hands", 1, count($holds), "binding hands two của {$part} cần đúng một ràng buộc two_hand_hold giữ hai tay trên chi tiết, đang có ".count($holds).'.')];
        }

        $grips = ['l' => $hold['params']['offset_l'] ?? null, 'r' => $hold['params']['offset_r'] ?? null];

        if ($hold['subject'] !== $part || ! Moto3DStructure::vec3($grips['l']) || ! Moto3DStructure::vec3($grips['r'])) {
            return [$lost("{$at}/objects/part", ['subject' => $part, 'params' => ['offset_l', 'offset_r']], ['subject' => $hold['subject'], 'params' => array_keys((array) $hold['params'])], "ràng buộc {$hold['id']} phải giữ {$part} và ghi điểm cầm của từng tay (offset_l, offset_r) trong khung của chi tiết — không đổi vật, không bỏ điểm cầm của tay nào.")];
        }

        $grips = array_map(static fn (array $grip): array => array_map('floatval', array_values($grip)), $grips);
        $span = round(sqrt(($grips['l'][0] - $grips['r'][0]) ** 2 + ($grips['l'][1] - $grips['r'][1]) ** 2 + ($grips['l'][2] - $grips['r'][2]) ** 2), 5);

        if ($span < (float) ($rule['min_span_m'] ?? 0.0) - self::EPSILON || $span > (float) ($rule['max_span_m'] ?? INF) + self::EPSILON) {
            $problems[] = $lost("{$at}/parameters/hands", $rule, round($span, 6), "hai điểm cầm của {$part} cách nhau ".round($span, 3).' m; hai tay cùng giữ một chi tiết cần hai điểm phân biệt cách nhau '.($rule['min_span_m'] ?? 0).'–'.($rule['max_span_m'] ?? '∞').' m — không đặt hai tay vào cùng một điểm.');
        }

        $state = (array) ($world['part_holds'][$part] ?? []);
        $parents = (array) ($state['parents'] ?? []);
        ksort($parents);
        $parent = null;

        foreach ($parents as $time => $name) {
            if ($time <= $hold['start_ms']) {
                $parent = $name;
            } elseif ($time < $hold['end_ms']) {
                $problems[] = $lost("{$at}/objects/part", $parent, $name, "{$part} đổi chỗ gắn sang {$name} ở {$time} ms khi hai tay còn đang giữ ({$hold['start_ms']}–{$hold['end_ms']} ms) — một chi tiết chỉ có một chỗ gắn và chỉ đổi một lần, lúc ngồi vào chỗ lắp.");
            }
        }

        if (preg_match('/^hand:'.preg_quote($actor, '/').'\.(l|r)$/', (string) $parent, $match) !== 1) {
            return [...$problems, $lost("{$at}/objects/part", "hand:{$actor}", $parent, "lúc bắt đầu giữ ({$hold['start_ms']} ms), {$part} phải nằm trong một tay của {$actor}, đang gắn vào ".($parent ?? 'chỗ không rõ').'.')];
        }

        $slack = (float) ($world['tolerances']['document']['two_hand_hold']['max_drift_m'] ?? 0.0);
        $measured = 0;

        foreach ((array) ($state['position'] ?? []) as $time => $position) {
            $angles = $state['rotation_deg'][$time] ?? null;

            if ($time < $hold['start_ms'] || $time >= $hold['end_ms'] || $angles === null) {
                continue;
            }

            $measured++;
            $grip = $grips[$match[1]];

            foreach ([[2, 0, 1], [1, 2, 0], [0, 1, 2]] as [$axis, $a, $b]) {
                $trig = Moto3DCoordinates::sinCosDeg($angles[$axis]);
                [$grip[$a], $grip[$b]] = [$trig['cos'] * $grip[$a] - $trig['sin'] * $grip[$b], $trig['sin'] * $grip[$a] + $trig['cos'] * $grip[$b]];
            }

            $miss = sqrt(($position[0] + $grip[0]) ** 2 + ($position[1] + $grip[1]) ** 2 + ($position[2] + $grip[2]) ** 2);

            if ($miss > $slack + self::EPSILON) {
                $problems[] = self::problem($about + ['code' => 'execution.contact_lost', 'path' => "{$at}/parameters/hands", 't_ms' => $time, 'expected' => ['max_drift_m' => $slack], 'actual' => ['drift_m' => round($miss, 6), 'effector' => "{$actor}.hand_{$match[1]}"], 'contact_required' => true, 'constraint_id' => $hold['id'], 'tolerance' => 'two_hand_hold', 'message' => "ở {$time} ms, tay {$actor}.hand_{$match[1]} đang mang {$part} cách điểm cầm của chính nó ".round($miss, 3)." m (cho phép {$slack} m) — mỗi tay phải nằm trên điểm cầm của mình, không tráo tay."]);

                break;
            }
        }

        if ($measured === 0) {
            $problems[] = $lost("{$at}/parameters/hands", ['position', 'rotation_deg'], null, "không có khoá vị trí và hướng của {$part} trong tay {$actor}.hand_{$match[1]} suốt {$hold['start_ms']}–{$hold['end_ms']} ms — chưa kiểm được điểm cầm của tay đang mang chi tiết.");
        }

        if ($hold['start_ms'] > $grasp || ($seat !== null && $hold['end_ms'] < $seat)) {
            $problems[] = $lost("{$at}/segments", ['start_ms' => $grasp, 'end_ms' => $seat], ['start_ms' => $hold['start_ms'], 'end_ms' => $hold['end_ms']], "ràng buộc {$hold['id']} chỉ giữ hai tay {$hold['start_ms']}–{$hold['end_ms']} ms; hai tay phải giữ {$part} từ lúc cầm ({$grasp} ms) tới lúc chi tiết ngồi vào chỗ lắp ({$seat} ms) — không thả sớm.");
        }

        foreach (['hand_l', 'hand_r'] as $hand) {
            $rows = array_filter($execution['hand_actions'], static fn (array $row): bool => $row['binding_id'] === $binding['binding_id'] && $row['actor'] === $binding['actor'] && $row['hand'] === $hand && $row['holds'] === $part && $row['start_ms'] <= $hold['start_ms'] && $row['end_ms'] >= $hold['end_ms']);

            if ($rows === []) {
                $problems[] = $lost("{$at}/parameters/hands", ['hand' => $hand, 'holds' => $part, 'start_ms' => $hold['start_ms'], 'end_ms' => $hold['end_ms']], null, "tay {$binding['actor']}.{$hand} không có dáng tay giữ {$part} suốt {$hold['start_ms']}–{$hold['end_ms']} ms — hands two cần cả hai tay cùng giữ một chi tiết, không bỏ tay nào.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $about
     * @return list<array<string, mixed>> a duration outside the one the behavior allows, a stage it does not have or out of its order, a required stage left out, a stage share outside its range
     */
    private static function stages(array $binding, array $behavior, array $about, string $at, array $world): array
    {
        $problems = [];
        $duration = (int) $binding['end_ms'] - (int) $binding['start_ms'];
        $limits = (array) ($behavior['duration_ms'] ?? []);

        if ((is_int($limits['min'] ?? null) || is_float($limits['min'] ?? null)) && $duration < $limits['min'] || (is_int($limits['max'] ?? null) || is_float($limits['max'] ?? null)) && $duration > $limits['max']) {
            $problems[] = self::problem($about + ['code' => 'execution.duration_conflict', 'path' => $at, 't_ms' => $binding['start_ms'], 'expected' => ['min' => $limits['min'] ?? null, 'max' => $limits['max'] ?? null], 'actual' => $duration, 'message' => "bước {$binding['step_id']} dài {$duration} ms, chính sách hoạt hình của {$binding['behavior_id']} cần ".($limits['min'] ?? 0).'–'.($limits['max'] ?? '∞').' ms — đây là giới hạn thư viện, chưa chứng minh nguồn sai; không tự tăng tốc, bỏ chặng hoặc sửa ShotSpec.']);
        }

        $stages = array_values(array_filter((array) ($behavior['stages'] ?? []), 'is_array'));

        if ($stages === []) {
            return $problems;
        }

        if ($binding['segments'] === []) {
            if (! $world['draft']) {
                $problems[] = self::problem($about + ['code' => 'execution.segment_order', 'path' => "{$at}/segments", 'expected' => array_column($stages, 'stage'), 'message' => 'binding chưa có chặng — bộ biên dịch phải ghi các chặng của động tác.']);
            }

            return $problems;
        }

        $order = array_column($stages, 'stage');
        $previous = -1;
        $present = [];

        foreach ($binding['segments'] as $k => $segment) {
            $position = array_search($segment['stage'], $order, true);

            if ($position === false || $position <= $previous) {
                $problems[] = self::problem($about + ['code' => 'execution.segment_order', 'path' => "{$at}/segments/{$k}", 't_ms' => $segment['start_ms'], 'expected' => $order, 'actual' => $segment['stage'], 'message' => $position === false ? "động tác {$binding['behavior_id']} không có chặng {$segment['stage']}." : "chặng {$segment['stage']} sai thứ tự của động tác (".implode(' → ', $order).').']);

                continue;
            }

            $previous = $position;
            $present[$segment['stage']] = true;
            $rule = $stages[$position];
            $share = $duration > 0 ? ($segment['end_ms'] - $segment['start_ms']) / $duration : 0.0;
            $min = (float) ($rule['share_min'] ?? 0);
            $max = (float) ($rule['share_max'] ?? 1);

            if ($duration > 0 && ($share < $min - self::EPSILON || $share > $max + self::EPSILON)) {
                $problems[] = self::problem($about + ['code' => 'execution.duration_conflict', 'path' => "{$at}/segments/{$k}", 't_ms' => $segment['start_ms'], 'expected' => ['share_min' => $min, 'share_max' => $max], 'actual' => round($share, 6), 'message' => "chặng {$segment['stage']} chiếm ".round($share * 100, 1).'% bước, động tác cho phép '.round($min * 100, 1).'–'.round($max * 100, 1).'%.']);
            }
        }

        foreach ($stages as $rule) {
            if (! isset($present[$rule['stage']])) {
                $problems[] = self::problem($about + ['code' => 'execution.segment_order', 'path' => "{$at}/segments", 'expected' => $rule['stage'], 'message' => "thiếu chặng {$rule['stage']} của động tác {$binding['behavior_id']} — binding diễn mọi chặng, không được bỏ chặng."]);
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $index
     * @param  array<int, array<string, mixed>>  $behaviors  the behavior of each binding that has one, by binding index
     * @return list<array<string, mixed>> a property key two bindings write over overlapping time without the same blend declared by both behaviors
     */
    private static function conflicts(array $execution, array $world, array $index, array $behaviors): array
    {
        $problems = [];
        $list = [];

        foreach ($execution['bindings'] as $i => $binding) {
            if (! isset($index['duplicates'][$i])) {
                $list[] = [$i, $binding, isset($behaviors[$i]) ? self::blends($behaviors[$i], $binding) : []];
            }
        }

        foreach ($list as $b => [$j, $later, $laterBlends]) {
            foreach (array_slice($list, 0, $b) as [, $earlier, $earlierBlends]) {
                if (! ($earlier['start_ms'] < $later['end_ms'] && $later['start_ms'] < $earlier['end_ms'])) {
                    continue;
                }

                foreach ($later['writes'] as $k => $key) {
                    if (! in_array($key, $earlier['writes'], true) || (isset($laterBlends[$key], $earlierBlends[$key]) && $laterBlends[$key] === $earlierBlends[$key])) {
                        continue;
                    }

                    $from = max($earlier['start_ms'], $later['start_ms']);
                    $problems[] = self::problem(self::about($world, $later) + ['code' => 'execution.write_conflict', 'path' => "/bindings/{$j}/writes/{$k}", 't_ms' => $from, 'actual' => ['key' => $key, 'bindings' => [$earlier['binding_id'], $later['binding_id']]], 'message' => "{$key} bị {$earlier['binding_id']} và {$later['binding_id']} cùng điều khiển từ {$from} ms mà hai động tác không khai báo cùng một cách phối hợp (blend)."]);
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<array<string, mixed>> a prop with no entry in the prop catalogue, a scale its entry does not allow, a resource nothing uses (warning)
     */
    private static function resources(array $execution, array $world): array
    {
        $problems = [];
        $library = $world['props'];

        if ($execution['resources'] !== [] && $library['document'] === null) {
            return [self::problem(['code' => 'execution.resource_unfounded', 'shot_id' => $world['shot_id'], 'path' => '/resources', 'message' => 'chưa có thư viện đạo cụ để dựng các resource.'])];
        }

        $used = array_fill_keys($world['tools'], true);

        foreach ($execution['bindings'] as $binding) {
            foreach ($binding['objects'] as $value) {
                $used[$value] = true;
            }
        }

        foreach (array_keys(self::ITEM_LISTS) as $list) {
            foreach ($execution[$list] as $item) {
                foreach (['target', 'holds', 'drawn_by', 'subject', 'value'] as $field) {
                    if (is_string($item[$field] ?? null)) {
                        $used[$item[$field]] = true;
                    }
                }

                if (is_string($item['params']['item'] ?? null)) {
                    $used[$item['params']['item']] = true;
                }
            }
        }

        foreach ($execution['interaction_points'] as $point) {
            $used[$point['frame']] = true;
        }

        foreach ($execution['resources'] as $k => $resource) {
            $at = "/resources/{$k}";
            $prop = self::entry($library, 'props', 'prop', (string) $resource['prop_id']);

            if ($prop === null) {
                $problems[] = self::problem(['code' => 'execution.resource_unfounded', 'shot_id' => $world['shot_id'], 'path' => "{$at}/prop_id", 'actual' => $resource['prop_id'], 'message' => "thư viện đạo cụ không có {$resource['prop_id']} để dựng {$resource['id']}."]);

                continue;
            }

            $scale = (float) $resource['scale'];
            $rule = $prop['scale'] ?? null;
            $allowed = abs($scale - 1.0) <= self::EPSILON
                || ($prop['scalable'] ?? false) === true
                || is_array($rule) && $scale >= (float) ($rule['min'] ?? 1) - self::EPSILON && $scale <= (float) ($rule['max'] ?? 1) + self::EPSILON;

            if (! $allowed) {
                $problems[] = self::problem(['code' => 'execution.resource_unfounded', 'shot_id' => $world['shot_id'], 'path' => "{$at}/scale", 'expected' => is_array($rule) ? $rule : 1, 'actual' => $resource['scale'], 'message' => "đạo cụ {$resource['prop_id']} không cho đổi tỉ lệ {$resource['scale']}."]);
            }

            if (! isset($used[$resource['id']])) {
                $problems[] = self::problem(['code' => 'execution.resource_unfounded', 'severity' => 'warning', 'shot_id' => $world['shot_id'], 'path' => $at, 'actual' => $resource['id'], 'message' => "resource {$resource['id']} không được binding, kế hoạch hay mục nào dùng."]);
            }
        }

        return [...$problems, ...self::joints($execution, $world)];
    }

    /**
     * @return list<string> the names of the joints of a prop or a component entry: the keys of a map, the name or id of each item of a list
     */
    private static function jointNames(mixed $joints): array
    {
        if (! is_array($joints)) {
            return [];
        }

        return array_is_list($joints)
            ? array_values(array_map('strval', array_filter(array_map(static fn (mixed $joint): mixed => is_array($joint) ? ($joint['name'] ?? $joint['id'] ?? null) : null, $joints), 'is_string')))
            : array_map('strval', array_keys($joints));
    }

    /**
     * @return list<array<string, mixed>> a mechanism on joint:<name> its prop (the catalogue entry of its resource) or its set component (the catalogue entry of its component type) does not have; nothing when the entry is not known
     */
    private static function joints(array $execution, array $world): array
    {
        $problems = [];
        $library = $world['props'];
        $owners = array_column($execution['bindings'], null, 'binding_id');
        $resources = [];

        foreach ($execution['resources'] as $resource) {
            $resources[$resource['id']] ??= $resource;
        }

        foreach ($execution['mechanisms'] as $k => $mechanism) {
            if ($library['document'] === null || ! str_starts_with((string) $mechanism['property'], 'joint:')) {
                continue;
            }

            $target = (string) $mechanism['target'];
            $entry = str_starts_with($target, 'tool:')
                ? (isset($resources[$target]) ? self::entry($library, 'props', 'prop', (string) $resources[$target]['prop_id']) : null)
                : (isset($world['component_types'][substr($target, 7)]) ? self::entry($library, 'components', 'component', $world['component_types'][substr($target, 7)]) : null);
            $joint = substr((string) $mechanism['property'], 6);
            $names = self::jointNames($entry['joints'] ?? null);

            if ($entry !== null && ! in_array($joint, $names, true)) {
                $problems[] = self::problem(self::about($world, $owners[$mechanism['binding_id']] ?? null, $mechanism['binding_id']) + ['code' => 'execution.ref_missing', 'path' => "/mechanisms/{$k}/property", 'expected' => $names, 'actual' => $joint, 'message' => "{$target} không có khớp {$joint} trong thư viện đạo cụ".($names === [] ? '.' : ' (có: '.implode(', ', $names).').')]);
            }
        }

        return $problems;
    }

    /**
     * @param  list<array<string, mixed>>  $problems
     * @return array{ok: bool, problems: list<array<string, mixed>>} ok when no problem is an error
     */
    private static function layer(array $problems): array
    {
        return ['ok' => array_filter($problems, static fn (array $problem): bool => $problem['severity'] === 'error') === [], 'problems' => array_values($problems)];
    }

    /** @return string a JSON pointer step for a key */
    private static function step(int|string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], (string) $key);
    }

    /** @return string a value as a message shows it */
    private static function show(mixed $value): string
    {
        $text = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'…' : $text;
    }

    /** @return bool whether a decoded JSON value has the type a schema names */
    private static function typed(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'integer' => is_int($value) || is_float($value) && is_finite($value) && floor($value) === $value,
            'number' => is_int($value) || is_float($value) && is_finite($value),
            default => false,
        };
    }

    /**
     * @param  list<array{path: string, message: string, expected: mixed, actual: mixed}>  $out
     */
    private static function validateParameter(mixed $value, mixed $schema, string $path, array &$out): void
    {
        $fail = static function (string $message, mixed $expected = null, mixed $actual = null, ?string $at = null) use (&$out, $path): void {
            $out[] = ['path' => $at ?? $path, 'message' => $message, 'expected' => $expected, 'actual' => $actual];
        };

        if (! is_array($schema) || array_is_list($schema) && $schema !== []) {
            $fail('schema tham số của động tác không hợp lệ.');

            return;
        }

        $unknown = array_values(array_diff(array_keys($schema), self::PARAMETER_KEYWORDS));

        if ($unknown !== []) {
            $fail('schema tham số của động tác dùng từ khoá ngoài tập hỗ trợ: '.implode(', ', $unknown).'.', self::PARAMETER_KEYWORDS, $unknown);

            return;
        }

        if (array_key_exists('type', $schema)) {
            $types = array_values((array) $schema['type']);

            if (array_filter($types, static fn (mixed $type): bool => self::typed($value, (string) $type)) === []) {
                $fail('cần kiểu '.implode(' | ', $types).', nhận '.self::show($value).'.', $types, $value);

                return;
            }
        }

        if (is_array($schema['enum'] ?? null) && array_filter($schema['enum'], static fn (mixed $one): bool => Moto3DStructure::same($one, $value) && is_array($one) === is_array($value)) === []) {
            $fail('phải là một trong '.self::show($schema['enum']).', nhận '.self::show($value).'.', array_values($schema['enum']), $value);

            return;
        }

        if (self::typed($value, 'number')) {
            if ((is_int($schema['minimum'] ?? null) || is_float($schema['minimum'] ?? null)) && $value < $schema['minimum']) {
                $fail("không được nhỏ hơn {$schema['minimum']}, nhận ".self::show($value).'.', $schema['minimum'], $value);
            }

            if ((is_int($schema['maximum'] ?? null) || is_float($schema['maximum'] ?? null)) && $value > $schema['maximum']) {
                $fail("không được lớn hơn {$schema['maximum']}, nhận ".self::show($value).'.', $schema['maximum'], $value);
            }

            return;
        }

        if (self::typed($value, 'array')) {
            if (is_int($schema['minItems'] ?? null) && count($value) < $schema['minItems']) {
                $fail("cần ít nhất {$schema['minItems']} phần tử, nhận ".count($value).'.', $schema['minItems'], count($value));
            }

            if (is_int($schema['maxItems'] ?? null) && count($value) > $schema['maxItems']) {
                $fail("nhiều nhất {$schema['maxItems']} phần tử, nhận ".count($value).'.', $schema['maxItems'], count($value));
            }

            if (array_key_exists('items', $schema)) {
                foreach ($value as $i => $item) {
                    self::validateParameter($item, $schema['items'], $path.'/'.$i, $out);
                }
            }
        }

        if (self::typed($value, 'object')) {
            foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $key) {
                if (! array_key_exists($key, $value)) {
                    $fail("thiếu tham số {$key}.", $key, null);
                }
            }

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

            foreach ($value as $key => $item) {
                if (array_key_exists($key, $properties)) {
                    self::validateParameter($item, $properties[$key], $path.'/'.self::step($key), $out);
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $fail("động tác không nhận tham số {$key}.", array_keys($properties), $key, $path.'/'.self::step($key));
                }
            }
        }
    }
}
