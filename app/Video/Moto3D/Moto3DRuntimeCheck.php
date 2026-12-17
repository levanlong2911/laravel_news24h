<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\Video3DTaskSupport;
use Closure;
use Symfony\Component\Process\Process;
use Throwable;

final class Moto3DRuntimeCheck
{
    public const VERSION = 'moto-3d-runtime-check-v3';

    /** @var string the node script, from the base path */
    public const SCRIPT = 'scripts/moto3d/runtime-check.mjs';

    /** @var int how long one check may run, in seconds */
    public const TIMEOUT_SECONDS = 120;

    public const KEPT_ANSWERS = 256;

    /** @var array<string, array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}> the errors and the warnings of the last checks, by everything node reads */
    private static array $answers = [];

    /** @var array<string, string> stamp() by script */
    private static array $stamps = [];

    /**
     * @param  ?string  $node  the node binary (config video.moto3d.node_bin when null)
     */
    public function __construct(private readonly ?string $node = null, private readonly int $timeoutSeconds = self::TIMEOUT_SECONDS) {}

    /**
     * @param  list<array<string, mixed>>  $steps  the approved action timeline of the shot (Moto3DShotDraft::build() context.steps)
     * @param  array<string, mixed>  $camera  Moto3DCameraCheck::sourceContext() of the shot: camera and segments
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model in use
     * @param  int  $limit  the runtime_checks of the search budget: how many candidates node is run for
     * @param  bool  $warnings  true to hand the solver the warnings of each check after its errors (what the render policy allows still ranks a candidate), false for its errors alone
     * @return Closure(array<string, mixed>, array<string, mixed>): list<array<string, mixed>> the problems of a candidate plan and execution as the solver fills them
     */
    public function callback(array $steps, array $camera, array $manifest, int $limit, array $context = [], bool $warnings = false): Closure
    {
        $runs = 0;

        return function (array $plan, array $execution) use ($steps, $camera, $manifest, $limit, $context, $warnings, &$runs): array {
            if ($runs >= max(0, $limit)) {
                return [Moto3DExecutionCheck::problem(['code' => 'planner.solver_limit', 'severity' => 'error', 'shot_id' => $plan['shot_id'] ?? null, 'expected' => ['runtime_checks' => $limit], 'actual' => $runs + 1, 'message' => "Hết ngân sách kiểm runtime ({$limit} lần) — phương án này chưa được kiểm runtime; đây là giới hạn của bộ giải, không phải bằng chứng nguồn sai."])];
            }

            $runs++;

            try {
                [$compiledPlan, $compiledExecution] = self::compiled($plan, $execution, $manifest, $steps, $camera, $context);
            } catch (Throwable $e) {
                return [self::engineError($plan, 'bộ biên dịch lỗi khi dựng phương án để kiểm runtime: '.$e->getMessage())];
            }

            return $this->check($compiledPlan, $compiledExecution, $manifest, $steps, array_values((array) ($camera['people'] ?? [])), $context, $warnings);
        };
    }

    /**
     * @param  array<string, mixed>  $plan  a compiled plan with its final_state
     * @param  array<string, mixed>  $execution  its compiled execution
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model the plan pins
     * @param  list<array<string, mixed>>  $steps  the approved action timeline of the shot (handed to the execution check of the page)
     * @param  list<array<string, mixed>>  $people  the people of the approved shot (Moto3DCameraCheck::sourceContext() people: framing, face visibility) the camera checks hold the frames to
     * @param  bool  $warnings  true to return the warnings of the check after its errors (what the render policy allowed, kept on record), false for its errors alone
     * @return list<array<string, mixed>> the errors of the check (Moto3DExecutionCheck::problem()), then its warnings when asked, or one planner.engine_error when it could not run
     */
    public function check(array $plan, array $execution, array $manifest, array $steps = [], array $people = [], array $context = [], bool $warnings = false): array
    {
        $file = tempnam(sys_get_temp_dir(), 'm3drt');

        if ($file === false) {
            return [self::engineError($plan, 'không tạo được tệp tạm cho kiểm runtime.')];
        }

        try {
            $input = Moto3DStructure::encode(Moto3DStructure::runtime(self::input($plan, $execution, $manifest, $steps, $people, $context)), JSON_PRESERVE_ZERO_FRACTION);
            $key = hash('sha256', self::stamp(self::SCRIPT).'|'.($this->node ?? (string) config('video.moto3d.node_bin', 'node')).'|'.$input);

            if (isset(self::$answers[$key])) {
                return $warnings ? array_merge(...self::$answers[$key]) : self::$answers[$key][0];
            }

            file_put_contents($file, $input);
            $process = new Process([$this->node ?? (string) config('video.moto3d.node_bin', 'node'), base_path(self::SCRIPT), $file], base_path());
            $process->setTimeout($this->timeoutSeconds);
            $process->run();
            $answer = json_decode(trim((string) $process->getOutput()), true);

            if ($process->getExitCode() !== 0 || ! is_array($answer) || ($answer['format'] ?? null) !== self::VERSION || ! is_array($answer['problems'] ?? null)) {
                return [self::engineError($plan, 'kiểm runtime bằng node không trả kết quả (mã thoát '.json_encode($process->getExitCode()).'): '.mb_substr(trim($process->getErrorOutput()), 0, 300))];
            }
        } catch (Throwable $e) {
            return [self::engineError($plan, 'kiểm runtime bằng node lỗi: '.$e->getMessage())];
        } finally {
            @unlink($file);
        }

        $problems = [];
        $allowed = [];

        foreach ($answer['problems'] as $problem) {
            if (! is_array($problem)) {
                continue;
            }

            if (($problem['severity'] ?? 'error') === 'error') {
                $problems[] = Moto3DExecutionCheck::problem(array_diff_key($problem, ['layer' => true]) + ['shot_id' => $plan['shot_id'] ?? null]);
            } else {
                $allowed[] = Moto3DExecutionCheck::problem(array_diff_key($problem, ['layer' => true]) + ['shot_id' => $plan['shot_id'] ?? null]);
            }
        }

        if (count(self::$answers) >= self::KEPT_ANSWERS) {
            array_shift(self::$answers);
        }

        self::$answers[$key] = [$problems, $allowed];

        return $warnings ? [...$problems, ...$allowed] : $problems;
    }

