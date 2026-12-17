<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\Video3DRenderService;
use App\Services\Video\Video3DTaskSupport;
use App\Video\Superyacht\Support\CanonicalJson;
use ReflectionMethod;
use Throwable;

/**
 * The code planner of a 3D shot (moto-3d-shot-planner-v1): makes the plan and the execution of one approved shot from
 * its approved sources with no AI call, then reuses the drafts (Moto3DShotDraft, Moto3DExecutionDraft), the behavior
 * compiler and every check. For each (step, actor) of the approved timeline it reads the situation from structured
 * data first (the work of the step's events, the operating state and the supports, the configurations, the set) and
 * the step's action text second, through the versioned rules (Moto3DPlanningRules); it accepts one clear reading only.
 * It assigns the roles from the model, the design points, the set and the props, the parameters the rules decide, the
 * evidence and the phase; it hands the layout (people, vehicle, props, stances, paths, camera) to the layout solver;
 * it compiles, writes the final state, and runs the gate of the stored path. The result is full (every check passes),
 * layout_only (every remaining error is on a binding proven not performable as the sources time it — proven by the
 * solver after trying its options, or a step shorter than the behavior needs with everything in hand — and no camera,
 * plan or data problem: those actions are listed as not performed) or blocked, every failure classified: our
 * capability (planner.unsupported_action, planner.ambiguous_binding, planner.role_missing, planner.solver_missing,
 * planner.solver_limit, planner.engine_error and the engine codes), a limit of our animation policy the source step
 * is shorter than (planner.policy_limit, with the pointer, the numbers and the policy version: never evidence that the
 * source is wrong) or a proven source conflict (planner.source_conflict: source-fixed values against engine limits
 * only, with the pointer and the numbers). The same sources, continuity, model, libraries, rules and versions always
 * give the same planning key and the same documents.
 */
final class Moto3DShotPlanner
{
    public const VERSION = 'moto-3d-shot-planner-v2';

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
     * @return array{status: 'full'|'layout_only'|'blocked', plan: ?array<string, mixed>, execution: ?array<string, mixed>, bindings: list<array{binding_id: string, behavior_id: ?string, basis: array<string, mixed>, status: 'performed'|'not_performed'|'blocked', problems: list<array<string, mixed>>}>, problems: list<array<string, mixed>>, planning_key: string, unperformed: list<string>, build: array{planner: string, solver: string, rules_sha256: string, tried: int}}
     */
    public function plan(array $source, array $model, array $context = []): array
    {
        $mode = Moto3DRenderPolicy::mode($context['policy'] ?? null);
        $relaxed = Moto3DRenderPolicy::relaxed($mode);
        $key = self::planningKey($source, $model, $context, $this->solverVersion);
        $build = ['planner' => self::VERSION, 'solver' => $this->solverVersion, 'rules_sha256' => Moto3DPlanningRules::sha256(), 'tried' => 0, 'policy' => Moto3DRenderPolicy::pin($mode)];

        try {
            $seen = self::recognise($source, $model, $context);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, [], [self::problem('planner.engine_error', 'Bộ lập kế hoạch lỗi khi đọc nguồn: '.$e->getMessage(), [])], $key, [], $build);
        }

        if (! $seen['ready']) {
            return self::result('blocked', null, null, [], $seen['problems'], $key, [], $build);
        }

