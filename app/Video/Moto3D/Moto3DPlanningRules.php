<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use RuntimeException;

/**
 * The rule set of the code planner as released (Moto3DPlanningRules-1.0.0.json, format moto-3d-planning-rules-v1):
 * recognition rules (structured conditions on the situation of a step and patterns on its `action` text, each with
 * pass and fail examples), the roles and the parameters each behavior takes from the sources, the parameters left to
 * the layout solver, the allocation policy and the default search budget. This class is the only place the planner
 * reads prose, and it reads only the action text of a step: the clause of the actor, its words against the patterns
 * of the rules, against the words of the props a role may take and against the words of the names of the objects of
 * the set (token equality, no meaning). A clause two behaviors read on the same words is ambiguous; actions on separate
 * words map only to a composite behavior that covers the others; a clause no rule reads is outside the library.
 */
final class Moto3DPlanningRules
{
    public const FILE = 'resources/ai/moto/3d/Moto3DPlanningRules-1.0.0.json';

    public const FORMAT = 'moto-3d-planning-rules-v1';

    /** @var list<string> the structured conditions a recognition rule may set */
    public const CONDITIONS = ['actor', 'work', 'set_kinds', 'vehicle_motion', 'support_change', 'support_by_actor', 'configuration_change', 'rider'];

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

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

    /** @return list<array<string, mixed>> the recognition rules in the order of the file */
    public static function rules(?array $document = null): array
    {
        return array_values(array_filter((array) (($document ?? self::document())['recognition'] ?? []), 'is_array'));
    }

    /** @return ?array{roles: array<string, list<array<string, mixed>>>, parameters: array<string, array<string, mixed>>, open: list<string>} how the planner fills a binding of a behavior; null when the rules do not plan it */
    public static function behavior(string $id, ?array $document = null): ?array
    {
        $row = ($document ?? self::document())['behaviors'][$id] ?? null;

        return is_array($row) ? ['roles' => (array) ($row['roles'] ?? []), 'parameters' => (array) ($row['parameters'] ?? []), 'open' => array_values(array_map('strval', (array) ($row['open'] ?? [])))] : null;
    }

    /** @return array<string, mixed> the allocation policy */
    public static function allocation(): array
    {
        return (array) (self::document()['allocation'] ?? []);
    }

    /** @return array<string, int|float> the default search budget, under what a caller gives */
    public static function budget(array $given = []): array
    {
        $defaults = (array) (self::document()['search']['budget'] ?? []);

        return array_replace($defaults, array_intersect_key(array_filter($given, static fn (mixed $value): bool => is_int($value) || is_float($value)), $defaults));
    }

    /**
     * @return string the part of an action text the actor plays, lower case: the segments (split at ";", "while" and sentence ends) that name the actor, each with the segments after it that name nobody; the whole text for the vehicle, for an actor the text does not name, or a text that names nobody
     */
    public static function clause(string $action, string $actor, ?array $document = null): string
    {
        $text = (array) (($document ?? self::document())['text'] ?? []);
        $idPattern = '/'.(string) ($text['actor_id'] ?? '\bCH[0-9]{2,3}\b').'/i';
        $segments = preg_split('/'.(string) ($text['split'] ?? '\s*;\s*').'/iu', trim($action)) ?: [trim($action)];
        $owners = [];
        $previous = [];

        foreach ($segments as $index => $segment) {
            preg_match_all($idPattern, $segment, $found);
            $ids = array_values(array_unique(array_map('strtoupper', $found[0] ?? [])));
            $owners[$index] = $ids === [] ? $previous : $ids;
            $previous = $owners[$index];
        }

        $mine = [];

        foreach ($segments as $index => $segment) {
            if ($owners[$index] === [] || in_array(strtoupper($actor), $owners[$index], true)) {
                $mine[] = $segment;
            }
        }

        $named = array_filter($owners, static fn (array $ids): bool => in_array(strtoupper($actor), $ids, true)) !== [];

        return self::normalise($actor === 'vehicle' || ! $named ? $action : implode('; ', $mine), $document);
    }

