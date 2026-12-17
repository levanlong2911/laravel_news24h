<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\Video3DRenderService;
use App\Services\Video\Video3DTaskSupport;
use App\Video\Superyacht\Support\CanonicalJson;
use ReflectionMethod;
use Throwable;

final class Moto3DShotPlanner
{
    public const VERSION = 'moto-3d-shot-planner-v11';

    /** @var ?array<string, string> PHP executable dependencies pinned once for this process */
    private static ?array $executionCode = null;

    /** @var float the step of the grid of headings rideGroup() tries for the opening of the first shot of a group */
    public const HEADING_STEP_DEG = 0.5;

    /** @var int the most headings rideGroup() hands the first shot of a group (the solver places the vehicle for each) */
    public const GROUP_HEADINGS = 9;

    /** @var float how far apart, at least, the headings rideGroup() hands over lie, so that they spread over the range that holds the views */
    public const GROUP_HEADING_SPREAD_DEG = 5.0;

    /** @var int the most arcs with no side named whose side rideGroup() chooses (each doubles the options) */
    public const GROUP_FREE_ARCS = 3;

    /** @var string the layout solver used when none is given */
    public const SOLVER_CLASS = 'App\\Video\\Moto3D\\Moto3DShotLayoutSolver';

    /** @var array<string, string> every planner code with what it says of the failure: sources (not ready to plan), capability (ours), policy (a step the sources time shorter than a limit of our animation policy needs — never evidence that the source is wrong), source (a proven conflict of the approved sources: source-fixed positions and times against the engine's physical limits only) */
    public const CODES = [
        'planner.sources_not_ready' => 'sources',
        'planner.unsupported_action' => 'capability',
        'planner.ambiguous_binding' => 'capability',
        'planner.role_missing' => 'capability',
        'planner.solver_missing' => 'capability',
        'planner.solver_limit' => 'capability',
        'planner.engine_error' => 'capability',
        'planner.policy_limit' => 'policy',
        'planner.source_conflict' => 'source',
        'planner.first_frame_conflict' => 'source',
        'planner.continuity_conflict' => 'source',
    ];

    /** @var list<string> the codes of a binding proven not performable as the sources time it (a layout-only plan may list it as not performed) */
    public const PROOF_CODES = ['planner.policy_limit', 'planner.source_conflict'];

    /** @var string a light of the operating state: the light Pnn-Lnn of part Pnn, or the part itself */
    public const LIGHT_ID = '/^(P[0-9]{2,3})(-L[0-9]{2})?$/';

    /** @var list<string> the pose words of the first frame that stand a flat prop on its edge instead of laying it on its support */
    public const ON_EDGE_WORDS = ['upright', 'vertical', 'standing'];

    /** @var float how near the ground the lowest point of a side stand is drawn when the model draws it down, in millimetres */
    public const STAND_GROUND_MM = 20.0;

    /** @var float how far the leg of a side stand that is folded up falls from its pivot at most, as a share of its length (about 20 degrees off level) */
    public const STAND_LEVEL_SHARE = 0.35;

    /** @var float clearance of a generated groove from the design face boundary, in metres */
    public const GROOVE_EDGE_M = 0.001;

    /** @var ?callable(array, array, array, array, array): array */
    private $solver;

    private string $solverVersion;

    /**
     * @param  ?callable(array, array, array, array, array): array  $solver  the layout solver (Moto3DShotLayoutSolver::solve() signature); the released solver when null and it exists
     * @param  ?string  $solverVersion  the version the planning key pins for the given solver; the VERSION of the released solver when null
     */
    public function __construct(?callable $solver = null, ?string $solverVersion = null)
    {
        if ($solver === null && class_exists(self::SOLVER_CLASS)) {
            $class = self::SOLVER_CLASS;
            $static = method_exists($class, 'solve') && (new ReflectionMethod($class, 'solve'))->isStatic();
            $solver = method_exists($class, 'solve') ? ($static ? [$class, 'solve'] : [new $class, 'solve']) : null;
            $solverVersion ??= defined($class.'::VERSION') ? (string) constant($class.'::VERSION') : null;
        }

        $this->solver = $solver;
        $this->solverVersion = $solverVersion ?? 'none';
    }

    /**
     * @param  array<string, mixed>  $source  one shot of Video3DSourceService::forExecutions()
     * @param  array{id: string, sha256: string, manifest: array<string, mixed>}  $model  the 3D model in use (the source's model)
     * @param  array<string, mixed>  $context  project_id (else the model's), continuity_in (the end state of the previous shot when the sources link them, else null), budget (over the rules' search defaults), catalogs (handed to the solver), runtime_check (callable handed to the solver), policy (the mode of Moto3DRenderPolicy, reference_readable when absent: every binding is performed inside its step, deviations are recorded as warnings, and reference camera adjustments are explicit; strict preserves the original blocking behavior)
     * @return array{status: 'full'|'layout_only'|'blocked', plan: ?array<string, mixed>, execution: ?array<string, mixed>, bindings: list<array{binding_id: string, behavior_id: ?string, basis: array<string, mixed>, status: 'performed'|'not_performed'|'blocked', problems: list<array<string, mixed>>}>, problems: list<array<string, mixed>>, planning_key: string, unperformed: list<string>, build: array{planner: string, solver: string, rules_sha256: string, tried: int, inputs: array<string, mixed>}} planning_key the hash of build.inputs (planningInputs())
     */
    public function plan(array $source, array $model, array $context = []): array
    {
        $mode = Moto3DRenderPolicy::mode($context['policy'] ?? null);
        $relaxed = Moto3DRenderPolicy::relaxed($mode);
        $inputs = self::planningInputs($source, $model, $context, $this->solverVersion);
        $key = CanonicalJson::hash($inputs);
        $build = ['planner' => self::VERSION, 'solver' => $this->solverVersion, 'rules_sha256' => Moto3DPlanningRules::sha256(), 'tried' => 0, 'policy' => Moto3DRenderPolicy::pin($mode), 'inputs' => $inputs];

        try {
            $seen = self::recognise($source, $model, $context);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, [], [self::problem('planner.engine_error', 'Bộ lập kế hoạch lỗi khi đọc nguồn: '.$e->getMessage(), [])], $key, [], $build);
        }

        if (! $seen['ready']) {
            return self::result('blocked', null, null, [], $seen['problems'], $key, [], $build);
        }

        $build['first_frame'] = $seen['first_frame'];
        $build['execution_version'] = $seen['execution_draft']['document']['schema_version'] ?? null;
        $rows = $seen['rows'];
        $seen['problems'] = Moto3DRenderPolicy::apply($seen['problems'], $mode);
        [$stopped, $carried] = Moto3DRenderPolicy::split($seen['problems']);

        if ($stopped !== []) {
            return self::result('blocked', null, null, self::views($rows, $seen['problems'], [], false), $seen['problems'], $key, [], $build);
        }

        if (array_filter($rows, static fn (array $row): bool => $row['problems'] !== []) !== []) {
            return self::result('blocked', null, null, self::views($rows, [], [], false), array_merge(...array_column($rows, 'problems')), $key, [], $build);
        }

        if ($this->solver === null) {
            return self::result('blocked', null, null, self::views($rows, [], [], false), [self::problem('planner.solver_missing', 'Chưa có bộ giải bố cục (Moto3DShotLayoutSolver) — kế hoạch bằng code chưa đặt được người, xe, đạo cụ và camera.', ['shot_id' => $seen['shot_id']])], $key, [], $build);
        }

        $solverContext = [
            'project_id' => $seen['project_id'],
            'continuity_in' => $context['continuity_in'] ?? null,
            'group' => is_array($context['group'] ?? null) ? $context['group'] : null,
            'budget' => Moto3DPlanningRules::budget(array_replace((array) config('video.moto3d.planner.budget', []), (array) ($context['budget'] ?? []))),
            'catalogs' => (array) ($context['catalogs'] ?? []),
            'runtime_check' => is_callable($context['runtime_check'] ?? null) ? $context['runtime_check'] : null,
            'camera_plan' => is_callable($context['camera_plan'] ?? null) ? $context['camera_plan'] : null,
            'policy' => $mode,
            'source' => $source,
            'shot' => $seen['shot'],
            'unplaced_objects' => $seen['unplaced'],
            'seated_at_start' => $seen['seated_at_start'],
        ];

