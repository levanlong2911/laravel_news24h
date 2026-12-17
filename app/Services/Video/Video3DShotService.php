<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\Video3DModel;
use App\Models\Video3DShotPlan;
use App\Repositories\Interfaces\Video3DModelRepositoryInterface;
use App\Repositories\Interfaces\Video3DShotPlanRepositoryInterface;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto\MotoShotsFilmCheck;
use App\Video\Moto3D\Moto3DBehaviorCompiler;
use App\Video\Moto3D\Moto3DCameraBindings;
use App\Video\Moto3D\Moto3DCameraCheck;
use App\Video\Moto3D\Moto3DCameraCompiler;
use App\Video\Moto3D\Moto3DCharacterBody;
use App\Video\Moto3D\Moto3DCoordinates;
use App\Video\Moto3D\Moto3DEnvironmentCatalog;
use App\Video\Moto3D\Moto3DExecutionCheck;
use App\Video\Moto3D\Moto3DExecutionDraft;
use App\Video\Moto3D\Moto3DFilmSet;
use App\Video\Moto3D\Moto3DFilmShotSource;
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
use App\Video\Superyacht\Support\CanonicalJson;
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

    /** @var int the step timeline-evaluator.js odometer() measures the distance the vehicle rolls in, ms */
    private const ODOMETRY_STEP_MS = 5;

    /** @var string the reference kind of a plan that shows set, vehicle, people and the camera path of the sources but leaves actions it cannot perform not performed */
    public const LAYOUT_ONLY = 'layout_only';

    private const LOG = 'moto 3d shot';

    /** @var array<string, list<float>> the changes of one approved camera number the camera search tries (cameraOptions()), nearest first: turns of azimuth_deg and steps of an elevation in degrees, steps of a height in metres, factors of distance_m, lenses of lens_mm; a value outside MotoShotsFilmCheck::CAMERA_RANGES is not tried */
    public const CAMERA_STEPS = [
        'azimuth_deg' => [30.0, -30.0, 60.0, -60.0, 90.0, -90.0],
        'elevation' => [-15.0, 15.0, -30.0],
        'height' => [-0.3, 0.3, 0.6],
        'distance_m' => [1.25, 0.8, 1.5],
        'lens_mm' => [35.0, 85.0],
    ];

    /** @var int how many camera options the search of one shot plans at most, each a whole code plan with its runtime check */
    public const CAMERA_SEARCH_BUDGET = 12;

    /** @var string the search/report contract; runtime proposals still need rendered-frame verification and approval */
    public const CAMERA_SEARCH_VERSION = 'moto-3d-camera-search-v3';

    /** @var array<string, ?array{speed: ?float, characters: list<array<string, mixed>>, camera: ?array<string, mixed>}> alone() of this process by the planning key of the plan of a shot made on its own */
    private static array $alone = [];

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
     * node, no browser, at most budget.runtime_checks of them), and calls no model. A plan of a typed camera is checked again
     * by that runtime check once its camera is compiled (finalRuntimeProblems()): its errors block, its warnings are kept with
     * the build. What it plans passes the gate and is stored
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

        $code = self::codePlan($projectId, $shotId, $read, $this->continuityIn($projectId, $shotId, $read), $this->planner, $this->cameraBindings, $this->groupIn($projectId, $shotId, $read));

        if ($code['blocked'] !== null) {
            return $code['blocked'];
        }

        $result = $code['result'];
        $status = $code['status'];
        $key = $code['key'];
        $unperformed = $code['unperformed'];
        $problems = $code['problems'];
        $reused = false;
        [$plan, $outcome, $refused] = $this->storeWithExecution($projectId, $record, $code['plan'], $code['execution'], $code['on'], [
            'shot_id' => $shotId,
            'fingerprint' => $fingerprint,
            'stale' => false,
            'stage_id' => null,
            'based_on_id' => null,
            'feedback' => null,
            'created_by' => $actorId !== null && Str::isUuid($actorId) ? $actorId : null,
            'check' => $code['check'],
            'gaps' => $code['gaps'],
            'build' => [
                'method' => self::MODE_CODE,
                'policy' => $code['policy'],
                'warnings' => array_values(array_filter($problems, static fn (array $problem): bool => ($problem['severity'] ?? 'error') !== 'error')),
                ...array_replace(self::codeVersions(), array_intersect_key(array_filter((array) ($result['build'] ?? []), 'is_string'), self::codeVersions())),
                'tried' => (int) ($result['build']['tried'] ?? 0),
                'search' => is_array($result['build']['search'] ?? null) ? $result['build']['search'] : null,
                'planning_key' => $key,
                'operation_ids' => [$operationId],
                'layout_only' => $status === self::LAYOUT_ONLY,
                'unperformed' => $unperformed,
                'bindings' => array_values(array_filter((array) ($result['bindings'] ?? []), 'is_array')),
            ],
            'unperformed' => $unperformed,
            'content' => $code['content'],
            'pins' => is_array($result['build']['inputs'] ?? null) ? $result['build']['inputs'] : null,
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

            if ($cached === null || ($previous === null && self::contentOf($cached) !== [])) {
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
     * The plan of one shot made by code from its sources as planByCode() stores it, reading and writing nothing: the drafts of the
     * shot, the code planner, the check of the plan and, for a typed camera, the compiled camera and the runtime check of every
     * exported frame. A shot code cannot plan comes back blocked with its problems.
     *
     * @param  string  $projectId  the project of the shot
     * @param  string  $shotId  the shot
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot, ready, with the 3D model in use and its manifest
     * @param  ?array<string, mixed>  $continuityIn  the state the shot before it leaves (continuityIn(), continuityFrom()); null for none
     * @param  ?\Closure(array<string, mixed>, array<string, mixed>, array<string, mixed>): array<string, mixed>  $planner  the code planner of a shot; null takes Moto3DShotPlanner::plan()
     * @param  ?Moto3DCameraBindings  $cameraBindings  what reads the bindings of a typed camera from the runtime and compiles it; null takes one
     * @param  ?array<string, mixed>  $group  the group of shots the vehicle rides through the shot belongs to (groupIn(), groupFrom()); null for none
     * @return array{blocked: ?array<string, mixed>, status?: string, key?: string, result?: array<string, mixed>, plan?: array<string, mixed>, execution?: array<string, mixed>, unperformed?: list<string>, problems?: list<array<string, mixed>>, content?: list<array<string, mixed>>, check?: array<string, mixed>, gaps?: list<mixed>, policy?: array<string, mixed>, on?: array<string, mixed>} blocked: codeBlocked() of a shot code cannot plan, and nothing else; else null with the status (full or layout_only), the planning key, the answer of the planner, the plan (with its compiled camera) and execution, the bindings left not performed, the problems the policy keeps as warnings, the errors of the final runtime check that are all of the block class content (Moto3DRenderPolicy::contentSplit(): the plan is kept, its file is a diagnostic of a shot that has not passed its content, never a pass), the check of the plan, the gaps of the drafts and the sources, the render policy and what the pair is compiled and checked on when it is stored (storeWithExecution() $on)
     *
     * @throws RuntimeException in Vietnamese when the planner or the camera compiler stopped on an error
     */
    public static function codePlan(string $projectId, string $shotId, array $read, ?array $continuityIn, ?\Closure $planner = null, ?Moto3DCameraBindings $cameraBindings = null, ?array $group = null): array
    {
        $model = (array) $read['model'];
        $draft = Moto3DShotDraft::build($projectId, (array) $read['shot'], $read['location'], $model, (array) $read['sources'], Moto3DCharacterBody::castForShot($read, Video3DRenderService::ASSET_SET));
        $executionDraft = Moto3DExecutionDraft::build((array) $read['shot'], $draft, $model, (array) $read['execution_inputs']);
        $planContext = ['fixed' => $draft['fixed'], 'context' => $draft['context'], 'model' => ['parts' => self::modelIndex((array) $model['manifest'])]];
        $budget = (array) config('video.moto3d.planner.budget', []);
        $policy = Moto3DRenderPolicy::pin();
        $planContext['policy'] = $policy;
        $steps = array_values((array) ($draft['context']['steps'] ?? []));
        $bodies = ['policy' => $policy, 'bodies' => $draft['context']['bodies'] ?? []];
        $context = [
            'project_id' => $projectId,
            'continuity_in' => $continuityIn,
            'group' => $group,
            'budget' => $budget,
            'policy' => $policy,
            'catalogs' => ['behaviors' => Moto3DBehaviorCatalog::document(Moto3DBehaviorCatalog::pinOf($executionDraft['document'])), 'props' => Moto3DPropCatalog::document(Moto3DPropCatalog::pinOf($executionDraft['document'])), 'tolerances' => Moto3DTolerances::document(Moto3DTolerances::pinOf($executionDraft['document'])), 'environment' => Moto3DEnvironmentCatalog::forEnvironment($draft['document']['environment'])],
            'runtime_check' => (new Moto3DRuntimeCheck)->callback($steps, Moto3DCameraCheck::sourceContext((array) $read['shot']), (array) $model['manifest'], (int) (Moto3DPlanningRules::budget($budget)['runtime_checks'] ?? 0), $bodies, MotoShotFilmSource::typedCamera((array) $read['shot'])),
            'camera_plan' => MotoShotFilmSource::typedCamera((array) $read['shot'])
                ? static fn (array $plan, array $execution): array => self::withCameraPlan($cameraBindings ?? new Moto3DCameraBindings, (array) $read['shot'], (array) ($read['execution_inputs']['pins']['camera_catalog'] ?? []), $plan, $execution, (array) $model['manifest'], $steps, $bodies)
                : null,
        ];

        try {
            $result = ($planner ?? (new Moto3DShotPlanner)->plan(...))($read, $model, $context);
        } catch (\Throwable $e) {
            Log::error(self::LOG.': the code planner stopped', ['project_id' => $projectId, 'shot_id' => $shotId, 'exception' => $e]);

            throw new RuntimeException('Bộ lập kế hoạch bằng code dừng vì lỗi khi lập '.$shotId.': '.Str::limit($e->getMessage(), 400).' — chưa lưu gì, không gọi AI.', 0, $e);
        }

        $status = (string) ($result['status'] ?? '');
        $key = is_string($result['planning_key'] ?? null) && $result['planning_key'] !== '' ? $result['planning_key'] : null;
        $unperformed = $status === self::LAYOUT_ONLY ? array_values(array_unique(array_map('strval', (array) ($result['unperformed'] ?? [])))) : [];
        $problems = array_values(array_map(static fn (array $problem): array => Moto3DExecutionCheck::problem(['shot_id' => $problem['shot_id'] ?? $shotId] + $problem + ['code' => 'planner.blocked']), array_filter((array) ($result['problems'] ?? []), 'is_array')));

        if (! in_array($status, ['full', self::LAYOUT_ONLY], true) || ! is_array($result['plan'] ?? null) || ! is_array($result['execution'] ?? null) || $key === null || ($status === self::LAYOUT_ONLY && $unperformed === [])) {
            return ['blocked' => self::codeBlocked($shotId, $key, $problems === [] ? [Moto3DExecutionCheck::problem(['code' => 'planner.blocked', 'shot_id' => $shotId, 'message' => 'Bộ lập kế hoạch bằng code không trả kế hoạch dùng được cho '.$shotId.'.'])] : $problems)];
        }

        $check = Moto3DShotPlanCheck::check((array) $result['plan'], $planContext);
        [$problems, $content] = Moto3DRenderPolicy::contentSplit($problems);

        if (($check['ok'] ?? false) !== true) {
            return ['blocked' => self::codeBlocked($shotId, $key, array_map(static fn (string $error): array => Moto3DExecutionCheck::problem(['code' => 'planner.check_failed', 'shot_id' => $shotId, 'message' => 'Kế hoạch bộ lập bằng code trả về chưa đạt kiểm cấu trúc: '.$error]), array_values((array) ($check['errors'] ?? []))))];
        }

        if (MotoShotFilmSource::typedCamera((array) $read['shot'])) {
            $cameraContext = $bodies + ($unperformed === [] ? [] : ['layout_only' => $unperformed]);

            try {
                $camera = self::withCameraPlan(
                    $cameraBindings ?? new Moto3DCameraBindings,
                    (array) $read['shot'],
                    (array) ($read['execution_inputs']['pins']['camera_catalog'] ?? []),
                    (array) $result['plan'],
                    (array) $result['execution'],
                    (array) $model['manifest'],
                    $steps,
                    $cameraContext,
                );
            } catch (\Throwable $e) {
                Log::error(self::LOG.': the camera compiler stopped', ['project_id' => $projectId, 'shot_id' => $shotId, 'exception' => $e]);

                throw new RuntimeException('Bộ biên dịch camera dừng vì lỗi khi lập '.$shotId.': '.Str::limit($e->getMessage(), 400).' — chưa lưu gì, không gọi AI.', 0, $e);
            }

            if ($camera['problems'] !== []) {
                return ['blocked' => self::codeBlocked($shotId, $key, $camera['problems'])];
            }

            $result['plan'] = $camera['plan'];
            $runtime = self::finalRuntimeProblems((array) $read['shot'], (array) $result['plan'], (array) $result['execution'], (array) $model['manifest'], $steps, $cameraContext);
            [$runtime, $runtimeContent] = Moto3DRenderPolicy::contentSplit($runtime);
            $runtimeErrors = array_values(array_filter($runtime, static fn (array $problem): bool => $problem['severity'] === 'error'));

            if ($runtimeErrors !== []) {
                return ['blocked' => self::codeBlocked($shotId, $key, [...$runtimeErrors, ...$runtimeContent])];
            }

            $problems = [...$problems, ...$camera['warnings'], ...$runtime];
            $content = $runtimeContent;
        }

        if (is_string($result['build']['execution_version'] ?? null) && isset($executionDraft['fixed']['values']['/schema_version'])) {
            $executionDraft['fixed']['values']['/schema_version'] = $result['build']['execution_version'];
        }

        return [
            'blocked' => null,
            'status' => $status,
            'key' => $key,
            'result' => $result,
            'plan' => (array) $result['plan'],
            'execution' => (array) $result['execution'],
            'unperformed' => $unperformed,
            'problems' => $problems,
            'content' => $content,
            'check' => $check,
            'gaps' => [...$draft['gaps'], ...$read['gaps']],
            'policy' => $policy,
            'on' => [
                'applied' => self::appliedOn($planContext, Moto3DCameraCheck::sourceContext((array) $read['shot'])) + ['policy' => $policy],
                'fixed' => $executionDraft['fixed'],
                'plan_context' => $planContext,
                'previous' => (array) $result['execution'],
            ],
        ];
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
     * @return array{plan: array<string, mixed>, execution: array<string, mixed>, problems: list<array<string, mixed>>, warnings: list<array<string, mixed>>} execution: the execution given, with the two hands on a part and the way it goes (two_hand_hold) the camera was solved on: an execution that states none yet has them chosen again before the camera of the shot, and the camera solved on that choice, so every later compile plays what was measured; warnings: what the compiler leaves to answer on a camera it compiled (a subject a whole framing cuts), kept with the build
     */
    private static function withCameraPlan(Moto3DCameraBindings $bindings, array $shot, array $pin, array $plan, array $execution, array $manifest, array $steps, array $context): array
    {
        [$compiledPlan, $compiledExecution] = Moto3DRuntimeCheck::compiled($plan, $execution, $manifest, $steps, Moto3DCameraCheck::sourceContext($shot), $context);
        $camera = $bindings->plan($shot, $pin, $compiledPlan, $compiledExecution, $manifest, $context);

        if ($camera['plan'] === null || $camera['problems'] !== []) {
            return ['plan' => $plan, 'execution' => $execution, 'problems' => $camera['problems'], 'warnings' => []];
        }

        $opening = Moto3DCameraCompiler::stateAtFrame($camera['plan'], 0.0);
        $plan['camera']['plan'] = $camera['plan'];
        $plan['camera']['start'] = ['position' => $opening['position'], 'look_at' => $opening['look_at'], 'focal_mm' => $opening['focal_mm'], 'focus_m' => $opening['focus_m'], 'aperture' => $opening['aperture']];
        $holds = static fn (array $execution): array => array_values(array_filter((array) ($execution['constraints'] ?? []), static fn (mixed $constraint): bool => is_array($constraint) && ($constraint['kind'] ?? null) === 'two_hand_hold'));
        $chosen = $holds($compiledExecution);

        if ($chosen !== [] && $holds($execution) === []) {
            $seen = $holds(Moto3DRuntimeCheck::compiled($plan, $execution, $manifest, $steps, Moto3DCameraCheck::sourceContext($shot), $context)[1]);
            $execution['constraints'] = [...(array) ($execution['constraints'] ?? []), ...$seen];

            if ($seen !== $chosen && $seen !== []) {
                return self::withCameraPlan($bindings, $shot, $pin, $plan, $execution, $manifest, $steps, $context);
            }
        }

        return ['plan' => $plan, 'execution' => $execution, 'problems' => [], 'warnings' => array_values((array) ($camera['warnings'] ?? []))];
    }

    /**
     * The runtime check of the plan as it is stored, after its camera is compiled: the solver checked its candidates
     * before the camera of the shot was solved, so the plan that carries camera.plan is checked again on every exported
     * frame by the same node check (Moto3DRuntimeCheck), under the render policy pinned for the build. Its errors refuse
     * the plan; what the policy allows comes back as warnings, kept with the build.
     *
     * @param  array<string, mixed>  $shot  the approved shot
     * @param  array<string, mixed>  $plan  the plan with its compiled camera
     * @param  array<string, mixed>  $execution  its execution
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model in use
     * @param  list<array<string, mixed>>  $steps  the approved action timeline of the shot
     * @param  array<string, mixed>  $context  policy, bodies and, for a plan of camera and layout only, layout_only
     * @return list<array<string, mixed>> the errors of the check, then its warnings (Moto3DExecutionCheck::problem())
     */
    private static function finalRuntimeProblems(array $shot, array $plan, array $execution, array $manifest, array $steps, array $context): array
    {
        $camera = Moto3DCameraCheck::sourceContext($shot);
        [$compiledPlan, $compiledExecution] = Moto3DRuntimeCheck::compiled($plan, $execution, $manifest, $steps, $camera, $context);

        return (new Moto3DRuntimeCheck)->check($compiledPlan, $compiledExecution, $manifest, $steps, array_values((array) ($camera['people'] ?? [])), $context, true);
    }

    /**
     * @return array{planner: string, solver: string, rules_sha256: string, compiler: string, camera_compiler: string, camera_bindings: string, checker: string, runtime_check: string} the code that plans a shot now: the planner, the layout solver and the recognition rules it reads, the behavior compiler, the camera compiler and bindings, and the checks a plan passes before it is stored; a plan of camera and layout only made under other code is planned again, never reused
     */
    private static function codeVersions(): array
    {
        return [
            'planner' => Moto3DShotPlanner::VERSION,
            'execution_code_sha256' => \App\Video\Superyacht\Support\CanonicalJson::hash(Moto3DShotPlanner::executionCodePins()),
            'solver' => Moto3DShotLayoutSolver::VERSION,
            'rules_sha256' => Moto3DPlanningRules::sha256(),
            'compiler' => Moto3DBehaviorCompiler::VERSION,
            'camera_compiler' => Moto3DCameraCompiler::VERSION,
            'camera_bindings' => Moto3DCameraBindings::VERSION,
            'checker' => Moto3DExecutionCheck::VERSION,
            'runtime_check' => Moto3DRuntimeCheck::VERSION,
        ];
    }

    /**
     * @return array{status: string, plan: Video3DShotPlan, reused: bool, planning_key: ?string, unperformed: list<string>, problems: list<array<string, mixed>>, content: list<array<string, mixed>>, message: string} planByCode() of a plan stored by the code planner; content: contentOf() the plan, which makes it a diagnostic labelled Moto3DRenderPolicy::CONTENT_LABEL
     */
    private static function codeOutcome(Video3DShotPlan $plan, bool $reused): array
    {
        $layoutOnly = self::isLayoutOnly($plan);
        $unperformed = self::unperformedOf($plan);
        $content = self::contentOf($plan);

        return [
            'status' => $layoutOnly ? self::LAYOUT_ONLY : 'full',
            'plan' => $plan,
            'reused' => $reused,
            'planning_key' => is_string($plan->validation_json['build']['planning_key'] ?? null) ? $plan->validation_json['build']['planning_key'] : null,
            'unperformed' => $unperformed,
            'problems' => [],
            'content' => $content,
            'warnings' => array_values((array) ($plan->validation_json['build']['warnings'] ?? [])),
            'message' => ($reused ? 'Dùng lại kế hoạch 3D bản '.$plan->revision.' lập bằng code trên đúng nguồn này' : 'Đã lập bằng code kế hoạch 3D bản '.$plan->revision.' (đề xuất)').' của '.$plan->shot_id
                .($layoutOnly ? ' — chỉ camera và bố cục, chưa diễn: '.implode(', ', $unperformed).'; không tính là shot đã diễn xong.' : ' — đã lập chuyển động cho mọi bước; xem trước và các cảnh báo rồi duyệt.')
                .($content === [] ? '' : ' '.Moto3DRenderPolicy::CONTENT_LABEL.': '.count($content).' yêu cầu bắt buộc chưa đạt ('.implode(' | ', array_map(static fn (array $problem): string => '['.$problem['code'].'] '.($problem['requirement_id'] ?? ''), array_slice($content, 0, 3))).') — chỉ xuất được file chẩn đoán, không tính bản đạt, không dùng lại.')
                .' Không gọi AI, không tính tiền.',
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
     * @return ?array{shot_id: string, links: list<array{binding_id: string, continues: array<string, mixed>, parameters?: array{speed_mps: float}}>, continuous: bool, moving: bool, in_place: bool, at_ms: int, frame: array{kind: string, basis: string}, characters: list<array<string, mixed>>, parts: list<array<string, mixed>>, vehicle: array{position: mixed, heading_deg: mixed, distance_m?: ?float, speed_mps?: ?float}, carried: array<string, list<array<string, mixed>>>} the state of the shot before this one in the approved timeline (Moto3DShotLayoutSolver continuity_in), when its execution links an action into this shot (a binding whose continues, fixed by the execution draft from the approved sources, names it), the source opens this shot in continuity with it (Moto3DFilmShotSource::opensContinuous(), with no action carried across as well) or, in the same set, on the vehicle still moving on from it (Moto3DFilmShotSource::opensMoving()) or in place after it (Moto3DFilmShotSource::opensInPlace()): read from the newest revision of that shot that is in use or proposed, with an execution (a proposal made after the plan in use is the one the film goes on to use: the shots of a film are planned again in their order), at the end of the range the timeline uses of it (used_start_ms + used_duration_ms of its row, SPEC II.5) by continuityState(), in the world when both shots stand in the same set, else in the frame of the vehicle of that plan; null when the shot opens the timeline, the sources neither link an action, nor open it continuous, nor open it moving or in place in the same set, or that shot has no such plan yet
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
        $plan = $revisions
            ->filter(static fn (Video3DShotPlan $plan): bool => is_array($plan->execution_json) && (($plan->is_selected && $plan->status === Video3DShotPlan::STATUS_APPROVED) || $plan->status === Video3DShotPlan::STATUS_PROPOSED))
            ->sortByDesc(static fn (Video3DShotPlan $plan): int => (int) $plan->revision)
            ->first();

        if ($plan === null) {
            return null;
        }

        return self::continuityFrom($shotId, $read, $before, (array) $plan->plan_json, (array) $plan->execution_json);
    }

    /**
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @return ?array<string, mixed> groupFrom() of the shot over the run of shots of its set around it on the approved timeline (groupRun()), read now; null when it rides with no other shot
     */
    private function groupIn(string $projectId, string $shotId, array $read): ?array
    {
        $run = self::groupRun($shotId, $read);

        if ($run === []) {
            return null;
        }

        $others = array_values(array_diff($run, [$shotId]));
        $reads = $this->sources->forExecutions($projectId, $others);
        $ordered = [];

        foreach ($run as $id) {
            $ordered[$id] = $id === $shotId ? $read : ($reads[$id] ?? null);
        }

        return self::groupFrom($projectId, $shotId, array_filter($ordered, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @return list<string> the shots of the run around it on the approved timeline (execution_inputs.timeline_index): the same location, one after another, in film order; [] when no other shot stands next to it there
     */
    public static function groupRun(string $shotId, array $read): array
    {
        $timeline = array_values(array_filter((array) ($read['execution_inputs']['timeline_index'] ?? []), 'is_array'));
        $ids = array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $timeline);
        $at = array_search($shotId, $ids, true);

        if ($at === false || ! is_string($timeline[$at]['location'] ?? null)) {
            return [];
        }

        $first = $at;
        $last = $at;

        while ($first > 0 && ($timeline[$first - 1]['location'] ?? null) === $timeline[$at]['location']) {
            $first--;
        }

        while ($last < count($timeline) - 1 && ($timeline[$last + 1]['location'] ?? null) === $timeline[$at]['location']) {
            $last++;
        }

        return $first === $last ? [] : array_slice($ids, $first, $last - $first + 1);
    }

    /**
     * The group of shots around a shot on its set: the ride the vehicle rides through them without stopping that the shot
     * belongs to (Moto3DShotPlanner::rideGroup(): the side each arc turns to, the headings the first shot may open with,
     * the ride that eases into a shot that opens on the vehicle still moving), each ease with the speed it reaches: the
     * speed that shot enters at when it is planned on its own (exitSpeed()); an ease whose shot code cannot plan is left
     * out (that ride keeps its speed). And opening_after: the shot the source opens in place right after it, as it opens
     * when planned on its own (openingAfter()), so the solver leaves the people where that shot can open them. And rest:
     * the object that holds the vehicle in this shot and the shots around it, with the headings their texts ask of it
     * there (Moto3DFilmSet::restView()), so each of them turns it the same way.
     *
     * @param  array<string, array<string, mixed>>  $reads  Video3DSourceService::forExecution() of the run of shots of one set around the shot, by shot id, in film order
     * @return ?array<string, mixed> null when the shot rides with no other shot, no shot opens in place after it, none of the run ends on the finished vehicle and no object holds the vehicle
     */
    public static function groupFrom(string $projectId, string $shotId, array $reads): ?array
    {
        $shots = array_values(array_filter(array_map(static fn (array $read): mixed => ($read['ready'] ?? false) === true ? ($read['shot'] ?? null) : null, $reads), 'is_array'));
        $group = Moto3DShotPlanner::rideGroup($shotId, $shots);
        $after = self::openingAfter($projectId, $shotId, $reads);
        $footprint = self::runFootprint($shotId, $reads);
        $rest = Moto3DFilmSet::restView($shotId, $shots, array_values(array_filter((array) ($reads[$shotId]['model']['manifest']['parts'] ?? []), 'is_array')));
        $opening = ($after === null ? [] : ['opening_after' => $after]) + ($footprint === null ? [] : ['footprint' => $footprint]) + ($rest === null ? [] : ['rest' => $rest]);

        if ($group === null) {
            return $opening === [] ? null : $opening;
        }

        foreach ($group['eases'] as $actionId => $ease) {
            $exit = is_array($reads[$ease['into']] ?? null) ? self::exitSpeed($projectId, $ease['into'], $reads[$ease['into']]) : null;

            if ($exit === null) {
                unset($group['eases'][$actionId]);

                continue;
            }

            $group['eases'][$actionId] += ['to_mps' => $exit['speed_mps'], 'planning_key' => $exit['planning_key'], 'basis' => $exit['basis']];
        }

        return $group + $opening;
    }

    /**
     * The speed a shot that opens on the vehicle still moving enters at when it is planned on its own (alone()): the
     * speed_from_mps of the ride_in_stop that opens it in that plan — the speed its approved camera holds the vehicle at
     * (the solver rides slower until it does).
     *
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of that shot, ready, with the 3D model in use and its manifest
     * @return ?array{shot_id: string, speed_mps: float, planning_key: string, basis: string} null when code cannot plan it or no ride_in_stop opens it
     */
    private static function exitSpeed(string $projectId, string $shotId, array $read): ?array
    {
        $alone = self::alone($projectId, $shotId, $read);
        $speed = $alone['speed'] ?? null;

        return $speed === null ? null : ['shot_id' => $shotId, 'speed_mps' => $speed, 'planning_key' => $alone['key'], 'basis' => "{$shotId} lập riêng (không continuity_in) vào ở {$speed} m/s: tốc độ camera đã duyệt của nó giữ được xe"];
    }

    /**
     * The opening of the shot the source opens in place right after a shot (Moto3DFilmShotSource::opensInPlace(): the same
     * scene, location and zone, the story going on across the cut), for the people its opening camera frames — a person
     * the framing check of that camera holds in frame at its first frame, or who holds the thing it holds there
     * (held_by) —, as it opens when planned on its own (alone()): its opening camera, and where each of those people
     * stands and faces with the box of each such thing (the corners, one point for a thing without a box) in the frame
     * of their body.
     *
     * @param  array<string, array<string, mixed>>  $reads  Video3DSourceService::forExecution() of the run of shots of one set around the shot, by shot id, in film order
     * @return ?array{shot_id: string, camera: array{position: list<float>, look_at: list<float>, focal_mm: float}, characters: list<array{id: string, position: list<float>, heading_deg: float, framed: list<list<list<float>>>}>, planning_key: string, basis: string} null when no shot of the run opens in place right after it, its opening camera frames no person, or code cannot plan it
     */
    private static function openingAfter(string $projectId, string $shotId, array $reads): ?array
    {
        $ids = array_keys($reads);
        $at = array_search($shotId, $ids, true);
        $nextId = $at === false ? null : ($ids[$at + 1] ?? null);
        $next = $nextId === null ? null : $reads[$nextId];
        $index = array_column(array_values(array_filter((array) ($reads[$shotId]['execution_inputs']['timeline_index'] ?? []), 'is_array')), null, 'id');

        if (! is_array($next) || ($next['ready'] ?? false) !== true || ! is_array($next['shot'] ?? null) || ! Moto3DFilmShotSource::opensInPlace((array) $next['shot'], $index[$shotId] ?? null)) {
            return null;
        }

        $placements = (array) ($next['shot']['states']['frames']['first']['placements'] ?? []);
        $alone = self::alone($projectId, (string) $nextId, $next);
        $framed = [];

        foreach (($alone['camera'] ?? null) === null ? [] : $alone['framed'] as $ref => $corners) {
            $holder = ($placements[$ref]['relation'] ?? null) === 'held_by' ? ($placements[$ref]['anchor_ref'] ?? null) : $ref;

            if (is_string($holder) && preg_match('/^character:(CH[0-9]{2})$/', $holder, $match) === 1) {
                $framed[$match[1]][] = $corners;
            }
        }

        $characters = [];

        foreach ($framed === [] ? [] : $alone['characters'] as $person) {
            if (isset($framed[$person['id']])) {
                $local = static fn (array $point): array => array_map(static fn (float $value): float => round($value, 6), Moto3DCoordinates::rotateByHeading([$point[0] - $person['position'][0], $point[1], $point[2] - $person['position'][2]], -$person['heading_deg']));
                $characters[] = ['id' => $person['id'], 'position' => $person['position'], 'heading_deg' => $person['heading_deg'],
                    'framed' => array_map(static fn (array $corners): array => array_map($local, $corners), $framed[$person['id']])];
            }
        }

        return $characters === [] ? null : ['shot_id' => (string) $nextId, 'camera' => $alone['camera'], 'characters' => $characters, 'planning_key' => $alone['key'],
            'basis' => "{$nextId} mở tại chỗ ngay sau {$shotId} và camera mở đầu đã duyệt của nó phải thấy ".implode(', ', array_column($characters, 'id')).' (người đó hoặc vật người đó cầm); lập riêng (không continuity_in), nó đặt hộp của thứ được thấy ở chỗ này trên thân người'];
    }

    private static function runFootprint(string $shotId, array $reads): ?array
    {
        $ids = array_keys($reads);
        $at = array_search($shotId, $ids, true);

        foreach ($at === false ? [] : array_slice($ids, $at) as $id) {
            $state = $reads[$id]['shot']['states']['after']['states']['vehicle|completion'] ?? null;

            if (($reads[$id]['ready'] ?? false) === true && is_array($state) && ($state['value'] ?? null) === 'finished') {
                $evidence = is_string($state['evidence_ref'] ?? null) ? $state['evidence_ref'] : null;

                return ['parts' => 'all', 'shot_id' => (string) $id, 'evidence_ref' => $evidence,
                    'basis' => "{$id} kết thúc với xe hoàn chỉnh (states.after vehicle|completion = finished".($evidence === null ? '' : ", {$evidence}").') trên cùng bối cảnh liền mạch, nên chỗ đặt xe chừa đủ cho xe hoàn chỉnh'];
            }
        }

        return null;
    }

    /**
     * What a shot planned on its own (no continuity_in, no group) tells the shot before it: the speed_from_mps of the
     * ride_in_stop that opens it at 0 ms, where each person stands and faces at its first frame, its opening camera
     * (camera.start: the approved numbers placed on that layout) and what the framing check of the camera holds in frame
     * at its first frame (Moto3DCameraCompiler::framing(): the framing reference of the camera, and that of a segment
     * that holds still from it or ends on it) where its camera track places it then. Kept for the process by the
     * planning key of that plan.
     *
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of that shot, ready, with the 3D model in use and its manifest
     * @return ?array{key: string, speed: ?float, characters: list<array{id: string, position: list<float>, heading_deg: float}>, framed: array<string, list<list<float>>>, camera: ?array{position: list<float>, look_at: list<float>, focal_mm: float}} framed: by reference, the corners of its box at the first frame, or its point when its track pins no box; null when the shot has no execution inputs or model, or code cannot plan it
     */
    private static function alone(string $projectId, string $shotId, array $read): ?array
    {
        if (! is_array($read['execution_inputs'] ?? null) || ! is_array($read['model']['manifest'] ?? null)) {
            return null;
        }

        $key = Moto3DShotPlanner::planningKey($read, (array) $read['model'], ['continuity_in' => null, 'policy' => Moto3DRenderPolicy::pin()], Moto3DShotLayoutSolver::VERSION);

        if (! array_key_exists($key, self::$alone)) {
            try {
                $code = self::codePlan($projectId, $shotId, $read, null);
            } catch (RuntimeException) {
                $code = ['blocked' => true];
            }

            $facts = null;

            if ($code['blocked'] === null) {
                $start = (array) ($code['plan']['camera']['start'] ?? []);
                $facts = ['speed' => null, 'characters' => [], 'framed' => [], 'camera' => Moto3DStructure::vec3($start['position'] ?? null) && Moto3DStructure::vec3($start['look_at'] ?? null) && is_numeric($start['focal_mm'] ?? null)
                    ? ['position' => array_map('floatval', array_values((array) $start['position'])), 'look_at' => array_map('floatval', array_values((array) $start['look_at'])), 'focal_mm' => (float) $start['focal_mm']]
                    : null];

                foreach ((array) ($code['execution']['bindings'] ?? []) as $binding) {
                    if (is_array($binding) && ($binding['behavior_id'] ?? null) === 'ride_in_stop' && (int) ($binding['start_ms'] ?? -1) === 0 && is_numeric($binding['parameters']['speed_from_mps'] ?? null)) {
                        $facts['speed'] = round((float) $binding['parameters']['speed_from_mps'], 4);

                        break;
                    }
                }

                foreach ((array) ($code['plan']['initial_state']['characters'] ?? []) as $person) {
                    if (is_array($person) && is_string($person['id'] ?? null) && Moto3DStructure::vec3($person['position'] ?? null)) {
                        $facts['characters'][] = ['id' => $person['id'], 'position' => array_map('floatval', array_values((array) $person['position'])), 'heading_deg' => (float) ($person['heading_deg'] ?? 0)];
                    }
                }

                $compiled = (array) ($code['plan']['camera']['plan'] ?? []);
                $refs = [$read['shot']['camera']['framing_ref'] ?? null];

                foreach ((array) ($compiled['segments'] ?? []) as $segment) {
                    $still = is_array($segment) && ($segment['position']['kind'] ?? null) === 'hold' && (int) ($segment['start_frame'] ?? -1) === 0;

                    if (is_array($segment) && ($still || (int) ($segment['end_frame'] ?? 0) === 1)) {
                        $refs[] = $segment['framing_ref'] ?? null;
                    }
                }

                foreach (array_unique(array_filter($refs, 'is_string')) as $ref) {
                    $first = array_values(array_filter((array) ($compiled['tracks'][$ref]['samples'] ?? []), static fn (mixed $sample): bool => is_array($sample) && (int) ($sample['frame'] ?? -1) === 0))[0] ?? null;
                    $box = $first['box'] ?? null;

                    if (is_array($box) && Moto3DStructure::vec3($box['min'] ?? null) && Moto3DStructure::vec3($box['max'] ?? null)) {
                        $low = array_map('floatval', array_values((array) $box['min']));
                        $high = array_map('floatval', array_values((array) $box['max']));
                        $facts['framed'][$ref] = [];

                        foreach ([$low[0], $high[0]] as $x) {
                            foreach ([$low[1], $high[1]] as $y) {
                                foreach ([$low[2], $high[2]] as $z) {
                                    $facts['framed'][$ref][] = [$x, $y, $z];
                                }
                            }
                        }
                    } elseif (Moto3DStructure::vec3($first['position'] ?? null)) {
                        $facts['framed'][$ref] = [array_map('floatval', array_values((array) $first['position']))];
                    }
                }
            }

            self::$alone[$key] = $facts;
        }

        return self::$alone[$key] === null ? null : ['key' => $key] + self::$alone[$key];
    }

    /**
     * The camera revisions of shots whose approved camera fails a check: cameraOptions() of each shot on the sources in use,
     * with the state the shot before leaves and the ride group it belongs to, as planByCode() plans it. Read-only: nothing
     * is stored and no AI is called; a revision changes the approved camera only through video:shots-camera-revision.
     *
     * @param  list<string>  $shotIds
     * @return array<string, array<string, mixed>> cameraOptions() by shot; a shot whose sources are not ready says why (blocked)
     */
    public function cameraSearch(string $projectId, array $shotIds, int $budget = self::CAMERA_SEARCH_BUDGET): array
    {
        $shotIds = array_values(array_unique($shotIds));

        if ($shotIds === []) {
            return [];
        }

        return self::cameraOptionsForFilm($projectId, $this->filmReads($projectId, $shotIds), $shotIds, $budget, $this->planner, $this->cameraBindings);
    }

    /**
     * @param  non-empty-list<string>  $shotIds
     * @return array<string, array<string, mixed>> forExecutions() of every shot of the film in timeline order, then the shots asked that the timeline does not name
     */
    private function filmReads(string $projectId, array $shotIds): array
    {
        $first = $this->sources->forExecution($projectId, $shotIds[0]);
        $timeline = (array) ($first['execution_inputs']['timeline_index'] ?? $first['execution_inputs']['timeline'] ?? []);
        $ids = array_values(array_filter(array_column($timeline, 'id'), 'is_string'));

        return $this->sources->forExecutions($projectId, array_values(array_unique([...$ids, ...$shotIds])));
    }

    /**
     * Search on the approved inputs, not on the last plan stored in the database. Replan the prefix in memory under
     * the current solver, then carry its state exactly as the batch does. A camera proposal is never selected here.
     *
     * @param  array<string, array<string, mixed>>  $reads  forExecutions(), in timeline order, including group/lookahead shots
     * @param  list<string>  $shotIds  the requested shots
     * @return array<string, array<string, mixed>> runtime proposals with the upstream planning keys that produced their state
     */
    public static function cameraOptionsForFilm(string $projectId, array $reads, array $shotIds, int $budget = self::CAMERA_SEARCH_BUDGET, ?\Closure $planner = null, ?Moto3DCameraBindings $cameraBindings = null): array
    {
        $out = [];
        $previous = null;
        $upstream = [];
        $prefixProblem = null;
        $remaining = array_fill_keys($shotIds, true);

        foreach ($reads as $shotId => $read) {
            if ($remaining === []) {
                break;
            }

            if (($read['ready'] ?? false) !== true || ! is_array($read['execution_inputs'] ?? null)) {
                $prefixProblem ??= $shotId.': '.(implode(' ', (array) (($read['ready'] ?? false) ? ($read['execution_missing'] ?? []) : ($read['missing'] ?? []))) ?: 'Chưa đủ nguồn đã duyệt.');
            }

            if ($prefixProblem !== null) {
                if (isset($remaining[$shotId])) {
                    $out[$shotId] = ['version' => self::CAMERA_SEARCH_VERSION, 'shot_id' => $shotId, 'blocked' => 'Chưa tính được trạng thái nối cảnh từ nguồn hiện tại: '.$prefixProblem,
                        'tried' => 0, 'before' => [], 'options' => [], 'limit' => null, 'upstream' => $upstream];
                    unset($remaining[$shotId]);
                }

                continue;
            }

            $index = array_column((array) ($read['execution_inputs']['timeline_index'] ?? $read['execution_inputs']['timeline'] ?? []), null, 'id');
            $continuity = $previous === null ? null : self::continuityFrom($shotId, $read, $index[$previous['id']] ?? ['id' => $previous['id']], $previous['plan'], $previous['execution']);
            $group = self::groupFrom($projectId, $shotId, $reads);

            if (isset($remaining[$shotId])) {
                $out[$shotId] = self::cameraOptions($projectId, $shotId, $read, $continuity, $group, $budget, $planner, $cameraBindings) + ['upstream' => $upstream];
                unset($remaining[$shotId]);

                if ($remaining === []) {
                    break;
                }
            }

            $code = self::codePlan($projectId, $shotId, $read, $continuity, $planner, $cameraBindings, $group);

            if ($code['blocked'] !== null) {
                $prefixProblem = $shotId.': '.$code['blocked']['message'];

                continue;
            }

            $previous = ['id' => $shotId, 'plan' => $code['plan'], 'execution' => $code['execution']];
            $upstream[] = ['shot_id' => $shotId, 'planning_key' => $code['key'], 'model_sha256' => $read['model']['sha256'] ?? null];
        }

        foreach (array_keys($remaining) as $shotId) {
            $out[$shotId] = ['version' => self::CAMERA_SEARCH_VERSION, 'shot_id' => $shotId, 'blocked' => 'Shot không có trong chuỗi nguồn hiện tại.', 'tried' => 0, 'before' => [], 'options' => [], 'limit' => null];
        }

        return $out;
    }

    /**
     * The camera revisions the search finds for one shot whose approved camera fails a check: changes of the approved
     * numbers (CAMERA_STEPS, inside MotoShotsFilmCheck::CAMERA_RANGES) — one number at a time, nearest first, then two at
     * once: the best single changes of two numbers, then the two best values of each number crossed (cameraTrials(),
     * cameraPairs()) — each set of numbers planned once, whole, by codePlan() and the gate a stored plan passes
     * (layout, reach, contact, the runtime check on the frames), up to $budget plans. Each option says its cells before and
     * after as rows of a patch of video:shots-camera-revision ({shot, field, from, to}), its numbers, the errors it clears
     * and those it adds, and its weakest requirement (the smallest share of frames passed); an option code cannot plan
     * says why (blocked) and clears nothing, since no check ran on it. The options rank planned before blocked, then by
     * new failures, the errors left, the camera errors left and the share of the weakest source count. Fields are tried
     * in turns, so a small budget reaches lenses too. When no planned option clears every mandatory error within the
     * budget, limit is a planner.solver_limit: the search stopped, the shot is not proven unsolvable. These are runtime
     * checks, never evidence that rendered frames have passed; the report pins its source, model and checking code.
     *
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @param  ?array<string, mixed>  $continuity  continuityIn() of the shot
     * @param  ?array<string, mixed>  $group  groupIn() of the shot
     * @return array{shot_id: string, blocked: ?string, tried: int, before: list<array<string, mixed>>, options: list<array<string, mixed>>, limit: ?array<string, mixed>, search?: array{original: int, tried: int, reused: int, pairs: int, priority: list<string>, budget: int, elapsed_ms: int}}
     */
    public static function cameraOptions(string $projectId, string $shotId, array $read, ?array $continuity, ?array $group, int $budget = self::CAMERA_SEARCH_BUDGET, ?\Closure $planner = null, ?Moto3DCameraBindings $cameraBindings = null): array
    {
        $camera = (array) ($read['execution_inputs']['shot']['camera'] ?? $read['shot']['camera'] ?? []);
        $errors = static fn (array $changes): array => self::gatedPlan($projectId, $shotId, self::withCamera($read, $changes), $continuity, $group, $planner, $cameraBindings)['errors'];
        $before = $errors([]);
        $isCamera = static fn (array $problem): bool => str_starts_with((string) ($problem['code'] ?? ''), 'camera.');
        $out = ['version' => self::CAMERA_SEARCH_VERSION, 'shot_id' => $shotId, 'blocked' => null, 'tried' => 0, 'before' => array_values($before), 'options' => [], 'limit' => null,
            'validation' => ['layer' => 'runtime', 'render_verified' => false],
            'inputs' => Moto3DShotPlanner::planningInputs($read, (array) $read['model'], ['continuity_in' => $continuity, 'group' => $group], Moto3DShotLayoutSolver::VERSION),
            'renderer' => Video3DRenderService::rendererVersion()];

        if (isset($before['planner.blocked|'])) {
            $out['blocked'] = $before['planner.blocked|']['message'];

            return $out;
        }

        if (array_filter($before, $isCamera) === []) {
            return $out;
        }

        $option = static function (array $changes) use ($errors, $before, $isCamera, $camera, $shotId): array {
            $after = $errors($changes);
            $weakest = self::weakestCameraRequirement(array_values(array_filter($after, $isCamera)));

            $numbers = array_replace(array_intersect_key($camera, array_flip(['lens_mm', 'distance_m', 'azimuth_deg', 'vertical_mode', 'vertical_value'])), $changes);
            $patch = array_map(static fn (string $field, float $value): array => ['shot' => $shotId, 'field' => $field, 'from' => self::cameraCell((float) $camera[$field]), 'to' => self::cameraCell($value)], array_keys($changes), array_values($changes));
            $blocked = $after['planner.blocked|']['message'] ?? null;

            return ['changes' => $changes, 'patch' => $patch, 'camera' => $numbers, 'blocked' => $blocked, 'errors' => count($after), 'camera_errors' => count(array_filter($after, $isCamera)),
                'cleared' => $blocked === null ? array_values(array_diff(array_keys($before), array_keys($after))) : [], 'added' => array_values(array_diff(array_keys($after), array_keys($before))), 'weakest' => $weakest,
                'after' => array_values($after),
                'rank' => [$blocked === null ? 0 : 1, count(array_diff(array_keys($after), array_keys($before))), count($after), count(array_filter($after, $isCamera)), -($weakest['share'] ?? 1.0)]];
        };
        $started = hrtime(true);
        $trials = self::cameraTrials($camera, array_values($before), $budget, $option);
        $options = $trials['options'];
        $out['tried'] = $trials['tried'];
        $out['options'] = $options;
        $out['search'] = ['original' => 1, 'tried' => $trials['tried'], 'reused' => $trials['reused'], 'pairs' => $trials['pairs'], 'priority' => $trials['priority'], 'budget' => $budget, 'elapsed_ms' => (int) round((hrtime(true) - $started) / 1e6)];

        if (! self::cleanCameraOption($options[0] ?? null)) {
            $out['limit'] = ['code' => 'planner.solver_limit', 'severity' => 'warning', 'shot_id' => $shotId,
                'message' => "Tìm camera cho {$shotId}: đã lập {$out['tried']}/{$budget} phương án trong miền cho phép, chưa có phương án đạt mọi kiểm bắt buộc (tốt nhất ".(($options[0]['blocked'] ?? null) !== null ? 'cũng không lập được' : 'còn '.($options[0]['errors'] ?? count($before)).' lỗi, trong đó '.($options[0]['camera_errors'] ?? count(array_filter($before, $isCamera))).' lỗi camera').') — dừng trong miền và ngân sách tìm, chưa kết luận vô nghiệm.',
                'actual' => ['tried' => $out['tried'], 'budget' => $budget, 'before' => count(array_filter($before, $isCamera))]];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, float>>  $changes  by shot, the numbers of its opening camera to try together
     * @return array{blocked: ?string, errors: array{before: int, after: int}, added: int, shots: array<string, array<string, mixed>>} cameraFilm() on the sources in use; nothing is stored and no AI is called
     */
    public function cameraFilmCheck(string $projectId, array $changes): array
    {
        if ($changes === []) {
            return ['blocked' => null, 'errors' => ['before' => 0, 'after' => 0], 'added' => 0, 'shots' => []];
        }

        return self::cameraFilm($projectId, $this->filmReads($projectId, array_keys($changes)), $changes, $this->planner, $this->cameraBindings);
    }

    /**
     * Every shot of the film planned again in order with the camera changes of all shots at once, each with the continuity
     * and the group the changed film gives it: an option found for one shot can move the state the next shot opens on, and
     * two options that each pass alone can fail together.
     *
     * @param  array<string, array<string, mixed>>  $reads  forExecutions(), in timeline order
     * @param  array<string, array<string, float>>  $changes  by shot, the numbers of its opening camera
     * @return array{blocked: ?string, errors: array{before: int, after: int}, added: int, shots: array<string, array{changed: bool, reused: bool, before: list<array<string, mixed>>, after: list<array<string, mixed>>, cleared: list<string>, added: list<string>}>} the mandatory errors of each shot before and after; blocked names the shot that cannot be read or planned, and no shot after it is measured
     */
    public static function cameraFilm(string $projectId, array $reads, array $changes, ?\Closure $planner = null, ?Moto3DCameraBindings $cameraBindings = null): array
    {
        $films = ['before' => $reads, 'after' => $reads];

        foreach ($changes as $shotId => $numbers) {
            if (! isset($reads[$shotId])) {
                return ['blocked' => "{$shotId}: shot không có trong chuỗi nguồn hiện tại.", 'errors' => ['before' => 0, 'after' => 0], 'added' => 0, 'shots' => []];
            }

            $films['after'][$shotId] = self::withCamera($reads[$shotId], $numbers);
        }

        $out = ['blocked' => null, 'errors' => ['before' => 0, 'after' => 0], 'added' => 0, 'shots' => []];
        $previous = ['before' => null, 'after' => null];

        foreach ($reads as $shotId => $read) {
            if (($read['ready'] ?? false) !== true || ! is_array($read['execution_inputs'] ?? null)) {
                $out['blocked'] = $shotId.': '.(implode(' ', (array) (($read['ready'] ?? false) ? ($read['execution_missing'] ?? []) : ($read['missing'] ?? []))) ?: 'Chưa đủ nguồn đã duyệt.');

                break;
            }

            $index = array_column((array) ($read['execution_inputs']['timeline_index'] ?? $read['execution_inputs']['timeline'] ?? []), null, 'id');
            $inputs = [];
            $planned = [];

            foreach ($films as $side => $film) {
                $last = $previous[$side];
                $inputs[$side] = [
                    $film[$shotId],
                    $last === null ? null : self::continuityFrom($shotId, $film[$shotId], $index[$last['id']] ?? ['id' => $last['id']], $last['plan'], $last['execution']),
                    self::groupFrom($projectId, $shotId, $film),
                ];
                $planned[$side] = $side === 'after' && $inputs['after'] === $inputs['before']
                    ? $planned['before']
                    : self::gatedPlan($projectId, $shotId, $inputs[$side][0], $inputs[$side][1], $inputs[$side][2], $planner, $cameraBindings);
                $previous[$side] = ['id' => $shotId, 'plan' => $planned[$side]['code']['plan'] ?? [], 'execution' => $planned[$side]['code']['execution'] ?? []];
                $out['errors'][$side] += count($planned[$side]['errors']);
            }

            $added = array_values(array_diff(array_keys($planned['after']['errors']), array_keys($planned['before']['errors'])));
            $out['added'] += count($added);
            $out['shots'][$shotId] = ['changed' => isset($changes[$shotId]), 'reused' => $inputs['after'] === $inputs['before'],
                'before' => array_values($planned['before']['errors']), 'after' => array_values($planned['after']['errors']),
                'cleared' => array_values(array_diff(array_keys($planned['before']['errors']), array_keys($planned['after']['errors']))), 'added' => $added];
            $stopped = $planned['after']['code']['blocked'] ?? $planned['before']['code']['blocked'] ?? null;

            if ($stopped !== null) {
                $out['blocked'] = $shotId.': '.$stopped['message'];

                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @param  array<string, float>  $changes  numbers of its opening camera
     * @return array<string, mixed> the read with those numbers, its fingerprint changed with them so a plan kept by planning key (alone()) is never the plan of the approved camera
     */
    private static function withCamera(array $read, array $changes): array
    {
        if ($changes === []) {
            return $read;
        }

        foreach ($changes as $field => $value) {
            $read['shot']['camera'][$field] = $value;

            if (is_array($read['execution_inputs']['shot']['camera'] ?? null)) {
                $read['execution_inputs']['shot']['camera'][$field] = $value;
            }
        }

        return ['source_fingerprint' => CanonicalJson::hash(['source_fingerprint' => $read['source_fingerprint'] ?? null, 'camera' => $changes])] + $read;
    }

    /**
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @param  ?array<string, mixed>  $continuity  continuityIn() of the shot
     * @param  ?array<string, mixed>  $group  groupIn() of the shot
     * @return array{code: array<string, mixed>, errors: array<string, array<string, mixed>>} codePlan() of the shot and the mandatory errors left at the gate a stored plan passes, by cameraProblemKey(); a shot code cannot plan has the one error planner.blocked
     */
    private static function gatedPlan(string $projectId, string $shotId, array $read, ?array $continuity, ?array $group, ?\Closure $planner, ?Moto3DCameraBindings $cameraBindings): array
    {
        $code = self::codePlan($projectId, $shotId, $read, $continuity, $planner, $cameraBindings, $group);

        if ($code['blocked'] !== null) {
            return ['code' => $code, 'errors' => ['planner.blocked|' => ['code' => 'planner.blocked', 'severity' => 'error', 'message' => (string) $code['blocked']['message']]]];
        }

        $gate = self::executionGate($code['plan'], $code['execution'], (array) $read['model']['manifest'], $code['on']['applied'], $code['on']['fixed'], $code['on']['plan_context'], $code['on']['previous'], $code['unperformed']);
        $errors = [];

        foreach ([...$code['problems'], ...$code['content'], ...$gate['problems'], ...$gate['content']] as $problem) {
            if (($problem['severity'] ?? 'error') === 'error') {
                $errors[self::cameraProblemKey($problem)] ??= $problem;
            }
        }

        return ['code' => $code, 'errors' => $errors];
    }

    /** @return string identity of a failure, preserving distinct contacts and measures of the same binding or requirement */
    private static function cameraProblemKey(array $problem): string
    {
        return implode('|', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR), [
            $problem['code'] ?? '', $problem['requirement_id'] ?? '', $problem['binding_id'] ?? '', $problem['constraint_id'] ?? '',
            $problem['path'] ?? '', $problem['expected']['measure'] ?? '', $problem['expected']['result'] ?? '', $problem['expected']['subject'] ?? '',
        ]));
    }

    /** @return ?array<string, mixed> the failing requirement furthest from its source count, on runtime or rendered evidence */
    private static function weakestCameraRequirement(array $problems): ?array
    {
        $weakest = null;

        foreach ($problems as $problem) {
            $actual = is_array($problem['actual'] ?? null) ? $problem['actual'] : [];
            $passed = $actual['passed_frames'] ?? $actual['readable_frames'] ?? null;
            $window = $actual['window_frames'] ?? $actual['measured_frames'] ?? null;
            $required = $problem['expected']['min_frames'] ?? null;
            $share = is_numeric($passed) && is_numeric($required) && (float) $required > 0 ? (float) $passed / (float) $required : 0.0;

            if ($weakest === null || $share < $weakest['share']) {
                $weakest = ['requirement_id' => $problem['requirement_id'] ?? null, 'code' => $problem['code'], 'passed_frames' => $passed,
                    'required_frames' => $required, 'window_frames' => $window, 'frame' => $problem['frame'] ?? null, 'share' => round($share, 4)];
            }
        }

        return $weakest;
    }

    /** An option with contact, reach or another mandatory failure is not a completed search. */
    private static function cleanCameraOption(?array $option): bool
    {
        return $option !== null && array_key_exists('blocked', $option) && $option['blocked'] === null && ($option['errors'] ?? null) === 0;
    }

    /**
     * @param  array<string, mixed>  $camera  the opening camera of the shot
     * @param  list<array<string, mixed>>  $before  the mandatory errors of the approved camera
     * @param  \Closure(array<string, float>): array<string, mixed>  $evaluate  the option of a change of the approved numbers, planned whole and checked, with its rank (cameraOptions())
     * @return array{tried: int, reused: int, pairs: int, priority: list<string>, options: list<array<string, mixed>>} the single changes in turns (cameraSearchSteps()), then the pairs of cameraPairs() while no option is clean and the budget lasts; each set of numbers is planned once (one met again is counted reused and never planned again), the options ranked best first in a stable order
     */
    private static function cameraTrials(array $camera, array $before, int $budget, \Closure $evaluate): array
    {
        $seen = [self::cameraNumbersKey($camera, []) => true];
        $tried = 0;
        $reused = 0;
        $pairs = 0;
        $byRank = static fn (array $a, array $b): int => $a['rank'] <=> $b['rank'];
        $try = static function (array $changes) use (&$seen, &$tried, &$reused, $camera, $evaluate): ?array {
            $key = self::cameraNumbersKey($camera, $changes);

            if (isset($seen[$key])) {
                $reused++;

                return null;
            }

            $seen[$key] = true;
            $tried++;

            return $evaluate($changes);
        };
        $singles = [];

        foreach (self::cameraSearchSteps($camera) as [$field, $value]) {
            if ($tried >= $budget) {
                break;
            }

            $found = $try([$field => $value]);

            if ($found !== null) {
                $singles[] = $found;
            }
        }

        usort($singles, $byRank);
        $options = $singles;
        $priority = self::cameraPriority($before);

        foreach (self::cameraPairs($singles, $priority) as $changes) {
            if ($tried >= $budget || self::cleanCameraOption($options[0] ?? null)) {
                break;
            }

            $found = $try($changes);

            if ($found !== null) {
                $pairs++;
                $options[] = $found;
                usort($options, $byRank);
            }
        }

        return ['tried' => $tried, 'reused' => $reused, 'pairs' => $pairs, 'priority' => $priority, 'options' => $options];
    }

    /**
     * @param  list<array{changes: array<string, float>}>  $singles  the single changes planned, ranked best first
     * @param  list<string>  $priority  the fields whose crossed pairs come first (cameraPriority())
     * @return list<array<string, float>> the pairs of two fields to try after the singles: first the best value of each field with the best of each other field, in the order the fields first rank (the pairs of the released search); then the pairs crossing the two best distinct values of each field not met yet, the fields of $priority first, each pair once, in a stable order (at most 24 pairs for four fields)
     */
    private static function cameraPairs(array $singles, array $priority): array
    {
        $top = [];

        foreach ($singles as $single) {
            $field = (string) array_key_first($single['changes']);
            $value = (float) $single['changes'][$field];

            if (count($top[$field] ?? []) < 2 && ! in_array($value, $top[$field] ?? [], true)) {
                $top[$field][] = $value;
            }
        }

        $fields = array_keys($top);
        $pairs = [];
        $add = static function (string $first, float $a, string $second, float $b) use (&$pairs): void {
            $pair = [$first => $a, $second => $b];
            $key = $pair;
            ksort($key);
            $pairs[json_encode($key, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)] ??= $pair;
        };

        foreach ($fields as $i => $first) {
            foreach (array_slice($fields, $i + 1) as $second) {
                $add($first, $top[$first][0], $second, $top[$second][0]);
            }
        }

        $ordered = [...array_values(array_intersect($priority, $fields)), ...array_values(array_diff($fields, $priority))];

        foreach ($ordered as $i => $first) {
            foreach (array_slice($ordered, $i + 1) as $second) {
                foreach ($top[$first] as $a) {
                    foreach ($top[$second] as $b) {
                        $add($first, $a, $second, $b);
                    }
                }
            }
        }

        return array_values($pairs);
    }

    /**
     * @param  list<array<string, mixed>>  $before  the mandatory errors of the approved camera
     * @return list<string> the fields whose crossed pairs are tried first: azimuth and the vertical number when something hides a subject (camera.obstructed), distance and lens when a subject leaves the frame or reads too small; both when both
     */
    private static function cameraPriority(array $before): array
    {
        $codes = array_column($before, 'code');
        $hidden = in_array('camera.obstructed', $codes, true);
        $outside = array_intersect($codes, ['camera.subject_unreadable', 'camera.detail_unreadable', 'camera.framing_mismatch', 'camera.zone_exit']) !== [];

        return [...($hidden ? ['azimuth_deg', 'vertical_value'] : []), ...($outside ? ['distance_m', 'lens_mm'] : [])];
    }

    /**
     * @param  array<string, mixed>  $camera  the opening camera of the shot
     * @param  array<string, float>  $changes  the numbers changed
     * @return string the identity of the numbers a plan is made with: each number of the opening camera after the changes as the cell the revision patch stores
     */
    private static function cameraNumbersKey(array $camera, array $changes): string
    {
        $numbers = array_replace(array_intersect_key($camera, array_flip(['lens_mm', 'distance_m', 'azimuth_deg', 'vertical_value'])), $changes);
        ksort($numbers);

        return ($camera['vertical_mode'] ?? '').'|'.implode('|', array_map(static fn (string $field, mixed $value): string => $field.'='.(is_numeric($value) ? self::cameraCell((float) $value) : ''), array_keys($numbers), array_values($numbers)));
    }

    /** @return list<array{0: string, 1: float}> interleave fields so a small budget also tries height, distance and lens */
    private static function cameraSearchSteps(array $camera): array
    {
        $fields = [];

        foreach (self::cameraSteps($camera) as $step) {
            $fields[$step[0]][] = $step;
        }

        $steps = [];

        while ($fields !== []) {
            foreach ($fields as $field => &$values) {
                $steps[] = array_shift($values);

                if ($values === []) {
                    unset($fields[$field]);
                }
            }
            unset($values);
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $camera  the opening camera of the shot
     * @return list<array{0: string, 1: float}> the single changes CAMERA_STEPS gives the numbers the camera has, nearest first by field in the order of CAMERA_STEPS, each inside MotoShotsFilmCheck::CAMERA_RANGES and different from the approved value
     */
    private static function cameraSteps(array $camera): array
    {
        $ranges = MotoShotsFilmCheck::CAMERA_RANGES;
        $steps = [];
        $vertical = ($camera['vertical_mode'] ?? null) === 'height' ? 'height' : 'elevation';

        foreach (self::CAMERA_STEPS as $name => $values) {
            $field = in_array($name, ['elevation', 'height'], true) ? 'vertical_value' : $name;

            if (! is_numeric($camera[$field] ?? null) || ($field === 'vertical_value' && $name !== $vertical)) {
                continue;
            }

            $now = (float) $camera[$field];
            [$min, $max] = $ranges[$name === 'elevation' ? 'elevation_deg' : ($name === 'height' ? 'height_m' : $name)];

            foreach ($values as $step) {
                $value = match ($name) {
                    'azimuth_deg' => fmod(fmod($now + $step, 360.0) + 360.0, 360.0),
                    'distance_m' => $now * $step,
                    'lens_mm' => $step,
                    default => $now + $step,
                };

                $value = (float) self::cameraCell($value);

                if ($value >= $min && $value <= $max && abs($value - $now) > 1e-9 && ! in_array([$field, $value], $steps, true)) {
                    $steps[] = [$field, $value];
                }
            }
        }

        return $steps;
    }

    /** @return string a number as a cell of the compact shot plan (MotoShotsCameraCodec): at most three decimals, no trailing zeros */
    private static function cameraCell(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /**
     * @param  string  $shotId  the shot
     * @param  array<string, mixed>  $read  Video3DSourceService::forExecution() of the shot
     * @param  array<string, mixed>  $before  the row of the shot before it in the approved timeline (id, used_start_ms, used_duration_ms)
     * @param  array<string, mixed>  $document  plan_json of the plan of the shot before it
     * @param  array<string, mixed>  $execution  execution_json of that plan
     * @return ?array<string, mixed> continuityIn() of the shot from that plan of the shot before it; null when the sources neither link an action into the shot, nor open it continuous, nor open it in the same set on the vehicle still moving on from it (Moto3DFilmShotSource::opensMoving(): a cut between two sets carries no layout, and a plan before that leaves the vehicle at rest, speed 0 at the end of its used range, is no ride the shot moves on from), nor open it in place in the same set after it (Moto3DFilmShotSource::opensInPlace() on the row of that shot in the timeline index: the staging of the scene stands and only the camera changes)
     */
    public static function continuityFrom(string $shotId, array $read, array $before, array $document, array $execution): ?array
    {
        $links = [];

        foreach ((array) ($execution['bindings'] ?? []) as $binding) {
            if (is_array($binding) && ($binding['continues']['shot_id'] ?? null) === $shotId) {
                $links[] = ['binding_id' => (string) ($binding['binding_id'] ?? ''), 'continues' => (array) $binding['continues']]
                    + (($binding['behavior_id'] ?? null) === 'ride_through' && is_numeric($binding['parameters']['speed_mps'] ?? null) ? ['parameters' => ['speed_mps' => (float) $binding['parameters']['speed_mps']]] : []);
            }
        }

        $shot = (array) ($read['execution_inputs']['shot'] ?? $read['shot'] ?? []);
        $continuous = Moto3DFilmShotSource::opensContinuous($shot, (string) $before['id']);
        $set = (array) ($document['sources'] ?? []);
        $fingerprint = $read['environment_fingerprint'] ?? $read['sources']['environment_fingerprint'] ?? null;
        $sameSet = is_string($set['location_id'] ?? null) && $set['location_id'] === ($read['location_id'] ?? null)
            && (! is_string($set['environment_fingerprint'] ?? null) || ! is_string($fingerprint) || $set['environment_fingerprint'] === $fingerprint);
        $duration = (int) ($document['output']['duration_ms'] ?? 0);
        $usedEnd = (int) ($before['used_start_ms'] ?? 0) + (int) ($before['used_duration_ms'] ?? $duration);
        $state = self::continuityState($document, $usedEnd, $sameSet, $execution);
        $stopped = is_numeric($state['vehicle']['speed_mps'] ?? null) && (float) $state['vehicle']['speed_mps'] <= 0.0;
        $moving = $sameSet && ! $stopped && Moto3DFilmShotSource::opensMoving($shot, (string) $before['id']);
        $index = array_column(array_values(array_filter((array) ($read['execution_inputs']['timeline_index'] ?? []), static fn (mixed $row): bool => is_array($row) && is_string($row['id'] ?? null))), null, 'id');
        $inPlace = $sameSet && Moto3DFilmShotSource::opensInPlace($shot, $index[(string) $before['id']] ?? null);

        if ($links === [] && ! $continuous && ! $moving && ! $inPlace) {
            return null;
        }

        return ['shot_id' => (string) $before['id'], 'links' => $links, 'continuous' => $continuous, 'moving' => $moving, 'in_place' => $inPlace] + $state;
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
     * have them then (linear, step or smooth as each track says; the start before its first key, the last after its last) —
     * one seated on the vehicle from the start with no track or mount of their own where the vehicle carries them then
     * (Moto3DShotPlanner::finalState() at the end) — seated or standing as their mount and dismount actions ended by then left them, crouched while a crouching action holds
     * then; each part on the parent its attachments gave it by then, with its start position while it is still on its start
     * parent; and the vehicle where its tracks have it then, else its placement, with the distance it has rolled by then
     * for a plan of the film contract, whose vehicle carries it (rolledAt(): what turns its wheels, so a shot that goes on
     * with the same ride starts them there), and its speed then (speedAt(): a shot the vehicle rides on into opens at
     * it). When the next shot stands in another set,
     * positions and headings are given in the frame of the vehicle of this plan at that time (the frame both declare,
     * timeline-sequence.js transformBetween()), and the place of the vehicle is not carried. In the same set, a person
     * a seated support of its execution holds then carries it as support (seatAt()): ShotPlan poses have no chair seat,
     * the execution is where sitting on one is kept. What the people wear and hold and the marks kept then go with it
     * (carriedAt()). In the same set, the props that stand where the shot opened them, in the world or in or on a set
     * object, go with it at the place and heading it gave them (placedAt()); in another set none does.
     *
     * @param  array<string, mixed>  $document  plan_json of the shot before
     * @param  int  $atMs  used_start_ms + used_duration_ms of its row in the approved timeline
     * @param  bool  $sameSet  whether both shots stand in the same set: the same location id and, when both name one, the same environment fingerprint
     * @param  ?array<string, mixed>  $execution  execution_json of the shot before, null for none
     * @return array{at_ms: int, frame: array{kind: 'identity'|'vehicle', basis: string}, characters: list<array<string, mixed>>, parts: list<array<string, mixed>>, vehicle: array{position: mixed, heading_deg: mixed, distance_m?: ?float, speed_mps?: ?float}, carried: array{worn: list<array<string, mixed>>, held: list<array<string, mixed>>, surfaces: list<array<string, mixed>>}, placed: list<array<string, mixed>>}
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
        ] + (in_array($document['schema_version'] ?? null, Moto3DShotDraft::FILM_VERSIONS, true) ? ['distance_m' => self::rolledAt($document, $tracks, $t), 'speed_mps' => self::speedAt($document, $tracks, $t)] : []);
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

                $carried = ($person['pose'] ?? null) === 'sit_vehicle' && ! isset($tracks["character:{$person['id']}|position"]) && ! isset($tracks["character:{$person['id']}|heading_deg"])
                    && (isset($tracks['vehicle|position']) || isset($tracks['vehicle|heading_deg']))
                    && array_filter($own, static fn (array $action): bool => in_array($action['kind'] ?? null, ['mount', 'dismount'], true)) === [];
                $ride = $carried ? Moto3DCoordinates::carried((array) $person['position'], ['position' => (array) ($document['vehicle']['position'] ?? [0, 0, 0]), 'heading_deg' => (float) ($document['vehicle']['heading_deg'] ?? 0)], ['position' => (array) $vehicle['position'], 'heading_deg' => (float) $vehicle['heading_deg']]) : null;
                $characters[] = [
                    'id' => $person['id'],
                    'position' => $ride === null ? (self::trackAt($tracks["character:{$person['id']}|position"] ?? null, $t) ?? $person['position']) : array_map(static fn (float $value): float => round($value, 6) + 0.0, $ride['position']),
                    'heading_deg' => $ride === null ? (self::trackAt($tracks["character:{$person['id']}|heading_deg"] ?? null, $t) ?? $person['heading_deg']) : round(Moto3DCoordinates::normalizeDeg((float) $person['heading_deg'] + $ride['turn_deg']), 4),
                    'pose' => match (true) {
                        $seated => 'sit_vehicle',
                        $held === 'crouch', $held === null && ($person['pose'] ?? null) === 'crouch' => 'crouch',
                        default => 'stand',
                    },
                ];
            }
        }

        $location = is_string($document['sources']['location_id'] ?? null) ? $document['sources']['location_id'] : '—';
        $carried = self::carriedAt($document, $execution, $t);

        foreach ($sameSet ? $characters : [] as $i => $person) {
            $seat = self::seatAt($execution, (string) ($person['id'] ?? ''), $t);

            if ($seat !== null) {
                $characters[$i]['support'] = $seat;
            }
        }

        if ($sameSet) {
            return ['at_ms' => $t, 'frame' => ['kind' => 'identity', 'basis' => "cùng bối cảnh {$location}: vị trí trong hệ toạ độ thế giới"], 'characters' => $characters, 'parts' => $parts, 'vehicle' => $vehicle, 'carried' => $carried, 'placed' => self::placedAt($document, $execution, $t)];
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

        return ['at_ms' => $t, 'frame' => ['kind' => 'vehicle', 'basis' => "shot trước ở bối cảnh {$location}, khác bối cảnh của shot này: vị trí và hướng theo hệ toạ độ của xe shot trước đặt lúc {$t} ms"], 'characters' => $characters, 'parts' => $parts, 'vehicle' => ['position' => null, 'heading_deg' => null], 'carried' => $carried, 'placed' => []];
    }

    /**
     * The props of a stored plan that stand at a time of it where its execution opened them: a resource in the world or
     * in or on a set object with a place (position, rotation_deg) that no attachment of the plan has moved by then and
     * no track of the plan moves; each with that parent, place and heading and the pointer of its resource.
     *
     * @param  array<string, mixed>  $document  plan_json of the shot before
     * @param  ?array<string, mixed>  $execution  execution_json of that plan, null for none
     * @return list<array{item: string, parent: string, position: list<float>, rotation_deg: list<float>, from: array<string, mixed>}>
     */
    public static function placedAt(array $document, ?array $execution, int $t): array
    {
        $shotId = (string) ($document['shot_id'] ?? '');
        $moved = [];

        foreach ((array) ($document['attachments'] ?? []) as $row) {
            if (is_array($row) && is_string($row['child'] ?? null) && (int) ($row['t_ms'] ?? 0) <= $t) {
                $moved[$row['child']] = true;
            }
        }

        foreach ((array) ($document['tracks'] ?? []) as $track) {
            if (is_array($track) && is_string($track['target'] ?? null)) {
                $moved[$track['target']] = true;
            }
        }

        $placed = [];

        foreach ((array) ($execution['resources'] ?? []) as $k => $resource) {
            $parent = is_array($resource) ? (string) ($resource['parent_at_start'] ?? '') : '';

            if (! is_string($resource['id'] ?? null) || isset($moved[$resource['id']]) || ($parent !== 'world' && ! str_starts_with($parent, 'object:'))
                || ! Moto3DStructure::vec3($resource['position'] ?? null) || ! Moto3DStructure::vec3($resource['rotation_deg'] ?? null)) {
                continue;
            }

            $placed[] = ['item' => $resource['id'], 'parent' => $parent, 'position' => array_map('floatval', array_values($resource['position'])), 'rotation_deg' => array_map('floatval', array_values($resource['rotation_deg'])), 'from' => [
                'source' => 'shot_before', 'shot_id' => $shotId, 'binding_id' => null, 'item_id' => $resource['id'], 'at_ms' => 0, 'pointer' => "shot:{$shotId}/execution/resources/{$k}",
            ]];
        }

        return $placed;
    }

    /**
     * What the people of a stored plan wear and hold and what marks its targets keep at a time of it, as continuity_in
     * carries them to the shot after it (initial_state.carried of plan 1.3.0): on each wear slot the gear the plan opens
     * with, until the last wear constraint of its execution started by then puts on another item or takes it off; in each
     * hand the prop of its execution that is there then (its parent_at_start, changed by the attachments of the plan by
     * then) and not worn; the marks the plan opens with and every surface event of its execution finished by then (a
     * screen model aside: what a screen shows is not a mark), in the frame of its target, with the normal of the
     * interaction point of that frame nearest the start of its path. A row the plan opened with and that nothing changed
     * keeps where it came from; a row the plan made names its shot, binding, item, time and the path of its evidence.
     *
     * @param  array<string, mixed>  $document  plan_json of the shot before
     * @param  ?array<string, mixed>  $execution  execution_json of that plan, null for none
     * @return array{worn: list<array<string, mixed>>, held: list<array<string, mixed>>, surfaces: list<array<string, mixed>>}
     */
    public static function carriedAt(array $document, ?array $execution, int $t): array
    {
        $shotId = (string) ($document['shot_id'] ?? '');
        $opened = (array) ($document['initial_state']['carried'] ?? []);
        $slots = [];

        foreach ((array) ($opened['worn'] ?? []) as $row) {
            if (is_array($row) && is_string($row['character'] ?? null) && is_string($row['slot'] ?? null)) {
                $slots[$row['character'].'.'.$row['slot']] = $row;
            }
        }

        $wear = [];

        foreach ((array) ($execution['constraints'] ?? []) as $k => $row) {
            if (is_array($row) && ($row['kind'] ?? null) === 'wear' && is_string($row['params']['slot'] ?? null) && (int) ($row['start_ms'] ?? 0) <= $t && preg_match('/^(CH[0-9]{2})\./', (string) ($row['subject'] ?? ''), $match) === 1) {
                $wear[] = ['order' => $k, 'character' => $match[1], 'row' => $row];
            }
        }

        usort($wear, static fn (array $a, array $b): int => [(int) $a['row']['start_ms'], $a['order']] <=> [(int) $b['row']['start_ms'], $b['order']]);

        foreach ($wear as $entry) {
            $row = $entry['row'];
            $key = $entry['character'].'.'.$row['params']['slot'];
            $item = is_string($row['params']['item'] ?? null) ? $row['params']['item'] : null;

            if ($item === null) {
                unset($slots[$key]);

                continue;
            }

            $slots[$key] = ['character' => $entry['character'], 'slot' => (string) $row['params']['slot'], 'item' => $item, 'from' => [
                'source' => 'shot_before', 'shot_id' => $shotId, 'binding_id' => is_string($row['binding_id'] ?? null) ? $row['binding_id'] : null,
                'item_id' => is_string($row['id'] ?? null) ? $row['id'] : null, 'at_ms' => (int) $row['start_ms'], 'pointer' => "shot:{$shotId}/execution/constraints/{$entry['order']}",
            ]];
        }

        $worn = array_values($slots);
        $wornItems = array_column($worn, 'item');
        $openedHeld = [];

        foreach ((array) ($opened['held'] ?? []) as $row) {
            if (is_array($row) && is_string($row['item'] ?? null)) {
                $openedHeld[$row['item']] = $row;
            }
        }

        $parents = [];

        foreach ((array) ($execution['resources'] ?? []) as $k => $resource) {
            if (is_array($resource) && is_string($resource['id'] ?? null)) {
                $parents[$resource['id']] = ['parent' => (string) ($resource['parent_at_start'] ?? 'world'), 'at_ms' => 0, 'pointer' => "shot:{$shotId}/execution/resources/{$k}/parent_at_start", 'changed' => false];
            }
        }

        foreach ((array) ($document['attachments'] ?? []) as $k => $row) {
            if (is_array($row) && is_string($row['child'] ?? null) && isset($parents[$row['child']]) && (int) ($row['t_ms'] ?? 0) <= $t) {
                $parents[$row['child']] = ['parent' => (string) $row['parent'], 'at_ms' => (int) $row['t_ms'], 'pointer' => "shot:{$shotId}/attachments/{$k}", 'changed' => true];
            }
        }

        $held = [];

        foreach ($parents as $item => $now) {
            if (in_array($item, $wornItems, true) || preg_match('/^hand:(CH[0-9]{2})\.(l|r)$/', $now['parent'], $match) !== 1) {
                continue;
            }

            $kept = $openedHeld[$item] ?? null;
            $held[] = ['character' => $match[1], 'hand' => $match[2], 'item' => $item, 'from' => ! $now['changed'] && is_array($kept) && $kept['character'] === $match[1] && $kept['hand'] === $match[2] ? $kept['from'] : [
                'source' => 'shot_before', 'shot_id' => $shotId, 'binding_id' => null, 'item_id' => $item, 'at_ms' => $now['at_ms'], 'pointer' => $now['pointer'],
            ]];
        }

        $surfaces = array_values(array_filter((array) ($opened['surfaces'] ?? []), 'is_array'));

        foreach ((array) ($execution['surface_events'] ?? []) as $k => $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ($row['kind'] ?? null) === 'screen_model' || ! self::surfaceFinished($row, $t)) {
                continue;
            }

            $path = array_values(array_filter((array) ($row['path'] ?? []), 'is_array'));
            $surfaces[] = [
                'id' => $row['id'], 'target' => (string) $row['target'], 'kind' => (string) $row['kind'], 'path' => $path, 'width_m' => (float) $row['width_m'],
                'depth_m' => isset($row['depth_m']) ? (float) $row['depth_m'] : null, 'color' => (string) $row['color'], 'params' => (array) ($row['params'] ?? []),
                'normal' => self::markNormal($execution, (string) $row['target'], $path),
                'from' => ['source' => 'shot_before', 'shot_id' => $shotId, 'binding_id' => is_string($row['binding_id'] ?? null) ? $row['binding_id'] : null, 'item_id' => $row['id'], 'at_ms' => (int) $row['end_ms'], 'pointer' => "shot:{$shotId}/execution/surface_events/{$k}"],
            ];
        }

        return ['worn' => $worn, 'held' => $held, 'surfaces' => $surfaces];
    }

    /** @return bool whether a surface event is whole at a time: its reveal has run to its end (surface-marks.js revealProgress()) */
    private static function surfaceFinished(array $row, int $t): bool
    {
        $start = (int) ($row['start_ms'] ?? 0);
        $end = (int) ($row['end_ms'] ?? $start);

        return $end > $start ? $t >= $end : $t >= $start;
    }

    /** @var float how far apart, in metres, two faces lie before a path counts as nearer to one of them (execution-runtime.js FACE_STEP_M) */
    private const FACE_STEP_M = 0.005;

    /**
     * @param  ?array<string, mixed>  $execution  execution_json
     * @param  list<list<float>>  $path  the path of a mark, in the frame of its target
     * @return ?list<float> the normal of the face of the target the path lies on: of the interaction points in its frame and the catalogue points of its prop that have one, the one the path leaves least, then the nearest to its start (execution-runtime.js markNormal()); null when none has
     */
    private static function markNormal(?array $execution, string $target, array $path): ?array
    {
        $points = array_filter((array) ($execution['interaction_points'] ?? []), static fn (mixed $point): bool => is_array($point) && ($point['frame'] ?? null) === $target);

        foreach ((array) ($execution['resources'] ?? []) as $resource) {
            if (is_array($resource) && ($resource['id'] ?? null) === $target) {
                $scale = (float) ($resource['scale'] ?? 1.0);

                foreach ((array) (Moto3DPropCatalog::prop((string) ($resource['prop_id'] ?? ''))['points'] ?? []) as $point) {
                    $points[] = Moto3DStructure::vec3($point['position'] ?? null) ? ['position' => array_map(static fn (mixed $value): float => (float) $value * $scale, $point['position'])] + $point : $point;
                }
            }
        }

        $path = array_values(array_filter($path, static fn (mixed $at): bool => Moto3DStructure::vec3($at))) ?: [[0.0, 0.0, 0.0]];
        $ranked = [];

        foreach ($points as $point) {
            if (! Moto3DStructure::vec3($point['position'] ?? null) || ! Moto3DStructure::vec3($point['normal'] ?? null)) {
                continue;
            }

            $at = array_map('floatval', array_values($point['position']));
            $normal = array_map('floatval', array_values($point['normal']));
            $length = sqrt($normal[0] ** 2 + $normal[1] ** 2 + $normal[2] ** 2) ?: 1.0;
            $off = max(array_map(static fn (array $on): float => abs(($on[0] - $at[0]) * $normal[0] + ($on[1] - $at[1]) * $normal[1] + ($on[2] - $at[2]) * $normal[2]) / $length, $path));
            $ranked[] = ['off' => (int) round($off / self::FACE_STEP_M), 'away' => sqrt(($at[0] - $path[0][0]) ** 2 + ($at[1] - $path[0][1]) ** 2 + ($at[2] - $path[0][2]) ** 2), 'normal' => $normal];
        }

        usort($ranked, static fn (array $a, array $b): int => [$a['off'], $a['away']] <=> [$b['off'], $b['away']]);

        return $ranked[0]['normal'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @param  array<string, array<string, mixed>>  $tracks  its tracks by target|property
     * @return ?float the distance the vehicle has rolled at a time of the plan, as the runtime turns its wheels (timeline-evaluator.js odometer()): vehicle.distance_m at 0 ms, plus the steps of its position track every ODOMETRY_STEP_MS along the heading it has at the start of each step; null when it moves by the speed keys of vehicle_motion, which this does not read
     */
    private static function rolledAt(array $document, array $tracks, int $t): ?float
    {
        $rolled = Moto3DCoordinates::finite($document['vehicle']['distance_m'] ?? null) ? (float) $document['vehicle']['distance_m'] : 0.0;
        $track = $tracks['vehicle|position'] ?? null;

        if ($track === null) {
            foreach ((array) ($document['vehicle_motion']['speed_keys'] ?? []) as $key) {
                if (is_array($key) && abs((float) ($key['mps'] ?? 0)) > 0) {
                    return null;
                }
            }

            return round($rolled, 6);
        }

        $heading = static fn (int $at): float => (float) (self::trackAt($tracks['vehicle|heading_deg'] ?? null, $at) ?? ($document['vehicle']['heading_deg'] ?? 0));
        $position = static fn (int $at): array => array_map('floatval', array_values((array) self::trackAt($track, $at)) + [0, 0, 0]);
        $previous = $position(0);

        for ($from = 0; $from < $t; $from = $to) {
            $to = min($t, $from + self::ODOMETRY_STEP_MS);
            $current = $position($to);
            $forward = Moto3DCoordinates::rotateByHeading([0.0, 0.0, 1.0], $heading($from));
            $rolled += ($current[0] - $previous[0]) * $forward[0] + ($current[1] - $previous[1]) * $forward[1] + ($current[2] - $previous[2]) * $forward[2];
            $previous = $current;
        }

        return round($rolled, 6);
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @param  array<string, array<string, mixed>>  $tracks  its tracks by target|property
     * @return ?float the speed of the vehicle at a time of the plan, in m/s, as continuity.speed_mps of the tolerances measures it: the finite difference of its position track over the ODOMETRY_STEP_MS after that time while the plan lasts that long (a shot opening there), else over the one before it (a shot ending there); 0 with no position track; null when it moves by the speed keys of vehicle_motion, which this does not read
     */
    private static function speedAt(array $document, array $tracks, int $t): ?float
    {
        $track = $tracks['vehicle|position'] ?? null;

        if ($track === null) {
            foreach ((array) ($document['vehicle_motion']['speed_keys'] ?? []) as $key) {
                if (is_array($key) && abs((float) ($key['mps'] ?? 0)) > 0) {
                    return null;
                }
            }

            return 0.0;
        }

        $duration = (int) ($document['output']['duration_ms'] ?? 0);
        [$from, $to] = $t + self::ODOMETRY_STEP_MS <= $duration ? [$t, $t + self::ODOMETRY_STEP_MS] : [max(0, $t - self::ODOMETRY_STEP_MS), $t];

        if ($to <= $from) {
            return 0.0;
        }

        $p = array_map('floatval', array_values((array) self::trackAt($track, $from)) + [0, 0, 0]);
        $q = array_map('floatval', array_values((array) self::trackAt($track, $to)) + [0, 0, 0]);

        return round(sqrt(($q[0] - $p[0]) ** 2 + ($q[1] - $p[1]) ** 2 + ($q[2] - $p[2]) ** 2) * 1000 / ($to - $from), 4);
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
     * @return list<array<string, mixed>> the errors of the block class content (Moto3DRenderPolicy::contentSplit()) the plan was stored with: a mandatory requirement of what its frames must show that the plan does not meet. A plan with any is a diagnostic: its file is rendered and kept with its report, labelled Moto3DRenderPolicy::CONTENT_LABEL, never a pass and never reused for a film; empty for any other plan
     */
    public static function contentOf(Video3DShotPlan $plan): array
    {
        return array_values(array_filter((array) ($plan->validation_json['content']['problems'] ?? []), 'is_array'));
    }

    /**
     * @param  list<array<string, mixed>>  $problems  errors of the block class content, from the checks of one plan
     * @return list<array<string, mixed>> each problem once: one code, requirement, binding, path and message
     */
    private static function contentOnce(array $problems): array
    {
        $once = [];

        foreach ($problems as $problem) {
            $key = implode('|', [(string) ($problem['code'] ?? ''), (string) ($problem['requirement_id'] ?? ''), (string) ($problem['binding_id'] ?? ''), (string) ($problem['path'] ?? ''), (string) ($problem['message'] ?? '')]);
            $once[$key] ??= $problem;
        }

        return array_values($once);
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
     * bindings it does not perform are kept as not performed and never pass; the errors of the block class content (the gate's
     * content, those $record content gives from the final runtime check and those of the stored gate) are kept under
     * validation_json.content with Moto3DRenderPolicy::CONTENT_LABEL and never pass: the plan is a diagnostic; every other
     * problem refuses it as for any plan.
     *
     * @param  array<string, mixed>  $plan  the plan as answered or planned
     * @param  array<string, mixed>  $execution  the execution as answered or planned
     * @param  array{applied: array{steps: list<array<string, mixed>>, camera: array<string, mixed>, segments: list<mixed>}, fixed: ?array<string, mixed>, plan_context: array<string, mixed>, previous: ?array<string, mixed>}  $on  what the pair is compiled and checked on: appliedOn(), what the execution draft fixed, what the check of a plan holds it to, and the execution the plan was compiled from before (the base of a fix, the planned execution of a planned pair; null for none)
     * @param  array{shot_id: string, fingerprint: string, stale: bool, stage_id: ?string, based_on_id: ?string, feedback: ?string, created_by: ?string, check: array<string, mixed>, gaps: list<mixed>, build: ?array<string, mixed>, unperformed: list<string>, pins?: ?array<string, mixed>}  $record  what the revision records: the sources it was planned on and whether they changed since, its run (null for a plan of code), its base, the check of the plan as given, the gaps of the sources, validation_json.build of a plan of code, the bindings it leaves not performed and, for a plan of code, the pins it is made from (Moto3DShotPlanner::planningInputs(), whose hash is its planning key), kept in sources_json beside the ids, tokens and hashes of its sources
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
                ], Video3DTaskSupport::libraryPins($execution));
                $execution = Video3DTaskSupport::storedExecution($execution);
                $executionHash = Video3DTaskSupport::executionHash($execution);
                [$problems, $notPerformed] = self::splitUnperformed(Video3DTaskSupport::executionProblems($execution, ['plan_id' => $id, 'plan_sha256' => $hash, 'model_id' => (string) $model->id, 'model_sha256' => (string) $model->model_sha256, 'source_fingerprint' => $fingerprint, 'execution_sha256' => substr($executionHash, 7)], $document, $manifest, $applied), $unperformed);
                [$problems, $storedContent] = Moto3DRenderPolicy::contentSplit($problems);

                if ($problems !== []) {
                    throw new RuntimeException('Kế hoạch thực thi sau khi ghim kế hoạch và mô hình không qua kiểm — '.Video3DTaskSupport::problemText($problems).$kept);
                }

                $content = self::contentOnce([...(array) ($record['content'] ?? []), ...$gate['content'], ...$storedContent]);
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
                ] + ($record['build'] === null ? [] : ['build' => $record['build'] + ($unperformed === [] ? [] : ['not_performed' => $notPerformed])])
                    + ($content === [] ? [] : ['content' => ['ok' => false, 'label' => Moto3DRenderPolicy::CONTENT_LABEL, 'problems' => $content]]);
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
                    'sources_json' => (array) ($document['sources'] ?? []) + (is_array($record['pins'] ?? null) ? ['pins' => $record['pins']] : []),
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
            $key = is_array($current['execution_inputs'] ?? null) ? $this->planningKeyNow($projectId, $shotId, $current) : null;

            foreach ($candidates as $plan) {
                $reason = self::unusable($plan, (string) $current['source_fingerprint'], $key);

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
                && ($key === null || ($plan->validation_json['build']['planning_key'] ?? null) === $key)
                && hash_equals((string) $current['source_fingerprint'], (string) $plan->source_fingerprint)
                && ($plan->validation_json['check']['ok'] ?? false) === true
                && self::contentOf($plan) === []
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
     * The planning key the code planner gives a shot now (Moto3DShotPlanner::planningKey()): its sources, the 3D model in use,
     * the state the shot before it leaves as continuityIn() reads it now, the render policy pinned now and the released solver.
     *
     * @param  array<string, mixed>  $read  forExecution() of the shot, ready, with its execution inputs
     */
    private function planningKeyNow(string $projectId, string $shotId, array $read): string
    {
        return Moto3DShotPlanner::planningKey($read, (array) $read['model'], ['continuity_in' => $this->continuityIn($projectId, $shotId, $read), 'group' => $this->groupIn($projectId, $shotId, $read), 'policy' => Moto3DRenderPolicy::pin()], Moto3DShotLayoutSolver::VERSION);
    }

    /**
     * @param  string  $fingerprint  the fingerprint of the sources of the shot now
     * @param  ?string  $key  the planning key the code planner gives the shot now (planningKeyNow()), null when it cannot plan it
     * @return ?string why a plan cannot be reused for a whole-film render, in Vietnamese: it has no execution, its sources changed, the code planner made it under another planning key than the one of now (another version of the planner, its solver, rules, catalogues or checks, or another state of the shot before it), it did not pass its check, it was stored with errors of the block class content (contentOf(): a diagnostic, never reused), or the gate run again now finds a problem (problems()); null when it can
     */
    private static function unusable(Video3DShotPlan $plan, string $fingerprint, ?string $key = null): ?string
    {
        $subject = 'Kế hoạch 3D bản '.$plan->revision;
        $build = (array) ($plan->validation_json['build'] ?? []);

        return match (true) {
            $plan->execution_json === null => $subject.' chưa có kế hoạch thực thi (lập trước khi có execution).',
            self::isLayoutOnly($plan) => $subject.' chỉ có camera và bố cục — chưa diễn: '.implode(', ', self::unperformedOf($plan)).'; không dùng làm shot diễn đủ.',
            ! hash_equals($fingerprint, (string) $plan->source_fingerprint) => 'Nguồn của '.mb_strtolower($subject).' đã đổi sau khi lập.',
            $key !== null && ($build['method'] ?? null) === self::MODE_CODE && ($build['planning_key'] ?? null) !== $key => $subject.' lập bằng code theo khoá lập '.Str::limit((string) ($build['planning_key'] ?? '—'), 19, '…').' ('.($build['planner'] ?? '—').') khác khoá hiện hành '.Str::limit($key, 19, '…').' ('.Moto3DShotPlanner::VERSION.'): phiên bản code, ghim thư viện hoặc trạng thái shot trước đã đổi — lập lại bằng code, không dùng lại bản cũ.',
            ($plan->validation_json['check']['ok'] ?? false) !== true => $subject.' chưa đạt kiểm cấu trúc.',
            ($content = self::contentOf($plan)) !== [] => $subject.' '.mb_strtolower(Moto3DRenderPolicy::CONTENT_LABEL).' ('.count($content).' yêu cầu bắt buộc: '.Video3DTaskSupport::problemText($content, 3).') — chỉ là bản chẩn đoán, không tính bản đạt, không dùng lại; lập lại bằng code.',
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
     * @return array{ok: bool, version: string, fixed_errors: list<string>, compile: array{version: string, ok: bool, problems: list<array<string, mixed>>}, compiled_plan: array{ok: bool, errors: list<string>}, layers: array<string, array{ok: bool, problems: list<array<string, mixed>>}>, problems: list<array<string, mixed>>, errors: list<string>, compiled: array{plan: array<string, mixed>, execution: array<string, mixed>}, content: list<array<string, mixed>>, not_performed?: list<array<string, mixed>>} content: the errors of the block class content (Moto3DRenderPolicy::contentSplit()), set apart: they neither pass nor refuse the pair, they make its file a diagnostic of a shot that has not passed its content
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
        [$compileProblems, $content] = Moto3DRenderPolicy::contentSplit($compileProblems);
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

        $layerContent = [];

        foreach ($layers['layers'] as $name => $layer) {
            [$kept, $found] = Moto3DRenderPolicy::contentSplit($layer['problems']);

            if ($found !== []) {
                $layers['layers'][$name] = ['ok' => array_filter($kept, $isError) === [], 'problems' => $kept];
                $layerContent = [...$layerContent, ...$found];
            }
        }

        if ($layerContent !== []) {
            $content = [...$content, ...$layerContent];
            $layers['problems'] = array_merge(...array_values(array_column($layers['layers'], 'problems')));
            $layers['ok'] = array_filter(array_column($layers['layers'], 'ok'), static fn (bool $ok): bool => ! $ok) === [];
        }

        $lines =static fn (array $problems): array => array_values(array_map(static fn (array $problem): string => '['.($problem['code'] ?? '—').'] '.((string) ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ').($problem['message'] ?? ''), array_filter($problems, $isError)));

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
            'content' => $content,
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

        return [...$problems, ...self::withoutStoredContent($plan, self::performedProblems($plan, self::storedExecutionProblems($plan)))];
    }

    /**
     * @param  list<array<string, mixed>>  $problems  problems of the gate of the plan as it stands now
     * @return list<array<string, mixed>> them without the errors of the block class content the plan was stored with (contentOf(), one code, requirement, binding and path): those make it a diagnostic, never a problem that refuses its approval or its export; an error of that class it was not stored with is kept and refuses
     */
    public static function withoutStoredContent(Video3DShotPlan $plan, array $problems): array
    {
        $key = static fn (array $problem): string => implode('|', [(string) ($problem['code'] ?? ''), (string) ($problem['requirement_id'] ?? ''), (string) ($problem['binding_id'] ?? ''), (string) ($problem['path'] ?? '')]);
        $stored = array_flip(array_map($key, self::contentOf($plan)));

        return array_values(array_filter($problems, static fn (array $problem): bool => ! (($problem['severity'] ?? 'error') === 'error' && Moto3DRenderPolicy::mandatory($problem) && isset($stored[$key($problem)]))));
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
     * @return array<string, mixed> a plan as the screen shows it: id, shot_id, revision, model_id, status, stale, selected, lock_version, plan_sha256, execution_sha256 (null for a plan without an execution), source_fingerprint, based_on_id, feedback, stage_id, validation, approved_by, approved_at, created_at, method (code: made by the code planner, ai: by a paid run made before that run was removed), layout_only and unperformed (a plan of camera and layout only and the bindings it does not perform), content (contentOf(): the mandatory requirements it does not meet, a diagnostic), warnings (referenceWarnings()), and, when the document is asked, plan and execution (null when the plan has none) with problems: what the gate finds now in them and in the 3D model they were planned on (problems()), empty when it passes, and not_performed: the checks of the bindings a plan of camera and layout only does not perform, never a pass. plan and execution are the documents as PHP arrays, for PHP and the Blade part to read; a JSON answer writes them out through Moto3DStructure::runtime(), never as they are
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
            'content' => self::contentOf($plan),
            'warnings' => self::referenceWarnings((array) $plan->validation_json),
        ] + ($document ? [
            'plan' => $plan->plan_json,
            'execution' => $plan->execution_json,
            'problems' => self::problems($plan),
            'not_performed' => self::isLayoutOnly($plan) ? self::splitUnperformed(self::storedExecutionProblems($plan), self::unperformedOf($plan))[1] : [],
        ] : []);
    }
}
