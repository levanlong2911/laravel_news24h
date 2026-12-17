<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoShotFilmSource;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

final class Moto3DFilmSet
{
    public const FILE = 'resources/ai/moto/3d/Moto3DFilmSetRules-1.6.0.json';

    public const FORMAT = 'moto-3d-film-set-rules-v1';

    public const VERSION = 'moto-3d-film-set-v3';

    /** @var float the step between the spots of a top an object set on it is tried at (freeOnTop()), in metres */
    public const STACK_STEP_M = 0.01;

    /** @var string a reference written in a text: a kind, a colon and an id, the last segment of the id captured */
    public const ID_IN_TEXT = '/(?<![\p{L}\p{N}_:\/])[a-z_]+:(?:[A-Za-z0-9_\-]+\/)*([A-Za-z0-9_\-]+)/u';

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

    /** @var array<string, array<string, mixed>> layouts by the hash of the location, the vehicle box and the sizes chosen */
    private static array $layouts = [];

    /** @var array<string, array<string, mixed>> the sizes chosen (sizing()) by the hash of the location, the vehicle box, the model and the shots of the location */
    private static array $sizings = [];

    /** @return array<string, mixed> the rules as released */
    public static function rules(): array
    {
        return self::load()['document'];
    }

    /** @return string "sha256:" and the hash of the rules file as released */
    public static function sha256(): string
    {
        return self::load()['sha256'];
    }

    /** @return array{version: string, sha256: string, layout: string} */
    public static function pin(): array
    {
        return ['version' => (string) self::rules()['version'], 'sha256' => self::sha256(), 'layout' => self::VERSION];
    }