    /**
     * @param  string  $script  a node script, from the base path
     * @return string what its answer depends on besides its input: the script and the runtime it plays, as they were written last
     */
    public static function stamp(string $script): string
    {
        return self::$stamps[$script] ??= hash('sha256', implode('|', array_map(static fn (string $path): string => $path.':'.(string) @filemtime($path), [base_path($script), ...(glob(base_path('public/assets/js/moto3d/*.js')) ?: [])])));
    }

    /**
     * @param  array<string, mixed>  $plan  a candidate plan as the solver fills it
     * @param  array<string, mixed>  $execution  its execution as the solver fills it
     * @param  list<array<string, mixed>>  $steps
     * @param  array<string, mixed>  $camera  Moto3DCameraCheck::sourceContext()
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the pair compiled as the planner gates it, the plan with its final state, both normalised as they are stored
     */
    public static function compiled(array $plan, array $execution, array $manifest, array $steps, array $camera, array $context = []): array
    {
        $extra = ['draft' => true, 'camera' => $camera['camera'] ?? [], 'segments' => $camera['segments'] ?? []] + $context;
        $compiled = Moto3DBehaviorCompiler::compile($plan, $execution, $manifest, Video3DTaskSupport::executionContext($steps, $plan, $manifest, $extra));
        $final = Moto3DShotPlanner::finalState((array) $compiled['plan'], $manifest);

        return [(array) json_decode(Moto3DStructure::encode(Moto3DStructure::plan($final)), true, 512, JSON_THROW_ON_ERROR), Video3DTaskSupport::storedExecution((array) $compiled['execution'])];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $people  check()
     * @return array<string, mixed> the runtime input of the shot (CONTRACT §2) for the node check, with the libraries in use and the people of the shot when it has any
     */
    public static function input(array $plan, array $execution, array $manifest, array $steps, array $people = [], array $context = []): array
    {
        return [
            'mode' => 'shot',
            ...(isset($context['studio']) ? ['studio' => $context['studio']] : []),
            'model' => $manifest,
            'plan' => $plan,
            'execution' => $execution,
            'catalog' => Moto3DEnvironmentCatalog::forEnvironment($plan['environment'] ?? []),
            'catalog_sha256' => $plan['environment']['catalog_sha256'] ?? Moto3DEnvironmentCatalog::sha256(),
            'props' => Moto3DPropCatalog::runtime(Moto3DPropCatalog::pinOf($execution)),
            'props_sha256' => Moto3DPropCatalog::sha256(Moto3DPropCatalog::pinOf($execution)),
            'tolerances' => json_decode(Moto3DTolerances::json(Moto3DTolerances::pinOf($execution)), false, 64, JSON_THROW_ON_ERROR),
            'tolerances_sha256' => Moto3DTolerances::sha256(Moto3DTolerances::pinOf($execution)),
            'behaviors' => Moto3DBehaviorCatalog::runtime($execution['pins']['behaviors']['sha256'] ?? null),
            'behaviors_sha256' => Moto3DBehaviorCatalog::sha256($execution['pins']['behaviors']['sha256'] ?? null),
            'context' => ['draft' => true],
        ] + Video3DTaskSupport::renderPolicyInput($context) + ($steps === [] ? [] : ['approved_steps' => array_values(array_map(static fn (array $step): array => [
            'step_id' => (string) ($step['id'] ?? $step['step_id'] ?? ''),
            'start_ms' => (int) $step['start_ms'],
            'end_ms' => (int) $step['end_ms'],
            'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))),
            'actor_ids' => array_values(array_map('strval', (array) ($step['actor_ids'] ?? []))),
        ], array_filter($steps, 'is_array')))]) + ($people === [] ? [] : ['people' => $people]);
    }

    /** @return array<string, mixed> the problem of a check that could not run: our capability, never a pass */
    private static function engineError(array $plan, string $why): array
    {
        return Moto3DExecutionCheck::problem(['code' => 'planner.engine_error', 'severity' => 'error', 'shot_id' => $plan['shot_id'] ?? null, 'message' => 'Kiểm runtime của phương án không chạy được — '.$why]);
    }
}
