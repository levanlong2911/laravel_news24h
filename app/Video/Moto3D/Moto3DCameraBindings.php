<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoShotFilmSource;
use Symfony\Component\Process\Process;
use Throwable;

final class Moto3DCameraBindings
{
    public const VERSION = 'moto-3d-camera-bindings-v1';

    /** @var string the node script, from the base path */
    public const SCRIPT = 'scripts/moto3d/camera-bindings.mjs';

    public const TIMEOUT_SECONDS = 60;

    public const KEPT_ANSWERS = 16;

    /** @var array<string, array<string, array<string, mixed>>> the bindings of the last plans read, by everything node reads */
    private static array $answers = [];

    /**
     * @param  ?string  $node  the node binary (config video.moto3d.node_bin when null)
     */
    public function __construct(private readonly ?string $node = null, private readonly int $timeoutSeconds = self::TIMEOUT_SECONDS) {}

    /**
     * @param  array<string, mixed>  $shot  a shot of moto-shots-handoff-v2 with a typed camera
     * @param  array<string, mixed>  $pin  the pin of the camera catalog the shot plan was checked under (pins.camera_catalog of the 3D input of the shot)
     * @param  array<string, mixed>  $plan  the compiled 3D plan of the shot (Moto3DRuntimeCheck::compiled())
     * @param  ?array<string, mixed>  $execution  its compiled execution; null for a plan that has none, which the runtime plays from the plan alone
     * @param  array<string, mixed>  $manifest  the manifest of the 3D model the plan pins
     * @param  array<string, mixed>  $context  the render policy and the bodies of the shot, as the runtime check takes them
     * @return array{plan: ?array<string, mixed>, problems: list<array<string, mixed>>, warnings?: list<array<string, mixed>>} the camera plan of the shot (moto-3d-camera-plan-v1), or why there is none: the errors of Moto3DCameraCompiler as problems of the 3D plan, each with its code, the segment or effect, what was expected, what was found and its source; warnings, the warnings of the compiler in the same form, severity warning
     */
    public function plan(array $shot, array $pin, array $plan, ?array $execution, array $manifest, array $context = []): array
    {
        $shotId = (string) ($shot['id'] ?? '');
        $catalog = MotoShotFilmSource::typedCamera($shot) ? MotoPipelineRelease::cameraCatalogOf($pin) : null;

        if ($catalog === null) {
            return ['plan' => null, 'problems' => [self::problem($shotId, 'camera.source', '/camera/plan', 'Không tìm thấy catalog camera mà kế hoạch shot đã ghim trong các bản phát hành — chưa biên dịch camera của '.$shotId.'.')]];
        }

        $read = $this->read($shot, $plan, $execution, $manifest, $context);

        if ($read['error'] !== null) {
            return ['plan' => null, 'problems' => [self::problem($shotId, 'planner.engine_error', '/camera/plan', 'Đọc binding camera từ runtime không chạy được — '.$read['error'])]];
        }

        $compiled = Moto3DCameraCompiler::compile($shot, $read['bindings'], $catalog, (int) ($plan['output']['seed'] ?? 0));
        $problem = static fn (array $error, string $severity): array => ['severity' => $severity] + self::problem(
            $shotId,
            (string) $error['code'],
            '/camera/plan/'.str_replace('.', '/', (string) $error['path']),
            'Camera '.$error['subject'].' ('.$error['code'].'): cần '.self::text($error['expected']).'; đang có '.self::text($error['actual']).($error['source'] === [] ? '' : '; nguồn '.self::text($error['source'])).'.',
            ['expected' => $error['expected'], 'actual' => $error['actual']],
        ) + ['subject' => $error['subject'], 'source' => $error['source'], 'step' => $error['step']];

        return [
            'plan' => $compiled['plan'],
            'problems' => array_map(static fn (array $error): array => $problem($error, 'error'), $compiled['errors']),
            'warnings' => array_map(static fn (array $warning): array => $problem($warning, 'warning'), (array) ($compiled['warnings'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, mixed>  $plan
     * @param  ?array<string, mixed>  $execution
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $context
     * @return array{bindings: array<string, array<string, mixed>>, error: ?string} by reference: state "ready" with radius_m and the track on the frames 0..frame_count of the shot, or state "missing"; error says why node gave none
     */
    public function read(array $shot, array $plan, ?array $execution, array $manifest, array $context = []): array
    {
        $names = [];

        foreach ((array) ($shot['camera']['bindings'] ?? []) as $binding) {
            $names[(string) $binding['ref']] = Moto3DEnvironmentCatalog::builtObject((string) $binding['ref'], (array) $plan['environment']) ?? (string) $binding['ref'];
        }

        $registry = array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'));
        $refs = array_values(array_map(static fn (array $binding): array => [
            'ref' => $names[(string) $binding['ref']],
            'node' => ($binding['kind'] ?? null) === 'character' && in_array('rig_transform', (array) $binding['needs'], true) ? 'head' : null,
            'runtime' => Moto3DFilmSet::runtimeTarget($registry, (string) $binding['ref']),
        ], (array) ($shot['camera']['bindings'] ?? [])));
        $file = tempnam(sys_get_temp_dir(), 'm3dcb');

        if ($file === false) {
            return ['bindings' => [], 'error' => 'không tạo được tệp tạm.'];
        }

        try {
            $input = Moto3DRuntimeCheck::input($plan, $execution ?? [], $manifest, [], [], $context);

            if ($execution === null) {
                $input['execution'] = null;
            }

            $input = Moto3DStructure::runtime($input) + ['camera_refs' => $refs, 'fps' => (int) $shot['timeline']['fps'], 'frame_count' => (int) $shot['timeline']['frame_count']];
            $written = Moto3DStructure::encode($input, JSON_PRESERVE_ZERO_FRACTION);
            $node = $this->node ?? (string) config('video.moto3d.node_bin', 'node');
            $key = hash('sha256', Moto3DRuntimeCheck::stamp(self::SCRIPT).'|'.$node.'|'.$written);

            if (isset(self::$answers[$key])) {
                return ['bindings' => self::named($names, self::$answers[$key]), 'error' => null];
            }

            file_put_contents($file, $written);
            $process = new Process([$node, base_path(self::SCRIPT), $file], base_path());
            $process->setTimeout($this->timeoutSeconds);
            $process->run();
            $answer = json_decode(trim((string) $process->getOutput()), true);

            if ($process->getExitCode() !== 0 || ! is_array($answer) || ($answer['format'] ?? null) !== self::VERSION || ! is_array($answer['bindings'] ?? null)) {
                return ['bindings' => [], 'error' => 'node không trả binding (mã thoát '.json_encode($process->getExitCode()).'): '.mb_substr(trim($process->getErrorOutput()) ?: self::text($answer['problems'] ?? null), 0, 300)];
            }
        } catch (Throwable $e) {
            return ['bindings' => [], 'error' => $e->getMessage()];
        } finally {
            @unlink($file);
        }

        self::$answers = array_slice(self::$answers, 1 - self::KEPT_ANSWERS, null, true) + [$key => $answer['bindings']];

        return ['bindings' => self::named($names, $answer['bindings']), 'error' => null];
    }

    /**
     * @param  array<string, string>  $names  the name the runtime knows each reference of the shot by
     * @param  array<string, mixed>  $bindings  what the runtime answered, by its own names
     * @return array<string, array<string, mixed>> the bindings by the reference the shot gave
     */
    private static function named(array $names, array $bindings): array
    {
        return array_filter(array_map(static fn (string $name): mixed => $bindings[$name] ?? null, $names), 'is_array');
    }

    /**
     * @param  array<string, mixed>  $measured  expected and actual, when the problem measured them
     * @return array<string, mixed> a problem of the 3D plan, as the planner reports one
     */
    private static function problem(string $shotId, string $code, string $path, string $message, array $measured = []): array
    {
        return Moto3DExecutionCheck::problem(['code' => $code, 'severity' => 'error', 'shot_id' => $shotId, 'path' => $path, 'message' => $message] + $measured);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
