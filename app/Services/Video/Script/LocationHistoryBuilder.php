<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\LocationSourceService;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoLocationPlanner;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoSetDesign;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The location history a release of the story world sends (policy script.location_history, scope owner_workflow): the
 * location set in use of up to the release's limit of projects of the same owner in the same workflow — the projects
 * the story history reads, most recently selected script first, the current project included — each taken only when
 * LocationSourceService still accepts it as the set in use of its project and its script can still be read. For each
 * place: its name, its kind, its space, its architecture or terrain, the light of its views and whether the opening,
 * the reveal (the hero beat) or the ending of its script took place there. Values are copied as the answers wrote them,
 * every format of a stored set read as it is; only the length is cut, mechanically at a sentence end, to the release's
 * budget per project, and an entry says when it was cut. The ideas run pins what it sent (pinned(), sha256); the script
 * run takes that pin again (pinnedOf()) and Phase 5 takes what the approved script pinned: a project changed or approved
 * later never alters a pinned history. Reads only; no model is called.
 */
final class LocationHistoryBuilder
{
    /** @var string the key under which a run pins the history (input) and keeps its entries (metadata) */
    public const KEY = 'location_history';

    /** @var int the most projects with a selected script read before the valid ones are taken */
    private const CANDIDATES_MAX = 50;

    public function __construct(
        private readonly ScriptSourceService $scripts,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly LocationSourceService $locations,
    ) {}

