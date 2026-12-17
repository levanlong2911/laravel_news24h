<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Models\VideoReviewDecision;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Video\Script\ScriptEvaluation;
use App\Video\Shots\ShotWorkflow;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoShotFilmSource;
use RuntimeException;

final class ShotSourceService
{
    public const ENTITY_TYPE = 'shots';

    public const SELECTION_KEY = 'shots_selection';

    public const TOKEN_VERSION = 'shots-source-token-v1';

    public function __construct(
        private readonly ScriptEvaluation $evaluation,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
    ) {}

    /** @return array{workflow: string, action: string, adapter: ShotWorkflow, category_id: string, category_slug: string} */
    public function workflowFor(string $projectId): array
    {
        $project = $this->projects->findProjectWithCategory($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $category = $project->article?->category ?? throw new RuntimeException('Dự án không gắn bài viết có chủ đề — Phase 7 không áp dụng.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');
        $entry = $workflow === '' ? null : (config('video.shots.workflows')[$workflow] ?? null);

        if (! is_array($entry)) {
            throw new RuntimeException("Chủ đề {$category->slug} chưa hỗ trợ Phase 7 (workflow ".($workflow === '' ? 'chưa cấu hình' : $workflow).').');
        }

        $adapter = app((string) $entry['adapter']);

        if (! $adapter instanceof ShotWorkflow) {
            throw new RuntimeException("Adapter Phase 7 của workflow {$workflow} không hợp lệ.");
        }

        if ($adapter instanceof \App\Video\Moto\ReleaseBound) {
            $adapter->bind($project);
        }

        return ['workflow' => $workflow, 'action' => (string) $entry['action'], 'adapter' => $adapter, 'category_id' => (string) $category->id, 'category_slug' => (string) $category->slug];
    }

    public function supports(string $projectId): bool
    {
        try {
            $this->workflowFor($projectId);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function shotStage(string $projectId, string $stageId): ?VideoPlanningStage
    {
        return $this->stages->findSucceededSourceStage($projectId, $stageId, PlanningStageName::SHOTS);
    }

    /** @return ?array{stage_id: string, content_hash: string, approval_id: string, version: int, approved_at: string} */
    public function selection(string $projectId): ?array
    {
        $selection = $this->projects->findProject($projectId)?->metadata_json[self::SELECTION_KEY] ?? null;

        return is_array($selection) ? $selection : null;
    }

    /** @return array{0: array<string, mixed>, 1: ?string} a shot stage re-evaluated from its raw answer and pinned contract, or why it cannot be trusted */
    public function inspect(string $projectId, VideoPlanningStage $stage): array
    {
        try {
            $flow = $this->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [[], $e->getMessage()];
        }

        return $this->evaluate($stage, $flow['adapter']);
    }

    /** @return array<string, mixed> */
    public function source(VideoPlanningStage $stage): array
    {
        return (array) (PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['source'] ?? []);
    }

    /**
     * @return array{0: ?VideoReviewDecision, 1: string} RULE PASS is the approval of a shot plan: nobody is asked. A run that passes its check and is usable — with status ok, or whatever status when it pinned the full-coverage policy (heldByStatus) — whose derived plan is the one it stored and whose sources are still the ones in use, takes the selection; the decision keeps reviewer_id empty and basis rule_pass. Any other run stays as it is, with why
     */
    public function approvePassed(string $projectId, string $stageId): array
    {
        $stage = $this->shotStage($projectId, $stageId);

        if ($stage === null) {
            return [null, 'Kế hoạch shot này không thuộc dự án hoặc chưa chạy thành công.'];
        }

        [$evaluation, $problem] = $this->inspect($projectId, $stage);

        if ($problem !== null) {
            return [null, $problem];
        }

        try {
            $stale = $this->workflowFor($projectId)['adapter']->sourceProblem($projectId, $this->source($stage));
        } catch (RuntimeException $e) {
            $stale = $e->getMessage();
        }

        if ($stale !== null) {
            return [null, 'Nguồn của kế hoạch shot cần cập nhật: '.$stale];
        }

        $selection = $this->selection($projectId);

        if (($selection['stage_id'] ?? null) === $stageId && ($selection['content_hash'] ?? null) === $evaluation['content_hash']) {
            return [null, 'already_approved'];
        }

        return $this->approve($projectId, $stageId, (string) $evaluation['content_hash'], (int) ($selection['version'] ?? 0), (string) Str::uuid(), null, true);
    }

    /**
     * @return ?string why the project keeps the shot plan it selected when another run passes: the selected plan is still valid — its approval, its content, its derived plan and its sources hold, read by the contract its own run pinned — or it cannot be read again because this code has no reader for the version it pinned, which is no proof that it is invalid. Null when no other run is selected or the selected one is readable and no longer valid, so a run that passes may take the selection
     */
    public function planInUse(string $projectId, string $stageId): ?string
    {
        $selectedId = (string) ($this->selection($projectId)['stage_id'] ?? '');

        if ($selectedId === '' || $selectedId === $stageId) {
            return null;
        }

        try {
            $this->readApprovedSource($projectId, true);

            return 'Dự án đang dùng một kế hoạch shot đã duyệt còn hợp lệ — lượt này là ứng viên, không tự thay bản đang dùng.';
        } catch (RuntimeException) {
            $selected = $this->shotStage($projectId, $selectedId);
            $unsupported = $selected === null ? null : $this->unsupported($projectId, $selected);

            return $unsupported === null ? null : 'Không đọc lại được kế hoạch shot đang chọn nên giữ nguyên lựa chọn: '.$unsupported;
        }
    }

    /**
     * @return ?string why this code has no reader for the contract a stored run pinned: it stored no manifest, context or source, its context does not fit its contract, or its answer is stored in another format than the one its context pinned; null when the run can be read again by its own contract
     */
    private function unsupported(string $projectId, VideoPlanningStage $stage): ?string
    {
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);

        if (! is_array($meta['manifest'] ?? null) || ! is_array($meta['context'] ?? null) || ! is_array($meta['source'] ?? null)) {
            return 'lượt này không lưu đủ manifest, ngữ cảnh kiểm và nguồn.';
        }

        try {
            $adapter = $this->workflowFor($projectId)['adapter'];
            $problem = $adapter->contextProblem($meta['context'], ScriptEvaluation::contract($meta['manifest']));
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        if ($problem !== null) {
            return $problem.'.';
        }

        $expected = self::formatOf($meta['context'], $adapter);

        return (($stage->output_json['format'] ?? null) !== $expected) ? 'định dạng đã lưu '.json_encode($stage->output_json['format'] ?? null).' không phải '.$expected.' mà lượt này ghim.' : null;
    }

    /**
     * @param  array<string, mixed>  $context  the check context a run pinned
     * @return string the format the answer of that run is stored in: the format its own context pinned when it is one this code reads by the pinned contract (moto-shots-v4, moto-shots-v5, moto-shots-v6, moto-shots-v8), whatever release the project has now; for a run that pinned none, the format of the release of the project
     */
    private static function formatOf(array $context, ShotWorkflow $adapter): string
    {
        $pinned = $context['format'] ?? null;

        return in_array($pinned, [MotoContract::SHOTS_FORMAT_V4, MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true) ? $pinned : $adapter->format();
    }

    /**
     * @param  bool  $onlyWhenFree  an approval by rule pass: refused, inside the transaction that holds the project lock, while planInUse() gives a reason — so a run that finishes late never takes the selection another run was given meanwhile
     * @return array{0: ?VideoReviewDecision, 1: string}
     */
    public function approve(string $projectId, string $stageId, string $expectedHash, int $expectedVersion, string $operationId, ?string $reviewerId, bool $onlyWhenFree = false): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, 'Mã thao tác duyệt không hợp lệ — tải lại trang.'];
        }

        try {
            $flow = $this->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        return DB::transaction(function () use ($projectId, $stageId, $expectedHash, $expectedVersion, $operationId, $reviewerId, $flow, $onlyWhenFree): array {
            $project = VideoProject::query()->whereKey($projectId)->lockForUpdate()->first();

            if ($project === null) {
                return [null, 'Không tìm thấy dự án.'];
            }

            if ($onlyWhenFree && ($kept = $this->planInUse($projectId, $stageId)) !== null) {
                return [null, $kept];
            }

            $payloadHash = hash('sha256', json_encode([$projectId, $stageId, 'approved', $expectedHash, $expectedVersion], JSON_THROW_ON_ERROR));
            $replayed = VideoReviewDecision::query()->where('project_id', $projectId)->where('entity_type', self::ENTITY_TYPE)
                ->where('metadata_json->operation_id', $operationId)->first();

            if ($replayed !== null) {
                return hash_equals((string) ($replayed->metadata_json['operation_payload_hash'] ?? ''), $payloadHash)
                    ? [$replayed, 'replayed']
                    : [null, 'Mã thao tác này đã dùng cho một lần duyệt khác — tải lại trang.'];
            }

            $stage = $this->shotStage($projectId, $stageId);

            if ($stage === null) {
                return [null, 'Kế hoạch shot này không thuộc dự án hoặc chưa chạy thành công.'];
            }

            [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

            if ($problem !== null) {
                return [null, $problem];
            }

            if (! hash_equals((string) $evaluation['content_hash'], $expectedHash)) {
                return [null, 'Trang đang hiển thị một nội dung khác bản đã lưu — tải lại trang.'];
            }

            $selection = (array) ($project->metadata_json[self::SELECTION_KEY] ?? []);
            $version = (int) ($selection['version'] ?? 0);

            if ($version !== $expectedVersion) {
                return [null, 'Lựa chọn kế hoạch shot đã đổi ở một tab khác — tải lại trang rồi duyệt lại.'];
            }

            $check = $evaluation['check'];

            if (! MotoCheckRules::usable($check)) {
                return [null, $check['verdict'] !== 'PASS' ? 'Kế hoạch shot này chưa đạt kiểm RULE — không duyệt được.' : 'Kế hoạch shot này còn điều kiện chưa đạt để dùng cho bước sau: '.implode('; ', (array) $check['requirements']).' — không duyệt được.'];
            }

            if (self::heldByStatus($check, $stage)) {
                return [null, 'Model trả status '.json_encode($check['status']).' — còn xung đột chặn; bản này chỉ để xem.'];
            }

            if ($evaluation['derived_problem'] !== null) {
                return [null, $evaluation['derived_problem']];
            }

            if (($problem = $flow['adapter']->sourceProblem($projectId, $this->source($stage))) !== null) {
                return [null, 'Nguồn của kế hoạch shot cần cập nhật: '.$problem];
            }

            $decision = VideoReviewDecision::create([
                'project_id' => $projectId,
                'session_id' => null,
                'entity_type' => self::ENTITY_TYPE,
                'entity_id' => $stageId,
                'decision' => 'approved',
                'revision' => 1 + (int) VideoReviewDecision::query()->where('entity_type', self::ENTITY_TYPE)->where('entity_id', $stageId)->max('revision'),
                'reviewer_id' => $reviewerId,
                'reason' => null,
                'metadata_json' => [
                    'operation_id' => $operationId,
                    'operation_payload_hash' => $payloadHash,
                    'content_hash' => $evaluation['content_hash'],
                    'contract' => $evaluation['contract'],
                    'format' => $evaluation['document']['format'] ?? $flow['adapter']->format(),
                    'check_version' => $check['version'],
                    'planner_version' => $evaluation['derived']['version'] ?? null,
                    'planning_revision' => $stage->planning_revision,
                    'selection_version' => $version + 1,
                    'basis' => $reviewerId === null ? 'rule_pass' : 'reviewer',
                ],
            ]);

            $metadata = $project->metadata_json ?? [];
            $metadata[self::SELECTION_KEY] = [
                'stage_id' => (string) $stage->id,
                'content_hash' => $evaluation['content_hash'],
                'approval_id' => (string) $decision->id,
                'version' => $version + 1,
                'approved_at' => now()->toIso8601String(),
            ];
            $project->metadata_json = $metadata;
            $project->save();

            return [$decision, 'approved'];
        });
    }

    /**
     * @return array{stage_id: string, document: array<string, mixed>, plan: array<string, mixed>, token: array{version: string, stage_id: string, content_hash: string, selection_version: int, source_fingerprint: string}} the approved shot list the render step takes
     *
     * @throws RuntimeException when no shot list is approved, it no longer matches its approval, its plan derived now differs from the stored one or its scene plan changed
     */
    public function approvedSource(string $projectId): array
    {
        return ModelSheetService::sourceOnce(self::class, $projectId, fn (): array => $this->readApprovedSource($projectId));
    }

    /**
     * @return array{stage_id: string, document: array<string, mixed>, plan: array<string, mixed>, token: array{version: string, stage_id: string, content_hash: string, selection_version: int, source_fingerprint: string}} the approved shot plan as the shot screen and the run that may replace it read it: approvedSource() with every check it makes, in any format. A plan of moto-shots-v4 is read here; every step after Phase 7 still refuses that format through approvedSource()
     *
     * @throws RuntimeException when no shot plan is approved, it no longer matches its approval, its derived plan changed or its sources changed
     */
    public function approvedHandoff(string $projectId): array
    {
        return ModelSheetService::sourceOnce(self::class.'::handoff', $projectId, fn (): array => $this->readApprovedSource($projectId, true));
    }

    /**
     * The approved shot plan as its run stored it, for a page that only shows it: what selectionProblem() asks holds and nothing is
     * derived again. A step that plans, approves, exports or sends reads approvedSource().
     *
     * @return array{stage_id: string, revision: int, plan: array<string, mixed>, token: array{version: string, stage_id: string, content_hash: string, selection_version: int, source_fingerprint: string}, source: array<string, mixed>, context: array<string, mixed>, metadata: array<string, mixed>} the stored plan with the token approvedSource() gives it, the sources and the check context pinned with its run, and the metadata of the project
     *
     * @throws RuntimeException with selectionProblem()
     */
    public function storedSource(string $projectId): array
    {
        return ModelSheetService::sourceOnce(self::class.'::stored', $projectId, function () use ($projectId): array {
            $metadata = (array) $this->projects->findMetadata($projectId);
            $selection = $metadata[self::SELECTION_KEY] ?? null;
            $stage = is_array($selection) ? $this->stages->findSucceededSourceStageWithoutSnapshot($projectId, (string) ($selection['stage_id'] ?? ''), PlanningStageName::SHOTS) : null;
            $input = $stage === null ? null : $stage->input_json;
            $output = $stage === null ? [] : (array) $stage->output_json;
            $pinned = PlanningStageStore::metadataOf(is_array($input) ? $input : null);
            $source = (array) ($pinned['source'] ?? []);
            $plan = (array) ($output['derived'] ?? []);
            $problem = self::selectionProblem($selection, $stage?->id, $output['content_hash'] ?? null, (array) ($source['scenes'] ?? []), $metadata[SceneSourceService::SELECTION_KEY] ?? null, MotoShotFilmSource::isPlan($plan));

            if ($problem !== null) {
                throw new RuntimeException($problem);
            }

            return [
                'stage_id' => (string) $stage->id,
                'revision' => (int) $stage->planning_revision,
                'plan' => $plan,
                'token' => self::tokenOf($selection, (string) $stage->id, (string) $output['content_hash'], $source),
                'source' => $source,
                'context' => (array) ($pinned['context'] ?? []),
                'metadata' => $metadata,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $selection  metadata_json.shots_selection of the project
     * @param  array<string, mixed>  $source  the sources pinned with the run
     * @return array{version: string, stage_id: string, content_hash: string, selection_version: int, source_fingerprint: string} what the next step pins of the approved shot plan
     */
    private static function tokenOf(array $selection, string $stageId, string $contentHash, array $source): array
    {
        return [
            'version' => self::TOKEN_VERSION,
            'stage_id' => $stageId,
            'content_hash' => $contentHash,
            'selection_version' => (int) $selection['version'],
            'source_fingerprint' => CanonicalJson::hash($source),
        ];
    }

    /**
     * @param  bool  $handoff  read for the shot screen and the run that may replace the plan (approvedHandoff()): a plan of moto-shots-v4 is not refused
     */
    private function readApprovedSource(string $projectId, bool $handoff = false): array
    {
        $flow = $this->workflowFor($projectId);
        $selection = $this->selection($projectId) ?? throw new RuntimeException('Dự án chưa có kế hoạch shot đã duyệt.');
        $stage = $this->shotStage($projectId, (string) ($selection['stage_id'] ?? '')) ?? throw new RuntimeException('Kế hoạch shot đã duyệt không còn hoặc không thuộc dự án.');
        $decision = $this->decisions->findApprovalFor($projectId, $selection['approval_id'] ?? null, self::ENTITY_TYPE, $stage->id);

        if ($decision === null) {
            throw new RuntimeException('Quyết định duyệt kế hoạch shot không hợp lệ.');
        }

        [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        if (! hash_equals((string) $evaluation['content_hash'], (string) ($selection['content_hash'] ?? ''))) {
            throw new RuntimeException('Nội dung kế hoạch shot không khớp bản đã duyệt.');
        }

        // The next step reads this shot plan only when every condition it needs still holds — before any paid call.
        MotoCheckRules::requireUsable((array) $evaluation['check'], 'Kế hoạch shot đã duyệt');

        if ($evaluation['derived_problem'] !== null) {
            throw new RuntimeException($evaluation['derived_problem']);
        }

        $source = $this->source($stage);

        if (($problem = $flow['adapter']->sourceProblem($projectId, $source)) !== null) {
            throw new RuntimeException('Kế hoạch shot đã duyệt cần cập nhật: '.$problem);
        }

        return [
            'stage_id' => (string) $stage->id,
            'document' => $evaluation['document'],
            'plan' => (array) $evaluation['derived'],
            'token' => self::tokenOf($selection, (string) $stage->id, (string) $evaluation['content_hash'], $source),
        ];
    }

    /**
     * What a screen that only shows the approved shot plan asks of it before it shows what its run stored, with nothing derived
     * again: the project selected a run, that run is there, its content is the one approved and the scene plan it was made from is
     * the one in use. readApprovedSource() still makes every check for each step that plans, approves, exports or sends.
     *
     * @param  mixed  $selection  metadata_json.shots_selection of the project
     * @param  ?string  $stageId  the id of the selected run, null when it is not a succeeded run of the project any more
     * @param  ?string  $contentHash  the content hash stored with that run
     * @param  array<string, mixed>  $scenes  the token of the scene plan the run was made from (source.scenes)
     * @param  mixed  $scenesSelection  metadata_json.scenes_selection of the project
     * @param  bool  $film  whether the run is a film handoff (MotoShotFilmSource::isPlan())
     * @return ?string why the approved shot plan cannot be shown, null when it can
     */
    public static function selectionProblem(mixed $selection, ?string $stageId, ?string $contentHash, array $scenes, mixed $scenesSelection, bool $film): ?string
    {
        $current = is_array($scenesSelection) ? [$scenesSelection['stage_id'] ?? null, $scenesSelection['content_hash'] ?? null, $scenesSelection['version'] ?? null] : null;

        return match (true) {
            ! is_array($selection) => 'Dự án chưa có kế hoạch shot đã duyệt.',
            $stageId === null => 'Kế hoạch shot đã duyệt không còn hoặc không thuộc dự án.',
            ! hash_equals((string) $contentHash, (string) ($selection['content_hash'] ?? '')) => 'Nội dung kế hoạch shot không khớp bản đã duyệt.',
            $current !== [$scenes['stage_id'] ?? null, $scenes['content_hash'] ?? null, $scenes['selection_version'] ?? null] => 'Kế hoạch shot đã duyệt cần cập nhật: '.($film ? 'Bản dàn dựng' : 'Bản chia scene').' đã duyệt hoặc nguồn của nó đã đổi so với lúc lập kế hoạch shot này.',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $check  the check of the shot run
     * @param  VideoPlanningStage  $stage  the run, with the context it pinned
     * @return bool whether the status the model gave its plan holds a usable plan back. Not for a run that pinned the full-coverage policy (MotoShotsCheck::COVERAGE): code itself holds such a plan to every event of the source, the shot budget and the limits of a shot, so a plan that passes and is usable is approved by rule pass whatever status the model gave, and what the model calls a blocking conflict stays on the screen as its own warning for the reviewer. A run of moto-shots-v4 and any other run: a status other than ok holds the plan back
     */
    public static function heldByStatus(array $check, VideoPlanningStage $stage): bool
    {
        $context = (array) (PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['context'] ?? []);

        return ($check['status'] ?? null) !== 'ok' && (in_array($context['format'] ?? null, [MotoContract::SHOTS_FORMAT_V4, MotoContract::SHOTS_FORMAT_V5, MotoContract::SHOTS_FORMAT_V6, MotoContract::SHOTS_FORMAT_V8], true) ||($context['shot_editing_policy'] ?? null) !== \App\Video\Moto\MotoShotsCheck::COVERAGE);
    }

    /** @return array{0: array<string, mixed>, 1: ?string} the evaluation with derived_problem, ShotSourceService::derivedProblem(), or why the stage cannot be evaluated */
    private function evaluate(VideoPlanningStage $stage, ShotWorkflow $adapter): array
    {
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $output = is_array($stage->output_json) ? $stage->output_json : [];

        if (! is_array($meta['manifest'] ?? null) || ! is_array($meta['context'] ?? null) || ! is_array($meta['source'] ?? null)) {
            return [[], 'Kế hoạch shot này không lưu đủ manifest, ngữ cảnh kiểm và nguồn của lượt chạy.'];
        }

        $expected = self::formatOf($meta['context'], $adapter);

        if (($output['format'] ?? null) !== $expected) {
            return [[], 'Kế hoạch shot này theo định dạng '.json_encode($output['format'] ?? null).', lượt này chỉ đọc lại được theo '.$expected.' mà nó ghim.'];
        }

        try {
            if (($problem = $adapter->contextProblem($meta['context'], ScriptEvaluation::contract($meta['manifest']))) !== null) {
                return [[], 'Kế hoạch shot này ghim ngữ cảnh kiểm không khớp hợp đồng của nó: '.$problem.'.'];
            }

            $evaluation = $this->evaluation->of((string) $stage->raw_response, $meta['manifest'], $meta['context'], $meta['source'], $adapter);
        } catch (RuntimeException $e) {
            return [[], 'Không kiểm lại được kế hoạch shot theo hợp đồng của nó: '.$e->getMessage()];
        }

        if ($evaluation['content_hash'] === null || ! hash_equals($evaluation['content_hash'], (string) ($output['content_hash'] ?? ''))) {
            return [[], 'Nội dung kế hoạch shot đã lưu không khớp hash của nó — không dùng được.'];
        }

        return [$evaluation + ['derived_problem' => self::derivedProblem($output['derived'] ?? null, $evaluation['derived'])], null];
    }

    /**
     * @param  mixed  $stored  the derived plan stored with the run
     * @param  ?array<string, mixed>  $derived  the plan derived again from the run now
     * @return ?string why the plan derived now is not the plan stored with the run, null when both carry the same content; only the planner version label may differ, so a newer planner never changes a stored plan unnoticed. The keyframe and clip prompts code once composed into every shot of a plan are no part of that content: a plan stored with them is the same plan without them
     */
    private static function derivedProblem(mixed $stored, ?array $derived): ?string
    {
        $content = static function (mixed $plan): array {
            if (! is_array($plan)) {
                return ['plan' => $plan];
            }

            $plan = array_diff_key($plan, ['version' => true]);

            if (is_array($plan['shots'] ?? null)) {
                $plan['shots'] = array_map(static fn (mixed $shot): mixed => is_array($shot) ? array_diff_key($shot, ['prompts' => true]) : $shot, $plan['shots']);
            }

            return ['plan' => $plan];
        };

        if (CanonicalJson::hash($content($stored)) === CanonicalJson::hash($content($derived))) {
            return null;
        }

        return 'Kế hoạch dẫn xuất tính lại bằng '.($derived['version'] ?? '—').' khác bản đã lưu lúc chạy ('.(is_array($stored) ? ($stored['version'] ?? '—') : '—').') — bản này chỉ để xem; lập lại kế hoạch shot để có bản dùng được.';
    }
}
