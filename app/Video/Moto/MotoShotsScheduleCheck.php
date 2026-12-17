<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The check of the schedule a shot plan of moto-shots-v5 states once: the film time every use ends, the film interval
 * every action plays, and the film time every shot ends. It first refuses a source it cannot read by id — a record with
 * no id or two records with one id in a list MotoShotFilmInput::idFaults() reads — and concludes nothing else from such
 * a source, whatever the answer cites. From the approved source it then derives where each use and each
 * shot starts, and refuses a use, an action or a shot that is missing, unknown, repeated or out of the approved order,
 * a use that does not fill its beat, an action outside the uses it may play in, two actions overlapping without the
 * permission of the policy, a shot that leaves its scene or holds more than one location or background, an interval
 * with no frame, a camera path that does not fill its shot, a time of a shot that lies outside it and a cut that does
 * not fit the place of the shot in its scene. Only a schedule with no error is converted to the shot structure of
 * moto-shots-v4; nothing is moved, rounded or filled to make it fit.
 */
final class MotoShotsScheduleCheck
{
    public const VERSION = 'moto-shots-schedule-check-v1';

    /**
     * @param  array<string, mixed>  $input  the input the run pinned
     * @return list<array{code: string, subject: string, path: string, expected: string, actual: string}> the errors of a source that cannot be read by id (MotoShotFilmInput::idFaults()): source.1 a record without an id, at its path; source.2 an id held by several records, with the path of each; empty for a source every lookup by id may read
     */
    public static function sourceErrors(array $input): array
    {
        $errors = [];

        foreach (MotoShotFilmInput::idFaults($input) as $fault) {
            $errors[] = $fault['id'] === null
                ? ['code' => 'MotoShotsScheduleCheck.source.1', 'subject' => $fault['list'], 'path' => 'input.'.$fault['at'][0], 'expected' => 'bản ghi của nguồn mang ID là chuỗi có ký tự ngoài khoảng trắng', 'actual' => 'không có ID']
                : ['code' => 'MotoShotsScheduleCheck.source.2', 'subject' => $fault['id'], 'path' => 'input.'.$fault['list'], 'expected' => 'mỗi ID của nguồn chỉ một bản ghi', 'actual' => count($fault['at']).' bản ghi cùng ID: '.implode(', ', $fault['at'])];
        }

        return $errors;
    }

    /**
     * @param  array{uses: list<array{use_id: string, end_ms: int}>, actions: list<array{action_id: string, start_ms: int, end_ms: int}>, shots: list<array<string, mixed>>, conflicts: list<array<string, string>>}  $data  MotoShotsCompactCodec::decode() of the answer
     * @param  array<string, mixed>  $input  the input the run pinned
     * @return array{schedule: ?array{uses: array<string, array{0: int, 1: int}>, actions: array<string, array{0: int, 1: int}>, shots: list<array{id: string, scene: string, start: int, end: int}>}, errors: list<array{code: string, subject: string, path: string, expected: string, actual: string}>} the film interval of every use, action and shot, uses in the approved order and shots as listed; null with every error when the schedule does not hold, and null with the errors of the source alone (source.1 a record without an id, source.2 an id held by several records) when the source cannot be read by id
     */
    public static function evaluate(array $data, array $input): array
    {
        $errors = self::sourceErrors($input);

        if ($errors !== []) {
            return ['schedule' => null, 'errors' => $errors];
        }

        $fail = static function (string $code, string $subject, string $path, string $expected, string $actual) use (&$errors): void {
            $errors[] = ['code' => 'MotoShotsScheduleCheck.'.$code, 'subject' => $subject, 'path' => $path, 'expected' => $expected, 'actual' => $actual];
        };
        $fps = max(1, (int) ($input['film']['fps'] ?? 1));
        $frames = static fn (int $from, int $to): int => MotoShotFilmPlanner::boundaryFrame($to, $fps) - MotoShotFilmPlanner::boundaryFrame($from, $fps);
        $scenes = array_column((array) ($input['scene_plan']['scenes'] ?? []), null, 'id');
        $actions = array_column((array) ($input['scene_plan']['actions'] ?? []), null, 'id');
        $sourceUses = array_column((array) ($input['scene_plan']['uses'] ?? []), null, 'id');
        $beats = array_column((array) ($input['beats'] ?? []), null, 'id');

        $uses = self::uses($data['uses'], $scenes, $sourceUses, $beats, $frames, $fail);
        $times = self::actions($data['actions'], $scenes, $actions, $uses, (array) ($input['policy']['concurrency']['allowed_pairs'] ?? []), $frames, $fail);
        $shots = self::shots($data['shots'], $scenes, $sourceUses, $uses, (int) ($input['policy']['shots_max'] ?? 0), $frames, $fail);

        return ['schedule' => $errors === [] ? ['uses' => $uses, 'actions' => $times, 'shots' => $shots] : null, 'errors' => $errors];
    }

