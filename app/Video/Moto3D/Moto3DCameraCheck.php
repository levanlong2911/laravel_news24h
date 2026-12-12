<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoShotFilmSource;

/**
 * The numeric camera check of a shot plan, run at apply and approve time with no browser: the camera is CHECKED, never
 * re-aimed. It holds the plan to the approved source numbers of the shot (`camera.source_changed`: the focal length and
 * the milliseconds of every path segment as copied numbers within the tolerance source_number_m; the height, distance,
 * azimuth and elevation of camera.start within the slacks of Moto3DShotPlanCheck, a warning only when an issue of kind
 * conflict names camera.start), and evaluates the camera of every exported frame (frame n at n × 1000 / fps ms) the way
 * camera-rig.js evaluateCamera does for every function it can place without the runtime: static, pan, tilt, dolly,
 * truck, pedestal, crane, macro_slide, orbit, zoom, rack_focus, handheld (the same seeded noise), then the camera tracks.
 * A tracking, follow or pov function places the camera on a target only the runtime knows: its frames are reported in
 * `runtime_only` and left to camera-check.js at capture. On the frames it knows it reports `camera.zone_exit` (the
 * measure zone_margin_m of the tolerances entry camera against the floor, the floor level, the inner face of each wall,
 * the ceiling of a room, the best camera zone — a path crossing from one camera zone to another through a corridor of
 * free floor between them stays inside them: corridors(), corridorFrames() — every obstacle zone and every component of
 * the set at its placement),
 * `camera.speed` (linear_speed_m_s, angular_speed_deg_s) and `camera.jerk` (linear_accel_m_s2) by finite differences on
 * absolute frame times — the same rules, codes, paths and frames as camera-check.js. Problems have the format of
 * Moto3DExecutionCheck::problem(); consecutive failing frames of one rule are one problem at the first frame of the run.
 * A plan of Moto3DShotPlan@1.1.0 carries the compiled camera of a typed shot (camera.plan, Moto3DCameraCompiler): its
 * frames are the ones that camera gives, on every frame. It is held to its schema, to the frames the plan exports and to
 * the camera intent of the approved shot, then compiled again from the typed camera of that shot and the bindings the
 * plan pinned and held to that compile value by value (`camera.plan_invalid`, `camera.source_changed`, and every error
 * of the compiler — the source, the joins and the motion limits of the camera after its effects); the zone and people
 * rules run as for any plan.
 */
final class Moto3DCameraCheck
{
    public const VERSION = 'moto-3d-camera-check-v1';

    /** @var list<string> the camera functions that carry the camera on a target or a rig the runtime places */
    public const TARGET_FUNCTIONS = ['tracking', 'follow', 'pov'];

    /** @var list<string> the camera functions that move the camera along a line of their own params */
    public const SLIDE_FUNCTIONS = ['dolly', 'truck', 'pedestal', 'crane', 'macro_slide'];

    /** @var list<string> the camera functions that move the position of the camera */
    public const MOVING_FUNCTIONS = ['dolly', 'truck', 'pedestal', 'crane', 'macro_slide', 'orbit', 'tracking', 'follow', 'pov', 'handheld'];

    /** @var list<string> the camera functions that turn the line of sight */
    public const TURNING_FUNCTIONS = ['pan', 'tilt', 'dolly', 'truck', 'pedestal', 'crane', 'macro_slide', 'orbit', 'tracking', 'follow', 'pov', 'handheld'];

    /** @var list<string> the camera track properties a track overrides the functions on */
    public const TRACK_PROPERTIES = ['position', 'look_at', 'focal_mm', 'focus_m', 'aperture'];

    /** @var array<string, string> the Vietnamese name of each boundary the camera leaves */
    public const ZONE_TEXT = [
        'floor' => 'ra ngoài sàn của bối cảnh',
        'below_floor' => 'xuống dưới mặt sàn',
        'wall' => 'vượt qua mặt trong của tường',
        'ceiling' => 'cao quá trần phòng',
        'camera_zone' => 'đứng ngoài mọi vùng camera của địa điểm',
        'obstacle_zone' => 'đứng trong vùng cấm của địa điểm',
        'inside' => 'nằm bên trong',
    ];

    /** @var float check rule: a face reads while the camera is within this angle of the way the person faces, on the floor plan (0 frontal, 90 profile; beyond it only the back or the side of the head shows) */
    public const FACE_MAX_DEG = 90.0;

    /** @var array<string, list<float>> the points of a person the framing of the source keeps in the safe area, as shares of the rig height above the root: half_body the head and the pelvis, full_body the head and the feet, every other framing the head */
    public const FRAMING_POINTS = ['half_body' => [0.93, 0.53], 'full_body' => [0.93, 0.02], 'close' => [0.93], 'face' => [0.93]];

    /** @var float the height of the rig the framing points are shares of, in metres (Moto3DBehaviorCompiler::HEIGHT_M) */
    public const PERSON_HEIGHT_M = 1.75;

    /** @var float */
    private const EPS = 1e-9;

