<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Moto\MotoContract;
use App\Video\Moto3D\Moto3DBehaviorCatalog;
use App\Video\Moto3D\Moto3DBehaviorCompiler;
use App\Video\Moto3D\Moto3DCameraCheck;
use App\Video\Moto3D\Moto3DExecutionCheck;
use App\Video\Moto3D\Moto3DModelCheck;
use App\Video\Moto3D\Moto3DPropCatalog;
use App\Video\Moto3D\Moto3DRenderPolicy;
use App\Video\Moto3D\Moto3DShotDraft;
use App\Video\Moto3D\Moto3DShotPlanCheck;
use App\Video\Moto3D\Moto3DStructure;
use App\Video\Moto3D\Moto3DTolerances;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * What the 3D module shares, calling no model: whether it is on and migrated, the workflow of a project, and the gate a stored
 * model, plan or execution passes before it is previewed, approved or exported (modelProblems(), planProblems(),
 * executionProblems()), read by the panels, by the documents a preview loads and by the export.
 */
final class Video3DTaskSupport
{
    /** @var string the switch of the 3D module (VIDEO_3D_ENABLED, on unless explicitly disabled) */
    public const FLAG = 'video.moto3d.enabled';

    /** @var list<string> the tables of the 3D module */
    public const TABLES = ['video_3d_models', 'video_3d_shot_plans'];

    /** @var string the column a plan keeps its execution in; a database without it plans as before and refuses a plan with an execution */
    public const EXECUTION_COLUMN = 'execution_json';

    /** @var ?bool whether the tables of the 3D module were found; once found they are not looked for again in the process */
    private static ?bool $tables = null;

    /** @var ?bool whether the execution columns were found; once found they are not looked for again in the process */
    private static ?bool $executionColumns = null;

    public function __construct(
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config(self::FLAG, false);
    }

    /** @return ?string why the 3D module cannot be used now: the switch is off or its tables are not migrated; null when it can */
    public static function offline(): ?string
    {
        if (! self::enabled()) {
            return 'Mô-đun tham chiếu chuyển động 3D đang tắt (VIDEO_3D_ENABLED) — không tạo gì, không gọi model.';
        }

        if (self::$tables !== true) {
            self::$tables = array_filter(self::TABLES, static fn (string $table): bool => ! Schema::hasTable($table)) === [];
        }

        return self::$tables ? null : 'Chưa có bảng dữ liệu 3D ('.implode(', ', self::TABLES).') — chạy php artisan migrate trước, không gọi model.';
    }

    /** @return ?string why a plan with an execution cannot be stored on this database: the columns execution_json and execution_sha256 are not migrated; null when they are */
    public static function executionOffline(): ?string
    {
        if (self::$executionColumns !== true) {
            self::$executionColumns = Schema::hasColumns('video_3d_shot_plans', [self::EXECUTION_COLUMN, 'execution_sha256']);
        }

        return self::$executionColumns ? null : 'CSDL chưa có cột execution_json, execution_sha256 của video_3d_shot_plans — chạy php artisan migrate trước, không gọi model.';
    }

    /**
     * @param  mixed  $execution  an execution document as PHP arrays, with its pins set
     * @return string the pin of the execution: sha256: and the hash of its canonical JSON (the encoder of Moto3DShotDraft::hash()) typed by its schema (Moto3DStructure::execution()); the document holds no hash of its own. The column execution_sha256 keeps the hex alone
     */
    public static function executionHash(mixed $execution): string
    {
        return CanonicalJson::hash(Moto3DStructure::execution($execution));
    }