        $build['first_frame'] = $seen['first_frame'];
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
            'budget' => Moto3DPlanningRules::budget(array_replace((array) config('video.moto3d.planner.budget', []), (array) ($context['budget'] ?? []))),
            'catalogs' => (array) ($context['catalogs'] ?? []),
            'runtime_check' => is_callable($context['runtime_check'] ?? null) ? $context['runtime_check'] : null,
            'policy' => $mode,
            'source' => $source,
            'unplaced_objects' => $seen['unplaced'],
            'seated_at_start' => $seen['seated_at_start'],
        ];

        try {
            $answer = ($this->solver)($seen['draft'], $seen['execution_draft'], self::solverRows($rows), $model, $solverContext);
        } catch (Throwable $e) {
            return self::result('blocked', null, null, self::views($rows, [], [], false), [self::problem('planner.engine_error', 'Bộ giải bố cục lỗi: '.$e->getMessage(), ['shot_id' => $seen['shot_id']])], $key, [], $build);
        }

        $build['tried'] = is_array($answer) ? (int) ($answer['tried'] ?? 0) : 0;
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
     * The result of a shot in a relaxed mode of the render policy (Moto3DRenderPolicy): the best candidate the solver
     * found is compiled and checked under the policy, every binding performed in full inside its step (compressed when the
     * step is shorter than its natural speed needs: timing.compressed with the speed factor), and what the checks, the
     * solver and its runtime check found is kept as warnings with their evidence. Only an error the policy blocks refuses
     * the shot: a structure the checks refuse, a fixed source value changed, a binding with no compiled motion, an engine
     * error. Never layout_only: no action is left out and no step time is moved.
     *
     * @param  list<array<string, mixed>>  $rows  the recognition of every binding
     * @param  list<array<string, mixed>>  $solverProblems  what the solver reported (its limits, its proofs, the runtime check of the candidate it kept)
     * @param  list<array<string, mixed>>  $carried  the warnings of the recognition
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed> plan(): full with warnings, or blocked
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

        [$errors, $warnings] = Moto3DRenderPolicy::split(self::compressedOnce([...$found, ...$carried]));
        $all = [...$errors, ...$warnings];
        $timing = self::timing($all);
        $build['warnings'] = count($warnings);
        $build['best_effort'] = in_array('planner.best_effort', array_column($warnings, 'code'), true);
        $build['compressed'] = array_keys($timing);

        if ($errors !== []) {
            return self::result('blocked', null, null, self::views($rows, $all, [], false, $timing), $all, $key, [], $build);
        }

        return self::result('full', $gate['plan'], $gate['execution'], self::views($rows, $all, [], true, $timing), $all, $key, [], $build);
    }

    /**
     * One timing.compressed warning per binding: the compiler, the checks and the solver each say in their own words that
     * a step is shorter than its action needs; they are folded into the first, whose actual becomes the speed factor (the
     * largest measured) and every reason with its numbers.
     *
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
            $out[$index]['message'] = "{$id}: hành động được diễn đủ trong đúng thời lượng bước của nguồn, nén lại".($factor === null ? '' : ' (nhanh gấp '.round((float) $factor, 2).' lần tốc độ tự nhiên)').' — không bỏ hành động, không dời thời gian bước. '.$out[$index]['actual']['reasons'][0]['message'];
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
     * The recognition of every binding of a shot, without the solver: the drafts, the situation of each (step, actor), the behavior read from it, the roles, the parameters the rules decide and the ones left to the solver.
     *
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

        if (($w['shot']['native_unbound_camera'] ?? []) !== []) {
            return ['ready' => false, 'problems' => [self::problem('planner.sources_not_ready', 'Chưa có binding camera 3D cho '.implode(', ', $w['shot']['native_unbound_camera']).'; giữ target/look-at nguồn, không thay bằng tâm địa điểm.', ['shot_id' => $shotId, 'path' => '/camera'])], 'shot_id' => $shotId, 'project_id' => $projectId, 'rows' => [], 'unplaced' => [], 'seated_at_start' => []];
        }

        $unresolved = array_filter((array) ($w['shot']['native_unresolved_refs'] ?? []), static fn (string $ref): bool => Moto3DEnvironmentCatalog::builtObject($ref, $w['draft']['document']['environment']) === null);

        if ($unresolved !== []) {
            return ['ready' => false, 'problems' => [self::problem('planner.role_missing', 'Chưa có profile/converter hình học cho '.implode(', ', $unresolved).'; không thay đạo cụ bằng part thiết kế hoặc báo dựng đầy đủ.', ['shot_id' => $shotId, 'path' => '/appearance'])], 'shot_id' => $shotId, 'project_id' => $projectId, 'rows' => [], 'unplaced' => [], 'seated_at_start' => []];
        }

        if (($w['shot']['native_unplaced'] ?? []) !== []) {
            return ['ready' => false, 'problems' => [self::problem('planner.sources_not_ready', 'Khung đầu chưa đặt được các part '.implode(', ', $w['shot']['native_unplaced']).' từ placements/attachments của nguồn; không suy ra đã lắp từ danh mục thiết kế.', ['shot_id' => $shotId, 'path' => '/states/before'])], 'shot_id' => $shotId, 'project_id' => $projectId, 'rows' => [], 'unplaced' => $w['shot']['native_unplaced'], 'seated_at_start' => []];
        }

        foreach ((array) ($context['continuity_in']['characters'] ?? []) as $person) {
            if (is_array($person) && is_string($person['id'] ?? null) && is_string($person['support']['seat_object'] ?? null)) {
                $w['seated_in'][$person['id']] = $person['support']['seat_object'];
            }
        }

        foreach ($w['execution_draft']['document']['bindings'] as $index => $binding) {
            $w['rows'][] = self::bind($w, $binding, $index);
        }

        $first = self::firstFrame($w, $context);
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
        $w['execution_draft']['document'] = self::filled($w);

        return [
            'ready' => true,
            'problems' => $first['errors'],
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
     * What the first_frame of the shot says each person holds at 0 ms (Moto3DFirstFrameState, its versioned rules), made the start state of the shot: a held part is parented to that hand in the plan draft (its centre at the wrist, as the runtime places a part in a hand with no place), a held prop's resource starts in that hand; each with the pointer and the quoted span as evidence. The hand the text names is used; when it names none, the first hand of the person no other prop holds (planner allocation hands), recorded as an assumption. Undetermined readings change nothing (the solver and the seeds keep deciding) and are returned as evidence. A conflict of the text with itself or with the structured shot data blocks. A conflict with the end of the shot before is ours unless that end is source-fixed (continuity_in basis source): the previous plan placed the object (a fill), the source wins, the hold is applied and the problem is kept as a warning.
     *
     * @param  array<string, mixed>  $context  continuity_in
     * @return array{errors: list<array<string, mixed>>, reading: array{rules_sha256: string, held: list<array<string, mixed>>, undetermined: list<array<string, mixed>>, warnings: list<array<string, mixed>>}}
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
            $side = in_array($row['hand'] ?? null, ['l', 'r'], true) ? (string) $row['hand'] : null;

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
                    $w['draft']['document']['assumptions'][] = ['path' => "initial_state.parts.{$partId}", 'value' => $parent, 'basis' => "first_frame ({$evidence['pointer']}) ghi \"{$evidence['value']}\": {$actor} cầm {$partId} ở 0 ms".($side === null ? '; nguồn không nói tay, chọn tay còn trống đầu tiên theo bộ luật' : '')."; tâm của phần ở cổ tay."];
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
     * @return string sha256: and the hash of what a plan is made from: the source fingerprint, the continuity it starts from, the 3D model, the libraries, the rules and the versions of the planner, the solver, the compiler and the checker
     */
    public static function planningKey(array $source, array $model, array $context, string $solverVersion): string
    {
        $continuity = $context['continuity_in'] ?? null;

        return CanonicalJson::hash([
            'version' => self::VERSION,
            'source_fingerprint' => $source['source_fingerprint'] ?? null,
            'continuity_in' => $continuity === null ? null : CanonicalJson::hash($continuity),
            'model_sha256' => 'sha256:'.preg_replace('/^sha256:/', '', (string) ($model['sha256'] ?? '')),
            'catalogs' => [
                'behaviors' => Moto3DBehaviorCatalog::sha256(),
                'props' => Moto3DPropCatalog::sha256(),
                'tolerances' => Moto3DTolerances::sha256(),
                'environment' => $source['layout']['manifest']['catalog_sha256'] ?? Moto3DEnvironmentCatalog::releaseFor(is_array($source['location'] ?? null) ? $source['location'] : null)['sha256'],
            ],
            'rules' => Moto3DPlanningRules::sha256(),
            'policy' => Moto3DRenderPolicy::pin(Moto3DRenderPolicy::mode($context['policy'] ?? null)),
            'first_frame_rules' => Moto3DFirstFrameState::sha256(),
            'solver' => $solverVersion,
            'compiler' => Moto3DBehaviorCompiler::VERSION,
            'checker' => Moto3DExecutionCheck::VERSION,
        ]);
    }

    /**
     * The final state a compiled plan reaches: each part as the tracks and attachments leave it at the end, each person where the tracks leave them, sit_vehicle after a mount (or seated from the start without a dismount), stand after a dismount, crouch while the last action holding a pose at the end is crouch_inspect (or a crouching start with none), else stand.
     *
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
            $plan['final_state']['characters'][] = ['id' => $person['id'], 'position' => $position === null ? $person['position'] : end($position['keys'])['value'], 'heading_deg' => $heading === null ? $person['heading_deg'] : end($heading['keys'])['value'], 'pose' => $pose];
        }

        return $plan;
    }

    /**
     * @return array<string, mixed> what the recognition of a shot reads and fills: the drafts, the shot and its place in the timeline, the scene, the set objects, the parts, the connections, the points, the operating state, the seat each person the shot before left seated sits on (seated_in, filled from continuity_in), and what the bindings so far hold (rows, resources, hands)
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
            'rows' => [],
            'resources' => [],
            'hands' => [],
            'unplaced' => [],
        ];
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
     * @return array<string, mixed> the recognition of one binding: binding_id, step_id, actor, index, behavior_id, rule_id, basis, objects, parameters, open, evidence, phase, problems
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
        $read = $native === null ? Moto3DPlanningRules::read($clause, $situation) : self::nativeReading($native);
        $pointer = self::shotPointer($w).($native === null ? "/action_timeline/{$stepIndex}/action" : "/actions/{$stepIndex}/operation");
        $about = ['shot_id' => $w['shot_id'], 'step_id' => (string) $binding['step_id'], 'actor' => $actor, 'event_ids' => (array) $binding['event_ids'], 'binding_id' => (string) $binding['binding_id'], 'path' => $pointer];
        $row = [
            'binding_id' => (string) $binding['binding_id'],
            'step_id' => (string) $binding['step_id'],
            'actor' => $actor,
            'index' => $index,
            'step_index' => $stepIndex,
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

        $behavior = (array) Moto3DBehaviorCatalog::behavior((string) $read['behavior_id']);
        $plan = (array) Moto3DPlanningRules::behavior((string) $read['behavior_id']);
        $ctx = ['clause' => $clause, 'step' => $step, 'step_index' => $stepIndex, 'actor' => $actor, 'binding' => $binding, 'about' => $about, 'situation' => $situation];
        if ($native === null) {
            self::roles($w, $row, $behavior, (array) $plan['roles'], $ctx);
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

                if (($bindingRole['status'] ?? null) !== 'bound' || ! is_string($ref) || str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) {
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

        if ($row['problems'] === []) {
            self::parameters($w, $row, (array) $plan['parameters'], $ctx);
        }

        if ($row['problems'] === [] && $row['behavior_id'] === 'machine_groove') {
            self::holdOnMachine($w, $row);
            self::grooveRadii($w, $row, $behavior);
        }

        if ($row['behavior_id'] === 'draw_stroke') {
            $tool = $row['objects']['tool'] ?? null;
            if (is_string($tool) && isset($w['resources'][$tool]) && ! isset($w['resources'][$tool]['rotation_deg'])) {
                $w['resources'][$tool]['rotation_deg'] = (array) (Moto3DPlanningRules::allocation()['geometry']['writing_rotation_deg'] ?? [0, 0, 45]);
                $w['resources'][$tool]['assumption'] = trim((string) ($w['resources'][$tool]['assumption'] ?? '').' Tư thế cầm để viết: thân bút nghiêng lên 45°, đầu bút vẫn đi theo nét vẽ.');
            }
        }

        $row['open'] = array_values(array_diff((array) $plan['open'], array_keys($row['parameters'])));
        $row['seeds'] = array_intersect_key($row['seeds'] ?? [], array_flip($row['open']));
        $row['phase'] = $native === null ? self::phase($w, $row) : 'whole';

        return $row;
    }

    private static function nativeReading(array $action): array
    {
        $behavior = $action['execution']['behavior_id'] ?? null;
        $reason = match (true) {
            $action['phase'] !== 'whole' => 'Bộ thực thi chưa giữ được hình học trung gian của action qua cut; không chạy lại từ đầu.',
            ! is_string($behavior) || ! in_array($behavior, Moto3DBehaviorCatalog::ids(), true) => 'Operation chưa có behavior thực thi trong catalog đã ghim.',
            ($action['execution']['missing'] ?? []) !== [] => 'Operation còn thiếu binding hoặc converter đã được nguồn ghi nhận.',
            default => null,
        };

        return ['status' => $reason === null ? 'ok' : 'unsupported', 'behavior_id' => $behavior, 'rule_id' => 'pinned_scene_operation', 'reason' => $reason ?? 'Behavior and roles read directly from the pinned operation catalog.', 'matches' => []];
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
     * Resolves every role the rules give the behavior: props first (they need only the clause), then the others in the order of the rules, a role waiting on another one until that one is resolved.
     *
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
     * @param  array<string, mixed>  $option  one way to fill a role (from: prop, set_object, set_joint, seat_support, character_named, vehicle_named, vehicle, vehicle_if, light, work_part, work_connection, camera_part_connection, joint_child_part, frame_point, support, rider_point, gear, worn, earlier_resource, earlier_support, earlier_destination, part_kind, joint_part, part_connection)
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
     * A prop of the shot, made once per prop (id tool:<prop_id>, the same in every shot) with the parent the rules suggest for its first use: the actor's free hand, the object or part of another role (filled once that role is resolved), the vehicle, else the world for the solver to place.
     *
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

    /** @return ?string hand:<actor>.r or .l, the first hand of the actor no earlier prop holds at the start, null when both do */
    private static function freeHand(array &$w, string $actor, string $id): ?string
    {
        foreach ((array) (Moto3DPlanningRules::allocation()['hands'] ?? ['r', 'l']) as $hand) {
            if (! isset($w['hands'][$actor][$hand]) || $w['hands'][$actor][$hand] === $id) {
                $w['hands'][$actor][$hand] = $id;

                return "hand:{$actor}.{$hand}";
            }
        }

        return null;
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
     * A seat of the set to sit down on or stand up from: the chairs and stools of the instance (seat_kind), kept to the one
     * the clause names (narrowNamed()), then, for occupied (stand_up), to the one the actor sits on (their sit_down earlier
     * in the shot, else the seat the shot before left them on), else to one nobody else sits on. Seats still alike are
     * ambiguous; none is missing. The support point is the centre of the seat pan, at seat_height_m (else the height of the seat).
     *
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
     * An object of the set for a role: of the kinds the rules accept (any when none), kept by the preferences of the rules in order — destination (the object the actor walked to earlier in the shot), named (most words of the clause in its name), shot (an object an earlier binding of the shot uses), presentation (its name has the word of how the vehicle is shown), props (its name shares a word with a prop of the binding), condition (in use) — until one is left. Names and conditions are compared as labels (equal tokens), never read for meaning.
     *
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
     * The design connection of a part — with that parent when one is given, else the only one of the part (of the kinds given) — as its interaction point in the vehicle frame (point:Jnn) or in the frame of the part (point:Jnn_Pnn).
     *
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
    private static function riderPoint(array $w, string $kind, ?string $side): array
    {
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

    /**
     * The gear of a slot (head, hand_l, hand_r): for a binding that puts it on, the gear the clause names or the actor wears at the end of the shot, held at the start in the hand the allocation gives; for a worn role, the gear the actor wears from the start (continuity_start), on the vehicle for a rider seated at the start, the gloves on the hands.
     *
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

    /**
     * The parameters the rules decide for a binding: from the clause (choices), from the structured sources (engine, lights, seated, continues, portion and speed, joint id and limit, joint axis), and the screen state carried from an earlier gesture on the same screen. A value the rules cannot read is a problem; a value the rules leave at null is not written (the library default holds).
     */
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
                    $value = self::drawPath($w, $drawOn, (string) ($row['parameters']['mark'] ?? 'stroke'));
                    $sketch = ($row['parameters']['mark'] ?? 'stroke') === 'stroke' && $w['presentation'] === 'drawing' ? Moto3DSketchPath::forShot($w['shot'], $w['design_parts'], $w['model_parts'], str_starts_with($drawOn, 'object:') ? ($w['components'][substr($drawOn, 7)] ?? null) : null, str_starts_with($drawOn, 'tool:') ? ($w['resources'][$drawOn] ?? null) : null, (float) (Moto3DPlanningRules::allocation()['geometry']['stroke']['lift_m'] ?? 0)) : null;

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

            if ($value !== null && ($rule['seed'] ?? false) === true) {
                $row['seeds'][$name] = $value;
            } elseif ($value !== null) {
                $row['parameters'][$name] = $value;
            }
        }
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
     * A seed for the solver, in the frame of the surface: a stroke on a design sketch (the shot presents the vehicle as a drawing) is the top profile of the drawn body parts from the approved design on the paper of the surface (Moto3DSketchPath; null when the design cannot define it), a signature on a sheet prop and any other stroke the geometry template of the allocation (a stroke across the top of an object of the set: along its width, a quarter of its depth toward its front edge); null when the surface gives no size (an object the set does not place).
     *
     * @return ?list<list<float>>
     */
    private static function drawPath(array $w, string $surface, string $mark): ?array
    {
        $geometry = (array) (Moto3DPlanningRules::allocation()['geometry'] ?? []);
        $round = static fn (array $points): array => array_map(static fn (array $p): array => array_map([self::class, 'r6'], $p), $points);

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
     * A seed for the solver: the path a cloth runs on a part, in the frame of the part — a ring on its outer face (the face of its thinnest side away from the middle of the vehicle) when the clause says it goes around, else a strip along its top from the design point of the part the clause names (or its front end) to its other design point (or its rear end).
     *
     * @return ?array{path: list<list<float>>, normal: list<float>}
     */
    private static function wipePath(array $w, string $surface, string $clause): ?array
    {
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
     * A seed for the solver: an arc seam across the top of a part, in its frame, from the geometry template of the allocation.
     *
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
     * A seed for the solver on a screen of the set, in its frame, from the touch point the prop catalogue gives the screen component and the screen template of the allocation (offsets as shares of its width and height): touch_at (the touch point, the start of the measure for a drag), trace (a turn), measure_from / measure_to (a drag); null when the screen has no size in the set or the gesture does not use it.
     *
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
     * A seed for the solver: where a slide across the support ends, in the frame of the support (its top, a share of its depth past the middle), and the start of the object on the support when it has none (the same share on the other side).
     *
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
     * The rings a groove may cut on the face of each part it targets: the outer radius inside the face (the circle the face holds around the origin of the part, in the plane across the face normal, less GROOVE_EDGE_M), so the tool tip never leaves the part; the inner radius kept below it. The library defaults stay when the face is larger; a part with no extent keeps them too.
     *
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

    /**
     * The parts a machine works on (machine_groove targets off the motorcycle) held by the machine at the first frame: parent the machine, each face at the tool tip at its carriage travel of the allocation (the face toward the face normal seed, the cross travel of the allocation), as the prop catalogue gives the tool tip on the machine top. Where a part stands the sources leave open; the solver does not derive a part held by a machine.
     */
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
     * An object of the set a role names that the environment instance lacks (no footprint), placed from its kind, its zone and the structured set: in a zone with an object it can stand on (a table, a bench), on that object — the one nearest the middle of the zone when there are several — its height on top of it, facing as the set says, its width and depth from the allocation; else, for a kind the allocation hangs on a wall (a screen) with a facing, against the inner face of the wall it backs onto (the wall whose outward heading is the opposite of its facing), centred along the wall on its zone, else on the work zone nearest that wall, its top, width and depth from the allocation. Each with an assumption naming the source fields it rests on. Appended to the plan draft; else it stays unplaced for the solver.
     *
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
     * A set object of a kind the allocation hangs on a wall (allocation.unplaced.wall), with no support in its zone or no zone: against the inner face of the wall of the instance whose outward heading is the opposite of its facing, its middle along the wall on its zone, else on the work zone of the set nearest that wall, else the middle of the wall, kept inside the wall; its top at wall.top_m (at least its height), its width its height times wall.width_per_height, its depth wall.depth_m. Appended with an assumption.
     *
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
                'behavior_version' => (int) (Moto3DBehaviorCatalog::behavior($row['behavior_id'])['version'] ?? 1),
                'phase' => $row['phase'],
                'objects' => (object) $row['objects'],
                'parameters' => (object) ($row['parameters'] + ($row['seeds'] ?? [])),
                'evidence' => array_values(array_map('unserialize', array_unique(array_map('serialize', $row['evidence'])))),
            ]);

            foreach ($row['objects'] as $ref) {
                if (str_starts_with((string) $ref, 'point:') && isset($w['points'][$ref])) {
                    $points[$ref] = $w['points'][$ref];
                }
            }
        }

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
     * The gate of the stored path on what the solver filled: the fixed values of the execution draft, the compile, the final state, the plan check against its draft and the plan gate, and the data, executable and camera layers.
     *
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
     * The bindings the shot cannot perform as the sources time them, when they carry every error left: no camera problem, no plan or data problem, every compile and executable error on one of them. Proven means either the solver proved it after trying the options it is allowed (a problem of PROOF_CODES with the binding: walks, carries, supports apart), or the approved step is shorter than the least the behavior needs with every object already in hand. That last one is a source number against a minimum of our animation policy (the library), never evidence that the source is wrong: planner.policy_limit. A solver proof is planner.source_conflict only when every limit of its basis is a source number or an engine limit (proofCode()); one resting on an animation policy is planner.policy_limit. Both may make the shot layout-only, each under its own code. A duration problem of the compiler that neither proves (a walk the solver did not prove too long) stays our capability.
     *
     * @param  array<string, array<string, mixed>>  $proven  the proof problems of the solver (PROOF_CODES), by binding id
     * @return ?array<string, array<string, mixed>> a planner.policy_limit or planner.source_conflict problem by binding id, null when the shot is not layout-only
     */
    private static function provenDurations(array $gate, array $rows, array $seen, array $proven): ?array
    {
        $bindings = (array) $seen['execution_draft']['document']['bindings'];
        $short = [];

        foreach ($rows as $row) {
            $behavior = Moto3DBehaviorCatalog::behavior((string) $row['behavior_id']);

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
     * @return list<array<string, mixed>> the bindings as the result lists them: not_performed when a layout-only plan keeps them out, performed in a plan that is made, blocked with their own problems in a plan that is not, else not_performed
     */
    private static function views(array $rows, array $problems, array $unperformed, bool $made, ?array $timing = null): array
    {
        return array_map(static function (array $row) use ($problems, $unperformed, $made, $timing): array {
            $own = [...$row['problems'], ...array_values(array_filter($problems, static fn (array $problem): bool => ($problem['binding_id'] ?? null) === $row['binding_id']))];
            $refused = array_filter($own, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error') !== [];

            return [
                'binding_id' => $row['binding_id'],
                'behavior_id' => $row['behavior_id'],
                'basis' => $row['basis'],
                'status' => match (true) {
                    in_array($row['binding_id'], $unperformed, true) => 'not_performed',
                    $refused && ! $made => 'blocked',
                    $made => 'performed',
                    default => 'not_performed',
                },
                'problems' => $own,
            ] + ($timing === null ? [] : ['timing' => $timing[$row['binding_id']] ?? ['compressed' => false, 'speed_factor' => null]]);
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
     * The code of a proof that a binding cannot be performed as the sources time it, from the basis of its limits.
     *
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
        return Moto3DExecutionCheck::problem(['code' => $code, 'severity' => 'error', 'message' => $message] + $fields);
    }
}