    /**
     * @param  VideoProject  $project  the project the script is written for: only projects of its owner are read, none when it has no owner
     * @param  string  $workflow  the workflow of the project
     * @param  array{version: string, scope: string, limit: int, project_max_chars: int}  $policy  MotoPipelineRelease::locationHistory()
     * @return array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>} the history as the run pins it
     */
    public function build(VideoProject $project, string $workflow, array $policy): array
    {
        $ownerId = $project->admin_id;
        // After a controlled story restart the project selects no script or set; the version it kept in the history of
        // releases is read as the earlier version of this film, first, so the new story can tell itself apart from it.
        $kept = $this->keptEntry($project, $policy['project_max_chars']);
        $entries = $kept === null ? [] : [$kept];

        if (is_string($ownerId) && $ownerId !== '') {
            $categorySlugs = array_keys(array_filter((array) config('video.superyacht.contracts.categories'), static fn (mixed $categoryWorkflow): bool => $categoryWorkflow === $workflow));
            $candidates = $categorySlugs === [] ? collect() : $this->projects->findProjectsWithScriptSelectionOfOwner($ownerId, $categorySlugs, self::CANDIDATES_MAX);

            foreach ($candidates as $candidate) {
                if (count($entries) >= $policy['limit']) {
                    break;
                }

                if ($candidate->admin_id !== $ownerId || ! is_array($candidate->metadata_json[LocationSourceService::SELECTION_KEY]['text'] ?? null)) {
                    continue;
                }

                $entry = $this->entryOf((string) $candidate->id, $policy['project_max_chars']);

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
     * @param  array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>}  $history
     * @return array{version: string, scope: string, sha256: string, sources: list<array<string, mixed>>} what a run pins in its input: the version, scope and hash of the history and the source of each entry
     */
    public static function pin(array $history): array
    {
        return [
            'version' => $history['version'],
            'scope' => $history['scope'],
            'sha256' => $history['sha256'],
            'sources' => array_values(array_column($history['entries'], 'source')),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the stored input of a run, with its metadata
     * @return ?array{version: string, scope: string, sha256: string, entries: list<array<string, mixed>>} the history that run pinned, taken again only when its entries still give the hash it pinned; null when the run pinned none (a release without a location history)
     *
     * @throws RuntimeException when the run pinned a history whose stored entries are missing or do not give its hash: no model is called
     */
    public static function pinnedOf(array $input): ?array
    {
        $pin = $input[self::KEY] ?? null;

        if ($pin === null) {
            return null;
        }

        $entries = PlanningStageStore::metadataOf($input)[self::KEY] ?? null;

        if (! is_array($pin) || ! is_string($pin['sha256'] ?? null) || ! is_array($entries) || ! array_is_list($entries)) {
            throw new RuntimeException('Lượt chạy đã ghim lịch sử bối cảnh nhưng không lưu đủ các mục của nó — không dùng lại, không gọi model.');
        }

        if (! hash_equals($pin['sha256'], CanonicalJson::hash($entries))) {
            throw new RuntimeException('Lịch sử bối cảnh đã ghim của lượt chạy không khớp hash đã lưu — không dùng lại, không gọi model.');
        }

        return [
            'version' => (string) ($pin['version'] ?? ''),
            'scope' => (string) ($pin['scope'] ?? ''),
            'sha256' => $pin['sha256'],
            'entries' => $entries,
        ];
    }

    /**
     * @return ?array<string, mixed> the history entry of the location set the project uses, null when the set or its script is no longer accepted, or its answer cannot be read
     */
    private function entryOf(string $projectId, int $maxChars): ?array
    {
        try {
            $text = $this->locations->approvedText($projectId);
            $script = $this->scripts->approvedForLocations($projectId);
        } catch (RuntimeException) {
            return null;
        }

        return self::entryFrom($projectId, (string) $text['stage']->id, (array) $text['evaluation'], (array) $script['answer'], $maxChars, []);
    }

    /**
     * @return ?array<string, mixed> the history entry of the location set the newest story restart of the project kept (MotoPipelineRelease::keptStorySelections()), with the script it kept for the beat roles, its source marked superseded_by restart_story: read only while the set is a succeeded locations run of this project whose answer, checked again under its pinned contract, gives the content hash the kept selection names and passes its check, and the kept script reads the same way (ScriptHistoryBuilder::keptScript()); null otherwise. Neither is selected again
     */
    private function keptEntry(VideoProject $project, int $maxChars): ?array
    {
        $projectId = (string) $project->id;
        $kept = MotoPipelineRelease::keptStorySelections((array) $project->metadata_json)['selections'] ?? [];
        $text = is_array($kept[LocationSourceService::SELECTION_KEY]['text'] ?? null) ? $kept[LocationSourceService::SELECTION_KEY]['text'] : null;
        $stageId = $text['stage_id'] ?? null;
        $stage = is_string($stageId) && $stageId !== '' ? $this->locations->locationStage($projectId, $stageId) : null;
        $script = ScriptHistoryBuilder::keptScript($this->scripts, $projectId, $kept[ScriptSourceService::SELECTION_KEY] ?? null);

        if ($stage === null || $script === null) {
            return null;
        }

        [$evaluation, $problem] = $this->locations->inspect($projectId, $stage);

        if ($problem !== null || ! is_string($evaluation['content_hash'] ?? null) || ! hash_equals((string) ($text['content_hash'] ?? ''), $evaluation['content_hash']) || ! MotoCheckRules::usable((array) ($evaluation['check'] ?? []))) {
            return null;
        }

        return self::entryFrom($projectId, (string) $stage->id, $evaluation, (array) $script['document'], $maxChars, ['superseded_by' => MotoPipelineRelease::RESTART_STORY_KEY]);
    }

    /**
     * @param  array<string, mixed>  $evaluation  the evaluation of the location set: its document and content hash
     * @param  array<string, mixed>  $script  the script the set was made from, as the model wrote it
     * @param  array<string, string>  $mark  what the source says besides its ids
     */
    private static function entryFrom(string $projectId, string $stageId, array $evaluation, array $script, int $maxChars, array $mark): ?array
    {
        $document = (array) ($evaluation['document'] ?? []);
        $format = (string) ($document['format'] ?? '');
        $data = self::readable($format, (array) ($document['data'] ?? []));

        if ($data === null) {
            return null;
        }

        return self::extract($data, $script, [
            'project_id' => $projectId,
            'locations_stage_id' => $stageId,
            'content_hash' => (string) ($evaluation['content_hash'] ?? ''),
            'format' => $format,
        ] + $mark, $maxChars);
    }

    /**
     * @param  array<string, mixed>  $data  the data block of a stored location set
     * @return ?array<string, mixed> the data read in the shape of its format family: compact records (moto-locations-v6) and floor plans (moto-locations-v7) as their columns name them, a set design dossier (moto-locations-v4) with the light of each plate read from its lighting plan, every other format as it is; null when the compact rows do not read
     */
    private static function readable(string $format, array $data): ?array
    {
        try {
            return match (MotoContract::locationFamily($format)) {
                'compact', 'layout' => MotoLocationPlanner::read(['format' => $format, 'data' => $data]),
                'set_design' => MotoSetDesign::normalize($data),
                default => $data,
            };
        } catch (\InvalidArgumentException|\TypeError) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data  the data of a location set, read by readable()
     * @param  array<string, mixed>  $script  the approved script the set was made from, as the model wrote it
     * @param  array{project_id: string, locations_stage_id: string, content_hash: string, format: string}  $source
     * @return array{source: array<string, string>, places: list<array{name: string, kind: string, space: string, architecture: string, light: list<string>, used_for: list<string>}>, truncated: bool} each place in the order of the answer: name; kind (its kind and setting, as the format has them); space; architecture (the architecture of its set, or the surfaces and fixed landmarks of an earlier format); light (the time and light of each of its views, once each); used_for (opening, reveal, ending: the first beat, the hero beat and the last beat of the script that one of its views serves). The text of all places together — name, kind, space, architecture and light — counts against the budget. The name and kind are never cut. The rest is handed out in rounds, so no place spends the budget of the others: each round gives every field of every place its next sentence (an architecture list its next item), the place of the reveal first, then the ending, the opening and the others in the order of the answer; a field keeps a beginning of its text cut at a sentence end and stops at the first sentence that no longer fits. truncated says whether anything was shortened or left out
     */
    public static function extract(array $data, array $script, array $source, int $maxChars): array
    {
        $beats = array_values(array_filter((array) ($script['data']['beats'] ?? []), 'is_array'));
        $roles = array_filter([
            'opening' => $beats === [] ? null : ($beats[0]['id'] ?? null),
            'reveal' => $script['data']['story']['hero_beat'] ?? null,
            'ending' => $beats === [] ? null : ($beats[count($beats) - 1]['id'] ?? null),
        ], 'is_string');
        $backgrounds = array_values(array_filter((array) ($data['backgrounds'] ?? []), 'is_array'));
        $places = [];
        $fields = [];

        foreach (array_values(array_filter((array) ($data['locations'] ?? []), 'is_array')) as $place) {
            $id = $place['id'] ?? null;
            $views = array_values(array_filter($backgrounds, static fn (array $background): bool => ($background['location'] ?? null) === $id));
            $light = [];
            $servedBeats = [];

            foreach ($views as $view) {
                $line = self::lightOf($view);

                if ($line !== '' && ! in_array($line, $light, true)) {
                    $light[] = $line;
                }

                foreach ((array) ($view['uses'] ?? []) as $use) {
                    if (is_array($use) && is_string($use['beat'] ?? null)) {
                        $servedBeats[$use['beat']] = true;
                    }
                }
            }

            $places[] = [
                'name' => is_string($place['name'] ?? null) ? $place['name'] : '',
                'kind' => implode(', ', array_values(array_filter([$place['kind'] ?? null, $place['setting'] ?? null], static fn (mixed $value): bool => is_string($value) && $value !== ''))),
                'space' => '',
                'architecture' => '',
                'light' => [],
                'used_for' => array_keys(array_filter($roles, static fn (string $beat): bool => isset($servedBeats[$beat]))),
            ];
            // The fields of a place in the order a round serves them: its space, its first light, its architecture, its other lights.
            $fields[] = [
                'space' => self::units(is_string($place['space'] ?? null) ? $place['space'] : '', false),
                'light.0' => self::units($light[0] ?? '', false),
                'architecture' => self::units(self::architectureOf($place), true),
                ...array_combine(array_map(static fn (int $line): string => "light.{$line}", array_keys(array_slice($light, 1, null, true))), array_map(static fn (string $line): array => self::units($line, false), array_slice($light, 1))),
            ];
        }

        // The name and kind are never cut, but they count against the budget of the project first.
        $budget = $maxChars - array_sum(array_map(static fn (array $place): int => mb_strlen($place['name']) + mb_strlen($place['kind']), $places));
        $rank = static fn (array $place): int => min([4, ...array_map(static fn (string $role): int => ['reveal' => 0, 'ending' => 1, 'opening' => 2][$role], $place['used_for'])]);
        $order = array_keys($places);
        usort($order, static fn (int $a, int $b): int => [$rank($places[$a]), $a] <=> [$rank($places[$b]), $b]);
        $kept = array_map(static fn (array $placeFields): array => array_map(static fn (): int => 0, $placeFields), $fields);
        $open = array_map(static fn (array $placeFields): array => array_map(static fn (array $units): bool => $units !== [], $placeFields), $fields);

        do {
            $progress = false;

            foreach ($order as $index) {
                foreach ($fields[$index] as $key => $units) {
                    if (! $open[$index][$key]) {
                        continue;
                    }

                    $next = $kept[$index][$key];
                    $cost = mb_strlen($units[$next]['text']) + ($next === 0 ? 0 : mb_strlen($units[$next - 1]['separator']));

                    if ($cost > $budget) {
                        $open[$index][$key] = false;

                        continue;
                    }

                    $budget -= $cost;
                    $kept[$index][$key] = $next + 1;
                    $open[$index][$key] = $next + 1 < count($units);
                    $progress = true;
                }
            }
        } while ($progress);

        $truncated = false;

        foreach ($fields as $index => $placeFields) {
            foreach ($placeFields as $key => $units) {
                $truncated = $truncated || $kept[$index][$key] < count($units);
                $text = self::joined(array_slice($units, 0, $kept[$index][$key]));

                if ($text === '') {
                    continue;
                }

                if (str_starts_with($key, 'light.')) {
                    $places[$index]['light'][] = $text;
                } else {
                    $places[$index][$key] = $text;
                }
            }
        }

        return ['source' => $source, 'places' => $places, 'truncated' => $truncated];
    }

    /**
     * @param  bool  $items  an architecture: a list joined by semicolons is split at its items too
     * @return list<array{text: string, separator: string}> the sentences of the text (and, for a list, its items) in their order, each with what joins it to the next
     */
    private static function units(string $text, bool $items): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $parts = preg_split($items ? '/((?<=[.!?])\s+|;\s+)/u' : '/((?<=[.!?])\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $units = [];

        for ($index = 0; $index < count($parts); $index += 2) {
            $units[] = ['text' => $parts[$index], 'separator' => str_contains($parts[$index + 1] ?? '', ';') ? '; ' : ' '];
        }

        return $units;
    }

    /** @param list<array{text: string, separator: string}> $units */
    private static function joined(array $units): string
    {
        $text = '';

        foreach ($units as $index => $unit) {
            $text .= ($index === 0 ? '' : $units[$index - 1]['separator']).$unit['text'];
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $place
     * @return string the architecture of the set (moto-locations-v5/v6 text, or each element of a moto-locations-v4 set by its name and description), or the surfaces and fixed landmarks an earlier format lists, joined in their order
     */
    private static function architectureOf(array $place): string
    {
        $architecture = $place['set_design']['architecture'] ?? null;

        if (is_string($architecture)) {
            return trim($architecture);
        }

        $parts = [];

        if (is_array($architecture)) {
            foreach ($architecture as $element) {
                if (is_string($element)) {
                    $parts[] = $element;
                } elseif (is_array($element)) {
                    $parts[] = implode(': ', array_values(array_filter([$element['name'] ?? null, $element['description'] ?? null], static fn (mixed $value): bool => is_string($value) && $value !== '')));
                }
            }
        } else {
            foreach (['surfaces', 'fixed_landmarks'] as $key) {
                foreach ((array) ($place[$key] ?? []) as $item) {
                    if (is_string($item)) {
                        $parts[] = $item;
                    }
                }
            }
        }

        return trim(implode('; ', array_filter($parts, static fn (string $part): bool => trim($part) !== '')));
    }

    /**
     * @param  array<string, mixed>  $view
     * @return string the time of day and the light of a view as the answer wrote them: the lighting of moto-locations-v5/v6, or the light description of an earlier format, behind its time of day when it states one
     */
    private static function lightOf(array $view): string
    {
        $light = is_string($view['lighting'] ?? null) ? $view['lighting'] : (is_string($view['light']['description'] ?? null) ? $view['light']['description'] : '');
        $time = is_string($view['time_of_day'] ?? null) ? trim($view['time_of_day']) : '';
        $light = trim($light);

        return $time === '' || $light === '' ? $light : "{$time}: {$light}";
    }
}
