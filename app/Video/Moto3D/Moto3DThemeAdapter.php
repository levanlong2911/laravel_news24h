<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\Video3DTaskSupport;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;
use Throwable;

/**
 * The adapter of a theme of the 3D reference engine (format moto-3d-theme-v1): a theme is data only — an approved
 * location in the shape the environment catalogue builds, an approved shot with its action timeline, the 3D model it
 * pins (Moto3DModel@1.0.0), the props of the prop catalogue it uses, where its people start, and one binding per
 * (step, actor) naming a behavior of the behavior catalogue with its objects and the parameters the theme fixes. The
 * adapter turns it into the same documents the moto path makes (Moto3DShotDraft, Moto3DExecutionDraft), hands them to
 * the layout solver for the open values, compiles and gates them with the same compiler and checks as the stored path,
 * and writes the runtime input of the capture page. A theme takes the place of the recognition of prose (the planning
 * rules); nothing after it knows which theme it plays.
 */
final class Moto3DThemeAdapter
{
    public const FORMAT = 'moto-3d-theme-v1';

    public const VERSION = 'moto-3d-theme-adapter-v1';

    /** @var string the folder of the theme documents, from the base path */
    public const DIRECTORY = 'resources/ai/moto/3d/themes';

    /** @var list<string> the keys a theme document holds */
    public const KEYS = ['format', 'theme_id', 'version', 'title_vi', 'description', 'project_id', 'model', 'characters', 'location', 'shot', 'resources', 'interaction_points', 'bindings'];

    /** @var list<string> the keys a theme document may hold: assets, the bindings of the local asset store it draws with (Moto3DAssetCatalog::pins(), {target, asset}) */
    public const OPTIONAL = ['assets'];

    /** @var string the render preset of an export (config video.moto3d.preset id) */
    public const PRESET = 'moto3d-9x16-1080p24-v1';

    /**
     * @param  string  $path  a theme document: an absolute path, or one from the base path
     * @return array<string, mixed> the theme document
     *
     * @throws RuntimeException when the file is missing or is not a JSON object
     */
    public static function load(string $path): array
    {
        $file = is_file($path) ? $path : base_path($path);

        if (! is_file($file)) {
            throw new RuntimeException("Không thấy tài liệu chủ đề {$path}.");
        }

        $theme = json_decode((string) file_get_contents($file), true);

        if (! is_array($theme) || array_is_list($theme)) {
            throw new RuntimeException("Tài liệu chủ đề {$path} không phải một object JSON.");
        }

        return $theme;
    }

    /** @return string sha256: and the hash of the theme document (CanonicalJson) */
    public static function sha256(array $theme): string
    {
        return CanonicalJson::hash($theme);
    }

