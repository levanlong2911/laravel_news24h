<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Models\VideoReviewDecision;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Video\Script\ProjectsScriptDocument;
use App\Video\Script\ScriptEvaluation;
use App\Video\Script\ScriptWorkflow;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Video\Moto\MotoCheckRules;
use RuntimeException;

final class ScriptSourceService
{
    public const ENTITY_TYPE = 'script';

    public const SELECTION_KEY = 'script_selection';

    public const TOKEN_VERSION = 'script-source-token-v1';

    /** @var list<string> the relations a script step reads of a project, each with the keys that join it and the columns the step uses: the category of its article, never the article text */
    public const WORKFLOW_RELATIONS = ['article:id,category_id', 'article.category:id,slug'];

    /** @var array<string, array{workflow: string, action: string, adapter: ScriptWorkflow, category_id: string, category_slug: string}> one adapter per project, so what it read while building a page is not read again */
    private array $workflows = [];

    public function __construct(
        private readonly ScriptEvaluation $evaluation,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
    ) {}

    /** @return array{workflow: string, action: string, adapter: ScriptWorkflow, category_id: string, category_slug: string} */
    public function workflowFor(string $projectId): array
    {
        return $this->workflows[$projectId] ??= $this->readWorkflow($projectId);
    }

    /** @return array{workflow: string, action: string, adapter: ScriptWorkflow, category_id: string, category_slug: string} */
    private function readWorkflow(string $projectId): array
    {
        // The workflow is named by the category of the article, and the adapter reads the release from the project: the text of the article is not read.
        $project = $this->projects->findProjectWith($projectId, self::WORKFLOW_RELATIONS) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $category = $project->article?->category ?? throw new RuntimeException('Dự án không gắn bài viết có chủ đề — bước Kịch bản không áp dụng.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');
        $entry = $workflow === '' ? null : (config('video.script.workflows')[$workflow] ?? null);

        if (! is_array($entry)) {
            throw new RuntimeException("Chủ đề {$category->slug} chưa hỗ trợ bước Kịch bản (workflow ".($workflow === '' ? 'chưa cấu hình' : $workflow).').');
        }

        $adapter = app((string) $entry['adapter']);

        if (! $adapter instanceof ScriptWorkflow) {
            throw new RuntimeException("Adapter kịch bản của workflow {$workflow} không hợp lệ.");
        }

        if ($adapter instanceof \App\Video\Moto\ReleaseBound) {
            $adapter->bind($project);
        }

        return ['workflow' => $workflow, 'action' => (string) $entry['action'], 'adapter' => $adapter, 'category_id' => (string) $category->id, 'category_slug' => (string) $category->slug];
    }