    /**
     * @param  mixed  $execution  an execution document as an answer or a compiler gives it
     * @return array<string, mixed> the document as the database gives it back: typed by its schema, written as JSON and read again as PHP arrays, so its hash is the hash of what is stored
     */
    public static function storedExecution(mixed $execution): array
    {
        return (array) json_decode(Moto3DStructure::encode(Moto3DStructure::execution($execution)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  ?array<string, mixed>  $execution  the execution the pins are for: the behavior, prop and tolerance libraries are the releases it pins while those releases are supported (a shot of the film handoff pins the film releases), else the current ones
     * @return array{behaviors: array{version: string, sha256: string}, props: array{version: string, sha256: string}, tolerances: array{version: string, sha256: string}, compiler: string, checker: string} the libraries an execution is planned, compiled and checked against now, as its pins name them
     */
    public static function libraryPins(?array $execution = null): array
    {
        return [
            'behaviors' => Moto3DBehaviorCatalog::pin(Moto3DBehaviorCatalog::pinOf($execution)),
            'props' => Moto3DPropCatalog::pin(Moto3DPropCatalog::pinOf($execution)),
            'tolerances' => Moto3DTolerances::pin(Moto3DTolerances::pinOf($execution)),
            'compiler' => Moto3DBehaviorCompiler::VERSION,
            'checker' => Moto3DExecutionCheck::VERSION,
        ];
    }

    /**
     * The context the execution check, the behavior compiler and the camera check read beside an execution (CONTRACT §5): the approved steps of the shot, the frames an export renders and what the plan and the model refer to.
     *
     * @param  list<array{id: string, start_ms: int, end_ms: int, event_ids: list<string>, actor_ids: list<string>}>  $steps  the approved action timeline of the shot, as the draft of its plan read it (Moto3DShotDraft::build() context.steps)
     * @param  array<string, mixed>  $plan  the plan the execution plays on
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model the plan pins
     * @param  array<string, mixed>  $extra  the optional keys of the context of Moto3DExecutionCheck::check() and Moto3DCameraCheck::check(): draft true for an execution not yet pinned to its plan; plan_id, plan_sha256 and source_fingerprint of the record a stored one belongs to; camera and segments, the approved camera numbers and path
     * @return array<string, mixed> approved_steps (list<array{step_id: string, start_ms: int, end_ms: int, event_ids: list<string>, actor_ids: list<string>}>), fps, duration_ms, last_frame_ms, model_parts, plan_tools, environment_objects, and the extra keys
     */
    public static function executionContext(array $steps, array $plan, array $manifest, array $extra = []): array
    {
        $duration = (int) ($plan['output']['duration_ms'] ?? 0);
        $fps = (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $tools = Moto3DExecutionCheck::planTools($plan);
        sort($tools);

        return [
            'approved_steps' => array_values(array_map(static fn (array $step): array => [
                'step_id' => (string) $step['id'],
                'start_ms' => (int) $step['start_ms'],
                'end_ms' => (int) $step['end_ms'],
                'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))),
                'actor_ids' => array_values(array_map('strval', (array) ($step['actor_ids'] ?? []))),
            ], array_filter($steps, 'is_array'))),
            'fps' => $fps,
            'duration_ms' => $duration,
            'last_frame_ms' => Moto3DShotDraft::lastFrameMs($duration, max(1, $fps)),
            'model_parts' => array_values(array_map(static fn (array $part): string => (string) $part['part_id'], array_filter((array) ($manifest['parts'] ?? []), static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? true) !== false && is_string($part['part_id'] ?? null)))),
            'plan_tools' => $tools,
            'environment_objects' => array_values(array_filter(array_map(static fn (mixed $component): ?string => is_array($component) && is_string($component['id'] ?? null) ? $component['id'] : null, (array) ($plan['environment']['instance']['components'] ?? [])))),
        ] + $extra;
    }

    /** A policy is opt-in on stored plans. Legacy plans keep their original strict checks. */
    public static function renderPolicyInput(mixed $applied): array
    {
        if (! is_array($applied) || ! is_array($applied['policy'] ?? null)) {
            return [];
        }

        return ['policy' => $applied['policy'], 'policy_document' => Moto3DRenderPolicy::document()];
    }

    /**
     * @param  int  $fps  the frame rate a plan exports at, or the one of the film its shots belong to
     * @return array<string, mixed> the render preset of that rate: config video.moto3d.preset at its own rate, else that preset with what config video.moto3d.presets changes for the rate (its id, its rate, the tolerance of half a frame). A rate with no preset gets the preset of config unchanged, so whoever compares a plan with it refuses the rate
     */
    public static function preset(int $fps = Moto3DShotDraft::FPS): array
    {
        $preset = (array) config('video.moto3d.preset');
        $other = config('video.moto3d.presets.'.$fps);

        return (int) ($preset['fps'] ?? 0) !== $fps && is_array($other) ? array_replace($preset, $other) : $preset;
    }

    /**
     * The checks an execution passes with its plan, before it is stored and again whenever it is approved or exported: the data and executable layers of Moto3DExecutionCheck and the numeric camera check of Moto3DCameraCheck. Warnings are kept and do not fail. A stored plan of a typed camera (Moto3DShotPlan@1.1.0) without its compiled camera fails the camera layer (camera.plan_missing); a draft (context draft) is not asked for one.
     *
     * @param  array<string, mixed>  $execution
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $context  executionContext()
     * @return array{ok: bool, layers: array{data: array{ok: bool, problems: list<array<string, mixed>>}, executable: array{ok: bool, problems: list<array<string, mixed>>}, camera: array{ok: bool, problems: list<array<string, mixed>>}}, problems: list<array<string, mixed>>}
     */
    public static function executionLayers(array $execution, array $plan, array $manifest, array $context): array
    {
        $checked = Moto3DExecutionCheck::check($execution, $plan, $manifest, $context);
        $answered = (array) Moto3DCameraCheck::check($plan, $execution, $manifest, $context);
        $camera = [...(($context['draft'] ?? false) === true ? [] : Moto3DCameraCheck::cameraPlanMissing($plan)), ...array_values(array_filter(array_is_list($answered) ? $answered : (array) ($answered['problems'] ?? []), 'is_array'))];
        $errors = static fn (array $problems): bool => array_filter($problems, static fn (array $problem): bool => ($problem['severity'] ?? 'error') === 'error') === [];
        $layers = [
            'data' => ['ok' => (bool) ($checked['layers']['data']['ok'] ?? false), 'problems' => array_values((array) ($checked['layers']['data']['problems'] ?? []))],
            'executable' => ['ok' => (bool) ($checked['layers']['executable']['ok'] ?? false), 'problems' => array_values((array) ($checked['layers']['executable']['problems'] ?? []))],
            'camera' => ['ok' => $errors($camera), 'problems' => $camera],
        ];

        return [
            'ok' => $layers['data']['ok'] && $layers['executable']['ok'] && $layers['camera']['ok'],
            'layers' => $layers,
            'problems' => [...$layers['data']['problems'], ...$layers['executable']['problems'], ...$camera],
        ];
    }

    /**
     * The gate a stored execution passes before its plan is approved, previewed or exported, run again whenever it is asked: the record holds the hash of the document it stores, the document pins the plan, the 3D model and the sources of its record, the libraries it was compiled and checked against are the ones in use now, and the checks of executionLayers() pass. A plan without an execution (made before execution existed) has no execution problem.
     *
     * @param  mixed  $execution  execution_json of a plan, null for a plan without one
     * @param  array{plan_id: string, plan_sha256: string, model_id: string, model_sha256: string, source_fingerprint: string, execution_sha256: ?string}  $record  what the plan record pins, the hashes as the columns keep them (hex)
     * @param  mixed  $plan  plan_json of the plan
     * @param  mixed  $manifest  manifest_json of the 3D model the plan pins
     * @param  mixed  $applied  what the execution was applied on (validation_json.execution): steps, the approved action timeline of the shot, and camera with segments, the approved camera numbers and path (Moto3DCameraCheck)
     * @return list<array<string, mixed>> every problem, each a problem of Moto3DExecutionCheck::problem() marked document "execution"; empty when it passes
     */
    public static function executionProblems(mixed $execution, array $record, mixed $plan, mixed $manifest, mixed $applied): array
    {
        if ($execution === null) {
            return [];
        }

        $steps = is_array($applied) && is_array($applied['steps'] ?? null) ? $applied['steps'] : null;

        $mark = static fn (array $problem): array => ['document' => 'execution'] + $problem;
        $problem = static fn (string $code, string $path, string $message, mixed $expected = null, mixed $actual = null): array => $mark(Moto3DExecutionCheck::problem(['code' => $code, 'severity' => 'error', 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'message' => $message]));

        if (! is_array($execution) || $execution === [] || ! is_array($plan) || $plan === [] || ! is_array($manifest) || $manifest === [] || ! is_array($steps)) {
            return [$problem('execution.schema', '', 'Kế hoạch thực thi, kế hoạch 3D, mô hình 3D hoặc các bước đã duyệt mà nó dựa vào không còn dữ liệu.')];
        }

        $hash = self::executionHash($execution);

        if (! hash_equals('sha256:'.(string) $record['execution_sha256'], $hash)) {
            return [$problem('execution.pin_mismatch', '', 'Kế hoạch thực thi đã lưu khác mã băm ghim trên bản kế hoạch — không dùng được; lập lại kế hoạch 3D.', 'sha256:'.(string) $record['execution_sha256'], $hash)];
        }

        $found = [];
        $pins = (array) ($execution['pins'] ?? []);
        $expected = [
            'plan_id' => (string) $record['plan_id'],
            'plan_sha256' => 'sha256:'.preg_replace('/^sha256:/', '', (string) $record['plan_sha256']),
            'model_id' => (string) $record['model_id'],
            'model_sha256' => 'sha256:'.preg_replace('/^sha256:/', '', (string) $record['model_sha256']),
            'source_fingerprint' => (string) $record['source_fingerprint'],
        ];

        foreach ($expected as $key => $value) {
            if (($pins[$key] ?? null) !== $value) {
                $found[] = $problem('execution.pin_mismatch', '/pins/'.$key, 'Kế hoạch thực thi ghim '.$key.' khác bản kế hoạch 3D nó thuộc về — lập lại kế hoạch 3D.', $value, $pins[$key] ?? null);
            }
        }

        foreach (self::libraryPins($execution) as $key => $now) {
            if (CanonicalJson::encode($pins[$key] ?? null) !== CanonicalJson::encode($now)) {
                $found[] = $problem('execution.source_changed', '/pins/'.$key, 'Thư viện '.$key.' đã đổi sau khi lập kế hoạch thực thi này — lập lại kế hoạch 3D theo thư viện hiện hành.', $now, $pins[$key] ?? null);
            }
        }

        if ($found !== []) {
            return $found;
        }

        $policy = self::renderPolicyInput($applied);
        if ($policy !== []) {
            try {
                $expectedPolicy = Moto3DRenderPolicy::pin(Moto3DRenderPolicy::mode($policy['policy']));
            } catch (\InvalidArgumentException $e) {
                return [$problem('execution.pin_mismatch', '/policy', $e->getMessage())];
            }
            if (CanonicalJson::encode($policy['policy']) !== CanonicalJson::encode($expectedPolicy)) {
                return [$problem('execution.pin_mismatch', '/policy', 'Chính sách dựng tham chiếu đã đổi — lập lại kế hoạch 3D.', $expectedPolicy, $policy['policy'])];
            }
        }

        $checked = self::executionLayers($execution, $plan, $manifest, self::executionContext($steps, $plan, $manifest, [
            'plan_id' => (string) $record['plan_id'],
            'plan_sha256' => $expected['plan_sha256'],
            'source_fingerprint' => (string) $record['source_fingerprint'],
            'camera' => (array) ($applied['camera'] ?? []),
            'segments' => array_values((array) ($applied['segments'] ?? [])),
            'source_off_frame' => (array) ($applied['source_off_frame'] ?? []),
            'bodies' => (array) ($applied['bodies'] ?? []),
            ...$policy,
        ]));

        return array_values(array_map($mark, array_filter($checked['problems'], static fn (mixed $one): bool => is_array($one) && ($one['severity'] ?? 'error') === 'error')));
    }

    /**
     * @return array{workflow: string, category_id: string}
     *
     * @throws RuntimeException when the project is not a moto project
     */
    public function workflow(string $projectId): array
    {
        $project = $this->projects->findProjectWithCategoryOrFail($projectId);
        $category = $project->article?->category ?? throw new RuntimeException('Dự án không gắn bài viết có chủ đề — mô-đun 3D không áp dụng.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');

        if (! MotoContract::is($workflow)) {
            throw new RuntimeException("Chủ đề {$category->slug} không phải luồng moto — mô-đun 3D chỉ dùng cho dự án moto.");
        }

        return ['workflow' => $workflow, 'category_id' => (string) $category->id];
    }

    /**
     * The gate a stored 3D model passes before it is previewed or exported: Moto3DModelCheck::problems() on its manifest, the schema and the contract of the runtime. The panel of the model, the documents a preview loads and Video3DRenderService::export() all read it here, so they refuse the same documents for the same reasons. Inside one chain of reads (ModelSheetService::readOnce()) a manifest of the same content is checked once — every plan of a page pins the same model; outside a chain every call checks it again.
     *
     * @param  mixed  $manifest  manifest_json of a 3D model revision
     * @return list<array{document: string, code: string, path: string, message: string}> every problem of the manifest, each marked document "model"; one problem when the revision has no manifest
     */
    public static function modelProblems(mixed $manifest): array
    {
        if (! is_array($manifest) || $manifest === []) {
            return [['document' => 'model'] + Moto3DStructure::problem('schema.invalid', '', 'Mô hình 3D chưa có dữ liệu dựng.')];
        }

        return ModelSheetService::sourceOnce(self::class.':model', md5((string) json_encode($manifest)), static fn (): array => array_map(
            static fn (array $problem): array => ['document' => 'model'] + $problem,
            array_values(Moto3DModelCheck::problems($manifest)),
        ));
    }

    /**
     * The gate a stored 3D shot plan passes before it is previewed or exported: Moto3DShotPlanCheck::problems() on its document against the manifest of the 3D model it was planned on — the schema, the contract of the runtime, every reference resolved and the environment catalogue it pinned.
     *
     * @param  mixed  $plan  plan_json of a 3D shot plan
     * @param  mixed  $manifest  manifest_json of the 3D model the plan pins
     * @return list<array{document: string, code: string, path: string, message: string}> every problem of the plan, each marked document "plan"; one problem when the plan has no document or its model no manifest
     */
    public static function planProblems(mixed $plan, mixed $manifest): array
    {
        if (! is_array($plan) || $plan === []) {
            return [['document' => 'plan'] + Moto3DStructure::problem('schema.invalid', '', 'Kế hoạch 3D chưa có dữ liệu.')];
        }

        if (! is_array($manifest) || $manifest === []) {
            return [['document' => 'plan'] + Moto3DStructure::problem('ref.part_unknown', '/model_id', 'Mô hình 3D mà kế hoạch dựa vào không còn dữ liệu dựng — không đối chiếu được part, khớp và điểm neo.')];
        }

        return array_map(static fn (array $problem): array => ['document' => 'plan'] + $problem, array_values(Moto3DShotPlanCheck::problems($plan, $manifest)));
    }

    /**
     * @param  list<array{document: string, code: string, path: string, message: string}>  $problems  what a gate found (modelProblems(), planProblems()), not empty
     * @param  int  $limit  how many of them are written out
     * @return string the problems as a refusal names them: how many there are and the first of them, each by document, rule and path
     */
    public static function problemText(array $problems, int $limit = 6): string
    {
        $lines = array_map(static fn (array $problem): string => match ($problem['document'] ?? 'plan') {
            'model' => 'mô hình 3D',
            'execution' => 'kế hoạch thực thi',
            default => 'kế hoạch 3D',
        }.' ['.$problem['code'].'] '.((string) ($problem['path'] ?? '') === '' ? '' : $problem['path'].': ').$problem['message'], array_slice($problems, 0, $limit));

        return count($problems).' lỗi'.(count($problems) > count($lines) ? ', '.count($lines).' lỗi đầu' : '').': '.implode(' | ', $lines);
    }
}