    /**
     * @param  list<array{use_id: string, end_ms: int}>  $rows
     * @param  array<string, array<string, mixed>>  $scenes
     * @param  array<string, array<string, mixed>>  $sourceUses
     * @param  array<string, array<string, mixed>>  $beats
     * @return array<string, array{0: int, 1: int}> the film interval of every use read, in the approved order: the uses of each beat by their sequence, the first from the start of the beat, each next from the end of the one before
     */
    private static function uses(array $rows, array $scenes, array $sourceUses, array $beats, \Closure $frames, \Closure $fail): array
    {
        $approved = [];

        foreach ($scenes as $scene) {
            foreach ((array) $scene['beats'] as $beatId) {
                $ofBeat = array_values(array_filter($sourceUses, static fn (array $use): bool => $use['beat'] === $beatId));
                usort($ofBeat, static fn (array $one, array $other): int => [$one['sequence'], $one['id']] <=> [$other['sequence'], $other['id']]);

                foreach ($ofBeat as $position => $use) {
                    $approved[(string) $use['id']] = ['beat' => (string) $beatId, 'first' => $position === 0, 'last' => $position === count($ofBeat) - 1];
                }
            }
        }

        $ends = [];

        foreach ($rows as $index => $row) {
            if (! isset($approved[$row['use_id']]) || isset($ends[$row['use_id']])) {
                $fail('uses.1', $row['use_id'], "data.uses.{$index}.0", 'use của nguồn đã duyệt, mỗi use một lần', isset($ends[$row['use_id']]) ? 'lặp lại' : 'không có trong nguồn');

                continue;
            }

            $ends[$row['use_id']] = $row['end_ms'];
        }

        $missing = array_diff(array_keys($approved), array_keys($ends));

        if ($missing !== []) {
            $fail('uses.2', 'film', 'data.uses', 'mọi use của nguồn đã duyệt', 'thiếu '.implode(' ', $missing));
        }

        if (array_keys($ends) !== array_values(array_intersect(array_keys($approved), array_keys($ends)))) {
            $fail('uses.3', 'film', 'data.uses', 'use theo thứ tự đã duyệt: '.implode(' ', array_keys($approved)), implode(' ', array_keys($ends)));
        }

        $windows = [];
        $cursor = 0;

        foreach ($approved as $useId => $place) {
            $beat = (array) ($beats[$place['beat']] ?? []);
            $start = $place['first'] ? (int) ($beat['start_ms'] ?? 0) : $cursor;

            if (! isset($ends[$useId])) {
                $cursor = $start;

                continue;
            }

            $end = $ends[$useId];
            $path = 'data.uses.'.array_search($useId, array_keys($ends), true);

            if ($end <= $start || $frames($start, $end) < 1) {
                $fail('uses.4', $useId, $path, "kết thúc sau {$start} ms và giữ ít nhất một khung hình", (string) $end);
            } elseif ($place['last'] ? $end !== (int) $beat['end_ms'] : $end >= (int) $beat['end_ms']) {
                $fail('uses.5', $useId, $path, $place['last'] ? "use cuối của {$place['beat']} kết thúc đúng {$beat['end_ms']} ms" : "kết thúc trước {$beat['end_ms']} ms của {$place['beat']}", (string) $end);
            }

            $windows[$useId] = [$start, $end];
            $cursor = $end;
        }

        return $windows;
    }