    /** @return array{0: ?VideoReviewDecision, 1: string} */
    public function approve(string $projectId, string $stageId, string $expectedHash, int $expectedVersion, string $operationId, ?string $reviewerId): array
    {
        if (! Str::isUuid($operationId)) {
            return [null, 'Mã thao tác duyệt không hợp lệ — tải lại trang.'];
        }

        try {
            $flow = $this->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        return DB::transaction(function () use ($projectId, $stageId, $expectedHash, $expectedVersion, $operationId, $reviewerId, $flow): array {
            $project = VideoProject::query()->whereKey($projectId)->lockForUpdate()->first();

            if ($project === null) {
                return [null, 'Không tìm thấy dự án.'];
            }

            $payloadHash = hash('sha256', json_encode([
                'project_id' => $projectId,
                'stage_id' => $stageId,
                'decision' => 'approved',
                'content_hash' => $expectedHash,
                'selection_version' => $expectedVersion,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            $replayed = VideoReviewDecision::query()
                ->where('project_id', $projectId)
                ->where('entity_type', self::ENTITY_TYPE)
                ->where('metadata_json->operation_id', $operationId)
                ->first();

            if ($replayed !== null) {
                return hash_equals((string) ($replayed->metadata_json['operation_payload_hash'] ?? ''), $payloadHash)
                    ? [$replayed, 'replayed']
                    : [null, 'Mã thao tác này đã dùng cho một lần duyệt khác — tải lại trang.'];
            }

            $stage = $this->scriptStage($projectId, $stageId);

            if ($stage === null) {
                return [null, 'Bản kịch bản này không thuộc dự án hoặc chưa chạy thành công.'];
            }

            [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

            if ($problem !== null) {
                return [null, $problem];
            }

            if (! hash_equals($evaluation['content_hash'], $expectedHash)) {
                return [null, 'Trang đang hiển thị một nội dung khác bản đã lưu — tải lại trang.'];
            }

            $selection = (array) ($project->metadata_json[self::SELECTION_KEY] ?? []);
            $version = (int) ($selection['version'] ?? 0);

            if ($version !== $expectedVersion) {
                return [null, 'Lựa chọn kịch bản đã đổi ở một tab khác — tải lại trang rồi duyệt lại.'];
            }

            $check = $evaluation['check'];

            if (! MotoCheckRules::usable($check)) {
                return [null, $check['verdict'] !== 'PASS' ? 'Bản kịch bản này chưa đạt kiểm RULE — không duyệt được.' : 'Bản kịch bản này còn điều kiện chưa đạt để dùng cho bước sau: '.implode('; ', (array) $check['requirements']).' — không duyệt được.'];
            }

            if ($check['status'] !== 'ok') {
                return [null, 'Model trả status '.json_encode($check['status']).' — bản này chỉ để xem; viết lại để có bản ok.'];
            }

            $meta = PlanningStageStore::metadataOf($stage->input_json);

            if (($problem = $flow['adapter']->sourceProblem($projectId, (array) ($meta['source'] ?? []))) !== null) {
                return [null, 'Nguồn của bản kịch bản không còn hợp lệ: '.$problem];
            }

            $revision = 1 + (int) VideoReviewDecision::query()->where('entity_type', self::ENTITY_TYPE)->where('entity_id', $stageId)->max('revision');
            $decision = VideoReviewDecision::create([
                'project_id' => $projectId,
                'session_id' => null,
                'entity_type' => self::ENTITY_TYPE,
                'entity_id' => $stageId,
                'decision' => 'approved',
                'revision' => $revision,
                'reviewer_id' => $reviewerId,
                'reason' => null,
                'metadata_json' => [
                    'operation_id' => $operationId,
                    'operation_payload_hash' => $payloadHash,
                    'content_hash' => $evaluation['content_hash'],
                    'contract' => $evaluation['contract'],
                    'format' => $flow['adapter']->format(),
                    'check_version' => $check['version'],
                    'judge' => $check['judge'],
                    'planning_revision' => $stage->planning_revision,
                    'selection_version' => $version + 1,
                ],
            ]);

            $metadata = $project->metadata_json ?? [];
            $metadata[self::SELECTION_KEY] = [
                'stage_id' => (string) $stage->id,
                'content_hash' => $evaluation['content_hash'],
                'approval_id' => (string) $decision->id,
                'version' => $version + 1,
                'selected_at' => now()->toIso8601String(),
            ];
            $project->metadata_json = $metadata;
            $project->save();

            return [$decision, 'approved'];
        });
    }

    /**
     * @return array{stage_id: string, document: array<string, mixed>, answer: array<string, mixed>, derived: array<string, mixed>, validation: ?array<string, mixed>, token: array{version: string, stage_id: string, content_hash: string, selection_version: int, source_fingerprint: string, projection_hash?: string}} document is what the later steps read — the answer with the refs the run projected, when it projected any; answer is the document as the model wrote it
     *
     * @param  ?VideoPlanningStage  $read  a run the page of the step has just read whole, in the same run of reads: when it is the selected run it is not read a second time. Only a page that writes nothing passes it; every step that acts on the script, and the approval, leave it out and the run is read here. A check given that run belongs to its caller and is never shared; without it the check is shared inside one chain of reads (ModelSheetService::sourceOnce())
     *
     * @throws RuntimeException when there is no usable approved script
     */
    public function approvedSource(string $projectId, ?VideoPlanningStage $read = null): array
    {
        return $read === null
            ? ModelSheetService::sourceOnce(self::class, $projectId, fn (): array => $this->readApprovedSource($projectId))
            : $this->readApprovedSource($projectId, $read);
    }

    private function readApprovedSource(string $projectId, ?VideoPlanningStage $read = null): array
    {
        $flow = $this->workflowFor($projectId);
        $project = $this->projects->findProjectOrFail($projectId);
        $selection = $project->metadata_json[self::SELECTION_KEY] ?? null;

        if (! is_array($selection) || ! is_string($selection['stage_id'] ?? null)) {
            throw new RuntimeException('Dự án chưa có kịch bản đã duyệt và chọn.');
        }

        $stage = (self::isScriptRun($read, $projectId, $selection['stage_id']) ? $read : $this->scriptStage($projectId, $selection['stage_id']))
            ?? throw new RuntimeException('Bản kịch bản đang chọn không còn hoặc không thuộc dự án.');
        $decision = $this->decisions->findDecisionFor($projectId, $selection['approval_id'] ?? null, self::ENTITY_TYPE, $stage->id);
        $latest = $this->decisions->findLatestForEntity(self::ENTITY_TYPE, $stage->id);

        if ($decision === null || $decision->decision !== 'approved' || $latest?->id !== $decision->id) {
            throw new RuntimeException('Quyết định duyệt của bản kịch bản đang chọn không hợp lệ.');
        }

        [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        if (! hash_equals($evaluation['content_hash'], (string) ($selection['content_hash'] ?? '')) || ! hash_equals($evaluation['content_hash'], (string) ($decision->metadata_json['content_hash'] ?? ''))) {
            throw new RuntimeException('Nội dung bản kịch bản đang chọn không khớp bản đã duyệt.');
        }

        // The next step reads this script only when every condition it needs still holds — before any paid call.
        MotoCheckRules::requireUsable((array) $evaluation['check'], 'Bản kịch bản đã duyệt');

        if ($evaluation['derived'] === null || $evaluation['derived'] != ($stage->output_json['derived'] ?? null)) {
            throw new RuntimeException('Dữ liệu dẫn xuất (reveal_plan, emotion_curve) không khớp nội dung đã duyệt.');
        }

        $meta = PlanningStageStore::metadataOf($stage->input_json);
        $source = (array) ($meta['source'] ?? []);

        if (($problem = $flow['adapter']->sourceProblem($projectId, $source)) !== null) {
            throw new RuntimeException('Nguồn của kịch bản đang chọn không còn hợp lệ: '.$problem);
        }

        $adapter = $flow['adapter'];
        $projects = $adapter instanceof ProjectsScriptDocument;
        $references = $projects && is_array($evaluation['derived']['references'] ?? null) ? $evaluation['derived']['references'] : null;
        $token = [
            'version' => self::TOKEN_VERSION,
            'stage_id' => (string) $stage->id,
            'content_hash' => $evaluation['content_hash'],
            'selection_version' => (int) $selection['version'],
            'source_fingerprint' => CanonicalJson::hash($source),
        ];

        return [
            'stage_id' => (string) $stage->id,
            // The later steps read the projection the run derived; the answer itself stays as the model wrote it.
            'document' => $projects ? $adapter->consumerDocument($evaluation['document'], $evaluation['derived']) : $evaluation['document'],
            'answer' => $evaluation['document'],
            'derived' => $evaluation['derived'],
            'validation' => $projects ? $adapter->validation((array) ($meta['context'] ?? [])) : null,
            // A run with projected refs binds its consumers to that projection too: its version, its result and the content and source it came from.
            'token' => $token + ($references === null ? [] : ['projection_hash' => CanonicalJson::hash([
                'references' => $references,
                'content_hash' => $evaluation['content_hash'],
                'source_fingerprint' => $token['source_fingerprint'],
            ])]),
        ];
    }

    /** @return ?array{stage_id: string, content_hash: string, approval_id: string, version: int, selected_at: string} */
    public function selection(string $projectId): ?array
    {
        $selection = VideoProject::query()->find($projectId)?->metadata_json[self::SELECTION_KEY] ?? null;

        return is_array($selection) ? $selection : null;
    }

    /** @return array{0: array<string, mixed>, 1: ?string} the stage re-evaluated from its raw answer and pinned contract, as approval sees it, or why it cannot be trusted */
    public function inspect(string $projectId, VideoPlanningStage $stage): array
    {
        try {
            $flow = $this->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [[], $e->getMessage()];
        }

        return $this->evaluate($stage, $flow['adapter']);
    }

    /**
     * @return bool whether a run already read is the run scriptStage() would return for that id: that very run of the project, a succeeded script that is no attempt recorded apart, read with its input, its answer and its output. Anything else — another run, another project, a row read in part — is not taken, and the run is read
     */
    private static function isScriptRun(?VideoPlanningStage $stage, string $projectId, string $stageId): bool
    {
        if ($stage === null || array_diff(['input_json', 'raw_response', 'output_json'], array_keys($stage->getAttributes())) !== []) {
            return false;
        }

        return (string) $stage->id === $stageId
            && (string) $stage->project_id === $projectId
            && $stage->stage === PlanningStageName::SCRIPT->value
            && $stage->status === VideoPlanningStageStatus::SUCCEEDED->value
            && is_array($stage->input_json)
            && ! array_key_exists('orphan_of_stage_id', $stage->input_json);
    }

    /** @return ?VideoPlanningStage a succeeded script run of the project with its input, answer and output; the request it was queued with is not read, a worker alone sends that */
    public function scriptStage(string $projectId, string $stageId): ?VideoPlanningStage
    {
        return $this->stages->findSucceededSourceStageWithoutSnapshot($projectId, $stageId, PlanningStageName::SCRIPT);
    }

    /** @return array{0: array<string, mixed>, 1: ?string} */
    private function evaluate(VideoPlanningStage $stage, ScriptWorkflow $adapter): array
    {
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $output = is_array($stage->output_json) ? $stage->output_json : [];

        if (! is_array($meta['manifest'] ?? null) || ! is_array($meta['context'] ?? null) || ! is_array($meta['source'] ?? null)) {
            return [[], 'Bản kịch bản này không lưu đủ manifest, ngữ cảnh kiểm và nguồn của lượt chạy.'];
        }

        if (($output['format'] ?? null) !== $adapter->format()) {
            return [[], 'Bản kịch bản này theo định dạng '.json_encode($output['format'] ?? null).', bước Kịch bản chỉ hỗ trợ '.$adapter->format().'.'];
        }

        try {
            $evaluation = $this->evaluation->of((string) $stage->raw_response, $meta['manifest'], $meta['context'], $meta['source'], $adapter);
        } catch (RuntimeException $e) {
            return [[], 'Không kiểm lại được bản kịch bản theo hợp đồng của nó: '.$e->getMessage()];
        }

        if ($evaluation['content_hash'] === null || ! hash_equals($evaluation['content_hash'], (string) ($output['content_hash'] ?? ''))) {
            return [[], 'Nội dung bản kịch bản đã lưu không khớp hash của nó — không dùng được.'];
        }

        return [$evaluation, null];
    }
}