    /** @param array<string, mixed> $shot a shot of the film handoff @return bool whether the set of the shot is built here, from its location; a shot that pins a floor plan (environment.uses, MotoLocationLayout) stands in that floor plan, and nothing of this class is laid out for it */
    public static function builds(array $shot): bool
    {
        return ! is_array($shot['environment']['uses'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff (environment.place, appearance, states)
     * @return list<array{ref: string, kind: string, problem: ?string}> every prop, object, zone and feature the shot shows or aims at, with why no profile reads it (null when one does); no model is needed to know that
     */
    public static function resolvable(array $shot): array
    {
        $location = self::placeOf($shot);
        $data = self::appearance($shot);
        $out = [];

        foreach (self::namedRefs($shot) as $ref) {
            $kind = explode(':', $ref, 2)[0];
            $problem = match ($kind) {
                'prop' => isset($data[$ref]) ? self::propProfile((array) $data[$ref], $data, $shot)['problem'] : "{$ref}: shot không có dữ liệu đạo cụ (appearance) để chọn profile.",
                'object' => self::objectOf($location, $ref) === null ? "{$ref}: địa điểm của shot không có đồ vật này." : null,
                'zone' => self::zoneOf($location, $ref) === null ? "{$ref}: địa điểm của shot không có vùng này." : null,
                'feature' => self::featureParts($data[$ref] ?? null) === [] ? "{$ref}: shot không có danh sách part của feature này (appearance)." : null,
                default => null,
            };
            $out[] = ['ref' => $ref, 'kind' => $kind, 'problem' => $problem];
        }

        return $out;
    }

    /**
     * @param  mixed  $behaviorId  the behavior the source pins for an action
     * @return bool whether a range of that behavior's action clock is played across a cut when no recipe plays it (continuation.behaviors of the rules)
     */
    public static function carriesAcrossCut(mixed $behaviorId): bool
    {
        return is_string($behaviorId) && in_array($behaviorId, (array) (self::rules()['continuation']['behaviors'] ?? []), true);
    }

    /**
     * @param  array<string, mixed>  $action  a source action of the handoff
     * @param  callable(string): ?string  $componentType  the component type the set builds for an object reference, null when none
     * @return ?array<string, mixed> the first recipe of the rules whose source behavior and operation are those of the action and whose when holds (role_component, role_conversion, execution: the fields of the execution, subjects: the kinds of subject_refs, subjectKinds()); null when none
     */
    public static function recipe(array $action, callable $componentType, array $shot = []): ?array
    {
        foreach (self::recipeCandidates($action, $componentType) as $recipe) {
            if (! is_array($recipe['when']['text'] ?? null)) {
                return $recipe;
            }

            $evidence = self::textEvidence((array) $recipe['when']['text'], $action, $shot);

            if ($evidence['for'] !== [] && $evidence['against'] === [] && ($evidence['hands'] !== 'both' || ($recipe['when']['text']['hands'] ?? 'one') === 'both')) {
                return $recipe;
            }
        }

        return null;
    }

    public static function recipeConflict(array $action, callable $componentType, array $shot): ?array
    {
        foreach (self::recipeCandidates($action, $componentType) as $recipe) {
            $evidence = is_array($recipe['when']['text'] ?? null) ? self::textEvidence((array) $recipe['when']['text'], $action, $shot) : null;
            $kind = match (true) {
                $evidence === null || $evidence['for'] === [] => null,
                $evidence['against'] !== [] => 'conflict',
                $evidence['hands'] === 'both' && ($recipe['when']['text']['hands'] ?? 'one') !== 'both' => 'two_hands',
                default => null,
            };

            if ($kind !== null) {
                return ['kind' => $kind, 'recipe_id' => (string) $recipe['id'], 'behavior_id' => (string) ($recipe['behavior_id'] ?? '')] + $evidence;
            }
        }

        return null;
    }

    private static function recipeCandidates(array $action, callable $componentType): array
    {
        $bindings = array_column(array_values(array_filter((array) ($action['execution']['bindings'] ?? []), 'is_array')), null, 'behavior_role');
        $out = [];

        foreach ((array) (self::rules()['recipes']['list'] ?? []) as $recipe) {
            if (($recipe['source_behavior'] ?? null) !== ($action['execution']['behavior_id'] ?? null) || (($recipe['operation'] ?? null) !== null && $recipe['operation'] !== ($action['operation'] ?? null))) {
                continue;
            }

            $component = $recipe['when']['role_component'] ?? null;
            $conversion = $recipe['when']['role_conversion'] ?? null;

            if (is_array($component) && ! in_array($componentType((string) ($bindings[$component['role']]['staging_ref'] ?? '')), (array) $component['types'], true)) {
                continue;
            }

            if (is_array($conversion) && (($bindings[$conversion['role']]['conversion'] ?? null) !== $conversion['conversion'] || ! str_starts_with((string) ($bindings[$conversion['role']]['staging_ref'] ?? ''), 'prop:'))) {
                continue;
            }

            $subjects = $recipe['when']['subjects'] ?? null;

            if (is_array($subjects)) {
                ksort($subjects);
            }

            if (! self::executionFits((array) ($recipe['when']['execution'] ?? []), (array) ($action['execution'] ?? [])) || (is_array($subjects) && self::subjectKinds($action) !== $subjects)) {
                continue;
            }

            $out[] = $recipe;
        }

        return $out;
    }

    public static function textEvidence(array $rule, array $action, array $shot): array
    {
        $refs = array_map('strval', (array) ($action['subject_refs'] ?? []));
        $person = array_values(preg_grep('/^character:CH[0-9]{2}$/', $refs))[0] ?? null;
        $part = array_values(preg_grep('/^part:P[0-9]{2,3}$/', $refs))[0] ?? null;
        $text = (array) (self::rules()['text'] ?? []);
        $stop = (array) ($text['stop'] ?? []);
        $names = ($rule['part_name'] ?? false) === true && $part !== null ? array_values(array_diff(self::words((string) (self::appearance($shot)[$part]['name'] ?? '')), $stop)) : [];
        $contact = (array) ($rule['contact'] ?? []);
        $texts = [];

        foreach ((array) ($rule['fields'] ?? []) as $field) {
            if ($field === 'person_condition') {
                foreach (['frames.first', 'before'] as $moment) {
                    $states = $moment === 'before' ? ($shot['states']['before'] ?? []) : ($shot['states']['frames']['first'] ?? []);
                    $texts["states/{$moment}/placements/{$person}/condition"] = $person === null ? null : ($states['placements'][$person]['condition'] ?? null);
                }

                continue;
            }

            $texts[(string) $field] = $action[$field] ?? null;
        }

        $for = [];
        $against = [];
        $handCount = null;
        $effectorsOf = [];

        foreach ((array) (self::rules()['visibility']['body_parts']['parts'] ?? []) as $bodyPart) {
            foreach ((array) ($bodyPart['phrases'] ?? []) as $phrase) {
                $effectorsOf[implode(' ', array_map('strval', (array) $phrase))] = array_map('strval', (array) ($bodyPart['effectors'] ?? []));
            }
        }

        $hands = [...array_map(static fn (string $word): array => [$word], array_map('strval', (array) ($rule['hand'] ?? []))), ...array_map(static fn (string $phrase): array => explode(' ', $phrase), array_keys($effectorsOf))];

        foreach ($texts as $field => $value) {
            if (! is_string($value)) {
                continue;
            }

            $said = ['field' => $field, 'text' => $value];
            $negative = [];

            foreach (self::textClauses($value) as $index => $clause) {
                foreach (self::touches([], $clause['words'], $contact, $text) as $row) {
                    $before = array_slice($clause['words'], 0, $row['at']);
                    $pronoun = array_intersect($row['object'], (array) ($text['pronouns'] ?? [])) !== [] && self::names($before, $names);

                    if ($row['contact'] === 'against' && (self::names($row['object'], $names) || $pronoun)) {
                        $negative[$index] = $row;
                    }
                }
            }

            $mentions = self::textMentions($value, ['hand' => $hands], $contact);
            $positive = array_filter($mentions, static fn (array $mention): bool => $mention['contact'] === 'for' && ! isset($negative[$mention['clause']]) && self::names($mention['object'], $names));

            if ($positive !== []) {
                $for[] = $said;
            }

            $sides = [];

            foreach ($positive as $mention) {
                $sides = $mention['either'] ? $sides : array_values(array_unique([...$sides, ...($effectorsOf[$mention['phrase']] ?? [])]));
                $plural = preg_match('/\b(hands|palms)\b/', $mention['phrase']) === 1 || array_intersect(array_slice($mention['words'], max(0, $mention['at'] - 3), 3), ['both', 'two']) !== [];
                $handCount = $plural || $handCount === 'both' || count($sides) > 1 ? 'both' : 'one';
            }

            if ($negative !== []) {
                $against[] = $said;
            }
        }

        return ['for' => $for, 'against' => $against, 'hands' => $handCount];
    }

    public static function textMentions(string $text, array $phrases, array $contact = []): array
    {
        $rules = (array) (self::rules()['text'] ?? []);
        $negators = (array) ($rules['negators'] ?? []);
        $clauses = self::textClauses($text);
        $founds = [];

        foreach ($clauses as $index => $clause) {
            $words = $clause['words'];
            $found = [];

            for ($at = 0; $at < count($words);) {
                $best = null;

                foreach ($phrases as $key => $list) {
                    foreach ((array) $list as $phrase) {
                        $phrase = array_values((array) $phrase);

                        if ($phrase !== [] && array_slice($words, $at, count($phrase)) === $phrase && ($best === null || count($phrase) > count($best[1]))) {
                            $best = [(string) $key, $phrase];
                        }
                    }
                }

                if ($best === null) {
                    $at++;

                    continue;
                }

                $last = $found === [] ? null : count($found) - 1;

                if ($last !== null && $found[$last]['key'] === $best[0] && $found[$last]['end'] === $at) {
                    $found[$last]['end'] = $at + count($best[1]);
                    $found[$last]['phrase'] = implode(' ', array_slice($words, $found[$last]['at'], $found[$last]['end'] - $found[$last]['at']));
                } else {
                    $found[] = ['key' => $best[0], 'at' => $at, 'end' => $at + count($best[1]), 'phrase' => implode(' ', $best[1])];
                }

                $at += count($best[1]);
            }

            $founds[$index] = $found;
        }

        $stop = (array) ($rules['stop'] ?? []);
        $coordinators = (array) ($rules['coordinators'] ?? []);
        $alternatives = (array) ($rules['alternatives'] ?? []);
        $joins = [...$coordinators, ...$alternatives];
        $out = [];
        $lent = null;

        foreach ($clauses as $index => $clause) {
            $words = $clause['words'];
            $found = $founds[$index];

            if ($found === []) {
                $opening = self::relationIn($words, $rules);
                $lent = ($opening['at'] ?? null) === 0 ? $opening : null;

                continue;
            }

            $scopes = [];
            $leads = [];

            foreach ($found as $k => $mention) {
                $scope = array_slice($words, $mention['end'], ($found[$k + 1]['at'] ?? count($words)) - $mention['end']);
                $next = $clauses[$index + 1] ?? null;

                if (! isset($found[$k + 1]) && array_diff($scope, $stop) === [] && $next !== null && $next['sentence'] === $clause['sentence'] && $founds[$index + 1] === []) {
                    $scope = [...$scope, ...$next['words']];
                }

                $scopes[$k] = $scope;
                $leads[$k] = match (true) {
                    in_array($words[$mention['at']], $negators, true) => [$words[$mention['at']]],
                    $mention['at'] > 0 && in_array($words[$mention['at'] - 1], $negators, true) => [$words[$mention['at'] - 1]],
                    default => [],
                };
            }

            $either = array_fill(0, count($found), false);

            for ($k = count($found) - 2; $k >= 0; $k--) {
                if (array_intersect($scopes[$k], $joins) !== [] && array_diff($scopes[$k], [...$stop, ...$joins]) === []) {
                    $alternative = array_intersect($scopes[$k], $alternatives) !== [];
                    $either[$k + 1] = $either[$k + 1] || $alternative;
                    $either[$k] = $either[$k + 1];
                    $leads[$k] = $leads[$k] !== [] ? $leads[$k] : array_values(array_intersect($scopes[$k], $negators));
                    $scopes[$k] = $scopes[$k + 1];
                }
            }

            foreach ($found as $k => $mention) {
                $touch = self::touches($leads[$k], $scopes[$k], $contact, $rules)[0] ?? null;
                $relation = self::relationIn($scopes[$k], $rules) ?? $lent;
                $out[] = [
                    'key' => $mention['key'], 'phrase' => $mention['phrase'], 'clause' => $index, 'sentence' => $clause['sentence'], 'stage' => $clause['stage'], 'at' => $mention['at'], 'words' => $words, 'scope' => $scopes[$k],
                    'visibility' => self::visibilityIn($leads[$k], $scopes[$k], $rules), 'occluder' => self::occluderWords($scopes[$k]), 'contact' => $touch['contact'] ?? null, 'object' => $touch['object'] ?? [], 'relation' => $relation, 'either' => $either[$k],
                ];
            }

            $lent = null;
        }

        return $out;
    }

    private static function visibilityIn(array $lead, array $scope, array $rules): ?string
    {
        $partly = static fn (array $words, int $at): bool => $at > 0 && in_array($words[$at - 1], (array) ($rules['partial'] ?? []), true);
        $denied = static fn (array $words, int $at): bool => $lead !== [] || self::negatedAt($words, $at, $rules);

        foreach ((array) ($rules['negations']['absent'] ?? []) as $phrase) {
            $at = self::phraseAt($scope, (array) $phrase);

            if ($at !== null) {
                return match (true) {
                    $denied($scope, $at) => 'framed',
                    $partly($scope, $at) => 'partial',
                    default => 'absent',
                };
            }
        }

        foreach ($scope as $at => $word) {
            if (in_array($word, (array) ($rules['hidden'] ?? []), true) && ! self::attributive($scope, $at, $rules)) {
                return match (true) {
                    $denied($scope, $at) => 'seen',
                    $partly($scope, $at) => 'partial',
                    default => 'hidden',
                };
            }
        }

        foreach ($scope as $at => $word) {
            if (! in_array($word, (array) ($rules['visible'] ?? []), true) || self::attributive($scope, $at, $rules)) {
                continue;
            }

            if ($denied($scope, $at)) {
                return 'hidden';
            }

            if ($partly($scope, $at)) {
                return 'partial';
            }
        }

        return $lead !== [] && in_array($lead[0], ['no', 'without'], true) ? 'hidden' : null;
    }

    private static function touches(array $lead, array $scope, array $contact, array $rules): array
    {
        $contact = $contact === [] ? (array) ($rules['contact'] ?? []) : $contact;
        $negators = (array) ($rules['negators'] ?? []);
        $out = [];

        foreach ($scope as $at => $word) {
            foreach ((array) ($rules['separations'] ?? []) as $phrase) {
                if (array_slice($scope, $at, count((array) $phrase)) === array_values((array) $phrase)) {
                    $out[] = ['contact' => 'against', 'at' => $at, 'object' => array_slice($scope, $at + count((array) $phrase))];

                    continue 2;
                }
            }

            if (in_array($word, $contact, true)) {
                $negated = ($lead !== [] && $at <= 3) || array_intersect(array_slice($scope, max(0, $at - 3), min(3, $at)), $negators) !== [];
                $out[] = ['contact' => $negated ? 'against' : 'for', 'at' => $at, 'object' => array_slice($scope, $at + 1)];
            }
        }

        return $out;
    }

    private static function relationIn(array $scope, array $rules): ?array
    {
        foreach (array_keys($scope) as $at) {
            foreach ((array) ($rules['temporal'] ?? []) as $kind => $list) {
                foreach ((array) $list as $entry) {
                    $phrase = array_values((array) $entry);

                    if (array_slice($scope, $at, count($phrase)) === $phrase) {
                        $words = array_slice($scope, $at + count($phrase));

                        return ['kind' => (string) $kind, 'at' => $at, 'words' => $words, 'passive' => array_intersect($words, (array) ($rules['passive'] ?? [])) !== []];
                    }
                }
            }
        }

        return null;
    }

    private static function names(array $words, array $names): bool
    {
        return $names === [] ? $words !== [] : array_intersect($words, $names) !== [];
    }

    public static function textClauses(string $text): array
    {
        $text = self::idText($text);
        $rules = (array) (self::rules()['text'] ?? []);
        $breaks = implode('', array_map(static fn (string $mark): string => preg_quote($mark, '/'), (array) ($rules['breaks'] ?? [])));
        $sequence = (array) ($rules['sequence'] ?? []);
        $contraction = (string) ($rules['contraction'] ?? '');
        $ends = (array) ($rules['sentence_breaks'] ?? []);
        $out = [];
        $stage = 0;
        $sentence = 0;

        foreach ($breaks === '' ? [$text] : (preg_split('/(['.$breaks.']+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: []) as $n => $piece) {
            if ($breaks !== '' && $n % 2 === 1) {
                $sentence += array_intersect(mb_str_split($piece), $ends) === [] ? 0 : 1;

                continue;
            }

            $words = [];

            foreach (self::words($piece) as $word) {
                if ($word === $contraction && $words !== []) {
                    $words[] = 'not';

                    continue;
                }

                if (in_array($word, $sequence, true)) {
                    if ($words !== []) {
                        $out[] = self::clause($words, $stage, $rules) + ['sentence' => $sentence];
                        $words = [];
                    }

                    $stage++;

                    continue;
                }

                $words[] = $word;
            }

            if ($words !== []) {
                $out[] = self::clause($words, $stage, $rules) + ['sentence' => $sentence];
            }
        }

        return $out;
    }

    public static function textSubjects(string $text): array
    {
        $rules = (array) (self::rules()['text'] ?? []);
        $clauses = self::textClauses($text);
        $groups = [[]];

        $ends = [...(array) ($rules['relations'] ?? []), ...(array) ($rules['passive'] ?? []), ...(array) ($rules['visible'] ?? []), ...(array) ($rules['hidden'] ?? []), ...(array) ($rules['partial'] ?? []), ...(array) ($rules['negators'] ?? []), ...(array) ($rules['co_focus'] ?? [])];

        $named = [...(array) ($rules['visible'] ?? []), ...(array) ($rules['hidden'] ?? []), ...(array) ($rules['partial'] ?? [])];

        foreach ($clauses === [] || in_array($clauses[0]['negation'], ['absent', 'hidden'], true) ? [] : $clauses[0]['words'] as $at => $word) {
            if (in_array($word, $ends, true) && ! (in_array($word, $named, true) && self::attributive($clauses[0]['words'], $at, $rules))) {
                break;
            }

            if ($word === 'and') {
                $groups[] = [];
            } elseif (! in_array($word, (array) ($rules['stop'] ?? []), true)) {
                $groups[count($groups) - 1][] = $word;
            }
        }

        return array_values(array_filter($groups, static fn (array $group): bool => $group !== []));
    }

    private static function attributive(array $words, int $at, array $rules): bool
    {
        $before = $at - 1;

        if ($before >= 0 && in_array($words[$before], (array) ($rules['partial'] ?? []), true)) {
            $before--;
        }

        return $before >= 0 && in_array($words[$before], (array) ($rules['determiners'] ?? []), true);
    }

    public static function phraseAt(array $words, array $phrase): ?int
    {
        $phrase = array_values($phrase);

        for ($at = 0; $phrase !== [] && $at + count($phrase) <= count($words); $at++) {
            if (array_slice($words, $at, count($phrase)) === $phrase) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $words  the words of a clause or of the scope of a mention
     * @return list<string> the words of the thing the text says hides the subject (partially obscured by the tank: [tank]): the words after the by that follows a word of hidden, to the next word that ends a noun phrase, less the words of stop; empty when the text names none or denies the hiding
     */
    public static function occluderWords(array $words): array
    {
        $rules = (array) (self::rules()['text'] ?? []);
        $ends = [...(array) ($rules['relations'] ?? []), ...(array) ($rules['passive'] ?? []), ...(array) ($rules['visible'] ?? []), ...(array) ($rules['hidden'] ?? []), ...(array) ($rules['partial'] ?? []), ...(array) ($rules['negators'] ?? []), ...(array) ($rules['coordinators'] ?? []), ...(array) ($rules['alternatives'] ?? [])];

        foreach ($words as $at => $word) {
            if (! in_array($word, (array) ($rules['hidden'] ?? []), true) || self::attributive($words, $at, $rules) || self::negatedAt($words, $at, $rules) || ($words[$at + 1] ?? null) !== 'by') {
                continue;
            }

            $found = [];

            for ($k = $at + 2; $k < count($words) && ! in_array($words[$k], $ends, true); $k++) {
                if (! in_array($words[$k], (array) ($rules['stop'] ?? []), true)) {
                    $found[] = $words[$k];
                }
            }

            return $found;
        }

        return [];
    }

    private static function negatedAt(array $words, int $at, array $rules): bool
    {
        return array_intersect(array_slice($words, max(0, $at - 3), min(3, $at)), (array) ($rules['negators'] ?? [])) !== [];
    }

    private static function clause(array $words, int $stage, array $rules): array
    {
        $negation = null;
        $denied = false;
        $partial = (array) ($rules['partial'] ?? []);
        $negators = (array) ($rules['negators'] ?? []);

        foreach (['absent', 'hidden'] as $kind) {
            foreach ((array) ($rules['negations'][$kind] ?? []) as $phrase) {
                $phrase = array_values((array) $phrase);
                $at = $negation === null && ! $denied ? self::phraseAt($words, $phrase) : null;

                if ($at === null || self::attributive($words, $at, $rules)) {
                    continue;
                }

                if (! in_array($phrase[0] ?? null, $negators, true) && self::negatedAt($words, $at, $rules)) {
                    $denied = true;

                    continue;
                }

                $negation = $at > 0 && in_array($words[$at - 1], $partial, true) ? 'partial' : $kind;
            }
        }

        foreach ($negation === null ? $words : [] as $at => $word) {
            if ($at > 0 && in_array($word, (array) ($rules['visible'] ?? []), true) && in_array($words[$at - 1], $partial, true) && ! self::attributive($words, $at, $rules)) {
                $negation = 'partial';

                break;
            }
        }

        return ['words' => $words, 'stage' => $stage, 'negation' => $negation];
    }

    /**
     * @param  array<string, mixed>  $wanted  when.execution of a recipe: the value each execution field of the action must have
     * @param  array<string, mixed>  $execution  the execution of the source action
     * @return bool whether every field the recipe names has that value (strictly); true when it names none
     */
    private static function executionFits(array $wanted, array $execution): bool
    {
        foreach ($wanted as $field => $value) {
            if (! array_key_exists((string) $field, $execution) || $execution[$field] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $action  a source action of the handoff
     * @return array<string, int> how many subject_refs of each kind the action has (the kind before the colon, vehicle for vehicle), sorted by kind, each reference counted once; a subject that is not a text counts as kind invalid
     */
    public static function subjectKinds(array $action): array
    {
        $kinds = [];

        foreach (array_unique(array_map(static fn (mixed $ref): string => is_string($ref) ? $ref : "\0", (array) ($action['subject_refs'] ?? []))) as $ref) {
            $kind = $ref === "\0" || $ref === '' ? 'invalid' : ($ref === 'vehicle' ? 'vehicle' : explode(':', $ref, 2)[0]);
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
        }

        ksort($kinds);

        return $kinds;
    }

    /**
     * @param  array<string, mixed>  $recipe  recipe()
     * @param  array<string, mixed>  $action  a source action of the handoff
     * @return array<string, array{from: string, source_role: ?string, given: ?string, optional: bool}>
     */
    public static function recipeRoleSources(array $recipe, array $action): array
    {
        $bindings = array_column(array_values(array_filter((array) ($action['execution']['bindings'] ?? []), 'is_array')), null, 'behavior_role');
        $sources = [];

        foreach ((array) ($recipe['roles'] ?? []) as $role => $rule) {
            $from = (string) ($rule['from'] ?? '');
            $sourceRole = in_array($from, ['source_role', 'source_staging'], true) ? (string) ($rule['role'] ?? '') : null;
            $binding = $sourceRole === null ? null : ($bindings[$sourceRole] ?? null);
            $given = is_array($binding) ? ($from === 'source_role' ? ($binding['ref'] ?? null) : ($binding['staging_ref'] ?? null)) : null;
            $sources[(string) $role] = [
                'from' => $from,
                'source_role' => $sourceRole,
                'given' => is_string($given) && $given !== '' ? $given : null,
                'optional' => ($rule['optional'] ?? false) === true,
            ];
        }

        return $sources;
    }

    /**
     * @param  array<string, mixed>  $recipe  recipe()
     * @param  array<string, mixed>  $action  a source action of the handoff
     * @return list<mixed> the rows of execution.missing still missing
     */
    public static function recipeUnfilled(array $recipe, array $action): array
    {
        $sources = self::recipeRoleSources($recipe, $action);

        return array_values(array_filter((array) ($action['execution']['missing'] ?? []), static function (mixed $row) use ($sources): bool {
            if (! is_array($row)) {
                return true;
            }

            $sourceRole = (string) ($row['behavior_role'] ?? '');

            foreach ($sources as $role => $source) {
                if ($source['from'] === 'source_staging' && $source['source_role'] === $sourceRole && $source['given'] !== null) {
                    return false;
                }

                if ($role === $sourceRole && $source['source_role'] === null) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @return ?string the component type the set builds for an object of the location of the shot (its object profile), null when the location has no such object or the profile builds none
     */
    public static function componentTypeOf(array $shot, string $ref): ?string
    {
        $object = self::objectOf(self::placeOf($shot), $ref);
        $type = $object === null ? null : (self::objectProfile($object)['component_type'] ?? null);

        return is_string($type) ? $type : null;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  array<string, mixed>  $model  the 3D model of the shot (manifest with the extents of its parts)
     * @param  list<array<string, mixed>>  $shots  every shot of the film handoff; those at the location of the shot choose the sizes of its objects with it (sizing()); none, the shot alone
     * @return array{location: ?array<string, mixed>, registry: list<array<string, mixed>>, problems: list<array<string, mixed>>, layout_problems: list<array<string, mixed>>, assumptions: list<array{path: string, value: mixed, basis: string}>, pin: array<string, string>} the location as the environment catalogue reads it (kind, dimensions, zones with footprints, objects with runtime ids, footprints and heights, film_set), the registry of the shot, what could not be resolved (problems, by reference) and the objects the top the source puts them on has no free spot for (layout_problems: planner.no_room, standOnTop(), with the sizes that are fixed and the choices tried)
     */
    public static function forShot(array $shot, array $model, array $shots = []): array
    {
        $location = self::placeOf($shot);

        if ($location === null) {
            return ['location' => null, 'registry' => [], 'problems' => [], 'layout_problems' => [], 'assumptions' => [], 'pin' => self::pin()];
        }

        $vehicle = self::vehicleBox($model);
        $siblings = self::shotsAt($shot, $shots);
        $sizingKey = CanonicalJson::hash(['location' => $location, 'vehicle' => $vehicle, 'rules' => self::sha256(), 'parts' => $model['manifest']['parts'] ?? [], 'shots' => array_map(static fn (array $row): array => [$row['id'] ?? null, self::firstPlacements($row), self::namedRefs($row), self::appearance($row)], $siblings)]);
        $sizing = self::$sizings[$sizingKey] ??= self::sizing($location, $vehicle, $siblings, $model);
        $base = self::layoutOf($location, $vehicle, $sizing['sizes']);
        $zoneOfShot = is_string($shot['uses'][0]['zone'] ?? null) ? $shot['uses'][0]['zone'] : null;
        $registry = $base['registry'];
        $assumptions = $base['assumptions'];
        $problems = $base['problems'];
        $layoutProblems = array_map(static fn (array $problem): array => self::withSizing($problem, $sizing, $base['objects']), $base['layout_problems']);
        $data = self::appearance($shot);
        $shotProps = self::propsOf($shot);
        $props = $shotProps['records'];

        foreach (self::namedRefs($shot) as $ref) {
            if (str_starts_with($ref, 'prop:')) {
                if (isset($shotProps['problems'][$ref])) {
                    $problems[] = self::problem('film_set.profile_missing', $ref, $shotProps['problems'][$ref]);

                    continue;
                }

                $registry[] = $shotProps['records'][$ref];
                $assumptions = [...$assumptions, ...$shotProps['assumptions'][$ref]];
            } elseif (str_starts_with($ref, 'feature:')) {
                $parts = self::featureParts($data[$ref] ?? null);

                if ($parts === []) {
                    $problems[] = self::problem('film_set.profile_missing', $ref, "{$ref}: shot không có danh sách part của feature này.");

                    continue;
                }

                $registry[] = self::record($ref, 'feature', null, ['profile_id' => 'part_union'], ['members' => array_map(static fn (string $id): string => 'part:'.$id, $parts), 'provenance' => [['field' => 'members', 'source' => "appearance/{$ref}/data/parts"]]]);
            }
        }

        $staged = self::staged($base['objects'], $shot, $model, $props);
        $objects = $staged['objects'];

        foreach ($staged['stacked'] as $subject => $stack) {
            $anchor = (string) $stack['placement']['anchor_ref'];

            if ($stack['stood']['problem'] !== null) {
                $layoutProblems[] = self::withSizing($stack['stood']['problem'], $sizing, $objects);

                continue;
            }

            $assumptions[] = ['path' => "film_set.objects.{$subject}.transform", 'value' => $objects[$subject]['transform']['position'], 'basis' => "Khung đầu của shot đặt {$subject} {$stack['placement']['relation']} {$anchor}; vị trí lấy mặt đỡ của {$anchor} theo profile".self::movedText($stack['stood'], $anchor).'.'];
        }

        foreach ($registry as $index => $record) {
            if (isset($objects[$record['semantic_ref']])) {
                $registry[$index] = array_replace($record, array_intersect_key($objects[$record['semantic_ref']], array_flip(['transform', 'bounds', 'anchors', 'present', 'parent_ref'])));
            }
        }

        $registry[] = self::record('location:'.(string) $location['id'], 'location', null, ['profile_id' => 'set_frame'], ['transform' => ['position' => [0.0, 0.0, 0.0], 'heading_deg' => 0.0], 'provenance' => [['field' => 'frame', 'source' => 'environment.instance (FLOOR corner at the origin)']]]);
        $zones = [];

        foreach ($base['zones'] as $zone) {
            $zone['kind'] = $zone['id'] === $zoneOfShot ? (string) self::rules()['zones']['shot_zone_kind'] : $zone['kind'];
            $zones[] = $zone;
        }

        $converted = [
            'id' => (string) $location['id'],
            'name' => (string) ($location['name'] ?? ''),
            'kind' => $base['kind'],
            'setting' => (string) ($location['setting'] ?? 'interior'),
            'space' => $location['space'] ?? null,
            'dimensions' => $base['dimensions'],
            'zones' => $zones,
            'set_design' => [
                'architecture' => [],
                'objects' => array_values(array_map(static fn (array $object): array => $object['component'], array_filter($objects, static fn (array $object): bool => $object['built'] && $object['present']))),
            ],
            'film_set' => ['version' => self::VERSION, 'rules' => self::pin(), 'location_id' => (string) $location['id'], 'shot_zone' => $zoneOfShot],
        ];

        foreach ($converted['set_design']['objects'] as $index => $component) {
            $converted['set_design']['objects'][$index]['footprint'] = $objects[$component['semantic_ref']]['footprint'];
            $converted['set_design']['objects'][$index]['elevation_m'] = $objects[$component['semantic_ref']]['transform']['position'][1];
        }

        return ['location' => $converted, 'registry' => $registry, 'problems' => $problems, 'layout_problems' => $layoutProblems, 'assumptions' => $assumptions, 'pin' => self::pin()];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  list<array<string, mixed>>  $shots  every shot of the film handoff
     * @return list<array<string, mixed>> the shots of the handoff at the location of the shot, in their order, the shot itself in place of its own row (first when the handoff does not hold it)
     */
    private static function shotsAt(array $shot, array $shots): array
    {
        $place = (string) (self::placeOf($shot)['id'] ?? '');
        $out = [];
        $seen = false;

        foreach ($shots as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (($row['id'] ?? null) === ($shot['id'] ?? null)) {
                $out[] = $shot;
                $seen = true;
            } elseif ((string) (self::placeOf($row)['id'] ?? '') === $place) {
                $out[] = $row;
            }
        }

        return $seen ? $out : [$shot, ...$out];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @return array{records: array<string, array<string, mixed>>, problems: array<string, string>, assumptions: array<string, list<array<string, mixed>>>} by reference, the registry record of every prop the shot names (propProfile()), why no profile reads one, and the assumptions of each record
     */
    private static function propsOf(array $shot): array
    {
        $data = self::appearance($shot);
        $out = ['records' => [], 'problems' => [], 'assumptions' => []];

        foreach (self::namedRefs($shot) as $ref) {
            if (! str_starts_with($ref, 'prop:')) {
                continue;
            }

            $profile = self::propProfile((array) ($data[$ref] ?? []), $data, $shot);

            if ($profile['problem'] !== null) {
                $out['problems'][$ref] = $profile['problem'];

                continue;
            }

            $out['records'][$ref] = $profile['record'];
            $out['assumptions'][$ref] = $profile['assumptions'];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $objects  the objects of the layout of the location by semantic reference
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  array<string, mixed>  $model  the 3D model of the shot (manifest with the extents of its parts)
     * @param  array<string, array<string, mixed>>  $props  the registry records of the props of the shot by reference (propsOf())
     * @return array{objects: array<string, array<string, mixed>>, stacked: array<string, array{placement: array<string, mixed>, stood: array<string, mixed>}>} the objects as the first frame of the shot shows them (absent hidden, present shown, one it puts on or in a built object stood on the top of that object, standOnTop()), and by object the placement that stands it on a top with how it stood
     */
    private static function staged(array $objects, array $shot, array $model, array $props): array
    {
        $stacked = [];

        foreach (self::firstPlacements($shot) as $subject => $placement) {
            if (! str_starts_with($subject, 'object:') || ! isset($objects[$subject])) {
                continue;
            }

            if (($placement['presence'] ?? null) === 'absent') {
                $objects[$subject]['present'] = false;
            } elseif (($placement['presence'] ?? null) === 'present') {
                $objects[$subject]['present'] = true;
                $anchor = (string) ($placement['anchor_ref'] ?? '');

                if (in_array($placement['relation'] ?? null, ['on', 'in'], true) && isset($objects[$anchor]) && $objects[$anchor]['built']) {
                    $stacked[$subject] = $placement;
                }
            }
        }

        $out = [];

        foreach ($stacked as $subject => $placement) {
            $anchor = (string) $placement['anchor_ref'];
            $stood = self::standOnTop($objects[$subject], $objects[$anchor], self::takenOnTop($objects, $anchor, $subject, $shot, $model, $props), 0.0);
            $objects[$subject] = $stood['row'];
            $out[$subject] = ['placement' => $placement, 'stood' => $stood];
        }

        return ['objects' => $objects, 'stacked' => $out];
    }

    /**
     * @param  array<string, mixed>  $location
     * @param  array{size: list<float>}  $vehicle
     * @param  list<array<string, mixed>>  $shots  the shots of the location (shotsAt())
     * @param  array<string, mixed>  $model  the 3D model (manifest with the extents of its parts)
     * @return array{sizes: array<string, array{size: list<float>, choice: array<string, mixed>}>, failing: list<array{shot_id: ?string, subject: string, anchor: string}>, ranged: array<string, list<list<float>>>, tried: int} the sizes chosen, the placements the library sizes leave with no room, the size choices of the objects of those placements and how many combinations were tried
     */
    private static function sizing(array $location, array $vehicle, array $shots, array $model): array
    {
        $base = self::layoutOf($location, $vehicle, []);
        $props = array_map(static fn (array $shot): array => self::propsOf($shot)['records'], $shots);
        $failing = self::failures($base, $shots, $props, $model);
        $ranged = [];

        foreach ($failing as $failure) {
            foreach ([$failure['subject'], $failure['anchor']] as $ref) {
                $choices = isset($base['objects'][$ref]) && ! isset($ranged[$ref]) ? self::sizeChoices($base['objects'][$ref]) : [];

                if ($choices !== []) {
                    $ranged[$ref] = $choices;
                }
            }
        }

        uksort($ranged, static fn (string $a, string $b): int => $base['objects'][$a]['index'] <=> $base['objects'][$b]['index']);
        $out = ['sizes' => [], 'failing' => $failing, 'ranged' => $ranged, 'tried' => 0];

        if ($failing === [] || $ranged === []) {
            return $out;
        }

        $combinations = [[]];

        foreach (array_reverse($ranged, true) as $ref => $choices) {
            $next = [];

            foreach ($combinations as $combination) {
                $next[] = $combination;

                foreach ($choices as $choice) {
                    $next[] = [$ref => $choice] + $combination;
                }
            }

            $combinations = $next;
        }

        $area = static fn (array $size): float => (float) $size[0] * (float) $size[2];
        $change = static fn (array $sizes): float => round(array_sum(array_map(static fn (string $ref): float => abs($area($sizes[$ref]) - $area($base['objects'][$ref]['size'])), array_keys($sizes))), 6);
        $ranked = [];

        foreach (array_slice($combinations, 1) as $order => $combination) {
            $ranked[] = ['sizes' => $combination, 'rank' => [$change($combination), $order]];
        }

        usort($ranked, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        foreach ($ranked as $candidate) {
            $out['tried']++;
            $layout = self::layoutOf($location, $vehicle, array_map(static fn (array $size): array => ['size' => $size, 'choice' => null], $candidate['sizes']));

            if ($layout['layout_problems'] !== [] || self::failures($layout, $shots, $props, $model) !== [] || ! self::contentsFit($layout['objects'], array_keys($candidate['sizes']), $shots, $props, $model)) {
                continue;
            }

            foreach ($candidate['sizes'] as $ref => $size) {
                $row = $base['objects'][$ref];
                $mine = array_values(array_filter($failing, static fn (array $failure): bool => $failure['subject'] === $ref || $failure['anchor'] === $ref));
                $range = (array) $row['profile']['size_range_m'];
                $out['sizes'][$ref] = ['size' => $size, 'choice' => [
                    'library_m' => array_map([self::class, 'r'], $row['size']), 'size_m' => array_map([self::class, 'r'], $size),
                    'change_m2' => round(abs($area($size) - $area($row['size'])), 6), 'range' => ['x' => $range['x'], 'z' => $range['z'], 'step_m' => $range['step_m'], 'basis' => (string) ($range['basis'] ?? '')],
                    'shots' => array_values(array_unique(array_filter(array_column($mine, 'shot_id'), 'is_string'))), 'supports' => array_values(array_unique(array_column($mine, 'anchor'))),
                    'without_room' => array_values(array_unique(array_column($mine, 'subject'))), 'tried' => $out['tried'],
                    'checks' => ['location_layout_places_every_object', 'every_placement_of_every_shot_has_a_free_spot', 'contents_lie_wholly_on_the_top', 'height_kept'],
                    'rules' => (string) self::rules()['version'],
                ]];
            }

            return $out;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $layout  a layout of the location (layout())
     * @param  list<array<string, mixed>>  $shots  the shots of the location
     * @param  list<array<string, array<string, mixed>>>  $props  the prop records of each shot (propsOf()), in the order of the shots
     * @param  array<string, mixed>  $model  the 3D model (manifest with the extents of its parts)
     * @return list<array{shot_id: ?string, subject: string, anchor: string}> every object left with no free spot on the top it stands on: by the layout of the location (no shot), then by the first frame of each shot (staged())
     */
    private static function failures(array $layout, array $shots, array $props, array $model): array
    {
        $out = array_map(static fn (array $problem): array => ['shot_id' => null, 'subject' => (string) $problem['semantic_ref'], 'anchor' => (string) $problem['support_ref']], $layout['layout_problems']);

        foreach ($shots as $index => $shot) {
            foreach (self::staged($layout['objects'], $shot, $model, $props[$index] ?? [])['stacked'] as $subject => $stack) {
                if ($stack['stood']['problem'] !== null) {
                    $out[] = ['shot_id' => is_string($shot['id'] ?? null) ? $shot['id'] : null, 'subject' => (string) $subject, 'anchor' => (string) $stack['placement']['anchor_ref']];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout at its library size
     * @return list<list<float>> the sizes its profile allows besides that one (size_range_m of the profile: along x and across z on the step of the range, the height kept), the larger footprint first; none for a profile with no range
     */
    private static function sizeChoices(array $row): array
    {
        $range = $row['profile']['size_range_m'] ?? null;

        if (! is_array($range)) {
            return [];
        }

        $steps = static function (array $span, float $step): array {
            $count = $step > 0 ? (int) round(((float) $span[1] - (float) $span[0]) / $step) : 0;

            return array_map(static fn (int $k): float => round((float) $span[0] + $k * $step, 4), range(0, max(0, $count)));
        };
        $out = [];

        foreach ($steps((array) $range['x'], (float) $range['step_m']) as $along) {
            foreach ($steps((array) $range['z'], (float) $range['step_m']) as $across) {
                if (abs($along - (float) $row['size'][0]) > 1e-9 || abs($across - (float) $row['size'][2]) > 1e-9) {
                    $out[] = [$along, (float) $row['size'][1], $across];
                }
            }
        }

        usort($out, static fn (array $a, array $b): int => [$b[0] * $b[2], $b[0], $b[2]] <=> [$a[0] * $a[2], $a[0], $a[2]]);

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $objects  the objects of a layout of the location
     * @param  list<string>  $resized  the objects whose size the layout changes
     * @param  list<array<string, mixed>>  $shots  the shots of the location
     * @param  list<array<string, array<string, mixed>>>  $props  the prop records of each shot (propsOf()), in the order of the shots
     * @param  array<string, mixed>  $model  the 3D model (manifest with the extents of its parts)
     * @return bool whether every design part and prop a shot puts in or on a resized object (piecesOnTop()) still lies wholly on its top
     */
    private static function contentsFit(array $objects, array $resized, array $shots, array $props, array $model): bool
    {
        foreach ($resized as $ref) {
            $half = [(float) $objects[$ref]['size'][0] / 2, (float) $objects[$ref]['size'][2] / 2];

            foreach ($shots as $index => $shot) {
                foreach (self::piecesOnTop($objects[$ref], $ref, $shot, $model, $props[$index] ?? []) as $piece) {
                    if (abs($piece['at'][0]) + $piece['half'][0] > $half[0] + 1e-9 || abs($piece['at'][1]) + $piece['half'][1] > $half[1] + 1e-9) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $problem  a planner.no_room of an object the top the source puts it on has no free spot for (roomProblem())
     * @param  array{ranged: array<string, list<list<float>>>, tried: int}  $sizing  sizing() of the location
     * @param  array<string, array<string, mixed>>  $objects  the objects of the layout
     * @return array<string, mixed> the problem with what the sizing of the location left: the sizes of the object and its support that are fixed (a profile with no size range), the design parts keeping their design size, and the size choices tried
     */
    private static function withSizing(array $problem, array $sizing, array $objects): array
    {
        $fixed = [];

        foreach ([(string) ($problem['support_ref'] ?? ''), (string) ($problem['semantic_ref'] ?? '')] as $ref) {
            if (isset($objects[$ref]) && ! isset($sizing['ranged'][$ref])) {
                $fixed[] = ['ref' => $ref, 'size_m' => [self::r((float) $objects[$ref]['size'][0]), self::r((float) $objects[$ref]['size'][2])], 'profile' => (string) $objects[$ref]['profile']['profile_id']];
            }
        }

        $ranges = [];

        foreach ($sizing['ranged'] as $ref => $choices) {
            $along = array_column($choices, 0);
            $across = array_column($choices, 2);
            $ranges[] = ['ref' => $ref, 'choices' => count($choices), 'x_m' => [self::r(min($along)), self::r(max($along))], 'z_m' => [self::r(min($across)), self::r(max($across))]];
        }

        $problem['message'] .= ' Kích thước cố định: '.($fixed === [] ? 'không có' : implode(', ', array_map(static fn (array $row): string => "{$row['ref']} {$row['size_m'][0]} × {$row['size_m'][1]} m (profile {$row['profile']} không có miền kích thước)", $fixed)))
            .'; part thiết kế giữ kích thước thiết kế. '
            .($ranges === []
                ? 'Không vật nào của các cuộc đặt thiếu chỗ có miền kích thước để thử.'
                : "Đã thử {$sizing['tried']} phương án kích thước trong miền của ".implode(', ', array_map(static fn (array $row): string => "{$row['ref']} ({$row['choices']} cỡ, dài {$row['x_m'][0]}…{$row['x_m'][1]} m, rộng {$row['z_m'][0]}…{$row['z_m'][1]} m)", $ranges)).': không phương án nào để mọi shot của địa điểm đều có chỗ.');
        $problem['actual']['fixed'] = $fixed;
        $problem['actual']['size_ranges'] = $ranges;
        $problem['actual']['sizes_tried'] = $sizing['tried'];

        return $problem;
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @return string how the size of an object sizing() resized was chosen, for its size assumption; empty for any other object
     */
    private static function choiceBasis(array $row): string
    {
        $choice = $row['size_choice'] ?? null;

        if (! is_array($choice)) {
            return '';
        }

        $where = implode(', ', $choice['supports']).($choice['shots'] === [] ? ' của bố cục địa điểm' : ' ở '.implode(', ', $choice['shots']));

        return " Cỡ thư viện {$choice['library_m'][0]} × {$choice['library_m'][2]} m để ".implode(', ', $choice['without_room'])." không còn chỗ trống trên {$where}; đổi thành {$choice['size_m'][0]} × {$choice['size_m'][2]} m, giữ cao {$choice['size_m'][1]} m, trong miền size_range_m của profile {$row['profile']['profile_id']} (Moto3DFilmSetRules {$choice['rules']}: {$choice['range']['basis']}) — phương án đổi ít nhất (diện tích chân đế đổi {$choice['change_m2']} m², phương án thứ {$choice['tried']} đã thử) mà bố cục địa điểm đặt được mọi vật, mọi placement của mọi shot của địa điểm có chỗ trống trọn trên mặt đỡ (không chồng vật, vùng kẹp, vùng đầu máy hay khoảng hở chi tiết) và vật nguồn đặt trên hoặc trong nó vẫn nằm trọn trên mặt.";
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff (id, composition, camera with frame_ref, azimuth_deg and path)
     * @param  list<array<string, mixed>>  $registry  the registry of its film set
     * @return ?array{view: string, relative_deg: list<float>, headings: list<float>, camera_azimuth_deg: float, tolerance_deg: float, evidence: list<array{pointer: string, phrase: string}>, pin: array<string, string>} null when the texts name no view or two, or the camera has no azimuth in a frame whose heading the set fixes (a camera that turns with the vehicle already sees the side its azimuth names)
     */
    public static function subjectView(array $shot, array $registry): ?array
    {
        $named = self::namedView($shot);
        $azimuth = self::cameraAzimuth($shot, $registry);

        if ($named === null || $azimuth === null) {
            return null;
        }

        return [
            'view' => $named['view'],
            'relative_deg' => $named['relative_deg'],
            'headings' => array_values(array_unique(array_map(static fn (float $deg): float => round(Moto3DCoordinates::normalizeDeg($azimuth - $deg), 4), $named['relative_deg']))),
            'camera_azimuth_deg' => round($azimuth, 4),
            'tolerance_deg' => $named['tolerance_deg'],
            'evidence' => $named['evidence'],
            'pin' => self::pin(),
        ];
    }

    /** @return ?float the azimuth of the opening camera of a shot in the world, null when the source gives none or gives it in a frame whose heading the set does not fix */
    private static function cameraAzimuth(array $shot, array $registry): ?float
    {
        $camera = (array) ($shot['camera'] ?? []);
        $frame = (string) ($camera['frame_ref'] ?? '');
        $heading = self::find($registry, $frame)['transform']['heading_deg'] ?? null;

        return $frame === 'vehicle' || ! is_numeric($camera['azimuth_deg'] ?? null) || ! is_numeric($heading) ? null : Moto3DCoordinates::normalizeDeg((float) $camera['azimuth_deg'] + (float) $heading);
    }

    /** @return array<string, string> the texts of a shot that say what its frame shows and where, by pointer: its composition and the description of each camera segment */
    private static function framingTexts(array $shot): array
    {
        $id = (string) ($shot['id'] ?? '');
        $texts = [
            "/shots/{$id}/composition/spatial_relationship" => (string) ($shot['composition']['spatial_relationship'] ?? ''),
            "/shots/{$id}/composition/depth_and_framing" => (string) ($shot['composition']['depth_and_framing'] ?? ''),
        ];

        foreach ((array) ($shot['camera']['path'] ?? []) as $k => $segment) {
            if (is_array($segment)) {
                $texts["/shots/{$id}/camera/path/{$k}/description"] = (string) ($segment['description'] ?? '');
            }
        }

        return $texts;
    }

    /**
     * The side of the vehicle the camera of a shot sees, read from what its texts put at the left and at the right of the
     * frame (subject_views.frame_order of the rules): the front or the rear of the vehicle named right before the side, or
     * two design parts, one on each side in one text, by their places along the vehicle. A part is named by the last word
     * of its design name when no other part ends on that word.
     *
     * @param  array<string, mixed>  $shot  a shot of the film handoff (id, composition, camera with path)
     * @param  list<array<string, mixed>>  $parts  the parts of the 3D model (name, extent_mm)
     * @return ?array{relative_deg: float, evidence: list<array{pointer: string, phrase: string}>} 90 when the front stands at the left of the frame (the camera on the left of the vehicle), 270 when it stands at the right; null when the texts say neither or both
     */
    public static function frameOrder(array $shot, array $parts): ?array
    {
        $rule = (array) (self::rules()['subject_views']['frame_order'] ?? []);
        $places = [];

        foreach ($parts as $part) {
            $words = Moto3DPlanningRules::tokens((string) ($part['name'] ?? ''));

            if ($words !== [] && is_numeric($part['extent_mm']['x_from'] ?? null) && is_numeric($part['extent_mm']['x_to'] ?? null)) {
                $places[end($words)][] = ((float) $part['extent_mm']['x_from'] + (float) $part['extent_mm']['x_to']) / 2;
            }
        }

        $relative = [];
        $evidence = [];

        foreach ($rule === [] ? [] : self::framingTexts($shot) as $pointer => $text) {
            $sides = [];
            $clauses = [];

            foreach (preg_split('/[,;.:]+/u', self::idText($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $clause) {
                $said = ' '.implode(' ', self::words($clause)).' ';
                $found = [];

                foreach (['left', 'right'] as $side) {
                    foreach ((array) ($rule['sides'][$side] ?? []) as $phrase) {
                        if (! isset($found[$side]) && str_contains($said, " {$phrase} ")) {
                            $found[$side] = (string) $phrase;
                        }
                    }
                }

                if (count($found) !== 1) {
                    continue;
                }

                $side = (string) array_key_first($found);
                [$before, $after] = explode(" {$found[$side]} ", $said, 2);
                $last = self::words($before);
                $end = end($last);
                $named = array_values(array_filter(Moto3DPlanningRules::tokens($before.' '.$after), static fn (string $word): bool => count($places[$word] ?? []) === 1));
                $place = match (true) {
                    in_array($end, (array) ($rule['front_words'] ?? []), true) => -INF,
                    in_array($end, (array) ($rule['rear_words'] ?? []), true) => INF,
                    count($named) === 1 => $places[$named[0]][0],
                    default => null,
                };

                if ($place !== null) {
                    $sides[$side][] = $place;
                    $clauses[] = trim($clause);
                }
            }

            $opposite = static fn (array $side): array => array_map(static fn (float $end): float => -$end, array_values(array_filter($side, 'is_infinite')));
            $left = $sides['left'] ?? $opposite($sides['right'] ?? []);
            $right = $sides['right'] ?? $opposite($sides['left'] ?? []);

            if ($left === [] || $right === [] || (max($left) >= min($right) && min($left) <= max($right))) {
                continue;
            }

            $relative[max($left) < min($right) ? 90 : 270] = true;
            $evidence = [...$evidence, ...array_map(static fn (string $clause): array => ['pointer' => $pointer, 'phrase' => $clause], $clauses)];
        }

        return count($relative) === 1 ? ['relative_deg' => (float) array_key_first($relative), 'evidence' => $evidence] : null;
    }

    /** @return ?string the one present part of the model every chain of design parents ends on, the frame the vehicle is built on; null when the design names none or several */
    private static function rootPart(array $parts): ?string
    {
        $present = array_column(array_values(array_filter($parts, static fn (mixed $part): bool => is_array($part) && ($part['present'] ?? true) === true && is_string($part['part_id'] ?? null))), null, 'part_id');
        $carries = array_filter(array_map(static fn (array $part): mixed => $part['design_parent'] ?? null, $present), 'is_string');
        $roots = array_values(array_filter(array_unique($carries), static fn (string $id): bool => isset($present[$id]) && ! is_string($present[$id]['design_parent'] ?? null)));

        return count($roots) === 1 ? $roots[0] : null;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  list<array<string, mixed>>  $parts  the parts of the 3D model
     * @return ?array{ref: string, root: ?string, anchor: string, relation: string} the object of the set that holds the vehicle at the first frame, by the placement of the vehicle (ref vehicle) or of the part it is built on (rootPart()) with a relation of the workpiece rule; null when neither stands in or on an object
     */
    public static function vehicleSupport(array $shot, array $parts): ?array
    {
        $root = self::rootPart($parts);
        $placements = self::firstPlacements($shot);

        foreach (['vehicle', ...($root === null ? [] : ['part:'.$root])] as $ref) {
            $placement = $placements[$ref] ?? null;

            if ($placement !== null && ($placement['presence'] ?? 'present') !== 'absent' && str_starts_with((string) ($placement['anchor_ref'] ?? ''), 'object:')
                && in_array($placement['relation'] ?? null, (array) (self::rules()['workpiece']['relations'] ?? []), true)) {
                return ['ref' => $ref, 'root' => $root, 'anchor' => (string) $placement['anchor_ref'], 'relation' => (string) $placement['relation']];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff
     * @param  string  $character  the id of a person
     * @param  list<array<string, mixed>>  $parts  the parts of the 3D model
     * @return bool whether the first frame of the shot stands the person at the vehicle: its placement there (standing_at, MotoSceneOperations) is at the vehicle, at a part of it or at the object that holds it (vehicleSupport())
     */
    public static function standsAtVehicle(array $shot, string $character, array $parts): bool
    {
        $placement = self::firstPlacements($shot)["character:{$character}"] ?? [];
        $anchor = (string) ($placement['anchor_ref'] ?? '');

        return ($placement['relation'] ?? null) === 'standing_at' && ($placement['presence'] ?? 'present') !== 'absent' && $anchor !== ''
            && ($anchor === 'vehicle' || str_starts_with($anchor, 'part:') || $anchor === (self::vehicleSupport($shot, $parts)['anchor'] ?? null));
    }

    /**
     * The side of the frame the texts of a shot put a person on beside the object of the set they stand at (standing_side of
     * the rules). A vehicle has a left and a right of its own, so a side of the vehicle is never read here.
     *
     * @param  array<string, mixed>  $shot  a shot of the film handoff (composition, first_frame, camera, states, film_set)
     * @param  string  $character  the id of a person
     * @return ?array{side: ?string, anchor: string, at: list<float>, right: list<float>, min_offset_m: float, penalty: float, evidence: list<array{pointer: string, text: string}>} side null when the texts only say beside; right the direction of the right of the frame on the floor; null when no text places the person so, two texts name both sides, or the camera has no azimuth in the set
     */
    public static function standingSide(array $shot, string $character): ?array
    {
        $rules = (array) (self::rules()['standing_side'] ?? []);
        $placements = self::firstPlacements($shot);
        $placement = (array) ($placements["character:{$character}"] ?? []);
        $anchor = (string) ($placement['anchor_ref'] ?? '');
        $registry = array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'));
        $at = self::find($registry, $anchor)['transform']['position'] ?? null;
        $azimuth = self::cameraAzimuth($shot, $registry);

        if ($rules === [] || ($placement['relation'] ?? null) !== 'standing_at' || ! str_starts_with($anchor, 'object:') || ! is_array($at) || $azimuth === null) {
            return null;
        }

        $words = (array) self::rules()['text'];
        $people = array_filter(array_map('strval', (array) ($shot['in_frame'] ?? [])), static fn (string $ref): bool => str_starts_with($ref, 'character:'));
        $names = [strtolower($character), ...(count($people) === 1 ? (array) ($words['person'] ?? []) : [])];
        $appearance = self::appearance($shot);
        $held = array_keys(array_filter($placements, static fn (mixed $row): bool => is_array($row) && ($row['anchor_ref'] ?? null) === $anchor && ! str_starts_with((string) ($row['subject_ref'] ?? ''), 'character:')));
        $things = array_diff(array_merge([], ...array_map(static fn (string $ref): array => self::words((string) ($appearance[$ref]['name'] ?? '')), array_map('strval', [$anchor, ...$held]))), (array) $words['stop']);
        $skip = (array) $words['determiners'];
        $sides = [];
        $evidence = [];

        foreach ((array) $rules['fields'] as $field) {
            $said = array_reduce(explode('.', (string) $field), static fn (mixed $node, string $key): mixed => is_array($node) ? ($node[$key] ?? null) : null, $shot);

            foreach (is_string($said) ? self::textClauses($said) : [] as $clause) {
                $mention = array_key_first(array_intersect($clause['words'], $names));

                if ($mention === null || $clause['negation'] !== null) {
                    continue;
                }

                $rest = array_values(array_diff(array_slice($clause['words'], $mention + 1), $skip));
                $side = self::sideIn($rest, $rules, $things);

                if ($side !== false) {
                    $sides[] = $side;
                    $evidence[] = ['pointer' => "/shots/{$shot['id']}/".str_replace('.', '/', (string) $field), 'text' => implode(' ', $clause['words'])];
                }
            }
        }

        $named = array_values(array_unique(array_filter($sides)));

        if ($sides === [] || count($named) > 1) {
            return null;
        }

        $toward = Moto3DCoordinates::azimuthToDirection($azimuth);

        return [
            'side' => $named[0] ?? null,
            'anchor' => $anchor,
            'at' => array_map('floatval', $at),
            'right' => [$toward[2], 0.0, -$toward[0]],
            'min_offset_m' => (float) $rules['min_offset_m'],
            'penalty' => (float) $rules['penalty'],
            'evidence' => $evidence,
        ];
    }

    /**
     * @param  list<string>  $words  what a clause says after the name of the person, without determiners
     * @param  array<string, mixed>  $rules  standing_side of the rules
     * @param  array<int, string>  $things  the words of the names of what the person stands at
     * @return string|false|null the side of the frame the words name (at the left of the stand), null when they only say beside it, false when they place the person at no side of it
     */
    private static function sideIn(array $words, array $rules, array $things): string|false|null
    {
        foreach ($words as $at => $word) {
            $of = ($words[$at + 2] ?? null) === 'side' ? $at + 3 : $at + 2;
            $side = in_array($word, (array) $rules['at'], true) ? array_key_first(array_filter((array) $rules['sides'], static fn (array $names): bool => in_array($words[$at + 1] ?? null, $names, true))) : null;

            if ($side !== null && ($words[$of] ?? null) === 'of' && array_intersect(array_slice($words, $of + 1, 3), $things) !== []) {
                return (string) $side;
            }

            if (in_array($word, (array) $rules['beside'], true) && array_intersect(array_slice($words, $at + 1, 3), $things) !== []) {
                return null;
            }
        }

        foreach ((array) $rules['beside_phrases'] as $phrase) {
            if (array_slice($words, 0, count($phrase)) === $phrase) {
                return null;
            }
        }

        return false;
    }

    /**
     * @param  string  $shotId  the shot being planned
     * @param  list<array<string, mixed>>  $shots  shots of one set in film order, as the handoff gives them or with it under native_source
     * @param  list<array<string, mixed>>  $parts  the parts of the 3D model
     * @return ?array{ref: string, root: ?string, anchor: string, relation: string, shots: list<string>, views: list<array{shot_id: string, headings: list<float>, tolerance_deg: float, evidence: list<array{pointer: string, phrase: string}>}>} vehicleSupport() of the shot, the shots around it that leave the vehicle on that object and every heading their texts ask of it there (subjectView(), frameOrder()), so each of them turns it the same way; null when nothing holds it
     */
    public static function restView(string $shotId, array $shots, array $parts): ?array
    {
        $shots = array_values(array_map(static fn (array $shot): array => is_array($shot['native_source'] ?? null) ? $shot['native_source'] : $shot, array_filter($shots, 'is_array')));
        $at = array_search($shotId, array_column($shots, 'id'), true);
        $support = $at === false ? null : self::vehicleSupport($shots[$at], $parts);

        if ($support === null) {
            return null;
        }

        $rests = static fn (int $index): bool => isset($shots[$index]) && (self::vehicleSupport($shots[$index], $parts)['anchor'] ?? null) === $support['anchor'];
        $first = $at;
        $last = $at;

        while ($rests($first - 1)) {
            $first--;
        }

        while ($rests($last + 1)) {
            $last++;
        }

        $views = [];

        foreach (array_slice($shots, $first, $last - $first + 1) as $shot) {
            $registry = array_values(array_filter((array) ($shot['film_set']['registry'] ?? []), 'is_array'));
            $view = self::subjectView($shot, $registry);
            $order = self::frameOrder($shot, $parts);
            $azimuth = self::cameraAzimuth($shot, $registry);

            if ($view !== null) {
                $views[] = ['shot_id' => (string) $shot['id'], 'headings' => $view['headings'], 'tolerance_deg' => $view['tolerance_deg'], 'evidence' => $view['evidence']];
            }

            if ($order !== null && $azimuth !== null) {
                $views[] = ['shot_id' => (string) $shot['id'], 'headings' => [round(Moto3DCoordinates::normalizeDeg($azimuth - $order['relative_deg']), 4)], 'tolerance_deg' => (float) (self::rules()['subject_views']['tolerance_deg'] ?? 30), 'evidence' => $order['evidence']];
            }
        }

        return $support + ['shots' => array_column(array_slice($shots, $first, $last - $first + 1), 'id'), 'views' => $views];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff (id, composition, camera with path)
     * @return ?array{view: string, relative_deg: list<float>, tolerance_deg: float, evidence: list<array{pointer: string, phrase: string}>} null when the texts name no view or two
     */
    public static function namedView(array $shot): ?array
    {
        $rule = (array) (self::rules()['subject_views'] ?? []);

        if ($rule === []) {
            return null;
        }

        $found = [];
        $evidence = [];

        foreach (self::framingTexts($shot) as $pointer => $text) {
            $said = ' '.implode(' ', self::words($text)).' ';

            foreach ((array) ($rule['views'] ?? []) as $view => $entry) {
                foreach ((array) ($entry['phrases'] ?? []) as $phrase) {
                    if (str_contains($said, ' '.implode(' ', self::words((string) $phrase)).' ')) {
                        $found[$view] = true;
                        $evidence[] = ['pointer' => $pointer, 'phrase' => (string) $phrase];
                    }
                }
            }
        }

        if (count($found) !== 1) {
            return null;
        }

        $view = (string) array_key_first($found);

        return [
            'view' => $view,
            'relative_deg' => array_values(array_map('floatval', (array) $rule['views'][$view]['relative_deg'])),
            'tolerance_deg' => (float) ($rule['views'][$view]['tolerance_deg'] ?? $rule['tolerance_deg'] ?? 30),
            'evidence' => $evidence,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $registry
     * @return ?array<string, mixed> the record of a semantic reference, null when the registry has none
     */
    public static function find(array $registry, string $ref): ?array
    {
        foreach ($registry as $record) {
            if (($record['semantic_ref'] ?? null) === $ref) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $registry
     * @return ?string what the runtime builds for a semantic reference (object:OO04, tool:pr04), the reference itself for one the runtime knows (vehicle, part:, character:), null when nothing is built for it
     */
    public static function runtimeRef(array $registry, string $ref): ?string
    {
        if ($ref === 'vehicle' || preg_match('/^(part|character|hand|effector|point):/', $ref) === 1) {
            return $ref;
        }

        $record = self::find($registry, $ref);

        return is_string($record['runtime_ref'] ?? null) ? $record['runtime_ref'] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $registry
     * @return ?array{ref?: string, parts?: list<string>, box?: array{min: list<float>, max: list<float>}} how the runtime finds a semantic reference of the registry on a frame: the tool or set object built for it (ref), the member parts of a feature, whose boxes it carries to where they are then (parts), the box the set solved for a zone (box); null for a reference the registry does not hold or the runtime does not build, which the runtime then reads as it is
     */
    public static function runtimeTarget(array $registry, string $ref): ?array
    {
        $record = self::find($registry, $ref);

        return match (true) {
            $record === null => null,
            is_string($record['runtime_ref'] ?? null) => ['ref' => $record['runtime_ref']],
            ($record['kind'] ?? null) === 'feature' && is_array($record['members'] ?? null) && $record['members'] !== [] => ['parts' => array_values(array_map('strval', $record['members']))],
            ($record['kind'] ?? null) === 'zone' && is_array($record['bounds']['min'] ?? null) && is_array($record['bounds']['max'] ?? null) => ['box' => ['min' => array_map('floatval', $record['bounds']['min']), 'max' => array_map('floatval', $record['bounds']['max'])]],
            default => null,
        };
    }

    /** @return ?string the component id the runtime builds for an object id of a location: kept when it matches the environment, its letter doubled when it is one letter and digits */
    public static function runtimeObjectId(string $id): ?string
    {
        $ids = (array) self::rules()['runtime_ids'];

        if (preg_match('/'.$ids['object_kept'].'/', $id) === 1) {
            return $id;
        }

        return preg_match('/'.$ids['object_doubled'].'/', $id, $match) === 1 ? $match[1].$match[1].$match[2] : null;
    }

    /**
     * @param  string  $use  wipe or stroke
     * @param  string  $text  the action of the source (operation, start and end condition) the path is drawn for
     * @return ?array{path: list<list<float>>, normal: list<float>, basis: string} null when the prop has no face with an area
     */
    public static function surfacePath(string $propId, float $scale, string $use, string $text): ?array
    {
        $face = null;

        foreach ((array) (Moto3DPropCatalog::prop($propId)['points'] ?? []) as $point) {
            if (is_array($point) && ($point['kind'] ?? null) === 'surface' && is_array($point['area']['size_m'] ?? null)) {
                $face = $point;

                break;
            }
        }

        if ($face === null) {
            return null;
        }

        return self::facePath($face, $scale, $use, $text, (string) self::rules()['surface_paths']['front_end'], $propId);
    }

    /**
     * @param  array{position: list<float>, normal?: list<float>, area: array{axes: list<string>, size_m: list<float>}}  $face  the middle of the face, its normal and the two axes of its frame it spans with their lengths
     * @param  string  $use  wipe, stroke or recess
     * @param  string  $text  the action of the source (operation, start and end condition) the path is made for
     * @param  string  $frontEnd  the front end of the face as a signed axis of its frame (-x, +z); the root of a fan stands there unless the text names the rear
     * @param  string  $name  the reference of what carries the face, for the basis
     * @return array{path: list<list<float>>, normal: list<float>, basis: string}
     */
    public static function facePath(array $face, float $scale, string $use, string $text, string $frontEnd, string $name): array
    {
        $rules = (array) self::rules()['surface_paths'];
        $axisOf = ['x' => 0, 'y' => 1, 'z' => 2];
        $size = array_map('floatval', (array) $face['area']['size_m']);
        $axes = array_values((array) $face['area']['axes']);
        $long = $size[0] >= $size[1] ? 0 : 1;
        $alongAxis = $axisOf[(string) $axes[$long]];
        $acrossAxis = $axisOf[(string) $axes[1 - $long]];
        $halfAlong = $size[$long] / 2;
        $halfAcross = $size[1 - $long] / 2;
        $normal = array_map('floatval', (array) ($face['normal'] ?? [0, 1, 0]));
        $at = static function (float $along, float $across, float $lift) use ($face, $alongAxis, $acrossAxis, $normal, $scale): array {
            $point = array_map('floatval', (array) $face['position']);
            $point[$alongAxis] += $along;
            $point[$acrossAxis] += $across;

            return array_map(static fn (float $value, float $n): float => round(($value + $n * $lift) * $scale, 6), $point, $normal);
        };
        $words = self::words($text);
        $fan = (array) $rules['fan'];
        $shape = (array) $rules[in_array($use, ['wipe', 'recess'], true) ? $use : 'stroke'];

        if (in_array($use, ['stroke', 'recess'], true) && array_intersect($words, (array) $fan['words']) !== []) {
            $front = str_starts_with($frontEnd, '-') ? -1.0 : 1.0;
            $lift = $use === 'recess' ? (float) $shape['lift_m'] : (float) $fan['lift_m'];
            $rootSign = array_intersect($words, (array) $rules['front_words']) !== [] || array_intersect($words, (array) $rules['rear_words']) === [] ? $front : -$front;
            $lines = (int) $fan['default_lines'];
            $counts = (array) $rules['count_words'];

            foreach ($words as $index => $word) {
                $value = $counts[$word] ?? (ctype_digit($word) ? (int) $word : null);

                if ($value !== null && array_intersect(array_slice($words, $index + 1, (int) $fan['count_reach_words']), (array) $fan['line_words']) !== []) {
                    $lines = max(1, min((int) $fan['max_lines'], (int) $value));

                    break;
                }
            }

            $short = array_intersect($words, (array) $fan['stop_short_words']) !== [] ? 1 - (float) $fan['stop_short_share'] : 1.0;
            $rootAlong = $rootSign * $halfAlong * (1 - (float) $fan['root_inset_share']);
            $endAlong = max(-$halfAlong * $short, min($halfAlong * $short, $rootAlong - $rootSign * 2 * $halfAlong * (float) $fan['reach_share']));
            $spread = $halfAcross * (float) $fan['spread_share'] * $short;
            $root = $at($rootAlong, 0.0, $lift);
            $path = [$root];

            for ($k = 0; $k < $lines; $k++) {
                $across = $lines === 1 ? 0.0 : -$spread + 2 * $spread * $k / ($lines - 1);
                $path[] = $at($endAlong, $across, $lift);

                if ($k < $lines - 1) {
                    $path[] = $root;
                }
            }

            return ['path' => $path, 'normal' => $normal, 'basis' => "Hình quạt {$lines} ".($use === 'recess' ? 'rãnh' : 'nét')." từ một điểm gốc ở đầu ".($rootSign === $front ? 'trước' : 'sau')." của mặt {$name}, xoè về đầu kia".($short < 1 ? ', dừng trước mép' : '').' (surface_paths.fan, '.self::VERSION.').'];
        }

        $count = max(2, (int) $shape['points']);
        $reach = $halfAlong * (1 - (float) $shape['inset_share']);
        $path = [];

        for ($k = 0; $k < $count; $k++) {
            $path[] = $at(-$reach + 2 * $reach * $k / ($count - 1), 0.0, (float) $shape['lift_m']);
        }

        return ['path' => $path, 'normal' => $normal, 'basis' => match ($use) {
            'wipe' => 'Một dải lau',
            'recess' => 'Một rãnh',
            default => 'Một nét',
        }." dọc trục dài của mặt {$name}, chừa hai đầu (surface_paths.{$use}, ".self::VERSION.').'];
    }

    /**
     * @param  array<string, mixed>  $location
     * @param  array{size: list<float>}  $vehicle
     * @param  array<string, array{size: list<float>, choice: ?array<string, mixed>}>  $sizes  the sizes chosen for objects by semantic reference (sizing()), with the record of the choice once it is made
     * @return array<string, mixed> layout(), made once for a location, a vehicle box and the sizes chosen
     */
    private static function layoutOf(array $location, array $vehicle, array $sizes): array
    {
        return self::$layouts[CanonicalJson::hash(['location' => $location, 'vehicle' => $vehicle, 'rules' => self::sha256(), 'sizes' => $sizes])] ??= self::layout($location, $vehicle, $sizes);
    }

    /**
     * @param  array<string, mixed>  $location
     * @param  array{size: list<float>}  $vehicle
     * @param  array<string, array{size: list<float>, choice: ?array<string, mixed>}>  $sizes  the sizes chosen for objects by semantic reference (sizing()); an object not named keeps the size of its profile
     * @return array{kind: string, dimensions: array<string, array{value: float}>, zones: list<array<string, mixed>>, objects: array<string, array<string, mixed>>, registry: list<array<string, mixed>>, assumptions: list<array<string, mixed>>, problems: list<array<string, mixed>>, layout_problems: list<array<string, mixed>>}
     */
    private static function layout(array $location, array $vehicle, array $sizes = []): array
    {
        $rules = self::rules();
        $id = (string) $location['id'];
        $exterior = ($location['setting'] ?? null) === 'exterior';
        $outside = $exterior ? 'exterior' : 'interior';
        $room = (array) $rules['room'];
        $zoneRules = (array) $rules['zones'];
        $clear = (float) $rules['clearance_m'];
        $assumptions = [];
        $problems = [];
        $layoutProblems = [];
        $objects = [];

        foreach (self::sourceObjects($location) as $index => $object) {
            $ref = "object:{$id}/{$object['id']}";
            $profile = self::objectProfile($object);
            $runtime = $profile['build'] ? self::runtimeObjectId((string) $object['id']) : null;

            if ($profile['build'] && $runtime === null) {
                $problems[] = self::problem('film_set.id_unmapped', $ref, "{$ref}: mã {$object['id']} không đổi được sang mã thành phần của bối cảnh.");
            }

            $size = array_map('floatval', (array) $profile['size_m']);
            $spanned = is_string($profile['spans_part_kind'] ?? null) ? ($vehicle['lengths'][$profile['spans_part_kind']] ?? null) : null;
            $span = $spanned === null ? null : $spanned + 2 * (float) ($profile['span_margin_m'] ?? 0.0);

            if ($span !== null && $span > $size[0]) {
                $size[0] = $span;
            }

            $chosen = $sizes[$ref] ?? null;
            $library = $size;

            if (is_array($chosen)) {
                $size = array_map('floatval', (array) $chosen['size']);
            }

            $objects[$ref] = [
                'semantic_ref' => $ref, 'source_id' => (string) $object['id'], 'index' => $index, 'object' => $object, 'profile' => $profile,
                'runtime_id' => $runtime, 'built' => $profile['build'] && $runtime !== null, 'present' => ($object['present'] ?? true) !== false,
                'size' => $size, 'library_size' => $library, 'heading' => 0.0, 'relation' => null, 'transform' => null, 'parent_ref' => null,
                'span' => $spanned === null ? null : ['part_kind' => (string) $profile['spans_part_kind'], 'part_length_m' => self::r($spanned), 'length_m' => self::r($size[0])],
                'size_choice' => is_array($chosen['choice'] ?? null) ? $chosen['choice'] : null,
            ];
        }

        foreach ($objects as $ref => $row) {
            $objects[$ref]['relation'] = self::relation((string) ($row['object']['position'] ?? ''), $ref, $objects, (array) ($location['zones'] ?? []));
        }

        $minimum = (array) $zoneRules['min_size_m'];
        $lane = (float) $zoneRules['person_lane_m'];
        $holdX = (float) $vehicle['size'][2] + 2 * (float) $zoneRules['vehicle_clearance_m'];
        $holdZ = (float) $vehicle['size'][0] + 2 * $lane;
        $zones = [];
        $sides = [];

        foreach (array_values((array) ($location['zones'] ?? [])) as $index => $zone) {
            if (! is_array($zone) || ! is_string($zone['id'] ?? null)) {
                continue;
            }

            $route = $exterior && in_array($outside, (array) $zoneRules['routes']['settings'], true) && array_intersect(self::words(($zone['name'] ?? '').' '.($zone['purpose'] ?? '')), (array) $zoneRules['routes']['words']) !== [];
            $floor = array_filter($objects, static fn (array $row): bool => ($row['object']['zone'] ?? null) === $zone['id'] && $row['built'] && in_array($row['relation']['kind'], ['free', 'zone'], true));
            $rowWidth = array_sum(array_map(static fn (array $row): float => $row['size'][0] + $clear, $floor));
            $rowDepth = $floor === [] ? 0.0 : max(array_map(static fn (array $row): float => $row['size'][2], $floor));
            $size = $route
                ? [max((float) $zoneRules['routes']['length_m'], $holdX), max((float) $zoneRules['routes']['width_m'], $holdZ)]
                : [max((float) $minimum[0], $holdX, $rowWidth + 2 * $lane), max((float) $minimum[1], $holdZ, $rowDepth + 2 * $lane)];
            $side = 0;

            foreach ($objects as $row) {
                if (($row['object']['zone'] ?? null) === $zone['id'] && in_array($row['relation']['wall'] ?? null, ['left', 'right'], true)) {
                    $side = $row['relation']['wall'] === 'left' ? -1 : 1;
                }
            }

            $zones[$zone['id']] = ['id' => $zone['id'], 'index' => $index, 'route' => $route, 'size' => $size, 'side' => $side, 'source' => $zone];
            $sides[$zone['id']] = [$side, $index];
            $assumptions[] = ['path' => "film_set.zones.{$id}/{$zone['id']}.size", 'value' => $size, 'basis' => $route
                ? "Vùng {$zone['id']} là đoạn đường (luật routes của Moto3DFilmSetRules ".self::rules()['version'].'): dài và rộng theo thư viện, không nhỏ hơn xe cộng khoảng hở.'
                : "Nguồn không cho kích thước vùng {$zone['id']}: đủ chứa xe (".round((float) $vehicle['size'][2], 3).' m) cộng khoảng hở và lối đi, và các đồ vật đứng trên sàn của vùng.'];
        }

        uasort($sides, static fn (array $a, array $b): int => $a <=> $b);
        $cursor = (float) $room['wall_margin_m'];
        $deepest = $zones === [] ? (float) $minimum[1] : max(array_map(static fn (array $zone): float => $zone['size'][1], $zones));
        $front = (float) $room['camera_margin_m'][$outside];

        foreach (array_keys($sides) as $zoneId) {
            $size = $zones[$zoneId]['size'];
            $zones[$zoneId]['footprint'] = ['x_m' => self::r($cursor), 'y_m' => self::r($front + ($deepest - $size[1])), 'size_x_m' => self::r($size[0]), 'size_y_m' => self::r($size[1])];
            $cursor += $size[0] + (float) $room['zone_gap_m'];
        }

        $length = max($cursor - (float) $room['zone_gap_m'] + (float) $room['wall_margin_m'], (float) $minimum[0] + 2 * (float) $room['wall_margin_m']);
        $depth = $front + $deepest + (float) $room['wall_margin_m'];
        $height = (float) $room['height_m'][$outside];
        $assumptions[] = ['path' => "film_set.locations.{$id}.dimensions", 'value' => [self::r($length), self::r($depth), $height], 'basis' => 'Nguồn không cho kích thước địa điểm: dài theo hàng vùng cộng lề tường, sâu theo vùng sâu nhất cộng dải đặt camera phía trước và lề tường sau, cao theo thư viện.'];
        $centre = static fn (array $footprint): array => [$footprint['x_m'] + $footprint['size_x_m'] / 2, $footprint['y_m'] + $footprint['size_y_m'] / 2];
        $order = array_keys($objects);
        usort($order, static fn (string $a, string $b): int => [self::rank($objects[$a]['relation']['kind']), $objects[$a]['index']] <=> [self::rank($objects[$b]['relation']['kind']), $objects[$b]['index']]);
        $rows = [];

        foreach ($order as $ref) {
            $row = $objects[$ref];
            $relation = $row['relation'];
            $size = $row['size'];
            $zone = $zones[$row['object']['zone'] ?? ''] ?? null;
            $zoneCentre = $zone === null ? [$length / 2, $front + $deepest / 2] : $centre($zone['footprint']);
            $target = is_string($relation['ref'] ?? null) ? ($objects[$relation['ref']] ?? null) : null;
            $at = null;
            $elevation = 0.0;
            $heading = 0.0;
            $parent = $zone === null ? null : "zone:{$id}/{$zone['id']}";
            $basis = '';

            if ($target !== null && $target['transform'] === null) {
                $target = null;
            }

            if ($relation['wall'] !== null && ($relation['kind'] === 'wall' || ($relation['kind'] === 'under' && $target !== null && $target['heading'] !== 0.0) || ($relation['kind'] === 'free' && $zone === null))) {
                $wall = $relation['wall'];
                $alongY = $target !== null ? $target['transform']['floor'][1] : $zoneCentre[1];
                $alongX = $target !== null ? $target['transform']['floor'][0] : $zoneCentre[0];
                $gap = (float) $rules['wall_gap_m'];
                $toEnd = (float) ($rules['compass']['end_share'] ?? 0.0) / 2;
                $end = in_array($wall, ['left', 'right'], true) === in_array($relation['end'] ?? null, ['rear', 'front'], true) ? ($relation['end'] ?? null) : null;
                $alongX = match ($end) {
                    'left' => $length * (0.5 - $toEnd),
                    'right' => $length * (0.5 + $toEnd),
                    default => $alongX,
                };
                $alongY = match ($end) {
                    'front' => $depth * (0.5 - $toEnd),
                    'rear' => $depth * (0.5 + $toEnd),
                    default => $alongY,
                };
                [$at, $heading] = match ($wall) {
                    'left' => [[$gap + $size[2] / 2, $alongY], 90.0],
                    'right' => [[$length - $gap - $size[2] / 2, $alongY], 270.0],
                    'front' => [[$alongX, $gap + $size[2] / 2], 180.0],
                    default => [[$alongX, $depth - $gap - $size[2] / 2], 0.0],
                };
                $high = array_intersect(self::words((string) ($row['object']['position'] ?? '').' '.(string) ($row['object']['name'] ?? '')), (array) ($row['profile']['high_words'] ?? [])) !== [];
                $elevation = $high ? max(0.0, $height - $size[1] - (float) $rules['high_mount_gap_m']) : ($row['profile']['component_type'] === 'window' ? 0.9 : 0.0);
                $parent = "wall:{$wall}";
                $basis = "Nguồn đặt {$ref} ở tường {$wall} (\"{$row['object']['position']}\")".($target === null ? '' : " (dưới {$target['semantic_ref']})").($end === null ? '' : ", lệch về đầu {$end} của tường").'; khoảng cách tới tường và độ cao theo thư viện.';
            } elseif ($target !== null && $relation['kind'] === 'on' && is_string($target['profile']['support_anchor'] ?? null)) {
                $stood = self::standOnTop($row + ['footprint' => null, 'anchors' => [], 'bounds' => null], $target, self::takenOnTop($objects, (string) $relation['ref'], $ref), $relation['side'] === 'left' ? -1.0 : ($relation['side'] === 'right' ? 1.0 : 0.0));
                $row = $stood['row'];
                $objects[$ref] = $row;

                if ($stood['problem'] !== null) {
                    $layoutProblems[] = $stood['problem'];

                    continue;
                }

                $assumptions[] = ['path' => "film_set.objects.{$ref}.transform", 'value' => $row['transform']['position'], 'basis' => "Nguồn đặt {$ref} trên {$target['semantic_ref']} (\"{$row['object']['position']}\"); chỗ đặt là mặt đỡ {$target['profile']['support_anchor']} theo profile {$target['profile']['profile_id']}".self::movedText($stood, (string) $target['semantic_ref']).'.'];

                continue;
            } elseif ($target !== null && in_array($relation['kind'], ['beside', 'side'], true) && ($row['profile']['small'] ?? false) && is_string($target['profile']['support_anchor'] ?? null)) {
                $stood = self::standOnTop($row + ['footprint' => null, 'anchors' => [], 'bounds' => null], $target, self::takenOnTop($objects, (string) $relation['ref'], $ref), $relation['side'] === 'left' ? -1.0 : 1.0);
                $row = $stood['row'];
                $objects[$ref] = $row;

                if ($stood['problem'] !== null) {
                    $layoutProblems[] = $stood['problem'];

                    continue;
                }

                $assumptions[] = ['path' => "film_set.objects.{$ref}.transform", 'value' => $row['transform']['position'], 'basis' => "Nguồn đặt {$ref} cạnh {$target['semantic_ref']} (\"{$row['object']['position']}\"); vật nhỏ đặt trên mặt đỡ của {$target['semantic_ref']} ở phía nguồn nêu".self::movedText($stood, (string) $target['semantic_ref']).'.'];

                continue;
            } elseif ($target !== null && $relation['kind'] === 'under') {
                $work = is_string($target['profile']['component_type'] ?? null) && Moto3DPropCatalog::component((string) $target['profile']['component_type']) !== null
                    ? (Moto3DPropCatalog::componentPoints((string) $target['profile']['component_type'], $target['size'])['work']['position'] ?? null)
                    : null;
                $reach = is_array($work) ? (float) $work[2] : 0.0;
                $offset = Moto3DCoordinates::rotateByHeading([0.0, 0.0, $reach], $target['heading']);
                $at = [$target['transform']['floor'][0] + $offset[0], $target['transform']['floor'][1] - $offset[2]];
                $parent = $target['semantic_ref'];
                $basis = $reach > 0
                    ? "Nguồn đặt {$ref} dưới đầu máy của {$target['semantic_ref']}: đứng trên sàn ngay trước thân máy, dưới cánh tay đầu phay (profile {$target['profile']['profile_id']})."
                    : "Nguồn đặt {$ref} dưới {$target['semantic_ref']}: đứng trên sàn trong gầm của nó (chủ đích lồng vào, không phải va chạm).";
            } elseif ($target !== null && in_array($relation['kind'], ['beside', 'side'], true)) {
                $sign = $relation['side'] === 'left' ? -1.0 : 1.0;
                $at = [$target['transform']['floor'][0] + $sign * ($target['size'][0] / 2 + $clear + $size[0] / 2), $target['transform']['floor'][1]];
                $basis = "Nguồn đặt {$ref} ".($relation['side'] ?? 'cạnh')." {$target['semantic_ref']}: đứng trên sàn sát bên với khoảng hở thư viện.";
            } elseif ($relation['kind'] === 'zone' || ($relation['kind'] === 'on' && $target === null && $relation['zone'] !== null)) {
                $zoneRow = $zones[$relation['zone'] ?? ''] ?? $zone;
                $at = $zoneRow === null ? $zoneCentre : $centre($zoneRow['footprint']);
                $basis = "Nguồn đặt {$ref} ở giữa vùng {$relation['zone']}.";
            } elseif ($zone !== null) {
                $rows[$zone['id']] ??= ['cursor' => null];
                $inZone = array_filter($objects, static fn (array $other): bool => ($other['object']['zone'] ?? null) === $zone['id'] && $other['built'] && in_array($other['relation']['kind'], ['free'], true));
                $width = array_sum(array_map(static fn (array $other): float => $other['size'][0] + $clear, $inZone)) - $clear;
                $rows[$zone['id']]['cursor'] ??= $zoneCentre[0] - $width / 2;
                $at = [$rows[$zone['id']]['cursor'] + $size[0] / 2, $zoneCentre[1] + ($zone['route'] ? $zone['size'][1] / 2 - $size[2] / 2 : 0.0)];
                $rows[$zone['id']]['cursor'] += $size[0] + $clear;
                $basis = "Nguồn không cho chỗ đặt chính xác của {$ref} trong vùng {$zone['id']}: xếp theo hàng giữa vùng, theo thứ tự của nguồn, cách nhau khoảng hở thư viện.";
            } else {
                $at = [$length / 2, $front + $deepest / 2];
                $basis = "Nguồn không cho vùng và chỗ đặt của {$ref}: đặt giữa địa điểm.";
            }

            $objects[$ref] = self::placed($row, $at, $elevation, $heading, $parent);
            $assumptions[] = ['path' => "film_set.objects.{$ref}.transform", 'value' => $objects[$ref]['transform']['position'], 'basis' => $basis];
        }

        $registry = [];

        foreach ($zones as $zoneId => $zone) {
            $c = $centre($zone['footprint']);
            $min = [$zone['footprint']['x_m'], 0.0, -($zone['footprint']['y_m'] + $zone['footprint']['size_y_m'])];
            $max = [$zone['footprint']['x_m'] + $zone['footprint']['size_x_m'], $height, -$zone['footprint']['y_m']];
            $registry[] = self::record("zone:{$id}/{$zoneId}", 'zone', null, ['profile_id' => $zone['route'] ? 'route_zone' : 'floor_zone'], [
                'size_m' => [self::r($zone['size'][0]), $height, self::r($zone['size'][1])],
                'transform' => ['position' => [self::r($c[0]), 0.0, self::r(-$c[1])], 'heading_deg' => 0.0],
                'bounds' => ['min' => array_map([self::class, 'r'], $min), 'max' => array_map([self::class, 'r'], $max)],
                'anchors' => ['centre' => [self::r($c[0]), 0.0, self::r(-$c[1])]],
                'provenance' => [['field' => 'id', 'source' => "locations/{$id}/zones/{$zone['index']}"]],
            ]);
        }

        foreach ($objects as $ref => $row) {
            $registry[] = self::record($ref, 'object', $row['built'] ? 'object:'.$row['runtime_id'] : null, [
                'profile_id' => $row['profile']['profile_id'], 'component_type' => $row['profile']['component_type'], 'support_anchor' => $row['profile']['support_anchor'] ?? null,
            ], [
                'parent_ref' => $row['parent_ref'], 'size_m' => array_map([self::class, 'r'], $row['size']), 'transform' => ['position' => $row['transform']['position'], 'heading_deg' => $row['heading']],
                'bounds' => $row['bounds'], 'anchors' => $row['anchors'], 'present' => $row['present'], 'built' => $row['built'], 'reason' => $row['profile']['reason'] ?? null,
                'provenance' => [['field' => 'id', 'source' => "locations/{$id}/set_design/objects/{$row['index']}"], ['field' => 'profile', 'source' => "locations/{$id}/set_design/objects/{$row['index']}/name"], ['field' => 'relation', 'source' => "locations/{$id}/set_design/objects/{$row['index']}/position"]],
                'assumptions' => [['path' => 'size_m', 'value' => $row['size'], 'basis' => (string) $row['profile']['basis'].self::spanBasis($row).self::choiceBasis($row)]],
            ] + ($row['size_choice'] === null ? [] : ['size_choice' => $row['size_choice']]));

            if ($row['built']) {
                $objects[$ref]['component'] = [
                    'id' => $row['runtime_id'], 'source_id' => $row['source_id'], 'semantic_ref' => $ref, 'name' => (string) ($row['object']['name'] ?? ''),
                    'kind' => (string) $row['profile']['profile_id'], 'component_type' => (string) $row['profile']['component_type'], 'component_params' => (object) [],
                    'zone' => $row['object']['zone'] ?? null, 'condition' => is_string($row['object']['condition'] ?? null) ? $row['object']['condition'] : null,
                    'support_kind' => is_string($row['profile']['support_anchor'] ?? null) ? (string) $row['profile']['profile_id'] : null,
                    'present' => true, 'height_m' => ['value' => $row['size'][1]], 'heading_deg' => $row['heading'],
                ];
            }

            $assumptions[] = ['path' => "film_set.objects.{$ref}.size", 'value' => $row['size'], 'basis' => "Nguồn không cho kích thước {$ref} ({$row['object']['name']}): lấy kích thước profile {$row['profile']['profile_id']} của Moto3DFilmSetRules ".self::rules()['version'].' — '.$row['profile']['basis'].self::spanBasis($row).self::choiceBasis($row)];
        }

        $kind = self::locationKind($location);
        $zonesOut = [];

        foreach ($zones as $zone) {
            $zonesOut[] = [
                'id' => $zone['id'], 'name' => (string) ($zone['source']['name'] ?? ''), 'kind' => (string) $zoneRules['kind'],
                'footprint' => $zone['footprint'], 'subject_axis' => $zone['route'] ? (string) $zoneRules['routes']['subject_axis'] : null,
            ];
        }

        return [
            'kind' => $kind,
            'dimensions' => ['length_m' => ['value' => self::r($length)], 'width_m' => ['value' => self::r($depth)], 'height_m' => ['value' => $height]],
            'zones' => $zonesOut,
            'objects' => $objects,
            'registry' => $registry,
            'assumptions' => $assumptions,
            'problems' => $problems,
            'layout_problems' => $layoutProblems,
        ];
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @return string how the length of an object whose profile spans a part of the vehicle was found; empty for any other object
     */
    private static function spanBasis(array $row): string
    {
        if (! is_array($row['span'] ?? null)) {
            return '';
        }

        $margin = (float) ($row['profile']['span_margin_m'] ?? 0.0);
        $library = (float) ($row['profile']['size_m'][0] ?? 0.0);

        return " Dài {$row['span']['length_m']} m: part loại {$row['span']['part_kind']} dài nhất của xe dài {$row['span']['part_length_m']} m, cộng lề {$margin} m mỗi đầu, không ngắn hơn {$library} m của thư viện.";
    }

    /** @return int the order objects are placed in: walls and free objects first, then what stands under, beside and on them */
    private static function rank(string $kind): int
    {
        return match ($kind) {
            'wall' => 0, 'free', 'zone' => 1, 'under' => 2, 'beside', 'side' => 3, default => 4,
        };
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  list<float>  $at  the centre of its footprint on the floor, [x_m, y_m]
     * @return array<string, mixed> the object with its transform (world position, floor centre), footprint, bounds and anchors
     */
    private static function placed(array $row, array $at, float $elevation, float $heading, ?string $parent): array
    {
        $size = $row['size'];
        $world = in_array($heading, [90.0, 270.0], true) ? [$size[2], $size[1], $size[0]] : $size;
        $position = [self::r($at[0]), self::r($elevation), self::r(-$at[1])];
        $row['heading'] = $heading;
        $row['parent_ref'] = $parent;
        $row['transform'] = ['position' => $position, 'heading_deg' => $heading, 'floor' => [$at[0], $at[1]]];
        $row['footprint'] = ['x_m' => self::r($at[0] - $world[0] / 2), 'y_m' => self::r($at[1] - $world[2] / 2), 'size_x_m' => self::r($world[0]), 'size_y_m' => self::r($world[2])];
        $row['bounds'] = ['min' => [self::r($at[0] - $world[0] / 2), self::r($elevation), self::r(-$at[1] - $world[2] / 2)], 'max' => [self::r($at[0] + $world[0] / 2), self::r($elevation + $size[1]), self::r(-$at[1] + $world[2] / 2)]];
        $row['anchors'] = self::anchors($row);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object it stands on
     * @param  float  $side  -1 the left end of the support face, 1 the right end, 0 its centre
     * @return array<string, mixed> the object placed on the support face of the support
     */
    private static function stackOn(array $row, array $support, float $side): array
    {
        return self::placedOnTop($row, $support, self::wantedOnTop($row, $support, $side), 0.0);
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object whose top carries it
     * @return list<float> where stackOn() stands the object on the top, in the frame of the top (onTop()): the end the side names (-1 left, 1 right, inset 0.05 m) or the middle (0)
     */
    private static function wantedOnTop(array $row, array $support, float $side): array
    {
        return [$side * max(0.0, (float) $support['size'][0] / 2 - (float) $row['size'][0] / 2 - 0.05), 0.0];
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object whose top carries it
     * @param  list<float>  $at  a spot of the top, in its frame (onTop())
     * @param  float  $turn  0 at the heading of the support, 90 turned a quarter on it
     * @return array<string, mixed> the object placed on the top at that spot, its parent the support
     */
    private static function placedOnTop(array $row, array $support, array $at, float $turn): array
    {
        $top = (float) $support['transform']['position'][1] + (float) $support['size'][1];
        $offset = Moto3DCoordinates::rotateByHeading([(float) $at[0], 0.0, (float) $at[1]], (float) $support['heading']);

        return self::placed($row, [$support['transform']['floor'][0] + $offset[0], $support['transform']['floor'][1] - $offset[2]], $top, fmod((float) $support['heading'] + $turn, 360.0), $support['semantic_ref']);
    }

    /**
     * @param  array<string, mixed>  $support  a placed object
     * @param  list<float>  $world  a world point
     * @return list<float> the point in the frame of the top of the support: along its size x and along its size z, from its middle
     */
    private static function onTop(array $support, array $world): array
    {
        $local = Moto3DCoordinates::rotateByHeading([(float) $world[0] - (float) $support['transform']['position'][0], 0.0, (float) $world[2] - (float) $support['transform']['position'][2]], -(float) $support['heading']);

        return [$local[0], $local[2]];
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object whose top carries it
     * @param  list<array{ref: string, at: list<float>, half: list<float>}>  $taken  takenOnTop()
     * @param  float  $side  -1 the left end of the top, 1 its right end, 0 its middle
     * @return array{row: array<string, mixed>, problem: ?array<string, mixed>, moved: bool, turn: float, blocking: list<array{ref: string, at: list<float>, half: list<float>}>} the object placed, the problem when the top has no room for it, whether it stands off the spot wanted, its turn on the top and what stands on the spot wanted
     */
    private static function standOnTop(array $row, array $support, array $taken, float $side): array
    {
        $want = self::wantedOnTop($row, $support, $side);
        $free = self::freeOnTop($row, $support, $taken, $want);
        $placed = $free === null ? self::stackOn($row, $support, $side) : self::placedOnTop($row, $support, $free['at'], $free['turn']);

        if (isset($placed['component'])) {
            $placed['component']['heading_deg'] = $placed['heading'];
        }

        return [
            'row' => $placed,
            'problem' => $free === null ? self::roomProblem($row, $support, $taken) : null,
            'moved' => $free !== null && ($free['turn'] !== 0.0 || abs($free['at'][0] - $want[0]) > 1e-9 || abs($free['at'][1] - $want[1]) > 1e-9),
            'turn' => $free['turn'] ?? 0.0,
            'blocking' => self::crossing(['at' => $want, 'half' => [(float) $row['size'][0] / 2, (float) $row['size'][2] / 2], 'height' => (float) $row['size'][1]], $taken),
        ];
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object whose top carries it
     * @param  list<array{ref: string, at: list<float>, half: list<float>}>  $taken  takenOnTop()
     * @param  list<float>  $want  the spot wanted (wantedOnTop())
     * @return ?array{at: list<float>, turn: float} the free spot of the top nearest the one wanted (STACK_STEP_M apart and at the ends of the top; at one distance the heading of the support before a quarter turn): the object wholly on the top and clear of everything taken (crossing()); null when the top has none
     */
    private static function freeOnTop(array $row, array $support, array $taken, array $want): ?array
    {
        $spots = [];

        foreach ([0.0, 90.0] as $turn) {
            $half = $turn === 0.0 ? [(float) $row['size'][0] / 2, (float) $row['size'][2] / 2] : [(float) $row['size'][2] / 2, (float) $row['size'][0] / 2];
            $limit = [(float) $support['size'][0] / 2 - $half[0], (float) $support['size'][2] / 2 - $half[1]];

            if ($limit[0] < -1e-9 || $limit[1] < -1e-9) {
                continue;
            }

            foreach (self::spotsAlong(max(0.0, $limit[0]), (float) $want[0]) as $along) {
                foreach (self::spotsAlong(max(0.0, $limit[1]), (float) $want[1]) as $across) {
                    $spots[] = ['at' => [$along, $across], 'half' => $half, 'height' => (float) $row['size'][1], 'turn' => $turn, 'rank' => [round(hypot($along - $want[0], $across - $want[1]), 6), $turn, $along, $across]];
                }
            }
        }

        usort($spots, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        foreach ($spots as $spot) {
            if (self::crossing($spot, $taken) === []) {
                return ['at' => $spot['at'], 'turn' => $spot['turn']];
            }
        }

        return null;
    }

    /** @return list<float> the offsets from the middle of a top along one of its sides an object is tried at: the one wanted when it is inside the limit, every STACK_STEP_M both ways inside the limit, and the limit itself */
    private static function spotsAlong(float $limit, float $want): array
    {
        $out = [round(-$limit, 6), round($limit, 6), ...(abs($want) <= $limit + 1e-9 ? [round($want, 6)] : [])];

        for ($k = 0; $k * self::STACK_STEP_M < $limit; $k++) {
            $out[] = round($k * self::STACK_STEP_M, 6);
            $out[] = round(-$k * self::STACK_STEP_M, 6);
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * @param  array{at: list<float>, half: list<float>, height: float}  $box  a footprint on a top, in its frame, and how high what stands there rises above the top
     * @param  list<array{ref: string, at: list<float>, half: list<float>, above_m?: float}>  $taken  takenOnTop()
     * @return list<array{ref: string, at: list<float>, half: list<float>, above_m?: float}> what the footprint stands in: overlapping it by more than tolerances.overlap_m of the rules along both sides of the top, a zone that keeps clear only what rises higher than its above_m left out when the box rises no higher
     */
    private static function crossing(array $box, array $taken): array
    {
        $overlap = (float) (self::rules()['tolerances']['overlap_m'] ?? 0.0);

        return array_values(array_filter($taken, static fn (array $other): bool => (! isset($other['above_m']) || $box['height'] > $other['above_m'])
            && abs($box['at'][0] - $other['at'][0]) < $box['half'][0] + $other['half'][0] - $overlap - 1e-9 && abs($box['at'][1] - $other['at'][1]) < $box['half'][1] + $other['half'][1] - $overlap - 1e-9));
    }

    /**
     * @param  array<string, array<string, mixed>>  $objects  the objects of the layout by semantic reference
     * @param  string  $anchor  the support
     * @param  string  $subject  the object to stand on it, left out
     * @param  ?array<string, mixed>  $shot  the shot of the film handoff; null for the layout of the location
     * @param  array<string, mixed>  $model  the 3D model of the shot (manifest with the extents of its parts)
     * @param  array<string, array<string, mixed>>  $props  the registry records of the props of the shot by reference
     * @return list<array{ref: string, at: list<float>, half: list<float>, above_m?: float}>
     */
    private static function takenOnTop(array $objects, string $anchor, string $subject, ?array $shot = null, array $model = [], array $props = []): array
    {
        $support = $objects[$anchor];
        $size = [(float) $support['size'][0], (float) $support['size'][2]];
        $top = (float) $support['transform']['position'][1] + (float) $support['size'][1];
        $over = static fn (array $at): bool => abs($at[0]) <= $size[0] / 2 + 1e-9 && abs($at[1]) <= $size[1] / 2 + 1e-9;
        $half = static fn (array $extent, float $heading): array => self::quarter($heading, (float) $support['heading']) ? [(float) $extent[2] / 2, (float) $extent[0] / 2] : [(float) $extent[0] / 2, (float) $extent[2] / 2];
        $shared = (array) (self::rules()['shared_top'] ?? []);
        $grow = (float) ($shared['workpiece_clearance_m'] ?? 0.0);
        $out = [];
        $heads = [];

        foreach ($objects as $ref => $other) {
            if ($ref === $anchor || $ref === $subject || ! $other['built'] || ! $other['present'] || ! is_array($other['transform'] ?? null)) {
                continue;
            }

            $head = is_string($other['profile']['head'] ?? null) ? Moto3DPropCatalog::prop($other['profile']['head']) : null;
            $work = is_array($other['anchors']['work'] ?? null) ? self::onTop($support, $other['anchors']['work']) : null;

            if (is_array($head['size_m'] ?? null) && $work !== null && $over($work)) {
                $heads[] = ['ref' => "{$ref} (vùng đầu {$other['profile']['head']} làm việc)", 'at' => $work, 'half' => $half((array) $head['size_m'], (float) $other['heading'])];
            }

            $at = self::onTop($support, $other['transform']['position']);

            if (abs((float) $other['transform']['position'][1] - $top) <= 0.02 && $over($at)) {
                $out[] = ['ref' => (string) $ref, 'at' => $at, 'half' => $half((array) $other['size'], (float) $other['heading'])];
            }
        }

        $pieces = $shot === null ? [] : self::piecesOnTop($support, $anchor, $shot, $model, $props);

        foreach ($heads as $index => $head) {
            foreach ($pieces as $piece) {
                if (abs($head['at'][0] - $piece['at'][0]) <= $piece['half'][0] + 1e-9 && abs($head['at'][1] - $piece['at'][1]) <= $piece['half'][1] + 1e-9) {
                    $heads[$index] = [
                        'ref' => "{$head['ref']} trên {$piece['ref']}", 'at' => $piece['at'], 'half' => [$piece['half'][0] + $head['half'][0], $piece['half'][1] + $head['half'][1]],
                        'above_m' => max(0.0, $piece['height'] - (float) ($shared['head_clearance_m'] ?? 0.0)),
                    ];

                    break;
                }
            }
        }

        $grown = array_map(static fn (array $piece): array => ['ref' => $piece['ref'], 'at' => $piece['at'], 'half' => [$piece['half'][0] + $grow, $piece['half'][1] + $grow]], $pieces);

        return [...$out, ...$heads, ...self::clampZones($support, $anchor), ...$grown];
    }

    /**
     * @param  array<string, mixed>  $support  a placed object
     * @return list<array{ref: string, at: list<float>, half: list<float>}> the clamp zone of each point of the kind shared_top.clamp_zones of the rules names for the component type of the support, centred on the point, in the frame of its top; none for a type the rules name no zone for
     */
    private static function clampZones(array $support, string $anchor): array
    {
        $type = (string) ($support['profile']['component_type'] ?? '');
        $zone = self::rules()['shared_top']['clamp_zones'][$type] ?? null;

        if (! is_array($zone) || Moto3DPropCatalog::component($type) === null) {
            return [];
        }

        $half = [min((float) $zone['size_m'][0], (float) $zone['share_of_top'][0] * (float) $support['size'][0]) / 2, min((float) $zone['size_m'][1], (float) $zone['share_of_top'][1] * (float) $support['size'][2]) / 2];
        $out = [];

        foreach (Moto3DPropCatalog::componentPoints($type, $support['size']) as $name => $point) {
            if (($point['kind'] ?? null) === $zone['point_kind']) {
                $out[] = ['ref' => "{$anchor} (vùng kẹp {$name})", 'at' => [(float) $point['position'][0], (float) $point['position'][2]], 'half' => $half];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $support  the placed support
     * @param  array<string, mixed>  $shot  the shot of the film handoff
     * @param  array<string, mixed>  $model  the 3D model of the shot (manifest with the extents of its parts)
     * @param  array<string, array<string, mixed>>  $props  the registry records of the props of the shot by reference
     * @return list<array{ref: string, at: list<float>, half: list<float>, height: float}>
     */
    private static function piecesOnTop(array $support, string $anchor, array $shot, array $model, array $props): array
    {
        $size = [(float) $support['size'][0], (float) $support['size'][2]];
        $name = (string) ($support['profile']['support_anchor'] ?? '');
        $type = (string) ($support['profile']['component_type'] ?? '');
        $points = $name !== '' && Moto3DPropCatalog::component($type) !== null ? Moto3DPropCatalog::componentPoints($type, $support['size']) : [];
        $point = isset($points[$name]['position']) ? [(float) $points[$name]['position'][0], (float) $points[$name]['position'][2]] : [0.0, 0.0];
        $parts = array_column(array_values(array_filter((array) ($model['manifest']['parts'] ?? []), 'is_array')), null, 'part_id');
        $out = [];

        foreach (self::firstPlacements($shot) as $ref => $placement) {
            if (($placement['anchor_ref'] ?? null) !== $anchor || ! in_array($placement['relation'] ?? null, (array) (self::rules()['workpiece']['relations'] ?? []), true)) {
                continue;
            }

            $part = str_starts_with((string) $ref, 'part:') ? ($parts[substr((string) $ref, 5)] ?? null) : null;

            if (is_array($part['extent_mm'] ?? null)) {
                $box = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], 0.0)['size'];
                $out[] = ['ref' => (string) $ref, 'at' => $point, 'half' => self::workpieceYaw($box[0], $box[2], $size[0], $size[1]) === 0.0 ? [$box[0] / 2, $box[2] / 2] : [$box[2] / 2, $box[0] / 2], 'height' => (float) $box[1]];
            } elseif (is_array($props[$ref]['size_m'] ?? null)) {
                $out[] = ['ref' => (string) $ref, 'at' => $point, 'half' => [(float) $props[$ref]['size_m'][0] / 2, (float) $props[$ref]['size_m'][2] / 2], 'height' => (float) $props[$ref]['size_m'][1]];
            }
        }

        return $out;
    }

    /**
     * @return float the turn a workpiece takes on its support (workpiece of the rules): 0 when its longest horizontal side already lies along the longest horizontal side of the support, else 90
     */
    public static function workpieceYaw(float $partX, float $partZ, float $supportX, float $supportZ): float
    {
        return ($partX >= $partZ) === ($supportX >= $supportZ) ? 0.0 : 90.0;
    }

    /** @return bool whether two headings differ by a quarter turn (90° or 270°) */
    private static function quarter(float $a, float $b): bool
    {
        return abs(fmod(abs($a - $b), 180.0) - 90.0) < 1e-6;
    }

    /**
     * @param  array<string, mixed>  $row  an object of the layout
     * @param  array<string, mixed>  $support  the placed object whose top carries it
     * @param  list<array{ref: string, at: list<float>, half: list<float>}>  $taken  takenOnTop()
     * @return array<string, mixed> planner.no_room for an object the top the source puts it on has no free spot for (a layout problem no mode lets through), with its size, the top and what stands there
     */
    private static function roomProblem(array $row, array $support, array $taken): array
    {
        $size = [self::r((float) $row['size'][0]), self::r((float) $row['size'][2])];
        $top = [self::r((float) $support['size'][0]), self::r((float) $support['size'][2])];
        $name = (string) ($row['object']['name'] ?? '');

        return [
            'code' => 'planner.no_room', 'severity' => 'error', 'semantic_ref' => (string) $row['semantic_ref'], 'runtime_ref' => $row['built'] ? 'object:'.$row['runtime_id'] : null, 'support_ref' => (string) $support['semantic_ref'],
            'message' => "{$row['semantic_ref']} ({$name}, {$size[0]} × {$size[1]} m) không còn chỗ trống trên mặt {$support['semantic_ref']} ({$top[0]} × {$top[1]} m) mà nguồn đặt nó lên: ".($taken === [] ? 'vật lớn hơn mặt đỡ' : self::takenText($taken).' đã chiếm mặt đỡ').', không chỗ nào của mặt (kể cả quay 90°) đặt trọn vật mà không chồng — không đặt chồng, không đưa xuống sàn trái quan hệ nguồn; cần sửa nguồn (chỗ đặt khác) hoặc bố cục địa điểm.',
            'expected' => ['on' => (string) $support['semantic_ref'], 'clear_of' => array_column($taken, 'ref'), 'overlap_m' => (float) (self::rules()['tolerances']['overlap_m'] ?? 0.0)],
            'actual' => ['size_m' => $size, 'top_m' => $top, 'taken' => array_map(static fn (array $box): array => ['ref' => $box['ref'], 'at' => [self::r((float) $box['at'][0]), self::r((float) $box['at'][1])], 'size_m' => [self::r(2 * $box['half'][0]), self::r(2 * $box['half'][1])]], $taken)],
        ];
    }

    /**
     * @param  array{moved: bool, turn: float, blocking: list<array{ref: string, at: list<float>, half: list<float>}>}  $stood  standOnTop()
     * @return string why an object stands off the spot of the top the source gives it, for its assumption; empty when it stands there
     */
    private static function movedText(array $stood, string $support): string
    {
        if (! $stood['moved']) {
            return '';
        }

        return ($stood['blocking'] === [] ? '; chỗ đó không nằm trọn trên mặt' : '; '.self::takenText($stood['blocking']).' đã chiếm chỗ đó').", nên đặt ở chỗ trống gần nhất của mặt {$support}".($stood['turn'] === 0.0 ? '' : ', quay 90° trên mặt').' — không chồng lên vật nào, không rời khỏi vật đỡ nguồn nêu';
    }

    /**
     * @param  list<array{ref: string, at: list<float>, half: list<float>}>  $taken  takenOnTop()
     * @return string what stands on a top, each with its footprint
     */
    private static function takenText(array $taken): string
    {
        return implode(', ', array_map(static fn (array $box): string => $box['ref'].' ('.self::r(2 * $box['half'][0]).' × '.self::r(2 * $box['half'][1]).' m)', $taken));
    }

    /**
     * @param  array<string, mixed>  $row  a placed object
     * @return array<string, list<float>> its support face and the points of its component type, world
     */
    private static function anchors(array $row): array
    {
        $type = $row['profile']['component_type'] ?? null;
        $out = [];

        if (! is_string($type) || Moto3DPropCatalog::component($type) === null) {
            return $out;
        }

        foreach (Moto3DPropCatalog::componentPoints($type, $row['size']) as $name => $point) {
            $local = $point['position'];
            $turned = Moto3DCoordinates::rotateByHeading($local, (float) $row['heading']);
            $out[$name] = [self::r($row['transform']['position'][0] + $turned[0]), self::r($row['transform']['position'][1] + $turned[1]), self::r($row['transform']['position'][2] + $turned[2])];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $object  an object of a location
     * @return array<string, mixed> the first object profile whose words its name holds (then its description), with no unless word and, when it asks, one of its if_any words; else the fallback profile
     */
    private static function objectProfile(array $object): array
    {
        $rules = self::rules();

        foreach (['name', 'description'] as $field) {
            $words = self::words((string) ($object[$field] ?? ''));
            $all = self::words(($object['name'] ?? '').' '.($object['description'] ?? ''));

            foreach ((array) $rules['object_profiles'] as $profile) {
                if (array_intersect($words, (array) $profile['words']) === [] || array_intersect(self::words((string) ($object['name'] ?? '')), (array) $profile['unless']) !== []) {
                    continue;
                }

                if (isset($profile['if_any']) && array_intersect($all, (array) $profile['if_any']) === []) {
                    continue;
                }

                return $profile;
            }
        }

        return (array) $rules['fallback_object_profile'];
    }

    /**
     * @param  array<string, mixed>  $prop  a prop of the scene plan (id, name, kind, design_ref)
     * @param  array<string, array<string, mixed>>  $data  the appearance data of the shot by reference
     * @return array{record: ?array<string, mixed>, assumptions: list<array<string, mixed>>, problem: ?string} the registry record of the prop: the runtime tool, the prop of the library its kind and words choose, its scale; or why none
     */
    private static function propProfile(array $prop, array $data, array $shot): array
    {
        $ref = 'prop:'.(string) ($prop['id'] ?? '');
        $kind = (string) ($prop['kind'] ?? '');
        $words = self::words((string) ($prop['name'] ?? ''));
        $chosen = null;

        foreach ((array) self::rules()['prop_profiles'] as $profile) {
            $with = (array) ($profile['with_words'] ?? []);

            if (array_intersect($words, (array) $profile['words']) !== [] && ($with === [] || array_intersect($words, $with) !== []) && array_intersect($words, (array) ($profile['unless'] ?? [])) === [] && (in_array($kind, (array) $profile['kinds'], true) || $kind === '')) {
                $chosen = $profile;

                break;
            }
        }

        if ($chosen === null) {
            foreach ((array) self::rules()['prop_profiles'] as $profile) {
                if (in_array($kind, (array) $profile['kinds'], true) && ($profile['scale_from'] ?? null) !== null && is_string($prop['design_ref'] ?? null) && $prop['design_ref'] !== '') {
                    $chosen = $profile;

                    break;
                }
            }
        }

        if ($chosen === null) {
            return ['record' => null, 'assumptions' => [], 'problem' => "{$ref} ({$kind}, \"".($prop['name'] ?? '')."\") chưa có profile trong Moto3DFilmSetRules ".self::rules()['version'].' — cần thêm profile hoặc converter cho loại đạo cụ này; không thay bằng part hay vật khác.'];
        }

        $assumptions = [];
        $propId = $chosen['prop_id'] ?? null;

        if (is_array($chosen['prop_by_side'] ?? null)) {
            $text = mb_strtolower(implode(' ', array_filter([(string) ($prop['name'] ?? ''), (string) (self::firstPlacements($shot)[$ref]['condition'] ?? '')])));
            $side = str_contains($text, 'left') ? 'left' : (str_contains($text, 'right') ? 'right' : null);
            $riding = array_intersect($words, (array) ($chosen['riding_words'] ?? [])) !== [];
            $bySide = $riding ? (array) $chosen['riding_by_side'] : (array) $chosen['prop_by_side'];

            if ($side === null) {
                $side = 'right';
                $assumptions[] = ['path' => "film_set.props.{$ref}.side", 'value' => $side, 'basis' => "Nguồn không nói {$ref} ở tay nào: lấy tay phải."];
            }

            $propId = $bySide[$side] ?? null;
        }

        if (! is_string($propId) || Moto3DPropCatalog::prop($propId) === null) {
            return ['record' => null, 'assumptions' => [], 'problem' => "{$ref}: profile {$chosen['profile_id']} trỏ tới đạo cụ ".json_encode($propId).' mà thư viện đạo cụ không có.'];
        }

        $entry = (array) Moto3DPropCatalog::prop($propId);
        $scale = 1.0;
        $design = is_string($prop['design_ref'] ?? null) && $prop['design_ref'] !== '' ? ($data['part:'.$prop['design_ref']] ?? null) : null;

        if (($chosen['scale_from'] ?? null) === 'design_ref_length' && is_array($design['extent'] ?? null)) {
            $length = abs((float) $design['extent']['x_to'] - (float) $design['extent']['x_from']) / 1000;
            $scale = round($length / max(1e-6, (float) $entry['size_m'][0]), 4);
            $range = $entry['scale'] ?? null;

            if (is_array($range) && ($scale < (float) $range['min'] || $scale > (float) $range['max'])) {
                return ['record' => null, 'assumptions' => [], 'problem' => "{$ref}: dài {$length} m theo {$prop['design_ref']} cần scale {$scale}, ngoài khoảng {$range['min']}–{$range['max']} của đạo cụ {$propId}."];
            }

            $assumptions[] = ['path' => "film_set.props.{$ref}.scale", 'value' => $scale, 'basis' => "{$ref} là tấm mẫu riêng (không phải {$prop['design_ref']}): dài bằng {$prop['design_ref']} theo extent thiết kế ({$length} m), tỉ lệ đều."];
        }

        $runtime = (string) self::rules()['runtime_ids']['tool_prefix'].strtolower((string) $prop['id']);

        return ['record' => self::record($ref, 'prop', $runtime, ['profile_id' => (string) $chosen['profile_id'], 'prop_id' => $propId, 'props' => Moto3DPropCatalog::filmSha256()], [
            'prop_id' => $propId, 'scale' => $scale, 'design_ref' => $design === null ? null : 'part:'.$prop['design_ref'],
            'size_m' => array_map(static fn (mixed $value): float => self::r((float) $value * $scale), (array) $entry['size_m']),
            'provenance' => [['field' => 'profile', 'source' => "scene_plan/props/{$prop['id']}/kind+name"]] + ($design === null ? [] : [1 => ['field' => 'scale', 'source' => "design/parts/{$prop['design_ref']}/extent"]]),
            'assumptions' => [['path' => 'size_m', 'value' => $entry['size_m'], 'basis' => (string) $chosen['basis'].' '.(string) ($entry['assumption'] ?? '')]],
        ]), 'assumptions' => $assumptions, 'problem' => null];
    }

    /**
     * @param  array<string, array<string, mixed>>  $objects  the objects of the location by reference
     * @param  list<array<string, mixed>>  $zones  the zones of the location
     * @return array{kind: string, ref: ?string, side: ?string, wall: ?string, zone: ?string} what the position text of an object names: on, under, beside (left or right of) another object, against a wall, the middle of a zone, or nothing (free)
     */
    private static function relation(string $text, string $self, array $objects, array $zones): array
    {
        $relations = (array) self::rules()['relations'];
        $words = self::words($text);
        $has = static fn (string $name): bool => array_intersect($words, (array) $relations[$name]) !== [];
        $ref = null;
        $best = 0;

        foreach ($objects as $other => $row) {
            if ($other === $self) {
                continue;
            }

            $score = count(array_intersect($words, [...(array) ($row['profile']['words'] ?? []), ...self::words((string) ($row['object']['name'] ?? ''))]));

            if ($score > $best) {
                [$best, $ref] = [$score, $other];
            }
        }

        $zone = null;

        foreach ($zones as $row) {
            $names = array_diff(self::words((string) ($row['name'] ?? '')), ['area', 'zone', 'station', 'bay']);

            if (is_array($row) && array_intersect($words, $names) !== []) {
                $zone = (string) $row['id'];
            }
        }

        $side = $has('left') ? 'left' : ($has('right') ? 'right' : null);
        [$compass, $end] = self::compassOf($words);
        $wall = $compass ?? ($has('wall') || ($ref !== null && in_array($objects[$ref]['profile']['component_type'] ?? null, ['window'], true))
            ? ($side ?? ($has('rear') ? 'rear' : ($has('front') ? 'front' : 'rear')))
            : ($side !== null && $ref === null && $zone === null && in_array('side', $words, true) ? $side : null));

        $kind = match (true) {
            $has('under') && $ref !== null => 'under',
            $has('wall') => 'wall',
            $has('on') && $ref !== null => 'on',
            ($has('beside') || $side !== null) && $ref !== null => $side === null ? 'beside' : 'side',
            $has('on') && $zone !== null => 'zone',
            default => 'free',
        };

        if ($kind === 'under' && $ref !== null && ($objects[$ref]['profile']['component_type'] ?? null) === 'window') {
            $wall = $side ?? $wall;
        }

        return ['kind' => $kind, 'ref' => in_array($kind, ['under', 'on', 'beside', 'side'], true) ? $ref : null, 'side' => $side, 'wall' => $wall, 'zone' => $zone, 'end' => $kind === 'wall' ? $end : null];
    }

    /**
     * @param  list<string>  $words  the words of a position text
     * @return array{0: ?string, 1: ?string} the wall of the set a point of the compass right before a word of wall names (compass of the rules), and the wall of the end the text puts the object toward; null where the text names none
     */
    private static function compassOf(array $words): array
    {
        $rules = (array) (self::rules()['compass'] ?? []);
        $walls = (array) ($rules['walls'] ?? []);
        $ends = $walls + ['left' => 'left', 'right' => 'right', 'rear' => 'rear', 'front' => 'front'];
        $wall = null;
        $end = null;

        foreach ($words as $at => $word) {
            $next = $words[$at + 1] ?? null;

            if (isset($walls[$word]) && in_array($next, (array) self::rules()['relations']['wall'], true)) {
                $wall ??= (string) $walls[$word];
            }

            if (isset($ends[$word]) && in_array($next, (array) ($rules['end'] ?? []), true) && array_intersect(array_slice($words, max(0, $at - 2), min(2, $at)), (array) ($rules['toward'] ?? [])) !== []) {
                $end ??= (string) $ends[$word];
            }
        }

        return [$wall, $end];
    }

    /** @return string the kind of template a location is built with: the first location_kinds rule whose words its name or space holds and whose setting it has, else the default */
    private static function locationKind(array $location): string
    {
        $words = self::words(($location['name'] ?? '').' '.($location['space'] ?? ''));

        foreach ((array) self::rules()['location_kinds'] as $rule) {
            if (array_intersect($words, (array) $rule['words']) !== [] && in_array($location['setting'] ?? null, (array) $rule['settings'], true)) {
                return (string) $rule['kind'];
            }
        }

        return (string) self::rules()['default_location_kind'];
    }

    /** @return list<array<string, mixed>> the objects of a location: set_design.objects, then objects of the location not listed there, by id */
    private static function sourceObjects(array $location): array
    {
        $out = [];

        foreach ([...(array) ($location['set_design']['objects'] ?? []), ...(array) ($location['objects'] ?? [])] as $object) {
            if (is_array($object) && is_string($object['id'] ?? null) && ! isset($out[$object['id']])) {
                $out[$object['id']] = $object;
            }
        }

        return array_values($out);
    }

    /** @return ?array<string, mixed> the location the shot stands in */
    private static function placeOf(array $shot): ?array
    {
        $place = $shot['environment']['place'] ?? null;

        return is_array($place) && is_string($place['id'] ?? null) ? $place : null;
    }

    /** @return ?array<string, mixed> the object of the location a reference object:LOC/Onn names */
    private static function objectOf(?array $location, string $ref): ?array
    {
        if ($location === null || preg_match('#^object:([^/]+)/(.+)$#', $ref, $match) !== 1 || $match[1] !== $location['id']) {
            return null;
        }

        foreach (self::sourceObjects($location) as $object) {
            if ($object['id'] === $match[2]) {
                return $object;
            }
        }

        return null;
    }

    /** @return ?array<string, mixed> the zone of the location a reference zone:LOC/Znn names */
    private static function zoneOf(?array $location, string $ref): ?array
    {
        if ($location === null || preg_match('#^zone:([^/]+)/(.+)$#', $ref, $match) !== 1 || $match[1] !== $location['id']) {
            return null;
        }

        foreach ((array) ($location['zones'] ?? []) as $zone) {
            if (is_array($zone) && ($zone['id'] ?? null) === $match[2]) {
                return $zone;
            }
        }

        return null;
    }

    /** @return list<string> the part ids of a feature of the appearance */
    private static function featureParts(mixed $feature): array
    {
        return is_array($feature) ? array_values(array_filter((array) ($feature['parts'] ?? []), static fn (mixed $id): bool => is_string($id) && preg_match('/^P[0-9]{2,3}$/', $id) === 1)) : [];
    }

    /** @return array<string, array<string, mixed>> the data of every entry of the appearance of the shot, by reference */
    public static function appearance(array $shot): array
    {
        $out = [];

        foreach ((array) ($shot['appearance'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['ref'] ?? null) && is_array($entry['data'] ?? null)) {
                $out[$entry['ref']] ??= $entry['data'];
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> the placements of the first frame of the shot by subject */
    private static function firstPlacements(array $shot): array
    {
        return array_filter((array) ($shot['states']['frames']['first']['placements'] ?? $shot['states']['before']['placements'] ?? []), 'is_array');
    }

    /** @return list<string> every prop, object, zone and feature the shot shows or its camera aims at, in order */
    private static function namedRefs(array $shot): array
    {
        $camera = MotoShotFilmSource::typedCamera($shot)
            ? array_column((array) ($shot['camera']['bindings'] ?? []), 'ref')
            : [(string) ($shot['camera']['target_ref'] ?? ''), ...array_column((array) ($shot['camera']['path'] ?? []), 'look_at_ref')];
        $roles = [];

        foreach ((array) ($shot['actions'] ?? []) as $action) {
            foreach ((array) ($action['roles'] ?? []) as $role) {
                $roles[] = (string) ($role['ref'] ?? '');
            }
        }

        return array_values(array_unique(array_filter(array_map('strval', [...(array) ($shot['in_frame'] ?? []), ...$camera, ...$roles, ...array_keys(self::firstPlacements($shot))]), static fn (string $ref): bool => preg_match('/^(prop|object|zone|feature):/', $ref) === 1)));
    }

    /** @return array{size: list<float>, min: list<float>, max: list<float>, lengths: array<string, float>} the box of the present parts of the vehicle at rest, vehicle space (X across, Y up, Z along), and by part kind the longest present part of that kind along the vehicle */
    private static function vehicleBox(array $model): array
    {
        $anchor = (float) ($model['manifest']['coordinate']['x_anchor_mm'] ?? 0);
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        $lengths = [];

        foreach ((array) ($model['manifest']['parts'] ?? []) as $part) {
            if (! is_array($part) || ($part['present'] ?? false) !== true || ! is_array($part['extent_mm'] ?? null)) {
                continue;
            }

            $box = Moto3DCoordinates::extentToThreeBox($part['extent_mm'], $anchor);

            for ($k = 0; $k < 3; $k++) {
                $min[$k] = min($min[$k], $box['min'][$k]);
                $max[$k] = max($max[$k], $box['max'][$k]);
            }

            if (is_string($part['kind'] ?? null)) {
                $lengths[$part['kind']] = max($lengths[$part['kind']] ?? 0.0, $box['max'][2] - $box['min'][2]);
            }
        }

        if (! is_finite($min[0])) {
            return ['size' => [0.9, 1.2, 2.2], 'min' => [-0.45, 0.0, -1.1], 'max' => [0.45, 1.2, 1.1], 'lengths' => []];
        }

        ksort($lengths);

        return ['size' => [$max[0] - $min[0], $max[1] - $min[1], $max[2] - $min[2]], 'min' => $min, 'max' => $max, 'lengths' => $lengths];
    }

    /**
     * @param  array<string, mixed>  $profile  profile_id and what else identifies the profile
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed> a registry record
     */
    private static function record(string $ref, string $kind, ?string $runtime, array $profile, array $fields): array
    {
        return array_replace([
            'semantic_ref' => $ref, 'kind' => $kind, 'runtime_ref' => $runtime,
            'profile' => $profile + ['rules_version' => (string) self::rules()['version'], 'rules_sha256' => self::sha256()],
            'parent_ref' => null, 'size_m' => null, 'transform' => null, 'bounds' => null, 'anchors' => [], 'provenance' => [], 'assumptions' => [],
        ], $fields);
    }

    /** @return array{code: string, severity: string, semantic_ref: string, message: string} */
    private static function problem(string $code, string $ref, string $message): array
    {
        return ['code' => $code, 'severity' => 'error', 'semantic_ref' => $ref, 'message' => $message];
    }

    /** @return list<string> the lower-case words of a text, a reference written in it (idText()) being the one word of its id */
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(self::idText($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @return string the text with every reference written in it (a kind, a colon and an id: part:P12, prop:PR02, object:LOC01/O02) as the last segment of its id alone, so the colon of a reference never cuts a clause and the id reads as one word of the phrase it stands in
     */
    public static function idText(string $text): string
    {
        return (string) preg_replace(self::ID_IN_TEXT, '$1', $text);
    }

    /**
     * @return list<string> every reference written in a text (a kind, a colon and an id), in order
     */
    public static function textRefs(string $text): array
    {
        return preg_match_all('/(?<![\p{L}\p{N}_:\/])([a-z_]+:(?:[A-Za-z0-9_\-]+\/)*[A-Za-z0-9_\-]+)/u', $text, $match) > 0 ? array_values(array_unique($match[1])) : [];
    }

    private static function r(float $value): float
    {
        return round($value, 4) + 0.0;
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Luật bố cục bối cảnh phim 3D ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Luật bố cục bối cảnh phim 3D ('.self::FILE.') không đúng format '.self::FORMAT.'.');
        }

        $faults = self::keywordFaults($document);

        if ($faults !== []) {
            throw new RuntimeException('Luật bố cục bối cảnh phim 3D ('.self::FILE.') có danh sách từ khoá sai kiểu: '.implode('; ', $faults).'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }

    /** @var array<string, array{required: list<string>, optional: list<string>}> the keyword lists of each list of profiles of the rules, by its path */
    private const KEYWORD_LISTS = [
        'object_profiles' => ['required' => ['words', 'unless'], 'optional' => ['if_any', 'high_words']],
        'prop_profiles' => ['required' => ['words', 'kinds'], 'optional' => ['riding_words', 'with_words', 'unless']],
        'location_kinds' => ['required' => ['words', 'settings'], 'optional' => []],
    ];

    /**
     * @param  array<string, mixed>  $document  a rules document
     * @return list<string> the path of every keyword list of a profile that is missing where it is required or is not a list of non-empty texts (object_profiles, prop_profiles, location_kinds, fallback_object_profile, relations), each with what is wrong; empty when every list is read as the profiles expect
     */
    public static function keywordFaults(array $document): array
    {
        $faults = [];
        $check = static function (mixed $value, string $path) use (&$faults): void {
            if (! is_array($value) || ! array_is_list($value)) {
                $faults[] = "{$path} không phải danh sách";

                return;
            }

            foreach ($value as $index => $word) {
                if (! is_string($word) || trim($word) === '') {
                    $faults[] = "{$path}.{$index} không phải từ khoá (chuỗi không rỗng)";
                }
            }
        };

        foreach (self::KEYWORD_LISTS as $list => $keys) {
            $profiles = $document[$list] ?? null;

            if (! is_array($profiles) || ! array_is_list($profiles)) {
                $faults[] = "{$list} không phải danh sách";

                continue;
            }

            foreach ($profiles as $index => $profile) {
                if (! is_array($profile)) {
                    $faults[] = "{$list}.{$index} không phải profile";

                    continue;
                }

                foreach ($keys['required'] as $key) {
                    array_key_exists($key, $profile) ? $check($profile[$key], "{$list}.{$index}.{$key}") : $faults[] = "{$list}.{$index}.{$key} thiếu";
                }

                foreach ($keys['optional'] as $key) {
                    if (array_key_exists($key, $profile)) {
                        $check($profile[$key], "{$list}.{$index}.{$key}");
                    }
                }
            }
        }

        $fallback = $document['fallback_object_profile'] ?? null;

        if (! is_array($fallback)) {
            $faults[] = 'fallback_object_profile không phải profile';
        } else {
            foreach (['words', 'unless'] as $key) {
                if (array_key_exists($key, $fallback)) {
                    $check($fallback[$key], "fallback_object_profile.{$key}");
                }
            }
        }

        foreach (is_array($document['relations'] ?? null) ? $document['relations'] : [] as $name => $words) {
            $check($words, "relations.{$name}");
        }

        return $faults;
    }
}
