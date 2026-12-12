<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The check of a Moto3DShotPlan document: structure only, each violation a problem with the code of its rule and the
 * JSON pointer of what breaks it (the codes are the ones the JS runtime reports). Two entries: problems() is the gate
 * a stored plan passes before a preview or an export (the released schema, the closed list of track targets and
 * properties with their value types and interpolations, references that resolve in the 3D model and the environment
 * instance, attachments in order without a loop, every change of state — a key of a state track, an attachment — at or
 * before the last frame an export renders, a final state the attachments, tracks and motion can reach, a path as
 * long as its speed keys ride, an environment the catalogue still holds); check() adds what only the draft of the
 * approved shot knows (every value code fixed given back unchanged, exactly one action for each actor of each step
 * with the milliseconds and events of the step, a part on the side of the motorcycle the work puts it, a stationary
 * shot that does not move, the engine and the lights on the last frame as the shot ends on them, the approved camera
 * height, distance, azimuth and elevation unless a conflict names them, components that name items of the approved
 * location). Never the wording of a value.
 */
final class Moto3DShotPlanCheck
{
    public const VERSION = 'moto-3d-shot-check-v1';

    /** @var float how far the camera may stand from its approved height, in metres */
    public const HEIGHT_SLACK_M = 0.02;

    /** @var float how far the camera may stand from its approved distance, as a share of it */
    public const DISTANCE_SLACK_SHARE = 0.05;

    /** @var float how far the opening camera may stand from the approved azimuth and from the approved elevation, in degrees */
    public const ANGLE_SLACK_DEG = 2.0;

    /** @var float how far past the end of the path the speed keys may ride, in metres */
    public const PATH_SLACK_M = 0.01;

    /** @var float the share of the path length the sampled length may be off by: none, since Moto3DCurve gives the length the engine gives and a plan the check passes must also pass the engine's own check before export */
    public const PATH_TOLERANCE_SHARE = 0.0;

    /** @var float below it two numbers of a state are the same number */
    public const SAME = 1e-6;

    /** @var float the distance the vehicle must travel before a wheel is seen not to turn, in metres */
    public const ROLL_MIN_M = 0.001;

    /** @var float how far the camera of frame 0 may stand from camera.start, in metres */
    public const OPENING_POSITION_SLACK_M = 0.02;

    /** @var float how far the look of the camera of frame 0 may turn from the look of camera.start, in degrees */
    public const OPENING_ANGLE_SLACK_DEG = 1.0;

    /** @var float how far the focal length of frame 0 may be from the one of camera.start, in millimetres */
    public const OPENING_FOCAL_SLACK_MM = 0.05;

    /** @var list<string> the camera functions that move the camera to a line of their own params */
    public const SLIDE_FUNCTIONS = ['dolly', 'truck', 'pedestal', 'crane', 'macro_slide'];

    /** @var list<string> the camera functions that place the camera on a target or a rig only the runtime can place: this check knows of their frame 0 no more than the offset of a `tracking` */
    public const TARGET_FUNCTIONS = ['tracking', 'follow', 'pov'];

    /** @var array<string, list<string>> the properties a track may drive, by the kind of its target: a closed list */
    public const PAIRS = [
        'vehicle' => ['position', 'heading_deg', 'engine'],
        'part' => ['position', 'rotation_deg', 'visible', 'variant', 'light'],
        'character' => ['position', 'heading_deg', 'visible'],
        'effector' => ['position', 'look_at'],
        'joint' => ['value'],
        'camera' => ['position', 'look_at', 'focal_mm', 'focus_m', 'aperture'],
    ];

    /** @var list<string> the properties whose values are [x, y, z] */
    public const VECTOR_PROPERTIES = ['position', 'rotation_deg', 'look_at'];

    /** @var list<string> the properties that hold a state and change by step only */
    public const STATE_PROPERTIES = ['visible', 'engine', 'light', 'variant'];

    /** @var list<string> the action kinds whose result the engine derives itself (engine on, rider seated or off): one that begins after the last frame shows nothing of it in the exported frames */
    public const SETTLED_ACTION_KINDS = ['start', 'mount', 'dismount'];

    /** @var list<string> the interpolations of a track */
    public const INTERPOLATIONS = ['step', 'linear', 'smooth', 'catmull'];

    /** @var list<string> the easing names of a camera function; none is linear time */
    public const EASINGS = ['linear', 'smooth'];

    /** @var list<string> the action kinds that move the person who does them */
    public const MOVING_ACTIONS = ['walk', 'carry', 'mount', 'ride', 'stop', 'dismount'];

    /**
     * @param  array<string, mixed>  $document  the answer, decoded
     * @param  array{fixed: array<string, mixed>, context: array<string, mixed>, model: array<string, mixed>}  $draft  the draft the answer was asked for, with the parts of the 3D model in use
     * @return array{version: string, ok: bool, errors: list<string>, problems: list<array{code: string, path: string, message: string}>}
     */
    public static function check(array $document, array $draft): array
    {
        $schema = Moto3DStructure::schemaProblems($document, Moto3DShotDraft::schemaFile($document), Moto3DShotDraft::SCHEMA_ID);

        if ($schema !== []) {
            return self::result([...$schema, ...self::tracks($document['tracks'] ?? null, null)]);
        }

        $context = (array) $draft['context'];
        $ids = self::ids($document, (array) $draft['model'], array_map('strval', (array) $context['characters']));
        $ids['unrigged'] = array_values(array_map('strval', (array) ($context['unrigged_wheels'] ?? $ids['unrigged'])));
        $problems = [
            ...Moto3DStructure::fixedProblems($document, (array) $draft['fixed']),
            ...self::contract($document, $ids),
            ...self::source($document, $context, $ids),
        ];

        return self::result(Moto3DRenderPolicy::apply(array_slice($problems, 0, Moto3DStructure::MAX_ERRORS * 2), Moto3DRenderPolicy::of($draft)));
    }

    /**
     * @param  array<string, mixed>  $plan  a plan document, as stored or as about to be played
     * @param  array<string, mixed>  $model  the manifest of the 3D model the plan pins (its parts)
     * @return list<array{code: string, path: string, message: string}> what stops the plan from being previewed or exported; empty when it may play
     */
    public static function problems(array $plan, array $model): array
    {
        $schema = Moto3DStructure::schemaProblems($plan, Moto3DShotDraft::schemaFile($plan), Moto3DShotDraft::SCHEMA_ID);

        if ($schema !== []) {
            return [...$schema, ...self::tracks($plan['tracks'] ?? null, null)];
        }

        $people = array_map(static fn (array $row): string => (string) $row['id'], (array) $plan['initial_state']['characters']);

        return array_slice(self::contract($plan, self::ids($plan, $model, $people)), 0, Moto3DStructure::MAX_ERRORS * 2);
    }

