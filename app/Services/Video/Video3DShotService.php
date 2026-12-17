<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Models\Video3DShotPlan;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto3D\Moto3DBehaviorCompiler;
use App\Video\Moto3D\Moto3DCameraBindings;
use App\Video\Moto3D\Moto3DCameraCheck;
use App\Video\Moto3D\Moto3DCameraCompiler;
use App\Video\Moto3D\Moto3DCharacterBody;
use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\Moto3DExecutionCheck;
use App\Video\Moto3D\Moto3DExecutionDraft;
use App\Video\Moto3D\Moto3DPlanningRules;
use App\Video\Moto3D\Moto3DPropCatalog;
use App\Video\Moto3D\Moto3DRenderPolicy;
use App\Video\Moto3D\Moto3DRuntimeCheck;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DShotLayoutSolver;
use App\Video\Moto3D\Moto3DShotPlanCheck;
use App\Video\Moto3D\Moto3DShotPlanner;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DTolerances;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The 3D motion plan of one approved shot (Moto3DShotPlan@1.0.0), made by code: the code planner (Moto3DShotPlanner) reads the
 * approved shot, its scene, the approved environment and the 3D model in use, copies every source number and plans the plan and
 * the execution of the shot (buildFromSources(), planByCode()); no model is called and nothing is paid. The pair is stored in
 * one revision: the behavior compiler writes the motion into the plan first, the plan hash keeps its rule, the execution then
 * pins the plan and the 3D model and is hashed (II.3). A person approves a plan, which comes into use by an exact id under a
 * version check; approveSet() approves the prepared revisions of a whole film at once or none; planningNeeds() tells which shots
 * reuse a valid plan, which the code planner plans and which are blocked. A plan whose sources changed is marked "cần cập nhật"
 * and its approved history stays. A plan a paid run made before that run was removed is read, approved and exported as it is.
 */
final class Video3DShotService
{
    /** @var string the version of the gate an execution passes when it is stored: the fixed values of its draft, the behavior compiler, the plan check of the compiled plan, the execution check and the camera check */
    public const EXECUTION_GATE = 'moto-3d-shot-execution-gate-v1';

    /** @var string planningNeeds(): a valid plan with its execution on the sources of now is reused */
    public const NEED_REUSABLE = 'reusable';

    /** @var string planningNeeds(): nothing can be planned until a source or the release is fixed */
    public const NEED_BLOCKED = 'blocked';

    /** @var string planningNeeds(): the code planner plans the shot from its sources, free and without any model */
    public const NEED_CODE = 'needs_code';

    /** @var string planningNeeds(): the shot has a plan of camera and layout only on the sources of now — an auxiliary reference, never a shot performed in full */
    public const NEED_LAYOUT_ONLY = 'layout_only';

    /** @var string a plan made by the code planner (Moto3DShotPlanner) from the approved sources, free */
    public const MODE_CODE = 'code';

    /** @var string the reference kind of a plan that shows set, vehicle, people and the camera path of the sources but leaves actions it cannot perform not performed */
    public const LAYOUT_ONLY = 'layout_only';

    private const LOG = 'moto 3d shot';

    /**
     * @param  ?Video3DModelRepositoryInterface  $models  the 3D model revisions a stored plan and its execution are compiled and checked on; null takes the bound repository
     * @param  ?\Closure(array<string, mixed>, array<string, mixed>, array<string, mixed>): array<string, mixed>  $planner  the code planner of a shot (Moto3DShotPlanner::plan()); null takes it
     * @param  ?Moto3DCameraBindings  $cameraBindings  what reads the bindings of a typed camera from the runtime and compiles it; null takes one
     */
    public function __construct(
        private readonly Video3DShotPlanRepositoryInterface $plans,
        private readonly Video3DSourceService $sources,
        private readonly Video3DTaskSupport $support,
        private readonly ?Video3DModelRepositoryInterface $models = null,
        private readonly ?\Closure $planner = null,
        private readonly ?Moto3DCameraBindings $cameraBindings = null,
    ) {}

    /**
     * @return array<string, mixed> what the block "Tham chiếu chuyển động 3D" of one shot shows; reading it writes nothing and calls no model:
     *                              supported, error, shot_id, sources {ready, missing, gaps, location_id, environment_fingerprint, plate, characters, shot_token, scene_token, source_fingerprint, shot {purpose, camera} of the approved ShotSpec as stored},
     *                              model ?{id, sha256, status, lock_version, manifest} (the approved 3D model in use), in_use ?plan (with plan), latest ?plan (with plan),
     *                              revisions list<plan>, operation_id string
     */
    public function panel(string $projectId, string $shotId): array
    {
        try {
            $offline = Video3DTaskSupport::offline();

            if ($offline !== null) {
                throw new RuntimeException($offline);
            }

            $this->support->workflow($projectId);
        } catch (RuntimeException $e) {
            return ['supported' => false, 'error' => $e->getMessage(), 'shot_id' => $shotId, 'sources' => null, 'model' => null, 'in_use' => null, 'latest' => null, 'revisions' => [], 'operation_id' => (string) Str::uuid()];
        }

        $sources = $this->sources->forShot($projectId, $shotId);
        $fingerprint = $sources['source_fingerprint'];
        $revisions = $this->plans->shotPlansOfShot($projectId, $shotId);
        $inUse = $revisions->firstWhere('is_selected', true);

        return [
            'supported' => true,
            'error' => null,
            'shot_id' => $shotId,
            'sources' => array_intersect_key($sources, array_flip(['ready', 'missing', 'gaps', 'location_id', 'environment_fingerprint', 'plate', 'characters', 'shot_token', 'scene_token', 'source_fingerprint']))
                + ['shot' => array_intersect_key((array) ($sources['shot'] ?? []), array_flip(['purpose', 'camera']))],
            'model' => $sources['model'],
            'in_use' => $shown = $inUse === null ? null : self::view($inUse, $fingerprint, true),
            'latest' => match (true) {
                $revisions->first() === null => null,
                $shown !== null && $shown['id'] === (string) $revisions->first()->id => $shown,
                default => self::view($revisions->first(), $fingerprint, true),
            },
            'revisions' => $revisions->map(static fn (Video3DShotPlan $plan): array => self::view($plan, $fingerprint, false))->values()->all(),
            'operation_id' => (string) Str::uuid(),
        ];
    }