    /** @return string lower case, with the replacements of the rules and single spaces */
    public static function normalise(string $text, ?array $document = null): string
    {
        $replace = (array) ((($document ?? self::document())['text'] ?? [])['replace'] ?? []);
        $text = mb_strtolower(strtr($text, array_map('strval', $replace)));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @return list<string> the words of a text or a name as tokens: lower case, letters and digits, no stopword, no word shorter than the minimum, a plural "s" taken off
     */
    public static function tokens(string $text, ?array $document = null): array
    {
        $rules = (array) (($document ?? self::document())['text'] ?? []);
        $stop = array_flip(array_map('strval', (array) ($rules['stopwords'] ?? [])));
        $min = (int) ($rules['min_token_length'] ?? 3);
        $suffix = (string) ($rules['plural_suffix'] ?? 's');
        $tokens = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::normalise($text, $document)) ?: [] as $word) {
            if ($word === '' || isset($stop[$word]) || mb_strlen($word) < $min) {
                continue;
            }

            if ($suffix !== '' && mb_strlen($word) > $min && str_ends_with($word, $suffix) && ! str_ends_with($word, $suffix.$suffix)) {
                $word = mb_substr($word, 0, -mb_strlen($suffix));
            }

            $tokens[$word] = true;
        }

        return array_keys($tokens);
    }

    /** @return ?array{0: int, 1: int} the byte offset and length of the first match of a rule pattern in a clause, null when it does not match */
    public static function find(string $pattern, string $clause): ?array
    {
        if (preg_match('/'.$pattern.'/iu', $clause, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [(int) $match[0][1], strlen((string) $match[0][0])];
    }

    /**
     * @param  array<string, list<string>>  $props  the props a role may take, each with the words that name it (an empty list: the prop needs no word)
     * @return list<array{prop_id: string, at: int, word: ?string}> the props the clause names, the first named first; a prop that needs no word comes last with at PHP_INT_MAX
     */
    public static function named(string $clause, array $props): array
    {
        $found = [];

        foreach ($props as $propId => $words) {
            if ((array) $words === []) {
                $found[] = ['prop_id' => (string) $propId, 'at' => PHP_INT_MAX, 'word' => null];

                continue;
            }

            $best = null;

            foreach ((array) $words as $word) {
                $at = self::find('\b'.preg_quote((string) $word, '/').'\b', $clause);

                if ($at !== null && ($best === null || $at[0] < $best['at'])) {
                    $best = ['prop_id' => (string) $propId, 'at' => $at[0], 'word' => (string) $word];
                }
            }

            if ($best !== null) {
                $found[] = $best;
            }
        }

        usort($found, static fn (array $a, array $b): int => [$a['at'], $a['prop_id']] <=> [$b['at'], $b['prop_id']]);

        return $found;
    }

    /**
     * @param  list<array{pattern: string, value: mixed}>  $choices
     * @return array{found: bool, value: mixed, pattern: ?string} the value of the first choice whose pattern matches the clause, else the default
     */
    public static function choose(string $clause, array $choices, mixed $default): array
    {
        foreach ($choices as $choice) {
            if (is_array($choice) && self::find((string) $choice['pattern'], $clause) !== null) {
                return ['found' => true, 'value' => $choice['value'], 'pattern' => (string) $choice['pattern']];
            }
        }

        return ['found' => false, 'value' => $default, 'pattern' => null];
    }

    /**
     * Reads the behavior of one clause in its situation.
     *
     * @param  array<string, mixed>  $situation  what the sources say of the step and actor (Moto3DShotPlanner::situation()): actor (person|vehicle), work (list of {operation, part_kinds, start_status, end_status}), set_kinds, vehicle_motion {start, end}, support_change (transfer|removed|null), support_by_actor, configuration_change (joint roles), rider
     * @return array{status: 'ok'|'ambiguous'|'unsupported', behavior_id: ?string, rule_id: ?string, matches: list<array{rule_id: string, behavior_id: string, anchor: string, at: int, length: int}>, reason: string}
     */
    public static function read(string $clause, array $situation, ?array $document = null): array
    {
        $matches = [];

        foreach (self::rules($document) as $rule) {
            if (! self::when((array) ($rule['when'] ?? []), $situation, (string) $rule['behavior_id'])) {
                continue;
            }

            $text = (array) ($rule['text'] ?? []);
            $anchor = self::find((string) ($text['anchor'] ?? ''), $clause);

            if ($anchor === null) {
                continue;
            }

            foreach ((array) ($text['all'] ?? []) as $pattern) {
                if (self::find((string) $pattern, $clause) === null) {
                    continue 2;
                }
            }

            foreach ((array) ($text['none'] ?? []) as $pattern) {
                if (self::find((string) $pattern, $clause) !== null) {
                    continue 2;
                }
            }

            $matches[] = ['rule_id' => (string) $rule['id'], 'behavior_id' => (string) $rule['behavior_id'], 'anchor' => substr($clause, $anchor[0], $anchor[1]), 'at' => $anchor[0], 'length' => $anchor[1], 'covers' => array_values(array_map('strval', (array) ($rule['covers'] ?? [])))];
        }

        $covered = [];

        foreach ($matches as $match) {
            foreach ($match['covers'] as $id) {
                if ($id !== $match['behavior_id']) {
                    $covered[$id] = true;
                }
            }
        }

        $kept = array_values(array_filter($matches, static fn (array $match): bool => ! isset($covered[$match['behavior_id']])));
        $behaviors = array_values(array_unique(array_column($kept, 'behavior_id')));
        $clean = array_map(static fn (array $match): array => array_diff_key($match, ['covers' => true]), $matches);

        if ($behaviors === []) {
            return ['status' => 'unsupported', 'behavior_id' => null, 'rule_id' => null, 'matches' => $clean, 'reason' => $matches === [] ? 'no_rule' : 'covered_only'];
        }

        if (count($behaviors) === 1) {
            return ['status' => 'ok', 'behavior_id' => $behaviors[0], 'rule_id' => $kept[0]['rule_id'], 'matches' => $clean, 'reason' => count($matches) > count($kept) ? 'composite' : 'single'];
        }

        foreach ($kept as $a) {
            foreach ($kept as $b) {
                if ($a['behavior_id'] !== $b['behavior_id'] && $a['at'] < $b['at'] + $b['length'] && $b['at'] < $a['at'] + $a['length']) {
                    return ['status' => 'ambiguous', 'behavior_id' => null, 'rule_id' => null, 'matches' => $clean, 'reason' => 'same_words'];
                }
            }
        }

        return ['status' => 'unsupported', 'behavior_id' => null, 'rule_id' => null, 'matches' => $clean, 'reason' => 'several_actions'];
    }

    /**
     * @param  array<string, mixed>  $when  the structured conditions of a rule
     * @param  array<string, mixed>  $situation  read()
     * @return bool whether the situation meets every condition (work "fits": a work item of the step the fits of the behavior in the library accept)
     */
    public static function when(array $when, array $situation, string $behaviorId): bool
    {
        foreach ($when as $key => $wanted) {
            $ok = match ($key) {
                'actor' => ($situation['actor'] ?? 'person') === $wanted,
                'work' => $wanted !== 'fits' || self::fits($behaviorId, (array) ($situation['work'] ?? [])),
                'set_kinds' => array_intersect((array) $wanted, (array) ($situation['set_kinds'] ?? [])) !== [],
                'vehicle_motion' => in_array($situation['vehicle_motion']['start'] ?? null, (array) ($wanted['start'] ?? []), true) && in_array($situation['vehicle_motion']['end'] ?? null, (array) ($wanted['end'] ?? []), true),
                'support_change' => ($situation['support_change'] ?? null) === $wanted,
                'support_by_actor', 'rider' => (bool) ($situation[$key] ?? false) === (bool) $wanted,
                'configuration_change' => in_array($wanted, (array) ($situation['configuration_change'] ?? []), true),
                default => false,
            };

            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $work  the work items of the step: operation, part_kinds (or part_kind), start_status, end_status
     * @return bool whether one work item meets every fit of the behavior the library gives (a null fit takes anything, an unknown status is not held against it)
     */
    public static function fits(string $behaviorId, array $work): bool
    {
        $fits = (array) (Moto3DBehaviorCatalog::behavior($behaviorId)['fits'] ?? []);

        foreach ($work as $item) {
            $kinds = array_values(array_map('strval', (array) ($item['part_kinds'] ?? (isset($item['part_kind']) ? [$item['part_kind']] : []))));
            $ok = (! is_array($fits['operations'] ?? null) || in_array($item['operation'] ?? null, $fits['operations'], true))
                && (! is_array($fits['part_kinds'] ?? null) || array_intersect($kinds, $fits['part_kinds']) !== [])
                && (! is_array($fits['start_status'] ?? null) || ! is_string($item['start_status'] ?? null) || in_array($item['start_status'], $fits['start_status'], true))
                && (! is_array($fits['end_status'] ?? null) || ! is_string($item['end_status'] ?? null) || in_array($item['end_status'], $fits['end_status'], true));

            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> what is wrong with a rules document: format, a pattern that does not compile, a rule or a behavior the library does not hold, a role or a parameter the behavior does not take, a pass example its rule does not read or a fail example it does (on the text alone), a case whose reading is not the one it expects
     */
    public static function problems(?array $document = null): array
    {
        $document ??= self::document();
        $problems = [];

        if (($document['format'] ?? null) !== self::FORMAT) {
            $problems[] = 'format phải là '.self::FORMAT.'.';
        }

        $ids = [];

        foreach (self::rules($document) as $index => $rule) {
            $id = (string) ($rule['id'] ?? '');

            if ($id === '' || isset($ids[$id])) {
                $problems[] = "luật #{$index} không có id hoặc trùng id {$id}.";
            }

            $ids[$id] = true;

            if (Moto3DBehaviorCatalog::behavior((string) ($rule['behavior_id'] ?? '')) === null || self::behavior((string) $rule['behavior_id'], $document) === null) {
                $problems[] = "luật {$id}: thư viện động tác hoặc khối behaviors không có {$rule['behavior_id']}.";
            }

            foreach (array_keys((array) ($rule['when'] ?? [])) as $key) {
                if (! in_array($key, self::CONDITIONS, true)) {
                    $problems[] = "luật {$id}: điều kiện {$key} không có.";
                }
            }

            $text = (array) ($rule['text'] ?? []);

            foreach ([(string) ($text['anchor'] ?? ''), ...array_map('strval', (array) ($text['all'] ?? [])), ...array_map('strval', (array) ($text['none'] ?? []))] as $pattern) {
                if ($pattern === '' || @preg_match('/'.$pattern.'/iu', '') === false) {
                    $problems[] = "luật {$id}: mẫu {$pattern} không biên dịch được.";
                }
            }

            foreach ((array) ($rule['examples']['pass'] ?? []) as $example) {
                if (! self::textReads($rule, self::clause((string) $example, self::firstActor((string) $example, $document), $document))) {
                    $problems[] = "luật {$id}: ví dụ đạt không đọc được: {$example}";
                }
            }

            foreach ((array) ($rule['examples']['fail'] ?? []) as $example) {
                if (self::textReads($rule, self::clause((string) $example, self::firstActor((string) $example, $document), $document))) {
                    $problems[] = "luật {$id}: ví dụ trượt lại đọc được: {$example}";
                }
            }

            if ((array) ($rule['examples']['pass'] ?? []) === [] || (array) ($rule['examples']['fail'] ?? []) === []) {
                $problems[] = "luật {$id}: cần ít nhất một ví dụ đạt và một ví dụ trượt.";
            }
        }

        foreach ((array) ($document['behaviors'] ?? []) as $behaviorId => $row) {
            $behavior = Moto3DBehaviorCatalog::behavior((string) $behaviorId);

            if ($behavior === null) {
                $problems[] = "behaviors.{$behaviorId}: thư viện động tác không có.";

                continue;
            }

            foreach (array_keys((array) ($row['roles'] ?? [])) as $role) {
                if (! isset($behavior['objects'][$role])) {
                    $problems[] = "behaviors.{$behaviorId}: vai {$role} không có trong thư viện.";
                }
            }

            foreach ([...array_keys((array) ($row['parameters'] ?? [])), ...(array) ($row['open'] ?? [])] as $name) {
                if (! isset($behavior['parameters']['properties'][$name])) {
                    $problems[] = "behaviors.{$behaviorId}: tham số {$name} không có trong thư viện.";
                }
            }
        }

        foreach ((array) ($document['cases'] ?? []) as $index => $case) {
            $read = self::read(self::clause((string) $case['action'], (string) $case['actor'], $document), (array) $case['situation'], $document);
            $got = $read['status'] === 'ok' ? $read['behavior_id'] : ($read['status'] === 'ambiguous' ? 'planner.ambiguous_binding' : 'planner.unsupported_action');

            if ($got !== $case['expect']) {
                $problems[] = "ca #{$index} ({$case['action']}): đọc ra {$got}, cần {$case['expect']}.";
            }
        }

        return $problems;
    }

    /** @return bool whether the text patterns of a rule read a clause (anchor, all, none), its structured conditions aside */
    public static function textReads(array $rule, string $clause): bool
    {
        $text = (array) ($rule['text'] ?? []);

        if (self::find((string) ($text['anchor'] ?? ''), $clause) === null) {
            return false;
        }

        foreach ((array) ($text['all'] ?? []) as $pattern) {
            if (self::find((string) $pattern, $clause) === null) {
                return false;
            }
        }

        foreach ((array) ($text['none'] ?? []) as $pattern) {
            if (self::find((string) $pattern, $clause) !== null) {
                return false;
            }
        }

        return true;
    }

    /** @return string the first actor id an example names, "vehicle" when it names none */
    private static function firstActor(string $text, array $document): string
    {
        return preg_match('/'.(string) ($document['text']['actor_id'] ?? '\bCH[0-9]{2,3}\b').'/i', $text, $match) === 1 ? strtoupper($match[0]) : 'vehicle';
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Bộ luật lập kế hoạch 3D ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Bộ luật lập kế hoạch 3D ('.self::FILE.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
