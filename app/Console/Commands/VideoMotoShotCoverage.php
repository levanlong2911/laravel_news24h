<?php

namespace App\Console\Commands;

use App\Services\Video\PlanningStageStore;
use App\Services\Video\ShotSourceService;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoShots;
use App\Video\Moto\MotoShotsCheck;
use App\Video\Script\ScriptEvaluation;
use Illuminate\Console\Command;

class VideoMotoShotCoverage extends Command
{
    protected $signature = 'video:moto-shot-coverage
        {project : Video project id}
        {--stage= : Shot list stage id; the approved shot plan of the project when omitted}
        {--camera : Report the camera of the plan instead: its check, the faults that can be told apart, the copy proposed for them and how the camera is put together}
        {--answer= : With --camera, a JSON answer file read by the contract and the context the stage pinned, in place of its stored answer}
        {--candidate= : With --camera, a new file to write the proposed copy to — never the answer file, never a file that exists; nothing of the project is written}
        {--json : Print the report as JSON}';

    protected $description = 'Report, scene by scene, how a stored moto shot plan covers the events and the work of its pinned scene plan, or with --camera how its camera is planned; read-only, no model is called and nothing of the project is written';

    public function __construct(private readonly ShotSourceService $shots)
    {
        parent::__construct();
    }

