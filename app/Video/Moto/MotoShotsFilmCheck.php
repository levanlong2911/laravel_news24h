<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The structure check of a shot plan of moto-shots-v4. The compact rows are decoded strictly: a row with another number
 * of cells, a cell that is not a string, or a one-row table with another number of rows is a schema failure, never
 * repaired. Then only what code can decide is checked, each failure a RULE failure with its code, the shot, action or
 * reference it is about, the path, what was expected and what was found: ids, references, coverage of every scene, use,
 * beat and action, the progress of every action across its shots, the timeline and frames, the camera, the states the
 * shot shows, two actions holding one actor or subject at once, the results and the frames they are seen in, the
 * evidence, and the status against the conflicts. Whether the plan films the story well is never judged here.
 */
final class MotoShotsFilmCheck
{
    public const VERSION = 'moto-shots-film-check-v1';

    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNSCORED = 'UNSCORED';

    public const JUDGE = 'not_run';

    /** @var array<string, list<string>> the cells of every compact table, in their fixed order */
    public const COLUMNS = [
        'use_spans' => ['use_id', 'start_ms', 'end_ms'],
        'action_spans' => ['action_id', 'phase', 'start_ms', 'end_ms', 'use_ids'],
        'off_frame' => ['ref', 'effect'],
        'must_show' => ['ref', 'start_ms', 'end_ms', 'detail'],
        'camera' => ['target_ref', 'scale', 'lens_mm', 'height_m', 'distance_m', 'azimuth_deg', 'elevation_deg'],
        'camera_path' => ['id', 'start_ms', 'end_ms', 'move', 'framing', 'look_at_ref', 'description'],
        'composition' => ['primary_focus', 'foreground', 'background', 'spatial_relationship', 'depth_and_framing'],
        'results' => ['source_refs', 'at_ms', 'until_ms', 'must_show_refs'],
        'transition_in' => ['from_shot', 'kind', 'intent'],
        'conflicts' => ['shot', 'ref', 'blocking', 'evidence_ref', 'note'],
    ];

    /** @var list<string> the tables that hold exactly one row */
    public const SINGLE_ROW = ['camera', 'composition', 'transition_in'];

    /** @var list<string> how much of an action a span plays */
    public const PHASES = ['whole', 'start', 'continue', 'finish'];

    /** @var list<string> the scales of a camera and the framings a path segment reaches */
    public const SCALES = ['extreme_wide', 'wide', 'medium', 'close', 'macro'];

    /** @var list<string> the moves of a path segment */
    public const MOVES = ['static', 'push', 'pull', 'slide', 'pan', 'tilt', 'orbit', 'crane', 'track', 'drone'];

    /** @var array<string, array{0: float, 1: float}> the range of every camera number, both ends included */
    public const CAMERA_RANGES = ['lens_mm' => [8.0, 400.0], 'height_m' => [0.0, 150.0], 'distance_m' => [0.05, 500.0], 'azimuth_deg' => [0.0, 359.99], 'elevation_deg' => [-90.0, 90.0]];

    /** @var list<string> the kinds a reference in or out of frame may be */
    public const FRAME_KINDS = ['vehicle', 'character', 'part', 'prop', 'object'];

    /** @var list<string> the kinds a camera may aim at: those of the frame, a place, a zone or a feature */
    public const AIM_KINDS = ['vehicle', 'character', 'part', 'prop', 'object', 'location', 'zone', 'feature'];

    /**
     * @param  ?array<string, mixed>  $response
     * @param  array<string, mixed>  $context  the check context of a moto-shots-v4 run (MotoShotFilmInput::build(), the format and shots_max)
     * @param  list<array{code: string, path: string, message: string}>  $schema
     * @return array<string, mixed> version, format, verdict, status, error, schema, the issues as Finding::fields() gives them, errors (code, subject, path, expected, actual) and judge
     */
    public static function evaluate(?array $response, array $context, array $schema): array
    {
        if ($response === null) {
            return self::result(self::UNSCORED, null, 'Phản hồi không đọc được JSON.');
        }

        $typed = isset($context['camera_catalog']);
        $expected = $typed ? MotoContract::SHOTS_CANONICAL_V1 : MotoContract::SHOTS_FORMAT_V4;

        if (($response['format'] ?? null) !== $expected) {
            return self::result(self::UNSCORED, null, 'Phản hồi không theo định dạng '.$expected.'.');
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;
        $schemaLines = array_map(static fn (array $violation): string => trim($violation['path'].' '.$violation['message']), $schema);

        if ($schemaLines !== []) {
            return self::result(self::FAIL, $status, null, $schemaLines);
        }

        if ($status === 'fail') {
            return self::result(self::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? [])));
        }

        [$data, $errors] = self::read((array) $response['data']);

        if ($errors !== []) {
            return self::result(self::FAIL, $status, null, $errors);
        }

        $errors = self::issues($data, $status, $context);

        if (! $typed) {
            return self::result(self::PASS, $status, null, [], $errors);
        }

        $catalog = (array) $context['camera_catalog'];
        $quality = MotoShotsCameraCheck::quality($data, (array) ($catalog['profile'] ?? []), array_values(array_map('strval', (array) ($context['input']['policy']['results']['hero_refs'] ?? []))), $catalog);