    /**
     * @param  array<string, mixed>  $model  the parts of the 3D model in use, with its vehicle block when the whole manifest is given
     * @param  list<string>  $people  the people of the shot
     * @return array{parts: array<string, array<string, mixed>>, anchors: array<string, true>, joints: array<string, true>, characters: array<string, true>, objects: array<string, true>, unrigged: list<string>} unrigged: the wheels of the model no entry of vehicle.wheels names (Moto3DModelDraft::unriggedWheels()), none when the vehicle block is not given
     */
    private static function ids(array $document, array $model, array $people): array
    {
        $ids = ['parts' => [], 'anchors' => [], 'joints' => [], 'characters' => [], 'objects' => [], 'unrigged' => is_array($model['vehicle'] ?? null) ? Moto3DModelDraft::unriggedWheels($model) : []];

        foreach ((array) ($model['parts'] ?? []) as $part) {
            if (! is_array($part) || ($part['present'] ?? false) !== true) {
                continue;
            }

            $ids['parts'][(string) $part['part_id']] = $part;

            foreach ((array) ($part['anchors'] ?? []) as $anchor) {
                $ids['anchors'][$part['part_id'].'.'.$anchor['id']] = true;
            }

            foreach ((array) ($part['joints'] ?? []) as $joint) {
                $ids['joints'][$part['part_id'].'.'.$joint['id']] = true;
            }
        }

        foreach ($people as $character) {
            $ids['characters'][$character] = true;
        }

        foreach ((array) $document['environment']['instance']['components'] as $component) {
            if (preg_match('/^[A-Z]{2}[0-9]{2,3}$/', (string) $component['id']) === 1) {
                $ids['objects'][(string) $component['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $ids
     * @return ?array{code: string, path: string, message: string} the problem of a reference that names nothing of the model, the shot or the environment instance; null when it resolves
     */
    private static function unknown(string $ref, string $path, array $ids): ?array
    {
        [$kind, $rest] = array_pad(explode(':', $ref, 2), 2, '');
        $person = explode('.', $rest)[0];

        return match (true) {
            in_array($ref, ['vehicle', 'world', 'camera'], true), $kind === 'tool' => null,
            $kind === 'part' => isset($ids['parts'][$rest]) ? null : Moto3DStructure::problem('ref.part_unknown', $path, "{$ref}: mô hình 3D đang dùng không có part {$rest} (hoặc part vắng mặt)."),
            $kind === 'character' => isset($ids['characters'][$rest]) ? null : Moto3DStructure::problem('ref.character_unknown', $path, "{$ref}: {$rest} không phải người của shot."),
            $kind === 'effector', $kind === 'hand' => isset($ids['characters'][$person]) ? null : Moto3DStructure::problem('ref.character_unknown', $path, "{$ref}: {$person} không phải người của shot."),
            $kind === 'object' => isset($ids['objects'][$rest]) ? null : Moto3DStructure::problem('ref.object_unknown', $path, "{$ref}: bối cảnh không có thành phần {$rest}."),
            $kind === 'joint' => isset($ids['joints'][$rest]) ? null : Moto3DStructure::problem('ref.joint_unknown', $path, "{$ref}: mô hình 3D không có khớp {$rest}."),
            default => Moto3DStructure::problem('ref.part_unknown', $path, "{$ref}: không phải một tham chiếu của hợp đồng."),
        };
    }

    /**
     * @param  array<string, mixed>  $required  a requirement of visibility of a plan of REQUIREMENT_VERSIONS
     * @param  array<string, mixed>  $ids
     * @return list<array{code: string, path: string, message: string}> what of the requirement the plan cannot hold: a frame window outside the frames the shot exports or empty, a runtime reference or a part of its region the plan does not have (a mandatory requirement only: one the shot may lack is measured and warned by the camera check), a step it names that the plan does not play, an anchor of a span region the part lacks in the model
     */
    private static function requirement(array $document, array $required, int $index, array $ids): array
    {
        $at = "/composition/required/{$index}";
        $frames = Moto3DShotDraft::frameCount((int) $document['output']['duration_ms'], (int) $document['output']['fps']);
        $problems = [];

        if ((int) $required['from_frame'] >= (int) $required['to_frame_exclusive'] || (int) $required['to_frame_exclusive'] > $frames) {
            $problems[] = Moto3DStructure::problem('time.out_of_range', $at, "khung {$required['from_frame']}–{$required['to_frame_exclusive']} của {$required['id']} phải là khoảng không rỗng trong 0–{$frames} khung của shot.");
        }

        if ((bool) $required['mandatory']) {
            foreach ([is_string($required['runtime_ref'] ?? null) ? [$required['runtime_ref'], "{$at}/runtime_ref"] : null, ...array_map(static fn (int $k, mixed $part): array => [(string) $part, "{$at}/region/parts/{$k}"], array_keys((array) ($required['region']['parts'] ?? [])), (array) ($required['region']['parts'] ?? []))] as $ref) {
                if ($ref !== null) {
                    $problems = [...$problems, ...array_filter([self::unknown($ref[0], $ref[1], $ids)])];
                }
            }
        }

        $steps = array_column((array) $document['actions'], 'id');

        foreach ((array) ($required['region']['step_ids'] ?? []) as $k => $step) {
            if ($steps !== [] && ! in_array($step, $steps, true)) {
                $problems[] = Moto3DStructure::problem('ref.step_unknown', "{$at}/region/step_ids/{$k}", "{$required['id']} nhắm bước {$step} mà kế hoạch không có.");
            }
        }

        if (($required['region']['kind'] ?? null) === 'span' && is_string($required['runtime_ref'] ?? null) && str_starts_with($required['runtime_ref'], 'part:')) {
            foreach ((array) ($required['region']['anchors'] ?? []) as $k => $anchor) {
                if (! isset($ids['anchors'][substr($required['runtime_ref'], 5).'.'.$anchor])) {
                    $problems[] = Moto3DStructure::problem('ref.anchor_unknown', "{$at}/region/anchors/{$k}", "{$required['id']} đo vùng ống của binding {$required['region']['binding_id']} giữa anchor {$anchor} mà model không có cho {$required['runtime_ref']} — không đo được, không thay bằng cả part.");
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $ids
     * @return list<array{code: string, path: string, message: string}> everything of the runtime contract a plan that passes the schema can still break
     */
    private static function contract(array $document, array $ids): array
    {
        $duration = (int) $document['output']['duration_ms'];
        [$attachmentProblems, $reached, $moved] = self::attachments($document, $ids);
        $problems = [
            ...Moto3DStructure::infiniteProblems($document),
            ...self::times($document, $duration),
            ...self::afterLastFrame($document, $duration),
            ...self::tracks($document['tracks'], $ids),
            ...self::contacts((array) $document['actions'], $ids),
            ...$attachmentProblems,
            ...self::states($document, $ids),
            ...self::finalState($document, $ids, $reached, $moved),
            ...self::motion($document, $duration, $ids['unrigged']),
            ...self::opening($document),
            ...Moto3DEnvironmentCatalog::problems((array) $document['environment']),
        ];

        foreach ((array) $document['composition']['required'] as $index => $required) {
            $problems = in_array($document['schema_version'] ?? null, Moto3DShotDraft::REQUIREMENT_VERSIONS, true)
                ? [...$problems, ...self::requirement($document, (array) $required, $index, $ids)]
                : [...$problems, ...array_filter([self::unknown((string) $required['target'], "/composition/required/{$index}/target", $ids)])];
        }

        $seen = array_count_values(array_map(static fn (mixed $required): string => is_array($required) ? (string) ($required['id'] ?? '') : '', (array) $document['composition']['required']));

        foreach (array_keys(array_filter($seen, static fn (int $count, string $id): bool => $id !== '' && $count > 1, ARRAY_FILTER_USE_BOTH)) as $id) {
            $problems[] = Moto3DStructure::problem('plan.requirement_duplicate', '/composition/required', "yêu cầu nhìn thấy {$id} ghi hơn một lần.");
        }

        foreach ((array) $document['camera']['functions'] as $index => $function) {
            $params = (array) ($function['params'] ?? []);

            foreach (['target', 'rig'] as $key) {
                if (is_string($params[$key] ?? null)) {
                    $problems = [...$problems, ...array_filter([self::unknown($params[$key], "/camera/functions/{$index}/params/{$key}", $ids)])];
                }
            }
        }

        return array_values($problems);
    }

    /** @return list<array{code: string, path: string, message: string}> every time of the plan outside the shot, every span that ends before it starts and every list of keys out of time order */
    private static function times(array $document, int $duration): array
    {
        $problems = [];
        $inside = static fn (int|float $ms): bool => $ms >= 0 && $ms <= $duration;
        $rising = static function (array $times, bool $strict): bool {
            for ($i = 1; $i < count($times); $i++) {
                if ($times[$i] < $times[$i - 1] || ($strict && $times[$i] === $times[$i - 1])) {
                    return false;
                }
            }

            return true;
        };
        $keys = static fn (array $list): array => array_map(static fn (array $key): int => (int) $key['t_ms'], $list);

        foreach ((array) $document['tracks'] as $index => $track) {
            $times = $keys((array) $track['keys']);

            if (array_filter($times, static fn (int $ms): bool => ! $inside($ms)) !== []) {
                $problems[] = Moto3DStructure::problem('time.out_of_range', "/tracks/{$index}/keys", "các khoá phải nằm trong 0–{$duration} ms.");
            }

            if (! $rising($times, true)) {
                $problems[] = Moto3DStructure::problem('time.order', "/tracks/{$index}/keys", 'các khoá phải tăng dần và không trùng thời điểm.');
            }
        }

        foreach (['/actions' => (array) $document['actions'], '/camera/functions' => (array) $document['camera']['functions']] as $pointer => $list) {
            foreach ($list as $index => $span) {
                if (! $inside($span['start_ms']) || ! $inside($span['end_ms'])) {
                    $problems[] = Moto3DStructure::problem('time.out_of_range', "{$pointer}/{$index}", "khoảng {$span['start_ms']}–{$span['end_ms']} ms phải nằm trong 0–{$duration} ms.");
                }

                if ($span['start_ms'] > $span['end_ms']) {
                    $problems[] = Moto3DStructure::problem('time.order', "{$pointer}/{$index}", "khoảng {$span['start_ms']}–{$span['end_ms']} ms đi ngược.");
                }
            }
        }

        foreach ((array) $document['composition']['required'] as $index => $span) {
            if (! $inside($span['from_ms']) || ! $inside($span['to_ms'])) {
                $problems[] = Moto3DStructure::problem('time.out_of_range', "/composition/required/{$index}", "khoảng {$span['from_ms']}–{$span['to_ms']} ms phải nằm trong 0–{$duration} ms.");
            }

            if ($span['from_ms'] > $span['to_ms']) {
                $problems[] = Moto3DStructure::problem('time.order', "/composition/required/{$index}", "khoảng {$span['from_ms']}–{$span['to_ms']} ms đi ngược.");
            }
        }

        foreach (['speed_keys', 'lean_keys', 'steer_keys'] as $list) {
            $times = $keys((array) $document['vehicle_motion'][$list]);

            if (array_filter($times, static fn (int $ms): bool => ! $inside($ms)) !== []) {
                $problems[] = Moto3DStructure::problem('time.out_of_range', "/vehicle_motion/{$list}", "các khoá phải nằm trong 0–{$duration} ms.");
            }

            if (! $rising($times, false)) {
                $problems[] = Moto3DStructure::problem('time.order', "/vehicle_motion/{$list}", 'các khoá phải tăng dần.');
            }
        }

        $attached = $keys((array) $document['attachments']);

        if (array_filter($attached, static fn (int $ms): bool => ! $inside($ms)) !== []) {
            $problems[] = Moto3DStructure::problem('time.out_of_range', '/attachments', "các lần gắn/tháo phải nằm trong 0–{$duration} ms.");
        }

        if (! $rising($attached, false)) {
            $problems[] = Moto3DStructure::problem('attachment.order', '/attachments', 'các lần gắn/tháo phải theo thứ tự thời gian.');
        }

        return $problems;
    }

    /** @return list<array{code: string, path: string, message: string}> every change of state the exported frames never show: a key of a state track or an attachment inside the shot but later than the last frame, which is frame count − 1 at (count − 1) × 1000 / fps ms — the instant of the duration is not rendered */
    private static function afterLastFrame(array $document, int $duration): array
    {
        $problems = [];
        $fps = (int) $document['output']['fps'];
        $frame = max(0, Moto3DShotDraft::frameCount($duration, $fps) - 1);
        $last = Moto3DShotDraft::lastFrameMs($duration, $fps);
        $why = "nằm sau khung cuối (khung {$frame} ở ".round($last, 3)." ms; mốc {$duration} ms không được dựng thành khung) nên không hiện trong video — đặt ở ".(int) floor($last).' ms hoặc sớm hơn.';

        foreach ((array) $document['tracks'] as $index => $track) {
            if (! in_array($track['property'], self::STATE_PROPERTIES, true)) {
                continue;
            }

            foreach ((array) $track['keys'] as $keyIndex => $key) {
                if ($key['t_ms'] > $last && $key['t_ms'] <= $duration) {
                    $problems[] = Moto3DStructure::problem('timeline.after_last_frame', "/tracks/{$index}/keys/{$keyIndex}", "khoá {$track['property']} của {$track['target']} ở {$key['t_ms']} ms {$why}");
                }
            }
        }

        foreach (array_values((array) $document['attachments']) as $index => $row) {
            if ($row['t_ms'] > $last && $row['t_ms'] <= $duration) {
                $problems[] = Moto3DStructure::problem('timeline.after_last_frame', "/attachments/{$index}", "lần gắn/tháo {$row['child']} ở {$row['t_ms']} ms {$why}");
            }
        }

        foreach (array_values((array) $document['actions']) as $index => $action) {
            if (in_array($action['kind'], self::SETTLED_ACTION_KINDS, true) && $action['start_ms'] > $last && $action['start_ms'] <= $duration) {
                $problems[] = Moto3DStructure::problem('timeline.after_last_frame', "/actions/{$index}/start_ms", "bước {$action['id']} ({$action['kind']}) bắt đầu ở {$action['start_ms']} ms {$why}");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @param  array<string, array<string, mixed>>  $parts  the parts of the 3D model by id; when given, a key that names a variant its part does not have drives nothing, as in the runtime
     * @return array<string, array{parent: string, variant: ?string, visible: bool}> by part of initial_state, what a frame at that time shows of it apart from where it stands: the parent its attachments give it, the variant and the visibility its step tracks give it, each change taking effect from its t_ms on
     */
    public static function discreteAt(array $document, float $ms, array $parts = []): array
    {
        $states = [];

        foreach ((array) ($document['initial_state']['parts'] ?? []) as $row) {
            $states[(string) $row['part_id']] = ['parent' => (string) $row['parent'], 'variant' => $row['variant'] ?? null, 'visible' => ($row['visible'] ?? true) === true];
        }

        $rows = [];

        foreach (array_values((array) ($document['attachments'] ?? [])) as $index => $row) {
            $rows[] = $row + ['index' => $index];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['t_ms'], $a['index']] <=> [$b['t_ms'], $b['index']]);

        foreach ($rows as $row) {
            $id = substr((string) $row['child'], 5);

            if ($row['t_ms'] <= $ms && str_starts_with((string) $row['child'], 'part:') && isset($states[$id])) {
                $states[$id]['parent'] = (string) $row['parent'];
            }
        }

        foreach ((array) ($document['tracks'] ?? []) as $track) {
            $id = substr((string) $track['target'], 5);

            if (! str_starts_with((string) $track['target'], 'part:') || ! isset($states[$id]) || ! in_array($track['property'], ['variant', 'visible'], true)) {
                continue;
            }

            $keys = array_values((array) $track['keys']);
            usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);
            $variants = isset($parts[$id]) ? array_column((array) ($parts[$id]['variants'] ?? []), 'state_id') : null;

            foreach ($keys as $key) {
                $value = $key['value'] ?? null;
                $fits = $track['property'] === 'visible' ? is_bool($value) : $value === null || (is_string($value) && ($variants === null || in_array($value, $variants, true)));

                if ($key['t_ms'] <= $ms && $fits) {
                    $states[$id][$track['property']] = $value;
                }
            }
        }

        return $states;
    }

    /**
     * @param  mixed  $tracks  the tracks of a plan; read defensively, so the rules of the closed list are named even in a plan the schema refuses
     * @param  ?array<string, mixed>  $ids  null when the references cannot be resolved yet
     * @return list<array{code: string, path: string, message: string}> a pair of target and property outside the closed list, a value of another type than its property takes, an interpolation the property does not take, a second track of one target and property, a target or a variant that does not exist
     */
    private static function tracks(mixed $tracks, ?array $ids): array
    {
        $problems = [];
        $seen = [];

        foreach (is_array($tracks) ? $tracks : [] as $index => $track) {
            if (! is_array($track) || ! is_string($track['target'] ?? null) || ! is_string($track['property'] ?? null)) {
                continue;
            }

            $at = "/tracks/{$index}";
            $target = $track['target'];
            $property = $track['property'];
            $kind = in_array($target, ['vehicle', 'camera'], true) ? $target : explode(':', $target, 2)[0];
            $allowed = self::PAIRS[$kind] ?? [];

            if (! in_array($property, $allowed, true) || ($kind === 'effector' && $property === 'look_at' && ! str_ends_with($target, '.head'))) {
                $problems[] = Moto3DStructure::problem('track.pair_unsupported', "{$at}/property", "{$target} không nhận thuộc tính {$property}".($allowed === [] ? '.' : ' (nhận: '.implode(', ', $allowed).').'));

                continue;
            }

            if (isset($seen[$target.'|'.$property])) {
                $problems[] = Moto3DStructure::problem('track.duplicate', $at, "{$target} đã có một track {$property} — mỗi đích và thuộc tính chỉ một track.");
            }

            $seen[$target.'|'.$property] = true;

            if ($ids !== null && ($problem = self::unknown($target, "{$at}/target", $ids)) !== null) {
                $problems[] = $problem;
            }

            $state = in_array($property, self::STATE_PROPERTIES, true);
            $interpolation = $track['interpolation'] ?? null;

            if (! in_array($interpolation, self::INTERPOLATIONS, true) || ($state && $interpolation !== 'step')) {
                $problems[] = Moto3DStructure::problem('track.interpolation_unsupported', "{$at}/interpolation", $state ? "{$property} là trạng thái, chỉ đổi theo step." : "{$property} nhận nội suy ".implode(', ', self::INTERPOLATIONS).'.');
            }

            $variants = $ids === null || $kind !== 'part' ? null : array_column((array) ($ids['parts'][substr($target, 5)]['variants'] ?? []), 'state_id');

            foreach (is_array($track['keys'] ?? null) ? $track['keys'] : [] as $keyIndex => $key) {
                if (! is_array($key) || ! array_key_exists('value', $key)) {
                    continue;
                }

                $value = $key['value'];
                [$fits, $needs] = match (true) {
                    in_array($property, self::VECTOR_PROPERTIES, true) => [Moto3DStructure::vec3($value), '[x, y, z]'],
                    $property === 'variant' => [$value === null || is_string($value), 'một state_id của biến thể hoặc null'],
                    $state => [is_bool($value), 'true/false'],
                    default => [Moto3DCoordinates::finite($value), 'một số'],
                };

                if (! $fits) {
                    $problems[] = Moto3DStructure::problem('track.value_type', "{$at}/keys/{$keyIndex}/value", "thuộc tính {$property} cần {$needs}.");
                } elseif ($property === 'variant' && is_string($value) && $variants !== null && ! in_array($value, $variants, true)) {
                    $problems[] = Moto3DStructure::problem('ref.variant_unknown', "{$at}/keys/{$keyIndex}/value", "{$target} không có biến thể {$value} trong mô hình 3D".($variants === [] ? '.' : ' (có: '.implode(', ', $variants).').'));
                }
            }
        }

        return $problems;
    }

    /**
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, mixed>  $ids
     * @return list<array{code: string, path: string, message: string}> an action object or a contact that names nothing, a contact outside its action
     */
    private static function contacts(array $actions, array $ids): array
    {
        $problems = [];

        foreach ($actions as $index => $action) {
            if (is_string($action['object'])) {
                $problems = [...$problems, ...array_filter([self::unknown($action['object'], "/actions/{$index}/object", $ids)])];
            }

            foreach ((array) $action['contacts'] as $contactIndex => $contact) {
                $at = "/actions/{$index}/contacts/{$contactIndex}";
                $person = explode('.', (string) $contact['effector'])[0];

                if (! isset($ids['characters'][$person])) {
                    $problems[] = Moto3DStructure::problem('ref.character_unknown', "{$at}/effector", "{$contact['effector']}: {$person} không phải người của shot.");
                }

                if (! isset($ids['anchors'][$contact['anchor']]) && ! isset($ids['objects'][$contact['anchor']])) {
                    $problems[] = Moto3DStructure::problem('ref.anchor_unknown', "{$at}/anchor", "{$contact['anchor']} không phải điểm neo của mô hình hay thành phần của bối cảnh.");
                }

                $release = $contact['release_ms'];

                if ($contact['t_ms'] < $action['start_ms'] || $contact['t_ms'] > $action['end_ms'] || ($release !== null && ($release < $contact['t_ms'] || $release > $action['end_ms']))) {
                    $problems[] = Moto3DStructure::problem('action.contact_time', $at, "chạm lúc {$contact['t_ms']} ms và nhả lúc ".($release ?? '—')." ms phải nằm trong bước {$action['start_ms']}–{$action['end_ms']} ms, nhả sau khi chạm.");
                }
            }
        }

        return array_values($problems);
    }

    /**
     * @param  array<string, mixed>  $ids
     * @return array{0: list<array{code: string, path: string, message: string}>, 1: array<string, string>, 2: array<string, true>} the problems of the attachments, the parent each part has after them, and the parts an attachment moves
     */
    private static function attachments(array $document, array $ids): array
    {
        $problems = [];
        $parents = [];
        $moved = [];
        $seen = [];

        foreach ((array) $document['initial_state']['parts'] as $row) {
            $parents[(string) $row['part_id']] = (string) $row['parent'];
        }

        $rows = [];

        foreach (array_values((array) $document['attachments']) as $index => $row) {
            $rows[] = $row + ['index' => $index];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['t_ms'], $a['index']] <=> [$b['t_ms'], $b['index']]);

        foreach ($rows as $row) {
            $at = "/attachments/{$row['index']}";
            $child = (string) $row['child'];
            $parent = (string) $row['parent'];
            $problems = [...$problems, ...array_filter([self::unknown($child, "{$at}/child", $ids), self::unknown($parent, "{$at}/parent", $ids)])];

            if ($child === $parent) {
                $problems[] = Moto3DStructure::problem('attachment.self', $at, "{$child} không gắn vào chính nó.");

                continue;
            }

            if (isset($seen[$child.'|'.$row['t_ms']])) {
                $problems[] = Moto3DStructure::problem('attachment.duplicate', $at, "{$child} đổi cha hai lần ở cùng {$row['t_ms']} ms.");
            }

            $seen[$child.'|'.$row['t_ms']] = true;

            if (! str_starts_with($child, 'part:')) {
                continue;
            }

            $id = substr($child, 5);
            $above = $parent;

            for ($depth = 0; $depth < 64 && str_starts_with($above, 'part:'); $depth++) {
                if ($above === $child) {
                    $problems[] = Moto3DStructure::problem('attachment.cycle', $at, "{$parent} đang treo dưới {$child} ở {$row['t_ms']} ms — không thể gắn {$child} vào nó.");

                    continue 2;
                }

                $above = $parents[substr($above, 5)] ?? 'vehicle';
            }

            $parents[$id] = $parent;
            $moved[$id] = true;
        }

        return [array_values($problems), $parents, $moved];
    }

    /**
     * @param  array<string, mixed>  $ids
     * @return list<array{code: string, path: string, message: string}> a part of the model without exactly one state at the start or the end, a state on a parent that does not exist, the people of the shot not placed once each, a light or a carried row (initial_state.carried) on a part, a person or a component the shot does not have
     */
    private static function states(array $document, array $ids): array
    {
        $problems = [];

        foreach (['initial_state', 'final_state'] as $moment) {
            $placed = array_map(static fn (array $row): string => (string) $row['part_id'], (array) $document[$moment]['parts']);
            $missing = array_diff(array_keys($ids['parts']), $placed);

            if ($missing !== []) {
                $problems[] = Moto3DStructure::problem('state.part_missing', "/{$moment}/parts", 'mỗi part có mặt trong mô hình phải có đúng một trạng thái (thiếu '.implode(', ', $missing).').');
            }

            if (count($placed) !== count(array_unique($placed))) {
                $problems[] = Moto3DStructure::problem('state.part_duplicate', "/{$moment}/parts", 'mỗi part có mặt trong mô hình phải có đúng một trạng thái (có part ghi hai lần).');
            }

            foreach ((array) $document[$moment]['parts'] as $index => $row) {
                $at = "/{$moment}/parts/{$index}";

                if (! isset($ids['parts'][$row['part_id']])) {
                    $problems[] = Moto3DStructure::problem('ref.part_unknown', "{$at}/part_id", "mô hình 3D đang dùng không có part {$row['part_id']} (hoặc part vắng mặt).");

                    continue;
                }

                if ($row['parent'] === 'part:'.$row['part_id']) {
                    $problems[] = Moto3DStructure::problem('attachment.self', "{$at}/parent", "part {$row['part_id']} không là cha của chính nó.");
                }

                $problems = [...$problems, ...array_filter([self::unknown((string) $row['parent'], "{$at}/parent", $ids)])];

                if (is_string($row['variant']) && ! in_array($row['variant'], array_column((array) ($ids['parts'][$row['part_id']]['variants'] ?? []), 'state_id'), true)) {
                    $problems[] = Moto3DStructure::problem('ref.variant_unknown', "{$at}/variant", "part {$row['part_id']} không có biến thể {$row['variant']} trong mô hình 3D.");
                }
            }

            $people = array_map(static fn (array $row): string => (string) $row['id'], (array) $document[$moment]['characters']);

            if (array_diff(array_keys($ids['characters']), $people) !== [] || array_diff($people, array_map('strval', array_keys($ids['characters']))) !== [] || count($people) !== count(array_unique($people))) {
                $problems[] = Moto3DStructure::problem('state.character_set', "/{$moment}/characters", 'phải có đúng những người của shot ('.implode(', ', array_keys($ids['characters'])).'), mỗi người một lần.');
            }
        }

        foreach ((array) ($document['initial_state']['operating']['lights'] ?? []) as $index => $light) {
            if (! isset($ids['parts'][$light['part_id'] ?? ''])) {
                $problems[] = Moto3DStructure::problem('ref.part_unknown', "/initial_state/operating/lights/{$index}/part_id", 'mô hình 3D đang dùng không có part '.json_encode($light['part_id'] ?? null).' (hoặc part vắng mặt).');
            }
        }

        foreach (['worn', 'held'] as $list) {
            foreach ((array) ($document['initial_state']['carried'][$list] ?? []) as $index => $row) {
                if (! isset($ids['characters'][$row['character'] ?? ''])) {
                    $problems[] = Moto3DStructure::problem('ref.character_unknown', "/initial_state/carried/{$list}/{$index}/character", json_encode($row['character'] ?? null).' không phải người của shot.');
                }
            }
        }

        foreach ((array) ($document['initial_state']['carried']['surfaces'] ?? []) as $index => $row) {
            $target = (string) ($row['target'] ?? '');

            if (str_starts_with($target, 'part:') && ! isset($ids['parts'][substr($target, 5)])) {
                $problems[] = Moto3DStructure::problem('ref.part_unknown', "/initial_state/carried/surfaces/{$index}/target", "mô hình 3D đang dùng không có part {$target} (hoặc part vắng mặt) để mang dấu {$row['id']}.");
            } elseif (str_starts_with($target, 'object:') && ! isset($ids['objects'][substr($target, 7)])) {
                $problems[] = Moto3DStructure::problem('ref.object_unknown', "/initial_state/carried/surfaces/{$index}/target", "bối cảnh không có thành phần {$target} để mang dấu {$row['id']}.");
            }
        }

        return array_values($problems);
    }

    /**
     * @param  array<string, mixed>  $ids
     * @param  array<string, string>  $reached  the parent each part has after the attachments
     * @param  array<string, true>  $moved  the parts an attachment moves
     * @return list<array{code: string, path: string, message: string}> a final state the plan cannot reach: a variant or a visibility other than the one the step tracks leave, a parent other than the one the attachments leave, a position or a rotation that changed with nothing to move the part, a person who changed place with no track or action that moves them. Every change of state lies at or before the last frame (afterLastFrame), so what the plan reaches at the duration is what the last frame shows
     */
    private static function finalState(array $document, array $ids, array $reached, array $moved): array
    {
        $problems = [];
        $initial = array_column((array) $document['initial_state']['parts'], null, 'part_id');
        $shown = self::discreteAt($document, (float) $document['output']['duration_ms'], $ids['parts']);
        $driven = [];

        foreach ((array) $document['tracks'] as $track) {
            $driven[$track['target'].'|'.$track['property']] = true;

            if (str_starts_with((string) $track['target'], 'joint:')) {
                $driven['part:'.explode('.', substr((string) $track['target'], 6))[0].'|joint'] = true;
            }
        }

        $riding = isset($driven['vehicle|position']) || isset($driven['vehicle|heading_deg'])
            || array_filter((array) $document['vehicle_motion']['speed_keys'], static fn (array $key): bool => (float) $key['mps'] > 0) !== [];

        foreach ((array) $document['final_state']['parts'] as $index => $end) {
            $id = (string) $end['part_id'];
            $start = $initial[$id] ?? null;

            if ($start === null || ! isset($ids['parts'][$id])) {
                continue;
            }

            $at = "/final_state/parts/{$index}";
            $now = $shown[$id];
            $variant = array_values(array_filter((array) ($ids['parts'][$id]['variants'] ?? []), static fn (array $row): bool => $row['state_id'] === $now['variant']))[0] ?? null;
            $visible = $now['visible'] && ($variant['visible'] ?? true) !== false;

            if ($now['variant'] !== $end['variant'] && ($end['variant'] === null || in_array($end['variant'], array_column((array) ($ids['parts'][$id]['variants'] ?? []), 'state_id'), true))) {
                $problems[] = Moto3DStructure::problem('state.final_mismatch', "{$at}/variant", "final_state ghi part {$id} ở biến thể ".json_encode($end['variant']).' nhưng các track đưa nó tới '.json_encode($now['variant']).' — cần một track variant đổi nó không muộn hơn khung cuối, hoặc sửa final_state.');
            }

            if ($visible !== $end['visible'] && ($visible === false || $variant === null || array_key_exists('visible', $variant))) {
                $problems[] = Moto3DStructure::problem('state.final_mismatch', "{$at}/visible", "final_state ghi part {$id} ".($end['visible'] ? 'hiện' : 'ẩn').' nhưng các track để nó '.($visible ? 'hiện' : 'ẩn').' — cần một track visible đổi nó không muộn hơn khung cuối, hoặc sửa final_state.');
            }

            if (($reached[$id] ?? $start['parent']) !== $end['parent']) {
                $problems[] = Moto3DStructure::problem('state.final_parent', "{$at}/parent", "sau các lần gắn/tháo của kế hoạch {$id} ở trên ".($reached[$id] ?? $start['parent']).", final_state ghi {$end['parent']} — thêm attachment đổi cha hoặc sửa final_state.");

                continue;
            }

            if (isset($moved[$id])) {
                continue;
            }

            $carried = $riding && ($start['parent'] === 'vehicle' || str_starts_with((string) $start['parent'], 'part:'));

            foreach (['position', 'rotation_deg'] as $field) {
                $from = self::placed($start, $field, $ids['parts'][$id]);
                $to = self::placed($end, $field, $ids['parts'][$id]);

                if ($from === null || $to === null || ! self::differs($from, $to) || isset($driven["part:{$id}|{$field}"]) || isset($driven["part:{$id}|joint"]) || $carried) {
                    continue;
                }

                $problems[] = Moto3DStructure::problem('state.final_unmoved', "{$at}/{$field}", "{$field} cuối của {$id} khác lúc đầu nhưng kế hoạch không có track, attachment hay chuyển động xe nào dời nó.");
            }
        }

        $people = array_column((array) $document['initial_state']['characters'], null, 'id');
        $acting = [];

        foreach ((array) $document['actions'] as $action) {
            if (in_array($action['kind'], self::MOVING_ACTIONS, true)) {
                $acting[(string) $action['actor']] = true;
            }
        }

        foreach ((array) $document['final_state']['characters'] as $index => $end) {
            $id = (string) $end['id'];
            $start = $people[$id] ?? null;

            if ($start === null || ! self::differs((array) $start['position'], (array) $end['position'])) {
                continue;
            }

            $seated = $riding && ($start['pose'] === 'sit_vehicle' || $end['pose'] === 'sit_vehicle');

            if (! isset($driven["character:{$id}|position"]) && ! isset($acting[$id]) && ! $seated) {
                $problems[] = Moto3DStructure::problem('state.character_unmoved', "/final_state/characters/{$index}/position", "vị trí cuối của {$id} khác lúc đầu nhưng không có track position hay hành động di chuyển nào của người đó.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $row  a part state
     * @param  array<string, mixed>  $part  the part in the model
     * @return ?list<float|int> the position or rotation the state gives in the frame of its parent: as written, the rest transform for a part left at rest on the vehicle, null when only the runtime can tell
     */
    private static function placed(array $row, string $field, array $part): ?array
    {
        if (isset($row[$field])) {
            return array_values((array) $row[$field]);
        }

        $rest = $part['transform'][$field] ?? null;

        return $row['parent'] === 'vehicle' && Moto3DStructure::vec3($rest) ? array_values($rest) : null;
    }

    /**
     * @param  list<float|int>  $a
     * @param  list<float|int>  $b
     */
    private static function differs(array $a, array $b): bool
    {
        foreach ($a as $axis => $value) {
            if (abs((float) $value - (float) ($b[$axis] ?? 0)) > self::SAME) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $unrigged  the wheels of the 3D model no entry of vehicle.wheels names
     * @return list<array{code: string, path: string, message: string}> speed keys that ride further than the path is long; a vehicle that travels while a wheel of its model has no rig, so the wheel would slide without turning: at the position track of the vehicle when it has one, else at /vehicle_motion
     */
    private static function motion(array $document, int $duration, array $unrigged = []): array
    {
        $problems = [];
        $path = $document['vehicle_motion']['path'];
        $keys = array_values((array) $document['vehicle_motion']['speed_keys']);
        usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);
        $length = is_array($path) ? Moto3DCurve::length(array_values($path)) : null;
        $distance = Moto3DCurve::distance($keys, (float) $duration);

        if ($length !== null && $distance > $length * (1 + self::PATH_TOLERANCE_SHARE) + self::PATH_SLACK_M) {
            $problems[] = Moto3DStructure::problem('motion.path_too_short', '/vehicle_motion', 'đường đi dài '.round($length, 3).' m nhưng tốc độ cần '.round($distance, 3).' m — kéo dài path hoặc giảm speed_keys.');
        }

        if ($unrigged !== []) {
            [$travelled, $at] = self::travelled($document, $length === null ? $distance : min($distance, $length));

            if ($travelled > self::ROLL_MIN_M) {
                $problems[] = Moto3DStructure::problem('motion.wheel_unrigged', $at, 'xe đi '.round($travelled, 3).' m nhưng bánh '.implode(', ', $unrigged).' của mô hình 3D không có trục quay (vehicle.wheels không ghi bánh này) nên trượt mà không lăn — thiết kế cần điểm axle đủ toạ độ và extent của bánh; dựng lại Mô hình Moto 3D rồi lập lại kế hoạch.');
            }
        }

        return $problems;
    }

    /**
     * @param  float  $ridden  the metres the speed keys cover along the path, or along the heading without one
     * @return array{0: float, 1: string} how far the plan moves the vehicle and the JSON pointer of what moves it: the length of the line through the keys of its position track, which replaces the path and the speed keys, else the metres ridden
     */
    private static function travelled(array $document, float $ridden): array
    {
        foreach (array_values((array) $document['tracks']) as $index => $track) {
            if ($track['target'] !== 'vehicle' || $track['property'] !== 'position') {
                continue;
            }

            $keys = array_values(array_filter((array) $track['keys'], static fn (mixed $key): bool => is_array($key) && Moto3DStructure::vec3($key['value'] ?? null)));
            usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);
            $sum = 0.0;

            for ($i = 1; $i < count($keys); $i++) {
                $sum += self::span(array_values($keys[$i]['value']), array_values($keys[$i - 1]['value']));
            }

            return [$sum, "/tracks/{$index}"];
        }

        return [$ridden, '/vehicle_motion'];
    }

    /**
     * @param  list<float|int>  $a
     * @param  list<float|int>  $b
     * @return float the distance between two points
     */
    private static function span(array $a, array $b): float
    {
        return sqrt(((float) $a[0] - (float) $b[0]) ** 2 + ((float) $a[1] - (float) $b[1]) ** 2 + ((float) $a[2] - (float) $b[2]) ** 2);
    }

    /**
     * The camera of frame 0 as the runtime renders it (camera-rig.js evaluateCamera at 0 ms): camera.start, then every
     * camera function that starts at 0 ms in the order of the list — at its `from` end, or at its `to` end when it also
     * ends at 0 ms — then the first key of each camera track, which a track holds from 0 ms on wherever that key lies.
     * static, rack_focus and handheld change nothing of it at 0 ms. A function that places the camera on a target or a
     * rig (TARGET_FUNCTIONS) leaves the position and the look point unknown to this check; of a `tracking` the line from
     * the camera to its look point is still known: minus its offset.
     *
     * @param  array<string, mixed>  $document  a plan the schema accepts
     * @return array{position: ?list<float>, view: ?list<float>, focal_mm: float, by: list<string>} where the camera stands, the line from it to the point it looks at, its focal length, and the JSON pointers of the functions and tracks that set one of them; null for what only the runtime can tell
     */
    public static function openingCamera(array $document): array
    {
        $floats = static fn (array $vector): array => array_map('floatval', array_values($vector));
        $minus = static fn (array $a, array $b): array => [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
        $plus = static fn (array $a, array $b): array => [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
        $start = (array) $document['camera']['start'];
        $position = $floats($start['position']);
        $look = $floats($start['look_at']);
        $view = $minus($look, $position);
        $focal = (float) $start['focal_mm'];
        $by = [];
        $functions = [];

        foreach (array_values((array) $document['camera']['functions']) as $index => $function) {
            $functions[] = $function + ['index' => $index];
        }

        usort($functions, static fn (array $a, array $b): int => [$a['start_ms'], $a['index']] <=> [$b['start_ms'], $b['index']]);

        foreach ($functions as $function) {
            if ($function['start_ms'] > 0) {
                continue;
            }

            $params = (array) $function['params'];
            $ended = $function['end_ms'] <= $function['start_ms'];
            $kind = (string) $function['kind'];
            $acts = true;

            if (in_array($kind, ['pan', 'tilt'], true)) {
                $look = $floats($ended ? $params['look_to'] : $params['look_from']);
                $view = $position === null ? null : $minus($look, $position);
            } elseif (in_array($kind, self::SLIDE_FUNCTIONS, true)) {
                $position = $floats($ended ? $params['to'] : $params['from']);
                $look = is_array($params['look_at'] ?? null) ? $floats($params['look_at']) : ($view === null ? null : $plus($position, $view));
                $view = $look === null ? null : $minus($look, $position);
            } elseif ($kind === 'orbit') {
                $direction = Moto3DCoordinates::azimuthToDirection((float) ($ended ? $params['to_deg'] : $params['from_deg']));
                $look = $floats($params['center']);
                $position = [$look[0] + $direction[0] * (float) $params['radius_m'], (float) $params['height_m'], $look[2] + $direction[2] * (float) $params['radius_m']];
                $view = $minus($look, $position);
            } elseif (in_array($kind, self::TARGET_FUNCTIONS, true)) {
                $position = null;
                $look = null;
                $view = $kind === 'tracking' ? array_map(static fn (float $value): float => -$value, $floats($params['offset'])) : null;
            } elseif ($kind === 'zoom') {
                $focal = (float) ($ended ? $params['to_mm'] : $params['from_mm']);
            } else {
                $acts = false;
            }

            if ($acts) {
                $by[] = "/camera/functions/{$function['index']}";
            }
        }

        foreach (array_values((array) $document['tracks']) as $index => $track) {
            if ($track['target'] !== 'camera' || ! in_array($track['property'], ['position', 'look_at', 'focal_mm'], true)) {
                continue;
            }

            $keys = array_values((array) $track['keys']);
            usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);
            $value = $keys[0]['value'] ?? null;

            if ($track['property'] === 'focal_mm' ? ! Moto3DCoordinates::finite($value) : ! Moto3DStructure::vec3($value)) {
                continue;
            }

            if ($track['property'] === 'focal_mm') {
                $focal = (float) $value;
            } elseif ($track['property'] === 'position') {
                $position = $floats($value);
                $view = $look === null ? null : $minus($look, $position);
            } else {
                $look = $floats($value);
                $view = $position === null ? null : $minus($look, $position);
            }

            $by[] = "/tracks/{$index}";
        }

        return ['position' => $position, 'view' => $view, 'focal_mm' => $focal, 'by' => $by];
    }

    /**
     * @param  array<string, mixed>  $document  a plan the schema accepts
     * @return list<array{code: string, path: string, message: string}> a camera function that starts at 0 ms or a camera track that renders frame 0 elsewhere than camera.start (openingCamera()): the position at /camera/start/position, the direction of the look at /camera/start/look_at, the focal length at /camera/start/focal_mm. The height, distance, azimuth and elevation of the approved shot are held on camera.start, so frame 0 must be that camera
     */
    private static function opening(array $document): array
    {
        $shown = self::openingCamera($document);

        if ($shown['by'] === []) {
            return [];
        }

        $problems = [];
        $start = (array) $document['camera']['start'];
        $position = array_map('floatval', array_values($start['position']));
        $look = array_map('floatval', array_values($start['look_at']));
        $view = [$look[0] - $position[0], $look[1] - $position[1], $look[2] - $position[2]];
        $by = implode(', ', $shown['by']);
        $fix = 'khung đầu phải đúng camera.start, nơi giữ các số camera đã duyệt — cho hàm/track đó mở đầu đúng tại camera.start, hoặc sửa camera.start.';
        $show = static fn (array $vector): string => '['.implode(', ', array_map(static fn (float $value): string => (string) round($value, 3), $vector)).']';

        if ($shown['position'] !== null && ($off = self::span($shown['position'], $position)) > self::OPENING_POSITION_SLACK_M) {
            $problems[] = Moto3DStructure::problem('camera.start_overridden', '/camera/start/position', 'khung 0 dựng camera ở '.$show($shown['position'])." (do {$by} tác động từ 0 ms), camera.start ghi ".$show($position).' — lệch '.round($off, 3).' m (cho phép '.self::OPENING_POSITION_SLACK_M." m); {$fix}");
        }

        $lengths = [self::span($view, [0.0, 0.0, 0.0]), $shown['view'] === null ? 0.0 : self::span($shown['view'], [0.0, 0.0, 0.0])];

        if ($shown['view'] !== null && $lengths[0] > self::SAME && $lengths[1] > self::SAME) {
            $cosine = ($view[0] * $shown['view'][0] + $view[1] * $shown['view'][1] + $view[2] * $shown['view'][2]) / ($lengths[0] * $lengths[1]);
            $angle = rad2deg(acos(max(-1.0, min(1.0, $cosine))));

            if ($angle > self::OPENING_ANGLE_SLACK_DEG) {
                $problems[] = Moto3DStructure::problem('camera.start_overridden', '/camera/start/look_at', 'khung 0 camera nhìn lệch '.round($angle, 1)."° so với hướng từ camera.start.position tới camera.start.look_at (do {$by} tác động từ 0 ms; cho phép ".self::OPENING_ANGLE_SLACK_DEG."°); {$fix}");
            }
        }

        if (abs($shown['focal_mm'] - (float) $start['focal_mm']) > self::OPENING_FOCAL_SLACK_MM) {
            $problems[] = Moto3DStructure::problem('camera.start_overridden', '/camera/start/focal_mm', 'khung 0 dựng với tiêu cự '.round($shown['focal_mm'], 2)." mm (do {$by} tác động từ 0 ms), camera.start ghi ".round((float) $start['focal_mm'], 2)." mm; {$fix}");
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $context  what the draft read from the approved shot
     * @param  array<string, mixed>  $ids
     * @return list<array{code: string, path: string, message: string}> what contradicts the approved sources of the shot
     */
    private static function source(array $document, array $context, array $ids): array
    {
        $problems = [];
        $actions = array_values((array) $document['actions']);
        $steps = array_column((array) $context['steps'], null, 'id');
        $done = [];

        foreach ($actions as $action) {
            $done[$action['id'].'|'.$action['actor']] = true;
        }

        foreach ($steps as $id => $step) {
            foreach (self::actors($step) as $actor) {
                if (! isset($done[$id.'|'.$actor])) {
                    $problems[] = Moto3DStructure::problem('action.step_missing', '/actions', "thiếu hành động của {$actor} cho bước {$id} ({$step['start_ms']}–{$step['end_ms']} ms) của shot — mỗi người làm bước có đúng một hành động.");
                }
            }
        }

        $seen = [];

        foreach ($actions as $index => $action) {
            $step = $steps[$action['id']] ?? null;

            if ($step === null) {
                $problems[] = Moto3DStructure::problem('ref.step_unknown', "/actions/{$index}/id", "bước {$action['id']} không có trong action timeline của shot.");

                continue;
            }

            if (isset($seen[$action['id'].'|'.$action['actor']])) {
                $problems[] = Moto3DStructure::problem('action.step_duplicate', "/actions/{$index}", "{$action['actor']} đã có một hành động cho bước {$action['id']} — mỗi người làm bước có đúng một hành động.");
            }

            $seen[$action['id'].'|'.$action['actor']] = true;

            if ((int) $action['start_ms'] !== $step['start_ms'] || (int) $action['end_ms'] !== $step['end_ms'] || array_values((array) $action['event_ids']) !== $step['event_ids']) {
                $problems[] = Moto3DStructure::problem('action.step_changed', "/actions/{$index}", "bước {$action['id']} phải giữ {$step['start_ms']}–{$step['end_ms']} ms và sự kiện ".implode(', ', $step['event_ids']).'.');
            }

            if ($action['actor'] !== 'vehicle' && ! in_array($action['actor'], $step['actor_ids'], true)) {
                $problems[] = Moto3DStructure::problem('action.actor_invalid', "/actions/{$index}/actor", "{$action['actor']} không phải người làm bước {$action['id']} (".implode(', ', $step['actor_ids']).').');
            }
        }

        $parents = array_column(array_values(array_filter((array) $document['initial_state']['parts'], 'is_array')), 'parent', 'part_id');

        foreach ((array) $document['initial_state']['parts'] as $index => $row) {
            $root = (string) $row['parent'];
            $walked = [];

            while (str_starts_with($root, 'part:') && isset($parents[substr($root, 5)]) && ! isset($walked[$root])) {
                $walked[$root] = true;
                $root = (string) $parents[substr($root, 5)];
            }

            $onVehicle = $root === 'vehicle' || str_starts_with($root, 'part:');

            if (in_array($row['part_id'], (array) $context['off_vehicle'], true) && $onVehicle && $row['visible'] === true) {
                $problems[] = Moto3DStructure::problem('state.location_contradiction', "/initial_state/parts/{$index}/parent", "công việc của shot giữ {$row['part_id']} ngoài xe ở khung đầu — cha không thể là xe.");
            }

            if (in_array($row['part_id'], (array) $context['on_vehicle'], true) && ! $onVehicle) {
                $problems[] = Moto3DStructure::problem('state.location_contradiction', "/initial_state/parts/{$index}/parent", "nguồn của shot đặt {$row['part_id']} trên xe ở khung đầu — cha phải là vehicle hoặc một part.");
            }
        }

        if (($context['stationary'] ?? false) === true) {
            $moving = array_filter((array) $document['vehicle_motion']['speed_keys'], static fn (array $key): bool => (float) $key['mps'] > 0);

            if ($document['vehicle_motion']['path'] !== null || $moving !== []) {
                $problems[] = Moto3DStructure::problem('motion.stationary', '/vehicle_motion', 'shot đứng yên (vehicle_motion stationary ở đầu và cuối) — không có đường đi và tốc độ phải bằng 0.');
            }
        }

        return [
            ...$problems,
            ...self::operating($document, $context),
            ...self::camera($document, $context),
            ...Moto3DEnvironmentCatalog::sourceProblems((array) $document['environment'], (array) ($context['environment'] ?? []) + ['objects' => [], 'architecture' => []]),
        ];
    }

    /**
     * @param  array<string, mixed>  $step  a step of the approved action timeline, as the draft keeps it
     * @return list<string> who must have an action of the step: each person it names, the vehicle when it names none
     */
    private static function actors(array $step): array
    {
        $people = array_values(array_unique(array_filter(array_map('strval', (array) ($step['actor_ids'] ?? [])), static fn (string $id): bool => preg_match('/^CH[0-9]{2}$/', $id) === 1)));

        return $people === [] ? ['vehicle'] : $people;
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @return array{engine: bool, lights: array<string, bool>} what a frame at that time shows of the engine and of every part with a light, as the runtime derives it (timeline-evaluator.js engineOn, settledAt and the light of a part): the engine from initial_state.operating.engine and the boolean keys of the engine track of the vehicle, or, in a plan without that track, on from the instant a `start` action settles (its end, or the last frame when it has begun by then and ends later); a light from initial_state.operating.lights (a part not listed there is off) and the boolean keys of its light track
     */
    public static function operatingAt(array $document, float $ms): array
    {
        $initial = [];

        foreach ((array) ($document['initial_state']['operating']['lights'] ?? []) as $row) {
            $initial[(string) $row['part_id']] = ($row['on'] ?? false) === true;
        }

        $lights = $initial;

        foreach ((array) ($document['tracks'] ?? []) as $track) {
            if ($track['property'] === 'light' && str_starts_with((string) $track['target'], 'part:')) {
                $id = substr((string) $track['target'], 5);
                $lights[$id] = self::stateAt((array) $track['keys'], $ms, $initial[$id] ?? false);
            }
        }

        ksort($lights);

        return ['engine' => self::engineAt($document, $ms)[0], 'lights' => $lights];
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @return array{0: bool, 1: ?string} whether the engine runs at that time, and the JSON pointer of what decides it: the engine track, the `start` action that turned it on, null when it is the state the shot opens in
     */
    private static function engineAt(array $document, float $ms): array
    {
        $on = ($document['initial_state']['operating']['engine'] ?? 'off') === 'on';
        $decided = null;

        foreach (array_values((array) ($document['tracks'] ?? [])) as $index => $track) {
            if ($track['target'] === 'vehicle' && $track['property'] === 'engine') {
                $decided = [self::stateAt((array) $track['keys'], $ms, $on), "/tracks/{$index}"];
            }
        }

        if ($decided !== null) {
            return $decided;
        }

        $last = Moto3DShotDraft::lastFrameMs((int) ($document['output']['duration_ms'] ?? 0), (int) ($document['output']['fps'] ?? Moto3DShotDraft::FPS));
        $by = null;

        foreach (array_values((array) ($document['actions'] ?? [])) as $index => $action) {
            if ($action['kind'] !== 'start') {
                continue;
            }

            $settled = $action['start_ms'] > $last ? $action['end_ms'] : min($action['end_ms'], $last);

            if ($settled <= $ms && ! $on) {
                $on = true;
                $by = "/actions/{$index}";
            }
        }

        return [$on, $by];
    }

    /**
     * @param  list<array{t_ms: int|float, value: mixed}>  $keys  the keys of a true/false state track
     * @return bool the state at a time: the value of the last boolean key at or before it, the initial value before the first
     */
    private static function stateAt(array $keys, float $ms, bool $initial): bool
    {
        $keys = array_values(array_filter($keys, static fn (mixed $key): bool => is_array($key) && is_bool($key['value'] ?? null)));
        usort($keys, static fn (array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);
        $value = $initial;

        foreach ($keys as $key) {
            if ($key['t_ms'] <= $ms) {
                $value = $key['value'];
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $context  what the draft read from the approved shot
     * @return list<array{code: string, path: string, message: string}> the engine or a light that the last frame shows in another state than the approved shot ends in (operating_end): each problem at the track that leaves it there, at the `start` action that started an engine the shot ends with off, at /tracks when no track drives it. An end state the shot does not give (no engine, an engine neither off nor running, a light it does not list) is not compared
     */
    private static function operating(array $document, array $context): array
    {
        $end = $context['operating_end'] ?? null;

        if (! is_array($end)) {
            return [];
        }

        $problems = [];
        $duration = (int) $document['output']['duration_ms'];
        $fps = (int) $document['output']['fps'];
        $last = Moto3DShotDraft::lastFrameMs($duration, $fps);
        $frame = 'khung cuối (khung '.max(0, Moto3DShotDraft::frameCount($duration, $fps) - 1).' ở '.round($last, 3).' ms)';
        $by = (int) floor($last);
        $shown = self::operatingAt($document, $last);
        $wanted = ['on' => true, 'off' => false][$end['engine'] ?? ''] ?? null;

        if ($wanted !== null && $shown['engine'] !== $wanted) {
            $decider = self::engineAt($document, $last)[1];
            $problems[] = Moto3DStructure::problem('state.operating_mismatch', $decider ?? '/tracks', $wanted
                ? "shot kết thúc với động cơ chạy (operating_end) nhưng ở {$frame} kế hoạch để động cơ tắt — cần track engine của vehicle bật nó, hoặc một hành động start, không muộn hơn {$by} ms."
                : "shot kết thúc với động cơ tắt (operating_end) nhưng ở {$frame} kế hoạch để động cơ chạy — ".($decider !== null && str_starts_with($decider, '/actions') ? 'hành động start này bật nó; ' : '')."cần track engine của vehicle tắt nó không muộn hơn {$by} ms.");
        }

        $tracks = [];

        foreach (array_values((array) $document['tracks']) as $index => $track) {
            if ($track['property'] === 'light') {
                $tracks[(string) $track['target']] = $index;
            }
        }

        foreach ((array) ($end['lights'] ?? []) as $light) {
            $part = (string) $light['part_id'];
            $on = ($light['on'] ?? false) === true;

            if (($shown['lights'][$part] ?? false) !== $on) {
                $problems[] = Moto3DStructure::problem('state.operating_mismatch', isset($tracks["part:{$part}"]) ? '/tracks/'.$tracks["part:{$part}"] : '/tracks', "shot kết thúc với đèn của {$part} ".($on ? 'bật' : 'tắt')." (operating_end) nhưng ở {$frame} kế hoạch để nó ".($on ? 'tắt' : 'bật')." — cần track light của part:{$part} đổi nó không muộn hơn {$by} ms.");
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @param  array<string, mixed>  $context  the draft context; native_source is the typed shot a film shot was adapted from
     * @return ?list<float> the target_ref of a compiled typed camera on the first frame, as its camera plan tracks it; null for any other camera
     */
    private static function openingTarget(array $document, array $context): ?array
    {
        $ref = $context['native_source']['camera']['target_ref'] ?? null;
        $samples = is_string($ref) && is_array($document['camera']['plan'] ?? null) ? ($document['camera']['plan']['tracks'][$ref]['samples'] ?? null) : null;
        $position = is_array($samples) && is_array($samples[0] ?? null) ? ($samples[0]['position'] ?? null) : null;

        return is_array($position) && count($position) === 3 ? array_map('floatval', array_values($position)) : null;
    }

    /**
     * @param  array<string, mixed>  $document  a plan
     * @return float the heading of the vehicle at 0 ms, as the runtime gives it: the first key of its heading track, else the direction its path leaves in when the path moves it, else vehicle.heading_deg
     */
    private static function openingHeading(array $document): float
    {
        $positioned = false;

        foreach ((array) $document['tracks'] as $track) {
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

        $path = $document['vehicle_motion']['path'];

        if (is_array($path) && count($path) >= 2 && ! $positioned) {
            $from = Moto3DCurve::point(array_values($path), 0.0);
            $to = Moto3DCurve::point(array_values($path), 0.0001);

            return Moto3DCoordinates::directionToAzimuth([$to[0] - $from[0], 0.0, $to[2] - $from[2]]);
        }

        return (float) $document['vehicle']['heading_deg'];
    }

    /** @return list<array{code: string, path: string, message: string}> an opening camera off the approved height, distance, azimuth or elevation of the shot without a conflict that names it, a function on a segment the path does not have, a segment without its function. The distance, azimuth and elevation are measured around the point it looks at — for a compiled typed camera, around its target_ref (openingTarget()), the point its approved numbers place the lens from, whatever its first segment aims at; the azimuth is counted from the front of the vehicle at 0 ms (0 front, 90 the rider's left; world azimuth minus the heading of the vehicle); the elevation is how far it stands above the level of that point (0 level, 90 straight above, looking down). An angle the shot does not give is not compared */
    private static function camera(array $document, array $context): array
    {
        $problems = [];
        $start = (array) $document['camera']['start'];
        $around = self::openingTarget($document, $context) ?? array_values((array) $start['look_at']);
        $conflicts = array_merge([], ...array_map(static fn (array $issue): array => $issue['kind'] === 'conflict' ? (array) $issue['paths'] : [], (array) $document['issues']));
        $named = static fn (string $prefix): bool => array_filter($conflicts, static fn (string $path): bool => str_starts_with(ltrim(str_replace('/', '.', $path), '.'), $prefix)) !== [];
        $height = $context['camera']['height_m'] ?? null;
        $distance = $context['camera']['distance_m'] ?? null;
        $azimuth = $context['camera']['azimuth_deg'] ?? null;
        $elevation = $context['camera']['elevation_deg'] ?? null;

        if ($height !== null && abs((float) $start['position'][1] - $height) > self::HEIGHT_SLACK_M && ! $named('camera.start')) {
            $problems[] = Moto3DStructure::problem('camera.height', '/camera/start/position', 'camera ở cao '.round((float) $start['position'][1], 3)." m, shot duyệt {$height} m — giữ số đã duyệt hoặc ghi conflict có cơ sở.");
        }

        if ($distance !== null) {
            $span = sqrt(array_sum(array_map(static fn (float|int $a, float|int $b): float => ((float) $a - (float) $b) ** 2, array_values((array) $start['position']), $around)));

            if (abs($span - $distance) > self::DISTANCE_SLACK_SHARE * $distance && ! $named('camera.start')) {
                $problems[] = Moto3DStructure::problem('camera.distance', '/camera/start', 'camera cách điểm nhìn '.round($span, 3)." m, shot duyệt {$distance} m — giữ số đã duyệt hoặc ghi conflict có cơ sở.");
            }
        }

        if (($azimuth !== null || $elevation !== null) && ! $named('camera.start')) {
            $offset = array_map(static fn (float|int $a, float|int $b): float => (float) $a - (float) $b, array_values($start['position']), $around);
            $flat = hypot($offset[0], $offset[2]);
            $tilt = $flat <= self::SAME && abs($offset[1]) <= self::SAME ? null : rad2deg(atan2($offset[1], $flat));
            $slack = self::ANGLE_SLACK_DEG;

            if ($elevation !== null && ($tilt === null || abs($tilt - $elevation) > $slack)) {
                $problems[] = Moto3DStructure::problem('camera.elevation', '/camera/start', 'camera '.($tilt === null ? 'trùng điểm nhìn nên không có góc cao' : 'đứng ở góc cao '.round($tilt, 1).'° so với điểm nhìn').", shot duyệt {$elevation}° (0 ngang, 90 nhìn thẳng xuống, âm nhìn lên; lệch tối đa {$slack}°) — giữ số đã duyệt hoặc ghi conflict có cơ sở.");
            }

            if ($azimuth !== null && ($elevation === null || 90 - abs($elevation) > $slack)) {
                $heading = self::openingHeading($document);
                $side = $flat <= self::SAME ? null : Moto3DCoordinates::normalizeDeg(Moto3DCoordinates::directionToAzimuth($offset) - $heading);

                if ($side === null || abs(fmod($side - $azimuth + 540.0, 360.0) - 180.0) > $slack) {
                    $problems[] = Moto3DStructure::problem('camera.azimuth', '/camera/start', 'camera '.($side === null ? 'đứng thẳng trên điểm nhìn nên không có phương vị' : 'đứng ở phương vị '.round($side, 1).'° quanh điểm nhìn, tính từ đầu xe (xe hướng '.round(Moto3DCoordinates::normalizeDeg($heading), 1).'°)').", shot duyệt {$azimuth}° (0 trước xe, 90 bên trái người lái, 180 sau xe, 270 bên phải; lệch tối đa {$slack}°) — giữ số đã duyệt hoặc ghi conflict có cơ sở.");
                }
            }
        }

        $segments = (array) $context['segments'];

        foreach ((array) $document['camera']['functions'] as $index => $function) {
            if ($function['segment_id'] !== null && ! in_array($function['segment_id'], $segments, true)) {
                $problems[] = Moto3DStructure::problem('ref.segment_unknown', "/camera/functions/{$index}/segment_id", "{$function['segment_id']} không có trong path camera của shot.");
            }
        }

        foreach ($segments as $segment) {
            if (array_filter((array) $document['camera']['functions'], static fn (array $function): bool => $function['segment_id'] === $segment) === []) {
                $problems[] = Moto3DStructure::problem('camera.segment_missing', '/camera/functions', "thiếu hàm camera của đoạn {$segment}.");
            }
        }

        return $problems;
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @return array{version: string, ok: bool, errors: list<string>, problems: list<array{code: string, path: string, message: string}>}
     */
    private static function result(array $problems): array
    {
        $problems = array_values($problems);

        $errors = array_values(array_filter($problems, static fn (array $p): bool => ($p['severity'] ?? 'error') === 'error'));
        return ['version' => self::VERSION, 'ok' => $errors === [], 'errors' => Moto3DStructure::lines($errors), 'problems' => $problems];
    }
}