        try {
            $answer = ($this->solver)($seen['draft'], $seen['execution_draft'], self::solverRows($rows), $model, $solverContext);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, self::views($rows, [], [], false), [self::problem('planner.engine_error', 'Bộ giải bố cục lỗi: '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().').', ['shot_id' => $seen['shot_id']])], $key, [], $build);
        }

        $build['tried'] = is_array($answer) ? (int) ($answer['tried'] ?? 0) : 0;
        $build['search'] = is_array($answer['search'] ?? null) ? $answer['search'] : null;
        $plan = is_array($answer['fill']['plan'] ?? null) ? $answer['fill']['plan'] : null;
        $execution = is_array($answer['fill']['execution'] ?? null) ? $answer['fill']['execution'] : null;

        if ($relaxed) {
            return self::performed($seen, $rows, $plan, $execution, array_values(array_filter((array) ($answer['problems'] ?? []), 'is_array')), $carried, (array) $model['manifest'], $mode, $key, $build);
        }

        $solverProblems = array_values(array_filter((array) ($answer['problems'] ?? []), static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === 'error'));
        $proven = [];
        $others = [];

        foreach ($solverProblems as $problem) {
            if (in_array($problem['code'] ?? null, self::PROOF_CODES, true) && is_string($problem['binding_id'] ?? null) && in_array($problem['binding_id'], array_column($rows, 'binding_id'), true)) {
                $proven[$problem['binding_id']] ??= Moto3DExecutionCheck::problem(['code' => self::proofCode((array) ($problem['expected']['basis'] ?? []), (string) $problem['code'])] + $problem);
            } else {
                $others[] = $problem;
            }
        }

        if ($others === []) {
            $solverProblems = [];
        }

        if ($solverProblems !== [] || $plan === null || $execution === null) {
            $problems = $solverProblems !== [] ? array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem($problem), $solverProblems) : [self::problem('planner.solver_limit', 'Bộ giải bố cục không trả kế hoạch và kế hoạch thực thi đầy đủ.', ['shot_id' => $seen['shot_id']])];

            return self::result('blocked', null, null, self::views($rows, $problems, [], false), $problems, $key, [], $build);
        }

        $owned = self::ownedChanges($rows, $execution, $seen['shot_id']);

        if ($owned !== []) {
            return self::result('blocked', null, null, self::views($rows, $owned, [], false), $owned, $key, [], $build);
        }

        try {
            $gate = self::gate($seen, $plan, $execution, (array) $model['manifest']);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, self::views($rows, [], [], false), [self::problem('planner.engine_error', 'Bộ biên dịch hoặc bộ kiểm lỗi: '.$e->getMessage(), ['shot_id' => $seen['shot_id']])], $key, [], $build);
        }

        if ($gate['errors'] === [] && $proven === []) {
            return self::result('full', $gate['plan'], $gate['execution'], self::views($rows, [], [], true), $gate['warnings'], $key, [], $build);
        }

        $conflicts = self::provenDurations($gate, $rows, $seen, $proven);

        if ($conflicts !== null) {
            $unperformed = array_values(array_keys($conflicts));

            return self::result('layout_only', $gate['plan'], $gate['execution'], self::views($rows, [...array_values($conflicts), ...$gate['errors']], $unperformed, true), [...array_values($conflicts), ...$gate['errors']], $key, $unperformed, $build);
        }

        return self::result('blocked', null, null, self::views($rows, $gate['errors'], [], false), $gate['errors'], $key, [], $build);
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the recognition of every binding
     * @param  list<array<string, mixed>>  $solverProblems  what the solver reported (its limits, its proofs, the runtime check of the candidate it kept)
     * @param  list<array<string, mixed>>  $carried  the warnings of the recognition
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed> plan(): full with warnings, or blocked; blocked on what the solver reported alone when it found no place for the vehicle (planner.no_room at /vehicle), the compile and the camera checks of a plan with no valid placement of the vehicle never run
     */
    private static function performed(array $seen, array $rows, ?array $plan, ?array $execution, array $solverProblems, array $carried, array $manifest, string $mode, string $key, array $build): array
    {
        $shotId = (string) $seen['shot_id'];
        $refuse = static function (array $errors) use ($rows, $carried, $key, $build): array {
            $problems = [...$errors, ...$carried];

            return self::result('blocked', null, null, self::views($rows, $problems, [], false), $problems, $key, [], $build);
        };

        if ($plan === null || $execution === null) {
            return $refuse([self::problem('planner.engine_error', 'Bộ giải bố cục không trả kế hoạch và kế hoạch thực thi đầy đủ.', ['shot_id' => $shotId])]);
        }

        if (array_filter($solverProblems, static fn (array $problem): bool => ($problem['code'] ?? null) === 'planner.no_room' && ($problem['path'] ?? null) === '/vehicle') !== []) {
            return $refuse(Moto3DRenderPolicy::apply(array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem($problem + ['shot_id' => $shotId]), $solverProblems), $mode));
        }

        $owned = self::ownedChanges($rows, $execution, $shotId);

        if ($owned !== []) {
            return $refuse(array_map(static fn (array $problem): array => ['code' => 'planner.engine_error'] + $problem, $owned));
        }

        try {
            $gate = self::gate($seen, $plan, $execution, $manifest, $mode);
        } catch (Throwable $e) {
            return $refuse([self::problem('planner.engine_error', 'Bộ biên dịch hoặc bộ kiểm lỗi: '.$e->getMessage(), ['shot_id' => $shotId])]);
        }

        $same = static fn (array $problem): string => ($problem['policy']['was'] ?? $problem['code']).'|'.($problem['binding_id'] ?? '').'|'.($problem['path'] ?? '').'|'.json_encode($problem['t_ms'] ?? null);
        $found = [...$gate['errors'], ...$gate['warnings']];
        $known = array_fill_keys(array_map($same, $found), true);
        $compiled = array_column((array) ($gate['execution']['bindings'] ?? []), null, 'binding_id');

        foreach ($rows as $row) {
            if ((array) ($compiled[$row['binding_id']]['segments'] ?? []) === []) {
                $found[] = self::problem('execution.motion_missing', "Bước {$row['step_id']} của {$row['actor']} không có chuyển động nào sau biên dịch — không dựng shot thiếu một hành động của nguồn.", ['shot_id' => $shotId, 'step_id' => $row['step_id'], 'actor' => $row['actor'], 'event_ids' => $row['event_ids'], 'binding_id' => $row['binding_id'], 'path' => "/bindings/{$row['index']}"]);
            }
        }

        foreach (Moto3DRenderPolicy::apply(array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem($problem + ['shot_id' => $shotId]), $solverProblems), $mode) as $problem) {
            if (! isset($known[$same($problem)])) {
                $known[$same($problem)] = true;
                $found[] = $problem;
            }
        }

        $actions = array_column($rows, 'source_action_id', 'binding_id');
        $found = array_map(static fn (array $problem): array => Moto3DRenderPolicy::requiredContact($problem) && ! isset($problem['source_action_id']) && is_string($actions[$problem['binding_id'] ?? ''] ?? null) ? $problem + ['source_action_id' => $actions[$problem['binding_id']]] : $problem, $found);
        [$errors, $warnings] = Moto3DRenderPolicy::split(self::compressedOnce([...$found, ...$carried]));
        $all = [...$errors, ...$warnings];
        $timing = self::timing($all);
        $build['warnings'] = count($warnings);
        $build['best_effort'] = in_array('planner.best_effort', array_column($warnings, 'code'), true);
        $build['compressed'] = array_keys($timing);

        if (Moto3DRenderPolicy::contentSplit($errors)[0] !== []) {
            return self::result('blocked', null, null, self::views($rows, $all, [], false, $timing), $all, $key, [], $build);
        }

        return self::result('full', $gate['plan'], $gate['execution'], self::views($rows, $all, [], true, $timing), $all, $key, [], $build);
    }

    /**
     * @param  list<array<string, mixed>>  $problems  problems as the render policy treats them
     * @return list<array<string, mixed>>
     */
    private static function compressedOnce(array $problems): array
    {
        $out = [];
        $at = [];

        foreach ($problems as $problem) {
            $id = $problem['binding_id'] ?? null;

            if (! is_string($id) || ($problem['severity'] ?? 'error') !== 'warning' || ($problem['policy']['class'] ?? null) !== 'timing') {
                $out[] = $problem;

                continue;
            }

            $factor = $problem['policy']['speed_factor'] ?? null;
            $reason = ['was' => $problem['policy']['was'] ?? $problem['code'], 't_ms' => $problem['t_ms'] ?? null, 'speed_factor' => $factor, 'expected' => $problem['expected'] ?? null, 'actual' => $problem['actual'] ?? null, 'message' => (string) ($problem['message'] ?? '')];

            if (! isset($at[$id])) {
                $at[$id] = count($out);
                $out[] = array_replace($problem, ['code' => 'timing.compressed', 'actual' => ['speed_factor' => $factor, 'reasons' => [$reason]]]);

                continue;
            }

            $first = $out[$at[$id]];
            $before = $first['actual']['speed_factor'];
            $first['actual']['speed_factor'] = $factor === null ? $before : ($before === null ? (float) $factor : max((float) $before, (float) $factor));
            $first['actual']['reasons'][] = $reason;
            $first['policy']['speed_factor'] = $first['actual']['speed_factor'];
            $out[$at[$id]] = $first;
        }

        foreach ($at as $id => $index) {
            $factor = $out[$index]['actual']['speed_factor'];
            $out[$index]['message'] = "{$id}: hành động được diễn đủ trong đúng thời lượng bước của nguồn, nén lại".($factor === null ? '' : ' (nhanh gấp '.round((float) $factor, 2).' lần tốc độ tự nhiên)').' — không bỏ hành động, không dời thời gian bước. '.implode(' ', array_unique(array_column($out[$index]['actual']['reasons'], 'message')));
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $problems  problems as the render policy treats them
     * @return array<string, array{compressed: true, speed_factor: ?float}> by binding id, the bindings performed compressed inside their step, with the largest speed factor a timing warning of theirs measured (null when none gives numbers)
     */
    private static function timing(array $problems): array
    {
        $out = [];

        foreach ($problems as $problem) {
            $id = $problem['binding_id'] ?? null;

            if (! is_string($id) || ($problem['policy']['class'] ?? null) !== 'timing') {
                continue;
            }

            $factor = $problem['policy']['speed_factor'] ?? null;
            $before = $out[$id]['speed_factor'] ?? null;
            $out[$id] = ['compressed' => true, 'speed_factor' => $factor === null ? $before : ($before === null ? (float) $factor : max((float) $before, (float) $factor))];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $source  one shot of Video3DSourceService::forExecutions()
     * @param  array{id: string, sha256: string, manifest: array<string, mixed>}  $model
     * @param  array<string, mixed>  $context  project_id
     * @return array{ready: bool, problems: list<array<string, mixed>>, shot_id: ?string, project_id: ?string, draft?: array<string, mixed>, execution_draft?: array<string, mixed>, rows: list<array<string, mixed>>, unplaced: list<array<string, mixed>>, seated_at_start: list<string>}
     */
    public static function recognise(array $source, array $model, array $context = []): array
    {
        $shotId = is_array($source['shot'] ?? null) ? (string) ($source['shot']['id'] ?? '') : null;
        $missing = [...array_values((array) ($source['missing'] ?? [])), ...array_values((array) ($source['execution_missing'] ?? []))];

        if (($source['ready'] ?? false) !== true || ! is_array($source['shot'] ?? null) || ! is_array($source['execution_inputs'] ?? null) || ! is_array($model['manifest'] ?? null)) {
            return ['ready' => false, 'problems' => [self::problem('planner.sources_not_ready', 'Nguồn của shot chưa đủ để lập kế hoạch bằng code: '.implode(' ', $missing === [] ? ['thiếu shot, dữ liệu thực thi hoặc mô hình 3D.'] : $missing), ['shot_id' => $shotId])], 'shot_id' => $shotId, 'project_id' => null, 'rows' => [], 'unplaced' => [], 'seated_at_start' => []];
        }

        $projectId = (string) ($context['project_id'] ?? $model['manifest']['project_id'] ?? '');
        $w = self::world($source, $model, $projectId);
        $preflight = self::preflight($w);

        if ($preflight !== []) {
            $rowProblems = [];

            foreach ($w['execution_draft']['document']['bindings'] as $index => $binding) {
                try {
                    $row = self::bind($w, $binding, $index);
                    $w['rows'][] = $row;
                    $rowProblems = [...$rowProblems, ...$row['problems']];
                } catch (Throwable $e) {
                    $rowProblems[] = self::problem('planner.engine_error', "Chưa đọc được bước {$binding['step_id']} của {$binding['actor']} khi nguồn còn thiếu: ".$e->getMessage(), ['shot_id' => $shotId, 'binding_id' => (string) $binding['binding_id'], 'step_id' => (string) $binding['step_id'], 'actor' => (string) $binding['actor']]);
                }
            }

            try {
                self::filmProps($w);
                $stateProblems = self::firstFrame($w, $context)['errors'];
            } catch (Throwable) {
                $stateProblems = [];
            }

            return ['ready' => false, 'problems' => [...$preflight, ...$rowProblems, ...$stateProblems, ...self::draftSchemaProblems($w)], 'shot_id' => $shotId, 'project_id' => $projectId, 'rows' => [], 'unplaced' => array_values((array) ($w['shot']['native_unplaced'] ?? [])), 'seated_at_start' => []];
        }

        foreach ((array) ($context['continuity_in']['characters'] ?? []) as $person) {
            if (is_array($person) && is_string($person['id'] ?? null) && is_string($person['support']['seat_object'] ?? null)) {
                $w['seated_in'][$person['id']] = $person['support']['seat_object'];
            }
        }

        $w['continuity'] = is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : null;
        $w['group'] = is_array($context['group'] ?? null) ? $context['group'] : null;
        self::filmParts($w);
        self::carriedIn($w);

        foreach ($w['execution_draft']['document']['bindings'] as $index => $binding) {
            $w['rows'][] = self::bind($w, $binding, $index);
        }

        self::filmProps($w);
        $first = self::firstFrame($w, $context);
        $staged = self::carriedOut($w);
        if (Moto3DShotDraft::digitalRiderRequired($w['shot'])) {
            $displayRefs = [];
            foreach ($w['rows'] as $row) {
                foreach (['screen','target'] as $role) {
                    $ref = $row['objects'][$role] ?? null;
                    if (is_string($ref) && str_starts_with($ref,'object:') && ($w['components'][substr($ref,7)]['type'] ?? null)==='screen') $displayRefs[$ref] = true;
                }
            }
            foreach ($w['draft']['document']['environment']['instance']['components'] as &$component) {
                if ($component['type'] !== 'screen' || ! isset($displayRefs['object:'.$component['id']]) || ($component['params']['shows'] ?? null) === 'vehicle_fit_model') continue;
                $component['params']['shows'] = 'vehicle_fit_model';
                $w['components'][$component['id']] = $component;
                $w['draft']['document']['assumptions'][] = ['path'=>'environment.instance.components.'.$component['id'].'.params.shows', 'value'=>'vehicle_fit_model',
                    'basis'=>'The shot explicitly shows a model rider with feet flat. Use a neutral technical figure of 1.75 m on the model seat and grips; this screen content adds no person to the physical scene.'];
            }
            unset($component);
        }
        self::settleStand($w);
        $w['execution_draft']['document'] = self::filled($w);
        $w['execution_draft']['fixed']['values']['/schema_version'] = $w['execution_draft']['document']['schema_version'];

        return [
            'ready' => true,
            'problems' => [...$first['errors'], ...$staged, ...self::draftSchemaProblems($w), ...self::visibilityProblems($w, 'warning'), ...self::standProblems($w)],
            'first_frame' => $first['reading'],
            'shot_id' => $w['shot_id'],
            'shot' => $w['shot'],
            'timeline_at' => $w['at'],
            'project_id' => $projectId,
            'draft' => $w['draft'],
            'execution_draft' => $w['execution_draft'],
            'rows' => $w['rows'],
            'unplaced' => array_values($w['unplaced']),
            'seated_at_start' => array_values(array_unique($w['seated_at_start'])),
        ];
    }

    /**
     * @param  array<string, mixed>  $w  world()
     * @return list<array<string, mixed>> the problems, empty when the shot may be laid out
     */
    private static function preflight(array $w): array
    {
        $shot = $w['shot'];
        $shotId = (string) $w['shot_id'];
        $problems = [];

        foreach ((array) ($shot['native_shape_faults'] ?? []) as $fault) {
            $problems[] = self::problem('source.shape', "{$fault['path']}: cần {$fault['expected']}, nguồn ({$fault['format']}) cho {$fault['actual']} — {$fault['resolution']}", ['shot_id' => $shotId, 'path' => '/'.$fault['path'], 'expected' => $fault['expected'], 'actual' => $fault['actual'], 'format' => $fault['format']]);
        }

        foreach ((array) ($shot['native_unknown_actors'] ?? []) as $row) {
            $problems[] = self::problem('planner.role_missing', "{$row['source_action_id']}: nguồn không khai actor mà bộ dựng biết (".implode(', ', $row['actor_refs']).') — không coi actor chưa nhận diện là xe.', ['shot_id' => $shotId, 'source_action_id' => $row['source_action_id'], 'path' => '/'.$row['path'], 'actual' => $row['actor_refs']]);
        }

        foreach ((array) ($shot['native_unbound_camera'] ?? []) as $ref) {
            $problems[] = self::problem('planner.role_missing', "Camera nhắm {$ref} nhưng chưa giải được hình học của nó — không thay bằng tâm xe hay tâm địa điểm.", ['shot_id' => $shotId, 'semantic_ref' => (string) $ref, 'path' => '/camera']);
        }

        foreach ((array) ($shot['native_unresolved_refs'] ?? []) as $ref) {
            if (Moto3DEnvironmentCatalog::builtObject((string) $ref, $w['draft']['document']['environment']) !== null) {
                continue;
            }

            $problems[] = self::problem('planner.role_missing', "{$ref} chưa có profile hoặc converter hình học — không thay bằng part thiết kế hoặc báo dựng đầy đủ.", ['shot_id' => $shotId, 'semantic_ref' => (string) $ref, 'path' => '/in_frame']);
        }

        foreach ((array) ($shot['native_state_conflicts'] ?? []) as $conflict) {
            $problems[] = self::problem('planner.first_frame_conflict', "Hai nguồn nói khác nhau về {$conflict['key']} ở khung đầu: shot ghi ".json_encode($conflict['shot_value'], JSON_UNESCAPED_UNICODE).', scene ghi '.json_encode($conflict['scene_value'], JSON_UNESCAPED_UNICODE).' — không tự chọn một bên.', ['shot_id' => $shotId, 'semantic_ref' => explode('|', (string) $conflict['key'])[0], 'path' => '/'.$conflict['shot_path'], 'expected' => $conflict['scene_value'], 'actual' => $conflict['shot_value']]);
        }

        $contradicted = [];

        foreach ((array) ($shot['native_derived_conflicts'] ?? []) as $conflict) {
            $contradicted[$conflict['ref']] = true;
            $elsewhere = match ($conflict['kind']) {
                'previous_detached' => "cuối shot {$conflict['from_shot']} nguồn ghi {$conflict['ref']} đã tháo (".json_encode($conflict['value'], JSON_UNESCAPED_UNICODE).')',
                'previous_placement' => "cuối shot {$conflict['from_shot']} nguồn đặt {$conflict['ref']} ở chỗ khác (".json_encode($conflict['value'], JSON_UNESCAPED_UNICODE).')',
                default => "shot {$conflict['from_shot']} sau đó mới lắp {$conflict['ref']} bằng {$conflict['value']['action']}",
            };
            $problems[] = self::problem('planner.first_frame_conflict', "Khung đầu không ghi {$conflict['ref']}; cuối shot nguồn ghi xe hoàn thiện ({$conflict['moment']}) và không động tác nào của shot đổi {$conflict['ref']}, nên chỉ suy được là ".($conflict['derived'] === 'installed' ? 'đã lắp trên xe' : "đi cùng {$conflict['carried_by']}")." từ khung đầu — nhưng {$elsewhere}. Hai nguồn mâu thuẫn: giữ trạng thái chưa xác định, không tự chọn một bên; cần nguồn ghi trạng thái khung đầu của {$conflict['ref']}.", ['shot_id' => $shotId, 'semantic_ref' => (string) $conflict['ref'], 'path' => '/'.$conflict['path'], 'expected' => ['derived' => $conflict['derived'], 'from' => $conflict['derived_from']], 'actual' => ['kind' => $conflict['kind'], 'shot_id' => $conflict['from_shot']] + (array) $conflict['value']]);
        }

        foreach ((array) ($shot['native_unplaced'] ?? []) as $ref) {
            if (isset($contradicted[$ref])) {
                continue;
            }

            $problems[] = self::problem('planner.sources_not_ready', "Khung đầu chưa xác định được trạng thái của {$ref} từ placements/connections/states của nguồn hay trạng thái nguồn đã xác lập trước đó — không suy ra đã lắp từ danh mục thiết kế.", ['shot_id' => $shotId, 'semantic_ref' => (string) $ref, 'path' => '/states/before']);
        }

        foreach (self::visibilityProblems($w, 'error') as $problem) {
            $problems[] = $problem;
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $w  world()
     * @param  string  $severity  error or warning
     * @return list<array<string, mixed>> what reading the requirements of visibility of a film shot found at that severity (Moto3DFilmShotSource::visibility()): a window the source gives wrong and a mandatory requirement the set builds nothing for block before any layout; a read window shorter than the policy, a place named as a thing to see and an optional requirement with nothing built are kept as warnings
     */
    private static function visibilityProblems(array $w, string $severity): array
    {
        return array_values(array_map(
            static fn (array $problem): array => Moto3DExecutionCheck::problem($problem),
            array_filter((array) ($w['shot']['native_visibility']['problems'] ?? []), static fn (mixed $problem): bool => is_array($problem) && ($problem['severity'] ?? 'error') === $severity),
        ));
    }

    /**
     * @param  array<string, mixed>  $w  world() once its bindings are read; on return stand holds the side stand of the model, how its joint at rest draws it (down when the part reaches within STAND_GROUND_MM of the ground, else up), the position each edge of the shot needs (the one the source gives up or down, else up while the vehicle moves, else none) and the one it shows, and the plan draft turns the joint to the position the shot opens in when the model draws another and an end of its range reaches it. A shot that deploys the stand opens with it up and leaves the joint to that action
     */
    private static function settleStand(array &$w): void
    {
        $stand = array_values(array_filter($w['model_parts'], static fn (array $part): bool => ($part['kind'] ?? null) === Moto3DModelDraft::STAND_KIND && is_numeric($part['extent_mm']['z_min'] ?? null)))[0] ?? null;

        if ($stand === null || $w['presentation'] !== 'physical') {
            return;
        }

        $drawn = (float) $stand['extent_mm']['z_min'] <= self::STAND_GROUND_MM ? 'down' : 'up';
        $deploys = array_filter($w['execution_draft']['document']['bindings'], static fn (array $binding): bool => ($binding['behavior_id'] ?? null) === 'deploy_sidestand') !== [];
        $needs = [];

        foreach (['first' => 'operating_start', 'last' => 'operating_end'] as $frame => $edge) {
            $state = $w['shot'][$edge]['side_stand'] ?? null;
            $needs[$frame] = match (true) {
                in_array($state['value'] ?? null, ['up', 'down'], true) => ['value' => $state['value'], 'basis' => (string) ($state['basis'] ?? '')],
                ($w['shot'][$edge]['vehicle_motion'] ?? null) === 'moving' => ['value' => 'up', 'basis' => 'vehicle_motion=moving'],
                default => null,
            };
        }

        $need = $deploys ? ['value' => 'up', 'basis' => 'deploy_sidestand'] : $needs['first'] ?? $needs['last'];
        $joint = self::joint($w, (string) $stand['part_id'], 'kickstand');
        $turned = $need === null || $need['value'] === $drawn || $joint === null ? null : self::standAngle($stand, $joint, $need['value']);
        $opens = $turned === null ? $drawn : $need['value'];
        $w['stand'] = ['part' => $stand, 'joint' => $joint, 'drawn' => $drawn, 'needs' => $needs, 'shown' => ['first' => $opens, 'last' => $deploys ? 'down' : $opens]];

        if ($turned === null || $deploys) {
            return;
        }

        $target = "joint:{$stand['part_id']}.{$joint['id']}";
        $w['draft']['document']['tracks'][] = ['target' => $target, 'property' => 'value', 'interpolation' => 'linear', 'keys' => [['t_ms' => 0, 'value' => $turned]]];
        $w['draft']['document']['assumptions'][] = ['path' => "tracks.{$target}.value", 'value' => $turned,
            'basis' => "The shot needs the side stand {$need['value']} (basis {$need['basis']}) and the model draws it {$drawn} with its joint at 0: the joint {$joint['id']} of {$stand['part_id']} is held at {$turned} {$joint['unit']}, the end of its range that shows it {$need['value']}."];
    }

    /**
     * @param  array<string, mixed>  $stand  the side stand of the model
     * @param  array<string, mixed>  $joint  its joint of the role kickstand
     * @param  string  $position  up or down
     * @return ?float the end of the range of the joint that shows the stand in that position: up when the leg falls from its pivot by no more than STAND_LEVEL_SHARE of its length, else down; null when neither end does
     */
    private static function standAngle(array $stand, array $joint, string $position): ?float
    {
        foreach ([$joint['min'] ?? null, $joint['max'] ?? null] as $end) {
            if (! is_numeric($end) || (float) $end === 0.0) {
                continue;
            }

            $leg = Moto3DProceduralModelBuilder::standLeg($stand, $joint, (float) $end);

            if ($leg !== null && (-$leg[1] <= self::STAND_LEVEL_SHARE * sqrt($leg[0] ** 2 + $leg[1] ** 2 + $leg[2] ** 2) ? 'up' : 'down') === $position) {
                return (float) $end;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $w  world() once settleStand() read the side stand
     * @return list<array<string, mixed>> each edge of the shot that needs the side stand in another position than the one it shows: an error when the source gives that position, a warning when a staging assumption or the moving vehicle does; a position nothing gives is not compared
     */
    private static function standProblems(array $w): array
    {
        $words = ['up' => 'gập lên', 'down' => 'chống xuống đất'];
        $problems = [];

        foreach (isset($w['stand']) ? ['first' => 'khung đầu', 'last' => 'khung cuối'] : [] as $frame => $where) {
            ['part' => $stand, 'joint' => $joint, 'drawn' => $drawn] = $w['stand'];
            $need = $w['stand']['needs'][$frame];
            $shown = $w['stand']['shown'][$frame];

            if ($need === null || $need['value'] === $shown) {
                continue;
            }

            $range = $joint === null ? 'part không có khớp chân chống' : "khớp {$joint['id']} quay {$joint['min']}–{$joint['max']} độ";
            $given = $need['basis'] === 'vehicle_motion=moving' ? "Xe đang chạy ở {$where} nên chống nghiêng phải {$words[$need['value']]}" : "Nguồn ghi chống nghiêng {$words[$need['value']]} ở {$where} (basis {$need['basis']})";
            $why = self::standReached($w['stand'], $need['value'])
                ? 'không động tác nào của shot đưa nó về tư thế đó'
                : "không góc nào của khớp cho thấy nó {$words[$need['value']]}; cần một revision mô hình 3D có tư thế đó";
            $problems[] = self::problem('state.operating_mismatch', "{$given} nhưng mô hình 3D đã duyệt dựng {$stand['part_id']} {$words[$drawn]} khi khớp ở 0 độ (điểm thấp nhất cách đất {$stand['extent_mm']['z_min']} mm; {$range}), nên {$where} cho thấy nó {$words[$shown]} — {$why}.", [
                'severity' => $need['basis'] === 'source' ? 'error' : 'warning', 'shot_id' => (string) $w['shot_id'], 'semantic_ref' => 'part:'.$stand['part_id'], 'path' => "/states/frames/{$frame}/states/vehicle|side_stand",
                'expected' => ['side_stand' => $need['value'], 'basis' => $need['basis']], 'actual' => ['side_stand' => $shown, 'z_min_mm' => $stand['extent_mm']['z_min']],
            ]);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $stand  what settleStand() read
     * @return bool whether the model can show the side stand in that position: with its joint at rest or at an end of its range
     */
    private static function standReached(array $stand, string $position): bool
    {
        return $stand['drawn'] === $position || ($stand['joint'] !== null && self::standAngle($stand['part'], $stand['joint'], $position) !== null);
    }

    /**
     * @param  array<string, mixed>  $w  world() once its drafts are filled
     * @return list<array<string, mixed>> the violations of the plan draft against its released schema, found where the draft is made, before the solver tries any layout
     */
    private static function draftSchemaProblems(array $w): array
    {
        $document = (array) $w['draft']['document'];

        return array_values(array_map(static fn (array $problem): array => self::problem('schema.invalid', 'bản nháp kế hoạch: '.$problem['message'], ['shot_id' => (string) $w['shot_id'], 'path' => $problem['path']]), Moto3DStructure::schemaProblems($document, Moto3DShotDraft::schemaFile($document), Moto3DShotDraft::SCHEMA_ID)));
    }

    /**
     * @param  array<string, mixed>  $context  continuity_in
     * @return array{errors: list<array<string, mixed>>, reading: array{rules_sha256: string, held: list<array<string, mixed>>, undetermined: list<array<string, mixed>>, warnings: list<array<string, mixed>>}} what the first frame of the shot puts in a hand: what its first_frame text says (Moto3DFirstFrameState::extract()) and every part the source of a film shot holds at its first frame by the start condition of the action that fits it (held_parts status first_frame_held, Moto3DFilmShotAdapter::firstFrameParts()), each put in that hand at 0 ms
     */
    private static function firstFrame(array &$w, array $context): array
    {
        $continuity = is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : null;
        $found = Moto3DFirstFrameState::extract($w['shot'], [
            'pointer' => self::shotPointer($w),
            'people' => array_values(array_map('strval', (array) ($w['draft']['context']['characters'] ?? []))),
            'parts' => array_values(array_map(static fn (array $part): array => ['id' => (string) $part['id'], 'name' => (string) ($part['name'] ?? '')], $w['design_parts'])),
            'props' => array_values(array_unique(array_map(static fn (array $resource): string => (string) $resource['prop_id'], $w['resources']))),
            'set_objects' => array_values(array_map(static fn (array $object): array => ['id' => $object['id'], 'name' => $object['name']], $w['objects'])),
            'continuity_in' => $continuity,
        ]);
        $held = $found['held'];
        $errors = [];
        $warnings = [];

        foreach ((array) ($w['shot']['held_parts'] ?? []) as $partId => $row) {
            if (! is_array($row) || ($row['status'] ?? null) !== 'first_frame_held' || ! is_string($row['actor'] ?? null) || in_array('part:'.$partId, array_column($held, 'object'), true)) {
                continue;
            }

            $held[] = ['actor' => $row['actor'], 'object' => 'part:'.$partId, 'hand' => $row['hand'] ?? null, 'evidence' => ['pointer' => (string) ($row['source']['pointer'] ?? self::shotPointer($w)), 'span' => (string) ($row['source']['span'] ?? '')]];
        }

        foreach ($found['problems'] as $problem) {
            if ($problem['code'] === Moto3DFirstFrameState::CONTINUITY_CONFLICT && ($continuity['basis'] ?? null) !== 'source' && is_string($problem['actual']['object'] ?? null)) {
                $warnings[] = ['severity' => 'warning'] + $problem;
                $held[] = ['actor' => (string) $problem['actual']['actor'], 'object' => (string) $problem['actual']['object'], 'hand' => $problem['actual']['hand'] ?? null, 'evidence' => ['pointer' => self::shotPointer($w).'/first_frame', 'span' => (string) $problem['actual']['span'], 'form' => 'source_over_fill']];

                continue;
            }

            $errors[] = Moto3DExecutionCheck::problem(['severity' => 'error'] + $problem);
        }

        $applied = [];

        foreach ($errors === [] ? $held : [] as $row) {
            $actor = (string) $row['actor'];
            $ref = (string) $row['object'];
            $evidence = ['source' => 'shot', 'pointer' => (string) $row['evidence']['pointer'], 'value' => (string) $row['evidence']['span']];
            $side = in_array($row['hand'] ?? null, ['l', 'r'], true) ? (string) $row['hand'] : (self::namedHands($w)[$ref]['hand'] ?? null);

            if ($side !== null) {
                $w['hands'][$actor][$side] = $ref;
                $parent = "hand:{$actor}.{$side}";
            } else {
                $parent = self::holderOf($w, $actor, $ref) ?? self::freeHand($w, $actor, $ref);
            }

            if ($parent === null) {
                $errors[] = self::problem(Moto3DFirstFrameState::CONFLICT, "Khung đầu của {$w['shot_id']}: \"{$evidence['value']}\" cho {$actor} cầm {$ref}, nhưng cả hai tay của {$actor} đã cầm vật khác ở khung đầu.", ['shot_id' => $w['shot_id'], 'actor' => $actor, 'path' => $evidence['pointer'], 't_ms' => 0, 'frame' => 0, 'actual' => ['object' => $ref]]);

                continue;
            }

            $both = self::heldByBothHands($w, $actor, $ref);
            $other = substr($parent, -1) === 'l' ? 'r' : 'l';

            if ($both && isset($w['hands'][$actor][$other]) && $w['hands'][$actor][$other] !== $ref) {
                $errors[] = self::problem(Moto3DFirstFrameState::CONFLICT, "Khung đầu của {$w['shot_id']}: nguồn ghi {$actor} giữ {$ref} bằng hai tay, nhưng tay ".($other === 'l' ? 'trái' : 'phải')." của {$actor} đã cầm {$w['hands'][$actor][$other]} ở khung đầu.", ['shot_id' => $w['shot_id'], 'actor' => $actor, 'path' => $evidence['pointer'], 't_ms' => 0, 'frame' => 0, 'actual' => ['object' => $ref, 'held' => $w['hands'][$actor][$other]]]);

                continue;
            }

            if ($both) {
                $w['hands'][$actor][$other] = $ref;
            }

            if (str_starts_with($ref, 'part:')) {
                $partId = substr($ref, 5);
                $part = $w['model_parts'][$partId] ?? null;

                foreach ($w['draft']['document']['initial_state']['parts'] as $index => $state) {
                    if ($state['part_id'] !== $partId || ! is_array($part) || ! is_array($part['extent_mm'] ?? null)) {
                        continue;
                    }

                    $centre = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $w['anchor'])['center'];
                    $origin = array_map('floatval', (array) ($part['transform']['position'] ?? [0, 0, 0]));
                    $w['draft']['document']['initial_state']['parts'][$index] = ['part_id' => $partId, 'parent' => $parent, 'position' => array_map([self::class, 'r6'], [$origin[0] - $centre[0], $origin[1] - $centre[1], $origin[2] - $centre[2]]), 'rotation_deg' => [0.0, 0.0, 0.0]] + $state;
                    $w['draft']['document']['assumptions'][] = ['path' => "initial_state.parts.{$partId}", 'value' => $parent, 'basis' => "first_frame ({$evidence['pointer']}) ghi \"{$evidence['value']}\": {$actor} cầm {$partId} ở 0 ms".($side === null ? '; nguồn không nói tay, chọn tay còn trống đầu tiên theo bộ luật' : '').($both ? '; action nguồn ghi hai tay cùng giữ: hai điểm cầm và hướng của phần do bộ biên dịch giải từ thế đứng lắp, ghi ở ràng buộc two_hand_hold.' : '; tâm của phần ở cổ tay.')];
                    $applied[] = $row + ['parent' => $parent];
                }
            } elseif (isset($w['resources'][$ref])) {
                $w['resources'][$ref]['parent_at_start'] = $parent;
                $w['resources'][$ref]['evidence'] = array_values(array_map('unserialize', array_unique(array_map('serialize', [...(array) ($w['resources'][$ref]['evidence'] ?? []), $evidence]))));
                $applied[] = $row + ['parent' => $parent];
            }
        }

        return ['errors' => $errors, 'reading' => ['rules_sha256' => (string) $found['rules_sha256'], 'held' => $applied, 'undetermined' => $found['undetermined'], 'warnings' => $warnings]];
    }

    private static function heldByBothHands(array $w, string $actor, string $ref): bool
    {
        foreach ((array) ($w['rows'] ?? []) as $row) {
            $held = Moto3DBehaviorCatalog::held((array) self::pinnedBehavior($w, (string) $row['behavior_id']));
            $carried = array_map(static fn (string $role): mixed => $row['objects'][$role] ?? null, $held === null ? [] : $held['roles']);

            if ($row['actor'] === $actor && in_array($ref, $carried, true)) {
                return $row['problems'] === [] && ($row['parameters']['hands'] ?? null) === 'two';
            }
        }

        return false;
    }

    /** @return ?string the hand of the actor that already holds a reference at the start (an earlier role or gear gave it), null when none */
    private static function holderOf(array $w, string $actor, string $ref): ?string
    {
        foreach ((array) ($w['hands'][$actor] ?? []) as $hand => $held) {
            if ($held === $ref) {
                return "hand:{$actor}.{$hand}";
            }
        }

        $parent = (string) ($w['resources'][$ref]['parent_at_start'] ?? '');

        return str_starts_with($parent, "hand:{$actor}.") ? $parent : null;
    }

    /**
     * @return string sha256: and the hash of planningInputs(): what a plan is made from
     */
    public static function planningKey(array $source, array $model, array $context, string $solverVersion): string
    {
        return CanonicalJson::hash(self::planningInputs($source, $model, $context, $solverVersion));
    }

    /**
     * @return array{php: array<string, string>, renderer_sha256: string} the actual producers and checks, even when a
     * version label was not bumped. The model's immutable geometry remains pinned by model_sha256 separately.
     */
    public static function executionCodePins(): array
    {
        if (self::$executionCode === null) {
            $php = [];

            foreach ([self::class, Moto3DShotLayoutSolver::class, Moto3DBehaviorCompiler::class, Moto3DCameraCompiler::class,
            Moto3DCameraBindings::class, Moto3DCameraCheck::class, Moto3DExecutionDraft::class, Moto3DExecutionCheck::class,
            Moto3DShotDraft::class, Moto3DShotPlanCheck::class, Moto3DRuntimeCheck::class, Moto3DFilmSet::class,
            Moto3DFirstFrameState::class, Moto3DCoordinates::class, Moto3DCharacterBody::class, Moto3DInteractionPoints::class,
            Moto3DPropCatalog::class, Moto3DEnvironmentCatalog::class, Moto3DTolerances::class, Moto3DRenderPolicy::class,
                \App\Services\Video\Video3DShotService::class, Video3DTaskSupport::class] as $class) {
                $php[$class] = 'sha256:'.hash_file('sha256', (new \ReflectionClass($class))->getFileName());
            }

            ksort($php);
            self::$executionCode = $php;
        }

        return ['php' => self::$executionCode, 'renderer_sha256' => Video3DRenderService::rendererVersion()['sha256']];
    }

    /**
     * @param  array<string, mixed>  $source  Video3DSourceService::forExecution() of the shot
     * @param  array<string, mixed>  $model  the 3D model in use
     * @param  array<string, mixed>  $context  continuity_in and policy of plan()
     * @return array<string, mixed>
     */
    public static function planningInputs(array $source, array $model, array $context, string $solverVersion): array
    {
        $continuity = $context['continuity_in'] ?? null;
        $inherited = is_array($source['shot']['inherited_state'] ?? null) ? $source['shot']['inherited_state'] : null;
        $filmSet = is_array($source['shot']['film_set'] ?? null) ? $source['shot']['film_set'] : null;

        return [
            'version' => self::VERSION,
            'execution_code_sha256' => CanonicalJson::hash(self::executionCodePins()),
            'source_fingerprint' => $source['source_fingerprint'] ?? null,
            'continuity_in' => $continuity === null ? null : CanonicalJson::hash($continuity),
            ...(is_array($context['group'] ?? null) ? ['group' => CanonicalJson::hash($context['group'])] : []),
            ...($inherited === null ? [] : ['inherited_state' => CanonicalJson::hash($inherited)]),
            'model_sha256' => 'sha256:'.preg_replace('/^sha256:/', '', (string) ($model['sha256'] ?? '')),
            'catalogs' => [
                'behaviors' => Moto3DBehaviorCatalog::sha256($filmSet === null ? null : Moto3DBehaviorCatalog::filmSha256()),
                'props' => Moto3DPropCatalog::sha256($filmSet === null ? null : Moto3DPropCatalog::filmSha256()),
                'tolerances' => Moto3DTolerances::sha256($filmSet === null ? null : Moto3DTolerances::filmSha256()),
                'environment' => $source['layout']['manifest']['catalog_sha256'] ?? Moto3DEnvironmentCatalog::releaseFor(is_array($source['location'] ?? null) ? $source['location'] : null)['sha256'],
                ...(is_array($source['execution_inputs']['pins']['camera_catalog'] ?? null) ? ['camera' => $source['execution_inputs']['pins']['camera_catalog']] : []),
            ],
            ...($filmSet === null ? [] : ['film_set' => $filmSet['pin'] ?? null]),
            'rules' => Moto3DPlanningRules::sha256(),
            'policy' => Moto3DRenderPolicy::pin(Moto3DRenderPolicy::mode($context['policy'] ?? null)),
            'first_frame_rules' => Moto3DFirstFrameState::sha256(),
            'solver' => $solverVersion,
            'compiler' => Moto3DBehaviorCompiler::VERSION,
            'camera' => ['compiler' => Moto3DCameraCompiler::VERSION, 'bindings' => Moto3DCameraBindings::VERSION],
            'checker' => Moto3DExecutionCheck::VERSION,
            'runtime_check' => Moto3DRuntimeCheck::VERSION,
            'categories' => Moto3DExecutionCheck::CATEGORY_VERSION,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan  a compiled plan
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model the plan pins
     * @return array<string, mixed> the plan with its final_state
     */
    public static function finalState(array $plan, array $manifest): array
    {
        $parts = array_column(array_filter((array) ($manifest['parts'] ?? []), static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? false) === true), null, 'part_id');
        $duration = (float) $plan['output']['duration_ms'];
        $shown = Moto3DShotPlanCheck::discreteAt($plan, $duration, $parts);
        $plan['final_state']['parts'] = [];

        foreach ((array) $plan['initial_state']['parts'] as $row) {
            $now = $shown[$row['part_id']];
            $end = ['part_id' => $row['part_id'], 'parent' => $now['parent'], 'variant' => $now['variant'], 'visible' => $now['visible']];

            if ($now['parent'] === $row['parent'] && isset($row['position'])) {
                $end += ['position' => $row['position']] + (isset($row['rotation_deg']) ? ['rotation_deg' => $row['rotation_deg']] : []);
            }

            $plan['final_state']['parts'][] = $end;
        }

        $tracks = [];

        foreach ((array) $plan['tracks'] as $track) {
            $tracks[$track['target'].'|'.$track['property']] = $track;
        }

        $plan['final_state']['characters'] = [];

        foreach ((array) $plan['initial_state']['characters'] as $person) {
            $own = array_values(array_filter((array) $plan['actions'], static fn (array $action): bool => $action['actor'] === $person['id']));
            usort($own, static fn (array $a, array $b): int => $a['start_ms'] <=> $b['start_ms']);
            $seated = $person['pose'] === 'sit_vehicle';
            $held = null;

            foreach ($own as $action) {
                if (in_array($action['kind'], ['mount', 'dismount'], true)) {
                    $seated = $action['kind'] === 'mount';
                }

                if (isset(Moto3DBehaviorCompiler::KIND_POSE[$action['kind']]) && $action['start_ms'] <= $duration && $action['end_ms'] >= $duration) {
                    $held = Moto3DBehaviorCompiler::KIND_POSE[$action['kind']];
                }
            }

            $pose = match (true) {
                $seated => 'sit_vehicle',
                $held === 'crouch', $held === null && $person['pose'] === 'crouch' => 'crouch',
                default => 'stand',
            };
            $position = $tracks["character:{$person['id']}|position"] ?? null;
            $heading = $tracks["character:{$person['id']}|heading_deg"] ?? null;
            $carried = $person['pose'] === 'sit_vehicle' && $position === null && $heading === null && (isset($tracks['vehicle|position']) || isset($tracks['vehicle|heading_deg']))
                && array_filter($own, static fn (array $action): bool => in_array($action['kind'], ['mount', 'dismount'], true)) === [];

            if ($carried) {
                $from = ['position' => (array) $plan['vehicle']['position'], 'heading_deg' => (float) $plan['vehicle']['heading_deg']];
                $to = [
                    'position' => (array) (isset($tracks['vehicle|position']) ? end($tracks['vehicle|position']['keys'])['value'] : $from['position']),
                    'heading_deg' => (float) (isset($tracks['vehicle|heading_deg']) ? end($tracks['vehicle|heading_deg']['keys'])['value'] : $from['heading_deg']),
                ];
                $ride = Moto3DCoordinates::carried((array) $person['position'], $from, $to);
                $plan['final_state']['characters'][] = [
                    'id' => $person['id'],
                    'position' => array_map(static fn (float $value): float => round($value, 6) + 0.0, $ride['position']),
                    'heading_deg' => round(Moto3DCoordinates::normalizeDeg((float) $person['heading_deg'] + $ride['turn_deg']), 4),
                    'pose' => $pose,
                ];

                continue;
            }

            $plan['final_state']['characters'][] = ['id' => $person['id'], 'position' => $position === null ? $person['position'] : end($position['keys'])['value'], 'heading_deg' => $heading === null ? $person['heading_deg'] : end($heading['keys'])['value'], 'pose' => $pose];
        }

        return $plan;
    }

    /**
     * @return array<string, mixed> what the recognition of a shot reads and fills: the drafts, the shot and its place in the timeline, the scene, the set objects, the parts, the connections, the points, the operating state, the seat each person the shot before left seated sits on (seated_in, filled from continuity_in), the end state of the shot before (continuity, continuity_in), what the shot opens with that no binding of it makes (carried: worn, held, surfaces) and what the bindings so far hold (rows, resources, hands)
     */
    private static function world(array $source, array $model, string $projectId): array
    {
        $shot = Moto3DFilmShotAdapter::shot((array) $source['shot'], $model);
        $inputs = (array) $source['execution_inputs'];
        $timeline = array_values(array_filter((array) ($inputs['timeline'] ?? $inputs['timeline_index'] ?? []), 'is_array'));
        $at = array_search((string) $shot['id'], array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $timeline), true);
        $location = is_array($source['location'] ?? null) ? $source['location'] : null;
        $draft = Moto3DShotDraft::build($projectId, $shot, $location, $model, (array) ($source['sources'] ?? []), Moto3DCharacterBody::castForShot($source, Video3DRenderService::ASSET_SET), $source['layout'] ?? null);
        $executionDraft = Moto3DExecutionDraft::build($shot, $draft, $model, $inputs);
        $objects = [];

        foreach (array_values((array) ($location['set_design']['objects'] ?? [])) as $index => $object) {
            if (is_array($object) && is_string($object['id'] ?? null) && ($object['present'] ?? true) !== false) {
                $objects[$object['id']] = ['id' => $object['id'], 'index' => $index, 'kind' => (string) ($object['kind'] ?? ''), 'support_kind' => is_string($object['support_kind'] ?? null) ? $object['support_kind'] : null, 'condition' => is_string($object['condition'] ?? null) ? $object['condition'] : null, 'name' => (string) ($object['name'] ?? ''), 'tokens' => Moto3DPlanningRules::tokens((string) ($object['name'] ?? ''))];
            }
        }

        $design = (array) ($inputs['design'] ?? $inputs['resources'] ?? []);
        $kinds = [];

        foreach ((array) ($model['manifest']['parts'] ?? []) as $part) {
            if (is_array($part) && ($part['present'] ?? false) === true) {
                $kinds[(string) $part['part_id']] = (string) ($part['kind'] ?? '');
            }
        }

        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (is_array($part) && isset($kinds[(string) ($part['id'] ?? '')]) && is_string($part['kind'] ?? null)) {
                $kinds[$part['id']] = $part['kind'];
            }
        }

        $seated = [];
        $starts = array_values(array_filter((array) ($shot['operating_start']['support_refs'] ?? []), 'is_string'));
        $ends = array_values(array_filter((array) ($shot['operating_end']['support_refs'] ?? []), 'is_string'));

        foreach ((array) ($draft['context']['characters'] ?? []) as $person) {
            if (in_array($person, $starts, true) || (($shot['operating_start']['vehicle_motion'] ?? null) === 'moving' && self::actsIn($shot, (string) $person))) {
                $seated[] = (string) $person;
            }
        }

        return [
            'project_id' => $projectId,
            'shot' => $shot,
            'shot_id' => (string) $shot['id'],
            'at' => $at === false ? null : (int) $at,
            'timeline' => $timeline,
            'scene' => is_array($source['scene'] ?? null) ? $source['scene'] : [],
            'location' => $location,
            'draft' => $draft,
            'execution_draft' => $executionDraft,
            'objects' => $objects,
            'components' => array_column(array_values(array_filter((array) ($draft['document']['environment']['instance']['components'] ?? []), 'is_array')), null, 'id'),
            'anchor' => (float) ($model['manifest']['coordinate']['x_anchor_mm'] ?? 0),
            'model_coordinate' => (array) ($model['manifest']['coordinate'] ?? []),
            'kinds' => $kinds,
            'model_parts' => array_column(array_values(array_filter((array) ($model['manifest']['parts'] ?? []), static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? false) === true)), null, 'part_id'),
            'design_parts' => array_column(array_values(array_filter((array) ($design['parts'] ?? []), 'is_array')), null, 'id'),
            'connections' => array_values(array_filter((array) ($design['connections'] ?? []), 'is_array')),
            'points' => array_column(array_values(array_filter((array) ($executionDraft['points'] ?? []), 'is_array')), null, 'id'),
            'presentation' => (string) ($draft['document']['vehicle']['presentation'] ?? ''),
            'starts' => $starts,
            'ends' => $ends,
            'seated_at_start' => $seated,
            'seated_in' => [],
            'continuity' => null,
            'group' => null,
            'carried' => ['worn' => [], 'held' => [], 'surfaces' => []],
            'rows' => [],
            'resources' => [],
            'hands' => [],
            'unplaced' => [],
            'film_set' => array_column(array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array')), null, 'semantic_ref'),
            'placements' => array_filter((array) ($shot['native_source']['states']['frames']['first']['placements'] ?? $shot['native_source']['states']['before']['placements'] ?? []), 'is_array'),
        ];
    }

    /**
     * @return ?string the runtime reference, null when the registry has none or the set does not build it
     */
    private static function filmRef(array &$w, string $ref): ?string
    {
        $record = $w['film_set'][$ref] ?? null;

        if (! is_array($record) || ! is_string($record['runtime_ref'] ?? null)) {
            return null;
        }

        if ($record['kind'] === 'object') {
            return isset($w['components'][substr($record['runtime_ref'], 7)]) ? $record['runtime_ref'] : null;
        }

        if ($record['kind'] !== 'prop' || ! is_string($record['prop_id'] ?? null)) {
            return null;
        }

        $id = $record['runtime_ref'];

        if (isset($w['resources'][$id])) {
            return $id;
        }

        $placement = $w['placements'][$ref] ?? null;
        $relation = is_array($placement) ? (string) ($placement['relation'] ?? '') : '';
        $anchor = is_array($placement) ? (string) ($placement['anchor_ref'] ?? '') : '';
        $resource = ['id' => $id, 'prop_id' => $record['prop_id'], 'parent_at_start' => 'world', 'scale' => (float) ($record['scale'] ?? 1.0)];
        $basis = 'Nguồn không ghi chỗ đặt đạo cụ này ở khung đầu; chỗ ban đầu do bộ giải bố cục đặt.';

        $firstFrame = ['source' => 'first_frame', 'shot_id' => (string) $w['shot_id'], 'binding_id' => null, 'item_id' => $ref, 'at_ms' => 0, 'pointer' => self::shotPointer($w).'/states/frames/first/placements/'.$ref];

        if (preg_match('/^character:(CH[0-9]{2})$/', $anchor, $match) === 1 && $relation === 'worn_by') {
            $side = (string) (Moto3DPropCatalog::prop($record['prop_id'])['params']['side'] ?? '');
            $resource['parent_at_start'] = in_array($side, ['left', 'right'], true) ? "hand:{$match[1]}.".($side === 'left' ? 'l' : 'r') : 'world';
            $basis = "Khung đầu của shot ghi {$ref} đeo trên người {$match[1]}; găng ở tay ".($side === 'left' ? 'trái' : 'phải').' theo profile của nó.';

            if (in_array($side, ['left', 'right'], true)) {
                $slot = $side === 'left' ? 'hand_l' : 'hand_r';
                $before = self::carriedBefore($w, 'worn', $match[1], $id, static fn (array $row): bool => $row['slot'] === $slot);
                $w['carried']['worn'][] = ['character' => $match[1], 'slot' => $slot, 'item' => $id, 'from' => $before['from'] ?? $firstFrame];
                $basis .= ' Đeo trên '.$slot.' từ 0 ms (initial_state.carried.worn)'.($before === null ? '.' : ', như cuối shot '.$before['from']['shot_id'].'.');
            }
        } elseif (preg_match('/^character:(CH[0-9]{2})$/', $anchor, $match) === 1 && $relation === 'held_by') {
            $kept = self::holderOf($w, $match[1], $id);
            $named = self::namedHands($w)[$id] ?? null;
            $free = $named !== null && (! isset($w['hands'][$match[1]][$named['hand']]) || $w['hands'][$match[1]][$named['hand']] === $id);

            if ($kept === null && $free) {
                $w['hands'][$match[1]][$named['hand']] = $id;
                $kept = "hand:{$match[1]}.{$named['hand']}";
            }

            $resource['parent_at_start'] = $kept ?? self::freeHand($w, $match[1], $id) ?? 'world';
            $hand = str_starts_with($resource['parent_at_start'], 'hand:') ? substr($resource['parent_at_start'], -1) : null;
            $before = $hand === null ? null : self::carriedBefore($w, 'held', $match[1], $id, static fn (array $row): bool => $row['hand'] === $hand);
            $basis = "Khung đầu của shot ghi {$match[1]} cầm {$ref}; ".match (true) {
                $before !== null => 'giữ tay '.($hand === 'l' ? 'trái' : 'phải').' như cuối shot '.$before['from']['shot_id'].' (continuity_in).',
                $named !== null && $hand === $named['hand'] => 'tay '.($hand === 'l' ? 'trái' : 'phải').' là tay hành động '.$named['action_id'].' của nguồn ghi cho dụng cụ này ('.$named['pointer'].').',
                default => 'tay là tay rảnh đầu tiên theo luật phân tay của planner.',
            };

            if ($hand !== null) {
                $w['carried']['held'][] = ['character' => $match[1], 'hand' => $hand, 'item' => $id, 'from' => $before['from'] ?? $firstFrame];
            }
        } elseif (str_starts_with($anchor, 'object:') && in_array($relation, (array) (Moto3DFilmSet::rules()['workpiece']['relations'] ?? ['in', 'on']), true)) {
            $support = $w['film_set'][$anchor] ?? null;
            $componentId = is_array($support) && is_string($support['runtime_ref'] ?? null) ? substr($support['runtime_ref'], 7) : null;
            $component = $componentId === null ? null : ($w['components'][$componentId] ?? null);
            $point = is_array($component) ? self::supportPoint($component, (string) ($support['profile']['support_anchor'] ?? '')) : null;

            if ($point !== null) {
                $resource['parent_at_start'] = 'object:'.$componentId;
                $resource['position'] = $point;
                $resource['rotation_deg'] = [0, 0, 0];
                $basis = "Khung đầu của shot đặt {$ref} {$relation} {$anchor}; chỗ đặt là điểm đỡ của {$anchor} theo profile của nó.";
                $edge = self::onEdge((string) $record['prop_id'], (string) ($placement['pose'] ?? ''), $resource['scale']);

                if ($edge !== null) {
                    $resource['position'][1] = round($point[1] + $edge['lift_m'], 6);
                    $resource['rotation_deg'] = $edge['rotation_deg'];
                    $basis .= " Nguồn ghi nó dựng đứng ({$placement['pose']}): tấm đứng trên cạnh dài, mặt làm việc quay ra phía trước của {$anchor}.";
                }
            }
        }

        $kept = self::placedBefore($w, $id, $resource['parent_at_start']);
        $evidence = [['source' => 'shot', 'pointer' => self::shotPointer($w).'/states/frames/first/placements/'.$ref, 'value' => $relation === '' ? $ref : "{$relation} {$anchor}"]];

        if ($kept !== null) {
            $resource['position'] = $kept['position'];
            $resource['rotation_deg'] = $kept['rotation_deg'];
            $evidence[] = ['source' => 'shot', 'pointer' => (string) $kept['from']['pointer'], 'value' => $kept['item']];
            $basis .= " Shot {$kept['from']['shot_id']} để {$ref} ở đó tại [".implode(', ', $kept['position']).'], hướng '.$kept['rotation_deg'][1].'° và không động tác nào của nó dời hay xoay vật; cùng bối cảnh nên shot này giữ nguyên chỗ và hướng đó (continuity_in placed).';
        }

        $w['resources'][$id] = $resource + [
            'evidence' => $evidence,
            'assumption' => $basis.' Profile '.($record['profile']['profile_id'] ?? '').' ('.Moto3DFilmSet::VERSION.').',
        ];

        return $id;
    }

    /**
     * @return ?array{item: string, parent: string, position: list<float>, rotation_deg: list<float>, from: array<string, mixed>} the row of continuity_in placed (Video3DShotService::placedAt()) that ends the shot before with this prop where this shot opens it (the same parent: the world or the same set object); null when none
     */
    private static function placedBefore(array $w, string $id, string $parent): ?array
    {
        foreach ((array) ($w['continuity']['placed'] ?? []) as $row) {
            if (is_array($row) && ($row['item'] ?? null) === $id && ($row['parent'] ?? null) === $parent) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  string  $pose  the pose word the first frame gives the prop
     * @return ?array{lift_m: float, rotation_deg: list<int>} how a flat prop (its worked face up in the prop library) stands on its long edge with that face to the front of what holds it; null when the source does not say it stands or the prop has no such face
     */
    private static function onEdge(string $propId, string $pose, float $scale): ?array
    {
        $prop = Moto3DPropCatalog::prop($propId);

        if (array_intersect(Moto3DFilmSet::words($pose), self::ON_EDGE_WORDS) === [] || ! is_numeric($prop['size_m'][2] ?? null)) {
            return null;
        }

        foreach ((array) ($prop['points'] ?? []) as $point) {
            if (($point['kind'] ?? null) === 'surface' && array_map('floatval', (array) ($point['normal'] ?? [])) === [0.0, 1.0, 0.0]) {
                return ['lift_m' => (float) $prop['size_m'][2] * $scale / 2, 'rotation_deg' => [90, 0, 0]];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $component  a component of the environment instance
     * @return ?list<float> the support point of the component (its support anchor of the prop library, else the middle of its top), in the frame of the component
     */
    private static function supportPoint(array $component, string $anchor): ?array
    {
        $size = array_map('floatval', (array) ($component['size'] ?? []));

        if (count($size) !== 3) {
            return null;
        }

        if ($anchor !== '' && Moto3DPropCatalog::component((string) $component['type']) !== null) {
            $points = Moto3DPropCatalog::componentPoints((string) $component['type'], $size);

            if (isset($points[$anchor]['position'])) {
                return array_map(static fn (mixed $value): float => round((float) $value, 6), (array) $points[$anchor]['position']);
            }
        }

        return [0.0, round($size[1], 6), 0.0];
    }

    private static function filmParts(array &$w): void
    {
        $workpiece = (array) (Moto3DFilmSet::rules()['workpiece'] ?? []);
        $rest = self::vehicleRest($w);

        foreach ($w['draft']['document']['initial_state']['parts'] as $index => $state) {
            $ref = 'part:'.$state['part_id'];
            $placement = $w['placements'][$ref] ?? null;
            $anchor = is_array($placement) ? (string) ($placement['anchor_ref'] ?? '') : '';

            if ($state['parent'] !== 'world' || isset($state['position']) || ! in_array($placement['relation'] ?? null, (array) ($workpiece['relations'] ?? []), true) || $ref === ($rest['ref'] ?? null)) {
                continue;
            }

            if (str_starts_with($anchor, 'part:')) {
                self::filmMountedPart($w, $index, (string) $state['part_id'], $anchor, (string) $placement['relation']);

                continue;
            }

            $support = $w['film_set'][$anchor] ?? null;
            $componentId = is_array($support) && is_string($support['runtime_ref'] ?? null) && str_starts_with($support['runtime_ref'], 'object:') ? substr($support['runtime_ref'], 7) : null;
            $component = $componentId === null ? null : ($w['components'][$componentId] ?? null);
            $box = self::localBox($w, (string) $state['part_id']);

            if (! is_array($component) || $box === null) {
                continue;
            }

            $point = self::supportPoint($component, (string) ($support['profile']['support_anchor'] ?? ''));
            $yaw = Moto3DFilmSet::workpieceYaw($box['max'][0] - $box['min'][0], $box['max'][2] - $box['min'][2], (float) $component['size'][0], (float) $component['size'][2]);
            $centre = Moto3DCoordinates::rotateByHeading([($box['min'][0] + $box['max'][0]) / 2, $box['min'][1], ($box['min'][2] + $box['max'][2]) / 2], $yaw);
            $w['draft']['document']['initial_state']['parts'][$index]['parent'] = 'object:'.$componentId;
            $w['draft']['document']['initial_state']['parts'][$index]['position'] = array_map([self::class, 'r6'], [$point[0] - $centre[0], $point[1] - $centre[1], $point[2] - $centre[2]]);
            $w['draft']['document']['initial_state']['parts'][$index]['rotation_deg'] = [0.0, $yaw, 0.0];
            $w['draft']['document']['assumptions'][] = ['path' => "initial_state.parts.{$state['part_id']}", 'value' => 'object:'.$componentId,
                'basis' => "Khung đầu của shot ghi {$ref} {$placement['relation']} {$anchor}: đặt đáy part lên điểm đỡ của {$anchor}, cạnh dài theo cạnh dài của vật đỡ (film-set workpiece, ".Moto3DFilmSet::VERSION.').'];
        }

        if ($rest !== null) {
            self::restVehicle($w, $rest);
        }
    }

    /**
     * @return ?array{ref: string, root: ?string, anchor: string, relation: string, shots: list<string>, views: list<array<string, mixed>>, component: array<string, mixed>, point: list<float>} what holds the vehicle at the first frame (Moto3DFilmSet::restView(), over the shots of the group when the context gives it) with the component built for it and its support point, in the frame of that component; null when the source puts neither the vehicle nor the part it is built on in or on an object of the set, or (for the vehicle itself) on one no profile says carries anything
     */
    private static function vehicleRest(array $w): ?array
    {
        $native = $w['shot']['native_source'] ?? null;
        $rest = is_array($native) && $w['presentation'] === 'physical' ? ($w['group']['rest'] ?? Moto3DFilmSet::restView((string) $w['shot_id'], [$native], array_values($w['model_parts']))) : null;
        $support = is_array($rest) ? ($w['film_set'][$rest['anchor']] ?? null) : null;
        $ref = (string) ($support['runtime_ref'] ?? '');
        $component = str_starts_with($ref, 'object:') ? ($w['components'][substr($ref, 7)] ?? null) : null;
        $name = (string) ($support['profile']['support_anchor'] ?? '');
        $point = is_array($component) ? self::supportPoint($component, $name) : null;

        return $point === null || ($rest['ref'] === 'vehicle' && $name === '') ? null : $rest + ['component' => $component, 'point' => $point];
    }

    /**
     * Stands the vehicle on the object that holds it: the middle of the whole vehicle over the support point, the lowest
     * of what is mounted on it at the first frame on that point, its length along the length of the object, its front to
     * the end the texts of the shots on that object ask for. The part the vehicle is built on goes to its own place on
     * it, so everything fitted to either meets in one frame.
     *
     * @param  array<string, mixed>  $rest  vehicleRest()
     */
    private static function restVehicle(array &$w, array $rest): void
    {
        $states = array_column($w['draft']['document']['initial_state']['parts'], null, 'part_id');
        $aboard = static function (string $id) use ($states, $rest): bool {
            $seen = [];

            while (($states[$id]['visible'] ?? false) === true && ! isset($seen[$id])) {
                $seen[$id] = true;

                if ($id === $rest['root'] || $states[$id]['parent'] === 'vehicle') {
                    return true;
                }

                $id = str_starts_with((string) $states[$id]['parent'], 'part:') ? substr((string) $states[$id]['parent'], 5) : '';
            }

            return false;
        };
        $boxes = array_map(static fn (array $part): array => Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $w['anchor']), array_filter($w['model_parts'], static fn (array $part): bool => is_array($part['extent_mm'] ?? null)));
        $mounted = array_filter($boxes, static fn (string $id): bool => $aboard($id), ARRAY_FILTER_USE_KEY);

        if ($mounted === []) {
            return;
        }

        $edge = static fn (string $side, int $axis): float => $side === 'min' ? min(array_map(static fn (array $box): float => $box['min'][$axis], $boxes)) : max(array_map(static fn (array $box): float => $box['max'][$axis], $boxes));
        $low = min(array_map(static fn (array $box): float => $box['min'][1], $mounted));
        $middle = [($edge('min', 0) + $edge('max', 0)) / 2, $low, ($edge('min', 2) + $edge('max', 2)) / 2];
        $component = $rest['component'];
        $base = (float) ($component['heading_deg'] ?? 0);
        $yaw = Moto3DFilmSet::workpieceYaw($edge('max', 0) - $edge('min', 0), $edge('max', 2) - $edge('min', 2), (float) $component['size'][0], (float) $component['size'][2]);
        $ends = [];

        foreach ([$yaw, $yaw + 180.0] as $turn) {
            $heading = round(Moto3DCoordinates::normalizeDeg($base + $turn), 4);
            $off = array_map(static fn (array $view): array => [min(array_map(static fn (float $wanted): float => abs(fmod(fmod($heading - $wanted, 360.0) + 540.0, 360.0) - 180.0), $view['headings'])), (float) $view['tolerance_deg']], $rest['views']);
            $ends[] = ['turn' => $turn, 'heading' => $heading, 'rank' => [count(array_filter($off, static fn (array $row): bool => $row[0] > $row[1])), round(array_sum(array_column($off, 0)), 4)]];
        }

        $decided = $ends[0]['rank'] !== $ends[1]['rank'];
        $end = $ends[0]['rank'] <= $ends[1]['rank'] ? $ends[0] : $ends[1];
        $turned = Moto3DCoordinates::rotateByHeading($middle, $end['turn']);
        $origin = [$rest['point'][0] - $turned[0], $rest['point'][1] - $turned[1], $rest['point'][2] - $turned[2]];
        $carried = Moto3DCoordinates::rotateByHeading($origin, $base);
        $position = array_map([self::class, 'r6'], [(float) $component['position'][0] + $carried[0], (float) $component['position'][1] + $carried[1], (float) $component['position'][2] + $carried[2]]);
        $w['draft']['document']['vehicle'] = array_replace($w['draft']['document']['vehicle'], ['position' => $position, 'heading_deg' => $end['heading']]);
        $w['draft']['fixed']['values'] = array_replace($w['draft']['fixed']['values'], ['/vehicle/position' => $position, '/vehicle/heading_deg' => $end['heading']]);
        $words = $rest['ref'] === 'vehicle' ? 'xe' : "{$rest['ref']} (part mang cả xe)";
        $w['draft']['document']['assumptions'][] = ['path' => 'vehicle.position', 'value' => $position,
            'basis' => "Khung đầu của shot ghi {$words} {$rest['relation']} {$rest['anchor']}: cả xe đứng trên điểm đỡ của {$rest['anchor']}, giữa xe trên điểm đó, chi tiết thấp nhất đang lắp trên xe chạm mặt đỡ (film-set workpiece, ".Moto3DFilmSet::VERSION.').'];
        $w['draft']['document']['assumptions'][] = ['path' => 'vehicle.heading_deg', 'value' => $end['heading'],
            'basis' => "Chiều dài xe theo chiều dài của {$rest['anchor']}; ".($decided
                ? 'đầu xe quay về phía lời nguồn của các shot trên vật đỡ này cần: '.implode('; ', array_map(static fn (array $view): string => "{$view['shot_id']} \"".implode('", "', array_unique(array_column($view['evidence'], 'phrase'))).'"', $rest['views'])).'.'
                : 'nguồn không cho biết đầu xe quay về đầu nào của vật đỡ, nên giữ chiều mặc định.').' (film-set workpiece, subject_views, '.Moto3DFilmSet::VERSION.').'];

        foreach ($w['draft']['document']['initial_state']['parts'] as $index => $state) {
            if ('part:'.$state['part_id'] !== $rest['ref'] || $state['parent'] !== 'world' || ! is_array($w['model_parts'][$state['part_id']]['transform']['position'] ?? null)) {
                continue;
            }

            $transform = $w['model_parts'][$state['part_id']]['transform'];
            $at = Moto3DCoordinates::rotateByHeading(array_map('floatval', $transform['position']), $end['turn']);
            $w['draft']['document']['initial_state']['parts'][$index]['parent'] = 'object:'.$component['id'];
            $w['draft']['document']['initial_state']['parts'][$index]['position'] = array_map([self::class, 'r6'], [$origin[0] + $at[0], $origin[1] + $at[1], $origin[2] + $at[2]]);
            $w['draft']['document']['initial_state']['parts'][$index]['rotation_deg'] = [0.0, self::r6(Moto3DCoordinates::normalizeDeg((float) ($transform['rotation_deg'][1] ?? 0) + $end['turn'])), 0.0];
            $w['draft']['document']['assumptions'][] = ['path' => "initial_state.parts.{$state['part_id']}", 'value' => 'object:'.$component['id'],
                'basis' => "Khung đầu của shot ghi {$rest['ref']} {$rest['relation']} {$rest['anchor']}: part mang cả xe nên đứng đúng chỗ của nó trên xe, cùng một hệ với mọi chi tiết đang lắp trên xe (film-set workpiece, ".Moto3DFilmSet::VERSION.').'];
        }
    }

    private static function filmMountedPart(array &$w, int $index, string $partId, string $anchor, string $relation): void
    {
        $hostId = substr($anchor, 5);
        $part = $w['model_parts'][$partId] ?? null;
        $host = $w['model_parts'][$hostId] ?? null;
        $shown = array_filter($w['draft']['document']['initial_state']['parts'], static fn (array $row): bool => $row['part_id'] === $hostId && ($row['visible'] ?? false) === true) !== [];

        if (! $shown || ! is_array($part) || ! is_array($host) || ! is_array($part['transform']['position'] ?? null) || ! is_array($host['transform']['position'] ?? null)) {
            return;
        }

        $partTurn = array_map('floatval', (array) ($part['transform']['rotation_deg'] ?? [0, 0, 0]));
        $hostTurn = array_map('floatval', (array) ($host['transform']['rotation_deg'] ?? [0, 0, 0]));

        if (abs($partTurn[0]) > 1e-9 || abs($partTurn[2]) > 1e-9 || abs($hostTurn[0]) > 1e-9 || abs($hostTurn[2]) > 1e-9) {
            return;
        }

        $at = array_map('floatval', $part['transform']['position']);
        $hostAt = array_map('floatval', $host['transform']['position']);
        $offset = Moto3DCoordinates::rotateByHeading([$at[0] - $hostAt[0], $at[1] - $hostAt[1], $at[2] - $hostAt[2]], -$hostTurn[1]);
        $w['draft']['document']['initial_state']['parts'][$index]['parent'] = $anchor;
        $w['draft']['document']['initial_state']['parts'][$index]['position'] = array_map([self::class, 'r6'], $offset);
        $w['draft']['document']['initial_state']['parts'][$index]['rotation_deg'] = [0.0, self::r6(Moto3DCoordinates::normalizeDeg($partTurn[1] - $hostTurn[1])), 0.0];
        $w['draft']['document']['assumptions'][] = ['path' => "initial_state.parts.{$partId}", 'value' => $anchor,
            'basis' => "Khung đầu của shot ghi part:{$partId} {$relation} {$anchor}: gắn part vào {$anchor} đúng chỗ lắp của thiết kế (vị trí thiết kế của part trừ vị trí thiết kế của {$anchor}, trong khung của {$anchor}) (film-set workpiece, ".Moto3DFilmSet::VERSION.').'];
    }

    private static function filmProps(array &$w): void
    {
        $people = array_map('strval', (array) ($w['draft']['context']['characters'] ?? []));

        foreach ((array) ($w['shot']['native_source']['in_frame'] ?? []) as $ref) {
            if (is_string($ref) && str_starts_with($ref, 'prop:') && ($w['placements'][$ref]['presence'] ?? 'present') !== 'absent') {
                self::filmRef($w, $ref);
            }
        }

        foreach ($w['placements'] as $ref => $placement) {
            if (is_string($ref) && str_starts_with($ref, 'prop:') && in_array($placement['relation'] ?? null, ['worn_by', 'held_by'], true) && ($placement['presence'] ?? 'present') !== 'absent'
                && preg_match('/^character:(CH[0-9]{2})$/', (string) ($placement['anchor_ref'] ?? ''), $match) === 1 && in_array($match[1], $people, true)) {
                self::filmRef($w, $ref);
            }
        }
    }

    private static function carriedIn(array &$w): void
    {
        $carried = (array) ($w['continuity']['carried'] ?? []);
        $people = array_map('strval', (array) ($w['draft']['context']['characters'] ?? []));

        foreach (array_filter((array) ($carried['held'] ?? []), 'is_array') as $row) {
            $ref = self::registryRef($w, (string) $row['item']);
            $placement = $ref === null ? null : ($w['placements'][$ref] ?? null);

            if (! in_array($row['character'], $people, true) || ! is_array($placement) || ($placement['relation'] ?? null) !== 'held_by' || ($placement['anchor_ref'] ?? null) !== 'character:'.$row['character']
                || ($placement['presence'] ?? 'present') === 'absent' || isset($w['hands'][$row['character']][$row['hand']]) || isset($w['resources'][$row['item']])) {
                continue;
            }

            $w['hands'][$row['character']][$row['hand']] = $row['item'];
            self::filmRef($w, $ref);
        }

        foreach (array_filter((array) ($carried['worn'] ?? []), 'is_array') as $row) {
            $ref = self::registryRef($w, (string) $row['item']);
            $record = $ref === null ? null : $w['film_set'][$ref];

            if (! in_array($row['character'], $people, true) || ! is_string($record['prop_id'] ?? null) || isset($w['placements'][$ref]) || isset($w['resources'][$row['item']])) {
                continue;
            }

            $parent = match ($row['slot']) {
                'hand_l' => "hand:{$row['character']}.l",
                'hand_r' => "hand:{$row['character']}.r",
                default => 'world',
            };
            $w['resources'][$row['item']] = ['id' => $row['item'], 'prop_id' => $record['prop_id'], 'parent_at_start' => $parent, 'scale' => (float) ($record['scale'] ?? 1.0),
                'evidence' => [['source' => 'shot', 'pointer' => (string) $row['from']['pointer'], 'value' => $row['item']]],
                'assumption' => "Shot {$row['from']['shot_id']} kết thúc với {$row['character']} đeo {$ref} trên {$row['slot']}; khung đầu của shot này không ghi chỗ khác nên vẫn đeo từ 0 ms (continuity_in, ".Moto3DFilmSet::VERSION.').'];
            $w['carried']['worn'][] = ['character' => $row['character'], 'slot' => $row['slot'], 'item' => $row['item'], 'from' => $row['from']];
        }

        $w['carried']['surfaces'] = array_values(array_filter((array) ($carried['surfaces'] ?? []), 'is_array'));
    }

    /**
     * @return list<array<string, mixed>> the planner.continuity_conflict problems
     */
    private static function carriedOut(array &$w): array
    {
        if (! isset($w['draft']['document']['initial_state']['carried'])) {
            return [];
        }

        $held = array_values(array_filter($w['carried']['held'], static fn (array $row): bool => ($w['resources'][$row['item']]['parent_at_start'] ?? null) === "hand:{$row['character']}.{$row['hand']}"));
        $worn = array_values(array_filter($w['carried']['worn'], static fn (array $row): bool => isset($w['resources'][$row['item']])));
        $sameSet = ($w['continuity']['frame']['kind'] ?? null) === 'identity';
        $surfaces = array_values(array_filter($w['carried']['surfaces'], static fn (array $row): bool => match (true) {
            str_starts_with((string) $row['target'], 'part:') => isset($w['model_parts'][substr((string) $row['target'], 5)]),
            str_starts_with((string) $row['target'], 'tool:') => isset($w['resources'][$row['target']]),
            default => $sameSet && isset($w['components'][substr((string) $row['target'], 7)]),
        }));
        $w['draft']['document']['initial_state']['carried'] = ['worn' => $worn, 'held' => $held, 'surfaces' => $surfaces];
        $problems = [];

        if (! is_array($w['continuity'])) {
            return [];
        }

        $before = array_values(array_filter([...(array) ($w['continuity']['carried']['worn'] ?? []), ...(array) ($w['continuity']['carried']['held'] ?? [])], 'is_array'));
        $previous = (string) ($w['continuity']['shot_id'] ?? '');

        foreach (['worn' => $worn, 'held' => $held] as $list => $rows) {
            foreach ($rows as $row) {
                $had = array_filter($before, static fn (array $other): bool => ($other['character'] ?? null) === $row['character'] && ($other['item'] ?? null) === $row['item']);

                if ($had !== [] || $row['from']['source'] !== 'first_frame' || $row['from']['shot_id'] !== $w['shot_id']) {
                    continue;
                }

                $place = $list === 'worn' ? $row['slot'] : $row['hand'];
                $there = array_values(array_filter($before, static fn (array $other): bool => ($other['character'] ?? null) === $row['character'] && (($other['slot'] ?? $other['hand'] ?? null) === $place)));
                $problems[] = self::problem(Moto3DFirstFrameState::CONTINUITY_CONFLICT, "Khung đầu của {$w['shot_id']} cho {$row['character']} ".($list === 'worn' ? 'đeo' : 'cầm')." {$row['from']['item_id']} ở {$place}, nhưng cuối shot trước ({$previous}) {$row['character']} không có nó (".($there === [] ? 'để trống' : 'có '.$there[0]['item']).') — nguồn đặt vật mới giữa hai shot nối nhau; giữ theo nguồn, không tự thêm vào shot trước.',
                    ['shot_id' => $w['shot_id'], 'actor' => $row['character'], 'semantic_ref' => (string) $row['from']['item_id'], 'path' => (string) $row['from']['pointer'], 't_ms' => 0, 'frame' => 0,
                        'expected' => ['shot_id' => $previous, $list === 'worn' ? 'slot' : 'hand' => $place, 'item' => $there[0]['item'] ?? null], 'actual' => ['item' => $row['item'], 'list' => $list]]);
            }
        }

        return $problems;
    }

    /**
     * @param  'worn'|'held'  $list
     * @param  callable(array<string, mixed>): bool  $same  whether a row of the shot before is on the same slot or hand
     * @return ?array<string, mixed> the row of continuity_in carried that ends the shot before with this item on this person, on the same slot or hand; null when none
     */
    private static function carriedBefore(array $w, string $list, string $character, string $item, callable $same): ?array
    {
        foreach ((array) ($w['continuity']['carried'][$list] ?? []) as $row) {
            if (is_array($row) && ($row['character'] ?? null) === $character && ($row['item'] ?? null) === $item && $same($row)) {
                return $row;
            }
        }

        return null;
    }

    /** @return ?string the semantic ref (prop:PRnn) of the film set whose runtime reference is a tool, null when the registry has none */
    private static function registryRef(array $w, string $item): ?string
    {
        foreach ($w['film_set'] as $ref => $record) {
            if (is_array($record) && ($record['runtime_ref'] ?? null) === $item && ($record['kind'] ?? null) === 'prop') {
                return (string) $ref;
            }
        }

        return null;
    }

    /** @return bool whether a person is an actor of a step of the shot */
    private static function actsIn(array $shot, string $person): bool
    {
        foreach ((array) ($shot['action_timeline'] ?? []) as $step) {
            if (is_array($step) && in_array($person, (array) ($step['actor_ids'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $binding  a binding of the execution draft
     * @return array<string, mixed> the recognition of one binding: binding_id, step_id, actor, index, source_action_id (the action of the source the step reads, null for a step of the first handoff), behavior_id, rule_id, basis, objects, parameters, open, evidence, phase, problems
     */
    private static function bind(array &$w, array $binding, int $index): array
    {
        $steps = array_values(array_filter((array) ($w['shot']['action_timeline'] ?? []), 'is_array'));
        $stepIndex = (int) array_search((string) $binding['step_id'], array_map(static fn (array $step): string => (string) $step['id'], $steps), true);
        $step = $steps[$stepIndex];
        $actor = (string) $binding['actor'];
        $clause = Moto3DPlanningRules::clause((string) ($step['action'] ?? ''), $actor);
        $situation = self::situation($w, $step, $actor);
        $native = is_array($step['source_action'] ?? null) ? $step['source_action'] : null;
        $recipe = $native === null ? null : self::recipe($w, $native);
        $read = $native === null ? Moto3DPlanningRules::read($clause, $situation) : self::nativeReading($native, $recipe);
        $pointer = self::shotPointer($w).($native === null ? "/action_timeline/{$stepIndex}/action" : "/actions/{$stepIndex}/operation");
        $about = ['shot_id' => $w['shot_id'], 'step_id' => (string) $binding['step_id'], 'actor' => $actor, 'event_ids' => (array) $binding['event_ids'], 'binding_id' => (string) $binding['binding_id'], 'path' => $pointer];
        $row = [
            'binding_id' => (string) $binding['binding_id'],
            'step_id' => (string) $binding['step_id'],
            'actor' => $actor,
            'index' => $index,
            'step_index' => $stepIndex,
            'source_action_id' => is_string($native['action_id'] ?? null) ? $native['action_id'] : null,
            'event_ids' => array_values((array) $binding['event_ids']),
            'continues' => $binding['continues'] ?? null,
            'behavior_id' => $read['behavior_id'],
            'rule_id' => $read['rule_id'],
            'basis' => ['rule_id' => $read['rule_id'], 'reason' => $read['reason'], 'clause' => $clause, 'matches' => $read['matches'], 'situation' => $situation],
            'objects' => [],
            'parameters' => [],
            'open' => [],
            'evidence' => [['source' => 'shot', 'pointer' => $pointer, 'value' => $native === null ? (string) ($step['action'] ?? '') : (string) $native['operation']]],
            'phase' => null,
            'problems' => [],
        ];

        if ($read['status'] !== 'ok') {
            if ($native !== null) {
                $row['problems'][] = self::problem('planner.unsupported_action', $native['action_id'].' '.$native['operation'].': '.$read['reason'], $about + ['source_action_id' => $native['action_id'], 'phase' => $native['phase'], 'progress_start_ms' => $native['progress_start_ms'], 'progress_end_ms' => $native['progress_end_ms']]);

                return $row;
            }

            $found = implode(', ', array_map(static fn (array $match): string => "{$match['behavior_id']} ({$match['anchor']})", $read['matches']));
            $row['problems'][] = $read['status'] === 'ambiguous'
                ? self::problem('planner.ambiguous_binding', "Bước {$binding['step_id']} của {$actor}: câu \"{$clause}\" đọc được thành nhiều động tác trên cùng chữ ({$found}) — không chọn bừa; sửa câu hành động hoặc thêm luật.", $about + ['actual' => $read['matches']])
                : self::problem('planner.unsupported_action', "Bước {$binding['step_id']} của {$actor}: câu \"{$clause}\" ".($read['reason'] === 'several_actions' ? "gồm nhiều hành động ({$found}) mà thư viện không có động tác gộp nào làm đủ" : 'không khớp động tác nào của thư viện trong tình huống của bước').' — ngoài khả năng hiện tại của thư viện động tác.', $about + ['actual' => $read['matches'] === [] ? null : $read['matches']]);

            return $row;
        }

        $behavior = (array) self::pinnedBehavior($w, (string) $read['behavior_id']);
        $plan = $recipe === null ? (array) Moto3DPlanningRules::behavior((string) $read['behavior_id']) : ['roles' => [], 'parameters' => [], 'open' => (array) $recipe['open']];
        $ctx = ['clause' => $clause, 'step' => $step, 'step_index' => $stepIndex, 'actor' => $actor, 'binding' => $binding, 'about' => $about, 'situation' => $situation];
        if ($native === null) {
            self::roles($w, $row, $behavior, (array) $plan['roles'], $ctx);
        } elseif ($recipe !== null) {
            $row['recipe'] = self::recipeRecord($recipe, $native, $pointer);
            $row['evidence'][] = ['source' => 'environment', 'pointer' => 'environment/film_set/recipes/'.$recipe['id'], 'value' => $recipe['behavior_id']];
            $ctx['text'] = self::actionText($native);
            $ctx['native'] = $native;
            self::recipeRoles($w, $row, $behavior, $recipe, $native, $ctx);
            self::recipeParameters($w, $row, $recipe, $ctx);
        } else {
            $later = [];

            foreach ((array) ($native['execution']['bindings'] ?? []) as $bindingRole) {
                $ref = $bindingRole['staging_ref'] ?? null;

                if (($bindingRole['status'] ?? null) === 'supplied_later' && (str_starts_with((string) $bindingRole['from'], 'states:') || $bindingRole['from'] === 'execution_geometry')) {
                    if (isset($plan['roles'][$bindingRole['behavior_role']])) {
                        $later[$bindingRole['behavior_role']] = $plan['roles'][$bindingRole['behavior_role']];
                    }

                    continue;
                }

                $runtime = ($bindingRole['status'] ?? null) === 'bound' && is_string($ref) && (str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) ? self::filmRef($w, $ref) : null;

                if ($runtime !== null) {
                    $row['objects'][$bindingRole['behavior_role']] = $runtime;
                    $row['evidence'][] = ['source' => 'environment', 'pointer' => 'environment/film_set/registry/'.$ref, 'value' => $runtime];
                } elseif (($bindingRole['status'] ?? null) !== 'bound' || ! is_string($ref) || str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) {
                    $row['problems'][] = self::problem('planner.role_missing', $native['action_id'].' cần profile/converter cho '.($ref ?? $bindingRole['behavior_role']).'; giữ nguyên tham chiếu nguồn, không đoán một vật khác.', $about + ['role' => $bindingRole['behavior_role'], 'source_ref' => $ref]);
                } else {
                    $row['objects'][$bindingRole['behavior_role']] = $ref;
                }
            }

            self::roles($w, $row, $behavior, $later, $ctx);

            foreach ((array) ($behavior['objects'] ?? []) as $role => $rule) {
                if (($rule['required'] ?? false) && ! isset($row['objects'][$role])) {
                    $row['problems'][] = self::problem('planner.role_missing', $native['action_id'].' chưa ghim vai thực thi '.$role.'.', $about + ['role' => $role]);
                }
            }
        }

        if ($row['problems'] === [] && $native !== null && $recipe === null && $native['phase'] !== 'whole') {
            self::actionClock($w, $row, $native, $stepIndex, $about);
        }

        if ($row['problems'] === [] && $native !== null) {
            self::sourceHands($w, $row, $behavior, $native, $about, $stepIndex);
        }

        if ($row['problems'] === [] && $recipe === null) {
            self::parameters($w, $row, (array) $plan['parameters'], $ctx);
            self::rideOnFrom($w, $row, $ctx);
        }

        if ($row['problems'] === [] && $row['behavior_id'] === 'machine_groove') {
            self::holdOnMachine($w, $row);
            self::grooveRadii($w, $row, $behavior);
        }

        if ($row['behavior_id'] === 'draw_stroke') {
            $tool = $row['objects']['tool'] ?? null;
            if (is_string($tool) && self::heldAsFitted($w, $tool)) {
                $w['execution_version'] = Moto3DExecutionCheck::HOLDS_VERSION;
                self::strokeWidth($w, $row, $tool);
                $w['resources'][$tool]['assumption'] = trim((string) ($w['resources'][$tool]['assumption'] ?? '').' Tư thế cầm để viết: các ngón cầm đúng chỗ cầm của đạo cụ trong thư viện động tác, bút nghiêng '.(int) Moto3DBehaviorCompiler::WRITING_LEAN_DEG.'° so với pháp tuyến của mặt vẽ, về phía vai của tay cầm bút; bàn tay ở phía trước mặt vẽ.');
            } elseif (is_string($tool) && isset($w['resources'][$tool]) && ! isset($w['resources'][$tool]['rotation_deg'])) {
                $w['resources'][$tool]['rotation_deg'] = (array) (Moto3DPlanningRules::allocation()['geometry']['writing_rotation_deg'] ?? [0, 0, 45]);
                $w['resources'][$tool]['assumption'] = trim((string) ($w['resources'][$tool]['assumption'] ?? '').' Tư thế cầm để viết: thân bút nghiêng lên 45°, đầu bút vẫn đi theo nét vẽ.');
            }
        }

        $row['open'] = array_values(array_unique([...array_diff((array) $plan['open'], array_keys($row['parameters'])), ...($row['allocated'] ?? [])]));
        $row['seeds'] = array_intersect_key($row['seeds'] ?? [], array_flip($row['open']));
        $row['phase'] = $native === null ? self::phase($w, $row) : 'whole';

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row  a draw_stroke binding whose tool is held as fitted; its line becomes as wide as the tip of the tool where neither the source nor the rules say a width and the tip is wider than the width the library draws with
     */
    private static function strokeWidth(array &$w, array &$row, string $tool): void
    {
        $range = (array) (self::pinnedBehavior($w, 'draw_stroke')['parameters']['properties']['width_m'] ?? []);
        $prop = (string) $w['resources'][$tool]['prop_id'];
        $tip = Moto3DPropCatalog::tipWidth($prop, (float) ($w['resources'][$tool]['scale'] ?? 1.0));

        if (isset($row['parameters']['width_m']) || $tip === null || ! isset($range['default'], $range['maximum']) || $tip <= (float) $range['default']) {
            return;
        }

        $row['parameters']['width_m'] = self::r6(min($tip, (float) $range['maximum']));
        $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/width_m", 'basis' => 'Nguồn không ghi bề rộng nét: nét rộng bằng đầu của đạo cụ '.$prop.' trong thư viện ('.round($tip * 1000, 2).' mm).'];
    }

    /** @return bool whether the behavior library of the shot says where one hand holds a prop of the shot, for a drawing behavior that takes it there (draw_stroke 2) */
    private static function heldAsFitted(array $w, string $tool): bool
    {
        $holds = Moto3DBehaviorCatalog::propHolds(is_array($w['shot']['film_set'] ?? null) ? Moto3DBehaviorCatalog::filmSha256() : null);

        return (int) (self::pinnedBehavior($w, 'draw_stroke')['version'] ?? 1) >= 2 && isset($w['resources'][$tool]['prop_id'], $holds['props'][(string) $w['resources'][$tool]['prop_id']]['one']);
    }

    /**
     * @param  array<string, mixed>  $row  the binding being read
     * @param  array<string, mixed>  $native  a source action the behavior the source pins plays on a range of its clock across a cut (Moto3DFilmSet::carriesAcrossCut())
     * @param  array<string, mixed>  $about
     */
    private static function actionClock(array $w, array &$row, array $native, int $stepIndex, array $about): void
    {
        $pointer = self::shotPointer($w)."/actions/{$stepIndex}";

        foreach (['action_id', 'phase', 'progress_start_ms', 'progress_end_ms', 'duration_ms'] as $field) {
            $row['evidence'][] = ['source' => 'shot', 'pointer' => "{$pointer}/{$field}", 'value' => $native[$field]];
        }

        $start = (int) $native['progress_start_ms'];

        if ($start === 0) {
            return;
        }

        $duration = max(1, (int) $native['duration_ms']);
        $said = "{$native['action_id']} {$native['operation']} của {$row['binding_id']} tiếp đồng hồ action ở {$start}/{$duration} ms ({$native['phase']})";

        if (! is_array($w['continuity'] ?? null)) {
            $row['problems'][] = self::problem('planner.sources_not_ready', "{$said} nhưng chưa có trạng thái cuối của shot trước để nối (shot trước chưa có kế hoạch): chỗ đứng, hướng xe, máy và đèn phải lấy từ đó — không tự dựng lại, không diễn lại từ đầu; lập kế hoạch shot trước rồi lập lại shot này.", ['path' => "{$pointer}/progress_start_ms", 'source_action_id' => $native['action_id'], 'expected' => $start, 'actual' => null] + $about);

            return;
        }

        $previous = (string) ($w['continuity']['shot_id'] ?? '');
        $tolerance = (float) (Moto3DTolerances::get('continuity', $w['film_set'] === [] ? null : Moto3DTolerances::filmSha256())['progress'] ?? 0.0);
        $links = array_values(array_filter((array) ($w['continuity']['links'] ?? []), static fn (mixed $link): bool => is_array($link)
            && ($link['continues']['shot_id'] ?? null) === $w['shot_id'] && ($link['continues']['binding_id'] ?? null) === $row['binding_id']));

        if ($links === []) {
            $row['problems'][] = self::problem('planner.continuity_conflict', "{$said} nhưng shot trước {$previous} không có binding nào nối tới nó: shot trước không giữ action này (action khác) — không coi là một action, không diễn lại từ đầu.", ['path' => "{$pointer}/progress_start_ms", 'source_action_id' => $native['action_id'], 'expected' => $start, 'actual' => null] + $about);

            return;
        }

        foreach ($links as $link) {
            $carried = (float) ($link['continues']['progress_from'] ?? -1.0);
            $gap = $carried - $start / $duration;

            if (abs($gap) > $tolerance) {
                $row['problems'][] = self::problem('planner.continuity_conflict', "{$said} nhưng {$link['binding_id']} của shot {$previous} dừng ở ".(int) round($carried * $duration)."/{$duration} ms: hai đoạn ".($gap > 0 ? 'trùng nhau' : 'hở nhau').' '.abs((int) round($gap * $duration)).' ms — hai shot phải lấy hai khoảng liền nhau của cùng một action.', ['path' => "{$pointer}/progress_start_ms", 'source_action_id' => $native['action_id'], 'expected' => $start, 'actual' => (int) round($carried * $duration)] + $about);
            }
        }
    }

    private static function pinnedBehavior(array $w, string $id): ?array
    {
        return Moto3DBehaviorCatalog::behavior($id, is_array($w['shot']['film_set'] ?? null) ? Moto3DBehaviorCatalog::filmSha256() : null);
    }

    private static function sourceHands(array &$w, array &$row, array $behavior, array $native, array $about, int $stepIndex): void
    {
        $hand = $native['hand'] ?? null;

        if (! in_array($hand, ['both', 'left', 'right'], true)) {
            return;
        }

        $held = Moto3DBehaviorCatalog::held($behavior);
        $carried = array_values(array_filter(array_map(static fn (string $role): mixed => $row['objects'][$role] ?? null, $held === null ? [] : $held['roles']), 'is_string'));
        $properties = (array) ($behavior['parameters']['properties'] ?? []);
        $modes = (array) ($properties['hands']['enum'] ?? []);
        $evidence = ['source' => 'shot', 'pointer' => self::shotPointer($w)."/actions/{$stepIndex}/hand", 'value' => $hand];

        if ($hand !== 'both') {
            if (count($carried) === 1 && in_array('one', $modes, true) && isset($properties['hand'])) {
                $row['parameters']['hands'] = 'one';
                $row['parameters']['hand'] = $hand === 'left' ? 'hand_l' : 'hand_r';
                $row['evidence'][] = $evidence;
            }

            return;
        }

        if (in_array('two', $modes, true)) {
            if (count($carried) <= 1) {
                $row['parameters']['hands'] = 'two';
                $row['evidence'][] = $evidence;
            }

            return;
        }

        if (isset($properties['hand'])) {
            $row['problems'][] = self::problem('planner.unsupported_action', "{$native['action_id']} {$native['operation']}: nguồn ghi hai tay cùng làm (hand both), động tác {$behavior['id']} của thư viện chỉ điều khiển một tay — chưa hỗ trợ, không lặng lẽ bỏ một tay.", ['path' => $evidence['pointer'], 'source_action_id' => $native['action_id'], 'actual' => $hand] + $about);
        }
    }

    /**
     * @param  ?array<string, mixed>  $recipe  the runtime recipe of the film set rules that plays the operation, null when none
     */
    private static function nativeReading(array $action, ?array $recipe = null): array
    {
        if ($recipe !== null) {
            $reason = match (true) {
                ! in_array($recipe['behavior_id'] ?? null, Moto3DBehaviorCatalog::ids(Moto3DBehaviorCatalog::filmSha256()), true) => 'Recipe '.$recipe['id'].' trỏ tới behavior '.json_encode($recipe['behavior_id'] ?? null).' mà thư viện động tác '.Moto3DBehaviorCatalog::version(Moto3DBehaviorCatalog::filmSha256()).' của execution không có.',
                ! Moto3DBehaviorCompiler::compiles($recipe['behavior_id']) => 'Recipe '.$recipe['id'].' trỏ tới behavior '.$recipe['behavior_id'].' mà bộ biên dịch 3D chưa dựng được.',
                $action['phase'] !== 'whole' && ($recipe['continuation'] ?? false) !== true => 'Recipe '.$recipe['id'].' không giữ được action qua cut; không chạy lại từ đầu.',
                default => null,
            };

            return ['status' => $reason === null ? 'ok' : 'unsupported', 'behavior_id' => (string) $recipe['behavior_id'], 'rule_id' => 'film_recipe:'.$recipe['id'], 'reason' => $reason ?? (string) $recipe['basis'], 'matches' => []];
        }

        $behavior = $action['execution']['behavior_id'] ?? null;
        $reason = match (true) {
            $action['phase'] !== 'whole' && ! Moto3DFilmSet::carriesAcrossCut($behavior) => 'Bộ thực thi chưa giữ được hình học trung gian của action qua cut; không chạy lại từ đầu.',
            ! is_string($behavior) || ! in_array($behavior, Moto3DBehaviorCatalog::ids(Moto3DBehaviorCatalog::filmSha256()), true) => 'Operation chưa có behavior thực thi trong catalog đã ghim.',
            ! Moto3DBehaviorCompiler::compiles($behavior) => 'Behavior '.$behavior.' có trong catalog đã ghim nhưng bộ biên dịch 3D chưa dựng được.',
            ($action['execution']['missing'] ?? []) !== [] => 'Operation còn thiếu binding hoặc converter đã được nguồn ghi nhận.',
            default => null,
        };

        return ['status' => $reason === null ? 'ok' : 'unsupported', 'behavior_id' => $behavior, 'rule_id' => 'pinned_scene_operation', 'reason' => $reason ?? 'Behavior and roles read directly from the pinned operation catalog.', 'matches' => []];
    }

    /**
     * @param  array<string, mixed>  $action  the source action of a step
     * @return ?array<string, mixed> the runtime recipe of the film set that plays the operation (Moto3DFilmSet::recipe(), the component type of an object read from the registry of the shot); none outside a film shot
     */
    private static function recipe(array $w, array $action): ?array
    {
        if ($w['film_set'] === []) {
            return null;
        }

        return Moto3DFilmSet::recipe($action, static function (string $ref) use ($w): ?string {
            $type = $w['film_set'][$ref]['profile']['component_type'] ?? null;

            return is_string($type) ? $type : null;
        }, (array) ($w['shot']['native_source'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $recipe
     * @param  array<string, mixed>  $action  the source action
     * @return array<string, mixed> what is kept beside the binding: the recipe and the behavior it plays, the source operation, behavior and support status it stands for (the assessment of the source, unchanged), the release of the film set rules and of the behavior library, and the evidence
     */
    private static function recipeRecord(array $recipe, array $action, string $pointer): array
    {
        return [
            'recipe_id' => (string) $recipe['id'],
            'behavior_id' => (string) $recipe['behavior_id'],
            'source_operation' => (string) $action['operation'],
            'source_behavior_id' => $action['execution']['behavior_id'] ?? null,
            'source_support_status' => $action['execution']['support_status'] ?? null,
            'film_set' => Moto3DFilmSet::pin(),
            'behaviors' => Moto3DBehaviorCatalog::pin(Moto3DBehaviorCatalog::filmSha256()),
            'evidence' => [$pointer, 'environment/film_set/recipes/'.$recipe['id']],
            'basis' => (string) $recipe['basis'],
        ];
    }

    /**
     * @param  array<string, mixed>  $behavior
     * @param  array<string, mixed>  $recipe
     * @param  array<string, mixed>  $action  the source action
     * @param  array<string, mixed>  $ctx
     */
    private static function recipeRoles(array &$w, array &$row, array $behavior, array $recipe, array $action, array $ctx): void
    {
        $bindings = array_column(array_values(array_filter((array) ($action['execution']['bindings'] ?? []), 'is_array')), null, 'behavior_role');
        $sources = Moto3DFilmSet::recipeRoleSources($recipe, $action);
        $later = [];

        foreach ((array) $recipe['roles'] as $role => $rule) {
            $from = (string) ($rule['from'] ?? '');
            $ref = null;

            if ($from === 'source_role' || $from === 'source_staging') {
                $given = $sources[$role]['given'];
                $ref = is_string($given) && (str_starts_with($given, 'prop:') || str_starts_with($given, 'object:')) ? self::filmRef($w, $given) : $given;

                if (is_string($ref) && is_string($given)) {
                    $row['evidence'][] = ['source' => 'shot', 'pointer' => self::shotPointer($w).'/actions/'.$ctx['step_index'].'/execution/bindings/'.$rule['role'], 'value' => $given];
                }
            } elseif ($from === 'machine_head') {
                $ref = self::machineHead($w, (string) ($row['objects'][$rule['of']] ?? ''), (string) $rule['anchor'], (string) $rule['prop_id']);
            } elseif ($from === 'part_support') {
                $part = (string) ($row['objects'][$rule['of']] ?? '');
                $parent = str_starts_with($part, 'part:') ? (string) (array_column($w['draft']['document']['initial_state']['parts'], 'parent', 'part_id')[substr($part, 5)] ?? '') : '';
                $ref = str_starts_with($parent, 'object:') ? $parent : null;
            } else {
                $later[$role] = [$rule];

                continue;
            }

            if (is_string($ref) && $ref !== '') {
                $row['objects'][$role] = $ref;
            } elseif (($rule['optional'] ?? false) !== true) {
                $row['problems'][] = self::problem('planner.role_missing', $action['action_id'].' (recipe '.$recipe['id'].') chưa có '.$role.' từ '.$from.'; giữ nguyên tham chiếu nguồn, không đoán một vật khác.', $ctx['about'] + ['role' => $role, 'source_ref' => $bindings[$rule['role'] ?? '']['staging_ref'] ?? null]);
            }
        }

        self::roles($w, $row, $behavior, $later, $ctx);

        foreach ((array) ($behavior['objects'] ?? []) as $role => $rule) {
            if (($rule['required'] ?? false) && ! isset($row['objects'][$role]) && $row['problems'] === []) {
                $row['problems'][] = self::problem('planner.role_missing', $action['action_id'].' (recipe '.$recipe['id'].') chưa ghim vai thực thi '.$role.'.', $ctx['about'] + ['role' => $role]);
            }
        }
    }

    /**
     * @return ?string the tool, null when the role is not a component or its type has no such anchor
     */
    private static function machineHead(array &$w, string $machine, string $anchor, string $propId): ?string
    {
        $component = str_starts_with($machine, 'object:') ? ($w['components'][substr($machine, 7)] ?? null) : null;
        $points = is_array($component) && Moto3DPropCatalog::component((string) $component['type']) !== null ? Moto3DPropCatalog::componentPoints((string) $component['type'], array_map('floatval', (array) $component['size'])) : [];

        if (! isset($points[$anchor]['position']) || Moto3DPropCatalog::prop($propId) === null) {
            return null;
        }

        $id = 'tool:'.$propId;
        $w['resources'][$id] ??= [
            'id' => $id,
            'prop_id' => $propId,
            'parent_at_start' => $machine,
            'position' => array_map([self::class, 'r6'], array_map('floatval', (array) $points[$anchor]['position'])),
            'rotation_deg' => [0.0, 0.0, 0.0],
            'scale' => 1.0,
            'evidence' => [['source' => 'environment', 'pointer' => 'environment/instance/components/'.substr($machine, 7), 'value' => $component['type']]],
            'assumption' => "Đầu máy {$propId} lắp ở điểm {$anchor} của {$machine} theo thư viện đạo cụ (".Moto3DPropCatalog::version(Moto3DPropCatalog::filmSha256()).').',
        ];

        return $id;
    }

    /**
     * @param  array<string, mixed>  $recipe
     * @param  array<string, mixed>  $ctx
     */
    private static function recipeParameters(array &$w, array &$row, array $recipe, array $ctx): void
    {
        if ($row['problems'] !== []) {
            return;
        }

        $native = (array) $ctx['native'];
        $text = (string) $ctx['text'];

        foreach ((array) $recipe['parameters'] as $name => $rule) {
            $from = (string) ($rule['from'] ?? '');
            $of = (string) ($row['objects'][$rule['of'] ?? ''] ?? '');

            if (in_array($from, ['face_path', 'face_normal', 'face_seat'], true)) {
                $face = str_starts_with($of, 'part:') ? self::partFace($w, substr($of, 5), (string) ($rule['use'] ?? 'recess'), $text) : null;

                if ($face === null) {
                    $row['problems'][] = self::problem('planner.role_missing', $native['action_id'].': '.$of.' không có hộp kích thước trong mô hình để đặt đường làm việc ('.$name.').', $ctx['about'] + ['expected' => $name]);

                    continue;
                }

                if ($from === 'face_path') {
                    $row['parameters'][$name] = $face['path'];
                } elseif ($from === 'face_normal') {
                    $row['parameters'][$name] = $face['normal'];
                } else {
                    $seat = self::materialSeat($w, $face, (string) ($row['objects'][$rule['material'] ?? ''] ?? ''));

                    if ($seat === null) {
                        $row['problems'][] = self::problem('planner.role_missing', $native['action_id'].': vật liệu '.($row['objects'][$rule['material'] ?? ''] ?? '?').' không có kích thước trong thư viện đạo cụ để đặt vào rãnh.', $ctx['about'] + ['expected' => $name]);

                        continue;
                    }

                    $row['parameters']['seat_from'] = $seat[0];
                    $row['parameters']['seat_to'] = $seat[1];
                }

                $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => $face['basis']];
            } elseif ($from === 'speed') {
                $linked = self::linkedSpeed($w, (array) $ctx['binding'], $name);

                if ($linked !== null) {
                    $row['parameters'][$name] = $linked['value'];
                    $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => $linked['basis']];

                    continue;
                }

                $speed = Moto3DPlanningRules::allocation()['speeds_mps'][$rule['portion']][$rule['end']] ?? null;

                if (is_numeric($speed)) {
                    $row['seeds'][$name] = (float) $speed;
                    $row['allocated'] = [...($row['allocated'] ?? []), $name];
                    $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => 'Tốc độ chạy '.$speed.' m/s là tốc độ vào của một lượt chạy trọn (planning allocation speeds_mps.'.$rule['portion'].'.'.$rule['end'].', '.Moto3DPlanningRules::version().') — nguồn không ghi số.'];
                }
            } elseif ($from === 'action_progress') {
                $step = (array) $ctx['step'];
                $after = (int) $w['draft']['document']['output']['duration_ms'] - (int) $step['end_ms'];
                $moving = ($w['shot']['operating_end']['vehicle_motion'] ?? null) === 'moving';
                $row['parameters'] += [
                    'duration_ms' => (int) $native['duration_ms'],
                    'progress_from_ms' => (int) $native['progress_start_ms'],
                    'progress_to_ms' => (int) $native['progress_end_ms'],
                    'continue_ms' => (($native['completes'] ?? false) === true || $native['phase'] === 'finish') && $moving ? max(0, $after) : 0,
                ];
            } elseif ($from === 'ride_turn') {
                $turn = self::rideTurn($text, $w['group']['turns'][(string) ($native['source_action_id'] ?? $native['action_id'])] ?? null);
                $row['parameters'][$name] = $turn['deg'];
                $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => $turn['basis']];
            } elseif ($from === 'ride_ease') {
                $ease = self::rideEase($w, $native);

                if ($ease !== null) {
                    $row['parameters'] += $ease['parameters'];
                    $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/ease_to_mps", 'basis' => $ease['basis']];
                }
            }
        }
    }

    /**
     * @return ?array{path: list<list<float>>, normal: list<float>, basis: string} the path a tool runs on the top face of a part (the top of the box of its extent, in its frame; Moto3DFilmSet::facePath()), its front end the forward axis of the model; null when the model gives the part no extent
     */
    private static function partFace(array $w, string $partId, string $use, string $text): ?array
    {
        $box = self::localBox($w, $partId);

        if ($box === null) {
            return null;
        }

        $face = [
            'position' => [($box['min'][0] + $box['max'][0]) / 2, $box['max'][1], ($box['min'][2] + $box['max'][2]) / 2],
            'normal' => [0.0, 1.0, 0.0],
            'area' => ['axes' => ['x', 'z'], 'size_m' => [$box['max'][0] - $box['min'][0], $box['max'][2] - $box['min'][2]]],
        ];
        $forward = strtolower((string) ($w['model_coordinate']['forward'] ?? '+z'));

        return Moto3DFilmSet::facePath($face, 1.0, $use, $text, $forward, 'part:'.$partId);
    }

    /**
     * @param  array{path: list<list<float>>}  $face
     * @return ?array{0: list<float>, 1: list<float>} the two ends of the material on the face, in the frame of the face; null when the material has no size
     */
    private static function materialSeat(array $w, array $face, string $material): ?array
    {
        $resource = $w['resources'][$material] ?? null;
        $size = is_array($resource) ? (Moto3DPropCatalog::prop((string) $resource['prop_id'])['size_m'] ?? null) : null;
        $path = $face['path'];

        if (! is_array($size) || count($path) < 2) {
            return null;
        }

        $root = $path[0];
        $fan = count($path) > 2 && $path[2] === $root;
        $ends = $fan ? array_values(array_filter($path, static fn (array $point): bool => $point !== $root)) : [$path[count($path) - 1]];
        $middle = [array_sum(array_column($ends, 0)) / count($ends), 0.0, array_sum(array_column($ends, 2)) / count($ends)];
        $offAxis = static fn (array $end): float => abs(($end[0] - $root[0]) * ($middle[2] - $root[2]) - ($end[2] - $root[2]) * ($middle[0] - $root[0]));
        usort($ends, static fn (array $a, array $b): int => $offAxis($a) <=> $offAxis($b));
        $end = $ends[0];
        $length = hypot($end[0] - $root[0], $end[2] - $root[2]);
        $half = min($length, (float) $size[0] * (float) ($resource['scale'] ?? 1.0)) / 2;
        $mid = [($root[0] + $end[0]) / 2, $root[1], ($root[2] + $end[2]) / 2];
        $dir = $length > 1e-9 ? [($end[0] - $root[0]) / $length, 0.0, ($end[2] - $root[2]) / $length] : [1.0, 0.0, 0.0];

        return [
            array_map([self::class, 'r6'], [$mid[0] - $dir[0] * $half, $mid[1], $mid[2] - $dir[2] * $half]),
            array_map([self::class, 'r6'], [$mid[0] + $dir[0] * $half, $mid[1], $mid[2] + $dir[2] * $half]),
        ];
    }

    /**
     * @param  ?array{side: string, basis: string}  $group  the side the group of shots the ride carries the vehicle through takes for an arc whose text names none (rideGroup() turns), null for none
     * @return array{deg: float, basis: string, side: ?string, named: bool} the turn of a ride over its whole action (ride_paths of the film set rules); side null for a straight ride
     */
    public static function rideTurn(string $text, ?array $group = null): array
    {
        $rules = (array) (Moto3DFilmSet::rules()['ride_paths'] ?? []);
        $words = preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (array_intersect($words, (array) ($rules['arc_words'] ?? [])) === []) {
            return ['deg' => 0.0, 'basis' => 'Câu nguồn không nêu cung hay khúc cua: chạy thẳng theo hướng xe (ride_paths, '.Moto3DFilmSet::VERSION.').', 'side' => null, 'named' => false];
        }

        $side = (string) ($rules['default_side'] ?? 'left');
        $named = false;

        foreach ((array) ($rules['side_words'] ?? []) as $name => $list) {
            if (array_intersect($words, (array) $list) !== []) {
                $side = (string) $name;
                $named = true;
            }
        }

        $grouped = ! $named && is_array($group) && in_array($group['side'] ?? null, ['left', 'right'], true);
        $side = $grouped ? (string) $group['side'] : $side;
        $deg = (float) ($rules['arc_turn_deg'] ?? 0) * ($side === 'right' ? -1 : 1);
        $why = match (true) {
            $named => ' theo câu nguồn',
            $grouped => ' ('.$group['basis'].')',
            default => ' (nguồn không nêu bên; mặc định của luật)',
        };

        return ['deg' => $deg, 'basis' => 'Câu nguồn nêu một cung: cả action quay '.abs($deg).'° về bên '.($side === 'right' ? 'phải' : 'trái').$why.' (ride_paths, '.Moto3DFilmSet::VERSION.').', 'side' => $side, 'named' => $named];
    }

    /**
     * @param  array<string, mixed>  $native  the action of the binding
     * @return ?array{parameters: array{ease_from_ms: int, ease_to_ms: int, ease_to_mps: float}, basis: string} the ease of the group for the ride of this action (rideGroup() eases, with the speed Video3DShotService::groupFrom() adds): the same profile of the action clock in every shot the action plays; null for a ride the group does not ease, which keeps its speed
     */
    private static function rideEase(array $w, array $native): ?array
    {
        $ease = $w['group']['eases'][(string) ($native['source_action_id'] ?? $native['action_id'] ?? '')] ?? null;

        if (! is_array($ease) || ! is_numeric($ease['to_mps'] ?? null) || ! is_numeric($ease['from_ms'] ?? null) || ! is_numeric($ease['to_ms'] ?? null)) {
            return null;
        }

        $speed = round((float) $ease['to_mps'], 4);
        $from = (int) $ease['from_ms'];
        $to = (int) $ease['to_ms'];

        return [
            'parameters' => ['ease_from_ms' => $from, 'ease_to_ms' => $to, 'ease_to_mps' => $speed],
            'basis' => "Xe giảm tốc đều theo đồng hồ action từ mốc {$from} ms tới mốc {$to} ms (cuối {$ease['shot_id']}, gồm đoạn chạy tiếp sau action) về {$speed} m/s, cùng một hồ sơ ở mọi shot action chạy qua: {$ease['into']} mở khi xe vẫn đang chạy tiếp trong cùng bối cảnh và vào ở tốc độ đó ({$ease['basis']}) — cắt cảnh không làm xe dừng hay nhảy tốc độ; giảm đều suốt action là cách giảm nhẹ nhất (ride_through 2, ".Moto3DBehaviorCatalog::version(Moto3DBehaviorCatalog::filmSha256()).').',
        ];
    }

    /**
     * @param  array<string, mixed>  $native  an action of a shot of the handoff
     * @return string the words of the action a recipe reads (a ride reads its turn from them): its operation, start and end conditions and result
     */
    public static function actionText(array $native): string
    {
        return implode(' ', array_filter([(string) ($native['operation'] ?? ''), (string) ($native['start_condition'] ?? ''), (string) ($native['end_condition'] ?? ''), (string) ($native['result'] ?? '')]));
    }

    /**
     * @param  string  $shotId  the shot being planned
     * @param  list<array<string, mixed>>  $shots  the shots of the handoff (Video3DSourceService::forExecution() shot) of the run of one set around it, in film order
     * @return ?array{shots: list<string>, first: string, turns: array<string, array{side: string, deg: float, basis: string}>, headings: ?array{values: list<float>, deviation_deg: float, tolerance_deg: float, holds: bool, views: list<array<string, mixed>>, basis: string}, eases: array<string, array{from_ms: int, to_ms: int, shot_id: string, into: string}>} headings for the first shot only; null when the shot is in no group (no vehicle is carried across a cut into or out of it)
     */
    public static function rideGroup(string $shotId, array $shots): ?array
    {
        $shots = array_values(array_filter($shots, static fn (mixed $shot): bool => is_array($shot) && is_string($shot['id'] ?? null)));
        $at = array_search($shotId, array_column($shots, 'id'), true);

        if ($at === false) {
            return null;
        }

        $carries = static function (array $before, array $after): array {
            if (($after['transition_in']['from_shot'] ?? null) !== $before['id'] || in_array($after['transition_in']['kind'] ?? null, Moto3DFilmShotSource::STATE_BREAKS, true)
                || ($after['uses'][0]['location'] ?? null) === null || ($after['uses'][0]['location'] ?? null) !== ($before['uses'][0]['location'] ?? null)) {
                return ['carries' => false, 'continues' => false, 'moving' => false];
            }

            $moves = static fn (array $shot): array => array_values(array_map(static fn (array $action): string => (string) $action['source_action_id'], array_filter((array) ($shot['actions'] ?? []), static fn (mixed $action): bool => is_array($action) && is_string($action['source_action_id'] ?? null) && in_array('vehicle', (array) ($action['subject_refs'] ?? []), true))));
            $continues = array_intersect($moves($before), $moves($after)) !== [];
            $moving = Moto3DFilmShotSource::opensMoving($after, (string) $before['id'], $before);

            return ['carries' => $continues || $moving, 'continues' => $continues, 'moving' => $moving];
        };
        $first = $at;
        $last = $at;

        while ($first > 0 && $carries($shots[$first - 1], $shots[$first])['carries']) {
            $first--;
        }

        while ($last < count($shots) - 1 && $carries($shots[$last], $shots[$last + 1])['carries']) {
            $last++;
        }

        if ($first === $last) {
            return null;
        }

        $group = array_slice($shots, $first, $last - $first + 1);
        $arcs = [];
        $eases = [];

        foreach ($group as $k => $shot) {
            $later = $group[$k + 1] ?? null;
            $link = $later === null ? null : $carries($shot, $later);

            if ($link === null || ! $link['moving'] || $link['continues']) {
                continue;
            }

            foreach ((array) ($shot['actions'] ?? []) as $action) {
                if (is_array($action) && ($action['operation'] ?? null) === 'ride_through' && (int) ($action['progress_end_ms'] ?? 0) >= (int) ($action['duration_ms'] ?? PHP_INT_MAX)) {
                    $tail = max(0, (int) ($shot['timeline']['duration_ms'] ?? 0) - (int) ($action['end_ms'] ?? 0));
                    $eases[(string) $action['source_action_id']] = ['from_ms' => 0, 'to_ms' => (int) $action['progress_end_ms'] + $tail, 'shot_id' => (string) $shot['id'], 'into' => (string) $later['id']];
                }
            }
        }

        foreach ($group as $shot) {
            foreach ((array) ($shot['actions'] ?? []) as $action) {
                if (is_array($action) && ($action['operation'] ?? null) === 'ride_through' && ! isset($arcs[(string) $action['source_action_id']])) {
                    $turn = self::rideTurn(self::actionText($action));

                    if ($turn['side'] !== null) {
                        $arcs[(string) $action['source_action_id']] = ['magnitude' => abs($turn['deg']), 'free' => ! $turn['named'], 'side' => $turn['side']];
                    }
                }
            }
        }

        $rules = (array) (Moto3DFilmSet::rules()['subject_views'] ?? []);
        $views = [];
        $towards = [];

        foreach ($group as $k => $shot) {
            $registry = array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'));
            $views[(string) $shot['id']] = Moto3DFilmSet::subjectView($shot, $registry);
            $later = $group[$k + 1] ?? null;
            $here = self::registryZoneCentre($registry, $shot);
            $there = $later === null ? null : self::registryZoneCentre($registry, $later);

            if ($here !== null && $there !== null && hypot($there[0] - $here[0], $there[2] - $here[2]) > 1e-6) {
                $towards[(string) $shot['id']] = ['azimuth' => Moto3DCoordinates::directionToAzimuth([$there[0] - $here[0], 0.0, $there[2] - $here[2]]), 'to' => (string) $later['id']];
            }
        }

        $free = array_keys(array_filter($arcs, static fn (array $arc): bool => $arc['free']));
        $options = [[]];

        foreach (array_slice($free, 0, self::GROUP_FREE_ARCS) as $id) {
            $options = array_merge(...array_map(static fn (array $option): array => [$option + [$id => $arcs[$id]['side']], $option + [$id => $arcs[$id]['side'] === 'left' ? 'right' : 'left']], $options));
        }

        $best = null;

        foreach ($options as $option) {
            $sides = array_map(static fn (array $arc): string => $arc['side'], $arcs);
            $sides = array_replace($sides, $option);
            $offsets = self::groupOffsets($group, $arcs, $sides);
            $solved = self::groupHeadings($offsets, $views, $towards);
            $changed = count(array_filter($option, static fn (string $side, string $id): bool => $side !== $arcs[$id]['side'], ARRAY_FILTER_USE_BOTH));
            $rank = [$solved === null || $solved['holds'] ? 0 : 1, $changed, $solved['deviation_deg'] ?? 0.0];

            if ($best === null || $rank < $best['rank']) {
                $best = ['rank' => $rank, 'sides' => $sides, 'solved' => $solved];
            }
        }

        $named = array_filter($views);
        $turns = [];

        foreach ($arcs as $id => $arc) {
            $side = $best['sides'][$id];
            $basis = ! $arc['free'] ? 'theo câu nguồn' : ($side === $arc['side'] ? 'mặc định của luật; nhóm '.implode(', ', array_column($group, 'id')).' giữ được góc nhìn của mọi shot với bên này' : 'nhóm '.implode(', ', array_column($group, 'id')).' chạy liền một chuyến: bên mặc định không giữ được góc nhìn nguồn ghi ở '.implode(', ', array_keys($named)).', bên này giữ được');
            $turns[$id] = ['side' => $side, 'deg' => $arc['magnitude'] * ($side === 'right' ? -1 : 1), 'basis' => $basis];
        }

        $headings = null;

        if ($best['solved'] !== null) {
            $solved = $best['solved'];
            $tolerances = array_map(static fn (array $view): float => (float) $view['tolerance_deg'], $named);
            $allowed = count(array_unique($tolerances)) === 1 ? reset($tolerances).'°' : implode(', ', array_map(static fn (string $id, float $tolerance): string => "{$id} {$tolerance}°", array_keys($tolerances), $tolerances));
            $headings = $solved + ['tolerance_deg' => $tolerances === [] ? (float) ($rules['tolerance_deg'] ?? 30) : min($tolerances), 'basis' => 'Hướng mở của '.$group[0]['id'].' lấy theo cả nhóm '.implode(', ', array_column($group, 'id')).' (xe chạy liền qua các cut, hướng là hàm của đồng hồ action): góc nhìn nguồn ghi ở '.implode(', ', array_map(static fn (string $id, array $view): string => "{$id} ({$view['view']}, camera ở phương vị {$view['camera_azimuth_deg']}°)", array_keys($named), $named)).' giữ ở lúc mở và lúc đóng mỗi shot, lệch lớn nhất '.$solved['deviation_deg'].'° (cho phép '.$allowed.'; subject_views, '.Moto3DFilmSet::VERSION.').'];
        }

        return [
            'shots' => array_values(array_column($group, 'id')),
            'first' => (string) $group[0]['id'],
            'turns' => $turns,
            'headings' => $at === $first ? $headings : null,
            'eases' => $eases,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $group  the shots of a group, in film order
     * @param  array<string, array{magnitude: float}>  $arcs  the arcs of the rides of the group by source action
     * @param  array<string, string>  $sides  the side each arc turns to
     * @return array<string, array{open: float, close: float}> by shot, how far the heading of the vehicle has turned from the opening of the first shot at the opening and the closing of each shot (a ride turns evenly over its whole action; after it the heading holds)
     */
    private static function groupOffsets(array $group, array $arcs, array $sides): array
    {
        $done = 0.0;
        $offsets = [];

        foreach ($group as $shot) {
            $open = null;
            $close = null;

            foreach ((array) ($shot['actions'] ?? []) as $action) {
                $id = is_array($action) ? (string) ($action['source_action_id'] ?? '') : '';

                if (! isset($arcs[$id]) || ($action['operation'] ?? null) !== 'ride_through') {
                    continue;
                }

                $turn = $arcs[$id]['magnitude'] * ($sides[$id] === 'right' ? -1 : 1);
                $duration = max(1, (int) ($action['duration_ms'] ?? 1));
                $open ??= $done + $turn * min($duration, (int) ($action['progress_start_ms'] ?? 0)) / $duration;
                $close = $done + $turn * min($duration, (int) ($action['progress_end_ms'] ?? 0)) / $duration;

                if ((int) ($action['progress_end_ms'] ?? 0) >= $duration) {
                    $done += $turn;
                }
            }

            $offsets[(string) $shot['id']] = ['open' => $open ?? $done, 'close' => $close ?? $done];
        }

        return $offsets;
    }

    /**
     * @param  list<array<string, mixed>>  $registry  the film-set registry of a shot
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @return ?list<float> the centre of the zone of the set the shot opens in (uses[0] location and zone), null when the registry does not place it
     */
    private static function registryZoneCentre(array $registry, array $shot): ?array
    {
        $ref = 'zone:'.($shot['uses'][0]['location'] ?? '').'/'.($shot['uses'][0]['zone'] ?? '');

        foreach ($registry as $row) {
            if (($row['semantic_ref'] ?? null) === $ref && Moto3DStructure::vec3($row['transform']['position'] ?? null)) {
                return array_map('floatval', array_values($row['transform']['position']));
            }
        }

        return null;
    }

    /**
     * @param  array<string, array{open: float, close: float}>  $offsets  groupOffsets()
     * @param  array<string, ?array<string, mixed>>  $views  the view of each shot (Moto3DFilmSet::subjectView()), null for none
     * @param  array<string, array{azimuth: float, to: string}>  $towards  by shot whose next shot of the group opens in another zone of the set, the azimuth from the centre of its zone to the centre of that zone
     * @return ?array{values: list<float>, deviation_deg: float, holds: bool, views: list<array<string, mixed>>} the headings the first shot may open with, best first: a heading holds when every view is within its tolerance at the opening and the closing of its shot and every shot that hands the vehicle into another zone rides toward it (the chord of an even turn, the mean of its opening and closing headings, less than 90° from the azimuth to that zone); null when no shot of the group names a view
     */
    private static function groupHeadings(array $offsets, array $views, array $towards = []): ?array
    {
        $pairs = [];

        foreach ($views as $id => $view) {
            if (is_array($view)) {
                foreach (['open', 'close'] as $end) {
                    $pairs[] = ['offset' => $offsets[$id][$end], 'headings' => array_map('floatval', (array) $view['headings']), 'tolerance' => (float) $view['tolerance_deg']];
                }
            }
        }

        if ($pairs === []) {
            return null;
        }

        $angle = static fn (float $a, float $b): float => abs(fmod(fmod($a - $b, 360.0) + 540.0, 360.0) - 180.0);
        $scored = [];

        for ($h = 0.0; $h < 360.0 - 1e-9; $h += self::HEADING_STEP_DEG) {
            $worst = 0.0;
            $holds = true;
            $toward = true;

            foreach ($pairs as $pair) {
                $off = min(array_map(static fn (float $deg): float => $angle($h + $pair['offset'], $deg), $pair['headings']));
                $worst = max($worst, $off);
                $holds = $holds && $off <= $pair['tolerance'] + 1e-9;
            }

            foreach ($towards as $id => $row) {
                $toward = $toward && $angle($h + ($offsets[$id]['open'] + $offsets[$id]['close']) / 2, (float) $row['azimuth']) < 90.0;
            }

            $scored[] = ['heading' => round($h, 4), 'deviation' => round($worst, 4), 'holds' => $holds && $toward, 'toward' => $toward];
        }

        usort($scored, static fn (array $a, array $b): int => [! $a['toward'], $a['deviation'], $a['heading']] <=> [! $b['toward'], $b['deviation'], $b['heading']]);
        $holding = array_values(array_filter($scored, static fn (array $row): bool => $row['holds']));

        if ($holding === []) {
            return ['values' => [$scored[0]['heading']], 'deviation_deg' => $scored[0]['deviation'], 'holds' => false, 'views' => array_values(array_filter($views))];
        }

        $picked = [];

        foreach ($holding as $row) {
            if (count($picked) >= self::GROUP_HEADINGS) {
                break;
            }

            if (array_filter($picked, static fn (float $heading): bool => abs(fmod(fmod($heading - $row['heading'], 360.0) + 540.0, 360.0) - 180.0) < self::GROUP_HEADING_SPREAD_DEG - 1e-9) === []) {
                $picked[] = $row['heading'];
            }
        }

        return ['values' => $picked, 'deviation_deg' => $holding[0]['deviation'], 'holds' => true, 'views' => array_values(array_filter($views))];
    }

    /**
     * @return array<string, mixed> what the sources say of a step and its actor, in the vocabulary of the rules (Moto3DPlanningRules::read())
     */
    private static function situation(array $w, array $step, string $actor): array
    {
        $work = [];

        foreach (self::workItems($w, $step) as $item) {
            $parts = self::workParts($item['item']);
            $status = self::workStatus($w, (string) ($item['item']['id'] ?? ''));
            $work[] = ['operation' => (string) ($item['item']['operation'] ?? ''), 'part_kinds' => array_values(array_map(static fn (string $part): string => $w['kinds'][$part] ?? '', $parts)), 'start_status' => $status['start'], 'end_status' => $status['end']];
        }

        $supportsAt = function (array $refs) use ($w): array {
            $found = [];

            foreach ($refs as $ref) {
                foreach ($w['objects'] as $object) {
                    if ($object['support_kind'] !== null && $object['support_kind'] === $ref) {
                        $found[$ref] = true;
                    }
                }
            }

            return array_keys($found);
        };
        $starts = $supportsAt($w['starts']);
        $ends = $supportsAt($w['ends']);
        $gone = array_values(array_diff($starts, $ends));
        $config = (array) ($w['shot']['configurations'] ?? []);
        $changed = [];
        $startConfig = [];

        foreach ((array) ($config['start'] ?? []) as $id) {
            if (is_string($id)) {
                $startConfig[explode('-', $id)[0]] = $id;
            }
        }

        foreach ((array) ($config['end'] ?? []) as $id) {
            $part = is_string($id) ? explode('-', $id)[0] : null;

            if ($part !== null && ($startConfig[$part] ?? null) !== $id) {
                foreach ((array) ($w['model_parts'][$part]['joints'] ?? []) as $joint) {
                    if (is_array($joint) && is_string($joint['role'] ?? null)) {
                        $changed[] = $joint['role'];
                    }
                }
            }
        }

        $moving = in_array('moving', [$w['shot']['operating_start']['vehicle_motion'] ?? null, $w['shot']['operating_end']['vehicle_motion'] ?? null], true);

        return [
            'actor' => $actor === 'vehicle' ? 'vehicle' : 'person',
            'work' => $work,
            'set_kinds' => array_values(array_unique(array_column($w['objects'], 'kind'))),
            'vehicle_motion' => ['start' => $w['shot']['operating_start']['vehicle_motion'] ?? null, 'end' => $w['shot']['operating_end']['vehicle_motion'] ?? null],
            'support_change' => $gone === [] ? null : ($ends === [] ? 'removed' : 'transfer'),
            'support_by_actor' => $actor !== 'vehicle' && in_array($actor, [...$w['starts'], ...$w['ends']], true),
            'configuration_change' => array_values(array_unique($changed)),
            'rider' => $actor !== 'vehicle' && (in_array($actor, [...$w['starts'], ...$w['ends']], true) || $moving),
        ];
    }

    /**
     * @return list<array{item: array<string, mixed>, index: int}> the work items of the scene whose events are events of the step, in the order of the scene
     */
    private static function workItems(array $w, array $step): array
    {
        $events = array_values(array_map('strval', (array) ($step['event_ids'] ?? [])));
        $found = [];

        foreach (array_values((array) ($w['scene']['work'] ?? [])) as $index => $item) {
            if (is_array($item) && array_intersect($events, array_map(static fn (mixed $event): string => is_array($event) ? (string) ($event['id'] ?? '') : (string) $event, (array) ($item['events'] ?? []))) !== []) {
                $found[] = ['item' => $item, 'index' => $index];
            }
        }

        return $found;
    }

    /** @return list<string> the part of a work item, then the parts it works with */
    private static function workParts(array $item): array
    {
        return array_values(array_unique(array_filter([(string) ($item['part'] ?? ''), ...array_map('strval', (array) ($item['with'] ?? []))], static fn (string $part): bool => $part !== '')));
    }

    /** @return array{start: ?string, end: ?string} the statuses of the part of a work item as the shot's own work items give them, null when the shot does not carry the item */
    private static function workStatus(array $w, string $itemId): array
    {
        foreach ((array) ($w['shot']['work_items'] ?? []) as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $itemId) {
                $first = (array) (((array) ($item['parts'] ?? []))[0] ?? []);

                return ['start' => is_string($first['start_status'] ?? null) ? $first['start_status'] : null, 'end' => is_string($first['end_status'] ?? null) ? $first['end_status'] : null];
            }
        }

        return ['start' => null, 'end' => null];
    }

    /**
     * @param  array<string, mixed>  $behavior  the library entry
     * @param  array<string, list<array<string, mixed>>>  $roles  the role options of the rules
     */
    private static function roles(array &$w, array &$row, array $behavior, array $roles, array $ctx): void
    {
        $order = [];

        foreach ($roles as $role => $options) {
            $first = (array) ($options[0] ?? []);
            $order[] = [$role, ($first['from'] ?? '') === 'prop' && ! isset($first['when_kind']) ? 0 : 1];
        }

        usort($order, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $pending = array_column($order, 0);
        $hints = [];

        for ($round = 0; $pending !== [] && $round <= count($roles); $round++) {
            $left = [];

            foreach ($pending as $role) {
                $outcome = self::role($w, $row, (string) $role, (array) $roles[$role], $behavior, $ctx);

                if ($outcome === 'wait') {
                    $left[] = $role;

                    continue;
                }

                if (is_array($outcome) && isset($outcome['hint'])) {
                    $hints[$outcome['resource']] = $outcome['hint'];
                }
            }

            $pending = $left;
        }

        foreach ($pending as $role) {
            $row['problems'][] = self::problem('planner.role_missing', "Bước {$row['step_id']} của {$row['actor']}: vai {$role} của {$row['behavior_id']} cần một vai khác chưa có — không gán được.", $ctx['about'] + ['expected' => $role]);
        }

        foreach ($hints as $id => $hint) {
            if (isset($w['resources'][$id]) && $w['resources'][$id]['parent_at_start'] === 'world') {
                $w['resources'][$id]['parent_at_start'] = self::hint($row, $hint);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $options  the ways the rules give to fill the role, tried in order
     * @return string|array<string, mixed>|null 'wait' when an option needs a role not resolved yet; else null, or the resource and parent hint of a prop it created
     */
    private static function role(array &$w, array &$row, string $role, array $options, array $behavior, array $ctx): string|array|null
    {
        $required = (bool) ($behavior['objects'][$role]['required'] ?? false);
        $optional = true;
        $reasons = [];

        foreach ($options as $option) {
            $optional = $optional && ($option['optional'] ?? false) === true;

            foreach ((array) ($option['when_kind'] ?? []) as $other => $kind) {
                if (! array_key_exists($other, $row['objects']) && ! self::settled($row, (string) $other)) {
                    return 'wait';
                }

                $ref = (string) ($row['objects'][$other] ?? '');

                if (($ref === 'vehicle' ? 'vehicle' : explode(':', $ref)[0]) !== $kind) {
                    continue 2;
                }
            }

            foreach (['of', 'with_role'] as $dependency) {
                $other = $option[$dependency] ?? null;

                if (is_string($other) && isset($behavior['objects'][$other]) && ! array_key_exists($other, $row['objects']) && ! self::settled($row, $other)) {
                    return 'wait';
                }
            }

            $start = (string) ($option['start'] ?? '');

            if (str_contains($start, ':')) {
                $other = explode(':', $start, 2)[1];

                if (isset($behavior['objects'][$other]) && ! array_key_exists($other, $row['objects']) && ! self::settled($row, $other) && ($option['from'] ?? '') !== 'prop') {
                    return 'wait';
                }
            }

            $found = self::resolve($w, $row, $role, $option, $behavior, $ctx);

            if ($found['status'] === 'ok') {
                $row['objects'][$role] = $found['ref'];
                $row['evidence'] = [...$row['evidence'], ...$found['evidence']];

                if (isset($found['unplaced']) && ! isset($w['components'][$found['unplaced']['id']]) && ! self::placeUnplaced($w, $found['unplaced'])) {
                    $w['unplaced'][$found['unplaced']['id']] = $found['unplaced'];
                }

                $row['settled'][$role] = true;

                return isset($found['resource']) ? ['resource' => $found['resource'], 'hint' => $found['hint']] : null;
            }

            if ($found['status'] === 'ambiguous') {
                $row['settled'][$role] = true;
                $row['problems'][] = self::problem('planner.ambiguous_binding', "Bước {$row['step_id']} của {$row['actor']}: vai {$role} của {$row['behavior_id']} có nhiều ứng viên ngang nhau (".implode(', ', $found['candidates']).') — không chọn bừa.', $ctx['about'] + ['expected' => $role, 'actual' => $found['candidates']]);

                return null;
            }

            $reasons[] = $found['why'];
        }

        $row['settled'][$role] = true;

        if ($required && ! $optional) {
            $row['problems'][] = self::problem('planner.role_missing', "Bước {$row['step_id']} của {$row['actor']}: không nguồn nào cho vai {$role} của {$row['behavior_id']} (".implode('; ', array_filter($reasons)).').', $ctx['about'] + ['expected' => $role]);
        }

        return null;
    }

    /** @return bool whether a role was already tried (resolved, ambiguous or left empty) */
    private static function settled(array $row, string $role): bool
    {
        return isset($row['settled'][$role]);
    }

    /**
     * @param  array<string, mixed>  $option  one way to fill a role (from: prop, set_object, set_joint, seat_support, character_named, vehicle_named, vehicle, vehicle_if, light, work_part, work_connection, camera_part_connection, joint_child_part, frame_point, support, rider_point, subject_point, gear, worn, earlier_resource, earlier_support, earlier_destination, part_kind, joint_part, part_connection)
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string, resource?: string, hint?: string, unplaced?: array<string, mixed>}
     */
    private static function resolve(array &$w, array &$row, string $role, array $option, array $behavior, array $ctx): array
    {
        $clause = (string) $ctx['clause'];
        $actor = (string) $ctx['actor'];
        $missing = static fn (string $why): array => ['status' => 'missing', 'why' => $why];

        switch ((string) ($option['from'] ?? '')) {
            case 'prop':
                $allowed = (array) ($behavior['objects'][$role]['prop_ids'] ?? []);
                $props = array_filter((array) ($option['props'] ?? []), static fn (mixed $words, string $id): bool => $allowed === [] || in_array($id, $allowed, true), ARRAY_FILTER_USE_BOTH);
                $named = self::outermost(Moto3DPlanningRules::named($clause, $props));
                $worded = array_values(array_filter($named, static fn (array $one): bool => $one['word'] !== null));
                $chosen = $worded !== [] ? $worded : $named;

                if ($chosen === []) {
                    return $missing("câu không nêu đạo cụ nào cho vai {$role}");
                }

                if (count(array_unique(array_column($chosen, 'prop_id'))) > 1 && $worded === []) {
                    return ['status' => 'ambiguous', 'candidates' => array_column($chosen, 'prop_id')];
                }

                $propId = $chosen[0]['prop_id'];

                if (count(array_unique(array_column($worded, 'prop_id'))) > 1) {
                    return ['status' => 'ambiguous', 'candidates' => array_values(array_unique(array_column($worded, 'prop_id')))];
                }

                return self::prop($w, $row, $propId, (string) ($option['start'] ?? ''), $ctx);

            case 'earlier_resource':
                $named = Moto3DPlanningRules::named($clause, array_filter((array) ($option['props'] ?? []), static fn (mixed $words, string $id): bool => isset($w['resources']['tool:'.$id]), ARRAY_FILTER_USE_BOTH));
                $named = array_values(array_filter($named, static fn (array $one): bool => $one['word'] !== null));

                return $named === [] ? $missing('không có đạo cụ nào của bước trước mà câu nêu') : ['status' => 'ok', 'ref' => 'tool:'.$named[0]['prop_id'], 'evidence' => []];

            case 'set_object':
                return self::setObject($w, $row, $option, $clause);

            case 'set_joint':
                $candidates = self::narrowNamed($w, array_values(array_filter($w['components'], static fn (array $item): bool => isset(Moto3DPropCatalog::component((string) $item['type'])['joints'][$option['joint'] ?? '']))), $clause);

                if ($candidates === []) {
                    $doors = array_values(array_filter((array) ($w['location']['set_design']['architecture'] ?? []), static fn (mixed $item): bool => is_array($item) && ($item['kind'] ?? null) === 'door'));

                    return $missing('bối cảnh không có thành phần nào có khớp '.($option['joint'] ?? '').($doors === [] ? '' : '; cửa '.implode(', ', array_map(static fn (array $door): string => "{$door['id']} ({$door['name']}: ".json_encode($door['position'] ?? null, JSON_UNESCAPED_UNICODE).')', $doors)).' của địa điểm chỉ có vị trí bằng chữ, không có footprint, chiều cao và phía bản lề nên không dựng được cửa có khớp — cần bổ sung các số đó ở hồ sơ địa điểm'));
                }

                if (count($candidates) !== 1) {
                    return ['status' => 'ambiguous', 'candidates' => array_map(static fn (array $item): string => 'object:'.$item['id'], $candidates)];
                }

                return ['status' => 'ok', 'ref' => 'object:'.$candidates[0]['id'], 'evidence' => self::objectEvidence($w, (string) $candidates[0]['id'])];

            case 'seat_support':
                return self::seatSupport($w, $row, $option, $clause);

            case 'character_named':
                preg_match_all('/\bCH[0-9]{2,3}\b/i', $clause, $found);
                $others = array_values(array_filter(array_unique(array_map('strtoupper', $found[0] ?? [])), static fn (string $id): bool => $id !== strtoupper($actor) && in_array($id, (array) $w['draft']['context']['characters'], true)));

                return $others === [] ? $missing('câu không nêu người nào khác') : ['status' => 'ok', 'ref' => 'character:'.$others[0], 'evidence' => []];

            case 'vehicle_named':
                foreach ((array) ($option['words'] ?? []) as $word) {
                    if (Moto3DPlanningRules::find('\b'.preg_quote((string) $word, '/').'\b', $clause) !== null) {
                        return ['status' => 'ok', 'ref' => 'vehicle', 'evidence' => []];
                    }
                }

                return $missing('câu không nêu xe');

            case 'vehicle':
                return ['status' => 'ok', 'ref' => 'vehicle', 'evidence' => []];

            case 'vehicle_if':
                $engine = self::engine($w);
                $ok = ($option['engine'] ?? null) === 'turned_on' ? ! $engine['start'] && $engine['end'] : $engine['end'];

                return $ok ? ['status' => 'ok', 'ref' => 'vehicle', 'evidence' => [['source' => 'shot', 'pointer' => self::shotPointer($w).'/operating_end/engine/state', 'value' => $w['shot']['operating_end']['engine']['state'] ?? null]]] : $missing('máy không nổ trong shot');

            case 'light':
                $lights = self::lights($w, (string) ($option['which'] ?? 'on_end'));
                $part = $lights[(int) ($option['index'] ?? 0)] ?? null;

                return $part === null ? $missing('không có đèn') : ['status' => 'ok', 'ref' => 'part:'.$part['part'], 'evidence' => [['source' => 'shot', 'pointer' => self::shotPointer($w)."/operating_end/lights/{$part['index']}/light_id", 'value' => $part['light_id']]]];

            case 'work_part':
                $parts = [];
                $evidence = [];

                foreach (self::workItems($w, (array) $ctx['step']) as $item) {
                    foreach (self::workParts($item['item']) as $k => $part) {
                        $parts[] = $part;
                        $evidence[$part] = ['source' => 'work_item', 'pointer' => '/scenes/'.($w['scene']['id'] ?? '').'/work/'.$item['index'].($k === 0 ? '/part' : '/with/'.($k - 1)), 'value' => $part];
                    }
                }

                $parts = array_values(array_unique($parts));
                $part = $parts[(int) ($option['index'] ?? 0)] ?? null;

                if ($part === null || ! isset($w['model_parts'][$part])) {
                    return $missing($part === null ? 'công việc của sự kiện không có part này' : "mô hình 3D không có part {$part}");
                }

                return ['status' => 'ok', 'ref' => 'part:'.$part, 'evidence' => [$evidence[$part]]];

            case 'work_connection':
                $of = is_string($option['of'] ?? null) ? (string) ($row['objects'][$option['of']] ?? '') : null;
                $part = $of !== null ? (str_starts_with($of, 'part:') ? substr($of, 5) : null) : self::firstWorkPart($w, (array) $ctx['step']);

                if ($part === null) {
                    return $missing('không có part để tìm mối nối');
                }

                return self::connectionPoint($w, $part, self::workParent($w, (array) $ctx['step'], $part), (string) ($option['frame'] ?? 'vehicle'));

            case 'camera_part_connection':
                $part = $w['shot']['camera']['target_part'] ?? null;

                if (! is_string($part) || ! isset($w['model_parts'][$part])) {
                    return $missing('camera của shot không nhắm part nào');
                }

                $found = self::connectionPoint($w, $part, null, 'vehicle', (array) ($option['kinds'] ?? []));

                if ($found['status'] === 'ok') {
                    $found['evidence'][] = ['source' => 'shot', 'pointer' => self::shotPointer($w).'/camera/target_part', 'value' => $part];
                }

                return $found;

            case 'joint_child_part':
                $point = (string) ($row['objects'][$option['of'] ?? ''] ?? '');
                $connection = self::connectionOfPoint($w, $point);

                if (is_string($option['with_role'] ?? null) && ! isset($row['objects'][$option['with_role']])) {
                    return $missing('không cần khi không có vai '.$option['with_role']);
                }

                $child = $connection === null ? null : (string) (((array) ($connection['row']['between'] ?? []))[1] ?? '');

                return $child === null || $child === '' || ! isset($w['model_parts'][$child]) ? $missing('mối nối không có part con') : ['status' => 'ok', 'ref' => 'part:'.$child, 'evidence' => [['source' => 'design', 'pointer' => "/connections/{$connection['index']}/between/1", 'value' => $child]]];

            case 'frame_point':
                $frames = array_values(array_filter(array_keys($w['kinds']), static fn (string $part): bool => $w['kinds'][$part] === 'frame'));

                if (count($frames) !== 1) {
                    return count($frames) > 1 ? ['status' => 'ambiguous', 'candidates' => $frames] : $missing('thiết kế không có part khung');
                }

                $names = array_keys((array) ($w['design_parts'][$frames[0]]['points'] ?? []));
                $name = $names[(int) ($option['index'] ?? 0)] ?? null;
                $id = $name === null ? null : 'point:'.$frames[0].'_'.$name;

                return $id === null || ! isset($w['points'][$id]) ? $missing('khung không có đủ điểm cầm') : ['status' => 'ok', 'ref' => $id, 'evidence' => [['source' => 'design', 'pointer' => '/parts/'.$frames[0].'/points/'.$name, 'value' => $name]]];

            case 'support':
                return self::support($w, (string) ($option['when'] ?? 'start_not_end'));

            case 'rider_point':
                return self::riderPoint($w, (string) ($option['kind'] ?? ''), is_string($option['side'] ?? null) ? $option['side'] : null);

            case 'subject_point':
                return self::subjectPoint($w, array_values(array_map('strval', (array) ($option['kinds'] ?? []))), $ctx);

            case 'gear':
                return self::gear($w, $row, (string) ($option['slot'] ?? ''), $ctx, false);

            case 'worn':
                return self::gear($w, $row, (string) ($option['slot'] ?? ''), $ctx, true);

            case 'earlier_support':
                $ref = (string) ($row['objects'][$option['of'] ?? ''] ?? '');

                foreach (array_reverse($w['rows']) as $earlier) {
                    if (in_array($ref, $earlier['objects'], true)) {
                        foreach (['support', 'to', 'mount'] as $place) {
                            if (is_string($earlier['objects'][$place] ?? null) && str_starts_with($earlier['objects'][$place], 'object:')) {
                                return ['status' => 'ok', 'ref' => $earlier['objects'][$place], 'evidence' => []];
                            }
                        }
                    }
                }

                $parent = $w['resources'][$ref]['parent_at_start'] ?? null;

                return is_string($parent) && str_starts_with($parent, 'object:') ? ['status' => 'ok', 'ref' => $parent, 'evidence' => []] : $missing('bước trước không đặt đạo cụ lên vật nào');

            case 'earlier_destination':
                foreach (array_reverse($w['rows']) as $earlier) {
                    if ($earlier['actor'] === $actor && $earlier['behavior_id'] === 'walk_to') {
                        $ref = (string) ($earlier['objects']['destination'] ?? '');
                        $object = $w['objects'][substr($ref, 7)] ?? null;

                        return str_starts_with($ref, 'object:') && $object !== null && in_array($object['kind'], (array) ($option['kinds'] ?? []), true) ? ['status' => 'ok', 'ref' => $ref, 'evidence' => []] : $missing('người không đi tới bàn nào trước đó');
                    }
                }

                return $missing('người không đi tới đâu trước đó');

            case 'part_kind':
                $worded = false;

                foreach ((array) ($option['words'] ?? []) as $word) {
                    $worded = $worded || Moto3DPlanningRules::find('\b'.preg_quote((string) $word, '/').'\b', $clause) !== null;
                }

                $parts = array_values(array_filter(array_keys($w['model_parts']), static fn (string $part): bool => in_array($w['kinds'][$part] ?? '', (array) ($option['kinds'] ?? []), true)));

                if (! $worded || $parts === []) {
                    return $missing('câu không nêu nút hay xe không có part điều khiển');
                }

                return count($parts) > 1 ? ['status' => 'ambiguous', 'candidates' => $parts] : ['status' => 'ok', 'ref' => 'part:'.$parts[0], 'evidence' => [['source' => 'design', 'pointer' => '/parts/'.$parts[0].'/kind', 'value' => $w['kinds'][$parts[0]]]]];

            case 'joint_part':
                $parts = array_values(array_filter(array_keys($w['model_parts']), static fn (string $part): bool => self::joint($w, $part, (string) ($option['role'] ?? '')) !== null));

                if (count($parts) !== 1) {
                    return $parts === [] ? $missing('mô hình không có khớp '.($option['role'] ?? '')) : ['status' => 'ambiguous', 'candidates' => $parts];
                }

                return ['status' => 'ok', 'ref' => 'part:'.$parts[0], 'evidence' => [['source' => 'design', 'pointer' => '/parts/'.$parts[0].'/configurations', 'value' => null], ['source' => 'shot', 'pointer' => self::shotPointer($w).'/configurations/end', 'value' => implode(',', array_map('strval', (array) ($w['shot']['configurations']['end'] ?? [])))]]];

            case 'part_connection':
                $ref = (string) ($row['objects'][$option['of'] ?? ''] ?? '');

                return str_starts_with($ref, 'part:') ? self::connectionPoint($w, substr($ref, 5), null, (string) ($option['frame'] ?? 'vehicle')) : $missing('vai gốc không phải part');
        }

        return $missing('luật không có cách lấy '.($option['from'] ?? ''));
    }

    /**
     * @param  list<array{prop_id: string, at: int, word: ?string}>  $named
     * @return list<array{prop_id: string, at: int, word: ?string}> the named props without one whose word lies inside the word of another (pen inside paint pen)
     */
    private static function outermost(array $named): array
    {
        return array_values(array_filter($named, static function (array $one) use ($named): bool {
            if ($one['word'] === null) {
                return true;
            }

            foreach ($named as $other) {
                if ($other !== $one && $other['word'] !== null && $other['at'] <= $one['at'] && $other['at'] + strlen($other['word']) >= $one['at'] + strlen($one['word']) && strlen($other['word']) > strlen($one['word'])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @return array{status: 'ok', ref: string, evidence: list<array<string, mixed>>, resource: string, hint: string}
     */
    private static function prop(array &$w, array $row, string $propId, string $start, array $ctx): array
    {
        $id = 'tool:'.$propId;

        if (! isset($w['resources'][$id])) {
            $parent = 'world';

            if ($start === 'hand') {
                $parent = self::freeHand($w, (string) $ctx['actor'], $id) ?? 'world';
            } elseif ($start === 'vehicle') {
                $parent = 'vehicle';
            }

            $w['resources'][$id] = [
                'id' => $id,
                'prop_id' => $propId,
                'parent_at_start' => $parent,
                'scale' => 1.0,
                'evidence' => [$row['evidence'][0]],
                'assumption' => 'Nguồn không ghi chỗ đặt đạo cụ này; chỗ ban đầu do bộ giải bố cục đặt theo đề xuất của planner.',
            ];
        }

        return ['status' => 'ok', 'ref' => $id, 'evidence' => [], 'resource' => $id, 'hint' => $start];
    }

    /** @return ?string hand:<actor>.r or .l, the first hand of the actor no earlier prop holds at the start, a hand an action of the shot names for another tool (namedHands()) after the others; null when both are held */
    private static function freeHand(array &$w, string $actor, string $id): ?string
    {
        $promised = array_column(array_diff_key(self::namedHands($w), [$id => true]), 'hand');
        $hands = (array) (Moto3DPlanningRules::allocation()['hands'] ?? ['r', 'l']);
        usort($hands, static fn (string $a, string $b): int => (int) in_array($a, $promised, true) <=> (int) in_array($b, $promised, true));

        foreach ($hands as $hand) {
            if (! isset($w['hands'][$actor][$hand]) || $w['hands'][$actor][$hand] === $id) {
                $w['hands'][$actor][$hand] = $id;

                return "hand:{$actor}.{$hand}";
            }
        }

        return null;
    }

    /**
     * @return array<string, array{hand: string, action_id: string, pointer: string}> by the runtime reference of the prop (the film set registry)
     */
    private static function namedHands(array $w): array
    {
        $named = [];

        foreach (array_values(array_filter((array) ($w['shot']['native_source']['actions'] ?? []), 'is_array')) as $index => $action) {
            $hand = match ($action['hand'] ?? null) {
                'left' => 'l',
                'right' => 'r',
                default => null,
            };

            $behavior = $hand !== null && is_string($action['execution']['behavior_id'] ?? null) ? self::pinnedBehavior($w, $action['execution']['behavior_id']) : null;
            $held = $behavior === null ? null : Moto3DBehaviorCatalog::held($behavior);
            $roles = ['tool', ...($held === null ? [] : $held['roles'])];

            foreach ($hand === null ? [] : (array) ($action['execution']['bindings'] ?? []) as $binding) {
                $runtime = is_array($binding) && in_array($binding['behavior_role'] ?? null, $roles, true) && ($binding['status'] ?? null) === 'bound' && is_string($binding['staging_ref'] ?? null)
                    ? ($w['film_set'][$binding['staging_ref']]['runtime_ref'] ?? (str_starts_with($binding['staging_ref'], 'part:') ? $binding['staging_ref'] : null))
                    : null;

                if (is_string($runtime) && ! isset($named[$runtime])) {
                    $named[$runtime] = ['hand' => $hand, 'action_id' => (string) ($action['action_id'] ?? ''), 'pointer' => self::shotPointer($w)."/actions/{$index}/hand"];
                }
            }
        }

        return $named;
    }

    /** @return string the parent a hint of the rules names once the roles are resolved: the object, part or vehicle of the role it points at, else the world */
    private static function hint(array $row, string $hint): string
    {
        if (! str_contains($hint, ':')) {
            return 'world';
        }

        $ref = (string) ($row['objects'][explode(':', $hint, 2)[1]] ?? '');

        return match (true) {
            str_starts_with($ref, 'object:'), str_starts_with($ref, 'part:') => $ref,
            preg_match('/^point:J[0-9]+_(P[0-9]{2,3})$/', $ref, $match) === 1 => 'part:'.$match[1],
            str_starts_with($ref, 'point:') => 'vehicle',
            default => 'world',
        };
    }

    /** @return list<array<string, mixed>> the evidence of an object of the set: its name at its pointer in the location, none for a component no location object gives */
    private static function objectEvidence(array $w, string $id): array
    {
        $object = $w['objects'][$id] ?? null;

        return $object === null ? [] : [['source' => 'location', 'pointer' => '/locations/'.($w['location']['id'] ?? '').'/set_design/objects/'.$object['index'].'/name', 'value' => $object['name']]];
    }

    /**
     * @param  list<array<string, mixed>>  $components  components of the instance
     * @return list<array<string, mixed>> those the clause names: by its id, else by the most words of the name of its location object; all of them when the clause names none
     */
    private static function narrowNamed(array $w, array $components, string $clause): array
    {
        $words = Moto3DPlanningRules::tokens(preg_replace('/\bCH[0-9]{2,3}\b/i', ' ', $clause) ?? $clause);
        $scores = [
            static fn (array $item): int => preg_match('/\b'.preg_quote((string) $item['id'], '/').'\b/', $clause),
            static fn (array $item): int => count(array_intersect($w['objects'][$item['id']]['tokens'] ?? [], $words)),
        ];

        foreach ($scores as $score) {
            $components = self::keepBest($components, $score);
        }

        return $components;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  callable(array<string, mixed>): int  $score
     * @return list<array<string, mixed>> the items of the highest score, all of them when none scores
     */
    private static function keepBest(array $items, callable $score): array
    {
        $scores = array_map($score, $items);

        if ($scores === [] || max($scores) === 0) {
            return $items;
        }

        $best = max($scores);

        return array_values(array_filter($items, static fn (int $k): bool => $scores[$k] === $best, ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param  array<string, mixed>  $option  occupied (bool)
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string}
     */
    private static function seatSupport(array &$w, array $row, array $option, string $clause): array
    {
        $seats = array_values(array_filter($w['components'], static fn (array $item): bool => in_array(((array) ($item['params'] ?? []))['seat_kind'] ?? null, ['chair', 'stool'], true)));

        if ($seats === []) {
            return ['status' => 'missing', 'why' => 'bối cảnh không có ghế tựa hay ghế đẩu (thành phần có seat_kind)'];
        }

        $sitting = $w['seated_in'];

        foreach ($w['rows'] as $earlier) {
            if ($earlier['behavior_id'] === 'sit_down' && is_string($earlier['objects']['seat'] ?? null)) {
                $sitting[$earlier['actor']] = (string) ($w['points'][$earlier['objects']['seat']]['frame'] ?? '');
            } elseif ($earlier['behavior_id'] === 'stand_up') {
                unset($sitting[$earlier['actor']]);
            }
        }

        $actor = (string) $row['actor'];
        $own = $sitting[$actor] ?? null;
        unset($sitting[$actor]);
        $seats = self::narrowNamed($w, $seats, $clause);
        $seats = ($option['occupied'] ?? false) === true
            ? self::keepBest($seats, static fn (array $seat): int => $own === 'object:'.$seat['id'] ? 1 : 0)
            : self::keepBest($seats, static fn (array $seat): int => in_array('object:'.$seat['id'], $sitting, true) ? 0 : 1);

        if (count($seats) !== 1) {
            return ['status' => 'ambiguous', 'candidates' => array_map(static fn (array $seat): string => 'object:'.$seat['id'], $seats)];
        }

        $seat = $seats[0];
        $ref = 'point:'.$seat['id'].'_seat';
        $height = (float) (((array) ($seat['params'] ?? []))['seat_height_m'] ?? 0);
        $w['points'][$ref] = ['id' => $ref, 'frame' => 'object:'.$seat['id'], 'position' => [0, $height > 0 ? $height : (float) $seat['size'][1], 0], 'normal' => [0, 1, 0], 'kind' => 'support', 'evidence' => self::objectEvidence($w, (string) $seat['id'])];

        return ['status' => 'ok', 'ref' => $ref, 'evidence' => $w['points'][$ref]['evidence']];
    }

    /**
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string, unplaced?: array<string, mixed>}
     */
    private static function setObject(array $w, array $row, array $option, string $clause): array
    {
        $kinds = (array) ($option['kinds'] ?? []);
        $candidates = array_values(array_filter($w['objects'], static fn (array $object): bool => $kinds === [] || in_array($object['kind'], $kinds, true)));

        if ($candidates === []) {
            return ['status' => 'missing', 'why' => 'bối cảnh không có vật loại '.implode('/', $kinds)];
        }

        $words = Moto3DPlanningRules::tokens(preg_replace('/\bCH[0-9]{2,3}\b/i', ' ', $clause) ?? $clause);
        $propWords = [];

        foreach ($row['objects'] as $ref) {
            if (str_starts_with((string) $ref, 'tool:')) {
                $propWords = [...$propWords, ...Moto3DPlanningRules::tokens(str_replace('_', ' ', substr((string) $ref, 5)))];
            }
        }

        $destination = null;
        $used = [];

        foreach ($w['rows'] as $earlier) {
            foreach ($earlier['objects'] as $ref) {
                $used[(string) $ref] = true;
            }

            if ($earlier['actor'] === $row['actor'] && $earlier['behavior_id'] === 'walk_to') {
                $destination = (string) ($earlier['objects']['destination'] ?? '');
            }
        }

        foreach ((array) ($option['prefer'] ?? []) as $preference) {
            if (count($candidates) <= 1) {
                break;
            }

            $score = static fn (array $object): int => match ($preference) {
                'destination' => $destination === 'object:'.$object['id'] ? 1 : 0,
                'named' => count(array_intersect($object['tokens'], $words)),
                'shot' => isset($used['object:'.$object['id']]) ? 1 : 0,
                'presentation' => count(array_intersect($object['tokens'], Moto3DPlanningRules::tokens($w['presentation']))),
                'props' => count(array_intersect($object['tokens'], $propWords)),
                'condition' => $object['condition'] === 'in use' ? 1 : 0,
                default => 0,
            };
            $scores = array_map($score, $candidates);
            $best = max($scores);

            if ($preference === 'named' && $best === 0 && ($option['named_only'] ?? false) === true) {
                return ['status' => 'missing', 'why' => 'câu không nêu vật nào của bối cảnh'];
            }

            if ($best > 0) {
                $candidates = array_values(array_filter($candidates, static fn (array $object): bool => $score($object) === $best));
            }
        }

        if (count($candidates) === 1 && ($option['named_only'] ?? false) === true && count(array_intersect($candidates[0]['tokens'], $words)) === 0) {
            return ['status' => 'missing', 'why' => 'câu không nêu vật nào của bối cảnh'];
        }

        if (count($candidates) !== 1) {
            return ['status' => 'ambiguous', 'candidates' => array_map(static fn (array $object): string => 'object:'.$object['id'], $candidates)];
        }

        $object = $candidates[0];
        $found = ['status' => 'ok', 'ref' => 'object:'.$object['id'], 'evidence' => self::objectEvidence($w, (string) $object['id'])];

        if (! isset($w['components'][$object['id']])) {
            $found['unplaced'] = ['id' => $object['id'], 'kind' => $object['kind'], 'location_id' => $w['location']['id'] ?? null, 'pointer' => '/locations/'.($w['location']['id'] ?? '').'/set_design/objects/'.$object['index']];
        }

        return $found;
    }

    /** @return ?string the first part of the work of the step */
    private static function firstWorkPart(array $w, array $step): ?string
    {
        foreach (self::workItems($w, $step) as $item) {
            $parts = self::workParts($item['item']);

            if ($parts !== []) {
                return $parts[0];
            }
        }

        return null;
    }

    /** @return ?string the parent a work item of the step attaches the part to (connection_changes attach), null when none says */
    private static function workParent(array $w, array $step, string $part): ?string
    {
        foreach (self::workItems($w, $step) as $item) {
            foreach ((array) ($item['item']['connection_changes'] ?? []) as $change) {
                if (is_array($change) && ($change['part'] ?? null) === $part && is_string($change['parent'] ?? null)) {
                    return $change['parent'];
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $kinds
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string}
     */
    private static function connectionPoint(array $w, string $part, ?string $parent, string $frame, array $kinds = []): array
    {
        $found = [];

        foreach ($w['connections'] as $index => $connection) {
            $between = array_map('strval', (array) ($connection['between'] ?? []));

            if (! in_array($part, $between, true) || ($parent !== null && ! in_array($parent, $between, true)) || ($kinds !== [] && ! in_array($connection['kind'] ?? null, $kinds, true))) {
                continue;
            }

            $found[] = ['index' => $index, 'id' => (string) $connection['id']];
        }

        if (count($found) !== 1) {
            return $found === [] ? ['status' => 'missing', 'why' => "thiết kế không có mối nối của {$part}"] : ['status' => 'ambiguous', 'candidates' => array_map(static fn (array $row): string => 'point:'.$row['id'], $found)];
        }

        $id = 'point:'.$found[0]['id'].($frame === 'part' ? '_'.$part : '');

        return isset($w['points'][$id]) ? ['status' => 'ok', 'ref' => $id, 'evidence' => [['source' => 'design', 'pointer' => "/connections/{$found[0]['index']}/id", 'value' => $found[0]['id']]]] : ['status' => 'missing', 'why' => "thiết kế không cho điểm {$id}"];
    }

    /** @return ?array{index: int, row: array<string, mixed>} the design connection a point of a connection stands for */
    private static function connectionOfPoint(array $w, string $point): ?array
    {
        if (preg_match('/^point:(J[0-9]+)/', $point, $match) !== 1) {
            return null;
        }

        foreach ($w['connections'] as $index => $connection) {
            if (($connection['id'] ?? null) === $match[1]) {
                return ['index' => $index, 'row' => $connection];
            }
        }

        return null;
    }

    /**
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string} the set object that holds the vehicle at the start and not at the end (start_not_end), or at the end and not at the start, else at the end (end_not_start_or_end), from the support kinds of the operating state
     */
    private static function support(array $w, string $when): array
    {
        $starts = $w['starts'];
        $ends = $w['ends'];
        $refs = match ($when) {
            'start_not_end' => array_values(array_diff($starts, $ends)),
            default => array_values(array_diff($ends, $starts)) ?: $ends,
        };
        $side = $when === 'start_not_end' ? 'operating_start' : 'operating_end';
        $found = [];

        foreach ($refs as $ref) {
            foreach ($w['objects'] as $object) {
                if ($object['support_kind'] === $ref) {
                    $found[] = [$object, $ref];
                }
            }
        }

        if (count($found) !== 1) {
            return $found === [] ? ['status' => 'missing', 'why' => 'trạng thái vận hành không nêu giá đỡ nào của bối cảnh'] : ['status' => 'ambiguous', 'candidates' => array_map(static fn (array $one): string => 'object:'.$one[0]['id'], $found)];
        }

        [$object, $ref] = $found[0];
        $index = array_search($ref, (array) ($w['shot'][$side]['support_refs'] ?? []), true);

        return ['status' => 'ok', 'ref' => 'object:'.$object['id'], 'evidence' => [['source' => 'shot', 'pointer' => self::shotPointer($w)."/{$side}/support_refs/".(int) $index, 'value' => $ref], ['source' => 'location', 'pointer' => '/locations/'.($w['location']['id'] ?? '').'/set_design/objects/'.$object['index'].'/support_kind', 'value' => $ref]]];
    }

    /**
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string} the design point of the rider of that kind (seat, grip, foot_rest) on that side (left: +X of the vehicle)
     */
    private static function riderPoint(array &$w, string $kind, ?string $side): array
    {
        if ($kind === 'seat') {
            self::seatPoint($w);
        }

        $found = [];

        foreach ($w['points'] as $id => $point) {
            if (($point['kind'] ?? null) !== $kind || str_starts_with((string) $id, 'point:J')) {
                continue;
            }

            $frame = (string) ($point['frame'] ?? '');
            $x = (float) ($point['position'][0] ?? 0) + (str_starts_with($frame, 'part:') ? (float) ($w['model_parts'][substr($frame, 5)]['transform']['position'][0] ?? 0) : 0.0);

            if ($side === null || ($side === 'left' ? $x > 0 : $x < 0)) {
                $found[] = (string) $id;
            }
        }

        if (count($found) !== 1) {
            return $found === [] ? ['status' => 'missing', 'why' => "thiết kế không có điểm {$kind}".($side === null ? '' : " bên {$side}")] : ['status' => 'ambiguous', 'candidates' => $found];
        }

        $from = (array) (((array) ($w['points'][$found[0]]['evidence'] ?? []))[0] ?? []);

        return ['status' => 'ok', 'ref' => $found[0], 'evidence' => [['source' => 'design', 'pointer' => '/'.ltrim((string) ($from['pointer'] ?? ''), '/'), 'value' => $from['value'] ?? null]]];
    }

    /** Adds the seat point the model gives its single seat part (Moto3DInteractionPoints::seatOf()) to the points of a film shot whose design gives none */
    private static function seatPoint(array &$w): void
    {
        $hasSeat = array_filter($w['points'], static fn (array $point): bool => ($point['kind'] ?? null) === 'seat') !== [];

        if (! $hasSeat && isset($w['shot']['native_source'])) {
            $seat = Moto3DInteractionPoints::seatOf(['parts' => array_values($w['model_parts']), 'coordinate' => ['x_anchor_mm' => $w['anchor']]]);

            if ($seat !== null) {
                $w['points'][$seat['id']] = $seat;
            }
        }
    }

    /**
     * @param  list<string>  $kinds  the kinds of point the role takes
     * @param  array<string, mixed>  $ctx  with the source action (native) and its index (step_index)
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, candidates?: list<string>, why?: string} the one point of those kinds on a part the source action names as a subject (subject_refs), with the subject it was read from and the design evidence of the point
     */
    private static function subjectPoint(array &$w, array $kinds, array $ctx): array
    {
        $parts = [];

        foreach ((array) (($ctx['native'] ?? [])['subject_refs'] ?? []) as $index => $ref) {
            if (is_string($ref) && str_starts_with($ref, 'part:')) {
                $parts[$ref] ??= (int) $index;
            }
        }

        if ($parts === []) {
            return ['status' => 'missing', 'why' => 'nguồn không nêu part nào là chủ thể của trạng thái'];
        }

        if (in_array('seat', $kinds, true)) {
            self::seatPoint($w);
        }

        $found = [];

        foreach ($w['points'] as $id => $point) {
            if (in_array($point['kind'] ?? null, $kinds, true) && ! str_starts_with((string) $id, 'point:J') && isset($parts[(string) ($point['frame'] ?? '')])) {
                $found[] = (string) $id;
            }
        }

        if (count($found) !== 1) {
            return $found === [] ? ['status' => 'missing', 'why' => 'part chủ thể '.implode(', ', array_keys($parts)).' không có điểm '.implode('/', $kinds)] : ['status' => 'ambiguous', 'candidates' => $found];
        }

        $frame = (string) $w['points'][$found[0]]['frame'];
        $from = (array) (((array) ($w['points'][$found[0]]['evidence'] ?? []))[0] ?? []);

        return ['status' => 'ok', 'ref' => $found[0], 'evidence' => [
            ['source' => 'shot', 'pointer' => self::shotPointer($w).'/actions/'.(int) ($ctx['step_index'] ?? 0).'/subject_refs/'.$parts[$frame], 'value' => $frame],
            ['source' => 'design', 'pointer' => '/'.ltrim((string) ($from['pointer'] ?? ''), '/'), 'value' => $from['value'] ?? null],
        ]];
    }

    /**
     * @return array{status: 'ok'|'missing'|'ambiguous', ref?: string, evidence?: list<array<string, mixed>>, why?: string, resource?: string, hint?: string}
     */
    private static function gear(array &$w, array $row, string $slot, array $ctx, bool $worn): array
    {
        $actor = (string) $ctx['actor'];
        $gear = (array) (Moto3DPlanningRules::allocation()['gear'] ?? []);
        $moment = $worn ? 'continuity_start' : 'continuity_end';
        $items = [];
        $pointer = null;

        foreach ((array) ($w['shot'][$moment]['protection'] ?? []) as $k => $entry) {
            if (is_array($entry) && ($entry['character'] ?? null) === $actor) {
                foreach ((array) ($entry['items'] ?? []) as $i => $item) {
                    $items[] = mb_strtolower((string) $item);
                    $pointer ??= self::shotPointer($w)."/{$moment}/protection/{$k}/items/{$i}";
                }
            }
        }

        if (! $worn) {
            foreach (array_keys($gear) as $word) {
                if (Moto3DPlanningRules::find('\b'.preg_quote((string) $word, '/').'\b', (string) $ctx['clause']) !== null) {
                    $items[] = (string) $word;
                }
            }
        }

        foreach (array_values(array_unique($items)) as $item) {
            $entry = $gear[$item] ?? null;
            $at = is_array($entry) ? array_search($slot, (array) ($entry['slots'] ?? []), true) : false;

            if ($at === false) {
                continue;
            }

            $propId = (string) $entry['props'][$at];
            $id = 'tool:'.$propId;

            if (! isset($w['resources'][$id])) {
                $hand = (string) ($entry['held_in'] ?? 'r');
                $w['hands'][$actor][$hand] ??= $id;
                $parent = match (true) {
                    ! $worn => "hand:{$actor}.{$hand}",
                    $slot === 'head' => in_array($actor, $w['seated_at_start'], true) ? 'vehicle' : 'world',
                    default => "hand:{$actor}.".($slot === 'hand_l' ? 'l' : 'r'),
                };
                $w['resources'][$id] = ['id' => $id, 'prop_id' => $propId, 'parent_at_start' => $parent, 'scale' => 1.0, 'evidence' => [$pointer === null ? $row['evidence'][0] : ['source' => 'shot', 'pointer' => $pointer, 'value' => $item]], 'assumption' => $worn ? 'Đồ bảo hộ đã mang từ shot trước; chỗ đặt chính xác do bộ giải bố cục đặt.' : 'Đồ bảo hộ cầm sẵn trong tay ở khung đầu; chỗ đặt chính xác do bộ giải bố cục đặt.'];
            }

            return ['status' => 'ok', 'ref' => $id, 'evidence' => $pointer === null ? [] : [['source' => 'shot', 'pointer' => $pointer, 'value' => $item]]];
        }

        return ['status' => 'missing', 'why' => "người không mang đồ cho {$slot}"];
    }

    /** @return array{start: bool, end: bool} whether the engine runs at the first and the last frame */
    private static function engine(array $w): array
    {
        $on = (array) (Moto3DPlanningRules::allocation()['engine_on'] ?? ['idling', 'running']);

        return ['start' => in_array($w['shot']['operating_start']['engine']['state'] ?? null, $on, true), 'end' => in_array($w['shot']['operating_end']['engine']['state'] ?? null, $on, true)];
    }

    /**
     * @return list<array{part: string, light_id: string, index: int}> the parts of the model whose lights are on at the end (on_end), or on at the end and off at the start (turned_on), in the order of the shot
     */
    private static function lights(array $w, string $which): array
    {
        $on = static function (array $operating): array {
            $found = [];

            foreach (array_values((array) ($operating['lights'] ?? [])) as $index => $light) {
                $id = is_array($light) ? ($light['light_id'] ?? $light['part_id'] ?? null) : null;

                if (is_string($id) && preg_match(self::LIGHT_ID, $id, $match) === 1 && ($light['state'] ?? null) === 'on' && ! isset($found[$match[1]])) {
                    $found[$match[1]] = ['part' => $match[1], 'light_id' => $id, 'index' => $index];
                }
            }

            return $found;
        };
        $end = $on((array) ($w['shot']['operating_end'] ?? []));
        $start = $on((array) ($w['shot']['operating_start'] ?? []));

        return array_values(array_filter($end, static fn (array $light): bool => isset($w['model_parts'][$light['part']]) && ($which !== 'turned_on' || ! isset($start[$light['part']]))));
    }

    /** @return ?array<string, mixed> the joint of a part of the model with that role */
    private static function joint(array $w, string $part, string $role): ?array
    {
        foreach ((array) ($w['model_parts'][$part]['joints'] ?? []) as $joint) {
            if (is_array($joint) && ($joint['role'] ?? null) === $role) {
                return $joint;
            }
        }

        return null;
    }

    private static function parameters(array &$w, array &$row, array $rules, array $ctx): void
    {
        $clause = (string) $ctx['clause'];
        $allocation = Moto3DPlanningRules::allocation();

        foreach ($rules as $name => $rule) {
            $value = null;

            switch ((string) ($rule['from'] ?? '')) {
                case 'text':
                    $value = Moto3DPlanningRules::choose($clause, (array) ($rule['choices'] ?? []), $rule['default'] ?? null)['value'];
                    break;

                case 'screen_yaw':
                    $before = self::earlierOnScreen($w, $row);
                    $from = (float) ($before['parameters']['yaw_to_deg'] ?? 0);
                    $turning = ($row['parameters']['gesture'] ?? Moto3DPlanningRules::choose($clause, (array) (Moto3DPlanningRules::behavior('screen_gesture')['parameters']['gesture']['choices'] ?? []), 'tap')['value']) === 'rotate_model';
                    $value = ($rule['end'] ?? 'from') === 'from' ? $from : ($turning ? $from + (float) ($allocation['screen_turn_deg'] ?? 90) : $from);
                    break;

                case 'screen_centres':
                    $before = self::earlierOnScreen($w, $row);
                    $value = Moto3DPlanningRules::find((string) $rule['pattern'], $clause) !== null || ($before['parameters']['show_centres'] ?? false) === true ? true : null;
                    break;

                case 'continues':
                    $value = is_array($row['continues'] ?? null) ? ($rule['continues'] ?? null) : ($rule['default'] ?? null);
                    break;

                case 'engine_end':
                    $value = isset($row['objects'][$rule['with_role'] ?? '']) ? (self::engine($w)['end'] ? 'on' : 'off') : null;
                    break;

                case 'lights_end':
                    $value = array_filter(array_keys($row['objects']), static fn (string $role): bool => str_starts_with($role, 'light_')) !== [] ? true : null;
                    break;

                case 'seated':
                    $value = in_array($row['actor'], $w['seated_at_start'], true) ? true : null;
                    break;

                case 'portion':
                    $value = self::portion($w, $row);
                    break;

                case 'speed':
                    $carried = self::carriedSpeed($w, $ctx, (string) ($rule['end'] ?? 'from'));

                    if ($carried !== null) {
                        $row['parameters'][$name] = $carried['speed'];
                        $row['ride_from'] = $carried['from'];
                        $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => $carried['basis']];

                        continue 2;
                    }

                    $portion = (string) ($row['parameters']['portion'] ?? self::portion($w, $row));
                    $value = isset($allocation['speeds_mps'][$portion][$rule['end'] ?? 'from']) ? (float) $allocation['speeds_mps'][$portion][$rule['end'] ?? 'from'] : null;
                    break;

                case 'joint_id':
                case 'joint_limit':
                case 'steer_angle':
                    $ref = (string) ($row['objects'][$rule['of'] ?? ''] ?? '');
                    $joint = str_starts_with($ref, 'part:') ? self::joint($w, substr($ref, 5), (string) ($rule['role'] ?? '')) : null;

                    if ($joint === null) {
                        $row['problems'][] = self::problem('planner.role_missing', "Bước {$row['step_id']}: part {$ref} không có khớp ".($rule['role'] ?? '').' cho tham số '.$name.'.', $ctx['about'] + ['expected' => $name]);

                        continue 2;
                    }

                    if ($rule['from'] === 'joint_id') {
                        $value = (string) $joint['id'];
                    } elseif ($rule['from'] === 'joint_limit') {
                        $value = (float) ($joint['max'] ?? 0);
                    } else {
                        $steer = (array) ($allocation['steer'] ?? []);
                        $share = (float) ($steer['default_share'] ?? 0.5);

                        foreach ((array) ($steer['magnitudes'] ?? []) as $magnitude) {
                            if (Moto3DPlanningRules::find((string) $magnitude['pattern'], $clause) !== null) {
                                $share = (float) $magnitude['share'];
                                break;
                            }
                        }

                        $sign = Moto3DPlanningRules::choose($clause, array_map(static fn (array $one): array => ['pattern' => $one['pattern'], 'value' => $one['sign']], (array) ($steer['directions'] ?? [])), null);

                        if (! $sign['found']) {
                            $row['problems'][] = self::problem('planner.ambiguous_binding', "Bước {$row['step_id']}: câu \"{$clause}\" không nói lái sang trái hay phải.", $ctx['about'] + ['expected' => $name]);

                            continue 2;
                        }

                        $value = round((float) $sign['value'] * $share * (float) ($joint['max'] ?? 0), 6);
                    }

                    break;

                case 'joint_axis':
                    $connection = self::connectionOfPoint($w, (string) ($row['objects'][$rule['of'] ?? ''] ?? ''));
                    $wheel = $connection !== null && array_intersect(array_map(static fn (mixed $part): string => $w['kinds'][(string) $part] ?? '', (array) ($connection['row']['between'] ?? [])), (array) ($rule['wheel_kinds'] ?? [])) !== [];
                    $value = array_map('floatval', (array) ($wheel ? $rule['wheel'] : $rule['other']));
                    break;

                case 'draw_path':
                    $drawOn = (string) ($row['objects']['surface'] ?? '');
                    $value = self::drawPath($w, $drawOn, (string) ($row['parameters']['mark'] ?? 'stroke'), $clause);
                    $onFilmProp = str_starts_with($drawOn, 'tool:') && isset($w['shot']['native_source']) && $value !== null;
                    $sketch = ! $onFilmProp && ($row['parameters']['mark'] ?? 'stroke') === 'stroke' && $w['presentation'] === 'drawing' ?Moto3DSketchPath::forShot($w['shot'], $w['design_parts'], $w['model_parts'], str_starts_with($drawOn, 'object:') ? ($w['components'][substr($drawOn, 7)] ?? null) : null, str_starts_with($drawOn, 'tool:') ? ($w['resources'][$drawOn] ?? null) : null, (float) (Moto3DPlanningRules::allocation()['geometry']['stroke']['lift_m'] ?? 0)) : null;

                    if ($sketch !== null && $value === null) {
                        $row['problems'][] = self::problem('planner.role_missing', "Bước {$row['step_id']}: thiết kế đã duyệt không đủ dữ liệu để vẽ đường hình dáng trên {$drawOn} — ".implode(' ', array_column(array_filter($sketch['gaps'], static fn (array $gap): bool => $gap['assumed'] === null), 'basis')), $ctx['about'] + ['expected' => $name]);

                        continue 2;
                    }

                    foreach ((array) ($sketch['gaps'] ?? []) as $gap) {
                        $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/{$name}", 'basis' => $gap['basis']];
                    }

                    if ($sketch !== null && isset(Moto3DBehaviorCatalog::behavior('draw_stroke')['parameters']['properties']['underlay'])) {
                        $row['parameters']['underlay'] = array_map(static fn (array $line): array => array_map(static fn (array $p): array => array_map([self::class, 'r6'], $p), $line['path']), $sketch['underlay']);
                    }

                    break;

                case 'wipe_path':
                case 'wipe_normal':
                    $wipe = self::wipePath($w, (string) ($row['objects']['surface'] ?? ''), $clause);
                    $value = $wipe === null ? null : $wipe[$rule['from'] === 'wipe_path' ? 'path' : 'normal'];
                    break;

                case 'seam_path':
                    $value = self::seamPath($w, (string) ($row['objects']['target'] ?? ''));
                    break;

                case 'screen_touch':
                case 'screen_trace':
                case 'screen_measure':
                    $value = self::screenSeed($w, $row, (string) $rule['from'], (string) ($rule['end'] ?? 'from'));
                    break;

                case 'groove_normal':
                    $value = isset($row['objects'][$rule['target'] ?? '']) ? array_map('floatval', (array) ($allocation['groove']['face_normal'] ?? [1, 0, 0])) : null;
                    break;

                case 'slide_to':
                    $value = self::slideTo($w, $row);
                    break;

                case 'camera_side':
                    $azimuth = $w['shot']['camera']['azimuth_deg'] ?? null;
                    $near = Moto3DPlanningRules::find((string) $rule['near'], $clause) !== null;
                    $value = ! is_int($azimuth) && ! is_float($azimuth) || (Moto3DPlanningRules::find((string) $rule['far'], $clause) === null && ! $near) ? null : ((Moto3DCoordinates::normalizeDeg((float) $azimuth) < 180) === $near ? 'left' : 'right');
                    break;

                case 'held_hand':
                    $parent = (string) ($w['resources'][(string) ($row['objects'][$rule['role'] ?? ''] ?? '')]['parent_at_start'] ?? '');
                    $value = preg_match('/^hand:'.preg_quote($row['actor'], '/').'\.(l|r)$/', $parent, $match) === 1 ? 'hand_'.$match[1] : null;
                    break;

                case 'prop_joint_state':
                    $ref = (string) ($row['objects'][$rule['of'] ?? ''] ?? '');
                    $state = (string) Moto3DPlanningRules::choose($clause, (array) ($rule['choices'] ?? []), $rule['default'] ?? null)['value'];
                    $prop = isset($w['resources'][$ref]['prop_id']) ? Moto3DPropCatalog::prop((string) $w['resources'][$ref]['prop_id']) : null;
                    if (str_starts_with($ref, 'object:')) {
                        $components = array_column($w['draft']['document']['environment']['instance']['components'] ?? [], null, 'id');
                        $prop = isset($components[substr($ref, 7)]) ? Moto3DPropCatalog::component($components[substr($ref, 7)]['type']) : null;
                    }
                    $value = $prop['joints'][$rule['joint'] ?? '']['states'][$state] ?? null;

                    if ($value === null) {
                        $row['problems'][] = self::problem('planner.role_missing', "Bước {$row['step_id']}: {$ref} không có trạng thái {$state} của khớp ".($rule['joint'] ?? '').' cho tham số '.$name.'.', $ctx['about'] + ['expected' => $name]);

                        continue 2;
                    }

                    $value = (float) $value;
                    break;
            }

            if ($value !== null && (($rule['seed'] ?? false) === true || $rule['from'] === 'speed')) {
                $row['seeds'][$name] = $value;
                $row['allocated'] = $rule['from'] === 'speed' ? [...($row['allocated'] ?? []), $name] : ($row['allocated'] ?? []);
            } elseif ($value !== null) {
                $row['parameters'][$name] = $value;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $ctx  binding: the binding of the execution draft
     * @return ?array{speed: float, from: array{position: list<float>, heading_deg: float}, basis: string} the speed a ride that opens the shot (its binding starts at 0 ms) starts at when the source opens the shot in the same set on the vehicle still moving on from the shot before (continuity_in moving, Moto3DFilmShotSource::opensMoving()): the speed that shot leaves it at (continuity_in vehicle.speed_mps), with the place and heading it leaves it at; null for the end speed of a ride, a ride that starts later, or any other opening (the speed of the planning allocation holds)
     */
    private static function carriedSpeed(array $w, array $ctx, string $end): ?array
    {
        $continuity = $w['continuity'];

        if ($end !== 'from' || ! is_array($continuity) || ($continuity['moving'] ?? false) !== true || ($continuity['frame']['kind'] ?? null) !== 'identity'
            || (int) ($ctx['binding']['start_ms'] ?? -1) !== 0 || ! is_numeric($continuity['vehicle']['speed_mps'] ?? null)
            || ! Moto3DStructure::vec3($continuity['vehicle']['position'] ?? null) || ! is_numeric($continuity['vehicle']['heading_deg'] ?? null)) {
            return null;
        }

        $speed = round((float) $continuity['vehicle']['speed_mps'], 4);

        return [
            'speed' => $speed,
            'from' => ['position' => array_map('floatval', array_values((array) $continuity['vehicle']['position'])), 'heading_deg' => (float) $continuity['vehicle']['heading_deg']],
            'basis' => "Tốc độ vào {$speed} m/s là tốc độ xe ở cuối shot {$continuity['shot_id']} (continuity_in vehicle.speed_mps): nguồn mở shot này khi xe vẫn đang chạy tiếp trong cùng bối cảnh, cắt cảnh không làm xe dừng hay đổi tốc độ — không lấy tốc độ của planning allocation.",
        ];
    }

    /**
     * @param  array<string, mixed>  $binding  the binding of the execution draft
     * @return ?array{value: float, basis: string} the speed of a ride that goes on from the shot before across the cut (a link of continuity_in whose continues names this binding, with that speed): one action rides one speed profile in every shot it plays, so it is never taken again from the planning allocation nor left open for the solver to lower in this shot alone; null for any other ride
     */
    private static function linkedSpeed(array $w, array $binding, string $name): ?array
    {
        foreach ((array) ($w['continuity']['links'] ?? []) as $link) {
            if (is_array($link) && ($link['continues']['shot_id'] ?? null) === $w['shot_id'] && ($link['continues']['binding_id'] ?? null) === ($binding['binding_id'] ?? null) && is_numeric($link['parameters'][$name] ?? null)) {
                $value = (float) $link['parameters'][$name];

                return ['value' => $value, 'basis' => "Tốc độ {$value} m/s giữ như {$link['binding_id']} của shot {$w['continuity']['shot_id']}: cùng một action chạy tiếp qua cut (continues) nên cùng một hồ sơ tốc độ — không lấy lại planning allocation, bộ giải không hạ riêng shot này."];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $ctx  binding: the binding of the execution draft
     */
    private static function rideOnFrom(array &$w, array &$row, array $ctx): void
    {
        $from = $row['ride_from'] ?? null;
        unset($row['ride_from']);

        if (! is_array($from) || $row['behavior_id'] !== 'ride_in_stop' || isset($row['parameters']['stop_at'])) {
            return;
        }

        $execution = $w['execution_draft']['document'];
        $distance = Moto3DBehaviorCompiler::rideInDistance(['behavior_id' => 'ride_in_stop', 'start_ms' => (int) $ctx['binding']['start_ms'], 'end_ms' => (int) $ctx['binding']['end_ms'], 'parameters' => $row['parameters']],
            (int) ($w['draft']['document']['output']['fps'] ?? Moto3DShotDraft::FPS), (int) (Moto3DTolerances::document(Moto3DTolerances::pinOf($execution))['result']['min_frames'] ?? 6), Moto3DBehaviorCatalog::pinOf($execution));

        if ($distance === null) {
            return;
        }

        $direction = Moto3DCoordinates::azimuthToDirection($from['heading_deg']);
        $row['parameters']['stop_at'] = array_map([self::class, 'r6'], [$from['position'][0] + $direction[0] * $distance, $from['position'][1], $from['position'][2] + $direction[2] * $distance]);
        $w['execution_draft']['document']['assumptions'][] = ['path' => "/bindings/{$row['index']}/parameters/stop_at", 'basis' => 'Xe dừng cách chỗ shot '.$w['continuity']['shot_id'].' để lại '.round($distance, 4).' m theo hướng '.round($from['heading_deg'], 4).'°: quãng lượt chạy vào rồi dừng đi được từ tốc độ vào đó (cùng hồ sơ tốc độ trình biên dịch dùng), nên xe bắt đầu đúng chỗ được giao.'];
    }

    /**
     * @return ?array{min: list<float>, max: list<float>} the extent box of a part of the model in its own frame (the box less its rest position), null when the model gives no extent
     */
    private static function localBox(array $w, string $partId): ?array
    {
        $part = $w['model_parts'][$partId] ?? null;

        if (! is_array($part) || ! is_array($part['extent_mm'] ?? null) || ! is_array($part['transform']['position'] ?? null)) {
            return null;
        }

        $box = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $w['anchor']);
        $at = array_map('floatval', $part['transform']['position']);

        return ['min' => [$box['min'][0] - $at[0], $box['min'][1] - $at[1], $box['min'][2] - $at[2]], 'max' => [$box['max'][0] - $at[0], $box['max'][1] - $at[1], $box['max'][2] - $at[2]]];
    }

    /**
     * @return ?list<list<float>>
     */
    private static function drawPath(array $w, string $surface, string $mark, string $clause = ''): ?array
    {
        $geometry = (array) (Moto3DPlanningRules::allocation()['geometry'] ?? []);
        $round = static fn (array $points): array => array_map(static fn (array $p): array => array_map([self::class, 'r6'], $p), $points);

        if ($mark === 'stroke' && str_starts_with($surface, 'tool:') && isset($w['shot']['native_source'], $w['resources'][$surface])) {
            $face = Moto3DFilmSet::surfacePath((string) $w['resources'][$surface]['prop_id'], (float) ($w['resources'][$surface]['scale'] ?? 1.0), 'stroke', $clause);

            if ($face !== null) {
                return $face['path'];
            }
        }

        if ($mark === 'stroke' && $w['presentation'] === 'drawing') {
            $sketch = Moto3DSketchPath::forShot($w['shot'], $w['design_parts'], $w['model_parts'], str_starts_with($surface, 'object:') ? ($w['components'][substr($surface, 7)] ?? null) : null, str_starts_with($surface, 'tool:') ? ($w['resources'][$surface] ?? null) : null, (float) ($geometry['stroke']['lift_m'] ?? 0));

            if ($sketch !== null) {
                return $sketch['stroke'] === null ? null : $round($sketch['stroke']);
            }
        }

        if (str_starts_with($surface, 'tool:') && $mark === 'signature') {
            $propId = (string) ($w['resources'][$surface]['prop_id'] ?? '');
            $face = (float) (Moto3DPropCatalog::propPoints($propId)['face']['position'][1] ?? 0) + (float) ($geometry['signature']['lift_m'] ?? 0);

            return $round(array_map(static fn (array $xz): array => [(float) $xz[0], $face, (float) $xz[1]], (array) ($geometry['signature']['points'] ?? [])));
        }

        $size = str_starts_with($surface, 'object:') ? ($w['components'][substr($surface, 7)]['size'] ?? null) : null;

        if (! is_array($size)) {
            return null;
        }

        $stroke = (array) ($geometry['stroke'] ?? []);
        $count = max(2, (int) ($stroke['points'] ?? 6));
        $half = (float) $size[0] * (float) ($stroke['span_share'] ?? 0.5) / 2;
        $points = [];

        for ($k = 0; $k < $count; $k++) {
            $points[] = [-$half + 2 * $half * $k / ($count - 1), (float) $size[1] + (float) ($stroke['lift_m'] ?? 0), (float) $size[2] * (float) ($stroke['front_share'] ?? 0.25)];
        }

        return $round($points);
    }

    /**
     * @return ?array{path: list<list<float>>, normal: list<float>}
     */
    private static function wipePath(array $w, string $surface, string $clause): ?array
    {
        if (str_starts_with($surface, 'tool:') && isset($w['shot']['native_source'])) {
            $resource = $w['resources'][$surface] ?? null;

            return is_array($resource) ? Moto3DFilmSet::surfacePath((string) $resource['prop_id'], (float) ($resource['scale'] ?? 1.0), 'wipe', $clause) : null;
        }

        $partId = str_starts_with($surface, 'part:') ? substr($surface, 5) : '';
        $box = self::localBox($w, $partId);

        if ($box === null) {
            return null;
        }

        $geometry = (array) (Moto3DPlanningRules::allocation()['geometry'] ?? []);
        $size = [$box['max'][0] - $box['min'][0], $box['max'][1] - $box['min'][1], $box['max'][2] - $box['min'][2]];
        $centre = [($box['max'][0] + $box['min'][0]) / 2, ($box['max'][1] + $box['min'][1]) / 2, ($box['max'][2] + $box['min'][2]) / 2];
        $round = static fn (array $p): array => array_map([self::class, 'r6'], $p);

        if (Moto3DPlanningRules::find((string) ($geometry['ring']['words'] ?? '\bring\b'), $clause) !== null) {
            $axis = array_search(min($size), $size, true);
            $outward = (float) ($w['model_parts'][$partId]['transform']['position'][$axis] ?? 0) < 0 ? -1.0 : 1.0;
            $others = array_values(array_diff([0, 1, 2], [$axis]));
            $radius = min($size[$others[0]], $size[$others[1]]) / 2 * (float) ($geometry['ring']['radius_share'] ?? 0.85);
            $count = max(4, (int) ($geometry['ring']['points'] ?? 13));
            $path = [];

            for ($k = 0; $k < $count; $k++) {
                $angle = 2 * M_PI * $k / ($count - 1);
                $point = $centre;
                $point[$axis] = $outward > 0 ? $box['max'][$axis] : $box['min'][$axis];
                $point[$others[0]] = $centre[$others[0]] + $radius * sin($angle);
                $point[$others[1]] = $centre[$others[1]] + $radius * cos($angle);
                $path[] = $round($point);
            }

            $normal = [0.0, 0.0, 0.0];
            $normal[$axis] = $outward;

            return ['path' => $path, 'normal' => $normal];
        }

        $words = Moto3DPlanningRules::tokens($clause);
        $own = [];

        foreach ($w['points'] as $id => $point) {
            if (($point['frame'] ?? null) === 'part:'.$partId && ! str_starts_with((string) $id, 'point:J')) {
                $name = substr((string) $id, strlen('point:'.$partId.'_'));
                $own[] = ['position' => array_map('floatval', (array) $point['position']), 'named' => array_diff(Moto3DPlanningRules::tokens(str_replace('_', ' ', $name)), $words) === []];
            }
        }

        usort($own, static fn (array $a, array $b): int => [(int) ! $a['named'], -$a['position'][2]] <=> [(int) ! $b['named'], -$b['position'][2]]);
        $start = $own[0]['position'] ?? [$centre[0], $box['max'][1], $box['max'][2]];
        $end = $own[1]['position'] ?? [$centre[0], $box['max'][1], $box['min'][2]];
        $count = max(2, (int) ($geometry['strip']['points'] ?? 3));
        $path = [];

        for ($k = 0; $k < $count; $k++) {
            $u = $k / ($count - 1);
            $path[] = $round([$start[0] + ($end[0] - $start[0]) * $u, $start[1] + ($end[1] - $start[1]) * $u + (float) ($geometry['strip']['lift_m'] ?? 0), $start[2] + ($end[2] - $start[2]) * $u]);
        }

        return ['path' => $path, 'normal' => [0.0, 1.0, 0.0]];
    }

    /**
     * @return ?list<list<float>>
     */
    private static function seamPath(array $w, string $target): ?array
    {
        $box = str_starts_with($target, 'part:') ? self::localBox($w, substr($target, 5)) : null;

        if ($box === null) {
            return null;
        }

        $seam = (array) ((Moto3DPlanningRules::allocation()['geometry'] ?? [])['seam'] ?? []);
        $count = max(2, (int) ($seam['points'] ?? 5));
        $half = ($box['max'][0] - $box['min'][0]) / 2 * (float) ($seam['span_share'] ?? 0.8);
        $depth = ($box['max'][2] - $box['min'][2]) / 2;
        $middle = ($box['max'][0] + $box['min'][0]) / 2;
        $points = [];

        for ($k = 0; $k < $count; $k++) {
            $u = 2 * $k / ($count - 1) - 1;
            $points[] = array_map([self::class, 'r6'], [$middle + $half * $u, $box['max'][1] + (float) ($seam['lift_m'] ?? 0), ($box['max'][2] + $box['min'][2]) / 2 - $depth * (float) ($seam['bow_share'] ?? 0.35) * $u * $u]);
        }

        return $points;
    }

    /**
     * @return list<float>|list<list<float>>|null
     */
    private static function screenSeed(array $w, array $row, string $from, string $end): ?array
    {
        $size = $w['components'][substr((string) ($row['objects']['screen'] ?? ''), 7)]['size'] ?? null;

        if (! is_array($size)) {
            return null;
        }

        $touch = array_map('floatval', (array) (Moto3DPropCatalog::componentPoints('screen', $size)['touch']['position'] ?? [0, 0, 0]));
        $screen = (array) (Moto3DPlanningRules::allocation()['screen'] ?? []);
        $gesture = (string) ($row['parameters']['gesture'] ?? 'tap');
        $at = static fn (array $share): array => array_map([self::class, 'r6'], [$touch[0] + (float) $share[0] * (float) $size[0], $touch[1] + (float) $share[1] * (float) $size[1], $touch[2]]);

        return match (true) {
            $from === 'screen_touch' => $gesture === 'drag_measure' ? $at((array) ($screen['measure_from'] ?? [0, 0])) : array_map([self::class, 'r6'], $touch),
            $from === 'screen_trace' && $gesture === 'rotate_model' => array_map($at, (array) ($screen['trace'] ?? [])),
            $from === 'screen_measure' && $gesture === 'drag_measure' => $at((array) ($screen[$end === 'to' ? 'measure_to' : 'measure_from'] ?? [0, 0])),
            default => null,
        };
    }

    /**
     * @return ?list<float>
     */
    private static function slideTo(array &$w, array $row): ?array
    {
        $size = $w['components'][substr((string) ($row['objects']['support'] ?? ''), 7)]['size'] ?? null;
        $object = (string) ($row['objects']['object'] ?? '');

        if (! is_array($size)) {
            return null;
        }

        $slide = (array) (Moto3DPlanningRules::allocation()['slide'] ?? []);

        if (isset($w['resources'][$object]) && ! isset($w['resources'][$object]['position']) && ($w['resources'][$object]['parent_at_start'] ?? null) === $row['objects']['support']) {
            $w['resources'][$object]['position'] = [0.0, self::r6((float) $size[1]), self::r6((float) $size[2] * (float) ($slide['from_share'] ?? -0.25))];
            $w['resources'][$object]['rotation_deg'] = [0.0, 0.0, 0.0];
        }

        return [0.0, self::r6((float) $size[1]), self::r6((float) $size[2] * (float) ($slide['to_share'] ?? 0.25))];
    }

    /**
     * @param  array<string, mixed>  $behavior  the catalogue entry of machine_groove
     */
    private static function grooveRadii(array $w, array &$row, array $behavior): void
    {
        $defaults = Moto3DBehaviorCatalog::parameters($behavior, []);
        $allocation = Moto3DPlanningRules::allocation();

        foreach ([1, 2] as $k) {
            $ref = (string) ($row['objects']["target_{$k}"] ?? '');
            $box = str_starts_with($ref, 'part:') ? self::localBox($w, substr($ref, 5)) : null;

            if ($box === null || array_key_exists("radius_to_{$k}_m", $row['parameters'])) {
                continue;
            }

            $normal = array_map('floatval', (array) ($row['parameters']["face_normal_{$k}"] ?? $row['seeds']["face_normal_{$k}"] ?? ($allocation['groove']['face_normal'] ?? [-1, 0, 0])));
            $axis = array_search(max(array_map('abs', $normal)), array_map('abs', $normal), true);
            $inside = INF;

            foreach ([0, 1, 2] as $a) {
                if ($a !== $axis) {
                    $inside = min($inside, -(float) $box['min'][$a], (float) $box['max'][$a]);
                }
            }

            $outer = min((float) $defaults["radius_to_{$k}_m"], $inside - self::GROOVE_EDGE_M);

            if (! is_finite($outer) || $outer >= (float) $defaults["radius_to_{$k}_m"] || $outer <= 0.005) {
                continue;
            }

            $row['parameters']["radius_to_{$k}_m"] = self::r6($outer);
            $row['parameters']["radius_from_{$k}_m"] = self::r6(min((float) $defaults["radius_from_{$k}_m"], 0.25 * $outer));
            $row['evidence'][] = ['source' => 'design', 'pointer' => '/parts/'.substr($ref, 5).'/extent_mm', 'value' => null];
        }
    }

    private static function holdOnMachine(array &$w, array $row): void
    {
        $machine = (string) ($row['objects']['machine'] ?? '');
        $size = $w['components'][substr($machine, 7)]['size'] ?? null;
        $propId = (string) ($w['resources'][(string) ($row['objects']['tool'] ?? '')]['prop_id'] ?? '');
        $tip = Moto3DPropCatalog::propPoints($propId)['tip']['position'] ?? null;

        if (! is_array($size) || ! is_array($tip)) {
            return;
        }

        $groove = (array) (Moto3DPlanningRules::allocation()['groove'] ?? []);
        $normal = array_map('floatval', (array) ($groove['face_normal'] ?? [-1, 0, 0]));

        foreach ([1, 2] as $k) {
            $ref = (string) ($row['objects']["target_{$k}"] ?? '');
            $partId = str_starts_with($ref, 'part:') ? substr($ref, 5) : '';
            $box = self::localBox($w, $partId);

            foreach ($w['draft']['document']['initial_state']['parts'] as $index => $state) {
                if ($box === null || $state['part_id'] !== $partId || $state['parent'] !== 'world' || isset($state['position'])) {
                    continue;
                }

                $half = ($box['max'][0] - $box['min'][0]) / 2;
                $w['draft']['document']['initial_state']['parts'][$index] += [
                    'position' => array_map([self::class, 'r6'], [(float) ($groove['carriage_m'][$k - 1] ?? 0) - $normal[0] * $half, (float) $size[1] + (float) $tip[1], (float) $tip[2] - (float) ($groove['cross_m'] ?? 0)]),
                    'rotation_deg' => [0.0, 0.0, 0.0],
                ];
                $w['draft']['document']['initial_state']['parts'][$index]['parent'] = $machine;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $unplaced  setObject() unplaced
     * @return bool whether it was placed
     */
    private static function placeUnplaced(array &$w, array $unplaced): bool
    {
        $object = (array) ($w['location']['set_design']['objects'][$w['objects'][$unplaced['id']]['index']] ?? []);
        $policy = (array) (Moto3DPlanningRules::allocation()['unplaced'] ?? []);
        $size = $policy['size_m'][$unplaced['kind']] ?? null;
        $zone = $object['zone'] ?? null;
        $height = $object['height_m']['value'] ?? null;
        $heading = Moto3DCoordinates::compassDeg($object['facing'] ?? null);

        if (! is_numeric($height) || $heading === null) {
            return false;
        }

        $under = ! is_string($zone) ? [] : array_values(array_filter($w['objects'], static fn (array $other): bool => $other['id'] !== $unplaced['id'] && isset($w['components'][$other['id']]) && in_array($other['kind'], (array) ($policy['on_kinds'] ?? []), true) && ($w['location']['set_design']['objects'][$other['index']]['zone'] ?? null) === $zone));

        if ($under === [] || ! is_array($size)) {
            return self::hangOnWall($w, $unplaced, $object, $policy, (float) $height, (float) $heading);
        }

        $centre = self::zoneCentre($w, (string) $zone);
        $distance = static fn (array $other): float => $centre === null ? 0.0 : round(hypot((float) $w['components'][$other['id']]['position'][0] - $centre[0], (float) $w['components'][$other['id']]['position'][2] - $centre[1]), 6);
        usort($under, static fn (array $a, array $b): int => [$distance($a), $a['index']] <=> [$distance($b), $b['index']]);
        $base = $w['components'][$under[0]['id']];
        $component = [
            'id' => $unplaced['id'],
            'type' => $unplaced['kind'],
            'position' => array_map('floatval', (array) $base['position']),
            'size' => [(float) $size[0], self::r6((float) $base['size'][1] + (float) $height), (float) $size[1]],
            'heading_deg' => (float) $heading,
            'params' => isset($policy['shows'][$w['presentation']]) ? ['shows' => $policy['shows'][$w['presentation']]] : (object) [],
            'source' => ['kind' => 'object', 'path' => 'locations/'.$unplaced['location_id'].'/set_design/objects/'.$unplaced['id']],
        ];
        $w['components'][$unplaced['id']] = $component;
        $w['draft']['document']['environment']['instance']['components'][] = $component;
        $w['draft']['document']['assumptions'][] = ['path' => 'environment.instance.components.'.$unplaced['id'], 'value' => null, 'basis' => "Địa điểm {$unplaced['location_id']} không cho footprint của {$unplaced['id']}; đặt trên {$under[0]['id']}, ".(count($under) === 1 ? 'vật đỡ duy nhất' : 'vật đỡ gần giữa vùng nhất trong '.count($under).' vật đỡ')." trong vùng {$zone} của nó, cao {$height} m, hướng theo facing của nguồn; rộng và sâu theo mặc định của bộ luật."];

        return true;
    }

    /**
     * @param  array<string, mixed>  $object  the set object of the location
     * @param  array<string, mixed>  $policy  allocation.unplaced
     * @return bool whether it was placed
     */
    private static function hangOnWall(array &$w, array $unplaced, array $object, array $policy, float $height, float $heading): bool
    {
        $wall = (array) ($policy['wall'] ?? []);

        if (! in_array($unplaced['kind'], (array) ($wall['kinds'] ?? []), true)) {
            return false;
        }

        $back = Moto3DCoordinates::normalizeDeg($heading + 180);
        $walls = array_values(array_filter($w['components'], static fn (array $component): bool => ($component['type'] ?? null) === 'wall' && abs(Moto3DCoordinates::normalizeDeg((float) ($component['heading_deg'] ?? 0)) - $back) < 1e-6));

        if (count($walls) !== 1) {
            return false;
        }

        $face = $walls[0];
        $out = Moto3DCoordinates::azimuthToDirection($back);
        $along = [-$out[2], 0.0, $out[0]];
        $origin = array_map('floatval', (array) $face['position']);
        $zones = array_values(array_filter((array) ($w['draft']['document']['environment']['instance']['zones']['subject'] ?? []), 'is_array'));
        $own = is_string($object['zone'] ?? null) ? self::zoneCentre($w, (string) $object['zone']) : null;
        $basis = $own === null ? null : "vùng {$object['zone']} của nó";

        if ($own === null) {
            $near = null;

            foreach ($zones as $zone) {
                if (($zone['kind'] ?? null) === 'work') {
                    $gap = round(abs(($origin[0] - (float) $zone['center'][0]) * $out[0] + ($origin[2] - (float) $zone['center'][1]) * $out[2]), 6);

                    if ($near === null || $gap < $near[0]) {
                        $near = [$gap, $zone];
                    }
                }
            }

            $own = $near === null ? null : [(float) $near[1]['center'][0], (float) $near[1]['center'][1]];
            $basis = $near === null ? 'giữa tường' : "vùng làm việc {$near[1]['id']} gần tường nhất";
        }

        $width = self::r6($height * (float) ($wall['width_per_height'] ?? 1.7778));
        $depth = (float) ($wall['depth_m'] ?? 0.1);
        $half = max(0.0, (float) $face['size'][0] / 2 - $width / 2);
        $shift = $own === null ? 0.0 : max(-$half, min($half, ($own[0] - $origin[0]) * $along[0] + ($own[1] - $origin[2]) * $along[2]));
        $inset = (float) $face['size'][2] / 2 + $depth / 2;
        $component = [
            'id' => $unplaced['id'],
            'type' => $unplaced['kind'],
            'position' => [self::r6($origin[0] + $along[0] * $shift - $out[0] * $inset), 0.0, self::r6($origin[2] + $along[2] * $shift - $out[2] * $inset)],
            'size' => [$width, self::r6(max($height, (float) ($wall['top_m'] ?? 2.0))), $depth],
            'heading_deg' => $heading,
            'params' => isset($policy['shows'][$w['presentation']]) ? ['shows' => $policy['shows'][$w['presentation']]] : (object) [],
            'source' => ['kind' => 'object', 'path' => 'locations/'.$unplaced['location_id'].'/set_design/objects/'.$unplaced['id']],
        ];
        $w['components'][$unplaced['id']] = $component;
        $w['draft']['document']['environment']['instance']['components'][] = $component;
        $w['draft']['document']['assumptions'][] = ['path' => 'environment.instance.components.'.$unplaced['id'], 'value' => null, 'basis' => "Địa điểm {$unplaced['location_id']} không cho footprint của {$unplaced['id']} (loại {$unplaced['kind']}, ".(is_string($object['zone'] ?? null) ? "vùng {$object['zone']} không có vật đỡ" : 'không thuộc vùng nào')."); treo sát mặt trong tường {$face['id']} mà nó quay lưng vào (facing {$object['facing']}), giữa theo {$basis}; cao {$height} m theo nguồn, mép trên {$component['size'][1]} m, rộng và sâu theo mặc định của bộ luật."];

        return true;
    }

    /** @return ?array{0: float, 1: float} the world floor middle (x, z) of a zone of the set in the plan draft */
    private static function zoneCentre(array $w, string $zoneId): ?array
    {
        foreach ((array) ($w['draft']['document']['environment']['instance']['zones'] ?? []) as $zones) {
            foreach ((array) $zones as $zone) {
                if (is_array($zone) && ($zone['id'] ?? null) === $zoneId) {
                    return [(float) $zone['center'][0], (float) $zone['center'][1]];
                }
            }
        }

        return null;
    }

    /** @return float a coordinate rounded to the micrometre, never -0 */
    private static function r6(float $value): float
    {
        $value = round($value, 6);

        return $value == 0.0 ? 0.0 : $value;
    }

    /** @return array<string, mixed> the latest earlier binding of the shot that works the same screen, an empty row when none */
    private static function earlierOnScreen(array $w, array $row): array
    {
        foreach (array_reverse($w['rows']) as $earlier) {
            if ($earlier['behavior_id'] === 'screen_gesture' && ($earlier['objects']['screen'] ?? null) === ($row['objects']['screen'] ?? '')) {
                return $earlier;
            }
        }

        return ['parameters' => []];
    }

    /** @return string which part of its ride a binding plays: the whole ride when the actor plays its event in one step of the shot and the event does not run on, else ride_in for every step but the last and stop for the last */
    private static function portion(array $w, array $row): string
    {
        $steps = [];

        foreach ((array) $w['shot']['action_timeline'] as $step) {
            if (is_array($step) && in_array($row['actor'], (array) ($step['actor_ids'] ?? []), true) && array_intersect($row['event_ids'], (array) ($step['event_ids'] ?? [])) !== []) {
                $steps[] = (string) $step['id'];
            }
        }

        if (count($steps) <= 1) {
            return is_array($row['continues'] ?? null) ? 'ride_in' : 'whole';
        }

        return end($steps) === $row['step_id'] ? 'stop' : 'ride_in';
    }

    /** @return string the phase of a binding: its behavior, with its order among every (step, actor) of its first event across the approved timeline when that event has more than one */
    private static function phase(array $w, array $row): ?string
    {
        if ($row['behavior_id'] === null) {
            return null;
        }

        $event = $row['event_ids'][0] ?? null;

        if ($event === null) {
            return (string) $row['behavior_id'];
        }

        $pairs = [];

        foreach ($w['timeline'] as $shot) {
            foreach ((array) ($shot['action_timeline'] ?? []) as $step) {
                if (is_array($step) && in_array($event, (array) ($step['event_ids'] ?? []), true)) {
                    foreach ((array) ($step['actor_ids'] ?? []) ?: ['vehicle'] as $actor) {
                        $pairs[] = $shot['id'].'|'.$step['id'].'|'.$actor;
                    }
                }
            }
        }

        $at = array_search($w['shot_id'].'|'.$row['step_id'].'|'.$row['actor'], $pairs, true);

        return count($pairs) > 1 && $at !== false ? $row['behavior_id'].'_'.($at + 1) : (string) $row['behavior_id'];
    }

    /** @return string the JSON pointer of the shot in the approved timeline, /shots/<index> */
    private static function shotPointer(array $w): string
    {
        return '/shots/'.($w['at'] ?? $w['shot_id']);
    }

    /**
     * @return array<string, mixed> the execution draft document with every binding the planner recognised filled, the resources and the interaction points the roles name
     */
    private static function filled(array $w): array
    {
        $document = $w['execution_draft']['document'];
        $points = [];

        foreach ($w['rows'] as $row) {
            if ($row['behavior_id'] === null) {
                continue;
            }

            $document['bindings'][$row['index']] = array_merge($document['bindings'][$row['index']], [
                'behavior_id' => $row['behavior_id'],
                'behavior_version' => (int) (self::pinnedBehavior($w, (string) $row['behavior_id'])['version'] ?? 1),
                'phase' => $row['phase'],
                'objects' => (object) $row['objects'],
                'parameters' => (object) ($row['parameters'] + ($row['seeds'] ?? [])),
                'evidence' => array_values(array_map('unserialize', array_unique(array_map('serialize', $row['evidence'])))),
            ]);

            if (is_array($row['recipe'] ?? null)) {
                $document['assumptions'][] = ['path' => "/bindings/{$row['index']}/behavior_id", 'basis' => "Recipe {$row['recipe']['recipe_id']} ({$row['recipe']['film_set']['version']}, {$row['recipe']['film_set']['sha256']}) chơi operation nguồn {$row['recipe']['source_operation']} (nguồn đánh giá behavior ".json_encode($row['recipe']['source_behavior_id']).', support_status '.json_encode($row['recipe']['source_support_status']).") bằng {$row['recipe']['behavior_id']} của thư viện động tác {$row['recipe']['behaviors']['version']} ({$row['recipe']['behaviors']['sha256']}); operation, đánh giá, execution_gap, missing và limits của nguồn giữ nguyên làm lịch sử. Dẫn chứng: ".implode(', ', $row['recipe']['evidence']).'.'];
            }

            foreach ($row['objects'] as $ref) {
                if (str_starts_with((string) $ref, 'point:') && isset($w['points'][$ref])) {
                    $points[$ref] = $w['points'][$ref];
                }
            }
        }

        $document['schema_version'] = $w['execution_version'] ?? $document['schema_version'];
        $document['resources'] = array_values($w['resources']);
        $document['interaction_points'] = array_values($points);

        return json_decode((string) json_encode($document, JSON_PRESERVE_ZERO_FRACTION), true);
    }

    /** @return list<array{binding_id: string, behavior_id: ?string, basis: array<string, mixed>, status: string, problems: list<array<string, mixed>>, open: list<string>, objects: array<string, string>, parameters: array<string, mixed>, seeds: array<string, mixed>}> the rows the solver is handed: open the parameters it fills, seeds the planner's first guess at some of them (in the document already; the solver may replace them), parameters the ones it must keep */
    private static function solverRows(array $rows): array
    {
        return array_map(static fn (array $row): array => ['binding_id' => $row['binding_id'], 'behavior_id' => $row['behavior_id'], 'basis' => $row['basis'], 'status' => 'performed', 'problems' => [], 'open' => $row['open'], 'objects' => $row['objects'], 'parameters' => $row['parameters'], 'seeds' => $row['seeds'] ?? []], $rows);
    }

    /**
     * @return list<array<string, mixed>> a planner.solver_limit problem for every binding whose behavior, objects or planner parameters the solver changed, or that it dropped
     */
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
                $problems[] = self::problem('planner.solver_limit', "Bộ giải bố cục đổi động tác, vai hoặc tham số mà planner đã chọn ở {$row['binding_id']} — không nhận.", ['shot_id' => $shotId, 'step_id' => $row['step_id'], 'actor' => $row['actor'], 'event_ids' => $row['event_ids'], 'binding_id' => $row['binding_id'], 'path' => "/bindings/{$row['index']}"]);
            }
        }

        return $problems;
    }

    /**
     * @param  ?string  $mode  the mode of the render policy the compiler and the checks run in (Moto3DRenderPolicy); strict when null. A fixed value changed and a problem of the plan check stay errors in every mode
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>, compile: list<array<string, mixed>>}
     */
    public static function gate(array $seen, array $plan, array $execution, array $manifest, ?string $mode = null): array
    {
        $draft = $seen['draft'];
        $shotId = (string) $seen['shot_id'];
        $camera = Moto3DCameraCheck::sourceContext((array) $seen['shot']);
        $extra = ['draft' => true, 'bodies' => (array) ($draft['context']['bodies'] ?? [])] + ($mode === null ? [] : ['policy' => $mode]) + $camera;
        $steps = (array) $draft['context']['steps'];
        $about = static fn (array $problem): array => Moto3DExecutionCheck::problem(['shot_id' => $shotId] + $problem);
        $errors = [];

        foreach (Moto3DStructure::fixedErrors($execution, (array) $seen['execution_draft']['fixed']) as $line) {
            $errors[] = self::problem('planner.solver_limit', 'Bộ giải bố cục đổi giá trị cố định của kế hoạch thực thi: '.$line, ['shot_id' => $shotId]);
        }

        $compiled = Moto3DBehaviorCompiler::compile($plan, $execution, $manifest, Video3DTaskSupport::executionContext($steps, $plan, $manifest, $extra));
        $final = self::finalState((array) $compiled['plan'], $manifest);
        $final = (array) json_decode(Moto3DStructure::encode(Moto3DStructure::plan($final)), true, 512, JSON_THROW_ON_ERROR);
        $compiledExecution = Video3DTaskSupport::storedExecution((array) $compiled['execution']);
        $compile = array_map($about, array_values(array_filter((array) $compiled['problems'], 'is_array')));
        $planCheck = Moto3DShotPlanCheck::check($final, ['fixed' => $draft['fixed'], 'context' => $draft['context'], 'model' => ['parts' => array_values((array) ($manifest['parts'] ?? []))]] + ($mode === null ? [] : ['policy'=>$mode]));
        $planProblems = [...(array) ($planCheck['problems'] ?? []), ...Moto3DShotPlanCheck::problems($final, $manifest)];
        $layers = Video3DTaskSupport::executionLayers($compiledExecution, $final, $manifest, Video3DTaskSupport::executionContext($steps, $final, $manifest, $extra));
        $all = [
            ...$errors,
            ...$compile,
            ...array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem(['shot_id' => $shotId, 'code' => (string) ($problem['code'] ?? 'plan.check'), 'path' => (string) ($problem['path'] ?? ''), 'message' => 'kế hoạch: '.(string) ($problem['message'] ?? '')]), array_values(array_filter($planProblems, 'is_array'))),
            ...array_map($about, array_values(array_filter((array) $layers['problems'], 'is_array'))),
        ];
        $unique = [];

        foreach ($all as $problem) {
            $unique[CanonicalJson::encode($problem)] = $problem;
        }

        $all = Moto3DRenderPolicy::apply(array_values($unique), $mode ?? Moto3DRenderPolicy::STRICT);

        return [
            'plan' => $final,
            'execution' => $compiledExecution,
            'errors' => array_values(array_filter($all, static fn (array $problem): bool => $problem['severity'] === 'error')),
            'warnings' => array_values(array_filter($all, static fn (array $problem): bool => $problem['severity'] !== 'error')),
            'compile' => $compile,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $proven  the proof problems of the solver (PROOF_CODES), by binding id
     * @return ?array<string, array<string, mixed>> a planner.policy_limit or planner.source_conflict problem by binding id, null when the shot is not layout-only
     */
    private static function provenDurations(array $gate, array $rows, array $seen, array $proven): ?array
    {
        $bindings = (array) $seen['execution_draft']['document']['bindings'];
        $short = [];

        foreach ($rows as $row) {
            $behavior = self::pinnedBehavior($seen, (string) $row['behavior_id']);

            if ($behavior === null || isset($proven[$row['binding_id']])) {
                continue;
            }

            $length = (int) $bindings[$row['index']]['end_ms'] - (int) $bindings[$row['index']]['start_ms'];
            $least = Moto3DBehaviorCatalog::minimum($behavior, true);

            if ($length < $least) {
                $short[$row['binding_id']] = self::problem('planner.policy_limit', "Bước {$row['step_id']} của {$row['actor']} dài {$length} ms (số nguồn), ngắn hơn mức tối thiểu {$least} ms mà chính sách hoạt hình của thư viện đặt cho động tác {$row['behavior_id']} ngay cả khi mọi vật đã ở trong tay — đây là giới hạn chính sách của ta, không phải bằng chứng nguồn sai; không bố cục hay phân chặng nào bù được.", ['shot_id' => $seen['shot_id'], 'step_id' => $row['step_id'], 'actor' => $row['actor'], 'event_ids' => $row['event_ids'], 'binding_id' => $row['binding_id'], 'path' => '/shots/'.($seen['timeline_at'] ?? $seen['shot_id']).'/action_timeline/'.$row['step_index'], 't_ms' => (int) $bindings[$row['index']]['start_ms'], 'expected' => ['min' => $least, 'max' => (int) $behavior['duration_ms']['max'], 'basis' => ['step_ms' => 'source', 'min_ms' => 'animation_policy'], 'policy' => ['behavior_id' => (string) $row['behavior_id'], 'policy_version' => Moto3DBehaviorCatalog::policyVersion($behavior)]], 'actual' => $length]);
            }
        }

        $all = $proven + $short;

        if ($all === []) {
            return null;
        }

        foreach ($gate['errors'] as $problem) {
            if (str_starts_with((string) $problem['code'], 'camera.') || ! is_string($problem['binding_id']) || ! isset($all[$problem['binding_id']])) {
                return null;
            }
        }

        $conflicts = [];

        foreach ($rows as $row) {
            if (isset($all[$row['binding_id']])) {
                $conflicts[$row['binding_id']] = $all[$row['binding_id']];
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<array<string, mixed>>  $problems  the problems found after recognition (solver, gate)
     * @param  list<string>  $unperformed
     * @param  bool  $made  whether the result carries a plan (full or layout_only)
     * @param  ?array<string, array{compressed: bool, speed_factor: ?float}>  $timing  in a relaxed mode, the bindings performed compressed inside their step (timing()); each view then carries timing
     * @return list<array<string, mixed>> the bindings as the result lists them: not_performed when a layout-only plan keeps them out, contact_lost when a contact the action needs misses beyond its tolerance (an error of Moto3DRenderPolicy::requiredContact(): the binding is never counted as performed, its plan is a diagnostic), performed in a plan that is made, blocked with their own problems in a plan that is not, else not_performed
     */
    private static function views(array $rows, array $problems, array $unperformed, bool $made, ?array $timing = null): array
    {
        return array_map(static function (array $row) use ($problems, $unperformed, $made, $timing): array {
            $own = [...$row['problems'], ...array_values(array_filter($problems, static fn (array $problem): bool => ($problem['binding_id'] ?? null) === $row['binding_id']))];
            $refused = array_filter($own, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error') !== [];
            $missed = array_filter($own, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error' && Moto3DRenderPolicy::requiredContact($problem)) !== [];

            return [
                'binding_id' => $row['binding_id'],
                'behavior_id' => $row['behavior_id'],
                'basis' => $row['basis'],
                'status' => match (true) {
                    in_array($row['binding_id'], $unperformed, true) => 'not_performed',
                    $refused && ! $made => 'blocked',
                    $missed => 'contact_lost',
                    $made => 'performed',
                    default => 'not_performed',
                },
                'problems' => $own,
            ] + ($timing === null ? [] : ['timing' => $timing[$row['binding_id']] ?? ['compressed' => false, 'speed_factor' => null]])
                + (is_array($row['recipe'] ?? null) ? ['recipe' => $row['recipe']] : []);
        }, $rows);
    }

    /**
     * @param  'full'|'layout_only'|'blocked'  $status
     * @return array<string, mixed> plan()
     */
    private static function result(string $status, ?array $plan, ?array $execution, array $bindings, array $problems, string $key, array $unperformed, array $build): array
    {
        return ['status' => $status, 'plan' => $plan, 'execution' => $execution, 'bindings' => $bindings, 'problems' => array_values($problems), 'planning_key' => $key, 'unperformed' => $unperformed, 'build' => $build];
    }

    /**
     * @param  array<string, string>  $basis  by limit, its basis (Moto3DBehaviorCatalog::BASES keys, or solver for a value the search chose)
     * @param  string  $given  the code the proof came with, kept when the basis names nothing
     * @return string planner.policy_limit when a limit of the proof is an animation policy of ours, planner.source_conflict when every limit is a source number or an engine limit (geometric impossibility of source-fixed values at the engine's limits)
     */
    public static function proofCode(array $basis, string $given = 'planner.source_conflict'): string
    {
        if (in_array('animation_policy', array_map('strval', $basis), true)) {
            return 'planner.policy_limit';
        }

        return $basis === [] && in_array($given, self::PROOF_CODES, true) ? $given : 'planner.source_conflict';
    }

    /**
     * @param  array<string, mixed>  $fields  CONTRACT §4 fields
     * @return array<string, mixed> a planner problem (Moto3DExecutionCheck::problem())
     */
    private static function problem(string $code, string $message, array $fields): array
    {
        return Moto3DExecutionCheck::problem(['code' => $code, 'message' => $message] + $fields + ['severity' => 'error']);
    }
}