    /**
     * What the theme does not hold for the engine: its format and keys, a model with its manifest, the location and the
     * shot ids, one binding for each (step, actor) of the action timeline, behaviors and versions of the catalogue,
     * roles and parameters the behavior has, resources of props the catalogue has, starts of the people of the shot.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    public static function problems(array $theme): array
    {
        $problems = [];

        if (($theme['format'] ?? null) !== self::FORMAT) {
            $problems[] = Moto3DStructure::problem('theme.format', '/format', 'Tài liệu chủ đề phải có format '.self::FORMAT.'.');
        }

        foreach (array_diff(self::KEYS, array_keys($theme)) as $key) {
            $problems[] = Moto3DStructure::problem('theme.missing', "/{$key}", "Tài liệu chủ đề thiếu khoá {$key}.");
        }

        foreach (array_diff(array_keys($theme), [...self::KEYS, ...self::OPTIONAL]) as $key) {
            $problems[] = Moto3DStructure::problem('theme.unknown', "/{$key}", "Tài liệu chủ đề có khoá lạ {$key}.");
        }

        foreach (array_values((array) ($theme['assets'] ?? [])) as $index => $binding) {
            if (! is_array($binding) || ! is_string($binding['target'] ?? null) || preg_match('/^(component|object|prop|character):\S+$/', $binding['target']) !== 1 || ! is_string($binding['asset'] ?? null) || Moto3DAssetCatalog::asset($binding['asset']) === null) {
                $problems[] = Moto3DStructure::problem('theme.asset', "/assets/{$index}", 'Mỗi gán tài nguyên của chủ đề cần target (component:, object:, prop:, character:) và asset có trong kho tài nguyên 3D.');
            }
        }

        if (! is_string($theme['version'] ?? null) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $theme['version']) !== 1) {
            $problems[] = Moto3DStructure::problem('theme.version', '/version', 'Phiên bản chủ đề phải có dạng MAJOR.MINOR.PATCH.');
        }

        if (! is_string($theme['model']['id'] ?? null) || ! is_array($theme['model']['manifest'] ?? null) || ($theme['model']['manifest']['format'] ?? null) !== 'moto-3d-model-v1') {
            $problems[] = Moto3DStructure::problem('theme.model', '/model', 'Chủ đề phải ghim một mô hình Moto3DModel@1.0.0 (id và manifest).');
        }

        if (! is_string($theme['location']['id'] ?? null) || preg_match('/^LOC[0-9]{2,3}$/', $theme['location']['id']) !== 1) {
            $problems[] = Moto3DStructure::problem('theme.location', '/location/id', 'Địa điểm của chủ đề cần id dạng LOCnn.');
        }

        $shot = is_array($theme['shot'] ?? null) ? $theme['shot'] : [];

        if (! is_string($shot['id'] ?? null) || preg_match('/^SC[0-9]+_SH[0-9]+$/', $shot['id']) !== 1) {
            $problems[] = Moto3DStructure::problem('theme.shot', '/shot/id', 'Shot của chủ đề cần id dạng SCnn_SHnn.');
        }

        $wanted = [];

        foreach (array_values(array_filter((array) ($shot['action_timeline'] ?? []), 'is_array')) as $step) {
            $actors = array_values(array_filter((array) ($step['actor_ids'] ?? []), 'is_string'));

            foreach ($actors === [] ? ['vehicle'] : $actors as $actor) {
                $wanted[($step['id'] ?? '').'.'.$actor] = true;
            }
        }

        $given = [];
        $props = Moto3DPropCatalog::ids();
        $resources = [];

        foreach (array_values((array) ($theme['resources'] ?? [])) as $index => $resource) {
            if (! is_array($resource) || ! is_string($resource['id'] ?? null) || ! in_array($resource['prop_id'] ?? null, $props, true)) {
                $problems[] = Moto3DStructure::problem('theme.resource', "/resources/{$index}", 'Tài nguyên của chủ đề cần id tool:<id> và prop_id có trong thư viện đạo cụ.');

                continue;
            }

            $resources[$resource['id']] = true;
        }

        foreach (array_values((array) ($theme['bindings'] ?? [])) as $index => $binding) {
            $at = "/bindings/{$index}";
            $id = is_array($binding) ? (string) ($binding['binding_id'] ?? '') : '';
            $behavior = is_array($binding) && is_string($binding['behavior_id'] ?? null) ? Moto3DBehaviorCatalog::behavior($binding['behavior_id']) : null;

            if (! isset($wanted[$id])) {
                $problems[] = Moto3DStructure::problem('theme.binding_extra', "{$at}/binding_id", "Binding {$id} không ứng với (bước, người) nào của action_timeline.");

                continue;
            }

            if (isset($given[$id])) {
                $problems[] = Moto3DStructure::problem('theme.binding_duplicate', "{$at}/binding_id", "Binding {$id} có hai lần.");
            }

            $given[$id] = true;

            if ($behavior === null) {
                $problems[] = Moto3DStructure::problem('theme.behavior', "{$at}/behavior_id", "Binding {$id} gọi động tác không có trong thư viện động tác.");

                continue;
            }

            foreach (array_keys((array) ($binding['objects'] ?? [])) as $role) {
                if (! isset($behavior['objects'][$role])) {
                    $problems[] = Moto3DStructure::problem('theme.role', "{$at}/objects/{$role}", "Động tác {$behavior['id']} không có vai {$role}.");
                }
            }

            foreach ((array) ($binding['objects'] ?? []) as $role => $ref) {
                if (is_string($ref) && str_starts_with($ref, 'tool:') && ! isset($resources[$ref])) {
                    $problems[] = Moto3DStructure::problem('theme.ref', "{$at}/objects/{$role}", "Binding {$id} gọi {$ref} nhưng chủ đề không có tài nguyên đó.");
                }
            }

            foreach ([...array_keys((array) ($binding['parameters'] ?? [])), ...array_values((array) ($binding['open'] ?? []))] as $name) {
                if (! isset($behavior['parameters']['properties'][$name])) {
                    $problems[] = Moto3DStructure::problem('theme.parameter', "{$at}/parameters", "Động tác {$behavior['id']} không có tham số {$name}.");
                }
            }

            if (! is_string($binding['phase'] ?? null) || preg_match('/^[a-z][a-z0-9_]*$/', $binding['phase']) !== 1 || ! is_array($binding['evidence'] ?? null) || $binding['evidence'] === []) {
                $problems[] = Moto3DStructure::problem('theme.binding', $at, "Binding {$id} cần phase và ít nhất một bằng chứng.");
            }
        }

        foreach (array_keys(array_diff_key($wanted, $given)) as $id) {
            $problems[] = Moto3DStructure::problem('theme.binding_missing', '/bindings', "Chủ đề thiếu binding {$id}.");
        }

        $starts = array_column(array_filter((array) ($theme['characters'] ?? []), 'is_array'), null, 'id');

        foreach ((array) ($shot['people'] ?? []) as $index => $person) {
            $id = is_array($person) ? ($person['character'] ?? null) : null;

            if (! is_string($id) || ! isset($starts[$id]) || ! Moto3DStructure::vec3($starts[$id]['start']['position'] ?? null) || ! Moto3DCoordinates::finite($starts[$id]['start']['heading_deg'] ?? null)) {
                $problems[] = Moto3DStructure::problem('theme.start', "/shot/people/{$index}", 'Mỗi người của shot cần chỗ đứng và hướng ở khung đầu trong characters.');
            }
        }

        return $problems;
    }

    /** @return array{id: string, sha256: string, manifest: array<string, mixed>} the 3D model the theme pins, its hash the bare hex of its manifest (CanonicalJson) */
    public static function model(array $theme): array
    {
        $manifest = (array) $theme['model']['manifest'];

        return ['id' => (string) $theme['model']['id'], 'sha256' => substr(CanonicalJson::hash($manifest), 7), 'manifest' => $manifest];
    }

