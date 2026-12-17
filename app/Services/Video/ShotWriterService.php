<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Video\Moto\MotoCheckRules;
use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\Admin;
use App\Models\AiPhase;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Services\Admin\ClaudeWriterService;
use App\Video\Llm\AnthropicSchemaCompatibility;
use App\Video\Llm\LlmClient;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Moto\MotoShotFilmPresenter;
use App\Video\Moto\MotoShotsCameraCodec;
use App\Video\Moto\MotoShotsCompactCodec;
use App\Video\Moto3D\Moto3DFilmSet;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Spec\PhaseResolver;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final class ShotWriterService implements QueuedStageService
{
    /** @var list<string> the number cells of the opening camera of a shot of moto-shots-v8 (MotoShotsCameraCodec::CELLS) a camera revision may change */
    public const CAMERA_REVISABLE = ['lens_mm', 'distance_m', 'azimuth_deg', 'vertical_value', 'aperture_f'];

    /** @var list<string> the text cells of the composition row of a shot of moto-shots-v8 (MotoShotsCompactCodec::COLUMNS) a camera revision may change with its camera: the two the view of the vehicle is read from (subject_views.fields of the film-set rules) */
    public const COMPOSITION_REVISABLE = ['spatial_relationship', 'depth_and_framing'];

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly ShotSourceService $sources,
        private readonly LlmClient $llm,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly PhaseResolver $resolver,
        private readonly ScriptEvaluation $evaluation,
    ) {}

    /** @return array{0: ?VideoPlanningStage, 1: string} */
    public function run(string $projectId, bool $regenerate, string $operationId, ?array $requester = null): array
    {
        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->submit(
            'shots',
            $projectId,
            PlanningStageName::SHOTS,
            fn (): array => $this->prepare($projectId),
            $regenerate,
            $operationId,
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'lập kế hoạch shot',
            'shots',
            $requester,
        ));
    }

    /**
     * @param  array{0: ?VideoPlanningStage, 1: string}  $result  what the run became; a run still waiting, one that failed its check and a failed approval leave it as it is
     * @return array{0: ?VideoPlanningStage, 1: string} the run, approved by rule only when the project has no shot plan in use: a project whose approved shot plan can still be read keeps it, and the new run waits as a candidate until a person approves it, so the prompts, images and clips of the plan in use are not left behind by a run alone
     */
    private function approvedWhenPassed(string $projectId, array $result): array
    {
        if ($result[0] !== null && ! $this->keepsPlanInUse($projectId, (string) $result[0]->id)) {
            try {
                $this->sources->approvePassed($projectId, (string) $result[0]->id);
            } catch (\Throwable $e) {
                Log::error('shots: could not record the rule-pass approval', ['stage_id' => $result[0]->id, 'exception' => $e]);
            }
        }

        return $result;
    }

    /** @return bool whether the project keeps the shot plan it selected (ShotSourceService::planInUse()): another run than this one that is still valid, read by the contract it pinned, or one this code has no reader for; the approval by rule pass asks the same again inside the transaction that holds the project lock */
    private function keepsPlanInUse(string $projectId, string $stageId): bool
    {
        try {
            return $this->sources->planInUse($projectId, $stageId) !== null;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return array{0: ?VideoPlanningStage, 1: string} what the queued run became when a worker took it */
    public function execute(string $stageId, string $token): array
    {
        $projectId = VideoPlanningStage::query()->whereKey($stageId)->value('project_id');

        if (! is_string($projectId)) {
            return [null, 'Lượt lập kế hoạch shot không còn — bỏ qua.'];
        }

        return $this->approvedWhenPassed($projectId, (new SpecStageRunner($this->stageStore, $this->stages, $this->evaluation))->execute(
            $stageId,
            $token,
            fn (): array => $this->prepare($projectId),
            $this->llm,
            fn (array $run, array $evaluation): array => $this->output($run, $evaluation),
            'lập kế hoạch shot',
            'shots',
        ));
    }

    /** @return array{0: bool, 1: string} reason pending when a run still waiting in the queue was cancelled */
    public function reset(string $projectId): array
    {
        return $this->stageStore->resetLatest($projectId, PlanningStageName::SHOTS, 'Chưa có lượt lập kế hoạch shot nào.');
    }

    /** @return ?array{revision: int, reason: string, changes: list<array<string, string>>} the run a hand revision revises, why and what it changed; null for a run of the model */
    private static function revisionOf(VideoPlanningStage $stage): ?array
    {
        $revision = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision'] ?? null;

        return is_array($revision) ? ['revision' => (int) $revision['of']['revision'], 'reason' => (string) $revision['reason'], 'changes' => array_values((array) $revision['changes'])] : null;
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

        $stages = VideoPlanningStage::query()->withoutSnapshot()->where('project_id', $projectId)->where('stage', PlanningStageName::SHOTS->value)
            ->whereNull('input_json->orphan_of_stage_id')->orderByDesc('planning_revision')->get();
        $latest = $stages->first();
        $served = $run === null ? null : $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::SHOTS, $run['input']);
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
        $derivedProblem = $integrity === null ? ($evaluation['derived_problem'] ?? null) : null;
        $resources = $plan === null ? [] : $flow['adapter']->resources($projectId, $plan + ['resource_stage_id' => (string) $shown?->id]);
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
            'prompt' => $run === null ? null : 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision,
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
                'cost_usd' => $stage->cost_usd === null ? null : (float) $stage->cost_usd,
            ])->values()->all(),
            'selection' => $selection,
            'selection_version' => (int) ($selection['version'] ?? 0),
            'approved_error' => $approvedError,
            'cost_note' => 'Chưa ước tính được chi phí render: registry chưa có giá cho model clip và keyframe Moto chưa chọn model ảnh.',
            'shown' => $shown === null ? null : [
                'id' => (string) $shown->id,
                'revision' => (int) $shown->planning_revision,
                'revised' => self::revisionOf($shown),
                'integrity_error' => $integrity,
                'content_hash' => $integrity === null ? ($evaluation['content_hash'] ?? null) : null,
                'check' => $check,
                'stored_check' => array_intersect_key((array) ($shown->output_json['check'] ?? []), array_flip(['verdict', 'version', 'technical_schema'])),
                'flags' => array_values(array_filter(is_array($document['flags'] ?? null) ? $document['flags'] : [], 'is_string')),
                'plan' => $plan !== null && \App\Video\Moto\MotoShotFilmSource::isPlan($plan) ? MotoShotFilmPresenter::panel($plan) : $plan,
                'resources' => $resources,
                'readiness' => array_count_values(array_column($resources, 'readiness')),
                'source_problem' => $sourceProblem,
                'derived_problem' => $derivedProblem,
                'approved' => $approved,
                'approvable' => ! $approved && $check !== null && MotoCheckRules::usable($check) && ! ShotSourceService::heldByStatus($check, $shown) && $sourceProblem === null && $derivedProblem === null,
                'tokens' => ['in' => (int) $shown->tokens_in, 'out' => (int) $shown->tokens_out],
                'cost_usd' => $shown->cost_usd === null ? null : (float) $shown->cost_usd,
            ],
        ];
    }

    /**
     * @param  array{reason?: mixed, camera?: mixed, composition?: mixed}  $patch  why the camera is revised and the changes approved for it, at least one: camera, a list of {shot, field, from, to}, field a number cell of CAMERA_REVISABLE of the opening camera of a shot; composition, a list of {shot, field, from, to}, field a text cell of COMPOSITION_REVISABLE of the composition of a shot (the words the view of the vehicle is read from, revised with the camera that films it); from the cell the approved plan holds and to the cell approved
     * @param  ?string  $expected  the patch hash of the preview that was approved; required to write
     * @param  ?string  $actor  the id of the admin who approved the change; required to write, recorded with the revision and as the reviewer of its approval
     * @return array{passed: bool, reason: string, source: ?array<string, mixed>, prompt: ?string, changes: list<array{path: string, before: string, after: string}>, views: list<array{shot: string, before: ?string, after: ?string, phrases: list<string>}>, derived_changes: list<array{path: string, before: string, after: string}>, check: ?array<string, mixed>, content_hash: ?string, derived_hash: ?string, patch_hash: ?string, revision_stage_id: ?string, revision: ?int, approved: bool, approval: ?string, selection_stage_id: ?string} a camera revision of the approved shot plan: the answer the approved run stored with only the approved cells changed, the view of the vehicle the texts of each shot it changes name before and after (Moto3DFilmSet::namedView()), read again by the schema, codec and checks of the contract, sources and check context that run pinned (a new content hash and derived plan), previewed with every change of the answer and of the derived plan or, with $write, the approved patch hash and an admin, stored under the project lock as a new run that names the run it revises, and approved by ShotSourceService::approve() on its content hash and the selection version of the preview. No model is called; the approved run stays as it was
     */
    public function reviseCamera(string $projectId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        if (! $write) {
            return $this->cameraRevision($projectId, $patch, false, null, null);
        }

        return DB::transaction(function () use ($projectId, $patch, $expected, $actor): array {
            VideoProject::query()->whereKey($projectId)->lockForUpdate()->first();

            return $this->cameraRevision($projectId, $patch, true, $expected, $actor);
        });
    }

    /**
     * @param  array{reason?: mixed, camera?: mixed, composition?: mixed}  $patch
     * @return array<string, mixed> what reviseCamera() reports
     */
    private function cameraRevision(string $projectId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        $report = ['passed' => false, 'reason' => '', 'source' => null, 'prompt' => null, 'changes' => [], 'views' => [], 'derived_changes' => [], 'check' => null, 'content_hash' => null, 'derived_hash' => null, 'patch_hash' => null, 'revision_stage_id' => null, 'revision' => null, 'approved' => false, 'approval' => null, 'selection_stage_id' => null];
        $selection = $this->sources->selection($projectId);
        $stage = $selection === null ? null : $this->sources->shotStage($projectId, (string) $selection['stage_id']);

        if ($stage === null) {
            return ['reason' => 'Dự án chưa có kế hoạch shot đã duyệt — bản sửa camera chỉ lập từ bản đang dùng.'] + $report;
        }

        $applied = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['revision'] ?? null;

        if (is_array($applied) && CanonicalJson::hash($applied['patch'] ?? null) === CanonicalJson::hash($patch)) {
            return ['reason' => 'already_applied', 'revision_stage_id' => (string) $stage->id, 'revision' => (int) $stage->planning_revision, 'approved' => true, 'selection_stage_id' => (string) $stage->id] + $report;
        }

        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage);

        if ($problem !== null) {
            return ['reason' => $problem] + $report;
        }

        $adapter = $this->sources->workflowFor($projectId)['adapter'];
        $source = $this->sources->source($stage);

        if (($stale = $adapter->sourceProblem($projectId, $source)) !== null) {
            return ['reason' => 'Nguồn của kế hoạch shot đã duyệt cần cập nhật: '.$stale.' — bản sửa camera giữ nguồn của bản đang dùng, không chuyển sang nguồn khác.'] + $report;
        }

        $document = json_decode((string) $stage->raw_response, true);

        if (($stage->output_json['format'] ?? null) !== MotoContract::SHOTS_FORMAT_V8 || $adapter->format() !== MotoContract::SHOTS_FORMAT_V8 || ! is_array($document) || ! is_array($document['data']['shots'] ?? null)) {
            return ['reason' => 'Bản sửa camera chỉ áp cho kế hoạch shot '.MotoContract::SHOTS_FORMAT_V8.' (camera theo ô) khi bản phát hành của dự án vẫn ở định dạng đó.'] + $report;
        }

        $lists = ['camera' => $patch['camera'] ?? [], 'composition' => $patch['composition'] ?? []];

        if (! is_string($patch['reason'] ?? null) || trim($patch['reason']) === '' || ! is_array($lists['camera']) || ! array_is_list($lists['camera']) || ! is_array($lists['composition']) || ! array_is_list($lists['composition']) || ($lists['camera'] === [] && $lists['composition'] === []) || array_diff(array_keys($patch), ['reason', 'camera', 'composition']) !== []) {
            return ['reason' => 'Bản sửa camera cần reason và ít nhất một thay đổi: camera và/hoặc composition, mỗi danh sách gồm {shot, field, from, to}; không nhận trường nào khác.'] + $report;
        }

        $ids = array_column($document['data']['shots'], 'id');
        $revised = $document;
        $named = [];
        $touched = [];
        $kinds = [
            'camera' => ['fields' => self::CAMERA_REVISABLE, 'cells' => array_keys(MotoShotsCameraCodec::CELLS['camera']), 'what' => 'hai ô số (chuỗi) khác nhau'],
            'composition' => ['fields' => self::COMPOSITION_REVISABLE, 'cells' => MotoShotsCompactCodec::COLUMNS['composition'], 'what' => 'hai ô chữ khác nhau, to không rỗng'],
        ];

        foreach ($lists as $list => $changes) {
            foreach ($changes as $k => $change) {
                $index = is_array($change) ? array_search($change['shot'] ?? null, $ids, true) : false;
                $field = is_array($change) ? ($change['field'] ?? null) : null;
                $key = is_array($change) ? $list.'.'.($change['shot'] ?? '').'.'.$field : '';

                if (! is_array($change) || count($change) !== 4 || array_diff(['shot', 'field', 'from', 'to'], array_keys($change)) !== [] || $index === false || ! in_array($field, $kinds[$list]['fields'], true) || ! is_string($change['from']) || ! is_string($change['to']) || $change['from'] === $change['to'] || trim($change['to']) === '' || isset($named[$key])) {
                    return ['reason' => "Bản sửa {$list}[{$k}]: cần shot có trong kế hoạch, field là một trong ".implode(', ', $kinds[$list]['fields']).", from và to là {$kinds[$list]['what']}, mỗi trường của một shot một lần."] + $report;
                }

                $cell = (int) array_search($field, $kinds[$list]['cells'], true);
                $current = $list === 'camera' ? ($revised['data']['shots'][$index]['camera']['cells'][$cell] ?? null) : ($revised['data']['shots'][$index]['composition'][0][$cell] ?? null);

                if ($list === 'camera') {
                    $change['from'] = self::approvedCell($current, $change['from']);
                    $patch[$list][$k]['from'] = $change['from'];
                }

                if ($current !== $change['from']) {
                    return ['reason' => "Bản sửa {$list}[{$k}]:{$change['shot']}.{$list}.{$field} của bản đã duyệt là ".json_encode($current, JSON_UNESCAPED_UNICODE).', không phải '.json_encode($change['from'], JSON_UNESCAPED_UNICODE).' mà thay đổi được duyệt từ đó.'] + $report;
                }

                if ($list === 'camera') {
                    $revised['data']['shots'][$index]['camera']['cells'][$cell] = $change['to'];
                } else {
                    $revised['data']['shots'][$index]['composition'][0][$cell] = $change['to'];
                }

                $named[$key] = true;
                $touched[(string) $change['shot']] = true;
                $report['changes'][] = ['path' => "{$change['shot']}.{$list}.{$field}", 'before' => $change['from'], 'after' => $change['to']];
            }
        }

        $run = $this->pinnedRun($projectId, $stage);
        $report['source'] = [
            'stage_id' => (string) $stage->id,
            'revision' => (int) $stage->planning_revision,
            'content_hash' => (string) $evaluation['content_hash'],
            'source_hash' => CanonicalJson::hash($source),
            'derived_hash' => CanonicalJson::hash($evaluation['derived']),
            'selection_version' => (int) $selection['version'],
        ];
        $report['prompt'] = 'Prompt '.$run['prompt_version'].' (hợp đồng ghim của bản đã duyệt)';
        $raw = (string) json_encode($revised, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $result = $this->evaluation->of($raw, $run['metadata']['manifest'], $run['metadata']['context'], $run['metadata']['source'], $run['adapter']);
        $report['check'] = $result['check'];
        $report['content_hash'] = $result['content_hash'];
        $report['derived_hash'] = $result['derived'] === null ? null : CanonicalJson::hash($result['derived']);
        $report['derived_changes'] = $result['derived'] === null ? [] : self::differences($evaluation['derived'], $result['derived']);
        $report['views'] = $result['derived'] === null ? [] : self::views(array_keys($touched), (array) $evaluation['derived'], (array) $result['derived']);
        $revisionHash = CanonicalJson::hash(['of' => $report['source'], 'patch' => $patch, 'contract' => $result['contract'], 'content_hash' => $result['content_hash']]);
        $report['patch_hash'] = CanonicalJson::hash(['revision' => $revisionHash, 'selection' => ['stage_id' => (string) $selection['stage_id'], 'version' => (int) $selection['version']]]);
        $report['passed'] = $result['content_hash'] !== null && $result['derived'] !== null && MotoCheckRules::usable((array) $result['check']) && ($result['check']['status'] ?? null) === 'ok';

        if (! $report['passed']) {
            return ['reason' => 'Bản sửa camera chưa qua schema, codec và kiểm của hợp đồng mà bản đã duyệt ghim.'] + $report;
        }

        $input = $run['input'] + ['revision_of' => (string) $stage->id, 'revision_hash' => $revisionHash];
        $stored = $this->stageStore->latestSucceededForInput($projectId, PlanningStageName::SHOTS, $input);
        $report = ['revision_stage_id' => $stored === null ? null : (string) $stored->id, 'revision' => $stored === null ? null : (int) $stored->planning_revision] + $report;

        if (! $write) {
            return ['reason' => 'preview'] + $report;
        }

        if ($expected === null || ! hash_equals((string) $report['patch_hash'], $expected)) {
            return ['reason' => 'Mã xem trước không khớp bản sửa này — bản đã duyệt, nguồn hoặc lựa chọn kế hoạch shot có thể đã đổi; xem trước lại rồi áp dụng đúng mã.'] + $report;
        }

        if ($actor === null || ! Admin::query()->whereKey($actor)->exists()) {
            return ['reason' => 'Bản sửa camera cần người duyệt là một admin có trong hệ thống.'] + $report;
        }

        if ($stored === null) {
            $metadata = $run['metadata'] + ['revision' => [
                'kind' => 'camera',
                'of' => $report['source'],
                'reason' => trim($patch['reason']),
                'patch' => $patch,
                'patch_hash' => $report['patch_hash'],
                'revision_hash' => $revisionHash,
                'changes' => $report['changes'],
                'derived_changes' => $report['derived_changes'],
                'actor' => $actor,
                'revised_at' => now()->toIso8601String(),
            ]];
            [$claimed, $token, $claimReason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::SHOTS, $input, false, $metadata);

            if ($token === null) {
                return ['reason' => $claimReason === 'claimed_by_other' ? 'Đang có một lượt lập kế hoạch shot chạy cho dự án này — đợi xong rồi thử lại.' : $claimReason] + $report;
            }

            try {
                $recorded = $this->stageStore->finishSucceeded((string) $claimed->id, $token, $raw, $this->output($run, $result), ['instruction_version' => $run['prompt_version'], 'tokens_in' => 0, 'tokens_out' => 0, 'cost_usd' => 0]);
            } catch (\Throwable $e) {
                $this->stageStore->releaseClaim((string) $claimed->id, 'Bản sửa camera không lưu được', (string) $token);

                throw $e;
            }

            $report = ['revision_stage_id' => (string) $claimed->id, 'revision' => (int) $claimed->planning_revision] + $report;

            if (! $recorded) {
                return ['reason' => 'Lượt lưu bị giành mất — tải lại rồi thử lại.'] + $report;
            }
        }

        [$decision, $approval] = $this->sources->approve($projectId, (string) $report['revision_stage_id'], (string) $result['content_hash'], (int) $selection['version'], (string) Str::uuid(), $actor);
        $selected = $this->sources->selection($projectId)['stage_id'] ?? null;

        return ['reason' => $stored === null ? 'applied' : 'already_applied', 'approved' => $selected === $report['revision_stage_id'], 'approval' => $decision === null ? $approval : null, 'selection_stage_id' => $selected] + $report;
    }

    /**
     * @param  mixed  $current  the number cell of the approved plan
     * @param  string  $from  the cell a revision says it changes from
     * @return string the approved cell when both write the same number ("1.0" and the "1" the camera search writes), so one change has one patch hash; $from as given otherwise
     */
    private static function approvedCell(mixed $current, string $from): string
    {
        return is_string($current) && is_numeric($current) && is_numeric($from) && (float) $current === (float) $from ? $current : $from;
    }

    /**
     * @param  list<string>  $shotIds  the shots a revision changes
     * @param  array<string, mixed>  $before  the derived plan of the approved run
     * @param  array<string, mixed>  $after  the derived plan of the revision
     * @return list<array{shot: string, before: ?string, after: ?string, phrases: list<string>}> for each shot, the view of the vehicle its texts name before and after (Moto3DFilmSet::namedView(), null for none or two) and the phrases that name it after
     */
    private static function views(array $shotIds, array $before, array $after): array
    {
        $shots = static fn (array $plan): array => array_column(array_values(array_filter((array) ($plan['shots'] ?? []), 'is_array')), null, 'id');
        $was = $shots($before);
        $now = $shots($after);
        $out = [];

        foreach ($shotIds as $shotId) {
            $old = isset($was[$shotId]) ? Moto3DFilmSet::namedView($was[$shotId]) : null;
            $new = isset($now[$shotId]) ? Moto3DFilmSet::namedView($now[$shotId]) : null;
            $out[] = ['shot' => $shotId, 'before' => $old['view'] ?? null, 'after' => $new['view'] ?? null, 'phrases' => array_values(array_unique(array_column((array) ($new['evidence'] ?? []), 'phrase')))];
        }

        return $out;
    }

    /**
     * @return array{adapter: \App\Video\Shots\ShotWorkflow, prompt_version: string, input: array<string, mixed>, metadata: array<string, mixed>} the contract, sources and check context a shot run pinned, read from its own record: a camera revision is checked and stored on them, never on what the release names now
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

    /**
     * @param  string  $path  the dot path of the values compared, a list of rows with ids keyed by their ids
     * @return list<array{path: string, before: string, after: string}> every value of $before that $after holds otherwise, or lacks, by dot path
     */
    private static function differences(mixed $before, mixed $after, string $path = ''): array
    {
        if ($before === $after) {
            return [];
        }

        if (! is_array($before) || ! is_array($after)) {
            return [['path' => $path, 'before' => (string) json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'after' => (string) json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]];
        }

        $keyed = static fn (array $rows): array => array_is_list($rows) && $rows !== [] && array_filter($rows, static fn (mixed $row): bool => ! is_array($row) || ! is_string($row['id'] ?? null)) === [] && count(array_unique(array_column($rows, 'id'))) === count($rows) ? array_column($rows, null, 'id') : $rows;
        $before = $keyed($before);
        $after = $keyed($after);
        $out = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $out = [...$out, ...self::differences($before[$key] ?? null, $after[$key] ?? null, $path === '' ? (string) $key : "{$path}.{$key}")];
        }

        return $out;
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
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} chưa yêu cầu định dạng {$adapter->format()} — cần publish revision tương thích trước khi lập kế hoạch shot.");
        }

        if (! str_contains((string) $phase->prompt_content, "Input format: `{$adapter->inputsVersion()}`")) {
            throw new RuntimeException("Prompt {$phase->phase_code} revision {$phase->revision} không mô tả đầu vào {$adapter->inputsVersion()} mà code đang dựng — cần phát hành revision prompt tương thích trước khi lập kế hoạch shot, không gọi model.");
        }

        $settings = $adapter->settings();

        if (! ClaudeWriterService::supports($settings['model'])) {
            throw new RuntimeException('Model lập kế hoạch shot '.$settings['model'].' không có trong ClaudeWriterService::MODEL_CATALOG.');
        }

        $project = VideoProject::query()->with('article.category')->findOrFail($projectId);
        $inputs = $adapter->inputs($project, (string) $phase->prompt_content);
        $promptVersion = "{$flow['workflow']}/{$phase->phase_code}@rev{$phase->revision}";
        $apiOutput = MotoContract::is($flow['workflow']) ? MotoPipelineRelease::structuredOutput($project, $flow['action'], $bundle, (string) $settings['model']) : null;
        $outputSchema = $apiOutput === null ? null : self::singleSchema($apiOutput, $bundle->outputSchemas(), $phase);
        $payload = (string) json_encode(($apiOutput === null ? ['project_id' => $projectId, 'prompt_version' => $promptVersion] : []) + $inputs['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $context = ['project_id' => $projectId, 'prompt_version' => $promptVersion] + $inputs['context'];

        $compact = in_array($adapter->format(), [MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true);

        if ($compact || $adapter->format() === MotoContract::SHOTS_FORMAT_V4) {
            $context['contract_pins'] = [
                'prompt' => ['id' => (string) $phase->id, 'revision' => (int) $phase->revision, 'sha256' => (string) $phase->content_sha256],
                'schema' => array_map(static fn (array $schema): array => array_intersect_key($schema, array_flip(['label', 'json_schema_id', 'sha256'])), $bundle->outputSchemas()),
                'bundle_hash' => $bundle->bundleHash(),
            ];
        }

        if ($compact) {
            $problem = in_array($adapter->format(), [MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true)
                ? \App\Video\Moto\MotoShotsCameraCodec::schemaProblem((string) $outputSchema, (array) ($context['camera_catalog'] ?? []), $adapter->format())
                : \App\Video\Moto\MotoShotsCompactCodec::schemaProblem((string) $outputSchema);

            if ($problem !== null) {
                throw new RuntimeException("Schema gửi API của {$phase->phase_code} revision {$phase->revision} không dùng được: {$problem} — không gọi model.");
            }

            $context['prompt_hash'] = (string) $phase->content_sha256;
            $context['schema_hash'] = (string) ($bundle->outputSchemas()[0]['sha256'] ?? '');
        }

        $incompatible = $outputSchema === null ? [] : AnthropicSchemaCompatibility::problems($outputSchema);

        if ($incompatible !== []) {
            throw new RuntimeException("Schema gửi API của {$phase->phase_code} revision {$phase->revision} không tương thích Anthropic: ".implode('; ', array_map(static fn (array $problem): string => "{$problem['path']} — {$problem['message']} ({$problem['code']})", $incompatible)).' — chưa gửi API, không tạo lượt chạy.');
        }

        if (($problem = $adapter->contextProblem($context, ScriptEvaluation::contract($manifest))) !== null) {
            throw new RuntimeException("Hợp đồng {$flow['action']} không khớp code lập shot: {$problem} — cần phát hành gói Phase 7 tương thích trước, không gọi model.");
        }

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
            throw new RuntimeException("Schema gửi API {$apiOutput['label']} không phải đúng schema PHP kiểm (".implode(', ', array_column($outputSchemas, 'label')).") của {$phase->phase_code} revision {$phase->revision} — kế hoạch shot trả qua API dùng một schema duy nhất cho API và PHP, không gọi model.");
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
            'format' => $run['adapter']->format(),
            'contract' => $evaluation['contract'],
            'prompt' => array_intersect_key($run['input'], array_flip(['category_id', 'workflow', 'phase_id', 'phase_revision', 'prompt_sha256'])),
            'source' => $run['metadata']['source'],
            'json_parse_error' => $evaluation['parse_error'],
            'document' => $evaluation['document'],
            'derived' => $evaluation['derived'],
            'check' => $evaluation['check'],
            'content_hash' => $evaluation['content_hash'],
        ] + (in_array($run['adapter']->format(), [MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true) ? ['wire_format' => $run['adapter']->format(), 'canonical' => $evaluation['check']['canonical'] ?? null] : []);
    }
}
