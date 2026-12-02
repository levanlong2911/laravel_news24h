<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The held state at 0 ms an approved shot's `first_frame` states, as the released rules read it
 * (Moto3DFirstFrameRules-1.0.0.json, format moto-3d-first-frame-rules-v1): with the step `action` of
 * Moto3DPlanningRules, the only prose the code planner reads. Only the controlled forms of the rules are read, and only
 * who holds what: no new person, object or action, no event changed, no completed action inferred. Objects are the ids
 * the context gives (parts, props, set objects), matched by their labels as tokens, never read for meaning. A form that
 * links an object to a person without saying it is held gives an undetermined row; a form that places an object says it
 * is not held; a hand side only when the form states it. The held rows are cross-checked against the shot's structured
 * data (absent parts, the parts it does not put off the vehicle, the gear worn at the start) and the state carried in
 * from the shot before; a contradiction is an error, an ambiguity is undetermined.
 */
final class Moto3DFirstFrameState
{
    public const FILE = 'resources/ai/moto/3d/Moto3DFirstFrameRules-1.0.0.json';

    public const FORMAT = 'moto-3d-first-frame-rules-v1';

    /** @var list<string> what a form says of the objects it reads */
    public const KINDS = ['held', 'not_held', 'undetermined'];

    /** @var string the first frame contradicts itself or the shot's structured data */
    public const CONFLICT = 'planner.first_frame_conflict';

    /** @var string the first frame contradicts the state carried in from the shot before */
    public const CONTINUITY_CONFLICT = 'planner.continuity_conflict';

    /** @var array<string, string> the ref prefix of each kind of object, as the planner names them */
    public const REFS = ['part' => 'part:', 'prop' => 'tool:', 'set_object' => 'object:'];

    /** @var list<string> the reasons of an undetermined row the reader gives of a held form (the undetermined forms give theirs) */
    public const REASONS = ['unknown_actor', 'unknown_object', 'ambiguous_object', 'on_vehicle'];

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

    /** @var ?array<string, list<string>> */
    private static ?array $plannerWords = null;

    /** @return string the file as released, line ends as LF */
    public static function json(): string
    {
        return self::load()['json'];
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return self::load()['document'];
    }

    /** @return string "sha256:" and the hash of the file as released */
    public static function sha256(): string
    {
        return self::load()['sha256'];
    }

    /** @return string the version of the file */
    public static function version(): string
    {
        return (string) self::document()['version'];
    }

    /** @return array{version: string, sha256: string} */
    public static function pin(): array
    {
        return ['version' => self::version(), 'sha256' => self::sha256()];
    }

    /** @return list<array<string, mixed>> the forms in the order of the file, the first that reads an object deciding it */
    public static function forms(?array $document = null): array
    {
        return array_values(array_filter((array) (($document ?? self::document())['forms'] ?? []), 'is_array'));
    }