    /**
     * The shot of the theme as one row of Video3DSourceService::forExecutions(): the approved shot, its location and the
     * pinned model; the source fingerprint is the hash of the theme document, the environment fingerprint the hash of its
     * location.
     *
     * @return array<string, mixed>
     */
    public static function source(array $theme): array
    {
        $shot = (array) $theme['shot'];
        $location = (array) $theme['location'];
        $fingerprint = self::sha256($theme);
        $environment = CanonicalJson::hash($location);
        $token = ['version' => self::FORMAT, 'theme_id' => (string) $theme['theme_id'], 'theme_version' => (string) $theme['version'], 'content_hash' => $fingerprint];

        return [
            'ready' => true,
            'missing' => [],
            'gaps' => [],
            'shot_token' => $token,
            'scene_token' => null,
            'location_id' => (string) $location['id'],
            'environment_fingerprint' => $environment,
            'plate' => null,
            'characters' => [],
            'sources' => ['shot_token' => $token, 'scene_token' => null, 'environment_fingerprint' => $environment, 'location_id' => (string) $location['id'], 'characters' => []],
            'images' => [],
            'source_fingerprint' => $fingerprint,
            'shot' => $shot,
            'scene' => null,
            'location' => $location,
            'model' => self::model($theme),
            'execution_inputs' => [
                'version' => self::VERSION,
                'shot_id' => (string) $shot['id'],
                'source_fingerprint' => $fingerprint,
                'work_items' => (array) ($shot['work_items'] ?? []),
                'people' => (array) ($shot['people'] ?? []),
                'held_parts' => (array) ($shot['held_parts'] ?? []),
                'location' => $location,
                'environment' => ['location' => $location, 'shot' => $shot['environment'] ?? null, 'fingerprint' => $environment, 'plate' => null],
                'design' => null,
                'timeline' => [$shot],
            ],
            'execution_missing' => [],
        ];
    }

