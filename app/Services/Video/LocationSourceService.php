<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Enums\DesignImageStatus;
use App\Enums\PlanningStageName;
use App\Models\Admin;
use App\Models\Video3DEnvironment;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Repositories\Interfaces\AiPhaseRepositoryInterface;
use App\Repositories\Interfaces\Video3DEnvironmentRepositoryInterface;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Services\Video\Anchor\AnchorReadContext;
use App\Services\Video\ModelSheet\ModelSheetService;
use App\Services\Video\Script\ScriptSourceService;
use App\Video\Llm\JsonAnswer;
use App\Video\Locations\LocationReferencePrompt;
use App\Video\Locations\LocationWorkflow;
use App\Video\Script\ScriptContentHash;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Video\Moto\MotoCharacterPlanner;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoLocationGuide;
use App\Video\Moto\MotoLocationImagePlan;
use App\Video\Moto\MotoLocationLayout;
use App\Video\Moto\MotoLocationPlanner;
use App\Video\Moto\MotoLocations;
use RuntimeException;

final class LocationSourceService
{
    public const TEXT_ENTITY = 'backgrounds_text';

    public const SELECTION_KEY = 'backgrounds_selection';

    /** @var string inside the selection, the standard plate a person chose for each place of several plates (MotoLocationImagePlan::entry), by place. Code metadata only: the image in use for a standard plate stays the one images holds for that plate */
    public const STANDARDS_KEY = 'standards';

    /** @var string inside the selection, the trace of every choice the image plan took back: one record for each plate whose chosen image stopped belonging to the plan when the image of a standard plate, or the standard plate itself, changed — its place, plate, image, artifact, the state it was taken back in, what caused it, the selection version, when and by whom. Code metadata only; the images themselves are never touched */
    public const RELEASED_KEY = 'released';

    /** @var string inside the text entry of the selection, the mechanism the plates of the set in use are rendered under, written when the set is put in use and only for a set held to the shared reference. It lets a step after Phase 5 know, from the selection it has already read, that the chosen images must pass the shared check before they are taken (handedImages()); a set whose plates render on their own has no such key and is read exactly as before */
    public const MECHANISM_KEY = 'mechanism';

    public const TOKEN_VERSION = 'locations-source-token-v6';

    public const SOURCE_MOVED = 'Nguồn của bộ bối cảnh vừa đổi trong lúc kiểm — tải lại trang rồi thử lại.';

    public const STANDARD_MOVED = 'Ảnh chuẩn mà ảnh nền này dựng theo đã đổi so với lúc mở trang — tải lại trang rồi thử lại.';

    public const LAYOUT_NOT_APPROVED = 'Bộ bối cảnh này có mặt bằng — bấm “Duyệt chữ và mặt bằng” trước khi render hoặc chọn ảnh. Nếu vừa duyệt ở một tab khác, tải lại trang.';

    private const LAYOUT_MOVED = 'Bản dựng 3D trên trang khác bản đang lưu — tải lại trang, xem lại mặt bằng rồi duyệt.';

    private const SELECTION_MOVED = 'Bộ bối cảnh đã đổi ở một tab khác — tải lại trang rồi thử lại.';

    /** @var list<string> the statuses of an image a person may choose and, once chosen, a step may go on using: a rendered cell never enters the queue again, and nothing supersedes or rejects a Phase 5 image */
    private const CHOOSABLE = [DesignImageStatus::RENDERED->value, DesignImageStatus::APPROVED->value];

    /** @var list<string> what Phase 5 and the steps after it keep in the metadata of the project: none of it is a source of a background set */
    private const OTHER_STEPS = [
        self::SELECTION_KEY,
        SceneSourceService::SELECTION_KEY,
        ShotSourceService::SELECTION_KEY,
        MotoFilmApprovalService::SELECTION_KEY,
        MotoCharacterReferenceService::SELECTION,
        MotoCharacterReferenceService::CHOICES,
        MotoCharacterPlanner::SCRIPT_OUTFIT_KEY,
        KeyframePromptWriterService::SELECTION,
        KeyframePromptWriterService::EDIT_SELECTION,
        MotoKeyframeSourceService::CHOICES,
        ClipPromptWriterService::SELECTION,
        MotoClipSourceService::INPUTS,
        'moto_reference_selection',
        'moto_reference_decisions',
        'moto_reference_accepted',
    ];

    public function __construct(
        private readonly ScriptEvaluation $evaluation,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly AiPhaseRepositoryInterface $phases,
        private readonly DesignImageStore $imageStore,
        private readonly Video3DEnvironmentRepositoryInterface $environments,
    ) {}