    /**
     * @param  array<string, mixed>  $plan  a Moto3DShotPlan the schema accepts
     * @param  ?array<string, mixed>  $execution  its execution (not read by the numeric part; kept for the shared signature)
     * @param  array<string, mixed>  $model  the manifest of the 3D model: its parts give the footprint of the vehicle a corridor between two camera zones must keep clear of (corridors()); an empty array places no vehicle
     * @param  array<string, mixed>  $context  camera: {height_m, distance_m, azimuth_deg, elevation_deg, lens_mm} the approved source numbers (sourceContext(), or the context of Moto3DShotDraft with lens_mm beside it); segments: [{id, start_ms, end_ms}] the approved path (a list of ids checks no time); tolerances: a tolerances document (the released Moto3DTolerances file when left out); policy: a mode or a pin of Moto3DRenderPolicy (in a relaxed mode a camera outside its zone is camera.cutaway and the other deviations the policy lists are warnings: the approved camera is never moved; strict when absent)
     * @return array{version: string, ok: bool, problems: list<array<string, mixed>>, frames: int, runtime_only: list<int>}
     */
    public static function check(array $plan, ?array $execution, array $model, array $context): array
    {
        $document = is_array($context['tolerances'] ?? null) ? $context['tolerances'] : Moto3DTolerances::document();
        $cameraPlan = self::cameraPlan($plan);
        $path = self::path($plan);
        $problems = Moto3DRenderPolicy::apply([
            ...($cameraPlan === null ? self::sourceProblems($plan, $context, $document) : self::cameraPlanProblems($plan, $cameraPlan, $context)),
            ...self::zoneProblems($plan, $path, $document, $model),
            ...($cameraPlan === null ? self::motionProblems($plan, $path, $document) : []),
            ...self::peopleProblems($plan, $path, (array) ($context['people'] ?? []), $document),
        ], Moto3DRenderPolicy::of($context));
        $runtime = array_values(array_keys(array_filter($path, static fn (array $frame): bool => $frame['position'] === null)));

        return [
            'version' => self::VERSION,
            'ok' => array_filter($problems, static fn (array $problem): bool => $problem['severity'] === 'error') === [],
            'problems' => $problems,
            'frames' => count($path),
            'runtime_only' => $runtime,
        ];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the approved shot plan (its camera block), or that shot as Moto3DFilmShotAdapter hands it on
     * @return array{shot_id: ?string, camera: array{height_m: ?float, distance_m: ?float, azimuth_deg: ?float, elevation_deg: ?float, lens_mm: ?float}, segments: list<array{id: string, start_ms: int|float, end_ms: int|float}>} the approved numbers the camera of its plan must keep; for a typed camera (moto-shots-handoff-v2) the camera also holds its intent_hash and, under source, the id, format, timeline and typed camera of the approved shot (native_source of an adapted shot), which the compiled camera of its plan is compiled again from and held to (cameraPlanProblems())
     */
    public static function sourceContext(array $shot): array
    {
        $camera = is_array($shot['camera'] ?? null) ? $shot['camera'] : [];
        $typed = MotoShotFilmSource::typedCamera($shot);
        $native = is_array($shot['native_source'] ?? null) && MotoShotFilmSource::typedCamera($shot['native_source']) ? $shot['native_source'] : $shot;
        $number =static fn (string $key): ?float => (! $typed || $key === 'lens_mm') && Moto3DCoordinates::finite($camera[$key] ?? null) ? (float) $camera[$key] : null;
        $segments = [];

        foreach ($typed ? [] : (array) ($camera['path'] ?? []) as $segment) {
            if (is_array($segment) && is_string($segment['id'] ?? null) && Moto3DCoordinates::finite($segment['start_ms'] ?? null) && Moto3DCoordinates::finite($segment['end_ms'] ?? null)) {
                $segments[] = ['id' => $segment['id'], 'start_ms' => $segment['start_ms'], 'end_ms' => $segment['end_ms']];
            }
        }

        $offFrame = [];
        foreach ((array) ($shot['off_frame'] ?? []) as $index => $item) {
            if (is_array($item) && is_string($item['part'] ?? null)) {
                $offFrame['part:'.$item['part']] = ['effect' => (string) ($item['effect'] ?? ''), 'path' => '/off_frame/'.$index];
            }
        }

        $people = [];

        foreach (array_values((array) ($shot['people'] ?? [])) as $index => $person) {
            if (is_array($person) && is_string($person['character'] ?? null)) {
                $people[] = ['id' => $person['character'], 'framing' => is_string($person['framing'] ?? null) ? $person['framing'] : null, 'face_visibility' => is_string($person['face_visibility'] ?? null) ? $person['face_visibility'] : null, 'path' => '/people/'.$index];
            }
        }

        return [
            'shot_id' => is_string($shot['id'] ?? null) ? $shot['id'] : null,
            'camera' => ['height_m' => $number('height_m'), 'distance_m' => $number('distance_m'), 'azimuth_deg' => $number('azimuth_deg'), 'elevation_deg' => $number('elevation_deg'), 'lens_mm' => $number('lens_mm')] + ($typed ? [
                'intent_hash' => is_string($camera['intent_hash'] ?? null) ? $camera['intent_hash'] : null,
                'source' => ['id' => $native['id'] ?? null, 'format' => $native['format'] ?? null, 'timeline' => array_intersect_key((array) ($native['timeline'] ?? []), array_flip(['fps', 'start_frame', 'frame_count'])), 'camera' => $native['camera']],
            ] : []),
            'segments' => $segments,
        ] + ($offFrame === [] ? [] : ['source_off_frame' => $offFrame]) + ($people === [] ? [] : ['people' => $people]);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array{frame: int, t_ms: float, position: ?list<float>, look_at: ?list<float>, focal_mm: float}> the camera of every exported frame; null where only the runtime can place it
     */
    public static function path(array $plan): array
    {
        $cameraPlan = self::cameraPlan($plan);
        $compiled = $cameraPlan === null ? self::compile($plan) : null;
        $fps = (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $count = Moto3DShotDraft::frameCount((int) ($plan['output']['duration_ms'] ?? 0), $fps);
        $frames = [];

        for ($n = 0; $n < $count; $n++) {
            $t = $n * 1000 / $fps;
            $camera = $compiled === null ? Moto3DCameraCompiler::stateAtFrame($cameraPlan, (float) $n) : self::evaluate($compiled, $t);
            $frames[] = ['frame' => $n, 't_ms' => $t, 'position' => $camera['position'], 'look_at' => $camera['look_at'], 'focal_mm' => $camera['focal_mm']];
        }

        return $frames;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{position: ?list<float>, look_at: ?list<float>, focal_mm: float, focus_m: ?float, aperture: ?float} the camera at a time as camera-rig.js evaluateCamera gives it; null for what only the runtime can place
     */
    public static function cameraAt(array $plan, float $t): array
    {
        $cameraPlan = self::cameraPlan($plan);

        if ($cameraPlan !== null) {
            return array_intersect_key(Moto3DCameraCompiler::stateAt($cameraPlan, $t), ['position' => true, 'look_at' => true, 'focal_mm' => true, 'focus_m' => true, 'aperture' => true]);
        }

        return self::evaluate(self::compile($plan), $t);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return ?array<string, mixed> the compiled camera of a plan of Moto3DShotPlan@1.1.0 (camera.plan, moto-3d-camera-plan-v1), which places the camera of every frame in place of camera.start and camera.functions; null for a plan its functions place
     */
    public static function cameraPlan(array $plan): ?array
    {
        $cameraPlan = $plan['camera']['plan'] ?? null;

        return is_array($cameraPlan) && ($cameraPlan['version'] ?? null) === Moto3DCameraCompiler::FORMAT ? $cameraPlan : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>> camera.plan_missing when the plan is of Moto3DShotPlan@1.1.0 and carries no compiled camera: such a plan is a draft, never one to store, approve, preview or export
     */
    public static function cameraPlanMissing(array $plan): array
    {
        if (! in_array($plan['schema_version'] ?? null, Moto3DShotDraft::CAMERA_PLAN_VERSIONS, true) || self::cameraPlan($plan) !== null) {
            return [];
        }

        return [self::problem($plan, ['code' => 'camera.plan_missing', 'path' => '/camera/plan', 'expected' => ['version' => Moto3DCameraCompiler::FORMAT], 'actual' => null, 'message' => 'Kế hoạch 3D của shot có camera theo kỹ thuật (Moto3DShotPlan '.$plan['schema_version'].') nhưng chưa có camera biên dịch — lập lại kế hoạch 3D.'])];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $cameraPlan  cameraPlan() of it
     * @param  array<string, mixed>  $context  check()
     * @return list<array<string, mixed>> what stops the compiled camera from being the camera of this plan: it does not hold to the schema of the contract it states (Moto3DCameraCompiler::SCHEMA_FILES), it was compiled by another compiler than the current one (camera.source_changed at pins.compiler: an earlier build stays readable and is planned again before it is approved or exported), it was compiled for another frame rate or number of frames than the plan exports, or for another camera intent than the approved shot states (camera.intent_hash, sourceContext()); then the camera is compiled again from the typed camera of the approved shot (sourceContext() camera.source), the bindings the plan pinned (its tracks), the camera catalog it pinned and the seed of the plan — an error of that compile is a problem of the plan (camera.motion_limit, camera.join_incompatible…), and a compiled camera that differs from it in any value is camera.source_changed at the first value that differs, whatever label it carries
     */
    private static function cameraPlanProblems(array $plan, array $cameraPlan, array $context): array
    {
        $problems = [];
        $contract = is_string($cameraPlan['contract'] ?? null) ? $cameraPlan['contract'] : '';
        $schemaFile = Moto3DCameraCompiler::SCHEMA_FILES[$contract] ?? Moto3DCameraCompiler::SCHEMA_FILE;

        foreach (array_slice(Moto3DStructure::schemaErrors($cameraPlan, $schemaFile, Moto3DCameraCompiler::SCHEMA_ID), 0, 5) as $error) {
            $problems[] = self::problem($plan, ['code' => 'camera.plan_invalid', 'path' => '/camera/plan', 'message' => 'Camera biên dịch không đúng schema '.(isset(Moto3DCameraCompiler::SCHEMA_FILES[$contract]) ? $contract : Moto3DCameraCompiler::CONTRACT).': '.$error]);
        }

        $compiler = $cameraPlan['pins']['compiler'] ?? null;

        if ($problems === [] && $compiler !== Moto3DCameraCompiler::VERSION) {
            return [self::problem($plan, ['code' => 'camera.source_changed', 't_ms' => 0, 'frame' => 0, 'path' => '/camera/plan/pins/compiler', 'expected' => ['field' => 'pins.compiler', 'value' => Moto3DCameraCompiler::VERSION], 'actual' => ['value' => $compiler],
                'message' => 'Camera biên dịch bằng bộ biên dịch '.json_encode($compiler).', bản hiện hành là '.Moto3DCameraCompiler::VERSION.' — đây là bản dựng cũ, vẫn đọc được nhưng không dùng để duyệt hay xuất; lập lại kế hoạch 3D.'])];
        }

        $fps = (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $count = Moto3DShotDraft::frameCount((int) ($plan['output']['duration_ms'] ?? 0), $fps);

        if (($cameraPlan['fps'] ?? null) !== $fps || ($cameraPlan['frame_count'] ?? null) !== $count) {
            $problems[] = self::problem($plan, ['code' => 'camera.plan_invalid', 'path' => '/camera/plan/frame_count', 'expected' => ['fps' => $fps, 'frame_count' => $count], 'actual' => ['fps' => $cameraPlan['fps'] ?? null, 'frame_count' => $cameraPlan['frame_count'] ?? null], 'message' => "Camera biên dịch cho ".json_encode($cameraPlan['frame_count'] ?? null).' khung ở '.json_encode($cameraPlan['fps'] ?? null)." fps, kế hoạch xuất {$count} khung ở {$fps} fps — lập lại kế hoạch 3D."]);
        }

        $intent = $context['camera']['intent_hash'] ?? null;
        $pinned = $cameraPlan['pins']['camera_intent_hash'] ?? null;

        if (is_string($intent) && $pinned !== $intent) {
            $problems[] = self::problem($plan, ['code' => 'camera.source_changed', 't_ms' => 0, 'frame' => 0, 'path' => '/camera/plan/pins/camera_intent_hash', 'expected' => ['field' => 'camera.intent_hash', 'value' => $intent], 'actual' => ['value' => $pinned], 'message' => 'Camera biên dịch ghim một ý định quay khác ý định của shot đã duyệt (camera_intent_hash) — đây là bản dựng của kế hoạch shot cũ; lập lại kế hoạch 3D.']);

            return $problems;
        }

        if ($problems !== []) {
            return $problems;
        }

        return self::compiledAgainProblems($plan, $cameraPlan, $context['camera']['source'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $cameraPlan  the compiled camera the plan carries, which holds to its schema
     * @param  mixed  $source  the id, format, timeline and typed camera of the approved shot (sourceContext() camera.source)
     * @return list<array<string, mixed>> cameraPlanProblems() beyond the labels: the camera compiled again from the approved shot and the pinned bindings, and held to the one the plan carries value by value
     */
    private static function compiledAgainProblems(array $plan, array $cameraPlan, mixed $source): array
    {
        if (! is_array($source) || ! MotoShotFilmSource::typedCamera($source)) {
            return [self::problem($plan, ['code' => 'camera.plan_invalid', 'path' => '/camera/plan', 'expected' => ['source' => 'camera có kiểu của shot đã duyệt'], 'actual' => null, 'message' => 'Không có camera nguồn của shot đã duyệt để đối chiếu camera biên dịch — không dùng camera này; lập lại kế hoạch 3D.'])];
        }

        $catalog = MotoPipelineRelease::cameraCatalogOf((array) ($cameraPlan['pins']['camera_catalog'] ?? []));

        if ($catalog === null) {
            return [self::problem($plan, ['code' => 'camera.plan_invalid', 'path' => '/camera/plan/pins/camera_catalog', 'expected' => ['camera_catalog' => 'catalog camera của một bản phát hành'], 'actual' => $cameraPlan['pins']['camera_catalog'] ?? null, 'message' => 'Camera biên dịch ghim một catalog camera không có trong các bản phát hành — lập lại kế hoạch 3D.'])];
        }

        $bindings = [];

        foreach ((array) $cameraPlan['tracks'] as $ref => $track) {
            $bindings[(string) $ref] = ['state' => 'ready', 'track' => (array) ($track['samples'] ?? []), 'radius_m' => $track['radius_m'] ?? null];
        }

        $again = Moto3DCameraCompiler::compile($source, $bindings, $catalog, (int) ($plan['output']['seed'] ?? 0));
        $problems = [];

        foreach ($again['errors'] as $error) {
            $problems[] = self::problem($plan, ['code' => (string) $error['code'], 'path' => '/camera/plan/'.str_replace('.', '/', (string) $error['path']), 'expected' => $error['expected'], 'actual' => $error['actual'],
                'message' => 'Camera '.$error['subject'].' ('.$error['code'].') biên dịch lại từ shot đã duyệt và binding đã ghim không đạt: cần '.json_encode($error['expected'], JSON_UNESCAPED_UNICODE).'; đang có '.json_encode($error['actual'], JSON_UNESCAPED_UNICODE).'.']);
        }

        if ($again['plan'] === null) {
            return $problems;
        }

        $difference = self::difference($again['plan'], $cameraPlan, '');

        if ($difference !== null) {
            $problems[] = self::problem($plan, ['code' => 'camera.source_changed', 'path' => '/camera/plan'.$difference['path'], 'expected' => ['value' => $difference['expected']], 'actual' => ['value' => $difference['actual']],
                'message' => 'Camera biên dịch khác camera biên dịch lại từ shot đã duyệt và binding đã ghim tại /camera/plan'.$difference['path'].' — không dùng camera này; lập lại kế hoạch 3D.']);
        }

        return $problems;
    }

    /**
     * @return ?array{path: string, expected: mixed, actual: mixed} the first value at which two documents differ, null when they hold the same keys and values; numbers are the same within 1e-9 of their size, so an int and the float of the same value are one value
     */
    private static function difference(mixed $expected, mixed $actual, string $path): ?array
    {
        if ((is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual))) {
            return abs((float) $expected - (float) $actual) <= 1e-9 * max(1.0, abs((float) $expected)) ? null : ['path' => $path, 'expected' => $expected, 'actual' => $actual];
        }

        if (is_array($expected) && is_array($actual)) {
            $unmatched = array_diff_key($expected, $actual) + array_diff_key($actual, $expected);

            if ($unmatched !== []) {
                $key = array_key_first($unmatched);

                return ['path' => $path.'/'.$key, 'expected' => $expected[$key] ?? null, 'actual' => $actual[$key] ?? null];
            }

            foreach (array_keys($expected) as $key) {
                $found = self::difference($expected[$key], $actual[$key], $path.'/'.$key);

                if ($found !== null) {
                    return $found;
                }
            }

            return null;
        }

        return $expected === $actual ? null : ['path' => $path, 'expected' => $expected, 'actual' => $actual];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{start: array<string, mixed>, functions: list<array<string, mixed>>, tracks: array<string, array{interpolation: string, keys: list<array{t_ms: int|float, value: mixed}>, index: int}>, seed: int}
     */
    private static function compile(array $plan): array
    {
        $camera = (array) ($plan['camera'] ?? []);
        $start = (array) ($camera['start'] ?? []);
        $functions = [];

        foreach (array_values((array) ($camera['functions'] ?? [])) as $index => $function) {
            $functions[] = ['kind' => (string) $function['kind'], 'start_ms' => (float) $function['start_ms'], 'end_ms' => (float) $function['end_ms'], 'params' => (array) ($function['params'] ?? []), 'segment_id' => $function['segment_id'] ?? null, 'index' => $index];
        }

        usort($functions, static fn (array $a, array $b): int => [$a['start_ms'], $a['index']] <=> [$b['start_ms'], $b['index']]);
        $tracks = [];

        foreach (array_values((array) ($plan['tracks'] ?? [])) as $index => $track) {
            if (($track['target'] ?? null) !== 'camera' || ! in_array($track['property'] ?? null, self::TRACK_PROPERTIES, true)) {
                continue;
            }

            $keys = array_values((array) $track['keys']);
            $order = array_keys($keys);
            usort($order, static fn (int $a, int $b): int => [(float) $keys[$a]['t_ms'], $a] <=> [(float) $keys[$b]['t_ms'], $b]);
            $tracks[(string) $track['property']] = ['interpolation' => (string) $track['interpolation'], 'keys' => array_map(static fn (int $i): array => $keys[$i], $order), 'index' => $index];
        }

        $seed = $plan['output']['seed'] ?? 0;

        return [
            'start' => ['position' => self::floats($start['position'] ?? [3, 1.4, 3]), 'look_at' => self::floats($start['look_at'] ?? [0, 0.6, 0]), 'focal_mm' => (float) ($start['focal_mm'] ?? 35), 'focus_m' => isset($start['focus_m']) ? (float) $start['focus_m'] : null, 'aperture' => isset($start['aperture']) ? (float) $start['aperture'] : null],
            'functions' => $functions,
            'tracks' => $tracks,
            'seed' => is_int($seed) ? $seed : 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $compiled
     * @param  float|int  $upto  the number of functions applied (the state at the start of one)
     * @return array{position: ?list<float>, look_at: ?list<float>, focal_mm: float, focus_m: ?float, aperture: ?float}
     */
    private static function evaluate(array $compiled, float $t, float|int $upto = INF): array
    {
        $position = $compiled['start']['position'];
        $look = $compiled['start']['look_at'];
        $focal = $compiled['start']['focal_mm'];
        $focus = $compiled['start']['focus_m'];
        $aperture = $compiled['start']['aperture'];
        $count = (int) min($upto, count($compiled['functions']));

        for ($i = 0; $i < $count; $i++) {
            $fn = $compiled['functions'][$i];

            if ($t < $fn['start_ms']) {
                continue;
            }

            $p = $fn['params'];
            $u = self::ease(self::progress($t, $fn['start_ms'], $fn['end_ms']), $p['ease'] ?? 'linear');

            switch ($fn['kind']) {
                case 'pan':
                case 'tilt':
                    if (! is_array($p['look_from'] ?? null) || ! is_array($p['look_to'] ?? null)) {
                        break;
                    }

                    $look = $position === null ? null : self::plus($position, self::slerpDirection(self::minus(self::floats($p['look_from']), $position), self::minus(self::floats($p['look_to']), $position), $u));

                    break;
                case 'dolly':
                case 'truck':
                case 'pedestal':
                case 'crane':
                case 'macro_slide':
                    if (! is_array($p['from'] ?? null) || ! is_array($p['to'] ?? null)) {
                        break;
                    }

                    $next = self::lerp(self::floats($p['from']), self::floats($p['to']), $u);

                    if (is_array($p['look_at'] ?? null)) {
                        $look = self::floats($p['look_at']);
                    } else {
                        $before = self::evaluate($compiled, $fn['start_ms'], $i);
                        $look = $before['look_at'] === null || $before['position'] === null ? null : self::plus($next, self::minus($before['look_at'], $before['position']));
                    }

                    $position = $next;

                    break;
                case 'orbit':
                    if (! is_array($p['center'] ?? null)) {
                        break;
                    }

                    $from = (float) ($p['from_deg'] ?? 0);
                    $direction = Moto3DCoordinates::azimuthToDirection($from + ((float) ($p['to_deg'] ?? 0) - $from) * $u);
                    $center = self::floats($p['center']);
                    $radius = Moto3DCoordinates::finite($p['radius_m'] ?? null) ? (float) $p['radius_m'] : ($position === null ? null : self::length(self::minus($position, $center)));
                    $y = Moto3DCoordinates::finite($p['height_m'] ?? null) ? (float) $p['height_m'] : ($position === null ? null : $position[1]);
                    $position = $radius === null || $y === null ? null : [$center[0] + $direction[0] * $radius, $y, $center[2] + $direction[2] * $radius];
                    $look = $center;

                    break;
                case 'tracking':
                case 'follow':
                    if (($p['target'] ?? null) === null || ! is_array($p['offset'] ?? null)) {
                        break;
                    }

                    $position = null;
                    $look = null;

                    break;
                case 'pov':
                    if (($p['rig'] ?? null) === null) {
                        break;
                    }

                    $position = null;
                    $look = null;

                    break;
                case 'rack_focus':
                    if (Moto3DCoordinates::finite($p['from_m'] ?? null) && Moto3DCoordinates::finite($p['to_m'] ?? null)) {
                        $focus = (float) $p['from_m'] + ((float) $p['to_m'] - (float) $p['from_m']) * $u;
                    }

                    break;
                case 'zoom':
                    if (Moto3DCoordinates::finite($p['from_mm'] ?? null) && Moto3DCoordinates::finite($p['to_mm'] ?? null)) {
                        $focal = (float) $p['from_mm'] + ((float) $p['to_mm'] - (float) $p['from_mm']) * $u;
                    }

                    break;
                case 'handheld':
                    if ($t > $fn['end_ms'] || $position === null || $look === null) {
                        break;
                    }

                    [$position, $look] = self::shake($compiled['seed'], $fn, $t, $position, $look);

                    break;
                default:
                    break;
            }
        }

        if ($upto === INF) {
            $tracks = $compiled['tracks'];

            foreach (['position', 'look_at'] as $property) {
                if (isset($tracks[$property])) {
                    $value = self::interpolate($tracks[$property]['keys'], $t, $tracks[$property]['interpolation']);

                    if (is_array($value)) {
                        $property === 'position' ? $position = self::floats($value) : $look = self::floats($value);
                    }
                }
            }

            foreach (['focal_mm', 'focus_m', 'aperture'] as $property) {
                if (isset($tracks[$property])) {
                    $value = self::interpolate($tracks[$property]['keys'], $t, $tracks[$property]['interpolation']);

                    if (Moto3DCoordinates::finite($value)) {
                        match ($property) {
                            'focal_mm' => $focal = (float) $value,
                            'focus_m' => $focus = (float) $value,
                            default => $aperture = (float) $value,
                        };
                    }
                }
            }
        }

        return ['position' => $position, 'look_at' => $look, 'focal_mm' => $focal, 'focus_m' => $focus, 'aperture' => $aperture];
    }

    /**
     * @param  array<string, mixed>  $fn  a handheld function
     * @param  list<float>  $position
     * @param  list<float>  $look
     * @return array{0: list<float>, 1: list<float>} the camera and its look point shaken as camera-rig.js shakes them
     */
    private static function shake(int $seedOfShot, array $fn, float $t, array $position, array $look): array
    {
        $p = $fn['params'];
        $edge = min(150.0, ($fn['end_ms'] - $fn['start_ms']) / 4);
        $w = min(self::ease(self::progress($t, $fn['start_ms'], $fn['start_ms'] + $edge), 'smooth'), 1 - self::ease(self::progress($t, $fn['end_ms'] - $edge, $fn['end_ms']), 'smooth'));
        $amplitude = (Moto3DCoordinates::finite($p['amplitude_m'] ?? null) ? (float) $p['amplitude_m'] : 0.006) * $w;
        $rotation = ((Moto3DCoordinates::finite($p['amplitude_deg'] ?? null) ? (float) $p['amplitude_deg'] : 0.35) * $w * M_PI) / 180;
        $frequency = (float) ($p['frequency_hz'] ?? 0);
        $x = ($t / 1000) * ($frequency != 0.0 ? $frequency : 1.1);
        $seed = self::hash32($seedOfShot, (int) $fn['index']);
        $offset = [self::shakeNoise($seed, 1, $x) * $amplitude, self::shakeNoise($seed, 2, $x) * $amplitude, self::shakeNoise($seed, 3, $x) * $amplitude];
        $view = self::minus($look, $position);
        $distance = self::length($view);
        $flat = [$view[0], 0.0, $view[2]];
        $right = $flat[0] * $flat[0] + $flat[2] * $flat[2] > 1e-12 ? self::normalize(self::cross(self::normalize($flat), [0.0, 1.0, 0.0])) : [-1.0, 0.0, 0.0];
        $side = tan($rotation * self::shakeNoise($seed, 4, $x)) * $distance;
        $lift = tan($rotation * self::shakeNoise($seed, 5, $x)) * $distance;
        $lookOffset = [$right[0] * $side, $right[1] * $side + $lift, $right[2] * $side];

        return [self::plus($position, $offset), self::plus(self::plus($look, $offset), $lookOffset)];
    }

    /** @return int the 32-bit hash of interpolation.js hash32 */
    public static function hash32(int ...$values): int
    {
        $h = 0x811C9DC5;

        foreach ($values as $value) {
            $v = $value & 0xFFFFFFFF;

            for ($k = 0; $k < 4; $k++) {
                $h ^= $v & 0xFF;
                $h = self::imul($h, 0x01000193);
                $v >>= 8;
            }
        }

        $h ^= $h >> 16;
        $h = self::imul($h, 0x85EBCA6B);
        $h ^= $h >> 13;
        $h = self::imul($h, 0xC2B2AE35);
        $h ^= $h >> 16;

        return $h & 0xFFFFFFFF;
    }

    /** @return int the low 32 bits of the product of two unsigned 32-bit numbers (Math.imul >>> 0) */
    private static function imul(int $a, int $b): int
    {
        $a &= 0xFFFFFFFF;
        $b &= 0xFFFFFFFF;

        return ($a * ($b & 0xFFFF) + ((($a * ($b >> 16)) & 0xFFFF) << 16)) & 0xFFFFFFFF;
    }

    /** @return float the two-octave noise of interpolation.js shakeNoise */
    public static function shakeNoise(int $seed, int $channel, float $x): float
    {
        return self::valueNoise($seed, $channel, $x) * 0.7 + self::valueNoise($seed, $channel + 101, $x * 2.13 + 17.0) * 0.3;
    }

    /** @return float the smooth value noise of interpolation.js valueNoise, in [-1, 1] */
    private static function valueNoise(int $seed, int $channel, float $x): float
    {
        $i = (int) floor($x);
        $f = $x - $i;
        $w = $f * $f * $f * ($f * ($f * 6 - 15) + 10);

        return self::lattice($seed, $channel, $i) * (1 - $w) + self::lattice($seed, $channel, $i + 1) * $w;
    }

    /** @return float */
    private static function lattice(int $seed, int $channel, int $lattice): float
    {
        return (self::hash32($seed, $channel, $lattice) / 0xFFFFFFFF) * 2 - 1;
    }

    /**
     * @param  list<array{t_ms: int|float, value: mixed}>  $keys  sorted keys
     * @return mixed the value of interpolation.js interpolateSorted
     */
    private static function interpolate(array $keys, float $t, string $interpolation): mixed
    {
        $n = count($keys);

        if ($n === 0) {
            return null;
        }

        if ($t < (float) $keys[0]['t_ms']) {
            return $keys[0]['value'];
        }

        if ($t >= (float) $keys[$n - 1]['t_ms']) {
            return $keys[$n - 1]['value'];
        }

        $lo = 0;
        $hi = $n - 1;

        while ($hi - $lo > 1) {
            $mid = ($lo + $hi) >> 1;
            (float) $keys[$mid]['t_ms'] <= $t ? $lo = $mid : $hi = $mid;
        }

        $a = $keys[$lo];
        $b = $keys[$lo + 1];
        $numeric = static fn (mixed $value): bool => Moto3DCoordinates::finite($value) || (is_array($value) && array_filter($value, static fn (mixed $item): bool => ! Moto3DCoordinates::finite($item)) === []);

        if ($interpolation === 'step' || ! $numeric($a['value']) || ! $numeric($b['value'])) {
            return $a['value'];
        }

        $dt = (float) $b['t_ms'] - (float) $a['t_ms'];

        if ($dt <= 0) {
            return $b['value'];
        }

        $u = ($t - (float) $a['t_ms']) / $dt;
        $mix = static fn (mixed $x, mixed $y, float $w): mixed => is_array($x) ? array_map(static fn (int|float $v, int|float $z): float => $v + ($z - $v) * $w, $x, $y) : $x + ($y - $x) * $w;

        if ($interpolation === 'smooth') {
            return $mix($a['value'], $b['value'], self::ease($u, 'smooth'));
        }

        if ($interpolation === 'catmull') {
            $m0 = self::tangent($keys, $lo);
            $m1 = self::tangent($keys, $lo + 1);
            $u2 = $u * $u;
            $u3 = $u2 * $u;
            $h = [2 * $u3 - 3 * $u2 + 1, $u3 - 2 * $u2 + $u, -2 * $u3 + 3 * $u2, $u3 - $u2];
            $hermite = static fn (float $p0, float $t0, float $p1, float $t1): float => $h[0] * $p0 + $h[1] * $dt * $t0 + $h[2] * $p1 + $h[3] * $dt * $t1;

            return is_array($a['value'])
                ? array_map(static fn (int $k): float => $hermite((float) $a['value'][$k], (float) $m0[$k], (float) $b['value'][$k], (float) $m1[$k]), array_keys($a['value']))
                : $hermite((float) $a['value'], (float) $m0, (float) $b['value'], (float) $m1);
        }

        return $mix($a['value'], $b['value'], $u);
    }

    /**
     * @param  list<array{t_ms: int|float, value: mixed}>  $keys
     * @return float|list<float> the non-uniform Catmull-Rom tangent of interpolation.js
     */
    private static function tangent(array $keys, int $i): float|array
    {
        $prev = $keys[max(0, $i - 1)];
        $next = $keys[min(count($keys) - 1, $i + 1)];
        $dt = (float) $next['t_ms'] - (float) $prev['t_ms'];

        if ($dt <= 0) {
            return is_array($keys[$i]['value']) ? array_fill(0, count($keys[$i]['value']), 0.0) : 0.0;
        }

        return is_array($next['value'])
            ? array_map(static fn (int|float $v, int|float $w): float => ($v - $w) / $dt, $next['value'], $prev['value'])
            : ((float) $next['value'] - (float) $prev['value']) / $dt;
    }

    /** @return float the progress of interpolation.js: 0 before, 1 after, a zero-length window jumps at its start */
    private static function progress(float $t, float $start, float $end): float
    {
        if ($end <= $start) {
            return $t >= $start ? 1.0 : 0.0;
        }

        return max(0.0, min(1.0, ($t - $start) / ($end - $start)));
    }

    /** @return float linear for "linear", smoothstep for any other easing */
    private static function ease(float $u, mixed $ease): float
    {
        $x = max(0.0, min(1.0, $u));

        return $ease === 'linear' ? $x : $x * $x * (3 - 2 * $x);
    }

    /**
     * The direction from a to b turned at a share of the angle between them (the slerp of camera-rig.js through
     * Quaternion.setFromUnitVectors and Quaternion.slerp), its length lerped.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float>
     */
    private static function slerpDirection(array $a, array $b, float $u): array
    {
        $la = self::length($a);
        $lb = self::length($b);

        if ($la < 1e-9 || $lb < 1e-9) {
            return self::lerp($a, $b, $u);
        }

        $from = [$a[0] / $la, $a[1] / $la, $a[2] / $la];
        $to = [$b[0] / $lb, $b[1] / $lb, $b[2] / $lb];
        $r = $from[0] * $to[0] + $from[1] * $to[1] + $from[2] * $to[2] + 1;

        if ($r < PHP_FLOAT_EPSILON) {
            $q = abs($from[0]) > abs($from[2]) ? [-$from[1], $from[0], 0.0, 0.0] : [0.0, -$from[2], $from[1], 0.0];
        } else {
            $q = [$from[1] * $to[2] - $from[2] * $to[1], $from[2] * $to[0] - $from[0] * $to[2], $from[0] * $to[1] - $from[1] * $to[0], $r];
        }

        $norm = sqrt($q[0] ** 2 + $q[1] ** 2 + $q[2] ** 2 + $q[3] ** 2);
        $q = $norm == 0.0 ? [0.0, 0.0, 0.0, 1.0] : [$q[0] / $norm, $q[1] / $norm, $q[2] / $norm, $q[3] / $norm];
        $q = self::slerpFromIdentity($q, $u);
        $tx = 2 * ($q[1] * $from[2] - $q[2] * $from[1]);
        $ty = 2 * ($q[2] * $from[0] - $q[0] * $from[2]);
        $tz = 2 * ($q[0] * $from[1] - $q[1] * $from[0]);
        $turned = [
            $from[0] + $q[3] * $tx + $q[1] * $tz - $q[2] * $ty,
            $from[1] + $q[3] * $ty + $q[2] * $tx - $q[0] * $tz,
            $from[2] + $q[3] * $tz + $q[0] * $ty - $q[1] * $tx,
        ];
        $scale = $la + ($lb - $la) * $u;

        return [$turned[0] * $scale, $turned[1] * $scale, $turned[2] * $scale];
    }

    /**
     * @param  list<float>  $qb  a unit quaternion [x, y, z, w]
     * @return list<float> Three.js Quaternion.slerp from the identity toward qb
     */
    private static function slerpFromIdentity(array $qb, float $t): array
    {
        if ($t == 0.0) {
            return [0.0, 0.0, 0.0, 1.0];
        }

        if ($t == 1.0) {
            return $qb;
        }

        $cosHalfTheta = $qb[3];
        $q = $qb;

        if ($cosHalfTheta < 0) {
            $q = [-$qb[0], -$qb[1], -$qb[2], -$qb[3]];
            $cosHalfTheta = -$cosHalfTheta;
        }

        if ($cosHalfTheta >= 1.0) {
            return [0.0, 0.0, 0.0, 1.0];
        }

        $sqrSinHalfTheta = 1.0 - $cosHalfTheta * $cosHalfTheta;

        if ($sqrSinHalfTheta <= PHP_FLOAT_EPSILON) {
            $s = 1 - $t;
            $mixed = [$t * $q[0], $t * $q[1], $t * $q[2], $s + $t * $q[3]];
            $norm = sqrt($mixed[0] ** 2 + $mixed[1] ** 2 + $mixed[2] ** 2 + $mixed[3] ** 2);

            return $norm == 0.0 ? [0.0, 0.0, 0.0, 1.0] : [$mixed[0] / $norm, $mixed[1] / $norm, $mixed[2] / $norm, $mixed[3] / $norm];
        }

        $sinHalfTheta = sqrt($sqrSinHalfTheta);
        $halfTheta = atan2($sinHalfTheta, $cosHalfTheta);
        $ratioA = sin((1 - $t) * $halfTheta) / $sinHalfTheta;
        $ratioB = sin($t * $halfTheta) / $sinHalfTheta;

        return [$q[0] * $ratioB, $q[1] * $ratioB, $q[2] * $ratioB, $ratioA + $q[3] * $ratioB];
    }

    /**
     * The allowed space of the camera in the set of a plan, as camera-check.js cameraZone() reads it, with the solid
     * components of the set at their placement and the floor-plan boxes of the vehicle (vehicleFootprints()).
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $model  the manifest of the 3D model; an empty array places no vehicle
     * @return array{floor: ?array<string, mixed>, walls: list<array<string, mixed>>, ceiling_m: ?float, camera_zones: list<array{id: string, min: list<float>, max: list<float>}>, obstacle_zones: list<array{id: string, min: list<float>, max: list<float>}>, components: list<array{ref: string, position: list<float>, size: list<float>, heading_deg: float}>, vehicles: list<array{ref: string, min: list<float>, max: list<float>}>}
     */
    public static function zone(array $plan, array $model = []): array
    {
        $instance = (array) ($plan['environment']['instance'] ?? []);
        $components = array_values(array_filter((array) ($instance['components'] ?? []), static fn (mixed $row): bool => is_array($row) && Moto3DStructure::vec3($row['position'] ?? null) && Moto3DStructure::vec3($row['size'] ?? null)));
        $floorRow = array_values(array_filter($components, static fn (array $row): bool => ($row['type'] ?? null) === 'floor'))[0] ?? null;
        $floor = $floorRow === null ? null : [
            'id' => (string) $floorRow['id'], 'origin' => self::floats($floorRow['position']), 'heading_deg' => (float) ($floorRow['heading_deg'] ?? 0),
            'half' => [(float) $floorRow['size'][0] / 2, (float) $floorRow['size'][2] / 2], 'y' => (float) $floorRow['position'][1],
        ];
        $centre = $floor === null ? [0.0, 0.0, 0.0] : $floor['origin'];
        $walls = [];
        $solids = [];

        foreach ($components as $row) {
            if ($row['type'] === 'wall') {
                $inner = self::localXZ($centre, self::floats($row['position']), (float) ($row['heading_deg'] ?? 0))[1];
                $walls[] = ['id' => (string) $row['id'], 'origin' => self::floats($row['position']), 'heading_deg' => (float) ($row['heading_deg'] ?? 0), 'half_length' => (float) $row['size'][0] / 2, 'half_thickness' => (float) $row['size'][2] / 2, 'inner' => $inner < 0 ? -1 : 1, 'height' => (float) $row['size'][1]];
            } elseif ($row['type'] !== 'floor') {
                $solids[] = ['ref' => 'object:'.$row['id'], 'position' => self::floats($row['position']), 'size' => self::floats($row['size']), 'heading_deg' => (float) ($row['heading_deg'] ?? 0)];
            }
        }

        $height = $instance['parameters']['height_m'] ?? null;
        $rects = static function (mixed $zones): array {
            $out = [];

            foreach (is_array($zones) ? $zones : [] as $zone) {
                $c = $zone['center'] ?? null;
                $s = $zone['size'] ?? null;

                if (is_array($c) && is_array($s) && count($c) === 2 && count($s) === 2 && array_filter([...$c, ...$s], static fn (mixed $v): bool => ! Moto3DCoordinates::finite($v)) === []) {
                    $out[] = ['id' => (string) $zone['id'], 'min' => [$c[0] - $s[0] / 2, $c[1] - $s[1] / 2], 'max' => [$c[0] + $s[0] / 2, $c[1] + $s[1] / 2]];
                }
            }

            return $out;
        };

        return [
            'floor' => $floor,
            'walls' => $walls,
            'ceiling_m' => $walls === [] ? null : (Moto3DCoordinates::finite($height) && $height > 0 ? (float) $height : max(array_column($walls, 'height'))),
            'camera_zones' => $rects($instance['zones']['camera'] ?? []),
            'obstacle_zones' => $rects($instance['zones']['obstacles'] ?? []),
            'components' => $solids,
            'vehicles' => self::vehicleFootprints($plan, $model),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $model  the manifest of the 3D model
     * @return list<array{ref: string, min: list<float>, max: list<float>}> the floor-plan box ([x, z]) of the vehicle (the union of the extents of its present parts, turned by its heading) at vehicle.position, and one per point of vehicle_motion.path as wide as the vehicle turned any way (the heading along a path is the runtime's); none without parts with an extent
     */
    public static function vehicleFootprints(array $plan, array $model): array
    {
        $anchor = (float) ($model['coordinate']['x_anchor_mm'] ?? 0);
        $min = [INF, INF];
        $max = [-INF, -INF];

        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (! is_array($part) || ($part['present'] ?? true) === false || ! is_array($part['extent_mm'] ?? null)) {
                continue;
            }

            $box = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $anchor);
            $min = [min($min[0], $box['min'][0]), min($min[1], $box['min'][2])];
            $max = [max($max[0], $box['max'][0]), max($max[1], $box['max'][2])];
        }

        $position = $plan['vehicle']['position'] ?? null;

        if (! is_finite($min[0]) || ! Moto3DStructure::vec3($position)) {
            return [];
        }

        $heading = (float) ($plan['vehicle']['heading_deg'] ?? 0);
        $corners = [];

        foreach ([[$min[0], $min[1]], [$min[0], $max[1]], [$max[0], $min[1]], [$max[0], $max[1]]] as [$x, $z]) {
            $corners[] = Moto3DCoordinates::rotateByHeading([$x, 0.0, $z], $heading);
        }

        $out = [[
            'ref' => 'vehicle',
            'min' => [(float) $position[0] + min(array_column($corners, 0)), (float) $position[2] + min(array_column($corners, 2))],
            'max' => [(float) $position[0] + max(array_column($corners, 0)), (float) $position[2] + max(array_column($corners, 2))],
        ]];
        $reach = max(array_map(static fn (array $corner): float => hypot($corner[0], $corner[2]), $corners));

        foreach ((array) ($plan['vehicle_motion']['path'] ?? []) as $point) {
            if (Moto3DStructure::vec3($point)) {
                $out[] = ['ref' => 'vehicle', 'min' => [(float) $point[0] - $reach, (float) $point[2] - $reach], 'max' => [(float) $point[0] + $reach, (float) $point[2] + $reach]];
            }
        }

        return $out;
    }

    /**
     * The corridors of free floor that link two camera zones: two zones whose spans overlap along one floor axis and
     * leave a gap along the other face each other across that gap; the corridor is the overlap of their spans across
     * both zones and the gap. It is free when the gap lies on the floor (its corners at least the clearance inside the
     * floor footprint) and no wall, component of the set, obstacle zone or footprint of the vehicle comes within the
     * clearance of the gap (their floor-plan boxes, a turned component by the box around it). Zones that overlap on both
     * axes, or on neither, have no corridor.
     *
     * @param  array<string, mixed>  $zone  zone()
     * @param  float  $clearance  the camera clearance in metres (zone_margin_m of the tolerances entry camera)
     * @return list<array{id: string, zones: list<string>, min: list<float>, max: list<float>, gap: array{min: list<float>, max: list<float>}, free: bool, blocked_by: ?string}>
     */
    public static function corridors(array $zone, float $clearance): array
    {
        $boxOf = static function (array $position, array $size, float $heading): array {
            $a = deg2rad($heading);
            $hx = abs(cos($a)) * $size[0] / 2 + abs(sin($a)) * $size[2] / 2;
            $hz = abs(sin($a)) * $size[0] / 2 + abs(cos($a)) * $size[2] / 2;

            return ['min' => [$position[0] - $hx, $position[2] - $hz], 'max' => [$position[0] + $hx, $position[2] + $hz]];
        };
        $blockers = [];

        foreach ($zone['walls'] as $wall) {
            $blockers[] = ['ref' => $wall['id']] + $boxOf($wall['origin'], [2 * $wall['half_length'], 0.0, 2 * $wall['half_thickness']], $wall['heading_deg']);
        }

        foreach ($zone['components'] as $solid) {
            $blockers[] = ['ref' => $solid['ref']] + $boxOf($solid['position'], $solid['size'], $solid['heading_deg']);
        }

        foreach ($zone['obstacle_zones'] as $rect) {
            $blockers[] = ['ref' => $rect['id'], 'min' => $rect['min'], 'max' => $rect['max']];
        }

        foreach ((array) ($zone['vehicles'] ?? []) as $box) {
            $blockers[] = $box;
        }

        $out = [];
        $cameras = $zone['camera_zones'];

        foreach ($cameras as $i => $a) {
            foreach (array_slice($cameras, $i + 1) as $b) {
                foreach ([0, 1] as $along) {
                    $across = 1 - $along;
                    $from = max($a['min'][$along], $b['min'][$along]);
                    $to = min($a['max'][$along], $b['max'][$along]);
                    [$low, $high] = $a['max'][$across] <= $b['min'][$across] ? [$a, $b] : [$b, $a];

                    if ($to <= $from || $low['max'][$across] >= $high['min'][$across]) {
                        continue;
                    }

                    $gapMin = $along === 0 ? [$from, $low['max'][1]] : [$low['max'][0], $from];
                    $gapMax = $along === 0 ? [$to, $high['min'][1]] : [$high['min'][0], $to];
                    $blocked = null;

                    if ($zone['floor'] !== null) {
                        foreach ([[$gapMin[0], $gapMin[1]], [$gapMin[0], $gapMax[1]], [$gapMax[0], $gapMin[1]], [$gapMax[0], $gapMax[1]]] as [$x, $z]) {
                            [$lx, $lz] = self::localXZ([$x, 0.0, $z], $zone['floor']['origin'], $zone['floor']['heading_deg']);

                            if (min($zone['floor']['half'][0] - abs($lx), $zone['floor']['half'][1] - abs($lz)) < $clearance) {
                                $blocked = $zone['floor']['id'];
                            }
                        }
                    }

                    foreach ($blockers as $box) {
                        $apart = $box['max'][0] + $clearance <= $gapMin[0] || $box['min'][0] - $clearance >= $gapMax[0] || $box['max'][1] + $clearance <= $gapMin[1] || $box['min'][1] - $clearance >= $gapMax[1];

                        if ($blocked === null && ! $apart) {
                            $blocked = $box['ref'];
                        }
                    }

                    $out[] = [
                        'id' => $a['id'].'~'.$b['id'],
                        'zones' => [$a['id'], $b['id']],
                        'min' => $along === 0 ? [$from, $low['min'][1]] : [$low['min'][0], $from],
                        'max' => $along === 0 ? [$to, $high['max'][1]] : [$high['max'][0], $to],
                        'gap' => ['min' => $gapMin, 'max' => $gapMax],
                        'free' => $blocked === null,
                        'blocked_by' => $blocked,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * The frames a camera path crosses between two camera zones through a free corridor (corridors()): a run of
     * consecutive placed frames outside every camera zone that lies inside one free corridor, entered from a frame inside
     * one of its two zones and left into a frame inside the other. A run that starts or ends the path, touches a frame
     * the check cannot place, stays in a corridor that is not free, or comes back into the zone it left is not crossed.
     *
     * @param  list<?list<float>>  $positions  the camera of each frame in order, null where only the runtime places it
     * @param  array<string, mixed>  $zone  zone()
     * @param  float  $clearance  zone_margin_m
     * @param  callable(float): bool  $passes  whether a margin meets zone_margin_m
     * @return array<int, string> the corridor of each crossing frame, by its place in $positions
     */
    public static function corridorFrames(array $positions, array $zone, float $clearance, callable $passes): array
    {
        if (count($zone['camera_zones']) < 2) {
            return [];
        }

        $inside = static fn (array $p, array $rect): float => min($p[0] - $rect['min'][0], $rect['max'][0] - $p[0], $p[2] - $rect['min'][1], $rect['max'][1] - $p[2]);
        $free = array_values(array_filter(self::corridors($zone, $clearance), static fn (array $corridor): bool => $corridor['free']));
        $zonesAt = static function (?array $p) use ($zone, $inside, $passes): ?array {
            if ($p === null) {
                return null;
            }

            $ids = [];

            foreach ($zone['camera_zones'] as $rect) {
                if ($passes($inside($p, $rect))) {
                    $ids[] = $rect['id'];
                }
            }

            return $ids;
        };
        $out = [];
        $count = count($positions);
        $n = 0;

        while ($n < $count) {
            $ids = $zonesAt($positions[$n]);

            if ($ids === null || $ids !== []) {
                $n++;

                continue;
            }

            $end = $n;

            while ($end + 1 < $count && $zonesAt($positions[$end + 1]) === []) {
                $end++;
            }

            $before = $n > 0 ? $zonesAt($positions[$n - 1]) : null;
            $after = $end + 1 < $count ? $zonesAt($positions[$end + 1]) : null;

            foreach ($before !== null && $after !== null ? $free : [] as $corridor) {
                [$a, $b] = $corridor['zones'];
                $joins = (in_array($a, $before, true) && in_array($b, $after, true)) || (in_array($b, $before, true) && in_array($a, $after, true));
                $within = true;

                for ($k = $n; $k <= $end; $k++) {
                    $within = $within && $passes($inside($positions[$k], $corridor));
                }

                if ($joins && $within) {
                    for ($k = $n; $k <= $end; $k++) {
                        $out[$k] = $corridor['id'];
                    }

                    break;
                }
            }

            $n = $end + 1;
        }

        return $out;
    }

    /**
     * @param  list<float>  $position
     * @param  array<string, mixed>  $zone  zone()
     * @return list<array{reason: string, ref: ?string, margin_m: float}> how far inside each boundary of the set the camera stands, negative outside (camera-check.js zoneMargins(), and each component as a solid)
     */
    public static function margins(array $position, array $zone): array
    {
        $out = [];

        if ($zone['floor'] !== null) {
            [$lx, $lz] = self::localXZ($position, $zone['floor']['origin'], $zone['floor']['heading_deg']);
            $out[] = ['reason' => 'floor', 'ref' => $zone['floor']['id'], 'margin_m' => min($zone['floor']['half'][0] - abs($lx), $zone['floor']['half'][1] - abs($lz))];
            $out[] = ['reason' => 'below_floor', 'ref' => $zone['floor']['id'], 'margin_m' => $position[1] - $zone['floor']['y']];
        }

        foreach ($zone['walls'] as $wall) {
            [$lx, $lz] = self::localXZ($position, $wall['origin'], $wall['heading_deg']);

            if (abs($lx) <= $wall['half_length']) {
                $out[] = ['reason' => 'wall', 'ref' => $wall['id'], 'margin_m' => $lz * $wall['inner'] - $wall['half_thickness']];
            }
        }

        if ($zone['ceiling_m'] !== null) {
            $out[] = ['reason' => 'ceiling', 'ref' => null, 'margin_m' => $zone['ceiling_m'] - $position[1]];
        }

        if ($zone['camera_zones'] !== []) {
            $best = max(array_map(static fn (array $rect): float => min($position[0] - $rect['min'][0], $rect['max'][0] - $position[0], $position[2] - $rect['min'][1], $rect['max'][1] - $position[2]), $zone['camera_zones']));
            $out[] = ['reason' => 'camera_zone', 'ref' => implode(',', array_column($zone['camera_zones'], 'id')), 'margin_m' => $best];
        }

        foreach ($zone['obstacle_zones'] as $rect) {
            $out[] = ['reason' => 'obstacle_zone', 'ref' => $rect['id'], 'margin_m' => max($rect['min'][0] - $position[0], $position[0] - $rect['max'][0], $rect['min'][1] - $position[2], $position[2] - $rect['max'][1])];
        }

        foreach ($zone['components'] as $solid) {
            [$lx, $lz] = self::localXZ($position, $solid['position'], $solid['heading_deg']);
            $local = [$lx, $position[1] - $solid['position'][1], $lz];
            $min = [-$solid['size'][0] / 2, 0.0, -$solid['size'][2] / 2];
            $max = [$solid['size'][0] / 2, $solid['size'][1], $solid['size'][2] / 2];
            $inside = $local[0] > $min[0] && $local[0] < $max[0] && $local[1] > $min[1] && $local[1] < $max[1] && $local[2] > $min[2] && $local[2] < $max[2];
            $margin = $inside
                ? -min(array_map(static fn (int $k): float => min($local[$k] - $min[$k], $max[$k] - $local[$k]), [0, 1, 2]))
                : sqrt(array_sum(array_map(static fn (int $k): float => (max($min[$k], min($max[$k], $local[$k])) - $local[$k]) ** 2, [0, 1, 2])));
            $out[] = ['reason' => 'inside', 'ref' => $solid['ref'], 'margin_m' => $margin];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $document  the tolerances document
     * @return list<array<string, mixed>> camera.source_changed: camera.start or a function of an approved segment off the approved numbers
     */
    private static function sourceProblems(array $plan, array $context, array $document): array
    {
        $source = is_array($context['camera'] ?? null) ? $context['camera'] : [];
        $number = static fn (mixed $value): ?float => Moto3DCoordinates::finite($value) ? (float) $value : null;
        $lens = $number($source['lens_mm'] ?? ($context['lens_mm'] ?? null));
        $start = (array) $plan['camera']['start'];
        $copied = static fn (float $a, float $b): bool => Moto3DTolerances::violations('source_number_m', ['diff_m' => abs($a - $b)], $document) !== [];
        $conflicts = [];

        foreach ((array) ($plan['issues'] ?? []) as $issue) {
            if (is_array($issue) && ($issue['kind'] ?? null) === 'conflict') {
                $conflicts = [...$conflicts, ...array_map('strval', (array) ($issue['paths'] ?? []))];
            }
        }

        $named = array_filter($conflicts, static fn (string $path): bool => str_starts_with(ltrim(str_replace('/', '.', $path), '.'), 'camera.start')) !== [];
        $problems = [];
        $changed = function (string $path, string $field, mixed $expected, mixed $actual, string $message, string $severity = 'error') use ($plan, &$problems): void {
            $problems[] = self::problem($plan, ['code' => 'camera.source_changed', 'severity' => $severity, 't_ms' => 0, 'frame' => 0, 'path' => $path, 'expected' => ['field' => $field, 'value' => $expected], 'actual' => ['value' => $actual], 'message' => $message]);
        };
        $kept = $named ? ' (kế hoạch ghi conflict cho camera.start — phải giải quyết ở nguồn trước nghiệm thu)' : '';
        $severity = $named ? 'warning' : 'error';

        if ($lens !== null && $copied((float) $start['focal_mm'], $lens)) {
            $changed('/camera/start/focal_mm', 'lens_mm', $lens, (float) $start['focal_mm'], 'camera.start.focal_mm = '.self::fixed((float) $start['focal_mm'], 3).' mm nhưng shot đã duyệt ghi lens_mm = '.self::fixed($lens, 3).' mm — số nguồn được chép nguyên văn; sửa lens_mm của shot nếu cần ống kính khác, không đổi ở kế hoạch.');
        }

        $height = $number($source['height_m'] ?? null);

        if ($height !== null && abs((float) $start['position'][1] - $height) > Moto3DShotPlanCheck::HEIGHT_SLACK_M) {
            $changed('/camera/start/position', 'height_m', $height, (float) $start['position'][1], 'camera.start đứng cao '.self::fixed((float) $start['position'][1], 3).' m, shot đã duyệt ghi height_m = '.self::fixed($height, 3).' m (lệch tối đa '.Moto3DShotPlanCheck::HEIGHT_SLACK_M.' m)'.$kept.' — camera được kiểm, không tự dời; sửa height_m của shot nếu bối cảnh cần chỗ khác.', $severity);
        }

        $offset = self::minus(self::floats($start['position']), self::floats($start['look_at']));
        $distance = $number($source['distance_m'] ?? null);
        $span = self::length($offset);

        if ($distance !== null && abs($span - $distance) > Moto3DShotPlanCheck::DISTANCE_SLACK_SHARE * $distance) {
            $changed('/camera/start', 'distance_m', $distance, $span, 'camera.start cách điểm nhìn '.self::fixed($span, 3).' m, shot đã duyệt ghi distance_m = '.self::fixed($distance, 3).' m (lệch tối đa '.(Moto3DShotPlanCheck::DISTANCE_SLACK_SHARE * 100).'%)'.$kept.' — sửa distance_m của shot nếu cần, không tự dời camera.', $severity);
        }

        $elevation = $number($source['elevation_deg'] ?? null);
        $azimuth = $number($source['azimuth_deg'] ?? null);
        $flat = hypot($offset[0], $offset[2]);
        $tilt = $flat <= Moto3DShotPlanCheck::SAME && abs($offset[1]) <= Moto3DShotPlanCheck::SAME ? null : rad2deg(atan2($offset[1], $flat));
        $slack = Moto3DShotPlanCheck::ANGLE_SLACK_DEG;

        if ($elevation !== null && ($tilt === null || abs($tilt - $elevation) > $slack)) {
            $changed('/camera/start', 'elevation_deg', $elevation, $tilt, 'camera.start '.($tilt === null ? 'trùng điểm nhìn nên không có góc cao' : 'đứng ở góc cao '.self::fixed($tilt, 1).'°').', shot đã duyệt ghi elevation_deg = '.self::fixed($elevation, 1)."° (lệch tối đa {$slack}°){$kept} — sửa elevation_deg của shot nếu cần, không tự dời camera.", $severity);
        }

        if ($azimuth !== null && ($elevation === null || 90 - abs($elevation) > $slack)) {
            $heading = self::openingHeading($plan);
            $side = $flat <= Moto3DShotPlanCheck::SAME ? null : Moto3DCoordinates::normalizeDeg(Moto3DCoordinates::directionToAzimuth($offset) - $heading);

            if ($side === null || abs(fmod($side - $azimuth + 540.0, 360.0) - 180.0) > $slack) {
                $changed('/camera/start', 'azimuth_deg', $azimuth, $side, 'camera.start '.($side === null ? 'đứng thẳng trên điểm nhìn nên không có phương vị' : 'đứng ở phương vị '.self::fixed($side, 1).'° quanh điểm nhìn tính từ đầu xe').', shot đã duyệt ghi azimuth_deg = '.self::fixed($azimuth, 1)."° (lệch tối đa {$slack}°){$kept} — sửa azimuth_deg của shot nếu cần, không tự dời camera.", $severity);
            }
        }

        $functions = array_values((array) $plan['camera']['functions']);

        foreach ((array) ($context['segments'] ?? []) as $segment) {
            if (! is_array($segment) || ! is_string($segment['id'] ?? null) || ! Moto3DCoordinates::finite($segment['start_ms'] ?? null) || ! Moto3DCoordinates::finite($segment['end_ms'] ?? null)) {
                continue;
            }

            $matched = array_filter($functions, static fn (array $function): bool => ($function['segment_id'] ?? null) === $segment['id']);

            if ($matched === []) {
                $changed('/camera/functions', 'path', $segment['id'], null, "không có hàm camera nào của đoạn {$segment['id']} ({$segment['start_ms']}–{$segment['end_ms']} ms) trong camera.path của shot đã duyệt.");

                continue;
            }

            foreach ($matched as $index => $function) {
                if ($copied((float) $function['start_ms'], (float) $segment['start_ms']) || $copied((float) $function['end_ms'], (float) $segment['end_ms'])) {
                    $changed("/camera/functions/{$index}", 'path', ['start_ms' => $segment['start_ms'], 'end_ms' => $segment['end_ms']], ['start_ms' => $function['start_ms'], 'end_ms' => $function['end_ms']], "hàm camera của đoạn {$segment['id']} chạy {$function['start_ms']}–{$function['end_ms']} ms, camera.path của shot đã duyệt ghi {$segment['start_ms']}–{$segment['end_ms']} ms — thời gian nguồn được chép nguyên văn; sửa thời gian đoạn trong shot nếu cần.");
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $path  path()
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $model  the manifest of the 3D model (the footprint of the vehicle)
     * @return list<array<string, mixed>> camera.zone_exit, one per run of frames that fail one boundary; the frames corridorFrames() lets through are not outside the camera zones
     */
    private static function zoneProblems(array $plan, array $path, array $document, array $model = []): array
    {
        $zone = self::zone($plan, $model);
        $limit = (float) Moto3DTolerances::get('camera')['zone_margin_m'];
        $limit = (float) (($document['camera'] ?? [])['zone_margin_m'] ?? $limit);
        $passes = static fn (float $margin): bool => Moto3DTolerances::violations('camera', ['zone_margin_m' => $margin], $document) === [];
        $linked = self::corridorFrames(array_map(static fn (array $frame): ?array => $frame['position'], $path), $zone, $limit, $passes);
        $runs = [];
        $open = [];
        $index = 0;

        foreach ($path as $frame) {
            if ($frame['position'] === null) {
                $index++;

                continue;
            }

            foreach (self::margins($frame['position'], $zone) as $margin) {
                if ($passes($margin['margin_m']) || ($margin['reason'] === 'camera_zone' && isset($linked[$index]))) {
                    continue;
                }

                $key = $margin['reason'].'|'.$margin['ref'];
                self::addRun($runs, $open, $key, $index, $frame['frame'], -$margin['margin_m'], $margin + ['t_ms' => $frame['t_ms'], 'position' => $frame['position']]);
            }

            $index++;
        }

        $problems = [];

        foreach ($runs as $run) {
            $data = $run['data'];
            $driver = self::driverAt($plan, 'position', self::MOVING_FUNCTIONS, $data['t_ms']);
            $where = self::ZONE_TEXT[$data['reason']].($data['ref'] !== null ? ' '.$data['ref'] : '');
            $fix = in_array($data['reason'], ['camera_zone', 'obstacle_zone'], true)
                ? 'sửa '.self::sourceText($driver).' hoặc vùng của địa điểm đã duyệt'
                : 'sửa '.self::sourceText($driver).($data['reason'] === 'inside' ? ' hoặc vị trí của vật đó trong nguồn' : ' hoặc kích thước địa điểm đã duyệt');
            $problems[] = self::problem($plan, [
                'code' => 'camera.zone_exit',
                ...self::stepAt($plan, $data['t_ms']),
                't_ms' => $data['t_ms'],
                'frame' => $run['first'],
                'path' => $driver['path'],
                'expected' => ['measure' => 'zone_margin_m', 'boundary' => $data['reason'], 'ref' => $data['ref'], 'min_margin_m' => $limit],
                'actual' => ['position' => $data['position'], 'zone_margin_m' => -$run['worst'], 'worst_frame' => $run['worst_frame'], 'frames' => [$run['first'], $run['last']], 'count' => $run['count']],
                'message' => "camera {$where} từ khung {$run['first']} (".self::fixed($data['t_ms'], 0)." ms) tới khung {$run['last']}: ở ".self::show($data['position']).', cách biên '.self::fixed(-$run['worst'], 3).' m (cần ≥ '.self::fixed($limit, 3)." m) — camera được kiểm, không tự dời; {$fix}",
            ]);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $path  path()
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>> camera.speed and camera.jerk on the frames the check places, never on frames a tracking, follow or pov function carries (camera-check.js measures those relative to their target)
     */
    private static function motionProblems(array $plan, array $path, array $document): array
    {
        $fps = (int) ($plan['output']['fps'] ?? Moto3DShotDraft::FPS);
        $compiled = self::compile($plan);
        $count = count($path);
        $carried = static function (int $from, int $to) use ($compiled, $path): bool {
            foreach ($compiled['functions'] as $fn) {
                if (in_array($fn['kind'], self::TARGET_FUNCTIONS, true) && $fn['start_ms'] <= $path[$from]['t_ms'] && $path[$to]['t_ms'] <= $fn['end_ms']) {
                    return true;
                }
            }

            return false;
        };
        $fails = static fn (string $measure, float $value): bool => Moto3DTolerances::violations('camera', [$measure => $value], $document) !== [];
        $runs = [];
        $open = [];

        for ($n = 0; $n < $count; $n++) {
            $here = $path[$n];

            if ($n + 1 < $count && $here['position'] !== null && $path[$n + 1]['position'] !== null && ! $carried($n, $n + 1)) {
                $next = $path[$n + 1];
                $speed = self::length(self::minus($next['position'], $here['position'])) * $fps;

                if ($fails('linear_speed_m_s', $speed)) {
                    self::addRun($runs, $open, 'linear', $n, $n, $speed, ['kind' => 'linear', 't_ms' => $here['t_ms']]);
                }

                if ($here['look_at'] !== null && $next['look_at'] !== null) {
                    $a = self::minus($here['look_at'], $here['position']);
                    $b = self::minus($next['look_at'], $next['position']);
                    $la = self::length($a);
                    $lb = self::length($b);
                    $angular = $la * $la > self::EPS && $lb * $lb > self::EPS ? rad2deg(acos(max(-1.0, min(1.0, ($a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2]) / ($la * $lb))))) * $fps : 0.0;

                    if ($fails('angular_speed_deg_s', $angular)) {
                        self::addRun($runs, $open, 'angular', $n, $n, $angular, ['kind' => 'angular', 't_ms' => $here['t_ms']]);
                    }
                }
            }

            if ($n > 0 && $n + 1 < $count && $path[$n - 1]['position'] !== null && $here['position'] !== null && $path[$n + 1]['position'] !== null && ! $carried($n - 1, $n + 1)) {
                $p0 = $path[$n - 1]['position'];
                $p2 = $path[$n + 1]['position'];
                $accel = self::length([$p2[0] - 2 * $here['position'][0] + $p0[0], $p2[1] - 2 * $here['position'][1] + $p0[1], $p2[2] - 2 * $here['position'][2] + $p0[2]]) * $fps * $fps;

                if ($fails('linear_accel_m_s2', $accel)) {
                    self::addRun($runs, $open, 'accel', $n, $n, $accel, ['kind' => 'accel', 't_ms' => $here['t_ms']]);
                }
            }
        }

        $entry = is_array($document['camera'] ?? null) ? $document['camera'] : Moto3DTolerances::get('camera');
        $problems = [];

        foreach ($runs as $run) {
            $kind = $run['data']['kind'];
            $t = $run['data']['t_ms'];
            $next = min($run['first'] + 1, $count - 1) * 1000 / $fps;
            $driver = $kind === 'angular'
                ? self::driverAt($plan, 'look_at', self::TURNING_FUNCTIONS, $t, $next)
                : self::driverAt($plan, 'position', self::MOVING_FUNCTIONS, $kind === 'accel' ? max($run['first'] - 1, 0) * 1000 / $fps : $t, $next);
            $base = [...self::stepAt($plan, $t), 't_ms' => $t, 'frame' => $run['first'], 'path' => $driver['path']];
            $span = "từ khung {$run['first']} (".self::fixed($t, 0)." ms) tới khung {$run['last']}";
            $fix = 'sửa '.self::sourceText($driver).' hoặc cách nội suy (ease) của hàm camera đó, không tự đổi số camera';
            $frames = ['worst_frame' => $run['worst_frame'], 'frames' => [$run['first'], $run['last']], 'count' => $run['count']];

            $problems[] = match ($kind) {
                'accel' => self::problem($plan, $base + [
                    'code' => 'camera.jerk',
                    'expected' => ['measure' => 'linear_accel_m_s2', 'max_linear_accel_m_s2' => $entry['max_linear_accel_m_s2']],
                    'actual' => ['linear_accel_m_s2' => $run['worst'], 'relative' => null] + $frames,
                    'message' => 'camera đổi tốc độ '.self::fixed($run['worst'], 2).' m/s² (tối đa '.self::fixed((float) $entry['max_linear_accel_m_s2'], 2)." m/s²) {$span} — {$fix}",
                ]),
                'angular' => self::problem($plan, $base + [
                    'code' => 'camera.speed',
                    'expected' => ['measure' => 'angular_speed_deg_s', 'max_angular_speed_deg_s' => $entry['max_angular_speed_deg_s']],
                    'actual' => ['angular_speed_deg_s' => $run['worst']] + $frames,
                    'message' => 'hướng nhìn của camera quay '.self::fixed($run['worst'], 1).'°/s (tối đa '.self::fixed((float) $entry['max_angular_speed_deg_s'], 1)."°/s) {$span} — {$fix}",
                ]),
                default => self::problem($plan, $base + [
                    'code' => 'camera.speed',
                    'expected' => ['measure' => 'linear_speed_m_s', 'max_linear_speed_m_s' => $entry['max_linear_speed_m_s']],
                    'actual' => ['linear_speed_m_s' => $run['worst'], 'relative' => null] + $frames,
                    'message' => 'camera di chuyển '.self::fixed($run['worst'], 2).' m/s (tối đa '.self::fixed((float) $entry['max_linear_speed_m_s'], 2)." m/s) {$span} — {$fix}",
                ]),
            };
        }

        return $problems;
    }

    /**
     * Groups a failing sample into the run of its key (consecutive samples), keeping the worst value.
     *
     * @param  list<array<string, mixed>>  $runs
     * @param  array<string, int>  $open  the index in $runs of the open run of each key
     * @param  array<string, mixed>  $data
     */
    private static function addRun(array &$runs, array &$open, string $key, int $index, int $frame, float $value, array $data): void
    {
        $at = $open[$key] ?? null;

        if ($at !== null && $runs[$at]['index'] === $index - 1) {
            $runs[$at]['index'] = $index;
            $runs[$at]['last'] = $frame;
            $runs[$at]['count']++;

            if ($value > $runs[$at]['worst']) {
                $runs[$at]['worst'] = $value;
                $runs[$at]['worst_frame'] = $frame;
            }

            return;
        }

        $runs[] = ['index' => $index, 'first' => $frame, 'last' => $frame, 'count' => 1, 'worst' => $value, 'worst_frame' => $frame, 'data' => $data];
        $open[$key] = count($runs) - 1;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $kinds
     * @return array{path: string, segment_id: ?string} what places (position) or turns (look_at) the camera at a time or over the frames from t to until, as camera-check.js driverAt(): a camera track of that property, else the last function of the kinds that acts then (handheld only when no other does), else camera.start
     */
    private static function driverAt(array $plan, string $property, array $kinds, float $t, ?float $until = null): array
    {
        $until ??= $t;

        foreach (array_values((array) ($plan['tracks'] ?? [])) as $index => $track) {
            if (($track['target'] ?? null) === 'camera' && ($track['property'] ?? null) === $property) {
                return ['path' => "/tracks/{$index}", 'segment_id' => null];
            }
        }

        $functions = self::compile($plan)['functions'];
        $pick = static function (array $allowed) use ($functions, $t, $until): ?array {
            $found = null;

            foreach ($functions as $fn) {
                if (in_array($fn['kind'], $allowed, true) && $fn['start_ms'] <= $until && ($until > $t ? $fn['end_ms'] >= $t : true)) {
                    $found = $fn;
                }
            }

            return $found;
        };
        $found = $pick(array_values(array_diff($kinds, ['handheld']))) ?? $pick($kinds);

        return $found === null ? ['path' => '/camera/start', 'segment_id' => null] : ['path' => "/camera/functions/{$found['index']}", 'segment_id' => $found['segment_id']];
    }

    /** @param  array{segment_id: ?string}  $driver */
    private static function sourceText(array $driver): string
    {
        return $driver['segment_id'] !== null
            ? "đoạn {$driver['segment_id']} của camera.path trong shot đã duyệt (move, thời gian) hoặc số camera mở đầu (height_m, distance_m, azimuth_deg, elevation_deg, lens_mm)"
            : 'số camera của shot đã duyệt (height_m, distance_m, azimuth_deg, elevation_deg, lens_mm)';
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{step_id: ?string, event_ids: list<string>} the step every action active at a time shares, and the union of their events
     */
    private static function stepAt(array $plan, float $t): array
    {
        $active = array_values(array_filter((array) ($plan['actions'] ?? []), static fn (array $action): bool => $action['start_ms'] <= $t && $t <= $action['end_ms']));
        $ids = array_values(array_unique(array_map(static fn (array $action): string => (string) $action['id'], $active)));
        $events = array_values(array_unique(array_merge([], ...array_map(static fn (array $action): array => array_map('strval', (array) ($action['event_ids'] ?? [])), $active))));
        sort($events);

        return ['step_id' => count($ids) === 1 ? $ids[0] : null, 'event_ids' => $events];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return float the heading of the vehicle at 0 ms as the runtime gives it (Moto3DShotPlanCheck::openingHeading()): the first key of its heading track, else the direction its path leaves in when no position track moves it, else vehicle.heading_deg
     */
    private static function openingHeading(array $plan): float
    {
        $positioned = false;

        foreach ((array) $plan['tracks'] as $track) {
            if ($track['target'] !== 'vehicle') {
                continue;
            }

            $keys = array_values((array) $track['keys']);
            usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);

            if ($track['property'] === 'heading_deg' && Moto3DCoordinates::finite($keys[0]['value'] ?? null)) {
                return (float) $keys[0]['value'];
            }

            $positioned = $positioned || $track['property'] === 'position';
        }

        $path = $plan['vehicle_motion']['path'] ?? null;

        if (is_array($path) && count($path) >= 2 && ! $positioned) {
            $from = Moto3DCurve::point(array_values($path), 0.0);
            $to = Moto3DCurve::point(array_values($path), 0.0001);

            return Moto3DCoordinates::directionToAzimuth([$to[0] - $from[0], 0.0, $to[2] - $from[2]]);
        }

        return (float) ($plan['vehicle']['heading_deg'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed> a problem of CONTRACT §4 for the shot of the plan
     */
    /**
     * The people of the source on the camera numbers: each person the shot lists with a framing or a face to show
     * must be read on at least result.min_frames exported frames where the points of their framing stand in the safe
     * area of the frame (FRAMING_POINTS) and, when the source wants the face visible, the camera stands within
     * FACE_MAX_DEG of the way they face on the floor plan (their root heading as the tracks key it). The camera is never
     * moved for it: a failure names the person and the frames, and the solver turns or places the person.
     *
     * @param  list<array{id: string, framing: ?string, face_visibility: ?string, path: string}>  $people  sourceContext() people
     * @param  list<array{frame: int, t_ms: float, position: ?list<float>, look_at: ?list<float>, focal_mm: float}>  $path
     * @return list<array<string, mixed>> camera.face_hidden and camera.framing_mismatch problems
     */
    private static function peopleProblems(array $plan, array $path, array $people, array $document): array
    {
        $tracks = [];

        foreach ((array) ($plan['tracks'] ?? []) as $track) {
            if (is_array($track) && is_string($track['target'] ?? null) && str_starts_with($track['target'], 'character:')) {
                $tracks[$track['target'].'|'.$track['property']] = $track;
            }
        }

        $initial = array_column(array_values(array_filter((array) ($plan['initial_state']['characters'] ?? []), 'is_array')), null, 'id');
        $needed = (int) ($document['result']['min_frames'] ?? 6);
        $problems = [];

        foreach ($people as $person) {
            $id = (string) $person['id'];
            $start = $initial[$id] ?? null;
            $face = ($person['face_visibility'] ?? null) === 'visible';
            $heights = is_string($person['framing'] ?? null) ? (self::FRAMING_POINTS[$person['framing']] ?? self::FRAMING_POINTS['face']) : ($face ? self::FRAMING_POINTS['face'] : null);

            if ($heights === null || $start === null || ($start['pose'] ?? null) === 'sit_vehicle' || self::mounts($plan, $id)) {
                continue;
            }

            $framed = 0;
            $shown = 0;
            $best = 180.0;

            foreach ($path as $frame) {
                if ($frame['position'] === null || $frame['look_at'] === null) {
                    continue;
                }

                $position = isset($tracks["character:{$id}|position"]) ? self::floats((array) self::interpolate($tracks["character:{$id}|position"]['keys'], (float) $frame['t_ms'], (string) ($tracks["character:{$id}|position"]['interpolation'] ?? 'linear'))) : self::floats($start['position']);
                $heading = isset($tracks["character:{$id}|heading_deg"]) ? (float) self::interpolate($tracks["character:{$id}|heading_deg"]['keys'], (float) $frame['t_ms'], (string) ($tracks["character:{$id}|heading_deg"]['interpolation'] ?? 'linear')) : (float) $start['heading_deg'];
                $inside = true;

                foreach ($heights as $share) {
                    $inside = $inside && self::inSafeArea(self::floats($frame['position']), self::floats($frame['look_at']), [$position[0], $position[1] + $share * self::PERSON_HEIGHT_M, $position[2]], (float) $frame['focal_mm']);
                }

                if (! $inside) {
                    continue;
                }

                $framed++;
                $forward = Moto3DCoordinates::rotateByHeading([0.0, 0.0, 1.0], $heading);
                $toward = [(float) $frame['position'][0] - $position[0], 0.0, (float) $frame['position'][2] - $position[2]];
                $span = hypot($toward[0], $toward[2]);
                $angle = $span < self::EPS ? 0.0 : rad2deg(acos(max(-1.0, min(1.0, ($forward[0] * $toward[0] + $forward[2] * $toward[2]) / $span))));
                $best = min($best, $angle);
                $shown += $angle <= self::FACE_MAX_DEG + self::EPS ? 1 : 0;
            }

            if ($framed < $needed) {
                $problems[] = self::problem($plan, ['code' => 'camera.framing_mismatch', 'path' => $person['path'].'/framing', 't_ms' => 0, 'frame' => 0, 'expected' => ['framing' => $person['framing'], 'min_frames' => $needed, 'points_m' => array_map(static fn (float $share): float => round($share * self::PERSON_HEIGHT_M, 3), $heights)], 'actual' => ['framed_frames' => $framed], 'message' => "{$id}: khung hình nguồn ".((string) ($person['framing'] ?? 'đầu'))." cần đầu".(count($heights) > 1 ? ' và '.($heights[1] < 0.1 ? 'chân' : 'hông') : '')." trong vùng an toàn ở ít nhất {$needed} khung, chỉ có {$framed} — đặt người trong khung camera đã duyệt, không dời camera."]);

                continue;
            }

            if ($face && $shown < $needed) {
                $problems[] = self::problem($plan, ['code' => 'camera.face_hidden', 'path' => $person['path'].'/face_visibility', 't_ms' => 0, 'frame' => 0, 'expected' => ['face_visibility' => 'visible', 'max_angle_deg' => self::FACE_MAX_DEG, 'min_frames' => $needed], 'actual' => ['face_frames' => $shown, 'framed_frames' => $framed, 'least_angle_deg' => round($best, 2)], 'message' => "{$id}: nguồn cần thấy mặt, nhưng camera chỉ ở trong ".self::FACE_MAX_DEG."° hướng mặt của người ở {$shown}/{$framed} khung có người trong khung (cần {$needed}; góc nhỏ nhất ".round($best, 1).'°) — xoay hoặc đặt người cho mặt hướng về camera đã duyệt mà vẫn làm đúng động tác, không dời camera.']);
            }
        }

        return $problems;
    }

    /** @return bool whether a person rides the vehicle in the shot (a mount or a dismount action): the runtime places them with it, so only the render check reads their face and framing */
    private static function mounts(array $plan, string $id): bool
    {
        foreach ((array) ($plan['actions'] ?? []) as $action) {
            if (is_array($action) && ($action['actor'] ?? null) === $id && in_array($action['kind'] ?? null, ['mount', 'dismount'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return bool whether a point shows inside the safe area of the frame of a camera at a position looking at a point (the frame is the output frame with the film gauge on its longer side, as Three.js sets it) */
    private static function inSafeArea(array $camera, array $look, array $point, float $focal): bool
    {
        $forward = self::normalize(self::minus($look, $camera));
        $right = self::normalize([$forward[2], 0.0, -$forward[0]]);
        $up = self::cross($right, $forward);
        $v = self::minus($point, $camera);
        $z = $v[0] * $forward[0] + $v[1] * $forward[1] + $v[2] * $forward[2];

        if ($z <= 1e-6) {
            return false;
        }

        $aspect = Moto3DShotDraft::WIDTH / Moto3DShotDraft::HEIGHT;
        $tanX = 36.0 * min($aspect, 1.0) / 2 / max(1e-6, $focal);
        $tanY = 36.0 / max($aspect, 1.0) / 2 / max(1e-6, $focal);
        $safe = Moto3DShotDraft::SAFE_AREA;

        return abs($v[0] * $right[0] + $v[1] * $right[1] + $v[2] * $right[2]) / $z <= $tanX * $safe['w'] && abs($v[0] * $up[0] + $v[1] * $up[1] + $v[2] * $up[2]) / $z <= $tanY * $safe['h'];
    }

    private static function problem(array $plan, array $fields): array
    {
        return Moto3DExecutionCheck::problem(['severity' => 'error', 'shot_id' => is_string($plan['shot_id'] ?? null) ? $plan['shot_id'] : null, ...$fields]);
    }

    /**
     * @param  list<float>  $point
     * @param  list<float>  $origin
     * @return array{0: float, 1: float} the floor-plan coordinates of a point in the frame of a component (camera-check.js localXZ())
     */
    private static function localXZ(array $point, array $origin, float $headingDeg): array
    {
        $a = $headingDeg * M_PI / 180;
        $dx = $point[0] - $origin[0];
        $dz = $point[2] - $origin[2];

        return [$dx * cos($a) - $dz * sin($a), $dx * sin($a) + $dz * cos($a)];
    }

    /**
     * @param  list<int|float>  $vector
     * @return list<float>
     */
    private static function floats(array $vector): array
    {
        return array_map('floatval', array_values($vector));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float>
     */
    private static function minus(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float>
     */
    private static function plus(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float> Vector3.lerp: a + (b - a) × u
     */
    private static function lerp(array $a, array $b, float $u): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $u, $a[1] + ($b[1] - $a[1]) * $u, $a[2] + ($b[2] - $a[2]) * $u];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float>
     */
    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    /** @param  list<float>  $a */
    private static function length(array $a): float
    {
        return sqrt($a[0] * $a[0] + $a[1] * $a[1] + $a[2] * $a[2]);
    }

    /**
     * @param  list<float>  $a
     * @return list<float>
     */
    private static function normalize(array $a): array
    {
        $length = self::length($a);

        return $length == 0.0 ? [0.0, 0.0, 0.0] : [$a[0] / $length, $a[1] / $length, $a[2] / $length];
    }

    /** @return string a number with a fixed count of decimals, as JS toFixed */
    private static function fixed(float $value, int $digits): string
    {
        return number_format($value, $digits, '.', '');
    }

    /** @param  list<float>  $vector */
    private static function show(array $vector): string
    {
        return '['.implode(', ', array_map(static fn (float $value): string => self::fixed($value, 3), $vector)).']';
    }
}