    /**
     * Reads who holds what at 0 ms in the first frame of a shot.
     *
     * @param  array<string, mixed>  $shot  the approved shot: id, first_frame, people, held_parts, absent_parts, continuity_start (detached_parts, protection)
     * @param  array<string, mixed>  $context  pointer (JSON pointer of the shot in the sources, default "/shots/<id>"), people (ids, default the shot's people), parts [{id, name | labels, ref?, detached?}], props [id | {id, labels?, ref?}] (default labels: the id and the words the planning rules name the prop with), set_objects [{id, name | labels, ref?}], continuity_in ({shot_id, parts: [{part_id, parent}], resources?: [{id, parent}]}: the end state of the shot before when the sources link them)
     * @return array{held: list<array{actor: string, object: string, hand: ?string, evidence: array{pointer: string, span: string, form: string}}>, undetermined: list<array{span: string, reason: string, actor: ?string, objects: list<string>, pointer: string, form: string}>, problems: list<array<string, mixed>>, rules_sha256: string}
     */
    public static function extract(array $shot, array $context, ?array $document = null): array
    {
        $doc = $document ?? self::document();
        $result = ['held' => [], 'undetermined' => [], 'problems' => [], 'rules_sha256' => $document === null ? self::sha256() : CanonicalJson::hash($document)];
        $text = is_string($shot['first_frame'] ?? null) ? $shot['first_frame'] : '';

        if (trim($text) === '') {
            return $result;
        }

        $shotId = (string) ($shot['id'] ?? '');
        $base = is_string($context['pointer'] ?? null) ? rtrim($context['pointer'], '/') : '/shots/'.$shotId;
        $pointer = $base.'/first_frame';
        $people = self::people($shot, $context);
        $candidates = self::candidates($context);
        $claimed = [];
        $ranges = [];
        $held = [];
        $placed = [];
        $open = [];

        foreach (self::forms($doc) as $form) {
            $kinds = array_map('strval', (array) ($form['objects'] ?? array_keys(self::REFS)));
            $pool = array_values(array_filter($candidates, static fn (array $candidate): bool => in_array($candidate['kind'], $kinds, true)));

            foreach (self::matches($form, $text, $doc) as $match) {
                $actor = $match['actor'];
                $known = $actor !== null && in_array($actor, $people, true);
                $used = false;

                foreach ($match['items'] as $item) {
                    if (isset($claimed[$item['end']]) || array_filter($ranges, static fn (array $range): bool => $item['at'] >= $range[0] && $item['end'] <= $range[1]) !== []) {
                        continue;
                    }

                    $found = self::resolve($item['text'], $pool, $doc);
                    $row = ['span' => $match['span'], 'actor' => $known ? $actor : null, 'objects' => $found['refs'], 'pointer' => $pointer, 'form' => (string) $form['id'], 'at' => $item['at']];

                    if ($form['kind'] === 'held') {
                        $claimed[$item['end']] = $used = true;

                        if (! $known || $found['status'] !== 'ok') {
                            $open[] = ['reason' => ! $known ? 'unknown_actor' : ($found['status'] === 'none' ? 'unknown_object' : 'ambiguous_object')] + $row;

                            continue;
                        }

                        foreach ($found['refs'] as $ref) {
                            $held[] = ['actor' => $actor, 'object' => $ref, 'hand' => $match['hand'], 'evidence' => ['pointer' => $pointer, 'span' => $match['span'], 'form' => (string) $form['id']], 'at' => $item['at']];
                        }

                        continue;
                    }

                    if ($found['status'] === 'none') {
                        continue;
                    }

                    $claimed[$item['end']] = $used = true;

                    if ($form['kind'] === 'not_held') {
                        foreach ($found['status'] === 'ok' ? $found['refs'] : [] as $ref) {
                            $placed[$ref] ??= $match['span'];
                        }

                        continue;
                    }

                    $open[] = ['reason' => (string) $form['reason']] + $row;
                }

                if ($used && $match['items'] !== []) {
                    $ranges[] = [$match['items'][0]['at'], $match['at'] + strlen($match['span'])];
                }
            }
        }

        $checked = self::check($held, $placed, $shot, $base, $pointer, $candidates, $context, $doc);
        $heldRefs = array_column($checked['held'], 'object');
        $open = array_values(array_filter([...$open, ...$checked['open']], static fn (array $row): bool => $row['objects'] === [] || array_diff($row['objects'], $heldRefs) !== []));
        $order = static fn (array $a, array $b): int => $a['at'] <=> $b['at'];
        usort($checked['held'], $order);
        usort($open, $order);
        $result['held'] = array_map(static fn (array $row): array => array_diff_key($row, ['at' => true]), $checked['held']);
        $result['undetermined'] = array_map(static fn (array $row): array => ['span' => $row['span'], 'reason' => $row['reason'], 'actor' => $row['actor'], 'objects' => $row['objects'], 'pointer' => $row['pointer'], 'form' => $row['form']], $open);
        $result['problems'] = $checked['problems'];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $form  one form of the rules
     * @return list<array{span: string, at: int, actor: ?string, hand: ?string, items: list<array{text: string, at: int, end: int}>}> every match of the form in the text, its object phrases split at the list words, byte offsets into the text as given
     */
    public static function matches(array $form, string $text, ?array $document = null): array
    {
        $doc = $document ?? self::document();
        $regex = self::compile((string) ($form['pattern'] ?? ''), $doc);

        if ($regex === null || preg_match_all($regex, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === false) {
            return [];
        }

        $hands = array_change_key_case((array) ($doc['hands'] ?? []));
        $split = '~(?:'.self::listPattern($doc).')~iu';
        $out = [];

        foreach ($all as $match) {
            $group = isset($match['objects']) && $match['objects'][0] !== null ? $match['objects'] : ($match['object'] ?? [null, -1]);

            if ($group[0] === null) {
                continue;
            }

            $items = [];

            foreach (preg_split($split, (string) $group[0], -1, PREG_SPLIT_OFFSET_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as [$piece, $offset]) {
                $trimmed = trim((string) $piece);

                if ($trimmed !== '') {
                    $at = (int) $group[1] + (int) $offset + strlen((string) $piece) - strlen(ltrim((string) $piece));
                    $items[] = ['text' => $trimmed, 'at' => $at, 'end' => $at + strlen($trimmed)];
                }
            }

            $hand = isset($match['hand']) && $match['hand'][0] !== null ? ($hands[mb_strtolower((string) $match['hand'][0])] ?? null) : null;
            $actor = isset($match['actor']) && $match['actor'][0] !== null ? strtoupper((string) $match['actor'][0]) : null;
            $out[] = ['span' => (string) $match[0][0], 'at' => (int) $match[0][1], 'actor' => $actor, 'hand' => is_string($hand) ? $hand : null, 'items' => $items];
        }

        return $out;
    }

    /**
     * @param  list<array{ref: string, kind: string, labels: list<string>}>  $candidates
     * @return array{status: 'ok'|'ambiguous'|'none', refs: list<string>} the ids an object phrase names: the last word of the phrase must be a word of a label and not a word of the body of a person; more shared words win, then a label ending on that word, then fewer label words left over; equal best labels on several ids are ambiguous unless the word is plural (then all of them)
     */
    public static function resolve(string $phrase, array $candidates, ?array $document = null): array
    {
        $doc = $document ?? self::document();
        $head = self::head($phrase, $doc);
        $body = Moto3DPlanningRules::tokens(implode(' ', array_map('strval', (array) ($doc['phrase']['body'] ?? []))), $doc);

        if ($head === null || in_array($head['token'], $body, true)) {
            return ['status' => 'none', 'refs' => []];
        }

        $tokens = Moto3DPlanningRules::tokens($phrase, $doc);
        $best = null;
        $top = [];

        foreach ($candidates as $candidate) {
            $score = null;

            foreach ($candidate['labels'] as $label) {
                $words = Moto3DPlanningRules::tokens((string) $label, $doc);

                if (! in_array($head['token'], $words, true)) {
                    continue;
                }

                $one = [count(array_intersect($tokens, $words)), (self::head((string) $label, $doc)['token'] ?? null) === $head['token'] ? 1 : 0, -count(array_diff($words, $tokens))];
                $score = $score === null || $one > $score ? $one : $score;
            }

            if ($score === null) {
                continue;
            }

            if ($best === null || $score > $best) {
                [$best, $top] = [$score, [$candidate['ref']]];
            } elseif ($score === $best && ! in_array($candidate['ref'], $top, true)) {
                $top[] = $candidate['ref'];
            }
        }

        return match (true) {
            $top === [] => ['status' => 'none', 'refs' => []],
            count($top) === 1, $head['plural'] => ['status' => 'ok', 'refs' => $top],
            default => ['status' => 'ambiguous', 'refs' => $top],
        };
    }

    /**
     * @param  array<string, mixed>  $context  parts, props, set_objects (extract())
     * @return list<array{ref: string, kind: string, id: string, labels: list<string>, detached: ?bool}> what a first frame may name, parts first, then props, then set objects, each once
     */
    public static function candidates(array $context): array
    {
        $out = [];

        foreach (['part' => 'parts', 'prop' => 'props', 'set_object' => 'set_objects'] as $kind => $key) {
            foreach ((array) ($context[$key] ?? []) as $entry) {
                $entry = is_string($entry) ? ['id' => $entry] : $entry;

                if (! is_array($entry) || ! is_string($entry['id'] ?? null) || $entry['id'] === '') {
                    continue;
                }

                $id = $entry['id'];
                $labels = match (true) {
                    is_array($entry['labels'] ?? null) => array_map('strval', $entry['labels']),
                    is_string($entry['name'] ?? null) => [$entry['name']],
                    $kind === 'prop' => self::propLabels($id),
                    default => [],
                };
                $ref = is_string($entry['ref'] ?? null) ? $entry['ref'] : self::REFS[$kind].$id;
                $out[$ref] ??= ['ref' => $ref, 'kind' => $kind, 'id' => $id, 'labels' => array_values(array_unique($labels)), 'detached' => is_bool($entry['detached'] ?? null) ? $entry['detached'] : null];
            }
        }

        return array_values($out);
    }

    /** @return list<string> the labels of a prop when the context gives none: its id as words and the words the planning rules name it with in a role or as gear of its own */
    public static function propLabels(string $propId): array
    {
        if (self::$plannerWords === null) {
            $words = [];

            foreach ((array) (Moto3DPlanningRules::document()['behaviors'] ?? []) as $row) {
                foreach ((array) ($row['roles'] ?? []) as $options) {
                    foreach ((array) $options as $option) {
                        foreach ((array) ($option['props'] ?? []) as $id => $list) {
                            foreach ((array) $list as $word) {
                                $words[(string) $id][] = (string) $word;
                            }
                        }
                    }
                }
            }

            foreach ((array) (Moto3DPlanningRules::allocation()['gear'] ?? []) as $word => $entry) {
                $props = array_values((array) ($entry['props'] ?? []));

                if (count($props) === 1) {
                    $words[(string) $props[0]][] = (string) $word;
                }
            }

            self::$plannerWords = $words;
        }

        return array_values(array_unique([str_replace('_', ' ', $propId), ...(self::$plannerWords[$propId] ?? [])]));
    }

    /**
     * @return list<string> what is wrong with a rules document: format, version, a reason with no text, a form without an id, a kind, the groups it needs or a pattern that compiles, a pass example it does not read or a fail example it does, a case whose reading is not the one it expects
     */
    public static function problems(?array $document = null): array
    {
        $doc = $document ?? self::document();
        $problems = [];

        if (($doc['format'] ?? null) !== self::FORMAT) {
            $problems[] = 'format phải là '.self::FORMAT.'.';
        }

        if (! is_string($doc['version'] ?? null) || preg_match('/^\d+\.\d+\.\d+$/', $doc['version']) !== 1) {
            $problems[] = 'version phải là MAJOR.MINOR.PATCH.';
        }

        $reasons = (array) ($doc['reasons'] ?? []);

        foreach (self::REASONS as $reason) {
            if (! is_string($reasons[$reason] ?? null)) {
                $problems[] = "reasons thiếu {$reason}.";
            }
        }

        $ids = [];

        foreach (self::forms($doc) as $index => $form) {
            $id = (string) ($form['id'] ?? '');
            $pattern = (string) ($form['pattern'] ?? '');

            if ($id === '' || isset($ids[$id])) {
                $problems[] = "mẫu #{$index} không có id hoặc trùng id {$id}.";
            }

            $ids[$id] = true;

            if (! in_array($form['kind'] ?? null, self::KINDS, true)) {
                $problems[] = "mẫu {$id}: kind phải là một trong ".implode(', ', self::KINDS).'.';
            }

            if (($form['kind'] ?? null) === 'undetermined' && ! is_string($reasons[$form['reason'] ?? ''] ?? null)) {
                $problems[] = "mẫu {$id}: reason không có trong reasons.";
            }

            if (($form['kind'] ?? null) === 'held' && ! str_contains($pattern, '{actor}')) {
                $problems[] = "mẫu {$id}: mẫu cầm phải nêu {actor}.";
            }

            if (preg_match_all('/\{(?:object|objects|subjects)\}/', $pattern) !== 1) {
                $problems[] = "mẫu {$id}: cần đúng một {object}, {objects} hoặc {subjects}.";
            }

            if (array_diff((array) ($form['objects'] ?? []), array_keys(self::REFS)) !== []) {
                $problems[] = "mẫu {$id}: objects chỉ gồm ".implode(', ', array_keys(self::REFS)).'.';
            }

            if (self::compile($pattern, $doc) === null) {
                $problems[] = "mẫu {$id}: mẫu {$pattern} không biên dịch được.";

                continue;
            }

            if ((array) ($form['examples']['pass'] ?? []) === [] || (array) ($form['examples']['fail'] ?? []) === []) {
                $problems[] = "mẫu {$id}: cần ít nhất một ví dụ đạt và một ví dụ trượt.";
            }

            foreach ((array) ($form['examples']['pass'] ?? []) as $example) {
                if (array_filter(self::matches($form, (string) $example, $doc), static fn (array $match): bool => $match['items'] !== []) === []) {
                    $problems[] = "mẫu {$id}: ví dụ đạt không đọc được: {$example}";
                }
            }

            foreach ((array) ($form['examples']['fail'] ?? []) as $example) {
                if (self::matches($form, (string) $example, $doc) !== []) {
                    $problems[] = "mẫu {$id}: ví dụ trượt lại đọc được: {$example}";
                }
            }
        }

        foreach ((array) ($doc['cases'] ?? []) as $index => $case) {
            $reading = self::reading(self::extract(['id' => 'case', 'first_frame' => (string) ($case['first_frame'] ?? '')] + (array) ($case['shot'] ?? []), (array) ($case['context'] ?? []), $doc));
            $expect = ['held' => (array) ($case['expect']['held'] ?? []), 'undetermined' => (array) ($case['expect']['undetermined'] ?? []), 'problems' => (array) ($case['expect']['problems'] ?? [])];

            if ($reading !== $expect) {
                $problems[] = "ca #{$index} ({$case['basis']}): đọc ra ".json_encode($reading, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).', cần '.json_encode($expect, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $extracted  extract()
     * @return array{held: list<array{0: string, 1: string, 2: ?string}>, undetermined: list<array{0: string, 1: list<string>}>, problems: list<string>} a reading in the short form of the cases: [actor, object, hand], [reason, objects], codes
     */
    public static function reading(array $extracted): array
    {
        return [
            'held' => array_map(static fn (array $row): array => [$row['actor'], $row['object'], $row['hand']], $extracted['held']),
            'undetermined' => array_map(static fn (array $row): array => [$row['reason'], $row['objects']], $extracted['undetermined']),
            'problems' => array_column($extracted['problems'], 'code'),
        ];
    }

    /**
     * The cross-check of the held rows: a part the shot lists absent, gear the protection at the start has on a person,
     * an object the same text places, two holders, two stated hands → CONFLICT; a part no structured source puts off the
     * vehicle at the start → undetermined on_vehicle; another holder, another stated hand or a placement at the end of
     * the linked shot before → CONTINUITY_CONFLICT. A conflicting row leaves the held list; the same hold read twice is one row.
     *
     * @param  list<array<string, mixed>>  $held
     * @param  array<string, string>  $placed  ref → the span that places it
     * @return array{held: list<array<string, mixed>>, open: list<array<string, mixed>>, problems: list<array<string, mixed>>}
     */
    private static function check(array $held, array $placed, array $shot, string $base, string $pointer, array $candidates, array $context, array $doc): array
    {
        $shotId = (string) ($shot['id'] ?? '');
        $problems = [];
        $open = [];
        $byRef = array_column($candidates, null, 'ref');
        $absent = [];

        foreach ((array) ($shot['absent_parts'] ?? []) as $k => $row) {
            $id = is_array($row) ? ($row['part'] ?? null) : $row;

            if (is_string($id)) {
                $absent[$id] = "{$base}/absent_parts/{$k}";
            }
        }

        $worn = [];

        foreach ((array) ($shot['continuity_start']['protection'] ?? []) as $k => $entry) {
            if (! is_array($entry) || ! is_string($entry['character'] ?? null)) {
                continue;
            }

            foreach ((array) ($entry['items'] ?? []) as $i => $item) {
                $found = self::resolve((string) $item, $candidates, $doc);

                foreach ($found['status'] === 'ok' ? $found['refs'] : [] as $ref) {
                    $worn[$ref][] = ['actor' => strtoupper($entry['character']), 'pointer' => "{$base}/continuity_start/protection/{$k}/items/{$i}", 'value' => (string) $item];
                }
            }
        }

        $kept = [];
        $bad = [];

        foreach ($held as $index => $row) {
            $ref = $row['object'];
            $about = ['span' => $row['evidence']['span'], 'object' => $ref, 'actor' => $row['actor']];
            $part = ($byRef[$ref]['kind'] ?? null) === 'part' ? (string) $byRef[$ref]['id'] : null;

            if ($part !== null && isset($absent[$part])) {
                $problems[] = self::problem(self::CONFLICT, $shotId, $row['actor'], $pointer, ['pointer' => $absent[$part], 'value' => $part], $about, "Khung đầu của {$shotId}: \"{$row['evidence']['span']}\" cho {$row['actor']} cầm {$ref}, nhưng absent_parts của shot ghi phần này không có trong shot — nguồn mâu thuẫn; sửa first_frame hoặc absent_parts.");
                $bad[$index] = true;

                continue;
            }

            if ($part !== null && ! self::detached($part, $byRef[$ref], $shot, $doc)) {
                $open[] = ['span' => $row['evidence']['span'], 'reason' => 'on_vehicle', 'actor' => $row['actor'], 'objects' => [$ref], 'pointer' => $pointer, 'form' => $row['evidence']['form'], 'at' => $row['at']];
                $bad[$index] = true;

                continue;
            }

            foreach ($worn[$ref] ?? [] as $wear) {
                $problems[] = self::problem(self::CONFLICT, $shotId, $row['actor'], $pointer, $wear, $about, "Khung đầu của {$shotId}: \"{$row['evidence']['span']}\" cho {$row['actor']} cầm {$ref}, nhưng continuity_start.protection ghi {$wear['actor']} đang mang nó từ khung đầu — đồ đang mang không thể đồng thời cầm trong tay.");
                $bad[$index] = true;
            }

            if (isset($placed[$ref])) {
                $problems[] = self::problem(self::CONFLICT, $shotId, $row['actor'], $pointer, ['pointer' => $pointer, 'span' => $placed[$ref]], $about, "Khung đầu của {$shotId}: \"{$row['evidence']['span']}\" cho {$row['actor']} cầm {$ref}, nhưng \"{$placed[$ref]}\" đặt nó ở chỗ khác — first_frame tự mâu thuẫn.");
                $bad[$index] = true;
            }

            $kept[$ref][] = $index;
        }

        foreach ($kept as $ref => $indexes) {
            $actors = array_values(array_unique(array_map(static fn (int $i): string => $held[$i]['actor'], $indexes)));
            $hands = array_values(array_unique(array_filter(array_map(static fn (int $i): ?string => $held[$i]['hand'], $indexes), 'is_string')));
            $spans = implode('" / "', array_values(array_unique(array_map(static fn (int $i): string => $held[$i]['evidence']['span'], $indexes))));

            if (count($actors) > 1 || count($hands) > 1) {
                $problems[] = self::problem(self::CONFLICT, $shotId, $actors[0], $pointer, null, ['object' => $ref, 'actors' => $actors, 'hands' => $hands, 'spans' => array_values(array_unique(array_map(static fn (int $i): string => $held[$i]['evidence']['span'], $indexes)))], count($actors) > 1
                    ? "Khung đầu của {$shotId}: {$ref} được nói là do ".implode(' và ', $actors)." cùng cầm (\"{$spans}\") — first_frame tự mâu thuẫn."
                    : "Khung đầu của {$shotId}: {$actors[0]} cầm {$ref} ở hai tay khác nhau (\"{$spans}\") — first_frame tự mâu thuẫn.");

                foreach ($indexes as $i) {
                    $bad[$i] = true;
                }
            }
        }

        $carried = self::carried($context);
        $out = [];

        foreach ($held as $index => $row) {
            if (isset($bad[$index])) {
                continue;
            }

            $ref = $row['object'];
            $key = $row['actor'].'|'.$ref;

            if (isset($out[$key])) {
                $out[$key]['hand'] ??= $row['hand'];

                continue;
            }

            $before = $carried['parents'][$ref] ?? null;

            if ($before !== null) {
                $hand = preg_match('/^hand:(.+)\.([lr])$/', $before['parent'], $m) === 1 ? ['actor' => strtoupper($m[1]), 'side' => $m[2]] : null;

                if ($hand === null || $hand['actor'] !== $row['actor'] || ($row['hand'] !== null && $hand['side'] !== $row['hand'])) {
                    $problems[] = self::problem(self::CONTINUITY_CONFLICT, $shotId, $row['actor'], $pointer, $before, ['span' => $row['evidence']['span'], 'object' => $ref, 'actor' => $row['actor'], 'hand' => $row['hand']], "Khung đầu của {$shotId}: \"{$row['evidence']['span']}\" cho {$row['actor']} cầm {$ref}".($row['hand'] === null ? '' : " ở tay {$row['hand']}").", nhưng cuối shot trước ({$carried['shot_id']}) để nó ở {$before['parent']} — trạng thái nối shot không khớp; xem lại kế hoạch shot trước hoặc nguồn.");

                    continue;
                }
            }

            $out[$key] = $row;
        }

        return ['held' => array_values($out), 'open' => $open, 'problems' => $problems];
    }

    /**
     * @param  array{detached: ?bool}  $candidate
     * @return bool whether a structured source puts a part off the vehicle at the start: the context says so, the work of the shot (held_parts location) or continuity_start.detached_parts; the context saying not, a location on the vehicle or no source at all keeps it on the vehicle
     */
    private static function detached(string $part, array $candidate, array $shot, array $doc): bool
    {
        if (is_bool($candidate['detached'])) {
            return $candidate['detached'];
        }

        $location = $shot['held_parts'][$part]['location'] ?? null;

        if (is_string($location)) {
            return in_array($location, (array) ($doc['cross_check']['detached_locations'] ?? []), true);
        }

        foreach ((array) ($shot['continuity_start']['detached_parts'] ?? []) as $row) {
            if (is_array($row) && ($row['part'] ?? null) === $part) {
                return true;
            }
        }

        return false;
    }

    /** @return array{shot_id: ?string, parents: array<string, array{pointer: string, parent: string}>} the parent of each part and resource at the end of the linked shot before (continuity_in) */
    private static function carried(array $context): array
    {
        $in = is_array($context['continuity_in'] ?? null) ? $context['continuity_in'] : [];
        $parents = [];

        foreach ((array) ($in['parts'] ?? []) as $k => $row) {
            if (is_array($row) && is_string($row['part_id'] ?? null) && is_string($row['parent'] ?? null)) {
                $parents[self::REFS['part'].$row['part_id']] = ['pointer' => "/continuity_in/parts/{$k}/parent", 'parent' => $row['parent']];
            }
        }

        foreach ((array) ($in['resources'] ?? []) as $k => $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && is_string($row['parent'] ?? null)) {
                $parents[$row['id']] = ['pointer' => "/continuity_in/resources/{$k}/parent", 'parent' => $row['parent']];
            }
        }

        return ['shot_id' => is_string($in['shot_id'] ?? null) ? $in['shot_id'] : null, 'parents' => $parents];
    }

    /** @return list<string> the people ids of the shot, upper case: the context's, else the characters of the shot's people */
    private static function people(array $shot, array $context): array
    {
        $list = is_array($context['people'] ?? null) ? $context['people'] : (array) ($shot['people'] ?? []);
        $ids = [];

        foreach ($list as $entry) {
            $id = is_string($entry) ? $entry : (is_array($entry) ? ($entry['id'] ?? $entry['character'] ?? null) : null);

            if (is_string($id) && $id !== '') {
                $ids[] = strtoupper($id);
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return ?array{token: string, plural: bool} the last word of a phrase that is neither a stopword nor too short, as a token, and whether the token took the plural suffix off */
    private static function head(string $phrase, array $doc): ?array
    {
        $text = (array) ($doc['text'] ?? []);
        $stop = array_flip(array_map('strval', (array) ($text['stopwords'] ?? [])));
        $min = (int) ($text['min_token_length'] ?? 3);
        $last = null;

        foreach (preg_split('/[^\p{L}\p{N}]+/u', Moto3DPlanningRules::normalise($phrase, $doc)) ?: [] as $word) {
            if ($word !== '' && ! isset($stop[$word]) && mb_strlen($word) >= $min) {
                $last = $word;
            }
        }

        $token = $last === null ? null : (Moto3DPlanningRules::tokens($last, $doc)[0] ?? null);

        return $token === null ? null : ['token' => $token, 'plural' => $token !== $last];
    }

    /** @return string the list separator of the rules (between object phrases) */
    private static function listPattern(array $doc): string
    {
        return (string) ($doc['phrase']['list'] ?? '\s*,\s*(?:and\s+)?|\s+and\s+');
    }

    /**
     * @return ?string the regular expression of a form: {actor} the actor id, {person} another person id (not captured), {gap} words of the same clause naming no other person and no word of not_now, {object} one object phrase, {objects} a list of them (an item after the first not followed by a verb), {subjects} a list of them, {hand} a hand side; an object phrase is words that are neither a boundary, a verb nor a person id; null when it does not compile
     */
    private static function compile(string $pattern, array $doc): ?string
    {
        $phrase = (array) ($doc['phrase'] ?? []);
        $actor = (string) ($doc['text']['actor_id'] ?? '\bCH[0-9]{2,3}\b');
        $words = static fn (array $list): string => implode('|', array_map(static fn (mixed $word): string => preg_quote((string) $word, '~'), $list));
        $verbs = $words((array) ($phrase['verbs'] ?? []));
        $stops = $words([...(array) ($phrase['boundaries'] ?? []), ...(array) ($phrase['verbs'] ?? [])]);
        $notNow = $words((array) ($phrase['not_now'] ?? []));
        $list = self::listPattern($doc);
        $word = "(?!(?:{$stops})\\b)(?!{$actor})[\\p{L}\\p{N}][\\p{L}\\p{N}'’\\-]*";
        $item = "(?>(?<!['’])\\b{$word}(?:\\s+{$word})*)";
        $regex = '~'.strtr($pattern, [
            '{actor}' => "(?<actor>{$actor})",
            '{person}' => "(?:{$actor})",
            '{gap}' => "(?:(?!{$actor})(?!\\b(?:{$notNow})\\b)[^;.])*?",
            '{object}' => "(?<object>{$item})",
            '{objects}' => "(?<objects>{$item}(?:(?:{$list})(?!{$actor}){$item}(?!\\s+(?:{$verbs})\\b))*)",
            '{subjects}' => "(?<objects>{$item}(?:(?:{$list})(?!{$actor}){$item})*)",
            '{hand}' => '(?<hand>'.$words(array_keys((array) ($doc['hands'] ?? []))).')',
        ]).'~iu';

        return $pattern === '' || @preg_match($regex, '') === false ? null : $regex;
    }

    /** @return array<string, mixed> a problem of the first frame (Moto3DExecutionCheck::problem()), at 0 ms on frame 0 */
    private static function problem(string $code, string $shotId, ?string $actor, string $path, mixed $expected, mixed $actual, string $message): array
    {
        return Moto3DExecutionCheck::problem(['code' => $code, 'severity' => 'error', 'shot_id' => $shotId, 'actor' => $actor, 't_ms' => 0, 'frame' => 0, 'path' => $path, 'expected' => $expected, 'actual' => $actual, 'message' => $message]);
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Bộ luật đọc trạng thái cầm ở khung đầu ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Bộ luật đọc trạng thái cầm ở khung đầu ('.self::FILE.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