    /**
     * The one document requested by the viewer. History and the other revision's document are not needed to build a scene.
     * The same ownership, latest/selected restriction and source checks as panel() apply.
     *
     * @return ?array<string, mixed>
     */
    public function preview(string $projectId, string $shotId, string $planId): ?array
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) {
            throw new RuntimeException($offline);
        }

        $this->support->workflow($projectId);
        $plan = $this->plans->findForProject($projectId, $planId);

        if ($plan === null || (string) $plan->shot_id !== $shotId || ! is_array($plan->plan_json)) {
            return null;
        }

        if (! $plan->is_selected && (string) $this->plans->latestOfShot($projectId, $shotId)?->id !== $planId) {
            return null;
        }

        $sources = $this->sources->forShot($projectId, $shotId);

        return self::view($plan, $sources['source_fingerprint'], true);
    }

    /**
     * Plans the 3D motion of one approved shot by code, free and without any model (planByCode()), as the block of the shot asks.
     *
     * @param  string  $operationId  the uuid of the click: a retry of it returns the plan it made
     * @param  ?string  $actorId  the admin who clicked
     * @return Video3DShotPlan the proposed plan the code planner made of the sources of now, or the one of the same planning key it reuses
     *
     * @throws RuntimeException in Vietnamese when the shot cannot be planned by code (with its problems by code), the sources are not ready, or they or the click changed while it planned (code 409); nothing is stored
     */
    public function buildFromSources(string $projectId, string $shotId, string $operationId, ?string $actorId): Video3DShotPlan
    {
        $built = $this->planByCode($projectId, $shotId, $operationId, $actorId);

        return $built['plan'] ?? throw new RuntimeException($built['message']);
    }

    /**
     * The 3D plan of one approved shot made by code, free (WAVE 4): the code planner (Moto3DShotPlanner::plan()) reads the approved
     * sources of the shot (Video3DSourceService::forExecution()), the 3D model in use, the end state of the shot before it when the
     * sources link the two, the search budget, the catalogues and the runtime check of its best candidates (Moto3DRuntimeCheck:
     * node, no browser, at most budget.runtime_checks of them), and calls no model. What it plans passes the gate and is stored
     * (storeWithExecution()) with no run (stage_id null) and validation_json.build =
     * {method code, planner, solver, rules_sha256, planning_key, operation_ids, layout_only, unperformed, bindings}. The project row
     * is held through the commit: a retry of the same operation returns the plan it made, a plan of the same planning key is
     * reused (two clicks at once make one revision), an approved revision is never rewritten, and sources that changed while it
     * planned make none. A plan of camera and layout only (sources proven to conflict) is stored as such, never as a shot
     * performed in full. A shot code cannot plan is blocked with its problems.
     *
     * @param  string  $operationId  the uuid of the click or of the run of a batch
     * @param  ?string  $actorId  the admin it is made for
     * @return array{status: string, plan: ?Video3DShotPlan, reused: bool, planning_key: ?string, unperformed: list<string>, problems: list<array<string, mixed>>, message: string} full or layout_only with the plan, or blocked with every problem of the planner or the gate (CONTRACT §4, planner.* for what the planner could not do) and why in Vietnamese
     *
     * @throws RuntimeException in Vietnamese when the module is off, the click has no valid id, the sources are not ready, the planner stopped on an error, or the sources or the click changed while it planned (code 409); nothing is stored
     */
    public function planByCode(string $projectId, string $shotId, string $operationId, ?string $actorId): array
    {
        if (($offline = Video3DTaskSupport::offline() ?? Video3DTaskSupport::executionOffline()) !== null) {
            throw new RuntimeException($offline);
        }

        if (! Str::isUuid($operationId)) {
            throw new RuntimeException('Thiếu mã thao tác hợp lệ — tải lại trang.');
        }

        $this->support->workflow($projectId);
        $read = $this->sources->forExecution($projectId, $shotId);

        if (! $read['ready'] || ! is_array($read['execution_inputs'] ?? null)) {
            throw new RuntimeException(implode(' ', (array) ($read['ready'] ? ($read['execution_missing'] ?? []) : $read['missing'])) ?: 'Chưa đủ nguồn đã duyệt để lập kế hoạch 3D của '.$shotId.'.');
        }

        $fingerprint = (string) $read['source_fingerprint'];
        $done = $this->plans->codeOperation($projectId, $operationId);

        if ($done !== null) {
            if ((string) $done->shot_id !== $shotId || ! hash_equals((string) $done->source_fingerprint, $fingerprint) || ! in_array($done->status, [Video3DShotPlan::STATUS_PROPOSED, Video3DShotPlan::STATUS_APPROVED], true)) {
                throw new RuntimeException('Mã thao tác này thuộc một lần lập trên nguồn trước — tải lại khối rồi lập bản mới.', 409);
            }

            return self::codeOutcome($done, true);
        }

        $model = (array) $read['model'];
        $record = $this->models()->findForProject($projectId, (string) ($model['id'] ?? ''));

        if ($record === null || ! is_array($record->manifest_json) || $record->manifest_json === []) {
            throw new RuntimeException('Mô hình Moto 3D đang dùng không còn dữ liệu dựng — chưa lập được kế hoạch 3D của '.$shotId.'.');
        }

        $draft = Moto3DShotDraft::build($projectId, (array) $read['shot'], $read['location'], $model, (array) $read['sources'], Moto3DCharacterBody::castForShot($read, Video3DRenderService::ASSET_SET), $read['layout'] ?? null);
        $executionDraft = Moto3DExecutionDraft::build((array) $read['shot'], $draft, $model, (array) $read['execution_inputs']);
        $planContext = ['fixed' => $draft['fixed'], 'context' => $draft['context'], 'model' => ['parts' => self::modelIndex((array) $model['manifest'])]];
        $budget = (array) config('video.moto3d.planner.budget', []);
        $policy = Moto3DRenderPolicy::pin();
        $planContext['policy'] = $policy;
        $context = [
            'project_id' => $projectId,
            'continuity_in' => $this->continuityIn($projectId, $shotId, $read),
            'budget' => $budget,
            'policy' => $policy,
            'catalogs' => ['behaviors' => Moto3DBehaviorCatalog::document(), 'props' => Moto3DPropCatalog::document(), 'tolerances' => Moto3DTolerances::document(), 'environment' => Moto3DEnvironmentCatalog::forEnvironment($draft['document']['environment'])],
            'runtime_check' => (new Moto3DRuntimeCheck)->callback(array_values((array) ($draft['context']['steps'] ?? [])), Moto3DCameraCheck::sourceContext((array) $read['shot']), (array) $model['manifest'], (int) (Moto3DPlanningRules::budget($budget)['runtime_checks'] ?? 0), ['policy' => $policy, 'bodies' => $draft['context']['bodies'] ?? []]),
        ];

        try {
            $result = ($this->planner ?? (new Moto3DShotPlanner)->plan(...))($read, $model, $context);
        } catch (\Throwable $e) {
            Log::error(self::LOG.': the code planner stopped', ['project_id' => $projectId, 'shot_id' => $shotId, 'exception' => $e]);

            throw new RuntimeException('Bộ lập kế hoạch bằng code dừng vì lỗi khi lập '.$shotId.': '.Str::limit($e->getMessage(), 400).' — chưa lưu gì, không gọi AI.', 0, $e);
        }

        $status = (string) ($result['status'] ?? '');
        $key = is_string($result['planning_key'] ?? null) && $result['planning_key'] !== '' ? $result['planning_key'] : null;
        $unperformed = $status === self::LAYOUT_ONLY ? array_values(array_unique(array_map('strval', (array) ($result['unperformed'] ?? [])))) : [];
        $problems = array_values(array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem(['shot_id' => $problem['shot_id'] ?? $shotId] + $problem + ['code' => 'planner.blocked']), array_filter((array) ($result['problems'] ?? []), 'is_array')));

        if (! in_array($status, ['full', self::LAYOUT_ONLY], true) || ! is_array($result['plan'] ?? null) || ! is_array($result['execution'] ?? null) || $key === null || ($status === self::LAYOUT_ONLY && $unperformed === [])) {
            return self::codeBlocked($shotId, $key, $problems === [] ? [Moto3DExecutionCheck::problem(['code' => 'planner.blocked', 'shot_id' => $shotId, 'message' => 'Bộ lập kế hoạch bằng code không trả kế hoạch dùng được cho '.$shotId.'.'])] : $problems);
        }

        $check = Moto3DShotPlanCheck::check((array) $result['plan'], $planContext);

        if (($check['ok'] ?? false) !== true) {
            return self::codeBlocked($shotId, $key, array_map(static fn (string $error): array => Moto3DExecutionCheck::problem(['code' => 'planner.check_failed', 'shot_id' => $shotId, 'message' => 'Kế hoạch bộ lập bằng code trả về chưa đạt kiểm cấu trúc: '.$error]), array_values((array) ($check['errors'] ?? []))));
        }

        if (MotoShotFilmSource::typedCamera((array) $read['shot'])) {
            try {
                $camera = self::withCameraPlan(
                    $this->cameraBindings ?? new Moto3DCameraBindings,
                    (array) $read['shot'],
                    (array) ($read['execution_inputs']['pins']['camera_catalog'] ?? []),
                    (array) $result['plan'],
                    (array) $result['execution'],
                    (array) $model['manifest'],
                    array_values((array) ($draft['context']['steps'] ?? [])),
                    ['policy' => $policy, 'bodies' => $draft['context']['bodies'] ?? []] + ($unperformed === [] ? [] : ['layout_only' => $unperformed]),
                );
            } catch (\Throwable $e) {
                Log::error(self::LOG.': the camera compiler stopped', ['project_id' => $projectId, 'shot_id' => $shotId, 'exception' => $e]);

                throw new RuntimeException('Bộ biên dịch camera dừng vì lỗi khi lập '.$shotId.': '.Str::limit($e->getMessage(), 400).' — chưa lưu gì, không gọi AI.', 0, $e);
            }

            if ($camera['problems'] !== []) {
                return self::codeBlocked($shotId, $key, $camera['problems']);
            }

            $result['plan'] = $camera['plan'];
        }

        $reused = false;
        [$plan, $outcome, $refused] = $this->storeWithExecution($projectId, $record, (array) $result['plan'], (array) $result['execution'], [
            'applied' => self::appliedOn($planContext, Moto3DCameraCheck::sourceContext((array) $read['shot'])) + ['policy' => $policy],
            'fixed' => $executionDraft['fixed'],
            'plan_context' => $planContext,
            'previous' => (array) $result['execution'],
        ], [
            'shot_id' => $shotId,
            'fingerprint' => $fingerprint,
            'stale' => false,
            'stage_id' => null,
            'based_on_id' => null,
            'feedback' => null,
            'created_by' => $actorId !== null && Str::isUuid($actorId) ? $actorId : null,
            'check' => $check,
            'gaps' => [...$draft['gaps'], ...$read['gaps']],
            'build' => [
                'method' => self::MODE_CODE,
                'policy' => $policy,
                'warnings' => array_values(array_filter($problems, static fn (array $problem): bool => ($problem['severity'] ?? 'error') !== 'error')),
                ...array_replace(self::codeVersions(), array_intersect_key(array_filter((array) ($result['build'] ?? []), 'is_string'), self::codeVersions())),
                'tried' => (int) ($result['build']['tried'] ?? 0),
                'planning_key' => $key,
                'operation_ids' => [$operationId],
                'layout_only' => $status === self::LAYOUT_ONLY,
                'unperformed' => $unperformed,
                'bindings' => array_values(array_filter((array) ($result['bindings'] ?? []), 'is_array')),
            ],
            'unperformed' => $unperformed,
        ], ' — chưa có bản đề xuất; không gọi AI.', function () use ($projectId, $shotId, $operationId, $fingerprint, $key, &$reused): ?Video3DShotPlan {
            $current = $this->sources->forShot($projectId, $shotId);

            if (! $current['ready'] || ! hash_equals($fingerprint, (string) $current['source_fingerprint'])) {
                throw new RuntimeException('Nguồn của '.$shotId.' đã đổi trong lúc lập bằng code — tải lại khối rồi lập từ nguồn hiện hành.', 409);
            }

            $previous = $this->plans->codeOperation($projectId, $operationId);

            if ($previous !== null && ((string) $previous->shot_id !== $shotId || ($previous->validation_json['build']['planning_key'] ?? null) !== $key || ! in_array($previous->status, [Video3DShotPlan::STATUS_PROPOSED, Video3DShotPlan::STATUS_APPROVED], true))) {
                throw new RuntimeException('Mã thao tác này thuộc một lần lập trên nguồn trước — tải lại khối rồi lập bản mới.', 409);
            }

            $cached = $previous ?? $this->plans->codeBuild($projectId, $shotId, $key);

            if ($cached === null) {
                return null;
            }

            $reused = true;
            $validation = (array) $cached->validation_json;
            $operations = array_values((array) ($validation['build']['operation_ids'] ?? []));

            if ($cached->status === Video3DShotPlan::STATUS_PROPOSED && ! in_array($operationId, $operations, true)) {
                $validation['build']['operation_ids'] = [...$operations, $operationId];
                $this->plans->saveRecord($cached, ['validation_json' => $validation]);
            }

            return $cached;
        });

        if ($plan === null) {
            return self::codeBlocked($shotId, $key, $refused === [] ? [Moto3DExecutionCheck::problem(['code' => 'planner.check_failed', 'shot_id' => $shotId, 'message' => $outcome])] : array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem(['shot_id' => $problem['shot_id'] ?? $shotId] + $problem), $refused), $outcome);
        }

        if (! $reused) {
            $this->markStale($projectId, $shotId);
        }

        return self::codeOutcome($plan, $reused);
    }

    /**
     * The plan of a shot whose camera is typed (moto-shots-handoff-v2) with its compiled camera: the pair is compiled as the
     * gate compiles it, the runtime gives where every reference the camera binds is on each frame, Moto3DCameraCompiler
     * solves the camera of the shot on them, and the plan takes it as camera.plan with camera.start set to the camera of its
     * first frame. Nothing is bent to pass: every error of the compiler is a problem and the plan is given back unchanged.
     *
     * @param  array<string, mixed>  $shot  the approved shot of moto-shots-handoff-v2
     * @param  array<string, mixed>  $pin  the pin of the camera catalog its shot plan was checked under
     * @param  array<string, mixed>  $plan  the plan the code planner laid out
     * @param  array<string, mixed>  $execution  its execution
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model in use
     * @param  list<array<string, mixed>>  $steps  the approved action timeline of the shot
     * @param  array<string, mixed>  $context  policy, bodies and, for a plan of camera and layout only, layout_only
     * @return array{plan: array<string, mixed>, problems: list<array<string, mixed>>}
     */
    private static function withCameraPlan(Moto3DCameraBindings $bindings, array $shot, array $pin, array $plan, array $execution, array $manifest, array $steps, array $context): array
    {
        [$compiledPlan, $compiledExecution] = Moto3DRuntimeCheck::compiled($plan, $execution, $manifest, $steps, Moto3DCameraCheck::sourceContext($shot), $context);
        $camera = $bindings->plan($shot, $pin, $compiledPlan, $compiledExecution, $manifest, $context);

        if ($camera['plan'] === null || $camera['problems'] !== []) {
            return ['plan' => $plan, 'problems' => $camera['problems']];
        }

        $opening = Moto3DCameraCompiler::stateAtFrame($camera['plan'], 0.0);
        $plan['camera']['plan'] = $camera['plan'];
        $plan['camera']['start'] = ['position' => $opening['position'], 'look_at' => $opening['look_at'], 'focal_mm' => $opening['focal_mm'], 'focus_m' => $opening['focus_m'], 'aperture' => $opening['aperture']];

        return ['plan' => $plan, 'problems' => []];
    }

    /**
     * @return array{planner: string, solver: string, rules_sha256: string} the code that plans a shot now: the planner, the layout solver and the recognition rules it reads
     */
    private static function codeVersions(): array
    {
        return ['planner' => Moto3DShotPlanner::VERSION, 'solver' => Moto3DShotLayoutSolver::VERSION, 'rules_sha256' => Moto3DPlanningRules::sha256()];
    }

    /**
     * @return array{status: string, plan: Video3DShotPlan, reused: bool, planning_key: ?string, unperformed: list<string>, problems: list<array<string, mixed>>, message: string} planByCode() of a plan stored by the code planner
     */
    private static function codeOutcome(Video3DShotPlan $plan, bool $reused): array
    {
        $layoutOnly = self::isLayoutOnly($plan);
        $unperformed = self::unperformedOf($plan);

        return [
            'status' => $layoutOnly ? self::LAYOUT_ONLY : 'full',
            'plan' => $plan,
            'reused' => $reused,
            'planning_key' => is_string($plan->validation_json['build']['planning_key'] ?? null) ? $plan->validation_json['build']['planning_key'] : null,
            'unperformed' => $unperformed,
            'problems' => [],
            'warnings' => array_values((array) ($plan->validation_json['build']['warnings'] ?? [])),
            'message' => ($reused ? 'Dùng lại kế hoạch 3D bản '.$plan->revision.' lập bằng code trên đúng nguồn này' : 'Đã lập bằng code kế hoạch 3D bản '.$plan->revision.' (đề xuất)').' của '.$plan->shot_id
                .($layoutOnly ? ' — chỉ camera và bố cục, chưa diễn: '.implode(', ', $unperformed).'; không tính là shot đã diễn xong.' : ' — đã lập chuyển động cho mọi bước; xem trước và các cảnh báo rồi duyệt.').' Không gọi AI, không tính tiền.',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $problems  why, each a problem of CONTRACT §4
     * @return array{status: string, plan: null, reused: bool, planning_key: ?string, unperformed: list<string>, problems: list<array<string, mixed>>, message: string} planByCode() of a shot the code planner could not plan: nothing stored, no AI called
     */
    private static function codeBlocked(string $shotId, ?string $key, array $problems, ?string $message = null): array
    {
        $errors = array_values(array_filter($problems, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error'));

        return [
            'status' => 'blocked',
            'plan' => null,
            'reused' => false,
            'planning_key' => $key,
            'unperformed' => [],
            'problems' => $problems,
            'message' => $message ?? 'Chưa lập được '.$shotId.' bằng code — '.count($errors).' vấn đề: '.implode(' | ', array_map(static fn (array $problem): string => '['.$problem['code'].'] '.$problem['message'], array_slice($errors === [] ? $problems : $errors, 0, 4))).'. Chưa lưu gì, không gọi AI.',
        ];
    }

    /**
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @return ?array{shot_id: string, links: list<array{binding_id: string, continues: array<string, mixed>}>, at_ms: int, frame: array{kind: string, basis: string}, characters: list<array<string, mixed>>, parts: list<array<string, mixed>>, vehicle: array{position: mixed, heading_deg: mixed}} the state of the shot before this one in the approved timeline (Moto3DShotLayoutSolver continuity_in), when its execution links an action into this shot (a binding whose continues, fixed by the execution draft from the approved sources, names it): read from the plan in use of that shot, else its newest proposal, with an execution, at the end of the range the timeline uses of it (used_start_ms + used_duration_ms of its row, SPEC II.5) by continuityState(), in the world when both shots stand in the same set, else in the frame of the vehicle of that plan; null when the shot opens the timeline, the sources link nothing or that shot has no such plan yet
     */
    private function continuityIn(string $projectId, string $shotId, array $read): ?array
    {
        $timeline = array_values(array_filter((array) ($read['execution_inputs']['timeline'] ?? $read['execution_inputs']['timeline_index'] ?? []), 'is_array'));
        $at = array_search($shotId, array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $timeline), true);

        if ($at === false || $at === 0) {
            return null;
        }

        $before = $timeline[$at - 1];
        $revisions = $this->plans->shotPlansOfShot($projectId, (string) $before['id']);
        $plan = $revisions->first(static fn (Video3DShotPlan $plan): bool => $plan->is_selected && $plan->status === Video3DShotPlan::STATUS_APPROVED && is_array($plan->execution_json))
            ?? $revisions->first(static fn (Video3DShotPlan $plan): bool => $plan->status === Video3DShotPlan::STATUS_PROPOSED && is_array($plan->execution_json));

        if ($plan === null) {
            return null;
        }

        $links = [];

        foreach ((array) ($plan->execution_json['bindings'] ?? []) as $binding) {
            if (is_array($binding) && ($binding['continues']['shot_id'] ?? null) === $shotId) {
                $links[] = ['binding_id' => (string) ($binding['binding_id'] ?? ''), 'continues' => (array) $binding['continues']];
            }
        }

        if ($links === []) {
            return null;
        }

        $document = (array) $plan->plan_json;
        $duration = (int) ($document['output']['duration_ms'] ?? 0);
        $usedEnd = (int) ($before['used_start_ms'] ?? 0) + (int) ($before['used_duration_ms'] ?? $duration);
        $set = (array) ($document['sources'] ?? []);
        $fingerprint = $read['environment_fingerprint'] ?? $read['sources']['environment_fingerprint'] ?? null;
        $sameSet = is_string($set['location_id'] ?? null) && $set['location_id'] === ($read['location_id'] ?? null)
            && (! is_string($set['environment_fingerprint'] ?? null) || ! is_string($fingerprint) || $set['environment_fingerprint'] === $fingerprint);

        return ['shot_id' => (string) $before['id'], 'links' => $links] + self::continuityState($document, $usedEnd, $sameSet, (array) $plan->execution_json);
    }

    /**
     * @param  ?array<string, mixed>  $execution  execution_json of a shot
     * @return ?array{posture: string, seat_object: string, position: mixed, heading_deg: float, seat_height_m: float} the seat a person sits on at a time of the shot: a persistent seated support of its execution that holds them then, after they sat down and before they stand up; null when they do not sit on a seat of the set
     */
    private static function seatAt(?array $execution, string $actor, int $t): ?array
    {
        foreach ((array) ($execution['constraints'] ?? []) as $row) {
            $params = is_array($row) ? (array) ($row['params'] ?? []) : [];

            if (($params['posture'] ?? null) !== 'sit_chair' || ($params['persistent'] ?? false) !== true || ($row['subject'] ?? null) !== 'character:'.$actor || ! is_string($params['seat_object'] ?? null)) {
                continue;
            }

            $held = ($params['throughout_shot'] ?? false) === true || ((int) $row['start_ms'] <= $t && (int) $row['end_ms'] >= $t);

            if ($held && ($params['transition'][1] ?? PHP_INT_MIN) <= $t && ($params['transition_out'][0] ?? PHP_INT_MAX) > $t) {
                return ['posture' => 'sit_chair', 'seat_object' => $params['seat_object'], 'position' => $params['position'], 'heading_deg' => (float) $params['heading_deg'], 'seat_height_m' => (float) $params['seat_height_m']];
            }
        }

        return null;
    }

    /**
     * The state of a stored plan at a time of it, as continuity_in carries it (SPEC II.5): at the end of its used range, never
     * past its duration. At the duration, the people and parts of its final_state; before it, each person where the tracks
     * have them then (linear, step or smooth as each track says; the start before its first key, the last after its last),
     * seated or standing as their mount and dismount actions ended by then left them, crouched while a crouching action holds
     * then; each part on the parent its attachments gave it by then, with its start position while it is still on its start
     * parent; and the vehicle where its tracks have it then, else its placement. When the next shot stands in another set,
     * positions and headings are given in the frame of the vehicle of this plan at that time (the frame both declare,
     * timeline-sequence.js transformBetween()), and the place of the vehicle is not carried. In the same set, a person
     * a seated support of its execution holds then carries it as support (seatAt()): ShotPlan poses have no chair seat,
     * the execution is where sitting on one is kept.
     *
     * @param  array<string, mixed>  $document  plan_json of the shot before
     * @param  int  $atMs  used_start_ms + used_duration_ms of its row in the approved timeline
     * @param  bool  $sameSet  whether both shots stand in the same set: the same location id and, when both name one, the same environment fingerprint
     * @param  ?array<string, mixed>  $execution  execution_json of the shot before, null for none
     * @return array{at_ms: int, frame: array{kind: 'identity'|'vehicle', basis: string}, characters: list<array<string, mixed>>, parts: list<array<string, mixed>>, vehicle: array{position: mixed, heading_deg: mixed}}
     */
    public static function continuityState(array $document, int $atMs, bool $sameSet, ?array $execution = null): array
    {
        $duration = (int) ($document['output']['duration_ms'] ?? 0);
        $t = max(0, min($atMs, $duration));
        $tracks = [];

        foreach ((array) ($document['tracks'] ?? []) as $track) {
            if (is_array($track) && is_string($track['target'] ?? null) && is_string($track['property'] ?? null)) {
                $tracks[$track['target'].'|'.$track['property']] = $track;
            }
        }

        $vehicle = [
            'position' => self::trackAt($tracks['vehicle|position'] ?? null, $t) ?? ($document['vehicle']['position'] ?? null),
            'heading_deg' => self::trackAt($tracks['vehicle|heading_deg'] ?? null, $t) ?? ($document['vehicle']['heading_deg'] ?? null),
        ];
        $characters = array_values(array_filter((array) ($document['final_state']['characters'] ?? []), 'is_array'));
        $parts = array_values(array_filter((array) ($document['final_state']['parts'] ?? []), 'is_array'));

        if ($t < $duration) {
            $shown = Moto3DShotPlanCheck::discreteAt($document, (float) $t);
            $parts = [];

            foreach ((array) ($document['initial_state']['parts'] ?? []) as $row) {
                if (! is_array($row) || ! isset($shown[$row['part_id'] ?? ''])) {
                    continue;
                }

                $now = $shown[$row['part_id']];
                $parts[] = ['part_id' => $row['part_id'], 'parent' => $now['parent'], 'variant' => $now['variant'], 'visible' => $now['visible']]
                    + ($now['parent'] === $row['parent'] && isset($row['position']) ? ['position' => $row['position']] + (isset($row['rotation_deg']) ? ['rotation_deg' => $row['rotation_deg']] : []) : []);
            }

            $characters = [];

            foreach ((array) ($document['initial_state']['characters'] ?? []) as $person) {
                if (! is_array($person) || ! is_string($person['id'] ?? null)) {
                    continue;
                }

                $own = array_values(array_filter((array) ($document['actions'] ?? []), static fn (mixed $action): bool => is_array($action) && ($action['actor'] ?? null) === $person['id']));
                usort($own, static fn (array $a, array $b): int => (int) $a['start_ms'] <=> (int) $b['start_ms']);
                $seated = ($person['pose'] ?? null) === 'sit_vehicle';
                $held = null;

                foreach ($own as $action) {
                    if (in_array($action['kind'] ?? null, ['mount', 'dismount'], true) && (int) $action['end_ms'] <= $t) {
                        $seated = $action['kind'] === 'mount';
                    }

                    if (isset(Moto3DBehaviorCompiler::KIND_POSE[$action['kind'] ?? '']) && (int) $action['start_ms'] <= $t && (int) $action['end_ms'] >= $t) {
                        $held = Moto3DBehaviorCompiler::KIND_POSE[$action['kind']];
                    }
                }

                $characters[] = [
                    'id' => $person['id'],
                    'position' => self::trackAt($tracks["character:{$person['id']}|position"] ?? null, $t) ?? $person['position'],
                    'heading_deg' => self::trackAt($tracks["character:{$person['id']}|heading_deg"] ?? null, $t) ?? $person['heading_deg'],
                    'pose' => match (true) {
                        $seated => 'sit_vehicle',
                        $held === 'crouch', $held === null && ($person['pose'] ?? null) === 'crouch' => 'crouch',
                        default => 'stand',
                    },
                ];
            }
        }

        $location = is_string($document['sources']['location_id'] ?? null) ? $document['sources']['location_id'] : '—';

        foreach ($sameSet ? $characters : [] as $i => $person) {
            $seat = self::seatAt($execution, (string) ($person['id'] ?? ''), $t);

            if ($seat !== null) {
                $characters[$i]['support'] = $seat;
            }
        }

        if ($sameSet) {
            return ['at_ms' => $t, 'frame' => ['kind' => 'identity', 'basis' => "cùng bối cảnh {$location}: vị trí trong hệ toạ độ thế giới"], 'characters' => $characters, 'parts' => $parts, 'vehicle' => $vehicle];
        }

        $origin = array_map('floatval', array_values((array) ($vehicle['position'] ?? [0, 0, 0])) + [0, 0, 0]);
        $yaw = (float) ($vehicle['heading_deg'] ?? 0);
        $local = static fn (mixed $point): array => array_map(static fn (float $value): float => round($value, 6) + 0.0, Moto3DCoordinates::rotateByHeading([(float) ($point[0] ?? 0) - $origin[0], (float) ($point[1] ?? 0) - $origin[1], (float) ($point[2] ?? 0) - $origin[2]], -$yaw));

        foreach ($characters as $i => $person) {
            $characters[$i]['position'] = $local((array) $person['position']);
            $characters[$i]['heading_deg'] = round((float) $person['heading_deg'] - $yaw, 6) + 0.0;
        }

        foreach ($parts as $i => $row) {
            if (($row['parent'] ?? null) !== 'world' || ! isset($row['position'])) {
                continue;
            }

            $parts[$i]['position'] = $local((array) $row['position']);
            $turn = array_map('floatval', array_values((array) ($row['rotation_deg'] ?? [0, 0, 0])) + [0, 0, 0]);
            unset($parts[$i]['rotation_deg']);

            if (abs($turn[0]) < 1e-9 && abs($turn[2]) < 1e-9) {
                $parts[$i]['rotation_deg'] = [0.0, round($turn[1] - $yaw, 6) + 0.0, 0.0];
            }
        }

        return ['at_ms' => $t, 'frame' => ['kind' => 'vehicle', 'basis' => "shot trước ở bối cảnh {$location}, khác bối cảnh của shot này: vị trí và hướng theo hệ toạ độ của xe shot trước đặt lúc {$t} ms"], 'characters' => $characters, 'parts' => $parts, 'vehicle' => ['position' => null, 'heading_deg' => null]];
    }

    /**
     * @param  ?array<string, mixed>  $track  a plan track
     * @return mixed the value of the track at a time: its first value before its first key, its last after its last, else between the two keys around it as its interpolation says (step holds the earlier one, smooth eases); null for no track or no key
     */
    private static function trackAt(?array $track, int $t): mixed
    {
        $keys = array_values(array_filter((array) ($track['keys'] ?? []), static fn (mixed $key): bool => is_array($key) && is_numeric($key['t_ms'] ?? null) && array_key_exists('value', $key)));

        if ($keys === []) {
            return null;
        }

        usort($keys, static fn (array $a, array $b): int => (float) $a['t_ms'] <=> (float) $b['t_ms']);
        $last = $keys[count($keys) - 1];

        if ($t <= (float) $keys[0]['t_ms'] || $t >= (float) $last['t_ms']) {
            return $t <= (float) $keys[0]['t_ms'] ? $keys[0]['value'] : $last['value'];
        }

        for ($i = 0; $i < count($keys) - 1; $i++) {
            [$a, $b] = [$keys[$i], $keys[$i + 1]];

            if ($t < (float) $a['t_ms'] || $t >= (float) $b['t_ms']) {
                continue;
            }

            if (($track['interpolation'] ?? 'linear') === 'step') {
                return $a['value'];
            }

            $s = ($t - (float) $a['t_ms']) / max(1e-9, (float) $b['t_ms'] - (float) $a['t_ms']);
            $s = ($track['interpolation'] ?? 'linear') === 'smooth' ? $s * $s * (3 - 2 * $s) : $s;
            $mix = static fn (mixed $p, mixed $q): mixed => is_numeric($p) && is_numeric($q) ? round((float) $p + ((float) $q - (float) $p) * $s, 6) + 0.0 : $p;

            return is_array($a['value']) && is_array($b['value']) ? array_map($mix, array_values($a['value']), array_values($b['value'])) : $mix($a['value'], $b['value']);
        }

        return $last['value'];
    }

    /** @return bool whether the plan was stored by the code planner as camera and layout only: a reference that does not perform every action, never a shot performed in full */
    public static function isLayoutOnly(Video3DShotPlan $plan): bool
    {
        return ($plan->validation_json['build']['layout_only'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $validation  the validation of a plan (validation_json)
     * @return list<array<string, mixed>> the warnings the plan was accepted with under a reference render policy (one that turns listed errors into warnings): those of its build and of its execution gate, each rule, binding and path once; none under the strict policy or for a plan whose policy is not recorded
     */
    public static function referenceWarnings(array $validation): array
    {
        $mode = $validation['execution']['policy']['mode'] ?? null;

        if (! is_string($mode) || ! Moto3DRenderPolicy::relaxed($mode)) {
            return [];
        }

        $warnings = [];

        foreach ([...(array) ($validation['build']['warnings'] ?? []), ...(array) ($validation['execution']['gate']['problems'] ?? [])] as $problem) {
            if (is_array($problem) && ($problem['severity'] ?? 'error') === 'warning') {
                $warnings[($problem['code'] ?? '').'|'.($problem['binding_id'] ?? '').'|'.($problem['path'] ?? '')] ??= $problem;
            }
        }

        return array_values($warnings);
    }

    /** @return list<string> the bindings a plan of camera and layout only does not perform, empty for any other plan */
    public static function unperformedOf(Video3DShotPlan $plan): array
    {
        return self::isLayoutOnly($plan) ? array_values(array_map('strval', (array) ($plan->validation_json['build']['unperformed'] ?? []))) : [];
    }

    /**
     * @param  list<array<string, mixed>>  $problems  problems of the execution or camera checks of the plan
     * @return list<array<string, mixed>> them without those of the bindings a plan of camera and layout only does not perform: those are not performed, never a pass; for any other plan all of them
     */
    public static function performedProblems(Video3DShotPlan $plan, array $problems): array
    {
        return self::splitUnperformed($problems, self::unperformedOf($plan))[0];
    }

    /**
     * The check and the save of a plan with its execution as the code planner made them (planByCode()) (II.3): the pair passes the
     * gate (executionGate()) before anything is written; then, in one transaction that holds the project row, the plan takes its
     * revision, is normalised as the column gives
     * it back and hashed by the rule of the plan; the execution pins that plan (its id, made here, and hash), the 3D model, the
     * sources and the libraries, is normalised and hashed; the gate of a stored execution (Video3DTaskSupport::executionProblems())
     * runs on exactly that pair, and the two are stored together. For a plan of camera and layout only the problems of the
     * bindings it does not perform are kept as not performed and never pass; every other problem refuses it as for any plan.
     *
     * @param  array<string, mixed>  $plan  the plan as answered or planned
     * @param  array<string, mixed>  $execution  the execution as answered or planned
     * @param  array{applied: array{steps: list<array<string, mixed>>, camera: array<string, mixed>, segments: list<mixed>}, fixed: ?array<string, mixed>, plan_context: array<string, mixed>, previous: ?array<string, mixed>}  $on  what the pair is compiled and checked on: appliedOn(), what the execution draft fixed, what the check of a plan holds it to, and the execution the plan was compiled from before (the base of a fix, the planned execution of a planned pair; null for none)
     * @param  array{shot_id: string, fingerprint: string, stale: bool, stage_id: ?string, based_on_id: ?string, feedback: ?string, created_by: ?string, check: array<string, mixed>, gaps: list<mixed>, build: ?array<string, mixed>, unperformed: list<string>}  $record  what the revision records: the sources it was planned on and whether they changed since, its run (null for a plan of code), its base, the check of the plan as given, the gaps of the sources, validation_json.build of a plan of code and the bindings it leaves not performed
     * @param  string  $kept  what a refusal says is kept, ending it
     * @param  ?\Closure(): ?Video3DShotPlan  $held  run in the transaction once the project row is held, before a revision is made: a plan it returns is returned instead of a new one; what it throws makes none
     * @return array{0: ?Video3DShotPlan, 1: string, 2: list<array<string, mixed>>} the plan and `applied`, or null with why, and the problems of the gate that refused it
     */
    private function storeWithExecution(string $projectId, Video3DModel $model, array $plan, array $execution, array $on, array $record, string $kept, ?\Closure $held = null): array
    {
        $manifest = (array) $model->manifest_json;
        $applied = $on['applied'];
        $unperformed = $record['unperformed'];

        try {
            $gate = self::executionGate($plan, $execution, $manifest, $applied, $on['fixed'], $on['plan_context'], $on['previous'], $unperformed);
        } catch (\Throwable $e) {
            Log::error(self::LOG.': the compiler or a check threw on a stored answer', ['shot_id' => $record['shot_id'], 'stage_id' => $record['stage_id'], 'exception' => $e]);

            return [null, 'Bộ biên dịch hoặc bộ kiểm kế hoạch thực thi lỗi lúc lưu: '.$e->getMessage().$kept, []];
        }

        if (! $gate['ok']) {
            return [null, 'Kế hoạch thực thi không qua biên dịch và kiểm lúc lưu — '.implode(' | ', array_slice($gate['errors'], 0, 5)).$kept, array_values(array_filter($gate['problems'], static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error'))];
        }

        $projectShot = $record['shot_id'];
        $fingerprint = $record['fingerprint'];

        try {
            $stored = DB::transaction(function () use ($projectId, $projectShot, $record, $fingerprint, $gate, $model, $manifest, $applied, $unperformed, $kept, $held): Video3DShotPlan {
                $id = (string) Str::uuid();
                $revision = $this->plans->nextRevision($projectId, $projectShot);

                if ($held !== null && ($found = $held()) instanceof Video3DShotPlan) {
                    return $found;
                }

                $document = array_diff_key((array) $gate['compiled']['plan'], ['validation' => true]);
                $document['revision'] = $revision;
                $document = (array) json_decode(Moto3DStructure::encode(Moto3DStructure::plan($document)), true, 512, JSON_THROW_ON_ERROR);
                $hash = Moto3DShotDraft::hash($document);
                $execution = (array) $gate['compiled']['execution'];
                $execution['pins'] = array_replace((array) ($execution['pins'] ?? []), [
                    'plan_id' => $id,
                    'plan_sha256' => $hash,
                    'model_id' => (string) $model->id,
                    'model_sha256' => 'sha256:'.$model->model_sha256,
                    'source_fingerprint' => $fingerprint,
                ], Video3DTaskSupport::libraryPins());
                $execution = Video3DTaskSupport::storedExecution($execution);
                $executionHash = Video3DTaskSupport::executionHash($execution);
                [$problems, $notPerformed] = self::splitUnperformed(Video3DTaskSupport::executionProblems($execution, ['plan_id' => $id, 'plan_sha256' => $hash, 'model_id' => (string) $model->id, 'model_sha256' => (string) $model->model_sha256, 'source_fingerprint' => $fingerprint, 'execution_sha256' => substr($executionHash, 7)], $document, $manifest, $applied), $unperformed);

                if ($problems !== []) {
                    throw new RuntimeException('Kế hoạch thực thi sau khi ghim kế hoạch và mô hình không qua kiểm — '.Video3DTaskSupport::problemText($problems).$kept);
                }

                $validation = [
                    'check' => $record['check'],
                    'draft_version' => Moto3DShotDraft::DRAFT_VERSION,
                    'gaps' => $record['gaps'],
                    'stage_id' => $record['stage_id'],
                    'plan_sha256' => $hash,
                    'execution' => $applied + [
                        'gate' => array_diff_key($gate, ['compiled' => true]),
                        'execution_sha256' => $executionHash,
                    ],
                ] + ($record['build'] === null ? [] : ['build' => $record['build'] + ($unperformed === [] ? [] : ['not_performed' => $notPerformed])]);
                $document['validation'] = $validation;

                return $this->plans->createRevision([
                    'id' => $id,
                    'project_id' => $projectId,
                    'shot_id' => $projectShot,
                    'model_id' => (string) $model->id,
                    'status' => $record['stale'] ? Video3DShotPlan::STATUS_STALE : Video3DShotPlan::STATUS_PROPOSED,
                    'schema_version' => is_string($document['schema_version'] ?? null) ? $document['schema_version'] : Moto3DShotDraft::SCHEMA_VERSION,
                    'plan_json' => $document,
                    'plan_sha256' => substr($hash, 7),
                    'execution_json' => $execution,
                    'execution_sha256' => substr($executionHash, 7),
                    'source_fingerprint' => $fingerprint,
                    'sources_json' => (array) ($document['sources'] ?? []),
                    'stage_id' => $record['stage_id'],
                    'based_on_id' => $record['based_on_id'],
                    'feedback' => $record['feedback'],
                    'validation_json' => $validation,
                    'created_by' => $record['created_by'],
                ]);
            });
        } catch (\Throwable $e) {
            if ($e instanceof RuntimeException && $e->getCode() === 409) {
                throw $e;
            }

            if (! $e instanceof RuntimeException) {
                Log::error(self::LOG.': the execution could not be stored', ['shot_id' => $projectShot, 'stage_id' => $record['stage_id'], 'exception' => $e]);
            }

            return [null, $e->getMessage(), []];
        }

        return [$stored, 'applied', []];
    }

    /**
     * The guard of an action of the block of one shot: the plan the URL names must be a 3D plan of the shot the URL names, so an
     * action of one shot never approves or exports a plan of another shot of the same project.
     *
     * @throws ModelNotFoundException when the plan is not of the project, or is of another shot
     */
    public function requirePlanOfShot(string $projectId, string $shotId, string $planId): void
    {
        $plan = $this->plans->findForProject($projectId, $planId);

        if ($plan === null || (string) $plan->shot_id !== $shotId) {
            throw (new ModelNotFoundException())->setModel(Video3DShotPlan::class, [$planId]);
        }
    }

    /**
     * Brings a proposed plan into use for its shot; the approved plan before it stays in the history as superseded.
     *
     * @param  int  $expectedLockVersion  lock_version of the plan as the page showed it
     *
     * @throws RuntimeException when the plan is not a passed proposal of the project or its sources changed; when the gate run again now (problems(): the schema, the runtime contract, the environment catalogue it pinned, the 3D model it pins and, for a plan with an execution, the hash of the plan and the hash, pins and checks of its execution) finds a problem the check stored with the proposal did not, with the problems by rule and path, and nothing is selected; code 409 when the page is out of date
     */
    public function approve(string $projectId, string $planId, int $expectedLockVersion, ?string $actorId = null): Video3DShotPlan
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) {
            throw new RuntimeException($offline);
        }

        $plan =$this->plans->findForProject($projectId, $planId) ?? throw new RuntimeException('Kế hoạch chuyển động 3D này không thuộc dự án.');

        if ($plan->status !== Video3DShotPlan::STATUS_PROPOSED) {
            throw new RuntimeException('Chỉ duyệt được bản đề xuất đang chờ duyệt — bản này đang ở trạng thái '.$plan->status.'.');
        }

        if (($plan->validation_json['check']['ok'] ?? false) !== true || ! is_array($plan->plan_json)) {
            throw new RuntimeException('Kế hoạch này chưa đạt kiểm cấu trúc — không duyệt được.');
        }

        $current = $this->sources->forShot($projectId, (string) $plan->shot_id);

        if (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $plan->source_fingerprint)) {
            $this->plans->markStale([(string) $plan->id]);

            throw new RuntimeException('Nguồn của kế hoạch này đã đổi sau khi lập — bản được đánh dấu cần cập nhật; lập lại kế hoạch. '.implode(' ', $current['missing']));
        }

        if (($problems = self::problems($plan)) !== []) {
            throw new RuntimeException('Kế hoạch 3D bản '.$plan->revision.' của '.$plan->shot_id.' không qua kiểm hợp đồng dữ liệu chạy lại lúc duyệt — '.Video3DTaskSupport::problemText($problems).' — chưa duyệt, kế hoạch đang dùng không đổi; lập lại kế hoạch 3D từ nguồn hiện hành.');
        }

        return $this->plans->select((string) $plan->id, $expectedLockVersion, ['status' => Video3DShotPlan::STATUS_APPROVED, 'approved_by' => $actorId, 'approved_at' => now()], ['status' => Video3DShotPlan::STATUS_SUPERSEDED]);
    }

    /**
     * Approves the prepared revisions of several shots in one operation, all or none (§10, II.6): every revision is read and held to
     * the id, lock_version, plan hash and execution hash the page showed; the sources of all their shots are read again at once
     * (Video3DSourceService::forShots()) and every plan with its execution passes the gate again (problems()); only when every
     * one holds are they brought into use, in one transaction under their lock versions. A revision already in use with the same
     * hashes and lock_version is kept as it is. Plans whose sources changed are marked "cần cập nhật" outside the transaction, so
     * the marks stay while nothing is approved.
     *
     * @param  list<array{plan_id: string, lock_version: int, plan_sha256: string, execution_sha256: string}>  $refs  the revisions as the page showed them; the hashes with or without sha256:
     * @return list<Video3DShotPlan> the plans in use now, in the order given
     *
     * @throws RuntimeException in Vietnamese with every conflict, by shot, when any revision does not hold: nothing is approved; code 409 when a page is out of date
     */
    public function approveSet(string $projectId, array $refs, ?string $actorId): array
    {
        if (($offline = Video3DTaskSupport::offline()) !== null) {
            throw new RuntimeException($offline);
        }

        if ($refs === []) {
            throw new RuntimeException('Không có bản kế hoạch 3D nào để duyệt.');
        }

        $bare = static fn (mixed $hash): string => (string) preg_replace('/^sha256:/', '', (string) $hash);
        $conflicts = [];
        $chosen = [];
        $outdated = false;

        foreach (array_values($refs) as $index => $ref) {
            $plan = is_string($ref['plan_id'] ?? null) && Str::isUuid($ref['plan_id']) ? $this->plans->findForProject($projectId, $ref['plan_id']) : null;

            if ($plan === null) {
                $conflicts[] = 'mục '.($index + 1).': kế hoạch 3D '.json_encode($ref['plan_id'] ?? null).' không thuộc dự án';

                continue;
            }

            $shot = (string) $plan->shot_id;
            $kept = $plan->status === Video3DShotPlan::STATUS_APPROVED && $plan->is_selected;
            $reason = match (true) {
                isset($chosen[$shot]) => 'có hai bản trong cùng một lượt duyệt',
                ! $kept && $plan->status !== Video3DShotPlan::STATUS_PROPOSED => 'bản '.$plan->revision.' đang ở trạng thái '.$plan->status.', không phải bản đề xuất chờ duyệt',
                (int) ($ref['lock_version'] ?? -1) !== (int) $plan->lock_version => 'bản '.$plan->revision.' đã đổi sau khi trang hiện nó (phiên bản '.(int) $plan->lock_version.', trang ghi '.json_encode($ref['lock_version'] ?? null).') — tải lại',
                ! hash_equals((string) $plan->plan_sha256, $bare($ref['plan_sha256'] ?? '')) => 'bản '.$plan->revision.' có mã băm kế hoạch khác bản trang hiện',
                $plan->execution_json === null || (string) $plan->execution_sha256 === '' => 'bản '.$plan->revision.' chưa có kế hoạch thực thi — chế độ dựng đầy đủ cần kế hoạch thực thi hợp lệ',
                ! hash_equals((string) $plan->execution_sha256, $bare($ref['execution_sha256'] ?? '')) => 'bản '.$plan->revision.' có mã băm kế hoạch thực thi khác bản trang hiện',
                ($plan->validation_json['check']['ok'] ?? false) !== true => 'bản '.$plan->revision.' chưa đạt kiểm cấu trúc',
                default => null,
            };

            if ($reason !== null) {
                $outdated = $outdated || str_contains($reason, 'tải lại');
                $conflicts[] = $shot.': '.$reason;

                continue;
            }

            $chosen[$shot] = ['plan' => $plan, 'kept' => $kept];
        }

        $now = $chosen === [] ? [] : $this->sources->forShots($projectId, array_keys($chosen));
        $stale = [];

        foreach ($chosen as $shot => $entry) {
            $plan = $entry['plan'];
            $current = $now[$shot] ?? ['ready' => false, 'missing' => ['Không đọc lại được nguồn của shot '.$shot.'.'], 'source_fingerprint' => null];

            if (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $plan->source_fingerprint)) {
                $stale[] = (string) $plan->id;
                $conflicts[] = $shot.': nguồn của bản '.$plan->revision.' đã đổi sau khi lập — bản được đánh dấu cần cập nhật'.($current['missing'] === [] ? '' : ' ('.implode(' ', (array) $current['missing']).')');

                continue;
            }

            if (($problems = self::problems($plan)) !== []) {
                $conflicts[] = $shot.': bản '.$plan->revision.' không qua kiểm chạy lại lúc duyệt — '.Video3DTaskSupport::problemText($problems, 3);
            }
        }

        if ($stale !== []) {
            $this->plans->markStale($stale);
        }

        if ($conflicts !== []) {
            throw new RuntimeException('Chưa duyệt bản nào — '.count($conflicts).' xung đột: '.implode(' | ', $conflicts).'.', $outdated ? 409 : 0);
        }

        try {
            $approved = DB::transaction(function () use ($chosen, $actorId): array {
                $approved = [];

                foreach ($chosen as $shot => $entry) {
                    $plan = $entry['plan'];

                    if ($entry['kept']) {
                        $locked = $this->plans->lockRecord((string) $plan->id);

                        if ($locked === null || ! $locked->is_selected || $locked->status !== Video3DShotPlan::STATUS_APPROVED || (int) $locked->lock_version !== (int) $plan->lock_version) {
                            throw new RuntimeException($shot.': bản '.$plan->revision.' đã đổi trong lúc duyệt — tải lại', 409);
                        }

                        $approved[$shot] = $locked;

                        continue;
                    }

                    $approved[$shot] = $this->plans->select((string) $plan->id, (int) $plan->lock_version, ['status' => Video3DShotPlan::STATUS_APPROVED, 'approved_by' => $actorId, 'approved_at' => now()], ['status' => Video3DShotPlan::STATUS_SUPERSEDED]);
                }

                return $approved;
            });
        } catch (RuntimeException $e) {
            throw new RuntimeException('Chưa duyệt bản nào — '.$e->getMessage().'.', $e->getCode() === 409 ? 409 : 0, $e);
        }

        return array_values($approved);
    }

    /**
     * What each shot needs before a whole film is rendered, read without planning anything (II.6): `reusable` when a plan of the
     * shot — the one in use, else the newest proposal — has a valid execution on the sources of now and passes the gate, so it is
     * reused; `layout_only` when it has a plan of camera and layout only on the sources of now made by the planner, solver and rules
     * of now — planning it again would give the same; `needs_code` when the code planner plans it, free; `blocked` when a source is
     * missing or no execution can be planned, with why. A plan of camera and layout only is never `reusable`. The sources of all
     * the shots are read at once.
     *
     * @param  list<string>  $shotIds  shots of the approved shot plan, SCnn_SHnn
     * @return list<array{shot_id: string, state: string, plan_id: ?string, reason: string, estimate_usd: ?float}> one row a shot, in the order asked; estimate_usd is always null: nothing is paid
     */
    public function planningNeeds(string $projectId, array $shotIds): array
    {
        $shotIds = array_values(array_unique(array_map('strval', $shotIds)));
        $row = static fn (string $shotId, string $state, ?string $planId, string $reason, ?float $usd = null): array => ['shot_id' => $shotId, 'state' => $state, 'plan_id' => $planId, 'reason' => $reason, 'estimate_usd' => $usd];

        if (($offline = Video3DTaskSupport::offline()) !== null) {
            return array_map(static fn (string $shotId): array => $row($shotId, self::NEED_BLOCKED, null, $offline), $shotIds);
        }

        $now = $shotIds === [] ? [] : $this->sources->forExecutions($projectId, $shotIds);
        $needs = [];

        foreach ($shotIds as $shotId) {
            $current = $now[$shotId] ?? ['ready' => false, 'missing' => ['Không đọc được nguồn của shot '.$shotId.'.'], 'source_fingerprint' => null];

            if (! $current['ready']) {
                $needs[] = $row($shotId, self::NEED_BLOCKED, null, implode(' ', (array) $current['missing']));

                continue;
            }

            $revisions = $this->plans->shotPlansOfShot($projectId, $shotId);
            $candidates = array_values(array_filter([
                $revisions->first(static fn (Video3DShotPlan $plan): bool => $plan->is_selected && $plan->status === Video3DShotPlan::STATUS_APPROVED),
                $revisions->first(static fn (Video3DShotPlan $plan): bool => $plan->status === Video3DShotPlan::STATUS_PROPOSED),
            ]));
            $why = 'Shot chưa có kế hoạch 3D nào.';
            $reused = null;

            foreach ($candidates as $plan) {
                $reason = self::unusable($plan, (string) $current['source_fingerprint']);

                if ($reason === null) {
                    $reused = $plan;

                    break;
                }

                $why = $reason;
            }

            if ($reused !== null) {
                $needs[] = $row($shotId, self::NEED_REUSABLE, (string) $reused->id, 'Kế hoạch 3D bản '.$reused->revision.' ('.($reused->status === Video3DShotPlan::STATUS_APPROVED ? 'đang dùng' : 'đề xuất chờ duyệt').') có kế hoạch thực thi hợp lệ trên nguồn hiện hành — dùng lại bằng code, không gọi AI.');

                continue;
            }

            $versions = self::codeVersions();
            $layout = $revisions->first(static fn (Video3DShotPlan $plan): bool => self::isLayoutOnly($plan)
                && (($plan->is_selected && $plan->status === Video3DShotPlan::STATUS_APPROVED) || $plan->status === Video3DShotPlan::STATUS_PROPOSED)
                && array_intersect_key((array) ($plan->validation_json['build'] ?? []), $versions) == $versions
                && hash_equals((string) $current['source_fingerprint'], (string) $plan->source_fingerprint)
                && ($plan->validation_json['check']['ok'] ?? false) === true
                && self::problems($plan) === []);

            $needs[] = match (true) {
                $layout !== null => $row($shotId, self::NEED_LAYOUT_ONLY, (string) $layout->id, 'Kế hoạch 3D bản '.$layout->revision.' lập bằng code chỉ có camera và bố cục — chưa diễn: '.implode(', ', self::unperformedOf($layout)).'. Nguồn đã duyệt mâu thuẫn ở các bước đó; lập lại bằng code cho cùng kết quả. Không tính là shot đã diễn xong.'),
                ! is_array($current['execution_inputs'] ?? null) => $row($shotId, self::NEED_BLOCKED, null, $why.' Chưa lập được bằng code: '.implode(' ', (array) ($current['execution_missing'] ?? []))),
                default => $row($shotId, self::NEED_CODE, null, $why.' Lập bằng code từ nguồn đã duyệt — không gọi AI, không tính tiền.'),
            };
        }

        return $needs;
    }

    private function models(): Video3DModelRepositoryInterface
    {
        return $this->models ?? app(Video3DModelRepositoryInterface::class);
    }

    /**
     * @param  string  $fingerprint  the fingerprint of the sources of the shot now
     * @return ?string why a plan cannot be reused for a whole-film render, in Vietnamese: it has no execution, its sources changed, it did not pass its check, or the gate run again now finds a problem (problems()); null when it can
     */
    private static function unusable(Video3DShotPlan $plan, string $fingerprint): ?string
    {
        $subject = 'Kế hoạch 3D bản '.$plan->revision;

        return match (true) {
            $plan->execution_json === null => $subject.' chưa có kế hoạch thực thi (lập trước khi có execution).',
            self::isLayoutOnly($plan) => $subject.' chỉ có camera và bố cục — chưa diễn: '.implode(', ', self::unperformedOf($plan)).'; không dùng làm shot diễn đủ.',
            ! hash_equals($fingerprint, (string) $plan->source_fingerprint) => 'Nguồn của '.mb_strtolower($subject).' đã đổi sau khi lập.',
            ($plan->validation_json['check']['ok'] ?? false) !== true => $subject.' chưa đạt kiểm cấu trúc.',
            ($problems = self::problems($plan)) !== [] => $subject.' không qua kiểm chạy lại: '.Video3DTaskSupport::problemText($problems, 3),
            default => null,
        };
    }

    /**
     * @param  ?string  $shotId  one shot, or every shot with a plan in use when null
     * @return int the plans, proposed or approved, whose sources or 3D model are no longer the approved ones, now marked "cần cập nhật"
     */
    public function markStale(string $projectId, ?string $shotId = null): int
    {
        if (Video3DTaskSupport::offline() !== null) {
            return 0;
        }

        $shots =$shotId !== null ? [$shotId] : array_values(array_unique($this->plans->selectedShotPlansOfProject($projectId)->map(static fn (Video3DShotPlan $plan): string => (string) $plan->shot_id)->all()));
        $ids = [];

        foreach ($shots as $shot) {
            $current = $this->sources->forShot($projectId, $shot);

            foreach ($this->plans->shotPlansOfShot($projectId, $shot) as $plan) {
                if (in_array($plan->status, Video3DShotPlan::STALEABLE_STATUSES, true) && (! $current['ready'] || ! hash_equals((string) $current['source_fingerprint'], (string) $plan->source_fingerprint))) {
                    $ids[] = (string) $plan->id;
                }
            }
        }

        return $ids === [] ? 0 : $this->plans->markStale($ids);
    }

    /**
     * @param  array<string, mixed>  $planContext  what the check of a plan holds it to: fixed, and the context of the draft of the plan (Moto3DShotDraft::build())
     * @param  mixed  $source  Moto3DCameraCheck::sourceContext() of the approved shot as the planner read it, null for none
     * @return array{steps: list<array<string, mixed>>, camera: array<string, mixed>, segments: list<mixed>} what an execution is checked on beside its plan and kept with it (validation_json.execution): the approved action timeline of the shot, its approved camera numbers with the lens, and its approved path segments with their milliseconds (the ids alone, which check no time, only for a run that kept none)
     */
    private static function appliedOn(array $planContext, mixed $source = null): array
    {
        $context = (array) ($planContext['context'] ?? []);
        $lens = $planContext['fixed']['values']['/camera/start/focal_mm'] ?? null;

        return [
            'steps' => array_values(array_filter((array) ($context['steps'] ?? []), 'is_array')),
            'camera' => is_array($source['camera'] ?? null) ? $source['camera'] : (array) ($context['camera'] ?? []) + ['lens_mm' => is_int($lens) || is_float($lens) ? $lens : null],
            'segments' => array_values(is_array($source['segments'] ?? null) ? $source['segments'] : (array) ($context['segments'] ?? [])),
            'source_off_frame' => (array) ($source['source_off_frame'] ?? []),
            'bodies' => (array) ($context['bodies'] ?? []),
        ];
    }

    /**
     * The gate of an execution with its plan when it is stored: the fixed values of its draft
     * are given back, the behavior compiler writes the motion of every binding into the plan and the generic parts into the
     * execution with no error, the compiled plan still passes the check of the plan against its draft (no source time or number
     * moved), and the compiled pair passes the data, executable and camera layers (Video3DTaskSupport::executionLayers()).
     *
     * @param  array<string, mixed>  $plan  the plan as answered
     * @param  array<string, mixed>  $execution  the execution as answered
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model the plan pins
     * @param  array{steps: list<array<string, mixed>>, camera: array<string, mixed>, segments: list<mixed>}  $applied  appliedOn() of the draft of the plan
     * @param  ?array<string, mixed>  $fixed  what the execution draft fixed, null when it gives none
     * @param  array<string, mixed>  $planContext  what the check of a plan holds it to (fixed, context, model)
     * @param  ?array<string, mixed>  $previous  for a fix, the execution of the plan it starts from, whose motion the compiler recognises in the plan to replace it; for a pair the code planner compiled, its own execution; null for a plan from the sources
     * @param  list<string>  $unperformed  for a plan of camera and layout only, the bindings it does not perform (Moto3DShotPlanner): they are compiled static (Moto3DBehaviorCompiler layout_only: held where they start, then the end their results state), their problems are kept apart as not_performed and neither pass nor refuse it; every other problem refuses it as for any plan. Empty for a plan performed in full
     * @return array{ok: bool, version: string, fixed_errors: list<string>, compile: array{version: string, ok: bool, problems: list<array<string, mixed>>}, compiled_plan: array{ok: bool, errors: list<string>}, layers: array<string, array{ok: bool, problems: list<array<string, mixed>>}>, problems: list<array<string, mixed>>, errors: list<string>, compiled: array{plan: array<string, mixed>, execution: array<string, mixed>}, not_performed?: list<array<string, mixed>>}
     */
    private static function executionGate(array $plan, array $execution, array $manifest, array $applied, ?array $fixed, array $planContext, ?array $previous = null, array $unperformed = []): array
    {
        $steps = $applied['steps'];
        $extra = ['draft' => true, 'camera' => $applied['camera'], 'segments' => $applied['segments'], 'source_off_frame' => (array) ($applied['source_off_frame'] ?? []), 'bodies' => (array) ($applied['bodies'] ?? [])] + Video3DTaskSupport::renderPolicyInput($applied);
        $fixedErrors = is_array($fixed['values'] ?? null) && is_array($fixed['items'] ?? null) ? Moto3DStructure::fixedErrors($execution, $fixed) : [];
        $compiled = Moto3DBehaviorCompiler::compile($plan, $execution, $manifest, Video3DTaskSupport::executionContext($steps, $plan, $manifest, $extra + ($previous === null ? [] : ['previous_execution' => $previous]) + ($unperformed === [] ? [] : ['layout_only' => $unperformed])));
        $compiledPlan = (array) ($compiled['plan'] ?? []);
        $compiledExecution = (array) ($compiled['execution'] ?? []);
        [$compileProblems, $compileApart] = self::splitUnperformed(array_values(array_filter((array) ($compiled['problems'] ?? []), 'is_array')), $unperformed);
        $isError = static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error';
        $compileOk = array_filter($compileProblems, $isError) === [];
        $planCheck = Moto3DShotPlanCheck::check($compiledPlan, $planContext + (isset($applied['policy']) ? ['policy'=>$applied['policy']] : []));
        $layers = Video3DTaskSupport::executionLayers($compiledExecution, $compiledPlan, $manifest, Video3DTaskSupport::executionContext($steps, $compiledPlan, $manifest, $extra));
        $apart = $compileApart;
        $uncompiled = Moto3DCameraCheck::cameraPlanMissing($compiledPlan);

        if ($uncompiled !== []) {
            $layers['layers']['camera'] = ['ok' => false, 'problems' => [...$uncompiled, ...$layers['layers']['camera']['problems']]];
            $layers['problems'] = [...$layers['problems'], ...$uncompiled];
            $layers['ok'] = false;
        }

        if ($unperformed !== []) {
            foreach ($layers['layers'] as $name => $layer) {
                [$kept, $left] = self::splitUnperformed($layer['problems'], $unperformed);
                $layers['layers'][$name] = ['ok' => array_filter($kept, $isError) === [], 'problems' => $kept];
                $apart = [...$apart, ...$left];
            }

            $layers['problems'] = array_merge(...array_values(array_column($layers['layers'], 'problems')));
            $layers['ok'] = array_filter(array_column($layers['layers'], 'ok'), static fn (bool $ok): bool => ! $ok) === [];
        }

        $lines = static fn (array $problems): array => array_values(array_map(static fn (array $problem): string => '['.($problem['code'] ?? '—').'] '.((string) ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ').($problem['message'] ?? ''), array_filter($problems, $isError)));

        return [
            'ok' => $fixedErrors === [] && $compileOk && ($planCheck['ok'] ?? false) === true && $layers['ok'],
            'version' => self::EXECUTION_GATE,
            'fixed_errors' => $fixedErrors,
            'compile' => ['version' => Moto3DBehaviorCompiler::VERSION, 'ok' => $compileOk, 'problems' => $compileProblems],
            'compiled_plan' => ['ok' => ($planCheck['ok'] ?? false) === true, 'errors' => array_values((array) ($planCheck['errors'] ?? []))],
            'layers' => $layers['layers'],
            'problems' => [...$compileProblems, ...$layers['problems']],
            'errors' => [
                ...array_map(static fn (string $error): string => 'kế hoạch thực thi: '.$error, $fixedErrors),
                ...$lines($compileProblems),
                ...array_map(static fn (string $error): string => 'kế hoạch sau biên dịch: '.$error, array_values((array) ($planCheck['errors'] ?? []))),
                ...$lines($layers['problems']),
            ],
            'compiled' => ['plan' => $compiledPlan, 'execution' => $compiledExecution],
        ] + ($unperformed === [] ? [] : ['not_performed' => $apart]);
    }

    /**
     * @param  list<array<string, mixed>>  $problems  problems of the execution or camera checks (CONTRACT §4)
     * @param  list<string>  $unperformed  binding ids a plan of camera and layout only does not perform
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the problems that refuse the plan as for any plan, and those whose binding_id is a binding it does not perform, each marked status not_performed; a problem that names no binding is never set apart
     */
    private static function splitUnperformed(array $problems, array $unperformed): array
    {
        if ($unperformed === []) {
            return [array_values($problems), []];
        }

        $kept = [];
        $apart = [];

        foreach ($problems as $problem) {
            $binding = $problem['binding_id'] ?? null;

            if (is_string($binding) && in_array($binding, $unperformed, true)) {
                $apart[] = ['status' => 'not_performed', 'ok' => null] + $problem;
            } else {
                $kept[] = $problem;
            }
        }

        return [$kept, $apart];
    }

    /**
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model in use
     * @return list<array<string, mixed>> every part with what a plan refers to: presence, kind, name, rest transform, extent, anchors, joints and the ids of its variants
     */
    private static function modelIndex(array $manifest): array
    {
        return array_values(array_map(static fn (array $part): array => [
            'part_id' => (string) $part['part_id'],
            'present' => (bool) $part['present'],
            'kind' => $part['kind'] ?? null,
            'name' => $part['name'] ?? null,
            'design_parent' => $part['design_parent'] ?? null,
            'transform' => $part['transform'] ?? null,
            'extent_mm' => $part['extent_mm'] ?? null,
            'anchors' => array_values((array) ($part['anchors'] ?? [])),
            'joints' => array_values((array) ($part['joints'] ?? [])),
            'variants' => array_values(array_map(static fn (array $variant): array => ['state_id' => $variant['state_id']], (array) ($part['variants'] ?? []))),
        ], array_filter((array) ($manifest['parts'] ?? []), 'is_array')));
    }

    /**
     * The gate of a plan as its records stand now, run again whenever it is asked: the manifest of the 3D model the plan was planned on (Video3DTaskSupport::modelProblems()), the document of the plan against that manifest (planProblems(): the schema, the runtime contract, every reference, the environment catalogue it pinned), and the pin of that model in the document. A plan stored with an execution also holds the hash of its document, and its execution passes the gate of a stored execution (Video3DTaskSupport::executionProblems(): its hash, its pins of this plan, model and sources, the libraries of now, the execution and camera checks). The block of the shot, the documents its preview loads, approve(), approveSet() and the export read it here, so a proposal is approved only while the block shows no problem.
     *
     * @return list<array<string, mixed>> every problem, the ones of the model first, each with document, code, path and message (those of the execution with every field of Moto3DExecutionCheck::problem()); empty when the plan may be approved, previewed and exported
     */
    public static function problems(Video3DShotPlan $plan): array
    {
        $model = $plan->vehicleModel;
        $manifest = $model?->manifest_json;
        $document = is_array($plan->plan_json) ? $plan->plan_json : [];
        $pinned = $model === null || $document === [] || (($document['model_id'] ?? null) === (string) $model->id && preg_replace('/^sha256:/', '', (string) ($document['model_sha256'] ?? '')) === (string) $model->model_sha256);
        $problems = [
            ...(is_array($manifest) && $manifest !== [] ? Video3DTaskSupport::modelProblems($manifest) : []),
            ...Video3DTaskSupport::planProblems($plan->plan_json, $manifest),
            ...($pinned ? [] : [['document' => 'plan'] + Moto3DStructure::problem('source.changed', '/model_sha256', 'Kế hoạch ghim một mô hình 3D khác bản nó được lập trên (bản '.$model->revision.') — lập lại kế hoạch 3D.')]),
        ];

        if ($plan->execution_json === null) {
            return $problems;
        }

        if ($document === [] || ! hash_equals('sha256:'.(string) $plan->plan_sha256, Moto3DShotDraft::hash($document))) {
            return [...$problems, ['document' => 'plan'] + Moto3DStructure::problem('source.changed', '/plan_sha256', 'Kế hoạch đã lưu khác mã băm ghim trên bản kế hoạch — không dùng được; lập lại kế hoạch 3D.')];
        }

        return [...$problems, ...self::performedProblems($plan, self::storedExecutionProblems($plan))];
    }

    /**
     * @return list<array<string, mixed>> the gate of the stored execution of the plan as it stands now (Video3DTaskSupport::executionProblems()), every problem, those of the bindings a plan of camera and layout only does not perform included
     */
    private static function storedExecutionProblems(Video3DShotPlan $plan): array
    {
        return Video3DTaskSupport::executionProblems($plan->execution_json, [
            'plan_id' => (string) $plan->id,
            'plan_sha256' => (string) $plan->plan_sha256,
            'model_id' => (string) $plan->model_id,
            'model_sha256' => (string) ($plan->vehicleModel?->model_sha256 ?? ''),
            'source_fingerprint' => (string) $plan->source_fingerprint,
            'execution_sha256' => $plan->execution_sha256,
        ], $plan->plan_json, $plan->vehicleModel?->manifest_json, $plan->validation_json['execution'] ?? null);
    }

    /**
     * @param  ?string  $fingerprint  the fingerprint of the sources of the shot now, null when they are not all approved
     * @return array<string, mixed> a plan as the screen shows it: id, shot_id, revision, model_id, status, stale, selected, lock_version, plan_sha256, execution_sha256 (null for a plan without an execution), source_fingerprint, based_on_id, feedback, stage_id, validation, approved_by, approved_at, created_at, method (code: made by the code planner, ai: by a paid run made before that run was removed), layout_only and unperformed (a plan of camera and layout only and the bindings it does not perform), warnings (referenceWarnings()), and, when the document is asked, plan and execution (null when the plan has none) with problems: what the gate finds now in them and in the 3D model they were planned on (problems()), empty when it passes, and not_performed: the checks of the bindings a plan of camera and layout only does not perform, never a pass. plan and execution are the documents as PHP arrays, for PHP and the Blade part to read; a JSON answer writes them out through Moto3DStructure::runtime(), never as they are
     */
    public static function view(Video3DShotPlan $plan, ?string $fingerprint, bool $document): array
    {
        return [
            'id' => (string) $plan->id,
            'shot_id' => (string) $plan->shot_id,
            'revision' => (int) $plan->revision,
            'model_id' => (string) $plan->model_id,
            'status' => (string) $plan->status,
            'stale' => $plan->status === Video3DShotPlan::STATUS_STALE || ($fingerprint === null || ! hash_equals($fingerprint, (string) $plan->source_fingerprint)) && in_array($plan->status, Video3DShotPlan::STALEABLE_STATUSES, true),
            'selected' => (bool) $plan->is_selected,
            'lock_version' => (int) $plan->lock_version,
            'plan_sha256' => $plan->plan_sha256,
            'execution_sha256' => $plan->execution_sha256,
            'source_fingerprint' => $plan->source_fingerprint,
            'based_on_id' => $plan->based_on_id,
            'feedback' => $plan->feedback,
            'stage_id' => $plan->stage_id,
            'validation' => $plan->validation_json,
            'approved_by' => $plan->approved_by,
            'approved_at' => $plan->approved_at?->toDateTimeString(),
            'created_at' => $plan->created_at?->toDateTimeString(),
            'method' => ($plan->validation_json['build']['method'] ?? null) === self::MODE_CODE ? self::MODE_CODE : 'ai',
            'layout_only' => self::isLayoutOnly($plan),
            'unperformed' => self::unperformedOf($plan),
            'warnings' => self::referenceWarnings((array) $plan->validation_json),
        ] + ($document ? [
            'plan' => $plan->plan_json,
            'execution' => $plan->execution_json,
            'problems' => self::problems($plan),
            'not_performed' => self::isLayoutOnly($plan) ? self::splitUnperformed(self::storedExecutionProblems($plan), self::unperformedOf($plan))[1] : [],
        ] : []);
    }
}