    /** @return array{characters: list<array{id: string, position: list<float>, heading_deg: float, pose: string}>} where the people of the theme stand at the first frame, as the solver reads continuity_in */
    public static function starts(array $theme): array
    {
        $characters = [];

        foreach ((array) $theme['characters'] as $person) {
            if (is_array($person) && is_array($person['start'] ?? null)) {
                $characters[] = ['id' => (string) $person['id'], 'position' => array_map('floatval', (array) $person['start']['position']), 'heading_deg' => (float) $person['start']['heading_deg'], 'pose' => (string) ($person['start']['pose'] ?? 'stand')];
            }
        }

        return ['characters' => $characters];
    }

    /**
     * The plan and the execution of the theme's shot: the drafts, the bindings of the theme, the layout solver for the
     * open values (people, props, camera), then the gate of the stored path (fixed values, compile, final state, plan
     * check against its draft, data / executable / camera layers).
     *
     * @param  array<string, mixed>  $context  solver (callable with the signature of Moto3DShotLayoutSolver::solve; the released solver when absent), runtime_check (a callable, false for none; the node check of Moto3DRuntimeCheck when absent), budget (over config video.moto3d.planner.budget), continuity_in (the end state of a shot before, Video3DShotService::continuityState(); the starts of the theme when absent)
     * @return array{status: 'full'|'blocked', plan: ?array<string, mixed>, execution: ?array<string, mixed>, bindings: list<array<string, mixed>>, problems: list<array<string, mixed>>, warnings: list<array<string, mixed>>, build: array<string, mixed>}
     */
    public static function plan(array $theme, array $context = []): array
    {
        $build = ['adapter' => self::VERSION, 'theme' => ['id' => $theme['theme_id'] ?? null, 'version' => $theme['version'] ?? null, 'sha256' => self::sha256($theme)], 'solver' => Moto3DShotLayoutSolver::VERSION, 'tried' => 0];
        $invalid = self::problems($theme);

        if ($invalid !== []) {
            return self::result('blocked', null, null, [], array_map(static fn (array $problem): array => self::problem($problem['code'], $problem['message'], ['path' => $problem['path']]), $invalid), [], $build);
        }

        $source = self::source($theme);
        $model = $source['model'];
        $manifest = $model['manifest'];
        $shot = $source['shot'];
        $shotId = (string) $shot['id'];
        $draft = Moto3DShotDraft::build((string) $theme['project_id'], $shot, $source['location'], $model, $source['sources']);
        $executionDraft = Moto3DExecutionDraft::build($shot, $draft, $model, $source['execution_inputs']);
        [$executionDraft['document'], $rows] = self::filled($theme, $executionDraft['document']);
        $budget = Moto3DPlanningRules::budget(array_replace((array) config('video.moto3d.planner.budget', []), (array) ($context['budget'] ?? [])));
        $camera = Moto3DCameraCheck::sourceContext($shot);
        $runtime = $context['runtime_check'] ?? null;

        if ($runtime === null) {
            $runtime = (new Moto3DRuntimeCheck)->callback(array_values($draft['context']['steps']), $camera, $manifest, (int) $budget['runtime_checks']);
        }

        $solver = is_callable($context['solver'] ?? null) ? $context['solver'] : [Moto3DShotLayoutSolver::class, 'solve'];
        $solverContext = [
            'project_id' => (string) $theme['project_id'],
            'continuity_in' => is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : self::starts($theme),
            'budget' => $budget,
            'catalogs' => [],
            'runtime_check' => is_callable($runtime) ? $runtime : null,
            'source' => $source,
            'unplaced_objects' => [],
            'seated_at_start' => [],
        ];

        try {
            $answer = $solver($draft, $executionDraft, $rows, $model, $solverContext);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, self::views($rows, [], false), [self::problem('planner.engine_error', 'Bộ giải bố cục lỗi: '.$e->getMessage(), ['shot_id' => $shotId])], [], $build);
        }