    /** @return array{workflow: string, action: string, adapter: LocationWorkflow, category_id: string, category_slug: string} */
    public function workflowFor(string $projectId): array
    {
        $project = $this->projects->findProjectWithCategory($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $category = $project->article?->category ?? throw new RuntimeException('Dự án không gắn bài viết có chủ đề — Phase 5 không áp dụng.');
        $workflow = (string) (config('video.superyacht.contracts.categories')[$category->slug] ?? '');
        $entry = $workflow === '' ? null : (config('video.locations.workflows')[$workflow] ?? null);

        if (! is_array($entry)) {
            throw new RuntimeException("Chủ đề {$category->slug} chưa hỗ trợ Phase 5 (workflow ".($workflow === '' ? 'chưa cấu hình' : $workflow).').');
        }

        $adapter = app((string) $entry['adapter']);

        if (! $adapter instanceof LocationWorkflow) {
            throw new RuntimeException("Adapter Phase 5 của workflow {$workflow} không hợp lệ.");
        }

        if ($adapter instanceof \App\Video\Moto\ReleaseBound) {
            $adapter->bind($project);
        }

        return ['workflow' => $workflow, 'action' => (string) $entry['action'], 'adapter' => $adapter, 'category_id' => (string) $category->id, 'category_slug' => (string) $category->slug];
    }

    /** @return array{version: int, text: ?array<string, mixed>, images: array<string, array<string, mixed>>, set: ?array<string, mixed>, standards: array<string, array<string, mixed>>} */
    public function selection(string $projectId): array
    {
        return $this->selectionOf($this->projects->findProject($projectId) ?? new VideoProject);
    }

    /**
     * @param  array<string, mixed>  $evaluation  a Phase 5 stage as inspect() or approvedText() read it
     * @param  string  $stageId  that stage
     * @param  array<string, mixed>  $selection  selection()
     * @return ?array<string, array<string, mixed>> MotoLocationImagePlan::places() of the stage with the standard plates the selection holds for it — the places, their plates, the first plate that may render, the plate chosen in its place and so the role of every plate; null for a set whose plates each render on their own (MotoLocations::renderHold says nothing of its format): every format before moto-locations-v4 and every other workflow. A set held to the shared reference that was not planned has no place and so no plate that renders
     */
    public static function imagePlaces(array $evaluation, string $stageId, array $selection): ?array
    {
        $document = is_array($evaluation['document'] ?? null) ? $evaluation['document'] : [];
        $derived = $evaluation['derived'] ?? null;

        if (MotoLocations::renderHold((string) ($document['format'] ?? '')) === null) {
            return null;
        }

        if (isset($evaluation['legacy']) || ! is_array($derived)) {
            return [];
        }

        return MotoLocationImagePlan::places(
            (array) ($document['data'] ?? []),
            array_values(array_map('strval', array_column(array_filter((array) ($derived['images'] ?? []), static fn (array $row): bool => (bool) $row['blocked']), 'id'))),
            (array) ($selection[self::STANDARDS_KEY] ?? []),
            $stageId,
            (string) ($evaluation['content_hash'] ?? ''),
        );
    }

    public function locationStage(string $projectId, string $stageId): ?VideoPlanningStage
    {
        return $this->stages->findSucceededSourceStage($projectId, $stageId, PlanningStageName::LOCATIONS);
    }

    /** @param ?array<string, mixed> $flow workflowFor() when the caller has read it @return array{0: array<string, mixed>, 1: ?string} a Phase 5 stage re-evaluated from its raw answer and pinned contract — under the format its run pinned, whenever the workflow still reads it — a stage of a format it no longer reads as it was checked when it ran, or why it cannot be trusted: a moto format of a later release is not an older one, so it is refused with the formats that are read instead of being shown as one */
    public function inspect(string $projectId, VideoPlanningStage $stage, ?array $flow = null): array
    {
        try {
            $flow ??= $this->workflowFor($projectId);
        } catch (RuntimeException $e) {
            return [[], $e->getMessage()];
        }

        $format = is_array($stage->output_json) ? ($stage->output_json['format'] ?? null) : null;

        $past = is_string($format) && ! in_array($format, $flow['adapter']->formats(), true)
            && ($flow['workflow'] !== MotoContract::WORKFLOW || ! MotoContract::isLaterLocations($format));

        return $past
            ? $this->legacy($stage)
            : $this->evaluate($stage, $flow['adapter']);
    }

    /**
     * @param  array<string, mixed>  $plan  the Phase 5 planner's plan (MotoLocationPlanner::plan()) of a Phase 5 document
     * @param  array<string, mixed>  $config  video.superyacht.locations.reference
     * @return array{composer: string, config_hash: string, images: array<string, array{prompt: string, sha256: string}>, hash: string} the whole prompt of every background of the plan, as the page shows it, the approval stores it and the render sends it. The composer is the one the variant of the plan's version names ('composer'), LocationReferencePrompt::VERSION when it names none: a plan keeps the composer of its planner version, never the newest one, and the configuration hashed is the variant without that key, so a set composed before composers were named keeps its prompts and hash
     */
    public static function prompts(array $plan, array $config): array
    {
        $variant = $config['variants'][(string) ($plan['version'] ?? '')] ?? null;
        $config = is_array($variant) ? $variant : array_diff_key($config, ['variants' => true]);
        $composer = is_string($config['composer'] ?? null) ? $config['composer'] : LocationReferencePrompt::VERSION;
        $config = array_diff_key($config, ['composer' => true]);
        $images = [];

        foreach ((array) $plan['images'] as $row) {
            $prompt = LocationReferencePrompt::compose($row, $config, $composer);
            $images[(string) $row['id']] = ['prompt' => $prompt, 'sha256' => CanonicalJson::hashString($prompt)];
        }

        $set = ['composer' => $composer, 'config_hash' => CanonicalJson::hash($config), 'images' => $images];

        return $set + ['hash' => CanonicalJson::hash($set)];
    }

    /**
     * @param  ?array{stage_id: string, content_hash: string, prompts_hash: string, environment_hash?: ?string}  $shown  the set the page showed, with the group of floor plans it showed as approved; null takes the set in use whatever it is
     * @param  int  $expectedVersion  the version of the selection the page showed, asked only when the set shown is not in use yet
     * @return array{text: array<string, mixed>, state: string, approval: ?array<string, mixed>} the whole check of the set a choice or a render is made on, done before any lock and without writing: approvedText() of the set, the state its sources had when the check began (sourceState()) and, when the set shown is not in use yet or its prompts changed, the approval that puts it in use (prepareTextApproval()). confirmSource() then says under the project lock whether all of it still holds
     *
     * @throws RuntimeException when the set cannot serve
     */
    public function prepareSource(string $projectId, ?array $shown = null, int $expectedVersion = 0): array
    {
        $project = $this->projects->findProject($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $selection = $this->selectionOf($project);

        if ($shown !== null && ! self::holds($selection, $shown)) {
            $prepared = $this->prepareTextApproval($project, $shown, $expectedVersion);

            // A set with floor plans is put in use by approveLayout() alone, never by a render or a choice.
            return MotoLocationLayout::applies($prepared['text']['evaluation']) ? throw new RuntimeException(self::LAYOUT_NOT_APPROVED) : $prepared;
        }

        $state = $this->sourceState($project, (string) ($selection['text']['stage_id'] ?? ''));
        $read = $this->textInUse($projectId, $this->workflowFor($projectId), $selection);
        $text = $read['text'] ?? throw $read['failure'];

        if ($shown !== null && ! hash_equals((string) $text['evaluation']['content_hash'], $shown['content_hash'])) {
            throw new RuntimeException('Trang đang hiển thị một nội dung khác bộ đã lưu — tải lại trang.');
        }

        return ['text' => $text, 'state' => $state, 'approval' => null];
    }

    /**
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string}  $shown  the set the page showed, so that only what was read is put in use
     * @return array{text: array<string, mixed>, state: string, approval: array<string, mixed>} prepareSource() of a set that is not in use yet: text is what approvedText() will answer once the approval is written, and approval what the decision records. Nothing is written
     *
     * @throws RuntimeException when the set may not be put in use
     */
    public function prepareTextApproval(VideoProject $project, array $shown, int $expectedVersion): array
    {
        $projectId = (string) $project->id;
        $flow = $this->workflowFor($projectId);
        $state = $this->sourceState($project, $shown['stage_id']);
        $stage = $this->locationStage($projectId, $shown['stage_id']) ?? throw new RuntimeException('Bộ bối cảnh này không thuộc dự án hoặc chưa chạy thành công.');
        [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        if (! hash_equals((string) $evaluation['content_hash'], $shown['content_hash'])) {
            throw new RuntimeException('Trang đang hiển thị một nội dung khác bộ đã lưu — tải lại trang.');
        }

        $selection = $this->selectionOf($project);

        if ($selection['version'] !== $expectedVersion) {
            throw new RuntimeException(self::SELECTION_MOVED);
        }

        $check = $evaluation['check'];

        if (! MotoCheckRules::usable($check)) {
            throw new RuntimeException($check['verdict'] !== 'PASS' ? 'Bộ bối cảnh chưa đạt kiểm RULE — không render được.' : 'Bộ bối cảnh còn điều kiện chưa đạt để dùng cho bước sau: '.implode('; ', (array) $check['requirements']).' — không render được.');
        }

        if (! in_array($check['status'], ['ok', 'partial'], true)) {
            throw new RuntimeException('Model trả status '.json_encode($check['status']).' — bộ này chỉ để xem.');
        }

        if (($problem = $flow['adapter']->sourceProblem($projectId, $this->source($stage))) !== null) {
            throw new RuntimeException('Nguồn của bộ bối cảnh không còn hợp lệ: '.$problem);
        }

        $plan = (array) $evaluation['derived'];
        $prompts = self::prompts($plan, (array) $flow['adapter']->settings()['reference']);

        if (! hash_equals($prompts['hash'], $shown['prompts_hash'])) {
            throw new RuntimeException('Prompt ghép lại khác prompt trên trang (bộ ghép hoặc cấu hình vừa đổi) — tải lại trang để xem prompt mới.');
        }

        $approval = [
            'shown' => $shown,
            'expected_version' => $expectedVersion,
            'text' => ['stage_id' => (string) $stage->id, 'content_hash' => $evaluation['content_hash'], 'prompts_hash' => $prompts['hash']],
            'mechanism' => MotoLocations::renderHold((string) ($evaluation['document']['format'] ?? '')) === null ? [] : [self::MECHANISM_KEY => MotoLocationImagePlan::MECHANISM],
            'layout' => MotoLocationLayout::applies($evaluation),
            'record' => [
                'content_hash' => $evaluation['content_hash'],
                'contract' => $evaluation['contract'],
                'check_version' => $check['version'],
                'planner_version' => $plan['version'] ?? null,
                'locations' => array_values((array) $plan['locations']),
                'images' => array_values((array) $plan['images']),
                'prompts' => $prompts,
                'unplated' => array_values((array) $plan['unplated']),
                'unresolved' => array_values((array) $plan['unresolved']),
                'conflicts' => array_values((array) $plan['conflicts']),
                'continuity' => array_values((array) $plan['continuity']),
                'script_continuity' => array_values((array) $plan['script_continuity']),
                'planning_revision' => $stage->planning_revision,
            ],
        ];

        return [
            'text' => ['stage' => $stage, 'evaluation' => $evaluation, 'flow' => $flow, 'selection' => self::approvedSelection($selection, $approval, []), 'prompts' => $prompts],
            'state' => $state,
            'approval' => $approval,
        ];
    }

    /**
     * @param  VideoProject  $project  locked by the running transaction
     * @param  array<string, mixed>  $approval  the approval prepareTextApproval() made
     * @param  string  $operationId  the operation that asks for it
     * @return ?string why the approval prepared before the lock may no longer be written: the selection was changed by another act, or the operation already approved a set. confirmSource() has asked before whether the sources are still the ones checked
     */
    public function validatePreparedApproval(VideoProject $project, array $approval, string $operationId): ?string
    {
        if ($this->selectionOf($project)['version'] !== $approval['expected_version']) {
            return self::SELECTION_MOVED;
        }

        if ($approval['layout'] && ! isset($approval['text'][MotoLocationLayout::KEY])) {
            return self::LAYOUT_NOT_APPROVED;
        }

        return $this->decisions->findByOperation((string) $project->id, self::TEXT_ENTITY, $operationId) === null
            ? null
            : 'Mã thao tác này đã dùng cho một lần duyệt khác — tải lại trang.';
    }

    /**
     * @param  VideoProject  $project  locked by the running transaction
     * @param  array<string, mixed>  $approval  the approval validatePreparedApproval() let through
     * @return array<string, mixed> the selection with the set in use: the decision is recorded, the choices made for the same set are kept and those of another set are let go. Nothing is checked again here
     */
    public function applyTextApproval(VideoProject $project, array $approval, string $operationId, ?string $reviewerId): array
    {
        $projectId = (string) $project->id;
        $selection = $this->selectionOf($project);
        $stageId = $approval['text']['stage_id'];
        $decision = $this->decisions->createDecision([
            'project_id' => $projectId,
            'session_id' => null,
            'entity_type' => self::TEXT_ENTITY,
            'entity_id' => $stageId,
            'decision' => 'approved',
            'revision' => 1 + $this->decisions->maxRevisionFor(self::TEXT_ENTITY, $stageId),
            'reviewer_id' => $reviewerId,
            'reason' => null,
            'metadata_json' => [
                'operation_id' => $operationId,
                'operation_payload_hash' => $approval['payload_hash'] ?? hash('sha256', json_encode([$projectId, $stageId, $approval['shown']['content_hash'], $approval['shown']['prompts_hash'], $approval['expected_version']], JSON_THROW_ON_ERROR)),
            ] + $approval['record'] + ['selection_version' => $selection['version'] + 1],
        ]);
        $next = self::approvedSelection($selection, $approval, ['approval_id' => (string) $decision->id, 'approved_at' => now()->toIso8601String()]);
        $this->store($project, $next);

        return $next;
    }

    /**
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string}  $shown  the set the page showed
     * @param  int  $expectedVersion  the version of the selection the page showed
     * @return array{text: array<string, mixed>, state: string, approval: array<string, mixed>, sources: array<string, array<string, mixed>>} prepareTextApproval() of a set with floor plans, with what each of its places is built from (MotoLocationLayout::sources()). Nothing is written, and no image is asked for
     *
     * @throws RuntimeException when the set may not be put in use or has no floor plan
     */
    public function prepareLayout(string $projectId, array $shown, int $expectedVersion): array
    {
        $project = $this->projects->findProject($projectId) ?? throw new RuntimeException('Không tìm thấy dự án.');
        $prepared = $this->prepareTextApproval($project, $shown, $expectedVersion);

        if (! $prepared['approval']['layout']) {
            throw new RuntimeException('Bộ bối cảnh này không có mặt bằng số — cần một lượt tạo địa điểm theo định dạng có mặt bằng.');
        }

        return $prepared + ['sources' => $this->layoutSources($prepared['text']['stage'], $prepared['text']['evaluation'])];
    }

    /**
     * @param  array<string, mixed>  $evaluation  inspect() of the stage, a set with floor plans
     * @return array<string, array<string, mixed>> MotoLocationLayout::sources() of the stage, with the size of the motorcycle its run pinned
     */
    public function layoutSources(VideoPlanningStage $stage, array $evaluation): array
    {
        return MotoLocationLayout::sources($evaluation, PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['context']['subject_size_m'] ?? null);
    }

    /**
     * @param  VideoProject  $project  locked by the running transaction
     * @param  array{text: array<string, mixed>, state: string, approval: array<string, mixed>}  $prepared  prepareLayout()
     * @return ?string why what was prepared before the lock no longer holds: a source or the selection changed since. Short reads only
     */
    public function layoutMoved(VideoProject $project, array $prepared): ?string
    {
        return match (true) {
            $this->selectionOf($project)['version'] !== $prepared['approval']['expected_version'] => self::SELECTION_MOVED,
            ! hash_equals($prepared['state'], $this->sourceState($project, (string) $prepared['text']['stage']->id)) => self::SOURCE_MOVED,
            default => null,
        };
    }

    /**
     * The one act that puts a set with floor plans in use: the text, its prompts and one built environment for every place
     * of it, approved together in one transaction or not at all. Nothing is rendered by it.
     *
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string, environment_hash: string}  $shown  what the page showed: the set, its prompt set and the hash of the group of environments
     * @param  int  $expectedVersion  the version of the selection the page showed
     * @param  array<string, array{id: string, manifest_sha256: string}>  $members  the environment the page showed for each place, by place
     * @param  string  $operationId  a new one for every click; the same one sent again answers what the first one did
     * @return array{0: bool, 1: string} whether the set is in use by this act, reason ok, unchanged when exactly this group already was, or replayed when this operation was already done — then nothing is written and a later approval stays in use; or why not
     */
    public function approveLayout(string $projectId, array $shown, int $expectedVersion, array $members, string $operationId, Admin $actor): array
    {
        if (! Str::isUuid($operationId)) {
            return [false, 'Mã thao tác duyệt không hợp lệ — tải lại trang.'];
        }

        $operationId = Str::lower($operationId);
        ksort($members);
        $payload = CanonicalJson::hash(['act' => 'approve_layout', 'project_id' => $projectId, 'expected_version' => $expectedVersion, 'members' => $members] + $shown);

        // An operation already done is answered before the version is asked about: its own approval raised that version.
        if (($replay = $this->layoutReplay($projectId, $operationId, $payload)) !== null) {
            return $replay;
        }

        try {
            $prepared = $this->prepareLayout($projectId, $shown, $expectedVersion);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            return [false, $e->getMessage()];
        }

        return DB::transaction(function () use ($projectId, $shown, $members, $operationId, $payload, $prepared, $actor): array {
            $project = $this->projects->lockProject($projectId);

            if (Gate::forUser($actor)->denies('update', $project)) {
                return [false, 'Bạn không còn quyền trên dự án này.'];
            }

            if (($replay = $this->layoutReplay($projectId, $operationId, $payload)) !== null) {
                return $replay;
            }

            $environments = $this->environments->lockByIds($projectId, array_column($members, 'id'))->keyBy('location_key');
            $group = MotoLocationLayout::group($environments);

            if (($problem = self::unapprovable($prepared, $members, $environments, $group, $shown['environment_hash'])) !== null) {
                return [false, $problem];
            }

            $approval = ['payload_hash' => $payload, 'shown' => $shown] + $prepared['approval'];
            $approval['text'][MotoLocationLayout::KEY] = $group;
            $approval['record'][MotoLocationLayout::KEY] = $group;
            $before = $this->selectionOf($project)['version'];
            [$text, $reason] = $this->confirmSource($project, ['approval' => $approval] + $prepared, $operationId, (string) $actor->id);

            if ($text === null) {
                return [false, $reason];
            }

            if ($text['selection']['version'] === $before) {
                return [true, 'unchanged'];
            }

            foreach ($environments as $environment) {
                if ($environment->status === Video3DEnvironment::STATUS_READY) {
                    $this->environments->saveLocked($environment, ['status' => Video3DEnvironment::STATUS_APPROVED, 'approved_by' => (string) $actor->id, 'approved_at' => now()]);
                }
            }

            return [true, 'ok'];
        });
    }

    /** @return ?array{0: bool, 1: string} the answer to an approval operation that was already done, null for a new one; the decision in use is not touched */
    private function layoutReplay(string $projectId, string $operationId, string $payload): ?array
    {
        $decision = $this->decisions->findByOperation($projectId, self::TEXT_ENTITY, $operationId);

        return match (true) {
            $decision === null => null,
            hash_equals((string) ($decision->metadata_json['operation_payload_hash'] ?? ''), $payload) => [true, 'replayed'],
            default => [false, 'Mã thao tác này đã dùng cho một lần duyệt khác — tải lại trang.'],
        };
    }

    /**
     * @param  array<string, mixed>  $prepared  prepareLayout()
     * @param  array<string, array{id: string, manifest_sha256: string}>  $members  what the page showed
     * @param  Collection<string, Video3DEnvironment>  $environments  those environments, locked, by place
     * @param  array<string, mixed>  $group  MotoLocationLayout::group() of them
     * @return ?string why the group may not be approved: a place of the set has none or more than one, one is not built, not whole, without the camera of a background of the set or built from another source, or the page showed another
     */
    private static function unapprovable(array $prepared, array $members, Collection $environments, array $group, string $shownHash): ?string
    {
        $places = array_keys($prepared['sources']);

        if (array_keys($members) !== $places || $environments->count() !== count($places)) {
            return 'Mỗi địa điểm của bộ ('.implode(', ', $places).') cần đúng một bản dựng 3D — dựng đủ rồi duyệt.';
        }

        foreach ($prepared['sources'] as $location => $source) {
            $environment = $environments->get($location);

            if ($environment === null || (string) $environment->id !== $members[$location]['id'] || $environment->locations_stage_id !== $prepared['approval']['text']['stage_id']) {
                return self::LAYOUT_MOVED;
            }

            if (! in_array($environment->status, Video3DEnvironment::USABLE, true) || ! $environment->intact(MotoLocationLayout::backgroundsOf($source))) {
                return "Bản dựng 3D của {$location} chưa xong hoặc không còn nguyên vẹn — dựng lại rồi duyệt.";
            }

            if (! hash_equals($source['source_sha256'], (string) $environment->source_sha256)) {
                return "Bản dựng 3D của {$location} dựng từ một nguồn cũ — dựng lại rồi duyệt.";
            }

            if (! hash_equals((string) $environment->manifest_sha256, $members[$location]['manifest_sha256'])) {
                return self::LAYOUT_MOVED;
            }
        }

        return hash_equals($group['hash'], $shownHash) ? null : self::LAYOUT_MOVED;
    }

    /**
     * @param  mixed  $group  the group the selection pins for a set with floor plans
     * @param  array<string, mixed>  $record  what the decision recorded
     * @return Collection<int, Video3DEnvironment> the environments of that group, whole and approved
     *
     * @throws RuntimeException when no group was approved with the set, the selection and the decision name two groups, or an environment of the group is gone or changed
     */
    private function approvedEnvironments(string $projectId, mixed $group, array $record): Collection
    {
        if (! is_array($group) || ! hash_equals((string) ($group['hash'] ?? ''), (string) ($record[MotoLocationLayout::KEY]['hash'] ?? ''))) {
            throw new RuntimeException(self::LAYOUT_NOT_APPROVED);
        }

        $environments = $this->environments->findByIds($projectId, array_column((array) ($group['places'] ?? []), 'environment_id'));
        $problem = MotoLocationLayout::problem($group, $environments);

        return $problem === null ? $environments : throw new RuntimeException($problem);
    }

    /** @param array<string, mixed> $text approvedText() @return ?array<string, mixed> the group of environments in use, null for a set without floor plans */
    private static function layoutOf(array $text): ?array
    {
        return $text['selection']['text'][MotoLocationLayout::KEY] ?? null;
    }

    /**
     * @param  VideoProject  $project  locked by the running transaction
     * @param  array{text: array<string, mixed>, state: string, approval: ?array<string, mixed>}  $prepared  prepareSource()
     * @param  ?string  $operationId  the operation that may put the set in use; null only asks
     * @return array{0: ?array<string, mixed>, 1: string} approvedText() of the set with the selection as it stands under the lock, the set put in use first when it was not; or why the prepared check no longer holds. Short reads only: what the check read has not changed since it began (sourceState()), and the set in use is the one it was made for
     */
    public function confirmSource(VideoProject $project, array $prepared, ?string $operationId = null, ?string $reviewerId = null): array
    {
        $text = $prepared['text'];
        $selection = $this->selectionOf($project);

        if (! hash_equals($prepared['state'], $this->sourceState($project, (string) $text['stage']->id))) {
            return [null, self::SOURCE_MOVED];
        }

        if ($prepared['approval'] === null) {
            return $selection['text'] == $text['selection']['text']
                ? [['selection' => $selection] + $text, 'ok']
                : [null, 'Bộ bối cảnh đang dùng vừa đổi — tải lại trang rồi thử lại.'];
        }

        if (! self::holds($selection, $prepared['approval']['shown'])) {
            $problem = $operationId === null ? self::SELECTION_MOVED : $this->validatePreparedApproval($project, $prepared['approval'], $operationId);

            if ($problem !== null) {
                return [null, $problem];
            }

            $selection = $this->applyTextApproval($project, $prepared['approval'], $operationId, $reviewerId);
        }

        return [['selection' => $selection] + $text, 'ok'];
    }

    /**
     * @param  array<string, mixed>  $selection  selectionOf()
     * @param  array{stage_id: string, prompts_hash: string, environment_hash?: ?string}  $shown
     * @return bool whether the set in use is that set with those prompts and, for a set with floor plans, with that approved group
     */
    private static function holds(array $selection, array $shown): bool
    {
        return ($selection['text']['stage_id'] ?? null) === $shown['stage_id']
            && ($selection['text']['prompts_hash'] ?? null) === $shown['prompts_hash']
            && (string) ($selection['text'][MotoLocationLayout::KEY]['hash'] ?? '') === (string) ($shown['environment_hash'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $selection  the selection before the approval
     * @param  array<string, mixed>  $approval  prepareTextApproval()
     * @param  array{approval_id?: string, approved_at?: string}  $decision  empty while the decision is not written yet
     * @return array<string, mixed> the selection once the set is in use: the images and standard plates chosen for the same set stay, those of another set are let go
     */
    private static function approvedSelection(array $selection, array $approval, array $decision): array
    {
        $sameText = ($selection['text']['stage_id'] ?? null) === $approval['text']['stage_id'];

        return [
            'version' => $selection['version'] + 1,
            'text' => $approval['text'] + $decision + $approval['mechanism'],
            'images' => $sameText ? $selection['images'] : [],
            'set' => null,
            self::STANDARDS_KEY => $sameText ? $selection[self::STANDARDS_KEY] : [],
            self::RELEASED_KEY => $sameText ? $selection[self::RELEASED_KEY] : [],
        ];
    }

    /**
     * @param  VideoProject  $project  as it stands now: freshly read, or locked by the running transaction
     * @param  string  $stageId  the Phase 5 run the check is made on
     * @return string one hash of every stored thing the check of a set reads beside the selection of its images: the project with its metadata, without what Phase 5 and the steps after it keep there, its article, the runs of Phases 1–4 with their stored bodies and the Phase 5 run itself, the last decision on the chosen script, the model sheets with their files and crops, and the phases and schemas of the category. Taken before the check and again under the lock: the same hash means the check would answer the same
     */
    private function sourceState(VideoProject $project, string $stageId): string
    {
        $projectId = (string) $project->id;
        $metadata = array_diff_key((array) $project->metadata_json, array_flip(self::OTHER_STEPS));
        $scriptId = $metadata[ScriptSourceService::SELECTION_KEY]['stage_id'] ?? null;

        return CanonicalJson::hash([
            'project' => $project->only(['article_id', 'title', 'project_type', 'subject_id', 'design_ref', 'design_id']),
            'metadata' => $metadata,
            'runs' => $this->stages->changeSignatureOfStages($projectId, AnchorReadContext::STAGES, [$stageId]),
            'script_decision' => is_string($scriptId) ? $this->decisions->findLatestForEntity(ScriptSourceService::ENTITY_TYPE, $scriptId)?->id : null,
            'model_sheets' => $this->images->changeSignatureOfType($projectId, DesignImageStore::MODEL_SHEET_MASTER_TYPE),
            'model_sheet_files' => $this->artifacts->changeSignatureOfImageType($projectId, DesignImageStore::MODEL_SHEET_MASTER_TYPE, DesignImageStore::MODEL_SHEET_CROP_ROLE),
            'catalogue' => $this->phases->changeSignatureForArticle($project->article_id === null ? null : (string) $project->article_id),
        ]);
    }

    /**
     * @return array{stage: VideoPlanningStage, evaluation: array<string, mixed>, flow: array<string, mixed>, selection: array<string, mixed>, prompts: array<string, mixed>} the set in use with the prompts the code composes for it now (prompts()): the prompt of every background follows the composer and its configuration, never a copy kept from an earlier render. The prompts stored with the decision stay the record of what the page showed when the set was put in use
     *
     * @throws RuntimeException when no background set is in use or it no longer serves
     */
    public function approvedText(string $projectId): array
    {
        $flow = $this->workflowFor($projectId);
        $read = $this->textInUse($projectId, $flow, $this->selection($projectId));

        return $read['text'] ?? throw $read['failure'];
    }

    /**
     * @param  array<string, mixed>  $flow  workflowFor() of the project
     * @param  array<string, mixed>  $selection  selection() of the project
     * @return array{text: ?array<string, mixed>, failure: ?RuntimeException, stage: ?VideoPlanningStage, evaluation: ?array<string, mixed>, source_check: ?array{problem: ?string}, environments: ?Collection<int, Video3DEnvironment>} approvedText() of that selection, or why it no longer serves with what had been read of the set until then
     */
    public function textInUse(string $projectId, array $flow, array $selection): array
    {
        $read = ['text' => null, 'failure' => null, 'stage' => null, 'evaluation' => null, 'source_check' => null, 'environments' => null];

        try {
            $text = $selection['text'] ?? throw new RuntimeException('Chưa có bộ bối cảnh nào đang dùng — bấm Render Plate ở một bộ đạt kiểm để dùng bộ đó.');
            $stage = $this->locationStage($projectId, (string) ($text['stage_id'] ?? '')) ?? throw new RuntimeException('Bộ bối cảnh đang dùng không còn hoặc không thuộc dự án.');
            $read['stage'] = $stage;
            $decision = $this->decisions->findApprovalFor($projectId, $text['approval_id'] ?? null, self::TEXT_ENTITY, $stage->id);

            if ($decision === null) {
                throw new RuntimeException('Quyết định dùng bộ bối cảnh này không hợp lệ.');
            }

            [$evaluation, $problem] = $this->evaluate($stage, $flow['adapter']);

            if ($problem !== null) {
                throw new RuntimeException($problem);
            }

            $read['evaluation'] = $evaluation;

            if (! hash_equals((string) $evaluation['content_hash'], (string) ($text['content_hash'] ?? ''))) {
                throw new RuntimeException('Nội dung bộ bối cảnh không khớp bộ đang dùng.');
            }

            // The next step reads this location set only when every condition it needs still holds — before any paid call.
            MotoCheckRules::requireUsable((array) $evaluation['check'], 'Bộ bối cảnh đang dùng');

            $prompts = (array) ($decision->metadata_json['prompts'] ?? []);

            if (! is_array($prompts['images'] ?? null) || ! hash_equals((string) ($text['prompts_hash'] ?? ''), CanonicalJson::hash(array_diff_key($prompts, ['hash' => true])))) {
                throw new RuntimeException('Prompt đang dùng của bộ bối cảnh không còn nguyên vẹn — tải lại trang rồi bấm Render Plate.');
            }

            if (MotoLocationLayout::applies($evaluation)) {
                $read['environments'] = $this->approvedEnvironments($projectId, $text[MotoLocationLayout::KEY] ?? null, (array) $decision->metadata_json);
            }

            $read['source_check'] = ['problem' => $flow['adapter']->sourceProblem($projectId, $this->source($stage))];

            if ($read['source_check']['problem'] !== null) {
                throw new RuntimeException('Nguồn của bộ bối cảnh đang dùng không còn hợp lệ: '.$read['source_check']['problem']);
            }

            $read['text'] = [
                'stage' => $stage,
                'evaluation' => $evaluation,
                'flow' => $flow,
                'selection' => $selection,
                'prompts' => self::prompts((array) $evaluation['derived'], (array) $flow['adapter']->settings()['reference']),
            ];
        } catch (RuntimeException $e) {
            $read['failure'] = $e;
        }

        return $read;
    }

    /**
     * @param  array{stage_id: string, content_hash: string, artifact_id: string, source_hash: string}  $shown  what the page showed for the background when it was drawn: the set, the artifact in use for the background (an empty string for none) and sourceHash() of its plate
     * @param  ?string  $actorId  who chooses; kept with the trace of every choice this one takes back
     * @return array{0: bool, 1: string} whether the image is now the one in use for its background, reason unchanged when it already was and nothing is written. Each background is chosen on its own: a choice of another background made since the page was drawn does not stop this one, while a choice of this background, or of the standard image it is rendered from, does; every choice is written under the project lock from the selection as it stands then. In a set rendered under the shared reference an image is chosen only while it still belongs to the image plan (referenceOf()): made in the role its plate has now and, for a variant, from the source in use now. Choosing the image of a standard plate takes back the choices of the other plates of that place that were made from another source — their images stay, with their history and cost, and each choice taken back is recorded under released
     */
    public function choose(string $projectId, string $requestId, string $artifactId, array $shown, ?string $actorId = null): array
    {
        try {
            $prepared = $this->prepareSource($projectId);
        } catch (RuntimeException $e) {
            return [false, $e->getMessage()];
        }

        $text = $prepared['text'];

        if ((string) $text['stage']->id !== $shown['stage_id'] || ! hash_equals((string) $text['evaluation']['content_hash'], $shown['content_hash'])) {
            return [false, 'Trang đang hiển thị một bộ khác bộ bối cảnh đang dùng — tải lại trang.'];
        }

        $request = $this->request($text, $requestId);

        if ($request === null) {
            return [false, "Bộ bối cảnh đang dùng không có bối cảnh {$requestId}."];
        }

        if ($request['blocked']) {
            return [false, "Bối cảnh {$requestId} còn xung đột kịch bản / thiết kế chưa giải quyết — không duyệt ảnh."];
        }

        $artifact = $this->artifacts->findOwnedArtifact($projectId, $artifactId);
        $image = $artifact === null ? null : $this->images->findForProjectOfType($projectId, DesignImageStore::LOCATION_REFERENCE_TYPE, $artifact->design_image_id);

        if (($problem = $this->imageProblem($projectId, (string) $text['stage']->id, $requestId, $image, $artifact, null, self::layoutOf($text))) !== null) {
            return [false, Str::ucfirst($problem).'.'];
        }

        $spec = (array) $image->prompt_spec_json;

        if (($spec['prompt_sha256'] ?? null) !== ($text['prompts']['images'][$requestId]['sha256'] ?? null)) {
            return [false, "Ảnh này render từ prompt cũ của {$requestId} — bấm Render Plate để render với prompt hiện tại."];
        }

        if (($problem = self::fileProblem($artifact, (string) $artifact->sha256) ?? $this->referenceOf($text, $requestId, $spec)['problem']) !== null) {
            return [false, $problem];
        }

        return DB::transaction(function () use ($projectId, $requestId, $artifact, $image, $spec, $shown, $actorId, $prepared): array {
            $project = $this->projects->lockProject($projectId);
            $storedImage = $this->images->lockForProjectOfType($projectId, DesignImageStore::LOCATION_REFERENCE_TYPE, (string) $image->id);
            $storedArtifact = $this->artifacts->findOwnedArtifact($projectId, (string) $artifact->id);
            [$text, $reason] = $this->confirmSource($project, $prepared);

            if ($text === null) {
                return [false, $reason];
            }

            if (($problem = $this->imageProblem($projectId, (string) $text['stage']->id, $requestId, $storedImage, $storedArtifact, null, self::layoutOf($text))) !== null) {
                return [false, Str::ucfirst($problem).'.'];
            }

            if (self::storedAs($storedImage, $storedArtifact) !== self::storedAs($image, $artifact)) {
                return [false, "Ảnh này của {$requestId} vừa đổi trong lúc chọn — tải lại trang rồi chọn lại."];
            }

            $selection = $text['selection'];
            $current = (array) ($selection['images'][$requestId] ?? []);
            $pick = ['image_id' => (string) $image->id, 'artifact_id' => (string) $artifact->id, 'sha256' => (string) $artifact->sha256, 'prompt_sha256' => (string) $spec['prompt_sha256']];

            if (array_intersect_key($current, $pick) == $pick) {
                return [true, 'unchanged'];
            }

            if ((string) ($current['artifact_id'] ?? '') !== $shown['artifact_id']) {
                return [false, "Ảnh đang dùng của {$requestId} vừa được đổi ở một tab khác — tải lại trang rồi chọn lại."];
            }

            if (! hash_equals(self::sourceHash($this->referenceOf($text, $requestId, null, false)), $shown['source_hash'])) {
                return [false, self::STANDARD_MOVED];
            }

            $reference = $this->referenceOf($text, $requestId, $spec, false);

            if ($reference['problem'] !== null) {
                return [false, $reference['problem']];
            }

            $images = $selection['images'];
            $images[$requestId] = $pick + ['chosen_at' => now()->toIso8601String()];
            $next = ['version' => $selection['version'] + 1, 'images' => $images, 'set' => null] + $selection;

            if ($reference['role'] === MotoLocationImagePlan::STANDARD) {
                $released = $this->unfit(['selection' => $next] + $text, (string) $reference['location']);
                $next[self::RELEASED_KEY] = self::releasedWith($selection, $released, (string) $reference['location'], 'standard_image', $next['version'], $actorId);
                $next['images'] = array_diff_key($images, $released);
            }

            $this->store($project, $next);

            return [true, 'ok'];
        });
    }

    /**
     * @param  string  $stageId  the set in use
     * @param  string  $plate  a background of that set
     * @param  ?array<string, mixed>  $pick  what the selection holds for that background, whenever the image is asked about as the one already chosen; null only for an image a person is choosing now
     * @param  ?array<string, mixed>  $layout  the group of environments in use (layoutOf()): an image of a set with floor plans stands for its background only while the background it was rendered for is still the one in use (MotoLocationLayout::matchesBackgroundPin())
     * @return ?string why a stored image and its artifact may not stand for that background, the one check asked when an image is chosen, when it is the source of a variant and when it is handed on: the two no longer belong together, to the project, to the set or to the background, the image no longer stores what its identity was taken from or is not a finished render (CHOOSABLE), or the hashes of the artifact and of the prompt are not the ones pinned when it was chosen — a pinned hash that is missing or empty never matches. Nothing is read here: the file itself is asked about by fileCheck()
     */
    private function imageProblem(string $projectId, string $stageId, string $plate, ?VideoDesignImage $image, ?VideoArtifact $artifact, ?array $pick = null, ?array $layout = null): ?string
    {
        $spec = (array) $image?->prompt_spec_json;

        return match (true) {
            $image === null || $artifact === null
                || (string) $image->project_id !== $projectId || (string) $artifact->project_id !== $projectId
                || $image->image_type !== DesignImageStore::LOCATION_REFERENCE_TYPE || (string) $artifact->design_image_id !== (string) $image->id
                || ($spec['locations_stage_id'] ?? null) !== $stageId || ($spec['request_id'] ?? null) !== $plate => 'ảnh này không thuộc bối cảnh hoặc bộ bối cảnh đang dùng',
            ! $this->imageStore->locationIdentityMatches($image) => 'thông tin ô ảnh không còn khớp với cấu hình render ban đầu — render lại',
            ! in_array($image->status, self::CHOOSABLE, true) => 'ảnh này chưa render xong hoặc không còn dùng được',
            $layout !== null && ! MotoLocationLayout::matchesBackgroundPin((array) ($spec[MotoLocationLayout::KEY] ?? []), MotoLocationLayout::pinOf($layout, $plate) ?? []) => 'mặt bằng 3D của bối cảnh đã đổi sau khi render ảnh này — cần kiểm lại',
            $pick === null => null,
            ($pick['sha256'] ?? '') === '' || $pick['sha256'] !== $artifact->sha256 => 'hash ảnh không khớp ảnh đã duyệt',
            ($pick['prompt_sha256'] ?? '') === '' || $pick['prompt_sha256'] !== ($spec['prompt_sha256'] ?? null) => 'prompt của ô ảnh không khớp ảnh đã duyệt',
            default => null,
        };
    }

    /** @return array<string, mixed> what the check of a choice read of the image and its artifact: anything of it changed before the lock means the check was made on something else */
    private static function storedAs(VideoDesignImage $image, VideoArtifact $artifact): array
    {
        return $image->only(['prompt_sha256', 'prompt_spec_json']) + $artifact->only(['design_image_id', 'sha256', 'storage_disk', 'storage_path']);
    }

    /**
     * @param  string  $location  a place of the set
     * @param  string  $plate  the plate of that place to render first and to render the others from
     * @param  int  $expectedVersion  the version of the selection the page showed
     * @param  ?string  $actorId  who chooses
     * @param  array{stage_id: string, content_hash: string, prompts_hash: string}  $shown  the set the page showed and the prompt set it showed for it. A set that is not in use yet, or whose prompts changed, is put in use with exactly these prompts in the same act, as a render does — both or neither: when either is refused nothing is written
     * @param  string  $operationId  the operation of the page, for putting the set in use
     * @return array{0: bool, 1: string, 2: list<string>} whether the plate is the standard plate of its place now, the reason — ok, unchanged when it already was, or why not — and the plates of the place whose chosen image was taken back. Only a place of several plates is chosen for; the plate must be one of the place and held by no conflict. The choice stores the image plan alone: it chooses no artifact and never stands in for the approval of the content. Changing the standard of a place is the same act: every image of the place stays, and a choice is kept only where the image was made in the role its plate has under the new plan and from the source in use under it — so an image made from the old standard is never the source of the new one; each choice taken back is recorded under released
     */
    public function chooseStandard(string $projectId, string $location, string $plate, int $expectedVersion, ?string $actorId, array $shown, string $operationId): array
    {
        if (! Str::isUuid($operationId)) {
            return [false, 'Mã thao tác duyệt không hợp lệ — tải lại trang.', []];
        }

        try {
            $prepared = $this->prepareSource($projectId, $shown, $expectedVersion);
        } catch (RuntimeException $e) {
            return [false, $e->getMessage(), []];
        }

        DB::beginTransaction();

        try {
            $project = $this->projects->lockProject($projectId);
            [$text, $reason] = $this->selectionOf($project)['version'] === $expectedVersion
                ? $this->confirmSource($project, $prepared, Str::lower($operationId), $actorId)
                : [null, self::SELECTION_MOVED];
            $answer = $text === null ? [false, $reason, []] : $this->standardChoice($project, $text, $location, $plate, $actorId);
            $answer[0] ? DB::commit() : DB::rollBack();

            return $answer;
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * @param  VideoProject  $project  locked by the running transaction
     * @param  array<string, mixed>  $text  confirmSource()
     * @return array{0: bool, 1: string, 2: list<string>} chooseStandard(), inside the transaction that keeps putting the set in use and storing the choice one act
     */
    private function standardChoice(VideoProject $project, array $text, string $location, string $plate, ?string $actorId): array
    {
        $selection = $text['selection'];
        $stageId = (string) $text['stage']->id;
        $places = self::imagePlaces($text['evaluation'], $stageId, $selection);

        if ($places === null) {
            return [false, 'Bộ bối cảnh đang dùng dựng riêng từng ảnh nền — không có ảnh chuẩn của địa điểm để chọn.', []];
        }

        $place = $places[$location] ?? null;

        if ($place === null) {
            return [false, "Bộ bối cảnh đang dùng không có địa điểm {$location}.", []];
        }

        if (! in_array($plate, $place['plates'], true)) {
            return [false, "Ảnh nền {$plate} không thuộc địa điểm {$location}.", []];
        }

        if ($place['single']) {
            return [false, "Địa điểm {$location} chỉ có một ảnh nền — {$place['standard']} là ảnh chuẩn theo mặc định, không cần chọn.", []];
        }

        if (! collect($place['candidates'])->firstWhere('plate', $plate)['eligible']) {
            return [false, "Ảnh nền {$plate} còn xung đột kịch bản / thiết kế chưa giải quyết — không chọn làm ảnh chuẩn.", []];
        }

        if ($place['standard'] === $plate) {
            return [true, 'unchanged', []];
        }

        $version = $selection['version'] + 1;
        $standards = [$location => MotoLocationImagePlan::entry($stageId, (string) $text['evaluation']['content_hash'], $location, $plate, $version, $actorId, now()->toIso8601String())] + $selection[self::STANDARDS_KEY];
        $next = ['version' => $version, self::STANDARDS_KEY => $standards, 'set' => null] + $selection;
        $released = $this->unfit(['selection' => $next] + $text, $location);
        $next[self::RELEASED_KEY] = self::releasedWith($selection, $released, $location, 'standard_plate', $version, $actorId);
        $next['images'] = array_diff_key($selection['images'], $released);
        $this->store($project, $next);

        return [true, 'ok', array_keys($released)];
    }

    /**
     * @param  array<string, mixed>  $selection  the selection as it stood before the choices were taken back
     * @param  array<string, string>  $released  unfit(): the plates whose choice is taken back, each with the state it was found in
     * @param  string  $cause  standard_image when another image was chosen for the standard plate of the place, standard_plate when another plate became its standard
     * @param  int  $version  the version of the selection that no longer holds those choices
     * @return list<array{location: string, plate: string, image_id: ?string, artifact_id: ?string, state: string, cause: string, selection_version: int, at: string, by: ?string}> the trace of every choice taken back so far with these added, oldest first
     */
    private static function releasedWith(array $selection, array $released, string $location, string $cause, int $version, ?string $actorId): array
    {
        $trace = array_values((array) $selection[self::RELEASED_KEY]);

        foreach ($released as $plate => $state) {
            $pick = (array) ($selection['images'][$plate] ?? []);
            $trace[] = [
                'location' => $location,
                'plate' => (string) $plate,
                'image_id' => $pick['image_id'] ?? null,
                'artifact_id' => $pick['artifact_id'] ?? null,
                'state' => $state,
                'cause' => $cause,
                'selection_version' => $version,
                'at' => now()->toIso8601String(),
                'by' => $actorId,
            ];
        }

        return $trace;
    }

    /**
     * @param  array<string, mixed>  $text  approvedText()
     * @param  string  $plate  a plate of the set in use
     * @param  ?array<string, mixed>  $spec  the stored spec of an image of that plate; null when a new request is asked for
     * @param  bool  $bytes  the file of the standard image is read and hashed; false only where a page is drawn, which asks no more than whether the file is there
     * @return array{mechanism: ?string, location: ?string, plate: string, role: ?string, standard_plate: ?string, basis: ?string, choice_version: ?int, source: ?array<string, mixed>, state: string, problem: ?string, brief: ?string} the one check of the shared reference, asked before a request is made, before a cell is sent again, before a queued job calls the provider, before an image is chosen and before a set is handed on (MotoLocationImagePlan::verdict). The role comes from the plan, never from the caller. For a variant the source is the image chosen now for the standard plate of its place: of this project, this stage, that plate and place, made as a standard from the prompt in use, with its file present and its SHA-256 unchanged. A set that is not rendered under the mechanism answers independent with no problem
     */
    public function referenceOf(array $text, string $plate, ?array $spec = null, bool $bytes = true): array
    {
        $places = self::imagePlaces($text['evaluation'], (string) $text['stage']->id, $text['selection']);

        return $places === null ? MotoLocationImagePlan::independent($plate) : $this->judge($text, $places, $plate, $spec, self::fileCheck($bytes));
    }

    /**
     * @param  array<string, mixed>  $verdict  referenceOf() of a plate asked without the spec of an image
     * @return string the hash of what the plate is rendered from directly: its role, the standard plate of its place and the artifact in use for that plate. The page sends it back, so that a render or a choice made on a page drawn before the standard image changed is told apart; the choices of unrelated plates never change it
     */
    public static function sourceHash(array $verdict): string
    {
        return CanonicalJson::hash([
            'role' => $verdict['role'],
            'standard_plate' => $verdict['standard_plate'],
            'artifact_id' => $verdict['source']['artifact_id'] ?? null,
            'sha256' => $verdict['source']['sha256'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $text  approvedText() of a set held to the shared reference
     * @param  array<string, array<string, mixed>>  $places  imagePlaces() of that set
     * @param  ?array<string, mixed>  $spec  the stored spec of an image of the plate; null when a new request is asked for
     * @param  \Closure(VideoArtifact, string): ?string  $file  fileCheck()
     * @param  array<string, array<string, mixed>>  $standards  the standard source of every place asked about so far, by place: read once for all the plates of a place, and kept for the caller
     * @param  ?Collection<string, VideoDesignImage>  $images  images already read by their ids
     * @param  ?Collection<string, VideoArtifact>  $artifacts  artifacts already read by their ids
     * @return array<string, mixed> MotoLocationImagePlan::verdict() of the plate: the one judgement behind every gate, whether it is asked for one plate (referenceOf()) or for a whole set (manifest(), imagePlan()). A plate no place of the plan lists keeps the hold of its set
     */
    private function judge(array $text, array $places, string $plate, ?array $spec, \Closure $file, array &$standards = [], ?Collection $images = null, ?Collection $artifacts = null): array
    {
        $place = MotoLocationImagePlan::placeOf($places, $plate);

        if ($place === null) {
            return MotoLocationImagePlan::unplaced($plate, (string) MotoLocations::renderHold((string) ($text['evaluation']['document']['format'] ?? '')));
        }

        if (MotoLocationImagePlan::role($place, $plate) === MotoLocationImagePlan::VARIANT) {
            $standards[$place['location']] ??= $this->standardSource($text, $place, $file, $images, $artifacts);
        }

        $verdict = MotoLocationImagePlan::verdict($place, $plate, $standards[$place['location']] ?? null, $spec);

        return $spec === null || $verdict['problem'] !== null || ! MotoLocationGuide::used($spec) ? $verdict : $this->guided($verdict, $text, $plate, $spec, $file, $artifacts);
    }

    /**
     * @param  array<string, mixed>  $verdict  the verdict of an image made in the two image trial, whose standard image is still the one in use
     * @param  ?Collection<string, VideoArtifact>  $artifacts  artifacts already read by their ids, the stills of the images with them (guideIds())
     * @return array<string, mixed> the same verdict once the second image is checked too: the still must be of the environment and the camera in use for the background, and its file must be the one that was sent
     */
    private function guided(array $verdict, array $text, string $plate, array $spec, \Closure $file, ?Collection $artifacts): array
    {
        $guide = $spec['sources'][1] ?? null;
        $stop = static fn (string $state, string $problem, string $brief): array => ['source' => null, 'state' => $state, 'problem' => $problem, 'brief' => $brief] + $verdict;

        if (($moved = MotoLocationGuide::boundProblem($guide, $plate, MotoLocationLayout::pinOf(self::layoutOf($text), $plate))) !== null) {
            return $stop(MotoLocationImagePlan::SOURCE_CHANGED, $moved, 'ảnh đã duyệt dựng theo ảnh góc máy 3D không còn dùng — render lại');
        }

        $artifact = ($artifacts ?? $this->artifactsOf((string) $text['stage']->project_id, [$guide['artifact_id'] ?? null]))->get((string) ($guide['artifact_id'] ?? ''));
        $missing = $artifact === null || $artifact->role !== MotoLocationGuide::ROLE || (string) $artifact->sha256 !== ($guide['sha256'] ?? null) ? 'ảnh góc máy 3D không còn' : $file($artifact, (string) $artifact->sha256);

        return $missing === null ? $verdict : $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh góc máy 3D của {$plate}: {$missing} — tạo lại ảnh góc máy rồi render lại.", 'ảnh góc máy 3D không dùng được');
    }

    /** @param Collection<string, VideoDesignImage> $images @return list<string> the stills the images of the two image trial were made with, read together with the chosen images */
    private static function guideIds(Collection $images): array
    {
        return $images->map(static fn (VideoDesignImage $image): ?string => MotoLocationGuide::used((array) $image->prompt_spec_json) ? ($image->prompt_spec_json['sources'][1]['artifact_id'] ?? null) : null)->filter()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $text  approvedText() of a set with floor plans
     * @return ?array<string, mixed> the still of the camera in use for a background as the second source of a render (MotoLocationGuide::source()), null while none was drawn from this environment and camera
     *
     * @throws RuntimeException when the stored still may not be sent
     */
    public function cameraGuide(array $text, string $plate): ?array
    {
        $pin = MotoLocationLayout::pinOf(self::layoutOf($text), $plate);
        $artifact = $pin === null || MotoLocationGuide::unsupported($plate, $pin) !== null ? null : $this->artifacts->findCameraGuide((string) $text['stage']->project_id, MotoLocationGuide::ROLE, MotoLocationGuide::binding($plate, $pin));

        if ($artifact === null) {
            return null;
        }

        $problem = MotoLocationGuide::fileProblem((array) config('video.moto.locations.shared_reference.guide'), $artifact->only(['mime_type', 'file_size', 'width', 'height']), (string) ($artifact->metadata_json['plate'] ?? ''))
            ?? self::fileProblem($artifact, (string) $artifact->sha256);

        return $problem === null ? MotoLocationGuide::source($plate, $pin, (string) $artifact->id, (string) $artifact->sha256) : throw new RuntimeException("Ảnh góc máy 3D của {$plate}: {$problem} — tạo lại ảnh góc máy.");
    }

    /**
     * @param  array<string, mixed>  $text  approvedText(); or, for a set on screen that is not in use, the same keys it reads — stage, evaluation, selection (with no chosen image) and prompts.images
     * @return array{mechanism: ?string, selection_version: int, places: list<array<string, mixed>>, images: array<string, array<string, mixed>>} the image plan of a set as a page shows it, read without opening an image file and with two queries however many plates there are. Each place: its plates, the first of them that may render, the plate a person chose in its place with who chose and when, the standard plate and why it is the standard, the artifact in use as the reference, and its state — no_standard_plate, no_standard_image, source_unusable or ready. Each plate (rows): its role, the capability and the sources its request needs, whether it may be rendered now and why not, the image chosen for it and whether that image still belongs to the plan, and — while it has no chosen image — the last choice the plan took back from it (released). images: for every image of the set, its role, the source it was really made from and whether it still belongs to the plan — source_changed for an image made from a standard that is no longer in use. mechanism null: every plate renders on its own
     */
    public function imagePlan(array $text): array
    {
        $stageId = (string) $text['stage']->id;
        $projectId = (string) $text['stage']->project_id;
        $places = self::imagePlaces($text['evaluation'], $stageId, $text['selection']);
        $plan = ['mechanism' => $places === null ? null : MotoLocationImagePlan::MECHANISM, 'selection_version' => (int) $text['selection']['version'], 'places' => [], 'images' => []];

        if ($places === null) {
            return $plan;
        }

        $chosen = (array) $text['selection']['images'];
        $cells = $this->images->findLocationImagesForStages($projectId, [$stageId])->keyBy('id');
        $artifacts = $this->artifactsOf($projectId, [...array_column($chosen, 'artifact_id'), ...self::guideIds($cells)]);
        $requests = array_column((array) $text['evaluation']['derived']['images'], null, 'id');
        $takenBack = array_column(array_filter((array) ($text['selection'][self::RELEASED_KEY] ?? []), 'is_array'), null, 'plate');
        $found = self::fileCheck(false);
        $standards = [];

        foreach ($places as $location => $place) {
            $standard = $place['standard'] === null ? null : $this->standardSource($text, $place, $found, $cells, $artifacts);
            $standards[$location] = $standard;
            $rows = [];

            foreach ($place['plates'] as $plate) {
                $verdict = $this->judge($text, $places, $plate, null, $found, $standards, $cells, $artifacts);
                $pick = is_array($chosen[$plate] ?? null) ? $chosen[$plate] : null;
                $held = $pick === null ? null : $this->judge($text, $places, $plate, (array) ($cells->get((string) ($pick['image_id'] ?? ''))?->prompt_spec_json ?? []), $found, $standards, $cells, $artifacts);
                $own = (bool) ($requests[$plate]['blocked'] ?? true) ? "Bối cảnh {$plate} còn xung đột kịch bản / thiết kế chưa giải quyết — không render." : null;
                $rows[$plate] = [
                    'plate' => $plate,
                    'role' => $verdict['role'],
                    'capability' => $verdict['role'] === null ? null : MotoLocationImagePlan::CAPABILITY[$verdict['role']],
                    'sources' => $verdict['role'] === null ? null : MotoLocationImagePlan::SOURCES[$verdict['role']],
                    'source' => $verdict['source'],
                    'source_hash' => self::sourceHash($verdict),
                    'state' => $verdict['state'],
                    'can_render' => $own === null && $verdict['problem'] === null,
                    'reason' => $own ?? $verdict['problem'],
                    'plan_problem' => $verdict['problem'],
                    'chosen' => $pick,
                    'chosen_state' => $held['state'] ?? null,
                    'chosen_problem' => $held['problem'] ?? null,
                    'released' => $pick === null ? ($takenBack[$plate] ?? null) : null,
                ];
            }

            $plan['places'][] = [
                'location' => $location,
                'name' => $place['name'],
                'plates' => $place['plates'],
                'single' => $place['single'],
                'first' => $place['first'],
                'candidates' => $place['candidates'],
                'choice' => $place['choice'] === null ? null : array_intersect_key($place['choice'], array_flip(['plate', 'selection_version', 'chosen_by', 'chosen_at'])),
                'standard_plate' => $place['standard'],
                'basis' => $place['basis'],
                'standard' => $standard === null || $standard['source'] === null ? null : $standard['source'] + ['chosen_at' => $chosen[$place['standard']]['chosen_at'] ?? null],
                'state' => match (true) {
                    $standard === null => MotoLocationImagePlan::NO_STANDARD_PLATE,
                    $standard['problem'] !== null => $standard['state'],
                    default => MotoLocationImagePlan::READY,
                },
                'problem' => $standard === null ? MotoLocationImagePlan::verdict($place, $place['plates'][0], null)['problem'] : $standard['problem'],
                'rows' => $rows,
            ];
        }

        foreach ($cells as $cell) {
            $spec = (array) $cell->prompt_spec_json;
            $plate = (string) ($spec['request_id'] ?? '');
            $verdict = $this->judge($text, $places, $plate, $spec, $found, $standards, $cells, $artifacts);
            $plan['images'][(string) $cell->id] = [
                'plate' => $plate,
                'role' => $spec['reference']['role'] ?? null,
                'standard_plate' => $spec['reference']['standard_plate'] ?? null,
                'source' => is_array($spec['sources'][0] ?? null) ? array_intersect_key($spec['sources'][0], array_flip(['plate', 'candidate_id', 'artifact_id', 'sha256'])) : null,
                'state' => $verdict['state'],
                'current' => $verdict['problem'] === null,
                'problem' => $verdict['problem'],
            ];
        }

        return $plan;
    }

    /**
     * @param  ?array<string, mixed>  $selection  selection() of the project when the caller has already read it; null reads it
     * @return array<string, array<string, mixed>> the chosen images of the set in use that a step after Phase 5 may take, by background: the one view the shot step, the keyframe step and the probe read the selection through. A chosen image that is no longer the one that was chosen (imageProblem()) is handed by no set. Beside that, a set whose plates render on their own is handed as it is chosen — the images of the selection, read with two queries by id list and without opening a file. A set put in use under the shared reference (MECHANISM_KEY) is handed only what still belongs to its image plan, by the same judgement every Phase 5 gate asks (judge()): the image of a standard plate while it was made as that standard, the image of a variant only while it was made from the artifact chosen for its standard now and that artifact can still serve — so a variant whose standard file is gone, holds other bytes than the ones chosen, or whose standard prompt is out of date is not taken although its choice stays. The set is read once (approvedText()), the chosen images and artifacts by id list; the file of a standard image is read and hashed only where a chosen variant depends on it, once for the whole call however many variants the place has, and no other file is opened. When the set in use cannot be read, nothing of it is handed
     */
    public function handedImages(string $projectId, ?array $selection = null): array
    {
        $selection ??= $this->selection($projectId);

        if (array_filter((array) ($selection['images'] ?? []), 'is_array') === []) {
            return [];
        }

        $text = null;
        $places = null;

        if (($selection['text'][self::MECHANISM_KEY] ?? null) === MotoLocationImagePlan::MECHANISM) {
            try {
                $text = $this->approvedText($projectId);
            } catch (RuntimeException) {
                return [];
            }

            $selection = $text['selection'];
            $places = self::imagePlaces($text['evaluation'], (string) $text['stage']->id, $selection);
        }

        $stageId = (string) ($selection['text']['stage_id'] ?? '');
        $picks = array_filter((array) $selection['images'], 'is_array');
        $rows = $this->imagesOf($projectId, array_column($picks, 'image_id'));
        $artifacts = $this->artifactsOf($projectId, [...array_column($picks, 'artifact_id'), ...self::guideIds($rows)]);
        $read = self::fileCheck(true);
        $standards = [];

        return array_filter($picks, function (array $pick, string|int $plate) use ($projectId, $stageId, $text, $places, $rows, $artifacts, $read, &$standards): bool {
            $image = $rows->get((string) ($pick['image_id'] ?? ''));

            return $this->imageProblem($projectId, $stageId, (string) $plate, $image, $artifacts->get((string) ($pick['artifact_id'] ?? '')), $pick, $text === null ? null : self::layoutOf($text)) === null
                && ($places === null || $this->judge($text, $places, (string) $plate, (array) $image->prompt_spec_json, $read, $standards, $rows, $artifacts)['problem'] === null);
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string, mixed>  $text  approvedText()
     * @param  bool  $bytes  every chosen file is read and its SHA-256 compared, as a hand-off needs; false, for drawing a page, only asks whether each file is there — a page then tells a missing file and never opens an image, so bytes that changed under an unchanged row are told where something is really used: a render, a choice, approvedSource() and handedImages()
     * @return list<array{request: array<string, mixed>, prompt: string, chosen: ?array<string, mixed>, problem: ?string, reference?: array<string, mixed>}> every background of the set in use with its approved prompt, what is chosen for it and why it is not ready yet. The chosen artifacts and the images they belong to are read once by their ids, never one background at a time, and a chosen image must still be the one that was chosen (imageProblem()). In a set rendered under the shared reference a chosen image with a valid file is still not ready when it no longer belongs to the image plan (referenceOf()): each row then also tells, under reference, the role of its plate, the standard plate of its place, the source the chosen image was really made from and whether it fits the plan as it stands
     */
    public function manifest(array $text, bool $bytes = true): array
    {
        $plan = (array) $text['evaluation']['derived'];
        $chosen = (array) $text['selection']['images'];
        $projectId = (string) $text['stage']->project_id;
        $places = self::imagePlaces($text['evaluation'], (string) $text['stage']->id, $text['selection']);
        $images = $this->imagesOf($projectId, array_column($chosen, 'image_id'));
        $artifacts = $this->artifactsOf($projectId, [...array_column($chosen, 'artifact_id'), ...self::guideIds($images)]);
        $file = self::fileCheck($bytes);
        $standards = [];
        $rows = [];

        foreach ((array) $plan['images'] as $request) {
            $id = (string) $request['id'];
            $approved = $text['prompts']['images'][$id] ?? null;
            $pick = $chosen[$id] ?? null;
            $problem = null;

            if ($request['blocked']) {
                $problem = 'còn xung đột kịch bản / thiết kế chưa giải quyết';
            } elseif ($pick === null) {
                $problem = 'chưa duyệt ảnh';
            } elseif (($pick['prompt_sha256'] ?? null) !== ($approved['sha256'] ?? null)) {
                $problem = 'ảnh đã duyệt render từ prompt cũ — render lại';
            } else {
                $artifact = $artifacts->get((string) ($pick['artifact_id'] ?? ''));
                $problem = $artifact === null
                    ? 'ảnh đã chọn không còn'
                    : $this->imageProblem($projectId, (string) $text['stage']->id, $id, $images->get((string) ($pick['image_id'] ?? '')), $artifact, $pick, self::layoutOf($text)) ?? $file($artifact, (string) ($pick['sha256'] ?? ''));
            }

            $row = ['request' => $request, 'prompt' => (string) ($approved['prompt'] ?? ''), 'chosen' => $pick, 'problem' => $problem];

            if ($places !== null) {
                $spec = $pick === null ? null : (array) ($images->get((string) ($pick['image_id'] ?? ''))?->prompt_spec_json ?? []);
                $verdict = $this->judge($text, $places, $id, $spec, $file, $standards, $images, $artifacts);

                if ($pick !== null && $verdict['problem'] !== null) {
                    $row['problem'] = $problem ?? ($verdict['state'] === MotoLocationImagePlan::SOURCE_UNUSABLE ? $verdict['brief'].' — '.rtrim((string) $verdict['problem'], '.') : $verdict['brief']);
                }

                $row['reference'] = [
                    'mechanism' => MotoLocationImagePlan::MECHANISM,
                    'role' => $verdict['role'],
                    'location' => $verdict['location'],
                    'standard_plate' => $verdict['standard_plate'],
                    'source' => is_array($spec['sources'][0] ?? null) ? array_intersect_key($spec['sources'][0], array_flip(['plate', 'candidate_id', 'artifact_id', 'sha256'])) : null,
                    'state' => $verdict['state'],
                    'current' => $pick !== null && $verdict['problem'] === null,
                ];
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array{stage_id: string, locations: list<array<string, mixed>>, document: array<string, mixed>, plan: array<string, mixed>, manifest: list<array<string, mixed>>, unplated: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, continuity: list<array<string, mixed>>, script_continuity: list<array<string, mixed>>, review: array{vision: string, manual_review: string, semantic_review: string}, token: array<string, mixed>} the set the shot step takes, once every background of the set in use has an approved image rendered from its pinned prompt and nothing stays unresolved
     *
     * @throws RuntimeException while a background has no approved image, a use is unresolved or a conflict is open
     */
    public function approvedSource(string $projectId): array
    {
        return ModelSheetService::sourceOnce(self::class, $projectId, fn (): array => $this->readApprovedSource($projectId));
    }

    /**
     * The set in use as its run and the choice of every plate stored it, for a page that only shows it: nothing is derived again and
     * no file is read. A step that plans, approves, exports or sends reads approvedSource().
     *
     * @return array{locations: list<array<string, mixed>>, manifest: list<array{background: string, image_id: mixed, artifact_id: mixed, sha256: mixed}>, token: array{source_fingerprint: string}}
     *
     * @throws RuntimeException when no set is in use, its run is gone or its content is not the one in use
     */
    public function storedSource(string $projectId): array
    {
        $selection = $this->selection($projectId);
        $text = $selection['text'] ?? throw new RuntimeException('Chưa có bộ bối cảnh nào đang dùng — bấm Render Plate ở một bộ đạt kiểm để dùng bộ đó.');
        $stage = $this->stages->findSucceededSourceStageWithoutSnapshot($projectId, (string) ($text['stage_id'] ?? ''), PlanningStageName::LOCATIONS)
            ?? throw new RuntimeException('Bộ bối cảnh đang dùng không còn hoặc không thuộc dự án.');
        $output = (array) $stage->output_json;

        if (! hash_equals((string) ($output['content_hash'] ?? ''), (string) ($text['content_hash'] ?? ''))) {
            throw new RuntimeException('Nội dung bộ bối cảnh không khớp bộ đang dùng.');
        }

        $manifest = [];

        foreach ((array) ($selection['images'] ?? []) as $background => $image) {
            $manifest[] = ['background' => (string) $background] + (array) $image;
        }

        return ['locations' => array_values((array) ($output['derived']['locations'] ?? $output['document']['data']['locations'] ?? [])), 'manifest' => $manifest, 'token' => ['source_fingerprint' => CanonicalJson::hash($this->source($stage))]];
    }

    private function readApprovedSource(string $projectId): array
    {
        $text = $this->approvedText($projectId);

        return $this->approvedSet($text, $this->manifest($text));
    }

    /**
     * @param  array<string, mixed>  $text  approvedText()
     * @param  list<array<string, mixed>>  $rows  manifest() of that text, computed once by the caller: with every file read for a hand-off (approvedSource()), or only looked for where a page shows whether the set is complete
     * @return array<string, mixed> approvedSource() of the set, built from those rows alone — no query and no file of its own
     *
     * @throws RuntimeException while a background has no approved image, a use is unresolved or a conflict is open
     */
    public function approvedSet(array $text, array $rows): array
    {
        $selection = $text['selection'];
        $plan = (array) $text['evaluation']['derived'];

        foreach ($rows as $row) {
            if ($row['problem'] !== null) {
                throw new RuntimeException("Bộ bối cảnh chưa đủ: {$row['request']['id']} {$row['problem']}.");
            }
        }

        foreach ((array) $plan['unresolved'] as $entry) {
            throw new RuntimeException("Bộ bối cảnh chưa đủ: {$entry['beat']} còn mục chưa xác định — {$entry['text']}.");
        }

        foreach ((array) $plan['conflicts'] as $conflict) {
            throw new RuntimeException('Bộ bối cảnh chưa đủ: còn xung đột kịch bản / thiết kế — '.$conflict['field'].'.');
        }

        $layout = self::layoutOf($text);
        $manifest = self::handoff($rows, (string) ($text['prompts']['composer'] ?? LocationReferencePrompt::VERSION), $layout);
        $source = $this->source($text['stage']);

        return [
            'stage_id' => (string) $text['stage']->id,
            'locations' => array_values((array) $plan['locations']),
            'document' => $text['evaluation']['document'],
            'plan' => $plan,
            'manifest' => $manifest,
            'unplated' => array_values((array) $plan['unplated']),
            'conflicts' => array_values((array) $plan['conflicts']),
            'continuity' => array_values((array) $plan['continuity']),
            'script_continuity' => array_values((array) $plan['script_continuity']),
            'review' => ['vision' => 'not_run', 'manual_review' => 'approved_per_image', 'semantic_review' => (string) $text['flow']['adapter']->settings()['semantic_review']],
            'token' => [
                'version' => self::TOKEN_VERSION,
                'stage_id' => (string) $text['stage']->id,
                'content_hash' => (string) $text['evaluation']['content_hash'],
                'prompts_hash' => (string) $selection['text']['prompts_hash'],
                'text_approval_id' => (string) $selection['text']['approval_id'],
                'manifest_hash' => CanonicalJson::hash($manifest),
                'selection_version' => $selection['version'],
                'source_fingerprint' => CanonicalJson::hash($source),
            ] + ($layout === null ? [] : ['environment_hash' => (string) $layout['hash']]),
        ] + ($layout === null ? [] : [MotoLocationLayout::KEY => $layout]);
    }

    /**
     * @param  array{evaluation: array<string, mixed>}  $text
     * @return ?array<string, mixed> the plan row of a background of the set in use
     */
    public function request(array $text, string $requestId): ?array
    {
        return self::requestOf($text, $requestId);
    }

    /**
     * The words sent before the approved prompt of every variant asked for: the fixed sentences of the mechanism for the
     * format of the set, with what the dossier lets change between the standard plate and the variant and the camera of the variant.
     *
     * @param  array{evaluation: array<string, mixed>}  $text  approvedText() of the set in use, or the evaluation of a set on screen
     * @param  array<string, string>  $variants  the standard plate of each variant, by variant
     * @return array<string, string> by variant
     *
     * @throws RuntimeException when the configuration of the mechanism is not complete or the set has no plan row for a plate
     * @throws \InvalidArgumentException when the camera may change and the plan row of the plate lacks one camera or one composition part
     */
    public static function instructions(array $text, array $variants): array
    {
        if ($variants === []) {
            return [];
        }

        $evaluation = $text['evaluation'];
        $words = MotoLocations::sharedReference((string) ($evaluation['document']['format'] ?? ''));
        // A floor plan names its changes in rows: they are read through the reader of its format, like everywhere else.
        $data = MotoLocationLayout::applies($evaluation)
            ? MotoLocationPlanner::read($evaluation['document'], $evaluation['derived']['frame'])
            : (array) ($evaluation['document']['data'] ?? []);
        $instructions = [];

        foreach ($variants as $plate => $standard) {
            // The plan row of the target plate, from the plan of the same set: its camera and composition lead the words.
            $request = self::requestOf($text, (string) $plate) ?? throw new RuntimeException("Không tìm thấy bối cảnh {$plate} trong bộ đang dùng.");
            $instructions[$plate] = MotoLocationImagePlan::instruction($words, $data, $standard, (string) $plate, (array) ($request['prompt_parts'] ?? []));
        }

        return $instructions;
    }

    /** @return ?array<string, mixed> request() */
    private static function requestOf(array $text, string $plate): ?array
    {
        foreach ((array) ($text['evaluation']['derived']['images'] ?? []) as $request) {
            if ($request['id'] === $plate) {
                return $request;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function source(VideoPlanningStage $stage): array
    {
        return (array) (PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['source'] ?? []);
    }

    public static function fileProblem(VideoArtifact $artifact, string $sha256): ?string
    {
        $disk = Storage::disk((string) $artifact->storage_disk);

        if (! $disk->exists((string) $artifact->storage_path)) {
            return 'file ảnh không còn';
        }

        return $sha256 !== '' && hash_equals($sha256, hash('sha256', (string) $disk->get((string) $artifact->storage_path))) ? null : 'hash file ảnh không khớp';
    }

    /**
     * @param  array<string, mixed>  $text  approvedText()
     * @param  array<string, mixed>  $place  one place of imagePlaces() that has a standard plate
     * @param  \Closure(VideoArtifact, string): ?string  $file  how the file of the artifact is checked (fileCheck()): read and hashed, or only found
     * @param  ?Collection<string, VideoDesignImage>  $images  images already read by their ids; null reads the one needed
     * @param  ?Collection<string, VideoArtifact>  $artifacts  artifacts already read by their ids; null reads the one needed
     * @return array{source: ?array{position: int, role: string, plate: string, candidate_id: string, artifact_id: string, sha256: string}, chosen: ?array{artifact_id: string, sha256: string}, state: string, problem: ?string} the image in use as the reference of the place: the artifact the image selection holds for its standard plate, and nothing else. It serves as a source only while the standard plate is held by no conflict and its prompt is the one in use, the artifact and its image belong to this project, this stage, that plate and place, the image still stores what its identity was taken from, was made as a standard under this mechanism from the prompt in use and has finished rendering, the stored hashes agree, and the file is there — with its SHA-256 unchanged when the bytes are read. Otherwise the reason, and no source. chosen names the artifact the selection holds for the standard plate whether or not it can serve, so that an image made from another artifact is told apart from one whose own source cannot be used; null while nothing is chosen
     */
    private function standardSource(array $text, array $place, \Closure $file, ?Collection $images = null, ?Collection $artifacts = null): array
    {
        $plate = (string) $place['standard'];
        $location = (string) $place['location'];
        $projectId = (string) $text['stage']->project_id;
        $pick = $text['selection']['images'][$plate] ?? null;
        $chosen = is_array($pick) ? ['artifact_id' => (string) ($pick['artifact_id'] ?? ''), 'sha256' => (string) ($pick['sha256'] ?? '')] : null;
        $stop = static fn (string $state, string $problem): array => ['source' => null, 'chosen' => $chosen, 'state' => $state, 'problem' => $problem];
        $alone = (bool) $place['single'];

        if (! is_array($pick)) {
            return $stop(MotoLocationImagePlan::NO_STANDARD_IMAGE, "Ảnh chuẩn {$plate} của {$location} chưa có ảnh được duyệt — render {$plate} rồi duyệt một ảnh".($alone ? '.' : ' trước; các ảnh nền khác của địa điểm dựng từ ảnh đó.'));
        }

        $request = $this->request($text, $plate);
        $approved = $text['prompts']['images'][$plate] ?? null;

        if ($request === null || $request['blocked']) {
            return $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh chuẩn {$plate} của {$location} còn xung đột kịch bản / thiết kế chưa giải quyết — chưa dùng làm nguồn được.");
        }

        if ($approved === null || ($pick['prompt_sha256'] ?? null) !== $approved['sha256']) {
            return $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh đang dùng của ảnh chuẩn {$plate} dựng từ prompt cũ — render và duyệt lại {$plate}".($alone ? '.' : " trước khi dựng các ảnh nền khác của {$location}."));
        }

        $artifactId = (string) ($pick['artifact_id'] ?? '');
        $imageId = (string) ($pick['image_id'] ?? '');
        $artifact = ($artifacts ?? $this->artifactsOf($projectId, [$artifactId]))->get($artifactId);
        $image = ($images ?? $this->imagesOf($projectId, [$imageId]))->get($imageId);

        if (($unfit = $this->imageProblem($projectId, (string) $text['stage']->id, $plate, $image, $artifact, $pick, self::layoutOf($text))) !== null) {
            return $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh đang dùng của ảnh chuẩn {$plate} không dùng được ({$unfit}) — duyệt lại ảnh cho {$plate}.");
        }

        $own = MotoLocationImagePlan::verdict($place, $plate, null, (array) $image->prompt_spec_json);

        if ($own['problem'] !== null) {
            return $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh đang dùng của {$plate} không dùng làm ảnh chuẩn của {$location} được: {$own['problem']}");
        }

        $sha256 = (string) $artifact->sha256;
        $missing = $file($artifact, $sha256);

        if ($missing !== null) {
            return $stop(MotoLocationImagePlan::SOURCE_UNUSABLE, "Ảnh chuẩn {$plate} của {$location}: {$missing}".($alone ? '.' : ' — các ảnh nền dựng từ nó bị chặn.'));
        }

        return [
            'source' => ['position' => 0, 'role' => MotoLocationImagePlan::STANDARD, 'plate' => $plate, 'candidate_id' => $imageId, 'artifact_id' => $artifactId, 'sha256' => $sha256],
            'chosen' => $chosen,
            'state' => MotoLocationImagePlan::READY,
            'problem' => null,
        ];
    }

    /**
     * @param  bool  $bytes  the file is read and its SHA-256 compared; false asks only whether the file is there, as a page does
     * @return \Closure(VideoArtifact, string): ?string why the file of a chosen artifact cannot be used, null when it can. A file read once is not read again by the same check: a manifest that asks about the standard image of a place for each of its variants opens that file once
     */
    private static function fileCheck(bool $bytes): \Closure
    {
        $read = [];

        return static function (VideoArtifact $artifact, string $sha256) use ($bytes, &$read): ?string {
            $key = $artifact->id.':'.$sha256;

            if (! array_key_exists($key, $read)) {
                $read[$key] = match (true) {
                    $bytes => self::fileProblem($artifact, $sha256),
                    Storage::disk((string) $artifact->storage_disk)->exists((string) $artifact->storage_path) => null,
                    default => 'file ảnh không còn',
                };
            }

            return $read[$key];
        };
    }

    /**
     * @param  array<string, mixed>  $text  approvedText() with the selection as it is about to be stored
     * @param  string  $location  the place whose standard plate, or whose standard image, has just changed
     * @return array<string, string> the plates of the place whose chosen image no longer belongs to the image plan, each with the state it was found in (MotoLocationImagePlan::RELEASING): made in another role, under another standard plate, or from a source that is no longer the image in use. The standard plate is read first and the others against what stays chosen for it, so nothing is kept that hangs on an image taken back. No file is opened: a source whose file is missing blocks its images where they are used, it does not take their choice back
     */
    private function unfit(array $text, string $location): array
    {
        $place = (self::imagePlaces($text['evaluation'], (string) $text['stage']->id, $text['selection']) ?? [])[$location] ?? null;
        $picks = $place === null ? [] : array_filter(array_intersect_key((array) $text['selection']['images'], array_flip($place['plates'])), 'is_array');

        if ($picks === []) {
            return [];
        }

        $projectId = (string) $text['stage']->project_id;
        $images = $this->imagesOf($projectId, array_column($picks, 'image_id'));
        $artifacts = $this->artifactsOf($projectId, [...array_column($picks, 'artifact_id'), ...self::guideIds($images)]);
        $released = [];
        $found = self::fileCheck(false);
        $order = $place['standard'] === null ? $place['plates'] : array_values(array_unique([$place['standard'], ...$place['plates']]));

        foreach ($order as $plate) {
            if (! isset($picks[$plate])) {
                continue;
            }

            $kept = ['selection' => ['images' => array_diff_key((array) $text['selection']['images'], $released)] + $text['selection']] + $text;
            $asked = [];
            $verdict = $this->judge($kept, [$location => $place], $plate, (array) ($images->get((string) ($picks[$plate]['image_id'] ?? ''))?->prompt_spec_json ?? []), $found, $asked, $images, $artifacts);

            if (in_array($verdict['state'], MotoLocationImagePlan::RELEASING, true)) {
                $released[$plate] = $verdict['state'];
            }
        }

        return $released;
    }

    /**
     * @param  list<mixed>  $ids
     * @return Collection<string, VideoArtifact> the artifacts of the project with these ids, read in one query and looked up by id
     */
    private function artifactsOf(string $projectId, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== '')));

        return $ids === [] ? new Collection : $this->artifacts->findOwnedArtifactsByIds($projectId, $ids)->keyBy('id');
    }

    /**
     * @param  list<mixed>  $ids
     * @return Collection<string, VideoDesignImage> the Phase 5 images of the project with these ids, read in one query with the spec each was rendered from, and looked up by id; no image file is opened
     */
    private function imagesOf(string $projectId, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== '')));

        return $ids === [] ? new Collection : $this->images->findPlateImagesByIds($projectId, $ids)->keyBy('id');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  string  $composer  the composer prompts() used for the set (its 'composer'), so the hand-off names the one that really made the prompt
     * @param  ?array<string, mixed>  $layout  the approved group of environments of a set with floor plans: each background then names its own (MotoLocationLayout::pinOf())
     * @return list<array<string, mixed>> every chosen background with its source, the location it stands on, its state, the beats it serves, the changes and continuity the shot step must keep and the prompt it was rendered from; in a set rendered under the shared reference also the mechanism, the role of the plate, the standard plate of its place and the source the image was really made from. A set rendered plate by plate is handed on exactly as before
     */
    private static function handoff(array $rows, string $composer, ?array $layout = null): array
    {
        $manifest = [];

        foreach ($rows as $row) {
            if ($row['chosen'] === null) {
                continue;
            }

            $request = $row['request'];
            $manifest[] = [
                'background' => $request['id'],
                'name' => $request['name'],
                'kind' => $request['kind'],
                'source' => $request['source'],
                'location' => $request['location'],
                'state' => $request['state'],
                'condition' => $request['condition'],
                'details' => $request['details'],
                'uses' => $request['uses'],
                'parts' => $request['parts'],
                'sharing' => $request['sharing'],
                'light' => $request['light'],
                'shot_changes' => $request['shot_changes'],
                'continuity' => $request['continuity'],
                'script_continuity' => $request['script_continuity'],
                'must_show' => $request['must_show'],
                'avoid' => $request['avoid'],
                'assumptions' => $request['assumptions'],
                'prompt' => $row['prompt'],
                'prompt_sha256' => (string) $row['chosen']['prompt_sha256'],
                'composer' => $composer,
                'image_id' => (string) $row['chosen']['image_id'],
                'artifact_id' => (string) $row['chosen']['artifact_id'],
                'sha256' => (string) $row['chosen']['sha256'],
            ] + ($layout === null ? [] : [MotoLocationLayout::KEY => MotoLocationLayout::pinOf($layout, (string) $request['id'])]) + (isset($row['reference']) ? ['reference' => array_intersect_key($row['reference'], array_flip(['mechanism', 'role', 'location', 'standard_plate', 'source']))] : []);
        }

        return $manifest;
    }

    /**
     * @return array{0: array<string, mixed>, 1: ?string} the stage checked and planned again under the contract its own run pinned — its manifest, its context and the answer format that context names — never under the format the release writes now: a set made before the release took a newer format stays the set it was, with the same check, plan, prompts and hashes
     */
    private function evaluate(VideoPlanningStage $stage, LocationWorkflow $adapter): array
    {
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $output = is_array($stage->output_json) ? $stage->output_json : [];

        if (! is_array($meta['manifest'] ?? null) || ! is_array($meta['context'] ?? null) || ! is_array($meta['source'] ?? null)) {
            return [[], 'Bản này không lưu đủ manifest, ngữ cảnh kiểm và nguồn của lượt chạy.'];
        }

        $format = is_string($meta['context']['format'] ?? null) ? $meta['context']['format'] : ($output['format'] ?? null);

        if (! is_string($format) || ! in_array($format, $adapter->formats(), true)) {
            return [[], 'Bản này theo định dạng '.json_encode($format).', bước này chỉ hỗ trợ '.implode(', ', $adapter->formats()).'.'];
        }

        if (($output['format'] ?? null) !== $format) {
            return [[], 'Bản này theo định dạng '.json_encode($output['format'] ?? null).', lượt chạy của nó ghim '.$format.'.'];
        }

        try {
            $context = $adapter->completeContext((string) $stage->project_id, $meta['context'], $meta['source']);
        } catch (RuntimeException $e) {
            return [[], 'Không bổ sung được dữ liệu thiết kế đã ghim của bản này: '.$e->getMessage()];
        }

        try {
            $evaluation = $this->evaluation->of((string) $stage->raw_response, $meta['manifest'], $context, $meta['source'], $adapter);
        } catch (RuntimeException $e) {
            return [[], 'Không kiểm lại được bản này theo hợp đồng của nó: '.$e->getMessage()];
        }

        if ($evaluation['content_hash'] === null || ! hash_equals($evaluation['content_hash'], (string) ($output['content_hash'] ?? ''))) {
            return [[], 'Nội dung bản đã lưu không khớp hash của nó — không dùng được.'];
        }

        return [$evaluation, null];
    }

    /** @return array{0: array<string, mixed>, 1: ?string} the stored check and plan of a Lập địa điểm stage of an older format, once its stored content matches its raw answer and pinned contract; it is never re-checked under the current contract, only shown */
    private function legacy(VideoPlanningStage $stage): array
    {
        $meta = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
        $output = (array) $stage->output_json;

        if (! is_array($meta['manifest'] ?? null) || ! is_array($meta['source'] ?? null)) {
            return [[], 'Bản mô tả này không lưu đủ manifest và nguồn của lượt chạy.'];
        }

        try {
            $contract = ScriptEvaluation::contract($meta['manifest']);
        } catch (RuntimeException $e) {
            return [[], 'Không đọc được hợp đồng của bản mô tả cũ: '.$e->getMessage()];
        }

        [$decoded, $parseError] = JsonAnswer::parse((string) $stage->raw_response);
        $document = $parseError === null ? json_decode((string) json_encode($decoded), true) : null;

        if (! is_array($document) || array_is_list($document) || ! hash_equals(ScriptContentHash::of($contract, $document, $meta['source']), (string) ($output['content_hash'] ?? ''))) {
            return [[], 'Nội dung bản mô tả đã lưu không khớp hash của nó — không dùng được.'];
        }

        return [[
            'document' => $document,
            'parse_error' => null,
            'check' => is_array($output['check'] ?? null) ? $output['check'] : null,
            'derived' => is_array($output['derived'] ?? null) ? $output['derived'] : null,
            'contract' => $contract,
            'content_hash' => (string) $output['content_hash'],
            'legacy' => (string) $output['format'],
        ], null];
    }

    /** @return array{version: int, text: ?array<string, mixed>, images: array<string, array<string, mixed>>, set: ?array<string, mixed>, standards: array<string, array<string, mixed>>} */
    private function selectionOf(VideoProject $project): array
    {
        $stored = $project->metadata_json[self::SELECTION_KEY] ?? null;
        $stored = is_array($stored) ? $stored : [];

        return [
            'version' => (int) ($stored['version'] ?? 0),
            'text' => is_array($stored['text'] ?? null) ? $stored['text'] : null,
            'images' => is_array($stored['images'] ?? null) ? $stored['images'] : [],
            'set' => is_array($stored['set'] ?? null) ? $stored['set'] : null,
            self::STANDARDS_KEY => is_array($stored[self::STANDARDS_KEY] ?? null) ? $stored[self::STANDARDS_KEY] : [],
            self::RELEASED_KEY => is_array($stored[self::RELEASED_KEY] ?? null) ? $stored[self::RELEASED_KEY] : [],
        ];
    }

    /** @param array<string, mixed> $selection the selection as it is kept; a set with no chosen standard plate and no choice taken back is stored without those keys, exactly as before */
    private function store(VideoProject $project, array $selection): void
    {
        foreach ([self::STANDARDS_KEY, self::RELEASED_KEY] as $key) {
            if (($selection[$key] ?? []) === []) {
                unset($selection[$key]);
            }
        }

        $metadata = $project->metadata_json ?? [];
        $metadata[self::SELECTION_KEY] = $selection;
        $this->projects->saveLockedMetadata($project, $metadata);
    }
}