        return self::result(self::PASS, $status, null, [], $errors, $quality['warnings']) + ['camera_check_version' => MotoShotsCameraCheck::VERSION, 'camera_metrics' => $quality['metrics'], 'quality_warnings' => $quality['warnings']];
    }

    /**
     * @param  array<string, mixed>  $data  the data of an answer that passed its schema
     * @return array{0: array{shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}, 1: list<string>} the rows read into named cells, and every row that could not be read; a row that cannot be read is left out, a one-row table without its one row is null
     */
    public static function read(array $data): array
    {
        $errors = [];
        $rows = static function (mixed $values, string $table, string $path) use (&$errors): array {
            $columns = self::COLUMNS[$table];
            $read = [];

            foreach (is_array($values) ? array_values($values) : [] as $index => $row) {
                if (! is_array($row) || ! array_is_list($row) || count($row) !== count($columns) || count(array_filter($row, 'is_string')) !== count($columns)) {
                    $errors[] = "{$path}.{$index}: cần đúng ".count($columns).' ô chuỗi ('.implode(', ', $columns).').';

                    continue;
                }

                $read[] = array_combine($columns, $row);
            }

            if (in_array($table, self::SINGLE_ROW, true) && count(is_array($values) ? $values : []) !== 1) {
                $errors[] = "{$path}: cần đúng một hàng.";
            }

            return $read;
        };
        $strings = static fn (mixed $values): array => array_values(array_map('strval', array_filter(is_array($values) ? $values : [], 'is_string')));
        $shots = [];

        foreach (array_values(array_filter((array) ($data['shots'] ?? []), 'is_array')) as $i => $shot) {
            $path = "data.shots.{$i}";
            $typed = self::typed($shot);
            $shots[] = ($typed ? ['camera_effects' => array_values((array) ($shot['camera_effects'] ?? []))] : []) + [
                'id' => (string) ($shot['id'] ?? ''),
                'scene' => (string) ($shot['scene'] ?? ''),
                'start_ms' => $shot['start_ms'] ?? null,
                'end_ms' => $shot['end_ms'] ?? null,
                'purpose' => (string) ($shot['purpose'] ?? ''),
                'use_spans' => $rows($shot['use_spans'] ?? [], 'use_spans', "{$path}.use_spans"),
                'action_spans' => $rows($shot['action_spans'] ?? [], 'action_spans', "{$path}.action_spans"),
                'in_frame' => $strings($shot['in_frame'] ?? []),
                'off_frame' => $rows($shot['off_frame'] ?? [], 'off_frame', "{$path}.off_frame"),
                'must_show' => $rows($shot['must_show'] ?? [], 'must_show', "{$path}.must_show"),
                'camera' => $typed ? $shot['camera'] : ($rows($shot['camera'] ?? [], 'camera', "{$path}.camera")[0] ?? null),
                'camera_path' => $typed ? array_values((array) ($shot['camera_path'] ?? [])) : $rows($shot['camera_path'] ?? [], 'camera_path', "{$path}.camera_path"),
                'composition' => $rows($shot['composition'] ?? [], 'composition', "{$path}.composition")[0] ?? null,
                'first_frame' => (string) ($shot['first_frame'] ?? ''),
                'end_frame' => (string) ($shot['end_frame'] ?? ''),
                'results' => $rows($shot['results'] ?? [], 'results', "{$path}.results"),
                'transition_in' => $rows($shot['transition_in'] ?? [], 'transition_in', "{$path}.transition_in")[0] ?? null,
                'assumptions' => $strings($shot['assumptions'] ?? []),
                'evidence_refs' => $strings($shot['evidence_refs'] ?? []),
            ];
        }

        return [['shots' => $shots, 'conflicts' => $rows($data['conflicts'] ?? [], 'conflicts', 'data.conflicts')], $errors];
    }

    /**
     * @param  array{shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}  $data  the decoded data
     * @param  array<string, mixed>  $context
     * @return list<array{code: string, subject: string, path: string, expected: string, actual: string}>
     */
    private static function issues(array $data, ?string $status, array $context): array
    {
        $errors = [];
        $fail = static function (string $code, string $subject, string $path, string $expected, string $actual) use (&$errors): void {
            $errors[] = ['code' => 'MotoShotsFilmCheck.'.$code, 'subject' => $subject, 'path' => $path, 'expected' => $expected, 'actual' => $actual];
        };
        $input = (array) ($context['input'] ?? []);
        $index = MotoShotFilmInput::index($input);
        $fps = (int) ($input['film']['fps'] ?? 0);
        $scenes = array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id');
        $actions = array_column((array) ($input['scene_plan']['actions'] ?? []), null, 'id');
        $uses = array_column((array) ($input['scene_plan']['uses'] ?? []), null, 'id');
        $beats = array_column((array) ($input['beats'] ?? []), null, 'id');
        $transitions = array_map('strval', array_keys((array) ($input['operations']['vocabulary']['transition_kinds'] ?? [])));
        $shotsMax = (int) ($context['shots_max'] ?? 0);
        $frames = static fn (int $filmStart, int $filmEnd): int => MotoShotFilmPlanner::boundaryFrame($filmEnd, max(1, $fps)) - MotoShotFilmPlanner::boundaryFrame($filmStart, max(1, $fps));
        $int = static fn (mixed $cell): ?int => is_int($cell) && $cell >= 0 ? $cell : (is_string($cell) && preg_match('/^(0|[1-9]\d{0,8})$/', $cell) === 1 ? (int) $cell : null);

        if ($shotsMax > 0 && count($data['shots']) > $shotsMax) {
            $fail('ids.1', 'film', 'data.shots', "tối đa {$shotsMax} shot", (string) count($data['shots']));
        }

        $sceneOrder = array_values(array_map('strval', array_keys($scenes)));
        $byScene = [];
        $seen = [];

        foreach ($data['shots'] as $i => $shot) {
            $path = "data.shots.{$i}";

            if (preg_match('/^(SC\d{2,})_SH(\d{2,})$/', $shot['id'], $match) !== 1 || $match[1] !== $shot['scene']) {
                $fail('ids.2', $shot['id'], "{$path}.id", "SCxx_SHyy của scene {$shot['scene']}", $shot['id']);
            }

            if (isset($seen[$shot['id']])) {
                $fail('ids.3', $shot['id'], "{$path}.id", 'id chỉ một lần', 'lặp lại');
            }

            $seen[$shot['id']] = true;

            if (! isset($scenes[$shot['scene']])) {
                $fail('ids.4', $shot['id'], "{$path}.scene", 'scene có trong scene_plan', $shot['scene']);

                continue;
            }

            $byScene[$shot['scene']][] = $i;
        }

        $order = [];

        foreach ($sceneOrder as $sceneId) {
            foreach ($byScene[$sceneId] ?? [] as $position => $i) {
                $order[] = $i;
                $expected = $sceneId.'_SH'.str_pad((string) ($position + 1), 2, '0', STR_PAD_LEFT);

                if ($data['shots'][$i]['id'] !== $expected) {
                    $fail('ids.5', $data['shots'][$i]['id'], "data.shots.{$i}.id", $expected, $data['shots'][$i]['id']);
                }
            }
        }

        if ($order !== array_values(array_filter(array_keys($data['shots']), static fn (int $i): bool => isset($scenes[$data['shots'][$i]['scene']])))) {
            $fail('ids.6', 'film', 'data.shots', 'shot theo thứ tự scene rồi thứ tự trong scene', implode(', ', array_column($data['shots'], 'id')));
        }

        $previousId = '';
        $useTimes = [];
        $chains = [];
        $resultRows = [];

        foreach ($sceneOrder as $sceneId) {
            $scene = $scenes[$sceneId];
            $duration = (int) $scene['duration_ms'];
            $sceneStart = (int) $scene['start_ms'];
            $cursor = 0;

            if (($byScene[$sceneId] ?? []) === []) {
                $fail('coverage.1', $sceneId, 'data.shots', 'ít nhất một shot cho scene', '0 shot');
            }

            foreach ($byScene[$sceneId] ?? [] as $position => $i) {
                $shot = $data['shots'][$i];
                $id = $shot['id'];
                $path = "data.shots.{$i}";
                $start = $int($shot['start_ms']);
                $end = $int($shot['end_ms']);

                if ($start === null || $end === null || $start !== $cursor || $end <= $start || $end > $duration) {
                    $fail('timeline.1', $id, "{$path}.start_ms", "bắt đầu ở {$cursor} ms, kết thúc sau đó và không quá {$duration} ms của scene", json_encode([$shot['start_ms'], $shot['end_ms']]));
                    $cursor = $end !== null && $end > $cursor ? $end : $cursor;
                    $previousId = $id;

                    continue;
                }

                $cursor = $end;
                $length = $end - $start;
                $filmStart = $sceneStart + $start;

                if ($frames($filmStart, $sceneStart + $end) < 1) {
                    $fail('frames.1', $id, "{$path}.end_ms", 'ít nhất một khung hình', '0 khung hình');
                }

                $inside = static function (string $label, mixed $from, mixed $to, string $cellPath) use ($int, $length, $frames, $filmStart, $fail, $id): ?array {
                    $a = $int($from);
                    $b = $int($to);

                    if ($a === null || $b === null || $a >= $b || $b > $length) {
                        $fail('timeline.2', $id, $cellPath, "{$label}: 0 ≤ start < end ≤ {$length} ms", json_encode([$from, $to]));

                        return null;
                    }

                    if ($frames($filmStart + $a, $filmStart + $b) < 1) {
                        $fail('frames.2', $id, $cellPath, "{$label}: ít nhất một khung hình", "[{$a}, {$b})");
                    }

                    return [$a, $b];
                };

                $shotUses = [];
                $location = null;

                foreach ($shot['use_spans'] as $j => $row) {
                    $use = $uses[$row['use_id']] ?? null;

                    if ($use === null || ! in_array($use['beat'], (array) $scene['beats'], true)) {
                        $fail('coverage.2', $id, "{$path}.use_spans.{$j}", "use của {$sceneId}", $row['use_id']);

                        continue;
                    }

                    $span = $inside('use '.$row['use_id'], $row['start_ms'], $row['end_ms'], "{$path}.use_spans.{$j}");

                    if ($span === null) {
                        continue;
                    }

                    $shotUses[] = ['id' => $row['use_id'], 'from' => $span[0], 'to' => $span[1]];
                    $useTimes[$row['use_id']][] = [$start + $span[0], $start + $span[1]];

                    if ($location !== null && $location !== $use['location']) {
                        $fail('relations.1', $id, "{$path}.use_spans.{$j}", "một location trong shot ({$location})", $use['location'] === '' ? 'unplated' : $use['location']);
                    }

                    $location ??= $use['location'];
                }

                usort($shotUses, static fn (array $one, array $other): int => $one['from'] <=> $other['from']);
                $tile = 0;

                foreach ($shotUses as $span) {
                    $tile = $span['from'] === $tile ? $span['to'] : -1;
                }

                if ($tile !== $length) {
                    $fail('timeline.3', $id, "{$path}.use_spans", "use_spans phủ 0–{$length} ms không hở không chồng", implode(' ', array_map(static fn (array $span): string => "{$span['id']}[{$span['from']},{$span['to']})", $shotUses)));
                }

                $played = [];
                $spans = [];

                foreach ($shot['action_spans'] as $j => $row) {
                    $cellPath = "{$path}.action_spans.{$j}";
                    $action = $actions[$row['action_id']] ?? null;

                    if ($action === null || $action['scene'] !== $sceneId) {
                        $fail('coverage.3', $id, $cellPath, "action của {$sceneId}", $row['action_id']);

                        continue;
                    }

                    if (isset($played[$row['action_id']])) {
                        $fail('progress.1', $row['action_id'], $cellPath, 'một span cho mỗi action trong một shot', 'hai span');
                    }

                    $played[$row['action_id']] = true;

                    if (! in_array($row['phase'], self::PHASES, true)) {
                        $fail('progress.2', $row['action_id'], "{$cellPath}.phase", implode('/', self::PHASES), $row['phase']);
                    }

                    $span = $inside('action '.$row['action_id'], $row['start_ms'], $row['end_ms'], $cellPath);

                    if ($span === null) {
                        continue;
                    }

                    [$from, $to] = $span;

                    if (($row['phase'] === 'start' && $to !== $length) || ($row['phase'] === 'continue' && ($from !== 0 || $to !== $length)) || ($row['phase'] === 'finish' && $from !== 0)) {
                        $fail('progress.3', $row['action_id'], $cellPath, "phase {$row['phase']}: start kết thúc ở cuối shot, continue phủ cả shot, finish bắt đầu ở 0", "[{$from}, {$to})");
                    }

                    $named = MotoShotFilmPlanner::words($row['use_ids']);
                    $foreign = array_diff($named, (array) $action['use_ids']);
                    $here = array_values(array_filter($shotUses, static fn (array $use): bool => in_array($use['id'], $named, true)));

                    if ($named === [] || $foreign !== [] || count($here) !== count(array_unique($named))) {
                        $fail('relations.2', $row['action_id'], "{$cellPath}.use_ids", 'use của action có trong use_spans của shot ('.implode(' ', (array) $action['use_ids']).')', $row['use_ids']);
                    } elseif (! self::within($from, $to, $here)) {
                        $fail('timeline.4', $row['action_id'], $cellPath, 'nằm trong span của use '.implode(' ', $named), "[{$from}, {$to})");
                    }

                    $chains[$row['action_id']][] = ['shot' => $id, 'position' => (int) array_search($i, $order, true), 'phase' => $row['phase'], 'from' => $start + $from, 'to' => $start + $to, 'uses' => $named];
                    $held = array_column(array_filter((array) $action['roles'], static fn (array $role): bool => str_starts_with((string) $role['ref'], 'prop:') || $role['role'] === 'tool'), 'ref');
                    $spans[] = ['action' => $row['action_id'], 'from' => $from, 'to' => $to, 'refs' => array_values(array_diff([...(array) $action['actor_refs'], ...(array) $action['subject_refs'], ...$held], [MotoScenesFilmCheck::UNKNOWN]))];
                }

                foreach ($spans as $a => $one) {
                    foreach (array_slice($spans, $a + 1) as $other) {
                        $shared = array_intersect($one['refs'], $other['refs']);

                        if ($one['from'] < $other['to'] && $other['from'] < $one['to'] && $shared !== []) {
                            $fail('resources.1', "{$one['action']} {$other['action']}", "{$path}.action_spans", 'hai action chồng thời gian không dùng chung actor, subject hay đạo cụ/tool trong roles', implode(' ', $shared));
                        }
                    }
                }

                $inFrame = [];

                foreach ($shot['in_frame'] as $j => $ref) {
                    if (MotoShotFilmInput::kindOf($ref, $index, self::FRAME_KINDS) === null) {
                        $fail('relations.3', $id, "{$path}.in_frame.{$j}", implode('/', self::FRAME_KINDS).' có trong đầu vào', $ref);
                    } elseif (str_starts_with($ref, 'object:') && $location !== null && ! str_starts_with($ref, "object:{$location}/")) {
                        $fail('relations.4', $id, "{$path}.in_frame.{$j}", "object của {$location}", $ref);
                    }

                    if (isset($inFrame[$ref])) {
                        $fail('relations.5', $id, "{$path}.in_frame.{$j}", 'mỗi tham chiếu một lần', $ref);
                    }

                    $inFrame[$ref] = true;
                }

                $offFrame = [];

                foreach ($shot['off_frame'] as $j => $row) {
                    if (MotoShotFilmInput::kindOf($row['ref'], $index, self::FRAME_KINDS) === null || isset($inFrame[$row['ref']]) || trim($row['effect']) === '') {
                        $fail('relations.6', $id, "{$path}.off_frame.{$j}", 'tham chiếu có trong đầu vào, không nằm trong in_frame, có effect', $row['ref']);
                    }

                    $offFrame[$row['ref']] = true;
                }

                foreach ($spans as $span) {
                    foreach ($span['refs'] as $ref) {
                        if (! isset($inFrame[$ref]) && ! isset($offFrame[$ref])) {
                            $fail('relations.7', $span['action'], "{$path}.in_frame", "{$ref} trong in_frame hoặc off_frame", 'không có');
                        }
                    }
                }

                foreach ($shot['must_show'] as $j => $row) {
                    if (! isset($inFrame[$row['ref']]) || trim($row['detail']) === '') {
                        $fail('relations.8', $id, "{$path}.must_show.{$j}", 'tham chiếu của in_frame có detail', $row['ref']);
                    }

                    $inside('must_show '.$row['ref'], $row['start_ms'], $row['end_ms'], "{$path}.must_show.{$j}");
                }

                if (! self::typed($shot)) {
                    self::cameraIssues($shot, $path, $length, $inFrame, $location, $index, $fail, $int, static fn (int $a, int $b): int => $frames($filmStart + $a, $filmStart + $b));
                }

                if ($shot['composition'] === null || trim($shot['composition']['primary_focus']) === '' || trim($shot['purpose']) === '' || trim($shot['first_frame']) === '' || trim($shot['end_frame']) === '') {
                    $fail('relations.9', $id, $path, 'purpose, composition.primary_focus, first_frame và end_frame có chữ', 'thiếu');
                }

                foreach ($shot['results'] as $j => $row) {
                    $refs = MotoShotFilmPlanner::words($row['source_refs']);
                    $shown = MotoShotFilmPlanner::words($row['must_show_refs']);
                    $span = $inside('result', $row['at_ms'], $row['until_ms'], "{$path}.results.{$j}");

                    foreach ($refs as $ref) {
                        $valid = preg_match('/^action:([^:]+):result$/', $ref, $match) === 1 ? (($actions[$match[1]]['scene'] ?? null) === $sceneId) : (preg_match('/^beat:([^:]+):result$/', $ref, $match) === 1 && in_array($match[1], (array) $scene['beats'], true));

                        if (! $valid) {
                            $fail('results.1', $id, "{$path}.results.{$j}.source_refs", "action:ACxx:result hoặc beat:Bxx:result của {$sceneId}", $ref);
                        } elseif ($span !== null) {
                            $resultRows[$ref][] = ['shot' => $id, 'at' => $start + $span[0]];
                        }
                    }

                    if ($refs === [] || $shown === [] || array_diff($shown, array_keys($inFrame)) !== []) {
                        $fail('results.2', $id, "{$path}.results.{$j}", 'source_refs và must_show_refs không rỗng, must_show_refs thuộc in_frame', $row['source_refs'].' / '.$row['must_show_refs']);
                    }
                }

                $transition = $shot['transition_in'];
                $firstOfScene = $position === 0;
                $expectedKind = match (true) {
                    $previousId === '' => 'opening',
                    $firstOfScene => (string) ($scene['transition']['kind'] ?? ''),
                    default => null,
                };

                if ($transition === null || $transition['from_shot'] !== $previousId || ! in_array($transition['kind'], $transitions, true)
                    || ($expectedKind !== null && $transition['kind'] !== $expectedKind) || ($expectedKind === null && $transition['kind'] === 'opening')) {
                    $fail('relations.10', $id, "{$path}.transition_in", 'from_shot "'.$previousId.'", kind '.($expectedKind ?? 'cut/match_cut/continuous'), json_encode($transition, JSON_UNESCAPED_UNICODE));
                }

                foreach ($shot['evidence_refs'] as $j => $ref) {
                    if (MotoShotFilmInput::evidence($input, $ref) === null) {
                        $fail('source.1', $id, "{$path}.evidence_refs.{$j}", 'SRC_ của chỉ mục dẫn chứng hoặc IN:<đường dẫn> có trong đầu vào', $ref);
                    }
                }

                foreach (MotoShotFilmInput::dependencies(MotoShotFilmPlanner::shownRefs($shot, $actions), $input, $index, $sceneId)['unresolved'] as $entry) {
                    $fail('source.2', $id, "{$path}.in_frame", 'mọi tham chiếu phụ thuộc trỏ tới bản ghi của đầu vào', $entry['ref'].($entry['via'] === null ? '' : " (từ {$entry['via']})"));
                }

                $previousId = $id;
            }

            if ($cursor !== $duration) {
                $fail('timeline.5', $sceneId, 'data.shots', "các shot phủ 0–{$duration} ms của scene", "dừng ở {$cursor} ms");
            }
        }

        self::coverageIssues($data, $scenes, $actions, $uses, $beats, $useTimes, $chains, $resultRows, $fail, (array) ($input['operations']['parent_relations'] ?? []));
        self::conflictIssues($data, $status, $input, $index, $seen, $fail);

        if (isset($context['camera_catalog'])) {
            $times = MotoShotFilmPlanner::actionTimes($data['shots']);
            $cameraFail = static function (string $code, string $subject, string $path, string $expected, string $actual) use (&$errors): void {
                $errors[] = ['code' => 'MotoShotsCameraCheck.'.$code, 'subject' => $subject, 'path' => $path, 'expected' => $expected, 'actual' => $actual];
            };

            foreach ($data['shots'] as $i => $shot) {
                $scene = $scenes[$shot['scene']] ?? null;
                $start = $int($shot['start_ms']);
                $end = $int($shot['end_ms']);

                if ($scene === null || $start === null || $end === null || $end <= $start || ! self::typed($shot)) {
                    continue;
                }

                $filmStart = (int) $scene['start_ms'] + $start;
                $location = null;

                foreach ($shot['use_spans'] as $row) {
                    $location ??= $uses[$row['use_id']]['location'] ?? null;
                }

                $sceneTimes = array_intersect_key($times, array_flip((array) $scene['action_ids']));
                $state = MotoShotFilmPlanner::stateAt($scene, $sceneTimes, $start);
                MotoShotsCameraCheck::issues($shot, "data.shots.{$i}", $end - $start, array_fill_keys($shot['in_frame'], true), $location, $index, (array) $context['camera_catalog'], MotoShotFrameResolver::frames($state, $location, $index), $cameraFail, static fn (int $a, int $b): int => $frames($filmStart + $a, $filmStart + $b));

                foreach ($shot['results'] as $j => $row) {
                    $at = $int($row['at_ms']);

                    foreach (MotoShotFilmPlanner::words($row['source_refs']) as $ref) {
                        $done = null;

                        if (preg_match('/^action:([^:]+):result$/', $ref, $match) === 1) {
                            $done = $sceneTimes[$match[1]]['end'] ?? null;
                        } elseif (preg_match('/^beat:([^:]+):result$/', $ref, $match) === 1 && isset($beats[$match[1]])) {
                            $ends = array_values(array_filter(array_map(static fn (string $id): ?int => in_array($match[1], (array) $actions[$id]['beats'], true) ? ($sceneTimes[$id]['end'] ?? null) : null, array_map('strval', (array) $scene['action_ids'])), 'is_int'));
                            $done = $ends === [] ? (int) $beats[$match[1]]['start_ms'] - (int) $scene['start_ms'] : max($ends);
                        }

                        if ($at !== null && $done !== null && MotoShotFilmPlanner::boundaryFrame($filmStart + $at, max(1, $fps)) < MotoShotFilmPlanner::boundaryFrame((int) $scene['start_ms'] + $done, max(1, $fps))) {
                            $fail('results.5', $ref, "data.shots.{$i}.results.{$j}", 'khung bắt đầu đọc kết quả không sớm hơn khung hoàn thành '.MotoShotFilmPlanner::boundaryFrame((int) $scene['start_ms'] + $done, max(1, $fps)), (string) MotoShotFilmPlanner::boundaryFrame($filmStart + $at, max(1, $fps)));
                        }
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of a document
     * @return bool whether the camera of the shot is the typed object of moto-shots-canonical-v1, read by MotoShotsCameraCheck, and not the compact row of moto-shots-v4
     */
    public static function typed(array $shot): bool
    {
        return is_array($shot['camera'] ?? null) && array_key_exists('pose_mode', $shot['camera']);
    }

    /**
     * @param  list<array{id: string, from: int, to: int}>  $uses  the spans of the uses an action names in the shot
     * @return bool whether [from, to) lies inside the union of those spans with no gap
     */
    private static function within(int $from, int $to, array $uses): bool
    {
        usort($uses, static fn (array $one, array $other): int => $one['from'] <=> $other['from']);
        $covered = $from;

        foreach ($uses as $use) {
            if ($use['from'] <= $covered && $use['to'] > $covered) {
                $covered = $use['to'];
            }
        }

        return $covered >= $to;
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, true>  $inFrame
     * @param  array<string, mixed>  $index
     * @param  \Closure(int, int): int  $frameCount  the frames of an interval of the shot, in milliseconds from its start
     */
    private static function cameraIssues(array $shot, string $path, int $length, array $inFrame, ?string $location, array $index, \Closure $fail, \Closure $int, \Closure $frameCount): void
    {
        $id = $shot['id'];
        $aim = static function (string $ref, string $cellPath) use ($inFrame, $location, $index, $fail, $id): void {
            $kind = MotoShotFilmInput::kindOf($ref, $index, self::AIM_KINDS);
            $placed = ! in_array($kind, ['location', 'zone'], true) || $location === null || $ref === "location:{$location}" || str_starts_with($ref, "zone:{$location}/");

            if ($kind === null || (in_array($kind, self::FRAME_KINDS, true) && ! isset($inFrame[$ref])) || ! $placed) {
                $fail('camera.1', $id, $cellPath, 'tham chiếu của in_frame, location/zone của shot hoặc feature', $ref);
            }
        };
        $camera = $shot['camera'];

        if ($camera === null) {
            return;
        }

        $aim($camera['target_ref'], "{$path}.camera.target_ref");

        if (! in_array($camera['scale'], self::SCALES, true)) {
            $fail('camera.2', $id, "{$path}.camera.scale", implode('/', self::SCALES), $camera['scale']);
        }

        foreach (self::CAMERA_RANGES as $key => [$low, $high]) {
            $cell = $camera[$key];
            $relative = MotoShotFilmInput::kindOf($camera['target_ref'], $index, ['vehicle', 'part', 'feature']) !== null;

            if ($key === 'azimuth_deg' && $cell === '' && ! $relative) {
                continue;
            }

            if (preg_match('/^-?\d+(\.\d+)?$/', $cell) !== 1 || (float) $cell < $low || (float) $cell > $high) {
                $fail('camera.3', $id, "{$path}.camera.{$key}", "số trong [{$low}, {$high}]".($key === 'azimuth_deg' ? ' ("" khi target không gắn với xe)' : ''), $cell);
            }
        }

        $cursor = 0;

        foreach ($shot['camera_path'] as $j => $segment) {
            $cellPath = "{$path}.camera_path.{$j}";
            $from = $int($segment['start_ms']);
            $to = $int($segment['end_ms']);

            if ($segment['id'] !== 'SEG'.str_pad((string) ($j + 1), 2, '0', STR_PAD_LEFT) || $from !== $cursor || $to === null || $to <= $from || $to > $length) {
                $fail('camera.4', $id, $cellPath, 'SEG'.str_pad((string) ($j + 1), 2, '0', STR_PAD_LEFT)." từ {$cursor} ms, liền nhau tới {$length} ms", $segment['id'].' '.json_encode([$segment['start_ms'], $segment['end_ms']]));
                $cursor = -1;

                continue;
            }

            $cursor = $to;

            if ($frameCount($from, $to) < 1) {
                $fail('frames.2', $id, $cellPath, "{$segment['id']}: ít nhất một khung hình", "[{$from}, {$to})");
            }

            if (! in_array($segment['move'], self::MOVES, true) || ! in_array($segment['framing'], self::SCALES, true) || trim($segment['description']) === '') {
                $fail('camera.5', $id, $cellPath, 'move '.implode('/', self::MOVES).', framing '.implode('/', self::SCALES).', có description', $segment['move'].' '.$segment['framing']);
            }

            $aim($segment['look_at_ref'], "{$cellPath}.look_at_ref");
        }

        if ($cursor !== $length) {
            $fail('camera.6', $id, "{$path}.camera_path", "camera_path phủ 0–{$length} ms", (string) $cursor);
        }
    }

    /**
     * Every use, beat and action of every scene played, each action in one chain whose shots are consecutive and in the
     * scene's order of actions, with every one of its uses; every result shown in its scene no earlier than what it
     * results from completes; and the placements of the scene, at every moment they change inside a shot, holding what
     * the shot shows: each reference in frame present at some time of the shot, each reference it must show and each
     * reference a result is read on present throughout its interval.
     *
     * @param  array{shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}  $data
     * @param  array<string, array<string, mixed>>  $scenes
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, array<string, mixed>>  $uses
     * @param  array<string, array<string, mixed>>  $beats
     * @param  array<string, list<array{0: int, 1: int}>>  $useTimes  the scene times each use plays
     * @param  array<string, list<array<string, mixed>>>  $chains  the spans of each action
     * @param  array<string, list<array{shot: string, at: int}>>  $resultRows  the scene time each result is shown from
     */
    private static function coverageIssues(array $data, array $scenes, array $actions, array $uses, array $beats, array $useTimes, array $chains, array $resultRows, \Closure $fail, array $parentRelations = []): void
    {
        $times = [];

        foreach ($scenes as $sceneId => $scene) {
            $sceneStart = (int) $scene['start_ms'];

            foreach ((array) $scene['beats'] as $beatId) {
                $beatUses = array_values(array_filter($uses, static fn (array $use): bool => $use['beat'] === $beatId));
                usort($beatUses, static fn (array $one, array $other): int => [$one['sequence'], $one['id']] <=> [$other['sequence'], $other['id']]);
                $window = [(int) $beats[$beatId]['start_ms'] - $sceneStart, (int) $beats[$beatId]['end_ms'] - $sceneStart];
                $cursor = $window[0];

                foreach ($beatUses as $use) {
                    $spans = $useTimes[$use['id']] ?? [];
                    usort($spans, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

                    if ($spans === []) {
                        $fail('coverage.4', $use['id'], 'data.shots', "use của {$beatId} được chiếu", 'không shot nào');
                        $cursor = -1;

                        continue;
                    }

                    $from = $spans[0][0];
                    $to = $from;

                    foreach ($spans as [$a, $b]) {
                        $to = $a === $to ? $b : -1;
                    }

                    if ($to === -1) {
                        $fail('coverage.5', $use['id'], 'data.shots', 'use chiếu một đoạn liền', json_encode($spans));
                    }

                    if ($from !== $cursor) {
                        $fail('coverage.6', $use['id'], 'data.shots', "use theo sequence của {$beatId}, bắt đầu ở {$cursor} ms của scene", (string) $from);
                    }

                    $cursor = $to;
                }

                if ($beatUses !== [] && $cursor !== $window[1]) {
                    $fail('coverage.7', $beatId, 'data.shots', "các use của beat phủ đúng [{$window[0]}, {$window[1]}) ms của scene", "dừng ở {$cursor}");
                }
            }

            foreach ((array) $scene['action_ids'] as $actionId) {
                $chain = $chains[$actionId] ?? [];
                $phases = array_column($chain, 'phase');
                $positions = array_column($chain, 'position');

                if ($chain === []) {
                    $fail('coverage.8', $actionId, 'data.shots', "action được chiếu trong {$sceneId}", 'không shot nào');

                    continue;
                }

                $shape = count($chain) === 1
                    ? $phases === ['whole']
                    : $phases[0] === 'start' && $phases[count($phases) - 1] === 'finish' && array_unique(array_slice($phases, 1, -1)) === (count($phases) > 2 ? ['continue'] : []);
                $consecutive = $positions === range((int) $positions[0], (int) $positions[0] + count($positions) - 1);

                if (! $shape || ! $consecutive) {
                    $fail('progress.4', $actionId, 'data.shots', 'whole trong một shot, hoặc start → continue… → finish trên các shot liền nhau', implode(' ', array_map(static fn (array $entry): string => "{$entry['shot']}:{$entry['phase']}", $chain)));
                }

                $missing = array_diff((array) $actions[$actionId]['use_ids'], array_merge(...array_column($chain, 'uses')));

                if ($missing !== []) {
                    $fail('coverage.9', $actionId, 'data.shots', 'action chiếu qua mọi use của nó', 'thiếu '.implode(' ', $missing));
                }

                $times[$actionId] = ['start' => min(array_column($chain, 'from')), 'end' => max(array_column($chain, 'to'))];
            }

            $starts = array_values(array_filter(array_map(static fn (string $id): ?int => $times[$id]['start'] ?? null, array_map('strval', (array) $scene['action_ids'])), 'is_int'));
            $sorted = $starts;
            sort($sorted);

            if ($starts !== $sorted) {
                $fail('progress.5', $sceneId, 'data.shots', 'action bắt đầu theo thứ tự của scene_plan', implode(' ', $starts));
            }

            self::stateTimelineIssues($scene, array_intersect_key($times, array_flip((array) $scene['action_ids'])), $parentRelations, $fail);

            foreach ((array) $scene['action_ids'] as $actionId) {
                self::resultIssue("action:{$actionId}:result", $times[$actionId]['end'] ?? null, $resultRows, $fail);
            }

            foreach ((array) $scene['beats'] as $beatId) {
                $done = array_values(array_filter(array_map(static fn (string $id): ?int => in_array($beatId, (array) $actions[$id]['beats'], true) ? ($times[$id]['end'] ?? null) : null, array_map('strval', (array) $scene['action_ids'])), 'is_int'));
                self::resultIssue("beat:{$beatId}:result", $done === [] ? (int) $beats[$beatId]['start_ms'] - $sceneStart : max($done), $resultRows, $fail);
            }
        }

        foreach ($data['shots'] as $i => $shot) {
            $scene = $scenes[$shot['scene']] ?? null;
            $start = MotoShotFilmPlanner::ms($shot['start_ms']);
            $end = MotoShotFilmPlanner::ms($shot['end_ms']);

            if ($scene === null || $end <= $start) {
                continue;
            }

            $sceneTimes = array_intersect_key($times, array_flip((array) $scene['action_ids']));
            $location = null;

            foreach ($shot['use_spans'] as $row) {
                $location ??= $uses[$row['use_id']]['location'] ?? null;
            }

            $away = static fn (int $from, int $to, string $ref): array => self::away($scene, $sceneTimes, $start + $from, $start + $to, $ref, $location);

            foreach ($shot['in_frame'] as $j => $ref) {
                if (! in_array(false, $away(0, $end - $start, $ref), true)) {
                    $fail('state.1', $shot['id'], "data.shots.{$i}.in_frame.{$j}", "{$ref} có mặt ở {$location} lúc nào đó trong shot theo placements", 'absent hoặc ở location khác suốt shot');
                }
            }

            foreach ($shot['must_show'] as $j => $row) {
                $from = MotoShotFilmPlanner::ms($row['start_ms']);
                $to = MotoShotFilmPlanner::ms($row['end_ms']);

                if ($to > $from && in_array(true, $away($from, $to, $row['ref']), true)) {
                    $fail('state.2', $shot['id'], "data.shots.{$i}.must_show.{$j}", "{$row['ref']} có mặt ở {$location} suốt [{$from}, {$to}) theo placements", 'absent hoặc ở location khác trong khoảng đó');
                }
            }

            foreach ($shot['results'] as $j => $row) {
                $from = MotoShotFilmPlanner::ms($row['at_ms']);
                $to = MotoShotFilmPlanner::ms($row['until_ms']);

                foreach (MotoShotFilmPlanner::words($row['must_show_refs']) as $ref) {
                    if ($to > $from && in_array(true, $away($from, $to, $ref), true)) {
                        $fail('state.3', $shot['id'], "data.shots.{$i}.results.{$j}.must_show_refs", "{$ref} có mặt ở {$location} suốt [{$from}, {$to}) theo placements", 'absent hoặc ở location khác trong khoảng đó');
                    }
                }
            }
        }
    }

    /** Check the actual event order chosen by this shot plan, including concurrent writes and parent changes. */
    private static function stateTimelineIssues(array $scene, array $times, array $parentRelations, \Closure $fail): void
    {
        $events = MotoShotFilmPlanner::events($scene, $times);
        $writes = [];
        $parents = [];
        $placed = [];

        foreach ($events as $event) {
            $id = $event['action_id'];
            $priorParents = $parents + $placed;

            foreach ($event['states'] as $row) {
                if ($id !== null) {
                    $writes[$id]['state:'.$row['subject_ref'].'|'.$row['property']] = true;
                }
            }

            foreach ($event['placements'] as $row) {
                if ($id !== null) {
                    $writes[$id]['placement:'.$row['subject_ref']] = true;
                }

                if (in_array($row['relation'], $parentRelations, true) && ! in_array($row['anchor_ref'], ['', MotoScenesFilmCheck::UNKNOWN], true)) {
                    $placed[$row['subject_ref']] = $row['anchor_ref'];
                } else {
                    unset($placed[$row['subject_ref']]);
                }
            }

            foreach ($event['connections'] as $row) {
                $writes[$id]['connection:'.$row['child_ref']] = true;

                if ($row['change'] === 'attach') {
                    $parents[$row['child_ref']] = $row['parent_ref'];
                } elseif ($row['change'] === 'detach') {
                    if (($priorParents[$row['child_ref']] ?? null) !== $row['parent_ref']) {
                        $fail('state.4', (string) $id, 'scene_plan.'.$scene['id'].'.connections', 'detach khỏi cha đang gắn tại thời điểm action hoàn tất', $row['child_ref'].' → '.$row['parent_ref']);
                    }

                    unset($parents[$row['child_ref']]);

                    if (($placed[$row['child_ref']] ?? null) === $row['parent_ref']) {
                        unset($placed[$row['child_ref']]);
                    }
                }
            }

            foreach ([$parents + $placed] as $graph) {
                foreach (array_keys($graph) as $child) {
                    $visited = [];
                    $node = $child;

                    while (isset($graph[$node])) {
                        if (isset($visited[$node])) {
                            $fail('state.5', $child, 'scene_plan.'.$scene['id'].'.'.$event['moment'], 'không có vòng cha–con tại thời điểm '.$event['at_ms'].' ms', implode(' → ', [...array_keys($visited), $node]));
                            break;
                        }

                        $visited[$node] = true;
                        $node = $graph[$node];
                    }
                }
            }
        }

        $ids = array_keys($times);

        foreach ($ids as $i => $id) {
            foreach (array_slice($ids, $i + 1) as $other) {
                $shared = array_intersect_key($writes[$id] ?? [], $writes[$other] ?? []);

                if ($shared !== [] && $times[$id]['start'] < $times[$other]['end'] && $times[$other]['start'] < $times[$id]['end']) {
                    $fail('resources.2', $id.' '.$other, 'scene_plan.'.$scene['id'], 'action đồng thời không ghi cùng trạng thái, placement hoặc connection', implode(', ', array_keys($shared)));
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $scene  a scene of the input's scene plan
     * @param  array<string, array{start: int, end: int}>  $times  the scene time each action of the scene starts and completes
     * @return list<bool> for every stretch of the scene interval [from, to) between the moments its rows apply — the start of the interval, then each start and completion of an action inside it — whether the placements put the reference absent or in another location than the shot's; a reference no row places is never away
     */
    private static function away(array $scene, array $times, int $from, int $to, string $ref, ?string $location): array
    {
        $moments = [$from];

        foreach ($times as $time) {
            foreach ([$time['start'], $time['end']] as $at) {
                if ($at > $from && $at < $to) {
                    $moments[] = $at;
                }
            }
        }

        $moments = array_values(array_unique($moments));
        sort($moments);

        return array_map(static function (int $at) use ($scene, $times, $ref, $location): bool {
            $row = MotoShotFilmPlanner::stateAt($scene, $times, $at)['placements'][$ref] ?? null;

            return $row !== null && ($row['presence'] === 'absent' || (! in_array($row['location'], ['', MotoScenesFilmCheck::UNKNOWN], true) && $location !== null && $location !== '' && $row['location'] !== $location));
        }, $moments);
    }

    /**
     * @param  ?int  $doneAt  the scene time what the result results from completes; null when it never plays
     * @param  array<string, list<array{shot: string, at: int}>>  $resultRows
     */
    private static function resultIssue(string $ref, ?int $doneAt, array $resultRows, \Closure $fail): void
    {
        $rows = $resultRows[$ref] ?? [];

        if ($rows === []) {
            $fail('results.3', $ref, 'data.shots', 'kết quả được chiếu ít nhất một lần trong scene', 'không có');

            return;
        }

        foreach ($rows as $row) {
            if ($doneAt !== null && $row['at'] < $doneAt) {
                $fail('results.4', $ref, $row['shot'], "chiếu từ {$doneAt} ms của scene trở đi (khi hoàn thành)", (string) $row['at']);
            }
        }
    }

    /**
     * @param  array{shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}  $data
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $index
     * @param  array<string, true>  $shotIds
     */
    private static function conflictIssues(array $data, ?string $status, array $input, array $index, array $shotIds, \Closure $fail): void
    {
        $blocking = false;

        foreach ($data['conflicts'] as $j => $row) {
            $path = "data.conflicts.{$j}";

            if (($row['shot'] !== '' && ! isset($shotIds[$row['shot']])) || ($row['ref'] !== '' && MotoShotFilmInput::kindOf($row['ref'], $index, self::AIM_KINDS) === null)
                || ! in_array($row['blocking'], ['true', 'false'], true) || ($row['evidence_ref'] !== '' && MotoShotFilmInput::evidence($input, $row['evidence_ref']) === null) || trim($row['note']) === '') {
                $fail('conflicts.1', $row['shot'] !== '' ? $row['shot'] : 'film', $path, 'shot và ref có thật hoặc "", blocking true/false, evidence_ref có thật hoặc "", có note', json_encode($row, JSON_UNESCAPED_UNICODE));
            }

            $blocking = $blocking || $row['blocking'] === 'true';
        }

        if (($status === 'ok' && $blocking) || ($status === 'partial' && ! $blocking) || ! in_array($status, ['ok', 'partial'], true)) {
            $fail('status.1', 'film', 'status', 'ok khi không còn xung đột chặn, partial khi còn', json_encode($status).($blocking ? ' với xung đột chặn' : ' không xung đột chặn'));
        }
    }

    /**
     * @param  list<string>  $schema
     * @param  list<array{code: string, subject: string, path: string, expected: string, actual: string}>  $errors  the errors of this check, or of the decoder and the schedule check of an answer of moto-shots-v5 that never reached it
     * @param  list<array{code: string, subject: string, message: string}>  $notes  the quality warnings of the camera profile: each is shown as a note and never fails the plan
     * @return array<string, mixed>
     */
    public static function result(string $verdict, ?string $status, ?string $error, array $schema = [], array $errors = [], array $notes = []): array
    {
        $issues = [
            ...array_map(static fn (array $entry): Finding => Finding::blocking($entry['code'], "{$entry['subject']} · {$entry['path']}: cần {$entry['expected']}; có {$entry['actual']}."), $errors),
            ...array_map(static fn (array $entry): Finding => Finding::note('MotoShotsCameraCheck.'.$entry['code'], "{$entry['subject']} · {$entry['message']}."), $notes),
        ];

        return [
            'version' => self::VERSION,
            'format' => MotoContract::SHOTS_FORMAT_V4,
            'verdict' => $errors === [] ? $verdict : self::FAIL,
            'status' => $status,
            'error' => $error,
            'schema' => $schema,
            ...Finding::fields($issues, [], false),
            'errors' => $errors,
            'judge' => self::JUDGE,
        ];
    }
}