        $build['tried'] = (int) ($answer['tried'] ?? 0);
        $build['chosen'] = is_array($answer['chosen'] ?? null) ? $answer['chosen'] : null;
        $plan = is_array($answer['fill']['plan'] ?? null) ? $answer['fill']['plan'] : null;
        $execution = is_array($answer['fill']['execution'] ?? null) ? $answer['fill']['execution'] : null;
        $solverProblems = array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem($problem), array_values(array_filter((array) ($answer['problems'] ?? []), static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === 'error')));

        if ($solverProblems !== [] || $plan === null || $execution === null) {
            $problems = $solverProblems !== [] ? $solverProblems : [self::problem('planner.solver_limit', 'Bộ giải bố cục không trả kế hoạch và kế hoạch thực thi đầy đủ.', ['shot_id' => $shotId])];

            return self::result('blocked', null, null, self::views($rows, $problems, false), $problems, [], $build);
        }

        $owned = self::ownedChanges($rows, $execution, $shotId);

        if ($owned !== []) {
            return self::result('blocked', null, null, self::views($rows, $owned, false), $owned, [], $build);
        }

        try {
            $gate = self::gate($draft, $executionDraft, $shot, $plan, $execution, $manifest);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, self::views($rows, [], false), [self::problem('planner.engine_error', 'Bộ biên dịch hoặc bộ kiểm lỗi: '.$e->getMessage(), ['shot_id' => $shotId])], [], $build);
        }

        if ($gate['errors'] !== []) {
            return self::result('blocked', null, null, self::views($rows, $gate['errors'], false), $gate['errors'], $gate['warnings'], $build);
        }

        return self::result('full', $gate['plan'], $gate['execution'], self::views($rows, [], true), [], $gate['warnings'], $build);
    }

    /**
     * The runtime input of the capture page for a full plan of the theme (CONTRACT §2, mode shot): the plan with its
     * revision, the execution pinned to it, the libraries and the preset.
     *
     * @param  array<string, mixed>  $result  plan() with status full
     * @param  array<string, mixed>  $options  plan_id (a uuid; one derived from the theme hash when absent), render_id, assets (false: no asset pins even when the theme binds assets)
     * @return array<string, mixed> with assets, the asset pins of the theme's bindings (Moto3DAssetCatalog::pins()), when one applies to the plan
     *
     * @throws RuntimeException when the result has no plan, or a pinned asset file or its licence is missing or off its pin
     */
    public static function runtimeInput(array $theme, array $result, array $options = []): array
    {
        if (($result['status'] ?? null) !== 'full' || ! is_array($result['plan'] ?? null) || ! is_array($result['execution'] ?? null)) {
            throw new RuntimeException('Chỉ kế hoạch đầy đủ (full) mới có đầu vào runtime.');
        }

        $source = self::source($theme);
        $model = $source['model'];
        $hex = substr(self::sha256($theme), 7);
        $planId = (string) ($options['plan_id'] ?? sprintf('%s-%s-4%s-8%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3), substr($hex, 16, 3), substr($hex, 19, 12)));
        $document = array_diff_key((array) $result['plan'], ['validation' => true]);
        $document['revision'] = 1;
        $document = (array) json_decode(Moto3DStructure::encode(Moto3DStructure::plan($document)), true, 512, JSON_THROW_ON_ERROR);
        $hash = Moto3DShotDraft::hash($document);
        $execution = (array) $result['execution'];
        $execution['pins'] = array_replace((array) ($execution['pins'] ?? []), ['plan_id' => $planId, 'plan_sha256' => $hash, 'model_id' => $model['id'], 'model_sha256' => 'sha256:'.$model['sha256'], 'source_fingerprint' => $source['source_fingerprint']], Video3DTaskSupport::libraryPins());
        $execution = Video3DTaskSupport::storedExecution($execution);
        $frames = Moto3DShotDraft::frameCount((int) $document['output']['duration_ms'], (int) $document['output']['fps']);
        $bindings = ($options['assets'] ?? true) === false ? [] : array_values(array_filter((array) ($theme['assets'] ?? []), 'is_array'));
        $assets = $bindings === [] ? null : Moto3DAssetCatalog::pins($bindings, $document, $execution);
        $refused = $assets === null ? [] : Moto3DAssetCatalog::pinProblems($assets);

        if ($refused !== []) {
            throw new RuntimeException(Moto3DAssetCatalog::text($refused));
        }

        return [
            'mode' => 'shot',
            'render_id' => (string) ($options['render_id'] ?? 'theme-'.$theme['theme_id'].'-'.$document['shot_id']),
            'model' => $model['manifest'],
            'plan' => $document,
            'execution' => $execution,
            'preset' => ['id' => self::PRESET, 'width' => (int) $document['output']['width'], 'height' => (int) $document['output']['height'], 'fps' => (int) $document['output']['fps'], 'duration_ms' => (int) $document['output']['duration_ms'], 'frames' => $frames],
            'expected_frames' => $frames,
            'catalog' => Moto3DEnvironmentCatalog::forEnvironment($document['environment']),
            'catalog_sha256' => $document['environment']['catalog_sha256'],
            'props' => Moto3DPropCatalog::runtime(),
            'props_sha256' => Moto3DPropCatalog::sha256(),
            'tolerances' => json_decode(Moto3DTolerances::json(), false, 64, JSON_THROW_ON_ERROR),
            'tolerances_sha256' => Moto3DTolerances::sha256(),
            'behaviors' => Moto3DBehaviorCatalog::runtime(),
            'behaviors_sha256' => Moto3DBehaviorCatalog::sha256(),
        ] + ($assets === null ? [] : ['assets' => $assets]);
    }

    /**
     * @param  array<string, mixed>  $document  the execution draft document
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the document with every binding of the theme filled, its resources and interaction points, and the rows the solver is handed (open: the parameters it fills; parameters: the ones it keeps)
     */
    private static function filled(array $theme, array $document): array
    {
        $given = array_column(array_values(array_filter((array) $theme['bindings'], 'is_array')), null, 'binding_id');
        $rows = [];

        foreach ($document['bindings'] as $index => $binding) {
            $row = $given[$binding['binding_id']];
            $behavior = (array) Moto3DBehaviorCatalog::behavior((string) $row['behavior_id']);
            $document['bindings'][$index] = array_merge($binding, [
                'behavior_id' => (string) $row['behavior_id'],
                'behavior_version' => (int) ($behavior['version'] ?? 1),
                'phase' => (string) $row['phase'],
                'objects' => (object) (array) $row['objects'],
                'parameters' => (object) (array) ($row['parameters'] ?? []),
                'evidence' => array_values((array) $row['evidence']),
            ]);
            $rows[] = [
                'binding_id' => (string) $binding['binding_id'],
                'step_id' => (string) $binding['step_id'],
                'actor' => (string) $binding['actor'],
                'event_ids' => (array) $binding['event_ids'],
                'index' => $index,
                'behavior_id' => (string) $row['behavior_id'],
                'basis' => ['theme' => (string) $theme['theme_id'], 'version' => (string) $theme['version'], 'pointer' => '/bindings/'.array_search($binding['binding_id'], array_keys($given), true)],
                'status' => 'performed',
                'problems' => [],
                'open' => array_values(array_map('strval', (array) ($row['open'] ?? []))),
                'objects' => (array) $row['objects'],
                'parameters' => (array) ($row['parameters'] ?? []),
                'seeds' => [],
            ];
        }

        $document['resources'] = array_values(array_map(static fn (array $resource): array => $resource, array_filter((array) $theme['resources'], 'is_array')));
        $document['interaction_points'] = array_values(array_filter((array) $theme['interaction_points'], 'is_array'));

        return [json_decode((string) json_encode($document, JSON_PRESERVE_ZERO_FRACTION), true), $rows];
    }

    /** @return list<array<string, mixed>> a planner.solver_limit problem for every binding whose behavior, objects or theme parameters the solver changed, or that it dropped */
    private static function ownedChanges(array $rows, array $execution, string $shotId): array
    {
        $bindings = array_column(array_values(array_filter((array) ($execution['bindings'] ?? []), 'is_array')), null, 'binding_id');
        $problems = [];

        foreach ($rows as $row) {
            $got = $bindings[$row['binding_id']] ?? null;
            $same = is_array($got)
                && ($got['behavior_id'] ?? null) === $row['behavior_id']
                && Moto3DStructure::same((array) ($got['objects'] ?? []), $row['objects'])
                && Moto3DStructure::same(array_intersect_key((array) ($got['parameters'] ?? []), $row['parameters']), $row['parameters']);

            if (! $same) {
                $problems[] = self::problem('planner.solver_limit', "Bộ giải bố cục đổi động tác, vai hoặc tham số mà chủ đề đã cố định ở {$row['binding_id']} — không nhận.", ['shot_id' => $shotId, 'step_id' => $row['step_id'], 'actor' => $row['actor'], 'event_ids' => $row['event_ids'], 'binding_id' => $row['binding_id'], 'path' => "/bindings/{$row['index']}"]);
            }
        }

        return $problems;
    }

    /**
     * The gate of the stored path, as Moto3DShotPlanner gates a solved shot: the fixed values of the execution draft, the compile, the final state, the plan check against its draft and the plan gate, the data, executable and camera layers.
     *
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    private static function gate(array $draft, array $executionDraft, array $shot, array $plan, array $execution, array $manifest): array
    {
        return Moto3DShotPlanner::gate(['draft' => $draft, 'execution_draft' => $executionDraft, 'shot' => $shot, 'shot_id' => (string) $shot['id']], $plan, $execution, $manifest);
    }

    /** @return list<array{binding_id: string, behavior_id: string, basis: array<string, mixed>, status: string, problems: list<array<string, mixed>>}> the bindings with their own problems: performed in a made plan, blocked when they carry a problem, else not_performed */
    private static function views(array $rows, array $problems, bool $made): array
    {
        return array_map(static function (array $row) use ($problems, $made): array {
            $own = array_values(array_filter($problems, static fn (array $problem): bool => ($problem['binding_id'] ?? null) === $row['binding_id']));

            return ['binding_id' => $row['binding_id'], 'behavior_id' => $row['behavior_id'], 'basis' => $row['basis'], 'status' => $made ? 'performed' : ($own !== [] ? 'blocked' : 'not_performed'), 'problems' => $own];
        }, $rows);
    }

    /** @return array<string, mixed> plan() */
    private static function result(string $status, ?array $plan, ?array $execution, array $bindings, array $problems, array $warnings, array $build): array
    {
        return ['status' => $status, 'plan' => $plan, 'execution' => $execution, 'bindings' => $bindings, 'problems' => array_values($problems), 'warnings' => array_values($warnings), 'build' => $build];
    }

    /** @return array<string, mixed> a problem of Moto3DExecutionCheck::problem() */
    private static function problem(string $code, string $message, array $fields): array
    {
        return Moto3DExecutionCheck::problem(['code' => $code, 'severity' => 'error', 'message' => $message] + $fields);
    }
}