    public function handle(ScriptEvaluation $evaluator): int
    {
        $projectId = (string) $this->argument('project');
        $stageId = $this->option('stage');
        $stageId = is_string($stageId) && $stageId !== '' ? $stageId : ($this->shots->selection($projectId)['stage_id'] ?? null);

        if (! is_string($stageId)) {
            $this->error('The project has no approved shot plan — pass --stage=<shot stage id>.');

            return self::FAILURE;
        }

        $stage = $this->shots->shotStage($projectId, $stageId);

        if ($stage === null) {
            $this->error("Shot stage {$stageId} is not a finished shot plan of project {$projectId}.");

            return self::FAILURE;
        }

        [$evaluation, $problem] = $this->shots->inspect($projectId, $stage);

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $metadata = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $context = (array) ($metadata['context'] ?? []);

        if ($this->option('camera')) {
            return $this->camera($evaluator, $projectId, $stageId, $evaluation, $metadata);
        }

        $policy = $context['shot_editing_policy'] ?? null;

        if ($policy !== MotoShotsCheck::COVERAGE) {
            $this->error('Shot stage '.$stageId.' is written under policy '.json_encode($policy).'; this report reads plans of '.MotoShotsCheck::COVERAGE.'.');

            return self::FAILURE;
        }

        $verdict = (string) ($evaluation['check']['verdict'] ?? MotoShotsCheck::UNSCORED);
        $report = MotoShotsCheck::coverageReport((array) ($evaluation['derived']['shots'] ?? $evaluation['document']['data']['shots'] ?? []), $context);
        $budget = (int) ($context['shot_budget']['max'] ?? 0);
        $problems = [
            ...($verdict === MotoShotsCheck::PASS ? [] : ["Check {$verdict}: ".implode(' | ', array_map(static fn (mixed $issue): string => is_string($issue) ? $issue : (string) json_encode($issue, JSON_UNESCAPED_UNICODE), [...(array) ($evaluation['check']['schema'] ?? []), ...(array) ($evaluation['check']['issues'] ?? [])]))]),
            ...($budget > 0 && $report['shot_count'] > $budget ? ["{$report['shot_count']} shot vượt ngân sách {$budget} shot của phim."] : []),
            ...$report['problems'],
        ];
        $result = [
            'project' => $projectId,
            'stage' => $stageId,
            'policy' => $policy,
            'verdict' => $verdict,
            'budget' => $budget,
            'shot_count' => $report['shot_count'],
            'duration_ms' => $report['duration_ms'],
            'scenes' => $report['scenes'],
            'problems' => $problems,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line("Shot plan {$stageId} · {$policy} · check {$verdict} · {$report['shot_count']}/{$budget} shot · {$report['duration_ms']} ms");

        foreach ($report['scenes'] as $scene) {
            $this->newLine();
            $this->info("{$scene['scene']} · {$scene['shot_count']} shot · {$scene['duration_ms']} ms · ".implode(', ', $scene['shots']));

            foreach ($scene['events'] as $event) {
                $this->line("  {$event['event']}: ".($event['progress'] === [] ? '—' : implode(' → ', array_map(static fn (array $link): string => "{$link['shot']} {$link['phase']} [".implode(',', $link['step_ids']).']', $event['progress']))));
            }

            foreach ($scene['work'] as $item) {
                $this->line("  work {$item['id']} ({$item['operation']} {$item['part']}): events ".(implode(', ', $item['events']) ?: '—').' · completed in '.($item['completed_in'] ?? '—'));
            }

            foreach (['missing' => 'missing', 'extra' => 'not of the scene', 'out_of_order' => 'played in order', 'completed_twice' => 'completed more than once'] as $key => $label) {
                if ($scene[$key] !== []) {
                    $this->line("  {$label}: ".implode(', ', $scene[$key]));
                }
            }
        }

        $this->newLine();

        if ($problems === []) {
            $this->info('Every event and every work item of the scene plan is covered.');

            return self::SUCCESS;
        }

        foreach ($problems as $line) {
            $this->error($line);
        }

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $stored  the stage evaluated again by its pinned contract (ShotSourceService::inspect())
     * @param  array<string, mixed>  $metadata  the manifest, the check context and the source the stage pinned
     * @return int success only when the answer read is eligible as it is — it passes its check with no schema error and no requirement left and converts — and the proposed copy, when a file was asked for, was written; a refused answer fails whatever its proposed copy is, and what is read of a refused plan is named for diagnosis only
     */
    private function camera(ScriptEvaluation $evaluator, string $projectId, string $stageId, array $stored, array $metadata): int
    {
        $context = (array) $metadata['context'];
        $adapter = $this->shots->workflowFor($projectId)['adapter'];
        $answerPath = $this->option('answer');
        $candidatePath = $this->option('candidate');
        $evaluate = static fn (string $raw): array => $evaluator->of($raw, (array) $metadata['manifest'], $context, (array) $metadata['source'], $adapter);
        $summary = static function (array $evaluation): array {
            $check = (array) ($evaluation['check'] ?? []);
            $eligible = MotoCheckRules::usable($check) && ($check['derivable'] ?? null) === true && (array) ($check['schema'] ?? []) === [];

            return [
                'verdict' => $check['verdict'] ?? null,
                'eligible' => $eligible,
                'derivable' => $check['derivable'] ?? null,
                'schema' => array_values((array) ($check['schema'] ?? [])),
                'requirements' => array_values((array) ($check['requirements'] ?? [])),
                'errors' => array_map(static fn (array $error): array => array_intersect_key($error, array_flip(['code', 'step', 'subject', 'path', 'expected', 'actual'])), array_values(array_filter((array) ($check['errors'] ?? []), 'is_array'))),
                'canonical_hash' => $check['canonical']['hash'] ?? null,
                'derived_use' => is_array($evaluation['derived'] ?? null) ? ($eligible ? 'plan' : 'diagnosis_only') : null,
                'derived' => is_array($evaluation['derived'] ?? null) ? ['status' => $evaluation['derived']['status'] ?? null, 'blocking' => $evaluation['derived']['blocking'] ?? null, 'shots' => count((array) ($evaluation['derived']['shots'] ?? [])), 'execution_gaps' => $evaluation['derived']['execution_gaps'] ?? []] : null,
            ];
        };
        $answerPath = is_string($answerPath) && $answerPath !== '' ? $answerPath : null;
        $candidatePath = is_string($candidatePath) && $candidatePath !== '' ? $candidatePath : null;

        if ($answerPath !== null && ! is_file($answerPath)) {
            $this->error("Answer file {$answerPath} does not exist.");

            return self::FAILURE;
        }

        if ($candidatePath !== null && $answerPath !== null && file_exists($candidatePath) && realpath($candidatePath) === realpath($answerPath)) {
            $this->error("--candidate names the answer file itself ({$candidatePath}): the answer is never overwritten. Nothing was read or written.");

            return self::FAILURE;
        }

        if ($candidatePath !== null && file_exists($candidatePath)) {
            $this->error("--candidate {$candidatePath} already exists: an existing file is never overwritten. Name a new file. Nothing was read or written.");

            return self::FAILURE;
        }

        if ($candidatePath !== null && ! is_dir(dirname($candidatePath))) {
            $this->error('--candidate '.$candidatePath.': the folder '.dirname($candidatePath).' does not exist. Nothing was read or written.');

            return self::FAILURE;
        }

        if ($answerPath !== null) {
            $stored = $evaluate((string) file_get_contents($answerPath));
        }

        if (! is_array($stored['document'] ?? null)) {
            $this->error('The answer is not a JSON object: '.(string) ($stored['parse_error'] ?? ''));

            return self::FAILURE;
        }

        try {
            $diagnosis = MotoShots::candidateOf($stored['document'], $context);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $proposed = $diagnosis['candidate'] === null ? null : $evaluate((string) json_encode($diagnosis['candidate'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $answer = $summary($stored);
        $candidate = $proposed === null ? null : $summary($proposed);
        $basis = match (true) {
            $answer['eligible'] => 'answer',
            $candidate !== null && $candidate['eligible'] => 'candidate',
            $answer['derivable'] === true => 'answer',
            $candidate !== null && $candidate['derivable'] === true => 'candidate',
            default => null,
        };
        $read = $basis === 'answer' ? $answer : $candidate;
        $conclusion = match (true) {
            $answer['eligible'] => 'The answer passes every required check.',
            $candidate !== null && $candidate['eligible'] => 'The answer is refused ('.json_encode($answer['verdict']).') and stays refused. The proposed copy passes every required check, but it is a proposal for a person to read: nothing is stored, selected or approved.',
            $candidate !== null => 'The answer is refused ('.json_encode($answer['verdict']).'). The proposed copy is refused too ('.json_encode($candidate['verdict']).', '.count($candidate['errors']).' errors): no plan here can be used.',
            default => 'The answer is refused ('.json_encode($answer['verdict']).') and no copy can be proposed: no plan here can be used.',
        };
        $result = [
            'project' => $projectId,
            'stage' => $stageId,
            'answer' => $answerPath ?? 'stored',
            'contract' => $stored['contract'],
            'conclusion' => $conclusion,
            'check' => $answer,
            'missing_evidence' => $diagnosis['missing_evidence'],
            'changes' => $diagnosis['changes'],
            'unresolved' => $diagnosis['unresolved'],
            'candidate' => $candidate,
            'candidate_file' => null,
            'camera_of' => $basis,
            'camera_use' => $basis === null ? null : ($read['eligible'] ? 'plan' : 'diagnosis_only'),
            'camera' => $basis === null ? null : MotoShots::cameraReport($basis === 'answer' ? $stored['document'] : $diagnosis['candidate'], $context),
        ];
        $written = true;

        if ($candidatePath !== null && $diagnosis['candidate'] !== null) {
            $fault = self::createFile($candidatePath, (string) json_encode($diagnosis['candidate'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            $written = $fault === null;
            $result['candidate_file'] = ['path' => $candidatePath, 'written' => $written, 'fault' => $fault, 'verdict' => $candidate['verdict'], 'eligible' => $candidate['eligible']];
        }

        $passed = $answer['eligible'] && $written;

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        $line = static fn (array $check): string => 'check '.json_encode($check['verdict']).' · '.($check['eligible'] ? 'eligible' : 'NOT eligible').' · derivable '.json_encode($check['derivable']).' · '.count($check['schema']).' schema · '.count($check['errors']).' errors'.($check['canonical_hash'] === null ? '' : ' · '.$check['canonical_hash']);
        $this->line("Shot plan {$stageId} · answer {$result['answer']} · ".$line($result['check']));

        foreach ($result['check']['errors'] as $error) {
            $this->line('  '.($error['step'] ?? '?')." {$error['code']} {$error['subject']} {$error['path']}: ".($error['actual'] ?? ''));
        }

        foreach ($result['missing_evidence'] as $entry) {
            $this->line("  evidence not in the input: {$entry['shot']} {$entry['path']} {$entry['ref']}");
        }

        foreach ($result['changes'] as $change) {
            $this->line("  proposed {$change['kind']}: {$change['shot']} {$change['path']} ".json_encode($change['from'], JSON_UNESCAPED_UNICODE).' → '.json_encode($change['to'], JSON_UNESCAPED_UNICODE)." ({$change['basis']})");
        }

        foreach ($result['unresolved'] as $entry) {
            $this->line("  left as it is: {$entry['shot']} {$entry['path']} {$entry['actual']} — {$entry['reason']}");
        }

        if ($result['candidate'] !== null) {
            $derived = $result['candidate']['derived'];
            $this->line('Proposed copy · '.$line($result['candidate']).($derived === null ? '' : ' · derived'.($result['candidate']['eligible'] ? '' : ' (diagnosis only)')." {$derived['status']} · blocking ".json_encode($derived['blocking'])." · {$derived['shots']} shot · ".count((array) $derived['execution_gaps']).' execution gaps'));

            foreach ($result['candidate']['errors'] as $error) {
                $this->line('  still '.($error['step'] ?? '?')." {$error['code']} {$error['subject']} {$error['path']}: ".($error['actual'] ?? ''));
            }
        }

        if ($result['candidate_file'] !== null && $result['candidate_file']['written']) {
            $this->line("Proposed copy written to {$result['candidate_file']['path']} · ".($result['candidate_file']['eligible'] ? 'it passes every required check; it is not stored, selected or approved' : 'it is STILL REFUSED ('.json_encode($result['candidate_file']['verdict']).'): for diagnosis only'));
        }

        if ($result['candidate_file'] !== null && ! $result['candidate_file']['written']) {
            $this->error(match ($result['candidate_file']['fault']) {
                'exists' => "The proposed copy was NOT written: {$result['candidate_file']['path']} was created by someone else while this run was reading. An existing file is never overwritten; name a new file.",
                'incomplete' => "The proposed copy was NOT written whole to {$result['candidate_file']['path']}: the incomplete file this run created was removed.",
                default => "The proposed copy could not be written to {$result['candidate_file']['path']}.",
            });
        }

        if ($result['camera'] !== null) {
            $metrics = $result['camera']['metrics'];
            $this->newLine();
            $heading = "Camera of the {$result['camera_of']}".($result['camera_use'] === 'plan' ? '' : ' — DIAGNOSIS ONLY, this plan is refused')." · {$metrics['segment_count']} segments ({$metrics['moving_segment_count']} moving, {$metrics['static_segment_count']} static, {$metrics['optical_segment_count']} optical) · {$metrics['effect_count']} effects · ".count($metrics['multi_segment_shots']).' multi-segment shots · '.count($metrics['multi_move_shots']).' multi-move shots · '.count($metrics['effect_shots'])." effect shots · {$metrics['attention_transitions']} aim transitions · {$metrics['focus_changes']} focus changes";
            $result['camera_use'] === 'plan' ? $this->info($heading) : $this->warn($heading);
            $this->line("  moving {$metrics['quality']['moving_ms']} ms · static {$metrics['quality']['static_ms']} ms · optical only {$metrics['quality']['lens_focus_noise_only_ms']} ms · static on result {$metrics['quality']['static_on_result_ms']} ms (unique {$metrics['unique_static_on_result_ms']} ms) · total {$metrics['quality']['total_ms']} ms");
            $this->line('  techniques: '.implode(', ', array_map(static fn (string $technique, array $use): string => "{$technique} ×{$use['count']} {$use['ms']} ms", array_keys($metrics['technique_distribution']), $metrics['technique_distribution'])));

            foreach ($result['camera']['shots'] as $shot) {
                $this->line("  {$shot['id']} [{$shot['film_ms'][0]}–{$shot['film_ms'][1]} ms] ".implode(' > ', $shot['path']).($shot['effects'] === [] ? '' : ' + '.implode(' + ', $shot['effects'])).($shot['aim_transitions'] > 0 ? " · {$shot['aim_transitions']} aim transition" : '').($shot['hero'] ? ' · hero' : ''));
            }

            foreach ($result['camera']['warnings'] as $warning) {
                $this->warn("  {$warning['code']} {$warning['subject']}: {$warning['message']}");
            }

            foreach ($result['camera']['notes'] as $note) {
                $this->warn("  {$note['code']} ".implode(' ', $note['shots'])." [{$note['film_ms'][0]}–{$note['film_ms'][1]} ms] ".json_encode($note['measure']).": {$note['message']}");
            }
        }

        $this->newLine();
        $passed ? $this->info('Conclusion: '.$conclusion) : $this->error('Conclusion: '.$conclusion);

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Creates a file that must not exist yet and writes the whole content to it. The file is opened in the exclusive
     * create mode, so of several runs naming one path at the same moment exactly one creates it and every other is
     * refused: a file that exists — whoever made it, however late — is never opened, truncated or overwritten.
     *
     * @param  string  $path  the file to create
     * @param  string  $content  the bytes the file must hold
     * @return ?string null when the file was created and holds every byte; exists when a file is already there, not_created when the file could not be created for another reason, incomplete when fewer bytes than the content were written — the file this call created is then removed
     */
    public static function createFile(string $path, string $content): ?string
    {
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            clearstatcache(true, $path);

            return file_exists($path) ? 'exists' : 'not_created';
        }

        $bytes = fwrite($handle, $content);
        $flushed = fflush($handle);
        $closed = fclose($handle);

        if ($bytes === strlen($content) && $flushed && $closed) {
            return null;
        }

        @unlink($path);

        return 'incomplete';
    }
}
