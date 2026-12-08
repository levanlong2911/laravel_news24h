<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Video\Moto\MotoCheckRules;
use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Models\VideoReviewDecision;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Video\Llm\LlmClient;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoScenesFilmCheck;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final class SceneWriterService implements QueuedStageService
{
    /** @var list<string> the fields of a scene a hand revision may replace */
    private const REVISABLE = ['work', 'continuity_start', 'continuity_end', 'assumptions'];

    /** @var list<string> the fields of a scene of a film staging (moto-scenes-v4) a hand revision may replace, each in the compact form of the schema */
    private const FILM_REVISABLE = ['staging', 'actions', 'placements', 'states', 'connections', 'transition', 'assumptions'];

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly SceneSourceService $sources,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PhaseResolver $resolver,
        private readonly ScriptEvaluation $evaluation,
    ) {}

    /** @return array{0: ?VideoPlanningStage, 1: string} */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null): array
    {
        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->submit(
            'scenes',
            $projectId,
            PlanningStageName::SCENES,
            fn (): array => $this->prepare($projectId),
            $regenerate,
            $operationId,
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'chia scene',
            'scenes',
            $requester,
        ));
    }

    /**
     * @param  array{0: ?VideoPlanningStage, 1: string}  $result  what the run became; a failed approval leaves it as it is
     * @return array{0: ?VideoPlanningStage, 1: string}
     */
    private function approvedWhenPassed(string $projectId, array $result): array
    {
        if ($result[0] !== null) {
            try {
                $this->sources->approvePassed($projectId, (string) $result[0]->id);
            } catch (\Throwable $e) {
                Log::error('scenes: could not record the rule-pass approval', ['stage_id' => $result[0]->id, 'exception' => $e]);
            }
        }

        return $result;
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = VideoPlanningStage::query()->whereKey($stageId)->value('project_id');

        if (! is_string($projectId)) {
            return [null, 'Lượt chia scene không còn — bỏ qua.'];
        }

        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->execute(
            $stageId,
            $token,
            fn (): array => $this->prepare($projectId),
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'chia scene',
            'scenes',
        ));
    }

    /** @return array{0: bool, 1: string} reason pending when a run still waiting in the queue was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::SCENES, 'Chưa có lượt chia scene nào.');
    }

    /**
     * @param  ?string  $viewStageId  a run picked on the page
     * @return array<string, mixed>
     */
    public function panel(string $projectId, ?string $viewStageId = null): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $run = null;
        $runError = null;

        try {
            $run = $this->prepare($projectId);
        } catch (\Throwable $e) {
            $runError = $e->getMessage();
        }

        $stages = VideoPlanningStage::query()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::SCENES->value)
            ->whereNull('input_json->orphan_of_stage_id')->orderByDesc('planning_revision')->get();
        $latest = $stages->first();
        $served = $run === null ? null : $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::SCENES, $run['input']);
        $selection = $this->sources->selection($projectId);
        $current = $run['input']['source'] ?? null;
        $stale = static fn (VideoPlanningStage $stage): ?bool => $current === null ? null : ($stage->input_json['source'] ?? null) != $current;
        $succeeded = $stages->where('status', VideoPlanningStageStatus::SUCCEEDED->value);
        $shown = ($viewStageId === null ? null : $succeeded->firstWhere('id', $viewStageId))
            ?? ($selection === null ? null : $succeeded->firstWhere('id', $selection['stage_id']))
            ?? $succeeded->first();
        [$evaluation, $integrity] = $shown === null ? [[], null] : $this->sources->inspect($projectId, $shown);
        $check = $integrity === null && is_array($evaluation['check'] ?? null) ? $evaluation['check'] : null;
        $document = $integrity === null && is_array($evaluation['document'] ?? null) ? $evaluation['document'] : null;
        $plan = $integrity === null && is_array($evaluation['derived'] ?? null) ? $evaluation['derived'] : null;
        $sourceProblem = $shown === null ? null : $flow['adapter']->sourceProblem($projectId, $this->sources->source($shown));
        $approved = $shown !== null && $selection !== null && $selection['stage_id'] === (string) $shown->id;
        $approvedError = null;

        if ($selection !== null) {
            try {
                $this->sources->approvedHandoff($projectId);
            } catch (RuntimeException $e) {
                $approvedError = $e->getMessage();
            }
        }

        $settings = $run['settings'] ?? $flow['adapter']->settings();

        return [
            'run_error' => $runError,
            'can_run' => $run !== null && $served === null,
            'can_rewrite' => $run !== null && $served !== null,
            'prompt' => $run === null ? null : 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision
                .(isset($run['metadata']['context']['work_tracking_version']) ? ' · '.$flow['adapter']->format().' · luật work '.$run['metadata']['context']['work_tracking_version'] : ''),
            'model' => $settings['model'],
            'effort' => $settings['effort'],
            'max_tokens' => $settings['max_tokens'],
            'timeout_minutes' => intdiv((int) $settings['timeout_seconds'], 60),
            'operation_id' => (string) Str::uuid(),
            'running' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() === true,
            'pending' => $latest !== null && $latest->status === VideoPlanningStageStatus::PENDING->value && $latest->claim_token !== null,
            'task' => PlanningStageStore::taskOf($latest),
            'stuck' => $latest !== null && $latest->status === VideoPlanningStageStatus::RUNNING->value && $latest->lease_expires_at?->isFuture() !== true,
            'error' => $latest !== null && $latest->status === VideoPlanningStageStatus::FAILED->value ? $latest->error_message : null,
            'stream' => PlanningStageStore::streamOf($latest),
            'history' => $stages->map(static fn (VideoPlanningStage $stage): array => [
                'id' => (string) $stage->id,
                'revision' => (int) $stage->planning_revision,
                'status' => $stage->status,
                // The run on screen was checked again just now; the others show what was stored when they ran.
                'verdict' => $check !== null && (string) $stage->id === (string) $shown?->id ? $check['verdict'] : ($stage->output_json['check']['verdict'] ?? null),
                'check_version' => $check !== null && (string) $stage->id === (string) $shown?->id ? $check['version'] : null,
                'model_status' => $stage->output_json['check']['status'] ?? null,
                'approved' => $selection !== null && $selection['stage_id'] === (string) $stage->id,
                'stale' => $stage->status === VideoPlanningStageStatus::SUCCEEDED->value ? $stale($stage) : null,
                'revision_of' => PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision']['of']['revision'] ?? null,
            ])->values()->all(),
            'selection' => $selection,
            'approved_error' => $approvedError,
            'shot_plan_problem' => $this->sources->shotPlanProblem($projectId),
            'shown' => $shown === null ? null : [
                'id' => (string) $shown->id,
                'revision' => (int) $shown->planning_revision,
                'revised' => self::revisionOf($shown),
                'integrity_error' => $integrity,
                'derived_problem' => $integrity === null ? ($evaluation['derived_problem'] ?? null) : null,
                'content_hash' => $integrity === null ? ($evaluation['content_hash'] ?? null) : null,
                'check' => $check,
                'stored_check' => array_intersect_key((array) ($shown->output_json['check'] ?? []), array_flip(['verdict', 'version', 'technical_schema'])),
                'flags' => array_values(array_filter(is_array($document['flags'] ?? null) ? $document['flags'] : [], 'is_string')),
                'plan' => $plan,
                'source_problem' => $sourceProblem,
                'approved' => $approved,
                'tokens' => ['in' => (int) $shown->tokens_in, 'out' => (int) $shown->tokens_out],
                'cost_usd' => $shown->cost_usd === null ? null : (float) $shown->cost_usd,
            ],
        ];
    }

    /**
     * @param  array{reason?: mixed, scenes?: mixed, resources?: mixed}  $patch  why the scene plan is revised and, per scene id, the work, continuity_start, continuity_end or assumptions that replace its own; for a film staging (moto-scenes-v4) the staging, actions, placements, states, connections, transition or assumptions of a scene and the resources of the answer, each in the compact form of the schema, checked again by the schema and the check of the run's contract on the sources the run pinned
     * @param  ?string  $expected  the patch hash of the preview the reviewer approved; required to write
     * @return array{passed: bool, reason: string, source: ?array<string, mixed>, prompt: ?string, changes: list<array{path: string, before: string, after: string}>, check: ?array<string, mixed>, content_hash: ?string, patch_hash: ?string, revision_stage_id: ?string, revision: ?int, approved: bool, approval: ?string, selection_stage_id: ?string} the revised scene plan checked against the current contract and sources like a run of the model — a film staging (moto-scenes-v4) against the manifest, check context, operation catalog and sources its run pinned, stored with them unchanged, while the current sources only decide whether that run still stands — previewed or, with $write and the approved patch hash, stored under the project lock as a new run that names the run it revises. A stored run that passes takes the selection by rule pass, like any run; approved says whether the selection points at it and approval why not. The run it revises stays as it was. A sources or selection change since the preview changes the hash and stops the write; applying the same revision again stores nothing and only finishes an approval that never happened
     */
    public function revise(string $projectId, string $stageId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        if (! $write) {
            return $this->revision($projectId, $stageId, $patch, false, null, null);
        }

        return DB::transaction(function () use ($projectId, $stageId, $patch, $expected, $actor): array {
            VideoProject::query()->whereKey($projectId)->lockForUpdate()->first();

            return $this->revision($projectId, $stageId, $patch, true, $expected, $actor);
        });
    }

    /**
     * @return array{selected: bool, reason: string, check: ?array<string, mixed>, selection_stage_id: ?string} a stored scene run checked again as the page does and, with $write, chosen by rule pass exactly as a run that just finished is: only one that passes with status ok and whose sources still stand; no model is called and the run is not changed
     */
    public function selectPassed(string $projectId, string $stageId, bool $write): array
    {
        $stage = $this->sources->sceneStage($projectId, $stageId);

        if ($stage === null) {
            return ['selected' => false, 'reason' => 'Bản chia scene này không thuộc dự án hoặc chưa chạy thành công.', 'check' => null, 'selection_stage_id' => $this->sources->selection($projectId)['stage_id'] ?? null];
        }

        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage);
        $check = $problem === null ? $evaluation['check'] : null;
        $problem ??= $this->sources->staleSource($projectId, $stage);
        $ready = $problem === null && MotoCheckRules::usable((array) $check) && ($check['status'] ?? null) === 'ok';
        $reason = $problem ?? ($ready ? 'preview' : 'Bản chia scene này chưa đạt kiểm hoặc còn xung đột chặn — không chọn được.');

        if ($write && $ready) {
            $reason = $this->sources->approvePassed($projectId, $stageId)[1];
        }

        $selected = $this->sources->selection($projectId)['stage_id'] ?? null;

        return ['selected' => $ready && $selected === $stageId, 'reason' => $reason, 'check' => $check, 'selection_stage_id' => $selected];
    }

    /**
     * @param  array{reason?: mixed, scenes?: mixed, resources?: mixed, remove_conflicts?: mixed, remove_flags?: mixed}  $patch  scenes by id with the fields to replace, and for a film staging the resources; remove_conflicts and remove_flags name, by index, entries of data.conflicts and flags to drop. When a conflict is dropped the status is set from what remains: partial while a blocking conflict of the answer (a film staging: a conflict row whose blocking cell is "true") or of the approved backgrounds stands, ok otherwise; a patch never names a status
     * @return array<string, mixed> what revise() reports
     */
    private function revision(string $projectId, string $stageId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        $report = ['passed' => false, 'reason' => '', 'source' => null, 'prompt' => null, 'changes' => [], 'check' => null, 'content_hash' => null, 'patch_hash' => null, 'revision_stage_id' => null, 'revision' => null, 'approved' => false, 'approval' => null, 'selection_stage_id' => null];
        $stage = $this->sources->sceneStage($projectId, $stageId);

        if ($stage === null) {
            return ['reason' => 'Bản chia scene này không thuộc dự án hoặc chưa chạy thành công.'] + $report;
        }

        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage);

        if ($problem !== null) {
            return ['reason' => $problem] + $report;
        }

        if (($stale = $this->sources->staleSource($projectId, $stage)) !== null) {
            return ['reason' => $stale.' Bản sửa tay giữ nguồn của lượt gốc, không chuyển kế hoạch sang nguồn khác — chia lại scene theo nguồn hiện hành.'] + $report;
        }

        $document = (array) $evaluation['document'];
        $film = ($document['format'] ?? null) === MotoContract::SCENES_FORMAT_V4;
        $revisable = $film ? self::FILM_REVISABLE : self::REVISABLE;
        $ids = array_column((array) $document['data']['scenes'], 'id');
        $removals = [];

        foreach (['remove_conflicts' => array_values((array) ($document['data']['conflicts'] ?? [])), 'remove_flags' => array_values((array) ($document['flags'] ?? []))] as $key => $entries) {
            $indexes = $patch[$key] ?? [];

            if (! is_array($indexes) || ! array_is_list($indexes) || count($indexes) !== count(array_unique($indexes, SORT_REGULAR)) || array_filter($indexes, static fn (mixed $index): bool => ! is_int($index) || ! array_key_exists($index, $entries)) !== []) {
                return ['reason' => "Bản sửa {$key}: cần danh sách chỉ số (từ 0, không lặp) của các mục đang có trong bản chia scene."] + $report;
            }

            $removals[$key] = ['indexes' => $indexes, 'entries' => $entries];
        }

        $removing = $removals['remove_conflicts']['indexes'] !== [] || $removals['remove_flags']['indexes'] !== [];
        $resources = array_key_exists('resources', $patch);

        if ($resources && (! $film || ! is_array($patch['resources']) || ! array_is_list($patch['resources']))) {
            return ['reason' => 'Bản sửa resources: chỉ bản chia scene '.MotoContract::SCENES_FORMAT_V4.' có resources, và cần danh sách hàng đủ cột như schema.'] + $report;
        }

        $scenes = $patch['scenes'] ?? ($removing || $resources ? [] : null);

        if (! is_string($patch['reason'] ?? null) || trim($patch['reason']) === '' || ! is_array($scenes) || ($scenes === [] && ! $removing && ! $resources) || ($scenes !== [] && array_is_list($scenes))) {
            return ['reason' => 'Bản sửa cần reason và scenes theo mã scene'.($film ? ', resources' : '').', hoặc remove_conflicts / remove_flags theo chỉ số.'] + $report;
        }

        foreach ($scenes as $id => $fields) {
            if (! in_array($id, $ids, true) || ! is_array($fields) || $fields === [] || array_diff(array_keys($fields), $revisable) !== []) {
                return ['reason' => "Bản sửa {$id}: chỉ sửa ".implode(', ', $revisable).' của một scene có trong bản chia scene.'] + $report;
            }
        }

        $selection = $this->sources->selection($projectId);
        $report['source'] = [
            'stage_id' => (string) $stage->id,
            'revision' => (int) $stage->planning_revision,
            'content_hash' => (string) $evaluation['content_hash'],
            'approved' => $selection !== null && $selection['stage_id'] === (string) $stage->id,
        ];

        if ($film) {
            $run = $this->pinnedRun($projectId, $stage);
            $report['prompt'] = 'Prompt '.$run['prompt_version'].' (hợp đồng ghim của lượt gốc)';
        } else {
            try {
                $run = $this->prepare($projectId);
            } catch (\Throwable $e) {
                return ['reason' => 'Chưa dựng được hợp đồng và nguồn hiện hành: '.$e->getMessage()] + $report;
            }

            $report['prompt'] = 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision;
        }

        $revised = $document;

        if (! $film) {
            $revised['prompt_version'] = $run['prompt_version'];
        }

        if ($resources && $revised['data']['resources'] !== $patch['resources']) {
            $report['changes'][] = [
                'path' => 'resources',
                'before' => (string) json_encode($revised['data']['resources'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'after' => (string) json_encode($patch['resources'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
            $revised['data']['resources'] = $patch['resources'];
        }

        foreach ($revised['data']['scenes'] as &$scene) {
            $before = $scene;

            if ($film) {
                $scene = array_replace($scene, (array) ($scenes[$scene['id']] ?? []));
            } else {
                $assumptions = $scene['assumptions'];
                unset($scene['assumptions']);
                $scene = array_replace($scene, (array) ($scenes[$scene['id']] ?? [])) + ['work' => [], 'assumptions' => $assumptions];
            }

            foreach ($revisable as $key) {
                if (! array_key_exists($key, $before) || $before[$key] !== $scene[$key]) {
                    $report['changes'][] = [
                        'path' => "{$scene['id']}.{$key}",
                        'before' => array_key_exists($key, $before) ? (string) json_encode($before[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '(không có)',
                        'after' => (string) json_encode($scene[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                }
            }
        }

        unset($scene);

        foreach (['remove_conflicts' => 'conflicts', 'remove_flags' => 'flags'] as $key => $name) {
            foreach ($removals[$key]['indexes'] as $index) {
                $report['changes'][] = ['path' => "{$name}[{$index}]", 'before' => (string) json_encode($removals[$key]['entries'][$index], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'after' => '(gỡ)'];
            }
        }

        if ($removing) {
            $revised['data']['conflicts'] = array_values(array_diff_key($removals['remove_conflicts']['entries'], array_flip($removals['remove_conflicts']['indexes'])));
            $revised['flags'] = array_values(array_diff_key($removals['remove_flags']['entries'], array_flip($removals['remove_flags']['indexes'])));
        }

        if ($removals['remove_conflicts']['indexes'] !== []) {
            $blockingCell = (int) array_search('blocking', MotoScenesFilmCheck::COLUMNS['conflicts'], true);
            $blocking = array_filter($revised['data']['conflicts'], static fn (mixed $conflict): bool => is_array($conflict) && ($film ? ($conflict[$blockingCell] ?? null) === 'true' : ($conflict['blocking'] ?? false) === true)) !== []
                || (array) ($run['metadata']['context']['source_blocking'] ?? []) !== [];
            $revised['status'] = $blocking ? 'partial' : 'ok';

            if (($document['status'] ?? null) !== $revised['status']) {
                $report['changes'][] = ['path' => 'status', 'before' => (string) json_encode($document['status'] ?? null), 'after' => (string) json_encode($revised['status'])];
            }
        }

        $raw = (string) json_encode($revised, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $result = $this->evaluation->of($raw, $run['metadata']['manifest'], $run['metadata']['context'], $run['metadata']['source'], $run['adapter']);
        $report['check'] = $result['check'];
        $report['content_hash'] = $result['content_hash'];
        $revisionHash = CanonicalJson::hash(['of' => array_diff_key($report['source'], ['approved' => true]), 'patch' => $patch, 'contract' => $result['contract'], 'content_hash' => $result['content_hash']]);
        $report['patch_hash'] = CanonicalJson::hash(['revision' => $revisionHash, 'selection' => ['stage_id' => $selection['stage_id'] ?? null, 'version' => $selection['version'] ?? 0]]);
        $report['passed'] = $result['content_hash'] !== null && MotoCheckRules::usable((array) $result['check']) && ($result['check']['status'] ?? null) === 'ok';

        if (! $report['passed']) {
            return ['reason' => 'Bản sửa chưa qua kiểm của hợp đồng hiện hành.'] + $report;
        }

        $input = $run['input'] + ['revision_of' => (string) $stage->id, 'revision_hash' => $revisionHash];
        $stored = $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::SCENES, $input);
        $report = ['revision_stage_id' => $stored === null ? null : (string) $stored->id, 'revision' => $stored === null ? null : (int) $stored->planning_revision] + $report;

        if (! $write) {
            return ['reason' => 'preview'] + $report;
        }

        $matches = $expected !== null && hash_equals($report['patch_hash'], $expected);

        if ($stored !== null) {
            return ['reason' => 'already_applied'] + $this->repeatedApproval($projectId, (string) $stored->id, $matches) + $report;
        }

        if (! $matches) {
            return ['reason' => 'Mã xem trước không khớp bản sửa này — nguồn hoặc lựa chọn scene có thể đã đổi; xem trước lại rồi duyệt đúng mã.'] + $report;
        }

        $metadata = $run['metadata'] + ['revision' => [
            'of' => $report['source'],
            'reason' => trim($patch['reason']),
            'patch' => $patch,
            'patch_hash' => $report['patch_hash'],
            'revision_hash' => $revisionHash,
            'changes' => $report['changes'],
            'actor' => $actor,
            'revised_at' => now()->toIso8601String(),
        ]];
        [$claimed, $token, $claimReason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::SCENES, $input, false, $metadata);

        if ($token === null) {
            return ['reason' => $claimReason === 'claimed_by_other' ? 'Đang có một lượt chia scene chạy cho dự án này — đợi xong rồi thử lại.' : $claimReason] + $report;
        }

        try {
            $recorded = $this->stageStore->finishSucceeded((string) $claimed->id, $token, $raw, $this->output($run, $result), ['instruction_version' => $run['prompt_version'], 'tokens_in' => 0, 'tokens_out' => 0, 'cost_usd' => 0]);
        } catch (\Throwable $e) {
            $this->stageStore->releaseClaim((string) $claimed->id, 'Bản sửa scene không lưu được', (string) $token);

            throw $e;
        }

        $named = ['revision_stage_id' => (string) $claimed->id, 'revision' => (int) $claimed->planning_revision];

        return $recorded
            ? ['reason' => 'applied'] + $named + $this->revisionApproval($projectId, (string) $claimed->id) + $report
            : ['reason' => 'Lượt lưu bị giành mất — tải lại rồi thử lại.'] + $named + $report;
    }

    /**
     * @param  bool  $matches  whether the caller holds the hash of a preview of the selection as it is now
     * @return array{approved: bool, approval: ?string, selection_stage_id: ?string} a revision stored earlier: one approved once keeps the selection as it stands, and one never approved is approved now only for a preview of the current selection
     */
    private function repeatedApproval(string $projectId, string $stageId, bool $matches): array
    {
        $decided = VideoReviewDecision::query()->where('project_id', $projectId)->where('entity_type', SceneSourceService::ENTITY_TYPE)->where('entity_id', $stageId)->where('decision', 'approved')->exists();

        if (! $decided && $matches) {
            return $this->revisionApproval($projectId, $stageId);
        }

        $selected = $this->sources->selection($projectId)['stage_id'] ?? null;

        return [
            'approved' => $selected === $stageId,
            'approval' => match (true) {
                $selected === $stageId => null,
                $decided => 'Bản này đã duyệt trước đó nhưng lựa chọn scene đã chuyển sang bản khác — giữ nguyên lựa chọn đó.',
                default => 'Bản này đã lưu nhưng chưa duyệt, và lựa chọn scene đã đổi — xem trước lại rồi áp dụng đúng mã để hoàn tất duyệt.',
            },
            'selection_stage_id' => $selected,
        ];
    }

    /** @return array{approved: bool, approval: ?string, selection_stage_id: ?string} the rule-pass approval of a stored revision, apart from storing it: a revision that cannot be approved stays stored, with why */
    private function revisionApproval(string $projectId, string $stageId): array
    {
        try {
            $reason = $this->sources->approvePassed($projectId, $stageId)[1];
        } catch (\Throwable $e) {
            Log::error('scenes: could not approve the revision', ['stage_id' => $stageId, 'exception' => $e]);
            $reason = 'Không ghi được quyết định duyệt: '.$e->getMessage();
        }

        $selected = $this->sources->selection($projectId)['stage_id'] ?? null;

        return ['approved' => $selected === $stageId, 'approval' => $selected === $stageId ? null : $reason, 'selection_stage_id' => $selected];
    }

    /** @return ?array{revision: int, reason: string, changes: list<array{path: string, before: string, after: string}>} the run a hand revision revises, why and what it changed; null for a run of the model */
    private static function revisionOf(VideoPlanningStage $stage): ?array
    {
        $revision = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision'] ?? null;

        return is_array($revision) ? ['revision' => (int) $revision['of']['revision'], 'reason' => (string) $revision['reason'], 'changes' => array_values((array) $revision['changes'])] : null;
    }

    /**
     * @return array{adapter: \App\Video\Scenes\SceneWorkflow, prompt_version: string, input: array<string, mixed>, metadata: array<string, mixed>} the contract, sources and check context a scene run pinned, read from its own record: a hand revision of a film staging is checked and stored on them, never on the contract or catalog the release names now; the current sources only decide, before this, whether the run still stands
     */
    private function pinnedRun(string $projectId, VideoPlanningStage $stage): array
    {
        $stored = is_array($stage->input_json) ? $stage->input_json : [];
        $metadata = PlanningStageStore::metadataOf($stored);

        return [
            'adapter' => $this->sources->workflowFor($projectId)['adapter'],
            'prompt_version' => (string) ($metadata['context']['prompt_version'] ?? ''),
            'input' => array_diff_key($stored, [PlanningStageStore::METADATA_KEY => true, 'revision_of' => true, 'revision_hash' => true]),
            'metadata' => array_intersect_key($metadata, array_flip(['manifest', 'source', 'context', 'payload_bytes'])),
        ];
    }

    /** @return array<string, mixed> */
    private function prepare(string $projectId): array
    {
        $flow = $this->sources->workflowFor($projectId);
        $adapter = $flow['adapter'];
        $bundle = $this->resolver->forProject($projectId, $flow['action']);

        if (! $bundle->ready()) {
            throw new RuntimeException("Hợp đồng {$flow['action']} chưa sẵn sàng: ".implode('; ', $bundle->mismatches()).' — chạy video:phase-release cho chủ đề này trước.');
        }

        $manifest = $bundle->manifest();
        $phase = AiPhase::query()->findOrFail($manifest['phase']['id']);

        if (! str_contains((string) $phase->prompt_content, $adapter->format())) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$adapter->format()} — cần publish revision tương thích trước khi chia scene.");
        }

        if (! str_contains((string) $phase->prompt_content, "Input format: `{$adapter->inputsVersion()}`")) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} không mô tả đầu vào {$adapter->inputsVersion()} mà code đang dựng — cần phát hành revision prompt tương thích trước khi chia scene, không gọi model.");
        }

        $settings = $adapter->settings();

        if (! ClaudeWriterService::supports($settings['model'])) {
            throw new RuntimeException('Model chia scene '.$settings['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $project = VideoProject::query()->with('article.category')->findOrFail($projectId);
        $inputs = $adapter->inputs($project, (string) $phase->prompt_content);
        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $apiOutput = MotoContract::is($flow['workflow']) ? MotoPipelineRelease::structuredOutput($project, $flow['action'], $bundle, (string) $settings['model']) : null;
        $outputSchema = $apiOutput === null ? null : self::singleSchema($apiOutput, $bundle->outputSchemas(), $phase);
        $payload = (string) json_encode(($apiOutput === null ? ['project_id' => $projectId, 'prompt_version' => $promptVersion] : []) + $inputs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['context'];

        return [
            'adapter' => $adapter,
            'phase' => $phase,
            'system' => $adapter->systemText(array_column($bundle->parts(), 'content'), $apiOutput === null ? $bundle->outputSchemas() : []),
            'payload' => $payload,
            'prompt_version' => $promptVersion,
            'settings' => $settings,
            'output_schema' => $outputSchema,
            'input' => ($apiOutput === null ? [] : StageQueue::apiOutputInput($apiOutput, (string) $outputSchema)) + [
                'execution' => $settings['execution'],
                'workflow' => $flow['workflow'],
                'category_id' => $flow['category_id'],
                'bundle_hash' => $bundle->bundleHash(),
                'phase_id' => (string) $phase->id,
                'phase_revision' => (int) $phase->revision,
                'prompt_sha256' => (string) $phase->content_sha256,
                'source' => $inputs['source'],
                'payload_sha256' => hash('sha256', $payload),
                'model' => $settings['model'],
                'effort' => $settings['effort'],
                'max_tokens' => $settings['max_tokens'],
                'check_version' => $adapter->checkVersion(),
                'planner_version' => $adapter->plannerVersion(),
                'inputs_version' => $adapter->inputsVersion(),
            ],
            'metadata' => [
                'manifest' => $manifest,
                'source' => $inputs['source'],
                'context' => $context,
                'payload' => $payload,
            ] + ($apiOutput === null ? [] : ['payload_bytes' => strlen($payload)]),
        ];
    }

    /**
     * @param  array{id: string, label: string, json_schema_id: string, sha256: string, content: string}  $apiOutput  the schema the phase links as api_output_template
     * @param  list<array{label: string, json_schema_id: string, sha256: string, content: string}>  $outputSchemas  the schemas the phase checks its answer against
     * @return string the schema a run answered through the API sends in output_config.format: the one schema PHP checks the answer against, as it is pinned, never changed at run time
     *
     * @throws RuntimeException when the phase checks against more than one schema, or the schema it sends is not the schema it checks by label, hash and content: no model is called
     */
    private static function singleSchema(array $apiOutput, array $outputSchemas, AiPhase $phase): string
    {
        $checked = $outputSchemas[0] ?? null;

        if (count($outputSchemas) !== 1 || $checked['label'] !== $apiOutput['label'] || ! hash_equals((string) $checked['sha256'], (string) $apiOutput['sha256']) || $checked['content'] !== $apiOutput['content']) {
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).") của {$phase->phase_code} revision {$phase->revision} — dàn dựng scene trả qua API dùng một schema duy nhất cho API và PHP, không gọi model.");
        }

        return $apiOutput['content'];
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    private function output(array $run, array $evaluation): array
    {
        return [
            'execution' => $run['input']['execution'],
            'format' => is_string($run['metadata']['context']['format'] ?? null) ? $run['metadata']['context']['format'] : $run['adapter']->format(),
            'contract' => $evaluation['contract'],
            'prompt' => array_intersect_key($run['input'], array_flip(['category_id', 'workflow', 'phase_id', 'phase_revision', 'prompt_sha256'])),
            'source' => $run['metadata']['source'],
            'json_parse_error' => $evaluation['parse_error'],
            'document' => $evaluation['document'],
            'derived' => $evaluation['derived'],
            'check' => $evaluation['check'],
            'content_hash' => $evaluation['content_hash'],
        ] + ($run['adapter'] instanceof \App\Video\Moto\MotoScenes && is_array($evaluation['derived'] ?? null) ? [SceneSourceService::DERIVED_HASH_KEY => SceneSourceService::derivedHash($evaluation['derived'])] : []);
    }
}
