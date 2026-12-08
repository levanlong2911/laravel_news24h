<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The check of the ideas a two-step Phase 4 proposes (moto-script-ideas-v1), once the answer holds the one schema its run
 * sent and pinned: exactly three ideas with distinct ids, every required text written, at least one design ground, and
 * only ids of the film subject the run sent. It checks structure and ids only; it never judges the quality of an idea.
 */
final class MotoScriptIdeasCheck
{
    public const VERSION = 'moto-script-ideas-check-v1';

    /** @var string the first check, and a warning for each idea whose text is longer than the word budget its run pinned; the warning never holds the ideas back */
    public const WORD_BUDGET_VERSION = 'moto-script-ideas-check-v2';

    /** @var list<string> the fields of an idea its word count leaves out: its id and its lists of references */
    private const UNCOUNTED_FIELDS = ['id', 'feature_refs', 'part_refs'];

    /** @var int the number of ideas the step proposes */
    public const IDEA_COUNT = 3;

    /** @var list<string> the texts every idea writes */
    private const IDEA_TEXTS = ['title', 'core_idea', 'opening', 'design_assembly', 'reveal', 'ride', 'ending', 'sound_direction', 'difference_from_history'];

    /**
     * @param  ?array<string, mixed>  $response
     * @param  array<string, mixed>  $context  the context the ideas run pinned: its format and the ids of the film subject it sent
     * @param  list<array{code: string, path: string, message: string}>  $schema  the violations of the structure against the one schema the run sent and pinned
     * @return array{version: string, format: string, verdict: string, status: ?string, error: ?string, schema: list<string>, issues: list<string>, issue_kinds: list<string>, issue_codes: list<string>, unclassified: list<string>, warnings: list<string>, judge: string} unscored for an answer that is not a moto-script-ideas-v1 object, a failure for a schema violation or a status fail; otherwise each condition the writing step needs that the answer misses, as a requirement
     */
    public static function evaluate(?array $response, array $context, array $schema): array
    {
        if ($response === null) {
            return self::result(MotoScriptCheck::UNSCORED, null, 'Phản hồi không đọc được JSON.');
        }

        if (($response['format'] ?? null) !== MotoContract::SCRIPT_IDEAS_FORMAT) {
            return self::result(MotoScriptCheck::UNSCORED, null, 'Phản hồi không theo định dạng '.MotoContract::SCRIPT_IDEAS_FORMAT.'.');
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;
        $schemaLines = array_map(static fn (array $violation): string => trim($violation['path'].' '.$violation['message']), $schema);

        if ($schemaLines !== []) {
            return self::result(MotoScriptCheck::FAIL, $status, null, $schemaLines);
        }

        if ($status === 'fail') {
            return self::result(MotoScriptCheck::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? [])));
        }

        $ideas = array_values((array) $response['data']['ideas']);
        $partIds = array_values((array) ($context['film_subject']['part_ids'] ?? []));
        $featureIds = array_values((array) ($context['film_subject']['feature_ids'] ?? []));
        $wordBudget = is_array($context['word_budget'] ?? null) ? $context['word_budget'] : null;
        $issues = [];
        $warnings = [];

        if ((array) $response['flags'] !== []) {
            $issues[] = Finding::requirement('MotoScriptIdeasCheck.flags', 'flags: status ok nhưng flags không rỗng ('.implode('; ', (array) $response['flags']).').');
        }

        if (count($ideas) !== self::IDEA_COUNT) {
            $issues[] = Finding::requirement('MotoScriptIdeasCheck.count', 'data.ideas: phải đúng '.self::IDEA_COUNT.' ý tưởng; đang có '.count($ideas).'.');
        }

        $seen = [];

        foreach ($ideas as $index => $idea) {
            $path = "data.ideas[{$index}]";
            $ideaId = (string) $idea['id'];

            if (isset($seen[$ideaId])) {
                $issues[] = Finding::requirement('MotoScriptIdeasCheck.id', "{$path}.id: {$ideaId} lặp lại.");
            }

            $seen[$ideaId] = true;

            foreach (self::IDEA_TEXTS as $field) {
                if (trim((string) $idea[$field]) === '') {
                    $issues[] = Finding::requirement('MotoScriptIdeasCheck.text', "{$path}.{$field}: rỗng.");
                }
            }

            if ((array) $idea['feature_refs'] === [] && (array) $idea['part_refs'] === []) {
                $issues[] = Finding::requirement('MotoScriptIdeasCheck.grounds', "{$path}: không nêu feature_refs hay part_refs nào của film_subject.");
            }

            foreach ([
                'part_refs' => $partIds,
                'feature_refs' => $featureIds,
            ] as $field => $known) {
                $unknown = array_values(array_diff(array_map('strval', (array) $idea[$field]), $known));

                if ($unknown !== []) {
                    $issues[] = Finding::requirement('MotoScriptIdeasCheck.refs', "{$path}.{$field}: ".implode(', ', $unknown).' không có trong film_subject đã gửi.');
                }
            }

            $words = $wordBudget === null ? 0 : self::words($idea);

            if ($wordBudget !== null && $words > (int) $wordBudget['max']) {
                $warnings[] = "{$path} ({$ideaId}): {$words} từ, vượt ngân sách {$wordBudget['min']}–{$wordBudget['max']} từ của mỗi ý tưởng.";
            }
        }

        return self::result($issues === [] ? MotoScriptCheck::PASS : MotoScriptCheck::FAIL, $status, null, [], $issues, $warnings, $wordBudget === null ? self::VERSION : self::WORD_BUDGET_VERSION);
    }

    /**
     * @param  array<string, mixed>  $idea
     * @return int the words of every text of the idea, its risks included, without its id and its lists of references
     */
    public static function words(array $idea): int
    {
        $text = implode(' ', array_map(
            static fn (mixed $value): string => is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value,
            array_values(array_diff_key($idea, array_flip(self::UNCOUNTED_FIELDS))),
        ));
        $trimmed = trim($text);

        return $trimmed === '' ? 0 : count(preg_split('/\s+/u', $trimmed) ?: []);
    }

    /**
     * @param  array<string, mixed>  $document  a moto-script-ideas-v1 answer whose structure holds
     * @return list<string> the ids of its ideas, in their order
     */
    public static function ideaIds(array $document): array
    {
        return array_values(array_map(static fn (array $idea): string => (string) $idea['id'], array_values((array) ($document['data']['ideas'] ?? []))));
    }

    /**
     * @param  list<string>  $schema
     * @param  list<mixed>  $issues
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    private static function result(string $verdict, ?string $status, ?string $error, array $schema = [], array $issues = [], array $warnings = [], string $version = self::VERSION): array
    {
        return [
            'version' => $version,
            'format' => MotoContract::SCRIPT_IDEAS_FORMAT,
            'verdict' => $verdict,
            'status' => $status,
            'error' => $error,
            'schema' => $schema,
            ...Finding::fields($issues, $warnings),
            'judge' => MotoScriptCheck::JUDGE,
        ];
    }
}
