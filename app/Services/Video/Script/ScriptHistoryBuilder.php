<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The story history a two-step Phase 4 reads (scope owner_workflow): the approved and selected script of up to the
 * release's limit of projects of the same owner in the same workflow, the current project included, the most recently
 * selected first. Each script is taken only when ScriptSourceService still accepts it as the approved source of its
 * project; the fields kept are copied verbatim from the answer as it was written, each cut at a sentence end, and an
 * old format is read as it is, never converted or written again. Reads only; no model is called.
 */
final class ScriptHistoryBuilder
{
    /** @var int the most projects with a selected script read before the valid ones are taken */
    private const CANDIDATES_MAX = 50;

    public function __construct(
        private readonly ScriptSourceService $sources,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @param  VideoProject  $project  the project the script is written for: only projects of its owner are read, none when it has no owner
     * @param  string  $workflow  the workflow of the project
     * @param  array{version: string, scope: string, limit: int, text_max_chars: int}  $policy  MotoPipelineRelease::scriptHistory()
     * @return array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>} the history as the run pins it
     */
    public function build(VideoProject $project, string $workflow, array $policy): array
    {
        $ownerId = $project->admin_id;
        // After a controlled story restart the project has no selected script; the version it kept in the history of
        // releases is read as the earlier version of this film, first, so the new ideas can tell themselves apart from it.
        $kept = $this->keptEntry($project, $policy['text_max_chars']);
        $entries = $kept === null ? [] : [$kept];

        if (is_string($ownerId) && $ownerId !== '') {
            $categorySlugs = array_keys(array_filter((array) config('video.superyacht.contracts.categories'), static fn (mixed $categoryWorkflow): bool => $categoryWorkflow === $workflow));
            $candidates = $categorySlugs === [] ? collect() : $this->projects->findProjectsWithScriptSelectionOfOwner($ownerId, $categorySlugs, self::CANDIDATES_MAX);

            foreach ($candidates as $candidate) {
                if (count($entries) >= $policy['limit']) {
                    break;
                }

                if ($candidate->admin_id !== $ownerId) {
                    continue;
                }

                $entry = $this->entryOf((string) $candidate->id, (array) ($candidate->metadata_json[ScriptSourceService::SELECTION_KEY] ?? []), $policy['text_max_chars']);

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        }

        return self::pinned($policy, $entries);
    }

    /**
     * @param  array{version: string, scope: string}  $policy
     * @param  list<array<string, mixed>>  $entries
     * @return array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}
     */
    public static function pinned(array $policy, array $entries): array
    {
        return [
            'version' => $policy['version'],
            'scope' => $policy['scope'],
            'sha256' => CanonicalJson::hash($entries),
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the stored input of a script_ideas run, with its metadata
     * @return array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>} the history that run pinned, taken again only when its entries still give the hash it pinned
     *
     * @throws RuntimeException when the run pinned no history or the stored entries do not give its hash: no model is called
     */
    public static function pinnedOf(array $input): array
    {
        $pin = $input['story_history'] ?? null;
        $entries = PlanningStageStore::metadataOf($input)['history'] ?? null;

        if (! is_array($pin) || ! is_string($pin['sha256'] ?? null) || ! is_array($entries) || ! array_is_list($entries)) {
            throw new RuntimeException('Lượt đề xuất ý tưởng không lưu lịch sử phim đã ghim — không dùng lại, không gọi model.');
        }

        if (! hash_equals($pin['sha256'], CanonicalJson::hash($entries))) {
            throw new RuntimeException('Lịch sử phim đã ghim của lượt đề xuất ý tưởng không khớp hash đã lưu — không dùng lại, không gọi model.');
        }

        return [
            'version' => (string) ($pin['version'] ?? ''),
            'scope' => (string) ($pin['scope'] ?? ''),
            'sha256' => $pin['sha256'],
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<string, mixed>  $selection  the script selection the project stored
     * @return ?array<string, mixed> the history entry of the selected script, null when the source policy no longer accepts it or its format is not read
     */
    private function entryOf(string $projectId, array $selection, int $maxChars): ?array
    {
        $stageId = $selection['stage_id'] ?? null;

        if (! is_string($stageId) || $stageId === '') {
            return null;
        }

        $stage = $this->sources->scriptStage($projectId, $stageId);

        if ($stage === null) {
            return null;
        }

        try {
            $approved = $this->sources->approvedSource($projectId, $stage);
        } catch (RuntimeException) {
            return null;
        }

        return self::extract($approved['answer'], [
            'project_id' => $projectId,
            'script_stage_id' => (string) $approved['stage_id'],
            'content_hash' => (string) $approved['token']['content_hash'],
        ], $maxChars);
    }

    /**
     * @return ?array<string, mixed> the history entry of the script the newest story restart of the project kept (MotoPipelineRelease::keptStorySelections()), its source marked superseded_by restart_story: read only while it is still a succeeded script run of this project whose answer, checked again under its pinned contract, gives the content hash the kept selection names and passes its check; null otherwise. It is never selected again
     */
    private function keptEntry(VideoProject $project, int $maxChars): ?array
    {
        $projectId = (string) $project->id;
        $selection = MotoPipelineRelease::keptStorySelections((array) $project->metadata_json)['selections'][ScriptSourceService::SELECTION_KEY] ?? null;
        $evaluation = self::keptScript($this->sources, $projectId, $selection);

        if ($evaluation === null) {
            return null;
        }

        return self::extract((array) $evaluation['document'], [
            'project_id' => $projectId,
            'script_stage_id' => (string) $selection['stage_id'],
            'content_hash' => (string) $evaluation['content_hash'],
            'superseded_by' => MotoPipelineRelease::RESTART_STORY_KEY,
        ], $maxChars);
    }

    /**
     * @param  mixed  $selection  a script selection a story restart kept
     * @return ?array<string, mixed> the evaluation of the script run it names (ScriptSourceService::inspect()), while that run is a succeeded script of the project, its answer gives the content hash the selection names and it passes its check; null otherwise
     */
    public static function keptScript(ScriptSourceService $sources, string $projectId, mixed $selection): ?array
    {
        $stageId = is_array($selection) ? ($selection['stage_id'] ?? null) : null;
        $stage = is_string($stageId) && $stageId !== '' ? $sources->scriptStage($projectId, $stageId) : null;

        if ($stage === null) {
            return null;
        }

        [$evaluation, $problem] = $sources->inspect($projectId, $stage);

        return $problem === null
            && is_string($evaluation['content_hash'] ?? null)
            && hash_equals((string) ($selection['content_hash'] ?? ''), $evaluation['content_hash'])
            && MotoCheckRules::usable((array) ($evaluation['check'] ?? []))
            && is_array($evaluation['document'] ?? null)
            ? $evaluation
            : null;
    }

    /**
     * @param  array<string, mixed>  $answer  an approved script as the model wrote it
     * @param  array{project_id: string, script_stage_id: string, content_hash: string}  $source
     * @return ?array{source: array{project_id: string, script_stage_id: string, content_hash: string}, format: string, idea: array{main_idea: string, logline: string}, opening: array{intent: string, action: string}, assembly: string, reveal: string, ride_and_ending: array{intent: string, last_action: string, payoff: string}, characters: list<string>} the fields of the script the history keeps, verbatim and cut at a sentence end; null for a format this reader does not read
     */
    public static function extract(array $answer, array $source, int $maxChars): ?array
    {
        $format = $answer['format'] ?? null;
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $story = is_array($data['story'] ?? null) ? $data['story'] : [];
        $beats = array_values(array_filter((array) ($data['beats'] ?? []), 'is_array'));
        $characters = array_values(array_filter((array) ($data['characters'] ?? []), 'is_array'));

        if ($beats === []) {
            return null;
        }

        $clip = static fn (mixed $text): string => self::sentences(is_string($text) ? $text : '', $maxChars);
        $firstBeat = $beats[0];
        $lastBeat = $beats[count($beats) - 1];
        $heroBeat = self::beatWithId($beats, $story['hero_beat'] ?? null);

        if ($format === MotoContract::SCRIPT_FORMAT_V4) {
            $assemblyBeats = array_values(array_filter($beats, static fn (array $beat): bool => ($beat['act'] ?? null) === 'assembly'));
            usort($assemblyBeats, static fn (array $left, array $right): int => (int) ($right['duration_ms'] ?? 0) <=> (int) ($left['duration_ms'] ?? 0));
            $rideBeat = self::firstOfAct($beats, 'ride');

            return [
                'source' => $source,
                'format' => $format,
                'idea' => ['main_idea' => $clip($story['main_idea'] ?? null), 'logline' => $clip($story['logline'] ?? null)],
                'opening' => ['intent' => $clip($firstBeat['visual_intent'] ?? null), 'action' => $clip($firstBeat['action'] ?? null)],
                'assembly' => $clip($assemblyBeats[0]['action'] ?? null),
                'reveal' => $clip($heroBeat['visual_intent'] ?? null),
                'ride_and_ending' => ['intent' => $clip($rideBeat['visual_intent'] ?? null), 'last_action' => $clip($lastBeat['action'] ?? null), 'payoff' => $clip($story['final_payoff'] ?? null)],
                'characters' => array_map(static fn (array $character): string => trim((string) ($character['id'] ?? '').' '.(string) ($character['role_id'] ?? '')).': '.$clip($character['description'] ?? null), $characters),
            ];
        }

        if (in_array($format, [MotoContract::SCRIPT_FORMAT, MotoContract::SCRIPT_FORMAT_V2, MotoContract::SCRIPT_FORMAT_V3], true)) {
            $shapeBeat = self::beatWithId($beats, is_array($story['motorcycle'] ?? null) ? ($story['motorcycle']['shape_beat'] ?? null) : null) ?? self::firstOfAct($beats, 'fabrication');
            $experienceBeat = self::firstOfAct($beats, 'experience');
            $lastEvents = array_values(array_filter((array) ($lastBeat['events'] ?? []), 'is_array'));
            $firstEvents = array_values(array_filter((array) ($firstBeat['events'] ?? []), 'is_array'));

            return [
                'source' => $source,
                'format' => $format,
                'idea' => ['main_idea' => $clip($story['theme'] ?? $story['spine'] ?? null), 'logline' => $clip($story['logline'] ?? null)],
                'opening' => ['intent' => $clip($firstBeat['purpose'] ?? null), 'action' => $clip($firstEvents[0]['action'] ?? null)],
                'assembly' => $clip($shapeBeat['purpose'] ?? null),
                'reveal' => $clip($heroBeat['purpose'] ?? null),
                'ride_and_ending' => ['intent' => $clip($experienceBeat['purpose'] ?? null), 'last_action' => $clip($lastEvents === [] ? null : ($lastEvents[count($lastEvents) - 1]['action'] ?? null)), 'payoff' => $clip($lastBeat['purpose'] ?? null)],
                'characters' => array_map(static fn (array $character): string => trim((string) ($character['id'] ?? '').' '.implode(',', array_map('strval', (array) ($character['role_ids'] ?? [])))).': '.$clip($character['description'] ?? null), $characters),
            ];
        }

        return null;
    }

    /**
     * @return string the text whole when it is not longer than the limit; otherwise its first sentences that fit, and at least the first sentence whole, so no sentence is ever cut
     */
    public static function sentences(string $text, int $maxChars): string
    {
        $text = trim($text);

        if (mb_strlen($text) <= $maxChars) {
            return $text;
        }

        $kept = '';

        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text] as $sentence) {
            $next = $kept === '' ? $sentence : $kept.' '.$sentence;

            if ($kept !== '' && mb_strlen($next) > $maxChars) {
                break;
            }

            $kept = $next;
        }

        return $kept;
    }

    /**
     * @param  list<array<string, mixed>>  $beats
     * @return ?array<string, mixed>
     */
    private static function beatWithId(array $beats, mixed $beatId): ?array
    {
        foreach ($beats as $beat) {
            if (is_string($beatId) && ($beat['id'] ?? null) === $beatId) {
                return $beat;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $beats
     * @return ?array<string, mixed>
     */
    private static function firstOfAct(array $beats, string $act): ?array
    {
        foreach ($beats as $beat) {
            if (($beat['act'] ?? null) === $act) {
                return $beat;
            }
        }

        return null;
    }
}