    /**
     * @param  list<array{action_id: string, start_ms: int, end_ms: int}>  $rows
     * @param  array<string, array<string, mixed>>  $scenes
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, array{0: int, 1: int}>  $uses  the film interval of every use
     * @param  list<array<string, mixed>>  $allowedPairs  the pairs of actions the policy lets overlap
     * @return array<string, array{0: int, 1: int}> the film interval of every action read
     */
    private static function actions(array $rows, array $scenes, array $actions, array $uses, array $allowedPairs, \Closure $frames, \Closure $fail): array
    {
        $times = [];

        foreach ($rows as $index => $row) {
            $id = $row['action_id'];
            $path = "data.actions.{$index}";

            if (! isset($actions[$id]) || isset($times[$id])) {
                $fail('actions.1', $id, "{$path}.0", 'action của nguồn đã duyệt, mỗi action một lần', isset($times[$id]) ? 'lặp lại' : 'không có trong nguồn');

                continue;
            }

            [$from, $to] = [$row['start_ms'], $row['end_ms']];
            $times[$id] = [$from, $to];

            if ($to <= $from || $frames($from, $to) < 1) {
                $fail('actions.3', $id, $path, 'start < end và ít nhất một khung hình', "[{$from}, {$to})");

                continue;
            }

            $allowed = array_values(array_map('strval', (array) $actions[$id]['use_ids']));
            $windows = array_values(array_intersect_key($uses, array_flip($allowed)));
            usort($windows, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
            $covered = $from;

            foreach ($windows as [$a, $b]) {
                if ($a <= $covered && $b > $covered) {
                    $covered = $b;
                }
            }

            if ($covered < $to) {
                $fail('actions.4', $id, $path, 'nằm trọn trong các use của nó ('.implode(' ', $allowed).') không hở', "[{$from}, {$to})");
            }

            $untouched = array_values(array_filter($allowed, static fn (string $useId): bool => ! isset($uses[$useId]) || $uses[$useId][0] >= $to || $uses[$useId][1] <= $from));

            if ($untouched !== []) {
                $fail('actions.5', $id, $path, 'đi qua mọi use của nó', 'không chạm '.implode(' ', $untouched));
            }
        }

        $missing = array_diff(array_map('strval', array_keys($actions)), array_keys($times));

        if ($missing !== []) {
            $fail('actions.2', 'film', 'data.actions', 'mọi action của nguồn đã duyệt', 'thiếu '.implode(' ', $missing));
        }

        $permitted = [];

        foreach ($allowedPairs as $pair) {
            $ids = array_values(array_map('strval', (array) ($pair['action_ids'] ?? [])));
            sort($ids);
            $permitted[implode(' ', $ids)] = true;
        }

        foreach ($scenes as $sceneId => $scene) {
            $ordered = array_values(array_filter(array_map('strval', (array) $scene['action_ids']), static fn (string $id): bool => isset($times[$id])));
            $starts = array_map(static fn (string $id): int => $times[$id][0], $ordered);
            $sorted = $starts;
            sort($sorted);

            if ($starts !== $sorted) {
                $fail('actions.6', (string) $sceneId, 'data.actions', 'action bắt đầu theo thứ tự đã duyệt: '.implode(' ', $ordered), implode(' ', array_map(static fn (string $id, int $start): string => "{$id}@{$start}", $ordered, $starts)));
            }

            foreach ($ordered as $position => $one) {
                foreach (array_slice($ordered, $position + 1) as $other) {
                    $pair = [$one, $other];
                    sort($pair);

                    if ($times[$one][0] < $times[$other][1] && $times[$other][0] < $times[$one][1] && ! isset($permitted[implode(' ', $pair)])) {
                        $fail('actions.7', "{$one} {$other}", 'data.actions', 'hai action chỉ chồng thời gian khi policy.concurrency.allowed_pairs cho phép cặp đó', "[{$times[$one][0]}, {$times[$one][1]}) và [{$times[$other][0]}, {$times[$other][1]})");
                    }
                }
            }
        }

        return $times;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the decoded shots
     * @param  array<string, array<string, mixed>>  $scenes
     * @param  array<string, array<string, mixed>>  $sourceUses
     * @param  array<string, array{0: int, 1: int}>  $uses  the film interval of every use
     * @return list<array{id: string, scene: string, start: int, end: int}> the film interval of every shot whose scene could be read, as listed
     */
    private static function shots(array $rows, array $scenes, array $sourceUses, array $uses, int $shotsMax, \Closure $frames, \Closure $fail): array
    {
        if ($shotsMax > 0 && count($rows) > $shotsMax) {
            $fail('shots.5', 'film', 'data.shots', "tối đa {$shotsMax} shot", (string) count($rows));
        }

        $order = array_values(array_map('strval', array_keys($scenes)));
        $slots = [];
        $count = [];
        $cursor = [];
        $sceneAt = -1;

        foreach ($rows as $i => $shot) {
            $path = "data.shots.{$i}";
            $id = $shot['id'];

            if (preg_match('/\A(SC[0-9]{2,})_SH([0-9]{2,})\z/', $id, $match) !== 1 || ! isset($scenes[$match[1]])) {
                $fail('shots.1', $id, "{$path}.id", 'SCxx_SHyy của một scene trong nguồn đã duyệt', $id);

                continue;
            }

            $sceneId = $match[1];
            $position = (int) array_search($sceneId, $order, true);
            $number = ($count[$sceneId] ?? 0) + 1;
            $expected = $sceneId.'_SH'.str_pad((string) $number, 2, '0', STR_PAD_LEFT);

            if ($position < $sceneAt || $id !== $expected) {
                $fail('shots.2', $id, "{$path}.id", "shot theo thứ tự phim, đánh số liên tục trong scene ({$expected})", $id);
            }

            $sceneAt = max($sceneAt, $position);
            $count[$sceneId] = $number;
            $scene = $scenes[$sceneId];
            $start = $cursor[$sceneId] ?? (int) $scene['start_ms'];
            $end = (int) $shot['end_ms'];

            if ($end <= $start || $end > (int) $scene['end_ms'] || $frames($start, $end) < 1) {
                $fail('shots.3', $id, "{$path}.end_ms", "kết thúc sau {$start} ms, không quá {$scene['end_ms']} ms của {$sceneId}, giữ ít nhất một khung hình", (string) $end);

                continue;
            }

            $cursor[$sceneId] = $end;
            $slots[$i] = ['id' => $id, 'scene' => $sceneId, 'start' => $start, 'end' => $end];
            $places = [];

            foreach ($uses as $useId => [$from, $to]) {
                if ($from < $end && $to > $start) {
                    $places[($sourceUses[$useId]['location'] ?? '').' / '.($sourceUses[$useId]['background'] ?? '')][] = $useId;
                }
            }

            if (count($places) > 1) {
                $fail('shots.6', $id, "{$path}.end_ms", 'một location và một background trong shot: đổi background thì cắt shot', implode('; ', array_map(static fn (string $place, array $ids): string => implode(' ', $ids).' ở '.$place, array_keys($places), $places)));
            }

            self::inside($shot, $path, $start, $end, $number === 1, $fail);
        }

        foreach ($scenes as $sceneId => $scene) {
            if (($cursor[$sceneId] ?? null) !== (int) $scene['end_ms']) {
                $fail('shots.4', (string) $sceneId, 'data.shots', "các shot của scene phủ tới đúng {$scene['end_ms']} ms", isset($cursor[$sceneId]) ? "dừng ở {$cursor[$sceneId]} ms" : 'không có shot');
            }
        }

        return count($slots) === count($rows) ? array_values($slots) : [];
    }

    /**
     * What a shot states inside its own interval: every interval it must show and every result interval lies inside the
     * shot, its camera path fills it segment after segment, and its cut fits its place in the scene.
     *
     * @param  array<string, mixed>  $shot  a decoded shot
     * @param  bool  $firstOfScene  whether the shot opens its scene: its transition is the one the source holds
     */
    private static function inside(array $shot, string $path, int $start, int $end, bool $firstOfScene, \Closure $fail): void
    {
        $id = $shot['id'];

        foreach (['must_show' => ['start_ms', 'end_ms'], 'results' => ['at_ms', 'until_ms']] as $table => [$fromKey, $toKey]) {
            foreach ($shot[$table] as $j => $row) {
                if ($row[$fromKey] < $start || $row[$toKey] > $end || $row[$fromKey] >= $row[$toKey]) {
                    $fail('times.1', $id, "{$path}.{$table}.{$j}", "khoảng nằm trong shot [{$start}, {$end}) ms của phim, start < end", "[{$row[$fromKey]}, {$row[$toKey]})");
                }
            }
        }

        $cursor = $start;

        foreach ($shot['camera_path'] as $j => $segment) {
            if ($segment['end_ms'] <= $cursor || $segment['end_ms'] > $end) {
                $fail('camera.1', $id, "{$path}.camera_path.{$j}.0", "đoạn camera kết thúc sau {$cursor} ms và không quá {$end} ms của phim", (string) $segment['end_ms']);
                $cursor = -1;

                break;
            }

            $cursor = $segment['end_ms'];
        }

        if ($cursor !== -1 && $cursor !== $end) {
            $fail('camera.2', $id, "{$path}.camera_path", "các đoạn camera phủ tới đúng {$end} ms của phim", $shot['camera_path'] === [] ? 'không có đoạn nào' : "dừng ở {$cursor} ms");
        }

        $cut = $shot['cut'];

        if ($cut === null) {
            return;
        }

        if ($firstOfScene ? [$cut['kind'], $cut['intent']] !== ['', ''] : ! in_array($cut['kind'], MotoShotsCompactCodec::CUTS, true)) {
            $fail('cut.1', $id, "{$path}.cut.0", $firstOfScene ? 'shot đầu scene: cut [["",""]], PHP chép transition của nguồn' : 'kind '.implode('/', MotoShotsCompactCodec::CUTS).' kèm intent', (string) json_encode([$cut['kind'], $cut['intent']], JSON_UNESCAPED_UNICODE));
        }
    }
}
